<?php

use App\Jobs\CheckImageUpdates;
use App\Models\Container;
use App\Models\Host;
use App\Models\ImageCheck;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(fn () => signIn());

beforeEach(function () {
    Http::preventStrayRequests();
    $this->host = Host::factory()->create(['name' => 'pi']);
});

function checkImages(): void
{
    app()->call([new CheckImageUpdates, 'handle']);
}

function digest(string $char): string
{
    return 'sha256:'.str_repeat($char, 64);
}

it('checks a Docker Hub image through the anonymous token flow', function () {
    Container::factory()->for($this->host)->create(['image' => 'nginx:1.29', 'image_digest' => digest('a')]);

    Http::fake([
        'auth.docker.io/token*' => Http::response(['token' => 'anon-token']),
        'registry-1.docker.io/v2/library/nginx/manifests/1.29' => fn (Request $request) => $request->hasHeader('Authorization', 'Bearer anon-token')
            ? Http::response('', 200, ['Docker-Content-Digest' => digest('b')])
            : Http::response('', 401, ['WWW-Authenticate' => 'Bearer realm="https://auth.docker.io/token",service="registry.docker.io",scope="repository:library/nginx:pull"']),
    ]);

    checkImages();

    $check = ImageCheck::query()->sole();
    expect($check->image)->toBe('nginx:1.29')
        ->and($check->remote_digest)->toBe(digest('b'))
        ->and($check->error)->toBeNull();

    Http::assertSent(fn (Request $request) => $request->method() === 'HEAD'
        // Without the list types the registry returns one platform's
        // manifest, whose digest never equals the local one.
        && str_contains($request->header('Accept')[0], 'application/vnd.oci.image.index.v1+json')
        && str_contains($request->header('Accept')[0], 'application/vnd.docker.distribution.manifest.list.v2+json'));
    Http::assertSent(fn (Request $request) => str_starts_with($request->url(), 'https://auth.docker.io/token')
        && $request['scope'] === 'repository:library/nginx:pull'
        && $request['service'] === 'registry.docker.io');
});

it('checks each distinct image once, whatever the number of containers', function () {
    Container::factory()->for($this->host)->count(3)->create(['image' => 'ghcr.io/home-assistant/home-assistant:stable']);
    Http::fake(['ghcr.io/v2/home-assistant/home-assistant/manifests/stable' => Http::response('', 200, ['Docker-Content-Digest' => digest('c')])]);

    checkImages();

    Http::assertSentCount(1);
    expect(ImageCheck::query()->sole()->remote_digest)->toBe(digest('c'));
});

it('records a registry failure and keeps the last known digest', function () {
    Container::factory()->for($this->host)->create(['image' => 'lscr.io/linuxserver/sonarr:latest']);
    ImageCheck::query()->create(['image' => 'lscr.io/linuxserver/sonarr:latest', 'remote_digest' => digest('d'), 'checked_at' => now()->subHour()]);
    Http::fake(['lscr.io/*' => Http::response('', 503)]);

    checkImages();

    $check = ImageCheck::query()->sole();
    expect($check->error)->toBe('lscr.io answered 503')
        ->and($check->remote_digest)->toBe(digest('d'))
        ->and($check->checked_at->equalTo(now()->startOfSecond()) || $check->checked_at->gt(now()->subMinute()))->toBeTrue();
});

it('reports an image that does not exist in the registry', function () {
    Container::factory()->for($this->host)->create(['image' => 'homelab-monitor-api']);
    Http::fake([
        'auth.docker.io/*' => Http::response(['token' => 't']),
        'registry-1.docker.io/*' => Http::sequence()
            ->push('', 401, ['WWW-Authenticate' => 'Bearer realm="https://auth.docker.io/token",service="registry.docker.io"'])
            ->push('', 404),
    ]);

    checkImages();

    expect(ImageCheck::query()->sole()->error)->toBe('library/homelab-monitor-api:latest not found on docker.io');
});

it('skips images without a local digest, images pinned by digest and removed containers', function () {
    Container::factory()->for($this->host)->create(['image' => 'backup:local', 'image_digest' => null]);
    Container::factory()->for($this->host)->create(['image' => 'redis@'.digest('e')]);
    Container::factory()->for($this->host)->create(['image' => 'postgres:18', 'status' => 'removed']);
    Http::fake();

    checkImages();

    Http::assertNothingSent();
    expect(ImageCheck::query()->count())->toBe(0);
});

it('forgets images that no container runs any more', function () {
    ImageCheck::query()->create(['image' => 'old:1', 'remote_digest' => digest('f'), 'checked_at' => now()]);
    Http::fake();

    checkImages();

    expect(ImageCheck::query()->count())->toBe(0);
});

it('flags a container as outdated only when both digests are known and differ', function () {
    Container::factory()->for($this->host)->create(['name' => 'a-outdated', 'image' => 'app:1', 'image_digest' => digest('a')]);
    Container::factory()->for($this->host)->create(['name' => 'b-current', 'image' => 'app:2', 'image_digest' => digest('b')]);
    Container::factory()->for($this->host)->create(['name' => 'c-unchecked', 'image' => 'app:3', 'image_digest' => digest('c')]);
    Container::factory()->for($this->host)->create(['name' => 'd-local', 'image' => 'app:1', 'image_digest' => null]);
    ImageCheck::query()->create(['image' => 'app:1', 'remote_digest' => digest('z'), 'checked_at' => now()]);
    ImageCheck::query()->create(['image' => 'app:2', 'remote_digest' => digest('b'), 'checked_at' => now()]);

    $this->getJson('/api/v1/hosts')
        ->assertOk()
        ->assertJsonPath('data.0.containers.0.update_available', true)
        ->assertJsonPath('data.0.containers.1.update_available', false)
        ->assertJsonPath('data.0.containers.2.update_available', null)
        ->assertJsonPath('data.0.containers.3.update_available', null);
});
