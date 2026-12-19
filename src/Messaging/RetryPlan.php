<?php

declare(strict_types=1);

namespace Ingogascher\PhpServiceKit\Messaging;

use LogicException;

/**
 * When a consumer tries a failed event again: the wait before the second attempt is the first wait, each further wait
 * doubles; after the last attempt the event goes to the dead-letter queue. rabbitmq-setup (go-service-kit) builds the
 * wait queues and the delivery limit after the standard plan: a plan may wait shorter, never longer, and try at most as
 * often.
 */
final readonly class RetryPlan
{
    /** The wait before the second attempt of the standard plan: 30 s. */
    public const int STANDARD_FIRST_WAIT_MS = 30_000;

    /** How often the standard plan tries an event: five times. */
    public const int STANDARD_ATTEMPTS = 5;

    public function __construct(
        private int $firstWaitMs,
        private int $attempts,
    ) {
    }

    /** Five attempts, the waits 30 s, 1 min, 2 min, 4 min — so a deploy of a few minutes does not end in the DLQ. */
    public static function standard(): self
    {
        throw new LogicException('not implemented');
    }

    /** How often an event is tried before it goes to the dead-letter queue. */
    public function attempts(): int
    {
        throw new LogicException('not implemented');
    }

    /** The wait in milliseconds before the given attempt (2 … attempts). */
    public function waitBeforeAttemptMs(int $attempt): int
    {
        throw new LogicException('not implemented');
    }
}
