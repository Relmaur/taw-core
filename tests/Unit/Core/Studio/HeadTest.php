<?php

declare(strict_types=1);

namespace TAW\Tests\Unit\Core\Studio;

use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use TAW\Core\Seo\SeoMeta;
use TAW\Core\Studio\Head;
use TAW\Tests\TestCase;

/** Which title and description a page gets: WordPress's own fields, then the source, then taw/core's fallback. */
final class HeadTest extends TestCase
{
    private const CONTEXT = ['title' => 'Fallback', 'description' => 'Fallback text', 'url' => '/'];

    /** @var array<string, string> What someone wrote in WordPress. */
    private array $written = [];

    private bool $isSingular = true;

    protected function setUp(): void
    {
        parent::setUp();
        Head::resetForTests();
        Functions\when('wp_is_serving_rest_request')->justReturn(false);
        Functions\when('get_option')->alias(static fn (string $key, mixed $default = false): mixed => $default);
        Functions\when('is_singular')->alias(fn (): bool => $this->isSingular);
        Functions\when('get_queried_object_id')->justReturn(7);
        Functions\when('get_post_meta')->alias(fn (int $post, string $key): string => $this->written[$key] ?? '');
        $this->setPrinting(true);
    }

    protected function tearDown(): void
    {
        $this->setPrinting(false);
        Head::resetForTests();
        parent::tearDown();
    }

    private function setPrinting(bool $is): void
    {
        (new \ReflectionProperty(SeoMeta::class, 'isPrinting'))->setValue(null, $is);
    }

    /**
     * @return array{title: ?string, context: \Closure, print: \Closure(): string} What Head::set() hooked.
     */
    private function set(string $title, string $description = ''): array
    {
        $hooked = ['title' => null, 'context' => static fn (array $context): array => $context, 'print' => static fn (): string => ''];
        Filters\expectAdded('pre_get_document_title')->zeroOrMoreTimes()->whenHappen(static function (\Closure $title) use (&$hooked): void {
            $hooked['title'] = $title();
        });
        Filters\expectAdded('taw_seo_meta_context')->once()->whenHappen(static function (\Closure $context) use (&$hooked): void {
            $hooked['context'] = $context;
        });
        Actions\expectAdded('wp_head')->zeroOrMoreTimes()->whenHappen(static function (\Closure $print) use (&$hooked): void {
            $hooked['print'] = static function () use ($print): string {
                ob_start();
                $print();

                return (string) ob_get_clean();
            };
        });
        Head::set($title, $description);

        return $hooked;
    }

    public function test_the_source_comes_before_the_fallback_and_is_printed_once(): void
    {
        $head = $this->set("About\n us", 'Who we are');
        $this->assertSame('About us', $head['title']);
        $this->assertSame(['title' => 'About us', 'description' => 'Who we are', 'url' => '/'], $head['context'](self::CONTEXT, 7));
        $this->assertSame('', $head['print'](), 'SeoMeta printed it');
    }

    public function test_what_someone_wrote_comes_first(): void
    {
        $this->written = ['_taw_seo_meta_title' => 'Written', '_taw_seo_meta_description' => 'Written too'];
        $head = $this->set('About us', 'Who we are');
        $this->assertNull($head['title']);
        $this->assertSame(self::CONTEXT, $head['context'](self::CONTEXT, 7), 'SeoMeta has read them already');
    }

    public function test_a_page_for_which_seo_meta_prints_nothing_still_has_a_description(): void
    {
        $this->isSingular = false;
        $this->written = ['_taw_seo_meta_title' => 'Of some post'];
        $head = $this->set('Not found', 'Nothing "here"');
        $this->assertSame('Not found', $head['title']);
        $this->assertSame('<meta name="description" content="Nothing &quot;here&quot;">' . "\n", $head['print']());
    }

    public function test_leftover_fields_mean_nothing_in_a_theme_that_does_not_show_them(): void
    {
        $this->setPrinting(false);
        $this->written = ['_taw_seo_meta_title' => 'From an older theme'];
        $this->assertSame('About us', $this->set('About us')['title']);
    }
}
