<?php

declare(strict_types=1);

namespace TAW\Core\Studio;

use TAW\Core\Metabox\Metabox;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Entries in the order a .taw file asks for: `title`, `date` or a field, with `-` in front to turn it around.
 */
final class Entries
{
    public const MOST = 200;

    /** A query var of our own. WordPress takes only the ones it knows from an address, so visitors can't set it. */
    private const ORDER = 'taw_studio_order';

    /** @return list<Entry> */
    public static function all(string $type, string $order, int $limit): array
    {
        $query = new \WP_Query(self::ordered($order) + [
            'post_type' => $type,
            'post_status' => 'publish',
            'posts_per_page' => max(1, min($limit, self::MOST)),
            'no_found_rows' => true,
        ]);

        return self::from($query);
    }

    /**
     * The entries on this page of an archive, and where the pages around it are. The order and the number come from
     * site.json, because WordPress has asked the database long before a template shows.
     *
     * @return array{list<Entry>, array{number: int, count: int, previous: ?string, next: ?string}}
     */
    public static function archive(string $type): array
    {
        $query = $GLOBALS['wp_query'] ?? null;
        if (!$query instanceof \WP_Query || !self::isArchive($query, $type)) {
            $about = Site::archives()[$type] ?? null;
            $entries = Site::isPreview() && $about !== null ? self::all($type, $about['order'], $about['limit']) : [];

            return [$entries, ['number' => 1, 'count' => 1, 'previous' => null, 'next' => null]];
        }
        $number = max(1, (int) $query->get('paged'));
        $count = max(1, (int) $query->max_num_pages);

        return [self::from($query), [
            'number' => $number,
            'count' => $count,
            'previous' => $number > 1 ? get_pagenum_link($number - 1, false) : null,
            'next' => $number < $count ? get_pagenum_link($number + 1, false) : null,
        ]];
    }

    /** pre_get_posts: an archive page asks for what its template shows. */
    public static function prepareArchive(\WP_Query $query): void
    {
        if (is_admin() || !$query->is_main_query() || $query->is_feed()) {
            return;
        }
        foreach (Site::archives() as $type => $about) {
            if (self::isArchive($query, $type)) {
                foreach (self::ordered($about['order']) + ['posts_per_page' => $about['limit']] as $name => $value) {
                    $query->set($name, $value);
                }
            }
        }
    }

    /**
     * posts_clauses: entries without a value come last, both ways round, and equal ones go by their slug. WordPress's own
     * way to order by a field leaves out the entries that don't have it.
     *
     * @param array<string, string> $clauses
     * @return array<string, string>
     */
    public static function orderBy(array $clauses, \WP_Query $query): array
    {
        global $wpdb;
        $order = $query->get(self::ORDER);
        if (!is_string($order) || $order === '') {
            return $clauses;
        }
        $way = str_starts_with($order, '-') ? 'DESC' : 'ASC';
        $name = ltrim($order, '-');
        $by = match ($name) {
            'date' => "{$wpdb->posts}.post_date {$way}",
            'title' => "{$wpdb->posts}.post_title = '', {$wpdb->posts}.post_title {$way}",
            default => self::byField($name, (string) $query->get('post_type'), $way),
        };
        $clauses['orderby'] = "{$by}, {$wpdb->posts}.post_name ASC";

        return $clauses;
    }

    private static function byField(string $name, string $type, string $way): string
    {
        global $wpdb;
        $field = Metabox::fieldFor('post', $type, $name);
        $key = $field === null ? '_taw_' . $name : Metabox::metaKeyOf($field);
        $value = (string) $wpdb->prepare(
            "NULLIF((SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = {$wpdb->posts}.ID AND meta_key = %s LIMIT 1), '')",
            $key
        );
        $sorted = ($field['type'] ?? '') === 'number' ? "({$value} + 0)" : $value;

        return "{$value} IS NULL, {$sorted} {$way}";
    }

    /** @return array<string, mixed> */
    private static function ordered(string $order): array
    {
        add_filter('posts_clauses', [self::class, 'orderBy'], 10, 2);

        return [self::ORDER => $order, 'ignore_sticky_posts' => true];
    }

    /** The archive of `post` is the page the site chose for its posts. */
    private static function isArchive(\WP_Query $query, string $type): bool
    {
        return $type === 'post' ? $query->is_home() : $query->is_post_type_archive($type);
    }

    /** @return list<Entry> */
    private static function from(\WP_Query $query): array
    {
        update_post_thumbnail_cache($query);

        return array_values(array_map(
            static fn (\WP_Post $post): Entry => new Entry($post),
            array_filter($query->posts, static fn (mixed $post): bool => $post instanceof \WP_Post)
        ));
    }
}
