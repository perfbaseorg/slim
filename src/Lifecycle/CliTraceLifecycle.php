<?php

namespace Perfbase\Slim\Lifecycle;

use Perfbase\Slim\Support\ErrorHandler;
use Perfbase\Slim\Support\FilterMatcher;
use Perfbase\Slim\Support\PerfbaseClientProvider;
use Perfbase\Slim\Support\PerfbaseConfig;
use Perfbase\Slim\Support\SpanNaming;

class CliTraceLifecycle extends AbstractProfiler
{
    private string $commandName;

    public function __construct(
        string $commandName,
        PerfbaseClientProvider $clientProvider,
        ErrorHandler $errorHandler,
        PerfbaseConfig $config
    ) {
        parent::__construct(SpanNaming::forCli($commandName), $clientProvider, $errorHandler, $config);
        $this->commandName = $commandName;
    }

    protected function shouldProfile(): bool
    {
        if (!$this->config->enabled()) {
            return false;
        }

        return FilterMatcher::passesFilters(
            [$this->commandName, SpanNaming::cliAction($this->commandName)],
            $this->config->includePatterns('cli'),
            $this->config->excludePatterns('cli')
        );
    }

    protected function setDefaultAttributes(): void
    {
        parent::setDefaultAttributes();

        $this->setAttributes([
            'source' => 'cli',
            'action' => SpanNaming::cliAction($this->commandName),
        ]);
    }
}
