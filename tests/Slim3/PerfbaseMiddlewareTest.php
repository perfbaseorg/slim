<?php

namespace Perfbase\Slim\Tests\Slim3;

use Perfbase\Slim\Slim3\PerfbaseMiddleware;
use Perfbase\Slim\Tests\FakeRoute;
use Perfbase\Slim\Tests\TestCase;
use Perfbase\SDK\SubmitResult;
use RuntimeException;

class PerfbaseMiddlewareTest extends TestCase
{
    public function testInvokeProfilesSuccessfulRequest(): void
    {
        $config = $this->createConfig();

        $client = $this->createClientMock();

        $middleware = new PerfbaseMiddleware($config, static function ($sdkConfig = null) use ($client) {
            return $client;
        });

        $request = $this->createRequest('GET', 'https://example.com/users/42?token=abc', [
            'route' => new FakeRoute('/users/{id}', 'users.show'),
        ]);

        $response = $middleware(
            $request,
            $this->createResponse(200),
            static function ($request, $response) {
                return $response->withStatus(202);
            }
        );

        $this->assertSame(202, $response->getStatusCode());
        $this->assertSame('http.GET./users/{id}', $client->startedSpan);
        $this->assertSame('GET /users/{id}', $client->attributes['action']);
        $this->assertSame('https://example.com/users/42', $client->attributes['http_url']);
        $this->assertSame('202', $client->attributes['http_status_code']);
    }

    public function testInvokeCapturesExceptionAndRethrows(): void
    {
        $config = $this->createConfig([
            'log_errors' => false,
        ]);

        $client = $this->createClientMock();

        $middleware = new PerfbaseMiddleware($config, static function ($sdkConfig = null) use ($client) {
            return $client;
        });

        try {
            $middleware(
                $this->createRequest('GET', 'https://example.com/fail'),
                $this->createResponse(200),
                static function () {
                    throw new RuntimeException('slim3 failure');
                }
            );
            $this->fail('Expected exception was not thrown.');
        } catch (RuntimeException $exception) {
            $this->assertSame('slim3 failure', $exception->getMessage());
        }

        $this->assertSame('slim3 failure', $client->attributes['exception']);
        $this->assertSame(1, $client->stopCalls);
        $this->assertSame(1, $client->submitCalls);
    }

    public function testInvokePreservesApplicationExceptionWhenShutdownFailsInDebugMode(): void
    {
        $config = $this->createConfig([
            'debug' => true,
            'log_errors' => false,
        ]);

        $client = $this->createClientMock();
        $client->submitResult = SubmitResult::retryableFailure(503, 'Service Unavailable');

        $middleware = new PerfbaseMiddleware($config, static function ($sdkConfig = null) use ($client) {
            return $client;
        });

        try {
            $middleware(
                $this->createRequest('GET', 'https://example.com/fail'),
                $this->createResponse(200),
                static function () {
                    throw new RuntimeException('slim3 failure');
                }
            );
            $this->fail('Expected exception was not thrown.');
        } catch (RuntimeException $exception) {
            $this->assertSame('slim3 failure', $exception->getMessage());
        }

        $this->assertSame(1, $client->submitCalls);
        $this->assertSame(1, $client->resetCalls);
    }

    public function testInvokeBubblesShutdownFailureWhenNoApplicationExceptionExists(): void
    {
        $config = $this->createConfig([
            'debug' => true,
            'log_errors' => false,
        ]);

        $client = $this->createClientMock();
        $client->submitResult = SubmitResult::retryableFailure(503, 'Service Unavailable');

        $middleware = new PerfbaseMiddleware($config, static function ($sdkConfig = null) use ($client) {
            return $client;
        });

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Trace submission failed (retryable_failure): Service Unavailable');

        $middleware(
            $this->createRequest('GET', 'https://example.com/users'),
            $this->createResponse(200),
            static function ($request, $response) {
                return $response->withStatus(204);
            }
        );
    }
}
