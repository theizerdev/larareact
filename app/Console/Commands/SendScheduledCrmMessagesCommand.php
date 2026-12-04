<?php

namespace App\Console\Commands;

use App\Services\CrmInbox\CrmScheduledMessageService;
use Illuminate\Console\Command;

class SendScheduledCrmMessagesCommand extends Command
{
    protected $signature = 'crm-inbox:send-scheduled {--empresa= : ID específico de empresa}';

    protected $description = 'Envía los mensajes programados pendientes en CRMInbox cuya hora ya llegó.';

    public function handle(CrmScheduledMessageService $service): int
    {
        $empresaOpt = $this->option('empresa');
        $empresaId = $empresaOpt !== null && $empresaOpt !== '' ? (int) $empresaOpt : null;

        $stats = $service->dispatchDueMessages($empresaId);

        $this->info(sprintf(
            'CRMInbox Mensajes Programados → Enviados: %d | Fallidos: %d',
            $stats['sent'],
            $stats['failed'],
        ));

        return self::SUCCESS;
    }
}
