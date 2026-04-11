<?php

namespace Perfbase\Slim\Tests\Support;

use Perfbase\Slim\Support\FilterMatcher;
use Perfbase\Slim\Tests\TestCase;

class FilterMatcherTest extends TestCase
{
    public function testMatchesWildcard(): void
    {
        $this->assertTrue(FilterMatcher::matches(['GET /users'], ['*']));
    }

    public function testMatchesRegex(): void
    {
        $this->assertTrue(FilterMatcher::matches(['GET /users/42'], ['/^GET \/users\/[0-9]+$/']));
    }

    public function testMatchesRegexWithModifiers(): void
    {
        $this->assertTrue(FilterMatcher::matches(['GET /ADMIN'], ['/^get \/admin$/i']));
    }

    public function testMatchesGlob(): void
    {
        $this->assertTrue(FilterMatcher::matches(['GET /admin/users'], ['GET /admin/*']));
    }

    public function testExcludeWins(): void
    {
        $this->assertFalse(FilterMatcher::passesFilters(
            ['GET /health'],
            ['*'],
            ['GET /health']
        ));
    }

    public function testInvalidRegexFailsClosedWithoutWarning(): void
    {
        set_error_handler(static function ($severity, $message, $file, $line): void {
            throw new \ErrorException($message, 0, $severity, $file, $line);
        });

        try {
            $this->assertFalse(FilterMatcher::matches(['GET /users'], ['/(/']));
        } finally {
            restore_error_handler();
        }
    }
}
