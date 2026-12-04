<?php

use App\Http\Controllers\Api\CrmInboxApiController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1/crm-inbox')->group(function () {
    Route::get('/health', [CrmInboxApiController::class, 'health'])
        ->middleware('crm.apikey');

    Route::get('/conversations', [CrmInboxApiController::class, 'conversations'])
        ->middleware('crm.apikey:conversations:read');

    Route::get('/conversations/{id}/messages', [CrmInboxApiController::class, 'messages'])
        ->middleware('crm.apikey:conversations:read');

    Route::post('/messages/send', [CrmInboxApiController::class, 'sendMessage'])
        ->middleware('crm.apikey:messages:send');

    Route::patch('/conversations/{id}', [CrmInboxApiController::class, 'updateConversation'])
        ->middleware('crm.apikey:conversations:write');

    Route::post('/contacts/upsert', [CrmInboxApiController::class, 'upsertContact'])
        ->middleware('crm.apikey:contacts:write');
});
