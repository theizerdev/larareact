<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('crm_contacts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('empresa_id')->index();
            $table->unsignedBigInteger('sucursal_id')->nullable()->index();
            $table->string('phone', 32);
            $table->string('name')->nullable();
            $table->string('email')->nullable();
            $table->json('custom_fields')->nullable();
            $table->text('notes')->nullable();
            $table->string('external_ref', 120)->nullable()->index();
            $table->timestamp('last_interaction_at')->nullable();
            $table->timestamps();

            $table->unique(['empresa_id', 'phone']);
        });

        Schema::create('crm_conversations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('empresa_id')->index();
            $table->unsignedBigInteger('sucursal_id')->nullable()->index();
            $table->string('instance_name', 100)->nullable();
            $table->string('channel', 32)->default('whatsapp');
            $table->foreignId('contact_id')->constrained('crm_contacts')->cascadeOnDelete();
            $table->unsignedBigInteger('assigned_user_id')->nullable()->index();
            $table->string('status', 20)->default('open');
            $table->unsignedInteger('unread_count')->default(0);
            $table->string('last_message_preview', 500)->nullable();
            $table->timestamp('last_message_at')->nullable()->index();
            $table->timestamps();

            $table->index(['empresa_id', 'status', 'last_message_at'], 'crm_conv_empresa_status_last_idx');
            $table->index(['empresa_id', 'contact_id', 'channel'], 'crm_conv_empresa_contact_chan_idx');
        });

        Schema::create('crm_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_id')->constrained('crm_conversations')->cascadeOnDelete();
            $table->unsignedBigInteger('whatsapp_message_id')->nullable()->index();
            $table->string('external_message_id', 160)->nullable()->index();
            $table->string('direction', 20);
            $table->unsignedBigInteger('sender_user_id')->nullable();
            $table->string('message_type', 24)->default('text');
            $table->longText('body')->nullable();
            $table->string('media_path', 500)->nullable();
            $table->string('media_mime', 120)->nullable();
            $table->string('media_filename', 255)->nullable();
            $table->string('status', 24)->default('sent');
            $table->json('metadata')->nullable();
            $table->timestamps();
        });

        Schema::create('crm_tags', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('empresa_id')->index();
            $table->string('name', 60);
            $table->string('color', 24)->default('#3b82f6');
            $table->timestamps();

            $table->unique(['empresa_id', 'name']);
        });

        Schema::create('crm_conversation_tag', function (Blueprint $table) {
            $table->foreignId('conversation_id')->constrained('crm_conversations')->cascadeOnDelete();
            $table->foreignId('tag_id')->constrained('crm_tags')->cascadeOnDelete();

            $table->primary(['conversation_id', 'tag_id']);
        });

        Schema::create('crm_quick_replies', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('empresa_id')->index();
            $table->unsignedBigInteger('sucursal_id')->nullable()->index();
            $table->string('shortcut', 60);
            $table->string('title', 120);
            $table->text('body');
            $table->timestamps();

            $table->unique(['empresa_id', 'shortcut']);
        });

        Schema::create('crm_api_keys', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('empresa_id')->index();
            $table->unsignedBigInteger('sucursal_id')->nullable()->index();
            $table->string('name', 120);
            $table->string('key_prefix', 24);
            $table->string('key_hash', 64)->unique();
            $table->json('scopes');
            $table->boolean('is_active')->default(true);
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();
        });

        Schema::create('crm_webhooks', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('empresa_id')->index();
            $table->unsignedBigInteger('sucursal_id')->nullable()->index();
            $table->string('name', 120);
            $table->string('url', 500);
            $table->string('secret', 128);
            $table->json('events');
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('failure_count')->default(0);
            $table->timestamps();
        });

        Schema::create('crm_webhook_deliveries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('webhook_id')->constrained('crm_webhooks')->cascadeOnDelete();
            $table->string('event', 64);
            $table->json('payload');
            $table->smallInteger('response_status')->nullable();
            $table->text('response_body')->nullable();
            $table->unsignedTinyInteger('attempt')->default(1);
            $table->boolean('succeeded')->default(false);
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('crm_webhook_deliveries');
        Schema::dropIfExists('crm_webhooks');
        Schema::dropIfExists('crm_api_keys');
        Schema::dropIfExists('crm_quick_replies');
        Schema::dropIfExists('crm_conversation_tag');
        Schema::dropIfExists('crm_tags');
        Schema::dropIfExists('crm_messages');
        Schema::dropIfExists('crm_conversations');
        Schema::dropIfExists('crm_contacts');
    }
};
