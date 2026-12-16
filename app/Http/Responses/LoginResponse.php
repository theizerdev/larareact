<?php

namespace App\Http\Responses;

use App\Http\Middleware\TenantSwitchMiddleware;
use Laravel\Fortify\Contracts\LoginResponse as LoginResponseContract;

class LoginResponse implements LoginResponseContract
{
    /**
     * Create an HTTP response that represents the object.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Symfony\Component\HttpFoundation\Response
     */
    public function toResponse($request)
    {
        $user = $request->user();

        if ($request->hasSession()) {
            $request->session()->forget([
                TenantSwitchMiddleware::SESSION_ACTIVE_SUCURSAL_KEY,
                TenantSwitchMiddleware::SESSION_BRANCH_SELECTED_KEY,
                TenantSwitchMiddleware::SESSION_REQUIRES_BRANCH_SELECTION_KEY,
            ]);

            if ($user && ! $user->hasSuperAdminRole() && $user->hasMultipleSucursales()) {
                $request->session()->put(TenantSwitchMiddleware::SESSION_REQUIRES_BRANCH_SELECTION_KEY, true);
            }
        }

        if ($user && ! empty($user->telefono) && ! $user->whatsapp_verified_at) {
            return redirect()->route('verify-whatsapp.index');
        }

        // Evitar redirigir a endpoints JSON o de polling si quedaron guardados en la sesión
        $intended = session()->get('url.intended');
        if ($intended && (
            str_contains($intended, '/status') ||
            str_contains($intended, '/queue-stats') ||
            str_contains($intended, '/api/') ||
            str_contains($intended, '/diagnostic') ||
            str_contains($intended, '/ping') ||
            str_ends_with($intended, '.json')
        )) {
            session()->forget('url.intended');
        }

        if ($request->hasSession() && $request->session()->get(TenantSwitchMiddleware::SESSION_REQUIRES_BRANCH_SELECTION_KEY)) {
            return redirect()->route('branch.select');
        }

        return redirect()->intended(config('fortify.home'));
    }
}
