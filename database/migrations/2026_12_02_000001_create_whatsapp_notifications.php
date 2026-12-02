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
        Schema::table('orders', function (Blueprint $table) {
            $table->boolean('whatsapp_opt_in')->default(false);
            $table->timestamp('whatsapp_opt_in_at')->nullable();
        });
        Schema::table('whatsapp_connections', function (Blueprint $table) {
            $table->boolean('notifications_enabled')->default(false);
        });
        Schema::create('whatsapp_notification_templates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained();
            $table->foreignId('store_id')->constrained();
            $table->string('event', 24);
            $table->boolean('enabled')->default(true);
            $table->text('body');
            $table->timestamps();
            $table->unique(['store_id', 'event']);
        });
        Schema::create('whatsapp_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained();
            $table->foreignId('store_id')->constrained();
            $table->foreignId('connection_id')->constrained('whatsapp_connections');
            $table->foreignId('order_id')->nullable()->constrained();
            $table->string('event', 24);
            $table->string('dedupe_key', 80)->unique();
            $table->string('to_phone', 15);
            $table->text('body');
            $table->string('status', 12)->default('queued');
            $table->string('external_id', 80)->nullable()->index();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('next_attempt_at')->nullable();
            $table->string('error', 300)->nullable();
            $table->timestamp('claimed_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'next_attempt_at']);
            $table->index(['tenant_id', 'store_id', 'id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('whatsapp_messages');
        Schema::dropIfExists('whatsapp_notification_templates');
        Schema::table('whatsapp_connections', fn (Blueprint $table) => $table->dropColumn('notifications_enabled'));
        Schema::table('orders', fn (Blueprint $table) => $table->dropColumn(['whatsapp_opt_in', 'whatsapp_opt_in_at']));
    }
};
