<?php

declare(strict_types=1);

namespace TAW\Core\Studio;

use TAW\Core\Fields\PostFields;
use TAW\Core\Fields\Row;
use TAW\Core\Fields\Value;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * One entry of a collection, as a .taw file sees it: `title`, `slug`, `url`, `date`, `excerpt`, `image`, `body`, and
 * its fields. Each is read when it is asked for.
 */
final class Entry
{
    /** @var array<int, true> Entries whose body is being shown. A body can hold a block that lists entries, this one too. */
    private static array $open = [];

    private readonly PostFields $fields;

    public function __construct(public readonly \WP_Post $post)
    {
        $this->fields = new PostFields($post);
    }

    /**
     * The entry this page is about. While a template is edited there is none, so the preview shows the latest.
     */
    public static function current(string $type): ?self
    {
        $post = get_queried_object();
        if ($post instanceof \WP_Post && $post->post_type === $type) {
            return new self($post);
        }

        return Site::isPreview() ? Entries::all($type, '-date', 1)[0] ?? null : null;
    }

    public function get(string $name): mixed
    {
        // Behind a password only what WordPress shows too: the title, and the form in place of the body.
        if (post_password_required($this->post) && !in_array($name, ['title', 'slug', 'url', 'date', 'body'], true)) {
            return null;
        }

        return match ($name) {
            'title' => html_entity_decode(wp_strip_all_tags($this->post->post_title), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            'slug' => rawurldecode($this->post->post_name),
            'url' => $this->url(),
            'date' => Day::from($this->post->post_date),
            'excerpt' => html_entity_decode(wp_strip_all_tags($this->post->post_excerpt), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            'image' => self::image((int) get_post_thumbnail_id($this->post)),
            'body' => $this->body(),
            default => self::read($this->fields->field($name)),
        };
    }

    private function url(): string
    {
        if (is_post_type_viewable($this->post->post_type) && !in_array($this->post->post_type, Site::withoutPage(), true)) {
            return (string) get_permalink($this->post);
        }
        Out::log('studio.no_page', 'These entries have no page of their own, so the link to them is empty.', $this->post->post_type);

        return '';
    }

    private function body(): ?Html
    {
        $id = $this->post->ID;
        if (isset(self::$open[$id])) {
            return null;
        }
        $before = $GLOBALS['post'] ?? null;
        self::$open[$id] = true;
        try {
            // Blocks and plugins in the body ask WordPress for the current post.
            $GLOBALS['post'] = $this->post;
            setup_postdata($this->post);
            $html = (string) apply_filters('the_content', get_the_content(null, false, $this->post));
        } finally {
            unset(self::$open[$id]);
            $GLOBALS['post'] = $before;
            if ($before instanceof \WP_Post) {
                setup_postdata($before);
            }
        }

        return new Html(str_replace(']]>', ']]&gt;', $html), true);
    }

    /** A field's value, as the kind it has in the .taw file. */
    private static function read(Value $value): mixed
    {
        return match ($value->type()) {
            'number', 'range' => is_numeric($value->raw()) ? $value->raw() + 0 : null,
            'checkbox' => $value->bool(),
            'datepicker' => Day::from($value->raw()),
            // The editor saves paragraphs as empty lines.
            'wysiwyg' => $value->text() === '' ? null : new Html(wpautop($value->text())),
            'image' => self::image($value->image()->id()),
            'link' => $value->link()->exists()
                ? ['url' => $value->link()->url(), 'label' => $value->link()->label(), 'new_tab' => $value->link()->newTab()]
                : null,
            'repeater' => self::rows($value),
            default => $value->text(),
        };
    }

    /**
     * A list of plain values is saved as rows with one field, `value` (TAW Studio ADR-0010).
     *
     * @return list<mixed>
     */
    private static function rows(Value $value): array
    {
        $names = array_column((array) ($value->config()['fields'] ?? []), 'id');

        return array_map(static function (Row $row) use ($names): mixed {
            if ($names === ['value']) {
                return self::read($row->field('value'));
            }

            return array_combine($names, array_map(static fn (string $name): mixed => self::read($row->field($name)), $names));
        }, $value->rows()->all());
    }

    /** @return array{src: string, alt: string}|null */
    private static function image(int $id): ?array
    {
        $src = $id > 0 ? wp_get_attachment_image_url($id, 'full') : false;

        return $src === false ? null : ['src' => $src, 'alt' => (string) get_post_meta($id, '_wp_attachment_image_alt', true)];
    }
}
