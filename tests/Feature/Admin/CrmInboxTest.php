<?php

namespace Tests\Feature\Admin;

use App\Events\CrmInbox\CrmConversationUpdated;
use App\Events\CrmInbox\CrmMessageReceived;
use App\Events\CrmInbox\CrmMessageSent;
use App\Events\CrmInbox\CrmMessageStatusUpdated;
use App\Models\Cliente;
use App\Models\CrmInbox\CrmApiKey;
use App\Models\CrmInbox\CrmBotRule;
use App\Models\CrmInbox\CrmBotDraft;
use App\Models\CrmInbox\CrmBotSetting;
use App\Models\CrmInbox\CrmContact;
use App\Models\CrmInbox\CrmConversation;
use App\Models\CrmInbox\CrmCsatResponse;
use App\Models\CrmInbox\CrmFollowupLog;
use App\Models\CrmInbox\CrmMessage;
use App\Models\CrmInbox\CrmScheduledMessage;
use App\Models\CrmInbox\CrmTag;
use App\Models\CrmInbox\CrmWebhook;
use App\Models\CrmInbox\CrmWebhookDelivery;
use App\Models\Empresa;
use App\Models\OrdenReparacion;
use App\Models\Pais;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\Servicio;
use App\Models\Sucursal;
use App\Models\User;
use App\Services\CrmInbox\Contracts\ChannelAdapterInterface;
use App\Services\CrmInbox\CrmFollowupService;
use App\Services\CrmInbox\CrmInboxService;
use App\Services\CrmInbox\CrmScheduledMessageService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CrmInboxTest extends TestCase
{
    private Empresa $empresa;

    private Sucursal $sucursal;

    private User $adminUser;

    protected function setUp(): void
    {
        parent::setUp();

        config(['activitylog.enabled' => false]);
        config(['database.connections.landlord' => config('database.connections.sqlite')]);
        config(['queue.default' => 'sync']);

        $this->createBaseSchema();

        Artisan::call('migrate', [
            '--path' => 'database/migrations/2026_12_04_000001_create_crm_inbox_tables.php',
            '--force' => true,
        ]);

        Artisan::call('migrate', [
            '--path' => 'database/migrations/2026_12_04_000002_create_crm_bot_tables.php',
            '--force' => true,
        ]);

        Artisan::call('migrate', [
            '--path' => 'database/migrations/2026_12_04_000004_create_crm_followups_and_csat_tables.php',
            '--force' => true,
        ]);

        Artisan::call('migrate', [
            '--path' => 'database/migrations/2026_12_04_000005_create_crm_team_productivity_tables.php',
            '--force' => true,
        ]);

        Artisan::call('migrate', [
            '--path' => 'database/migrations/2026_12_04_000006_add_crm_workflow_and_agent_availability.php',
            '--force' => true,
        ]);

        Artisan::call('migrate', [
            '--path' => 'database/migrations/2026_12_07_000001_add_crm_operational_delivery_controls.php',
            '--force' => true,
        ]);

        Artisan::call('migrate', [
            '--path' => 'database/migrations/2026_12_07_000002_add_crm_operational_features.php',
            '--force' => true,
        ]);

        Artisan::call('migrate', [
            '--path' => 'database/migrations/2026_12_07_000003_add_crm_bot_fallback_recovery.php',
            '--force' => true,
        ]);

        Artisan::call('migrate', [
            '--path' => 'database/migrations/2026_12_07_000004_create_crm_bot_drafts_table.php',
            '--force' => true,
        ]);

        Artisan::call('migrate', [
            '--path' => 'database/migrations/2026_12_07_000005_add_sale_draft_bot_menu_option.php',
            '--force' => true,
        ]);

        $this->seedFixtures();
    }

    private function createBaseSchema(): void
    {
        Schema::create('pais', function (Blueprint $table) {
            $table->id();
            $table->string('nombre');
            $table->string('codigo_iso2', 4)->nullable();
            $table->string('codigo_telefonico', 10)->default('+58');
            $table->string('simbolo_moneda', 10)->default('$');
            $table->string('moneda_principal', 10)->default('USD');
            $table->decimal('impuesto_predeterminado', 5, 2)->default(16.00);
            $table->string('zona_horaria')->default('America/Caracas');
            $table->boolean('activo')->default(true);
            $table->timestamps();
        });

        Schema::create('empresas', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('pais_id')->nullable();
            $table->unsignedBigInteger('pais_telefono_id')->nullable();
            $table->string('razon_social');
            $table->string('nombre_comercial')->nullable();
            $table->string('documento')->nullable();
            $table->string('zona_horaria')->nullable();
            $table->string('whatsapp_api_key')->nullable();
            $table->string('whatsapp_api_url')->nullable();
            $table->string('whatsapp_proxy_url')->nullable();
            $table->decimal('whatsapp_balance_usd', 10, 4)->default(5.0000);
            $table->integer('whatsapp_messages_used_cycle')->default(0);
            $table->integer('whatsapp_rollover_messages')->default(0);
            $table->timestamp('whatsapp_cycle_reset_at')->nullable();
            $table->string('subscription_status')->default('active');
            $table->timestamp('trial_ends_at')->nullable();
            $table->timestamp('subscription_expires_at')->nullable();
            $table->integer('max_sucursales')->default(5);
            $table->boolean('status')->default(true);
            $table->timestamps();
        });

        Schema::create('sucursales', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('empresa_id')->nullable();
            $table->unsignedBigInteger('pais_telefono_id')->nullable();
            $table->string('nombre');
            $table->string('telefono')->nullable();
            $table->string('direccion')->nullable();
            $table->decimal('latitud', 11, 8)->nullable();
            $table->decimal('longitud', 11, 8)->nullable();
            $table->boolean('status')->default(true);
            $table->string('whatsapp_instance')->nullable();
            $table->string('whatsapp_phone')->nullable();
            $table->string('whatsapp_status')->default('connected');
            $table->boolean('whatsapp_active')->default(true);
            $table->integer('whatsapp_rate_limit')->default(200);
            $table->integer('whatsapp_hourly_limit')->default(25);
            $table->boolean('whatsapp_warmup_mode')->default(true);
            $table->boolean('whatsapp_working_hours_enabled')->default(false);
            $table->string('whatsapp_working_hours_start')->default('08:00');
            $table->string('whatsapp_working_hours_end')->default('20:00');
            $table->boolean('whatsapp_simulate_typing')->default(false);
            $table->decimal('whatsapp_typing_min_sec', 4, 1)->default(2.0);
            $table->decimal('whatsapp_typing_max_sec', 4, 1)->default(6.0);
            $table->integer('whatsapp_delay_min_sec')->default(8);
            $table->integer('whatsapp_delay_max_sec')->default(20);
            $table->integer('whatsapp_batch_size')->default(10);
            $table->integer('whatsapp_batch_pause_sec')->default(60);
            $table->boolean('whatsapp_verify_number')->default(false);
            $table->boolean('whatsapp_queue_paused')->default(false);
            $table->string('whatsapp_proxy_url')->nullable();
            $table->timestamp('whatsapp_last_connected')->nullable();
            $table->timestamp('whatsapp_connected_at')->nullable();
            $table->timestamps();
        });

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('username')->nullable();
            $table->string('email')->unique();
            $table->string('password');
            $table->string('telefono')->nullable();
            $table->unsignedBigInteger('pais_telefono_id')->nullable();
            $table->unsignedBigInteger('empresa_id')->nullable();
            $table->unsignedBigInteger('sucursal_id')->nullable();
            $table->string('status')->default('activo');
            $table->timestamps();
        });

        Schema::create('roles', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('empresa_id')->nullable();
            $table->string('name');
            $table->string('guard_name')->default('web');
            $table->timestamps();
        });

        Schema::create('model_has_roles', function (Blueprint $table) {
            $table->unsignedBigInteger('role_id');
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');
            $table->unsignedBigInteger('empresa_id')->nullable();
        });

        Schema::create('permissions', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('guard_name')->default('web');
            $table->timestamps();
        });

        Schema::create('model_has_permissions', function (Blueprint $table) {
            $table->unsignedBigInteger('permission_id');
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');
            $table->unsignedBigInteger('empresa_id')->nullable();
        });

        Schema::create('role_has_permissions', function (Blueprint $table) {
            $table->unsignedBigInteger('permission_id');
            $table->unsignedBigInteger('role_id');
        });

        Schema::create('subscriptions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('empresa_id');
            $table->unsignedBigInteger('plan_id')->nullable();
            $table->string('nombre_plan')->nullable();
            $table->integer('ciclo_meses')->default(1);
            $table->integer('max_sucursales')->default(5);
            $table->decimal('monto_total', 10, 2)->default(0);
            $table->timestamp('fecha_inicio')->nullable();
            $table->timestamp('fecha_vencimiento')->nullable();
            $table->string('estado')->default('active');
            $table->timestamps();
        });

        Schema::create('productos', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('empresa_id')->nullable();
            $table->unsignedBigInteger('sucursal_id')->nullable();
            $table->string('nombre')->default('Prod');
            $table->boolean('usa_inventario')->default(false);
            $table->boolean('estado')->default(true);
            $table->integer('stock')->default(0);
            $table->integer('stock_minimo')->default(0);
            $table->timestamps();
        });

        Schema::create('servicios', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('empresa_id')->nullable();
            $table->unsignedBigInteger('sucursal_id')->nullable();
            $table->string('nombre');
            $table->string('codigo')->nullable();
            $table->text('descripcion')->nullable();
            $table->decimal('precio', 12, 2)->default(0);
            $table->boolean('estado')->default(true);
            $table->timestamps();
        });

        Schema::create('whatsapp_messages', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('empresa_id')->nullable();
            $table->unsignedBigInteger('sucursal_id')->nullable();
            $table->string('instance_name')->nullable();
            $table->string('message_id')->nullable();
            $table->unsignedBigInteger('template_id')->nullable();
            $table->string('recipient_phone');
            $table->string('recipient_name')->nullable();
            $table->text('message_content')->nullable();
            $table->json('variables')->nullable();
            $table->string('status')->default('queued');
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('scheduled_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('read_at')->nullable();
            $table->text('error_message')->nullable();
            $table->string('direction')->default('outbound');
            $table->unsignedBigInteger('created_by')->nullable();
            $table->decimal('cost', 10, 4)->default(0);
            $table->json('metadata')->nullable();
            $table->integer('retry_count')->default(0);
            $table->timestamps();
        });

        Schema::create('whatsapp_pricing_settings', function (Blueprint $table) {
            $table->id();
            $table->decimal('costo_por_mensaje_usd', 8, 4)->default(0.0050);
            $table->integer('mensajes_gratis_defecto')->default(500);
            $table->integer('max_mensajes_acumulados_defecto')->default(1000);
            $table->integer('min_compra_mensajes')->default(100);
            $table->json('paquetes_recarga')->nullable();
            $table->boolean('cobro_activo')->default(false);
            $table->timestamps();
        });

        Schema::create('whatsapp_wallet_transactions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('empresa_id');
            $table->unsignedBigInteger('whatsapp_message_id')->nullable();
            $table->string('tipo');
            $table->decimal('monto_usd', 10, 4)->default(0);
            $table->string('descripcion')->nullable();
            $table->timestamps();
        });

        Schema::create('clientes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('empresa_id')->nullable();
            $table->unsignedBigInteger('sucursal_id')->nullable();
            $table->string('nombre');
            $table->string('telefono')->nullable();
            $table->string('email')->nullable();
            $table->string('direccion')->nullable();
            $table->decimal('limite_credito', 12, 2)->default(0);
            $table->decimal('saldo_pendiente', 12, 2)->default(0);
            $table->boolean('estado')->default(true);
            $table->timestamps();
        });

        Schema::create('ordenes_reparacion', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('empresa_id')->nullable();
            $table->unsignedBigInteger('sucursal_id')->nullable();
            $table->string('numero_orden');
            $table->unsignedBigInteger('cliente_id')->nullable();
            $table->unsignedBigInteger('tecnico_id')->nullable();
            $table->string('cliente_nombre')->nullable();
            $table->string('cliente_telefono')->nullable();
            $table->string('tipo_dispositivo')->default('Smartphone');
            $table->string('marca_nombre')->nullable();
            $table->string('modelo_nombre')->nullable();
            $table->text('descripcion_falla')->nullable();
            $table->string('estado_orden')->default('recibido');
            $table->decimal('costo_mano_obra', 12, 2)->default(0);
            $table->decimal('costo_repuestos', 12, 2)->default(0);
            $table->decimal('costo_estimado', 12, 2)->default(0);
            $table->decimal('anticipo', 12, 2)->default(0);
            $table->decimal('saldo_restante', 12, 2)->default(0);
            $table->dateTime('fecha_recepcion')->nullable();
            $table->dateTime('fecha_entrega')->nullable();
            $table->timestamps();
        });

        Schema::create('orden_reparacion_historial', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('orden_id');
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('estado_anterior')->nullable();
            $table->string('estado_nuevo')->nullable();
            $table->text('comentario')->nullable();
            $table->text('mensaje_whatsapp')->nullable();
            $table->timestamps();
        });

        Schema::create('sales', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('empresa_id')->nullable();
            $table->unsignedBigInteger('sucursal_id')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('cliente_id')->nullable();
            $table->string('codigo_ticket');
            $table->string('cliente_nombre')->nullable();
            $table->string('metodo_pago')->nullable();
            $table->decimal('subtotal', 12, 2)->default(0);
            $table->decimal('impuesto', 12, 2)->default(0);
            $table->decimal('descuento', 12, 2)->default(0);
            $table->decimal('total', 12, 2)->default(0);
            $table->string('estado')->default('completada');
            $table->boolean('es_credito')->default(false);
            $table->decimal('saldo_credito', 12, 2)->default(0);
            $table->text('notas')->nullable();
            $table->timestamps();
        });

        Schema::create('sale_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('sale_id');
            $table->string('nombre');
            $table->integer('cantidad')->default(1);
            $table->decimal('precio_unitario', 12, 2)->default(0);
            $table->decimal('subtotal', 12, 2)->default(0);
            $table->timestamps();
        });
    }

    private function seedFixtures(): void
    {
        $pais = Pais::create([
            'nombre' => 'Venezuela',
            'codigo_iso2' => 'VE',
            'codigo_telefonico' => '+58',
            'simbolo_moneda' => '$',
            'moneda_principal' => 'USD',
        ]);

        $this->empresa = Empresa::create([
            'pais_id' => $pais->id,
            'pais_telefono_id' => $pais->id,
            'razon_social' => 'FixSale Test CA',
            'nombre_comercial' => 'FixSale Demo',
            'whatsapp_api_key' => 'test_wa_key',
            'status' => true,
        ]);

        $this->sucursal = Sucursal::create([
            'empresa_id' => $this->empresa->id,
            'pais_telefono_id' => $pais->id,
            'nombre' => 'Sede Principal',
            'whatsapp_instance' => 'sucursal_demo_1',
            'whatsapp_status' => 'connected',
            'whatsapp_active' => true,
            'status' => true,
        ]);

        $this->adminUser = User::create([
            'name' => 'Agente Demo',
            'email' => 'agente@fixsale.test',
            'password' => bcrypt('secret'),
            'empresa_id' => $this->empresa->id,
            'sucursal_id' => $this->sucursal->id,
        ]);
    }

    public function test_dashboard_metrics_endpoint_returns_tenant_whatsapp_activity(): void
    {
        $contact = CrmContact::create([
            'empresa_id' => $this->empresa->id,
            'sucursal_id' => $this->sucursal->id,
            'phone' => '584140009999',
            'name' => 'Dashboard Cliente',
        ]);
        $conversation = CrmConversation::create([
            'empresa_id' => $this->empresa->id,
            'sucursal_id' => $this->sucursal->id,
            'channel' => 'whatsapp',
            'contact_id' => $contact->id,
            'assigned_user_id' => $this->adminUser->id,
            'status' => CrmConversation::STATUS_OPEN,
            'unread_count' => 1,
            'last_customer_message_at' => now()->subMinutes(30),
            'last_agent_reply_at' => now()->subMinutes(25),
            'first_customer_message_at' => now()->subMinutes(4),
            'first_agent_response_at' => now()->subMinutes(2),
        ]);

        CrmMessage::create([
            'conversation_id' => $conversation->id,
            'direction' => CrmMessage::DIRECTION_INBOUND,
            'body' => 'Consulta de prueba',
            'created_at' => now()->subMinutes(4),
            'updated_at' => now()->subMinutes(4),
        ]);
        CrmMessage::create([
            'conversation_id' => $conversation->id,
            'direction' => CrmMessage::DIRECTION_OUTBOUND,
            'body' => 'Respuesta de prueba',
            'status' => 'read',
            'created_at' => now()->subMinutes(2),
            'updated_at' => now()->subMinutes(2),
        ]);
        CrmMessage::create([
            'conversation_id' => $conversation->id,
            'direction' => CrmMessage::DIRECTION_OUTBOUND,
            'body' => 'Respuesta automatizada',
            'status' => 'sent',
            'metadata' => ['is_bot' => true, 'bot_meta' => ['source' => 'fallback']],
            'created_at' => now()->subMinutes(1),
            'updated_at' => now()->subMinutes(1),
        ]);

        $this->assertNotNull($conversation->fresh()->first_customer_message_at);
        $this->assertNotNull($conversation->fresh()->first_agent_response_at);

        $this->actingAs($this->adminUser)
            ->withoutMiddleware([\App\Http\Middleware\EnsureWhatsAppIsVerified::class])
            ->getJson('/admin/crm-inbox/api/dashboard?period=7')
            ->assertOk()
            ->assertJsonPath('metrics.open_conversations', 1)
            ->assertJsonPath('metrics.unread_conversations', 1)
            ->assertJsonPath('metrics.whatsapp_inbound_last_24h', 1)
            ->assertJsonPath('metrics.whatsapp_outbound_last_24h', 2)
            ->assertJsonPath('metrics.whatsapp_lines_connected', 1)
            ->assertJsonPath('metrics.whatsapp_outbound_status.read', 1)
            ->assertJsonPath('metrics.bot_replies', 1)
            ->assertJsonPath('metrics.bot_fallbacks', 1)
            ->assertJsonPath('pipelineStats.0.total', 1)
            ->assertJsonPath('metrics.average_first_response_minutes', 2)
            ->assertJsonCount(7, 'trend')
            ->assertJsonPath('agentStats.0.name', $this->adminUser->name);
    }

    public function test_contact_pipeline_requires_a_loss_reason_and_persists_stage(): void
    {
        $contact = CrmContact::create([
            'empresa_id' => $this->empresa->id,
            'sucursal_id' => $this->sucursal->id,
            'phone' => '584140001234',
            'name' => 'Pipeline Cliente',
        ]);

        $this->actingAs($this->adminUser)
            ->withoutMiddleware([\App\Http\Middleware\EnsureWhatsAppIsVerified::class])
            ->patchJson("/admin/crm-inbox/api/contacts/{$contact->id}", [
                'pipeline_stage' => 'lost',
                'pipeline_lost_reason' => '',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('pipeline_lost_reason');

        $this->actingAs($this->adminUser)
            ->withoutMiddleware([\App\Http\Middleware\EnsureWhatsAppIsVerified::class])
            ->patchJson("/admin/crm-inbox/api/contacts/{$contact->id}", [
                'pipeline_stage' => 'proposal',
            ])
            ->assertOk()
            ->assertJsonPath('contact.pipeline_stage', 'proposal');

        $this->assertNotNull($contact->fresh()->pipeline_updated_at);
    }

    public function test_conversation_tasks_can_be_assigned_and_completed(): void
    {
        $contact = CrmContact::create([
            'empresa_id' => $this->empresa->id,
            'phone' => '584140005678',
            'name' => 'Tareas Cliente',
        ]);
        $conversation = CrmConversation::create([
            'empresa_id' => $this->empresa->id,
            'contact_id' => $contact->id,
            'status' => CrmConversation::STATUS_OPEN,
        ]);

        $response = $this->actingAs($this->adminUser)
            ->withoutMiddleware([\App\Http\Middleware\EnsureWhatsAppIsVerified::class])
            ->postJson("/admin/crm-inbox/api/conversations/{$conversation->id}/tasks", [
                'title' => 'Enviar cotización',
                'assigned_user_id' => $this->adminUser->id,
                'due_at' => now()->addDay()->toIso8601String(),
            ])
            ->assertCreated()
            ->assertJsonPath('task.status', 'open')
            ->assertJsonPath('task.assigned_user.id', $this->adminUser->id);

        $taskId = $response->json('task.id');
        $this->actingAs($this->adminUser)
            ->withoutMiddleware([\App\Http\Middleware\EnsureWhatsAppIsVerified::class])
            ->patchJson("/admin/crm-inbox/api/tasks/{$taskId}", ['status' => 'completed'])
            ->assertOk()
            ->assertJsonPath('task.status', 'completed');
        $this->assertNotNull($conversation->tasks()->findOrFail($taskId)->completed_at);
    }

    public function test_sla_escalations_are_recorded_once_per_customer_message(): void
    {
        $contact = CrmContact::create([
            'empresa_id' => $this->empresa->id,
            'phone' => '584140007890',
            'name' => 'SLA Cliente',
        ]);
        $conversation = CrmConversation::create([
            'empresa_id' => $this->empresa->id,
            'contact_id' => $contact->id,
            'assigned_user_id' => $this->adminUser->id,
            'status' => CrmConversation::STATUS_OPEN,
            'last_customer_message_at' => now()->subMinutes(35),
        ]);
        Event::fake([CrmConversationUpdated::class]);

        Artisan::call('crm-inbox:escalate-sla');
        Artisan::call('crm-inbox:escalate-sla');

        $this->assertSame(1, DB::table('crm_conversation_events')
            ->where('conversation_id', $conversation->id)
            ->where('event_type', 'sla_warning')
            ->count());
        $this->assertSame(1, DB::table('crm_conversation_events')
            ->where('conversation_id', $conversation->id)
            ->where('event_type', 'sla_critical')
            ->count());
    }

    public function test_conversation_list_paginates_beyond_the_first_hundred_results(): void
    {
        for ($index = 1; $index <= 101; $index++) {
            $contact = CrmContact::create([
                'empresa_id' => $this->empresa->id,
                'phone' => '584140' . str_pad((string) $index, 6, '0', STR_PAD_LEFT),
                'name' => 'Contacto ' . $index,
            ]);

            CrmConversation::create([
                'empresa_id' => $this->empresa->id,
                'channel' => 'whatsapp',
                'contact_id' => $contact->id,
                'status' => CrmConversation::STATUS_OPEN,
                'last_message_at' => now()->subSeconds($index),
            ]);
        }

        $this->actingAs($this->adminUser)
            ->withoutMiddleware([\App\Http\Middleware\EnsureWhatsAppIsVerified::class])
            ->getJson('/admin/crm-inbox/api/conversations?page=1')
            ->assertOk()
            ->assertJsonCount(100, 'conversations')
            ->assertJsonPath('page', 1)
            ->assertJsonPath('has_more', true)
            ->assertJsonPath('total', 101);

        $this->actingAs($this->adminUser)
            ->withoutMiddleware([\App\Http\Middleware\EnsureWhatsAppIsVerified::class])
            ->getJson('/admin/crm-inbox/api/conversations?page=2')
            ->assertOk()
            ->assertJsonCount(1, 'conversations')
            ->assertJsonPath('page', 2)
            ->assertJsonPath('has_more', false);
    }

    public function test_inbound_message_creates_contact_conversation_message_and_saves_media(): void
    {
        Storage::fake('public');

        $pngOnePixelBase64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

        $resp = $this->postJson('/api/whatsapp/webhook', [
            'event' => 'inbound_message',
            'data' => [
                'instance' => 'sucursal_demo_1',
                'from' => '584121112233',
                'push_name' => 'Carlos Méndez',
                'message_id' => 'WA_MSG_001',
                'text' => 'Hola, envío foto del equipo',
                'is_media' => true,
                'media_type' => 'image',
                'mime_type' => 'image/png',
                'filename' => 'pantalla.png',
                'media_base64' => $pngOnePixelBase64,
            ],
        ]);

        $resp->assertOk()->assertJson(['success' => true]);

        $contact = CrmContact::where('empresa_id', $this->empresa->id)->where('phone', '584121112233')->first();
        $this->assertNotNull($contact);
        $this->assertSame('Carlos Méndez', $contact->name);

        $conversation = CrmConversation::where('contact_id', $contact->id)->first();
        $this->assertNotNull($conversation);
        $this->assertSame('open', $conversation->status);
        $this->assertSame(1, $conversation->unread_count);

        $message = CrmMessage::where('conversation_id', $conversation->id)->first();
        $this->assertNotNull($message);
        $this->assertSame('inbound', $message->direction);
        $this->assertSame('image', $message->message_type);
        $this->assertNotNull($message->media_path);
        Storage::disk('public')->assertExists($message->media_path);

        // Idempotencia ante reenvío del mismo message_id
        $this->postJson('/api/whatsapp/webhook', [
            'event' => 'inbound_message',
            'data' => [
                'instance' => 'sucursal_demo_1',
                'from' => '584121112233',
                'message_id' => 'WA_MSG_001',
                'text' => 'Hola, envío foto del equipo',
            ],
        ])->assertOk();

        $this->assertSame(1, CrmMessage::where('conversation_id', $conversation->id)->count());
    }

    public function test_receipt_update_updates_status_without_downgrading_read(): void
    {
        $contact = CrmContact::create([
            'empresa_id' => $this->empresa->id,
            'sucursal_id' => $this->sucursal->id,
            'phone' => '584140001122',
        ]);
        $conversation = CrmConversation::create([
            'empresa_id' => $this->empresa->id,
            'sucursal_id' => $this->sucursal->id,
            'channel' => 'whatsapp',
            'contact_id' => $contact->id,
            'status' => 'open',
        ]);
        $msg = CrmMessage::create([
            'conversation_id' => $conversation->id,
            'external_message_id' => 'EXT_999',
            'direction' => 'outbound',
            'message_type' => 'text',
            'body' => 'Tu equipo está listo',
            'status' => 'sent',
        ]);

        $this->postJson('/api/whatsapp/webhook', [
            'event' => 'receipt_update',
            'data' => [
                'instance' => 'sucursal_demo_1',
                'message_id' => 'EXT_999',
                'status' => 'delivered',
            ],
        ])->assertOk();
        $this->assertSame('delivered', $msg->fresh()->status);

        $this->postJson('/api/whatsapp/webhook', [
            'event' => 'receipt_update',
            'data' => [
                'instance' => 'sucursal_demo_1',
                'message_id' => 'EXT_999',
                'status' => 'read',
            ],
        ])->assertOk();
        $this->assertSame('read', $msg->fresh()->status);

        // No debe degradar 'read' a 'delivered'
        $this->postJson('/api/whatsapp/webhook', [
            'event' => 'receipt_update',
            'data' => [
                'instance' => 'sucursal_demo_1',
                'message_id' => 'EXT_999',
                'status' => 'delivered',
            ],
        ])->assertOk();
        $this->assertSame('read', $msg->fresh()->status);
    }

    public function test_internal_notes_never_invoke_channel_adapter(): void
    {
        $mockAdapter = $this->createMock(ChannelAdapterInterface::class);
        $mockAdapter->expects($this->never())->method('sendText');
        $mockAdapter->expects($this->never())->method('sendMedia');

        $this->app->instance(ChannelAdapterInterface::class, $mockAdapter);

        $contact = CrmContact::create([
            'empresa_id' => $this->empresa->id,
            'sucursal_id' => $this->sucursal->id,
            'phone' => '584145556677',
            'name' => 'Ana Ruiz',
        ]);
        $conversation = CrmConversation::create([
            'empresa_id' => $this->empresa->id,
            'sucursal_id' => $this->sucursal->id,
            'channel' => 'whatsapp',
            'contact_id' => $contact->id,
            'status' => 'open',
            'unread_count' => 2,
        ]);

        $service = app(CrmInboxService::class);
        $note = $service->sendMessage($conversation, 'Nota para técnico: revisar batería', $this->adminUser->id, [
            'is_internal_note' => true,
        ]);

        $this->assertSame('internal_note', $note->direction);
        $this->assertSame('note', $note->message_type);
        $this->assertSame(0, $conversation->fresh()->unread_count);
    }

    public function test_public_rest_api_validates_api_key_scopes_and_endpoints(): void
    {
        $mockAdapter = $this->createMock(ChannelAdapterInterface::class);
        $mockAdapter->method('sendText')->willReturn([
            'success' => true,
            'external_message_id' => 'OUT_ABC_1',
            'whatsapp_message_id' => 10,
            'status' => 'sent',
            'instance_name' => 'sucursal_demo_1',
            'error' => null,
        ]);
        $mockAdapter->method('getHealth')->willReturn([
            'channel' => 'whatsapp',
            'connected' => true,
            'connection_state' => 'CONNECTED',
        ]);
        $this->app->instance(ChannelAdapterInterface::class, $mockAdapter);

        // Sin API key -> 401
        $this->getJson('/api/v1/crm-inbox/health')->assertStatus(401);

        // API key inválida -> 401
        $this->getJson('/api/v1/crm-inbox/health', ['X-API-Key' => 'crmi_invalida'])
            ->assertStatus(401);

        // API key revocada -> 401
        $revoked = CrmApiKey::generatePlainKey();
        CrmApiKey::create([
            'empresa_id' => $this->empresa->id,
            'sucursal_id' => $this->sucursal->id,
            'name' => 'Revocada',
            'key_prefix' => $revoked['prefix'],
            'key_hash' => $revoked['hash'],
            'scopes' => ['conversations:read'],
            'is_active' => false,
        ]);
        $this->getJson('/api/v1/crm-inbox/health', ['X-API-Key' => $revoked['plain']])
            ->assertStatus(401);

        // API key limitada solo a conversations:read -> 403 en messages/send
        $readOnly = CrmApiKey::generatePlainKey();
        CrmApiKey::create([
            'empresa_id' => $this->empresa->id,
            'sucursal_id' => $this->sucursal->id,
            'name' => 'Solo Lectura',
            'key_prefix' => $readOnly['prefix'],
            'key_hash' => $readOnly['hash'],
            'scopes' => ['conversations:read'],
            'is_active' => true,
        ]);
        $this->postJson('/api/v1/crm-inbox/messages/send', [
            'phone' => '584129998877',
            'message' => 'Test',
        ], ['X-API-Key' => $readOnly['plain']])->assertStatus(403);

        // API key completa usando Authorization: Bearer
        $full = CrmApiKey::generatePlainKey();
        CrmApiKey::create([
            'empresa_id' => $this->empresa->id,
            'sucursal_id' => $this->sucursal->id,
            'name' => 'WispHub Full',
            'key_prefix' => $full['prefix'],
            'key_hash' => $full['hash'],
            'scopes' => CrmApiKey::AVAILABLE_SCOPES,
            'is_active' => true,
        ]);
        $authHeaders = ['Authorization' => 'Bearer ' . $full['plain']];

        $this->getJson('/api/v1/crm-inbox/health', $authHeaders)
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('whatsapp.connected', true);

        $sendResp = $this->postJson('/api/v1/crm-inbox/messages/send', [
            'phone' => '584129998877',
            'name' => 'Cliente WispHub',
            'message' => 'Tu factura está disponible',
        ], $authHeaders);

        $sendResp->assertStatus(201)->assertJsonPath('ok', true);
        $convId = $sendResp->json('conversation.id');

        $this->getJson('/api/v1/crm-inbox/conversations', $authHeaders)
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $this->getJson("/api/v1/crm-inbox/conversations/{$convId}/messages", $authHeaders)
            ->assertOk()
            ->assertJsonCount(1, 'messages.data');

        $this->patchJson("/api/v1/crm-inbox/conversations/{$convId}", [
            'status' => 'pending',
            'tags' => ['WispHub', 'Cobranza'],
        ], $authHeaders)
            ->assertOk()
            ->assertJsonPath('conversation.status', 'pending');

        $this->postJson('/api/v1/crm-inbox/contacts/upsert', [
            'phone' => '584129998877',
            'external_ref' => 'WISP-4501',
            'custom_fields' => ['plan' => 'Fibra 200MB'],
        ], $authHeaders)
            ->assertOk()
            ->assertJsonPath('contact.external_ref', 'WISP-4501');
    }

    public function test_outbound_webhook_signs_payload_with_hmac_sha256_and_logs_delivery(): void
    {
        Http::fake([
            'https://externo.test/*' => Http::response(['received' => true], 200),
        ]);

        $secret = 'whsec_test_secret_123456';
        $webhook = CrmWebhook::create([
            'empresa_id' => $this->empresa->id,
            'sucursal_id' => $this->sucursal->id,
            'name' => 'Sistema Externo',
            'url' => 'https://externo.test/hooks/crm-inbox',
            'secret' => $secret,
            'events' => ['message.received'],
            'is_active' => true,
        ]);

        $this->postJson('/api/whatsapp/webhook', [
            'event' => 'inbound_message',
            'data' => [
                'instance' => 'sucursal_demo_1',
                'from' => '584247778899',
                'push_name' => 'Luis',
                'message_id' => 'WA_HMAC_1',
                'text' => 'Necesito soporte',
            ],
        ])->assertOk();

        Http::assertSent(function (HttpRequest $request) use ($secret) {
            $event = $request->header('X-CRMInbox-Event')[0] ?? '';
            $timestamp = $request->header('X-CRMInbox-Timestamp')[0] ?? '';
            $signature = $request->header('X-CRMInbox-Signature')[0] ?? '';
            $expected = 'sha256=' . hash_hmac('sha256', $timestamp . '.' . $request->body(), $secret);

            return $request->url() === 'https://externo.test/hooks/crm-inbox'
                && $event === 'message.received'
                && hash_equals($expected, $signature);
        });

        $delivery = CrmWebhookDelivery::where('webhook_id', $webhook->id)->first();
        $this->assertNotNull($delivery);
        $this->assertTrue($delivery->succeeded);
        $this->assertSame(200, $delivery->response_status);
        $this->assertSame('message.received', $delivery->event);
    }

    public function test_contact_enrichment_links_fixsale_cliente_and_ordenes_reparacion(): void
    {
        $cliente = Cliente::create([
            'empresa_id' => $this->empresa->id,
            'sucursal_id' => $this->sucursal->id,
            'nombre' => 'María Gómez',
            'telefono' => '04123334455',
            'email' => 'maria@test.com',
            'saldo_pendiente' => 25.50,
            'estado' => true,
        ]);

        OrdenReparacion::create([
            'empresa_id' => $this->empresa->id,
            'sucursal_id' => $this->sucursal->id,
            'numero_orden' => 'ORD-2026-0042',
            'cliente_id' => $cliente->id,
            'cliente_nombre' => 'María Gómez',
            'cliente_telefono' => '04123334455',
            'tipo_dispositivo' => 'Smartphone',
            'marca_nombre' => 'Samsung',
            'modelo_nombre' => 'Galaxy S23',
            'estado_orden' => 'en_reparacion',
            'costo_estimado' => 120.00,
            'saldo_restante' => 60.00,
            'fecha_recepcion' => now(),
        ]);

        Sale::create([
            'empresa_id' => $this->empresa->id,
            'sucursal_id' => $this->sucursal->id,
            'cliente_id' => $cliente->id,
            'codigo_ticket' => 'VTA-00015',
            'cliente_nombre' => 'María Gómez',
            'metodo_pago' => 'efectivo',
            'total' => 45.00,
            'estado' => 'completada',
            'es_credito' => false,
            'saldo_credito' => 0,
        ]);

        $contact = CrmContact::create([
            'empresa_id' => $this->empresa->id,
            'sucursal_id' => $this->sucursal->id,
            'phone' => '584123334455',
            'name' => 'María',
        ]);

        $context = app(CrmInboxService::class)->enrichContactContext($contact);

        $this->assertNotNull($context['cliente']);
        $this->assertSame('María Gómez', $context['cliente']['nombre']);
        $this->assertCount(1, $context['ordenes_reparacion']);
        $this->assertSame('ORD-2026-0042', $context['ordenes_reparacion'][0]['numero_orden']);
        $this->assertStringContainsString('/reparacion/' . $this->empresa->id . '/consultar/ORD-2026-0042', $context['ordenes_reparacion'][0]['tracking_url']);
        $this->assertCount(1, $context['ventas_recientes']);
        $this->assertSame('VTA-00015', $context['ventas_recientes'][0]['codigo_ticket']);
    }

    public function test_promote_crm_contact_to_fixsale_client(): void
    {
        $contact = CrmContact::create([
            'empresa_id' => $this->empresa->id,
            'sucursal_id' => $this->sucursal->id,
            'phone' => '584241234567',
            'name' => 'Pedro Nuevo',
            'email' => 'pedro@nuevo.test',
        ]);

        $this->actingAs($this->adminUser)
            ->withoutMiddleware([\App\Http\Middleware\EnsureWhatsAppIsVerified::class])
            ->postJson("/admin/crm-inbox/api/contacts/{$contact->id}/promote-client")
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('cliente.nombre', 'Pedro Nuevo')
            ->assertJsonPath('fixsale_context.cliente.nombre', 'Pedro Nuevo');

        $this->assertDatabaseHas('clientes', [
            'empresa_id' => $this->empresa->id,
            'telefono' => '584241234567',
            'nombre' => 'Pedro Nuevo',
        ]);
    }

    public function test_crm_inbox_events_broadcast_on_private_empresa_channel_with_expected_payloads(): void
    {
        Event::fake([
            CrmMessageReceived::class,
            CrmMessageSent::class,
            CrmMessageStatusUpdated::class,
            CrmConversationUpdated::class,
        ]);

        $mockAdapter = $this->createMock(ChannelAdapterInterface::class);
        $mockAdapter->method('sendText')->willReturn([
            'success' => true,
            'external_message_id' => 'EXT_WS_1',
            'whatsapp_message_id' => null,
            'status' => 'sent',
            'instance_name' => 'sucursal_demo_1',
            'error' => null,
        ]);
        $this->app->instance(ChannelAdapterInterface::class, $mockAdapter);

        $service = app(CrmInboxService::class);

        $inbound = $service->handleInboundMessage([
            'instance' => 'sucursal_demo_1',
            'from' => '584127770011',
            'push_name' => 'Cliente WS',
            'message_id' => 'IN_WS_1',
            'text' => 'Hola en vivo',
        ], $this->sucursal);

        $this->assertNotNull($inbound);
        $conversation = $inbound->conversation;
        $expectedChannel = 'private-crm-inbox.empresa.' . $this->empresa->id;

        Event::assertDispatched(CrmMessageReceived::class, function (CrmMessageReceived $ev) use ($expectedChannel) {
            return $ev->broadcastAs() === 'message.received'
                && $ev->broadcastOn()[0]->name === $expectedChannel
                && ($ev->broadcastWith()['message']['body'] ?? null) === 'Hola en vivo';
        });

        $service->sendMessage($conversation, 'Respuesta inmediata', $this->adminUser->id);

        Event::assertDispatched(CrmMessageSent::class, function (CrmMessageSent $ev) use ($expectedChannel) {
            return $ev->broadcastAs() === 'message.sent'
                && $ev->broadcastOn()[0]->name === $expectedChannel
                && ($ev->broadcastWith()['message']['external_message_id'] ?? null) === 'EXT_WS_1';
        });

        $service->handleReceiptUpdate([
            'message_id' => 'EXT_WS_1',
            'status' => 'read',
        ]);

        Event::assertDispatched(CrmMessageStatusUpdated::class, function (CrmMessageStatusUpdated $ev) use ($expectedChannel) {
            return $ev->broadcastAs() === 'message.status'
                && $ev->broadcastOn()[0]->name === $expectedChannel
                && ($ev->broadcastWith()['status'] ?? null) === 'read';
        });

        $service->notifyConversationUpdated($conversation);

        Event::assertDispatched(CrmConversationUpdated::class, function (CrmConversationUpdated $ev) use ($expectedChannel, $conversation) {
            return $ev->broadcastAs() === 'conversation.updated'
                && $ev->broadcastOn()[0]->name === $expectedChannel
                && ($ev->broadcastWith()['conversation']['id'] ?? null) === $conversation->id;
        });
    }

    public function test_bot_sends_welcome_menu_and_responds_to_keyword_rules_and_off_hours(): void
    {
        $sentTexts = [];
        $mockAdapter = $this->createMock(ChannelAdapterInterface::class);
        $mockAdapter->method('sendText')->willReturnCallback(function ($emp, $suc, $phone, $text) use (&$sentTexts) {
            $sentTexts[] = $text;

            return [
                'success' => true,
                'external_message_id' => 'BOT_' . count($sentTexts),
                'whatsapp_message_id' => null,
                'status' => 'sent',
                'instance_name' => 'sucursal_demo_1',
                'error' => null,
            ];
        });
        $this->app->instance(ChannelAdapterInterface::class, $mockAdapter);

        CrmBotSetting::create(array_merge(CrmBotSetting::defaultsForEmpresa($this->empresa->id), [
            'is_enabled' => true,
            'reply_cooldown_seconds' => 0,
        ]));

        $tag = CrmTag::create([
            'empresa_id' => $this->empresa->id,
            'name' => 'Garantías',
            'color' => '#8b5cf6',
        ]);

        $rule = CrmBotRule::create([
            'empresa_id' => $this->empresa->id,
            'name' => 'Garantía',
            'keywords' => ['garantia', 'reclamo'],
            'match_type' => 'contains',
            'action_type' => 'reply',
            'response_text' => 'Todas nuestras reparaciones incluyen 30 días de garantía.',
            'assign_tag_id' => $tag->id,
            'priority' => 5,
            'is_active' => true,
        ]);

        // 1) Saludo dispara bienvenida con menú
        $this->postJson('/api/whatsapp/webhook', [
            'event' => 'inbound_message',
            'data' => [
                'instance' => 'sucursal_demo_1',
                'from' => '584121010101',
                'push_name' => 'Sofía',
                'message_id' => 'BOT_IN_1',
                'text' => 'Hola buenas tardes',
            ],
        ])->assertOk();

        $this->assertCount(1, $sentTexts);
        $this->assertStringContainsString('Estado de mi reparación', $sentTexts[0]);

        // 2) Regla por palabra clave (sin tilde) dispara respuesta, etiqueta e incrementa hits
        $this->postJson('/api/whatsapp/webhook', [
            'event' => 'inbound_message',
            'data' => [
                'instance' => 'sucursal_demo_1',
                'from' => '584121010101',
                'message_id' => 'BOT_IN_2',
                'text' => 'Consulta de garantía',
            ],
        ])->assertOk();

        $this->assertCount(2, $sentTexts);
        $this->assertStringContainsString('30 días de garantía', $sentTexts[1]);
        $this->assertSame(1, $rule->fresh()->hits_count);

        $conv = CrmConversation::where('empresa_id', $this->empresa->id)->first();
        $this->assertTrue($conv->tags->contains('id', $tag->id));

        // 3) Fuera de horario (ventana imposible 00:00..00:01) responde mensaje off_hours
        CrmBotSetting::where('empresa_id', $this->empresa->id)->update([
            'off_hours_enabled' => true,
            'working_hours_start' => '00:00',
            'working_hours_end' => '00:01',
            'working_days' => [],
            'off_hours_message' => 'Estamos cerrados ahora en {{empresa}}.',
        ]);

        $this->postJson('/api/whatsapp/webhook', [
            'event' => 'inbound_message',
            'data' => [
                'instance' => 'sucursal_demo_1',
                'from' => '584121010101',
                'message_id' => 'BOT_IN_3',
                'text' => '¿Alguien disponible?',
            ],
        ])->assertOk();

        $this->assertCount(3, $sentTexts);
        $this->assertStringContainsString('Estamos cerrados ahora', $sentTexts[2]);
    }

    public function test_bot_handles_fixsale_repair_status_catalog_search_and_human_handoff(): void
    {
        $sentTexts = [];
        $mockAdapter = $this->createMock(ChannelAdapterInterface::class);
        $mockAdapter->method('sendText')->willReturnCallback(function ($emp, $suc, $phone, $text) use (&$sentTexts) {
            $sentTexts[] = $text;

            return [
                'success' => true,
                'external_message_id' => 'BOT_FX_' . count($sentTexts),
                'whatsapp_message_id' => null,
                'status' => 'sent',
                'instance_name' => 'sucursal_demo_1',
                'error' => null,
            ];
        });
        $this->app->instance(ChannelAdapterInterface::class, $mockAdapter);

        CrmBotSetting::create(array_merge(CrmBotSetting::defaultsForEmpresa($this->empresa->id), [
            'is_enabled' => true,
            'reply_cooldown_seconds' => 0,
        ]));

        OrdenReparacion::create([
            'empresa_id' => $this->empresa->id,
            'sucursal_id' => $this->sucursal->id,
            'numero_orden' => 'ORD-2026-0777',
            'cliente_nombre' => 'Diego',
            'cliente_telefono' => '04128889900',
            'tipo_dispositivo' => 'Smartphone',
            'marca_nombre' => 'Apple',
            'modelo_nombre' => 'iPhone 13',
            'estado_orden' => 'listo_reparado',
            'costo_estimado' => 95.00,
            'saldo_restante' => 35.00,
            'fecha_recepcion' => now(),
        ]);

        Servicio::create([
            'empresa_id' => $this->empresa->id,
            'sucursal_id' => $this->sucursal->id,
            'nombre' => 'Cambio de pantalla iPhone 13',
            'codigo' => 'SRV-IP13',
            'precio' => 89.99,
            'estado' => true,
        ]);

        // Opción 1 -> tracking real de reparación
        $this->postJson('/api/whatsapp/webhook', [
            'event' => 'inbound_message',
            'data' => [
                'instance' => 'sucursal_demo_1',
                'from' => '584128889900',
                'push_name' => 'Diego',
                'message_id' => 'FX_IN_1',
                'text' => '1',
            ],
        ])->assertOk();

        $this->assertStringContainsString('ORD-2026-0777', $sentTexts[0]);
        $this->assertStringContainsString('/reparacion/', $sentTexts[0]);

        // Opción 2 -> pasa a estado awaiting_catalog_query, luego busca "pantalla"
        $this->postJson('/api/whatsapp/webhook', [
            'event' => 'inbound_message',
            'data' => [
                'instance' => 'sucursal_demo_1',
                'from' => '584128889900',
                'message_id' => 'FX_IN_2',
                'text' => '2',
            ],
        ])->assertOk();

        $this->postJson('/api/whatsapp/webhook', [
            'event' => 'inbound_message',
            'data' => [
                'instance' => 'sucursal_demo_1',
                'from' => '584128889900',
                'message_id' => 'FX_IN_3',
                'text' => 'pantalla',
            ],
        ])->assertOk();

        $this->assertStringContainsString('Cambio de pantalla iPhone 13', $sentTexts[2]);
        $this->assertStringContainsString('89.99', $sentTexts[2]);

        // Opción 4 -> handoff humano: pausa el bot, crea nota interna y etiqueta Atención Humana
        $this->postJson('/api/whatsapp/webhook', [
            'event' => 'inbound_message',
            'data' => [
                'instance' => 'sucursal_demo_1',
                'from' => '584128889900',
                'message_id' => 'FX_IN_4',
                'text' => '4',
            ],
        ])->assertOk();

        $conv = CrmConversation::where('empresa_id', $this->empresa->id)->first();
        $this->assertTrue($conv->bot_paused);
        $this->assertSame(CrmConversation::WORKFLOW_WAITING_INTERNAL, $conv->workflow_status);
        $this->assertTrue($conv->tags->contains('name', 'Atención Humana'));
        $this->assertDatabaseHas('crm_conversation_events', [
            'conversation_id' => $conv->id,
            'event_type' => 'bot_handoff',
            'to_status' => CrmConversation::WORKFLOW_WAITING_INTERNAL,
        ]);
        $this->assertDatabaseHas('crm_messages', [
            'conversation_id' => $conv->id,
            'direction' => 'internal_note',
        ]);
    }

    public function test_bot_clarifies_once_then_escalates_with_context_for_agent(): void
    {
        $sentTexts = [];
        $mockAdapter = $this->createMock(ChannelAdapterInterface::class);
        $mockAdapter->method('sendText')->willReturnCallback(function ($emp, $suc, $phone, $text) use (&$sentTexts) {
            $sentTexts[] = $text;

            return [
                'success' => true,
                'external_message_id' => 'BOT_CLARIFY_' . count($sentTexts),
                'whatsapp_message_id' => null,
                'status' => 'sent',
                'instance_name' => 'sucursal_demo_1',
                'error' => null,
            ];
        });
        $this->app->instance(ChannelAdapterInterface::class, $mockAdapter);

        CrmBotSetting::create(array_merge(CrmBotSetting::defaultsForEmpresa($this->empresa->id), [
            'is_enabled' => true,
            'reply_cooldown_seconds' => 0,
            'fallback_message' => '¿Puedes darme un poco más de detalle?',
            'handoff_message' => 'Te comunicaremos con un asesor.',
        ]));

        foreach ([
            ['BOT_CLARIFY_IN_1', 'Hola'],
            ['BOT_CLARIFY_IN_2', 'blorptag quasar qz'],
        ] as [$messageId, $text]) {
            $this->postJson('/api/whatsapp/webhook', [
                'event' => 'inbound_message',
                'data' => [
                    'instance' => 'sucursal_demo_1',
                    'from' => '584128887766',
                    'message_id' => $messageId,
                    'text' => $text,
                ],
            ])->assertOk();
        }

        $conversation = CrmConversation::where('empresa_id', $this->empresa->id)->firstOrFail();
        $conversation->contact->update([
            'custom_fields' => [
                'cotizacion_dispositivo' => 'iPhone 14',
                'cotizacion_falla' => 'Pantalla rota',
            ],
        ]);
        $this->assertSame(1, $conversation->fresh()->bot_fallback_count);
        $this->assertStringContainsString('¿Puedes darme un poco más de detalle?', $sentTexts[1]);
        $this->assertSame(1, DB::table('crm_conversation_events')
            ->where('conversation_id', $conversation->id)
            ->where('event_type', 'bot_fallback')
            ->count());

        $this->postJson('/api/whatsapp/webhook', [
            'event' => 'inbound_message',
            'data' => [
                'instance' => 'sucursal_demo_1',
                'from' => '584128887766',
                'message_id' => 'BOT_CLARIFY_IN_3',
                'text' => 'qz blorptag nerpf',
            ],
        ])->assertOk();

        $conversation->refresh();
        $this->assertSame(0, $conversation->bot_fallback_count);
        $this->assertSame(CrmConversation::WORKFLOW_WAITING_INTERNAL, $conversation->workflow_status);
        $this->assertTrue($conversation->bot_paused);
        $this->assertStringContainsString('Te comunicaremos con un asesor.', $sentTexts[2]);

        $handoff = \App\Models\CrmInbox\CrmConversationEvent::query()
            ->where('conversation_id', $conversation->id)
            ->where('event_type', 'bot_handoff')
            ->firstOrFail();
        $this->assertSame('fallback_escalation', $handoff->metadata['trigger_source']);
        $this->assertStringContainsString('iPhone 14', $handoff->metadata['handoff_summary']);

        $handoffNote = CrmMessage::query()
            ->where('conversation_id', $conversation->id)
            ->where('direction', CrmMessage::DIRECTION_INTERNAL_NOTE)
            ->latest('id')
            ->firstOrFail();
        $this->assertStringContainsString('Falla o servicio: Pantalla rota', $handoffNote->body);
        $this->assertStringContainsString('Cliente: qz blorptag nerpf', $handoffNote->body);
    }

    public function test_human_reply_auto_pauses_bot_and_respects_anti_spam_limit(): void
    {
        $botCallCount = 0;
        $mockAdapter = $this->createMock(ChannelAdapterInterface::class);
        $mockAdapter->method('sendText')->willReturnCallback(function () use (&$botCallCount) {
            $botCallCount++;

            return [
                'success' => true,
                'external_message_id' => 'AUTO_' . $botCallCount,
                'whatsapp_message_id' => null,
                'status' => 'sent',
                'instance_name' => 'sucursal_demo_1',
                'error' => null,
            ];
        });
        $this->app->instance(ChannelAdapterInterface::class, $mockAdapter);

        CrmBotSetting::create(array_merge(CrmBotSetting::defaultsForEmpresa($this->empresa->id), [
            'is_enabled' => true,
            'human_pause_minutes' => 120,
            'reply_cooldown_seconds' => 0,
        ]));

        // Primer mensaje lo responde el bot (count = 1)
        $this->postJson('/api/whatsapp/webhook', [
            'event' => 'inbound_message',
            'data' => [
                'instance' => 'sucursal_demo_1',
                'from' => '584145550000',
                'message_id' => 'PAUSE_1',
                'text' => 'Hola',
            ],
        ])->assertOk();
        $this->assertSame(1, $botCallCount);

        // Agente humano responde en el chat (count = 2) -> pausa automática del bot
        $conv = CrmConversation::where('empresa_id', $this->empresa->id)->first();
        app(CrmInboxService::class)->sendMessage($conv, 'Te atiendo personalmente', $this->adminUser->id);
        $this->assertSame(2, $botCallCount);
        $this->assertTrue($conv->fresh()->isBotPausedNow());

        // Nuevo mensaje entrante mientras está pausado -> el bot NO responde (count sigue en 2)
        $this->postJson('/api/whatsapp/webhook', [
            'event' => 'inbound_message',
            'data' => [
                'instance' => 'sucursal_demo_1',
                'from' => '584145550000',
                'message_id' => 'PAUSE_2',
                'text' => 'Gracias',
            ],
        ])->assertOk();
        $this->assertSame(2, $botCallCount);
    }

    public function test_bot_simulator_returns_decision_without_sending_whatsapp(): void
    {
        $mockAdapter = $this->createMock(ChannelAdapterInterface::class);
        $mockAdapter->expects($this->never())->method('sendText');
        $mockAdapter->expects($this->never())->method('sendMedia');
        $this->app->instance(ChannelAdapterInterface::class, $mockAdapter);

        CrmBotSetting::create(array_merge(CrmBotSetting::defaultsForEmpresa($this->empresa->id), [
            'is_enabled' => true,
        ]));

        $this->actingAs($this->adminUser)
            ->withoutMiddleware([\App\Http\Middleware\EnsureWhatsAppIsVerified::class])
            ->postJson('/admin/crm-inbox/api/bot/simulate', [
                'message' => 'hola',
            ])
            ->assertOk()
            ->assertJsonPath('matched', true)
            ->assertJsonPath('source', 'welcome')
            ->assertJsonPath('action', 'welcome');
    }

    public function test_bot_approves_and_rejects_repair_budget_via_whatsapp(): void
    {
        $sentTexts = [];
        $mockAdapter = $this->createMock(ChannelAdapterInterface::class);
        $mockAdapter->method('sendText')->willReturnCallback(function ($emp, $suc, $phone, $text) use (&$sentTexts) {
            $sentTexts[] = $text;

            return [
                'success' => true,
                'external_message_id' => 'BUDGET_' . count($sentTexts),
                'whatsapp_message_id' => null,
                'status' => 'sent',
                'instance_name' => 'sucursal_demo_1',
                'error' => null,
            ];
        });
        $this->app->instance(ChannelAdapterInterface::class, $mockAdapter);

        CrmBotSetting::create(array_merge(CrmBotSetting::defaultsForEmpresa($this->empresa->id), [
            'is_enabled' => true,
            'reply_cooldown_seconds' => 0,
        ]));

        $ordenAprobar = OrdenReparacion::create([
            'empresa_id' => $this->empresa->id,
            'sucursal_id' => $this->sucursal->id,
            'numero_orden' => 'ORD-2026-1001',
            'cliente_nombre' => 'Elena',
            'cliente_telefono' => '04121110001',
            'tipo_dispositivo' => 'Smartphone',
            'marca_nombre' => 'Xiaomi',
            'modelo_nombre' => 'Redmi Note 13',
            'estado_orden' => OrdenReparacion::ESTADO_CONFIRMACION_PRESUPUESTO,
            'costo_estimado' => 75.00,
            'fecha_recepcion' => now(),
        ]);

        $this->postJson('/api/whatsapp/webhook', [
            'event' => 'inbound_message',
            'data' => [
                'instance' => 'sucursal_demo_1',
                'from' => '584121110001',
                'push_name' => 'Elena',
                'message_id' => 'BUD_1',
                'text' => 'APROBAR',
            ],
        ])->assertOk();

        $this->assertSame(OrdenReparacion::ESTADO_EN_REPARACION, $ordenAprobar->fresh()->estado_orden);
        $this->assertDatabaseHas('orden_reparacion_historial', [
            'orden_id' => $ordenAprobar->id,
            'estado_nuevo' => OrdenReparacion::ESTADO_EN_REPARACION,
        ]);
        $this->assertStringContainsString('APROBADO', $sentTexts[0]);

        $ordenRechazar = OrdenReparacion::create([
            'empresa_id' => $this->empresa->id,
            'sucursal_id' => $this->sucursal->id,
            'numero_orden' => 'ORD-2026-1002',
            'cliente_nombre' => 'Marco',
            'cliente_telefono' => '04122220002',
            'tipo_dispositivo' => 'Laptop',
            'marca_nombre' => 'HP',
            'modelo_nombre' => 'Pavilion',
            'estado_orden' => OrdenReparacion::ESTADO_CONFIRMACION_PRESUPUESTO,
            'costo_estimado' => 180.00,
            'fecha_recepcion' => now(),
        ]);

        $this->postJson('/api/whatsapp/webhook', [
            'event' => 'inbound_message',
            'data' => [
                'instance' => 'sucursal_demo_1',
                'from' => '584122220002',
                'push_name' => 'Marco',
                'message_id' => 'BUD_2',
                'text' => 'RECHAZAR muy caro',
            ],
        ])->assertOk();

        $this->assertSame(OrdenReparacion::ESTADO_LISTO_SIN_SOLUCION, $ordenRechazar->fresh()->estado_orden);
        $this->assertDatabaseHas('orden_reparacion_historial', [
            'orden_id' => $ordenRechazar->id,
            'estado_nuevo' => OrdenReparacion::ESTADO_LISTO_SIN_SOLUCION,
        ]);
        $this->assertStringContainsString('RECHAZADO', $sentTexts[1]);
    }

    public function test_bot_guided_lead_capture_saves_custom_fields_tags_and_pauses_bot(): void
    {
        $sentTexts = [];
        $mockAdapter = $this->createMock(ChannelAdapterInterface::class);
        $mockAdapter->method('sendText')->willReturnCallback(function ($emp, $suc, $phone, $text) use (&$sentTexts) {
            $sentTexts[] = $text;

            return [
                'success' => true,
                'external_message_id' => 'LEAD_' . count($sentTexts),
                'whatsapp_message_id' => null,
                'status' => 'sent',
                'instance_name' => 'sucursal_demo_1',
                'error' => null,
            ];
        });
        $this->app->instance(ChannelAdapterInterface::class, $mockAdapter);

        CrmBotSetting::create(array_merge(CrmBotSetting::defaultsForEmpresa($this->empresa->id), [
            'is_enabled' => true,
            'reply_cooldown_seconds' => 0,
        ]));

        // Paso 1: elige opción 5 (Solicitar cotización)
        $this->postJson('/api/whatsapp/webhook', [
            'event' => 'inbound_message',
            'data' => [
                'instance' => 'sucursal_demo_1',
                'from' => '584149990011',
                'push_name' => 'Valeria',
                'message_id' => 'LEAD_1',
                'text' => '5',
            ],
        ])->assertOk();
        $this->assertStringContainsString('marca y modelo', $sentTexts[0]);

        // Paso 2: envía dispositivo
        $this->postJson('/api/whatsapp/webhook', [
            'event' => 'inbound_message',
            'data' => [
                'instance' => 'sucursal_demo_1',
                'from' => '584149990011',
                'message_id' => 'LEAD_2',
                'text' => 'Samsung S23 Ultra',
            ],
        ])->assertOk();
        $this->assertStringContainsString('falla o servicio', $sentTexts[1]);

        // Paso 3: envía falla
        $this->postJson('/api/whatsapp/webhook', [
            'event' => 'inbound_message',
            'data' => [
                'instance' => 'sucursal_demo_1',
                'from' => '584149990011',
                'message_id' => 'LEAD_3',
                'text' => 'Pantalla rota y no da imagen',
            ],
        ])->assertOk();
        $this->assertStringContainsString('Responde *SI*', $sentTexts[2]);

        $this->postJson('/api/whatsapp/webhook', [
            'event' => 'inbound_message',
            'data' => [
                'instance' => 'sucursal_demo_1',
                'from' => '584149990011',
                'message_id' => 'LEAD_4',
                'text' => 'SI',
            ],
        ])->assertOk();
        $this->assertStringContainsString('pre-orden como borrador', $sentTexts[3]);

        $contact = CrmContact::where('empresa_id', $this->empresa->id)->where('phone', '584149990011')->first();
        $this->assertNotNull($contact);
        $this->assertSame('Samsung S23 Ultra', $contact->custom_fields['cotizacion_dispositivo'] ?? null);
        $this->assertSame('Pantalla rota y no da imagen', $contact->custom_fields['cotizacion_falla'] ?? null);
        $this->assertSame('borrador', $contact->custom_fields['cotizacion_estado'] ?? null);
        $this->assertDatabaseHas('crm_bot_drafts', [
            'empresa_id' => $this->empresa->id,
            'contact_id' => $contact->id,
            'type' => 'repair',
            'status' => 'draft',
        ]);

        $conv = CrmConversation::where('contact_id', $contact->id)->first();
        $this->assertTrue($conv->bot_paused);
        $this->assertTrue($conv->tags->contains('name', 'Cotización'));
        $this->assertDatabaseHas('crm_messages', [
            'conversation_id' => $conv->id,
            'direction' => 'internal_note',
        ]);
    }

    public function test_bot_creates_confirmed_sale_draft_without_recording_sale_or_inventory_movement(): void
    {
        $sentTexts = [];
        $mockAdapter = $this->createMock(ChannelAdapterInterface::class);
        $mockAdapter->method('sendText')->willReturnCallback(function ($emp, $suc, $phone, $text) use (&$sentTexts) {
            $sentTexts[] = $text;

            return [
                'success' => true,
                'external_message_id' => 'SALE_DRAFT_' . count($sentTexts),
                'whatsapp_message_id' => null,
                'status' => 'sent',
                'instance_name' => 'sucursal_demo_1',
                'error' => null,
            ];
        });
        $this->app->instance(ChannelAdapterInterface::class, $mockAdapter);

        CrmBotSetting::create(array_merge(CrmBotSetting::defaultsForEmpresa($this->empresa->id), [
            'is_enabled' => true,
            'reply_cooldown_seconds' => 0,
        ]));
        Schema::table('productos', function (Blueprint $table) {
            $table->string('nombre_variante')->nullable();
            $table->string('sku')->nullable();
            $table->decimal('precio_venta', 12, 2)->default(0);
        });
        $product = \App\Models\Producto::create([
            'empresa_id' => $this->empresa->id,
            'sucursal_id' => $this->sucursal->id,
            'nombre_variante' => 'Batería de repuesto',
            'sku' => 'BAT-001',
            'precio_venta' => 20.00,
            'usa_inventario' => true,
            'stock' => 5,
            'estado' => true,
        ]);
        Servicio::create([
            'empresa_id' => $this->empresa->id,
            'sucursal_id' => $this->sucursal->id,
            'nombre' => 'Cambio de batería',
            'codigo' => 'SRV-BAT',
            'precio' => 45.00,
            'estado' => true,
        ]);
        Servicio::create([
            'empresa_id' => $this->empresa->id,
            'sucursal_id' => $this->sucursal->id,
            'nombre' => 'Cambio de pantalla',
            'codigo' => 'SRV-SCR',
            'precio' => 89.99,
            'estado' => true,
        ]);

        foreach ([
            ['SALE_DRAFT_1', 'quiero una preventa'],
            ['SALE_DRAFT_2', 'batería'],
            ['SALE_DRAFT_3', '2'],
            ['SALE_DRAFT_4', '2'],
            ['SALE_DRAFT_5', 'si'],
            ['SALE_DRAFT_6', 'pantalla'],
            ['SALE_DRAFT_7', '1'],
            ['SALE_DRAFT_8', '1'],
            ['SALE_DRAFT_9', 'no'],
            ['SALE_DRAFT_10', 'si'],
        ] as [$messageId, $text]) {
            $this->postJson('/api/whatsapp/webhook', [
                'event' => 'inbound_message',
                'data' => [
                    'instance' => 'sucursal_demo_1',
                    'from' => '584149990012',
                    'push_name' => 'Camila',
                    'message_id' => $messageId,
                    'text' => $text,
                ],
            ])->assertOk();
        }

        $this->assertCount(10, $sentTexts);
        $this->assertStringContainsString('Guardé tu *pre-venta como borrador*', end($sentTexts));

        $contact = CrmContact::where('empresa_id', $this->empresa->id)
            ->where('phone', '584149990012')
            ->firstOrFail();
        $draft = CrmBotDraft::where('contact_id', $contact->id)->firstOrFail();

        $this->assertSame('sale', $draft->type);
        $this->assertSame('draft', $draft->status);
        $this->assertCount(2, $draft->payload['items']);
        $this->assertSame('producto', $draft->payload['items'][0]['item']['type']);
        $this->assertSame(2, $draft->payload['items'][0]['quantity']);
        $this->assertEquals(129.99, (float) $draft->payload['subtotal']);
        $this->assertSame(5.0, (float) $product->fresh()->stock);
        $this->assertSame(0, Sale::where('empresa_id', $this->empresa->id)->count());
        $this->assertStringContainsString('No se realizó ningún cobro', end($sentTexts));

        $this->actingAs($this->adminUser)
            ->patchJson("/admin/crm-inbox/api/bot-drafts/{$draft->id}/status", ['status' => 'no_show'])
            ->assertOk()
            ->assertJsonPath('draft.status', 'no_show');
        $this->assertSame(0, Sale::where('empresa_id', $this->empresa->id)->count());

        $this->patchJson("/admin/crm-inbox/api/bot-drafts/{$draft->id}/status", ['status' => 'draft'])
            ->assertOk()
            ->assertJsonPath('draft.status', 'draft');
        $this->patchJson("/admin/crm-inbox/api/bot-drafts/{$draft->id}/status", ['status' => 'attended'])
            ->assertOk()
            ->assertJsonPath('draft.status', 'attended');
        $this->assertSame(0, Sale::where('empresa_id', $this->empresa->id)->count());
    }

    public function test_system_repair_notification_records_in_crm_inbox_thread_without_resending_whatsapp(): void
    {
        Event::fake([CrmMessageSent::class]);

        $mockAdapter = $this->createMock(ChannelAdapterInterface::class);
        $mockAdapter->expects($this->never())->method('sendText');
        $mockAdapter->expects($this->never())->method('sendMedia');
        $this->app->instance(ChannelAdapterInterface::class, $mockAdapter);

        $msg = app(CrmInboxService::class)->recordSystemOutboundMessage(
            $this->empresa->id,
            $this->sucursal->id,
            '04123339988',
            'Tu orden #ORD-2026-5555 pasó a Listo para Entregar.',
            'Roberto',
            ['data' => ['key' => ['id' => 'SYS_MSG_1']]],
            ['source' => 'reparacion_status', 'orden_id' => 5555, 'numero_orden' => 'ORD-2026-5555'],
            $this->adminUser->id
        );

        $this->assertNotNull($msg);
        $this->assertSame('outbound', $msg->direction);
        $this->assertSame('SYS_MSG_1', $msg->external_message_id);
        $this->assertTrue((bool) ($msg->metadata['is_system_notification'] ?? false));
        $this->assertSame(0, $msg->conversation->unread_count);

        Event::assertDispatched(CrmMessageSent::class);
    }

    public function test_send_pdf_document_for_repair_order_and_pos_sale(): void
    {
        Storage::fake('public');

        $sentMedia = [];
        $mockAdapter = $this->createMock(ChannelAdapterInterface::class);
        $mockAdapter->method('sendMedia')->willReturnCallback(function ($emp, $suc, $phone, $path, $type, $caption, $opts) use (&$sentMedia) {
            $sentMedia[] = [
                'path' => $path,
                'type' => $type,
                'caption' => $caption,
                'filename' => $opts['filename'] ?? null,
                'starts_with_pdf' => file_exists($path) && str_starts_with((string) file_get_contents($path), '%PDF-'),
            ];

            return [
                'success' => true,
                'external_message_id' => 'PDF_MSG_' . count($sentMedia),
                'whatsapp_message_id' => null,
                'status' => 'sent',
                'instance_name' => 'sucursal_demo_1',
                'error' => null,
            ];
        });
        $this->app->instance(ChannelAdapterInterface::class, $mockAdapter);

        $contact = CrmContact::create([
            'empresa_id' => $this->empresa->id,
            'sucursal_id' => $this->sucursal->id,
            'phone' => '584121239988',
            'name' => 'Sofía Díaz',
        ]);
        $conv = CrmConversation::create([
            'empresa_id' => $this->empresa->id,
            'sucursal_id' => $this->sucursal->id,
            'channel' => 'whatsapp',
            'contact_id' => $contact->id,
            'status' => 'open',
        ]);

        $orden = OrdenReparacion::create([
            'empresa_id' => $this->empresa->id,
            'sucursal_id' => $this->sucursal->id,
            'numero_orden' => 'ORD-2026-PDF1',
            'cliente_nombre' => 'Sofía Díaz',
            'cliente_telefono' => '04121239988',
            'tipo_dispositivo' => 'Smartphone',
            'marca_nombre' => 'Apple',
            'modelo_nombre' => 'iPhone 14',
            'descripcion_falla' => 'Cambio de pantalla OLED',
            'estado_orden' => 'en_reparacion',
            'costo_estimado' => 140.00,
            'anticipo' => 40.00,
            'saldo_restante' => 100.00,
            'fecha_recepcion' => now(),
        ]);

        $sale = Sale::create([
            'empresa_id' => $this->empresa->id,
            'sucursal_id' => $this->sucursal->id,
            'user_id' => $this->adminUser->id,
            'codigo_ticket' => 'VTA-PDF-001',
            'cliente_nombre' => 'Sofía Díaz',
            'metodo_pago' => 'transferencia',
            'subtotal' => 35.00,
            'total' => 35.00,
            'estado' => 'completada',
            'es_credito' => true,
            'saldo_credito' => 15.00,
        ]);
        SaleItem::create([
            'sale_id' => $sale->id,
            'nombre' => 'Cargador USB-C 30W',
            'cantidad' => 1,
            'precio_unitario' => 35.00,
            'subtotal' => 35.00,
        ]);

        $this->actingAs($this->adminUser)
            ->withoutMiddleware([\App\Http\Middleware\EnsureWhatsAppIsVerified::class])
            ->postJson("/admin/crm-inbox/api/conversations/{$conv->id}/send-document", [
                'type' => 'repair_order',
                'record_id' => $orden->id,
            ])
            ->assertCreated()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('message.message_type', 'document')
            ->assertJsonPath('message.media_mime', 'application/pdf');

        $this->actingAs($this->adminUser)
            ->withoutMiddleware([\App\Http\Middleware\EnsureWhatsAppIsVerified::class])
            ->postJson("/admin/crm-inbox/api/conversations/{$conv->id}/send-document", [
                'type' => 'sale',
                'record_id' => $sale->id,
            ])
            ->assertCreated()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('message.message_type', 'document')
            ->assertJsonPath('message.media_mime', 'application/pdf');

        $this->assertCount(2, $sentMedia);
        $this->assertTrue($sentMedia[0]['starts_with_pdf']);
        $this->assertSame('Orden_ORD-2026-PDF1.pdf', $sentMedia[0]['filename']);
        $this->assertTrue($sentMedia[1]['starts_with_pdf']);
        $this->assertSame('Comprobante_VTA-PDF-001.pdf', $sentMedia[1]['filename']);
    }

    public function test_send_voice_note_ptt_forwards_audio_type_and_duration_metadata(): void
    {
        Storage::fake('public');

        $capturedMedia = null;
        $mockAdapter = $this->createMock(ChannelAdapterInterface::class);
        $mockAdapter->method('sendMedia')->willReturnCallback(function ($emp, $suc, $phone, $path, $type, $caption, $opts) use (&$capturedMedia) {
            $capturedMedia = ['type' => $type, 'opts' => $opts];

            return [
                'success' => true,
                'external_message_id' => 'PTT_MSG_1',
                'whatsapp_message_id' => null,
                'status' => 'sent',
                'instance_name' => 'sucursal_demo_1',
                'error' => null,
            ];
        });
        $this->app->instance(ChannelAdapterInterface::class, $mockAdapter);

        $contact = CrmContact::create([
            'empresa_id' => $this->empresa->id,
            'sucursal_id' => $this->sucursal->id,
            'phone' => '584126661122',
            'name' => 'Diego',
        ]);
        $conv = CrmConversation::create([
            'empresa_id' => $this->empresa->id,
            'sucursal_id' => $this->sucursal->id,
            'channel' => 'whatsapp',
            'contact_id' => $contact->id,
            'status' => 'open',
        ]);

        $audioUpload = UploadedFile::fake()->create('nota_voz.ogg', 24, 'audio/ogg');

        $this->actingAs($this->adminUser)
            ->withoutMiddleware([\App\Http\Middleware\EnsureWhatsAppIsVerified::class])
            ->post("/admin/crm-inbox/api/conversations/{$conv->id}/messages", [
                'is_internal_note' => 0,
                'is_ptt' => 1,
                'audio_duration' => 14,
                'file' => $audioUpload,
            ], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('message.message_type', 'audio')
            ->assertJsonPath('message.metadata.is_ptt', true)
            ->assertJsonPath('message.metadata.audio_duration', 14);

        $this->assertNotNull($capturedMedia);
        $this->assertSame('audio', $capturedMedia['type']);
        $this->assertTrue((bool) ($capturedMedia['opts']['is_ptt'] ?? false));
        $this->assertSame(14, (int) ($capturedMedia['opts']['audio_duration'] ?? 0));
    }

    public function test_failed_followup_is_recorded_and_retried_without_duplicate_logs(): void
    {
        $attempts = 0;
        $mockAdapter = $this->createMock(ChannelAdapterInterface::class);
        $mockAdapter->method('sendText')->willReturnCallback(function () use (&$attempts) {
            $attempts++;

            return [
                'success' => $attempts > 1,
                'external_message_id' => $attempts > 1 ? 'FOLLOWUP_RETRY_OK' : null,
                'whatsapp_message_id' => null,
                'status' => $attempts > 1 ? 'sent' : 'failed',
                'instance_name' => 'sucursal_demo_1',
                'error' => $attempts > 1 ? null : 'Error temporal de conexión.',
            ];
        });
        $this->app->instance(ChannelAdapterInterface::class, $mockAdapter);

        CrmBotSetting::create(array_merge(CrmBotSetting::defaultsForEmpresa($this->empresa->id), [
            'budget_reminder_enabled' => true,
            'budget_reminder_hours' => 24,
        ]));

        $orden = OrdenReparacion::create([
            'empresa_id' => $this->empresa->id,
            'sucursal_id' => $this->sucursal->id,
            'numero_orden' => 'ORD-FU-RETRY',
            'cliente_nombre' => 'Cliente Reintento',
            'cliente_telefono' => '04120004444',
            'estado_orden' => 'confirmacion_presupuesto',
            'costo_estimado' => 80,
            'saldo_restante' => 80,
        ]);
        OrdenReparacion::withoutGlobalScopes()->where('id', $orden->id)->update([
            'updated_at' => now()->subHours(30),
        ]);

        $service = app(CrmFollowupService::class);
        $first = $service->runForEmpresa($this->empresa->id);

        $this->assertSame(1, $first['errors']);
        $log = CrmFollowupLog::where('orden_id', $orden->id)->firstOrFail();
        $this->assertSame(CrmFollowupLog::DELIVERY_FAILED, $log->delivery_status);
        $this->assertSame(1, $log->attempt_count);
        $this->assertSame(1, $service->getCsatSummary($this->empresa->id)['followups_failed']);

        $second = $service->runForEmpresa($this->empresa->id);

        $this->assertSame(1, $second['budget_reminders']);
        $this->assertSame(0, $second['errors']);
        $this->assertSame(CrmFollowupLog::DELIVERY_SENT, $log->fresh()->delivery_status);
        $this->assertSame(2, $log->fresh()->attempt_count);
        $this->assertSame(1, CrmFollowupLog::where('orden_id', $orden->id)->count());
        $this->assertSame(0, $service->getCsatSummary($this->empresa->id)['followups_failed']);
    }

    public function test_automated_followups_send_budget_pickup_and_csat_once_without_duplicates(): void
    {
        $sentTexts = [];
        $mockAdapter = $this->createMock(ChannelAdapterInterface::class);
        $mockAdapter->method('sendText')->willReturnCallback(function ($emp, $suc, $phone, $text) use (&$sentTexts) {
            $sentTexts[] = ['phone' => $phone, 'text' => $text];

            return [
                'success' => true,
                'external_message_id' => 'FOLLOWUP_' . count($sentTexts),
                'whatsapp_message_id' => null,
                'status' => 'sent',
                'instance_name' => 'sucursal_demo_1',
                'error' => null,
            ];
        });
        $this->app->instance(ChannelAdapterInterface::class, $mockAdapter);

        CrmBotSetting::create(array_merge(CrmBotSetting::defaultsForEmpresa($this->empresa->id), [
            'is_enabled' => true,
            'budget_reminder_enabled' => true,
            'budget_reminder_hours' => 24,
            'pickup_reminder_enabled' => true,
            'pickup_reminder_days' => 3,
            'csat_enabled' => true,
            'csat_delay_hours' => 24,
        ]));

        $ordenBudget = OrdenReparacion::create([
            'empresa_id' => $this->empresa->id,
            'sucursal_id' => $this->sucursal->id,
            'numero_orden' => 'ORD-FU-BUDGET',
            'cliente_nombre' => 'Ana Presupuesto',
            'cliente_telefono' => '04120001111',
            'tipo_dispositivo' => 'Smartphone',
            'marca_nombre' => 'Samsung',
            'modelo_nombre' => 'A54',
            'estado_orden' => 'confirmacion_presupuesto',
            'costo_estimado' => 80,
            'saldo_restante' => 80,
        ]);
        OrdenReparacion::withoutGlobalScopes()->where('id', $ordenBudget->id)->update(['updated_at' => now()->subHours(30)]);

        $ordenPickup = OrdenReparacion::create([
            'empresa_id' => $this->empresa->id,
            'sucursal_id' => $this->sucursal->id,
            'numero_orden' => 'ORD-FU-PICKUP',
            'cliente_nombre' => 'Luis Retiro',
            'cliente_telefono' => '04120002222',
            'tipo_dispositivo' => 'Laptop',
            'marca_nombre' => 'HP',
            'modelo_nombre' => 'Pavilion',
            'estado_orden' => 'listo_reparado',
            'costo_estimado' => 65,
            'saldo_restante' => 65,
        ]);
        OrdenReparacion::withoutGlobalScopes()->where('id', $ordenPickup->id)->update(['updated_at' => now()->subDays(5)]);

        $ordenDelivered = OrdenReparacion::create([
            'empresa_id' => $this->empresa->id,
            'sucursal_id' => $this->sucursal->id,
            'tecnico_id' => $this->adminUser->id,
            'numero_orden' => 'ORD-FU-CSAT',
            'cliente_nombre' => 'Laura Encuesta',
            'cliente_telefono' => '04120003333',
            'tipo_dispositivo' => 'Smartphone',
            'marca_nombre' => 'Xiaomi',
            'modelo_nombre' => 'Note 13',
            'estado_orden' => 'entregado_reparado',
            'costo_estimado' => 50,
            'saldo_restante' => 0,
            'fecha_entrega' => now()->subHours(30),
        ]);

        $service = app(CrmFollowupService::class);
        $first = $service->runForEmpresa($this->empresa->id);

        $this->assertSame(1, $first['budget_reminders']);
        $this->assertSame(1, $first['pickup_reminders']);
        $this->assertSame(1, $first['csat_surveys']);
        $this->assertSame(0, $first['errors']);
        $this->assertCount(3, $sentTexts);

        $csatContact = CrmContact::where('empresa_id', $this->empresa->id)->where('phone', '584120003333')->first();
        $this->assertNotNull($csatContact);
        $csatConv = CrmConversation::where('contact_id', $csatContact->id)->first();
        $this->assertSame('awaiting_csat:' . $ordenDelivered->id, $csatConv->bot_state);

        $this->assertSame(3, CrmFollowupLog::where('empresa_id', $this->empresa->id)->count());
        $this->assertSame(3, CrmFollowupLog::where('empresa_id', $this->empresa->id)
            ->where('delivery_status', CrmFollowupLog::DELIVERY_SENT)
            ->count());

        // Segunda ejecución no debe duplicar ningún recordatorio ni encuesta
        $second = $service->runForEmpresa($this->empresa->id);
        $this->assertSame(0, $second['budget_reminders']);
        $this->assertSame(0, $second['pickup_reminders']);
        $this->assertSame(0, $second['csat_surveys']);

        $staleLog = CrmFollowupLog::where('empresa_id', $this->empresa->id)->firstOrFail();
        DB::table('crm_followup_logs')
            ->where('id', $staleLog->id)
            ->update([
                'delivery_status' => CrmFollowupLog::DELIVERY_PROCESSING,
                'updated_at' => now()->subMinutes(20),
            ]);

        $third = $service->runForEmpresa($this->empresa->id);
        $this->assertSame(1, $third['errors']);
        $this->assertSame(CrmFollowupLog::DELIVERY_UNCERTAIN, $staleLog->fresh()->delivery_status);
        $this->assertCount(3, $sentTexts);
    }

    public function test_csat_reply_captures_rating_comment_and_aggregates_by_technician_and_branch(): void
    {
        $sentTexts = [];
        $mockAdapter = $this->createMock(ChannelAdapterInterface::class);
        $mockAdapter->method('sendText')->willReturnCallback(function ($emp, $suc, $phone, $text) use (&$sentTexts) {
            $sentTexts[] = $text;

            return [
                'success' => true,
                'external_message_id' => 'CSAT_ACK_' . count($sentTexts),
                'whatsapp_message_id' => null,
                'status' => 'sent',
                'instance_name' => 'sucursal_demo_1',
                'error' => null,
            ];
        });
        $this->app->instance(ChannelAdapterInterface::class, $mockAdapter);

        CrmBotSetting::create(array_merge(CrmBotSetting::defaultsForEmpresa($this->empresa->id), [
            'is_enabled' => true,
            'csat_enabled' => true,
            'reply_cooldown_seconds' => 0,
        ]));

        $ordenOk = OrdenReparacion::create([
            'empresa_id' => $this->empresa->id,
            'sucursal_id' => $this->sucursal->id,
            'tecnico_id' => $this->adminUser->id,
            'numero_orden' => 'ORD-CSAT-5',
            'cliente_nombre' => 'Cliente Feliz',
            'cliente_telefono' => '04127771111',
            'estado_orden' => 'entregado_reparado',
        ]);
        $contactOk = CrmContact::create([
            'empresa_id' => $this->empresa->id,
            'sucursal_id' => $this->sucursal->id,
            'phone' => '584127771111',
            'name' => 'Cliente Feliz',
        ]);
        $convOk = CrmConversation::create([
            'empresa_id' => $this->empresa->id,
            'sucursal_id' => $this->sucursal->id,
            'channel' => 'whatsapp',
            'contact_id' => $contactOk->id,
            'status' => 'open',
            'bot_state' => 'awaiting_csat:' . $ordenOk->id,
        ]);

        // Respuesta positiva 5/5 con comentario
        $this->postJson('/api/whatsapp/webhook', [
            'event' => 'inbound_message',
            'data' => [
                'instance' => 'sucursal_demo_1',
                'from' => '584127771111',
                'push_name' => 'Cliente Feliz',
                'message_id' => 'CSAT_IN_5',
                'text' => '5 Excelente trabajo muy rápido',
            ],
        ])->assertOk();

        $convOk->refresh();
        $this->assertNull($convOk->bot_state);
        $this->assertFalse($convOk->bot_paused);
        $this->assertTrue($convOk->tags->contains('name', 'CSAT Positivo'));

        $csat5 = CrmCsatResponse::where('orden_id', $ordenOk->id)->first();
        $this->assertNotNull($csat5);
        $this->assertSame(5, $csat5->rating);
        $this->assertSame('Excelente trabajo muy rápido', $csat5->comment);
        $this->assertSame($this->adminUser->id, $csat5->tecnico_id);

        // Respuesta baja 2/5 debe pausar el bot y etiquetar CSAT Bajo
        $ordenLow = OrdenReparacion::create([
            'empresa_id' => $this->empresa->id,
            'sucursal_id' => $this->sucursal->id,
            'tecnico_id' => $this->adminUser->id,
            'numero_orden' => 'ORD-CSAT-2',
            'cliente_nombre' => 'Cliente Inconforme',
            'cliente_telefono' => '04127772222',
            'estado_orden' => 'entregado_reparado',
        ]);
        $contactLow = CrmContact::create([
            'empresa_id' => $this->empresa->id,
            'sucursal_id' => $this->sucursal->id,
            'phone' => '584127772222',
            'name' => 'Cliente Inconforme',
        ]);
        $convLow = CrmConversation::create([
            'empresa_id' => $this->empresa->id,
            'sucursal_id' => $this->sucursal->id,
            'channel' => 'whatsapp',
            'contact_id' => $contactLow->id,
            'status' => 'open',
            'bot_state' => 'awaiting_csat:' . $ordenLow->id,
        ]);

        $this->postJson('/api/whatsapp/webhook', [
            'event' => 'inbound_message',
            'data' => [
                'instance' => 'sucursal_demo_1',
                'from' => '584127772222',
                'push_name' => 'Cliente Inconforme',
                'message_id' => 'CSAT_IN_2',
                'text' => '2 Tardo mucho en entregar',
            ],
        ])->assertOk();

        $convLow->refresh();
        $this->assertTrue($convLow->bot_paused);
        $this->assertTrue($convLow->tags->contains('name', 'CSAT Bajo'));
        $this->assertDatabaseHas('crm_csat_responses', [
            'orden_id' => $ordenLow->id,
            'rating' => 2,
        ]);

        // Verificar endpoint de resumen CSAT (promedio 3.5 con 2 respuestas)
        $this->actingAs($this->adminUser)
            ->withoutMiddleware([\App\Http\Middleware\EnsureWhatsAppIsVerified::class])
            ->getJson('/admin/crm-inbox/api/bot/csat-summary')
            ->assertOk()
            ->assertJsonPath('total_responses', 2)
            ->assertJsonPath('average_rating', 3.5)
            ->assertJsonPath('by_technician.0.tecnico_id', $this->adminUser->id)
            ->assertJsonPath('by_branch.0.sucursal_id', $this->sucursal->id);
    }

    public function test_round_robin_auto_assignment_rotates_agents_per_branch(): void
    {
        $agentB = User::create([
            'name' => 'Asesor Beta',
            'email' => 'beta@fixsale.test',
            'password' => bcrypt('secret'),
            'empresa_id' => $this->empresa->id,
            'sucursal_id' => $this->sucursal->id,
            'status' => 'activo',
        ]);

        $agentC = User::create([
            'name' => 'Asesor Gamma',
            'email' => 'gamma@fixsale.test',
            'password' => bcrypt('secret'),
            'empresa_id' => $this->empresa->id,
            'sucursal_id' => $this->sucursal->id,
            'status' => 'activo',
        ]);

        CrmBotSetting::create(array_merge(CrmBotSetting::defaultsForEmpresa($this->empresa->id), [
            'is_enabled' => false,
            'auto_assign_enabled' => true,
            'auto_assign_agent_ids' => [],
        ]));

        $service = app(CrmInboxService::class);
        $expectedPool = [$this->adminUser->id, $agentB->id, $agentC->id];
        sort($expectedPool);

        $assignedOrder = [];
        foreach (['584121000001', '584121000002', '584121000003', '584121000004'] as $idx => $phone) {
            $msg = $service->handleInboundMessage([
                'instance' => 'sucursal_demo_1',
                'from' => $phone,
                'push_name' => 'Cliente RR ' . ($idx + 1),
                'message_id' => 'RR_MSG_' . $idx,
                'text' => 'Hola turno ' . ($idx + 1),
            ], $this->sucursal);

            $this->assertNotNull($msg);
            $assignedOrder[] = $msg->conversation->fresh()->assigned_user_id;
        }

        // Debe rotar equitativamente y volver al primero en el cuarto chat
        $this->assertSame($expectedPool[0], $assignedOrder[0]);
        $this->assertSame($expectedPool[1], $assignedOrder[1]);
        $this->assertSame($expectedPool[2], $assignedOrder[2]);
        $this->assertSame($expectedPool[0], $assignedOrder[3]);

        // Un segundo mensaje en el primer chat NO debe cambiar su agente asignado
        $secondMsg = $service->handleInboundMessage([
            'instance' => 'sucursal_demo_1',
            'from' => '584121000001',
            'message_id' => 'RR_MSG_FOLLOW',
            'text' => 'Seguimiento',
        ], $this->sucursal);
        $this->assertSame($expectedPool[0], $secondMsg->conversation->fresh()->assigned_user_id);
    }

    public function test_sla_timestamps_track_customer_wait_and_clear_on_human_reply(): void
    {
        $mockAdapter = $this->createMock(ChannelAdapterInterface::class);
        $mockAdapter->method('sendText')->willReturn([
            'success' => true,
            'external_message_id' => 'SLA_OUT_1',
            'whatsapp_message_id' => null,
            'status' => 'sent',
            'instance_name' => 'sucursal_demo_1',
            'error' => null,
        ]);
        $this->app->instance(ChannelAdapterInterface::class, $mockAdapter);

        $service = app(CrmInboxService::class);
        $inbound = $service->handleInboundMessage([
            'instance' => 'sucursal_demo_1',
            'from' => '584129998877',
            'push_name' => 'Cliente SLA',
            'message_id' => 'SLA_IN_1',
            'text' => 'Necesito soporte urgente',
        ], $this->sucursal);

        $conv = $inbound->conversation->fresh();
        $this->assertNotNull($conv->last_customer_message_at);
        $this->assertNull($conv->last_agent_reply_at);

        // Respuesta del bot NO debe limpiar el reloj de SLA humano
        $service->sendMessage($conv, 'Mensaje automático del bot', null, ['is_bot' => true]);
        $conv->refresh();
        $this->assertNull($conv->last_agent_reply_at);

        // Respuesta de asesor humano SÍ actualiza last_agent_reply_at
        $service->sendMessage($conv, 'Hola, ya te atiendo personalmente', $this->adminUser->id);
        $conv->refresh();
        $this->assertNotNull($conv->last_agent_reply_at);
        $this->assertTrue($conv->last_agent_reply_at->greaterThanOrEqualTo($conv->last_customer_message_at));
    }

    public function test_reply_to_message_links_quoted_message_outbound_and_inbound(): void
    {
        $capturedOptions = null;
        $mockAdapter = $this->createMock(ChannelAdapterInterface::class);
        $mockAdapter->method('sendText')->willReturnCallback(
            function ($emp, $suc, $phone, $text, $options = []) use (&$capturedOptions) {
                $capturedOptions = $options;

                return [
                    'success' => true,
                    'external_message_id' => 'OUT_QUOTED_1',
                    'whatsapp_message_id' => null,
                    'status' => 'sent',
                    'instance_name' => 'sucursal_demo_1',
                    'error' => null,
                ];
            }
        );
        $this->app->instance(ChannelAdapterInterface::class, $mockAdapter);

        $service = app(CrmInboxService::class);
        $customerMsg = $service->handleInboundMessage([
            'instance' => 'sucursal_demo_1',
            'from' => '584123334455',
            'push_name' => 'Cliente Citas',
            'message_id' => 'WA_ORIG_100',
            'text' => '¿Cuánto cuesta cambiar el pin de carga?',
        ], $this->sucursal);

        $conv = $customerMsg->conversation;

        // Enviar respuesta citando el mensaje del cliente vía HTTP
        $res = $this->actingAs($this->adminUser)
            ->withoutMiddleware([\App\Http\Middleware\EnsureWhatsAppIsVerified::class])
            ->postJson("/admin/crm-inbox/api/conversations/{$conv->id}/messages", [
                'body' => 'El cambio de pin cuesta $25 con garantía.',
                'reply_to_message_id' => $customerMsg->id,
            ])
            ->assertCreated()
            ->assertJsonPath('message.reply_to_message_id', $customerMsg->id)
            ->assertJsonPath('message.reply_to.id', $customerMsg->id);

        $outboundId = $res->json('message.id');
        $this->assertSame('WA_ORIG_100', $capturedOptions['quotedMessageId'] ?? null);
        $this->assertSame('¿Cuánto cuesta cambiar el pin de carga?', $capturedOptions['quotedText'] ?? null);
        $this->assertFalse($capturedOptions['quotedFromMe'] ?? true);

        // Respuesta entrante del cliente citando nuestro mensaje OUT_QUOTED_1
        $clientReply = $service->handleInboundMessage([
            'instance' => 'sucursal_demo_1',
            'from' => '584123334455',
            'message_id' => 'WA_REPLY_200',
            'quoted_message_id' => 'OUT_QUOTED_1',
            'text' => 'Perfecto, mañana lo llevo',
        ], $this->sucursal);

        $this->assertSame($outboundId, $clientReply->reply_to_message_id);
    }

    public function test_scheduled_message_creates_dispatches_when_due_and_supports_cancellation(): void
    {
        $sentTexts = [];
        $mockAdapter = $this->createMock(ChannelAdapterInterface::class);
        $mockAdapter->method('sendText')->willReturnCallback(function ($emp, $suc, $phone, $text) use (&$sentTexts) {
            $sentTexts[] = $text;

            return [
                'success' => true,
                'external_message_id' => 'SCHED_OUT_' . count($sentTexts),
                'whatsapp_message_id' => null,
                'status' => 'sent',
                'instance_name' => 'sucursal_demo_1',
                'error' => null,
            ];
        });
        $this->app->instance(ChannelAdapterInterface::class, $mockAdapter);

        $contact = CrmContact::create([
            'empresa_id' => $this->empresa->id,
            'sucursal_id' => $this->sucursal->id,
            'phone' => '584126667788',
            'name' => 'Cliente Programado',
        ]);
        $conv = CrmConversation::create([
            'empresa_id' => $this->empresa->id,
            'sucursal_id' => $this->sucursal->id,
            'instance_name' => 'sucursal_demo_1',
            'channel' => 'whatsapp',
            'contact_id' => $contact->id,
            'status' => 'open',
        ]);

        // Crear dos mensajes programados
        $firstRes = $this->actingAs($this->adminUser)
            ->withoutMiddleware([\App\Http\Middleware\EnsureWhatsAppIsVerified::class])
            ->postJson("/admin/crm-inbox/api/conversations/{$conv->id}/scheduled-messages", [
                'body' => 'Buenos días, tu equipo está listo para retirar.',
                'scheduled_for' => now()->addHours(2)->toIso8601String(),
            ])
            ->assertCreated()
            ->assertJsonPath('scheduled_message.status', CrmScheduledMessage::STATUS_PENDING);

        $secondRes = $this->actingAs($this->adminUser)
            ->withoutMiddleware([\App\Http\Middleware\EnsureWhatsAppIsVerified::class])
            ->postJson("/admin/crm-inbox/api/conversations/{$conv->id}/scheduled-messages", [
                'body' => 'Este mensaje se cancelará.',
                'scheduled_for' => now()->addHours(3)->toIso8601String(),
            ])
            ->assertCreated();

        $firstId = $firstRes->json('scheduled_message.id');
        $secondId = $secondRes->json('scheduled_message.id');

        // Cancelar el segundo
        $this->actingAs($this->adminUser)
            ->withoutMiddleware([\App\Http\Middleware\EnsureWhatsAppIsVerified::class])
            ->deleteJson("/admin/crm-inbox/api/scheduled-messages/{$secondId}")
            ->assertOk()
            ->assertJsonPath('ok', true);

        $this->assertSame(
            CrmScheduledMessage::STATUS_CANCELLED,
            CrmScheduledMessage::find($secondId)->status
        );

        // El endpoint messages debe retornar únicamente el pendiente
        $this->actingAs($this->adminUser)
            ->withoutMiddleware([\App\Http\Middleware\EnsureWhatsAppIsVerified::class])
            ->getJson("/admin/crm-inbox/api/conversations/{$conv->id}/messages")
            ->assertOk()
            ->assertJsonCount(1, 'scheduled_messages')
            ->assertJsonPath('scheduled_messages.0.id', $firstId);

        // Simular que ya llegó la hora del primer mensaje y despachar
        CrmScheduledMessage::where('id', $firstId)->update(['scheduled_for' => now()->subMinute()]);

        $stats = app(CrmScheduledMessageService::class)->dispatchDueMessages();
        $this->assertSame(1, $stats['sent']);
        $this->assertSame(0, $stats['failed']);
        $this->assertCount(1, $sentTexts);
        $this->assertSame('Buenos días, tu equipo está listo para retirar.', $sentTexts[0]);

        $dispatched = CrmScheduledMessage::find($firstId);
        $this->assertSame(CrmScheduledMessage::STATUS_SENT, $dispatched->status);
        $this->assertNotNull($dispatched->sent_message_id);
        $this->assertNotNull($dispatched->sent_at);
        $this->assertSame(1, $dispatched->attempt_count);

        $secondDispatch = app(CrmScheduledMessageService::class)->dispatchDueMessages();
        $this->assertSame(['sent' => 0, 'failed' => 0], $secondDispatch);
        $this->assertCount(1, $sentTexts);

        $dispatched->update([
            'status' => CrmScheduledMessage::STATUS_FAILED,
            'error_message' => 'Fallo simulado para validar recuperación.',
        ]);
        $this->actingAs($this->adminUser)
            ->withoutMiddleware([\App\Http\Middleware\EnsureWhatsAppIsVerified::class])
            ->postJson("/admin/crm-inbox/api/scheduled-messages/{$firstId}/retry")
            ->assertOk()
            ->assertJsonPath('ok', true);

        $this->assertSame(CrmScheduledMessage::STATUS_PENDING, $dispatched->fresh()->status);
        $this->assertNull($dispatched->fresh()->error_message);

        $retryStats = app(CrmScheduledMessageService::class)->dispatchDueMessages();
        $this->assertSame(['sent' => 1, 'failed' => 0], $retryStats);
        $this->assertCount(2, $sentTexts);
        $this->assertSame(2, $dispatched->fresh()->attempt_count);
    }

    public function test_bot_config_persists_team_round_robin_and_sla_thresholds(): void
    {
        $payload = array_merge(CrmBotSetting::defaultsForEmpresa($this->empresa->id), [
            'auto_assign_enabled' => true,
            'auto_assign_agent_ids' => [$this->adminUser->id],
            'sla_warning_minutes' => 8,
            'sla_critical_minutes' => 25,
        ]);

        $this->actingAs($this->adminUser)
            ->withoutMiddleware([\App\Http\Middleware\EnsureWhatsAppIsVerified::class])
            ->putJson('/admin/crm-inbox/api/bot/config', $payload)
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('setting.auto_assign_enabled', true)
            ->assertJsonPath('setting.auto_assign_agent_ids.0', $this->adminUser->id)
            ->assertJsonPath('setting.sla_warning_minutes', 8)
            ->assertJsonPath('setting.sla_critical_minutes', 25);

        $this->assertDatabaseHas('crm_bot_settings', [
            'empresa_id' => $this->empresa->id,
            'auto_assign_enabled' => 1,
            'sla_warning_minutes' => 8,
            'sla_critical_minutes' => 25,
        ]);
    }

    public function test_system_timeline_events_are_recorded_for_round_robin_and_conversation_changes(): void
    {
        CrmBotSetting::create(array_merge(CrmBotSetting::defaultsForEmpresa($this->empresa->id), [
            'is_enabled' => false,
            'auto_assign_enabled' => true,
            'auto_assign_agent_ids' => [$this->adminUser->id],
        ]));

        $tag = CrmTag::create([
            'empresa_id' => $this->empresa->id,
            'name' => 'Cotización',
            'color' => '#3b82f6',
        ]);

        $service = app(CrmInboxService::class);
        $inbound = $service->handleInboundMessage([
            'instance' => 'sucursal_demo_1',
            'from' => '584121119988',
            'push_name' => 'Elena Timeline',
            'message_id' => 'TL_IN_1',
            'text' => 'Hola, quiero cotizar pantalla',
        ], $this->sucursal);

        $conv = $inbound->conversation->fresh();
        $this->assertSame('Hola, quiero cotizar pantalla', $conv->last_message_preview);

        // Evento automático de Round-Robin en la línea de tiempo
        $this->assertDatabaseHas('crm_messages', [
            'conversation_id' => $conv->id,
            'direction' => CrmMessage::DIRECTION_SYSTEM,
            'message_type' => 'system_event',
            'body' => "Asignado automáticamente a {$this->adminUser->name} por Round-Robin",
        ]);

        // Cambiar estado, etiqueta y pausa bot desde el controller
        $this->actingAs($this->adminUser)
            ->withoutMiddleware([\App\Http\Middleware\EnsureWhatsAppIsVerified::class])
            ->patchJson("/admin/crm-inbox/api/conversations/{$conv->id}", [
                'status' => 'resolved',
                'resolution_reason' => 'Consulta atendida',
                'tag_ids' => [$tag->id],
            ])
            ->assertOk();

        $this->assertDatabaseHas('crm_messages', [
            'conversation_id' => $conv->id,
            'direction' => CrmMessage::DIRECTION_SYSTEM,
            'body' => "Conversación resuelta por {$this->adminUser->name}: Consulta atendida",
        ]);
        $this->assertDatabaseHas('crm_messages', [
            'conversation_id' => $conv->id,
            'direction' => CrmMessage::DIRECTION_SYSTEM,
            'body' => "Etiqueta \"Cotización\" añadida por {$this->adminUser->name}",
        ]);

        // last_message_preview no debe ser sobrescrito por eventos internos
        $this->assertSame('Hola, quiero cotizar pantalla', $conv->fresh()->last_message_preview);
    }

    public function test_bulk_update_reassigns_tags_and_resolves_multiple_conversations(): void
    {
        $secondAgent = User::create([
            'name' => 'Carlos Asesor',
            'email' => 'carlos@fixsale.test',
            'password' => bcrypt('secret'),
            'empresa_id' => $this->empresa->id,
            'sucursal_id' => $this->sucursal->id,
        ]);

        $tag = CrmTag::create([
            'empresa_id' => $this->empresa->id,
            'name' => 'Turno Tarde',
            'color' => '#10b981',
        ]);

        $c1 = CrmContact::create([
            'empresa_id' => $this->empresa->id,
            'sucursal_id' => $this->sucursal->id,
            'phone' => '584120001010',
            'name' => 'Cliente Lote 1',
        ]);
        $c2 = CrmContact::create([
            'empresa_id' => $this->empresa->id,
            'sucursal_id' => $this->sucursal->id,
            'phone' => '584120002020',
            'name' => 'Cliente Lote 2',
        ]);

        $conv1 = CrmConversation::create([
            'empresa_id' => $this->empresa->id,
            'sucursal_id' => $this->sucursal->id,
            'channel' => 'whatsapp',
            'contact_id' => $c1->id,
            'status' => 'open',
        ]);
        $conv2 = CrmConversation::create([
            'empresa_id' => $this->empresa->id,
            'sucursal_id' => $this->sucursal->id,
            'channel' => 'whatsapp',
            'contact_id' => $c2->id,
            'status' => 'pending',
        ]);

        // 1) Reasignar en lote
        $this->actingAs($this->adminUser)
            ->withoutMiddleware([\App\Http\Middleware\EnsureWhatsAppIsVerified::class])
            ->postJson('/admin/crm-inbox/api/conversations/bulk-update', [
                'conversation_ids' => [$conv1->id, $conv2->id],
                'action' => 'assign',
                'assigned_user_id' => $secondAgent->id,
            ])
            ->assertOk()
            ->assertJsonPath('updated_count', 2);

        $this->assertSame($secondAgent->id, $conv1->fresh()->assigned_user_id);
        $this->assertSame($secondAgent->id, $conv2->fresh()->assigned_user_id);

        // 2) Etiquetar en lote
        $this->actingAs($this->adminUser)
            ->withoutMiddleware([\App\Http\Middleware\EnsureWhatsAppIsVerified::class])
            ->postJson('/admin/crm-inbox/api/conversations/bulk-update', [
                'conversation_ids' => [$conv1->id, $conv2->id],
                'action' => 'add_tag',
                'tag_id' => $tag->id,
            ])
            ->assertOk()
            ->assertJsonPath('updated_count', 2);

        $this->assertTrue($conv1->fresh()->tags->contains('id', $tag->id));
        $this->assertTrue($conv2->fresh()->tags->contains('id', $tag->id));

        // 3) Resolver en lote
        $this->actingAs($this->adminUser)
            ->withoutMiddleware([\App\Http\Middleware\EnsureWhatsAppIsVerified::class])
            ->postJson('/admin/crm-inbox/api/conversations/bulk-update', [
                'conversation_ids' => [$conv1->id, $conv2->id],
                'action' => 'status',
                'status' => 'resolved',
                'resolution_reason' => 'Cierre por lote',
            ])
            ->assertOk()
            ->assertJsonPath('updated_count', 2);

        $this->assertSame('resolved', $conv1->fresh()->status);
        $this->assertSame('resolved', $conv2->fresh()->status);
    }

    public function test_emoji_reactions_sync_outbound_and_inbound_via_webhook(): void
    {
        $sentReactions = [];
        $mockAdapter = $this->createMock(ChannelAdapterInterface::class);
        $mockAdapter->method('sendReaction')->willReturnCallback(
            function ($emp, $suc, $phone, $targetId, $emoji, $fromMe) use (&$sentReactions) {
                $sentReactions[] = compact('phone', 'targetId', 'emoji', 'fromMe');

                return ['success' => true];
            }
        );
        $this->app->instance(ChannelAdapterInterface::class, $mockAdapter);

        $contact = CrmContact::create([
            'empresa_id' => $this->empresa->id,
            'sucursal_id' => $this->sucursal->id,
            'phone' => '584125551234',
            'name' => 'Cliente Reacción',
        ]);
        $conv = CrmConversation::create([
            'empresa_id' => $this->empresa->id,
            'sucursal_id' => $this->sucursal->id,
            'instance_name' => 'sucursal_demo_1',
            'channel' => 'whatsapp',
            'contact_id' => $contact->id,
            'status' => 'open',
        ]);
        $msg = CrmMessage::create([
            'conversation_id' => $conv->id,
            'external_message_id' => 'WA_REACT_TARGET_1',
            'direction' => CrmMessage::DIRECTION_INBOUND,
            'message_type' => 'text',
            'body' => 'Aquí está mi equipo',
            'status' => 'delivered',
        ]);

        // Reacción saliente 👍
        $this->actingAs($this->adminUser)
            ->withoutMiddleware([\App\Http\Middleware\EnsureWhatsAppIsVerified::class])
            ->postJson("/admin/crm-inbox/api/messages/{$msg->id}/react", [
                'emoji' => '👍',
            ])
            ->assertOk()
            ->assertJsonPath('message.metadata.reactions.0.emoji', '👍')
            ->assertJsonPath('message.metadata.reactions.0.by', 'agent');

        $this->assertCount(1, $sentReactions);
        $this->assertSame('WA_REACT_TARGET_1', $sentReactions[0]['targetId']);
        $this->assertSame('👍', $sentReactions[0]['emoji']);

        // Mismo emoji del mismo agente lo alterna (quita)
        $this->actingAs($this->adminUser)
            ->withoutMiddleware([\App\Http\Middleware\EnsureWhatsAppIsVerified::class])
            ->postJson("/admin/crm-inbox/api/messages/{$msg->id}/react", [
                'emoji' => '👍',
            ])
            ->assertOk();

        $this->assertEmpty($msg->fresh()->metadata['reactions'] ?? []);
        $this->assertSame('', $sentReactions[1]['emoji']);

        // Reacción entrante desde WhatsApp por webhook
        $this->postJson('/api/whatsapp/webhook', [
            'event' => 'reaction',
            'data' => [
                'instance' => 'sucursal_demo_1',
                'from' => '584125551234',
                'target_message_id' => 'WA_REACT_TARGET_1',
                'emoji' => '❤️',
            ],
        ])->assertOk();

        $freshReactions = $msg->fresh()->metadata['reactions'] ?? [];
        $this->assertCount(1, $freshReactions);
        $this->assertSame('❤️', $freshReactions[0]['emoji']);
        $this->assertSame('customer', $freshReactions[0]['by']);
    }

    public function test_failed_outbound_message_can_be_retried_without_replacing_the_original(): void
    {
        $contact = CrmContact::create([
            'empresa_id' => $this->empresa->id,
            'sucursal_id' => $this->sucursal->id,
            'phone' => '584140001234',
            'name' => 'Retry Cliente',
        ]);
        $conversation = CrmConversation::create([
            'empresa_id' => $this->empresa->id,
            'sucursal_id' => $this->sucursal->id,
            'channel' => 'whatsapp',
            'contact_id' => $contact->id,
            'status' => CrmConversation::STATUS_OPEN,
            'workflow_status' => CrmConversation::WORKFLOW_IN_PROGRESS,
        ]);
        $failedMessage = CrmMessage::create([
            'conversation_id' => $conversation->id,
            'direction' => CrmMessage::DIRECTION_OUTBOUND,
            'sender_user_id' => $this->adminUser->id,
            'message_type' => 'text',
            'body' => 'Mensaje que falló',
            'status' => 'failed',
            'metadata' => ['error' => 'Conexión temporalmente no disponible'],
        ]);

        $mockAdapter = $this->createMock(ChannelAdapterInterface::class);
        $mockAdapter->method('sendText')->willReturn([
            'success' => true,
            'external_message_id' => 'RETRY_OK_1',
            'whatsapp_message_id' => null,
            'status' => 'sent',
            'instance_name' => 'sucursal_demo_1',
            'error' => null,
        ]);
        $this->app->instance(ChannelAdapterInterface::class, $mockAdapter);

        $this->actingAs($this->adminUser)
            ->withoutMiddleware([\App\Http\Middleware\EnsureWhatsAppIsVerified::class])
            ->postJson("/admin/crm-inbox/api/messages/{$failedMessage->id}/retry")
            ->assertCreated()
            ->assertJsonPath('message.status', 'sent')
            ->assertJsonPath('message.metadata.retry_of_message_id', $failedMessage->id);

        $this->actingAs($this->adminUser)
            ->withoutMiddleware([\App\Http\Middleware\EnsureWhatsAppIsVerified::class])
            ->postJson("/admin/crm-inbox/api/messages/{$failedMessage->id}/retry")
            ->assertStatus(409);

        $this->assertSame('failed', $failedMessage->fresh()->status);
        $this->assertSame(2, CrmMessage::where('conversation_id', $conversation->id)->count());
    }

    public function test_forward_message_and_send_branch_location(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('crm-inbox/test_forward.txt', 'detalle tecnico');

        $sentTextBodies = [];
        $sentMediaPayloads = [];
        $sentLocations = [];

        $mockAdapter = $this->createMock(ChannelAdapterInterface::class);
        $mockAdapter->method('sendText')->willReturnCallback(
            function ($emp, $suc, $phone, $text) use (&$sentTextBodies) {
                $sentTextBodies[] = compact('phone', 'text');

                return [
                    'success' => true,
                    'external_message_id' => 'FWD_TXT_' . count($sentTextBodies),
                    'whatsapp_message_id' => null,
                    'status' => 'sent',
                    'instance_name' => 'sucursal_demo_1',
                    'error' => null,
                ];
            }
        );
        $mockAdapter->method('sendMedia')->willReturnCallback(
            function ($emp, $suc, $phone, $path, $mediaType, $caption) use (&$sentMediaPayloads) {
                $sentMediaPayloads[] = compact('phone', 'path', 'mediaType', 'caption');

                return [
                    'success' => true,
                    'external_message_id' => 'FWD_DOC_' . count($sentMediaPayloads),
                    'whatsapp_message_id' => null,
                    'status' => 'sent',
                    'instance_name' => 'sucursal_demo_1',
                    'error' => null,
                ];
            }
        );
        $mockAdapter->method('sendLocation')->willReturnCallback(
            function ($emp, $suc, $phone, $lat, $lng, $name, $address) use (&$sentLocations) {
                $sentLocations[] = compact('phone', 'lat', 'lng', 'name', 'address');

                return [
                    'success' => true,
                    'external_message_id' => 'LOC_WA_' . count($sentLocations),
                    'whatsapp_message_id' => null,
                    'status' => 'sent',
                    'instance_name' => 'sucursal_demo_1',
                    'error' => null,
                ];
            }
        );
        $this->app->instance(ChannelAdapterInterface::class, $mockAdapter);

        $cSource = CrmContact::create([
            'empresa_id' => $this->empresa->id,
            'sucursal_id' => $this->sucursal->id,
            'phone' => '584124440001',
            'name' => 'Origen',
        ]);
        $cTarget = CrmContact::create([
            'empresa_id' => $this->empresa->id,
            'sucursal_id' => $this->sucursal->id,
            'phone' => '584124440002',
            'name' => 'Destino',
        ]);

        $convSource = CrmConversation::create([
            'empresa_id' => $this->empresa->id,
            'sucursal_id' => $this->sucursal->id,
            'channel' => 'whatsapp',
            'contact_id' => $cSource->id,
            'status' => 'open',
        ]);
        $convTarget = CrmConversation::create([
            'empresa_id' => $this->empresa->id,
            'sucursal_id' => $this->sucursal->id,
            'channel' => 'whatsapp',
            'contact_id' => $cTarget->id,
            'status' => 'open',
        ]);

        $msgToForward = CrmMessage::create([
            'conversation_id' => $convSource->id,
            'direction' => CrmMessage::DIRECTION_INBOUND,
            'message_type' => 'document',
            'body' => 'Presupuesto adjunto',
            'media_path' => 'crm-inbox/test_forward.txt',
            'media_mime' => 'text/plain',
            'media_filename' => 'presupuesto.txt',
            'status' => 'delivered',
        ]);

        // Reenviar hacia convTarget
        $this->actingAs($this->adminUser)
            ->withoutMiddleware([\App\Http\Middleware\EnsureWhatsAppIsVerified::class])
            ->postJson("/admin/crm-inbox/api/messages/{$msgToForward->id}/forward", [
                'target_conversation_id' => $convTarget->id,
            ])
            ->assertCreated()
            ->assertJsonPath('message.conversation_id', $convTarget->id)
            ->assertJsonPath('message.metadata.is_forwarded', true);

        $this->assertCount(1, $sentMediaPayloads);
        $this->assertSame('584124440002', $sentMediaPayloads[0]['phone']);

        // Compartir ubicación con coordenadas de la sucursal
        $this->sucursal->update([
            'direccion' => 'Av. Libertador Centro Comercial Local 4',
            'latitud' => 10.491016,
            'longitud' => -66.851691,
        ]);

        $this->actingAs($this->adminUser)
            ->withoutMiddleware([\App\Http\Middleware\EnsureWhatsAppIsVerified::class])
            ->postJson("/admin/crm-inbox/api/conversations/{$convTarget->id}/send-location", [
                'sucursal_id' => $this->sucursal->id,
            ])
            ->assertCreated()
            ->assertJsonPath('message.message_type', 'location')
            ->assertJsonPath('message.metadata.location.sucursal_id', $this->sucursal->id);

        $this->assertCount(1, $sentLocations);
        $this->assertSame('Sede Principal', $sentLocations[0]['name']);
    }

    public function test_reparacion_create_prefills_whatsapp_client_and_inbound_photos(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('crm-inbox/foto1.jpg', 'img1');
        Storage::disk('public')->put('crm-inbox/foto2.jpg', 'img2');

        Schema::create('categorias', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('empresa_id')->nullable();
            $table->string('nombre');
            $table->string('slug')->nullable();
            $table->timestamps();
        });
        Schema::create('marcas', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('empresa_id')->nullable();
            $table->string('nombre');
            $table->timestamps();
        });
        Schema::create('modelos', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('empresa_id')->nullable();
            $table->unsignedBigInteger('marca_id');
            $table->unsignedBigInteger('categoria_id')->nullable();
            $table->string('nombre_comercial');
            $table->string('codigo_modelo')->nullable();
            $table->timestamps();
        });

        $contact = CrmContact::create([
            'empresa_id' => $this->empresa->id,
            'sucursal_id' => $this->sucursal->id,
            'phone' => '584149990011',
            'name' => 'Sofía Preorden',
            'custom_fields' => [
                'cotizacion_dispositivo' => 'Samsung S23',
                'cotizacion_falla' => 'No carga',
            ],
        ]);
        $conv = CrmConversation::create([
            'empresa_id' => $this->empresa->id,
            'sucursal_id' => $this->sucursal->id,
            'channel' => 'whatsapp',
            'contact_id' => $contact->id,
            'status' => 'open',
        ]);

        CrmMessage::create([
            'conversation_id' => $conv->id,
            'direction' => CrmMessage::DIRECTION_INBOUND,
            'message_type' => 'image',
            'media_path' => 'crm-inbox/foto1.jpg',
            'media_mime' => 'image/jpeg',
            'status' => 'delivered',
        ]);
        CrmMessage::create([
            'conversation_id' => $conv->id,
            'direction' => CrmMessage::DIRECTION_INBOUND,
            'message_type' => 'image',
            'media_path' => 'crm-inbox/foto2.jpg',
            'media_mime' => 'image/jpeg',
            'status' => 'delivered',
        ]);

        $response = $this->actingAs($this->adminUser)
            ->get("/admin/reparaciones/create?crm_contact_id={$contact->id}&crm_conversation_id={$conv->id}")
            ->assertOk();

        $inertiaPage = $response->viewData('page');
        $prefill = $inertiaPage['props']['prefill'] ?? [];

        $this->assertSame('Sofía Preorden', $prefill['cliente_nombre'] ?? null);
        $this->assertSame('584149990011', $prefill['cliente_telefono'] ?? null);
        $this->assertSame('Samsung S23', $prefill['dispositivo'] ?? null);
        $this->assertSame('No carga', $prefill['descripcion_falla'] ?? null);
        $this->assertSame(2, $prefill['crm_photos_count'] ?? 0);
        $this->assertStringContainsString('crm-inbox/foto1.jpg', $prefill['evidencias_fotos']['frente'] ?? '');
        $this->assertStringContainsString('crm-inbox/foto2.jpg', $prefill['evidencias_fotos']['trasero'] ?? '');
    }
}
