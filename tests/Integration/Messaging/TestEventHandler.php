<?php

declare(strict_types=1);

namespace Ingogascher\PhpServiceKit\Tests\Integration\Messaging;

use RuntimeException;

/**
 * Does with each event what its behaviour says and writes a line "<marker> <attempt> <start|done|fail>" per step to
 * the records of the test; "hang" waits until the test creates the release file.
 */
final readonly class TestEventHandler
{
    private const int HANG_AT_MOST_SECONDS = 60;
    private const int POLL_MICROSECONDS = 50_000;

    public function __construct(
        private string $records,
        private string $release,
    ) {
    }

    public function __invoke(TestEvent $event): void
    {
        $this->record($event, 'start');
        if ($event->behaviour === 'fail_always' || ($event->behaviour === 'fail_once' && $event->attempt === 1)) {
            $this->record($event, 'fail');
            throw new RuntimeException('the test handler fails on purpose');
        }
        if ($event->behaviour === 'hang') {
            $this->waitForRelease();
        }
        $this->record($event, 'done');
    }

    private function record(TestEvent $event, string $step): void
    {
        $line = sprintf("%s %d %s\n", $event->marker, $event->attempt, $step);
        file_put_contents($this->records, $line, FILE_APPEND | LOCK_EX);
    }

    private function waitForRelease(): void
    {
        $until = microtime(true) + self::HANG_AT_MOST_SECONDS;
        while (!file_exists($this->release) && microtime(true) < $until) {
            usleep(self::POLL_MICROSECONDS);
        }
    }
}
