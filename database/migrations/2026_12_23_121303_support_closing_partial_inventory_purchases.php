<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inventory_purchases', function (Blueprint $table) {
            $table->foreignId('remainder_closed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('remainder_closed_at')->nullable();
            $table->string('remainder_close_reason', 500)->nullable();
            $table->bigInteger('closed_received_cents')->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('inventory_purchases')->whereNotNull('remainder_closed_at')->exists()) {
            throw new RuntimeException('Preserve os encerramentos de compras parciais antes de reverter esta migração.');
        }
        Schema::table('inventory_purchases', function (Blueprint $table) {
            $table->dropConstrainedForeignId('remainder_closed_by');
            $table->dropColumn(['remainder_closed_at', 'remainder_close_reason', 'closed_received_cents']);
        });
    }
};
