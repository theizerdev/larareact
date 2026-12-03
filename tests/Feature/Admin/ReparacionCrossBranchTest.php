<?php

namespace Tests\Feature\Admin;

use App\Http\Controllers\Admin\NominaController;
use App\Http\Middleware\CheckSubscriptionStatus;
use App\Http\Middleware\EnsureWhatsAppIsVerified;
use App\Models\CashMovement;
use App\Models\CashRegister;
use App\Models\Categoria;
use App\Models\Cliente;
use App\Models\ComisionPago;
use App\Models\Empleado;
use App\Models\Empresa;
use App\Models\Marca;
use App\Models\Modelo;
use App\Models\Nomina;
use App\Models\NominaDetalle;
use App\Models\OrdenReparacion;
use App\Models\OrdenReparacionHistorial;
use App\Models\OrdenReparacionItem;
use App\Models\Pais;
use App\Models\Producto;
use App\Models\Role;
use App\Models\Sale;
use App\Models\Servicio;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\Sucursal;
use App\Models\User;
use App\Services\CommissionService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class ReparacionCrossBranchTest extends TestCase
{
    private Empresa $empresa;
    private Empresa $otraEmpresa;
    private Sucursal $servitec;
    private Sucursal $aquiReparamos;
    private Sucursal $otraSucursalEmpresa2;
    private User $tecnicoServitec;
    private User $tecnicoAquiReparamos;
    private User $usuarioOtraEmpresa;
    private Empleado $empleadoServitec;
    private Empleado $empleadoAquiReparamos;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'database.connections.landlord' => config('database.connections.sqlite'),
            'session.driver' => 'array',
            'activitylog.enabled' => false,
        ]);

        DB::purge('sqlite');
        DB::purge('landlord');

        $pdo = DB::connection()->getPdo();
        if (method_exists($pdo, 'sqliteCreateFunction')) {
            $pdo->sqliteCreateFunction('YEAR', static fn ($val) => $val ? (int) date('Y', strtotime((string) $val)) : null, 1);
        }

        $this->createTestSchema();
        $this->seedFixtures();
    }

    private function createTestSchema(): void
    {
        Schema::create('pais', function (Blueprint $t) {
            $t->id();
            $t->string('nombre')->nullable();
            $t->string('codigo_iso2')->nullable();
            $t->string('moneda_principal')->nullable();
            $t->string('simbolo_moneda')->nullable();
            $t->string('codigo_telefonico')->nullable();
            $t->string('zona_horaria')->nullable();
            $t->boolean('activo')->default(true);
            $t->timestamps();
        });

        Schema::create('empresas', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('pais_id')->nullable();
            $t->string('razon_social')->nullable();
            $t->string('nombre_comercial')->nullable();
            $t->string('documento')->nullable();
            $t->string('direccion')->nullable();
            $t->string('telefono')->nullable();
            $t->string('email')->nullable();
            $t->string('logo')->nullable();
            $t->string('logo_mini')->nullable();
            $t->string('zona_horaria')->nullable();
            $t->string('subscription_status')->default('active');
            $t->dateTime('trial_ends_at')->nullable();
            $t->dateTime('subscription_expires_at')->nullable();
            $t->integer('max_sucursales')->default(5);
            $t->boolean('status')->default(true);
            $t->timestamps();
        });

        Schema::create('subscription_plans', function (Blueprint $t) {
            $t->id();
            $t->string('nombre')->nullable();
            $t->decimal('precio_regular_mensual', 12, 2)->default(10);
            $t->decimal('precio_12_meses', 12, 2)->default(100);
            $t->integer('orden')->default(1);
            $t->integer('max_suscripciones')->nullable();
            $t->dateTime('fecha_expiracion')->nullable();
            $t->integer('sucursales_incluidas')->default(5);
            $t->boolean('activo')->default(true);
            $t->timestamps();
        });

        Schema::create('subscriptions', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('empresa_id')->nullable();
            $t->unsignedBigInteger('plan_id')->nullable();
            $t->string('nombre_plan')->nullable();
            $t->integer('ciclo_meses')->default(1);
            $t->integer('max_sucursales')->default(5);
            $t->decimal('monto_total', 12, 2)->default(0);
            $t->boolean('es_tarifa_promocional')->default(false);
            $t->dateTime('fecha_fin_promocion')->nullable();
            $t->decimal('monto_renovacion_regular', 12, 2)->default(0);
            $t->dateTime('fecha_inicio')->nullable();
            $t->dateTime('fecha_vencimiento')->nullable();
            $t->string('estado')->default('active');
            $t->dateTime('last_reminder_sent_at')->nullable();
            $t->integer('reminder_sent_count')->default(0);
            $t->timestamps();
        });

        Schema::create('sucursales', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('empresa_id')->nullable();
            $t->unsignedBigInteger('pais_telefono_id')->nullable();
            $t->string('nombre')->nullable();
            $t->string('direccion')->nullable();
            $t->string('telefono')->nullable();
            $t->boolean('status')->default(true);
            $t->boolean('whatsapp_active')->default(false);
            $t->string('whatsapp_status')->nullable();
            $t->string('whatsapp_instance')->nullable();
            $t->timestamps();
        });

        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('username')->nullable();
            $t->string('email')->unique();
            $t->string('password');
            $t->string('status')->default('activo');
            $t->decimal('sueldo_base', 12, 2)->default(0);
            $t->unsignedBigInteger('empresa_id')->nullable();
            $t->unsignedBigInteger('sucursal_id')->nullable();
            $t->timestamp('email_verified_at')->nullable();
            $t->timestamp('whatsapp_verified_at')->nullable();
            $t->timestamps();
        });

        Schema::create('roles', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('empresa_id')->nullable();
            $t->string('name');
            $t->string('guard_name')->default('web');
            $t->timestamps();
        });

        Schema::create('permissions', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('guard_name')->default('web');
            $t->timestamps();
        });

        Schema::create('model_has_roles', function (Blueprint $t) {
            $t->unsignedBigInteger('role_id');
            $t->string('model_type');
            $t->unsignedBigInteger('model_id');
            $t->unsignedBigInteger('empresa_id')->nullable();
        });

        Schema::create('model_has_permissions', function (Blueprint $t) {
            $t->unsignedBigInteger('permission_id');
            $t->string('model_type');
            $t->unsignedBigInteger('model_id');
            $t->unsignedBigInteger('empresa_id')->nullable();
        });

        Schema::create('role_has_permissions', function (Blueprint $t) {
            $t->unsignedBigInteger('permission_id');
            $t->unsignedBigInteger('role_id');
        });

        Schema::create('empleados', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('empresa_id');
            $t->unsignedBigInteger('sucursal_id')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('nombres');
            $t->string('apellidos');
            $t->string('documento_tipo')->nullable();
            $t->string('documento_numero')->nullable();
            $t->string('email')->nullable();
            $t->string('telefono')->nullable();
            $t->string('cargo')->nullable();
            $t->decimal('sueldo_base', 12, 2)->default(0);
            $t->decimal('porcentaje_comision', 5, 2)->default(0);
            $t->string('tipo_comision')->default('porcentaje');
            $t->string('comision_aplica_a')->default('subtotal');
            $t->decimal('porcentaje_comision_reparacion', 5, 2)->default(0);
            $t->string('tipo_comision_reparacion')->default('porcentaje');
            $t->string('comision_reparacion_aplica_a')->default('mano_obra');
            $t->boolean('estado')->default(true);
            $t->date('fecha_ingreso')->nullable();
            $t->timestamps();
        });

        Schema::create('clientes', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('empresa_id');
            $t->unsignedBigInteger('sucursal_id')->nullable();
            $t->string('nombre');
            $t->string('telefono')->nullable();
            $t->string('email')->nullable();
            $t->boolean('estado')->default(true);
            $t->timestamps();
        });

        Schema::create('categorias', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('empresa_id')->nullable();
            $t->unsignedBigInteger('sucursal_id')->nullable();
            $t->string('nombre');
            $t->string('slug')->nullable();
            $t->timestamps();
        });

        Schema::create('marcas', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('empresa_id')->nullable();
            $t->unsignedBigInteger('sucursal_id')->nullable();
            $t->string('nombre');
            $t->timestamps();
        });

        Schema::create('modelos', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('empresa_id')->nullable();
            $t->unsignedBigInteger('sucursal_id')->nullable();
            $t->unsignedBigInteger('marca_id')->nullable();
            $t->unsignedBigInteger('categoria_id')->nullable();
            $t->string('nombre_comercial');
            $t->string('codigo_modelo')->nullable();
            $t->boolean('estado')->default(true);
            $t->timestamps();
        });

        Schema::create('servicios', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('empresa_id')->nullable();
            $t->unsignedBigInteger('sucursal_id')->nullable();
            $t->unsignedBigInteger('categoria_id')->nullable();
            $t->unsignedBigInteger('marca_id')->nullable();
            $t->unsignedBigInteger('modelo_id')->nullable();
            $t->string('codigo')->nullable();
            $t->string('nombre');
            $t->decimal('precio', 12, 2)->default(0);
            $t->boolean('estado')->default(true);
            $t->timestamps();
        });

        Schema::create('productos', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('empresa_id')->nullable();
            $t->unsignedBigInteger('sucursal_id')->nullable();
            $t->unsignedBigInteger('marca_id')->nullable();
            $t->unsignedBigInteger('modelo_id')->nullable();
            $t->string('sku')->nullable();
            $t->string('codigo_barras')->nullable();
            $t->string('nombre')->nullable();
            $t->string('nombre_variante')->nullable();
            $t->string('condicion')->nullable();
            $t->string('tipo_producto')->default('repuesto');
            $t->decimal('precio_compra', 12, 2)->default(0);
            $t->decimal('precio_venta', 12, 2)->default(0);
            $t->integer('stock')->default(0);
            $t->integer('stock_minimo')->default(0);
            $t->boolean('usa_inventario')->default(true);
            $t->boolean('estado')->default(true);
            $t->timestamps();
        });

        Schema::create('cash_registers', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('empresa_id')->nullable();
            $t->unsignedBigInteger('sucursal_id')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->decimal('opening_amount', 12, 2)->default(0);
            $t->decimal('closing_amount', 12, 2)->nullable();
            $t->decimal('expected_amount', 12, 2)->nullable();
            $t->timestamp('opened_at')->nullable();
            $t->timestamp('closed_at')->nullable();
            $t->string('status')->default('open');
            $t->timestamps();
        });

        Schema::create('cash_movements', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('cash_register_id')->nullable();
            $t->unsignedBigInteger('empresa_id')->nullable();
            $t->unsignedBigInteger('sucursal_id')->nullable();
            $t->string('type');
            $t->string('concepto')->nullable();
            $t->string('metodo_pago')->nullable();
            $t->decimal('amount', 12, 2)->default(0);
            $t->string('description')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
        });

        Schema::create('sales', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('empresa_id');
            $t->unsignedBigInteger('sucursal_id')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->unsignedBigInteger('empleado_id')->nullable();
            $t->unsignedBigInteger('comision_pago_id')->nullable();
            $t->string('codigo_ticket')->nullable();
            $t->string('cliente_nombre')->nullable();
            $t->decimal('subtotal', 12, 2)->default(0);
            $t->decimal('total', 12, 2)->default(0);
            $t->decimal('monto_recibido', 12, 2)->default(0);
            $t->decimal('cambio', 12, 2)->default(0);
            $t->string('estado')->default('completada');
            $t->decimal('comision_porcentaje', 5, 2)->default(0);
            $t->decimal('comision_monto', 12, 2)->default(0);
            $t->string('comision_estado')->default('no_aplica');
            $t->timestamps();
        });

        Schema::create('ordenes_reparacion', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('empresa_id');
            $t->unsignedBigInteger('sucursal_id')->nullable();
            $t->string('numero_orden');
            $t->unsignedBigInteger('cliente_id')->nullable();
            $t->string('cliente_nombre')->nullable();
            $t->string('cliente_telefono')->nullable();
            $t->string('tipo_dispositivo')->default('Smartphone');
            $t->unsignedBigInteger('marca_id')->nullable();
            $t->string('marca_nombre')->nullable();
            $t->unsignedBigInteger('modelo_id')->nullable();
            $t->string('modelo_nombre')->nullable();
            $t->string('color')->nullable();
            $t->string('imei_serie')->nullable();
            $t->text('descripcion_falla');
            $t->text('observaciones_fisicas')->nullable();
            $t->string('contrasena_patron')->nullable();
            $t->json('inspeccion_json')->nullable();
            $t->json('post_servicio_json')->nullable();
            $t->unsignedBigInteger('tecnico_id')->nullable();
            $t->unsignedBigInteger('empleado_id')->nullable();
            $t->decimal('comision_tecnico_pct', 5, 2)->default(0);
            $t->decimal('comision_monto', 12, 2)->default(0);
            $t->string('comision_estado')->default('no_aplica');
            $t->unsignedBigInteger('comision_pago_id')->nullable();
            $t->string('estado_orden')->default('recibido');
            $t->decimal('costo_mano_obra', 12, 2)->default(0);
            $t->decimal('costo_repuestos', 12, 2)->default(0);
            $t->decimal('costo_estimado', 12, 2)->default(0);
            $t->decimal('anticipo', 12, 2)->default(0);
            $t->decimal('saldo_restante', 12, 2)->default(0);
            $t->integer('garantia_dias')->default(30);
            $t->dateTime('fecha_recepcion')->nullable();
            $t->dateTime('fecha_prometida')->nullable();
            $t->dateTime('fecha_entrega')->nullable();
            $t->unsignedBigInteger('sale_id')->nullable();
            $t->timestamps();
        });

        Schema::create('orden_reparacion_items', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('orden_id');
            $t->unsignedBigInteger('producto_id')->nullable();
            $t->unsignedBigInteger('servicio_id')->nullable();
            $t->string('descripcion');
            $t->integer('cantidad')->default(1);
            $t->decimal('precio_costo', 12, 2)->default(0);
            $t->decimal('precio_venta', 12, 2)->default(0);
            $t->decimal('subtotal', 12, 2)->default(0);
            $t->timestamps();
        });

        Schema::create('orden_reparacion_historial', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('orden_id');
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('estado_anterior')->nullable();
            $t->string('estado_nuevo');
            $t->text('comentario')->nullable();
            $t->timestamps();
        });

        Schema::create('comision_pagos', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('empresa_id');
            $t->unsignedBigInteger('sucursal_id')->nullable();
            $t->unsignedBigInteger('empleado_id');
            $t->unsignedBigInteger('user_id')->nullable();
            $t->unsignedBigInteger('cash_register_id')->nullable();
            $t->string('codigo_recibo');
            $t->decimal('monto_total', 12, 2)->default(0);
            $t->decimal('total_ventas_base', 12, 2)->default(0);
            $t->integer('cantidad_ventas')->default(0);
            $t->decimal('total_reparaciones_base', 12, 2)->default(0);
            $t->integer('cantidad_reparaciones')->default(0);
            $t->string('metodo_pago')->default('efectivo');
            $t->dateTime('fecha_pago')->nullable();
            $t->date('periodo_desde')->nullable();
            $t->date('periodo_hasta')->nullable();
            $t->text('notas')->nullable();
            $t->timestamps();
        });

        Schema::create('nominas', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('empresa_id')->nullable();
            $t->unsignedBigInteger('sucursal_id')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->integer('year');
            $t->integer('month');
            $t->string('formato_pago')->default('mensual');
            $t->date('periodo_inicio')->nullable();
            $t->date('periodo_fin')->nullable();
            $t->decimal('total_bruto', 12, 2)->default(0);
            $t->decimal('total_bonos', 12, 2)->default(0);
            $t->decimal('total_descuentos', 12, 2)->default(0);
            $t->decimal('total_comision_reparaciones', 12, 2)->default(0);
            $t->decimal('total_neto', 12, 2)->default(0);
            $t->string('estado')->default('borrador');
            $t->dateTime('fecha_cierre')->nullable();
            $t->text('notas')->nullable();
            $t->timestamps();
        });

        Schema::create('nomina_detalles', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('nomina_id');
            $t->unsignedBigInteger('user_id');
            $t->string('rol_nombre')->nullable();
            $t->decimal('sueldo_base_snapshot', 12, 2)->default(0);
            $t->decimal('bonos', 12, 2)->default(0);
            $t->decimal('descuentos', 12, 2)->default(0);
            $t->decimal('comision_reparaciones', 12, 2)->default(0);
            $t->decimal('monto_pagado_reparaciones_periodo', 12, 2)->default(0);
            $t->integer('reparaciones_reparadas_periodo')->default(0);
            $t->decimal('total_neto', 12, 2)->default(0);
            $t->string('estado_pago')->default('pendiente');
            $t->dateTime('fecha_pago')->nullable();
            $t->text('observaciones')->nullable();
            $t->timestamps();
        });
    }

    private function seedFixtures(): void
    {
        $pais = Pais::create([
            'nombre' => 'México',
            'codigo_iso2' => 'MX',
            'moneda_principal' => 'MXN',
            'simbolo_moneda' => '$',
            'codigo_telefonico' => '+52',
            'zona_horaria' => 'America/Mexico_City',
            'activo' => true,
        ]);

        // El sistema reserva empresa_id=1 para Super Administrador en User::isSuperAdmin()
        Empresa::create([
            'pais_id' => $pais->id,
            'razon_social' => 'Base Central',
            'nombre_comercial' => 'Base Central',
            'status' => true,
        ]);

        $this->empresa = Empresa::create([
            'pais_id' => $pais->id,
            'razon_social' => 'Grupo FixSale SA',
            'nombre_comercial' => 'Grupo FixSale',
            'subscription_status' => 'active',
            'subscription_expires_at' => now()->addMonth(),
            'status' => true,
        ]);

        $this->otraEmpresa = Empresa::create([
            'pais_id' => $pais->id,
            'razon_social' => 'Competencia SA',
            'nombre_comercial' => 'Competencia',
            'subscription_status' => 'active',
            'subscription_expires_at' => now()->addMonth(),
            'status' => true,
        ]);

        $plan = SubscriptionPlan::create([
            'nombre' => 'Plan Multi-Sucursal',
            'precio_regular_mensual' => 50,
            'precio_12_meses' => 500,
            'sucursales_incluidas' => 5,
            'activo' => true,
        ]);

        foreach ([$this->empresa, $this->otraEmpresa] as $emp) {
            Subscription::create([
                'empresa_id' => $emp->id,
                'plan_id' => $plan->id,
                'nombre_plan' => $plan->nombre,
                'ciclo_meses' => 1,
                'max_sucursales' => 5,
                'monto_total' => 50,
                'fecha_inicio' => now()->subDay(),
                'fecha_vencimiento' => now()->addMonth(),
                'estado' => 'active',
            ]);
        }

        $this->servitec = Sucursal::create([
            'empresa_id' => $this->empresa->id,
            'nombre' => 'Servitec',
            'status' => true,
        ]);

        $this->aquiReparamos = Sucursal::create([
            'empresa_id' => $this->empresa->id,
            'nombre' => 'Aquí Reparamos',
            'status' => true,
        ]);

        $this->otraSucursalEmpresa2 = Sucursal::create([
            'empresa_id' => $this->otraEmpresa->id,
            'nombre' => 'Sucursal Externa',
            'status' => true,
        ]);

        // Crear rol Técnico para empresa 1
        $roleTecnico = Role::create([
            'empresa_id' => $this->empresa->id,
            'name' => 'Técnico',
            'guard_name' => 'web',
        ]);

        setPermissionsTeamId($this->empresa->id);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        // El sistema reserva id=1 para Super Administrador en Multitenantable/User::isSuperAdmin
        User::create([
            'name' => 'Super Admin',
            'email' => 'superadmin@fixsale.test',
            'password' => bcrypt('password'),
            'status' => 'activo',
            'empresa_id' => $this->empresa->id,
            'sucursal_id' => $this->servitec->id,
            'email_verified_at' => now(),
            'whatsapp_verified_at' => now(),
        ]);

        $this->tecnicoServitec = User::create([
            'name' => 'Isaac Mendez',
            'email' => 'isaac@servitec.test',
            'password' => bcrypt('password'),
            'status' => 'activo',
            'sueldo_base' => 500,
            'empresa_id' => $this->empresa->id,
            'sucursal_id' => $this->servitec->id,
            'email_verified_at' => now(),
            'whatsapp_verified_at' => now(),
        ]);
        $this->tecnicoServitec->assignRole($roleTecnico);

        $this->tecnicoAquiReparamos = User::create([
            'name' => 'Mariana Lopez',
            'email' => 'mariana@aquireparamos.test',
            'password' => bcrypt('password'),
            'status' => 'activo',
            'sueldo_base' => 600,
            'empresa_id' => $this->empresa->id,
            'sucursal_id' => $this->aquiReparamos->id,
            'email_verified_at' => now(),
            'whatsapp_verified_at' => now(),
        ]);
        $this->tecnicoAquiReparamos->assignRole($roleTecnico);

        $this->usuarioOtraEmpresa = User::create([
            'name' => 'Externo',
            'email' => 'externo@competencia.test',
            'password' => bcrypt('password'),
            'status' => 'activo',
            'empresa_id' => $this->otraEmpresa->id,
            'sucursal_id' => $this->otraSucursalEmpresa2->id,
            'email_verified_at' => now(),
            'whatsapp_verified_at' => now(),
        ]);

        $this->empleadoServitec = Empleado::withoutGlobalScope('multitenancy')
            ->where('user_id', $this->tecnicoServitec->id)
            ->first();
        $this->empleadoServitec->update([
            'porcentaje_comision_reparacion' => 10.00,
            'comision_reparacion_aplica_a' => 'mano_obra',
        ]);

        $this->empleadoAquiReparamos = Empleado::withoutGlobalScope('multitenancy')
            ->where('user_id', $this->tecnicoAquiReparamos->id)
            ->first();
        $this->empleadoAquiReparamos->update([
            'porcentaje_comision_reparacion' => 15.00,
            'comision_reparacion_aplica_a' => 'mano_obra',
        ]);
    }

    public function test_technician_can_switch_branch_filter_and_see_all_orders_of_selected_branch(): void
    {
        $this->withoutVite();
        $this->withoutMiddleware([CheckSubscriptionStatus::class, EnsureWhatsAppIsVerified::class]);

        $this->assertFalse($this->tecnicoServitec->isSuperAdmin());
        $this->assertFalse($this->tecnicoAquiReparamos->isSuperAdmin());

        $ordenServitec = OrdenReparacion::withoutGlobalScope('multitenancy')->create([
            'empresa_id' => $this->empresa->id,
            'sucursal_id' => $this->servitec->id,
            'numero_orden' => 'REP-000001',
            'cliente_nombre' => 'Cliente Servitec',
            'descripcion_falla' => 'Pantalla rota',
            'tecnico_id' => $this->tecnicoServitec->id,
            'estado_orden' => 'recibido',
            'fecha_recepcion' => now(),
        ]);

        $ordenAquiAsignadaAOtro = OrdenReparacion::withoutGlobalScope('multitenancy')->create([
            'empresa_id' => $this->empresa->id,
            'sucursal_id' => $this->aquiReparamos->id,
            'numero_orden' => 'REP-000002',
            'cliente_nombre' => 'Cliente Aqui Asignada',
            'descripcion_falla' => 'Centro de carga',
            'tecnico_id' => $this->tecnicoAquiReparamos->id,
            'estado_orden' => 'en_reparacion',
            'fecha_recepcion' => now(),
        ]);

        $ordenAquiSinAsignar = OrdenReparacion::withoutGlobalScope('multitenancy')->create([
            'empresa_id' => $this->empresa->id,
            'sucursal_id' => $this->aquiReparamos->id,
            'numero_orden' => 'REP-000003',
            'cliente_nombre' => 'Cliente Aqui Sin Asignar',
            'descripcion_falla' => 'Bateria',
            'tecnico_id' => null,
            'estado_orden' => 'recibido',
            'fecha_recepcion' => now(),
        ]);

        // Técnico de Servitec elige Aquí Reparamos en el select: debe ver TODAS las órdenes de Aquí Reparamos
        $response = $this->actingAs($this->tecnicoServitec)
            ->get(route('admin.reparaciones.index', ['sucursal_id' => $this->aquiReparamos->id]));

        $response->assertStatus(200);
        $response->assertInertia(function (Assert $page) use ($ordenAquiAsignadaAOtro, $ordenAquiSinAsignar, $ordenServitec) {
            $page->where('ordenes.data', function ($ordenes) use ($ordenAquiAsignadaAOtro, $ordenAquiSinAsignar, $ordenServitec) {
                $ordenesIds = collect($ordenes)->pluck('id')->all();
                return in_array($ordenAquiAsignadaAOtro->id, $ordenesIds, true)
                    && in_array($ordenAquiSinAsignar->id, $ordenesIds, true)
                    && !in_array($ordenServitec->id, $ordenesIds, true);
            })->where('tecnicos', function ($tecnicos) {
                $tecnicoIds = collect($tecnicos)->pluck('id')->all();
                return in_array($this->tecnicoServitec->id, $tecnicoIds, true)
                    && in_array($this->tecnicoAquiReparamos->id, $tecnicoIds, true);
            });
        });

        // También puede ver todas las sucursales con sucursal_id=all
        $allResponse = $this->actingAs($this->tecnicoServitec)
            ->get(route('admin.reparaciones.index', ['sucursal_id' => 'all']));

        $allResponse->assertStatus(200);
        $allResponse->assertInertia(function (Assert $page) use ($ordenServitec, $ordenAquiAsignadaAOtro, $ordenAquiSinAsignar) {
            $page->where('ordenes.data', function ($ordenes) use ($ordenServitec, $ordenAquiAsignadaAOtro, $ordenAquiSinAsignar) {
                $allIds = collect($ordenes)->pluck('id')->all();
                return in_array($ordenServitec->id, $allIds, true)
                    && in_array($ordenAquiAsignadaAOtro->id, $allIds, true)
                    && in_array($ordenAquiSinAsignar->id, $allIds, true);
            });
        });
    }

    public function test_cross_branch_order_access_inventory_deduction_and_company_isolation(): void
    {
        $this->withoutVite();
        $this->withoutMiddleware([CheckSubscriptionStatus::class, EnsureWhatsAppIsVerified::class]);

        $this->assertFalse($this->tecnicoServitec->isSuperAdmin());
        $this->assertFalse($this->tecnicoAquiReparamos->isSuperAdmin());

        $ordenAqui = OrdenReparacion::withoutGlobalScope('multitenancy')->create([
            'empresa_id' => $this->empresa->id,
            'sucursal_id' => $this->aquiReparamos->id,
            'numero_orden' => 'REP-000010',
            'cliente_nombre' => 'Cliente Cruzado',
            'tipo_dispositivo' => 'Smartphone',
            'marca_nombre' => 'Apple',
            'modelo_nombre' => 'iPhone 13',
            'descripcion_falla' => 'Display',
            'estado_orden' => 'recibido',
            'costo_mano_obra' => 100,
            'costo_estimado' => 100,
            'saldo_restante' => 100,
            'fecha_recepcion' => now(),
        ]);

        $item = OrdenReparacionItem::create([
            'orden_id' => $ordenAqui->id,
            'descripcion' => 'Cambio de pantalla',
            'cantidad' => 1,
            'precio_costo' => 0,
            'precio_venta' => 100,
            'subtotal' => 100,
        ]);

        $repuestoServitec = Producto::withoutGlobalScope('multitenancy')->create([
            'empresa_id' => $this->empresa->id,
            'sucursal_id' => $this->servitec->id,
            'sku' => 'DISP-SRV-1',
            'nombre' => 'Display Servitec',
            'nombre_variante' => 'Display iPhone 13 Servitec',
            'tipo_producto' => 'repuesto',
            'precio_compra' => 50,
            'precio_venta' => 80,
            'stock' => 10,
            'usa_inventario' => true,
            'estado' => true,
        ]);

        $repuestoAqui = Producto::withoutGlobalScope('multitenancy')->create([
            'empresa_id' => $this->empresa->id,
            'sucursal_id' => $this->aquiReparamos->id,
            'sku' => 'DISP-AQ-1',
            'nombre' => 'Display Aqui',
            'nombre_variante' => 'Display iPhone 13 Aqui',
            'tipo_producto' => 'repuesto',
            'precio_compra' => 50,
            'precio_venta' => 80,
            'stock' => 7,
            'usa_inventario' => true,
            'estado' => true,
        ]);

        // 1. Isaac (Servitec) puede abrir la orden de Aquí Reparamos y solo ve repuestos de Servitec
        $showRes = $this->actingAs($this->tecnicoServitec)
            ->get(route('admin.reparaciones.show', $ordenAqui->id));
        $showRes->assertStatus(200);
        $showRes->assertInertia(function (Assert $page) use ($repuestoServitec, $repuestoAqui) {
            $page->where('productosRepuestos', function ($productos) use ($repuestoServitec, $repuestoAqui) {
                $ids = collect($productos)->pluck('id')->all();
                return in_array($repuestoServitec->id, $ids, true)
                    && !in_array($repuestoAqui->id, $ids, true);
            });
        });

        // 2. Isaac (Servitec) puede buscar la orden por QR/folio desde apiFind
        $findRes = $this->actingAs($this->tecnicoServitec)
            ->getJson(route('admin.reparaciones.api-find', ['code' => 'REP-000010']));
        $findRes->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('orden.id', $ordenAqui->id)
            ->assertJsonPath('orden.sucursal_nombre', 'Aquí Reparamos');

        // 3. Isaac actualiza estado y se autoasigna vía preservicio (vincula empleado_id y comisión)
        $preservicioRes = $this->actingAs($this->tecnicoServitec)
            ->post(route('admin.reparaciones.preservicio', $ordenAqui->id), [
                'estado_orden' => 'en_reparacion',
                'tecnico_id' => $this->tecnicoServitec->id,
                'notificar_whatsapp' => false,
            ]);
        $preservicioRes->assertRedirect();

        $ordenAqui->refresh();
        $this->assertSame($this->tecnicoServitec->id, $ordenAqui->tecnico_id);
        $this->assertSame($this->empleadoServitec->id, $ordenAqui->empleado_id);
        $this->assertSame('en_reparacion', $ordenAqui->estado_orden);

        // 4. Isaac agrega un repuesto de Servitec -> descuenta stock de Servitec (no de Aquí Reparamos)
        $addItemRes = $this->actingAs($this->tecnicoServitec)
            ->post(route('admin.reparaciones.add-item', $ordenAqui->id), [
                'producto_id' => $repuestoServitec->id,
                'cantidad' => 2,
            ]);
        $addItemRes->assertRedirect();

        $this->assertEquals(8.0, $repuestoServitec->fresh()->stock);
        $this->assertEquals(7.0, $repuestoAqui->fresh()->stock);

        // 5. Isaac NO puede descontar un repuesto que pertenece al inventario de Aquí Reparamos
        $forbiddenItemRes = $this->actingAs($this->tecnicoServitec)
            ->post(route('admin.reparaciones.add-item', $ordenAqui->id), [
                'producto_id' => $repuestoAqui->id,
                'cantidad' => 1,
            ]);
        $forbiddenItemRes->assertRedirect();
        $this->assertEquals(7.0, $repuestoAqui->fresh()->stock);

        // 6. Si Mariana (Aquí Reparamos) elimina el ítem, el stock regresa al inventario original en Servitec
        $item->refresh();
        $removeRes = $this->actingAs($this->tecnicoAquiReparamos)
            ->delete(route('admin.reparaciones.remove-item', [$ordenAqui->id, $item->id]));
        $removeRes->assertRedirect();

        $this->assertEquals(9.0, $repuestoServitec->fresh()->stock); // 8 + $item->cantidad (1)

        // 7. Aislamiento entre empresas intacto: usuario de otra empresa NO puede acceder
        $otherCompanyRes = $this->actingAs($this->usuarioOtraEmpresa)
            ->getJson(route('admin.reparaciones.show', $ordenAqui->id));
        $this->assertContains($otherCompanyRes->getStatusCode(), [403, 404]);
    }

    public function test_commissions_and_payroll_belong_to_technician_branch_regardless_of_order_branch(): void
    {
        $ordenCruzada = OrdenReparacion::withoutGlobalScope('multitenancy')->create([
            'empresa_id' => $this->empresa->id,
            'sucursal_id' => $this->aquiReparamos->id,
            'numero_orden' => 'REP-000099',
            'cliente_nombre' => 'Cliente Comision',
            'tipo_dispositivo' => 'Smartphone',
            'marca_nombre' => 'Samsung',
            'modelo_nombre' => 'S23',
            'descripcion_falla' => 'Modulo',
            'tecnico_id' => $this->tecnicoServitec->id,
            'empleado_id' => $this->empleadoServitec->id,
            'estado_orden' => 'entregado_reparado',
            'costo_mano_obra' => 200.00,
            'costo_estimado' => 200.00,
            'anticipo' => 200.00,
            'saldo_restante' => 0.00,
            'comision_tecnico_pct' => 10.00,
            'comision_monto' => 20.00,
            'comision_estado' => 'pendiente',
            'fecha_recepcion' => now(),
            'fecha_entrega' => now(),
        ]);

        OrdenReparacionHistorial::create([
            'orden_id' => $ordenCruzada->id,
            'user_id' => $this->tecnicoServitec->id,
            'estado_anterior' => 'en_reparacion',
            'estado_nuevo' => 'entregado_reparado',
            'comentario' => 'Entregado y pagado',
        ]);

        $commissionService = app(CommissionService::class);

        // 1. Dashboard filtrado por Servitec (sucursal del técnico) SÍ muestra la comisión de su técnico
        $dashServitec = $commissionService->getCommissionsDashboard([], $this->empresa->id, $this->servitec->id);
        $repIdsServitec = collect($dashServitec['reparaciones']->items())->pluck('id')->all();
        $this->assertContains($ordenCruzada->id, $repIdsServitec);
        $this->assertSame(20.00, (float) $dashServitec['stats']['comisiones_reparaciones']);

        // 2. Dashboard filtrado por Aquí Reparamos NO duplica la comisión del técnico de Servitec
        $dashAqui = $commissionService->getCommissionsDashboard([], $this->empresa->id, $this->aquiReparamos->id);
        $repIdsAqui = collect($dashAqui['reparaciones']->items())->pluck('id')->all();
        $this->assertNotContains($ordenCruzada->id, $repIdsAqui);
        $this->assertSame(0.00, (float) $dashAqui['stats']['comisiones_reparaciones']);

        // 3. Nómina de Servitec incluye la comisión generada por Isaac en la orden de Aquí Reparamos
        $this->actingAs($this->tecnicoServitec);
        $nominaController = app(NominaController::class);
        $nominaReq = Request::create('/admin/nomina/generar', 'POST', [
            'formato_pago' => 'mensual',
            'fecha_referencia' => now()->toDateString(),
            'sucursal_id' => $this->servitec->id,
        ]);
        $nominaController->generar($nominaReq);

        $detalleIsaac = NominaDetalle::where('user_id', $this->tecnicoServitec->id)->first();
        $this->assertNotNull($detalleIsaac);
        $this->assertSame(20.00, (float) $detalleIsaac->comision_reparaciones);
        $this->assertSame(520.00, (float) $detalleIsaac->total_neto);

        // 4. Liquidación de comisiones pendiente y pagada desde la sucursal del técnico
        $pending = $commissionService->getPendingItemsForEmployee($this->empleadoServitec);
        $this->assertContains($ordenCruzada->id, $pending['reparaciones']->pluck('id')->all());
        $this->assertSame(20.00, (float) $pending['total_pendiente']);

        $pago = $commissionService->liquidateCommissions(
            $this->empleadoServitec,
            [],
            [$ordenCruzada->id],
            'efectivo',
            null,
            'Liquidación crossover',
            $this->tecnicoServitec->id,
            false
        );

        $ordenCruzada->refresh();
        $this->assertSame('pagada', $ordenCruzada->comision_estado);
        $this->assertSame($pago->id, $ordenCruzada->comision_pago_id);
        $this->assertSame(20.00, (float) $pago->monto_total);
    }
}
