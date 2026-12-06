<?php

declare(strict_types=1);

namespace APP\plugins\blocks\socialFeedBlock\tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Several page views at the same moment, as separate processes sharing the
 * file cache that OJS 3.5 uses by default.
 */
final class FeedServiceConcurrencyTest extends TestCase
{
    private const READERS = 6;

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/socialFeedBlock-test-' . bin2hex(random_bytes(6));
        mkdir($this->directory . '/cache', 0700, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->directory));
    }

    #[Test]
    public function onlyOnePageViewFetchesAndTheOthersDoNotWait(): void
    {
        $counter = $this->directory . '/calls';
        $startAt = (string) (microtime(true) + 1.5);

        $processes = [];
        $outputs = [];
        for ($i = 0; $i < self::READERS; $i++) {
            $command = [PHP_BINARY, __DIR__ . '/support/concurrent-reader.php', $this->directory . '/cache', $counter, $startAt];
            $processes[] = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            $outputs[] = $pipes;
        }

        $results = [];
        foreach ($processes as $i => $process) {
            $output = stream_get_contents($outputs[$i][1]);
            $errors = stream_get_contents($outputs[$i][2]);
            proc_close($process);
            $result = json_decode((string) $output, true);
            self::assertIsArray($result, "reader {$i} failed: {$output} {$errors}");
            $results[] = $result;
        }

        self::assertSame(1, strlen((string) file_get_contents($counter)), 'the provider must be asked exactly once');

        $fetching = array_filter($results, static fn (array $result): bool => $result['posts'] === 1);
        self::assertCount(1, $fetching, 'only the page view that fetched has posts; there is no earlier copy for the others');
        foreach (array_diff_key($results, $fetching) as $result) {
            self::assertLessThan(0.5, $result['seconds'], 'a page view that does not fetch must not wait for the one that does');
        }
    }
}
