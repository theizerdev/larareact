<?php

namespace App\Http\Controllers\Admin\PointOfSale;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\SaleRequest;
use App\Http\Resources\SaleResource;
use App\Models\CashRegister;
use App\Models\Cliente;
use App\Models\CrmInbox\CrmBotDraft;
use App\Models\Empresa;
use App\Models\HeldSale;
use App\Models\Pais;
use App\Models\Producto;
use App\Models\Sale;
use App\Models\Servicio;
use App\Models\OrdenReparacion;
use App\Services\CashRegisterService;
use App\Services\EmployeeService;
use App\Services\SaleService;
use Carbon\Carbon;
use Illuminate\Http\Request;

class SaleController extends Controller
{
    private function getCurrencySymbol(): string
    {
        $user = auth()->user();
        if (!$user) return '$';

        $empresa = $user->empresa;
        if (!$empresa && $user->empresa_id) {
            $empresa = Empresa::find($user->empresa_id);
        }

        $pais = $empresa?->pais ?? $empresa?->paisTelefono ?? ($empresa?->pais_id ? Pais::find($empresa->pais_id) : null);
        if ($pais && !empty($pais->simbolo_moneda)) {
            return $pais->simbolo_moneda;
        }

        return '$';
    }

    private function resolveCrmBotDraftItem(CrmBotDraft $draft, array $item, int $quantity): ?array
    {
        if (($item['type'] ?? null) === 'producto') {
            $product = Producto::withoutGlobalScopes()
                ->where('empresa_id', $draft->empresa_id)
                ->when($draft->sucursal_id, fn ($query) => $query->where('sucursal_id', $draft->sucursal_id))
                ->where('estado', true)
                ->find($item['id'] ?? 0);
            if (! $product || ($product->usa_inventario && (int) $product->stock < $quantity)) {
                return null;
            }

            return [
                'id' => $product->id,
                'tipo' => 'producto',
                'nombre' => $product->nombre_variante ?: $product->sku,
                'codigo' => $product->sku ?? "PRD-{$product->id}",
                'precio' => (float) $product->precio_venta,
                'stock' => $product->usa_inventario ? (int) $product->stock : null,
            ];
        }

        if (($item['type'] ?? null) === 'servicio') {
            $service = Servicio::withoutGlobalScopes()
                ->where('empresa_id', $draft->empresa_id)
                ->when($draft->sucursal_id, fn ($query) => $query->where('sucursal_id', $draft->sucursal_id))
                ->where('estado', true)
                ->find($item['id'] ?? 0);
            if (! $service) {
                return null;
            }

            return [
                'id' => $service->id,
                'tipo' => 'servicio',
                'nombre' => $service->nombre,
                'codigo' => $service->codigo ?? "SRV-{$service->id}",
                'precio' => (float) $service->precio,
                'stock' => null,
            ];
        }

        return null;
    }

    public function terminal(Request $request, CashRegisterService $cashService, EmployeeService $employeeService)
    {
        $crmBotDraft = null;
        if ($request->filled('crm_bot_draft_id')) {
            $draft = CrmBotDraft::query()
                ->where('empresa_id', $request->user()->empresa_id)
                ->where('type', 'sale')
                ->whereIn('status', ['draft', 'attended'])
                ->findOrFail($request->integer('crm_bot_draft_id'));
            $payload = $draft->payload ?? [];
            $draftLines = $payload['items'] ?? [];
            $items = [];
            foreach ($draftLines as $line) {
                $quantity = max(1, (int) ($line['quantity'] ?? 0));
                $catalogItem = $this->resolveCrmBotDraftItem($draft, $line['item'] ?? [], $quantity);
                abort_if($catalogItem === null, 409, 'Un producto o servicio del borrador ya no está disponible en la cantidad solicitada.');
                $items[] = $catalogItem + ['cantidad' => $quantity];
            }
            abort_if($items === [], 409, 'El borrador no contiene artículos disponibles.');

            $phoneDigits = preg_replace('/\D/', '', (string) ($payload['customer_phone'] ?? '')) ?: '';
            $lastPhoneDigits = strlen($phoneDigits) > 10 ? substr($phoneDigits, -10) : $phoneDigits;
            $cliente = null;
            if (strlen($lastPhoneDigits) >= 7) {
                $cliente = Cliente::withoutGlobalScopes()
                    ->where('empresa_id', $draft->empresa_id)
                    ->where(function ($query) use ($phoneDigits, $lastPhoneDigits) {
                        $query->where('telefono', 'like', "%{$lastPhoneDigits}%")
                            ->orWhere('telefono', 'like', "%{$phoneDigits}%");
                    })
                    ->first(['id', 'nombre']);
            }

            $crmBotDraft = [
                'id' => $draft->id,
                'cliente_id' => $cliente?->id,
                'cliente_nombre' => $cliente?->nombre ?? ($payload['customer_name'] ?? null),
                'items' => $items,
            ];
        }

        $activeRegister = CashRegister::getActiveRegister();

        $registerSummary = $activeRegister ? $cashService->getRegisterFinancialSummary($activeRegister) : null;

        // Get active products
        $productos = Producto::where('estado', true)
            ->with(['marca', 'modelo'])
            ->get()
            ->map(function ($p) {
                $marcaNombre = trim((string) $p->marca?->nombre);
                $modeloNombre = trim((string) ($p->modelo?->nombre_comercial ?? $p->modelo?->nombre));
                $variante = trim((string) $p->nombre_variante);
                $codigoBarras = trim((string) $p->codigo_barras);

                // Si nombre_variante ya está definido de forma descriptiva
                if ($variante !== '') {
                    $displayName = $variante;
                    // Si variante ya incluye el código de barras al final o no lo tiene, agregarlo opcionalmente si no existe
                    if ($codigoBarras !== '' && !str_contains($displayName, $codigoBarras)) {
                        $displayName .= " {$codigoBarras}";
                    }
                } else {
                    if ($marcaNombre !== '' && $modeloNombre !== '' && str_starts_with(strtolower($modeloNombre), strtolower($marcaNombre))) {
                        $marcaNombre = '';
                    }

                    $parts = array_filter([
                        $marcaNombre,
                        $modeloNombre,
                        $codigoBarras,
                    ]);
                    $displayName = implode(' ', $parts) ?: "Producto #{$p->id}";
                }

                // Limpiar duplicaciones dobles del tipo 'Apple Apple'
                if ($marcaNombre !== '') {
                    $doubleBrand = "{$marcaNombre} {$marcaNombre}";
                    if (str_starts_with(strtolower($displayName), strtolower($doubleBrand))) {
                        $displayName = substr($displayName, strlen($marcaNombre) + 1);
                    }
                }

                return [
                    'id' => $p->id,
                    'tipo' => 'producto',
                    'nombre' => $displayName,
                    'codigo' => $p->sku ?? $p->codigo_barras ?? "PRD-{$p->id}",
                    'precio' => (float) ($p->precio_venta ?? 0),
                    'precio_mayoreo' => (float) ($p->precio_mayoreo ?? 0),
                    'stock' => $p->usa_inventario ? ($p->stock ?? 0) : null,
                ];
            });

        // Get active services
        $servicios = Servicio::where('estado', true)
            ->get()
            ->map(function ($s) {
                return [
                    'id' => $s->id,
                    'tipo' => 'servicio',
                    'nombre' => $s->nombre ?? "Servicio #{$s->id}",
                    'codigo' => $s->codigo ?? "SRV-{$s->id}",
                    'precio' => (float) ($s->precio ?? 0),
                    'stock' => null,
                ];
            });

        $reparaciones = OrdenReparacion::where('empresa_id', auth()->user()?->empresa_id)
            ->where('estado_orden', '!=', 'cancelado')
            ->orderBy('id', 'desc')
            ->get()
            ->map(function ($reparacion) {
                $displayName = trim((string) ($reparacion->cliente_nombre ?: 'Reparación'));
                $numeroOrden = trim((string) ($reparacion->numero_orden ?: ''));
                if ($numeroOrden !== '') {
                    $displayName = "{$displayName} - {$numeroOrden}";
                }

                $costoEstimado = (float) max(
                    $reparacion->costo_estimado ?? 0,
                    ($reparacion->costo_mano_obra ?? 0) + ($reparacion->costo_repuestos ?? 0)
                );
                $anticipo = (float) ($reparacion->anticipo ?? 0);
                $saldoRestante = (float) ($reparacion->saldo_restante ?? max(0, $costoEstimado - $anticipo));

                return [
                    'id' => $reparacion->id,
                    'tipo' => 'reparacion',
                    'nombre' => $displayName,
                    'codigo' => $numeroOrden !== '' ? $numeroOrden : "REP-{$reparacion->id}",
                    'precio' => $saldoRestante,
                    'costo_estimado' => $costoEstimado,
                    'anticipo' => $anticipo,
                    'saldo_restante' => $saldoRestante,
                    'stock' => null,
                    'cliente_id' => $reparacion->cliente_id,
                    'cliente_nombre' => $reparacion->cliente_nombre,
                    'estado_orden' => $reparacion->estado_orden,
                    'dispositivo' => trim("{$reparacion->tipo_dispositivo} {$reparacion->marca_nombre} {$reparacion->modelo_nombre}"),
                ];
            });

        $catalog = $productos->concat($servicios)->concat($reparaciones)->values();

        // Get held sales for this user
        $heldSales = HeldSale::where('user_id', auth()->id())
            ->orderBy('created_at', 'desc')
            ->get();

        // Get clients for autocomplete
        $clientes = Cliente::where('estado', true)
            ->select('id', 'nombre', 'telefono', 'limite_credito', 'saldo_pendiente')
            ->orderBy('nombre')
            ->get();

        $user = auth()->user();
        $empresa = $user?->empresa;
        $valorDolar = (float) ($empresa?->valor_dolar ?? 20.0);
        $empleados = $employeeService->getActiveEmployees($user?->empresa_id, $user?->sucursal_id);

        $userEmpleado = $user?->empleado;
        $currentEmpleado = null;
        if ($userEmpleado && $userEmpleado->estado) {
            $currentEmpleado = [
                'id' => $userEmpleado->id,
                'nombre_completo' => $userEmpleado->nombre_completo,
                'porcentaje_comision' => (float) $userEmpleado->porcentaje_comision,
            ];

            if (!$empleados->contains('id', $userEmpleado->id)) {
                $empleados->prepend($userEmpleado);
            }
        }

        $canChangeSeller = true;

        return inertia('admin/PointOfSale/Ventas/Terminal', [
            'catalog' => $catalog,
            'activeRegister' => $activeRegister,
            'activeRegisterSummary' => $registerSummary,
            'currencySymbol' => $this->getCurrencySymbol(),
            'valorDolar' => $valorDolar,
            'heldSales' => $heldSales,
            'crmBotDraft' => $crmBotDraft,
            'clientes' => $clientes,
            'empleados' => $empleados,
            'currentEmpleado' => $currentEmpleado,
            'canChangeSeller' => (bool) $canChangeSeller,
            'empresa' => $empresa ? [
                'razon_social' => $empresa->razon_social ?? $empresa->nombre ?? $empresa->nombre_comercial,
                'documento' => $empresa->documento,
                'telefono' => $empresa->telefono,
                'email' => $empresa->email,
                'direccion' => $empresa->direccion,
                'logo' => $empresa->logo ? (str_starts_with($empresa->logo, '/') || str_starts_with($empresa->logo, 'http') ? $empresa->logo : "/storage/{$empresa->logo}") : ($empresa->logo_mini ? (str_starts_with($empresa->logo_mini, '/') || str_starts_with($empresa->logo_mini, 'http') ? $empresa->logo_mini : "/storage/{$empresa->logo_mini}") : '/image/logo/5.png'),
            ] : null,
        ]);
    }

    public function updateValorDolar(Request $request)
    {
        $validated = $request->validate([
            'valor_dolar' => 'required|numeric|gt:0',
        ]);

        $user = auth()->user();
        if ($user && $user->empresa_id) {
            $empresa = Empresa::find($user->empresa_id);
            if ($empresa) {
                $empresa->update(['valor_dolar' => (float) $validated['valor_dolar']]);
            }
        }

        return back()->with('notification', [
            'type' => 'success',
            'message' => __('Valor del dólar actualizado exitosamente.'),
        ]);
    }

    public function store(SaleRequest $request, SaleService $service)
    {
        $validated = $request->validated();
        $crmBotDraft = null;
        if (! empty($validated['crm_bot_draft_id'])) {
            $crmBotDraft = CrmBotDraft::query()
                ->where('empresa_id', $request->user()->empresa_id)
                ->where('type', 'sale')
                ->whereIn('status', ['draft', 'attended'])
                ->findOrFail((int) $validated['crm_bot_draft_id']);

            foreach (($crmBotDraft->payload['items'] ?? []) as $draftLine) {
                $draftItem = $draftLine['item'] ?? [];
                $draftQuantity = (int) ($draftLine['quantity'] ?? 0);
                $isIncluded = collect($validated['items'])->contains(fn (array $saleItem) =>
                    ($saleItem['concepto_tipo'] ?? null) === ($draftItem['type'] ?? null)
                    && (int) ($saleItem['itemable_id'] ?? 0) === (int) ($draftItem['id'] ?? 0)
                    && (int) ($saleItem['cantidad'] ?? 0) >= $draftQuantity
                );
                if (! $isIncluded) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'crm_bot_draft_id' => 'Todos los artículos del borrador deben estar incluidos en la venta.',
                    ]);
                }
            }
        }

        $sale = $service->processSale($validated, auth()->id());
        if ($crmBotDraft) {
            $crmBotDraft->update([
                'status' => 'converted',
                'converted_record_id' => $sale->id,
                'status_changed_by' => $request->user()?->id,
            ]);
        }

        return back()->with('notification', [
            'type' => 'success',
            'message' => __("Venta :ticket completada exitosamente.", ['ticket' => $sale->codigo_ticket]),
            'sale' => new SaleResource($sale->load('items', 'payments', 'empleado')),
        ]);
    }

    public function index(Request $request)
    {
        $search = $request->input('search');
        $status = $request->input('status');
        $perPage = $request->input('perPage', 10);
        $scope = $request->input('scope'); // 'shift', 'today', 'all'
        $cashRegisterId = $request->input('cash_register_id');
        $empleadoId = $request->input('empleado_id');
        $dateFrom = $request->input('date_from');
        $dateTo = $request->input('date_to');

        $query = Sale::with(['user', 'items', 'payments', 'empleado']);

        if ($empleadoId && $empleadoId !== 'all') {
            $query->where('empleado_id', $empleadoId);
        }

        if ($search) {
            $query->where(function ($q) use ($search) {
                $q->where('codigo_ticket', 'like', "%{$search}%")
                  ->orWhere('cliente_nombre', 'like', "%{$search}%");
            });
        }

        if ($status !== null && $status !== '') {
            $query->where('estado', $status);
        }

        if ($dateFrom) {
            $tz = auth()->user()?->getTimezone() ?? 'America/Mexico_City';
            $start = Carbon::parse($dateFrom, $tz)->startOfDay()->setTimezone('UTC');
            $query->where('created_at', '>=', $start);
        }

        if ($dateTo) {
            $tz = auth()->user()?->getTimezone() ?? 'America/Mexico_City';
            $end = Carbon::parse($dateTo, $tz)->endOfDay()->setTimezone('UTC');
            $query->where('created_at', '<=', $end);
        }

        // Filtro por Turno / Caja en curso o Ventas de Hoy
        if ($scope === 'shift' && $cashRegisterId) {
            $query->where('cash_register_id', $cashRegisterId);
        } elseif ($scope === 'today') {
            $tz = auth()->user()?->getTimezone() ?? 'America/Mexico_City';
            $todayStart = Carbon::now($tz)->startOfDay()->setTimezone('UTC');
            $todayEnd = Carbon::now($tz)->endOfDay()->setTimezone('UTC');
            $query->whereBetween('created_at', [$todayStart, $todayEnd]);
        } elseif ($cashRegisterId && $scope !== 'all') {
            $query->where('cash_register_id', $cashRegisterId);
        }

        // Métricas de resumen para el filtro aplicado
        $totalAmount = (float) (clone $query)->where('estado', '!=', 'anulada')->sum('total');
        $totalCount = (int) (clone $query)->count();
        $totalAnuladas = (int) (clone $query)->where('estado', 'anulada')->count();

        $sales = $query->orderBy('created_at', 'desc')->paginate('500')->withQueryString();

        if (! $request->header('X-Inertia') && ($request->wantsJson() || $request->query('format') === 'json')) {
            return response()->json([
                'sales' => SaleResource::collection($sales),
                'total_amount' => $totalAmount,
                'total_count' => $totalCount,
                'total_anuladas' => $totalAnuladas,
            ]);
        }

        $user = auth()->user();
        $empresa = $user?->empresa;

        return inertia('admin/PointOfSale/Ventas/Index', [
            'sales' => SaleResource::collection($sales),
            'currencySymbol' => $this->getCurrencySymbol(),
            'empresa' => $empresa ? [
                'razon_social' => $empresa->razon_social ?? $empresa->nombre ?? $empresa->nombre_comercial,
                'documento' => $empresa->documento,
                'telefono' => $empresa->telefono,
                'email' => $empresa->email,
                'direccion' => $empresa->direccion,
                'logo' => $empresa->logo ? (str_starts_with($empresa->logo, '/') || str_starts_with($empresa->logo, 'http') ? $empresa->logo : "/storage/{$empresa->logo}") : ($empresa->logo_mini ? (str_starts_with($empresa->logo_mini, '/') || str_starts_with($empresa->logo_mini, 'http') ? $empresa->logo_mini : "/storage/{$empresa->logo_mini}") : '/image/logo/5.png'),
            ] : null,
            'filters' => $request->only(['search', 'status', 'perPage', 'scope', 'date_from', 'date_to']),
        ]);
    }

    public function show(Sale $venta)
    {
        $venta->load(['user', 'items', 'payments', 'cashRegister']);

        return inertia('admin/PointOfSale/Ventas/Show', [
            'sale' => $venta,
            'currencySymbol' => $this->getCurrencySymbol(),
        ]);
    }

    public function destroy(Sale $venta, Request $request, SaleService $service)
    {
        $user = auth()->user();

        $canDelete = $user->isSuperAdmin()
            || $user->hasRole('Administrador')
            || $user->hasRole('admin')
            || $user->hasRole('super-admin')
            || $user->id === 1
            || $user->can('ventas.anular')
            || $user->can('ventas.delete');

        if (! $canDelete) {
            if ($request->wantsJson() || $request->header('Accept') === 'application/json') {
                return response()->json([
                    'success' => false,
                    'message' => __('No cuenta con permisos autorizados para anular o eliminar ventas.'),
                ], 403);
            }

            return back()->with('notification', [
                'type' => 'error',
                'message' => __('No cuenta con permisos autorizados para anular o eliminar ventas.'),
            ]);
        }

        try {
            $service->cancelSale($venta, $user->id);

            if ($request->wantsJson() || $request->header('Accept') === 'application/json') {
                return response()->json([
                    'success' => true,
                    'message' => __("Venta :ticket anulada exitosamente y existencias revertidas.", ['ticket' => $venta->codigo_ticket]),
                ]);
            }

            return back()->with('notification', [
                'type' => 'success',
                'message' => __("Venta :ticket anulada exitosamente y existencias revertidas.", ['ticket' => $venta->codigo_ticket]),
            ]);
        } catch (\Throwable $e) {
            \Log::error('Error al anular venta: ' . $e->getMessage());

            if ($request->wantsJson() || $request->header('Accept') === 'application/json') {
                return response()->json([
                    'success' => false,
                    'message' => __('Error al anular la venta: ') . $e->getMessage(),
                ], 500);
            }

            return back()->with('notification', [
                'type' => 'error',
                'message' => __('Error al anular la venta: ') . $e->getMessage(),
            ]);
        }
    }

    // ---- Held Sales (Ventas en Espera) ----

    public function holdSale(Request $request)
    {
        $validated = $request->validate([
            'label' => 'nullable|string|max:255',
            'cliente_nombre' => 'nullable|string|max:255',
            'cart_data' => 'required|array|min:1',
        ]);

        $user = auth()->user();

        HeldSale::create([
            'empresa_id' => $user->empresa_id,
            'sucursal_id' => $user->sucursal_id,
            'user_id' => $user->id,
            'label' => $validated['label'] ?? null,
            'cliente_nombre' => $validated['cliente_nombre'] ?? 'Cliente General',
            'cart_data' => $validated['cart_data'],
        ]);

        return back()->with('notification', [
            'type' => 'success',
            'message' => __('Venta puesta en espera exitosamente.'),
        ]);
    }

    public function resumeSale(HeldSale $heldSale)
    {
        $cartData = $heldSale->cart_data;
        $clienteNombre = $heldSale->cliente_nombre;

        $heldSale->delete();

        return back()->with('notification', [
            'type' => 'success',
            'message' => __('Venta retomada.'),
        ])->with('resumedCart', [
            'cart_data' => $cartData,
            'cliente_nombre' => $clienteNombre,
        ]);
    }

    public function deleteHeldSale(HeldSale $heldSale)
    {
        $heldSale->delete();

        return back()->with('notification', [
            'type' => 'success',
            'message' => __('Venta en espera descartada.'),
        ]);
    }
}
