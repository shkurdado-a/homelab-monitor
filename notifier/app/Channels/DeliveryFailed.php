<?php

namespace App\Channels;

use RuntimeException;

class DeliveryFailed extends RuntimeException
{
    /**
     * @param  int|null  $retryAfterSec  how long the remote side asked to wait, if it said so
     */
    public function __construct(string $message, public readonly ?int $retryAfterSec = null)
    {
        parent::__construct($message);
    }
}
