<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_campaign_recipients', function (Blueprint $table) {
            $table->foreignId('connection_id')->nullable()->constrained('whatsapp_connections');
            $table->string('delivery_status', 15)->nullable();
            $table->string('external_id', 190)->nullable();
            $table->string('delivery_issue', 180)->nullable();
            $table->timestamp('scheduled_at')->nullable();
            $table->timestamp('send_started_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->unique(['connection_id', 'external_id'], 'campaign_delivery_external_unique');
            $table->index(['delivery_status', 'scheduled_at'], 'campaign_delivery_queue');
        });
        Schema::create('customer_campaign_receipts', function (Blueprint $table) {
            $table->foreignId('connection_id')->constrained('whatsapp_connections');
            $table->string('external_id', 190);
            $table->string('status', 12);
            $table->timestamp('recorded_at');
            $table->primary(['connection_id', 'external_id'], 'campaign_receipt_key');
            $table->index('recorded_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_campaign_receipts');
        Schema::table('customer_campaign_recipients', function (Blueprint $table) {
            $table->dropUnique('campaign_delivery_external_unique');
            $table->dropIndex('campaign_delivery_queue');
            $table->dropConstrainedForeignId('connection_id');
            $table->dropColumn(['delivery_status', 'external_id', 'delivery_issue', 'scheduled_at', 'send_started_at', 'sent_at']);
        });
    }
};
