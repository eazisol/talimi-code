<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Batch 9 / CM-B9 — a WhatsApp group discovered via Green API.
 *
 * Groups must be explicitly approved by an admin before incoming webhook
 * messages are accepted. Unknown group messages are rejected immediately.
 *
 * @property int    $id
 * @property string $chat_id         Green API JID
 * @property string $name
 * @property int    $member_count
 * @property bool   $admin_approved
 * @property bool   $active
 * @property string|null $instance_id
 */
class WhatsAppGroup extends Model
{
    use HasFactory, SoftDeletes;

    protected $table = 'whatsapp_groups';

    protected $fillable = [
        'chat_id',
        'name',
        'member_count',
        'admin_approved',
        'approved_at',
        'approved_by',
        'active',
        'instance_id',
        'meta',
        'last_message_at',
        'last_sync_at',
        'last_sync_error',
    ];

    protected $casts = [
        'admin_approved' => 'boolean',
        'active'         => 'boolean',
        'approved_at'    => 'datetime',
        'meta'           => 'array',
        'last_message_at' => 'datetime',
        'last_sync_at'   => 'datetime',
        'member_count'   => 'integer',
    ];

    // -------------------------------------------------------------------------
    // Relations
    // -------------------------------------------------------------------------

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function messages(): HasMany
    {
        return $this->hasMany(WhatsAppMessage::class, 'whatsapp_group_id');
    }

    public function courseApprovals(): HasMany
    {
        return $this->hasMany(GroupCourseApproval::class, 'whatsapp_group_id');
    }

    public function members(): HasMany
    {
        return $this->hasMany(WhatsAppGroupMember::class, 'whatsapp_group_id');
    }

    public function summaryRuns(): HasMany
    {
        return $this->hasMany(WhatsAppSummaryRun::class, 'whatsapp_group_id');
    }

    public function auditLogs(): HasMany
    {
        return $this->hasMany(WhatsAppAuditLog::class, 'whatsapp_group_id');
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    /** Whether messages from this group should be ingested. */
    public function acceptsMessages(): bool
    {
        return $this->active && $this->admin_approved;
    }
}
