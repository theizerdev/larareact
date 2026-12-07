<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('crm_scheduled_messages')) {
            Schema::table('crm_scheduled_messages', function (Blueprint $table) {
                if (! Schema::hasColumn('crm_scheduled_messages', 'attempt_count')) {
                    $table->unsignedSmallInteger('attempt_count')->default(0);
                    $table->timestamp('last_attempt_at')->nullable();
                }
            });
        }

        if (Schema::hasTable('crm_followup_logs')) {
            Schema::table('crm_followup_logs', function (Blueprint $table) {
                if (! Schema::hasColumn('crm_followup_logs', 'delivery_status')) {
                    $table->string('delivery_status', 24)->default('sent');
                    $table->text('error_message')->nullable();
                    $table->unsignedSmallInteger('attempt_count')->default(0);
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('crm_followup_logs') && Schema::hasColumn('crm_followup_logs', 'delivery_status')) {
            Schema::table('crm_followup_logs', function (Blueprint $table) {
                $table->dropColumn(['delivery_status', 'error_message', 'attempt_count']);
            });
        }

        if (Schema::hasTable('crm_scheduled_messages') && Schema::hasColumn('crm_scheduled_messages', 'attempt_count')) {
            Schema::table('crm_scheduled_messages', function (Blueprint $table) {
                $table->dropColumn(['attempt_count', 'last_attempt_at']);
            });
        }
    }
};
