<?php

declare(strict_types=1);

namespace Ingogascher\PhpServiceKit;

use Ingogascher\PhpServiceKit\Messaging\BuiltInRetryOutsideTheRegistry;
use Ingogascher\PhpServiceKit\Messaging\ReceivedEventTrace;
use Ingogascher\PhpServiceKit\Messaging\RegistryTransportFactory;
use Ingogascher\PhpServiceKit\Messaging\RetryAfterPlan;
use Ingogascher\PhpServiceKit\Messaging\RetryPlan;
use Ingogascher\PhpServiceKit\Observability\LogContractFormatter;
use Override;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\Argument\ServiceLocatorArgument;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;

/**
 * Das Bundle des Kits: ein Service bindet es in config/bundles.php ein. `php_service_kit.messaging` schaltet das
 * Messaging ein — Events nach der Registry über RabbitMQ, der Trace einer Nachricht läuft im Worker weiter (README,
 * *Messaging*). Der Formatter `LogContractFormatter` für Monolog steht immer bereit (README, *Observability*).
 */
final class PhpServiceKitBundle extends AbstractBundle
{
    /**
     * @psalm-suppress InvalidTemplateParam, PossiblyUndefinedMethod psalm reads the root node of Symfony's docblock as
     *     a scalar node; phpstan and the runtime see the array node
     */
    #[Override]
    public function configure(DefinitionConfigurator $definition): void
    {
        $definition->rootNode()
            ->children()
                ->arrayNode('messaging')
                    ->info('Events after the registry over RabbitMQ: transport registry+amqp://, retries by plan')
                    ->canBeEnabled()
                    ->children()
                        ->arrayNode('subscriptions')
                            ->info('Event name of the registry => service id of its EventDecoder')
                            ->useAttributeAsKey('event')
                            ->normalizeKeys(false)
                            ->scalarPrototype()->cannotBeEmpty()->end()
                        ->end()
                        ->arrayNode('retry')
                            ->info('A plan may wait shorter than the standard plan of the setup, never longer')
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->integerNode('first_wait_ms')
                                    ->min(1)->max(RetryPlan::STANDARD_FIRST_WAIT_MS)
                                    ->defaultValue(RetryPlan::STANDARD_FIRST_WAIT_MS)
                                ->end()
                                ->integerNode('attempts')
                                    ->min(1)->max(RetryPlan::STANDARD_ATTEMPTS)
                                    ->defaultValue(RetryPlan::STANDARD_ATTEMPTS)
                                ->end()
                            ->end()
                        ->end()
                        ->integerNode('prefetch')
                            ->info('Unacknowledged events per queue at most')
                            ->min(1)->max(10)->defaultValue(10)
                        ->end()
                        ->integerNode('reconnect_interval_ms')
                            ->info('Wait between two attempts to connect')
                            ->min(1)->defaultValue(5000)
                        ->end()
                        ->floatNode('confirm_timeout')
                            ->info('Seconds a publish waits for the confirmation of RabbitMQ')
                            ->min(0.001)->defaultValue(10.0)
                        ->end()
                    ->end()
                ->end()
            ->end();
    }

    /**
     * With messaging on, Messenger handles a redelivered event again instead of rejecting it: RabbitMQ redelivers what
     * a broken connection left unacknowledged, and the delivery limit of the registry's queues ends a redelivery loop
     * in the dead-letter queue (go-service-kit does the same).
     */
    #[Override]
    public function prependExtension(ContainerConfigurator $configurator, ContainerBuilder $container): void
    {
        if (self::messagingEnabled($container->getExtensionConfig('php_service_kit'))) {
            $container->prependExtensionConfig('messenger', ['reject_redelivered_messages' => false]);
        }
    }

    /** @param array<array-key, mixed> $config */
    #[Override]
    public function loadExtension(array $config, ContainerConfigurator $configurator, ContainerBuilder $container): void
    {
        $container->register(LogContractFormatter::class, LogContractFormatter::class);

        /**
         * @var array{enabled: bool, subscriptions: array<string, string>, prefetch: int, reconnect_interval_ms: int,
         *     retry: array{first_wait_ms: int, attempts: int}, confirm_timeout: float} $messaging
         */
        $messaging = $config['messaging'];
        if (!$messaging['enabled']) {
            return;
        }
        $logger = new Reference('logger');

        $container->register(RetryPlan::class, RetryPlan::class)
            ->setArguments([$messaging['retry']['first_wait_ms'], $messaging['retry']['attempts']]);

        $container->register(RegistryTransportFactory::class, RegistryTransportFactory::class)
            ->setArguments([
                new ServiceLocatorArgument(array_map(
                    static fn (string $decoder): Reference => new Reference($decoder),
                    $messaging['subscriptions'],
                )),
                array_keys($messaging['subscriptions']),
                $messaging['prefetch'],
                $messaging['reconnect_interval_ms'],
                $messaging['confirm_timeout'],
                $logger,
            ])
            ->addTag('messenger.transport_factory')
            ->addTag('monolog.logger', ['channel' => 'messaging']);

        $container->register(RetryAfterPlan::class, RetryAfterPlan::class)
            ->setArguments([new Reference('messenger.receiver_locator'), new Reference(RetryPlan::class), $logger])
            ->addTag('kernel.event_subscriber')
            ->addTag('monolog.logger', ['channel' => 'messaging']);

        $container->register(ReceivedEventTrace::class, ReceivedEventTrace::class)
            ->addTag('kernel.event_subscriber');

        $container->register(BuiltInRetryOutsideTheRegistry::class, BuiltInRetryOutsideTheRegistry::class)
            ->setDecoratedService(
                'messenger.retry.send_failed_message_for_retry_listener',
                null,
                0,
                ContainerInterface::IGNORE_ON_INVALID_REFERENCE,
            )
            ->setArguments([new Reference(BuiltInRetryOutsideTheRegistry::class . '.inner')]);
    }

    /** @param array<array-key, mixed> $configs the configs of the bundle, before they are merged */
    private static function messagingEnabled(array $configs): bool
    {
        $enabled = false;
        foreach ($configs as $config) {
            $messaging = is_array($config) ? ($config['messaging'] ?? null) : null;
            if ($messaging !== null) {
                $enabled = !in_array($messaging, [false, ['enabled' => false]], true);
            }
        }

        return $enabled;
    }
}
