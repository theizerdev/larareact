<?php

namespace App\Models\CrmInbox;

use App\Models\Sucursal;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CrmContact extends CrmInboxModel
{
    protected $table = 'crm_contacts';

    protected $fillable = [
        'empresa_id',
        'sucursal_id',
        'phone',
        'name',
        'email',
        'custom_fields',
        'notes',
        'external_ref',
        'last_interaction_at',
        'pipeline_stage',
        'pipeline_lost_reason',
        'pipeline_updated_at',
    ];

    protected function casts(): array
    {
        return [
            'custom_fields' => 'array',
            'last_interaction_at' => 'datetime',
            'pipeline_updated_at' => 'datetime',
        ];
    }

    public function conversations(): HasMany
    {
        return $this->hasMany(CrmConversation::class, 'contact_id');
    }

    public function sucursal(): BelongsTo
    {
        return $this->belongsTo(Sucursal::class, 'sucursal_id');
    }
}
