<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\AdminAuditLog;
use App\Models\Subject;
use App\Models\SubjectCategory;
use App\Models\SubjectRequest;
use App\Services\NotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Admin: manage categories/subjects and decide provider requests (manual review only). */
class AdminSubjectController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(['data' => SubjectCategory::with('subjects')->orderBy('sort_order')->get()]);
    }

    public function storeSubject(Request $request): JsonResponse
    {
        $data = $request->validate([
            'subject_category_id' => ['required', 'integer', 'exists:subject_categories,id'],
            'name_en' => ['required', 'string', 'max:160'], 'name_ar' => ['nullable', 'string', 'max:160'], 'name_he' => ['nullable', 'string', 'max:160'],
        ]);

        return response()->json(['data' => $this->createSubject($data, $request->user()->id)], 201);
    }

    public function updateSubject(Request $request, int $id): JsonResponse
    {
        $subject = Subject::findOrFail($id);
        $data = $request->validate([
            'name_en' => ['sometimes', 'string', 'max:160'], 'name_ar' => ['nullable', 'string', 'max:160'], 'name_he' => ['nullable', 'string', 'max:160'],
            'is_active' => ['sometimes', 'boolean'], 'sort_order' => ['sometimes', 'integer', 'min:0'],
        ]);
        if (isset($data['name_en']) && Subject::where('subject_category_id', $subject->subject_category_id)->where('name_en', $data['name_en'])->where('id', '!=', $id)->exists()) {
            throw ValidationException::withMessages(['name_en' => 'This subject already exists in the category.']);
        }
        $before = $subject->only(array_keys($data));
        $subject->update($data); // deactivating hides it from selection; providers' existing selections are preserved
        $this->audit($request, 'subject.update', $subject->id, $before, $data);

        return response()->json(['data' => $subject]);
    }

    public function updateCategory(Request $request, int $id): JsonResponse
    {
        $cat = SubjectCategory::findOrFail($id);
        $data = $request->validate([
            'name_en' => ['sometimes', 'string', 'max:160'], 'name_ar' => ['nullable', 'string', 'max:160'], 'name_he' => ['nullable', 'string', 'max:160'],
            'is_active' => ['sometimes', 'boolean'], 'sort_order' => ['sometimes', 'integer', 'min:0'],
        ]);
        $before = $cat->only(array_keys($data));
        $cat->update($data);
        $this->audit($request, 'subject_category.update', $cat->id, $before, $data);

        return response()->json(['data' => $cat]);
    }

    public function requests(Request $request): JsonResponse
    {
        $q = SubjectRequest::with(['user:id,name,email', 'category:id,name_en'])->latest('id');
        if ($status = $request->query('status')) {
            $q->where('status', $status);
        }

        return response()->json(['data' => $q->limit(200)->get()]);
    }

    /** approve (creates the subject, optionally edited) or reject (with a reason); the provider is notified either way. */
    public function decide(Request $request, int $id, NotificationService $notifications): JsonResponse
    {
        $req = SubjectRequest::findOrFail($id);
        if ($req->status !== 'pending') {
            return response()->json(['message' => 'This request was already decided.', 'code' => 'REQUEST_DECIDED'], 409);
        }
        $data = $request->validate([
            'decision' => ['required', 'in:approve,reject'],
            'subject_category_id' => ['nullable', 'integer', 'exists:subject_categories,id'],
            'name_en' => ['nullable', 'string', 'max:160'], 'name_ar' => ['nullable', 'string', 'max:160'], 'name_he' => ['nullable', 'string', 'max:160'],
            'decision_note' => ['nullable', 'string', 'max:500'],
        ]);

        $subject = null;
        if ($data['decision'] === 'approve') {
            $categoryId = $data['subject_category_id'] ?? $req->subject_category_id;
            if (! $categoryId) {
                throw ValidationException::withMessages(['subject_category_id' => 'Choose a category to approve this subject.']);
            }
            $subject = $this->createSubject([
                'subject_category_id' => $categoryId, 'name_en' => $data['name_en'] ?? $req->name,
                'name_ar' => $data['name_ar'] ?? null, 'name_he' => $data['name_he'] ?? null,
            ], $request->user()->id);
        }

        $req->update([
            'status' => $data['decision'] === 'approve' ? 'approved' : 'rejected', 'subject_id' => $subject?->id,
            'decided_by' => $request->user()->id, 'decided_at' => now(), 'decision_note' => $data['decision_note'] ?? null,
        ]);
        $this->audit($request, 'subject_request.'.$data['decision'], $req->id, ['status' => 'pending'], ['status' => $req->status, 'subject_id' => $subject?->id]);

        $notifications->create(
            $req->user_id,
            $data['decision'] === 'approve' ? 'subject.request_approved' : 'subject.request_rejected',
            $data['decision'] === 'approve' ? 'Your subject request was approved' : 'Your subject request was not approved',
            $data['decision'] === 'approve' ? "\"{$req->name}\" is now in the subject list. You can add it to your profile." : ($data['decision_note'] ?? "\"{$req->name}\" was not added."),
            '/mentor/profile',
            ['subject_request_id' => $req->id],
            $request->user(),
        );

        return response()->json(['data' => $req->fresh()]);
    }

    private function createSubject(array $data, int $adminId): Subject
    {
        $name = trim(preg_replace('/\s+/', ' ', $data['name_en']));
        $existing = Subject::where('subject_category_id', $data['subject_category_id'])->whereRaw('lower(name_en) = ?', [mb_strtolower($name)])->first();
        if ($existing) {
            throw ValidationException::withMessages(['name_en' => 'This subject already exists in the category.']);
        }
        $cat = SubjectCategory::findOrFail($data['subject_category_id']);
        $subject = Subject::create([
            'subject_category_id' => $cat->id, 'slug' => $cat->slug.'--'.Str::slug($name) ?: $cat->slug.'--'.Str::random(6),
            'name_en' => $name, 'name_ar' => $data['name_ar'] ?? null, 'name_he' => $data['name_he'] ?? null,
            'sort_order' => ((int) Subject::where('subject_category_id', $cat->id)->max('sort_order')) + 10, 'is_active' => true,
        ]);
        AdminAuditLog::create(['admin_id' => $adminId, 'action' => 'subject.create', 'subject_type' => 'subject', 'subject_id' => $subject->id, 'before' => null, 'after' => ['name_en' => $name, 'category' => $cat->slug]]);

        return $subject;
    }

    private function audit(Request $request, string $action, int $id, array $before, array $after): void
    {
        AdminAuditLog::create(['admin_id' => $request->user()->id, 'action' => $action, 'subject_type' => explode('.', $action)[0], 'subject_id' => $id, 'before' => $before, 'after' => $after]);
    }
}
