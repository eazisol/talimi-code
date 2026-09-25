<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;

/**
 * Decides whether an account may use the paid provider features (availability,
 * bookings, earnings, the student roster) and whether it shows up in the public
 * marketplace. A provider is active only once an admin has both approved their
 * certificate AND switched on their provider plan.
 */
class ProviderAccess
{
    public const NOT_VERIFIED = 'PROVIDER_NOT_VERIFIED';

    public const REJECTED = 'PROVIDER_REJECTED';

    public const PLAN_INACTIVE = 'PROVIDER_PLAN_INACTIVE';

    /**
     * @return array{role_ok: bool, verification_status: string, rejection_reason: ?string, plan_active: bool, active: bool}
     */
    public function status(User $user): array
    {
        $user->loadMissing('mentorProfile');
        $profile = $user->mentorProfile;

        $roleOk = in_array($user->role, ['mentor', 'admin'], true);
        $verification = $profile?->verification_status ?? 'pending';
        $planActive = (bool) $user->provider_plan_active;

        return [
            'role_ok' => $roleOk,
            'verification_status' => $verification,
            'rejection_reason' => $profile?->rejection_reason,
            'plan_active' => $planActive,
            'active' => $roleOk && $verification === 'approved' && $planActive,
        ];
    }

    /** The subset of status() that is safe to hand to the signed-in user. */
    public function publicStatus(User $user): array
    {
        $status = $this->status($user);

        return [
            'verification_status' => $status['verification_status'],
            'rejection_reason' => $status['rejection_reason'],
            'plan_active' => $status['plan_active'],
            'active' => $status['active'],
        ];
    }

    /** Gate a provider-only action. Admins always pass. */
    public function assertActive(User $user): void
    {
        if ($user->role === 'admin') {
            return;
        }

        $status = $this->status($user);

        if ($status['active']) {
            return;
        }

        if (! $status['role_ok']) {
            $this->deny(self::NOT_VERIFIED, 'Mentor account required.');
        }

        if ($status['verification_status'] === 'rejected') {
            $this->deny(
                self::REJECTED,
                $status['rejection_reason']
                    ? 'Your provider application was not approved: '.$status['rejection_reason']
                    : 'Your provider application was not approved. Update your profile and resubmit.',
            );
        }

        if ($status['verification_status'] !== 'approved') {
            $this->deny(self::NOT_VERIFIED, 'Your provider application is still under review.');
        }

        $this->deny(self::PLAN_INACTIVE, 'Your provider plan is not active yet. An admin activates it after approval.');
    }

    /**
     * Mark every already-approved provider as having an active plan. Used by
     * the migration that introduced the entitlement so no live provider
     * disappeared on deploy. Returns how many users were switched on.
     */
    public static function grandfatherApprovedProviders(): int
    {
        return DB::table('users')
            ->where('provider_plan_active', false)
            ->whereIn('id', DB::table('mentor_profiles')
                ->where('verification_status', 'approved')
                ->select('user_id'))
            ->update([
                'provider_plan_active' => true,
                'provider_plan_activated_at' => now(),
            ]);
    }

    private function deny(string $code, string $message): never
    {
        throw new HttpResponseException(response()->json([
            'message' => $message,
            'code' => $code,
        ], 403));
    }
}
