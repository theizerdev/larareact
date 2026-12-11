<?php

namespace App\Services\CrmInbox;

use App\Models\CrmInbox\CrmConversation;
use App\Models\CrmInbox\CrmConversationEvent;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CrmConversationLifecycleService
{
    public function transition(
        CrmConversation $conversation,
        string $toStatus,
        ?int $actorUserId = null,
        ?string $reason = null,
        array $metadata = [],
    ): bool {
        if (! in_array($toStatus, CrmConversation::WORKFLOW_STATUSES, true)) {
            throw ValidationException::withMessages(['workflow_status' => 'Estado de conversación no válido.']);
        }

        if ($toStatus === CrmConversation::WORKFLOW_RESOLVED && trim((string) $reason) === '') {
            throw ValidationException::withMessages(['resolution_reason' => 'Indica el motivo de resolución.']);
        }

        $fromStatus = $conversation->workflow_status ?: match ($conversation->status) {
            CrmConversation::STATUS_RESOLVED => CrmConversation::WORKFLOW_RESOLVED,
            CrmConversation::STATUS_PENDING => CrmConversation::WORKFLOW_WAITING_CUSTOMER,
            default => CrmConversation::WORKFLOW_NEW,
        };

        if ($fromStatus === $toStatus) {
            if ($toStatus === CrmConversation::WORKFLOW_RESOLVED && $reason !== null) {
                $conversation->update(['resolution_reason' => trim($reason)]);
            }

            return false;
        }

        DB::transaction(function () use ($conversation, $fromStatus, $toStatus, $actorUserId, $reason, $metadata): void {
            $now = now();
            $updates = [
                'workflow_status' => $toStatus,
                'workflow_status_entered_at' => $now,
                'status' => $toStatus === CrmConversation::WORKFLOW_RESOLVED
                    ? CrmConversation::STATUS_RESOLVED
                    : CrmConversation::STATUS_OPEN,
            ];

            if ($fromStatus === CrmConversation::WORKFLOW_WAITING_CUSTOMER && $conversation->workflow_status_entered_at) {
                $elapsedMinutes = max(0, (int) floor($conversation->workflow_status_entered_at->diffInMinutes($now)));
                $updates['waiting_customer_minutes'] = max(0, (int) $conversation->waiting_customer_minutes) + $elapsedMinutes;
            } elseif ($fromStatus === CrmConversation::WORKFLOW_WAITING_INTERNAL && $conversation->workflow_status_entered_at) {
                $elapsedMinutes = max(0, (int) floor($conversation->workflow_status_entered_at->diffInMinutes($now)));
                $updates['waiting_internal_minutes'] = max(0, (int) $conversation->waiting_internal_minutes) + $elapsedMinutes;
            }

            if ($toStatus === CrmConversation::WORKFLOW_RESOLVED) {
                $updates['resolution_reason'] = trim((string) $reason);
                $updates['resolved_at'] = $now;
                $updates['bot_paused'] = false;
                $updates['bot_paused_until'] = null;
                $updates['bot_state'] = null;
            } elseif ($fromStatus === CrmConversation::WORKFLOW_RESOLVED) {
                $updates['resolved_at'] = null;
                $updates['reopens_count'] = (int) $conversation->reopens_count + 1;
            }

            $conversation->update($updates);

            CrmConversationEvent::create([
                'empresa_id' => $conversation->empresa_id,
                'conversation_id' => $conversation->id,
                'actor_user_id' => $actorUserId,
                'event_type' => ($metadata['source'] ?? null) === 'bot_handoff'
                    ? 'bot_handoff'
                    : ($toStatus === CrmConversation::WORKFLOW_RESOLVED
                    ? 'resolved'
                    : ($fromStatus === CrmConversation::WORKFLOW_RESOLVED ? 'reopened' : 'status_changed')),
                'from_status' => $fromStatus,
                'to_status' => $toStatus,
                'reason' => $reason ? trim($reason) : null,
                'metadata' => $metadata !== [] ? $metadata : null,
                'created_at' => $now,
            ]);
        });

        return true;
    }
}
