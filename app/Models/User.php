<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Traits\HasSpanishActivityLog;
use App\Traits\HasGroupRoles;
use App\Traits\Multitenantable;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Laravel\Passkeys\Contracts\PasskeyUser;
use Laravel\Passkeys\PasskeyAuthenticatable;
use Spatie\Permission\Traits\HasRoles;

/**
 * @property int $id
 * @property string $name
 * @property string|null $username
 * @property string $status
 * @property string $email
 * @property Carbon|null $email_verified_at
 * @property string $password
 * @property string|null $remember_token
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 * @property string|null $telefono
 * @property int|null $empresa_id
 * @property int|null $sucursal_id
 * @property string|null $whatsapp_otp
 * @property Carbon|null $phone_verified_at
 * @property string|null $two_factor_secret
 * @property string|null $two_factor_recovery_codes
 * @property Carbon|null $two_factor_confirmed_at
 */
class User extends Authenticatable implements PasskeyUser
{
    protected $fillable = [
        'name',
        'username',
        'status',
        'email',
        'password',
        'sueldo_base',
        'telefono',
        'pais_telefono_id',
        'empresa_id',
        'sucursal_id',
        'layout_settings',
        'whatsapp_otp_code',
        'whatsapp_otp_expires_at',
        'whatsapp_verified_at',
    ];

    protected $hidden = [
        'password',
        'remember_token',
        'whatsapp_otp',
        'whatsapp_otp_code',
        'two_factor_secret',
        'two_factor_recovery_codes',
    ];

    /** @use HasFactory<UserFactory> */
    use HasFactory, HasRoles, HasGroupRoles, Notifiable, PasskeyAuthenticatable, TwoFactorAuthenticatable, HasSpanishActivityLog {
        HasRoles::hasRole as spatieHasRole;
        HasRoles::hasAnyRole insteadof HasGroupRoles;
        HasRoles::hasAllRoles insteadof HasGroupRoles;
        HasRoles::hasPermissionTo as spatieHasPermissionTo;
        HasGroupRoles::hasPermissionTo insteadof HasRoles;
        HasGroupRoles::hasAnyPermission insteadof HasRoles;
        HasGroupRoles::hasAllPermissions insteadof HasRoles;
    }

    /**
     * Safe hasRole method that supports multi-tenancy and prevents RoleDoesNotExist exceptions.
     */
    public function hasRole($roles, ?string $guard = null): bool
    {
        if (is_string($roles) && in_array($roles, ['Super Administrador', 'super-admin', 'Super Admin'])) {
            return $this->id === 1 || \Illuminate\Support\Facades\DB::table('model_has_roles')
                ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
                ->where('model_has_roles.model_id', $this->id)
                ->whereIn('roles.name', ['Super Administrador', 'super-admin', 'Super Admin'])
                ->exists();
        }

        try {
            return $this->spatieHasRole($roles, $guard);
        } catch (\Spatie\Permission\Exceptions\RoleDoesNotExist $e) {
            return false;
        }
    }

    public function isSuperAdmin(): bool
    {
        return $this->id === 1
            || $this->empresa_id === 1
            || $this->hasRole('Super Administrador')
            || $this->hasRole('super-admin')
            || $this->hasRole('Super Admin')
            || \Illuminate\Support\Facades\DB::table('model_has_roles')
                ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
                ->where('model_has_roles.model_id', $this->id)
                ->whereIn('roles.name', ['Super Administrador', 'super-admin', 'Super Admin'])
                ->exists();
    }

    public function hasSuperAdminRole(): bool
    {
        return $this->id === 1
            || $this->hasRole('Super Administrador')
            || $this->hasRole('super-admin')
            || $this->hasRole('Super Admin')
            || \Illuminate\Support\Facades\DB::table('model_has_roles')
                ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
                ->where('model_has_roles.model_id', $this->id)
                ->whereIn('roles.name', ['Super Administrador', 'super-admin', 'Super Admin'])
                ->exists();
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'phone_verified_at' => 'datetime',
            'whatsapp_verified_at' => 'datetime',
            'whatsapp_otp_expires_at' => 'datetime',
            'two_factor_confirmed_at' => 'datetime',
            'password' => 'hashed',
            'sueldo_base' => 'decimal:2',
            'layout_settings' => 'array',
        ];
    }

    public function empresa()
    {
        return $this->belongsTo(Empresa::class);
    }

    public function sucursal()
    {
        return $this->belongsTo(Sucursal::class);
    }

    public function sucursales(): \Illuminate\Database\Eloquent\Relations\BelongsToMany
    {
        return $this->belongsToMany(Sucursal::class, 'user_sucursal', 'user_id', 'sucursal_id')
            ->withTimestamps();
    }

    public function isCompanyAdmin(): bool
    {
        if ($this->hasSuperAdminRole()) {
            return false;
        }

        if ($this->empresa_id) {
            setPermissionsTeamId($this->empresa_id);
        }

        return $this->hasRole('Administrador')
            || $this->hasRole('Admin')
            || \Illuminate\Support\Facades\DB::table('model_has_roles')
                ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
                ->where('model_has_roles.model_id', $this->id)
                ->whereIn('roles.name', ['Administrador', 'Admin'])
                ->exists();
    }

    public function getPrimarySucursalId(): ?int
    {
        if (\App\Http\Middleware\TenantSwitchMiddleware::hasOriginalSucursalFor((int) $this->id)) {
            return \App\Http\Middleware\TenantSwitchMiddleware::originalSucursalId();
        }

        $raw = $this->getRawOriginal('sucursal_id');
        if ($raw !== null && $raw !== '') {
            return (int) $raw;
        }

        return $this->sucursal_id ? (int) $this->sucursal_id : null;
    }

    public function getAvailableSucursales(): \Illuminate\Support\Collection
    {
        if ($this->hasSuperAdminRole() || ! $this->empresa_id) {
            return collect();
        }

        if ($this->isCompanyAdmin()) {
            return Sucursal::withoutGlobalScopes()
                ->where('empresa_id', $this->empresa_id)
                ->where('status', true)
                ->orderBy('nombre')
                ->get(['id', 'nombre', 'direccion', 'telefono', 'status', 'empresa_id']);
        }

        $ids = collect();
        if (\Illuminate\Support\Facades\Schema::hasTable('user_sucursal')) {
            $ids = \Illuminate\Support\Facades\DB::table('user_sucursal')
                ->where('user_id', $this->id)
                ->pluck('sucursal_id')
                ->map(fn ($id) => (int) $id);
        }

        $primaryId = $this->getPrimarySucursalId();
        if ($primaryId) {
            $ids->push($primaryId);
        }

        $uniqueIds = $ids->filter()->unique()->values()->all();
        if (empty($uniqueIds)) {
            return collect();
        }

        return Sucursal::withoutGlobalScopes()
            ->where('empresa_id', $this->empresa_id)
            ->where('status', true)
            ->whereIn('id', $uniqueIds)
            ->orderBy('nombre')
            ->get(['id', 'nombre', 'direccion', 'telefono', 'status', 'empresa_id']);
    }

    public function canAccessSucursal(?int $sucursalId): bool
    {
        if ($sucursalId === null) {
            return $this->hasSuperAdminRole() || $this->isCompanyAdmin();
        }

        if ($this->hasSuperAdminRole()) {
            return true;
        }

        return $this->getAvailableSucursales()->contains('id', $sucursalId);
    }

    public function hasMultipleSucursales(): bool
    {
        return $this->getAvailableSucursales()->count() > 1;
    }

    public function syncSucursales(array $sucursalIds, ?int $primarySucursalId = null): void
    {
        if (! \Illuminate\Support\Facades\Schema::hasTable('user_sucursal')) {
            return;
        }

        $ids = collect($sucursalIds)
            ->map(fn ($id) => (int) $id)
            ->filter(fn (int $id) => $id > 0);

        if ($primarySucursalId && $primarySucursalId > 0) {
            $ids->push((int) $primarySucursalId);
        }

        $uniqueIds = $ids->unique()->values()->all();
        if (empty($uniqueIds)) {
            $this->sucursales()->sync([]);

            return;
        }

        $validIds = Sucursal::withoutGlobalScopes()
            ->when($this->empresa_id, fn ($q) => $q->where('empresa_id', $this->empresa_id))
            ->whereIn('id', $uniqueIds)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $this->sucursales()->sync($validIds);
    }

    public function paisTelefono()
    {
        return $this->belongsTo(Pais::class, 'pais_telefono_id');
    }

    public function getTimezone(): string
    {
        if ($this->empresa) {
            return $this->empresa->getTimezone();
        }

        if ($this->empresa_id) {
            $empresa = Empresa::find($this->empresa_id);
            if ($empresa) {
                return $empresa->getTimezone();
            }
        }

        $pais = $this->paisTelefono ?? ($this->pais_telefono_id ? Pais::find($this->pais_telefono_id) : null);
        if ($pais && ! empty($pais->zona_horaria)) {
            return $pais->zona_horaria;
        }

        return config('app.timezone', 'America/Mexico_City');
    }

    public function roles(): \Illuminate\Database\Eloquent\Relations\MorphToMany
    {
        return $this->morphToMany(
            config('permission.models.role', \Spatie\Permission\Models\Role::class),
            'model',
            config('permission.table_names.model_has_roles', 'model_has_roles'),
            config('permission.column_names.model_morph_key', 'model_id'),
            app(\Spatie\Permission\PermissionRegistrar::class)->pivotRole
        )->withPivot('empresa_id');
    }

    public function empleado(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(\App\Models\Empleado::class, 'user_id');
    }

    /**
     * El modelo de usuario sincroniza automáticamente los cambios con el módulo de empleados.
     */
    protected static function booted(): void
    {
        static::saved(function ($user) {
            if (\Illuminate\Support\Facades\Schema::hasTable('empleados')) {
                try {
                    app(\App\Services\EmployeeService::class)->syncUserToEmployee($user);
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::warning("Error sincronizando usuario a empleado (User #{$user->id}): " . $e->getMessage());
                }
            }
        });

        static::deleted(function ($user) {
            if (\Illuminate\Support\Facades\Schema::hasTable('empleados')) {
                try {
                    $empleado = \App\Models\Empleado::withoutGlobalScope('multitenancy')->where('user_id', $user->id)->first();
                    if ($empleado) {
                        app(\App\Services\EmployeeService::class)->delete($empleado);
                    }
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::warning("Error eliminando empleado asociado al usuario (User #{$user->id}): " . $e->getMessage());
                }
            }
        });
    }
}

