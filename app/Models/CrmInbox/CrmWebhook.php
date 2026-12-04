<?php

namespace App\Models\CrmInbox;

use App\Models\Sucursal;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CrmWebhook extends CrmInboxModel
{
    protected $table = 'crm_webhooks';

    public const AVAILABLE_EVENTS = [
        'message.received',
        'message.sent',
        'message.status',
        'conversation.updated',
    ];

    protected $fillable = [
        'empresa_id',
        'sucursal_id',
        'name',
        'url',
        'secret',
        'events',
        'is_active',
        'failure_count',
    ];

    protected $hidden = [
        'secret',
    ];

    protected function casts(): array
    {
        return [
            'events' => 'array',
            'is_active' => 'boolean',
            'failure_count' => 'integer',
        ];
    }

    public function sucursal(): BelongsTo
    {
        return $this->belongsTo(Sucursal::class, 'sucursal_id');
    }

    public function deliveries(): HasMany
    {
        return $this->hasMany(CrmWebhookDelivery::class, 'webhook_id');
    }

    public function subscribesTo(string $event): bool
    {
        $events = $this->events ?? [];

        return in_array('*', $events, true) || in_array($event, $events, true);
    }
}
