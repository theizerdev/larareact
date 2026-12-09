<?php

namespace App\Models\CrmInbox;

use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CrmBotDraft extends CrmInboxModel
{
    protected $table = 'crm_bot_drafts';

    protected $fillable = [
        'empresa_id',
        'sucursal_id',
        'contact_id',
        'conversation_id',
        'type',
        'status',
        'payload',
        'status_changed_by',
        'converted_record_id',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
        ];
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(CrmContact::class, 'contact_id');
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(CrmConversation::class, 'conversation_id');
    }

    public function statusChangedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'status_changed_by');
    }
}
