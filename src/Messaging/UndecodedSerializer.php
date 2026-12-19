<?php

declare(strict_types=1);

namespace Ingogascher\PhpServiceKit\Messaging;

use LogicException;
use Override;
use stdClass;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;

/**
 * Leaves a delivery undecoded for RegistryTransport, which decodes it by its queue (the AMQP receiver adds the queue
 * only after the serializer). The transport encodes what it sends itself.
 *
 * @internal
 */
final class UndecodedSerializer implements SerializerInterface
{
    /** @param array<array-key, mixed> $encodedEnvelope */
    #[Override]
    public function decode(array $encodedEnvelope): Envelope
    {
        return new Envelope(new stdClass());
    }

    #[Override]
    public function encode(Envelope $envelope): never
    {
        throw new LogicException('RegistryTransport encodes what it sends itself');
    }
}
