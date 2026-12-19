<?php

declare(strict_types=1);

namespace Ingogascher\PhpServiceKit\Tests\Integration\Messaging;

/** The log of the test service as JsonLinesLogger writes it: one JSON line per record. */
final readonly class TestLog
{
    private const array ERROR_LEVELS = ['warning', 'error', 'critical', 'alert', 'emergency'];

    public function __construct(private string $file)
    {
    }

    /** @return list<array{level: string, message: string, context: array<string, mixed>}> */
    public function lines(): array
    {
        $lines = array_filter(explode("\n", (string) file_get_contents($this->file)));

        /** @var list<array{level: string, message: string, context: array<string, mixed>}> */
        return array_values(array_map(
            static fn (string $line): array => (array) json_decode($line, true, 512, JSON_THROW_ON_ERROR),
            $lines,
        ));
    }

    /** @return list<array{level: string, message: string, context: array<string, mixed>}> lines holding the text */
    public function linesHolding(string $text): array
    {
        return array_values(array_filter(
            $this->lines(),
            static fn (array $line): bool => stripos(json_encode($line, JSON_THROW_ON_ERROR), $text) !== false,
        ));
    }

    /** @return list<array{level: string, message: string, context: array<string, mixed>}> lines warning and above */
    public function errorLines(): array
    {
        return array_values(array_filter(
            $this->lines(),
            static fn (array $line): bool => in_array($line['level'], self::ERROR_LEVELS, true),
        ));
    }

    /** @return list<array{level: string, message: string, context: array<string, mixed>}> failed attempts to connect */
    public function connectionFailures(): array
    {
        return array_values(array_filter(
            $this->errorLines(),
            static fn (array $line): bool => ($line['context']['event.name'] ?? null) === 'messaging.connection_failed',
        ));
    }
}
