<?php

namespace Tests\Feature;

use App\Models\College;
use App\Models\Major;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class B5AdminEducationTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role, array $extra = []): User
    {
        return User::create(array_merge([
            'name' => ucfirst($role),
            'email' => $role.'-'.uniqid().'@example.com',
            'password' => 'password',
            'role' => $role,
        ], $extra));
    }

    public function test_deleting_a_college_or_major_in_use_by_a_user_succeeds_and_clears_the_reference(): void
    {
        $college = College::create(['name' => 'Used College', 'country' => 'X']);
        $major = Major::create(['name' => 'Used Major']);
        $college->majors()->attach($major->id);
        $student = $this->user('student');
        $student->forceFill(['college_id' => $college->id, 'major_id' => $major->id])->save();
        $this->assertSame($college->id, $student->fresh()->college_id);

        Sanctum::actingAs($this->user('admin'));
        $this->deleteJson("/api/v1/admin/colleges/{$college->id}")->assertOk();
        $this->deleteJson("/api/v1/admin/majors/{$major->id}")->assertOk();

        $student->refresh();
        $this->assertNull($student->college_id);
        $this->assertNull($student->major_id);
        $this->assertSame(0, College::count());
        $this->assertSame(0, Major::count());
    }

    public function test_education_admin_requires_admin(): void
    {
        $this->getJson('/api/v1/admin/colleges')->assertStatus(401);
        foreach (['student', 'mentor'] as $role) {
            Sanctum::actingAs($this->user($role));
            $this->getJson('/api/v1/admin/colleges')->assertForbidden();
            $this->postJson('/api/v1/admin/majors', ['name' => 'X'])->assertForbidden();
            $this->deleteJson('/api/v1/admin/colleges/1')->assertForbidden();
        }
    }

    public function test_college_and_major_names_are_unique(): void
    {
        Sanctum::actingAs($this->user('admin'));
        // The admin form sends an empty country when the field is left blank.
        $this->postJson('/api/v1/admin/colleges', ['name' => 'Dup', 'country' => ''])->assertCreated();
        $this->postJson('/api/v1/admin/colleges', ['name' => 'Dup'])->assertStatus(422);
        $this->postJson('/api/v1/admin/majors', ['name' => 'Dup'])->assertCreated();
        $this->postJson('/api/v1/admin/majors', ['name' => 'Dup'])->assertStatus(422);
    }
}
