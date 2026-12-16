<?php

namespace App\Traits;

use Illuminate\Database\Eloquent\Builder;

trait Multitenantable
{
    public static function bootMultitenantable(): void
    {
        // Auto-fill empresa_id y sucursal_id al crear registros
        static::creating(function ($model) {
            if (auth()->check()) {
                $user = auth()->user();
                $table = $model->getTable();

                if ($table !== 'empresas' && ! $model->empresa_id && $user->empresa_id && \Illuminate\Support\Facades\Schema::hasColumn($table, 'empresa_id')) {
                    $model->empresa_id = $user->empresa_id;
                }
                if ($table !== 'sucursales' && ! $model->sucursal_id && $user->sucursal_id && \Illuminate\Support\Facades\Schema::hasColumn($table, 'sucursal_id')) {
                    $model->sucursal_id = $user->sucursal_id;
                }
            }
        });

        // Global scope: filtra por empresa y sucursal del usuario autenticado
        // El Super Administrador no tiene filtro (ve todos los tenants)
        static::addGlobalScope('multitenancy', function (Builder $builder) {
            if (! auth()->check()) {
                return;
            }

            // Evitar loop si el modelo que se está consultando es el propio User autenticado o se está autenticando
            $user = auth()->user();

            if (! $user) {
                return;
            }

            $isSuperAdmin = $user->id === 1
                || $user->hasRole('Super Administrador')
                || $user->hasRole('super-admin')
                || $user->hasRole('Super Admin')
                || \Illuminate\Support\Facades\DB::table('model_has_roles')
                    ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
                    ->where('model_has_roles.model_id', $user->id)
                    ->whereIn('roles.name', ['Super Administrador', 'super-admin', 'Super Admin'])
                    ->exists();

            if ($isSuperAdmin && ! \App\Http\Middleware\TenantSwitchMiddleware::isSwitched()) {
                return;
            }

            $table = $builder->getModel()->getTable();

            // Si se consulta la propia tabla users, evitar que un usuario no pueda loguearse o auto-consultarse
            if ($table === 'users') {
                return;
            }

            if ($table === 'empresas' && $user->empresa_id) {
                $builder->where('empresas.id', $user->empresa_id);
            }

            if ($user->empresa_id && \Illuminate\Support\Facades\Schema::hasColumn($table, 'empresa_id')) {
                $builder->where("{$table}.empresa_id", $user->empresa_id);
            }

            // Solo filtrar por sucursal si la tabla no es 'sucursales' y tiene la columna 'sucursal_id'
            if ($table !== 'sucursales' && $user->sucursal_id && \Illuminate\Support\Facades\Schema::hasColumn($table, 'sucursal_id')) {
                if ($table === 'empleados' && \Illuminate\Support\Facades\Schema::hasTable('empleado_sucursal')) {
                    $builder->where(function ($q) use ($user) {
                        $q->where('empleados.sucursal_id', $user->sucursal_id)
                            ->orWhereExists(function ($sub) use ($user) {
                                $sub->select(\Illuminate\Support\Facades\DB::raw(1))
                                    ->from('empleado_sucursal')
                                    ->whereColumn('empleado_sucursal.empleado_id', 'empleados.id')
                                    ->where('empleado_sucursal.sucursal_id', $user->sucursal_id);
                            });
                    });
                } else {
                    $builder->where("{$table}.sucursal_id", $user->sucursal_id);
                }
            }
        });
    }

    /**
     * Desactivar el scope de multitenancy para consultas cross-tenant.
     * Uso: Contacto::withoutTenant()->get();
     */
    public static function withoutTenant(): Builder
    {
        return static::withoutGlobalScope('multitenancy');
    }
}
