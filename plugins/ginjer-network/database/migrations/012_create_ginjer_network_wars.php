<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // one row per time war mode was on: what it used and how the shards did meanwhile
        Schema::create('ginjer_network_wars', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('network_id')->index();
            $table->timestamp('started_at');
            $table->timestamp('ended_at')->nullable();
            $table->text('settings')->nullable(); // the war settings used (JSON)
            $table->text('stats')->nullable();    // the numbers once it ended (JSON)
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ginjer_network_wars');
    }
};
