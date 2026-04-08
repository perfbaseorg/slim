<?php

namespace Perfbase\Slim\Tests;

use Perfbase\SDK\Perfbase;
use Perfbase\SDK\SubmitResult;

class FakePerfbaseClient extends Perfbase
{
    public bool $extensionAvailable = true;

    public ?string $startedSpan = null;

    public ?string $stoppedSpan = null;

    /**
     * @var array<string, string>
     */
    public array $attributes = [];

    public int $startCalls = 0;

    public int $stopCalls = 0;

    public int $submitCalls = 0;

    public bool $stopReturn = true;

    public ?SubmitResult $submitResult = null;

    public function __construct()
    {
    }

    public function __destruct()
    {
    }

    public function isExtensionAvailable(): bool
    {
        return $this->extensionAvailable;
    }

    /**
     * @param array<string, string> $attributes
     */
    public function startTraceSpan(string $spanName, array $attributes = []): void
    {
        $this->startCalls++;
        $this->startedSpan = $spanName;
    }

    public function setAttribute(string $key, string $value): void
    {
        $this->attributes[$key] = $value;
    }

    public function stopTraceSpan(string $spanName): bool
    {
        $this->stopCalls++;
        $this->stoppedSpan = $spanName;

        return $this->stopReturn;
    }

    public function submitTrace(): SubmitResult
    {
        $this->submitCalls++;

        return $this->submitResult ?: SubmitResult::success();
    }
}
