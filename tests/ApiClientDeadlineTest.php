<?php

declare(strict_types=1);

namespace APP\plugins\blocks\socialFeedBlock\tests;

use APP\plugins\blocks\socialFeedBlock\classes\ApiClient;
use APP\plugins\blocks\socialFeedBlock\classes\FeedError;
use APP\plugins\blocks\socialFeedBlock\classes\FeedException;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\StreamHandler;
use GuzzleHttp\HandlerStack;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Real requests against a misbehaving local server, with Guzzle's default
 * handler as OJS uses it. These tests measure time, so they take a few
 * seconds each.
 */
final class ApiClientDeadlineTest extends TestCase
{
    /** Room for process start-up and a busy CI machine, far below what a trickling server would take. */
    private const SLACK_SECONDS = 2.0;

    private ?SlowServer $server = null;

    protected function tearDown(): void
    {
        $this->server?->stop();
    }

    /** @return array{0: ?FeedException, 1: float} the failure and the seconds the request took */
    private function request(string $mode, ?Client $http = null): array
    {
        $this->server = new SlowServer($mode);
        $client = new ApiClient($http ?? new Client());

        $start = microtime(true);
        try {
            $client->getJson($this->server->url('/api/v1/x'));
            $failure = null;
        } catch (FeedException $exception) {
            $failure = $exception;
        }

        return [$failure, microtime(true) - $start];
    }

    #[Test]
    public function aBodyThatTricklesInEndsAtTheTimeLimit(): void
    {
        [$failure, $seconds] = $this->request('trickle-body');

        self::assertLessThan(ApiClient::TIMEOUT_SECONDS + self::SLACK_SECONDS, $seconds);
        self::assertNotNull($failure, 'a request cut off by the time limit must fail');
        self::assertSame(FeedError::Unreachable, $failure->getError());
    }

    /** Without cURL, trickling headers are not limited as a whole; the README says so. */
    #[Test]
    #[RequiresPhpExtension('curl')]
    public function headersThatTrickleInEndAtTheTimeLimit(): void
    {
        [$failure, $seconds] = $this->request('trickle-headers');

        self::assertLessThan(ApiClient::TIMEOUT_SECONDS + self::SLACK_SECONDS, $seconds);
        self::assertNotNull($failure, 'a request cut off by the time limit must fail');
        self::assertSame(FeedError::Unreachable, $failure->getError());
    }

    #[Test]
    public function anEndlessBodyIsCutOffAtTheSizeLimit(): void
    {
        [$failure, $seconds] = $this->request('endless-body');

        self::assertLessThan(ApiClient::TIMEOUT_SECONDS, $seconds, 'the size limit must end it, not the time limit');
        self::assertNotNull($failure);
        self::assertSame(FeedError::InvalidResponse, $failure->getError());
        self::assertStringContainsString('larger than', $failure->getMessage());
    }

    #[Test]
    public function withoutCurlATricklingBodyStillEndsAtTheTimeLimit(): void
    {
        // Guzzle falls back to PHP's stream functions when the cURL extension is missing
        $http = new Client(['handler' => HandlerStack::create(new StreamHandler())]);

        [$failure, $seconds] = $this->request('trickle-body', $http);

        self::assertLessThan(ApiClient::TIMEOUT_SECONDS + self::SLACK_SECONDS, $seconds);
        self::assertNotNull($failure, 'a request cut off by the time limit must fail');
        self::assertSame(FeedError::Unreachable, $failure->getError());
    }

    /** @return iterable<string, array{string, FeedError}> */
    public static function bodiesOfAnnouncedLength(): iterable
    {
        yield 'trickling in' => ['trickle-sized-body', FeedError::Unreachable];
        yield 'without end' => ['endless-sized-body', FeedError::InvalidResponse];
    }

    /**
     * Guzzle's stream handler copies a body of announced length until that
     * length is reached; up to guzzlehttp/psr7 2.10, as shipped with OJS 3.5.0-0
     * to 3.5.0-4, it went on copying after the sink had refused a write.
     */
    #[Test]
    #[DataProvider('bodiesOfAnnouncedLength')]
    public function withoutCurlABodyOfAnnouncedLengthStillEndsAtTheLimits(string $mode, FeedError $error): void
    {
        $http = new Client(['handler' => HandlerStack::create(new StreamHandler())]);

        [$failure, $seconds] = $this->request($mode, $http);

        self::assertLessThan(ApiClient::TIMEOUT_SECONDS + self::SLACK_SECONDS, $seconds);
        self::assertNotNull($failure, 'a request cut off by a limit must fail');
        self::assertSame($error, $failure->getError());
    }
}
