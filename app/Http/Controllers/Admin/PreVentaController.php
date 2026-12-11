<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\CrmInbox\CrmBotDraft;
use App\Models\Empresa;
use App\Models\Producto;
use App\Models\Sale;
use App\Models\Servicio;
use App\Models\Sucursal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class PreVentaController extends Controller
{
    public function index(Request $request): Response
    {
        $user = $request->user();
        $empresaId = (int) ($user?->empresa_id ?? 0);

        $status = (string) $request->input('status', 'all');
        $search = trim((string) $request->input('search', ''));
        $sucursalId = $request->input('sucursal_id');
        $dateFrom = $request->input('date_from');
        $dateTo = $request->input('date_to');
        $perPage = max(10, min(50, (int) $request->input('perPage', 15)));

        $baseQuery = CrmBotDraft::query()
            ->where('empresa_id', $empresaId)
            ->where('type', 'sale');

        if (! empty($sucursalId) && $sucursalId !== 'all') {
            $baseQuery->where('sucursal_id', (int) $sucursalId);
        }

        $statusCounts = (clone $baseQuery)
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status')
            ->all();

        $stats = [
            'total' => array_sum($statusCounts),
            'draft' => (int) ($statusCounts['draft'] ?? 0),
            'attended' => (int) ($statusCounts['attended'] ?? 0),
            'no_show' => (int) ($statusCounts['no_show'] ?? 0),
            'converted' => (int) ($statusCounts['converted'] ?? 0),
            'cancelled' => (int) ($statusCounts['cancelled'] ?? 0),
        ];

        $query = (clone $baseQuery)
            ->with(['contact', 'conversation', 'statusChangedBy:id,name']);

        if ($status !== '' && $status !== 'all') {
            $query->where('status', $status);
        }

        if ($dateFrom) {
            $query->whereDate('created_at', '>=', $dateFrom);
        }

        if ($dateTo) {
            $query->whereDate('created_at', '<=', $dateTo);
        }

        if ($search !== '') {
            $like = '%' . $search . '%';
            $query->where(function ($q) use ($like) {
                $q->whereHas('contact', function ($cq) use ($like) {
                    $cq->where('name', 'like', $like)
                        ->orWhere('phone', 'like', $like);
                })->orWhere('payload', 'like', $like);
            });
        }

        $paginator = $query->orderByDesc('created_at')
            ->paginate($perPage)
            ->withQueryString();

        $drafts = $paginator->getCollection();

        $empresa = Empresa::withoutGlobalScopes()->with('pais')->find($empresaId);
        $currencySymbol = $empresa?->pais?->simbolo_moneda ?: '$';

        $sucursalNames = Sucursal::withoutGlobalScopes()
            ->where('empresa_id', $empresaId)
            ->pluck('nombre', 'id')
            ->all();

        $convertedIds = $drafts->pluck('converted_record_id')->filter()->unique()->values()->all();
        $salesMap = $convertedIds !== []
            ? Sale::withoutGlobalScopes()
                ->where('empresa_id', $empresaId)
                ->whereIn('id', $convertedIds)
                ->get(['id', 'codigo_ticket', 'total', 'estado'])
                ->keyBy('id')
            : collect();

        $productos = Producto::withoutGlobalScopes()
            ->where('empresa_id', $empresaId)
            ->where('estado', true)
            ->orderBy('nombre_variante')
            ->get(['id', 'nombre_variante', 'sku', 'precio_venta', 'stock', 'usa_inventario', 'sucursal_id']);

        $servicios = Servicio::withoutGlobalScopes()
            ->where('empresa_id', $empresaId)
            ->where('estado', true)
            ->orderBy('nombre')
            ->get(['id', 'nombre', 'codigo', 'precio', 'sucursal_id']);

        $productosById = $productos->keyBy('id');
        $serviciosById = $servicios->keyBy('id');

        $paginator->setCollection(
            $drafts->map(function (CrmBotDraft $draft) use (
                $sucursalNames,
                $salesMap,
                $productosById,
                $serviciosById,
                $currencySymbol,
            ) {
                $payload = is_array($draft->payload) ? $draft->payload : [];
                $rawItems = is_array($payload['items'] ?? null) ? $payload['items'] : [];

                $items = [];
                $computedSubtotal = 0.0;
                $hasStockIssue = false;

                foreach ($rawItems as $line) {
                    $itemData = is_array($line['item'] ?? null) ? $line['item'] : [];
                    $type = (string) ($itemData['type'] ?? 'producto');
                    $itemId = (int) ($itemData['id'] ?? 0);
                    $quantity = max(1, (int) ($line['quantity'] ?? 1));

                    $livePrice = (float) ($itemData['price'] ?? 0);
                    $liveName = (string) ($itemData['name'] ?? 'Artículo');
                    $availableStock = null;
                    $isAvailable = true;
                    $availabilityNote = null;

                    if ($type === 'producto') {
                        /** @var ?Producto $product */
                        $product = $productosById->get($itemId);
                        if (! $product) {
                            $isAvailable = false;
                            $availabilityNote = 'Producto no encontrado o inactivo';
                        } else {
                            $liveName = $product->nombre_variante ?: ($product->sku ?: $liveName);
                            $livePrice = (float) $product->precio_venta;
                            if ($product->usa_inventario) {
                                $availableStock = (int) $product->stock;
                                if ($availableStock < $quantity) {
                                    $isAvailable = false;
                                    $availabilityNote = "Stock insuficiente ({$availableStock} disp.)";
                                }
                            }
                        }
                    } elseif ($type === 'servicio') {
                        /** @var ?Servicio $service */
                        $service = $serviciosById->get($itemId);
                        if (! $service) {
                            $isAvailable = false;
                            $availabilityNote = 'Servicio no encontrado o inactivo';
                        } else {
                            $liveName = $service->nombre;
                            $livePrice = (float) $service->precio;
                        }
                    }

                    if (! $isAvailable) {
                        $hasStockIssue = true;
                    }

                    $lineSubtotal = round($livePrice * $quantity, 2);
                    $computedSubtotal += $lineSubtotal;

                    $items[] = [
                        'type' => $type,
                        'id' => $itemId,
                        'name' => $liveName,
                        'price' => $livePrice,
                        'quantity' => $quantity,
                        'subtotal' => $lineSubtotal,
                        'stock' => $availableStock,
                        'available' => $isAvailable,
                        'availability_note' => $availabilityNote,
                    ];
                }

                $sale = $draft->converted_record_id ? $salesMap->get($draft->converted_record_id) : null;

                return [
                    'id' => $draft->id,
                    'status' => $draft->status,
                    'created_at' => $draft->created_at?->toIso8601String(),
                    'updated_at' => $draft->updated_at?->toIso8601String(),
                    'sucursal_id' => $draft->sucursal_id,
                    'sucursal_nombre' => $draft->sucursal_id ? ($sucursalNames[$draft->sucursal_id] ?? null) : null,
                    'contact_id' => $draft->contact_id,
                    'conversation_id' => $draft->conversation_id,
                    'customer_name' => (string) ($payload['customer_name'] ?? $draft->contact?->name ?? 'Cliente WhatsApp'),
                    'customer_phone' => (string) ($payload['customer_phone'] ?? $draft->contact?->phone ?? ''),
                    'notes' => (string) ($payload['notes'] ?? ''),
                    'items' => $items,
                    'subtotal' => round($computedSubtotal > 0 ? $computedSubtotal : (float) ($payload['subtotal'] ?? 0), 2),
                    'currency_symbol' => $currencySymbol,
                    'has_stock_issue' => $hasStockIssue,
                    'converted_record_id' => $draft->converted_record_id,
                    'converted_sale' => $sale ? [
                        'id' => $sale->id,
                        'codigo_ticket' => $sale->codigo_ticket,
                        'total' => (float) $sale->total,
                        'estado' => $sale->estado,
                    ] : null,
                    'status_changed_by_name' => $draft->statusChangedBy?->name,
                ];
            })
        );

        $sucursales = Sucursal::withoutGlobalScopes()
            ->where('empresa_id', $empresaId)
            ->orderBy('nombre')
            ->get(['id', 'nombre']);

        return Inertia::render('admin/PreVentas/Index', [
            'preVentas' => $paginator,
            'stats' => $stats,
            'currencySymbol' => $currencySymbol,
            'catalog' => [
                'productos' => $productos->map(fn (Producto $p) => [
                    'id' => $p->id,
                    'type' => 'producto',
                    'name' => $p->nombre_variante ?: ($p->sku ?: "Producto #{$p->id}"),
                    'code' => $p->sku,
                    'price' => (float) $p->precio_venta,
                    'stock' => $p->usa_inventario ? (int) $p->stock : null,
                ])->values(),
                'servicios' => $servicios->map(fn (Servicio $s) => [
                    'id' => $s->id,
                    'type' => 'servicio',
                    'name' => $s->nombre,
                    'code' => $s->codigo,
                    'price' => (float) $s->precio,
                    'stock' => null,
                ])->values(),
            ],
            'sucursales' => $sucursales,
            'filters' => [
                'status' => $status,
                'search' => $search,
                'sucursal_id' => $sucursalId ?: 'all',
                'date_from' => $dateFrom ?: '',
                'date_to' => $dateTo ?: '',
                'perPage' => $perPage,
            ],
        ]);
    }

    public function updateStatus(Request $request, CrmBotDraft $draft): JsonResponse
    {
        $this->authorizeDraft($request, $draft);

        $validated = $request->validate([
            'status' => 'required|in:draft,attended,no_show,cancelled',
        ]);

        if ($draft->status === 'converted') {
            return response()->json([
                'message' => 'Esta pre-venta ya fue convertida en una venta.',
            ], 422);
        }

        $draft->update([
            'status' => $validated['status'],
            'status_changed_by' => $request->user()->id,
        ]);

        return response()->json([
            'success' => true,
            'draft' => [
                'id' => $draft->id,
                'status' => $draft->status,
            ],
        ]);
    }

    public function update(Request $request, CrmBotDraft $draft): JsonResponse
    {
        $this->authorizeDraft($request, $draft);

        if ($draft->status === 'converted') {
            return response()->json([
                'message' => 'No se puede editar una pre-venta ya convertida.',
            ], 422);
        }

        $validated = $request->validate([
            'customer_name' => 'nullable|string|max:255',
            'customer_phone' => 'nullable|string|max:50',
            'notes' => 'nullable|string|max:2000',
            'items' => 'required|array|min:1',
            'items.*.type' => 'required|in:producto,servicio',
            'items.*.id' => 'required|integer',
            'items.*.quantity' => 'required|integer|min:1',
        ]);

        $empresaId = (int) $draft->empresa_id;
        $empresa = Empresa::withoutGlobalScopes()->with('pais')->find($empresaId);
        $currencySymbol = $empresa?->pais?->simbolo_moneda ?: '$';

        $normalizedLines = [];
        $subtotal = 0.0;

        foreach ($validated['items'] as $line) {
            $qty = max(1, (int) $line['quantity']);
            if ($line['type'] === 'producto') {
                $product = Producto::withoutGlobalScopes()
                    ->where('empresa_id', $empresaId)
                    ->where('estado', true)
                    ->find($line['id']);
                if (! $product) {
                    continue;
                }
                $price = (float) $product->precio_venta;
                $subtotal += round($price * $qty, 2);
                $normalizedLines[] = [
                    'item' => [
                        'type' => 'producto',
                        'id' => $product->id,
                        'name' => $product->nombre_variante ?: ($product->sku ?: "Producto #{$product->id}"),
                        'price' => $price,
                        'currency' => $currencySymbol,
                        'stock' => $product->usa_inventario ? (int) $product->stock : null,
                    ],
                    'quantity' => $qty,
                ];
            } else {
                $service = Servicio::withoutGlobalScopes()
                    ->where('empresa_id', $empresaId)
                    ->where('estado', true)
                    ->find($line['id']);
                if (! $service) {
                    continue;
                }
                $price = (float) $service->precio;
                $subtotal += round($price * $qty, 2);
                $normalizedLines[] = [
                    'item' => [
                        'type' => 'servicio',
                        'id' => $service->id,
                        'name' => $service->nombre,
                        'price' => $price,
                        'currency' => $currencySymbol,
                        'stock' => null,
                    ],
                    'quantity' => $qty,
                ];
            }
        }

        if ($normalizedLines === []) {
            return response()->json([
                'message' => 'Debes incluir al menos un producto o servicio activo.',
            ], 422);
        }

        $payload = is_array($draft->payload) ? $draft->payload : [];
        if (array_key_exists('customer_name', $validated)) {
            $payload['customer_name'] = trim((string) $validated['customer_name']);
        }
        if (array_key_exists('customer_phone', $validated)) {
            $payload['customer_phone'] = trim((string) $validated['customer_phone']);
        }
        if (array_key_exists('notes', $validated)) {
            $payload['notes'] = trim((string) $validated['notes']);
        }
        $payload['items'] = $normalizedLines;
        $payload['subtotal'] = round($subtotal, 2);

        $draft->update([
            'payload' => $payload,
            'status_changed_by' => $request->user()->id,
        ]);

        return response()->json([
            'success' => true,
            'payload' => $payload,
        ]);
    }

    private function authorizeDraft(Request $request, CrmBotDraft $draft): void
    {
        $user = $request->user();
        if (! $user || (int) $draft->empresa_id !== (int) $user->empresa_id || $draft->type !== 'sale') {
            abort(403);
        }
    }
}
