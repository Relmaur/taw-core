<?php

declare(strict_types=1);

namespace TAW\Core\Studio;

use TAW\Core\Seo\SeoMeta;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The title and description a page has in its .taw file. An SEO plugin, when there is one, has the last word.
 */
final class Head
{
    private static bool $isSet = false;

    /** From a page's render.php: WordPress makes a block template's content before it prints <head>. */
    public static function set(string $title, string $description = ''): void
    {
        // The first page is the one being shown. Another can only be inside an entry's body.
        if (self::$isSet || Site::isPreview() || SeoMeta::isSeoPluginActive()) {
            return;
        }
        self::$isSet = true;
        $title = self::line($title);
        $description = self::line($description);
        if ($title !== '') {
            // WordPress prints this one as it is.
            add_filter('pre_get_document_title', static fn (): string => Out::text($title));
        }
        if ($description !== '') {
            add_action('wp_head', static function () use ($description): void {
                echo '<meta name="description" content="' . Out::attr($description) . '">' . "\n";
            }, 1);
        }
    }

    /** @internal For tests only. */
    public static function resetForTests(): void
    {
        self::$isSet = false;
    }

    private static function line(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }
}
