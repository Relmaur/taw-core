<?php

declare(strict_types=1);

namespace TAW\Tests\Unit\Core\Content;

use Brain\Monkey\Functions;
use TAW\Core\Content\ChangeSet;
use TAW\Core\Content\Importer;
use TAW\Tests\TestCase;

/**
 * A record that leaves out a post's own values (`title`, `status`,
 * `excerpt`, `content`, `menu_order`) leaves them as the post has them on
 * an update, as `comment_status`, `password`, `terms` and `featured_media`
 * already were. Present but empty still clears; a new post keeps the
 * defaults. The exporter always writes all five, so full snapshots are
 * unchanged.
 */
final class ImporterPartialRecordTest extends TestCase
{
    /** @var array<string, mixed>|null what wp_update_post()/wp_insert_post() received */
    private ?array $written = null;

    /** @var array<string, mixed> */
    private array $meta = [];

    protected function setUp(): void
    {
        parent::setUp();
        \TAW\Core\Metabox\Metabox::resetRegistryForTests();
        $this->written = null;
        $this->meta = [];
        Functions\when('post_type_exists')->justReturn(true);
        Functions\when('is_post_type_hierarchical')->justReturn(false);
        Functions\when('get_post_types')->justReturn(['post' => 'post', 'page' => 'page', 'attachment' => 'attachment']);
        Functions\when('get_post_field')->justReturn('');
        Functions\when('wp_json_encode')->alias(static fn ($v) => json_encode($v));
        Functions\when('apply_filters')->alias(static fn (string $h, $v = null) => $v);
        Functions\when('wp_slash')->returnArg(1);
        Functions\when('get_current_user_id')->justReturn(1);
        Functions\when('wp_set_object_terms')->justReturn(true);
        Functions\when('taxonomy_exists')->justReturn(true);
        Functions\when('get_post_thumbnail_id')->justReturn(0);
        Functions\when('wp_get_object_terms')->justReturn([]);
        Functions\when('get_page_template_slug')->justReturn('');
        Functions\when('is_wp_error')->justReturn(false);
        Functions\when('delete_post_meta')->justReturn(true);
        Functions\when('get_post_meta')->alias(fn (int $id, string $key) => $this->meta[$key] ?? '');
        Functions\when('update_post_meta')->alias(function (int $id, string $key, $value) {
            $this->meta[$key] = $value;
            return true;
        });
        Functions\when('wp_update_post')->alias(function (array $post) {
            $this->written = $post;
            return 7;
        });
        Functions\when('wp_insert_post')->alias(function (array $post) {
            $this->written = $post;
            return 8;
        });
    }

    protected function tearDown(): void
    {
        \TAW\Core\Metabox\Metabox::resetRegistryForTests();
        \TAW\Core\Metabox\Metabox::forgetInstances();
        parent::tearDown();
    }

    /** A draft guide with every own value set, as editors left it. */
    private function existingPost(): void
    {
        $this->meta = ['_taw_hero_heading' => 'Old heading'];
        Functions\when('get_posts')->justReturn([new \WP_Post([
            'ID' => 7, 'post_type' => 'post', 'post_name' => 'guide', 'post_title' => 'The guide',
            'post_status' => 'draft', 'post_excerpt' => 'A short summary.', 'post_content' => '<p>Body text.</p>',
            'menu_order' => 3, 'comment_status' => 'closed', 'ping_status' => 'closed',
        ])]);
    }

    /** @param array<string, mixed> $record */
    private function snapshot(array $record): array
    {
        return ['meta' => ['schema' => '1.9'], 'posts' => [['type' => 'post', 'slug' => 'guide'] + $record]];
    }

    public function test_a_record_with_only_fields_leaves_every_column_as_it_is(): void
    {
        $this->existingPost();
        $snapshot = $this->snapshot(['fields' => ['hero_heading' => 'New heading']]);

        $plan = (new Importer())->plan($snapshot);
        $this->assertSame(['fields.hero_heading'], array_keys($plan['records'][0]['changes']), 'the dry run lists only the field');

        (new Importer())->apply($snapshot, ['rollback' => false]);

        $this->assertNotNull($this->written);
        foreach (['post_title', 'post_status', 'post_excerpt', 'post_content', 'menu_order'] as $column) {
            $this->assertArrayNotHasKey($column, $this->written, "{$column} is left as the post has it");
        }
        $this->assertSame(7, $this->written['ID']);
        $this->assertSame('New heading', $this->meta['_taw_hero_heading']);
    }

    public function test_a_property_present_but_empty_still_clears_it(): void
    {
        $this->existingPost();
        $snapshot = $this->snapshot(['content' => '', 'excerpt' => '', 'fields' => ['hero_heading' => 'New heading']]);

        $changes = (new Importer())->plan($snapshot)['records'][0]['changes'];
        $this->assertSame('', $changes['content']['new']);
        $this->assertSame('', $changes['excerpt']['new']);

        (new Importer())->apply($snapshot, ['rollback' => false]);

        $this->assertSame('', $this->written['post_content']);
        $this->assertSame('', $this->written['post_excerpt']);
        $this->assertArrayNotHasKey('post_title', $this->written);
        $this->assertArrayNotHasKey('menu_order', $this->written);
    }

    public function test_a_full_record_writes_every_column_as_before(): void
    {
        $this->existingPost();
        (new Importer())->apply($this->snapshot([
            'title' => 'The guide', 'status' => 'publish', 'excerpt' => 'A short summary.',
            'content' => '<p>Body text.</p>', 'menu_order' => 0,
        ]), ['rollback' => false]);

        $this->assertSame('publish', $this->written['post_status']);
        $this->assertSame(0, $this->written['menu_order']);
        $this->assertSame('The guide', $this->written['post_title']);
        $this->assertSame('<p>Body text.</p>', $this->written['post_content']);
    }

    public function test_a_new_post_keeps_the_defaults(): void
    {
        Functions\when('get_posts')->justReturn([]);
        (new Importer())->apply($this->snapshot(['fields' => ['hero_heading' => 'New heading']]), ['rollback' => false]);

        $this->assertSame('guide', $this->written['post_title']);
        $this->assertSame('publish', $this->written['post_status']);
        $this->assertSame('', $this->written['post_content']);
        $this->assertSame('', $this->written['post_excerpt']);
        $this->assertSame(0, $this->written['menu_order']);
    }

    public function test_content_diff_reports_no_change_for_a_property_the_newer_record_leaves_out(): void
    {
        $full = ['type' => 'post', 'slug' => 'guide', 'title' => 'The guide', 'status' => 'draft', 'content' => '<p>Body text.</p>',
            'fields' => ['hero_heading' => 'Old heading']];
        $partial = ['type' => 'post', 'slug' => 'guide', 'fields' => ['hero_heading' => 'Old heading']];

        $this->assertSame([], ChangeSet::between(['posts' => [$full]], ['posts' => [$partial]])['operations']);

        $changed = ChangeSet::between(['posts' => [$full]], ['posts' => [['fields' => ['hero_heading' => 'New heading']] + $partial]])['operations'];
        $this->assertCount(1, $changed);
        $this->assertSame('update', $changed[0]['op']);
        $this->assertArrayNotHasKey('content', $changed[0]['post'], 'the import leaves the content as it is');
    }
}
