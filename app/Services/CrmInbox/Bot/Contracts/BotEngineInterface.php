<?php

namespace App\Services\CrmInbox\Bot\Contracts;

use App\Models\CrmInbox\CrmBotSetting;
use App\Models\CrmInbox\CrmConversation;

interface BotEngineInterface
{
    /**
     * Evalúa un mensaje entrante y retorna la decisión de respuesta del bot o null si no aplica.
     *
     * @return array{
     *   reply: string,
     *   source: string,
     *   rule_id: ?int,
     *   action: string,
     *   next_state: ?string,
     *   pause_bot: bool,
     *   assign_tag_id: ?int,
     *   assign_tag_name: ?string,
     *   assign_user_id: ?int,
     *   internal_note: ?string,
     *   mark_welcome_sent: bool
     * }|null
     */
    public function evaluate(
        CrmConversation $conversation,
        string $incomingText,
        CrmBotSetting $setting,
        bool $isSimulation = false,
    ): ?array;
}
