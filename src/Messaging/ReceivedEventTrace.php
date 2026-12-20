<?php

declare(strict_types=1);

namespace Ingogascher\PhpServiceKit\Messaging;

use LogicException;
use OpenTelemetry\API\Trace\TracerProviderInterface;
use Override;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageReceivedEvent;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;

/**
 * Continues the trace of a received event: the worker processes it in a span whose parent is the W3C trace context
 * of the message (header traceparent); without one the span begins a new trace.
 *
 * @internal
 */
final class ReceivedEventTrace implements EventSubscriberInterface
{
    public function __construct(private readonly ?TracerProviderInterface $tracerProvider = null)
    {
    }

    #[Override]
    public static function getSubscribedEvents(): array
    {
        return [
            WorkerMessageReceivedEvent::class => 'onReceived',
            WorkerMessageFailedEvent::class => 'onFailed',
            WorkerRunningEvent::class => 'onBackInTheLoop',
        ];
    }

    public function onReceived(WorkerMessageReceivedEvent $received): void
    {
        throw new LogicException('not implemented ' . $received::class);
    }

    public function onFailed(WorkerMessageFailedEvent $failed): void
    {
        throw new LogicException('not implemented ' . $failed::class);
    }

    public function onBackInTheLoop(): void
    {
        throw new LogicException('not implemented');
    }
}
