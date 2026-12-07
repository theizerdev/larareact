<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('crm_contacts', function (Blueprint $table) {
            $table->string('pipeline_stage', 24)->default('lead');
            $table->text('pipeline_lost_reason')->nullable();
            $table->timestamp('pipeline_updated_at')->nullable();
        });

        Schema::table('crm_conversations', function (Blueprint $table) {
            $table->timestamp('last_sla_warning_for')->nullable();
            $table->timestamp('last_sla_critical_for')->nullable();
        });

        Schema::create('crm_conversation_tasks', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('empresa_id')->index();
            $table->foreignId('conversation_id')->constrained('crm_conversations')->cascadeOnDelete();
            $table->unsignedBigInteger('created_by')->nullable()->index();
            $table->unsignedBigInteger('assigned_user_id')->nullable()->index();
            $table->string('title', 180);
            $table->timestamp('due_at')->nullable()->index();
            $table->string('status', 20)->default('open');
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['empresa_id', 'status', 'due_at'], 'crm_tasks_company_status_due_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('crm_conversation_tasks');

        Schema::table('crm_conversations', function (Blueprint $table) {
            $table->dropColumn(['last_sla_warning_for', 'last_sla_critical_for']);
        });

        Schema::table('crm_contacts', function (Blueprint $table) {
            $table->dropColumn(['pipeline_stage', 'pipeline_lost_reason', 'pipeline_updated_at']);
        });
    }
};
