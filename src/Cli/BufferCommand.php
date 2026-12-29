<?php

namespace Perfbase\Slim\Cli;

use Perfbase\Slim\Buffer\BufferException;
use Perfbase\Slim\Buffer\Sender;
use Perfbase\Slim\Buffer\Sending;
use Perfbase\Slim\Buffer\Uploader;
use Perfbase\Slim\Support\PerfbaseConfig;
use Perfbase\Slim\Support\TraceText;
use Throwable;

/**
 * `vendor/bin/perfbase-slim sync|clear|show`. It is never profiled: a profiled
 * sync would make a new trace at every run.
 */
class BufferCommand
{
    private const USAGE = <<<'TEXT'
Usage:
  perfbase-slim sync  --config=FILE [--dry-run]   Send the buffered traces
  perfbase-slim clear --config=FILE [--force]     Delete them unsent
  perfbase-slim show  --config=FILE               Print the newest one, send nothing

FILE is a PHP file that returns the array you give the middleware. Without
--config, the environment variable PERFBASE_CONFIG names it.
TEXT;

    /** @var resource */
    private $input;

    /** @var resource */
    private $output;

    private ?Uploader $uploader;

    private ?string $apiUrl;

    /**
     * @param resource $input
     * @param resource $output
     * @param string|null $apiUrl Set by tests only: the SDK's config takes https alone
     */
    public function __construct($input, $output, ?Uploader $uploader = null, ?string $apiUrl = null)
    {
        $this->input = $input;
        $this->output = $output;
        $this->uploader = $uploader;
        $this->apiUrl = $apiUrl;
    }

    /**
     * @param array<int, string> $arguments Without the name of the script
     * @return int The exit code
     */
    public function run(array $arguments): int
    {
        $command = '';
        $file = (string) getenv('PERFBASE_CONFIG');
        $flags = [];
        foreach ($arguments as $argument) {
            if (strpos($argument, '--config=') === 0) {
                $file = substr($argument, 9);
            } elseif (strpos($argument, '--') === 0) {
                $flags[] = $argument;
            } else {
                $command = $command === '' ? $argument : '?';
            }
        }

        $allowed = ['sync' => ['--dry-run'], 'clear' => ['--force'], 'show' => []];
        if (!isset($allowed[$command]) || array_diff($flags, $allowed[$command]) !== [] || $file === '') {
            $this->write(self::USAGE);

            return 1;
        }

        if ($command === 'show' && !function_exists('perfbase_decode')) {
            $this->write('The installed Perfbase extension cannot print traces. Update it, then try again.');

            return 1;
        }

        try {
            $sending = $this->sending($file);
            if ($sending === null) {
                return 1;
            }

            if ($command === 'show') {
                return $this->show($sending);
            }

            return $command === 'sync'
                ? $this->sync($sending, in_array('--dry-run', $flags, true))
                : $this->clear($sending, in_array('--force', $flags, true));
        } catch (Throwable $e) {
            // What cron prints may go nowhere, so the advice goes to the log too.
            if ($e instanceof BufferException && isset($sending)) {
                $sending->log($e->getMessage());
            }
            $this->write('Perfbase: ' . $e->getMessage());

            return 1;
        }
    }

    private function sending(string $file): ?Sending
    {
        if (!is_file($file)) {
            $this->write('Perfbase: there is no config file ' . $file);

            return null;
        }

        $config = require $file;
        if (!is_array($config)) {
            $this->write('Perfbase: the config file must return an array.');

            return null;
        }

        return new Sending(PerfbaseConfig::from($config));
    }

    private function sync(Sending $sending, bool $dryRun): int
    {
        $buffer = $sending->buffer();
        if ($buffer === null) {
            return $this->nothingBuffered($sending);
        }

        if ($dryRun) {
            $this->write(sprintf('%d traces waiting (%d bytes).', $buffer->count(), $buffer->bytes()));

            return 0;
        }

        $sender = new Sender($sending, $this->uploader, $this->apiUrl);
        if (!$sender->run($buffer)) {
            $this->write('Perfbase: ' . $sender->error());

            return 1;
        }

        $this->write(sprintf('Sent %d traces.', $sender->sent()));

        return 0;
    }

    private function clear(Sending $sending, bool $force): int
    {
        $buffer = $sending->buffer();
        if ($buffer === null) {
            return $this->nothingBuffered($sending);
        }

        $waiting = $buffer->count();
        if ($waiting > 0 && !$force) {
            fwrite($this->output, sprintf('Delete %d waiting traces unsent? [y/N] ', $waiting));
            // Without a person to ask, fgets() gives nothing: keep them.
            $answer = strtolower(trim((string) fgets($this->input)));
            $force = $answer === 'y' || $answer === 'yes';
        }

        if ($waiting === 0 || !$force) {
            $this->write('Nothing was deleted.');

            return 0;
        }

        $this->write(sprintf('Deleted %d traces.', $buffer->clear()));
        $buffer->renewRememberedBytes();

        return 0;
    }

    private function show(Sending $sending): int
    {
        $buffer = $sending->buffer();
        if ($buffer === null) {
            if ($sending->mode() !== Sending::SYNC) {
                return $this->nothingBuffered($sending);
            }
            $this->write(
                'Traces are sent at once, so none is waiting. To keep them, set sending.mode to "file"'
                . ' and sending.file.path.'
            );

            return 1;
        }

        $payload = $buffer->newest();
        if ($payload === null) {
            $this->write('No trace is waiting.');

            return 0;
        }

        $trace = perfbase_decode($payload);
        if ($trace === false) {
            $this->write('The trace is damaged.');

            return 1;
        }

        foreach (TraceText::lines($trace) as $line) {
            $this->write($line);
        }

        return 0;
    }

    private function nothingBuffered(Sending $sending): int
    {
        // A mode that cannot be used must not look like success to cron.
        if ($sending->mode() !== Sending::SYNC) {
            $this->write('Perfbase: the sending mode cannot be used, the log says why.');

            return 1;
        }

        $this->write('Traces are sent at once (sending mode "sync"), nothing is buffered.');

        return 0;
    }

    private function write(string $line): void
    {
        fwrite($this->output, $line . "\n");
    }
}
