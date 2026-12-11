<?php

namespace App\Services\CrmInbox\Bot;

use App\Models\CrmInbox\CrmBotRule;
use App\Models\CrmInbox\CrmBotDraft;
use App\Services\DeviceCatalogMatcherService;
use App\Models\CrmInbox\CrmBotSetting;
use App\Models\CrmInbox\CrmContact;
use App\Models\CrmInbox\CrmConversation;
use App\Models\CrmInbox\CrmConversationEvent;
use App\Models\CrmInbox\CrmCsatResponse;
use App\Models\CrmInbox\CrmMessage;
use App\Models\CrmInbox\CrmTag;
use App\Models\OrdenReparacion;
use App\Models\OrdenReparacionHistorial;
use App\Services\CrmInbox\Bot\Contracts\BotEngineInterface;
use App\Services\CrmInbox\CrmConversationLifecycleService;
use App\Services\CrmInbox\CrmInboxService;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class CrmBotService
{
    public function __construct(
        private BotEngineInterface $engine,
        private CrmInboxService $crmInbox,
        private CrmConversationLifecycleService $lifecycle,
    ) {}

    public function handleInboundMessage(CrmConversation $conversation, CrmMessage $inboundMessage): ?CrmMessage
    {
        $conn = config('database.default') === 'sqlite' ? 'sqlite' : 'landlord';
        if (! Schema::connection($conn)->hasTable('crm_bot_settings')) {
            return null;
        }

        if ($inboundMessage->direction !== CrmMessage::DIRECTION_INBOUND) {
            return null;
        }

        $setting = CrmBotSetting::resolveFor($conversation->empresa_id, $conversation->sucursal_id);
        $isAwaitingCsat = is_string($conversation->bot_state) && str_starts_with($conversation->bot_state, 'awaiting_csat:');
        if (
            $setting
            && (! $setting->is_enabled || ! $setting->fallback_enabled)
            && (int) ($conversation->bot_fallback_count ?? 0) > 0
        ) {
            $conversation->forceFill(['bot_fallback_count' => 0])->save();
        }

        if (! $setting || (! $setting->is_enabled && ! ($isAwaitingCsat && $setting->csat_enabled))) {
            return null;
        }

        if ($conversation->isBotPausedNow()) {
            return null;
        }

        $cooldownSec = max(0, (int) $setting->reply_cooldown_seconds);
        if ($cooldownSec > 0 && $conversation->bot_last_replied_at !== null) {
            if ($conversation->bot_last_replied_at->diffInSeconds(now()) < $cooldownSec) {
                return null;
            }
        }

        // Reiniciar ventana horaria anti-spam si corresponde
        $hourCount = (int) ($conversation->bot_replies_hour_count ?? 0);
        $hourResetAt = $conversation->bot_replies_hour_reset_at;
        if ($hourResetAt === null || $hourResetAt->isPast()) {
            $hourCount = 0;
            $hourResetAt = now()->addHour();
        }

        $maxPerHour = max(1, (int) $setting->max_bot_replies_per_hour);
        if ($hourCount >= $maxPerHour) {
            return null;
        }

        $incomingText = trim((string) ($inboundMessage->body ?? ''));
        if ($incomingText === '') {
            return null;
        }

        $conversation->loadMissing('contact');
        $fallbackCount = (int) ($conversation->bot_fallback_count ?? 0);
        $decision = $this->engine->evaluate($conversation, $incomingText, $setting, false);
        if ($decision === null || trim($decision['reply']) === '') {
            return null;
        }

        if (! empty($decision['rule_id'])) {
            CrmBotRule::where('id', (int) $decision['rule_id'])->increment('hits_count');
        }

        if (! empty($decision['contact_custom_fields_merge']) && $conversation->contact) {
            $mergedFields = array_merge(
                $conversation->contact->custom_fields ?? [],
                $decision['contact_custom_fields_merge']
            );
            $conversation->contact->update(['custom_fields' => $mergedFields]);
        }

        if (! empty($decision['budget_action'])) {
            $this->applyBudgetAction($conversation, $decision['budget_action']);
        }

        if (! empty($decision['csat_action'])) {
            $this->applyCsatAction($conversation, $decision['csat_action']);
        }

        if (! empty($decision['crm_draft']) && $conversation->contact) {
            $draft = $decision['crm_draft'];
            $draftPayload = is_array($draft['payload'] ?? null) ? $draft['payload'] : [];

            if (($draft['type'] ?? null) === 'repair' && ! empty($draftPayload['device'])) {
                try {
                    $resolved = app(DeviceCatalogMatcherService::class)->resolveDevice(
                        rawDevice: (string) $draftPayload['device'],
                        empresaId: (int) $conversation->empresa_id,
                        sucursalId: $conversation->sucursal_id ? (int) $conversation->sucursal_id : null,
                        autoCreate: true,
                    );

                    $draftPayload = array_merge($draftPayload, [
                        'marca_id' => $resolved['marca_id'],
                        'marca_nombre' => $resolved['marca_nombre'],
                        'marca_match_type' => $resolved['marca_match_type'],
                        'modelo_id' => $resolved['modelo_id'],
                        'modelo_nombre' => $resolved['modelo_nombre'],
                        'modelo_match_type' => $resolved['modelo_match_type'],
                        'device_normalized' => $resolved['device_normalized'],
                        'catalog_auto_created' => $resolved['catalog_auto_created'],
                    ]);
                } catch (\Throwable $e) {
                    Log::warning('DeviceCatalogMatcherService failed during bot draft creation', [
                        'conversation_id' => $conversation->id,
                        'device' => $draftPayload['device'] ?? null,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            CrmBotDraft::create([
                'empresa_id' => $conversation->empresa_id,
                'sucursal_id' => $conversation->sucursal_id,
                'contact_id' => $conversation->contact->id,
                'conversation_id' => $conversation->id,
                'type' => $draft['type'],
                'status' => 'draft',
                'payload' => $draftPayload,
            ]);
        }

        $convUpdates = [
            'bot_state' => $decision['next_state'],
            'bot_last_replied_at' => now(),
            'bot_replies_hour_count' => $hourCount + 1,
            'bot_replies_hour_reset_at' => $hourResetAt,
        ];

        if (! empty($decision['mark_welcome_sent'])) {
            $convUpdates['bot_welcome_sent_at'] = now();
        }

        if (! empty($decision['pause_bot'])) {
            $convUpdates['bot_paused'] = true;
            $convUpdates['bot_paused_until'] = null;
        }

        if (! empty($decision['assign_user_id']) && empty($conversation->assigned_user_id)) {
            $convUpdates['assigned_user_id'] = (int) $decision['assign_user_id'];
        }

        $conversation->update($convUpdates);

        if (! empty($decision['assign_tag_id'])) {
            $conversation->tags()->syncWithoutDetaching([(int) $decision['assign_tag_id']]);
        } elseif (! empty($decision['assign_tag_name'])) {
            $tag = CrmTag::firstOrCreate(
                ['empresa_id' => $conversation->empresa_id, 'name' => (string) $decision['assign_tag_name']],
                ['color' => '#f59e0b']
            );
            $conversation->tags()->syncWithoutDetaching([$tag->id]);
        }

        $isHandoff = ($decision['action'] ?? null) === 'handoff_human';
        if (! empty($decision['internal_note']) && ! $isHandoff) {
            $this->crmInbox->sendMessage(
                $conversation,
                (string) $decision['internal_note'],
                null,
                ['is_internal_note' => true]
            );
        }

        $botMessage = $this->crmInbox->sendMessage(
            $conversation->fresh(),
            (string) $decision['reply'],
            null,
            [
                'is_bot' => true,
                'bot_meta' => [
                    'bot_name' => $setting->bot_name,
                    'source' => $decision['source'],
                    'action' => $decision['action'],
                    'rule_id' => $decision['rule_id'],
                    'fallback_attempt' => ($decision['source'] ?? null) === 'fallback'
                        ? $fallbackCount + 1
                        : null,
                ],
            ]
        );

        if ($botMessage->status !== 'failed') {
            $conversation->forceFill([
                'bot_fallback_count' => ($decision['source'] ?? null) === 'fallback'
                    ? $fallbackCount + 1
                    : 0,
            ])->save();
        }

        if (($decision['source'] ?? null) === 'fallback' && $botMessage->status !== 'failed') {
            CrmConversationEvent::create([
                'empresa_id' => $conversation->empresa_id,
                'conversation_id' => $conversation->id,
                'actor_user_id' => null,
                'event_type' => 'bot_fallback',
                'reason' => 'El bot solicitó una aclaración para identificar la consulta.',
                'metadata' => [
                    'attempt' => $fallbackCount + 1,
                    'inbound_message_id' => $inboundMessage->id,
                    'bot_message_id' => $botMessage->id,
                ],
                'created_at' => now(),
            ]);
        }

        if ($isHandoff) {
            $handoffContext = $this->buildHandoffContext(
                $conversation->fresh('contact'),
                (string) ($decision['source'] ?? ''),
            );
            $internalNote = trim((string) ($decision['internal_note'] ?? ''));
            $internalNote = trim($internalNote . "\n\n" . $this->formatHandoffContext($handoffContext));
            $this->crmInbox->sendMessage(
                $conversation->fresh(),
                $internalNote,
                null,
                ['is_internal_note' => true],
            );

            $conversation->forceFill(['bot_handoff_at' => now()])->save();
            $this->lifecycle->transition(
                $conversation->fresh(),
                CrmConversation::WORKFLOW_WAITING_INTERNAL,
                null,
                $handoffContext['reason'],
                [
                    'source' => 'bot_handoff',
                    'rule_id' => $decision['rule_id'] ?? null,
                    'trigger_source' => $decision['source'] ?? null,
                    'reason' => $handoffContext['reason'],
                    'handoff_summary' => $handoffContext['summary'],
                    'fallback_attempts' => $fallbackCount,
                    'inbound_message_id' => $inboundMessage->id,
                    'bot_message_id' => $botMessage->id,
                ],
            );
        }

        $this->crmInbox->notifyConversationUpdated($conversation->fresh());

        return $botMessage;
    }

    /**
     * @return array{
     *     reason: string,
     *     summary: string,
     *     contact: array{name: string, phone: string},
     *     captured_data: array<string, string>,
     *     recent_messages: array<int, array{speaker: string, text: string}>
     * }
     */
    private function buildHandoffContext(CrmConversation $conversation, string $source): array
    {
        $contact = $conversation->contact;
        $reason = $source === 'fallback_escalation'
            ? 'La consulta siguió sin identificarse después de solicitar una aclaración.'
            : 'El bot derivó la conversación a atención humana.';
        $customFields = $contact?->custom_fields ?? [];
        $capturedData = [];

        foreach ([
            'Equipo' => 'cotizacion_dispositivo',
            'Falla o servicio' => 'cotizacion_falla',
        ] as $label => $key) {
            $value = $customFields[$key] ?? null;
            if (is_scalar($value) && trim((string) $value) !== '') {
                $capturedData[$label] = Str::limit(trim((string) $value), 200);
            }
        }

        $recentMessages = $conversation->messages()
            ->whereIn('direction', [CrmMessage::DIRECTION_INBOUND, CrmMessage::DIRECTION_OUTBOUND])
            ->orderByDesc('id')
            ->limit(5)
            ->get(['direction', 'sender_user_id', 'message_type', 'body'])
            ->reverse()
            ->values()
            ->map(function (CrmMessage $message): array {
                $text = trim(preg_replace('/\s+/u', ' ', (string) $message->body) ?? '');

                return [
                    'speaker' => $message->direction === CrmMessage::DIRECTION_INBOUND
                        ? 'Cliente'
                        : ($message->sender_user_id ? 'Agente' : 'Bot'),
                    'text' => Str::limit($text !== '' ? $text : "[{$message->message_type}]", 240),
                ];
            })
            ->all();

        $summary = $reason;
        if ($capturedData !== []) {
            $summary .= ' Datos capturados: ' . collect($capturedData)
                ->map(fn (string $value, string $label) => "{$label}: {$value}")
                ->implode('; ') . '.';
        }

        return [
            'reason' => $reason,
            'summary' => $summary,
            'contact' => [
                'name' => (string) ($contact?->name ?: 'Sin nombre'),
                'phone' => (string) ($contact?->phone ?: ''),
            ],
            'captured_data' => $capturedData,
            'recent_messages' => $recentMessages,
        ];
    }

    /**
     * @param  array{
     *     reason: string,
     *     summary: string,
     *     contact: array{name: string, phone: string},
     *     captured_data: array<string, string>,
     *     recent_messages: array<int, array{speaker: string, text: string}>
     * }  $context
     */
    private function formatHandoffContext(array $context): string
    {
        $lines = [
            'Resumen para el asesor',
            'Motivo: ' . $context['reason'],
            'Contacto: ' . $context['contact']['name'] . ($context['contact']['phone'] !== '' ? ' · ' . $context['contact']['phone'] : ''),
        ];

        foreach ($context['captured_data'] as $label => $value) {
            $lines[] = "{$label}: {$value}";
        }

        if ($context['recent_messages'] !== []) {
            $lines[] = 'Mensajes recientes:';
            foreach ($context['recent_messages'] as $message) {
                $lines[] = $message['speaker'] . ': ' . $message['text'];
            }
        }

        return implode("\n", $lines);
    }

    /**
     * Simula una respuesta del bot sin enviar mensajes por WhatsApp ni modificar registros en BD.
     *
     * @return array<string, mixed>
     */
    public function simulate(
        int $empresaId,
        ?int $sucursalId,
        string $messageText,
        ?string $phone = null,
        ?string $botState = null,
    ): array {
        $setting = CrmBotSetting::resolveFor($empresaId, $sucursalId);
        if (! $setting) {
            $setting = new CrmBotSetting(CrmBotSetting::defaultsForEmpresa($empresaId, $sucursalId));
        }

        $tempContact = new CrmContact([
            'empresa_id' => $empresaId,
            'sucursal_id' => $sucursalId,
            'phone' => $phone ? preg_replace('/\D/', '', $phone) : '584120000000',
            'name' => 'Cliente Simulado',
        ]);

        $tempConversation = new CrmConversation([
            'empresa_id' => $empresaId,
            'sucursal_id' => $sucursalId,
            'channel' => 'whatsapp',
            'status' => CrmConversation::STATUS_OPEN,
            'bot_state' => $botState,
        ]);
        $tempConversation->setRelation('contact', $tempContact);

        $decision = $this->engine->evaluate($tempConversation, $messageText, $setting, true);

        if ($decision === null) {
            return [
                'matched' => false,
                'bot_enabled' => (bool) $setting->is_enabled,
                'reply' => null,
                'source' => null,
                'action' => null,
                'next_state' => null,
                'pause_bot' => false,
                'internal_note' => null,
                'budget_action' => null,
                'contact_custom_fields_merge' => [],
            ];
        }

        return [
            'matched' => true,
            'bot_enabled' => (bool) $setting->is_enabled,
            'reply' => $decision['reply'],
            'source' => $decision['source'],
            'action' => $decision['action'],
            'next_state' => $decision['next_state'],
            'pause_bot' => (bool) $decision['pause_bot'],
            'internal_note' => $decision['internal_note'],
            'budget_action' => $decision['budget_action'] ?? null,
            'contact_custom_fields_merge' => $decision['contact_custom_fields_merge'] ?? [],
        ];
    }

    /**
     * @param  array{orden_id: int, decision: string, motivo: ?string}  $action
     */
    private function applyBudgetAction(CrmConversation $conversation, array $action): void
    {
        $orden = OrdenReparacion::withoutGlobalScopes()
            ->where('empresa_id', $conversation->empresa_id)
            ->find((int) $action['orden_id']);

        if (! $orden || ! in_array($orden->estado_orden, ['confirmacion_presupuesto', 'presupuestado'], true)) {
            return;
        }

        $estadoAnterior = $orden->estado_orden;
        if (($action['decision'] ?? '') === 'aprobar') {
            $orden->update(['estado_orden' => OrdenReparacion::ESTADO_EN_REPARACION]);

            OrdenReparacionHistorial::create([
                'orden_id' => $orden->id,
                'user_id' => null,
                'estado_anterior' => $estadoAnterior,
                'estado_nuevo' => OrdenReparacion::ESTADO_EN_REPARACION,
                'comentario' => 'Presupuesto APROBADO por el cliente vía WhatsApp (CRMInbox Bot).',
            ]);

            return;
        }

        $orden->update(['estado_orden' => OrdenReparacion::ESTADO_LISTO_SIN_SOLUCION]);
        $motivo = ! empty($action['motivo']) ? (' Motivo: ' . $action['motivo']) : '';

        OrdenReparacionHistorial::create([
            'orden_id' => $orden->id,
            'user_id' => null,
            'estado_anterior' => $estadoAnterior,
            'estado_nuevo' => OrdenReparacion::ESTADO_LISTO_SIN_SOLUCION,
            'comentario' => 'Presupuesto RECHAZADO por el cliente vía WhatsApp (CRMInbox Bot).' . $motivo,
        ]);
    }

    /**
     * @param  array{orden_id: int, rating: int, comment: ?string}  $action
     */
    private function applyCsatAction(CrmConversation $conversation, array $action): void
    {
        $conn = config('database.default') === 'sqlite' ? 'sqlite' : 'landlord';
        if (! Schema::connection($conn)->hasTable('crm_csat_responses')) {
            return;
        }

        $orden = OrdenReparacion::withoutGlobalScopes()
            ->where('empresa_id', $conversation->empresa_id)
            ->find((int) $action['orden_id']);

        CrmCsatResponse::updateOrCreate(
            ['orden_id' => (int) $action['orden_id']],
            [
                'empresa_id' => $conversation->empresa_id,
                'sucursal_id' => $orden?->sucursal_id ?? $conversation->sucursal_id,
                'tecnico_id' => $orden?->tecnico_id,
                'contact_id' => $conversation->contact_id,
                'conversation_id' => $conversation->id,
                'rating' => max(1, min(5, (int) $action['rating'])),
                'comment' => ! empty($action['comment']) ? (string) $action['comment'] : null,
                'responded_at' => now(),
            ]
        );
    }
}
