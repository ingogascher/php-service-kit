<?php

declare(strict_types=1);

namespace Ingogascher\PhpServiceKit\Messaging;

use SensitiveParameter;
use Symfony\Component\Messenger\Bridge\Amqp\Transport\Connection;
use Symfony\Component\Messenger\Exception\InvalidArgumentException;

/**
 * The DSN registry+amqp://<service>:<password>@<host>:<port>/<vhost> (or registry+amqps://): the user is the service's
 * own RabbitMQ user and its name in the registry; the rest is the AMQP DSN of its connections.
 *
 * @internal
 */
final readonly class RegistryDsn
{
    public const string SCHEME = 'registry+amqp';

    private function __construct(
        public string $service,
        #[SensitiveParameter] private string $amqpDsn,
    ) {
    }

    public static function parse(#[SensitiveParameter] string $dsn): self
    {
        $user = parse_url($dsn, PHP_URL_USER);
        if (!str_starts_with($dsn, self::SCHEME) || !is_string($user) || $user === '') {
            throw new InvalidArgumentException('the DSN of the registry transport names no user (the service)');
        }

        return new self(rawurldecode($user), 'amqp' . substr($dsn, strlen(self::SCHEME)));
    }

    /**
     * A connection to the exchange that declares nothing: rabbitmq-setup has built the topology, and the service's
     * user may not declare anything.
     *
     * @param array<array-key, mixed> $options the options of the transport and of this connection
     * @param list<string>         $queues  the queues the connection receives from
     */
    public function connectionTo(string $exchange, array $queues, array $options): Connection
    {
        unset($options['transport_name']);

        return Connection::fromDsn($this->amqpDsn, [
            ...$options,
            'auto_setup' => false,
            'connection_name' => $this->service,
            'exchange' => ['name' => $exchange, 'type' => 'topic'],
            'queues' => array_fill_keys($queues, []),
        ]);
    }
}
