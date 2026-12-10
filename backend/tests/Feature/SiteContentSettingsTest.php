<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Modules 6 and 7: localization and website text are Platform Settings that reach the public endpoint immediately. */
class SiteContentSettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_settings_expose_safe_defaults_and_admin_edits_apply_at_once(): void
    {
        $admin = User::create(['name' => 'A', 'email' => 'a@example.com', 'password' => 'password', 'role' => 'admin']);
        $r = $this->getJson('/api/v1/public-settings')->assertOk();
        $this->assertSame('Talimi', $r->json('data.localization.brand.en'));
        $this->assertSame('browser', $r->json('data.localization.default_language_mode'));
        $this->assertSame('dmy', $r->json('data.localization.date_format'));
        $this->assertSame('', $r->json('data.content.hero_subtitle.en'));   // empty = built-in wording, nothing invented
        $this->assertSame('', $r->json('data.content.support_hours.he'));

        $this->actingAs($admin)->putJson('/api/v1/admin/settings/content.hero_subtitle_ar', ['value' => 'سجّل محاضراتك أو ارفعها.'])->assertOk();
        $this->actingAs($admin)->putJson('/api/v1/admin/settings/localization.default_language_mode', ['value' => 'he'])->assertOk();
        $this->actingAs($admin)->putJson('/api/v1/admin/settings/localization.currency_symbol_position', ['value' => 'after'])->assertOk();
        $r = $this->getJson('/api/v1/public-settings')->assertOk();
        $this->assertSame('سجّل محاضراتك أو ارفعها.', $r->json('data.content.hero_subtitle.ar'));
        $this->assertSame('he', $r->json('data.localization.default_language_mode'));
        $this->assertSame('after', $r->json('data.localization.currency_symbol_position'));

        $this->actingAs($admin)->putJson('/api/v1/admin/settings/localization.date_format', ['value' => 'bogus'])->assertStatus(422);
        $this->actingAs($admin)->putJson('/api/v1/admin/settings/content.about_text_en', ['value' => str_repeat('x', 3001)])->assertStatus(422);
        $this->actingAs($admin)->putJson('/api/v1/admin/settings/communication.support_email', ['value' => 'not-an-email'])->assertStatus(422);
    }

    public function test_only_administrators_can_change_website_text(): void
    {
        $student = User::create(['name' => 'S', 'email' => 's@example.com', 'password' => 'password', 'role' => 'student']);
        $this->actingAs($student)->putJson('/api/v1/admin/settings/content.about_text_en', ['value' => 'Hi'])->assertForbidden();
    }

    public function test_every_setting_has_a_label_a_help_text_and_a_recommended_default(): void
    {
        foreach (\App\Settings\SettingsRegistry::all() as $key => $d) {
            $this->assertNotSame('', trim($d['label']), $key);
            $this->assertNotSame('', trim($d['help']), $key);
            $this->assertArrayHasKey('default', $d, $key);
        }
    }
}
