<?php

declare(strict_types=1);

namespace Ingogascher\PhpServiceKit\Tests\Messaging;

use Ingogascher\PhpServiceKit\Messaging\DeliveryDecoder;
use Ingogascher\PhpServiceKit\Messaging\EventPublisher;
use Ingogascher\PhpServiceKit\Messaging\EventReceiver;
use Ingogascher\PhpServiceKit\Messaging\RegistryTransport;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Messenger\Bridge\Amqp\Transport\Connection;

/** The receivers of the worker: the transport of the kit as receiver `events`. */
final class RegistryReceivers
{
    public const string RECEIVER = 'events';
    private const int RECONNECT_INTERVAL_MS = 1000;

    /** @param Connection $connection a stub accepts every publication */
    public static function onConnection(Connection $connection): ContainerInterface
    {
        $logger = new NullLogger();
        $transport = new RegistryTransport(
            new EventReceiver(
                $connection,
                new DeliveryDecoder([], new ServiceLocator([]), $logger),
                self::RECONNECT_INTERVAL_MS,
                $logger,
            ),
            new EventPublisher('kit-test', $connection, $connection, $logger),
        );

        return new ServiceLocator([self::RECEIVER => static fn (): RegistryTransport => $transport]);
    }
}
