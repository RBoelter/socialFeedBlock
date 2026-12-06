<?php

declare(strict_types=1);

namespace APP\plugins\blocks\socialFeedBlock\classes;

use Illuminate\Contracts\Cache\Repository;

/**
 * Posts from a Mastodon server, through its public API: no account, no key.
 *
 * A server can switch that public access off; the answer is then 401 or 403
 * and shows up as FeedError::AuthRequired.
 */
final class MastodonProvider implements FeedProvider
{
    private const MAX_LIMIT = 40;

    /**
     * Replies and reposts are filtered out after the request for hashtag
     * timelines, so more posts than wanted are asked for.
     */
    private const OVERFETCH_FACTOR = 2;

    /**
     * An account's id is looked up once a day, not before every refresh: it
     * saves one of the two requests that a refresh of an account needs.
     */
    public const ACCOUNT_ID_LIFETIME_SECONDS = 86400;

    private const ACCOUNT_ID_KEY = 'socialFeedBlock:mastodonAccountId:';

    /**
     * Mastodon's ids are 64-bit numbers; a longer one would be cached for a
     * day and sent in every request.
     */
    public const MAX_ACCOUNT_ID_DIGITS = 20;

    /**
     * 64 KiB of HTML per post. A Mastodon post is limited to 500 characters by
     * default, a few thousand on some servers, so its HTML stays far below this.
     * Sanitising takes about 150 times the memory of the text: a hostile server
     * could otherwise send one post that takes more than PHP's memory_limit.
     */
    public const MAX_CONTENT_BYTES = 65536;

    public function __construct(
        private readonly ApiClient $api,
        private readonly HtmlSanitizer $sanitizer,
        private readonly Repository $cache
    ) {
    }

    public function fetch(FeedConfig $config): array
    {
        $base = "https://{$config->instance}/api/v1";
        $limit = min(self::MAX_LIMIT, $config->postCount * self::OVERFETCH_FACTOR);

        $statuses = $config->source === FeedConfig::SOURCE_HASHTAG
            ? $this->api->getJson($base . '/timelines/tag/' . rawurlencode($config->target), $this->hashtagQuery($config, $limit))
            : $this->accountStatuses($base, $config, $limit);

        return PostList::collect(
            $statuses,
            fn (mixed $status): ?Post => is_array($status) && $this->isWanted($status, $config) ? $this->toPost($status) : null,
            $config->postCount
        );
    }

    /**
     * Without "local", a hashtag timeline also lists posts from every other
     * server this one knows: anyone in the fediverse could put text and links
     * into the journal's sidebar.
     *
     * @return array<string, string|int>
     */
    private function hashtagQuery(FeedConfig $config, int $limit): array
    {
        return $config->localOnly ? ['limit' => $limit, 'local' => 'true'] : ['limit' => $limit];
    }

    /**
     * @throws FeedException
     *
     * @return array<mixed>
     */
    private function accountStatuses(string $base, FeedConfig $config, int $limit): array
    {
        $key = self::ACCOUNT_ID_KEY . sha1($config->instance . '/' . strtolower($config->target));

        $id = $this->accountId($base, $config, $key);

        try {
            return $this->api->getJson($base . '/accounts/' . $id . '/statuses', [
                'limit' => $limit,
                'exclude_replies' => $config->excludeReplies ? 'true' : 'false',
                'exclude_reblogs' => $config->excludeReposts ? 'true' : 'false',
            ]);
        } catch (FeedException $exception) {
            // The account may be gone or have a new id: look it up again next time
            if ($exception->getError() === FeedError::NotFound) {
                $this->cache->forget($key);
            }

            throw $exception;
        }
    }

    /**
     * The account's id from the cache, or looked up and cached.
     *
     * @throws FeedException
     */
    private function accountId(string $base, FeedConfig $config, string $key): string
    {
        $cachedId = $this->cache->get($key);
        if (self::isAccountId($cachedId)) {
            return $cachedId;
        }

        $id = $this->lookUpAccountId($base, $config);
        $this->cache->put($key, $id, self::ACCOUNT_ID_LIFETIME_SECONDS);

        return $id;
    }

    /** @phpstan-assert-if-true string $id */
    private static function isAccountId(mixed $id): bool
    {
        return is_string($id) && ctype_digit($id) && strlen($id) <= self::MAX_ACCOUNT_ID_DIGITS;
    }

    /** @throws FeedException */
    private function lookUpAccountId(string $base, FeedConfig $config): string
    {
        $account = $this->api->getJson($base . '/accounts/lookup', ['acct' => $config->target]);
        $id = Payload::string($account, 'id');

        if (!self::isAccountId($id)) {
            throw new FeedException(FeedError::InvalidResponse, "account lookup for {$config->target} returned no id");
        }

        return $id;
    }

    /**
     * @param array<mixed> $status
     */
    private function isWanted(array $status, FeedConfig $config): bool
    {
        if ($config->excludeReplies && Payload::get($status, 'in_reply_to_id') !== null) {
            return false;
        }

        return !($config->excludeReposts && is_array(Payload::get($status, 'reblog')));
    }

    /**
     * A repost (Mastodon: boost) shows the original post, credited to its own
     * author, and names the account that boosted it.
     *
     * @param array<mixed> $status
     */
    private function toPost(array $status): ?Post
    {
        $reblog = Payload::get($status, 'reblog');
        $original = is_array($reblog) ? $reblog : $status;

        $url = Payload::webUrl($original, 'url');
        $createdAt = Payload::date($original, 'created_at');
        $author = Payload::get($original, 'account');
        $content = Payload::string($original, 'content') ?? '';
        if ($url === null || $createdAt === null || !is_array($author)) {
            return null;
        }
        // Skipped before it is sanitised, see MAX_CONTENT_BYTES
        if (strlen($content) > self::MAX_CONTENT_BYTES) {
            return null;
        }

        $emojiCodes = $this->emojiCodes($original, $author);
        $contentWarning = trim($this->withoutEmojiCodes(Payload::string($original, 'spoiler_text') ?? '', $emojiCodes));
        // Marked sensitive without a warning text of its own: a general warning is shown instead
        $sensitive = $contentWarning === '' && Payload::get($original, 'sensitive') === true;

        return new Post(
            authorName: $this->displayName($author, $emojiCodes),
            authorHandle: $this->handle($author, $url),
            url: $url,
            createdAt: $createdAt,
            // Text behind a content warning or marked sensitive is not shown, only linked to
            html: $contentWarning === '' && !$sensitive
                ? $this->sanitizer->clean($this->withoutEmojiCodes($content, $emojiCodes))
                : '',
            contentWarning: $contentWarning === '' ? null : $contentWarning,
            repostedBy: is_array($reblog) ? $this->reposterName($status) : null,
            replyCount: Payload::count($original, 'replies_count'),
            repostCount: Payload::count($original, 'reblogs_count'),
            likeCount: Payload::count($original, 'favourites_count'),
            hasMedia: Payload::items($original, 'media_attachments') !== [],
            sensitive: $sensitive
        );
    }

    /**
     * @param array<mixed> $author
     * @param array<string, true> $emojiCodes
     */
    private function displayName(array $author, array $emojiCodes): string
    {
        $name = trim($this->withoutEmojiCodes(Payload::string($author, 'display_name') ?? '', $emojiCodes));

        return $name !== '' ? $name : (Payload::string($author, 'username') ?? '');
    }

    /**
     * Mastodon leaves the server off the handle of its own accounts; it is
     * added, taken from the address of the post.
     *
     * @param array<mixed> $author
     */
    private function handle(array $author, string $postUrl): string
    {
        $acct = Payload::string($author, 'acct') ?? Payload::string($author, 'username') ?? '';

        return str_contains($acct, '@') ? '@' . $acct : '@' . $acct . '@' . parse_url($postUrl, PHP_URL_HOST);
    }

    /** @param array<mixed> $status */
    private function reposterName(array $status): ?string
    {
        $account = Payload::get($status, 'account');
        if (!is_array($account)) {
            return null;
        }

        $name = $this->displayName($account, $this->emojiCodes($status, $account));

        return $name !== '' ? $name : null;
    }

    /**
     * Custom emoji arrive as :shortcode: in the text and would show as such.
     *
     * @param array<mixed> $status
     * @param array<mixed> $account
     *
     * @return array<string, true> every :shortcode: as a key
     */
    private function emojiCodes(array $status, array $account): array
    {
        $codes = [];
        foreach ([...Payload::items($status, 'emojis'), ...Payload::items($account, 'emojis')] as $emoji) {
            $code = Payload::string($emoji, 'shortcode');
            if ($code !== null && $code !== '') {
                $codes[':' . $code . ':'] = true;
            }
        }

        return $codes;
    }

    /**
     * One pass over the text, however many codes there are: a hostile server
     * could send thousands, and replacing them one by one took seconds.
     * Candidates may overlap, as a colon that closes one can open the next, as
     * in "10:30:code:"; one that overlaps a code just removed is skipped. They
     * are found one match at a time: a list of all of them, in a warning or
     * name as long as most of a response, took more memory than PHP allows by
     * default.
     *
     * @param array<string, true> $emojiCodes
     */
    private function withoutEmojiCodes(string $text, array $emojiCodes): string
    {
        if ($emojiCodes === []) {
            return $text;
        }

        $result = '';
        $position = 0;
        $searchFrom = 0;
        while (preg_match('/(?=(:[^:\s]+:))/', $text, $match, PREG_OFFSET_CAPTURE, $searchFrom)) {
            [$candidate, $offset] = $match[1];
            if ($offset >= $position && isset($emojiCodes[$candidate])) {
                $result .= substr($text, $position, $offset - $position);
                $position = $offset + strlen($candidate);
            }
            $searchFrom = $offset + 1;
        }

        return $result . substr($text, $position);
    }
}
