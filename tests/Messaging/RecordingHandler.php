<?php

declare(strict_types=1);

namespace Ingogascher\PhpServiceKit\Tests\Messaging;

use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanContextInterface;
use stdClass;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;

/** The handler of a service for a received message: it notes the span it runs in. */
final class RecordingHandler
{
    /** The span the handler ran in; null until it ran. */
    public ?SpanContextInterface $ranIn = null;

    /** A bus that hands every message (stdClass) to this handler. */
    public function bus(): MessageBus
    {
        $handle = function (): void {
            $this->ranIn = Span::getCurrent()->getContext();
        };

        return new MessageBus([new HandleMessageMiddleware(new HandlersLocator([stdClass::class => [$handle]]))]);
    }
}
