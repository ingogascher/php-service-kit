<?php

declare(strict_types=1);

namespace Ingogascher\PhpServiceKit\Messaging;

use LogicException;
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
    public const string SCHEME = 'registry+amqp';

    /**
     * @param ContainerInterface $decoders the EventDecoder of each subscribed event, by event name
     * @param list<string>       $events   the subscribed events
     */
    public function __construct(
        private ContainerInterface $decoders,
        private array $events,
        private RetryPlan $plan,
        private int $prefetch,
        private int $reconnectIntervalMs,
        private float $confirmTimeout,
        private ?LoggerInterface $logger,
    ) {
    }

    #[Override]
    public function createTransport(
        #[SensitiveParameter] string $dsn,
        #[SensitiveParameter] array $options,
        SerializerInterface $serializer,
    ): TransportInterface {
        throw new LogicException('not implemented');
    }

    #[Override]
    public function supports(#[SensitiveParameter] string $dsn, #[SensitiveParameter] array $options): bool
    {
        return str_starts_with($dsn, self::SCHEME . '://') || str_starts_with($dsn, 'registry+amqps://');
    }
}
