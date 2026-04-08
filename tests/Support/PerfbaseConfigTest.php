<?php

namespace Perfbase\Slim\Tests\Support;

use InvalidArgumentException;
use Perfbase\Slim\Support\PerfbaseConfig;
use Perfbase\Slim\Tests\TestCase;

class PerfbaseConfigTest extends TestCase
{
    public function testDefaultsAreApplied(): void
    {
        $config = PerfbaseConfig::from([
            'api_key' => 'abc123',
        ]);

        $this->assertFalse($config->enabled());
        $this->assertSame(0.1, $config->sampleRate());
        $this->assertSame('production', $config->environment());
        $this->assertSame(['*'], $config->includePatterns('http'));
        $this->assertSame(['*'], $config->includePatterns('cli'));
    }

    public function testEnabledConfigRequiresApiKey(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('api_key');

        PerfbaseConfig::from([
            'enabled' => true,
            'api_key' => '',
        ]);
    }

    public function testRejectsInvalidSampleRate(): void
    {
        $this->expectException(InvalidArgumentException::class);

        PerfbaseConfig::from([
            'api_key' => 'abc123',
            'sample_rate' => 1.5,
        ]);
    }

    public function testRejectsInvalidUserIdResolver(): void
    {
        $this->expectException(InvalidArgumentException::class);

        PerfbaseConfig::from([
            'api_key' => 'abc123',
            'user_id_resolver' => 'not-a-callable',
        ]);
    }

    public function testUserIdResolverIsReturnedWhenCallable(): void
    {
        $config = PerfbaseConfig::from([
            'api_key' => 'abc123',
            'user_id_resolver' => static function (): string {
                return '42';
            },
        ]);

        $this->assertIsCallable($config->userIdResolver());
    }

    public function testEmptyIncludeArrayOverridesDefaultContextPatterns(): void
    {
        $config = PerfbaseConfig::from([
            'api_key' => 'abc123',
            'include' => [
                'http' => [],
            ],
        ]);

        $this->assertSame([], $config->includePatterns('http'));
        $this->assertSame(['*'], $config->includePatterns('cli'));
    }

    public function testEmptyExcludeArrayOverridesContextPatterns(): void
    {
        $config = PerfbaseConfig::from([
            'api_key' => 'abc123',
            'exclude' => [
                'http' => [],
            ],
        ]);

        $this->assertSame([], $config->excludePatterns('http'));
        $this->assertSame([], $config->excludePatterns('cli'));
    }
}
