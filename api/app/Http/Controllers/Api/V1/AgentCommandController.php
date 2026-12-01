<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Middleware\AuthenticateHost;
use App\Models\AgentCommand;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * The agent's side of commands: take work, report the outcome.
 */
class AgentCommandController extends Controller
{
    /**
     * Hands out the host's pending commands and marks them as running in the
     * same transaction, so a command is never given out twice.
     */
    public function claim(Request $request): JsonResponse
    {
        $host = AuthenticateHost::host($request);

        $commands = DB::transaction(function () use ($host) {
            $commands = AgentCommand::query()
                ->where('host_id', $host->id)
                ->where('status', AgentCommand::STATUS_PENDING)
                ->orderBy('created_at')
                ->lockForUpdate()
                ->get();

            AgentCommand::query()->whereKey($commands->modelKeys())->update([
                'status' => AgentCommand::STATUS_RUNNING,
                'claimed_at' => now(),
            ]);

            return $commands;
        });

        return response()->json(['data' => $commands->map(fn (AgentCommand $command): array => [
            'id' => $command->id,
            'type' => $command->type,
            'container_id' => $command->docker_id,
        ])->values()]);
    }

    /**
     * The step a running command has reached and its log so far. The agent
     * repeats it every few seconds, which doubles as a sign of life.
     */
    public function progress(Request $request, string $command): JsonResponse
    {
        $data = $request->validate([
            'step' => ['required', 'string', 'max:255'],
            'output' => ['present', 'nullable', 'string', 'max:65536'],
        ]);

        $model = $this->find($request, $command);
        if ($model === null) {
            return response()->json(['message' => 'Unknown command.'], Response::HTTP_NOT_FOUND);
        }

        if ($model->status === AgentCommand::STATUS_RUNNING) {
            $model->update(['step' => $data['step'], 'output' => $data['output'], 'progress_at' => now()]);
        }

        return response()->json(['status' => 'accepted']);
    }

    public function result(Request $request, string $command): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', 'in:succeeded,failed'],
            'output' => ['present', 'nullable', 'string', 'max:65536'],
        ]);

        $model = $this->find($request, $command);
        if ($model === null) {
            return response()->json(['message' => 'Unknown command.'], Response::HTTP_NOT_FOUND);
        }

        // The agent repeats the report until it gets through; a command that
        // already timed out keeps its verdict but gains the real output.
        if ($model->status === AgentCommand::STATUS_RUNNING) {
            $model->finish($data['status'], (string) $data['output']);
        }

        return response()->json(['status' => 'accepted']);
    }

    /**
     * Another host's command is "not found", not "forbidden": an agent learns
     * nothing about commands that are not its own.
     */
    private function find(Request $request, string $command): ?AgentCommand
    {
        return AgentCommand::query()->where('host_id', AuthenticateHost::host($request)->id)->find($command);
    }
}
