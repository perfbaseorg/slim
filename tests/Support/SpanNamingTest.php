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

        $this->assertSame('http.GET./articles/{id}', SpanNaming::forHttp($request));
        $this->assertSame('GET /articles/{id}', SpanNaming::httpAction($request));
        $this->assertSame('articles.show', SpanNaming::routeName($request));
    }

    public function testFallsBackToPathForHttp(): void
    {
        $request = $this->createRequest('POST', 'https://example.com/checkouts/123?token=abc');

        $this->assertSame('http.POST./checkouts/123', SpanNaming::forHttp($request));
        $this->assertSame('POST /checkouts/123', SpanNaming::httpAction($request));
    }

    public function testCliNamingUsesCommandName(): void
    {
        $this->assertSame('cli.cache:warm', SpanNaming::forCli('cache:warm'));
        $this->assertSame('cli.cache:warm', SpanNaming::cliAction('cache:warm'));
    }
}
