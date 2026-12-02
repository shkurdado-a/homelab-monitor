<?php

namespace App\Registry;

/**
 * The version of an image that carries no version label.
 *
 * Official images (rabbitmq, redis, nginx, postgres) record it in an
 * environment variable named after the image, such as RABBITMQ_VERSION. Only
 * that one variable is read: an image also sets the versions of its tools
 * (GOSU_VERSION), and a wrong version is worse than none.
 *
 * The agent applies the same rule to the running image (envVersion in
 * agent/internal/docker); the two must agree for "1.2 -> 1.3" to mean anything.
 */
final class EnvVersion
{
    /** Images whose variable is not named after the image. */
    private const array ALIASES = ['postgres' => 'PG_VERSION'];

    /** @param  array<mixed>  $env  "NAME=value" entries of the image config */
    public static function find(string $repository, array $env): ?string
    {
        $name = basename($repository);
        $key = self::ALIASES[$name] ?? strtoupper(strtr($name, '-.', '__')).'_VERSION';

        foreach ($env as $entry) {
            if (is_string($entry) && str_starts_with($entry, "{$key}=")) {
                return substr($entry, strlen($key) + 1);
            }
        }

        return null;
    }
}
