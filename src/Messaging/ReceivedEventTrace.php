<?php

declare(strict_types=1);

namespace Ingogascher\PhpServiceKit\Messaging;

use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Trace\Propagation\TraceContextPropagator;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\API\Trace\TracerProviderInterface;
use OpenTelemetry\Context\ScopeInterface;
use Override;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Messenger\Bridge\Amqp\Transport\AmqpReceivedStamp;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageReceivedEvent;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;

/**
 * Continues the trace of a received event (rule: a trace never ends at a queue): from receiving it until the worker
 * is back in its loop — handlers, acknowledgement and retry included — the worker processes it in a span
 * `process <event>` whose parent is the W3C trace context of the message (header traceparent, as the senders of the
 * Go kit set it); without one the span begins a new trace. Only events of the kit's transport (ReceivedEventStamp).
 * The tracer comes from the OpenTelemetry API: without an SDK in the service the span records nothing.
 *
 * @internal
 */
final class ReceivedEventTrace implements EventSubscriberInterface
{
    private const string TRACER = 'ingogascher/php-service-kit';

    /** Before the listeners of the service and of Messenger: their log lines about the event carry its trace. */
    private const int BEFORE_OTHER_LISTENERS = 200;

    private ?SpanInterface $span = null;

    private ?ScopeInterface $scope = null;

    public function __construct(private readonly ?TracerProviderInterface $tracerProvider = null)
    {
    }

    #[Override]
    public static function getSubscribedEvents(): array
    {
        return [
            WorkerMessageReceivedEvent::class => ['onReceived', self::BEFORE_OTHER_LISTENERS],
            WorkerMessageFailedEvent::class => 'onFailed',
            WorkerRunningEvent::class => ['onBackInTheLoop', self::BEFORE_OTHER_LISTENERS],
        ];
    }

    public function onReceived(WorkerMessageReceivedEvent $received): void
    {
        $envelope = $received->getEnvelope();
        $event = $envelope->last(ReceivedEventStamp::class);
        if ($event === null) {
            return;
        }
        $this->end();
        $headers = $envelope->last(AmqpReceivedStamp::class)?->getAmqpEnvelope()->getHeaders() ?? [];
        $parent = TraceContextPropagator::getInstance()->extract($headers);
        $this->span = ($this->tracerProvider ?? Globals::tracerProvider())->getTracer(self::TRACER)
            ->spanBuilder('process ' . $event->event)
            ->setParent($parent)
            ->setSpanKind(SpanKind::KIND_CONSUMER)
            ->setAttribute('messaging.system', 'rabbitmq')
            ->setAttribute('messaging.destination.name', $event->queue)
            ->setAttribute('messaging.message.id', $event->id)
            ->setAttribute('messaging.rabbitmq.attempt', $event->attempt)
            ->startSpan();
        $this->scope = $this->span->activate();
    }

    /** A failed handler marks the span; the exception stays out of it (its message may quote the event). */
    public function onFailed(WorkerMessageFailedEvent $failed): void
    {
        $this->span?->setStatus(StatusCode::STATUS_ERROR, $failed->getThrowable()::class);
    }

    public function onBackInTheLoop(): void
    {
        $this->end();
    }

    private function end(): void
    {
        $this->scope?->detach();
        $this->span?->end();
        $this->scope = null;
        $this->span = null;
    }
}
