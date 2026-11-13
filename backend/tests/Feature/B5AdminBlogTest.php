<?php

namespace Tests\Feature;

use App\Models\BlogPost;
use App\Models\Course;
use App\Models\Lecture;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class B5AdminBlogTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role): User
    {
        return User::create([
            'name' => ucfirst($role),
            'email' => $role.'-'.uniqid().'@example.com',
            'password' => 'password',
            'role' => $role,
        ]);
    }

    private function admin(): User
    {
        $admin = $this->user('admin');
        Sanctum::actingAs($admin);

        return $admin;
    }

    public function test_blog_admin_routes_reject_guest_student_and_mentor(): void
    {
        $this->getJson('/api/v1/admin/blog')->assertStatus(401);
        $this->postJson('/api/v1/admin/blog', ['title' => 'x'])->assertStatus(401);

        foreach (['student', 'mentor'] as $role) {
            Sanctum::actingAs($this->user($role));
            $this->getJson('/api/v1/admin/blog')->assertForbidden();
            $this->postJson('/api/v1/admin/blog', ['title' => 'x'])->assertForbidden();
            $this->putJson('/api/v1/admin/blog/1', ['title' => 'x'])->assertForbidden();
            $this->deleteJson('/api/v1/admin/blog/1')->assertForbidden();
        }
        $this->assertSame(0, BlogPost::count());
    }

    public function test_publish_unpublish_cycle_controls_public_visibility(): void
    {
        $this->admin();
        $id = $this->postJson('/api/v1/admin/blog', ['title' => 'Hello World', 'body' => 'Body', 'slug' => 'hello-world'])
            ->assertCreated()->json('data.id');

        $this->getJson('/api/v1/blog')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/blog/hello-world')->assertNotFound();

        $this->putJson("/api/v1/admin/blog/{$id}", ['status' => 'published'])->assertOk()
            ->assertJsonPath('data.status', 'published');
        $this->getJson('/api/v1/blog')->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/blog/hello-world')->assertOk()->assertJsonPath('data.title', 'Hello World');

        $this->putJson("/api/v1/admin/blog/{$id}", ['status' => 'draft'])->assertOk();
        $this->getJson('/api/v1/blog/hello-world')->assertNotFound();

        $this->deleteJson("/api/v1/admin/blog/{$id}")->assertOk();
        $this->assertSame(0, BlogPost::count());
    }

    public function test_duplicate_slug_is_a_validation_error_not_a_500(): void
    {
        $this->admin();
        $this->postJson('/api/v1/admin/blog', ['title' => 'A', 'slug' => 'same'])->assertCreated();
        $this->postJson('/api/v1/admin/blog', ['title' => 'B', 'slug' => 'same'])
            ->assertStatus(422)->assertJsonValidationErrors('slug');

        $other = $this->postJson('/api/v1/admin/blog', ['title' => 'B', 'slug' => 'other'])->assertCreated()->json('data.id');
        $this->putJson("/api/v1/admin/blog/{$other}", ['slug' => 'same'])->assertStatus(422)->assertJsonValidationErrors('slug');
        // Saving a post with its own slug is fine.
        $this->putJson("/api/v1/admin/blog/{$other}", ['slug' => 'other', 'title' => 'B2'])->assertOk();
        $this->assertSame(2, BlogPost::count());
    }

    public function test_html_is_stripped_from_post_fields_on_write(): void
    {
        $this->admin();
        $res = $this->postJson('/api/v1/admin/blog', [
            'title' => 'Hi <script>alert(1)</script><b>there</b>',
            'excerpt' => '<img src=x onerror=alert(1)>short',
            'body' => "Para <script>steal()</script>one\n<iframe src=//evil></iframe><a href=\"javascript:alert(1)\">click</a>",
            'category' => '<i>Tips</i>',
            'status' => 'published',
        ])->assertCreated();

        $data = $res->json('data');
        $this->assertSame('Hi there', $data['title']);
        $this->assertSame('short', $data['excerpt']);
        $this->assertSame('Tips', $data['category']);
        $this->assertStringNotContainsString('<', $data['body']);
        $this->assertStringNotContainsString('steal', $data['body']);
        $this->assertStringContainsString('click', $data['body']);

        $id = $data['id'];
        $this->putJson("/api/v1/admin/blog/{$id}", ['body' => '<svg onload=alert(1)>ok'])->assertOk()
            ->assertJsonPath('data.body', 'ok');
    }

    public function test_cover_url_must_be_http_or_site_relative(): void
    {
        $this->admin();
        foreach (['javascript:alert(1)', 'data:text/html;base64,AAAA', '//evil.test/x.png'] as $bad) {
            $this->postJson('/api/v1/admin/blog', ['title' => 'C', 'cover_url' => $bad])
                ->assertStatus(422)->assertJsonValidationErrors('cover_url');
        }
        $this->postJson('/api/v1/admin/blog', ['title' => 'C', 'cover_url' => 'https://cdn.example.com/a.png'])->assertCreated();
        $this->postJson('/api/v1/admin/blog', ['title' => 'D', 'cover_url' => '/img/a.png'])->assertCreated();
    }

    public function test_dashboard_stats_expose_secret_free_system_status(): void
    {
        config(['services.gemini.api_key' => 'sk-secret-gemini', 'services.openai.api_key' => null]);
        $student = $this->user('student');
        $course = Course::create(['user_id' => $student->id, 'name' => 'C']);
        Lecture::create([
            'user_id' => $student->id, 'course_id' => $course->id, 'title' => 'L', 'lecture_no' => 1, 'language' => 'en',
            'audio_path' => 'x', 'audio_mime' => 'audio/wav', 'audio_size' => 2048, 'duration_seconds' => 5, 'status' => 'ready',
        ]);
        $this->admin();

        $res = $this->getJson('/api/v1/admin/stats')->assertOk();
        $res->assertJsonPath('data.system.gemini_configured', true)
            ->assertJsonPath('data.system.openai_configured', false)
            ->assertJsonPath('data.system.recordings_bytes', 2048);
        $this->assertStringNotContainsString('sk-secret-gemini', $res->getContent());

        Sanctum::actingAs($student);
        $this->getJson('/api/v1/admin/stats')->assertForbidden();
    }
}
