<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class UsernameTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        \Illuminate\Support\Facades\Cache::flush(); // throttle counters are keyed by user id, which repeats across tests
    }

    private function student(string $name = 'Dana Cohen'): User
    {
        return User::factory()->create(['name' => $name, 'role' => 'student', 'status' => 'active']);
    }

    public function test_set_username_and_case_insensitive_uniqueness(): void
    {
        $a = $this->student();
        $b = $this->student();

        Sanctum::actingAs($a);
        $this->putJson('/api/v1/username', ['username' => 'Dana.C'])->assertOk()->assertJsonPath('username', 'Dana.C');

        Sanctum::actingAs($b);
        $this->putJson('/api/v1/username', ['username' => 'dana.c'])->assertStatus(422)->assertJsonPath('code', 'USERNAME_TAKEN');
        $this->getJson('/api/v1/username/check?username=DANA.C')->assertJsonPath('available', false)->assertJsonPath('reason', 'taken');
        $this->getJson('/api/v1/username/check?username=dana_other')->assertJsonPath('available', true);
    }

    public function test_same_display_name_is_allowed(): void
    {
        $a = $this->student('Same Name');
        $b = $this->student('Same Name');
        Sanctum::actingAs($a);
        $this->putJson('/api/v1/username', ['username' => 'one_user'])->assertOk();
        Sanctum::actingAs($b);
        $this->putJson('/api/v1/username', ['username' => 'two_user'])->assertOk();
    }

    public function test_format_and_reserved_words_rejected(): void
    {
        Sanctum::actingAs($this->student());
        foreach (['ab', 'has space', 'bad!', '.lead', 'trail.', 'dou..ble', str_repeat('a', 31)] as $bad) {
            $this->putJson('/api/v1/username', ['username' => $bad])->assertStatus(422)->assertJsonPath('code', 'USERNAME_FORMAT');
        }
        foreach (['admin', 'Talimi', 'SUPPORT'] as $res) {
            $this->putJson('/api/v1/username', ['username' => $res])->assertStatus(422)->assertJsonPath('code', 'USERNAME_RESERVED');
        }
    }

    public function test_change_is_rate_limited_and_old_name_becomes_free(): void
    {
        $a = $this->student();
        $b = $this->student();
        Sanctum::actingAs($a);
        $this->putJson('/api/v1/username', ['username' => 'first_name'])->assertOk();
        $this->putJson('/api/v1/username', ['username' => 'second_name'])->assertStatus(429)->assertJsonPath('code', 'USERNAME_CHANGE_TOO_SOON');

        User::whereKey($a->id)->update(['username_changed_at' => now()->subDays(31)]);
        Sanctum::actingAs($a->refresh());
        $this->putJson('/api/v1/username', ['username' => 'second_name'])->assertOk();

        Sanctum::actingAs($b);
        $this->putJson('/api/v1/username', ['username' => 'first_name'])->assertOk();
    }

    public function test_lookup_is_exact_only_and_leaks_nothing(): void
    {
        $a = $this->student('Target User');
        $a->forceFill(['username' => 'target_user', 'username_lower' => 'target_user'])->save();
        Sanctum::actingAs($this->student());

        $res = $this->getJson('/api/v1/users/by-username/Target_User')->assertOk();
        $this->assertSame(['display_name', 'id', 'username'], collect($res->json('data'))->keys()->sort()->values()->all());
        $this->assertStringNotContainsString($a->email, $res->getContent());

        $this->getJson('/api/v1/users/by-username/target')->assertNotFound();
        $this->getJson('/api/v1/users/by-username/Target')->assertNotFound();
    }

    public function test_suggestion_is_valid_and_free(): void
    {
        Sanctum::actingAs($this->student('Dana Cohen'));
        $s = $this->getJson('/api/v1/username/suggest')->assertOk()->json('username');
        $this->getJson('/api/v1/username/check?username='.$s)->assertJsonPath('available', true);
    }
}
