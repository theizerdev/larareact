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
        'budget_reminder_enabled',
        'budget_reminder_hours',
        'budget_reminder_message',
        'pickup_reminder_enabled',
        'pickup_reminder_days',
        'pickup_reminder_message',
        'csat_enabled',
        'csat_delay_hours',
        'csat_message',
        'auto_assign_enabled',
        'auto_assign_agent_ids',
        'auto_assign_last_user_id',
        'sla_warning_minutes',
        'sla_critical_minutes',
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
            'budget_reminder_enabled' => 'boolean',
            'budget_reminder_hours' => 'integer',
            'pickup_reminder_enabled' => 'boolean',
            'pickup_reminder_days' => 'integer',
            'csat_enabled' => 'boolean',
            'csat_delay_hours' => 'integer',
            'auto_assign_enabled' => 'boolean',
            'auto_assign_agent_ids' => 'array',
            'auto_assign_last_user_id' => 'integer',
            'sla_warning_minutes' => 'integer',
            'sla_critical_minutes' => 'integer',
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
            'bot_name' => 'Fixy',
            'welcome_message' => "¡Hola {{nombre}}! 👋 Soy *Fixy*, el asistente virtual de FixSale. Bienvenido(a) a *{{empresa}}*.\nResponde con el número de la opción que necesitas:",
            'welcome_cooldown_hours' => 24,
            'off_hours_enabled' => false,
            'off_hours_message' => "Gracias por escribir a *{{empresa}}*. 🌙 Nuestro horario de atención es de {{horario}}.\n\nSi deseas consultar el estado de una reparación, escribe *1* o envía tu número de orden (ej. ORD-2026-0042).",
            'working_hours_start' => '08:00',
            'working_hours_end' => '19:00',
            'working_days' => [1, 2, 3, 4, 5, 6],
            'fallback_enabled' => true,
            'fallback_message' => "No logré identificar lo que necesitas 🤔. ¿Puedes darme un poco más de detalle o decirme si quieres consultar una reparación, precios o hablar con un asesor?",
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
                ['key' => '6', 'label' => 'Crear pre-venta en borrador', 'action_type' => 'sale_draft', 'response_text' => ''],
            ],
            'budget_reminder_enabled' => false,
            'budget_reminder_hours' => 24,
            'budget_reminder_message' => "Hola *{{nombre}}* 👋 Te recordamos que tenemos listo el presupuesto de tu *{{equipo}}* (Orden *#{{orden}}*) por *{{monto}}*.\n\nResponde *APROBAR* para iniciar la reparación o *RECHAZAR* si prefieres retirarlo.\nSeguimiento: {{tracking_url}}",
            'pickup_reminder_enabled' => false,
            'pickup_reminder_days' => 3,
            'pickup_reminder_message' => "¡Hola *{{nombre}}*! 🎉 Tu *{{equipo}}* (Orden *#{{orden}}*) sigue *listo para retirar* en *{{sucursal}}*.\n\nTe esperamos en nuestro horario habitual. ¡Gracias por confiar en *{{empresa}}*!",
            'csat_enabled' => false,
            'csat_delay_hours' => 24,
            'csat_message' => "Hola *{{nombre}}* 🙌 Gracias por reparar tu *{{equipo}}* (Orden *#{{orden}}*) en *{{empresa}}*.\n\n¿Cómo calificarías nuestro servicio del *1 al 5*? (donde *5* es excelente ⭐).\nResponde con un número del *1 al 5* y, si deseas, un breve comentario.",
            'auto_assign_enabled' => false,
            'auto_assign_agent_ids' => [],
            'auto_assign_last_user_id' => null,
            'sla_warning_minutes' => 10,
            'sla_critical_minutes' => 30,
        ];
    }
}
