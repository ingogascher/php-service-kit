<?php

declare(strict_types=1);

namespace Ingogascher\PhpServiceKit\Observability;

/**
 * Where a log line comes from: the service's name from `OTEL_SERVICE_NAME`, version and environment from
 * `OTEL_RESOURCE_ATTRIBUTES` (`service.version`, `deployment.environment.name`; values percent-decoded as the
 * OpenTelemetry SDK reads them) — the variables a service sets for OpenTelemetry anyway. Without them (tests, a dev
 * container) `unknown-service` and `dev`.
 *
 * @internal
 */
final readonly class ServiceOrigin
{
    private const string DEV = 'dev';
    private const string UNKNOWN_SERVICE = 'unknown-service';

    private function __construct(
        private string $name,
        private string $version,
        private string $environment,
    ) {
    }

    /** @param array<string, string> $variables the environment variables of the process */
    public static function from(array $variables): self
    {
        $resource = self::resource($variables['OTEL_RESOURCE_ATTRIBUTES'] ?? '');

        return new self(
            self::filled($variables['OTEL_SERVICE_NAME'] ?? '') ?? self::UNKNOWN_SERVICE,
            self::filled($resource['service.version'] ?? '') ?? self::DEV,
            self::filled($resource['deployment.environment.name'] ?? '') ?? self::DEV,
        );
    }

    /** @return array{'service.name': string, 'service.version': string, 'deployment.environment.name': string} */
    public function fields(): array
    {
        return [
            'service.name' => $this->name,
            'service.version' => $this->version,
            'deployment.environment.name' => $this->environment,
        ];
    }

    /** @return array<string, string> */
    private static function resource(string $attributes): array
    {
        $resource = [];
        foreach (explode(',', $attributes) as $pair) {
            if (str_contains($pair, '=')) {
                [$key, $value] = explode('=', $pair, 2);
                $resource[trim($key)] = rawurldecode(trim($value));
            }
        }

        return $resource;
    }

    private static function filled(string $value): ?string
    {
        $value = trim($value);

        return $value === '' ? null : $value;
    }
}
