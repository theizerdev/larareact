<?php

use App\Models\CrmInbox\CrmConversation;
use App\Models\User;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Gate;

Broadcast::channel('App.Models.User.{id}', function ($user, $id) {
    return (string) $user->id === (string) $id;
});

Broadcast::channel('crm-inbox.empresa.{empresaId}', function (User $user, int $empresaId) {
    if ($user->isSuperAdmin()) {
        return true;
    }

    return (int) $user->empresa_id === $empresaId
        && Gate::forUser($user)->allows('crm_inbox.access');
});

Broadcast::channel('crm-inbox.conversation.{conversationId}', function (User $user, int $conversationId) {
    $conversation = CrmConversation::find($conversationId);
    if (! $conversation) {
        return false;
    }

    if (! $user->isSuperAdmin()) {
        if ((int) $user->empresa_id !== (int) $conversation->empresa_id || ! Gate::forUser($user)->allows('crm_inbox.access')) {
            return false;
        }
    }

    return [
        'id' => $user->id,
        'name' => $user->name,
    ];
});
