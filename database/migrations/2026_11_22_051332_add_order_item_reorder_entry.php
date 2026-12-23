<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('order_items', function (Blueprint $table): void {
            $table->json('reorder_entry')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::table('order_items')->whereNotNull('reorder_entry')->exists()) {
            throw new RuntimeException('Há escolhas de pedidos preservadas para repetição. Preserve esta migração.');
        }
        Schema::table('order_items', function (Blueprint $table): void {
            $table->dropColumn('reorder_entry');
        });
    }
};
