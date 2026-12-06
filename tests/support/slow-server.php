<?php

/**
 * A deliberately misbehaving HTTP server for the ApiClient tests, started as a
 * child process by SlowServer. It listens on a free port of 127.0.0.1, prints
 * that port, and answers every connection the way the first argument names:
 *
 * - trickle-body:    the headers at once, then one byte of the body every
 *                    half second for 30 seconds
 * - trickle-headers: the status line, then one byte of a header every half
 *                    second for 30 seconds
 * - endless-body:    the headers, then body bytes as fast as possible, forever
 *
 * With "-sized" before "-body", the headers announce a Content-Length: 1000
 * bytes for the trickling body, 1 GiB for the endless one. Older Guzzle
 * versions copy a body of announced length differently from one without.
 */

declare(strict_types=1);

$mode = $argv[1] ?? '';
$server = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
if ($server === false) {
    fwrite(STDERR, "cannot listen: {$errorMessage}\n");
    exit(1);
}

echo parse_url('tcp://' . stream_socket_get_name($server, false), PHP_URL_PORT), "\n";
flush();

/**
 * Sends one byte every half second for $seconds.
 *
 * @param resource $connection
 *
 * @return bool false once the client has gone
 */
function trickle($connection, string $byte, float $seconds): bool
{
    $end = microtime(true) + $seconds;
    while (microtime(true) < $end) {
        if (@fwrite($connection, $byte) === false || feof($connection)) {
            return false;
        }
        usleep(500000);
    }

    return true;
}

while ($connection = @stream_socket_accept($server, 60)) {
    // The request head is read and ignored
    while (($line = fgets($connection)) !== false && rtrim($line) !== '') {
    }

    switch ($mode) {
        case 'trickle-body':
        case 'trickle-sized-body':
            $length = $mode === 'trickle-sized-body' ? "Content-Length: 1000\r\n" : '';
            fwrite($connection, "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\n{$length}Connection: close\r\n\r\n[");
            if (trickle($connection, ' ', 30)) {
                fwrite($connection, ']');
            }
            break;
        case 'trickle-headers':
            fwrite($connection, "HTTP/1.1 200 OK\r\nX-Slow: ");
            if (trickle($connection, 'a', 30)) {
                fwrite($connection, "\r\nContent-Type: application/json\r\nConnection: close\r\n\r\n[]");
            }
            break;
        case 'endless-body':
        case 'endless-sized-body':
            $length = $mode === 'endless-sized-body' ? "Content-Length: 1073741824\r\n" : '';
            fwrite($connection, "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\n{$length}Connection: close\r\n\r\n[");
            $chunk = str_repeat(' ', 65536);
            while (@fwrite($connection, $chunk) !== false && !feof($connection)) {
            }
            break;
    }

    fclose($connection);
}
