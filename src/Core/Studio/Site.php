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
 *     "archives": { "book": { "order": "-date", "limit": 10 } },
 *     "no_page": ["faq"]
 *   }
 */
final class Site
{
    public const FILE = 'src/studio/site.json';

    /** Where the project's assets/ is, in the theme. */
    public const ASSETS = 'assets/studio';

    private const STYLES = 'src/studio/theme.css';

    private const HANDLE = 'taw-studio-theme';

    /** Where a classic theme has the generated blocks. */
    private const BLOCKS = 'Blocks/Studio/*/block.json';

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
        add_action('template_redirect', [self::class, 'hideEntries'], 0);
        add_filter('wp_sitemaps_post_types', static fn (array $types): array => array_diff_key($types, array_flip(self::withoutPage())));
        if (wp_is_block_theme()) {
            // Before the template's blocks show: theirs come after it, so that they win.
            add_action('template_redirect', [self::class, 'styles']);
            // After WordPress added its own.
            add_action('wp_enqueue_scripts', [self::class, 'keepBodyMargin'], 20);
        } else {
            // Its other pages are the theme's own, so Page does both for Studio's.
            self::registerBlocks();
        }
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

    /**
     * Post types with an archive whose entries have no page of their own. WordPress knows only both or neither.
     *
     * @return list<string>
     */
    public static function withoutPage(): array
    {
        return array_values(array_filter((array) (self::about()['no_page'] ?? []), 'is_string'));
    }

    public static function hideEntries(): void
    {
        global $wp_query;
        $types = self::withoutPage();
        if ($types !== [] && is_singular($types)) {
            $wp_query->set_404();
            status_header(404);
            nocache_headers();
        }
    }

    /** Whether the editor asks for a block, and not a visitor for a page. */
    public static function isPreview(): bool
    {
        return wp_is_serving_rest_request();
    }

    public static function styles(): void
    {
        self::registerStyles();
        if (wp_style_is(self::HANDLE, 'registered')) {
            wp_enqueue_style(self::HANDLE);
        }
    }

    private static function registerStyles(): void
    {
        $file = Framework::themePath(self::STYLES);
        if (is_file($file)) {
            wp_register_style(self::HANDLE, Framework::themeUrl(self::STYLES), [], (string) filemtime($file));
        }
    }

    /**
     * The blocks of a classic theme. taw-gutenberg registers its own.
     */
    private static function registerBlocks(): void
    {
        self::registerStyles();
        $hasStyles = wp_style_is(self::HANDLE, 'registered');
        foreach (glob(Framework::themePath(self::BLOCKS)) ?: [] as $file) {
            $type = register_block_type_from_metadata($file);
            // On the theme's own pages too, a component needs the tokens. In the editor they come from boot(), where
            // they can't style the editor itself.
            if ($type instanceof \WP_Block_Type && $hasStyles && !is_admin()) {
                $type->style_handles = [self::HANDLE, ...$type->style_handles];
            }
        }
    }

    /**
     * WordPress takes the browser's margin from <body>. The project's own CSS decides here, and when
     * it says nothing the page has to look as it does in Studio.
     */
    public static function keepBodyMargin(): void
    {
        $styles = wp_styles()->registered['global-styles'] ?? null;
        if ($styles !== null && is_array($styles->extra['after'] ?? null)) {
            $styles->extra['after'] = str_replace(':where(body) { margin: 0; }', '', $styles->extra['after']);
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
