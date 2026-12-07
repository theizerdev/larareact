<?php

namespace App\Models\CrmInbox;

use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CrmBotRule extends CrmInboxModel
{
    protected $table = 'crm_bot_rules';

    public const MATCH_TYPES = ['contains', 'exact', 'starts_with', 'regex'];

    public const ACTION_TYPES = [
        'reply',
        'repair_status',
        'catalog_search',
        'branch_info',
        'lead_capture',
        'sale_draft',
        'handoff_human',
    ];

    protected $fillable = [
        'empresa_id',
        'sucursal_id',
        'name',
        'keywords',
        'match_type',
        'action_type',
        'response_text',
        'assign_tag_id',
        'assign_user_id',
        'priority',
        'is_active',
        'hits_count',
    ];

    protected function casts(): array
    {
        return [
            'keywords' => 'array',
            'priority' => 'integer',
            'is_active' => 'boolean',
            'hits_count' => 'integer',
        ];
    }

    public function tag(): BelongsTo
    {
        return $this->belongsTo(CrmTag::class, 'assign_tag_id');
    }

    public function assignedUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assign_user_id');
    }
}
