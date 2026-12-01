<?php

namespace App\Jobs;

use App\Models\AgentCommand;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Closes commands nobody will ever answer, so one lost command does not
 * block the host's queue forever.
 */
class ExpireAgentCommands implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $uniqueFor = 60;

    public int $tries = 1;

    public function handle(): void
    {
        $pendingFor = config()->integer('monitor.commands.pending_timeout_sec');
        $runningFor = config()->integer('monitor.commands.running_timeout_sec');

        AgentCommand::query()
            ->where('status', AgentCommand::STATUS_PENDING)
            ->where('created_at', '<', now()->subSeconds($pendingFor))
            ->get()
            ->each(fn (AgentCommand $command) => $command->finish(
                AgentCommand::STATUS_FAILED,
                "The agent did not pick the command up within {$pendingFor} seconds. Is it running, and are updates enabled on that host?\n",
            ));

        AgentCommand::query()
            ->where('status', AgentCommand::STATUS_RUNNING)
            ->where('claimed_at', '<', now()->subSeconds($runningFor))
            ->get()
            ->each(fn (AgentCommand $command) => $command->finish(
                AgentCommand::STATUS_FAILED,
                "The agent took the command and never reported a result within {$runningFor} seconds. Check the container and the agent's log on the host.\n",
            ));
    }
}
