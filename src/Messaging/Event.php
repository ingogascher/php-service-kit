<?php

declare(strict_types=1);

namespace Ingogascher\PhpServiceKit\Messaging;

use DateTimeImmutable;
use DateTimeZone;
use Override;

/** An event to publish, built with a new ID and the current time. */
final readonly class Event implements PublishableEvent
{
    private const int UUID_BYTES = 16;
    private const int VERSION_BYTE = 6;
    private const int VARIANT_BYTE = 8;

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
        return new self(
            $name,
            self::newId(),
            new DateTimeImmutable('now', new DateTimeZone('UTC')),
            json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        );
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

    /** A random UUID (version 4, RFC 9562) as the ID of the event. */
    private static function newId(): string
    {
        $bytes = random_bytes(self::UUID_BYTES);
        $bytes[self::VERSION_BYTE] = chr((ord($bytes[self::VERSION_BYTE]) & 0x0f) | 0x40);
        $bytes[self::VARIANT_BYTE] = chr((ord($bytes[self::VARIANT_BYTE]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
