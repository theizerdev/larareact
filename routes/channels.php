<?php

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
