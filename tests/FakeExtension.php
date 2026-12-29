<?php

namespace Perfbase\Slim\Tests;

use Perfbase\SDK\Extension\ExtensionInterface;

/**
 * Like the real extension, keeps calls and attributes until reset().
 */
class FakeExtension implements ExtensionInterface
{
    /** @var array<int, string> */
    public array $calls = [];

    /** @var array<string, string> */
    public array $attributes = [];

    public function isAvailable(): bool
    {
        return true;
    }

    /**
     * @param array<string, string> $attributes
     */
    public function startSpan(string $spanName, int $flags, array $attributes = []): void
    {
    }

    public function stopSpan(string $spanName): void
    {
    }

    public function call(string $function): void
    {
        $this->calls[] = $function;
    }

    public function getSpanData(string $spanName = ''): string
    {
        return (string) json_encode(['calls' => $this->calls, 'attributes' => $this->attributes]);
    }

    public function getVersion(): string
    {
        return '0.1.0';
    }

    public function getWireVersion(): int
    {
        return 1;
    }

    public function getFlags(): int
    {
        return 0;
    }

    public function setAttribute(string $key, string $value): void
    {
        $this->attributes[$key] = $value;
    }

    public function reset(): void
    {
        $this->calls = [];
        $this->attributes = [];
    }
}
