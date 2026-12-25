<?php

declare(strict_types=1);

namespace Ingogascher\PhpServiceKit\Messaging;

/**
 * The names rabbitmq-setup of go-service-kit (v0.6.0) builds from the event registry: the exchanges every service
 * shares and, per consumer and event, its queue, one wait queue per retry and its dead-letter queue. A service never
 * declares any of them.
 */
final class Topology
{
    /** The topic exchange every event is published to; its routing key is the event name. */
    public const string EVENTS_EXCHANGE = 'events';

    /** The topic exchange a consumer hands a failed event to; the routing key is its wait queue. */
    public const string RETRY_EXCHANGE = 'events.retry';

    /** The header that counts the attempts of a consumer on a retried event. */
    public const string ATTEMPT_HEADER = 'x-attempt';

    /** The header a consumer notes the sender in on a retried event: RabbitMQ accepts only itself as its user_id. */
    public const string SENDER_HEADER = 'x-sender';

    /** The queue of a consumer for one event: <service>.<event>. */
    public static function queue(string $service, string $event): string
    {
        return $service . '.' . $event;
    }

    /** Where an event waits before the given attempt (2 … attempts): <service>.<event>.wait.<attempt>. */
    public static function waitQueue(string $service, string $event, int $attempt): string
    {
        return self::queue($service, $event) . '.wait.' . $attempt;
    }

    /** The dead-letter queue of a consumer for one event: <service>.<event>.dlq. */
    public static function deadLetterQueue(string $service, string $event): string
    {
        return self::queue($service, $event) . '.dlq';
    }
}
