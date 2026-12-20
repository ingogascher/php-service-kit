<?php

declare(strict_types=1);

namespace Ingogascher\PhpServiceKit\Tests\Observability;

use DateTimeImmutable;
use Ingogascher\PhpServiceKit\Observability\LogContractFormatter;
use Ingogascher\PhpServiceKit\Tests\JsonSchemaCheck;
use Monolog\Level;
use Monolog\LogRecord;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanContext;
use OpenTelemetry\API\Trace\SpanContextInterface;
use OpenTelemetry\API\Trace\TraceFlags;
use OpenTelemetry\Context\Context;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * TC-006 — log lines after the log contract log-entry.v1 (origin: my-entertainment 071 TC-006, S-005).
 *
 * The schema next to this test is a copy of `schemas/logs/log-entry.v1.schema.json` of the contract template
 * (my-claude-template v2.17.0, `web-microservices/vertrags-vorlage`; identical to my-entertainment-schemas ded1c00):
 * the kit belongs to no project, so it checks against the contract every project starts from (my-entertainment 071
 * E-29). A new version of the contract is copied here and the formatter follows it.
 */
final class LogContractFormatterTest extends TestCase
{
    private const string TRACE_ID = '4bf92f3577b34da6a3ce929d0e0e4736';
    private const string SPAN_ID = '00f067aa0ba902b7';
    private const string LOG_CONTRACT = 'file://' . __DIR__ . '/log-entry.v1.schema.json';

    /** The OpenTelemetry variables as Compose sets them for a service. */
    private const array ENVIRONMENT = [
        'OTEL_SERVICE_NAME' => 'entity-api',
        'OTEL_RESOURCE_ATTRIBUTES' => 'service.version=v1.6.0,deployment.environment.name=dev',
    ];

    /** @return iterable<string, array{LogRecord, ?SpanContextInterface, array<string, string>}> */
    public static function lines(): iterable
    {
        yield 'a line without a span' => [self::record('Projected 3 entities'), null, []];
        yield 'a line within a span' => [
            self::record('Projecting entity {id}', context: ['id' => '8d3e6f0a-2c1b-4e57-9a63-0f4b2d1c9e88']),
            SpanContext::create(self::TRACE_ID, self::SPAN_ID, TraceFlags::SAMPLED),
            ['trace_id' => self::TRACE_ID],
        ];
        yield 'a line with an exception' => [
            self::record('Projection failed', Level::Error, ['exception' => new RuntimeException('connection reset')]),
            null,
            ['exception.type' => RuntimeException::class],
        ];
        yield 'a line with more context keys than the contract allows attributes' => [
            self::record('Projected entity {id}', context: self::contextKeys(70)),
            null,
            [],
        ];
    }

    /**
     * my-entertainment 071 TC-006: without and within a span, with an exception and with more context keys than the
     * contract allows attributes (maxProperties, logger.name included), each line follows the contract.
     *
     * @param array<string, string> $expected fields the line must hold
     */
    #[DataProvider('lines')]
    public function testTc071006EachLineFollowsTheLogContract(
        LogRecord $record,
        ?SpanContextInterface $span,
        array $expected,
    ): void {
        // given: the formatter with the variables of a service, the span running while it formats (if any)
        $formatter = new LogContractFormatter(self::ENVIRONMENT);
        $scope = $span === null ? Context::getCurrent()->activate() : Span::wrap($span)->activate();

        // when: it formats the line
        try {
            $line = $formatter->format($record);
        } finally {
            $scope->detach();
        }

        // then: valid after the contract; the line within the span carries its trace_id, the exception its type
        $entry = json_decode($line, false, flags: JSON_THROW_ON_ERROR);
        self::assertSame([], JsonSchemaCheck::violations($entry, self::LOG_CONTRACT), $line);
        $fields = (array) $entry;
        foreach ($expected as $field => $value) {
            self::assertSame($value, $fields[$field] ?? null, $field);
        }
    }

    /** @return array<string, int> as many context keys key_1, key_2 … as asked for */
    private static function contextKeys(int $count): array
    {
        $numbers = range(1, $count);

        return array_combine(array_map(static fn (int $number): string => 'key_' . $number, $numbers), $numbers);
    }

    /** @param array<string, mixed> $context */
    private static function record(string $message, Level $level = Level::Info, array $context = []): LogRecord
    {
        return new LogRecord(new DateTimeImmutable(), 'app', $level, $message, $context);
    }
}
