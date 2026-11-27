<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Every area belongs to one role. Learning endpoints are student-only, /mentor endpoints
 * mentor-only, /admin endpoints admin-only; nobody reaches another role's data by calling the
 * API directly, whatever the UI shows.
 */
class RoleIsolationTest extends TestCase
{
    use RefreshDatabase;

    private function as(string $role): User
    {
        $user = User::create([
            'name' => ucfirst($role), 'email' => $role.'-'.uniqid().'@example.com',
            'password' => 'password', 'role' => $role,
        ]);

        return $user->fresh();
    }

    /** @return array<int, array{0: string, 1: string}> */
    public static function studentOnly(): array
    {
        return [
            ['GET', '/api/v1/dashboard'],
            ['GET', '/api/v1/courses'],
            ['POST', '/api/v1/courses'],
            ['GET', '/api/v1/books'],
            ['GET', '/api/v1/lectures'],
            ['POST', '/api/v1/lectures'],
            ['GET', '/api/v1/summaries'],
            ['GET', '/api/v1/folders'],
            ['GET', '/api/v1/decks'],
            ['GET', '/api/v1/quizzes'],
            ['GET', '/api/v1/glossary'],
            ['POST', '/api/v1/ask'],
            ['GET', '/api/v1/study/due'],
            ['GET', '/api/v1/assistant/goals'],
            ['GET', '/api/v1/assistant/assignments'],
            ['GET', '/api/v1/assistant/reminders'],
            ['GET', '/api/v1/drive/status'],
            ['GET', '/api/v1/student/verification'],
            ['PUT', '/api/v1/me/weekly-goal'],
        ];
    }

    #[DataProvider('studentOnly')]
    public function test_learning_endpoints_are_refused_to_mentors_and_admins(string $method, string $url): void
    {
        foreach (['mentor', 'admin'] as $role) {
            $this->actingAs($this->as($role))->json($method, $url, [])->assertForbidden();
        }
    }

    public function test_students_still_reach_the_learning_endpoints(): void
    {
        $student = $this->as('student');

        foreach (['/dashboard', '/courses', '/books', '/lectures', '/summaries', '/folders', '/decks', '/quizzes', '/glossary', '/study/due', '/assistant/goals'] as $path) {
            $this->actingAs($student)->getJson('/api/v1'.$path)->assertOk();
        }
    }

    public function test_mentor_endpoints_are_mentor_only(): void
    {
        foreach (['student', 'admin'] as $role) {
            foreach (['/mentor/profile', '/mentor/earnings', '/mentor/students', '/mentor/availability'] as $path) {
                $this->actingAs($this->as($role))->getJson('/api/v1'.$path)->assertForbidden();
            }
        }
    }

    public function test_admin_endpoints_are_admin_only(): void
    {
        foreach (['student', 'mentor'] as $role) {
            foreach (['/admin/users', '/admin/stats', '/admin/summaries', '/admin/lectures/unprocessed'] as $path) {
                $this->actingAs($this->as($role))->getJson('/api/v1'.$path)->assertForbidden();
            }
        }
    }

    public function test_shared_endpoints_stay_open_to_every_signed_in_role(): void
    {
        foreach (['student', 'mentor', 'admin'] as $role) {
            $user = $this->as($role);
            $this->actingAs($user)->getJson('/api/v1/notifications')->assertOk();
            $this->actingAs($user)->getJson('/api/v1/auth/me')->assertOk();
        }
    }
}
