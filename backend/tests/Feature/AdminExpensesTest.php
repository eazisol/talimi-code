<?php

namespace Tests\Feature;

use App\Models\AiPricingRate;
use App\Models\AiRequest;
use App\Models\User;
use App\Services\AiUsageRecorder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminExpensesTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::create(['name' => 'A', 'email' => 'a@example.com', 'password' => 'password', 'role' => 'admin']);
    }

    public function test_without_a_rate_cost_is_unknown_and_never_invented(): void
    {
        app(AiUsageRecorder::class)->record('gemini', 'gemini-x', 'summarize', null, 1200, ['input' => 1000, 'output' => 500]);
        $r = AiRequest::first();
        $this->assertSame('unknown', $r->cost_status);
        $this->assertNull($r->cost_micros);
        $this->assertSame(1500, $r->tokens_used);
    }

    public function test_rates_are_effective_dated_and_not_applied_retroactively(): void
    {
        $this->travelTo(now()->subDays(10));
        app(AiUsageRecorder::class)->record('gemini', 'gemini-x', 'summarize', null, 10, ['input' => 1000, 'output' => 0]); // before any rate
        $this->travelBack();

        AiPricingRate::create(['provider' => 'gemini', 'model' => 'gemini-x', 'unit' => 'input_token', 'price_micros_per_million' => 2_000_000, 'currency' => 'USD', 'status' => 'calculated', 'effective_from' => now()->subDay()]);
        app(AiUsageRecorder::class)->record('gemini', 'gemini-x', 'summarize', null, 10, ['input' => 1000, 'output' => 0]);

        $rows = AiRequest::orderBy('id')->get();
        $this->assertSame('unknown', $rows[0]->cost_status);
        $this->assertSame('calculated', $rows[1]->cost_status);
        $this->assertSame(2000, $rows[1]->cost_micros); // 1000 tokens x $2 / 1M = $0.002
        $this->assertSame('USD', $rows[1]->cost_currency);
    }

    public function test_thinking_tokens_are_billed_at_the_output_rate(): void
    {
        foreach (['input_token' => 750_000, 'output_token' => 3_750_000] as $unit => $price) {
            AiPricingRate::create(['provider' => 'gemini', 'model' => 'gemini-x', 'unit' => $unit, 'price_micros_per_million' => $price, 'currency' => 'USD', 'status' => 'calculated', 'effective_from' => now()->subDay()]);
        }
        // Measured 2026-12-08 (quiz): input 1281, output 739, reported total 5259 => 3239 thinking tokens billed as output.
        app(AiUsageRecorder::class)->record('gemini', 'gemini-x', 'generateQuizQuestions', null, 10, ['input' => 1281, 'output' => 739, 'total' => 5259]);
        // No input/output split reported: nothing can be split, so the old behaviour (unknown thinking) must not invent tokens.
        app(AiUsageRecorder::class)->record('gemini', 'gemini-x', 'summarize', null, 10, ['input' => 1000, 'output' => 0]);

        $rows = AiRequest::orderBy('id')->get();
        $this->assertSame((int) round((1281 * 0.75) + ((739 + 3239) * 3.75)), $rows[0]->cost_micros); // 15,878
        $this->assertSame(750, $rows[1]->cost_micros);
    }

    public function test_failed_calls_are_recorded_without_cost(): void
    {
        app(AiUsageRecorder::class)->record('gemini', 'unknown', 'transcribe', null, 0, ['status' => 'unavailable']);
        $this->assertDatabaseHas('ai_requests', ['status' => 'unavailable', 'cost_status' => 'unknown']);
    }

    public function test_summary_records_export_and_rates_are_admin_only_and_filtered(): void
    {
        $admin = $this->admin();
        $rec = app(AiUsageRecorder::class);
        $rec->record('gemini', 'm1', 'summarize', null, 5, ['input' => 10, 'output' => 5]);
        $rec->record('openai', 'm2', 'transcribe', null, 5, ['input' => 1, 'output' => 1, 'audio_seconds' => 60]);

        $this->actingAs($admin)->postJson('/api/v1/admin/expenses/rates', ['provider' => 'gemini', 'model' => 'm1', 'unit' => 'input_token', 'price_micros_per_million' => 1_000_000, 'currency' => 'USD', 'status' => 'calculated', 'effective_from' => now()->subDay()->toDateString(), 'source_url' => 'https://ai.google.dev/pricing'])->assertCreated();
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'ai_rate.create']);

        $s = $this->actingAs($admin)->getJson('/api/v1/admin/expenses/summary')->assertOk();
        $this->assertSame(2, $s->json('data.totals.requests'));
        $this->assertCount(2, $s->json('data.by_provider'));
        $this->assertNotEmpty($s->json('data.daily'));

        $this->actingAs($admin)->getJson('/api/v1/admin/expenses/records?provider=openai')->assertOk()->assertJsonPath('total', 1);
        $csv = $this->actingAs($admin)->get('/api/v1/admin/expenses/export?provider=gemini')->assertOk();
        $this->assertStringContainsString('provider', $csv->streamedContent());
        $this->assertStringContainsString('gemini', $csv->streamedContent());

        $student = User::create(['name' => 'S', 'email' => 's@example.com', 'password' => 'password']);
        foreach (['summary', 'records', 'export', 'rates'] as $p) {
            $this->actingAs($student)->getJson("/api/v1/admin/expenses/{$p}")->assertForbidden();
        }
        $this->actingAs($student)->postJson('/api/v1/admin/expenses/infrastructure', [])->assertForbidden();
    }

    public function test_infrastructure_entries_are_labeled_manual_records(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin)->postJson('/api/v1/admin/expenses/infrastructure', ['label' => 'VPS invoice', 'amount_minor' => 4500, 'currency' => 'USD', 'incurred_on' => '2026-12-01', 'source' => 'verified_invoice'])->assertCreated();
        $this->actingAs($admin)->postJson('/api/v1/admin/expenses/infrastructure', ['label' => 'x', 'amount_minor' => 1, 'currency' => 'EUR', 'incurred_on' => '2026-12-01', 'source' => 'manual'])->assertUnprocessable();
        $this->assertSame(1, $this->actingAs($admin)->getJson('/api/v1/admin/expenses/summary')->json('data.infrastructure') ? 1 : 0);
    }

    public function test_unpriced_usage_is_reported_as_unknown_not_zero(): void
    {
        app(AiUsageRecorder::class)->record('gemini', 'm1', 'summarize', null, 5, ['input' => 10, 'output' => 5]);
        $r = $this->actingAs($this->admin())->getJson('/api/v1/admin/expenses/summary')->assertOk();
        $this->assertNull($r->json('data.by_provider.0.cost_micros'));
        $this->assertFalse($r->json('data.by_provider.0.cost_known'));
        $this->assertSame(1, (int) $r->json('data.by_provider.0.unpriced'));
        $this->assertSame([], (array) $r->json('data.cost_by_currency')); // no fake 0.00 total
    }

    public function test_malformed_date_filters_are_refused(): void
    {
        $this->actingAs($this->admin(), 'sanctum');
        $this->getJson('/api/v1/admin/expenses/summary?from=garbage')->assertStatus(422);
        $this->getJson('/api/v1/admin/expenses/records?to=2026-13-45')->assertStatus(422);
        $this->getJson('/api/v1/admin/expenses/summary?from=2026-12-01&to=2026-12-03')->assertOk();
    }

    public function test_every_filter_narrows_summary_records_and_export_consistently(): void
    {
        $admin = $this->admin();
        $rec = app(AiUsageRecorder::class);
        AiPricingRate::create(['provider' => 'gemini', 'model' => 'm1', 'unit' => 'input_token', 'price_micros_per_million' => 1_000_000, 'currency' => 'USD', 'status' => 'calculated', 'effective_from' => now()->subYear()]);

        $this->travelTo(now()->subDays(20));
        $rec->record('gemini', 'm1', 'summarize', null, 1, ['input' => 100, 'output' => 10]);   // old, priced
        $this->travelBack();
        $rec->record('gemini', 'm1', 'quiz', null, 1, ['input' => 200, 'output' => 20, 'total' => 520]);          // priced, thinking 300
        $rec->record('gemini', 'm2', 'quiz', null, 1, ['input' => 300, 'output' => 30]);         // m2 has no rate: unknown
        $rec->record('openai', 'm3', 'transcribe', null, 1, ['status' => 'rate_limited']);         // failed, unknown
        $this->actingAs($admin);

        $count = fn (string $qs) => $this->getJson('/api/v1/admin/expenses/records?'.$qs)->assertOk()->json('total');
        $this->assertSame(4, $count(''));
        $this->assertSame(3, $count('provider=gemini'));
        $this->assertSame(1, $count('provider=openai'));
        $this->assertSame(2, $count('feature=quiz'));
        $this->assertSame(1, $count('feature=quiz&model=m1'));
        $this->assertSame(1, $count('status=rate_limited'));
        $this->assertSame(3, $count('status=success'));
        $this->assertSame(2, $count('cost_status=calculated'));
        $this->assertSame(2, $count('cost_status=unknown'));
        $this->assertSame(3, $count('from='.now()->subDays(2)->toDateString()));                 // excludes the 20-day-old row
        $this->assertSame(1, $count('to='.now()->subDays(10)->toDateString()));                  // only the 20-day-old row
        $this->assertSame(0, $count('provider=gemini&status=rate_limited'));                      // filters combine with AND

        // The summary totals and the CSV follow the same filter as the records list.
        $s = $this->getJson('/api/v1/admin/expenses/summary?provider=gemini&feature=quiz')->assertOk();
        $this->assertSame(2, (int) $s->json('data.totals.requests'));
        $this->assertSame(500, (int) $s->json('data.totals.input_tokens'));
        $this->assertSame(300, (int) $s->json('data.totals.thought_tokens'));
        $this->assertSame(1, (int) $s->json('data.by_provider.0.unpriced'));

        $csv = $this->get('/api/v1/admin/expenses/export?feature=quiz&model=m1')->assertOk()->streamedContent();
        $lines = array_values(array_filter(explode("\n", trim($csv))));
        $this->assertCount(2, $lines);                                                           // header + 1 row
        $this->assertStringContainsString('thought_tokens', $lines[0]);
        $this->assertStringContainsString('calculated', $lines[1]);
    }

    public function test_the_rate_in_force_at_the_time_of_the_request_is_the_one_used(): void
    {
        $mk = fn (string $from, int $price) => AiPricingRate::create(['provider' => 'gemini', 'model' => 'gemini-x', 'unit' => 'input_token', 'price_micros_per_million' => $price, 'currency' => 'USD', 'status' => 'calculated', 'effective_from' => $from]);
        $mk('2026-01-01 00:00:00', 750_000);
        $mk('2027-01-01 00:00:00', 1_500_000); // announced price change

        app(AiUsageRecorder::class)->record('gemini', 'gemini-x', 'summarize', null, 1, ['input' => 1_000_000, 'output' => 0]);
        $this->assertSame(750_000, AiRequest::latest('id')->first()->cost_micros);

        $this->travelTo(\Carbon\Carbon::parse('2027-01-02 10:00:00'));
        app(AiUsageRecorder::class)->record('gemini', 'gemini-x', 'summarize', null, 1, ['input' => 1_000_000, 'output' => 0]);
        $this->travelBack();
        $this->assertSame(1_500_000, AiRequest::latest('id')->first()->cost_micros);
        $this->assertSame(750_000, AiRequest::orderBy('id')->first()->cost_micros); // history is not re-priced
    }
}
