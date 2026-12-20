<?php

declare(strict_types=1);

namespace Ingogascher\PhpServiceKit\Tests\Messaging;

use Ingogascher\PhpServiceKit\Messaging\RetryAfterPlan;
use Ingogascher\PhpServiceKit\Messaging\RetryPlan;
use Ingogascher\PhpServiceKit\Observability\LogContractFormatter;
use Ingogascher\PhpServiceKit\Tests\JsonSchemaCheck;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Messenger\Bridge\Amqp\Transport\Connection;

/**
 * TC-006 — the lines of the receiver about a retry and about the dead-letter queue name the cause in the fields of the
 * log contract log-entry.v1 (origin: my-entertainment 071 TC-006, S-005; schema as in LogContractFormatterTest).
 */
final class RetryAfterPlanLogTest extends TestCase
{
    private const string CAUSE = 'connection reset';
    private const string LOG_CONTRACT = 'file://' . __DIR__ . '/../Observability/log-entry.v1.schema.json';

    /** @return iterable<string, array{int}> the attempt the handler failed in */
    public static function failedAttempts(): iterable
    {
        yield 'a retry follows' => [1];
        yield 'the dead-letter queue follows' => [RetryPlan::STANDARD_ATTEMPTS];
    }

    /** my-entertainment 071 TC-006: the line about the retry or the dead-letter queue carries the cause. */
    #[DataProvider('failedAttempts')]
    public function testTc071006TheLineAboutAFailedEventCarriesItsCauseInTheFieldsOfTheContract(int $attempt): void
    {
        // given: an event of the registry whose handler failed in the attempt; the log written after the contract
        $log = new TestHandler();
        $log->setFormatter(new LogContractFormatter([]));
        $receivers = RegistryReceivers::onConnection(self::createStub(Connection::class));
        $plan = new RetryAfterPlan($receivers, RetryPlan::standard(), new Logger('messaging', [$log]));
        $failed = FailedRegistryEvent::failedIn($attempt, new RuntimeException(self::CAUSE));

        // when: the plan handles the failure
        $plan->onMessageFailed($failed);

        // then: the line follows the contract; the cause stands in exception.type and exception.message
        $records = $log->getRecords();
        self::assertNotSame([], $records);
        $line = end($records)->formatted;
        $entry = json_decode($line, false, flags: JSON_THROW_ON_ERROR);
        self::assertSame([], JsonSchemaCheck::violations($entry, self::LOG_CONTRACT), $line);
        $fields = (array) $entry;
        self::assertSame(RuntimeException::class, $fields['exception.type'] ?? null, $line);
        self::assertSame(self::CAUSE, $fields['exception.message'] ?? null, $line);
    }
}
