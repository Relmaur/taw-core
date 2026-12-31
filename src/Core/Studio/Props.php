<?php

declare(strict_types=1);

namespace TAW\Core\Studio;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * A component's props, each as the kind it has. They come from another component as values, or from the block
 * editor as what JSON can hold. What was left empty takes the default.
 */
final class Props
{
    /** @param array<string, mixed> $given */
    public static function text(array $given, string $name, string $default = ''): string
    {
        $value = $given[$name] ?? '';

        return is_scalar($value) && !is_bool($value) && (string) $value !== '' ? (string) $value : $default;
    }

    /**
     * @param array<string, mixed> $given
     * @param list<string>         $options
     */
    public static function choice(array $given, string $name, array $options, string $default = ''): string
    {
        $value = self::text($given, $name, $default);

        return in_array($value, $options, true) ? $value : $default;
    }

    /** @param array<string, mixed> $given */
    public static function number(array $given, string $name, int|float|null $default = null): int|float|null
    {
        return self::toNumber($given[$name] ?? null) ?? $default;
    }

    /**
     * "No" is an answer, so only a missing one takes the default.
     *
     * @param array<string, mixed> $given
     */
    public static function flag(array $given, string $name, bool $default = false): bool
    {
        return is_bool($given[$name] ?? null) ? $given[$name] : $default;
    }

    /** @param array<string, mixed> $given */
    public static function day(array $given, string $name, ?string $default = null): ?Day
    {
        return Day::from($given[$name] ?? null) ?? Day::from($default);
    }

    /** @param array<string, mixed> $given */
    public static function html(array $given, string $name, string $default = ''): ?Html
    {
        return self::toHtml($given[$name] ?? null) ?? self::toHtml($default);
    }

    /**
     * @param array<string, mixed>              $given
     * @param array{src: string, alt: string}|null $default
     * @return array{src: string, alt: string}|null
     */
    public static function image(array $given, string $name, ?array $default = null): ?array
    {
        return self::toImage($given[$name] ?? null) ?? $default;
    }

    /**
     * @param array<string, mixed>                                 $given
     * @param array{url: string, label: string, new_tab: bool}|null $default
     * @return array{url: string, label: string, new_tab: bool}|null
     */
    public static function link(array $given, string $name, ?array $default = null): ?array
    {
        return self::toLink($given[$name] ?? null) ?? $default;
    }

    /**
     * A list. `$kind` is that of its items, or the kind of each field when they are rows.
     *
     * @param array<string, mixed>              $given
     * @param string|array<string, mixed>       $kind
     * @param list<mixed>                       $default
     * @return list<mixed>
     */
    public static function items(array $given, string $name, string|array $kind = 'text', array $default = []): array
    {
        $items = Val::items($given[$name] ?? null);

        return array_map(static fn (mixed $item): mixed => self::fit($item, $kind), $items === [] ? $default : $items);
    }

    /**
     * A value as this kind has it. `[$kind]` is a list of that kind, and names with kinds are a row.
     *
     * @param string|array<int|string, mixed> $kind
     */
    public static function fit(mixed $value, string|array $kind): mixed
    {
        if (is_array($kind)) {
            if (array_is_list($kind)) {
                return self::items(['items' => $value], 'items', $kind[0] ?? 'text');
            }
            $row = is_array($value) ? $value : [];
            foreach ($kind as $name => $of) {
                $row[$name] = self::fit($row[$name] ?? null, $of);
            }

            return $row;
        }

        return match ($kind) {
            'number' => self::toNumber($value),
            'boolean' => $value === true,
            'date' => Day::from($value),
            'richtext' => self::toHtml($value),
            'image' => self::toImage($value),
            'link' => self::toLink($value),
            default => is_scalar($value) && !is_bool($value) ? (string) $value : '',
        };
    }

    private static function toNumber(mixed $value): int|float|null
    {
        return match (true) {
            is_int($value), is_float($value) => $value,
            is_string($value) && is_numeric($value) => $value + 0,
            default => null,
        };
    }

    private static function toHtml(mixed $value): ?Html
    {
        $html = is_string($value) ? new Html($value) : $value;

        return $html instanceof Html && Val::has($html) ? $html : null;
    }

    /** @return array{src: string, alt: string}|null */
    private static function toImage(mixed $value): ?array
    {
        $src = Val::get($value, 'src');

        return is_string($src) && $src !== '' ? ['src' => $src, 'alt' => self::text((array) $value, 'alt')] : null;
    }

    /** @return array{url: string, label: string, new_tab: bool}|null */
    private static function toLink(mixed $value): ?array
    {
        $url = Val::get($value, 'url');
        if (!is_string($url) || $url === '') {
            return null;
        }

        return ['url' => $url, 'label' => self::text((array) $value, 'label'), 'new_tab' => ((array) $value)['new_tab'] ?? false ? true : false];
    }
}
