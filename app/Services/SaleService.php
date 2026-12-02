<?php

namespace App\Services;

use App\Models\CashRegister;
use App\Models\Cliente;
use App\Models\Empresa;
use App\Models\Empleado;
use App\Models\InventoryMovement;
use App\Models\OrdenReparacion;
use App\Models\Producto;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SalePayment;
use App\Models\Servicio;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class SaleService
{
    protected CashRegisterService $cashRegisterService;
    protected CommissionService $commissionService;

    public function __construct(CashRegisterService $cashRegisterService, CommissionService $commissionService)
    {
        $this->cashRegisterService = $cashRegisterService;
        $this->commissionService = $commissionService;
    }

    public function processSale(array $data, int $userId): Sale
    {
        $reparacionesEntregadas = [];

        $sale = DB::transaction(function () use ($data, $userId, &$reparacionesEntregadas) {
            $user = User::find($userId);

            $cashRegister = CashRegister::getActiveRegister($user);

            // Identificar empresa y sucursal de la venta
            $empresaId = $user?->empresa_id ?? auth()->user()?->empresa_id;
            $sucursalId = $user?->sucursal_id ?? auth()->user()?->sucursal_id ?? $cashRegister?->sucursal_id;
            if (!$sucursalId && $empresaId) {
                $sucursalId = \App\Models\Sucursal::where('empresa_id', $empresaId)->value('id');
            }
            $sucursalId = $sucursalId ?? 1;

            // Generar código de ticket consecutivo e independiente por empresa y por sucursal
            $lastSale = Sale::withoutGlobalScopes()
                ->where('empresa_id', $empresaId)
                ->where('sucursal_id', $sucursalId)
                ->whereNotNull('codigo_ticket')
                ->orderByDesc('id')
                ->first();

            $nextNum = 1;
            $prefix = 'VTA-';
            if ($lastSale && !empty($lastSale->codigo_ticket)) {
                if (preg_match('/^(.*?)(\d+)$/', $lastSale->codigo_ticket, $matches)) {
                    $prefix = $matches[1] !== '' ? $matches[1] : 'VTA-';
                    $nextNum = ((int) $matches[2]) + 1;
                }
            }

            $codigoTicket = $prefix . str_pad($nextNum, 6, '0', STR_PAD_LEFT);

            // Garantizar que no colisione con ningún ticket ya registrado en esta misma sucursal
            while (Sale::withoutGlobalScopes()
                ->where('empresa_id', $empresaId)
                ->where('sucursal_id', $sucursalId)
                ->where('codigo_ticket', $codigoTicket)
                ->exists()) {
                $nextNum++;
                $codigoTicket = $prefix . str_pad($nextNum, 6, '0', STR_PAD_LEFT);
            }

            // Compute totals
            $subtotal = 0;
            foreach ($data['items'] as $item) {
                $subtotal += $item['precio_unitario'] * $item['cantidad'];
            }
            // Obtener país y tasa predeterminada de la empresa
            $empresa = Empresa::with('pais')->find($empresaId);
            $tasaPais = (float) ($empresa?->pais?->impuesto_predeterminado ?? 16.00);

            $descuento = min(max(0, (float) ($data['descuento'] ?? 0)), $subtotal);
            
            if (isset($data['impuesto']) && $data['impuesto'] !== null && $data['impuesto'] !== '') {
                $impuesto = max(0, (float) $data['impuesto']);
            } else {
                // Calcular impuesto automáticamente basado en la tasa oficial del país de la empresa
                $impuesto = round(($subtotal - $descuento) * ($tasaPais / 100), 2);
            }

            $total = max(0, $subtotal + $impuesto - $descuento);

            // Determine if it's a credit sale
            $esCredito = (bool) ($data['es_credito'] ?? false);
            $payments = $data['payments'] ?? [];

            // If no explicit payments array and not a credit sale, build from single metodo_pago
            if (empty($payments) && !$esCredito) {
                $payments = [
                    ['metodo_pago' => $data['metodo_pago'] ?? 'efectivo', 'monto' => $total],
                ];
            }

            $rawTotalPaid = array_sum(array_column($payments, 'monto'));
            $montoRecibido = isset($data['monto_recibido']) && (float) $data['monto_recibido'] > 0
                ? (float) $data['monto_recibido']
                : ($esCredito ? (float) $rawTotalPaid : (float) $rawTotalPaid);

            $cambio = $esCredito ? 0 : max(0, $montoRecibido - $total);

            // Si el monto pagado excede el total de la venta (ej. cliente dio un billete mayor para recibir cambio),
            // ajustar la forma de pago en efectivo/dólar para que refleje el importe neto pagado a la venta
            // y no infle los ingresos ni el arqueo físico de la caja.
            if (!$esCredito && $rawTotalPaid > $total) {
                $excess = $rawTotalPaid - $total;
                foreach ($payments as &$p) {
                    if (in_array($p['metodo_pago'], ['efectivo', 'dolar']) && $excess > 0) {
                        $reduction = min((float) $p['monto'], $excess);
                        $p['monto'] = (float) $p['monto'] - $reduction;
                        $excess -= $reduction;
                    }
                }
                unset($p);
            }

            $totalPaid = array_sum(array_column($payments, 'monto'));
            $saldoCredito = $esCredito ? max(0, $total - $totalPaid) : 0;

            // Primary payment method (highest amount)
            $primaryMethod = $esCredito ? 'credito' : 'efectivo';
            if (!empty($payments)) {
                usort($payments, fn($a, $b) => $b['monto'] <=> $a['monto']);
                $primaryMethod = $payments[0]['metodo_pago'];
            }

            // Autodetectar cliente desde la orden de reparación si no se especificó un cliente en el ticket POS
            if (empty($data['cliente_id']) || empty($data['cliente_nombre']) || $data['cliente_nombre'] === 'Cliente General') {
                foreach ($data['items'] as $item) {
                    if (in_array($item['concepto_tipo'] ?? '', ['reparacion', 'reparacion_anticipo', 'reparacion_liquidacion']) && !empty($item['itemable_id'])) {
                        $repObj = OrdenReparacion::find($item['itemable_id']);
                        if ($repObj) {
                            $data['cliente_id'] = $data['cliente_id'] ?? $repObj->cliente_id;
                            $data['cliente_nombre'] = ($data['cliente_nombre'] && $data['cliente_nombre'] !== 'Cliente General') 
                                ? $data['cliente_nombre'] 
                                : ($repObj->cliente_nombre ?? 'Cliente General');
                            break;
                        }
                    }
                }
            }

            // Asignación de empleado vendedor para la venta y sus comisiones
            $empleadoId = !empty($data['empleado_id']) ? (int) $data['empleado_id'] : null;

            // Si no se asignó un empleado explícitamente, asociar por defecto al empleado del usuario autenticado
            if (!$empleadoId && !array_key_exists('empleado_id', $data) && $userId) {
                $user = User::find($userId);
                if ($user && $user->empleado && $user->empleado->estado) {
                    $empleadoId = $user->empleado->id;
                }
            }

            $comisionPorcentaje = 0.0;
            $comisionMonto = 0.0;
            $comisionEstado = 'no_aplica';

            if ($empleadoId) {
                $empleado = Empleado::find($empleadoId);
                if ($empleado) {
                    $calc = $this->commissionService->calculateCommission($subtotal - $descuento, $total, $empleado);
                    $comisionPorcentaje = $calc['porcentaje'];
                    $comisionMonto = $calc['monto'];
                    $comisionEstado = $calc['estado'];
                }
            }

            // Create Sale record
            $sale = Sale::create([
                'empresa_id' => $empresaId,
                'sucursal_id' => $sucursalId,
                'cash_register_id' => $cashRegister?->id,
                'user_id' => $userId,
                'empleado_id' => $empleadoId,
                'cliente_id' => $data['cliente_id'] ?? null,
                'codigo_ticket' => $codigoTicket,
                'cliente_nombre' => $data['cliente_nombre'] ?? 'Cliente General',
                'metodo_pago' => $primaryMethod,
                'subtotal' => $subtotal,
                'impuesto' => $impuesto,
                'descuento' => $descuento,
                'total' => $total,
                'monto_recibido' => $montoRecibido,
                'cambio' => $cambio,
                'estado' => 'completada',
                'es_credito' => $esCredito,
                'saldo_credito' => $saldoCredito,
                'notas' => $data['notas'] ?? null,
                'comision_porcentaje' => $comisionPorcentaje,
                'comision_monto' => $comisionMonto,
                'comision_estado' => $comisionEstado,
            ]);

            // Create sale payment records
            foreach ($payments as $payment) {
                if ((float) $payment['monto'] > 0) {
                    SalePayment::create([
                        'sale_id' => $sale->id,
                        'metodo_pago' => $payment['metodo_pago'],
                        'monto' => (float) $payment['monto'],
                    ]);
                }
            }

            // Create Sale items & adjust product stock
            foreach ($data['items'] as $item) {
                $itemSubtotal = $item['precio_unitario'] * $item['cantidad'];

                $itemableType = null;
                $itemableId = null;

                if (($item['concepto_tipo'] ?? 'producto') === 'producto' && !empty($item['itemable_id'])) {
                    $itemableType = Producto::class;
                    $itemableId = $item['itemable_id'];

                    $producto = Producto::find($item['itemable_id']);
                    if ($producto && $producto->usa_inventario) {
                        $oldStock = (float) $producto->stock;
                        $qty = (float) $item['cantidad'];
                        $newStock = $oldStock - $qty;

                        $producto->update(['stock' => $newStock]);

                        InventoryMovement::create([
                            'empresa_id' => $empresaId,
                            'sucursal_id' => $sucursalId,
                            'producto_id' => $producto->id,
                            'user_id' => $userId,
                            'tipo' => 'salida',
                            'motivo' => 'venta',
                            'cantidad' => $qty,
                            'stock_anterior' => $oldStock,
                            'stock_nuevo' => $newStock,
                            'costo_unitario' => (float) ($producto->precio_compra ?? 0),
                            'referencia' => "Venta Ticket {$codigoTicket}",
                            'notas' => "Salida por venta en mostrador (Ticket: {$codigoTicket}) a " . ($data['cliente_nombre'] ?? 'Cliente General'),
                        ]);
                    }
                } elseif (($item['concepto_tipo'] ?? 'servicio') === 'servicio' && !empty($item['itemable_id'])) {
                    $itemableType = Servicio::class;
                    $itemableId = $item['itemable_id'];
                } elseif (in_array($item['concepto_tipo'] ?? '', ['reparacion', 'reparacion_anticipo', 'reparacion_liquidacion']) && !empty($item['itemable_id'])) {
                    $itemableType = OrdenReparacion::class;
                    $itemableId = $item['itemable_id'];

                    $reparacion = OrdenReparacion::find($item['itemable_id']);
                    if ($reparacion) {
                        $montoPago = (float) $itemSubtotal;
                        $estadoAnterior = $reparacion->estado_orden;

                        if (($item['concepto_tipo'] ?? '') === 'reparacion_anticipo') {
                            $nuevoAnticipo = (float) $reparacion->anticipo + $montoPago;
                            $costoTotal = (float) max(
                                $reparacion->costo_estimado ?? 0,
                                ($reparacion->costo_mano_obra ?? 0) + ($reparacion->costo_repuestos ?? 0)
                            );
                            $costoTotal = $costoTotal > 0 ? $costoTotal : $nuevoAnticipo;
                            $nuevoSaldo = max(0, $costoTotal - $nuevoAnticipo);

                            $reparacion->anticipo = $nuevoAnticipo;
                            $reparacion->saldo_restante = $nuevoSaldo;

                            $isFinalizado = false;
                            if ($nuevoSaldo <= 0) {
                                $reparacion->sale_id = $sale->id;
                                $reparacion->estado_orden = 'entregado_reparado';
                                if (!$reparacion->fecha_entrega) {
                                    $reparacion->fecha_entrega = now();
                                }
                                if ($reparacion->tecnico_id && $reparacion->comision_monto <= 0) {
                                    $emp = $reparacion->empleado ?? \App\Models\Empleado::where('user_id', $reparacion->tecnico_id)->first();
                                    if ($emp) {
                                        $reparacion->empleado_id = $emp->id;
                                        if ($reparacion->comision_tecnico_pct <= 0 && $emp->porcentaje_comision_reparacion > 0) {
                                            $reparacion->comision_tecnico_pct = (float) $emp->porcentaje_comision_reparacion;
                                        }
                                    }
                                    if ($reparacion->comision_tecnico_pct > 0) {
                                        $costoBase = (float) ($reparacion->costo_mano_obra > 0 ? $reparacion->costo_mano_obra : ($reparacion->costo_estimado ?? 0));
                                        $reparacion->comision_monto = round($costoBase * ($reparacion->comision_tecnico_pct / 100), 2);
                                    }
                                }
                                if ($reparacion->comision_monto > 0 && (!$reparacion->comision_estado || $reparacion->comision_estado === 'no_aplica')) {
                                    $reparacion->comision_estado = 'pendiente';
                                }
                                $isFinalizado = true;
                                if ($estadoAnterior !== 'entregado_reparado') {
                                    $reparacionesEntregadas[$reparacion->id] = $reparacion;
                                }
                            }
                            $reparacion->save();

                            \App\Models\OrdenReparacionHistorial::create([
                                'orden_id' => $reparacion->id,
                                'user_id' => $userId,
                                'estado_anterior' => $estadoAnterior,
                                'estado_nuevo' => $reparacion->estado_orden,
                                'comentario' => "Abono / Anticipo de {$montoPago} registrado desde el Punto de Venta (Ticket: {$codigoTicket})." . ($isFinalizado ? " Saldo cubierto en su totalidad: orden actualizada automáticamente a ENTREGADO REPARADO." : ""),
                            ]);
                        } else {
                            // Liquidación final / Cobro total de orden de reparación
                            $costoTotal = (float) max(
                                $reparacion->costo_estimado ?? 0,
                                ($reparacion->costo_mano_obra ?? 0) + ($reparacion->costo_repuestos ?? 0)
                            );
                            $nuevoAnticipo = $costoTotal > 0 ? $costoTotal : ((float) $reparacion->anticipo + $montoPago);

                            $reparacion->sale_id = $sale->id;
                            $reparacion->anticipo = $nuevoAnticipo;
                            $reparacion->saldo_restante = 0.00;
                            $reparacion->estado_orden = 'entregado_reparado';
                            if (!$reparacion->fecha_entrega) {
                                $reparacion->fecha_entrega = now();
                            }
                            if ($reparacion->tecnico_id && $reparacion->comision_monto <= 0) {
                                $emp = $reparacion->empleado ?? \App\Models\Empleado::where('user_id', $reparacion->tecnico_id)->first();
                                if ($emp) {
                                    $reparacion->empleado_id = $emp->id;
                                    if ($reparacion->comision_tecnico_pct <= 0 && $emp->porcentaje_comision_reparacion > 0) {
                                        $reparacion->comision_tecnico_pct = (float) $emp->porcentaje_comision_reparacion;
                                    }
                                }
                                if ($reparacion->comision_tecnico_pct > 0) {
                                    $costoBase = (float) ($reparacion->costo_mano_obra > 0 ? $reparacion->costo_mano_obra : ($reparacion->costo_estimado ?? 0));
                                    $reparacion->comision_monto = round($costoBase * ($reparacion->comision_tecnico_pct / 100), 2);
                                }
                            }
                            if ($reparacion->comision_monto > 0 && (!$reparacion->comision_estado || $reparacion->comision_estado === 'no_aplica')) {
                                $reparacion->comision_estado = 'pendiente';
                            }
                            $reparacion->save();
                            if ($estadoAnterior !== 'entregado_reparado') {
                                $reparacionesEntregadas[$reparacion->id] = $reparacion;
                            }

                            \App\Models\OrdenReparacionHistorial::create([
                                'orden_id' => $reparacion->id,
                                'user_id' => $userId,
                                'estado_anterior' => $estadoAnterior,
                                'estado_nuevo' => 'entregado_reparado',
                                'comentario' => "Cobro de orden ({$montoPago}) registrado desde el Punto de Venta (Ticket: {$codigoTicket}). Estado actualizado automáticamente a ENTREGADO REPARADO.",
                            ]);
                        }
                    }
                }

                SaleItem::create([
                    'sale_id' => $sale->id,
                    'itemable_type' => $itemableType,
                    'itemable_id' => $itemableId,
                    'concepto_tipo' => $item['concepto_tipo'] ?? 'producto',
                    'nombre' => $item['nombre'],
                    'cantidad' => $item['cantidad'],
                    'precio_unitario' => $item['precio_unitario'],
                    'subtotal' => $itemSubtotal,
                ]);
            }

            // Record cash register inflows (one per payment method)
            if ($cashRegister) {
                foreach ($payments as $payment) {
                    if ((float) $payment['monto'] > 0) {
                        $desc = "Venta {$codigoTicket} - {$sale->cliente_nombre}";
                        if ($cambio > 0 && in_array($payment['metodo_pago'], ['efectivo', 'dolar'])) {
                            $desc .= " (Recibió: $" . number_format($montoRecibido, 2) . " · Cambio: $" . number_format($cambio, 2) . ")";
                        }

                        $this->cashRegisterService->addMovement(
                            $cashRegister,
                            'inflow',
                            'venta',
                            $payment['metodo_pago'],
                            (float) $payment['monto'],
                            $desc,
                            $userId
                        );
                    }
                }
            }

            // Update client credit balance if credit sale
            if ($esCredito && !empty($data['cliente_id']) && $saldoCredito > 0) {
                $cliente = Cliente::find($data['cliente_id']);
                if ($cliente) {
                    $cliente->increment('saldo_pendiente', $saldoCredito);
                }
            }

            // Contabilización Automática por Partida Doble
            try {
                app(\App\Services\AccountingService::class)->recordSaleEntry($sale);
            } catch (\Throwable $e) {
                // Registro contable silencioso ante fallos secundarios
            }

            return $sale;
        });

        // Notificar por WhatsApp al cliente las órdenes de reparación liquidadas/entregadas desde POS
        if (! empty($reparacionesEntregadas)) {
            $repController = app(\App\Http\Controllers\Admin\ReparacionController::class);
            foreach ($reparacionesEntregadas as $repOrden) {
                try {
                    $repController->sendWhatsAppNotificationOnStatusChanged($repOrden, 'entregado_reparado');
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::warning("Error notificando por WhatsApp entrega POS de orden #{$repOrden->numero_orden}: " . $e->getMessage());
                }
            }
        }

        // Verificar si la venta cumplió la meta de ventas mensual y notificar por WhatsApp
        try {
            app(SalesGoalNotificationService::class)->checkAndNotifyGoalAchievedForSale($sale);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning("Error notificando cumplimiento de meta de ventas en venta #{$sale->codigo_ticket}: " . $e->getMessage());
        }

        return $sale;
    }

    /**
     * Anula una venta, revierte existencias en inventario, movimientos de caja y órdenes de reparación.
     */
    public function cancelSale(Sale $sale, int $userId): Sale
    {
        if ($sale->estado === 'anulada') {
            return $sale;
        }

        return DB::transaction(function () use ($sale, $userId) {
            $sale->loadMissing(['items', 'payments']);

            // 1. Revertir inventario de productos y reparaciones asociadas
            foreach ($sale->items as $item) {
                if (($item->concepto_tipo ?? 'producto') === 'producto' && !empty($item->itemable_id)) {
                    $producto = Producto::find($item->itemable_id);
                    if ($producto && $producto->usa_inventario) {
                        $oldStock = (float) ($producto->stock ?? 0);
                        $qty = (float) $item->cantidad;
                        $newStock = $oldStock + $qty;

                        $producto->update(['stock' => $newStock]);

                        InventoryMovement::create([
                            'empresa_id' => $sale->empresa_id,
                            'sucursal_id' => $sale->sucursal_id,
                            'producto_id' => $producto->id,
                            'user_id' => $userId,
                            'tipo' => 'entrada',
                            'motivo' => 'anulacion_venta',
                            'cantidad' => $qty,
                            'stock_anterior' => $oldStock,
                            'stock_nuevo' => $newStock,
                            'costo_unitario' => (float) ($producto->precio_compra ?? 0),
                            'referencia' => "Anulación Venta {$sale->codigo_ticket}",
                            'notas' => "Venta {$sale->codigo_ticket} anulada desde POS - existencias devueltas a inventario",
                        ]);
                    }
                } elseif (in_array($item->concepto_tipo ?? '', ['reparacion', 'reparacion_anticipo', 'reparacion_liquidacion']) && !empty($item->itemable_id)) {
                    $reparacion = OrdenReparacion::find($item->itemable_id);
                    if ($reparacion) {
                        $montoPago = (float) $item->subtotal;
                        $estadoAnterior = $reparacion->estado_orden;

                        if (($item->concepto_tipo ?? '') === 'reparacion_anticipo') {
                            $nuevoAnticipo = max(0, (float) $reparacion->anticipo - $montoPago);
                            $costoTotal = (float) max(
                                $reparacion->costo_estimado ?? 0,
                                ($reparacion->costo_mano_obra ?? 0) + ($reparacion->costo_repuestos ?? 0)
                            );
                            $nuevoSaldo = max(0, $costoTotal - $nuevoAnticipo);

                            $reparacion->anticipo = $nuevoAnticipo;
                            $reparacion->saldo_restante = $nuevoSaldo;

                            if (in_array($reparacion->estado_orden, ['entregado_finalizado', 'entregado'])) {
                                $reparacion->estado_orden = 'listo_reparado';
                                $reparacion->sale_id = null;
                                $reparacion->fecha_entrega = null;
                            }
                            $reparacion->save();

                            \App\Models\OrdenReparacionHistorial::create([
                                'orden_id' => $reparacion->id,
                                'user_id' => $userId,
                                'estado_anterior' => $estadoAnterior,
                                'estado_nuevo' => $reparacion->estado_orden,
                                'comentario' => "Venta {$sale->codigo_ticket} anulada desde POS. Anticipo de {$montoPago} revertido y saldo pendiente restaurado a {$nuevoSaldo}.",
                            ]);
                        } else {
                            // Liquidación final revertida
                            $costoTotal = (float) max(
                                $reparacion->costo_estimado ?? 0,
                                ($reparacion->costo_mano_obra ?? 0) + ($reparacion->costo_repuestos ?? 0)
                            );
                            $reparacion->sale_id = null;
                            $reparacion->anticipo = max(0, (float) $reparacion->anticipo - $montoPago);
                            $reparacion->saldo_restante = max(0, $costoTotal - (float) $reparacion->anticipo);
                            if (in_array($reparacion->estado_orden, ['entregado_finalizado', 'entregado'])) {
                                $reparacion->estado_orden = 'listo_reparado';
                                $reparacion->fecha_entrega = null;
                            }
                            $reparacion->save();

                            \App\Models\OrdenReparacionHistorial::create([
                                'orden_id' => $reparacion->id,
                                'user_id' => $userId,
                                'estado_anterior' => $estadoAnterior,
                                'estado_nuevo' => $reparacion->estado_orden,
                                'comentario' => "Venta {$sale->codigo_ticket} anulada desde POS. Liquidación de {$montoPago} revertida y orden reabierta a LISTO/REPARADO.",
                            ]);
                        }
                    }
                }
            }

            // 2. Revertir ingresos en caja registradora registrando salidas compensatorias
            $targetRegister = null;
            if ($sale->cash_register_id) {
                $targetRegister = CashRegister::find($sale->cash_register_id);
            }

            // Si la caja original no existe o ya está cerrada, y hay una caja activa del usuario/empresa, registrar la salida en la caja activa
            if ((!$targetRegister || $targetRegister->status === 'closed')) {
                $activeRegister = CashRegister::getActiveRegister();
                if ($activeRegister) {
                    $targetRegister = $activeRegister;
                }
            }

            if ($targetRegister) {
                $payments = $sale->payments;
                if ($payments->isEmpty()) {
                    $this->cashRegisterService->addMovement(
                        $targetRegister,
                        'outflow',
                        'anulacion_venta',
                        $sale->metodo_pago ?? 'efectivo',
                        (float) $sale->total,
                        "Anulación Venta {$sale->codigo_ticket} - Reversión pago {$sale->cliente_nombre}",
                        $userId
                    );
                } else {
                    foreach ($payments as $payment) {
                        if ((float) $payment->monto > 0) {
                            $this->cashRegisterService->addMovement(
                                $targetRegister,
                                'outflow',
                                'anulacion_venta',
                                $payment->metodo_pago,
                                (float) $payment->monto,
                                "Anulación Venta {$sale->codigo_ticket} - Reversión pago {$sale->cliente_nombre}",
                                $userId
                            );
                        }
                    }
                }
            }

            // 3. Revertir saldo pendiente de cliente si fue venta a crédito
            if ($sale->es_credito && !empty($sale->cliente_id) && (float) $sale->saldo_credito > 0) {
                $cliente = Cliente::find($sale->cliente_id);
                if ($cliente) {
                    $cliente->decrement('saldo_pendiente', (float) $sale->saldo_credito);
                }
            }

            // 4. Anular asiento contable asociado
            try {
                app(\App\Services\AccountingService::class)->cancelSaleEntry($sale);
            } catch (\Throwable $e) {
                \Log::warning("No se pudo anular el asiento contable de la venta {$sale->id}: " . $e->getMessage());
            }

            // 5. Marcar venta como anulada
            $sale->update(['estado' => 'anulada']);

            return $sale;
        });
    }
}
