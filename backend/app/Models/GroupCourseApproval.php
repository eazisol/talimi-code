<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Batch 9 / CM-B9 — admin-managed pairing of a WhatsApp group and a Talimi course.
 *
 * status: active | revoked
 *
 * When status = active, students enrolled in the linked course who also match
 * the group by phone number can see group message summaries.
 *
 * @property int    $id
 * @property int    $whatsapp_group_id
 * @property int    $course_id
 * @property string $status
 * @property int|null $approved_by
 * @property int|null $revoked_by
 */
class GroupCourseApproval extends Model
{
    use HasFactory;

    protected $table = 'group_course_approvals';

    protected $fillable = [
        'whatsapp_group_id',
        'course_id',
        'status',
        'approved_by',
        'revoked_by',
        'approved_at',
        'revoked_at',
        'admin_note',
    ];

    protected $casts = [
        'approved_at' => 'datetime',
        'revoked_at'  => 'datetime',
    ];

    // -------------------------------------------------------------------------
    // Relations
    // -------------------------------------------------------------------------

    public function group(): BelongsTo
    {
        return $this->belongsTo(WhatsAppGroup::class, 'whatsapp_group_id');
    }

    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class, 'course_id');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function revoker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'revoked_by');
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    public function isActive(): bool
    {
        return $this->status === 'active';
    }
}
