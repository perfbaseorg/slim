<?php

namespace Perfbase\Slim\Tests\Support;

use Perfbase\Slim\Support\SpanNaming;
use Perfbase\Slim\Tests\FakeRoute;
use Perfbase\Slim\Tests\TestCase;

class SpanNamingTest extends TestCase
{
    public function testPrefersRoutePatternForHttp(): void
    {
        $request = $this->createRequest('GET', 'https://example.com/articles/42', [
            'route' => new FakeRoute('/articles/{id}', 'articles.show'),
        ]);

        $this->assertSame('http', SpanNaming::forHttp($request));
        $this->assertSame('GET /articles/{id}', SpanNaming::httpAction($request));
        $this->assertSame('articles.show', SpanNaming::routeName($request));
    }

    public function testFallsBackToPathForHttp(): void
    {
        $request = $this->createRequest('POST', 'https://example.com/checkouts/123?token=abc');

        $this->assertSame('http', SpanNaming::forHttp($request));
        $this->assertSame('POST /checkouts/123', SpanNaming::httpAction($request));
    }

    /**
     * Slim's own RouteContext throws when a part of the routing is missing.
     */
    public function testReadsTheRouteWithoutAskingSlim(): void
    {
        $request = $this->createRequest('GET', 'https://example.com/articles/42', [
            '__route__' => new FakeRoute('/articles/{id}', 'articles.show'),
        ]);

        $this->assertSame('GET /articles/{id}', SpanNaming::httpAction($request));
        $this->assertSame('articles.show', SpanNaming::routeName($request));
    }

    public function testCliNamingUsesCommandName(): void
    {
        $this->assertSame('cli', SpanNaming::forCli('cache:warm'));
        $this->assertSame('cli.cache:warm', SpanNaming::cliAction('cache:warm'));
    }
}
