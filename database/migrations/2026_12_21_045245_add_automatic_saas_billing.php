<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('saas_plans', function (Blueprint $table) {
            $table->json('features')->nullable();
        });
        Schema::create('saas_billing_agreements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('subscription_id')->constrained('saas_subscriptions');
            $table->string('environment', 12);
            $table->string('checkout_id', 100);
            $table->string('remote_subscription_id', 100)->nullable();
            $table->string('status', 20);
            $table->timestamp('expires_at');
            $table->timestamps();
            $table->unique(['environment', 'checkout_id']);
            $table->unique(['environment', 'remote_subscription_id']);
            $table->index(['subscription_id', 'status']);
        });
        Schema::table('saas_payments', function (Blueprint $table) {
            $table->string('provider_payment_key', 120)->nullable()->unique();
            $table->timestamp('refunded_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('saas_payments', function (Blueprint $table) {
            $table->dropUnique(['provider_payment_key']);
            $table->dropColumn(['provider_payment_key', 'refunded_at']);
        });
        Schema::dropIfExists('saas_billing_agreements');
        Schema::table('saas_plans', function (Blueprint $table) {
            $table->dropColumn('features');
        });
    }
};
