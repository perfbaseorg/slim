<?php

namespace Perfbase\Slim\Lifecycle;

use Perfbase\Slim\Support\ErrorHandler;
use Perfbase\Slim\Support\FilterMatcher;
use Perfbase\Slim\Support\PerfbaseClientProvider;
use Perfbase\Slim\Support\PerfbaseConfig;
use Perfbase\Slim\Support\SpanNaming;
use Perfbase\SDK\Utils\UrlSanitizer;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

class HttpTraceLifecycle extends AbstractProfiler
{
    private ServerRequestInterface $request;

    private ?int $responseStatusCode = null;

    public function __construct(
        ServerRequestInterface $request,
        PerfbaseClientProvider $clientProvider,
        ErrorHandler $errorHandler,
        PerfbaseConfig $config
    ) {
        parent::__construct(SpanNaming::forHttp($request), $clientProvider, $errorHandler, $config);
        $this->request = $request;
    }

    public function setResponse(ResponseInterface $response): void
    {
        $this->responseStatusCode = $response->getStatusCode();
        $this->setAttribute('http_status_code', (string) $this->responseStatusCode);
    }

    protected function shouldProfile(): bool
    {
        if (!$this->config->enabled()) {
            return false;
        }

        return FilterMatcher::passesFilters(
            $this->buildFilterComponents(),
            $this->config->includePatterns('http'),
            $this->config->excludePatterns('http')
        );
    }

    protected function setDefaultAttributes(): void
    {
        parent::setDefaultAttributes();

        $this->setAttributes([
            'source' => 'http',
            'action' => SpanNaming::httpAction($this->request),
            'http_method' => $this->request->getMethod(),
            'http_url' => $this->resolveHttpUrl(),
            'user_ip' => $this->resolveUserIp(),
            'user_agent' => $this->resolveUserAgent(),
        ]);

        $userId = $this->resolveUserId();
        if ($userId !== null && $userId !== '') {
            $this->setAttribute('user_id', $userId);
        }
    }

    protected function shouldSubmitTrace(): bool
    {
        if ($this->responseStatusCode === null) {
            return true;
        }

        return in_array($this->responseStatusCode, $this->config->profileHttpStatusCodes(), true);
    }

    /**
     * @return array<int, string>
     */
    private function buildFilterComponents(): array
    {
        $path = $this->normalizePath($this->request->getUri()->getPath());
        $routePattern = SpanNaming::routePattern($this->request);
        $routeName = SpanNaming::routeName($this->request);

        $components = [
            sprintf('%s %s', $this->request->getMethod(), $path),
            $path,
        ];

        if ($routePattern !== null && $routePattern !== '') {
            $components[] = $routePattern;
            $components[] = sprintf('%s %s', $this->request->getMethod(), $routePattern);
        }

        if ($routeName !== null && $routeName !== '') {
            $components[] = $routeName;
        }

        return array_values(array_unique($components));
    }

    /**
     * Full request URL. The query string is kept because it often identifies
     * the operation (`?method=example`); credential-looking parameter values
     * are redacted, and user info and the fragment are dropped, by the SDK.
     */
    private function resolveHttpUrl(): string
    {
        $uri = $this->request->getUri();
        $url = '';

        if ($uri->getScheme() !== '') {
            $url .= $uri->getScheme() . '://';
        }

        if ($uri->getAuthority() !== '') {
            $url .= $uri->getAuthority();
        }

        $url .= $this->normalizePath($uri->getPath());

        $query = $uri->getQuery();
        if ($query !== '') {
            $url .= '?' . $query;
        }

        return UrlSanitizer::sanitize($url);
    }

    private function resolveUserId(): ?string
    {
        $resolver = $this->config->userIdResolver();
        if ($resolver === null) {
            return null;
        }

        $result = $resolver($this->request);

        if (is_scalar($result)) {
            return (string) $result;
        }

        if (is_object($result) && method_exists($result, '__toString')) {
            return (string) $result;
        }

        return null;
    }

    private function resolveUserIp(): string
    {
        $serverParams = $this->request->getServerParams();

        foreach (['HTTP_CF_CONNECTING_IP', 'HTTP_X_FORWARDED_FOR', 'REMOTE_ADDR'] as $key) {
            if (!isset($serverParams[$key]) || !is_string($serverParams[$key]) || trim($serverParams[$key]) === '') {
                continue;
            }

            $value = $serverParams[$key];
            if ($key === 'HTTP_X_FORWARDED_FOR') {
                $parts = explode(',', $value);
                return trim((string) $parts[0]);
            }

            return $value;
        }

        return '';
    }

    private function resolveUserAgent(): string
    {
        $header = $this->request->getHeaderLine('User-Agent');
        if ($header !== '') {
            return $header;
        }

        $serverParams = $this->request->getServerParams();
        $value = $serverParams['HTTP_USER_AGENT'] ?? '';

        return is_string($value) ? $value : '';
    }

    private function normalizePath(string $path): string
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
