<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Transactional outbox: an event is inserted in the same transaction as
        // the state change it describes, and a separate relay publishes it to
        // RabbitMQ afterwards.
        Schema::create('outbox', function (Blueprint $table) {
            // Doubles as the event id consumers deduplicate on.
            $table->uuid('id')->primary();
            $table->string('event_type', 64);
            $table->jsonb('payload');
            $table->timestampTz('created_at');
            $table->timestampTz('published_at')->nullable();
            // Not before this moment: pushed into the future after a failed
            // publish, so a broken event backs off instead of being retried
            // in a tight loop.
            $table->timestampTz('available_at');
            $table->unsignedInteger('attempts')->default(0);
            $table->text('last_error')->nullable();
        });

        // The relay only ever asks for unpublished rows in creation order. A
        // partial index stays tiny no matter how many published rows pile up.
        DB::statement('CREATE INDEX outbox_unpublished ON outbox (available_at, created_at) WHERE published_at IS NULL');
    }

    public function down(): void
    {
        Schema::dropIfExists('outbox');
    }
};
