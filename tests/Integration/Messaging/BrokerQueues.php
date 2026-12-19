<?php

declare(strict_types=1);

namespace Ingogascher\PhpServiceKit\Tests\Integration\Messaging;

use AMQPChannel;
use AMQPConnection;
use AMQPEnvelope;
use AMQPExchange;
use AMQPQueue;
use Ingogascher\PhpServiceKit\Messaging\Topology;

/** The queues of the throwaway RabbitMQ as its administrator sees them over AMQP: publish like a service, look. */
final class BrokerQueues
{
    private const int PERSISTENT = 2;

    private ?AMQPChannel $channel = null;

    public function __construct(private readonly BrokerSettings $settings)
    {
    }

    /** Puts the body of the event on the events exchange the way another service sends it. */
    public function publish(string $event, string $body, string $messageId): void
    {
        $exchange = new AMQPExchange($this->channel());
        $exchange->setName(Topology::EVENTS_EXCHANGE);
        $exchange->publish($body, $event, AMQP_NOPARAM, [
            'message_id' => $messageId,
            'type' => $event,
            'timestamp' => time(),
            'delivery_mode' => self::PERSISTENT,
            'content_type' => 'application/json',
        ]);
    }

    /** Puts a filler message straight into the queue (default exchange), whatever it holds. */
    public function putFiller(string $queue): void
    {
        $exchange = new AMQPExchange($this->channel());
        $exchange->setName('');
        $exchange->publish('filler', $queue);
    }

    /** How many messages wait in the queue, ready to be delivered (passive declare). */
    public function ready(string $queue): int
    {
        return $this->declarePassive($queue)->declareQueue();
    }

    /** The next message of the queue, taken out of it; null when it is empty. */
    public function take(string $queue): ?AMQPEnvelope
    {
        $message = $this->declarePassive($queue)->get(AMQP_AUTOACK);

        return $message instanceof AMQPEnvelope ? $message : null;
    }

    /** @param list<string> $queues */
    public function purge(array $queues): void
    {
        foreach ($queues as $queue) {
            $this->declarePassive($queue)->purge();
        }
    }

    /** A queue of the administrator that receives every event on the events exchange. */
    public function tap(): AMQPQueue
    {
        $queue = new AMQPQueue($this->channel());
        $queue->setFlags(AMQP_EXCLUSIVE | AMQP_AUTODELETE);
        $queue->declareQueue();
        $queue->bind(Topology::EVENTS_EXCHANGE, '#');

        return $queue;
    }

    public function close(): void
    {
        $this->channel?->getConnection()->disconnect();
        $this->channel = null;
    }

    private function declarePassive(string $queue): AMQPQueue
    {
        $amqpQueue = new AMQPQueue($this->channel());
        $amqpQueue->setName($queue);
        $amqpQueue->setFlags(AMQP_PASSIVE);

        return $amqpQueue;
    }

    private function channel(): AMQPChannel
    {
        if ($this->channel === null || !$this->channel->isConnected()) {
            $connection = new AMQPConnection([
                'host' => $this->settings->host,
                'port' => BrokerSettings::AMQP_PORT,
                'login' => $this->settings->adminUser,
                'password' => $this->settings->adminPassword,
            ]);
            $connection->connect();
            $this->channel = new AMQPChannel($connection);
        }

        return $this->channel;
    }
}
