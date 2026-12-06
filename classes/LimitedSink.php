<?php

declare(strict_types=1);

namespace APP\plugins\blocks\socialFeedBlock\classes;

use GuzzleHttp\Psr7\StreamDecoratorTrait;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\StreamInterface;

/**
 * Where a response body is written while it arrives. It refuses a write that
 * would make the body larger than allowed, or that comes after the deadline.
 * A refused write makes cURL abort the transfer at once; the stream handler
 * stops copying. Either way the reason can be asked for afterwards.
 */
final class LimitedSink implements StreamInterface
{
    use StreamDecoratorTrait;

    /** The decorated stream, which the trait expects under this name. */
    private readonly StreamInterface $stream;

    private ?FeedError $refusal = null;

    private int $size = 0;

    public function __construct(private readonly int $maxBytes, private readonly float $deadline)
    {
        $this->stream = Utils::streamFor(Utils::tryFopen('php://temp', 'r+'));
    }

    /** Once a write is refused, every later one is refused too, for the same reason. */
    public function write(string $string): int
    {
        if ($this->refusal !== null) {
            return 0;
        }
        if (microtime(true) > $this->deadline) {
            $this->refusal = FeedError::Unreachable;

            return 0;
        }
        if ($this->size + strlen($string) > $this->maxBytes) {
            $this->refusal = FeedError::InvalidResponse;

            return 0;
        }

        $written = $this->stream->write($string);
        $this->size += $written;

        return $written;
    }

    /** Why a write was refused, null when every write was accepted. */
    public function refusal(): ?FeedError
    {
        return $this->refusal;
    }
}
