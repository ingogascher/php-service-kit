<?php

declare(strict_types=1);

namespace Ingogascher\PhpServiceKit\Messaging;

use LogicException;
use Override;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;

/**
 * Tries a failed event of the registry again after the plan: it hands the unchanged event with the next x-attempt to
 * events.retry (the wait queue of that attempt); after the last attempt, or when the event is unreadable, the worker
 * rejects it and RabbitMQ moves it to the dead-letter queue. Messenger's own retry does not touch these events
 * (BuiltInRetryOutsideTheRegistry).
 */
final readonly class RetryAfterPlan implements EventSubscriberInterface
{
    public function __construct(
        private ContainerInterface $receivers,
        private RetryPlan $plan,
        private ?LoggerInterface $logger,
    ) {
    }

    #[Override]
    public static function getSubscribedEvents(): array
    {
        return [WorkerMessageFailedEvent::class => ['onMessageFailed', 100]];
    }

    public function onMessageFailed(WorkerMessageFailedEvent $event): void
    {
        throw new LogicException('not implemented');
    }
}
