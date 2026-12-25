<?php

declare(strict_types=1);

namespace Ingogascher\PhpServiceKit\Messaging;

use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Trace\Propagation\TraceContextPropagator;
use OpenTelemetry\API\Trace\SpanBuilderInterface;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\TracerProviderInterface;
use OpenTelemetry\Context\Context;

/**
 * The spans of sending and receiving an event, with the W3C trace context between them in the headers of the message.
 * The tracer comes from the OpenTelemetry API: without an SDK in the service the spans record nothing.
 *
 * @internal
 */
final class EventSpan
{
    private const string TRACER = 'ingogascher/php-service-kit';

    /** Starts the span `send <event>` in the trace of the running request or handler, without one in a new trace. */
    public static function startSending(PublishableEvent $event): SpanInterface
    {
        return self::builder('send', $event->eventName(), $event->eventId(), Topology::EVENTS_EXCHANGE)
            ->setSpanKind(SpanKind::KIND_PRODUCER)
            ->startSpan();
    }

    /**
     * The headers that carry the span to the receivers.
     *
     * @return array<string, string>
     */
    public static function headersOf(SpanInterface $span): array
    {
        $headers = [];
        TraceContextPropagator::getInstance()->inject($headers, null, $span->storeInContext(Context::getCurrent()));

        /** @var array<string, string> $headers */
        return $headers;
    }

    /**
     * Starts the span `process <event>` under the sending the headers name, without one in a new trace.
     *
     * @param array<string, mixed>         $headers
     * @param TracerProviderInterface|null $tracerProvider null for the one of the service
     */
    public static function startReceiving(
        ReceivedEventStamp $event,
        array $headers,
        ?TracerProviderInterface $tracerProvider = null,
    ): SpanInterface {
        return self::builder('process', $event->event, $event->id, $event->queue, $tracerProvider)
            ->setParent(TraceContextPropagator::getInstance()->extract($headers))
            ->setSpanKind(SpanKind::KIND_CONSUMER)
            ->setAttribute('messaging.rabbitmq.attempt', $event->attempt)
            ->setAttribute('messaging.sender', $event->sender)
            ->startSpan();
    }

    private static function builder(
        string $operation,
        string $event,
        string $eventId,
        string $destination,
        ?TracerProviderInterface $tracerProvider = null,
    ): SpanBuilderInterface {
        return ($tracerProvider ?? Globals::tracerProvider())->getTracer(self::TRACER)
            ->spanBuilder($operation . ' ' . $event)
            ->setAttribute('messaging.system', 'rabbitmq')
            ->setAttribute('messaging.destination.name', $destination)
            ->setAttribute('messaging.message.id', $eventId);
    }
}
