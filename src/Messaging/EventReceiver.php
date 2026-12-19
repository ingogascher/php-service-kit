<?php

declare(strict_types=1);

namespace Ingogascher\PhpServiceKit\Messaging;

use AMQPException;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Bridge\Amqp\Transport\AmqpReceivedStamp;
use Symfony\Component\Messenger\Bridge\Amqp\Transport\AmqpReceiver;
use Symfony\Component\Messenger\Bridge\Amqp\Transport\Connection;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\TransportException;
use Throwable;

/**
 * Receives the subscriptions of a service from their queues with a consumer of bounded prefetch and acknowledges after
 * the handler. A lost connection is logged per failed attempt and tried again after the interval; an acknowledgement
 * lost with the connection is logged, RabbitMQ delivers the event again.
 *
 * @internal
 */
final readonly class EventReceiver
{
    private const int MICROSECONDS_PER_MS = 1000;

    private AmqpReceiver $receiver;

    public function __construct(
        private Connection $connection,
        private DeliveryDecoder $decoder,
        private int $reconnectIntervalMs,
        private LoggerInterface $logger,
    ) {
        $this->receiver = new AmqpReceiver($connection, new UndecodedSerializer());
    }

    /** @return list<Envelope> the readable deliveries; an unreadable one is rejected into the dead-letter queue */
    public function get(int $fetchSize): array
    {
        try {
            /** @psalm-suppress TooManyArguments the fetch size is a parameter of get() Messenger 8 still comments out */
            $deliveries = iterator_to_array($this->receiver->get($fetchSize), false);
        } catch (TransportException $e) {
            $this->logger->error('connecting to RabbitMQ failed; next attempt in {retry_in_ms} ms: {error}', [
                'event.name' => 'messaging.connection_failed',
                'retry_in_ms' => $this->reconnectIntervalMs,
                'error' => $e->getMessage(),
            ]);
            $this->close();
            usleep($this->reconnectIntervalMs * self::MICROSECONDS_PER_MS);

            return [];
        }
        $envelopes = [];
        foreach ($deliveries as $delivery) {
            $envelope = $this->decoder->decode($delivery);
            if ($envelope === null) {
                $this->reject($delivery);
                continue;
            }
            $envelopes[] = $envelope;
        }

        return $envelopes;
    }

    public function ack(Envelope $envelope): void
    {
        try {
            $this->receiver->ack($envelope);
        } catch (TransportException $e) {
            $this->lostWithTheConnection($envelope, 'acknowledgement', $e);
        }
    }

    /** Rejects into the dead-letter queue; an event marked with RedeliverStamp goes back to its queue instead. */
    public function reject(Envelope $envelope): void
    {
        try {
            if ($envelope->last(RedeliverStamp::class) === null) {
                $this->receiver->reject($envelope);

                return;
            }
            $stamp = $envelope->last(AmqpReceivedStamp::class);
            if ($stamp !== null) {
                $this->connection->nack($stamp->getAmqpEnvelope(), $stamp->getQueueName(), AMQP_REQUEUE);
            }
        } catch (TransportException | AMQPException $e) {
            $this->lostWithTheConnection($envelope, 'rejection', $e);
        }
    }

    public function keepalive(Envelope $envelope, ?int $seconds): void
    {
        $this->receiver->keepalive($envelope, $seconds);
    }

    /** Closes the connection; the next call connects again. */
    public function close(): void
    {
        try {
            $this->connection->close();
        } catch (AMQPException) {
            $this->connection->clear();
        }
    }

    private function lostWithTheConnection(Envelope $envelope, string $what, Throwable $e): void
    {
        $received = $envelope->last(ReceivedEventStamp::class);
        $this->logger->error(
            '{what} of event {event} {messaging.message.id} lost with the connection; '
            . 'RabbitMQ delivers it again: {error}',
            [
                'event.name' => 'messaging.connection_lost',
                'what' => $what,
                'event' => $received?->event,
                'messaging.message.id' => $received?->id,
                'error' => $e->getMessage(),
            ],
        );
        $this->close();
    }
}
