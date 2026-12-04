<?php

namespace App\Services\CrmInbox;

use App\Models\CrmInbox\CrmBotSetting;
use App\Models\CrmInbox\CrmCsatResponse;
use App\Models\CrmInbox\CrmFollowupLog;
use App\Models\Empresa;
use App\Models\OrdenReparacion;
use App\Models\Sucursal;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class CrmFollowupService
{
    public function __construct(
        private CrmInboxService $crmInbox,
    ) {}

    /**
     * Ejecuta los seguimientos automáticos (presupuesto sin respuesta, retiro pendiente y encuesta CSAT).
     *
     * @return array{budget_reminders: int, pickup_reminders: int, csat_surveys: int, errors: int}
     */
    public function runForEmpresa(?int $empresaId = null): array
    {
        $stats = [
            'budget_reminders' => 0,
            'pickup_reminders' => 0,
            'csat_surveys' => 0,
            'errors' => 0,
        ];

        $conn = config('database.default') === 'sqlite' ? 'sqlite' : 'landlord';
        if (
            ! Schema::connection($conn)->hasTable('crm_bot_settings')
            || ! Schema::connection($conn)->hasTable('crm_followup_logs')
            || ! Schema::hasTable('ordenes_reparacion')
        ) {
            return $stats;
        }

        $settings = CrmBotSetting::query()
            ->when($empresaId !== null, fn ($q) => $q->where('empresa_id', $empresaId))
            ->where(function ($q) {
                $q->where('budget_reminder_enabled', true)
                    ->orWhere('pickup_reminder_enabled', true)
                    ->orWhere('csat_enabled', true);
            })
            ->get();

        foreach ($settings as $setting) {
            $defaults = CrmBotSetting::defaultsForEmpresa($setting->empresa_id, $setting->sucursal_id);

            if ($setting->budget_reminder_enabled) {
                $hours = max(1, (int) ($setting->budget_reminder_hours ?: 24));
                $template = trim((string) ($setting->budget_reminder_message ?: $defaults['budget_reminder_message']));
                $sentIds = CrmFollowupLog::query()
                    ->where('empresa_id', $setting->empresa_id)
                    ->where('type', CrmFollowupLog::TYPE_BUDGET_REMINDER)
                    ->pluck('orden_id')
                    ->all();

                $ordenes = OrdenReparacion::withoutGlobalScopes()
                    ->with(['cliente', 'sucursal'])
                    ->where('empresa_id', $setting->empresa_id)
                    ->when($setting->sucursal_id !== null, fn ($q) => $q->where('sucursal_id', $setting->sucursal_id))
                    ->whereIn('estado_orden', ['confirmacion_presupuesto', 'presupuestado'])
                    ->where('updated_at', '<=', now()->subHours($hours))
                    ->where('updated_at', '>=', now()->subDays(30))
                    ->when($sentIds !== [], fn ($q) => $q->whereNotIn('id', $sentIds))
                    ->limit(25)
                    ->get();

                foreach ($ordenes as $orden) {
                    if ($this->dispatchOrderFollowup($setting, $orden, CrmFollowupLog::TYPE_BUDGET_REMINDER, $template)) {
                        $stats['budget_reminders']++;
                    } else {
                        $stats['errors']++;
                    }
                }
            }

            if ($setting->pickup_reminder_enabled) {
                $days = max(1, (int) ($setting->pickup_reminder_days ?: 3));
                $template = trim((string) ($setting->pickup_reminder_message ?: $defaults['pickup_reminder_message']));
                $sentIds = CrmFollowupLog::query()
                    ->where('empresa_id', $setting->empresa_id)
                    ->where('type', CrmFollowupLog::TYPE_PICKUP_REMINDER)
                    ->pluck('orden_id')
                    ->all();

                $ordenes = OrdenReparacion::withoutGlobalScopes()
                    ->with(['cliente', 'sucursal'])
                    ->where('empresa_id', $setting->empresa_id)
                    ->when($setting->sucursal_id !== null, fn ($q) => $q->where('sucursal_id', $setting->sucursal_id))
                    ->whereIn('estado_orden', ['listo_reparado', 'reparado'])
                    ->where('updated_at', '<=', now()->subDays($days))
                    ->where('updated_at', '>=', now()->subDays(45))
                    ->when($sentIds !== [], fn ($q) => $q->whereNotIn('id', $sentIds))
                    ->limit(25)
                    ->get();

                foreach ($ordenes as $orden) {
                    if ($this->dispatchOrderFollowup($setting, $orden, CrmFollowupLog::TYPE_PICKUP_REMINDER, $template)) {
                        $stats['pickup_reminders']++;
                    } else {
                        $stats['errors']++;
                    }
                }
            }

            if ($setting->csat_enabled) {
                $delayHours = max(1, (int) ($setting->csat_delay_hours ?: 24));
                $template = trim((string) ($setting->csat_message ?: $defaults['csat_message']));
                $sentIds = CrmFollowupLog::query()
                    ->where('empresa_id', $setting->empresa_id)
                    ->where('type', CrmFollowupLog::TYPE_CSAT_SURVEY)
                    ->pluck('orden_id')
                    ->all();

                $cutoff = now()->subHours($delayHours);
                $oldest = now()->subDays(14);

                $ordenes = OrdenReparacion::withoutGlobalScopes()
                    ->with(['cliente', 'sucursal'])
                    ->where('empresa_id', $setting->empresa_id)
                    ->when($setting->sucursal_id !== null, fn ($q) => $q->where('sucursal_id', $setting->sucursal_id))
                    ->whereIn('estado_orden', ['entregado_reparado', 'entregado_finalizado', 'entregado'])
                    ->where(function ($q) use ($cutoff, $oldest) {
                        $q->where(function ($sub) use ($cutoff, $oldest) {
                            $sub->whereNotNull('fecha_entrega')
                                ->where('fecha_entrega', '<=', $cutoff)
                                ->where('fecha_entrega', '>=', $oldest);
                        })->orWhere(function ($sub) use ($cutoff, $oldest) {
                            $sub->whereNull('fecha_entrega')
                                ->where('updated_at', '<=', $cutoff)
                                ->where('updated_at', '>=', $oldest);
                        });
                    })
                    ->when($sentIds !== [], fn ($q) => $q->whereNotIn('id', $sentIds))
                    ->limit(25)
                    ->get();

                foreach ($ordenes as $orden) {
                    if ($this->dispatchOrderFollowup($setting, $orden, CrmFollowupLog::TYPE_CSAT_SURVEY, $template)) {
                        $stats['csat_surveys']++;
                    } else {
                        $stats['errors']++;
                    }
                }
            }
        }

        return $stats;
    }

    /**
     * Resumen agregado de encuestas CSAT y seguimientos para la empresa.
     *
     * @return array<string, mixed>
     */
    public function getCsatSummary(int $empresaId): array
    {
        $conn = config('database.default') === 'sqlite' ? 'sqlite' : 'landlord';
        if (! Schema::connection($conn)->hasTable('crm_csat_responses')) {
            return [
                'total_responses' => 0,
                'average_rating' => 0,
                'distribution' => [5 => 0, 4 => 0, 3 => 0, 2 => 0, 1 => 0],
                'by_technician' => [],
                'by_branch' => [],
                'recent' => [],
                'followups_sent' => [
                    'budget_reminder' => 0,
                    'pickup_reminder' => 0,
                    'csat_survey' => 0,
                ],
            ];
        }

        $responses = CrmCsatResponse::query()
            ->where('empresa_id', $empresaId)
            ->orderByDesc('responded_at')
            ->orderByDesc('id')
            ->get();

        $total = $responses->count();
        $avg = $total > 0 ? round((float) $responses->avg('rating'), 2) : 0;

        $distribution = [5 => 0, 4 => 0, 3 => 0, 2 => 0, 1 => 0];
        foreach ($responses as $resp) {
            $r = max(1, min(5, (int) $resp->rating));
            $distribution[$r] = ($distribution[$r] ?? 0) + 1;
        }

        $techIds = $responses->pluck('tecnico_id')->filter()->unique()->values()->all();
        $techNames = $techIds !== []
            ? User::whereIn('id', $techIds)->pluck('name', 'id')->all()
            : [];

        $branchIds = $responses->pluck('sucursal_id')->filter()->unique()->values()->all();
        $branchNames = $branchIds !== []
            ? Sucursal::withoutGlobalScopes()->whereIn('id', $branchIds)->pluck('nombre', 'id')->all()
            : [];

        $ordenIds = $responses->take(10)->pluck('orden_id')->filter()->unique()->values()->all();
        $ordenCodes = $ordenIds !== [] && Schema::hasTable('ordenes_reparacion')
            ? OrdenReparacion::withoutGlobalScopes()->whereIn('id', $ordenIds)->pluck('numero_orden', 'id')->all()
            : [];

        $byTechnician = $responses
            ->filter(fn ($r) => $r->tecnico_id !== null)
            ->groupBy('tecnico_id')
            ->map(function ($group, $techId) use ($techNames) {
                return [
                    'tecnico_id' => (int) $techId,
                    'nombre' => $techNames[$techId] ?? ('Técnico #' . $techId),
                    'average' => round((float) $group->avg('rating'), 2),
                    'count' => $group->count(),
                ];
            })
            ->sortByDesc('average')
            ->values()
            ->all();

        $byBranch = $responses
            ->filter(fn ($r) => $r->sucursal_id !== null)
            ->groupBy('sucursal_id')
            ->map(function ($group, $branchId) use ($branchNames) {
                return [
                    'sucursal_id' => (int) $branchId,
                    'nombre' => $branchNames[$branchId] ?? ('Sucursal #' . $branchId),
                    'average' => round((float) $group->avg('rating'), 2),
                    'count' => $group->count(),
                ];
            })
            ->sortByDesc('average')
            ->values()
            ->all();

        $recent = $responses->take(10)->map(function (CrmCsatResponse $r) use ($techNames, $branchNames, $ordenCodes) {
            return [
                'id' => $r->id,
                'orden_id' => $r->orden_id,
                'numero_orden' => $ordenCodes[$r->orden_id] ?? ('#' . $r->orden_id),
                'tecnico_nombre' => $r->tecnico_id ? ($techNames[$r->tecnico_id] ?? null) : null,
                'sucursal_nombre' => $r->sucursal_id ? ($branchNames[$r->sucursal_id] ?? null) : null,
                'rating' => $r->rating,
                'comment' => $r->comment,
                'responded_at' => $r->responded_at?->toIso8601String(),
            ];
        })->values()->all();

        $followupCounts = [
            'budget_reminder' => 0,
            'pickup_reminder' => 0,
            'csat_survey' => 0,
        ];
        if (Schema::connection($conn)->hasTable('crm_followup_logs')) {
            $grouped = CrmFollowupLog::query()
                ->where('empresa_id', $empresaId)
                ->selectRaw('type, COUNT(*) as total')
                ->groupBy('type')
                ->pluck('total', 'type')
                ->all();
            foreach ($followupCounts as $k => $_) {
                $followupCounts[$k] = (int) ($grouped[$k] ?? 0);
            }
        }

        return [
            'total_responses' => $total,
            'average_rating' => $avg,
            'distribution' => $distribution,
            'by_technician' => $byTechnician,
            'by_branch' => $byBranch,
            'recent' => $recent,
            'followups_sent' => $followupCounts,
        ];
    }

    private function dispatchOrderFollowup(
        CrmBotSetting $setting,
        OrdenReparacion $orden,
        string $type,
        string $template,
    ): bool {
        $phone = trim((string) ($orden->cliente?->telefono ?: $orden->cliente_telefono ?: ''));
        if ($phone === '' || $template === '') {
            return false;
        }

        $empresa = Empresa::with('pais')->find($orden->empresa_id);
        $empresaNombre = $empresa?->nombre_comercial ?: ($empresa?->razon_social ?: config('app.name', 'FixSale'));
        $currency = $empresa?->pais?->simbolo_moneda ?: '$';
        $sucursalNombre = $orden->sucursal?->nombre ?: $empresaNombre;
        $clienteNombre = $orden->cliente?->nombre ?: ($orden->cliente_nombre ?: 'Cliente');
        $equipo = trim(($orden->tipo_dispositivo ?? '') . ' ' . ($orden->marca_nombre ?? '') . ' ' . ($orden->modelo_nombre ?? '')) ?: 'tu equipo';
        $monto = $currency . number_format((float) ($orden->costo_estimado ?? 0), 2);
        $trackingUrl = url("/reparacion/{$orden->empresa_id}/consultar/" . urlencode((string) $orden->numero_orden));

        $body = str_replace(
            ['{{nombre}}', '{{empresa}}', '{{sucursal}}', '{{orden}}', '{{equipo}}', '{{monto}}', '{{tracking_url}}'],
            [$clienteNombre, $empresaNombre, $sucursalNombre, (string) $orden->numero_orden, $equipo, $monto, $trackingUrl],
            $template
        );

        try {
            $result = $this->crmInbox->startOrSendToPhone(
                (int) $orden->empresa_id,
                $orden->sucursal_id ? (int) $orden->sucursal_id : $setting->sucursal_id,
                $phone,
                $body,
                null,
                [
                    'name' => $clienteNombre,
                    'is_bot' => true,
                    'bot_meta' => [
                        'bot_name' => $setting->bot_name,
                        'source' => 'followup_' . $type,
                        'action' => $type,
                        'orden_id' => $orden->id,
                    ],
                ]
            );

            $conversation = $result['conversation'];
            $message = $result['message'];

            if ($message->status === 'failed') {
                return false;
            }

            if ($type === CrmFollowupLog::TYPE_CSAT_SURVEY) {
                $conversation->update([
                    'bot_state' => 'awaiting_csat:' . $orden->id,
                    'bot_paused' => false,
                    'bot_paused_until' => null,
                ]);
            }

            CrmFollowupLog::create([
                'empresa_id' => $orden->empresa_id,
                'sucursal_id' => $orden->sucursal_id,
                'orden_id' => $orden->id,
                'conversation_id' => $conversation->id,
                'type' => $type,
                'sent_at' => now(),
                'metadata' => [
                    'numero_orden' => $orden->numero_orden,
                    'message_id' => $message->id,
                ],
            ]);

            return true;
        } catch (\Throwable $e) {
            Log::warning("CRMInbox follow-up ({$type}) error for orden #{$orden->id}: " . $e->getMessage());

            return false;
        }
    }
}
