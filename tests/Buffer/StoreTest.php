<?php

namespace Perfbase\Slim\Tests\Buffer;

use Perfbase\SDK\Perfbase;
use Perfbase\Slim\Buffer\Sending;
use Perfbase\Slim\Slim3\PerfbaseMiddleware as Slim3Middleware;
use Perfbase\Slim\Slim4\PerfbaseMiddleware as Slim4Middleware;
use Perfbase\Slim\Support\PerfbaseConfig;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

class StoreTest extends BufferTestCase
{
    /** @return array<string, array{string}> */
    public static function entrypoints(): array
    {
        return ['slim3' => ['slim3'], 'slim4' => ['slim4'], 'cli' => ['cli']];
    }

    /**
     * @dataProvider entrypoints
     */
    public function testFinishedTraceIsStoredAndNotSent(string $entrypoint): void
    {
        $this->runEntrypoint($entrypoint);

        self::assertSame([], $this->sdkHttp->uploads);
        $traces = $this->waiting();
        self::assertCount(1, $traces);
        $payload = json_decode($traces[0]['payload'], true);
        self::assertSame(['work'], $payload['calls']);
        self::assertSame('0', $payload['attributes']['feature_flags']);
        self::assertSame(1, $traces[0]['w']);
        self::assertSame('0.1.0', $traces[0]['v']);
        self::assertSame(1, preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $traces[0]['id']));
        self::assertEqualsWithDelta(time(), strtotime($traces[0]['t']), 5);
        self::assertSame([], $this->extension->calls);
        self::assertSame([], $this->logs());
    }

    /**
     * @dataProvider entrypoints
     */
    public function testSyncSendsAsBefore(string $entrypoint): void
    {
        $this->runEntrypoint($entrypoint, ['sending' => ['mode' => 'sync']]);

        self::assertCount(1, $this->sdkHttp->uploads);
        self::assertSame(['work'], $this->sdkHttp->uploads[0]['calls']);
        self::assertSame([], $this->files());
    }

    /** @return array<string, array{string}> */
    public static function modes(): array
    {
        return ['sync' => ['sync'], 'file' => ['file']];
    }

    /**
     * @dataProvider modes
     */
    public function testSecondJobHoldsNothingOfTheFirst(string $mode): void
    {
        $config = ['sending' => ['mode' => $mode]];

        $this->profile('app:first', 'firstJob', $config);
        usleep(2000);
        $this->profile('app:second', 'secondJob', $config);

        $payloads = $mode === 'sync' ? $this->sdkHttp->uploads : array_map(static function (array $trace): array {
            return json_decode($trace['payload'], true);
        }, $this->waiting());
        self::assertCount(2, $payloads);
        usort($payloads, static function (array $a, array $b): int {
            return strcmp($a['attributes']['action'], $b['attributes']['action']);
        });
        self::assertSame(['secondJob'], $payloads[1]['calls']);
        self::assertStringNotContainsString('app:first', (string) json_encode($payloads[1]));
    }

    /**
     * @dataProvider modes
     */
    public function testPersonalDataOfAnExceptionIsInNoTraceAndNoLog(string $mode): void
    {
        $this->profile(
            'app:first',
            'job',
            ['sending' => ['mode' => $mode]],
            new \RuntimeException('No user ada@example.test, token tok_4f9a')
        );

        $stored = $mode === 'sync'
            ? (string) json_encode($this->sdkHttp->uploads)
            : implode('', array_column($this->waiting(), 'payload'));
        self::assertStringContainsString('RuntimeException', $stored);
        foreach ([$stored, implode('', $this->logs())] as $text) {
            self::assertStringNotContainsString('ada@example.test', $text);
            self::assertStringNotContainsString('tok_4f9a', $text);
        }
    }

    public function testFolderThatCannotBeWrittenLosesTheTraceOnly(): void
    {
        file_put_contents($this->directory . '/buffer', 'a file where the folder should be');

        $this->profile('app:first', 'job');

        self::assertCount(1, $this->logs());
        self::assertStringContainsString('could not be stored', $this->logs()[0]);
        self::assertStringNotContainsString('job', $this->logs()[0]);
        self::assertSame([], $this->extension->calls);
    }

    public function testExtensionWithoutDataIsReportedAndLeftEmpty(): void
    {
        $extension = new class () extends \Perfbase\Slim\Tests\FakeExtension {
            public function getSpanData(string $spanName = ''): string
            {
                return '';
            }
        };
        $this->extension = $extension;

        $this->profile('app:first', 'job');

        self::assertSame([], $this->files());
        self::assertSame([], $this->extension->calls);
        self::assertStringContainsString('Extension returned no usable trace', $this->logs()[0]);
    }

    public function testFullBufferDropsTheTraceAndLogsOnceAcrossRequests(): void
    {
        $config = ['sending' => ['max_megabytes' => 1]];
        $this->buffer($config)->store(str_repeat('x', 900000), '1.0.0', 1);
        $this->buffer($config)->renewRememberedBytes();

        $this->buffer($config)->store(str_repeat('x', 900000), '1.0.0', 1);
        $this->buffer($config)->store(str_repeat('x', 900000), '1.0.0', 1);

        self::assertCount(1, $this->files());
        self::assertCount(1, $this->logs());
        self::assertStringContainsString('buffer is full', $this->logs()[0]);
    }

    public function testOneTraceLargerThanTheWholeBufferIsDropped(): void
    {
        $this->buffer(['sending' => ['max_megabytes' => 1]])->store(str_repeat('x', 2 * 1048576), '1.0.0', 1);

        self::assertSame([], $this->files());
    }

    public function testSizeIsNotAddedUpOnEveryRequest(): void
    {
        $config = ['sending' => ['max_megabytes' => 1]];
        $buffer = $this->buffer($config);
        $buffer->store('small', '1.0.0', 1);
        $buffer->store('small', '1.0.0', 1);
        // The total is remembered: a file added behind its back is not seen yet.
        file_put_contents($this->directory . '/buffer/' . str_repeat('1', 16) . '-ab.trace', str_repeat('x', 2000000));

        $buffer->store('third', '1.0.0', 1);
        self::assertCount(4, $this->files());

        // Ten seconds later it is added up again.
        touch($this->directory . '/buffer/.bytes', time() - 11);
        $buffer->store('fourth', '1.0.0', 1);
        self::assertCount(4, $this->files());
    }

    public function testFilesAreReadableByTheirOwnerOnly(): void
    {
        $umask = umask(0);
        try {
            $this->buffer()->store('trace', '1.0.0', 1);
        } finally {
            umask($umask);
        }

        self::assertSame(0700, fileperms($this->directory . '/buffer') & 0777);
        self::assertSame(0600, fileperms($this->files()[0]) & 0777);
    }

    public function testDiskThatFillsUpLeavesNoPartOfATrace(): void
    {
        $directory = getenv('PERFBASE_TEST_FULL_DISK');
        if (!$directory) {
            self::markTestSkipped('Set PERFBASE_TEST_FULL_DISK to a folder on a volume of about 1 MB.');
        }

        $this->buffer(['sending' => ['file' => ['path' => $directory . '/buffer']]])
            ->store(str_repeat('x', 4 * 1048576), '1.0.0', 1);

        self::assertStringContainsString('could not be stored', $this->logs()[0]);
        self::assertSame([], array_values(array_diff((array) scandir($directory . '/buffer'), ['.', '..', '.gitignore', '.bytes'])));
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function oldSettings(): array
    {
        return [
            'no sending at all' => [[]],
            'empty' => [['sending' => []]],
            'null' => [['sending' => null]],
            'unset environment variable' => [['sending' => ['mode' => false]]],
            'empty environment variable' => [['sending' => ['mode' => '']]],
        ];
    }

    /**
     * @dataProvider oldSettings
     * @param array<string, mixed> $settings
     */
    public function testSettingsWithoutTheNewOnesKeepWorking(array $settings): void
    {
        $sending = new Sending(PerfbaseConfig::from(['enabled' => true, 'api_key' => 'k'] + $settings));

        self::assertNull($sending->buffer());
        self::assertSame(100 * 1048576, $sending->maxBytes());
        self::assertSame(86400, $sending->maxAgeSeconds());
        self::assertSame([], $this->logs());
    }

    public function testUnknownModeIsReportedOnceAndSendsAtOnce(): void
    {
        $this->profile('app:first', 'job', ['sending' => ['mode' => 'database']]);
        $this->profile('app:second', 'job', ['sending' => ['mode' => 'database']]);

        self::assertCount(2, $this->sdkHttp->uploads);
        self::assertSame(['Perfbase: unknown sending.mode, using sync. Use sync or file.'], $this->logs());
    }

    public function testUnknownModeIsThrownInDebugAndLeavesTheExtensionEmpty(): void
    {
        $runner = new \Perfbase\Slim\Cli\CliTraceRunner(
            $this->settings(['debug' => true, 'sending' => ['mode' => 'redis']]),
            $this->clientFactory(),
            $this->extension
        );

        try {
            $runner->profile('app:first', function (): void {
                $this->extension->call('job');
            });
            self::fail('Expected an exception.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('unknown sending.mode', $exception->getMessage());
        }

        self::assertSame([], $this->extension->calls);
    }

    /** @return array<string, array{mixed}> */
    public static function missingFolders(): array
    {
        return ['none' => [null], 'empty' => [''], 'unset variable' => [false], 'relative' => ['var/perfbase']];
    }

    /**
     * @dataProvider missingFolders
     * @param mixed $path
     */
    public function testWithoutAnAbsoluteFolderTracesAreSentAtOnce($path): void
    {
        $this->profile('app:first', 'job', ['sending' => ['file' => ['path' => $path]]]);

        self::assertCount(1, $this->sdkHttp->uploads);
        self::assertStringContainsString('an absolute path outside the web folder', $this->logs()[0]);
    }

    /** @return array<string, array{string, bool}> */
    public static function folders(): array
    {
        return [
            'the web folder' => ['public', true],
            'below it' => ['public/storage/perfbase', true],
            'by way of ..' => ['var/../public/perfbase', true],
            'by way of a link' => ['link/perfbase', true],
            'beside it' => ['var/perfbase', false],
            'a name that starts alike' => ['public-traces', false],
        ];
    }

    /**
     * @dataProvider folders
     */
    public function testAFolderInsideTheWebFolderIsRefused(string $folder, bool $refused): void
    {
        mkdir($this->directory . '/public', 0700);
        mkdir($this->directory . '/var', 0700);
        symlink($this->directory . '/public', $this->directory . '/link');
        $sending = new Sending(
            PerfbaseConfig::from($this->settings(['sending' => ['file' => ['path' => $this->directory . '/' . $folder]]])),
            $this->extension,
            ['DOCUMENT_ROOT' => $this->directory . '/public'],
            'fpm-fcgi'
        );

        self::assertSame($refused, $sending->buffer() === null);
        self::assertSame($refused ? 1 : 0, count($this->logs()));
    }

    public function testTheFrontControllersFolderCountsWhenThereIsNoDocumentRoot(): void
    {
        $config = PerfbaseConfig::from($this->settings(['sending' => ['file' => ['path' => $this->directory . '/public/x']]]));
        $server = ['SCRIPT_FILENAME' => $this->directory . '/public/index.php'];

        self::assertNull((new Sending($config, null, $server, 'apache2handler'))->buffer());
        // A command line has no web folder.
        self::assertNotNull((new Sending($config, null, $server, 'cli'))->buffer());
    }

    /**
     * A real web server, so that DOCUMENT_ROOT and the SAPI are the real ones.
     */
    public function testBehindAWebServer(): void
    {
        mkdir($this->directory . '/public', 0700);
        copy(__DIR__ . '/../fixtures/front.php', $this->directory . '/public/index.php');
        $code = (string) file_get_contents($this->directory . '/public/index.php');
        file_put_contents(
            $this->directory . '/public/index.php',
            str_replace("__DIR__ . '/../../vendor/autoload.php'", var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true), $code)
        );

        $inside = $this->request($this->directory . '/public/traces');
        $outside = $this->request($this->directory . '/var/traces');

        self::assertSame('ok', $inside);
        self::assertSame('ok', $outside);
        self::assertFalse(is_dir($this->directory . '/public/traces'));
        self::assertCount(1, glob($this->directory . '/var/traces/*.trace') ?: []);
        self::assertStringContainsString(
            'inside the web folder',
            (string) file_get_contents($this->directory . '/server.log')
        );
    }

    private function request(string $buffer): string
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertNotFalse($socket);
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        $log = ['file', $this->directory . '/server.log', 'a'];
        $process = proc_open(
            [PHP_BINARY, '-d', 'log_errors=1', '-d', 'error_log=' . $this->directory . '/server.log', '-S', "127.0.0.1:$port", '-t', $this->directory . '/public'],
            [1 => $log, 2 => $log],
            $pipes,
            null,
            ['PERFBASE_BUFFER' => $buffer] + getenv()
        );
        self::assertNotFalse($process);
        try {
            for ($i = 0; $i < 500 && !($client = @fsockopen('127.0.0.1', $port)); $i++) {
                usleep(20000);
            }

            return (string) file_get_contents("http://127.0.0.1:$port/");
        } finally {
            proc_terminate($process, 9);
            proc_close($process);
        }
    }

    /**
     * @param array<string, mixed> $config
     */
    private function runEntrypoint(string $entrypoint, array $config = []): void
    {
        if ($entrypoint === 'cli') {
            $this->profile('app:first', 'work', $config);

            return;
        }

        $request = $this->createRequest('GET', 'https://example.com/articles');
        if ($entrypoint === 'slim3') {
            $middleware = new Slim3Middleware($this->settings($config), $this->clientFactory(), $this->extension);
            $middleware($request, $this->createResponse(), function ($request, $response) {
                $this->extension->call('work');

                return $response;
            });

            return;
        }

        $middleware = new Slim4Middleware($this->settings($config), $this->clientFactory(), $this->extension);
        $handler = new class ($this->extension, $this->createResponse()) implements RequestHandlerInterface {
            private \Perfbase\Slim\Tests\FakeExtension $extension;

            private ResponseInterface $response;

            public function __construct(\Perfbase\Slim\Tests\FakeExtension $extension, ResponseInterface $response)
            {
                $this->extension = $extension;
                $this->response = $response;
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $this->extension->call('work');

                return $this->response;
            }
        };
        $middleware->process($request, $handler);
    }
}
