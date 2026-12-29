<?php

namespace Perfbase\Slim\Buffer;

use Throwable;

/**
 * Finished traces that wait for `perfbase-slim sync`: one file per trace, a
 * JSON header line, then the payload.
 *
 * The name starts with the time in microseconds. A run claims a file by
 * renaming it to `<name>.claim-<until>-<token>`, which only one run can do.
 *
 * A trace is an array with `key` (its path), `id`, `w` (wire version), `v`
 * (extension version), `t` (created at) and `payload`.
 */
class FileBuffer
{
    /** A claim that is not finished within this time is free again. */
    public const CLAIM_SECONDS = 120;

    public const BATCH_TRACES = 100;

    /** The ingest's limit on the whole body of a request. */
    public const BATCH_BYTES = 16777216;

    /** `PBB1`, before the first trace. */
    private const BODY_BYTES = 4;

    /** Around each payload: two lengths, and a header of 1024 bytes at most. */
    private const FRAME_BYTES = 1032;

    private const NAME = '/^((\d{16})-[0-9a-f-]+\.trace)(?:\.claim-(\d+)-(\w+))?$/';

    private Sending $sending;

    private string $directory;

    public function __construct(Sending $sending, string $directory)
    {
        $this->sending = $sending;
        $this->directory = $directory;
    }

    /**
     * Keep a trace for later. A full buffer drops it.
     */
    public function store(string $payload, string $extensionVersion, int $wireVersion): void
    {
        try {
            if ($this->rememberedBytes() + strlen($payload) > $this->sending->maxBytes()) {
                $this->logFull();

                return;
            }

            $this->write([
                'id' => self::uuid(),
                'w' => $wireVersion,
                'v' => $extensionVersion,
                't' => gmdate('Y-m-d\TH:i:s\Z'),
            ], $payload);
        } catch (Throwable $e) {
            if ($this->sending->debug()) {
                throw $e;
            }

            $this->sending->log(sprintf(
                'a trace could not be stored (%s).',
                $e instanceof BufferException ? $e->getMessage() : get_class($e)
            ));
        }
    }

    /** Add up the size again, so that requests see what was just sent. */
    public function renewRememberedBytes(): void
    {
        if (is_dir($this->directory)) {
            @file_put_contents($this->directory . '/.bytes', (string) $this->bytes());
        }
    }

    public function count(): int
    {
        return count($this->files());
    }

    public function bytes(): int
    {
        $bytes = 0;
        foreach (array_keys($this->files()) as $path) {
            // Another run may have taken it in the meantime.
            $bytes += (int) @filesize($path);
        }

        return $bytes;
    }

    /** The payload of the trace that came last, left where it is; null when none waits. */
    public function newest(): ?string
    {
        $files = array_keys($this->files());
        // Another run may have taken it in the meantime.
        $content = $files === [] ? false : @file_get_contents($files[count($files) - 1]);
        $header = $content === false ? false : strpos($content, "\n");

        return $content === false || $header === false ? null : (string) substr($content, $header + 1);
    }

    /**
     * Claim the oldest free traces for one request. Damaged ones are removed.
     *
     * @return array{traces: array<int, array<string, mixed>>, damaged: int}|null Null when nothing is free
     */
    public function claim(string $token): ?array
    {
        $now = time();
        $traces = [];
        $damaged = 0;
        $bytes = self::BODY_BYTES;
        $claimed = 0;

        foreach ($this->files() as $path => $file) {
            if ($file['token'] === $token || $file['until'] > $now) {
                continue;
            }

            // The file's size, a little more than its payload's.
            $bytes += self::bytesInRequest((int) @filesize($path));
            if ($claimed === self::BATCH_TRACES || ($claimed > 0 && $bytes > self::BATCH_BYTES)) {
                break;
            }

            $mine = $this->directory . '/' . $file['name'] . '.claim-' . ($now + self::CLAIM_SECONDS) . '-' . $token;
            if (!@rename($path, $mine)) {
                continue;
            }
            $claimed++;

            $handle = @fopen($mine, 'rb');
            if ($handle === false) {
                continue; // Unreadable is not damaged: leave it.
            }

            // Read in two parts, so that the payload is in memory once.
            $header = json_decode((string) fgets($handle, 1024), true);
            $payload = (string) stream_get_contents($handle);
            fclose($handle);

            if (
                !is_array($header)
                || !self::validHeader($header['id'] ?? null, $header['w'] ?? null, $header['v'] ?? null, $header['t'] ?? null)
                || $payload === ''
                || ($header['s'] ?? null) !== strlen($payload)
            ) {
                @unlink($mine);
                $damaged++;
                continue;
            }

            $traces[] = ['key' => $mine, 'payload' => $payload] + $header;
        }

        return $claimed === 0 ? null : ['traces' => $traces, 'damaged' => $damaged];
    }

    /** Free again whatever is still claimed with this token. */
    public function release(string $token): void
    {
        foreach ($this->files() as $path => $file) {
            if ($file['token'] === $token) {
                @rename($path, $this->directory . '/' . $file['name']);
            }
        }
    }

    /** @param array<int, string> $keys */
    public function delete(array $keys): void
    {
        foreach ($keys as $key) {
            @unlink((string) $key);
        }
    }

    /** Delete unclaimed traces older than the given time, return how many. */
    public function expire(int $before): int
    {
        $expired = 0;
        foreach ($this->files() as $path => $file) {
            if ($file['until'] <= time() && $file['time'] < $before && @unlink($path)) {
                $expired++;
            }
        }

        // Left behind by a process that was killed while writing.
        foreach ($this->temporaryFiles() as $path) {
            if ((int) @filemtime($path) < time() - 3600) {
                @unlink($path);
            }
        }

        return $expired;
    }

    public function clear(): int
    {
        $cleared = 0;
        foreach (array_keys($this->files()) as $path) {
            $cleared += @unlink($path) ? 1 : 0;
        }
        foreach ($this->temporaryFiles() as $path) {
            @unlink($path);
        }

        return $cleared;
    }

    /**
     * @param array{id: string, w: int, v: string, t: string} $header
     */
    private function write(array $header, string $payload): void
    {
        $this->createDirectory();

        $line = json_encode($header + ['s' => strlen($payload)]) . "\n";
        $temporary = $this->directory . '/' . $header['id'] . '.tmp';
        $name = number_format(microtime(true), 6, '', '') . '-' . $header['id'] . '.trace';

        try {
            $handle = @fopen($temporary, 'xb');
            if ($handle === false) {
                throw new BufferException('Cannot write to the trace folder');
            }
            @chmod($temporary, 0600);
            // In two parts, so that the payload is not copied.
            $written = @fwrite($handle, $line) === strlen($line)
                && @fwrite($handle, $payload) === strlen($payload);
            $written = @fclose($handle) && $written;

            if (!$written || !@rename($temporary, $this->directory . '/' . $name)) {
                throw new BufferException('Cannot write to the trace folder');
            }
        } finally {
            // Still there only if something above failed.
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }
    }

    /**
     * The total size, added up at most every 10 seconds. There is no cache to
     * ask, so a file in the folder remembers it.
     */
    private function rememberedBytes(): int
    {
        $note = $this->directory . '/.bytes';
        clearstatcache(true, $note);
        if ((int) @filemtime($note) > time() - 10) {
            $remembered = @file_get_contents($note);
            if (is_string($remembered) && ctype_digit($remembered)) {
                return (int) $remembered;
            }
        }

        $bytes = $this->bytes();
        if (is_dir($this->directory)) {
            @file_put_contents($note, (string) $bytes);
        }

        return $bytes;
    }

    /** At most one line an hour, across requests. */
    private function logFull(): void
    {
        $note = $this->directory . '/.full';
        clearstatcache(true, $note);
        if ((int) @filemtime($note) > time() - 3600) {
            return;
        }
        if (is_dir($this->directory)) {
            @touch($note);
        }

        $this->sending->log('the trace buffer is full, new traces are dropped. Is perfbase-slim sync running?');
    }

    private function createDirectory(): void
    {
        if (is_dir($this->directory)) {
            return;
        }

        // Another request may create it at the same moment.
        if (!@mkdir($this->directory, 0700, true) && !is_dir($this->directory)) {
            throw new BufferException('Cannot create the trace folder');
        }

        @chmod($this->directory, 0700);
        @file_put_contents($this->directory . '/.gitignore', "*\n");
    }

    /**
     * Waiting traces, oldest first, keyed by path.
     *
     * @return array<string, array{name: string, time: int, until: int, token: string}>
     */
    private function files(): array
    {
        if (!is_dir($this->directory)) {
            return [];
        }

        $names = @scandir($this->directory);
        if ($names === false) {
            throw new BufferException('Cannot read the trace folder. Run perfbase-slim sync as the user of your app.');
        }

        $files = [];
        foreach ($names as $name) {
            if (preg_match(self::NAME, $name, $match) === 1) {
                $files[$this->directory . '/' . $name] = [
                    'name' => $match[1],
                    'time' => (int) substr($match[2], 0, -6),
                    'until' => (int) ($match[3] ?? 0),
                    'token' => $match[4] ?? '',
                ];
            }
        }

        return $files;
    }

    /** @return array<int, string> */
    private function temporaryFiles(): array
    {
        $paths = [];
        foreach (is_dir($this->directory) ? (@scandir($this->directory) ?: []) : [] as $name) {
            if (substr($name, -4) === '.tmp') {
                $paths[] = $this->directory . '/' . $name;
            }
        }

        return $paths;
    }

    /** What a trace adds to the body of a request, at most. */
    private static function bytesInRequest(int $payloadBytes): int
    {
        return $payloadBytes + self::FRAME_BYTES;
    }

    /**
     * Whether a stored header can go into a request. A request with a broken
     * one would be refused as a whole, again at every run.
     *
     * @param mixed $id
     * @param mixed $wireVersion
     * @param mixed $version
     * @param mixed $createdAt
     */
    private static function validHeader($id, $wireVersion, $version, $createdAt): bool
    {
        return is_string($id) && preg_match('/^[0-9a-f-]{36}$/D', $id) === 1
            && is_int($wireVersion) && $wireVersion > 0 && $wireVersion <= 65535
            && is_string($version) && preg_match('/^[\x20-\x7e]{1,64}$/D', $version) === 1
            && is_string($createdAt) && preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/D', $createdAt) === 1;
    }

    private static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr(ord($bytes[6]) & 0x0f | 0x40);
        $bytes[8] = chr(ord($bytes[8]) & 0x3f | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
