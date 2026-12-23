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
            $table->dropUnique(['purchase_line_id']);
            $table->index('purchase_line_id');
        });
    }

    public function down(): void
    {
        $multipleReceipts = DB::table('inventory_movements')->whereNotNull('purchase_line_id')
            ->select('purchase_line_id')->groupBy('purchase_line_id')->havingRaw('COUNT(*) > 1')->exists();
        if ($multipleReceipts || DB::table('inventory_purchases')->where('status', 'partial')->exists()) {
            throw new RuntimeException('O estoque contém recebimentos parciais. Preserve o histórico antes de reverter esta migração.');
        }
        Schema::table('inventory_movements', function (Blueprint $table) {
            $table->dropIndex(['purchase_line_id']);
            $table->unique('purchase_line_id');
        });
    }
};
