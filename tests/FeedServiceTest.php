<?php

declare(strict_types=1);

namespace APP\plugins\blocks\socialFeedBlock\tests;

use APP\plugins\blocks\socialFeedBlock\classes\FeedConfig;
use APP\plugins\blocks\socialFeedBlock\classes\FeedError;
use APP\plugins\blocks\socialFeedBlock\classes\FeedException;
use APP\plugins\blocks\socialFeedBlock\classes\FeedService;
use APP\plugins\blocks\socialFeedBlock\classes\Post;
use Closure;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\FileStore;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Cache\Store;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Carbon;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;
use TypeError;

final class FeedServiceTest extends TestCase
{
    private const START = '2026-09-19 12:00:00';

    private FakeProvider $provider;

    private Repository $cache;

    /** @var list<string> */
    private array $reported = [];

    private FeedService $service;

    protected function setUp(): void
    {
        Carbon::setTestNow(self::START);
        $this->useStore(new ArrayStore());
    }

    private function useStore(Store $store): void
    {
        $this->provider = new FakeProvider();
        $this->cache = new Repository($store);
        $this->reported = [];
        $this->service = new FeedService(
            ['mastodon' => $this->provider],
            $this->cache,
            function (string $message): void {
                $this->reported[] = $message;
            }
        );
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
    }

    private function config(string $target = 'examplejournal', int $cacheMinutes = 15): FeedConfig
    {
        return new FeedConfig('mastodon', 'account', $target, 'mastodon.example', 5, false, false, $cacheMinutes);
    }

    private function later(int $minutes): void
    {
        Carbon::setTestNow(Carbon::parse(self::START)->addMinutes($minutes));
    }

    /**
     * @param list<Post> $posts
     *
     * @return list<string>
     */
    private static function names(array $posts): array
    {
        return array_map(static fn (Post $post): string => $post->authorName, $posts);
    }

    #[Test]
    public function aFeedIsFetchedOnceAndThenServedFromTheCache(): void
    {
        $this->provider->answers = [[FakeProvider::post('first')]];

        self::assertSame(['first'], self::names($this->service->getPosts($this->config())));
        self::assertSame(['first'], self::names($this->service->getPosts($this->config())));

        self::assertSame(1, $this->provider->calls);
    }

    /** @return iterable<string, array{0: int}> */
    public static function cacheLifetimes(): iterable
    {
        yield 'the shortest allowed' => [5];
        yield 'the default' => [15];
        yield 'an hour' => [60];
        yield 'the longest allowed' => [1440];
    }

    #[Test]
    #[DataProvider('cacheLifetimes')]
    public function theCacheLivesForTheConfiguredTime(int $minutes): void
    {
        $this->provider->answers = [[FakeProvider::post('first')], [FakeProvider::post('second')]];
        $this->service->getPosts($this->config(cacheMinutes: $minutes));

        $this->later($minutes - 1);
        self::assertSame(['first'], self::names($this->service->getPosts($this->config(cacheMinutes: $minutes))));

        $this->later($minutes + 1);
        self::assertSame(['second'], self::names($this->service->getPosts($this->config(cacheMinutes: $minutes))));
        self::assertSame(2, $this->provider->calls);
    }

    #[Test]
    public function anEmptyFeedIsCachedToo(): void
    {
        $this->provider->answers = [[]];

        $this->service->getPosts($this->config());
        $this->service->getPosts($this->config());

        self::assertSame(1, $this->provider->calls);
    }

    #[Test]
    public function aChangedSettingNeverServesTheOldContent(): void
    {
        $this->provider->answers = [[FakeProvider::post('one')], [FakeProvider::post('other')]];

        $this->service->getPosts($this->config('examplejournal'));
        $posts = $this->service->getPosts($this->config('anotheraccount'));

        self::assertSame(['other'], self::names($posts));
    }

    #[Test]
    public function aFailureWithoutAnEarlierCopyGivesAnEmptyListAndIsReportedOnce(): void
    {
        $this->provider->answers = [new FeedException(FeedError::Unreachable, 'timed out')];

        self::assertSame([], $this->service->getPosts($this->config()));

        self::assertCount(1, $this->reported);
        self::assertStringContainsString('mastodon', $this->reported[0]);
        self::assertStringContainsString('unreachable: timed out', $this->reported[0]);
    }

    #[Test]
    public function afterAFailureNothingIsFetchedAgainForAWhile(): void
    {
        $this->provider->answers = [new FeedException(FeedError::Unreachable, 'timed out')];
        $this->service->getPosts($this->config());

        $this->later(4);
        self::assertSame([], $this->service->getPosts($this->config()));

        self::assertSame(1, $this->provider->calls, 'the provider must not be asked again within the back-off');
        self::assertCount(1, $this->reported, 'and the same failure is not logged again');
    }

    #[Test]
    public function afterTheBackOffTheFeedIsTriedAgain(): void
    {
        $this->provider->answers = [new FeedException(FeedError::Unreachable, 'timed out'), [FakeProvider::post('recovered')]];
        $this->service->getPosts($this->config());

        $this->later(6);

        self::assertSame(['recovered'], self::names($this->service->getPosts($this->config())));
        self::assertSame(2, $this->provider->calls);
    }

    #[Test]
    public function whenAFetchFailsTheLastGoodCopyIsShown(): void
    {
        $this->provider->answers = [[FakeProvider::post('good')], new FeedException(FeedError::ServerError, 'HTTP 503')];
        $this->service->getPosts($this->config(cacheMinutes: 15));

        $this->later(20); // the fresh copy has expired, the fetch now fails

        self::assertSame(['good'], self::names($this->service->getPosts($this->config(cacheMinutes: 15))));
        self::assertCount(1, $this->reported);
    }

    #[Test]
    public function theLastGoodCopyIsStillShownDuringTheBackOff(): void
    {
        $this->provider->answers = [[FakeProvider::post('good')], new FeedException(FeedError::ServerError, 'HTTP 503')];
        $this->service->getPosts($this->config(cacheMinutes: 15));
        $this->later(20);
        $this->service->getPosts($this->config(cacheMinutes: 15));

        $this->later(22);

        self::assertSame(['good'], self::names($this->service->getPosts($this->config(cacheMinutes: 15))));
        self::assertSame(2, $this->provider->calls);
    }

    #[Test]
    public function theLastGoodCopyExpiresAfterSevenDays(): void
    {
        $this->provider->answers = [[FakeProvider::post('good')], new FeedException(FeedError::ServerError, 'HTTP 503')];
        $this->service->getPosts($this->config());

        Carbon::setTestNow(Carbon::parse(self::START)->addSeconds(FeedService::STALE_LIFETIME_SECONDS + 60));

        self::assertSame([], $this->service->getPosts($this->config()));
    }

    #[Test]
    public function refreshFetchesAtOnceAndPrimesTheCache(): void
    {
        $this->provider->answers = [[FakeProvider::post('primed')]];

        $refreshed = $this->service->refresh($this->config());
        $served = $this->service->getPosts($this->config());

        self::assertSame(['primed'], self::names($refreshed));
        self::assertSame(['primed'], self::names($served));
        self::assertSame(1, $this->provider->calls);
    }

    #[Test]
    public function refreshIgnoresAFreshCacheEntry(): void
    {
        $this->provider->answers = [[FakeProvider::post('old')], [FakeProvider::post('new')]];
        $this->service->getPosts($this->config());

        $this->service->refresh($this->config());

        self::assertSame(['new'], self::names($this->service->getPosts($this->config())));
    }

    #[Test]
    public function refreshPassesTheFailureOnAndLeavesTheCacheAlone(): void
    {
        $this->provider->answers = [[FakeProvider::post('good')], new FeedException(FeedError::NotFound, 'HTTP 404')];
        $this->service->getPosts($this->config());

        try {
            $this->service->refresh($this->config());
            self::fail('a FeedException was expected');
        } catch (FeedException $exception) {
            self::assertSame(FeedError::NotFound, $exception->getError());
        }

        self::assertSame(['good'], self::names($this->service->getPosts($this->config())), 'the cached copy survives');
        self::assertSame([], $this->reported, 'refresh reports to its caller, not to the log');
    }

    #[Test]
    public function aSuccessfulRefreshEndsTheBackOff(): void
    {
        $this->provider->answers = [new FeedException(FeedError::Unreachable, 'timed out'), [FakeProvider::post('back')], [FakeProvider::post('unused')]];
        $this->service->getPosts($this->config());

        $this->service->refresh($this->config());

        self::assertFalse($this->cache->has($this->config()->cacheKey() . ':failed'));
        self::assertSame(['back'], self::names($this->service->getPosts($this->config())));
    }

    #[Test]
    public function aCacheEntryOfAnUnknownShapeIsTreatedAsMissing(): void
    {
        $this->cache->put($this->config()->cacheKey(), [['authorName' => 'old format']], 900);
        $this->provider->answers = [[FakeProvider::post('fresh')]];

        self::assertSame(['fresh'], self::names($this->service->getPosts($this->config())));
    }

    #[Test]
    public function aCacheEntryThatIsNotAListIsTreatedAsMissing(): void
    {
        $this->cache->put($this->config()->cacheKey(), 'garbage', 900);
        $this->provider->answers = [[FakeProvider::post('fresh')]];

        self::assertSame(['fresh'], self::names($this->service->getPosts($this->config())));
    }

    #[Test]
    public function aNetworkWithoutAProviderIsAProgrammingError(): void
    {
        $service = new FeedService([], $this->cache, static function (string $message): void {
        });

        $this->expectException(LogicException::class);

        $service->getPosts($this->config());
    }

    private function lockKey(): string
    {
        return $this->config()->cacheKey() . ':refreshing';
    }

    #[Test]
    public function whileOneRequestRefreshesTheOthersGetTheLastGoodCopyAtOnce(): void
    {
        $this->provider->answers = [[FakeProvider::post('good')], [FakeProvider::post('new')]];
        $this->service->getPosts($this->config());
        $this->later(20);

        $servedMeanwhile = null;
        $this->provider->whileFetching = function () use (&$servedMeanwhile): void {
            $this->provider->whileFetching = null;
            $servedMeanwhile = $this->service->getPosts($this->config());
        };

        self::assertSame(['new'], self::names($this->service->getPosts($this->config())));
        self::assertSame(['good'], self::names($servedMeanwhile));
        self::assertSame(2, $this->provider->calls, 'the request that arrived meanwhile must not fetch too');
    }

    #[Test]
    public function whileTheFirstFetchRunsTheOthersGetAnEmptyList(): void
    {
        $this->provider->answers = [[FakeProvider::post('first')]];

        $servedMeanwhile = null;
        $this->provider->whileFetching = function () use (&$servedMeanwhile): void {
            $this->provider->whileFetching = null;
            $servedMeanwhile = $this->service->getPosts($this->config());
        };

        self::assertSame(['first'], self::names($this->service->getPosts($this->config())));
        self::assertSame([], $servedMeanwhile);
        self::assertSame(1, $this->provider->calls);
    }

    #[Test]
    public function theLockIsReleasedAfterASuccessAndAfterAFailure(): void
    {
        $this->provider->answers = [[FakeProvider::post('good')], new FeedException(FeedError::ServerError, 'HTTP 503')];

        $this->service->getPosts($this->config());
        self::assertFalse($this->cache->has($this->lockKey()), 'after a success');

        $this->later(20);
        $this->service->getPosts($this->config());
        self::assertFalse($this->cache->has($this->lockKey()), 'after a failure');
    }

    /** @return iterable<string, array{0: Store}> */
    public static function stores(): iterable
    {
        yield 'a store whose add() checks the expiry' => [new ArrayStore()];
        yield 'a store whose add() ignores the expiry, like the opcache store' => [new OpcacheLikeStore()];
    }

    #[Test]
    #[DataProvider('stores')]
    public function aLockLeftBehindByACrashedRequestOnlyBlocksUntilItExpires(Store $store): void
    {
        $this->useStore($store);
        $this->provider->answers = [[FakeProvider::post('good')], [FakeProvider::post('new')]];
        $this->service->getPosts($this->config());
        $this->later(20);
        // a request that died while it held the lock
        $this->cache->put($this->lockKey(), true, FeedService::REFRESH_LOCK_SECONDS);

        self::assertSame(['good'], self::names($this->service->getPosts($this->config())));
        self::assertSame(1, $this->provider->calls, 'the lock is respected while it is valid');

        Carbon::setTestNow(Carbon::parse(self::START)->addMinutes(20)->addSeconds(FeedService::REFRESH_LOCK_SECONDS + 1));

        self::assertSame(['new'], self::names($this->service->getPosts($this->config())));
        self::assertSame(2, $this->provider->calls, 'an expired lock must not block the refresh');
    }

    /** @return array<string, array{Throwable}> */
    public static function unexpectedErrors(): array
    {
        return [
            'an exception' => [new RuntimeException('a bug in mapping')],
            'an error' => [new TypeError('a bug in mapping')],
        ];
    }

    #[Test]
    #[DataProvider('unexpectedErrors')]
    public function anUnexpectedErrorIsReportedBacksOffAndShowsTheLastGoodCopy(Throwable $error): void
    {
        $this->provider->answers = [[FakeProvider::post('good')], $error];
        $this->service->getPosts($this->config());
        $this->later(20);

        self::assertSame(['good'], self::names($this->service->getPosts($this->config())));
        self::assertCount(1, $this->reported);
        self::assertStringContainsString($error::class . ': a bug in mapping', $this->reported[0]);

        $this->later(22);
        $this->service->getPosts($this->config());
        self::assertSame(2, $this->provider->calls, 'the provider must not be asked again within the back-off');
        self::assertFalse($this->cache->has($this->lockKey()));
    }

    #[Test]
    public function anExpiredLockOnTheFileStoreIsTakenOverByOneRequestOnly(): void
    {
        $files = new class () extends Filesystem {
            public ?string $watchedPath = null;

            public ?Closure $afterReading = null;

            public function get($path, $lock = false)
            {
                $contents = parent::get($path, $lock);
                if ($path === $this->watchedPath && $this->afterReading !== null) {
                    $afterReading = $this->afterReading;
                    $this->afterReading = null;
                    $afterReading();
                }

                return $contents;
            }
        };
        $directory = sys_get_temp_dir() . '/socialFeedBlock-test-' . bin2hex(random_bytes(6));
        $store = new FileStore($files, $directory);
        $files->watchedPath = $store->path($this->lockKey());
        $this->useStore($store);

        try {
            // a request that died while it held the lock
            $this->cache->put($this->lockKey(), 'crashed', FeedService::REFRESH_LOCK_SECONDS);
            Carbon::setTestNow(Carbon::parse(self::START)->addSeconds(FeedService::REFRESH_LOCK_SECONDS + 1));
            $otherHasTheLock = false;
            $files->afterReading = function () use ($store, &$otherHasTheLock): void {
                // another request takes over the expired lock while this one looks at it
                $otherHasTheLock = $store->add($this->lockKey(), 'the other request', FeedService::REFRESH_LOCK_SECONDS);
            };
            $this->provider->answers = [[FakeProvider::post('new')]];

            $this->service->getPosts($this->config());

            self::assertFalse($otherHasTheLock && $this->provider->calls === 1, 'two requests must not both hold the lock');
        } finally {
            (new Filesystem())->deleteDirectory($directory);
        }
    }

    #[Test]
    public function aRefreshThatOutlivedItsLockLeavesTheNextLockAlone(): void
    {
        $this->provider->answers = [[FakeProvider::post('slow')]];
        $this->provider->whileFetching = function (): void {
            // the lock expires and another request takes it while this refresh still runs
            Carbon::setTestNow(Carbon::parse(self::START)->addSeconds(FeedService::REFRESH_LOCK_SECONDS + 1));
            self::assertNull($this->cache->get($this->lockKey()));
            $this->cache->put($this->lockKey(), 'the other request', FeedService::REFRESH_LOCK_SECONDS);
        };

        $this->service->getPosts($this->config());

        self::assertSame('the other request', $this->cache->get($this->lockKey()));
    }

    /** Runs what another request does at the moment this one is about to take the lock. */
    private function beforeTheLockIsTaken(Closure $otherRequest): void
    {
        $store = new class () extends ArrayStore {
            public ?Closure $beforeAdd = null;

            public function add(string $key, mixed $value, int $seconds): bool
            {
                if ($this->beforeAdd !== null) {
                    ($this->beforeAdd)();
                }

                return $this->get($key) === null && $this->put($key, $value, $seconds);
            }
        };
        $this->useStore($store);
        $store->beforeAdd = static function () use ($store, $otherRequest): void {
            $store->beforeAdd = null;
            $otherRequest();
        };
    }

    /** @param list<list<Post>|Throwable> $answers */
    private function otherRequest(array $answers): FeedService
    {
        $provider = new FakeProvider();
        $provider->answers = $answers;

        return new FeedService(['mastodon' => $provider], $this->cache, static function (string $message): void {
        });
    }

    #[Test]
    public function aRefreshThatFinishedJustBeforeTheLockWasTakenIsNotRepeated(): void
    {
        $this->beforeTheLockIsTaken(function (): void {
            $this->otherRequest([[FakeProvider::post('from the other request')]])->refresh($this->config());
        });

        self::assertSame(['from the other request'], self::names($this->service->getPosts($this->config())));
        self::assertSame(0, $this->provider->calls, 'the posts the other request just stored are used');
        self::assertFalse($this->cache->has($this->lockKey()));
    }

    #[Test]
    public function aRefreshThatFailedJustBeforeTheLockWasTakenIsNotRepeated(): void
    {
        $this->beforeTheLockIsTaken(function (): void {
            $this->otherRequest([new FeedException(FeedError::Unreachable, 'timed out')])->getPosts($this->config());
        });
        // the last good copy of an earlier refresh, whose fresh copy has expired
        $this->cache->put($this->config()->cacheKey() . ':stale', [FakeProvider::post('good')->toArray()], 3600);

        self::assertSame(['good'], self::names($this->service->getPosts($this->config())));
        self::assertSame(0, $this->provider->calls, 'the back-off the other request just started is respected');
        self::assertFalse($this->cache->has($this->lockKey()));
    }
}
