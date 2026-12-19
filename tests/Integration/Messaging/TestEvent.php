<?php

declare(strict_types=1);

namespace Ingogascher\PhpServiceKit\Tests\Integration\Messaging;

/** The message of kit.test_event.v1 as the test handler takes it. */
final readonly class TestEvent
{
    public function __construct(
        public string $marker,
        public string $behaviour,
        public int $attempt,
    ) {
    }
}
