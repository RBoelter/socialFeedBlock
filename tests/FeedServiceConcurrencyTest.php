<?php

declare(strict_types=1);

namespace APP\plugins\blocks\socialFeedBlock\tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Several page views at the same moment, as separate processes sharing the
 * file cache that OJS 3.5 uses by default.
 */
final class FeedServiceConcurrencyTest extends TestCase
{
    private const READERS = 6;

    /**
     * A page view that does not fetch returns at once. One second leaves room
     * for a slow machine and is still far below the three seconds the fetch
     * takes, which every reader has to start within.
     */
    private const MAX_WAIT_SECONDS = 1.0;

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/socialFeedBlock-test-' . bin2hex(random_bytes(6));
        mkdir($this->directory . '/cache', 0700, true);
    }

    protected function tearDown(): void
    {
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->directory, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->directory);
    }

    #[Test]
    public function onlyOnePageViewFetchesAndTheOthersDoNotWait(): void
    {
        $processes = [];
        $outputs = [];
        try {
            for ($i = 0; $i < self::READERS; $i++) {
                $command = [PHP_BINARY, __DIR__ . '/support/concurrent-reader.php', $this->directory, (string) $i];
                $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
                self::assertIsResource($process, "reader {$i} could not be started");
                $processes[] = $process;
                $outputs[] = $pipes;
            }

            // All readers start at the same moment, however long each took to boot
            $deadline = microtime(true) + 30;
            while (count(glob($this->directory . '/ready-*') ?: []) < self::READERS && microtime(true) < $deadline) {
                usleep(1000);
            }
        } finally {
            // Also when starting failed: every reader that runs is let go and waited
            // for before anything is asserted, so none outlives the test
            touch($this->directory . '/go');
            $reports = [];
            foreach ($processes as $i => $process) {
                $reports[] = [stream_get_contents($outputs[$i][1]), stream_get_contents($outputs[$i][2])];
                fclose($outputs[$i][1]);
                fclose($outputs[$i][2]);
                proc_close($process);
            }
        }

        $results = [];
        foreach ($reports as $i => [$output, $errors]) {
            $result = json_decode((string) $output, true);
            self::assertIsArray($result, "reader {$i} failed: {$output} {$errors}");
            $results[] = $result;
        }

        self::assertSame(1, strlen((string) file_get_contents($this->directory . '/calls')), 'the provider must be asked exactly once');

        $fetching = array_filter($results, static fn (array $result): bool => $result['posts'] === 1);
        self::assertCount(1, $fetching, 'only the page view that fetched has posts; there is no earlier copy for the others');
        foreach (array_diff_key($results, $fetching) as $result) {
            self::assertLessThan(self::MAX_WAIT_SECONDS, $result['seconds'], 'a page view that does not fetch must not wait for the one that does');
        }
    }
}
