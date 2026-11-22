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
        Schema::table('stores', function (Blueprint $table): void {
            $table->boolean('cash_blind_closing')->default(false);
            $table->unsignedInteger('cash_policy_revision')->default(0);
        });
        Schema::table('cash_sessions', function (Blueprint $table): void {
            $table->boolean('blind_closing')->default(false);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::table('cash_sessions')->where('blind_closing', true)->exists() || DB::table('stores')->where('cash_blind_closing', true)->exists()) {
            throw new RuntimeException('Há configuração ou turnos com fechamento cego. Preserve o histórico desta migração.');
        }
        Schema::table('cash_sessions', function (Blueprint $table): void {
            $table->dropColumn('blind_closing');
        });
        Schema::table('stores', function (Blueprint $table): void {
            $table->dropColumn(['cash_blind_closing', 'cash_policy_revision']);
        });
    }
};
