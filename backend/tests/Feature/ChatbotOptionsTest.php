<?php

namespace Tests\Feature;

use App\Models\ChatbotGreeting;
use App\Models\ChatbotOption;
use App\Models\User;
use Database\Seeders\ChatbotOptionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ChatbotOptionsTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(string $role, string $locale = 'en'): User
    {
        return User::create([
            'name' => 'Test '.$role,
            'email' => $role.'-'.uniqid().'@example.com',
            'password' => 'password',
            'role' => $role,
            'locale' => $locale,
        ]);
    }

    public function test_the_seeder_loads_the_tree_in_all_three_languages(): void
    {
        $this->seed(ChatbotOptionSeeder::class);

        $this->assertSame(3, ChatbotGreeting::count());
        $this->assertSame(4, ChatbotOption::whereNull('parent_id')->where('role', 'student')->count());

        foreach (ChatbotOption::LOCALES as $locale) {
            $untranslated = ChatbotOption::all()
                ->filter(fn (ChatbotOption $o) => trim((string) ($o->label[$locale] ?? '')) === '');

            $this->assertCount(0, $untranslated, "Options missing a {$locale} label.");
        }
    }

    public function test_reseeding_never_discards_admin_edits(): void
    {
        $this->seed(ChatbotOptionSeeder::class);
        $first = ChatbotOption::count();

        $edited = ChatbotOption::where('role', 'student')->first();
        $edited->update(['label' => ['en' => 'Renamed by an admin']]);
        ChatbotGreeting::where('role', 'student')->update(['title' => ['en' => 'Custom greeting']]);

        $this->seed(ChatbotOptionSeeder::class);

        $this->assertSame($first, ChatbotOption::count());
        $this->assertSame(['en' => 'Renamed by an admin'], $edited->fresh()->label);
        $this->assertSame(['en' => 'Custom greeting'], ChatbotGreeting::where('role', 'student')->first()->title);
    }

    public function test_a_student_gets_their_own_tree_in_their_locale(): void
    {
        $this->seed(ChatbotOptionSeeder::class);
        $student = $this->makeUser('student', 'he');

        $response = $this->actingAs($student)->getJson('/api/v1/chatbot/options');

        $response->assertOk();
        $data = $response->json('data');

        $this->assertSame('student', $data['role']);
        $this->assertSame('he', $data['locale']);
        $this->assertSame('היי, אני העוזר של Talimi', $data['greeting']['title']);
        $this->assertSame('הפוך הרצאה לסיכום', $data['options'][0]['label']);
        $this->assertSame('/record', $data['options'][0]['children'][0]['to']);
    }

    public function test_a_student_cannot_request_the_admin_tree(): void
    {
        $this->seed(ChatbotOptionSeeder::class);
        $student = $this->makeUser('student');

        $response = $this->actingAs($student)->getJson('/api/v1/chatbot/options?role=admin');

        $response->assertOk();
        $this->assertSame('student', $response->json('data.role'));
    }

    public function test_an_admin_may_preview_another_role(): void
    {
        $this->seed(ChatbotOptionSeeder::class);
        $admin = $this->makeUser('admin');

        $response = $this->actingAs($admin)->getJson('/api/v1/chatbot/options?role=mentor&locale=ar');

        $response->assertOk();
        $this->assertSame('mentor', $response->json('data.role'));
        $this->assertSame('إدارة جلساتي', $response->json('data.options.0.label'));
    }

    public function test_hidden_options_never_reach_the_bot(): void
    {
        $this->seed(ChatbotOptionSeeder::class);
        $student = $this->makeUser('student');

        ChatbotOption::where('role', 'student')->whereNull('parent_id')
            ->orderBy('sort_order')->first()->update(['is_active' => false]);

        $labels = collect($this->actingAs($student)->getJson('/api/v1/chatbot/options')->json('data.options'))
            ->pluck('label');

        $this->assertFalse($labels->contains('Turn a lecture into notes'));
    }

    public function test_an_untranslated_label_falls_back_to_english(): void
    {
        $student = $this->makeUser('student', 'ar');
        ChatbotOption::create([
            'role' => 'student', 'label' => ['en' => 'English only'], 'sort_order' => 1,
        ]);

        $response = $this->actingAs($student)->getJson('/api/v1/chatbot/options');

        $this->assertSame('English only', $response->json('data.options.0.label'));
    }

    /* ---------------------------- Admin management ---------------------------- */

    public function test_only_admins_may_manage_the_tree(): void
    {
        $this->seed(ChatbotOptionSeeder::class);
        $option = ChatbotOption::first();
        $payload = ['role' => 'student', 'label' => ['en' => 'Nope']];

        foreach (['student', 'mentor'] as $role) {
            $user = $this->makeUser($role);

            $this->actingAs($user)->getJson('/api/v1/admin/chatbot/options')->assertForbidden();
            $this->actingAs($user)->postJson('/api/v1/admin/chatbot/options', $payload)->assertForbidden();
            $this->actingAs($user)->putJson("/api/v1/admin/chatbot/options/{$option->id}", $payload)->assertForbidden();
            $this->actingAs($user)->deleteJson("/api/v1/admin/chatbot/options/{$option->id}")->assertForbidden();
            $this->actingAs($user)->postJson('/api/v1/admin/chatbot/options/reorder', ['ids' => [$option->id]])->assertForbidden();
            $this->actingAs($user)->putJson('/api/v1/admin/chatbot/greetings/student', ['title' => ['en' => 'Nope']])->assertForbidden();
        }

        $this->assertDatabaseMissing('chatbot_options', ['route' => '/nope']);
    }

    public function test_guests_are_rejected(): void
    {
        $this->getJson('/api/v1/chatbot/options')->assertUnauthorized();
        $this->getJson('/api/v1/admin/chatbot/options')->assertUnauthorized();
    }

    public function test_an_admin_can_create_edit_and_delete_options(): void
    {
        $admin = $this->makeUser('admin');

        $created = $this->actingAs($admin)->postJson('/api/v1/admin/chatbot/options', [
            'role' => 'student',
            'label' => ['en' => 'Parent', 'ar' => 'الأب', 'he' => 'הורה'],
            'icon' => 'Bot',
        ])->assertCreated()->json('data');

        $child = $this->actingAs($admin)->postJson('/api/v1/admin/chatbot/options', [
            'parent_id' => $created['id'],
            'role' => 'admin', // ignored: a child inherits its parent's role
            'label' => ['en' => 'Child'],
            'route' => '/study',
        ])->assertCreated()->json('data');

        $this->assertSame('student', $child['role']);

        $this->actingAs($admin)->putJson("/api/v1/admin/chatbot/options/{$created['id']}", [
            'role' => 'student',
            'label' => ['en' => 'Renamed'],
            'is_active' => false,
        ])->assertOk();

        $this->assertDatabaseHas('chatbot_options', ['id' => $created['id'], 'is_active' => false]);

        // Deleting a parent takes its children with it.
        $this->actingAs($admin)->deleteJson("/api/v1/admin/chatbot/options/{$created['id']}")->assertOk();
        $this->assertDatabaseMissing('chatbot_options', ['id' => $child['id']]);
    }

    public function test_an_option_cannot_be_nested_inside_its_own_subtree(): void
    {
        $admin = $this->makeUser('admin');
        $parent = ChatbotOption::create(['role' => 'student', 'label' => ['en' => 'Parent']]);
        $child = ChatbotOption::create(['role' => 'student', 'parent_id' => $parent->id, 'label' => ['en' => 'Child']]);

        $this->actingAs($admin)->putJson("/api/v1/admin/chatbot/options/{$parent->id}", [
            'parent_id' => $child->id,
            'label' => ['en' => 'Parent'],
        ])->assertStatus(422);

        $this->assertNull($parent->fresh()->parent_id);
    }

    public function test_a_route_must_be_an_in_app_path(): void
    {
        $admin = $this->makeUser('admin');

        $this->actingAs($admin)->postJson('/api/v1/admin/chatbot/options', [
            'role' => 'student',
            'label' => ['en' => 'External'],
            'route' => 'https://example.com',
        ])->assertStatus(422)->assertJsonValidationErrors('route');
    }

    public function test_an_english_label_is_required(): void
    {
        $admin = $this->makeUser('admin');

        $this->actingAs($admin)->postJson('/api/v1/admin/chatbot/options', [
            'role' => 'student',
            'label' => ['ar' => 'بدون إنجليزية'],
        ])->assertStatus(422)->assertJsonValidationErrors('label.en');
    }

    public function test_unknown_locale_keys_are_dropped(): void
    {
        $admin = $this->makeUser('admin');

        $id = $this->actingAs($admin)->postJson('/api/v1/admin/chatbot/options', [
            'role' => 'student',
            'label' => ['en' => 'Kept', 'fr' => 'Jeté', 'he' => '  '],
        ])->assertCreated()->json('data.id');

        $this->assertSame(['en' => 'Kept'], ChatbotOption::find($id)->label);
    }

    public function test_reordering_siblings_persists(): void
    {
        $admin = $this->makeUser('admin');
        $first = ChatbotOption::create(['role' => 'student', 'label' => ['en' => 'First'], 'sort_order' => 1]);
        $second = ChatbotOption::create(['role' => 'student', 'label' => ['en' => 'Second'], 'sort_order' => 2]);

        $this->actingAs($admin)->postJson('/api/v1/admin/chatbot/options/reorder', [
            'ids' => [$second->id, $first->id],
        ])->assertOk();

        $this->assertSame(2, $first->fresh()->sort_order);
        $this->assertSame(1, $second->fresh()->sort_order);
    }

    public function test_an_admin_can_edit_a_greeting(): void
    {
        $admin = $this->makeUser('admin');

        $this->actingAs($admin)->putJson('/api/v1/admin/chatbot/greetings/mentor', [
            'title' => ['en' => 'Welcome back', 'he' => 'ברוך שובך'],
            'body' => ['en' => 'Pick a task.'],
        ])->assertOk();

        $greeting = ChatbotGreeting::where('role', 'mentor')->first();
        $this->assertSame(['en' => 'Welcome back', 'he' => 'ברוך שובך'], $greeting->title);
    }

    public function test_an_unknown_greeting_role_is_rejected(): void
    {
        $admin = $this->makeUser('admin');

        $this->actingAs($admin)->putJson('/api/v1/admin/chatbot/greetings/superuser', [
            'title' => ['en' => 'Nope'],
        ])->assertNotFound();
    }
}
