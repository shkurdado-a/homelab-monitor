<?php

use App\Jobs\CheckImageUpdates;
use App\Jobs\ExpireAgentCommands;
use App\Models\AgentCommand;
use App\Models\Container;
use App\Models\Host;
use App\Models\HostState;
use App\Models\ImageCheck;
use App\Registry\EnvVersion;
use App\Updates\ReleaseNotes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

function sha(string $char): string
{
    return 'sha256:'.str_repeat($char, 64);
}

function hostState(Host $host, array $overrides = []): void
{
    HostState::query()->create([
        'host_id' => $host->id, 'uptime_sec' => 10, 'load' => [0, 0, 0], 'disks' => [],
        'reboot_required' => false, 'collected_at' => now(), 'updated_at' => now(),
        'updates_enabled' => true,
        ...$overrides,
    ]);
}

function release(string $tag, string $body = 'Changes', array $extra = []): array
{
    return ['tag_name' => $tag, 'name' => "Release {$tag}", 'body' => $body, 'draft' => false, 'prerelease' => false,
        'published_at' => '2026-11-20T10:00:00Z', 'html_url' => "https://github.com/acme/app/releases/tag/{$tag}", ...$extra];
}

beforeEach(function () {
    Http::preventStrayRequests();
    Cache::flush();
    flushTestRedis();

    $this->token = Host::generateToken();
    $this->host = Host::factory()->withToken($this->token)->create(['name' => 'pi']);
    hostState($this->host);
    $this->container = Container::factory()->for($this->host)->create([
        'name' => 'app', 'project' => 'app', 'service' => 'app', 'docker_id' => str_repeat('1', 64),
        'image' => 'ghcr.io/acme/app:stable', 'image_digest' => sha('a'),
        'image_version' => '1.4.0', 'image_source' => 'https://github.com/acme/app',
        'updatable' => true,
    ]);
    ImageCheck::query()->create([
        'image' => 'ghcr.io/acme/app:stable', 'remote_digest' => sha('b'), 'checked_at' => now(),
        'remote_version' => '1.6.0', 'labels_digest' => sha('b'),
    ]);
});

function asAgent(?string $token = null)
{
    return test()->withToken($token ?? test()->token);
}

describe('what an update would bring', function () {
    beforeEach(fn () => signIn());

    it('shows both versions and the releases in between', function () {
        Http::fake(['api.github.com/repos/acme/app/releases*' => Http::response([
            release('v1.7.0'),
            release('v1.6.0', 'Adds B'),
            release('v1.6.0-rc1', 'Preview', ['prerelease' => true]),
            release('v1.5.0', 'Adds A'),
            release('v1.4.0', 'Old news'),
        ])]);

        $this->getJson("/api/v1/containers/{$this->container->id}/update")
            ->assertOk()
            ->assertJsonPath('data.current.version', '1.4.0')
            ->assertJsonPath('data.next.version', '1.6.0')
            ->assertJsonPath('data.update_available', true)
            ->assertJsonPath('data.can_update', true)
            ->assertJsonPath('data.can_rollback', false)
            ->assertJsonPath('data.changes.match', 'range')
            ->assertJsonPath('data.changes.releases.*.tag', ['v1.6.0', 'v1.5.0'])
            ->assertJsonPath('data.changes.releases.0.body', 'Adds B');
    });

    it('follows a container that was recreated by an update', function () {
        Http::fake(['api.github.com/*' => Http::response([])]);
        $this->container->update(['status' => 'removed']);
        $recreated = Container::factory()->for($this->host)->create([
            'name' => 'app', 'image' => 'ghcr.io/acme/app:stable', 'image_digest' => sha('b'), 'image_version' => '1.6.0',
        ]);

        $this->getJson("/api/v1/containers/{$this->container->id}/update")
            ->assertOk()
            ->assertJsonPath('data.container.id', $recreated->id)
            ->assertJsonPath('data.container.removed', false)
            ->assertJsonPath('data.current.version', '1.6.0')
            ->assertJsonPath('data.update_available', false);
    });

    it('asks GitHub once an hour, not on every opening of the dialog', function () {
        Http::fake(['api.github.com/*' => Http::response([release('v1.6.0')])]);

        $this->getJson("/api/v1/containers/{$this->container->id}/update")->assertOk();
        $this->getJson("/api/v1/containers/{$this->container->id}/update")->assertOk();

        Http::assertSentCount(1);
    });

    it('falls back to the newest release when versions are unknown, and says so', function () {
        ImageCheck::query()->update(['remote_version' => null, 'labels_digest' => null]);
        Http::fake(['api.github.com/*' => Http::response([release('v1.7.0'), release('v1.6.0')])]);

        $this->getJson("/api/v1/containers/{$this->container->id}/update")
            ->assertOk()
            ->assertJsonPath('data.next.version', null)
            ->assertJsonPath('data.changes.match', 'latest')
            ->assertJsonPath('data.changes.releases.*.tag', ['v1.7.0']);
    });

    it('does not pair a new digest with the version read for an older one', function () {
        ImageCheck::query()->update(['remote_digest' => sha('c')]);
        Http::fake(['api.github.com/*' => Http::response([])]);

        $this->getJson("/api/v1/containers/{$this->container->id}/update")
            ->assertOk()
            ->assertJsonPath('data.next.digest', sha('c'))
            ->assertJsonPath('data.next.version', null);
    });

    it('still answers when GitHub does not', function () {
        Http::fake(['api.github.com/*' => Http::response('rate limited', 403)]);

        $this->getJson("/api/v1/containers/{$this->container->id}/update")
            ->assertOk()
            ->assertJsonPath('data.next.version', '1.6.0')
            ->assertJsonPath('data.changes.releases', [])
            ->assertJsonPath('data.changes.error', 'GitHub answered 403 for acme/app');
    });

    it('asks nobody when the image is up to date or has no GitHub source', function (array $container, array $check) {
        $this->container->update($container);
        ImageCheck::query()->sole()->update($check);

        $this->getJson("/api/v1/containers/{$this->container->id}/update")
            ->assertOk()
            ->assertJsonPath('data.changes.releases', []);

        Http::assertNothingSent();
    })->with([
        'up to date' => [[], ['remote_digest' => 'sha256:'.str_repeat('a', 64)]],
        'no source' => [['image_source' => null], []],
        'not GitHub' => [['image_source' => 'https://gitlab.com/acme/app'], []],
    ]);

    it('lists pending packages of a host', function () {
        HostState::query()->update(['pending_updates' => 1, 'packages' => [['name' => 'curl', 'current' => '8.1-1', 'new' => '8.1-2']]]);

        $this->getJson("/api/v1/hosts/{$this->host->id}/packages")
            ->assertOk()
            ->assertJsonPath('data.pending_updates', 1)
            ->assertJsonPath('data.packages.0.name', 'curl')
            ->assertJsonPath('data.packages.0.current', '8.1-1')
            ->assertJsonPath('data.packages.0.new', '8.1-2');
    });
});

describe('issuing a command', function () {
    beforeEach(fn () => signIn());

    it('leaves an update command for the agent', function () {
        $this->postJson("/api/v1/containers/{$this->container->id}/update")
            ->assertAccepted()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.type', 'update')
            ->assertJsonPath('data.from_version', '1.4.0')
            ->assertJsonPath('data.to_version', '1.6.0');

        $command = AgentCommand::query()->sole();
        expect($command->docker_id)->toBe($this->container->docker_id)
            ->and($command->requested_by)->not->toBeNull();
    });

    it('refuses what the agent would refuse anyway', function (Closure $arrange, string $message) {
        $arrange($this);

        $this->postJson("/api/v1/containers/{$this->container->id}/update")
            ->assertConflict()
            ->assertJsonPath('message', $message);

        expect(AgentCommand::query()->count())->toBe(0);
    })->with([
        'updates are off on the host' => [fn ($t) => HostState::query()->update(['updates_enabled' => false]), 'Updates are not enabled in the agent on this host.'],
        'the host never reported' => [fn ($t) => HostState::query()->delete(), 'Updates are not enabled in the agent on this host.'],
        'not an allowed compose service' => [fn ($t) => $t->container->update(['updatable' => false]), 'The agent will not update this container: it is not a compose service in an allowed directory, or it is a one-off job that has finished.'],
        'the container is gone' => [fn ($t) => $t->container->update(['status' => 'removed']), 'This container no longer exists on the host.'],
    ]);

    it('allows one command per host at a time', function () {
        $other = Container::factory()->for($this->host)->create(['updatable' => true]);
        $this->postJson("/api/v1/containers/{$this->container->id}/update")->assertAccepted();

        $this->postJson("/api/v1/containers/{$other->id}/update")
            ->assertConflict()
            ->assertJsonPath('message', 'Another command is already running on this host. Wait for it to finish.');
    });

    it('rolls back only when the agent kept the previous version', function () {
        $this->postJson("/api/v1/containers/{$this->container->id}/rollback")->assertConflict();

        $this->container->update(['rollback_available' => true]);
        $this->postJson("/api/v1/containers/{$this->container->id}/rollback")
            ->assertAccepted()
            ->assertJsonPath('data.type', 'rollback')
            ->assertJsonPath('data.to_version', null);
    });

    it('requires a login', function () {
        auth()->forgetGuards();
        $this->app['session']->flush();

        $this->postJson("/api/v1/containers/{$this->container->id}/update")->assertUnauthorized();
        expect(AgentCommand::query()->count())->toBe(0);
    });
});

describe('the agent side', function () {
    beforeEach(function () {
        $this->command = AgentCommand::query()->create([
            'host_id' => $this->host->id, 'container_id' => $this->container->id,
            'docker_id' => $this->container->docker_id, 'container_name' => 'app', 'image' => $this->container->image,
            'type' => 'update', 'status' => 'pending', 'created_at' => now(),
        ]);
    });

    it('hands a command out exactly once', function () {
        asAgent()->postJson('/api/v1/agent/commands/claim')
            ->assertOk()
            ->assertExactJson(['data' => [['id' => $this->command->id, 'type' => 'update', 'container_id' => $this->container->docker_id]]]);

        asAgent()->postJson('/api/v1/agent/commands/claim')->assertOk()->assertExactJson(['data' => []]);
        expect($this->command->refresh()->status)->toBe('running')
            ->and($this->command->claimed_at)->not->toBeNull();
    });

    it('never shows a host the commands of another', function () {
        $otherToken = Host::generateToken();
        Host::factory()->withToken($otherToken)->create();

        asAgent($otherToken)->postJson('/api/v1/agent/commands/claim')->assertOk()->assertExactJson(['data' => []]);
        asAgent($otherToken)->postJson("/api/v1/agent/commands/{$this->command->id}/result", ['status' => 'succeeded', 'output' => ''])
            ->assertNotFound();
        expect($this->command->refresh()->status)->toBe('pending');
    });

    it('requires the host token', function () {
        $this->postJson('/api/v1/agent/commands/claim')->assertUnauthorized();
        signIn();
        $this->postJson('/api/v1/agent/commands/claim')->assertUnauthorized();
    });

    it('records the outcome and shows it to the dashboard', function () {
        asAgent()->postJson('/api/v1/agent/commands/claim')->assertOk();
        asAgent()->postJson("/api/v1/agent/commands/{$this->command->id}/result", ['status' => 'failed', 'output' => "$ docker compose pull\nboom\n"])
            ->assertOk();

        signIn();
        $this->getJson("/api/v1/commands/{$this->command->id}")
            ->assertOk()
            ->assertJsonPath('data.status', 'failed')
            ->assertJsonPath('data.output', "$ docker compose pull\nboom");
    });

    it('shows the step a running command has reached', function () {
        asAgent()->postJson('/api/v1/agent/commands/claim')->assertOk();
        asAgent()->postJson("/api/v1/agent/commands/{$this->command->id}/progress", ['step' => 'Downloading the new image', 'output' => "$ docker tag\n"])
            ->assertOk();

        signIn();
        $this->getJson("/api/v1/commands/{$this->command->id}")
            ->assertOk()
            ->assertJsonPath('data.status', 'running')
            ->assertJsonPath('data.step', 'Downloading the new image')
            ->assertJsonPath('data.output', '$ docker tag');
        expect($this->command->refresh()->progress_at)->not->toBeNull();
    });

    it('ignores progress for a command that is not running', function () {
        asAgent()->postJson('/api/v1/agent/commands/claim')->assertOk();
        asAgent()->postJson("/api/v1/agent/commands/{$this->command->id}/result", ['status' => 'failed', 'output' => 'boom'])->assertOk();
        asAgent()->postJson("/api/v1/agent/commands/{$this->command->id}/progress", ['step' => 'Late', 'output' => 'late'])->assertOk();

        $otherToken = Host::generateToken();
        Host::factory()->withToken($otherToken)->create();
        asAgent($otherToken)->postJson("/api/v1/agent/commands/{$this->command->id}/progress", ['step' => 'Foreign', 'output' => ''])
            ->assertNotFound();

        expect($this->command->refresh()->output)->toBe('boom')
            ->and($this->command->step)->toBeNull();
    });

    it('keeps the first verdict when a result is repeated', function () {
        asAgent()->postJson('/api/v1/agent/commands/claim')->assertOk();
        asAgent()->postJson("/api/v1/agent/commands/{$this->command->id}/result", ['status' => 'succeeded', 'output' => 'ok'])->assertOk();
        asAgent()->postJson("/api/v1/agent/commands/{$this->command->id}/result", ['status' => 'failed', 'output' => 'late'])->assertOk();

        expect($this->command->refresh()->status)->toBe('succeeded');
    });

    it('gives up on commands nobody answers', function () {
        $stuck = $this->command->replicate()->fill(['status' => 'running', 'claimed_at' => now()->subHour(), 'created_at' => now()->subHour()]);
        $stuck->save();
        $fresh = $this->command->replicate()->fill(['created_at' => now()]);
        $fresh->save();
        $this->command->update(['created_at' => now()->subMinutes(10)]);

        app()->call([new ExpireAgentCommands, 'handle']);

        expect($this->command->refresh()->status)->toBe('failed')
            ->and($this->command->output)->toContain('did not pick the command up')
            ->and($stuck->refresh()->status)->toBe('failed')
            ->and($fresh->refresh()->status)->toBe('pending');
    });
});

describe('what the agent reports', function () {
    it('stores versions, update flags and the package list', function () {
        asAgent()->postJson('/api/v1/ingest', agentReport(['state' => [
            'os' => 'Debian', 'uptime_sec' => 1, 'load' => [0, 0, 0], 'pending_updates' => 1, 'reboot_required' => false,
            'packages' => [['name' => 'curl', 'current' => '8.1-1', 'new' => '8.1-2']],
            'updates_enabled' => true,
            'containers' => [agentContainer(str_repeat('2', 64), 'web', [
                'image_version' => '2.0.1', 'image_source' => 'https://github.com/acme/web',
                'updatable' => true, 'rollback_available' => true,
            ])],
        ]]))->assertSuccessful();

        $web = Container::query()->where('name', 'web')->sole();
        expect($web->image_version)->toBe('2.0.1')
            ->and($web->updatable)->toBeTrue()
            ->and($web->rollback_available)->toBeTrue()
            ->and($this->host->state()->sole()->updates_enabled)->toBeTrue()
            ->and($this->host->state()->sole()->packages)->toEqual([['name' => 'curl', 'current' => '8.1-1', 'new' => '8.1-2']]);
    });

    it('treats a report from an older agent as "updates off"', function () {
        asAgent()->postJson('/api/v1/ingest', agentReport())->assertSuccessful();

        expect($this->host->state()->sole()->updates_enabled)->toBeFalse()
            ->and($this->host->state()->sole()->packages)->toBeNull();
    });
});

describe('reading the version of the image on offer', function () {
    function fakeRegistry(array $labels, int &$labelRequests): void
    {
        Http::fake([
            'ghcr.io/v2/acme/app/manifests/stable' => Http::response('', 200, ['Docker-Content-Digest' => sha('d')]),
            'ghcr.io/v2/acme/app/manifests/'.sha('d') => function () use (&$labelRequests) {
                $labelRequests++;

                return Http::response(['manifests' => [
                    ['digest' => sha('9'), 'platform' => ['os' => 'unknown', 'architecture' => 'unknown']],
                    ['digest' => sha('e'), 'platform' => ['os' => 'linux', 'architecture' => 'arm64']],
                ]]);
            },
            'ghcr.io/v2/acme/app/manifests/'.sha('e') => Http::response(['config' => ['digest' => sha('f')]]),
            'ghcr.io/v2/acme/app/blobs/'.sha('f') => Http::response(['config' => ['Labels' => $labels]]),
        ]);
    }

    it('reads the labels once per new digest', function () {
        $requests = 0;
        fakeRegistry(['org.opencontainers.image.version' => '1.8.0', 'org.opencontainers.image.source' => 'https://github.com/acme/app'], $requests);

        app()->call([new CheckImageUpdates, 'handle']);
        app()->call([new CheckImageUpdates, 'handle']);

        $check = ImageCheck::query()->sole();
        expect($check->remote_digest)->toBe(sha('d'))
            ->and($check->remote_version)->toBe('1.8.0')
            ->and($check->labels_digest)->toBe(sha('d'))
            ->and($requests)->toBe(1);
    });

    it('falls back to the version variable of an image without labels', function () {
        $this->container->update(['image' => 'rabbitmq:4-management-alpine', 'image_version' => '4.4.1']);
        Http::fake([
            'registry-1.docker.io/v2/library/rabbitmq/manifests/4-management-alpine' => Http::response('', 200, ['Docker-Content-Digest' => sha('d')]),
            'registry-1.docker.io/v2/library/rabbitmq/manifests/'.sha('d') => Http::response(['config' => ['digest' => sha('f')]]),
            'registry-1.docker.io/v2/library/rabbitmq/blobs/'.sha('f') => Http::response(['config' => [
                'Labels' => null,
                'Env' => ['PATH=/usr/bin', 'ERLANG_VERSION=28.1', 'RABBITMQ_VERSION=4.4.2'],
            ]]),
        ]);

        app()->call([new CheckImageUpdates, 'handle']);

        $check = ImageCheck::query()->where('image', 'rabbitmq:4-management-alpine')->sole();
        expect($check->remote_version)->toBe('4.4.2')->and($check->remote_source)->toBeNull();
    });

    it('skips the lookup for an image that does not name its own version', function () {
        $this->container->update(['image_version' => null]);
        Http::fake(['ghcr.io/v2/acme/app/manifests/stable' => Http::response('', 200, ['Docker-Content-Digest' => sha('d')])]);

        app()->call([new CheckImageUpdates, 'handle']);

        Http::assertSentCount(1);
        expect(ImageCheck::query()->sole()->remote_digest)->toBe(sha('d'));
    });

    it('keeps the digest when the labels cannot be read', function () {
        Http::fake([
            'ghcr.io/v2/acme/app/manifests/stable' => Http::response('', 200, ['Docker-Content-Digest' => sha('d')]),
            'ghcr.io/v2/acme/app/manifests/'.sha('d') => Http::response('', 500),
        ]);

        app()->call([new CheckImageUpdates, 'handle']);

        $check = ImageCheck::query()->sole();
        expect($check->remote_digest)->toBe(sha('d'))->and($check->error)->toBeNull()
            ->and($check->labels_digest)->toBe(sha('b'));
    });
});

it('recognises GitHub repositories and versions', function () {
    expect(ReleaseNotes::repository('https://github.com/home-assistant/core'))->toBe('home-assistant/core')
        ->and(ReleaseNotes::repository('https://github.com/Part-DB/Part-DB-server.git'))->toBe('Part-DB/Part-DB-server')
        ->and(ReleaseNotes::repository('https://gitlab.com/a/b'))->toBeNull()
        ->and(ReleaseNotes::repository('https://github.com/a/b/tree/main'))->toBeNull()
        ->and(ReleaseNotes::repository(null))->toBeNull()
        ->and(ReleaseNotes::normalize('v2026.11.3'))->toBe('2026.11.3')
        ->and(ReleaseNotes::normalize('stable'))->toBeNull();
});

it('reads only the version variable named after the image', function () {
    $env = ['GOSU_VERSION=1.17', 'RABBITMQ_VERSION=4.4.1', 'PG_VERSION=18.1-1', 'PG_MAJOR=18'];

    expect(EnvVersion::find('library/rabbitmq', $env))->toBe('4.4.1')
        ->and(EnvVersion::find('library/postgres', $env))->toBe('18.1-1')
        ->and(EnvVersion::find('acme/app', $env))->toBeNull()
        ->and(EnvVersion::find('acme/gosu-wrapper', $env))->toBeNull();
});
