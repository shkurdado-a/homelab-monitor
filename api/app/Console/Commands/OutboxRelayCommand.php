<?php

namespace App\Console\Commands;

use App\Outbox\OutboxRelay;
use Illuminate\Console\Command;
use Illuminate\Support\Sleep;
use Throwable;

class OutboxRelayCommand extends Command
{
    protected $signature = 'outbox:relay
        {--batch=100 : Rows per batch}
        {--once : Publish what is pending and exit}';

    protected $description = 'Publish outbox events to RabbitMQ (long-running worker)';

    private bool $shouldStop = false;

    public function handle(OutboxRelay $relay): int
    {
        // Graceful shutdown: the signal only raises a flag. The batch in
        // progress finishes and commits; the loop exits before the next one.
        // `docker compose stop` sends SIGTERM and waits before SIGKILL.
        $this->trap([SIGTERM, SIGINT], function (): void {
            $this->shouldStop = true;
        });

        $batch = max(1, (int) $this->option('batch'));
        $this->info('Outbox relay started.');

        while (! $this->shouldStop) {
            try {
                $result = $relay->runOnce($batch);
            } catch (Throwable $e) {
                // Typically the database is restarting. Stay alive and retry.
                report($e);
                $result = ['picked' => 0, 'failed' => 1];
            }

            if ($result['picked'] > 0) {
                $this->line(sprintf('published %d, failed %d', $result['picked'] - $result['failed'], $result['failed']));
            }

            // A full, clean batch means there is probably more: go on at once.
            if ($result['picked'] === $batch && $result['failed'] === 0) {
                continue;
            }

            if ($this->option('once')) {
                break;
            }

            // An empty table or a failing broker: do not spin.
            Sleep::for($result['failed'] > 0 ? 5 : 1)->seconds();
        }

        $this->info('Outbox relay stopped.');

        return self::SUCCESS;
    }
}
