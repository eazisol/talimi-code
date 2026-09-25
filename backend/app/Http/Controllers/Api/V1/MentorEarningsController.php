<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\MentorSession;
use App\Services\ProviderAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MentorEarningsController extends Controller
{
    /** Platform commission applied to every paid session. */
    private const FEE_RATE = 0.15;

    public function __construct(private readonly ProviderAccess $access) {}

    public function index(Request $request): JsonResponse
    {
        $mentorId = $this->mentorId($request);

        $sessions = MentorSession::query()
            ->where('mentor_id', $mentorId)
            ->whereIn('status', ['completed', 'upcoming', 'confirmed'])
            ->with('student')
            ->latest('scheduled_at')
            ->limit(200)
            ->get();

        return response()->json([
            'data' => $sessions->map(fn (MentorSession $s) => $this->row($s))->values(),
        ]);
    }

    public function summary(Request $request): JsonResponse
    {
        $mentorId = $this->mentorId($request);

        $sessions = MentorSession::where('mentor_id', $mentorId)->get();

        $net = fn ($collection) => round($collection->sum(fn ($s) => ($s->price_cents ?? 0) * (1 - self::FEE_RATE)) / 100, 2);

        $paid = $sessions->where('payment_status', 'paid');
        $pending = $sessions->whereIn('payment_status', ['pending', null]);
        $monthStart = now()->startOfMonth();

        $monthly = collect(range(5, 0))->map(function (int $back) use ($sessions) {
            $start = now()->startOfMonth()->subMonths($back);
            $end = (clone $start)->endOfMonth();
            $slice = $sessions->filter(fn ($s) => $s->scheduled_at && $s->scheduled_at->between($start, $end));

            return [
                'month' => $start->format('M'),
                'value' => round($slice->sum(fn ($s) => ($s->price_cents ?? 0) * (1 - self::FEE_RATE)) / 100, 2),
            ];
        })->values();

        return response()->json([
            'data' => [
                'available' => $net($paid),
                'pending' => $net($pending),
                'this_month' => $net($sessions->filter(fn ($s) => $s->scheduled_at && $s->scheduled_at >= $monthStart)),
                'lifetime' => $net($paid),
                'fee_rate' => self::FEE_RATE,
                'monthly' => $monthly,
            ],
        ]);
    }

    private function row(MentorSession $s): array
    {
        $gross = ($s->price_cents ?? 0) / 100;
        $fee = round($gross * self::FEE_RATE, 2);

        return [
            'id' => $s->id,
            'student' => $s->student?->name ?? 'Student',
            'service' => ($s->type === 'zoom' ? 'Zoom call' : 'Chat').' · '.($s->topic ?? 'Session'),
            'type' => $s->type,
            'amount' => round($gross, 2),
            'fee' => $fee,
            'net' => round($gross - $fee, 2),
            'date' => optional($s->scheduled_at)->toDateString(),
            'status' => $s->payment_status === 'paid' ? 'Paid' : 'Pending',
        ];
    }

    private function mentorId(Request $request): int
    {
        $user = $request->user();
        abort_unless($user && in_array($user->role, ['mentor', 'admin'], true), 403, 'Mentor access required.');
        $this->access->assertActive($user);

        return $user->id;
    }
}
