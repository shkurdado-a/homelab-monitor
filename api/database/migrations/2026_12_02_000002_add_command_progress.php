<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agent_commands', function (Blueprint $table) {
            // What the agent is doing right now, in its own words, and when
            // it last said so: a long download and a dead agent both look
            // like "running" otherwise.
            $table->string('step')->nullable();
            $table->timestampTz('progress_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('agent_commands', function (Blueprint $table) {
            $table->dropColumn(['step', 'progress_at']);
        });
    }
};
