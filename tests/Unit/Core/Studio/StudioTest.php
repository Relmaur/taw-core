<?php

declare(strict_types=1);

namespace TAW\Tests\Unit\Core\Studio;

use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\DataProvider;
use TAW\Core\Studio\Day;
use TAW\Core\Studio\Html;
use TAW\Core\Studio\Out;
use TAW\Core\Studio\Props;
use TAW\Core\Studio\Slots;
use TAW\Core\Studio\Val;
use TAW\Tests\TestCase;

/**
 * Values in a compiled theme. The engine's src/value.rs has the same rules for static sites. What needs a database or
 * WordPress's HTML filter (entries, rich text, components) was tried on a real site; see ADR-0022.
 */
final class StudioTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Functions\when('get_template_directory')->justReturn('/theme');
        Functions\when('get_template_directory_uri')->justReturn('https://example.com/blog/theme');
        Functions\when('home_url')->alias(static fn (string $path = ''): string => 'https://example.com/blog' . $path);
        Functions\when('get_transient')->justReturn(1); // Said already, so nothing is logged.
        Functions\when('wp_timezone')->alias(static fn (): \DateTimeZone => new \DateTimeZone('Pacific/Auckland'));
        Functions\when('get_option')->justReturn('j M Y');
        Functions\when('wp_date')->alias(static fn (string $format, int $at): string => (new \DateTimeImmutable("@{$at}"))
            ->setTimezone(new \DateTimeZone('Pacific/Auckland'))->format($format));
    }

    public function test_what_a_condition_holds_for(): void
    {
        foreach ([0, 0.0, '0', 'a', true, ['a'], ['url' => '/x', 'label' => ''], new Html('<p>a</p>'), Day::from('2026-12-28')] as $value) {
            $this->assertTrue(Val::has($value), var_export($value, true));
        }
        foreach ([null, '', false, [], ['url' => '', 'label' => 'a'], ['src' => null], new Html(" \n")] as $value) {
            $this->assertFalse(Val::has($value), var_export($value, true));
        }
    }

    /** @return list<array{mixed, '=='|'!='|'<'|'<='|'>'|'>=', mixed, bool}> */
    public static function comparisons(): array
    {
        $day = Day::from('2026-12-28');

        return [
            [1, '==', 1.0, true], ['1', '==', 1, false], [null, '==', '', true], [false, '==', null, true],
            [0, '==', null, false], [0, '==', false, false], ['a', '!=', 'b', true],
            [$day, '==', Day::from('2026-12-28 09:00:00'), true], [$day, '>', Day::from('2026-03-01'), true],
            [2, '<', 10, true], [2, '>=', 2, true], [null, '<', 5, false], ['a', '<', 'b', false],
        ];
    }

    /** @param '=='|'!='|'<'|'<='|'>'|'>=' $operator */
    #[DataProvider('comparisons')]
    public function test_comparing(mixed $left, string $operator, mixed $right, bool $expected): void
    {
        $this->assertSame($expected, Val::is($left, $operator, $right));
    }

    public function test_what_is_not_there_is_null(): void
    {
        $this->assertSame('/x', Val::get(['link' => ['url' => '/x']], 'link', 'url'));
        $this->assertNull(Val::get(['link' => null], 'link', 'url'));
        $this->assertSame([], Val::items(['src' => '/a.jpg']));
    }

    public function test_props_take_their_kind_and_default(): void
    {
        $given = ['title' => '', 'size' => '2.5', 'open' => false, 'tone' => 'loud', 'on' => '2026-02-30', 'cta' => ['url' => '/x'], 'tags' => [], 'rows' => [['n' => '1']]];
        $this->assertSame('Untitled', Props::text($given, 'title', 'Untitled'));
        $this->assertSame(2.5, Props::number($given, 'size'));
        $this->assertNull(Props::number(['size' => ''], 'size'));
        $this->assertFalse(Props::flag($given, 'open', true), '"No" is an answer');
        $this->assertTrue(Props::flag([], 'open', true));
        $this->assertSame('quiet', Props::choice($given, 'tone', ['solid', 'quiet'], 'quiet'));
        $this->assertNull(Props::day($given, 'on'), 'not a real day');
        $this->assertSame(['url' => '/x', 'label' => '', 'new_tab' => false], Props::link($given, 'cta'));
        $this->assertNull(Props::image(['image' => ['src' => '']], 'image'));
        $this->assertSame(['a'], Props::items($given, 'tags', 'text', ['a']));
        $this->assertSame([['n' => 1, 'done' => false]], Props::items($given, 'rows', ['n' => 'number', 'done' => 'boolean']));
    }

    public function test_text_and_attributes_are_escaped(): void
    {
        $this->assertSame('&lt;b&gt; &amp;amp; "', Out::text('<b> &amp; "'));
        $this->assertSame('&quot;&#039;&lt;', str_replace('&apos;', '&#039;', Out::attr('"\'<')));
        $this->assertSame('', Out::text(['a']));
        $this->assertSame('true', Out::text(true));
    }

    public function test_numbers_print_short_and_without_exponents(): void
    {
        foreach (['29' => 29.0, '1.5' => 1.5, '0' => -0.0, '0.1' => 0.1, '0.0000001' => 1e-7] as $text => $number) {
            $this->assertSame((string) $text, Out::text($number));
        }
        $this->assertStringNotContainsString('e', strtolower(Out::text(1e25)));
    }

    public function test_a_day_never_moves_to_another(): void
    {
        $this->assertSame('28 Dec 2026', Out::text(Day::from('2026-12-28')));
        $this->assertSame('2026-12-28', Out::iso(Day::from('2026-12-28')));
        $this->assertNull(Day::from('2026-02-30'));
    }

    public function test_attributes_that_are_false(): void
    {
        $this->assertSame('', Out::attribute('title', false));
        $this->assertSame(' aria-expanded="false"', Out::attribute('aria-expanded', false));
        $this->assertSame(' draggable="false"', Out::attribute('draggable', false));
        $this->assertSame(' title=""', Out::attribute('title', null));
        $this->assertSame(' disabled', Out::flag('disabled', 'yes'));
        $this->assertSame(' datetime="2026-12-28"', Out::attribute('datetime', Day::from('2026-12-28')));
        $this->assertSame(['', ' href="#a"', ' href=""'], [Out::address('href', false), Out::address('href', '#a'), Out::address('href', 'javascript:a')]);
        $this->assertSame('', Out::flag('disabled', ''));
    }

    public function test_addresses_that_could_run_code_print_empty(): void
    {
        foreach (['javascript:alert(1)', ' JavaScript:x', "java\nscript:x", 'data:text/html,x', 'vbscript:x', "\u{a0}javascript:x"] as $url) {
            $this->assertSame('', Out::url($url), $url);
        }
        $this->assertSame('', Out::url('java', 'script:alert(1)'), 'judged as a whole');
        foreach (['https://example.org/?a=1', 'mailto:a@example.org', 'tel:123', '#top', 'a/b:c', '?x=a:b', '//cdn.example.org/a.js', ''] as $url) {
            $this->assertSame($url, Out::url($url));
        }
        $this->assertSame('/x?a=1&amp;b=&quot;', substr(Out::url('/x?a=1&b="'), strlen('https://example.com/blog')));
    }

    public function test_addresses_follow_the_site_and_the_theme(): void
    {
        $this->assertSame('https://example.com/blog/about/', Out::url('/about/'));
        $this->assertSame('https://example.com/blog/theme/assets/studio/a.jpg', Out::url('/assets/', 'a.jpg'));
        $this->assertSame(
            'https://example.com/blog/theme/assets/studio/a.jpg 1x, https://example.com/blog/theme/assets/studio/a,b.jpg 2x',
            Out::srcset('/assets/a.jpg 1x,/assets/a,b.jpg 2x')
        );
        $this->assertSame('', Out::srcset('javascript:x 1x'));
    }

    public function test_slots(): void
    {
        $slots = new Slots(['footer' => function (): void {
            echo "\n  Hi \n";
        }]);
        ob_start();
        $shown = [Slots::of($slots)->show('footer'), $slots->show('footer', true), $slots->show(), Slots::of(new \stdClass())->show('footer')];
        $this->assertSame("Hi\n  Hi \n", ob_get_clean());
        $this->assertSame([true, true, false, false], $shown);
    }
}
