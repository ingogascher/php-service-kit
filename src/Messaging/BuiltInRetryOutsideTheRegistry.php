<?php

declare(strict_types=1);

namespace Ingogascher\PhpServiceKit\Messaging;

use Override;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\EventListener\SendFailedMessageForRetryListener;

/**
 * Decorates Messenger's retry listener: it keeps retrying the messages of every other transport, but leaves the
 * events of the registry to RetryAfterPlan — a service needs neither max_retries nor a failure transport for them.
 */
final readonly class BuiltInRetryOutsideTheRegistry implements EventSubscriberInterface
{
    public function __construct(private SendFailedMessageForRetryListener $inner)
    {
    }

    #[Override]
    public static function getSubscribedEvents(): array
    {
        return SendFailedMessageForRetryListener::getSubscribedEvents();
    }

    public function onMessageFailed(WorkerMessageFailedEvent $event): void
    {
        if ($event->getEnvelope()->last(ReceivedEventStamp::class) !== null) {
            return;
        }
        $this->inner->onMessageFailed($event);
    }
}
