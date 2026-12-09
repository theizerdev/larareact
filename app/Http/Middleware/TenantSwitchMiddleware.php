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

    private static bool $switched = false;

    private static ?int $switchedEmpresaId = null;

    private static ?int $switchedSucursalId = null;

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

    public static function resetStaticState(): void
    {
        self::$switched = false;
        self::$switchedEmpresaId = null;
        self::$switchedSucursalId = null;
    }

    /**
     * Aplica el contexto de Empresa / Sucursal seleccionado en sesión por el Super Administrador
     * únicamente en memoria durante la petición actual (sin modificar el registro del usuario en BD).
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        self::resetStaticState();

        $user = $request->user();
        if (! $user || ! $user->isSuperAdmin() || ! $request->hasSession()) {
            return $next($request);
        }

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
        $user->unsetRelation('empresa');
        $user->unsetRelation('sucursal');

        return $next($request);
    }
}
