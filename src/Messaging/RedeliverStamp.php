<?php

declare(strict_types=1);

namespace Ingogascher\PhpServiceKit\Messaging;

use Symfony\Component\Messenger\Stamp\NonSendableStampInterface;

/**
 * Marks a failed event that could not wait for its retry: the transport gives it back to its queue (RabbitMQ delivers
 * it again; its delivery limit still ends in the dead-letter queue) instead of rejecting it.
 *
 * @internal
 */
final readonly class RedeliverStamp implements NonSendableStampInterface
{
}
