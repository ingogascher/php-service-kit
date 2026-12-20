<?php

declare(strict_types=1);

namespace Ingogascher\PhpServiceKit\Observability;

use LogicException;
use Monolog\Formatter\FormatterInterface;
use Monolog\LogRecord;
use Override;

/**
 * Formats a Monolog record as one JSON line after the log contract `log-entry.v1` (schemas/logs/ of the contract repo
 * of a project): service, version and environment from the OpenTelemetry variables, the trace of the running span,
 * an exception in the fields of the contract.
 */
final class LogContractFormatter implements FormatterInterface
{
    /** @param array<string, string>|null $environment the variables to read; null: those of the process */
    public function __construct(?array $environment = null)
    {
        throw new LogicException('not implemented ' . count($environment ?? []));
    }

    #[Override]
    public function format(LogRecord $record): string
    {
        throw new LogicException('not implemented');
    }

    /** @param array<LogRecord> $records */
    #[Override]
    public function formatBatch(array $records): string
    {
        throw new LogicException('not implemented');
    }
}
