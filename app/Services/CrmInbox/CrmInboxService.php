<?php

namespace App\Services\CrmInbox;

use App\Events\CrmInbox\CrmConversationUpdated;
use App\Events\CrmInbox\CrmMessageReceived;
use App\Events\CrmInbox\CrmMessageSent;
use App\Events\CrmInbox\CrmMessageStatusUpdated;
use App\Events\CrmInbox\CrmMessageUpdated;
use App\Jobs\DispatchCrmWebhookJob;
use App\Models\Cliente;
use App\Models\CrmInbox\CrmBotSetting;
use App\Models\CrmInbox\CrmContact;
use App\Models\CrmInbox\CrmConversation;
use App\Models\CrmInbox\CrmMessage;
use App\Models\CrmInbox\CrmWebhook;
use App\Models\CrmInbox\CrmWebhookDelivery;
use App\Models\Empresa;
use App\Models\OrdenReparacion;
use App\Models\Sale;
use App\Models\Sucursal;
use App\Models\User;
use App\Services\CrmInbox\Contracts\ChannelAdapterInterface;
use App\Services\WhatsAppService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class CrmInboxService
{
    public function __construct(
        private ChannelAdapterInterface $channelAdapter,
        private CrmConversationLifecycleService $lifecycle,
    ) {}

    /**
     * Procesa un mensaje entrante desde el webhook de whatsapp-service.
     *
     * @param  array<string, mixed>  $data
     */
    public function handleInboundMessage(array $data, ?Sucursal $sucursal = null): ?CrmMessage
    {
        $instance = (string) ($data['instance'] ?? '');
        if (! $sucursal && $instance !== '') {
            $sucursal = Sucursal::withoutGlobalScopes()
                ->where('whatsapp_instance', $instance)
                ->first();
        }

        $empresaId = $sucursal?->empresa_id ?? (isset($data['empresa_id']) ? (int) $data['empresa_id'] : null);
        if (! $empresaId) {
            return null;
        }

        $this->applyEmpresaTimezone($empresaId, $sucursal);

        $sucursalId = $sucursal?->id ?? (isset($data['sucursal_id']) ? (int) $data['sucursal_id'] : null);
        $countryCode = $sucursal?->paisTelefono?->codigo_telefonico
            ?? $sucursal?->empresa?->pais?->codigo_telefonico
            ?? '+58';

        $rawPhone = (string) ($data['from'] ?? '');
        $phone = WhatsAppService::formatPhoneNumber($rawPhone, $countryCode);
        if ($phone === '') {
            return null;
        }

        $externalId = ! empty($data['message_id']) ? (string) $data['message_id'] : null;
        if ($externalId !== null) {
            $existing = CrmMessage::query()
                ->where('external_message_id', $externalId)
                ->whereHas('conversation', fn ($q) => $q->where('empresa_id', $empresaId))
                ->first();
            if ($existing) {
                return $existing;
            }
        }

        $pushName = trim((string) ($data['push_name'] ?? ''));
        $contact = CrmContact::firstOrCreate(
            ['empresa_id' => $empresaId, 'phone' => $phone],
            [
                'sucursal_id' => $sucursalId,
                'name' => $pushName !== '' ? $pushName : null,
                'last_interaction_at' => now(),
            ]
        );

        $contactUpdates = ['last_interaction_at' => now()];
        if ($contact->name === null && $pushName !== '') {
            $contactUpdates['name'] = $pushName;
        }
        if ($contact->sucursal_id === null && $sucursalId !== null) {
            $contactUpdates['sucursal_id'] = $sucursalId;
        }
        $contact->update($contactUpdates);

        $conversation = CrmConversation::query()
            ->where('empresa_id', $empresaId)
            ->where('contact_id', $contact->id)
            ->where('channel', 'whatsapp')
            ->latest('id')
            ->first();

        if (! $conversation) {
            $conversation = CrmConversation::create([
                'empresa_id' => $empresaId,
                'sucursal_id' => $sucursalId,
                'instance_name' => $instance !== '' ? $instance : $sucursal?->getWhatsAppInstanceName(),
                'channel' => 'whatsapp',
                'contact_id' => $contact->id,
                'status' => CrmConversation::STATUS_OPEN,
                'unread_count' => 0,
            ]);
        }

        $mediaType = (string) ($data['media_type'] ?? (! empty($data['is_media']) ? 'document' : 'text'));
        if (! in_array($mediaType, ['text', 'image', 'document', 'audio', 'location'], true)) {
            $mediaType = 'document';
        }
        $mediaMime = ! empty($data['mime_type']) ? (string) $data['mime_type'] : null;
        $mediaFilename = ! empty($data['filename']) ? (string) $data['filename'] : null;
        $mediaPath = $this->persistInboundMedia($empresaId, $sucursal, $data, $mediaFilename, $mediaMime);

        $body = trim((string) ($data['text'] ?? ''));
        if ($body === '' && $mediaType !== 'text') {
            $body = $mediaFilename ?? '';
        }

        $replyToMessageId = null;
        if (! empty($data['quoted_message_id'])) {
            $quoted = CrmMessage::query()
                ->where('conversation_id', $conversation->id)
                ->where('external_message_id', (string) $data['quoted_message_id'])
                ->first(['id']);
            $replyToMessageId = $quoted?->id;
        }

        $message = CrmMessage::create([
            'conversation_id' => $conversation->id,
            'external_message_id' => $externalId,
            'direction' => CrmMessage::DIRECTION_INBOUND,
            'reply_to_message_id' => $replyToMessageId,
            'message_type' => $mediaType,
            'body' => $body !== '' ? $body : null,
            'media_path' => $mediaPath,
            'media_mime' => $mediaMime,
            'media_filename' => $mediaFilename,
            'status' => 'delivered',
            'metadata' => [
                'instance' => $instance,
                'is_ptt' => (bool) ($data['is_ptt'] ?? false),
            ],
        ]);

        $preview = $this->buildPreviewText($mediaType, $body, $mediaFilename);
        $convUpdates = [
            'unread_count' => $conversation->unread_count + 1,
            'last_message_preview' => $preview,
            'last_message_at' => now(),
            'last_customer_message_at' => now(),
        ];
        if ($conversation->first_customer_message_at === null) {
            $convUpdates['first_customer_message_at'] = now();
        }
        if ($instance !== '' && empty($conversation->instance_name)) {
            $convUpdates['instance_name'] = $instance;
        }
        $roundRobinAgentId = null;
        if ($conversation->assigned_user_id === null) {
            $autoAssignedId = $this->resolveRoundRobinAgentId($empresaId, $sucursalId);
            if ($autoAssignedId !== null) {
                $convUpdates['assigned_user_id'] = $autoAssignedId;
                $roundRobinAgentId = $autoAssignedId;
            }
        }
        $conversation->update($convUpdates);
        $conversation->refresh();
        if (in_array($conversation->workflow_status, [
            CrmConversation::WORKFLOW_RESOLVED,
            CrmConversation::WORKFLOW_WAITING_CUSTOMER,
            CrmConversation::WORKFLOW_WAITING_INTERNAL,
        ], true)) {
            $this->lifecycle->transition(
                $conversation,
                $conversation->assigned_user_id
                    ? CrmConversation::WORKFLOW_IN_PROGRESS
                    : CrmConversation::WORKFLOW_NEW,
                null,
                'Nueva respuesta del cliente',
                ['source' => 'inbound_message']
            );
        }
        $conversation->refresh();

        if ($roundRobinAgentId !== null) {
            $assignedName = User::query()->where('id', $roundRobinAgentId)->value('name') ?: ('Asesor #' . $roundRobinAgentId);
            $this->recordSystemEvent(
                $conversation,
                "Asignado automáticamente a {$assignedName} por Round-Robin",
                null,
                ['event_type' => 'round_robin', 'assigned_user_id' => $roundRobinAgentId]
            );
        }

        $this->safeDispatchEvent(new CrmMessageReceived($message, $conversation));

        $this->dispatchWebhooks($empresaId, $sucursalId, 'message.received', [
            'conversation_id' => $conversation->id,
            'status' => $conversation->status,
            'contact' => [
                'id' => $contact->id,
                'phone' => $contact->phone,
                'name' => $contact->name,
                'external_ref' => $contact->external_ref,
            ],
            'message' => [
                'id' => $message->id,
                'external_message_id' => $message->external_message_id,
                'direction' => $message->direction,
                'message_type' => $message->message_type,
                'body' => $message->body,
                'media_url' => $message->media_url,
                'media_mime' => $message->media_mime,
                'media_filename' => $message->media_filename,
                'created_at' => $message->created_at?->toIso8601String(),
            ],
        ]);

        try {
            app(\App\Services\CrmInbox\Bot\CrmBotService::class)->handleInboundMessage($conversation, $message);
        } catch (\Throwable $e) {
            Log::warning('CRMInbox bot error: ' . $e->getMessage());
        }

        return $message;
    }

    /**
     * Actualiza estado cuando whatsapp-service procesa la cola asíncrona.
     *
     * @param  array<string, mixed>  $data
     */
    public function handleQueueUpdate(array $data): void
    {
        $localId = $data['local_message_id'] ?? null;
        $status = $data['status'] ?? null;
        if (! $localId || ! $status) {
            return;
        }

        $message = CrmMessage::where('whatsapp_message_id', (int) $localId)->first();
        if (! $message) {
            return;
        }

        $updates = ['status' => (string) $status];
        if (! empty($data['message_id'])) {
            $updates['external_message_id'] = (string) $data['message_id'];
        }
        $message->update($updates);

        $conversation = $message->conversation;
        if ($conversation) {
            $this->safeDispatchEvent(new CrmMessageStatusUpdated(
                $conversation->empresa_id,
                $conversation->id,
                $message->id,
                $message->external_message_id,
                $message->status
            ));

            $this->dispatchWebhooks($conversation->empresa_id, $conversation->sucursal_id, 'message.status', [
                'conversation_id' => $conversation->id,
                'message_id' => $message->id,
                'external_message_id' => $message->external_message_id,
                'status' => $message->status,
            ]);
        }
    }

    /**
     * Procesa eventos receipt / receipt_update para mostrar palomitas ✓✓ en el Inbox.
     *
     * @param  array<string, mixed>  $data
     */
    public function handleReceiptUpdate(array $data): void
    {
        $rawIds = [];
        if (! empty($data['message_id'])) {
            $rawIds[] = (string) $data['message_id'];
        }
        if (! empty($data['message_ids']) && is_array($data['message_ids'])) {
            foreach ($data['message_ids'] as $id) {
                if (! empty($id)) {
                    $rawIds[] = (string) $id;
                }
            }
        }
        $ids = array_values(array_unique($rawIds));
        if ($ids === []) {
            return;
        }

        $incomingStatus = (string) ($data['status'] ?? $data['receipt_type'] ?? '');
        if (! in_array($incomingStatus, ['delivered', 'read'], true)) {
            return;
        }

        $messages = CrmMessage::query()
            ->with('conversation')
            ->whereIn('external_message_id', $ids)
            ->get();

        foreach ($messages as $message) {
            // Nunca degradar 'read' a 'delivered'
            if ($message->status === 'read' && $incomingStatus === 'delivered') {
                continue;
            }
            if ($message->status === $incomingStatus) {
                continue;
            }

            $message->update(['status' => $incomingStatus]);

            $conversation = $message->conversation;
            if ($conversation) {
                $this->safeDispatchEvent(new CrmMessageStatusUpdated(
                    $conversation->empresa_id,
                    $conversation->id,
                    $message->id,
                    $message->external_message_id,
                    $incomingStatus
                ));

                $this->dispatchWebhooks($conversation->empresa_id, $conversation->sucursal_id, 'message.status', [
                    'conversation_id' => $conversation->id,
                    'message_id' => $message->id,
                    'external_message_id' => $message->external_message_id,
                    'status' => $incomingStatus,
                ]);
            }
        }
    }

    /**
     * Envía un mensaje saliente o guarda una nota interna en una conversación.
     *
     * @param  array<string, mixed>  $options
     */
    public function sendMessage(
        CrmConversation $conversation,
        string $body,
        ?int $senderUserId = null,
        array $options = []
    ): CrmMessage {
        $conversation->loadMissing(['contact', 'sucursal']);
        $contact = $conversation->contact;

        $interpolatedBody = $this->interpolateVariables($body, $conversation);
        $isInternalNote = ! empty($options['is_internal_note']);

        if ($isInternalNote) {
            $message = CrmMessage::create([
                'conversation_id' => $conversation->id,
                'direction' => CrmMessage::DIRECTION_INTERNAL_NOTE,
                'sender_user_id' => $senderUserId,
                'message_type' => 'note',
                'body' => $interpolatedBody,
                'status' => 'sent',
            ]);

            if ($senderUserId) {
                $conversation->update(['unread_count' => 0]);
            }

            $conversation->refresh();
            $this->safeDispatchEvent(new CrmMessageSent($message, $conversation));

            return $message->load('sender:id,name');
        }

        $storedMediaPath = null;
        $mediaMime = null;
        $mediaFilename = null;
        $mediaType = 'text';
        $channelMediaTarget = null;

        /** @var UploadedFile|null $uploadedFile */
        $uploadedFile = $options['uploaded_file'] ?? null;
        if ($uploadedFile instanceof UploadedFile) {
            $mediaMime = $uploadedFile->getMimeType() ?: ($uploadedFile->getClientMimeType() ?: 'application/octet-stream');
            $mediaFilename = $uploadedFile->getClientOriginalName() ?: ('archivo_' . time());
            $mediaType = ! empty($options['is_ptt'])
                ? 'audio'
                : $this->detectMediaTypeFromMime($mediaMime, $mediaFilename);
            $storedMediaPath = $uploadedFile->store("crm-inbox/{$conversation->empresa_id}", 'public');
            $channelMediaTarget = Storage::disk('public')->path($storedMediaPath);
        } elseif (! empty($options['stored_media_path'])) {
            $storedMediaPath = (string) $options['stored_media_path'];
            $mediaFilename = ! empty($options['media_filename'])
                ? (string) $options['media_filename']
                : basename($storedMediaPath);
            $mediaMime = ! empty($options['media_mime']) ? (string) $options['media_mime'] : 'application/pdf';
            $mediaType = (string) ($options['media_type'] ?? $this->detectMediaTypeFromMime($mediaMime, $mediaFilename));
            $channelMediaTarget = Storage::disk('public')->path($storedMediaPath);
        } elseif (! empty($options['media_url'])) {
            $channelMediaTarget = (string) $options['media_url'];
            $mediaFilename = ! empty($options['media_filename'])
                ? (string) $options['media_filename']
                : (basename((string) parse_url($channelMediaTarget, PHP_URL_PATH)) ?: 'archivo');
            $mediaMime = ! empty($options['media_mime']) ? (string) $options['media_mime'] : null;
            $mediaType = (string) ($options['media_type'] ?? $this->detectMediaTypeFromMime((string) $mediaMime, $mediaFilename));
            $storedMediaPath = null;
        }

        $replyToMessage = null;
        if (! empty($options['reply_to_message_id'])) {
            $replyToMessage = CrmMessage::query()
                ->where('conversation_id', $conversation->id)
                ->find((int) $options['reply_to_message_id']);
        }

        $adapterOptions = [
            'sync' => $options['sync'] ?? true,
            'instance' => $conversation->instance_name,
            'filename' => $mediaFilename,
            'is_ptt' => ! empty($options['is_ptt']),
            'audio_duration' => (int) ($options['audio_duration'] ?? 0),
        ];

        if ($replyToMessage && ! empty($replyToMessage->external_message_id)) {
            $adapterOptions['quotedMessageId'] = (string) $replyToMessage->external_message_id;
            $adapterOptions['quotedText'] = (string) ($replyToMessage->body ?: $replyToMessage->media_filename ?: '');
            $adapterOptions['quotedFromMe'] = $replyToMessage->direction === CrmMessage::DIRECTION_OUTBOUND;
        }

        if ($channelMediaTarget !== null) {
            $result = $this->channelAdapter->sendMedia(
                $conversation->empresa_id,
                $conversation->sucursal_id,
                $contact->phone,
                $channelMediaTarget,
                $mediaType,
                $interpolatedBody,
                $adapterOptions
            );
        } else {
            $result = $this->channelAdapter->sendText(
                $conversation->empresa_id,
                $conversation->sucursal_id,
                $contact->phone,
                $interpolatedBody,
                $adapterOptions
            );
        }

        $isBot = ! empty($options['is_bot']);
        $isPtt = ! empty($options['is_ptt']);
        $audioDuration = (int) ($options['audio_duration'] ?? 0);
        $metadata = array_filter([
            'error' => $result['error'] ?? null,
            'media_url_external' => ($storedMediaPath === null && $channelMediaTarget) ? $channelMediaTarget : null,
            'is_bot' => $isBot ? true : null,
            'bot_meta' => $isBot ? ($options['bot_meta'] ?? null) : null,
            'is_ptt' => $isPtt ? true : null,
            'audio_duration' => $audioDuration > 0 ? $audioDuration : null,
            'document_source' => $options['document_source'] ?? null,
            'scheduled_message_id' => ! empty($options['scheduled_message_id']) ? (int) $options['scheduled_message_id'] : null,
            'retry_of_message_id' => ! empty($options['retry_of_message_id']) ? (int) $options['retry_of_message_id'] : null,
            'is_forwarded' => ! empty($options['is_forwarded']) ? true : null,
        ]);

        $message = CrmMessage::create([
            'conversation_id' => $conversation->id,
            'whatsapp_message_id' => $result['whatsapp_message_id'] ?? null,
            'external_message_id' => $result['external_message_id'] ?? null,
            'direction' => CrmMessage::DIRECTION_OUTBOUND,
            'sender_user_id' => $senderUserId,
            'reply_to_message_id' => $replyToMessage?->id,
            'message_type' => $mediaType,
            'body' => $interpolatedBody !== '' ? $interpolatedBody : ($mediaFilename ?? null),
            'media_path' => $storedMediaPath,
            'media_mime' => $mediaMime,
            'media_filename' => $mediaFilename,
            'status' => $result['status'] ?? 'sent',
            'metadata' => $metadata !== [] ? $metadata : null,
        ]);

        $preview = $this->buildPreviewText($mediaType, $interpolatedBody, $mediaFilename);
        $convUpdates = [
            'last_message_preview' => $preview,
            'last_message_at' => now(),
        ];
        if ($senderUserId) {
            $convUpdates['unread_count'] = 0;
        }
        // Si responde un agente humano (no bot), pausar automáticamente el bot y registrar respuesta SLA
        if (! $isBot && $senderUserId !== null) {
            $pauseMinutes = 720;
            try {
                $conn = config('database.default') === 'sqlite' ? 'sqlite' : 'landlord';
                if (Schema::connection($conn)->hasTable('crm_bot_settings')) {
                    $botSetting = CrmBotSetting::resolveFor($conversation->empresa_id, $conversation->sucursal_id);
                    if ($botSetting) {
                        $pauseMinutes = max(5, (int) $botSetting->human_pause_minutes);
                    }
                }
            } catch (\Throwable) {
                $pauseMinutes = 720;
            }
            $convUpdates['bot_paused_until'] = now()->addMinutes($pauseMinutes);
            $convUpdates['bot_state'] = null;
            $convUpdates['last_agent_reply_at'] = now();
            if ($conversation->first_customer_message_at !== null && $conversation->first_agent_response_at === null) {
                $convUpdates['first_agent_response_at'] = now();
            }
        }
        if (empty($conversation->instance_name) && ! empty($result['instance_name'])) {
            $convUpdates['instance_name'] = $result['instance_name'];
        }
        $conversation->update($convUpdates);
        if (! $isBot && $senderUserId !== null
            && $conversation->workflow_status !== CrmConversation::WORKFLOW_WAITING_CUSTOMER) {
            $this->lifecycle->transition(
                $conversation,
                CrmConversation::WORKFLOW_WAITING_CUSTOMER,
                $senderUserId,
                null,
                ['source' => 'agent_reply']
            );
        }
        $contact->update(['last_interaction_at' => now()]);
        $conversation->refresh();

        $this->safeDispatchEvent(new CrmMessageSent($message, $conversation));

        $this->dispatchWebhooks($conversation->empresa_id, $conversation->sucursal_id, 'message.sent', [
            'conversation_id' => $conversation->id,
            'contact' => [
                'id' => $contact->id,
                'phone' => $contact->phone,
                'name' => $contact->name,
                'external_ref' => $contact->external_ref,
            ],
            'message' => [
                'id' => $message->id,
                'external_message_id' => $message->external_message_id,
                'direction' => $message->direction,
                'message_type' => $message->message_type,
                'body' => $message->body,
                'status' => $message->status,
                'media_url' => $message->media_url,
                'created_at' => $message->created_at?->toIso8601String(),
            ],
        ]);

        return $message->load([
            'sender:id,name',
            'replyTo:id,direction,body,message_type,media_filename,sender_user_id',
        ]);
    }

    /**
     * Registra un evento interno discreto en la línea de tiempo del chat (sin enviarlo por WhatsApp).
     *
     * @param  array<string, mixed>  $meta
     */
    public function recordSystemEvent(
        CrmConversation $conversation,
        string $body,
        ?int $actorUserId = null,
        array $meta = []
    ): CrmMessage {
        $message = CrmMessage::create([
            'conversation_id' => $conversation->id,
            'direction' => CrmMessage::DIRECTION_SYSTEM,
            'sender_user_id' => $actorUserId,
            'message_type' => 'system_event',
            'body' => trim($body),
            'status' => 'sent',
            'metadata' => $meta !== [] ? $meta : null,
        ]);

        $this->safeDispatchEvent(new CrmMessageSent($message, $conversation));

        return $message->load([
            'sender:id,name',
            'replyTo:id,direction,body,message_type,media_filename,sender_user_id',
        ]);
    }

    /**
     * Agrega, actualiza o quita una reacción emoji de un asesor sobre un mensaje.
     *
     * @return array{message: CrmMessage, whatsapp_result: ?array<string, mixed>}
     */
    public function reactToMessage(CrmMessage $message, string $emoji, ?User $actor = null): array
    {
        $message->loadMissing('conversation.contact');
        $conversation = $message->conversation;
        $contact = $conversation?->contact;
        $cleanEmoji = trim($emoji);

        $meta = $message->metadata ?? [];
        $reactions = is_array($meta['reactions'] ?? null) ? array_values($meta['reactions']) : [];
        $actorId = $actor?->id ? (int) $actor->id : 0;

        $existingIndex = null;
        $existingSame = false;
        foreach ($reactions as $idx => $item) {
            if (($item['by'] ?? null) === 'agent' && (int) ($item['user_id'] ?? 0) === $actorId) {
                $existingIndex = $idx;
                $existingSame = ($item['emoji'] ?? '') === $cleanEmoji;
                break;
            }
        }

        $effectiveEmoji = $cleanEmoji;
        if ($cleanEmoji === '' || $existingSame) {
            if ($existingIndex !== null) {
                array_splice($reactions, $existingIndex, 1);
            }
            $effectiveEmoji = '';
        } else {
            $entry = [
                'emoji' => $cleanEmoji,
                'by' => 'agent',
                'user_id' => $actorId > 0 ? $actorId : null,
                'name' => $actor?->name ?: 'Asesor',
            ];
            if ($existingIndex !== null) {
                $reactions[$existingIndex] = $entry;
            } else {
                $reactions[] = $entry;
            }
        }

        if ($reactions === []) {
            unset($meta['reactions']);
        } else {
            $meta['reactions'] = $reactions;
        }

        $message->update(['metadata' => $meta !== [] ? $meta : null]);

        $waRes = null;
        if (
            $conversation &&
            $contact &&
            ! empty($message->external_message_id) &&
            in_array($message->direction, [CrmMessage::DIRECTION_INBOUND, CrmMessage::DIRECTION_OUTBOUND], true)
        ) {
            $waRes = $this->channelAdapter->sendReaction(
                $conversation->empresa_id,
                $conversation->sucursal_id,
                $contact->phone,
                (string) $message->external_message_id,
                $effectiveEmoji,
                $message->direction === CrmMessage::DIRECTION_OUTBOUND,
                ['instance' => $conversation->instance_name]
            );
        }

        if ($conversation) {
            $this->safeDispatchEvent(new CrmMessageUpdated($message->fresh(), $conversation));
        }

        return [
            'message' => $message->fresh([
                'sender:id,name',
                'replyTo:id,direction,body,message_type,media_filename,sender_user_id',
            ]),
            'whatsapp_result' => $waRes,
        ];
    }

    /**
     * Sincroniza una reacción entrante enviada por el cliente desde WhatsApp.
     *
     * @param  array<string, mixed>  $data
     */
    public function handleInboundReaction(array $data, ?Sucursal $sucursal = null): ?CrmMessage
    {
        $instance = (string) ($data['instance'] ?? '');
        if (! $sucursal && $instance !== '') {
            $sucursal = Sucursal::withoutGlobalScopes()
                ->where('whatsapp_instance', $instance)
                ->first();
        }

        $empresaId = $sucursal?->empresa_id ?? (isset($data['empresa_id']) ? (int) $data['empresa_id'] : null);
        $targetExternalId = trim((string) ($data['target_message_id'] ?? ''));

        if (! $empresaId || $targetExternalId === '') {
            return null;
        }

        $message = CrmMessage::query()
            ->with('conversation.contact')
            ->where('external_message_id', $targetExternalId)
            ->whereHas('conversation', fn ($q) => $q->where('empresa_id', $empresaId))
            ->first();

        if (! $message) {
            return null;
        }

        $emoji = trim((string) ($data['emoji'] ?? ''));
        $meta = $message->metadata ?? [];
        $reactions = is_array($meta['reactions'] ?? null) ? array_values($meta['reactions']) : [];

        $existingIndex = null;
        foreach ($reactions as $idx => $item) {
            if (($item['by'] ?? null) === 'customer') {
                $existingIndex = $idx;
                break;
            }
        }

        if ($emoji === '') {
            if ($existingIndex !== null) {
                array_splice($reactions, $existingIndex, 1);
            }
        } else {
            $entry = [
                'emoji' => $emoji,
                'by' => 'customer',
                'name' => $message->conversation?->contact?->name ?: ($data['push_name'] ?? 'Cliente'),
            ];
            if ($existingIndex !== null) {
                $reactions[$existingIndex] = $entry;
            } else {
                $reactions[] = $entry;
            }
        }

        if ($reactions === []) {
            unset($meta['reactions']);
        } else {
            $meta['reactions'] = $reactions;
        }

        $message->update(['metadata' => $meta !== [] ? $meta : null]);

        if ($message->conversation) {
            $this->safeDispatchEvent(new CrmMessageUpdated($message->fresh(), $message->conversation));
        }

        return $message->fresh();
    }

    /**
     * Reenvía un mensaje existente (texto o adjunto) a otra conversación.
     */
    public function forwardMessage(
        CrmMessage $sourceMessage,
        CrmConversation $targetConversation,
        ?int $senderUserId = null
    ): CrmMessage {
        $options = ['is_forwarded' => true];
        $body = (string) ($sourceMessage->body ?? '');

        if (! empty($sourceMessage->media_path) && Storage::disk('public')->exists($sourceMessage->media_path)) {
            $options['stored_media_path'] = $sourceMessage->media_path;
            $options['media_filename'] = $sourceMessage->media_filename;
            $options['media_mime'] = $sourceMessage->media_mime;
            $options['media_type'] = $sourceMessage->message_type;
            if ($body === (string) ($sourceMessage->media_filename ?? '')) {
                $body = '';
            }
        } elseif (! empty($sourceMessage->metadata['media_url_external'])) {
            $options['media_url'] = (string) $sourceMessage->metadata['media_url_external'];
            $options['media_filename'] = $sourceMessage->media_filename;
            $options['media_mime'] = $sourceMessage->media_mime;
            $options['media_type'] = $sourceMessage->message_type;
        }

        return $this->sendMessage($targetConversation, $body, $senderUserId, $options);
    }

    /**
     * Envía la ubicación/mapa de la sucursal en 1 clic por WhatsApp (pin nativo o enlace Google Maps).
     */
    public function sendBranchLocation(
        CrmConversation $conversation,
        Sucursal $sucursal,
        ?int $senderUserId = null
    ): CrmMessage {
        $conversation->loadMissing(['contact', 'sucursal']);
        $contact = $conversation->contact;

        $lat = $sucursal->latitud !== null ? (float) $sucursal->latitud : null;
        $lng = $sucursal->longitud !== null ? (float) $sucursal->longitud : null;
        $hasCoords = $lat !== null && $lng !== null && ($lat != 0.0 || $lng != 0.0);
        $address = trim((string) ($sucursal->direccion ?? ''));
        $branchName = trim((string) ($sucursal->nombre ?: 'Nuestra sucursal'));

        if (! $hasCoords && $address === '') {
            throw new \InvalidArgumentException('Esta sucursal aún no tiene dirección ni coordenadas GPS configuradas.');
        }

        $mapsUrl = $hasCoords
            ? "https://maps.google.com/?q={$lat},{$lng}"
            : ('https://www.google.com/maps/search/?api=1&query=' . urlencode($address));

        $textLines = ["📍 *{$branchName}*"];
        if ($address !== '') {
            $textLines[] = $address;
        }
        $textLines[] = $mapsUrl;
        $displayBody = implode("\n", $textLines);

        if ($hasCoords) {
            $result = $this->channelAdapter->sendLocation(
                $conversation->empresa_id,
                $conversation->sucursal_id ?? $sucursal->id,
                $contact->phone,
                $lat,
                $lng,
                $branchName,
                $address,
                ['instance' => $conversation->instance_name, 'url' => $mapsUrl]
            );
        } else {
            $result = $this->channelAdapter->sendText(
                $conversation->empresa_id,
                $conversation->sucursal_id ?? $sucursal->id,
                $contact->phone,
                $displayBody,
                ['instance' => $conversation->instance_name, 'sync' => true]
            );
        }

        $message = CrmMessage::create([
            'conversation_id' => $conversation->id,
            'whatsapp_message_id' => $result['whatsapp_message_id'] ?? null,
            'external_message_id' => $result['external_message_id'] ?? null,
            'direction' => CrmMessage::DIRECTION_OUTBOUND,
            'sender_user_id' => $senderUserId,
            'message_type' => 'location',
            'body' => $displayBody,
            'status' => $result['status'] ?? 'sent',
            'metadata' => array_filter([
                'error' => $result['error'] ?? null,
                'location' => [
                    'sucursal_id' => $sucursal->id,
                    'name' => $branchName,
                    'address' => $address,
                    'latitude' => $lat,
                    'longitude' => $lng,
                    'maps_url' => $mapsUrl,
                ],
            ]),
        ]);

        $convUpdates = [
            'last_message_preview' => "📍 Ubicación: {$branchName}",
            'last_message_at' => now(),
        ];
        if ($senderUserId !== null) {
            $convUpdates['unread_count'] = 0;
            $convUpdates['last_agent_reply_at'] = now();
        }
        $conversation->update($convUpdates);
        $contact->update(['last_interaction_at' => now()]);
        $conversation->refresh();

        $this->safeDispatchEvent(new CrmMessageSent($message, $conversation));

        return $message->load([
            'sender:id,name',
            'replyTo:id,direction,body,message_type,media_filename,sender_user_id',
        ]);
    }

    /**
     * Registra en el hilo CRMInbox una notificación saliente enviada por otro módulo de FixSale (sin reenviar a WhatsApp).
     *
     * @param  array<string, mixed>|null  $whatsappResult
     * @param  array<string, mixed>  $metadata
     */
    public function recordSystemOutboundMessage(
        int $empresaId,
        ?int $sucursalId,
        string $phone,
        string $body,
        ?string $contactName = null,
        ?array $whatsappResult = null,
        array $metadata = [],
        ?int $senderUserId = null,
    ): ?CrmMessage {
        $conn = config('database.default') === 'sqlite' ? 'sqlite' : 'landlord';
        if (! Schema::connection($conn)->hasTable('crm_conversations')) {
            return null;
        }

        $sucursal = $sucursalId ? Sucursal::withoutGlobalScopes()->find($sucursalId) : null;
        $empresa = Empresa::find($empresaId);
        $countryCode = $sucursal?->paisTelefono?->codigo_telefonico
            ?? $empresa?->pais?->codigo_telefonico
            ?? '+58';

        $formattedPhone = WhatsAppService::formatPhoneNumber($phone, $countryCode);
        if ($formattedPhone === '' || trim($body) === '') {
            return null;
        }

        $cleanName = $contactName ? trim($contactName) : null;
        $contact = CrmContact::firstOrCreate(
            ['empresa_id' => $empresaId, 'phone' => $formattedPhone],
            [
                'sucursal_id' => $sucursalId,
                'name' => $cleanName ?: null,
                'last_interaction_at' => now(),
            ]
        );

        $contactUpdates = ['last_interaction_at' => now()];
        if ($cleanName && empty($contact->name)) {
            $contactUpdates['name'] = $cleanName;
        }
        $contact->update($contactUpdates);

        $conversation = CrmConversation::query()
            ->where('empresa_id', $empresaId)
            ->where('contact_id', $contact->id)
            ->where('channel', 'whatsapp')
            ->latest('id')
            ->first();

        if (! $conversation) {
            $conversation = CrmConversation::create([
                'empresa_id' => $empresaId,
                'sucursal_id' => $sucursalId,
                'instance_name' => $sucursal?->getWhatsAppInstanceName(),
                'channel' => 'whatsapp',
                'contact_id' => $contact->id,
                'status' => CrmConversation::STATUS_OPEN,
                'unread_count' => 0,
            ]);
        }

        $extId = $whatsappResult['data']['key']['id'] ?? $whatsappResult['messageId'] ?? null;
        $localMsgId = isset($whatsappResult['local_message_id']) ? (int) $whatsappResult['local_message_id'] : null;

        $message = CrmMessage::create([
            'conversation_id' => $conversation->id,
            'whatsapp_message_id' => $localMsgId,
            'external_message_id' => $extId ? (string) $extId : null,
            'direction' => CrmMessage::DIRECTION_OUTBOUND,
            'sender_user_id' => $senderUserId,
            'message_type' => 'text',
            'body' => $body,
            'status' => 'sent',
            'metadata' => array_merge(['is_system_notification' => true], $metadata),
        ]);

        $convUpdates = [
            'last_message_preview' => $this->buildPreviewText('text', $body, null),
            'last_message_at' => now(),
        ];
        if ($conversation->status === CrmConversation::STATUS_RESOLVED) {
            $convUpdates['status'] = CrmConversation::STATUS_OPEN;
        }
        $conversation->update($convUpdates);
        $conversation->refresh();

        $this->safeDispatchEvent(new CrmMessageSent($message, $conversation));

        return $message->load([
            'sender:id,name',
            'replyTo:id,direction,body,message_type,media_filename,sender_user_id',
        ]);
    }

    /**
     * Inicia (o reutiliza) una conversación con un teléfono y envía el mensaje.
     *
     * @param  array<string, mixed>  $options
     * @return array{conversation: CrmConversation, message: CrmMessage}
     */
    public function startOrSendToPhone(
        int $empresaId,
        ?int $sucursalId,
        string $phone,
        string $body,
        ?int $senderUserId = null,
        array $options = []
    ): array {
        $sucursal = $sucursalId ? Sucursal::withoutGlobalScopes()->find($sucursalId) : null;
        $empresa = Empresa::find($empresaId);
        $countryCode = $sucursal?->paisTelefono?->codigo_telefonico
            ?? $empresa?->pais?->codigo_telefonico
            ?? '+58';

        $formattedPhone = WhatsAppService::formatPhoneNumber($phone, $countryCode);
        if ($formattedPhone === '') {
            throw new \InvalidArgumentException('Número telefónico inválido.');
        }

        $contactName = isset($options['name']) ? trim((string) $options['name']) : null;
        $contact = CrmContact::firstOrCreate(
            ['empresa_id' => $empresaId, 'phone' => $formattedPhone],
            [
                'sucursal_id' => $sucursalId,
                'name' => $contactName ?: null,
                'last_interaction_at' => now(),
            ]
        );

        if ($contactName && empty($contact->name)) {
            $contact->update(['name' => $contactName]);
        }

        $conversation = CrmConversation::query()
            ->where('empresa_id', $empresaId)
            ->where('contact_id', $contact->id)
            ->where('channel', 'whatsapp')
            ->latest('id')
            ->first();

        if (! $conversation) {
            $conversation = CrmConversation::create([
                'empresa_id' => $empresaId,
                'sucursal_id' => $sucursalId,
                'instance_name' => $sucursal?->getWhatsAppInstanceName(),
                'channel' => 'whatsapp',
                'contact_id' => $contact->id,
                'assigned_user_id' => $senderUserId,
                'status' => CrmConversation::STATUS_OPEN,
                'unread_count' => 0,
            ]);
        } elseif ($conversation->status === CrmConversation::STATUS_RESOLVED) {
            $conversation->update(['status' => CrmConversation::STATUS_OPEN]);
        }

        $message = $this->sendMessage($conversation, $body, $senderUserId, $options);

        return [
            'conversation' => $conversation->fresh(['contact', 'tags', 'assignedUser:id,name']),
            'message' => $message,
        ];
    }

    /**
     * Enriquece el contacto con datos de Cliente, Órdenes de Reparación y Ventas POS de FixSale.
     *
     * @return array{
     *   cliente: ?array<string, mixed>,
     *   ordenes_reparacion: array<int, array<string, mixed>>,
     *   ventas_recientes: array<int, array<string, mixed>>
     * }
     */
    public function enrichContactContext(CrmContact $contact): array
    {
        $digits = preg_replace('/\D/', '', (string) $contact->phone) ?: '';
        if (strlen($digits) < 7) {
            return ['cliente' => null, 'ordenes_reparacion' => [], 'ventas_recientes' => []];
        }

        $lastDigits = strlen($digits) > 10 ? substr($digits, -10) : $digits;

        $cliente = Cliente::withoutGlobalScopes()
            ->where('empresa_id', $contact->empresa_id)
            ->where(function ($q) use ($digits, $lastDigits) {
                $q->where('telefono', 'like', "%{$lastDigits}%")
                    ->orWhere('telefono', 'like', "%{$digits}%");
            })
            ->first();

        $ordenesQuery = OrdenReparacion::withoutGlobalScopes()
            ->where('empresa_id', $contact->empresa_id)
            ->where(function ($q) use ($cliente, $lastDigits, $digits) {
                if ($cliente) {
                    $q->where('cliente_id', $cliente->id)
                        ->orWhere('cliente_telefono', 'like', "%{$lastDigits}%");
                } else {
                    $q->where('cliente_telefono', 'like', "%{$lastDigits}%")
                        ->orWhere('cliente_telefono', 'like', "%{$digits}%");
                }
            })
            ->orderByDesc('id')
            ->limit(10)
            ->get();

        $estados = OrdenReparacion::getEstados();

        $ordenes = $ordenesQuery->map(function (OrdenReparacion $orden) use ($estados) {
            $estadoInfo = $estados[$orden->estado_orden] ?? null;

            return [
                'id' => $orden->id,
                'numero_orden' => $orden->numero_orden,
                'dispositivo' => trim(($orden->tipo_dispositivo ?? '') . ' ' . ($orden->marca_nombre ?? '') . ' ' . ($orden->modelo_nombre ?? '')),
                'estado_orden' => $orden->estado_orden,
                'estado_label' => $estadoInfo['title'] ?? $orden->estado_orden,
                'costo_estimado' => (float) ($orden->costo_estimado ?? 0),
                'saldo_restante' => (float) ($orden->saldo_restante ?? 0),
                'fecha_recepcion' => $orden->fecha_recepcion?->format('Y-m-d'),
                'url' => "/admin/reparaciones/{$orden->id}",
                'tracking_url' => url("/reparacion/{$orden->empresa_id}/consultar/" . urlencode((string) $orden->numero_orden)),
            ];
        })->values()->all();

        $ventasRecientes = [];
        if ($cliente) {
            try {
                if (Schema::hasTable('sales')) {
                    $ventasRecientes = Sale::withoutGlobalScopes()
                        ->where('empresa_id', $contact->empresa_id)
                        ->where('cliente_id', $cliente->id)
                        ->orderByDesc('id')
                        ->limit(5)
                        ->get()
                        ->map(fn (Sale $sale) => [
                            'id' => $sale->id,
                            'codigo_ticket' => $sale->codigo_ticket,
                            'total' => (float) ($sale->total ?? 0),
                            'metodo_pago' => $sale->metodo_pago,
                            'estado' => $sale->estado,
                            'es_credito' => (bool) ($sale->es_credito ?? false),
                            'saldo_credito' => (float) ($sale->saldo_credito ?? 0),
                            'fecha' => $sale->created_at?->format('Y-m-d'),
                        ])
                        ->values()
                        ->all();
                }
            } catch (\Throwable) {
                $ventasRecientes = [];
            }
        }

        return [
            'cliente' => $cliente ? [
                'id' => $cliente->id,
                'nombre' => $cliente->nombre,
                'telefono' => $cliente->telefono,
                'email' => $cliente->email,
                'direccion' => $cliente->direccion,
                'limite_credito' => (float) ($cliente->limite_credito ?? 0),
                'saldo_pendiente' => (float) ($cliente->saldo_pendiente ?? 0),
            ] : null,
            'ordenes_reparacion' => $ordenes,
            'ventas_recientes' => $ventasRecientes,
        ];
    }

    /**
     * Notifica actualización de conversación a eventos internos y webhooks.
     */
    public function notifyConversationUpdated(CrmConversation $conversation): void
    {
        $conversation->loadMissing(['contact', 'tags', 'assignedUser:id,name']);

        $this->safeDispatchEvent(new CrmConversationUpdated($conversation));

        $this->dispatchWebhooks($conversation->empresa_id, $conversation->sucursal_id, 'conversation.updated', [
            'conversation_id' => $conversation->id,
            'status' => $conversation->status,
            'assigned_user_id' => $conversation->assigned_user_id,
            'tags' => $conversation->tags->pluck('name')->values()->all(),
            'contact' => [
                'id' => $conversation->contact?->id,
                'phone' => $conversation->contact?->phone,
                'external_ref' => $conversation->contact?->external_ref,
            ],
        ]);
    }

    /**
     * Dispara webhooks salientes activos suscritos al evento.
     *
     * @param  array<string, mixed>  $data
     */
    public function dispatchWebhooks(int $empresaId, ?int $sucursalId, string $event, array $data): void
    {
        $webhooks = CrmWebhook::query()
            ->where('empresa_id', $empresaId)
            ->where('is_active', true)
            ->when($sucursalId !== null, function ($q) use ($sucursalId) {
                $q->where(fn ($sub) => $sub->whereNull('sucursal_id')->orWhere('sucursal_id', $sucursalId));
            })
            ->get();

        foreach ($webhooks as $webhook) {
            if (! $webhook->subscribesTo($event)) {
                continue;
            }

            $payload = [
                'event' => $event,
                'empresa_id' => $empresaId,
                'sucursal_id' => $sucursalId,
                'timestamp' => now()->toIso8601String(),
                'data' => $data,
            ];

            DispatchCrmWebhookJob::dispatch($webhook->id, $event, $payload);
        }
    }

    /**
     * Envía un webhook de prueba inmediato y retorna la entrega registrada.
     */
    public function sendTestWebhook(CrmWebhook $webhook): CrmWebhookDelivery
    {
        $payload = [
            'event' => 'webhook.test',
            'empresa_id' => $webhook->empresa_id,
            'sucursal_id' => $webhook->sucursal_id,
            'timestamp' => now()->toIso8601String(),
            'data' => [
                'message' => 'Prueba de conexión CRMInbox FixSale',
                'webhook_id' => $webhook->id,
                'webhook_name' => $webhook->name,
            ],
        ];

        return DispatchCrmWebhookJob::deliver($webhook, 'webhook.test', $payload, 1);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function persistInboundMedia(
        int $empresaId,
        ?Sucursal $sucursal,
        array $data,
        ?string $filename,
        ?string $mime
    ): ?string {
        $bytes = null;

        if (! empty($data['media_base64'])) {
            $decoded = base64_decode((string) $data['media_base64'], true);
            if ($decoded !== false && $decoded !== '') {
                $bytes = $decoded;
            }
        } elseif (! empty($data['media_file_id'])) {
            try {
                $baseUrl = rtrim(config('whatsapp.api_url', 'http://127.0.0.1:3001'), '/');
                $apiKey = $sucursal?->empresa?->whatsapp_api_key ?? config('whatsapp.api_key', 'my_secret_key_123');
                $fileId = basename((string) $data['media_file_id']);
                $resp = Http::withHeaders(['x-api-key' => (string) $apiKey])
                    ->timeout(15)
                    ->get("{$baseUrl}/api/media/inbox/{$fileId}");
                if ($resp->successful() && $resp->body() !== '') {
                    $bytes = $resp->body();
                }
            } catch (\Throwable $e) {
                Log::warning('CrmInbox: no se pudo descargar media_file_id: ' . $e->getMessage());
            }
        }

        if ($bytes === null) {
            return null;
        }

        $ext = $filename ? pathinfo($filename, PATHINFO_EXTENSION) : '';
        if ($ext === '' && $mime) {
            $ext = match (true) {
                str_contains($mime, 'png') => 'png',
                str_contains($mime, 'webp') => 'webp',
                str_contains($mime, 'jpeg'), str_contains($mime, 'jpg') => 'jpg',
                str_contains($mime, 'pdf') => 'pdf',
                str_contains($mime, 'ogg') => 'ogg',
                str_contains($mime, 'mpeg'), str_contains($mime, 'mp3') => 'mp3',
                default => 'bin',
            };
        }
        $safeExt = preg_replace('/[^a-zA-Z0-9]/', '', $ext ?: 'bin') ?: 'bin';
        $relativePath = "crm-inbox/{$empresaId}/" . date('Ymd') . '_' . Str::random(16) . '.' . $safeExt;
        Storage::disk('public')->put($relativePath, $bytes);

        return $relativePath;
    }

    private function interpolateVariables(string $text, CrmConversation $conversation): string
    {
        if ($text === '') {
            return '';
        }

        $empresa = Empresa::find($conversation->empresa_id);
        $empresaNombre = $empresa?->nombre_comercial ?: ($empresa?->razon_social ?: config('app.name', 'FixSale'));
        $sucursalNombre = $conversation->sucursal?->nombre ?? '';
        $contactName = $conversation->contact?->name ?: ($conversation->contact?->phone ?? '');

        return str_replace(
            ['{{nombre}}', '{{empresa}}', '{{sucursal}}'],
            [$contactName, $empresaNombre, $sucursalNombre],
            $text
        );
    }

    private function detectMediaTypeFromMime(?string $mime, ?string $filename = null): string
    {
        $mime = strtolower((string) $mime);
        $ext = strtolower(pathinfo((string) $filename, PATHINFO_EXTENSION));

        if (str_starts_with($mime, 'image/') || in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'gif'], true)) {
            return 'image';
        }
        if (str_starts_with($mime, 'audio/') || in_array($ext, ['ogg', 'mp3', 'wav', 'm4a', 'opus', 'webm'], true)) {
            return 'audio';
        }

        return 'document';
    }

    private function buildPreviewText(string $mediaType, string $body, ?string $filename): string
    {
        $clean = trim(preg_replace('/\s+/', ' ', $body) ?? '');
        if ($clean !== '') {
            return mb_substr($clean, 0, 200);
        }

        return match ($mediaType) {
            'image' => '[Imagen]',
            'audio' => '[Audio]',
            'document' => '[Archivo] ' . ($filename ?: 'Documento'),
            default => '[Mensaje]',
        };
    }

    private function safeDispatchEvent(object $event): void
    {
        try {
            event($event);
        } catch (\Throwable $e) {
            Log::warning('CRMInbox broadcast skipped: ' . $e->getMessage());
        }
    }

    /**
     * Asigna el siguiente agente disponible por Round-Robin en la sucursal (o empresa) si está activo.
     */
    private function resolveRoundRobinAgentId(int $empresaId, ?int $sucursalId): ?int
    {
        try {
            $conn = config('database.default') === 'sqlite' ? 'sqlite' : 'landlord';
            if (! Schema::connection($conn)->hasTable('crm_bot_settings')) {
                return null;
            }

            $setting = CrmBotSetting::resolveFor($empresaId, $sucursalId);
            if (! $setting || ! $setting->auto_assign_enabled) {
                return null;
            }

            $configuredPool = is_array($setting->auto_assign_agent_ids)
                ? array_values(array_filter(array_map('intval', $setting->auto_assign_agent_ids)))
                : [];

            $baseQuery = User::query()
                ->where('empresa_id', $empresaId)
                ->where(function ($q) {
                    $q->whereNull('status')->orWhereIn('status', ['activo', 'active', '1']);
                })
                ->orderBy('id');

            if ($configuredPool !== []) {
                $candidates = (clone $baseQuery)
                    ->whereIn('id', $configuredPool)
                    ->when($sucursalId !== null, function ($q) use ($sucursalId) {
                        $q->where(fn ($sub) => $sub->whereNull('sucursal_id')->orWhere('sucursal_id', $sucursalId));
                    })
                    ->pluck('id')
                    ->all();

                if ($candidates === []) {
                    $candidates = (clone $baseQuery)->whereIn('id', $configuredPool)->pluck('id')->all();
                }
            } else {
                $candidates = $sucursalId !== null
                    ? (clone $baseQuery)->where('sucursal_id', $sucursalId)->pluck('id')->all()
                    : [];

                if ($candidates === []) {
                    $candidates = (clone $baseQuery)->pluck('id')->all();
                }
            }

            if ($candidates === []) {
                return null;
            }

            $candidates = array_values(array_map('intval', $candidates));
            $presenceByUser = DB::table('crm_agent_availability')
                ->whereIn('user_id', $candidates)
                ->get()
                ->keyBy('user_id');
            $activeLoads = CrmConversation::query()
                ->where('empresa_id', $empresaId)
                ->whereIn('assigned_user_id', $candidates)
                ->where('workflow_status', '!=', CrmConversation::WORKFLOW_RESOLVED)
                ->selectRaw('assigned_user_id, COUNT(*) as total')
                ->groupBy('assigned_user_id')
                ->pluck('total', 'assigned_user_id');

            $eligibleCandidates = array_values(array_filter($candidates, function (int $candidateId) use ($presenceByUser, $activeLoads): bool {
                $presence = $presenceByUser->get($candidateId);
                $availability = $presence?->availability ?? 'available';
                $capacity = (int) ($presence?->max_open_conversations ?? 10);
                $load = (int) $activeLoads->get($candidateId, 0);

                return $availability === 'available' && $load < $capacity;
            }));
            if ($eligibleCandidates === []) {
                return null;
            }

            $lastId = $setting->auto_assign_last_user_id ? (int) $setting->auto_assign_last_user_id : null;
            $nextIndex = 0;

            if ($lastId !== null) {
                $pos = array_search($lastId, $eligibleCandidates, true);
                if ($pos !== false) {
                    $nextIndex = ($pos + 1) % count($eligibleCandidates);
                }
            }

            $minimumLoad = min(array_map(
                fn (int $candidateId): int => (int) $activeLoads->get($candidateId, 0),
                $eligibleCandidates
            ));
            $leastLoaded = array_values(array_filter(
                $eligibleCandidates,
                fn (int $candidateId): bool => (int) $activeLoads->get($candidateId, 0) === $minimumLoad
            ));
            $roundRobinOrder = array_merge(
                array_slice($eligibleCandidates, $nextIndex),
                array_slice($eligibleCandidates, 0, $nextIndex)
            );
            $selectedId = current(array_values(array_intersect($roundRobinOrder, $leastLoaded)));
            $setting->update(['auto_assign_last_user_id' => $selectedId]);

            return $selectedId;
        } catch (\Throwable $e) {
            Log::warning('CRMInbox Round-Robin error: ' . $e->getMessage());

            return null;
        }
    }

    /**
     * Sincroniza la zona horaria de PHP y la conexión de BD con la de la empresa
     * cuando un mensaje entrante llega por webhook sin usuario autenticado.
     */
    private function applyEmpresaTimezone(int $empresaId, ?Sucursal $sucursal = null): void
    {
        try {
            $empresa = $sucursal?->empresa ?? Empresa::withoutGlobalScopes()->with('pais')->find($empresaId);
            $timezone = $empresa?->getTimezone();

            if (! empty($timezone)) {
                date_default_timezone_set($timezone);
                config(['app.timezone' => $timezone]);

                $offset = (new \DateTime('now', new \DateTimeZone($timezone)))->format('P');
                DB::statement("SET time_zone = '{$offset}'");
                if (config('database.default') !== 'sqlite' && config('database.connections.landlord')) {
                    DB::connection('landlord')->statement("SET time_zone = '{$offset}'");
                }
            }
        } catch (\Throwable) {
            // Silencioso en caso de zonas inválidas o SQLite en pruebas
        }
    }
}
