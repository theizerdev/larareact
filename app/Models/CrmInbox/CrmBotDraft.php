<?php

namespace App\Models\CrmInbox;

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
}
