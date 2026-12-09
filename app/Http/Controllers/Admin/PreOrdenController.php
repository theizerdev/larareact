<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\CrmInbox\CrmBotDraft;
use App\Models\CrmInbox\CrmMessage;
use App\Models\Marca;
use App\Models\Modelo;
use App\Models\OrdenReparacion;
use App\Models\Sucursal;
use App\Services\DeviceCatalogMatcherService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class PreOrdenController extends Controller
{
    public function __construct(
        private readonly DeviceCatalogMatcherService $catalogMatcher,
    ) {}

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
            ->where('type', 'repair');

        if (! empty($sucursalId) && $sucursalId !== 'all') {
            $baseQuery->where('sucursal_id', (int) $sucursalId);
        }

        // KPI counts across all statuses (respecting sucursal filter)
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

        // Batch-load related data to avoid N+1 queries
        $sucursalNames = Sucursal::withoutGlobalScopes()
            ->where('empresa_id', $empresaId)
            ->pluck('nombre', 'id')
            ->all();

        $convertedIds = $drafts->pluck('converted_record_id')->filter()->unique()->values()->all();
        $ordenesMap = $convertedIds !== []
            ? OrdenReparacion::withoutGlobalScopes()
                ->where('empresa_id', $empresaId)
                ->whereIn('id', $convertedIds)
                ->get(['id', 'numero_orden', 'estado_orden'])
                ->keyBy('id')
            : collect();

        $conversationIds = $drafts->pluck('conversation_id')->filter()->unique()->values()->all();
        $photoCounts = $conversationIds !== []
            ? CrmMessage::query()
                ->whereIn('conversation_id', $conversationIds)
                ->where('direction', 'inbound')
                ->where('message_type', 'image')
                ->whereNotNull('media_path')
                ->selectRaw('conversation_id, COUNT(*) as total')
                ->groupBy('conversation_id')
                ->pluck('total', 'conversation_id')
                ->all()
            : [];

        $marcas = Marca::withoutGlobalScopes()
            ->where('empresa_id', $empresaId)
            ->where('estado', true)
            ->with(['modelos' => function ($q) use ($empresaId) {
                $q->withoutGlobalScopes()
                    ->where('empresa_id', $empresaId)
                    ->where('estado', true)
                    ->orderBy('nombre_comercial');
            }])
            ->orderBy('nombre')
            ->get(['id', 'nombre', 'slug']);

        $marcasById = $marcas->keyBy('id');
        $modelosById = $marcas->flatMap->modelos->keyBy('id');

        $paginator->setCollection(
            $drafts->map(function (CrmBotDraft $draft) use (
                $empresaId,
                $sucursalNames,
                $ordenesMap,
                $photoCounts,
                $marcasById,
                $modelosById,
            ) {
                $payload = is_array($draft->payload) ? $draft->payload : [];
                $rawDevice = (string) ($payload['device'] ?? '');
                $marcaId = ! empty($payload['marca_id']) ? (int) $payload['marca_id'] : null;
                $modeloId = ! empty($payload['modelo_id']) ? (int) $payload['modelo_id'] : null;

                // Validate that stored IDs still exist in catalog
                $marca = $marcaId ? $marcasById->get($marcaId) : null;
                $modelo = $modeloId ? $modelosById->get($modeloId) : null;

                $preview = null;
                if ((! $marca || ! $modelo) && $rawDevice !== '') {
                    $preview = $this->catalogMatcher->resolveDevice(
                        rawDevice: $rawDevice,
                        empresaId: $empresaId,
                        sucursalId: $draft->sucursal_id ? (int) $draft->sucursal_id : null,
                        autoCreate: false,
                    );
                }

                $orden = $draft->converted_record_id ? $ordenesMap->get($draft->converted_record_id) : null;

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
                    'device_raw' => $rawDevice,
                    'device_normalized' => (string) ($payload['device_normalized'] ?? $preview['device_normalized'] ?? $rawDevice),
                    'issue' => (string) ($payload['issue'] ?? ''),
                    'notes' => (string) ($payload['notes'] ?? ''),
                    'marca_id' => $marca?->id,
                    'marca_nombre' => $marca?->nombre ?? ($payload['marca_nombre'] ?? null),
                    'marca_match_type' => (string) ($payload['marca_match_type'] ?? ($marca ? 'exact' : 'unmatched')),
                    'modelo_id' => $modelo?->id,
                    'modelo_nombre' => $modelo?->nombre_comercial ?? ($payload['modelo_nombre'] ?? null),
                    'modelo_match_type' => (string) ($payload['modelo_match_type'] ?? ($modelo ? 'exact' : 'unmatched')),
                    'catalog_auto_created' => (bool) ($payload['catalog_auto_created'] ?? false),
                    'suggestions' => $preview['suggestions'] ?? ['marcas' => [], 'modelos' => []],
                    'photos_count' => (int) ($photoCounts[$draft->conversation_id] ?? 0),
                    'converted_record_id' => $draft->converted_record_id,
                    'converted_orden' => $orden ? [
                        'id' => $orden->id,
                        'numero_orden' => $orden->numero_orden,
                        'estado_orden' => $orden->estado_orden,
                    ] : null,
                    'status_changed_by_name' => $draft->statusChangedBy?->name,
                ];
            })
        );

        $sucursales = Sucursal::withoutGlobalScopes()
            ->where('empresa_id', $empresaId)
            ->orderBy('nombre')
            ->get(['id', 'nombre']);

        return Inertia::render('admin/PreOrdenes/Index', [
            'preOrdenes' => $paginator,
            'stats' => $stats,
            'marcas' => $marcas->map(fn (Marca $m) => [
                'id' => $m->id,
                'nombre' => $m->nombre,
                'modelos' => $m->modelos->map(fn (Modelo $mod) => [
                    'id' => $mod->id,
                    'nombre_comercial' => $mod->nombre_comercial,
                    'codigo_modelo' => $mod->codigo_modelo,
                    'marca_id' => $mod->marca_id,
                ])->values(),
            ])->values(),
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
                'message' => 'Esta pre-orden ya fue convertida en una orden de reparación.',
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

        $validated = $request->validate([
            'customer_name' => 'nullable|string|max:255',
            'customer_phone' => 'nullable|string|max:50',
            'device_raw' => 'nullable|string|max:255',
            'issue' => 'nullable|string|max:2000',
            'notes' => 'nullable|string|max:2000',
            'marca_id' => 'nullable|integer',
            'modelo_id' => 'nullable|integer',
        ]);

        $empresaId = (int) $draft->empresa_id;
        $payload = is_array($draft->payload) ? $draft->payload : [];

        if (array_key_exists('customer_name', $validated)) {
            $payload['customer_name'] = trim((string) $validated['customer_name']);
        }
        if (array_key_exists('customer_phone', $validated)) {
            $payload['customer_phone'] = trim((string) $validated['customer_phone']);
        }
        if (array_key_exists('device_raw', $validated)) {
            $payload['device'] = trim((string) $validated['device_raw']);
        }
        if (array_key_exists('issue', $validated)) {
            $payload['issue'] = trim((string) $validated['issue']);
        }
        if (array_key_exists('notes', $validated)) {
            $payload['notes'] = trim((string) $validated['notes']);
        }

        $marca = null;
        if (array_key_exists('marca_id', $validated)) {
            if (! empty($validated['marca_id'])) {
                $marca = Marca::withoutGlobalScopes()
                    ->where('empresa_id', $empresaId)
                    ->find($validated['marca_id']);
            }
            $payload['marca_id'] = $marca?->id;
            $payload['marca_nombre'] = $marca?->nombre;
            $payload['marca_match_type'] = $marca ? 'manual' : 'unmatched';
        } elseif (! empty($payload['marca_id'])) {
            $marca = Marca::withoutGlobalScopes()
                ->where('empresa_id', $empresaId)
                ->find($payload['marca_id']);
        }

        $modelo = null;
        if (array_key_exists('modelo_id', $validated)) {
            if (! empty($validated['modelo_id'])) {
                $modelo = Modelo::withoutGlobalScopes()
                    ->where('empresa_id', $empresaId)
                    ->when($marca, fn ($q) => $q->where('marca_id', $marca->id))
                    ->find($validated['modelo_id']);
            }
            $payload['modelo_id'] = $modelo?->id;
            $payload['modelo_nombre'] = $modelo?->nombre_comercial;
            $payload['modelo_match_type'] = $modelo ? 'manual' : 'unmatched';
        } elseif (! empty($payload['modelo_id'])) {
            $modelo = Modelo::withoutGlobalScopes()
                ->where('empresa_id', $empresaId)
                ->find($payload['modelo_id']);
        }

        $normalized = trim(($marca?->nombre ?? '') . ' ' . ($modelo?->nombre_comercial ?? ''));
        if ($normalized !== '') {
            $payload['device_normalized'] = $normalized;
        }

        $draft->update([
            'payload' => $payload,
            'status_changed_by' => $request->user()->id,
        ]);

        return response()->json([
            'success' => true,
            'payload' => $payload,
        ]);
    }

    public function resolveDevice(Request $request, CrmBotDraft $draft): JsonResponse
    {
        $this->authorizeDraft($request, $draft);

        $payload = is_array($draft->payload) ? $draft->payload : [];
        $rawDevice = trim((string) ($request->input('device') ?? $payload['device'] ?? ''));

        if ($rawDevice === '') {
            return response()->json([
                'message' => 'No hay texto de equipo para analizar.',
            ], 422);
        }

        $resolved = $this->catalogMatcher->resolveDevice(
            rawDevice: $rawDevice,
            empresaId: (int) $draft->empresa_id,
            sucursalId: $draft->sucursal_id ? (int) $draft->sucursal_id : null,
            autoCreate: true,
        );

        $payload = array_merge($payload, [
            'device' => $rawDevice,
            'marca_id' => $resolved['marca_id'],
            'marca_nombre' => $resolved['marca_nombre'],
            'marca_match_type' => $resolved['marca_match_type'],
            'modelo_id' => $resolved['modelo_id'],
            'modelo_nombre' => $resolved['modelo_nombre'],
            'modelo_match_type' => $resolved['modelo_match_type'],
            'device_normalized' => $resolved['device_normalized'],
            'catalog_auto_created' => $resolved['catalog_auto_created'],
        ]);

        $draft->update([
            'payload' => $payload,
            'status_changed_by' => $request->user()->id,
        ]);

        return response()->json([
            'success' => true,
            'resolved' => $resolved,
            'payload' => $payload,
        ]);
    }

    public function checkCatalog(Request $request): JsonResponse
    {
        $user = $request->user();
        $empresaId = (int) ($user?->empresa_id ?? 0);

        $validated = $request->validate([
            'device' => 'nullable|string|max:255',
            'marca_nombre' => 'nullable|string|max:120',
            'modelo_nombre' => 'nullable|string|max:150',
            'marca_id' => 'nullable|integer',
        ]);

        if (! empty($validated['device'])) {
            $preview = $this->catalogMatcher->resolveDevice(
                rawDevice: (string) $validated['device'],
                empresaId: $empresaId,
                sucursalId: $user?->sucursal_id ? (int) $user->sucursal_id : null,
                autoCreate: false,
            );

            return response()->json(['preview' => $preview]);
        }

        $marcas = Marca::withoutGlobalScopes()
            ->where('empresa_id', $empresaId)
            ->orderBy('nombre')
            ->get();

        $brandSuggestions = ! empty($validated['marca_nombre'])
            ? $this->catalogMatcher->findSimilarBrands($validated['marca_nombre'], $marcas, 5)
            : [];

        $modelSuggestions = [];
        if (! empty($validated['modelo_nombre']) && ! empty($validated['marca_id'])) {
            $modelos = Modelo::withoutGlobalScopes()
                ->where('empresa_id', $empresaId)
                ->where('marca_id', (int) $validated['marca_id'])
                ->get();
            $modelSuggestions = $this->catalogMatcher->findSimilarModels($validated['modelo_nombre'], $modelos, 5);
        }

        return response()->json([
            'canonical_marca' => ! empty($validated['marca_nombre'])
                ? $this->catalogMatcher->canonicalizeBrandName($validated['marca_nombre'])
                : null,
            'formatted_modelo' => ! empty($validated['modelo_nombre'])
                ? $this->catalogMatcher->formatModelDisplayName($validated['modelo_nombre'])
                : null,
            'brand_suggestions' => $brandSuggestions,
            'model_suggestions' => $modelSuggestions,
        ]);
    }

    public function createBrand(Request $request): JsonResponse
    {
        $user = $request->user();
        $empresaId = (int) ($user?->empresa_id ?? 0);

        $validated = $request->validate([
            'nombre' => 'required|string|min:2|max:120',
        ]);

        $marca = $this->catalogMatcher->findOrCreateBrand(
            name: $validated['nombre'],
            empresaId: $empresaId,
            sucursalId: $user?->sucursal_id ? (int) $user->sucursal_id : null,
        );

        return response()->json([
            'success' => true,
            'already_existed' => ! $marca->wasRecentlyCreated,
            'marca' => [
                'id' => $marca->id,
                'nombre' => $marca->nombre,
                'modelos' => $marca->modelos()->withoutGlobalScopes()->where('empresa_id', $empresaId)->get(['id', 'nombre_comercial', 'codigo_modelo', 'marca_id']),
            ],
        ]);
    }

    public function createModel(Request $request): JsonResponse
    {
        $user = $request->user();
        $empresaId = (int) ($user?->empresa_id ?? 0);

        $validated = $request->validate([
            'marca_id' => 'required|integer',
            'nombre_comercial' => 'required|string|min:2|max:150',
        ]);

        $marca = Marca::withoutGlobalScopes()
            ->where('empresa_id', $empresaId)
            ->findOrFail((int) $validated['marca_id']);

        $modelo = $this->catalogMatcher->findOrCreateModel(
            marca: $marca,
            modelName: $validated['nombre_comercial'],
            empresaId: $empresaId,
            sucursalId: $user?->sucursal_id ? (int) $user->sucursal_id : null,
        );

        return response()->json([
            'success' => true,
            'already_existed' => ! $modelo->wasRecentlyCreated,
            'modelo' => [
                'id' => $modelo->id,
                'nombre_comercial' => $modelo->nombre_comercial,
                'codigo_modelo' => $modelo->codigo_modelo,
                'marca_id' => $modelo->marca_id,
            ],
        ]);
    }

    private function authorizeDraft(Request $request, CrmBotDraft $draft): void
    {
        $user = $request->user();
        if (! $user || (int) $draft->empresa_id !== (int) $user->empresa_id || $draft->type !== 'repair') {
            abort(403);
        }
    }
}
