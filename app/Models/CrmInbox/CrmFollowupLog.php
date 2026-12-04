<?php

namespace App\Models\CrmInbox;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CrmFollowupLog extends CrmInboxModel
{
    public const TYPE_BUDGET_REMINDER = 'budget_reminder';
    public const TYPE_PICKUP_REMINDER = 'pickup_reminder';
    public const TYPE_CSAT_SURVEY = 'csat_survey';

    protected $table = 'crm_followup_logs';

    protected $fillable = [
        'empresa_id',
        'sucursal_id',
        'orden_id',
        'conversation_id',
        'type',
        'sent_at',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'sent_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(CrmConversation::class, 'conversation_id');
    }
}
