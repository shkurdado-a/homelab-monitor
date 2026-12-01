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

    public function remoteDigest(ImageReference $image): string
    {
        try {
            // HEAD: the digest is in a header, the manifest body is not
            // needed, and Docker Hub does not count HEAD against pull limits.
            $response = $this->head($image);

            if ($response->status() === 401) {
                $response = $this->head($image, $this->token($response, $image));
            }
        } catch (ConnectionException $e) {
            throw new RegistryException("{$image->registry} is unreachable: {$e->getMessage()}");
        }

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

    private function head(ImageReference $image, ?string $token = null): Response
    {
        $request = Http::timeout(10)->withHeaders(['Accept' => implode(', ', self::ACCEPT)]);

        return ($token === null ? $request : $request->withToken($token))->head($image->manifestUrl());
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
