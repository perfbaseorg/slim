<?php

namespace Perfbase\Slim\Tests\Slim4;

use Perfbase\Slim\Slim4\PerfbaseMiddleware;
use Perfbase\Slim\Tests\FakeRoute;
use Perfbase\Slim\Tests\TestCase;
use Perfbase\SDK\Exception\PerfbaseException;
use Perfbase\SDK\SubmitResult;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;

class PerfbaseMiddlewareTest extends TestCase
{
    public function testProcessProfilesSuccessfulRequest(): void
    {
        $config = $this->createConfig();

        $client = $this->createClientMock();

        $middleware = new PerfbaseMiddleware($config, static function ($sdkConfig = null) use ($client) {
            return $client;
        });

        $request = $this->createRequest('GET', 'https://example.com/articles/42?token=abc', [
            'route' => new FakeRoute('/articles/{id}', 'articles.show'),
        ]);

        $handler = new class($this->createResponse(204)) implements RequestHandlerInterface {
            private ResponseInterface $response;

            public function __construct(ResponseInterface $response)
            {
                $this->response = $response;
            }

            public function handle(\Psr\Http\Message\ServerRequestInterface $request): ResponseInterface
            {
                return $this->response;
            }
        };

        $response = $middleware->process($request, $handler);

        $this->assertSame(204, $response->getStatusCode());
        $this->assertSame('http', $client->startedSpan);
        $this->assertSame('GET /articles/{id}', $client->attributes['action']);
        $this->assertSame('https://example.com/articles/42?token=REDACTED', $client->attributes['http_url']);
        $this->assertSame('204', $client->attributes['http_status_code']);
    }

    public function testProcessSkipsSubmissionForDisallowedStatusCodeByDefault(): void
    {
        $config = $this->createConfig();
        $client = $this->createClientMock();

        $middleware = new PerfbaseMiddleware($config, static function ($sdkConfig = null) use ($client) {
            return $client;
        });

        $request = $this->createRequest('GET', 'https://example.com/missing');
        $handler = new class($this->createResponse(404)) implements RequestHandlerInterface {
            private ResponseInterface $response;

            public function __construct(ResponseInterface $response)
            {
                $this->response = $response;
            }

            public function handle(\Psr\Http\Message\ServerRequestInterface $request): ResponseInterface
            {
                return $this->response;
            }
        };

        $response = $middleware->process($request, $handler);

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame(0, $client->submitCalls);
        $this->assertSame(1, $client->resetCalls);
        $this->assertSame('404', $client->attributes['http_status_code']);
    }

    public function testProcessSubmitsServerErrorStatusCodeByDefault(): void
    {
        $config = $this->createConfig();
        $client = $this->createClientMock();

        $middleware = new PerfbaseMiddleware($config, static function ($sdkConfig = null) use ($client) {
            return $client;
        });

        $request = $this->createRequest('GET', 'https://example.com/error');
        $handler = new class($this->createResponse(503)) implements RequestHandlerInterface {
            private ResponseInterface $response;

            public function __construct(ResponseInterface $response)
            {
                $this->response = $response;
            }

            public function handle(\Psr\Http\Message\ServerRequestInterface $request): ResponseInterface
            {
                return $this->response;
            }
        };

        $response = $middleware->process($request, $handler);

        $this->assertSame(503, $response->getStatusCode());
        $this->assertSame(1, $client->submitCalls);
        $this->assertSame(0, $client->resetCalls);
        $this->assertSame('503', $client->attributes['http_status_code']);
    }

    public function testProcessCanSubmitConfigured404Response(): void
    {
        $config = $this->createConfig([
            'profile_http_status_codes' => [200, 404],
        ]);
        $client = $this->createClientMock();

        $middleware = new PerfbaseMiddleware($config, static function ($sdkConfig = null) use ($client) {
            return $client;
        });

        $request = $this->createRequest('GET', 'https://example.com/missing');
        $handler = new class($this->createResponse(404)) implements RequestHandlerInterface {
            private ResponseInterface $response;

            public function __construct(ResponseInterface $response)
            {
                $this->response = $response;
            }

            public function handle(\Psr\Http\Message\ServerRequestInterface $request): ResponseInterface
            {
                return $this->response;
            }
        };

        $response = $middleware->process($request, $handler);

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame(1, $client->submitCalls);
        $this->assertSame(0, $client->resetCalls);
        $this->assertSame('404', $client->attributes['http_status_code']);
    }

    public function testProcessFallsBackToPathWhenRouteMetadataIsMissing(): void
    {
        $config = $this->createConfig();
        $client = $this->createClientMock();

        $middleware = new PerfbaseMiddleware($config, static function ($sdkConfig = null) use ($client) {
            return $client;
        });

        $request = $this->createRequest('GET', 'https://example.com/articles/42');
        $handler = new class($this->createResponse(200)) implements RequestHandlerInterface {
            private ResponseInterface $response;

            public function __construct(ResponseInterface $response)
            {
                $this->response = $response;
            }

            public function handle(\Psr\Http\Message\ServerRequestInterface $request): ResponseInterface
            {
                return $this->response;
            }
        };

        $middleware->process($request, $handler);
        $this->assertSame('http', $client->startedSpan);
    }

    public function testProcessCapturesExceptionAndRethrows(): void
    {
        $config = $this->createConfig([
            'log_errors' => false,
        ]);

        $client = $this->createClientMock();

        $middleware = new PerfbaseMiddleware($config, static function ($sdkConfig = null) use ($client) {
            return $client;
        });

        $request = $this->createRequest('GET', 'https://example.com/fail');
        $handler = new class implements RequestHandlerInterface {
            public function handle(\Psr\Http\Message\ServerRequestInterface $request): ResponseInterface
            {
                throw new RuntimeException('middleware failure');
            }
        };

        try {
            $middleware->process($request, $handler);
            $this->fail('Expected exception was not thrown.');
        } catch (RuntimeException $exception) {
            $this->assertSame('middleware failure', $exception->getMessage());
        }

        $this->assertSame(RuntimeException::class, $client->attributes['exception']);
        $this->assertSame(1, $client->stopCalls);
        $this->assertSame(1, $client->submitCalls);
    }

    public function testProcessPreservesApplicationExceptionWhenShutdownFailsInDebugMode(): void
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

        $request = $this->createRequest('GET', 'https://example.com/fail');
        $handler = new class implements RequestHandlerInterface {
            public function handle(\Psr\Http\Message\ServerRequestInterface $request): ResponseInterface
            {
                throw new RuntimeException('middleware failure');
            }
        };

        try {
            $middleware->process($request, $handler);
            $this->fail('Expected exception was not thrown.');
        } catch (RuntimeException $exception) {
            $this->assertSame('middleware failure', $exception->getMessage());
        }

        $this->assertSame(1, $client->submitCalls);
        $this->assertSame(1, $client->resetCalls);
    }

    public function testProcessBubblesShutdownFailureWhenNoApplicationExceptionExists(): void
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

        $request = $this->createRequest('GET', 'https://example.com/users');
        $handler = new class($this->createResponse(200)) implements RequestHandlerInterface {
            private ResponseInterface $response;

            public function __construct(ResponseInterface $response)
            {
                $this->response = $response;
            }

            public function handle(\Psr\Http\Message\ServerRequestInterface $request): ResponseInterface
            {
                return $this->response;
            }
        };

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Trace submission failed (retryable_failure): Service Unavailable');

        $middleware->process($request, $handler);
    }

    public function testSubmitTraceThrowingKeepsTheApplicationResponse(): void
    {
        $config = $this->createConfig(['log_errors' => false]);
        $client = $this->createClientMock();
        $client->submitThrowable = new PerfbaseException('Extension returned empty trace data');

        $middleware = new PerfbaseMiddleware($config, static function ($sdkConfig = null) use ($client) {
            return $client;
        });

        $handler = new class($this->createResponse(201)) implements RequestHandlerInterface {
            private ResponseInterface $response;

            public function __construct(ResponseInterface $response)
            {
                $this->response = $response;
            }

            public function handle(\Psr\Http\Message\ServerRequestInterface $request): ResponseInterface
            {
                return $this->response;
            }
        };

        $response = $middleware->process($this->createRequest('GET', 'https://example.com/users'), $handler);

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

        $handler = new class implements RequestHandlerInterface {
            public function handle(\Psr\Http\Message\ServerRequestInterface $request): ResponseInterface
            {
                throw new RuntimeException('app failed');
            }
        };

        try {
            $middleware->process($this->createRequest('GET', 'https://example.com/fail'), $handler);
            $this->fail('Expected exception was not thrown.');
        } catch (RuntimeException $exception) {
            $this->assertSame('app failed', $exception->getMessage());
        }

        $this->assertSame(1, $client->submitCalls);
    }

    public function testDebugSubmitTraceThrowingStillRethrowsTheApplicationException(): void
    {
        $config = $this->createConfig(['debug' => true, 'log_errors' => false]);
        $client = $this->createClientMock();
        $client->submitThrowable = new PerfbaseException('Extension returned empty trace data');

        $middleware = new PerfbaseMiddleware($config, static function ($sdkConfig = null) use ($client) {
            return $client;
        });

        $handler = new class implements RequestHandlerInterface {
            public function handle(\Psr\Http\Message\ServerRequestInterface $request): ResponseInterface
            {
                throw new RuntimeException('app failed');
            }
        };

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('app failed');

        $middleware->process($this->createRequest('GET', 'https://example.com/fail'), $handler);
    }
}
