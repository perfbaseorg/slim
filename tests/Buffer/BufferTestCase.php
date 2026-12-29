<?php

namespace Perfbase\Slim\Tests\Buffer;

use Perfbase\SDK\Http\ApiClient;
use Perfbase\SDK\Perfbase;
use Perfbase\Slim\Buffer\FileBuffer;
use Perfbase\Slim\Buffer\Sending;
use Perfbase\Slim\Cli\CliTraceRunner;
use Perfbase\Slim\Support\PerfbaseConfig;
use Perfbase\Slim\Tests\FakeExtension;
use Perfbase\Slim\Tests\FakeHttpClient;
use Perfbase\Slim\Tests\TestCase;

abstract class BufferTestCase extends TestCase
{
    protected string $directory;

    protected FakeExtension $extension;

    protected FakeHttpClient $sdkHttp;

    private string $errorLog = '';

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/perfbase-test-' . bin2hex(random_bytes(6));
        mkdir($this->directory, 0700);
        $this->extension = new FakeExtension();
        $this->sdkHttp = new FakeHttpClient();
        $this->errorLog = (string) ini_set('error_log', $this->directory . '/php.log');
        // Each test is a process of its own as far as "reported once" goes.
        $reported = new \ReflectionProperty(Sending::class, 'reported');
        if (PHP_VERSION_ID < 80100) {
            $reported->setAccessible(true);
        }
        $reported->setValue(null, []);
    }

    protected function tearDown(): void
    {
        ini_set('error_log', $this->errorLog);
        self::remove($this->directory);
    }

    /** @return array<int, string> The logged lines, without their time */
    protected function logs(): array
    {
        $log = (string) @file_get_contents($this->directory . '/php.log');

        return array_values(array_filter(array_map(static function (string $line): string {
            return (string) preg_replace('/^\[[^\]]*\] /', '', $line);
        }, explode("\n", $log))));
    }

    /**
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    protected function settings(array $config = []): array
    {
        return array_replace_recursive([
            'enabled' => true,
            'api_key' => 'test-api-key',
            'api_url' => 'https://ingest.test',
            'timeout' => 5,
            'sample_rate' => 1.0,
            'sending' => ['mode' => 'file', 'file' => ['path' => $this->directory . '/buffer']],
        ], $config);
    }

    /**
     * @param array<string, mixed> $config
     */
    protected function sending(array $config = []): Sending
    {
        return new Sending(PerfbaseConfig::from($this->settings($config)), $this->extension);
    }

    /**
     * @param array<string, mixed> $config
     */
    protected function buffer(array $config = []): FileBuffer
    {
        $buffer = $this->sending($config)->buffer();
        self::assertNotNull($buffer);

        return $buffer;
    }

    protected function clientFactory(): callable
    {
        return function ($sdkConfig): Perfbase {
            return new Perfbase($sdkConfig, $this->extension, new ApiClient($sdkConfig, $this->sdkHttp));
        };
    }

    /**
     * One profiled unit of work that calls one function.
     *
     * @param array<string, mixed> $config
     */
    protected function profile(string $name, string $function, array $config = [], ?\Throwable $exception = null): void
    {
        $runner = new CliTraceRunner($this->settings($config), $this->clientFactory(), $this->extension);
        try {
            $runner->profile($name, function () use ($function, $exception): int {
                $this->extension->call($function);
                if ($exception !== null) {
                    throw $exception;
                }

                return 0;
            });
        } catch (\Throwable $thrown) {
            self::assertSame($exception, $thrown);
        }
    }

    /**
     * Everything waiting, oldest first, without keeping it claimed.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function waiting(): array
    {
        $buffer = $this->buffer();
        $traces = [];
        while (($batch = $buffer->claim('looking')) !== null) {
            $traces = array_merge($traces, $batch['traces']);
        }
        $buffer->release('looking');

        return $traces;
    }

    protected function seedTraces(int $count, ?callable $payload = null): void
    {
        $buffer = $this->buffer();
        for ($i = 0; $i < $count; $i++) {
            $buffer->store($payload === null ? "trace-$i" : $payload(), '1.0.0', 1);
        }
        self::assertSame($count, $buffer->count());
    }

    /** @return array<int, string> */
    protected function files(): array
    {
        return glob($this->directory . '/buffer/*.trace*') ?: [];
    }

    private static function remove(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            unlink($path);
        } elseif (is_dir($path)) {
            @chmod($path, 0700);
            foreach (array_diff((array) scandir($path), ['.', '..']) as $name) {
                self::remove($path . '/' . $name);
            }
            rmdir($path);
        }
    }
}
