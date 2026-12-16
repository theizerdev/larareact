<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('user_sucursal')) {
            Schema::create('user_sucursal', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->foreignId('sucursal_id')->constrained('sucursales')->cascadeOnDelete();
                $table->timestamps();

                $table->unique(['user_id', 'sucursal_id']);
            });
        }

        if (! Schema::hasTable('empleado_sucursal')) {
            Schema::create('empleado_sucursal', function (Blueprint $table) {
                $table->id();
                $table->foreignId('empleado_id')->constrained('empleados')->cascadeOnDelete();
                $table->foreignId('sucursal_id')->constrained('sucursales')->cascadeOnDelete();
                $table->timestamps();

                $table->unique(['empleado_id', 'sucursal_id']);
            });
        }

        $now = now();

        if (Schema::hasTable('users') && Schema::hasTable('sucursales')) {
            $userRows = DB::table('users')
                ->join('sucursales', 'sucursales.id', '=', 'users.sucursal_id')
                ->whereNotNull('users.sucursal_id')
                ->select('users.id as user_id', 'users.sucursal_id')
                ->get()
                ->map(fn ($row) => [
                    'user_id' => (int) $row->user_id,
                    'sucursal_id' => (int) $row->sucursal_id,
                    'created_at' => $now,
                    'updated_at' => $now,
                ])
                ->all();

            if (! empty($userRows)) {
                foreach (array_chunk($userRows, 200) as $chunk) {
                    DB::table('user_sucursal')->insertOrIgnore($chunk);
                }
            }
        }

        if (Schema::hasTable('empleados') && Schema::hasTable('sucursales')) {
            $empleadoRows = DB::table('empleados')
                ->join('sucursales', 'sucursales.id', '=', 'empleados.sucursal_id')
                ->whereNotNull('empleados.sucursal_id')
                ->select('empleados.id as empleado_id', 'empleados.sucursal_id')
                ->get()
                ->map(fn ($row) => [
                    'empleado_id' => (int) $row->empleado_id,
                    'sucursal_id' => (int) $row->sucursal_id,
                    'created_at' => $now,
                    'updated_at' => $now,
                ])
                ->all();

            if (! empty($empleadoRows)) {
                foreach (array_chunk($empleadoRows, 200) as $chunk) {
                    DB::table('empleado_sucursal')->insertOrIgnore($chunk);
                }
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('empleado_sucursal');
        Schema::dropIfExists('user_sucursal');
    }
};
