<?php

declare(strict_types=1);

namespace APP\plugins\blocks\socialFeedBlock\tests;

use APP\plugins\blocks\socialFeedBlock\classes\FeedError;
use APP\plugins\blocks\socialFeedBlock\classes\LimitedSink;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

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

    #[Test]
    public function aWriteAfterARefusalThrowsAndKeepsTheFirstReason(): void
    {
        // Half a second leaves a busy machine time for the first write before the deadline
        $sink = $this->sink(10, 0.5);
        self::assertSame(0, $sink->write('12345678901'));
        usleep(600000);

        $thrown = null;
        try {
            $sink->write('1');
        } catch (RuntimeException $exception) {
            $thrown = $exception;
        }

        self::assertNotNull($thrown, 'a write after a refusal must throw, so a copy loop that ignores the refusal stops');
        self::assertSame(FeedError::InvalidResponse, $sink->refusal(), 'the deadline must not replace the first reason');
        self::assertSame('', (string) $sink);
    }
}
