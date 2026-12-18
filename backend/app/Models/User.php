<?php

namespace App\Models;

use App\Services\EmailService;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Log;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable;

    public const DEFAULT_NOTIFICATION_PREFERENCES = [
        'email_summaries' => true,
        'email_sessions' => true,
        'product_updates' => false,
    ];

    protected static function booted(): void
    {
        static::saved(function (User $user) {
            if ($user->wasChanged('phone')) {
                WhatsAppGroupMember::where('user_id', $user->id)->where('source', 'auto_phone')->where('status', 'active')
                    ->update(['status' => 'revoked', 'revoked_at' => now()]);
            }
        });

        static::saving(function (User $user) {
            if (! $user->exists || $user->isDirty('phone')) {
                $user->phone_normalized = \App\Support\PhoneNumber::normalize($user->phone);
                if ($user->exists && $user->isDirty('phone')) {
                    // A new number is a number nobody has proven yet.
                    $user->phone_verified_at = null;
                }
            }
        });
    }

    protected $fillable = [
        'name', 'email', 'phone', 'password', 'role', 'locale',
        'country', 'college_id', 'major_id', 'study_year',
        'avatar_path', 'bio', 'level', 'status', 'notification_preferences', 'show_email', 'accept_message_requests',
        'email_verified_at',
    ];

    /**
     * QA B-37: a suspension with an end date ends by itself the first time the account is used afterwards.
     * Returns true when the account was reinstated. Suspensions without an end date are never lifted here.
     */
    public function liftExpiredSuspension(): bool
    {
        if ($this->status !== 'suspended' || ! $this->suspended_until || $this->suspended_until->isFuture()) {
            return false;
        }

        $this->forceFill(['status' => 'active', 'suspension_reason' => null, 'suspended_until' => null])->save();

        return true;
    }

    protected $hidden = [
        'password', 'remember_token', 'google_refresh_token', 'google_access_token', 'stripe_customer_id', 'stripe_customer_id_live',
    ];

    protected $attributes = [
        'notification_preferences' => '{"email_summaries":true,"email_sessions":true,"product_updates":false}',
    ];

    /**
     * Send the password-reset link through the Talimi email integration when it is
     * enabled and has an API key; otherwise fall back to the framework notification.
     *
     * The URL comes from the same ResetPassword notification the fallback uses, so
     * AppServiceProvider's frontend link format ({FRONTEND_URL}/reset-password?token&email)
     * is reused. Neither the token nor the URL is ever logged here, and a CRM failure
     * must not break the (indistinguishable-by-design) forgot-password response.
     *
     * @param  string  $token
     */
    public function sendPasswordResetNotification($token): void
    {
        // Never inline: see SendPasswordResetEmailJob for why. Without a queue worker (the project
        // default, TALIMI_EMAIL_QUEUE=false) it runs right after the response is sent, so it still
        // works with no worker and the caller never waits for SMTP.
        if (config('services.talimi_email.queue', false)) {
            \App\Jobs\SendPasswordResetEmailJob::dispatch($this->id, (string) $token);

            return;
        }
        $id = $this->id;
        defer(fn () => \App\Jobs\SendPasswordResetEmailJob::dispatchSync($id, (string) $token));
    }

    /**
     * Provider feedback ST-3: an e-mail address is shown to another person only when its owner switched it on
     * (default off). The owner and administrators always see it.
     */
    public function emailVisibleTo(?self $viewer): bool
    {
        if (! $viewer) {
            return false;
        }

        return $viewer->id === $this->id || $viewer->role === 'admin' || (bool) $this->show_email;
    }

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'suspended_until' => 'datetime',
            'password' => 'hashed',
            'study_year' => 'integer',
            'level' => 'integer',
            'notification_preferences' => 'array',
            'provider_plan_active' => 'boolean',
            'show_email' => 'boolean',
            'accept_message_requests' => 'boolean',
            'username_changed_at' => 'datetime',
            'provider_plan_activated_at' => 'datetime',
            'google_scopes' => 'array',
            'google_token_expires_at' => 'datetime',
            'google_calendar_synced_at' => 'datetime',
            'admin_permissions' => 'array',
            'phone_verified_at' => 'datetime',
        ];
    }

    public function college(): BelongsTo
    {
        return $this->belongsTo(College::class);
    }

    public function major(): BelongsTo
    {
        return $this->belongsTo(Major::class);
    }

    public function mentorProfile(): HasOne
    {
        return $this->hasOne(MentorProfile::class);
    }

    public function studentVerifications(): HasMany
    {
        return $this->hasMany(StudentVerification::class);
    }

    public function latestStudentVerification(): HasOne
    {
        return $this->hasOne(StudentVerification::class)->latestOfMany();
    }

    /** True when the student's latest proof of enrolment has been approved. */
    public function isVerifiedStudent(): bool
    {
        return $this->role === 'student'
            && $this->latestStudentVerification?->status === 'approved';
    }

    public function courses(): HasMany
    {
        return $this->hasMany(Course::class);
    }

    public function books(): HasMany
    {
        return $this->hasMany(Book::class);
    }

    public function lectures(): HasMany
    {
        return $this->hasMany(Lecture::class);
    }

    public function folders(): HasMany
    {
        return $this->hasMany(Folder::class);
    }

    public function flashcardDecks(): HasMany
    {
        return $this->hasMany(FlashcardDeck::class);
    }

    public function glossaryTerms(): HasMany
    {
        return $this->hasMany(GlossaryTerm::class);
    }

    public function quizzes(): HasMany
    {
        return $this->hasMany(Quiz::class);
    }

    public function quizAttempts(): HasMany
    {
        return $this->hasMany(QuizAttempt::class);
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    public function usageCounters(): HasMany
    {
        return $this->hasMany(UsageCounter::class);
    }

    public function aiRequests(): HasMany
    {
        return $this->hasMany(AiRequest::class);
    }

    public function appNotifications(): HasMany
    {
        return $this->hasMany(AppNotification::class);
    }

    public function assistantConversations(): HasMany
    {
        return $this->hasMany(AssistantConversation::class);
    }

    public function assistantPreference(): HasOne
    {
        return $this->hasOne(UserAssistantPreference::class);
    }

    public function studentAssignments(): HasMany
    {
        return $this->hasMany(StudentAssignment::class);
    }

    public function studentGoals(): HasMany
    {
        return $this->hasMany(StudentGoal::class);
    }

    public function studentReminders(): HasMany
    {
        return $this->hasMany(StudentReminder::class);
    }

    public function calendarEvents(): HasMany
    {
        return $this->hasMany(CalendarEvent::class);
    }

    public function studyActivities(): HasMany
    {
        return $this->hasMany(StudyActivity::class);
    }

    public function weeklyGoals(): HasMany
    {
        return $this->hasMany(WeeklyGoal::class);
    }

    public function supportReports(): HasMany
    {
        return $this->hasMany(SupportReport::class);
    }

    public function majors(): BelongsToMany
    {
        return $this->belongsToMany(Major::class, 'college_major', 'college_id', 'major_id')
            ->through(College::class);
    }

    public function activeSubscription()
    {
        return $this->subscriptions()->where('status', 'active')->latest()->first();
    }

    public function currentPlan()
    {
        return $this->activeSubscription()?->plan ?? Plan::where('code', 'free')->first();
    }

    /**
     * Upload allowance for the current period: weekly on the Free plan (3 lectures), monthly on the others.
     * Keys: mode, uploads_used, uploads_limit, remaining, period_start, renews_at, timezone, max_lecture_minutes.
     */
    public function getCurrentUsage(): array
    {
        return app(\App\Services\UploadQuota::class)->summary($this);
    }

    /**
     * Marker written into an impersonation token's abilities. The token still
     * carries '*' so the app behaves normally; this only records who is driving.
     */
    public const IMPERSONATION_ABILITY = 'impersonated-by:';

    /** The admin driving this session, or null on a normal login. */
    public function impersonatorId(): ?int
    {
        $token = $this->currentAccessToken();

        // Session-guard requests hand back a TransientToken with no abilities.
        if (! $token || ! is_array($token->abilities ?? null)) {
            return null;
        }

        foreach ($token->abilities as $ability) {
            if (is_string($ability) && str_starts_with($ability, self::IMPERSONATION_ABILITY)) {
                return (int) substr($ability, strlen(self::IMPERSONATION_ABILITY)) ?: null;
            }
        }

        return null;
    }

    public function isImpersonated(): bool
    {
        return $this->impersonatorId() !== null;
    }

    /** Gives this period's upload allowance back (admin action). Returns how much had been used. */
    public function resetCurrentUsage(): int
    {
        return app(\App\Services\UploadQuota::class)->reset($this);
    }

    public function notificationPreferences(): array
    {
        return array_merge(
            self::DEFAULT_NOTIFICATION_PREFERENCES,
            $this->notification_preferences ?? [],
        );
    }

    public function canUpload(): bool
    {
        return app(\App\Services\UploadQuota::class)->canUpload($this);
    }
}
