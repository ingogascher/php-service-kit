<?php

declare(strict_types=1);

namespace Ingogascher\PhpServiceKit\Tests\Kernel;

use Ingogascher\PhpServiceKit\PhpServiceKitBundle;
use PHPUnit\Framework\TestCase;

final class BundleBootsTest extends TestCase
{
    public function testTheBundleBootsInAKernel(): void
    {
        $kernel = new TestKernel('test', true);
        $kernel->boot();

        try {
            self::assertInstanceOf(PhpServiceKitBundle::class, $kernel->getBundle('PhpServiceKitBundle'));
        } finally {
            $kernel->shutdown();
        }
    }
}
