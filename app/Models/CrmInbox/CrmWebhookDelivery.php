<?php

namespace App\Models\CrmInbox;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CrmWebhookDelivery extends CrmInboxModel
{
    protected $table = 'crm_webhook_deliveries';

    public $timestamps = false;

    protected $fillable = [
        'webhook_id',
        'event',
        'payload',
        'response_status',
        'response_body',
        'attempt',
        'succeeded',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'response_status' => 'integer',
            'attempt' => 'integer',
            'succeeded' => 'boolean',
            'created_at' => 'datetime',
        ];
    }

    public function webhook(): BelongsTo
    {
        return $this->belongsTo(CrmWebhook::class, 'webhook_id');
    }
}
