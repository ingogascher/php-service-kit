<?php

declare(strict_types=1);

namespace Ingogascher\PhpServiceKit\Tests\Integration\Messaging;

use RuntimeException;

/** The throwaway RabbitMQ through its HTTP API as the administrator: topology, connections, users, policies. */
final readonly class BrokerManagement
{
    private const int PORT = 15672;
    private const string MANAGED_TAG = 'event-registry';
    private const string POLICY = 'kit-test-full';
    private const float KEEP_CLOSING_SECONDS = 7.0;
    private const int WAIT_SECONDS = 10;
    private const int POLL_MICROSECONDS = 100_000;

    public function __construct(private BrokerSettings $settings)
    {
    }

    /**
     * Queues, exchanges and bindings of the broker, sorted — to see that nothing came along.
     *
     * @return list<string>
     */
    public function topology(): array
    {
        /**
         * @var array{queues: list<array{name: string}>, exchanges: list<array{name: string}>,
         *     bindings: list<array{source: string, destination: string, routing_key: string}>} $definitions
         */
        $definitions = $this->call('GET', '/api/definitions');
        $lines = [
            ...array_map(static fn (array $queue): string => 'queue ' . $queue['name'], $definitions['queues']),
            ...array_map(
                static fn (array $exchange): string => 'exchange ' . $exchange['name'],
                $definitions['exchanges'],
            ),
            ...array_map(
                static fn (array $binding): string => sprintf(
                    'binding %s %s %s',
                    $binding['source'],
                    $binding['destination'],
                    $binding['routing_key'],
                ),
                $definitions['bindings'],
            ),
        ];
        sort($lines);

        return $lines;
    }

    /**
     * Closes every connection of the user, as a broken network would. The HTTP API lists a new connection only after
     * a moment: it waits until it lists one.
     */
    public function closeConnectionsOf(string $user): void
    {
        // The API lists a connection only with its statistics (every 5 s) and a closed one for a moment longer:
        // keep closing what it lists for a while after the first close, so the connection of the running worker is
        // closed for certain (with the wrong password set, no new one comes in).
        $until = microtime(true) + self::WAIT_SECONDS;
        $closedUntil = null;
        do {
            /** @var list<array{name: string, user: string}> $connections */
            $connections = $this->call('GET', '/api/connections?columns=name,user');
            $ofUser = array_filter($connections, static fn (array $connection): bool => $connection['user'] === $user);
            foreach ($ofUser as $connection) {
                $this->call('DELETE', '/api/connections/' . rawurlencode($connection['name']), null, [404]);
            }
            if ($ofUser !== [] && $closedUntil === null) {
                $closedUntil = microtime(true) + self::KEEP_CLOSING_SECONDS;
            }
            if ($closedUntil !== null && microtime(true) >= $closedUntil) {
                return;
            }
            usleep(self::POLL_MICROSECONDS);
        } while (microtime(true) < $until);
        if ($closedUntil === null) {
            throw new RuntimeException("no connection of $user to close");
        }
    }

    /** Gives kit-test a wrong password (its next connections fail) or, with null, its own again. */
    public function setServicePassword(?string $password): void
    {
        $this->call('PUT', '/api/users/' . BrokerSettings::SERVICE, [
            'password' => $password ?? $this->settings->servicePassword,
            'tags' => self::MANAGED_TAG,
        ]);
    }

    /**
     * Lets the queue take no message: RabbitMQ refuses a publish to it (reject-publish), a negative confirm. A quorum
     * queue refuses only once it is over its limit, so a filler message goes in first.
     */
    public function fill(string $queue): void
    {
        $this->call('PUT', '/api/policies/%2F/' . self::POLICY, [
            'pattern' => '^' . preg_quote($queue, null) . '$',
            'definition' => ['max-length' => 0],
            'apply-to' => 'queues',
            'priority' => 10,
        ]);
        $until = microtime(true) + self::WAIT_SECONDS;
        do {
            /** @var array{policy?: string} $info */
            $info = $this->call('GET', '/api/queues/%2F/' . rawurlencode($queue));
            if (($info['policy'] ?? '') === self::POLICY) {
                $filler = new BrokerQueues($this->settings);
                $filler->putFiller($queue);
                $filler->close();

                return;
            }
            usleep(self::POLL_MICROSECONDS);
        } while (microtime(true) < $until);
        throw new RuntimeException("policy on $queue not applied");
    }

    /** Removes the policy of fill(). */
    public function unfill(): void
    {
        $this->call('DELETE', '/api/policies/%2F/' . self::POLICY, null, [404]);
    }

    /**
     * A call of the HTTP API of RabbitMQ.
     *
     * @param array<string, mixed>|null $body
     * @param list<int>                 $alsoFine status codes besides 2xx that are no error
     */
    private function call(string $method, string $path, ?array $body = null, array $alsoFine = []): mixed
    {
        $credentials = $this->settings->adminUser . ':' . $this->settings->adminPassword;
        $context = stream_context_create(['http' => [
            'method' => $method,
            'header' => ['Authorization: Basic ' . base64_encode($credentials), 'Content-Type: application/json'],
            'content' => $body === null ? '' : json_encode($body, JSON_THROW_ON_ERROR),
            'ignore_errors' => true,
            'timeout' => 10,
        ]]);
        $url = sprintf('http://%s:%d%s', $this->settings->host, self::PORT, $path);
        $response = file_get_contents($url, false, $context);
        $status = (int) explode(' ', http_get_last_response_headers()[0] ?? 'HTTP/1.1 0')[1];
        if (($status < 200 || $status > 299) && !in_array($status, $alsoFine, true)) {
            throw new RuntimeException("$method $path: HTTP $status " . $response);
        }

        return $response === false || $response === '' ? null : json_decode($response, true, 512, JSON_THROW_ON_ERROR);
    }
}
