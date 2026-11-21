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
        Schema::table('products', function (Blueprint $table): void {
            $table->json('sale_hours')->nullable();
            $table->unsignedInteger('sale_hours_revision')->default(0);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::table('products')->whereNotNull('sale_hours')->exists()) {
            throw new RuntimeException('Remova as restrições de horário dos produtos antes de reverter esta migração.');
        }
        Schema::table('products', function (Blueprint $table): void {
            $table->dropColumn(['sale_hours', 'sale_hours_revision']);
        });
    }
};
