<?php

use App\Http\Controllers\Admin\CrmInboxController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'verified'])->prefix('crm-inbox')->name('crm-inbox.')->group(function () {
    Route::middleware('can:crm_inbox.manage')->group(function () {
        Route::get('/dashboard', [CrmInboxController::class, 'dashboard'])->name('dashboard');
        Route::get('/api/dashboard', [CrmInboxController::class, 'dashboardMetrics'])->name('dashboard.metrics');
        Route::get('/config', function () {
            return redirect('/admin/crm-inbox?config=bot');
        })->name('config');
    });

    Route::middleware('can:crm_inbox.access')->group(function () {
        Route::get('/', [CrmInboxController::class, 'index'])->name('index');
        Route::patch('/api/agents/availability', [CrmInboxController::class, 'updateAgentAvailability'])->name('agents.availability');
        Route::get('/api/conversations', [CrmInboxController::class, 'conversations'])->name('conversations');
        Route::post('/api/conversations', [CrmInboxController::class, 'startConversation'])->name('conversations.start');
        Route::post('/api/conversations/bulk-update', [CrmInboxController::class, 'bulkUpdateConversations'])->name('conversations.bulk-update');
        Route::get('/api/conversations/{conversation}', [CrmInboxController::class, 'showConversation'])->name('conversations.show');
        Route::get('/api/conversations/{conversation}/tasks', [CrmInboxController::class, 'conversationTasks'])->name('conversations.tasks');
        Route::post('/api/conversations/{conversation}/tasks', [CrmInboxController::class, 'storeConversationTask'])->name('conversations.tasks.store');
        Route::patch('/api/tasks/{task}', [CrmInboxController::class, 'updateConversationTask'])->name('tasks.update');
        Route::patch('/api/conversations/{conversation}', [CrmInboxController::class, 'updateConversation'])->name('conversations.update');
        Route::get('/api/conversations/{conversation}/messages', [CrmInboxController::class, 'messages'])->name('conversations.messages');
        Route::post('/api/conversations/{conversation}/messages', [CrmInboxController::class, 'sendMessage'])->name('conversations.send');
        Route::post('/api/conversations/{conversation}/send-document', [CrmInboxController::class, 'sendDocument'])->name('conversations.send-document');
        Route::post('/api/conversations/{conversation}/send-location', [CrmInboxController::class, 'sendLocation'])->name('conversations.send-location');
        Route::post('/api/conversations/{conversation}/scheduled-messages', [CrmInboxController::class, 'storeScheduledMessage'])->name('conversations.scheduled.store');
        Route::delete('/api/scheduled-messages/{scheduledMessage}', [CrmInboxController::class, 'cancelScheduledMessage'])->name('scheduled.cancel');
        Route::post('/api/scheduled-messages/{scheduledMessage}/retry', [CrmInboxController::class, 'retryScheduledMessage'])->name('scheduled.retry');
        Route::post('/api/messages/{message}/react', [CrmInboxController::class, 'reactToMessage'])->name('messages.react');
        Route::post('/api/messages/{message}/forward', [CrmInboxController::class, 'forwardMessage'])->name('messages.forward');
        Route::post('/api/messages/{message}/retry', [CrmInboxController::class, 'retryFailedMessage'])->name('messages.retry');

        Route::get('/api/contacts/{contact}/context', [CrmInboxController::class, 'contactContext'])->name('contacts.context');
        Route::patch('/api/contacts/{contact}', [CrmInboxController::class, 'updateContact'])->name('contacts.update');
        Route::patch('/api/bot-drafts/{draft}/status', [CrmInboxController::class, 'updateBotDraftStatus'])->name('bot-drafts.status');
        Route::post('/api/contacts/{contact}/promote-client', [CrmInboxController::class, 'promoteContactToClient'])->name('contacts.promote-client');

        Route::post('/api/tags', [CrmInboxController::class, 'storeTag'])->name('tags.store');
        Route::delete('/api/tags/{tag}', [CrmInboxController::class, 'destroyTag'])->name('tags.destroy');

        Route::post('/api/quick-replies', [CrmInboxController::class, 'storeQuickReply'])->name('quick-replies.store');
        Route::put('/api/quick-replies/{quickReply}', [CrmInboxController::class, 'updateQuickReply'])->name('quick-replies.update');
        Route::delete('/api/quick-replies/{quickReply}', [CrmInboxController::class, 'destroyQuickReply'])->name('quick-replies.destroy');
    });

    Route::middleware('can:crm_inbox.manage')->prefix('api/integrations')->name('integrations.')->group(function () {
        Route::get('/', [CrmInboxController::class, 'listIntegrations'])->name('index');
        Route::post('/api-keys', [CrmInboxController::class, 'storeApiKey'])->name('api-keys.store');
        Route::patch('/api-keys/{apiKey}/toggle', [CrmInboxController::class, 'toggleApiKey'])->name('api-keys.toggle');
        Route::delete('/api-keys/{apiKey}', [CrmInboxController::class, 'destroyApiKey'])->name('api-keys.destroy');

        Route::post('/webhooks', [CrmInboxController::class, 'storeWebhook'])->name('webhooks.store');
        Route::patch('/webhooks/{webhook}', [CrmInboxController::class, 'updateWebhook'])->name('webhooks.update');
        Route::delete('/webhooks/{webhook}', [CrmInboxController::class, 'destroyWebhook'])->name('webhooks.destroy');
        Route::post('/webhooks/{webhook}/test', [CrmInboxController::class, 'testWebhook'])->name('webhooks.test');
        Route::get('/webhooks/{webhook}/deliveries', [CrmInboxController::class, 'webhookDeliveries'])->name('webhooks.deliveries');
    });

    Route::middleware('can:crm_inbox.manage')->prefix('api/bot')->name('bot.')->group(function () {
        Route::get('/config', [CrmInboxController::class, 'getBotConfig'])->name('config');
        Route::put('/config', [CrmInboxController::class, 'saveBotConfig'])->name('config.save');
        Route::post('/rules', [CrmInboxController::class, 'storeBotRule'])->name('rules.store');
        Route::put('/rules/{rule}', [CrmInboxController::class, 'updateBotRule'])->name('rules.update');
        Route::delete('/rules/{rule}', [CrmInboxController::class, 'destroyBotRule'])->name('rules.destroy');
        Route::post('/simulate', [CrmInboxController::class, 'simulateBot'])->name('simulate');
        Route::get('/csat-summary', [CrmInboxController::class, 'getCsatSummary'])->name('csat-summary');
        Route::post('/followups/run', [CrmInboxController::class, 'runFollowupsNow'])->name('followups.run');
    });
});
