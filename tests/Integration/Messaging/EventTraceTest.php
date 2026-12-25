<?php

declare(strict_types=1);

namespace Ingogascher\PhpServiceKit\Tests\Integration\Messaging;

use Ingogascher\PhpServiceKit\Messaging\Event;
use OpenTelemetry\API\Trace\SpanContextValidator;
use OpenTelemetry\API\Trace\SpanKind;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Workbench 057 TC-009 — an event in the trace from sending to receiving (S-020, S-021): kit-test sends it, kit-test
 * and kit-statistics receive it, both fail at their first attempt and process it in the second.
 */
final class EventTraceTest extends TestCase
{
    private const string EVENT = MessagingKernel::EVENT;

    private const array SERVICES = [BrokerSettings::SERVICE, BrokerSettings::OTHER_SERVICE];

    private const int ATTEMPTS = 2;

    private BrokerQueues $queues;

    private RecordedSpans $spans;

    /** @var array<string, TestService> the services by name */
    private array $services = [];

    #[Override]
    protected function setUp(): void
    {
        $settings = BrokerSettings::fromEnvironment();
        $this->queues = new BrokerQueues($settings);
        $directory = dirname(__DIR__, 3) . '/var/tmp/messaging-' . bin2hex(random_bytes(6));
        foreach (self::SERVICES as $service) {
            $this->services[$service] = new TestService("$directory/$service", $settings, $service);
            $this->queues->purge(BrokerSettings::queuesOf(self::EVENT, $service));
        }
        $this->spans = new RecordedSpans();
    }

    #[Override]
    protected function tearDown(): void
    {
        $this->spans->stop();
        foreach ($this->services as $name => $service) {
            $service->shutdown();
            $this->queues->purge(BrokerSettings::queuesOf(self::EVENT, $name));
        }
        $this->queues->close();
    }

    /** @return array<string, array{bool}> */
    public static function origins(): array
    {
        return ['came about in a request' => [true], 'came about without a request' => [false]];
    }

    /** Workbench 057 TC-009: every receiver, also at a retry, names the sender and stands under the sending. */
    #[DataProvider('origins')]
    public function testTc057009TheEventIsInOneTraceFromSendingToReceiving(bool $inRequest): void
    {
        // given: an event of the case kit-test sent through the kit; both receivers fail at their first attempt
        $event = Event::create(self::EVENT, ['marker' => 'marker-of-the-trace', 'behaviour' => 'fail_once']);
        $requestTrace = $this->send($event, $inRequest);

        // when: both receivers process it
        foreach ($this->services as $service) {
            $service->consume(self::ATTEMPTS);
        }

        // then: one entry of sending, in the trace of the request or a new one; every
        // receiving under it, with the sender
        $received = $this->spans->about($event->eventId(), SpanKind::KIND_CONSUMER);
        self::assertCount(self::ATTEMPTS * count(self::SERVICES), $received);
        self::assertSame(
            array_fill(0, count($received), BrokerSettings::SERVICE),
            array_map(static fn ($span): mixed => $span->getAttributes()->get('messaging.sender'), $received),
        );
        $sent = $this->spans->about($event->eventId(), SpanKind::KIND_PRODUCER);
        self::assertCount(1, $sent);
        self::assertSame($inRequest, SpanContextValidator::isValidSpanId($sent[0]->getParentSpanId()));
        self::assertSame($requestTrace ?? $sent[0]->getTraceId(), $sent[0]->getTraceId());
        foreach ($received as $span) {
            self::assertSame($sent[0]->getTraceId(), $span->getTraceId());
            self::assertSame($sent[0]->getSpanId(), $span->getParentSpanId());
        }
    }

    /** Sends the event as kit-test, in a request or without one; returns the trace of the request. */
    private function send(Event $event, bool $inRequest): ?string
    {
        $bus = $this->services[BrokerSettings::SERVICE]->bus();
        if (!$inRequest) {
            $bus->dispatch($event);

            return null;
        }
        $request = $this->spans->tracer()->spanBuilder('request')->startSpan();
        $scope = $request->activate();
        try {
            $bus->dispatch($event);
        } finally {
            $scope->detach();
            $request->end();
        }

        return $request->getContext()->getTraceId();
    }
}
