<?php

declare(strict_types=1);

namespace Ingogascher\PhpServiceKit\Tests\Integration\Messaging;

use Ingogascher\PhpServiceKit\Messaging\Topology;
use RuntimeException;

/**
 * The throwaway RabbitMQ of the integration tests (make test-integration starts it and builds its topology with
 * rabbitmq-setup from the test registry): where it is, its administrator and the password of kit-test, the service
 * of the test registry with its own user that may create nothing.
 */
final readonly class BrokerSettings
{
    public const string SERVICE = 'kit-test';
    public const int AMQP_PORT = 5672;

    private function __construct(
        public string $host,
        public string $adminUser,
        public string $adminPassword,
        public string $servicePassword,
    ) {
    }

    /** The broker make test-integration started (KIT_RABBITMQ_*). */
    public static function fromEnvironment(): self
    {
        $setting = static fn (string $name): string => (string) getenv($name) !== ''
            ? (string) getenv($name)
            : throw new RuntimeException("$name is not set — run the tests through make test-integration");

        return new self(
            $setting('KIT_RABBITMQ_HOST'),
            $setting('KIT_RABBITMQ_ADMIN_USER'),
            $setting('KIT_RABBITMQ_ADMIN_PASSWORD'),
            $setting('KIT_RABBITMQ_PASSWORD'),
        );
    }

    /** The DSN of kit-test for the transport of the kit. */
    public function serviceDsn(): string
    {
        return sprintf(
            'registry+amqp://%s:%s@%s:%d/%%2f',
            self::SERVICE,
            rawurlencode($this->servicePassword),
            $this->host,
            self::AMQP_PORT,
        );
    }

    /** The queue of kit-test for the event. */
    public static function queue(string $event): string
    {
        return Topology::queue(self::SERVICE, $event);
    }

    /** The dead-letter queue of kit-test for the event. */
    public static function deadLetterQueue(string $event): string
    {
        return Topology::deadLetterQueue(self::SERVICE, $event);
    }

    /**
     * The queue of kit-test for the event, its dead-letter queue and its wait queues.
     *
     * @return list<string>
     */
    public static function queuesOf(string $event): array
    {
        $waits = array_map(
            static fn (int $attempt): string => Topology::waitQueue(self::SERVICE, $event, $attempt),
            range(2, 5),
        );

        return [self::queue($event), self::deadLetterQueue($event), ...$waits];
    }
}
