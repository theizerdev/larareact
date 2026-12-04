<?php

namespace App\Console\Commands;

use App\Services\CrmInbox\CrmFollowupService;
use Illuminate\Console\Command;

class RunCrmInboxFollowupsCommand extends Command
{
    protected $signature = 'crm-inbox:run-followups {--empresa= : ID específico de empresa}';

    protected $description = 'Ejecuta recordatorios automáticos de presupuestos, equipos listos y encuestas CSAT de CRMInbox.';

    public function handle(CrmFollowupService $followupService): int
    {
        $empresaOpt = $this->option('empresa');
        $empresaId = $empresaOpt !== null && $empresaOpt !== '' ? (int) $empresaOpt : null;

        $stats = $followupService->runForEmpresa($empresaId);

        $this->info(sprintf(
            'CRMInbox Follow-ups ejecutados → Presupuestos: %d | Retiro listo: %d | Encuestas CSAT: %d | Errores: %d',
            $stats['budget_reminders'],
            $stats['pickup_reminders'],
            $stats['csat_surveys'],
            $stats['errors'],
        ));

        return self::SUCCESS;
    }
}
