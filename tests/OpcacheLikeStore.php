<?php

declare(strict_types=1);

namespace APP\plugins\blocks\socialFeedBlock\tests;

use Illuminate\Cache\ArrayStore;

/**
 * An array store whose add() behaves like the one of OJS' opcache store
 * (ElcoBvg\Opcache\Store): it refuses a key whose entry still exists, even when
 * that entry has expired. Only get() notices the expiry and removes it.
 */
final class OpcacheLikeStore extends ArrayStore
{
    public function add(string $key, mixed $value, int $seconds): bool
    {
        if (array_key_exists($key, $this->storage)) {
            return false;
        }

        return $this->put($key, $value, $seconds);
    }
}
