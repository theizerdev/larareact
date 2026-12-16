<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Middleware\TenantSwitchMiddleware;
use App\Models\Sucursal;
use Illuminate\Http\Request;

class BranchSelectionController extends Controller
{
    public function show(Request $request)
    {
        $user = $request->user();
        if (! $user) {
            return redirect()->route('login');
        }

        if ($user->hasSuperAdminRole()) {
            $request->session()->forget(TenantSwitchMiddleware::SESSION_REQUIRES_BRANCH_SELECTION_KEY);

            return redirect()->route('dashboard');
        }

        $available = $user->getAvailableSucursales();
        if ($available->count() <= 1) {
            $request->session()->forget(TenantSwitchMiddleware::SESSION_REQUIRES_BRANCH_SELECTION_KEY);

            if ($available->count() === 1) {
                $onlyBranch = $available->first();
                $request->session()->put(TenantSwitchMiddleware::SESSION_ACTIVE_SUCURSAL_KEY, (int) $onlyBranch->id);
                $request->session()->put(TenantSwitchMiddleware::SESSION_BRANCH_SELECTED_KEY, true);
            }

            return redirect()->route('dashboard');
        }

        $primaryId = $user->getPrimarySucursalId();
        $empresa = $user->empresa;
        $rawActive = $request->session()->get(TenantSwitchMiddleware::SESSION_ACTIVE_SUCURSAL_KEY);
        $currentSucursalId = $request->session()->get(TenantSwitchMiddleware::SESSION_BRANCH_SELECTED_KEY)
            ? ($rawActive !== null ? (int) $rawActive : null)
            : $primaryId;

        return inertia('auth/select-branch', [
            'empresa' => [
                'nombre' => $empresa?->nombre_comercial ?: ($empresa?->razon_social ?? config('app.name', 'FixSale')),
                'logo' => $empresa?->logo_mini ?: $empresa?->logo,
                'direccion' => $empresa?->direccion,
            ],
            'user' => [
                'name' => $user->name,
                'email' => $user->email,
            ],
            'sucursales' => $available->map(fn (Sucursal $s) => [
                'id' => $s->id,
                'nombre' => $s->nombre,
                'direccion' => $s->direccion,
                'telefono' => $s->telefono,
                'is_primary' => $primaryId !== null && (int) $s->id === (int) $primaryId,
            ])->values(),
            'isCompanyAdmin' => $user->isCompanyAdmin(),
            'currentSucursalId' => $currentSucursalId,
        ]);
    }

    public function select(Request $request)
    {
        $user = $request->user();
        if (! $user) {
            if ($request->wantsJson()) {
                return response()->json(['message' => __('Sesión no válida.')], 401);
            }

            return redirect()->route('login');
        }

        if ($user->hasSuperAdminRole()) {
            return $request->wantsJson()
                ? response()->json(['message' => __('El Super Administrador utiliza el selector global.')], 422)
                : redirect()->route('dashboard');
        }

        $validated = $request->validate([
            'sucursal_id' => ['nullable', 'integer'],
        ]);

        $sucursalId = isset($validated['sucursal_id']) && $validated['sucursal_id'] !== ''
            ? (int) $validated['sucursal_id']
            : null;

        if ($sucursalId === null && ! $user->isCompanyAdmin()) {
            $msg = __('Debes seleccionar una sucursal para continuar.');
            if ($request->wantsJson()) {
                return response()->json(['message' => $msg], 422);
            }

            return back()->withErrors(['sucursal_id' => $msg]);
        }

        if (! $user->canAccessSucursal($sucursalId)) {
            $msg = __('No tienes permiso para acceder a la sucursal seleccionada.');
            if ($request->wantsJson()) {
                return response()->json(['message' => $msg], 403);
            }

            return back()->withErrors(['sucursal_id' => $msg]);
        }

        $sucursal = $sucursalId
            ? Sucursal::withoutGlobalScopes()->where('empresa_id', $user->empresa_id)->find($sucursalId)
            : null;

        if ($sucursalId !== null && ! $sucursal) {
            $msg = __('La sucursal seleccionada no existe o no pertenece a tu empresa.');
            if ($request->wantsJson()) {
                return response()->json(['message' => $msg], 422);
            }

            return back()->withErrors(['sucursal_id' => $msg]);
        }

        $request->session()->put(TenantSwitchMiddleware::SESSION_ACTIVE_SUCURSAL_KEY, $sucursalId);
        $request->session()->put(TenantSwitchMiddleware::SESSION_BRANCH_SELECTED_KEY, true);
        $request->session()->forget(TenantSwitchMiddleware::SESSION_REQUIRES_BRANCH_SELECTION_KEY);

        try {
            $sucursalNombre = $sucursal?->nombre ?? 'Todas las sucursales';
            activity()
                ->causedBy($user)
                ->withProperties([
                    'empresa_id' => $user->empresa_id,
                    'sucursal_id' => $sucursalId,
                ])
                ->log("{$user->name} ingresó a la sucursal {$sucursalNombre}");
        } catch (\Throwable) {
            // Silencioso si el activity log falla
        }

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'sucursal_id' => $sucursalId,
                'sucursal_nombre' => $sucursal?->nombre,
            ]);
        }

        $intended = session()->get('url.intended');
        if ($intended && (
            str_contains($intended, '/select-branch') ||
            str_contains($intended, '/branch-switch') ||
            str_contains($intended, '/api/') ||
            str_ends_with($intended, '.json')
        )) {
            session()->forget('url.intended');
        }

        return redirect()->intended(config('fortify.home'));
    }
}
