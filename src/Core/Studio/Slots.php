<?php

declare(strict_types=1);

namespace TAW\Core\Studio;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * What a component was given between its tags: a function for each slot, that prints it.
 */
final class Slots
{
    /** @param array<string, \Closure(): void> $filled */
    public function __construct(private readonly array $filled = [])
    {
    }

    /** In render.php, from `$block`. WordPress passes a block of its own there, and that one fills nothing. */
    public static function of(mixed $block): self
    {
        return $block instanceof self ? $block : new self();
    }

    /**
     * Prints a slot. False when nothing was given, so that the component can show what it has instead.
     *
     * @param bool $isVerbatim inside <pre>, where the space around it shows
     */
    public function show(string $name = 'default', bool $isVerbatim = false): bool
    {
        if (!isset($this->filled[$name])) {
            return false;
        }
        ob_start();
        try {
            $this->filled[$name]();
        } finally {
            $html = (string) ob_get_clean();
        }
        echo $isVerbatim ? $html : trim($html);

        return true;
    }
}
