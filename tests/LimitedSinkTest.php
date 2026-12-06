<?php

declare(strict_types=1);

namespace APP\plugins\blocks\socialFeedBlock\tests;

use APP\plugins\blocks\socialFeedBlock\classes\FeedError;
use APP\plugins\blocks\socialFeedBlock\classes\LimitedSink;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class LimitedSinkTest extends TestCase
{
    private function sink(int $maxBytes = 10, float $secondsLeft = 60): LimitedSink
    {
        return new LimitedSink($maxBytes, microtime(true) + $secondsLeft);
    }

    #[Test]
    public function itKeepsWhatFitsUpToTheLimitExactly(): void
    {
        $sink = $this->sink();

        self::assertSame(4, $sink->write('abcd'));
        self::assertSame(6, $sink->write('efghij'));

        self::assertSame('abcdefghij', (string) $sink);
        self::assertNull($sink->refusal());
    }

    #[Test]
    public function aWriteThatWouldPassTheLimitIsRefusedWhole(): void
    {
        $sink = $this->sink();
        $sink->write('abcdefgh');

        self::assertSame(0, $sink->write('ijk'));

        self::assertSame('abcdefgh', (string) $sink);
        self::assertSame(FeedError::InvalidResponse, $sink->refusal());
    }

    #[Test]
    public function aWriteAfterTheDeadlineIsRefused(): void
    {
        $sink = $this->sink(secondsLeft: -1);

        self::assertSame(0, $sink->write('a'));

        self::assertSame('', (string) $sink);
        self::assertSame(FeedError::Unreachable, $sink->refusal());
    }
}
