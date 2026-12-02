<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('whatsapp_conversations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained();
            $table->foreignId('store_id')->constrained();
            $table->foreignId('connection_id')->constrained('whatsapp_connections');
            $table->string('phone', 15);
            $table->string('contact_name', 120)->nullable();
            $table->string('status', 10)->default('new');
            $table->foreignId('assigned_user_id')->nullable()->constrained('users');
            $table->unsignedInteger('unread_count')->default(0);
            $table->string('last_preview', 160)->nullable();
            $table->timestamp('last_message_at')->nullable();
            $table->timestamp('last_inbound_at')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
            $table->unique(['connection_id', 'phone']);
            $table->index(['tenant_id', 'status', 'last_message_at']);
        });
        Schema::create('whatsapp_conversation_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_id')->constrained('whatsapp_conversations')->cascadeOnDelete();
            $table->string('direction', 6);
            $table->text('body');
            $table->string('message_type', 16)->default('text');
            $table->string('external_id', 80)->nullable();
            $table->uuid('client_key')->nullable();
            $table->string('status', 10)->nullable();
            $table->string('error', 300)->nullable();
            $table->foreignId('author_user_id')->nullable()->constrained('users');
            $table->timestamps();
            $table->unique(['conversation_id', 'external_id']);
            $table->unique(['conversation_id', 'client_key']);
            $table->index(['conversation_id', 'id']);
            $table->index('external_id');
        });
        Schema::create('whatsapp_blocked_numbers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained();
            $table->string('phone', 15);
            $table->string('reason', 20)->default('customer_request');
            $table->timestamp('created_at');
            $table->unique(['tenant_id', 'phone']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('whatsapp_blocked_numbers');
        Schema::dropIfExists('whatsapp_conversation_messages');
        Schema::dropIfExists('whatsapp_conversations');
    }
};
