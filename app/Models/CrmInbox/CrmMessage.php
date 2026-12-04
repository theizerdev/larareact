<?php

namespace App\Models\CrmInbox;

use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CrmMessage extends CrmInboxModel
{
    protected $table = 'crm_messages';

    public const DIRECTION_INBOUND = 'inbound';
    public const DIRECTION_OUTBOUND = 'outbound';
    public const DIRECTION_INTERNAL_NOTE = 'internal_note';
    public const DIRECTION_SYSTEM = 'system';

    protected $fillable = [
        'conversation_id',
        'whatsapp_message_id',
        'external_message_id',
        'direction',
        'sender_user_id',
        'reply_to_message_id',
        'message_type',
        'body',
        'media_path',
        'media_mime',
        'media_filename',
        'status',
        'metadata',
    ];

    protected $appends = ['media_url'];

    protected function casts(): array
    {
        return [
            'metadata' => 'array',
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
        return $this->belongsTo(self::class, 'reply_to_message_id');
    }

    public function getMediaUrlAttribute(): ?string
    {
        if (empty($this->media_path)) {
            return null;
        }

        return asset('storage/' . ltrim($this->media_path, '/'));
    }
}
