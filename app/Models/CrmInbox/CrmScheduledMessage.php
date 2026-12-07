<?php

namespace App\Models\CrmInbox;

use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CrmScheduledMessage extends CrmInboxModel
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_PROCESSING = 'processing';
    public const STATUS_SENT = 'sent';
    public const STATUS_CANCELLED = 'cancelled';
    public const STATUS_FAILED = 'failed';

    protected $table = 'crm_scheduled_messages';

    protected $fillable = [
        'empresa_id',
        'sucursal_id',
        'conversation_id',
        'sender_user_id',
        'reply_to_message_id',
        'body',
        'scheduled_for',
        'status',
        'sent_message_id',
        'error_message',
        'sent_at',
        'attempt_count',
        'last_attempt_at',
    ];

    protected function casts(): array
    {
        return [
            'scheduled_for' => 'datetime',
            'sent_at' => 'datetime',
            'last_attempt_at' => 'datetime',
            'attempt_count' => 'integer',
        ];
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(CrmConversation::class, 'conversation_id');
    }

    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sender_user_id');
    }

    public function replyTo(): BelongsTo
    {
        return $this->belongsTo(CrmMessage::class, 'reply_to_message_id');
    }
}
