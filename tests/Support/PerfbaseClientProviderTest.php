<?php

namespace Perfbase\Slim\Tests\Support;

use Perfbase\Slim\Support\ErrorHandler;
use Perfbase\Slim\Support\PerfbaseClientProvider;
use Perfbase\Slim\Tests\FakePerfbaseClient;
use Perfbase\Slim\Tests\TestCase;
use RuntimeException;
use stdClass;

class PerfbaseClientProviderTest extends TestCase
{
    public function testEmptyApiKeyReturnsNullWithoutCallingFactory(): void
    {
        $config = $this->createConfig([
            'enabled' => false,
            'api_key' => '',
        ]);

        $factoryCalls = 0;
        $provider = new PerfbaseClientProvider(
            $config,
            new ErrorHandler(false, false),
            static function () use (&$factoryCalls): FakePerfbaseClient {
                $factoryCalls++;
                return new FakePerfbaseClient();
            }
        );

        $this->assertNull($provider->getClient());
        $this->assertSame(0, $factoryCalls);
    }

    public function testFactoryReturningWrongTypeFailsOpen(): void
    {
        $config = $this->createConfig();

        $provider = new PerfbaseClientProvider(
            $config,
            new ErrorHandler(false, false),
            static function () {
                return new stdClass();
            }
        );

        $this->assertNull($provider->getClient());
    }

    public function testFactoryExceptionFailsOpenInProduction(): void
    {
        $config = $this->createConfig([
            'debug' => false,
            'log_errors' => false,
        ]);

        $provider = new PerfbaseClientProvider(
            $config,
            new ErrorHandler(false, false),
            static function () {
                throw new RuntimeException('factory failed');
            }
        );

        $this->assertNull($provider->getClient());
    }

    public function testFactoryExceptionRethrowsInDebugMode(): void
    {
        $config = $this->createConfig([
            'debug' => true,
            'log_errors' => false,
        ]);

        $provider = new PerfbaseClientProvider(
            $config,
            new ErrorHandler(true, false),
            static function () {
                throw new RuntimeException('factory failed');
            }
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('factory failed');

        $provider->getClient();
    }
}
