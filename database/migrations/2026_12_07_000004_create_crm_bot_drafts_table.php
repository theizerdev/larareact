<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('crm_bot_drafts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('empresa_id')->index();
            $table->unsignedBigInteger('sucursal_id')->nullable()->index();
            $table->foreignId('contact_id')->constrained('crm_contacts')->cascadeOnDelete();
            $table->foreignId('conversation_id')->constrained('crm_conversations')->cascadeOnDelete();
            $table->string('type', 20)->index();
            $table->string('status', 20)->default('draft')->index();
            $table->json('payload');
            $table->unsignedBigInteger('status_changed_by')->nullable();
            $table->unsignedBigInteger('converted_record_id')->nullable();
            $table->timestamps();

            $table->index(['empresa_id', 'contact_id', 'status'], 'crm_bot_drafts_contact_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('crm_bot_drafts');
    }
};
