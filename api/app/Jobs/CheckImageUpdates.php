<?php

namespace App\Jobs;

use App\Models\Container;
use App\Models\ImageCheck;
use App\Registry\ImageReference;
use App\Registry\RegistryClient;
use App\Registry\RegistryException;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Asks registries whether the tags our containers run have moved.
 *
 * Done by the API once an hour, not by agents: a dozen images shared by all
 * hosts are checked once, agents stay small and need no outbound access to
 * registries, and Docker Hub's rate limit is never an issue.
 */
class CheckImageUpdates implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $uniqueFor = 600;

    public int $tries = 1;

    public int $timeout = 300;

    public function handle(RegistryClient $registry): void
    {
        $containers = Container::query()
            ->present()
            // No local digest means the image was built on the host and has
            // nothing to compare with.
            ->whereNotNull('image_digest')
            ->orderBy('image')
            ->get(['image', 'image_digest', 'image_version']);
        $images = $containers->pluck('image')->unique()->values();
        $known = ImageCheck::query()->get()->keyBy('image');

        foreach ($images as $image) {
            $reference = ImageReference::parse($image);
            if ($reference === null) {
                continue; // pinned by digest: it cannot have an update
            }

            try {
                $result = ['remote_digest' => $registry->remoteDigest($reference), 'error' => null];
            } catch (RegistryException $e) {
                // Keep the last known digest and record the failure: "could
                // not check" must not be shown as "up to date".
                $result = ['error' => mb_substr($e->getMessage(), 0, 500)];
            }

            // "What would I get" is worth three more requests only when the
            // running image names its version, a container is actually behind,
            // and this digest has not been looked at yet.
            $digest = $result['remote_digest'] ?? null;
            $behind = $containers->contains(fn (Container $c): bool => $c->image === $image
                && $c->image_version !== null && $c->image_digest !== $digest);
            if ($digest !== null && $behind && $known->get($image)?->labels_digest !== $digest) {
                try {
                    $labels = $registry->labels($reference, $digest);
                    $result += [
                        'remote_version' => $labels['org.opencontainers.image.version'] ?? null,
                        'remote_source' => $labels['org.opencontainers.image.source'] ?? null,
                        'labels_digest' => $digest,
                    ];
                } catch (RegistryException) {
                    // The digest alone still tells that an update exists.
                }
            }

            ImageCheck::query()->updateOrCreate(['image' => $image], [...$result, 'checked_at' => now()]);
        }

        // Forget images nothing runs any more.
        ImageCheck::query()->whereNotIn('image', $images)->delete();
    }
}
