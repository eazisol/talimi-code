<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\MentorSession;
use App\Services\CommissionCalculator;
use App\Services\ProviderAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MentorEarningsController extends Controller
{
    /** Platform commission applied to every paid session. */

    /** Session statuses that count towards earnings. */
    private const EARNING_STATUSES = ['completed', 'upcoming'];

    public function __construct(private readonly ProviderAccess $access) {}

    public function index(Request $request): JsonResponse
    {
        $this->calculator = null; // fresh setting per request
        $mentorId = $this->mentorId($request);

        $sessions = MentorSession::query()
            ->where('mentor_id', $mentorId)
            ->whereIn('status', self::EARNING_STATUSES)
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
        $this->calculator = null; // fresh setting per request
        $mentorId = $this->mentorId($request);

        // Only sessions that were accepted (upcoming) or delivered (completed) can earn;
        // pending requests, declined and cancelled sessions never count.
        $sessions = MentorSession::where('mentor_id', $mentorId)
            ->whereIn('status', self::EARNING_STATUSES)
            ->get();

        $net = fn ($collection) => $collection->sum(fn ($s) => $this->netCents($s)) / 100;

        $paid = $sessions->where('payment_status', 'paid');
        // B-30: "Pending" is money for sessions already delivered but not yet paid; accepted sessions still in the
        // future are reported separately as "expected" so they are not mistaken for unpaid work.
        $pending = $sessions->where('status', 'completed')->where('payment_status', '!=', 'paid');
        $expected = $sessions->where('status', 'upcoming')->where('payment_status', '!=', 'paid');
        $monthStart = now()->startOfMonth();
        $monthEnd = now()->endOfMonth();

        $monthly = collect(range(5, 0))->map(function (int $back) use ($sessions, $net) {
            $start = now()->startOfMonth()->subMonths($back);
            $end = (clone $start)->endOfMonth();
            $slice = $sessions->filter(fn ($s) => $s->scheduled_at && $s->scheduled_at->between($start, $end));

            return [
                'month' => $start->format('M'),
                'value' => round($net($slice), 2),
            ];
        })->values();

        return response()->json([
            'data' => [
                'available' => round($net($paid), 2),
                'pending' => round($net($pending), 2),
                'expected' => round($net($expected), 2),
                'labels' => config('platform.earnings_labels'),
                // X-2: month-to-date counts COMPLETED sessions only; accepted sessions still ahead (or not yet completed) are "expected".
                'this_month' => round($net($sessions->where('status', 'completed')->filter(fn ($s) => $s->scheduled_at && $s->scheduled_at->between($monthStart, $monthEnd))), 2),
                'expected_this_month' => round($net($sessions->where('status', 'upcoming')->where('payment_status', '!=', 'paid')->filter(fn ($s) => $s->scheduled_at && $s->scheduled_at->between($monthStart, $monthEnd))), 2),
                'lifetime' => round($net($paid), 2),
                'fee_rate' => $this->commission()->describe()['model'] === 'percentage' ? $this->commission()->describe()['percentage_rate'] : null,
                'commission' => $this->commission()->describe(),
                'monthly' => $monthly,
            ],
        ]);
    }

    /** Fee is rounded per session (to the cent) so summary totals always equal the sum of the listed rows. */
    private function netCents(MentorSession $s): int
    {
        $gross = (int) ($s->price_cents ?? 0);

        return $this->commission()->netCents($gross);
    }

    private function row(MentorSession $s): array
    {
        $grossCents = (int) ($s->price_cents ?? 0);
        $gross = $grossCents / 100;
        $fee = $this->commission()->feeCents($grossCents) / 100;

        return [
            'id' => $s->id,
            'student' => $s->student?->name ?? 'Student',
            // E-3 / X-5: the service name is built in the UI language from these two fields; `service` stays for old clients.
            'service' => ($s->type === 'zoom' ? 'Video session' : 'Chat question').' · '.($s->topic ?? 'Session'),
            'type' => $s->type,
            'topic' => $s->topic,
            'amount' => round($gross, 2),
            'fee' => $fee,
            'net' => round($gross - $fee, 2),
            'date' => optional($s->scheduled_at)->toDateString(),
            'status' => $s->payment_status === 'paid' ? 'Paid' : ($s->status === 'upcoming' ? ($s->scheduled_at && $s->scheduled_at->copy()->addMinutes((int) ($s->duration_minutes ?? 30))->isPast() ? 'Awaiting completion' : 'Scheduled') : 'Pending'),
        ];
    }

    private ?CommissionCalculator $calculator = null;

    private function commission(): CommissionCalculator
    {
        return $this->calculator ??= CommissionCalculator::fromConfig();
    }

    private function mentorId(Request $request): int
    {
        $user = $request->user();
        abort_unless($user && in_array($user->role, ['mentor', 'admin'], true), 403, 'Mentor access required.');
        $this->access->assertActive($user);

        return $user->id;
    }
}
