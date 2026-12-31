<?php

declare(strict_types=1);

namespace TAW\Tests\Unit\Core\Rest;

use Brain\Monkey\Functions;
use TAW\Core\Metabox\Metabox;
use TAW\Core\Rest\FieldMetaRegistrar;
use TAW\Tests\TestCase;

/**
 * REST writes of scalar-registered meta (the data panel's path) must store
 * what the metabox form stores, including gradient_text and hubspot_form,
 * which sanitizeValue() alone doesn't know.
 */
final class FieldMetaRegistrarTest extends TestCase
{
    /** @var array<string, array<string, mixed>> */
    private array $registered = [];

    /** @var array<string, array<string, mixed>> "post type:meta key" → args */
    private array $byType = [];

    /** @var array<string, array<string, mixed>> "post type:field name" → args */
    private array $restFields = [];

    protected function setUp(): void
    {
        parent::setUp();
        Metabox::resetRegistryForTests();
        Functions\when('post_type_exists')->alias(static fn (string $type): bool => in_array($type, ['book', 'movie'], true));
        Functions\when('register_rest_field')->alias(function (string $type, string $name, array $args): bool {
            $this->restFields["{$type}:{$name}"] = $args;
            return true;
        });
        Functions\when('register_meta')->alias(function (string $objectType, string $key, array $args): bool {
            $this->byType["{$objectType}:{$key}"] = $args;
            return true;
        });
        Functions\when('register_term_meta')->alias(function (string $taxonomy, string $key, array $args): bool {
            $this->byType["term:{$taxonomy}:{$key}"] = $args;
            return true;
        });
        Functions\when('register_post_meta')->alias(function (string $type, string $key, array $args): bool {
            $this->registered[$key] = $args;
            $this->byType["{$type}:{$key}"] = $args;
            return true;
        });
        Functions\when('wp_json_encode')->alias(static fn (mixed $data, int $flags = 0): string|false => json_encode($data, $flags));
        Functions\when('sanitize_text_field')->alias(static fn (mixed $value): string => is_array($value) ? '' : trim(strip_tags((string) $value)));
    }

    protected function tearDown(): void
    {
        Metabox::resetRegistryForTests();
        Metabox::forgetInstances();
        parent::tearDown();
    }

    public function test_scalar_meta_is_sanitized_like_the_metabox_form(): void
    {
        new Metabox(['id' => 'book_details', 'title' => 'Book', 'screens' => ['book'], 'fields' => [
            ['id' => 'book_form', 'type' => 'hubspot_form'],
            ['id' => 'book_headline', 'type' => 'gradient_text'],
            ['id' => 'book_author', 'type' => 'text'],
        ]]);

        FieldMetaRegistrar::registerPostMeta();

        $sanitize = fn (string $key, mixed $value): mixed => ($this->registered[$key]['sanitize_callback'])($value);

        $this->assertSame(
            '{"portal_id":"123","form_id":"abc","region":"na1"}',
            $sanitize('_taw_book_form', '{"portal_id":"123","form_id":"abc","region":""}'),
            'empty region defaults to na1, as Metabox::sanitizeHubspotFormValue() does'
        );
        $this->assertSame(
            '[{"text":"Read ","highlighted":true}]',
            $sanitize('_taw_book_headline', '[{"text":"Read ","highlighted":"1"},{"text":"  ","highlighted":false}]'),
            'segments normalized: highlighted as a boolean, empty segments dropped'
        );
        $this->assertSame('Ada', $sanitize('_taw_book_author', ' <b>Ada</b> '));
    }

    public function test_fieldsets_sharing_an_id_register_their_own_type_per_post_type(): void
    {
        new Metabox(['id' => 'book_details', 'title' => 'Book', 'screens' => ['book'], 'fields' => [
            ['id' => 'subtitle', 'type' => 'text'],
        ]]);
        new Metabox(['id' => 'movie_details', 'title' => 'Movie', 'screens' => ['movie'], 'fields' => [
            ['id' => 'subtitle', 'type' => 'number'],
        ]]);

        FieldMetaRegistrar::registerPostMeta();

        $this->assertSame('string', $this->byType['book:_taw_subtitle']['type'], 'book keeps its text field (was lost to movie\'s)');
        $this->assertSame('number', $this->byType['movie:_taw_subtitle']['type']);
        $this->assertSame('Ada', ($this->byType['book:_taw_subtitle']['sanitize_callback'])(' <b>Ada</b> '));
    }

    public function test_every_prefix_registers_and_the_taw_field_owns_the_rest_field(): void
    {
        new Metabox(['id' => 'legacy', 'title' => 'Legacy', 'screens' => ['book'], 'prefix' => 'acme_', 'fields' => [
            ['id' => 'gallery', 'type' => 'files'],
        ]]);
        new Metabox(['id' => 'book_details', 'title' => 'Book', 'screens' => ['book'], 'fields' => [
            ['id' => 'gallery', 'type' => 'repeater', 'fields' => [['id' => 'caption', 'type' => 'text']]],
        ]]);

        FieldMetaRegistrar::registerPostMeta();

        $this->assertArrayHasKey('book:acme_gallery', $this->byType);
        $this->assertArrayHasKey('book:_taw_gallery', $this->byType);
        $this->assertSame(['book:taw_gallery'], array_keys($this->restFields));
        $this->assertSame(['type' => 'array', 'items' => ['type' => 'object']], $this->restFields['book:taw_gallery']['schema'], 'the repeater, not the files field');
    }

    public function test_term_fieldsets_register_per_taxonomy_and_not_on_posts(): void
    {
        new Metabox(['id' => 'tag_details', 'title' => 'Tag', 'screens' => ['book', 'term:post_tag'], 'fields' => [
            ['id' => 'tag_rank', 'type' => 'number'],
            ['id' => 'tag_links', 'type' => 'repeater', 'fields' => [['id' => 'href', 'type' => 'url']]],
        ]]);
        Functions\when('current_user_can')->alias(static fn (string $cap, int $id): bool => $cap === 'edit_term' && $id === 3);

        FieldMetaRegistrar::registerPostMeta();

        $this->assertSame('number', $this->byType['term:post_tag:_taw_tag_rank']['type']);
        $this->assertSame('string', $this->byType['term:post_tag:_taw_tag_links']['type']);
        $this->assertTrue(($this->byType['term:post_tag:_taw_tag_rank']['auth_callback'])(false, '_taw_tag_rank', 3));
        $this->assertFalse(($this->byType['term:post_tag:_taw_tag_rank']['auth_callback'])(false, '_taw_tag_rank', 4));
        $this->assertArrayHasKey('tag:taw_tag_links', $this->restFields, 'post_tag\'s REST object type is "tag"');
        $this->assertArrayHasKey('book:_taw_tag_rank', $this->byType);
        $this->assertArrayNotHasKey('page:_taw_tag_rank', $this->byType, 'the term target is not a page slug');
    }

    public function test_user_fields_register_for_the_edit_context_only(): void
    {
        new Metabox(['id' => 'author_details', 'title' => 'Author', 'screens' => ['user'], 'fields' => [
            ['id' => 'author_twitter', 'type' => 'url'],
            ['id' => 'author_links', 'type' => 'repeater', 'fields' => [['id' => 'href', 'type' => 'url']]],
        ]]);
        Functions\when('current_user_can')->alias(static fn (string $cap, int $id): bool => $cap === 'edit_user' && $id === 7);

        FieldMetaRegistrar::registerPostMeta();

        $twitter = $this->byType['user:_taw_author_twitter'];
        $this->assertSame(['schema' => ['context' => ['edit']]], $twitter['show_in_rest'], 'never in the public view of an author');
        $this->assertTrue(($twitter['auth_callback'])(false, '_taw_author_twitter', 7));
        $this->assertFalse(($twitter['auth_callback'])(false, '_taw_author_twitter', 8));
        $this->assertSame(['edit'], $this->restFields['user:taw_author_links']['schema']['context']);
        $this->assertNull(($this->restFields['user:taw_author_links']['get_callback'])(['id' => 8]), 'no value for a user you cannot edit');
        $this->assertArrayNotHasKey('page:_taw_author_twitter', $this->byType, '"user" is not a page slug');
    }

    /**
     * WordPress reads an empty number as 0 and refuses an empty one. The
     * editor sends every meta value with each save, so both must hold for
     * any change to a post with an empty number.
     */
    public function test_the_editor_gets_null_for_an_empty_number_and_can_send_it_back(): void
    {
        Functions\when('is_wp_error')->alias(static fn (mixed $thing): bool => $thing instanceof \WP_Error);
        Functions\when('get_post_meta')->alias(static fn (int $id, string $key): string => $id === 5 && $key === '_taw_year' ? '1987' : '');
        new Metabox(['id' => 'book_details', 'title' => 'Book', 'screens' => ['book'], 'fields' => [
            ['id' => 'year', 'type' => 'number'],
            ['id' => 'pages', 'type' => 'number'],
            ['id' => 'fade', 'type' => 'range'],
            ['id' => 'author', 'type' => 'text'],
        ]]);
        new Metabox(['id' => 'movie_details', 'title' => 'Movie', 'screens' => ['movie'], 'fields' => [
            ['id' => 'director', 'type' => 'text'],
        ]]);
        FieldMetaRegistrar::registerPostMeta();

        foreach (['_taw_year', '_taw_pages', '_taw_fade'] as $key) {
            $prepare = $this->byType["book:{$key}"]['show_in_rest']['prepare_callback'];
            $this->assertSame('', $this->byType["book:{$key}"]['show_in_rest']['schema']['default'], 'never stored reads as empty too');
            $this->assertNull($prepare('', new \WP_REST_Request(params: ['context' => 'edit']), []), $key);
        }
        $this->assertTrue($this->byType['book:_taw_author']['show_in_rest']);
        $this->assertTrue(has_filter('rest_pre_insert_book'));
        $this->assertFalse(has_filter('rest_pre_insert_movie'), 'no numbers, no hook');

        $keys = ['_taw_year', '_taw_pages', '_taw_fade'];
        $sent = static function (array $params) use ($keys): mixed {
            $request = new \WP_REST_Request(params: $params);
            FieldMetaRegistrar::acceptEmptyNumbers(new \stdClass(), $request, $keys);

            return $request['meta'];
        };
        $this->assertSame(
            ['_taw_year' => null, '_taw_author' => ''],
            $sent(['id' => 5, 'meta' => ['_taw_year' => '', '_taw_pages' => '', '_taw_fade' => null, '_taw_author' => '']]),
            'emptied: deleted. Empty already: left out. Other types: as sent'
        );
        $this->assertSame(['_taw_year' => 0, '_taw_pages' => 12], $sent(['id' => 5, 'meta' => ['_taw_year' => 0, '_taw_pages' => 12]]), 'a 0 is a value');
        $this->assertSame([], $sent(['meta' => ['_taw_year' => '']]), 'a new post');
        $this->assertNull($sent(['id' => 5]));
    }
}
