<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\ForgotPasswordRequest;
use App\Http\Requests\LoginRequest;
use App\Http\Requests\OnboardingRequest;
use App\Http\Requests\RegisterRequest;
use App\Http\Requests\ResetPasswordRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Models\UsageCounter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;

class AuthController extends Controller
{
    public function register(RegisterRequest $request): JsonResponse
    {
        $user = User::create([
            'name' => $request->name,
            'email' => $request->email,
            'password' => Hash::make($request->password),
            'phone' => $request->input('phone'),
            'role' => $request->input('role') === 'mentor' ? 'mentor' : 'student',
            'locale' => $request->input('locale', 'en'),
        ]);

        $token = $user->createToken('auth_token')->plainTextToken;

        return response()->json([
            'message' => 'Registration successful',
            'user' => new UserResource($user),
            'token' => $token,
        ], 201);
    }

    public function onboarding(OnboardingRequest $request): JsonResponse
    {
        $user = $request->user();
        \Illuminate\Support\Facades\DB::transaction(function () use ($request, $user) {
            // Administrator-defined custom questions are validated first (a missing required answer refuses the whole submit).
            app(\App\Services\OnboardingForm::class)->saveAnswers($user, $user->role === 'student' ? 'student' : 'provider', (array) $request->input('custom', []));
            $user->update($request->validated());
        });

        return response()->json([
            'message' => 'Onboarding completed',
            'user' => new UserResource($user->fresh()),
        ]);
    }

    public function login(LoginRequest $request): JsonResponse
    {
        $user = User::where('email', $request->email)->first();

        if (!$user || !Hash::check($request->password, $user->password)) {
            return response()->json([
                'message' => 'Invalid credentials',
                'code' => 'INVALID_CREDENTIALS'
            ], 401);
        }

        $user->liftExpiredSuspension();

        if ($user->status === 'suspended') {
            return response()->json([
                'message' => 'Account suspended',
                'code' => 'ACCOUNT_SUSPENDED'
            ], 403);
        }

        if ($user->status === 'deactivated') {
            return response()->json([
                'message' => 'Account deactivated',
                'code' => 'ACCOUNT_DEACTIVATED'
            ], 403);
        }

        $token = $user->createToken('auth_token')->plainTextToken;

        return response()->json([
            'message' => 'Login successful',
            'user' => new UserResource($user),
            'token' => $token,
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json([
            'message' => 'Logged out successfully',
        ]);
    }

    public function me(Request $request): JsonResponse
    {
        $user = $request->user()->load(['college', 'major']);
        $plan = $user->currentPlan();
        $usage = $user->getCurrentUsage();

        $impersonatorId = $user->impersonatorId();

        return response()->json([
            'user' => new UserResource($user),
            'student_verification' => $user->latestStudentVerification ? [
                'status' => $user->latestStudentVerification->status,
                'rejection_reason' => $user->latestStudentVerification->rejection_reason,
            ] : null,
            // Null when plans haven't been seeded: a session must still resolve, never 500.
            'plan' => $plan ? [
                'id' => $plan->id,
                'code' => $plan->code,
                'name' => $plan->name,
            ] : null,
            'usage' => $usage,
            // Present only during impersonation, so the UI can warn loudly.
            'impersonation' => $impersonatorId ? [
                'by' => User::find($impersonatorId)?->only(['id', 'name']),
            ] : null,
        ]);
    }

    public function forgotPassword(ForgotPasswordRequest $request): JsonResponse
    {
        // The broker status (sent / unknown user / throttled) is ignored on purpose:
        // every outcome gets the same response, so this endpoint cannot reveal which
        // emails have accounts.
        Password::sendResetLink($request->only('email'));

        return response()->json([
            'message' => 'Reset link sent',
        ]);
    }

    public function resetPassword(ResetPasswordRequest $request): JsonResponse
    {
        $status = Password::reset(
            $request->only('email', 'password', 'token'),
            function ($user, $password) {
                $user->forceFill([
                    'password' => Hash::make($password),
                ])->setRememberToken(Str::random(60));
                $user->save();

                // A reset usually means the old password was lost or compromised,
                // so sign out every existing API session.
                $user->tokens()->delete();
            }
        );

        if ($status === Password::PASSWORD_RESET) {
            return response()->json(['message' => 'Password reset successful']);
        }

        // Report an unknown email the same way as a bad token, so this endpoint
        // does not reveal which emails have accounts.
        if ($status === Password::INVALID_USER) {
            $status = Password::INVALID_TOKEN;
        }

        return response()->json([
            'message' => 'Password reset failed',
            'code' => strtoupper($status),
        ], 400);
    }
}
