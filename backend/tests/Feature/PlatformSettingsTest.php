<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\UploadQuota;
use App\Settings\PlatformSettings;
use App\Settings\SettingsRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PlatformSettingsTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::create(['name' => 'A', 'email' => 'a@example.com', 'password' => 'password', 'role' => 'admin']);
    }

    public function test_defaults_apply_without_any_saved_row_and_seeding_is_idempotent(): void
    {
        PlatformSettings::flush();
        PlatformSettings::applyToConfig();
        $this->assertSame('sunday', config('services.lectures.week_starts_on'));
        $this->assertSame(1800, config('billing.vat_rate_bps'));
        $this->assertSame('inclusive', config('billing.vat_mode'));
        $s = app(PlatformSettings::class);
        $this->assertSame(count(SettingsRegistry::all()), $s->seedDefaults());
        $this->assertSame(0, $s->seedDefaults());
    }

    public function test_only_administrators_can_read_or_change_settings(): void
    {
        $student = User::create(['name' => 'S', 'email' => 's@example.com', 'password' => 'password', 'role' => 'student']);
        $this->actingAs($student)->getJson('/api/v1/admin/settings')->assertForbidden();
        $this->actingAs($student)->putJson('/api/v1/admin/settings/plans.week_starts_on', ['value' => 'monday'])->assertForbidden();
    }

    public function test_a_saved_value_is_validated_enforced_audited_and_survives_reload(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin)->putJson('/api/v1/admin/settings/plans.week_starts_on', ['value' => 'monday'])->assertOk()->assertJsonPath('data.version', 1);
        $this->assertSame('monday', config('services.lectures.week_starts_on'));

        // enforced by the real business code: the weekly allowance now renews on a Monday
        $quota = app(UploadQuota::class);
        $this->assertSame(1, $quota->weekStart(\Carbon\CarbonImmutable::parse('2026-12-09 12:00', 'Asia/Jerusalem'))->dayOfWeek);

        PlatformSettings::flush();
        config(['services.lectures.week_starts_on' => 'sunday']);
        PlatformSettings::applyToConfig();
        $this->assertSame('monday', config('services.lectures.week_starts_on'));
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'platform_setting.update']);

        $this->actingAs($admin)->putJson('/api/v1/admin/settings/plans.week_starts_on', ['value' => 'someday'])->assertStatus(422);
        $this->actingAs($admin)->putJson('/api/v1/admin/settings/payments.processing_fee_percent', ['value' => 99, 'confirm' => true])->assertStatus(422);
        $this->actingAs($admin)->putJson('/api/v1/admin/settings/nope.nothing', ['value' => 1])->assertStatus(422);
    }

    public function test_financial_changes_need_confirmation_and_can_be_scheduled_without_changing_today(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin)->putJson('/api/v1/admin/settings/payments.vat_rate_percent', ['value' => 17])->assertStatus(422)->assertJsonValidationErrors('confirm');
        $this->assertSame(1800, config('billing.vat_rate_bps'));

        $this->actingAs($admin)->putJson('/api/v1/admin/settings/payments.vat_rate_percent', ['value' => 17, 'confirm' => true, 'effective_at' => now()->addDays(3)->toIso8601String()])->assertOk();
        $this->assertSame(1800, config('billing.vat_rate_bps'), 'a scheduled change must not apply before its date');
        $row = collect($this->actingAs($admin)->getJson('/api/v1/admin/settings')->json('data.settings'))->firstWhere('key', 'payments.vat_rate_percent');
        $this->assertEquals(17, $row['scheduled_value']);

        $this->travel(4)->days();
        PlatformSettings::flush();
        PlatformSettings::applyToConfig();
        $this->assertSame(1700, config('billing.vat_rate_bps'));
        $this->assertDatabaseHas('platform_setting_versions', ['key' => 'payments.vat_rate_percent', 'action' => 'scheduled_applied']);
    }

    public function test_reset_and_rollback_create_new_versions_and_keep_history(): void
    {
        $admin = $this->admin();
        $k = 'payments.chat_package_max_messages';
        $this->actingAs($admin)->putJson("/api/v1/admin/settings/$k", ['value' => 90, 'reason' => 'test'])->assertOk();
        $this->actingAs($admin)->putJson("/api/v1/admin/settings/$k", ['value' => 60])->assertOk();
        $this->actingAs($admin)->postJson("/api/v1/admin/settings/$k/rollback", ['version' => 1])->assertOk()->assertJsonPath('data.version', 3);
        $this->assertSame(90, config('chat_packages.max_messages'));
        $this->actingAs($admin)->postJson("/api/v1/admin/settings/$k/reset")->assertOk()->assertJsonPath('data.version', 4);
        $this->assertSame(1000, config('chat_packages.max_messages'));
        $h = $this->actingAs($admin)->getJson("/api/v1/admin/settings/$k/history")->assertOk()->json('data');
        $this->assertCount(4, $h);
        $this->assertSame('reset', $h[0]['action']);
    }

    public function test_every_registered_setting_has_a_valid_default_and_unique_config_path(): void
    {
        $s = app(PlatformSettings::class);
        $paths = [];
        foreach (SettingsRegistry::all() as $key => $def) {
            $this->assertArrayHasKey($def['group'], SettingsRegistry::GROUPS, $key);
            $this->assertEquals($def['default'], $s->validate($key, $def['default']), $key.' default must validate');
            if ($def['config']) {
                $this->assertArrayNotHasKey($def['config'], $paths, 'two settings write '.$def['config']);
                $paths[$def['config']] = $key;
            }
        }
    }
}
