<?php

namespace App\Services;

use App\Models\CashRegister;
use App\Models\Empleado;
use App\Models\Empresa;
use App\Models\Pais;
use App\Models\Sale;
use App\Models\SalesGoal;
use App\Models\Sucursal;
use App\Models\User;
use App\Models\WhatsAppTemplate;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class SalesGoalNotificationService
{
    public const TEMPLATE_GOAL_ASSIGNED = 'meta_ventas_establecida';

    public const TEMPLATE_SHIFT_PROGRESS = 'meta_ventas_corte';

    public const TEMPLATE_GOAL_ACHIEVED = 'meta_ventas_cumplida';

    private const MONTHS_ES = [
        1 => 'Enero',
        2 => 'Febrero',
        3 => 'Marzo',
        4 => 'Abril',
        5 => 'Mayo',
        6 => 'Junio',
        7 => 'Julio',
        8 => 'Agosto',
        9 => 'Septiembre',
        10 => 'Octubre',
        11 => 'Noviembre',
        12 => 'Diciembre',
    ];

    public function getCurrencySymbol(?Empresa $empresa): string
    {
        if ($empresa) {
            $pais = $empresa->relationLoaded('pais')
                ? $empresa->pais
                : ($empresa->pais_id ? Pais::find($empresa->pais_id) : null);

            if ($pais && ! empty($pais->simbolo_moneda)) {
                return (string) $pais->simbolo_moneda;
            }
        }

        return '$';
    }

    public function getCompanyName(?Empresa $empresa): string
    {
        return $empresa?->nombre_comercial ?: ($empresa?->razon_social ?: config('app.name', 'FixSale'));
    }

    public function calculateMonthlySales(
        int $empresaId,
        ?int $sucursalId,
        int $year,
        int $month,
        string $timezone
    ): float {
        $startOfMonthUtc = Carbon::createFromDate($year, $month, 1, $timezone)
            ->startOfMonth()
            ->setTimezone('UTC');
        $endOfMonthUtc = Carbon::createFromDate($year, $month, 1, $timezone)
            ->endOfMonth()
            ->setTimezone('UTC');

        return (float) Sale::withoutGlobalScopes()
            ->where('empresa_id', $empresaId)
            ->when($sucursalId, fn ($q) => $q->where('sucursal_id', $sucursalId))
            ->whereBetween('created_at', [$startOfMonthUtc, $endOfMonthUtc])
            ->whereNotIn('estado', ['anulada', 'cancelada'])
            ->sum('total');
    }

    /**
     * @return array{0: WhatsAppService, 1: Sucursal}|null
     */
    public function resolveWhatsAppService(int $empresaId, ?int $sucursalId): ?array
    {
        if ($sucursalId) {
            $sucursal = Sucursal::withoutGlobalScopes()
                ->with(['empresa.pais', 'paisTelefono'])
                ->find($sucursalId);

            if ($sucursal && (bool) $sucursal->whatsapp_active) {
                return [
                    WhatsAppService::forSucursal($sucursal)->setTimeout(5),
                    $sucursal,
                ];
            }
        }

        $fallback = Sucursal::withoutGlobalScopes()
            ->with(['empresa.pais', 'paisTelefono'])
            ->where('empresa_id', $empresaId)
            ->where('whatsapp_active', true)
            ->orderByRaw("CASE WHEN whatsapp_status = 'connected' THEN 0 ELSE 1 END")
            ->first();

        if ($fallback) {
            return [
                WhatsAppService::forSucursal($fallback)->setTimeout(5),
                $fallback,
            ];
        }

        return null;
    }

    public function hasActiveWhatsApp(?int $empresaId, ?int $sucursalId): bool
    {
        if (! $empresaId) {
            return false;
        }

        return $this->resolveWhatsAppService($empresaId, $sucursalId) !== null;
    }

    /**
     * @return array<int, array{name: string, phone: string}>
     */
    public function getActiveCollaborators(
        int $empresaId,
        ?int $sucursalId,
        string $defaultCountryCode = '+58'
    ): array {
        $recipients = [];

        $empleados = Empleado::withoutGlobalScopes()
            ->with(['user.paisTelefono'])
            ->where('empresa_id', $empresaId)
            ->where('estado', true)
            ->when($sucursalId, function ($q) use ($sucursalId) {
                $q->where(fn ($sub) => $sub->where('sucursal_id', $sucursalId)->orWhereNull('sucursal_id'));
            })
            ->get();

        foreach ($empleados as $empleado) {
            $linkedUser = $empleado->user;
            if ($linkedUser && (bool) ($linkedUser->whatsapp_opt_out ?? false)) {
                continue;
            }

            $rawPhone = $empleado->telefono ?: ($linkedUser?->telefono ?? '');
            if (empty($rawPhone)) {
                continue;
            }

            $countryCode = $linkedUser?->paisTelefono?->codigo_telefonico ?: $defaultCountryCode;
            $formatted = WhatsAppService::formatPhoneNumber((string) $rawPhone, $countryCode);
            if ($formatted === '' || strlen($formatted) < 10) {
                continue;
            }

            if (! isset($recipients[$formatted])) {
                $recipients[$formatted] = [
                    'name' => $empleado->nombre_completo ?: ($linkedUser?->name ?: 'Colaborador'),
                    'phone' => $formatted,
                ];
            }
        }

        $users = User::with('paisTelefono')
            ->where('empresa_id', $empresaId)
            ->where(fn ($q) => $q->where('status', 'activo')->orWhereNull('status'))
            ->when($sucursalId, function ($q) use ($sucursalId) {
                $q->where(fn ($sub) => $sub->where('sucursal_id', $sucursalId)->orWhereNull('sucursal_id'));
            })
            ->get();

        foreach ($users as $user) {
            if ((bool) ($user->whatsapp_opt_out ?? false)) {
                continue;
            }

            if (empty($user->telefono)) {
                continue;
            }

            $countryCode = $user->paisTelefono?->codigo_telefonico ?: $defaultCountryCode;
            $formatted = WhatsAppService::formatPhoneNumber((string) $user->telefono, $countryCode);
            if ($formatted === '' || strlen($formatted) < 10) {
                continue;
            }

            if (! isset($recipients[$formatted])) {
                $recipients[$formatted] = [
                    'name' => $user->name ?: ($user->username ?: 'Colaborador'),
                    'phone' => $formatted,
                ];
            }
        }

        return array_values($recipients);
    }

    public function countNotifiableCollaborators(?int $empresaId, ?int $sucursalId): int
    {
        if (! $empresaId) {
            return 0;
        }

        $countryCode = '+58';
        $resolved = $this->resolveWhatsAppService($empresaId, $sucursalId);
        if ($resolved) {
            $countryCode = $resolved[0]->getCountryCode();
        } else {
            $empresa = Empresa::withoutGlobalScopes()->with(['pais', 'paisTelefono'])->find($empresaId);
            $countryCode = $empresa?->paisTelefono?->codigo_telefonico
                ?: ($empresa?->pais?->codigo_telefonico ?: '+58');
        }

        return count($this->getActiveCollaborators($empresaId, $sucursalId, $countryCode));
    }

    /**
     * @return array{content: string, template_id: ?int}
     */
    public function renderMessage(
        int $empresaId,
        string $templateKey,
        string $defaultBody,
        array $variables
    ): array {
        $template = null;
        if (Schema::hasTable('whatsapp_templates')) {
            $template = WhatsAppTemplate::withoutGlobalScopes()
                ->where('empresa_id', $empresaId)
                ->where('activo', true)
                ->where(function ($q) use ($templateKey) {
                    $q->where('categoria', $templateKey)
                        ->orWhere('nombre', $templateKey);
                })
                ->first();
        }

        $content = $template ? (string) $template->contenido : $defaultBody;

        foreach ($variables as $key => $value) {
            $strVal = (string) $value;
            $content = str_replace(['{{'.$key.'}}', '{'.$key.'}'], $strVal, $content);
        }

        return [
            'content' => $content,
            'template_id' => $template?->id,
        ];
    }

    /**
     * @param  callable(array<string, string>): string  $defaultMessageBuilder
     * @return array{sent: int, failed: int, total: int, skipped: bool, reason: ?string, error: ?string, transport_failed: bool}
     */
    public function dispatchToCollaborators(
        WhatsAppService $whatsappService,
        int $empresaId,
        ?int $sucursalId,
        string $templateKey,
        callable $defaultMessageBuilder,
        array $baseVariables
    ): array {
        $collaborators = $this->getActiveCollaborators($empresaId, $sucursalId, $whatsappService->getCountryCode());
        $total = count($collaborators);

        if ($total === 0) {
            return [
                'sent' => 0,
                'failed' => 0,
                'total' => 0,
                'skipped' => true,
                'reason' => 'no_collaborators',
                'error' => null,
                'transport_failed' => false,
            ];
        }

        $sent = 0;
        $failed = 0;
        $lastError = null;
        $transportFailed = false;

        foreach ($collaborators as $collab) {
            $vars = array_merge($baseVariables, [
                'colaborador' => $collab['name'],
                'nombre' => $collab['name'],
                'cliente' => $collab['name'],
            ]);

            $defaultBody = $defaultMessageBuilder($vars);
            $rendered = $this->renderMessage($empresaId, $templateKey, $defaultBody, $vars);

            $res = $whatsappService->sendText(
                $collab['phone'],
                $rendered['content'],
                $vars,
                false,
                null,
                [
                    'recipient_name' => $collab['name'],
                    'template_id' => $rendered['template_id'],
                ]
            );

            $isOk = is_array($res) && (
                ($res['success'] ?? false)
                || ! empty($res['queued'])
                || ! empty($res['messageId'])
                || ! empty($res['jobId'])
            );

            if ($isOk) {
                $sent++;

                continue;
            }

            $failed++;
            $lastError = is_array($res) && ! empty($res['error'])
                ? (string) $res['error']
                : 'No se pudo enviar el mensaje de WhatsApp.';
            $code = is_array($res) ? (string) ($res['code'] ?? '') : '';

            $lowerErr = mb_strtolower($lastError);
            $isBillingBlocked = in_array($code, ['BILLING_BLOCKED', 'INSUFFICIENT_BALANCE', 'SUBSCRIPTION_EXPIRED'], true);
            $isServiceOffline = str_contains($lowerErr, 'fuera de línea')
                || str_contains($lowerErr, 'service_unavailable')
                || str_contains($lowerErr, 'no está encendido');

            if ($isBillingBlocked || $isServiceOffline) {
                $transportFailed = true;
                break;
            }
        }

        if ($sent === 0 && $failed > 0) {
            $transportFailed = true;
        }

        return [
            'sent' => $sent,
            'failed' => $failed,
            'total' => $total,
            'skipped' => false,
            'reason' => null,
            'error' => $lastError,
            'transport_failed' => $transportFailed,
        ];
    }

    /**
     * Notifica a cada colaborador cuando se establece o actualiza una meta mensual de ventas.
     */
    public function notifyGoalAssigned(
        SalesGoal $goal,
        ?float $actualSalesTotal = null,
        bool $isUpdate = false
    ): array {
        $target = (float) $goal->target_amount;
        if ($target <= 0 || ! $goal->empresa_id) {
            return [
                'sent' => 0,
                'failed' => 0,
                'total' => 0,
                'skipped' => true,
                'reason' => 'invalid_goal',
                'error' => null,
                'transport_failed' => false,
            ];
        }

        $empresa = Empresa::withoutGlobalScopes()->with('pais')->find($goal->empresa_id);
        $resolved = $this->resolveWhatsAppService($goal->empresa_id, $goal->sucursal_id);

        if (! $resolved) {
            Log::info("WhatsApp inactivo para empresa #{$goal->empresa_id} (sucursal #{$goal->sucursal_id}); omitiendo notificación de meta asignada.");

            return [
                'sent' => 0,
                'failed' => 0,
                'total' => 0,
                'skipped' => true,
                'reason' => 'whatsapp_inactive',
                'error' => null,
                'transport_failed' => false,
            ];
        }

        [$whatsappService, $activeSucursal] = $resolved;
        $targetSucursal = $goal->sucursal_id
            ? Sucursal::withoutGlobalScopes()->find($goal->sucursal_id)
            : null;

        $timezone = $empresa?->getTimezone() ?? config('app.timezone', 'America/Mexico_City');
        $year = (int) $goal->year;
        $month = (int) $goal->month;
        $daysInMonth = Carbon::createFromDate($year, $month, 1, $timezone)->daysInMonth;
        $actualSales = $actualSalesTotal !== null
            ? (float) $actualSalesTotal
            : $this->calculateMonthlySales($goal->empresa_id, $goal->sucursal_id, $year, $month, $timezone);

        $dailyTarget = $daysInMonth > 0 ? round($target / $daysInMonth, 2) : 0.0;
        $progressPct = round(($actualSales / $target) * 100, 1);

        $currency = $this->getCurrencySymbol($empresa);
        $companyName = $this->getCompanyName($empresa);
        $branchName = $targetSucursal?->nombre ?? 'Todas las sucursales';
        $monthName = self::MONTHS_ES[$month] ?? (string) $month;
        $actionLabel = $isUpdate ? 'actualizado' : 'establecido';
        $notesLine = ! empty($goal->notes) ? "\n📝 *Notas:* {$goal->notes}" : '';

        $baseVariables = [
            'empresa' => $companyName,
            'sucursal' => $branchName,
            'mes' => $monthName,
            'anio' => (string) $year,
            'accion' => $actionLabel,
            'moneda' => $currency,
            'meta' => $currency.number_format($target, 2),
            'objetivo_diario' => $currency.number_format($dailyTarget, 2),
            'ventas_actuales' => $currency.number_format($actualSales, 2),
            'porcentaje' => number_format($progressPct, 1).'%',
            'notas' => (string) ($goal->notes ?? ''),
            'instancia_sucursal' => $activeSucursal->nombre,
        ];

        return $this->dispatchToCollaborators(
            $whatsappService,
            $goal->empresa_id,
            $goal->sucursal_id,
            self::TEMPLATE_GOAL_ASSIGNED,
            static function (array $vars) use ($notesLine): string {
                return "🎯 *META DE VENTAS MENSUAL*\n\n"
                    ."Hola *{$vars['colaborador']}*, te informamos que en *{$vars['empresa']}* ({$vars['sucursal']}) se ha *{$vars['accion']}* la meta de ventas para *{$vars['mes']} {$vars['anio']}*.\n\n"
                    ."💰 *Meta mensual:* {$vars['meta']}\n"
                    ."📅 *Objetivo diario promedio:* {$vars['objetivo_diario']}\n"
                    ."📊 *Ventas acumuladas:* {$vars['ventas_actuales']} ({$vars['porcentaje']})"
                    .$notesLine."\n\n"
                    ."¡Contamos con tu esfuerzo y compromiso para alcanzarla juntos! 💪";
            },
            $baseVariables
        );
    }

    /**
     * Notifica a cada colaborador el porcentaje de avance mensual al realizar un corte / cierre de turno.
     */
    public function notifyShiftClosedProgress(CashRegister $register, ?array $financialSummary = null): array
    {
        if (! $register->empresa_id) {
            return [
                'sent' => 0,
                'failed' => 0,
                'total' => 0,
                'skipped' => true,
                'reason' => 'missing_company',
                'error' => null,
                'transport_failed' => false,
            ];
        }

        $empresa = Empresa::withoutGlobalScopes()->with('pais')->find($register->empresa_id);
        $timezone = $empresa?->getTimezone() ?? config('app.timezone', 'America/Mexico_City');
        $closedAt = ($register->closed_at ? Carbon::parse($register->closed_at) : Carbon::now())
            ->setTimezone($timezone);

        $year = (int) $closedAt->format('Y');
        $month = (int) $closedAt->format('n');

        $goal = null;
        if ($register->sucursal_id) {
            $goal = SalesGoal::withoutGlobalScopes()
                ->where('empresa_id', $register->empresa_id)
                ->where('sucursal_id', $register->sucursal_id)
                ->where('year', $year)
                ->where('month', $month)
                ->where('target_amount', '>', 0)
                ->first();
        }

        if (! $goal) {
            $goal = SalesGoal::withoutGlobalScopes()
                ->where('empresa_id', $register->empresa_id)
                ->whereNull('sucursal_id')
                ->where('year', $year)
                ->where('month', $month)
                ->where('target_amount', '>', 0)
                ->first();
        }

        if (! $goal) {
            return [
                'sent' => 0,
                'failed' => 0,
                'total' => 0,
                'skipped' => true,
                'reason' => 'no_goal',
                'error' => null,
                'transport_failed' => false,
            ];
        }

        $resolved = $this->resolveWhatsAppService(
            $register->empresa_id,
            $goal->sucursal_id ?? $register->sucursal_id
        );

        if (! $resolved) {
            return [
                'sent' => 0,
                'failed' => 0,
                'total' => 0,
                'skipped' => true,
                'reason' => 'whatsapp_inactive',
                'error' => null,
                'transport_failed' => false,
            ];
        }

        [$whatsappService] = $resolved;
        $target = (float) $goal->target_amount;
        $actualSales = $this->calculateMonthlySales(
            $register->empresa_id,
            $goal->sucursal_id,
            $year,
            $month,
            $timezone
        );

        $progressPct = $target > 0 ? round(($actualSales / $target) * 100, 1) : 0.0;
        $remaining = max(0.0, $target - $actualSales);

        $shiftSales = (float) Sale::withoutGlobalScopes()
            ->where('cash_register_id', $register->id)
            ->whereNotIn('estado', ['anulada', 'cancelada'])
            ->sum('total');

        if ($shiftSales <= 0 && is_array($financialSummary) && isset($financialSummary['total_turn_sales'])) {
            $shiftSales = (float) $financialSummary['total_turn_sales'];
        }

        $currency = $this->getCurrencySymbol($empresa);
        $companyName = $this->getCompanyName($empresa);
        $branchObj = ($goal->sucursal_id ?? $register->sucursal_id)
            ? Sucursal::withoutGlobalScopes()->find($goal->sucursal_id ?? $register->sucursal_id)
            : null;
        $branchName = $goal->sucursal_id
            ? ($branchObj?->nombre ?? 'Sucursal')
            : 'Todas las sucursales';
        $monthName = self::MONTHS_ES[$month] ?? (string) $month;
        $statusLine = $progressPct >= 100
            ? '🏆 *Estado:* ¡Meta mensual cumplida!'
            : "⏳ *Restante para la meta:* {$currency}".number_format($remaining, 2);

        $baseVariables = [
            'empresa' => $companyName,
            'sucursal' => $branchName,
            'mes' => $monthName,
            'anio' => (string) $year,
            'moneda' => $currency,
            'ventas_turno' => $currency.number_format($shiftSales, 2),
            'ventas_actuales' => $currency.number_format($actualSales, 2),
            'meta' => $currency.number_format($target, 2),
            'porcentaje' => number_format($progressPct, 1).'%',
            'restante' => $currency.number_format($remaining, 2),
            'corte_hora' => $closedAt->format('d/m/Y h:i A'),
        ];

        return $this->dispatchToCollaborators(
            $whatsappService,
            $register->empresa_id,
            $goal->sucursal_id,
            self::TEMPLATE_SHIFT_PROGRESS,
            static function (array $vars) use ($statusLine): string {
                return "📊 *CORTE DE CAJA — AVANCE DE META MENSUAL*\n\n"
                    ."Hola *{$vars['colaborador']}*, se realizó el cierre de turno en *{$vars['empresa']}* ({$vars['sucursal']}).\n\n"
                    ."📅 *Período:* {$vars['mes']} {$vars['anio']}\n"
                    ."🧾 *Ventas del turno:* {$vars['ventas_turno']}\n"
                    ."💵 *Acumulado del mes:* {$vars['ventas_actuales']}\n"
                    ."🎯 *Meta mensual:* {$vars['meta']}\n"
                    ."📈 *Avance:* *{$vars['porcentaje']}*\n"
                    .$statusLine."\n\n"
                    ."¡Gracias por tu trabajo en este turno!";
            },
            $baseVariables
        );
    }

    /**
     * Verifica si una venta recién registrada hizo cumplir alguna meta mensual y notifica una sola vez.
     */
    public function checkAndNotifyGoalAchievedForSale(Sale $sale): array
    {
        if (
            (float) $sale->total <= 0
            || in_array($sale->estado, ['anulada', 'cancelada'], true)
            || ! $sale->empresa_id
        ) {
            return [];
        }

        $referenceDate = $sale->created_at ? Carbon::parse($sale->created_at) : Carbon::now();

        return $this->checkAndNotifyGoalAchieved(
            $sale->empresa_id,
            $sale->sucursal_id,
            $referenceDate
        );
    }

    /**
     * Verifica metas mensuales vigentes no notificadas cuyo monto acumulado alcanzó >= 100%.
     *
     * @return array<int, array<string, mixed>>
     */
    public function checkAndNotifyGoalAchieved(
        ?int $empresaId,
        ?int $sucursalId,
        ?Carbon $referenceDate = null
    ): array {
        if (! $empresaId) {
            return [];
        }

        $empresa = Empresa::withoutGlobalScopes()->with('pais')->find($empresaId);
        $timezone = $empresa?->getTimezone() ?? config('app.timezone', 'America/Mexico_City');
        $ref = ($referenceDate ? $referenceDate->copy() : Carbon::now())->setTimezone($timezone);
        $year = (int) $ref->format('Y');
        $month = (int) $ref->format('n');

        $hasColumn = Schema::hasColumn('sales_goals', 'achieved_notified_at');

        $goals = SalesGoal::withoutGlobalScopes()
            ->where('empresa_id', $empresaId)
            ->where('year', $year)
            ->where('month', $month)
            ->where('target_amount', '>', 0)
            ->when($hasColumn, fn ($q) => $q->whereNull('achieved_notified_at'))
            ->when($sucursalId, function ($q) use ($sucursalId) {
                $q->where(fn ($sub) => $sub->where('sucursal_id', $sucursalId)->orWhereNull('sucursal_id'));
            }, function ($q) {
                $q->whereNull('sucursal_id');
            })
            ->get();

        if ($goals->isEmpty()) {
            return [];
        }

        $results = [];
        $currency = $this->getCurrencySymbol($empresa);
        $companyName = $this->getCompanyName($empresa);
        $monthName = self::MONTHS_ES[$month] ?? (string) $month;

        foreach ($goals as $goal) {
            $target = (float) $goal->target_amount;
            $actualSales = $this->calculateMonthlySales(
                $empresaId,
                $goal->sucursal_id,
                $year,
                $month,
                $timezone
            );

            if ($actualSales < $target) {
                continue;
            }

            $resolved = $this->resolveWhatsAppService($empresaId, $goal->sucursal_id ?? $sucursalId);
            if (! $resolved) {
                continue;
            }

            if ($hasColumn) {
                $claimed = SalesGoal::withoutGlobalScopes()
                    ->where('id', $goal->id)
                    ->whereNull('achieved_notified_at')
                    ->update(['achieved_notified_at' => now()]) === 1;
            } else {
                $claimed = Cache::add("sales_goal_achieved_notified_{$goal->id}", true, now()->addDays(45));
            }

            if (! $claimed) {
                continue;
            }

            [$whatsappService] = $resolved;
            $branchName = $goal->sucursal_id
                ? (Sucursal::withoutGlobalScopes()->find($goal->sucursal_id)?->nombre ?? 'Sucursal')
                : 'Todas las sucursales';
            $progressPct = round(($actualSales / $target) * 100, 1);

            $baseVariables = [
                'empresa' => $companyName,
                'sucursal' => $branchName,
                'mes' => $monthName,
                'anio' => (string) $year,
                'moneda' => $currency,
                'ventas_actuales' => $currency.number_format($actualSales, 2),
                'meta' => $currency.number_format($target, 2),
                'porcentaje' => number_format($progressPct, 1).'%',
            ];

            $res = $this->dispatchToCollaborators(
                $whatsappService,
                $empresaId,
                $goal->sucursal_id,
                self::TEMPLATE_GOAL_ACHIEVED,
                static function (array $vars): string {
                    return "🏆 *¡META DE VENTAS CUMPLIDA!*\n\n"
                        ."¡Felicidades *{$vars['colaborador']}*! 🎉\n"
                        ."En *{$vars['empresa']}* ({$vars['sucursal']}) hemos alcanzado la meta de ventas de *{$vars['mes']} {$vars['anio']}*.\n\n"
                        ."🎯 *Meta mensual:* {$vars['meta']}\n"
                        ."💰 *Ventas acumuladas:* {$vars['ventas_actuales']} ({$vars['porcentaje']})\n\n"
                        ."¡Excelente trabajo en equipo! 🙌";
                },
                $baseVariables
            );

            if ($hasColumn && $res['sent'] === 0 && ! empty($res['transport_failed'])) {
                SalesGoal::withoutGlobalScopes()
                    ->where('id', $goal->id)
                    ->update(['achieved_notified_at' => null]);
            }

            $results[$goal->id] = $res;
        }

        return $results;
    }
}
