<?php

namespace App\Models\CrmInbox;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CrmConversationEvent extends CrmInboxModel
{
    protected $table = 'crm_conversation_events';

    public $timestamps = false;

    protected $fillable = [
        'empresa_id',
        'conversation_id',
        'actor_user_id',
        'event_type',
        'from_status',
        'to_status',
        'reason',
        'metadata',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'metadata' => 'array',
            'created_at' => 'datetime',
        ];
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(CrmConversation::class, 'conversation_id');
    }
}
