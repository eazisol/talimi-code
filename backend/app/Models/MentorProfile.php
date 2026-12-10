<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class MentorProfile extends Model
{
    use HasFactory;

    /** Sensitive and private: never serialised by accident into a public or AI payload. */
    protected $hidden = ['gender', 'gender_consent_at'];

    protected $fillable = [
        'user_id', 'slug', 'profession', 'field', 'major_id', 'university', 'college_id',
        'degree', 'bio', 'experience', 'languages', 'tags',
        'chat_price_cents', 'zoom_price_cents', 'timezone', 'gender', 'gender_consent_at',
        'verification_status', 'certificate_path', 'certificate_mime',
        'rejection_reason', 'verified_at', 'verified_by', 'is_listed',
        'rating_avg', 'rating_count',
    ];

    protected function casts(): array
    {
        return [
            'languages' => 'array',
            'tags' => 'array',
            'is_listed' => 'boolean',
            'verified_at' => 'datetime',
            'gender_consent_at' => 'datetime',
            'rating_avg' => 'float',
            'rating_count' => 'integer',
            'chat_price_cents' => 'integer',
            'zoom_price_cents' => 'integer',
        ];
    }

    public function subjects(): \Illuminate\Database\Eloquent\Relations\BelongsToMany
    {
        return $this->belongsToMany(Subject::class, 'mentor_profile_subject');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function college(): BelongsTo
    {
        return $this->belongsTo(College::class);
    }

    public function major(): BelongsTo
    {
        return $this->belongsTo(Major::class);
    }

    public function availability(): HasMany
    {
        return $this->hasMany(MentorAvailability::class);
    }

    public function availabilityExceptions(): HasMany
    {
        return $this->hasMany(MentorAvailabilityException::class);
    }

    /** Approved, listed AND the owner's provider plan is switched on. */
    public function isPubliclyVisible(): bool
    {
        return $this->verification_status === 'approved'
            && $this->is_listed
            && $this->user?->status === 'active'
            && (bool) $this->user?->provider_plan_active;
    }

    /** Only the profiles students may see and book. */
    public function scopePubliclyVisible(Builder $query): Builder
    {
        return $query
            ->where('verification_status', 'approved')
            ->where('is_listed', true)
            ->whereHas('user', fn (Builder $u) => $u->where('provider_plan_active', true)->where('status', 'active'));
    }

    public static function uniqueSlug(string $name, ?int $ignoreId = null): string
    {
        $base = Str::slug($name) ?: 'mentor';
        $slug = $base;
        $i = 2;
        while (static::where('slug', $slug)->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))->exists()) {
            $slug = "{$base}-{$i}";
            $i++;
        }

        return $slug;
    }
}
