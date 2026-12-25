<?php

declare(strict_types=1);

namespace Ingogascher\PhpServiceKit\Messaging;

use AMQPEnvelope;
use DateTimeImmutable;
use LogicException;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Bridge\Amqp\Transport\AmqpReceivedStamp;
use Symfony\Component\Messenger\Envelope;
use Throwable;

/**
 * Turns a delivery from a queue into the message of the service: the subscription of the queue names the event, its
 * EventDecoder builds the message. The envelope keeps the stamps of the delivery and gets a ReceivedEventStamp.
 *
 * @internal
 */
final readonly class DeliveryDecoder
{
    /**
     * @param array<string, string> $events   the subscribed event of each queue, by queue name
     * @param ContainerInterface    $decoders the EventDecoder of each subscribed event, by event name
     */
    public function __construct(
        private array $events,
        private ContainerInterface $decoders,
        private LoggerInterface $logger,
    ) {
    }

    /** The envelope of a delivery for its handlers; null when it is unreadable (logged — the caller rejects it). */
    public function decode(Envelope $delivery): ?Envelope
    {
        $stamp = $delivery->last(AmqpReceivedStamp::class) ?? throw new LogicException('no AmqpReceivedStamp');
        $amqp = $stamp->getAmqpEnvelope();
        $queue = $stamp->getQueueName();
        $event = $this->events[$queue] ?? throw new LogicException("no subscription for the queue $queue");
        $timestamp = $amqp->getTimestamp();
        $received = new ReceivedEvent(
            $event,
            (string) $amqp->getMessageId(),
            $timestamp === null ? null : new DateTimeImmutable('@' . $timestamp),
            self::attemptOf($queue, $amqp->getHeaders()),
            $amqp->getBody(),
        );
        try {
            /** @var EventDecoder $decoder */
            $decoder = $this->decoders->get($event);
            $message = $decoder->decode($received);
        } catch (Throwable $e) {
            // Unreadable, or the decoder of the service broke (a missing decoder, a schema library, a TypeError): the
            // same event would break it again, so it goes to the dead-letter queue instead of stopping the worker.
            $this->logger->error(
                'event {event} {messaging.message.id} is unreadable; moved to the dead-letter queue: {error}',
                [
                    'event.name' => 'messaging.dead_lettered',
                    'event' => $event,
                    'messaging.message.id' => $received->id,
                    'messaging.destination.name' => $queue,
                    'attempt' => $received->attempt,
                    'error' => $e->getMessage(),
                ],
            );

            return null;
        }
        $stamps = array_merge(...array_values($delivery->all()));

        $stamps[] = new ReceivedEventStamp($event, $received->id, $received->attempt, $queue, self::senderOf($amqp));

        return new Envelope($message, $stamps);
    }

    /**
     * The service that sent the event: the user_id of the message, which RabbitMQ checks against the user of the
     * connection, for a retry the header the consumer noted it in; null when the message names none.
     */
    private static function senderOf(AMQPEnvelope $amqp): ?string
    {
        $userId = (string) $amqp->getUserId();
        if ($userId !== '') {
            return $userId;
        }
        $sender = $amqp->getHeaders()[Topology::SENDER_HEADER] ?? null;

        return is_string($sender) ? $sender : null;
    }

    /**
     * The attempt of a delivery from the queue: the header x-attempt of a retry, 1 for a new event. An event RabbitMQ
     * dead-lettered from this very queue (x-death names it) was given back from the dead-letter queue: it starts again.
     *
     * @param array<string, mixed> $headers
     */
    private static function attemptOf(string $queue, array $headers): int
    {
        foreach ((array) ($headers['x-death'] ?? []) as $death) {
            if (is_array($death) && ($death['queue'] ?? null) === $queue) {
                return 1;
            }
        }
        $attempt = $headers[Topology::ATTEMPT_HEADER] ?? null;

        return is_int($attempt) && $attempt > 0 ? $attempt : 1;
    }
}
