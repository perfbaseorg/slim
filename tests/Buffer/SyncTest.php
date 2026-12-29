<?php

namespace Perfbase\Slim\Tests\Buffer;

use Perfbase\Slim\Buffer\Uploader;
use Perfbase\Slim\Cli\BufferCommand;

class SyncTest extends BufferTestCase
{
    /** @var array<int, array<int, array{header: array<string, mixed>, payload: string}>> */
    private array $requests = [];

    /** @var array<int, array<string, mixed>> */
    private array $calls = [];

    private string $output = '';

    private ?Uploader $uploader = null;

    public function testSendsOldestFirstInRequestsOfAHundred(): void
    {
        $this->seedTraces(250);
        $this->fakeIngest();

        self::assertSame(0, $this->sync());

        self::assertSame([100, 100, 50], array_map('count', $this->requests));
        $payloads = array_column(array_merge(...$this->requests), 'payload');
        self::assertSame('trace-0', $payloads[0]);
        self::assertSame('trace-249', $payloads[249]);
        self::assertSame(['id', 'w', 'v', 't'], array_keys($this->requests[0][0]['header']));
        self::assertSame(0, $this->buffer()->count());
        self::assertStringContainsString('Sent 250 traces.', $this->output);
        self::assertSame('https://ingest.test/v1/submit', $this->calls[0]['url']);
        self::assertSame(
            ['Authorization' => 'Bearer test-api-key', 'Content-Type' => 'application/vnd.perfbase.batch'],
            $this->calls[0]['headers']
        );
        // The set timeout is for connecting; one bulk upload has a minute.
        self::assertSame([5, 60], [$this->calls[0]['connect'], $this->calls[0]['timeout']]);
    }

    public function testARequestHoldsAtMostSixteenMegabytes(): void
    {
        ini_set('memory_limit', '512M');
        $buffer = $this->buffer();
        foreach (['a', 'b', 'c'] as $letter) {
            $buffer->store(str_repeat($letter, 7 * 1048576), '1.0.0', 1);
            sleep(1);
        }
        $this->fakeIngest();

        self::assertSame(0, $this->sync());
        self::assertSame([2, 1], array_map('count', $this->requests));
    }

    public function testNothingWaitingAndDryRun(): void
    {
        $this->fakeIngest();

        self::assertSame(0, $this->sync());
        self::assertStringContainsString('Sent 0 traces.', $this->output);

        $this->seedTraces(2);
        self::assertSame(0, $this->sync(['--dry-run']));
        self::assertStringContainsString('2 traces waiting (', $this->output);
        self::assertSame(2, $this->buffer()->count());
        self::assertCount(0, $this->requests);
    }

    public function testEachTraceIsKeptOrDeletedByItsAnswer(): void
    {
        $this->seedTraces(8);
        // In order of the traces; null means the answer does not name it.
        $statuses = [202, 400, 413, 415, 422, 429, 503, null];
        $this->fakeIngest(static function (array $trace) use ($statuses): ?int {
            return $statuses[(int) substr($trace['payload'], 6)];
        });

        self::assertSame(0, $this->sync());

        self::assertSame(['trace-5', 'trace-6', 'trace-7'], array_column($this->waiting(), 'payload'));
        self::assertCount(4, $this->logs());
        self::assertStringNotContainsString('trace-1', implode('', $this->logs()));
    }

    /** @return array<string, array{int}> */
    public static function outages(): array
    {
        return [
            'no answer' => [0],
            'server error' => [500],
            'month full' => [429],
            'key refused' => [401],
            'forbidden' => [403],
        ];
    }

    /**
     * @dataProvider outages
     */
    public function testRequestThatFailsKeepsEverythingAndStops(int $status): void
    {
        $this->seedTraces(150);
        $this->answer($status === 0 ? null : [$status, 'nope']);

        self::assertSame(1, $this->sync());

        self::assertCount(1, $this->calls);
        self::assertCount(150, $this->waiting());
        self::assertCount(1, $this->logs());
    }

    public function testAnswerThatTakesNoTraceStopsTheRun(): void
    {
        $this->seedTraces(150);
        $this->fakeIngest(static function (): int {
            return 429;
        });

        self::assertSame(1, $this->sync());
        self::assertCount(1, $this->requests);
        self::assertCount(150, $this->waiting());
    }

    public function testAnswerWithoutResultsKeepsEverything(): void
    {
        $this->seedTraces(2);
        $this->answer([200, '<html>hello</html>']);

        self::assertSame(1, $this->sync());
        self::assertCount(2, $this->waiting());
    }

    public function testARunAfterAFailedOneSendsEverything(): void
    {
        $this->seedTraces(2);
        $this->answer([500, '']);
        self::assertSame(1, $this->sync());

        $this->fakeIngest();
        self::assertSame(0, $this->sync());
        self::assertCount(2, $this->requests[0]);
    }

    public function testMissingKeyKeepsEverything(): void
    {
        $this->seedTraces(2);

        self::assertSame(1, $this->sync([], ['api_key' => '', 'enabled' => false]));

        self::assertStringContainsString('API key is required. The traces are kept.', $this->output);
        self::assertCount(2, $this->waiting());
    }

    public function testOldTracesAreDeletedUnsent(): void
    {
        $this->seedTraces(3);
        $this->fakeIngest();
        foreach (array_slice($this->files(), 0, 2) as $file) {
            rename($file, dirname($file) . '/' . (time() - 7200) . '000000' . substr(basename($file), 16));
        }

        self::assertSame(0, $this->sync([], ['sending' => ['max_age_hours' => '1']]));

        self::assertCount(1, $this->requests[0]);
        self::assertStringContainsString('deleted 2 traces', $this->logs()[0]);
        self::assertSame(0, $this->buffer()->count());
    }

    public function testDamagedFilesAreRemovedAndTheOthersSent(): void
    {
        $this->seedTraces(6);
        $files = $this->files();
        file_put_contents($files[0], '');
        file_put_contents($files[1], "not json\nabc");
        file_put_contents($files[2], substr((string) file_get_contents($files[2]), 0, -2));
        // Headers the ingest would refuse the whole request for.
        file_put_contents($files[3], str_replace('"w":1', '"w":0', (string) file_get_contents($files[3])));
        file_put_contents($files[4], str_replace('"v":"1.0.0"', '"v":""', (string) file_get_contents($files[4])));
        $this->fakeIngest();

        self::assertSame(0, $this->sync());

        self::assertCount(1, $this->requests[0]);
        self::assertStringContainsString('removed 5 damaged', $this->logs()[0]);
        self::assertSame([], $this->files());
    }

    public function testATraceWithAHeaderTheIngestCannotReadIsDropped(): void
    {
        $this->seedTraces(2);
        $this->buffer()->store('long', str_repeat('9', 2000), 1);
        // Not UTF-8, so no JSON can be made of it: no header line is written.
        $this->buffer()->store('bytes', "1.0\xff", 1);
        $this->fakeIngest();

        self::assertSame(0, $this->sync());

        self::assertSame(['trace-0', 'trace-1'], array_column($this->requests[0], 'payload'));
        self::assertSame([], $this->files());
        self::assertStringContainsString('removed 2 damaged traces.', $this->logs()[0]);
    }

    public function testClaimOfADeadRunRunsOut(): void
    {
        $this->seedTraces(2);
        $this->buffer()->claim('dead');
        $this->fakeIngest();

        self::assertSame(0, $this->sync());
        self::assertCount(0, $this->requests);

        foreach ($this->files() as $file) {
            self::assertEqualsWithDelta(time() + 120, (int) explode('-', (string) strstr($file, 'claim-'))[1], 5);
            rename($file, (string) preg_replace('/claim-\d+-/', 'claim-' . (time() - 1) . '-', $file));
        }

        self::assertSame(0, $this->sync());
        self::assertCount(2, $this->requests[0]);
        self::assertSame(0, $this->buffer()->count());
    }

    public function testUnreadableFolderSaysWhoShouldRunIt(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped('root reads every folder.');
        }
        $this->seedTraces(1);
        chmod($this->directory . '/buffer', 0);

        self::assertSame(1, $this->sync());
        chmod($this->directory . '/buffer', 0700);

        self::assertStringContainsString('as the user of your app', $this->output);
    }

    public function testTheAdviceOfAFolderThatCannotBeReadReachesTheOperator(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped('root reads every folder.');
        }
        $this->seedTraces(1, static function (): string {
            return 'secretPayload';
        });
        chmod($this->directory . '/buffer', 0);

        try {
            foreach ([['sync'], ['sync', '--dry-run'], ['clear']] as $command) {
                file_put_contents($this->directory . '/php.log', '');
                self::assertSame(1, $this->command($command));

                foreach ([$this->output, implode("\n", $this->logs())] as $shown) {
                    self::assertStringContainsString('as the user of your app', $shown);
                    self::assertStringNotContainsString('secretPayload', $shown);
                }
            }
        } finally {
            chmod($this->directory . '/buffer', 0700);
        }
    }

    public function testClearAsksUnlessForced(): void
    {
        $this->seedTraces(3);

        self::assertSame(0, $this->command(['clear'], [], "no\n"));
        self::assertStringContainsString('Delete 3 waiting traces unsent?', $this->output);
        self::assertCount(3, $this->waiting());

        // Without a person to ask, nothing goes.
        self::assertSame(0, $this->command(['clear']));
        self::assertCount(3, $this->waiting());

        self::assertSame(0, $this->command(['clear', '--force']));
        self::assertStringContainsString('Deleted 3 traces.', $this->output);
        self::assertSame(0, $this->buffer()->count());

        $this->seedTraces(1);
        self::assertSame(0, $this->command(['clear'], [], "y\n"));
        self::assertSame(0, $this->buffer()->count());
    }

    public function testInSyncModeThereIsNothingToSendOrClear(): void
    {
        foreach (['sync', 'clear'] as $command) {
            self::assertSame(0, $this->command([$command], ['sending' => ['mode' => 'sync']]));
            self::assertStringContainsString('nothing is buffered', $this->output);
        }
    }

    public function testCommandsFailWhenTheFolderCannotBeUsed(): void
    {
        foreach (['sync', 'clear'] as $command) {
            self::assertSame(1, $this->command([$command], ['sending' => ['file' => ['path' => 'relative']]]));
            self::assertStringContainsString('cannot be used', $this->output);
        }
    }

    public function testTheConfigFileMayComeFromTheEnvironment(): void
    {
        $file = $this->configFile();
        putenv('PERFBASE_CONFIG=' . $file);
        try {
            self::assertSame(0, $this->runCommand(['sync', '--dry-run']));
        } finally {
            putenv('PERFBASE_CONFIG');
        }
        self::assertStringContainsString('0 traces waiting', $this->output);
    }

    /** @return array<string, array{array<int, string>, string}> */
    public static function mistakes(): array
    {
        return [
            'no command' => [[], 'Usage:'],
            'unknown command' => [['send', '--config=x'], 'Usage:'],
            'unknown option' => [['sync', '--config=x', '--force'], 'Usage:'],
            'option that show has not' => [['show', '--config=x', '--run=job'], 'Usage:'],
            'no config' => [['sync'], 'Usage:'],
            'missing config' => [['sync', '--config=/nowhere.php'], 'there is no config file'],
        ];
    }

    /**
     * @dataProvider mistakes
     * @param array<int, string> $arguments
     */
    public function testMistakesAreExplained(array $arguments, string $expected): void
    {
        self::assertSame(1, $this->runCommand($arguments));
        self::assertStringContainsString($expected, $this->output);
    }

    public function testInvalidConfigIsExplained(): void
    {
        file_put_contents($this->directory . '/bad.php', '<?php return ["sample_rate" => 7];');
        self::assertSame(1, $this->runCommand(['sync', '--config=' . $this->directory . '/bad.php']));
        self::assertStringContainsString('sample_rate', $this->output);

        file_put_contents($this->directory . '/none.php', '<?php');
        self::assertSame(1, $this->runCommand(['sync', '--config=' . $this->directory . '/none.php']));
        self::assertStringContainsString('must return an array', $this->output);
    }

    /**
     * @param array<string, mixed> $config
     */
    private function configFile(array $config = []): string
    {
        $file = $this->directory . '/perfbase.php';
        file_put_contents($file, '<?php return ' . var_export($this->settings($config), true) . ';');
        clearstatcache();
        if (function_exists('opcache_invalidate')) {
            opcache_invalidate($file, true);
        }

        return $file;
    }

    /**
     * @param array<int, string> $flags
     * @param array<string, mixed> $config
     */
    private function sync(array $flags = [], array $config = []): int
    {
        return $this->command(array_merge(['sync'], $flags), $config);
    }

    /**
     * @param array<int, string> $arguments
     * @param array<string, mixed> $config
     */
    private function command(array $arguments, array $config = [], string $typed = ''): int
    {
        $arguments[] = '--config=' . $this->configFile($config);

        return $this->runCommand($arguments, $typed);
    }

    /**
     * @param array<int, string> $arguments
     */
    private function runCommand(array $arguments, string $typed = ''): int
    {
        $input = fopen('php://memory', 'w+b');
        $output = fopen('php://memory', 'w+b');
        self::assertNotFalse($input);
        self::assertNotFalse($output);
        fwrite($input, $typed);
        rewind($input);

        $code = (new BufferCommand($input, $output, $this->uploader))->run($arguments);

        rewind($output);
        $this->output = (string) stream_get_contents($output);

        return $code;
    }

    /** @param array{0: int, 1: string}|null $response */
    private function answer(?array $response): void
    {
        $this->useUploader(static function () use ($response): ?array {
            return $response;
        });
    }

    private function fakeIngest(?callable $status = null): void
    {
        $this->useUploader(function (string $body) use ($status): array {
            $this->requests[] = $traces = self::parseBatch($body);
            $results = [];
            foreach ($traces as $trace) {
                $code = $status === null ? 202 : $status($trace);
                if ($code !== null) {
                    $results[] = ['id' => $trace['header']['id'], 'status' => $code];
                }
            }

            return [200, (string) json_encode(['results' => $results])];
        });
    }

    private function useUploader(\Closure $answer): void
    {
        $record = function (array $call): void {
            $this->calls[] = $call;
        };
        $this->uploader = new class ($answer, $record) extends Uploader {
            private \Closure $answer;

            private \Closure $record;

            public function __construct(\Closure $answer, \Closure $record)
            {
                $this->answer = $answer;
                $this->record = $record;
            }

            public function post(string $url, array $headers, $body, int $length, int $connectTimeout, int $timeout, ?string $proxy): ?array
            {
                ($this->record)(['url' => $url, 'headers' => $headers, 'length' => $length, 'connect' => $connectTimeout, 'timeout' => $timeout]);
                $bytes = (string) stream_get_contents($body);
                \PHPUnit\Framework\Assert::assertSame($length, strlen($bytes));

                return ($this->answer)($bytes);
            }
        };
    }

    /**
     * The request body, read back.
     *
     * @return array<int, array{header: array<string, mixed>, payload: string}>
     */
    private static function parseBatch(string $body): array
    {
        self::assertSame('PBB1', substr($body, 0, 4));
        $offset = 4;
        $next = static function () use ($body, &$offset): string {
            $length = (int) (unpack('N', substr($body, $offset, 4)) ?: [1 => -1])[1];
            $part = substr($body, $offset + 4, $length);
            self::assertSame($length, strlen($part));
            $offset += 4 + $length;

            return $part;
        };

        $traces = [];
        while ($offset < strlen($body)) {
            $traces[] = ['header' => json_decode($next(), true), 'payload' => $next()];
        }

        return $traces;
    }
}
