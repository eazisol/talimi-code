<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\MentorResource;
use App\Models\MentorProfile;
use App\Services\NotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminMentorController extends Controller
{
    public function __construct(private readonly NotificationService $notifications)
    {
    }

    /** Verification queue + full mentor list for the admin dashboard. */
    public function index(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $query = MentorProfile::query()->with('user');

        if ($status = $request->query('status')) {
            $query->where('verification_status', $status);
        }
        if ($q = trim((string) $request->query('q'))) {
            $query->whereHas('user', fn ($u) => $u->where('name', 'like', "%{$q}%")->orWhere('email', 'like', "%{$q}%"));
        }

        $mentors = $query->latest()->paginate(min(100, (int) $request->query('per_page', 25)));

        return response()->json([
            'data' => MentorResource::collection($mentors->items()),
            'current_page' => $mentors->currentPage(),
            'last_page' => $mentors->lastPage(),
            'total' => $mentors->total(),
            'counts' => [
                'pending' => MentorProfile::where('verification_status', 'pending')->count(),
                'approved' => MentorProfile::where('verification_status', 'approved')->count(),
                'rejected' => MentorProfile::where('verification_status', 'rejected')->count(),
            ],
        ]);
    }

    public function approve(Request $request, int $id): JsonResponse
    {
        $this->authorizeAdmin($request);

        $profile = MentorProfile::findOrFail($id);

        if (! filled($profile->certificate_path)) {
            return response()->json([
                'message' => 'A certificate must be uploaded before this mentor can be approved.',
                'errors' => [
                    'certificate_path' => ['Certificate is required before approval.'],
                ],
            ], 422);
        }

        $profile->update([
            'verification_status' => 'approved',
            'rejection_reason' => null,
            'verified_at' => now(),
            'verified_by' => $request->user()->id,
            'is_listed' => true,
        ]);

        $this->notifications->mentorVerificationUpdated($profile, 'approved', $request->user());

        return response()->json(['data' => new MentorResource($profile->load('user'))]);
    }

    public function reject(Request $request, int $id): JsonResponse
    {
        $this->authorizeAdmin($request);

        $data = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
        ]);

        $profile = MentorProfile::findOrFail($id);
        $profile->update([
            'verification_status' => 'rejected',
            'rejection_reason' => $data['reason'],
            'verified_at' => now(),
            'verified_by' => $request->user()->id,
            'is_listed' => false,
        ]);

        $this->notifications->mentorVerificationUpdated($profile, 'rejected', $request->user());

        return response()->json(['data' => new MentorResource($profile->load('user'))]);
    }

    public function certificate(Request $request, int $id): StreamedResponse
    {
        $this->authorizeAdmin($request);

        $profile = MentorProfile::findOrFail($id);
        abort_unless($profile->certificate_path && Storage::disk('local')->exists($profile->certificate_path), 404);

        return Storage::disk('local')->download(
            $profile->certificate_path,
            'certificate-'.$profile->slug.'.'.pathinfo($profile->certificate_path, PATHINFO_EXTENSION),
        );
    }

    private function authorizeAdmin(Request $request): void
    {
        abort_unless($request->user()?->role === 'admin', 403, 'Admin access required.');
    }
}
