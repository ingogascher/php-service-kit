<?php

declare(strict_types=1);

/*
 * The console of the test service — the integration tests start the worker with it in a process of its own
 * (messenger:consume events), where the test has to act while a handler runs.
 */

use Ingogascher\PhpServiceKit\Tests\Integration\Messaging\MessagingKernel;
use Symfony\Bundle\FrameworkBundle\Console\Application;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

exit((new Application(new MessagingKernel('test', true)))->run());
