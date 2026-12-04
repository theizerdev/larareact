<?php

namespace App\Services\CrmInbox\Bot;

use App\Models\CrmInbox\CrmBotRule;
use App\Models\CrmInbox\CrmBotSetting;
use App\Models\CrmInbox\CrmContact;
use App\Models\CrmInbox\CrmConversation;
use App\Models\CrmInbox\CrmMessage;
use App\Models\CrmInbox\CrmTag;
use App\Services\CrmInbox\Bot\Contracts\BotEngineInterface;
use App\Services\CrmInbox\CrmInboxService;
use Illuminate\Support\Facades\Schema;

class CrmBotService
{
    public function __construct(
        private BotEngineInterface $engine,
        private CrmInboxService $crmInbox,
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
        if (! $setting || ! $setting->is_enabled) {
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
        $decision = $this->engine->evaluate($conversation, $incomingText, $setting, false);
        if ($decision === null || trim($decision['reply']) === '') {
            return null;
        }

        if (! empty($decision['rule_id'])) {
            CrmBotRule::where('id', (int) $decision['rule_id'])->increment('hits_count');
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

        if (! empty($decision['internal_note'])) {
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
                ],
            ]
        );

        $this->crmInbox->notifyConversationUpdated($conversation->fresh());

        return $botMessage;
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
        ];
    }
}
