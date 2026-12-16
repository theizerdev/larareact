<?php

namespace App\Http\Middleware;

use App\Models\Producto;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $currentLocale = app()->getLocale();
       

        $user = $request->user();
        $empresa = $user?->empresa_id
            ? \App\Models\Empresa::withoutGlobalScopes()->find($user->empresa_id)
            : $user?->empresa;
        $activeSucursal = $user?->sucursal_id
            ? \App\Models\Sucursal::withoutGlobalScopes()->find($user->sucursal_id)
            : null;
        $pais = $empresa?->pais ?? ($empresa?->pais_id ? \App\Models\Pais::find($empresa->pais_id) : null);
        $currencySymbol = $pais?->simbolo_moneda ?? '$';
        $currencyCode = $pais?->moneda_principal ?? 'MXN';
        $countryCode = strtoupper($pais?->codigo_iso2 ?? 'MX');
        $isVenezuela = $countryCode === 'VE' || ($pais && str_contains(strtolower($pais->nombre), 'venezuela'));

        $user = $request->user();
        $isSuperAdmin = false;
        $userRoles = [];
        $userPermissions = [];

        if ($user) {
            $isSuperAdmin = $user->isSuperAdmin();

            $userRoles = $user->getRoleNames()->toArray();
            if ($isSuperAdmin && ! in_array('Super Administrador', $userRoles)) {
                $userRoles[] = 'Super Administrador';
            }

            $userPermissions = $user->getAllPermissions()->pluck('name')->toArray();
        }

        return [
            ...parent::share($request),
            'name' => config('app.name'),
            'currencySymbol' => $currencySymbol,
            'currencyCode' => $currencyCode,
            'countryCode' => $countryCode,
            'isVenezuela' => $isVenezuela,
            'timezone' => $user?->getTimezone() ?? config('app.timezone', 'America/Mexico_City'),
            'auth' => [
                'user' => $user ? array_merge($user->toArray(), [
                    'empresa' => $user->empresa ? [
                        'id' => $user->empresa->id,
                        'nombre' => $user->empresa->nombre,
                        'nombre_comercial' => $user->empresa->nombre_comercial ?? $user->empresa->nombre,
                        'logo' => $user->empresa->logo,
                        'logo_mini' => $user->empresa->logo_mini,
                        'direccion' => $user->empresa->direccion,
                        'mapbox_api_key' => $user->empresa->mapbox_api_key,
                        'mapbox_active' => (bool) $user->empresa->mapbox_active,
                        'google_maps_api_key' => $user->empresa->google_maps_api_key,
                        'google_maps_active' => (bool) $user->empresa->google_maps_active,
                    ] : null,
                    'permissions' => $userPermissions,
                    'roles' => $userRoles,
                    'is_super_admin' => $isSuperAdmin,
                ]) : null,
            ],
            'sidebarOpen' => ! $request->hasCookie('sidebar_state') || $request->cookie('sidebar_state') === 'true',
            'locale' => $currentLocale,
            'translations' => file_exists($path = base_path('lang/'.$currentLocale.'.json'))
                ? json_decode(file_get_contents($path) ?: '{}', true)
                : [],
            'notification' => fn () => $request->session()->pull('notification'),
            'whatsapp_url' => fn () => $request->session()->pull('whatsapp_url'),
            'low_stock_count' => fn () => $request->user()
                ? Producto::where('empresa_id', $request->user()->empresa_id)
                    ->where('sucursal_id', $request->user()->sucursal_id)
                    ->where('usa_inventario', true)
                    ->where('estado', true)
                    ->where('stock_minimo', '>', 0)
                    ->whereColumn('stock', '<=', 'stock_minimo')
                    ->count()
                : 0,
            'pending_pre_ordenes_count' => fn () => (function () use ($request) {
                $user = $request->user();
                if (! $user || ! $user->empresa_id) {
                    return 0;
                }

                try {
                    return \App\Models\CrmInbox\CrmBotDraft::query()
                        ->where('empresa_id', $user->empresa_id)
                        ->where('type', 'repair')
                        ->whereIn('status', ['draft', 'attended'])
                        ->count();
                } catch (\Throwable) {
                    return 0;
                }
            })(),
            'pending_pre_ventas_count' => fn () => (function () use ($request) {
                $user = $request->user();
                if (! $user || ! $user->empresa_id) {
                    return 0;
                }

                try {
                    return \App\Models\CrmInbox\CrmBotDraft::query()
                        ->where('empresa_id', $user->empresa_id)
                        ->where('type', 'sale')
                        ->whereIn('status', ['draft', 'attended'])
                        ->count();
                } catch (\Throwable) {
                    return 0;
                }
            })(),
            'portal_budget_responses' => fn () => (function () use ($request) {
                $user = $request->user();
                if (! $user) {
                    return ['unread_count' => 0, 'items' => []];
                }

                try {
                    $empresaId = $user->empresa_id;
                    $seenKey = "portal_budget_seen:{$empresaId}:{$user->id}";
                    $seenIds = \Illuminate\Support\Facades\Cache::store('file')->get($seenKey, []);
                    if (! is_array($seenIds)) {
                        $seenIds = [];
                    }

                    $records = \App\Models\OrdenReparacionHistorial::query()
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
                        ->with(['orden' => function ($q) {
                            $q->select('id', 'numero_orden', 'cliente_nombre', 'marca_nombre', 'modelo_nombre', 'costo_estimado', 'estado_orden');
                        }])
                        ->orderByDesc('created_at')
                        ->limit(20)
                        ->get();

                    $items = $records->map(function ($h) use ($seenIds) {
                        $isApproved = str_contains((string) $h->comentario, 'APROBADO');
                        $orden = $h->orden;
                        return [
                            'id' => $h->id,
                            'orden_id' => $h->orden_id,
                            'numero_orden' => $orden?->numero_orden ?? "ORD-{$h->orden_id}",
                            'cliente_nombre' => $orden?->cliente_nombre ?? 'Cliente',
                            'dispositivo' => trim(($orden?->marca_nombre ?? '') . ' ' . ($orden?->modelo_nombre ?? '')),
                            'costo_estimado' => (float) ($orden?->costo_estimado ?? 0),
                            'decision' => $isApproved ? 'aprobado' : 'rechazado',
                            'comentario' => $h->comentario,
                            'created_at' => $h->created_at?->toIso8601String(),
                            'read' => in_array($h->id, $seenIds, true),
                        ];
                    })->values();

                    return [
                        'unread_count' => $items->where('read', false)->count(),
                        'items' => $items,
                    ];
                } catch (\Throwable $e) {
                    return ['unread_count' => 0, 'items' => []];
                }
            })(),
            'whatsapp_needs_scan' => fn () => (function () use ($request, $empresa) {
                $sucursal = $request->user()?->sucursal ?? $empresa?->sucursales()->first();
                return $sucursal
                    && (bool) $sucursal->whatsapp_active
                    && $sucursal->whatsapp_status !== 'connected';
            })(),

            'crm_inbox_unread_count' => fn () => (function () use ($user) {
                if (! $user) {
                    return 0;
                }

                try {
                    $conn = config('database.default') === 'sqlite' ? 'sqlite' : 'landlord';
                    if (! \Illuminate\Support\Facades\Schema::connection($conn)->hasTable('crm_conversations')) {
                        return 0;
                    }

                    return (int) \App\Models\CrmInbox\CrmConversation::query()
                        ->where('empresa_id', $user->empresa_id ?: 1)
                        ->where('status', '!=', \App\Models\CrmInbox\CrmConversation::STATUS_RESOLVED)
                        ->sum('unread_count');
                } catch (\Throwable) {
                    return 0;
                }
            })(),

            'subscription' => $empresa ? (function () use ($empresa) {
                $sub = $empresa->getLatestSubscriptionRecord();
                return [
                    'status' => $sub?->estado ?? $empresa->subscription_status,
                    'status_label' => $empresa->estado_suscripcion_legible,
                    'days_left' => $empresa->dias_restantes_suscripcion,
                    'on_trial' => $empresa->isOnTrial(),
                    'is_expired' => $empresa->isSubscriptionExpired(),
                    'trial_ends_at' => ($sub && $sub->estado === 'trial') ? $sub->fecha_vencimiento?->format('Y-m-d H:i:s') : $empresa->trial_ends_at?->format('Y-m-d H:i:s'),
                    'expires_at' => $sub?->fecha_vencimiento?->format('Y-m-d H:i:s') ?? $empresa->subscription_expires_at?->format('Y-m-d H:i:s'),
                    'max_sucursales' => $sub?->max_sucursales ?? $empresa->max_sucursales ?? 1,
                ];
            })() : null,

            'tenant_connection' => [
                'database' => \Illuminate\Support\Facades\DB::connection()->getDatabaseName(),
                'connection_name' => \Illuminate\Support\Facades\DB::getDefaultConnection(),
                'tenant_id' => \App\Services\Tenancy\TenantManager::currentTenantId() ?? $empresa?->id,
                'empresa_nombre' => $empresa?->nombre_comercial ?: ($empresa?->razon_social ?? 'Base Central'),
                'is_tenant' => \App\Services\Tenancy\TenantManager::currentTenantId() !== null || ($empresa && $empresa->id > 1),
            ],

            'tenant_context' => (function () use ($user, $empresa, $activeSucursal) {
                $isStrictSuperAdmin = $user ? $user->hasSuperAdminRole() : false;
                $isCompanyAdmin = $user ? $user->isCompanyAdmin() : false;
                $availableBranches = ($user && ! $isStrictSuperAdmin)
                    ? $user->getAvailableSucursales()
                    : collect();
                $primarySucursalId = $user?->getPrimarySucursalId();
                $canSwitchBranch = ! $isStrictSuperAdmin && $availableBranches->count() > 1;

                return [
                    'is_super_admin' => $isStrictSuperAdmin,
                    'is_company_admin' => $isCompanyAdmin,
                    'is_switched' => \App\Http\Middleware\TenantSwitchMiddleware::isSwitched()
                        || \App\Http\Middleware\TenantSwitchMiddleware::isBranchSwitched(),
                    'can_switch_branch' => $canSwitchBranch,
                    'empresa_id' => $empresa?->id,
                    'empresa_nombre' => $empresa?->nombre_comercial ?: ($empresa?->razon_social ?? 'Base Central'),
                    'sucursal_id' => $activeSucursal?->id,
                    'sucursal_nombre' => $activeSucursal?->nombre,
                    'available_sucursales' => $canSwitchBranch
                        ? $availableBranches->map(fn ($s) => [
                            'id' => $s->id,
                            'nombre' => $s->nombre,
                            'direccion' => $s->direccion,
                            'telefono' => $s->telefono,
                            'is_primary' => $primarySucursalId !== null && (int) $s->id === (int) $primarySucursalId,
                        ])->values()
                        : [],
                ];
            })(),
          
        ];
    }

    protected function getCashRegisterAlert(Request $request): ?array
    {
        $user = $request->user();
        if (! $user) {
            return null;
        }

        $isAdmin = $user->hasRole('Administrador') || $user->hasRole('Super Administrador');
        if (! $isAdmin) {
            return null;
        }

        // Evaluar apertura de caja únicamente al ingresar al Punto de Venta (Terminal POS)
        if (! $request->routeIs('admin.ventas.terminal') && ! $request->is('admin/ventas/terminal*')) {
            return null;
        }

        $hasOpenRegister = \App\Models\CashRegister::hasOpenRegister($user);

        if (! $hasOpenRegister) {
            return [
                'show' => true,
                'message' => __('No hay ninguna caja aperturada para el día de hoy en su empresa.'),
            ];
        }

        return null;
    }
}
