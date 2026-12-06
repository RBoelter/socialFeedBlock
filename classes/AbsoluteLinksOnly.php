<?php

declare(strict_types=1);

namespace APP\plugins\blocks\socialFeedBlock\classes;

use HTMLPurifier_URIFilter;

/**
 * Lets a link keep its address only when it names a scheme and a host. A
 * relative link in a post would point into the journal itself and open in
 * the same tab; Mastodon only sends absolute links.
 */
final class AbsoluteLinksOnly extends HTMLPurifier_URIFilter
{
    /** @var string */
    public $name = 'SocialFeedBlockAbsoluteLinksOnly';

    /**
     * @param \HTMLPurifier_URI $uri
     * @param \HTMLPurifier_Config $config
     * @param \HTMLPurifier_Context $context
     */
    public function filter(&$uri, $config, $context): bool
    {
        return $uri->scheme !== null && $uri->host !== null && $uri->host !== '';
    }
}
