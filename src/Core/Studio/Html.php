<?php

declare(strict_types=1);

namespace TAW\Core\Studio;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * HTML, told apart from text that only looks like it. The one thing Out prints without escaping.
 */
final class Html
{
    /**
     * @param bool $isContent WordPress's own content, already filtered by WordPress. Anything else is filtered
     *                        when it prints (Out::html()).
     */
    public function __construct(public readonly string $html, public readonly bool $isContent = false)
    {
    }
}
