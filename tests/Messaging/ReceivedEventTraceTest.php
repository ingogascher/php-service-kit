<?php

declare(strict_types=1);

namespace Ingogascher\PhpServiceKit\Tests\Messaging;

use AMQPEnvelope;
use Ingogascher\PhpServiceKit\Messaging\ReceivedEventStamp;
use OpenTelemetry\API\Trace\SpanContextValidator;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\Messenger\Bridge\Amqp\Transport\AmqpReceivedStamp;
use Symfony\Component\Messenger\Envelope;

/** TC-016 — the trace travels on over RabbitMQ (origin: my-entertainment 071 TC-016, S-008). */
final class ReceivedEventTraceTest extends TestCase
{
    private const string TRACE_ID = '4bf92f3577b34da6a3ce929d0e0e4736';
    private const string SPAN_ID = '00f067aa0ba902b7';
    private const string EVENT = 'kit.test_event.v1';
    private const string QUEUE = 'kit-test.kit.test_event.v1';

    /** my-entertainment 071 TC-016: with traceparent the handler runs in a span of that trace, below its span. */
    public function testTc071016WithTraceparentTheHandlerRunsInASpanOfTheSendersTrace(): void
    {
        // given: a message with the header traceparent, the worker with the kit's listener
        $delivery = $this->delivery(['traceparent' => '00-' . self::TRACE_ID . '-' . self::SPAN_ID . '-01']);
        $worker = new TracedWorker();

        // when: the receiver of the kit processes it
        $worker->process($delivery);

        // then: the handler runs in a span with the same trace_id and the span of the header as its parent
        $spans = $worker->spans();
        self::assertCount(1, $spans);
        self::assertSame($spans[0]->getContext()->getSpanId(), $worker->handler->ranIn?->getSpanId());
        self::assertSame(self::TRACE_ID, $worker->handler->ranIn->getTraceId());
        self::assertSame(self::SPAN_ID, $spans[0]->getParentSpanId());
    }

    /** my-entertainment 071 TC-016: without the header the handler runs in a new trace. */
    public function testTc071016WithoutTraceparentTheHandlerRunsInANewTrace(): void
    {
        // given: a message without the header, the worker with the kit's listener
        $delivery = $this->delivery([]);
        $worker = new TracedWorker();

        // when: the receiver of the kit processes it
        $worker->process($delivery);

        // then: the handler runs in a span that begins a new trace
        $spans = $worker->spans();
        self::assertCount(1, $spans);
        self::assertSame($spans[0]->getContext()->getSpanId(), $worker->handler->ranIn?->getSpanId());
        self::assertTrue($worker->handler->ranIn->isValid());
        self::assertFalse(SpanContextValidator::isValidSpanId($spans[0]->getParentSpanId()));
    }

    /**
     * A delivery from the queue of the subscription as the transport of the kit hands it to the worker.
     *
     * @param array<string, string> $headers
     */
    private function delivery(array $headers): Envelope
    {
        $amqp = $this->createStub(AMQPEnvelope::class);
        $amqp->method('getHeaders')->willReturn($headers);
        $amqp->method('getHeader')->willReturnCallback(
            static fn (string $name): string|false => $headers[$name] ?? false,
        );

        return new Envelope(new stdClass(), [
            new AmqpReceivedStamp($amqp, self::QUEUE),
            new ReceivedEventStamp(self::EVENT, '7a1d4c62-3b9e-4f0a-8c5d-2e6f1a9b0c3d', 1, self::QUEUE),
        ]);
    }
}
