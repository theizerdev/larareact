<?php

namespace App\Services\CrmInbox\Bot;

use App\Models\Cliente;
use App\Models\CrmInbox\CrmBotRule;
use App\Models\CrmInbox\CrmBotSetting;
use App\Models\CrmInbox\CrmConversation;
use App\Models\Empresa;
use App\Models\OrdenReparacion;
use App\Models\Producto;
use App\Models\Servicio;
use App\Models\Sucursal;
use App\Services\CrmInbox\Bot\Contracts\BotEngineInterface;
use Carbon\Carbon;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class RuleBasedBotEngine implements BotEngineInterface
{
    public function evaluate(
        CrmConversation $conversation,
        string $incomingText,
        CrmBotSetting $setting,
        bool $isSimulation = false,
    ): ?array {
        $rawText = trim($incomingText);
        if ($rawText === '') {
            return null;
        }

        $normalized = $this->normalizeText($rawText);
        $menuOptions = $this->resolveMenuOptions($setting);

        // 0. Aprobación o rechazo de presupuesto en orden confirmacion_presupuesto (máxima prioridad, 24/7)
        $budgetDecision = $this->detectBudgetDecision($normalized, $rawText);
        if ($budgetDecision !== null) {
            $budgetResult = $this->buildBudgetDecision($conversation, $setting, $budgetDecision);
            if ($budgetResult !== null) {
                return $budgetResult;
            }
        }

        // 0b. Respuesta a encuesta de satisfacción post-entrega (CSAT 1..5 ⭐)
        if (is_string($conversation->bot_state) && str_starts_with($conversation->bot_state, 'awaiting_csat:')) {
            $csatResult = $this->buildCsatDecision($conversation, $setting, $rawText);
            if ($csatResult !== null) {
                return $csatResult;
            }
        }

        // 1. Detectar solicitud explícita de reparación incluso fuera de horario
        $explicitOrderCode = $this->extractOrderCode($rawText);
        $isMenuRepairOption = $this->matchesMenuAction($normalized, $menuOptions, 'repair_status');

        if ($setting->off_hours_enabled && ! $this->isWithinWorkingHours($conversation, $setting)) {
            if (! $explicitOrderCode && ! $isMenuRepairOption && $conversation->bot_state !== 'awaiting_order_number') {
                return $this->makeDecision(
                    reply: $this->interpolate($setting->off_hours_message ?: CrmBotSetting::defaultsForEmpresa($conversation->empresa_id)['off_hours_message'], $conversation, $setting),
                    source: 'off_hours',
                    action: 'off_hours',
                );
            }
        }

        // 2. Estado conversacional multi-paso activo
        if ($conversation->bot_state === 'awaiting_order_number') {
            if (in_array($normalized, ['cancelar', 'salir', 'menu'], true)) {
                return $this->buildWelcomeDecision($conversation, $setting, $menuOptions);
            }

            return $this->buildRepairStatusDecision($conversation, $setting, $rawText, 'state_order_lookup');
        }

        if ($conversation->bot_state === 'awaiting_catalog_query') {
            if (in_array($normalized, ['cancelar', 'salir', 'menu'], true)) {
                return $this->buildWelcomeDecision($conversation, $setting, $menuOptions);
            }

            return $this->buildCatalogDecision($conversation, $setting, $rawText, 'state_catalog_search');
        }

        if ($conversation->bot_state === 'awaiting_lead_device') {
            if (in_array($normalized, ['cancelar', 'salir', 'menu'], true)) {
                return $this->buildWelcomeDecision($conversation, $setting, $menuOptions);
            }

            return $this->makeDecision(
                reply: "Perfecto 👍. Anoté el equipo: *{$rawText}*.\n\nAhora descríbeme brevemente la *falla o servicio* que necesitas (ej. _pantalla quebrada_, _no carga_, _cambio de batería_):",
                source: 'state_lead_device',
                action: 'lead_capture',
                nextState: 'awaiting_lead_issue',
                contactCustomFieldsMerge: ['cotizacion_dispositivo' => $rawText],
            );
        }

        if ($conversation->bot_state === 'awaiting_lead_issue') {
            if (in_array($normalized, ['cancelar', 'salir', 'menu'], true)) {
                return $this->buildWelcomeDecision($conversation, $setting, $menuOptions);
            }

            return $this->finishLeadCaptureDecision($conversation, $setting, $rawText);
        }

        // 3. Código de orden detectado directamente en cualquier mensaje
        if ($explicitOrderCode !== null) {
            return $this->buildRepairStatusDecision($conversation, $setting, $explicitOrderCode, 'order_code_detected');
        }

        // 4. Opción numérica del menú configurado
        foreach ($menuOptions as $opt) {
            $key = $this->normalizeText((string) ($opt['key'] ?? ''));
            if ($key !== '' && $normalized === $key) {
                return $this->executeAction(
                    actionType: (string) ($opt['action_type'] ?? 'reply'),
                    customText: (string) ($opt['response_text'] ?? ''),
                    conversation: $conversation,
                    setting: $setting,
                    source: 'menu_' . $key,
                );
            }
        }

        // 5. Reglas por palabras clave configuradas en crm_bot_rules
        $rules = CrmBotRule::query()
            ->where('empresa_id', $conversation->empresa_id)
            ->where('is_active', true)
            ->when($conversation->sucursal_id !== null, function ($q) use ($conversation) {
                $q->where(fn ($sub) => $sub->whereNull('sucursal_id')->orWhere('sucursal_id', $conversation->sucursal_id));
            })
            ->orderBy('priority')
            ->orderBy('id')
            ->get();

        foreach ($rules as $rule) {
            if ($this->ruleMatches($normalized, $rawText, $rule)) {
                $decision = $this->executeAction(
                    actionType: (string) $rule->action_type,
                    customText: (string) ($rule->response_text ?? ''),
                    conversation: $conversation,
                    setting: $setting,
                    source: 'rule',
                    ruleId: $rule->id,
                    assignTagId: $rule->assign_tag_id,
                    assignUserId: $rule->assign_user_id,
                    rawQuery: $rawText,
                );
                if ($decision !== null) {
                    return $decision;
                }
            }
        }

        // 6. Detección natural de intención de cotización si no coincidió ninguna regla personalizada
        if ($this->isLeadCaptureIntent($normalized)) {
            return $this->startLeadCaptureDecision($source = 'intent_lead_capture');
        }

        // 7. Bienvenida + menú (saludos explícitos o primera interacción / cooldown vencido)
        $isGreeting = $this->isGreetingOrMenuCommand($normalized);
        $welcomeExpired = $conversation->bot_welcome_sent_at === null
            || $conversation->bot_welcome_sent_at->diffInHours(now()) >= max(1, (int) $setting->welcome_cooldown_hours);

        if ($isGreeting || ($welcomeExpired && ! $isSimulation)) {
            return $this->buildWelcomeDecision($conversation, $setting, $menuOptions);
        }

        // 7. Aclaración única y derivación si el siguiente mensaje tampoco coincide
        if ($setting->fallback_enabled) {
            if ((int) ($conversation->bot_fallback_count ?? 0) > 0) {
                return $this->executeAction(
                    actionType: 'handoff_human',
                    customText: '',
                    conversation: $conversation,
                    setting: $setting,
                    source: 'fallback_escalation',
                );
            }

            $fallbackMessage = trim((string) $setting->fallback_message) !== ''
                ? (string) $setting->fallback_message
                : CrmBotSetting::defaultsForEmpresa($conversation->empresa_id)['fallback_message'];

            return $this->makeDecision(
                reply: $this->interpolate($fallbackMessage, $conversation, $setting),
                source: 'fallback',
                action: 'fallback',
            );
        }

        return null;
    }

    /**
     * @param  array<int, array<string, mixed>>  $menuOptions
     */
    private function buildWelcomeDecision(
        CrmConversation $conversation,
        CrmBotSetting $setting,
        array $menuOptions,
    ): array {
        $header = trim((string) ($setting->welcome_message ?: CrmBotSetting::defaultsForEmpresa($conversation->empresa_id)['welcome_message']));
        $lines = [$this->interpolate($header, $conversation, $setting)];

        if ($menuOptions !== []) {
            $lines[] = '';
            foreach ($menuOptions as $opt) {
                $key = (string) ($opt['key'] ?? '');
                $label = (string) ($opt['label'] ?? '');
                if ($key !== '' && $label !== '') {
                    $lines[] = "*{$key}*. {$label}";
                }
            }
        }

        return $this->makeDecision(
            reply: implode("\n", $lines),
            source: 'welcome',
            action: 'welcome',
            markWelcomeSent: true,
        );
    }

    private function executeAction(
        string $actionType,
        string $customText,
        CrmConversation $conversation,
        CrmBotSetting $setting,
        string $source,
        ?int $ruleId = null,
        ?int $assignTagId = null,
        ?int $assignUserId = null,
        ?string $rawQuery = null,
    ): ?array {
        return match ($actionType) {
            'repair_status' => $this->buildRepairStatusDecision($conversation, $setting, null, $source, $ruleId, $assignTagId, $assignUserId),
            'catalog_search' => $this->buildCatalogDecision($conversation, $setting, $rawQuery && $source === 'rule' ? $rawQuery : null, $source, $ruleId, $assignTagId, $assignUserId),
            'branch_info' => $this->buildBranchInfoDecision($conversation, $setting, $source, $ruleId, $assignTagId, $assignUserId),
            'lead_capture' => $this->startLeadCaptureDecision($source, $ruleId, $assignTagId, $assignUserId),
            'handoff_human' => $this->buildHandoffDecision($conversation, $setting, $customText, $source, $ruleId, $assignTagId, $assignUserId),
            default => $customText !== ''
                ? $this->makeDecision(
                    reply: $this->interpolate($customText, $conversation, $setting),
                    source: $source,
                    ruleId: $ruleId,
                    action: 'reply',
                    assignTagId: $assignTagId,
                    assignUserId: $assignUserId,
                )
                : null,
        };
    }

    private function buildRepairStatusDecision(
        CrmConversation $conversation,
        CrmBotSetting $setting,
        ?string $orderInput,
        string $source,
        ?int $ruleId = null,
        ?int $assignTagId = null,
        ?int $assignUserId = null,
    ): array {
        $empresaId = $conversation->empresa_id;
        $contact = $conversation->contact;
        $phoneDigits = preg_replace('/\D/', '', (string) ($contact?->phone ?? '')) ?: '';
        $lastDigits = strlen($phoneDigits) > 10 ? substr($phoneDigits, -10) : $phoneDigits;

        $ordenes = collect();

        if ($orderInput !== null && trim($orderInput) !== '') {
            $cleanCode = strtoupper(preg_replace('/\s+/', '', trim($orderInput)) ?: '');
            $ordenes = OrdenReparacion::withoutGlobalScopes()
                ->where('empresa_id', $empresaId)
                ->where(function ($q) use ($cleanCode, $orderInput) {
                    $q->where('numero_orden', 'like', "%{$cleanCode}%")
                        ->orWhere('numero_orden', 'like', '%' . trim($orderInput) . '%');
                })
                ->orderByDesc('id')
                ->limit(3)
                ->get();
        }

        if ($ordenes->isEmpty() && strlen($lastDigits) >= 7) {
            $cliente = Cliente::withoutGlobalScopes()
                ->where('empresa_id', $empresaId)
                ->where(function ($q) use ($lastDigits, $phoneDigits) {
                    $q->where('telefono', 'like', "%{$lastDigits}%")
                        ->orWhere('telefono', 'like', "%{$phoneDigits}%");
                })
                ->first();

            $ordenes = OrdenReparacion::withoutGlobalScopes()
                ->where('empresa_id', $empresaId)
                ->where(function ($q) use ($cliente, $lastDigits, $phoneDigits) {
                    if ($cliente) {
                        $q->where('cliente_id', $cliente->id)
                            ->orWhere('cliente_telefono', 'like', "%{$lastDigits}%");
                    } else {
                        $q->where('cliente_telefono', 'like', "%{$lastDigits}%")
                            ->orWhere('cliente_telefono', 'like', "%{$phoneDigits}%");
                    }
                })
                ->orderByDesc('id')
                ->limit(3)
                ->get();
        }

        if ($ordenes->isEmpty()) {
            if ($orderInput !== null && $conversation->bot_state === 'awaiting_order_number') {
                return $this->makeDecision(
                    reply: "No encontré ninguna orden con el código *{$orderInput}* 🔍.\nVerifica el número en tu ticket o escribe *4* para hablar con un asesor.",
                    source: $source,
                    ruleId: $ruleId,
                    action: 'repair_status',
                    nextState: null,
                    assignTagId: $assignTagId,
                    assignUserId: $assignUserId,
                );
            }

            return $this->makeDecision(
                reply: "No encontré órdenes asociadas a este número 📱.\nPor favor indícame tu *número de orden* (ejemplo: `ORD-2026-0042`) o escribe *menu* para volver.",
                source: $source,
                ruleId: $ruleId,
                action: 'repair_status',
                nextState: 'awaiting_order_number',
                assignTagId: $assignTagId,
                assignUserId: $assignUserId,
            );
        }

        $estados = OrdenReparacion::getEstados();
        $currency = $this->resolveCurrencySymbol($empresaId);
        $lines = ["🔧 *Estado de tus reparaciones:*", ''];

        foreach ($ordenes as $orden) {
            $estadoLabel = $estados[$orden->estado_orden]['title'] ?? $orden->estado_orden;
            $equipo = trim(($orden->tipo_dispositivo ?? '') . ' ' . ($orden->marca_nombre ?? '') . ' ' . ($orden->modelo_nombre ?? ''));
            $saldo = (float) ($orden->saldo_restante ?? 0);
            $trackingUrl = url("/reparacion/{$orden->empresa_id}/consultar/" . urlencode((string) $orden->numero_orden));

            $lines[] = "• *#{$orden->numero_orden}* — " . ($equipo ?: 'Equipo');
            $lines[] = "  Estado: *{$estadoLabel}*";
            if ($saldo > 0) {
                $lines[] = "  Saldo pendiente: {$currency}" . number_format($saldo, 2);
            }
            $lines[] = "  Seguimiento: {$trackingUrl}";
            $lines[] = '';
        }

        $lines[] = 'Si necesitas más detalles, escribe *4* para hablar con un técnico/asesor.';

        return $this->makeDecision(
            reply: trim(implode("\n", $lines)),
            source: $source,
            ruleId: $ruleId,
            action: 'repair_status',
            nextState: null,
            assignTagId: $assignTagId,
            assignUserId: $assignUserId,
        );
    }

    private function buildCatalogDecision(
        CrmConversation $conversation,
        CrmBotSetting $setting,
        ?string $queryText,
        string $source,
        ?int $ruleId = null,
        ?int $assignTagId = null,
        ?int $assignUserId = null,
    ): array {
        $cleanQuery = trim((string) $queryText);
        // Si vino desde una palabra genérica (precio, catalogo) o desde opción 2 sin término específico, pedir qué busca
        $genericTerms = ['precio', 'precios', 'catalogo', 'servicio', 'servicios', 'producto', 'productos', 'repuesto', 'repuestos', 'cotizacion'];
        $normQuery = $this->normalizeText($cleanQuery);

        if ($cleanQuery === '' || in_array($normQuery, $genericTerms, true)) {
            return $this->makeDecision(
                reply: "🛍️ *Consulta de Catálogo y Precios*\nEscribe el nombre del *servicio, producto o modelo* que buscas (ejemplo: _pantalla iPhone 13_, _batería_, _mantenimiento_):",
                source: $source,
                ruleId: $ruleId,
                action: 'catalog_search',
                nextState: 'awaiting_catalog_query',
                assignTagId: $assignTagId,
                assignUserId: $assignUserId,
            );
        }

        $empresaId = $conversation->empresa_id;
        $currency = $this->resolveCurrencySymbol($empresaId);
        $items = [];

        try {
            if (Schema::hasTable('servicios')) {
                $servicios = Servicio::withoutGlobalScopes()
                    ->where('empresa_id', $empresaId)
                    ->where('estado', true)
                    ->where(function ($q) use ($cleanQuery) {
                        $q->where('nombre', 'like', "%{$cleanQuery}%")
                            ->orWhere('descripcion', 'like', "%{$cleanQuery}%");
                    })
                    ->limit(4)
                    ->get();

                foreach ($servicios as $serv) {
                    $items[] = "• 🔧 *{$serv->nombre}* — {$currency}" . number_format((float) $serv->precio, 2);
                }
            }
        } catch (\Throwable) {
            // tabla no disponible en entorno aislado
        }

        try {
            if (Schema::hasTable('productos')) {
                $productos = Producto::withoutGlobalScopes()
                    ->where('empresa_id', $empresaId)
                    ->where('estado', true)
                    ->where(function ($q) use ($cleanQuery) {
                        $q->where('nombre_variante', 'like', "%{$cleanQuery}%")
                            ->orWhere('sku', 'like', "%{$cleanQuery}%");
                    })
                    ->where(function ($q) {
                        $q->where('usa_inventario', false)->orWhere('stock', '>', 0);
                    })
                    ->limit(4)
                    ->get();

                foreach ($productos as $prod) {
                    $nombre = $prod->nombre_variante ?: $prod->sku;
                    $stockTxt = $prod->usa_inventario ? (' (Disp: ' . (int) $prod->stock . ')') : '';
                    $items[] = "• 📦 *{$nombre}* — {$currency}" . number_format((float) $prod->precio_venta, 2) . $stockTxt;
                }
            }
        } catch (\Throwable) {
            // tabla no disponible en entorno aislado
        }

        if ($items === []) {
            return $this->makeDecision(
                reply: "No encontré coincidencias exactas para *\"{$cleanQuery}\"* 🔍.\nEscribe *4* para que un asesor te cotice manualmente o *menu* para volver.",
                source: $source,
                ruleId: $ruleId,
                action: 'catalog_search',
                nextState: null,
                assignTagId: $assignTagId,
                assignUserId: $assignUserId,
            );
        }

        $body = "✨ *Resultados para \"{$cleanQuery}\":*\n\n"
            . implode("\n", array_slice($items, 0, 6))
            . "\n\nSi deseas agendar o confirmar disponibilidad, escribe *4* para hablar con un asesor.";

        return $this->makeDecision(
            reply: $body,
            source: $source,
            ruleId: $ruleId,
            action: 'catalog_search',
            nextState: null,
            assignTagId: $assignTagId,
            assignUserId: $assignUserId,
        );
    }

    private function buildBranchInfoDecision(
        CrmConversation $conversation,
        CrmBotSetting $setting,
        string $source,
        ?int $ruleId = null,
        ?int $assignTagId = null,
        ?int $assignUserId = null,
    ): array {
        $sucursal = $conversation->sucursal_id
            ? Sucursal::withoutGlobalScopes()->find($conversation->sucursal_id)
            : Sucursal::withoutGlobalScopes()->where('empresa_id', $conversation->empresa_id)->first();

        $empresa = Empresa::find($conversation->empresa_id);
        $nombre = $sucursal?->nombre ?: ($empresa?->nombre_comercial ?: $empresa?->razon_social ?: 'Nuestra sucursal');
        $direccion = $sucursal?->direccion ?: ($empresa?->direccion ?: 'Consultar con asesor');
        $telefono = $sucursal?->telefono ?: ($empresa?->telefono ?: '');
        $horario = "{$setting->working_hours_start} a {$setting->working_hours_end}";

        $lines = [
            "📍 *{$nombre}*",
            "• Dirección: {$direccion}",
            "• Horario: {$horario}",
        ];
        if ($telefono !== '') {
            $lines[] = "• Teléfono: {$telefono}";
        }
        $lines[] = '';
        $lines[] = 'Escribe *menu* para ver otras opciones o *4* para hablar con un asesor.';

        return $this->makeDecision(
            reply: implode("\n", $lines),
            source: $source,
            ruleId: $ruleId,
            action: 'branch_info',
            assignTagId: $assignTagId,
            assignUserId: $assignUserId,
        );
    }

    private function buildHandoffDecision(
        CrmConversation $conversation,
        CrmBotSetting $setting,
        string $customText,
        string $source,
        ?int $ruleId = null,
        ?int $assignTagId = null,
        ?int $assignUserId = null,
    ): array {
        $msg = trim($customText) !== ''
            ? $customText
            : ($setting->handoff_message ?: CrmBotSetting::defaultsForEmpresa($conversation->empresa_id)['handoff_message']);

        return $this->makeDecision(
            reply: $this->interpolate($msg, $conversation, $setting),
            source: $source,
            ruleId: $ruleId,
            action: 'handoff_human',
            nextState: null,
            pauseBot: true,
            assignTagId: $assignTagId,
            assignTagName: $assignTagId ? null : 'Atención Humana',
            assignUserId: $assignUserId,
            internalNote: $source === 'fallback_escalation'
                ? '🤖 El bot derivó la consulta tras no poder identificarla después de una aclaración.'
                : '🤖 El cliente solicitó hablar con un asesor. El bot quedó pausado automáticamente.',
        );
    }

    /**
     * @return array{decision: 'aprobar'|'rechazar', order_code: ?string, motivo: ?string}|null
     */
    private function detectBudgetDecision(string $normalized, string $rawText): ?array
    {
        $orderCode = $this->extractOrderCode($rawText);

        $approveKeywords = [
            'aprobar', 'apruebo', 'aprobar presupuesto', 'si apruebo',
            'acepto', 'acepto presupuesto', 'confirmo presupuesto',
            'autorizo', 'autorizo reparacion', 'autorizo la reparacion',
        ];
        foreach ($approveKeywords as $kw) {
            if ($normalized === $kw || str_starts_with($normalized, $kw . ' ')) {
                return [
                    'decision' => 'aprobar',
                    'order_code' => $orderCode,
                    'motivo' => null,
                ];
            }
        }

        $rejectKeywords = [
            'rechazar', 'rechazo', 'rechazar presupuesto', 'no apruebo',
            'no acepto', 'no autorizo', 'cancelar presupuesto',
        ];
        foreach ($rejectKeywords as $kw) {
            if ($normalized === $kw || str_starts_with($normalized, $kw . ' ')) {
                $rest = trim((string) preg_replace('/^' . preg_quote($kw, '/') . '\s*/i', '', $this->normalizeText($rawText)));
                if ($orderCode !== null) {
                    $rest = trim(str_ireplace($orderCode, '', $rest));
                }

                return [
                    'decision' => 'rechazar',
                    'order_code' => $orderCode,
                    'motivo' => $rest !== '' ? $rest : null,
                ];
            }
        }

        return null;
    }

    /**
     * @param  array{decision: 'aprobar'|'rechazar', order_code: ?string, motivo: ?string}  $budgetDecision
     */
    private function buildBudgetDecision(
        CrmConversation $conversation,
        CrmBotSetting $setting,
        array $budgetDecision,
    ): ?array {
        $empresaId = $conversation->empresa_id;
        $contact = $conversation->contact;
        $phoneDigits = preg_replace('/\D/', '', (string) ($contact?->phone ?? '')) ?: '';
        $lastDigits = strlen($phoneDigits) > 10 ? substr($phoneDigits, -10) : $phoneDigits;

        $query = OrdenReparacion::withoutGlobalScopes()
            ->where('empresa_id', $empresaId)
            ->whereIn('estado_orden', ['confirmacion_presupuesto', 'presupuestado']);

        if (! empty($budgetDecision['order_code'])) {
            $code = $budgetDecision['order_code'];
            $query->where('numero_orden', 'like', "%{$code}%");
        } elseif (strlen($lastDigits) >= 7) {
            $cliente = Cliente::withoutGlobalScopes()
                ->where('empresa_id', $empresaId)
                ->where(function ($q) use ($lastDigits, $phoneDigits) {
                    $q->where('telefono', 'like', "%{$lastDigits}%")
                        ->orWhere('telefono', 'like', "%{$phoneDigits}%");
                })
                ->first();

            $query->where(function ($q) use ($cliente, $lastDigits, $phoneDigits) {
                if ($cliente) {
                    $q->where('cliente_id', $cliente->id)
                        ->orWhere('cliente_telefono', 'like', "%{$lastDigits}%");
                } else {
                    $q->where('cliente_telefono', 'like', "%{$lastDigits}%")
                        ->orWhere('cliente_telefono', 'like', "%{$phoneDigits}%");
                }
            });
        } else {
            return null;
        }

        $orden = $query->orderByDesc('id')->first();
        if (! $orden) {
            return null;
        }

        $equipo = trim(($orden->tipo_dispositivo ?? '') . ' ' . ($orden->marca_nombre ?? '') . ' ' . ($orden->modelo_nombre ?? '')) ?: 'Equipo';
        $trackingUrl = url("/reparacion/{$orden->empresa_id}/consultar/" . urlencode((string) $orden->numero_orden));

        if ($budgetDecision['decision'] === 'aprobar') {
            $reply = $this->interpolate(
                "✅ ¡Excelente {{nombre}}! Tu presupuesto para la orden *#{$orden->numero_orden}* ({$equipo}) ha sido *APROBADO*.\nNuestro equipo técnico continuará con la reparación de inmediato.\nSeguimiento: {$trackingUrl}",
                $conversation,
                $setting
            );

            return $this->makeDecision(
                reply: $reply,
                source: 'budget_approval',
                action: 'budget_approve',
                assignTagName: 'Presupuesto Aprobado',
                internalNote: "✅ Presupuesto APROBADO vía WhatsApp para orden #{$orden->numero_orden} ({$equipo}). Estado actualizado automáticamente a En Reparación.",
                budgetAction: [
                    'orden_id' => $orden->id,
                    'decision' => 'aprobar',
                    'motivo' => null,
                ],
            );
        }

        $motivo = $budgetDecision['motivo'] ?? null;
        $reply = $this->interpolate(
            "⚠️ Entendido {{nombre}}. El presupuesto de tu orden *#{$orden->numero_orden}* ({$equipo}) ha sido marcado como *RECHAZADO*.\nTu equipo quedará listo para retiro o revisión adicional con un asesor.",
            $conversation,
            $setting
        );

        return $this->makeDecision(
            reply: $reply,
            source: 'budget_rejection',
            action: 'budget_reject',
            assignTagName: 'Presupuesto Rechazado',
            internalNote: "⚠️ Presupuesto RECHAZADO vía WhatsApp para orden #{$orden->numero_orden} ({$equipo})." . ($motivo ? " Motivo: {$motivo}" : ''),
            budgetAction: [
                'orden_id' => $orden->id,
                'decision' => 'rechazar',
                'motivo' => $motivo,
            ],
        );
    }

    /**
     * Evalúa una respuesta de calificación CSAT (1 a 5 estrellas) tras entrega de reparación.
     */
    private function buildCsatDecision(
        CrmConversation $conversation,
        CrmBotSetting $setting,
        string $rawText,
    ): ?array {
        $ordenId = (int) substr((string) $conversation->bot_state, strlen('awaiting_csat:'));
        if ($ordenId <= 0) {
            return null;
        }

        $rating = null;
        $comment = null;

        if (preg_match('/^\s*([1-5])(?:\s*\/\s*5)?(?:\s*(?:estrellas?|⭐|★|puntos?))?(?:[\s,.:;\-]+(.*))?$/iu', $rawText, $m)) {
            $rating = (int) $m[1];
            $rest = trim((string) ($m[2] ?? ''));
            $comment = $rest !== '' ? mb_substr($rest, 0, 1000) : null;
        } else {
            $starCount = substr_count($rawText, '⭐') + substr_count($rawText, '★');
            if ($starCount >= 1 && $starCount <= 5) {
                $rating = $starCount;
                $cleaned = trim(str_replace(['⭐', '★'], '', $rawText));
                $comment = $cleaned !== '' ? mb_substr($cleaned, 0, 1000) : null;
            }
        }

        if ($rating === null) {
            return null;
        }

        $starsVisual = str_repeat('⭐', $rating);
        $orden = OrdenReparacion::withoutGlobalScopes()->find($ordenId);
        $ordenRef = $orden ? "#{$orden->numero_orden}" : "#{$ordenId}";

        if ($rating >= 4) {
            $reply = $this->interpolate(
                "¡Muchas gracias {{nombre}} por calificarnos con *{$rating}/5* {$starsVisual}! 🙌\nTu opinión nos motiva a seguir mejorando en *{{empresa}}*. ¡Estamos a tu orden cuando nos necesites!",
                $conversation,
                $setting
            );

            return $this->makeDecision(
                reply: $reply,
                source: 'csat_survey',
                action: 'csat_positive',
                nextState: null,
                assignTagName: 'CSAT Positivo',
                internalNote: "⭐ Encuesta de satisfacción Orden {$ordenRef}: {$rating}/5" . ($comment ? " · Comentario: \"{$comment}\"" : ''),
                csatAction: [
                    'orden_id' => $ordenId,
                    'rating' => $rating,
                    'comment' => $comment,
                ],
            );
        }

        $reply = $this->interpolate(
            "Gracias por tu sinceridad {{nombre}} ({$rating}/5 {$starsVisual}). Lamentamos que tu experiencia no haya sido perfecta.\nYa notifiqué a un encargado de *{{empresa}}* para revisar tu caso personalmente y atenderte en breve.",
            $conversation,
            $setting
        );

        return $this->makeDecision(
            reply: $reply,
            source: 'csat_survey',
            action: 'csat_low',
            nextState: null,
            pauseBot: true,
            assignTagName: 'CSAT Bajo',
            internalNote: "⚠️ Calificación baja en Orden {$ordenRef}: {$rating}/5." . ($comment ? " Comentario: \"{$comment}\"" : '') . ' El bot quedó pausado para seguimiento humano.',
            csatAction: [
                'orden_id' => $ordenId,
                'rating' => $rating,
                'comment' => $comment,
            ],
        );
    }

    private function startLeadCaptureDecision(
        string $source,
        ?int $ruleId = null,
        ?int $assignTagId = null,
        ?int $assignUserId = null,
    ): array {
        return $this->makeDecision(
            reply: "🛠️ *Solicitud de Cotización*\nCon gusto te ayudamos. Por favor indícame la *marca y modelo* de tu equipo (ejemplo: _Samsung S23_, _iPhone 13_, _Laptop HP_):",
            source: $source,
            ruleId: $ruleId,
            action: 'lead_capture',
            nextState: 'awaiting_lead_device',
            assignTagId: $assignTagId,
            assignUserId: $assignUserId,
        );
    }

    private function finishLeadCaptureDecision(
        CrmConversation $conversation,
        CrmBotSetting $setting,
        string $issueText,
    ): array {
        $customFields = $conversation->contact?->custom_fields ?? [];
        $dispositivo = trim((string) ($customFields['cotizacion_dispositivo'] ?? 'Equipo'));

        $reply = $this->interpolate(
            "¡Gracias {{nombre}}! 🙌 Recibimos tu solicitud de cotización:\n• Equipo: *{$dispositivo}*\n• Falla: *{$issueText}*\n\nUn técnico de *{{empresa}}* revisará tu caso y te responderá en breve.",
            $conversation,
            $setting
        );

        return $this->makeDecision(
            reply: $reply,
            source: 'state_lead_issue',
            action: 'lead_capture',
            nextState: null,
            pauseBot: true,
            assignTagName: 'Cotización',
            internalNote: "📋 Pre-cotización capturada por Bot:\n• Equipo: {$dispositivo}\n• Falla: {$issueText}\nUsa el botón 'Crear Orden con estos datos' en la barra derecha.",
            contactCustomFieldsMerge: [
                'cotizacion_dispositivo' => $dispositivo,
                'cotizacion_falla' => $issueText,
                'cotizacion_capturada_at' => now()->toIso8601String(),
                'cotizacion_estado' => 'pendiente',
            ],
        );
    }

    private function isLeadCaptureIntent(string $normalized): bool
    {
        $phrases = [
            'cotizar', 'cotizacion', 'quiero reparar', 'necesito reparar',
            'pantalla rota', 'no enciende', 'no carga', 'se mojo', 'presupuesto para',
        ];

        foreach ($phrases as $phrase) {
            if (str_contains($normalized, $phrase)) {
                return true;
            }
        }

        return false;
    }

    private function ruleMatches(string $normalized, string $rawText, CrmBotRule $rule): bool
    {
        $keywords = $rule->keywords ?? [];
        if (! is_array($keywords) || $keywords === []) {
            return false;
        }

        foreach ($keywords as $kw) {
            $kwStr = trim((string) $kw);
            if ($kwStr === '') {
                continue;
            }
            $kwNorm = $this->normalizeText($kwStr);

            $matched = match ($rule->match_type) {
                'exact' => $normalized === $kwNorm,
                'starts_with' => str_starts_with($normalized, $kwNorm),
                'regex' => @preg_match($kwStr, $rawText) === 1,
                default => str_contains($normalized, $kwNorm),
            };

            if ($matched) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<int, array<string, mixed>>  $menuOptions
     */
    private function matchesMenuAction(string $normalized, array $menuOptions, string $actionType): bool
    {
        foreach ($menuOptions as $opt) {
            if (($opt['action_type'] ?? '') === $actionType) {
                $key = $this->normalizeText((string) ($opt['key'] ?? ''));
                if ($key !== '' && $normalized === $key) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function resolveMenuOptions(CrmBotSetting $setting): array
    {
        $options = $setting->menu_options;
        if (! is_array($options) || $options === []) {
            return CrmBotSetting::defaultsForEmpresa($setting->empresa_id)['menu_options'];
        }

        return $options;
    }

    private function extractOrderCode(string $rawText): ?string
    {
        if (preg_match('/\b(ORD[-\s]?\d{2,4}[-\s]?\d+)\b/i', $rawText, $m)) {
            return strtoupper(str_replace(' ', '', $m[1]));
        }

        return null;
    }

    private function isGreetingOrMenuCommand(string $normalized): bool
    {
        $commands = [
            'hola', 'holi', 'buenas', 'buenos dias', 'buenas tardes', 'buenas noches',
            'menu', 'inicio', 'ayuda', 'info', 'informacion', 'hi', 'hello', 'start',
        ];

        foreach ($commands as $cmd) {
            if ($normalized === $cmd || str_starts_with($normalized, $cmd . ' ')) {
                return true;
            }
        }

        return false;
    }

    private function isWithinWorkingHours(CrmConversation $conversation, CrmBotSetting $setting): bool
    {
        $empresa = Empresa::with('pais')->find($conversation->empresa_id);
        $tz = $empresa?->zona_horaria ?: ($empresa?->pais?->zona_horaria ?: config('app.timezone', 'America/Caracas'));

        try {
            $now = Carbon::now($tz);
        } catch (\Throwable) {
            $now = Carbon::now();
        }

        $workingDays = $setting->working_days;
        if (is_array($workingDays) && $workingDays !== []) {
            // Carbon isoWeekday(): 1 (Lunes) .. 7 (Domingo)
            if (! in_array($now->isoWeekday(), array_map('intval', $workingDays), true)) {
                return false;
            }
        }

        $startStr = $setting->working_hours_start ?: '08:00';
        $endStr = $setting->working_hours_end ?: '19:00';

        try {
            $start = Carbon::createFromFormat('H:i', substr($startStr, 0, 5), $tz)->setDate($now->year, $now->month, $now->day);
            $end = Carbon::createFromFormat('H:i', substr($endStr, 0, 5), $tz)->setDate($now->year, $now->month, $now->day);
        } catch (\Throwable) {
            return true;
        }

        if ($end->lessThanOrEqualTo($start)) {
            return $now->greaterThanOrEqualTo($start) || $now->lessThanOrEqualTo($end);
        }

        return $now->betweenIncluded($start, $end);
    }

    private function interpolate(string $text, CrmConversation $conversation, CrmBotSetting $setting): string
    {
        $empresa = Empresa::find($conversation->empresa_id);
        $sucursal = $conversation->sucursal_id
            ? Sucursal::withoutGlobalScopes()->find($conversation->sucursal_id)
            : Sucursal::withoutGlobalScopes()->where('empresa_id', $conversation->empresa_id)->first();

        $empresaNombre = $empresa?->nombre_comercial ?: ($empresa?->razon_social ?: config('app.name', 'FixSale'));
        $contactName = $conversation->contact?->name ?: 'cliente';
        $horario = "{$setting->working_hours_start} - {$setting->working_hours_end}";
        $direccion = $sucursal?->direccion ?: ($empresa?->direccion ?: '');

        return str_replace(
            ['{{nombre}}', '{{empresa}}', '{{sucursal}}', '{{horario}}', '{{direccion}}'],
            [$contactName, $empresaNombre, $sucursal?->nombre ?? '', $horario, $direccion],
            $text
        );
    }

    private function resolveCurrencySymbol(int $empresaId): string
    {
        try {
            $empresa = Empresa::with('pais')->find($empresaId);

            return $empresa?->pais?->simbolo_moneda ?: '$';
        } catch (\Throwable) {
            return '$';
        }
    }

    private function normalizeText(string $text): string
    {
        $lower = mb_strtolower(trim($text), 'UTF-8');
        $ascii = Str::ascii($lower);

        return preg_replace('/\s+/', ' ', $ascii) ?? $ascii;
    }

    private function makeDecision(
        string $reply,
        string $source,
        string $action,
        ?int $ruleId = null,
        ?string $nextState = null,
        bool $pauseBot = false,
        ?int $assignTagId = null,
        ?string $assignTagName = null,
        ?int $assignUserId = null,
        ?string $internalNote = null,
        bool $markWelcomeSent = false,
        array $contactCustomFieldsMerge = [],
        ?array $budgetAction = null,
        ?array $csatAction = null,
    ): array {
        return [
            'reply' => $reply,
            'source' => $source,
            'rule_id' => $ruleId,
            'action' => $action,
            'next_state' => $nextState,
            'pause_bot' => $pauseBot,
            'assign_tag_id' => $assignTagId,
            'assign_tag_name' => $assignTagName,
            'assign_user_id' => $assignUserId,
            'internal_note' => $internalNote,
            'mark_welcome_sent' => $markWelcomeSent,
            'contact_custom_fields_merge' => $contactCustomFieldsMerge,
            'budget_action' => $budgetAction,
            'csat_action' => $csatAction,
        ];
    }
}
