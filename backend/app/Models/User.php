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

    protected $fillable = [
        'name', 'email', 'phone', 'password', 'role', 'locale',
        'country', 'college_id', 'major_id', 'study_year',
        'avatar_path', 'bio', 'level', 'status', 'notification_preferences',
        'email_verified_at',
    ];

    protected $hidden = [
        'password', 'remember_token', 'google_refresh_token', 'google_access_token',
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
        $emails = app(EmailService::class);

        if (! $emails->isConfigured()) {
            // SMTP path (Laravel mailer). A transport failure must neither 500 the request
            // nor reveal that the address has an account, so it is swallowed and logged
            // by class only (the message can carry host/credential details).
            try {
                $this->notify(new ResetPassword($token));
            } catch (\Throwable $e) {
                Log::warning('Password reset email was not delivered', [
                    'user_id' => $this->id,
                    'exception' => $e::class,
                ]);
            }

            return;
        }

        $url = (new ResetPassword($token))->toMail($this)->actionUrl;
        $minutes = (int) config('auth.passwords.'.config('auth.defaults.passwords').'.expire', 60);

        $sent = $emails->sendEmail(
            $emails->renderNotification($this, [
                'title' => 'Reset your password',
                'body' => "We received a request to reset your Talimi password. This link expires in {$minutes} minutes. "
                    .'If you did not request it, you can ignore this email.',
                'action_url' => $url,
                'action_label' => 'Reset password',
            ]),
            $this->email,
            'Reset your Talimi password',
        );

        if (! $sent) {
            Log::warning('Password reset email was not delivered', ['user_id' => $this->id]);
        }
    }

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'study_year' => 'integer',
            'level' => 'integer',
            'notification_preferences' => 'array',
            'provider_plan_active' => 'boolean',
            'provider_plan_activated_at' => 'datetime',
            'google_scopes' => 'array',
            'google_token_expires_at' => 'datetime',
            'google_calendar_synced_at' => 'datetime',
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

    public function getCurrentUsage(): array
    {
        $period = now()->format('Y-m');
        $counter = $this->usageCounters()->firstOrCreate(
            ['period' => $period],
            ['uploads_used' => 0]
        );
        $limit = (int) ($this->currentPlan()?->features['uploads_per_month'] ?? 3);

        return [
            'uploads_used' => $counter->uploads_used,
            'uploads_limit' => $limit,
            // A negative limit means unlimited (see the Premium plan), so it can
            // never be treated as "nothing left".
            'remaining' => $limit < 0 ? PHP_INT_MAX : max(0, $limit - $counter->uploads_used),
        ];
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

    /** Zero this month's upload counter. Returns what it was before. */
    public function resetCurrentUsage(): int
    {
        $counter = $this->usageCounters()->firstOrCreate(
            ['period' => now()->format('Y-m')],
            ['uploads_used' => 0]
        );

        $previous = (int) $counter->uploads_used;
        $counter->update(['uploads_used' => 0]);

        return $previous;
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
        $usage = $this->getCurrentUsage();

        return $usage['remaining'] > 0;
    }
}
