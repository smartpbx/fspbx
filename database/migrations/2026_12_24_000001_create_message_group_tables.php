<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Additive only: legacy 1:1 rows in `messages` are not touched.
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('message_group_conversations')) {
            Schema::create('message_group_conversations', function (Blueprint $table) {
                $table->uuid('conversation_uuid')->primary();
                $table->uuid('domain_uuid');
                $table->string('local_number', 20);
                $table->string('label', 100)->nullable();
                $table->string('participant_hash', 64);
                $table->uuid('created_by')->nullable();
                $table->string('consent_basis', 500);
                $table->uuid('consent_attested_by')->nullable();
                $table->timestamp('consent_attested_at')->nullable();
                $table->timestamp('last_message_at')->nullable();
                $table->timestamps();
                $table->unique(['domain_uuid', 'local_number', 'participant_hash'], 'message_group_set_unique');
            });
        }

        if (! Schema::hasTable('message_group_participants')) {
            Schema::create('message_group_participants', function (Blueprint $table) {
                $table->id();
                $table->uuid('conversation_uuid');
                $table->string('phone_number', 20);
                $table->unique(['conversation_uuid', 'phone_number'], 'message_group_participant_unique');
            });
        }

        if (! Schema::hasTable('message_group_messages')) {
            Schema::create('message_group_messages', function (Blueprint $table) {
                $table->id();
                $table->uuid('conversation_uuid')->index();
                $table->string('direction', 3);
                $table->string('sender_number', 20);
                $table->uuid('sent_by')->nullable();
                $table->text('message')->nullable();
                $table->unsignedSmallInteger('media_count')->default(0);
                // pending, accepted, failed, unconfirmed, received
                $table->string('status', 20);
                $table->string('request_key', 64)->nullable();
                $table->uuid('provider_key')->nullable();
                $table->string('provider_message_id', 64)->nullable()->unique();
                $table->timestamps();
                $table->unique(['conversation_uuid', 'request_key'], 'message_group_request_unique');
            });
        }

        if (! Schema::hasTable('message_group_deliveries')) {
            Schema::create('message_group_deliveries', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('message_id');
                $table->string('phone_number', 20);
                // pending, sent, delivered, failed, unknown
                $table->string('status', 20);
                $table->string('error_code', 32)->nullable();
                $table->timestamps();
                $table->unique(['message_id', 'phone_number'], 'message_group_delivery_unique');
            });
        }

        if (! Schema::hasTable('message_group_reads')) {
            Schema::create('message_group_reads', function (Blueprint $table) {
                $table->id();
                $table->uuid('conversation_uuid');
                $table->uuid('user_uuid');
                $table->unsignedBigInteger('last_read_id')->default(0);
                $table->unique(['conversation_uuid', 'user_uuid'], 'message_group_read_unique');
            });
        }

        if (! Schema::hasTable('message_group_suppressions')) {
            Schema::create('message_group_suppressions', function (Blueprint $table) {
                $table->id();
                $table->uuid('domain_uuid');
                $table->string('phone_number', 20);
                $table->boolean('opted_out');
                $table->timestamp('changed_at');
                $table->unique(['domain_uuid', 'phone_number'], 'message_group_suppression_unique');
            });
        }

        // Inbound group messages whose participant set matches no conversation.
        if (! Schema::hasTable('message_group_unmatched')) {
            Schema::create('message_group_unmatched', function (Blueprint $table) {
                $table->id();
                $table->uuid('domain_uuid');
                $table->string('local_number', 20);
                $table->string('sender_number', 20);
                $table->text('participants');
                $table->text('message')->nullable();
                $table->unsignedSmallInteger('media_count')->default(0);
                $table->string('provider_message_id', 64)->unique();
                $table->timestamp('created_at');
            });
        }
    }

    public function down(): void
    {
        foreach ([
            'unmatched', 'suppressions', 'reads', 'deliveries', 'messages', 'participants', 'conversations',
        ] as $table) {
            Schema::dropIfExists('message_group_' . $table);
        }
    }
};
