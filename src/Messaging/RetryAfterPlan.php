<?php

declare(strict_types=1);

namespace Ingogascher\PhpServiceKit\Messaging;

use Override;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\Exception\WrappedExceptionsInterface;
use Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp;
use Throwable;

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
        private LoggerInterface $logger,
    ) {
    }

    #[Override]
    public static function getSubscribedEvents(): array
    {
        return [WorkerMessageFailedEvent::class => ['onMessageFailed', 100]];
    }

    public function onMessageFailed(WorkerMessageFailedEvent $event): void
    {
        $envelope = $event->getEnvelope();
        $received = $envelope->last(ReceivedEventStamp::class);
        $transport = $this->transportOf($event->getReceiverName());
        if ($received === null || $transport === null) {
            return;
        }
        $error = $event->getThrowable();
        $context = self::context($received, $error);
        if (self::unreadable($error) || $received->attempt >= $this->plan->attempts()) {
            $this->logger->error(
                'event {event} {messaging.message.id} moved to the dead-letter queue after attempt {attempt}',
                ['event.name' => 'messaging.dead_lettered'] + $context,
            );
            $this->keepFromFailureTransport($event);

            return;
        }
        $next = $received->attempt + 1;
        $waitMs = $this->plan->waitBeforeAttemptMs($next);
        try {
            $transport->sendForRetry($envelope, $next, $waitMs);
        } catch (TransportException $e) {
            $this->logger->error(
                'event {event} {messaging.message.id} could not wait for its retry; '
                . 'RabbitMQ delivers it again: {error}',
                ['event.name' => 'messaging.retry_failed', 'error' => $e->getMessage()] + $context,
            );
            $event->addStamps(new RedeliverStamp());
            $this->keepFromFailureTransport($event);

            return;
        }
        $this->logger->warning(
            'processing of event {event} {messaging.message.id} failed in attempt {attempt}; '
            . 'attempt {next_attempt} in {retry_in_ms} ms',
            ['event.name' => 'messaging.retry_scheduled', 'next_attempt' => $next, 'retry_in_ms' => $waitMs] + $context,
        );
        $event->setForRetry();
    }

    /**
     * The dead-letter queue or RabbitMQ holds the event: a failure_transport of the service must not get a copy too
     * (Messenger's SendFailedMessageToFailureTransportListener skips envelopes with this stamp).
     */
    private function keepFromFailureTransport(WorkerMessageFailedEvent $event): void
    {
        $event->addStamps(new SentToFailureTransportStamp($event->getReceiverName()));
    }

    private function transportOf(string $name): ?RegistryTransport
    {
        $transport = $this->receivers->has($name) ? $this->receivers->get($name) : null;

        return $transport instanceof RegistryTransport ? $transport : null;
    }

    /**
     * What a log line about the failed event names — never its content; the cause under the PSR-3 key `exception`
     * (LogContractFormatter puts it into the exception fields of the log contract).
     *
     * @return array<string, int|string|Throwable>
     */
    private static function context(ReceivedEventStamp $received, Throwable $error): array
    {
        $cause = $error instanceof WrappedExceptionsInterface
            ? (array_values($error->getWrappedExceptions())[0] ?? $error)
            : $error;

        return [
            'event' => $received->event,
            'messaging.message.id' => $received->id,
            'messaging.destination.name' => $received->queue,
            'attempt' => $received->attempt,
            'exception' => $cause,
        ];
    }

    private static function unreadable(Throwable $error): bool
    {
        return $error instanceof UnreadableEventException
            || ($error instanceof WrappedExceptionsInterface
                && $error->getWrappedExceptions(UnreadableEventException::class, true) !== []);
    }
}
