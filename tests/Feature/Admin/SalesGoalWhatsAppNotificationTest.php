<?php

namespace Tests\Feature\Admin;

use App\Http\Controllers\Admin\PointOfSale\GoalController;
use App\Models\CashRegister;
use App\Models\Empleado;
use App\Models\Empresa;
use App\Models\Pais;
use App\Models\Sale;
use App\Models\SalesGoal;
use App\Models\Sucursal;
use App\Models\User;
use App\Models\WhatsAppPricingSetting;
use App\Models\WhatsAppTemplate;
use App\Services\CashRegisterService;
use App\Services\SalesGoalNotificationService;
use App\Services\SaleService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SalesGoalWhatsAppNotificationTest extends TestCase
{
    private Pais $pais;

    private Empresa $empresa;

    private Sucursal $sucursal;

    private Sucursal $otraSucursal;

    private User $adminUser;

    protected function setUp(): void
    {
        parent::setUp();

        config(['activitylog.enabled' => false]);
        config(['database.connections.landlord' => config('database.connections.sqlite')]);

        $this->createTestSchema();
        $this->seedBaseFixtures();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function createTestSchema(): void
    {
        Schema::create('pais', function (Blueprint $table) {
            $table->id();
            $table->string('nombre');
            $table->string('codigo_iso2', 4)->nullable();
            $table->string('codigo_telefonico', 10)->default('+52');
            $table->string('simbolo_moneda', 10)->default('$');
            $table->string('moneda_principal', 10)->default('MXN');
            $table->decimal('impuesto_predeterminado', 5, 2)->default(16.00);
            $table->string('zona_horaria')->default('America/Mexico_City');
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
            $table->decimal('whatsapp_balance_usd', 10, 4)->default(0);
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
            $table->boolean('whatsapp_simulate_typing')->default(true);
            $table->decimal('whatsapp_typing_min_sec', 4, 1)->default(2.0);
            $table->decimal('whatsapp_typing_max_sec', 4, 1)->default(6.0);
            $table->integer('whatsapp_delay_min_sec')->default(8);
            $table->integer('whatsapp_delay_max_sec')->default(20);
            $table->integer('whatsapp_batch_size')->default(10);
            $table->integer('whatsapp_batch_pause_sec')->default(60);
            $table->boolean('whatsapp_verify_number')->default(true);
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
            $table->boolean('whatsapp_opt_out')->default(false);
            $table->timestamp('whatsapp_unsubscribed_at')->nullable();
            $table->unsignedBigInteger('pais_telefono_id')->nullable();
            $table->unsignedBigInteger('empresa_id')->nullable();
            $table->unsignedBigInteger('sucursal_id')->nullable();
            $table->string('status')->default('activo');
            $table->decimal('sueldo_base', 12, 2)->default(0);
            $table->timestamps();
        });

        Schema::create('empleados', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('empresa_id');
            $table->unsignedBigInteger('sucursal_id')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('nombres', 100);
            $table->string('apellidos', 100)->default('');
            $table->string('documento_tipo', 30)->default('DNI/CI');
            $table->string('documento_numero', 50)->nullable();
            $table->string('email', 150)->nullable();
            $table->string('telefono', 50)->nullable();
            $table->string('direccion')->nullable();
            $table->string('cargo', 100)->nullable();
            $table->decimal('sueldo_base', 12, 2)->default(0);
            $table->decimal('porcentaje_comision', 5, 2)->default(0);
            $table->string('tipo_comision')->default('porcentaje');
            $table->string('comision_aplica_a')->default('subtotal');
            $table->decimal('porcentaje_comision_reparacion', 5, 2)->default(0);
            $table->string('tipo_comision_reparacion')->default('porcentaje');
            $table->string('comision_reparacion_aplica_a')->default('mano_obra');
            $table->boolean('estado')->default(true);
            $table->date('fecha_ingreso')->nullable();
            $table->text('notas')->nullable();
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

        Schema::create('subscription_plans', function (Blueprint $table) {
            $table->id();
            $table->string('nombre')->default('Plan Pro');
            $table->decimal('costo_por_mensaje_usd', 8, 4)->default(0.0050);
            $table->integer('mensajes_incluidos_mes')->default(500);
            $table->integer('max_mensajes_acumulados')->default(1000);
            $table->integer('min_compra_mensajes')->default(100);
            $table->timestamps();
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

        Schema::create('sales_goals', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('empresa_id')->nullable();
            $table->unsignedBigInteger('sucursal_id')->nullable();
            $table->integer('year');
            $table->integer('month');
            $table->decimal('base_sales', 12, 2)->default(0);
            $table->decimal('increment_percentage', 12, 2)->default(0);
            $table->decimal('target_amount', 12, 2)->default(0);
            $table->text('notes')->nullable();
            $table->timestamp('achieved_notified_at')->nullable();
            $table->timestamps();
        });

        Schema::create('cash_registers', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('empresa_id')->nullable();
            $table->unsignedBigInteger('sucursal_id')->nullable();
            $table->unsignedBigInteger('user_id');
            $table->decimal('opening_amount', 12, 2)->default(0);
            $table->decimal('closing_amount', 12, 2)->nullable();
            $table->decimal('counted_amount', 12, 2)->nullable();
            $table->decimal('expected_amount', 12, 2)->nullable();
            $table->decimal('difference', 12, 2)->nullable();
            $table->timestamp('opened_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->string('status')->default('open');
            $table->timestamps();
        });

        Schema::create('cash_movements', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('cash_register_id');
            $table->unsignedBigInteger('empresa_id')->nullable();
            $table->unsignedBigInteger('sucursal_id')->nullable();
            $table->string('type');
            $table->string('concepto')->nullable();
            $table->string('metodo_pago')->nullable();
            $table->decimal('amount', 12, 2);
            $table->string('description')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });

        Schema::create('sales', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('empresa_id')->nullable();
            $table->unsignedBigInteger('sucursal_id')->nullable();
            $table->unsignedBigInteger('cash_register_id')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('empleado_id')->nullable();
            $table->unsignedBigInteger('cliente_id')->nullable();
            $table->string('codigo_ticket')->nullable();
            $table->string('cliente_nombre')->nullable();
            $table->string('metodo_pago')->default('efectivo');
            $table->decimal('subtotal', 12, 2)->default(0);
            $table->decimal('impuesto', 12, 2)->default(0);
            $table->decimal('descuento', 12, 2)->default(0);
            $table->decimal('total', 12, 2)->default(0);
            $table->decimal('monto_recibido', 12, 2)->default(0);
            $table->decimal('cambio', 12, 2)->default(0);
            $table->string('estado')->default('completada');
            $table->boolean('es_credito')->default(false);
            $table->decimal('saldo_credito', 12, 2)->default(0);
            $table->text('notas')->nullable();
            $table->decimal('comision_porcentaje', 5, 2)->default(0);
            $table->decimal('comision_monto', 12, 2)->default(0);
            $table->string('comision_estado')->default('no_aplica');
            $table->unsignedBigInteger('comision_pago_id')->nullable();
            $table->timestamps();
        });

        Schema::create('sale_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('sale_id');
            $table->string('itemable_type')->nullable();
            $table->unsignedBigInteger('itemable_id')->nullable();
            $table->string('concepto_tipo')->default('producto');
            $table->string('nombre');
            $table->decimal('cantidad', 12, 2)->default(1);
            $table->decimal('precio_unitario', 12, 2)->default(0);
            $table->decimal('subtotal', 12, 2)->default(0);
            $table->timestamps();
        });

        Schema::create('sale_payments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('sale_id');
            $table->string('metodo_pago');
            $table->decimal('monto', 12, 2);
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
            $table->text('message_content');
            $table->json('variables')->nullable();
            $table->string('status')->default('pending');
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('scheduled_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('read_at')->nullable();
            $table->text('error_message')->nullable();
            $table->string('direction')->default('outbound');
            $table->unsignedBigInteger('created_by')->nullable();
            $table->decimal('cost', 8, 4)->nullable();
            $table->json('metadata')->nullable();
            $table->unsignedTinyInteger('retry_count')->default(0);
            $table->timestamps();
        });

        Schema::create('whatsapp_templates', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('empresa_id');
            $table->string('nombre');
            $table->string('categoria')->nullable();
            $table->text('contenido');
            $table->json('variables')->nullable();
            $table->boolean('activo')->default(true);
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
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('tipo', 30);
            $table->decimal('monto_usd', 10, 4)->default(0);
            $table->decimal('saldo_anterior', 10, 4)->default(0);
            $table->decimal('saldo_nuevo', 10, 4)->default(0);
            $table->unsignedBigInteger('whatsapp_message_id')->nullable();
            $table->unsignedBigInteger('subscription_payment_id')->nullable();
            $table->string('descripcion')->nullable();
            $table->timestamps();
        });
    }

    private function seedBaseFixtures(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 2, 14, 0, 0, 'America/Mexico_City'));

        $this->pais = Pais::create([
            'nombre' => 'México',
            'codigo_iso2' => 'MX',
            'codigo_telefonico' => '+52',
            'simbolo_moneda' => '$',
            'moneda_principal' => 'MXN',
            'impuesto_predeterminado' => 16.00,
            'zona_horaria' => 'America/Mexico_City',
            'activo' => true,
        ]);

        $this->empresa = Empresa::create([
            'pais_id' => $this->pais->id,
            'pais_telefono_id' => $this->pais->id,
            'razon_social' => 'FixSale Central S.A.',
            'nombre_comercial' => 'FixSale Centro',
            'documento' => 'FSC010101AAA',
            'zona_horaria' => 'America/Mexico_City',
            'whatsapp_api_key' => 'test_key',
            'whatsapp_api_url' => 'http://127.0.0.1:3001',
            'subscription_status' => 'active',
            'subscription_expires_at' => now()->addMonth(),
            'status' => true,
        ]);

        $this->sucursal = Sucursal::create([
            'empresa_id' => $this->empresa->id,
            'pais_telefono_id' => $this->pais->id,
            'nombre' => 'Sucursal Norte',
            'status' => true,
            'whatsapp_instance' => 'fixsale_norte_1',
            'whatsapp_status' => 'connected',
            'whatsapp_active' => true,
        ]);

        $this->otraSucursal = Sucursal::create([
            'empresa_id' => $this->empresa->id,
            'pais_telefono_id' => $this->pais->id,
            'nombre' => 'Sucursal Sur',
            'status' => true,
            'whatsapp_instance' => 'fixsale_sur_2',
            'whatsapp_status' => 'disconnected',
            'whatsapp_active' => false,
        ]);

        WhatsAppPricingSetting::create([
            'costo_por_mensaje_usd' => 0.0050,
            'mensajes_gratis_defecto' => 500,
            'max_mensajes_acumulados_defecto' => 1000,
            'min_compra_mensajes' => 100,
            'paquetes_recarga' => [100, 500],
            'cobro_activo' => false,
        ]);

        // Administrador sin teléfono (para actingAs)
        $this->adminUser = User::create([
            'name' => 'Admin Meta',
            'email' => 'admin@fixsale.test',
            'password' => bcrypt('password'),
            'empresa_id' => $this->empresa->id,
            'sucursal_id' => $this->sucursal->id,
            'status' => 'activo',
        ]);

        // Colaborador 1 de Sucursal Norte
        Empleado::create([
            'empresa_id' => $this->empresa->id,
            'sucursal_id' => $this->sucursal->id,
            'nombres' => 'Ana',
            'apellidos' => 'Pérez',
            'telefono' => '5511112222',
            'estado' => true,
        ]);

        // Colaborador 2 global (sucursal_id = null) con número duplicado a propósito para validar deduplicación
        $userLuis = User::create([
            'name' => 'Luis Gómez',
            'email' => 'luis@fixsale.test',
            'password' => bcrypt('password'),
            'telefono' => '5533334444',
            'empresa_id' => $this->empresa->id,
            'sucursal_id' => null,
            'status' => 'activo',
        ]);
        Empleado::withoutGlobalScopes()
            ->where('user_id', $userLuis->id)
            ->update(['telefono' => '+52 55 3333 4444', 'estado' => true]);

        // Colaborador inactivo (NO debe recibir mensaje)
        Empleado::create([
            'empresa_id' => $this->empresa->id,
            'sucursal_id' => $this->sucursal->id,
            'nombres' => 'Pedro',
            'apellidos' => 'Inactivo',
            'telefono' => '5544445555',
            'estado' => false,
        ]);

        // Colaborador con opt-out (NO debe recibir mensaje)
        $optOutUser = User::create([
            'name' => 'Sofía OptOut',
            'email' => 'sofia@fixsale.test',
            'password' => bcrypt('password'),
            'telefono' => '5566667777',
            'empresa_id' => $this->empresa->id,
            'sucursal_id' => $this->sucursal->id,
            'status' => 'activo',
        ]);
        $optOutUser->forceFill(['whatsapp_opt_out' => true])->save();
        Empleado::withoutGlobalScopes()
            ->where('user_id', $optOutUser->id)
            ->update(['telefono' => '5566667777', 'estado' => true]);

        // Colaborador de otra sucursal (NO debe recibir mensaje de Sucursal Norte)
        Empleado::create([
            'empresa_id' => $this->empresa->id,
            'sucursal_id' => $this->otraSucursal->id,
            'nombres' => 'Carlos',
            'apellidos' => 'Sur',
            'telefono' => '5588889999',
            'estado' => true,
        ]);
    }

    public function test_setting_monthly_sales_goal_sends_whatsapp_to_active_collaborators_only(): void
    {
        Http::fake([
            '*/api/message/send-text/*' => Http::response([
                'success' => true,
                'queued' => true,
                'jobId' => 'q_goal_1',
            ], 200),
        ]);

        $this->actingAs($this->adminUser);

        $request = Request::create('/admin/pos/metas', 'POST', [
            'year' => 2026,
            'month' => 12,
            'sucursal_id' => $this->sucursal->id,
            'increment_percentage' => 10,
            'target_amount' => 10000,
            'notes' => 'Bono navideño al cumplir',
            'notificar_whatsapp' => true,
        ]);

        app(GoalController::class)->store($request, app(SalesGoalNotificationService::class));

        $sentPhones = [];
        Http::assertSentCount(2);
        Http::assertSent(function (HttpRequest $req) use (&$sentPhones) {
            $data = $req->data();
            $sentPhones[] = $data['to'];

            return str_contains($req->url(), '/api/message/send-text/fixsale_norte_1')
                && $data['sync'] === false
                && str_contains($data['message'], 'META DE VENTAS MENSUAL')
                && str_contains($data['message'], '$10,000.00')
                && str_contains($data['message'], 'Diciembre 2026');
        });

        sort($sentPhones);
        $this->assertSame(['5215511112222', '5215533334444'], $sentPhones);
    }

    public function test_closing_cash_register_sends_monthly_goal_progress_percentage(): void
    {
        Http::fake([
            '*/api/message/send-text/*' => Http::response([
                'success' => true,
                'queued' => true,
                'jobId' => 'q_shift_1',
            ], 200),
        ]);

        $this->actingAs($this->adminUser);

        SalesGoal::create([
            'empresa_id' => $this->empresa->id,
            'sucursal_id' => $this->sucursal->id,
            'year' => 2026,
            'month' => 12,
            'target_amount' => 10000,
        ]);

        $cashService = app(CashRegisterService::class);
        $register = $cashService->openRegister($this->adminUser->id, 500.00);

        Sale::create([
            'empresa_id' => $this->empresa->id,
            'sucursal_id' => $this->sucursal->id,
            'cash_register_id' => $register->id,
            'user_id' => $this->adminUser->id,
            'codigo_ticket' => 'VTA-000001',
            'cliente_nombre' => 'Cliente 1',
            'metodo_pago' => 'efectivo',
            'subtotal' => 2500,
            'total' => 2500,
            'estado' => 'completada',
        ]);

        $cashService->closeRegister($register, 3000.00);

        Http::assertSentCount(2);
        Http::assertSent(function (HttpRequest $req) {
            $data = $req->data();

            return $data['sync'] === false
                && str_contains($data['message'], 'CORTE DE CAJA')
                && str_contains($data['message'], '25.0%')
                && str_contains($data['message'], '$2,500.00')
                && str_contains($data['message'], '$10,000.00');
        });
    }

    public function test_reaching_monthly_goal_via_sales_notifies_collaborators_once_only(): void
    {
        Http::fake([
            '*/api/message/send-text/*' => Http::response([
                'success' => true,
                'queued' => true,
                'jobId' => 'q_achieved_1',
            ], 200),
        ]);

        $this->actingAs($this->adminUser);

        $goal = SalesGoal::create([
            'empresa_id' => $this->empresa->id,
            'sucursal_id' => $this->sucursal->id,
            'year' => 2026,
            'month' => 12,
            'target_amount' => 5000,
        ]);

        $saleService = app(SaleService::class);

        // Venta 1: 3,000 (60% -> aún no alcanza la meta)
        $saleService->processSale([
            'cliente_nombre' => 'Cliente Uno',
            'metodo_pago' => 'efectivo',
            'impuesto' => 0,
            'descuento' => 0,
            'monto_recibido' => 3000,
            'es_credito' => false,
            'items' => [
                [
                    'concepto_tipo' => 'servicio',
                    'nombre' => 'Servicio A',
                    'cantidad' => 1,
                    'precio_unitario' => 3000,
                ],
            ],
        ], $this->adminUser->id);

        Http::assertNothingSent();

        // Venta 2: 2,500 (5,500 total = 110% -> cumple meta y notifica una vez a los 2 colaboradores)
        $saleService->processSale([
            'cliente_nombre' => 'Cliente Dos',
            'metodo_pago' => 'efectivo',
            'impuesto' => 0,
            'descuento' => 0,
            'monto_recibido' => 2500,
            'es_credito' => false,
            'items' => [
                [
                    'concepto_tipo' => 'servicio',
                    'nombre' => 'Servicio B',
                    'cantidad' => 1,
                    'precio_unitario' => 2500,
                ],
            ],
        ], $this->adminUser->id);

        Http::assertSentCount(2);
        Http::assertSent(function (HttpRequest $req) {
            $data = $req->data();

            return str_contains($data['message'], '¡META DE VENTAS CUMPLIDA!')
                && str_contains($data['message'], '$5,500.00')
                && str_contains($data['message'], '110.0%');
        });

        $goal->refresh();
        $this->assertNotNull($goal->achieved_notified_at);

        // Venta 3: 500 adicionales -> NO debe volver a enviar notificación de meta cumplida
        $saleService->processSale([
            'cliente_nombre' => 'Cliente Tres',
            'metodo_pago' => 'efectivo',
            'impuesto' => 0,
            'descuento' => 0,
            'monto_recibido' => 500,
            'es_credito' => false,
            'items' => [
                [
                    'concepto_tipo' => 'servicio',
                    'nombre' => 'Servicio C',
                    'cantidad' => 1,
                    'precio_unitario' => 500,
                ],
            ],
        ], $this->adminUser->id);

        Http::assertSentCount(2);
    }

    public function test_raising_target_resets_achieved_notified_at_and_renotifies_when_new_target_met(): void
    {
        Http::fake([
            '*/api/message/send-text/*' => Http::response([
                'success' => true,
                'queued' => true,
                'jobId' => 'q_reset_1',
            ], 200),
        ]);

        $this->actingAs($this->adminUser);

        $goal = SalesGoal::create([
            'empresa_id' => $this->empresa->id,
            'sucursal_id' => $this->sucursal->id,
            'year' => 2026,
            'month' => 12,
            'target_amount' => 1000,
            'achieved_notified_at' => now()->subHour(),
        ]);

        Sale::create([
            'empresa_id' => $this->empresa->id,
            'sucursal_id' => $this->sucursal->id,
            'user_id' => $this->adminUser->id,
            'codigo_ticket' => 'VTA-000010',
            'cliente_nombre' => 'Cliente Base',
            'metodo_pago' => 'efectivo',
            'subtotal' => 1200,
            'total' => 1200,
            'estado' => 'completada',
        ]);

        // Subir meta a 3,000 sin enviar WhatsApp en store para aislar el reset y el nuevo logro
        $request = Request::create('/admin/pos/metas', 'POST', [
            'year' => 2026,
            'month' => 12,
            'sucursal_id' => $this->sucursal->id,
            'target_amount' => 3000,
            'notificar_whatsapp' => false,
        ]);

        app(GoalController::class)->store($request, app(SalesGoalNotificationService::class));

        $goal->refresh();
        $this->assertNull($goal->achieved_notified_at);
        Http::assertNothingSent();

        // Nueva venta de 2,000 -> acumulado 3,200 >= 3,000 -> vuelve a notificar logro
        $newSale = Sale::create([
            'empresa_id' => $this->empresa->id,
            'sucursal_id' => $this->sucursal->id,
            'user_id' => $this->adminUser->id,
            'codigo_ticket' => 'VTA-000011',
            'cliente_nombre' => 'Cliente Nuevo',
            'metodo_pago' => 'efectivo',
            'subtotal' => 2000,
            'total' => 2000,
            'estado' => 'completada',
        ]);

        app(SalesGoalNotificationService::class)->checkAndNotifyGoalAchievedForSale($newSale);

        Http::assertSentCount(2);
        $goal->refresh();
        $this->assertNotNull($goal->achieved_notified_at);
    }

    public function test_skips_cleanly_when_whatsapp_is_inactive_on_all_branches(): void
    {
        Http::fake();

        $this->sucursal->update(['whatsapp_active' => false]);
        $this->actingAs($this->adminUser);

        $goal = SalesGoal::create([
            'empresa_id' => $this->empresa->id,
            'sucursal_id' => $this->sucursal->id,
            'year' => 2026,
            'month' => 12,
            'target_amount' => 1000,
        ]);

        $res = app(SalesGoalNotificationService::class)->notifyGoalAssigned($goal);

        $this->assertTrue($res['skipped']);
        $this->assertSame('whatsapp_inactive', $res['reason']);
        Http::assertNothingSent();
    }

    public function test_uses_custom_whatsapp_template_when_configured_for_shift_progress(): void
    {
        Http::fake([
            '*/api/message/send-text/*' => Http::response([
                'success' => true,
                'queued' => true,
                'jobId' => 'q_tpl_1',
            ], 200),
        ]);

        WhatsAppTemplate::create([
            'empresa_id' => $this->empresa->id,
            'nombre' => 'Corte Personalizado',
            'categoria' => SalesGoalNotificationService::TEMPLATE_SHIFT_PROGRESS,
            'contenido' => 'Hola {{colaborador}}, avance de {{sucursal}}: {{porcentaje}} ({{ventas_actuales}} de {{meta}}).',
            'activo' => true,
        ]);

        SalesGoal::create([
            'empresa_id' => $this->empresa->id,
            'sucursal_id' => $this->sucursal->id,
            'year' => 2026,
            'month' => 12,
            'target_amount' => 2000,
        ]);

        $cashService = app(CashRegisterService::class);
        $register = $cashService->openRegister($this->adminUser->id, 100.00);

        Sale::create([
            'empresa_id' => $this->empresa->id,
            'sucursal_id' => $this->sucursal->id,
            'cash_register_id' => $register->id,
            'user_id' => $this->adminUser->id,
            'codigo_ticket' => 'VTA-000020',
            'cliente_nombre' => 'Cliente Tpl',
            'metodo_pago' => 'efectivo',
            'subtotal' => 1000,
            'total' => 1000,
            'estado' => 'completada',
        ]);

        $cashService->closeRegister($register, 1100.00);

        Http::assertSentCount(2);
        Http::assertSent(function (HttpRequest $req) {
            $msg = $req->data()['message'];

            return str_contains($msg, 'avance de Sucursal Norte: 50.0% ($1,000.00 de $2,000.00).');
        });
    }
}
