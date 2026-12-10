<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\AdminAuditLog;
use App\Models\AiPricingRate;
use App\Models\AiRequest;
use App\Models\InfrastructureExpense;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Admin Expenses: measured AI usage/cost. Costs come only from ai_requests rows priced by effective-dated rates the admin entered
 * from official pricing; rows without a rate are reported as `unknown` and are never estimated here. Infrastructure expenses are
 * manual, labeled entries only. Admin-only (route middleware).
 */
class AdminExpensesController extends Controller
{
    private function filtered(Request $request): Builder
    {
        $request->validate(['from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d']]);
        $q = AiRequest::query();
        if ($from = $request->query('from')) {
            $q->where('created_at', '>=', $from.' 00:00:00');
        }
        if ($to = $request->query('to')) {
            $q->where('created_at', '<=', $to.' 23:59:59');
        }
        foreach (['provider', 'feature', 'model', 'status', 'cost_status'] as $f) {
            if ($v = $request->query($f)) {
                $q->where($f, $v);
            }
        }
        if ($lecture = $request->query('lecture_id')) {
            $q->where('lecture_id', (int) $lecture);
        }

        return $q;
    }

    public function summary(Request $request): JsonResponse
    {
        $base = $this->filtered($request);
        $totals = (clone $base)->selectRaw("count(*) as requests, coalesce(sum(tokens_used),0) as tokens, coalesce(sum(input_tokens),0) as input_tokens, coalesce(sum(output_tokens),0) as output_tokens, coalesce(sum(thought_tokens),0) as thought_tokens, coalesce(sum(audio_seconds),0) as audio_seconds, sum(case when status != 'success' then 1 else 0 end) as failed")->first();

        $costs = (clone $base)->whereNotNull('cost_micros')->select('cost_currency', DB::raw('sum(cost_micros) as micros'))->groupBy('cost_currency')->get()
            ->mapWithKeys(fn ($r) => [$r->cost_currency => round($r->micros / 1_000_000, 6)]);

        $group = fn (string $col) => (clone $base)->select($col.' as key', DB::raw('count(*) as requests'), DB::raw('coalesce(sum(tokens_used),0) as tokens'),
            DB::raw('sum(cost_micros) as cost_micros'), DB::raw("sum(case when cost_status = 'unknown' then 1 else 0 end) as unpriced"))
            ->groupBy($col)->orderByDesc('requests')->get()
            ->map(fn ($r) => $r->setAttribute('cost_known', $r->cost_micros !== null)); // NULL = every request unpriced (unknown), never 0

        $period = fn (string $fmt) => (clone $base)->get(['created_at', 'cost_micros', 'cost_currency', 'tokens_used'])
            ->groupBy(fn ($r) => $r->created_at->format($fmt))->map(fn ($rows, $k) => [
                'period' => $k, 'requests' => $rows->count(), 'tokens' => $rows->sum('tokens_used'),
                'cost' => $rows->whereNotNull('cost_micros')->groupBy('cost_currency')->map(fn ($g) => round($g->sum('cost_micros') / 1_000_000, 6)),
            ])->sortKeys()->values();

        return response()->json(['data' => [
            'totals' => $totals, 'cost_by_currency' => $costs,
            'cost_status_counts' => (clone $base)->select('cost_status', DB::raw('count(*) as n'))->groupBy('cost_status')->pluck('n', 'cost_status'),
            'by_provider' => $group('provider'), 'by_feature' => $group('feature'), 'by_model' => $group('model'),
            'daily' => $period('Y-m-d'), 'weekly' => $period('o-\WW'), 'monthly' => $period('Y-m'),
            'infrastructure' => InfrastructureExpense::query()->orderByDesc('incurred_on')->limit(100)->get(),
            'note' => 'Costs are shown only where an effective official rate was entered; requests without one are "unknown" and are not estimated.',
        ]]);
    }

    public function records(Request $request): JsonResponse
    {
        $page = $this->filtered($request)->latest('id')->paginate(min(100, max(1, (int) $request->query('per_page', 50))));

        return response()->json(['data' => $page->items(), 'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()]);
    }

    public function export(Request $request): StreamedResponse
    {
        $cols = ['id', 'created_at', 'provider', 'model', 'feature', 'lecture_id', 'user_id', 'input_tokens', 'output_tokens', 'thought_tokens', 'tokens_used', 'audio_seconds', 'status', 'attempt', 'cost_micros', 'cost_currency', 'cost_status'];
        $q = $this->filtered($request)->orderBy('id');

        return response()->streamDownload(function () use ($q, $cols) {
            $out = fopen('php://output', 'w');
            fputcsv($out, $cols);
            $q->chunkById(500, function ($rows) use ($out, $cols) {
                foreach ($rows as $r) {
                    fputcsv($out, array_map(fn ($c) => self::csvSafe($r->{$c}), $cols));
                }
            });
            fclose($out);
        }, 'ai-expenses-'.now()->format('Ymd-His').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** Spreadsheet formula injection guard for text cells. */
    private static function csvSafe(mixed $v): mixed
    {
        return is_string($v) && $v !== '' && in_array($v[0], ['=', '+', '-', '@'], true) ? "'".$v : $v;
    }

    public function rates(): JsonResponse
    {
        return response()->json(['data' => AiPricingRate::orderByDesc('effective_from')->limit(200)->get()]);
    }

    /** Append-only: a price change is a NEW row with a later effective_from; past requests keep the rate that applied then. */
    public function storeRate(Request $request): JsonResponse
    {
        $data = $request->validate([
            'provider' => ['required', 'in:gemini,openai'], 'model' => ['required', 'string', 'max:120'],
            'unit' => ['required', 'in:input_token,output_token,audio_second,request'],
            'price_micros_per_million' => ['required', 'integer', 'min:0'], 'currency' => ['required', 'in:USD,ILS'],
            'status' => ['required', 'in:calculated,free_tier,estimated'], 'effective_from' => ['required', 'date'],
            'source_url' => ['nullable', 'url', 'max:300'], 'note' => ['nullable', 'string', 'max:500'],
        ]);
        $rate = AiPricingRate::create($data + ['created_by' => $request->user()->id]);
        AdminAuditLog::create(['admin_id' => $request->user()->id, 'action' => 'ai_rate.create', 'subject_type' => 'ai_rate', 'subject_id' => $rate->id, 'before' => null, 'after' => $data]);

        return response()->json(['data' => $rate], 201);
    }

    public function storeInfrastructure(Request $request): JsonResponse
    {
        $data = $request->validate([
            'label' => ['required', 'string', 'max:160'], 'category' => ['nullable', 'string', 'max:48'], 'amount_minor' => ['required', 'integer', 'min:0'],
            'currency' => ['required', 'in:USD,ILS'], 'incurred_on' => ['required', 'date'], 'source' => ['required', 'in:manual,verified_invoice'], 'note' => ['nullable', 'string', 'max:500'],
        ]);
        $row = InfrastructureExpense::create($data + ['created_by' => $request->user()->id]);
        AdminAuditLog::create(['admin_id' => $request->user()->id, 'action' => 'infrastructure_expense.create', 'subject_type' => 'infrastructure_expense', 'subject_id' => $row->id, 'before' => null, 'after' => $data]);

        return response()->json(['data' => $row], 201);
    }
}
