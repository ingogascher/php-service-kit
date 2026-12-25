<?php

declare(strict_types=1);

namespace Ingogascher\PhpServiceKit\Messaging;

use AMQPEnvelope;
use AMQPException;
use OpenTelemetry\API\Trace\StatusCode;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Bridge\Amqp\Transport\AmqpStamp;
use Symfony\Component\Messenger\Bridge\Amqp\Transport\Connection;
use Symfony\Component\Messenger\Exception\TransportException;

/**
 * Publishes with publisher confirms: a new event to the events exchange (routing key and type its name), a failed
 * received event unchanged to events.retry (routing key the wait queue of its next attempt). Without a confirmation
 * of RabbitMQ the caller gets a TransportException.
 *
 * @internal
 */
final readonly class EventPublisher
{
    private const int PERSISTENT = 2;

    private const string CONTENT_TYPE = 'application/json';

    /** Headers RabbitMQ sets on a dead-lettered message; a retry leaves them behind (as go-service-kit does). */
    private const array BROKER_HEADERS = [
        'x-death', 'x-first-death-exchange', 'x-first-death-queue', 'x-first-death-reason',
        'x-last-death-exchange', 'x-last-death-queue', 'x-last-death-reason', 'x-delivery-count',
    ];

    public function __construct(
        private string $service,
        private Connection $events,
        private Connection $retry,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Sends the event in a span `send <event>` in the trace of the running request or handler, without one in a new
     * trace; the header traceparent carries it to the receivers.
     *
     * @throws TransportException when RabbitMQ does not confirm the event; a log line names name and ID
     */
    public function publish(PublishableEvent $event): void
    {
        $attributes = [
            'message_id' => $event->eventId(),
            'type' => $event->eventName(),
            'timestamp' => $event->occurredAt()->getTimestamp(),
            'delivery_mode' => self::PERSISTENT,
            'content_type' => self::CONTENT_TYPE,
            'user_id' => $this->service,
        ];
        $span = EventSpan::startSending($event);
        try {
            $stamp = new AmqpStamp($event->eventName(), AMQP_NOPARAM, $attributes);
            $this->events->publish($event->body(), EventSpan::headersOf($span), 0, $stamp);
        } catch (TransportException | AMQPException $e) {
            $span->setStatus(StatusCode::STATUS_ERROR, $e::class);
            $this->logger->error('event {event} {messaging.message.id} not sent: {error}', [
                'event.name' => 'messaging.publish_failed',
                'event' => $event->eventName(),
                'messaging.message.id' => $event->eventId(),
                'messaging.destination.name' => Topology::EVENTS_EXCHANGE,
                'error' => $e->getMessage(),
            ]);
            $message = sprintf('event %s %s not sent: %s', $event->eventName(), $event->eventId(), $e->getMessage());
            throw new TransportException($message, 0, $e);
        } finally {
            $span->end();
        }
    }

    /**
     * Hands the received event unchanged to the wait queue of the attempt, with x-attempt, the wait as
     * expiration and its sender in x-sender.
     *
     * @throws TransportException when RabbitMQ does not confirm it
     */
    public function publishForRetry(
        AMQPEnvelope $amqp,
        ReceivedEventStamp $received,
        int $attempt,
        int $waitMs,
    ): void {
        $headers = array_diff_key($amqp->getHeaders(), array_flip(self::BROKER_HEADERS));
        $headers[Topology::ATTEMPT_HEADER] = $attempt;
        if ($received->sender !== null) {
            $headers[Topology::SENDER_HEADER] = $received->sender;
        }
        $attributes = [
            'message_id' => $received->id,
            'type' => $received->event,
            'delivery_mode' => self::PERSISTENT,
            'content_type' => $amqp->getContentType() ?: self::CONTENT_TYPE,
            'expiration' => (string) $waitMs,
        ];
        if ($amqp->getTimestamp() !== null) {
            $attributes['timestamp'] = $amqp->getTimestamp();
        }
        $waitQueue = Topology::waitQueue($this->service, $received->event, $attempt);
        try {
            $stamp = new AmqpStamp($waitQueue, AMQP_NOPARAM, $attributes);
            $this->retry->publish($amqp->getBody(), $headers, 0, $stamp);
        } catch (AMQPException $e) {
            throw new TransportException($e->getMessage(), 0, $e);
        }
    }
}
