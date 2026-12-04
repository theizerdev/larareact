<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('crm_bot_settings')) {
            Schema::table('crm_bot_settings', function (Blueprint $table) {
                if (! Schema::hasColumn('crm_bot_settings', 'budget_reminder_enabled')) {
                    $table->boolean('budget_reminder_enabled')->default(false)->after('menu_options');
                    $table->unsignedSmallInteger('budget_reminder_hours')->default(24)->after('budget_reminder_enabled');
                    $table->text('budget_reminder_message')->nullable()->after('budget_reminder_hours');
                    $table->boolean('pickup_reminder_enabled')->default(false)->after('budget_reminder_message');
                    $table->unsignedSmallInteger('pickup_reminder_days')->default(3)->after('pickup_reminder_enabled');
                    $table->text('pickup_reminder_message')->nullable()->after('pickup_reminder_days');
                    $table->boolean('csat_enabled')->default(false)->after('pickup_reminder_message');
                    $table->unsignedSmallInteger('csat_delay_hours')->default(24)->after('csat_enabled');
                    $table->text('csat_message')->nullable()->after('csat_delay_hours');
                }
            });
        }

        if (! Schema::hasTable('crm_followup_logs')) {
            Schema::create('crm_followup_logs', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('empresa_id')->index();
                $table->unsignedBigInteger('sucursal_id')->nullable()->index();
                $table->unsignedBigInteger('orden_id')->index();
                $table->unsignedBigInteger('conversation_id')->nullable()->index();
                $table->string('type', 40);
                $table->timestamp('sent_at')->nullable();
                $table->json('metadata')->nullable();
                $table->timestamps();

                $table->unique(['orden_id', 'type'], 'crm_followup_logs_orden_type_unique');
                $table->index(['empresa_id', 'type', 'sent_at'], 'crm_followup_logs_empresa_type_idx');
            });
        }

        if (! Schema::hasTable('crm_csat_responses')) {
            Schema::create('crm_csat_responses', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('empresa_id')->index();
                $table->unsignedBigInteger('sucursal_id')->nullable()->index();
                $table->unsignedBigInteger('orden_id')->unique();
                $table->unsignedBigInteger('tecnico_id')->nullable()->index();
                $table->unsignedBigInteger('contact_id')->nullable()->index();
                $table->unsignedBigInteger('conversation_id')->nullable()->index();
                $table->unsignedTinyInteger('rating');
                $table->text('comment')->nullable();
                $table->timestamp('responded_at')->nullable();
                $table->timestamps();

                $table->index(['empresa_id', 'responded_at'], 'crm_csat_empresa_date_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('crm_csat_responses');
        Schema::dropIfExists('crm_followup_logs');

        if (Schema::hasTable('crm_bot_settings') && Schema::hasColumn('crm_bot_settings', 'budget_reminder_enabled')) {
            Schema::table('crm_bot_settings', function (Blueprint $table) {
                $table->dropColumn([
                    'budget_reminder_enabled',
                    'budget_reminder_hours',
                    'budget_reminder_message',
                    'pickup_reminder_enabled',
                    'pickup_reminder_days',
                    'pickup_reminder_message',
                    'csat_enabled',
                    'csat_delay_hours',
                    'csat_message',
                ]);
            });
        }
    }
};
