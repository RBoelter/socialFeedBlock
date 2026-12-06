<?php

declare(strict_types=1);

namespace APP\plugins\blocks\socialFeedBlock\tests;

use APP\plugins\blocks\socialFeedBlock\classes\Post;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Smarty;

/**
 * Renders the block template with the Smarty that OJS ships; {translate}
 * prints its key. Smarty reads "0" as false like PHP does, and "0" is a text
 * a post can really carry.
 */
final class BlockTemplateTest extends TestCase
{
    private string $compileDir;

    protected function setUp(): void
    {
        $this->compileDir = sys_get_temp_dir() . '/socialFeedBlock-template-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->compileDir . '/*') ?: [] as $file) {
            unlink($file);
        }
        if (is_dir($this->compileDir)) {
            rmdir($this->compileDir);
        }
    }

    private function render(Post $post): string
    {
        $smarty = new Smarty();
        $smarty->setTemplateDir(dirname(__DIR__) . '/templates');
        $smarty->setCompileDir($this->compileDir);
        $smarty->registerPlugin('function', 'translate', static fn (array $params): string => '[' . $params['key'] . ']');
        $smarty->assign([
            'socialFeedPosts' => [$post->toArray()],
            'socialFeedTitle' => 'Posts',
            'socialFeedStylesheet' => 'style.css',
            'socialFeedProfileUrl' => 'https://example.social/@journal',
            'dateFormatLong' => 'Y-m-d',
        ]);

        return $smarty->fetch('block.tpl');
    }

    private static function post(string $html = '', ?string $contentWarning = null, ?string $repostedBy = null): Post
    {
        return new Post(
            'Example Journal',
            '@journal@example.social',
            'https://example.social/@journal/1',
            new DateTimeImmutable('2026-12-06T10:00:00+00:00'),
            $html,
            $contentWarning,
            $repostedBy
        );
    }

    #[Test]
    public function aWarningThatReadsZeroIsShownWithTheLinkToTheOriginal(): void
    {
        $html = $this->render(self::post(contentWarning: '0'));

        self::assertMatchesRegularExpression('~class="socialFeed_warning">\s*0\s*<a href="https://example.social/@journal/1"~', $html);
    }

    #[Test]
    public function aTextThatReadsZeroIsShown(): void
    {
        $html = $this->render(self::post(html: '0'));

        self::assertStringContainsString('<div class="socialFeed_body">0</div>', $html);
    }

    #[Test]
    public function aReposterNamedZeroIsNamed(): void
    {
        $html = $this->render(self::post(repostedBy: '0'));

        self::assertStringContainsString('<p class="socialFeed_repost">[plugins.blocks.socialFeed.repostedBy]</p>', $html);
    }

    #[Test]
    public function withoutWarningTextOrReposterNoneOfThemIsShown(): void
    {
        $html = $this->render(self::post());

        self::assertStringNotContainsString('socialFeed_warning', $html);
        self::assertStringNotContainsString('socialFeed_body', $html);
        self::assertStringNotContainsString('socialFeed_repost', $html);
    }
}
