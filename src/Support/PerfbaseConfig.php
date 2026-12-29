<?php

namespace Perfbase\Slim\Support;

use InvalidArgumentException;
use Perfbase\SDK\FeatureFlags;

class PerfbaseConfig
{
    /**
     * @var array<string, mixed>
     */
    private array $config;

    /**
     * @param array<string, mixed> $config
     */
    private function __construct(array $config)
    {
        $this->config = $config;
    }

    /**
     * @param self|array<string, mixed>|null $config
     */
    public static function from($config = null): self
    {
        if ($config instanceof self) {
            return $config;
        }

        if ($config === null) {
            $config = [];
        }

        $config = self::normalize($config);

        $merged = array_replace_recursive(self::defaults(), $config);

        if (array_key_exists('include', $config) && is_array($config['include'])) {
            $merged['include'] = array_replace(self::defaults()['include'], $config['include']);
        }

        if (array_key_exists('exclude', $config) && is_array($config['exclude'])) {
            $merged['exclude'] = array_replace(self::defaults()['exclude'], $config['exclude']);
        }

        if (array_key_exists('profile_http_status_codes', $config) && is_array($config['profile_http_status_codes'])) {
            $merged['profile_http_status_codes'] = $config['profile_http_status_codes'];
        }

        self::validate($merged);

        return new self($merged);
    }

    /**
     * @return array<string, mixed>
     */
    public static function defaults(): array
    {
        return [
            'enabled' => false,
            'debug' => false,
            'log_errors' => true,
            'api_key' => '',
            'api_url' => 'https://ingress.perfbase.cloud',
            'sample_rate' => 0.1,
            'profile_http_status_codes' => [...range(200, 299), ...range(500, 599)],
            'timeout' => 10,
            'proxy' => null,
            'flags' => FeatureFlags::DefaultFlags,
            'environment' => 'production',
            'app_version' => '',
            'include' => [
                'http' => ['*'],
                'cli' => ['*'],
            ],
            'exclude' => [
                'http' => [],
                'cli' => [],
            ],
            'user_id_resolver' => null,
            // How finished traces reach Perfbase; see the README, "Sending".
            'sending' => [
                'mode' => 'sync',
                'max_megabytes' => 100,
                'max_age_hours' => 24,
                'file' => ['path' => null],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function all(): array
    {
        return $this->config;
    }

    public function enabled(): bool
    {
        return !empty($this->config['enabled']) && trim((string) $this->config['api_key']) !== '';
    }

    public function debug(): bool
    {
        return (bool) $this->config['debug'];
    }

    public function logErrors(): bool
    {
        return (bool) $this->config['log_errors'];
    }

    public function sampleRate(): float
    {
        return (float) $this->config['sample_rate'];
    }

    /**
     * @return array<int, int>
     */
    public function profileHttpStatusCodes(): array
    {
        $statusCodes = $this->config['profile_http_status_codes'] ?? [...range(200, 299), ...range(500, 599)];

        if (!is_array($statusCodes)) {
            return [...range(200, 299), ...range(500, 599)];
        }

        $normalized = [];

        foreach ($statusCodes as $statusCode) {
            if (is_int($statusCode)) {
                $normalized[] = $statusCode;
                continue;
            }

            if (is_string($statusCode) && ctype_digit($statusCode)) {
                $normalized[] = (int) $statusCode;
            }
        }

        return array_values(array_unique($normalized));
    }

    public function environment(): string
    {
        return (string) $this->config['environment'];
    }

    public function appVersion(): string
    {
        return (string) $this->config['app_version'];
    }

    /**
     * @return array<int, string>
     */
    public function includePatterns(string $context): array
    {
        return $this->readPatterns('include', $context);
    }

    /**
     * @return array<int, string>
     */
    public function excludePatterns(string $context): array
    {
        return $this->readPatterns('exclude', $context);
    }

    /**
     * @return callable|null
     */
    public function userIdResolver()
    {
        $resolver = $this->config['user_id_resolver'] ?? null;

        return is_callable($resolver) ? $resolver : null;
    }

    /**
     * @return array<string, mixed>
     */
    public function sdkConfig(): array
    {
        return [
            'api_key' => (string) $this->config['api_key'],
            'api_url' => (string) $this->config['api_url'],
            'flags' => (int) $this->config['flags'],
            'timeout' => (int) $this->config['timeout'],
            'proxy' => $this->normalizeProxy($this->config['proxy']),
        ];
    }

    /**
     * @param mixed $proxy
     */
    private function normalizeProxy($proxy): ?string
    {
        if (!is_string($proxy) || trim($proxy) === '') {
            return null;
        }

        return $proxy;
    }

    /**
     * Values usually come from getenv() / $_ENV and arrive as strings ("12",
     * "") or `false` when unset. The SDK Config is type-strict, so empty values
     * fall back to the defaults and numeric strings become integers before
     * validation. Anything else is left for validate() to reject.
     *
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    private static function normalize(array $config): array
    {
        $defaults = self::defaults();

        if (array_key_exists('api_key', $config)) {
            $config['api_key'] = is_string($config['api_key']) ? trim($config['api_key']) : '';
        }

        foreach (['api_url', 'proxy'] as $key) {
            if (!array_key_exists($key, $config)) {
                continue;
            }

            $value = $config[$key];
            if ($value === null || $value === false || (is_string($value) && trim($value) === '')) {
                $config[$key] = $defaults[$key];
            } elseif (is_string($value)) {
                $config[$key] = trim($value);
            }
        }

        foreach (['timeout', 'flags', 'sample_rate'] as $key) {
            if (!array_key_exists($key, $config)) {
                continue;
            }

            $value = $config[$key];
            if ($value === null || $value === false || (is_string($value) && trim($value) === '')) {
                $config[$key] = $defaults[$key];
            } elseif ($key !== 'sample_rate' && is_string($value) && preg_match('/^\s*\d+\s*$/', $value) === 1) {
                $config[$key] = (int) $value;
            }
        }

        return $config;
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function validate(array $config): void
    {
        if (!empty($config['enabled']) && trim((string) ($config['api_key'] ?? '')) === '') {
            // A missing key (e.g. an unset environment variable) disables
            // profiling instead of breaking the application at boot. Debug
            // mode keeps the hard failure so the misconfiguration is obvious.
            if (!empty($config['debug'])) {
                throw new InvalidArgumentException('The "api_key" option must be configured when profiling is enabled.');
            }

            if (!array_key_exists('log_errors', $config) || !empty($config['log_errors'])) {
                error_log('Perfbase profiling disabled: the "api_key" option is empty.');
            }
        }

        if (filter_var((string) ($config['api_url'] ?? ''), FILTER_VALIDATE_URL) === false) {
            throw new InvalidArgumentException('The "api_url" option must be a valid URL.');
        }

        $sampleRate = $config['sample_rate'] ?? null;
        if (!is_numeric($sampleRate) || (float) $sampleRate < 0.0 || (float) $sampleRate > 1.0) {
            throw new InvalidArgumentException('The "sample_rate" option must be between 0.0 and 1.0.');
        }

        $httpStatusCodes = $config['profile_http_status_codes'] ?? null;
        if (!is_array($httpStatusCodes)) {
            throw new InvalidArgumentException('The "profile_http_status_codes" option must be an array of HTTP status codes.');
        }

        $timeout = $config['timeout'] ?? null;
        if (!is_numeric($timeout) || (int) $timeout < 1) {
            throw new InvalidArgumentException('The "timeout" option must be at least 1.');
        }

        $proxy = $config['proxy'] ?? null;
        if ($proxy !== null && $proxy !== '' && (!is_string($proxy) || filter_var($proxy, FILTER_VALIDATE_URL) === false)) {
            throw new InvalidArgumentException('The "proxy" option must be null, empty, or a valid URL.');
        }

        $flags = $config['flags'] ?? null;
        if (!is_numeric($flags) || (int) $flags < 0) {
            throw new InvalidArgumentException('The "flags" option must be a non-negative integer.');
        }

        if (array_key_exists('user_id_resolver', $config) && $config['user_id_resolver'] !== null && !is_callable($config['user_id_resolver'])) {
            throw new InvalidArgumentException('The "user_id_resolver" option must be callable or null.');
        }
    }

    /**
     * @return array<int, string>
     */
    private function readPatterns(string $bucket, string $context): array
    {
        $patterns = $this->config[$bucket][$context] ?? [];

        if (!is_array($patterns)) {
            return [];
        }

        $values = [];

        foreach ($patterns as $pattern) {
            if (is_string($pattern) && $pattern !== '') {
                $values[] = $pattern;
            }
        }

        return $values;
    }
}
