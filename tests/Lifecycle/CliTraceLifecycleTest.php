<?php

namespace Perfbase\Slim\Tests\Lifecycle;

use Perfbase\Slim\Lifecycle\CliTraceLifecycle;
use Perfbase\Slim\Tests\TestCase;

class CliTraceLifecycleTest extends TestCase
{
    public function testStartSkippedWhenSampleRateIsZero(): void
    {
        $config = $this->createConfig([
            'sample_rate' => 0.0,
        ]);

        $client = $this->createClientMock();

        $lifecycle = new CliTraceLifecycle(
            'cache:warm',
            $this->createClientProvider($config, $client),
            new \Perfbase\Slim\Support\ErrorHandler(false, false),
            $config
        );

        $lifecycle->startProfiling();
        $lifecycle->stopProfiling();

        $this->assertFalse($lifecycle->hasStarted());
        $this->assertSame(0, $client->startCalls);
    }

    public function testStartSkippedWhenExtensionUnavailable(): void
    {
        $config = $this->createConfig();
        $client = $this->createClientMock();
        $client->extensionAvailable = false;

        $lifecycle = new CliTraceLifecycle(
            'cache:warm',
            $this->createClientProvider($config, $client),
            new \Perfbase\Slim\Support\ErrorHandler(false, false),
            $config
        );

        $lifecycle->startProfiling();
        $lifecycle->stopProfiling();

        $this->assertFalse($lifecycle->hasStarted());
        $this->assertSame(0, $client->startCalls);
    }

    public function testSuccessfulStartAndStopSetsCliAttributes(): void
    {
        $config = $this->createConfig();
        $client = $this->createClientMock();

        $lifecycle = new CliTraceLifecycle(
            'cache:warm',
            $this->createClientProvider($config, $client),
            new \Perfbase\Slim\Support\ErrorHandler(false, false),
            $config
        );

        $lifecycle->startProfiling();
        $lifecycle->setExitCode(0);
        $lifecycle->stopProfiling();

        $this->assertSame('cli.cache:warm', $client->startedSpan);
        $this->assertSame('cli.cache:warm', $client->stoppedSpan);
        $this->assertSame('cli', $client->attributes['source']);
        $this->assertSame('cli.cache:warm', $client->attributes['action']);
        $this->assertSame('0', $client->attributes['exit_code']);
    }

    public function testExcludeFilterSkipsCliProfiling(): void
    {
        $config = $this->createConfig([
            'include' => ['cli' => ['cache:*']],
            'exclude' => ['cli' => ['cache:warm']],
        ]);

        $client = $this->createClientMock();

        $lifecycle = new CliTraceLifecycle(
            'cache:warm',
            $this->createClientProvider($config, $client),
            new \Perfbase\Slim\Support\ErrorHandler(false, false),
            $config
        );

        $lifecycle->startProfiling();
        $lifecycle->stopProfiling();

        $this->assertFalse($lifecycle->hasStarted());
        $this->assertSame(0, $client->startCalls);
        $this->assertSame(0, $client->submitCalls);
    }
}
