<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('crm_conversations')) {
            Schema::table('crm_conversations', function (Blueprint $table) {
                if (! Schema::hasColumn('crm_conversations', 'workflow_status')) {
                    $table->string('workflow_status', 32)->default('new')->index();
                    $table->timestamp('workflow_status_entered_at')->nullable();
                    $table->text('resolution_reason')->nullable();
                    $table->timestamp('resolved_at')->nullable()->index();
                    $table->timestamp('first_customer_message_at')->nullable();
                    $table->timestamp('first_agent_response_at')->nullable();
                    $table->unsignedInteger('waiting_customer_minutes')->default(0);
                    $table->unsignedInteger('waiting_internal_minutes')->default(0);
                    $table->unsignedInteger('reopens_count')->default(0);
                    $table->timestamp('bot_handoff_at')->nullable();
                }
            });

            DB::table('crm_conversations')
                ->whereNull('workflow_status_entered_at')
                ->update(['workflow_status_entered_at' => DB::raw('created_at')]);

            DB::table('crm_conversations')
                ->where('status', 'resolved')
                ->update([
                    'workflow_status' => 'resolved',
                    'resolved_at' => DB::raw('updated_at'),
                ]);
            DB::table('crm_conversations')
                ->where('status', 'pending')
                ->update(['workflow_status' => 'waiting_customer']);
            DB::table('crm_conversations')
                ->where('status', 'open')
                ->whereNotNull('last_agent_reply_at')
                ->update(['workflow_status' => 'in_progress']);
            DB::table('crm_conversations')
                ->where('status', 'open')
                ->whereNull('last_agent_reply_at')
                ->update(['workflow_status' => 'new']);

            if (Schema::hasTable('crm_messages')) {
                DB::table('crm_conversations')->update([
                    'first_customer_message_at' => DB::table('crm_messages')
                        ->selectRaw('MIN(crm_messages.created_at)')
                        ->whereColumn('crm_messages.conversation_id', 'crm_conversations.id')
                        ->where('crm_messages.direction', 'inbound'),
                    'first_agent_response_at' => DB::table('crm_messages')
                        ->selectRaw('MIN(crm_messages.created_at)')
                        ->whereColumn('crm_messages.conversation_id', 'crm_conversations.id')
                        ->where('crm_messages.direction', 'outbound')
                        ->whereNotNull('crm_messages.sender_user_id'),
                ]);
            }
        }

        if (! Schema::hasTable('crm_conversation_events')) {
            Schema::create('crm_conversation_events', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('empresa_id')->index();
                $table->unsignedBigInteger('conversation_id')->index();
                $table->unsignedBigInteger('actor_user_id')->nullable()->index();
                $table->string('event_type', 48)->index();
                $table->string('from_status', 32)->nullable();
                $table->string('to_status', 32)->nullable();
                $table->text('reason')->nullable();
                $table->json('metadata')->nullable();
                $table->timestamp('created_at')->useCurrent();

                $table->index(['empresa_id', 'event_type', 'created_at'], 'crm_conv_events_company_type_date_idx');
                $table->index(['conversation_id', 'created_at'], 'crm_conv_events_conversation_date_idx');
            });
        }

        if (! Schema::hasTable('crm_agent_availability')) {
            Schema::create('crm_agent_availability', function (Blueprint $table) {
                $table->unsignedBigInteger('user_id')->primary();
                $table->unsignedBigInteger('empresa_id')->index();
                $table->unsignedBigInteger('sucursal_id')->nullable()->index();
                $table->string('availability', 16)->default('available');
                $table->unsignedSmallInteger('max_open_conversations')->default(10);
                $table->timestamp('updated_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('crm_agent_availability');
        Schema::dropIfExists('crm_conversation_events');

        if (Schema::hasTable('crm_conversations') && Schema::hasColumn('crm_conversations', 'workflow_status')) {
            Schema::table('crm_conversations', function (Blueprint $table) {
                $table->dropColumn([
                    'workflow_status',
                    'workflow_status_entered_at',
                    'resolution_reason',
                    'resolved_at',
                    'first_customer_message_at',
                    'first_agent_response_at',
                    'waiting_customer_minutes',
                    'waiting_internal_minutes',
                    'reopens_count',
                    'bot_handoff_at',
                ]);
            });
        }
    }
};
