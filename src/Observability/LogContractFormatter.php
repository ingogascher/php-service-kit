<?php

declare(strict_types=1);

namespace Ingogascher\PhpServiceKit\Observability;

use DateTimeZone;
use Monolog\Formatter\FormatterInterface;
use Monolog\Level;
use Monolog\LogRecord;
use OpenTelemetry\API\Trace\Span;
use Override;
use Throwable;

/**
 * Formats a Monolog record as one JSON line after the log contract `log-entry.v1` (schemas/logs/ of the contract repo
 * of a project): service, version and environment from the OpenTelemetry variables (`OTEL_SERVICE_NAME`,
 * `OTEL_RESOURCE_ATTRIBUTES`), the trace of the running span, an exception from the context key `exception` in the
 * fields of the contract, the rest of context and extra as described in ContextFields; the channel as the attribute
 * `logger.name`. Placeholders in the message are filled by Monolog's PsrLogMessageProcessor (MonologBundle's default).
 */
final readonly class LogContractFormatter implements FormatterInterface
{
    private const string EMPTY_MESSAGE = '(empty)';
    private const int MAX_MESSAGE = 16384;
    private const int MAX_EXCEPTION_TYPE = 512;
    private const int MAX_STACKTRACE = 65536;
    private const int MAX_LOGGER = 512;
    private const string EXCEPTION = 'exception';
    private const int JSON = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
        | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR;

    /** Fields the formatter sets; the context cannot overwrite them. */
    private const array OWN_FIELDS = [
        'timestamp', 'severity_text', 'severity_number', 'message', 'service.name', 'service.version',
        'deployment.environment.name', 'trace_id', 'span_id', 'trace_flags', 'exception.type', 'exception.message',
        'exception.stacktrace', 'attributes', 'logger.name',
    ];

    /** @var array{'service.name': string, 'service.version': string, 'deployment.environment.name': string} */
    private array $origin;

    /** @param array<string, string>|null $environment the environment variables to read; null: those of the process */
    public function __construct(?array $environment = null)
    {
        $this->origin = ServiceOrigin::from($environment ?? getenv())->fields();
    }

    #[Override]
    public function format(LogRecord $record): string
    {
        [$text, $number] = self::severity($record->level);
        $message = $record->message === '' ? self::EMPTY_MESSAGE : $record->message;
        $entry = [
            'timestamp' => $record->datetime->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z'),
            'severity_text' => $text,
            'severity_number' => $number,
            'message' => mb_substr($message, 0, self::MAX_MESSAGE),
            ...$this->origin,
            ...self::trace(),
        ];
        $context = $record->context;
        $exception = $context[self::EXCEPTION] ?? null;
        if ($exception instanceof Throwable) {
            unset($context[self::EXCEPTION]);
            $entry += self::exception($exception);
        }
        $fields = new ContextFields([...$context, ...$record->extra], self::OWN_FIELDS);
        $entry += $fields->fields();
        $logger = mb_substr($record->channel, 0, self::MAX_LOGGER);
        $entry['attributes'] = ['logger.name' => $logger] + $fields->attributes();

        return json_encode($entry, self::JSON) . "\n";
    }

    /** @param array<LogRecord> $records */
    #[Override]
    public function formatBatch(array $records): string
    {
        return implode('', array_map($this->format(...), $records));
    }

    /**
     * The level as the OpenTelemetry Logs Data Model names it: text and a number of its range.
     *
     * @return array{string, int}
     */
    private static function severity(Level $level): array
    {
        return match ($level) {
            Level::Debug => ['DEBUG', 5],
            Level::Info => ['INFO', 9],
            Level::Notice => ['INFO', 10],
            Level::Warning => ['WARN', 13],
            Level::Error => ['ERROR', 17],
            Level::Critical => ['FATAL', 21],
            Level::Alert => ['FATAL', 22],
            Level::Emergency => ['FATAL', 23],
        };
    }

    /** @return array<string, string> trace_id, span_id and trace_flags of the running span; empty outside of one */
    private static function trace(): array
    {
        $context = Span::getCurrent()->getContext();
        if (!$context->isValid()) {
            return [];
        }

        return [
            'trace_id' => $context->getTraceId(),
            'span_id' => $context->getSpanId(),
            'trace_flags' => sprintf('%02x', $context->getTraceFlags()),
        ];
    }

    /** @return array<string, string> */
    private static function exception(Throwable $exception): array
    {
        return [
            'exception.type' => mb_substr($exception::class, 0, self::MAX_EXCEPTION_TYPE),
            'exception.message' => mb_substr($exception->getMessage(), 0, self::MAX_MESSAGE),
            'exception.stacktrace' => mb_substr((string) $exception, 0, self::MAX_STACKTRACE),
        ];
    }
}
