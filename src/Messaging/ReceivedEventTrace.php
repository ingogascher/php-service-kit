<?php

declare(strict_types=1);

namespace Ingogascher\PhpServiceKit\Messaging;

use OpenTelemetry\API\Trace\SpanInterface;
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
 * kits set it, a retry keeps it); without one the span begins a new trace. The span names the sender of the event.
 * Only events of the kit's transport (ReceivedEventStamp).
 *
 * @internal
 */
final class ReceivedEventTrace implements EventSubscriberInterface
{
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
        $this->span = EventSpan::startReceiving($event, $headers, $this->tracerProvider);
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
