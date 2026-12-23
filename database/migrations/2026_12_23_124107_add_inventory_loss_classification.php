<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inventory_movements', function (Blueprint $table) {
            $table->string('loss_type', 20)->nullable();
            $table->index(['store_id', 'created_at'], 'inventory_movements_store_period');
        });
    }

    public function down(): void
    {
        if (DB::table('inventory_movements')->whereNotNull('loss_type')->exists()) {
            throw new RuntimeException('Preserve o histórico de perdas antes de reverter esta migração.');
        }
        Schema::table('inventory_movements', function (Blueprint $table) {
            $table->dropIndex('inventory_movements_store_period');
            $table->dropColumn('loss_type');
        });
    }
};
