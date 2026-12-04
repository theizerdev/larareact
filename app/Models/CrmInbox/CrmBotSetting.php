<?php

namespace App\Models\CrmInbox;

use App\Models\Sucursal;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CrmBotSetting extends CrmInboxModel
{
    protected $table = 'crm_bot_settings';

    protected $fillable = [
        'empresa_id',
        'sucursal_id',
        'is_enabled',
        'bot_name',
        'welcome_message',
        'welcome_cooldown_hours',
        'off_hours_enabled',
        'off_hours_message',
        'working_hours_start',
        'working_hours_end',
        'working_days',
        'fallback_enabled',
        'fallback_message',
        'handoff_message',
        'human_pause_minutes',
        'max_bot_replies_per_hour',
        'reply_cooldown_seconds',
        'menu_options',
    ];

    protected function casts(): array
    {
        return [
            'is_enabled' => 'boolean',
            'welcome_cooldown_hours' => 'integer',
            'off_hours_enabled' => 'boolean',
            'working_days' => 'array',
            'fallback_enabled' => 'boolean',
            'human_pause_minutes' => 'integer',
            'max_bot_replies_per_hour' => 'integer',
            'reply_cooldown_seconds' => 'integer',
            'menu_options' => 'array',
        ];
    }

    public function sucursal(): BelongsTo
    {
        return $this->belongsTo(Sucursal::class, 'sucursal_id');
    }

    public static function resolveFor(int $empresaId, ?int $sucursalId = null): ?self
    {
        if ($sucursalId !== null) {
            $branchSetting = self::query()
                ->where('empresa_id', $empresaId)
                ->where('sucursal_id', $sucursalId)
                ->first();

            if ($branchSetting) {
                return $branchSetting;
            }
        }

        return self::query()
            ->where('empresa_id', $empresaId)
            ->whereNull('sucursal_id')
            ->first();
    }

    /**
     * @return array<string, mixed>
     */
    public static function defaultsForEmpresa(int $empresaId, ?int $sucursalId = null): array
    {
        return [
            'empresa_id' => $empresaId,
            'sucursal_id' => $sucursalId,
            'is_enabled' => false,
            'bot_name' => 'Asistente FixSale',
            'welcome_message' => "¡Hola {{nombre}}! 👋 Bienvenido a *{{empresa}}*.\nResponde con el número de la opción que necesitas:",
            'welcome_cooldown_hours' => 24,
            'off_hours_enabled' => false,
            'off_hours_message' => "Gracias por escribir a *{{empresa}}*. 🌙 Nuestro horario de atención es de {{horario}}.\n\nSi deseas consultar el estado de una reparación, escribe *1* o envía tu número de orden (ej. ORD-2026-0042).",
            'working_hours_start' => '08:00',
            'working_hours_end' => '19:00',
            'working_days' => [1, 2, 3, 4, 5, 6],
            'fallback_enabled' => true,
            'fallback_message' => "No entendí tu consulta 🤔. Escribe *menu* para ver las opciones disponibles o *4* para hablar con un asesor.",
            'handoff_message' => "Perfecto {{nombre}} 🙌. Ya notifiqué a un asesor de *{{empresa}}* para que te atienda personalmente en breve.",
            'human_pause_minutes' => 720,
            'max_bot_replies_per_hour' => 12,
            'reply_cooldown_seconds' => 3,
            'menu_options' => [
                ['key' => '1', 'label' => 'Estado de mi reparación', 'action_type' => 'repair_status', 'response_text' => ''],
                ['key' => '2', 'label' => 'Consultar precios y servicios', 'action_type' => 'catalog_search', 'response_text' => ''],
                ['key' => '3', 'label' => 'Dirección y horarios', 'action_type' => 'branch_info', 'response_text' => ''],
                ['key' => '4', 'label' => 'Hablar con un asesor', 'action_type' => 'handoff_human', 'response_text' => ''],
                ['key' => '5', 'label' => 'Solicitar cotización de reparación', 'action_type' => 'lead_capture', 'response_text' => ''],
            ],
        ];
    }
}
