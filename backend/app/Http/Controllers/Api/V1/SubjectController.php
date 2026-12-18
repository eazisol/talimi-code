<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\MentorProfile;
use App\Models\Subject;
use App\Models\SubjectCategory;
use App\Models\SubjectRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Public, searchable, grouped subject catalog + the provider's own selection + the missing-subject request. */
class SubjectController extends Controller
{
    /** Public: active categories with their active subjects. ?q= searches EN/AR/HE names; ?lang= picks the display name. */
    public function index(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q'));
        $lang = in_array($request->query('lang'), ['ar', 'he'], true) ? $request->query('lang') : 'en';

        $categories = SubjectCategory::query()->where('is_active', true)->orderBy('sort_order')
            ->with(['subjects' => function ($s) use ($q) {
                $s->where('is_active', true);
                if ($q !== '') {
                    $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $q).'%';
                    $s->where(fn ($w) => $w->where('name_en', 'like', $like)->orWhere('name_ar', 'like', $like)->orWhere('name_he', 'like', $like));
                }
            }])->get();

        $data = $categories->map(fn ($c) => [
            'id' => $c->id, 'slug' => $c->slug, 'name' => $c->{'name_'.$lang} ?: $c->name_en,
            'names' => ['en' => $c->name_en, 'ar' => $c->name_ar, 'he' => $c->name_he],
            'subjects' => $c->subjects->map(fn ($s) => [
                'id' => $s->id, 'slug' => $s->slug, 'name' => $s->{'name_'.$lang} ?: $s->name_en,
                'names' => ['en' => $s->name_en, 'ar' => $s->name_ar, 'he' => $s->name_he],
            ])->values(),
        ])->filter(fn ($c) => $q === '' || $c['subjects']->isNotEmpty())->values();

        return response()->json(['data' => $data]);
    }

    /** Provider: replace own subject selection (ids must be active; duplicates collapse; the free-text `field` is untouched). */
    public function syncMine(Request $request): JsonResponse
    {
        $data = $request->validate(['subject_ids' => ['present', 'array', 'max:30'], 'subject_ids.*' => ['integer', 'distinct']]);
        $profile = MentorProfile::where('user_id', $request->user()->id)->firstOrFail();
        $ids = Subject::whereIn('id', $data['subject_ids'])->where('is_active', true)->pluck('id');
        $profile->subjects()->sync($ids);

        return response()->json(['data' => $profile->subjects()->pluck('subjects.id')]);
    }

    public function mine(Request $request): JsonResponse
    {
        $profile = MentorProfile::where('user_id', $request->user()->id)->firstOrFail();

        return response()->json(['data' => [
            'subject_ids' => $profile->subjects()->pluck('subjects.id'),
            'requests' => SubjectRequest::where('user_id', $request->user()->id)->latest('id')->limit(50)->get(['id', 'name', 'status', 'decision_note', 'created_at', 'decided_at']),
        ]]);
    }

    /** Provider: ask the admin to add a subject the catalog lacks. */
    public function storeRequest(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:160'],
            'subject_category_id' => ['nullable', 'integer', 'exists:subject_categories,id'],
            'note' => ['nullable', 'string', 'max:1000'],
        ]);
        $name = trim(preg_replace('/\s+/', ' ', $data['name']));

        if (Subject::whereRaw('lower(name_en) = ?', [mb_strtolower($name)])->exists()) {
            return response()->json(['message' => 'This subject already exists in the list. Please select it instead.', 'code' => 'SUBJECT_EXISTS'], 422);
        }
        if (SubjectRequest::where('user_id', $request->user()->id)->where('status', 'pending')->whereRaw('lower(name) = ?', [mb_strtolower($name)])->exists()) {
            return response()->json(['message' => 'You already have a pending request for this subject.', 'code' => 'SUBJECT_REQUEST_DUPLICATE'], 422);
        }

        $row = SubjectRequest::create([
            'user_id' => $request->user()->id, 'subject_category_id' => $data['subject_category_id'] ?? null,
            'name' => $name, 'note' => $data['note'] ?? null, 'status' => 'pending',
        ]);

        // PROVIDER-SE-2: every administrator is told in the app (and by e-mail when notifications e-mail is on), so a request
        // is never only a silent "Pending" row on the provider's side.
        $notifications = app(\App\Services\NotificationService::class);
        foreach (\App\Models\User::where('role', 'admin')->pluck('id') as $adminId) {
            try {
                $notifications->create(
                    $adminId,
                    'subject.request_new',
                    'New subject request',
                    "{$request->user()->name} asked to add the subject \"{$name}\".",
                    '/admin/subjects',
                    ['subject_request_id' => $row->id],
                    $request->user(),
                );
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('Could not notify an admin about a subject request', ['request_id' => $row->id, 'error' => $e->getMessage()]);
            }
        }

        return response()->json(['data' => ['id' => $row->id, 'status' => $row->status]], 201);
    }
}
