<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_campaigns', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained();
            $table->string('name', 100);
            $table->string('segment', 20);
            $table->string('message', 500);
            $table->string('status', 15)->default('draft');
            $table->timestamps();
            $table->index(['store_id', 'id']);
        });
        Schema::create('customer_campaign_recipients', function (Blueprint $table) {
            $table->id();
            $table->foreignId('campaign_id')->constrained('customer_campaigns');
            $table->string('customer_key', 40);
            $table->string('phone', 15);
            $table->uuid('token')->unique();
            $table->timestamp('opened_at')->nullable();
            $table->unique(['campaign_id', 'customer_key'], 'campaign_recipient_unique');
        });
        Schema::table('orders', function (Blueprint $table) {
            $table->foreignId('campaign_recipient_id')->nullable()->constrained('customer_campaign_recipients');
            $table->index('campaign_recipient_id');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex(['campaign_recipient_id']);
            $table->dropConstrainedForeignId('campaign_recipient_id');
        });
        Schema::dropIfExists('customer_campaign_recipients');
        Schema::dropIfExists('customer_campaigns');
    }
};
