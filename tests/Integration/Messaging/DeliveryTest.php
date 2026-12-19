<?php

declare(strict_types=1);

namespace Ingogascher\PhpServiceKit\Tests\Integration\Messaging;

use AMQPEnvelope;
use Ingogascher\PhpServiceKit\Messaging\Event;
use Ingogascher\PhpServiceKit\Messaging\Topology;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * TC-006 — sending and receiving after the plan of the registry (origin: my-entertainment 070 TC-006): RabbitMQ with
 * the topology rabbitmq-setup builds from the test registry, the service kit-test with its own user that may create
 * nothing, a Symfony kernel with the transport of the kit and a test handler that succeeds, fails or hangs.
 */
final class DeliveryTest extends TestCase
{
    private const string EVENT = MessagingKernel::EVENT;
    private const string WRONG_PASSWORD = 'not-the-password-of-kit-test';

    private BrokerQueues $queues;
    private BrokerManagement $management;
    private TestService $service;

    #[Override]
    protected function setUp(): void
    {
        $settings = BrokerSettings::fromEnvironment();
        $this->queues = new BrokerQueues($settings);
        $this->management = new BrokerManagement($settings);
        $directory = dirname(__DIR__, 3) . '/var/tmp/messaging-' . bin2hex(random_bytes(6));
        $this->service = new TestService($directory, $settings);
        $this->queues->purge(BrokerSettings::queuesOf(self::EVENT));
    }

    #[Override]
    protected function tearDown(): void
    {
        $this->service->shutdown();
        $this->management->setServicePassword(null);
        $this->management->unfill();
        $this->queues->purge(BrokerSettings::queuesOf(self::EVENT));
        $this->queues->close();
    }

    /** my-entertainment 070 TC-006: the worker starts with the defaults of the kit. */
    public function testTc070006TheWorkerStartsWithoutCreatingAnything(): void
    {
        // given: the topology of the setup and an event in the queue of kit-test
        $before = $this->management->topology();
        $marker = $this->publish('succeed');

        // when: the worker starts with the defaults of the kit and receives
        $this->service->consume(1);

        // then: nothing refused, nothing new in RabbitMQ; the event was received
        self::assertSame([], $this->service->log()->linesHolding('access_refused'));
        self::assertSame([], $this->service->log()->linesHolding('access refused'));
        self::assertSame($before, $this->management->topology());
        self::assertSame(["$marker 1 start", "$marker 1 done"], $this->service->records());
    }

    /** my-entertainment 070 TC-006: a confirmed event carries key = name, message_id, type, timestamp, persistent. */
    public function testTc070006ASentEventCarriesNameIdAndTimeAndIsPersistent(): void
    {
        // given: a queue that sees every event on the exchange, and an event of the test registry
        $tap = $this->queues->tap();
        $event = Event::create(self::EVENT, ['marker' => $this->newMarker(), 'behaviour' => 'succeed']);

        // when: the service sends it and RabbitMQ confirms
        $this->service->bus()->dispatch($event);

        // then: routing key and type are the name, message_id the ID, timestamp the time, delivery mode persistent
        $sent = $tap->get(AMQP_AUTOACK);
        self::assertInstanceOf(AMQPEnvelope::class, $sent);
        self::assertSame(self::EVENT, $sent->getRoutingKey());
        self::assertSame($event->eventId(), $sent->getMessageId());
        self::assertSame(self::EVENT, $sent->getType());
        self::assertEqualsWithDelta($event->occurredAt()->getTimestamp(), $sent->getTimestamp(), 1);
        self::assertSame(2, $sent->getDeliveryMode());
    }

    /** my-entertainment 070 TC-006: an event RabbitMQ does not confirm is an error for the caller and in the log. */
    public function testTc070006AnUnconfirmedEventIsAnErrorWithNameAndIdInTheLog(): void
    {
        // given: the queue of the event refuses every message, RabbitMQ answers with a negative confirm
        $this->management->fill(BrokerSettings::queue(self::EVENT));
        $marker = $this->newMarker();
        $event = Event::create(self::EVENT, ['marker' => $marker, 'behaviour' => 'succeed']);

        // when: the service sends it
        $error = null;
        try {
            $this->service->bus()->dispatch($event);
        } catch (Throwable $thrown) {
            $error = $thrown;
        }

        // then: the caller gets an error; an error line names name and ID; no line holds the content
        self::assertNotNull($error);
        self::assertNotSame([], array_filter(
            $this->service->log()->errorLines(),
            static fn (array $line): bool => self::names($line, self::EVENT, $event->eventId()),
        ));
        self::assertSame([], $this->service->log()->linesHolding($marker));
    }

    /** my-entertainment 070 TC-006: a handler that fails once processes the event in the second attempt. */
    public function testTc070006AHandlerFailingOnceProcessesTheEventInTheSecondAttempt(): void
    {
        // given: an event the handler fails in its first attempt
        $marker = $this->publish('fail_once');

        // when: the worker receives it
        $this->service->consume(2);

        // then: processed in the second attempt; the dead-letter queue stays empty
        self::assertSame(
            ["$marker 1 start", "$marker 1 fail", "$marker 2 start", "$marker 2 done"],
            $this->service->records(),
        );
        self::assertSame(0, $this->queues->ready(BrokerSettings::deadLetterQueue(self::EVENT)));
    }

    /** my-entertainment 070 TC-006: a handler that always fails — five attempts over events.retry, then the DLQ. */
    public function testTc070006AHandlerFailingAlwaysEndsInTheDeadLetterQueueAfterFiveAttempts(): void
    {
        // given: an event the handler fails in every attempt
        $messageId = $this->newMessageId();
        $marker = $this->publish('fail_always', $messageId);

        // when: the worker receives it
        $this->service->consume(5);

        // then: five attempts with x-attempt 2–5, then the event in the DLQ; no line holds the marker, every error line
        // names name and ID
        self::assertSame([1, 2, 3, 4, 5], $this->failedAttempts($marker));
        $dead = $this->deadLetter();
        self::assertInstanceOf(AMQPEnvelope::class, $dead);
        self::assertSame($messageId, $dead->getMessageId());
        self::assertSame(5, $dead->getHeader(Topology::ATTEMPT_HEADER));
        self::assertNotSame([], $this->service->log()->errorLines());
        self::assertSame([], array_filter(
            $this->service->log()->errorLines(),
            static fn (array $line): bool => !self::names($line, self::EVENT, $messageId),
        ));
        self::assertSame([], $this->service->log()->linesHolding($marker));
    }

    /** @return array<string, array{callable(string): string}> */
    public static function unreadableBodies(): array
    {
        $registry = dirname(__DIR__, 3) . '/tests/Integration/Messaging/registry/events/';
        $example = (string) file_get_contents(
            $registry . self::EVENT . '.counterexample-behaviour-unknown.json',
        );

        return [
            'body is no JSON' => [
                static fn (string $marker): string => '{"marker": "' . $marker . '", no json',
            ],
            'content against the schema' => [
                static fn (string $marker): string => str_replace('marker-of-the-counterexample', $marker, $example),
            ],
            'the decoder fails with another error' => [
                static fn (string $marker): string => json_encode(
                    ['marker' => $marker, 'behaviour' => 'break_decoder'],
                    JSON_THROW_ON_ERROR,
                ),
            ],
        ];
    }

    /**
     * my-entertainment 070 TC-006: an unreadable event lies in the DLQ after one delivery, the next one is processed.
     *
     * @param callable(string): string $body
     */
    #[DataProvider('unreadableBodies')]
    public function testTc070006AnUnreadableEventGoesToTheDeadLetterQueueAfterOneDelivery(callable $body): void
    {
        // given: an unreadable event, then a valid one
        $messageId = $this->newMessageId();
        $marker = $this->newMarker();
        $this->queues->publish(self::EVENT, $body($marker), $messageId);
        $next = $this->publish('succeed');

        // when: the worker receives them
        $this->service->consume(1);

        // then: the unreadable one in the DLQ after one delivery; the next one processed; no line holds the marker
        $dead = $this->deadLetter();
        self::assertInstanceOf(AMQPEnvelope::class, $dead);
        self::assertSame($messageId, $dead->getMessageId());
        /** @var list<array{count: int, reason: string, queue: string}> $deaths */
        $deaths = $dead->getHeader('x-death');
        self::assertSame([[1, 'rejected', BrokerSettings::queue(self::EVENT)]], array_map(
            static fn (array $death): array => [$death['count'], $death['reason'], $death['queue']],
            $deaths,
        ));
        self::assertSame(["$next 1 start", "$next 1 done"], $this->service->records());
        self::assertSame([], $this->service->log()->linesHolding($marker));
    }

    /** my-entertainment 070 TC-006: at most ten events unacknowledged while the handler hangs. */
    public function testTc070006AtMostTenEventsAreUnacknowledgedWhileTheHandlerHangs(): void
    {
        // given: 15 events the handler hangs on
        $markers = array_map(fn (): string => $this->publish('hang'), range(1, 15));

        // when: the worker has begun to process them
        $this->service->startWorker();
        $began = $this->service->eventually(fn (): bool => $this->service->records() !== []);
        usleep(1_000_000);

        // then: at most 10 unacknowledged, at least 5 ready in the queue (passive declare)
        self::assertTrue($began, 'the handler never began');
        self::assertContains(explode(' ', $this->service->records()[0])[0], $markers);
        self::assertGreaterThanOrEqual(5, $this->queues->ready(BrokerSettings::queue(self::EVENT)));
    }

    /** my-entertainment 070 TC-006: a connection that breaks during the handler — delivered again, then processed. */
    public function testTc070006AfterTheConnectionBrokeDuringTheHandlerTheEventIsDeliveredAgain(): void
    {
        // given: the worker hangs on an event
        $marker = $this->publish('hang');
        $this->service->startWorker();
        $began = $this->service->eventually(fn (): bool => $this->service->records() !== []);

        // when: its connection breaks and connecting fails for a while
        $this->management->setServicePassword(self::WRONG_PASSWORD);
        $this->management->closeConnectionsOf(BrokerSettings::SERVICE);
        $this->service->release();
        $failedAttempts = $this->service->eventually(
            fn (): bool => count($this->service->log()->connectionFailures()) >= 2,
        );
        $this->management->setServicePassword(null);
        $processed = $this->service->eventually(
            fn (): bool => count(array_keys($this->service->records(), "$marker 1 done", true)) >= 2,
        );
        $this->service->stopWorker();

        // then: delivered again and processed; every failed attempt to connect in the log; nothing left in the queues
        self::assertTrue($began, 'the handler never began');
        self::assertTrue($failedAttempts, 'no failed attempt to connect in the log');
        self::assertTrue($processed, 'the event was not delivered again and processed');
        self::assertSame(0, $this->queues->ready(BrokerSettings::queue(self::EVENT)));
        self::assertSame(0, $this->queues->ready(BrokerSettings::deadLetterQueue(self::EVENT)));
    }

    /** @param array{level: string, message: string, context: array<string, mixed>} $line */
    private static function names(array $line, string $event, string $messageId): bool
    {
        return str_contains($line['message'], $event) && str_contains($line['message'], $messageId);
    }

    private function newMarker(): string
    {
        return 'marker-' . bin2hex(random_bytes(8));
    }

    private function newMessageId(): string
    {
        return 'id-' . bin2hex(random_bytes(8));
    }

    /** Publishes a valid event of the behaviour like another service; returns its marker. */
    private function publish(string $behaviour, ?string $messageId = null): string
    {
        $marker = $this->newMarker();
        $this->queues->publish(
            self::EVENT,
            json_encode(['marker' => $marker, 'behaviour' => $behaviour], JSON_THROW_ON_ERROR),
            $messageId ?? $this->newMessageId(),
        );

        return $marker;
    }

    /** @return list<int> the attempts in which the handler failed on the event of the marker */
    private function failedAttempts(string $marker): array
    {
        $failed = [];
        foreach ($this->service->records() as $record) {
            [$recordMarker, $attempt, $step] = explode(' ', $record);
            if ($recordMarker === $marker && $step === 'fail') {
                $failed[] = (int) $attempt;
            }
        }

        return $failed;
    }

    /** The next event of the dead-letter queue — RabbitMQ moves a rejected event there a moment later. */
    private function deadLetter(): ?AMQPEnvelope
    {
        $dead = null;
        $this->service->eventually(function () use (&$dead): bool {
            $dead = $this->queues->take(BrokerSettings::deadLetterQueue(self::EVENT));

            return $dead !== null;
        });

        return $dead;
    }
}
