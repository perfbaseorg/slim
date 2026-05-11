<?php

namespace Perfbase\Slim\Lifecycle;

use Perfbase\Slim\Support\ErrorHandler;
use Perfbase\Slim\Support\PerfbaseClientProvider;
use Perfbase\Slim\Support\PerfbaseConfig;
use Perfbase\SDK\Perfbase;
use RuntimeException;

abstract class AbstractProfiler
{
    protected PerfbaseClientProvider $clientProvider;

    protected ErrorHandler $errorHandler;

    protected PerfbaseConfig $config;

    protected ?Perfbase $client = null;

    /**
     * @var array<string, string>
     */
    protected array $attributes = [];

    protected string $spanName;

    private bool $started = false;

    private bool $stopped = false;

    public function __construct(
        string $spanName,
        PerfbaseClientProvider $clientProvider,
        ErrorHandler $errorHandler,
        PerfbaseConfig $config
    ) {
        $this->spanName = $spanName;
        $this->clientProvider = $clientProvider;
        $this->errorHandler = $errorHandler;
        $this->config = $config;
    }

    public function startProfiling(): void
    {
        if ($this->started || $this->stopped) {
            return;
        }

        try {
            $this->client = $this->clientProvider->getClient();
            if ($this->client === null) {
                return;
            }

            if (!$this->passesSampleRateCheck() || !$this->shouldProfile()) {
                return;
            }

            if (!$this->client->isExtensionAvailable()) {
                return;
            }

            $this->client->startTraceSpan($this->spanName);
            $this->started = true;
            $this->setDefaultAttributes();
        } catch (\Throwable $throwable) {
            $this->discardState();
            $this->started = false;
            $this->errorHandler->handle($throwable, 'start');
        }
    }

    public function stopProfiling(): void
    {
        if (!$this->started || $this->stopped || $this->client === null) {
            return;
        }

        $this->stopped = true;
        $failure = null;
        $failureContext = 'stop';

        try {
            foreach ($this->attributes as $key => $value) {
                $this->client->setAttribute($key, $value);
            }

            if (!$this->client->stopTraceSpan($this->spanName)) {
                return;
            }

            if (!$this->shouldSubmitTrace()) {
                $this->discardState(false);
                return;
            }

            $result = $this->client->submitTrace();
            if (!$result->isSuccess()) {
                $this->discardState(false);
                $failure = new RuntimeException(sprintf(
                    'Trace submission failed (%s): %s',
                    $result->getStatus(),
                    $result->getMessage()
                ));
                $failureContext = 'submit';
            }
        } catch (\Throwable $throwable) {
            $this->discardState(false);
            $failure = $throwable;
        } finally {
            $this->started = false;
        }

        if ($failure !== null) {
            $this->errorHandler->handle($failure, $failureContext);
        }
    }

    public function setAttribute(string $key, string $value): void
    {
        $this->attributes[$key] = $value;
    }

    /**
     * @param array<string, scalar|null> $attributes
     */
    public function setAttributes(array $attributes): void
    {
        foreach ($attributes as $key => $value) {
            if ($value === null) {
                continue;
            }

            $this->setAttribute($key, (string) $value);
        }
    }

    public function setException(string $message): void
    {
        $this->setAttribute('exception', $message);
    }

    public function setExitCode(int $exitCode): void
    {
        $this->setAttribute('exit_code', (string) $exitCode);
    }

    public function hasStarted(): bool
    {
        return $this->started;
    }

    protected function setDefaultAttributes(): void
    {
        $hostname = gethostname();

        $this->setAttributes([
            'hostname' => is_string($hostname) ? $hostname : '',
            'environment' => $this->config->environment(),
            'app_version' => $this->config->appVersion(),
            'php_version' => phpversion() ?: '',
        ]);
    }

    protected function passesSampleRateCheck(): bool
    {
        $sampleRate = $this->config->sampleRate();

        if ($sampleRate <= 0.0) {
            return false;
        }

        if ($sampleRate >= 1.0) {
            return true;
        }

        return (mt_rand() / mt_getrandmax()) <= $sampleRate;
    }

    private function discardState(bool $attemptStop = true): void
    {
        if ($this->client === null) {
            return;
        }

        try {
            if ($attemptStop && $this->started) {
                $this->client->stopTraceSpan($this->spanName);
            }
        } catch (\Throwable $cleanupThrowable) {
            // Preserve the original failure path and keep cleanup best-effort.
        }

        try {
            $this->client->reset();
        } catch (\Throwable $resetThrowable) {
            // Preserve the original failure path and keep cleanup best-effort.
        }
    }

    abstract protected function shouldProfile(): bool;

    protected function shouldSubmitTrace(): bool
    {
        return true;
    }
}
