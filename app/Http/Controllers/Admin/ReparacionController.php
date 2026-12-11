<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Cliente;
use App\Models\CrmInbox\CrmBotDraft;
use App\Models\Empresa;
use App\Models\InventoryMovement;
use App\Models\Marca;
use App\Models\Modelo;
use App\Models\OrdenReparacion;
use App\Models\OrdenReparacionHistorial;
use App\Models\OrdenReparacionItem;
use App\Models\OrdenReparacionFoto;
use App\Models\Pais;
use App\Models\Producto;
use App\Models\User;
use App\Services\PostServicioChecklistService;
use App\Services\PreservicioChecklistService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;


class ReparacionController extends Controller
{
    private function getCurrencySymbol(): string
    {
        $user = auth()->user();
        if (!$user) return '$';
        $empresa = $user->empresa ?? ($user->empresa_id ? Empresa::find($user->empresa_id) : null);
        if ($empresa && $empresa->pais_id) {
            $pais = Pais::find($empresa->pais_id);
            if ($pais && !empty($pais->simbolo_moneda)) {
                return $pais->simbolo_moneda;
            }
        }
        return '$';
    }

    public function index(Request $request)
    {
        $user = auth()->user();
        $isSuperAdmin = $user && $user->isSuperAdmin();
        $isAdmin = $user && ($isSuperAdmin || $user->hasRole('Administrador') || $user->hasRole('Super Administrador') || $user->hasRole('super-admin') || $user->hasRole('Admin'));
        $isTecnicoOnly = $user && ($user->hasRole('Técnico') || $user->hasRole('tecnico') || $user->hasRole('Tecnico') || $user->hasRole('Técnico de Reparaciones'));

        $empresaId = ($isSuperAdmin && $request->filled('empresa_id')) ? (int)$request->input('empresa_id') : ($user->empresa_id ?: 1);

        $search = $request->input('search');
        $status = $request->input('status');
        $tecnicoId = $request->input('tecnico_id');
        $year = $request->input('year');
        $month = $request->input('month');
        $marcaId = $request->input('marca_id');
        $modeloId = $request->input('modelo_id');
        $categoriaId = $request->input('categoria_id');
        $from = $request->input('from') ?: $request->input('date_from');
        $to = $request->input('to') ?: $request->input('date_to');

        $empresa = $user->empresa ?? \App\Models\Empresa::find($empresaId);

        $sucursales = \App\Models\Sucursal::withoutGlobalScope('multitenancy')
            ->where('empresa_id', $empresaId)
            ->where('status', true)
            ->orderBy('nombre')
            ->get(['id', 'nombre']);

        // Determinar sucursal activa o seleccionada (permitiendo crossover entre sucursales de la misma empresa)
        $validSucursalIds = $sucursales->pluck('id')->map(fn($id) => (int)$id)->all();
        $requestedSucursal = $request->input('sucursal_id');
        $sucursalId = null;
        if ($requestedSucursal === 'all') {
            $sucursalId = 'all';
        } elseif (is_numeric($requestedSucursal)) {
            $candidateSucursalId = (int)$requestedSucursal;
            if (in_array($candidateSucursalId, $validSucursalIds, true)) {
                $sucursalId = $candidateSucursalId;
            } else {
                $sucursalId = $user->sucursal_id ? (int)$user->sucursal_id : ($sucursales->first()?->id ?? null);
            }
        } else {
            $sucursalId = $user->sucursal_id ? (int)$user->sucursal_id : ($isAdmin ? 'all' : ($sucursales->first()?->id ?? null));
        }

        $search = is_string($search) ? trim($search) : '';
        $status = $status ?: 'all';

        // Estados agrupados (incluye alias heredados de versiones anteriores)
        $statusAliases = self::listingStatusAliases();
        $deliveredStates = array_merge(
            $statusAliases[OrdenReparacion::ESTADO_ENTREGADO_REPARADO],
            $statusAliases[OrdenReparacion::ESTADO_ENTREGADO_NO_REPARADO]
        );

        // Filtros comunes (se aplican tanto al listado como a los conteos por estado)
        $folioCandidates = [];
        $applyFilters = function ($query) use (
            $sucursalId, $tecnicoId, $from, $to, $year, $month,
            $search, $marcaId, $modeloId, $categoriaId, &$folioCandidates
        ) {
            if ($sucursalId && $sucursalId !== 'all') {
                $query->where('sucursal_id', $sucursalId);
            }

            if ($tecnicoId && $tecnicoId !== 'all') {
                if ($tecnicoId === 'unassigned') {
                    $query->whereNull('tecnico_id');
                } else {
                    $query->where('tecnico_id', $tecnicoId);
                }
            }

            // Filtros de fecha (solo aplican si no se está usando el buscador)
            if ($search === '') {
                if ($from) {
                    $query->whereRaw('DATE(COALESCE(fecha_recepcion, created_at)) >= ?', [$from]);
                }
                if ($to) {
                    $query->whereRaw('DATE(COALESCE(fecha_recepcion, created_at)) <= ?', [$to]);
                }

                // Filtros alternativos por Año y Mes (si no se indicó rango específico)
                if (!$from && !$to) {
                    if ($year && $year !== 'all') {
                        $query->whereRaw('YEAR(COALESCE(fecha_recepcion, created_at)) = ?', [(int) $year]);
                    }
                    if ($month && $month !== 'all') {
                        $query->whereRaw('MONTH(COALESCE(fecha_recepcion, created_at)) = ?', [(int) $month]);
                    }
                }
            }

            if ($search !== '') {
                $folioCandidates = $this->applyListingSearch($query, $search);
            }

            if ($marcaId && $marcaId !== 'all') {
                $query->where('marca_id', $marcaId);
            }

            if ($modeloId && $modeloId !== 'all') {
                $query->where('modelo_id', $modeloId);
            }

            if ($categoriaId && $categoriaId !== 'all') {
                $categoriaObj = \App\Models\Categoria::find($categoriaId);
                $query->where(function ($q) use ($categoriaId, $categoriaObj) {
                    $q->whereHas('modelo', function ($mq) use ($categoriaId) {
                        $mq->where('categoria_id', $categoriaId);
                    });
                    if ($categoriaObj) {
                        $q->orWhere('tipo_dispositivo', $categoriaObj->nombre);
                    }
                });
            }
        };

        $query = OrdenReparacion::withoutGlobalScope('multitenancy')->with([
            'cliente',
            'marca',
            'modelo',
            'tecnico:id,name',
            'empresa',
            'sucursal',
            'items.producto',
            'items.servicio',
        ])->where('empresa_id', $empresaId);

        $applyFilters($query);

        // Vista efectiva:
        //  - 'all'        => órdenes activas en taller (sin entregadas)
        //  - 'entregados' => todas las entregadas (reparadas y no reparadas)
        //  - 'todas'      => historial completo
        //  - <estado>     => estado específico (agrupando alias heredados)
        // Si el usuario escribe una búsqueda en el buscador (folio, cliente, IMEI, etc.),
        // buscamos SIEMPRE en TODOS los estados para que aparezcan también las reparaciones entregadas.
        $effectiveStatus = ($search !== '') ? 'todas' : $status;

        if ($effectiveStatus === 'all') {
            $query->where(function ($q) use ($deliveredStates) {
                $q->whereNotIn('estado_orden', $deliveredStates)->orWhereNull('estado_orden');
            });
        } elseif ($effectiveStatus === 'entregados') {
            $query->whereIn('estado_orden', $deliveredStates);
        } elseif ($effectiveStatus !== 'todas') {
            $query->whereIn('estado_orden', $statusAliases[$effectiveStatus] ?? [$effectiveStatus]);
        }

        $perPage = (int) $request->input('perPage', 10);
        if (!in_array($perPage, [10, 25, 50, 100])) {
            $perPage = 10;
        }

        // Coincidencia exacta de folio siempre arriba
        if (!empty($folioCandidates)) {
            $placeholders = implode(',', array_fill(0, count($folioCandidates), '?'));
            $query->orderByRaw("CASE WHEN numero_orden IN ({$placeholders}) THEN 0 ELSE 1 END", $folioCandidates);
        }

        // Ordenamiento seguro (lista blanca)
        $sortBy = (string) $request->input('sortBy', '');
        $sortDir = strtolower((string) $request->input('sortDir', 'desc')) === 'asc' ? 'asc' : 'desc';
        switch ($sortBy) {
            case 'numero_orden':
                $query->orderBy('id', $sortDir);
                break;
            case 'fecha_recepcion':
                $query->orderByRaw("COALESCE(fecha_recepcion, created_at) {$sortDir}")->orderBy('id', $sortDir);
                break;
            case 'fecha_prometida':
                $query->orderByRaw("fecha_prometida IS NULL")->orderBy('fecha_prometida', $sortDir);
                break;
            case 'cliente_nombre':
            case 'estado_orden':
            case 'costo_estimado':
            case 'saldo_restante':
                $query->orderBy($sortBy, $sortDir)->orderByDesc('id');
                break;
            default:
                $sortBy = '';
                $query->orderByDesc('id');
        }

        $ordenes = $query->paginate($perPage)->withQueryString();

        // Conteo por Estados (respeta los mismos filtros que el listado, excepto el estado)
        $countsQuery = OrdenReparacion::withoutGlobalScope('multitenancy')->where('empresa_id', $empresaId);
        $applyFilters($countsQuery);

        $rawCounts = $countsQuery->select('estado_orden', DB::raw('count(*) as total'))
            ->groupBy('estado_orden')
            ->pluck('total', 'estado_orden')
            ->toArray();

        $counts = [];
        foreach ($statusAliases as $key => $aliases) {
            $counts[$key] = 0;
            foreach ($aliases as $alias) {
                $counts[$key] += (int) ($rawCounts[$alias] ?? 0);
            }
        }
        $totalTodas = array_sum(array_map('intval', $rawCounts));
        $totalEntregadas = $counts[OrdenReparacion::ESTADO_ENTREGADO_REPARADO] + $counts[OrdenReparacion::ESTADO_ENTREGADO_NO_REPARADO];
        $summary = [
            'activas' => $totalTodas - $totalEntregadas,
            'entregadas' => $totalEntregadas,
            'todas' => $totalTodas,
        ];

        $tecnicos = User::where('empresa_id', $empresaId)
            ->orderBy('name')
            ->get(['id', 'name']);

        $clientesQuery = Cliente::withoutGlobalScope('multitenancy')->where('empresa_id', $empresaId);
        if ($sucursalId && $sucursalId !== 'all') {
            $clientesQuery->where(function ($q) use ($sucursalId) {
                $q->where('sucursal_id', $sucursalId)
                  ->orWhereNull('sucursal_id');
            });
        }
        $clientes = $clientesQuery->orderBy('nombre')->get(['id', 'nombre', 'telefono', 'email']);

        $marcas = Marca::withoutGlobalScope('multitenancy')->with([
            'modelos' => function ($query) {
                $query->withoutGlobalScope('multitenancy')
                    ->whereDoesntHave('categoria', function ($cq) {
                        $cq->withoutGlobalScope('multitenancy')
                            ->where(function ($sub) {
                                $sub->whereRaw('LOWER(TRIM(nombre)) IN (?, ?)', ['display', 'displays'])
                                    ->orWhereIn('slug', ['display', 'displays']);
                            });
                    });
            },
        ])->where('empresa_id', $empresaId)->orderBy('nombre')->get();
        $modelos = Modelo::withoutGlobalScope('multitenancy')
            ->where(function ($q) use ($empresaId) {
                $q->where('empresa_id', $empresaId)
                  ->orWhereNull('empresa_id');
            })
            ->where('estado', true)
            ->whereDoesntHave('categoria', function ($cq) {
                $cq->withoutGlobalScope('multitenancy')
                    ->where(function ($sub) {
                        $sub->whereRaw('LOWER(TRIM(nombre)) IN (?, ?)', ['display', 'displays'])
                            ->orWhereIn('slug', ['display', 'displays']);
                    });
            })
            ->orderBy('nombre_comercial')
            ->get(['id', 'marca_id', 'categoria_id', 'nombre_comercial', 'codigo_modelo']);

        $categorias = \App\Models\Categoria::withoutGlobalScope('multitenancy')
            ->where(function ($q) use ($empresaId) {
                $q->where('empresa_id', $empresaId)
                  ->orWhereNull('empresa_id');
            })
            ->orderBy('nombre')
            ->get(['id', 'nombre']);

        $servicios = \App\Models\Servicio::withoutGlobalScope('multitenancy')
            ->with([
                'categoria' => fn ($q) => $q->withoutGlobalScope('multitenancy'),
                'marca' => fn ($q) => $q->withoutGlobalScope('multitenancy'),
                'modelo' => fn ($q) => $q->withoutGlobalScope('multitenancy'),
            ])
            ->where('empresa_id', $empresaId)
            ->where('estado', true)
            ->orderBy('nombre')
            ->get(['id', 'codigo', 'nombre', 'precio', 'categoria_id', 'marca_id', 'modelo_id']);

        $availableYears = OrdenReparacion::withoutGlobalScope('multitenancy')->where('empresa_id', $empresaId)
            ->when($sucursalId && $sucursalId !== 'all', fn($q) => $q->where('sucursal_id', $sucursalId))
            ->selectRaw('DISTINCT YEAR(COALESCE(fecha_recepcion, created_at)) as year')
            ->orderByDesc('year')
            ->pluck('year')
            ->filter()
            ->map(fn($y) => (string) $y)
            ->values()
            ->toArray();

        $currentYear = (string) date('Y');
        if (!in_array($currentYear, $availableYears)) {
            array_unshift($availableYears, $currentYear);
        }

        return Inertia::render('admin/Reparaciones/Index', [
            'ordenes' => $ordenes,
            'counts' => $counts,
            'summary' => $summary,
            'searchAllStates' => $status === 'all' && $search !== '',
            'tecnicos' => $tecnicos,
            'clientes' => $clientes,
            'marcas' => $marcas,
            'modelos' => $modelos,
            'categorias' => $categorias,
            'servicios' => $servicios,
            'empresa' => $empresa,
            'sucursales' => $sucursales,
            'currentSucursalId' => $sucursalId,
            'currencySymbol' => $this->getCurrencySymbol(),
            'availableYears' => $availableYears,
            'filters' => array_merge(
                $request->only(['search', 'status', 'tecnico_id', 'year', 'month', 'marca_id', 'modelo_id', 'categoria_id']),
                [
                    'perPage' => (string) $perPage,
                    'sortBy' => $sortBy,
                    'sortDir' => $sortBy ? $sortDir : '',
                    'sucursal_id' => $sucursalId !== null ? (string)$sucursalId : '',
                    'from' => $from ?: '',
                    'to' => $to ?: '',
                ]
            ),
            'isTecnicoOnly' => $isTecnicoOnly && !$isAdmin,
        ]);
    }

    /**
     * Estados del listado agrupados con sus alias heredados (valores antiguos en BD).
     *
     * @return array<string, string[]>
     */
    private static function listingStatusAliases(): array
    {
        return [
            OrdenReparacion::ESTADO_RECIBIDO => [OrdenReparacion::ESTADO_RECIBIDO],
            OrdenReparacion::ESTADO_EN_DIAGNOSTICO_PRESUPUESTO => [OrdenReparacion::ESTADO_EN_DIAGNOSTICO_PRESUPUESTO, 'en_diagnostico'],
            OrdenReparacion::ESTADO_CONFIRMACION_PRESUPUESTO => [OrdenReparacion::ESTADO_CONFIRMACION_PRESUPUESTO, 'presupuestado'],
            OrdenReparacion::ESTADO_ESPERA_REFACCION => [OrdenReparacion::ESTADO_ESPERA_REFACCION, 'esperando_repuesto'],
            OrdenReparacion::ESTADO_EN_REPARACION => [OrdenReparacion::ESTADO_EN_REPARACION],
            OrdenReparacion::ESTADO_LISTO_REPARADO => [OrdenReparacion::ESTADO_LISTO_REPARADO, 'reparado'],
            OrdenReparacion::ESTADO_LISTO_SIN_SOLUCION => [OrdenReparacion::ESTADO_LISTO_SIN_SOLUCION, 'cancelado'],
            OrdenReparacion::ESTADO_ENTREGADO_REPARADO => [OrdenReparacion::ESTADO_ENTREGADO_REPARADO, OrdenReparacion::ESTADO_ENTREGADO_FINALIZADO, 'entregado'],
            OrdenReparacion::ESTADO_ENTREGADO_NO_REPARADO => [OrdenReparacion::ESTADO_ENTREGADO_NO_REPARADO],
            OrdenReparacion::ESTADO_REINCIDENCIA_GARANTIA => [OrdenReparacion::ESTADO_REINCIDENCIA_GARANTIA, 'reincidencia'],
        ];
    }

    /**
     * Aplica la búsqueda libre del listado de reparaciones.
     *
     * Cada palabra debe coincidir con algún campo (folio, cliente, teléfono, IMEI, equipo, falla...).
     * Los folios se normalizan: "REP'123", "rep123", "REP-123", "#123" o "000123" encuentran "REP-000123".
     *
     * @return string[] Folios exactos candidatos (para priorizarlos en el orden)
     */
    private function applyListingSearch($query, string $search): array
    {
        // Normalizar apóstrofes de lectores de código de barras con teclado en español (REP'000001 -> REP-000001)
        $normalized = trim(str_replace(["'", '´', '`', '‘', '’'], '-', $search));
        $folioCandidates = [];

        // Búsqueda completa como folio
        if (preg_match('/^(?:REP)?[\s\-_#.]*0*(\d{1,9})$/i', $normalized, $m)) {
            $folioCandidates[] = 'REP-' . str_pad($m[1], 6, '0', STR_PAD_LEFT);
        }
        $folioCandidates[] = strtoupper($normalized);
        $folioCandidates = array_values(array_unique($folioCandidates));

        $tokens = preg_split('/\s+/', $normalized, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if (count($tokens) > 6) {
            $tokens = array_slice($tokens, 0, 6);
        }

        $query->where(function ($outer) use ($normalized, $folioCandidates, $tokens) {
            // 1) Coincidencia directa de folio completo
            $outer->whereIn('numero_orden', $folioCandidates)
                ->orWhere('numero_orden', 'like', '%' . addcslashes($normalized, '%_\\') . '%');

            // 2) Coincidencia por palabras (todas deben coincidir en algún campo)
            $outer->orWhere(function ($all) use ($tokens) {
                foreach ($tokens as $token) {
                    $like = '%' . addcslashes($token, '%_\\') . '%';
                    $digits = preg_replace('/\D/', '', $token);
                    $tokenFolio = preg_match('/^(?:REP)?[\-_#.]*0*(\d{1,9})$/i', $token, $tm)
                        ? 'REP-' . str_pad($tm[1], 6, '0', STR_PAD_LEFT)
                        : null;

                    $all->where(function ($q) use ($like, $digits, $tokenFolio) {
                        $q->where('numero_orden', 'like', $like)
                            ->orWhere('cliente_nombre', 'like', $like)
                            ->orWhere('cliente_telefono', 'like', $like)
                            ->orWhere('imei_serie', 'like', $like)
                            ->orWhere('marca_nombre', 'like', $like)
                            ->orWhere('modelo_nombre', 'like', $like)
                            ->orWhere('tipo_dispositivo', 'like', $like)
                            ->orWhere('color', 'like', $like)
                            ->orWhere('descripcion_falla', 'like', $like)
                            ->orWhereHas('cliente', function ($c) use ($like) {
                                $c->withoutGlobalScope('multitenancy')
                                    ->where(function ($cc) use ($like) {
                                        $cc->where('nombre', 'like', $like)
                                            ->orWhere('telefono', 'like', $like);
                                    });
                            })
                            ->orWhereHas('marca', fn ($mq) => $mq->withoutGlobalScope('multitenancy')->where('nombre', 'like', $like))
                            ->orWhereHas('modelo', fn ($mq) => $mq->withoutGlobalScope('multitenancy')->where('nombre_comercial', 'like', $like));

                        if ($tokenFolio) {
                            $q->orWhere('numero_orden', $tokenFolio);
                        }

                        // Teléfonos escritos con espacios/guiones
                        if (strlen($digits) >= 4) {
                            $q->orWhere('cliente_telefono', 'like', '%' . $digits . '%');
                        }
                    });
                }
            });
        });

        return $folioCandidates;
    }

    public function create(Request $request)
    {
        $user = auth()->user();
        $isSuperAdmin = $user && $user->isSuperAdmin();
        $empresaId = ($isSuperAdmin && $request->filled('empresa_id')) ? (int)$request->input('empresa_id') : ($user->empresa_id ?: 1);

        $sucursales = \App\Models\Sucursal::withoutGlobalScope('multitenancy')
            ->where('empresa_id', $empresaId)
            ->where('status', true)
            ->orderBy('nombre')
            ->get(['id', 'nombre']);

        $validSucursalIds = $sucursales->pluck('id')->map(fn($id) => (int)$id)->all();
        $requestedSucursalId = $request->input('sucursal_id');
        if ($requestedSucursalId && is_numeric($requestedSucursalId) && in_array((int)$requestedSucursalId, $validSucursalIds, true)) {
            $sucursalId = (int)$requestedSucursalId;
        } else {
            $sucursalId = $user->sucursal_id ? (int)$user->sucursal_id : ($sucursales->first()?->id ?? null);
        }

        $clientesQuery = Cliente::withoutGlobalScope('multitenancy')->where('empresa_id', $empresaId);
        if ($sucursalId) {
            $clientesQuery->where(function ($q) use ($sucursalId) {
                $q->where('sucursal_id', $sucursalId)
                  ->orWhereNull('sucursal_id');
            });
        }
        $clientes = $clientesQuery->orderBy('nombre')->get(['id', 'nombre', 'telefono', 'email']);

        $marcas = Marca::withoutGlobalScope('multitenancy')->with([
            'modelos' => function ($query) {
                $query->withoutGlobalScope('multitenancy')
                    ->whereDoesntHave('categoria', function ($cq) {
                        $cq->withoutGlobalScope('multitenancy')
                            ->where(function ($sub) {
                                $sub->whereRaw('LOWER(TRIM(nombre)) IN (?, ?)', ['display', 'displays'])
                                    ->orWhereIn('slug', ['display', 'displays']);
                            });
                    });
            },
        ])->where('empresa_id', $empresaId)->orderBy('nombre')->get();

        $tecnicos = User::where('empresa_id', $empresaId)
            ->orderBy('name')
            ->get(['id', 'name']);

        $categorias = \App\Models\Categoria::withoutGlobalScope('multitenancy')
            ->where(function ($q) use ($empresaId) {
                $q->where('empresa_id', $empresaId)
                  ->orWhereNull('empresa_id');
            })
            ->orderBy('nombre')
            ->get(['id', 'nombre']);

        $servicios = \App\Models\Servicio::withoutGlobalScope('multitenancy')
            ->with([
                'categoria' => fn ($q) => $q->withoutGlobalScope('multitenancy'),
                'marca' => fn ($q) => $q->withoutGlobalScope('multitenancy'),
                'modelo' => fn ($q) => $q->withoutGlobalScope('multitenancy'),
            ])
            ->where('empresa_id', $empresaId)
            ->where('estado', true)
            ->orderBy('nombre')
            ->get(['id', 'codigo', 'nombre', 'precio', 'categoria_id', 'marca_id', 'modelo_id']);

        $prefill = [
            'cliente_id' => $request->input('cliente_id'),
            'crm_contact_id' => $request->filled('crm_contact_id') ? $request->integer('crm_contact_id') : null,
            'cliente_nombre' => (string) $request->input('cliente_nombre', ''),
            'cliente_telefono' => (string) $request->input('cliente_telefono', ''),
            'dispositivo' => (string) $request->input('dispositivo', ''),
            'descripcion_falla' => (string) $request->input('descripcion_falla', ''),
            'crm_bot_draft_id' => null,
            'evidencias_fotos' => [
                'frente' => '',
                'trasero' => '',
                'borde_sup' => '',
                'borde_inf' => '',
            ],
            'crm_photos_count' => 0,
        ];

        if ($request->filled('crm_contact_id')) {
            try {
                $crmContact = \App\Models\CrmInbox\CrmContact::where('empresa_id', $empresaId)
                    ->find($request->integer('crm_contact_id'));
                if ($crmContact) {
                    $cf = $crmContact->custom_fields ?? [];
                    if ($prefill['cliente_nombre'] === '') {
                        $prefill['cliente_nombre'] = (string) ($crmContact->name ?? '');
                    }
                    if ($prefill['cliente_telefono'] === '') {
                        $prefill['cliente_telefono'] = (string) ($crmContact->phone ?? '');
                    }
                    if ($prefill['dispositivo'] === '') {
                        $prefill['dispositivo'] = (string) ($cf['cotizacion_dispositivo'] ?? '');
                    }
                    if ($prefill['descripcion_falla'] === '') {
                        $prefill['descripcion_falla'] = (string) ($cf['cotizacion_falla'] ?? '');
                    }

                    // Vincular Cliente de FixSale automáticamente si coincide por teléfono
                    if (empty($prefill['cliente_id'])) {
                        $digits = preg_replace('/\D/', '', (string) $crmContact->phone) ?: '';
                        $lastDigits = strlen($digits) > 10 ? substr($digits, -10) : $digits;
                        if (strlen($lastDigits) >= 7) {
                            $matchedCliente = Cliente::withoutGlobalScopes()
                                ->where('empresa_id', $empresaId)
                                ->where(function ($q) use ($digits, $lastDigits) {
                                    $q->where('telefono', 'like', "%{$lastDigits}%")
                                        ->orWhere('telefono', 'like', "%{$digits}%");
                                })
                                ->first(['id', 'nombre']);
                            if ($matchedCliente) {
                                $prefill['cliente_id'] = $matchedCliente->id;
                                $prefill['cliente_nombre'] = $matchedCliente->nombre;
                            }
                        }
                    }

                    // Precargar hasta 4 fotos recibidas por WhatsApp como evidencias iniciales
                    $convIdParam = $request->integer('crm_conversation_id');
                    $convIds = $convIdParam > 0
                        ? [$convIdParam]
                        : \App\Models\CrmInbox\CrmConversation::query()
                            ->where('empresa_id', $empresaId)
                            ->where('contact_id', $crmContact->id)
                            ->pluck('id')
                            ->all();

                    if ($convIds !== []) {
                        $imageMessages = \App\Models\CrmInbox\CrmMessage::query()
                            ->whereIn('conversation_id', $convIds)
                            ->where('direction', \App\Models\CrmInbox\CrmMessage::DIRECTION_INBOUND)
                            ->where('message_type', 'image')
                            ->whereNotNull('media_path')
                            ->orderByDesc('id')
                            ->limit(4)
                            ->get()
                            ->reverse()
                            ->values();

                        $slots = ['frente', 'trasero', 'borde_sup', 'borde_inf'];
                        $loadedPhotos = 0;
                        foreach ($imageMessages as $idx => $imgMsg) {
                            if (! isset($slots[$idx]) || empty($imgMsg->media_path)) {
                                continue;
                            }
                            if (\Illuminate\Support\Facades\Storage::disk('public')->exists($imgMsg->media_path)) {
                                $prefill['evidencias_fotos'][$slots[$idx]] = \Illuminate\Support\Facades\Storage::url($imgMsg->media_path);
                                $loadedPhotos++;
                            }
                        }
                        $prefill['crm_photos_count'] = $loadedPhotos;
                    }
                }
            } catch (\Throwable) {
                // silencioso si tabla crm_contacts no existe
            }
        }

        if ($request->filled('crm_bot_draft_id')) {
            $draftQuery = CrmBotDraft::query()
                ->where('empresa_id', $empresaId)
                ->where('type', 'repair')
                ->whereIn('status', ['draft', 'attended']);

            if ($request->filled('crm_contact_id')) {
                $draftQuery->where('contact_id', $request->integer('crm_contact_id'));
            }

            $draft = $draftQuery->findOrFail($request->integer('crm_bot_draft_id'));
            $draftPayload = $draft->payload ?? [];
            $prefill['crm_bot_draft_id'] = $draft->id;
            $prefill['crm_contact_id'] = $prefill['crm_contact_id'] ?? $draft->contact_id;
            $prefill['cliente_nombre'] = (string) ($draftPayload['customer_name'] ?? $prefill['cliente_nombre'] ?? '');
            $prefill['cliente_telefono'] = (string) ($draftPayload['customer_phone'] ?? $prefill['cliente_telefono'] ?? '');
            $prefill['dispositivo'] = (string) ($draftPayload['device_normalized'] ?? $draftPayload['device'] ?? $prefill['dispositivo'] ?? '');
            $prefill['descripcion_falla'] = (string) ($draftPayload['issue'] ?? $prefill['descripcion_falla'] ?? '');
            $prefill['marca_id'] = ! empty($draftPayload['marca_id']) ? (int) $draftPayload['marca_id'] : null;
            $prefill['marca_nombre'] = (string) ($draftPayload['marca_nombre'] ?? '');
            $prefill['modelo_id'] = ! empty($draftPayload['modelo_id']) ? (int) $draftPayload['modelo_id'] : null;
            $prefill['modelo_nombre'] = (string) ($draftPayload['modelo_nombre'] ?? '');

            if (! empty($draft->sucursal_id) && empty($sucursalId)) {
                $sucursalId = (int) $draft->sucursal_id;
            }
        }

        return Inertia::render('admin/Reparaciones/Create', [
            'clientes' => $clientes,
            'marcas' => $marcas,
            'tecnicos' => $tecnicos,
            'categorias' => $categorias,
            'servicios' => $servicios,
            'currencySymbol' => $this->getCurrencySymbol(),
            'sucursales' => $sucursales,
            'sucursalId' => $sucursalId,
            'prefill' => $prefill,
        ]);
    }

    public function storeCliente(Request $request)
    {
        $validated = $request->validate([
            'nombre' => 'required|string|max:255',
            'telefono' => 'nullable|string|max:50',
            'email' => 'nullable|email|max:255',
            'direccion' => 'nullable|string|max:500',
        ]);

        $user = auth()->user();
        $empresaId = $user->empresa_id;
        $sucursalId = $request->input('sucursal_id') ?? $user->sucursal_id;

        $cliente = Cliente::create(array_merge($validated, [
            'empresa_id' => $empresaId,
            'sucursal_id' => $sucursalId,
        ]));

        return response()->json([
            'success' => true,
            'cliente' => $cliente,
            'message' => __('Cliente registrado exitosamente.')
        ]);
    }

    public function storeServicio(Request $request)
    {
        $validated = $request->validate([
            'categoria_id' => 'nullable|exists:categorias,id',
            'marca_id' => 'nullable|exists:marcas,id',
            'modelo_id' => 'nullable|exists:modelos,id',
            'nombre' => 'required|string|max:255',
            'codigo' => 'nullable|string|max:100',
            'descripcion' => 'nullable|string',
            'precio' => 'nullable|numeric|min:0',
        ]);

        $validated['precio'] = $validated['precio'] ?? 0.00;

        $user = auth()->user();
        $empresaId = $user->empresa_id;
        $sucursalId = $request->input('sucursal_id') ?? $user->sucursal_id;

        $servicio = \App\Models\Servicio::create(array_merge($validated, [
            'empresa_id' => $empresaId,
            'sucursal_id' => $sucursalId,
            'estado' => true,
        ]));

        $codigo = !empty($validated['codigo'])
            ? $validated['codigo']
            : 'SRV-' . str_pad($servicio->id, 8, '0', STR_PAD_LEFT);

        $descripcion = !empty($validated['descripcion'])
            ? $validated['descripcion']
            : "Servicio {$codigo} {$servicio->nombre}";

        $servicio->update([
            'codigo' => $codigo,
            'descripcion' => $descripcion,
        ]);

        $servicio->load([
            'categoria:id,nombre',
            'marca:id,nombre',
            'modelo:id,nombre_comercial,codigo_modelo'
        ]);

        return response()->json([
            'success' => true,
            'servicio' => $servicio,
            'message' => __('Servicio registrado exitosamente.')
        ]);
    }

    public function checkImei(Request $request)
    {
        $imei = trim($request->input('imei', ''));
        if (empty($imei)) {
            return response()->json(['success' => false, 'count' => 0]);
        }

        $user = auth()->user();
        $empresaId = $user->empresa_id;
        $sucursalId = $request->input('sucursal_id') ?? $user->sucursal_id;

        $query = OrdenReparacion::withoutGlobalScope('multitenancy')
            ->where('empresa_id', $empresaId)
            ->where('imei_serie', $imei);

        if ($sucursalId && $sucursalId !== 'all') {
            $query->where('sucursal_id', $sucursalId);
        }

        $ordenesPrevias = $query->orderBy('created_at', 'desc')
            ->get(['id', 'numero_orden', 'cliente_nombre', 'marca_id', 'marca_nombre', 'modelo_id', 'modelo_nombre', 'tipo_dispositivo', 'estado_orden', 'descripcion_falla', 'fecha_recepcion']);

        // Consulta de TAC por Internet / GSMA internacional
        $onlineDevice = null;
        $cleanImei = preg_replace('/\D/', '', $imei);
        if (strlen($cleanImei) >= 8) {
            $onlineDevice = $this->lookupImeiTacOnline($cleanImei, $empresaId);
        }

        return response()->json([
            'success' => true,
            'count' => $ordenesPrevias->count(),
            'ordenes' => $ordenesPrevias,
            'ultimaOrden' => $ordenesPrevias->first(),
            'onlineDevice' => $onlineDevice,
        ]);
    }

    private function lookupImeiTacOnline(string $cleanImei, int $empresaId): ?array
    {
        $tac8 = substr($cleanImei, 0, 8);

        // 1. Intentar consultas HTTP a APIs públicas de TAC con User-Agent
        $apiUrls = [
            "https://imeidb.xyz/api/tac/{$tac8}",
            "https://tac.imeidb.xyz/api/v1/tac/{$tac8}",
        ];

        foreach ($apiUrls as $url) {
            try {
                $response = \Illuminate\Support\Facades\Http::timeout(2)
                    ->withHeaders(['User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64)'])
                    ->get($url);
                if ($response->successful()) {
                    $data = $response->json();
                    $brand = $data['brand'] ?? $data['manufacturer'] ?? null;
                    $model = $data['model'] ?? $data['name'] ?? null;
                    if (!empty($brand) && !empty($model)) {
                        return $this->matchOrCreateDeviceBrandModel($brand, $model, $empresaId);
                    }
                }
            } catch (\Throwable $e) {
                // Continuar con siguiente proveedor o fallback
            }
        }

        // 2. Base de Datos Extendida de TACs internacionales por GSMA
        $tacMap = [
            // Apple iPhone
            '35391210' => ['brand' => 'Apple', 'model' => 'iPhone 11'],
            '35391310' => ['brand' => 'Apple', 'model' => 'iPhone 11 Pro'],
            '35391410' => ['brand' => 'Apple', 'model' => 'iPhone 11 Pro Max'],
            '35304811' => ['brand' => 'Apple', 'model' => 'iPhone 12'],
            '35304911' => ['brand' => 'Apple', 'model' => 'iPhone 12 Mini'],
            '35305011' => ['brand' => 'Apple', 'model' => 'iPhone 12 Pro'],
            '35305111' => ['brand' => 'Apple', 'model' => 'iPhone 12 Pro Max'],
            '35010667' => ['brand' => 'Apple', 'model' => 'iPhone 13'],
            '35010767' => ['brand' => 'Apple', 'model' => 'iPhone 13 Mini'],
            '35010867' => ['brand' => 'Apple', 'model' => 'iPhone 13 Pro'],
            '35010967' => ['brand' => 'Apple', 'model' => 'iPhone 13 Pro Max'],
            '35896210' => ['brand' => 'Apple', 'model' => 'iPhone 14'],
            '35896211' => ['brand' => 'Apple', 'model' => 'iPhone 14 Plus'],
            '35896311' => ['brand' => 'Apple', 'model' => 'iPhone 14 Pro'],
            '35896411' => ['brand' => 'Apple', 'model' => 'iPhone 14 Pro Max'],
            '35084964' => ['brand' => 'Apple', 'model' => 'iPhone 15'],
            '35085064' => ['brand' => 'Apple', 'model' => 'iPhone 15 Plus'],
            '35085164' => ['brand' => 'Apple', 'model' => 'iPhone 15 Pro'],
            '35085264' => ['brand' => 'Apple', 'model' => 'iPhone 15 Pro Max'],

            // Samsung Galaxy
            '35284109' => ['brand' => 'Samsung', 'model' => 'Galaxy S23 Ultra'],
            '35489111' => ['brand' => 'Samsung', 'model' => 'Galaxy A54 5G'],
            '35154811' => ['brand' => 'Samsung', 'model' => 'Galaxy A14 5G'],
            '35154911' => ['brand' => 'Samsung', 'model' => 'Galaxy A24'],
            '35155011' => ['brand' => 'Samsung', 'model' => 'Galaxy A34 5G'],
            '35284209' => ['brand' => 'Samsung', 'model' => 'Galaxy S22 Ultra'],
            '35284309' => ['brand' => 'Samsung', 'model' => 'Galaxy S21 FE'],
            '35284409' => ['brand' => 'Samsung', 'model' => 'Galaxy Z Flip 5'],
            '35284509' => ['brand' => 'Samsung', 'model' => 'Galaxy Z Fold 5'],

            // Xiaomi / Redmi / Poco
            '86942104' => ['brand' => 'Xiaomi', 'model' => 'Redmi Note 12 Pro'],
            '86421505' => ['brand' => 'Xiaomi', 'model' => 'Poco X5 Pro'],
            '86591204' => ['brand' => 'Xiaomi', 'model' => 'Redmi Note 11'],
            '86591304' => ['brand' => 'Xiaomi', 'model' => 'Poco F5 5G'],
            '86591404' => ['brand' => 'Xiaomi', 'model' => 'Xiaomi 13T Pro'],

            // Motorola
            '86392004' => ['brand' => 'Motorola', 'model' => 'Moto G84 5G'],
            '86392104' => ['brand' => 'Motorola', 'model' => 'Edge 40 Neo'],
            '86392204' => ['brand' => 'Motorola', 'model' => 'Moto G54 5G'],

            // OPPO / Vivo / Honor / Realme / Infinix / Tecno
            '35921808' => ['brand' => 'OPPO', 'model' => 'Reno 8 5G'],
            '86844606' => ['brand' => 'Honor', 'model' => 'Honor X8a (CRT-LX3)'],
            '86844605' => ['brand' => 'Honor', 'model' => 'Honor X8a'],
            '86844607' => ['brand' => 'Honor', 'model' => 'Honor X8a'],
            '86114205' => ['brand' => 'Honor', 'model' => 'Honor Magic 5 Lite'],
            '86114206' => ['brand' => 'Honor', 'model' => 'Honor X7a'],
            '86749204' => ['brand' => 'Realme', 'model' => 'Realme 11 Pro+'],
            '86241505' => ['brand' => 'Vivo', 'model' => 'Vivo V29 5G'],
            '86891204' => ['brand' => 'Infinix', 'model' => 'Infinix Note 30 Pro'],
            '86991204' => ['brand' => 'Tecno', 'model' => 'Tecno Camon 20'],
        ];

        if (isset($tacMap[$tac8])) {
            $info = $tacMap[$tac8];
            return $this->matchOrCreateDeviceBrandModel($info['brand'], $info['model'], $empresaId);
        }

        // 3. Heurística por bloque de asignación de fabricante si no está en la lista específica
        if (str_starts_with($cleanImei, '35') || str_starts_with($cleanImei, '01')) {
            return $this->matchOrCreateDeviceBrandModel('Smartphone / Apple / Samsung', 'Dispositivo Móvil', $empresaId);
        } elseif (str_starts_with($cleanImei, '86')) {
            return $this->matchOrCreateDeviceBrandModel('Android / Xiaomi / Motorola', 'Dispositivo Móvil', $empresaId);
        }

        return null;
    }

    private function matchOrCreateDeviceBrandModel(string $brandName, string $modelName, int $empresaId): array
    {
        $marca = Marca::where('empresa_id', $empresaId)
            ->where('nombre', 'like', "%{$brandName}%")
            ->first();

        $modelo = null;
        if ($marca) {
            $modelo = Modelo::where('marca_id', $marca->id)
                ->where('nombre_comercial', 'like', "%{$modelName}%")
                ->first();
        }

        return [
            'brand' => $brandName,
            'model' => $modelName,
            'marca_id' => $marca ? $marca->id : null,
            'marca_nombre' => $marca ? $marca->nombre : $brandName,
            'modelo_id' => $modelo ? $modelo->id : null,
            'modelo_nombre' => $modelo ? $modelo->nombre_comercial : $modelName,
        ];
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'cliente_id' => 'nullable|exists:clientes,id',
            'crm_contact_id' => 'nullable|integer',
            'crm_bot_draft_id' => 'nullable|integer',
            'cliente_nombre' => 'required|string|max:255',
            'cliente_telefono' => 'nullable|string|max:50',
            'tipo_dispositivo' => 'required|string|max:255',
            'marca_id' => 'nullable|exists:marcas,id',
            'marca_nombre' => 'required|string|max:255',
            'modelo_id' => 'nullable|exists:modelos,id',
            'modelo_nombre' => 'required|string|max:255',
            'color' => 'nullable|string|max:100',
            'imei_serie' => 'nullable|string|max:100',
            'contrasena_patron' => 'nullable|string|max:255',
            'descripcion_falla' => 'required|string',
            'observaciones_fisicas' => 'nullable|string',
            'tecnico_id' => 'nullable|exists:landlord.users,id',
            'comision_tecnico_pct' => 'nullable|numeric|min:0|max:100',
            'costo_estimado' => 'required|numeric|min:0',
            'anticipo' => 'nullable|numeric|min:0',
            'garantia_dias' => 'nullable|integer|min:0',
            'fecha_prometida' => 'nullable|date',
            'evidencias_fotos' => 'nullable|array',
            'servicios_seleccionados' => 'nullable|array',
            'sucursal_id' => 'nullable|exists:sucursales,id',
        ]);

        $user = auth()->user();
        $empresaId = $user->empresa_id;
        $crmBotDraft = null;
        if (! empty($validated['crm_bot_draft_id'])) {
            $draftQuery = CrmBotDraft::query()
                ->where('empresa_id', $empresaId)
                ->where('type', 'repair')
                ->whereIn('status', ['draft', 'attended']);

            if (! empty($validated['crm_contact_id'])) {
                $draftQuery->where('contact_id', (int) $validated['crm_contact_id']);
            }

            $crmBotDraft = $draftQuery->findOrFail((int) $validated['crm_bot_draft_id']);
            unset($validated['crm_bot_draft_id']);
        }
        unset($validated['crm_contact_id']);
        $sucursalId = !empty($validated['sucursal_id']) ? (int) $validated['sucursal_id'] : $user->sucursal_id;

        if (!empty($validated['sucursal_id'])) {
            $targetSucursal = \App\Models\Sucursal::withoutGlobalScopes()->find($validated['sucursal_id']);
            if ($targetSucursal) {
                $sucursalId = $targetSucursal->id;
                if (!$empresaId) {
                    $empresaId = $targetSucursal->empresa_id;
                }
            }
        }

        // Generar Correlativo Folio por Empresa y Sucursal
        $lastOrder = OrdenReparacion::withoutGlobalScopes()
            ->where('empresa_id', $empresaId)
            ->when($sucursalId, fn($q) => $q->where('sucursal_id', $sucursalId))
            ->orderByDesc('id')
            ->first();

        $nextNum = 1;
        if ($lastOrder && preg_match('/(\d+)$/', $lastOrder->numero_orden, $matches)) {
            $nextNum = ((int) $matches[1]) + 1;
        }

        while (OrdenReparacion::withoutGlobalScopes()->where('empresa_id', $empresaId)->where('numero_orden', 'REP-' . str_pad($nextNum, 6, '0', STR_PAD_LEFT))->exists()) {
            $nextNum++;
        }

        $numeroOrden = 'REP-' . str_pad($nextNum, 6, '0', STR_PAD_LEFT);

        $costoEstimado = (float) $validated['costo_estimado'];
        // En recepción el anticipo se desactiva; todo cobro de anticipo se gestiona desde el módulo POS
        $anticipo = 0.00;
        $saldoRestante = $costoEstimado;

        // Remover campos que se guardan en tablas secundarias antes de crear la orden
        $serviciosSeleccionados = $validated['servicios_seleccionados'] ?? [];
        $evidenciasFotos = $validated['evidencias_fotos'] ?? [];
        unset($validated['servicios_seleccionados']);
        unset($validated['evidencias_fotos']);

        $tecnicoId = !empty($validated['tecnico_id']) ? (int) $validated['tecnico_id'] : null;
        $empleado = null;
        if ($tecnicoId) {
            $empleado = \App\Models\Empleado::withoutGlobalScope('multitenancy')
                ->where('user_id', $tecnicoId)
                ->where('empresa_id', $empresaId)
                ->first();
        }

        $comisionPct = isset($validated['comision_tecnico_pct']) && $validated['comision_tecnico_pct'] !== ''
            ? (float) $validated['comision_tecnico_pct']
            : ($empleado ? (float) $empleado->porcentaje_comision_reparacion : 0.0);

        $costoManoObra = (float) ($validated['costo_mano_obra'] ?? 0);
        $costoRepuestos = (float) ($validated['costo_repuestos'] ?? 0);
        $baseComision = ($empleado?->comision_reparacion_aplica_a === 'total_orden')
            ? $costoEstimado
            : ($costoManoObra > 0 ? $costoManoObra : max(0, $costoEstimado - $costoRepuestos));
        $comisionMonto = round($baseComision * ($comisionPct / 100), 2);

        $ordenData = array_merge($validated, [
            'empresa_id' => $empresaId,
            'sucursal_id' => $sucursalId,
            'numero_orden' => $numeroOrden,
            'estado_orden' => 'recibido',
            'tecnico_id' => $tecnicoId,
            'empleado_id' => $empleado?->id,
            'comision_tecnico_pct' => $comisionPct,
            'comision_monto' => $comisionMonto,
            'comision_estado' => $comisionMonto > 0 ? 'pendiente' : 'no_aplica',
            'costo_estimado' => $costoEstimado,
            'anticipo' => $anticipo,
            'saldo_restante' => $saldoRestante,
            'fecha_recepcion' => now(),
        ]);

        $orden = OrdenReparacion::create($ordenData);
        if ($crmBotDraft) {
            $crmBotDraft->update([
                'status' => 'converted',
                'converted_record_id' => $orden->id,
                'status_changed_by' => $user->id,
            ]);
        }

        // Registrar ingreso a la Caja Chica abierta si se especificó un anticipo de recepción
        if ($anticipo > 0) {
            try {
                $activeRegister = \App\Models\CashRegister::getActiveRegister($user);
                if ($activeRegister) {
                    $metodoPago = $request->input('metodo_pago_anticipo', 'efectivo');
                    app(\App\Services\CashRegisterService::class)->addMovement(
                        $activeRegister,
                        'inflow',
                        'anticipo_reparacion',
                        $metodoPago,
                        $anticipo,
                        "Anticipo a la orden {$numeroOrden} - Cliente: {$orden->cliente_nombre}",
                        $user->id
                    );
                }
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::error('Error registrando anticipo inicial en caja: ' . $e->getMessage());
            }
        }

        // Guardar servicios agregados desde el carrito como items de la orden
        if (!empty($serviciosSeleccionados)) {
            $totalServicios = 0;
            $hasServicioIdCol = \Illuminate\Support\Facades\Schema::hasColumn('orden_reparacion_items', 'servicio_id');

            foreach ($serviciosSeleccionados as $item) {
                $cant = (int) ($item['cantidad'] ?? 1);
                $precio = (float) ($item['precio'] ?? 0);
                $subtotal = $cant * $precio;
                $totalServicios += $subtotal;

                $itemData = [
                    'orden_id' => $orden->id,
                    'descripcion' => $item['nombre'] ?? 'Servicio de Reparación',
                    'cantidad' => $cant,
                    'precio_costo' => 0,
                    'precio_venta' => $precio,
                    'subtotal' => $subtotal,
                ];

                if ($hasServicioIdCol) {
                    $itemData['servicio_id'] = $item['servicio_id'] ?? null;
                }

                OrdenReparacionItem::create($itemData);
            }

            if ($totalServicios > 0) {
                $costoFinal = max($costoEstimado, $totalServicios);
                $orden->update([
                    'costo_mano_obra' => $totalServicios,
                    'costo_estimado' => $costoFinal,
                    'saldo_restante' => max(0, $costoFinal - $anticipo),
                ]);
            }
        }

        // Guardar evidencias fotográficas en la tabla orden_reparacion_fotos
        if (!empty($evidenciasFotos)) {
            $hasFotosTable = \Illuminate\Support\Facades\Schema::hasTable('orden_reparacion_fotos');
            if ($hasFotosTable) {
                foreach ($evidenciasFotos as $angulo => $url) {
                    if (!empty($url)) {
                        $storedUrl = $url;
                        if (str_starts_with($url, 'data:image')) {
                            try {
                                preg_match('/data:image\/(?<type>.*?);base64,(?<data>.*)/', $url, $matches);
                                $imageType = isset($matches['type']) && in_array($matches['type'], ['png', 'webp', 'jpeg', 'jpg']) ? $matches['type'] : 'jpeg';
                                $imageData = base64_decode($matches['data'] ?? '');

                                $filename = 'reparaciones/' . $orden->id . '/recepcion_' . $angulo . '_' . time() . '.' . $imageType;
                                \Illuminate\Support\Facades\Storage::disk('public')->put($filename, $imageData);
                                $storedUrl = \Illuminate\Support\Facades\Storage::url($filename);
                            } catch (\Throwable $e) {
                                \Illuminate\Support\Facades\Log::error('Error guardando evidencia fotográfica de recepción: ' . $e->getMessage());
                            }
                        }

                        OrdenReparacionFoto::create([
                            'orden_id' => $orden->id,
                            'angulo' => $angulo,
                            'url' => $storedUrl,
                            'descripcion' => "Fotografía de recepción - " . ucfirst(str_replace('_', ' ', $angulo)),
                        ]);
                    }
                }
            }
        }

        // Registro de Historial inicial
        OrdenReparacionHistorial::create([
            'orden_id' => $orden->id,
            'user_id' => $user->id,
            'estado_anterior' => null,
            'estado_nuevo' => 'recibido',
            'comentario' => 'Orden de recepción registrada.',
        ]);

        // Enviar notificaciones por WhatsApp al cliente y al técnico asociado vía microservicio Python
        $waResult = $this->sendWhatsAppNotificationsOnOrderCreation($orden);
        $notifType = 'success';
        $notifMessage = "Orden de Reparación {$numeroOrden} creada exitosamente.";

        if (! empty($waResult['sent'])) {
            $notifMessage .= ' Notificación de WhatsApp enviada al cliente.';
        } elseif (! empty($waResult['wa_url'])) {
            $notifType = 'warning';
            $notifMessage .= ' No se pudo enviar WhatsApp directo'
                . (! empty($waResult['error']) ? " ({$waResult['error']})" : '')
                . '. Se generó enlace de respaldo para WhatsApp Web.';
        }

        $redirect = redirect()->to(route('admin.reparaciones.show', $orden->id) . '?nueva=1')->with('notification', [
            'type' => $notifType,
            'message' => $notifMessage,
        ]);

        if (! empty($waResult['wa_url'])) {
            $redirect->with('whatsapp_url', $waResult['wa_url']);
        }

        return $redirect;
    }

    private function findAuthorizedOrder($reparacion): OrdenReparacion
    {
        $user = auth()->user();
        if ($reparacion instanceof OrdenReparacion) {
            $orden = $reparacion;
        } else {
            $orden = OrdenReparacion::withoutGlobalScope('multitenancy')->findOrFail($reparacion);
        }

        if ($user && !$user->isSuperAdmin() && $user->empresa_id && $orden->empresa_id && (int) $orden->empresa_id !== (int) $user->empresa_id) {
            abort(403, 'No autorizado para acceder a esta orden de reparación.');
        }

        return $orden;
    }

    public function show($id)
    {
        $reparacion = $this->findAuthorizedOrder($id);
        $relations = ['empresa', 'sucursal', 'cliente', 'marca', 'modelo', 'tecnico', 'items.producto', 'items.servicio', 'historial.user', 'sale'];
        if (\Illuminate\Support\Facades\Schema::hasTable('orden_reparacion_fotos')) {
            $relations[] = 'fotos';
        }
        $reparacion->load($relations);

        $user = auth()->user();
        $empresaId = $reparacion->empresa_id ?? $user->empresa_id;

        $empresa = \App\Models\Empresa::find($empresaId)
            ?? $reparacion->empresa
            ?? \App\Models\Empresa::find($reparacion->empresa_id);

        $productosRepuestos = Producto::where('empresa_id', $empresaId)
            ->where('tipo_producto', 'repuesto')
            ->with(['marca:id,nombre', 'modelo:id,nombre_comercial'])
            ->orderBy('nombre_variante')
            ->get(['id', 'sku', 'codigo_barras', 'nombre_variante', 'precio_venta', 'precio_compra', 'stock', 'marca_id', 'modelo_id', 'condicion', 'tipo_producto']);

        $tecnicos = User::where('empresa_id', $empresaId)->get(['id', 'name']);
        $clientes = \App\Models\Cliente::withoutGlobalScope('multitenancy')
            ->where('empresa_id', $empresaId)
            ->when($reparacion->sucursal_id, function ($q) use ($reparacion) {
                $q->where(fn($sq) => $sq->where('sucursal_id', $reparacion->sucursal_id)->orWhereNull('sucursal_id'));
            })
            ->orderBy('nombre')
            ->get(['id', 'nombre', 'telefono', 'email']);
        $marcas = Marca::withoutGlobalScope('multitenancy')->with([
            'modelos' => function ($query) {
                $query->withoutGlobalScope('multitenancy')
                    ->whereDoesntHave('categoria', function ($cq) {
                        $cq->withoutGlobalScope('multitenancy')
                            ->where(function ($sub) {
                                $sub->whereRaw('LOWER(TRIM(nombre)) IN (?, ?)', ['display', 'displays'])
                                    ->orWhereIn('slug', ['display', 'displays']);
                            });
                    });
            },
        ])->where('empresa_id', $empresaId)->orderBy('nombre')->get();
        $categorias = \App\Models\Categoria::withoutGlobalScope('multitenancy')
            ->where(function ($q) use ($empresaId) {
                $q->where('empresa_id', $empresaId)
                  ->orWhereNull('empresa_id');
            })
            ->orderBy('nombre')
            ->get(['id', 'nombre']);

        // Sucursales para el modal de configuración del checklist
        $sucursales = \App\Models\Sucursal::withoutGlobalScope('multitenancy')
            ->where('empresa_id', $empresaId)
            ->where('status', true)
            ->orderBy('nombre')
            ->get(['id', 'nombre']);

        // Checklist dinámico de post-atención para esta empresa/sucursal
        $sucursalId = $reparacion->sucursal_id ?? $user->sucursal_id;
        $checklistService = app(PostServicioChecklistService::class);
        $preservicioService = app(PreservicioChecklistService::class);

        $checklistItems = [];
        if (\Illuminate\Support\Facades\Schema::hasTable('reparacion_checklist_items')) {
            $checklistItems = $checklistService->getChecklistForBranch($empresaId, $sucursalId);
        }

        $preservicioItems = [];
        if (\Illuminate\Support\Facades\Schema::hasTable('reparacion_preservicio_items')) {
            $preservicioItems = $preservicioService->getChecklistForBranch($empresaId, $sucursalId);
        }

        return Inertia::render('admin/Reparaciones/Show', [
            'orden'              => $reparacion,
            'empresa'            => $empresa,
            'productosRepuestos' => $productosRepuestos,
            'tecnicos'           => $tecnicos,
            'clientes'           => $clientes,
            'marcas'             => $marcas,
            'categorias'         => $categorias,
            'currencySymbol'     => $this->getCurrencySymbol(),
            'sucursales'         => $sucursales,
            'checklist_items'    => $checklistItems,
            'preservicio_items'  => $preservicioItems,
        ]);
    }


    public function reportePdf(OrdenReparacion $reparacion)
    {
        $reparacion = $this->findAuthorizedOrder($reparacion);
        $relations = ['empresa', 'sucursal', 'cliente', 'marca', 'modelo', 'tecnico', 'items.producto', 'items.servicio'];
        if (\Illuminate\Support\Facades\Schema::hasTable('orden_reparacion_fotos')) {
            $relations[] = 'fotos';
        }
        $reparacion->load($relations);

        $empresa = $reparacion->empresa 
            ?? \App\Models\Empresa::find($reparacion->empresa_id) 
            ?? \App\Models\Empresa::find(auth()->user()->empresa_id);

        $sucursal = $reparacion->sucursal 
            ?? \App\Models\Sucursal::find($reparacion->sucursal_id) 
            ?? \App\Models\Sucursal::where('empresa_id', $empresa?->id)->first();

        if (class_exists(\Barryvdh\DomPDF\Facade\Pdf::class)) {
            $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('pdf.reparacion_reporte', [
                'orden' => $reparacion,
                'empresa' => $empresa,
                'sucursal' => $sucursal,
                'currencySymbol' => $this->getCurrencySymbol(),
            ])->setPaper('a4', 'portrait');

            return $pdf->stream("Reporte_Reparacion_{$reparacion->numero_orden}.pdf");
        }

        return view('pdf.reparacion_reporte', [
            'orden' => $reparacion,
            'empresa' => $empresa,
            'sucursal' => $sucursal,
            'currencySymbol' => $this->getCurrencySymbol(),
        ]);
    }

    public function updateDatos(Request $request, OrdenReparacion $reparacion)
    {
        $reparacion = $this->findAuthorizedOrder($reparacion);
        $validated = $request->validate([
            'cliente_id' => 'nullable|exists:clientes,id',
            'cliente_nombre' => 'required|string|max:255',
            'cliente_telefono' => 'nullable|string|max:50',
            'tipo_dispositivo' => 'required|string|max:255',
            'marca_id' => 'nullable|exists:marcas,id',
            'marca_nombre' => 'required|string|max:255',
            'modelo_id' => 'nullable|exists:modelos,id',
            'modelo_nombre' => 'required|string|max:255',
            'color' => 'nullable|string|max:100',
            'imei_serie' => 'nullable|string|max:100',
            'contrasena_patron' => 'nullable|string|max:255',
            'descripcion_falla' => 'required|string',
            'observaciones_fisicas' => 'nullable|string',
            'tecnico_id' => 'nullable|exists:landlord.users,id',
        ]);

        $oldMarca = $reparacion->marca_nombre;
        $oldModelo = $reparacion->modelo_nombre;
        $oldCliente = $reparacion->cliente_nombre;

        if (array_key_exists('tecnico_id', $validated)) {
            $nuevoTecnicoId = !empty($validated['tecnico_id']) ? (int) $validated['tecnico_id'] : null;
            $validated['tecnico_id'] = $nuevoTecnicoId;
            if ($nuevoTecnicoId) {
                $emp = \App\Models\Empleado::withoutGlobalScope('multitenancy')
                    ->where('user_id', $nuevoTecnicoId)
                    ->where('empresa_id', $reparacion->empresa_id)
                    ->first();
                $validated['empleado_id'] = $emp?->id;
                if ((float) $reparacion->comision_tecnico_pct <= 0 && $emp && (float) $emp->porcentaje_comision_reparacion > 0) {
                    $validated['comision_tecnico_pct'] = (float) $emp->porcentaje_comision_reparacion;
                }
            } else {
                $validated['empleado_id'] = null;
            }
        }

        $reparacion->update($validated);

        $cambios = [];
        if ($oldMarca !== $validated['marca_nombre']) {
            $cambios[] = "Marca: '{$oldMarca}' ➔ '{$validated['marca_nombre']}'";
        }
        if ($oldModelo !== $validated['modelo_nombre']) {
            $cambios[] = "Modelo: '{$oldModelo}' ➔ '{$validated['modelo_nombre']}'";
        }
        if ($oldCliente !== $validated['cliente_nombre']) {
            $cambios[] = "Cliente: '{$oldCliente}' ➔ '{$validated['cliente_nombre']}'";
        }

        $mensajeHistorial = !empty($cambios)
            ? "Se editaron los datos de la orden (" . implode(', ', $cambios) . ")"
            : "Se actualizaron los datos generales de la orden de reparación.";

        \App\Models\OrdenReparacionHistorial::create([
            'orden_id' => $reparacion->id,
            'user_id' => auth()->id(),
            'estado_anterior' => $reparacion->estado_orden,
            'estado_nuevo' => $reparacion->estado_orden,
            'comentario' => $mensajeHistorial,
        ]);

        return back()->with('notification', [
            'type' => 'success',
            'message' => __('Datos de la orden actualizados correctamente.'),
        ]);
    }

    public function uploadFotoProceso(Request $request, OrdenReparacion $reparacion)
    {
        $reparacion = $this->findAuthorizedOrder($reparacion);
        $request->validate([
            'foto' => 'required|string',
            'descripcion' => 'nullable|string|max:255',
        ]);

        $fotoData = $request->input('foto');
        $descripcion = $request->input('descripcion') ?: 'Evidencia de proceso de reparación en taller';

        $url = $fotoData;
        if (str_starts_with($fotoData, 'data:image')) {
            try {
                preg_match('/data:image\/(?<type>.*?);base64,(?<data>.*)/', $fotoData, $matches);
                $imageType = isset($matches['type']) && in_array($matches['type'], ['png', 'webp', 'jpeg', 'jpg']) ? $matches['type'] : 'jpeg';
                $imageData = base64_decode($matches['data'] ?? '');

                $filename = 'reparaciones/' . $reparacion->id . '/proceso_' . time() . '_' . uniqid() . '.' . $imageType;
                \Illuminate\Support\Facades\Storage::disk('public')->put($filename, $imageData);
                $url = \Illuminate\Support\Facades\Storage::url($filename);
            } catch (\Throwable $e) {
                $url = $fotoData;
            }
        }

        if (\Illuminate\Support\Facades\Schema::hasTable('orden_reparacion_fotos')) {
            OrdenReparacionFoto::create([
                'orden_id' => $reparacion->id,
                'angulo' => 'proceso_' . time(),
                'url' => $url,
                'descripcion' => $descripcion,
            ]);
        }

        OrdenReparacionHistorial::create([
            'orden_id' => $reparacion->id,
            'user_id' => auth()->id(),
            'estado_anterior' => $reparacion->estado_orden,
            'estado_nuevo' => $reparacion->estado_orden,
            'comentario' => "Se agregó evidencia fotográfica de reparación: '{$descripcion}'",
        ]);

        return back()->with('notification', [
            'type' => 'success',
            'message' => __('Evidencia de reparación guardada correctamente.'),
        ]);
    }

    public function deleteFoto(Request $request, OrdenReparacion $reparacion, OrdenReparacionFoto $foto)
    {
        $reparacion = $this->findAuthorizedOrder($reparacion);
        if ($foto->orden_id === $reparacion->id) {
            $foto->delete();
            return back()->with('notification', [
                'type' => 'success',
                'message' => __('Fotografía eliminada correctamente.'),
            ]);
        }
        return back()->withErrors(['message' => __('Acceso denegado.')]);
    }

    public function updateEstado(Request $request, $reparacion)
    {
        return $this->savePreservicio($request, $reparacion);
    }

    public function savePreservicio(Request $request, $reparacion)
    {
        $reparacion = $this->findAuthorizedOrder($reparacion);
        if (!\Illuminate\Support\Facades\Schema::hasColumn('ordenes_reparacion', 'contrasena_patron')) {
            \Illuminate\Support\Facades\Schema::table('ordenes_reparacion', function (\Illuminate\Database\Schema\Blueprint $table) {
                $table->string('contrasena_patron')->nullable()->after('observaciones_fisicas');
            });
        }
        if (!\Illuminate\Support\Facades\Schema::hasColumn('ordenes_reparacion', 'inspeccion_json')) {
            \Illuminate\Support\Facades\Schema::table('ordenes_reparacion', function (\Illuminate\Database\Schema\Blueprint $table) {
                $table->json('inspeccion_json')->nullable()->after('contrasena_patron');
            });
        }
        if (!\Illuminate\Support\Facades\Schema::hasColumn('ordenes_reparacion', 'post_servicio_json')) {
            \Illuminate\Support\Facades\Schema::table('ordenes_reparacion', function (\Illuminate\Database\Schema\Blueprint $table) {
                $table->json('post_servicio_json')->nullable()->after('inspeccion_json');
            });
        }

        $validated = $request->validate([
            'estado_orden' => 'nullable|string|in:recibido,en_diagnostico_presupuesto,confirmacion_presupuesto,espera_refaccion,en_reparacion,listo_reparado,listo_sin_solucion,entregado_reparado,entregado_finalizado,entregado_no_reparado,reincidencia_garantia,en_diagnostico,presupuestado,reincidencia,esperando_repuesto,reparado,entregado,cancelado',
            'comentario' => 'nullable|string',
            'tecnico_id' => 'nullable',
            'observaciones_fisicas' => 'nullable|string',
            'contrasena_patron' => 'nullable|string',
            'inspeccion_json' => 'nullable',
            'post_servicio_json' => 'nullable',
            'notificar_whatsapp' => 'nullable|boolean',
            'mensaje_whatsapp' => 'nullable|string',
        ]);

        $estadoAnterior = $reparacion->estado_orden;
        $nuevoEstado = !empty($validated['estado_orden']) ? $validated['estado_orden'] : $estadoAnterior;

        $updateData = [];
        if (!empty($validated['estado_orden'])) {
            $updateData['estado_orden'] = $nuevoEstado;
        }

        if (array_key_exists('tecnico_id', $validated)) {
            $nuevoTecnicoId = !empty($validated['tecnico_id']) ? (int) $validated['tecnico_id'] : null;
            $updateData['tecnico_id'] = $nuevoTecnicoId;
            if ($nuevoTecnicoId) {
                $emp = \App\Models\Empleado::withoutGlobalScope('multitenancy')
                    ->where('user_id', $nuevoTecnicoId)
                    ->where('empresa_id', $reparacion->empresa_id)
                    ->first();
                $updateData['empleado_id'] = $emp?->id;
                if ($reparacion->comision_tecnico_pct <= 0 && $emp && $emp->porcentaje_comision_reparacion > 0) {
                    $updateData['comision_tecnico_pct'] = (float) $emp->porcentaje_comision_reparacion;
                }
            } else {
                $updateData['empleado_id'] = null;
            }
        }

        $finalTecnicoId = $updateData['tecnico_id'] ?? $reparacion->tecnico_id;
        $finalPct = (float) ($updateData['comision_tecnico_pct'] ?? $reparacion->comision_tecnico_pct);
        if ($nuevoEstado === 'entregado_no_reparado' || $nuevoEstado === 'listo_sin_solucion') {
            // Equipos sin solución no generan comisión técnica
            $updateData['comision_monto'] = 0.00;
            $updateData['comision_estado'] = 'no_aplica';
        } elseif ($finalTecnicoId && $finalPct > 0) {
            $costoTotal = (float) ($reparacion->costo_estimado ?? 0);
            $manoObra = (float) ($reparacion->costo_mano_obra ?? 0);
            $base = $manoObra > 0 ? $manoObra : $costoTotal;
            $updateData['comision_monto'] = round($base * ($finalPct / 100), 2);
            if ($reparacion->comision_estado === 'no_aplica' || !$reparacion->comision_estado) {
                $updateData['comision_estado'] = 'pendiente';
            }
        }

        if ($request->has('observaciones_fisicas')) {
            $updateData['observaciones_fisicas'] = $request->input('observaciones_fisicas');
        }
        if ($request->has('contrasena_patron')) {
            $updateData['contrasena_patron'] = $request->input('contrasena_patron');
        }
        if ($request->has('inspeccion_json')) {
            $inspeccionVal = $request->input('inspeccion_json');
            $updateData['inspeccion_json'] = is_array($inspeccionVal) ? $inspeccionVal : json_decode($inspeccionVal, true);
        }
        if ($request->has('post_servicio_json')) {
            $postVal = $request->input('post_servicio_json');
            $postArray = is_array($postVal) ? $postVal : json_decode($postVal, true);
            $updateData['post_servicio_json'] = $postArray;

            if (!empty($postArray['fotos_post']) && is_array($postArray['fotos_post']) && \Illuminate\Support\Facades\Schema::hasTable('orden_reparacion_fotos')) {
                foreach ($postArray['fotos_post'] as $key => $fotoItem) {
                    $url = is_array($fotoItem) ? ($fotoItem['url'] ?? null) : $fotoItem;
                    if (!empty($url)) {
                        $anguloKey = is_array($fotoItem) ? ($fotoItem['angulo'] ?? "post_{$key}") : "post_{$key}";
                        OrdenReparacionFoto::create([
                            'orden_id' => $reparacion->id,
                            'angulo' => $anguloKey,
                            'url' => $url,
                            'descripcion' => "Fotografía Post-Reparación (" . ucfirst(str_replace('_', ' ', $anguloKey)) . ")",
                        ]);
                    }
                }
            }
        }

        if (in_array($nuevoEstado, ['entregado', 'entregado_finalizado', 'entregado_reparado', 'entregado_no_reparado']) && !$reparacion->fecha_entrega) {
            $updateData['fecha_entrega'] = now();
        }

        if (!empty($updateData)) {
            $reparacion->update($updateData);
        }

        // Registrar en historial si cambió el estado o si se incluyó un comentario
        if ($nuevoEstado !== $estadoAnterior || !empty($validated['comentario'])) {
            OrdenReparacionHistorial::create([
                'orden_id' => $reparacion->id,
                'user_id' => auth()->id(),
                'estado_anterior' => $estadoAnterior,
                'estado_nuevo' => $nuevoEstado,
                'comentario' => $validated['comentario'] ?? "Cambio de estado a " . ucfirst(str_replace('_', ' ', $nuevoEstado)),
            ]);
        }

        $waResult = null;
        $shouldNotifyWhatsApp = $request->has('notificar_whatsapp')
            ? $request->boolean('notificar_whatsapp')
            : true;

        if ($shouldNotifyWhatsApp && ($nuevoEstado !== $estadoAnterior || $request->filled('mensaje_whatsapp'))) {
            $customMessage = $request->input('mensaje_whatsapp');
            $waResult = $this->dispatchStatusWhatsAppNotification(
                $reparacion,
                $nuevoEstado,
                $validated['comentario'] ?? null,
                $customMessage
            );
        }

        $message = ($nuevoEstado === 'reparado' || $nuevoEstado === 'listo_reparado')
            ? 'Estado actualizado a Listo para Entregar Reparado.'
            : 'Estado actualizado exitosamente.';
        $notifType = 'success';

        if (is_array($waResult)) {
            if (! empty($waResult['sent'])) {
                $message .= ' (Notificación de WhatsApp enviada al cliente)';
            } elseif (! empty($waResult['wa_url'])) {
                $notifType = 'warning';
                $message .= ' (WhatsApp directo falló'
                    . (! empty($waResult['error']) ? ": {$waResult['error']}" : '')
                    . '. Se abrió enlace de WhatsApp Web)';
            }
        }

        $redirect = redirect()->route('admin.reparaciones.show', $reparacion->id)->with('notification', [
            'type' => $notifType,
            'message' => $message,
        ]);

        if (! empty($waResult['wa_url'])) {
            $redirect->with('whatsapp_url', $waResult['wa_url']);
        }

        return $redirect;
    }

    public function addItem(Request $request, OrdenReparacion $reparacion)
    {
        $reparacion = $this->findAuthorizedOrder($reparacion);
        $validated = $request->validate([
            'producto_id' => 'required|exists:productos,id',
            'cantidad' => 'required|integer|min:1',
        ]);

        $producto = Producto::find($validated['producto_id']);

        if (!$producto) {
            return back()->with('notification', [
                'type' => 'error',
                'message' => __('El repuesto seleccionado no pertenece al inventario de tu sucursal.'),
            ]);
        }

        if ($producto->stock < $validated['cantidad']) {
            return back()->with('notification', [
                'type' => 'error',
                'message' => "Stock insuficiente del repuesto {$producto->nombre}. Disponible: {$producto->stock}.",
            ]);
        }

        $precioVenta = (float) $producto->precio_venta;
        $precioCosto = (float) ($producto->precio_compra ?? 0);
        $cant = (int) $validated['cantidad'];
        $subtotal = $precioVenta * $cant;

        $item =OrdenReparacionItem::where('orden_id', $reparacion->id)->first();

        if($item != null)

        {
            $item->update([
                'producto_id' => $producto->id,
            ]);
        }

        // Descontar inventario
        $producto->decrement('stock', $cant);

        // Recalcular Totales
        $this->recalcularTotales($reparacion);

        return back()->with('notification', [
            'type' => 'success',
            'message' => "Repuesto {$producto->nombre} asignado a la reparación.",
        ]);
    }

    public function removeItem(OrdenReparacion $reparacion, OrdenReparacionItem $item)
    {
        $reparacion = $this->findAuthorizedOrder($reparacion);
        if ($item->producto_id) {
            $producto = Producto::withoutGlobalScope('multitenancy')->find($item->producto_id);
            if ($producto) {
                $producto->increment('stock', $item->cantidad);
            }
        }

        $item->delete();

        $this->recalcularTotales($reparacion);

        return back()->with('notification', [
            'type' => 'success',
            'message' => "Repuesto eliminado de la reparación.",
        ]);
    }

    public function updateCostos(Request $request, OrdenReparacion $reparacion)
    {
        $reparacion = $this->findAuthorizedOrder($reparacion);
        $request->merge([
            'costo_mano_obra' => str_replace(',', '.', (string) $request->input('costo_mano_obra', '0')),
            'anticipo' => str_replace(',', '.', (string) $request->input('anticipo', '0')),
        ]);

        $validated = $request->validate([
            'costo_mano_obra' => 'required|numeric|min:0',
            'anticipo' => 'nullable|numeric|min:0',
        ]);

        $reparacion->update([
            'costo_mano_obra' => (float) $validated['costo_mano_obra'],
            'anticipo' => isset($validated['anticipo']) ? (float) $validated['anticipo'] : (float) $reparacion->anticipo,
        ]);

        $reparacion->refresh();

        $this->recalcularTotales($reparacion);

        return back()->with('notification', [
            'type' => 'success',
            'message' => "Costos actualizados correctamente.",
        ]);
    }

    public function notificarWhatsApp(Request $request, $reparacion)
    {
        $reparacion = $this->findAuthorizedOrder($reparacion);
        $reparacion->loadMissing(['cliente', 'marca', 'modelo', 'empresa', 'sucursal']);

        $validated = $request->validate([
            'mensaje' => 'required|string|max:4000',
            'telefono' => 'nullable|string',
            'estado' => 'nullable|string',
        ]);

        [$whatsappService, $sucursal] = $this->resolveWhatsAppServiceForOrder($reparacion);

        $phone = ! empty($validated['telefono']) ? $validated['telefono'] : ($reparacion->cliente_telefono ?? $reparacion->cliente?->telefono);
        $targetPhone = $this->formatPhoneNumber($phone, $reparacion->empresa_id, $whatsappService);

        if (! $targetPhone) {
            return back()->with('notification', [
                'type' => 'error',
                'message' => __('El cliente no posee un número de teléfono válido para el envío.'),
            ]);
        }

        $fallbackUrl = "https://wa.me/{$targetPhone}?text=" . urlencode($validated['mensaje']);

        if ($sucursal && ! $sucursal->whatsapp_active) {
            return back()
                ->with('notification', [
                    'type' => 'error',
                    'message' => __('WhatsApp está desactivado para la sucursal :sucursal. Actívalo en Integraciones > WhatsApp.', ['sucursal' => $sucursal->nombre]),
                ])
                ->with('whatsapp_url', $fallbackUrl);
        }

        try {
            $clienteNombre = $reparacion->cliente?->nombre ?? $reparacion->cliente_nombre ?? 'Cliente';
            $result = $whatsappService->sendText(
                $targetPhone,
                $validated['mensaje'],
                [
                    'cliente' => $clienteNombre,
                    'orden' => $reparacion->numero_orden,
                    'equipo' => trim(($reparacion->marca?->nombre ?? $reparacion->marca_nombre ?? '') . ' ' . ($reparacion->modelo?->nombre_comercial ?? $reparacion->modelo_nombre ?? '')),
                ],
                true,
                null,
                [
                    'recipient_name' => $clienteNombre,
                    'typingMinSec' => 1.5,
                    'typingMaxSec' => 3.5,
                ]
            );

            $isSuccess = $this->isWhatsAppResultSuccessful($result);
            $errorMsg = is_array($result) && ! empty($result['error'])
                ? (string) $result['error']
                : __('No se pudo conectar con el servicio de WhatsApp de la sucursal.');

            OrdenReparacionHistorial::create([
                'orden_id' => $reparacion->id,
                'user_id' => auth()->id(),
                'estado_anterior' => $reparacion->estado_orden,
                'estado_nuevo' => $reparacion->estado_orden,
                'comentario' => $isSuccess
                    ? "📲 Notificación de WhatsApp enviada al cliente ({$targetPhone})"
                    : "⚠️ Falló el envío manual de WhatsApp al cliente ({$targetPhone}): {$errorMsg}",
                'mensaje_whatsapp' => $validated['mensaje'] ?? null,
            ]);

            if ($isSuccess) {
                try {
                    app(\App\Services\CrmInbox\CrmInboxService::class)->recordSystemOutboundMessage(
                        (int) $reparacion->empresa_id,
                        $reparacion->sucursal_id ? (int) $reparacion->sucursal_id : null,
                        $targetPhone,
                        $validated['mensaje'],
                        $clienteNombre,
                        is_array($result) ? $result : null,
                        [
                            'source' => 'reparacion_manual',
                            'orden_id' => $reparacion->id,
                            'numero_orden' => $reparacion->numero_orden,
                        ],
                        auth()->id()
                    );
                } catch (\Throwable) {
                    // no interrumpir la notificación manual
                }

                return back()->with('notification', [
                    'type' => 'success',
                    'message' => __('Notificación de WhatsApp enviada exitosamente al cliente.'),
                ]);
            }

            return back()
                ->with('notification', [
                    'type' => 'error',
                    'message' => __('No se pudo enviar por WhatsApp: ') . $errorMsg,
                ])
                ->with('whatsapp_url', $fallbackUrl);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('Error enviando notificación WhatsApp desde orden: ' . $e->getMessage());

            return back()
                ->with('notification', [
                    'type' => 'error',
                    'message' => __('Error al enviar notificación por WhatsApp: ') . $e->getMessage(),
                ])
                ->with('whatsapp_url', $fallbackUrl);
        }
    }

    public function update(Request $request, OrdenReparacion $reparacion)
    {
        return $this->updateCostos($request, $reparacion);
    }

    private function recalcularTotales(OrdenReparacion $reparacion)
    {
        $costoRepuestos = (float) $reparacion->items()->whereNotNull('producto_id')->sum('subtotal');
        $costoManoObra = (float) $reparacion->costo_mano_obra;
        // El total de la orden se cobra por servicio/mano de obra; los repuestos se registran aparte.
        $totalEstimado = $costoManoObra;
        $anticipo = (float) $reparacion->anticipo;
        $saldo = max(0, $totalEstimado - $anticipo);

        $reparacion->update([
            'costo_repuestos' => $costoRepuestos,
            'costo_estimado' => $totalEstimado,
            'saldo_restante' => $saldo,
        ]);
    }

    public function storeCategoria(Request $request)
    {
        $validated = $request->validate([
            'nombre' => 'required|string|max:255',
        ]);

        $user = auth()->user();
        $empresaId = $user->empresa_id;

        $categoria = \App\Models\Categoria::where('empresa_id', $empresaId)
            ->whereRaw('LOWER(nombre) = ?', [strtolower(trim($validated['nombre']))])
            ->first();

        if (!$categoria) {
            $categoria = \App\Models\Categoria::create([
                'empresa_id' => $empresaId,
                'sucursal_id' => $user->sucursal_id,
                'nombre' => trim($validated['nombre']),
                'slug' => \Illuminate\Support\Str::slug($validated['nombre']),
                'estado' => true,
            ]);
        }

        return response()->json([
            'success' => true,
            'categoria' => [
                'id' => $categoria->id,
                'nombre' => $categoria->nombre,
            ],
            'message' => "Categoría '{$categoria->nombre}' registrada exitosamente.",
        ]);
    }

    public function storeMarca(Request $request)
    {
        $validated = $request->validate([
            'nombre' => 'required|string|max:255',
        ]);

        $user = auth()->user();
        $empresaId = $user->empresa_id;

        $marcaData = [
            'empresa_id' => $empresaId,
            'sucursal_id' => $user->sucursal_id,
            'nombre' => $validated['nombre'],
            'estado' => true,
        ];

        if (\Illuminate\Support\Facades\Schema::hasColumn('marcas', 'slug')) {
            $marcaData['slug'] = \Illuminate\Support\Str::slug($validated['nombre']);
        }

        $marca = \App\Models\Marca::create($marcaData);

        $marca->setRelation('modelos', collect([]));

        return response()->json([
            'success' => true,
            'marca' => $marca,
            'message' => "Marca '{$marca->nombre}' registrada exitosamente.",
        ]);
    }

    public function storeModelo(Request $request)
    {
        $validated = $request->validate([
            'marca_id' => 'required|exists:marcas,id',
            'nombre_comercial' => 'required|string|max:255',
            'codigo_modelo' => 'nullable|string|max:255',
        ]);

        $user = auth()->user();
        $empresaId = $user->empresa_id;

        $familia = \App\Models\Familia::where('empresa_id', $empresaId)
            ->where('marca_id', $validated['marca_id'])
            ->first();

        if (!$familia) {
            $familia = \App\Models\Familia::create([
                'nombre' => 'General',
                'marca_id' => $validated['marca_id'],
                'empresa_id' => $empresaId,
                'sucursal_id' => $user->sucursal_id,
                'estado' => true,
            ]);
        }

        $categoria = \App\Models\Categoria::where('empresa_id', $empresaId)
            ->where(function ($q) {
                $q->whereRaw('LOWER(TRIM(nombre)) NOT IN (?, ?)', ['display', 'displays'])
                  ->whereNotIn('slug', ['display', 'displays']);
            })
            ->first();
        if (!$categoria) {
            $categoria = \App\Models\Categoria::create([
                'nombre' => 'General',
                'slug' => 'general',
                'empresa_id' => $empresaId,
                'sucursal_id' => $user->sucursal_id,
                'estado' => true,
            ]);
        }

        $modelo = \App\Models\Modelo::create([
            'empresa_id' => $empresaId,
            'sucursal_id' => $user->sucursal_id,
            'marca_id' => $validated['marca_id'],
            'familia_id' => $familia->id,
            'categoria_id' => $categoria->id,
            'nombre_comercial' => $validated['nombre_comercial'],
            'codigo_modelo' => $validated['codigo_modelo'] ?? null,
            'estado' => true,
        ]);

        return response()->json([
            'success' => true,
            'modelo' => $modelo,
            'message' => "Modelo '{$modelo->nombre_comercial}' registrado exitosamente.",
        ]);
    }

    public function postServicioForm(OrdenReparacion $reparacion)
    {
        $reparacion = $this->findAuthorizedOrder($reparacion);
        $relations = ['cliente', 'marca', 'modelo', 'tecnico'];
        if (\Illuminate\Support\Facades\Schema::hasTable('orden_reparacion_fotos')) {
            $relations[] = 'fotos';
        }
        $reparacion->load($relations);

        $user       = auth()->user();
        $empresaId  = $reparacion->empresa_id ?? $user->empresa_id;
        $sucursalId = $reparacion->sucursal_id ?? $user->sucursal_id;

        $sucursales = \App\Models\Sucursal::withoutGlobalScope('multitenancy')
            ->where('empresa_id', $empresaId)
            ->where('status', true)
            ->orderBy('nombre')
            ->get(['id', 'nombre']);

        $checklistItems = [];
        if (\Illuminate\Support\Facades\Schema::hasTable('reparacion_checklist_items')) {
            $checklistService = app(PostServicioChecklistService::class);
            $checklistItems   = $checklistService->getChecklistForBranch($empresaId, $sucursalId);
        }

        return Inertia::render('admin/Reparaciones/PostServicio', [
            'orden'           => $reparacion,
            'currencySymbol'  => $this->getCurrencySymbol(),
            'sucursales'      => $sucursales,
            'checklist_items' => $checklistItems,
        ]);
    }


    public function savePostServicio(Request $request, OrdenReparacion $reparacion)
    {
        $reparacion = $this->findAuthorizedOrder($reparacion);
        if (!\Illuminate\Support\Facades\Schema::hasColumn('ordenes_reparacion', 'post_servicio_json')) {
            \Illuminate\Support\Facades\Schema::table('ordenes_reparacion', function (\Illuminate\Database\Schema\Blueprint $table) {
                $table->json('post_servicio_json')->nullable()->after('inspeccion_json');
            });
        }

        $validated = $request->validate([
            'post_servicio_json' => 'required',
            'estado_orden' => 'nullable|string',
        ]);

        $postVal = $validated['post_servicio_json'];
        $postArray = is_array($postVal) ? $postVal : json_decode($postVal, true);

        $estadoAnterior = $reparacion->estado_orden;
        $updateData = [
            'post_servicio_json' => $postArray,
        ];

        if ($request->filled('estado_orden')) {
            $updateData['estado_orden'] = $request->input('estado_orden');
        } elseif (! in_array($reparacion->estado_orden, ['entregado', 'entregado_finalizado', 'entregado_reparado', 'entregado_no_reparado'])) {
            $updateData['estado_orden'] = 'listo_reparado';
        }

        $nuevoEstado = $updateData['estado_orden'] ?? $estadoAnterior;

        $reparacion->update($updateData);

        if (! empty($postArray['fotos_post']) && is_array($postArray['fotos_post']) && \Illuminate\Support\Facades\Schema::hasTable('orden_reparacion_fotos')) {
            foreach ($postArray['fotos_post'] as $key => $fotoItem) {
                $url = is_array($fotoItem) ? ($fotoItem['url'] ?? null) : $fotoItem;
                if (! empty($url)) {
                    $anguloKey = is_array($fotoItem) ? ($fotoItem['angulo'] ?? "post_{$key}") : "post_{$key}";
                    OrdenReparacionFoto::create([
                        'orden_id' => $reparacion->id,
                        'angulo' => $anguloKey,
                        'url' => $url,
                        'descripcion' => 'Fotografía Post-Reparación (' . ucfirst(str_replace('_', ' ', $anguloKey)) . ')',
                    ]);
                }
            }
        }

        OrdenReparacionHistorial::create([
            'orden_id' => $reparacion->id,
            'user_id' => auth()->id(),
            'estado_anterior' => $estadoAnterior,
            'estado_nuevo' => $nuevoEstado,
            'comentario' => 'Validación Final, Limpieza & Control de Calidad Post-Atención registrado.',
        ]);

        // Enviar notificación de WhatsApp informando el estado final (listo para retirar / reparado)
        $waResult = $this->dispatchStatusWhatsAppNotification(
            $reparacion,
            in_array($nuevoEstado, ['reparado', 'listo_reparado'], true) ? 'listo_reparado' : $nuevoEstado
        );

        $notifType = 'success';
        $notifMessage = 'Proceso de Post-Atención guardado exitosamente.';
        if (! empty($waResult['sent'])) {
            $notifMessage .= ' Notificación de WhatsApp enviada al cliente.';
        } elseif (! empty($waResult['wa_url'])) {
            $notifType = 'warning';
            $notifMessage .= ' WhatsApp directo falló'
                . (! empty($waResult['error']) ? " ({$waResult['error']})" : '')
                . '. Se generó enlace para WhatsApp Web.';
        }

        $redirect = redirect()->route('admin.reparaciones.show', $reparacion->id)
            ->with('notification', [
                'type' => $notifType,
                'message' => $notifMessage,
            ]);

        if (! empty($waResult['wa_url'])) {
            $redirect->with('whatsapp_url', $waResult['wa_url']);
        }

        return $redirect;
    }

    /**
     * Resuelve de forma segura la instancia de WhatsAppService para la sucursal de una orden.
     *
     * @return array{0: \App\Services\WhatsAppService, 1: ?\App\Models\Sucursal}
     */
    private function resolveWhatsAppServiceForOrder(OrdenReparacion $orden): array
    {
        $sucursal = null;
        if (! empty($orden->sucursal_id)) {
            $sucursal = \App\Models\Sucursal::withoutGlobalScopes()
                ->with(['empresa.pais', 'paisTelefono'])
                ->find($orden->sucursal_id);
        } elseif ($orden->relationLoaded('sucursal') && $orden->sucursal) {
            $sucursal = $orden->sucursal;
        }

        if ($sucursal) {
            $service = \App\Services\WhatsAppService::forSucursal($sucursal);

            return [$service, $sucursal];
        }

        $empresaId = $orden->empresa_id ?? (auth()->user()?->empresa_id ?: 1);
        $service = \App\Services\WhatsAppService::forCompany($empresaId);

        return [$service, $service->getSucursal()];
    }

    /**
     * Evalúa estrictamente si la respuesta del motor Python de WhatsApp fue exitosa.
     */
    private function isWhatsAppResultSuccessful(?array $result): bool
    {
        if (! is_array($result)) {
            return false;
        }

        if (array_key_exists('success', $result)) {
            return (bool) $result['success'];
        }

        return ! empty($result['messageId']) || ! empty($result['jobId']);
    }

    /**
     * Envía automáticamente notificación de WhatsApp al cliente cuando cambia el estado de una reparación.
     * Retorna el enlace fallback wa.me únicamente si el envío directo falló.
     */
    public function sendWhatsAppNotificationOnStatusChanged(
        OrdenReparacion $orden,
        string $nuevoEstado,
        ?string $comentario = null,
        ?string $customMessage = null
    ): ?string {
        $result = $this->dispatchStatusWhatsAppNotification($orden, $nuevoEstado, $comentario, $customMessage);

        return $result['wa_url'] ?? null;
    }

    /**
     * Despacha notificación de cambio de estado vía motor Python (modo directo humanizado sync=true)
     * y devuelve un resultado estructurado con estado real de entrega.
     *
     * @return array{sent: bool, skipped: bool, wa_url: ?string, error: ?string}
     */
    private function dispatchStatusWhatsAppNotification(
        OrdenReparacion $orden,
        string $nuevoEstado,
        ?string $comentario = null,
        ?string $customMessage = null
    ): array {
        $targetPhone = null;
        $mensaje = null;

        try {
            [$whatsappService, $sucursal] = $this->resolveWhatsAppServiceForOrder($orden);

            if ($sucursal && ! $sucursal->whatsapp_active) {
                \Illuminate\Support\Facades\Log::info("WhatsApp desactivado para sucursal #{$sucursal->id}; omitiendo notificación de orden #{$orden->numero_orden}.");

                return ['sent' => false, 'skipped' => true, 'wa_url' => null, 'error' => null];
            }

            $orden->loadMissing(['cliente', 'marca', 'modelo', 'tecnico', 'empresa']);

            $phone = ! empty($orden->cliente_telefono) ? $orden->cliente_telefono : ($orden->cliente?->telefono);
            if (! $phone && $orden->cliente_id) {
                $clienteModel = \App\Models\Cliente::find($orden->cliente_id);
                if ($clienteModel && ! empty($clienteModel->telefono)) {
                    $phone = $clienteModel->telefono;
                }
            }

            $targetPhone = $this->formatPhoneNumber($phone, $orden->empresa_id, $whatsappService);
            if (! $targetPhone) {
                \Illuminate\Support\Facades\Log::info("No se envió WhatsApp por cambio de estado en orden #{$orden->numero_orden}: el cliente no posee teléfono.");

                return ['sent' => false, 'skipped' => true, 'wa_url' => null, 'error' => null];
            }

            $mensaje = ! empty($customMessage)
                ? $customMessage
                : $this->generateStatusWhatsAppMessage($orden, $nuevoEstado, $comentario);

            if ($nuevoEstado === 'confirmacion_presupuesto' && empty($customMessage) && ! str_contains(strtoupper($mensaje), 'APROBAR')) {
                $mensaje .= "\n\n💬 También puedes responder directamente *APROBAR* o *RECHAZAR* por este chat.";
            }

            $clienteNombre = $orden->cliente?->nombre ?: ($orden->cliente_nombre ?: 'Cliente');
            $variables = [
                'cliente' => $clienteNombre,
                'orden' => $orden->numero_orden,
                'equipo' => trim(($orden->marca?->nombre ?: ($orden->marca_nombre ?: '')) . ' ' . ($orden->modelo?->nombre_comercial ?: ($orden->modelo_nombre ?: ''))),
            ];

            // Modo directo (sync=true): entrega inmediata con simulación humana y confirmación real del motor Python
            $result = $whatsappService->sendText(
                $targetPhone,
                $mensaje,
                $variables,
                true,
                null,
                [
                    'recipient_name' => $clienteNombre,
                    'typingMinSec' => 1.5,
                    'typingMaxSec' => 3.5,
                ]
            );

            $isSuccess = $this->isWhatsAppResultSuccessful($result);
            $errorMsg = is_array($result) && ! empty($result['error'])
                ? (string) $result['error']
                : 'No se pudo conectar con la instancia de WhatsApp.';

            // Registrar en historial el resultado real de la notificación
            \App\Models\OrdenReparacionHistorial::create([
                'orden_id' => $orden->id,
                'user_id' => auth()->id(),
                'estado_anterior' => $orden->estado_orden,
                'estado_nuevo' => $nuevoEstado,
                'comentario' => $isSuccess
                    ? "📲 Notificación de WhatsApp enviada automáticamente al cliente ({$targetPhone}) para estado: " . ucfirst(str_replace('_', ' ', $nuevoEstado))
                    : "⚠️ Falló el envío automático de WhatsApp al cliente ({$targetPhone}): {$errorMsg}",
                'mensaje_whatsapp' => $mensaje,
            ]);

            if ($isSuccess) {
                try {
                    app(\App\Services\CrmInbox\CrmInboxService::class)->recordSystemOutboundMessage(
                        (int) $orden->empresa_id,
                        $orden->sucursal_id ? (int) $orden->sucursal_id : null,
                        $targetPhone,
                        $mensaje,
                        $clienteNombre,
                        is_array($result) ? $result : null,
                        [
                            'source' => 'reparacion_status',
                            'orden_id' => $orden->id,
                            'numero_orden' => $orden->numero_orden,
                            'estado_orden' => $nuevoEstado,
                        ],
                        auth()->id()
                    );
                } catch (\Throwable) {
                    // no interrumpir flujo de cambio de estado
                }

                return ['sent' => true, 'skipped' => false, 'wa_url' => null, 'error' => null];
            }

            // Fallback: enlace directo a WhatsApp Web si el motor Python no pudo entregarlo
            return [
                'sent' => false,
                'skipped' => false,
                'wa_url' => "https://wa.me/{$targetPhone}?text=" . urlencode($mensaje),
                'error' => $errorMsg,
            ];
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error("Error enviando WhatsApp por cambio de estado en orden #{$orden->numero_orden}: " . $e->getMessage());

            return [
                'sent' => false,
                'skipped' => false,
                'wa_url' => (! empty($targetPhone) && ! empty($mensaje))
                    ? "https://wa.me/{$targetPhone}?text=" . urlencode($mensaje)
                    : null,
                'error' => $e->getMessage(),
            ];
        }
    }

    /**
     * Genera la plantilla de mensaje de WhatsApp según el estado de la orden.
     */
    public function generateStatusWhatsAppMessage(OrdenReparacion $orden, string $estado, ?string $comentario = null): string
    {
        $orden->loadMissing(['cliente', 'marca', 'modelo', 'tecnico', 'empresa']);
        $empresa = $orden->empresa ?? \App\Models\Empresa::find($orden->empresa_id ?? 1);
        $empresaId = $orden->empresa_id ?? ($empresa?->id ?? 1);
        $empName = $empresa?->razon_social ?: ($empresa?->nombre ?: ($empresa?->nombre_comercial ?: 'FixSale'));

        $clientName = $orden->cliente?->nombre ?: ($orden->cliente_nombre ?: 'Estimado(a) Cliente');
        $marcaNombre = $orden->marca?->nombre ?: ($orden->marca_nombre ?: '');
        $modeloNombre = $orden->modelo?->nombre_comercial ?: ($orden->modelo_nombre ?: '');
        $deviceName = trim("{$marcaNombre} {$modeloNombre}") ?: 'Equipo';
        $currSym = $this->getCurrencySymbol();
        $costoEstimado = number_format((float) ($orden->costo_estimado ?? 0), 2);
        $anticipo = number_format((float) ($orden->anticipo ?? 0), 2);
        $saldo = number_format((float) ($orden->saldo_restante ?? 0), 2);
        $garantia = $orden->garantia_dias ?: 30;
        $fecha = $orden->fecha_recepcion ? $orden->fecha_recepcion->format('d/m/Y') : now()->format('d/m/Y');
        $trackingUrl = url("/reparacion/{$empresaId}/consultar?orden={$orden->numero_orden}");
        $falla = $orden->descripcion_falla ?: 'Revisión técnica general';

        switch ($estado) {
            case 'recibido':
                return "👋 Hola *{$clientName}*, le saludamos de *{$empName}*.\n\n"
                    . "📱 Hemos recibido su equipo *{$deviceName}* (Orden *{$orden->numero_orden}*).\n"
                    . "*Falla reportada:* {$falla}\n"
                    . "*Fecha de ingreso:* {$fecha}\n\n"
                    . "Nuestro equipo técnico iniciará la revisión y diagnóstico a la brevedad.\n\n"
                    . "🔎 Consulte el avance en vivo aquí:\n{$trackingUrl}";

            case 'en_diagnostico_presupuesto':
            case 'en_diagnostico':
                return "🔍 Hola *{$clientName}*, su equipo *{$deviceName}* (Orden *{$orden->numero_orden}*) se encuentra en fase de *DIAGNÓSTICO TÉCNICO Y PRESUPUESTO*.\n\n"
                    . "🛠️ Estamos evaluando componentes y costos para brindarle una cotización transparente.\n\n"
                    . "🔎 Seguimiento en vivo:\n{$trackingUrl}";

            case 'confirmacion_presupuesto':
            case 'presupuestado':
                return "💵 Hola *{$clientName}*, tenemos listo el presupuesto para su equipo *{$deviceName}* (Orden *{$orden->numero_orden}*).\n\n"
                    . "💰 *Presupuesto Total:* *{$currSym}{$costoEstimado}*\n"
                    . "💳 *Anticipo abonado:* *{$currSym}{$anticipo}*\n"
                    . "🏷️ *Saldo pendiente:* *{$currSym}{$saldo}*\n\n"
                    . "Por favor revise y apruebe o rechace su presupuesto directamente en nuestro portal web:\n"
                    . "👉 {$trackingUrl}\n\n"
                    . "O responda a este mensaje para confirmar y proceder con la reparación.";

            case 'espera_refaccion':
            case 'esperando_repuesto':
                return "📦 Hola *{$clientName}*, le informamos sobre su orden *{$orden->numero_orden}* (*{$deviceName}*):\n\n"
                    . "El equipo se encuentra en *ESPERA DE REFACCIONES / REPUESTOS* para garantizar una reparación con repuestos de óptima calidad.\n\n"
                    . "En cuanto recibamos las piezas continuaremos con la intervención técnica.\n"
                    . "🔎 Consulte el estado en vivo: {$trackingUrl}";

            case 'en_reparacion':
                return "🛠️ Hola *{$clientName}*, le informamos que su equipo *{$deviceName}* (Orden *{$orden->numero_orden}*) está *EN PROCESO DE REPARACIÓN ACTIVA* en nuestro laboratorio técnico.\n\n"
                    . "Le avisaremos apenas concluyan las pruebas de control de calidad.\n"
                    . "🔎 Seguimiento: {$trackingUrl}";

            case 'listo_reparado':
            case 'reparado':
                return "🟢 ¡Buenas noticias *{$clientName}*! Su equipo *{$deviceName}* (Orden *{$orden->numero_orden}*) ha sido *REPARADO EXITOSAMENTE* y superó las pruebas de calidad.\n\n"
                    . "🎉 Ya puede pasar a retirarlo por nuestra sucursal.\n"
                    . "💰 *Saldo a liquidar:* *{$currSym}{$saldo}*\n"
                    . "🛡️ *Garantía del servicio:* {$garantia} días\n\n"
                    . "📌 Detalles y ubicación: {$trackingUrl}\n"
                    . "¡Le esperamos!";

            case 'listo_sin_solucion':
            case 'cancelado':
                return "📋 Hola *{$clientName}*, le informamos que su equipo *{$deviceName}* (Orden *{$orden->numero_orden}*) se encuentra disponible para retiro en sucursal como *SIN SOLUCIÓN / CANCELADO*.\n\n"
                    . "🏢 Puede pasar a retirarlo en nuestro horario habitual.\n"
                    . "💰 *Saldo pendiente:* *{$currSym}{$saldo}*\n\n"
                    . "📌 Detalles de su orden: {$trackingUrl}";

            case 'entregado_reparado':
            case 'entregado_finalizado':
            case 'entregado':
                return "✅ ¡Gracias por su preferencia *{$clientName}*! Su orden *{$orden->numero_orden}* (*{$deviceName}*) ha sido *ENTREGADA REPARADA* con éxito.\n\n"
                    . "🛡️ Su servicio cuenta con *{$garantia} días de garantía*.\n\n"
                    . "📄 Puede consultar o descargar su comprobante aquí:\n{$trackingUrl}\n\n"
                    . "¡Gracias por confiar en *{$empName}*!";

            case 'entregado_no_reparado':
                return "📋 Hola *{$clientName}*, le confirmamos la entrega de su equipo *{$deviceName}* (Orden *{$orden->numero_orden}*) con estatus *ENTREGADO NO REPARADO (SIN SOLUCIÓN)*.\n\n"
                    . "Lamentamos no haber podido darle solución en esta ocasión. Agradecemos su confianza.\n\n"
                    . "📄 Detalles de su orden: {$trackingUrl}";

            case 'reincidencia_garantia':
            case 'reincidencia':
                return "🔄 Hola *{$clientName}*, hemos recibido su equipo *{$deviceName}* (Orden *{$orden->numero_orden}*) por concepto de *REINCIDENCIA / APLICACIÓN DE GARANTÍA*.\n\n"
                    . "Nuestro equipo técnico dará prioridad a la revisión de su caso para brindarle una solución oportuna.\n\n"
                    . "🔎 Consulte el estado en vivo: {$trackingUrl}";

            default:
                $nombreEstado = ucfirst(str_replace('_', ' ', $estado));
                return "Hola *{$clientName}*, le saludamos de *{$empName}* respecto a su orden *{$orden->numero_orden}* ({$deviceName}).\n\n"
                    . "Estado actual: *{$nombreEstado}*.\n"
                    . "Seguimiento: {$trackingUrl}";
        }
    }

    /**
     * Envía las notificaciones de creación de orden al cliente y técnico vía microservicio Python.
     *
     * @return array{sent: bool, skipped: bool, wa_url: ?string, error: ?string}
     */
    private function sendWhatsAppNotificationsOnOrderCreation(OrdenReparacion $orden): array
    {
        $clientePhone = null;
        $mensajeCliente = null;

        try {
            $user = auth()->user();
            $empresaId = $orden->empresa_id ?? ($user ? $user->empresa_id : 1);
            [$whatsappService, $sucursal] = $this->resolveWhatsAppServiceForOrder($orden);

            if ($sucursal && ! $sucursal->whatsapp_active) {
                return ['sent' => false, 'skipped' => true, 'wa_url' => null, 'error' => null];
            }

            $currencySymbol = $this->getCurrencySymbol();

            $waUrlCliente = null;
            $clienteSent = false;
            $clienteError = null;
            $engineReachable = true;

            // 1. Notificación al Cliente
            $rawClientePhone = $orden->cliente_telefono;
            if (! $rawClientePhone && $orden->cliente_id) {
                $clienteModel = \App\Models\Cliente::find($orden->cliente_id);
                if ($clienteModel && ! empty($clienteModel->telefono)) {
                    $rawClientePhone = $clienteModel->telefono;
                }
            }
            $clientePhone = $this->formatPhoneNumber($rawClientePhone, $empresaId, $whatsappService);

            if ($clientePhone) {
                $costoFmt = number_format((float) $orden->costo_estimado, 2);
                $anticipoFmt = number_format((float) $orden->anticipo, 2);
                $saldoFmt = number_format((float) $orden->saldo_restante, 2);
                $trackingUrl = url("/reparacion/{$empresaId}/consultar?orden={$orden->numero_orden}");

                $mensajeCliente = "*CONFIRMACION DE ORDEN DE REPARACION*\n\n"
                    . "*Orden:* #{$orden->numero_orden}\n"
                    . "*Cliente:* {$orden->cliente_nombre}\n"
                    . "*Equipo:* {$orden->marca_nombre} {$orden->modelo_nombre} ({$orden->tipo_dispositivo})\n"
                    . (! empty($orden->imei_serie) ? "*IMEI/Serie:* {$orden->imei_serie}\n" : '')
                    . "*Falla Reportada:* {$orden->descripcion_falla}\n"
                    . "*Costo Estimado:* {$currencySymbol}{$costoFmt}\n"
                    . "*Anticipo:* {$currencySymbol}{$anticipoFmt}\n"
                    . "*Saldo Restante:* {$currencySymbol}{$saldoFmt}\n\n"
                    . "*Consulte el estado en vivo o apruebe su presupuesto aqui:*\n"
                    . "{$trackingUrl}\n\n"
                    . "Estimado(a) *{$orden->cliente_nombre}*, su equipo ha sido recibido exitosamente en nuestro taller. Le mantendremos informado sobre el estatus de su reparacion. Gracias por su confianza.";

                $resCliente = $whatsappService->sendText(
                    $clientePhone,
                    $mensajeCliente,
                    [
                        'cliente' => $orden->cliente_nombre ?: 'Cliente',
                        'orden' => $orden->numero_orden,
                        'equipo' => trim("{$orden->marca_nombre} {$orden->modelo_nombre}"),
                    ],
                    true,
                    null,
                    [
                        'recipient_name' => $orden->cliente_nombre ?: 'Cliente',
                        'typingMinSec' => 1.5,
                        'typingMaxSec' => 3.0,
                    ]
                );

                $clienteSent = $this->isWhatsAppResultSuccessful($resCliente);
                if (! $clienteSent) {
                    $clienteError = is_array($resCliente) && ! empty($resCliente['error'])
                        ? (string) $resCliente['error']
                        : 'No se pudo conectar con la instancia de WhatsApp.';
                    $waUrlCliente = "https://wa.me/{$clientePhone}?text=" . urlencode($mensajeCliente);

                    if (str_contains(strtolower($clienteError), 'fuera de línea') || str_contains(strtolower($clienteError), 'no está conectada')) {
                        $engineReachable = false;
                    }
                }

                OrdenReparacionHistorial::create([
                    'orden_id' => $orden->id,
                    'user_id' => auth()->id(),
                    'estado_anterior' => 'recibido',
                    'estado_nuevo' => 'recibido',
                    'comentario' => $clienteSent
                        ? "📲 Confirmación de recepción enviada por WhatsApp al cliente ({$clientePhone})"
                        : "⚠️ Falló el envío automático de confirmación por WhatsApp al cliente ({$clientePhone}): {$clienteError}",
                    'mensaje_whatsapp' => $mensajeCliente,
                ]);

                if ($clienteSent) {
                    try {
                        app(\App\Services\CrmInbox\CrmInboxService::class)->recordSystemOutboundMessage(
                            (int) $orden->empresa_id,
                            $orden->sucursal_id ? (int) $orden->sucursal_id : null,
                            $clientePhone,
                            $mensajeCliente,
                            $orden->cliente_nombre ?: 'Cliente',
                            is_array($resCliente) ? $resCliente : null,
                            [
                                'source' => 'reparacion_created',
                                'orden_id' => $orden->id,
                                'numero_orden' => $orden->numero_orden,
                            ],
                            auth()->id()
                        );
                    } catch (\Throwable) {
                        // no interrumpir creación de orden
                    }
                }
            }

            // 2. Notificación al Técnico Asignado (si aplica y la instancia está operativa)
            if ($orden->tecnico_id && $engineReachable) {
                $tecnico = \App\Models\User::find($orden->tecnico_id);
                if ($tecnico && ! empty($tecnico->telefono)) {
                    $tecnicoPhone = $this->formatPhoneNumber($tecnico->telefono, $empresaId, $whatsappService);
                    if ($tecnicoPhone) {
                        $mensajeTecnico = "*NUEVA ORDEN DE REPARACION ASIGNADA*\n\n"
                            . "*Orden:* #{$orden->numero_orden}\n"
                            . "*Tecnico:* {$tecnico->name}\n"
                            . "*Equipo:* {$orden->marca_nombre} {$orden->modelo_nombre} ({$orden->tipo_dispositivo})\n"
                            . (! empty($orden->imei_serie) ? "*IMEI/Serie:* {$orden->imei_serie}\n" : '')
                            . "*Cliente:* {$orden->cliente_nombre}\n"
                            . "*Falla Reportada:* {$orden->descripcion_falla}\n"
                            . (! empty($orden->observaciones_fisicas) ? "*Observaciones:* {$orden->observaciones_fisicas}\n" : '')
                            . "\nHola *{$tecnico->name}*, se te ha asignado una nueva orden de servicio tecnico. Por favor ingresa al sistema para iniciar el diagnostico.";

                        $whatsappService->sendText(
                            $tecnicoPhone,
                            $mensajeTecnico,
                            [
                                'cliente' => $tecnico->name,
                                'orden' => $orden->numero_orden,
                            ],
                            true,
                            null,
                            [
                                'recipient_name' => $tecnico->name,
                                'typingMinSec' => 1.0,
                                'typingMaxSec' => 2.0,
                            ]
                        );
                    }
                }
            }

            return [
                'sent' => $clienteSent,
                'skipped' => empty($clientePhone),
                'wa_url' => $waUrlCliente,
                'error' => $clienteError,
            ];
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('Error enviando notificaciones de WhatsApp en creación de orden: ' . $e->getMessage());

            return [
                'sent' => false,
                'skipped' => false,
                'wa_url' => (! empty($clientePhone) && ! empty($mensajeCliente))
                    ? "https://wa.me/{$clientePhone}?text=" . urlencode($mensajeCliente)
                    : null,
                'error' => $e->getMessage(),
            ];
        }
    }

    private function formatPhoneNumber(?string $phone, ?int $empresaId = null, ?\App\Services\WhatsAppService $whatsappService = null): ?string
    {
        if (empty($phone)) {
            return null;
        }

        $countryCode = $whatsappService?->getCountryCode();

        if (! $countryCode && $empresaId) {
            $empresa = \App\Models\Empresa::with(['paisTelefono', 'pais'])->find($empresaId);
            if ($empresa) {
                $countryCode = $empresa->paisTelefono?->codigo_telefonico
                    ?: $empresa->pais?->codigo_telefonico;
            }
        }

        if (! $countryCode) {
            $paisDefault = \App\Models\Pais::where('activo', true)->first();
            $countryCode = $paisDefault?->codigo_telefonico ?: '+58';
        }

        $formatted = \App\Services\WhatsAppService::formatPhoneNumber($phone, $countryCode);

        return $formatted !== '' ? $formatted : null;
    }

    public function apiFind(\Illuminate\Http\Request $request)
    {
        $rawQuery = trim(urldecode($request->input('code', $request->input('query', ''))));
        if (!$rawQuery) {
            return response()->json(['error' => 'Código o URL no proporcionado.'], 400);
        }

        // Normalizar comillas y apóstrofes típicos de lectores de código de barras con teclado en español (REP'000001 -> REP-000001)
        $rawQuery = str_replace(["'", "´", "`"], '-', $rawQuery);

        $user = auth()->user();
        $empresaId = $user ? $user->empresa_id : null;

        // 1. Extraer ID directo de cualquier formato (ej: REP-000006, reparaciones/6, o 6)
        $extractedId = null;
        if (preg_match('/reparaciones\/(\d+)/i', $rawQuery, $matches)) {
            $extractedId = (int)$matches[1];
        } elseif (preg_match('/REP[-_\'´`]0*(\d+)/i', $rawQuery, $matches)) {
            $extractedId = (int)$matches[1];
        } elseif (is_numeric($rawQuery)) {
            $extractedId = (int)$rawQuery;
        } elseif (preg_match('/(\d+)/', $rawQuery, $matches)) {
            $extractedId = (int)$matches[1];
        }

        // 2. Consulta por código de reparación (numero_orden), IMEI o ID (crossover entre sucursales de la misma empresa)
        $queryBuilder = OrdenReparacion::withoutGlobalScope('multitenancy')
            ->with(['sucursal', 'cliente', 'marca', 'modelo', 'tecnico', 'items.producto', 'items.servicio']);

        if ($empresaId) {
            $queryBuilder->where('empresa_id', $empresaId);
        }

        $reparacion = $queryBuilder->where(function ($q) use ($rawQuery, $extractedId) {
            $q->where('numero_orden', $rawQuery)
                ->orWhere('numero_orden', 'like', "%{$rawQuery}%")
                ->orWhere('imei_serie', 'like', "%{$rawQuery}%");
            if ($extractedId) {
                $q->orWhere('id', $extractedId);
            }
        })->first();

        // 3. Fallback directo por ID si existe $extractedId
        if (!$reparacion && $extractedId) {
            $qFallback = OrdenReparacion::withoutGlobalScope('multitenancy')
                ->with(['sucursal', 'cliente', 'marca', 'modelo', 'tecnico', 'items.producto', 'items.servicio']);
            if ($empresaId) {
                $qFallback->where('empresa_id', $empresaId);
            }
            $reparacion = $qFallback->find($extractedId);
        }

        // 4. Fallback final: Buscar por los dígitos extraídos
        if (!$reparacion) {
            $cleanCode = preg_replace('/[^0-9]/', '', $rawQuery);
            if ($cleanCode) {
                $qClean = OrdenReparacion::withoutGlobalScope('multitenancy')
                    ->with(['sucursal', 'cliente', 'marca', 'modelo', 'tecnico', 'items.producto', 'items.servicio']);
                if ($empresaId) {
                    $qClean->where('empresa_id', $empresaId);
                }
                $reparacion = $qClean->where(function ($w) use ($cleanCode) {
                    $w->where('id', (int)$cleanCode)
                      ->orWhere('numero_orden', 'like', "%{$cleanCode}%");
                })->first();
            }
        }

        if (!$reparacion) {
            return response()->json(['error' => "No se encontró ninguna orden de reparación con el código '{$rawQuery}'."], 404);
        }

        return response()->json([
            'success' => true,
            'orden' => [
                'id' => $reparacion->id,
                'numero_orden' => $reparacion->numero_orden,
                'sucursal_id' => $reparacion->sucursal_id,
                'sucursal_nombre' => $reparacion->sucursal?->nombre,
                'cliente_nombre' => $reparacion->cliente ? $reparacion->cliente->nombre : ($reparacion->cliente_nombre ?? 'Cliente General'),
                'cliente_telefono' => $reparacion->cliente ? $reparacion->cliente->telefono : ($reparacion->cliente_telefono ?? ''),
                'tipo_dispositivo' => $reparacion->tipo_dispositivo,
                'marca_nombre' => $reparacion->marca ? $reparacion->marca->nombre : ($reparacion->marca_nombre ?? 'Dispositivo'),
                'modelo_nombre' => $reparacion->modelo ? $reparacion->modelo->nombre_comercial : ($reparacion->modelo_nombre ?? ''),
                'color' => $reparacion->color,
                'imei_serie' => $reparacion->imei_serie,
                'descripcion_falla' => $reparacion->descripcion_falla,
                'observaciones_fisicas' => $reparacion->observaciones_fisicas,
                'estado_orden' => $reparacion->estado_orden,
                'costo_estimado' => (float)$reparacion->costo_estimado,
                'anticipo' => (float)$reparacion->anticipo,
                'saldo_restante' => (float)$reparacion->saldo_restante,
                'fecha_recepcion' => (string)$reparacion->fecha_recepcion,
                'fecha_estimada_entrega' => (string)$reparacion->fecha_estimada_entrega,
                'contrasena_patron' => $reparacion->contrasena_patron,
                'tecnico' => $reparacion->tecnico ? ['id' => $reparacion->tecnico->id, 'name' => $reparacion->tecnico->name] : null,
            ],
        ]);
    }

    /**
     * Marca una o todas las confirmaciones/rechazos de presupuesto del portal web como leídas para el usuario actual.
     */
    public function markPortalConfirmationsRead(Request $request)
    {
        $user = $request->user();
        if (! $user) {
            return response()->json(['ok' => false], 401);
        }

        $empresaId = $user->empresa_id;
        $seenKey = "portal_budget_seen:{$empresaId}:{$user->id}";
        $seenIds = \Illuminate\Support\Facades\Cache::store('file')->get($seenKey, []);
        if (! is_array($seenIds)) {
            $seenIds = [];
        }

        $historialId = $request->input('historial_id');
        if ($historialId) {
            $seenIds[] = (int) $historialId;
        } else {
            $ids = \App\Models\OrdenReparacionHistorial::query()
                ->whereNull('user_id')
                ->where(function ($q) {
                    $q->where('comentario', 'like', '%Presupuesto APROBADO%')
                        ->orWhere('comentario', 'like', '%Presupuesto RECHAZADO%');
                })
                ->whereHas('orden', function ($q) use ($empresaId) {
                    if ($empresaId) {
                        $q->where('empresa_id', $empresaId);
                    }
                })
                ->orderByDesc('created_at')
                ->limit(100)
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();

            $seenIds = array_merge($seenIds, $ids);
        }

        $seenIds = array_values(array_unique(array_slice($seenIds, -200)));
        \Illuminate\Support\Facades\Cache::store('file')->forever($seenKey, $seenIds);

        if ($request->wantsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['ok' => true]);
        }

        return back();
    }
}
