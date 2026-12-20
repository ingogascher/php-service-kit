<?php

declare(strict_types=1);

namespace Ingogascher\PhpServiceKit\Tests\Messaging;

use Ingogascher\PhpServiceKit\Messaging\ReceivedEventTrace;
use OpenTelemetry\SDK\Trace\SpanDataInterface;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\EventListener\StopWorkerOnMessageLimitListener;
use Symfony\Component\Messenger\Worker;

/** A Messenger worker with the kit's listener ReceivedEventTrace; the spans that end are kept in memory. */
final class TracedWorker
{
    public readonly RecordingHandler $handler;

    private readonly InMemoryExporter $exporter;

    public function __construct()
    {
        $this->handler = new RecordingHandler();
        $this->exporter = new InMemoryExporter();
    }

    /** Runs the worker over the delivery until it is processed. */
    public function process(Envelope $delivery): void
    {
        $dispatcher = new EventDispatcher();
        $tracerProvider = new TracerProvider(new SimpleSpanProcessor($this->exporter));
        $dispatcher->addSubscriber(new ReceivedEventTrace($tracerProvider));
        $dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(1));
        $receivers = ['events' => new OneDeliveryReceiver($delivery)];

        (new Worker($receivers, $this->handler->bus(), $dispatcher))->run(['sleep' => 0]);
    }

    /** @return list<SpanDataInterface> the spans that ended */
    public function spans(): array
    {
        /** @var list<SpanDataInterface> */
        return array_values($this->exporter->getSpans());
    }
}
