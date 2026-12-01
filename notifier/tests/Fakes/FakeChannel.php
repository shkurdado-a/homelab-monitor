<?php

namespace Tests\Fakes;

use App\Channels\Channel;
use App\Channels\DeliveryFailed;

class FakeChannel implements Channel
{
    /** @var list<string> */
    public array $sent = [];

    public ?DeliveryFailed $failWith = null;

    public function name(): string
    {
        return 'fake';
    }

    public function send(string $html): void
    {
        if ($this->failWith !== null) {
            throw $this->failWith;
        }

        $this->sent[] = $html;
    }
}
