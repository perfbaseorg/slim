<?php

namespace Perfbase\Slim\Tests\Support;

use Perfbase\Slim\Support\ErrorHandler;
use Perfbase\Slim\Tests\TestCase;
use RuntimeException;

class ErrorHandlerTest extends TestCase
{
    public function testDebugModeRethrows(): void
    {
        $handler = new ErrorHandler(true, false);

        $this->expectException(RuntimeException::class);
        $handler->handle(new RuntimeException('boom'), 'test');
    }

    public function testProductionModeFailsOpen(): void
    {
        $handler = new ErrorHandler(false, false);

        $handler->handle(new RuntimeException('boom'), 'test');
        $this->addToAssertionCount(1);
    }
}
