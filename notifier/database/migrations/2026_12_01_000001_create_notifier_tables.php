<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Idempotency: one row per event that has been handled. The primary
        // key is what makes "handle each event once" true under concurrency.
        Schema::create('processed_events', function (Blueprint $table) {
            $table->uuid('event_id')->primary();
            $table->string('event_type', 64);
            $table->timestampTz('processed_at');
        });

        // Audit trail: every delivery attempt, successful or not.
        Schema::create('deliveries', function (Blueprint $table) {
            $table->id();
            $table->uuid('event_id')->index();
            $table->string('channel', 32);
            $table->string('status', 16); // sent | failed
            $table->unsignedSmallInteger('attempt');
            $table->text('error')->nullable();
            $table->timestampTz('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('deliveries');
        Schema::dropIfExists('processed_events');
    }
};
