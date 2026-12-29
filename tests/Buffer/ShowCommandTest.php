<?php

namespace Perfbase\Slim\Tests\Buffer;

use Perfbase\Slim\Cli\BufferCommand;
use Perfbase\Slim\Support\TraceText;

class ShowCommandTest extends BufferTestCase
{
    private string $output = '';

    protected function tearDown(): void
    {
        unset($GLOBALS['perfbase_test_no_decoder']);
        parent::tearDown();
    }

    /** @param array<string, mixed> $config */
    private function show(array $config = []): int
    {
        $file = $this->directory . '/perfbase.php';
        file_put_contents($file, '<?php return ' . var_export($this->settings($config), true) . ';');

        $input = fopen('php://memory', 'r+');
        $output = fopen('php://memory', 'r+');
        assert(is_resource($input) && is_resource($output));
        $code = (new BufferCommand($input, $output))->run(['show', '--config=' . $file]);
        rewind($output);
        $this->output = (string) stream_get_contents($output);

        return $code;
    }

    public function testTheNewestWaitingTraceIsPrintedAndStays(): void
    {
        self::assertSame(0, $this->show());
        self::assertSame("No trace is waiting.\n", $this->output);

        $this->profile('older', 'olderCall');
        usleep(2000);
        $this->profile('newer', 'newerCall');

        self::assertSame(0, $this->show());
        self::assertStringContainsString('newerCall', $this->output);
        self::assertStringNotContainsString('olderCall', $this->output);
        self::assertSame(2, $this->buffer()->count());
        self::assertCount(2, $this->waiting(), 'Neither claimed nor damaged');
        self::assertSame([], $this->sdkHttp->uploads, 'Nothing is sent');
    }

    public function testATraceThatIsClaimedStaysClaimed(): void
    {
        $this->seedTraces(1);
        $this->buffer()->claim('running');
        $files = $this->files();

        $this->show();

        self::assertSame($files, $this->files());
    }

    public function testNothingWaitsWhenTracesAreSentAtOnce(): void
    {
        self::assertSame(1, $this->show(['sending' => ['mode' => 'sync']]));
        self::assertStringContainsString('set sending.mode to "file"', $this->output);
    }

    public function testAModeThatCannotBeUsedIsNotCalledSync(): void
    {
        self::assertSame(1, $this->show(['sending' => ['file' => ['path' => 'relative']]]));
        self::assertStringContainsString('cannot be used', $this->output);
    }

    public function testAnExtensionThatCannotDecodeIsNamed(): void
    {
        $GLOBALS['perfbase_test_no_decoder'] = true;

        self::assertSame(1, $this->show());
        self::assertStringContainsString('Update it', $this->output);
    }

    public function testADamagedTraceIsNamed(): void
    {
        $this->seedTraces(1);

        self::assertSame(1, $this->show());
        self::assertSame("The trace is damaged.\n", $this->output);
    }

    public function testATraceOfTheInstalledExtensionReadsAsText(): void
    {
        if (!extension_loaded('perfbase') || !function_exists('perfbase_decode')) {
            self::markTestSkipped('Needs an extension that can decode');
        }

        perfbase_enable('real', 0);
        usleep(2000);
        perfbase_disable('real');
        $trace = perfbase_decode((string) perfbase_get_data());
        perfbase_reset();
        self::assertIsArray($trace);

        $text = '';
        foreach (TraceText::lines($trace) as $line) {
            $text .= $line . "\n";
        }
        self::assertStringContainsString('calls of "real":', $text);
        self::assertStringContainsString('usleep', $text);
    }

    public function testATraceReadsAsText(): void
    {
        $lines = [];
        foreach (TraceText::lines([
            'formatVersion' => 2,
            'attributes' => ['action' => "GET /\e[31mx", 'empty' => ''],
            'exceptions' => ['count' => 1, 'samples' => [['class' => 'A', 'handled' => false, 'line' => null]]],
            'histogram' => ['timeMs' => [0, 25]],
            'processes' => [],
            'spans' => ['http' => [
                ['name' => 'main', 'depth' => 0],
                [
                    'name' => 'PDO::query', 'depth' => 1, 'callCount' => 2, 'totalWallTime' => 1500,
                    'details' => ['query' => 'SELECT <info>?</info>'],
                    'numbers' => ['rows' => ['count' => 2, 'sum' => 7]],
                    'callSite' => ['file' => '/app/a.php', 'line' => 3],
                ],
            ]],
        ]) as $line) {
            $lines[] = $line;
        }

        self::assertSame([
            'formatVersion: 2',
            'attributes:',
            '  action: GET / [31mx',
            '  empty: ',
            'exceptions:',
            '  count: 1',
            '  samples:',
            '    0:',
            '      class: A',
            '      handled: no',
            '      line: none',
            'histogram:',
            '  timeMs: 0, 25',
            'processes:',
            '',
            'calls of "http":',
            '  main',
            '    PDO::query  2 x  1.500 ms',
            '        file: /app/a.php',
            '        line: 3',
            '        query: SELECT <info>?</info>',
            '        rows:',
            '          count: 2',
            '          sum: 7',
        ], $lines);
    }
}
