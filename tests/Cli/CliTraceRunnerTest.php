<?php

namespace Perfbase\Slim\Tests\Cli;

use Perfbase\Slim\Cli\CliTraceRunner;
use Perfbase\Slim\Tests\TestCase;
use Perfbase\SDK\SubmitResult;
use RuntimeException;

class CliTraceRunnerTest extends TestCase
{
    public function testSuccessfulCallbackCapturesExitCode(): void
    {
        $config = $this->createConfig();

        $client = $this->createClientMock();

        $runner = new CliTraceRunner($config, static function ($sdkConfig = null) use ($client) {
            return $client;
        });

        $result = $runner->profile('cache:warm', static function (): int {
            return 7;
        });

        $this->assertSame(7, $result);
        $this->assertSame('cli.cache:warm', $client->startedSpan);
        $this->assertSame('cli.cache:warm', $client->stoppedSpan);
        $this->assertSame('cli', $client->attributes['source']);
        $this->assertSame('cli.cache:warm', $client->attributes['action']);
        $this->assertSame('7', $client->attributes['exit_code']);
    }

    public function testExceptionIsCapturedAndRethrown(): void
    {
        $config = $this->createConfig([
            'log_errors' => false,
        ]);

        $client = $this->createClientMock();

        $runner = new CliTraceRunner($config, static function ($sdkConfig = null) use ($client) {
            return $client;
        });

        try {
            $runner->profile('cache:warm', static function (): void {
                throw new RuntimeException('boom');
            });
            $this->fail('Expected exception was not thrown.');
        } catch (RuntimeException $exception) {
            $this->assertSame('boom', $exception->getMessage());
        }

        $this->assertSame('boom', $client->attributes['exception']);
    }

    public function testIncludeExcludeFilteringSkipsProfilingButRunsCallback(): void
    {
        $config = $this->createConfig([
            'include' => ['cli' => ['deploy:*']],
            'exclude' => ['cli' => []],
        ]);

        $client = $this->createClientMock();

        $runner = new CliTraceRunner($config, static function ($sdkConfig = null) use ($client) {
            return $client;
        });

        $executed = false;
        $result = $runner->profile('cache:warm', static function () use (&$executed): int {
            $executed = true;
            return 0;
        });

        $this->assertTrue($executed);
        $this->assertSame(0, $result);
        $this->assertSame(0, $client->startCalls);
    }

    public function testExcludeOverridesIncludeForCliCommands(): void
    {
        $config = $this->createConfig([
            'include' => ['cli' => ['cache:*']],
            'exclude' => ['cli' => ['cache:warm']],
        ]);

        $client = $this->createClientMock();

        $runner = new CliTraceRunner($config, static function ($sdkConfig = null) use ($client) {
            return $client;
        });

        $result = $runner->profile('cache:warm', static function (): int {
            return 0;
        });

        $this->assertSame(0, $result);
        $this->assertSame(0, $client->startCalls);
    }

    public function testRegexFiltersCanIncludeCliCommands(): void
    {
        $config = $this->createConfig([
            'include' => ['cli' => ['/^cache:(warm|clear)$/']],
            'exclude' => ['cli' => []],
        ]);

        $client = $this->createClientMock();

        $runner = new CliTraceRunner($config, static function ($sdkConfig = null) use ($client) {
            return $client;
        });

        $runner->profile('cache:warm', static function (): int {
            return 0;
        });

        $this->assertSame(1, $client->startCalls);
    }

    public function testWildcardFiltersCanIncludeCliCommands(): void
    {
        $config = $this->createConfig([
            'include' => ['cli' => ['cache:*']],
            'exclude' => ['cli' => []],
        ]);

        $client = $this->createClientMock();

        $runner = new CliTraceRunner($config, static function ($sdkConfig = null) use ($client) {
            return $client;
        });

        $runner->profile('cache:clear', static function (): int {
            return 0;
        });

        $this->assertSame(1, $client->startCalls);
        $this->assertSame('cli.cache:clear', $client->startedSpan);
    }

    public function testNullReturnDoesNotSetExitCode(): void
    {
        $config = $this->createConfig();
        $client = $this->createClientMock();

        $runner = new CliTraceRunner($config, static function ($sdkConfig = null) use ($client) {
            return $client;
        });

        $result = $runner->profile('cache:warm', static function () {
            return null;
        });

        $this->assertNull($result);
        $this->assertArrayNotHasKey('exit_code', $client->attributes);
    }

    public function testPreservesCallbackExceptionWhenShutdownFailsInDebugMode(): void
    {
        $config = $this->createConfig([
            'debug' => true,
            'log_errors' => false,
        ]);

        $client = $this->createClientMock();
        $client->submitResult = SubmitResult::retryableFailure(503, 'Service Unavailable');

        $runner = new CliTraceRunner($config, static function ($sdkConfig = null) use ($client) {
            return $client;
        });

        try {
            $runner->profile('cache:warm', static function (): void {
                throw new RuntimeException('boom');
            });
            $this->fail('Expected exception was not thrown.');
        } catch (RuntimeException $exception) {
            $this->assertSame('boom', $exception->getMessage());
        }

        $this->assertSame(1, $client->submitCalls);
        $this->assertSame(1, $client->resetCalls);
    }

    public function testBubblesShutdownFailureWhenNoCallbackExceptionExists(): void
    {
        $config = $this->createConfig([
            'debug' => true,
            'log_errors' => false,
        ]);

        $client = $this->createClientMock();
        $client->submitResult = SubmitResult::retryableFailure(503, 'Service Unavailable');

        $runner = new CliTraceRunner($config, static function ($sdkConfig = null) use ($client) {
            return $client;
        });

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Trace submission failed (retryable_failure): Service Unavailable');

        $runner->profile('cache:warm', static function (): int {
            return 0;
        });
    }

    public function testFailedRunDoesNotPoisonLaterProfileOnSameRunner(): void
    {
        $config = $this->createConfig([
            'log_errors' => false,
        ]);

        $client = $this->createClientMock();
        $client->submitResult = SubmitResult::retryableFailure(503, 'Service Unavailable');

        $runner = new CliTraceRunner($config, static function ($sdkConfig = null) use ($client) {
            return $client;
        });

        $firstResult = $runner->profile('cache:warm', static function (): int {
            return 1;
        });

        $client->submitResult = SubmitResult::success();

        $secondResult = $runner->profile('cache:warm', static function (): int {
            return 2;
        });

        $this->assertSame(1, $firstResult);
        $this->assertSame(2, $secondResult);
        $this->assertSame(2, $client->startCalls);
        $this->assertSame(2, $client->submitCalls);
        $this->assertSame(1, $client->resetCalls);
    }
}
