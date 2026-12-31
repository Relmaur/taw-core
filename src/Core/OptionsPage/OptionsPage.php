<?php

declare(strict_types=1);

namespace TAW\Core\OptionsPage;

use TAW\Core\Content\FieldCodec;
use TAW\Core\Metabox\Metabox;
use TAW\Core\Metabox\Tabs;
use TAW\Core\Rest\FieldMetaRegistrar;
use TAW\Core\Schema\Definition\OptionsPage as OptionsPageDefinition;
use TAW\Helpers\Framework;
use TAW\Support\Alpine;


if (!defined('ABSPATH')) {
    exit;
}

/**
 * Configuration-driven Options Page.
 *
 * Uses the same field config format as Metabox, but stores
 * values in wp_options instead of post_meta.
 *
 * Supported field types: text, url, number, textarea, wysiwyg, select,
 * checkbox, color, range, datepicker, image, files, group, post_select,
 * repeater, gradient_text, hubspot_form, link.
 *
 * Usage:
 *   new OptionsPage([
 *       'id'         => 'taw_general',
 *       'title'      => 'TAW Settings',
 *       'menu_title' => 'TAW Settings',
 *       'fields'     => [
 *           ['id' => 'company_phone', 'label' => 'Phone', 'type' => 'text'],
 *       ],
 *   ]);
 *
 * Retrieval:
 *   OptionsPage::get('company_phone');
 *
 * REST (opt-in per page, off by default):
 *   'rest' => 'private'  the page's options appear in /wp/v2/settings
 *                        (manage_options; read and write, validated and
 *                        sanitized like the form);
 *   'rest' => 'public'   also GET taw/v1/options/<page id>, readable by
 *                        anyone — every field on the page.
 */
class OptionsPage
{
    private string $id;
    private string $title;
    private string $menu_title;
    private string $capability;
    private string $prefix;
    private array  $fields;
    private array  $tabs;
    private string $icon;
    private ?int   $position;
    private string $rest;
    private bool   $settingsRegistered = false;

    /**
     * Flat registry of every options field ever registered, keyed by its
     * full option name (prefix + id, group sub-fields already compounded).
     * The options-side equivalent of {@see Metabox::getFieldRegistry()} —
     * lets Content\Exporter / FieldMetaRegistrar look up an option's field
     * type without holding an OptionsPage instance.
     *
     * @var array<string, array<string, mixed>>
     */
    private static array $fieldRegistry = [];

    /**
     * Group fields, keyed by the group's own option name (prefix + group id):
     * their sub-fields are stored as `{prefix}{group}_{sub}` and listed in
     * the field registry, and this keeps the group itself for typed reads
     * (`Taw::option('social')->field('x')`, ADR-0009).
     *
     * @var array<string, array<string, mixed>>
     */
    private static array $groupRegistry = [];

    /**
     * What an option reads, and its field shows, while nothing is stored:
     * `'defaults' => ['field_id' => value]` on the page config, kept by
     * full option name. `content:defaults` saves them.
     *
     * @var array<string, mixed>
     */
    private static array $defaults = [];

    public function __construct(array $config)
    {
        $this->id         = $config['id'];
        $this->title      = $config['title']      ?? $config['id'];
        $this->menu_title = $config['menu_title']  ?? $this->title;
        $this->capability = $config['capability']  ?? 'manage_options';
        $this->prefix     = $config['prefix']      ?? '_taw_';
        $this->fields     = $config['fields']      ?? [];
        $this->tabs       = $config['tabs']        ?? [];
        $this->icon       = $config['icon']        ?? 'dashicons-admin-generic';
        $this->position   = $config['position']    ?? null;
        $this->rest       = in_array($config['rest'] ?? '', OptionsPageDefinition::REST_MODES, true) ? $config['rest'] : '';

        foreach ($this->get_all_fields() as $field) {
            self::$fieldRegistry[$this->prefix . $field['id']] = array_merge($field, [
                'option_page'       => $this->id,
                'option_page_title' => $this->title,
                'prefix'            => $this->prefix,
            ]);
        }
        foreach ($this->fields as $field) {
            if (($field['type'] ?? '') === 'group' && !empty($field['fields'])) {
                self::$groupRegistry[$this->prefix . $field['id']] = array_merge($field, [
                    'option_page'       => $this->id,
                    'option_page_title' => $this->title,
                    'prefix'            => $this->prefix,
                ]);
            }
        }

        foreach ((array) ($config['defaults'] ?? []) as $fieldKey => $value) {
            $fieldConfig = self::$fieldRegistry[$this->prefix . $fieldKey] ?? null;
            if ($fieldConfig !== null && !Metabox::isUnset($value, $fieldConfig)) {
                self::$defaults[$this->prefix . $fieldKey] = $value;
            }
        }

        add_action('admin_menu', [$this, 'register_page']);
        add_action('admin_init', [$this, 'register_settings']);
        add_action('admin_enqueue_scripts', [$this, 'enqueue_admin_assets']);

        // Only pages that opt in touch REST, so other sites gain no hook.
        if ($this->rest !== '') {
            add_action('rest_api_init', [$this, 'register_rest']);
        }
    }

    /**
     * Every registered options field, keyed by full option name.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function getFieldRegistry(): array
    {
        return self::$fieldRegistry;
    }

    /**
     * Every declared default, by full option name.
     *
     * @return array<string, mixed>
     */
    public static function defaults(): array
    {
        return self::$defaults;
    }

    /**
     * An option's default in its stored form (structured values as JSON),
     * or null when it has none.
     */
    public static function defaultOf(string $optionName): mixed
    {
        if (!array_key_exists($optionName, self::$defaults)) {
            return null;
        }
        $value = self::$defaults[$optionName];

        return is_array($value) ? (string) wp_json_encode($value, JSON_UNESCAPED_UNICODE) : $value;
    }

    /** @internal Tests only. */
    public static function resetForTests(): void
    {
        self::$fieldRegistry = [];
        self::$groupRegistry = [];
        self::$defaults = [];
    }

    /**
     * An option's value as its field shows it: the stored value, else the
     * page's default, else the field's own `default`.
     *
     * @param array<string, mixed> $field
     */
    private static function current(string $optionName, array $field): mixed
    {
        $value = get_option($optionName, $field['default'] ?? '');
        if (Metabox::isUnset($value, $field)) {
            return self::defaultOf($optionName) ?? $value;
        }

        return $value;
    }

    /**
     * An option's value for the settings form: input the last save rejected
     * under `'on_invalid' => 'keep'`, else {@see self::current()}.
     *
     * @param array<string, mixed> $field
     */
    private static function formValue(string $optionName, array $field): mixed
    {
        $rejected = Metabox::rejectedInput('option', 0);

        return isset($rejected[$optionName]) ? $rejected[$optionName]['value'] : self::current($optionName, $field);
    }

    /**
     * Group fields by the group's option name (see {@see self::$groupRegistry}).
     *
     * @return array<string, array<string, mixed>>
     */
    public static function getGroupRegistry(): array
    {
        return self::$groupRegistry;
    }

    /**
     * Look up a registered options field by its bare ID (no prefix) — the
     * options-side equivalent of {@see \TAW\Core\Metabox\Metabox::get_field_config()}.
     * Unlike Metabox's registry, {@see self::$fieldRegistry} is keyed by the
     * full option name (prefix + id), so this does a linear scan matching on
     * `id` — used by `fields:set`/`fields:get` (CLI callers only pass the
     * bare ID, matching Metabox field convention), which don't know a
     * field's prefix ahead of time.
     *
     * @return array<string, mixed>|null
     */
    public static function getFieldConfig(string $fieldId): ?array
    {
        foreach (self::$fieldRegistry as $config) {
            if (($config['id'] ?? null) === $fieldId) {
                return $config;
            }
        }

        return null;
    }

    /**
     * Sanitize a value for an options field and persist it via
     * `update_option()` — the options-side counterpart of
     * {@see \TAW\Core\Metabox\Metabox::writeMeta()}. Reuses Metabox's static
     * `sanitizeForStorage()` for the actual sanitization, matching how
     * `Content\Importer::encodeOptionForStorage()` already sanitizes
     * options-registry values — a single sanitizer shared by both storage
     * backends, since the rule for a given field type never depends on
     * where the value ends up.
     *
     * No `wp_slash()` before `update_option()`: unlike `update_post_meta()`,
     * `update_option()` does not run the value through `wp_unslash()`
     * internally (see `Content\Importer::applyOption()`, which writes
     * options the same way).
     *
     * @param array<string, mixed> $fieldConfig A field config from {@see self::getFieldConfig()}.
     * @return mixed The value actually stored (post-sanitization).
     */
    public static function writeOption(array $fieldConfig, mixed $value): mixed
    {
        $prefix = $fieldConfig['prefix'] ?? '_taw_';
        $id     = $fieldConfig['id'] ?? '';

        $sanitized = Metabox::sanitizeForStorage($fieldConfig, $value);

        update_option($prefix . $id, $sanitized);

        return $sanitized;
    }

    public function enqueue_admin_assets(string $hook): void
    {
        if ($hook !== 'toplevel_page_' . $this->id) {
            return;
        }

        Alpine::enqueue();

        wp_enqueue_style(
            'taw-metaboxes',
            Framework::url('assets/admin.css'),
            [],
            Framework::version()
        );

        Metabox::enqueue_field_scripts($this->fields);
    }

    /**
     * Register the admin menu page.
     */
    public function register_page(): void
    {
        add_menu_page(
            $this->title,
            $this->menu_title,
            $this->capability,
            $this->id,
            [$this, 'render_page'],
            $this->icon,
            $this->position
        );
    }

    /**
     * Register each field as a WordPress setting.
     *
     * Group sub-fields are expanded to separate options (e.g. _taw_group_subfield).
     * Repeater fields are registered as a single option storing JSON.
     */
    public function register_settings(): void
    {
        // A REST page registers on rest_api_init too; one registration per
        // request, or the sanitize filter would run twice.
        if ($this->settingsRegistered) {
            return;
        }
        $this->settingsRegistered = true;

        foreach ($this->get_all_fields() as $field) {
            $option_name = $this->prefix . $field['id'];

            $args = [
                'sanitize_callback' => function ($value) use ($field, $option_name) {
                    $validation = $this->validate_field($field, $value);
                    if ($validation !== true) {
                        // Not loaded outside wp-admin (REST validates first, in validate_rest_settings()).
                        if (function_exists('add_settings_error')) {
                            add_settings_error(
                                $option_name,
                                $option_name . '_error',
                                $validation,
                                'error'
                            );
                        }
                        // Never stored; with 'on_invalid' => 'keep' (a json
                        // field's default) the input also comes back in the form.
                        if (Metabox::keepsInvalid($field)) {
                            Metabox::rememberRejected('option', 0, [$option_name => ['value' => $value, 'error' => $validation]]);
                        }
                        return get_option($option_name);
                    }

                    return $this->sanitize_field($field, $value);
                },
            ];

            if ($this->rest !== '') {
                $args['show_in_rest'] = ['schema' => self::restSchema($field)];
            }

            register_setting($this->id, $option_name, $args);
        }
    }

    /**
     * The field's schema in /wp/v2/settings: scalar types as in REST post
     * meta, JSON-stored types as their raw string (the form's own format).
     *
     * @param array<string, mixed> $field
     * @return array<string, mixed>
     */
    private static function restSchema(array $field): array
    {
        $type = (string) ($field['type'] ?? 'text');

        return [
            'type'        => in_array($type, FieldCodec::STRUCTURED_TYPES, true)
                ? 'string'
                : (FieldMetaRegistrar::SCALAR_REST_TYPE[$type] ?? 'string'),
            'title'       => (string) ($field['label'] ?? ''),
            'description' => (string) ($field['description'] ?? ''),
        ];
    }

    /**
     * rest_api_init, for pages with `rest` set.
     */
    public function register_rest(): void
    {
        $this->register_settings();

        add_filter('rest_request_before_callbacks', [$this, 'validate_rest_settings'], 10, 3);

        if ($this->rest === 'public' && preg_match('/^[A-Za-z0-9_-]+$/', $this->id)) {
            register_rest_route('taw/v1', '/options/' . $this->id, [
                'methods'             => 'GET',
                'callback'            => [$this, 'rest_public_values'],
                'permission_callback' => '__return_true',
            ]);
        }
    }

    /**
     * Runs the form's validation (required, url, number min/max, custom
     * `validate`) on writes to /wp/v2/settings, so a bad value is a 400
     * naming the option, not a silent keep of the old value.
     *
     * @param mixed $response
     * @param mixed $handler
     * @return mixed
     */
    public function validate_rest_settings($response, $handler, \WP_REST_Request $request)
    {
        if (is_wp_error($response)
            || $request->get_route() !== '/wp/v2/settings'
            || !in_array($request->get_method(), ['POST', 'PUT', 'PATCH'], true)
            // Unauthorized requests get the endpoint's own 401/403, never field messages.
            || !current_user_can('manage_options')) {
            return $response;
        }

        $params = $request->get_params();
        $errors = [];
        foreach ($this->get_all_fields() as $field) {
            $option_name = $this->prefix . $field['id'];
            if (!array_key_exists($option_name, $params) || $params[$option_name] === null) {
                continue;
            }

            $validation = $this->validate_field($field, $params[$option_name]);
            if ($validation !== true) {
                $errors[$option_name] = $validation;
            }
        }

        if ($errors === []) {
            return $response;
        }

        return new \WP_Error(
            'rest_invalid_param',
            sprintf(__('Invalid parameter(s): %s', 'taw-core'), implode(', ', array_keys($errors))),
            ['status' => 400, 'params' => $errors]
        );
    }

    /**
     * GET taw/v1/options/<page id>: every field on the page by field id
     * (group sub-fields by their compound id), decoded like REST post fields.
     *
     * @return array<string, mixed>
     */
    public function rest_public_values(): array
    {
        $values = [];
        foreach ($this->get_all_fields() as $field) {
            $values[$field['id']] = FieldCodec::decode($field, self::current($this->prefix . $field['id'], $field));
        }

        return $values;
    }

    /**
     * Flatten all fields for Settings API registration.
     *
     * - Tab fields: pulled from $this->fields by ID reference.
     * - Group fields: expanded to sub-fields with compound IDs ({group_id}_{sub_id}).
     * - Repeater fields: included as a single field (stores JSON blob).
     */
    private function get_all_fields(): array
    {
        $source = [];

        if (empty($this->tabs)) {
            $source = $this->fields;
        } else {
            foreach ($this->tabs as $tab) {
                foreach ($tab['fields'] as $field_id) {
                    foreach ($this->fields as $field) {
                        if ($field['id'] === $field_id) {
                            $source[] = $field;
                        }
                    }
                }
            }
        }

        $flat = [];
        foreach ($source as $field) {
            if (($field['type'] ?? '') === 'group' && !empty($field['fields'])) {
                foreach ($field['fields'] as $sub) {
                    $flat[] = array_merge($sub, ['id' => $field['id'] . '_' . $sub['id']]);
                }
            } else {
                $flat[] = $field;
            }
        }

        return $flat;
    }

    /**
     * Build initial Alpine.js reactive values from all current option values.
     */
    private function build_initial_values(): array
    {
        $values = [];
        foreach ($this->get_all_fields() as $field) {
            $option_name = $this->prefix . $field['id'];
            $values[$option_name] = self::formValue($option_name, $field);
        }
        return $values;
    }

    /**
     * Render the full admin page.
     *
     * The form element carries the Alpine.js reactive state so that
     * conditional fields (x-show) can reference any option value by name.
     */
    public function render_page(): void
    {
        if (!current_user_can($this->capability)) {
            return;
        }

        $initial_values = $this->build_initial_values();
        $x_data_json    = wp_json_encode($initial_values, JSON_UNESCAPED_UNICODE);
?>
        <div class="wrap taw-options-page">
            <h1><?php echo esc_html($this->title); ?></h1>

            <?php settings_errors(); ?>

            <form method="post" action="options.php"
                x-data="{ fields: <?php echo esc_attr($x_data_json); ?> }"
                x-init="
                    $el.querySelectorAll('input, select, textarea').forEach(el => {
                        if (el.name && fields.hasOwnProperty(el.name)) {
                            el.addEventListener('input', () => { fields[el.name] = el.value; });
                            el.addEventListener('change', () => { fields[el.name] = el.value; });
                        }
                    });
                ">
                <?php settings_fields($this->id); ?>

                <?php if (!empty($this->tabs)): ?>
                    <?php $this->render_tabs(); ?>
                <?php else: ?>
                    <div class="taw-options-fields fields-container">
                        <?php $this->render_fields($this->fields); ?>
                    </div>
                <?php endif; ?>

                <?php submit_button(); ?>
            </form>
        </div>
    <?php
    }

    /**
     * Render tabbed layout.
     *
     * Uses its own x-data scope for activeTab; the fields reactive state
     * is inherited from the form's parent Alpine scope.
     */
    private function render_tabs(): void
    {
    ?>
        <?php $tabIds = Tabs::idBase($this->id); ?>
        <div class="taw-tabbed" x-data="{ activeTab: 0 }">
            <div class="tabs" <?php echo Tabs::listAttributes(); ?>>
                <?php foreach ($this->tabs as $index => $tab): ?>
                    <div class="tab-title"
                        :class="activeTab === <?php echo $index; ?> ? 'active' : ''"
                        @click="activeTab = <?php echo $index; ?>"
                        <?php echo Tabs::tabAttributes($tabIds, (int) $index, count($this->tabs)); ?>>
                        <?php if (!empty($tab['icon'])): ?>
                            <img src="<?php echo esc_url($tab['icon']); ?>" alt="">
                        <?php endif; ?>
                        <p><?php echo esc_html($tab['label'] ?? __('Tab', 'taw-core')); ?></p>
                    </div>
                <?php endforeach; ?>
            </div>
            <div class="tab-content--wrapper">
                <?php foreach ($this->tabs as $index => $tab):
                    $tab_fields = array_filter($this->fields, function ($field) use ($tab) {
                        return in_array($field['id'], $tab['fields'] ?? []);
                    });
                ?>
                    <div class="fields-container"
                        <?php echo Tabs::panelAttributes($tabIds, (int) $index); ?>
                        x-show="activeTab === <?php echo $index; ?>"
                        x-cloak>
                        <?php $this->render_fields($tab_fields); ?>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
        <?php
    }

    /**
     * Render a set of fields, reading values from wp_options.
     *
     * Supports: width (--span), required asterisk, and conditional visibility
     * via Alpine.js x-show — requires the parent form to carry x-data fields.
     */
    private function render_fields(array $fields): void
    {
        foreach ($fields as $field) {
            $field_id      = $this->prefix . $field['id'];
            $value         = self::formValue($field_id, $field);
            $label         = $field['label'] ?? '';
            $desc          = $field['description'] ?? '';
            $has_conditions = !empty($field['conditions']);
        ?>
            <div class="field" style="--span: <?php echo esc_attr($field['width'] ?? '100'); ?>;"
                <?php if ($has_conditions): ?>
                x-show="<?php echo esc_attr($this->build_conditions_expression($field['conditions'])); ?>"
                x-cloak
                <?php endif; ?>>
                <div class="field-and-label">
                    <label for="<?php echo esc_attr($field_id); ?>" class="field-label">
                        <?php echo esc_html($label); ?>
                        <?php if (!empty($field['required'])): ?>
                            <span class="taw-required">*</span>
                        <?php endif; ?>
                    </label>
                    <?php $this->render_field($field, $field_id, $value); ?>
                </div>
                <?php if ($desc): ?>
                    <p class="description"><?php echo esc_html($desc); ?></p>
                <?php endif; ?>
            </div>
        <?php
        }
    }

    /**
     * Render a single field by type.
     *
     * Mirrors Metabox::render_field() — the name attribute equals the option name
     * so the WordPress Settings API picks it up on form submit.
     */
    private function render_field(array $field, string $field_id, mixed $value): void
    {
        $type        = $field['type'] ?? 'text';
        $placeholder = $field['placeholder'] ?? '';

        switch ($type) {

            /* ---- Text ---- */
            case 'text':
                printf(
                    '<input type="text" id="%s" name="%s" value="%s" placeholder="%s" class="regular-text">',
                    esc_attr($field_id),
                    esc_attr($field_id),
                    esc_attr($value),
                    esc_attr($placeholder)
                );
                break;

            /* ---- URL ---- */
            case 'url':
                printf(
                    '<input type="url" id="%s" name="%s" value="%s" placeholder="%s" class="regular-text">',
                    esc_attr($field_id),
                    esc_attr($field_id),
                    esc_url($value),
                    esc_attr($placeholder)
                );
                break;

            /* ---- Number ---- */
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

            /* ---- Textarea ---- */
            case 'textarea':
                printf(
                    '<textarea id="%s" name="%s" rows="%d" class="large-text" placeholder="%s">%s</textarea>',
                    esc_attr($field_id),
                    esc_attr($field_id),
                    intval($field['rows'] ?? 4),
                    esc_attr($placeholder),
                    esc_textarea($value)
                );
                break;

            /* ---- WYSIWYG ---- */
            case 'wysiwyg':
                wp_editor($value ?: '', $field_id, [
                    'textarea_name' => $field_id,
                    'textarea_rows' => intval($field['rows'] ?? 8),
                    'media_buttons' => $field['media_buttons'] ?? true,
                    'teeny'         => $field['teeny'] ?? false,
                ]);
                break;

            /* ---- Select ---- */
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

            /* ---- Checkbox ---- */
            case 'checkbox':
                printf('<input type="hidden" name="%s" value="0">', esc_attr($field_id));
                printf(
                    '<label class="taw-toggle"><input type="checkbox" id="%s" name="%s" value="1" %s><span class="taw-toggle-slider"></span></label>',
                    esc_attr($field_id),
                    esc_attr($field_id),
                    checked($value, '1', false)
                );
                break;

            /* ---- Color Picker ---- */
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

            /* ---- Datepicker ---- */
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

            /* ---- Range ---- */
            case 'range':
                $min     = $field['min']  ?? 0;
                $max     = $field['max']  ?? 100;
                $step    = $field['step'] ?? 1;
                $unit    = $field['unit'] ?? '';
                $current = $value !== '' ? $value : ($field['default'] ?? $min);
            ?>
                <div class="taw-range-field" x-data="{ val: <?php echo floatval($current); ?> }">
                    <div class="taw-range-controls">
                        <input type="range"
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

            /* ---- Image ---- */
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
            <?php
                break;

            /* ---- Files (multi-attachment gallery) ---- */
            case 'files':
                $ids        = is_array($value) ? $value : ($value ? json_decode((string) $value, true) : []);
                if (!is_array($ids)) $ids = [];
                $limit      = $field['limit']      ?? 0;
                $file_types = $field['file_types']  ?? '';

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
            <?php
                break;

            /* ---- Group ---- */
            case 'group':
                $this->render_group($field['fields'] ?? [], $field_id);
                break;

            /* ---- Post Selector ---- */
            case 'post_select':
                $multiple   = !empty($field['multiple']);
                $post_types = $field['post_type'] ?? 'post';
                $max        = $field['max'] ?? 0;

                if ($multiple) {
                    $selected_ids = is_array($value) ? $value : ($value ? json_decode((string) $value, true) : []);
                    if (!is_array($selected_ids)) $selected_ids = [];
                } else {
                    $selected_ids = $value ? [absint($value)] : [];
                }

                $selected_posts = [];
                foreach ($selected_ids as $pid) {
                    $p = get_post($pid);
                    if ($p && $p->post_status === 'publish') {
                        $thumb_id       = get_post_thumbnail_id($p->ID);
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
                    <input type="hidden"
                        class="taw-post-selector-input"
                        id="<?php echo esc_attr($field_id); ?>"
                        name="<?php echo esc_attr($field_id); ?>"
                        value="<?php echo esc_attr($value); ?>">
                    <div class="taw-post-selector-selected"></div>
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

            /* ---- Repeater ---- */
            case 'repeater':
                $sub_fields   = $field['fields']       ?? [];
                $max_rows     = $field['max']           ?? 0;
                $min_rows     = $field['min']           ?? 0;
                $button_label = $field['button_label']  ?? __('Add Row', 'taw-core');
                $layout       = $field['layout']        ?? '';

                // A repeater inside a repeater row arrives as the row's decoded
                // array (rows store nested repeaters that way, as Metabox does).
                if (is_array($value)) {
                    $value = wp_json_encode($value, JSON_UNESCAPED_UNICODE) ?: '[]';
                }
                $rows = $value ? json_decode((string) $value, true) : [];
                if (!is_array($rows)) $rows = [];

                $tpl_placeholder = '__TAWRPT_' . $field_id . '__';
            ?>
                <div class="taw-repeater"
                    data-field-id="<?php echo esc_attr($field_id); ?>"
                    data-placeholder="<?php echo esc_attr($tpl_placeholder); ?>"
                    data-max="<?php echo intval($max_rows); ?>"
                    data-min="<?php echo intval($min_rows); ?>"
                    <?php if ($layout): ?>data-layout="<?php echo esc_attr($layout); ?>"<?php endif; ?>>
                    <input type="hidden"
                        class="taw-repeater-input"
                        id="<?php echo esc_attr($field_id); ?>"
                        name="<?php echo esc_attr($field_id); ?>"
                        value="<?php echo esc_attr($value ?: '[]'); ?>">
                    <div class="taw-repeater-rows">
                        <?php foreach ($rows as $row_index => $row_data):
                            $this->render_repeater_row($sub_fields, $field_id, $row_index, $row_data);
                        endforeach; ?>
                    </div>
                    <button type="button" class="button taw-repeater-add">
                        <?php echo esc_html($button_label); ?>
                    </button>
                    <template class="taw-repeater-template">
                        <?php $this->render_repeater_row($sub_fields, $field_id, $tpl_placeholder, []); ?>
                    </template>
                </div>
            <?php
                break;

            /* ---- Gradient Text (multi-segment, per-segment gradient highlight) ---- */
            case 'gradient_text':
                Metabox::render_gradient_text_field($field_id, $value);
                break;

            /* ---- HubSpot Form (portal/form/region embed config) ---- */
            case 'hubspot_form':
                Metabox::render_hubspot_form_field($field_id, $value);
                break;

            case 'link':
                Metabox::render_link_field($field_id, $value);
                break;

            case 'json':
                Metabox::render_json_field($field_id, $value, (int) ($field['rows'] ?? 12));
                break;

            /* ---- Default ---- */
            default:
                printf(
                    '<input type="text" id="%s" name="%s" value="%s" class="regular-text">',
                    esc_attr($field_id),
                    esc_attr($field_id),
                    esc_attr($value)
                );
                break;
        }
    }

    /**
     * Render group sub-fields, each stored as its own option (_taw_{group_id}_{sub_id}).
     */
    private function render_group(array $group_fields, string $field_id_prefix): void
    {
        ?><div class="fields-container"><?php
        foreach ($group_fields as $field) {
            $field_id = $field_id_prefix . '_' . $field['id'];
            $value    = self::formValue($field_id, $field);
        ?>
            <div class="field" style="--span: <?php echo esc_attr($field['width'] ?? '100'); ?>;">
                <div class="field-and-label">
                    <label for="<?php echo esc_attr($field_id); ?>" class="field-label">
                        <?php echo esc_html($field['label'] ?? ''); ?>
                    </label>
                    <?php $this->render_field($field, $field_id, $value); ?>
                </div>
                <?php if (!empty($field['description'])): ?>
                    <p class="description"><?php echo esc_html($field['description']); ?></p>
                <?php endif; ?>
            </div>
        <?php }
        ?></div><?php
    }

    /**
     * Render a single repeater row (saved data or template row).
     */
    private function render_repeater_row(array $sub_fields, string $field_id, int|string $index, array $row_data): void
    {
        $local_field_ids    = array_column($sub_fields, 'id');
        // Decode HTML entities first — rich-text sub-field values are stored with
        // entities baked in (e.g. a literal " saved as &quot;); without decoding,
        // esc_attr() leaves that "&quot;" in the markup and the browser HTML-decodes
        // it back into a raw, JS-breaking " inside the x-data JSON.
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
                <button type="button" class="taw-repeater-row-remove" title="<?php esc_attr_e('Remove row', 'taw-core'); ?>">&times;</button>
            </div>
            <div class="taw-repeater-row-content">
                <div class="fields-container"
                    x-data="{ rowFields: <?php echo esc_attr(wp_json_encode($initial_row_values, JSON_UNESCAPED_UNICODE)); ?> }"
                    x-init="
                        $el.querySelectorAll('input, select, textarea').forEach(function(el) {
                            var m = el.name && el.name.match(/\[([^\]]+)\]$/);
                            if (m && rowFields.hasOwnProperty(m[1])) {
                                el.addEventListener('input',  function() { rowFields[m[1]] = el.value; });
                                el.addEventListener('change', function() { rowFields[m[1]] = el.value; });
                            }
                        });
                    ">
                    <?php foreach ($sub_fields as $sub_field):
                        $sub_id       = $sub_field['id'];
                        $sub_value    = $row_data[$sub_id] ?? '';
                        $width        = (int) ($sub_field['width'] ?? 100);
                        $has_sub_cond = !empty($sub_field['conditions']);
                        $input_name   = 'taw_repeater[' . $field_id . '][' . $index . '][' . $sub_id . ']';
                    ?>
                        <div class="field" style="--span: <?php echo esc_attr((string) $width); ?>;"
                            <?php if ($has_sub_cond): ?>
                            x-show="<?php echo esc_attr($this->build_conditions_expression($sub_field['conditions'], $local_field_ids)); ?>"
                            x-cloak
                            <?php endif; ?>>
                            <div class="field-and-label">
                                <label class="field-label">
                                    <?php echo esc_html($sub_field['label'] ?? ''); ?>
                                </label>
                                <?php $this->render_field($sub_field, $input_name, $sub_value); ?>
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
     * Build an Alpine.js x-show expression from field conditions.
     *
     * Sibling sub-fields within a repeater row are read from rowFields[id];
     * all other references read from the form-level fields[option_name].
     *
     * @param array  $conditions     Condition definitions.
     * @param array  $local_field_ids Sub-field IDs in the current repeater row scope.
     */
    private function build_conditions_expression(array $conditions, array $local_field_ids = []): string
    {
        $parts = [];

        foreach ($conditions as $condition) {
            $raw_id   = $condition['id'] ?? $condition['field'] ?? '';
            $operator = $condition['operator'] ?? '==';
            $value    = $condition['value'];

            if ($raw_id !== '' && in_array($raw_id, $local_field_ids, true)) {
                $field_ref = "rowFields['{$raw_id}']";
            } else {
                $option_name = $this->prefix . $raw_id;
                $field_ref   = "fields['{$option_name}']";
            }

            $safe_val = is_numeric($value) ? $value : "'" . esc_js($value) . "'";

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
     * Validate a field value before saving.
     *
     * Returns true on success, or a string error message on failure.
     */
    private function validate_field(array $field, mixed $value): true|string
    {
        $label = $field['label'] ?? $field['id'];

        // A link is empty without a URL (its inputs post JSON either way).
        if (($field['type'] ?? '') === 'link') {
            $value = Metabox::sanitizeLinkValue($value);
        }

        $isJson = ($field['type'] ?? '') === 'json';
        if ($isJson) {
            $value = is_string($value) ? trim($value) : Metabox::sanitizeJsonValue($value);
        }

        if (!empty($field['required']) && ($value === '' || $value === null)) {
            return sprintf(__('%s is required.', 'taw-core'), $label);
        }

        if ($isJson) {
            return Metabox::validateCustom($field, $value, true);
        }

        if (($field['type'] ?? '') === 'url' && $value !== '' && !filter_var($value, FILTER_VALIDATE_URL)) {
            return sprintf(__('%s must be a valid URL.', 'taw-core'), $label);
        }

        if (($field['type'] ?? '') === 'number' && $value !== '') {
            $num = floatval($value);
            if (isset($field['min']) && $num < $field['min']) {
                return sprintf(__('%s must be at least %s.', 'taw-core'), $label, $field['min']);
            }
            if (isset($field['max']) && $num > $field['max']) {
                return sprintf(__('%s must be at most %s.', 'taw-core'), $label, $field['max']);
            }
        }

        if (isset($field['validate']) && is_callable($field['validate'])) {
            $result = call_user_func($field['validate'], $value);
            if ($result !== true) {
                return is_string($result) ? $result : sprintf(__('%s is invalid.', 'taw-core'), $label);
            }
        }

        return true;
    }

    /**
     * Sanitize a field value — mirrors Metabox::sanitize_field().
     */
    private function sanitize_field(array $field, mixed $value): mixed
    {
        if (($field['type'] ?? '') === 'json') {
            return Metabox::sanitizeJsonValue($value);
        }

        if (($field['sanitize'] ?? '') === 'code') {
            return current_user_can('unfiltered_html') ? $value : wp_kses_post($value);
        }

        $type = $field['type'] ?? 'text';

        return match ($type) {
            'text', 'select' => sanitize_text_field($value),
            'textarea'       => sanitize_textarea_field($value),
            'url'            => esc_url_raw($value),
            'number'         => Metabox::sanitizeNumberValue($value),
            'image'          => absint($value),
            'wysiwyg'        => wp_kses_post($value),
            'checkbox'       => in_array($value, ['1', 1, true], true) ? '1' : '0',
            'range'          => floatval($value),
            'color'          => sanitize_hex_color($value) ?: '',
            'datepicker'     => sanitize_text_field($value),
            'post_select'    => $this->sanitize_post_select($field, $value),
            'files'          => $this->sanitize_files($value),
            'repeater'       => $this->sanitize_repeater($field, $value),
            // gradient_text/hubspot_form delegate to Metabox's static sanitizers
            // (rather than duplicating the JSON-shape logic here, the way the
            // other structured types above do) — their storage shape has no
            // reason to ever diverge between a Metabox field and an
            // OptionsPage field, so a shared sanitizer removes the risk of
            // the two contexts silently drifting apart.
            'gradient_text'  => Metabox::sanitizeGradientTextValue($value),
            'hubspot_form'   => Metabox::sanitizeHubspotFormValue($value),
            'link'           => Metabox::sanitizeLinkValue($value),
            default          => sanitize_text_field($value),
        };
    }

    /**
     * Sanitize post_select — mirrors Metabox::sanitize_post_select().
     */
    private function sanitize_post_select(array $field, mixed $value): string
    {
        $multiple = !empty($field['multiple']);

        if (!$multiple) {
            $id = absint($value);
            return $id ? (string) $id : '';
        }

        $ids = is_array($value) ? $value : json_decode((string) $value, true);
        if (!is_array($ids)) {
            return '[]';
        }

        $clean = array_values(array_unique(array_filter(array_map('absint', $ids))));

        $max = $field['max'] ?? 0;
        if ($max > 0) {
            $clean = array_slice($clean, 0, $max);
        }

        return wp_json_encode($clean);
    }

    /**
     * Sanitize files — mirrors Metabox::sanitize_files().
     */
    private function sanitize_files(mixed $value): string
    {
        $ids = is_array($value) ? $value : json_decode((string) $value, true);
        if (!is_array($ids)) return '[]';

        $clean = array_values(array_filter(array_map('absint', $ids)));
        return wp_json_encode($clean, JSON_UNESCAPED_UNICODE);
    }

    /**
     * Sanitize repeater — mirrors Metabox::sanitize_repeater().
     */
    private function sanitize_repeater(array $field, mixed $value): string
    {
        // A nested repeater's value is already the row's decoded array.
        $rows = is_array($value) ? $value : json_decode((string) $value, true);
        if (!is_array($rows)) {
            return '[]';
        }

        $sub_fields = $field['fields'] ?? [];
        $max        = $field['max']    ?? 0;

        if ($max > 0) {
            $rows = array_slice($rows, 0, $max);
        }

        $field_map = [];
        foreach ($sub_fields as $sf) {
            $field_map[$sf['id']] = $sf;
        }

        $clean_rows = [];
        foreach ($rows as $row) {
            if (!is_array($row)) continue;

            $clean_row = [];
            foreach ($row as $key => $val) {
                if (!isset($field_map[$key])) continue;

                $cleaned = $this->sanitize_field($field_map[$key], $val);

                if (($field_map[$key]['type'] ?? '') === 'repeater') {
                    $clean_row[$key] = json_decode($cleaned, true) ?: [];
                } else {
                    $clean_row[$key] = $cleaned;
                }
            }

            $has_content = array_filter($clean_row, fn($v) => $v !== '' && $v !== '0' && $v !== '[]' && $v !== []);
            if (!empty($has_content)) {
                $clean_rows[] = $clean_row;
            }
        }

        return wp_json_encode($clean_rows, JSON_UNESCAPED_UNICODE);
    }

    /* -----------------------------------------------------------------
     * Static Retrieval Helpers
     * ----------------------------------------------------------------- */

    /**
     * Get an option value.
     *
     * Usage: OptionsPage::get('company_phone')
     */
    public static function get(string $field_id, string $prefix = '_taw_', mixed $default = ''): mixed
    {
        $value = get_option($prefix . $field_id, null);
        if (($fallback = self::defaultOf($prefix . $field_id)) !== null && Metabox::isUnset($value, self::$fieldRegistry[$prefix . $field_id] ?? null)) {
            return $fallback;
        }

        return $value ?? $default;
    }

    /**
     * Get an image URL from an option that stores an attachment ID.
     */
    public static function get_image_url(string $field_id, string $size = 'full', string $prefix = '_taw_'): string
    {
        $attachment_id = (int) get_option($prefix . $field_id, 0);
        if (!$attachment_id) {
            return '';
        }
        return wp_get_attachment_image_url($attachment_id, $size) ?: '';
    }
}
