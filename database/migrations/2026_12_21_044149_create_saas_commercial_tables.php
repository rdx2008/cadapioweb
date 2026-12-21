<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('saas_plans', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            $table->string('code', 60)->unique();
            $table->unsignedBigInteger('price_cents');
            $table->unsignedSmallInteger('trial_days')->default(0);
            $table->unsignedSmallInteger('grace_days')->default(0);
            $table->unsignedInteger('max_stores')->nullable();
            $table->unsignedInteger('max_users')->nullable();
            $table->boolean('enabled')->default(true);
            $table->timestamps();
        });
        Schema::create('saas_subscriptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->unique()->constrained('tenants');
            $table->foreignId('plan_id')->constrained('saas_plans');
            $table->string('status', 20);
            $table->unsignedBigInteger('price_cents');
            $table->timestamp('starts_at');
            $table->timestamp('period_ends_at');
            $table->timestamp('grace_ends_at');
            $table->timestamps();
        });
        Schema::create('saas_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('subscription_id')->constrained('saas_subscriptions');
            $table->foreignId('tenant_id')->constrained('tenants');
            $table->uuid('request_key')->unique();
            $table->unsignedBigInteger('amount_cents');
            $table->string('method', 30);
            $table->string('reference', 160)->nullable();
            $table->timestamp('period_starts_at');
            $table->timestamp('period_ends_at');
            $table->timestamp('paid_at');
            $table->timestamps();
            $table->index(['tenant_id', 'paid_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('saas_payments');
        Schema::dropIfExists('saas_subscriptions');
        Schema::dropIfExists('saas_plans');
    }
};
