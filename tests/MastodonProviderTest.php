<?php

declare(strict_types=1);

namespace APP\plugins\blocks\socialFeedBlock\tests;

use APP\plugins\blocks\socialFeedBlock\classes\FeedConfig;
use APP\plugins\blocks\socialFeedBlock\classes\FeedError;
use APP\plugins\blocks\socialFeedBlock\classes\FeedException;
use APP\plugins\blocks\socialFeedBlock\classes\HtmlSanitizer;
use APP\plugins\blocks\socialFeedBlock\classes\MastodonProvider;
use APP\plugins\blocks\socialFeedBlock\classes\Post;
use GuzzleHttp\Psr7\Response;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class MastodonProviderTest extends TestCase
{
    /** @var array<int, array<string, mixed>> */
    private array $history = [];

    /**
     * @param list<Response> $responses
     * @param ?Repository $cache shared between providers to test what they cache; a new, empty one by default
     */
    private function provider(array $responses, ?Repository $cache = null): MastodonProvider
    {
        $this->history = [];

        return new MastodonProvider(Fixture::client($responses, $this->history), new HtmlSanitizer(), $cache ?? new Repository(new ArrayStore()));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
    }

    private function account(int $postCount = 5, bool $excludeReplies = false, bool $excludeReposts = false): FeedConfig
    {
        return new FeedConfig('mastodon', 'account', 'examplejournal', 'mastodon.example', $postCount, $excludeReplies, $excludeReposts, 15);
    }

    /** @return list<Post> */
    private function fetchAccount(FeedConfig $config): array
    {
        return $this->provider([
            Fixture::response('mastodon-account-lookup.json'),
            Fixture::response('mastodon-statuses.json'),
        ])->fetch($config);
    }

    /**
     * @param list<Post> $posts
     *
     * @return list<string> the last path segment of every post address, e.g. "1001"
     */
    private static function ids(array $posts): array
    {
        return array_map(static fn (Post $post): string => basename($post->url), $posts);
    }

    private function requestUri(int $index): string
    {
        return (string) $this->history[$index]['request']->getUri();
    }

    #[Test]
    public function itLooksUpTheAccountThenReadsItsStatuses(): void
    {
        $this->fetchAccount($this->account());

        self::assertCount(2, $this->history);
        self::assertSame('https://mastodon.example/api/v1/accounts/lookup?acct=examplejournal', $this->requestUri(0));
        self::assertSame(
            'https://mastodon.example/api/v1/accounts/109/statuses?limit=10&exclude_replies=false&exclude_reblogs=false',
            $this->requestUri(1)
        );
    }

    #[Test]
    public function itAsksTheServerToDropRepliesAndBoostsWhenConfigured(): void
    {
        $this->fetchAccount($this->account(excludeReplies: true, excludeReposts: true));

        self::assertStringContainsString('exclude_replies=true&exclude_reblogs=true', $this->requestUri(1));
    }

    #[Test]
    public function itNeverAsksForMoreThanTheServerAllows(): void
    {
        $this->fetchAccount($this->account(postCount: 20));

        self::assertStringContainsString('limit=40', $this->requestUri(1));
    }

    #[Test]
    public function itReadsAHashtagTimelineInOneRequestWithTheTagEncoded(): void
    {
        $provider = $this->provider([Fixture::response('mastodon-statuses.json')]);
        $config = new FeedConfig('mastodon', 'hashtag', 'Café', 'mastodon.example', 5, false, false, 15);

        $provider->fetch($config);

        self::assertCount(1, $this->history);
        self::assertSame('https://mastodon.example/api/v1/timelines/tag/Caf%C3%A9?limit=10&local=true', $this->requestUri(0));
    }

    #[Test]
    public function aHashtagTimelineIncludesOtherServersOnlyWhenAllowed(): void
    {
        $provider = $this->provider([Fixture::response('mastodon-statuses.json')]);
        $config = new FeedConfig('mastodon', 'hashtag', 'openaccess', 'mastodon.example', 5, false, false, 15, false);

        $provider->fetch($config);

        self::assertSame('https://mastodon.example/api/v1/timelines/tag/openaccess?limit=10', $this->requestUri(0));
    }

    #[Test]
    public function theLocalRestrictionIsNotSentForAnAccount(): void
    {
        $this->fetchAccount($this->account());

        self::assertStringNotContainsString('local=', $this->requestUri(1));
    }

    #[Test]
    public function itReturnsAtMostTheConfiguredNumberOfPostsAndSkipsUnusableStatuses(): void
    {
        // 555 is the boosted original behind status 1002
        self::assertSame(['1001', '555', '1003', '1004', '1005'], self::ids($this->fetchAccount($this->account(postCount: 5))));
        // 1006 has no url and 1007 no usable date: both are skipped, not fatal
        self::assertSame(
            ['1001', '555', '1003', '1004', '1005', '1008'],
            self::ids($this->fetchAccount($this->account(postCount: 20)))
        );
    }

    #[Test]
    public function itFiltersRepliesWhenTheServerDidNot(): void
    {
        $ids = self::ids($this->fetchAccount($this->account(postCount: 20, excludeReplies: true)));

        self::assertNotContains('1003', $ids);
        self::assertContains('555', $ids, 'a boost is not a reply');
    }

    #[Test]
    public function itFiltersBoostsWhenTheServerDidNot(): void
    {
        $ids = self::ids($this->fetchAccount($this->account(postCount: 20, excludeReposts: true)));

        self::assertNotContains('555', $ids);
        self::assertSame(['1001', '1003', '1004', '1005', '1008'], $ids);
    }

    #[Test]
    public function aPlainPostIsMappedFieldByField(): void
    {
        $post = $this->fetchAccount($this->account())[0];

        self::assertSame('Example Journal', $post->authorName);
        self::assertSame('@examplejournal@mastodon.example', $post->authorHandle, 'the server is added to a local account');
        self::assertSame('https://mastodon.example/@examplejournal/1001', $post->url);
        self::assertSame('2026-09-18T21:32:30+00:00', $post->createdAt->format('c'));
        self::assertSame(2, $post->replyCount);
        self::assertSame(3, $post->repostCount);
        self::assertSame(10, $post->likeCount);
        self::assertTrue($post->hasMedia);
        self::assertNull($post->contentWarning);
        self::assertNull($post->repostedBy);
    }

    #[Test]
    public function theTextIsSanitisedAndKeepsItsLinks(): void
    {
        $html = $this->fetchAccount($this->account())[0]->html;

        self::assertStringContainsString('href="https://journal.example/issue/42"', $html);
        self::assertStringContainsString('<span class="ellipsis">journal.example/issue/42</span>', $html);
        self::assertStringContainsString('target="_blank"', $html);
    }

    #[Test]
    public function aBoostShowsTheOriginalPostCreditedToItsAuthor(): void
    {
        $boost = $this->fetchAccount($this->account())[1];

        self::assertSame('https://other.example/@reviewer/555', $boost->url);
        self::assertSame('A Reviewer', $boost->authorName, 'the custom emoji code is dropped');
        self::assertSame('@reviewer@other.example', $boost->authorHandle, 'a remote account already carries its server');
        self::assertSame('Example Journal', $boost->repostedBy);
        self::assertSame(7, $boost->repostCount);
        self::assertStringNotContainsString(':verified:', $boost->html);
        self::assertStringContainsString('Reviewing is work', $boost->html);
    }

    #[Test]
    public function textBehindAContentWarningIsNotReturned(): void
    {
        $post = $this->fetchAccount($this->account())[3];

        self::assertSame('Politics', $post->contentWarning);
        self::assertSame('', $post->html);
    }

    /**
     * The first status of the fixture with some fields replaced.
     *
     * @param array<string, mixed> $fields
     */
    private function fetchStatusWith(array $fields): Post
    {
        $status = array_replace(json_decode(Fixture::json('mastodon-statuses.json'), true)[0], $fields);
        $provider = $this->provider([new Response(200, [], json_encode([$status], JSON_THROW_ON_ERROR))]);

        return $provider->fetch(new FeedConfig('mastodon', 'hashtag', 'openaccess', 'mastodon.example', 5, false, false, 15))[0];
    }

    #[Test]
    public function aPostWithADateTheCacheCannotHoldIsSkippedSoTheCachedFeedStaysReadable(): void
    {
        $statuses = json_decode(Fixture::json('mastodon-statuses.json'), true);
        $statuses[0]['created_at'] = '@99999999999999';
        $provider = $this->provider([new Response(200, [], json_encode(array_slice($statuses, 0, 2), JSON_THROW_ON_ERROR))]);

        $posts = $provider->fetch(new FeedConfig('mastodon', 'hashtag', 'openaccess', 'mastodon.example', 5, false, false, 15));

        self::assertSame(['555'], self::ids($posts));
        self::assertEquals($posts, array_map(fn (Post $post): Post => Post::fromArray($post->toArray()), $posts));
    }

    #[Test]
    public function customEmojiCodesAreDroppedFromTheTextAndOtherColonsKept(): void
    {
        $post = $this->fetchStatusWith([
            'content' => '<p>Open :oa: access :not_an_emoji: at 10:30:oa: and :oa::oa: or :oa:oa: tail</p><p><strong>Note:</strong>:oa:</p>',
            'spoiler_text' => '',
            'emojis' => [['shortcode' => 'oa'], ['shortcode' => '']],
        ]);

        self::assertSame('<p>Open  access :not_an_emoji: at 10:30 and  or oa: tail</p><p><strong>Note:</strong></p>', $post->html);
    }

    #[Test]
    public function tensOfThousandsOfEmojiCodesTakeNoNoticeableTime(): void
    {
        // As many codes and as long a text as a response may carry; replacing code by code took over two seconds
        $emojis = array_map(static fn (int $i): array => ['shortcode' => 'e' . $i], range(1, 28000));
        $start = microtime(true);

        $post = $this->fetchStatusWith([
            // Colons that start no code are what made replacing code by code slow
            'content' => '<p>' . str_repeat('a:b ', 16000) . ':e1:</p>',
            'spoiler_text' => '',
            'emojis' => $emojis,
        ]);

        self::assertStringNotContainsString(':e1:', $post->html);
        self::assertLessThan(0.8, microtime(true) - $start);
    }

    #[Test]
    public function aWarningAndANameFullOfEmojiCodesNeedLittleMemory(): void
    {
        // Unlike the text, a warning and a name are not capped, so every colon of most of a response can start a code
        $codes = str_repeat(':a', 150000);
        $status = json_decode(Fixture::json('mastodon-statuses.json'), true)[0];
        $before = memory_get_usage();
        memory_reset_peak_usage();

        $post = $this->fetchStatusWith([
            'spoiler_text' => $codes,
            'account' => ['display_name' => $codes] + $status['account'],
            'emojis' => [['shortcode' => 'a']],
        ]);

        self::assertStringNotContainsString(':a:', $post->contentWarning);
        self::assertStringNotContainsString(':a:', $post->authorName);
        self::assertLessThan(16 * 1024 * 1024, memory_get_peak_usage() - $before);
    }

    #[Test]
    public function aPostWithMoreTextThanAnyServerAllowsIsSkippedBeforeItIsSanitised(): void
    {
        $statuses = json_decode(Fixture::json('mastodon-statuses.json'), true);
        $paragraph = '<p>' . str_repeat('a', MastodonProvider::MAX_CONTENT_BYTES - 7) . '</p>';
        // Sanitising would shrink it to a few bytes: only a check before it skips the post
        $statuses[0]['content'] = str_pad('<p>ok</p>', MastodonProvider::MAX_CONTENT_BYTES + 1, '<img src="x">');
        $statuses[1]['reblog']['content'] = $paragraph;
        $provider = $this->provider([new Response(200, [], json_encode(array_slice($statuses, 0, 2), JSON_THROW_ON_ERROR))]);

        $posts = $provider->fetch(new FeedConfig('mastodon', 'hashtag', 'openaccess', 'mastodon.example', 5, false, false, 15));

        self::assertSame(['555'], self::ids($posts), 'one byte over the limit is skipped, the limit itself is kept');
    }

    #[Test]
    public function aPostMarkedSensitiveWithoutAWarningTextShowsOnlyAGeneralWarning(): void
    {
        $post = $this->fetchStatusWith(['sensitive' => true, 'spoiler_text' => '']);

        self::assertTrue($post->sensitive);
        self::assertSame('', $post->html, 'the text must not be shown');
        self::assertNull($post->contentWarning);
    }

    #[Test]
    public function aPostMarkedSensitiveWithAWarningTextShowsThatText(): void
    {
        $post = $this->fetchStatusWith(['sensitive' => true, 'spoiler_text' => 'Spoilers']);

        self::assertSame('Spoilers', $post->contentWarning);
        self::assertFalse($post->sensitive, 'the own warning text is enough');
        self::assertSame('', $post->html);
    }

    #[Test]
    public function aPostNotMarkedSensitiveShowsItsText(): void
    {
        $post = $this->fetchStatusWith(['sensitive' => false, 'spoiler_text' => '']);

        self::assertFalse($post->sensitive);
        self::assertNotSame('', $post->html);
    }

    #[Test]
    public function hostileMarkupIsNeutralisedAndTheAuthorNameFallsBackToTheUsername(): void
    {
        $post = $this->fetchAccount($this->account())[4];

        self::assertSame('examplejournal', $post->authorName);
        foreach (['<script', 'onclick', '<img', '<iframe', 'javascript:', 'tracker.example', 'evil.example'] as $forbidden) {
            self::assertStringNotContainsStringIgnoringCase($forbidden, $post->html);
        }
        self::assertStringContainsString('Hello', $post->html);
    }

    #[Test]
    public function noPostCarriesAnAddressOfARemoteImage(): void
    {
        foreach ($this->fetchAccount($this->account(postCount: 20)) as $post) {
            self::assertStringNotContainsString('files.mastodon.example', json_encode($post->toArray(), JSON_THROW_ON_ERROR));
            self::assertStringNotContainsString('.png', json_encode($post->toArray(), JSON_THROW_ON_ERROR));
        }
    }

    #[Test]
    public function anEmptyTimelineIsNotAnError(): void
    {
        $provider = $this->provider([Fixture::response('mastodon-account-lookup.json'), new Response(200, [], '[]')]);

        self::assertSame([], $provider->fetch($this->account()));
    }

    #[Test]
    public function aLookupWithoutAnIdIsAnInvalidResponse(): void
    {
        $provider = $this->provider([new Response(200, [], '{"username":"examplejournal"}')]);

        try {
            $provider->fetch($this->account());
            self::fail('a FeedException was expected');
        } catch (FeedException $exception) {
            self::assertSame(FeedError::InvalidResponse, $exception->getError());
        }
    }

    #[Test]
    public function anIdThatIsNotNumericIsRefusedBeforeItIsUsedInAnUrl(): void
    {
        $provider = $this->provider([new Response(200, [], '{"id":"../../admin"}')]);

        try {
            $provider->fetch($this->account());
            self::fail('a FeedException was expected');
        } catch (FeedException $exception) {
            self::assertSame(FeedError::InvalidResponse, $exception->getError());
            self::assertCount(1, $this->history, 'the malicious id must not be requested');
        }
    }

    #[Test]
    public function anUnknownAccountIsReportedAsNotFound(): void
    {
        $provider = $this->provider([new Response(404, [], '{"error":"Record not found"}')]);

        try {
            $provider->fetch($this->account());
            self::fail('a FeedException was expected');
        } catch (FeedException $exception) {
            self::assertSame(FeedError::NotFound, $exception->getError());
        }
    }

    #[Test]
    public function aServerThatClosedItsPublicApiIsReportedAsNeedingALogin(): void
    {
        $provider = $this->provider([new Response(401, [], '{"error":"This API requires an authenticated user"}')]);

        try {
            $provider->fetch($this->account());
            self::fail('a FeedException was expected');
        } catch (FeedException $exception) {
            self::assertSame(FeedError::AuthRequired, $exception->getError());
        }
    }

    #[Test]
    public function theAccountIdIsLookedUpOnceADay(): void
    {
        Carbon::setTestNow('2026-12-06 12:00:00');
        $cache = new Repository(new ArrayStore());
        $this->provider([Fixture::response('mastodon-account-lookup.json'), Fixture::response('mastodon-statuses.json')], $cache)
            ->fetch($this->account());

        $posts = $this->provider([Fixture::response('mastodon-statuses.json')], $cache)->fetch($this->account());

        self::assertNotSame([], $posts);
        self::assertCount(1, $this->history, 'the second refresh needs no lookup');
        self::assertStringStartsWith('https://mastodon.example/api/v1/accounts/109/statuses?', $this->requestUri(0));

        Carbon::setTestNow(Carbon::parse('2026-12-06 12:00:00')->addSeconds(MastodonProvider::ACCOUNT_ID_LIFETIME_SECONDS + 1));
        $this->provider([Fixture::response('mastodon-account-lookup.json'), Fixture::response('mastodon-statuses.json')], $cache)
            ->fetch($this->account());

        self::assertStringContainsString('/accounts/lookup', $this->requestUri(0), 'a day later it is looked up again');
    }

    #[Test]
    public function aCachedAccountIdIsOnlyUsedForTheSameServerAndAccount(): void
    {
        $cache = new Repository(new ArrayStore());
        $this->provider([Fixture::response('mastodon-account-lookup.json'), Fixture::response('mastodon-statuses.json')], $cache)
            ->fetch($this->account());

        $other = new FeedConfig('mastodon', 'account', 'otherjournal', 'mastodon.example', 5, false, false, 15);
        $this->provider([Fixture::response('mastodon-account-lookup.json'), Fixture::response('mastodon-statuses.json')], $cache)
            ->fetch($other);
        self::assertStringContainsString('/accounts/lookup?acct=otherjournal', $this->requestUri(0));

        $otherServer = new FeedConfig('mastodon', 'account', 'examplejournal', 'other.example', 5, false, false, 15);
        $this->provider([Fixture::response('mastodon-account-lookup.json'), Fixture::response('mastodon-statuses.json')], $cache)
            ->fetch($otherServer);
        self::assertSame('https://other.example/api/v1/accounts/lookup?acct=examplejournal', $this->requestUri(0));
    }

    #[Test]
    public function theCachedAccountIdIgnoresTheLetterCaseOfTheAccount(): void
    {
        $cache = new Repository(new ArrayStore());
        $this->provider([Fixture::response('mastodon-account-lookup.json'), Fixture::response('mastodon-statuses.json')], $cache)
            ->fetch($this->account());

        $sameAccount = new FeedConfig('mastodon', 'account', 'ExampleJournal', 'mastodon.example', 5, false, false, 15);
        $this->provider([Fixture::response('mastodon-statuses.json')], $cache)->fetch($sameAccount);

        self::assertStringStartsWith('https://mastodon.example/api/v1/accounts/109/statuses?', $this->requestUri(0));
    }

    /** @return array<string, array{string}> */
    public static function unusableAccountIds(): array
    {
        return [
            'not a number' => ['../../admin'],
            'longer than any 64-bit number' => [str_repeat('9', MastodonProvider::MAX_ACCOUNT_ID_DIGITS + 1)],
        ];
    }

    #[Test]
    #[DataProvider('unusableAccountIds')]
    public function aCachedAccountIdThatCannotBeAMastodonIdIsLookedUpAgain(string $id): void
    {
        $store = new class () extends ArrayStore {
            /** @var list<string> */
            public array $keys = [];

            public function put($key, $value, $seconds)
            {
                $this->keys[] = $key;

                return parent::put($key, $value, $seconds);
            }
        };
        $cache = new Repository($store);
        $this->provider([Fixture::response('mastodon-account-lookup.json'), Fixture::response('mastodon-statuses.json')], $cache)
            ->fetch($this->account());
        $cache->put($store->keys[0], $id, MastodonProvider::ACCOUNT_ID_LIFETIME_SECONDS);

        $this->provider([Fixture::response('mastodon-account-lookup.json'), Fixture::response('mastodon-statuses.json')], $cache)
            ->fetch($this->account());

        self::assertStringContainsString('/accounts/lookup', $this->requestUri(0));
        self::assertStringStartsWith('https://mastodon.example/api/v1/accounts/109/statuses?', $this->requestUri(1));
    }

    #[Test]
    public function anAccountIdAsLongAsTheLargest64BitNumberIsUsedAndCached(): void
    {
        $id = '18446744073709551615';
        self::assertSame(MastodonProvider::MAX_ACCOUNT_ID_DIGITS, strlen($id));
        $cache = new Repository(new ArrayStore());
        $this->provider([new Response(200, [], '{"id":"' . $id . '"}'), Fixture::response('mastodon-statuses.json')], $cache)
            ->fetch($this->account());

        $this->provider([Fixture::response('mastodon-statuses.json')], $cache)->fetch($this->account());

        self::assertStringStartsWith('https://mastodon.example/api/v1/accounts/' . $id . '/statuses?', $this->requestUri(0));
    }

    #[Test]
    public function aLookedUpAccountIdLongerThanAny64BitNumberIsRefused(): void
    {
        $provider = $this->provider([new Response(200, [], '{"id":"' . str_repeat('9', MastodonProvider::MAX_ACCOUNT_ID_DIGITS + 1) . '"}')]);

        try {
            $provider->fetch($this->account());
            self::fail('a FeedException was expected');
        } catch (FeedException $exception) {
            self::assertSame(FeedError::InvalidResponse, $exception->getError());
        }
    }

    #[Test]
    public function aStatusRequestForAnUnknownAccountDropsTheCachedAccountId(): void
    {
        $cache = new Repository(new ArrayStore());
        $this->provider([Fixture::response('mastodon-account-lookup.json'), Fixture::response('mastodon-statuses.json')], $cache)
            ->fetch($this->account());

        try {
            $this->provider([new Response(404, [], '{"error":"Record not found"}')], $cache)->fetch($this->account());
            self::fail('a FeedException was expected');
        } catch (FeedException $exception) {
            self::assertSame(FeedError::NotFound, $exception->getError());
        }

        $this->provider([Fixture::response('mastodon-account-lookup.json'), Fixture::response('mastodon-statuses.json')], $cache)
            ->fetch($this->account());
        self::assertStringContainsString('/accounts/lookup', $this->requestUri(0), 'the account is looked up again');
    }

    #[Test]
    public function aPassingFailureKeepsTheCachedAccountId(): void
    {
        $cache = new Repository(new ArrayStore());
        $this->provider([Fixture::response('mastodon-account-lookup.json'), Fixture::response('mastodon-statuses.json')], $cache)
            ->fetch($this->account());

        try {
            $this->provider([new Response(503, [], '{"error":"busy"}')], $cache)->fetch($this->account());
            self::fail('a FeedException was expected');
        } catch (FeedException $exception) {
            self::assertSame(FeedError::ServerError, $exception->getError());
        }

        $this->provider([Fixture::response('mastodon-statuses.json')], $cache)->fetch($this->account());
        self::assertCount(1, $this->history, 'no new lookup while the server is struggling');
        self::assertStringContainsString('/accounts/109/statuses', $this->requestUri(0));
    }
}
