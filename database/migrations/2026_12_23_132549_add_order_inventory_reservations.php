<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stores', function (Blueprint $table): void {
            $table->boolean('inventory_reserve')->default(false);
        });
        Schema::create('order_inventory_reservations', function (Blueprint $table): void {
            $table->foreignId('order_id')->constrained()->restrictOnDelete();
            $table->foreignId('item_id')->constrained('inventory_items')->restrictOnDelete();
            $table->unsignedBigInteger('quantity');
            $table->primary(['order_id', 'item_id']);
            $table->index('item_id');
        });
    }

    public function down(): void
    {
        if (DB::table('order_inventory_reservations')->exists()) {
            throw new RuntimeException('Preserve o histórico de reservas antes de reverter esta migração.');
        }

        Schema::dropIfExists('order_inventory_reservations');
        Schema::table('stores', function (Blueprint $table): void {
            $table->dropColumn('inventory_reserve');
        });
    }
};
