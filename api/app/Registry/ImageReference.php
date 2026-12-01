<?php

namespace App\Registry;

/**
 * A parsed image reference such as "ghcr.io/home-assistant/home-assistant:stable".
 */
final readonly class ImageReference
{
    private function __construct(
        public string $registry,
        public string $repository,
        public string $tag,
    ) {}

    /**
     * Returns null for references that cannot have "a newer version": those
     * pinned by digest always point at the same image.
     */
    public static function parse(string $image): ?self
    {
        $image = trim($image);
        if ($image === '' || str_contains($image, '@')) {
            return null;
        }

        // The first component is a registry only if it looks like a host name;
        // otherwise the image lives on Docker Hub ("nginx", "library/nginx").
        [$first, $rest] = array_pad(explode('/', $image, 2), 2, null);
        if ($rest !== null && (str_contains($first, '.') || str_contains($first, ':') || $first === 'localhost')) {
            $registry = $first;
            $path = $rest;
        } else {
            $registry = 'docker.io';
            $path = $image;
        }

        // A colon after the last slash separates the tag.
        $tag = 'latest';
        $colon = strrpos($path, ':');
        if ($colon !== false && $colon > (int) strrpos($path, '/')) {
            $tag = substr($path, $colon + 1);
            $path = substr($path, 0, $colon);
        }

        // Official Docker Hub images live in the "library" namespace.
        if ($registry === 'docker.io' && ! str_contains($path, '/')) {
            $path = 'library/'.$path;
        }

        if ($path === '' || $tag === '') {
            return null;
        }

        return new self($registry, $path, $tag);
    }

    /** The host that actually serves the registry API. */
    public function apiHost(): string
    {
        return $this->registry === 'docker.io' ? 'registry-1.docker.io' : $this->registry;
    }

    public function manifestUrl(): string
    {
        return "https://{$this->apiHost()}/v2/{$this->repository}/manifests/{$this->tag}";
    }
}
