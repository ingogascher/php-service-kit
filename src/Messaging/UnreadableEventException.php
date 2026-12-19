<?php

declare(strict_types=1);

namespace Ingogascher\PhpServiceKit\Messaging;

use RuntimeException;
use Symfony\Component\Messenger\Exception\UnrecoverableExceptionInterface;

/**
 * An event that cannot be read or does not follow its schema: it goes to the dead-letter queue at once. A decoder or
 * a handler throws it; its message names what is wrong, never a value of the content.
 */
final class UnreadableEventException extends RuntimeException implements UnrecoverableExceptionInterface
{
}
