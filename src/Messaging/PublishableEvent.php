<?php

declare(strict_types=1);

namespace Ingogascher\PhpServiceKit\Messaging;

use DateTimeImmutable;

/**
 * An event a service publishes: route its class to the transport of the kit (framework.messenger.routing). The body
 * is the JSON of the event's schema; name, ID and time travel as message properties.
 */
interface PublishableEvent
{
    /** The name with version from the registry, e.g. entity.projected.v1 — also the routing key. */
    public function eventName(): string;

    /** Unique per event; every delivery of the event carries it (message_id). */
    public function eventId(): string;

    /** When the event came about (timestamp). */
    public function occurredAt(): DateTimeImmutable;

    /** The payload as JSON, as the schema of the event describes it. */
    public function body(): string;
}
