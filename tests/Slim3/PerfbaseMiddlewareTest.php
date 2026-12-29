<?php

namespace Perfbase\Slim\Tests\Slim3;

use Perfbase\Slim\Slim3\PerfbaseMiddleware;
use Perfbase\Slim\Tests\FakeRoute;
use Perfbase\Slim\Tests\TestCase;
use Perfbase\SDK\Exception\PerfbaseException;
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
        $this->assertSame('http', $client->startedSpan);
        $this->assertSame('GET /users/{id}', $client->attributes['action']);
        $this->assertSame('https://example.com/users/42?token=REDACTED', $client->attributes['http_url']);
        $this->assertSame('202', $client->attributes['http_status_code']);
    }

    public function testInvokeSkipsSubmissionForDisallowedStatusCodeByDefault(): void
    {
        $config = $this->createConfig();
        $client = $this->createClientMock();

        $middleware = new PerfbaseMiddleware($config, static function ($sdkConfig = null) use ($client) {
            return $client;
        });

        $response = $middleware(
            $this->createRequest('GET', 'https://example.com/missing'),
            $this->createResponse(200),
            static function ($request, $response) {
                return $response->withStatus(404);
            }
        );

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame(0, $client->submitCalls);
        $this->assertSame(1, $client->resetCalls);
        $this->assertSame('404', $client->attributes['http_status_code']);
    }

    public function testInvokeSubmitsServerErrorStatusCodeByDefault(): void
    {
        $config = $this->createConfig();
        $client = $this->createClientMock();

        $middleware = new PerfbaseMiddleware($config, static function ($sdkConfig = null) use ($client) {
            return $client;
        });

        $response = $middleware(
            $this->createRequest('GET', 'https://example.com/error'),
            $this->createResponse(200),
            static function ($request, $response) {
                return $response->withStatus(503);
            }
        );

        $this->assertSame(503, $response->getStatusCode());
        $this->assertSame(1, $client->submitCalls);
        $this->assertSame(0, $client->resetCalls);
        $this->assertSame('503', $client->attributes['http_status_code']);
    }

    public function testInvokeCanSubmitConfigured404Response(): void
    {
        $config = $this->createConfig([
            'profile_http_status_codes' => [200, 404],
        ]);
        $client = $this->createClientMock();

        $middleware = new PerfbaseMiddleware($config, static function ($sdkConfig = null) use ($client) {
            return $client;
        });

        $response = $middleware(
            $this->createRequest('GET', 'https://example.com/missing'),
            $this->createResponse(200),
            static function ($request, $response) {
                return $response->withStatus(404);
            }
        );

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame(1, $client->submitCalls);
        $this->assertSame(0, $client->resetCalls);
        $this->assertSame('404', $client->attributes['http_status_code']);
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

        $this->assertSame(RuntimeException::class, $client->attributes['exception']);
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

    public function testSubmitTraceThrowingKeepsTheApplicationResponse(): void
    {
        $config = $this->createConfig(['log_errors' => false]);
        $client = $this->createClientMock();
        $client->submitThrowable = new PerfbaseException('Extension returned empty trace data');

        $middleware = new PerfbaseMiddleware($config, static function ($sdkConfig = null) use ($client) {
            return $client;
        });

        $response = $middleware(
            $this->createRequest('GET', 'https://example.com/users'),
            $this->createResponse(200),
            static function ($request, $response) {
                return $response->withStatus(201);
            }
        );

        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame(1, $client->submitCalls);
    }

    public function testSubmitTraceThrowingRethrowsTheApplicationException(): void
    {
        $config = $this->createConfig(['log_errors' => false]);
        $client = $this->createClientMock();
        $client->submitThrowable = new PerfbaseException('Extension returned empty trace data');

        $middleware = new PerfbaseMiddleware($config, static function ($sdkConfig = null) use ($client) {
            return $client;
        });

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('app failed');

        $middleware(
            $this->createRequest('GET', 'https://example.com/fail'),
            $this->createResponse(200),
            static function () {
                throw new RuntimeException('app failed');
            }
        );
    }
}
