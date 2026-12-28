<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('center_faqs', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('center_id');
            $table->string('locale', 35);
            $table->string('category', 80)->nullable();
            $table->string('question', 500);
            $table->longText('answer');
            $table->json('keywords')->nullable();
            $table->string('status', 20)->default('draft');
            $table->timestamp('published_at')->nullable();
            $table->unsignedBigInteger('created_by_user_id')->nullable();
            $table->unsignedBigInteger('updated_by_user_id')->nullable();
            $table->timestamps();

            $table->unique(['center_id', 'id'], 'center_faqs_center_id_unique');
            $table->index(['center_id', 'status', 'locale', 'published_at'], 'center_faqs_public_lookup_idx');
            $table->foreign('center_id', 'center_faqs_center_fk')
                ->references('id')->on('centers')->restrictOnDelete();
            $table->foreign(['center_id', 'created_by_user_id'], 'center_faqs_creator_fk')
                ->references(['center_id', 'user_id'])->on('center_user')->restrictOnDelete();
            $table->foreign(['center_id', 'updated_by_user_id'], 'center_faqs_updater_fk')
                ->references(['center_id', 'user_id'])->on('center_user')->restrictOnDelete();
        });

        Schema::create('center_whatsapp_channels', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('center_id');
            $table->string('waba_id', 64);
            $table->string('phone_number_id', 64)->unique();
            $table->string('display_phone_number', 40)->nullable();
            $table->text('access_token');
            $table->string('status', 20)->default('pending');
            $table->timestamp('registered_at')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->timestamp('subscribed_at')->nullable();
            $table->string('subscribed_app_id', 64)->nullable();
            $table->timestamp('webhook_setup_confirmed_at')->nullable();
            $table->timestamps();

            $table->unique('center_id', 'center_whatsapp_channels_center_unique');
            $table->foreign('center_id', 'center_whatsapp_channels_center_fk')
                ->references('id')->on('centers')->restrictOnDelete();
        });

        Schema::create('assistant_conversations', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('center_id');
            $table->string('channel', 20);
            $table->uuid('public_id')->nullable()->unique();
            $table->char('external_user_hash', 64)->nullable();
            $table->text('external_user_id')->nullable();
            $table->string('locale', 35)->nullable();
            $table->string('status', 24)->default('bot');
            $table->timestamp('last_user_message_at')->nullable();
            $table->timestamp('service_window_expires_at')->nullable();
            $table->timestamp('last_activity_at')->nullable();
            $table->timestamps();

            $table->unique(['center_id', 'id'], 'assistant_conversations_center_id_unique');
            $table->unique(['center_id', 'channel', 'external_user_hash'], 'assistant_conversations_external_user_unique');
            $table->index(['center_id', 'channel', 'status', 'last_activity_at'], 'assistant_conversations_status_idx');
            $table->index(['service_window_expires_at'], 'assistant_conversations_window_idx');
            $table->foreign('center_id', 'assistant_conversations_center_fk')
                ->references('id')->on('centers')->restrictOnDelete();
        });

        Schema::create('assistant_messages', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('center_id');
            $table->unsignedBigInteger('conversation_id');
            $table->unsignedBigInteger('reply_to_message_id')->nullable()->unique();
            $table->string('direction', 12);
            $table->string('message_type', 24)->default('text');
            $table->longText('text')->nullable();
            $table->string('provider_message_id', 191)->nullable()->unique();
            $table->string('status', 24)->default('received');
            $table->string('processing_status', 24)->default('pending');
            $table->json('metadata')->nullable();
            $table->string('failure_code', 80)->nullable();
            $table->text('failure_reason')->nullable();
            $table->timestamp('processing_started_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('read_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->timestamps();

            $table->unique(['center_id', 'id'], 'assistant_messages_center_id_unique');
            $table->index(['center_id', 'conversation_id', 'created_at'], 'assistant_messages_conversation_idx');
            $table->index(['center_id', 'processing_status', 'created_at'], 'assistant_messages_processing_idx');
            $table->foreign('center_id', 'assistant_messages_center_fk')
                ->references('id')->on('centers')->restrictOnDelete();
            $table->foreign(['center_id', 'conversation_id'], 'assistant_messages_conversation_fk')
                ->references(['center_id', 'id'])->on('assistant_conversations')->cascadeOnDelete();
            $table->foreign(['center_id', 'reply_to_message_id'], 'assistant_messages_reply_fk')
                ->references(['center_id', 'id'])->on('assistant_messages')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('assistant_messages');
        Schema::dropIfExists('assistant_conversations');
        Schema::dropIfExists('center_whatsapp_channels');
        Schema::dropIfExists('center_faqs');
    }
};
