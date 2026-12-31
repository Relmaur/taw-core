<?php

declare(strict_types=1);

namespace TAW\Core\Studio;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Shows a component inside a page or another component, with its styles and script.
 *
 * It doesn't go through WordPress's own render_block(), which checks attributes against what JSON can hold and drops the
 * rest. A page passes entries and rich text.
 */
final class Component
{
    /**
     * @param string                          $name  the block's name, `taw-gutenberg/studio-hero`
     * @param array<string, mixed>            $props
     * @param array<string, \Closure(): void> $slots
     */
    public static function render(string $name, array $props = [], array $slots = []): string
    {
        $type = \WP_Block_Type_Registry::get_instance()->get_registered($name);
        if ($type === null || $type->render_callback === null) {
            Out::log('studio.no_component', 'A component is missing from the theme. Compile the project again.', $name);

            return '';
        }
        array_map('wp_enqueue_style', [...$type->style_handles, ...$type->view_style_handles]);
        array_map('wp_enqueue_script', [...$type->script_handles, ...$type->view_script_handles]);

        // The file's last line break isn't the component's: next to text it would show as a space.
        return trim((string) ($type->render_callback)($props, '', new Slots($slots)));
    }
}
