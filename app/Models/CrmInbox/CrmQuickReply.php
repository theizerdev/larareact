<?php

namespace App\Models\CrmInbox;

use App\Models\Sucursal;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CrmQuickReply extends CrmInboxModel
{
    protected $table = 'crm_quick_replies';

    protected $fillable = [
        'empresa_id',
        'sucursal_id',
        'shortcut',
        'title',
        'body',
    ];

    public function sucursal(): BelongsTo
    {
        return $this->belongsTo(Sucursal::class, 'sucursal_id');
    }
}
