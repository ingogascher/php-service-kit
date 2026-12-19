<?php

declare(strict_types=1);

namespace Ingogascher\PhpServiceKit\Tests\Messaging;

use Ingogascher\PhpServiceKit\Messaging\RetryPlan;
use PHPUnit\Framework\TestCase;

/** TC-015 — the standard plan of the retries (origin: my-entertainment 070 TC-015). */
final class RetryPlanTest extends TestCase
{
    /** my-entertainment 070 TC-015: five attempts, waits 30 s, 1, 2, 4 min. */
    public function testTc070015TheStandardPlanTriesFiveTimesWithGrowingWaits(): void
    {
        // given: no configuration of the test — the plan the bundle uses without one

        // when: the plan is read
        $plan = RetryPlan::standard();

        // then: 5 attempts, waits 30 s, 1, 2, 4 min before the second to fifth attempt
        self::assertSame(5, $plan->attempts());
        self::assertSame(
            [2 => 30_000, 3 => 60_000, 4 => 120_000, 5 => 240_000],
            array_combine([2, 3, 4, 5], array_map($plan->waitBeforeAttemptMs(...), [2, 3, 4, 5])),
        );
    }
}
