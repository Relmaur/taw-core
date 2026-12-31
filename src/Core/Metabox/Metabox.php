<?php

declare(strict_types=1);

namespace TAW\Core\Metabox;

use TAW\Core\Icons\Lucide;
use TAW\Core\Metabox\Store\MetaStore;
use TAW\Core\Metabox\Store\PostMetaStore;
use TAW\Core\Metabox\Store\TermMetaStore;
use TAW\Core\Metabox\Store\UserMetaStore;
use TAW\Helpers\Framework;
use TAW\Support\Alpine;


if (!defined('ABSPATH')) {
    exit;
}

/**
 * Native WordPress Metabox Framework
 *
 * A reusable, configuration-driven class for registering metaboxes.
 * Supports: text, textarea, wysiwyg, image, url, number, select fields.
 *
 * Usage:
 *   new Metabox([
 *       'id'      => 'my_metabox',
 *       'title'   => 'My Fields',
 *       'screens' => ['page', 'post'],          // post type slugs
 *       // 'screens' => ['about-us', 'contact'], // page/post slugs
 *       // 'screens' => ['page-about.php'],       // template filenames
 *       // 'screens' => ['page', 'page-home.php', 'about-us'], // mixed
 *       'fields'  => [ ... ],
 *   ]);
 *
 * @package TAW
 */

if (!defined('ABSPATH')) {
    exit;
}

class Metabox
{
    /** @var string Unique metabox identifier. Used as the HTML id and meta key base. */
    private string $id;

    /** @var string Human-readable title displayed in the WordPress editor. */
    private string $title;

    /** @var array<int, string> Post type slugs / template filenames this metabox is registered on (e.g. ['page', 'post']). */
    private array $screens;

    /** @var string Metabox position context: 'normal', 'side', or 'advanced'. */
    private string $context;

    /** @var string Metabox render priority: 'high', 'default', or 'low'. */
    private string $priority;

    /** @var string Prefix prepended to every meta key (e.g. '_taw_'). */
    private string $prefix;

    /** @var array<int, array<string, mixed>> Array of field definition arrays. */
    private array $fields;

    /** @var array<int, array<string, mixed>> Optional tab definitions grouping fields into tabs. */
    private array $tabs;

    /** @var string Raw icon value: a dashicons class (e.g. 'dashicons-admin-settings'), an SVG string, or empty. */
    private string $icon;

    /** @var bool Guards against enqueuing the WP Color Picker init script more than once. */
    private static bool $color_script_enqueued = false;

    /** @var bool Guards against enqueuing the post selector script more than once. */
    private static bool $post_selector_script_enqueued = false;

    /** @var bool Guards against enqueuing the repeater script more than once. */
    private static bool $repeater_script_enqueued = false;

    /** @var bool Guards against registering admin notices more than once. */
    private static bool $notices_registered = false;

    /** @var bool Guards against registering SEO integration hooks more than once. */
    private static bool $seo_integration_registered = false;

    /** @var string|null Set by MetaBlock::initMetaboxes() so every Metabox created inside registerMetaboxes() is tagged with its owning block ID. */
    private static ?string $currentBlockId = null;

    /**
     * Global registry of field configurations, keyed by field ID.
     * Populated during metabox construction.
     * 
     * Structure: [
     *   'hero_heading' => [
     *     'id' => 'hero_heading',
     *     'type' => 'text',
     *     'editor' => true,
     *     'metabox_id' => 'taw_hero',
     *     // ... all other field config
     *   ],
     * ]
     */
    /** @var array stores field configurations */
    private static array $fieldRegistry = [];

    /**
     * Every field, keyed by its qualified id `"{metabox id}.{field id}"`
     * (group sub-fields `"{metabox id}.{group}_{sub}"`), so fields that share
     * a bare id in different metaboxes each keep their own config (ADR-0008).
     * Entries are the bare registry's entry plus `qualified_id`, `field_key`
     * (the id the meta key is built from) and `meta_key`.
     *
     * @var array<string, array<string, mixed>>
     */
    private static array $qualifiedRegistry = [];


    /** @var callable|null Callback to conditionally show the metabox. Receives WP_Post. */
    private $show_on;

    /** @var bool Guards against enqueuing the media-uploader image script more than once. */
    private static bool $image_script_enqueued = false;

    /** @var bool Guards against enqueuing the multi-file picker script more than once. */
    private static bool $files_script_enqueued = false;

    /** @var bool Guards against printing the term Add-screen script more than once. */
    private static bool $term_add_script_printed = false;

    /** @var bool Guards against enqueuing the datepicker script more than once. */
    private static bool $datepicker_script_enqueued = false;

    private static bool $json_script_enqueued = false;

    /** Rejected input to refill, per object, loaded once per request ({@see self::rejectedInput()}). @var array<string, array<string, array{value: mixed, error: string}>> */
    private static array $rejected = [];

    /** Fields this render refilled with rejected input: meta key => the error. @var array<string, string> */
    private array $refilled = [];

    /** @var bool Guards against enqueuing general admin assets (CSS/JS) more than once. */
    private static bool $assets_enqueued = false;

    /**
     * Screen type that determines which WordPress hooks are used.
     *
     * - 'post_type' (default): Standard post/page/CPT metabox via add_meta_boxes / save_post.
     * - 'nav_menu':            Menu item fields via wp_nav_menu_item_custom_fields / wp_update_nav_menu_item.
     *
     * @var string
     */
    private string $type;

    /** Where it shows in the block editor ('panel' | 'metabox'), or null for the site default (ADR-0007). */
    private ?string $ui;

    /**
     * The store the render or save in progress reads and writes through
     * (ADR-0008 decision 4). Every entry point (render(), save(), the term
     * screens) sets it before touching a value; posts by default.
     */
    private MetaStore $store;

    /** @var list<self> Post-type metaboxes, in construction order (the data panel reads them). */
    private static array $instances = [];

    /**
     * Content a field shows while nothing is stored: `'defaults' =>
     * ['field_id' => value]` in the config, keyed by field id (group
     * sub-fields by their compound id). Only fields this metabox declares.
     *
     * @var array<string, mixed>
     */
    private array $defaults = [];

    /**
     * Post-type metaboxes declaring a default, by meta key: {@see self::get()}
     * and the typed reads fall back through it.
     *
     * @var array<string, list<self>>
     */
    private static array $defaultIndex = [];

    /**
     * @param array $config {
     *     @type string   $id       Unique metabox ID.
     *     @type string   $title    Metabox title shown in the editor.
     *     @type string|string[] $screens  Post type(s) to attach to. Also accepts legacy 'screen'. Default 'page'.
     *     @type string          $context  'normal', 'side', or 'advanced'. Default 'normal'.
     *     @type string   $priority 'high', 'default', or 'low'. Default 'high'.
     *     @type string   $prefix   Meta key prefix. Default '_taw_'.
     *     @type callable $show_on  Optional callback(WP_Post): bool — return false to hide the metabox.
     *     @type array    $fields   Array of field definitions.
     *     @type array    $tabs     Optional array of tab definitions.
     *     @type string   $icon     Optional icon shown in the metabox handle before the title.
     *                              Accepts a dashicons class (e.g. 'dashicons-admin-settings'),
     *                              a raw SVG string, or a URL to an image file.
     *     @type array    $defaults Optional ['field_id' => value]: what a field reads, and
     *                              shows in the editor, while nothing is stored for it.
     *                              `content:defaults` saves them to the database.
     * }
     */
    public function __construct(array $config)
    {

        $this->id       = $config['id'];
        $this->title    = $config['title'];
        $this->screens  = (array)($config['screens'] ?? $config['screen'] ?? 'page');
        $this->context  = $config['context']  ?? 'normal';
        $this->priority = $config['priority'] ?? 'high';
        $this->prefix   = $config['prefix']   ?? '_taw_';
        $this->fields   = $config['fields']   ?? [];
        $this->show_on  = $config['show_on']  ?? null;
        $this->tabs     = $config['tabs'] ?? [];
        $this->icon     = $config['icon'] ?? '';

        $this->type = $config['type'] ?? 'post_type';
        $this->ui   = isset($config['ui']) && is_string($config['ui']) ? $config['ui'] : null;
        $this->store = new PostMetaStore();

        if ($this->type === 'nav_menu') {
            add_action('wp_nav_menu_item_custom_fields', [$this, 'render_for_nav_menu'], 10, 5);
            add_action('wp_update_nav_menu_item', [$this, 'save_nav_menu'], 10, 3);
        } else {
            add_action('add_meta_boxes', [$this, 'register']);
            add_action('save_post', [$this, 'save'], 10, 2);
            self::$instances[] = $this;

            // Term targets ("term:<taxonomy>" in screens): the taxonomy's Add
            // and Edit screens, saved when the term is created or edited.
            foreach ($this->termTaxonomies() as $taxonomy) {
                add_action("{$taxonomy}_add_form_fields", [$this, 'render_term_add']);
                add_action("{$taxonomy}_edit_form_fields", [$this, 'render_term_edit']);
                add_action("created_{$taxonomy}", [$this, 'save_term']);
                add_action("edited_{$taxonomy}", [$this, 'save_term']);
            }

            // User target ("user" in screens): Profile, Edit User and Add New User.
            if ($this->targetsUsers()) {
                add_action('show_user_profile', [$this, 'render_user_edit']);
                add_action('edit_user_profile', [$this, 'render_user_edit']);
                add_action('user_new_form', [$this, 'render_user_new']);
                add_action('personal_options_update', [$this, 'save_user']);
                add_action('edit_user_profile_update', [$this, 'save_user']);
                add_action('user_register', [$this, 'save_user']);
            }
        }

        add_action('admin_enqueue_scripts', [$this, 'enqueue_admin_assets']);

        if (!self::$notices_registered) {
            add_action('admin_notices', [self::class, 'displayValidationErrors']);
            self::$notices_registered = true;
        }

        if (!self::$seo_integration_registered) {
            self::$seo_integration_registered = true;
            new SeoContentIntegration();
        }

        // Register fields in the static registry for the visual editor
        $registryBase = [
            'metabox_id'    => $this->id,
            'metabox_title' => $this->title,
            'prefix'        => $this->prefix,
            'block_id'      => self::$currentBlockId,
            // Raw screens list (post types / slugs / template files) so consumers
            // that only have the field registry — FieldMetaRegistrar (REST meta),
            // Content\RegistryFingerprint — can map a field back to its post types
            // without a separate registry of Metabox instances.
            'screens'       => $this->screens,
        ];

        foreach ($this->fields as $field) {
            self::$fieldRegistry[$field['id']] = array_merge($field, $registryBase);
            $this->qualify((string) $field['id'], self::$fieldRegistry[$field['id']]);

            // Group: register sub-fields with compound IDs
            if (($field['type'] ?? '') === 'group' && !empty($field['fields'])) {
                $groupEditorSetting = $field['editor'] ?? false;

                foreach ($field['fields'] as $subField) {
                    $compoundId = $field['id'] . '_' . $subField['id'];

                    if (!array_key_exists('editor', $subField)) {
                        $subField['editor'] = $groupEditorSetting;
                    }

                    self::$fieldRegistry[$compoundId] = array_merge($subField, $registryBase, [
                        'parent_group' => $field['id'],
                    ]);
                    $this->qualify($compoundId, self::$fieldRegistry[$compoundId]);
                }
            }

            // Repeater TODO: sub-fields intentionally excluded from visual editor.
            // Repeater data is a single JSON blob requiring row-index-aware
            // editing — planned for a future iteration.
        }

        foreach ((array) ($config['defaults'] ?? []) as $fieldKey => $value) {
            $fieldConfig = self::$qualifiedRegistry[$this->id . '.' . $fieldKey] ?? null;
            if ($fieldConfig === null || self::isUnset($value, $fieldConfig)) {
                continue;
            }
            $this->defaults[(string) $fieldKey] = $value;
            if ($this->type !== 'nav_menu') {
                self::$defaultIndex[$this->prefix . $fieldKey][] = $this;
            }
        }
    }

    /**
     * The defaults this metabox declares, by field id.
     *
     * @return array<string, mixed>
     */
    public function defaults(): array
    {
        return $this->defaults;
    }

    /**
     * A field's default in the form it's stored: structured types (repeater,
     * files, post_select, …) as their JSON string, like a save writes them.
     * Null when the field has none.
     */
    public function storedDefault(string $fieldKey): mixed
    {
        if (!array_key_exists($fieldKey, $this->defaults)) {
            return null;
        }
        $value = $this->defaults[$fieldKey];
        if (is_array($value)) {
            return (string) wp_json_encode($value, JSON_UNESCAPED_UNICODE);
        }

        return $value;
    }

    /**
     * The default for a meta key on a post, from the metabox that declares
     * it (or, when several do, the one that applies to the post). Null when
     * there's none.
     */
    public static function defaultValue(int $postId, string $metaKey): mixed
    {
        $box = self::defaultBox($postId, $metaKey);

        return $box?->storedDefault(substr($metaKey, strlen($box->prefix)));
    }

    /**
     * $value, or the meta key's default when $value is empty for its field
     * ({@see self::isUnset()}). What the getters and typed reads return.
     */
    public static function withDefault(int $postId, string $metaKey, mixed $value): mixed
    {
        $box = self::defaultBox($postId, $metaKey);
        if ($box === null) {
            return $value;
        }
        $fieldKey = substr($metaKey, strlen($box->prefix));

        return self::isUnset($value, self::$qualifiedRegistry[$box->id . '.' . $fieldKey] ?? null)
            ? $box->storedDefault($fieldKey)
            : $value;
    }

    /**
     * The metabox whose default a meta key uses on a post: one that declares
     * it and applies to the post, else none (a page variation without that
     * default shows none, not another variation's). Without a post, the
     * first that declares it.
     */
    private static function defaultBox(int $postId, string $metaKey): ?self
    {
        $boxes = self::$defaultIndex[$metaKey] ?? [];
        if ($boxes === []) {
            return null;
        }

        $post = $postId > 0 ? get_post($postId) : null;
        if (!$post instanceof \WP_Post) {
            return $boxes[0];
        }
        foreach ($boxes as $candidate) {
            if ($candidate->appliesTo($post)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Empty, as a theme's `getMeta() ?: 'text'` fallback saw it, so moving
     * fallbacks into `defaults` renders the same: '', '0', 0, null, false,
     * [], and an empty JSON list or object (a repeater saved with no rows
     * stores '[]'; an image field saved blank stores '0'). A checkbox's '0'
     * is a value: unchecked is a choice.
     *
     * @param array<string, mixed>|null $config The field's config, when known.
     */
    public static function isUnset(mixed $value, ?array $config = null): bool
    {
        if ($value === '' || $value === null || $value === false || $value === []) {
            return true;
        }
        if ($value === '0' || $value === 0 || $value === 0.0) {
            return ($config['type'] ?? '') !== 'checkbox';
        }

        return is_string($value) && in_array(trim($value), ['[]', '{}', 'null'], true);
    }

    /**
     * Returns the raw screens array as configured.
     *
     * Each entry may be a registered post type slug, a page/post slug, or a
     * template filename (ending in .php). Override in a subclass for dynamic
     * resolution, or pass 'screens' in the constructor config.
     *
     * @return string[]
     */
    public function screens(): array
    {
        return $this->screens;
    }

    public function id(): string
    {
        return $this->id;
    }

    public function title(): string
    {
        return $this->title;
    }

    public function prefix(): string
    {
        return $this->prefix;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function fields(): array
    {
        return $this->fields;
    }

    /**
     * @return array<mixed>
     */
    public function tabs(): array
    {
        return $this->tabs;
    }

    public function icon(): string
    {
        return $this->icon;
    }

    /** 'panel', 'metabox', or null when the site default applies (ADR-0007). */
    public function ui(): ?string
    {
        return $this->ui;
    }

    /**
     * Whether this metabox belongs on $post's edit screen: its show_on
     * callback allows it, and a screen matches by post type, slug or
     * template (the same rules register() and save() use). With
     * $includeTemplates false, template screens are ignored: "does it apply
     * whatever template the post uses?"
     */
    public function appliesTo(\WP_Post $post, bool $includeTemplates = true): bool
    {
        if (is_callable($this->show_on) && !call_user_func($this->show_on, $post)) {
            return false;
        }

        [$postTypes, $templates, $slugs] = $this->parseScreens();

        return in_array($post->post_type, $postTypes, true)
            || ($slugs && in_array($post->post_name, $slugs, true))
            || ($includeTemplates && $templates && $this->postMatchesTemplate($post, $templates));
    }

    /**
     * The post types whose posts this metabox can apply to: its post-type
     * screens, and every type with an edit screen when it has template or
     * slug screens. {@see self::appliesTo()} settles each post.
     *
     * @return string[]
     */
    public function candidatePostTypes(): array
    {
        [$postTypes, $templates, $slugs] = $this->parseScreens();
        if ($templates !== [] || $slugs !== []) {
            $withUi = array_values(array_diff(array_map('strval', (array) get_post_types(['show_ui' => true])), ['attachment']));
            $postTypes = array_merge($postTypes, $withUi);
        }

        return array_values(array_unique($postTypes));
    }

    /**
     * The template-file screens (e.g. 'page-about.php'): the data panel
     * re-checks these when the template changes in the editor.
     *
     * @return string[]
     */
    public function templateScreens(): array
    {
        return $this->parseScreens()[1];
    }

    /**
     * Post-type metaboxes created so far this request.
     *
     * @return list<self>
     */
    public static function instances(): array
    {
        return self::$instances;
    }

    /** @internal Tests only. */
    public static function forgetInstances(): void
    {
        self::$instances = [];
    }

    /** @internal Tests only: empties the bare and the qualified field registries. */
    public static function resetRegistryForTests(): void
    {
        self::$fieldRegistry = [];
        self::$qualifiedRegistry = [];
        self::$defaultIndex = [];
    }

    /**
     * @param array<string, mixed> $entry The bare registry entry.
     */
    private function qualify(string $fieldKey, array $entry): void
    {
        $qualifiedId = $this->id . '.' . $fieldKey;

        self::$qualifiedRegistry[$qualifiedId] = array_merge($entry, [
            'qualified_id' => $qualifiedId,
            'field_key'    => $fieldKey,
            'meta_key'     => $this->prefix . $fieldKey,
        ]);
    }

    /**
     * Splits the screens array into three buckets:
     *   - post types  (registered via post_type_exists())
     *   - templates   (strings ending in .php)
     *   - slugs       (everything else — matched against post_name)
     *
     * @return array{0: string[], 1: string[], 2: string[]}
     */
    private function parseScreens(): array
    {
        $postTypes = [];
        $templates = [];
        $slugs     = [];

        foreach ($this->screens() as $screen) {
            if (self::isTermScreen($screen) || self::isUserScreen($screen)) {
                continue;
            }
            if (str_ends_with($screen, '.php')) {
                $templates[] = $screen;
            } elseif (post_type_exists($screen)) {
                $postTypes[] = $screen;
            } else {
                $slugs[] = $screen;
            }
        }

        return [$postTypes, $templates, $slugs];
    }

    /**
     * Checks whether a post matches any of the configured template screens.
     *
     * Delegates the actual resolution to {@see self::templateCandidatesForPost()}
     * — a screen entry matches when it is one of the template files WordPress
     * would actually apply to this post (explicit `_wp_page_template`
     * assignment, `front-page.php`, `home.php`, or `page-{slug}.php`).
     *
     * @param \WP_Post $post      The post being evaluated.
     * @param string[] $templates Template filenames from parseScreens().
     * @return bool
     */
    private function postMatchesTemplate(\WP_Post $post, array $templates): bool
    {
        return (bool) array_intersect($templates, self::templateCandidatesForPost($post));
    }

    /**
     * The template files WordPress could apply to $post, in the order its own
     * template hierarchy would try them — highest priority first.
     *
     * Covers the four ways a page ends up on a specific template:
     *
     *   1. Explicit assignment — the `_wp_page_template` post meta written when
     *      the user picks a template from the Page Attributes dropdown.
     *   2. `front-page.php` — applied by WP to the static front page
     *      (`page_on_front`), no meta written.
     *   3. `home.php` — applied by WP to the posts page (`page_for_posts`),
     *      no meta written.
     *   4. `page-{slug}.php` — applied by WP to the page whose slug is
     *      `{slug}`, no meta written.
     *
     * Shared by {@see self::postMatchesTemplate()} and
     * {@see MetaboxOrder::orderForPost()} so the two never drift apart.
     *
     * @return string[] e.g. ['page-about.php'] or ['my-template.php', 'front-page.php']
     */
    public static function templateCandidatesForPost(\WP_Post $post): array
    {
        $candidates = [];

        $assigned = get_post_meta($post->ID, '_wp_page_template', true) ?: '';
        if ($assigned !== '' && $assigned !== 'default') {
            $candidates[] = $assigned;
        }

        if (get_option('show_on_front') === 'page') {
            if ((int) get_option('page_on_front') === $post->ID) {
                $candidates[] = 'front-page.php';
            }
            if ((int) get_option('page_for_posts') === $post->ID) {
                $candidates[] = 'home.php';
            }
        }

        if ($post->post_name !== '') {
            $candidates[] = "page-{$post->post_name}.php";
        }

        return $candidates;
    }

    /**
     * Register the metabox with WordPress via `add_meta_box()`.
     *
     * Hooked to `add_meta_boxes`. Each entry in screens() is evaluated:
     *   - Post type slugs   → registered unconditionally for that post type.
     *   - Template files    → registered when the current post uses that template
     *                         (explicit assignment OR template hierarchy naming).
     *   - Page/post slugs   → registered when the current post's slug matches.
     *
     * Skips registration entirely if the optional `show_on` callback returns false.
     *
     * @return void
     */
    public function register(): void
    {
        $post = get_post();

        if ($post && is_callable($this->show_on) && !call_user_func($this->show_on, $post)) {
            return;
        }

        [$postTypes, $templates, $slugs] = $this->parseScreens();

        // Evaluate slug/template conditions against the current post.
        if (($templates || $slugs) && $post) {
            $slugMatch     = $slugs && in_array($post->post_name, $slugs, true);
            $templateMatch = $templates && $this->postMatchesTemplate($post, $templates);

            if ($slugMatch || $templateMatch) {
                $postTypes[] = $post->post_type;
            }
        }

        $postTypes = array_unique($postTypes);

        if (empty($postTypes)) {
            return;
        }

        // The data panel (ADR-0007) shows this fieldset instead: a metabox
        // too would post stale values after the panel's REST save. Without a
        // form there's no nonce, so save() stays out of it as well.
        if ($post instanceof \WP_Post && apply_filters('taw_metabox_ui', 'metabox', $this, $post) === 'panel') {
            return;
        }

        add_meta_box(
            $this->id,
            $this->buildTitleWithIcon(),
            [$this, 'render'],
            $postTypes,
            $this->context,
            $this->priority
        );
    }

    /**
     * Build the metabox handle title, optionally prepending an icon.
     *
     * Supports:
     *  - Dashicons class  e.g. 'dashicons-admin-settings'
     *  - Raw SVG string   e.g. '<svg xmlns="...">...</svg>'
     *  - Image URL        e.g. 'https://example.com/icon.png'
     */
    private function buildTitleWithIcon(): string
    {
        $title = esc_html($this->title);

        if (empty($this->icon)) {
            return $title;
        }

        if (str_starts_with($this->icon, 'dashicons-')) {
            $icon_html = sprintf(
                '<span class="dashicons %s" style="vertical-align:text-bottom;margin-right:5px;"></span>',
                esc_attr($this->icon)
            );
        } elseif (str_starts_with(ltrim($this->icon), '<svg')) {
            $src       = 'data:image/svg+xml;base64,' . base64_encode($this->icon);
            $icon_html = sprintf(
                '<img src="%s" style="width:16px;height:16px;vertical-align:text-bottom;margin-right:5px;" alt="">',
                esc_attr($src)
            );
        } else {
            $icon_html = sprintf(
                '<img src="%s" style="width:16px;height:16px;vertical-align:text-bottom;margin-right:5px;" alt="">',
                esc_url($this->icon)
            );
        }

        return $icon_html . $title;
    }

    /**
     * MARK: Nav Menu
     */

    /**
     * Render fields for a single nav menu item.
     *
     * Hooked to `wp_nav_menu_item_custom_fields`. Called once per menu item
     * on the Menus admin page. Field names use array notation keyed by item ID
     * (e.g. `_taw_field[123]`) so that when the whole menu form is submitted
     * each item's values remain distinct in `$_POST`.
     *
     * @param int      $item_id The menu item ID.
     * @param \WP_Post $item    The menu item as a WP_Post object.
     * @param int      $depth   Nesting depth of this item.
     * @param object   $args    Menu arguments.
     * @param int      $id      The nav menu ID.
     * @return void
     */
    public function render_for_nav_menu(int|string $_item_id, \WP_Post $item, int $_depth, mixed $_args, int $_id): void
    {
        wp_nonce_field($this->id . '_nonce_action', $this->id . '_nonce');

        foreach ($this->fields as $field) {
            $meta_key  = $this->prefix . $field['id'];
            $name_attr = $meta_key . '[' . $item->ID . ']';
            $html_id   = $meta_key . '-' . $item->ID;
            $value     = get_post_meta($item->ID, $meta_key, true);
?>
            <p class="taw-nav-field description description-thin">
                <label for="<?php echo esc_attr($html_id); ?>">
                    <?php echo esc_html($field['label'] ?? ''); ?>
                    <?php if (!empty($field['required'])): ?>
                        <span class="taw-required">*</span>
                    <?php endif; ?>
                </label>
                <?php $this->render_nav_menu_field($field, $html_id, $name_attr, $value); ?>
                <?php if (!empty($field['description'])): ?>
                    <span class="description"><?php echo esc_html($field['description']); ?></span>
                <?php endif; ?>
            </p>
        <?php
        }
    }

    /**
     * Render a single field for the nav-menu context.
     *
     * Uses a separate, simplified renderer (rather than reusing render_field) because:
     * - The `name` and `id` attributes differ (array-keyed by item ID).
     * - Complex field types (image, wysiwyg, repeater, color) are intentionally
     *   unsupported in the nav-menu panel; their assets are not loaded on nav-menus.php.
     *
     * Supported types: text, url, number, textarea, select, checkbox.
     *
     * @param array<string,mixed> $field     Field definition array.
     * @param string              $html_id   Unique HTML id attribute value.
     * @param string              $name_attr Input name attribute (e.g. `_taw_field[123]`).
     * @param mixed               $value     Current saved value.
     * @return void
     */
    private function render_nav_menu_field(array $field, string $html_id, string $name_attr, mixed $value): void
    {
        $type        = $field['type'] ?? 'text';
        $placeholder = $field['placeholder'] ?? '';

        switch ($type) {
            case 'text':
            case 'url':
                printf(
                    '<input type="%s" id="%s" name="%s" value="%s" placeholder="%s" class="widefat">',
                    esc_attr($type),
                    esc_attr($html_id),
                    esc_attr($name_attr),
                    esc_attr($value),
                    esc_attr($placeholder)
                );
                break;

            case 'number':
                printf(
                    '<input type="number" id="%s" name="%s" value="%s" class="widefat" min="%s" max="%s" step="%s">',
                    esc_attr($html_id),
                    esc_attr($name_attr),
                    esc_attr($value),
                    esc_attr($field['min'] ?? ''),
                    esc_attr($field['max'] ?? ''),
                    esc_attr($field['step'] ?? '1')
                );
                break;

            case 'textarea':
                printf(
                    '<textarea id="%s" name="%s" class="widefat" rows="%d" placeholder="%s">%s</textarea>',
                    esc_attr($html_id),
                    esc_attr($name_attr),
                    intval($field['rows'] ?? 3),
                    esc_attr($placeholder),
                    esc_textarea($value)
                );
                break;

            case 'select':
                printf('<select id="%s" name="%s" class="widefat">', esc_attr($html_id), esc_attr($name_attr));
                foreach ($field['options'] ?? [] as $opt_value => $opt_label) {
                    printf(
                        '<option value="%s" %s>%s</option>',
                        esc_attr($opt_value),
                        selected($value, $opt_value, false),
                        esc_html($opt_label)
                    );
                }
                echo '</select>';
                break;

            case 'checkbox':
                printf(
                    '<input type="checkbox" id="%s" name="%s" value="1" %s>',
                    esc_attr($html_id),
                    esc_attr($name_attr),
                    checked('1', $value, false)
                );
                break;

            default:
                printf(
                    '<input type="text" id="%s" name="%s" value="%s" placeholder="%s" class="widefat">',
                    esc_attr($html_id),
                    esc_attr($name_attr),
                    esc_attr($value),
                    esc_attr($placeholder)
                );
        }
    }

    /**
     * Save custom fields for a nav menu item.
     *
     * Hooked to `wp_update_nav_menu_item`, which fires once per item when the
     * Menus form is saved. Field values are stored as post meta on the menu
     * item (which is a `nav_menu_item` post internally).
     *
     * Because the same `$_POST` contains data for every item on the page,
     * each field is an array keyed by item ID (e.g. `$_POST['_taw_field'][123]`).
     *
     * @param int   $menu_id          The nav menu ID.
     * @param int   $menu_item_db_id  The menu item's post ID.
     * @param array $args             Sanitized item data passed by WordPress.
     * @return void
     */
    public function save_nav_menu(int $_menu_id, int $menu_item_db_id, array $_args): void
    {
        if (
            !isset($_POST[$this->id . '_nonce']) ||
            !wp_verify_nonce($_POST[$this->id . '_nonce'], $this->id . '_nonce_action')
        ) {
            return;
        }

        if (!current_user_can('edit_theme_options')) {
            return;
        }

        foreach ($this->fields as $field) {
            $meta_key  = $this->prefix . $field['id'];
            $raw_value = isset($_POST[$meta_key][$menu_item_db_id])
                ? wp_unslash($_POST[$meta_key][$menu_item_db_id])
                : null;

            if ($raw_value === null) {
                // Unchecked checkboxes are absent from POST — treat as "0".
                if (($field['type'] ?? '') === 'checkbox') {
                    update_post_meta($menu_item_db_id, $meta_key, '0');
                }
                continue;
            }

            $value = $this->sanitize_field($field, $raw_value);
            update_post_meta($menu_item_db_id, $meta_key, wp_slash($value));
        }
    }

    /**
     * MARK: Assets
     */

    /**
     * Enqueue all admin scripts and styles required by this metabox's fields.
     *
     * Hooked to `admin_enqueue_scripts`. Only runs on post edit screens.
     * Conditionally enqueues Alpine.js, the TAW admin stylesheet, and any
     * field-type-specific assets (image uploader, color picker, post selector,
     * repeater) — including sub-field assets inside repeater definitions.
     *
     * @param string $hook The current admin page hook (e.g. 'post.php').
     * @return void
     */
    public function enqueue_admin_assets(string $hook): void
    {
        $allowed_hooks = $this->type === 'nav_menu'
            ? ['nav-menus.php']
            : ['post.php', 'post-new.php'];

        $term_screen = $this->type !== 'nav_menu'
            && in_array($hook, ['edit-tags.php', 'term.php'], true)
            && in_array($this->currentTaxonomy(), $this->termTaxonomies(), true);

        $user_screen = $this->type !== 'nav_menu'
            && in_array($hook, ['profile.php', 'user-edit.php', 'user-new.php'], true)
            && $this->targetsUsers();

        if (!in_array($hook, $allowed_hooks, true) && !$term_screen && !$user_screen) {
            return;
        }

        // Nav-menu context: only enqueue the stylesheet — no Alpine or complex field assets.
        if ($this->type === 'nav_menu') {
            wp_enqueue_style(
                'taw-metaboxes',
                Framework::url('assets/admin.css'),
                [],
                Framework::version()
            );
            return;
        }

        // A fieldset in the data panel (ADR-0007) has no metabox on this
        // screen, so its admin scripts and styles would be dead weight.
        $post = $term_screen || $user_screen ? null : get_post();
        if ($post instanceof \WP_Post && apply_filters('taw_metabox_ui', 'metabox', $this, $post) === 'panel') {
            return;
        }

        Alpine::enqueue();

        wp_enqueue_style(
            'taw-metaboxes',
            Framework::url('assets/admin.css'),
            [],
            Framework::version()  // Bonus: auto cache-bust with package version
        );

        self::enqueue_field_scripts($this->fields);
    }
    /** The taxonomy of the current Categories/Tags-style admin screen, or ''. */
    private function currentTaxonomy(): string
    {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if ($screen !== null && $screen->taxonomy !== '') {
            return (string) $screen->taxonomy;
        }

        return isset($_GET['taxonomy']) ? sanitize_key(wp_unslash($_GET['taxonomy'])) : '';
    }

    /**
     * Outputs the image-upload JS exactly once, using event delegation so it
     * handles any number of image fields across multiple metabox instances.
     */
    private static function enqueue_image_script(): void
    {
        if (self::$image_script_enqueued) {
            return;
        }

        self::$image_script_enqueued = true;

        add_action('admin_footer', static function () {
        ?>
            <script>
                (function($) {
                    'use strict';

                    // Upload button
                    $(document.body).on('click', '.taw-upload-image', function(e) {
                        e.preventDefault();
                        var $btn = $(this),
                            $wrapper = $btn.closest('.taw-image-field'),
                            $input = $wrapper.find('.taw-image-input'),
                            $preview = $wrapper.find('.taw-image-preview'),
                            $remove = $wrapper.find('.taw-remove-image');

                        var frame = wp.media({
                            title: '<?php echo esc_js(__('Select or Upload Image', 'taw-core')); ?>',
                            button: {
                                text: '<?php echo esc_js(__('Use this image', 'taw-core')); ?>'
                            },
                            multiple: false,
                            library: {
                                type: 'image'
                            }
                        });

                        frame.on('select', function() {
                            var attachment = frame.state().get('selection').first().toJSON();
                            var url = attachment.sizes && attachment.sizes.medium ?
                                attachment.sizes.medium.url :
                                attachment.url;
                            $input.val(attachment.id).trigger('change');
                            $preview.html(
                                '<img src="' + url + '" style="max-width:300px;height:auto;display:block;border:1px solid #ddd;padding:4px;border-radius:4px;">'
                            );
                            $remove.show();
                        });

                        frame.open();
                    });

                    // Remove button
                    $(document.body).on('click', '.taw-remove-image', function(e) {
                        e.preventDefault();
                        var $wrapper = $(this).closest('.taw-image-field');
                        $wrapper.find('.taw-image-input').val('').trigger('change');
                        $wrapper.find('.taw-image-preview').html('');
                        $(this).hide();
                    });
                })(jQuery);
            </script>
        <?php
        });
    }

    /**
     * Recursively collects all field 'type' values from a field definitions array,
     * descending into 'fields' sub-arrays at any nesting depth.
     *
     * Used by enqueue_admin_assets() to determine which asset scripts to load
     * without having to hard-code a maximum nesting level.
     *
     * @param array $fields Field definitions (may contain nested 'fields' arrays).
     * @return string[]     Flat list of all type strings found at any depth.
     */
    private static function collect_field_types(array $fields): array
    {
        $types = [];
        foreach ($fields as $field) {
            $types[] = $field['type'] ?? 'text';
            if (!empty($field['fields'])) {
                $types = array_merge($types, self::collect_field_types($field['fields']));
            }
        }
        return $types;
    }

    /**
     * Enqueue all field-type-specific admin scripts for a given field list.
     *
     * Called by both Metabox and OptionsPage so that repeaters, image pickers,
     * colour pickers, etc. are loaded regardless of which context the fields
     * appear in.
     *
     * @param array $fields Top-level field definitions (nested fields are walked recursively).
     * @return void
     */
    public static function enqueue_field_scripts(array $fields): void
    {
        $all_types = self::collect_field_types($fields);

        if (in_array('image', $all_types, true)) {
            wp_enqueue_media();
            self::enqueue_image_script();
        }

        if (in_array('color', $all_types, true)) {
            wp_enqueue_style('wp-color-picker');
            wp_enqueue_script('wp-color-picker');
            self::enqueue_color_script();
        }

        if (in_array('post_select', $all_types, true)) {
            self::enqueue_post_selector_script();
        }

        if (in_array('files', $all_types, true)) {
            wp_enqueue_media();
            self::enqueue_files_script();
        }

        if (in_array('repeater', $all_types, true)) {
            self::enqueue_repeater_script();
        }

        if (in_array('datepicker', $all_types, true)) {
            wp_enqueue_script('jquery-ui-datepicker');
            self::enqueue_datepicker_script();
        }

        if (in_array('icon', $all_types, true) && Lucide::isEnabled()) {
            Lucide::enqueuePickerAssets();
        }

        if (in_array('json', $all_types, true)) {
            self::enqueue_json_script();
        }
    }

    /**
     * The json field's editor behaviour, printed once via `admin_footer`:
     * parse errors with line and column as you type, and a Format button
     * (pretty-print). Delegated handlers, so repeater rows added later work.
     */
    private static function enqueue_json_script(): void
    {
        if (self::$json_script_enqueued) {
            return;
        }
        self::$json_script_enqueued = true;

        add_action('admin_footer', static function () {
            $i18n = [
                /* translators: 1: line number, 2: column number, 3: the parser's message */
                'at'      => __('Invalid JSON at line %1$s, column %2$s: %3$s', 'taw-core'),
                /* translators: %s: the parser's message */
                'invalid' => __('Invalid JSON: %s', 'taw-core'),
            ];
        ?>
            <style>
                .taw-json-input { font-family: Menlo, Consolas, Monaco, monospace; font-size: 12px; line-height: 1.5; tab-size: 4; white-space: pre; }
                .taw-json-input.is-invalid { border-color: #d63638; box-shadow: 0 0 0 1px #d63638; }
                .taw-json-actions { display: flex; align-items: center; gap: 8px; margin: 6px 0 0; }
                .taw-json-error { color: #d63638; }
            </style>
            <script>
                (function () {
                    var t = <?php echo wp_json_encode($i18n); ?>;
                    function lineCol(text, pos) {
                        var lines = text.slice(0, pos).split('\n');
                        return [lines.length, lines[lines.length - 1].length + 1];
                    }
                    // The first character no valid JSON can continue from: a
                    // prefix that only ends too early isn't an error yet.
                    function scan(text) {
                        if (text.length > 20000) { return null; }
                        for (var i = 1; i <= text.length; i++) {
                            try { JSON.parse(text.slice(0, i)); } catch (e) {
                                var p = /position (\d+)/.exec(e.message);
                                if (!/end of|EOF|unterminated/i.test(e.message) && !(p && +p[1] >= i)) { return i - 1; }
                            }
                        }
                        return null;
                    }
                    function locate(text, msg) {
                        var m = /line (\d+) column (\d+)/i.exec(msg);
                        if (m) { return [m[1], m[2]]; }
                        m = /position (\d+)/i.exec(msg);
                        if (m) { return lineCol(text, +m[1]); }
                        var at = scan(text);
                        return at === null ? null : lineCol(text, at);
                    }
                    // The parser's words without its own position or quoted text.
                    function reason(msg) {
                        return msg.replace(/^JSON\.parse: /, '').replace(/^JSON Parse error: /, '')
                            .replace(/\s+in JSON at position \d+.*$/s, '').replace(/ at line \d+ column \d+.*$/s, '')
                            .replace(/, (\.\.\.)?".*$/s, '');
                    }
                    function check(ta) {
                        var box = ta.closest('.taw-json-field');
                        var out = box ? box.querySelector('.taw-json-error') : null;
                        var text = ta.value, message = '';
                        if (text.trim() !== '') {
                            try { JSON.parse(text); } catch (e) {
                                var at = locate(text, e.message);
                                message = at ? t.at.replace('%1$s', at[0]).replace('%2$s', at[1]).replace('%3$s', reason(e.message))
                                    : t.invalid.replace('%s', reason(e.message));
                            }
                        }
                        if (out) { out.textContent = message; }
                        ta.classList.toggle('is-invalid', message !== '');
                        if (message) { ta.setAttribute('aria-invalid', 'true'); } else { ta.removeAttribute('aria-invalid'); }
                        return message === '';
                    }
                    document.addEventListener('input', function (e) {
                        if (e.target.matches && e.target.matches('textarea.taw-json-input')) { check(e.target); }
                    });
                    document.addEventListener('click', function (e) {
                        var btn = e.target.closest ? e.target.closest('.taw-json-format') : null;
                        if (!btn) { return; }
                        e.preventDefault();
                        var ta = btn.closest('.taw-json-field').querySelector('textarea.taw-json-input');
                        if (!ta || ta.value.trim() === '' || !check(ta)) { return; }
                        ta.value = JSON.stringify(JSON.parse(ta.value), null, 4);
                        ta.dispatchEvent(new Event('change', { bubbles: true }));
                        check(ta);
                    });
                    document.querySelectorAll('textarea.taw-json-input').forEach(check);
                })();
            </script>
        <?php
        });
    }

    /**
     * Outputs the multi-file picker JS exactly once via `admin_footer`.
     *
     * Exposes `window.tawInitFilesPickers(container)` so repeater rows can
     * initialize file pickers for dynamically-added fields.
     */
    private static function enqueue_files_script(): void
    {
        if (self::$files_script_enqueued) {
            return;
        }

        self::$files_script_enqueued = true;

        add_action('admin_footer', static function () {
        ?>
            <script>
                (function($) {
                    'use strict';

                    /**
                     * Initialize all .taw-files-field elements within a container.
                     * Exposed globally so repeater rows can call it for new rows.
                     */
                    window.tawInitFilesPickers = function(container) {
                        $(container).find('.taw-files-field').each(function() {
                            var $wrap = $(this);
                            if ($wrap.data('taw-files-init')) return;
                            $wrap.data('taw-files-init', true);

                            var $input   = $wrap.find('> .taw-files-input');
                            var $preview = $wrap.find('> .taw-files-preview');
                            var $addBtn  = $wrap.find('> .taw-files-add');
                            var limit     = parseInt($wrap.data('limit'), 10) || 0;
                            var fileTypes = $wrap.data('file-types') || '';

                            function getIds() {
                                try { return JSON.parse($input.val() || '[]'); }
                                catch(e) { return []; }
                            }

                            function saveIds(ids) {
                                $input.val(JSON.stringify(ids)).trigger('change');
                            }

                            function updateButton() {
                                var count = getIds().length;
                                $addBtn.prop('disabled', limit > 0 && count >= limit);
                            }

                            function addItem(attachment) {
                                var ids = getIds();
                                if (ids.indexOf(attachment.id) !== -1) return;
                                if (limit > 0 && ids.length >= limit) return;

                                ids.push(attachment.id);
                                saveIds(ids);

                                var isImage = attachment.type === 'image';
                                var thumbUrl = isImage && attachment.sizes && attachment.sizes.thumbnail
                                    ? attachment.sizes.thumbnail.url
                                    : (isImage ? attachment.url : '');

                                var $item = $('<div class="taw-files-item"></div>').attr('data-id', attachment.id);

                                if (isImage && thumbUrl) {
                                    $item.append('<img src="' + thumbUrl + '" alt="">');
                                } else {
                                    $item.append('<span class="taw-files-icon dashicons dashicons-media-default"></span>');
                                    $item.append('<span class="taw-files-name">' + $('<span>').text(attachment.filename || attachment.title || '').html() + '</span>');
                                }
                                $item.append('<button type="button" class="taw-files-remove" title="<?php echo esc_js(__('Remove', 'taw-core')); ?>">&times;</button>');
                                $preview.append($item);
                                updateButton();
                            }

                            // Remove a file
                            $preview.on('click', '.taw-files-remove', function() {
                                var $item   = $(this).closest('.taw-files-item');
                                var removed = parseInt($item.data('id'), 10);
                                saveIds(getIds().filter(function(id) { return id !== removed; }));
                                $item.remove();
                                updateButton();
                            });

                            // Drag-to-reorder
                            $preview.sortable({
                                items: '.taw-files-item',
                                placeholder: 'taw-files-item-placeholder',
                                tolerance: 'pointer',
                                update: function() {
                                    var ids = [];
                                    $preview.find('.taw-files-item').each(function() {
                                        ids.push(parseInt($(this).data('id'), 10));
                                    });
                                    saveIds(ids);
                                }
                            });

                            // Open WP media picker
                            $addBtn.on('click', function() {
                                if (limit > 0 && getIds().length >= limit) return;

                                var cfg = {
                                    title:    '<?php echo esc_js(__('Select or Upload Files', 'taw-core')); ?>',
                                    button:   { text: '<?php echo esc_js(__('Add selected', 'taw-core')); ?>' },
                                    multiple: true
                                };
                                if (fileTypes) cfg.library = { type: fileTypes };

                                var frame = wp.media(cfg);
                                frame.on('select', function() {
                                    frame.state().get('selection').each(function(a) {
                                        addItem(a.toJSON());
                                    });
                                });
                                frame.open();
                            });

                            updateButton();
                        });
                    };

                    $(document).ready(function() {
                        window.tawInitFilesPickers(document.body);
                    });
                })(jQuery);
            </script>
        <?php
        });
    }

    /**
     * Outputs the WP Color Picker init script exactly once via `admin_footer`.
     *
     * Exposes `window.tawInitColorPickers(container)` globally so repeater
     * rows can initialize color pickers for dynamically-added fields.
     *
     * @return void
     */
    private static function enqueue_color_script(): void
    {
        if (self::$color_script_enqueued) {
            return;
        }

        self::$color_script_enqueued = true;

        add_action('admin_footer', static function () {
        ?>
            <script>
                (function($) {
                    'use strict';

                    // Initialize all color pickers found within a container.
                    // We make this a named function so repeaters can call it later.
                    window.tawInitColorPickers = function(container) {
                        $(container).find('.taw-color-input').each(function() {
                            // Skip already-initialized fields
                            if ($(this).closest('.wp-picker-container').length) {
                                return;
                            }

                            $(this).wpColorPicker({
                                change: function(event, ui) {
                                    // Trigger 'input' so Alpine/other listeners can react
                                    $(event.target).val(ui.color.toString()).trigger('input');
                                },
                                clear: function(event) {
                                    $(event.target).val('').trigger('input');
                                }
                            });
                        });
                    };

                    // Initialize on page load
                    $(document).ready(function() {
                        tawInitColorPickers(document.body);
                    });
                })(jQuery);
            </script>
        <?php
        });
    }

    /**
     * Outputs the jQuery UI Datepicker init script exactly once via `admin_footer`.
     *
     * Exposes `window.tawInitDatepickers(container)` so repeater rows can
     * initialize datepickers for dynamically-added fields.
     */
    private static function enqueue_datepicker_script(): void
    {
        if (self::$datepicker_script_enqueued) {
            return;
        }

        self::$datepicker_script_enqueued = true;

        add_action('admin_footer', static function () {
        ?>
            <style>
                /* Field wrapper */
                .taw-datepicker-wrap { position: relative; display: inline-block; }
                .taw-datepicker-wrap .taw-datepicker-icon {
                    position: absolute; right: 8px; top: 50%; transform: translateY(-50%);
                    pointer-events: none; color: #757575;
                }

                /* ---- jQuery UI Datepicker widget ---- */
                .ui-datepicker {
                    z-index: 100500 !important;
                    background: #fff;
                    border: 1px solid #dcdcde;
                    border-radius: 4px;
                    box-shadow: 0 4px 16px rgba(0,0,0,.15);
                    padding: 10px;
                    width: 240px;
                    font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
                    font-size: 13px;
                    color: #1d2327;
                }
                .ui-datepicker .ui-datepicker-header {
                    background: #f6f7f7;
                    border: 1px solid #dcdcde;
                    border-radius: 3px;
                    display: flex;
                    align-items: center;
                    justify-content: space-between;
                    padding: 4px 6px;
                    margin-bottom: 6px;
                }
                .ui-datepicker .ui-datepicker-prev,
                .ui-datepicker .ui-datepicker-next {
                    cursor: pointer;
                    width: 24px; height: 24px;
                    border-radius: 3px;
                    display: flex; align-items: center; justify-content: center;
                    user-select: none;
                    color: #646970;
                    font-size: 16px;
                    line-height: 1;
                }
                .ui-datepicker .ui-datepicker-prev:hover,
                .ui-datepicker .ui-datepicker-next:hover { background: #dcdcde; color: #1d2327; }
                .ui-datepicker .ui-datepicker-prev span,
                .ui-datepicker .ui-datepicker-next span { display: none; }
                .ui-datepicker .ui-datepicker-prev::before { content: "‹"; }
                .ui-datepicker .ui-datepicker-next::before { content: "›"; }
                .ui-datepicker .ui-datepicker-title {
                    flex: 1; text-align: center; font-weight: 600; font-size: 13px;
                    display: flex; align-items: center; justify-content: center; gap: 4px;
                }
                .ui-datepicker .ui-datepicker-title select {
                    font-size: 12px; padding: 2px 4px; border: 1px solid #dcdcde;
                    border-radius: 3px; background: #fff;
                }
                .ui-datepicker table { width: 100%; border-collapse: collapse; }
                .ui-datepicker th {
                    text-align: center; font-size: 11px; font-weight: 600;
                    color: #646970; padding: 4px 2px;
                }
                .ui-datepicker td { padding: 2px; text-align: center; }
                .ui-datepicker td a,
                .ui-datepicker td span {
                    display: block; padding: 4px 2px; border-radius: 3px;
                    text-decoration: none; color: #1d2327; font-size: 12px;
                }
                .ui-datepicker td a:hover { background: #f0f0f1; color: #1d2327; }
                .ui-datepicker td.ui-datepicker-today a { background: #f0f6fc; font-weight: 600; }
                .ui-datepicker td.ui-datepicker-current-day a,
                .ui-datepicker td .ui-state-active {
                    background: #2271b1 !important; color: #fff !important;
                    border-radius: 3px;
                }
                .ui-datepicker td.ui-datepicker-unselectable span { color: #bbb; cursor: default; }
                .ui-datepicker .ui-datepicker-buttonpane {
                    border-top: 1px solid #dcdcde; margin-top: 8px; padding-top: 8px;
                    display: flex; justify-content: space-between;
                }
                .ui-datepicker .ui-datepicker-buttonpane button {
                    background: #fff; border: 1px solid #dcdcde; border-radius: 3px;
                    cursor: pointer; font-size: 12px; padding: 4px 10px; color: #1d2327;
                }
                .ui-datepicker .ui-datepicker-buttonpane button:hover { background: #f6f7f7; }
                .ui-datepicker .ui-datepicker-buttonpane .ui-datepicker-current { color: #2271b1; }
            </style>
            <script>
                (function($) {
                    'use strict';

                    window.tawInitDatepickers = function(container) {
                        $(container).find('.taw-datepicker-input').each(function() {
                            if ($(this).hasClass('hasDatepicker')) {
                                return;
                            }
                            var $input = $(this);
                            $input.datepicker({
                                dateFormat:  $input.data('date-format')  || 'yy-mm-dd',
                                minDate:     $input.data('min-date')     || null,
                                maxDate:     $input.data('max-date')     || null,
                                changeMonth: true,
                                changeYear:  true,
                                onSelect: function(dateText) {
                                    $(this).val(dateText).trigger('change');
                                }
                            });
                        });
                    };

                    $(document).ready(function() {
                        tawInitDatepickers(document.body);
                    });
                })(jQuery);
            </script>
        <?php
        });
    }

    /**
     * Outputs the post selector AJAX + UI script exactly once via `admin_footer`.
     *
     * Localizes `window.tawRest` with the REST API URL and a nonce, then
     * exposes `window.tawInitPostSelectors(container)` so repeater rows can
     * re-initialize selectors for dynamically-added fields.
     *
     * @return void
     */
    private static function enqueue_post_selector_script(): void
    {
        if (self::$post_selector_script_enqueued) {
            return;
        }

        self::$post_selector_script_enqueued = true;

        // Localize REST data so JS knows where to send requests
        add_action('admin_footer', static function () {
            $rest_data = [
                'url'   => esc_url_raw(rest_url('taw/v1/')),
                'nonce' => wp_create_nonce('wp_rest'),
            ];
        ?>
            <script>
                var tawRest = <?php echo wp_json_encode($rest_data); ?>;

                (function($) {
                    'use strict';

                    /**
                     * Debounce helper — delays function execution until the user
                     * stops triggering it for `wait` milliseconds.
                     */
                    function debounce(fn, wait) {
                        var timer;
                        return function() {
                            var context = this,
                                args = arguments;
                            clearTimeout(timer);
                            timer = setTimeout(function() {
                                fn.apply(context, args);
                            }, wait);
                        };
                    }

                    /**
                     * Initialize all post selectors within a container.
                     * Exposed globally so repeaters can call it for new rows.
                     */
                    window.tawInitPostSelectors = function(container) {
                        $(container).find('.taw-post-selector').each(function() {
                            var $wrap = $(this);

                            // Skip already initialized
                            if ($wrap.data('taw-init')) return;
                            $wrap.data('taw-init', true);

                            var $input = $wrap.find('.taw-post-selector-input');
                            var $search = $wrap.find('.taw-post-selector-search');
                            var $results = $wrap.find('.taw-post-selector-results');
                            var $selected = $wrap.find('.taw-post-selector-selected');

                            var multiple = $wrap.data('multiple') === 1;
                            var postTypes = $wrap.data('post-types') || 'post';
                            var max = parseInt($wrap.data('max'), 10) || 0;

                            // Current selection — initialized from pre-fetched data
                            var selection = $wrap.data('selected') || [];

                            // Render the current selection on load
                            renderSelection();

                            // --- Search ---

                            $search.on('input', debounce(function() {
                                var query = $.trim($(this).val());

                                if (query.length < 1) {
                                    $results.empty().hide();
                                    return;
                                }

                                // Build exclude list from current selection
                                var excludeIds = selection.map(function(p) {
                                    return p.id;
                                }).join(',');

                                $.ajax({
                                    url: tawRest.url + 'search-posts',
                                    method: 'GET',
                                    beforeSend: function(xhr) {
                                        xhr.setRequestHeader('X-WP-Nonce', tawRest.nonce);
                                    },
                                    data: {
                                        s: query,
                                        post_type: postTypes,
                                        per_page: 10,
                                        exclude: excludeIds
                                    },
                                    success: function(data) {
                                        renderResults(data);
                                    },
                                    error: function() {
                                        $results.html(
                                            '<div class="taw-ps-no-results"><?php echo esc_js(__('Search failed. Please try again.', 'taw-core')); ?></div>'
                                        ).show();
                                    }
                                });
                            }, 300));

                            // Close results when clicking outside
                            $(document).on('mousedown', function(e) {
                                if (!$(e.target).closest($wrap).length) {
                                    $results.empty().hide();
                                }
                            });

                            // --- Render results dropdown ---

                            function renderResults(posts) {
                                $results.empty();

                                if (!posts.length) {
                                    $results.html(
                                        '<div class="taw-ps-no-results"><?php echo esc_js(__('No posts found.', 'taw-core')); ?></div>'
                                    ).show();
                                    return;
                                }

                                posts.forEach(function(post) {
                                    var $item = $(
                                        '<div class="taw-ps-result">' +
                                        (post.thumbnail ?
                                            '<img src="' + post.thumbnail + '" class="taw-ps-thumb" alt="">' :
                                            '<span class="taw-ps-thumb taw-ps-thumb--empty"></span>') +
                                        '<span class="taw-ps-result-info">' +
                                        '<span class="taw-ps-result-title">' + $('<span>').text(post.title || '<?php echo esc_js(__('(no title)', 'taw-core')); ?>').html() + '</span>' +
                                        '<span class="taw-ps-result-meta">' + post.post_type + ' · ' + post.date + '</span>' +
                                        '</span>' +
                                        '</div>'
                                    );

                                    $item.on('click', function() {
                                        selectPost(post);
                                    });

                                    $results.append($item);
                                });

                                $results.show();
                            }

                            // --- Select a post ---

                            function selectPost(post) {
                                if (!multiple) {
                                    // Single mode: replace
                                    selection = [post];
                                } else {
                                    // Multi mode: add if not at max
                                    if (max > 0 && selection.length >= max) return;
                                    // Prevent duplicates
                                    var exists = selection.some(function(p) {
                                        return p.id === post.id;
                                    });
                                    if (exists) return;
                                    selection.push(post);
                                }

                                updateValue();
                                renderSelection();

                                // Clear and close search
                                $search.val('');
                                $results.empty().hide();

                                // In single mode, hide the search after selection
                                if (!multiple) {
                                    $search.closest('.taw-post-selector-search-wrap').hide();
                                }
                            }

                            // --- Remove a post ---

                            function removePost(postId) {
                                selection = selection.filter(function(p) {
                                    return p.id !== postId;
                                });
                                updateValue();
                                renderSelection();

                                // In single mode, show search again after removal
                                if (!multiple) {
                                    $search.closest('.taw-post-selector-search-wrap').show();
                                }
                            }

                            // --- Render selected posts ---

                            function renderSelection() {
                                $selected.empty();

                                if (!selection.length) {
                                    // Hide search wrap for single mode only if something is selected
                                    if (!multiple) {
                                        $search.closest('.taw-post-selector-search-wrap').show();
                                    }
                                    return;
                                }

                                // In single mode, hide search when we have a selection
                                if (!multiple && selection.length) {
                                    $search.closest('.taw-post-selector-search-wrap').hide();
                                }

                                selection.forEach(function(post) {
                                    var $pill = $(
                                        '<div class="taw-ps-pill" data-id="' + post.id + '">' +
                                        (post.thumbnail ?
                                            '<img src="' + post.thumbnail + '" class="taw-ps-pill-thumb" alt="">' :
                                            '') +
                                        '<span class="taw-ps-pill-title">' + $('<span>').text(post.title || '<?php echo esc_js(__('(no title)', 'taw-core')); ?>').html() + '</span>' +
                                        '<span class="taw-ps-pill-meta">' + post.post_type + '</span>' +
                                        '<button type="button" class="taw-ps-pill-remove" title="<?php echo esc_js(__('Remove', 'taw-core')); ?>">&times;</button>' +
                                        '</div>'
                                    );

                                    $pill.find('.taw-ps-pill-remove').on('click', function() {
                                        removePost(post.id);
                                    });

                                    $selected.append($pill);
                                });

                                // Show count for multi mode with max
                                if (multiple && max > 0) {
                                    $selected.append(
                                        '<div class="taw-ps-count">' + selection.length + ' / ' + max + ' <?php echo esc_js(__('selected', 'taw-core')); ?></div>'
                                    );
                                }
                            }

                            // --- Sync hidden input ---

                            // `change` so a repeater row re-serializes (as the image and
                            // files pickers do): without it a pick inside a row only
                            // reached the repeater's JSON if something else fired later.
                            function updateValue() {
                                if (!multiple) {
                                    $input.val(selection.length ? selection[0].id : '').trigger('change');
                                } else {
                                    var ids = selection.map(function(p) {
                                        return p.id;
                                    });
                                    $input.val(JSON.stringify(ids)).trigger('change');
                                }
                            }
                        });
                    };

                    // Initialize on page load
                    $(document).ready(function() {
                        tawInitPostSelectors(document.body);
                    });

                })(jQuery);
            </script>
        <?php
        });
    }

    /**
     * Outputs the repeater UI script exactly once via `admin_footer`.
     *
     * Enqueues jQuery UI Sortable for drag-and-drop row reordering, then
     * injects the repeater JS which handles add/remove rows, collapse/expand,
     * drag-and-drop, and JSON serialization into the hidden input.
     *
     * @return void
     */
    private static function enqueue_repeater_script(): void
    {
        if (self::$repeater_script_enqueued) {
            return;
        }

        self::$repeater_script_enqueued = true;

        // We need jQuery UI Sortable for drag-and-drop reordering
        wp_enqueue_script('jquery-ui-sortable');

        add_action('admin_footer', static function () {
        ?>
            <script>
                (function($) {
                    'use strict';

                    function debounce(fn, wait) {
                        var timer;
                        return function() {
                            var context = this,
                                args = arguments;
                            clearTimeout(timer);
                            timer = setTimeout(function() {
                                fn.apply(context, args);
                            }, wait);
                        };
                    }

                    // initRepeater is called for every .taw-repeater on page load,
                    // and again for any nested repeaters that appear inside newly added rows.
                    function initRepeater($repeater) {
                        if ($repeater.data('taw-repeater-init')) return;
                        $repeater.data('taw-repeater-init', true);

                        var $input  = $repeater.children('.taw-repeater-input');
                        var $rows   = $repeater.children('.taw-repeater-rows');
                        var $addBtn = $repeater.children('.taw-repeater-add');
                        // Read the <template> content via .content DocumentFragment clone.
                        // tmplEl.innerHTML is unreliable for <template> elements — in some
                        // browser/jQuery combinations the element reports no DOM children
                        // (content lives in .content, a DocumentFragment) and returns ''.
                        // Cloning .content into a throwaway div gives a correct serialization.
                        var tmplEl = $repeater.children('.taw-repeater-template')[0];
                        var template = '';
                        if (tmplEl) {
                            var _tmpDiv = document.createElement('div');
                            _tmpDiv.appendChild(tmplEl.content.cloneNode(true));
                            template = _tmpDiv.innerHTML;
                        }
                        var max = parseInt($repeater.data('max'), 10) || 0;
                        var min = parseInt($repeater.data('min'), 10) || 0;
                        var isReadonly = $repeater.data('readonly') === 1;

                        // Each repeater has its own placeholder (e.g. __TAWRPT__taw_outer__)
                        // so nested repeater templates are never corrupted by the outer replace.
                        var placeholder = $repeater.data('placeholder');
                        var placeholderRe = new RegExp(placeholder.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'), 'g');

                        // Build a regex scoped to this repeater's field ID so serialize()
                        // never picks up inputs that belong to a nested repeater's rows.
                        // Matches: taw_repeater[this_field_id][any_index][sub_field_id]
                        var fieldId = $repeater.data('field-id');
                        var escapedFieldId = fieldId.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
                        var nameRe = new RegExp('^taw_repeater\\[' + escapedFieldId + '\\]\\[[^\\]]+\\]\\[([^\\]]+)\\]$');

                        // Counter for unique indexes — timestamp avoids collisions
                        var nextIndex = Date.now();

                        // --- Tabbed layout support ---
                        var layout = $repeater.data('layout') || '';
                        var isTabbed = layout === 'tabbed_horizontal' || layout === 'tabbed_vertical';
                        var activeTabIndex = 0;
                        var $tabNav = null;
                        var reorderHint = <?php echo wp_json_encode(__('Drag to reorder (or Alt + arrow keys)', 'taw-core')); ?>;

                        // In tabbed mode the tabs carry the order: reordering moves a
                        // tab, never its row, because moving a row in the DOM reloads
                        // any wysiwyg iframe inside it. rowsInOrder() is what
                        // serialize() reads, so the saved order is the tabs' order.
                        function rowsInOrder() {
                            var order = [];
                            if (isTabbed && $tabNav) {
                                $tabNav.children('.taw-repeater-tab').each(function() {
                                    var row = $(this).data('row');
                                    if (row && row.parentNode === $rows[0]) order.push(row);
                                });
                            }
                            $rows.children('.taw-repeater-row').each(function() {
                                if (order.indexOf(this) === -1) order.push(this);
                            });
                            return $(order);
                        }

                        function tabIndex(tab) {
                            return $tabNav.children('.taw-repeater-tab').index(tab);
                        }

                        // After the tabs changed order: renumber, keep the same row
                        // open, save the new order.
                        function tabsReordered() {
                            var active = tabIndex($tabNav.children('.taw-repeater-tab.active'));
                            updateNumbers();
                            setActiveTab(active < 0 ? 0 : active);
                            serialize();
                        }

                        function moveTab($tab, step) {
                            var $tabs = $tabNav.children('.taw-repeater-tab');
                            var to = $tabs.index($tab) + step;
                            if (to < 0 || to >= $tabs.length) return;
                            if (step < 0) {
                                $tab.insertBefore($tabs.eq(to));
                            } else {
                                $tab.insertAfter($tabs.eq(to));
                            }
                            $tab.trigger('focus');
                            tabsReordered();
                        }

                        function rebuildTabs() {
                            var $order = rowsInOrder();
                            $tabNav.children('.taw-repeater-tab').remove();
                            $order.each(function(i) {
                                var $row = $(this);
                                var $tab = $('<button type="button" class="taw-repeater-tab">').data('row', this);
                                $tab.append('<span class="taw-repeater-tab-label">#' + (i + 1) + '</span>');
                                if (!isReadonly) {
                                    $tab.attr('title', reorderHint);
                                    $tab.on('keydown', function(e) {
                                        if (!e.altKey || e.ctrlKey || e.metaKey || e.shiftKey) return;
                                        var back = e.key === 'ArrowLeft' || e.key === 'ArrowUp';
                                        var forward = e.key === 'ArrowRight' || e.key === 'ArrowDown';
                                        if (!back && !forward) return;
                                        e.preventDefault();
                                        setActiveTab(tabIndex(this));
                                        moveTab($(this), back ? -1 : 1);
                                    });
                                }
                                if (!isReadonly) {
                                    var $x = $('<span class="taw-repeater-tab-remove" title="Remove">&times;</span>');
                                    $x.on('click', function(e) {
                                        e.stopPropagation();
                                        var count = $rows.children('.taw-repeater-row').length;
                                        if (min > 0 && count <= min) return;
                                        $row.remove();
                                        var newCount = $rows.children('.taw-repeater-row').length;
                                        var newActive = Math.min(activeTabIndex, Math.max(0, newCount - 1));
                                        rebuildTabs();
                                        if (newCount > 0) setActiveTab(newActive);
                                        updateButtonState();
                                        serialize();
                                    });
                                    $tab.append($x);
                                }
                                $tab.on('click', function() { setActiveTab(tabIndex(this)); });
                                $tab.insertBefore($tabNav.children('.taw-repeater-tab-add'));
                            });
                        }

                        function setActiveTab(index) {
                            activeTabIndex = index;
                            rowsInOrder().each(function(i) {
                                $(this).children('.taw-repeater-row-content').toggle(i === index);
                            });
                            $tabNav.children('.taw-repeater-tab').each(function(i) {
                                $(this).toggleClass('active', i === index);
                            });
                        }

                        function initTabbedUI() {
                            $tabNav = $('<div class="taw-repeater-tab-nav">');
                            $tabNav.insertBefore($rows);

                            // Move the Add button into the tab nav and compact its label
                            $addBtn.addClass('taw-repeater-tab-add').text('+').appendTo($tabNav);

                            // Hide all row headers; hide all row content (setActiveTab reveals one)
                            $rows.children('.taw-repeater-row').children('.taw-repeater-row-header').hide();
                            $rows.children('.taw-repeater-row').children('.taw-repeater-row-content').hide();

                            rebuildTabs();
                            if ($rows.children('.taw-repeater-row').length > 0) {
                                setActiveTab(0);
                            }

                            // Drag a tab to reorder. Tabs are buttons, which jQuery UI
                            // cancels by default; only the × is excluded here. The
                            // distance keeps a plain click a click.
                            if (!isReadonly) {
                                $tabNav.sortable({
                                    items: '> .taw-repeater-tab',
                                    cancel: '.taw-repeater-tab-remove',
                                    axis: layout === 'tabbed_vertical' ? 'y' : false,
                                    distance: 4,
                                    tolerance: 'pointer',
                                    placeholder: 'taw-repeater-tab-placeholder',
                                    forcePlaceholderSize: true,
                                    start: function(e, ui) {
                                        // jQuery UI copies the tab's classes onto the
                                        // placeholder; it must not count as a tab.
                                        ui.placeholder.removeClass('taw-repeater-tab active')
                                            .outerWidth(ui.item.outerWidth())
                                            .outerHeight(ui.item.outerHeight());
                                        setActiveTab(tabIndex(ui.item));
                                    },
                                    update: tabsReordered
                                });
                                // jQuery UI only sees floated or inline items as a row;
                                // flex items count as stacked, so horizontal tabs never
                                // swap. Treat them as floats (wrapped rows still work).
                                var tabSortable = $tabNav.sortable('instance');
                                if (layout === 'tabbed_horizontal' && tabSortable) {
                                    tabSortable._isFloating = function() { return true; };
                                }
                            }
                        }

                        // --- Add Row ---

                        $addBtn.on('click', function() {
                            if (isReadonly) return;
                            if (max > 0 && $rows.children('.taw-repeater-row').length >= max) {
                                return;
                            }

                            var newIndex = nextIndex++;
                            var rowHtml = template.replace(placeholderRe, newIndex);
                            var $row = $(rowHtml);

                            $rows.append($row);

                            // Initialize JS-dependent fields, including any nested repeaters
                            initFieldsInRow($row);

                            if (isTabbed) {
                                $row.children('.taw-repeater-row-header').hide();
                                $row.children('.taw-repeater-row-content').hide();
                                rebuildTabs();
                                setActiveTab($rows.children('.taw-repeater-row').length - 1);
                            }

                            updateNumbers();
                            updateButtonState();
                            serialize();
                        });

                        // --- Remove Row (accordion mode only; tabbed uses tab × button) ---

                        $rows.on('click', '.taw-repeater-row-remove', function(e) {
                            if (isTabbed || isReadonly) return;
                            e.preventDefault();
                            var $row = $(this).closest('.taw-repeater-row');
                            var count = $rows.children('.taw-repeater-row').length;

                            if (min > 0 && count <= min) return;

                            $row.slideUp(200, function() {
                                $row.remove();
                                updateNumbers();
                                updateButtonState();
                                serialize();
                            });
                        });

                        // --- Collapse/Expand Row (accordion mode only) ---

                        $rows.on('click', '.taw-repeater-row-toggle', function(e) {
                            if (isTabbed) return;
                            e.preventDefault();
                            var $row = $(this).closest('.taw-repeater-row');
                            var $content = $row.children('.taw-repeater-row-content');
                            $content.slideToggle(150);
                            $(this).text($content.is(':visible') ? '▾' : '▸');
                        });

                        // --- Sortable (accordion mode only) ---

                        if (!isTabbed && !isReadonly) {
                            $rows.sortable({
                                handle: '.taw-repeater-row-drag',
                                axis: 'y',
                                placeholder: 'taw-repeater-row-placeholder',
                                tolerance: 'pointer',
                                start: function(e, ui) {
                                    ui.placeholder.height(ui.item.outerHeight());
                                },
                                update: function() {
                                    updateNumbers();
                                    serialize();
                                }
                            });
                        }

                        // --- Initialize JS fields in a row (including nested repeaters) ---

                        function initFieldsInRow($row) {
                            if (typeof window.tawInitColorPickers === 'function') {
                                window.tawInitColorPickers($row[0]);
                            }
                            if (typeof window.tawInitPostSelectors === 'function') {
                                window.tawInitPostSelectors($row[0]);
                            }
                            if (typeof window.tawInitFilesPickers === 'function') {
                                window.tawInitFilesPickers($row[0]);
                            }
                            // wp_editor() already printed each wysiwyg sub-field's full
                            // markup server-side, but WordPress only auto-boots the
                            // TinyMCE/Quicktags instances that existed at page load —
                            // a row cloned from the <template> needs its editor(s)
                            // wired up explicitly or it's just an inert textarea.
                            if (window.wp && wp.editor && typeof wp.editor.initialize === 'function') {
                                $row.find('textarea.wp-editor-area').each(function() {
                                    var editorId = $(this).attr('id');
                                    if (editorId) {
                                        wp.editor.initialize(editorId, { tinymce: true, quicktags: true });
                                    }
                                });
                            }
                            // Recursively initialize any nested repeaters in the new row
                            $row.find('.taw-repeater').each(function() {
                                initRepeater($(this));
                            });
                        }

                        // --- Update row numbers ---

                        function updateNumbers() {
                            if (isTabbed && $tabNav) {
                                $tabNav.children('.taw-repeater-tab').each(function(i) {
                                    $(this).children('.taw-repeater-tab-label').text('#' + (i + 1));
                                });
                            } else {
                                $rows.children('.taw-repeater-row').each(function(i) {
                                    $(this).children('.taw-repeater-row-header').find('.taw-repeater-row-title').text('#' + (i + 1));
                                });
                            }
                        }

                        // --- Update add button state ---

                        function updateButtonState() {
                            var count = $rows.children('.taw-repeater-row').length;
                            $addBtn.prop('disabled', isReadonly || (max > 0 && count >= max));
                        }

                        // --- Serialize all rows into the hidden input ---
                        // Uses nameRe (scoped to this field ID) so inputs from nested
                        // repeater rows are not mistakenly included in this level's data.

                        // Guard flag — prevents re-entrant calls that would otherwise loop
                        // when a nested repeater's $input.trigger('change') bubbles up and
                        // fires this serialize() again before it has finished.
                        var _serializing = false;

                        function serialize() {
                            if (_serializing) return;
                            _serializing = true;

                            var data = [];

                            rowsInOrder().each(function() {
                                var $row = $(this);
                                var rowData = {};

                                $row.find('input, select, textarea').each(function() {
                                    var $el = $(this);
                                    var name = $el.attr('name');
                                    if (!name) return;

                                    // Only collect fields belonging to this repeater level
                                    var match = name.match(nameRe);
                                    if (!match) return;

                                    var subKey = match[1];

                                    // Checkboxes: the checkbox value wins over the paired hidden "0"
                                    if ($el.attr('type') === 'checkbox') {
                                        rowData[subKey] = $el.is(':checked') ? '1' : '0';
                                        return;
                                    }

                                    if ($el.attr('type') === 'hidden') {
                                        // Skip hidden fields paired with a checkbox of the same name
                                        if ($row.find('input[type="checkbox"][name="' + name + '"]').length) return;

                                        // If this hidden input belongs to a nested repeater,
                                        // flush that repeater NOW before we read its value.
                                        // This guarantees we capture the user's latest edits
                                        // even if the debounce hasn't fired yet.
                                        // The _serializing guard above prevents the change event
                                        // emitted by the child from re-entering this serialize().
                                        if ($el.hasClass('taw-repeater-input')) {
                                            $el.closest('.taw-repeater').trigger('taw-flush-serialize');
                                        }
                                    }

                                    rowData[subKey] = $el.val();
                                });

                                if (Object.keys(rowData).length) {
                                    data.push(rowData);
                                }
                            });

                            $input.val(JSON.stringify(data));
                            // Notify ancestor repeaters so they can re-serialize
                            // their own hidden inputs with the updated nested data.
                            _serializing = false;
                            $input.trigger('change');
                        }

                        // --- Listen for changes ---

                        var debouncedSerialize = debounce(serialize, 200);

                        $rows.on('change input', 'input, select, textarea', function(e) {
                            // A hidden input changing means a nested repeater just serialized.
                            // Skip the debounce so the parent captures the latest nested data
                            // immediately — otherwise a 200ms gap lets the user save stale data.
                            if ($(e.target).attr('type') === 'hidden') {
                                serialize();
                            } else {
                                debouncedSerialize();
                            }
                        });

                        // Expose serialize via a custom event so the pre-submit flush
                        // (registered below) can invoke it without breaking the closure.
                        $repeater.on('taw-flush-serialize', serialize);

                        updateButtonState();

                        if (isTabbed) {
                            initTabbedUI();
                        }
                    }

                    $(document).ready(function() {
                        // Initialize all top-level repeaters; nested ones are initialized
                        // recursively by initFieldsInRow when a new outer row is added.
                        $('.taw-repeater').each(function() {
                            initRepeater($(this));
                        });

                        // Visual (TinyMCE) editors in repeater rows type into an
                        // iframe, so their textarea, which serialize() reads, only
                        // changes when the editor saves. Save it as the user types,
                        // and re-serialize the row's repeater whenever it saves:
                        // the block editor saves metaboxes with tinymce.triggerSave()
                        // and a fetch, never a form submit, so the pre-submit flush
                        // below never runs there.
                        function watchRowEditor(editor) {
                            if (editor.tawRepeaterWatched) return;
                            var textarea = editor.getElement && editor.getElement();
                            if (!textarea || !$(textarea).closest('.taw-repeater-row').length) return;
                            editor.tawRepeaterWatched = true;

                            // Bound at init, after the plugins' own SaveContent
                            // handlers (WordPress's removep, and its "keep the
                            // textarea while hidden" rule), so e.content is final.
                            function bind() {
                                editor.on('SaveContent', function(e) {
                                    if (e.element !== textarea) return;
                                    if (!editor.isHidden()) textarea.value = e.content;
                                    $(textarea).closest('.taw-repeater').trigger('taw-flush-serialize');
                                });
                                editor.on('input change undo redo', debounce(function() {
                                    if (!editor.removed && !editor.isHidden()) editor.save();
                                }, 200));
                            }
                            if (editor.initialized) {
                                bind();
                            } else {
                                editor.on('init', bind);
                            }
                        }

                        if (window.tinymce) {
                            $.each(window.tinymce.editors || [], function(_, editor) {
                                watchRowEditor(editor);
                            });
                            window.tinymce.on('AddEditor', function(e) {
                                watchRowEditor(e.editor);
                            });
                        }

                        // Pre-submit flush: serialize all repeaters synchronously before
                        // the form is sent so that debounce lag never causes stale data.
                        // Repeaters are triggered in reverse DOM order (innermost first)
                        // so each child updates its hidden input before its parent reads it.
                        $('form#post, form#post-new, form[action="options.php"], form#edittag, form#your-profile, form#createuser').one('submit.tawRepeater', function() {
                            var $all = $(this).find('.taw-repeater').get().reverse();
                            $.each($all, function(_, el) {
                                $(el).trigger('taw-flush-serialize');
                            });
                        });
                    });
                })(jQuery);
            </script>
        <?php
        });
    }

    /**
     * Enqueue shared metabox assets (CSS/JS) exactly once.
     *
     * Reserved for global admin styles or scripts that should only be
     * loaded a single time regardless of how many Metabox instances exist.
     *
     * @return void
     */
    public function enqueue_assets(): void
    {
        if (self::$assets_enqueued) {
            return;
        }

        self::$assets_enqueued = true;

        // Enqueue additional CSS/JS on the admin for custom styling and functionality for the metaboxes
        // add_action('admin_enqueue_scripts', function () {
        //     wp_enqueue_style('taw-metaboxes', get_template_directory_uri() . '/inc/metaboxes/metaboxes.css', [], '1.0');
        // });
    }

    /*
     * MARK: Render 
     */

    /**
     * Render the metabox HTML inside the WordPress editor.
     *
     * Outputs a nonce field for security, initialises an Alpine.js reactive
     * data object pre-populated with saved meta values, then loops over all
     * registered fields — applying conditional visibility and optional widths.
     *
     * @param \WP_Post $post The post currently being edited.
     * @return void
     */
    public function render(\WP_Post $post): void
    {
        if (is_callable($this->show_on) && !call_user_func($this->show_on, $post)) {
            return;
        }

        wp_nonce_field($this->id . '_nonce_action', $this->id . '_nonce');

        $this->store = new PostMetaStore();
        $this->render_fields_container($post->ID);
    }

    /**
     * The fields grid shared by every screen (post metabox, term Add/Edit):
     * an Alpine.js reactive object pre-populated with the stored values, then
     * every field row, flat or in tabs. Reads through {@see self::$store}.
     *
     * @param int $object_id The post or term being edited; 0 on a term's Add screen.
     */
    private function render_fields_container(int $object_id): void
    {
        // Build initial field values for Alpine.js reactive state
        $initial_values = [];
        foreach ($this->fields as $field) {
            $field_id = $this->prefix . $field['id'];
            $raw = $this->read_value($object_id, $field_id) ?: '';
            // Rich-text meta (wysiwyg, etc.) is stored with HTML entities baked in
            // (e.g. a literal " saved as &quot;) — decode before JSON-encoding so
            // this mirrors what a <textarea>/<input> actually exposes via .value,
            // and so esc_attr() doesn't leave a real "&quot;" in the markup that
            // the browser HTML-decodes back into a raw, JS-breaking " inside x-data.
            $initial_values[$field_id] = is_string($raw)
                ? html_entity_decode($raw, ENT_QUOTES | ENT_HTML5, 'UTF-8')
                : $raw;
        }
        ?>

        <div class="fields-container"
            x-data="{ fields: <?php echo esc_attr(wp_json_encode($initial_values, JSON_UNESCAPED_UNICODE)); ?> }"
            x-init="
            // Watch all inputs within this metabox and sync to reactive state.
            // A checkbox's value is always '1': use '0' when unchecked, as the form posts it.
            $el.querySelectorAll('input, select, textarea').forEach(el => {
                if (el.name && fields.hasOwnProperty(el.name)) {
                    const read = () => el.type === 'checkbox' && !el.checked ? '0' : el.value;
                    el.addEventListener('input', () => { fields[el.name] = read(); });
                    el.addEventListener('change', () => { fields[el.name] = read(); });
                }
            });
         ">

            <?php
            $tab_groups = $this->resolve_tab_groups();

            if ($tab_groups === []) {
                foreach ($this->fields as $field) {
                    $this->render_field_row($field, $object_id);
                }
            } else {
                // Fields no tab claims stay visible above the tab bar — never
                // silently dropped, since save() still walks every field and
                // would blank the ones the form didn't post.
                $tabbed_ids = array_merge(...array_map(
                    static fn (array $group): array => array_column($group['fields'], 'id'),
                    $tab_groups
                ));

                foreach ($this->fields as $field) {
                    if (!in_array($field['id'], $tabbed_ids, true)) {
                        $this->render_field_row($field, $object_id);
                    }
                }

                $this->render_tabs($tab_groups, $object_id);
            }
            ?>
        </div>
        <?php
    }

    /**
     * Pair each configured tab with the field definitions it lists.
     *
     * Fields are matched against `$this->fields` by ID and keep their declared
     * order. Tabs that resolve to no fields (e.g. a mistyped field ID) are
     * dropped so the bar never shows an empty tab. An empty result means the
     * metabox has no usable tabs and renders as a flat list.
     *
     * @return array<int, array{tab: array<string, mixed>, fields: array<int, array<string, mixed>>}>
     */
    private function resolve_tab_groups(): array
    {
        $groups = [];

        foreach ($this->tabs as $tab) {
            $listed = (array) ($tab['fields'] ?? []);
            $fields = array_values(array_filter(
                $this->fields,
                static fn (array $field): bool => in_array($field['id'], $listed, true)
            ));

            if ($fields !== []) {
                $groups[] = ['tab' => $tab, 'fields' => $fields];
            }
        }

        return $groups;
    }

    /**
     * Render one field's grid cell: label, control, conditions, description.
     *
     * Shared by the flat and tabbed layouts so both stay identical.
     *
     * @param array<string, mixed> $field     Field definition.
     * @param int                  $object_id The post or term being edited (0: a term's Add screen).
     * @return void
     */
    private function render_field_row(array $field, int $object_id): void
    {
        $field_id       = $this->prefix . $field['id'];
        $value          = $this->read_value($object_id, $field_id);
        $has_conditions = !empty($field['conditions']);
        ?>

        <div class="field"
            style="--span: <?php echo esc_attr($field['width'] ?? '100'); ?>;"
            <?php if ($has_conditions): ?>
            x-show="<?php echo esc_attr($this->build_conditions_expression($field['conditions'])); ?>"
            x-cloak
            <?php endif; ?>>

            <div class="field-and-label">
                <label for="<?php echo esc_attr($field_id); ?>" class="field-label">
                    <?php echo esc_html($field['label'] ?? ''); ?>
                    <?php if (!empty($field['required'])): ?>
                        <span class="taw-required">*</span>
                    <?php endif; ?>
                    <?php $this->render_readonly_lock_icon($field); ?>
                </label>
                <?php $this->render_field($field, $field_id, $value, $object_id); ?>
                <?php self::render_rejected_note($this->refilled[$field_id] ?? null); ?>
            </div>

            <?php if (!empty($field['description'])): ?>
                <p class="description"><?php echo esc_html($field['description']); ?></p>
            <?php endif; ?>
        </div>

        <?php
    }

    /**
     * MARK: Renderers
     */

    /**
     * Render a single field's HTML by its type.
     *
     * Delegates to the appropriate inline renderer (or sub-method) based on
     * `$field['type']`. Supported types: text, url, number, textarea, wysiwyg,
     * select, checkbox, color, range, image, group, post_select, repeater.
     *
     * @param array<string, mixed> $field    Field definition array.
     * @param string               $field_id Full meta key including prefix (e.g. '_taw_heading').
     * @param mixed                $value    Current saved value for this field.
     * @param int|null             $post_id  ID of the post being edited, or null inside templates.
     * @return void
     */
    private function render_field(array $field, string $field_id, mixed $value, ?int $post_id = null): void
    {
        $type        = $field['type'] ?? 'text';
        $placeholder = $field['placeholder'] ?? '';
        $tabs  = $field['tabs'] ?? null;

        // Readonly fields render as non-interactive text instead of an <input> —
        // group/repeater are excluded here because they propagate readonly onto
        // their sub-fields instead (see their case blocks below), preserving
        // their own wrapper markup.
        if (!empty($field['readonly']) && !in_array($type, ['group', 'repeater'], true)) {
            $this->render_readonly_field($field, $value);
            return;
        }

        switch ($type) {

            /* ---- MARK: Text ---- */
            case 'text':
                printf(
                    '<input type="text" id="%s" name="%s" value="%s" placeholder="%s" class="regular-text">',
                    esc_attr($field_id),
                    esc_attr($field_id),
                    esc_attr($value),
                    esc_attr($placeholder)
                );
                break;

            /* ---- MARK: URL ---- */
            case 'url':
                printf(
                    '<input type="url" id="%s" name="%s" value="%s" placeholder="%s" class="regular-text">',
                    esc_attr($field_id),
                    esc_attr($field_id),
                    esc_url($value),
                    esc_attr($placeholder)
                );
                break;

            /* ---- MARK: Number ---- */
            case 'number':
                printf(
                    '<input type="number" id="%s" name="%s" value="%s" placeholder="%s" class="small-text" min="%s" max="%s" step="%s">',
                    esc_attr($field_id),
                    esc_attr($field_id),
                    esc_attr($value),
                    esc_attr($placeholder),
                    esc_attr($field['min'] ?? ''),
                    esc_attr($field['max'] ?? ''),
                    esc_attr($field['step'] ?? '1')
                );
                break;

            /* ---- MARK: Textarea ---- */
            case 'textarea':
                // Allow for custom snippets (e.g., code, shortcodes) by not escaping the value. The placeholder can still be escaped.
                printf(
                    '<textarea id="%s" name="%s" rows="%d" class="large-text" placeholder="%s">%s</textarea>',
                    esc_attr($field_id),
                    esc_attr($field_id),
                    intval($field['rows'] ?? 4),
                    esc_attr($placeholder),
                    esc_textarea($value)
                );
                break;

            /* ---- MARK: WYSIWYG ---- */
            case 'wysiwyg':
                // WordPress core silently disables the rich "Visual"/TinyMCE
                // toolbar for any editor_id containing "[" (see
                // wp-includes/class-wp-editor.php), which every repeater
                // sub-field's $field_id has — e.g.
                // "taw_repeater[sections][0][body]". Give the editor its own
                // bracket-free id (character-substitution only, so the
                // placeholder substring the repeater JS swaps per-row stays
                // byte-identical — see enqueue_repeater_script()) while
                // $field_id itself stays the POST field name.
                $editor_id = str_replace(['[', ']'], ['-', ''], $field_id);
                wp_editor($value ?: '', $editor_id, [
                    'textarea_name' => $field_id,
                    'textarea_rows' => intval($field['rows'] ?? 8),
                    'media_buttons' => $field['media_buttons'] ?? true,
                    'teeny'         => $field['teeny'] ?? false,
                ]);
                break;

            /* ---- MARK: Select ---- */
            case 'select':
                $options = $field['options'] ?? [];
                printf('<select id="%s" name="%s">', esc_attr($field_id), esc_attr($field_id));
                foreach ($options as $opt_value => $opt_label) {
                    printf(
                        '<option value="%s" %s>%s</option>',
                        esc_attr($opt_value),
                        selected($value, $opt_value, false),
                        esc_html($opt_label)
                    );
                }
                echo '</select>';
                break;

            /* ---- MARK: Checkbox ---- */
            case 'checkbox':
                printf(
                    '<input type="hidden" name="%s" value="0">',
                    esc_attr($field_id)
                );
                printf(
                    '<label class="taw-toggle"><input type="checkbox" id="%s" name="%s" value="1" %s><span class="taw-toggle-slider"></span></label>',
                    esc_attr($field_id),
                    esc_attr($field_id),
                    checked($value, '1', false) // Returns 'checked="checked"' or ''
                );
                break;

            /* ---- MARK: Color Picker ---- */
            case 'color':
                $default_color = $field['default'] ?? '';
                printf(
                    '<input type="text" id="%s" name="%s" value="%s" class="taw-color-input" data-default-color="%s">',
                    esc_attr($field_id),
                    esc_attr($field_id),
                    esc_attr($value),
                    esc_attr($default_color)
                );
                break;

            /* ---- MARK: Datepicker ---- */
            case 'datepicker':
                printf(
                    '<div class="taw-datepicker-wrap"><input type="text" id="%s" name="%s" value="%s" placeholder="%s" class="regular-text taw-datepicker-input" data-date-format="%s" data-min-date="%s" data-max-date="%s" autocomplete="off"><span class="taw-datepicker-icon dashicons dashicons-calendar-alt"></span></div>',
                    esc_attr($field_id),
                    esc_attr($field_id),
                    esc_attr($value),
                    esc_attr($placeholder ?: ($field['date_format'] ?? 'YYYY-MM-DD')),
                    esc_attr($field['date_format'] ?? 'yy-mm-dd'),
                    esc_attr($field['min_date'] ?? ''),
                    esc_attr($field['max_date'] ?? '')
                );
                break;

            /* ---- MARK: Range ---- */
            case 'range':
                $min  = $field['min']  ?? 0;
                $max  = $field['max']  ?? 100;
                $step = $field['step'] ?? 1;
                $unit = $field['unit'] ?? '';  // e.g. 'px', '%', 'ms'
                $current = $value !== '' ? $value : ($field['default'] ?? $min);
        ?>
                <div
                    class="taw-range-field"
                    x-data="{ val: <?php echo floatval($current); ?> }">
                    <div class="taw-range-controls">
                        <input
                            type="range"
                            id="<?php echo esc_attr($field_id); ?>"
                            name="<?php echo esc_attr($field_id); ?>"
                            min="<?php echo esc_attr($min); ?>"
                            max="<?php echo esc_attr($max); ?>"
                            step="<?php echo esc_attr($step); ?>"
                            x-model="val"
                            value="<?php echo esc_attr($current); ?>">
                        <span class="taw-range-value">
                            <span x-text="val"></span><?php echo esc_html($unit); ?>
                        </span>
                    </div>
                    <span class="taw-range-limits">
                        <?php echo esc_html($min . $unit); ?> — <?php echo esc_html($max . $unit); ?>
                    </span>
                </div>
            <?php
                break;

            /* ---- MARK: Image ---- */
            case 'image':
                $image_url = $value ? wp_get_attachment_url(absint($value)) : '';
            ?>
                <div class="taw-image-field">
                    <input type="hidden"
                        class="taw-image-input"
                        id="<?php echo esc_attr($field_id); ?>"
                        name="<?php echo esc_attr($field_id); ?>"
                        value="<?php echo esc_attr($value); ?>">

                    <div class="taw-image-preview" style="margin-bottom: 10px;">
                        <?php if ($image_url): ?>
                            <img src="<?php echo esc_url($image_url); ?>"
                                style="max-width:300px;height:auto;display:block;border:1px solid #ddd;padding:4px;border-radius:4px;">
                        <?php endif; ?>
                    </div>

                    <button type="button" class="button taw-upload-image">
                        <?php esc_html_e('Select Image', 'taw-core'); ?>
                    </button>
                    <button type="button" class="button taw-remove-image"
                        style="<?php echo $value ? '' : 'display:none;'; ?>">
                        <?php esc_html_e('Remove Image', 'taw-core'); ?>
                    </button>
                </div>
            <?php break;

            /* ---- MARK: Icon (Lucide) ---- */
            case 'icon':
                if (!Lucide::isEnabled()) {
            ?>
                    <p class="description">
                        <?php esc_html_e('Lucide icons aren\'t enabled for this site — call TAW\\Core\\Icons\\Lucide::enable() in customizations.php before Theme::boot().', 'taw-core'); ?>
                    </p>
                <?php
                    break;
                }

                $icon_name = (string) $value;
            ?>
                <div class="taw-icon-field">
                    <input type="hidden"
                        class="taw-icon-input"
                        id="<?php echo esc_attr($field_id); ?>"
                        name="<?php echo esc_attr($field_id); ?>"
                        value="<?php echo esc_attr($icon_name); ?>">

                    <div class="taw-icon-preview">
                        <?php if ($icon_name): ?>
                            <?php echo Lucide::render($icon_name, ['class' => 'taw-icon-preview__svg']); ?>
                            <span class="taw-icon-preview__name"><?php echo esc_html($icon_name); ?></span>
                        <?php else: ?>
                            <span class="taw-icon-preview__empty"><?php esc_html_e('No icon selected', 'taw-core'); ?></span>
                        <?php endif; ?>
                    </div>

                    <button type="button" class="button taw-icon-choose">
                        <?php esc_html_e('Choose Icon', 'taw-core'); ?>
                    </button>
                    <button type="button" class="button taw-icon-remove"
                        style="<?php echo $icon_name ? '' : 'display:none;'; ?>">
                        <?php esc_html_e('Remove', 'taw-core'); ?>
                    </button>
                </div>
            <?php break;

            /* ---- MARK: Files (multi-attachment gallery) ---- */
            case 'files':
                $ids = $value ? json_decode($value, true) : [];
                if (!is_array($ids)) $ids = [];
                $limit      = $field['limit'] ?? 0;      // 0 = unlimited
                $file_types = $field['file_types'] ?? ''; // e.g. 'image' or '' for all

                // Pre-load attachment data for existing selections
                $attachments = [];
                foreach ($ids as $attach_id) {
                    $attach_id = absint($attach_id);
                    if (!$attach_id) continue;
                    $mime     = get_post_mime_type($attach_id);
                    $is_image = $mime && str_starts_with((string) $mime, 'image/');
                    $attachments[] = [
                        'id'       => $attach_id,
                        'url'      => $is_image
                            ? wp_get_attachment_image_url($attach_id, 'thumbnail')
                            : wp_get_attachment_url($attach_id),
                        'name'     => get_the_title($attach_id)
                            ?: basename((string) (wp_get_attachment_url($attach_id) ?: '')),
                        'is_image' => $is_image,
                    ];
                }
            ?>
                <div class="taw-files-field"
                    data-limit="<?php echo intval($limit); ?>"
                    data-file-types="<?php echo esc_attr($file_types); ?>">

                    <input type="hidden"
                        class="taw-files-input"
                        id="<?php echo esc_attr($field_id); ?>"
                        name="<?php echo esc_attr($field_id); ?>"
                        value="<?php echo esc_attr($value ?: '[]'); ?>">

                    <div class="taw-files-preview">
                        <?php foreach ($attachments as $att): ?>
                            <div class="taw-files-item" data-id="<?php echo esc_attr((string) $att['id']); ?>">
                                <?php if ($att['is_image'] && $att['url']): ?>
                                    <img src="<?php echo esc_url($att['url']); ?>" alt="">
                                <?php else: ?>
                                    <span class="taw-files-icon dashicons dashicons-media-default"></span>
                                    <span class="taw-files-name"><?php echo esc_html($att['name']); ?></span>
                                <?php endif; ?>
                                <button type="button" class="taw-files-remove" title="<?php esc_attr_e('Remove', 'taw-core'); ?>">&times;</button>
                            </div>
                        <?php endforeach; ?>
                    </div>

                    <button type="button" class="button taw-files-add">
                        <?php echo esc_html($field['button_label'] ?? __('Add Files', 'taw-core')); ?>
                    </button>
                </div>
            <?php break;

            /* ---- MARK: Gradient Text (multi-segment, per-segment gradient highlight) ---- */
            case 'gradient_text':
                self::render_gradient_text_field($field_id, $value);
                break;

            /* ---- MARK: HubSpot Form (portal/form/region embed config) ---- */
            case 'hubspot_form':
                self::render_hubspot_form_field($field_id, $value);
                break;

            case 'link':
                self::render_link_field($field_id, $value);
                break;

            case 'json':
                self::render_json_field($field_id, $value, (int) ($field['rows'] ?? 12));
                break;

            /* ---- MARK: Group ---- */
            case 'group':
                $group_fields = $field['fields'] ?? [];
                if (!empty($field['readonly'])) {
                    $group_fields = array_map(static function (array $gf) {
                        $gf['readonly'] = true;
                        return $gf;
                    }, $group_fields);
                }
                $this->render_group($group_fields, $field_id, $post_id);
                break;

            /* ---- MARK: Post Selector ---- */
            case 'post_select':
                $multiple   = !empty($field['multiple']);
                $post_types = $field['post_type'] ?? 'post';  // string or comma-separated
                $max        = $field['max'] ?? 0;              // 0 = unlimited (multi only)

                // Decode currently saved value(s)
                if ($multiple) {
                    $selected_ids = $value ? json_decode($value, true) : [];
                    if (!is_array($selected_ids)) $selected_ids = [];
                } else {
                    $selected_ids = $value ? [absint($value)] : [];
                }

                // Pre-fetch selected posts so we can render them immediately
                $selected_posts = [];
                foreach ($selected_ids as $pid) {
                    $p = get_post($pid);
                    if ($p && $p->post_status === 'publish') {
                        $thumb_id  = get_post_thumbnail_id($p->ID);
                        $selected_posts[] = [
                            'id'        => $p->ID,
                            'title'     => get_the_title($p),
                            'post_type' => $p->post_type,
                            'thumbnail' => $thumb_id ? wp_get_attachment_image_url($thumb_id, 'thumbnail') : '',
                            'edit_url'  => get_edit_post_link($p->ID, 'raw'),
                        ];
                    }
                }
            ?>
                <div class="taw-post-selector"
                    data-field-id="<?php echo esc_attr($field_id); ?>"
                    data-multiple="<?php echo $multiple ? '1' : '0'; ?>"
                    data-post-types="<?php echo esc_attr($post_types); ?>"
                    data-max="<?php echo intval($max); ?>"
                    data-selected="<?php echo esc_attr(wp_json_encode($selected_posts)); ?>">

                    <?php // Hidden input holds the actual value that gets submitted 
                    ?>
                    <input type="hidden"
                        class="taw-post-selector-input"
                        id="<?php echo esc_attr($field_id); ?>"
                        name="<?php echo esc_attr($field_id); ?>"
                        value="<?php echo esc_attr($value); ?>">

                    <?php // Selected posts display 
                    ?>
                    <div class="taw-post-selector-selected"></div>

                    <?php // Search interface 
                    ?>
                    <div class="taw-post-selector-search-wrap">
                        <input type="text"
                            class="taw-post-selector-search regular-text"
                            placeholder="<?php echo esc_attr($multiple ? __('Search to add posts…', 'taw-core') : __('Search for a post…', 'taw-core')); ?>"
                            autocomplete="off">
                        <div class="taw-post-selector-results"></div>
                    </div>
                </div>
            <?php
                break;

            /* ---- MARK: Repeater ---- */
            case 'repeater':
                $sub_fields  = $field['fields'] ?? [];
                $max_rows    = $field['max'] ?? 0;      // 0 = unlimited
                $min_rows    = $field['min'] ?? 0;
                $button_label = $field['button_label'] ?? __('Add Row', 'taw-core');
                $layout      = $field['layout'] ?? '';  // '', 'tabbed_horizontal', 'tabbed_vertical'
                $is_readonly = !empty($field['readonly']);

                // Readonly repeaters lock the whole row list — add/remove/reorder are
                // disabled (not just each sub-field's value), since a synced list whose
                // membership can still be edited would be just as misleading as an
                // editable input. Sub-fields render read-only via the same propagation
                // used for 'group' above.
                if ($is_readonly) {
                    $sub_fields = array_map(static function (array $sf) {
                        $sf['readonly'] = true;
                        return $sf;
                    }, $sub_fields);
                }

                // $value may arrive as a PHP array when this is a nested repeater
                // (the parent sanitize_repeater stores nested rows as decoded arrays
                // to avoid double-JSON-encoding, which breaks update_post_meta).
                if (is_array($value)) {
                    $value = wp_json_encode($value) ?: '[]';
                }

                // Decode saved rows
                $rows = $value ? json_decode($value, true) : [];
                if (!is_array($rows)) $rows = [];
                // Each repeater uses its own unique placeholder so nested repeaters
                // don't corrupt each other's templates when JS does the replace.
                $tpl_placeholder = '__TAWRPT_' . $field_id . '__';
            ?>
                <div class="taw-repeater"
                    data-field-id="<?php echo esc_attr($field_id); ?>"
                    data-placeholder="<?php echo esc_attr($tpl_placeholder); ?>"
                    data-max="<?php echo intval($max_rows); ?>"
                    data-min="<?php echo intval($min_rows); ?>"
                    data-readonly="<?php echo $is_readonly ? '1' : '0'; ?>"
                    <?php if ($layout): ?>data-layout="<?php echo esc_attr($layout); ?>"<?php endif; ?>>

                    <?php // Hidden input holds the serialized JSON value
                    ?>
                    <input type="hidden"
                        class="taw-repeater-input"
                        id="<?php echo esc_attr($field_id); ?>"
                        name="<?php echo esc_attr($field_id); ?>"
                        value="<?php echo esc_attr($value ?: '[]'); ?>">

                    <?php // Sortable container for rows
                    ?>
                    <div class="taw-repeater-rows">
                        <?php foreach ($rows as $row_index => $row_data):
                            $this->render_repeater_row($sub_fields, $field_id, $row_index, $row_data, $post_id, $is_readonly);
                        endforeach; ?>
                    </div>

                    <?php // "Add Row" button
                    ?>
                    <button type="button" class="button taw-repeater-add" <?php disabled($is_readonly); ?>>
                        <?php echo esc_html($button_label); ?>
                    </button>

                    <?php // Template row — hidden, cloned by JS when adding new rows.
                    // <template> keeps content inert (no form submissions, no JS init)
                    // and — unlike <script type="text/html"> — supports nesting:
                    // a nested </template> never prematurely closes the outer one.
                    ?>
                    <template class="taw-repeater-template">
                        <?php $this->render_repeater_row($sub_fields, $field_id, $tpl_placeholder, [], $post_id, $is_readonly); ?>
                    </template>
                </div>
            <?php
                break;
        }
    }

    /**
     * Render a `readonly` field as non-interactive markup instead of an
     * `<input>`/`<select>`/`<textarea>`.
     *
     * Deliberately prints no form control at all (not a `disabled` input) —
     * there is nothing for devtools to re-enable and submit. Server-side,
     * save() skips readonly fields entirely regardless of what a tampered
     * POST contains, so this is a presentation concern only.
     *
     * @param array<string, mixed> $field Field definition array.
     * @param mixed                $value Current saved value.
     * @return void
     */
    /**
     * Print a small lock icon next to a readonly field's label.
     *
     * The muted, non-interactive control itself already signals "read-only"
     * on close inspection, but a lock icon next to the label makes the
     * "this is managed elsewhere" intent legible at a glance instead of only
     * after a user tries to click into it.
     *
     * @param array<string, mixed> $field Field definition array.
     * @return void
     */
    private function render_readonly_lock_icon(array $field): void
    {
        if (empty($field['readonly'])) {
            return;
        }

        printf(
            ' <span class="taw-readonly-lock dashicons dashicons-lock" title="%s" aria-hidden="true"></span>',
            esc_attr__('Managed externally — read-only', 'taw-core')
        );
    }

    private function render_readonly_field(array $field, mixed $value): void
    {
        printf(
            '<div class="taw-readonly-field">%s</div>',
            $this->readonly_display_value($field, $value)
        );
    }

    /**
     * Format a field's current value as safe, human-readable markup for
     * `render_readonly_field()`. Types that store an opaque ID or JSON blob
     * (image, files, post_select, select, checkbox) are resolved to something
     * legible rather than dumping the raw stored value.
     *
     * @param array<string, mixed> $field Field definition array.
     * @param mixed                $value Current saved value.
     * @return string Pre-escaped HTML.
     */
    private function readonly_display_value(array $field, mixed $value): string
    {
        $empty = '<span class="taw-readonly-empty">' . esc_html__('Empty', 'taw-core') . '</span>';
        $type  = $field['type'] ?? 'text';

        switch ($type) {
            case 'checkbox':
                return $value === '1'
                    ? esc_html__('Yes', 'taw-core')
                    : esc_html__('No', 'taw-core');

            case 'select':
                $options = $field['options'] ?? [];
                return $value !== '' && $value !== null
                    ? esc_html((string) ($options[$value] ?? $value))
                    : $empty;

            case 'color':
                if (!$value) {
                    return $empty;
                }
                return sprintf(
                    '<span class="taw-readonly-swatch" style="background:%1$s"></span>%1$s',
                    esc_html($value)
                );

            case 'image':
                $url = $value ? wp_get_attachment_url(absint($value)) : '';
                return $url
                    ? sprintf('<img src="%s" alt="" class="taw-readonly-image">', esc_url($url))
                    : '<span class="taw-readonly-empty">' . esc_html__('No image', 'taw-core') . '</span>';

            case 'wysiwyg':
                return $value !== '' && $value !== null ? wp_kses_post((string) $value) : $empty;

            case 'post_select':
                $multiple = !empty($field['multiple']);
                $ids = $multiple
                    ? (json_decode((string) $value, true) ?: [])
                    : ($value ? [$value] : []);
                if (!is_array($ids) || empty($ids)) {
                    return '<span class="taw-readonly-empty">' . esc_html__('None selected', 'taw-core') . '</span>';
                }
                $titles = array_map(
                    static fn($id) => get_the_title(absint($id)) ?: ('#' . absint($id)),
                    $ids
                );
                return esc_html(implode(', ', $titles));

            case 'files':
                $ids = json_decode((string) $value, true);
                if (!is_array($ids) || empty($ids)) {
                    return '<span class="taw-readonly-empty">' . esc_html__('No files', 'taw-core') . '</span>';
                }
                $names = array_map(static function ($id) {
                    $id  = absint($id);
                    return get_the_title($id) ?: basename((string) wp_get_attachment_url($id));
                }, $ids);
                return esc_html(implode(', ', $names));

            case 'textarea':
                return $value !== '' && $value !== null ? nl2br(esc_html((string) $value)) : $empty;

            case 'gradient_text':
                $segments = json_decode((string) $value, true);
                if (!is_array($segments) || empty($segments)) {
                    return $empty;
                }
                return implode('', array_map(
                    static fn(array $s): string => !empty($s['highlighted'])
                        ? '<mark>' . esc_html((string) ($s['text'] ?? '')) . '</mark>'
                        : esc_html((string) ($s['text'] ?? '')),
                    $segments
                ));

            case 'json':
                $text = self::jsonForEditing($value);
                return $text === '' ? $empty : '<pre class="taw-json-readonly">' . esc_html($text) . '</pre>';

            case 'link':
                $link = \TAW\Core\Content\FieldCodec::decode(['type' => 'link'], $value);
                if (!is_array($link)) {
                    return $empty;
                }
                return sprintf(
                    '%s &lt;%s&gt;%s',
                    esc_html($link['label'] !== '' ? $link['label'] : $link['url']),
                    esc_html($link['url']),
                    $link['new_tab'] ? ' ' . esc_html__('(new tab)', 'taw-core') : ''
                );

            case 'hubspot_form':
                $config = json_decode((string) $value, true);
                if (!is_array($config) || empty($config['portal_id']) || empty($config['form_id'])) {
                    return $empty;
                }
                return esc_html(sprintf(
                    /* translators: 1: HubSpot portal ID, 2: HubSpot form ID, 3: HubSpot region */
                    __('Portal %1$s / Form %2$s (%3$s)', 'taw-core'),
                    $config['portal_id'],
                    $config['form_id'],
                    $config['region'] ?? 'na1'
                ));

            default:
                return $value !== '' && $value !== null ? esc_html((string) $value) : $empty;
        }
    }

    /**
     * Render a gradient_text field: an Alpine-only segment editor (no
     * separate enqueued JS — Alpine is already loaded for every Metabox/
     * OptionsPage field, per {@see self::enqueue_admin_assets()}). Each
     * segment is `{text, highlighted}`; the hidden input mirrors `segments`
     * as JSON on every change via `$watch`, the same way the range field's
     * own local `x-data` scope works above.
     *
     * Public + static (not a private instance renderer like most `case`
     * bodies in {@see self::render_field()}) so {@see \TAW\Core\OptionsPage\OptionsPage::render_field()}
     * can call it directly — the markup has no post-vs-option-specific
     * behavior to diverge on, so sharing it removes a duplication that
     * would otherwise need to be kept in lockstep by hand.
     *
     * @param string $field_id Full input name/id (post meta key or option name).
     * @param mixed  $value    Current saved value — a JSON string, or already-decoded array.
     */
    public static function render_gradient_text_field(string $field_id, mixed $value): void
    {
        if (is_array($value)) {
            $value = wp_json_encode($value) ?: '[]';
        }
        $segments = $value ? json_decode((string) $value, true) : [];
        if (!is_array($segments)) {
            $segments = [];
        }
        $alpine_id = str_replace(['[', ']'], ['-', ''], $field_id);
    ?>
        <div class="taw-gradient-text-field"
            id="taw-gradient-text-<?php echo esc_attr($alpine_id); ?>"
            x-data="{ segments: <?php echo esc_attr(wp_json_encode(array_values($segments), JSON_UNESCAPED_UNICODE)); ?> }"
            x-init="$watch('segments', function (v) { $refs.input.value = JSON.stringify(v); $refs.input.dispatchEvent(new Event('change', { bubbles: true })); })">
            <input type="hidden"
                class="taw-gradient-text-input"
                x-ref="input"
                id="<?php echo esc_attr($field_id); ?>"
                name="<?php echo esc_attr($field_id); ?>"
                value="<?php echo esc_attr($value ?: '[]'); ?>">

            <template x-for="(segment, index) in segments" :key="index">
                <div class="taw-gradient-text-segment">
                    <input type="text" x-model="segment.text" class="regular-text"
                        placeholder="<?php echo esc_attr__('Segment text', 'taw-core'); ?>">
                    <label class="taw-gradient-text-highlight">
                        <input type="checkbox" x-model="segment.highlighted">
                        <?php esc_html_e('Highlighted', 'taw-core'); ?>
                    </label>
                    <button type="button" class="button-link taw-gradient-text-remove" @click="segments.splice(index, 1)">
                        <?php esc_html_e('Remove', 'taw-core'); ?>
                    </button>
                </div>
            </template>

            <button type="button" class="button taw-gradient-text-add" @click="segments.push({ text: '', highlighted: false })">
                <?php esc_html_e('Add Segment', 'taw-core'); ?>
            </button>
        </div>
    <?php
    }

    /**
     * Render a hubspot_form field: three plain inputs (portal ID, form ID,
     * region) kept in sync with a single hidden JSON input via Alpine —
     * same sharing rationale as {@see self::render_gradient_text_field()}.
     *
     * @param string $field_id Full input name/id (post meta key or option name).
     * @param mixed  $value    Current saved value — a JSON string, or already-decoded array.
     */
    /**
     * Render a link field: URL, label and "open in a new tab", mirrored as
     * JSON into one hidden input (the stored format, see
     * {@see self::sanitizeLinkValue()}). The URL input comes first, so
     * WordPress's validateForm() (term Add screen) checks it for `required`.
     * It's a text input (inputmode url): a url input would make the browser
     * refuse relative paths like /contact, which links often are. The change
     * event bubbles, so a repeater row re-serializes when the link changes.
     * Used by the options page too.
     */
    public static function render_link_field(string $field_id, mixed $value): void
    {
        $link = \TAW\Core\Content\FieldCodec::decode(['type' => 'link'], $value);
        $initial = is_array($link) ? $link : ['url' => '', 'label' => '', 'new_tab' => false];
    ?>
        <div class="taw-link-field"
            x-data="{ link: <?php echo esc_attr(wp_json_encode($initial, JSON_UNESCAPED_UNICODE)); ?> }"
            x-init="$watch('link', function (v) { $refs.input.value = v.url === '' && v.label === '' ? '' : JSON.stringify(v); $refs.input.dispatchEvent(new Event('change', { bubbles: true })); }, { deep: true })">
            <p class="taw-link-row">
                <label><?php esc_html_e('URL', 'taw-core'); ?>
                    <input type="text" inputmode="url" x-model="link.url" id="<?php echo esc_attr($field_id); ?>" class="regular-text" placeholder="<?php esc_attr_e('https:// or /path', 'taw-core'); ?>"></label>
            </p>
            <p class="taw-link-row">
                <label><?php esc_html_e('Link text', 'taw-core'); ?>
                    <input type="text" x-model="link.label" class="regular-text"></label>
            </p>
            <p class="taw-link-row">
                <label><input type="checkbox" x-model="link.new_tab"> <?php esc_html_e('Open in a new tab', 'taw-core'); ?></label>
            </p>
            <input type="hidden"
                class="taw-link-input"
                x-ref="input"
                name="<?php echo esc_attr($field_id); ?>"
                value="<?php echo esc_attr(is_array($link) ? (string) wp_json_encode($link, JSON_UNESCAPED_UNICODE) : ''); ?>">
        </div>
    <?php
    }

    /**
     * A json field: a monospace textarea with a Format button and, as you
     * type, the parse error with its line and column
     * ({@see self::enqueue_json_script()}). Stored values are compact JSON
     * and show pretty-printed; text with line breaks (what was typed, e.g.
     * a rejected input refilled) shows as it is. Used by the options page too.
     */
    public static function render_json_field(string $field_id, mixed $value, int $rows = 12): void
    {
    ?>
        <div class="taw-json-field">
            <textarea id="<?php echo esc_attr($field_id); ?>"
                name="<?php echo esc_attr($field_id); ?>"
                class="large-text code taw-json-input"
                rows="<?php echo esc_attr((string) max(3, $rows)); ?>"
                spellcheck="false" autocapitalize="off" autocomplete="off"><?php echo esc_textarea(self::jsonForEditing($value)); ?></textarea>
            <p class="taw-json-actions">
                <button type="button" class="button button-small taw-json-format"><?php esc_html_e('Format', 'taw-core'); ?></button>
                <span class="taw-json-error" role="status" aria-live="polite"></span>
            </p>
        </div>
    <?php
    }

    /** A json field's value as the editor shows it. */
    public static function jsonForEditing(mixed $value): string
    {
        if (!is_string($value)) {
            return $value === null ? '' : (string) wp_json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }
        $text = trim($value);
        if ($text === '' || str_contains($text, "\n")) {
            return $text;
        }
        $parsed = self::parseJson($text);

        return $parsed['ok'] ? (string) json_encode(json_decode($text), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : $text;
    }

    /**
     * Parse JSON text. `value` is decoded as PHP arrays (an empty object and
     * an empty list both become []); `error` is the parser's message.
     *
     * @return array{ok: bool, value: mixed, error: string}
     */
    public static function parseJson(string $text): array
    {
        try {
            return ['ok' => true, 'value' => json_decode($text, true, 512, JSON_THROW_ON_ERROR), 'error' => ''];
        } catch (\JsonException $e) {
            return ['ok' => false, 'value' => null, 'error' => $e->getMessage()];
        }
    }

    /**
     * A json field's storage form: compact JSON, or '' (empty input, or text
     * that doesn't parse: validation reports that before any save). Objects
     * decode as objects, so `{}` stays `{}` and `[]` stays `[]`. A non-string
     * value (from code, REST or an import) is encoded as it is.
     */
    public static function sanitizeJsonValue(mixed $value): string
    {
        if (!is_string($value)) {
            return $value === null ? '' : (string) wp_json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }
        $text = trim($value);
        if ($text === '' || !self::parseJson($text)['ok']) {
            return '';
        }

        return (string) json_encode(json_decode($text), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /** Whether a callable can take $count arguments (built-ins refuse extra ones). */
    private static function acceptsArguments(mixed $callable, int $count): bool
    {
        if (!is_callable($callable)) {
            return false;
        }
        try {
            $reflection = new \ReflectionFunction(\Closure::fromCallable($callable));
        } catch (\Throwable) {
            return false;
        }

        return $reflection->isVariadic() || $reflection->getNumberOfParameters() >= $count;
    }

    /**
     * Whether a field whose validation fails keeps its stored value
     * (`'on_invalid' => 'keep'`) instead of storing the sanitized input
     * (`'store'`, the default). A json field keeps by default: there's no
     * good value to store for JSON that doesn't parse.
     *
     * @param array<string, mixed> $field
     */
    public static function keepsInvalid(array $field): bool
    {
        return ($field['on_invalid'] ?? (($field['type'] ?? '') === 'json' ? 'keep' : 'store')) === 'keep';
    }

    public static function render_hubspot_form_field(string $field_id, mixed $value): void
    {
        $config = is_string($value) && $value !== '' ? json_decode($value, true) : $value;
        if (!is_array($config)) {
            $config = [];
        }
        $initial = [
            'portal_id' => (string) ($config['portal_id'] ?? ''),
            'form_id'   => (string) ($config['form_id'] ?? ''),
            'region'    => (string) ($config['region'] ?? 'na1'),
        ];
    ?>
        <div class="taw-hubspot-form-field"
            x-data="{ hs: <?php echo esc_attr(wp_json_encode($initial, JSON_UNESCAPED_UNICODE)); ?> }"
            x-init="$watch('hs', function (v) { $refs.input.value = JSON.stringify(v); $refs.input.dispatchEvent(new Event('change', { bubbles: true })); }, { deep: true })">
            <input type="hidden"
                class="taw-hubspot-form-input"
                x-ref="input"
                id="<?php echo esc_attr($field_id); ?>"
                name="<?php echo esc_attr($field_id); ?>"
                value="<?php echo esc_attr(is_string($value) ? $value : (wp_json_encode($initial) ?: '')); ?>">

            <p class="taw-hubspot-form-row">
                <label><?php esc_html_e('Portal ID', 'taw-core'); ?>
                    <input type="text" x-model="hs.portal_id" class="regular-text"></label>
            </p>
            <p class="taw-hubspot-form-row">
                <label><?php esc_html_e('Form ID', 'taw-core'); ?>
                    <input type="text" x-model="hs.form_id" class="regular-text"></label>
            </p>
            <p class="taw-hubspot-form-row">
                <label><?php esc_html_e('Region', 'taw-core'); ?>
                    <input type="text" x-model="hs.region" class="regular-text" placeholder="na1"></label>
            </p>
        </div>
    <?php
    }

    /**
     * Render all sub-fields that belong to a group field.
     *
     * Each sub-field's meta key is built as `{$field_id_prefix}_{sub_field_id}`.
     * Values are read directly from post meta when a post ID is available.
     *
     * @param array<int, array<string, mixed>> $group_fields Sub-field definitions.
     * @param string                           $field_id_prefix Prefix including the group field's own key.
     * @param int|null                         $post_id Post ID for reading saved values, or null.
     * @return void
     */
    private function render_group(array $group_fields, string $field_id_prefix, ?int $post_id = null): void
    {
        ?><div class="fields-container"><?php
        foreach ($group_fields as $field) {
            $field_id = $field_id_prefix . '_' . $field['id']; ?>
            <div class="field" style="--span: <?php echo esc_attr($field['width'] ?? '100'); ?>;">
                <div class="field-and-label">
                    <label for="<?php echo esc_attr($field_id); ?>" class="field-label"><?php echo esc_html($field['label'] ?? ''); ?><?php $this->render_readonly_lock_icon($field); ?></label>
                    <?php
                    $value = $post_id ? $this->read_value($post_id, $field_id) : '';
                    $this->render_field($field, $field_id, $value, $post_id);
                    self::render_rejected_note($this->refilled[$field_id] ?? null);
                    ?>
                </div>
                <?php if (!empty($field['description'])): ?>
                    <p class="description"><?php echo esc_html($field['description']); ?></p>
                <?php endif; ?>
            </div>
        <?php }
        ?></div><?php
    }

    /**
     * Render an Alpine.js-powered tabbed interface grouping metabox fields.
     *
     * Called from render() inside the metabox's own `x-data` scope, so the
     * nested `activeTab` scope inherits the `fields` state that conditional
     * fields (`conditions`) read. Every tab's inputs stay in the DOM (only
     * `x-show` toggles them), so the whole metabox still posts and saves as
     * one form.
     *
     * @param array<int, array{tab: array<string, mixed>, fields: array<int, array<string, mixed>>}> $groups Tabs paired with their fields, from resolve_tab_groups().
     * @param int $object_id The post or term being edited.
     * @return void
     */
    private function render_tabs(array $groups, int $object_id): void
    {
        ?>
        <?php $tabIds = Tabs::idBase($this->id); ?>
        <div class="taw-tabbed" x-data="{ activeTab: 0 }">
            <div class="tabs" <?php echo Tabs::listAttributes(); ?>>
                <?php foreach ($groups as $index => $group): ?>
                    <div class="tab-title"
                        :class="activeTab === <?php echo (int) $index; ?> ? 'active' : ''"
                        @click="activeTab = <?php echo (int) $index; ?>"
                        <?php echo Tabs::tabAttributes($tabIds, (int) $index, count($groups)); ?>>
                        <?php if (!empty($group['tab']['icon'])): ?>
                            <img src="<?php echo esc_url($group['tab']['icon']); ?>" alt="">
                        <?php endif; ?>
                        <p><?php echo esc_html($group['tab']['label'] ?? __('Tab', 'taw-core')); ?></p>
                    </div>
                <?php endforeach; ?>
            </div>
            <div class="tab-content--wrapper">
                <?php foreach ($groups as $index => $group): ?>
                    <div class="fields-container tab-content-<?php echo (int) $index; ?>"
                        <?php echo Tabs::panelAttributes($tabIds, (int) $index); ?>
                        x-show="activeTab === <?php echo (int) $index; ?>"
                        x-cloak>
                        <?php foreach ($group['fields'] as $field) {
                            $this->render_field_row($field, $object_id);
                        } ?>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    <?php }

    /**
     * Render a single repeater row.
     * Used both for saved rows (with data) and the template row (empty).
     */
    private function render_repeater_row(array $sub_fields, string $field_id, int|string $index, array $row_data, ?int $post_id, bool $is_readonly = false): void
    {
        // IDs of sub-fields local to this row — used by build_conditions_expression to route
        // sibling references to rowFields[id] vs. outer-scope references to fields[prefixed_id].
        $local_field_ids = array_column($sub_fields, 'id');

        // Seed rowFields with current row values so Alpine initialises in the right state.
        // Decode HTML entities first (see the equivalent comment above for the top-level
        // $initial_values build) so rich-text sub-field values round-trip through the
        // x-data JSON safely instead of leaving a browser-decodable "&quot;" behind.
        $initial_row_values = [];
        foreach ($sub_fields as $sf) {
            $raw = $row_data[$sf['id']] ?? '';
            $initial_row_values[$sf['id']] = is_string($raw)
                ? html_entity_decode($raw, ENT_QUOTES | ENT_HTML5, 'UTF-8')
                : $raw;
        }
    ?>
        <div class="taw-repeater-row" data-index="<?php echo esc_attr((string) $index); ?>">
            <div class="taw-repeater-row-header">
                <span class="taw-repeater-row-drag" title="<?php esc_attr_e('Drag to reorder', 'taw-core'); ?>">☰</span>
                <span class="taw-repeater-row-title">
                    <?php echo esc_html('#' . (is_int($index) ? $index + 1 : '')); ?>
                </span>
                <button type="button" class="taw-repeater-row-toggle" title="<?php esc_attr_e('Collapse', 'taw-core'); ?>">▾</button>
                <button type="button" class="taw-repeater-row-remove" title="<?php esc_attr_e('Remove row', 'taw-core'); ?>" <?php disabled($is_readonly); ?>>&times;</button>
            </div>
            <div class="taw-repeater-row-content">
                <div class="fields-container"
                    x-data="{ rowFields: <?php echo esc_attr(wp_json_encode($initial_row_values, JSON_UNESCAPED_UNICODE)); ?> }"
                    x-init="
                        $el.querySelectorAll('input, select, textarea').forEach(function(el) {
                            var m = el.name && el.name.match(/\[([^\]]+)\]$/);
                            if (m && rowFields.hasOwnProperty(m[1])) {
                                var read = function() { return el.type === 'checkbox' && !el.checked ? '0' : el.value; };
                                el.addEventListener('input',  function() { rowFields[m[1]] = read(); });
                                el.addEventListener('change', function() { rowFields[m[1]] = read(); });
                            }
                        });
                    ">
                    <?php foreach ($sub_fields as $sub_field):
                        $sub_id        = $sub_field['id'];
                        $sub_value     = $row_data[$sub_id] ?? '';
                        $width         = (int) ($sub_field['width'] ?? 100);
                        $has_sub_cond  = !empty($sub_field['conditions']);

                        // Build a unique name for serialization.
                        // Format: taw_repeater[field_id][INDEX][sub_field_id]
                        // JS reads these to build the JSON before submit.
                        $input_name = 'taw_repeater[' . $field_id . '][' . $index . '][' . $sub_id . ']';
                    ?>
                        <div class="field" style="--span: <?php echo esc_attr((string) $width); ?>;"
                            <?php if ($has_sub_cond): ?>
                            x-show="<?php echo esc_attr($this->build_conditions_expression($sub_field['conditions'], $local_field_ids)); ?>"
                            x-cloak
                            <?php endif; ?>>
                            <div class="field-and-label">
                                <label class="field-label">
                                    <?php echo esc_html($sub_field['label'] ?? ''); ?>
                                    <?php $this->render_readonly_lock_icon($sub_field); ?>
                                </label>
                                <?php
                                // We render the sub-field using the SAME render_field()
                                // method, but with a special name for repeater context.
                                // We temporarily override the field_id for rendering.
                                $this->render_field($sub_field, $input_name, $sub_value, $post_id);
                                ?>
                            </div>
                            <?php if (!empty($sub_field['description'])): ?>
                                <p class="description"><?php echo esc_html($sub_field['description']); ?></p>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
<?php
    }

    /**
     * Check if a field's conditions are met based on the submitted form data.
     */
    private function evaluate_conditions(array $conditions): bool
    {
        foreach ($conditions as $condition) {
            $field_name = $this->prefix . ($condition['id'] ?? $condition['field'] ?? '');
            $expected   = $condition['value'];
            $operator   = $condition['operator'] ?? '==';

            // Read from $_POST via helper (applies wp_unslash)
            $actual = $this->getPostValue($field_name);

            $met = match ($operator) {
                '=='       => $actual == $expected,
                '!='       => $actual != $expected,
                'contains' => str_contains($actual, $expected),
                'empty'    => empty($actual),
                '!empty'   => !empty($actual),
                default    => $actual == $expected,
            };

            if (!$met) return false; // AND logic — all conditions must pass
        }

        return true;
    }

    /* 
     * MARK: Save
     * 
     */
    public function save(int $post_id, \WP_Post $post): void
    {
        // Nonce check
        if (
            !isset($_POST[$this->id . '_nonce']) ||
            !wp_verify_nonce(
                sanitize_text_field(wp_unslash($_POST[$this->id . '_nonce'])),
                $this->id . '_nonce_action'
            )
        ) {
            return;
        }

        // Skip autosave
        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) {
            return;
        }

        // Capability check
        $post_type_obj = get_post_type_object($post->post_type);
        if (!current_user_can($post_type_obj->cap->edit_post, $post_id)) {
            return;
        }

        // Must match a registered screen (post type, slug, or template)
        [$postTypes, $templates, $slugs] = $this->parseScreens();

        $postTypeMatch = in_array($post->post_type, $postTypes, true);
        $slugMatch     = $slugs && in_array($post->post_name, $slugs, true);
        $templateMatch = $templates && $this->postMatchesTemplate($post, $templates);

        if (!$postTypeMatch && !$slugMatch && !$templateMatch) {
            return;
        }

        $this->store = new PostMetaStore();
        $errors = $this->save_fields($post_id);

        // Display validation errors as admin notices
        if (!empty($errors)) {
            // Stores errors transiently - they'll be displayed on the next page load
            set_transient(
                'taw_validation_errors_' . $post_id,
                $errors,
                30 // Expires in 30 seconds
            );
        }
    }

    /**
     * Validate, sanitize and store every posted field of this metabox on one
     * object, through {@see self::$store}. Shared by posts and terms.
     *
     * @return list<string> Validation messages (values are stored anyway, as before).
     */
    private function save_fields(int $post_id): array
    {
        $errors = [];
        $rejected = [];

        foreach ($this->fields as $field) {

            // ── Assign $field_id FIRST ──────────────────────────
            //
            // BUG FIX: Previously, $field_id was assigned AFTER the
            // conditions check, which meant the conditions block used
            // a stale value from the previous iteration (or was
            // undefined on the first).

            $field_id = $this->prefix . $field['id'];

            // ── Readonly fields ──────────────────────────
            //
            // A readonly field's POSTed value is never trusted, even if a
            // client-side `disabled` attribute was stripped via devtools —
            // skip it entirely and leave whatever is already stored in place.

            if (!empty($field['readonly'])) {
                continue;
            }

            // ── Conditional fields ──────────────────────────

            if (!empty($field['conditions']) && !$this->evaluate_conditions($field['conditions'])) {
                // Conditions not met — clean up any stale value
                $this->store->delete($post_id, $field_id);
                continue;
            }


            // ── Conditional fields ──────────────────────────

            if (($field['type'] ?? '') === 'group') {
                $group_fields = $field['fields'] ?? [];
                foreach ($group_fields as $group_field) {
                    if (!empty($group_field['readonly'])) {
                        continue;
                    }

                    $group_field_id = $field_id . '_' . $group_field['id'];
                    $raw_value = $this->getPostValue($group_field_id);

                    // Validate before saving (a failed sub-field is never stored)
                    $validation = $this->validate_field($group_field, $raw_value);
                    if ($validation !== true) {
                        $errors[] = $validation;
                        if (self::keepsInvalid($group_field) && isset($_POST[$group_field_id])) {
                            $rejected[$group_field_id] = ['value' => $raw_value, 'error' => $validation];
                        }
                        continue;
                    }

                    if (!isset($_POST[$group_field_id])) {
                        $this->store->delete($post_id, $group_field_id);
                        continue;
                    }
                    // Sanitize the unslashed value — NOT the raw $_POST value
                    $value = $this->sanitize_field($group_field, $this->getPostValue($group_field_id));
                    $this->store->set($post_id, $group_field_id, wp_slash($value));
                }

                continue;
            }

            // ── Handle Regular Fields ───────────────────────────

            // Read from $_POST via helper (applies wp_unslash)
            $raw_value = $this->getPostValue($field_id);

            // Validate 
            $validation = $this->validate_field($field, $raw_value);
            if ($validation !== true) {
                $errors[] = $validation;
                // 'on_invalid' => 'keep' (a json field's default): the stored
                // value stays, and the input comes back in the field on the
                // next load (self::rejectedInput()).
                if (self::keepsInvalid($field)) {
                    if (isset($_POST[$field_id])) {
                        $rejected[$field_id] = ['value' => $raw_value, 'error' => $validation];
                    }
                    continue;
                }
                // Still save the raw (sanitized) value so the user's input isn't lost,
                // but show the error. This is a UX decision — some frameworks
                // refuse to save entirely, but losing user input is worse.
                if (isset($_POST[$field_id])) {
                    $value = $this->sanitize_field($field, $this->getPostValue($field_id));
                    $this->store->set($post_id, $field_id, wp_slash($value));
                }
                continue;
            }

            if (!isset($_POST[$field_id])) {
                $this->store->delete($post_id, $field_id);
                continue;
            }

            // Sanitize the unslashed value — NOT the raw $_POST value
            $value = $this->sanitize_field($field, $this->getPostValue($field_id));
            $this->store->set($post_id, $field_id, wp_slash($value));
        }

        // Input rejected now waits for the next page load; a field that saved
        // fine drops what an earlier save rejected.
        if ($rejected !== [] || $this->hasKeepFields()) {
            self::rememberRejected($this->store->objectType(), $post_id, $rejected, array_diff($this->keepFieldKeys(), array_keys($rejected)));
        }

        return $errors;
    }

    /** Whether a field of this metabox (or of one of its groups) keeps its value when validation fails. */
    private function hasKeepFields(): bool
    {
        return $this->keepFieldKeys() !== [];
    }

    /**
     * Meta keys of the fields that keep their value when validation fails.
     *
     * @return list<string>
     */
    private function keepFieldKeys(): array
    {
        $keys = [];
        foreach ($this->fields as $field) {
            if (self::keepsInvalid($field)) {
                $keys[] = $this->prefix . $field['id'];
            }
            foreach (($field['type'] ?? '') === 'group' ? (array) ($field['fields'] ?? []) : [] as $sub) {
                if (is_array($sub) && self::keepsInvalid($sub)) {
                    $keys[] = $this->prefix . $field['id'] . '_' . $sub['id'];
                }
            }
        }

        return $keys;
    }

    /** The transient holding one user's rejected input for one object. */
    private static function rejectedKey(string $objectType, int $objectId): string
    {
        return 'taw_rejected_' . $objectType . '_' . $objectId . '_' . get_current_user_id();
    }

    /**
     * Keep input that failed validation under `'on_invalid' => 'keep'`, with
     * its error, for the next page load of the object's edit screen (this
     * user, an hour). Several metaboxes save in one request: they merge.
     * $cleared are fields that saved fine now: an earlier rejection of
     * theirs is dropped.
     *
     * @param array<string, array{value: mixed, error: string}> $inputs Meta key => input and error.
     * @param list<string> $cleared
     */
    public static function rememberRejected(string $objectType, int $objectId, array $inputs, array $cleared = []): void
    {
        $key = self::rejectedKey($objectType, $objectId);
        $stored = get_transient($key);
        $all = array_diff_key(array_merge(is_array($stored) ? $stored : [], $inputs), array_flip(array_diff($cleared, array_keys($inputs))));
        if ($all !== []) {
            set_transient($key, $all, 3600);
        } elseif ($stored !== false) {
            delete_transient($key);
        }
        unset(self::$rejected[$key]);
    }

    /**
     * The rejected input waiting for an object's edit screen. Taken (deleted)
     * only by a page load: the block editor saves metaboxes with a fetch that
     * follows WordPress's redirect and renders the edit screen unseen, and
     * that render must leave it for the reload the person sees.
     *
     * @return array<string, array{value: mixed, error: string}> Meta key => input and error.
     */
    public static function rejectedInput(string $objectType, int $objectId): array
    {
        $key = self::rejectedKey($objectType, $objectId);
        if (!array_key_exists($key, self::$rejected)) {
            $stored = $objectId > 0 || $objectType === 'option' ? get_transient($key) : false;
            $entries = [];
            foreach (is_array($stored) ? $stored : [] as $metaKey => $entry) {
                if (is_array($entry) && array_key_exists('value', $entry)) {
                    $entries[(string) $metaKey] = ['value' => $entry['value'], 'error' => (string) ($entry['error'] ?? '')];
                }
            }
            self::$rejected[$key] = $entries;
            if ($stored !== false && self::isPageLoad()) {
                delete_transient($key);
            }
        }

        return self::$rejected[$key];
    }

    /**
     * Whether this request is a page the person sees (a document load), not
     * a script's fetch. Browsers without `Sec-Fetch-Dest` count as a page.
     */
    public static function isPageLoad(): bool
    {
        return ($_SERVER['HTTP_SEC_FETCH_DEST'] ?? 'document') === 'document';
    }

    /** Under a field refilled with rejected input: why it wasn't saved. */
    public static function render_rejected_note(?string $error): void
    {
        if ($error === null) {
            return;
        }
        printf(
            '<p class="taw-rejected-note" role="alert"><strong>%s</strong> %s %s</p>',
            esc_html__('Not saved:', 'taw-core'),
            esc_html($error),
            esc_html__('The saved value is unchanged; this is what you entered.', 'taw-core')
        );
    }

    /** @internal Tests only. */
    public static function forgetRejectedForTests(): void
    {
        self::$rejected = [];
    }

    /**
     * A stored value through {@see self::$store}; '' when there is no object
     * yet (a term's Add screen). Input rejected by the last save under
     * `'on_invalid' => 'keep'` comes first, so nothing typed is lost.
     */
    private function read_value(int $object_id, string $key): mixed
    {
        if ($this->hasKeepFields()) {
            $rejected = self::rejectedInput($this->store->objectType(), $object_id);
            if (isset($rejected[$key])) {
                $this->refilled[$key] = $rejected[$key]['error'];
                return $rejected[$key]['value'];
            }
        }

        $value = $object_id > 0 ? $this->store->get($object_id, $key) : '';
        // An empty post field shows its default, so saving keeps it.
        if ($this->store instanceof PostMetaStore && str_starts_with($key, $this->prefix)) {
            $fieldKey = substr($key, strlen($this->prefix));
            if (self::isUnset($value, self::$qualifiedRegistry[$this->id . '.' . $fieldKey] ?? null)) {
                return $this->storedDefault($fieldKey) ?? $value;
            }
        }

        return $value;
    }

    /* 
     * MARK: Terms
     * 
     */

    /**
     * The fieldset on a taxonomy's Add screen (`{taxonomy}_add_form_fields`).
     * That form submits over AJAX; save_term() stores the values once
     * `created_{taxonomy}` fires.
     */
    public function render_term_add(string $taxonomy = ''): void
    {
        $this->store = new TermMetaStore();
        ?>
        <div class="form-field taw-term-fields taw-term-fields--add" id="taw-term-<?php echo esc_attr($this->id); ?>">
            <h3 class="taw-term-fields__title"><?php echo $this->buildTitleWithIcon(); ?></h3>
            <?php
            wp_nonce_field($this->id . '_nonce_action', $this->id . '_nonce');
            $this->render_fields_container(0);
            ?>
        </div>
        <?php
        self::print_term_add_script();
    }

    /**
     * The Add term form posts over AJAX (wp-admin/js/tags.js), which a
     * metabox form never does. Once per page:
     *  - repeaters and TinyMCE write their hidden inputs before tags.js
     *    serializes the form (a capture-phase click runs before its handler);
     *  - an empty required field blocks the submit, marked the way WordPress
     *    marks an empty name (`form-required` / validateForm(), which tags.js
     *    itself no longer runs first); hidden conditional fields don't count;
     *  - after a successful add the screen reloads with WordPress's
     *    "added" message: tags.js only clears visible text inputs, so images,
     *    checkboxes, colors and repeater rows would carry over to the next term.
     */
    private static function print_term_add_script(): void
    {
        if (self::$term_add_script_printed) {
            return;
        }
        self::$term_add_script_printed = true;

        add_action('admin_footer', static function (): void {
            ?>
            <script>
                (function($) {
                    'use strict';
                    var $wraps = $('.taw-term-fields--add');
                    if (!$wraps.length) return;

                    $wraps.find('.taw-required').closest('.field').addClass('form-required');

                    // Capture phase on the document: runs before tags.js's click handler.
                    document.addEventListener('click', function(event) {
                        if (!event.target.closest || !event.target.closest('#addtag #submit')) return;
                        // tags.js (WP 7.1) no longer runs validateForm() before posting.
                        if (typeof window.validateForm === 'function' && !window.validateForm($wraps)) {
                            event.preventDefault();
                            event.stopImmediatePropagation();
                            $wraps.find('.form-invalid :input:visible').first().trigger('focus');
                            return;
                        }
                        $($wraps.find('.taw-repeater').get().reverse()).each(function() {
                            $(this).trigger('taw-flush-serialize');
                        });
                        if (window.tinymce) {
                            window.tinymce.triggerSave();
                        }
                    }, true);

                    $(document).ajaxSuccess(function(event, xhr, settings) {
                        var data = typeof settings.data === 'string' ? settings.data : '';
                        if (data.indexOf('action=add-tag') === -1 || (xhr.responseText || '').indexOf('<wp_error') !== -1) return;
                        var url = new URL(window.location.href);
                        url.searchParams.set('message', '1');
                        window.location.assign(url.toString());
                    });
                })(jQuery);
            </script>
            <?php
        });
    }

    /**
     * The fieldset on a term's Edit screen (`{taxonomy}_edit_form_fields`),
     * as one row of the form table.
     */
    public function render_term_edit(\WP_Term $term): void
    {
        $this->store = new TermMetaStore();
        ?>
        <tr class="form-field taw-term-fields taw-term-fields--edit" id="taw-term-<?php echo esc_attr($this->id); ?>">
            <th scope="row"><?php echo $this->buildTitleWithIcon(); ?></th>
            <td>
                <?php
                wp_nonce_field($this->id . '_nonce_action', $this->id . '_nonce');
                $this->render_fields_container((int) $term->term_id);
                ?>
            </td>
        </tr>
        <?php
    }

    /**
     * Store the fieldset's values on a term (`created_{taxonomy}` /
     * `edited_{taxonomy}`): the same nonce, validation and sanitizing as a
     * post, gated on `edit_term`. Programmatic `wp_insert_term()` calls carry
     * no nonce and are left alone.
     */
    public function save_term(int $term_id): void
    {
        if (
            !isset($_POST[$this->id . '_nonce']) ||
            !wp_verify_nonce(
                sanitize_text_field(wp_unslash($_POST[$this->id . '_nonce'])),
                $this->id . '_nonce_action'
            )
        ) {
            return;
        }

        if (!current_user_can('edit_term', $term_id)) {
            return;
        }

        $term = get_term($term_id);
        if (!$term instanceof \WP_Term || !in_array($term->taxonomy, $this->termTaxonomies(), true)) {
            return;
        }

        $this->store = new TermMetaStore();
        $errors = $this->save_fields($term_id);

        if (!empty($errors)) {
            set_transient('taw_validation_errors_term_' . $term_id, $errors, 30);
        }
    }

    /* 
     * MARK: Users
     * 
     */

    /** The fieldset on Profile and Edit User (`show_user_profile` / `edit_user_profile`). */
    public function render_user_edit(\WP_User $user): void
    {
        $this->store = new UserMetaStore();
        $this->render_user_section((int) $user->ID);
    }

    /**
     * The fieldset on Add New User (`user_new_form`). Multisite's "add
     * existing user" form passes another context and gets nothing.
     */
    public function render_user_new(string $context = 'add-new-user'): void
    {
        if ($context !== 'add-new-user') {
            return;
        }
        $this->store = new UserMetaStore();
        $this->render_user_section(0);
    }

    private function render_user_section(int $user_id): void
    {
        ?>
        <div class="taw-user-fields" id="taw-user-<?php echo esc_attr($this->id); ?>">
            <h2 class="taw-user-fields__title"><?php echo $this->buildTitleWithIcon(); ?></h2>
            <?php
            wp_nonce_field($this->id . '_nonce_action', $this->id . '_nonce');
            $this->render_fields_container($user_id);
            ?>
        </div>
        <?php
    }

    /**
     * Store the fieldset's values on a user (`personal_options_update`,
     * `edit_user_profile_update`, `user_register`): the same nonce,
     * validation and sanitizing as a post, gated on `edit_user`.
     * Programmatic `wp_insert_user()` calls carry no nonce and are left alone.
     */
    public function save_user(int $user_id): void
    {
        if (
            !isset($_POST[$this->id . '_nonce']) ||
            !wp_verify_nonce(
                sanitize_text_field(wp_unslash($_POST[$this->id . '_nonce'])),
                $this->id . '_nonce_action'
            )
        ) {
            return;
        }

        if (!current_user_can('edit_user', $user_id)) {
            return;
        }

        $this->store = new UserMetaStore();
        $errors = $this->save_fields($user_id);

        if (!empty($errors)) {
            set_transient('taw_validation_errors_user_' . $user_id, $errors, 30);
        }
    }

    /**
     * MARK: Helpers
     */

    /**
     * Build an Alpine.js x-show expression from a field's conditions.
     *
     * The trick: Alpine watches the actual form inputs by their name attribute.
     * We use $watch or direct references via x-model/x-ref, but the simplest
     * approach for WordPress metaboxes is using the `$el.closest('form')` to
     * read sibling field values.
     *
     * We attach an x-data listener at the metabox level that tracks all field values.
     */
    /**
     * @param array  $conditions     Field condition definitions.
     * @param array  $local_field_ids Sub-field IDs local to the current repeater row.
     *                                When a condition references one of these, the expression
     *                                reads from `rowFields[id]` (row-level reactive state)
     *                                instead of falling back to the outer `fields[prefixed_id]`.
     */
    private function build_conditions_expression(array $conditions, array $local_field_ids = []): string
    {
        $parts = [];

        foreach ($conditions as $condition) {
            $raw_id   = $condition['id'] ?? $condition['field'] ?? '';
            $operator = $condition['operator'] ?? '==';
            $value    = $condition['value'];

            // Sibling within the same repeater row → rowFields scope; otherwise outer fields scope.
            if ($raw_id !== '' && in_array($raw_id, $local_field_ids, true)) {
                $field_ref = "rowFields['{$raw_id}']";
            } else {
                $field_name = $this->prefix . $raw_id;
                $field_ref  = "fields['{$field_name}']";
            }

            $safe_val  = is_numeric($value) ? $value : "'" . esc_js($value) . "'";

            $parts[] = match ($operator) {
                '=='       => "{$field_ref} == {$safe_val}",
                '!='       => "{$field_ref} != {$safe_val}",
                'contains' => "{$field_ref} && {$field_ref}.includes({$safe_val})",
                'empty'    => "!{$field_ref} || {$field_ref} === ''",
                '!empty'   => "{$field_ref} && {$field_ref} !== ''",
                default    => "{$field_ref} == {$safe_val}",
            };
        }

        return implode(' && ', $parts);
    }

    /**
     * Safely read a value from $_POST with WordPress unslashing.
     *
     * WordPress adds slashes to all $_POST data during boot (legacy
     * from magic_quotes). wp_unslash() reverses that so values like
     * "Marco's Theme" don't get saved as "Marco\'s Theme".
     *
     * This method deliberately does NOT sanitize — that's the caller's
     * job via sanitize_field(), because the correct sanitizer depends
     * on the field type (text vs textarea vs URL vs wysiwyg, etc.)
     *
     * @param string $key The $_POST key to read.
     * @return string The unslashed value, or empty string if not set.
     */
    private function getPostValue(string $key): string
    {
        if (!isset($_POST[$key])) {
            return '';
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in save() before any getPostValue() calls
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- caller handles type-specific sanitization via sanitize_field()
        return wp_unslash($_POST[$key]);
    }

    /**
     * MARK: Sanitization
     */

    /**
     * Sanitize a raw submitted value according to its field type.
     *
     * Fields with `'sanitize' => 'code'` bypass standard sanitization and
     * preserve raw content for users with the `unfiltered_html` capability
     * (falling back to `wp_kses_post()` for everyone else).
     *
     * @param array<string, mixed> $field Field definition array.
     * @param mixed                $value Raw value from `$_POST`.
     * @return mixed Sanitized value ready to be stored via `update_post_meta()`.
     */
    private function sanitize_field(array $field, mixed $value): mixed
    {
        if (($field['type'] ?? '') === 'json') {
            return self::sanitizeJsonValue($value);
        }

        // Fields with 'sanitize' => 'code' preserve raw content for trusted users.
        if (($field['sanitize'] ?? '') === 'code') {
            return current_user_can('unfiltered_html') ? $value : wp_kses_post($value);
        }

        $type = $field['type'] ?? 'text';

        return match ($type) {
            'text', 'select' => sanitize_text_field($value),
            'textarea'       => sanitize_textarea_field($value),
            'url'            => esc_url_raw($value),
            'number'         => self::sanitizeNumberValue($value),
            'image'          => absint($value),
            'wysiwyg'        => wp_kses_post($value),
            'checkbox'       => in_array($value, ['1', 1, true], true) ? '1' : '0',
            'range'          => floatval($value),
            'color'          => sanitize_hex_color($value) ?: '',
            'datepicker'     => sanitize_text_field($value),
            'icon'           => sanitize_key($value),
            'post_select'       => $this->sanitize_post_select($field, $value),
            'repeater'          => $this->sanitize_repeater($field, $value),
            'files'             => $this->sanitize_files($value),
            'gradient_text'     => self::sanitizeGradientTextValue($value),
            'hubspot_form'      => self::sanitizeHubspotFormValue($value),
            'link'              => self::sanitizeLinkValue($value),
            default          => sanitize_text_field($value),
        };
    }

    /**
     * Sanitize post selector value. Instance wrapper around
     * {@see self::sanitizePostSelectValue()} — kept so the save() path reads
     * the same as the other private sanitize_* helpers.
     */
    private function sanitize_post_select(array $field, mixed $value): string
    {
        return self::sanitizePostSelectValue($field, $value);
    }

    /**
     * Sanitize a post_select value.
     * Single mode: returns a post ID as string.
     * Multi mode: returns a JSON array of post IDs.
     *
     * Static so the Visual Editor endpoint, `fields:set`, and Content\Importer
     * all reach the same rules the admin metabox save uses.
     *
     * @param array<string, mixed> $field
     */
    public static function sanitizePostSelectValue(array $field, mixed $value): string
    {
        $multiple = !empty($field['multiple']);

        if (!$multiple) {
            // Single mode: just a post ID
            $id = absint($value);
            return $id ? (string) $id : '';
        }

        // Multi mode: JSON array of IDs
        $ids = json_decode(is_string($value) ? $value : (string) wp_json_encode($value), true);
        if (!is_array($ids)) {
            return '[]';
        }

        // Sanitize each ID, remove zeros and duplicates
        $clean = array_values(array_unique(array_filter(array_map('absint', $ids))));

        // Enforce max if set
        $max = $field['max'] ?? 0;
        if ($max > 0) {
            $clean = array_slice($clean, 0, $max);
        }

        return (string) wp_json_encode($clean);
    }

    /**
     * Sanitize files field value. Instance wrapper around
     * {@see self::sanitizeFilesValue()}.
     */
    private function sanitize_files(mixed $value): string
    {
        return self::sanitizeFilesValue($value);
    }

    /**
     * Sanitize a files-field value — a JSON array of attachment IDs, each
     * coerced with absint(). Static, for the same reason as
     * {@see self::sanitizePostSelectValue()}.
     */
    public static function sanitizeFilesValue(mixed $value): string
    {
        $ids = json_decode(is_string($value) ? $value : (string) wp_json_encode($value), true);
        if (!is_array($ids)) {
            return '[]';
        }

        $clean = array_values(array_filter(array_map('absint', $ids)));
        return (string) wp_json_encode($clean, JSON_UNESCAPED_UNICODE);
    }

    /**
     * Sanitize a gradient_text value — a JSON array of
     * `{"text": string, "highlighted": bool}` segments, in authoring order.
     * A segment with empty text (after sanitizing) is dropped; `highlighted`
     * always normalizes to a real boolean regardless of how the client sent
     * it (JS `true`/`false`, or the string forms a hand-built payload might
     * use).
     *
     * Static — shared by the instance save path, the static
     * {@see self::sanitizeForStorage()} path (`fields:set`,
     * `Content\Importer`), and {@see \TAW\Core\OptionsPage\OptionsPage}'s
     * own `sanitize_field()`, so the segment shape can never drift between
     * a Metabox field and an OptionsPage field of the same type.
     */
    public static function sanitizeGradientTextValue(mixed $value): string
    {
        $segments = json_decode(is_string($value) ? $value : (string) wp_json_encode($value), true);
        if (!is_array($segments)) {
            return '[]';
        }

        $clean = [];
        foreach ($segments as $segment) {
            if (!is_array($segment)) {
                continue;
            }

            $rawText = (string) ($segment['text'] ?? '');
            $text = sanitize_text_field($rawText);
            if ($text === '') {
                continue;
            }

            // sanitize_text_field() trims the string — fine for almost every
            // other field type, but a gradient_text segment's boundary
            // whitespace is often the literal space between it and its
            // neighbor (e.g. a highlighted word/phrase sitting mid-sentence,
            // the field type's primary use case), and renderGradientText()
            // concatenates segments with no separator of its own. Restore a
            // single boundary space wherever the original text had one —
            // never anything else from the original string, so this can't
            // reopen whatever sanitize_text_field() just closed.
            if (preg_match('/^\s/', $rawText)) {
                $text = ' ' . $text;
            }
            if (preg_match('/\s$/', $rawText)) {
                $text .= ' ';
            }

            $clean[] = [
                'text'        => $text,
                'highlighted' => in_array($segment['highlighted'] ?? false, ['1', 1, true], true),
            ];
        }

        return (string) wp_json_encode($clean, JSON_UNESCAPED_UNICODE);
    }

    /**
     * Sanitize a hubspot_form value — a JSON object of
     * `{"portal_id": string, "form_id": string, "region": string}`, the
     * config {@see \TAW\Core\Integrations\Hubspot::render()} needs to embed
     * a form. `region` defaults to HubSpot's own default region ('na1') when
     * blank, since an empty region breaks the embed silently rather than
     * loudly.
     *
     * Static for the same cross-class-sharing reason as
     * {@see self::sanitizeGradientTextValue()}.
     */
    /**
     * Sanitize a link value — JSON (or an array) `{url, label, new_tab}` —
     * to the stored JSON string, or '' when there's no URL (no link).
     * Accepts arrays for REST, the data panel and the importer.
     */
    public static function sanitizeLinkValue(mixed $value): string
    {
        $link = is_string($value) ? json_decode($value, true) : $value;
        if (!is_array($link)) {
            return '';
        }

        $url = esc_url_raw(trim((string) ($link['url'] ?? '')));
        if ($url === '') {
            return '';
        }

        return (string) wp_json_encode([
            'url'     => $url,
            'label'   => sanitize_text_field((string) ($link['label'] ?? '')),
            'new_tab' => in_array($link['new_tab'] ?? false, [true, 1, '1', 'true', 'on'], true),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    public static function sanitizeHubspotFormValue(mixed $value): string
    {
        $config = is_string($value) ? (json_decode($value, true) ?: []) : $value;
        if (!is_array($config)) {
            $config = [];
        }

        $clean = [
            'portal_id' => sanitize_text_field((string) ($config['portal_id'] ?? '')),
            'form_id'   => sanitize_text_field((string) ($config['form_id'] ?? '')),
            'region'    => sanitize_text_field((string) ($config['region'] ?? '')) ?: 'na1',
        ];

        return (string) wp_json_encode($clean, JSON_UNESCAPED_UNICODE);
    }

    /**
     * Sanitize repeater value.
     * Decodes JSON, sanitizes each sub-field in each row,
     * then re-encodes as clean JSON.
     */
    private function sanitize_repeater(array $field, mixed $value): string
    {
        // A nested repeater's value may already be the row's decoded array.
        $rows = is_array($value) ? $value : json_decode((string) $value, true);
        if (!is_array($rows)) {
            return '[]';
        }

        $sub_fields = $field['fields'] ?? [];
        $max = $field['max'] ?? 0;

        // Enforce max rows
        if ($max > 0) {
            $rows = array_slice($rows, 0, $max);
        }

        // Build a lookup of sub-field definitions by ID
        $field_map = [];
        foreach ($sub_fields as $sf) {
            $field_map[$sf['id']] = $sf;
        }

        $clean_rows = [];
        foreach ($rows as $row) {
            if (!is_array($row)) continue;

            $clean_row = [];
            foreach ($row as $key => $val) {
                // Only allow known sub-field keys
                if (!isset($field_map[$key])) continue;

                // A readonly sub-field is never written from POST, even if a
                // fabricated key/value made it into the submitted JSON blob.
                if (!empty($field_map[$key]['readonly'])) continue;

                $cleaned = $this->sanitize_field($field_map[$key], $val);

                // Nested repeaters: store as a decoded PHP array rather than a JSON
                // string so that the parent wp_json_encode() produces clean nested JSON
                // (e.g. {"child":[{...}]}) with no backslash-escaped inner quotes.
                // update_post_meta() internally calls wp_unslash(), which would strip
                // those escapes and corrupt the outer JSON if we stored it as a string.
                if (($field_map[$key]['type'] ?? '') === 'repeater') {
                    $clean_row[$key] = json_decode($cleaned, true) ?: [];
                } else {
                    $clean_row[$key] = $cleaned;
                }
            }

            // Only keep rows that have at least one non-empty value.
            // Nested repeaters are stored as PHP arrays, so also filter out [].
            $has_content = array_filter($clean_row, fn($v) => $v !== '' && $v !== '0' && $v !== '[]' && $v !== []);
            if (!empty($has_content)) {
                $clean_rows[] = $clean_row;
            }
        }

        return wp_json_encode($clean_rows, JSON_UNESCAPED_UNICODE);
    }

    /**
     * Sanitize a value based on a field config from the registry.
     * 
     * Used by the visual editor REST endpoint to sanitize incoming
     * values using the same rules as the metabox save handler.
     *
     * @param array $fieldConfig The field config array from getFieldConfig().
     * @param mixed $value       The raw value to sanitize.
     * @return mixed The sanitized value.
     */
    public static function sanitizeValue(array $fieldConfig, mixed $value): mixed
    {
        if (($fieldConfig['type'] ?? '') === 'json') {
            return self::sanitizeJsonValue($value);
        }

        // Fields with 'sanitize' => 'code' preserve raw content for trusted users
        if (($fieldConfig['sanitize'] ?? '') === 'code') {
            return current_user_can('unfiltered_html') ? $value : wp_kses_post($value);
        }

        $type = $fieldConfig['type'] ?? 'text';

        return match ($type) {
            'text', 'select' => sanitize_text_field($value),
            'textarea'       => sanitize_textarea_field($value),
            'url'            => esc_url_raw($value),
            'number'         => self::sanitizeNumberValue($value),
            'image'          => absint($value),
            'wysiwyg'        => wp_kses_post($value),
            'checkbox'       => in_array($value, ['1', 1, true], true) ? '1' : '0',
            'range'          => floatval($value),
            'color'          => sanitize_hex_color($value) ?: '',
            'datepicker'     => sanitize_text_field($value),
            'icon'           => sanitize_key($value),
            default          => sanitize_text_field($value),
        };
    }

    /**
     * MARK: Validation
     * 
     * Validate a single field value.
     *
     * @return true|string True if valid, error message string if invalid.
     */
    private function validate_field(array $field, mixed $value): true|string
    {
        // Readonly fields are never saved from POST (see save()), so there's
        // nothing meaningful to validate — a stale/absent submitted value
        // should never block saving the rest of the metabox.
        if (!empty($field['readonly'])) {
            return true;
        }

        $label = $field['label'] ?? $field['id'];

        // A link is empty without a URL (its inputs post JSON either way).
        if (($field['type'] ?? '') === 'link') {
            $value = self::sanitizeLinkValue($value);
        }

        $isJson = ($field['type'] ?? '') === 'json';
        if ($isJson) {
            $value = is_string($value) ? trim($value) : self::sanitizeJsonValue($value);
        }

        // Required check
        if (!empty($field['required']) && ($value === '' || $value === null)) {
            /* translators: %s: field label */
            return sprintf(__('%s is required.', 'taw-core'), $label);
        }

        return self::validateCustom($field, $value, $isJson);
    }

    /**
     * The JSON parse check (json fields) and the field's own `validate`
     * callable. A json field's callable runs only once the JSON parses, with
     * the decoded value (PHP arrays) and, when it takes a second parameter,
     * the submitted text (decode that yourself to tell `{}` from `[]`); an
     * empty json field isn't checked. Shared by options pages.
     *
     * @param array<string, mixed> $field
     */
    public static function validateCustom(array $field, mixed $value, bool $isJson): true|string
    {
        $label = $field['label'] ?? $field['id'];
        $args = [$value];
        if ($isJson) {
            if ($value === '') {
                return true;
            }
            $parsed = self::parseJson((string) $value);
            if (!$parsed['ok']) {
                /* translators: 1: field label, 2: the JSON parser's message */
                return sprintf(__('%1$s: invalid JSON (%2$s).', 'taw-core'), $label, $parsed['error']);
            }
            $args = self::acceptsArguments($field['validate'] ?? null, 2) ? [$parsed['value'], $value] : [$parsed['value']];
        }

        // Custom validation callback
        if (isset($field['validate']) && is_callable($field['validate'])) {
            $result = call_user_func_array($field['validate'], $args);
            if ($result !== true) {
                /* translators: %s: field label */
                return is_string($result) ? $result : sprintf(__('%s is invalid.', 'taw-core'), $label);
            }
        }

        return true;
    }

    /* -------------------------------------------------------------------------
     * Template Helpers (static)
     * ---------------------------------------------------------------------- */

    /**
     * Retrieve a single meta value.
     *
     * @param int    $post_id  The post/page ID.
     * @param string $field_id Field ID (without prefix).
     * @param string $prefix   Meta key prefix. Default '_taw_'.
     * @return mixed The raw meta value; while none is stored, the field's
     *               default (see `defaults`), else empty string.
     */
    public static function get(int $post_id, string $field_id, string $prefix = '_taw_'): mixed
    {
        $value = get_post_meta($post_id, $prefix . $field_id, true);

        return self::$defaultIndex !== [] ? self::withDefault($post_id, $prefix . $field_id, $value) : $value;
    }

    /**
     * A term's stored field value — {@see self::get()} for terms.
     *
     * @param string $prefix Meta key prefix. Default '_taw_'.
     * @return mixed The raw meta value, or empty string if not set.
     */
    public static function get_term(int $term_id, string $field_id, string $prefix = '_taw_'): mixed
    {
        return self::term($term_id, $prefix)->get($field_id);
    }

    /**
     * A user's stored field value — {@see self::get()} for users.
     *
     * @param string $prefix Meta key prefix. Default '_taw_'.
     * @return mixed The raw meta value, or empty string if not set.
     */
    public static function get_user(int $user_id, string $field_id, string $prefix = '_taw_'): mixed
    {
        return self::user($user_id, $prefix)->get($field_id);
    }

    /** Typed reads of a user's fields, like {@see self::term()}. */
    public static function user(int $user_id, string $prefix = '_taw_'): FieldReader
    {
        return new FieldReader(new UserMetaStore(), $user_id, $prefix);
    }

    /**
     * Typed reads of a term's fields (`->bool()`, `->repeater()`,
     * `->imageUrl()`, …), shaped like the post helpers.
     */
    public static function term(int $term_id, string $prefix = '_taw_'): FieldReader
    {
        return new FieldReader(new TermMetaStore(), $term_id, $prefix);
    }

    /**
     * Retrieve a checkbox/toggle meta value as a boolean.
     *
     * Usage:
     * ```php
     * if (Metabox::get_bool($post->ID, 'hero_show_cta')) {
     *     // render the CTA
     * }
     * ```
     *
     * @param int    $post_id  The post/page ID.
     * @param string $field_id Field ID (without prefix).
     * @param string $prefix   Meta key prefix. Default '_taw_'.
     * @return bool True if the stored value is '1', false otherwise.
     */
    public static function get_bool(int $post_id, string $field_id, string $prefix = '_taw_'): bool
    {
        return (string) self::get($post_id, $field_id, $prefix) === '1';
    }


    /**
     * Retrieve an image URL from a saved attachment ID meta value.
     *
     * @param int    $post_id  The post/page ID.
     * @param string $field_id Field ID (without prefix).
     * @param string $size     WordPress image size. Default 'full'.
     * @param string $prefix   Meta key prefix. Default '_taw_'.
     * @return string Image URL, or empty string if none is set.
     */
    public static function get_image_url(int $post_id, string $field_id, string $size = 'full', string $prefix = '_taw_'): string
    {
        $attachment_id = absint(self::get($post_id, $field_id, $prefix));
        if (!$attachment_id) {
            return '';
        }

        $src = wp_get_attachment_image_url($attachment_id, $size);

        return $src ?: '';
    }

    /**
     * Retrieve a color meta value with an optional fallback.
     * 
     * Usage:
     * $bg = Metabox::get_color($post->ID, 'hero_bg_color', '#ffffff');
     * echo '<section style="background-color: ' . esc_attr($bg) . ';">';
     *
     * @param int    $post_id  The post/page ID.
     * @param string $field_id Field ID (without prefix).
     * @param string $fallback Fallback color if none is set. Default ''.
     * @param string $prefix   Meta key prefix. Default '_taw_'.
     */
    public static function get_color(int $post_id, string $field_id, string $fallback = '', string $prefix = '_taw_'): string
    {
        $color = (string) self::get($post_id, $field_id, $prefix);
        return $color !== '' ? $color : $fallback;
    }

    /**
     * Retrieve post selector value as an array of post IDs.
     * Works for both single and multi mode.
     * 
     * Usage:
     * // Single mode — get the one post
     * $featured_id = Metabox::get_posts($post->ID, 'featured_post')[0] ?? null;
     * 
     * // Multi mode — loop through
     * $related_ids = Metabox::get_posts($post->ID, 'related_posts');
     * foreach ($related_ids as $related_id) {
     *  // render each related post
     * }
     *
     * @param int    $post_id  The post/page ID.
     * @param string $field_id Field ID (without prefix).
     * @param string $prefix   Meta key prefix. Default '_taw_'.
     * @return int[] Array of post IDs.
     */
    public static function get_posts(int $post_id, string $field_id, string $prefix = '_taw_'): array
    {
        $raw = self::get($post_id, $field_id, $prefix);

        if (empty($raw)) {
            return [];
        }

        // Try JSON first (multi mode)
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            return array_filter(array_map('absint', $decoded));
        }

        // Fall back to single ID
        $id = absint($raw);
        return $id ? [$id] : [];
    }

    /**
     * Retrieve repeater data as an array of associative arrays.
     * 
     * Usage:
     * $team = Metabox::get_repeater($post->ID, 'team_members');
     * foreach($team as $member) {
     *  echo '<div class="team-card">';
     *  echo '<h3>' . esc_html($member['name'] ?? '') . '</h3>';
     *  echo '<p>' . esc_html($member['role'] ?? '') . '</p>';
     *  echo '</div>';
     * }
     *
     * @param int    $post_id  The post/page ID.
     * @param string $field_id Field ID (without prefix).
     * @param string $prefix   Meta key prefix. Default '_taw_'.
     * @return array[] Array of rows, each row is an associative array.
     */
    public static function get_repeater(int $post_id, string $field_id, string $prefix = '_taw_'): array
    {
        $raw = self::get($post_id, $field_id, $prefix);
        if (empty($raw)) return [];

        $rows = json_decode($raw, true);
        return is_array($rows) ? $rows : [];
    }

    /**
     * Retrieve gradient_text data as an array of `{text, highlighted}` segments.
     *
     * Usage:
     * $segments = Metabox::get_gradient_text($post->ID, 'hero_heading');
     * echo Metabox::renderGradientText($segments, 'bg-clip-text text-transparent bg-gradient-to-r from-cyan-500 to-blue-500');
     *
     * @param int    $post_id  The post/page ID.
     * @param string $field_id Field ID (without prefix).
     * @param string $prefix   Meta key prefix. Default '_taw_'.
     * @return array[] Array of `{text: string, highlighted: bool}` segments.
     */
    public static function get_gradient_text(int $post_id, string $field_id, string $prefix = '_taw_'): array
    {
        $raw = self::get($post_id, $field_id, $prefix);
        if (empty($raw)) return [];

        $segments = json_decode($raw, true);
        return is_array($segments) ? $segments : [];
    }

    /**
     * Render a gradient_text value (a JSON string or already-decoded array
     * of `{text, highlighted}` segments) as HTML: plain segments pass
     * through `esc_html()` untouched, highlighted segments are wrapped in a
     * `<span>` carrying `$highlightClass` — the caller's own gradient
     * utility classes (e.g. a Tailwind `bg-clip-text text-transparent
     * bg-gradient-to-r ...` stack), since the actual gradient is a per-theme
     * design decision this framework method has no business hard-coding.
     *
     * Pure formatter — no WordPress post lookup, so it's usable directly on
     * a value already read via {@see self::get_gradient_text()} or
     * {@see \TAW\Core\OptionsPage\OptionsPage::get()}.
     *
     * @param array|string $value          Segments array, or the raw JSON string.
     * @param string       $highlightClass Class(es) applied to each highlighted segment's `<span>`.
     */
    public static function renderGradientText(array|string $value, string $highlightClass): string
    {
        $segments = is_string($value) ? json_decode($value, true) : $value;
        if (!is_array($segments)) {
            return '';
        }

        $html = '';
        foreach ($segments as $segment) {
            if (!is_array($segment)) {
                continue;
            }
            $text = esc_html((string) ($segment['text'] ?? ''));
            $html .= !empty($segment['highlighted'])
                ? sprintf('<span class="%s">%s</span>', esc_attr($highlightClass), $text)
                : $text;
        }

        return $html;
    }

    /**
     * Sanitize a repeater value (array of rows) outside the metabox form: the
     * REST field, the data panel, the visual editor, `fields:set` and
     * Content\Importer. Stores what {@see self::sanitize_repeater()} stores
     * for the same rows: each sub-field through
     * {@see self::sanitizeForStorage()} (so files/post_select/gradient_text/
     * hubspot_form inside a row keep their JSON, which the scalar-only
     * sanitizeValue() used to blank), nested repeaters as decoded arrays
     * inside the row (a JSON string would be double-encoded), `max` rows at
     * most, and rows with no content dropped.
     * Returns a JSON string ready for update_post_meta().
     *
     * @param array $fieldConfig The repeater's full config (must include 'fields' sub-array).
     * @param mixed $value       Array of row objects or a JSON string.
     */
    public static function sanitizeRepeaterRows(array $fieldConfig, mixed $value): string
    {
        $subFields = $fieldConfig['fields'] ?? [];
        $rows      = is_array($value)
            ? $value
            : (json_decode(wp_unslash((string) $value), true) ?? []);

        // Build a fast lookup of sub-field configs keyed by sub-field ID
        $sfMap = [];
        foreach ($subFields as $sf) {
            if (!empty($sf['id'])) {
                $sfMap[$sf['id']] = $sf;
            }
        }

        if (!is_array($rows)) {
            $rows = [];
        }
        $max = (int) ($fieldConfig['max'] ?? 0);
        if ($max > 0) {
            $rows = array_slice($rows, 0, $max);
        }

        $sanitized = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $sanitizedRow = [];
            foreach ($row as $key => $val) {
                // Skip internal display-URL keys added for image preview
                if (str_starts_with((string) $key, '_')) {
                    continue;
                }
                $sf    = $sfMap[$key] ?? ['type' => 'text', 'id' => $key];
                $clean = self::sanitizeForStorage($sf, $val);
                if (($sf['type'] ?? 'text') === 'repeater') {
                    $clean = json_decode((string) $clean, true) ?: [];
                }
                $sanitizedRow[$key] = $clean;
            }
            // Same rule as sanitize_repeater(): a row needs at least one value.
            $hasContent = array_filter($sanitizedRow, static fn ($v) => $v !== '' && $v !== '0' && $v !== '[]' && $v !== [] && $v !== null);
            if ($hasContent !== []) {
                $sanitized[] = $sanitizedRow;
            }
        }

        return (string) wp_json_encode($sanitized, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * A number field's value. Empty stays empty: 0 is an answer, and a page
     * would show it.
     */
    public static function sanitizeNumberValue(mixed $value): float|string
    {
        return $value === null || (is_string($value) && trim($value) === '') ? '' : floatval($value);
    }

    /**
     * Sanitize a value for a field and persist it to post meta, using the
     * exact same path as an admin metabox save (see {@see self::save()}):
     * type-appropriate sanitization, then `wp_slash()` before
     * `update_post_meta()` — the slash counteracts the `wp_unslash()`
     * `update_post_meta()` runs internally, so a value containing `"` or `\`
     * (common in repeater JSON) round-trips intact.
     *
     * The single write primitive shared by `fields:set` and
     * `TAW\Core\Content\Importer`, so none of them re-implement the
     * sanitize/slash/store sequence (and drift from it).
     *
     * @param array<string, mixed> $fieldConfig A field config from {@see self::get_field_config()}.
     * @param mixed                $value       Raw value (scalar, or JSON string / array for repeater/files/post_select).
     * @return mixed The value actually stored (post-sanitization).
     */
    public static function writeMeta(int $postId, array $fieldConfig, mixed $value): mixed
    {
        return self::writeTo(new PostMetaStore(), $postId, $fieldConfig, $value);
    }

    /**
     * {@see self::writeMeta()} for any store: the same sanitize + wp_slash +
     * write sequence on post, term or user meta (ADR-0008).
     *
     * @param array<string, mixed> $fieldConfig
     * @return mixed The value actually stored (post-sanitization).
     */
    public static function writeTo(MetaStore $store, int $objectId, array $fieldConfig, mixed $value): mixed
    {
        $sanitized = self::sanitizeForStorage($fieldConfig, $value);

        $store->set($objectId, self::metaKeyOf($fieldConfig), wp_slash($sanitized));

        return $sanitized;
    }

    /**
     * The meta key a field config stores under: its `meta_key` (qualified
     * registry entries, which get group sub-fields right), else prefix + id.
     *
     * @param array<string, mixed> $fieldConfig
     */
    public static function metaKeyOf(array $fieldConfig): string
    {
        if (isset($fieldConfig['meta_key']) && is_string($fieldConfig['meta_key']) && $fieldConfig['meta_key'] !== '') {
            return $fieldConfig['meta_key'];
        }

        return (string) ($fieldConfig['prefix'] ?? '_taw_') . (string) ($fieldConfig['id'] ?? '');
    }

    /**
     * Type-aware sanitization for a stored value — the static counterpart of
     * the instance {@see self::sanitize_field()}, covering every field type
     * (scalars via {@see self::sanitizeValue()}, plus repeater / files /
     * post_select). Returns the value ready for `update_post_meta()` (JSON
     * string for the structured types), before any `wp_slash()`.
     *
     * @param array<string, mixed> $fieldConfig
     */
    public static function sanitizeForStorage(array $fieldConfig, mixed $value): mixed
    {
        return match ($fieldConfig['type'] ?? 'text') {
            'repeater'      => self::sanitizeRepeaterRows($fieldConfig, $value),
            'files'         => self::sanitizeFilesValue($value),
            'post_select'   => self::sanitizePostSelectValue($fieldConfig, $value),
            'gradient_text' => self::sanitizeGradientTextValue($value),
            'hubspot_form'  => self::sanitizeHubspotFormValue($value),
            'link'          => self::sanitizeLinkValue($value),
            'json'          => self::sanitizeJsonValue($value),
            default         => self::sanitizeValue($fieldConfig, $value),
        };
    }

    /**
     * Retrieve the config for a registered field.
     * Returns null if the field isn't registered or isn't editor-enabled
     */
    public static function get_field_config(string $fieldId): ?array
    {
        return self::$fieldRegistry[$fieldId] ?? null;
    }

    public static function getFieldRegistry(): array
    {
        return self::$fieldRegistry;
    }

    /**
     * Every field keyed by qualified id (`"{metabox id}.{field id}"`), including
     * group parents. See {@see self::$qualifiedRegistry}.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function getQualifiedRegistry(): array
    {
        return self::$qualifiedRegistry;
    }

    /**
     * The fields that store a value on one object, keyed by meta key: the
     * lookup that maps meta keys to configs without going through bare ids,
     * so each metabox keeps its own config and any prefix works (ADR-0008).
     *
     * Group parents own no meta and are left out; their sub-fields are
     * included. When two metaboxes on the same post type store the same meta
     * key, the later one wins, as in the bare registry.
     *
     * @param string $objectType 'post', 'term' or 'user'.
     * @param string $subtype    The post type, or the taxonomy; unused for users.
     * @return array<string, array<string, mixed>> meta key → config (with `qualified_id`, `field_key`, `meta_key`).
     */
    public static function fieldsFor(string $objectType, string $subtype = ''): array
    {
        if (!in_array($objectType, ['post', 'term', 'user'], true) || ($objectType !== 'user' && $subtype === '')) {
            return [];
        }

        $fields = [];
        foreach (self::$qualifiedRegistry as $config) {
            if (($config['type'] ?? 'text') === 'group') {
                continue;
            }
            $screens = is_array($config['screens'] ?? null) ? array_map('strval', $config['screens']) : [];
            if ($objectType === 'user') {
                if (!self::screensTargetUsers($screens)) {
                    continue;
                }
            } else {
                $targets = $objectType === 'term' ? self::screensToTaxonomies($screens) : self::screensToPostTypes($screens);
                if (!in_array($subtype, $targets, true)) {
                    continue;
                }
            }
            $fields[(string) $config['meta_key']] = $config;
        }

        return $fields;
    }

    /**
     * Every field on one object that a reference can mean, best match first.
     *
     * The reference is a qualified id (`"hero.heading"`), a meta key
     * (`"_taw_hero_heading"`), or a bare id (`"hero_heading"`). A bare id can
     * match several fields when metaboxes with different prefixes share it;
     * the `_taw_` one comes first.
     *
     * @return list<array<string, mixed>>
     */
    public static function fieldMatches(string $objectType, string $subtype, string $ref): array
    {
        $fields = self::fieldsFor($objectType, $subtype);

        foreach ($fields as $config) {
            if ($config['qualified_id'] === $ref) {
                return [$config];
            }
        }

        if (isset($fields[$ref])) {
            return [$fields[$ref]];
        }

        $matches = array_values(array_filter($fields, static fn (array $config): bool => $config['field_key'] === $ref));
        usort($matches, static fn (array $a, array $b): int => (($b['prefix'] ?? '') === '_taw_') <=> (($a['prefix'] ?? '') === '_taw_'));

        return $matches;
    }

    /**
     * The config for a field on one object (see {@see self::fieldMatches()}),
     * or null when no field for that object matches.
     *
     * @return array<string, mixed>|null
     */
    public static function fieldFor(string $objectType, string $subtype, string $ref): ?array
    {
        return self::fieldMatches($objectType, $subtype, $ref)[0] ?? null;
    }

    /**
     * Every concrete post type that has at least one Metabox attached to it,
     * derived from the field registry's `screens` lists.
     *
     * A screen entry resolves to a post type by the same rule
     * {@see self::parseScreens()} uses: a template filename (`*.php`) or a
     * bare page/post slug is page-scoped by TAW convention and resolves to
     * `page`; a registered post-type slug resolves to itself.
     *
     * This is a reliable "human-curated TAW content" signal — used by
     * {@see \TAW\Core\Content\Exporter} to auto-include `public => false`
     * content CPTs, and by {@see \TAW\Core\Rest\FieldMetaRegistrar} to place
     * REST meta.
     *
     * @return list<string>
     */
    public static function postTypesWithMetabox(): array
    {
        $types = [];

        foreach (self::$qualifiedRegistry as $config) {
            $screens = is_array($config['screens'] ?? null) ? $config['screens'] : [];
            foreach (self::screensToPostTypes($screens) as $postType) {
                $types[$postType] = true;
            }
        }

        return array_keys($types);
    }

    /**
     * Resolve a raw `screens` list (post-type slugs / page slugs / template
     * filenames) to concrete post types.
     *
     * @param list<string> $screens
     * @return list<string>
     */
    public static function screensToPostTypes(array $screens): array
    {
        $types = [];
        foreach ($screens as $screen) {
            $screen = (string) $screen;
            if ($screen === '' || self::isTermScreen($screen) || self::isUserScreen($screen)) {
                continue;
            }
            if (str_ends_with($screen, '.php')) {
                $types['page'] = true;
            } elseif (post_type_exists($screen)) {
                $types[$screen] = true;
            } else {
                $types['page'] = true;
            }
        }

        return array_keys($types);
    }

    /**
     * The taxonomies of a raw `screens` list's term targets
     * (`"term:genre"` → `genre`).
     *
     * @param list<string> $screens
     * @return list<string>
     */
    public static function screensToTaxonomies(array $screens): array
    {
        $taxonomies = [];
        foreach ($screens as $screen) {
            $screen = (string) $screen;
            if (self::isTermScreen($screen) && strlen($screen) > 5) {
                $taxonomies[substr($screen, 5)] = true;
            }
        }

        return array_keys($taxonomies);
    }

    private static function isTermScreen(string $screen): bool
    {
        return str_starts_with($screen, 'term:');
    }

    /** `"user"` in screens targets the user screens (ADR-0008), never a page slug. */
    private static function isUserScreen(string $screen): bool
    {
        return $screen === 'user';
    }

    /**
     * Whether a raw `screens` list targets users.
     *
     * @param list<string> $screens
     */
    public static function screensTargetUsers(array $screens): bool
    {
        return in_array('user', array_map('strval', $screens), true);
    }

    /** Whether this metabox shows on the user screens. */
    public function targetsUsers(): bool
    {
        return self::screensTargetUsers($this->screens);
    }

    /**
     * The taxonomies this metabox shows on (its `"term:<taxonomy>"` screens).
     *
     * @return list<string>
     */
    public function termTaxonomies(): array
    {
        return self::screensToTaxonomies($this->screens);
    }

    /**
     * Retrieve the editor config for a field
     * Returns null if the field doesn't exists or has editor disabled.
     * Returns true for simple 'editor' => true declarations.
     * Returns the settings array for 'editor' => [...] declarations.
     *
     * All registered fields are editor-enabled by default.
     * Set 'editor' => false on a field to explicitly opt it out.
     */
    public static function getAllFieldConfigs(): array
    {
        return self::$fieldRegistry;
    }

    /**
     * Set (or clear) the block ID context for the next Metabox construction.
     * Called by MetaBlock::initMetaboxes() around registerMetaboxes().
     */
    public static function setCurrentBlockId(?string $blockId): void
    {
        self::$currentBlockId = $blockId;
    }

    public static function get_editor_config(string $fieldId): mixed
    {
        $field = self::$fieldRegistry[$fieldId] ?? null;

        if (! $field) {
            return null;
        }

        return self::editorConfigOf($field);
    }

    /**
     * {@see self::get_editor_config()} for a config already in hand (from
     * {@see self::fieldFor()}).
     *
     * @param array<string, mixed> $field
     */
    public static function editorConfigOf(array $field): mixed
    {
        // Default true — opt-out via 'editor' => false. A json field has no
        // inline editor control, so it's off unless the field asks for it.
        $editor = $field['editor'] ?? (($field['type'] ?? '') !== 'json');

        if ($editor === false || $editor === null) {
            return null;
        }

        return $editor;
    }

    /**
     * Display validation errors stored in a transient as admin notices.
     * 
     * This method is hooked to 'admin_notices' and checks for a transient named
     * 'taw_validation_errors_{post_id}'. If found, it displays each error as
     * an admin notice and then deletes the transient.
     */
    /**
     * The user a user screen is about: Profile (you), Edit User (`user_id`),
     * or the Users list right after Add New User (`update=add&id=`).
     */
    private static function noticeUserId(): int
    {
        global $pagenow;

        return match ($pagenow ?? '') {
            'profile.php'   => (int) get_current_user_id(),
            'user-edit.php' => isset($_GET['user_id']) ? absint($_GET['user_id']) : 0,
            'users.php'     => isset($_GET['update'], $_GET['id']) && $_GET['update'] === 'add' ? absint($_GET['id']) : 0,
            default         => 0,
        };
    }

    public static function displayValidationErrors(): void
    {
        global $post;
        if ($post) {
            $key = 'taw_validation_errors_' . $post->ID;
        } elseif (isset($_GET['tag_ID'])) {
            // A term's Edit screen, after save_term() found errors.
            $key = 'taw_validation_errors_term_' . absint($_GET['tag_ID']);
        } elseif (($userId = self::noticeUserId()) > 0) {
            // A user screen, after save_user() found errors.
            $key = 'taw_validation_errors_user_' . $userId;
        } else {
            return;
        }

        // The block editor's metabox save renders this screen unseen (a fetch
        // following the redirect): leave the errors for the reload.
        if (!self::isPageLoad()) {
            return;
        }

        $errors = get_transient($key);
        if (!$errors) return;

        delete_transient($key);

        foreach ($errors as $error) {
            printf(
                '<div class="notice notice-error is-dismissible"><p>%s</p></div>',
                esc_html($error)
            );
        }
    }
}
