<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inventory_transfers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained();
            $table->foreignId('source_store_id')->constrained('stores')->restrictOnDelete();
            $table->foreignId('destination_store_id')->constrained('stores')->restrictOnDelete();
            $table->string('source_store_name', 120);
            $table->string('destination_store_name', 120);
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('reason', 500);
            $table->uuid('request_key')->unique();
            $table->string('request_hash', 64);
            $table->timestamp('created_at');
            $table->index(['tenant_id', 'id']);
        });
        Schema::create('inventory_transfer_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('transfer_id')->constrained('inventory_transfers')->restrictOnDelete();
            $table->foreignId('out_movement_id')->unique()->constrained('inventory_movements')->restrictOnDelete();
            $table->foreignId('in_movement_id')->unique()->constrained('inventory_movements')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (DB::table('inventory_transfers')->exists()) {
            throw new RuntimeException('Preserve o histórico de transferências antes de reverter esta migração.');
        }
        Schema::dropIfExists('inventory_transfer_lines');
        Schema::dropIfExists('inventory_transfers');
    }
};
