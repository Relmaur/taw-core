<?php

declare(strict_types=1);

namespace TAW\Core\Studio;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * What expressions in a .taw file mean: `if`, `==`, `book.title`. The engine's src/value.rs says the same for
 * static sites, so a change here belongs there too.
 *
 * Values are null, string, int, float, bool, Day, Html, Entry, and arrays: lists, rows, images
 * (`src`, `alt`) and links (`url`, `label`, `new_tab`).
 */
final class Val
{
    /** Whether a condition holds for it. Zero is a value; an empty text, list or link isn't. */
    public static function has(mixed $value): bool
    {
        if ($value instanceof Html) {
            return trim($value->html) !== '';
        }
        if (is_array($value)) {
            foreach (['url', 'src'] as $key) {
                if (array_key_exists($key, $value) && !self::has($value[$key])) {
                    return false;
                }
            }

            return $value !== [];
        }

        return $value !== null && $value !== '' && $value !== false;
    }

    /** `book.link.url`: what isn't there is null. */
    public static function get(mixed $value, string ...$names): mixed
    {
        foreach ($names as $name) {
            $value = match (true) {
                $value instanceof Entry => $value->get($name),
                is_array($value) => $value[$name] ?? null,
                default => null,
            };
        }

        return $value;
    }

    /**
     * What a loop goes through.
     *
     * @return list<mixed>
     */
    public static function items(mixed $value): array
    {
        return is_array($value) && array_is_list($value) ? $value : [];
    }

    /**
     * Compares two values. Only numbers with numbers, and days with days, have an order.
     *
     * @param '=='|'!='|'<'|'<='|'>'|'>=' $operator
     */
    public static function is(mixed $left, string $operator, mixed $right): bool
    {
        if ($operator === '==' || $operator === '!=') {
            return self::same($left, $right) === ($operator === '==');
        }
        $order = match (true) {
            self::isNumber($left) && self::isNumber($right) => $left <=> $right,
            $left instanceof Day && $right instanceof Day => strcmp($left->iso, $right->iso),
            default => null,
        };

        return $order !== null && match ($operator) {
            '<' => $order < 0,
            '<=' => $order <= 0,
            '>' => $order > 0,
            '>=' => $order >= 0,
        };
    }

    private static function same(mixed $left, mixed $right): bool
    {
        if (self::isNumber($left) && self::isNumber($right)) {
            return (float) $left === (float) $right;
        }
        if ($left instanceof Day && $right instanceof Day) {
            return $left->iso === $right->iso;
        }
        if ($left instanceof Html && $right instanceof Html) {
            return $left->html === $right->html;
        }

        // No text and empty text are the same to a reader, and so are no answer and false. Zero is a number.
        return $left === $right || (!self::has($left) && !self::has($right));
    }

    private static function isNumber(mixed $value): bool
    {
        return is_int($value) || is_float($value);
    }
}
