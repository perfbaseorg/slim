<?php

namespace Perfbase\Slim\Buffer;

use Perfbase\SDK\Extension\ExtensionInterface;
use Perfbase\SDK\Extension\PerfbaseExtension;
use Perfbase\SDK\Perfbase;
use Perfbase\Slim\Support\PerfbaseConfig;
use RuntimeException;

/**
 * The `sending` settings and what follows from them.
 */
class Sending
{
    public const SYNC = 'sync';
    public const FILE = 'file';

    private PerfbaseConfig $config;

    private ?ExtensionInterface $extension;

    /** @var array<string, mixed> */
    private array $server;

    private string $sapi;

    /** @var array<string, true> */
    private static array $reported = [];

    /**
     * @param array<string, mixed>|null $server $_SERVER, unless a test says otherwise
     */
    public function __construct(
        PerfbaseConfig $config,
        ?ExtensionInterface $extension = null,
        ?array $server = null,
        string $sapi = PHP_SAPI
    ) {
        $this->config = $config;
        $this->extension = $extension;
        $this->server = $server ?? $_SERVER;
        $this->sapi = $sapi;
    }

    /**
     * The configured mode, `sync` for anything unknown.
     */
    public function mode(): string
    {
        return $this->setting('mode') === self::FILE ? self::FILE : self::SYNC;
    }

    /**
     * The folder of traces, or null when traces are sent at once.
     */
    public function buffer(): ?FileBuffer
    {
        if ($this->mode() === self::SYNC) {
            $configured = $this->setting('mode');
            if (!in_array($configured, [null, false, '', self::SYNC], true)) {
                $this->misconfigured('unknown sending.mode, using sync. Use sync or file.');
            }

            return null;
        }

        $path = $this->setting('path', 'file');
        if (!is_string($path) || preg_match('~^([/\\\\]|[A-Za-z]:|[a-z]+://)~', $path) !== 1) {
            $this->misconfigured(
                'sending.mode "file" needs sending.file.path, an absolute path outside the web folder. Using sync.'
            );

            return null;
        }

        if ($this->isInWebFolder($path)) {
            $this->misconfigured(
                'sending.file.path is inside the web folder, where anyone could download the traces. Using sync.'
            );

            return null;
        }

        return new FileBuffer($this, rtrim($path, '/\\'));
    }

    /**
     * Take the finished trace from the extension and keep it for
     * `perfbase-slim sync`. The extension is empty afterwards, whatever happens.
     */
    public function record(FileBuffer $buffer, Perfbase $client): void
    {
        $extension = $this->extension ?? new PerfbaseExtension();

        try {
            // As submitTrace() does, so that both ways record the same.
            $client->setAttribute('feature_flags', (string) $extension->getFlags());
            $payload = $client->getTraceData();
            $version = $extension->getVersion();
            $wireVersion = $extension->getWireVersion();
        } finally {
            $client->reset();
        }

        if ($payload === '' || $version === '' || $wireVersion <= 0) {
            throw new RuntimeException('Extension returned no usable trace');
        }

        $buffer->store($payload, $version, $wireVersion);
    }

    public function maxBytes(): int
    {
        return (int) ($this->positive('max_megabytes', 100) * 1048576);
    }

    public function maxAgeSeconds(): int
    {
        return (int) ($this->positive('max_age_hours', 24) * 3600);
    }

    public function config(): PerfbaseConfig
    {
        return $this->config;
    }

    public function debug(): bool
    {
        return $this->config->debug();
    }

    public function log(string $message): void
    {
        if ($this->config->logErrors()) {
            error_log('Perfbase: ' . $message);
        }
    }

    private function misconfigured(string $message): void
    {
        if ($this->debug()) {
            throw new RuntimeException($message);
        }

        // Once per process; under PHP-FPM that is once per request.
        if (!isset(self::$reported[$message])) {
            self::$reported[$message] = true;
            $this->log($message);
        }
    }

    /**
     * Whether a web request can tell that the path is below what the web server
     * serves. A command line has no web folder, so there the answer is no.
     */
    private function isInWebFolder(string $path): bool
    {
        if ($this->sapi === 'cli' || $this->sapi === 'phpdbg') {
            return false;
        }

        $roots = [];
        if (!empty($this->server['DOCUMENT_ROOT'])) {
            $roots[] = (string) $this->server['DOCUMENT_ROOT'];
        }
        // The folder of the front controller, for servers that give no root.
        if (!empty($this->server['SCRIPT_FILENAME'])) {
            $roots[] = dirname((string) $this->server['SCRIPT_FILENAME']);
        }

        $path = self::resolve($path);
        foreach ($roots as $root) {
            $root = self::resolve($root);
            if ($root !== '' && ($path === $root || strpos($path, rtrim($root, '/') . '/') === 0)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The real path of something that may not exist yet: links followed as far
     * as it exists, `.` and `..` taken out.
     */
    private static function resolve(string $path): string
    {
        $path = str_replace('\\', '/', $path);
        $resolved = strpos($path, '/') === 0 ? '' : null;

        foreach (explode('/', $path) as $part) {
            if ($part === '' || $part === '.') {
                if ($resolved === null) {
                    $resolved = $part;
                }
                continue;
            }
            if ($part === '..') {
                $resolved = str_replace('\\', '/', dirname((string) $resolved));
                $resolved = $resolved === '/' ? '' : $resolved;
                continue;
            }
            $next = $resolved === null ? $part : $resolved . '/' . $part;
            $real = @realpath($next);
            $resolved = $real === false ? $next : str_replace('\\', '/', $real);
        }

        return (string) $resolved;
    }

    private function positive(string $key, int $default): float
    {
        $value = $this->setting($key);

        return is_numeric($value) && $value > 0 ? (float) $value : (float) $default;
    }

    /**
     * @return mixed
     */
    private function setting(string $key, ?string $group = null)
    {
        $settings = $this->config->all()['sending'] ?? [];
        if ($group !== null) {
            $settings = is_array($settings) ? ($settings[$group] ?? []) : [];
        }
        $value = is_array($settings) ? ($settings[$key] ?? null) : null;

        return is_string($value) ? trim($value) : $value;
    }
}
