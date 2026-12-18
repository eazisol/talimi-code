<?php

namespace App\Services;

use App\Models\User;
use App\Models\WhatsAppAuditLog;
use App\Models\WhatsAppGroup;
use App\Models\WhatsAppGroupMember;
use App\Models\WhatsAppGroupParticipant;
use App\Models\WhatsAppMatchReview;
use App\Support\PhoneNumber;
use Illuminate\Support\Facades\DB;

/**
 * Automatic matching of students to approved WhatsApp groups by phone number (#63, client decision 2026-11-27).
 *
 * Rules (never relaxed):
 *  - only an admin-APPROVED, active group is ever matched;
 *  - the student's number must be VERIFIED (proved by a one-time code sent to it on WhatsApp) and the account an active student;
 *  - an unverified number never grants anything, however well it matches;
 *  - exactly one student for a participant: an unambiguous match gets an active membership (source "auto_phone");
 *    an ambiguous one goes to the review queue for an administrator and grants nothing;
 *  - a membership an administrator revoked is never re-granted automatically;
 *  - when a participant leaves the group, the memberships the matching created for that number are revoked;
 *    memberships an administrator granted by hand stay until an administrator revokes them;
 *  - everything is written to the WhatsApp audit log.
 */
class WhatsAppMatcher
{
    /**
     * Replaces the group's participant list with the one Green API just reported and re-runs the matching.
     *
     * @param  array<int, array{id?:string,isAdmin?:bool,isSuperAdmin?:bool}>  $participants
     * @return array{participants:int,matched:int,revoked:int,reviews:int}
     */
    public function syncGroup(WhatsAppGroup $group, array $participants, ?int $actorId = null): array
    {
        if (! $group->admin_approved || ! $group->active) {
            return ['participants' => 0, 'matched' => 0, 'revoked' => 0, 'reviews' => 0];
        }

        return DB::transaction(function () use ($group, $participants, $actorId) {
            $seen = [];
            foreach ($participants as $p) {
                $jid = $p['id'] ?? null;
                $phone = PhoneNumber::fromJid(is_string($jid) ? $jid : null);
                if ($phone === null) {
                    continue; // lids, groups or malformed ids are not personal numbers we can match
                }
                $seen[$jid] = true;
                WhatsAppGroupParticipant::updateOrCreate(
                    ['whatsapp_group_id' => $group->id, 'jid' => $jid],
                    ['phone' => $phone, 'is_admin' => (bool) (($p['isAdmin'] ?? false) || ($p['isSuperAdmin'] ?? false)), 'last_seen_at' => now()],
                );
            }
            // people who are no longer in the group
            WhatsAppGroupParticipant::where('whatsapp_group_id', $group->id)->whereNotIn('jid', array_keys($seen) ?: [''])->delete();

            $revoked = $this->revokeDeparted($group, array_keys($seen), $actorId);
            $matched = 0;
            $reviews = 0;
            foreach (WhatsAppGroupParticipant::where('whatsapp_group_id', $group->id)->get() as $participant) {
                [$m, $r] = $this->matchParticipant($group, $participant, $actorId);
                $matched += $m;
                $reviews += $r;
            }

            $group->forceFill(['member_count' => count($seen)])->save();
            WhatsAppAuditLog::record('participants_synced', $group->id, null, $actorId, 'Participants synced: '.count($seen)." in the group, {$matched} newly matched, {$revoked} revoked, {$reviews} for review");

            return ['participants' => count($seen), 'matched' => $matched, 'revoked' => $revoked, 'reviews' => $reviews];
        });
    }

    /**
     * A student just verified their number: check it against the participants already known for every approved group.
     *
     * @return int memberships granted
     */
    public function matchUser(User $user, ?int $actorId = null): int
    {
        if (! $this->eligible($user)) {
            return 0;
        }

        $granted = 0;
        $participants = WhatsAppGroupParticipant::where('phone', $user->phone_normalized)
            ->whereHas('group', fn ($q) => $q->where('admin_approved', true)->where('active', true))->with('group')->get();
        foreach ($participants as $participant) {
            [$m] = $this->matchParticipant($participant->group, $participant, $actorId);
            $granted += $m;
        }

        return $granted;
    }

    /** @return array{0:int,1:int} [granted, reviews created] */
    private function matchParticipant(WhatsAppGroup $group, WhatsAppGroupParticipant $participant, ?int $actorId): array
    {
        $candidates = User::where('phone_normalized', $participant->phone)
            ->whereNotNull('phone_verified_at')->where('role', 'student')->where('status', 'active')->pluck('id')->all();

        if ($candidates === []) {
            return [0, 0]; // nobody with a verified number: nothing to grant (an unverified match never counts)
        }

        if (count($candidates) > 1) {
            return [0, $this->review($group, $participant, 'ambiguous_phone', $candidates)];
        }

        $userId = $candidates[0];
        $member = WhatsAppGroupMember::where('whatsapp_group_id', $group->id)->where('user_id', $userId)->first();

        if ($member && $member->status === 'active') {
            if ($member->source === 'auto_phone' && $member->matched_jid !== $participant->jid) {
                $member->forceFill(['matched_jid' => $participant->jid])->save();
            }

            return [0, 0]; // already has access: never a duplicate
        }

        if ($member && $member->revoked_by !== null) {
            // an administrator took this away: the automation does not undo that
            WhatsAppAuditLog::record('auto_match_skipped_revoked', $group->id, null, $actorId, "Matched number not re-granted: access was revoked by an administrator (user {$userId})", ['user_id' => $userId]);

            return [0, 0];
        }

        WhatsAppGroupMember::updateOrCreate(
            ['whatsapp_group_id' => $group->id, 'user_id' => $userId],
            ['status' => 'active', 'source' => 'auto_phone', 'matched_jid' => $participant->jid, 'added_by' => null, 'revoked_by' => null, 'revoked_at' => null],
        );
        WhatsAppAuditLog::record('auto_matched', $group->id, null, $actorId, "Student {$userId} matched to the group by a verified phone number", ['user_id' => $userId, 'phone' => PhoneNumber::mask($participant->phone)]);

        return [1, 0];
    }

    /** Revokes the memberships created by matching whose number is no longer a participant. */
    private function revokeDeparted(WhatsAppGroup $group, array $currentJids, ?int $actorId): int
    {
        $count = 0;
        $members = WhatsAppGroupMember::where('whatsapp_group_id', $group->id)->where('status', 'active')->where('source', 'auto_phone')->get();
        foreach ($members as $member) {
            if ($member->matched_jid !== null && in_array($member->matched_jid, $currentJids, true)) {
                continue;
            }
            $member->forceFill(['status' => 'revoked', 'revoked_at' => now(), 'revoked_by' => null])->save();
            WhatsAppAuditLog::record('auto_revoked_left_group', $group->id, null, $actorId, "Access removed: student {$member->user_id} is no longer in the WhatsApp group", ['user_id' => $member->user_id]);
            $count++;
        }

        return $count;
    }

    private function review(WhatsAppGroup $group, WhatsAppGroupParticipant $participant, string $reason, array $candidates): int
    {
        // One review per participant and reason, for good: once an administrator resolved or dismissed it, it is not reopened.
        $existing = WhatsAppMatchReview::where('participant_id', $participant->id)->where('reason', $reason)->first();
        if ($existing) {
            if ($existing->status === 'pending') {
                $existing->update(['candidate_user_ids' => $candidates]);
            }

            return 0;
        }
        WhatsAppMatchReview::create([
            'whatsapp_group_id' => $group->id, 'participant_id' => $participant->id, 'reason' => $reason,
            'candidate_user_ids' => $candidates, 'status' => 'pending',
        ]);
        WhatsAppAuditLog::record('match_needs_review', $group->id, null, null, 'A phone number matched more than one student: needs an administrator', ['reason' => $reason]);

        return 1;
    }

    private function eligible(User $user): bool
    {
        return $user->role === 'student' && $user->status === 'active' && $user->phone_verified_at !== null && $user->phone_normalized !== null;
    }
}
