<?php

namespace App\Models\CrmInbox;

use App\Models\OrdenReparacion;
use App\Models\Sucursal;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CrmCsatResponse extends CrmInboxModel
{
    protected $table = 'crm_csat_responses';

    protected $fillable = [
        'empresa_id',
        'sucursal_id',
        'orden_id',
        'tecnico_id',
        'contact_id',
        'conversation_id',
        'rating',
        'comment',
        'responded_at',
    ];

    protected function casts(): array
    {
        return [
            'rating' => 'integer',
            'responded_at' => 'datetime',
        ];
    }

    public function orden(): BelongsTo
    {
        return $this->belongsTo(OrdenReparacion::class, 'orden_id');
    }

    public function tecnico(): BelongsTo
    {
        return $this->belongsTo(User::class, 'tecnico_id');
    }

    public function sucursal(): BelongsTo
    {
        return $this->belongsTo(Sucursal::class, 'sucursal_id');
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(CrmContact::class, 'contact_id');
    }
}
