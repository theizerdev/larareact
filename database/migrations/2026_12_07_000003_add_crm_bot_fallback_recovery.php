<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('crm_conversations', function (Blueprint $table) {
            $table->unsignedSmallInteger('bot_fallback_count')->default(0);
        });

        if (Schema::hasTable('crm_bot_settings')) {
            DB::table('crm_bot_settings')
                ->where('fallback_message', 'No entendí tu consulta 🤔. Escribe *menu* para ver las opciones disponibles o *4* para hablar con un asesor.')
                ->update([
                    'fallback_message' => 'No logré identificar lo que necesitas 🤔. ¿Puedes darme un poco más de detalle o decirme si quieres consultar una reparación, precios o hablar con un asesor?',
                ]);
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('crm_bot_settings')) {
            DB::table('crm_bot_settings')
                ->where('fallback_message', 'No logré identificar lo que necesitas 🤔. ¿Puedes darme un poco más de detalle o decirme si quieres consultar una reparación, precios o hablar con un asesor?')
                ->update([
                    'fallback_message' => 'No entendí tu consulta 🤔. Escribe *menu* para ver las opciones disponibles o *4* para hablar con un asesor.',
                ]);
        }

        Schema::table('crm_conversations', function (Blueprint $table) {
            $table->dropColumn('bot_fallback_count');
        });
    }
};
