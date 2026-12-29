<?php

namespace Perfbase\Slim\Slim3;

use Perfbase\SDK\Extension\ExtensionInterface;
use Perfbase\Slim\Lifecycle\HttpTraceLifecycle;
use Perfbase\Slim\Support\ErrorHandler;
use Perfbase\Slim\Support\PerfbaseClientProvider;
use Perfbase\Slim\Support\PerfbaseConfig;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

class PerfbaseMiddleware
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
     * @param callable $next
     */
    public function __invoke(
        ServerRequestInterface $request,
        ResponseInterface $response,
        $next
    ): ResponseInterface {
        $lifecycle = new HttpTraceLifecycle($request, $this->clientProvider, $this->errorHandler, $this->config);
        $lifecycle->startProfiling();
        $applicationException = null;

        try {
            $response = $next($request, $response);
            $lifecycle->setResponse($response);
        } catch (\Throwable $throwable) {
            $applicationException = $throwable;
            $lifecycle->setException($throwable);
        }

        try {
            $lifecycle->stopProfiling();
        } catch (\Throwable $profilingException) {
            if ($applicationException === null) {
                throw $profilingException;
            }
        }

        if ($applicationException !== null) {
            throw $applicationException;
        }

        return $response;
    }
}
