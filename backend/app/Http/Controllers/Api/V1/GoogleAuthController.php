<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Jobs\SyncGoogleCalendarJob;
use App\Models\User;
use App\Services\ConfigurableGoogleProvider;
use App\Services\GoogleService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Laravel\Socialite\Facades\Socialite;

class GoogleAuthController extends Controller
{
    public function __construct(private readonly GoogleService $google) {}

    /**
     * Step 1 (login) — send the browser to Google's consent screen.
     */
    public function redirect(Request $request)
    {
        if (! $this->isConfigured()) {
            // Popup/native flows navigate here directly, so land on the SPA callback with a readable error.
            if ($request->wantsJson() && ! $request->query('follow')) {
                return $this->notConfiguredResponse();
            }

            return redirect()->away($this->callbackUrl($request->boolean('mobile')).'?error='.urlencode(self::NOT_CONFIGURED_MESSAGE));
        }

        $url = $this->authorizationUrl('login', null, $request->boolean('mobile'));

        if ($request->wantsJson() && ! $request->query('follow')) {
            return response()->json(['authorization_url' => $url]);
        }

        return redirect()->away($url);
    }

    /**
     * Step 1 (Drive) — authenticated: returns the consent URL that adds Drive scopes
     * to the signed-in user's Google grant.
     */
    public function driveUrl(Request $request): JsonResponse
    {
        if (! $this->isConfigured()) {
            return $this->notConfiguredResponse();
        }

        return response()->json([
            'authorization_url' => $this->authorizationUrl('drive', $request->user()->id, $request->boolean('mobile')),
        ]);
    }

    /**
     * Step 1 (Calendar) — authenticated: consent URL that adds Calendar scopes
     * to the signed-in user's Google grant.
     */
    public function calendarUrl(Request $request): JsonResponse
    {
        if (! $this->isConfigured()) {
            return $this->notConfiguredResponse();
        }

        return response()->json([
            'authorization_url' => $this->authorizationUrl('calendar', $request->user()->id, $request->boolean('mobile')),
        ]);
    }

    private const NOT_CONFIGURED_MESSAGE = 'Google sign-in is not available yet. Please use email and password, or try again later.';

    /** Google OAuth credentials are supplied by the environment; absent until configured after staging. */
    private function isConfigured(): bool
    {
        return filled(config('services.google.client_id')) && filled(config('services.google.client_secret'));
    }

    private function notConfiguredResponse(): JsonResponse
    {
        return response()->json([
            'message' => self::NOT_CONFIGURED_MESSAGE,
            'code' => 'GOOGLE_NOT_CONFIGURED',
        ], 503);
    }

    /** Socialite's Google driver, with endpoints taken from config (stub-friendly). */
    private function driver()
    {
        $customised = config('services.google.oauth_auth_url', GoogleService::DEFAULT_AUTH_URL) !== GoogleService::DEFAULT_AUTH_URL
            || config('services.google.oauth_token_url', GoogleService::DEFAULT_TOKEN_URL) !== GoogleService::DEFAULT_TOKEN_URL
            || GoogleService::apiBase() !== GoogleService::DEFAULT_API_BASE;

        // Production keeps Socialite's stock driver; only a configured stub swaps it.
        return $customised
            ? Socialite::buildProvider(ConfigurableGoogleProvider::class, config('services.google'))
            : Socialite::driver('google');
    }

    private function authorizationUrl(string $intent, ?int $userId, bool $mobile = false): string
    {
        $state = Str::random(40);
        Cache::put("google:state:{$state}", ['intent' => $intent, 'user_id' => $userId, 'mobile' => $mobile], now()->addMinutes(10));

        $scopes = GoogleService::LOGIN_SCOPES;
        if ($intent === 'drive') {
            $scopes = array_merge($scopes, GoogleService::DRIVE_SCOPES);
        }
        if ($intent === 'calendar') {
            $scopes = array_merge($scopes, GoogleService::CALENDAR_SCOPES);
        }

        return $this->driver()
            ->stateless()
            ->scopes($scopes)
            ->with([
                'access_type' => 'offline',
                'prompt' => 'consent',
                'include_granted_scopes' => 'true',
                'state' => $state,
            ])
            ->redirect()
            ->getTargetUrl();
    }

    /**
     * Step 2 — Google redirects here. We never hand the tokens to the browser:
     * a short-lived one-time code is passed to the SPA instead.
     */
    public function callback(Request $request)
    {
        $frontend = rtrim(config('app.frontend_url'), '/');
        $state = Cache::pull('google:state:'.$request->query('state', ''));

        if (! $state) {
            return redirect()->away($frontend.'/auth/callback?error='.urlencode('Expired or invalid OAuth state. Please try again.'));
        }

        if (($state['intent'] ?? '') === 'diagnostic') {
            return $this->diagnosticCallback($request, $state);
        }

        $callback = $this->callbackUrl((bool) ($state['mobile'] ?? false));

        // The person pressed "Cancel"/"Deny" on Google's consent screen (or Google
        // refused the request). Nothing was granted, so nothing is stored.
        if ($request->query('error')) {
            $message = $request->query('error') === 'access_denied'
                ? 'Google access was not granted. You can try again whenever you are ready.'
                : 'Google sign-in failed. Please try again.';

            return redirect()->away($callback.'?error='.urlencode($message));
        }

        try {
            $googleUser = $this->driver()->stateless()->user();
        } catch (\Throwable $e) {
            report($e);

            return redirect()->away($callback.'?error='.urlencode('Google sign-in failed. Please try again.'));
        }

        // Prefer scopes from the token response (Socialite approvedScopes), never the
        // redirect query string which an attacker can spoof.
        $grantedScopes = array_values(array_filter(
            is_array($googleUser->approvedScopes ?? null)
                ? $googleUser->approvedScopes
                : explode(' ', (string) ($googleUser->approvedScopes ?? ''))
        ));

        if (in_array($state['intent'], ['drive', 'calendar'], true)) {
            // Do not attach tokens from the OAuth callback alone: the cache state
            // names the initiating user, but the browser completing consent may
            // not be that user's session. Park the grant behind a one-time code
            // that only the authenticated initiator can confirm.
            if (! $state['user_id']) {
                return redirect()->away($callback.'?error='.urlencode('Session expired. Please log in again.'));
            }

            $link = Str::random(48);
            Cache::put("google:link:{$link}", [
                'intent' => $state['intent'],
                'user_id' => (int) $state['user_id'],
                'token' => $googleUser->token,
                'refresh_token' => $googleUser->refreshToken,
                'expires_in' => $googleUser->expiresIn,
                'scopes' => $grantedScopes,
                'email' => $googleUser->getEmail(),
            ], now()->addMinutes(5));

            $complete = $this->linkCompleteUrl((bool) ($state['mobile'] ?? false));

            // Mobile deep-links only open /auth/callback; the SPA forwards to complete.
            if ($state['mobile'] ?? false) {
                return redirect()->away($complete.'?link='.$link);
            }

            return redirect()->away($complete.'?code='.$link);
        }

        // Google vouches for the address only when it says so. Without that, an
        // attacker could create a Google account that merely *claims* someone
        // else's email and be signed in to (or sign up as) that person.
        $emailVerified = filter_var(data_get($googleUser, 'user.email_verified'), FILTER_VALIDATE_BOOLEAN);

        $user = User::where('google_id', $googleUser->getId())->first();
        $linkedByEmail = false;

        if (! $user && $googleUser->getEmail()) {
            if (! $emailVerified) {
                return redirect()->away($callback.'?error='.urlencode('Your Google email address is not verified, so it cannot be used to sign in.'));
            }

            $user = User::where('email', $googleUser->getEmail())->first();
            $linkedByEmail = (bool) $user;

            // The account is already tied to a different Google identity: never re-point it.
            if ($user && $user->google_id && $user->google_id !== $googleUser->getId()) {
                return redirect()->away($callback.'?error='.urlencode('This email is already linked to a different Google account.'));
            }
        }

        // No account yet: never create one silently. Park the Google identity and
        // send the person through registration with their name and email filled in.
        if (! $user) {
            if (! $emailVerified) {
                return redirect()->away($callback.'?error='.urlencode('Your Google email address is not verified, so it cannot be used to sign up.'));
            }

            $signup = Str::random(48);
            Cache::put("google:signup:{$signup}", [
                'google_id' => $googleUser->getId(),
                'email' => $googleUser->getEmail(),
                'name' => $googleUser->getName() ?: Str::before((string) $googleUser->getEmail(), '@'),
                'avatar' => $googleUser->getAvatar(),
                'token' => $googleUser->token,
                'refresh_token' => $googleUser->refreshToken,
                'expires_in' => $googleUser->expiresIn,
                'scopes' => $grantedScopes,
            ], now()->addMinutes(30));

            return redirect()->away($callback.'?signup='.$signup);
        }

        if ($user->status === 'deactivated') {
            return redirect()->away($callback.'?error='.urlencode('This account has been deactivated.'));
        }

        $user->liftExpiredSuspension();

        if ($user->status === 'suspended') {
            return redirect()->away($callback.'?error='.urlencode('Account suspended.'));
        }

        // The local account was never email-verified, so whoever registered it may not
        // own the address (pre-registration hijack). Proving ownership through Google
        // takes it over: cut off any password and session set up beforehand.
        if ($linkedByEmail && ! $user->email_verified_at) {
            $user->forceFill(['password' => Str::random(64)])->save();
            $user->tokens()->delete();
        }

        $user->forceFill([
            'google_id' => $googleUser->getId(),
            'google_avatar_url' => $googleUser->getAvatar(),
            'email_verified_at' => $user->email_verified_at ?? now(),
        ])->save();

        $this->google->storeTokens($user, $googleUser->token, $googleUser->refreshToken, $googleUser->expiresIn, $grantedScopes, $googleUser->getEmail());

        $code = Str::random(48);
        Cache::put("google:code:{$code}", [
            'user_id' => $user->id,
            'is_new' => false,
        ], now()->addMinutes(5));

        return redirect()->away($callback.'?code='.$code);
    }

    /**
     * Registration prefill — what Google told us about someone who has no account yet.
     * Reading it does not consume the code; completing the signup does.
     */
    public function signupPrefill(Request $request): JsonResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:128']]);
        $pending = Cache::get('google:signup:'.$data['code']);

        if (! $pending) {
            return response()->json(['message' => 'This Google sign-in has expired. Please start again.', 'code' => 'INVALID_CODE'], 400);
        }

        return response()->json([
            'email' => $pending['email'],
            'name' => $pending['name'],
            'avatar' => $pending['avatar'] ?? null,
        ]);
    }

    /**
     * Completes registration for a Google identity parked by the callback. The email
     * always comes from Google (already verified); the name may be edited.
     */
    public function completeSignup(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:128'],
            'name' => ['required', 'string', 'max:255'],
            'role' => ['nullable', 'in:student,mentor'],
            'phone' => ['nullable', 'string', 'max:50'],
            'locale' => ['nullable', 'in:en,he,ar'],
            'age_confirmed' => ['accepted'], // D-3: same minimum-age confirmation as e-mail sign-up
        ]);

        $pending = Cache::get('google:signup:'.$data['code']);

        if (! $pending) {
            return response()->json(['message' => 'This Google sign-in has expired. Please start again.', 'code' => 'INVALID_CODE'], 400);
        }

        // Someone may have registered this address in the meantime: hand them to login.
        if (User::where('email', $pending['email'])->orWhere('google_id', $pending['google_id'])->exists()) {
            Cache::forget('google:signup:'.$data['code']);

            return response()->json([
                'message' => 'An account with this email already exists. Please log in with Google instead.',
                'code' => 'ALREADY_REGISTERED',
            ], 409);
        }

        $user = User::create([
            'name' => trim($data['name']),
            'email' => $pending['email'],
            // The column is NOT NULL; an unguessable value keeps password login off
            // until the person sets one through "forgot password".
            'password' => Str::random(64),
            'phone' => $data['phone'] ?? null,
            'role' => ($data['role'] ?? 'student') === 'mentor' ? 'mentor' : 'student',
            'locale' => $data['locale'] ?? 'en',
            'email_verified_at' => now(),
        ]);

        $user->forceFill([
            'google_id' => $pending['google_id'],
            'google_avatar_url' => $pending['avatar'] ?? null,
        ])->save();

        $this->google->storeTokens(
            $user,
            $pending['token'] ?? null,
            $pending['refresh_token'] ?? null,
            $pending['expires_in'] ?? null,
            (array) ($pending['scopes'] ?? []),
            $pending['email'] ?? null,
        );

        Cache::forget('google:signup:'.$data['code']);

        return response()->json([
            'message' => 'Registration successful',
            'token' => $user->createToken('auth_token')->plainTextToken,
            'user' => new UserResource($user),
            'is_new' => true,
            'needs_onboarding' => $user->role === UserRole::Student->value,
        ], 201);
    }

    private function callbackUrl(bool $mobile): string
    {
        if ($mobile) {
            return 'co.talimi.mobile://auth/callback';
        }

        return rtrim(config('app.frontend_url'), '/').'/auth/callback';
    }

    /**
     * Where the SPA finishes a Drive/Calendar link. Mobile stays on the auth
     * callback deep-link path so Capacitor can open the in-app WebView.
     */
    private function linkCompleteUrl(bool $mobile): string
    {
        if ($mobile) {
            return 'co.talimi.mobile://auth/callback';
        }

        return rtrim(config('app.frontend_url'), '/').'/auth/google/complete';
    }

    /**
     * Authenticated finish for Drive/Calendar OAuth: binds the parked Google
     * grant to the signed-in user only when they match the initiator.
     */
    public function confirmLink(Request $request): JsonResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:128']]);

        $payload = Cache::get('google:link:'.$data['code']);
        if (! $payload) {
            return response()->json(['message' => 'Invalid or expired code', 'code' => 'INVALID_CODE'], 400);
        }

        if ((int) $payload['user_id'] !== (int) $request->user()->id) {
            return response()->json([
                'message' => 'This Google link belongs to a different account. Please start again while signed in.',
                'code' => 'FORBIDDEN',
            ], 403);
        }

        Cache::forget('google:link:'.$data['code']);

        $user = $request->user();
        $intent = (string) ($payload['intent'] ?? '');

        $this->google->storeTokens(
            $user,
            $payload['token'] ?? null,
            $payload['refresh_token'] ?? null,
            $payload['expires_in'] ?? null,
            (array) ($payload['scopes'] ?? []),
            $payload['email'] ?? null,
        );

        // Google's consent screen lets people untick individual permissions.
        // Reporting "connected" when the permission was withheld would leave
        // the UI claiming a link that cannot work.
        $granted = $intent === 'calendar'
            ? $this->google->hasCalendarAccess($user)
            : $this->google->hasDriveAccess($user);

        if (! $granted) {
            return response()->json([
                'message' => $intent === 'calendar'
                    ? 'Google Calendar permission was not granted. Please tick the calendar permission and try again.'
                    : 'Google Drive permission was not granted. Please tick the Drive permission and try again.',
                'code' => 'PERMISSION_DENIED',
            ], 400);
        }

        // Seed the calendar straight away so the user sees their bookings
        // without waiting for the hourly job.
        if ($intent === 'calendar') {
            SyncGoogleCalendarJob::dispatch($user);
        }

        return response()->json([
            'message' => 'Google account linked',
            'connected' => $intent,
        ]);
    }

    /**
     * Step 3 — the SPA swaps the one-time code for a Sanctum token.
     */
    public function exchange(Request $request): JsonResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:128']]);

        $payload = Cache::pull('google:code:'.$data['code']);
        if (! $payload) {
            return response()->json(['message' => 'Invalid or expired code', 'code' => 'INVALID_CODE'], 400);
        }

        $user = User::find($payload['user_id']);
        if (! $user) {
            return response()->json(['message' => 'User not found', 'code' => 'NOT_FOUND'], 404);
        }

        return response()->json([
            'message' => 'Login successful',
            'token' => $user->createToken('auth_token')->plainTextToken,
            'user' => new UserResource($user),
            'is_new' => (bool) $payload['is_new'],
            'needs_onboarding' => $user->role === UserRole::Student->value && (! $user->college_id || ! $user->major_id),
        ]);
    }

    /** Authorization URL for the Admin > Integrations Google test (sign-in scopes only, nothing is linked). */
    public function diagnosticUrl(int $adminId): string
    {
        return $this->authorizationUrl('diagnostic', $adminId, false);
    }

    /** Callback branch of the diagnostic test: records only the outcome; the Google user and tokens are discarded. */
    private function diagnosticCallback(Request $request, array $state)
    {
        $back = rtrim(config('app.frontend_url'), '/').'/admin/integrations?tab=google_oauth&diag=';
        $key = 'google:diag:'.(int) $state['user_id'];
        if ($request->query('error')) {
            Cache::put($key, ['ok' => false, 'message' => $request->query('error') === 'access_denied' ? 'Access was denied on the Google consent screen.' : 'Google refused the request.'], 600);

            return redirect()->away($back.'error');
        }
        try {
            $googleUser = $this->driver()->stateless()->user();
        } catch (\Throwable $e) {
            Cache::put($key, ['ok' => false, 'message' => 'Google rejected the client credentials or the redirect URI does not match.'], 600);

            return redirect()->away($back.'error');
        }
        $scopes = is_array($googleUser->approvedScopes ?? null) ? $googleUser->approvedScopes : explode(' ', (string) ($googleUser->approvedScopes ?? ''));
        $email = (string) $googleUser->getEmail();
        Cache::put($key, ['ok' => true, 'domain' => str_contains($email, '@') ? substr(strrchr($email, '@'), 1) : null, 'scopes' => array_values(array_filter($scopes))], 600);

        return redirect()->away($back.'ok');
    }
}
