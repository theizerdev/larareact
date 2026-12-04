<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('crm_bot_settings', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('empresa_id')->index();
            $table->unsignedBigInteger('sucursal_id')->nullable()->index();
            $table->boolean('is_enabled')->default(false);
            $table->string('bot_name', 80)->default('Asistente FixSale');
            $table->text('welcome_message')->nullable();
            $table->unsignedSmallInteger('welcome_cooldown_hours')->default(24);
            $table->boolean('off_hours_enabled')->default(false);
            $table->text('off_hours_message')->nullable();
            $table->string('working_hours_start', 5)->default('08:00');
            $table->string('working_hours_end', 5)->default('19:00');
            $table->json('working_days')->nullable();
            $table->boolean('fallback_enabled')->default(true);
            $table->text('fallback_message')->nullable();
            $table->text('handoff_message')->nullable();
            $table->unsignedInteger('human_pause_minutes')->default(720);
            $table->unsignedSmallInteger('max_bot_replies_per_hour')->default(12);
            $table->unsignedSmallInteger('reply_cooldown_seconds')->default(3);
            $table->json('menu_options')->nullable();
            $table->timestamps();

            $table->unique(['empresa_id', 'sucursal_id'], 'crm_bot_settings_empresa_sucursal_unique');
        });

        Schema::create('crm_bot_rules', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('empresa_id')->index();
            $table->unsignedBigInteger('sucursal_id')->nullable()->index();
            $table->string('name', 120);
            $table->json('keywords');
            $table->string('match_type', 20)->default('contains');
            $table->string('action_type', 32)->default('reply');
            $table->text('response_text')->nullable();
            $table->unsignedBigInteger('assign_tag_id')->nullable();
            $table->unsignedBigInteger('assign_user_id')->nullable();
            $table->smallInteger('priority')->default(10);
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('hits_count')->default(0);
            $table->timestamps();

            $table->index(['empresa_id', 'is_active', 'priority'], 'crm_bot_rules_lookup_idx');
        });

        Schema::table('crm_conversations', function (Blueprint $table) {
            $table->boolean('bot_paused')->default(false)->after('last_message_at');
            $table->timestamp('bot_paused_until')->nullable()->after('bot_paused');
            $table->string('bot_state', 64)->nullable()->after('bot_paused_until');
            $table->timestamp('bot_last_replied_at')->nullable()->after('bot_state');
            $table->timestamp('bot_welcome_sent_at')->nullable()->after('bot_last_replied_at');
            $table->unsignedSmallInteger('bot_replies_hour_count')->default(0)->after('bot_welcome_sent_at');
            $table->timestamp('bot_replies_hour_reset_at')->nullable()->after('bot_replies_hour_count');
        });
    }

    public function down(): void
    {
        Schema::table('crm_conversations', function (Blueprint $table) {
            $table->dropColumn([
                'bot_paused',
                'bot_paused_until',
                'bot_state',
                'bot_last_replied_at',
                'bot_welcome_sent_at',
                'bot_replies_hour_count',
                'bot_replies_hour_reset_at',
            ]);
        });

        Schema::dropIfExists('crm_bot_rules');
        Schema::dropIfExists('crm_bot_settings');
    }
};
