<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inventory_purchase_lines', function (Blueprint $table): void {
            $table->string('purchase_unit', 30)->nullable();
            $table->unsignedBigInteger('purchase_quantity')->nullable();
            $table->unsignedBigInteger('stock_per_purchase_unit')->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('inventory_purchase_lines')->whereNotNull('purchase_unit')->exists()) {
            throw new RuntimeException('Há compras com conversão de unidade. A reversão perderia a unidade original e a referência do preço.');
        }

        Schema::table('inventory_purchase_lines', function (Blueprint $table): void {
            $table->dropColumn(['purchase_unit', 'purchase_quantity', 'stock_per_purchase_unit']);
        });
    }
};
