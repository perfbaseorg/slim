<?php

namespace Perfbase\Slim\Lifecycle;

use Perfbase\Slim\Buffer\Sending;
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

    /**
     * The profiler that started the running trace. The extension holds one
     * trace per process, so this is shared by every client and entrypoint.
     * Weak, so an abandoned profiler does not block later ones.
     *
     * @var \WeakReference<self>|null
     */
    private static ?\WeakReference $owner = null;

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

        // A nested profiler records into the running trace. It must not even
        // build a client: the SDK clears the trace when a client is destroyed.
        if (self::$owner !== null && self::$owner->get() !== null) {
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
            self::$owner = \WeakReference::create($this);
            $this->setDefaultAttributes();
        } catch (\Throwable $throwable) {
            $this->discardState();
            $this->started = false;
            self::$owner = null;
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
        // The SDK clears the trace itself after a successful upload, and so does
        // taking it for the buffer.
        $cleared = false;

        try {
            foreach ($this->attributes as $key => $value) {
                $this->client->setAttribute($key, $value);
            }

            if ($this->client->stopTraceSpan($this->spanName) && $this->shouldSubmitTrace()) {
                $sending = new Sending($this->config, $this->clientProvider->extension());
                $buffer = $sending->buffer();

                if ($buffer !== null) {
                    $cleared = true;
                    $sending->record($buffer, $this->client);
                } else {
                    $result = $this->client->submitTrace();
                    $cleared = $result->isSuccess();
                    if (!$cleared) {
                        $failure = new RuntimeException(sprintf(
                            'Trace submission failed (%s): %s',
                            $result->getStatus(),
                            $result->getMessage()
                        ));
                        $failureContext = 'submit';
                    }
                }
            }
        } catch (\Throwable $throwable) {
            $failure = $throwable;
        } finally {
            if (!$cleared) {
                $this->discardState(false);
            }

            $this->started = false;
            self::$owner = null;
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

    /**
     * Records the class name only: messages can hold personal data, tokens
     * or SQL values.
     */
    public function setException(\Throwable $throwable): void
    {
        // An anonymous class name carries its file path after a null byte.
        $this->setAttribute('exception', explode("\0", get_class($throwable))[0]);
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
