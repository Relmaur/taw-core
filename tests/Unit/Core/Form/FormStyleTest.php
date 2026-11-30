<?php

declare(strict_types=1);

namespace TAW\Tests\Unit\Core\Form;

use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use TAW\Core\Form\Form;
use TAW\Tests\TestCase;

/**
 * form.css can load without blocking rendering, opt-in (`taw_form_css_async`,
 * issues #186/#188): it stays in <head>, where the themes' own form styles
 * rely on it, and it's off by default because the blocking link hides gaps in
 * the themes' critical CSS (on by default in 1.93.3: desktop CLS ~1.0).
 */
final class FormStyleTest extends TestCase
{
    private const TAG = "<link rel='stylesheet' id='taw-form-css' href='https://example.test/form.css?ver=1' media='all' />\n";

    protected function setUp(): void
    {
        parent::setUp();
        Functions\when('esc_url')->returnArg();
    }

    protected function tearDown(): void
    {
        $this->addToAssertionCount(\Mockery::getContainer()->mockery_getExpectationCount());
        parent::tearDown();
    }

    public function test_by_default_the_plain_link_stays(): void
    {
        $this->assertSame(self::TAG, Form::asyncStyleTag(self::TAG, 'taw-form'));
    }

    public function test_the_form_stylesheet_loads_without_blocking_rendering_when_asked(): void
    {
        Filters\expectApplied('taw_form_css_async')->andReturn(true);

        $html = Form::asyncStyleTag(self::TAG, 'taw-form');

        $this->assertStringContainsString('<link rel="stylesheet" id="taw-form-css" href="https://example.test/form.css?ver=1" media="print" onload="this.media=\'all\'">', $html);
        $this->assertStringContainsString('<noscript><link rel="stylesheet" id="taw-form-css" href="https://example.test/form.css?ver=1"></noscript>', $html);
    }

    public function test_the_href_a_cache_plugin_rewrote_is_kept(): void
    {
        Filters\expectApplied('taw_form_css_async')->andReturn(true);
        $tag = str_replace('https://example.test/form.css?ver=1', 'https://cdn.example/hb/08a2e70c.css', self::TAG);

        $this->assertStringContainsString('href="https://cdn.example/hb/08a2e70c.css" media="print"', Form::asyncStyleTag($tag, 'taw-form'));
    }

    public function test_other_stylesheets_and_already_async_tags_are_left_alone(): void
    {
        $this->assertSame(self::TAG, Form::asyncStyleTag(self::TAG, 'theme-app-style'));

        $async = '<link rel="stylesheet" id="taw-form-css" href="x.css" media="print" onload="this.media=\'all\'">';
        $this->assertSame($async, Form::asyncStyleTag($async, 'taw-form'), "a theme's own async filter ran first");
    }

    public function test_many_forms_hook_it_once(): void
    {
        (new \ReflectionProperty(Form::class, 'styleHooked'))->setValue(null, false);

        Actions\expectAdded('wp_enqueue_scripts')->once();
        Filters\expectAdded('style_loader_tag')->once();

        Form::register(['id' => 'style_once_a']);
        Form::register(['id' => 'style_once_b']);
    }

    /* ── taw_form_css_enqueue (v1.107.0) ──────────────────────────────── */

    /** The wp_enqueue_scripts callback the first form hooks. */
    private function enqueueCallback(): callable
    {
        (new \ReflectionProperty(Form::class, 'styleHooked'))->setValue(null, false);
        $callback = null;
        Actions\expectAdded('wp_enqueue_scripts')->once()->whenHappen(static function (callable $cb) use (&$callback): void {
            $callback = $cb;
        });
        Functions\when('add_filter')->justReturn(true);
        Form::register(['id' => 'style_enqueue_' . bin2hex(random_bytes(3))]);
        $this->assertIsCallable($callback);

        return $callback;
    }

    public function test_by_default_every_page_enqueues_it_as_before(): void
    {
        Functions\expect('wp_enqueue_style')->once()->with('taw-form', \Mockery::type('string'), [], \Mockery::any());
        $this->stubPackageUrl();

        ($this->enqueueCallback())();
    }

    public function test_a_theme_keeps_it_off_a_page_without_a_form(): void
    {
        $callback = $this->enqueueCallback();
        Filters\expectApplied('taw_form_css_enqueue')->once()->with(true)->andReturn(false);
        Functions\expect('wp_enqueue_style')->never();

        $callback();
    }

    public function test_a_form_on_a_page_told_it_has_none_prints_its_stylesheet_before_itself(): void
    {
        $this->stubRender(['wp_enqueue_scripts', 'wp_head']);
        Functions\when('wp_style_is')->justReturn(false);
        Functions\expect('wp_enqueue_style')->once();
        Functions\expect('wp_print_styles')->once()->with(['taw-form'])->andReturnUsing(static function (): array {
            echo self::TAG;
            return ['taw-form'];
        });

        $html = $this->renderForm();

        $this->assertStringStartsWith(self::TAG . '<form', $html, 'the link comes before the form, so it never shows unstyled');
    }

    public function test_the_late_link_blocks_even_with_the_async_filter_on(): void
    {
        $this->stubRender(['wp_enqueue_scripts', 'wp_head']);
        Functions\when('wp_style_is')->justReturn(false);
        Functions\when('wp_enqueue_style')->justReturn(null);
        Functions\when('apply_filters')->alias(static fn (string $hook, $value = null) => $hook === 'taw_form_css_async' ? true : $value);
        Functions\when('wp_print_styles')->alias(static function (): array {
            echo Form::asyncStyleTag(self::TAG, 'taw-form');
            return ['taw-form'];
        });

        $this->assertStringStartsWith(self::TAG . '<form', $this->renderForm());
        $this->assertStringContainsString('media="print"', Form::asyncStyleTag(self::TAG, 'taw-form'), 'in the head it stays async');
    }

    public function test_before_the_head_it_is_only_enqueued(): void
    {
        $this->stubRender(['wp_enqueue_scripts']);
        Functions\when('wp_style_is')->justReturn(false);
        Functions\expect('wp_enqueue_style')->once();
        Functions\expect('wp_print_styles')->never();

        $this->assertStringStartsWith('<form', $this->renderForm());
    }

    public function test_an_enqueued_or_printed_stylesheet_is_left_alone(): void
    {
        $this->stubRender(['wp_enqueue_scripts', 'wp_head']);
        Functions\when('wp_style_is')->alias(static fn (string $handle, string $list) => $list === 'enqueued');
        Functions\expect('wp_enqueue_style')->never();
        Functions\expect('wp_print_styles')->never();

        $this->assertStringStartsWith('<form', $this->renderForm(), 'a site that does nothing sees no change');
    }

    public function test_outside_a_front_end_page_nothing_is_added(): void
    {
        $this->stubRender([]); // an admin screen or a REST preview: wp_enqueue_scripts never ran
        Functions\when('wp_style_is')->justReturn(false);
        Functions\expect('wp_enqueue_style')->never();
        Functions\expect('wp_print_styles')->never();

        $this->renderForm();
    }

    /** Framework::url() as a theme with taw/core in its vendor/ folder resolves it. */
    private function stubPackageUrl(): void
    {
        Functions\when('get_template_directory')->justReturn(\TAW\Helpers\Framework::path());
        Functions\when('get_template_directory_uri')->justReturn('https://example.test/wp-content/themes/taw');
    }

    /** @param list<string> $done the actions that already ran */
    private function stubRender(array $done): void
    {
        $this->stubPackageUrl();
        Functions\when('did_action')->alias(static fn (string $hook): int => in_array($hook, $done, true) ? 1 : 0);
        Functions\when('add_action')->justReturn(true);
        Functions\when('__')->returnArg(1);
        Functions\when('esc_attr')->returnArg(1);
        Functions\when('esc_html')->returnArg(1);
        Functions\when('esc_js')->returnArg(1);
        Functions\when('admin_url')->returnArg(1);
        Functions\when('wp_nonce_field')->justReturn('');
        Functions\when('is_ssl')->justReturn(true);
        Functions\when('home_url')->alias(static fn (string $path = '') => 'https://example.com' . $path);
        Functions\when('wp_json_encode')->alias(static fn ($v) => json_encode($v));
        Functions\when('wp_parse_url')->alias(static fn (string $url, int $c = -1) => parse_url($url, $c));
    }

    private function renderForm(): string
    {
        (new \ReflectionProperty(Form::class, 'styleHooked'))->setValue(null, true);
        $form = Form::register(['id' => 'style_late_' . bin2hex(random_bytes(3)), 'fields' => []]);
        ob_start();
        try {
            $form->render();
        } finally {
            $html = (string) ob_get_clean();
        }

        return $html;
    }
}
