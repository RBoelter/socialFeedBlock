<?php

declare(strict_types=1);

namespace APP\plugins\blocks\socialFeedBlock\classes;

use DateTimeImmutable;

/**
 * Posts from Bluesky, through the public AppView API: no account, no key.
 *
 * That API serves the posts of an account and of a custom feed. It refuses
 * searches (HTTP 403 without login), which is why hashtags are a Mastodon-only
 * source.
 */
final class BlueskyProvider implements FeedProvider
{
    private const API = 'https://public.api.bsky.app/xrpc/';
    private const WEB = 'https://bsky.app';
    private const MAX_LIMIT = 100;

    /** Reposts are filtered out after the request, so more posts than wanted are asked for. */
    private const OVERFETCH_FACTOR = 3;

    private const REPOST_REASON = 'app.bsky.feed.defs#reasonRepost';
    private const UNRESOLVED_HANDLE = 'handle.invalid';
    private const POST_URI_PATTERN = '#^at://[^/]+/app\.bsky\.feed\.post/([A-Za-z0-9._~:-]+)$#';
    private const MEDIA_EMBEDS = [
        'app.bsky.embed.images#view',
        'app.bsky.embed.video#view',
        'app.bsky.embed.recordWithMedia#view',
    ];

    /**
     * Content labelled like this is not shown: content that moderation hid,
     * adult or graphic material, and accounts that asked not to be shown to
     * visitors who are not logged in. The values are those of the lexicon
     * com.atproto.label.defs#labelValue; "gore" is an older one.
     */
    private const HIDDEN_LABELS = ['!hide', '!no-unauthenticated', 'porn', 'sexual', 'nudity', 'graphic-media', 'gore'];

    /** Content labelled like this is shown behind a general warning, without its text. */
    private const WARNING_LABELS = ['!warn'];

    public function __construct(
        private readonly ApiClient $api,
        private readonly BlueskyRichText $richText
    ) {
    }

    public function fetch(FeedConfig $config): array
    {
        $limit = min(self::MAX_LIMIT, $config->postCount * self::OVERFETCH_FACTOR);

        $answer = $config->source === FeedConfig::SOURCE_FEED
            ? $this->api->getJson(self::API . 'app.bsky.feed.getFeed', ['feed' => $config->target, 'limit' => $limit])
            : $this->api->getJson(self::API . 'app.bsky.feed.getAuthorFeed', [
                'actor' => $config->target,
                'limit' => $limit,
                'filter' => $config->excludeReplies ? 'posts_no_replies' : 'posts_with_replies',
            ]);

        return PostList::collect(
            Payload::items($answer, 'feed'),
            fn (mixed $item): ?Post => is_array($item) && $this->isWanted($item, $config) ? $this->toPost($item) : null,
            $config->postCount
        );
    }

    /** @param array<mixed> $item */
    private function isWanted(array $item, FeedConfig $config): bool
    {
        if ($config->excludeReplies && Payload::get($item, 'reply') !== null) {
            return false;
        }

        return !($config->excludeReposts && $this->isRepost($item));
    }

    /** @param array<mixed> $item */
    private function isRepost(array $item): bool
    {
        return Payload::string($item, 'reason', '$type') === self::REPOST_REASON;
    }

    /** @param array<mixed> $item */
    private function toPost(array $item): ?Post
    {
        $post = Payload::get($item, 'post');
        $author = Payload::get($post, 'author');
        if (!is_array($post) || !is_array($author)) {
            return null;
        }
        $labels = $this->labels($post);
        if (array_intersect($labels, self::HIDDEN_LABELS) !== []) {
            return null;
        }
        $warned = array_intersect($labels, self::WARNING_LABELS) !== [];

        $account = $this->accountName($author);
        $createdAt = Payload::date($post, 'record', 'createdAt') ?? Payload::date($post, 'indexedAt');
        preg_match(self::POST_URI_PATTERN, Payload::string($post, 'uri') ?? '', $uri);
        if ($account === null || $createdAt === null || !isset($uri[1])) {
            return null;
        }

        return new Post(
            authorName: $this->displayName($author, $account),
            authorHandle: '@' . $account,
            url: self::WEB . '/profile/' . rawurlencode($account) . '/post/' . rawurlencode($uri[1]),
            createdAt: $createdAt,
            html: $warned ? '' : $this->richText->toHtml(Payload::string($post, 'record', 'text') ?? '', Payload::items($post, 'record', 'facets')),
            repostedBy: $this->isRepost($item) ? $this->reposterName($item) : null,
            replyCount: Payload::count($post, 'replyCount'),
            repostCount: Payload::count($post, 'repostCount'),
            likeCount: Payload::count($post, 'likeCount'),
            hasMedia: in_array(Payload::string($post, 'embed', '$type'), self::MEDIA_EMBEDS, true),
            sensitive: $warned
        );
    }

    /**
     * The labels in effect on a post and on its author. A negation label
     * cancels the label of the same value that the same labeller put on the
     * same subject, unless that label was put on again later than every
     * negation of it. A negation without a time always wins, and so does any
     * negation of a label that has no time. A negation that does not name its
     * labeller and its subject cancels nothing.
     *
     * @param array<mixed> $post
     *
     * @return list<string>
     */
    private function labels(array $post): array
    {
        $applied = [];
        $negated = [];
        $negatedWithoutTime = [];
        foreach ([...Payload::items($post, 'labels'), ...Payload::items($post, 'author', 'labels')] as $label) {
            $value = Payload::string($label, 'val');
            if ($value === null) {
                continue;
            }
            $source = Payload::string($label, 'src') ?? '';
            $subject = Payload::string($label, 'uri') ?? '';
            $key = implode("\n", [$source, $subject, $value]);
            $createdAt = Payload::date($label, 'cts');
            if (Payload::get($label, 'neg') === true) {
                if ($source === '' || $subject === '') {
                    continue;
                }
                $negated[$key] = self::later($negated[$key] ?? null, $createdAt);
                if ($createdAt === null) {
                    $negatedWithoutTime[$key] = true;
                }
            } else {
                $applied[$key] = [$value, self::later($applied[$key][1] ?? null, $createdAt)];
            }
        }

        $inEffect = array_filter(
            $applied,
            static fn (array $label, string $key): bool => !array_key_exists($key, $negated)
                || (!isset($negatedWithoutTime[$key]) && $label[1] !== null && $label[1] > $negated[$key]),
            ARRAY_FILTER_USE_BOTH
        );

        return array_values(array_column($inEffect, 0));
    }

    private static function later(?DateTimeImmutable $one, ?DateTimeImmutable $other): ?DateTimeImmutable
    {
        return $one === null || ($other !== null && $other > $one) ? $other : $one;
    }

    /**
     * The handle, or the DID for an account whose handle no longer resolves.
     *
     * @param array<mixed> $author
     */
    private function accountName(array $author): ?string
    {
        $handle = Payload::string($author, 'handle');
        if ($handle !== null && $handle !== '' && $handle !== self::UNRESOLVED_HANDLE) {
            return $handle;
        }

        $did = Payload::string($author, 'did');

        return $did !== null && $did !== '' ? $did : null;
    }

    /** @param array<mixed> $author */
    private function displayName(array $author, string $account): string
    {
        $name = trim(Payload::string($author, 'displayName') ?? '');

        return $name !== '' ? $name : $account;
    }

    /** @param array<mixed> $item */
    private function reposterName(array $item): ?string
    {
        $reposter = Payload::get($item, 'reason', 'by');
        $account = is_array($reposter) ? $this->accountName($reposter) : null;

        return $account === null ? null : $this->displayName($reposter, $account);
    }
}
