<?php

declare(strict_types=1);

namespace TAW\Core\Studio;

use TAW\Core\Log\Logger;
use TAW\Helpers\Framework;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Prints values into a page. Everything a generated file prints goes through here.
 */
final class Out
{
    /** Where an address may lead. Anything else could run code, as `javascript:` does. */
    private const SCHEMES = ['http', 'https', 'mailto', 'tel'];

    /** These say "false", like every aria- and data- attribute. Others are left out when it is false. */
    private const SAYS_FALSE = ['contenteditable', 'draggable', 'spellcheck'];

    private const ANYWHERE = ['lang' => true, 'dir' => true];

    /** Rich text (TAW Studio ADR-0009, section 7): element => its attributes. The engine's src/rich_text.rs has the same. */
    private const RICH_TEXT = [
        'p' => [], 'br' => [], 'h2' => [], 'h3' => [], 'h4' => [], 'h5' => [], 'h6' => [], 'ul' => [], 'li' => [],
        'blockquote' => [], 'cite' => [], 'q' => [], 'strong' => [], 'b' => [], 'em' => [], 'i' => [], 'u' => [], 's' => [],
        'small' => [], 'mark' => [], 'sub' => [], 'sup' => [], 'code' => [], 'kbd' => [], 'pre' => [], 'hr' => [],
        'figure' => [], 'figcaption' => [], 'table' => [], 'caption' => [], 'thead' => [], 'tbody' => [], 'tr' => [],
        'ol' => ['start' => true],
        'abbr' => ['title' => true],
        'a' => ['href' => true, 'title' => true, 'target' => true],
        'img' => ['src' => true, 'alt' => true, 'width' => true, 'height' => true],
        'th' => ['colspan' => true, 'rowspan' => true, 'scope' => true],
        'td' => ['colspan' => true, 'rowspan' => true, 'scope' => true],
    ];

    /** A value between tags. */
    public static function text(mixed $value): string
    {
        return $value instanceof Html ? self::html($value) : self::escaped(self::plain($value), ENT_NOQUOTES);
    }

    /** A value inside a quoted attribute, alone or next to text. */
    public static function attr(mixed $value): string
    {
        return self::escaped(self::plain($value), ENT_QUOTES);
    }

    /** An attribute whose whole value is one expression. False leaves it out, unless it is one that says "false". */
    public static function attribute(string $name, mixed $value): string
    {
        $says = str_starts_with($name, 'aria-') || str_starts_with($name, 'data-') || in_array($name, self::SAYS_FALSE, true);

        if ($value === false && !$says) {
            return '';
        }

        return ' ' . $name . '="' . (strtolower($name) === 'datetime' ? self::iso($value) : self::attr($value)) . '"';
    }

    /** The same for an address, like `href`. */
    public static function address(string $name, mixed $value): string
    {
        return $value === false ? '' : ' ' . $name . '="' . self::url($value) . '"';
    }

    /** An attribute that is there or not, like `disabled`. */
    public static function flag(string $name, mixed $value): string
    {
        return Val::has($value) ? ' ' . $name : '';
    }

    /** A date for `datetime`, in the one form HTML knows. */
    public static function iso(mixed $value): string
    {
        return $value instanceof Day ? $value->iso : self::attr($value);
    }

    /**
     * An address, from one or more parts, for a quoted attribute. It is judged as a whole: two harmless parts can make
     * a harmful one. An unsafe address prints as nothing, and is logged.
     */
    public static function url(mixed ...$parts): string
    {
        $url = implode('', array_map([self::class, 'plain'], $parts));
        if (!self::isSafe($url)) {
            self::log('studio.unsafe_url', 'An address that could run code was left out.', $url);

            return '';
        }

        return self::escaped(self::located($url), ENT_QUOTES);
    }

    /** `srcset`: addresses with a width or a density after each. */
    public static function srcset(mixed ...$parts): string
    {
        $set = implode('', array_map([self::class, 'plain'], $parts));
        // An address may hold commas. One that separates has a space after it, or follows a descriptor.
        $sources = preg_split('/,\s+|(?<=[0-9][wx]),/', trim($set)) ?: [];
        $sources = array_map(static function (string $source): string {
            [$url, $size] = [...(preg_split('/\s+/', trim($source), 2) ?: []), '', ''];

            return self::isSafe($url) ? trim(self::located($url) . ' ' . $size) : '';
        }, $sources);

        return self::escaped(implode(', ', array_filter($sources)), ENT_QUOTES);
    }

    /** Rich text. Only what ADR-0009 allows gets through, whoever wrote it. */
    public static function html(?Html $value): string
    {
        if ($value === null || $value->isContent) {
            return $value === null ? '' : $value->html;
        }
        $allowed = array_map(static fn (array $attributes): array => $attributes + self::ANYWHERE, self::RICH_TEXT);
        $html = trim(wp_kses($value->html, $allowed, self::SCHEMES));
        // The same places as in the rest of the page: `/about/` and `/assets/…`.
        $tags = new \WP_HTML_Tag_Processor($html);
        while ($tags->next_tag()) {
            foreach (['href', 'src'] as $name) {
                $url = $tags->get_attribute($name);
                if (is_string($url) && self::located($url) !== $url) {
                    $tags->set_attribute($name, self::located($url));
                }
            }
        }

        return $tags->get_updated_html();
    }

    /** A value as plain text, not escaped. */
    public static function plain(mixed $value): string
    {
        return match (true) {
            is_string($value) => $value,
            is_int($value) => (string) $value,
            is_float($value) => self::number($value),
            is_bool($value) => $value ? 'true' : 'false',
            $value instanceof Day => $value->text(),
            $value instanceof Html => html_entity_decode(wp_strip_all_tags($value->html), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            default => '',
        };
    }

    public static function isSafe(string $url): bool
    {
        // Browsers drop these inside an address, so "java\nscript:" would still run.
        if (preg_match('/[\x00-\x1F\x7F]|\xC2[\x80-\x9F]/', $url) === 1) {
            return false;
        }
        $end = strcspn($url = trim($url), ':/?#');

        return ($url[$end] ?? '') !== ':' || in_array(strtolower(substr($url, 0, $end)), self::SCHEMES, true);
    }

    /** Addresses in the source start at the site's root. A site can sit in a subfolder, and assets sit in the theme. */
    private static function located(string $url): string
    {
        if (!str_starts_with($url, '/') || str_starts_with($url, '//')) {
            return $url;
        }

        return str_starts_with($url, '/assets/')
            ? Framework::themeUrl() . '/' . Site::ASSETS . substr($url, strlen('/assets'))
            : home_url($url);
    }

    /** As short as possible, without exponents: 29, 1.5. */
    private static function number(float $value): string
    {
        if (!is_finite($value)) {
            return '';
        }
        $text = (string) json_encode($value + 0.0, JSON_THROW_ON_ERROR);

        return preg_match('/e/i', $text) === 1 ? rtrim(rtrim(number_format($value, 20, '.', ''), '0'), '.') : preg_replace('/\.0$/', '', $text) ?? $text;
    }

    private static function escaped(string $text, int $quotes): string
    {
        return htmlspecialchars($text, $quotes | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }

    /** Once a day for each problem: a page can be seen thousands of times. */
    public static function log(string $code, string $message, string $about): void
    {
        $key = 'taw_studio_' . md5($code . $about);
        if (get_transient($key) === false) {
            set_transient($key, 1, DAY_IN_SECONDS);
            // Without the part after "?", which can hold what a visitor typed.
            $page = strtok((string) ($_SERVER['REQUEST_URI'] ?? ''), '?');
            Logger::warning($code, $message, ['value' => mb_substr($about, 0, 200), 'page' => (string) $page]);
        }
    }
}
