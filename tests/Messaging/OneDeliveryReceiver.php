<?php

declare(strict_types=1);

namespace Ingogascher\PhpServiceKit\Tests\Messaging;

use Override;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\Receiver\ReceiverInterface;

/** A receiver that hands one delivery to the worker, then nothing; acknowledging and rejecting do nothing. */
final class OneDeliveryReceiver implements ReceiverInterface
{
    public function __construct(private ?Envelope $delivery)
    {
    }

    /** @return list<Envelope> */
    #[Override]
    public function get(): iterable
    {
        $deliveries = $this->delivery === null ? [] : [$this->delivery];
        $this->delivery = null;

        return $deliveries;
    }

    #[Override]
    public function ack(Envelope $envelope): void
    {
    }

    #[Override]
    public function reject(Envelope $envelope): void
    {
    }
}
