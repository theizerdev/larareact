<?php

namespace App\Http\Middleware;

use App\Models\Empresa;
use App\Models\Sucursal;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class TenantSwitchMiddleware
{
    public const SESSION_EMPRESA_KEY = 'superadmin_switch_empresa_id';

    public const SESSION_SUCURSAL_KEY = 'superadmin_switch_sucursal_id';

    public const SESSION_ACTIVE_SUCURSAL_KEY = 'active_sucursal_id';

    public const SESSION_BRANCH_SELECTED_KEY = 'branch_context_selected';

    public const SESSION_REQUIRES_BRANCH_SELECTION_KEY = 'requires_branch_selection';

    private static bool $switched = false;

    private static ?int $switchedEmpresaId = null;

    private static ?int $switchedSucursalId = null;

    private static ?int $originalUserId = null;

    private static ?int $originalUserSucursalId = null;

    private static bool $branchSwitched = false;

    public static function isSwitched(): bool
    {
        return self::$switched;
    }

    public static function switchedEmpresaId(): ?int
    {
        return self::$switchedEmpresaId;
    }

    public static function switchedSucursalId(): ?int
    {
        return self::$switchedSucursalId;
    }

    public static function hasOriginalSucursalFor(int $userId): bool
    {
        return self::$originalUserId !== null && self::$originalUserId === $userId;
    }

    public static function originalSucursalId(): ?int
    {
        return self::$originalUserSucursalId;
    }

    public static function isBranchSwitched(): bool
    {
        return self::$branchSwitched;
    }

    public static function resetStaticState(): void
    {
        self::$switched = false;
        self::$switchedEmpresaId = null;
        self::$switchedSucursalId = null;
        self::$originalUserId = null;
        self::$originalUserSucursalId = null;
        self::$branchSwitched = false;
    }

    /**
     * Aplica el contexto de Empresa / Sucursal seleccionado en sesión únicamente en memoria
     * durante la petición actual (sin modificar el registro del usuario en BD).
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        self::resetStaticState();

        $user = $request->user();
        if (! $user || ! $request->hasSession()) {
            return $next($request);
        }

        if ($user->hasSuperAdminRole()) {
            $empresaId = $request->session()->get(self::SESSION_EMPRESA_KEY);
            if (! $empresaId) {
                return $next($request);
            }

            $empresa = Empresa::withoutGlobalScopes()->find((int) $empresaId);
            if (! $empresa) {
                $request->session()->forget([self::SESSION_EMPRESA_KEY, self::SESSION_SUCURSAL_KEY]);

                return $next($request);
            }

            $sucursalId = $request->session()->get(self::SESSION_SUCURSAL_KEY);
            $validSucursalId = null;

            if ($sucursalId) {
                $sucursal = Sucursal::withoutGlobalScopes()
                    ->where('empresa_id', $empresa->id)
                    ->find((int) $sucursalId);

                if ($sucursal) {
                    $validSucursalId = (int) $sucursal->id;
                } else {
                    $request->session()->forget(self::SESSION_SUCURSAL_KEY);
                }
            }

            self::$switched = true;
            self::$switchedEmpresaId = (int) $empresa->id;
            self::$switchedSucursalId = $validSucursalId;

            // Sobreescribir solo en memoria para esta petición (sin persistir en BD)
            $user->setAttribute('empresa_id', (int) $empresa->id);
            $user->setAttribute('sucursal_id', $validSucursalId);
            $user->syncOriginalAttribute('empresa_id');
            $user->syncOriginalAttribute('sucursal_id');
            $user->unsetRelation('empresa');
            $user->unsetRelation('sucursal');

            return $next($request);
        }

        $rawSucursalId = $user->getRawOriginal('sucursal_id');
        self::$originalUserId = (int) $user->id;
        self::$originalUserSucursalId = ($rawSucursalId !== null && $rawSucursalId !== '')
            ? (int) $rawSucursalId
            : ($user->sucursal_id ? (int) $user->sucursal_id : null);

        $isExemptRoute = $this->isBranchSelectionExempt($request);

        if ($request->session()->get(self::SESSION_REQUIRES_BRANCH_SELECTION_KEY)
            && ! $request->session()->get(self::SESSION_BRANCH_SELECTED_KEY)
        ) {
            if ($user->hasMultipleSucursales()) {
                if (! $isExemptRoute && (! $request->expectsJson() || $request->header('X-Inertia'))) {
                    return redirect()->route('branch.select');
                }
            } else {
                $request->session()->forget(self::SESSION_REQUIRES_BRANCH_SELECTION_KEY);
            }
        }

        if ($request->session()->get(self::SESSION_BRANCH_SELECTED_KEY)) {
            $rawActiveSucursal = $request->session()->get(self::SESSION_ACTIVE_SUCURSAL_KEY);
            $selectedSucursalId = ($rawActiveSucursal !== null && $rawActiveSucursal !== '')
                ? (int) $rawActiveSucursal
                : null;

            if ($user->canAccessSucursal($selectedSucursalId)) {
                $user->setAttribute('sucursal_id', $selectedSucursalId);
                $user->syncOriginalAttribute('sucursal_id');
                $user->unsetRelation('sucursal');
                self::$branchSwitched = true;
            } else {
                $request->session()->forget([
                    self::SESSION_ACTIVE_SUCURSAL_KEY,
                    self::SESSION_BRANCH_SELECTED_KEY,
                ]);

                if ($user->hasMultipleSucursales()) {
                    $request->session()->put(self::SESSION_REQUIRES_BRANCH_SELECTION_KEY, true);

                    if (! $isExemptRoute && (! $request->expectsJson() || $request->header('X-Inertia'))) {
                        return redirect()->route('branch.select');
                    }
                }
            }
        }

        return $next($request);
    }

    private function isBranchSelectionExempt(Request $request): bool
    {
        return $request->is(
            '/',
            'select-branch*',
            'branch-switch*',
            'verify-whatsapp*',
            'logout',
            'login',
            'register',
            'forgot-password*',
            'reset-password*',
            'locale*',
            'api/*',
            'reparacion*',
            'preregistro*',
            'contact-request',
            'up',
        );
    }
}
