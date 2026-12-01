<?php

namespace Tests\Fakes;

use App\Models\OutboxEvent;
use App\Outbox\Publisher;
use Closure;

/**
 * Records what the relay asked to publish and answers as scripted.
 */
class FakePublisher implements Publisher
{
    /** @var list<list<string>> event ids, one list per batch */
    public array $batches = [];

    /** @var Closure(OutboxEvent): (string|null) */
    private Closure $outcome;

    public function __construct()
    {
        $this->outcome = fn (): ?string => null;
    }

    /** @param  Closure(OutboxEvent): (string|null)  $outcome  null = published, string = error */
    public function answerWith(Closure $outcome): void
    {
        $this->outcome = $outcome;
    }

    public function publish(array $events): array
    {
        $this->batches[] = array_map(fn (OutboxEvent $event): string => $event->id, $events);

        $result = [];
        foreach ($events as $event) {
            $result[$event->id] = ($this->outcome)($event);
        }

        return $result;
    }

    /** @return list<string> */
    public function published(): array
    {
        return array_merge(...$this->batches);
    }
}
