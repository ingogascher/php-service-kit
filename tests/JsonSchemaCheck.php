<?php

declare(strict_types=1);

namespace Ingogascher\PhpServiceKit\Tests;

use JsonSchema\Constraints\Constraint;
use JsonSchema\Constraints\Drafts\Draft2019\Draft2019Constraint;
use JsonSchema\Constraints\Factory;
use JsonSchema\DraftIdentifiers;
use JsonSchema\Validator;

/** Checks a JSON value strictly against a JSON Schema (draft 2020-12) file, as a service checks its contracts. */
final class JsonSchemaCheck
{
    /**
     * @param mixed  $value     decoded JSON: objects as stdClass, as json_decode without assoc gives them
     * @param string $schemaUri file:// URI of the schema; relative references resolve against it
     *
     * @return list<string> the violations as "property: message"; empty when the value follows the schema
     */
    public static function violations(mixed $value, string $schemaUri): array
    {
        $factory = new Factory(checkMode: Constraint::CHECK_MODE_STRICT);
        $factory->setConstraintClass('draft2020-12', Draft2019Constraint::class);
        $factory->setDefaultDialect(DraftIdentifiers::DRAFT_2020_12);
        $validator = new Validator($factory);
        $validator->validate($value, (object) ['$ref' => $schemaUri]);
        /** @var list<array{property: string, message: string}> $errors */
        $errors = $validator->getErrors();

        return array_map(static fn (array $error): string => $error['property'] . ': ' . $error['message'], $errors);
    }
}
