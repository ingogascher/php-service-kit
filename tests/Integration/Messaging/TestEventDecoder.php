<?php

declare(strict_types=1);

namespace Ingogascher\PhpServiceKit\Tests\Integration\Messaging;

use Ingogascher\PhpServiceKit\Messaging\EventDecoder;
use Ingogascher\PhpServiceKit\Messaging\ReceivedEvent;
use Ingogascher\PhpServiceKit\Messaging\UnreadableEventException;
use Ingogascher\PhpServiceKit\Tests\JsonSchemaCheck;
use Override;
use RuntimeException;

/** Decodes kit.test_event.v1 after the schema of the test registry, as a service decodes its events. */
final readonly class TestEventDecoder implements EventDecoder
{
    public function __construct(private string $schemaDirectory)
    {
    }

    #[Override]
    public function decode(ReceivedEvent $event): object
    {
        $payload = $event->payload();
        $schema = 'file://' . $this->schemaDirectory . '/' . $event->name . '.schema.json';
        if (JsonSchemaCheck::violations($payload, $schema) !== []) {
            throw new UnreadableEventException('the event does not follow its schema');
        }
        /** @var object{marker: string, behaviour: string} $payload */
        if ($payload->behaviour === 'break_decoder') {
            throw new RuntimeException('the decoder of the service broke');
        }

        return new TestEvent($payload->marker, $payload->behaviour, $event->attempt);
    }
}
