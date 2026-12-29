<?php

namespace Perfbase\Slim\Cli;

use Perfbase\SDK\Extension\ExtensionInterface;
use Perfbase\Slim\Lifecycle\CliTraceLifecycle;
use Perfbase\Slim\Support\ErrorHandler;
use Perfbase\Slim\Support\PerfbaseClientProvider;
use Perfbase\Slim\Support\PerfbaseConfig;

class CliTraceRunner
{
    private PerfbaseConfig $config;

    private ErrorHandler $errorHandler;

    private PerfbaseClientProvider $clientProvider;

    /**
     * @param PerfbaseConfig|array<string, mixed>|null $config
     * @param callable|null $clientFactory
     * @param ExtensionInterface|null $extension Read for buffered traces; the native one when null
     */
    public function __construct($config = null, $clientFactory = null, ?ExtensionInterface $extension = null)
    {
        $this->config = PerfbaseConfig::from($config);
        $this->errorHandler = new ErrorHandler($this->config->debug(), $this->config->logErrors());
        $this->clientProvider = new PerfbaseClientProvider($this->config, $this->errorHandler, $clientFactory, $extension);
    }

    /**
     * @param callable $callback
     * @param array<string, scalar|null> $attributes
     * @return mixed
     * @throws \Throwable
     */
    public function profile(string $commandName, $callback, array $attributes = [])
    {
        $lifecycle = new CliTraceLifecycle($commandName, $this->clientProvider, $this->errorHandler, $this->config);
        $lifecycle->startProfiling();
        $callbackException = null;

        try {
            // Inside the try: a value that cannot be cast must not leave the trace running.
            $lifecycle->setAttributes($attributes);
            $result = $callback();

            if (is_int($result)) {
                $lifecycle->setExitCode($result);
            }
        } catch (\Throwable $throwable) {
            $callbackException = $throwable;
            $lifecycle->setException($throwable);
        }

        try {
            $lifecycle->stopProfiling();
        } catch (\Throwable $profilingException) {
            if ($callbackException === null) {
                throw $profilingException;
            }
        }

        if ($callbackException !== null) {
            throw $callbackException;
        }

        return $result;
    }
}
