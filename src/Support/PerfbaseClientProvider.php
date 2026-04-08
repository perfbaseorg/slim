<?php

namespace Perfbase\Slim\Support;

use Perfbase\SDK\Config;
use Perfbase\SDK\Perfbase;

class PerfbaseClientProvider
{
    private PerfbaseConfig $config;

    private ErrorHandler $errorHandler;

    /**
     * @var callable
     */
    private $clientFactory;

    private ?Perfbase $client = null;

    private bool $initialized = false;

    /**
     * @param callable|null $clientFactory
     */
    public function __construct(PerfbaseConfig $config, ErrorHandler $errorHandler, $clientFactory = null)
    {
        $this->config = $config;
        $this->errorHandler = $errorHandler;
        $this->clientFactory = $clientFactory ?? static function (Config $sdkConfig): Perfbase {
            return new Perfbase($sdkConfig);
        };
    }

    public function getClient(): ?Perfbase
    {
        if ($this->initialized) {
            return $this->client;
        }

        $this->initialized = true;

        $sdkConfig = $this->config->sdkConfig();
        if (trim((string) ($sdkConfig['api_key'] ?? '')) === '') {
            $this->client = null;
            return null;
        }

        try {
            $factory = $this->clientFactory;
            $client = $factory(Config::fromArray($sdkConfig));

            if (!$client instanceof Perfbase) {
                throw new \RuntimeException('Perfbase client factory must return a Perfbase instance.');
            }

            $this->client = $client;
        } catch (\Throwable $throwable) {
            $this->client = null;
            $this->errorHandler->handle($throwable, 'sdk_init');
        }

        return $this->client;
    }
}
