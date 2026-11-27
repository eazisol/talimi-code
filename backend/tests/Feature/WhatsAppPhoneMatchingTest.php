<?php

namespace Tests\Feature;

use App\Integrations\Security\EndpointGuard;
use App\Models\PhoneVerification;
use App\Models\User;
use App\Models\WhatsAppAuditLog;
use App\Models\WhatsAppGroup;
use App\Models\WhatsAppGroupMember;
use App\Models\WhatsAppGroupParticipant;
use App\Models\WhatsAppMatchReview;
use App\Services\WhatsAppMatcher;
use App\Support\PhoneNumber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * WhatsApp automatic phone matching (#63, client decision 2026-11-27). A student reaches a group automatically only through a
 * VERIFIED phone number that is a real participant of an admin-approved group. No Green API call is real: everything is mocked.
 */
class WhatsAppPhoneMatchingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.whatsapp.enabled' => true, 'services.whatsapp.id_instance' => '1101234567',
            'services.whatsapp.api_token' => 'instance-token-0123456789', 'services.whatsapp.default_country_code' => '972',
        ]);
        EndpointGuard::$resolver = fn () => ['93.184.216.34'];
    }

    protected function tearDown(): void
    {
        EndpointGuard::$resolver = null;
        parent::tearDown();
    }

    private function student(string $phone, bool $verified = true, string $email = null): User
    {
        $u = User::create(['name' => 'S '.$phone, 'email' => $email ?? uniqid('s').'@example.com', 'password' => 'password', 'role' => 'student', 'phone' => $phone]);
        if ($verified) {
            $u->forceFill(['phone_verified_at' => now()])->saveQuietly();
        }

        return $u->fresh();
    }

    private function admin(): User
    {
        return User::create(['name' => 'Admin', 'email' => uniqid('a').'@example.com', 'password' => 'password', 'role' => 'admin']);
    }

    private function group(bool $approved = true): WhatsAppGroup
    {
        return WhatsAppGroup::create(['chat_id' => uniqid().'@g.us', 'name' => 'Biology 101', 'admin_approved' => $approved, 'active' => $approved]);
    }

    private function jids(string ...$phones): array
    {
        return array_map(fn ($p) => ['id' => $p.'@c.us', 'isAdmin' => false], $phones);
    }

    private function as(User $user)
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($user);
    }

    // --------------------------------------------------------------- normalisation

    public function test_phone_numbers_are_normalised_to_international_digits_and_ambiguous_ones_are_refused(): void
    {
        foreach (['+972 50-123-4567', '00972501234567', '972501234567', '050-123-4567', '(050) 123 4567'] as $raw) {
            $this->assertSame('972501234567', PhoneNumber::normalize($raw), $raw);
        }
        $this->assertSame('14155552671', PhoneNumber::normalize('+1 (415) 555-2671'));
        $this->assertNull(PhoneNumber::normalize('501234567'), 'no country code and no trunk zero is never guessed');
        $this->assertNull(PhoneNumber::normalize('12345'));
        $this->assertNull(PhoneNumber::normalize('abc'));
        $this->assertNull(PhoneNumber::normalize(null));
        $this->assertSame('972501234567', PhoneNumber::fromJid('972501234567@c.us'));
        $this->assertNull(PhoneNumber::fromJid('120363000000@g.us'));
        $this->assertSame('+972 •••• 4567', PhoneNumber::mask('972501234567'));
    }

    public function test_changing_the_phone_drops_the_verification_and_the_automatic_access(): void
    {
        $group = $this->group();
        $s = $this->student('0501234567');
        app(WhatsAppMatcher::class)->syncGroup($group, $this->jids('972501234567'));
        $this->assertSame('auto_phone', WhatsAppGroupMember::where('user_id', $s->id)->value('source'));

        $s->update(['phone' => '0509999999']);

        $this->assertNull($s->fresh()->phone_verified_at);
        $this->assertSame('972509999999', $s->fresh()->phone_normalized);
        $this->assertSame('revoked', WhatsAppGroupMember::where('user_id', $s->id)->value('status'));
    }

    // ------------------------------------------------------------------- matching

    public function test_a_verified_student_in_an_approved_group_is_matched_automatically_once(): void
    {
        $group = $this->group();
        $s = $this->student('050-123-4567');
        $other = $this->student('0502222222');

        $r = app(WhatsAppMatcher::class)->syncGroup($group, $this->jids('972501234567', '972508888888'));
        $this->assertSame(['participants' => 2, 'matched' => 1, 'revoked' => 0, 'reviews' => 0], $r);

        $m = WhatsAppGroupMember::where('whatsapp_group_id', $group->id)->get();
        $this->assertCount(1, $m);
        $this->assertSame($s->id, $m[0]->user_id);
        $this->assertSame('active', $m[0]->status);
        $this->assertSame('auto_phone', $m[0]->source);
        $this->assertNull(WhatsAppGroupMember::where('user_id', $other->id)->first(), 'a verified student who is not in the group gets nothing');

        // running it again changes nothing (no duplicate memberships)
        $again = app(WhatsAppMatcher::class)->syncGroup($group, $this->jids('972501234567', '972508888888'));
        $this->assertSame(0, $again['matched']);
        $this->assertSame(1, WhatsAppGroupMember::where('whatsapp_group_id', $group->id)->count());
        $this->assertSame(1, WhatsAppAuditLog::where('action', 'auto_matched')->count());

        // and the student really sees the group through the normal student endpoint
        $this->as($s)->getJson('/api/v1/student/whatsapp/groups')->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_an_unverified_number_never_grants_access_however_well_it_matches(): void
    {
        $group = $this->group();
        $unverified = $this->student('0501234567', verified: false);

        app(WhatsAppMatcher::class)->syncGroup($group, $this->jids('972501234567'));

        $this->assertNull(WhatsAppGroupMember::where('user_id', $unverified->id)->first());
        $this->as($unverified)->getJson('/api/v1/student/whatsapp/groups')->assertOk()->assertJsonCount(0, 'data');
        // ... and non-students, suspended and deactivated accounts never match either
        $mentor = User::create(['name' => 'M', 'email' => 'm@example.com', 'password' => 'password', 'role' => 'mentor', 'phone' => '0503333333']);
        $mentor->forceFill(['phone_verified_at' => now()])->saveQuietly();
        $susp = $this->student('0504444444');
        $susp->forceFill(['status' => 'suspended'])->saveQuietly();
        $deact = $this->student('0505555555');
        $deact->forceFill(['status' => 'deactivated'])->saveQuietly();
        app(WhatsAppMatcher::class)->syncGroup($group, $this->jids('972503333333', '972504444444', '972505555555'));
        $this->assertSame(0, WhatsAppGroupMember::count());
    }

    public function test_only_approved_active_groups_are_matched(): void
    {
        $pending = $this->group(approved: false);
        $s = $this->student('0501234567');

        $r = app(WhatsAppMatcher::class)->syncGroup($pending, $this->jids('972501234567'));

        $this->assertSame(0, $r['matched']);
        $this->assertSame(0, WhatsAppGroupMember::count());
        $this->assertSame(0, WhatsAppGroupParticipant::count(), 'participants of an unapproved group are not even stored');
    }

    public function test_an_ambiguous_number_goes_to_review_and_grants_nothing_until_an_administrator_decides(): void
    {
        $group = $this->group();
        $a = $this->student('0501234567');
        // two verified accounts with the same number can only exist through an administrator override: force that state
        $b = $this->student('0501234567', verified: false);
        $b->forceFill(['phone_verified_at' => now()])->saveQuietly();

        $r = app(WhatsAppMatcher::class)->syncGroup($group, $this->jids('972501234567'));
        $this->assertSame(1, $r['reviews']);
        $this->assertSame(0, WhatsAppGroupMember::count());
        $review = WhatsAppMatchReview::firstOrFail();
        $this->assertSame('ambiguous_phone', $review->reason);

        $admin = $this->admin();
        $queue = $this->as($admin)->getJson('/api/v1/admin/whatsapp/match-reviews')->assertOk();
        $this->assertSame('+972 •••• 4567', $queue->json('data.0.phone'));
        $this->assertCount(2, $queue->json('data.0.candidates'));

        $this->as($admin)->postJson("/api/v1/admin/whatsapp/match-reviews/{$review->id}/assign", ['user_id' => 999999])->assertStatus(422);
        $this->as($admin)->postJson("/api/v1/admin/whatsapp/match-reviews/{$review->id}/assign", ['user_id' => $b->id])->assertOk();
        $this->assertSame($b->id, WhatsAppGroupMember::firstOrFail()->user_id);
        $this->assertSame('admin', WhatsAppGroupMember::firstOrFail()->source);
        $this->assertSame('resolved', $review->fresh()->status);
        $this->assertNull(WhatsAppGroupMember::where('user_id', $a->id)->first());

        // a repeated sync does not reopen it
        app(WhatsAppMatcher::class)->syncGroup($group, $this->jids('972501234567'));
        $this->assertSame(1, WhatsAppMatchReview::count());
    }

    public function test_an_administrators_revocation_is_never_undone_by_the_matching(): void
    {
        $group = $this->group();
        $s = $this->student('0501234567');
        app(WhatsAppMatcher::class)->syncGroup($group, $this->jids('972501234567'));
        $member = WhatsAppGroupMember::firstOrFail();
        $admin = $this->admin();

        $this->as($admin)->deleteJson("/api/v1/admin/whatsapp/members/{$member->id}")->assertOk();
        $this->assertSame('revoked', $member->fresh()->status);

        $r = app(WhatsAppMatcher::class)->syncGroup($group, $this->jids('972501234567'));
        $this->assertSame(0, $r['matched']);
        $this->assertSame('revoked', $member->fresh()->status);
        $this->assertSame(1, WhatsAppAuditLog::where('action', 'auto_match_skipped_revoked')->count());
    }

    public function test_leaving_the_group_revokes_automatic_access_but_not_a_manual_grant(): void
    {
        $group = $this->group();
        $auto = $this->student('0501234567');
        $manual = $this->student('0502222222', verified: false);
        app(WhatsAppMatcher::class)->syncGroup($group, $this->jids('972501234567'));
        WhatsAppGroupMember::create(['whatsapp_group_id' => $group->id, 'user_id' => $manual->id, 'status' => 'active', 'source' => 'admin', 'added_by' => $this->admin()->id]);

        $r = app(WhatsAppMatcher::class)->syncGroup($group, $this->jids('972509999999'));

        $this->assertSame(1, $r['revoked']);
        $this->assertSame('revoked', WhatsAppGroupMember::where('user_id', $auto->id)->value('status'));
        $this->assertSame('active', WhatsAppGroupMember::where('user_id', $manual->id)->value('status'));
        $this->assertSame(1, WhatsAppAuditLog::where('action', 'auto_revoked_left_group')->count());
        $this->as($auto)->getJson('/api/v1/student/whatsapp/groups')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_verifying_a_number_joins_the_groups_whose_participants_are_already_known(): void
    {
        $group = $this->group();
        WhatsAppGroupParticipant::create(['whatsapp_group_id' => $group->id, 'jid' => '972501234567@c.us', 'phone' => '972501234567']);
        $s = $this->student('0501234567', verified: false);

        $this->as($this->admin())->postJson("/api/v1/admin/whatsapp/students/{$s->id}/phone", ['verified' => true])->assertOk()->assertJsonPath('groups_joined', 1);
        $this->assertSame('active', WhatsAppGroupMember::where('user_id', $s->id)->value('status'));

        $this->as($this->admin())->postJson("/api/v1/admin/whatsapp/students/{$s->id}/phone", ['verified' => false])->assertOk()->assertJsonPath('revoked', 1);
        $this->assertNull($s->fresh()->phone_verified_at);
        $this->assertSame('revoked', WhatsAppGroupMember::where('user_id', $s->id)->value('status'));
    }

    // --------------------------------------------------------------- verification

    private function fakeGreenApi(): void
    {
        Http::swap(new Factory());
        Http::fake(['api.green-api.com/*' => Http::response(['idMessage' => 'X'], 200)]);
    }

    private function sentCode(): string
    {
        $sent = Http::recorded(fn ($req) => str_contains($req->url(), '/sendMessage/'));
        $this->assertNotEmpty($sent);
        preg_match('/code is (\d{6})/', $sent[0][0]['message'], $m);

        return $m[1];
    }

    public function test_the_student_verifies_the_phone_with_a_code_sent_to_that_number(): void
    {
        $this->fakeGreenApi();
        $group = $this->group();
        WhatsAppGroupParticipant::create(['whatsapp_group_id' => $group->id, 'jid' => '972501234567@c.us', 'phone' => '972501234567']);
        $s = $this->student('0501234567', verified: false);

        $this->as($s)->getJson('/api/v1/student/whatsapp/phone')->assertOk()->assertJsonPath('data.verified', false)->assertJsonPath('data.whatsapp_available', true);
        $this->as($s)->postJson('/api/v1/student/whatsapp/phone/verify')->assertOk()->assertJsonPath('data.sent_to', '+972 •••• 4567');

        Http::assertSent(fn ($req) => str_contains($req->url(), '/sendMessage/') && $req['chatId'] === '972501234567@c.us');
        $code = $this->sentCode();
        $this->assertNotSame($code, PhoneVerification::firstOrFail()->code_hash, 'only a hash is stored');

        $this->as($s)->postJson('/api/v1/student/whatsapp/phone/confirm', ['code' => $code === '000000' ? '111111' : '000000'])->assertStatus(422)->assertJsonPath('code', 'PHONE_CODE_WRONG');
        $r = $this->as($s)->postJson('/api/v1/student/whatsapp/phone/confirm', ['code' => $code])->assertOk();
        $this->assertTrue($r->json('data.verified'));
        $this->assertSame(1, $r->json('data.groups_joined'), 'matched to the approved group right away');
        $this->assertNotNull($s->fresh()->phone_verified_at);
        $this->as($s->fresh())->postJson('/api/v1/student/whatsapp/phone/verify')->assertStatus(409)->assertJsonPath('code', 'PHONE_ALREADY_VERIFIED');
    }

    public function test_codes_expire_are_limited_and_a_number_belongs_to_one_account(): void
    {
        $this->fakeGreenApi();
        $s = $this->student('0501234567', verified: false);

        $this->as($s)->postJson('/api/v1/student/whatsapp/phone/verify')->assertOk();
        $this->as($s)->postJson('/api/v1/student/whatsapp/phone/verify')->assertStatus(429)->assertJsonPath('code', 'PHONE_CODE_TOO_SOON');

        // five wrong tries burn the code
        $code = $this->sentCode();
        $wrong = $code === '123456' ? '654321' : '123456';
        for ($i = 0; $i < 5; $i++) {
            $this->as($s)->postJson('/api/v1/student/whatsapp/phone/confirm', ['code' => $wrong])->assertStatus(422);
        }
        $this->as($s)->postJson('/api/v1/student/whatsapp/phone/confirm', ['code' => $code])->assertStatus(429)->assertJsonPath('code', 'PHONE_CODE_ATTEMPTS');

        // an expired code is refused
        PhoneVerification::query()->update(['attempts' => 0, 'expires_at' => now()->subMinute()]);
        $this->as($s)->postJson('/api/v1/student/whatsapp/phone/confirm', ['code' => $code])->assertStatus(422)->assertJsonPath('code', 'PHONE_CODE_EXPIRED');

        // a number already verified on another account cannot be claimed
        $owner = $this->student('0507777777');
        $thief = $this->student('0507777777', verified: false);
        $this->as($thief)->postJson('/api/v1/student/whatsapp/phone/verify')->assertStatus(409)->assertJsonPath('code', 'PHONE_IN_USE');
        $this->assertNotNull($owner->fresh()->phone_verified_at);
    }

    public function test_verification_needs_a_valid_number_and_a_configured_whatsapp_integration(): void
    {
        $this->fakeGreenApi();
        $noPhone = User::create(['name' => 'N', 'email' => 'n@example.com', 'password' => 'password', 'role' => 'student']);
        $this->as($noPhone)->postJson('/api/v1/student/whatsapp/phone/verify')->assertStatus(422)->assertJsonPath('code', 'PHONE_INVALID');

        config(['services.whatsapp.enabled' => false]);
        $s = $this->student('0501234567', verified: false);
        $this->as($s)->postJson('/api/v1/student/whatsapp/phone/verify')->assertStatus(503)->assertJsonPath('code', 'WHATSAPP_NOT_CONFIGURED');
        $this->assertSame(0, PhoneVerification::count());
    }

    // ---------------------------------------------------------------------- admin

    public function test_the_admin_syncs_participants_and_sees_masked_numbers_only(): void
    {
        Http::swap(new Factory());
        $group = $this->group();
        Http::fake(['api.green-api.com/*' => Http::response(['groupId' => $group->chat_id, 'participants' => [
            ['id' => '972501234567@c.us', 'isAdmin' => false], ['id' => '972508888888@c.us', 'isAdmin' => true],
        ]], 200)]);
        $s = $this->student('0501234567');
        $unverified = $this->student('0508888888', verified: false);
        $admin = $this->admin();

        $r = $this->as($admin)->postJson("/api/v1/admin/whatsapp/groups/{$group->id}/sync-participants")->assertOk();
        $this->assertSame(1, $r->json('matched'));
        $this->assertSame(2, $r->json('participants'));

        $list = $this->as($admin)->getJson("/api/v1/admin/whatsapp/groups/{$group->id}/participants")->assertOk();
        $this->assertStringNotContainsString('972501234567', $list->getContent(), 'numbers are masked');
        $this->assertSame(['matched' => 1, 'unverified_student' => 1], $list->json('counts'));

        // not approved: refused; students cannot use the admin endpoints
        $pending = $this->group(approved: false);
        $this->as($admin)->postJson("/api/v1/admin/whatsapp/groups/{$pending->id}/sync-participants")->assertStatus(422)->assertJsonPath('code', 'GROUP_NOT_APPROVED');
        $this->as($s)->postJson("/api/v1/admin/whatsapp/groups/{$group->id}/sync-participants")->assertForbidden();
        $this->as($s)->getJson('/api/v1/admin/whatsapp/match-reviews')->assertForbidden();
        $this->as($s)->postJson("/api/v1/admin/whatsapp/students/{$unverified->id}/phone", ['verified' => true])->assertForbidden();
    }

    public function test_a_provider_outage_is_reported_cleanly(): void
    {
        $group = $this->group();
        Http::swap(new Factory());
        Http::fake(['api.green-api.com/*' => Http::response(['error' => 'x'], 500)]);
        $this->as($this->admin())->postJson("/api/v1/admin/whatsapp/groups/{$group->id}/sync-participants")->assertStatus(502)->assertJsonPath('code', 'WHATSAPP_PROVIDER_ERROR');
    }

    public function test_missing_credentials_are_reported_cleanly(): void
    {
        config(['services.whatsapp.id_instance' => '', 'services.whatsapp.api_token' => '']);
        $group = $this->group();
        $this->as($this->admin())->postJson("/api/v1/admin/whatsapp/groups/{$group->id}/sync-participants")->assertStatus(503)->assertJsonPath('code', 'WHATSAPP_NOT_CONFIGURED');
    }
}
