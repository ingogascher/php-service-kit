<?php

declare(strict_types=1);

namespace Ingogascher\PhpServiceKit\Messaging;

use LogicException;
use DateTimeImmutable;

/** An event as a consumer receives it, before its decoder turns it into the message of the service. */
final readonly class ReceivedEvent
{
    public function __construct(
        public string $name,
        public string $id,
        public ?DateTimeImmutable $occurredAt,
        public int $attempt,
        public string $body,
    ) {
    }

    /**
     * The body as a JSON object (stdClass, as a JSON schema validator wants it).
     *
     * @throws UnreadableEventException when the body is no JSON object
     */
    public function payload(): object
    {
        throw new LogicException('not implemented');
    }
}
