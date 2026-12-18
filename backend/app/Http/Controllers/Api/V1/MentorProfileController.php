<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\MentorAvailabilityResource;
use App\Http\Resources\MentorResource;
use App\Models\MentorAvailability;
use App\Models\MentorAvailabilityException;
use App\Models\MentorProfile;
use App\Services\GoogleCalendarService;
use App\Services\ProviderAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class MentorProfileController extends Controller
{
    public function __construct(private readonly ProviderAccess $access) {}

    /** The signed-in mentor's own profile (created on first read). */
    public function show(Request $request): JsonResponse
    {
        $profile = $this->profileFor($request);

        return response()->json([
            'data' => new MentorResource($profile->load(['user', 'availability'])),
            'privacy' => $this->privacy($profile),
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        $profile = $this->profileFor($request);

        $data = $request->validate([
            // D-2: choose from the administrator-managed profession list (enabled ones). The value already saved, and the neutral
            // "Provider" default, are always accepted so existing profiles are never broken.
            'profession' => ['sometimes', 'nullable', 'string', 'max:120', function ($attr, $value, $fail) use ($profile) {
                if ($value === null || $value === '' || $value === 'Provider' || mb_strtolower((string) $value) === mb_strtolower((string) $profile->profession)) {
                    return;
                }
                $allowed = \App\Models\ProviderProfession::where('enabled', true)->get()->flatMap(fn ($p) => [$p->name_en, $p->name_ar, $p->name_he])->filter()->map(fn ($n) => mb_strtolower($n));
                if ($allowed->isNotEmpty() && ! $allowed->contains(mb_strtolower((string) $value))) {
                    $fail('Please choose a profession from the list.');
                }
            }],
            'field' => ['sometimes', 'nullable', 'string', 'max:120'],
            'major_id' => ['sometimes', 'nullable', 'integer', 'exists:majors,id'],
            'university' => ['sometimes', 'nullable', 'string', 'max:160'],
            'college_id' => ['sometimes', 'nullable', 'integer', 'exists:colleges,id'],
            'degree' => ['sometimes', 'nullable', 'string', 'max:60'],
            'bio' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'experience' => ['sometimes', 'nullable', 'string', 'max:255'],
            'languages' => ['sometimes', 'array', 'max:10'],
            'languages.*' => ['string', 'max:40'],
            'tags' => ['sometimes', 'array', 'max:10'],
            'tags.*' => ['string', 'max:40'],
            'chat_price' => ['sometimes', 'numeric', 'min:0', 'max:1000'],
            'zoom_price' => ['sometimes', 'numeric', 'min:0', 'max:1000'],
            'timezone' => ['sometimes', 'string', 'max:64', 'timezone:all'],
            'is_listed' => ['sometimes', 'boolean'],
            'gender' => ['sometimes', 'nullable', 'in:female,male'], // voluntary; never public; used for a recommendation ONLY with the consent below
            'gender_recommendation_consent' => ['sometimes', 'boolean'], // specific, revocable consent to let the assistant use `gender` when a student asks
        ]);

        if (array_key_exists('chat_price', $data)) {
            $data['chat_price_cents'] = (int) round($data['chat_price'] * 100);
            unset($data['chat_price']);
        }
        if (array_key_exists('zoom_price', $data)) {
            $data['zoom_price_cents'] = (int) round($data['zoom_price'] * 100);
            unset($data['zoom_price']);
        }

        // QA C-03: a profile with both prices at 0 would be bookable for free by accident, so it cannot be listed.
        $chat = (int) ($data['chat_price_cents'] ?? $profile->chat_price_cents ?? 0);
        $zoom = (int) ($data['zoom_price_cents'] ?? $profile->zoom_price_cents ?? 0);
        if (($data['is_listed'] ?? false) && $chat <= 0 && $zoom <= 0) {
            throw ValidationException::withMessages([
                'is_listed' => 'Set a price above 0 for at least one service before showing your profile.',
            ]);
        }

        // Only a verified mentor may appear in the public list.
        if (($data['is_listed'] ?? false) && $profile->verification_status !== 'approved') {
            throw ValidationException::withMessages([
                'is_listed' => 'Your certificate must be approved before your profile can be listed.',
            ]);
        }

        // Consent is specific and revocable: it exists only while a gender value exists, is granted explicitly, and clearing the value withdraws it.
        $consent = $data['gender_recommendation_consent'] ?? null;
        unset($data['gender_recommendation_consent']);
        $profile->fill($data);
        if (array_key_exists('gender', $data) && $data['gender'] === null) {
            $profile->gender_consent_at = null;
        } elseif ($consent === true) {
            if (! $profile->gender) {
                throw ValidationException::withMessages(['gender_recommendation_consent' => 'Add the detail first, then give consent to use it.']);
            }
            $profile->gender_consent_at ??= now();
        } elseif ($consent === false) {
            $profile->gender_consent_at = null;
        }

        // A rejected provider who edits their profile is resubmitting: put them
        // back in the admin queue. Approved profiles keep their status.
        if ($profile->verification_status === 'rejected') {
            $profile->verification_status = 'pending';
            $profile->rejection_reason = null;
            $profile->is_listed = false;
        }

        $profile->save();

        return response()->json([
            'data' => new MentorResource($profile->fresh()->load(['user', 'availability'])),
            'privacy' => $this->privacy($profile->fresh()),
        ]);
    }

    public function privacyShow(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->privacy($this->profileFor($request))]);
    }

    /** Only the provider sees this block: it is never part of a public or AI payload. */
    private function privacy(MentorProfile $profile): array
    {
        return [
            'gender' => $profile->gender,
            'gender_recommendation_consent' => $profile->gender_consent_at !== null,
            'gender_consent_at' => $profile->gender_consent_at?->toIso8601String(),
            'sensitive_filters_enabled' => (bool) config('assistant_matching.sensitive_filters_enabled', false),
        ];
    }

    public function uploadCertificate(Request $request): JsonResponse
    {
        $request->validate([
            'certificate' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:10240'],
        ]);

        $profile = $this->profileFor($request);
        $file = $request->file('certificate');

        if ($profile->certificate_path) {
            Storage::disk('local')->delete($profile->certificate_path);
        }

        $path = $file->store("certificates/{$profile->user_id}", 'local');

        $profile->update([
            'certificate_path' => $path,
            'certificate_mime' => $file->getClientMimeType(),
            'verification_status' => 'pending',
            'rejection_reason' => null,
            'is_listed' => false,
        ]);

        return response()->json([
            'data' => new MentorResource($profile->fresh()->load('user')),
        ], 201);
    }

    public function availability(Request $request): JsonResponse
    {
        $profile = $this->activeProfileFor($request);

        return response()->json([
            'data' => MentorAvailabilityResource::collection(
                $profile->availability()->orderBy('weekday')->orderBy('start_time')->get()
            ),
            'exceptions' => $profile->availabilityExceptions()->orderBy('date')->get(),
        ]);
    }

    /** Replace the whole weekly schedule in one call. */
    public function saveAvailability(Request $request): JsonResponse
    {
        $data = $request->validate([
            'rules' => ['present', 'array', 'max:50'],
            'rules.*.weekday' => ['required', 'integer', 'between:0,6'],
            'rules.*.start_time' => ['required', 'date_format:H:i'],
            'rules.*.end_time' => ['required', 'date_format:H:i', 'after:rules.*.start_time'],
            'rules.*.slot_minutes' => ['sometimes', 'integer', 'between:15,240'],
        ]);

        $profile = $this->activeProfileFor($request);
        $profile->availability()->delete();

        foreach ($data['rules'] as $rule) {
            MentorAvailability::create([
                'mentor_profile_id' => $profile->id,
                'weekday' => $rule['weekday'],
                'start_time' => $rule['start_time'],
                'end_time' => $rule['end_time'],
                'slot_minutes' => $rule['slot_minutes'] ?? 30,
            ]);
        }

        return response()->json([
            'data' => MentorAvailabilityResource::collection(
                $profile->availability()->orderBy('weekday')->orderBy('start_time')->get()
            ),
        ]);
    }

    public function storeException(Request $request): JsonResponse
    {
        $data = $request->validate([
            'date' => ['required', 'date'],
            // PROVIDER-SE-3: block a whole range (inclusive) in one request. Whole days only, at most 92 days.
            'end_date' => ['sometimes', 'nullable', 'date', 'after_or_equal:date'],
            'is_blocked' => ['sometimes', 'boolean'],
            'start_time' => ['sometimes', 'nullable', 'date_format:H:i'],
            'end_time' => ['sometimes', 'nullable', 'date_format:H:i'],
            'note' => ['sometimes', 'nullable', 'string', 'max:160'],
        ]);

        $profile = $this->activeProfileFor($request);

        if (! empty($data['end_date']) && $data['end_date'] !== $data['date']) {
            $from = \Illuminate\Support\Carbon::parse($data['date'])->startOfDay();
            $to = \Illuminate\Support\Carbon::parse($data['end_date'])->startOfDay();
            if ($from->diffInDays($to) > 91) {
                throw \Illuminate\Validation\ValidationException::withMessages(['end_date' => 'You can block at most 92 days at once.']);
            }
            $created = [];
            for ($day = $from->copy(); $day->lte($to); $day->addDay()) {
                // whereDate: the column may be stored as a datetime, so a plain equality would miss existing rows.
                $row = MentorAvailabilityException::where('mentor_profile_id', $profile->id)
                    ->whereDate('date', $day->toDateString())->whereNull('start_time')->first()
                    ?? new MentorAvailabilityException(['mentor_profile_id' => $profile->id, 'date' => $day->toDateString(), 'start_time' => null]);
                $row->fill(['is_blocked' => $data['is_blocked'] ?? true, 'end_time' => null, 'note' => $data['note'] ?? null])->save();
                $created[] = $row;
            }

            return response()->json(['data' => $created], 201);
        }

        $exception = MentorAvailabilityException::updateOrCreate(
            [
                'mentor_profile_id' => $profile->id,
                'date' => $data['date'],
                'start_time' => $data['start_time'] ?? null,
            ],
            [
                'is_blocked' => $data['is_blocked'] ?? true,
                'end_time' => $data['end_time'] ?? null,
                'note' => $data['note'] ?? null,
            ],
        );

        return response()->json(['data' => $exception], 201);
    }

    public function destroyException(Request $request, int $id): JsonResponse
    {
        $profile = $this->activeProfileFor($request);
        $profile->availabilityExceptions()->where('id', $id)->firstOrFail()->delete();

        return response()->json(['message' => 'Deleted']);
    }

    /** Availability is a provider feature: verified + plan active only. */
    private function activeProfileFor(Request $request): MentorProfile
    {
        $profile = $this->profileFor($request);
        $this->access->assertActive($request->user());

        return $profile;
    }

    private function profileFor(Request $request): MentorProfile
    {
        $user = $request->user();

        abort_unless(in_array($user->role, ['mentor', 'admin'], true), 403, 'Mentor account required.');

        return MentorProfile::firstOrCreate(
            ['user_id' => $user->id],
            [
                'slug' => MentorProfile::uniqueSlug($user->name),
                'field' => $user->major?->name,
                'university' => $user->college?->name,
                'timezone' => GoogleCalendarService::timeZone(),
            ],
        );
    }
}
