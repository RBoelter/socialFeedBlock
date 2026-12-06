<?php

/**
 * One page view in FeedServiceConcurrencyTest, run as its own process. Once
 * it is ready it creates <directory>/ready-<n> and waits for <directory>/go,
 * then asks a FeedService for the posts. The service shares a file cache with
 * the other processes; its provider takes two seconds and notes every call in
 * <directory>/calls.
 *
 * Arguments: <directory> <n>
 * Prints: {"posts": <number of posts>, "seconds": <time getPosts took>}
 */

declare(strict_types=1);

use APP\plugins\blocks\socialFeedBlock\classes\FeedConfig;
use APP\plugins\blocks\socialFeedBlock\classes\FeedProvider;
use APP\plugins\blocks\socialFeedBlock\classes\FeedService;
use APP\plugins\blocks\socialFeedBlock\tests\FakeProvider;
use Illuminate\Cache\FileStore;
use Illuminate\Cache\Repository;
use Illuminate\Filesystem\Filesystem;

require dirname(__DIR__) . '/bootstrap.php';

[, $directory, $number] = $argv;

$provider = new class ($directory . '/calls') implements FeedProvider {
    public function __construct(private string $counterFile)
    {
    }

    public function fetch(FeedConfig $config): array
    {
        file_put_contents($this->counterFile, 'x', FILE_APPEND | LOCK_EX);
        sleep(2);

        return [FakeProvider::post('fetched')];
    }
};

$service = new FeedService(
    ['mastodon' => $provider],
    new Repository(new FileStore(new Filesystem(), $directory . '/cache')),
    static function (string $message): void {
    }
);
$config = new FeedConfig('mastodon', 'account', 'examplejournal', 'mastodon.example', 5, false, false, 15);

touch($directory . '/ready-' . $number);
while (!file_exists($directory . '/go')) {
    usleep(1000);
    clearstatcache();
}
$start = microtime(true);
$posts = $service->getPosts($config);

echo json_encode(['posts' => count($posts), 'seconds' => microtime(true) - $start]);
