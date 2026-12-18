<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\LectureStatus;
use App\Http\Controllers\Controller;
use App\Models\ForumReport;
use App\Models\Lecture;
use App\Models\MentorProfile;
use App\Models\MentorSession;
use App\Models\Order;
use App\Models\Plan;
use App\Models\SessionReview;
use App\Models\AdminAuditLog;
use Illuminate\Support\Facades\DB;
use App\Models\Subscription;
use App\Models\Summary;
use App\Models\UsageCounter;
use App\Models\User;
use App\Services\LectureRetry;
use App\Services\NotificationService;
use App\Services\QueueHealth;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class AdminController extends Controller
{
    public function __construct(private readonly NotificationService $notifications) {}

    /** Dashboard KPIs, growth series and moderation queue. */
    public function stats(Request $request, QueueHealth $queue): JsonResponse
    {
        $this->authorizeAdmin($request);

        $monthStart = now()->startOfMonth();
        $health = $queue->snapshot();

        $growth = collect(range(5, 0))->map(function (int $back) {
            $start = now()->startOfMonth()->subMonths($back);
            $end = (clone $start)->endOfMonth();

            return [
                'month' => $start->format('M'),
                'value' => User::whereBetween('created_at', [$start, $end])->count(),
            ];
        })->values();

        $paidCents = Order::where('status', 'paid')
            ->where('created_at', '>=', $monthStart)
            ->sum('amount_cents');

        return response()->json([
            'data' => [
                'users_total' => User::count(),
                'users_new_this_month' => User::where('created_at', '>=', $monthStart)->count(),
                'mentors_active' => MentorProfile::where('is_listed', true)->count(),
                'mentors_pending' => MentorProfile::where('verification_status', 'pending')->count(),
                'mrr_cents' => (int) $paidCents,
                'sessions_total' => MentorSession::count(),
                'sessions_this_month' => MentorSession::where('created_at', '>=', $monthStart)->count(),
                'summaries_total' => Summary::count(),
                'growth' => $growth,
                // Real, secret-free platform status for the dashboard health card.
                'system' => [
                    'queue_healthy' => $health['healthy'],
                    'queue_message' => $health['message'],
                    'gemini_configured' => filled(config('services.gemini.api_key')),
                    'openai_configured' => filled(config('services.openai.api_key')),
                    'summary_provider' => (string) config('services.summary_model', 'gemini'),
                    'recordings_bytes' => (int) Lecture::sum('audio_size'),
                    'database_ok' => true, // this request just read it
                    // Never seen = unknown (the Scheduler may simply not be enabled yet); seen recently = running; seen long ago = stalled.
                    'scheduler' => $this->schedulerState(),
                    // Registry-driven provider health (admins with integrations.view only; statuses, no secrets).
                    'integrations' => app(\App\Integrations\Services\IntegrationAccess::class)->can($request->user(), 'integrations.view')
                        ? app(\App\Integrations\Services\IntegrationHealthService::class)->overview()
                        : null,
                ],
                'reports' => ForumReport::with('user')->latest()->limit(5)->get()->map(fn ($r) => [
                    'id' => $r->id,
                    'type' => ucfirst($r->target_type ?? 'thread'),
                    'detail' => $r->target_title ?? $r->reason,
                    'when' => optional($r->created_at)->diffForHumans(),
                    // raw values so the client can translate them (type/status/time are not display text)
                    'target_type' => $r->target_type ?? 'thread',
                    'created_at' => optional($r->created_at)?->toIso8601String(),
                    'status' => $r->status ?? 'open',
                ]),
            ],
        ]);
    }

    /** People list: students, mentors or admins. */
    public function users(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $role = $request->query('role', 'student');
        abort_unless(in_array($role, ['student', 'mentor', 'admin'], true), 422, 'Invalid role.');

        $query = User::query()->where('role', $role)->with(['college', 'major', 'mentorProfile']);

        if ($q = trim((string) $request->query('q'))) {
            $query->where(fn ($u) => $u->where('name', 'like', "%{$q}%")
                ->orWhere('email', 'like', "%{$q}%")
                ->orWhere('phone', 'like', "%{$q}%"));
        }
        if ($status = $request->query('status')) {
            $query->where('status', in_array($status, ['active', 'deactivated'], true) ? $status : 'suspended');
        }
        if ($from = $request->query('from')) {
            $query->whereDate('created_at', '>=', $from);
        }
        if ($to = $request->query('to')) {
            $query->whereDate('created_at', '<=', $to);
        }

        $users = $query->latest('id')->paginate(min(200, (int) $request->query('per_page', 50)));

        $userIds = collect($users->items())->pluck('id');

        $planByUser = Subscription::whereIn('user_id', $userIds)
            ->where('status', 'active')
            ->with('plan')
            ->get()
            ->keyBy('user_id');

        // Read-only: never firstOrCreate here, or simply listing users would
        // write a counter row for every account on the page.
        $usageByUser = UsageCounter::whereIn('user_id', $userIds)
            ->where('period', now()->format('Y-m'))
            ->get()
            ->keyBy('user_id');

        return response()->json([
            'data' => collect($users->items())->map(fn (User $u) => $this->personPayload(
                $u,
                $planByUser->get($u->id)?->plan,
                $usageByUser->get($u->id)?->uploads_used ?? 0,
            )),
            'current_page' => $users->currentPage(),
            'last_page' => $users->lastPage(),
            'total' => $users->total(),
        ]);
    }

    public function storeUser(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'unique:users,email'],
            'phone' => ['nullable', 'string', 'max:40'],
            'role' => ['required', 'in:student,mentor,admin'],
            'country' => ['nullable', 'string', 'max:120'],
            'password' => ['nullable', 'string', 'min:8'],
            'status' => ['nullable', 'in:active,suspended'],
        ]);

        $user = User::create([
            ...$data,
            'password' => Hash::make($data['password'] ?? str()->random(16)),
            'status' => $data['status'] ?? 'active',
        ]);

        return response()->json(['data' => $this->personPayload($user)], 201);
    }

    public function updateUser(Request $request, int $id): JsonResponse
    {
        $this->authorizeAdmin($request);

        $user = User::findOrFail($id);
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:120'],
            'email' => ['sometimes', 'email', 'unique:users,email,'.$user->id],
            'phone' => ['sometimes', 'nullable', 'string', 'max:40'],
            'country' => ['sometimes', 'nullable', 'string', 'max:120'],
            'role' => ['sometimes', 'in:student,mentor,admin'],
            'status' => ['sometimes', 'in:active,suspended'],
            'suspension_reason' => ['sometimes', 'nullable', 'string', 'max:500'],
            'suspended_until' => ['sometimes', 'nullable', 'date', 'after:now'],
            'provider_plan_active' => ['sometimes', 'boolean'],
            'plan_code' => ['sometimes', 'string', 'exists:plans,code'],
        ]);

        $planCode = $data['plan_code'] ?? null;
        unset($data['plan_code']);
        $reason = $data['suspension_reason'] ?? null;
        $until = $data['suspended_until'] ?? null;
        unset($data['suspension_reason'], $data['suspended_until']);
        $planActive = $data['provider_plan_active'] ?? null;
        unset($data['provider_plan_active']);

        $roleChanges = array_key_exists('role', $data) && $data['role'] !== $user->role;
        $statusChanges = array_key_exists('status', $data) && $data['status'] !== $user->status;

        // An admin may not change their own role or status: it is how a platform
        // ends up with nobody able to administer it.
        abort_if(
            $user->id === $request->user()->id && ($roleChanges || $statusChanges),
            422,
            'You cannot change your own role or status.',
        );

        // Never demote or suspend the last active administrator.
        $losesAdminAccess = $roleChanges && $data['role'] !== 'admin'
            || $statusChanges && $data['status'] === 'suspended';
        abort_if(
            $losesAdminAccess && $this->isLastActiveAdmin($user),
            422,
            'You cannot demote or suspend the last active administrator.',
        );

        $before = ['status' => $user->status, 'suspension_reason' => $user->suspension_reason, 'suspended_until' => $user->suspended_until?->toIso8601String()];
        $user->update($data);

        // QA B-37: suspending records why and (optionally) until when; reinstating clears both. Always a manual admin decision.
        if ($statusChanges) {
            $user->forceFill($user->status === 'suspended'
                ? ['suspension_reason' => $reason, 'suspended_until' => $until]
                : ['suspension_reason' => null, 'suspended_until' => null])->save();
            AdminAuditLog::create([
                'admin_id' => $request->user()->id, 'action' => $user->status === 'suspended' ? 'user.suspended' : 'user.reinstated',
                'subject_type' => 'user', 'subject_id' => $user->id, 'before' => $before,
                'after' => ['status' => $user->status, 'suspension_reason' => $user->suspension_reason, 'suspended_until' => $user->suspended_until?->toIso8601String()],
            ]);
        }

        // A suspension must take effect immediately: revoke every issued token
        // (including any impersonation token) so no session outlives it.
        if ($statusChanges && $user->status === 'suspended') {
            $user->tokens()->delete();
        }

        // QA C-07: an admin can change a user's plan. Persisted as a real subscription, validated against the plans table and
        // written to the admin audit log (before / after). No payment is created or processed.
        if ($planCode !== null) {
            $this->changePlan($user, $planCode, $request->user());
        }

        // The provider plan is an admin-only entitlement, never mass-assigned.
        if ($planActive !== null && $planActive !== (bool) $user->provider_plan_active) {
            $user->forceFill([
                'provider_plan_active' => $planActive,
                'provider_plan_activated_at' => $planActive ? now() : null,
            ])->save();

            if ($planActive) {
                $this->notifications->providerPlanActivated($user, $request->user());
            }
        }

        return response()->json(['data' => $this->personPayload($user->fresh())]);
    }

    private function schedulerState(): string
    {
        $beat = \Illuminate\Support\Facades\Cache::get('scheduler.heartbeat');
        if (! $beat) {
            return 'unknown';
        }

        return (now()->timestamp - (int) $beat) <= 300 ? 'running' : 'stalled';
    }

    private function changePlan(User $user, string $planCode, User $admin): void
    {
        $current = $user->currentPlan();
        if ($current?->code === $planCode) {
            return;
        }
        $target = Plan::where('code', $planCode)->firstOrFail();

        DB::transaction(function () use ($user, $target, $current, $admin) {
            Subscription::where('user_id', $user->id)->where('status', 'active')->update(['status' => 'canceled', 'ends_at' => now()]);
            if ($target->code !== 'free') {
                Subscription::create([
                    'user_id' => $user->id, 'plan_id' => $target->id, 'status' => 'active', 'started_at' => now(), 'external_ref' => 'admin:'.$admin->id,
                ]);
            }
            AdminAuditLog::create([
                'admin_id' => $admin->id, 'action' => 'user.plan_changed', 'subject_type' => 'user', 'subject_id' => $user->id,
                'before' => ['plan' => $current?->code], 'after' => ['plan' => $target->code],
            ]);
        });
    }

    public function destroyUser(Request $request, int $id): JsonResponse
    {
        $this->authorizeAdmin($request);
        abort_if($request->user()->id === $id, 422, 'You cannot delete your own account.');

        $user = User::findOrFail($id);
        abort_if($this->isLastActiveAdmin($user), 422, 'You cannot delete the last active administrator.');

        $user->tokens()->delete();
        $user->delete();

        return response()->json(['data' => ['deleted' => true]]);
    }

    /** True when this user is an active admin and no other active admin exists. */
    private function isLastActiveAdmin(User $user): bool
    {
        if ($user->role !== 'admin' || $user->status !== 'active') {
            return false;
        }

        return ! User::where('role', 'admin')
            ->where('status', 'active')
            ->where('id', '!=', $user->id)
            ->exists();
    }

    /**
     * Zero a user's upload/summary allowance for the current month so they can
     * keep working before their plan rolls over.
     */
    public function resetUserUsage(Request $request, int $id): JsonResponse
    {
        $this->authorizeAdmin($request);

        $user = User::findOrFail($id);
        $previous = $user->resetCurrentUsage();

        // Only tell the user when it actually freed something up.
        if ($previous > 0) {
            $this->notifications->create(
                $user,
                'usage.reset',
                'Your upload allowance was reset',
                'You can record and summarize lectures again this month.',
                '/record',
                ['period' => now()->format('Y-m'), 'previous_uploads_used' => $previous],
                $request->user(),
            );
        }

        return response()->json([
            'data' => $this->personPayload($user->fresh()),
            'meta' => ['previous_uploads_used' => $previous],
        ]);
    }

    /**
     * Lectures that never produced a summary — failed, or stuck part-way. These
     * are invisible on the summaries screen, which lists Summary rows only.
     */
    public function unprocessedLectures(Request $request, LectureRetry $retry, QueueHealth $queue): JsonResponse
    {
        $this->authorizeAdmin($request);

        $query = Lecture::query()
            ->with(['user:id,name,email', 'course:id,name'])
            ->doesntHave('summary')
            ->where('status', '!=', LectureStatus::Ready->value);

        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }
        if ($q = trim((string) $request->query('q'))) {
            $query->where(fn ($l) => $l->where('title', 'like', "%{$q}%")
                ->orWhereHas('user', fn ($u) => $u->where('name', 'like', "%{$q}%")
                    ->orWhere('email', 'like', "%{$q}%")));
        }

        $lectures = $query->latest('id')->paginate(min(200, (int) $request->query('per_page', 50)));

        return response()->json([
            'data' => [
                'rows' => collect($lectures->items())->map(fn (Lecture $l) => [
                    'id' => $l->id,
                    'title' => $l->title,
                    'student' => $l->user?->name ?? 'Unknown',
                    'student_email' => $l->user?->email,
                    'course' => $l->course?->name ?? '—',
                    'status' => $l->status->value,
                    'progress' => $l->progressPercent(),
                    'progress_stage' => $l->progress_stage,
                    'processing_state' => $l->processingState(),
                    'started_at' => optional($l->processing_started_at)->toIso8601String(),
                    'heartbeat_at' => optional($l->heartbeat_at)->toIso8601String(),
                    'failure_reason' => $l->failure_reason,
                    'stalled' => $retry->isStalled($l),
                    'can_retry' => $retry->canRetry($l),
                    'retry_blocked_reason' => $retry->blockReason($l),
                    'has_audio' => (bool) $l->audio_path,
                    'created_at' => optional($l->created_at)->toIso8601String(),
                    'updated_at' => optional($l->updated_at)->toIso8601String(),
                ]),
                'counts' => Lecture::doesntHave('summary')
                    ->where('status', '!=', LectureStatus::Ready->value)
                    ->selectRaw('status, count(*) as total')
                    ->groupBy('status')
                    ->pluck('total', 'status'),
                'queue' => $queue->snapshot(),
                'current_page' => $lectures->currentPage(),
                'last_page' => $lectures->lastPage(),
                'total' => $lectures->total(),
            ],
        ]);
    }

    /** Platform-wide orders. */
    public function orders(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $query = Order::query()->with(['user', 'plan', 'session.mentor', 'refunds']);

        foreach (['status', 'kind', 'currency', 'mode', 'provider'] as $f) {
            if ($v = $request->query($f)) {
                $query->where($f, $v);
            }
        }
        if ($from = $request->query('from')) {
            $query->whereDate('created_at', '>=', $from);
        }
        if ($to = $request->query('to')) {
            $query->whereDate('created_at', '<=', $to);
        }
        if ($q = trim((string) $request->query('q'))) {
            $query->where(fn ($o) => $o->where('provider_ref', 'like', "%{$q}%")
                ->orWhereHas('user', fn ($u) => $u->where('name', 'like', "%{$q}%")->orWhere('email', 'like', "%{$q}%")));
        }

        $orders = $query->latest('id')->paginate(min(200, (int) $request->query('per_page', 50)));

        return response()->json([
            'data' => collect($orders->items())->map(fn (Order $o) => [
                'id' => $o->id,
                'reference' => $o->provider_ref ?? 'ORD-'.str_pad((string) $o->id, 5, '0', STR_PAD_LEFT),
                'buyer' => $o->user?->name ?? 'Unknown',
                'buyer_email' => $o->user?->email,
                'item' => $o->plan?->name ? $o->plan->name.' plan' : 'Purchase',
                'type' => $o->kind === 'session' ? 'Session' : 'Subscription',
                'amount' => round($o->amount_cents / 100, 2),
                'detail' => \App\Services\Stripe\OrderPresenter::present($o, true),
                'currency' => $o->currency,
                'status' => ucfirst($o->status),
                'date' => optional($o->created_at)->toDateString(),
            ]),
            'current_page' => $orders->currentPage(),
            'last_page' => $orders->lastPage(),
            'total' => $orders->total(),
            'totals' => [
                'paid_cents' => (int) Order::where('status', 'paid')->sum('amount_cents'),
                'pending' => Order::where('status', 'pending')->count(),
                'failed' => Order::where('status', 'failed')->count(),
            ],
        ]);
    }

    /** Summaries across all users (moderation view). */
    public function summaries(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $query = Summary::query()->with(['lecture.user', 'lecture.course']);

        if ($q = trim((string) $request->query('q'))) {
            $query->where(fn ($s) => $s->where('title', 'like', "%{$q}%")
                ->orWhereHas('lecture.user', fn ($u) => $u->where('name', 'like', "%{$q}%")));
        }

        $summaries = $query->latest('id')->paginate(min(200, (int) $request->query('per_page', 50)));

        return response()->json([
            'data' => collect($summaries->items())->map(fn (Summary $s) => $this->summaryRow($s)),
            'current_page' => $summaries->currentPage(),
            'last_page' => $summaries->lastPage(),
            'total' => $summaries->total(),
        ]);
    }

    public function summary(Request $request, int $id): JsonResponse
    {
        $this->authorizeAdmin($request);

        $summary = Summary::with(['lecture.user', 'lecture.course'])->findOrFail($id);

        return response()->json([
            'data' => [
                ...$this->summaryRow($summary),
                'content_markdown' => $summary->content_markdown,
                'content_html' => \App\Support\SummaryImageUrls::sign($summary->content_html, (int) $summary->id, 60),
                'language' => $summary->language,
            ],
        ]);
    }

    public function destroySummary(Request $request, int $id): JsonResponse
    {
        $this->authorizeAdmin($request);

        Summary::findOrFail($id)->delete();

        return response()->json(['data' => ['deleted' => true]]);
    }

    /** Session reviews (platform reviews + per-session feedback). */
    public function reviews(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $query = SessionReview::query()->with(['student', 'mentorProfile.user', 'session']);

        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }
        if ($q = trim((string) $request->query('q'))) {
            $query->where(fn ($r) => $r->where('comment', 'like', "%{$q}%")
                ->orWhereHas('student', fn ($u) => $u->where('name', 'like', "%{$q}%")));
        }

        $reviews = $query->latest('id')->paginate(min(200, (int) $request->query('per_page', 50)));

        return response()->json([
            'data' => collect($reviews->items())->map(fn (SessionReview $r) => [
                'id' => $r->id,
                'student' => $r->student?->name ?? 'Student',
                'mentor' => $r->mentorProfile?->user?->name ?? 'Mentor',
                'field' => $r->mentorProfile?->field,
                'rating' => $r->rating,
                'text' => $r->comment,
                'tags' => $r->tags ?? [],
                'topic' => $r->session?->topic,
                'type' => $r->session?->type,
                'status' => ucfirst($r->status ?? 'published'),
                'date' => optional($r->created_at)->toDateString(),
            ]),
            'current_page' => $reviews->currentPage(),
            'last_page' => $reviews->lastPage(),
            'total' => $reviews->total(),
        ]);
    }

    public function updateReview(Request $request, int $id): JsonResponse
    {
        $this->authorizeAdmin($request);

        $data = $request->validate([
            'status' => ['required', 'in:published,archived,flagged'],
        ]);

        $review = SessionReview::findOrFail($id);
        // PROVIDER-R-1: ruling on a reported review (re-publish or archive) closes it to further provider reports.
        if ($review->status === 'flagged' && $data['status'] !== 'flagged') {
            $data['admin_reviewed_at'] = now();
        }
        $review->update($data);
        $this->recalculateRating($review->mentor_profile_id);

        return response()->json(['data' => ['id' => $review->id, 'status' => ucfirst($review->status)]]);
    }

    public function destroyReview(Request $request, int $id): JsonResponse
    {
        $this->authorizeAdmin($request);

        $review = SessionReview::findOrFail($id);
        $profileId = $review->mentor_profile_id;
        $review->delete();
        $this->recalculateRating($profileId);

        return response()->json(['data' => ['deleted' => true]]);
    }

    /** Keep the mentor's public rating in step with moderation (published reviews only). */
    private function recalculateRating(int $profileId): void
    {
        $rows = SessionReview::where('mentor_profile_id', $profileId)->where('status', 'published');
        \App\Models\MentorProfile::whereKey($profileId)->update([
            'rating_avg' => round((float) $rows->avg('rating'), 2),
            'rating_count' => (clone $rows)->count(),
        ]);
    }

    private function summaryRow(Summary $s): array
    {
        $words = str_word_count(strip_tags((string) ($s->content_html ?: $s->content_markdown)));

        return [
            'id' => $s->id,
            'title' => $s->title,
            'student' => $s->lecture?->user?->name ?? 'Unknown',
            'course' => $s->lecture?->course?->name ?? '—',
            'field' => $s->lecture?->course?->name ?? '—',
            'words' => $words,
            'status' => 'Published',
            'date' => optional($s->created_at)->toDateString(),
        ];
    }

    /**
     * @param  Plan|null  $plan  Active plan, preloaded by the caller when listing.
     * @param  int|null  $uploadsUsed  This month's count, preloaded when listing.
     */
    private function personPayload(User $u, ?Plan $plan = null, ?int $uploadsUsed = null): array
    {
        $initials = collect(explode(' ', trim($u->name)))
            ->filter()->take(2)->map(fn ($p) => mb_strtoupper(mb_substr($p, 0, 1)))->implode('');

        $plan ??= $u->currentPlan();
        $quota = app(\App\Services\UploadQuota::class);
        $weeklyLimit = $quota->weeklyLimit($u);
        if ($weeklyLimit !== null) {
            // Free plan: 3 lectures per week
            $limit = $weeklyLimit;
            $uploadsUsed = $quota->weeklyUsed($u);
        } else {
            $uploadsUsed ??= (int) (UsageCounter::where('user_id', $u->id)
                ->where('period', now()->format('Y-m'))
                ->value('uploads_used') ?? 0);
            $limit = (int) ($plan?->features['uploads_per_month'] ?? 3);
        }

        return [
            'id' => $u->id,
            'name' => $u->name,
            'email' => $u->email,
            'phone' => $u->phone ?? '—',
            'initials' => $initials ?: 'U',
            'role' => $u->role,
            'joined' => optional($u->created_at)->toDateString(),
            'active' => $u->status === 'active',
            'subscription' => $plan?->name ?? 'Free',
            'plan_code' => $plan?->code ?? 'free',
            'uploads_used' => $uploadsUsed,
            'uploads_limit' => $limit,
            // Null means unlimited — the UI shows "∞" rather than a number.
            'uploads_remaining' => $limit < 0 ? null : max(0, $limit - $uploadsUsed),
            'field' => $u->major?->name ?? $u->mentorProfile?->field,
            'university' => $u->college?->name ?? $u->mentorProfile?->university,
            'location' => $u->country,
            'level' => $u->level,
            'rating' => $u->mentorProfile?->rating_avg,
            'sessions' => $u->mentorProfile?->rating_count,
            'approval_status' => $u->mentorProfile?->verification_status
                ? ucfirst($u->mentorProfile->verification_status)
                : null,
            'mentor_profile_id' => $u->mentorProfile?->id,
            'provider_plan_active' => (bool) $u->provider_plan_active,
            'suspension_reason' => $u->suspension_reason,
            'suspended_until' => $u->suspended_until?->toIso8601String(),
        ];
    }

    /** Session feedback stream with auto-flag reasons for moderation. */
    public function feedbacks(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $reviews = SessionReview::query()
            ->with(['student', 'mentorProfile.user', 'session'])
            ->latest('id')
            ->limit(min(300, (int) $request->query('limit', 200)))
            ->get();

        $complaints = [];
        foreach ($reviews as $r) {
            $mentor = $r->mentorProfile?->user?->name ?? 'Mentor';
            $recommend = $r->recommend ?? ($r->rating >= 4);
            if (! $recommend || $r->rating <= 2) {
                $complaints[$mentor] = ($complaints[$mentor] ?? 0) + 1;
            }
        }

        $rows = $reviews->map(function (SessionReview $r) use ($complaints) {
            $mentor = $r->mentorProfile?->user?->name ?? 'Mentor';
            $student = $r->student?->name ?? 'Student';
            $comment = (string) ($r->comment ?? '');
            $recommend = $r->recommend ?? ($r->rating >= 4);
            $repeat = $complaints[$mentor] ?? 0;

            $reasons = [];
            if ($r->rating <= 2 && trim($comment) !== '') {
                $reasons[] = 'Low rating with text';
            }
            if ($repeat >= 2) {
                $reasons[] = 'Repeat complaints';
            }

            $initials = collect(preg_split('/\s+/', trim($student)))
                ->filter()->take(2)->map(fn ($p) => mb_strtoupper(mb_substr($p, 0, 1)))->implode('');

            return [
                'id' => $r->id,
                'student' => $student,
                'student_initials' => $initials ?: 'S',
                'mentor' => $mentor,
                'mentor_profile_id' => $r->mentor_profile_id,
                'mentor_user_id' => $r->mentorProfile?->user_id,
                'mentor_suspended' => $r->mentorProfile?->user?->status === 'suspended',
                'topic' => $r->session?->topic ?? 'Session',
                'type' => $r->session?->type ?? 'zoom',
                'rating' => $r->rating,
                'recommend' => $recommend,
                'comment' => $comment,
                'date' => optional($r->created_at)->toDateString(),
                'reasons' => $reasons,
                'repeat_count' => $repeat,
            ];
        })->values();

        $total = $rows->count();

        return response()->json([
            'data' => $rows,
            'stats' => [
                'total' => $total,
                'flagged' => $rows->filter(fn ($r) => count($r['reasons']) > 0)->count(),
                'avg_rating' => $total ? round($rows->avg('rating'), 1) : null,
                'recommend_pct' => $total ? (int) round($rows->where('recommend', true)->count() / $total * 100) : 0,
            ],
        ]);
    }

    private function authorizeAdmin(Request $request): void
    {
        abort_unless($request->user()?->role === 'admin', 403, 'Admin access required.');
    }
}
