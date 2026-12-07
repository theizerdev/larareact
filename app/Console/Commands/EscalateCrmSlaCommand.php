<?php

namespace App\Console\Commands;

use App\Events\CrmInbox\CrmConversationUpdated;
use App\Models\CrmInbox\CrmBotSetting;
use App\Models\CrmInbox\CrmConversation;
use App\Models\CrmInbox\CrmConversationEvent;
use Illuminate\Console\Command;

class EscalateCrmSlaCommand extends Command
{
    protected $signature = 'crm-inbox:escalate-sla';

    protected $description = 'Registra alertas y escalaciones para conversaciones fuera de SLA';

    public function handle(): int
    {
        $settings = [];
        CrmConversation::query()
            ->where('status', '!=', CrmConversation::STATUS_RESOLVED)
            ->whereNotNull('last_customer_message_at')
            ->where('last_customer_message_at', '<=', now()->subMinute())
            ->where(function ($query) {
                $query->whereNull('last_agent_reply_at')
                    ->orWhereColumn('last_agent_reply_at', '<', 'last_customer_message_at');
            })
            ->orderBy('id')
            ->chunkById(100, function ($conversations) use (&$settings): void {
                foreach ($conversations as $conversation) {
                    $empresaId = (int) $conversation->empresa_id;
                    if (! array_key_exists($empresaId, $settings)) {
                        $settings[$empresaId] = CrmBotSetting::resolveFor($empresaId);
                    }
                    $setting = $settings[$empresaId];
                    $warningMinutes = max(1, (int) ($setting?->sla_warning_minutes ?: 10));
                    $criticalMinutes = max($warningMinutes + 1, (int) ($setting?->sla_critical_minutes ?: 30));
                    $elapsedMinutes = (int) $conversation->last_customer_message_at->diffInMinutes(now());

                    $levels = [];
                    if ($elapsedMinutes >= $warningMinutes) {
                        $levels[] = ['warning', 'last_sla_warning_for'];
                    }
                    if ($elapsedMinutes >= $criticalMinutes) {
                        $levels[] = ['critical', 'last_sla_critical_for'];
                    }

                    foreach ($levels as [$severity, $trackingColumn]) {
                        $claimed = CrmConversation::query()
                            ->whereKey($conversation->id)
                            ->where('status', '!=', CrmConversation::STATUS_RESOLVED)
                            ->where('last_customer_message_at', $conversation->last_customer_message_at)
                            ->where(function ($query) use ($conversation) {
                                $query->whereNull('last_agent_reply_at')
                                    ->orWhere('last_agent_reply_at', '<', $conversation->last_customer_message_at);
                            })
                            ->where(function ($query) use ($trackingColumn, $conversation) {
                                $query->whereNull($trackingColumn)
                                    ->orWhere($trackingColumn, '<', $conversation->last_customer_message_at);
                            })
                            ->update([$trackingColumn => $conversation->last_customer_message_at]);

                        if ($claimed !== 1) {
                            continue;
                        }

                        CrmConversationEvent::create([
                            'empresa_id' => $empresaId,
                            'conversation_id' => $conversation->id,
                            'actor_user_id' => null,
                            'event_type' => 'sla_' . $severity,
                            'reason' => $severity === 'critical'
                                ? 'La conversación superó el SLA crítico de primera respuesta.'
                                : 'La conversación se acerca al límite de primera respuesta.',
                            'metadata' => [
                                'severity' => $severity,
                                'elapsed_minutes' => $elapsedMinutes,
                                'threshold_minutes' => $severity === 'critical' ? $criticalMinutes : $warningMinutes,
                                'assigned_user_id' => $conversation->assigned_user_id,
                                'customer_message_at' => $conversation->last_customer_message_at->toIso8601String(),
                            ],
                            'created_at' => now(),
                        ]);

                        event(new CrmConversationUpdated($conversation->fresh()));
                    }
                }
            });

        return self::SUCCESS;
    }
}
