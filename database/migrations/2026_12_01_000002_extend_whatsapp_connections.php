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
        Schema::table('whatsapp_connections', function (Blueprint $table) {
            $table->string('connected_phone', 20)->nullable();
            $table->string('profile_name', 120)->nullable();
            $table->timestamp('connected_at')->nullable();
            $table->timestamp('disconnected_at')->nullable();
            $table->timestamp('last_event_at')->nullable();
            $table->timestamp('last_checked_at')->nullable();
            $table->string('last_error', 300)->nullable();
        });
        Schema::create('whatsapp_connection_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('connection_id')->constrained('whatsapp_connections')->cascadeOnDelete();
            $table->string('kind', 24);
            $table->string('message', 300)->nullable();
            $table->timestamp('created_at');
            $table->index(['connection_id', 'id']);
        });
        DB::table('whatsapp_connections')->where('status', 'close')->update(['status' => 'disconnected']);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('whatsapp_connection_events');
        Schema::table('whatsapp_connections', fn (Blueprint $table) => $table->dropColumn(['connected_phone', 'profile_name', 'connected_at', 'disconnected_at', 'last_event_at', 'last_checked_at', 'last_error']));
    }
};
