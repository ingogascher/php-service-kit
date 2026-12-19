<?php

declare(strict_types=1);

namespace Ingogascher\PhpServiceKit\Messaging;

use LogicException;
use Override;
use Symfony\Component\Messenger\Bridge\Amqp\Transport\AmqpReceivedStamp;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Symfony\Component\Messenger\Transport\CloseableTransportInterface;
use Symfony\Component\Messenger\Transport\Receiver\ConnectionKeepaliveReceiverInterface;
use Symfony\Component\Messenger\Transport\TransportInterface;

/**
 * The transport of one service (RegistryTransportFactory): it receives the subscriptions of the service from their
 * queues (EventReceiver) and publishes its events with confirms (EventPublisher); it declares nothing.
 */
final readonly class RegistryTransport implements
    TransportInterface,
    ConnectionKeepaliveReceiverInterface,
    CloseableTransportInterface
{
    public function __construct(
        private EventReceiver $receiver,
        private EventPublisher $publisher,
    ) {
    }

    /** @return iterable<Envelope> */
    #[Override]
    public function get(/* int $fetchSize = 1 */): iterable
    {
        return $this->receiver->get(\func_num_args() > 0 ? max(1, (int) func_get_arg(0)) : 1);
    }

    #[Override]
    public function ack(Envelope $envelope): void
    {
        $this->receiver->ack($envelope);
    }

    #[Override]
    public function reject(Envelope $envelope): void
    {
        $this->receiver->reject($envelope);
    }

    #[Override]
    public function keepalive(Envelope $envelope, ?int $seconds = null): void
    {
        $this->receiver->keepalive($envelope, $seconds);
    }

    /** Publishes the event to the events exchange and waits for the confirmation. */
    #[Override]
    public function send(Envelope $envelope): Envelope
    {
        $event = $envelope->getMessage();
        if (!$event instanceof PublishableEvent) {
            $message = sprintf('%s sends only a %s, not a %s', self::class, PublishableEvent::class, $event::class);
            throw new LogicException($message);
        }
        $this->publisher->publish($event);

        return $envelope->with(new TransportMessageIdStamp($event->eventId()));
    }

    /**
     * Hands a received event unchanged to the wait queue of the attempt on events.retry.
     *
     * @throws TransportException when RabbitMQ does not confirm it
     */
    public function sendForRetry(Envelope $envelope, int $attempt, int $waitMs): void
    {
        $this->publisher->publishForRetry(
            ($envelope->last(AmqpReceivedStamp::class) ?? throw new LogicException('no AmqpReceivedStamp'))
                ->getAmqpEnvelope(),
            $envelope->last(ReceivedEventStamp::class) ?? throw new LogicException('no ReceivedEventStamp'),
            $attempt,
            $waitMs,
        );
    }

    #[Override]
    public function close(): void
    {
        $this->receiver->close();
    }
}
