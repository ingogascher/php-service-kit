<?php

declare(strict_types=1);

namespace Ingogascher\PhpServiceKit\Observability;

use JsonException;
use Stringable;

/**
 * Spreads the context of a log record over a line of the log contract: a field the contract names on its top level
 * (`event.name`, `messaging.message.id` …) to its place, any other under `attributes` — flat, a text, number or truth
 * value; anything else as JSON text. A name against the pattern of the contract, a field the formatter sets itself or
 * a top-level field of the wrong type is dropped and counted in `log.dropped_attributes`.
 *
 * @internal
 */
final class ContextFields
{
    private const string DROPPED = 'log.dropped_attributes';

    /** maxProperties of attributes, log.dropped_attributes included. */
    private const int MAX_ATTRIBUTES = 64;
    private const int MAX_NAME = 128;
    private const int MAX_TEXT = 16384;
    private const string NAME = '/^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)*$/';

    /** Fields of the contract a service may set through the context, with the type of their value. */
    private const array TOP_LEVEL = [
        'event.name' => 'string',
        'messaging.message.id' => 'string',
        'messaging.destination.name' => 'string',
        'user.id' => 'string',
        'http.request.method' => 'string',
        'http.route' => 'string',
        'url.path' => 'string',
        'http.response.status_code' => 'int',
        'service.instance.id' => 'string',
        'code.file.path' => 'string',
    ];

    /** @var array<string, string|int> */
    private array $fields = [];

    /** @var array<string, scalar> */
    private array $attributes = [];

    private int $dropped = 0;

    /**
     * @param array<array-key, mixed> $values   context and extra of the record
     * @param list<string>            $reserved fields the formatter sets itself
     */
    public function __construct(array $values, private readonly array $reserved)
    {
        foreach ($values as $name => $value) {
            $this->add((string) $name, $value);
        }
    }

    /** @return array<string, string|int> */
    public function fields(): array
    {
        return $this->fields;
    }

    /**
     * @param array<string, scalar> $own attributes the formatter sets itself (logger.name); they come first and count
     *
     * @return array<string, scalar> at most 64, the own attributes and log.dropped_attributes included
     */
    public function attributes(array $own): array
    {
        $room = self::MAX_ATTRIBUTES - count($own);
        $attributes = $this->attributes;
        if ($this->dropped > 0 || count($attributes) > $room) {
            $attributes = array_slice($attributes, 0, $room - 1, true);
            $attributes[self::DROPPED] = $this->dropped + count($this->attributes) - count($attributes);
        }

        return $own + $attributes;
    }

    private function add(string $name, mixed $value): void
    {
        $type = self::TOP_LEVEL[$name] ?? null;
        if ($type !== null && get_debug_type($value) === $type) {
            /** @var string|int $value */
            $this->fields[$name] = $value;

            return;
        }
        if ($type !== null || in_array($name, $this->reserved, true)) {
            $this->dropped++;

            return;
        }
        if (strlen($name) > self::MAX_NAME || preg_match(self::NAME, $name) !== 1) {
            $this->dropped++;

            return;
        }
        $this->attributes[$name] = self::attributeValue($value);
    }

    private static function attributeValue(mixed $value): string|int|float|bool
    {
        if (is_bool($value) || is_int($value) || (is_float($value) && is_finite($value))) {
            return $value;
        }

        return mb_substr(self::asText($value), 0, self::MAX_TEXT);
    }

    private static function asText(mixed $value): string
    {
        if (is_string($value) || $value instanceof Stringable || is_float($value)) {
            return (string) $value;
        }
        try {
            return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return get_debug_type($value);
        }
    }
}
