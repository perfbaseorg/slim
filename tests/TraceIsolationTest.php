<?php

namespace Perfbase\Slim\Tests;

use Perfbase\SDK\Config;
use Perfbase\SDK\Http\ApiClient;
use Perfbase\SDK\Perfbase;
use Perfbase\SDK\SubmitResult;
use Perfbase\Slim\Cli\CliTraceRunner;
use Perfbase\Slim\Slim3\PerfbaseMiddleware as Slim3Middleware;
use Perfbase\Slim\Slim4\PerfbaseMiddleware as Slim4Middleware;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;

/**
 * Runs the real SDK client against a fake extension and HTTP client.
 */
class TraceIsolationTest extends TestCase
{
    private const MESSAGE = 'No account for markerA1@example.test, token tok_markerB2c9';

    private FakeExtension $extension;

    private FakeHttpClient $http;

    protected function setUp(): void
    {
        $this->extension = new FakeExtension();
        $this->http = new FakeHttpClient();
    }

    public function testRefusedUploadLeavesNothingForTheNextTrace(): void
    {
        $this->assertNextTraceIsClean(SubmitResult::retryableFailure(429, 'Too Many Requests'));
    }

    public function testThrowingUploadLeavesNothingForTheNextTrace(): void
    {
        $this->assertNextTraceIsClean(new RuntimeException('network down'));
    }

    public function testCliRecordsOnlyTheExceptionClass(): void
    {
        $this->assertOnlyTheClassIsRecorded(function (): void {
            $this->runner()->profile('users:import', static function (): void {
                throw new RuntimeException(self::MESSAGE);
            });
        }, RuntimeException::class);
    }

    public function testSlim3RecordsOnlyTheExceptionClass(): void
    {
        $this->assertOnlyTheClassIsRecorded(function (): void {
            $middleware = new Slim3Middleware($this->createConfig(), $this->factory());
            $middleware($this->createRequest(), $this->createResponse(), static function (): void {
                throw new RuntimeException(self::MESSAGE);
            });
        }, RuntimeException::class);
    }

    public function testSlim4RecordsOnlyTheExceptionClass(): void
    {
        $this->assertOnlyTheClassIsRecorded(function (): void {
            $middleware = new Slim4Middleware($this->createConfig(), $this->factory());
            $middleware->process($this->createRequest(), $this->handler(static function (): void {
                throw new RuntimeException(self::MESSAGE);
            }));
        }, RuntimeException::class);
    }

    public function testAnonymousExceptionClassDoesNotRecordItsFilePath(): void
    {
        $this->assertOnlyTheClassIsRecorded(function (): void {
            $this->runner()->profile('users:import', static function (): void {
                throw new class(self::MESSAGE) extends RuntimeException {
                };
            });
        }, PHP_VERSION_ID >= 80000 ? 'RuntimeException@anonymous' : 'class@anonymous');
    }

    public function testUnusableAttributeLeavesNothingBehind(): void
    {
        $runner = $this->runner();

        try {
            $runner->profile('first', static function (): void {
                /** @phpstan-ignore-next-line a wrong value on purpose */
            }, ['bad' => new \stdClass()]);
            $this->fail('Expected error was not thrown.');
        } catch (\Error $error) {
            $this->assertSame(\Error::class, get_class($error));
        }

        $runner->profile('second', static function (): void {
        });

        $this->assertCount(2, $this->http->uploads);
        $this->assertSame('cli.second', $this->http->uploads[1]['attributes']['action']);
        $this->assertArrayNotHasKey('exception', $this->http->uploads[1]['attributes']);
    }

    public function testProfileInsideARequestKeepsTheRequestTrace(): void
    {
        $middleware = new Slim4Middleware($this->createConfig(), $this->factory());

        $middleware->process($this->createRequest(), $this->handler(function (): void {
            $this->extension->call('request_before');
            $this->runner()->profile('sync-job', function (): void {
                $this->extension->call('job_work');
            });
            gc_collect_cycles();
            $this->extension->call('request_after');
        }));

        $this->assertCount(1, $this->http->uploads);
        $this->assertSame(['request_before', 'job_work', 'request_after'], $this->http->uploads[0]['calls']);
        $this->assertSame('http', $this->http->uploads[0]['attributes']['source']);
    }

    public function testProfileInsideAProfileOnTheSameRunnerKeepsTheOuterTrace(): void
    {
        $runner = $this->runner();

        $runner->profile('outer', function () use ($runner): void {
            $this->extension->call('outer_before');
            $runner->profile('inner', function (): void {
                $this->extension->call('inner_work');
            });
            $this->extension->call('outer_after');
        });
        $runner->profile('next', static function (): void {
        });

        $this->assertCount(2, $this->http->uploads);
        $this->assertSame(['outer_before', 'inner_work', 'outer_after'], $this->http->uploads[0]['calls']);
        $this->assertSame('cli.outer', $this->http->uploads[0]['attributes']['action']);
        $this->assertSame('cli.next', $this->http->uploads[1]['attributes']['action']);
    }

    public function testSpanThatCannotBeStoppedStillClearsTheTrace(): void
    {
        $client = $this->createClientMock();
        $client->stopReturn = false;
        $runner = new CliTraceRunner($this->createConfig(), static function () use ($client) {
            return $client;
        });

        $runner->profile('first', static function (): void {
        });

        $this->assertSame(0, $client->submitCalls);
        $this->assertSame(1, $client->resetCalls);
    }

    /**
     * @param SubmitResult|\Throwable $firstAnswer
     */
    private function assertNextTraceIsClean($firstAnswer): void
    {
        $this->http->answers = [$firstAnswer];
        $runner = $this->runner();

        $runner->profile('first', function (): void {
            $this->extension->call('first_work');
        }, ['first_user' => 'one']);
        $runner->profile('second', function (): void {
            $this->extension->call('second_work');
        });

        $this->assertCount(2, $this->http->uploads);
        $this->assertSame(['second_work'], $this->http->uploads[1]['calls']);
        $this->assertSame('cli.second', $this->http->uploads[1]['attributes']['action']);
        $this->assertArrayNotHasKey('first_user', $this->http->uploads[1]['attributes']);
        $this->assertSame([], $this->extension->calls);
    }

    private function assertOnlyTheClassIsRecorded(callable $run, string $class): void
    {
        try {
            $run();
            $this->fail('Expected exception was not thrown.');
        } catch (RuntimeException $exception) {
            $this->assertSame(self::MESSAGE, $exception->getMessage());
        }

        $this->assertCount(1, $this->http->uploads);
        $attributes = $this->http->uploads[0]['attributes'];
        foreach ($attributes as $value) {
            $this->assertStringNotContainsString('markerA1', $value);
            $this->assertStringNotContainsString('markerB2', $value);
        }
        $this->assertSame($class, $attributes['exception']);
    }

    private function runner(): CliTraceRunner
    {
        return new CliTraceRunner($this->createConfig(), $this->factory());
    }

    private function factory(): callable
    {
        return function (Config $config): Perfbase {
            return new Perfbase($config, $this->extension, new ApiClient($config, $this->http));
        };
    }

    private function handler(callable $work): RequestHandlerInterface
    {
        return new class($work, $this->createResponse()) implements RequestHandlerInterface {
            /** @var callable */
            private $work;

            private ResponseInterface $response;

            public function __construct(callable $work, ResponseInterface $response)
            {
                $this->work = $work;
                $this->response = $response;
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                ($this->work)();

                return $this->response;
            }
        };
    }
}
