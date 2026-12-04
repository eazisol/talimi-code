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
}
