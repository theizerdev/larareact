<?php

namespace App\Models\CrmInbox;

use App\Models\Sucursal;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class CrmApiKey extends CrmInboxModel
{
    protected $table = 'crm_api_keys';

    public const AVAILABLE_SCOPES = [
        'messages:send',
        'conversations:read',
        'conversations:write',
        'contacts:write',
    ];

    protected $fillable = [
        'empresa_id',
        'sucursal_id',
        'name',
        'key_prefix',
        'key_hash',
        'scopes',
        'is_active',
        'last_used_at',
    ];

    protected $hidden = [
        'key_hash',
    ];

    protected function casts(): array
    {
        return [
            'scopes' => 'array',
            'is_active' => 'boolean',
            'last_used_at' => 'datetime',
        ];
    }

    public function sucursal(): BelongsTo
    {
        return $this->belongsTo(Sucursal::class, 'sucursal_id');
    }

    public function hasScope(string $scope): bool
    {
        $scopes = $this->scopes ?? [];

        return in_array('*', $scopes, true) || in_array($scope, $scopes, true);
    }

    /**
     * Genera una clave segura con prefijo crmi_ y retorna el token plano, prefijo y hash SHA-256.
     *
     * @return array{plain: string, prefix: string, hash: string}
     */
    public static function generatePlainKey(): array
    {
        $plain = 'crmi_' . Str::random(40);

        return [
            'plain' => $plain,
            'prefix' => substr($plain, 0, 12),
            'hash' => hash('sha256', $plain),
        ];
    }
}
