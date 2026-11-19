<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\StudentVerification;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminStudentVerificationController extends Controller
{
    /** Verification queue for the admin dashboard. */
    public function index(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $query = StudentVerification::query()->with('user');

        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }

        $verifications = $query->latest()->paginate(min(100, (int) $request->query('per_page', 25)));

        return response()->json([
            'data' => collect($verifications->items())->map(fn ($v) => $this->present($v))->values(),
            'current_page' => $verifications->currentPage(),
            'last_page' => $verifications->lastPage(),
            'total' => $verifications->total(),
            'counts' => [
                'pending' => StudentVerification::where('status', 'pending')->count(),
                'approved' => StudentVerification::where('status', 'approved')->count(),
                'rejected' => StudentVerification::where('status', 'rejected')->count(),
            ],
        ]);
    }

    public function approve(Request $request, int $id): JsonResponse
    {
        $this->authorizeAdmin($request);

        $verification = StudentVerification::findOrFail($id);

        if ($verification->status === 'approved') {
            return response()->json([
                'message' => 'This verification is already approved.',
                'errors' => ['status' => ['Cannot approve a verification that is already approved.']],
            ], 422);
        }

        if ($verification->status !== 'pending') {
            return response()->json([
                'message' => 'Only pending verifications can be approved.',
                'errors' => ['status' => ["Cannot approve a verification with status \"{$verification->status}\"."]],
            ], 422);
        }

        if (! filled($verification->proof_path)) {
            return response()->json([
                'message' => 'A proof file must be present before this verification can be approved.',
                'errors' => ['proof_path' => ['Proof file is required before approval.']],
            ], 422);
        }

        $verification->update([
            'status' => 'approved',
            'rejection_reason' => null,
            'reviewed_at' => now(),
            'reviewed_by' => $request->user()->id,
        ]);

        return response()->json(['data' => $this->present($verification->fresh())]);
    }

    public function reject(Request $request, int $id): JsonResponse
    {
        $this->authorizeAdmin($request);

        $data = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
        ]);

        $verification = StudentVerification::findOrFail($id);

        if ($verification->status === 'approved') {
            return response()->json([
                'message' => 'Cannot reject an already-approved verification without an explicit re-open.',
                'errors' => ['status' => ['Approved verifications cannot be rejected; no re-open action exists.']],
            ], 422);
        }

        if ($verification->status !== 'pending') {
            return response()->json([
                'message' => 'Only pending verifications can be rejected.',
                'errors' => ['status' => ["Cannot reject a verification with status \"{$verification->status}\"."]],
            ], 422);
        }

        $verification->update([
            'status' => 'rejected',
            'rejection_reason' => $data['reason'],
            'reviewed_at' => now(),
            'reviewed_by' => $request->user()->id,
        ]);

        return response()->json(['data' => $this->present($verification->fresh())]);
    }

    public function proof(Request $request, int $id): StreamedResponse
    {
        $this->authorizeAdmin($request);

        $verification = StudentVerification::findOrFail($id);
        abort_unless($verification->proof_path && Storage::disk('local')->exists($verification->proof_path), 404);

        $user = $verification->user;
        $name = $user ? \Illuminate\Support\Str::slug($user->name) : 'student';

        return Storage::disk('local')->download(
            $verification->proof_path,
            'student-proof-'.$name.'-'.pathinfo($verification->proof_path, PATHINFO_EXTENSION),
        );
    }

    private function present(StudentVerification $verification): array
    {
        /** @var User|null $user */
        $user = $verification->user;

        return [
            'id' => $verification->id,
            'status' => $verification->status,
            'rejection_reason' => $verification->rejection_reason,
            'submitted_at' => $verification->created_at?->toIso8601String(),
            'reviewed_at' => $verification->reviewed_at?->toIso8601String(),
            'user' => $user ? [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'country' => $user->country,
                'college' => $user->college?->name,
            ] : null,
        ];
    }

    private function authorizeAdmin(Request $request): void
    {
        abort_unless($request->user()?->role === 'admin', 403, 'Admin access required.');
    }
}
