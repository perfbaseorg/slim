<?php

namespace Perfbase\Slim\Tests\Lifecycle;

use Perfbase\Slim\Lifecycle\HttpTraceLifecycle;
use Perfbase\Slim\Tests\FakeRoute;
use Perfbase\Slim\Tests\TestCase;
use Perfbase\SDK\SubmitResult;

class HttpTraceLifecycleTest extends TestCase
{
    public function testStartSkippedWhenDisabled(): void
    {
        $config = $this->createConfig([
            'enabled' => false,
            'api_key' => '',
        ]);

        $client = $this->createClientMock();

        $lifecycle = new HttpTraceLifecycle(
            $this->createRequest('GET', 'https://example.com/users'),
            $this->createClientProvider($config, $client),
            new \Perfbase\Slim\Support\ErrorHandler(false, false),
            $config
        );

        $lifecycle->startProfiling();
        $lifecycle->stopProfiling();

        $this->assertFalse($lifecycle->hasStarted());
        $this->assertSame(0, $client->startCalls);
    }

    public function testStartSkippedWhenSampleRateIsZero(): void
    {
        $config = $this->createConfig([
            'sample_rate' => 0.0,
        ]);

        $client = $this->createClientMock();

        $lifecycle = new HttpTraceLifecycle(
            $this->createRequest('GET', 'https://example.com/users'),
            $this->createClientProvider($config, $client),
            new \Perfbase\Slim\Support\ErrorHandler(false, false),
            $config
        );

        $lifecycle->startProfiling();
        $this->assertFalse($lifecycle->hasStarted());
        $this->assertSame(0, $client->startCalls);
    }

    public function testStartSkippedWhenExtensionUnavailable(): void
    {
        $config = $this->createConfig();

        $client = $this->createClientMock();
        $client->extensionAvailable = false;

        $lifecycle = new HttpTraceLifecycle(
            $this->createRequest('GET', 'https://example.com/users'),
            $this->createClientProvider($config, $client),
            new \Perfbase\Slim\Support\ErrorHandler(false, false),
            $config
        );

        $lifecycle->startProfiling();
        $this->assertFalse($lifecycle->hasStarted());
        $this->assertSame(0, $client->startCalls);
    }

    public function testSuccessfulStartAndStopAppliesAttributes(): void
    {
        $config = $this->createConfig([
            'user_id_resolver' => static function (): string {
                return 'user-42';
            },
        ]);

        $request = $this->createRequest(
            'GET',
            'https://example.com/articles/42?token=secret',
            ['route' => new FakeRoute('/articles/{id}', 'articles.show')],
            [
                'HTTP_CF_CONNECTING_IP' => '203.0.113.10',
                'HTTP_USER_AGENT' => 'Mozilla/5.0',
            ]
        );

        $client = $this->createClientMock();

        $lifecycle = new HttpTraceLifecycle(
            $request,
            $this->createClientProvider($config, $client),
            new \Perfbase\Slim\Support\ErrorHandler(false, false),
            $config
        );

        $lifecycle->startProfiling();
        $lifecycle->setResponse($this->createResponse(201));
        $lifecycle->stopProfiling();

        $this->assertSame('http', $client->startedSpan);
        $this->assertSame('http', $client->stoppedSpan);
        $this->assertSame('http', $client->attributes['source']);
        $this->assertSame('GET /articles/{id}', $client->attributes['action']);
        $this->assertSame('https://example.com/articles/42?token=REDACTED', $client->attributes['http_url']);
        $this->assertStringNotContainsString('token', $client->attributes['action']);
        $this->assertSame('201', $client->attributes['http_status_code']);
        $this->assertSame('user-42', $client->attributes['user_id']);
        $this->assertSame('203.0.113.10', $client->attributes['user_ip']);
        $this->assertSame('Mozilla/5.0', $client->attributes['user_agent']);
    }

    public function testDisallowedStatusCodeSkipsSubmissionAndResetsTrace(): void
    {
        $config = $this->createConfig();
        $client = $this->createClientMock();

        $lifecycle = new HttpTraceLifecycle(
            $this->createRequest('GET', 'https://example.com/missing'),
            $this->createClientProvider($config, $client),
            new \Perfbase\Slim\Support\ErrorHandler(false, false),
            $config
        );

        $lifecycle->startProfiling();
        $lifecycle->setResponse($this->createResponse(404));
        $lifecycle->stopProfiling();

        $this->assertSame(1, $client->startCalls);
        $this->assertSame(1, $client->stopCalls);
        $this->assertSame(0, $client->submitCalls);
        $this->assertSame(1, $client->resetCalls);
        $this->assertSame('404', $client->attributes['http_status_code']);
    }

    public function testServerErrorStatusCodeSubmitsByDefault(): void
    {
        $config = $this->createConfig();
        $client = $this->createClientMock();

        $lifecycle = new HttpTraceLifecycle(
            $this->createRequest('GET', 'https://example.com/error'),
            $this->createClientProvider($config, $client),
            new \Perfbase\Slim\Support\ErrorHandler(false, false),
            $config
        );

        $lifecycle->startProfiling();
        $lifecycle->setResponse($this->createResponse(503));
        $lifecycle->stopProfiling();

        $this->assertSame(1, $client->submitCalls);
        $this->assertSame(0, $client->resetCalls);
        $this->assertSame('503', $client->attributes['http_status_code']);
    }

    public function testAllowedCustomStatusCodeCanBeSubmitted(): void
    {
        $config = $this->createConfig([
            'profile_http_status_codes' => [200, 404],
        ]);

        $client = $this->createClientMock();

        $lifecycle = new HttpTraceLifecycle(
            $this->createRequest('GET', 'https://example.com/missing'),
            $this->createClientProvider($config, $client),
            new \Perfbase\Slim\Support\ErrorHandler(false, false),
            $config
        );

        $lifecycle->startProfiling();
        $lifecycle->setResponse($this->createResponse(404));
        $lifecycle->stopProfiling();

        $this->assertSame(1, $client->submitCalls);
        $this->assertSame(0, $client->resetCalls);
        $this->assertSame('404', $client->attributes['http_status_code']);
    }

    public function testUserIdResolverCanReturnScalarValue(): void
    {
        $config = $this->createConfig([
            'user_id_resolver' => static function (): int {
                return 42;
            },
        ]);

        $client = $this->createClientMock();

        $lifecycle = new HttpTraceLifecycle(
            $this->createRequest('GET', 'https://example.com/users'),
            $this->createClientProvider($config, $client),
            new \Perfbase\Slim\Support\ErrorHandler(false, false),
            $config
        );

        $lifecycle->startProfiling();
        $lifecycle->stopProfiling();

        $this->assertSame('42', $client->attributes['user_id']);
    }

    public function testUserIdResolverNullDoesNotSetAttribute(): void
    {
        $config = $this->createConfig([
            'user_id_resolver' => static function () {
                return null;
            },
        ]);

        $client = $this->createClientMock();

        $lifecycle = new HttpTraceLifecycle(
            $this->createRequest('GET', 'https://example.com/users'),
            $this->createClientProvider($config, $client),
            new \Perfbase\Slim\Support\ErrorHandler(false, false),
            $config
        );

        $lifecycle->startProfiling();
        $lifecycle->stopProfiling();

        $this->assertArrayNotHasKey('user_id', $client->attributes);
    }

    public function testUserIdResolverExceptionFailsOpenInProduction(): void
    {
        $config = $this->createConfig([
            'debug' => false,
            'log_errors' => false,
            'user_id_resolver' => static function (): string {
                throw new \RuntimeException('resolver failed');
            },
        ]);

        $client = $this->createClientMock();

        $lifecycle = new HttpTraceLifecycle(
            $this->createRequest('GET', 'https://example.com/users'),
            $this->createClientProvider($config, $client),
            new \Perfbase\Slim\Support\ErrorHandler(false, false),
            $config
        );

        $lifecycle->startProfiling();
        $lifecycle->stopProfiling();

        $this->assertFalse($lifecycle->hasStarted());
        $this->assertSame(1, $client->startCalls);
        $this->assertSame(1, $client->stopCalls);
        $this->assertSame(1, $client->resetCalls);
        $this->assertSame(0, $client->submitCalls);
    }

    public function testUserIdResolverExceptionRethrowsInDebugMode(): void
    {
        $config = $this->createConfig([
            'debug' => true,
            'log_errors' => false,
            'user_id_resolver' => static function (): string {
                throw new \RuntimeException('resolver failed');
            },
        ]);

        $client = $this->createClientMock();

        $lifecycle = new HttpTraceLifecycle(
            $this->createRequest('GET', 'https://example.com/users'),
            $this->createClientProvider($config, $client),
            new \Perfbase\Slim\Support\ErrorHandler(true, false),
            $config
        );

        try {
            $lifecycle->startProfiling();
            $this->fail('Expected exception was not thrown.');
        } catch (\RuntimeException $exception) {
        $this->assertSame('resolver failed', $exception->getMessage());
        }

        $this->assertSame(1, $client->startCalls);
        $this->assertSame(1, $client->stopCalls);
        $this->assertSame(1, $client->resetCalls);
        $this->assertSame(0, $client->submitCalls);
    }

    public function testRouteNameCanMatchIncludeFilters(): void
    {
        $config = $this->createConfig([
            'include' => ['http' => ['articles.show']],
            'exclude' => ['http' => []],
        ]);

        $client = $this->createClientMock();
        $request = $this->createRequest('GET', 'https://example.com/articles/42', [
            'route' => new FakeRoute('/articles/{id}', 'articles.show'),
        ]);

        $lifecycle = new HttpTraceLifecycle(
            $request,
            $this->createClientProvider($config, $client),
            new \Perfbase\Slim\Support\ErrorHandler(false, false),
            $config
        );

        $lifecycle->startProfiling();
        $lifecycle->stopProfiling();

        $this->assertFalse($lifecycle->hasStarted());
        $this->assertSame(1, $client->startCalls);
    }

    public function testMethodAndRoutePatternCanMatchIncludeFilters(): void
    {
        $config = $this->createConfig([
            'include' => ['http' => ['GET /articles/{id}']],
            'exclude' => ['http' => []],
        ]);

        $client = $this->createClientMock();
        $request = $this->createRequest('GET', 'https://example.com/articles/42', [
            'route' => new FakeRoute('/articles/{id}', 'articles.show'),
        ]);

        $lifecycle = new HttpTraceLifecycle(
            $request,
            $this->createClientProvider($config, $client),
            new \Perfbase\Slim\Support\ErrorHandler(false, false),
            $config
        );

        $lifecycle->startProfiling();
        $lifecycle->stopProfiling();

        $this->assertSame(1, $client->startCalls);
    }

    public function testRoutePatternExcludeOverridesPathInclude(): void
    {
        $config = $this->createConfig([
            'include' => ['http' => ['GET /articles/*']],
            'exclude' => ['http' => ['GET /articles/{id}']],
        ]);

        $client = $this->createClientMock();
        $request = $this->createRequest('GET', 'https://example.com/articles/42', [
            'route' => new FakeRoute('/articles/{id}', 'articles.show'),
        ]);

        $lifecycle = new HttpTraceLifecycle(
            $request,
            $this->createClientProvider($config, $client),
            new \Perfbase\Slim\Support\ErrorHandler(false, false),
            $config
        );

        $lifecycle->startProfiling();
        $lifecycle->stopProfiling();

        $this->assertSame(0, $client->startCalls);
        $this->assertSame(0, $client->submitCalls);
    }

    public function testNormalizesEmptyPathToRootUrl(): void
    {
        $config = $this->createConfig();
        $client = $this->createClientMock();

        $lifecycle = new HttpTraceLifecycle(
            $this->createRequest('GET', 'https://example.com'),
            $this->createClientProvider($config, $client),
            new \Perfbase\Slim\Support\ErrorHandler(false, false),
            $config
        );

        $lifecycle->startProfiling();
        $lifecycle->stopProfiling();

        $this->assertSame('http', $client->startedSpan);
        $this->assertSame('https://example.com/', $client->attributes['http_url']);
    }

    public function testHostlessRequestUsesPathOnlyUrl(): void
    {
        $config = $this->createConfig();
        $client = $this->createClientMock();

        $lifecycle = new HttpTraceLifecycle(
            $this->createRequest('GET', '/status'),
            $this->createClientProvider($config, $client),
            new \Perfbase\Slim\Support\ErrorHandler(false, false),
            $config
        );

        $lifecycle->startProfiling();
        $lifecycle->stopProfiling();

        $this->assertSame('/status', $client->attributes['http_url']);
    }

    public function testResolvesFirstForwardedIp(): void
    {
        $config = $this->createConfig();
        $client = $this->createClientMock();
        $request = $this->createRequest('GET', 'https://example.com/users', [], [
            'HTTP_X_FORWARDED_FOR' => '198.51.100.10, 198.51.100.11',
        ]);

        $lifecycle = new HttpTraceLifecycle(
            $request,
            $this->createClientProvider($config, $client),
            new \Perfbase\Slim\Support\ErrorHandler(false, false),
            $config
        );

        $lifecycle->startProfiling();
        $lifecycle->stopProfiling();

        $this->assertSame('198.51.100.10', $client->attributes['user_ip']);
    }

    public function testStartAndStopAreIdempotent(): void
    {
        $config = $this->createConfig();
        $client = $this->createClientMock();

        $lifecycle = new HttpTraceLifecycle(
            $this->createRequest('GET', 'https://example.com/users'),
            $this->createClientProvider($config, $client),
            new \Perfbase\Slim\Support\ErrorHandler(false, false),
            $config
        );

        $lifecycle->startProfiling();
        $lifecycle->startProfiling();
        $lifecycle->stopProfiling();
        $lifecycle->stopProfiling();

        $this->assertSame(1, $client->startCalls);
        $this->assertSame(1, $client->stopCalls);
        $this->assertSame(1, $client->submitCalls);
    }

    public function testStopDoesNotThrowOnSubmitFailure(): void
    {
        $config = $this->createConfig([
            'log_errors' => false,
        ]);

        $client = $this->createClientMock();
        $client->submitResult = SubmitResult::retryableFailure(503, 'Service Unavailable');

        $lifecycle = new HttpTraceLifecycle(
            $this->createRequest('GET', 'https://example.com/users'),
            $this->createClientProvider($config, $client),
            new \Perfbase\Slim\Support\ErrorHandler(false, false),
            $config
        );

        $lifecycle->startProfiling();
        $lifecycle->stopProfiling();

        $this->assertSame(1, $client->submitCalls);
        $this->assertSame(1, $client->resetCalls);
        $this->assertFalse($lifecycle->hasStarted());
    }

    public function testStopDoesNotThrowOnSubmitExceptionAndDiscardsState(): void
    {
        $config = $this->createConfig([
            'log_errors' => false,
        ]);

        $client = $this->createClientMock();
        $client->submitThrowable = new \RuntimeException('network failed');

        $lifecycle = new HttpTraceLifecycle(
            $this->createRequest('GET', 'https://example.com/users'),
            $this->createClientProvider($config, $client),
            new \Perfbase\Slim\Support\ErrorHandler(false, false),
            $config
        );

        $lifecycle->startProfiling();
        $lifecycle->stopProfiling();

        $this->assertSame(1, $client->submitCalls);
        $this->assertSame(1, $client->resetCalls);
        $this->assertFalse($lifecycle->hasStarted());
    }

    public function testHttpUrlKeepsQueryStringAndRedactsCredentials(): void
    {
        $config = $this->createConfig();
        $request = $this->createRequest('GET', 'https://user:pass@example.com/ajax?method=example&token=secret#frag');
        $client = $this->createClientMock();

        $lifecycle = new HttpTraceLifecycle(
            $request,
            $this->createClientProvider($config, $client),
            new \Perfbase\Slim\Support\ErrorHandler(false, false),
            $config
        );

        $lifecycle->startProfiling();
        $lifecycle->setResponse($this->createResponse(200));
        $lifecycle->stopProfiling();

        $this->assertSame('https://example.com/ajax?method=example&token=REDACTED', $client->attributes['http_url']);
        $this->assertSame('GET /ajax', $client->attributes['action']);
    }
}
