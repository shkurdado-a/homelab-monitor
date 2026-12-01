<?php

use App\Registry\ImageReference;

it('parses image references', function (string $image, string $registry, string $repository, string $tag) {
    $reference = ImageReference::parse($image);

    expect($reference)->not->toBeNull()
        ->and([$reference->registry, $reference->repository, $reference->tag])->toBe([$registry, $repository, $tag]);
})->with([
    ['nginx', 'docker.io', 'library/nginx', 'latest'],
    ['nginx:1.29-alpine', 'docker.io', 'library/nginx', '1.29-alpine'],
    ['grafana/grafana:12.1', 'docker.io', 'grafana/grafana', '12.1'],
    ['docker.io/library/redis:8', 'docker.io', 'library/redis', '8'],
    ['ghcr.io/home-assistant/home-assistant:stable', 'ghcr.io', 'home-assistant/home-assistant', 'stable'],
    ['lscr.io/linuxserver/sonarr', 'lscr.io', 'linuxserver/sonarr', 'latest'],
    ['localhost:5000/app:dev', 'localhost:5000', 'app', 'dev'],
    ['registry.example.com:5000/team/app', 'registry.example.com:5000', 'team/app', 'latest'],
]);

it('has nothing to check for an image pinned by digest', function () {
    expect(ImageReference::parse('nginx@sha256:'.str_repeat('a', 64)))->toBeNull()
        ->and(ImageReference::parse('ghcr.io/owner/app:1.2@sha256:'.str_repeat('a', 64)))->toBeNull()
        ->and(ImageReference::parse(''))->toBeNull();
});

it('talks to the right API host', function () {
    expect(ImageReference::parse('nginx:1.29')->manifestUrl())->toBe('https://registry-1.docker.io/v2/library/nginx/manifests/1.29')
        ->and(ImageReference::parse('ghcr.io/owner/app:1')->manifestUrl())->toBe('https://ghcr.io/v2/owner/app/manifests/1');
});
