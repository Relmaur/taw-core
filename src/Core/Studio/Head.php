<?php

declare(strict_types=1);

namespace TAW\Core\Studio;

use TAW\Core\Seo\SeoMeta;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The title and description a page has in its .taw file. What someone wrote for the page in WordPress comes first, and
 * an SEO plugin, when there is one, has the last word.
 */
final class Head
{
    private static bool $isSet = false;

    /** From a page's render.php, which runs before <head> is printed: in a block theme, and in Page. */
    public static function set(string $title, string $description = ''): void
    {
        // The first page is the one being shown. Another can only be inside an entry's body.
        if (self::$isSet || Site::isPreview() || SeoMeta::isSeoPluginActive()) {
            return;
        }
        self::$isSet = true;
        $title = self::line($title);
        $description = self::line($description);
        // The page's own fields in WordPress, in a theme that has them, come before the source.
        $page = SeoMeta::isPrinting() && is_singular() ? get_queried_object_id() : 0;
        if ($title !== '' && ($page === 0 || SeoMeta::metaTitle($page) === '')) {
            // WordPress prints this one as it is.
            add_filter('pre_get_document_title', static fn (): string => Out::text($title));
        }

        // SeoMeta prints the description and the tags for sharing, but not on every page: a 404 has none.
        $isPrinted = false;
        // Before the theme's own filters, which have the last word.
        add_filter('taw_seo_meta_context', static function (mixed $context, mixed $post = 0) use ($title, $description, &$isPrinted): mixed {
            $isPrinted = true;
            if (!is_array($context)) {
                return $context;
            }
            $post = is_numeric($post) ? (int) $post : 0;
            if ($title !== '' && ($post === 0 || SeoMeta::metaTitle($post) === '')) {
                $context['title'] = $title;
            }
            if ($description !== '' && ($post === 0 || SeoMeta::metaDescription($post) === '')) {
                $context['description'] = $description;
            }

            return $context;
        }, 5, 2);
        if ($description !== '') {
            add_action('wp_head', static function () use ($description, &$isPrinted): void {
                if (!$isPrinted) {
                    echo '<meta name="description" content="' . Out::attr($description) . '">' . "\n";
                }
            }, 2);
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
