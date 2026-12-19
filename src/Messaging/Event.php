<?php

declare(strict_types=1);

namespace Ingogascher\PhpServiceKit\Messaging;

use LogicException;
use DateTimeImmutable;
use Override;

/** An event to publish, built with a new ID and the current time. */
final readonly class Event implements PublishableEvent
{
    public function __construct(
        private string $name,
        private string $id,
        private DateTimeImmutable $occurredAt,
        private string $body,
    ) {
    }

    /**
     * An event of the name with a new ID (UUID v4), the current time and the payload as JSON.
     *
     * @param array<array-key, mixed>|object $payload
     */
    public static function create(string $name, array|object $payload): self
    {
        throw new LogicException('not implemented');
    }

    #[Override]
    public function eventName(): string
    {
        return $this->name;
    }

    #[Override]
    public function eventId(): string
    {
        return $this->id;
    }

    #[Override]
    public function occurredAt(): DateTimeImmutable
    {
        return $this->occurredAt;
    }

    #[Override]
    public function body(): string
    {
        return $this->body;
    }
}
