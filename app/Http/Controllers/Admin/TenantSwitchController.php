<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Middleware\TenantSwitchMiddleware;
use App\Models\Empresa;
use App\Models\Sucursal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TenantSwitchController extends Controller
{
    public function options(Request $request): JsonResponse
    {
        $this->ensureSuperAdmin($request);

        $empresas = Empresa::withoutGlobalScopes()
            ->with(['sucursales' => function ($query) {
                $query->withoutGlobalScopes()
                    ->orderBy('nombre');
            }])
            ->orderByRaw('COALESCE(NULLIF(nombre_comercial, ""), razon_social) ASC')
            ->get(['id', 'razon_social', 'nombre_comercial', 'status', 'logo_mini']);

        $currentEmpresaId = TenantSwitchMiddleware::isSwitched()
            ? TenantSwitchMiddleware::switchedEmpresaId()
            : ($request->user()?->empresa_id ? (int) $request->user()->empresa_id : null);

        $currentSucursalId = TenantSwitchMiddleware::isSwitched()
            ? TenantSwitchMiddleware::switchedSucursalId()
            : ($request->user()?->sucursal_id ? (int) $request->user()->sucursal_id : null);

        return response()->json([
            'is_switched' => TenantSwitchMiddleware::isSwitched(),
            'current_empresa_id' => $currentEmpresaId,
            'current_sucursal_id' => $currentSucursalId,
            'empresas' => $empresas->map(function (Empresa $empresa) {
                $displayName = $empresa->nombre_comercial ?: $empresa->razon_social;

                return [
                    'id' => $empresa->id,
                    'nombre' => $displayName,
                    'razon_social' => $empresa->razon_social,
                    'status' => $empresa->status,
                    'sucursales' => $empresa->sucursales->map(fn (Sucursal $s) => [
                        'id' => $s->id,
                        'nombre' => $s->nombre,
                        'direccion' => $s->direccion,
                        'status' => $s->status,
                    ])->values(),
                ];
            })->values(),
        ]);
    }

    public function switch(Request $request): JsonResponse
    {
        $this->ensureSuperAdmin($request);

        $validated = $request->validate([
            'empresa_id' => 'required|integer',
            'sucursal_id' => 'nullable|integer',
        ]);

        $empresa = Empresa::withoutGlobalScopes()->find((int) $validated['empresa_id']);
        if (! $empresa) {
            return response()->json([
                'message' => 'La empresa seleccionada no existe.',
            ], 404);
        }

        $sucursal = null;
        if (! empty($validated['sucursal_id'])) {
            $sucursal = Sucursal::withoutGlobalScopes()
                ->where('empresa_id', $empresa->id)
                ->find((int) $validated['sucursal_id']);

            if (! $sucursal) {
                return response()->json([
                    'message' => 'La sucursal seleccionada no pertenece a la empresa elegida.',
                ], 422);
            }
        }

        $request->session()->put(TenantSwitchMiddleware::SESSION_EMPRESA_KEY, (int) $empresa->id);
        if ($sucursal) {
            $request->session()->put(TenantSwitchMiddleware::SESSION_SUCURSAL_KEY, (int) $sucursal->id);
        } else {
            $request->session()->forget(TenantSwitchMiddleware::SESSION_SUCURSAL_KEY);
        }

        $empresaNombre = $empresa->nombre_comercial ?: $empresa->razon_social;
        $sucursalNombre = $sucursal?->nombre ?? 'Todas las sucursales';

        try {
            activity()
                ->causedBy($request->user())
                ->performedOn($empresa)
                ->withProperties([
                    'empresa_id' => $empresa->id,
                    'sucursal_id' => $sucursal?->id,
                ])
                ->log("Super Administrador cambió el contexto a {$empresaNombre} ({$sucursalNombre})");
        } catch (\Throwable) {
            // No bloquear el switcheo si el activity log falla
        }

        return response()->json([
            'success' => true,
            'empresa_id' => $empresa->id,
            'empresa_nombre' => $empresaNombre,
            'sucursal_id' => $sucursal?->id,
            'sucursal_nombre' => $sucursal?->nombre,
        ]);
    }

    public function reset(Request $request): JsonResponse
    {
        $this->ensureSuperAdmin($request);

        $request->session()->forget([
            TenantSwitchMiddleware::SESSION_EMPRESA_KEY,
            TenantSwitchMiddleware::SESSION_SUCURSAL_KEY,
        ]);

        try {
            activity()
                ->causedBy($request->user())
                ->log('Super Administrador volvió al modo global');
        } catch (\Throwable) {
            // Silencioso
        }

        return response()->json([
            'success' => true,
        ]);
    }

    private function ensureSuperAdmin(Request $request): void
    {
        $user = $request->user();
        if (! $user || ! $user->isSuperAdmin()) {
            abort(403, 'Solo el Super Administrador puede cambiar de empresa y sucursal.');
        }
    }
}
