<?php

declare(strict_types=1);

namespace Ingogascher\PhpServiceKit\Tests\Integration\Messaging;

use Ingogascher\PhpServiceKit\Messaging\PublishableEvent;
use Ingogascher\PhpServiceKit\PhpServiceKitBundle;
use Override;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpKernel\Bundle\BundleInterface;
use Symfony\Component\HttpKernel\Kernel;

/**
 * A service as the kit expects it: Messenger (its bundle comes with FrameworkBundle) with one transport of the kit
 * (DSN in KIT_TEST_DSN) for the event of the test registry, its decoder and the test handler, the plan with short
 * waits. Log, records and release file of the test come from KIT_TEST_LOG, KIT_TEST_RECORDS, KIT_TEST_RELEASE.
 */
final class MessagingKernel extends Kernel
{
    public const string TRANSPORT = 'events';
    public const string EVENT = 'kit.test_event.v1';
    public const int FIRST_WAIT_MS = 200;

    /** @return iterable<BundleInterface> */
    #[Override]
    public function registerBundles(): iterable
    {
        return [new FrameworkBundle(), new PhpServiceKitBundle()];
    }

    #[Override]
    public function registerContainerConfiguration(LoaderInterface $loader): void
    {
        $loader->load(static function (ContainerBuilder $container): void {
            $container->loadFromExtension('framework', ['secret' => 'php-service-kit-test', 'test' => true]);
            $container->loadFromExtension('messenger', [
                'transports' => [self::TRANSPORT => '%env(KIT_TEST_DSN)%'],
                'routing' => [PublishableEvent::class => self::TRANSPORT],
            ]);
            $container->loadFromExtension('php_service_kit', [
                'messaging' => [
                    'subscriptions' => [self::EVENT => TestEventDecoder::class],
                    'retry' => ['first_wait_ms' => self::FIRST_WAIT_MS],
                    'reconnect_interval_ms' => 200,
                ],
            ]);
            $container->register(TestEventDecoder::class, TestEventDecoder::class)
                ->setArguments(['%kernel.project_dir%/tests/Integration/Messaging/registry/events']);
            $container->register(TestEventHandler::class, TestEventHandler::class)
                ->setArguments(['%env(KIT_TEST_RECORDS)%', '%env(KIT_TEST_RELEASE)%'])
                ->addTag('messenger.message_handler');
            $container->register('logger', JsonLinesLogger::class)->setArguments(['%env(KIT_TEST_LOG)%']);
        });
    }

    #[Override]
    public function getProjectDir(): string
    {
        return dirname(__DIR__, 3);
    }

    #[Override]
    public function getCacheDir(): string
    {
        // a container of its own per process: one cached from an earlier run would skip the bundle's code
        return sys_get_temp_dir() . '/php-service-kit/messaging-cache/' . $this->environment . '/' . getmypid();
    }

    #[Override]
    public function getLogDir(): string
    {
        return sys_get_temp_dir() . '/php-service-kit/messaging-log';
    }
}
