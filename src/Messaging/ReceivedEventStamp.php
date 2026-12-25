<?php

declare(strict_types=1);

namespace Ingogascher\PhpServiceKit\Messaging;

use Symfony\Component\Messenger\Stamp\NonSendableStampInterface;

/** Marks an envelope the transport of the kit received: which event, which attempt, from which queue, from whom. */
final readonly class ReceivedEventStamp implements NonSendableStampInterface
{
    public function __construct(
        public string $event,
        public string $id,
        public int $attempt,
        public string $queue,
        public ?string $sender = null,
    ) {
    }
}
