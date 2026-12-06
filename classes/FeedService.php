<?php

declare(strict_types=1);

namespace APP\plugins\blocks\socialFeedBlock\classes;

use Closure;
use Illuminate\Contracts\Cache\Repository;
use InvalidArgumentException;
use LogicException;
use Throwable;
use TypeError;

/**
 * Gets the posts for a configuration, and makes sure that a slow or failing
 * social network never breaks a journal page and delays at most the one page
 * view that refreshes the feed.
 *
 * - A fetched feed is cached for the configured time.
 * - A second copy is kept much longer. While the feed is being fetched again,
 *   or when a fetch fails, that copy is shown instead of nothing.
 * - Only one request at a time fetches a feed. It waits for the network, at
 *   most for the time limits of its requests; every other page view gets the
 *   kept copy at once.
 * - After a failure nothing is fetched for a few minutes, so page views do
 *   not run into the same timeout again and again.
 */
final class FeedService
{
    public const STALE_LIFETIME_SECONDS = 604800;
    public const FAILURE_BACKOFF_SECONDS = 300;

    /**
     * How long one request may refresh a feed before another one may start:
     * longer than the slowest refresh, two requests in a row (Mastodon's
     * account lookup and its posts) that both run into the time limits. With
     * cURL a request ends after ApiClient::TIMEOUT_SECONDS, so a refresh
     * really takes at most ten seconds; the rest is a margin.
     */
    public const REFRESH_LOCK_SECONDS = 2 * (ApiClient::CONNECT_TIMEOUT_SECONDS + ApiClient::TIMEOUT_SECONDS);

    private const STALE_SUFFIX = ':stale';
    private const FAILED_SUFFIX = ':failed';
    private const LOCK_SUFFIX = ':refreshing';

    /**
     * @param array<string, FeedProvider> $providers by network name
     * @param Closure(string): void $report receives a message for the server log
     */
    public function __construct(
        private readonly array $providers,
        private readonly Repository $cache,
        private readonly Closure $report
    ) {
    }

    /**
     * The posts to show. Whatever goes wrong while fetching, the result is
     * the last good copy or an empty list.
     *
     * @throws LogicException when the network has no provider, a programming error
     *
     * @return list<Post>
     */
    public function getPosts(FeedConfig $config): array
    {
        // A missing provider is a programming error: fail before the cache or the lock is touched
        $this->provider($config);
        $key = $config->cacheKey();
        $lockKey = $key . self::LOCK_SUFFIX;

        $fresh = $this->read($key);
        if ($fresh !== null) {
            return $fresh;
        }

        $token = $this->backingOff($key) ? null : $this->lock($lockKey);
        if ($token === null) {
            return $this->stale($key);
        }

        try {
            // Another request may have finished its refresh, or failed, between the first read and the lock
            $fresh = $this->read($key);
            if ($fresh !== null) {
                return $fresh;
            }
            if ($this->backingOff($key)) {
                return $this->stale($key);
            }

            return $this->refresh($config);
        } catch (Throwable $exception) {
            // Whatever went wrong, from the network or from unexpected data, the page gets
            // the last good copy and the network is left alone for a while
            $reason = $exception instanceof FeedException ? $exception->getMessage() : $exception::class . ': ' . $exception->getMessage();
            ($this->report)("socialFeedBlock: {$config->network} feed failed - {$reason}");
            $this->cache->put($key . self::FAILED_SUFFIX, true, self::FAILURE_BACKOFF_SECONDS);

            return $this->stale($key);
        } finally {
            $this->unlock($lockKey, $token);
        }
    }

    /**
     * Fetches the feed now, whatever the cache holds, and caches the result.
     *
     * @throws FeedException when the feed cannot be fetched
     * @throws LogicException when the network has no provider, a programming error
     *
     * @return list<Post>
     */
    public function refresh(FeedConfig $config): array
    {
        $posts = $this->provider($config)->fetch($config);

        $key = $config->cacheKey();
        $data = array_map(static fn (Post $post): array => $post->toArray(), $posts);
        $this->cache->put($key, $data, $config->cacheMinutes * 60);
        $this->cache->put($key . self::STALE_SUFFIX, $data, self::STALE_LIFETIME_SECONDS);
        $this->cache->forget($key . self::FAILED_SUFFIX);

        return $posts;
    }

    /** Whether a failed refresh of the feed leaves the network alone for the moment. */
    private function backingOff(string $key): bool
    {
        return $this->cache->has($key . self::FAILED_SUFFIX);
    }

    /** @return list<Post> the last good copy, empty when there is none */
    private function stale(string $key): array
    {
        return $this->read($key . self::STALE_SUFFIX) ?? [];
    }

    /** @throws LogicException when the network has no provider, a programming error */
    private function provider(FeedConfig $config): FeedProvider
    {
        return $this->providers[$config->network]
            ?? throw new LogicException("No provider for the network '{$config->network}'");
    }

    /**
     * Takes the refresh lock of a feed.
     *
     * - add() of the file store, OJS 3.5's default, is atomic and takes over
     *   an expired lock itself. It comes first: the file store's get() deletes
     *   an expired entry without a lock, which could delete the lock another
     *   request has just taken.
     * - A refresh that dies before it lets go (fatal error, killed worker)
     *   leaves the lock behind until it expires. The opcache store's add()
     *   still refuses an expired entry until get() has read and removed it, so
     *   a refused lock is read before the second try.
     * - The opcache store checks and writes in two steps, so there two requests
     *   can, rarely, both get the lock. Both then fetch, and the copy written
     *   last is kept.
     *
     * @return ?string a token that identifies this holder, null when the lock is taken
     */
    private function lock(string $lockKey): ?string
    {
        $token = bin2hex(random_bytes(8));
        if ($this->cache->add($lockKey, $token, self::REFRESH_LOCK_SECONDS)) {
            return $token;
        }
        if ($this->cache->get($lockKey) !== null) {
            return null;
        }

        return $this->cache->add($lockKey, $token, self::REFRESH_LOCK_SECONDS) ? $token : null;
    }

    /** A refresh that outlived its lock must not release the lock another request has taken since. */
    private function unlock(string $lockKey, string $token): void
    {
        if ($this->cache->get($lockKey) === $token) {
            $this->cache->forget($lockKey);
        }
    }

    /**
     * @return ?list<Post> null when there is no entry, or one that this version of
     *                     the plugin cannot read
     */
    private function read(string $key): ?array
    {
        $data = $this->cache->get($key);
        if (!is_array($data)) {
            return null;
        }

        try {
            return array_values(array_map(Post::fromArray(...), $data));
        } catch (InvalidArgumentException | TypeError) {
            return null;
        }
    }
}
