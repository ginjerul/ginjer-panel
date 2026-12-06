<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ginjer_networks', function (Blueprint $table) {
            $table->boolean('war_mode')->default(false);
            $table->timestamp('war_started_at')->nullable();
            $table->text('war_settings')->nullable();  // what war mode changes (JSON)
            $table->text('war_saved')->nullable();     // what those settings were before, per server (JSON), to put back
            $table->timestamp('war_start_at')->nullable(); // planned start
            $table->timestamp('war_end_at')->nullable();   // planned end
        });
    }

    public function down(): void
    {
        Schema::table('ginjer_networks', function (Blueprint $table) {
            $table->dropColumn(['war_mode', 'war_started_at', 'war_settings', 'war_saved', 'war_start_at', 'war_end_at']);
        });
    }
};
