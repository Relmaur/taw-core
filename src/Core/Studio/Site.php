<?php

declare(strict_types=1);

namespace TAW\Core\Studio;

use TAW\Helpers\Framework;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * What TAW Studio wrote into this theme. Without `src/studio/site.json` nothing here does anything.
 *
 *   {
 *     "format": 1,
 *     "pages": { "about": "About us" },
 *     "archives": { "book": { "order": "-date", "limit": 10 } }
 *   }
 */
final class Site
{
    public const FILE = 'src/studio/site.json';

    /** Where the project's assets/ is, in the theme. */
    public const ASSETS = 'assets/studio';

    private const STYLES = 'src/studio/theme.css';

    /** @var array<string, mixed>|null */
    private static ?array $about = null;

    public static function register(): void
    {
        add_action('init', [self::class, 'boot']);
    }

    /** init: the rest, only in a theme that Studio wrote into. */
    public static function boot(): void
    {
        if (!is_file(Framework::themePath(self::FILE))) {
            return;
        }
        add_action('pre_get_posts', [Entries::class, 'prepareArchive']);
        // Before the template's blocks show: theirs come after it, so that they win.
        add_action('template_redirect', [self::class, 'styles']);
        // Not `enqueue_block_assets`, which would style the editor's own buttons too.
        add_editor_style(self::STYLES);
        add_action('admin_notices', [Pages::class, 'notice']);
        add_action('admin_post_' . Pages::ACTION, [Pages::class, 'handle']);
    }

    /**
     * The pages that need one in WordPress: slug => title.
     *
     * @return array<string, string>
     */
    public static function pages(): array
    {
        $pages = [];
        foreach ((array) (self::about()['pages'] ?? []) as $slug => $title) {
            $pages[(string) $slug] = is_string($title) ? $title : (string) $slug;
        }

        return $pages;
    }

    /** @return array<string, array{order: string, limit: int}> */
    public static function archives(): array
    {
        $archives = [];
        foreach ((array) (self::about()['archives'] ?? []) as $type => $about) {
            $order = Val::get($about, 'order');
            $limit = Val::get($about, 'limit');
            $archives[(string) $type] = [
                'order' => is_string($order) ? $order : '-date',
                'limit' => is_int($limit) ? max(1, min($limit, Entries::MOST)) : 10,
            ];
        }

        return $archives;
    }

    /** Whether the editor asks for a block, and not a visitor for a page. */
    public static function isPreview(): bool
    {
        return wp_is_serving_rest_request();
    }

    public static function styles(): void
    {
        $file = Framework::themePath(self::STYLES);
        if (is_file($file)) {
            wp_enqueue_style('taw-studio-theme', Framework::themeUrl(self::STYLES), [], (string) filemtime($file));
        }
    }

    /** @return array<string, mixed> */
    private static function about(): array
    {
        if (self::$about === null) {
            $file = Framework::themePath(self::FILE);
            $about = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
            self::$about = is_array($about) ? $about : [];
        }

        return self::$about;
    }

    /** @internal For tests only. */
    public static function resetForTests(): void
    {
        self::$about = null;
    }
}
