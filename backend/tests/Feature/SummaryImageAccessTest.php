<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Lecture;
use App\Models\Summary;
use App\Models\SummaryShare;
use App\Models\User;
use App\Support\SummaryHtmlGuard;
use App\Support\SummaryImageUrls;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Summary images are PRIVATE: the files live on the private disk, the stored HTML holds only a canonical
 * path, and an image opens only through a signed, expiring URL that the API issues with the summary (owner)
 * or with an active share link. A guessed, leaked or expired path shows nothing.
 */
class SummaryImageAccessTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $email): User
    {
        return User::create(['name' => 'Img', 'email' => $email, 'password' => 'password']);
    }

    private function summaryFor(User $user): Summary
    {
        $course = Course::create(['user_id' => $user->id, 'name' => 'Img course']);
        $lecture = Lecture::create([
            'user_id' => $user->id, 'course_id' => $course->id, 'title' => 'Img lecture', 'lecture_no' => 1,
            'language' => 'en', 'audio_path' => 'a.mp3', 'audio_mime' => 'audio/mpeg', 'audio_size' => 10,
        ]);

        return Summary::create([
            'lecture_id' => $lecture->id, 'title' => 'Img', 'content_markdown' => '# x', 'language' => 'en', 'model' => 'test',
        ]);
    }

    /** Uploads an image, saves it into the summary and returns [signed url from the upload, canonical key]. */
    private function withImage(User $user, Summary $summary): array
    {
        $url = $this->actingAs($user)->postJson("/api/v1/summaries/{$summary->id}/images", [
            'image' => UploadedFile::fake()->image('chart.png', 20, 20),
        ])->assertCreated()->json('url');

        $this->actingAs($user)->putJson("/api/v1/summaries/{$summary->id}", ['content_html' => '<p><img src="'.$url.'" alt="c"></p>'])->assertOk();
        preg_match('#/summary-images/(\d+/[0-9a-f-]+\.png)#', $url, $m);

        return [$url, $m[1]];
    }

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Storage::fake('public');
    }

    public function test_the_file_is_private_and_a_guessed_or_unsigned_path_shows_nothing(): void
    {
        $user = $this->user('a@example.com');
        $summary = $this->summaryFor($user);
        [, $key] = $this->withImage($user, $summary);

        $this->assertTrue(Storage::disk('local')->exists('summary-images/'.$key));
        $this->assertFalse(Storage::disk('public')->exists('summary-images/'.$key), 'never web-reachable');

        $this->getJson('/api/v1/summary-images/'.$key)->assertForbidden();           // canonical path, no signature
        $this->get('/storage/summary-images/'.$key)->assertNotFound();               // no public file / symlink
    }

    public function test_the_owner_gets_working_signed_urls_with_the_summary(): void
    {
        $user = $this->user('b@example.com');
        $summary = $this->summaryFor($user);
        [, $key] = $this->withImage($user, $summary);

        $html = $this->actingAs($user)->getJson("/api/v1/summaries/{$summary->id}")->assertOk()->json('summary.content_html');
        preg_match('#src="([^"]+)"#', $html, $m);
        $url = html_entity_decode($m[1]);
        $this->assertStringContainsString('signature=', $url);

        $this->app['auth']->forgetGuards();
        $response = $this->get($url);   // no Authorization header at all, as an <img> request
        $response->assertOk();
        $this->assertSame('image/png', $response->headers->get('Content-Type'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertStringContainsString('sandbox', (string) $response->headers->get('Content-Security-Policy'));
        $this->assertStringContainsString($key, $url);
    }

    public function test_tampered_and_expired_urls_are_refused(): void
    {
        $user = $this->user('c@example.com');
        $summary = $this->summaryFor($user);
        [$url, $key] = $this->withImage($user, $summary);

        $this->get(preg_replace('/signature=[^&]+/', 'signature=tampered', $url))->assertForbidden();
        // a signature for one image does not open another
        [$id] = explode('/', $key);
        $this->get(str_replace($key, $id.'/00000000-0000-0000-0000-000000000000.png', $url))->assertForbidden();

        Carbon::setTestNow(now()->addMinutes(SummaryImageUrls::OWNER_TTL_MINUTES + 1));
        $this->get($url)->assertForbidden();
        Carbon::setTestNow();
    }

    public function test_a_stranger_does_not_receive_signed_urls_and_cannot_read_the_summary(): void
    {
        $owner = $this->user('d@example.com');
        $other = $this->user('e@example.com');
        $summary = $this->summaryFor($owner);
        $this->withImage($owner, $summary);

        $this->actingAs($other)->getJson("/api/v1/summaries/{$summary->id}")->assertNotFound();
        $this->app['auth']->forgetGuards();
        $this->getJson("/api/v1/summaries/{$summary->id}")->assertUnauthorized();
    }

    public function test_a_share_link_shows_the_images_with_short_lived_urls_and_nothing_without_it(): void
    {
        $owner = $this->user('f@example.com');
        $summary = $this->summaryFor($owner);
        $this->withImage($owner, $summary);
        $share = SummaryShare::create(['summary_id' => $summary->id, 'token' => str_repeat('a', 64), 'expires_at' => now()->addDay()]);

        $this->app['auth']->forgetGuards();
        $body = $this->getJson('/api/v1/public/shared/'.$share->token)->assertOk()->json();
        $html = $body['data']['content_html'] ?? $body['content_html'] ?? json_encode($body);
        preg_match('#src=\\\\?"([^"\\\\]+)#', $html, $m);
        $url = html_entity_decode(stripslashes($m[1]));
        $this->assertStringContainsString('signature=', $url);
        $this->get($url)->assertOk();

        $this->getJson('/api/v1/public/shared/'.str_repeat('b', 64))->assertNotFound();
        Carbon::setTestNow(now()->addMinutes(SummaryImageUrls::SHARE_TTL_MINUTES + 1));
        $this->get($url)->assertForbidden();
        Carbon::setTestNow();
    }

    public function test_every_spelling_of_our_image_path_is_saved_in_the_canonical_form_and_foreign_ones_are_dropped(): void
    {
        $canonical = '/api/v1/summary-images/7/3f2a9c1e-1111-4222-8333-444455556666.png';
        $this->assertSame('<img src="'.$canonical.'">', SummaryHtmlGuard::restrict('<img src="'.$canonical.'">'));
        $this->assertSame('<img src="'.$canonical.'" alt="x">', SummaryHtmlGuard::restrict('<img src="http://localhost'.$canonical.'?expires=1&amp;signature=abc" alt="x">'));
        $legacy = Storage::disk('public')->url('summary-images/7/3f2a9c1e-1111-4222-8333-444455556666.png');
        $this->assertSame('<img src="'.$canonical.'">', SummaryHtmlGuard::restrict('<img src="'.$legacy.'">'));

        $this->assertSame('', SummaryHtmlGuard::restrict('<img src="/api/v1/summary-images/7/../../x.png">'));
        $this->assertSame('', SummaryHtmlGuard::restrict('<img src="/api/v1/summary-images/7/a.svg">'));
        $this->assertSame('', SummaryHtmlGuard::restrict('<img src="https://evil.example/other.png">'));
    }

    public function test_another_summarys_image_is_not_signed_into_this_summary(): void
    {
        $html = '<p><img src="/api/v1/summary-images/99/3f2a9c1e-1111-4222-8333-444455556666.png"></p>';
        $own = SummaryImageUrls::sign($html, 99);
        $foreign = SummaryImageUrls::sign($html, 5);

        $this->assertStringContainsString('signature=', (string) $own);
        $this->assertStringNotContainsString('signature=', (string) $foreign);
    }

    public function test_the_move_command_privatizes_legacy_public_files_without_touching_the_html(): void
    {
        $user = $this->user('g@example.com');
        $summary = $this->summaryFor($user);
        $file = "summary-images/{$summary->id}/3f2a9c1e-1111-4222-8333-444455556666.png";
        Storage::disk('public')->put($file, 'png-bytes');
        Storage::disk('public')->put('summary-images/not-ours.txt', 'x');

        $this->artisan('summaries:privatize-images')->assertSuccessful();
        $this->assertTrue(Storage::disk('public')->exists($file), 'dry run moves nothing');

        $this->artisan('summaries:privatize-images --apply')->assertSuccessful();
        $this->assertFalse(Storage::disk('public')->exists($file));
        $this->assertTrue(Storage::disk('local')->exists($file));
        $this->assertTrue(Storage::disk('public')->exists('summary-images/not-ours.txt'), 'strays are left alone');
        $this->artisan('summaries:privatize-images --apply')->assertSuccessful(); // idempotent
    }
}
