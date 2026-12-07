<?php

namespace App\Models\CrmInbox;

use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CrmConversationTask extends CrmInboxModel
{
    protected $table = 'crm_conversation_tasks';

    protected $appends = ['is_overdue'];

    protected $fillable = [
        'empresa_id',
        'conversation_id',
        'created_by',
        'assigned_user_id',
        'title',
        'due_at',
        'status',
        'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'due_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function getIsOverdueAttribute(): bool
    {
        return $this->status === 'open' && $this->due_at !== null && $this->due_at->isPast();
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(CrmConversation::class, 'conversation_id');
    }

    public function assignedUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_user_id');
    }
}
