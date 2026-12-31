<?php

declare(strict_types=1);

namespace TAW\Tests\Unit\Core\Metabox;

use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\DataProvider;
use TAW\Core\Content\FieldCodec;
use TAW\Core\Metabox\Metabox;
use TAW\Core\OptionsPage\OptionsPage;
use TAW\Tests\TestCase;

/**
 * An empty number is stored empty, not as 0: a page would show "0" for a
 * year nobody filled in, and an import that brings an empty one would find
 * a difference each time. All write paths store the same.
 */
final class NumberFieldSanitizeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Functions\when('wp_json_encode')->alias(static fn (mixed $v, int $flags = 0) => json_encode($v, $flags));
        Functions\when('sanitize_text_field')->alias(static fn (mixed $v): string => trim((string) $v));
    }

    /** @return iterable<string, array{mixed, mixed}> */
    public static function values(): iterable
    {
        yield 'empty' => ['', ''];
        yield 'spaces' => ['  ', ''];
        yield 'null' => [null, ''];
        yield 'a typed zero' => ['0', 0.0];
        yield 'zero' => [0, 0.0];
        yield 'text' => ['1987', 1987.0];
        yield 'decimal' => ['12.5', 12.5];
        yield 'negative' => [-3, -3.0];
        yield 'not a number, as before' => ['abc', 0.0];
    }

    #[DataProvider('values')]
    public function test_every_write_path_stores_the_same(mixed $given, mixed $stored): void
    {
        $field = ['id' => 'year', 'type' => 'number'];

        $this->assertSame($stored, Metabox::sanitizeForStorage($field, $given), 'REST, imports, fields:set');
        $this->assertSame($stored, Metabox::sanitizeValue($field, $given), 'the visual editor');
        $this->assertSame($stored, $this->form(Metabox::class, $field, $given), 'the metabox form');
        $this->assertSame($stored, $this->form(OptionsPage::class, $field, $given), 'an options page');
    }

    public function test_rows_keep_an_empty_number_empty(): void
    {
        $field = ['id' => 'awards', 'type' => 'repeater', 'fields' => [
            ['id' => 'name', 'type' => 'text'],
            ['id' => 'year', 'type' => 'number'],
        ]];
        $rows = [['name' => 'Prize', 'year' => ''], ['name' => '', 'year' => ''], ['name' => '', 'year' => '0']];
        $stored = '[{"name":"Prize","year":""},{"name":"","year":0}]';

        $this->assertEquals(json_decode($stored), json_decode(Metabox::sanitizeRepeaterRows($field, $rows)));
        foreach ([Metabox::class, OptionsPage::class] as $class) {
            $this->assertEquals(json_decode($stored), json_decode($this->form($class, $field, json_encode($rows))), $class);
        }
    }

    public function test_an_empty_number_comes_back_the_same_from_a_snapshot(): void
    {
        $field = ['id' => 'year', 'type' => 'number'];
        $exported = FieldCodec::decode($field, Metabox::sanitizeForStorage($field, ''));

        $this->assertSame('', $exported);
        $this->assertSame('', Metabox::sanitizeForStorage($field, $exported));
    }

    /** What the class's own form stores. */
    private function form(string $class, array $field, mixed $value): mixed
    {
        $object = (new \ReflectionClass($class))->newInstanceWithoutConstructor();

        return (new \ReflectionMethod($class, 'sanitize_field'))->invoke($object, $field, $value);
    }
}
