<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\AdminAuditLog;
use App\Models\Plan;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Admin Panel > Plans: create, edit, duplicate, enable (activate), disable (back to draft) and archive plans.
 * Changing a plan never rewrites an existing subscription or order: those keep their own stored amounts. A paid plan can only be
 * activated once every supported currency has a price. Checkout stays disabled separately until a payment provider is approved.
 */
class AdminPlanController extends Controller
{
    private const STATUSES = ['draft', 'active', 'archived'];

    public function index(): JsonResponse
    {
        $plans = Plan::query()->withCount('subscriptions')->orderBy('sort_order')->orderBy('id')->get();

        return response()->json(['data' => $plans->map(fn (Plan $p) => $this->shape($p))]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request, null);
        $plan = Plan::create($data + ['status' => 'draft', 'price_cents' => 0, 'interval' => 'monthly', 'features' => []]);
        $this->audit($request, 'plan.create', $plan, null);

        return response()->json(['data' => $this->shape($plan->fresh())], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $plan = Plan::findOrFail($id);
        $before = $plan->only(['name', 'prices', 'status', 'features', 'trial_days', 'annual_discount_percent']);
        $plan->fill($this->validated($request, $plan));
        // A legacy active plan (priced only by its old single price) stays editable; the full-price rule applies once prices are entered.
        if ($request->has('prices') || $plan->isDirty('status')) {
            $this->assertActivatable($plan);
        }
        $plan->save();
        $this->audit($request, 'plan.update', $plan, $before);

        return response()->json(['data' => $this->shape($plan->fresh())]);
    }

    public function duplicate(Request $request, int $id): JsonResponse
    {
        $src = Plan::findOrFail($id);
        $copy = $src->replicate(['code']);
        $copy->code = $this->uniqueCode($src->code.'-copy');
        $copy->name = $src->name.' (copy)';
        $copy->status = 'draft';
        $copy->featured = false;
        $copy->save();
        $this->audit($request, 'plan.duplicate', $copy, ['from' => $src->id]);

        return response()->json(['data' => $this->shape($copy)], 201);
    }

    /** status: active (enable), draft (disable) or archived. */
    public function setStatus(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['status' => ['required', Rule::in(self::STATUSES)]]);
        $plan = Plan::findOrFail($id);
        if ($plan->code === 'free' && $data['status'] !== 'active') {
            throw ValidationException::withMessages(['status' => 'The Free plan is the fallback plan for every account and cannot be disabled or archived.']);
        }
        $before = ['status' => $plan->status];
        $plan->status = $data['status'];
        if ($before['status'] !== 'active') {
            $this->assertActivatable($plan);
        }
        $plan->save();
        $this->audit($request, 'plan.status', $plan, $before);

        return response()->json(['data' => $this->shape($plan->fresh())]);
    }

    private function validated(Request $request, ?Plan $plan): array
    {
        $on = $plan === null ? 'required' : 'sometimes';
        $data = $request->validate([
            'code' => [$plan ? 'prohibited' : 'required', 'string', 'max:40', 'regex:/^[a-z0-9-]+$/', 'unique:plans,code'],
            'name' => [$on, 'string', 'max:80'],
            'description' => ['sometimes', 'nullable', 'string', 'max:255'],
            'highlights' => ['sometimes', 'array', 'max:12'],
            'highlights.*' => ['string', 'max:120'],
            'translations' => ['sometimes', 'array'],
            'translations.ar' => ['sometimes', 'array'],
            'translations.he' => ['sometimes', 'array'],
            'translations.*.name' => ['sometimes', 'nullable', 'string', 'max:80'],
            'translations.*.description' => ['sometimes', 'nullable', 'string', 'max:255'],
            'translations.*.highlights' => ['sometimes', 'array', 'max:12'],
            'translations.*.highlights.*' => ['string', 'max:120'],
            'prices' => ['sometimes', 'array'],
            'prices.*.month' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'prices.*.year' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'trial_days' => ['sometimes', 'integer', 'min:0', 'max:90'],
            'trial_requires_card' => ['sometimes', 'boolean'],
            'annual_discount_percent' => ['sometimes', 'numeric', 'min:0', 'max:90'],
            'verified_student_discount_percent' => ['sometimes', 'numeric', 'min:0', 'max:90'],
            'community_access' => ['sometimes', 'boolean'],
            'audience' => ['sometimes', Rule::in(['student', 'provider'])],
            'featured' => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:1000'],
            'features' => ['sometimes', 'array'],
            'features.uploads_per_week' => ['sometimes', 'nullable', 'integer', 'min:-1', 'max:1000'],
            'features.uploads_per_month' => ['sometimes', 'nullable', 'integer', 'min:-1', 'max:10000'],
            'features.max_lecture_minutes' => ['sometimes', 'nullable', 'integer', 'min:-1', 'max:1000'],
            'features.document_ai_per_month' => ['sometimes', 'nullable', 'integer', 'min:-1', 'max:100000'],
            'features.ai_requests_per_month' => ['sometimes', 'nullable', 'integer', 'min:-1', 'max:100000'],
            'features.storage_mb' => ['sometimes', 'nullable', 'integer', 'min:-1', 'max:10000000'],
            'features.summaries_limit' => ['sometimes', 'nullable', 'integer', 'min:-1', 'max:100000'],
            'features.flashcards_perDeck' => ['sometimes', 'nullable', 'integer', 'min:-1', 'max:100000'],
        ]);
        // Only USD and ILS (the supported currencies) may carry a price.
        foreach (array_keys($data['prices'] ?? []) as $cur) {
            if (! in_array($cur, (array) config('billing.currencies'), true)) {
                throw ValidationException::withMessages(['prices' => 'Unsupported currency: '.$cur]);
            }
        }
        if (isset($data['features']) && $plan) {
            $data['features'] = array_filter($data['features'] + (array) $plan->features, fn ($v) => $v !== null); // keep unspecified limits
        }
        if ($plan === null && isset($data['features'])) {
            $data['features'] = array_filter($data['features'], fn ($v) => $v !== null);
        }

        return $data;
    }

    private function assertActivatable(Plan $plan): void
    {
        if ($plan->status !== 'active' || $plan->code === 'free') {
            return;
        }
        $paid = (int) ($plan->price_cents ?? 0) > 0 || ! empty($plan->prices);
        if (! $paid) {
            return; // a free-type plan needs no price
        }
        foreach ((array) config('billing.currencies') as $cur) {
            if (empty($plan->prices[$cur]['month']) || (int) $plan->prices[$cur]['month'] <= 0) {
                throw ValidationException::withMessages(['status' => 'Set a monthly price in '.$cur.' before activating this plan.']);
            }
        }
    }

    private function uniqueCode(string $base): string
    {
        $code = $base;
        for ($i = 2; Plan::where('code', $code)->exists(); $i++) {
            $code = $base.'-'.$i;
        }

        return $code;
    }

    private function audit(Request $request, string $action, Plan $plan, ?array $before): void
    {
        AdminAuditLog::create(['admin_id' => $request->user()->id, 'action' => $action, 'subject_type' => 'plan', 'subject_id' => $plan->id, 'before' => $before, 'after' => $plan->only(['code', 'name', 'status', 'prices', 'features'])]);
    }

    private function shape(Plan $p): array
    {
        return [
            'id' => $p->id, 'code' => $p->code, 'name' => $p->name, 'description' => $p->description, 'status' => $p->status,
            'highlights' => $p->highlights ?? [], 'translations' => $p->translations ?? new \stdClass(), 'prices' => $p->prices ?? new \stdClass(),
            'legacy_price_cents' => $p->price_cents, 'trial_days' => $p->trial_days, 'trial_requires_card' => $p->trial_requires_card,
            'annual_discount_percent' => $p->annual_discount_percent, 'verified_student_discount_percent' => $p->verified_student_discount_percent,
            'audience' => $p->audience ?: 'student', 'community_access' => $p->community_access, 'featured' => $p->featured, 'sort_order' => $p->sort_order, 'features' => $p->features ?? new \stdClass(),
            'subscribers' => $p->subscriptions_count ?? $p->subscriptions()->count(),
        ];
    }
}
