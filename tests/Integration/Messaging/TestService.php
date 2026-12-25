<?php

declare(strict_types=1);

namespace Ingogascher\PhpServiceKit\Tests\Integration\Messaging;

use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * A service of one test (kit-test unless named): its kernel (MessagingKernel), its worker — in the test's process or in
 * one of its own — and what it leaves behind in a directory of the test: the lines of the test handler and the log.
 */
final class TestService
{
    private const int SECONDS_TO_WAIT = 30;

    /** @var array<string, string> what its kernel reads from the environment */
    private readonly array $environment;

    private ?MessagingKernel $kernel = null;
    /** @var resource|null */
    private $worker = null;

    public function __construct(
        private readonly string $directory,
        BrokerSettings $settings,
        string $service = BrokerSettings::SERVICE,
    ) {
        if (!is_dir($directory) && !mkdir($directory, 0o777, true)) {
            throw new RuntimeException("cannot create $directory");
        }
        touch($this->file('log.jsonl'));
        touch($this->file('records.txt'));
        $this->environment = [
            'KIT_TEST_DSN' => $settings->serviceDsn($service),
            'KIT_TEST_LOG' => $this->file('log.jsonl'),
            'KIT_TEST_RECORDS' => $this->file('records.txt'),
            'KIT_TEST_RELEASE' => $this->file('release'),
        ];
    }

    public function bus(): MessageBusInterface
    {
        $this->useEnvironment();
        /** @var MessageBusInterface $bus */
        $bus = $this->kernel()->getContainer()->get('test.service_container')->get('messenger.default_bus');

        return $bus;
    }

    /** Runs the worker in this process until it has handled the number of events (or half a minute passed). */
    public function consume(int $events): void
    {
        $this->useEnvironment();
        $application = new Application($this->kernel());
        $application->setAutoExit(false);
        $application->run(new ArrayInput([
            'command' => 'messenger:consume',
            'receivers' => [MessagingKernel::TRANSPORT],
            '--limit' => $events,
            '--time-limit' => self::SECONDS_TO_WAIT,
            '--sleep' => 0.05,
        ]), new NullOutput());
    }

    /** Starts the worker in a process of its own (the test acts while the handler runs). */
    public function startWorker(): void
    {
        $this->useEnvironment();
        $worker = proc_open(
            [PHP_BINARY, 'tests/Integration/Messaging/console.php', 'messenger:consume', MessagingKernel::TRANSPORT,
                '--sleep=0.05', '--time-limit=60'],
            [1 => ['file', $this->file('worker.out'), 'a'], 2 => ['file', $this->file('worker.err'), 'a']],
            $pipes,
            dirname(__DIR__, 3),
            getenv(),
        );
        if (!is_resource($worker)) {
            throw new RuntimeException('the worker did not start');
        }
        $this->worker = $worker;
    }

    /** Stops the worker of startWorker() the way a deploy does (SIGTERM) and waits for its end. */
    public function stopWorker(): void
    {
        if ($this->worker !== null) {
            proc_terminate($this->worker);
            proc_close($this->worker);
            $this->worker = null;
        }
    }

    /** Lets a hanging handler go on. */
    public function release(): void
    {
        touch($this->file('release'));
    }

    /** Releases the handler, stops the worker and the kernel. */
    public function shutdown(): void
    {
        $this->release();
        $this->stopWorker();
        $this->kernel?->shutdown();
        $this->kernel = null;
    }

    /** Whether the condition holds within half a minute, asked again every 50 ms. */
    public function eventually(callable $condition): bool
    {
        $until = microtime(true) + self::SECONDS_TO_WAIT;
        while (microtime(true) < $until) {
            if ($condition()) {
                return true;
            }
            usleep(50_000);
        }

        return (bool) $condition();
    }

    /** @return list<string> the lines of the test handler, "<marker> <attempt> <step>" */
    public function records(): array
    {
        return array_values(array_filter(explode("\n", (string) file_get_contents($this->file('records.txt')))));
    }

    /** The log of the service. */
    public function log(): TestLog
    {
        return new TestLog($this->file('log.jsonl'));
    }

    /** Makes the environment of this service the one of the process: a test may run several services in turn. */
    private function useEnvironment(): void
    {
        foreach ($this->environment as $name => $value) {
            putenv("$name=$value");
            $_ENV[$name] = $value;
            $_SERVER[$name] = $value;
        }
    }

    private function kernel(): MessagingKernel
    {
        if ($this->kernel === null) {
            $this->kernel = new MessagingKernel('test', true);
            $this->kernel->boot();
        }

        return $this->kernel;
    }

    private function file(string $name): string
    {
        return $this->directory . '/' . $name;
    }
}
