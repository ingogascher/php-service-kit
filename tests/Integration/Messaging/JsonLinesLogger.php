<?php

declare(strict_types=1);

namespace Ingogascher\PhpServiceKit\Tests\Integration\Messaging;

use Override;
use Psr\Log\AbstractLogger;
use Stringable;

/** The logger of the test kernel: one JSON line per record (level, message, scalar context) in the log of the test. */
final class JsonLinesLogger extends AbstractLogger
{
    public function __construct(private readonly string $file)
    {
    }

    /** @param array<array-key, mixed> $context */
    #[Override]
    public function log(mixed $level, string|Stringable $message, array $context = []): void
    {
        $scalars = array_filter($context, static fn (mixed $value): bool => is_scalar($value) || $value === null);
        $text = (string) $message;
        foreach ($scalars as $key => $value) {
            $text = str_replace('{' . $key . '}', (string) $value, $text);
        }
        $line = json_encode(['level' => $level, 'message' => $text, 'context' => $scalars], JSON_THROW_ON_ERROR);
        file_put_contents($this->file, $line . "\n", FILE_APPEND | LOCK_EX);
    }
}
