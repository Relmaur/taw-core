# TAW Core

The data layer of TAW, packaged for Composer. It covers **data**: a config-driven field engine
(metaboxes, options pages), typed storage, fields exposed over the REST API, and portable content
import/export. Alongside it is an **optional classic-theme toolkit**: PHP block system, Vite asset
pipeline, frontend visual editor, forms and performance tools. You boot either the data layer alone or
both, with one call.

**PHP 8.2+ · GPL-2.0-or-later · `composer require taw/core`**

---

## Quickstart

**Classic theme (the full toolkit)** — in your theme's `functions.php`:

```php
use TAW\Core\Theme\Theme;

Theme::boot();
```

Auto-discovers blocks, initializes Vite, registers REST endpoints, enables the visual editor, and applies performance config.

**Data layer only** (taw-gutenberg, or another TAW theme that needs only data) — after requiring the Composer autoloader:

```php
\TAW\Core\Boot::data();
```

Boots only the data layer: the Tools → TAW Data import/export screen, `GET taw/v1/content/export`, and
REST-registered field meta. It adds nothing presentational — no Vite, no block discovery, and no
Performance optimizations (so your theme's block library CSS is left alone). `Theme::boot()` calls
`Boot::data()` itself, and calling both is harmless: it only runs once per request. See
[ADR-0003](docs/adr/0003-data-layer-and-boot-split.md).

---

## Versioning — a change on `main` is invisible downstream until tagged

Consuming projects (`taw-theme` and any client site) never install `main` — they pin via
`composer.json`'s `"taw/core": "^1.0"` constraint, resolved and locked to a specific **tag** in
their own `composer.lock`. Pushing a commit to this repo's `main` branch, by itself, changes
nothing for any consumer, no matter how long it sits there:

1. **Tag a release** (see the `taw-release` Claude Code skill, umbrella-side) — an annotated
   `vX.Y.Z` tag, pushed.
2. **Only then** does a consumer's `composer update taw/core` have anything new to pick up —
   and that update still needs to happen and be committed (`composer.lock`) in the consumer's
   own repo before its CI, or anyone else's `composer install`, sees the change.

**This bit a real release**: a new `TAW\Core\Seo\Schema` class was added and pushed to `main`,
a consumer block (`taw-theme`'s `FAQ`) was written against it, and local validation passed —
but only because validation copied source files directly into the consumer's `vendor/taw/core/`
by hand, which bypasses Composer's actual version resolution entirely. CI then failed with
`class.notFound`, because the consumer's real `composer.lock` was still pinned to the previous
tag, which predated the new class. **Never validate a `taw-core` change against a consumer by
hand-copying files into its `vendor/`** — the only way to get a true read is: tag → push tag →
`composer update taw/core` in the consumer → run its checks against what that actually
resolved to.

---

## Architecture

```
src/
├── Core/
│   ├── Block/          # BaseBlock, Block, MetaBlock, BlockRegistry, BlockLoader
│   ├── Metabox/        # Metabox & repeater engine
│   ├── OptionsPage/    # Settings pages backed by wp_options
│   ├── Form/           # Frontend form processing and submissions
│   ├── Mail/           # Email delivery with HTML templating
│   ├── Theme/          # Boot entry point
│   ├── Editor/         # Frontend visual editor shell
│   ├── Rest/           # REST API endpoints
│   └── Menu/           # WordPress menu OOP wrappers
├── Support/
│   ├── ViteLoader.php  # Vite asset pipeline
│   ├── Performance.php # WordPress bloat removal and preloads
│   └── utilities.php   # Global helper functions (file-autoloaded, no namespace)
├── Helpers/
│   ├── Framework.php   # Path/URL resolver for portable use
│   ├── Image.php       # Attachment image utilities
│   ├── Svg.php         # SVG upload, sanitization, rendering
│   ├── Editor.php      # Visual editor utilities
│   └── Dump.php        # Debug utilities
└── CLI/
    ├── MakeBlockCommand.php
    ├── ImportBlockCommand.php
    └── ExportBlockCommand.php
languages/              # taw-core's translations (.pot, <locale>.po, <locale>.l10n.php)
tools/i18n.php          # builds them (composer run i18n:*); not shipped
```

**Upgrading an existing site:** see [UPGRADING.md](UPGRADING.md) (also at `vendor/taw/core/UPGRADING.md`): what changes, by the version you're coming from.

**Namespace:** `TAW\` → `src/` (PSR-4). `src/Support/utilities.php` is file-autoloaded (global scope).

---

## Block System

Blocks live in the theme's `/Blocks` directory. `BlockLoader` auto-discovers them at boot.

### MetaBlock — block with post meta

```php
namespace TAW\Blocks\Sections\Hero;

use TAW\Core\Block\MetaBlock;
use TAW\Core\Metabox\Metabox;

class Hero extends MetaBlock {
    protected string $id = 'hero';

    protected function registerMetaboxes(): void {
        new Metabox([
            'id'      => 'taw_hero',
            'title'   => 'Hero Fields',
            'screens' => ['page'],
            'fields'  => [
                ['id' => 'headline', 'label' => 'Headline', 'type' => 'text'],
                ['id' => 'image',    'label' => 'Image',    'type' => 'image'],
            ],
        ]);
    }

    protected function getData(int|false $postId): array {
        return [
            'headline' => $this->getMeta($postId, 'headline') ?: 'Default',
            'image'    => $this->getImageUrl($postId, 'image'),
        ];
    }
}
```

**Non-obvious:** `registerMetaboxes()` is internally deferred to `init`, so `__()` calls are always safe. `getData()` receives `int|false` because `get_the_ID()` returns `false` on 404 pages — `getMeta`, `getImageUrl`, and `getRepeater` return safe empty values when passed `false`.

### Simple Block (no meta)

```php
namespace Blocks\Hero;
use TAW\Core\Block\Block;

class Hero extends Block {
    protected function defaultData(): array {
        return ['title' => 'Default Title'];
    }
}
```

### Block Variations

```php
public static function variations(): array {
    return ['', 'footer', 'landing']; // '' = default variation
}
```

Each variation is a separate registered block sharing metaboxes and templates. Asset enqueuing is deduplicated automatically.

### boot() — early registration

Override `boot()` for early hooks, including form registration. Called at `after_setup_theme` — wrap `__()` calls in `add_action('init', ...)`:

```php
public static function boot(): void
{
    add_action('init', static function () {
        Form::register(['id' => 'hero_cta', 'fields' => [/* ... */]]);
    });
}
```

---

## Metabox System

```php
use TAW\Core\Metabox\Metabox;

new Metabox([
    'id'      => 'page_settings',
    'title'   => 'Page Settings',
    'screens' => ['page', 'page-about.php', 'homepage'], // post type, template file, or slug
    'fields'  => [
        ['id' => 'tagline',    'label' => 'Tagline',    'type' => 'text', 'required' => true],
        ['id' => 'hero_image', 'label' => 'Hero Image', 'type' => 'image'],
    ],
]);
```

### Defaults

`'defaults' => ['field_id' => value]` is what a field reads while nothing is stored for it (v1.80.0+). `Metabox::get()`, `get_repeater()`, `get_bool()` and the other getters, `getMeta()` in a MetaBlock and `Taw::post()->field()` all return it, and the edit screen shows it in the field, so saving the post keeps it. Use it instead of `getMeta(...) ?: 'text'` fallbacks in `getData()`: the page renders the same, and the content can become records.

```php
new Metabox([
    'id'       => 'taw_who',
    'screens'  => ['page-nosotros.php'],
    'fields'   => [['id' => 'who_heading', 'type' => 'text'], ['id' => 'who_items', 'type' => 'repeater', 'fields' => [/* … */]]],
    'defaults' => [
        'who_heading' => __('¿Quiénes somos?', 'taw-theme'),
        'who_items'   => [['title' => 'Uno'], ['title' => 'Dos']], // repeaters, files, post_select: as arrays
    ],
]);
```

- Keys are field ids (group sub-fields by their compound id, `group_sub`). Unknown keys, and empty values, are ignored.
- A field falls back to its default when its stored value is empty as `?:` saw it: nothing, `''`, `'0'`, or an empty JSON list or object (a repeater saved with no rows stores `'[]'`, an image field saved blank `'0'`). A checkbox's `'0'` is a value: unchecked is a choice.
- A default reaches only the posts its metabox applies to (its post types, templates and slugs; v1.95.2). With one metabox per page variation sharing field ids, each page gets its own variation's defaults, and a variation that declares none shows none. A read with no post (an id of 0) still gets the first declared default.
- `OptionsPage` takes the same key; `OptionsPage::get()` falls back to it before its `$default` argument.
- **Save them to the database:** Tools → TAW Data → *Defaults*, or `taw content:defaults` (preview) / `--apply`. Only empty fields are written, on the posts each metabox applies to (its post types, templates and slugs) and on options pages. A journal of the writes goes to `uploads/taw-private/` first; *Undo it* on the screen, or `--undo=<journal>`, reverses them and keeps any field edited since. The preview marks (`*`) a default the field's sanitizing would change (tags in a `text` or `textarea` field): saving stores the sanitized value.
- Not yet in the block editor's data panel (ADR-0007): there the field shows empty until the defaults are saved.

### Field Types

| Type | Notes |
|------|-------|
| `text` | Single-line |
| `textarea` | `rows` key |
| `url` | Validated |
| `number` | `min`, `max`, `step`. An empty one is stored empty, not as 0 (v1.109.1) |
| `select` | `options` as `['value' => 'Label']` |
| `checkbox` | Stored as `'1'` / `'0'` |
| `wysiwyg` | WordPress rich text |
| `color` | WP Color Picker |
| `range` | `min`, `max` |
| `image` | WP Media picker; stores attachment ID |
| `files` | Multi-file; drag-to-reorder; stores JSON array of IDs |
| `group` | Nested fields under shared prefix |
| `post_select` | AJAX post picker; single or multi |
| `repeater` | Dynamic rows stored as JSON; supports nesting |
| `datepicker` | jQuery UI; stored as date string; `date_format`, `min_date`, `max_date` |
| `icon` | Lucide icon picker; stores icon name — **opt-in**, requires `Lucide::enable()` (see [Icon System](#icon-system)) |
| `gradient_text` | Ordered `{text, highlighted}` segments; stores JSON array (see [Gradient Text](#gradient-text)) |
| `hubspot_form` | HubSpot embed config (`portal_id`/`form_id`/`region`); stores JSON object (see [HubSpot Form](#hubspot-form)) |
| `link` | URL, link text and "open in a new tab"; stores one JSON object (see [Link](#link-v1590)) |
| `json` | JSON text in a code editor; stores compact JSON, never invalid JSON (see [JSON](#json-v1990)) |

All fields accept: `id`, `label`, `description`, `placeholder`, `default`, `required`, `width` (%), `readonly` (see [Readonly Fields](#readonly-fields)), `validate` (a callable: `true`, or `false`/an error message) and `on_invalid` (v1.99.0: `'store'`, the default, saves the input even when `validate` fails and shows the error; `'keep'` leaves the stored value as it was and puts the rejected input back in the field on the next load, so nothing typed is lost; a `json` field keeps by default).

### Tabs

```php
new Metabox([
    'id'     => 'hero',
    'title'  => 'Hero',
    'screens' => ['page'],
    'fields' => [/* all fields */],
    'tabs'   => [
        ['id' => 'content', 'label' => 'Content', 'fields' => ['headline', 'body']],
        ['id' => 'media',   'label' => 'Media',   'fields' => ['image', 'video']],
    ],
]);
```

Each tab lists field IDs from `fields`; fields keep their declared order inside a tab, and `width` / `conditions` work as in a flat metabox. Every tab's inputs stay in the DOM (only the active panel is shown), so the whole metabox still posts and saves as one form. Fields that no tab lists are **not** dropped — they render above the tab bar, so a shared field (e.g. a section heading) needs no tab of its own. A tab whose `fields` match nothing is skipped; if no tab resolves to any field, the metabox renders flat. An optional `icon` (image URL) shows beside the tab label. The tab bar is a keyboard-operable tab list (since v1.59.2): Tab reaches the active tab, the arrow keys and Home/End move between tabs, and Enter or Space selects one. Options-page tabs work the same.

### Repeater

```php
[
    'id'     => 'team',
    'type'   => 'repeater',
    'max'    => 10,
    'layout' => 'tabbed_horizontal', // omit = accordion; 'tabbed_horizontal'; 'tabbed_vertical'
    'fields' => [
        ['id' => 'name',  'type' => 'text'],
        ['id' => 'photo', 'type' => 'image'],
        ['id' => 'links', 'type' => 'repeater', 'fields' => [  // nested repeaters supported
            ['id' => 'url',   'type' => 'url'],
            ['id' => 'label', 'type' => 'text'],
        ]],
    ],
]
```

Repeater data is JSON; survives WordPress's `wp_unslash()` in `update_post_meta()`. Callers must `json_decode()`.

Rows can be reordered in every layout. In the accordion, drag a row by its ☰ handle. In the tabbed layouts (since v1.103.0), drag a tab, or focus it and press Alt + an arrow key; the rows are saved in tab order. Read-only repeaters can't be reordered.

### Gradient Text

A `gradient_text` field authors a heading as an ordered list of plain/highlighted segments, rather than the older convention of a plain `heading` field plus one always-trailing `highlight` field — that convention can't express a heading like "How can **we help**?" where the highlighted run isn't the last word. Each segment is `{text: string, highlighted: bool}`; the admin UI is a lightweight Alpine-only segment editor (add/remove/toggle), no drag-reorder — reach for a real `repeater` instead if row reordering matters for a given field.

```php
['id' => 'heading', 'label' => 'Heading', 'type' => 'gradient_text'],
```

Render with `Metabox::renderGradientText()`, passing the highlighted segments' class(es) — the actual gradient is a per-theme design decision this framework method has no business hard-coding:

```php
$segments = Metabox::get_gradient_text($post_id, 'heading');
echo Metabox::renderGradientText($segments, 'bg-clip-text text-transparent bg-gradient-to-r from-cyan-500 to-blue-500');
// How can <span class="bg-clip-text text-transparent bg-gradient-to-r from-cyan-500 to-blue-500">we help</span>?
```

`renderGradientText()` also accepts the raw JSON string directly (e.g. straight from `OptionsPage::get()`), so it works the same on either storage backend.

### HubSpot Form

A `hubspot_form` field stores a HubSpot embed's `{portal_id, form_id, region}` as a single JSON object — for a block offering a HubSpot embed with a fallback to the native [Forms](#forms) system when unconfigured:

```php
['id' => 'hubspot_form', 'label' => 'HubSpot Form', 'type' => 'hubspot_form'],
```

```php
use TAW\Core\Integrations\Hubspot;

$config = Metabox::get($post_id, 'hubspot_form');

if (Hubspot::isConfigured($config)) {
    echo Hubspot::render($config);
} else {
    // render the site's own Form block instead
}
```

`Hubspot::render()` prints HubSpot's own `forms/embed/v2.js` loader plus a scoped `hbspt.forms.create()` call targeting a freshly generated container id — safe to call more than once per page. `region` defaults to `na1` when blank. No `enable()` gate — unlike `icon`'s bundled Lucide set, there's no asset here to opt into; the field type is available as soon as it's used.

### Link (v1.59.0+)

A `link` field is a URL, its text and "open in a new tab", edited together and stored as one JSON value:

```php
['id' => 'hero_cta', 'label' => 'Button', 'type' => 'link', 'required' => true],   // Field::link('hero_cta') in the schema
```

```php
echo Taw::post()->field('hero_cta');                          // <a href="…" target="_blank" rel="noopener">Text</a>, escaped
$cta = Taw::post()->field('hero_cta')->link();                // ->url(), ->label() (the URL when empty), ->newTab(), ->exists()
echo $cta->html(['class' => 'btn']);
```

- **Stored:** `{"url": "…", "label": "…", "new_tab": true|false}`; nothing (`''`) without a URL. The URL is
  `esc_url_raw()`'d, so relative paths (`/contact`) work and `javascript:` is dropped. `required` means a URL.
- **Everywhere:** metabox and options page (including repeater rows and groups), term and user screens, the data
  panel, REST (raw meta plus the decoded `taw_<id>` object), content snapshots and `fields:get`/`fields:set`.
  The visual editor lists it without an inline editor, like `hubspot_form`.

### JSON (v1.99.0+)

```php
['id' => 'request', 'type' => 'json', 'label' => 'Request', 'rows' => 16,
 'validate' => static fn (mixed $data, string $text) => isset($data['hero']) ?: 'The request needs a hero.']
```

- **Editor:** a monospace textarea (`rows`, default 12) with a **Format** button (pretty-print). While you type, a parse error shows with its line and column. Stored JSON shows pretty-printed; text with line breaks shows as typed.
- **Storage:** compact JSON (`{"hero":{}}`), decoded and re-encoded with objects as objects, so `{}` stays `{}` and `[]` stays `[]`. Never a text sanitizer.
- **Validation, in order:** `required` (empty fails), the JSON parse check ("Request: invalid JSON (Syntax error)."), then your `validate`, called only once the JSON parses, with the decoded value as PHP arrays and, if it takes a second parameter, the submitted text (decode that yourself, `json_decode($text)`, to tell `{}` from `[]`, e.g. for a JSON Schema validator). An empty json field isn't checked. Built-in callables (`'is_array'`) get one argument.
- **Invalid input never replaces the stored value:** a json field defaults to `'on_invalid' => 'keep'`. The stored JSON stays live; on the next load of the edit screen the field shows the rejected text with "Not saved: <the error>. The saved value is unchanged; this is what you entered." (that user, for an hour, or until the field saves fine). In the block editor nothing reloads after a save: the text stays in the field, and the note and the error notice show on the next reload. Metaboxes (posts, terms, users) and options pages. `'on_invalid' => 'store'` opts out (invalid JSON then stores `''`).
- **Reading:** `getMeta()` / `Metabox::get()` return the stored JSON text, so `json_decode($this->getMeta($id, 'request'))` keeps objects as objects. `Taw::post()->field('request')->value()` decodes to PHP arrays (`{}` reads as `[]`); printing the value prints nothing.
- **Elsewhere:** content export/import and REST carry the JSON text as a string (`meta._taw_request`), so `{}` survives. A REST write must send valid JSON: that path can't keep the old value, and invalid text stores `''`. `taw fields:get` prints the decoded value; `taw fields:set` refuses text that doesn't parse. Not in the block editor's data panel yet (the fieldset stays a metabox), not bindable, and off in the visual editor unless the field sets `'editor' => true`. Inside a repeater row there's no server validation (rows aren't validated): invalid JSON in a row stores `''`, so rely on the editor's error.

### Reading Values

```php
$value = Metabox::get($post_id, 'field_id');
$rows  = json_decode(Metabox::get($post_id, 'team'), true); // repeater
```

### Typed reads: `Taw::post()` (v1.57.0+)

`TAW\Taw` reads fields as typed values, escaped when echoed ([ADR-0009](docs/adr/0009-typed-value-api.md)):

```php
use TAW\Taw;

$book = Taw::post();                                  // the current post; or Taw::post(42), Taw::post($wpPost)
echo $book->field('book_subtitle');                    // esc_html'd
echo $book->field('book_subtitle')->or('Untitled');    // a default when empty
echo $book->field('book_cover')->image()->html('large', ['class' => 'cover']);
$book->field('book_cover')->image()->url('medium');   // ->alt(), ->width(), ->height(), ->exists()
foreach ($book->field('book_awards')->rows() as $row) { // typed by the repeater's sub-fields
    echo $row->field('name');
    echo $row->field('logo')->image();
}
$book->field('book_featured')->bool();                // ->int(), ->float(), ->text() (unescaped)
$book->field('book_related')->posts();                // list<PostRef>: ->title(), ->url(), ->post(), ->fields()
$book->field('book_address')->field('city');          // group sub-field
$book->field('book_gallery')->images();               // files
$book->field('book_awards')->value();                 // decoded exactly like REST taw_<id> / content export
$book->field('book_awards')->raw();                   // the stored value, like Metabox::get()
```

In a `MetaBlock`: `$this->fields($postId)` (safe with `false` on a 404).

Terms, users and options (v1.58.0+) read the same way:

```php
Taw::term($termId)->field('genre_tagline');           // or Taw::term() on a category/tag/taxonomy archive
Taw::user($userId)->field('author_links')->rows();
echo Taw::option('company_phone');                    // whichever options page registers it (`_taw_` first)
Taw::option('_taw_company_phone');                    // or by option name
Taw::options('site')->field('social')->field('x');    // one page's fields; a group's sub-field
```

- **`field()`** takes a bare id, a qualified id (`book_details.book_subtitle`) or a meta key, resolved per post type
  through the qualified registry. A field no metabox registers is still read from `_taw_<id>`, untyped.
- **`echo`** by type: `esc_html()` for plain values; `esc_url()` for `url`; `wp_kses_post()` for `wysiwyg` (no
  paragraphs; `->paragraphs()` adds `wpautop()`); the `<img>` for `image`; the escaped title for a single
  `post_select`; nothing for checkbox, files, repeater, group, gradient_text and hubspot_form.
- **Never throws:** a missing post, unknown field or empty value gives `''`, `false`, `0`, `[]` or an empty object
  (`->exists()` false). An accessor that doesn't fit a known type (e.g. `->rows()` on text) converts best-effort
  and raises `_doing_it_wrong()` under `WP_DEBUG`.
- The static helpers (`Metabox::get()`, `get_image_url()`, …) and `getMeta()` are unchanged; `Taw::post()` is
  the recommended way for new code.

### Block Bindings: `taw/field` (v1.60.0+)

Core blocks can show TAW fields through WordPress's Block Bindings API (ADR-0010). The source is
`taw/field`, registered for every TAW theme by `Boot::data()`:

```html
<!-- wp:heading {"metadata":{"bindings":{"content":{"source":"taw/field","args":{"field":"book_subtitle"}}}}} -->
<h2 class="wp-block-heading">Subtitle</h2>
<!-- /wp:heading -->
```

- **`args`:**
  - `field`: an id, qualified id or meta key;
  - `from`: `post` (default), `option`, `term` or `user`;
  - `sub`: a group's sub-field;
  - `size`: an image size (default `full`).
- **Where the object comes from:**
  - `post`: the block's `postId` context, so each Query Loop item shows its own post;
  - `term`: the queried term;
  - `user`: the post's author, or the queried author on author archives;
  - `option`: site-wide.
- **What each attribute gets depends on the field type:**
  - text fields bind escaped into paragraph, heading, list-item and button text;
  - `wysiwyg` gives safe HTML (no added `<p>`), and `textarea` keeps its line breaks;
  - `image` gives core/image its `id`, `url` (at `size`), `alt`, `title` and `caption`;
  - `link` gives a button its `url`, `text` and "new tab" `linkTarget`/`rel`, and `url` gives a URL;
  - a single `post_select` gives its title, its permalink, or its featured image on core/image;
  - `datepicker` gives post-date's `datetime`.
- **What doesn't bind:** checkbox, files, repeater, group (use `sub`), gradient_text and hubspot_form. An empty or unbindable field keeps the block's saved content.
- **Privacy:**
  - only registered fields bind, never arbitrary meta;
  - a private post needs `read_post`, and a password-protected post gives nothing (as core's `core/post-meta`);
  - user fields bind only with `'bindings' => true`;
  - any other field can opt out with `'bindings' => false` (`Field::…->bindings(false)`, JSON `"bindings": false`).
- The values come from the typed API (`Taw::post()` and friends), so a bound block renders a field the same way a template does.
- **In the editor (v1.61.0+):**
  - **The quick way:** a selected paragraph, heading, list item, button, image or post-date gets a **TAW field** button (a database icon) in its toolbar. Its dropdown lists the fields that fit the block, checks the connected one, and offers **Disconnect TAW field**. The block's Options menu (⋮) has the same as **Connect to TAW field…**. It lists only the fields that fit that block and binds every attribute the field fills in one click:
    - a paragraph, heading or list item gets its text;
    - a button gets its URL, text and new-tab setting from a link field;
    - an image gets its ID, URL and alt.

    **Disconnect TAW field** removes the TAW bindings; other sources' bindings stay.
  - **Per attribute:** select a block, and the sidebar's **Attributes** panel lists TAW fields (Post / Options / Term / Author) that fit each attribute; images also get an "(image ID)" entry for core/image's `id`.
  - Bound blocks preview the real value in the canvas. The preview comes from `POST /wp-json/taw/v1/bindings/preview` (editors only, and only for posts they can edit), which runs the same resolver as the front end.
  - Templates with no post preview the most recent post of their type.
  - Bound blocks are read-only: edit the value in the metabox or data panel, and the preview refreshes after saving.
- **In locked-down post types (v1.62.0+):** an editing policy's `allowBound` lets clients add some blocks
  only bound to a field; see "Editing policies".

### Dynamic tags: live values inside text (v1.63.0+)

Where a binding replaces a block's whole text, a dynamic tag puts a value *inside* it (ADR-0011):
"Published on **September 26, 2026** by **Jane Doe**". Each tag is an inline element in the content:

```html
<p>Published on <span class="taw-tag" data-taw-tag='{"tag":"post.date","format":"F j, Y"}'>September 26, 2026</span></p>
```

- **`data-taw-tag`** is JSON: a property `{"tag": "…"}` or a field with the `taw/field` args
  (`field`, `from`, `sub`), plus optional `format` (dates, default: the site's date format) and `fallback`.
- **Properties:** `post.id`, `post.title`, `post.date`, `post.modified`, `post.url`, `post.excerpt`,
  `post.author`, `post.type`, `site.name`, `site.tagline`, `site.url`, `site.year`.
- **On render** (a `render_block` filter that skips HTML without `data-taw-tag`) each tag's text is replaced
  by the live value as escaped text, else its `fallback`, else nothing; the span keeps its class and loses
  `data-taw-tag`. The stored text is only what shows if taw/core is absent.
- **Fields** resolve exactly as bindings do (privacy, `bindings: false`, `from`), shaped as one line of
  text: dates formatted, rich text stripped, images and links as their URL, a post select as its title.
  Post properties follow core: a private post needs `read_post`; a password-protected post shows only its
  ID, title, URL, date and type.
- Blocks with rich text get `postId`/`postType` context, so a tag in a Query Loop item reads that item.

#### Expressions (v1.64.0+)

An expression mixes text and values in one string (ADR-0012):

```text
Published on @post.date.format('F j, Y') by @post.author · @option.company_phone.default('—')
```

- **Names:**
  - `@book_date`: a field of the post;
  - `@post.<property|field>`;
  - `@site.name|tagline|url|year`;
  - `@option.<field>`, `@term.<field>`, `@author.<field>` (author fields need `'bindings' => true`);
  - `@viewer.logged_in` (`1` or empty), `@viewer.role` (role slugs, `editor, author`), `@date.today`,
    `@date.now` (v1.66.0+; the viewer ones vary per visitor, so a page cache must vary by login).
- **Functions** (chained, always with parentheses):
  - `format('…')`: dates, PHP `date()` syntax;
  - `upper()`, `lower()`;
  - `default('…')`: when empty;
  - `truncate(n)`: characters, adds `…`.
- **Plain text:** `@` inside a word (e-mail addresses) and a `.` not followed by `name(` stay text; `@@` is a
  literal `@`. Limits: 1,000 characters, 50 tokens and 10 nested parentheses (v1.70.0+; 500 and 20 before).
- **Formulas and calls (v1.70.0+, ADR-0015):** `@( … )` is a formula and `@fn( … )` calls a known function:

  ```text
  Item @(@loop.index + 1) of @loop.count · @if(@stock > 0, 'In stock', 'Sold out') · @(@price * 1.16)
  ```

  Inside them: values (`@…`), numbers, `'text'`, `true`/`false`, `+ - * / %`, `== != < <= > >=`, `and`,
  `or`, `not`, parentheses and calls (`@fn(…)` or `fn(…)`; methods `x.fn(…)` too). Values are typed: text
  that reads as a number is a number. An empty value in arithmetic gives an empty result; division by zero
  or text in arithmetic empties the token and reports `division_by_zero`/`not_a_number` (the Expression tab
  shows them). An unknown name before `(` stays v1 text: `@book_year(1965)` is the field, then `(1965)`.
  Logic functions: `if(test, then, else?)`, `coalesce(a, b, …)`, `empty(x)`. Conditions' `value` and the
  loop's `order.by` take formulas too (`@(@book_year + 1)`).
- **Functions (v1.71.0+)**, each callable as `@fn(x, …)` or `@x.fn(…)`:

  | Group | Functions |
  |---|---|
  | Text | `upper`, `lower`, `capitalize`, `default(x, 'text')`, `truncate(x, n)`, `words(x, n)`, `word_count`, `replace(x, find, with)`, `strip` (HTML), `slug`, `urlencode`, `trim`, `plural(n, 'award', 'awards')` → "3 awards", `concat(a, b, …)` |
  | Numbers | `round(x, digits?)`, `floor`, `ceil`, `abs`, `min(…)`, `max(…)`, `number(x, digits?)` (site locale), `currency(x, 'MXN')` → "$1,234.50" (default code: filter `taw_expression_currency`, `USD`), `percent(x, digits?)` (0.25 → "25%") |
  | Dates | `format(d, 'F j, Y')`, `ago(d)` ("3 days ago" / "in 2 weeks"), `until(d)` ("2 weeks", empty once past), `days_between(a, b)`, `add_days(d, n)` (→ `Y-m-d`), `year`, `month` (name), `day`, `weekday` (name). A 4-digit number is a year (`@ago(@book_year)`). |
  | Lists | `terms('genre')` (the post's terms), `column(rows, 'name')`, `count`, `join(list, sep?)`, `first`, `last`, `sort`, `reverse`, `contains(list, x)`, `sum`, `avg` |

  A list parameter reads a field as its values: a repeater's rows, a post select's (readable) post titles, a
  files field's URLs; other text splits at commas. A date parameter reads a field as `Y-m-d H:i:s`, whatever
  its display format. New errors: `not_a_date`.
- **Your own functions (v1.71.0+):**

  ```php
  add_filter('taw_expression_functions', function (array $functions): array {
      $functions['with_tax'] = [
          'args'        => ['number'],   // any, text, number, int, list, date
          'callback'    => fn (float $price): float => $price * 1.16,
          'label'       => __('Price with tax', 'my-theme'),
          'description' => __('Adds 16% VAT.', 'my-theme'),
      ];
      return $functions;
  });
  ```

  **In the editor (v1.73.0+):** the Expression tab's **ƒ Functions** picker lists every function by group
  (site functions under "This site"), `@` suggestions include functions, and a misspelled function gets
  "Did you mean `@round(…)`?". A 4-digit year given to `ago()` counts calendar years ("32 years ago").

  `@with_tax(@price).currency('MXN')` then works in chips, bindings, conditions and loops, and the editor's
  parser knows it (`window.tawBindings.functions`). Optional keys: `required` (default: every arg),
  `variadic`. Built-in names can't be replaced. Callbacks run only on the server (the editor previews through
  the preview route); one that throws gives an empty value and logs `expression.function_failed`.
- **Where:**
  - an inline chip: `data-taw-tag='{"expr": "…"}'`;
  - a whole text attribute: a `taw/field` binding with `args: {"expr": "…"}` on paragraph, heading or
    list-item content, button text, or image alt/caption. It's escaped for rich text and plain for HTML
    attributes;
  - **a link or an image (v1.72.0+, ADR-0015):** a button's (or navigation link's) `url` takes the result
    through `esc_url_raw()` (`/?s=@urlencode(@post.title)`, `mailto:…`); an unsafe or empty result keeps
    the saved link. An image `id` takes an attachment ID or an image URL from the media library. With
    `args: {"expr": "@coalesce(@book_cover, 49)", "as": "image"}` on `id`, `url` and `alt`, each attribute
    gets that image's part (URL in `size`, the image's own alt); an image attached to a post the visitor
    can't read is left out. In the popup: **Block text** mode → **Use it for** Button text / Link, or
    Image / Alt text. The loop's **Order by** has **Custom expression…** (`@(0 - @row.year)`).
- **Evaluation:** a small parser (`Bindings\Expression\Parser`, formulas in `Formula`) plus the same
  resolvers as tags and bindings, on typed values (`Value`); functions live in `Functions` (signatures shared
  with the editor's parser). Nothing is executed, and an unknown name or function renders empty unless
  `default()` is used.

#### Conditions (v1.66.0+)

Show a chip, a block's bound text, or a **whole block** only when rules hold (ADR-0013):

```json
{"match": "all", "rules": [
  {"value": "@book_year", "op": "not_empty"},
  {"value": "@post.date", "op": "after", "to": "-30 days"},
  {"match": "any", "rules": [
    {"value": "@genre", "op": "in", "to": ["fiction", "poetry"]},
    {"value": "@viewer.logged_in", "op": "is_true"}
  ]}
]}
```

- **`value`** is one expression token, functions included (`@post.date.format('Y')`); same names and
  privacy as expressions (an unreadable value is empty). **`to`** is text, a number, a list, a pair, or
  another value (`"@first_year"`; `"@@x"` is the text `@x`).
- **Operators:**
  - presence: `empty`, `not_empty`;
  - text (case-insensitive, trimmed): `equals`, `not_equals`, `contains`, `not_contains`, `starts_with`,
    `ends_with`;
  - lists: `in`, `not_in` (a list or `"a, b"`), `has`, `has_not` (a multi-value field includes an item);
  - numbers: `gt`, `gte`, `lt`, `lte`, `between` (`[min, max]`);
  - dates: `before`, `after`, `on`, `between_dates`. `to` is a date (`2025-01-01`), `now`, `today`,
    `tomorrow`, `yesterday`, or relative (`-30 days`, `+1 week`), in the site's time zone. Date fields and
    `@post.date` are compared as dates unless the token has its own `format()`;
  - yes/no: `is_true`, `is_false` (`0`, `false`, `no`, `off` and empty are false).
- **Groups:** `match` is `all` (default) or `any`; one nested level; at most 20 rules. An invalid condition
  (unknown operator, bad value) hides. No regular expressions.
- **Where:**
  - a chip: `data-taw-tag='{"tag": "post.title", "if": {…}, "else": "Untitled"}'` (hidden: `else`, or
    nothing);
  - block text: `args: {"field": "book_subtitle", "if": {…}, "else": "…"}` (hidden: `else` for text
    attributes, else empty);
  - a whole block: `"metadata": {"tawShowIf": {…}}` on any block; hidden blocks render nothing, and each
    Query Loop item decides for itself (`Bindings\BlockVisibility`, `render_block` at priority 9).
- **Display, not access control:** hidden content is still in the post content.
- Pure `Bindings\Condition\{Condition,Evaluator}`; `Bindings\Conditions::check()` runs one against a post.
  The preview endpoint takes `"kind": "condition"` → `{shown, errors}`. `tests/fixtures/conditions.json` is
  the spec.

#### Dynamic block settings (v1.74.0+)

Any block can take its **classes**, **colors** and **HTML attributes** from expressions (ADR-0016), stored in
its metadata:

```json
"metadata": {"tawSettings": {
  "classes": "@if(@book_buy_link != '', 'is-in-print', 'is-out-of-print')",
  "background": "@if(@contains(@terms('genre'), 'Science fiction'), 'accent', 'contrast')",
  "attributes": {"id": "@slug(@post.title)", "data-year": "@book_year"}
}}
```

- **Keys:** `classes`, `color` (text), `background`, `border` (border color) and `attributes` (at most 10).
- **Allowed attributes:** `id` (the anchor), `title`, `aria-label`, `aria-description` and `data-*`. Any
  other name (`onclick`, `style`, `href`…) is refused.
- **Each value is cleaned:**
  - classes are split at spaces and each is cleaned like `sanitize_html_class()`;
  - a color is a palette slug (`accent` → `var(--wp--preset--color--accent)`) or a CSS color: hex, numeric
    `rgb()`/`hsl()`, or a named color. `var()`, `url()`, `;` and the like are dropped;
  - when the site's editing policy turns custom colors off (`color.custom` false: `guided` and up), only
    palette slugs apply.
- **Errors never render.** An invalid or failed value is skipped, and an empty one changes nothing.
- **How it's written:** `Bindings\BlockSettings` (`render_block`, priority 11) evaluates each setting in the
  block's own context, so every TAW Loop or Query Loop item gets its own values. It writes only the block's
  outer tag with `WP_HTML_Tag_Processor`, adding to its classes and style, and adds core's `has-text-color` /
  `has-background` / `has-border-color` classes. A Button's colors go on its link, as core puts them.
- **The rules live in one place:** pure `Bindings\Settings\Normalizer`; `tests/fixtures/block-settings.json`
  is the spec (the editor's `settings.ts` passes it too). The preview endpoint takes `"kind": "setting"` with
  `{expr, setting}` → `{value, dropped, errors}`.
- **In the editor (v1.75.0+):** every block's sidebar has **TAW dynamic settings**, below **TAW visibility**.
  - It has one row per setting, each with its answer for the edited post: the classes, a color swatch, the
    attribute value, or why it's ignored.
  - **Add an attribute** adds an anchor, title, ARIA label or description, or a `data-…` name.
  - The canvas previews the classes and colors.

#### In the editor: the TAW data popup (v1.65.0+)

Select a text block (or an image, button or post date) and click the **TAW data** button (a database
icon) in its toolbar:

- **Insert as:** **Inline** (a chip at the cursor; the default when the cursor is in text) or **Block text**
  (a `taw/field` binding; images and links bind their ID/URL/alt or URL/text as before).
- **Fields tab:** every value, grouped by fieldset (metabox or options page title), then Post and Site,
  searchable, with its live value. One click inserts or binds it.
- **Expression tab:** write an expression. Typing `@` suggests values and `.` suggests functions; helper
  chips add them too. It has a live preview and flags errors (bad syntax, unknown names). It opens with the
  block's own expression, or the last one used in that block.
- **Chips** are atomic, like core footnotes: arrows skip them, and Backspace/Delete removes the whole chip.
  Click one to edit its expression, **Refresh** its stored text, or **Remove** it. A chip's text in the
  editor is the value when it was inserted or refreshed; the front end is always live.
- The footer shows what the block is bound to, with **Disconnect**. The canvas `@` stays WordPress's user
  mentions.
- **The dialog (v1.73.2+):** it opens in the middle of the screen. Close it with **×**, Escape or a click outside.
- **Use it for (v1.72.0+, v1.75.0+):** in **Block text** mode, choose what an expression fills:
  - Button: text, link, **Open in new tab** (a true result opens a new tab) and **Link rel** (rel words only);
  - Image: the image, alt text, **Caption** and **Title**;
  - Navigation link: **Link**;
  - Post date: **Date** (ISO 8601; a result that isn't a date keeps the block's own).
- A group's sub-field is named `@{group}_{sub}` (e.g. `@address_city`).
- **Conditions (v1.67.0+):**
  - the **Expression** tab and a chip's editor have **Show only when…**: the rule builder (value · comparison ·
    what to compare with; All/Any; **Add group**) and **Otherwise show**. It answers live: "Shown / Hidden for
    this post";
  - the **Visibility** tab puts a condition on the whole block. The same editor is in every block's sidebar
    as **TAW visibility**, including blocks without the toolbar button;
  - in the canvas, a conditional block has a dashed outline and a label ("Conditional · hidden for this
    post", dimmed when hidden), and a conditional chip a dashed border. The chip's text stays its value.

### TAW Loop: repeat a design for each item (v1.68.0+)

Four dynamic blocks (ADR-0014), rendered on the server; registered by `Boot::data()`, so both themes have them:

```html
<!-- wp:taw/loop {"loopId":1,"source":{"type":"repeater","field":"book_awards"},"order":{"by":"@row.year","as":"number"}} -->
<div class="wp-block-taw-loop">
  <!-- wp:heading --><h2>Awards</h2><!-- /wp:heading -->
  <!-- wp:taw/loop-item --><!-- wp:paragraph --><p><span class="taw-tag" data-taw-tag='{"expr":"@row.name (@row.year)"}'></span></p><!-- /wp:paragraph --><!-- /wp:taw/loop-item -->
  <!-- wp:taw/loop-empty --><!-- wp:paragraph --><p>No awards yet</p><!-- /wp:paragraph --><!-- /wp:taw/loop-empty -->
  <!-- wp:taw/loop-pagination /-->
</div>
<!-- /wp:taw/loop -->
```

- **`taw/loop-item`** is repeated for each item; **`taw/loop-empty`** shows when there are none;
  **`taw/loop-pagination`** links the pages; any other inner block renders once. A loop with no items
  and no `taw/loop-empty` renders nothing at all (v1.69.1+), so a heading inside it never stands alone.
- **Sources** (`source.type`):
  - `repeater`: a repeater's rows (`field`; `from`: `post` (default), `option`, `term`, `user`, or `row`
    for the enclosing item's own repeater);
  - `related`: a post_select field's posts (unreadable ones are left out);
  - `images`: a files (or image) field's images;
  - `terms`: a taxonomy's terms, of the post (`scope: "post"`, default) or all (`"all"`, with
    `orderBy`/`order`/`hideEmpty`/`parent`);
  - `query`: published posts: `postType` (public types), `terms` (`{"genre": [3]}` or `{"genre": "current"}`),
    `author` (an ID or `"current"`), `search`, `include`, `exclude`, `excludeCurrent`, `sticky`
    (`only`/`exclude`), `orderBy` (`date`, `modified`, `title`, `menu_order`, `rand`, `comment_count`, `ID`),
    `order`.
- **Item values** (chips, expressions, bindings `args: {"row": "…"}`, conditions):
  - `@row.<sub-field>` for repeater rows;
  - a post item is the post: `@post.*`, its fields, and `@row.<same>`; core post blocks (Post Title…) work
    per item (the loop sets the global post, as core's Post Template does);
  - terms: `@row.id|name|slug|url|description|count|taxonomy` and the term's TAW fields;
  - images: `@row.id|url|alt|caption|title|description|width|height`; `{"row": "image"}` binds an image
    block's URL, ID and alt;
  - `@loop.index|count|first|last|even|odd` (booleans are `1` or empty).
- **Options:** `order` (`{"by": "@row.year", "dir": "desc", "as": "number"|"date"|"text"}`, or `"random"`,
  or just `dir` to reverse the source's order), `limit`, `offset`, `filter` (a condition per item, ADR-0013),
  `perPage` (pages in `?taw-loop-<loopId>=N`), `layout` (`{"type": "list"|"grid", "columns": 1–6, "gap":
  "1rem"}`), `ordered` (an `<ol>`).
- **Limits:** 200 items per loop, 3 levels of nesting. Queries never ask for more than that.
- **Context:** every block type gets `taw/loopItem`, `postId` and `postType` in `uses_context`
  (`register_block_type_args`), so chips and conditions on any block inside an item read it (this also fixes
  whole-block conditions on non-text blocks inside core Query Loops). `BindingContext` carries the item.
- Classes: `Loop\Loop` (blocks, `items()`, `renderPreview()`), `Loop\Sources`, `Loop\Item`, `Loop\RowValues`,
  `Loop\EditorData`.

#### In the editor (v1.69.0+)

- **Insert "TAW Loop"**: a setup asks what to loop over (repeater rows, related posts, posts, terms, images),
  then the field, taxonomy or post type, then a starting design (**List**, **Cards**, **Start blank**). Only
  fields that exist here are offered; inside a repeater item, "This row: …" offers its nested repeaters.
- **The first item is the one you edit**; the others are the server's rendering of the same design for each
  item, refreshed as you edit (`POST taw/v1/loop/render`, at most 12). Post items give the editable item their
  `postId` context, so Post Title and friends show the first item.
- **Sidebar:** Source (for posts also: same terms as this post, leave out this post, same author, search,
  sticky, query order), Items (order by any item value, direction, compare as, show at most, skip, items per
  page + **Add page links**), Filter (the condition builder, per item), Layout (list or grid, columns, space,
  numbered list). The toolbar switches the source.
- **The TAW data popup** inside an item lists **Row** and **Loop** values first (with the first item's values),
  in the Fields tab, the Expression suggestions and the condition builders. Previews inside loops send the
  enclosing loops (`loops`), and the server reads each one's first item.
- The starting designs bind with expressions (`{"expr": "@row.name (@row.count)"}`), so the editable item
  previews live values.

### Term fields (v1.53.0+)

A fieldset can target a taxonomy's terms with `term:<taxonomy>` in its screens (JSON/PHP `on`), alone or mixed
with post types ([ADR-0008](docs/adr/0008-qualified-registry-and-storage-contexts.md)):

```php
Schema::fieldset('genre_details')->on('term:genre')->fields([...]);      // or 'screens' => ['book', 'term:genre']
```

- **Where:** the taxonomy's Add and Edit screens (`{taxonomy}_add_form_fields` / `_edit_form_fields`), saved
  on `created_{taxonomy}` / `edited_{taxonomy}` with the same nonce, validation, conditions, read-only rules and
  sanitizing as a post, gated on `edit_term`. It's the same engine: every field type works. Values are term
  meta with the fieldset's prefix. Validation messages show on the Edit screen.
- **Add screen (AJAX):** an empty required field blocks the submit, repeaters and rich text are serialized
  before WordPress posts the form, and after a successful add the screen reloads with WordPress's "added"
  notice so no value carries over to the next term.
- **Read:** `Metabox::get_term($termId, 'genre_tagline')`, or `Metabox::term($termId)` for typed reads
  shaped like the post helpers: `->bool()`, `->repeater()`, `->imageUrl()`, `->color()`, `->posts()`,
  `->gradientText()`.
- **REST:** `register_term_meta()` per taxonomy (edit: `edit_term`); repeater/files/post_select also get the
  decoded `taw_<id>` field on the term (on `post_tag` its REST object type is `tag`).
- **Content snapshots:** term records of a taxonomy with term fieldsets gain `fields` (decoded, keyed like post
  fields); taxonomies without them keep their row shape.
- The data panel stays post-only (it's a block-editor feature).

### User fields (v1.54.0+)

`user` in a fieldset's screens (JSON/PHP `on`) targets the user screens, alone or mixed with other targets:

```php
Schema::fieldset('author_details')->on('user')->fields([...]);          // or 'screens' => ['user']
```

- **Where:** Profile, Edit User and Add New User, saved on `personal_options_update` / `edit_user_profile_update`
  / `user_register` with the same nonce, validation, conditions and sanitizing as a post, gated on `edit_user`.
  Validation messages show on the screen you land on (Profile, Edit User, or the Users list after adding).
  Values are user meta with the fieldset's prefix. `user` is never a page slug.
- **Read:** `Metabox::get_user($userId, 'author_twitter')`, or `Metabox::user($userId)->repeater('author_links')`
  etc. (same typed readers as terms).
- **REST:** `register_meta('user', …)` plus `taw_<id>` for structured types, **in the `edit` context only** (users
  who can edit that user). `/wp/v2/users/<id>` is public for authors, and user fields never appear there.
- **Content snapshots:** with `--with-users`, user records gain `fields` (only when a fieldset targets users).

### Readonly Fields

Set `'readonly' => true` on any field whose value is authoritatively written by something other than the wp-admin form — an external sync pipeline, a computed value, etc. — so the metabox stops implying it's editable there:

```php
['id' => 'case_client', 'label' => 'Client', 'type' => 'text', 'readonly' => true],
```

Renders as plain, non-interactive text (no `<input>`) instead of an editable control, with a small lock icon next to the label (`title` tooltip: "Managed externally — read-only") so the intent is visible at a glance, not just on close inspection. This is enforced on both ends:

- **Render:** no form control is printed, so there's nothing for devtools to re-enable and submit.
- **Save:** `readonly` fields are skipped entirely in `save()` — a forged `$_POST` key is ignored regardless of what the rendered markup looked like.

`readonly` composes with the other field types rather than being one itself:

- On a `group` field, it propagates to every sub-field.
- On a `repeater` field, it disables Add/Remove/reorder for the whole row list (not just the sub-field values) and propagates `readonly` to every sub-field — a synced list whose *membership* can still be edited would be just as misleading as an editable input. A `readonly` sub-field inside an otherwise-editable repeater is also supported and enforced per-row.

Not currently enforced by `TAW\Core\Rest\VisualEditorEndpoint` or the `fields:set`/`seo:inject` CLI commands — those are separate write paths (see [CLI](#cli)) and don't consult this flag yet.

### Conditional Fields

```php
['id' => 'show_cta', 'type' => 'checkbox'],
[
    'id'         => 'cta_text',
    'type'       => 'text',
    'conditions' => [
        ['field' => 'show_cta', 'operator' => '==', 'value' => '1'],
    ],
],
```

### Locking Metabox Order

By default WordPress lets any user drag-and-drop reorder metaboxes, saved per-user — so the same screen can look different for every editor. `MetaboxOrder` forces a fixed order and disables dragging.

Explicit order:

```php
use TAW\Core\Metabox\MetaboxOrder;

MetaboxOrder::lock('page', ['hero_settings', 'video_settings', 'faq_settings']);
```

Or derive the order automatically per-post from the page template's `BlockRegistry::render()` call sequence — call once in `functions.php`:

```php
MetaboxOrder::lockFromTemplate(); // screen defaults to 'page'
```

For a template like:

```php
BlockRegistry::render('hero_standard');
BlockRegistry::render('post_grid--videos');
BlockRegistry::render('post_grid--guias');
BlockRegistry::render('post_grid--galerias');
BlockRegistry::render('post_grid--noticias');
```

the edit screen for any page assigned that template will always show those blocks' metaboxes in that exact order, and dragging is disabled. This works via a static scan of the template file (it's never executed in wp-admin). Boxes not tied to a block on the page (e.g. core WordPress boxes) keep their relative position and render after the ordered ones.

Template resolution mirrors WordPress's own hierarchy, not just the raw Page Attributes selection. Candidates are tried highest-priority first:

- An explicitly-selected page template (`_wp_page_template`, the Page Attributes dropdown) — as above.
- `front-page.php` for the site's static front page (Settings → Reading) — no `Template Name:` header or Page Attributes selection required, since `front-page.php` renders whenever `is_front_page()` is true regardless of what's picked in that dropdown.
- `home.php` for the posts page (Settings → Reading → "Posts page") — same filename convention, no meta written.
- `page-{slug}.php` for a page whose slug is `{slug}` — WordPress applies it automatically via the template hierarchy, again with no meta written.
- For any other post type (v1.97.1), then the single hierarchy: `single-{type}-{slug}.php`, `single-{type}.php`, `single.php`. Call `MetaboxOrder::lockFromTemplate('role-page')` for each custom post type whose single template renders blocks (`bootstrapFullSite()` only locks `page`).
- Posts matching none of these are left unordered.

The page candidates are shared with the `screens` template matching in `Metabox` (`Metabox::templateCandidatesForPost()`), so they can't drift apart; only the order lookup adds the single templates (`MetaboxOrder::orderCandidates()`).

### Data panel: fields in a block-editor sidebar (v1.51.0+)

In the block editor, a fieldset can show in a **"TAW Data" sidebar** instead of as a metabox under the canvas: one place for a post's data, opened and closed (and pinned) from its own icon in the editor header, with an entry in the ⋮ menu. It's **off by default**: nothing changes until you switch it on (ADR-0007).

Switch it on per fieldset, for the whole site, or per install. The first one set wins:

```php
Schema::fieldset('book_details')->on('book')->ui('panel');   // this fieldset (or new Metabox(['ui' => 'panel', …]))
Schema::settings()->fieldsetUi('panel');                      // site default (JSON: {"kind": "settings", "key": "site", "fieldsetUi": "panel"})
define('TAW_DATA_UI', 'panel');                               // wp-config.php: replaces only the site default
```

Values are `panel` or `metabox`; unset means `metabox`. So `->ui('metabox')` keeps one fieldset as a metabox on a panel site.

- **One place, never both.** A `panel` fieldset gets no metabox in the block editor (a metabox would post stale values after the panel's save). The classic editor and nav-menu metaboxes are unchanged, and when every fieldset on a screen is in the panel, WordPress's iframed editor canvas comes back.
- **Every field type**, with the metabox's rules: conditions (live), tabs, `group`, `repeater` (add, remove, reorder, collapse, `min`/`max`, nested repeaters), read-only, and the theme's color palette. A fieldset with a type the panel can't show (an unknown custom type, or a `group` inside a `repeater`) stays a metabox as a whole.
- **`wysiwyg`** opens a small block editor in a modal (paragraphs, headings, lists, quotes, images, buttons, separators, tables; `teeny` fields get text blocks only; `'blocks' => [...]` sets the list, `media_buttons => false` drops images). It loads existing HTML the way "Convert to blocks" does and saves in `wp_editor()`'s own format, so templates render values exactly as before. Opening it never changes anything.
- **Saving** happens with the post (Save, autosave, the unsaved-changes warning) through the REST fields taw/core already registers, so values are stored exactly as the metabox stores them.
- **The server checks REST saves too:** `required` and `validate` callbacks run for panel fieldsets (a refused save names the fields, and the panel marks them); read-only fields can't be changed; values of fields hidden by their conditions are cleared, as `Metabox::save()` does. Autosaves are never refused.
- **In the editor:** while a required field is empty, saving is locked and a notice names the field, with a button that opens the panel.

The panel is a prebuilt React bundle in `assets/data-panel/` (Composer installs need no Node). To work on it: `cd resources/data-panel && npm ci && npm run dev` (Vite on port 5175; WordPress switches to it through `assets/data-panel/hot`), and `npm run check` before committing — CI fails if the committed build doesn't match the source.

---

## Schema — post types, taxonomies, fieldsets, options pages

Define your data model in one place and let taw/core register it ([ADR-0004](docs/adr/0004-schema-registry-php-and-json.md)).
Works with both entry points (`Theme::boot()` and `Boot::data()`). Define in PHP, in JSON files, or both.

```php
use TAW\Core\Schema\{Field, Registry, Schema};

add_action('taw_schema_register', function (Registry $schema): void {
    $schema->add(Schema::postType('book')->labels('Book', 'Books')->args(['menu_icon' => 'dashicons-book']));
    $schema->add(Schema::taxonomy('genre')->for('book')->labels('Genre', 'Genres'));
    $schema->add(
        Schema::fieldset('book_details')->title('Book details')->on('book')->fields([
            Field::text('subtitle')->label('Subtitle'),
            Field::image('cover')->label('Cover'),
            Field::repeater('awards')->fields([Field::text('name')->label('Award')]),
        ])
    );
    $schema->add(Schema::optionsPage('library')->title('Library settings')->fields([Field::text('library_phone')]));
});
```

**Or as JSON** (v1.44.0+): one entity per file in a `taw-schema/` folder. It's scanned one level deep, so
`taw-schema/post-types/book.json` works too. Same words as the PHP API:

```json
{
  "$schema": "https://taw.mlizardo.com/schema/taw-schema-1.0.json",
  "version": 1,
  "kind": "fieldset",
  "key": "book_details",
  "title": "Book details",
  "on": ["book"],
  "fields": [
    { "id": "subtitle", "type": "text", "label": "Subtitle", "required": true },
    { "id": "awards", "type": "repeater", "fields": [{ "id": "name", "type": "text" }] }
  ]
}
```

| `kind` | Keys (besides `version`, `kind`, `key`, optional `override`) |
|---|---|
| `post_type` | `labels` `{singular, plural}`, `args` (→ `register_post_type`) |
| `taxonomy` | `for` (post types, required), `labels`, `args` (→ `register_taxonomy`) |
| `fieldset` | `on` (required), `fields` (required), `title`, `context`, `priority`, `prefix`, `config` (other Metabox keys) |
| `options_page` | `fields` (required), `title`, `menu_title`, `capability`, `rest` (`private` \| `public`, [over REST](#rest)), `config` (other OptionsPage keys) |

Unknown top-level keys are errors, which catches typos. Unknown *field* keys (`conditions`, `width`, …) pass through
to the engine, like `->with()`.

- **Where, and what wins:** folders are scanned in the child theme, then the parent theme, then
  `wp-content/taw-schema/` (site level), plus the `taw_schema_paths` filter. PHP definitions outrank every
  file, a child theme outranks its parent, and the theme outranks wp-content. An invalid file is skipped
  with a `_doing_it_wrong()` notice, and the others still load.
- **Caching:** in production (`wp_get_environment_type()`), validated files are cached in a transient keyed
  by each file's path, mtime and size plus the taw/core version, so editing a file invalidates the cache.
  Elsewhere they're re-read on every request.
- **Validate without WordPress:** `taw schema:validate [paths…] [--json]`. It exits non-zero on
  errors, each reported with a JSON pointer (`/fields/2/type`). It warns about duplicates and about targets
  that aren't defined post types. Editors get autocomplete from `"$schema"` →
  `resources/schema/taw-schema-1.0.json`.

- **Fieldsets compile into a regular `Metabox`, and options pages into an `OptionsPage`.** Storage, the admin UI,
  REST meta and content export all work exactly as for hand-written ones: `_taw_subtitle` post meta, read with
  `Metabox::get()`. `Field::*` builders produce the same arrays `new Metabox([...])` accepts. Raw arrays are
  accepted too, and `->with([...])` passes through any key the builder has no method for.
- **Post type defaults:** `public` and `show_in_rest` are on, and `custom-fields` is **always** added to
  `supports`. WordPress hides registered meta from REST otherwise, so TAW fields would silently vanish from
  `wp/v2`. Taxonomies default to `show_in_rest`. Anything in `->args([...])` overrides the defaults (except
  `custom-fields`).
- **Timing:** `taw_schema_register` fires on `init:1`, so `__()` is safe. The registry freezes at `init:5`,
  and a later `add()` is refused with a `_doing_it_wrong()` notice. Post types register at `init:5`,
  taxonomies at `init:6`, and fieldsets/options pages at `init:8`.
- **Validation:** invalid keys throw immediately. These include reserved names like `post`, keys over the
  WordPress length limits, and taxonomies named like query vars such as `year`. Definitions missing a
  required part (a fieldset with no `->on()`, a taxonomy with no `->for()`) are skipped with a notice.
- **Duplicates:** the same entity defined twice keeps the higher-precedence source (PHP beats JSON). The
  later one wins on a tie. Mark a deliberate replacement with `->override()` to silence the notice.
- **Qualified field ids (v1.52.0+, [ADR-0008](docs/adr/0008-qualified-registry-and-storage-contexts.md)):**
  every field is also registered as `"{fieldset}.{field}"` (group sub-fields `"{fieldset}.{group}_{sub}"`),
  with its meta key. `Metabox::fieldsFor('post', 'book')` returns meta key → config for the fields stored
  on a post type, and `Metabox::fieldFor('post', 'book', $ref)` takes a qualified id, a meta key or a bare
  id. REST meta, content export/import, the data panel, the visual editor and `fields:get`/`fields:set`
  use them, so two fieldsets can share a field id (on different post types, or with different prefixes)
  and each keeps its own type and sanitizer. `Metabox::getQualifiedRegistry()` lists them all.
  `Metabox::fieldsFor('term', 'genre')` and `Metabox::fieldsFor('user')` do the same for [term](#term-fields-v1530)
  and [user](#user-fields-v1540) fieldsets.
- **Term targets:** `on` entries of the form `term:<taxonomy>` are checked (a taxonomy key, 1–32 lowercase
  letters, numbers, `_` or `-`); `schema:validate` warns when the taxonomy isn't defined in the schema files
  or by WordPress core.
- **Field id collisions:** the bare-id lookups (`Metabox::get_field_config()`, `getFieldRegistry()`) still
  hold one entry per id, the later one. A schema field sharing an id with another field (in another
  fieldset or a hand-written metabox) is reported via `_doing_it_wrong()`, plus an admin notice when
  `WP_DEBUG` is on.
- **Permalinks:** when post types or taxonomies change, rewrite rules are flushed once, on the next admin
  request (fingerprint stored in the `taw_schema_rewrite_hash` option). The front end never flushes.

### Editing policies

An editing policy declares how far the block editor is locked down for a client, layer by layer
([ADR-0005](docs/adr/0005-editing-policies.md); the full guide is the "Editing policies" page in
taw-docs):

| Layer | Controls |
|---|---|
| **content** | Per post type: allowed blocks (globs), blocks allowed only bound to a TAW field (`allowBound`), a starting template for new posts, `lock` (`false`, `insert`, `contentOnly`, `all`) |
| **site** | Templates, template parts, Global Styles, Navigation, the post editor's "edit template", the Site Editor itself |
| **design** | theme.json: custom colors, gradients, font sizes, drop cap, spacing, line height, border, shadow, duotone |
| **features** | Code editor, Custom HTML, block directory, Openverse, core and remote patterns, block lock UI |

Pick a preset, `open` → `guided` → `structured` → `locked` (the table is `Editing\Presets`, pinned by
`PresetsTest`), and override any layer or setting. Preset content rules apply to `page` only; other
post types stay open unless named. Define it with `Schema::editing()`, `PostType::editing()`, or the
JSON kind `editing` (key `site`, checked by `schema:validate`):

```json
{ "version": 1, "kind": "editing", "key": "site", "preset": "structured",
  "themeBlocks": ["taw-gutenberg/*"],
  "layers": { "features": { "customHtml": true }, "content": { "post": "open" } } }
```

**Theme blocks (v1.50.0+):** `themeBlocks` (PHP `->themeBlocks('taw-gutenberg/*')`) lists the theme's
own blocks. They're added to every content allow list, the curated one included, so clients can still
insert them at `guided` and above. Levels that allow every block are unchanged. Unlike `allow`, it
doesn't replace a level's list, so it works at every preset. Tools → TAW Editing lists them and warns
when a pattern matches no registered block.

It's applied only when the theme calls **`\TAW\Core\Boot::editing()`** (v1.46.0+; it boots the data
layer too). `Boot::data()` and `Theme::boot()` never apply it, so taw-theme is unaffected.

- **Per install (`wp-config.php`):** `TAW_EDITING_PRESET` switches the preset (overrides still apply).
  `TAW_EDITING_BYPASS_USERS` (an array or a comma-separated list of logins) names who stays unlocked,
  even when clients are Administrators; users with the policy's capability (default `taw_unlock_editing`)
  bypass too. With nobody named, everyone is locked. `TAW_EDITING_OFF` turns everything off, as the
  recovery switch. wp-cli is never restricted.
- **Enforced on the server:** a save that *adds* a block the rule doesn't allow gets a 400
  (`taw_editing_block_not_allowed`); blocks already in the post still save. Writes to locked templates,
  template parts, Global Styles or Navigation get a 403 at REST dispatch (`taw_editing_site_locked`);
  reads always work. At `locked`, the Site Editor menu and the dashboard welcome panel are removed and
  `site-editor.php` returns a 403.
- **Blocks only bound to a TAW field, `allowBound` (v1.62.0+):** a content rule can list blocks
  (globs) that clients may add only connected to a `taw/field` binding, next to its `allow` list:

  ```json
  "content": { "page": { "level": "guided", "allow": ["core/heading", "core/buttons"], "allowBound": ["core/paragraph", "core/button", "core/image"] } }
  ```

  - **In the inserter** they appear as **Field text**, **Field heading**, **Field button**, **Field image**
    (…) instead of the plain block. Inserting one opens the field picker; the block shows "Choose a TAW
    field" until a field is picked.
  - **Saving is locked**, with a notice, while the edit adds unbound ones (a plain paragraph from the
    default appender or a paste, or a disconnected block).
  - **On the server** a save that adds more unbound blocks of a name than the post had gets a 400
    (`taw_editing_block_not_bound`), so unbound blocks already in the post still save.
  - It only matters where blocks can be inserted: with `lock: false` (a `structured` or `locked` page
    can't insert at all), and for blocks that need a parent (`core/button`), the parent must be allowed.
    A block in `allow` is free, and with `allow: null` the list has no effect (the TAW Editing screen
    warns). No preset sets it, bypass users are unaffected, and Custom HTML never binds.
- **Editor guardrails:** the starting template, the layout locks and the features layer. On WordPress
  7.1 the editor ignores a page-level `contentOnly` lock, so `lock: contentOnly` is sent as
  `templateLock: all` plus `assets/editing-content-only.js`, which puts every block in `contentOnly`
  editing mode (v1.48.0). Re-check a `structured` page in a browser after WordPress updates.
- **Design** locks are written into theme.json, so they're site-wide and apply to everyone.
- **Tools → TAW Editing** (`manage_options`, read-only) shows the preset and where it's set, whether you
  bypass, each layer's values, the rule per post type, and warnings.

This guards against accidents, not against an Administrator: they can still install plugins.

---

## Options Page

Same field types, tabs, groups, repeaters, and conditional fields as Metabox. Backed by `wp_options` instead of post meta.

```php
use TAW\Core\OptionsPage\OptionsPage;

new OptionsPage([
    'id'         => 'taw_settings',
    'title'      => 'Theme Settings',
    'menu_title' => 'Settings',
    'capability' => 'manage_options', // default
    'prefix'     => '_taw_',          // default; option names are prefix + field id
    'icon'       => 'dashicons-admin-generic', // default; admin menu icon
    'position'   => null,              // default; admin menu position
    'fields'     => [
        ['id' => 'company_phone', 'label' => 'Phone', 'type' => 'text', 'required' => true],
        ['id' => 'logo',          'label' => 'Logo',  'type' => 'image'],
    ],
]);

$phone = OptionsPage::get('company_phone');
$logo  = OptionsPage::get_image_url('logo', 'thumbnail');
```

> **Note:** If you're registering an `OptionsPage` from `inc/options.php` in a `Theme::bootstrapFullSite()` scaffold, translated field labels (`__('Phone', 'taw-theme')`) are safe to use as-is — `bootstrapFullSite()` defers both the textdomain load and `inc/options.php`'s own require to `after_setup_theme` (in that order) specifically so this doesn't trip WordPress 6.7+'s `_load_textdomain_just_in_time` notice. Don't call `load_theme_textdomain()` yourself in `inc/customizations.php` — it's already handled.

### Tabs

```php
new OptionsPage([
    'id'     => 'taw_settings',
    'title'  => 'Theme Settings',
    'fields' => [/* all fields */],
    'tabs'   => [
        ['id' => 'general', 'label' => 'General', 'icon' => '...', 'fields' => ['company_phone']],
        ['id' => 'media',   'label' => 'Media',   'fields' => ['logo']],
    ],
]);
```

### Groups

Group sub-fields are each stored as their own option, named `{prefix}{group_id}_{sub_id}` — read them individually with `OptionsPage::get('group_id_sub_id')`, not the group's own id.

### Validation

`required`, `url`, and `number` (`min`/`max`) fields are validated on save, and `json` fields must parse; a custom `validate` callable may also be supplied per field. Failures are surfaced inline via WordPress's `settings_errors()` and the previous saved value is kept. With `'on_invalid' => 'keep'` (a `json` field's default), the rejected input also comes back in the form.

### REST

Off by default: a page is exposed only when it sets `rest` (since v1.55.0).

```php
new OptionsPage(['id' => 'site', 'rest' => 'private', 'fields' => [/* … */]]);
Schema::optionsPage('site')->rest('public')->fields([/* … */]);   // JSON: "rest": "public"
```

- **`private`**: the page's options appear in core's `/wp/v2/settings`, keyed by option name (`_taw_company_phone`). That endpoint needs `manage_options`, whatever the page's own `capability`. Reads and writes; writes get the form's validation (`required`, `url`, `number` `min`/`max`, custom `validate`) as a `400 rest_invalid_param` listing each bad option under `data.params`, then the form's sanitizing. Types: checkbox `boolean`, number/range `number`, image `integer`, everything else `string`; repeater/files/post_select stay the JSON string the form stores. Unset options read as `null`.
- **`public`**: also `GET /wp-json/taw/v1/options/<page id>`, **readable by anyone, no login**. It returns every field on the page, keyed by field id (group sub-fields by their compound id), decoded like REST post fields: checkbox `bool`, image `int`, repeater/files as arrays. Read-only. **Never put anything private on a public page** (API keys, internal emails…): the whole page is published.

Options are otherwise not readable over REST; keep secrets in `wp-config.php` constants regardless (as `TAW_TURNSTILE_SECRET_KEY` does).

---

## Translations

taw-core's own strings (admin screens, field UI, form and password-gate messages, the data panel) use the **`taw-core`** text domain since v1.56.0. Before, most used the theme's `taw-theme` domain (and the form messages an unloaded `taw` domain).

- **Bundled:** `languages/taw-core-<locale>.l10n.php` ships in the package and loads on its own in the site's (or the user's) locale. `Boot::data()` (so also `Theme::boot()`) registers it with `TAW\Core\I18n\Translations::register()`, the way `load_plugin_textdomain()` does: nothing loads until a `taw-core` string is used. Spanish (`es_MX`) is seeded from the TAW sites' own translations and covers the most visible strings. In a classic theme taw-core lives in the theme's `vendor/`, where WordPress looks for `{locale}.l10n.php` rather than `taw-core-{locale}.l10n.php`; `Translations::mofile()` (the `load_textdomain_mofile` filter) corrects the name. Before v1.59.2 the bundled file never loaded in classic themes.
- **The theme's translation wins.** When the theme's `taw-theme` domain translates a taw-core string (sites did, in their `languages/es_MX.po`, while taw-core used that domain), that wording is used; the bundled one fills in the rest. So a site's existing translations keep working unchanged, and you can still override any taw-core string from the theme's `.po`.
- **The data panel** gets the same translations as `wp.i18n` locale data.
- Theme code keeps using its own domain (`__('Phone', 'taw-theme')` in `inc/options.php`); only taw-core's code uses `taw-core`.

Working on taw-core's strings:

```bash
composer run i18n:pot       # languages/taw-core.pot from src/ (PHP) and resources/data-panel/src/ (TSX)
composer run i18n:po        # merge each languages/taw-core-<locale>.po with the .pot
# translate in the .po (Poedit or by hand), then:
composer run i18n:compile   # .po → .l10n.php, the file WordPress loads
composer run i18n:check     # CI: all three current, every call uses 'taw-core' with literal strings
```

No wp-cli or gettext needed. To add a language, copy `taw-core.pot` to `taw-core-<locale>.po`, set its `Language` and `Plural-Forms` headers, translate, and compile.

---

## Vite Asset Pipeline

Dev mode detection: connects to the dev server host:port (default `localhost:5173`, or whatever the theme's `vite.config.js` hot-file plugin last wrote to `dist/hot` / `public/build/hot`, if present) and confirms it's actually Vite by requesting `GET /@vite/client` and checking for an HTTP 200 response — not just that *something* is listening on the port. A bare TCP-connect check is a false-positive trap: any unrelated process (another dev server, a Docker container, anything) can end up bound to that port for reasons that have nothing to do with this project, which would otherwise make the theme serve dead dev-server asset URLs in production with no assets loading at all, even though the production build and manifest are completely correct. Production reads `dist/.vite/manifest.json` (or `dist/manifest.json`, or the `public/build/` equivalents — checks all four), cached in the WP object cache keyed on the manifest file's own mtime — a new deploy always rewrites this file with a new mtime, so a stale cached manifest can't survive a rebuild even on a site with a persistent object cache (Redis/Memcached); no manual cache flush needed after deploying.

**Hot-file convention (required for dev mode):** have the theme's `vite.config.js` write the dev server's actual URL to `dist/hot` or `public/build/hot` on startup and delete it on shutdown (Laravel Vite plugin-style; `hotFile()` in `resources/vite/taw-vite.mjs` does this). `ViteLoader` only probes the host:port from that file. **Without a hot file, dev mode is off**: there's no fallback to `localhost:5173`, because another project's Vite server on that port once passed the check. The detection lives in `TAW\Core\Assets\DevServer`, shared with `Assets\Vite` below.

**Optimizer-exclusion hardening:** every module `<script>` tag (plus its `modulepreload`/`preload` `<link>`s) and every Vite-extracted stylesheet `<link>` carries `data-no-optimize="1" data-cfasync="false" data-no-defer="1" data-no-minify="1"` — standard exclusion signals WP Rocket, Autoptimize, Perfmatters, and LiteSpeed Cache all document and honor when they hook WordPress's own `script_loader_tag`/`style_loader_tag` filters. Vite's output is already minified, hashed, and (for JS) split into ES modules requiring exact, un-mangled execution order — nothing a generic optimizer does to it is safe. **This does not help against a tool that rewrites the raw HTML output buffer directly instead of hooking those filters** — e.g. a host-side CDN-rehosting feature — that class of tool needs its own exclusion-list configuration in its own admin UI regardless; see `taw-theme`'s `AGENTS.md` "Vite Integration" section for a real incident (WPMUdev Hummingbird) this doesn't cover.

```php
use TAW\Support\ViteLoader;

ViteLoader::init('resources/js/app.js');
ViteLoader::enqueueAsset('my-block', 'resources/js/blocks/my-block.js');
$url = ViteLoader::assetUrl('resources/fonts/Inter.woff2');
ViteLoader::inlineCriticalCss('resources/css/critical.css');
ViteLoader::preloadAssets(['resources/js/chunks/vendor.js']);
```

`enqueueThemeAssets()`'s own call to `inlineCriticalCss()` always resolves the entry through a
`taw_critical_css_entry` filter first, defaulting to `resources/scss/critical.scss` when
unhooked — a full-page CPT template with its own above-the-fold hero (an event microsite, a
landing page builder, anything with more than one visually distinct "page type") can swap in its
own critical file per request instead of the one site-wide default:

```php
add_filter('taw_critical_css_entry', function (string $entry) {
    return is_singular('event_invite') ? 'resources/scss/critical-event-invite.scss' : $entry;
});
```


### Block themes and packages: `Assets\Vite` (v1.49.0+)

`TAW\Core\Assets\Vite` is the theme-agnostic adapter ([ADR-0006](docs/adr/0006-shared-vite-adapter.md)),
used by taw-gutenberg. It's one instance per project root, isn't booted by `Boot::data()` or
`Theme::boot()`, and adds no hooks until it registers something. `ViteLoader` above is unchanged.

```php
use TAW\Core\Assets\Vite;

$vite = Vite::theme();                                   // the active parent theme; or new Vite($dir, $url)
$vite->script('acme-main', 'src/js/main.ts');            // enqueue; CSS it imports comes along
$vite->style('acme-editor', 'src/scss/editor.scss', [], false); // register only
$vite->block(get_theme_file_path('src/blocks/hero'));    // block.json with file:./index.tsx, style.scss…
$url = $vite->url('src/images/logo.svg');
```

- **Dev:** assets load from the dev server named in `{outDir}/hot` (default `dist/hot`), verified
  by `DevServer` as above.
- **Build:** hashed files come from `dist/.vite/manifest.json`, cached with the file's mtime in the
  key.
- **No build and no dev server:** nothing is enqueued, and users who can `edit_theme_options` see
  one notice naming what's missing. The page still renders.
- **ES modules:** `type="module"` is added through `wp_script_attributes`, so each tag keeps its
  id, inline scripts and translations.
- **`block($dir, $args, $editorScriptDeps)`:**
  - registers each `file:` asset in block.json through Vite;
  - leaves plain handles alone;
  - loads a plain `.css` or view `.js` that Vite didn't build as it is;
  - drops any other unbuilt file instead of letting WordPress register the raw `.tsx`;
  - adds CSS extracted from the editor/view script to `editorStyle`/`viewStyle`.

  The editor script depends on `Vite::EDITOR_SCRIPT_DEPS` unless you pass your own list.

**Shared Vite config.** Import it from `vendor/`, so every theme uses the same WordPress-globals
list:

```js
import { defineConfig } from 'vite';
import { hotFile, phpReload, wordpressExternals } from './vendor/taw/core/resources/vite/taw-vite.mjs';

export default defineConfig({
    plugins: [hotFile(), wordpressExternals() /*, phpReload() */],
    build: { outDir: 'dist', manifest: true, rolldownOptions: { input: { main: 'src/js/main.ts' } } },
});
```

`wordpressExternals()` maps `@wordpress/*`, `react`, `react-dom` and `react/jsx-runtime` to the
browser globals.
- Importing a name that isn't in `WP_EXPORT_NAMES` fails the build.
- Add names with `wordpressExternals({ extraExports: [...] })`.
- A script that imports a package must also depend on its WordPress handle (for example
  `wp-blocks`).

---

## Forms

Configuration-driven AJAX forms with CSRF protection, honeypot spam filtering, rate limiting, optional Cloudflare Turnstile bot verification, per-field validation, email delivery, and submission persistence.

> **Critical:** Forms must be registered before templates load — `admin-ajax.php` never runs theme templates, so AJAX handlers registered inside a template don't exist on submission. Register in `MetaBlock::boot()` wrapped in `add_action('init', ...)`.

```php
public static function boot(): void
{
    add_action('init', static function () {
        Form::register([
            'id'           => 'contact',
            'submit_label' => __('Send Message', 'taw-theme'),
            'messages'     => ['success' => __('Thanks!', 'taw-theme')],
            'fields' => [
                ['id' => 'name',    'label' => 'Name',    'type' => 'text',     'required' => true],
                ['id' => 'email',   'label' => 'Email',   'type' => 'email',    'required' => true],
                ['id' => 'message', 'label' => 'Message', 'type' => 'textarea'],
            ],
        ]);
    });
}
```

Render in a template: `Form::display('contact');`

### Submit Button

`submit_label` sets the button text (default `'Send Message'`, or `'Submit'` for a multi-step form's final step). `submit_icon` optionally renders an icon after the label — a Lucide icon name (via `Lucide::render()` — no `Lucide::enable()` needed, same as any other direct template call to it) or raw `'<svg>...</svg>'`/HTML, printed as-is:

```php
Form::register([
    'id'           => 'contact',
    'submit_label' => 'Send message',
    'submit_icon'  => 'send',
    'fields'       => [...],
]);
```

The icon renders inside its own `<span class="taw-btn-icon" aria-hidden="true">` (decorative — the button's accessible name already comes from the label), after the label span, alongside the button's existing loading spinner. Nothing renders when `submit_icon` is unset, empty, or an icon name `Lucide::render()` doesn't recognize.

### Redirect After Submit

By default a successful submission shows the inline `messages.success` text. `redirect` (taw/core ≥ v1.106.0) sends the visitor to another page instead, such as a thank-you page or a download:

```php
Form::register([
    'id'       => 'guide',
    'redirect' => '/thank-you/',          // a site-relative path (resolved with home_url()), or an absolute URL
    'messages' => ['success' => 'Thanks! Taking you to your guide…'],
    'fields'   => [...],
]);
```

- The submission is handled as before (stored, then `on_submit`, then the email); the checked URL is added to the success response as `data.redirect`. The script shows the success message (in the `role="status"` region, so assistive tech hears it) and then calls `window.location.assign()`. Multi-step forms do the same.
- The URL is checked at submission time with `wp_validate_redirect()`: this site's host, or one added with the `allowed_redirect_hosts` filter. Anything else (another host, `javascript:`, a non-string) is ignored: the inline message shows as without the key, and one `form.redirect_rejected` warning is logged with the form id only, never the submitted data.
- Validation errors, `on_submit` rejections and other failures never redirect. Without `redirect`, nothing changes.

### Field and Form Wording

Since taw/core v1.107.0:

- **A select's empty choice:** `placeholder` on a `select` field becomes the text of its empty option (still `value=""`, `disabled selected`), as it fills an empty text input. Without it the option reads "Select an option…", as before. Useful when labels are visually hidden and the field shows its name inside the box.
- **`autocomplete`:** an optional field key, printed as the attribute on its `input`, `select` or `textarea` (escaped). It's never guessed from the field's type or name, so set it on the fields that ask for the visitor's own details ([WCAG 2.2 1.3.5, Identify Input Purpose](https://www.w3.org/WAI/WCAG22/Understanding/identify-input-purpose)): `given-name`, `family-name`, `email`, `tel`, `organization`, `street-address`… Without the key no attribute is printed.
- **`messages.general`:** what the visitor sees when a submission fails unexpectedly (an `on_submit` callback threw something other than a `\RuntimeException`), in place of "Something went wrong. Please try again.". The form script shows it too when the request itself fails (no connection, a response that isn't the form's JSON), in place of "A network error occurred. Please try again.". Without it both stay as they are.

```php
Form::register([
    'id'       => 'contact',
    'messages' => ['general' => __('We couldn\'t send this. Please write to hello@example.com.', 'taw-theme')],
    'fields'   => [
        ['id' => 'first', 'label' => 'First name', 'type' => 'text', 'autocomplete' => 'given-name'],
        ['id' => 'email', 'label' => 'Email', 'type' => 'email', 'autocomplete' => 'email'],
        ['id' => 'topic', 'label' => 'Topic', 'type' => 'select', 'placeholder' => 'Topic', 'options' => ['a' => 'Accounting']],
    ],
]);
```

### Loading form.css Only Where Forms Are

Forms register on every request (they must, for `admin-ajax.php`), so `form.css` is enqueued on every page, form or not. Since v1.107.0 a theme can keep it off pages it knows print no form:

```php
add_filter('taw_form_css_enqueue', static fn (bool $enqueue): bool => is_page('contact') ? $enqueue : false);
```

The filter is applied in `wp_enqueue_scripts` with `true`; return `false` to skip it. A form printed anyway on such a page brings its stylesheet along: `Form::display()` prints the `<link>` right before the form (a stylesheet link in the body holds back what follows it, so the form never shows unstyled), once per page. The same safety net covers a theme that dequeues `taw-form` itself. Without the filter nothing changes. `taw_form_css_async` still applies to the link in `<head>`.

### Styling Hooks

Per-form styling without an ancestor wrapper or `!important` (taw/core ≥ v1.40.0):

```php
Form::register([
    'id'           => 'contact',
    'class'        => 'contact-form',   // appended to the <form>'s `taw-form`
    'button_class' => 'btn-black',      // appended to `taw-btn taw-btn-primary` on the submit button (and Next, on a multi-step form)
    'fields'       => [
        ['id' => 'first', 'label' => 'First name', 'type' => 'text', 'width' => 50],
        ['id' => 'last',  'label' => 'Last name',  'type' => 'text', 'width' => 50],
    ],
]);
```

Both options **add to** the built-in classes, never replace them, so the framework defaults still apply underneath and a theme overrides only what it needs — scoped to just that form: `.contact-form .taw-input { … }`, `.contact-form .btn-black { … }`. Blank or non-string values are ignored.

A field's `width` (percent, 1–100) is emitted as the `--taw-span` custom property (1–12 grid columns) on its wrapper, which `form.css` turns into `grid-column: span N`. Unlike the inline `grid-column` it replaced, this leaves `grid-column` free for a theme to override with an ordinary selector — e.g. `.contact-form .taw-form-field { grid-column: 1 / -1; }` — no `!important`. Every grid cell (fields, `html`, `heading`, `divider`) now collapses to full width below 640px.

### Security

Every form has CSRF (nonce) protection and honeypot spam filtering by default, no configuration needed. Two more layers are available:

**Rate limiting** — on by default (5 attempts per 60 seconds, per IP, per form), backed by WP transients (no Redis/external cache required). Checked before the nonce check, since a flooding script doesn't need a valid nonce to cause load.

```php
Form::register([
    'id' => 'contact',
    'rate_limit' => ['max' => 3, 'window' => 120], // override the default
    // 'rate_limit' => false, // or disable entirely
    'fields' => [...],
]);
```

**Cloudflare Turnstile** — opt-in bot verification. Requires site/secret keys defined as PHP constants in `wp-config.php` (the same pattern as DB credentials — never store a secret key in `wp_options`, which is readable via REST by anyone with `edit_posts`):

```php
// wp-config.php
define('TAW_TURNSTILE_SITE_KEY', '0x...');
define('TAW_TURNSTILE_SECRET_KEY', '0x...');
```

```php
Form::register([
    'id' => 'contact',
    'turnstile' => true,
    'fields' => [...],
]);
```

Get keys from the [Cloudflare Turnstile dashboard](https://dash.cloudflare.com/?to=/:account/turnstile). If a form opts in but keys aren't configured, the widget silently doesn't render and no verification runs (a `WP_DEBUG`-only notice flags the misconfiguration to developers, not visitors) — it degrades gracefully rather than blocking submission outright. `Turnstile::verify()` fails closed on any network error or malformed response.

**Field validation rules** — beyond `required`, any input field accepts:

```php
['id' => 'name',  'type' => 'text', 'min_length' => 2, 'max_length' => 80],
['id' => 'phone', 'type' => 'tel',  'pattern' => '[0-9+ ()-]{7,20}', 'pattern_message' => 'Enter a valid phone number.'],
['id' => 'guests','type' => 'number', 'min' => 1, 'max' => 20],
```

`pattern` is a PHP regex (no delimiters — the field wraps it), matched against the whole value. These also render as native HTML `minlength`/`maxlength`/`pattern`/`min`/`max` attributes for client-side UX, but the authoritative check is always server-side — HTML attributes are trivially removable from the DOM. An empty, non-required field never fails these checks.

**Custom per-field error messages** — every rule (`required`, the built-in `email` format check, `min_length`, `max_length`, `pattern`, `min`, `max`) accepts a `{rule}_message` override; falls back to a generic default (with the field's `label` interpolated) when not set:

```php
['id' => 'name',  'type' => 'text',  'required' => true, 'required_message' => 'Please tell us your name.'],
['id' => 'email', 'type' => 'email', 'required' => true, 'email_message' => 'That doesn\'t look like a real email address.'],
['id' => 'age',   'type' => 'number', 'min' => 18, 'min_message' => 'You must be 18 or older.'],
```

**Form-level default messages** — to set validation copy once for an entire form (e.g. translating every rule for a non-English site) instead of repeating a `{rule}_message` on every field, pass a `messages` entry per rule. Precedence: field-level `{rule}_message` > form-level `messages.{rule}` > built-in English default. `required`/`min_length`/`max_length`/`pattern`/`min`/`max` templates take the same `sprintf()` placeholders as the built-in defaults (field label as `%s`/`%1$s`, the rule's numeric bound as `%2$d`/`%2$s`); `email` takes no placeholders.

```php
Form::register([
    'id' => 'contact',
    'messages' => [
        'required'   => '%s es obligatorio.',
        'email'      => 'Correo electrónico no válido.',
        'min_length' => '%1$s debe tener al menos %2$d caracteres.',
    ],
    'fields' => [...],
]);
```

### Email Configuration

```php
'email' => [
    'to_self'   => [
        'subject'  => 'New submission',
        'template' => 'contact-self',
        'to'       => ['ops@example.com', 'sales@example.com'], // optional — defaults to admin_email
    ],
    'to_client' => ['subject' => 'Got your message!',  'template' => 'contact-client'],
],
```

No `template` → plain-text fallback via `wp_mail()`. `to_client` requires an `email` field in the form and always goes only to the submitter — it has no `to` override. `to_self.to` accepts a single address, an array of addresses, or a pre-joined comma-separated string; omit it to keep sending to `admin_email` as before.

`'email' => false` sends nothing at all: use it when the form's `on_submit` callback sends its own email (with
`Mailer` and computed variables) instead. Without an `email` key the form still sends its plain-text email to
`admin_email`.

### Field Types

**Input fields**

| Type | Notes |
|------|-------|
| `text` | |
| `email` | Validated with `is_email()` |
| `tel` | |
| `url` | |
| `number` | |
| `textarea` | `rows` (default `4`) |
| `select` | `options` as `['value' => 'Label']`; `placeholder` = the empty choice's text (v1.107.0) |
| `radio` | `options`; `layout`: `'horizontal'` (default) / `'vertical'` |
| `checkbox` | Value is `'1'` when checked |
| `checkbox_group` | `options`; `layout`; stored as comma-separated string |
| `date` | `min_date`, `max_date` (ISO `YYYY-MM-DD`) |
| `image` | Renders `<input type="file" accept="image/*">`. On submit, uploaded via `media_handle_upload()` and validated as a real image server-side (`wp_attachment_is_image()` — the `accept` attribute is a client-side hint only); the field's value in `on_submit`'s `$data` is the resulting attachment ID (`0` if optional and omitted). Automatically adds `enctype="multipart/form-data"` to the `<form>` tag. |
| `wysiwyg` | Renders WordPress's own classic editor (`wp_editor()`, `media_buttons` off) — gives TinyMCE's built-in paste-from-Word cleanup for free. Sanitized server-side with `wp_kses_post()` (never trust client-side cleanup as a security boundary). |
| _(any other)_ | Passed straight through as HTML `type` attribute |

**Structural fields** — no `id`, no validation, no submission data

| Type | Notes |
|------|-------|
| `heading` | `label` + optional `subtitle` |
| `divider` | `<hr>` |
| `html` | `content` key; rendered with `wp_kses_post` |

All input fields accept: `id`, `label`, `type`, `required`, `placeholder`, `width`, `conditions`, `help`, and (v1.107.0) `autocomplete` (printed on `input`, `select` and `textarea`; not on radio, checkbox, image or wysiwyg fields).

### Field Help Popover

Any field — including labelless `checkbox`/`radio`/`checkbox_group` — accepts a `help` string, rendered as a small "?" icon next to its label. By default, hover (mouse) or focus (keyboard/tap) reveals a popover with the text — pure CSS (`form.css`), no JS dependency. Newlines in `help` become line breaks; the text itself is always escaped, so it's plain text only, not HTML.

```php
[
    'id'       => 'privacy_consent',
    'label'    => 'I have read the Privacy Notice and consent to the use of my data.',
    'type'     => 'checkbox',
    'required' => true,
    'help'     => "Full plain-language summary of what data is collected and why...\n\nA second paragraph.",
],
```

For a `checkbox`/`radio` field specifically, the trigger renders *outside* the `<label>` that wraps the input — nesting it inside would let a click on "?" also toggle the control.

**`trigger_on_click`** — add `'trigger_on_click' => true` to open the popover on click instead of hover/focus. Hover holds up poorly for longer text: the pointer has to cross from the trigger into the popup to scroll it, and hover is lost — hiding the popup — the instant it leaves either element. Click mode keeps the trigger's own hover/focus styling (still a visible "this is interactive" cue) but the popup itself only opens/closes on click, tracked via the trigger's `aria-expanded`; clicking elsewhere or pressing Escape closes it (handled in `renderScript()`, not CSS, for this mode).

```php
['id' => 'privacy_consent', 'type' => 'checkbox', 'help' => '...', 'trigger_on_click' => true],
```

**`help_modal`** — add `'help_modal' => true` to open the help text as a centered modal dialog with its own dimmed backdrop, instead of a popover anchored to the trigger icon. For longer or more prominent content, an anchored popup can still read as "a tooltip on a small icon" rather than its own piece of content — a modal makes it unambiguous. Implies click triggering regardless of `trigger_on_click`'s value (a full-screen backdrop opening on hover isn't usable).

Renders a native `<dialog>`, opened via `.showModal()`, not a positioned `<span>` with a manually flex-centered fixed backdrop — deliberately. A fixed-position element's z-index only ever competes for stacking order within whatever ancestor stacking context it happens to be nested in (any ancestor with `position` + a non-`auto` z-index, `transform`, `opacity < 1`, `filter`, `isolation`, or `will-change` creates one) — since this markup can land inside an arbitrary page's arbitrary section wrappers, no z-index value is safe from ending up trapped behind something like a fixed header that happens to sit in a different stacking context. A `<dialog>`'s top layer renders above the entire document by construction, independent of ancestor stacking contexts entirely — closes via its own close button, a backdrop click, outside click, or Escape (native, no JS needed for that part).

```php
['id' => 'privacy_consent', 'type' => 'checkbox', 'help' => '...', 'help_modal' => true],
```

### Multi-column Layout

Fields live in a 12-column CSS grid. `width` is a percentage; all fields collapse to full width on mobile.

| `width` | Grid span |
|---------|-----------|
| ≤ 25 | 3/12 |
| ≤ 33 | 4/12 |
| ≤ 50 | 6/12 |
| ≤ 67 | 8/12 |
| ≤ 75 | 9/12 |
| > 75 or omitted | 12/12 |

### Conditional Fields

Evaluated in JS and on the server — hidden fields are excluded from validation and submission data regardless of client state.

```php
['id' => 'is_company', 'type' => 'checkbox'],
[
    'id'         => 'company_name',
    'type'       => 'text',
    'required'   => true,
    'conditions' => [
        ['field' => 'is_company', 'operator' => '==', 'value' => '1'],
    ],
],
```

Default: all conditions are AND. Use `'relation' => 'any'` for OR:

```php
'conditions' => [
    'relation' => 'any',
    'rules'    => [
        ['field' => 'estado_civil', 'operator' => '==', 'value' => 'married'],
        ['field' => 'estado_civil', 'operator' => '==', 'value' => 'cohabiting'],
    ],
],
```

Supported operators: `==`, `!=`, `>`, `<`, `>=`, `<=`, `contains`.

### Multi-step Forms

Replace `fields` with `steps`. Per-step client-side validation on Next; all steps submitted in one AJAX request; server validates all steps. Server errors auto-navigate back to the first failing step.

```php
Form::register([
    'id'         => 'signup',
    'next_label' => 'Continue',
    'prev_label' => 'Back',
    'steps' => [
        ['title' => 'Personal Info', 'fields' => [/* ... */]],
        ['title' => 'Details',       'fields' => [/* ... */]],
        ['title' => 'Confirm',       'fields' => [/* ... */]],
    ],
]);
```

### Submission Persistence

Every successful submission is saved as a `taw_submission` CPT entry (WP Admin → Submissions). A webhook at **Settings → Form Webhook** forwards submissions as signed JSON POST (HMAC-SHA256).

**Per-form webhooks**, in precedence order:

1. An admin-configured override for that specific form, set in the **Per-Form Webhooks** table on the **Settings → Form Webhook** page (one row per form registered via `Form::register()`).
2. A code-level default set on the form itself, via its `webhook` config key:
   ```php
   Form::register([
       'id'      => 'contact',
       'webhook' => ['url' => 'https://n8n.example.com/webhook/contact', 'secret' => 'optional-hmac-secret'],
       'fields'  => [...],
   ]);
   ```
3. The **Default Webhook** configured at the top of the same settings page — the site-wide fallback for any form with neither of the above.

A form with none of the three configured simply doesn't fire a webhook (submission is still saved to the CPT either way).

**Payload shape:**

```json
{
    "event":        "new_submission",
    "form_id":      "contact",
    "post_id":      142,
    "submitted_at": "2026-02-07T12:30:00+00:00",
    "site_url":     "https://example.com",
    "page_url":     "https://example.com/contact",
    "ip":           "203.0.113.42",
    "data":         { "name": "Jane Doe", "email": "jane@example.com", "message": "Hello!" }
}
```

`page_url` is the full URL of the page the form was actually submitted from, captured server-side at render time (not read from the request's `Referer` header, which browsers and privacy tools can strip) — the same registered form is often embedded on several different pages, and this is what lets a downstream automation tell those submissions apart without needing a separate `form_id` per page.

**Customizing the payload** — a `taw_form_webhook_payload` filter runs on the payload right before it's sent (and before the HMAC signature is computed over it), letting a specific site add or override anything the default shape doesn't cover, without touching `taw-core` itself:

```php
// In the theme's inc/customizations.php:
add_filter('taw_form_webhook_payload', function (array $payload, string $formId, int $postId, array $data) {
    // Route the same form's submissions to different n8n destinations
    // depending on which section of the site they came from.
    $path = wp_parse_url($payload['page_url'], PHP_URL_PATH) ?? '';

    if (str_contains($path, '/financiera/')) {
        $payload['destination'] = 'financiera-sheet';
    } elseif (str_contains($path, '/fideicomisos/')) {
        $payload['destination'] = 'fideicomisos-sheet';
    }

    return $payload;
}, 10, 4);
```

### On Submit Callback

`'on_submit' => callable` runs custom logic right after a successful submission is saved (the
`taw_submission` CPT record is guaranteed to exist first, same as the email step) — the escape
hatch for anything beyond "save it and maybe email it," e.g. creating a real post from the
submitted data:

```php
Form::register([
    'id'     => 'client_post_submission',
    'fields' => [
        ['id' => 'post_title',      'label' => 'Title',           'type' => 'text',    'required' => true],
        ['id' => 'post_body',       'label' => 'Body',             'type' => 'wysiwyg', 'required' => true],
        ['id' => 'featured_image',  'label' => 'Featured Image',  'type' => 'image'],
    ],
    'on_submit' => function (array $data, int|false $submissionId) {
        // $submissionId is the taw_submission record's own post ID — this
        // callback creates a *different*, unrelated post from the submitted
        // data, so it deliberately uses its own $newPostId rather than reusing
        // (or shadowing) the parameter name.
        $newPostId = wp_insert_post([
            'post_title'   => $data['post_title'],
            'post_content' => $data['post_body'],
            'post_status'  => 'draft',
        ], true);

        if (is_wp_error($newPostId)) {
            // Thrown message is shown to the submitter as a general error.
            throw new \RuntimeException($newPostId->get_error_message());
        }

        if (!empty($data['featured_image'])) {
            set_post_thumbnail($newPostId, (int) $data['featured_image']);
        }
    },
]);
```

The callback's signature is `function(array $data, int|false $postId): void` — `$data` is the
same fully-validated, sanitized field data the CPT record and webhook payload are built from,
and the second parameter is the `taw_submission` post `SubmissionsHandler::saveSubmission()` just
created (`false` if that save itself failed, e.g. `wp_insert_post()` erroring — check before
relying on it as a real ID). Name it whatever fits the callback — the example above calls it
`$submissionId` specifically to avoid colliding with its own `wp_insert_post()` result for the
*different* post it creates from the submitted data. A callback that doesn't need it can just
omit the second parameter — PHP
silently ignores extra arguments passed to a closure declaring fewer, so every existing
`on_submit` callback written against the old one-argument signature keeps working unchanged.
**Throw a `\RuntimeException` to reject the submission** with a message shown to the submitter
as a general error, rather than returning a value — there's no magic return-value contract to
remember. `\RuntimeException` specifically, not any `\Throwable`: this handler runs for
anonymous, unauthenticated submitters, so any *other* exception type is treated as unexpected
(a bug, a DB failure, etc.) — logged server-side via `error_log()` and shown a generic message
instead, rather than echoing a potentially internals-revealing message straight to a visitor.
If an `image` field already uploaded a file before the callback threw, that attachment is
automatically deleted rather than left orphaned in the Media Library. A form with no
`on_submit` behaves exactly as before this existed.

---

## Page Password Protection

`TAW\Core\Auth\PagePassword` gates a page template behind a single shared password — declared
directly in the template, not a wp-admin toggle:

```php
<?php
/**
 * Template Name: Client Post Submission
 *
 * Requires TAW_CLIENT_PORTAL_PASSWORD defined in this site's wp-config.php.
 */

use TAW\Core\Auth\PagePassword;

PagePassword::protect([
    'password' => defined('TAW_CLIENT_PORTAL_PASSWORD') ? TAW_CLIENT_PORTAL_PASSWORD : '',
    'title'    => 'Client Submission Portal',
]);

get_header();
// ... the real template — only reached once unlocked ...
```

**Must be the very first thing in the template — before `get_header()`, before any output.**
It needs to be able to send a redirect and set a cookie, which requires no prior output; on a
locked visit it renders its own minimal, standalone gate screen and calls `exit` — the calling
template's code below `protect()` never runs until unlocked.

Like `Form`'s Turnstile secret key, the password itself should live in that site's
`wp-config.php` as a PHP constant, never hardcoded in a committed template file.

**Config:**

| Key | Default | Notes |
|---|---|---|
| `password` | *(required)* | Empty or missing **fails closed** — the gate denies access rather than falling open, since this is access control, not a supplementary check. A `WP_DEBUG`-only notice flags the misconfiguration for developers. |
| `id` | `substr(hash_hmac('sha256', $password, wp_salt('auth')), 0, 12)` | Explicit scope key for the unlock cookie. The default means two `protect()` calls sharing the same password automatically share one unlock — no config needed for "this client has several protected pages." |
| `title` | `'Protected Page'` | Heading shown on the gate screen. |
| `duration` | 30 days | How long the signed unlock cookie lasts once the correct password is entered. |

**Security:** the unlock cookie is a signed, stateless token
(`hash_hmac('sha256', ..., wp_salt('auth'))`, not the plaintext password) — a client can't
forge one by just setting a cookie manually. Password comparison uses `hash_equals()`
(timing-safe). Gate attempts are rate-limited per-IP via the same `TAW\Core\Form\RateLimiter`
used by `Form`. A correct submission redirects (POST/redirect/GET) rather than re-rendering,
so a page refresh never resubmits the password. Both the gate screen and the unlocked page send
`nocache_headers()` — without this, a full-page cache or CDN sitting in front of PHP could serve
a cached copy of the *unlocked* page to a completely different visitor who never entered the
password.

**Known limitations, by design:**
- **Gates template rendering only** — it does not restrict WordPress's own REST API. If the
  underlying post's status is `publish`, its `post_content` remains readable via
  `wp/v2/pages/{id}` (or similar) regardless of the password gate, since that's a separate code
  path this class never touches. Irrelevant for a form-only page like the client-portal example
  above (there's no real content in `post_content` to leak), but matters if you ever reuse this
  to gate an actual content page — keep the post `private`/`draft`, or additionally restrict
  REST access, if the body text itself needs to stay secret.
- **Rate limiting is per-IP** via `SubmissionsHandler::getUserIp()`, which trusts
  `X-Forwarded-For`/`X-Real-IP` when present. Behind a reverse proxy or CDN that sets these
  correctly, this works as intended; on a host reachable directly (no trusted proxy in front),
  a client can set an arbitrary `X-Forwarded-For` value per request to appear as a "new" IP each
  time, bypassing the rate limit — so the password itself is the real defense against sustained
  brute-forcing, not the rate limiter alone. Use a genuinely random, non-guessable password.
- **The gate screen renders its own standalone `<html>` document**, deliberately before
  `get_header()`/`wp_head()` — so a security plugin that adds headers (CSP, `X-Frame-Options`,
  etc.) via those hooks won't have applied them to the gate screen itself.

---

## Email

### Templates (`Mailer` / `MailTemplate`)

```php
(new Mailer())
    ->to('studio@example.com')
    ->subject('New request')
    ->template('studio-request')              // mails/html/studio-request.html
    ->setVariables(['name' => esc_html($name), 'date' => esc_html($date)])
    ->send();
```

`{{name}}` placeholders are replaced literally (a value with `$1` or `\0` stays as typed) and **not escaped**:
escape every value before `setVariables()`. A part of the template that only makes sense with a value goes
between optional-block markers, and is removed when that variable is unset or empty:

```html
<!--if:date--><p>Your date: {{date}}</p><!--/if:date-->
```

When the variable has a value the block stays, markers included (HTML comments, invisible in mail clients).
Differently named blocks may nest.

A row that repeats goes between repeat markers, and its variable is a list of rows, each with its own values:

```html
<!--repeat:guest--><tr><td>{{name}}<!--if:note--> · {{note}}<!--/if:note--></td></tr><!--/repeat:guest-->
```

```php
->setVariables(['guest' => [['name' => esc_html('Ana'), 'note' => ''], ['name' => esc_html('Luis'), 'note' => esc_html('+2')]]])
```

The block is written once per row, filled with that row's values (the template's other variables still apply),
with each row's optional blocks resolved, and the markers dropped. An empty list removes it. Escape row values
too.

### Transport (Emailit)

`TAW\Support\EmailConfig::useEmailit()` routes **all** `wp_mail()` calls — form submissions, password resets, WooCommerce order emails, anything else in WordPress that goes through `wp_mail()` — through [Emailit](https://emailit.com)'s API instead of the site's default mail transport (usually PHP's `mail()`, which is unreliable for deliverability on most hosts).

**Opt-in per site**, gated on a `defined('EMAILIT_API_KEY')` check — a true no-op on any site that doesn't define the constant:

```php
// In the theme's inc/customizations.php, before Theme::boot():
use TAW\Support\EmailConfig;

if (defined('EMAILIT_API_KEY')) {
    EmailConfig::useEmailit(
        apiKey:   EMAILIT_API_KEY,
        from:     defined('EMAILIT_FROM_EMAIL') ? EMAILIT_FROM_EMAIL : get_bloginfo('admin_email'),
        fromName: defined('EMAILIT_FROM_NAME') ? EMAILIT_FROM_NAME : '',
    );
}
```

Requires the official SDK (not bundled by default — this is a paid, per-client add-on, not every site needs it):

```bash
composer require emailit/emailit-php
```

`EMAILIT_API_KEY` (and optionally `EMAILIT_FROM_EMAIL` / `EMAILIT_FROM_NAME`) belong in that site's `wp-config.php` as constants — they're site-specific secrets, never commit them into the theme repo.

If the SDK isn't installed, the API key is empty, or the Emailit API call throws for any reason, `EmailConfig` falls back to normal `wp_mail()` transparently (logging the failure via `error_log()`) rather than silently dropping the email.

What carries over from `wp_mail()`: the recipients, subject and body (HTML with a plain-text part when a `Content-Type: text/html` header is set), the `Reply-To`, `Cc` and `Bcc` headers, and attachments (sent base64; a string key in the attachments array is the file name shown). A `From` header is ignored: mail goes out from the address passed to `useEmailit()`, which must be on the domain verified in Emailit. If an attachment can't be read, that email goes through `wp_mail()` instead, so nothing is sent without it.

---

## Visual Editor

Inline admin editing on the frontend. **Opt-in** — must be explicitly enabled per theme:

```php
// In inc/customizations.php (not functions.php, which is framework-owned in
// taw-theme scaffolds using Theme::bootstrapFullSite()) — must run before
// Theme::boot(), which bootstrapFullSite() guarantees by loading
// customizations.php first.
use TAW\Core\Editor\VisualEditor;
VisualEditor::enable();
```

Once enabled, activate via **Edit Visually** in the admin bar or append `?taw_visual_edit=1` (requires `edit_posts`).

**What works automatically (no template changes needed):**
- All MetaBlock sections are wrapped in a clickable container (`data-taw-block-section`) showing hover/active outlines
- Clicking a section on the page opens its fields in the panel
- Typing in a panel text field updates the matching text on the page in real time (content-matching heuristic — works when the field value appears as a discrete text node)
- The panel shows only the blocks queued for the current page (via `BlockRegistry::queue()`)

All registered metabox fields appear in the editor panel automatically. Set `'editor' => false` on a field to exclude it.

Changes saved via `POST /wp-json/taw/v1/visual-editor/save` using the same sanitization pipeline as metaboxes.

**Optional template annotations** (for precise inline editing):

```php
// Wrap a value so it's directly clickable on the page
<?= Editor::field($data['headline'], 'hero', 'headline', 'h2') ?>

// Add attrs to an existing element (e.g. <img>)
<img <?= Editor::attrs('hero', 'hero_image') ?> src="...">
```

Annotations give the editor a direct DOM reference, making live updates exact and enabling "Edit inline on page" mode. Without them, the panel still shows and saves all fields, and live preview works via content matching.

---

## TAW Lens

A dev-only tool for classic TAW themes (since v1.101.0): point at anything on the site's frontend and tell
Claude what to change, or edit its text in place (umbrella ADR-0006, taw-core ADR-0020; #221). Turn it on
under TAW Settings → Developer Tools → **Enable Lens**, with the theme's Vite dev server running. What it does:
- **the panel:** docked on either edge and pushing the page, or a floating sheet you drag by its header and
  drop on an edge to dock it, or hidden behind a small tab; light and dark themes that follow the system
  unless you pick one;
- **picking:** the Pick button (Esc stops), then click an element to select it, shift-click to add more.
  Links and buttons don't fire while picking;
- **the inspect card:** what TAW knows about the selection and how to change it by hand. A field's value and
  its wp-admin screen; template text with its lines and "Open in editor" at that line; a block's files and
  fields;
- **the structure tree:** the page → template parts and blocks → the fields and template text each put on the
  page. Hover a row to ring its element, click to select, arrow keys to move;
- **the rings:** drawn over the page, never on the element. Ink or white, whichever contrasts more with what's
  actually behind the element (its background colour, gradient or image pixels), with a halo of the other;
- **the chat:** tell Claude what to change. The message goes with what's selected, described from the source
  map (the field and where it's stored, or the file and line). Replies stream in; Claude's tool work shows as
  one quiet activity line ("Read 3 files in `Blocks/Hero/`", Details for every step); a change your Claude
  settings would ask about shows as a card with its diff, **Apply** or **Skip**. **Stop** ends a turn;
- **conversations** (v1.102.0, ADR-0021): the header names the conversation (its first message); its menu has
  **New chat** and the recent conversations for this theme, each with when it was last active and how many
  changes it made. New chat asks nothing: the conversation you leave stays in the menu. Reopening one (or
  `taw lens --resume`) replays it in the panel, under "Earlier · …" and "Resumed …" dividers: approvals show
  their outcome, earlier field saves have no Undo, and chips sent from another page are dashed. Switching is
  off while Claude works or an approval waits. Each conversation is kept in the theme's ignored
  `.taw/lens/conversations/` (the newest 50); Lens never reads Claude Code's own session files;
- **editing text in place:** **Edit here** on the inspect card, or double-click a selected element, and type
  on the page; the panel shows the change as a before/after line, **Save** (Enter) and **Cancel** (Esc).
  - A **text field** (text, long text, a repeater row's sub-field) saves straight away, as plain text (paste is
    stripped), and the panel says "Saved to `hero_title`" with **Undo**. It needs no `taw lens`.
  - A **rich-text field** (wysiwyg) gets a toolbar with only the formats that field allows (bold, italic,
    link, and lists unless its `blocks` leave them out); ⌘B ⌘I ⌘K work on the page, ⌘Enter saves. A link
    gets a row for its address, with this site's pages suggested. It saves in the classic editor's format
    (paragraphs as blank lines, through WordPress's own `removep()`), the same as wp-admin.
  - **Template text** is never saved by Lens: Save sends it to Claude as a message ("Sent from an edit on
    the page"), and you apply or skip the diff as usual. Skipped, the page shows the old text again.

  Lens only edits what the page shows exactly as stored, in an element holding nothing else. Otherwise
  **Edit here** says why and where to change it (wp-admin, or Claude): images and headings in a rich-text
  field, a long text with line breaks, text that shares its element with other markup, `'sanitize' => 'code'`
  fields.

**Starting the chat: `taw lens`.** Run it in the theme folder and leave it running; an open Lens panel
connects on its own (it shows `taw lens` with a Copy button until then). Ctrl-C stops it.

```bash
taw lens                          # start a conversation
taw lens --resume                 # continue the last one in the panel too (or --resume=<session id>)
taw lens --check                  # what it would use: Node, Claude Code, the site's address
taw lens --prompt                 # the instructions Claude gets (also the guide to doing it by hand)
taw lens --permission-mode=default --model=sonnet --origin=https://acme.test
```

It needs Node 20+ and Claude Code 2.1.319+ (`claude update`), and runs **your own** `claude` CLI in the theme
folder: your login, your settings and your permission mode (in auto mode, fewer changes ask first;
`--permission-mode=default` makes every change ask in the panel for that session). Your MCP servers are
never loaded (`--strict-mcp-config`), and the agent gets only `Read`, `Glob`, `Grep`, `Edit`, `Write`, `Bash`,
`Skill` and `TodoWrite`. The site's address comes from Local's site list (also when the theme is a symlink
into a site); elsewhere pass `--origin`.

How it fits together (umbrella ADR-0006 § 8):
- **The bridge** is `resources/lens-bridge/bridge.mjs` (Node, no dependencies), started by `TAW\CLI\LensCommand`.
  It drives the CLI over its stream-json protocol (approvals are `can_use_tool` requests; Stop is `interrupt`),
  listens on **127.0.0.1 only**, and answers only the site's origin, a `Host` naming the loopback address
  (against DNS rebinding) and its per-run token. A page that connects or reloads gets the session so far.
- **The run file** `<theme>/.taw/lens/bridge.json` (owner-only, in a folder that git-ignores itself) holds the
  bridge's port and token; `.taw/lens/last-session` keeps the session for `--resume`. One bridge per theme.
- **Fields edited on the page** are saved by `POST /wp-json/taw/v1/lens/field` (`TAW\Core\Lens\FieldWriter`),
  under the same gate plus the object's own capability (`edit_post`, `edit_term`, `edit_user`, or
  `manage_options` for an options page), through the same write as `taw fields:set` and an admin save.
  The page sends the value it showed; if the field changed since, nothing is written (409). The answer
  carries the old value for Undo (`null`: nothing was stored, the page showed the default). Each save is
  logged as `lens.field_saved`.
- **The page finds it** through `GET /wp-json/taw/v1/lens/bridge` (`Lens::bridgeRoute()`, `TAW\Core\Lens\Bridge`):
  registered only while Enable Lens is on, answered only under the gate (logged in, `edit_theme_options`, dev
  server), never cached. While no bridge runs, the page asks again every 3 seconds.
- **Theme busy** (warn, don't block): while another Claude Code session works in the theme folder (a terminal
  included; found by its command line and working folder), the panel says so and the bridge refuses every
  file write and command through a PreToolUse hook, even ones your settings allow. Picking and asking still
  work; **Take over** (asked twice) lets Lens write again until a new session starts. macOS and Linux.
- In Chrome, a `.local` site that resolves to 127.0.0.1 talks to the bridge with no Local Network Access
  prompt (checked in Chrome 156).
- `tests/js/lens-bridge-contract.test.mjs` checks the protocol against your installed CLI (it spends a few
  cents): `TAW_LENS_CONTRACT=1 node --test tests/js/lens-bridge-contract.test.mjs`.

**The gate.** `TAW\Core\Lens\Lens` (wired by `Theme::boot()`, never by `Boot::data()`) prints nothing unless
all of these hold, so Lens never reaches production and the page is byte-identical with it off:
- the theme's Vite dev server is running (`ViteLoader::isDevServerRunning()`, the same check as CSS Studio);
- **TAW Settings → Developer Tools → Enable Lens** is ticked (option `lens_enabled`, in the theme's
  `inc/options.php`; the `1.101.0/lens-toggle` migration adds it to existing sites);
- the user is logged in and can `edit_theme_options`;
- it's a frontend request (not wp-admin, admin-ajax or the Customizer preview).

**The source map** (`TAW\Core\Lens\SourceMap`, fed by `ClassicAdapter`; under the same gate) tells Lens,
and later Claude, what rendered each element, with no template changes:
- `<!--taw-lens:N-->` … `<!--/taw-lens:N-->` comments around every block render (`MetaBlock`/`Block::render()`)
  and template part (`wp_before_load_template`);
- every value read while each one rendered: TAW fields (with the field's default when nothing is saved), TAW
  options, the site title and tagline, post titles, menu items;
- each template's own text with its line numbers;
- one `<script type="application/json" id="taw-lens-map">` in the footer with all of it.

The page script matches an element's text against its block's reads and text first, then its parents'. Equal
candidates in one block are shown as **ambiguous**, all of them: Lens never guesses. Text made of template text
around values is **mixed**, with its pieces.

**Open in editor** follows `vscode://file/{path}:{line}` by default. To use another editor, set the
`taw_lens_editor_url` filter, e.g. `cursor://file/{path}:{line}` or `phpstorm://open?file={path}&line={line}`.

**What it adds to the page.** One `<taw-lens>` element at the end of `<html>` whose shadow root holds the
whole panel (its own Preact, its own styles; the site's CSS doesn't reach it and its CSS doesn't reach the
site), and, while docked, one `<style id="taw-lens-push">` that gives `<html>` a 400px margin on that side.
While picking, one `<style id="taw-lens-pick">` sets the crosshair cursor. While editing in place, the one
element being edited gets `contenteditable` and a `data-taw-lens-editing` attribute, and one
`<style id="taw-lens-editing">` hides the browser's focus outline on it; all three go when the edit ends.
Nothing else: the chat talks to
127.0.0.1 from the panel, and only while `taw lens` runs.
Layout, side, sheet position and theme are remembered per browser (`localStorage`, key `taw-lens:prefs`).

**Building it.** The page script is `resources/lens/` (Preact + TypeScript, `npm run check`), built into the
committed `assets/lens/` like the data panel. `npm run dev` there (port 5176) takes over through
`assets/lens/hot`.

## REST Endpoints

| Method | Endpoint | Purpose |
|--------|----------|---------|
| `POST` | `/taw/v1/visual-editor/save`   | Save visual editor changes |
| `GET`  | `/taw/v1/visual-editor/fields` | Load all registered fields + current values for the editor panel |
| `GET`  | `/taw/v1/search-posts`         | Post search for `post_select` fields |
| `GET`  | `/taw/v1/lens/bridge`          | TAW Lens: the running bridge's address and token (only while Enable Lens is on; dev server, `edit_theme_options`) |
| `POST` | `/taw/v1/lens/field`           | TAW Lens: save one field edited on the page (same gate, plus the object's own capability; 409 when it changed since the page loaded) |
| `GET`  | `/taw/v1/icons`                | Lucide icon search for the `icon` field type — only registered when `Lucide::enable()` was called |
| `POST` | `/taw/v1/chat`                 | Hybrid-RAG chatbot — see [Sovereign Hybrid-RAG Chatbot](#sovereign-hybrid-rag-chatbot). Public by default, rate-limited |
| `GET`  | `/taw/v1/bible/books`          | Bible reader — see [Bible Reader Corpus](#bible-reader-corpus). Opt-in, rate-limited |
| `GET`  | `/taw/v1/bible/books/{slug}/chapters/{n}` | Bible reader — one chapter's verses/sections/notes |
| `GET`  | `/taw/v1/bible/search`         | Bible reader — FTS5 search over verses or notes |

Cross-origin access to these routes (and to `admin-ajax.php?action=taw_form_*`) is opt-in and off by default — see [Static Export & Headless CORS](#static-export--headless-cors).

---

## Logging

`TAW\Core\Log\Logger` is the framework's structured log facade — a single, queryable replacement for the ad-hoc `error_log('[TAW …] …')` calls the codebase used to scatter around. It's always on, no `enable()` call.

```php
use TAW\Core\Log\Logger;

Logger::error('mail.emailit_send_failed', 'Emailit send failed — falling back to wp_mail().', [
    'exception' => $e::class,
    'error'     => $e->getMessage(),
]);

// Level helpers: debug() info() notice() warning() error() critical()
// (PSR-3 minus alert/emergency). Logger::log($level, $code, $message, $context) is the generic form.
```

Every entry carries **both** a human sentence (`message`) and a machine-stable, dot-namespaced `code` (`subsystem.event` — `form.email_delivery_failed`, `svg.sanitizer_library_missing`, …) plus a `context` array of the concrete values. The `code` is the contract an AI agent or the [TAW Hub](https://github.com/Relmaur/taw-hub) filters on; treat shipped codes as stable, add new ones freely.

**Two sinks by default:**

| Sink | Destination | For |
|---|---|---|
| `ErrorLogSink` | PHP `error_log()` — one line: `[TAW] [ERROR] mail.emailit_send_failed: … {"context":"json"}` | humans; whatever already tails the error log |
| `JsonlFileSink` | `wp-content/taw-logs/taw.log.jsonl` — one JSON object per line, size-rotated (~5 MB × 3) | machines: `taw log:tail`, and the `taw-hub-companion` `/logs` route |

The log directory sits in `wp-content/` (not the public `uploads/`) and is seeded with a deny-all `.htaccess` + `index.php` on first write. Two filters: `taw_core_log_sinks` (swap/add destinations) and `taw_core_log_entry` (enrich every entry — e.g. tag it with a site id — without `taw/core` knowing what's listening). `Logger::setSinks()` overrides them outright, mainly for tests.

`TAW\Core\Log\LogReader` reads the JSONL file back (level / `code`-prefix / `since` filters); it's the shared building block behind `taw log:tail` and the Hub route.

---

## SVG Support

```php
use TAW\Helpers\Svg;

Svg::register();                                    // Enable SVG uploads (call once at boot)
Svg::render($attachment_id);                        // <img> tag — safest for user uploads
Svg::inline($attachment_id, ['class' => 'icon']);   // Inline SVG — allows CSS styling
$url = Svg::url($attachment_id);
```

Sanitized on upload via `enshrined/svg-sanitize`. Sub-sizes are not generated.

---

## Icon System

Lucide's full icon set (~1,750 icons, [lucide.dev](https://lucide.dev)) is vendored locally into this package (`resources/icons/lucide/` + `resources/icons/lucide-index.json`, populated by `php bin/taw icons:sync`) — the admin picker never makes a network call.

**Opt-in.** The `icon` field type and its wp-admin picker only work once enabled, in the theme's `inc/customizations.php`, before `Theme::boot()`:

```php
TAW\Core\Icons\Lucide::enable();
```

Without it, an `'type' => 'icon'` field renders an inline notice instead of the picker, telling you to call `enable()`.

Block themes that boot only the data layer call it before `Boot::data()` runs (it does at `after_setup_theme` priority 0 in TAW Gutenberg), for example in `functions.php` or a site plugin. Since v1.51.1, `Boot::data()` registers the picker's search endpoint too, so the metabox picker and the [data panel](#data-panel-fields-in-a-block-editor-sidebar-v1510) work there without `Theme::boot()`.

Once enabled, use it like any other Metabox/OptionsPage field:

```php
['id' => 'feature_icon', 'label' => 'Icon', 'type' => 'icon']
```

The stored value is a bare icon name (e.g. `'house'`), sanitized with `sanitize_key()`. Render it in a template with `Lucide::render()` — this part needs **no** `enable()` call, same relationship as `Svg::register()` (upload support) vs `Svg::inline()`/`Svg::render()` (template output):

```php
use TAW\Core\Icons\Lucide;

echo Lucide::render('house', ['class' => 'w-5 h-5', 'title' => 'Home']);
```

Icons are Lucide's raw `stroke="currentColor"` SVGs, so CSS/Tailwind text-color utilities control their color for free. `Lucide::render()` returns `''` for an unknown or malformed icon name — safe to echo unconditionally.

---

## Performance

Performance hooks are registered by `Theme::boot()` / `Theme::bootstrapFullSite()` — **not** by
`Boot::data()`, and (since v1.42.0) no longer by merely loading the Composer autoloader. A consumer
that relied on the old load-time registration without ever calling `boot()` can restore it with
`define('TAW_PERFORMANCE_AUTOLOAD', true);` in `wp-config.php`.

```php
use TAW\Support\Performance;

Performance::configure([
    'remove_bloat'               => true,   // Gutenberg/FSE CSS in non-block themes
    'remove_emoji'               => true,   // ~20KB emoji detection scripts
    'remove_meta_tags'           => true,   // generator, wlw, rsd tags
    'preconnect_origins'         => ['https://fonts.googleapis.com', 'https://fonts.gstatic.com'],
    'preload_fonts'              => [get_theme_file_uri('resources/fonts/Inter.woff2')],
    'preload_images'             => [[$hero_id, 'full']],
    'font_cache_htaccess'        => true,   // root .htaccess: fonts only, Apache
    'build_asset_cache_htaccess' => true,   // scoped .htaccess: whole dist/assets dir, Apache
    'modern_image_formats'       => true,   // new uploads generate as AVIF/WebP, core-only
]);
```

Also accepted as the `'performance'` key in `Theme::boot([...])`.

### Static-asset cache headers

Two independent, Apache-only `.htaccess`-injection mechanisms run once on `after_switch_theme`:

- **`font_cache_htaccess`** — writes a fonts-only `Cache-Control: immutable` block into the **site root** `.htaccess`, matched by extension (`woff2|woff|ttf|otf|eot`).
- **`build_asset_cache_htaccess`** — writes an unconditional `Cache-Control: immutable` block into a **`.htaccess` scoped to Vite's own `{dist}/assets/` directory** (JS, CSS, fonts, everything Vite emits). Scoped by directory rather than matched by extension in the root file on purpose: every file in that directory is content-hashed by Vite, so `immutable` is provably safe there — `wp-content/uploads/` images share the same extensions but are **not** hashed, so a root-level extension match would risk serving a stale image after a re-upload. This key is independent of `font_cache_htaccess`; both can run without conflict.

Both no-op silently if the relevant directory/file isn't writable, and `build_asset_cache_htaccess` also no-ops if the build hasn't run yet (`npm run build`) — it simply does nothing until the directory exists, no error state.

**Neither does anything on nginx** — `.htaccess` is an Apache-only mechanism, and a PHP process has no equivalent way to write nginx's own config. When `build_asset_cache_htaccess` is enabled and the site is detected running behind nginx (`$_SERVER['SERVER_SOFTWARE']`), a dismissible `wp-admin` notice shows the logged-in admin the exact block to paste into their server config, with this site's real theme/build path filled in:

```nginx
location ^~ /wp-content/themes/your-theme/public/build/assets/ {
    expires 1y;
    add_header Cache-Control "public, immutable";
}
```

### Modern image formats (AVIF/WebP)

`modern_image_formats` hooks WordPress core's own `image_editor_output_format` filter (added 5.8 —
not a plugin) so newly-uploaded JPEG/PNG images generate their subsizes as AVIF, falling back to
WebP, checked at runtime via `wp_image_editor_supports()` — never assumed. Does nothing at all on a
host whose image library (Imagick/GD) can't actually encode either format.

This is a **replace**, not a dual-format generation — core has no built-in mechanism to save both
the original format and a modern-format sibling side by side, so the resulting files simply *are*
AVIF/WebP. `wp_get_attachment_image_src()`, `srcset`, and everything built on them — including
`TAW\Helpers\Image::render()` — pick this up automatically with **no template changes required**.

**Except link previews** (v1.95.0): Facebook, WhatsApp, LinkedIn and X don't read AVIF for `og:image` /
`twitter:image`. `TAW\Core\Seo\SocialImage::url($id)` returns the original upload (WordPress keeps it as the
"original image" when it converts the format) when the served file isn't JPEG/PNG/GIF, if the original is at most
5 MB. `SeoMeta` uses it, and `SocialImage::register()` (from `Theme::boot()`) hooks the same swap into Yoast
(`wpseo_opengraph_image`, `wpseo_twitter_image`, and `wpseo_opengraph_image_type`), Rank Math
(`rank_math/opengraph/{facebook,twitter}/image`) and SmartCrawl (`smartcrawl_get_{opengraph,twitter}_images`).
`add_filter('taw_social_image_original', '__return_false')` turns it off. A block theme calls
`SocialImage::register()` itself.
No `<picture>`-based fallback is needed either: AVIF/WebP support has been universal in shipping
browsers for years.

Only affects sizes generated going forward (new uploads, or a `Regenerate Thumbnails`-style
regeneration) — existing media library files are untouched until regenerated. Animated GIFs are
never in scope (the filter only ever sees `image/jpeg`/`image/png`).

---

## Menus

```php
use TAW\Core\Menu\Menu;

$menu = new Menu('primary-navigation');
foreach ($menu->items() as $item) {
    echo $item->label();
    echo $item->url();
    foreach ($item->children() as $child) { /* ... */ }
}
```

---

## TAW Media

Nestable Media Library folders, built on a single hierarchical taxonomy (`taw_media_folder`) registered on `attachment` with `show_in_rest => true`. That one flag is what gives the admin UI, for free, from WordPress core itself — no custom REST endpoint exists for this feature:

- full folder (term) CRUD, including re-nesting via `parent`, at `wp/v2/taw_media_folder`
- a `taw_media_folder` param on the existing `wp/v2/media` route, for filtering and for reassigning a file's folder, and the same route's own multipart upload support for direct-to-folder uploads

**Opt-in**, same pattern as everything else here:

```php
TAW\Core\Media\MediaFolders::enable();
```

`taw-theme`'s own `inc/customizations.php` scaffold calls this by default, so it ships active on every new taw-theme site — remove the line there if a given site doesn't need it. Folder management needs only the `upload_files` capability, not `manage_options`.

Three admin surfaces:

- **Media → TAW Media** — a dedicated, full Alpine.js app: a folder tree (create/rename/delete/drag-to-reparent), a breadcrumb, folder cards for navigating into subfolders from the grid pane, direct drag-and-drop file upload straight into the currently open folder, and multi-select with bulk move/delete. Including an "Unfiled" pseudo-folder for attachments with no folder assigned. Entirely our own markup/JS/REST calls — no WordPress core Grid-view (Backbone) internals are touched here.
- The classic Media Library **List view** (`upload.php?mode=list`) — a folder filter dropdown, a "Folder" column, and a "Move to folder…" bulk action, for anyone who prefers browsing there.
- The default Media Library **Grid view** (`upload.php`) — a FileBird-style sidebar (Alpine.js) with the same folder tree and full CRUD, bolted onto WordPress core's own thumbnail grid. Clicking a folder filters the grid live, via an `ajax_query_attachments_args` filter plus a narrow JS bridge that sets props on `wp.media`'s existing Backbone query object (`wp.media.frame.state().get('library').props`) — the same technique folder plugins like FileBird use, not a Backbone *view* override. Selecting a folder here stays in sync with the List view's dropdown filter (and vice versa) via the same `taw_media_folder` query param, so switching view modes doesn't lose your place. Thumbnails in the grid (single or multi-selected) are draggable directly onto a folder row or folder card to file them — a `dragstart`/drop-target bridge on top of WP core's own Backbone attachment views, not a fork of them — and internal drags are prevented from triggering WP core's own "drop files to upload" overlay (which otherwise fires on any drag reaching it, regardless of what's being dragged). Two independent sort controls, each remembered per-browser (`localStorage`): the folder tree sorts by name or creation order (oldest/newest), and the file grid sorts by name, upload date, or file size (largest/smallest) — file-size sorting reads a dedicated `_taw_media_filesize` postmeta value (backfilled once for pre-existing attachments the first time it's used, since WP core only stores file size nested inside a serialized metadata array that SQL can't `ORDER BY`).

A folder's place in the tree is its only "category" — one folder per attachment (`wp_set_object_terms()`), no separate tagging layer.

---

## Security / Hardening

`TAW\Core\Security\Hardening` collects opinionated hardening helpers. Unlike the opt-in subsystems above, these are **wired into `Theme::boot()` by default** — they are auth-gated, their failure mode is minimal, and each carries an `apply_filters()` escape hatch so a headless or integration site can restore stock WordPress behaviour without editing framework code.

### `Hardening::hideUsersEndpoint()` — user-enumeration lockdown

Removes the public `/wp/v2/users` REST collection and the single-user `/wp/v2/users/(?P<id>[\d]+)` route for **anonymous** requests. `/wp/v2/users/me` and every logged-in request are left untouched.

```php
// Already called for you by Theme::boot(). To opt a site back out,
// in inc/customizations.php (or a plugin):
add_filter('taw_security_hide_users_endpoint', '__return_false');
```

**Why filter at `rest_endpoints` and not match a URL.** The filter runs at REST dispatch — *after* the request has been resolved to a route — so it closes every routing form at once:

- `/wp-json/wp/v2/users` — the canonical path form.
- `/?rest_route=/wp/v2/users` — the **query-routed** form. Host WAF anti-enumeration rules and "hide users endpoint" plugins routinely match only the `/wp-json/` path prefix and miss this one, which still returns `200` and leaks `id`, `name`, and the author `slug` (≈ the login name) for every user on the site.
- `/batch/v1` sub-requests that wrap a `/wp/v2/users` call.

**Why it's gated on `is_user_logged_in()` rather than a capability.** Enumeration is an anonymous-attacker threat. The block editor's author selector fetches `/wp/v2/users?who=authors` for Editors too, who lack the `list_users` capability — gating on authentication keeps that (and the mobile apps, Jetpack, etc.) working while still closing the hole for logged-out visitors. `/wp/v2/users/me` already `401`s without a valid login, so it is not an enumeration vector and stays available to everyone.

The classic `?author=N` → `/author/{slug}/` redirect probe is **not** handled here — it's site policy (it also kills author-archive query URLs) and overlaps with security-plugin behaviour, so it lives in `taw-theme`'s scaffold `inc/security.php`, not in the framework.

### `ClientIp::get()` — the visitor's address, unspoofable (v1.81.0)

Every per-IP limit (forms, page passwords, the corpus endpoints, the chatbot) and the IP stored with form submissions use `TAW\Core\Security\ClientIp::get()`, via `SubmissionsHandler::getUserIp()`. Forwarding headers are ordinary request headers any client can set, so it returns `REMOTE_ADDR` (the TCP peer). Only when that peer is a **trusted proxy** does it read `CF-Connecting-IP`, then `X-Forwarded-For` from the right (the first hop that isn't itself a trusted proxy), then `X-Real-IP`.

Private and loopback ranges (`10/8`, `172.16/12`, `192.168/16`, `127/8`, `::1`, `fc00::/7`) are trusted out of the box: a request can only arrive from one through the site's own infrastructure. A public proxy such as Cloudflare must be declared, or every visitor shares one rate-limit bucket:

```php
// wp-config.php: IPs or CIDR ranges, comma-separated
define('TAW_TRUSTED_PROXIES', '173.245.48.0/20, 103.21.244.0/22');

// or in code; the filter receives the whole list, private ranges included
add_filter('taw_trusted_proxies', fn (array $proxies): array => [...$proxies, '203.0.113.10']);
```

To check a host, open **TAW Chatbot → Usage**, or compare `ClientIp::get()` with your own public IP. "Resolved" should be your address, not the host's proxy.

Before v1.81.0, `X-Forwarded-For` was trusted from any client.

---

## CLI

The `taw` tool ships with taw/core as **`vendor/bin/taw`** (v1.90.0, `TAW\CLI\Application`): its commands
update with `composer update taw/core`. A theme's `bin/taw` hands over to it, so `php bin/taw …` and
`vendor/bin/taw …` are the same. On a Mac, type `taw <command>` in the theme folder or any folder under it:
`taw` comes with taw-fleet (`brew install Relmaur/tap/taw-fleet`, 1.17.0+) and runs that theme's own
`vendor/bin/taw` with the Local site's PHP and MySQL socket. It is never a copy of taw/core, so each site
keeps its own version. From another folder, name the theme: `taw @<site> <command>` (`@<site>/<theme>` when a
site has two TAW themes). Where `taw` isn't installed (CI, another machine), `vendor/bin/taw` is the same
command, run from the theme folder. The examples below use `taw`. A classic theme gets every command below; a block theme
(`theme.json` + `templates/`) gets `schema:validate`, `skills:sync`, `policy`, `docs:sync`, `upgrade`, `update` and `studio:pages`. **Your own commands** go through
`TAW\CLI\CommandRegistry`, from a file the theme's `composer.json` autoloads (never `bin/`, which the
scaffold owns):

```php
TAW\CLI\CommandRegistry::add(fn (string $themeDir) => new App\Cli\ReportCommand($themeDir));
```

A registered command can't take a core command's name. `$TAW_THEME_DIR` points the tool at another theme.

### Themes compiled by TAW Studio

`TAW\Core\Studio` holds what the generated blocks call ([ADR-0022](docs/adr/0022-taw-studio-runtime.md)). It isn't meant
for blocks written by hand, and does nothing in a theme without `src/studio/site.json`.

In a classic theme a component also works in a template written by hand:

```php
<?= TAW\Core\Studio\Component::render('taw-theme/studio-hero', ['heading' => 'Hello']) ?>
```

A page template like `page-about.html` or `page-about.php` shows only when the site has a page at `/about/`. The admin says which pages are
missing, with a button that creates them. From a terminal:

```bash
taw studio:pages             # which are missing
taw studio:pages --create    # create and publish them
```

### Update policy (`taw.json`, v1.91.0)

A theme's `taw.json` (site-owned, never synced) says what an update changes on its own. Every setting is
optional; the defaults are shown. Schema: `resources/schema/taw-json-1.0.json` (`TAW\Update\Policy`
mirrors it; `PolicyTest` keeps them in sync).

```json
{
  "$schema": "./vendor/taw/core/resources/schema/taw-json-1.0.json",
  "update": {
    "core": "minor",
    "scaffold": "auto",
    "manifests": "add+bump",
    "docs": "framework-sections",
    "checks": ["lint", "phpstan", "test", "build"],
    "deliver": "pr"
  }
}
```

| Setting | Values |
|---|---|
| `core` | `patch` (1.90.x only), `minor` (every 1.x), `pinned:<version>` |
| `scaffold` | `auto` (replace framework-owned files), `off` |
| `manifests` | `add+bump` (what a new taw/core needs; never removals), `off` |
| `docs` | `framework-sections` (the framework's part of the agent docs comes from taw/core: unedited copies become short files that import or point to it), `off` |
| `checks` | any of `lint`, `phpstan`, `test`, `build`, `smoke` (needs the site running) |
| `deliver` | `pr` (a pull request to merge), `pr+merge` (merged when checks pass; deploys), `branch` |
| `remote` | the git remote the update is pushed to, default `origin`; its pull request opens on that remote's GitHub repository (v1.92.0: for a site that deploys from an agency's organization while `origin` is a copy) |

`taw policy` shows it in words (`--json` for tools, `--init` writes a starter file). An invalid
file is listed with its errors, and updates refuse to run until it's fixed: never half-applied.
`taw update` follows every setting; the migrations follow `scaffold` and `docs` wherever they run
(v1.91.1). The weekly `theme-framework-sync.yml` doesn't read `taw.json` yet.

### One-step update (`taw update`, v1.91.0)

`taw update` is the whole update of a theme, as its `taw.json` says, with no questions
(`TAW\Update\Updater`): preflight (valid policy, clean git tree, no earlier update waiting) → a branch
`taw/update-<date>` → `composer update taw/core` within the range (`--with taw/core:~x.y.z` for `patch`,
`composer require` for a pin), with `taw/hub-companion` when the theme's lock has it (v1.108.0) → framework files (`sync --apply`, `--apply-manifests`, then Composer for the
packages those added) → migrations → checks (`lint`, `phpstan`, `test`, `build`; one that can't run here, like
`smoke` or a build without `node_modules`, is marked "not run here", never passed) → commit → deliver
(`branch`, `pr`, or `pr+merge` via GitHub auto-merge). Every step after Composer runs through the new
`vendor/bin/taw` in its own process. A failure stops at a commit on the branch, never a push; the report
`.taw/update-report.md` (also the pull request's description) has what failed, the runbook for that kind of
failure (`resources/runbooks/`), verify, finish and undo: the guide a person follows and the prompt "Fix with
Claude" receives (umbrella ADR-0004). Its next or finish steps end with "clear the page cache once the deploy has
finished" (v1.95.1): a cache cleared while the deploy runs is rebuilt from the old code. `--plan`, `--no-deliver`, `--json`, `--composer="php composer.phar"` (quote a
part with spaces: `--composer='"/path with spaces/php" /path/composer.phar'`, v1.91.1). It prints a line as each
step starts and ends (on stderr with `--json`, so stdout stays one JSON document; taw-fleet shows them live). The
versions it reports come from `composer.lock` (what git has), so `vendor/` may already hold a newer taw/core
(v1.91.2): that's how taw-fleet updates a theme on taw/core < 1.91 in one step.

### Migrations (`taw upgrade`, v1.91.0)

What a taw/core release changes in a theme, it does by code: after `composer update taw/core`, run
`taw upgrade --apply`. Each migration (`TAW\Update\Migration`, id `<version>/<slug>`) finds its own
work, so running again does nothing, and leaves anything it shouldn't decide (a file the site edited) for
a person, with the steps. `taw upgrade` lists what's pending, `--explain <id>` (or `all`) says what
one does, why, how to do it by hand and how to undo it, `--json` is for tools. Extensions add their own
with `TAW\Update\Migrations::add()`. A migration that implements `TAW\Update\PolicyGated` names a `taw.json`
setting; while that setting is `off`, the migration is held back (listed, never run) in `upgrade`, `update`
and the Composer hook (v1.91.1): `site-skills` and `configs` follow `scaffold`, `agent-docs` follows `docs`.
The single-job commands do what you ask: `docs:sync [--apply] [--force]` converts the agent docs (only
copies identical to a scaffold version, `resources/agents/known.json`; `--force` replaces edited ones too)
and `configs:sync [--apply]` the Vite/PHPStan configs (`resources/configs/known.json`). `sync` reports both
and leaves them to these.

**`composer update` runs them**: a theme's `composer.json` lists
`"post-update-cmd": ["TAW\\CLI\\ComposerScripts::postUpdate"]` (both scaffolds do), so every `composer update` ends
with the pending migrations, quietly when there are none. Not on `composer install`. It never fails the
update; off with `TAW_NO_UPGRADE=1` or `"extra": {"taw": {"upgrade": false}}`.

### Theme CI (v1.91.0)

A theme's CI is two short stubs calling taw/core's shared workflows, so the checks update with taw/core:

```yaml
jobs:
  ci:
    uses: Relmaur/taw-core/.github/workflows/theme-ci.yml@v1
    with: { smoke: true, build: false } # classic theme; a block theme: php-versions: '["8.2", "8.4"]'
```

`theme-ci.yml` runs PHP lint, the MetaBlock `getData()` check (when there's `Blocks/`), phpstan and tests
(when composer.json has those scripts), `schema:validate` (when there's `taw-schema/`), the front-end
`npm run check` or `build` (input `build`), and the WordPress smoke test (input `smoke`). Its
`committed-files` job (v1.93.0) always runs: it fails when the repository holds a database dump, a content
snapshot (`.sync/`) or a credentials file (`remote.env`, `.env`, `wp-config.php`, a private key), on a pull
request in any of its commits. Since v1.94.0 the same check runs before each commit: `resources/git-hooks/pre-commit`
(`check-committed-files.sh --staged`), which the `1.94.0/pre-commit-hook` migration installs by pointing the
clone's `core.hooksPath` at `vendor/taw/core/resources/git-hooks` (never over a hooks setup of the site's own; the
clone's `.git/hooks/pre-commit` still runs). The CI job stays: `--no-verify` skips a hook, nothing skips CI.
`theme-framework-sync.yml` is the weekly update: bump taw/core, apply Tier 1, run the checks, open one
pull request. Each workflow's header lists the same steps as commands, for running them by hand.

### Theme deploy (v1.97.0)

Any host, two ways in: `theme-deploy.yml` (shared, `@v1`) ships the built theme after CI passes on the
default branch, by **SSH + rsync** into the theme's folder on the server (WPMUDev, WP Engine's SSH gateway,
Kinsta, SiteGround, Cloudways, a VPS…) or by **git push** to the host's remote (WP Engine's git push and other
git-deploy hosts). A theme opts in with the stub `resources/deploy/deploy.yml` (taw-fleet's `deploy setup` writes
it) and the repository's variables `DEPLOY_METHOD` (`rsync`|`git`), `DEPLOY_HOST`, `DEPLOY_PORT`, `DEPLOY_USER`,
`DEPLOY_PATH` (must end in `/themes/<name>`: rsync `--delete` stays inside the theme), `DEPLOY_GIT_REMOTE`,
`DEPLOY_GIT_BRANCH`, `DEPLOY_GIT_PATH`, `DEPLOY_KNOWN_HOSTS` (the server's host keys, pinned at setup: never
trusted on first use), and one secret, `DEPLOY_SSH_KEY` (loaded into ssh-agent, never on a command line). No
`DEPLOY_METHOD`, no deploy. The work is `resources/ci/deploy.sh`: it builds the payload (the theme minus `.git`,
`node_modules`, tests, `.claude`, `.taw`, the root `studio/` when it is a TAW Studio project, `.sync`, `.env*`, `*.md`,
dev configs, and the theme's own `.deployignore` patterns), **refuses** it when it holds a dump, a snapshot,
`.env`, `wp-config.php` or a private key (the `check-committed-files.sh` rules), then ships it.
`DEPLOY_DRY_RUN=1` builds and checks without shipping.
Themes with their own deploy workflow keep it.

```bash
taw make:block HeroSection --type=meta --group=sections
taw import:block path/to/block
taw export:block HeroSection
taw inspect --json                          # live registry: blocks, fields, forms
taw fields:get 42 hero_heading --json        # read a field's current value
taw fields:set 42 hero_heading "Welcome"     # write a field's value
taw fields:set 42 book_details.subtitle "…"  # qualified id (fieldset.field) or the meta key also work
taw fields:set options company_phone "555-1234"  # write a site-wide OptionsPage field instead
taw sync --json                              # check for framework drift (see below)
taw sync --apply                             # also write Tier 1 scaffold changes
taw sync --apply-manifests                   # also write the composer.json/package.json suggestions
taw skills:sync --apply                       # taw/core's site skills into .claude/skills/ (block themes too)
taw docs:sync --apply                         # agent docs → short files that import taw/core's (block themes too)
taw configs:sync --apply                      # vite.config.js/phpstan.neon → short files on taw/core's base
taw policy                                    # the site's update policy (taw.json) in words
taw upgrade --apply                           # the migrations this theme still needs
taw update                                    # the whole update, as taw.json says (see above)
taw export:static                            # static HTML export for edge hosting (see below)
taw export:static --dir=/path --prod-url=https://my-site.pages.dev
taw seo:extract 42 --output=.taw/seo-dump.json         # copy audit: extract text fields (see below)
taw seo:inject 42 --input=.taw/seo-optimized.json      # copy audit: write rewrites back
taw wp post list --post_type=page                      # WP-CLI passthrough, socket/--path auto-resolved (see below)
php bin/taw icons:sync                                          # re-vendor the Lucide icon set, run in taw-core itself (see Icon System)
taw log:tail --level=error --limit=100                  # read back the structured log (see Logging)
taw lens                                                # TAW Lens: start the chat bridge for this theme (see TAW Lens)
taw content:export --output=/tmp/site.json              # portable content snapshot (see Content Interchange)
taw content:import /tmp/site.json                       # dry-run diff; add --yes to apply (rollback snapshot written first)
taw content:diff a.json b.json --out=changes.json       # two snapshots → a change-set for content:import
taw content:reindex --post-type=post,page --batch=20    # backfill/refresh the RAG chatbot's WP-content vectors (see Sovereign Hybrid-RAG Chatbot)
taw content:reindex-kb kb-a1b2c3d4                      # re-run ingestion for one admin-uploaded RAG knowledge base
taw rag:usage --days=30                                 # the chatbot's metered spend vs its budgets (--uninstall drops the ledger)
taw corpus:install /path/to/bible.sqlite bible-straubinger.sqlite   # install a reference corpus (see Bible Reader Corpus)
taw corpus:export /path/to/bible.sqlite /path/to/bible-export.json  # portable export for a host with no pdo_sqlite
```

`make:block` generates the block folder, PHP class, template file, and Vite entry points.

`hub:install` and `hub:enroll` were retired with taw-hub (v1.77.0): they're hidden stubs that say what replaced them (registered again in v1.91.1; v1.90.0–v1.91.0 left them out). The companion now ships with the theme as an mu-plugin (composer `taw/hub-companion`, whose `mu-loader/taw-companion.php` the theme's deploy copies to `wp-content/mu-plugins/`), and [taw-fleet](https://github.com/Relmaur/taw-fleet) reads the sites through it (`taw-fleet live`).

`fields:get`/`fields:set` are the read/write halves of the same primitive `VisualEditorEndpoint` uses for its REST-driven saves — they resolve a field's type from the live `Metabox` registry (the post type's own fields first; a bare id that matches fields with two prefixes on that post type is refused, so pass the qualified id or the meta key), then dispatch to the matching type-aware getter/sanitizer (`Metabox::get_repeater()`, `sanitizeRepeaterRows()`, etc.), so a repeater, `post_select`, or `files` field is read/written in exactly the shape the admin form itself would produce, with the same sanitization rules (XSS-stripping, ID coercion, JSON re-encoding). `fields:set` takes `--file=path.json` for repeater/array-shaped values, to sidestep shell JSON-quoting, and `--dry-run` to preview the sanitized result without writing. Both commands boot WordPress, like `inspect` — field configs and post data only exist once WordPress is loaded, so they walk up from the theme directory to find `wp-load.php` via the shared `TAW\CLI\WpLoader` helper.

Pass the literal `options` in place of the post ID to target a site-wide `OptionsPage` field instead of a per-post `Metabox` field — the field is resolved via `OptionsPage::getFieldConfig()` (a bare-id lookup over `OptionsPage::getFieldRegistry()`) and written via `OptionsPage::writeOption()` (`update_option()`, sanitized the same way `writeMeta()` sanitizes a Metabox field — no `wp_slash()` first, since `update_option()` doesn't run the value through `wp_unslash()` the way `update_post_meta()` does). Everything else about the two commands — `--dry-run`, `--file`, `--json`, the per-type sanitize/decode rules — works identically for both scopes.

`sync` is the scriptable core of the `update-theme` Claude Code skill and the `.github/workflows/framework-sync.yml` CI workflow — it checks whether the installed `taw/core` version is behind the latest GitHub tag, and whether the project's Tier 1/Tier 2 `taw-theme` scaffold paths (defined once in `resources/update-manifest.json`, shipped with this package) differ from the canonical repo. Unlike every other command here, it deliberately does **not** boot WordPress — the checks don't need it, and CI runners won't have a WP+DB environment available. Tier 1 paths (nothing client-specific has ever lived there) can be applied directly with `--apply`; Tier 2 paths (docs/build config that can legitimately accumulate client-specific additions) are report-only for `--apply` — a person reviews them. The one exception is opt-in and limited: for `composer.json` and `package.json`, `sync` also computes rule-based suggestions (below), and `--apply-manifests` writes only those. It never touches `taw/core` itself either; run `composer update taw/core --with-dependencies` separately (without `-W`, a release that needs a newer dependency is a silent no-op).

The two skills directories (`.claude/skills/`, `.agents/skills/`) are Tier 1 but use `type: skills-dir` rather than `type: dir`: instead of `rsync -a --delete` (which would wipe a client's own agent skills — they have to live in the same directory the framework's do, since that's the only place the agent runtimes auto-discover skills), `sync` reconciles per skill folder. A skill present in the canonical repo is overwritten, unless the client's folder of that name says `owner: site` (then it's kept and reported as a `clash`, and the framework copy isn't installed; since v1.59.2); a skill present only in the client is kept or removed based on its `SKILL.md` YAML frontmatter — `owner: site` is preserved untouched, `owner: taw` (a retired framework skill) is deleted, and an unmarked skill is preserved with a warning. Every framework skill in the canonical `taw-theme` repo carries `owner: taw`. The marker key and values are declared in `resources/update-manifest.json` under `skillsReconcile`.

**Site skills from taw/core (v1.89.0).** taw/core itself ships the site skills every TAW site gets, classic or block: `resources/skills/<name>/` (`resolve-comments`: BugSmash client comments → fixes; `perf-audit`: GTMetrix + PageSpeed loop; v1.96.0 `build-site`: a whole site from a brief, classic or block, on a branch, ending with the theme's checks — taw-fleet's new-site skill writes the brief from a link). They read the site from taw-fleet (`taw-fleet show|comments <site> --json`) and write to production only through `taw-fleet wp-remote`, so they work on any Mac with taw-fleet, without the TAW umbrella. `sync` adds them to the `.claude/skills/` set (taw/core's copy wins a shared name), and `taw skills:sync [--apply] [--json]` installs only these, without cloning anything: the way block themes (taw-gutenberg) get them, and a quick refresh after `composer update taw/core`. It keeps a site's own skill of the same name (`owner: site`) and never touches skills taw/core doesn't ship. taw-fleet starts Claude Code in the theme folder, where Claude Code finds them.

**`composer.json` / `package.json` suggestions (v1.78.0, `TAW\CLI\ManifestMerge`).** A raw diff of these against the scaffold shows every dependency the site added itself (an `emailit`, a `photoswipe`, `taw/hub-companion` and its `extra.taw-companion` key) as a removal, which made the review a judgment call. `sync` now also gives each a `merge` entry, built by the rules in `update-manifest.json` § `manifestMerge`: only the listed sections are read (`require`, `require-dev`, `autoload`, `autoload-dev`, `repositories`, `scripts`, `config`, `minimum-stability`, `prefer-stable`; for npm `dependencies`, `devDependencies`, `scripts`, `type`). `add` = keys or repositories (matched by URL) the scaffold has and the site lacks; `bump` = a dependency whose scaffold constraint has a higher lower bound (a site's newer constraint is left alone); `review` = any other difference, such as a changed script, an autoload path or a constraint like `*` that can't be compared; `optional` = lines of optional starter features (Reactiph, the chatbot), never suggested; `site_only` = how many of the site's own keys were kept. Nothing is ever removed. `--apply-manifests` writes `add` + `bump` into the files in place, keeping key order and indentation; if `require` changed, run `composer update` for those packages afterwards.

`export:static` fetches every published `page`/`post` over HTTP against its own permalink (a real request, same as a visitor's browser would make — this deliberately picks up anything hooked onto `template_redirect`/`the_content`, unlike rendering templates in-process would), rewrites absolute site-URL references, and writes `<dir>/<slug>/index.html` — plus the built Vite assets (`dist/`) and `wp-content/uploads/` — into a self-contained static bundle for edge hosting (Cloudflare Pages, Vercel, etc.). Boots WordPress the same way `inspect`/`fields:get`/`fields:set` do, via `WpLoader`. By default, absolute links are rewritten to root-relative paths (works on any deploy domain); pass `--prod-url` to rewrite to an absolute URL instead. See the `export-static` Claude Code skill (`taw-theme`'s `.claude/skills/export-static/`) for the guided agent workflow, including the one part of this that's easy to skip: forms and search are **not** exported statically — see below.

`seo:extract`/`seo:inject` are the read/write halves of a copy-and-SEO audit loop — see below.

`wp` is a thin passthrough to WordPress's own official CLI (the real `wp` binary, found on `PATH` via `Symfony\Component\Process\ExecutableFinder`) — every argument after `wp` is forwarded exactly as given, unparsed. Resolves two things that otherwise need manual, hand-typed configuration every time under Local by Flywheel: `--path` (the WordPress root, via the same `WpLoader::locate()` logic every other WP-booting command here uses) and the per-site MySQL socket (`WpLoader::resolveLocalSocket()` — Local runs a separate MySQL instance per site on its own Unix socket, not the system default `mysqli.default_socket`/`pdo_mysql.default_socket` PHP CLI otherwise uses, so a bare `wp` command run from an ordinary terminal fails with a DB connection error even though the site works fine in the browser). The socket also reaches the `mysql`/`mysqldump` clients that `wp db query|export|import|cli` start, through `MYSQL_UNIX_PORT` (since v1.59.2; before, those failed with `ERROR 2002 … /tmp/mysql.sock`), and when the theme is in a Local site that isn't running, `wp` prints "Start the site in Local" instead of a bare connection error. A no-op wrapper everywhere this doesn't apply (real hosting, CI, DDEV, Herd) — it still resolves `--path` and runs `wp` normally, just without the extra `-d` flags.

`log:tail` prints the most recent entries from `wp-content/taw-logs/taw.log.jsonl` (the file `TAW\Core\Log\JsonlFileSink` writes) — `--level=`, `--code=` (prefix match), `--since=` (ISO-8601), `--limit=` (default 50), `--json` for raw output to pipe. Resolves `wp-content` from `wp-load.php` via `WpLoader` like the other WP-adjacent commands; it does not boot WordPress. See [Logging](#logging).

`icons:sync` re-vendors the Lucide icon set this package ships (see [Icon System](#icon-system)) — shallow-clones `lucide-icons/lucide`, copies every icon SVG into `resources/icons/lucide/`, and rebuilds `resources/icons/lucide-index.json`. Doesn't boot WordPress or touch a consuming theme; only run it here, in `taw-core` itself, when Lucide ships new icons.

`content:reindex` and `content:reindex-kb` are the RAG chatbot's manual-backfill commands — see [Sovereign Hybrid-RAG Chatbot](#sovereign-hybrid-rag-chatbot). Uploading a new knowledge base itself is a wp-admin action, not a CLI one.

`corpus:install` installs a developer-curated reference corpus — see [Bible Reader Corpus](#bible-reader-corpus). Unlike a RAG knowledge base, this is CLI-only by design: no wp-admin upload screen. Accepts either a raw `.sqlite` file (needs `pdo_sqlite` on this host) or a portable JSON export (works on any host — see `corpus:export`), auto-detected by content.

`corpus:export` dumps a `.sqlite` reference corpus to the portable JSON format `corpus:install` can import into MySQL storage — run it on a machine that has `pdo_sqlite` (typically a developer's local machine), then transfer the output to and install it on a target host that doesn't.

---

## SEO & Copy Audit

`seo:extract <post_id>` (or `--all` for every published page/post in one run) walks the same live field registry `TAW\Core\Metabox\SeoContentIntegration` already walks to feed Yoast/SmartCrawl (`Metabox::getFieldRegistry()`, recursing into repeater rows via their own `fields` sub-schema), but keeps only `text`/`textarea`/`wysiwyg` fields with non-empty content — no image/URL/`post_select`/layout fields, to keep the dump small and focused on rewritable copy. Also extracts per-post SEO meta via `TAW\Core\Seo\SeoMeta` (see below). Output is hierarchical JSON grouped by block (`--all`'s shape wraps this in `{"posts": [...]}`):

```json
{
    "post_id": 42,
    "post_title": "Contact",
    "post_type": "page",
    "post_status": "publish",
    "seo_meta": {
        "source": "taw_native",
        "meta_title": "",
        "meta_description": "",
        "og_image_id": 0,
        "og_image_url": "",
        "featured_image_id": 0,
        "candidate_images": [
            { "field_id": "hero_image", "label": "Image", "block_id": "hero", "attachment_id": 12, "url": "https://..." }
        ]
    },
    "blocks": [
        {
            "block_id": "hero",
            "metabox_title": "Hero Section",
            "fields": [
                { "field_id": "hero_heading", "label": "Heading", "type": "text", "value": "Lorem Ipsum" }
            ]
        }
    ]
}
```

`seo:inject <post_id>` (or `--all`) writes an edited copy of that same shape back, with real safeguards — this isn't a thin wrapper around `update_post_meta()`:

- **Every field is validated against the live registry before anything is written for a given post.** Renamed/removed field, wrong field type (only `text`/`textarea`/`wysiwyg`/repeaters-of-them are accepted — anything else is rejected, use `fields:set` instead), or a malformed row all fail that post's batch, atomically — never a partial write. With `--all`, each post is validated and applied *independently* — one post failing doesn't block the others; the summary reports exactly which posts succeeded.
- **Repeater rows are merged, never replaced.** Extraction only keeps a row's text sub-fields (an image/URL sub-field on the same row is dropped, on purpose, to save tokens) — so injection re-reads the *current* live row and overwrites only the sub-field keys actually present in the input, leaving every other sub-field on that row untouched.
- **Row-count drift refuses instead of guessing.** If the live repeater's row count doesn't match the input (someone edited the post in the admin between extract and inject), the command refuses and says so — index-based row alignment is only meaningful if nothing moved in between.
- **`seo_meta` is validated against the live SEO-plugin state at write time, not what the dump recorded** — if a non-Yoast plugin (RankMath, etc.) has since become active, the write is rejected with a clear reason rather than silently landing in unused fields. `og_image_id: 0` (extraction's "no image set" sentinel) is never mistaken for an instruction to set the image to ID 0 — only a real attachment ID counts as a change, and it's verified to actually be an attachment before being accepted.
- **Never touches core post data.** Only `blocks[].fields[]` and `seo_meta` are ever read from the input file; a `post_title` key, if present, is silently ignored — same hard boundary `fields:set` documents.
- `--dry-run` reports the sanitized values that would be written, without writing.

The analysis itself — keyword presence, copywriting/CTA quality, readability, meta title/description/social image quality — is deliberately not part of either command; that's LLM judgment, not mechanical extraction. See the `audit-seo` Claude Code skill (`taw-theme`'s `.claude/skills/audit-seo/`) for the guided workflow: extract → analyze → report Red Flags/Polish Opportunities → (with explicit approval, direct write or a client-facing report) inject.

### `TAW\Core\Seo\SeoMeta` — per-post SEO meta, Yoast-aware

TAW has never owned meta title/description/social image natively — every real site either has an SEO plugin installed (Yoast, most commonly) or has had nothing at all: no `<title>` override, no `<link rel="canonical">`, no `<meta name="description">`, no Open Graph/Twitter tags, no robots control. `SeoMeta` (wired into `Theme::boot()`) fixes this without fighting whatever else might be installed:

- **No SEO plugin active** (the common case): registers its own lightweight metabox (SEO & Social — meta title, meta description, social share image, "hide from search engines" checkbox, editor-enabled like any other field) and:
  - Overrides the real `<title>` tag via the `document_title_parts` filter (only the page-specific half — WordPress's own "Title — Site Name" assembly still applies).
  - Adds `noindex` via the `wp_robots` filter (core's own pipeline since WP 5.7) when the checkbox is set — never a hand-printed `<meta name="robots">` tag, which would duplicate/conflict with core's own `max-image-preview:large` default.
  - Renders `<link rel="canonical">`, `<meta name="description">`, and OG/Twitter tags on `wp_head` (priority 1) — `og:type` is `article` for posts and `website` for everything else, with `article:published_time`/`article:modified_time` added for posts. `og:site_name`/`og:locale` are always included; `twitter:site` is pulled from the Twitter/X handle configured on `Schema`'s options page (see below), if set. Core's own default `rel_canonical()` output is removed at the same time, so there's never a duplicate canonical tag.
  - **Covers more than singular posts/pages** — home (front page or blog index), archives (category/tag/taxonomy/post-type/date/author), and search results all get a title/description/canonical/OG/Twitter treatment too, not just single posts/pages. A static front page (a `Page` selected under Settings → Reading) is still `is_singular()`, so it falls back to the site name/tagline (not the page's raw, possibly internal-only title) when no per-post meta title/description is set.
- **Yoast active** (`defined('WPSEO_VERSION')`): TAW's own metabox and all of the above output stand down entirely — Yoast already owns it, and duplicating any of it would split/duplicate SEO signal. `SeoMeta::write()` and the `seo:extract`/`seo:inject` CLI commands read and write Yoast's own meta keys (`_yoast_wpseo_title`, `_yoast_wpseo_metadesc`, `_yoast_wpseo_opengraph-image-id`) directly in this case, so an agent-driven rewrite still lands somewhere the site owner's existing Yoast UI reflects it.
- **A different plugin active** (RankMath, SmartCrawl): detected only far enough to stand TAW's own UI/output down (avoiding duplicates) — not to write its meta. `SeoMeta::targetMetaKeys()['source']` reports `'unsupported'` in this case; `seo:inject` refuses any `seo_meta` write with a clear reason rather than guessing at that plugin's own key scheme.

**Extension points** (taw/core ≥ v1.106.0, both opt-in):

- **`taw_seo_meta_screens`** — `apply_filters('taw_seo_meta_screens', ['page', 'post'])`: the post types the SEO & Social box shows on. Only non-empty strings that are registered post types are kept (a post type registered later on `init` at the default priority is waited for until `init:19`). The head tags already render on any singular post type; this only adds the editing UI.
- **`taw_seo_meta_context`** — `apply_filters('taw_seo_meta_context', $context, $postId)`, applied once in `renderHeadTags()` before anything prints; `$postId` is `0` outside singular views. `$context` has `title`, `description`, `url`, `og_type`, `image_id` (attachment ID, `0` = none), `published`, `modified`. After the filter the shape is checked again: strings stay strings (a number is cast), `image_id` stays an int ≥ 0, a value of the wrong kind keeps the resolved one, unknown keys are dropped, and a non-array answer keeps the whole unfiltered context. **The `<title>` tag isn't affected** (`document_title_parts` still reads the meta title), so a filtered `title` changes only `og:title`/`twitter:title`.

```php
// A post type's SEO box, and a description fallback: meta description → summary field → site-wide text.
add_filter('taw_seo_meta_screens', fn (array $types) => [...$types, 'guide']);
add_filter('taw_seo_meta_context', function (array $context, int $postId): array {
    if ($context['description'] === '') {
        $context['description'] = ($postId ? (string) Metabox::get($postId, 'summary') : '')
            ?: (string) OptionsPage::get('seo_fallback_description');
    }
    return $context;
}, 10, 2);
```

**Auto-detection can be wrong** — it relies on version constants (`WPSEO_VERSION`, `RANK_MATH_VERSION`, `WPMU_DEV_SITE_ID`) that aren't guaranteed to be defined by every install of every plugin; a real production site running SmartCrawl produced simultaneous TAW + SmartCrawl output (duplicate `og:title`/canonical/JSON-LD) because `WPMU_DEV_SITE_ID` wasn't defined for that particular install. `SeoMeta::OUTPUT_MODE_FIELD` (on `Schema`'s **SEO Schema** settings page, since that page always registers regardless of detection state — see below) lets a site owner override detection explicitly:

- **Automatic** (default) — today's detection-based behavior.
- **Always on** — ignore detection, TAW's own `<title>`/meta/OG/JSON-LD always render.
- **Always off** — TAW stands down entirely, deferring to whatever plugin is actually installed.

```php
use TAW\Core\Seo\SeoMeta;

SeoMeta::isSeoPluginActive();      // true if a plugin is detected active, OR the override forces it true
SeoMeta::outputMode();             // 'auto' | 'force_on' | 'force_off' — the resolved OUTPUT_MODE_FIELD value
SeoMeta::targetMetaKeys();         // ['source' => 'taw_native'|'yoast'|'unsupported', 'title_key' => ?string, 'description_key' => ?string]
SeoMeta::metaTitle($postId);       // resolves from whichever store is currently authoritative
SeoMeta::write($postId, $title, $description, $ogImageId);  // null = leave that field unchanged
```

### `TAW\Core\Seo\Schema` — sitewide JSON-LD structured data

Before this existed, TAW emitted zero `schema.org` structured data anywhere — the single largest gap for AI-search/GEO visibility, regardless of whether `SeoMeta`'s own tags were present. `Schema` (also wired into `Theme::boot()`, right after `SeoMeta`) mirrors `SeoMeta`'s plugin-detection stand-down for its actual JSON-LD *output* — Yoast/RankMath/etc. already emit their own Organization/WebSite/Article/Breadcrumb schema, and duplicating it would produce conflicting structured data. The **SEO Schema** admin settings page itself always registers, regardless of detection state — see `SeoMeta::OUTPUT_MODE_FIELD` below for why.

When no SEO plugin is detected as active, it renders one `<script type="application/ld+json">` per page on `wp_footer` — deliberately not `wp_head`, since blocks (which can contribute their own nodes) render in the body, after `wp_head` has already fired. The **SEO Schema** page also holds organization type, name, logo, phone, Twitter/X handle, and a repeater of social profile URLs feeding the `sameAs` entity signal. The `@graph` always includes:

- **Organization** (or **LocalBusiness**, if selected) — name/url/logo/telephone/`sameAs`.
- **WebSite** — linked to the Organization node via `publisher`.
- **Article** — on singular posts only: headline, `datePublished`/`dateModified`, author (`Person`), image, linked to the Organization node via `publisher`.
- **BreadcrumbList** — on any singular post/page: Home → parent pages (for a `Page`) or primary category (for a `Post`) → current.

Blocks can add their own nodes to the same graph:

```php
use TAW\Core\Seo\Schema;

// Anywhere during template rendering, before wp_footer fires:
Schema::push(Schema::faqPage($items));  // $items: [['question' => ..., 'answer' => ...], ...]

// Or push an arbitrary schema.org node directly:
Schema::push(['@type' => 'HowTo', 'name' => '...', /* ... */]);
```

`Schema::faqPage()` is the reference example — `taw-theme`'s `FAQ` block calls it in its `index.php` template, from the exact same `$items` array the accordion markup renders from, so the two can never drift out of sync.

**`taw_seo_schema_graph`** (taw/core ≥ v1.106.0) — `apply_filters('taw_seo_schema_graph', $graph)` runs once, right before the graph prints on `wp_footer`. `$graph` is the list of nodes (Organization, WebSite, Article, BreadcrumbList, then what blocks pushed); `@context` is added afterwards. Nodes that aren't arrays are dropped, and nothing prints when the result is empty or not an array, or when it can't be encoded as JSON (so a bad filter never leaves broken JSON on the page). A string can't end the `<script>` element early (`</` is written as `<\/`).

```php
// Organization description, areaServed and sameAs from the theme's own options.
add_filter('taw_seo_schema_graph', function (array $graph): array {
    foreach ($graph as &$node) {
        if (($node['@id'] ?? '') === home_url('/#organization')) {
            $node['description'] = (string) OptionsPage::get('company_summary');
            $node['areaServed'] = ['Austin', 'Round Rock'];
        }
    }
    return $graph;
});
```

---

## Content Interchange

A first-class way to move a TAW site's **state** — posts / CPT entries, `_taw_*` metabox values, `_taw_*` options, terms, referenced media, and (opt-in) authorship, users, comments and environment settings — between environments, or to hand to a code agent to transform. Because a disciplined TAW site keeps everything in `_taw_` fields and options instead of a plugin stack, that state fits in one reviewable, diffable, rollback-able JSON file — no `.wpress` black box, no 400 MB `.sql`. Same **serialize → review → apply** loop as `seo:extract`/`seo:inject`, generalized to the whole site.

> **Migrate state, deploy code.** This tool never touches theme/plugin PHP or the DB binary internals — code travels through git and the deploy pipeline. Single-site only (no multisite).

```bash
taw content:export --output=/tmp/site.json          # content snapshot
taw content:export --migrate --output=/tmp/site.json # + users, settings, all media, drafts
taw content:import /tmp/site.json                   # dry-run: field-level diff, writes nothing
taw content:import /tmp/site.json --yes             # apply (rollback snapshot written first)
taw content:import /tmp/site.json --yes --with-settings   # also apply environment settings
taw content:import /tmp/site.json --yes --user=marco      # as this user (default: the first administrator)
taw content:diff before.json after.json --out=changes.json
taw content:diff prod.json local.json --with-base --out=changes.json   # each change carries prod's record (conflicts)
taw content:import local.json --base=prod.json      # only what changed since prod.json, and what this site changed since
taw content:import changes.json --keep=post:page:about:fields.hero_heading --yes   # leave that value as this site has it
taw content:import changes.json --staged=files/ --yes   # media files from a folder (by uploads path), never downloaded
taw content:journals                                # every import and publish this site received; undo with --undo=<file>
taw content:defaults [--apply | --undo=<journal>]   # save fields' defaults as records (see Metabox → Defaults)
```

Also, in wp-admin: **Tools → TAW Data** (Export with option checkboxes + Import-with-review), and `GET /wp-json/taw/v1/content/export` (capability `export`; content-only — no users/settings over REST).

### The snapshot

`TAW\Core\Content\Exporter::snapshot($scope)` — a plain array, `json_encode`-ready. Schema: [`resources/schema/content-interchange-1.9.json`](resources/schema/content-interchange-1.9.json) (`schema` is `"1.9"`; the importer also accepts `"1.0"`–`"1.8"`, and warns when a file's minor version is newer than its own).

**1.9** (v1.100.0): a post's `featured_media` is the file's path under uploads (`2026/06/hero.webp`, its `_wp_attached_file`), not its bare name, so two files with one name in different month folders stay apart. An importer still reads a bare name (1.0–1.8), but uses it only when it names one file: when it names several, the post keeps its featured image and the import warns.

**1.8** (v1.98.0) is what publishing needs. A media entry can say what its file holds: `file` (the original's path under uploads, not WordPress's `-scaled` copy), `sha256` and `bytes` (scope `media_hashes`, `content:export --media-hashes`). An entry that says so matches only a file holding the same bytes: the same name with other bytes is a new file. A change-set made with a base (`ChangeSet::between($base, $target, ['with_base' => true])`, `content:diff --with-base`) carries `taw_changeset.base_fingerprint`, and each update and delete carries its `base` record, so the target can tell what it changed since.

**1.7** draws the boundary of what a site's state includes:
- **Carried:** the site icon (`site_icon`) and logo (`theme_mods.custom_logo`), mapped through the media match. `theme_mods.nav_menu_locations` (location → menu slug). `menus`: classic menus built in wp-admin, with each item linking by natural key (a page by type and path, a term by taxonomy and slug, custom links URL-mapped) and keyed by position. A menu is compared, and rebuilt when it differs, as a whole. Reusable blocks (`wp_block`) and block navigation menus (`wp_navigation`) as posts, with `core/block` / `core/navigation` `ref` attributes mapped. Core's `footnotes` post meta in a post's `meta`.
- **Opt-in:** other plugins' post meta (SEO plugins and the like) only with `--meta=<prefix>[,…]` (e.g. `--meta=_wds_` for SmartCrawl), written as stored.
- **Not carried, by design:** templates, template parts and global styles (code-owned in TAW themes), widgets, and menus a theme builds in code (term IDs stored in `taw_managed_menu_*` options) — and those menus' locations.

**1.6** adds `meta.scope` (`posts: all|partial`, `terms: all|used`, `options: true|false`). A **scoped export** (`--posts`, `--types`, `--since`, or REST `types`/`since`) carries only the terms its posts use (and their parents) and no `options` section, so importing "just these posts" never overwrites unrelated options or terms; `--with-options` / `--with-terms` (REST `include_options` / `include_terms`) bring them back. A **change-set** (`content:diff`) carries the target's `meta` (its source origin), `refs`, and the `media` entries its operations reference, so a push maps IDs, rewrites URLs and downloads files like a snapshot import; it emits no deletes for a section either side has partially.

**1.5** keys pages (any hierarchical type) by their `path` — the parents' slugs and its own, as in the page URL (`about/team`) — so two pages with one slug under different parents stay two records, and names a hierarchical post's `parent` by its path. Term `meta` values are exported unserialized, and the terms of every taxonomy the exported post types use are exported (not only public taxonomies).

**1.4** adds `refs`: the natural keys of every post, term and user the snapshot references by numeric ID (`post_select` values anywhere, and block attributes: images, galleries, navigation links, page lists, latest posts, query loops, `taw/loop` sources), keyed by the source ID — `{"posts": {"135": {"type": "case_study", "slug": "studio", "path": "studio"}}, "terms": {…}, "users": {…}}` — and `meta.source.uploads_url`. `media` also covers attachments referenced in block attributes, `wp-image-N` classes, and files linked by URL in the uploads folder (a PDF in a link field, a logo URL in a text field).

**1.3** adds a post's `password`, a comment's `post_type` (so its post is matched within that type), keeps a post's empty taxonomies as `[]` (so the importer clears terms removed at the source), and keys a slug-less draft by its local date.

**Field keys (1.2):** a post's `fields` are keyed by the bare field id for `_taw_` fields (`"hero_heading"`), exactly as in 1.0 and 1.1, and by the full meta key for fields with any other prefix (`"_book_author"`). Each value is decoded with the config of the field registered for that post type (`Metabox::fieldsFor()`). Before 1.2, fields with another prefix were left out.

| Section | Contents |
|---|---|
| `meta` | `schema`, `generated_at`, `source` (url, `taw/core` version, theme), and a `registry_fingerprint` (block IDs + a `field_id → type` map) so the importer can warn on drift |
| `options` | every `_taw_*` option (repeater/files **decoded to arrays**), plus an allowlisted core set — `blogname`, `blogdescription`, `show_on_front`, `page_on_front`/`page_for_posts` **resolved to slugs**. Filter: `taw_content_export_core_options`. With `--with-settings`, also a **second** allowlist of environment settings (`permalink_structure`, `timezone_string`, `sticky_posts` → slugs, …). Filter: `taw_content_export_settings_options` |
| `terms` | per public taxonomy, and every taxonomy the exported post types use (except `nav_menu`): `{slug, name, description, parent (by slug), meta (keys not starting with `_`, unserialized)}`, plus `fields` (decoded, keyed like post fields) when the taxonomy has term fieldsets (v1.53.0+) |
| `posts` | `page`/`post`, every **public** CPT, **and** every CPT with a `Metabox` attached (so `public => false` content CPTs export without a manual filter) — except `taw_submission` and framework-internal types. Filter: `taw_content_export_post_types` (runs last). Per post: `type, slug, path (hierarchical types), status, title, excerpt, content, menu_order, date, author ({login,email}), comment_status, ping_status, password, parent (by path for hierarchical types, else by slug), template, terms (every taxonomy, `[]` when empty), featured_media (filename), fields`. A slug-less draft also carries a composite `match_key` |
| `users` | opt-in (`--with-users`): `{login, email, display_name, roles[], meta{first_name,last_name,description,nickname,locale}, user_registered}`, plus `fields` when a fieldset targets users (v1.54.0+). Password hashes only with the second flag `--with-user-passwords` |
| `comments` | opt-in (`--with-comments`): comments on exported posts, with `parent_ref` threading |
| `media` | every referenced attachment: `{id, ref (filename), filename, url, title, description, alt, caption, mime}`. `--all-media` also carries unreferenced attachments |

**Never exported:** revisions, transients, non-allowlisted core/plugin options, `nav_menu`/`nav_menu_item` (code-owned in TAW themes). Drafts are excluded unless `--include-drafts`.

Scope options: `--meta=<prefix>[,…]` (also carry post meta with these key prefixes), `--types=`, `--since=`, `--posts=` (IDs or slugs; any of the three makes the export scoped: no options, only the terms its posts use — `--with-options`, `--with-terms` add them), `--no-media`, `--all-media`, `--include-drafts`, `--with-users`, `--with-user-passwords`, `--with-comments`, `--with-settings`, `--migrate` (= `--with-users --with-settings --all-media --include-drafts`).

### Import — dry-run mandatory, rollback automatic

`TAW\Core\Content\Importer` consumes a snapshot **or** a change-set (`{taw_changeset, operations: [...]}`). Records are matched by natural key — posts by `(type, slug)`, pages and other hierarchical types by `(type, path)` (1.5), slug-less drafts by `(type, match_key)`, options by key, terms by `(taxonomy, slug)`, users by login→email, comments by a content hash — **never by numeric ID**.

- **Apply order** is dependency-first: `users → terms → media (sideload + id-map) → posts (resolve author, terms, media refs) → comments (threading rebuilt) → settings`.
- **Media:** each `media[]` entry is matched first to an attachment an earlier import brought for it, by what that import recorded (since v1.107.0: the source URL in `_taw_interchange_source`, the entry's `file` in `_taw_interchange_file`, and in `_taw_interchange_sha256` the sha256 of the bytes as they arrived, before WordPress scaled them to `-scaled` or converted them to AVIF/WebP; the copy may also have been renamed `photo-1.jpg`). Such an attachment matches only while the incoming file holds the same bytes: the staged file's hash, else the entry's `sha256`. So re-importing the same snapshot with the same staged files matches every image and adds none, and a file whose bytes changed is a new file. Before v1.107.0 a staged file recorded none of this, so every re-import added another copy. Then it is matched by its path under uploads (`2024/05/photo.jpg`), then by filename, else sideloaded from `url` (with its title / description / alt / caption; a caption keeps its markup). A matched attachment whose alt text, caption, title or description differ is updated (policy `update`). The dry run lists media as records of kind `media` keyed by that path: `create` (would be downloaded), `update` (metadata differs), `missing` (not here and no URL) — media that already matches isn't listed. A file the snapshot lists that this site doesn't have and can't get is **cleared** wherever it's referenced (image fields, files lists, block attributes), never left pointing at an unrelated attachment with the same number.
- **References travel by natural key (1.4):** IDs are mapped to this site's before the diff and the write — attachments by the media match, posts/terms/users through `refs`. In content, only the block attributes that hold IDs are rewritten (`TAW\Core\Content\BlockRefs`: core image, cover, file, media-text, gallery, video, audio, navigation links, page list, latest posts, query, and `taw/loop` sources), plus `wp-image-N` / `data-id`; content without references is left byte for byte. `post_select` values (also in repeaters, term/user fields and options), `image`/`files` values and options are mapped too. A post the snapshot names but this site lacks is dropped with a warning, never left pointing at an unrelated post; a post created later in the same import is linked on a second pass. Older snapshots (no `refs`) keep their post IDs as they were.
- **URLs (1.4):** each media file's source URL (with its size variants and the original of a `-scaled` upload) becomes its local URL, then the source origin (`meta.source.url`) becomes this site's, in content, excerpts, every string field and TAW options (also JSON-escaped). A file in the source's uploads that this site doesn't have keeps its source URL, so it still loads. **The scheme maps both ways (v1.100.0):** a link in the source's own scheme gets this site's; one in the other scheme gets this site's other one. When both sites use the same scheme, every link keeps the one it was written with (an `http://` link on an https site stays `http://`), and between an http and an https site the mapping is its own inverse, so a pull then a publish gives back what it started from.
- **A missing featured image** at the source removes this site's. A featured image (referenced by its path under uploads, 1.9) resolves through the media entries to the attachment it matched or became, so a renamed copy is still found, then to this site's attachment at that path. A bare name (before 1.9) counts only when it names one file. Setting it leaves one `_thumbnail_id` row: an old migration can leave several, and `update_post_meta()` alone rewrites them all. The dry run compares the attachment it resolves to with the current one (else the two paths, or names for a bare one), so the same file on both sides is never a change.
- **Authors:** an author is matched by login, then email. One this site lacks leaves an existing post's author as it is (v1.100.0; the dry run never listed it as a change), and gives a new post the importing user; both with a warning. Before v1.100.0 an existing post went to the importing user too, which a later publish then offered to write to production.
- **Post-ID options:** a `page_on_front` / `page_for_posts` whose page is neither here nor in the import keeps its current value (a dry-run warning), never 0, which would turn the front page into the posts list. `sticky_posts` entries this site lacks are left out, with a warning.
- **Hierarchy (1.5):** parents are applied before their children (pages and terms), whatever order the source lists them in, and a parent removed at the source is removed here. A page that isn't at its path here is paired, for the whole import at once, with this site's page of the same slug that isn't at any path of the import (a page moved at the source): one of each, or by a title only one page on each side has; otherwise it's created, never written over another page. A parent neither on this site nor in the import is reported in the dry run's warnings and not shown as a change. Term `meta` is compared (`meta.<key>`) and written as values (URLs mapped); an older snapshot's serialized string is decoded without objects, and one holding an object is written as it came.
- **Portable transforms are reversed on import** — `page_on_front`/`page_for_posts` and `sticky_posts` (slugs), `post.parent` (path or slug), `featured_media` (path under uploads), `author` (`{login,email}`) all resolve back to a local ID before the diff and the write. A clean **export → import of the same site is a verified no-op** (`--migrate` export then `import --yes` → 0 created / 0 updated / 0 deleted): `plan()` reports zero changes and `apply()` skips every record the dry-run shows unchanged. `plan()` maps references and URLs the same way, so importing a **snapshot from another site** twice reports zero changes the second time.
- **`Importer::plan()`** produces the field-level diff (`unchanged` / `changed old→new` / `new` / `would-delete`) and writes nothing. `""` ↔ missing ↔ `null` ↔ `[]`, `"1"` ↔ `true`, `"[…]"` ↔ the decoded array all compare equal. `content:import` without `--yes` stops here. In JSON (`content:import --json`, a publish plan) a record's `changes` is always an object, `{}` when a record has none (a `would-delete`); in PHP it stays an array, and `Importer::forJson()` turns records into the JSON shape.
- **Apply** writes a full **maximal-scope** `Exporter` snapshot to `wp-content/uploads/taw-private/` (an `.htaccess`-denied dir) first, then: posts via `wp_insert_post`/`wp_update_post`; **meta via `Metabox::writeMeta()`**; options via `update_option`; terms via `wp_insert_term`/`wp_update_term`; users via `wp_insert_user`/`wp_update_user` (roles sanitised against the target's defined roles); comments via `wp_insert_comment`. Per-record conflict policy `update` / `create` / `skip`. **Environment settings are also import-gated** — skipped unless `--with-settings` / the admin checkbox.
- **Writes content as an admin save does:** `apply()` lifts kses for the run (an iframe, SVG or form survives, and `&` stays `&`), and `content:import` runs as a user (`--user`, default the first administrator), so fields saved as code keep their markup and new posts get an author.
- **The dry run compares** a post's title, excerpt, content, status, menu order, template, parent (the local post it resolves to), comment and ping status, password, date (GMT), terms per taxonomy, author, featured image and fields; a term's name, description, parent, meta and fields; an option, term or comment `delete` shows as `would-delete`.
- **Partial records (v1.107.0):** on an update, a property the record leaves out (`title`, `status`, `excerpt`, `content`, `menu_order`, like `comment_status`, `password`, `terms` and `featured_media` before it) stays as the post has it, so a record carrying only `fields` changes only those fields. Present but empty (`"content": ""`) still clears it. A new post still gets the defaults (title = slug, `publish`, empty content and excerpt, order 0). The dry run and `content:diff` agree: no change for a property the newer record doesn't carry. The exporter always writes all of them, so a full snapshot imports exactly as before.
- **Safe failures:** a post write that fails is reported and nothing else is written for it. A field or option no fieldset or options page registers is written as the snapshot has it (an array stays an array). A user whose roles this site doesn't define keeps the role they have. A page whose slug a sideloaded attachment took gets it back.
- **Failures and undo (v1.86.0):** the rollback snapshot and an **import journal** (`uploads/taw-private/import-*.json`) are written before anything else; if either can't be written, nothing is imported (`error`). A record whose write throws is listed under `failed` and the rest carry on. The journal records, per record the import touched (posts and attachments, terms, options, users, comments, with their meta), only the values it changed (before and after), what it created and what it deleted — captured from WordPress's own hooks while the import runs (`Content\WpRecords::watch()`), so files it downloads, slugs it reclaims and comment threading are in it too. **`content:import --undo`** previews undoing the last import (or `--undo=<journal>`), `--yes` does it: a value goes back only while it still equals what the import left (an edit made since is kept, and listed), created records are deleted (files too) unless edited since, deleted ones are recreated; the journal is renamed `undone-…`. Tools → TAW Data shows the same as an *Undo this import* button on the import report. With `--json`, the exit code says only whether anything was imported; read `failed`, `error` and `journal`.
- **Report:** created / updated / skipped / deleted / failed / media sideloaded / journal / warnings (registry drift, unresolved author/parent, undefined role, missing media, unregistered fields) / rollback path.
- **Links to what the import creates (v1.88.0):** a record already here whose only change is a link to a post this import creates shows `links` in the dry run and is written, then linked on the run's second pass (terms too, though they're imported before posts); so is a front page, posts page or sticky post the import brings. Before, the link arrived only on the next import.
- **Downloaded files keep their place (v1.88.0):** a file goes into the source's month folder (`2024/05/hero.jpg` stays there, so a second `hero.jpg` from 2025/01 stays a second file), a `-scaled` file is downloaded as its original (WordPress makes the same scaled copy), and the filename fallback never takes a file downloaded from another URL. A download is tried three times (v1.87.2).
- **Fidelity suite:** `composer run fidelity` (CI job `fidelity`) runs a real two-site round trip: see [Fidelity suite](#fidelity-suite).

### Plan details, conflicts and publishing (v1.98.0)

**Every plan record** carries a `record_key` (`post:page:about`, `term:category:news`, `option:_taw_phone`, `media:2026/10/hero.jpg`; `Importer::keyOf()`), a `hash` of its changes (op, status, old and new values: `Importer::changesHash()`), a `title`, and for a post already here its `edit_url`. **Every change** carries a `label`; a TAW field's also its `type`, `metabox_id`, `metabox_title`, `block_id` and `parent_group`; an options-page field its `option_page_title`. An image, files or featured-image change carries `media: {old: [{id, file, url}], new: […]}`, a file the import brings marked `incoming` (its id is then the source's). `content:import`'s table and Tools → TAW Data show fields as *Fieldset › Label*.

**Conflicts.** For a change-set made with a base, each change also says whether **this site's value moved away from the base** since (`conflict`; `null` when the base doesn't carry it) and whether **the incoming one did** (`local_changed`), with the `base` value; a record says `conflict` when any of its changes does. A record this site hasn't got conflicts with nothing. Without a base nothing is said.

**Keep-list.** `plan()` and `apply()` take `keep: {record key: [change key, …]}`: those values stay as this site has them (not listed, not written; a post's own values are left out of the `wp_update_post()` call, a field's write is skipped, a term keeps its name/description/parent, an option, theme mod or menu is skipped). A record whose every change is kept is skipped. CLI `--keep=<record key>:<change key>`; Tools → TAW Data offers *Keep this site's* / *Use the file's* on each conflicting value, and a checkbox per record (unticked records are left out).

**Media without downloading.** `apply()` takes `media: {uploads path: file on disk}` (`MediaResolver::withStaged()`): a file there is copied into the media library under its original name and month folder; with any given, nothing is downloaded, and an entry not among them is missing (its references cleared). CLI `--staged=<dir>`; since v1.106.0 the dry run takes the folder too (`plan()` accepts the same `media` option), so it lists those files as sideloaded instead of missing, and since v1.106.1 it lists a file that isn't in the folder as missing, even with a URL, as the apply does.

**Undo preview.** `Importer::undoPreview()` (and `content:import --undo` without `--yes`) says what an undo would put back, delete and recreate, and what it would keep because it was edited since, writing nothing (`ImportJournal::preview()`). `Importer::journals()` / `content:journals` list every import, undone ones too.

**Publishing (`TAW\Core\Content\Publish`).** Publishing content to this site from another (taw-fleet's Local → production, through the TAW companion's signed routes) in steps a person reviews:

1. `plan($changeSet)`: a change-set made with a base only (`publish_invalid` otherwise). Users, comments and environment settings are left out, always. Answers `{publish_id, token, expires_at, plan, media: {needed: [{file, sha256, bytes, mime}]}, limits}`: the plan's records that change something, the files this site hasn't got, and a one-time token (only its sha256 is stored).
2. `stage($id, $bytes)`: a file is accepted only when its sha256 is one the plan asked for, and stored under it; the path it goes to comes from the plan, never the caller.
3. `apply($id, $token, $approved, $keep, $take)`: `$approved` lists the records to publish with the `hash` each had in the plan. The approved records are planned again: any whose hash moved refuses the whole apply (`publish_moved`, with the records). A value both sides changed (or that the base can't tell about) must be in `$keep` (this site's) or `$take` (the incoming); one only this site changed stays this site's unless taken (`publish_conflicts_unresolved` otherwise). Media go only where the approval says (v1.99.1): an approved record brings the media entries it references (so its IDs map, and a new file it uses is written), a media record's metadata (alt text, title, caption, description) changes only when its own `media:<path>` record is approved (otherwise it's kept), and a media record can be approved on its own. Every file this apply writes must be staged (`publish_media_missing`); a file only an unapproved record uses isn't asked for. Then the token is spent and the records imported (rollback snapshot and journal first), files from the staged copies. `applied` lists the approved records and the media written for them.
4. `journals()`, `undo($journal, $dryRun)`.

The pending folder is `uploads/taw-private/publish-<id>/` (`input.json`, `plan.json`, `media/<sha256>`), renamed `published-<id>/` with `report.json` once applied; pending ones expire after the TTL (an hour) and are removed by the next plan. One apply at a time (`publish_busy`). Limits (`Publish::LIMITS`, a caller may set its own): 32 MB per file, 512 MB and 500 files per publish. Refusals are `PublishError`s with a stable `errorCode`, an HTTP `status` and `data`. Every step is logged: `content.publish.planned`, `media_staged`, `refused`, `applied`, `failed`, `undone`, `swept`.

### REST-registered field meta

`Theme::boot()` also registers every TAW field over the REST API (`TAW\Core\Rest\FieldMetaRegistrar`), on every post type its metabox attaches to:

- **scalar fields** → `register_post_meta()` with `show_in_rest`, the field's own sanitizer, and an `auth_callback` gated on `edit_post` for that specific post. Since v1.52.0 each fieldset registers its own fields ([qualified ids](#schema--post-types-taxonomies-fieldsets-options-pages)): two fieldsets sharing a field id on different post types each get their own type and sanitizer.
- **repeater / files / post_select** (stored as JSON strings) → the raw meta stays a string, **and** a `register_rest_field()` computed field `taw_<id>` exposes the decoded object/array shape (and re-encodes on write) — so `Metabox::get_repeater()`'s physical storage is untouched. If fields with different prefixes share an id on one post type, the `_taw_` field owns `taw_<id>`.
- Options pages are not exposed here; a page opts in with [`rest`](#rest).

This exposes field values over `wp/v2` for **headless front-ends and external integrations**. It does **not** add a mobile-app editing UI — classic metaboxes stay desktop-only; direct on-phone editing to the [Visual Editor](#visual-editor). Opt out with `add_filter('taw_register_meta_in_rest', '__return_false')`.

---

## Sovereign Hybrid-RAG Chatbot

A visitor-facing chat widget that answers from **any number of named knowledge bases** — the site's own WordPress content, plus any `.sqlite` file an admin uploads — with an OpenAI-compatible LLM doing semantic search across whichever one the question calls for. Content-agnostic by design: no particular schema is assumed or required of an uploaded file. "Sovereign" describes data ownership, not hosting — the LLM endpoint is admin-configurable (`Settings → TAW Chatbot`), defaulting to OpenAI's cloud API but swappable to any OpenAI-compatible endpoint (self-hosted Ollama/vLLM/etc.) — your SQLite files and WordPress DB never leave the site either way.

> **Strict separation of concerns.** Every piece of this — SQLite connections, embeddings, LLM orchestration, REST — lives here in `taw/core`. The consuming theme owns only the chat widget's Alpine.js/Tailwind presentation and talks to `POST /taw/v1/chat`, nothing else — no LLM base URL or API key ever reaches the browser.

**Opt-in, same posture as Lucide/TAW Media** — the settings page, knowledge-base uploads, WP-content ingestion, and the `POST /taw/v1/chat` route all stay off (no admin menu, no hooks, no REST route registered) until a theme explicitly calls:

```php
// In the theme's inc/customizations.php, before Theme::boot():
TAW\Core\Rag\RagSettings::enable();
```

### Knowledge bases

`Settings → TAW Chatbot → Knowledge Bases` (`TAW\Core\Rag\KnowledgeBase\KnowledgeBaseAdminScreen`) — upload any `.sqlite` file with a name and description; that's the entire setup. On ingestion, every table is scanned and every column whose declared SQLite type has TEXT affinity (`CHAR`/`CLOB`/`TEXT`, or no declared type at all) is extracted as `"column: value"` lines per row, chunked, embedded, and written into a `taw_rag_chunks` table **inside that same file** — one file per knowledge base, not two. A table with no text-affinity column is skipped; nothing schema-specific is assumed.

The site's own WordPress content is always present as a built-in, non-deletable `wp-content` knowledge base — it isn't stored in the registry option at all, since it's fully derived from the `Settings → TAW Chatbot` post-type/chunking settings below and the existing `save_post`/`before_delete_post` ingestion pipeline. A post is eligible only while `publish` status, an indexed post type, and not password-protected — losing any of those (unpublish, trash, add a password) removes it from the index immediately, inline (no WP-Cron round-trip), so it never stays searchable after it's no longer publicly readable.

```bash
taw content:reindex --post-type=post,page --batch=20   # backfill/refresh the wp-content knowledge base
taw content:reindex-kb kb-a1b2c3d4                     # re-run ingestion for one uploaded knowledge base
```

Uploading itself is wp-admin only, by design — there's no CLI import step; the upload handler validates the SQLite magic-byte header before accepting a file, and ingestion runs via WP-Cron (never inline on the upload request).

### Settings

`Settings → TAW Chatbot` (`TAW\Core\Rag\RagSettings`), in four tabs. **Model & Index**: API base URL (default `https://api.openai.com/v1`), embedding/chat model names, indexed post types for the `wp-content` knowledge base (comma-separated, default `post,page`), chunk size/overlap. **Budget**, **Limits** and **Access**: the guardrails described under [`POST /wp-json/taw/v1/chat`](#post-wp-jsontawv1chat), plus whether anonymous visitors can chat (default on). The LLM API key is **not** one of these fields — like `TAW_TURNSTILE_SECRET_KEY`, it's wp-config-constant-only: a secret doesn't belong in the options table, which an options page can [expose over REST](#rest):

```php
// wp-config.php
define('TAW_RAG_API_KEY', 'sk-...');
```

### Vector search

Every knowledge base's `taw_rag_chunks` table is searched with pure-PHP cosine similarity by default (`TAW\Core\Rag\Vector\VectorRepository`) — the [`sqlite-vec`](https://github.com/asg017/sqlite-vec) loadable extension isn't installed on most PHP hosts, and `PDO::loadExtension()` only exists on PHP 8.4+'s `Pdo\Sqlite` driver subclass in the first place, not on a plain `PDO` connection on any version. `VectorCapability::sqliteVecAvailable()` detects it at runtime and search falls back to the brute-force path on any failure — never a hard dependency.

### `POST /wp-json/taw/v1/chat`

```json
{"message": "Do you have anything about return policies?", "history": [{"role": "user", "content": "..."}, {"role": "assistant", "content": "..."}]}
```

Runs an OpenAI-compatible tool-calling loop (`TAW\Core\Rag\Orchestrator\ChatOrchestrator`, capped at the configured max iterations, then forces one final non-tool answer) against a single tool:

- **`search_knowledge_base(knowledge_base, query)`** (`TAW\Core\Rag\Tools\SearchKnowledgeBaseTool`) — semantic search over one named knowledge base. Its `knowledge_base` parameter is an enum built fresh from the current registry on every request (so a newly-uploaded knowledge base is searchable the moment ingestion finishes, no redeploy needed), and the tool's own description lists each available knowledge base's id + human description inline so the model can pick the right one without a clarifying round-trip.

**Public by default** (`RagSettings::publicChatEnabled()`), and every message can spend money on the LLM API, so each request passes these gates (v1.81.0, ADR-0017) before anything billable runs:

| Gate | Refusal | Setting / constant |
|---|---|---|
| Kill switch | `503 paused` | **Access → Pause the Chat**, or `define('TAW_RAG_CHAT_DISABLED', true)` |
| Human check, once per conversation | `503 not_protected` (Turnstile keys missing), `401 session_required` | **Access → Human Check** (`turnstile` default, `off`); `TAW_TURNSTILE_SITE_KEY`/`TAW_TURNSTILE_SECRET_KEY` |
| Per-visitor, then site-wide throttles | `429 rate_limited` + `retry_after` / `Retry-After` | **Limits**: 10 per 10 min, 60 per day per visitor; 30 per minute site-wide |
| Budget, reserving the request's worst case | `503 budget_exhausted` | **Budget**: $1/day, $10/month, prices per 1M tokens |

Every refusal is `{"code": "…", "error": "English fallback"}`, so a widget can show its own copy.

**The human check.** `POST /wp-json/taw/v1/chat/session` with `{"turnstile_token": "…"}` verifies the token with Cloudflare and returns `{"token", "expires_in", "max_messages"}`, a signed session good for 30 minutes or 30 messages. Send it on each message as `X-TAW-Chat-Session`; on `401 session_required`, run Turnstile again. There are no WordPress nonces, so page caching can't serve a stale one. With the mode on and the keys missing, the chat refuses every message rather than run unprotected.

**Spend.** Every successful LLM call, chat or embedding, is metered from the provider's `usage` into `{prefix}taw_rag_usage` (MySQL, so it works on hosts without `pdo_sqlite`). A message is refused when today's or this month's spend plus its worst-case cost would cross the budget. That worst case comes from the same caps that limit the message: answer length (600 tokens), message length (1000 characters), history (last 6 turns × 1500 characters), tool results (6000 characters), 3 tool calls per reply, 3 tool rounds. The site admin gets one email at 80% of the month and one when a budget pauses the chat (`taw_rag_budget_alert_recipients` filters the list). **TAW Chatbot → Usage** shows spend, the worst case per message and the active protections; so does `taw rag:usage [--days=30]`. `--uninstall` drops the table.

**Scope.** The assistant answers questions about the site and declines unrelated requests (homework, code, general chat). Describe the site's subject in **Access → Assistant Scope**, or replace the prompt with the `taw_rag_system_prompt` filter (`fn (string $prompt, string $scope): string`).

Outside the code: give each site its own provider key, from a provider project with a hard monthly limit. The provider's dashboard is the bill of record; the meter is an estimate from your configured prices.

---

## Bible Reader Corpus

A read-only REST surface over a developer-installed reference corpus — currently a Straubinger-translation Spanish Catholic Bible (`books`/`chapters`/`verses`/`sections`/`notes` + full-text search), built for a client site's Bible reader but framework-level and content-agnostic in the same spirit as [Content Interchange](#content-interchange): the schema is fixed (this isn't a generic query layer — see [Sovereign Hybrid-RAG Chatbot](#sovereign-hybrid-rag-chatbot)'s knowledge bases for that), but the storage/install/REST plumbing generalizes to any future reference corpus the same shape describes. See `docs/adr/0001-reference-corpus-storage.md` and `docs/adr/0002-corpus-mysql-fallback.md` for the full reasoning behind the decisions below.

**Opt-in** — call `TAW\Core\Rest\BibleEndpoint::enable()` in the theme's `customizations.php` before `Theme::boot()`, same posture as `Lucide::enable()`/`RagSettings::enable()`. Nothing here registers on a site that doesn't call it.

### Two storage backends — SQLite by default, MySQL when `pdo_sqlite` isn't available

`TAW\Core\Storage\ProtectedSqlite::isAvailable()` checks `extension_loaded('pdo_sqlite')` *and* attempts a real `sqlite::memory:` connection (a loaded extension isn't always a functional one on every host build). This is a real, confirmed gap on production managed hosting — not theoretical: WPMUdev's managed hosting has no `pdo_sqlite`/`sqlite3` on either PHP-FPM or CLI, on multiple PHP versions, and declined to add it ("As a Managed Hosting service, we are unable to implement custom extensions... the database we offer is MySQL, not SQLite"). `$wpdb` — and the `mysqli` extension it's built on — is guaranteed on every WordPress host, since WP core itself can't function without it, unlike `pdo_sqlite`, which nothing requires.

Every consumer (`taw corpus:install`, `TAW\Core\Rest\BibleEndpoint`) checks `isAvailable()` and picks a backend accordingly — **zero behavior change on a host where `pdo_sqlite` already works**; the SQLite path is checked first and used unconditionally whenever it's both available and installed.

### Installing the corpus file

A reference corpus is a curated, developer-placed dataset, not end-user content — installed via CLI, not a wp-admin upload form. `taw corpus:install` accepts either of two source formats, auto-detected by content:

```bash
# 1. Raw .sqlite file — needs pdo_sqlite on THIS host:
taw corpus:install /path/to/bible_straubinger.sqlite bible-straubinger.sqlite

# 2. Portable JSON export — works on any host, no pdo_sqlite required here at all:
taw corpus:install /path/to/bible-export.json bible-straubinger.sqlite   # filename arg is unused for this path
```

**Path 1 (`.sqlite`)** — `TAW\CLI\CorpusInstallCommand` validates the SQLite magic-byte header (same check `KnowledgeBaseAdminScreen` uses for RAG knowledge-base uploads), confirms `ProtectedSqlite::isAvailable()` on *this* host, then copies the file into a protected uploads subdirectory — `TAW\Core\Corpus\Storage`, `wp-content/uploads/taw-private/corpus/`, a directory deliberately separate from the RAG chatbot's `taw-private/rag/` (see ADR-0001: a reference corpus and a RAG knowledge base are different concerns that happen to share "protected dir + read-only PDO" plumbing, extracted into `TAW\Core\Storage\ProtectedSqlite` rather than duplicated). If `pdo_sqlite` isn't available here, the command fails with a clear message pointing at path 2 instead of a bare `PDOException` from deep inside the reader.

**Path 2 (portable JSON)** — for a target host with no `pdo_sqlite` at all. First, on a machine that *does* have it (typically a developer's local machine):

```bash
taw corpus:export /path/to/bible_straubinger.sqlite /path/to/bible-export.json
```

`TAW\CLI\CorpusExportCommand` reads the source `.sqlite` via plain PDO (no WordPress dependency — both paths are given directly as arguments) and writes a portable JSON export carrying only the columns `BibleReader` actually reads. Transfer that JSON file to the target server, then run `corpus:install` against it there — `TAW\Core\Corpus\Bible\MysqlBibleInstaller` creates `{$wpdb->prefix}taw_corpus_bible_{books,chapters,verses,sections,notes}` (`FULLTEXT` indexes on `verses.text`/`notes.body`) and bulk-loads the export via `$wpdb`, no `pdo_sqlite` needed on that host at any point.

Both paths are safe to re-run against an updated source: the `.sqlite` path just overwrites the copied file; the JSON path truncates and reloads its MySQL tables. The installed filename (path 1) is fixed and versionless — the file's own `meta` table carries `release_channel`/`generated_at`/`source_revision`, so reader code never needs to know which build is installed.

> **A real MySQL query failure is a loud CLI error, not a false success.** Every `$wpdb->query()` call in `MysqlBibleInstaller` is checked — a `false` result throws with `$wpdb->last_error`, and `install()` reports row counts read back from MySQL via `COUNT(*)` *after* the import, not the input export's own counts. (`TRUNCATE TABLE` is DDL on InnoDB/MariaDB and causes an implicit commit, so the transaction wrapping around the five-table reload isn't a true cross-table atomicity guarantee — the loud-failure behavior is the real safety net, not the transaction. See the ADR's addendum.)

### Reading the corpus

`TAW\Core\Corpus\Bible\BibleReaderInterface` is implemented by two independent readers with identical output shapes — `BibleReader` (SQLite, plain PDO, opened via `Storage::openReadOnly()` — `PRAGMA query_only = 1`, a reference corpus is never written to at runtime) and `MysqlBibleReader` (MySQL, plain `$wpdb`, selected automatically when `pdo_sqlite` isn't available). Deliberately two separate classes rather than a shared abstract base — SQLite FTS5 and MySQL boolean-mode `FULLTEXT` differ enough (no `snippet()` equivalent in MySQL; `MysqlBibleReader` builds excerpts by hand) that sharing internals would mostly move complexity around, and it keeps the already-shipped `BibleReader` completely untouched by this addition:

```php
$reader = new TAW\Core\Corpus\Bible\BibleReader();        // or MysqlBibleReader() — same contract

$reader->books();                       // every book, grouped by testament then division, in canonical order
$reader->chapter('genesis', 1);         // verses + any overlapping section headings + any overlapping notes
$reader->searchVerses('en el principio'); // every word must match, any order, with a <mark>-highlighted excerpt
$reader->searchNotes('creación');         // same word-matching semantics over Straubinger's own footnote commentary
```

`chapter()` deliberately returns `verses`/`sections`/`notes` as three flat, chapter-scoped lists rather than an interleaved rendering shape — where a heading sits relative to a verse, or how a note marker anchors into verse text, is presentation, and stays the consuming theme's decision. `searchVerses()`/`searchNotes()` treat every whitespace-separated word of the query as a separate AND'd term — a row must contain every word, in any order or position — rather than exposing raw `MATCH` operator syntax to a public search box, or requiring the whole query as one exact contiguous phrase (which would silently return nothing for almost any realistic multi-word search). SQLite FTS5 does this via per-word quoted phrases; MySQL boolean mode via `+word1 +word2` — same semantics, different syntax.

> **`innodb_ft_min_token_size`.** `MysqlBibleReader` additionally drops any word shorter than MySQL's actual configured `innodb_ft_min_token_size` (default 3, read at query time via `SELECT @@innodb_ft_min_token_size`) from the required set before searching. InnoDB never indexes a word below that length, so a required `+word` term for one recreates the exact-match failure this whole design avoids — confirmed against a real MySQL server: `+amor +de +Dios` returned nothing until "de" was dropped. Spanish is full of words this short (`de`/`la`/`el`/`en`/`un`/...), so this isn't an edge case.

`TAW\Core\Rest\BibleEndpoint` resolves which reader it queries — SQLite first, MySQL otherwise — through a filter, so a theme can override either the pick itself or supply an entirely different implementation:

```php
add_filter('taw_corpus_bible_reader', function () {
    return new MyThemeBibleReader(); // any BibleReaderInterface implementation
});
```

The filter's return is narrowed via `instanceof BibleReaderInterface`, falling back to the computed default (SQLite-or-MySQL) if a filter callback returns something else. `BibleReader` itself is not `final` — every internal fetch method is `protected`, `FILENAME` is overridable — so a theme can also subclass it directly (different installed filename, different fetch behavior) without a taw-core fork.

### `GET /wp-json/taw/v1/bible/books`

Every book, grouped by testament then division — the shape a books-list nav needs directly.

### `GET /wp-json/taw/v1/bible/books/{slug}/chapters/{n}`

One chapter: `{book, chapter_number, verses, sections, notes}`. 404 if the book slug or chapter number doesn't exist.

### `GET /wp-json/taw/v1/bible/search?q=...&scope=verses|notes&limit=20`

Full-text search (`scope` defaults to `verses`; `limit` is clamped to 1-50) — SQLite FTS5 or MySQL `FULLTEXT`, whichever backend is installed.

All three routes 404 with `{"error": "No Bible corpus is installed."}` until `corpus:install` has been run. **Public** (no auth — this is public Scripture text) but rate limited regardless: 120 requests/10 min per IP for `books`/chapter reads, 30 requests/10 min per IP for `search` (a heavier query, and a more attractive scraping target).

---

## Catechism Reader Corpus

One level deeper than [Bible Reader Corpus](#bible-reader-corpus)'s book → chapter → verse: a catechism's part → section → chapter → numbered question/answer. Unlike the single-installed Bible, this is explicitly **edition-parameterized** from day one — more than one catechism (the Catechism of Saint Pius X today, others later) can be installed side by side. Same storage/install/REST posture and the same two-backend split as the Bible corpus, applied one navigational level deeper.

**Opt-in** — call `TAW\Core\Rest\CatechismEndpoint::enable()` in the theme's `customizations.php` before `Theme::boot()`.

### Editions

`TAW\Core\Corpus\Catechism\CatechismEditions` is the one place valid edition slugs are declared — a plain, developer-curated array, not admin-configurable, same posture as the Bible's fixed filename:

```php
'pius-x' => ['filename' => 'catechism-pius-x.sqlite', 'name' => 'Catecismo Mayor de San Pío X'],
```

Adding a second edition is one new array entry plus installing its own `.sqlite` file or export — no other code in this namespace changes. `GET /wp-json/taw/v1/catechism/editions` lists every registered edition, installed or not.

### Installing an edition

`taw catechism:install <edition> <path> [filename]` — the same two source formats as `corpus:install`, scoped to one edition at a time:

```bash
# Raw .sqlite — needs pdo_sqlite on THIS host:
taw catechism:install pius-x /path/to/catechism-pius-x.sqlite

# Portable JSON export — any host, no pdo_sqlite required here at all:
taw catechism:export /path/to/catechism-pius-x.sqlite /path/to/export.json
taw catechism:install pius-x /path/to/export.json
```

Unlike the Bible's five MySQL tables (one corpus, one table-set), `MysqlCatechismInstaller` writes into **one shared table-set across every edition** — each row carries both `edition` and the source file's own `source_id` (`UNIQUE (edition, source_id)` stands in for the source's primary key, since two independently-exported editions can both legitimately use `id = 1`). Re-running `catechism:install` for one edition only ever touches that edition's own rows: `reload()` issues `DELETE FROM ... WHERE edition = ?`, not `TRUNCATE TABLE` — DML, not DDL, so it carries none of the implicit-commit caveat `MysqlBibleInstaller`'s per-table `TRUNCATE` has. That makes the transaction wrapping around a catechism install a genuine cross-table atomicity guarantee: a failure partway through actually rolls back every `DELETE`/`INSERT` the run issued, not just the table it happened to be mid-way through.

Every `$wpdb->query()` call is checked the same way `MysqlBibleInstaller` learned to check it in production — a `false` result throws with `$wpdb->last_error`, and `install()` returns row counts read back via `COUNT(*)` after the import, never the input export's own counts.

### Reading an edition

`TAW\Core\Corpus\Catechism\CatechismReaderInterface` — implemented by `CatechismReader` (SQLite) and `MysqlCatechismReader` (MySQL fallback), the same independent-implementation choice as the Bible reader. Every method takes `$edition` explicitly rather than assuming a single installed catechism:

```php
$reader = new TAW\Core\Corpus\Catechism\CatechismReader();    // or MysqlCatechismReader() — same contract

$reader->parts('pius-x');                     // full part → section → chapter tree; each chapter carries its own paragraph_count
$reader->chapter('pius-x', 12);                // one chapter's question/answer paragraphs + part/section breadcrumb
$reader->searchParagraphs('pius-x', 'gracia'); // full-text search across both question_text and answer_text
```

`MysqlCatechismReader` reuses `MysqlBibleReader`'s `innodb_ft_min_token_size` short-word filtering from the start rather than rediscovering the same production gap — see [Bible Reader Corpus](#bible-reader-corpus)'s note on that setting.

`TAW\Core\Rest\CatechismEndpoint` resolves the reader the same SQLite-first, filterable way `BibleEndpoint` does, via the `taw_corpus_catechism_reader` filter.

### Routes

- `GET /wp-json/taw/v1/catechism/editions` — every registered edition, installed or not.
- `GET /wp-json/taw/v1/catechism/{edition}/parts` — the full navigable tree for that edition.
- `GET /wp-json/taw/v1/catechism/{edition}/chapters/{id}` — one chapter's paragraphs + breadcrumb.
- `GET /wp-json/taw/v1/catechism/{edition}/search?q=...&limit=20` — full-text search (limit clamped 1-50).

An unknown edition slug 404s with `{"error": "Unknown catechism edition."}`; a known-but-not-yet-installed edition 404s separately with `{"error": "This catechism edition is not installed."}` — kept distinct so a misconfigured `customizations.php` doesn't look identical to "just hasn't been installed yet." **Public** (no auth), rate limited the same as the Bible routes: 120 requests/10 min per IP for reads, 30 requests/10 min per IP for search.

---

## Canon Law Reader Corpus

A Code of Canon Law — divisions (libro → parte → sección → título → capítulo → artículo, nesting to any depth, levels skipped freely) holding numbered canons. Same storage/install/REST posture and the same two-backend split as the [Catechism Reader Corpus](#catechism-reader-corpus), edition-parameterized from day one (the 1983 Code today; the 1917 Code can be added as a second edition).

**Opt-in** — call `TAW\Core\Rest\CanonLawEndpoint::enable()` in the theme's `customizations.php` before `Theme::boot()`.

### Editions

`TAW\Core\Corpus\CanonLaw\CanonLawEditions` is the one place valid slugs are declared — a plain developer-curated array:

| Slug | Name | Installed filename |
|---|---|---|
| `cic-1983` | Código de Derecho Canónico (1983) | `canon-law-cic-1983.sqlite` |

### Installing an edition

```bash
# Host with pdo_sqlite — copies the file into taw-private/corpus/
taw canon-law:install cic-1983 /path/to/codigo_1983.sqlite

# Host without pdo_sqlite — export on a machine that has it, install the JSON into MySQL
taw canon-law:export /path/to/codigo_1983.sqlite /path/to/export.json
taw canon-law:install cic-1983 /path/to/export.json
```

The source is the proofreading app's `corpus:export` file: tables `divisions` (`id`, `parent_id`, `kind`, `title`, `order`), `canons` (`id`, `division_id`, `number`, `text`), `canons_fts`, and a `meta` key/value table (`surface`, `slug`, `release_channel`, `source_revision`, `generated_at`, …). Before installing, `canon-law:install` checks the export is what it claims to be: `meta.surface` must be `canon_law` (a Bible or Catechism export is refused), and a `.sha256` sidecar next to a `.sqlite` source (`<file>.sqlite.sha256` or `<file>.sha256`, `sha256sum` format) must match. `canon-law:export` carries `meta` into the JSON so the MySQL path gets the same check. MySQL storage is one shared table-set across editions (`taw_corpus_canon_law_divisions` / `_canons` / `_meta`), reloaded per edition inside one real transaction, exactly like the Catechism installer.

### Reading an edition

`TAW\Core\Corpus\CanonLaw\CanonLawReaderInterface` — implemented by `CanonLawReader` (SQLite) and `MysqlCanonLawReader` (MySQL fallback):

```php
$reader = TAW\Core\Rest\CanonLawEndpoint::reader('cic-1983'); // SQLite or MySQL, filterable
$reader->divisions('cic-1983');            // tree: id, kind, title, order, canon_count (own), canon_from/canon_to (subtree), children
$reader->division('cic-1983', 189);        // one division's OWN canons + breadcrumb (null if it has none)
$reader->canons('cic-1983', [1055, 1056]); // canons by number, each with division_id + breadcrumb
$reader->searchCanons('cic-1983', 'matrimonio', 20);
$reader->meta('cic-1983');                 // the export's provenance, e.g. release_channel
```

Canons can hang off any level, not only a leaf (Book I's cc. 1–6 sit directly on the Book), which is why each division carries its own `canon_count` next to the subtree range. Divisions with no canon anywhere under them are pruned.

**Amended canons.** The source edition marks amended text inline, and the marks survive the export as plain characters: a lone `n ` before or after a paragraph sign, a leading `- ` on every canon of Book VI (replaced in 2021), the printed legend line `(n Indica que el texto corresponde a la nueva versión)`, and a trailing `[Redacción original …]:` block carrying the pre-amendment wording. Both readers pass every canon through `TAW\Core\Corpus\CanonLaw\CanonText::parse()`, so a canon is always `{number, text, amended, amendment}`: `text` is clean, `amended` is a boolean, and `amendment` is `{note, original_text}` (the bracketed heading naming the motu proprio, and the original wording, which is null when the source gives only the heading) or null. The raw text is stored unchanged in both backends; parsing happens at read time, so SQLite and MySQL can't drift apart.

### Routes

- `GET /wp-json/taw/v1/canon-law/editions` — every registered edition, plus `installed`, `release_channel`, `source_revision`, `generated_at` (a theme can label a `beta` export as provisional).
- `GET /wp-json/taw/v1/canon-law/{edition}/divisions` — the division tree.
- `GET /wp-json/taw/v1/canon-law/{edition}/divisions/{id}` — one division's own canons + breadcrumb.
- `GET /wp-json/taw/v1/canon-law/{edition}/canons?numbers=1055,1056` — canons by number (max 50).
- `GET /wp-json/taw/v1/canon-law/{edition}/search?q=...&limit=20` — full-text search (limit clamped 1-50).

Same distinct 404s for unknown vs. not-installed editions as the Catechism routes. **Public**, rate limited: 120 requests/10 min per IP for reads, 30/10 min for search.

### Chatbot tool

When the endpoint is enabled and an edition is installed, `RagChatEndpoint` also offers the model `lookup_canon_law` (`TAW\Core\Rag\Tools\CanonLawLookupTool`): fetch canons by number, or search by Spanish keywords. It answers with each canon's number, location, text and amendment, so the model can cite "c. 1055 § 1". It's a dedicated tool rather than a knowledge base for two reasons: the generic SQLite ingestor embeds TEXT columns only and would drop the integer canon number, and the tool reads through the MySQL fallback, so it also works on hosts without `pdo_sqlite`.

---

## Static Export & Headless CORS

`export:static` only freezes what's actually static: rendered page/post HTML, Vite assets, and uploads. Forms (`admin-ajax.php?action=taw_form_*`) and search (`GET /taw/v1/search-posts`) stay dynamic by design — they keep hitting this WordPress install, over the network, exactly as before. That's the right call: there's no server at a static host to answer them otherwise.

**`export:static` bakes the absolute WordPress URL into every form `action` and search `fetch()` call, unconditionally — this is not affected by `TAW_HEADLESS_ORIGINS` in either direction.** That constant doesn't change *where* those requests go; it only changes whether the *browser* is allowed to let them complete once the page is loaded from a different origin than this WordPress install. Without it, the request still fires at the WordPress domain — the browser's CORS preflight/response check just fails and blocks it client-side. With it set for the exported bundle's actual origin, that block goes away. If you're debugging "the exported form/search doesn't work," check this distinction first: a request that never left the browser (CORS block) and a request that 404s at the WordPress domain are different failures with different fixes.

Once the exported bundle is deployed to a **different domain** than this WordPress install, those requests become cross-origin and the browser will block them until CORS is explicitly opened up — off by default, same posture as Turnstile:

```php
// wp-config.php
define('TAW_HEADLESS_ORIGINS', 'https://my-site.pages.dev');
// or a comma-separated list:
define('TAW_HEADLESS_ORIGINS', 'https://my-site.pages.dev,https://staging.my-site.pages.dev');
```

`TAW\Core\Rest\Cors::register()` (wired into `Theme::boot()`, no-op unless the constant is set) handles both surfaces differently, on purpose:

- **REST (`/taw/v1/...`)** — extends WordPress core's own `allowed_http_origins` filter rather than emitting Access-Control headers by hand. Core's `rest_send_cors_headers()` already answers OPTIONS preflights correctly for any origin core considers allowed; this just adds your headless origin(s) to that list.
- **`admin-ajax.php`** — core has no CORS awareness here at all (same-origin only, always). `Cors` adds the headers itself and short-circuits OPTIONS preflights, but only for `taw_form_*` actions — not opened up for every admin-ajax action on the install.

Never `Access-Control-Allow-Origin: *` — origins are checked against an explicit allowlist and reflected back, which is required anyway once cookies/credentials are ever in play, and is a meaningfully smaller attack surface for form-accepting endpoints than a wildcard.

---

## Helpers

```php
use TAW\Helpers\Framework;
Framework::path('assets/admin.css');   // Absolute path within taw-core
Framework::url('assets/admin.css');    // URL within taw-core
Framework::themePath('resources/');
Framework::themeUrl('resources/');

use TAW\Helpers\Image;
Image::render($attachment_id, 'large', ['class' => 'hero-img', 'loading' => 'lazy']);
Image::preloadTag($attachment_id, 'full');

use TAW\Helpers\Dump;
Dump::dd($value);
Dump::log($value);
```

---

## Dependencies

| Package | Purpose |
|---------|---------|
| `ext-pdo_sqlite` _(optional, suggested)_ | The RAG chatbot's SQLite knowledge-base files (see [Sovereign Hybrid-RAG Chatbot](#sovereign-hybrid-rag-chatbot)) and reference-corpus files (see [Bible Reader Corpus](#bible-reader-corpus)). Not required to install taw/core — each feature checks for it at runtime, and the corpus readers fall back to MySQL. |
| `symfony/console ^7.4` | CLI commands |
| `symfony/process ^7.4` | `wp` command — shells out to the real WP-CLI binary |
| `enshrined/svg-sanitize ^0.22.0` | SVG XSS prevention on upload |
| `spatie/mjml-php ^1.0` _(dev)_ | Email template transpilation |
| `phpstan/phpstan ^2.2` _(dev)_ | Static analysis |
| `szepeviktor/phpstan-wordpress ^2.0` _(dev)_ | WordPress core stubs for PHPStan |
| `phpunit/phpunit ^11` _(dev)_ | Unit test runner |
| `brain/monkey ^2.7` _(dev)_ | Mocks individual WP functions for unit tests, no real WordPress install needed |
| `emailit/emailit-php` _(optional, suggested)_ | Powers `EmailConfig::useEmailit()` (see § "Email") — only needed on sites that opt into it |

**Alpine.js** (every admin-side interactive widget: Metabox fields, Options Page, the Icon picker, Media Folders) is vendored at `assets/vendor/alpine.min.js` (pinned version, currently 3.15.12) and enqueued via `TAW\Support\Alpine::enqueue()` — not loaded from a CDN. `taw/core` is installed on arbitrary client sites, some offline or behind restrictive CSPs, so a CDN dependency for a required admin script isn't safe to assume.

## Fidelity suite

```bash
composer run fidelity   # tests/fidelity/run.sh — also runs in CI (job `fidelity`)
```

A real round trip between two WordPress sites, for [Content Interchange](#content-interchange). Site A gets the fixture theme (`tests/fidelity/theme/`: every field type, a term fieldset, an options page, a post type with a hierarchical taxonomy, menu locations) and `seed.php`: pages three levels deep, two pages named `team`, two `hero.jpg` in different month folders, a `-scaled` upload, blocks holding attachment, post, term and reusable-block IDs, IDs inside groups and nested repeater rows, a wp-admin menu, block navigation, footnotes, the site icon and logo, a second author and a draft. Site B has its IDs offset by 5000 and some of A's records already there, older (`seed-b.php`). A is exported (`--migrate`) and imported into B, and the suite checks that:

1. a second import reports 0 changes;
2. every value in B points at the record it did in A: `keys.php` writes each site's state with every ID as the record it points to, straight from the database (not through the Exporter), and the two files must be equal;
3. B's export, imported back into A, changes nothing;
4. undo returns B to its state before the import.

Needs WP-CLI, PHP with `mysqli` and `gd`, and a MySQL server; set `FID_DB_HOST` (e.g. `localhost:/tmp/mysql.sock`), `FID_DB_USER`/`FID_DB_PASS`, and optionally `FID_WP_CORE` (a WordPress directory to copy instead of downloading) and `FID_WORK`. On a failure the snapshots and key dumps stay in `FID_WORK`. A new kind of content the interchange carries belongs in `seed.php`, so the suite guards it.

## Static Analysis

```bash
composer run phpstan   # level 5, src/ only, WordPress-aware — also runs in CI
```

`phpstan-baseline.neon` currently holds 26 pre-existing findings (mostly WP_Post dynamic-property access in `MenuItem`, a Symfony Console helper interface gap, and a few PHPDoc-narrowing false positives) captured when the check was first introduced — don't add newly-introduced errors to it; fix those at the source. Chip away at the baseline over time rather than treating it as permanent.

## Unit Tests

```bash
composer run test   # tests/Unit/ — also runs in CI
```

Uses [Brain Monkey](https://brain-wp.github.io/BrainMonkey/) to stub individual WordPress functions (`add_action`, `get_transient`, `wp_remote_post`, etc.) per test rather than booting a real WordPress install — fast, no MySQL, no network. This is a deliberate division of labor with `taw-theme`'s `bin/ci/smoke-test.php`, which boots a real WordPress + MySQL environment and exercises the full render path against a live theme: this suite covers `taw-core`'s own logic in isolation (validation rule precedence, rate limiting, Turnstile verification), the smoke test covers "does this actually work end-to-end against a real site."

Every file in `src/` starts with `if (!defined('ABSPATH')) exit;` (the standard WordPress direct-access guard) — `tests/bootstrap.php` defines a dummy `ABSPATH` before the autoloader ever loads a class, or the test process would exit the moment one is included. Documented exceptions: `TAW\Core\Boot` (the data-layer entry point — `BootTest` covers it), `Content\*` (autoloaded by `content:*` commands before WordPress boots — see "Content Interchange"), and `TAW\Core\Corpus\Storage`/`TAW\Core\Storage\ProtectedSqlite` (autoloaded by `CorpusInstallCommand` before `require $wpLoad` — see "Reading the corpus"). Each has neither a WordPress dependency of its own nor the guard, and a subprocess regression test (`PreBootAutoloadTest`) asserting it loads with no `ABSPATH` defined at all.

**Reflection is used deliberately** for testing private methods (`Form::validateRules()`, `Form::requiredMessage()`, `Form::emailMessage()`) — see `tests/TestCase::callMethod()`. These stay private by design (internal details of a public API), reflection lets tests verify that logic without widening the class's real surface just to make it testable.

**`Brain\Monkey\Functions` is a namespace of functions, not a static class** — call sites are `Functions\when(...)`/`Functions\expect(...)` (after `use Brain\Monkey\Functions;` imports the namespace), not `Functions::when(...)`. Easy to get wrong once from muscle memory with other mocking libraries; the whole suite failed with "Class not found" the first time for exactly this reason.

**Constants defined via `define()` (e.g. `TAW_TURNSTILE_SITE_KEY`) are process-global and permanent** — a test can't "un-define" one for a later test in the same PHPUnit process. `TurnstileTest` defines them once (guarded, `setUpBeforeClass`) and only tests the configured state; `TurnstileNotConfiguredTest` covers the undefined-constants state in its own class, using `#[RunInSeparateProcess]` on every method so neither class's constant state can leak into the other regardless of run order.
