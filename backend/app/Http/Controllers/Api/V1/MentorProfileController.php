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
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        $profile = $this->profileFor($request);

        $data = $request->validate([
            'profession' => ['sometimes', 'nullable', 'string', 'max:120'],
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
            'gender' => ['sometimes', 'nullable', 'in:female,male'], // voluntary; never public, used only if the sensitive-filter policy is approved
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

        $profile->fill($data);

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
        ]);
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
            'is_blocked' => ['sometimes', 'boolean'],
            'start_time' => ['sometimes', 'nullable', 'date_format:H:i'],
            'end_time' => ['sometimes', 'nullable', 'date_format:H:i'],
            'note' => ['sometimes', 'nullable', 'string', 'max:160'],
        ]);

        $profile = $this->activeProfileFor($request);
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
