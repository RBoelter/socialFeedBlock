<?php

declare(strict_types=1);

namespace APP\plugins\blocks\socialFeedBlock\classes;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use JsonException;

/**
 * Reads JSON from a public API under hard limits: a slow, endless or hostile
 * answer must never hold up a journal page. Every failure surfaces as a
 * FeedException whose error case says what kind of failure it was.
 */
final class ApiClient
{
    public const CONNECT_TIMEOUT_SECONDS = 3;

    /** The longest a request may take as a whole, from connecting to the last byte. */
    public const TIMEOUT_SECONDS = 5;

    /**
     * 768 KiB. The largest real page of posts measured was about 340 KB (40
     * Mastodon posts, many of them boosts). Deeply nested JSON takes about 100
     * times the memory of its text to decode, so a hostile body this large
     * stays near 80 MB.
     */
    public const MAX_BODY_BYTES = 786432;

    private const MAX_JSON_DEPTH = 32;

    public function __construct(private readonly ClientInterface $http)
    {
    }

    /**
     * @param array<string, string|int> $query
     *
     * @throws FeedException
     *
     * @return array<mixed>
     */
    public function getJson(string $url, array $query = []): array
    {
        $body = new LimitedSink(self::MAX_BODY_BYTES, microtime(true) + self::TIMEOUT_SECONDS);

        try {
            $response = $this->http->request('GET', $url, [
                'query' => $query,
                'headers' => ['Accept' => 'application/json'],
                'connect_timeout' => self::CONNECT_TIMEOUT_SECONDS,
                // cURL, Guzzle's choice whenever the extension is there, applies this to the
                // whole transfer. Without cURL, PHP's stream functions apply both timeouts to
                // every single read; the sink then adds the deadline for the body, but headers
                // that trickle in are not limited as a whole.
                'timeout' => self::TIMEOUT_SECONDS,
                'read_timeout' => self::TIMEOUT_SECONDS,
                'http_errors' => false,
                // Only the host in the settings is checked, a redirect could lead anywhere,
                // including to an address inside the server's own network
                'allow_redirects' => false,
                'sink' => $body,
            ]);
        } catch (GuzzleException $exception) {
            // A write the sink refused makes cURL abort, so the refusal is the better reason
            $failure = $this->refused($body, $url)
                ?? new FeedException(FeedError::Unreachable, $url . ' - ' . $exception->getMessage(), $exception);

            throw $failure;
        }

        $status = $response->getStatusCode();
        if ($status < 200 || $status > 299) {
            throw new FeedException(self::errorForStatus($status), "HTTP {$status} from {$url}");
        }

        $refused = $this->refused($body, $url);
        if ($refused !== null) {
            throw $refused;
        }

        return $this->decode((string) $body, $url);
    }

    private static function errorForStatus(int $status): FeedError
    {
        return match (true) {
            $status === 401, $status === 403 => FeedError::AuthRequired,
            // Bluesky answers 400 for an account or feed that does not exist
            $status === 400, $status === 404, $status === 410 => FeedError::NotFound,
            $status === 429 => FeedError::RateLimited,
            $status >= 500 => FeedError::ServerError,
            default => FeedError::InvalidResponse,
        };
    }

    /** The failure to report when the sink refused part of the body. */
    private function refused(LimitedSink $body, string $url): ?FeedException
    {
        return match ($body->refusal()) {
            null => null,
            FeedError::InvalidResponse => new FeedException(FeedError::InvalidResponse, "response from {$url} is larger than " . self::MAX_BODY_BYTES . ' bytes'),
            FeedError::Unreachable => new FeedException(FeedError::Unreachable, "{$url} took longer than " . self::TIMEOUT_SECONDS . ' seconds'),
        };
    }

    /** @return array<mixed> */
    private function decode(string $body, string $url): array
    {
        try {
            $data = json_decode($body, true, self::MAX_JSON_DEPTH, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new FeedException(FeedError::InvalidResponse, "invalid JSON from {$url}", $exception);
        }

        if (!is_array($data)) {
            throw new FeedException(FeedError::InvalidResponse, "expected a JSON object or list from {$url}");
        }

        return $data;
    }
}
