<?php

namespace Perfbase\Slim\Tests;

use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\ServerRequest;
use Perfbase\Slim\Support\ErrorHandler;
use Perfbase\Slim\Support\PerfbaseClientProvider;
use Perfbase\Slim\Support\PerfbaseConfig;
use PHPUnit\Framework\TestCase as BaseTestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

abstract class TestCase extends BaseTestCase
{
    /**
     * @param array<string, mixed> $config
     */
    protected function createConfig(array $config = []): PerfbaseConfig
    {
        return PerfbaseConfig::from(array_replace_recursive([
            'enabled' => true,
            'api_key' => 'test-api-key',
            'log_errors' => false,
            'sample_rate' => 1.0,
            'environment' => 'test',
            'app_version' => '1.2.3',
        ], $config));
    }

    protected function createClientProvider(PerfbaseConfig $config, FakePerfbaseClient $client): PerfbaseClientProvider
    {
        return new PerfbaseClientProvider(
            $config,
            new ErrorHandler($config->debug(), $config->logErrors()),
            static function ($sdkConfig = null) use ($client): FakePerfbaseClient {
                return $client;
            }
        );
    }

    protected function createClientMock(): FakePerfbaseClient
    {
        return new FakePerfbaseClient();
    }

    /**
     * @param array<string, mixed> $attributes
     * @param array<string, mixed> $serverParams
     */
    protected function createRequest(
        string $method = 'GET',
        string $uri = 'https://example.com/',
        array $attributes = [],
        array $serverParams = []
    ): ServerRequestInterface {
        $request = new ServerRequest($method, $uri, [], null, '1.1', $serverParams);

        foreach ($attributes as $key => $value) {
            $request = $request->withAttribute($key, $value);
        }

        return $request;
    }

    protected function createResponse(int $status = 200): ResponseInterface
    {
        return new Response($status);
    }
}
