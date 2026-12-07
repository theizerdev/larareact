<?php

namespace App\Services\CrmInbox;

use App\Models\CrmInbox\CrmScheduledMessage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class CrmScheduledMessageService
{
    public function __construct(
        private CrmInboxService $crmInbox,
    ) {}

    /**
     * Despacha todos los mensajes programados cuya fecha/hora ya venció.
     *
     * @return array{sent: int, failed: int}
     */
    public function dispatchDueMessages(?int $empresaId = null): array
    {
        $stats = ['sent' => 0, 'failed' => 0];

        $conn = config('database.default') === 'sqlite' ? 'sqlite' : 'landlord';
        if (! Schema::connection($conn)->hasTable('crm_scheduled_messages')) {
            return $stats;
        }

        CrmScheduledMessage::query()
            ->where('status', CrmScheduledMessage::STATUS_PROCESSING)
            ->when($empresaId !== null, fn ($q) => $q->where('empresa_id', $empresaId))
            ->where('last_attempt_at', '<=', now()->subMinutes(15))
            ->update([
                'status' => CrmScheduledMessage::STATUS_FAILED,
                'error_message' => 'Resultado incierto: el proceso se interrumpió durante el envío. Verifica WhatsApp antes de reintentar.',
            ]);

        $due = CrmScheduledMessage::query()
            ->with('conversation.contact')
            ->where('status', CrmScheduledMessage::STATUS_PENDING)
            ->where('scheduled_for', '<=', now())
            ->when($empresaId !== null, fn ($q) => $q->where('empresa_id', $empresaId))
            ->orderBy('scheduled_for')
            ->limit(50)
            ->get();

        foreach ($due as $item) {
            $claimed = CrmScheduledMessage::query()
                ->whereKey($item->id)
                ->where('status', CrmScheduledMessage::STATUS_PENDING)
                ->update([
                    'status' => CrmScheduledMessage::STATUS_PROCESSING,
                    'attempt_count' => DB::raw('attempt_count + 1'),
                    'last_attempt_at' => now(),
                    'error_message' => null,
                ]);

            if ($claimed !== 1) {
                continue;
            }

            if (! $item->conversation || ! $item->conversation->contact) {
                $item->update([
                    'status' => CrmScheduledMessage::STATUS_FAILED,
                    'error_message' => 'Conversación o contacto no encontrado.',
                ]);
                $stats['failed']++;

                continue;
            }

            try {
                $msg = $this->crmInbox->sendMessage(
                    $item->conversation,
                    (string) $item->body,
                    $item->sender_user_id ? (int) $item->sender_user_id : null,
                    [
                        'reply_to_message_id' => $item->reply_to_message_id,
                        'scheduled_message_id' => $item->id,
                    ]
                );

                if ($msg->status === 'failed') {
                    $item->update([
                        'status' => CrmScheduledMessage::STATUS_FAILED,
                        'sent_message_id' => $msg->id,
                        'error_message' => (string) ($msg->metadata['error'] ?? 'Error al enviar mensaje programado.'),
                    ]);
                    $stats['failed']++;
                } else {
                    $item->update([
                        'status' => CrmScheduledMessage::STATUS_SENT,
                        'sent_message_id' => $msg->id,
                        'sent_at' => now(),
                        'error_message' => null,
                    ]);
                    $stats['sent']++;
                }
            } catch (\Throwable $e) {
                Log::warning("CRMInbox scheduled message #{$item->id} failed: " . $e->getMessage());
                $item->update([
                    'status' => CrmScheduledMessage::STATUS_FAILED,
                    'error_message' => $e->getMessage(),
                ]);
                $stats['failed']++;
            }
        }

        return $stats;
    }
}
