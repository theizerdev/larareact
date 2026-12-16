<?php

namespace Tests\Feature\Admin;

use App\Http\Middleware\CheckSubscriptionStatus;
use App\Http\Middleware\EnsureWhatsAppIsVerified;
use App\Http\Middleware\TenantSwitchMiddleware;
use App\Models\CashRegister;
use App\Models\Empleado;
use App\Models\Empresa;
use App\Models\Producto;
use App\Models\Role;
use App\Models\Sucursal;
use App\Models\User;
use App\Services\EmployeeService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class MultiBranchEmployeeTest extends TestCase
{
    private Empresa $empresa;
    private Empresa $otraEmpresa;
    private Sucursal $sucursalA;
    private Sucursal $sucursalB;
    private Sucursal $sucursalC;
    private Sucursal $sucursalOtraEmpresa;
    private User $adminUser;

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

        $sqlitePdo = DB::connection('sqlite')->getPdo();
        DB::connection('landlord')->setPdo($sqlitePdo);

        $this->createSchema();
        $this->seedFixtures();
    }

    private function createSchema(): void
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
            $t->text('descripcion')->nullable();
            $t->decimal('precio_regular_mensual', 12, 2)->default(10);
            $t->decimal('precio_promocional_mensual', 12, 2)->default(0);
            $t->boolean('tiene_promocion')->default(false);
            $t->integer('meses_duracion_promocion')->default(0);
            $t->string('badge_promocion')->nullable();
            $t->boolean('destacado')->default(false);
            $t->integer('orden')->default(1);
            $t->integer('ciclo_meses')->default(1);
            $t->integer('max_suscripciones')->nullable();
            $t->dateTime('fecha_expiracion')->nullable();
            $t->decimal('precio_3_meses', 12, 2)->default(0);
            $t->decimal('precio_6_meses', 12, 2)->default(0);
            $t->decimal('precio_12_meses', 12, 2)->default(100);
            $t->decimal('precio_sucursal_extra_mensual', 12, 2)->default(0);
            $t->decimal('costo_por_mensaje_usd', 12, 4)->default(0);
            $t->integer('mensajes_incluidos_mes')->default(0);
            $t->integer('max_mensajes_acumulados')->default(0);
            $t->integer('min_compra_mensajes')->default(0);
            $t->integer('sucursales_incluidas')->default(5);
            $t->json('modulos_incluidos')->nullable();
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
            $t->dateTime('fecha_inicio')->nullable();
            $t->dateTime('fecha_vencimiento')->nullable();
            $t->string('estado')->default('active');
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
            $t->string('telefono')->nullable();
            $t->unsignedBigInteger('pais_telefono_id')->nullable();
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
            $t->string('direccion')->nullable();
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
            $t->text('notas')->nullable();
            $t->timestamps();
        });

        Schema::create('user_sucursal', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('sucursal_id');
            $t->timestamps();
            $t->unique(['user_id', 'sucursal_id']);
        });

        Schema::create('empleado_sucursal', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('empleado_id');
            $t->unsignedBigInteger('sucursal_id');
            $t->timestamps();
            $t->unique(['empleado_id', 'sucursal_id']);
        });

        Schema::create('productos', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('empresa_id')->nullable();
            $t->unsignedBigInteger('sucursal_id')->nullable();
            $t->string('nombre')->nullable();
            $t->string('nombre_variante')->nullable();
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
            $t->string('status')->default('open');
            $t->dateTime('opened_at')->nullable();
            $t->timestamps();
        });
    }

    private function seedFixtures(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        DB::table('pais')->insert([
            'id' => 1,
            'nombre' => 'México',
            'codigo_iso2' => 'MX',
            'moneda_principal' => 'MXN',
            'simbolo_moneda' => '$',
            'codigo_telefonico' => '+52',
            'zona_horaria' => 'America/Mexico_City',
            'activo' => true,
        ]);

        // Empresa 1 reservada para plataforma/SuperAdmin; creamos primero id=1 para que empresa demo sea id=2
        Empresa::create([
            'pais_id' => 1,
            'razon_social' => 'Plataforma Root',
            'nombre_comercial' => 'Plataforma',
            'subscription_status' => 'active',
            'status' => true,
        ]);

        $this->empresa = Empresa::create([
            'pais_id' => 1,
            'razon_social' => 'Empresa Demo',
            'nombre_comercial' => 'FixSale Demo',
            'subscription_status' => 'active',
            'status' => true,
        ]);

        $this->otraEmpresa = Empresa::create([
            'pais_id' => 1,
            'razon_social' => 'Otra Empresa',
            'nombre_comercial' => 'Otra Demo',
            'subscription_status' => 'active',
            'status' => true,
        ]);

        $this->assertGreaterThan(1, $this->empresa->id);

        $this->sucursalA = Sucursal::create([
            'empresa_id' => $this->empresa->id,
            'nombre' => 'Sucursal Centro',
            'direccion' => 'Av. Central 100',
            'status' => true,
        ]);

        $this->sucursalB = Sucursal::create([
            'empresa_id' => $this->empresa->id,
            'nombre' => 'Sucursal Norte',
            'direccion' => 'Av. Norte 200',
            'status' => true,
        ]);

        $this->sucursalC = Sucursal::create([
            'empresa_id' => $this->empresa->id,
            'nombre' => 'Sucursal Sur',
            'direccion' => 'Av. Sur 300',
            'status' => true,
        ]);

        $this->sucursalOtraEmpresa = Sucursal::create([
            'empresa_id' => $this->otraEmpresa->id,
            'nombre' => 'Sucursal Externa',
            'status' => true,
        ]);

        $adminRole = Role::create([
            'empresa_id' => $this->empresa->id,
            'name' => 'Administrador',
            'guard_name' => 'web',
        ]);

        Role::create([
            'empresa_id' => $this->empresa->id,
            'name' => 'Vendedor',
            'guard_name' => 'web',
        ]);

        // Crear usuario dummy id=1 antes de crear otros usuarios para evitar colisión con id=1 (reservado a SuperAdmin)
        DB::table('users')->insert([
            'id' => 1,
            'name' => 'Root SuperAdmin',
            'username' => 'root',
            'email' => 'root@demo.test',
            'password' => Hash::make('secret123'),
            'status' => 'activo',
            'empresa_id' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->adminUser = User::create([
            'name' => 'Admin Empresa',
            'username' => 'admin.empresa',
            'email' => 'admin@demo.test',
            'password' => Hash::make('secret123'),
            'status' => 'activo',
            'empresa_id' => $this->empresa->id,
            'sucursal_id' => $this->sucursalA->id,
            'email_verified_at' => now(),
            'whatsapp_verified_at' => now(),
        ]);

        setPermissionsTeamId($this->empresa->id);
        DB::table('model_has_roles')->insert([
            'role_id' => $adminRole->id,
            'model_type' => User::class,
            'model_id' => $this->adminUser->id,
            'empresa_id' => $this->empresa->id,
        ]);
    }

    public function test_employee_creation_links_multiple_branches_with_single_user_and_email(): void
    {
        $service = app(EmployeeService::class);

        $empleado = $service->create([
            'nombres' => 'Carlos',
            'apellidos' => 'Méndez',
            'email' => 'carlos@demo.test',
            'sueldo_base' => 1200,
            'porcentaje_comision' => 5,
            'sucursal_id' => $this->sucursalA->id,
            'sucursal_ids' => [$this->sucursalA->id, $this->sucursalB->id],
            'crear_usuario' => true,
            'password' => 'Secret123!',
            'rol' => 'Vendedor',
        ], $this->empresa->id);

        $this->assertNotNull($empleado->user_id);
        $this->assertSame(1, User::where('email', 'carlos@demo.test')->count());
        $this->assertSame(1, Empleado::withoutGlobalScope('multitenancy')->where('email', 'carlos@demo.test')->count());

        $this->assertDatabaseHas('empleado_sucursal', [
            'empleado_id' => $empleado->id,
            'sucursal_id' => $this->sucursalA->id,
        ]);
        $this->assertDatabaseHas('empleado_sucursal', [
            'empleado_id' => $empleado->id,
            'sucursal_id' => $this->sucursalB->id,
        ]);
        $this->assertDatabaseHas('user_sucursal', [
            'user_id' => $empleado->user_id,
            'sucursal_id' => $this->sucursalA->id,
        ]);
        $this->assertDatabaseHas('user_sucursal', [
            'user_id' => $empleado->user_id,
            'sucursal_id' => $this->sucursalB->id,
        ]);

        // Actualizar sueldo y agregar tercera sucursal desde EmployeeService
        $updated = $service->update($empleado, [
            'nombres' => 'Carlos',
            'apellidos' => 'Méndez',
            'sueldo_base' => 1500,
            'sucursal_id' => $this->sucursalA->id,
            'sucursal_ids' => [$this->sucursalA->id, $this->sucursalB->id, $this->sucursalC->id],
        ]);

        $this->assertEquals(1500.0, (float) $updated->user->fresh()->sueldo_base);
        $this->assertCount(3, $updated->sucursales);
        $this->assertCount(3, $updated->user->fresh()->sucursales);
    }

    public function test_single_branch_employee_logs_in_without_branch_selection_screen(): void
    {
        $service = app(EmployeeService::class);
        $empleado = $service->create([
            'nombres' => 'Lucía',
            'apellidos' => 'Rojas',
            'email' => 'lucia@demo.test',
            'porcentaje_comision' => 5,
            'sucursal_id' => $this->sucursalA->id,
            'sucursal_ids' => [$this->sucursalA->id],
            'crear_usuario' => true,
            'password' => 'Secret123!',
            'rol' => 'Vendedor',
        ], $this->empresa->id);

        $empleado->user->forceFill([
            'email_verified_at' => now(),
            'whatsapp_verified_at' => now(),
        ])->save();

        $response = $this->withoutMiddleware([CheckSubscriptionStatus::class, EnsureWhatsAppIsVerified::class])
            ->post('/login', [
                'email' => 'lucia@demo.test',
                'password' => 'Secret123!',
            ]);

        $response->assertRedirect(config('fortify.home'));
        $this->assertFalse(session()->has(TenantSwitchMiddleware::SESSION_REQUIRES_BRANCH_SELECTION_KEY));
    }

    public function test_multi_branch_employee_must_select_branch_on_login_and_system_adapts_to_selected_branch(): void
    {
        $service = app(EmployeeService::class);
        $empleado = $service->create([
            'nombres' => 'Miguel',
            'apellidos' => 'Torres',
            'email' => 'miguel@demo.test',
            'porcentaje_comision' => 5,
            'sucursal_id' => $this->sucursalA->id,
            'sucursal_ids' => [$this->sucursalA->id, $this->sucursalB->id],
            'crear_usuario' => true,
            'password' => 'Secret123!',
            'rol' => 'Vendedor',
        ], $this->empresa->id);

        $user = $empleado->user;
        $user->forceFill([
            'email_verified_at' => now(),
            'whatsapp_verified_at' => now(),
        ])->save();

        $prodA = Producto::create([
            'empresa_id' => $this->empresa->id,
            'sucursal_id' => $this->sucursalA->id,
            'nombre' => 'Producto A',
            'stock' => 10,
        ]);
        $prodB = Producto::create([
            'empresa_id' => $this->empresa->id,
            'sucursal_id' => $this->sucursalB->id,
            'nombre' => 'Producto B',
            'stock' => 5,
        ]);

        CashRegister::create([
            'empresa_id' => $this->empresa->id,
            'sucursal_id' => $this->sucursalA->id,
            'user_id' => $this->adminUser->id,
            'status' => 'open',
            'opened_at' => now(),
        ]);
        $cajaB = CashRegister::create([
            'empresa_id' => $this->empresa->id,
            'sucursal_id' => $this->sucursalB->id,
            'user_id' => $this->adminUser->id,
            'status' => 'open',
            'opened_at' => now(),
        ]);

        Route::middleware(['web', 'auth'])->get('/_test/branch-context', function () {
            $user = auth()->user();

            return response()->json([
                'active_sucursal_id' => $user?->sucursal_id ? (int) $user->sucursal_id : null,
                'db_sucursal_id' => $user ? (int) DB::table('users')->where('id', $user->id)->value('sucursal_id') : null,
                'producto_ids' => Producto::orderBy('id')->pluck('id')->all(),
                'active_register_id' => CashRegister::getActiveRegister()?->id,
                'empleado_visible_id' => $user ? Empleado::where('user_id', $user->id)->value('id') : null,
            ]);
        });

        // 1. Login redirige a /select-branch
        $loginRes = $this->withoutMiddleware([CheckSubscriptionStatus::class, EnsureWhatsAppIsVerified::class])
            ->post('/login', [
                'email' => 'miguel@demo.test',
                'password' => 'Secret123!',
            ]);
        $loginRes->assertRedirect(route('branch.select'));

        // 2. No puede navegar a rutas internas hasta elegir sucursal
        $this->withoutMiddleware([CheckSubscriptionStatus::class, EnsureWhatsAppIsVerified::class])
            ->get('/_test/branch-context')
            ->assertRedirect(route('branch.select'));

        // 3. No puede elegir una sucursal no asignada (C ni de otra empresa)
        $this->withoutMiddleware([CheckSubscriptionStatus::class, EnsureWhatsAppIsVerified::class])
            ->post('/select-branch', ['sucursal_id' => $this->sucursalC->id])
            ->assertSessionHasErrors('sucursal_id');

        $this->withoutMiddleware([CheckSubscriptionStatus::class, EnsureWhatsAppIsVerified::class])
            ->post('/select-branch', ['sucursal_id' => $this->sucursalOtraEmpresa->id])
            ->assertSessionHasErrors('sucursal_id');

        // 4. Tampoco puede elegir "Todas las sucursales" por no ser Administrador
        $this->withoutMiddleware([CheckSubscriptionStatus::class, EnsureWhatsAppIsVerified::class])
            ->post('/select-branch', ['sucursal_id' => null])
            ->assertSessionHasErrors('sucursal_id');

        // 5. Selecciona Sucursal Norte (B)
        $selectRes = $this->withoutMiddleware([CheckSubscriptionStatus::class, EnsureWhatsAppIsVerified::class])
            ->post('/select-branch', ['sucursal_id' => $this->sucursalB->id]);
        $selectRes->assertRedirect(config('fortify.home'));

        // 6. Al hacer una petición, auth()->user()->sucursal_id y Multitenantable operan sobre B sin alterar BD
        $ctxB = $this->withoutMiddleware([CheckSubscriptionStatus::class, EnsureWhatsAppIsVerified::class])
            ->getJson('/_test/branch-context');
        $ctxB->assertOk()->assertJson([
            'active_sucursal_id' => $this->sucursalB->id,
            'db_sucursal_id' => $this->sucursalA->id,
            'producto_ids' => [$prodB->id],
            'active_register_id' => $cajaB->id,
            'empleado_visible_id' => $empleado->id,
        ]);

        // 7. Puede cambiar en caliente a Sucursal Centro (A) desde el switcher superior
        $switchRes = $this->withoutMiddleware([CheckSubscriptionStatus::class, EnsureWhatsAppIsVerified::class])
            ->postJson('/branch-switch', ['sucursal_id' => $this->sucursalA->id]);
        $switchRes->assertOk()->assertJson([
            'success' => true,
            'sucursal_id' => $this->sucursalA->id,
            'sucursal_nombre' => 'Sucursal Centro',
        ]);

        $ctxA = $this->withoutMiddleware([CheckSubscriptionStatus::class, EnsureWhatsAppIsVerified::class])
            ->getJson('/_test/branch-context');
        $ctxA->assertOk()->assertJson([
            'active_sucursal_id' => $this->sucursalA->id,
            'db_sucursal_id' => $this->sucursalA->id,
            'producto_ids' => [$prodA->id],
            'empleado_visible_id' => $empleado->id,
        ]);
    }

    public function test_user_sync_sucursales_updates_linked_employee_branches(): void
    {
        $user = User::create([
            'name' => 'Elena Vargas',
            'username' => 'elena.vargas',
            'email' => 'elena@demo.test',
            'password' => Hash::make('Secret123!'),
            'status' => 'activo',
            'empresa_id' => $this->empresa->id,
            'sucursal_id' => $this->sucursalA->id,
            'email_verified_at' => now(),
            'whatsapp_verified_at' => now(),
        ]);

        $user->syncSucursales([$this->sucursalA->id, $this->sucursalC->id], $this->sucursalA->id);
        app(EmployeeService::class)->syncUserToEmployee($user->fresh(['roles', 'sucursales']));

        $empleado = Empleado::withoutGlobalScope('multitenancy')->where('user_id', $user->id)->firstOrFail();

        $this->assertDatabaseHas('empleado_sucursal', [
            'empleado_id' => $empleado->id,
            'sucursal_id' => $this->sucursalA->id,
        ]);
        $this->assertDatabaseHas('empleado_sucursal', [
            'empleado_id' => $empleado->id,
            'sucursal_id' => $this->sucursalC->id,
        ]);
    }

    public function test_company_admin_can_switch_between_all_company_branches_and_all_branches_mode(): void
    {
        $this->actingAs($this->adminUser);

        // Admin puede cambiar a Sucursal Norte (B) aunque no esté en pivote
        $resB = $this->withoutMiddleware([CheckSubscriptionStatus::class, EnsureWhatsAppIsVerified::class])
            ->postJson('/branch-switch', ['sucursal_id' => $this->sucursalB->id]);
        $resB->assertOk()->assertJson([
            'success' => true,
            'sucursal_id' => $this->sucursalB->id,
        ]);

        // Admin puede cambiar a "Todas las sucursales" (null)
        $resAll = $this->withoutMiddleware([CheckSubscriptionStatus::class, EnsureWhatsAppIsVerified::class])
            ->postJson('/branch-switch', ['sucursal_id' => null]);
        $resAll->assertOk()->assertJson([
            'success' => true,
            'sucursal_id' => null,
        ]);

        // Admin NO puede cambiar a una sucursal de otra empresa
        $resOther = $this->withoutMiddleware([CheckSubscriptionStatus::class, EnsureWhatsAppIsVerified::class])
            ->postJson('/branch-switch', ['sucursal_id' => $this->sucursalOtraEmpresa->id]);
        $resOther->assertStatus(403);
    }

    public function test_employee_in_primary_company_id_1_with_multiple_branches_selects_and_switches_branches(): void
    {
        $branch1 = Sucursal::create([
            'empresa_id' => 1,
            'nombre' => 'Ciudad de México',
            'status' => true,
        ]);
        $branch2 = Sucursal::create([
            'empresa_id' => 1,
            'nombre' => 'Guadalajara',
            'status' => true,
        ]);

        Role::create([
            'empresa_id' => 1,
            'name' => 'Técnico',
            'guard_name' => 'web',
        ]);

        $empleado = app(EmployeeService::class)->create([
            'nombres' => 'Theizer',
            'apellidos' => 'Gonzalez',
            'email' => 'theizer.emp1@demo.test',
            'porcentaje_comision' => 5,
            'sucursal_id' => $branch1->id,
            'sucursal_ids' => [$branch1->id, $branch2->id],
            'crear_usuario' => true,
            'password' => 'Secret123!',
            'rol' => 'Técnico',
        ], 1);

        $empleado->user->forceFill([
            'email_verified_at' => now(),
            'whatsapp_verified_at' => now(),
        ])->save();

        $this->assertFalse($empleado->user->isSuperAdmin());

        $loginRes = $this->withoutMiddleware([CheckSubscriptionStatus::class, EnsureWhatsAppIsVerified::class])
            ->post('/login', [
                'email' => 'theizer.emp1@demo.test',
                'password' => 'Secret123!',
            ]);
        $loginRes->assertRedirect(route('branch.select'));

        $switchRes = $this->withoutMiddleware([CheckSubscriptionStatus::class, EnsureWhatsAppIsVerified::class])
            ->postJson('/branch-switch', ['sucursal_id' => $branch2->id]);
        $switchRes->assertOk()->assertJson([
            'success' => true,
            'sucursal_id' => $branch2->id,
            'sucursal_nombre' => 'Guadalajara',
        ]);

        // Un Técnico en empresa_id = 1 debe ir al dashboard de taller, NO al dashboard de SuperAdmin
        $dashboardRes = $this->withoutMiddleware([CheckSubscriptionStatus::class, EnsureWhatsAppIsVerified::class])
            ->get('/dashboard');
        $dashboardRes->assertRedirect(route('admin.vendedor.dashboard', ['view' => 'taller']));

        // Y debe recibir 403 si intenta acceder directamente al dashboard de SuperAdmin
        $this->withoutMiddleware([CheckSubscriptionStatus::class, EnsureWhatsAppIsVerified::class])
            ->get('/superadministrador/dashboard0')
            ->assertStatus(403);
    }
}
