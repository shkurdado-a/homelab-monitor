<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('alert_rules', function (Blueprint $table) {
            $table->id();
            // metric: a threshold on a metric. host_down and container_restarted
            // are built-in "system" rules: they exist as rows so that every alert
            // has a rule, and so that they can be disabled like any other.
            $table->string('kind', 32)->default('metric');
            $table->string('name');
            // null: applies to every host.
            $table->foreignId('host_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('metric', 100)->nullable();
            $table->string('operator', 2)->nullable();
            $table->double('threshold')->nullable();
            // The condition must hold for this long before the alert fires.
            $table->unsignedInteger('for_sec')->default(0);
            $table->string('severity', 16)->default('warning');
            $table->boolean('enabled')->default(true);
            $table->timestampsTz();
        });

        Schema::create('alerts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('rule_id')->constrained('alert_rules')->cascadeOnDelete();
            $table->foreignId('host_id')->constrained()->cascadeOnDelete();
            // What exactly on the host: a mount point or a container name.
            // Empty for host-wide alerts; never null, see the index below.
            $table->string('target')->default('');
            $table->string('status', 16);
            $table->double('value')->nullable();
            $table->timestampTz('started_at');
            $table->timestampTz('resolved_at')->nullable();

            $table->index(['status', 'started_at']);
        });

        // At most one firing alert per rule, host and target. This is the last
        // line of defence against two evaluators racing each other: the second
        // INSERT fails instead of producing a duplicate notification.
        // `target` is NOT NULL because PostgreSQL treats NULLs as distinct in
        // unique indexes, which would silently disable the constraint.
        DB::statement(
            "CREATE UNIQUE INDEX alerts_one_firing_per_target ON alerts (rule_id, host_id, target) WHERE status = 'firing'"
        );

        $now = now();
        DB::table('alert_rules')->insert([
            [
                'kind' => 'host_down', 'name' => 'Host is down', 'severity' => 'critical',
                'for_sec' => 0, 'enabled' => true, 'created_at' => $now, 'updated_at' => $now,
            ],
            [
                'kind' => 'container_restarted', 'name' => 'Container restarted', 'severity' => 'warning',
                'for_sec' => 0, 'enabled' => true, 'created_at' => $now, 'updated_at' => $now,
            ],
        ]);

        // Exactly one system rule of each kind.
        DB::statement(
            "CREATE UNIQUE INDEX alert_rules_one_per_system_kind ON alert_rules (kind) WHERE kind <> 'metric'"
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('alerts');
        Schema::dropIfExists('alert_rules');
    }
};
