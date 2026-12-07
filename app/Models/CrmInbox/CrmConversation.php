<?php

namespace App\Models\CrmInbox;

use App\Models\Sucursal;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CrmConversation extends CrmInboxModel
{
    protected $table = 'crm_conversations';

    public const STATUS_OPEN = 'open';
    public const STATUS_PENDING = 'pending';
    public const STATUS_RESOLVED = 'resolved';

    public const WORKFLOW_NEW = 'new';
    public const WORKFLOW_IN_PROGRESS = 'in_progress';
    public const WORKFLOW_WAITING_CUSTOMER = 'waiting_customer';
    public const WORKFLOW_WAITING_INTERNAL = 'waiting_internal';
    public const WORKFLOW_RESOLVED = 'resolved';
    public const WORKFLOW_STATUSES = [
        self::WORKFLOW_NEW,
        self::WORKFLOW_IN_PROGRESS,
        self::WORKFLOW_WAITING_CUSTOMER,
        self::WORKFLOW_WAITING_INTERNAL,
        self::WORKFLOW_RESOLVED,
    ];

    protected static function booted(): void
    {
        static::saving(function (self $conversation): void {
            if ($conversation->isDirty('workflow_status')) {
                return;
            }

            if ($conversation->isDirty('status') || ! $conversation->exists) {
                $conversation->workflow_status = match ($conversation->status) {
                    self::STATUS_RESOLVED => self::WORKFLOW_RESOLVED,
                    self::STATUS_PENDING => self::WORKFLOW_WAITING_CUSTOMER,
                    default => self::WORKFLOW_NEW,
                };
            }
        });
    }

    protected $fillable = [
        'empresa_id',
        'sucursal_id',
        'instance_name',
        'channel',
        'contact_id',
        'assigned_user_id',
        'status',
        'workflow_status',
        'workflow_status_entered_at',
        'resolution_reason',
        'resolved_at',
        'first_customer_message_at',
        'first_agent_response_at',
        'waiting_customer_minutes',
        'waiting_internal_minutes',
        'reopens_count',
        'bot_handoff_at',
        'unread_count',
        'last_message_preview',
        'last_message_at',
        'last_customer_message_at',
        'last_agent_reply_at',
        'last_sla_warning_for',
        'last_sla_critical_for',
        'bot_paused',
        'bot_paused_until',
        'bot_state',
        'bot_last_replied_at',
        'bot_welcome_sent_at',
        'bot_replies_hour_count',
        'bot_replies_hour_reset_at',
        'bot_fallback_count',
    ];

    protected function casts(): array
    {
        return [
            'unread_count' => 'integer',
            'last_message_at' => 'datetime',
            'last_customer_message_at' => 'datetime',
            'last_agent_reply_at' => 'datetime',
            'last_sla_warning_for' => 'datetime',
            'last_sla_critical_for' => 'datetime',
            'workflow_status_entered_at' => 'datetime',
            'resolved_at' => 'datetime',
            'first_customer_message_at' => 'datetime',
            'first_agent_response_at' => 'datetime',
            'bot_handoff_at' => 'datetime',
            'waiting_customer_minutes' => 'integer',
            'waiting_internal_minutes' => 'integer',
            'reopens_count' => 'integer',
            'bot_paused' => 'boolean',
            'bot_paused_until' => 'datetime',
            'bot_last_replied_at' => 'datetime',
            'bot_welcome_sent_at' => 'datetime',
            'bot_replies_hour_count' => 'integer',
            'bot_replies_hour_reset_at' => 'datetime',
            'bot_fallback_count' => 'integer',
        ];
    }

    public function isBotPausedNow(): bool
    {
        if ($this->bot_paused) {
            return true;
        }

        return $this->bot_paused_until !== null && $this->bot_paused_until->isFuture();
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(CrmContact::class, 'contact_id');
    }

    public function messages(): HasMany
    {
        return $this->hasMany(CrmMessage::class, 'conversation_id');
    }

    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(CrmTag::class, 'crm_conversation_tag', 'conversation_id', 'tag_id');
    }

    public function assignedUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_user_id');
    }

    public function sucursal(): BelongsTo
    {
        return $this->belongsTo(Sucursal::class, 'sucursal_id');
    }

    public function scheduledMessages(): HasMany
    {
        return $this->hasMany(CrmScheduledMessage::class, 'conversation_id');
    }

    public function tasks(): HasMany
    {
        return $this->hasMany(CrmConversationTask::class, 'conversation_id');
    }
}
