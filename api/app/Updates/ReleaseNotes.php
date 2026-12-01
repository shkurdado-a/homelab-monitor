<?php

namespace App\Updates;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Finds what changed between two versions of an image.
 *
 * Images say where their source lives (the OCI "source" label). When that is
 * a GitHub repository, its releases are the changelog. Only the repository
 * name leaves this server; the request is anonymous.
 */
class ReleaseNotes
{
    private const int MAX_RELEASES = 12;

    private const int MAX_BODY = 20_000;

    /**
     * @return array{match: 'range'|'latest'|'none', releases: list<array<string, mixed>>, error: string|null, url: string|null}
     */
    public function between(?string $source, ?string $current, ?string $next): array
    {
        $repository = self::repository($source);
        if ($repository === null) {
            return ['match' => 'none', 'releases' => [], 'error' => null, 'url' => null];
        }
        $url = "https://github.com/{$repository}/releases";

        try {
            $releases = $this->releases($repository);
        } catch (ReleaseNotesException $e) {
            return ['match' => 'none', 'releases' => [], 'error' => $e->getMessage(), 'url' => $url];
        }

        $current = self::normalize($current);
        $next = self::normalize($next);

        if ($next !== null) {
            // Everything after the running version, up to the one on offer.
            $range = array_values(array_filter($releases, fn (array $r): bool => version_compare($r['version'], $next, '<=')
                && ($current === null ? $r['version'] === $next : version_compare($r['version'], $current, '>'))));
            if ($range !== []) {
                return ['match' => 'range', 'releases' => self::present(array_slice($range, 0, self::MAX_RELEASES)), 'error' => null, 'url' => $url];
            }
        }

        // The versions are unknown or do not line up with release tags: show
        // the newest release and say that it is only a guess.
        return [
            'match' => $releases === [] ? 'none' : 'latest',
            'releases' => self::present(array_slice($releases, 0, 1)),
            'error' => null,
            'url' => $url,
        ];
    }

    /** "https://github.com/home-assistant/core" -> "home-assistant/core". */
    public static function repository(?string $source): ?string
    {
        if ($source === null || preg_match('#^(?:https?://|git@)github\.com[/:]([\w.-]+)/([\w.-]+?)(?:\.git)?/?$#i', trim($source), $m) !== 1) {
            return null;
        }

        return "{$m[1]}/{$m[2]}";
    }

    /** "v2026.11.3" and "2026.11.3" are the same version. */
    public static function normalize(?string $version): ?string
    {
        $version = ltrim(trim((string) $version), 'vV');

        return preg_match('/^\d/', $version) === 1 ? $version : null;
    }

    /**
     * Published, stable releases, newest first.
     *
     * @return list<array{version: string, tag: string, name: string, published_at: string|null, url: string, body: string}>
     */
    private function releases(string $repository): array
    {
        // Anonymous GitHub API calls are limited to 60 an hour per address.
        return Cache::remember("release-notes:{$repository}", now()->addHour(), function () use ($repository): array {
            try {
                $response = Http::timeout(10)
                    ->withHeaders(['Accept' => 'application/vnd.github+json', 'User-Agent' => 'homelab-monitor'])
                    ->get("https://api.github.com/repos/{$repository}/releases", ['per_page' => 50]);
            } catch (ConnectionException $e) {
                throw new ReleaseNotesException("GitHub is unreachable: {$e->getMessage()}");
            }
            if ($response->failed()) {
                throw new ReleaseNotesException("GitHub answered {$response->status()} for {$repository}");
            }

            $releases = [];
            foreach ((array) $response->json() as $release) {
                $version = self::normalize($release['tag_name'] ?? null);
                if ($version === null || ($release['draft'] ?? false) || ($release['prerelease'] ?? false)) {
                    continue;
                }
                $releases[] = [
                    'version' => $version,
                    'tag' => (string) $release['tag_name'],
                    'name' => (string) ($release['name'] ?: $release['tag_name']),
                    'published_at' => $release['published_at'] ?? null,
                    'url' => (string) ($release['html_url'] ?? ''),
                    'body' => mb_substr((string) ($release['body'] ?? ''), 0, self::MAX_BODY),
                ];
            }
            usort($releases, fn (array $a, array $b): int => version_compare($b['version'], $a['version']));

            return $releases;
        });
    }

    /**
     * @param  list<array<string, mixed>>  $releases
     * @return list<array<string, mixed>>
     */
    private static function present(array $releases): array
    {
        return array_map(fn (array $r): array => [
            'tag' => $r['tag'],
            'name' => $r['name'],
            'published_at' => $r['published_at'],
            'url' => $r['url'],
            'body' => $r['body'],
        ], $releases);
    }
}
