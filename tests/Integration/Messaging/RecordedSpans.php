<?php

declare(strict_types=1);

namespace Ingogascher\PhpServiceKit\Tests\Integration\Messaging;

use OpenTelemetry\API\Instrumentation\Configurator;
use OpenTelemetry\API\Trace\TracerInterface;
use OpenTelemetry\Context\ScopeInterface;
use OpenTelemetry\SDK\Trace\SpanDataInterface;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;

/** Records in memory the spans of everything that takes its tracer from the OpenTelemetry API, until stop(). */
final readonly class RecordedSpans
{
    private InMemoryExporter $exporter;

    private TracerProvider $tracerProvider;

    private ScopeInterface $scope;

    public function __construct()
    {
        $this->exporter = new InMemoryExporter();
        $this->tracerProvider = new TracerProvider(new SimpleSpanProcessor($this->exporter));
        $this->scope = Configurator::create()->withTracerProvider($this->tracerProvider)->activate();
    }

    public function tracer(): TracerInterface
    {
        return $this->tracerProvider->getTracer('test');
    }

    /**
     * The ended spans of the kind about the event.
     *
     * @return list<SpanDataInterface>
     */
    public function about(string $eventId, int $kind): array
    {
        /** @var list<SpanDataInterface> $ended */
        $ended = $this->exporter->getSpans();

        return array_values(array_filter(
            $ended,
            static fn (SpanDataInterface $span): bool => $span->getKind() === $kind
                && $span->getAttributes()->get('messaging.message.id') === $eventId,
        ));
    }

    public function stop(): void
    {
        $this->scope->detach();
    }
}
