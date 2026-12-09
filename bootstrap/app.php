<?php

use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\SetLocale;
use App\Http\Middleware\SetUserTimezone;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Spatie\Permission\Middleware\PermissionMiddleware;
use Spatie\Permission\Middleware\RoleMiddleware;
use Spatie\Permission\Middleware\RoleOrPermissionMiddleware;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
        then: function () {
            Route::middleware(['web', 'auth'])
                ->prefix('admin')
                ->name('admin.')
                ->group(base_path('routes/admin.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prependToPriorityList(
            \Illuminate\Routing\Middleware\SubstituteBindings::class,
            \App\Http\Middleware\TenantSwitchMiddleware::class,
        );

        $middleware->prependToPriorityList(
            \App\Http\Middleware\TenantSwitchMiddleware::class,
            \App\Http\Middleware\SetPermissionsTeam::class,
        );

        $middleware->web(append: [
            SetLocale::class,
            HandleAppearance::class,
            \App\Http\Middleware\SetPermissionsTeam::class,
            \App\Http\Middleware\TenantSwitchMiddleware::class,
            SetUserTimezone::class,
            HandleInertiaRequests::class,
            \App\Http\Middleware\CheckSubscriptionStatus::class,
            \App\Http\Middleware\EnsureWhatsAppIsVerified::class,
        ]);

        $middleware->validateCsrfTokens(except: [
            'api/whatsapp/webhook',
            'whatsapp/webhook',
            'preregistro/*',
            'admin/integrations/stripe/test',
            'admin/integrations/*/test',
            '*admin/integrations/stripe/test*',
            '*admin/integrations/*/test*',
            '*integrations/stripe/test*',
            'admin/monitoring/subscription/stripe/*',
            '*admin/monitoring/subscription/stripe/*',
            'stripe/*',
            '*stripe/*',
        ]);

        $middleware->alias([
            'role' => RoleMiddleware::class,
            'permission' => PermissionMiddleware::class,
            'role_or_permission' => RoleOrPermissionMiddleware::class,
            'crm.apikey' => \App\Http\Middleware\AuthenticateCrmApiKey::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->wantsJson(),
        );

        $exceptions->render(function (Throwable $e, Request $request) {
            if ($request->wantsJson()) {
                return null;
            }

            if ($e instanceof HttpExceptionInterface) {
                $status = $e->getStatusCode();
                if (in_array($status, [500, 503, 404, 403, 419])) {
                    return inertia('Error', ['status' => $status])
                        ->toResponse($request)
                        ->setStatusCode($status);
                }
            }

            return null;
        });
    })->create();
