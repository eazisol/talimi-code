<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\WhatsAppAuditLog;
use App\Models\WhatsAppGroup;
use App\Models\WhatsAppGroupMember;
use App\Models\WhatsAppGroupParticipant;
use App\Models\WhatsAppMatchReview;
use App\Services\GreenApiClient;
use App\Services\PhoneVerificationService;
use App\Services\WhatsAppMatcher;
use App\Support\PhoneNumber;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Automatic phone matching for approved WhatsApp groups: the student's own phone verification, and the administrator's participant
 * sync, review queue and overrides (see WhatsAppMatcher for the rules). Phone numbers are only ever shown masked.
 */
class WhatsAppMatchingController extends Controller
{
    public function __construct(
        private readonly GreenApiClient $client,
        private readonly WhatsAppMatcher $matcher,
        private readonly PhoneVerificationService $verification,
    ) {
    }

    // ------------------------------------------------------------------ student

    /** GET /student/whatsapp/phone */
    public function phoneStatus(Request $request): JsonResponse
    {
        $user = $request->user();
        $phone = PhoneNumber::normalize($user->phone);

        return response()->json(['data' => [
            'phone_set' => $phone !== null,
            'phone_masked' => $phone ? PhoneNumber::mask($phone) : null,
            'verified' => $user->phone_verified_at !== null && $user->phone_normalized === $phone,
            'verified_at' => $user->phone_verified_at?->toIso8601String(),
            'whatsapp_available' => (bool) config('services.whatsapp.enabled', false) && $this->client->hasCredentials(),
        ]]);
    }

    /** POST /student/whatsapp/phone/verify: sends the code. */
    public function startVerification(Request $request): JsonResponse
    {
        $masked = $this->verification->start($request->user());

        return response()->json(['data' => ['sent_to' => $masked, 'expires_in_minutes' => PhoneVerificationService::CODE_TTL_MINUTES]]);
    }

    /** POST /student/whatsapp/phone/confirm */
    public function confirmVerification(Request $request): JsonResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'regex:/^\d{6}$/']]);

        return response()->json(['data' => $this->verification->confirm($request->user(), $data['code'])]);
    }

    // -------------------------------------------------------------------- admin

    /** POST /admin/whatsapp/groups/{id}/sync-participants */
    public function syncParticipants(Request $request, int $id): JsonResponse
    {
        $group = WhatsAppGroup::findOrFail($id);
        if (! $group->admin_approved || ! $group->active) {
            return response()->json(['ok' => false, 'reason' => 'Approve the group before matching its participants.', 'code' => 'GROUP_NOT_APPROVED'], 422);
        }
        if (! config('services.whatsapp.enabled', false) || ! $this->client->hasCredentials()) {
            return response()->json(['ok' => false, 'reason' => 'The WhatsApp integration is not configured (Admin > Integrations).', 'code' => 'WHATSAPP_NOT_CONFIGURED'], 503);
        }

        try {
            $participants = $this->client->getGroupParticipants($group->chat_id);
        } catch (\Throwable $e) {
            return response()->json(['ok' => false, 'reason' => 'WhatsApp did not answer. Try again later.', 'code' => 'WHATSAPP_PROVIDER_ERROR'], 502);
        }

        return response()->json(['ok' => true] + $this->matcher->syncGroup($group, $participants, $request->user()->id));
    }

    /** GET /admin/whatsapp/groups/{id}/participants: masked numbers and what the matching decided for each. */
    public function participants(Request $request, int $id): JsonResponse
    {
        $group = WhatsAppGroup::findOrFail($id);
        $members = WhatsAppGroupMember::where('whatsapp_group_id', $group->id)->where('status', 'active')->get()->keyBy('matched_jid');
        $reviews = WhatsAppMatchReview::where('whatsapp_group_id', $group->id)->where('status', 'pending')->pluck('participant_id')->all();

        $rows = WhatsAppGroupParticipant::where('whatsapp_group_id', $group->id)->orderBy('id')->limit(500)->get()->map(function ($p) use ($members, $reviews) {
            $verified = User::where('phone_normalized', $p->phone)->whereNotNull('phone_verified_at')->where('role', 'student')->count();
            $any = User::where('phone_normalized', $p->phone)->where('role', 'student')->count();
            $state = $members->has($p->jid) ? 'matched'
                : (in_array($p->id, $reviews, true) ? 'needs_review'
                : ($verified > 0 ? 'verified_no_access' : ($any > 0 ? 'unverified_student' : 'no_student')));

            return ['id' => $p->id, 'phone' => PhoneNumber::mask($p->phone), 'is_admin' => $p->is_admin, 'state' => $state];
        });

        return response()->json(['data' => $rows, 'counts' => $rows->countBy('state')]);
    }

    /** GET /admin/whatsapp/match-reviews */
    public function reviews(Request $request): JsonResponse
    {
        $rows = WhatsAppMatchReview::where('status', 'pending')->with(['group:id,name', 'participant:id,phone'])->orderBy('id')->limit(200)->get()->map(function ($r) {
            $users = User::whereIn('id', $r->candidate_user_ids ?? [])->get(['id', 'name', 'email']);

            return [
                'id' => $r->id, 'group_id' => $r->whatsapp_group_id, 'group' => $r->group?->name, 'reason' => $r->reason,
                'phone' => PhoneNumber::mask($r->participant?->phone), 'candidates' => $users->map(fn ($u) => ['id' => $u->id, 'name' => $u->name, 'email' => $u->email]),
            ];
        });

        return response()->json(['data' => $rows]);
    }

    /** POST /admin/whatsapp/match-reviews/{id}/assign {user_id}: an administrator decides who the number belongs to. */
    public function assign(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['user_id' => ['required', 'integer']]);
        $review = WhatsAppMatchReview::where('status', 'pending')->findOrFail($id);
        abort_unless(in_array((int) $data['user_id'], array_map('intval', $review->candidate_user_ids ?? []), true), 422, 'Choose one of the candidates.');

        WhatsAppGroupMember::updateOrCreate(
            ['whatsapp_group_id' => $review->whatsapp_group_id, 'user_id' => (int) $data['user_id']],
            ['status' => 'active', 'source' => 'admin', 'matched_jid' => null, 'added_by' => $request->user()->id, 'revoked_by' => null, 'revoked_at' => null],
        );
        $review->update(['status' => 'resolved', 'resolved_by' => $request->user()->id, 'resolved_at' => now()]);
        WhatsAppAuditLog::record('match_review_assigned', $review->whatsapp_group_id, null, $request->user()->id, 'Administrator assigned an ambiguous number', ['user_id' => (int) $data['user_id']]);

        return response()->json(['ok' => true]);
    }

    /** POST /admin/whatsapp/match-reviews/{id}/dismiss */
    public function dismiss(Request $request, int $id): JsonResponse
    {
        $review = WhatsAppMatchReview::where('status', 'pending')->findOrFail($id);
        $review->update(['status' => 'dismissed', 'resolved_by' => $request->user()->id, 'resolved_at' => now()]);
        WhatsAppAuditLog::record('match_review_dismissed', $review->whatsapp_group_id, null, $request->user()->id, 'Administrator dismissed an ambiguous number');

        return response()->json(['ok' => true]);
    }

    /**
     * POST /admin/whatsapp/students/{id}/phone {verified: bool}: administrator override. Verifying runs the matching;
     * un-verifying takes back every membership the matching created for this student.
     */
    public function setPhoneVerified(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['verified' => ['required', 'boolean']]);
        $student = User::where('role', 'student')->findOrFail($id);
        $phone = PhoneNumber::normalize($student->phone);

        if ($data['verified']) {
            abort_if($phone === null, 422, 'The student has no valid phone number.');
            abort_if(User::where('phone_normalized', $phone)->whereNotNull('phone_verified_at')->where('id', '!=', $student->id)->exists(), 409, 'This number is verified on another account.');
            $student->forceFill(['phone_normalized' => $phone, 'phone_verified_at' => now()])->saveQuietly();
            WhatsAppAuditLog::record('phone_verified_by_admin', null, null, $request->user()->id, "Administrator verified the phone of student {$student->id}");

            return response()->json(['ok' => true, 'groups_joined' => $this->matcher->matchUser($student->refresh(), $request->user()->id)]);
        }

        $student->forceFill(['phone_verified_at' => null])->saveQuietly();
        $revoked = WhatsAppGroupMember::where('user_id', $student->id)->where('source', 'auto_phone')->where('status', 'active')
            ->update(['status' => 'revoked', 'revoked_at' => now(), 'revoked_by' => $request->user()->id]);
        WhatsAppAuditLog::record('phone_unverified_by_admin', null, null, $request->user()->id, "Administrator removed the verification of student {$student->id}; {$revoked} automatic memberships revoked");

        return response()->json(['ok' => true, 'revoked' => $revoked]);
    }
}
