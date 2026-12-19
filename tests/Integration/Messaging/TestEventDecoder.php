<?php

declare(strict_types=1);

namespace Ingogascher\PhpServiceKit\Tests\Integration\Messaging;

use Ingogascher\PhpServiceKit\Messaging\EventDecoder;
use Ingogascher\PhpServiceKit\Messaging\ReceivedEvent;
use Ingogascher\PhpServiceKit\Messaging\UnreadableEventException;
use JsonSchema\Constraints\Constraint;
use JsonSchema\Constraints\Drafts\Draft2019\Draft2019Constraint;
use JsonSchema\Constraints\Factory;
use JsonSchema\DraftIdentifiers;
use JsonSchema\Validator;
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
        $factory = new Factory(checkMode: Constraint::CHECK_MODE_STRICT);
        $factory->setConstraintClass('draft2020-12', Draft2019Constraint::class);
        $factory->setDefaultDialect(DraftIdentifiers::DRAFT_2020_12);
        $validator = new Validator($factory);
        $schema = 'file://' . $this->schemaDirectory . '/' . $event->name . '.schema.json';
        $validator->validate($payload, (object) ['$ref' => $schema]);
        if (!$validator->isValid()) {
            throw new UnreadableEventException('the event does not follow its schema');
        }
        /** @var object{marker: string, behaviour: string} $payload */
        if ($payload->behaviour === 'break_decoder') {
            throw new RuntimeException('the decoder of the service broke');
        }

        return new TestEvent($payload->marker, $payload->behaviour, $event->attempt);
    }
}
