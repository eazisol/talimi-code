<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\StudentVerification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class StudentVerificationController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $verification = StudentVerification::where('user_id', $request->user()->id)
            ->latest()
            ->first();

        return response()->json([
            'data' => $verification ? $this->present($verification) : null,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $request->validate([
            'proof' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:10240'],
        ]);

        $user = $request->user();

        // An approved proof stays approved: a new upload would become the "latest" attempt and
        // silently drop the student back to pending (and off student pricing).
        $latest = StudentVerification::where('user_id', $user->id)->latest('id')->first();
        if ($latest?->status === 'approved') {
            return response()->json([
                'message' => 'Your student status is already verified.',
                'code' => 'ALREADY_VERIFIED',
            ], 409);
        }

        // A fresh upload replaces any previous pending/rejected attempt.
        $existing = StudentVerification::where('user_id', $user->id)
            ->where('status', '!=', 'approved')
            ->get();

        $file = $request->file('proof');
        $path = $file->store("student-verifications/{$user->id}", 'local');

        foreach ($existing as $old) {
            Storage::disk('local')->delete($old->proof_path);
            $old->delete();
        }

        $verification = StudentVerification::create([
            'user_id' => $user->id,
            'proof_path' => $path,
            'proof_mime' => $file->getMimeType() ?: $file->getClientMimeType(),
            'status' => 'pending',
        ]);

        return response()->json([
            'message' => 'Verification submitted',
            'data' => $this->present($verification),
        ], 201);
    }

    public function present(StudentVerification $verification): array
    {
        return [
            'id' => $verification->id,
            'status' => $verification->status,
            'rejection_reason' => $verification->rejection_reason,
            'submitted_at' => $verification->created_at?->toIso8601String(),
            'reviewed_at' => $verification->reviewed_at?->toIso8601String(),
        ];
    }
}
