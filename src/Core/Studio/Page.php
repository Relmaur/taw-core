<?php

declare(strict_types=1);

namespace TAW\Core\Studio;

use TAW\Support\ViteLoader;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * A whole page in a classic theme, where a block theme has WordPress's template canvas. The generated templates call it:
 * `Page::show('taw-theme/studio-page--about');`
 */
final class Page
{
    public static function show(string $block): void
    {
        // The project has its own look. The theme's reset would change every element.
        ViteLoader::leaveOutThemeAssets();
        Site::styles();
        // Once after wp_enqueue_scripts, and once after the footer, where classic themes get WordPress's styles.
        add_action('wp_enqueue_scripts', [Site::class, 'keepBodyMargin'], 20);
        add_action('wp_footer', [Site::class, 'keepBodyMargin'], 2);

        // Before <head>, which needs the title and the styles.
        $page = Component::render($block);
        ?>
<!doctype html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="<?php bloginfo('charset'); ?>">
<meta name="viewport" content="width=device-width, initial-scale=1">
<?php wp_head(); ?>
</head>
<body <?php body_class(); ?>>
<?php wp_body_open(); ?>
<?php echo $page, "\n"; // Escaped where it was made, by Out.?>
<?php wp_footer(); ?>
</body>
</html>
        <?php
    }
}
