<?php

namespace App\Consumer;

/**
 * What the consumer must tell the broker about a message.
 */
enum Outcome
{
    /** Handled (or already handled before): acknowledge. */
    case Done;

    /** Failed, worth another try: reject, the broker routes it to the retry queue. */
    case Retry;

    /** Failed for good: move to the dead-letter queue and acknowledge. */
    case Dead;
}
