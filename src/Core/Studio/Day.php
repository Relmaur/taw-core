<?php

declare(strict_types=1);

namespace TAW\Core\Studio;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * A date without a time. Prints the way the site writes dates.
 */
final class Day
{
    private function __construct(public readonly string $iso)
    {
    }

    /** From `2026-12-28`, or a longer date that starts like it. Null when it isn't a real day. */
    public static function from(mixed $value): ?self
    {
        if ($value instanceof self) {
            return $value;
        }
        if (!is_string($value) || preg_match('/^(\d{4})-(\d{2})-(\d{2})(?!\d)/', $value, $part) !== 1) {
            return null;
        }

        return checkdate((int) $part[2], (int) $part[3], (int) $part[1]) ? new self("{$part[1]}-{$part[2]}-{$part[3]}") : null;
    }

    public function text(): string
    {
        // Noon in the site's own time zone, so no zone can turn it into the day before.
        $noon = new \DateTimeImmutable($this->iso . ' 12:00', wp_timezone());

        return (string) wp_date((string) get_option('date_format'), $noon->getTimestamp());
    }
}
