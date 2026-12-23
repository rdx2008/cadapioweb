<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_loyalty_rules', function (Blueprint $table) {
            $table->unsignedInteger('redeem_cents_per_point')->default(0);
        });
        Schema::create('customer_loyalty_redemptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained();
            $table->string('customer_key', 40);
            $table->string('code_hash', 64)->unique();
            $table->unsignedInteger('points');
            $table->unsignedInteger('discount_cents');
            $table->foreignId('order_id')->nullable()->unique()->constrained();
            $table->timestamp('expires_at');
            $table->timestamp('created_at');
            $table->index(['store_id', 'customer_key']);
        });
        Schema::create('customer_loyalty_allocations', function (Blueprint $table) {
            $table->foreignId('credit_id')->constrained('customer_loyalty_credits');
            $table->foreignId('redemption_id')->constrained('customer_loyalty_redemptions');
            $table->unsignedInteger('points');
            $table->primary(['credit_id', 'redemption_id'], 'loyalty_allocations_primary');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_loyalty_allocations');
        Schema::dropIfExists('customer_loyalty_redemptions');
        Schema::table('customer_loyalty_rules', function (Blueprint $table) {
            $table->dropColumn('redeem_cents_per_point');
        });
    }
};
