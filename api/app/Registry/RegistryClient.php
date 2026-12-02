<?php

namespace App\Registry;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Asks a container registry for the current digest of a tag.
 *
 * Works with any registry that implements the OCI distribution API and the
 * token authentication used by Docker Hub, GHCR and lscr.io: an anonymous
 * request is answered with 401 and a pointer to a token endpoint.
 */
class RegistryClient
{
    /**
     * Manifest lists first. A multi-platform image has one digest for the
     * list and one per platform; Docker records the list digest locally.
     * Without these types in Accept the registry answers with a single
     * platform's manifest, whose digest never matches.
     */
    private const array ACCEPT = [
        'application/vnd.oci.image.index.v1+json',
        'application/vnd.docker.distribution.manifest.list.v2+json',
        'application/vnd.oci.image.manifest.v1+json',
        'application/vnd.docker.distribution.manifest.v2+json',
    ];

    /**
     * Anonymous pull tokens, by registry and repository, for this run.
     *
     * @var array<string, string>
     */
    private array $tokens = [];

    public function remoteDigest(ImageReference $image): string
    {
        // HEAD: the digest is in a header, the manifest body is not
        // needed, and Docker Hub does not count HEAD against pull limits.
        $response = $this->send('head', $image->manifestUrl(), $image);

        if ($response->status() === 404) {
            throw new RegistryException("{$image->repository}:{$image->tag} not found on {$image->registry}");
        }
        if ($response->failed()) {
            throw new RegistryException("{$image->registry} answered {$response->status()}");
        }

        $digest = $response->header('Docker-Content-Digest');
        if (! str_starts_with($digest, 'sha256:')) {
            throw new RegistryException("{$image->registry} sent no Docker-Content-Digest header");
        }

        return $digest;
    }

    /**
     * Reads what the image behind a digest says about itself: its version
     * (the OCI label, or the image's own NAME_VERSION variable when there is
     * no label) and where its source lives.
     *
     * Three requests (index, platform manifest, config), and on Docker Hub
     * the first two count as a pull, so callers ask once per new digest.
     *
     * @return array{version: string|null, source: string|null}
     */
    public function describe(ImageReference $image, string $digest): array
    {
        $base = "https://{$image->apiHost()}/v2/{$image->repository}";

        $manifest = $this->json($this->send('get', "{$base}/manifests/{$digest}", $image), $image);
        if (isset($manifest['manifests'])) {
            // An index. Labels are the same for every platform, so any real
            // one will do; attestation entries have the platform "unknown".
            $entries = array_filter((array) $manifest['manifests'], fn ($m): bool => is_array($m)
                && ($m['platform']['os'] ?? null) === 'linux'
                && ($m['platform']['architecture'] ?? 'unknown') !== 'unknown');
            $entry = array_first($entries);
            if (! is_array($entry) || ! is_string($entry['digest'] ?? null)) {
                throw new RegistryException("{$image->repository} has no Linux image in its index");
            }
            $manifest = $this->json($this->send('get', "{$base}/manifests/{$entry['digest']}", $image), $image);
        }

        $config = $manifest['config']['digest'] ?? null;
        if (! is_string($config)) {
            throw new RegistryException("{$image->repository} has a manifest without a config");
        }
        $config = $this->json($this->send('get', "{$base}/blobs/{$config}", $image), $image)['config'] ?? [];
        $label = fn (string $name): ?string => is_string($config['Labels'][$name] ?? null) ? $config['Labels'][$name] : null;

        return [
            'version' => $label('org.opencontainers.image.version')
                ?? EnvVersion::find($image->repository, (array) ($config['Env'] ?? [])),
            'source' => $label('org.opencontainers.image.source'),
        ];
    }

    /** @return array<string, mixed> */
    private function json(Response $response, ImageReference $image): array
    {
        if ($response->failed() || ! is_array($response->json())) {
            throw new RegistryException("{$image->registry} answered {$response->status()}");
        }

        return $response->json();
    }

    private function send(string $method, string $url, ImageReference $image): Response
    {
        $key = "{$image->registry}/{$image->repository}";
        $request = fn (?string $token): Response => Http::timeout(10)
            ->withHeaders(['Accept' => implode(', ', self::ACCEPT)])
            ->when($token !== null, fn ($http) => $http->withToken((string) $token))
            ->{$method}($url);

        try {
            $response = $request($this->tokens[$key] ?? null);
            if ($response->status() === 401) {
                $this->tokens[$key] = $this->token($response, $image);
                $response = $request($this->tokens[$key]);
            }
        } catch (ConnectionException $e) {
            throw new RegistryException("{$image->registry} is unreachable: {$e->getMessage()}");
        }

        return $response;
    }

    /**
     * Exchanges the challenge from a 401 for an anonymous pull token:
     * `WWW-Authenticate: Bearer realm="https://auth.docker.io/token",service="registry.docker.io",scope="..."`.
     */
    private function token(Response $challenge, ImageReference $image): string
    {
        $header = $challenge->header('WWW-Authenticate');
        if (preg_match('/^Bearer\s/i', $header) !== 1 || preg_match_all('/(\w+)="([^"]*)"/', $header, $matches) === 0) {
            throw new RegistryException("{$image->registry} requires authentication this client does not support");
        }
        $params = array_combine($matches[1], $matches[2]);

        $realm = $params['realm'] ?? '';
        if (! str_starts_with($realm, 'https://')) {
            throw new RegistryException("{$image->registry} points to an unusable token endpoint");
        }

        $response = Http::timeout(10)->get($realm, array_filter([
            'service' => $params['service'] ?? null,
            'scope' => $params['scope'] ?? "repository:{$image->repository}:pull",
        ]));

        $token = $response->json('token') ?? $response->json('access_token');
        if ($response->failed() || ! is_string($token) || $token === '') {
            // Private images end here: an anonymous token is refused.
            throw new RegistryException("{$image->registry} refused an anonymous token ({$response->status()})");
        }

        return $token;
    }
}
