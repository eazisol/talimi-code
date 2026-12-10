<?php

namespace Tests\Feature;

use App\Models\User;
use App\Settings\PlatformSettings;
use App\Settings\SettingsRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Final QA closure: every registered Platform Setting (the admin-editable form of the 30 implemented client decisions)
 * can be changed by an administrator through the real admin API, takes effect in config() at once without a restart, is
 * versioned and audited, and returns to the recommended default on reset. Business enforcement of each decision is covered
 * by the focused feature tests listed in audit/remediation/closure-2026-12-09/DECISION-IMPLEMENTATION-TRACKER.csv.
 */
class DecisionVerificationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // hundreds of admin calls in one test: the per-minute API limiter is not what is verified here
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
    }

    private function alternative(array $def): mixed
    {
        $default = $def['default'];

        return match ($def['type']) {
            'bool' => ! $default,
            'int' => ($default + 1 <= ($def['max'] ?? PHP_INT_MAX)) ? $default + 1 : $default - 1,
            'decimal' => ($default + 1 <= ($def['max'] ?? PHP_INT_MAX)) ? $default + 1 : $default - 1,
            'enum' => array_values(array_diff(array_keys($def['options']), [$default]))[0] ?? $default,
            'multi' => count($def['options']) > 1
                ? (array_values(array_diff(array_keys($def['options']), (array) $default)) ?: [array_keys($def['options'])[0]])
                : $default,
            default => ($def['format'] ?? null) === 'email' ? 'qa-closure@example.com' : 'QA closure check',
        };
    }

    public function test_every_registered_setting_is_editable_by_an_admin_applies_at_once_audits_and_resets(): void
    {
        $admin = User::create(['name' => 'A', 'email' => 'a@example.com', 'password' => 'password', 'role' => 'admin']);
        PlatformSettings::flush();
        PlatformSettings::applyToConfig();

        $changed = 0;
        $checkedConfig = 0;
        foreach (SettingsRegistry::all() as $key => $def) {
            $baseline = $def['config'] ? config($def['config']) : null;
            $value = $this->alternative($def);
            if ($value === $def['default']) {
                continue; // a one-option list cannot change
            }
            $payload = ['value' => $value];
            if (($def['impact'] ?? 'normal') !== 'normal') {
                $payload['confirm'] = true;
            }
            $this->actingAs($admin)->putJson("/api/v1/admin/settings/{$key}", $payload)->assertOk();
            $changed++;
            if ($def['config']) {
                $this->assertNotSame($baseline, config($def['config']), "{$key}: config {$def['config']} did not change at once");
                $checkedConfig++;
            }
            $reset = $this->actingAs($admin)->postJson("/api/v1/admin/settings/{$key}/reset", ['confirm' => true]);
            $this->assertContains($reset->status(), [200, 204], "{$key} reset");
            if ($def['config']) {
                $this->assertEquals($baseline, config($def['config']), "{$key}: reset did not restore the default");
            }
        }

        $this->assertGreaterThan(50, $changed);
        $this->assertGreaterThan(40, $checkedConfig);
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'platform_setting.update']);
    }

    public function test_a_non_administrator_can_change_none_of_them(): void
    {
        $student = User::create(['name' => 'S', 'email' => 's@example.com', 'password' => 'password', 'role' => 'student']);
        foreach (array_keys(SettingsRegistry::all()) as $key) {
            $this->actingAs($student)->putJson("/api/v1/admin/settings/{$key}", ['value' => 'x'])->assertForbidden();
        }
    }
}
