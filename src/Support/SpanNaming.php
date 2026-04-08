<?php

namespace Perfbase\Slim\Support;

use Psr\Http\Message\ServerRequestInterface;

class SpanNaming
{
    public static function forHttp(ServerRequestInterface $request): string
    {
        return sprintf('http.%s.%s', $request->getMethod(), self::httpIdentifier($request));
    }

    public static function httpAction(ServerRequestInterface $request): string
    {
        return sprintf('%s %s', $request->getMethod(), self::httpIdentifier($request));
    }

    public static function forCli(string $commandName): string
    {
        return sprintf('cli.%s', $commandName);
    }

    public static function cliAction(string $commandName): string
    {
        return sprintf('cli.%s', $commandName);
    }

    public static function httpIdentifier(ServerRequestInterface $request): string
    {
        $routePattern = self::routePattern($request);
        if ($routePattern !== null && $routePattern !== '') {
            return self::normalizePath($routePattern);
        }

        return self::normalizePath($request->getUri()->getPath());
    }

    public static function routePattern(ServerRequestInterface $request): ?string
    {
        $route = self::resolveRoute($request);
        if (!is_object($route) || !method_exists($route, 'getPattern')) {
            return null;
        }

        $pattern = $route->getPattern();

        return is_string($pattern) && $pattern !== '' ? self::normalizePath($pattern) : null;
    }

    public static function routeName(ServerRequestInterface $request): ?string
    {
        $route = self::resolveRoute($request);
        if (!is_object($route) || !method_exists($route, 'getName')) {
            return null;
        }

        $name = $route->getName();

        return is_string($name) && $name !== '' ? $name : null;
    }

    /**
     * @return mixed
     */
    private static function resolveRoute(ServerRequestInterface $request)
    {
        $route = $request->getAttribute('route');
        if (is_object($route)) {
            return $route;
        }

        if (class_exists('Slim\\Routing\\RouteContext')) {
            try {
                $routeContext = \Slim\Routing\RouteContext::fromRequest($request);
                $route = $routeContext->getRoute();
                if (is_object($route)) {
                    return $route;
                }
            } catch (\Throwable $throwable) {
                return null;
            }
        }

        return null;
    }

    private static function normalizePath(string $path): string
    {
        $path = trim($path);
        if ($path === '') {
            return '/';
        }

        if (substr($path, 0, 1) !== '/') {
            return '/' . $path;
        }

        return $path;
    }
}
