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
                if (! Schema::hasColumn('crm_bot_settings', 'auto_assign_enabled')) {
                    $table->boolean('auto_assign_enabled')->default(false)->after('csat_message');
                    $table->json('auto_assign_agent_ids')->nullable()->after('auto_assign_enabled');
                    $table->unsignedBigInteger('auto_assign_last_user_id')->nullable()->after('auto_assign_agent_ids');
                    $table->unsignedSmallInteger('sla_warning_minutes')->default(10)->after('auto_assign_last_user_id');
                    $table->unsignedSmallInteger('sla_critical_minutes')->default(30)->after('sla_warning_minutes');
                }
            });
        }

        if (Schema::hasTable('crm_conversations')) {
            Schema::table('crm_conversations', function (Blueprint $table) {
                if (! Schema::hasColumn('crm_conversations', 'last_customer_message_at')) {
                    $table->timestamp('last_customer_message_at')->nullable()->index()->after('last_message_at');
                    $table->timestamp('last_agent_reply_at')->nullable()->after('last_customer_message_at');
                }
            });
        }

        if (Schema::hasTable('crm_messages')) {
            Schema::table('crm_messages', function (Blueprint $table) {
                if (! Schema::hasColumn('crm_messages', 'reply_to_message_id')) {
                    $table->unsignedBigInteger('reply_to_message_id')->nullable()->index()->after('sender_user_id');
                }
            });
        }

        if (! Schema::hasTable('crm_scheduled_messages')) {
            Schema::create('crm_scheduled_messages', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('empresa_id')->index();
                $table->unsignedBigInteger('sucursal_id')->nullable()->index();
                $table->foreignId('conversation_id')->constrained('crm_conversations')->cascadeOnDelete();
                $table->unsignedBigInteger('sender_user_id')->nullable()->index();
                $table->unsignedBigInteger('reply_to_message_id')->nullable();
                $table->text('body');
                $table->timestamp('scheduled_for')->index();
                $table->string('status', 24)->default('pending');
                $table->unsignedBigInteger('sent_message_id')->nullable();
                $table->text('error_message')->nullable();
                $table->timestamp('sent_at')->nullable();
                $table->timestamps();

                $table->index(['status', 'scheduled_for'], 'crm_scheduled_due_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('crm_scheduled_messages');

        if (Schema::hasTable('crm_messages') && Schema::hasColumn('crm_messages', 'reply_to_message_id')) {
            Schema::table('crm_messages', function (Blueprint $table) {
                $table->dropColumn('reply_to_message_id');
            });
        }

        if (Schema::hasTable('crm_conversations') && Schema::hasColumn('crm_conversations', 'last_customer_message_at')) {
            Schema::table('crm_conversations', function (Blueprint $table) {
                $table->dropColumn(['last_customer_message_at', 'last_agent_reply_at']);
            });
        }

        if (Schema::hasTable('crm_bot_settings') && Schema::hasColumn('crm_bot_settings', 'auto_assign_enabled')) {
            Schema::table('crm_bot_settings', function (Blueprint $table) {
                $table->dropColumn([
                    'auto_assign_enabled',
                    'auto_assign_agent_ids',
                    'auto_assign_last_user_id',
                    'sla_warning_minutes',
                    'sla_critical_minutes',
                ]);
            });
        }
    }
};
