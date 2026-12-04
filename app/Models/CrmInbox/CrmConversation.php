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

    protected $fillable = [
        'empresa_id',
        'sucursal_id',
        'instance_name',
        'channel',
        'contact_id',
        'assigned_user_id',
        'status',
        'unread_count',
        'last_message_preview',
        'last_message_at',
        'last_customer_message_at',
        'last_agent_reply_at',
        'bot_paused',
        'bot_paused_until',
        'bot_state',
        'bot_last_replied_at',
        'bot_welcome_sent_at',
        'bot_replies_hour_count',
        'bot_replies_hour_reset_at',
    ];

    protected function casts(): array
    {
        return [
            'unread_count' => 'integer',
            'last_message_at' => 'datetime',
            'last_customer_message_at' => 'datetime',
            'last_agent_reply_at' => 'datetime',
            'bot_paused' => 'boolean',
            'bot_paused_until' => 'datetime',
            'bot_last_replied_at' => 'datetime',
            'bot_welcome_sent_at' => 'datetime',
            'bot_replies_hour_count' => 'integer',
            'bot_replies_hour_reset_at' => 'datetime',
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
}
