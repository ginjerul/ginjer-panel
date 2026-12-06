<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ginjer_networks', function (Blueprint $table) {
            $table->boolean('metrics_enabled')->default(false);
            $table->string('metrics_token', 64)->nullable()->unique(); // for Prometheus; not the status page's token
            $table->timestamp('world_refreshed_at')->nullable();       // when the shards' copies of each other's land were last refreshed
            $table->boolean('join_feed')->default(false);              // join and leave messages in Discord
        });

        // "when this happens, do that": commands, Discord messages, spark profiles
        Schema::create('ginjer_network_triggers', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('network_id')->index();
            $table->string('name');
            $table->string('event');                         // shard.down, shard.lag, backup.failed, ...
            $table->string('action');                        // command, discord, profile
            $table->text('payload')->nullable();             // command lines or the Discord message
            $table->string('targets')->default('shard');     // for commands: shard (the one it's about), shards, proxy, all
            $table->unsignedInteger('cooldown_minutes')->default(10);
            $table->boolean('enabled')->default(true);
            $table->timestamp('last_fired_at')->nullable();
            $table->unsignedInteger('fired_in_hour')->default(0);
            $table->timestamp('hour_started_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ginjer_network_triggers');
        Schema::table('ginjer_networks', function (Blueprint $table) {
            $table->dropUnique(['metrics_token']);
            $table->dropColumn(['metrics_enabled', 'metrics_token', 'world_refreshed_at', 'join_feed']);
        });
    }
};
