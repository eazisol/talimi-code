<?php

namespace Tests\Feature;

use App\Models\MentorProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** QA C-03 / C-04: the prices and fields a provider enters at sign-up must be saved and shown back. */
class ProviderSignupPricesTest extends TestCase
{
    use RefreshDatabase;

    private function signUpProvider(): string
    {
        $r = $this->postJson('/api/v1/auth/register', [
            'name' => 'New Provider', 'email' => 'np@example.com', 'password' => 'password123', 'password_confirmation' => 'password123', 'role' => 'mentor', 'age_confirmed' => true,
        ])->assertCreated();

        return $r->json('token');
    }

    public function test_prices_entered_at_signup_are_saved_and_returned(): void
    {
        $token = $this->signUpProvider();
        $this->withToken($token)->putJson('/api/v1/mentor/profile', [
            'profession' => 'Academic adviser', 'field' => 'Exam anxiety', 'tags' => ['Exam anxiety', 'Stress'], 'degree' => 'MA',
            'chat_price' => 8, 'zoom_price' => 30, 'languages' => ['Hebrew', 'Arabic'],
        ])->assertOk();

        $profile = MentorProfile::first();
        $this->assertSame(800, $profile->chat_price_cents);
        $this->assertSame(3000, $profile->zoom_price_cents);

        $shown = $this->withToken($token)->getJson('/api/v1/mentor/profile')->assertOk();
        $this->assertEquals(8, $shown->json('data.chat_price'));
        $this->assertEquals(30, $shown->json('data.zoom_price'));
        $this->assertSame('Academic adviser', $shown->json('data.profession'));
        $this->assertSame(['Hebrew', 'Arabic'], $shown->json('data.languages'));
    }

    public function test_a_profile_with_both_prices_at_zero_cannot_be_listed(): void
    {
        $token = $this->signUpProvider();
        $this->withToken($token)->putJson('/api/v1/mentor/profile', ['profession' => 'Tutor', 'chat_price' => 0, 'zoom_price' => 0])->assertOk();
        $m = MentorProfile::first();
        $m->forceFill(['verification_status' => 'approved'])->save();
        $this->withToken($token)->putJson('/api/v1/mentor/profile', ['is_listed' => true])->assertStatus(422)->assertJsonValidationErrors('is_listed');
        $this->withToken($token)->putJson('/api/v1/mentor/profile', ['is_listed' => true, 'chat_price' => 5])->assertOk();
        $this->assertTrue((bool) MentorProfile::first()->is_listed);
    }
}
