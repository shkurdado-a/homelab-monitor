<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\AgentCommandResource;
use App\Models\AgentCommand;
use App\Models\Container;
use App\Models\Host;
use App\Models\ImageCheck;
use App\Updates\ReleaseNotes;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * What an update would bring, and the request to carry it out.
 *
 * The API never touches a container itself. It leaves a command for the
 * agent on that host, which executes it only if its operator enabled updates
 * there and the container belongs to a compose project it is allowed to touch.
 */
class UpdateController extends Controller
{
    public function show(Container $container, ReleaseNotes $notes): JsonResponse
    {
        // An update recreates the container, and the recreated one is a new
        // row. A dialog opened on the old one should follow it.
        if ($container->status === Container::STATUS_REMOVED) {
            $container = Container::query()->present()
                ->where('host_id', $container->host_id)
                ->where('name', $container->name)
                ->first() ?? $container;
        }

        $check = ImageCheck::query()->find($container->image);
        $remoteDigest = $check?->remote_digest;
        // Labels describe one digest; after a failed lookup they may be stale.
        $remoteVersion = $check !== null && $check->labels_digest === $remoteDigest ? $check->remote_version : null;
        $updateAvailable = $remoteDigest === null || $container->image_digest === null
            ? null
            : $remoteDigest !== $container->image_digest;

        $source = $container->image_source ?? $check?->remote_source;
        $changes = $updateAvailable === true
            ? $notes->between($source, $container->image_version, $remoteVersion)
            : ['match' => 'none', 'releases' => [], 'error' => null, 'url' => null];

        return response()->json(['data' => [
            'container' => [
                'id' => $container->id,
                'host_id' => $container->host_id,
                'name' => $container->name,
                'image' => $container->image,
                'removed' => $container->status === Container::STATUS_REMOVED,
            ],
            'current' => ['version' => $container->image_version, 'digest' => $container->image_digest],
            'next' => $updateAvailable === true ? ['version' => $remoteVersion, 'digest' => $remoteDigest] : null,
            'update_available' => $updateAvailable,
            'checked_at' => $check?->checked_at->toIso8601ZuluString(),
            'check_error' => $check?->error,
            'source' => $source,
            'changes' => $changes,
            'can_update' => $this->refusal($container, AgentCommand::TYPE_UPDATE) === null,
            'can_rollback' => $this->refusal($container, AgentCommand::TYPE_ROLLBACK) === null,
            'blocked_by' => $this->refusal($container, AgentCommand::TYPE_UPDATE),
            'active_command' => $this->resource($this->activeCommand($container->host_id)),
            'last_command' => $this->resource($this->lastCommand($container)),
        ]]);
    }

    public function update(Request $request, Container $container): JsonResponse
    {
        return $this->issue($request, $container, AgentCommand::TYPE_UPDATE);
    }

    public function rollback(Request $request, Container $container): JsonResponse
    {
        return $this->issue($request, $container, AgentCommand::TYPE_ROLLBACK);
    }

    public function command(AgentCommand $command): AgentCommandResource
    {
        return new AgentCommandResource($command);
    }

    public function packages(Host $host): JsonResponse
    {
        $state = $host->state;

        return response()->json(['data' => [
            'pending_updates' => $state?->pending_updates,
            'reboot_required' => $state !== null && $state->reboot_required,
            // null: the agent on this host is too old to list them.
            'packages' => $state?->packages,
            'collected_at' => $state?->collected_at->toIso8601ZuluString(),
        ]]);
    }

    private function issue(Request $request, Container $container, string $type): JsonResponse
    {
        $reason = $this->refusal($container, $type);
        if ($reason !== null) {
            return response()->json(['message' => $reason], Response::HTTP_CONFLICT);
        }

        $command = DB::transaction(function () use ($request, $container, $type): ?AgentCommand {
            // One command per host at a time. The lock makes two clicks in
            // two tabs agree on who was first.
            Host::query()->whereKey($container->host_id)->lockForUpdate()->first();
            if ($this->activeCommand($container->host_id) !== null) {
                return null;
            }

            $check = ImageCheck::query()->find($container->image);

            return AgentCommand::query()->create([
                'host_id' => $container->host_id,
                'container_id' => $container->id,
                'docker_id' => $container->docker_id,
                'container_name' => $container->name,
                'project' => $container->project,
                'service' => $container->service,
                'image' => $container->image,
                'from_version' => $container->image_version,
                'to_version' => $type === AgentCommand::TYPE_UPDATE && $check?->labels_digest === $check?->remote_digest
                    ? $check?->remote_version
                    : null,
                'type' => $type,
                'status' => AgentCommand::STATUS_PENDING,
                'requested_by' => $request->user()?->getAuthIdentifier(),
                'created_at' => now(),
            ]);
        });

        if ($command === null) {
            return response()->json(
                ['message' => 'Another command is already running on this host. Wait for it to finish.'],
                Response::HTTP_CONFLICT,
            );
        }

        return (new AgentCommandResource($command))->response()->setStatusCode(Response::HTTP_ACCEPTED);
    }

    /** Why the command cannot be issued, or null when it can. */
    private function refusal(Container $container, string $type): ?string
    {
        if ($container->status === Container::STATUS_REMOVED) {
            return 'This container no longer exists on the host.';
        }
        if ($container->host->state?->updates_enabled !== true) {
            return 'Updates are not enabled in the agent on this host.';
        }
        if (! $container->updatable) {
            return 'The agent will not update this container: it is not a compose service in an allowed directory, or it is a one-off job that has finished.';
        }
        if ($type === AgentCommand::TYPE_ROLLBACK && ! $container->rollback_available) {
            return 'No previous version is kept for this container.';
        }

        return null;
    }

    private function activeCommand(int $hostId): ?AgentCommand
    {
        return AgentCommand::query()->where('host_id', $hostId)->active()->oldest('created_at')->first();
    }

    /** The latest finished command for the same service, across recreations. */
    private function lastCommand(Container $container): ?AgentCommand
    {
        return AgentCommand::query()
            ->where('host_id', $container->host_id)
            ->where('container_name', $container->name)
            ->whereNotNull('finished_at')
            ->latest('created_at')
            ->first();
    }

    /** @return array<string, mixed>|null */
    private function resource(?AgentCommand $command): ?array
    {
        return $command === null ? null : (new AgentCommandResource($command))->resolve();
    }
}
