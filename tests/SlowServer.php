<?php

declare(strict_types=1);

namespace APP\plugins\blocks\socialFeedBlock\tests;

use RuntimeException;

/**
 * Runs tests/support/slow-server.php as a child process: a real HTTP server on
 * 127.0.0.1 that answers slowly or without end, so a test can measure how long
 * a request really takes instead of checking which options it was given.
 */
final class SlowServer
{
    /** @var resource */
    private $process;

    /** @var array<int, resource> */
    private array $pipes;

    private int $port;

    public function __construct(string $mode)
    {
        $command = [PHP_BINARY, __DIR__ . '/support/slow-server.php', $mode];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if ($process === false) {
            throw new RuntimeException('cannot start the test server');
        }
        $this->process = $process;
        $this->pipes = $pipes;

        $port = trim((string) fgets($pipes[1]));
        if (!ctype_digit($port)) {
            $error = stream_get_contents($pipes[2]);
            $this->stop();
            throw new RuntimeException("the test server did not start: {$error}");
        }
        $this->port = (int) $port;
    }

    public function url(string $path = '/'): string
    {
        return "http://127.0.0.1:{$this->port}{$path}";
    }

    public function stop(): void
    {
        foreach ($this->pipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }
        if (is_resource($this->process)) {
            proc_terminate($this->process, 9);
            proc_close($this->process);
        }
    }
}
