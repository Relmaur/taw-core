<?php

declare(strict_types=1);

namespace TAW\Tests\Unit\Core\Studio;

use Brain\Monkey\Functions;
use TAW\Core\Studio\Entries;
use TAW\Core\Studio\Pages;
use TAW\Core\Studio\Site;
use TAW\Tests\TestCase;

final class PagesTest extends TestCase
{
    private string $theme;

    protected function setUp(): void
    {
        parent::setUp();
        Site::resetForTests();
        $this->theme = sys_get_temp_dir() . '/taw-studio-' . getmypid() . '-' . bin2hex(random_bytes(3));
        mkdir($this->theme . '/src/studio', 0777, true);
        Functions\when('get_template_directory')->justReturn($this->theme);
        Functions\when('add_editor_style')->justReturn(null);
        Functions\when('wp_is_block_theme')->justReturn(true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->theme));
        Site::resetForTests();
        parent::tearDown();
    }

    private function site(string $json): void
    {
        file_put_contents($this->theme . '/' . Site::FILE, $json);
    }

    public function test_a_theme_without_studio_gets_no_hooks(): void
    {
        Site::boot();
        $this->assertFalse(has_action('pre_get_posts'));
        $this->assertFalse(has_action('admin_notices'));

        $this->site('{"format": 1}');
        Site::boot();
        $this->assertNotFalse(has_action('pre_get_posts', [Entries::class, 'prepareArchive']));
        $this->assertNotFalse(has_action('admin_notices', [Pages::class, 'notice']));
    }

    public function test_a_classic_theme_gets_its_blocks_and_keeps_its_own_pages_as_they_are(): void
    {
        $this->site('{"format": 1}');
        file_put_contents($this->theme . '/src/studio/theme.css', ':root {}');
        mkdir($this->theme . '/Blocks/Studio/hero', 0777, true);
        mkdir($this->theme . '/Blocks/Hero', 0777, true);
        file_put_contents($this->theme . '/Blocks/Studio/hero/block.json', '{}');
        file_put_contents($this->theme . '/Blocks/Hero/Hero.php', '<?php');
        Functions\when('wp_is_block_theme')->justReturn(false);
        Functions\when('get_template_directory_uri')->justReturn('https://example.com/theme');
        Functions\when('wp_style_is')->justReturn(true);
        Functions\when('is_admin')->justReturn(false);
        Functions\expect('wp_register_style')->once();
        Functions\expect('register_block_type_from_metadata')->once()->with($this->theme . '/Blocks/Studio/hero/block.json');

        Site::boot();
        $this->assertFalse(has_action('template_redirect', [Site::class, 'styles']));
        $this->assertFalse(has_action('wp_enqueue_scripts', [Site::class, 'keepBodyMargin']));
        $this->assertNotFalse(has_action('template_redirect', [Site::class, 'hideEntries']));
    }

    public function test_site_json(): void
    {
        $this->site('{"pages": {"about": "About us"}, "archives": {"book": {"order": "title", "limit": 5000}, "event": {}}, "no_page": ["event", 7]}');
        $this->assertSame(['event'], Site::withoutPage());
        $this->assertSame(['about' => 'About us'], Site::pages());
        $this->assertSame(['book' => ['order' => 'title', 'limit' => 200], 'event' => ['order' => '-date', 'limit' => 10]], Site::archives());
    }

    public function test_only_the_body_margin_is_taken_out_of_wordpress_styles(): void
    {
        $styles = (object) ['registered' => ['global-styles' => (object) ['extra' => [
            'after' => [':root{--a: 1}:where(body) { margin: 0; }.b{color:red}'],
        ]]]];
        Functions\when('wp_styles')->justReturn($styles);
        Site::keepBodyMargin();
        $this->assertSame([':root{--a: 1}.b{color:red}'], $styles->registered['global-styles']->extra['after']);

        // A site may leave them out altogether.
        $styles->registered = [];
        Site::keepBodyMargin();
        $this->assertSame([], $styles->registered);
    }

    public function test_a_broken_site_json_is_an_empty_one(): void
    {
        $this->site('{"pages": ');
        $this->assertSame([[], []], [Site::pages(), Site::archives()]);
    }

    public function test_an_image_at_the_address_is_not_the_page(): void
    {
        $this->site('{"pages": {"about": "About us", "contact": "Contact", "team": "Team"}}');
        Functions\when('get_page_by_path')->alias(static fn (string $slug): ?\WP_Post => match ($slug) {
            'about' => new \WP_Post(['post_type' => 'page']),
            'contact' => new \WP_Post(['post_type' => 'attachment']),
            default => null,
        });
        $this->assertSame(['contact' => 'Contact', 'team' => 'Team'], Pages::missing());
    }

    public function test_a_page_that_got_another_address_is_taken_back(): void
    {
        $this->site('{"pages": {"contact": "Contact", "team": "Team"}}');
        Functions\when('__')->returnArg();
        Functions\when('is_wp_error')->justReturn(false);
        Functions\when('wp_slash')->returnArg();
        Functions\when('get_page_by_path')->justReturn(null);
        Functions\when('wp_insert_post')->alias(static fn (array $post): int => $post['post_name'] === 'contact' ? 7 : 8);
        Functions\when('get_post_field')->alias(static fn (string $field, int $id): string => $id === 7 ? 'contact-2' : 'team');
        Functions\expect('wp_delete_post')->once()->with(7, true);

        $this->assertSame(['contact'], array_keys(Pages::create()));
    }
}
