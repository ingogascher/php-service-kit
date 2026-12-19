<?php

declare(strict_types=1);

namespace Ingogascher\PhpServiceKit\Messaging;

use Override;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use SensitiveParameter;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;
use Symfony\Component\Messenger\Transport\TransportFactoryInterface;
use Symfony\Component\Messenger\Transport\TransportInterface;

/**
 * The transport of the kit for a DSN registry+amqp://<service>:<password>@<host>:<port>/<vhost>: the user is the
 * service's own RabbitMQ user and its name in the registry. It receives the subscriptions of the bundle from their
 * queues (<service>.<event>), publishes to the events exchange with confirms and declares nothing.
 *
 * @implements TransportFactoryInterface<TransportInterface>
 */
final readonly class RegistryTransportFactory implements TransportFactoryInterface
{
    /**
     * @param ContainerInterface $decoders the EventDecoder of each subscribed event, by event name
     * @param list<string>       $events   the subscribed events
     */
    public function __construct(
        private ContainerInterface $decoders,
        private array $events,
        private int $prefetch,
        private int $reconnectIntervalMs,
        private float $confirmTimeout,
        private LoggerInterface $logger,
    ) {
    }

    /** @param array<array-key, mixed> $options */
    #[Override]
    public function createTransport(
        #[SensitiveParameter] string $dsn,
        #[SensitiveParameter] array $options,
        SerializerInterface $serializer,
    ): TransportInterface {
        $registry = RegistryDsn::parse($dsn);
        $queues = [];
        foreach ($this->events as $event) {
            $queues[Topology::queue($registry->service, $event)] = $event;
        }
        $options['confirm_timeout'] = $this->confirmTimeout;
        $events = $registry->connectionTo(
            Topology::EVENTS_EXCHANGE,
            array_keys($queues),
            [...$options, 'prefetch_count' => $this->prefetch],
        );
        $retry = $registry->connectionTo(Topology::RETRY_EXCHANGE, [], $options);
        $decoder = new DeliveryDecoder($queues, $this->decoders, $this->logger);

        return new RegistryTransport(
            new EventReceiver($events, $decoder, $this->reconnectIntervalMs, $this->logger),
            new EventPublisher($registry->service, $events, $retry, $this->logger),
        );
    }

    /** @param array<array-key, mixed> $options */
    #[Override]
    public function supports(#[SensitiveParameter] string $dsn, #[SensitiveParameter] array $options): bool
    {
        return str_starts_with($dsn, RegistryDsn::SCHEME . '://')
            || str_starts_with($dsn, RegistryDsn::SCHEME . 's://');
    }
}
