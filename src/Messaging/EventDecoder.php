<?php

declare(strict_types=1);

namespace Ingogascher\PhpServiceKit\Messaging;

/**
 * Turns a received event into the message its handlers take — one decoder per subscription
 * (php_service_kit.messaging.subscriptions). A decoder checks the event against its schema.
 */
interface EventDecoder
{
    /**
     * @throws UnreadableEventException when the event cannot be read or does not follow its schema: it goes to the
     *                                  dead-letter queue without a further attempt
     */
    public function decode(ReceivedEvent $event): object;
}
