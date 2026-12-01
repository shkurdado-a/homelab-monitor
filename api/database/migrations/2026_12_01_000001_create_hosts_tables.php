<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hosts', function (Blueprint $table) {
            $table->id();
            // The name is the host's identity in ClickHouse too, so it never changes.
            $table->string('name')->unique();
            // sha256 of the agent token; the token itself is shown once and never stored.
            $table->char('token_hash', 64)->unique();
            $table->string('os')->nullable();
            // Server time of the last accepted report, never the agent's clock.
            $table->timestampTz('last_seen_at')->nullable()->index();
            $table->timestampsTz();
        });

        // Current state only: one row per host, overwritten by every report.
        // History lives in ClickHouse.
        Schema::create('host_states', function (Blueprint $table) {
            $table->foreignId('host_id')->primary()->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('uptime_sec');
            $table->jsonb('load');
            $table->float('cpu_pct')->nullable();
            $table->float('mem_pct')->nullable();
            $table->float('cpu_temp_c')->nullable();
            // [{"mount": "/", "used_pct": 72.0}, ...]
            $table->jsonb('disks');
            // null: the host has no apt, i.e. unknown rather than zero.
            $table->unsignedInteger('pending_updates')->nullable();
            $table->boolean('reboot_required')->default(false);
            $table->timestampTz('collected_at');
            $table->timestampTz('updated_at');
        });

        Schema::create('containers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('host_id')->constrained()->cascadeOnDelete();
            $table->string('docker_id', 64);
            $table->string('name');
            // null: not part of a compose project ("Standalone" on the dashboard).
            $table->string('project')->nullable();
            $table->string('service')->nullable();
            $table->string('image', 512);
            $table->string('image_digest', 128)->nullable();
            // Docker's status, or "removed" once the container is missing from a report.
            $table->string('status', 32);
            $table->unsignedInteger('restarts')->default(0);
            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('finished_at')->nullable();
            // Only for a stopped container: 0 is a finished job, anything else a crash.
            $table->integer('exit_code')->nullable();
            $table->float('cpu_pct')->nullable();
            $table->float('mem_mb')->nullable();
            $table->timestampTz('last_seen_at');
            $table->timestampTz('removed_at')->nullable();
            $table->timestampsTz();

            $table->unique(['host_id', 'docker_id']);
            $table->index('image');
        });

        // What the registry says about an image reference. Whether a given
        // container is outdated is derived by comparing its own image_digest
        // with remote_digest: the same image can be at different versions on
        // different hosts.
        Schema::create('image_checks', function (Blueprint $table) {
            $table->string('image', 512)->primary();
            $table->string('remote_digest', 128)->nullable();
            $table->timestampTz('checked_at');
            // Set when the registry could not be queried: "unknown", not "up to date".
            $table->text('error')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('image_checks');
        Schema::dropIfExists('containers');
        Schema::dropIfExists('host_states');
        Schema::dropIfExists('hosts');
    }
};
