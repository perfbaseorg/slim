<?php

namespace Perfbase\Slim\Tests\Buffer;

use RuntimeException;

/**
 * The command in real processes against a real HTTP server.
 */
class ProcessTest extends BufferTestCase
{
    /** @var array<int, resource> */
    private array $processes = [];

    private string $ingest = '';

    private int $port = 0;

    protected function tearDown(): void
    {
        foreach ($this->processes as $process) {
            if (is_resource($process)) {
                proc_terminate($process, 9);
                proc_close($process);
            }
        }

        parent::tearDown();
    }

    public function testBytesArriveAsStored(): void
    {
        $payloads = [random_bytes(10), "\0\n\r" . random_bytes(300000), 'PBB1'];
        foreach ($payloads as $payload) {
            $this->buffer()->store($payload, '1.2.3', 7);
            usleep(2000);
        }
        $this->startIngest();

        self::assertSame(0, $this->finish($this->startSync('key-one')), $this->log('key-one'));

        $requests = $this->requests();
        self::assertCount(1, $requests);
        self::assertSame('PBB1', $requests[0]['magic']);
        self::assertSame('POST', $requests[0]['method']);
        self::assertSame('/v1/submit', $requests[0]['path']);
        self::assertSame('Bearer key-one', $requests[0]['authorization']);
        self::assertSame('application/vnd.perfbase.batch', $requests[0]['type']);
        self::assertGreaterThan(300000, (int) $requests[0]['length']);
        self::assertEqualsCanonicalizing(array_map('sha1', $payloads), array_column($requests[0]['traces'], 'sha1'));
        $header = $requests[0]['traces'][0]['header'];
        self::assertSame(['id', 'w', 'v', 't'], array_keys($header));
        self::assertSame([7, '1.2.3'], [$header['w'], $header['v']]);
        self::assertSame(0, $this->buffer()->count());
    }

    public function testTwoRunsAtOnceNeverSendATraceTwice(): void
    {
        $this->seedTraces(1500);
        $this->startIngest();
        file_put_contents($this->ingest . '/delay', '100');
        // One server process, so it takes one request at a time; the runs still overlap.
        $gate = $this->directory . '/go';
        $first = $this->startSync('key-one', $gate);
        $second = $this->startSync('key-two', $gate);
        $this->waitFor(static function () use ($gate): bool {
            return count(glob($gate . '-*') ?: []) === 2;
        });
        touch($gate);

        self::assertSame(0, $this->finish($first), $this->log('key-one'));
        self::assertSame(0, $this->finish($second), $this->log('key-two'));

        $ids = [];
        $senders = [];
        foreach ($this->requests() as $request) {
            $senders[$request['authorization']] = true;
            foreach ($request['traces'] as $trace) {
                $ids[] = $trace['header']['id'];
            }
        }
        self::assertCount(2, $senders, 'Both runs must have sent something.');
        self::assertCount(1500, $ids);
        self::assertCount(1500, array_unique($ids));
        self::assertSame(0, $this->buffer()->count());
    }

    public function testARunKilledWhileSendingLosesNothing(): void
    {
        $this->seedTraces(150);
        $this->startIngest();
        file_put_contents($this->ingest . '/delay', '20000');

        $victim = $this->startSync('key-one');
        $this->waitFor(function (): bool {
            return $this->requests() !== [];
        });
        proc_terminate($victim, 9);
        $this->finish($victim);

        self::assertSame(150, $this->buffer()->count());

        // A fresh server, as the old one is still waiting.
        proc_terminate($this->processes[0], 9);
        $this->startIngest();
        unlink($this->ingest . '/delay');

        // The claim of the dead run still holds: only the other 50 are free.
        self::assertSame(0, $this->finish($this->startSync('key-two')));
        self::assertSame(100, $this->buffer()->count());

        foreach (glob($this->directory . '/buffer/*.claim-*') ?: [] as $file) {
            rename($file, (string) preg_replace('/claim-\d+-/', 'claim-' . (time() - 1) . '-', $file));
        }

        self::assertSame(0, $this->finish($this->startSync('key-three')));
        self::assertSame(0, $this->buffer()->count());
    }

    /** The shipped executable itself, with nothing listening at its address. */
    public function testTheExecutableKeepsEverythingWhenTheIngestIsAway(): void
    {
        $this->buffer()->store('trace', '1.0.0', 1);
        $this->port = $this->freePort();
        $config = $this->configFile(['api_url' => "https://127.0.0.1:$this->port"]);
        $bin = dirname(__DIR__, 2) . '/bin/perfbase-slim';

        $sync = $this->start([PHP_BINARY, '-d', 'error_log=', $bin, 'sync', "--config=$config"], [], 'bin');

        self::assertSame(1, $this->finish($sync), $this->log('bin'));
        self::assertStringContainsString('no answer from the ingest', $this->log('bin'));
        self::assertSame(['trace'], array_column($this->waiting(), 'payload'));

        $dry = $this->start([PHP_BINARY, $bin, 'sync', '--dry-run', "--config=$config"], [], 'dry');
        self::assertSame(0, $this->finish($dry), $this->log('dry'));
        self::assertStringContainsString('1 traces waiting', $this->log('dry'));

        $clear = $this->start([PHP_BINARY, $bin, 'clear', '--force', "--config=$config"], [], 'clear');
        self::assertSame(0, $this->finish($clear), $this->log('clear'));
        self::assertSame([], $this->files());
    }

    /** A process of its own, so that only sending is measured. */
    public function testSendingAFullRequestHoldsEachPayloadOnce(): void
    {
        ini_set('memory_limit', '512M');
        $this->seedTraces(100, static function (): string {
            return random_bytes(160 * 1024);
        });
        $this->startIngest();

        self::assertSame(0, $this->finish($this->startSync('key-one')), $this->log('key-one'));

        self::assertCount(100, $this->requests()[0]['traces']);
        $peak = preg_match('/peak=(\d+)/', $this->log('key-one'), $match) === 1 ? (int) $match[1] : 0;
        self::assertGreaterThan(0, $peak, $this->log('key-one'));
        if (getenv('PERFBASE_TEST_SHOW_PEAK')) {
            fwrite(STDERR, sprintf("\nfile: peak %.1f MB\n", $peak / 1048576));
        }
        // 16 MB of payloads, held once: the body goes to disk as it is built.
        self::assertLessThan(36 * 1048576, $peak);
    }

    /** The ingest limits the whole body, not the payloads in it. */
    public function testTheFramingCountsTowardsTheSizeOfARequest(): void
    {
        ini_set('memory_limit', '512M');
        // 96 bytes under 16 MB together, so only the framing takes them over.
        $payloads = [];
        for ($i = 0; $i < 16; $i++) {
            $payloads[] = random_bytes(1048570);
            $this->buffer()->store($payloads[$i], '1.0.0', 1);
        }
        $this->startIngest();

        self::assertSame(0, $this->finish($this->startSync('key-one')), $this->log('key-one'));

        $requests = $this->requests();
        self::assertCount(2, $requests);
        $sent = [];
        foreach ($requests as $request) {
            $sent = array_merge($sent, array_column($request['traces'], 'sha1'));
        }
        self::assertEqualsCanonicalizing(array_map('sha1', $payloads), $sent);
        self::assertSame(0, $this->buffer()->count());
    }

    public function testATraceTooLargeForAnyRequestDoesNotBlockTheOthers(): void
    {
        ini_set('memory_limit', '512M');
        // Fits the limit alone, not with the framing around it.
        $this->buffer()->store(str_repeat('x', 16 * 1048576 - 50), '1.0.0', 1);
        sleep(1);
        $this->buffer()->store('second', '1.0.0', 1);
        $this->buffer()->store('third', '1.0.0', 1);
        $this->startIngest();

        self::assertSame(0, $this->finish($this->startSync('key-one')), $this->log('key-one'));

        $requests = $this->requests();
        self::assertCount(1, $requests);
        self::assertEqualsCanonicalizing([sha1('second'), sha1('third')], array_column($requests[0]['traces'], 'sha1'));
        self::assertSame(0, $this->buffer()->count());
        // Not assertMatchesRegularExpression(), which PHPUnit 9.0 lacks.
        self::assertSame(1, preg_match(
            '/Perfbase: the ingest refused trace [0-9a-f-]{36} \(413\), it is deleted\./',
            $this->log('key-one')
        ));
    }

    /**
     * @param array<string, mixed> $config
     */
    private function configFile(array $config = []): string
    {
        $file = $this->directory . '/perfbase-' . md5(serialize($config)) . '.php';
        file_put_contents($file, '<?php return ' . var_export($this->settings($config), true) . ';');

        return $file;
    }

    private function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertNotFalse($socket);
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);

        return $port;
    }

    private function startIngest(): void
    {
        $this->ingest = $this->directory . '/ingest';
        if (!is_dir($this->ingest)) {
            mkdir($this->ingest, 0700, true);
        }
        $this->port = $this->freePort();

        $this->processes[0] = $this->start(
            [PHP_BINARY, '-d', 'post_max_size=0', '-d', 'memory_limit=256M', '-S', "127.0.0.1:$this->port", __DIR__ . '/../fixtures/ingest.php'],
            ['INGEST_DIR' => $this->ingest],
            'ingest'
        );
        $this->waitFor(function (): bool {
            $socket = @fsockopen('127.0.0.1', $this->port);

            return $socket !== false && fclose($socket);
        });
    }

    /** @return resource */
    private function startSync(string $apiKey, string $gate = '')
    {
        return $this->processes[] = $this->start(
            [
                PHP_BINARY, '-d', 'memory_limit=' . (getenv('PERFBASE_TEST_WORKER_MEMORY') ?: '128M'),
                __DIR__ . '/../fixtures/worker.php', 'sync', '--config=' . $this->configFile(['api_key' => $apiKey]),
            ],
            ['PERFBASE_WORKER_URL' => "http://127.0.0.1:$this->port", 'PERFBASE_WORKER_GATE' => $gate],
            $apiKey
        );
    }

    /**
     * @param list<string> $command
     * @param array<string, string> $environment
     * @return resource
     */
    private function start(array $command, array $environment, string $name)
    {
        $output = ['file', $this->directory . "/$name.log", 'a'];
        $process = proc_open($command, [1 => $output, 2 => $output], $pipes, null, $environment + getenv());
        if (!is_resource($process)) {
            throw new RuntimeException('Cannot start a process');
        }

        return $process;
    }

    private function log(string $name): string
    {
        return (string) @file_get_contents($this->directory . "/$name.log");
    }

    /** @param resource $process */
    private function finish($process): int
    {
        $code = -1;
        $this->waitFor(static function () use ($process, &$code): bool {
            // PHP 7.4 declares that this can fail.
            $status = array_merge(['exitcode' => -1, 'running' => false], (array) proc_get_status($process));
            $code = (int) $status['exitcode'];

            return !$status['running'];
        });

        return $code;
    }

    private function waitFor(callable $condition): void
    {
        $until = microtime(true) + 120;
        while (!$condition()) {
            if (microtime(true) > $until) {
                $logs = '';
                foreach (glob($this->directory . '/*.log') ?: [] as $log) {
                    $logs .= file_get_contents($log);
                }
                self::fail('Timed out. ' . substr($logs, -2000));
            }
            usleep(20000);
        }
    }

    /** @return array<int, array<string, mixed>> */
    private function requests(): array
    {
        clearstatcache();
        $requests = [];
        foreach (glob($this->ingest . '/request-*.json') ?: [] as $file) {
            $request = json_decode((string) file_get_contents($file), true);
            if (is_array($request)) {
                $requests[] = $request;
            }
        }

        return $requests;
    }
}
