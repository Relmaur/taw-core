<?php

declare(strict_types=1);

namespace TAW\Core\Studio;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Pages that the theme has a template for, and the site doesn't have yet. WordPress shows `page-about.html` only at a
 * page whose address is `about`. Nothing is created until someone asks: here, or with `taw studio:pages --create`.
 */
final class Pages
{
    public const ACTION = 'taw_studio_create_pages';

    private const SCREENS = ['dashboard', 'edit-page', 'themes'];

    /**
     * Slug => title. A draft counts as there: someone is working on it. An image at that address doesn't, and
     * WordPress gives those too.
     *
     * @return array<string, string>
     */
    public static function missing(): array
    {
        return array_filter(
            Site::pages(),
            static fn (string $slug): bool => get_page_by_path($slug)?->post_type !== 'page',
            ARRAY_FILTER_USE_KEY
        );
    }

    /**
     * Creates and publishes the missing ones.
     *
     * @return array<string, string> slug => what went wrong
     */
    public static function create(): array
    {
        $failed = [];
        foreach (self::missing() as $slug => $title) {
            $id = wp_insert_post(wp_slash([
                'post_type' => 'page',
                'post_status' => 'publish',
                'post_title' => $title,
                'post_name' => $slug,
            ]), true);
            if (is_wp_error($id)) {
                $failed[$slug] = $id->get_error_message();
            } elseif (($got = (string) get_post_field('post_name', $id)) !== $slug) {
                // An image can have the address already. The new page would sit elsewhere, without its template.
                wp_delete_post($id, true);
                $failed[$slug] = sprintf(
                    /* translators: %s: a web address, such as "about". */
                    __('Something else on the site uses the address “%s”, often an image. Change that one first.', 'taw-core'),
                    $slug
                );
            }
        }

        return $failed;
    }

    /** admin_notices */
    public static function notice(): void
    {
        if (!self::isAllowed() || !in_array(get_current_screen()?->id, self::SCREENS, true)) {
            return;
        }
        $key = self::ACTION . '_' . get_current_user_id();
        $failed = get_transient($key);
        if (is_array($failed) && $failed !== []) {
            delete_transient($key);
            printf('<div class="notice notice-error"><p>%s</p></div>', implode('<br>', array_map(
                static fn (mixed $why, string $slug): string => '<code>/' . esc_html($slug) . '/</code> ' . esc_html(is_string($why) ? $why : ''),
                $failed,
                array_map('strval', array_keys($failed))
            )));
        }
        $missing = self::missing();
        if ($missing === []) {
            return;
        }
        $names = array_map(
            static fn (string $title, string $slug): string => esc_html($title) . ' <code>/' . esc_html($slug) . '/</code>',
            $missing,
            array_map('strval', array_keys($missing))
        );
        printf(
            '<div class="notice notice-warning"><p>%s %s</p><form method="post" action="%s"><input type="hidden" name="action" value="%s">%s<p><button class="button button-primary">%s</button></p></form></div>',
            esc_html__('The theme has a design for these pages, but the site doesn’t have them yet:', 'taw-core'),
            implode(', ', $names),
            esc_url(admin_url('admin-post.php')),
            esc_attr(self::ACTION),
            wp_nonce_field(self::ACTION, '_wpnonce', true, false),
            esc_html__('Create and publish them', 'taw-core')
        );
    }

    /** admin_post: the button. */
    public static function handle(): void
    {
        if (!self::isAllowed()) {
            wp_die(esc_html__('You can’t create pages on this site.', 'taw-core'), '', ['response' => 403]);
        }
        check_admin_referer(self::ACTION);
        $failed = self::create();
        if ($failed !== []) {
            set_transient(self::ACTION . '_' . get_current_user_id(), $failed, MINUTE_IN_SECONDS);
        }
        wp_safe_redirect(admin_url('edit.php?post_type=page'));
        exit;
    }

    private static function isAllowed(): bool
    {
        return current_user_can('publish_pages');
    }
}
