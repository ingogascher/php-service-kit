<?php

declare(strict_types=1);

namespace Ingogascher\PhpServiceKit\Tests\Kernel;

use Ingogascher\PhpServiceKit\PhpServiceKitBundle;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\HttpKernel\Bundle\BundleInterface;
use Symfony\Component\HttpKernel\Kernel;

/** Ein Kernel nur mit dem Bundle des Kits; Cache und Logs im temporären Verzeichnis, nie im Arbeitsbaum. */
final class TestKernel extends Kernel
{
    /** @return iterable<BundleInterface> */
    public function registerBundles(): iterable
    {
        return [new PhpServiceKitBundle()];
    }

    /** Keine Konfiguration: das Bundle bootet ohne. @SuppressWarnings("PHPMD.UnusedFormalParameter") */
    public function registerContainerConfiguration(LoaderInterface $loader): void
    {
    }

    public function getProjectDir(): string
    {
        return dirname(__DIR__, 2);
    }

    public function getCacheDir(): string
    {
        // a container of its own per process: one cached from an earlier run would skip the bundle's code
        return sys_get_temp_dir() . '/php-service-kit/cache/' . $this->environment . '/' . getmypid();
    }

    public function getLogDir(): string
    {
        return sys_get_temp_dir() . '/php-service-kit/log';
    }
}
