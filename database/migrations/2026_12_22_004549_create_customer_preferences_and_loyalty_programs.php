<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_contact_preferences', function (Blueprint $table) {
            $table->foreignId('store_id')->constrained();
            $table->string('customer_key', 40);
            $table->string('whatsapp', 15);
            $table->string('phone', 15);
            $table->timestamps();
            $table->primary(['store_id', 'customer_key']);
        });
        Schema::create('customer_loyalty_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained();
            $table->unsignedInteger('cents_per_point');
            $table->unsignedSmallInteger('valid_days');
            $table->timestamp('starts_at');
            $table->timestamp('ends_at')->nullable();
            $table->index(['store_id', 'starts_at']);
        });
        Schema::create('customer_loyalty_credits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('rule_id')->constrained('customer_loyalty_rules');
            $table->foreignId('store_id')->constrained();
            $table->foreignId('order_id')->unique()->constrained();
            $table->string('customer_key', 40);
            $table->unsignedInteger('points');
            $table->timestamp('earned_at');
            $table->timestamp('expires_at');
            $table->index(['store_id', 'customer_key', 'earned_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_loyalty_credits');
        Schema::dropIfExists('customer_loyalty_rules');
        Schema::dropIfExists('customer_contact_preferences');
    }
};
