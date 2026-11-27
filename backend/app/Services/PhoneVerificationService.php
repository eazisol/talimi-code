<?php

namespace App\Services;

use App\Models\PhoneVerification;
use App\Models\User;
use App\Models\WhatsAppAuditLog;
use App\Support\PhoneNumber;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Hash;

/**
 * Proves that a student controls the phone number on their profile: a one-time 6-digit code is sent to THAT number on WhatsApp
 * (through the platform's Green API instance) and the student types it back. Only a hash of the code is stored, it expires,
 * attempts and resends are limited, and a number can be verified for one account only. Without a configured WhatsApp
 * integration the code cannot be delivered, so verification (and therefore automatic matching) is simply unavailable.
 */
class PhoneVerificationService
{
    public const CODE_TTL_MINUTES = 10;

    public const MAX_ATTEMPTS = 5;

    public const MIN_SECONDS_BETWEEN_CODES = 60;

    public const MAX_CODES_PER_HOUR = 3;

    public function __construct(private readonly GreenApiClient $client, private readonly WhatsAppMatcher $matcher)
    {
    }

    /** Sends a code. Returns the masked number it went to. */
    public function start(User $user): string
    {
        $phone = PhoneNumber::normalize($user->phone);
        if ($phone === null) {
            throw $this->fail('Add a valid phone number with its country code to your profile first.', 'PHONE_INVALID', 422);
        }
        if ($user->phone_verified_at !== null && $user->phone_normalized === $phone) {
            throw $this->fail('This number is already verified.', 'PHONE_ALREADY_VERIFIED', 409);
        }
        if (User::where('phone_normalized', $phone)->whereNotNull('phone_verified_at')->where('id', '!=', $user->id)->exists()) {
            throw $this->fail('This number is already verified on another account.', 'PHONE_IN_USE', 409);
        }
        if (! config('services.whatsapp.enabled', false) || ! $this->client->hasCredentials()) {
            throw $this->fail('Phone verification is not available yet.', 'WHATSAPP_NOT_CONFIGURED', 503);
        }

        $recent = PhoneVerification::where('user_id', $user->id)->where('created_at', '>=', now()->subHour())->orderByDesc('id')->get();
        if ($recent->count() >= self::MAX_CODES_PER_HOUR) {
            throw $this->fail('Too many codes requested. Try again later.', 'PHONE_CODE_LIMIT', 429);
        }
        if ($recent->first() && $recent->first()->created_at->gt(now()->subSeconds(self::MIN_SECONDS_BETWEEN_CODES))) {
            throw $this->fail('Please wait a minute before requesting another code.', 'PHONE_CODE_TOO_SOON', 429);
        }

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        try {
            $this->client->sendMessage($phone.'@c.us', "Your Talimi verification code is {$code}. It expires in ".self::CODE_TTL_MINUTES.' minutes. If you did not ask for it, ignore this message.');
        } catch (\Throwable) {
            throw $this->fail('The code could not be sent to WhatsApp. Check the number and try again.', 'PHONE_CODE_NOT_SENT', 502);
        }

        PhoneVerification::create([
            'user_id' => $user->id, 'phone_normalized' => $phone, 'code_hash' => Hash::make($code),
            'expires_at' => now()->addMinutes(self::CODE_TTL_MINUTES),
        ]);
        $user->forceFill(['phone_normalized' => $phone])->saveQuietly();
        WhatsAppAuditLog::record('phone_code_sent', null, null, $user->id, 'Verification code sent', ['phone' => PhoneNumber::mask($phone)]);

        return PhoneNumber::mask($phone);
    }

    /** Checks the code; on success the number is verified and the student is matched to the groups they are in. */
    public function confirm(User $user, string $code): array
    {
        $verification = PhoneVerification::where('user_id', $user->id)->whereNull('verified_at')->orderByDesc('id')->first();
        $phone = PhoneNumber::normalize($user->phone);

        if (! $verification || $phone === null || $verification->phone_normalized !== $phone || $verification->expires_at->isPast()) {
            throw $this->fail('That code has expired. Ask for a new one.', 'PHONE_CODE_EXPIRED', 422);
        }
        if ($verification->attempts >= self::MAX_ATTEMPTS) {
            throw $this->fail('Too many wrong attempts. Ask for a new code.', 'PHONE_CODE_ATTEMPTS', 429);
        }
        $verification->increment('attempts');

        if (! Hash::check(trim($code), $verification->code_hash)) {
            throw $this->fail('That code is not correct.', 'PHONE_CODE_WRONG', 422);
        }
        if (User::where('phone_normalized', $phone)->whereNotNull('phone_verified_at')->where('id', '!=', $user->id)->exists()) {
            throw $this->fail('This number is already verified on another account.', 'PHONE_IN_USE', 409);
        }

        $verification->forceFill(['verified_at' => now()])->save();
        $user->forceFill(['phone_normalized' => $phone, 'phone_verified_at' => now()])->saveQuietly();
        WhatsAppAuditLog::record('phone_verified', null, null, $user->id, 'Phone number verified by code', ['phone' => PhoneNumber::mask($phone)]);

        return ['verified' => true, 'groups_joined' => $this->matcher->matchUser($user->refresh(), $user->id)];
    }

    private function fail(string $message, string $code, int $status): HttpResponseException
    {
        return new HttpResponseException(response()->json(['message' => $message, 'code' => $code], $status));
    }
}
