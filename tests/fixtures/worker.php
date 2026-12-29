<?php

/*
 * A second process for the tests: what bin/perfbase-slim does, pointed at a
 * server that speaks plain http, which the SDK's config refuses.
 */

require __DIR__ . '/../../vendor/autoload.php';

use Perfbase\Slim\Cli\BufferCommand;

// Booting takes long enough for one run to finish before the next has begun.
$gate = getenv('PERFBASE_WORKER_GATE');
if ($gate) {
    touch($gate . '-' . getmypid());
    for ($i = 0; $i < 6000 && !file_exists($gate); $i++) {
        usleep(10000);
        clearstatcache();
    }
}

ini_set('error_log', 'php://stdout');
$before = memory_get_usage();
$command = new BufferCommand(STDIN, STDOUT, null, (string) getenv('PERFBASE_WORKER_URL'));
$code = $command->run(array_slice((array) $_SERVER['argv'], 1));
// What sending needed on top of the loaded command.
echo 'peak=' . (memory_get_peak_usage() - $before) . "\n";
exit($code);
