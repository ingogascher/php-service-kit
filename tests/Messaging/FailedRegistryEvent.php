<?php

declare(strict_types=1);

namespace Ingogascher\PhpServiceKit\Tests\Messaging;

use AMQPEnvelope;
use Ingogascher\PhpServiceKit\Messaging\ReceivedEventStamp;
use stdClass;
use Symfony\Component\Messenger\Bridge\Amqp\Transport\AmqpReceivedStamp;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Throwable;

/** An event of the registry whose handler failed, as the worker reports it. */
final class FailedRegistryEvent
{
    private const string EVENT = 'kit.test_event.v1';
    private const string QUEUE = 'kit-test.' . self::EVENT;
    private const string MESSAGE_ID = '0b8e7f2c-6a3d-4c1e-9f5b-2d7a8e4c1b90';

    /** The failure of the handler in the attempt, the cause wrapped as Messenger wraps it. */
    public static function failedIn(int $attempt, Throwable $cause): WorkerMessageFailedEvent
    {
        $delivery = new Envelope(new stdClass(), [
            new AmqpReceivedStamp(new AMQPEnvelope(), self::QUEUE),
            new ReceivedEventStamp(self::EVENT, self::MESSAGE_ID, $attempt, self::QUEUE),
        ]);

        return new WorkerMessageFailedEvent(
            $delivery,
            RegistryReceivers::RECEIVER,
            new HandlerFailedException($delivery, [$cause]),
        );
    }
}
