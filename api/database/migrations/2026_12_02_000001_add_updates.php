<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('host_states', function (Blueprint $table) {
            // [{"name": "curl", "current": "8.1-1", "new": "8.1-2"}, ...]; null with pending_updates.
            $table->jsonb('packages')->nullable();
            // The agent on this host accepts update commands. Off unless the
            // operator turned it on there: the API cannot grant it to itself.
            $table->boolean('updates_enabled')->default(false);
        });

        Schema::table('containers', function (Blueprint $table) {
            // OCI labels of the running image; null when the publisher set none.
            $table->string('image_version')->nullable();
            $table->string('image_source', 512)->nullable();
            // The agent's own verdict: it would update this container / it
            // kept the image an earlier update replaced.
            $table->boolean('updatable')->default(false);
            $table->boolean('rollback_available')->default(false);
        });

        Schema::table('image_checks', function (Blueprint $table) {
            // Labels of the image the registry serves now, and the digest they
            // were read for, so they are fetched once per new image.
            $table->string('remote_version')->nullable();
            $table->string('remote_source', 512)->nullable();
            $table->string('labels_digest', 128)->nullable();
        });

        // A request to an agent. The agent asks for work; nothing is pushed
        // to it, so it needs no open port.
        Schema::create('agent_commands', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('host_id')->constrained()->cascadeOnDelete();
            // The container as it was when the command was issued. An update
            // replaces it with a new one, so the row may outlive it.
            $table->foreignId('container_id')->nullable()->constrained()->nullOnDelete();
            $table->string('docker_id', 64);
            $table->string('container_name');
            $table->string('project')->nullable();
            $table->string('service')->nullable();
            $table->string('image', 512);
            $table->string('from_version')->nullable();
            $table->string('to_version')->nullable();
            $table->string('type', 16);   // update | rollback
            $table->string('status', 16); // pending | running | succeeded | failed
            $table->text('output')->nullable();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('created_at');
            $table->timestampTz('claimed_at')->nullable();
            $table->timestampTz('finished_at')->nullable();

            $table->index(['host_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_commands');
        Schema::table('image_checks', fn (Blueprint $table) => $table->dropColumn(['remote_version', 'remote_source', 'labels_digest']));
        Schema::table('containers', fn (Blueprint $table) => $table->dropColumn(['image_version', 'image_source', 'updatable', 'rollback_available']));
        Schema::table('host_states', fn (Blueprint $table) => $table->dropColumn(['packages', 'updates_enabled']));
    }
};
