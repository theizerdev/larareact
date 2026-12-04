<?php

namespace App\Models\CrmInbox;

use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class CrmTag extends CrmInboxModel
{
    protected $table = 'crm_tags';

    protected $fillable = [
        'empresa_id',
        'name',
        'color',
    ];

    public function conversations(): BelongsToMany
    {
        return $this->belongsToMany(CrmConversation::class, 'crm_conversation_tag', 'tag_id', 'conversation_id');
    }
}
