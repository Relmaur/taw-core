# Upgrading taw/core on an existing TAW site

For the agent (or developer) updating a live TAW site's `taw/core`. It ships inside the package, so after
an update it's at `vendor/taw/core/UPGRADING.md` in the site's theme.

Every 1.x release is a minor or patch release: existing theme code keeps working, and stored data never
changes. A few releases changed defaults, though (a route hidden, a feature made opt-in, fields exposed
over REST). This file lists them by the version you're coming from, so you can check exactly what applies
to the site you're updating.

## How to upgrade

**From taw/core 1.91 on, one command does all of it:** `taw update`. On a new branch it updates
taw/core within the site's policy (`taw.json`), applies the framework files, runs the migrations and the
checks, commits, and opens a pull request — no questions. It refuses to start on uncommitted changes or while
an earlier update is still waiting; if a check fails, nothing is pushed and `.taw/update-report.md` holds the
step-by-step fix (the same file you can hand to Claude). `--plan` says what it would do; `--no-deliver` stops
at the commit. The steps below are what it does, for doing it by hand.

`taw` comes with taw-fleet (`brew install Relmaur/tap/taw-fleet`) and runs the theme's own `vendor/bin/taw`
with the Local site's PHP, from the theme folder or any folder under it (on a pre-1.90 theme it runs
`php bin/taw`). Where it isn't installed (CI, another machine), `vendor/bin/taw` is the same command, run
from the theme folder.

1. **Find the installed version:** `composer show taw/core | grep versions` (or `composer.lock`).
2. **Theme scaffold first (optional, recommended):** run the `update-theme` skill (`taw sync`).
   It syncs `functions.php`, `bin/`, CI and the framework skills, and never touches `Blocks/`, `inc/` or
   templates. For `composer.json`/`package.json`, use its suggestions (`merge` in `sync --json`, since
   v1.78.0) rather than the raw diff: they list only what the scaffold has and the site lacks, never a
   removal, and `--apply-manifests` writes them. Optional starter features (Reactiph with
   `minimum-stability: dev`, the chatbot's `marked`/`dompurify`) are listed as optional: skip those
   unless the site wants them.
   The shared docs also mention `inc/security.php` and `Blocks/Chatbot`, which older sites may not have.
3. **Update the package:** `composer update taw/core --with-dependencies`. The theme's constraint (`^1.0`, or
   `^1.22` and similar on older sites) allows every later 1.x release. `--with-dependencies` (`-W`) lets
   Composer move taw/core's own dependencies too. Without it, a release that needs a newer one (v1.77.0
   needs `enshrined/svg-sanitize ^1.0`) changes nothing and still exits 0 with "Nothing to modify in lock
   file". **Check the version moved** (`composer show taw/core | grep versions`); if it didn't,
   `composer why-not taw/core <version>` says what holds it back.
4. **Run the migrations (taw/core 1.91+):** `taw upgrade --apply`. Each change a release makes
   to a theme ships as a migration that does it for you; anything it shouldn't decide (a file the site
   edited) is listed with the steps, marked "For you". `taw upgrade --explain <id>` says what one
   does, why, how to do it by hand, and how to undo it. Then **read the sections below** for every version
   newer than the one you came from, and do any checks marked **Check** (from v1.91.0 on, a change to a
   theme is a migration, not a check).
5. **Verify:**
   - `composer run test`, and `composer run phpstan` when the theme has it;
   - load the front page and a few pages with forms and blocks (the `visual-check` skill);
   - open wp-admin screens with metaboxes and options pages.
   `wp-content/debug.log` exists only with `WP_DEBUG` and `WP_DEBUG_LOG` on, and most sites keep them off.
   Under Local, read the site's `logs/php/error.log` instead, or turn `WP_DEBUG` on for the check and
   restore `wp-config.php` afterwards.
6. **Commit `composer.lock`**, and only when the site's rules allow it. The live site gets the update on
   its next deploy.

**Under Local by Flywheel,** start the site in Local before running `taw …` commands that need
the database. Since v1.59.2, `taw wp` says so when the site is stopped, and `taw wp db …` reaches
the site's database (before, it failed with `ERROR 2002 … /tmp/mysql.sock`).

**Forms have side effects.** A real submission can send email to a client or create a post. To check
that validation works, prefer a submission that must be rejected (a required field left empty), which
saves and sends nothing. Delete any test entries you create.

Nothing here changes stored data. Meta keys, option names and stored formats are the same in every 1.x
release, so a rollback is `composer update taw/core:<old version>` (or restoring `composer.lock`).

## Quick check: what applies to you

| Coming from | Worth checking |
|---|---|
| < v1.24 | The public users REST route is hidden (user-enumeration hardening) |
| < v1.25 | TAW metabox fields show up over REST; a Tools → TAW Data screen appears |
| < v1.30 | The RAG chatbot needs `RagSettings::enable()` |
| < v1.39.1 | Forms reject an empty required email (a bug fix) |
| < v1.41 | Metaboxes with `tabs` now render as tabs |
| < v1.42 | Performance tweaks register only when the theme boots |
| < v1.56 | taw-core's text has its own translations (the site's own still win) |
| < v1.59.2 | taw-core's Spanish translation now actually loads in classic themes; tabs work by keyboard |
| < v1.76.1 | Options-page and metabox tabs have a new look; check theme CSS that restyles `.taw-tabbed` |
| < v1.81 | Per-IP limits stop trusting `X-Forwarded-For` (sites behind Cloudflare: set `TAW_TRUSTED_PROXIES`); an enabled chatbot needs Turnstile keys and an updated widget |
| < v1.93 | Theme CI fails when a database dump, snapshot or credentials file is committed |
| < v1.99.2 | Sites with Wordfence (or another plugin that bundles Composer) can hit a random "critical error": update |
| < v1.100 | Content snapshots name featured images by path (schema 1.9); update Local and production together before publishing |
| < v1.101 | TAW Settings → Developer Tools gains "Enable Lens" (off); `taw upgrade --apply` adds it to `inc/options.php` |
| < v1.102 | Restart `taw lens` after updating (Lens page protocol 2) |
| < v1.103 | Text typed in the Visual editor of a repeater's WYSIWYG field saves again in the block editor (a bug fix); tabbed repeaters can be reordered |
| < v1.104 | A `{{variable}}` value containing `$1` or `\0` now reaches the email as typed (a bug fix); forms can send no email (`'email' => false`); templates can have optional blocks |
| < v1.104.1 | With Emailit on, emails keep their Reply-To, Cc, Bcc and attachments (a bug fix) |
| < v1.105 | Mail templates can repeat a block once per row of a list (`<!--repeat:name-->`); nothing changes otherwise |
| < v1.105.1 | A publish from taw-fleet that deletes a page or an option reads again (a bug fix); update production |
| < v1.106 | Forms can redirect after a successful submit (`'redirect'`); three opt-in SEO filters; `content:import --staged` dry runs list staged files as sideloaded (a bug fix); nothing changes otherwise |
| < v1.106.1 | `content:import --staged` dry runs list a file that isn't in the folder as missing, as the apply does (a bug fix) |
| < v1.107 | Re-importing staged media no longer duplicates it; a partial import record leaves the rest of the post alone (two bug fixes); forms: a select's empty choice, `autocomplete`, `messages.general`, `taw_form_css_enqueue`, all opt-in |
| < v1.109 | A block theme's block shows a plain `.css` or view `.js` that Vite didn't build, instead of logging it as missing; the parts that TAW Studio's themes need, off everywhere else |
| < v1.109.1 | A number field that is left or made empty is stored empty instead of as 0 (a bug fix) |
| < v1.109.2 | Sites with the data panel: saving a post there stored 0 in its empty number and range fields (a bug fix) |
| any | New, opt-in features you may want (see the end) |

## Per version

### v1.24.0: the public users REST route is hidden
`Theme::boot()` calls `Hardening::hideUsersEndpoint()`: anonymous requests to `/wp/v2/users` and
`/wp/v2/users/<id>` get a 404. Logged-in access and `/wp/v2/users/me` are unchanged.

**Check:** does the front end or an integration fetch users anonymously?
`grep -rn "wp/v2/users" --include=*.{php,js,ts,tsx} . | grep -v vendor`.
If it does, opt out in `inc/customizations.php`:
`add_filter('taw_security_hide_users_endpoint', '__return_false');`.

### v1.25.0: fields over REST, content interchange
- **Every TAW metabox field is registered as REST post meta** (`show_in_rest`). Values of published
  posts appear under `meta` in `/wp/v2/<type>/<id>`, as WordPress shows meta. Structured fields also
  appear decoded as `taw_<id>`. Writes need `edit_post`.
- **Tools → TAW Data** (export and import of a content snapshot) and `GET /wp-json/taw/v1/content/export`
  (capability `export`) appear.

**Check:** if a field holds something that must not be public for published posts, keep it out of
metaboxes, or opt out of REST fields entirely: `add_filter('taw_register_meta_in_rest', '__return_false');`.
Secrets always belong in `wp-config.php` constants.

### v1.30.0: the RAG chatbot is opt-in
**Check:** if the site uses the chatbot (Settings → TAW Chatbot, `POST /taw/v1/chat`), call
`TAW\Core\Rag\RagSettings::enable();` in `inc/customizations.php` before the theme boots. Otherwise it's
off.

### v1.32.1: rich text in metaboxes and options pages
Fixes the admin form breaking when a rich-text value contained quotes (entities are decoded before the
form's initial state is built). Admin only; **nothing to do.**

### v1.33.0 – v1.40.0: forms
All of these are additive:
- `on_submit` receives the submission ID as an optional second argument;
- help popovers and `help_modal`, `submit_icon`, `required_if`;
- several `to_self` recipients;
- per-form `class`, `button_class` and `--taw-span`.

v1.39.1 fixes a bug: a **required `email` field left empty is now rejected** instead of saving blank.

**Check:** only forms with a required `email` field are affected (`php bin/taw inspect` lists the
forms). For each one that a published page shows, send it with the email empty and the other fields
filled, and expect "… is required." Nothing is saved or sent. Skip forms that no page shows.

### v1.41.0: metabox tabs render
A `Metabox` config with `'tabs' => [...]` was rendered as a flat list before; it now shows tabs. Fields
no tab lists stay visible above the tab bar, so nothing disappears and saving is unchanged.
Options-page tabs always worked.

**Check:** `grep -rn "'tabs'" Blocks/` shows which metaboxes change; open one of those posts in wp-admin.

### v1.42.0: data layer boot
`Theme::boot()` / `Theme::bootstrapFullSite()` now also run `TAW\Core\Boot::data()`. It adds nothing new
for a site already past v1.25. The Performance tweaks (block CSS dequeue, emoji removal, preloads)
register when the theme boots, not when Composer loads.

**Check:** only if the theme never calls `Theme::boot()` or `bootstrapFullSite()` (no TAW site does)
does it need `define('TAW_PERFORMANCE_AUTOLOAD', true);` in `wp-config.php`.

### v1.43.0 – v1.48.1: schema registry, editing policies
Both are opt-in: post types, fieldsets and options pages can now be defined in PHP or
`taw-schema/*.json`, and editing policies apply only through `Boot::editing()`. Neither changes an
existing site. With `WP_DEBUG` on, a schema field that shares an id with another field gets a notice.

### v1.49.0: shared Vite adapter
It adds `TAW\Core\Assets\Vite` for block themes. `ViteLoader` moves its dev-server check into
`Assets\DevServer` and behaves as before, including the hot-file-only detection (since v1.16.84).
**Nothing to do.**

### v1.51.0: the data panel
TAW fields can show in a block-editor sidebar instead of metaboxes. It's **off unless a fieldset asks for
it**, so a classic site sees no change. Repeater values written through REST, the visual editor,
`fields:set` or `content:import` now keep nested repeaters, files and post selects inside rows; before,
those were lost.

### v1.52.0 – v1.54.0: qualified fields, terms, users
- Fields have qualified ids (`fieldset.field`).
- Fieldsets can target terms (`term:<taxonomy>`) and users (`user`).
- Content snapshots use format 1.2 (older snapshots still import).

All of it is additive. The one fix: `fields:set` and `content:import` wrote group sub-fields to the
wrong key (`_taw_{sub}` instead of `_taw_{group}_{sub}`).

**Check:** skip this if the site has no `group` fields (`grep -rn "'group'" Blocks/ inc/`). Otherwise,
list the posts where a group sub-field's value sits under the bare key. This asks the field registry, so
ordinary leftover `_taw_` meta doesn't show up:

```bash
php bin/taw wp eval-file - <<'PHP'
<?php
foreach (get_post_types() as $type) {
    foreach (\TAW\Core\Metabox\Metabox::fieldsFor('post', $type) as $key => $f) {
        if (empty($f['parent_group'])) { continue; }
        $bare = substr($key, 0, -strlen($f['field_key'])) . $f['id'];
        foreach (get_posts(['post_type' => $type, 'post_status' => 'any', 'numberposts' => -1, 'meta_key' => $bare, 'fields' => 'ids']) as $id) {
            printf("%s #%d: %s is set, the field reads %s (%s) -> fields:set %d %s\n", $type, $id, $bare, $key,
                get_post_meta($id, $key, true) === '' ? 'empty' : 'also set', $id, $f['qualified_id']);
        }
    }
}
PHP
```

**If it finds some, the bare key may be the only copy of the data**, so the page shows nothing (or a
block's default) where the value should be. The fix is a data change, so ask first:
1. `php bin/taw fields:set <id> <qualified id> "<value>" --dry-run`, then without `--dry-run`;
2. check that the page shows the value;
3. delete the bare key: `php bin/taw wp post meta delete <id> <bare key>`.

Do the same on production, which needs its own access. Also check the block: if its `getData()` reads the
group with `getMeta($postId, '<group>')` (a single `_taw_<group>` key), it never sees the stored
sub-fields. Read them with `$this->fields($postId)->field('<group>')->value()` instead.

### v1.55.0: options pages over REST
It's opt-in per page (`'rest' => 'private' | 'public'`); pages without it expose nothing.

### v1.56.0: taw-core's own translations
taw-core's admin and form text uses the `taw-core` text domain and ships a partial Spanish translation
(about 20 of the most visible strings, such as "Add Row" and "%s is required."; the rest stay in
English). **The theme's own translations still win.** If `languages/es_MX.po` translates a taw-core
string, that wording stays.

In classic themes the bundled file didn't load until v1.59.2 (see below), so from v1.56.0 to v1.59.1
only the theme's own `.po` translated taw-core text.

**Check:** nothing to do. You no longer need to add taw-core strings to the theme's `.po`, though
existing entries are harmless.

### v1.57.0 – v1.59.0: typed reads, the link field
These are new APIs, and nothing existing changes:
- `Taw::post()->field('x')` returns typed, escaped values (see "Reading fields" in the README / docs);
- `$this->fields($postId)` in blocks;
- `Taw::term()`, `Taw::user()`, `Taw::option()`;
- a `link` field type.

**When adopting them in an existing block:**
- keep `getData()` returning plain values (`->text()`, `->bool()`, `->image()->url()`,
  `->link()->url()`), so the template's `esc_html()` calls and the block's unit test stay valid;
- **never pass a `Value` to `esc_html()`/`wp_kses_post()`**, because it's already escaped. Echo it
  directly, or escape `->text()`;
- converting a block from three fields (URL, label, new tab) to one `link` field changes the stored
  data: it needs a content migration, so treat it as a site change, not part of the upgrade.

### v1.59.2: fixes found by the first fleet upgrade
- **taw-core's Spanish translation loads in classic themes.** taw-core sits in the theme's `vendor/`, and
  for a path inside the theme WordPress looked for `es_MX.l10n.php` instead of `taw-core-es_MX.l10n.php`.
  Spanish sites now show the bundled wording for strings their own `.po` doesn't translate.
- **`bin/taw wp db …` works under Local**, and `bin/taw wp` says when the Local site is stopped.
- **Metabox and options-page tabs work by keyboard** (Tab to the active tab, arrows to move, Enter or
  Space to select). They look the same.
- **`php bin/taw sync` keeps a site's own skill** (`owner: site`) when a framework skill with the same
  name appears. Before, it replaced it. The report names the clash, and the framework copy isn't
  installed until the site renames or removes its own.

**Check:** on a Spanish site, open a form with a required field and leave it empty: the message is in
Spanish.

### v1.60.0: Block Bindings (`taw/field`)
New and additive: core blocks can show TAW fields through the `taw/field` Block Bindings source (see
"Block Bindings" in the README). `Boot::data()` registers it on `init`, so the theme's hook list gains
one line. Nothing renders differently until a block uses it.

**Check:** nothing to do. If you keep private data in a post, term or options field, add
`'bindings' => false` to it; user fields never bind unless they say `'bindings' => true`.

### v1.61.0: Block Bindings in the editor
Bound blocks preview their value in the block editor. Connectable blocks get a "TAW field" toolbar button and an Options menu (⋮) item "Connect to TAW field…", and the Attributes panel lists TAW fields to bind.
The theme's hook list gains two lines (`rest_api_init` for the preview route, and
`enqueue_block_editor_assets` for the editor script). **Nothing to do.**

### v1.62.0: `allowBound` in editing policies
An editing policy's content rule can now say `allowBound`: blocks clients may add only bound to a
`taw/field` (they appear as "Field …" blocks in the inserter). The key was reserved and rejected before,
so no existing policy uses it; no preset sets it. No hooks change. **Nothing to do.**

### v1.63.0: dynamic tags (server side)
Inline `<span class="taw-tag" data-taw-tag='…'>` elements in content now render live values (see "Dynamic
tags" in the README). The theme's hook list gains two lines: `render_block` (skips any block without a
tag) and `register_block_type_args` (adds `postId`/`postType` context to rich-text blocks). Content
without tags renders exactly as before. **Nothing to do.**

### v1.64.0: expressions
Tags and `taw/field` bindings accept expressions, `{"expr": "Published on @post.date.format('Y')"}` (see
"Expressions" in the README). No hooks change; existing tags and bindings are unchanged. **Nothing to do.**

### v1.65.0: the TAW data popup
The block toolbar's database button opens the TAW data popup (Fields and Expression tabs, inline chips or
block text), replacing v1.61's "TAW field" dropdown. The ⋮ menu's "Connect to TAW field…" stays. The
theme's hook list gains one line (`enqueue_block_assets`: the chip style in the editor canvas, admin only).
Options-page field registry entries gain `option_page_title`. **Nothing to do.**

### v1.65.1: chip popover fixes
A chip's popover closes after **Save** or **Refresh**, and on Escape or a click elsewhere. Removing a chip (its
**Remove** button, Backspace or Delete) no longer throws an error in the editor. **Nothing to do.**

### v1.66.0: conditions
Chips, bound block text and whole blocks can carry a condition (ADR-0013; see "Conditions" in the README).
New values `@viewer.logged_in`, `@viewer.role`, `@date.today`, `@date.now`. The theme's hook list gains one
line (`render_block` at priority 9: `BlockVisibility`); blocks and chips without a condition render as
before. `@viewer.*` values vary per visitor, so check the page cache varies by login before using them.
**Nothing to do.**

### v1.67.0: conditions in the editor
The TAW data popup gains a **Visibility** tab and a **Show only when…** section (Expression tab and chip
editor); every block's sidebar gains **TAW visibility**. Conditional blocks and chips are marked in the canvas.
No hooks change. **Nothing to do.**

### v1.67.1: conditions preview in templates
In the Site Editor, a template's conditions are checked against the latest post of its type (as its field
previews are), not against the template itself, which always read "hidden". **Nothing to do.**

### v1.68.0: the TAW Loop blocks (server side)
`taw/loop`, `taw/loop-item`, `taw/loop-empty` and `taw/loop-pagination` render repeater rows, related posts,
queries, terms and images (ADR-0014; see "TAW Loop" in the README). The theme's hook list gains two lines
(`init`: block registration; `register_block_type_args`: every block type also `uses_context`
`taw/loopItem`, `postId` and `postType`). Checkbox values now read as `1` inside loops (`@row.x`). The editor UI
comes in v1.69.0. **Nothing to do.**

### v1.69.0: the TAW Loop in the editor
Insert **TAW Loop** from the inserter: a setup (source, field, starting design), a sidebar (source, order,
limits, pages, filter, layout), live previews of every item, and Row/Loop values in the TAW data popup. The
preview route gains `POST taw/v1/loop/render` (same permissions as `bindings/preview`). No hooks change.
`{"row": …}` and `{"loop": …}` bindings count as bound for `allowBound`. **Nothing to do.**

### v1.69.1: an empty loop shows nothing
A TAW Loop with no items and no **No items** block now renders nothing (it used to leave an empty wrapper).
**Nothing to do.**

### v1.69.2: metabox field changes reach repeaters
The gradient-text and HubSpot form fields' change events bubble, so a repeater row holding one saves its edits
(#84). **Nothing to do.**

### v1.69.3: `Performance` is a normal class
`src/Support/performance.php` became `src/Support/Performance.php` (PSR-4); only the `TAW_PERFORMANCE_AUTOLOAD`
escape hatch stays file-autoloaded. Hooks are identical. **Check:** nothing, unless a theme `require`s the old
file path directly (none of ours do).

### v1.70.0 – v1.73.0: formulas and functions in expressions
Expressions gain formulas `@( … )` and function calls `@fn( … )`: arithmetic, comparisons, `if()`, about 45
functions (numbers and money, dates, text, lists) and a theme filter for your own, `taw_expression_functions`
(ADR-0015; see "Expressions" in the README). Expressions also fill links and images (v1.72.0), and the
Expression tab gains the **ƒ Functions** picker (v1.73.0). Every v1 expression reads as before. No hooks
change. **Nothing to do.**

### v1.73.1: Spanish, complete
Every taw-core string has an es_MX translation. **Nothing to do.**

### v1.73.2: the TAW data popup is a dialog
It opens in the middle of the screen (close it with ×, Escape or a click outside), and conditional blocks no
longer show a blue box on hover. **Nothing to do.**

### v1.74.0: dynamic block settings (server side)
A block's `metadata.tawSettings` sets its classes, colors and HTML attributes from expressions at render time
(ADR-0016; see "Dynamic block settings" in the README). The theme's hook list gains one line (`render_block` at
priority 11: `BlockSettings`); blocks without settings render as before. Button new-tab/rel and post-date
bindings accept expressions. **Nothing to do.**

### v1.75.0: dynamic block settings in the editor
Every block's sidebar gains **TAW dynamic settings**, and the TAW data popup's **Use it for** gains more targets
(new tab, rel, caption, title, navigation link, post date). No hooks change. **Nothing to do.**

### v1.76.0: the Code of Canon Law corpus
New and opt-in: `TAW\Core\Rest\CanonLawEndpoint::enable()` serves `taw/v1/canon-law/*`. It reads a Code installed with `bin/taw canon-law:install <edition> <.sqlite|.json>`, which goes to MySQL on hosts without `pdo_sqlite`. `bin/taw` gains `canon-law:install` and `canon-law:export`; themes register them in `bin/taw` (taw-theme v1.12.42). When the endpoint is enabled and an edition is installed, the chatbot gains a `lookup_canon_law` tool, and `ChatOrchestrator`'s system prompt no longer names specific corpora. No hooks change for sites that don't enable it. **Nothing to do.**

### v1.76.1: tabs look like tabs
Options-page and metabox tabs are a row of labels with the active one underlined in the admin color (they were
bordered boxes with faded labels); on narrow screens the row scrolls sideways. Markup and keyboard behavior are
unchanged. **Check:** a theme that restyles `.taw-tabbed .tabs` or `.tab-title` in its own admin CSS.


### v1.77.0: `hub:install` and `hub:enroll` retired

taw-hub was retired (2026-10-08). Both commands are now hidden stubs that print what replaced them
and exit 1; nothing else changed. If your theme's `bin/taw` still registers them, it keeps working;
`php bin/taw sync` brings the scaffold's `bin/taw`, which no longer does.

What replaced them: the companion ships with the theme as an mu-plugin. Add the VCS repository
`https://github.com/Relmaur/taw-hub-companion`, require `"taw/hub-companion": "^0.3"`, put the
fleet key in `extra.taw-companion.keys`, and have your deploy copy
`vendor/taw/hub-companion/mu-loader/taw-companion.php` to `wp-content/mu-plugins/`. Then delete the
regular TAW Hub Companion plugin. taw-fleet reads the site (`taw-fleet live`).

Also in v1.77.0: `enshrined/svg-sanitize` moves to `^1.0` (1.0.0 fixes three advisories against
0.22.0, which current Composer refuses to install). Same API; SVG uploads are sanitized as before,
with the DTD stripped first.

**Check:** `composer audit` reports no advisories for svg-sanitize, and `php bin/taw list` doesn't
show `hub:install`/`hub:enroll`. Run before the scaffold sync, the theme's old `bin/taw` still
registers them, and `php bin/taw hub:install` prints the retirement notice. After the sync, the new
`bin/taw` doesn't register them at all ("There are no commands defined in the hub namespace"). Both
are a pass.

### v1.78.0: `sync` suggests composer.json/package.json changes

`php bin/taw sync` now compares `composer.json` and `package.json` with the scaffold by rule instead of
leaving a raw diff to judge (`resources/update-manifest.json` § `manifestMerge`). Each gets a `merge`
entry in `--json`:
- `add`: keys or repositories the scaffold has and the site lacks;
- `bump`: dependencies whose scaffold constraint is higher;
- `review`: other differences (a changed script, an autoload path), for a person to decide;
- `optional`: Reactiph and chatbot lines, never suggested;
- `site_only`: how many of the site's own keys it kept.

Nothing is ever removed, and `name`, `extra` and other sections outside the rules are never read, so a
site's own dependencies and its `extra.taw-companion` key stay. `--apply-manifests` writes `add` and
`bump`, keeping the file's indentation; `--apply` still never writes Tier 2. Nothing changes unless you
use the new flag.

**Check:** none needed. To see it, `php bin/taw sync` lists the suggestions under `composer.json` and
`package.json` (often "nothing to apply").

### v1.78.1: upgrading needs `--with-dependencies`

Docs only. "How to upgrade" now says `composer update taw/core --with-dependencies`. A site coming from
before v1.77.0 with `enshrined/svg-sanitize` 0.22.0 in its lock otherwise stays where it is without an
error. The v1.77.0 check also covers a theme whose `bin/taw` was already synced.

**Check:** none.

### v1.79.0: content imports keep what they're given

Content Interchange fixes, import side, plus snapshot schema 1.3. Nothing changes for sites that
don't import content. What an import now does differently:

- Content keeps embeds, SVG and forms, and `&` stays `&`. `content:import` runs as the first
  administrator (`--user` picks another).
- Comments aren't duplicated on every import, and keep their dates.
- Password-protected posts stay protected. Date-only and term-only changes travel, and terms removed
  at the source are removed.
- A failed post write no longer writes its fields onto post 1. A user keeps their role when the source's
  role doesn't exist here. Unregistered fields and array options arrive as they left.

**Check:** if you keep content snapshots from before v1.79.0, they still import. A 1.3 snapshot fed to
an older taw/core is imported best-effort (the password and the empty-taxonomy lists are ignored).

### v1.80.0: field defaults, and saving them as records

New and opt-in: a metabox or options page can declare `'defaults' => ['field_id' => value]`. While a
field has nothing stored, the getters return its default and the edit screen shows it. Tools → TAW
Data → *Defaults* (or `php bin/taw content:defaults --apply`) writes them into the empty fields, with
an undo. Nothing changes for a site that declares no defaults.

**Check:** none. To use it, move a block's `getMeta(...) ?: 'text'` fallbacks into its metabox's
`defaults` and drop the `?:`; the page should render the same (README → Metabox System → Defaults). For
`content:defaults`, add `$app->add(new ContentDefaultsCommand($themeDir));` to `bin/taw`, or sync it
(`php bin/taw sync`).

### v1.80.1: field defaults treat `'0'` and `'[]'` as empty

Only for sites using v1.80.0's `defaults`. A field now falls back to its default for every value a
`?:` fallback treated as empty, including `'0'` (an image field saved blank) and `'[]'` (a repeater
saved with no rows); a checkbox's `'0'` still counts as unchecked. In v1.80.0 those kept the empty
value, so a page whose fallbacks moved into `defaults` could lose an image or a list, and
`content:defaults` skipped those fields.

**Check:** none.

### v1.81.0: client IPs can't be spoofed; the chatbot gets a budget and a human check

**Every site.** Rate limits (forms, page passwords, corpus endpoints) and the IP saved with form
submissions now come from `REMOTE_ADDR`. `X-Forwarded-For` is read only when the request comes
through a trusted proxy: private and loopback addresses by default, plus anything in
`TAW_TRUSTED_PROXIES`. Before, any client could send `X-Forwarded-For` and dodge every per-IP limit.

**Check:** a site behind Cloudflare or another public proxy must list it in `TAW_TRUSTED_PROXIES`
(see README § Security / Hardening), or all visitors share one rate-limit bucket. To check: submit a
form yourself and compare the IP saved on the submission with your own public IP (sites with the
chatbot: **TAW Chatbot → Usage** shows it directly).

**Sites that call `RagSettings::enable()`** (ADR-0017). `POST taw/v1/chat` now:
- needs a session from `POST taw/v1/chat/session` (Turnstile) in the `X-TAW-Chat-Session` header,
  and refuses every message (`503 not_protected`) while the human check is on and
  `TAW_TURNSTILE_SITE_KEY`/`TAW_TURNSTILE_SECRET_KEY` are missing;
- stops at a $1/day, $10/month budget and stricter limits (1000-character messages, 10 per 10 min and
  60 per day per visitor, 30 per minute site-wide);
- declines questions unrelated to the site.

**Check:**
1. Define the Turnstile keys in `wp-config.php`, or set **TAW Chatbot → Access → Human Check** to Off.
2. Update the theme's `Blocks/Chatbot` (run Turnstile, send the session header, handle the refusal
   `code`s). The taw-theme scaffold's widget does this.
3. Set the budgets, prices and **Assistant Scope**, then open **TAW Chatbot → Usage** and check
   that "Resolved" is your own IP. A site that saved the settings page before keeps its saved
   **Max Tool-Call Iterations** (the old default was 4, the new one 3); Usage shows the value in force.
4. Register `RagUsageCommand` in the theme's `bin/taw` (`php bin/taw sync` brings it).
5. Ship the widget change and the taw/core bump together: the updated widget calls methods
   (`RagSettings::humanCheck()`, `chatPaused()`, `maxMessageChars()`) that older taw/core doesn't have.

### v1.82.0: content imports map references and URLs

Content Interchange, export and import (snapshot schema 1.4). Nothing changes for sites that don't
move content. What a snapshot from another site (`taw-fleet pull`, a staging copy) now does:

- Post references (`post_select`, query loops, navigation links) point at this site's posts, found
  by slug, instead of keeping the source's IDs. Attachment and term IDs in blocks are mapped too, and
  only in the block attributes that hold them.
- Links to the source site become links to this site; image URLs become this site's copies. Files
  this site doesn't have (yet) keep loading from the source.
- Media is matched by its path under uploads before its filename, so two images with the same name
  in different month folders no longer swap.
- Importing the same snapshot twice reports nothing to change the second time.

**Check:** none on the site itself. The **exporter** runs on the site that's the source of a pull,
so production sites need this release for their snapshots to carry `refs` (what lets `post_select`
values move between sites). Older snapshots still import.

### v1.82.1: a pull settles in one import

Import side. Media is downloaded before the import decides which records already match, so a
record that links to a file arriving in the same import is updated in that import, not the next
one. **Check:** none.

### v1.83.0: content imports carry media metadata

Import side (fidelity Phase 4). An image already on this site gets the source's alt text, caption,
title and description when they differ; the dry run (and `taw-fleet pull`'s preview) lists files to
download, files missing, and metadata changes as `media:<path>` records; and a reference to a file
this site can't get is cleared instead of pointing at whatever attachment has that number here.
Captions keep their markup. **Check:** none.

### v1.84.0: content imports keep page and category trees

Content Interchange, export and import (snapshot schema 1.5, fidelity Phase 5):

- Pages are matched by their path (`about/team`), so two pages with the same slug under different
  parents no longer overwrite each other. A page moved at the source is moved here, not duplicated.
- Parents are set even when the source lists a child before its parent, and a parent removed at the
  source is removed here (pages and categories).
- Category and tag meta outside TAW fields is imported (it was exported, but never written).
- Terms of a private taxonomy the exported posts use arrive with their names.

**Check:** none on the site itself. As with v1.82.0, the **exporter** runs on the source of a pull, so
production needs this release for its snapshots to carry page paths. Older snapshots still import
(pages matched by slug, as before).

### v1.85.0: scoped exports and pushes

Content Interchange (snapshot schema 1.6, fidelity Phase 6):

- `content:export --posts/--types/--since` (and the REST export with `types`/`since`) now leave out
  options and keep only the terms those posts use, so importing a few posts can't overwrite the rest
  of the site's settings. `--with-options` / `--with-terms` restore the old output.
- `content:diff` change-sets carry the source, its references and the media they use: a push maps
  IDs, rewrites links and downloads files. Diffing a scoped snapshot deletes nothing outside its scope.
- An import never sets the front page (or posts page) to a page the site doesn't have.
- A file an import downloaded is recognised on the next import even if WordPress renamed it.

**Check:** scripts that pass `--posts`, `--types` or `--since` and rely on options or every term in
the file need `--with-options` / `--with-terms`. `taw-fleet pull` exports in full and isn't affected.

### v1.86.0: content imports can be undone

Import side (fidelity Phase 7). Every applied import now writes a journal next to its rollback snapshot
in `uploads/taw-private/`, and `content:import --undo --yes` (or *Undo this import* in Tools → TAW Data)
reverses it: values it changed go back, what it created is deleted, what it deleted is recreated, and
anything edited by hand since is kept. A record that fails no longer stops the import; it's listed as
failed. If the rollback snapshot or the journal can't be written, nothing is imported.

**Check:** none. Scripts reading `content:import --json` get new `failed`, `journal` and `error` keys;
without `--json`, the command now exits non-zero when a record failed.

### v1.87.0: content moves carry the site icon, logo and menus

Content Interchange, export and import (snapshot schema 1.7, fidelity Phase 8). A pull, push or
`--migrate` now also carries the site icon and logo, the classic menus built in wp-admin and which
location each sits in, reusable blocks and block navigation menus, and footnotes. Menus a theme builds
in code (stored in `taw_managed_menu_*` options) are left alone. Other plugins' post meta (an SEO
plugin's titles, say) is carried only when asked: `content:export --meta=_wds_`.

**Check:** none on the site itself. As with v1.84.0, the **exporter** runs on the source of a pull, so
production needs this release for its snapshots to carry these.

### v1.87.1: a post picked inside a repeater row is saved

Fix. A `post_select` sub-field in a repeater row could lose the editor's pick: the picker didn't
signal the change, so the row's value only reached the saved repeater if something else in the
form changed afterwards (or the click was quick enough). **Check:** none; re-pick and save any
repeater rows whose post selections went missing.

### v1.87.2: pulls settle when a host drops large files

Fix, import side. A content import now tries a media download three times before giving up (some
hosts cut large files off mid-transfer), and its warning says why a download failed. A post whose
comment or ping status is stored empty at the source (WordPress itself saves the site's default) no
longer shows as changed on every pull. **Check:** none; only the site you import into needs it.

### v1.88.0: a pull carries everything in one run

Content Interchange, import and export, found by the new fidelity suite (`composer run fidelity`, a
two-site round trip in CI). A page or term already here whose only change is a link to a page the same
import creates is now written and linked in that run (before, the link came on the next pull); so is a
front page, posts page or sticky post the import brings to a site without one. Downloaded files keep the
source's month folder, so two files of one name stay two files, and a `-scaled` image arrives under its
own name. An option the source never set (`WPLANG`) is no longer carried, and a site address before a
sentence's period is mapped. **Check:** none; a site that was pulled into before may hold a duplicate
`hero-1.jpg`-style copy or a reference to the wrong one of two same-name files: pull again to set the
references right, then delete the unused copy from the media library.

### v1.89.0: site skills ship with taw/core

taw/core now carries the site skills every TAW site gets (`resources/skills/`: `resolve-comments`,
`perf-audit`). `bin/taw sync` installs them into `.claude/skills/` with the scaffold's skills, and the new
`bin/taw skills:sync [--apply]` installs only these (block themes use it). **Check:** none. To install them
by hand: `php bin/taw skills:sync --apply`, then commit `.claude/skills/`. To undo: delete the two folders
(the next sync puts them back unless you mark a same-named skill `owner: site`).

### v1.90.0: `vendor/bin/taw`, and commands of your own

**What changed.** The `taw` command-line tool now ships with taw/core as `vendor/bin/taw`
(`TAW\CLI\Application`): its command list updates with `composer update taw/core` instead of waiting for a
scaffold release. A theme's `bin/taw` becomes a short file that hands over to it, so `php bin/taw …`
keeps working. Commands you add yourself go through `TAW\CLI\CommandRegistry`, never into `bin/`
(framework-owned, replaced on sync).

**Why.** The theme's own `bin/taw` listed ~28 commands and was synced with `rsync --delete`: a site
couldn't add a command, and a new command needed a scaffold release. This is the first step of making an
update a plain `composer update` (umbrella plan `docs/plans/taw-platform.md` § 5.0).

**Check:** none; nothing a site wrote changes. Run `vendor/bin/taw list` (or `php bin/taw list`): a
classic theme lists 28 commands, a block theme `schema:validate` and `skills:sync` (from v1.91.0: 33 and 6,
with `policy`, `docs:sync`, `configs:sync` (classic only), `upgrade` and `update`).

**By hand** (the scaffold's sync does it for you): replace the theme's `bin/taw` with the scaffold's new
one (taw-theme v1.12.57+ / taw-gutenberg v0.3.59+), or call taw/core directly:
`vendor/bin/taw <command>`. To add a command of your own, put this in a file the theme's
`composer.json` autoloads (`"autoload": {"files": ["inc/cli.php"]}`):

```php
TAW\CLI\CommandRegistry::add(fn (string $themeDir) => new App\Cli\ReportCommand($themeDir));
```

**Undo:** restore the previous `bin/taw` from git (`git checkout <commit> -- bin/taw`); taw/core keeps
working either way.

### v1.91.0: `taw.json`, the site's update policy

**What changed.** A theme can now say, in its own `taw.json`, what an update changes on its own:
taw/core's range (`patch`, `minor`, or `pinned:1.90.0`), framework files, `composer.json`/`package.json`
additions, the framework's sections of the agent docs, which checks must pass, and how the update is
delivered (`pr`, `pr+merge`, `branch`). `bin/taw policy` shows the effective policy in words;
`--init` writes a starter file. `bin/taw update` (below) follows every setting; from v1.91.1 the migrations
follow `scaffold` and `docs` wherever they run. The weekly `theme-framework-sync.yml` doesn't read it yet.

**Why.** So "update this site" can run without asking questions: the site decides once, in a file it
owns and commits, and every updater (the dashboard, the weekly CI job, a person) follows the same rules
(umbrella plan `docs/plans/taw-platform.md` § 5).

**Check:** none. A site without `taw.json` gets the defaults: every 1.x release, framework files
replaced, additions applied, lint + phpstan + test + build, a pull request to merge.

**Also in v1.91.0: CI comes from taw/core.** A theme's `.github/workflows/ci.yml` and `framework-sync.yml`
become stubs of a few lines that call taw/core's shared workflows (`theme-ci.yml`,
`theme-framework-sync.yml` at `@v1`): the checks now update with taw/core. Each check runs only when the
theme has what it checks (phpstan/test scripts, `Blocks/`, `taw-schema/`, a front-end check or build).
The CI scripts move to `vendor/taw/core/resources/ci/`; until a site's taw/core has them, the shared
workflows fall back to the theme's own `bin/ci/`. **Check:** after the sync, the next push runs CI:
it should pass as before. **By hand:** copy the stubs from taw-theme v1.12.58+ (`smoke: true`,
`build: false` for a classic theme) — each workflow's header lists the same checks as commands.
**Undo:** restore the old workflow files from git.

**Also in v1.91.0: agent docs come from taw/core.** `AGENTS.md`, `CLAUDE.md` and the Copilot/Windsurf rules
were full copies of the scaffold's docs (Tier 2: every update meant reviewing their diff). Their framework text now ships with taw/core (`resources/agents/classic/` and
`block/`) and updates with it; the theme keeps short files (marker `taw:agent-doc`) that import it (CLAUDE.md:
`@vendor/taw/core/resources/agents/classic/CLAUDE.md`) or point to it, plus a "This site" section for the
site's own notes, which updates never touch. The `1.91.0/agent-docs` migration converts old copies;
`README.md` is the site's own and no longer synced. In v1.91.0 it replaced every unmarked copy, edited or
not (`sync --apply` too); from v1.91.1 only copies identical to a version the scaffold shipped
(`resources/agents/known.json`), and an edited one is left with the steps for a person. **Check:** if you
had added notes to the old copies, move them under "This site" (the previous text is in git history:
`git log -p -- AGENTS.md`). **By hand:** `php bin/taw docs:sync --apply`, review, commit. **Undo:**
`git checkout <previous commit> -- AGENTS.md CLAUDE.md .github/copilot-instructions.md .windsurfrules`.
When `vendor/taw/core` is a symlink (a path repository in development), Claude Code asks once to allow the
import from outside the project.

**Also in v1.91.0: the Vite and PHPStan base come from taw/core.** A classic theme's `vite.config.js` (92 lines)
and `phpstan.neon` were full copies of the scaffold's (Tier 2). Their base now ships with taw/core
(`classicTheme()` in `resources/vite/taw-vite.mjs`, `resources/phpstan/classic.neon`) and updates with it; the
theme keeps a short file (marker `taw:config`) that loads it, with room for the site's own settings
(Vite's `mergeConfig`; PHPStan parameters merge). The `1.91.0/configs` migration (and in v1.91.0, `sync --apply`)
replaces a file only when it is identical to a version the scaffold once shipped
(`resources/configs/known.json`); a file the site edited is left alone and reported with what to do by hand.
`phpunit.xml` is the site's own and no longer synced. After this, Tier 2 is `composer.json`/`package.json`
only, whose additions and bumps apply by rule. **Check:** after converting, `npm run build` and
`composer run phpstan` pass as before (taw-theme: same 7 build entries). **By hand:**
`php bin/taw configs:sync --apply`; for an edited file, the command prints the steps. **Undo:**
`git checkout <previous commit> -- vite.config.js phpstan.neon`.

**Migrations (v1.91.0).** `php bin/taw upgrade` runs these changes for you after `composer update taw/core`:
`1.89.0/site-skills`, `1.91.0/agent-docs`, `1.91.0/configs` (each: `--explain <id>`). From this release on,
anything a release changes in a theme ships as a migration (`TAW\Update\Migration`), never a manual check.

**`composer update` runs them (v1.91.0).** With `"post-update-cmd": ["TAW\\CLI\\ComposerScripts::postUpdate"]` in the
theme's `composer.json` scripts (taw-theme v1.12.58+ / taw-gutenberg v0.3.60+ have it; sync adds it to older
sites as a `composer.json` addition), every `composer update` ends by running the pending migrations and
printing what it changed and any "For you" step. Not on `composer install`, which only reproduces the lock.
It never fails the update: a migration that fails is reported with `vendor/bin/taw upgrade --explain <id>`.
**By hand:** add that line, or run `vendor/bin/taw upgrade --apply` after updating. **Off:**
`TAW_NO_UPGRADE=1 composer update`, or `"extra": {"taw": {"upgrade": false}}`. A site pinned below 1.91
(`taw.json`: `"core": "pinned:1.90.0"`) must not have the line: Composer can't find the class there.

**`bin/taw update` (v1.91.0): all of the above in one step.** See "How to upgrade" at the top.

**By hand (taw.json):** `php bin/taw policy --init`, edit `taw.json` (editors that read JSON schemas complete it from
`vendor/taw/core/resources/schema/taw-json-1.0.json`), check it with `php bin/taw policy`, commit it.
**Undo:** delete `taw.json` (the defaults apply).

### v1.91.1: migrations follow `taw.json`; edited agent docs are kept

**What changed.**
- **The migrations follow `taw.json`** in `update`, `composer update`'s hook and `upgrade --apply`:
  `"docs": "off"` holds back `1.91.0/agent-docs`, `"scaffold": "off"` holds back `1.89.0/site-skills` and
  `1.91.0/configs`. A held-back migration is listed ("off in taw.json") with how to do it by hand
  (`upgrade --explain <id>`). The commands you run for one job, `docs:sync` and `configs:sync`, do what you ask.
- **Edited agent docs are kept.** `1.91.0/agent-docs` replaces only copies identical to a version the scaffold
  shipped; a copy with the site's own notes stays as it is, with a "For you" step. `docs:sync --apply --force`
  replaces it when you've moved your notes aside.
- **`sync --apply` no longer writes the agent docs or the configs**: it reports them, and the migrations write
  them. The weekly `theme-framework-sync.yml` now runs `upgrade --apply` after `sync`.
- **`update`**: `--composer` keeps quoted parts whole (a PHP path with spaces, as under Local), progress lines
  as each step runs (on stderr with `--json`), `--plan --json` prints JSON, and the report lists held-back
  migrations.
- **`hub:install` / `hub:enroll`** are registered again as hidden stubs that say what replaced them.

**Why.** Found while documenting v1.91.0: two client themes had their own notes in `CLAUDE.md`, which v1.91.0
would have replaced, and `"docs"`/`"scaffold": "off"` didn't stop the migrations.

**Check:** none. A theme already migrated by v1.91.0 is unaffected; if it had notes in an agent doc, they
are in git history (`git log -p -- CLAUDE.md`): put them under "This site".

**Undo:** `composer require taw/core:1.91.0`.

### v1.91.2: `update` starts from the committed composer.lock

**What changed.** `bin/taw update` reads taw/core's version (the report's "from → to", the `patch` range and a
pin) from `composer.lock`, what git has, and from `vendor/` only when there is no lock. So `vendor/` may run
ahead: taw-fleet updates a theme still on taw/core 1.89/1.90 in one step by moving its `vendor/` to a taw/core
that has `update`, restoring `composer.lock`, and running that `update`. **Check:** none. **Undo:**
`composer require taw/core:1.91.1`.

### v1.92.0: `taw.json` names the remote an update goes to

**What changed.** A new setting, `"remote"` (default `"origin"`): the git remote `bin/taw update` pushes its
branch to, and whose GitHub repository its pull request opens on (`gh pr create --repo <owner/name>`). The check
for an update still waiting, and the report's "Finish" steps, use it too. If the named remote doesn't exist, the
update refuses before changing anything, with what to do.

**Why.** Some sites deploy from an agency's GitHub organization while `origin` is a copy elsewhere
(for example `origin-agency`). Without this, the pull request opened on the copy, and merging it deployed nothing.

**Check:** none; without the setting, nothing changes. **By hand:** add `"remote": "<name>"` under `"update"` in
`taw.json` (`git remote -v` lists the names), commit it. **Undo:** remove the line.

### v1.93.0: theme CI refuses committed dumps and credentials

**What changed.** The shared `theme-ci.yml` has a new job, `committed-files`
(`resources/ci/check-committed-files.sh`). It fails when the repository tracks anything under `.sync/`, a
`*.sql`/`*.wpress` file (compressed too), `remote.env`, `.env`/`.env.*` (not `*.example`, `*.sample`, `*.dist`,
`*.template`) or `wp-config.php`, or a file that looks like a MySQL dump or a private key. On a pull request it
also checks every commit in it: a dump added and then removed again still fails, because a merge commit keeps it
in the history.

**Why.** A full database dump (users with password hashes, options, content) reached a public theme repository
through a `.gitignore` line without a final newline. Every TAW theme ignores `/.sync/` now; this catches what an
ignore rule can't (`git add -f`, a dump written elsewhere).

**Check:** none for the site; it needs no Composer install and runs on every push and pull request. If it fails,
remove the file from the branch's history (not just from the last commit) and rotate any credential it held.
**By hand:** `bash vendor/taw/core/resources/ci/check-committed-files.sh [<base> <head>]`. **Undo:** none; the job
reads only.

### v1.93.1: sync keeps a `tests/TestCase.php` with the site's own helpers; CI actions on Node 24

**What changed.** `sync` (and so `update` and the weekly framework sync) used to overwrite `tests/TestCase.php` on
every run. Now it replaces it only when it is a version the taw-theme scaffold shipped (or missing). A copy with the
site's own changes is kept and reported: "has this site's own changes, left as is" (`kept: true` in `sync --json`; a
"Kept" section in the weekly pull request). The shared workflows use `actions/checkout@v7`, `setup-node@v7`,
`upload-artifact@v7` and `create-pull-request@v8` (Node 24), and the smoke test runs on `ubuntu-24.04`, whose image
ships the MySQL it uses (`ubuntu-latest` moves to Ubuntu 26 on 2026-10-19).

**Why.** Helpers a site added to its `TestCase` were wiped on the next sync (one site moved its own into
`tests/Unit/Concerns/` to get around it). GitHub is retiring Node 20 for actions.

**Check:** none. **By hand:** when the scaffold's `TestCase` changes and yours is kept, compare the two and take what
the framework changed. **Undo:** none needed.

### v1.93.2: instructions say `taw …`

**What changed.** The theme agent docs (`resources/agents/`), the runbooks, the README, this file's "How to
upgrade", the commands' help and hints, and the update report's "By hand" lines now write commands as `taw …`.
`taw` comes with taw-fleet 1.17.0+ (`brew install Relmaur/tap/taw-fleet`): it finds the theme and runs that
theme's own `vendor/bin/taw` with the Local site's PHP and MySQL socket, so database commands reach the right
site. Where it isn't installed (CI, another machine), `vendor/bin/taw` is the same command, run from the theme folder.

**Why.** One short command for people and agents, with the site's PHP picked for you.

**Check:** none; nothing in the theme changes, and `vendor/bin/taw` works as before. **Undo:** none needed.

### v1.93.3: the form stylesheet no longer blocks rendering

**What changed.** `taw-form` (form.css) is still printed in `<head>`, in the same place, but as
`media="print" onload="this.media='all'"` with a `<noscript>` copy, like block stylesheets. Before, it was a plain
`<link>` on every page (forms register on every request), so it held up first paint even on pages without a form:
on one live site it was the only render-blocking request (452 ms on mobile).

**Why it stays in `<head>`.** A theme's own form styles come after it and win ties by coming later; moving it
would change how forms look. The computed styles of every form element were checked identical before and after.

**Check:** if your theme already makes `taw-form` async in a `style_loader_tag` filter, you can drop `taw-form`
from it (it's harmless to keep: an already-async tag is left alone). **By hand:** none. **Undo:**
`add_filter('taw_form_css_async', '__return_false');` keeps the plain `<link>`. **v1.93.4 makes this opt-in again:**
see below.

### v1.93.4: the async form stylesheet is opt-in

**What changed.** `taw-form` (form.css) is a plain, render-blocking `<link>` again by default, as before v1.93.3.
`add_filter('taw_form_css_async', '__return_true');` loads it async (`media="print"` + onload, `<noscript>` copy,
same place in `<head>`). The classic agent docs, the perf-audit skill and `make:block`'s help say what
`resources/scss/critical.scss` must cover before you turn it on.

**Why.** The blocking stylesheet was hiding gaps in the themes' `critical.scss`. With it async (v1.93.3), the page
paints with `critical.scss` alone, and on four sites desktop CLS went from about 0 to about 1.0 (throttled): the
header positioned differently in `critical.scss` than in `app.css`, and interior templates' top sections not
covered. Mobile stayed at 0, and mobile LCP improved a lot (one site: Performance 74 → 95).

**Also fixed:** a `protected bool $critical = true;` block queued with `BlockRegistry::queue()` printed a
render-blocking `<link>` in `<head>` instead of inlining its CSS (`<style id="block-…">`), because the queue
enqueues from inside `wp_head`; a queued non-critical block lost its `<noscript>` copy. Both work as documented now.

**Check:** none to keep things as they were. To get the faster first paint: make `critical.scss` position the
header exactly like `app.css` (`@use` the token partials and the same `var()`s), cover each template's top
section, set `protected bool $critical = true;` on blocks that render right under a page's banner, measure CLS
throttled on desktop and mobile (the perf-audit skill), then add the filter in `inc/performance.php` and measure
again. **Undo:** remove the filter.

### v1.94.0: commits of dumps and credentials are refused before they exist

**What changed.** taw/core ships a git pre-commit hook (`resources/git-hooks/pre-commit`). It runs the same check
as CI's `committed-files` job (`resources/ci/check-committed-files.sh --staged`) on what is about to be committed,
and refuses a database dump (`*.sql`, `*.wpress`), a content snapshot (`.sync/`), credentials (`remote.env`, `.env`,
`wp-config.php`) or a private key. Migration `1.94.0/pre-commit-hook` installs it: it points the clone's
`core.hooksPath` at `vendor/taw/core/resources/git-hooks`, so the hook updates with taw/core. The clone's own
`.git/hooks/pre-commit`, if any, still runs after it.

**Why.** A theme repository can be public, and CI only notices after the push has published the file.

**Check:** none; the migration says when it left a clone alone (a `core.hooksPath` of the site's own, or other hooks
in `.git/hooks`, which `core.hooksPath` would stop running): then add the check to that hook, run from the theme
folder: `bash vendor/taw/core/resources/ci/check-committed-files.sh --staged`. Git config is per clone: another clone
of the theme gets the hook on its next `composer update taw/core` or `taw update`. **Undo:** `git config --unset
core.hooksPath` (CI still checks every push).

### v1.94.1: `sync` survives a GitHub rate limit

**What changed.** When GitHub's API refused the tags request (a rate limit: 60 requests an hour without a token,
which a fleet-wide update uses up), `taw sync` ended in a TypeError, so `taw update` stopped at its sync step and
the report blamed the network. Now it reports GitHub's message ("GitHub API: API rate limit exceeded…") and goes
on. The request also authenticates without setup when it can: `GITHUB_TOKEN`, else `GH_TOKEN`, else the gh CLI's
login (`gh auth token`), for 5,000 requests an hour.

**Check:** none. **By hand:** if you see the rate-limit message, `gh auth login` once (or set `GITHUB_TOKEN`).
**Undo:** none needed.

### v1.95.0: link previews get a JPEG/PNG, not the AVIF

**What changed.** With `modern_image_formats` on (the default), WordPress serves an uploaded JPEG or PNG as AVIF
(or WebP) and keeps the upload as the "original image". Social tags (`og:image`, `twitter:image`) now point at that
original when the served file is AVIF/WebP and the original is a JPEG/PNG/GIF of at most 5 MB: in taw/core's own
SEO tags, the Yoast og-image URL `SeoMeta` writes, and, through new filters, in Yoast, Rank Math and SmartCrawl's
output (`TAW\Core\Seo\SocialImage`, registered by `Theme::boot()`).

**Why.** Facebook, WhatsApp, LinkedIn and X don't read AVIF for link previews: a shared page showed no picture.

**Check:** share a page (or use a preview tool such as the Facebook Sharing Debugger) and confirm `og:image` ends in
`.jpg`/`.png`. A share image you pasted into an SEO plugin's field as an `.avif` URL that isn't an attachment URL
stays as it is: pick the image from the media library instead. **Undo:**
`add_filter('taw_social_image_original', '__return_false');`.

### v1.95.1: the update report says when to clear page caches

**What changed.** The update report's "Next" steps (and the "Finish" steps of a failed update) end with: clear the
site's page cache once the deploy has finished, not while it runs.

**Why.** On a real site the cache was cleared while the deploy was still running; it was rebuilt from the old code,
and the homepage kept the old page until a second clear.

**Check:** none. **Undo:** none needed.

### v1.95.2: a metabox's defaults stay on the posts it applies to

**What changed.** A field's `defaults` (v1.80.0) now reach only the posts their metabox applies to: its post types,
templates and slugs. Before, when only one metabox declared a default for a field, every post read it, including
posts the metabox doesn't cover; and when several declared one and none applied, the first one's default was used.

**Why.** Themes with one metabox per page variation (same field ids, different `screens`) showed one variation's
fallback text on another variation's page, e.g. a FAQ pretitle on a page whose variation declares none.

**Check:** a page that rendered text from a default declared by a metabox that doesn't apply to it now renders the
field empty. Rendering every published page of a site that uses defaults showed no such page. If one
of yours relied on it, add the page to that metabox's `screens`, or declare the default on the metabox that
applies. **Undo:** none needed.

### v1.96.0: the build-site skill

**What changed.** A third site skill ships with taw/core, `build-site`: it builds a whole site in the theme from a
brief (design tokens and fonts, header, footer and menus, site options, then each page with its content and
images), on a branch, ending with the theme's checks and every page answering. Classic themes reuse the theme's own
`build-page`, `make-metablock`, `figma-to-block` and `populate-content`; block themes get their own steps. taw-fleet's
new-site skill (taw-fleet 1.25) writes the brief from a link and hands over to it.

**Check:** the migration `1.89.0/site-skills` installs it in `.claude/skills/build-site/` (or `taw skills:sync
--apply`). **Undo:** delete the folder.

### v1.97.0: a shared deploy, for any host

**What changed.** taw/core ships a shared deploy: `.github/workflows/theme-deploy.yml` (called at `@v1`), the stub
that calls it (`resources/deploy/deploy.yml`) and the script that does the work (`resources/ci/deploy.sh`). SSH +
rsync or git push, configured by repository variables and one secret, with the server's host key pinned and a
payload check that refuses dumps and credentials. See README § Theme deploy.

**Check:** none: a theme deploys this way only once its `.github/workflows/deploy.yml` is the stub and its
variables are set (`taw-fleet deploy setup`). A theme's own deploy workflow is untouched. **Undo:** none needed.

### v1.97.1: metabox order on a custom post type's single template

**What changed.** `MetaboxOrder::lockFromTemplate('<post type>')` now finds the template of a post that isn't a page
through WordPress's single hierarchy (`single-{type}-{slug}.php`, `single-{type}.php`, `single.php`), after the page
conventions. Before, it found no file for such a post, and its boxes kept their registration order.

**Check:** none; pages resolve as before, and nothing calls it for other post types unless the theme does. **By
hand:** to order a custom post type's edit screen by its single template, add
`MetaboxOrder::lockFromTemplate('<post type>');` to `inc/customizations.php`. **Undo:** remove that line.

### v1.98.0: publishing content, conflicts, and a review that names each field

**What changed.** Content Interchange 1.8. A plan names every change by its field (*Fieldset › Label*, its type
and block), and a change-set made with a base says what the target changed since (`conflict`). `keep` leaves values
as the target has them. Media can say what its file holds (`sha256`), and an import can take files from disk instead
of downloading them. Block themes get the `content:*` commands too (export, import, diff, journals, defaults).
`TAW\Core\Content\Publish` does a reviewed publish in steps (plan, upload the files, apply with a
one-time token, undo); the TAW companion 0.5 exposes it to taw-fleet. Tools → TAW Data shows the labels, conflicts
and a checkbox per record; `content:journals` lists imports. See README § Plan details, conflicts and publishing.

**Check:** none. A plan's records and changes gained keys (`record_key`, `hash`, `title`, `label`…); existing ones
are unchanged. Snapshots say `"schema": "1.8"`; older taw/core imports them best-effort, with a warning. A media
entry with `sha256` matches only a file holding the same bytes, so a file at the same path with other bytes is now
brought as a new file instead of kept. **Undo:** none needed.

### v1.98.1: a repeater inside a repeater row on an options page

**What changed.** An options page whose repeater has a repeater sub-field crashed with "critical error" (a
`json_decode()` TypeError): rows keep a nested repeater as an array, as metaboxes do, and the options page only read
JSON strings. It now renders and saves that shape (also `files` and multiple `post_select` given as arrays), and
stores it as before. `taw update` also recognises taw-theme v1.12.75's `tests/TestCase.php` as the scaffold's (its
sha256 is in `keep_edited`), so a site with it, or with the older unedited one, gets the current copy.

**Check:** none; nothing stored changes. **Undo:** none needed.

### v1.99.0: a `json` field type, and `on_invalid: keep`

**What changed.** A new field type, `json`: a monospace editor with a Format button and parse errors (line and
column) as you type. It stores compact JSON and never stores invalid JSON. A field's `validate` runs only once the
JSON parses, with the decoded value and, when it takes a second parameter, the submitted text. A new field option,
`'on_invalid' => 'keep'` (a `json` field's default; any type can use it): when validation fails, the stored value
stays and the rejected input comes back in the field on the next load. Metaboxes (posts, terms, users) and options
pages. Group sub-fields are now validated on their unslashed value, as top-level fields always were. Validation
error notices now survive the block editor's metabox save (it renders the edit screen unseen, which used to consume
them): they show on the next reload.

**Why.** A value that's the single source of truth for a page (a site's practice previews) must never be replaced
by a bad edit, and nothing typed should be lost.

**Check:** none; existing fields behave as before (`on_invalid` defaults to `'store'` for every other type). **Undo:**
none needed. Details: README § "JSON (v1.99.0+)".

### v1.99.1: a publish writes only the media it was asked for

**What changed.** `Content\Publish::apply()` used to filter the change-set's operations by the approved records
but pass every media entry along, so publishing one page also updated the alt text and titles of other attachments
and uploaded files only unapproved records used (e.g. the site icon's). Now an approved record brings only the media
it references; a media record's metadata changes only when that `media:<path>` record is approved; only the files
written must be uploaded; and `applied` lists the media written.

**Check:** none. A publish that relied on the extra media changes must now approve their `media:` records (taw-fleet's
review lists them). **Undo:** none needed.

### v1.99.2: no fatal error when a plugin bundles Composer

**What changed.** `Framework::version()` (asked on every request by the Loop blocks, Block Bindings, metaboxes,
options pages, forms and schema) called `Composer\InstalledVersions::getPrettyVersion('taw/core')` unguarded. That
class is one global class, and a plugin that bundles its own Composer (Wordfence does) can be the copy that's
loaded; when that copy doesn't know taw/core it throws `OutOfBoundsException`, and the request ends on WordPress's
"critical error" page. Seen on a WP Engine install with Wordfence: about 1 request in 150, fine on reload. Now the
version is read from the `vendor/composer/installed.php` taw/core itself sits in, `InstalledVersions` is only a
guarded fallback, and the answer is `'0.0.0'` when neither knows; it never throws. The CLI's version (`taw
--version`, `taw sync`, `taw inspect`) and content snapshots' `taw_core_version` use the same reader
(`Framework::installedVersion()`), so they report the right version on such sites too.

**Check:** none. Sites running Wordfence (or any plugin with a `vendor/composer/InstalledVersions.php`) should take
this release. **Undo:** none needed.

### v1.100.0: a pull then a publish is lossless (schema 1.9)

**What changed.** Three fixes to content interchange, found on a real pull → publish round trip:
- **Featured images go by path.** Snapshots name a post's featured image by its path under uploads
  (`2026/06/hero.webp`; schema 1.9), and the import finds it by that path. It used to be the bare file name, so with
  two `hero.webp` in different month folders a pull could set a post's featured image to the other one (downloading
  it as a new attachment), and a publish review listed the same picture as a change. An older snapshot's bare name
  still works, but only when it names one file; otherwise the post keeps its featured image and the import warns.
  Setting a featured image now leaves one `_thumbnail_id` row (an old migration can leave several).
- **Links keep their scheme.** The source site's own scheme maps to the target's, the other scheme to the other
  one. An `http://` link to an https site's own domain used to become `https://` on the way in, so a clean publish
  listed it as changed.
- **An author the target lacks leaves an existing post's author alone.** It used to go to the importing user, which
  a later publish then offered to write to production on every such post. New posts still get the importing user.

**Check:** after updating Local, pull again (taw-fleet `C`, or `content:import`). Featured images an earlier pull set
to the wrong file of the same name now show as changes, and the pull puts them right. Posts an earlier pull gave to
the importing user keep that author: re-pull `--with-users`, or set them by hand, before publishing. **Publishing
needs production on v1.100.0 too:** an older production looks a featured image's path up by its name (taw-fleet
1.34.1+ refuses to publish to it). Update it with the same release (`u`, then merge and deploy). **Undo:** none needed.

### v1.101.0: TAW Lens (dev-only)

**What changed.** TAW Lens, a dev-only panel on a classic site's frontend: pick anything to see what TAW knows about
it (the field and where it's stored, template text with its file and line, a block's files), talk to Claude about
it (`taw lens` runs your own Claude Code in the theme folder), and edit text in place (fields save at once with Undo;
template text goes to Claude as a diff). It loads only with the Vite dev server running, the new **Enable Lens**
toggle on, and a user who can `edit_theme_options`; otherwise the page is byte-identical. Two REST routes exist only
while the toggle is on: `GET taw/v1/lens/bridge` and `POST taw/v1/lens/field`.

**Check:** `taw upgrade --apply` runs the `1.101.0/lens-toggle` migration, which adds the toggle to `inc/options.php`
right after Enable CSS Studio (and to the Developer Tools tab). It edits only a file that still has the scaffold's
shape; otherwise it prints the line to add by hand. Commit the change with the update. `.taw/` (Lens's run file) is
ignored by the folder's own `.gitignore`. **Undo:** none needed; the toggle is off until someone ticks it.

### v1.102.0: TAW Lens conversations

**What changed.** The Lens panel's header names the conversation; its menu starts a new one or reopens a recent
one, and a reopened conversation (or `taw lens --resume`) replays in the panel. `taw lens` keeps each conversation
in `.taw/lens/conversations/` (inside the self-ignored `.taw/lens/`, files `0600`, the newest 50 kept). The page
protocol is now 2: two new bridge routes, `POST /conversation` and `POST /note`, on the local bridge only.

**Check:** restart `taw lens` after the update; an open page shows "Restart needed" until it runs the same
version. Nothing to migrate, and nothing changes on a site without Lens on. **Undo:** none needed; deleting
`.taw/lens/conversations/` only empties the menu.

### v1.103.0: reorder tabbed repeaters; repeater editors save in the block editor

**What changed.** A repeater with `'layout' => 'tabbed_horizontal'` or `'tabbed_vertical'` can be reordered: drag a
tab, or focus it and press Alt + an arrow key. Rows save in tab order. Separately, a bug fix: in the block editor,
text typed in the Visual tab of a `wysiwyg` field inside a repeater row was lost on save (the Code tab and the
classic editor were fine). Each such editor now writes its text into the repeater as you type and when WordPress
saves the metaboxes.

**Check:** on a page with a WYSIWYG field in a repeater, type in its Visual tab, save, reload: the text is there.
Nothing to migrate; stored data is unchanged. **Undo:** `composer update taw/core:1.102.1`.

### v1.108.0: an update also brings the TAW companion

**What changed.** `taw update` and the weekly Framework Sync job update `taw/hub-companion` along with taw/core
when the theme's `composer.lock` has it, within the range `composer.json` allows. Before, its fixes reached a site
only when someone ran `composer update taw/hub-companion`. A pinned taw/core stays pinned; the companion still
updates.

**Check:** nothing. An update whose lock moves both packages is expected.
**Undo:** `composer update taw/hub-companion:<version>` puts an earlier companion back.

### v1.107.0: re-imported media match, partial records, form wording and form.css

**What changed.** Two content import fixes and four opt-in form settings. A site that uses none of the new
settings behaves as before.
- **Media brought by an import are found again.** An import now records on each file it brings what the file
  was (its URL, or the entry's `file`) and the sha256 of its bytes as they arrived. The next import of the same
  snapshot finds the file by that record, even after WordPress converted it to AVIF/WebP or scaled it
  (`-scaled`), instead of adding another copy. Before, `content:import --staged=<dir>` added a copy of every
  image on each run. A file whose bytes changed is still a new file. Copies earlier runs added stay in the media
  library: delete them by hand if you want them gone. Files imported before v1.107.0 match as they did.
- **A record that leaves out `title`, `status`, `excerpt`, `content` or `menu_order` leaves them as the post has
  them** on an update (before, it blanked the content and excerpt, set the order to 0, the status to `publish`
  and the title to the slug). Present but empty still clears; a new post still gets the defaults; full snapshots
  (the exporter writes all five) import exactly as before. `content:diff` likewise ignores what the newer record
  leaves out.
- Forms: `placeholder` on a `select` names its empty choice; `autocomplete` on a field prints the attribute;
  `messages.general` replaces the generic failure text (and the script's network-error text);
  `taw_form_css_enqueue` (return `false`) keeps `form.css` off pages without a form, and a form printed on such a
  page prints its stylesheet right before itself.

**Check:** nothing on an existing site. A theme that swaps "Select an option…" with a `gettext` filter, inserts
`autocomplete` with a regex, or dequeues `taw-form` can move to the keys and the filter (README § Forms) and
drop that code. Nothing to migrate. **Undo:** `composer update taw/core:1.106.1`.

### v1.106.1: `--staged` dry runs list unstaged files as missing

**What changed.** A bug fix for `content:import --staged=<dir>`. With staged files, the import downloads nothing:
a media file that isn't in the folder is missing, and references to it are cleared. The dry run (without `--yes`)
still listed such a file as one it would download when the file had a URL. It now lists it as missing, so the
dry run matches the import. Without `--staged`, nothing changes. Publishing from taw-fleet isn't affected: a
publish uploads every new file it writes before it applies.

**Check:** nothing on an existing site. Nothing to migrate. **Undo:** `composer update taw/core:1.106.0`.

### v1.106.0: form redirects, SEO filters, `--staged` dry runs

**What changed.** Four things, none of which changes an existing site:
- `Form::register([... 'redirect' => '/thank-you/'])` (a site path or a URL on this site / `allowed_redirect_hosts`)
  sends the visitor there after a successful submission, after showing the success message. An invalid or
  external value is ignored (the inline message shows; one `form.redirect_rejected` warning). Without the key a
  form behaves as before.
- `taw_seo_meta_screens` (post types the SEO & Social box shows on, default `page` and `post`) and
  `taw_seo_meta_context` (the head values before they print, e.g. for description fallbacks). The `<title>` tag
  isn't affected by the second.
- `taw_seo_schema_graph` (the JSON-LD nodes before they print). Also, a `</` inside a JSON-LD string is now
  written as `<\/`, so it can't end the script element.
- A bug fix: `content:import --staged=<dir>` without `--yes` listed every staged file as missing although the
  apply imported it; the dry run now says it would sideload them.

**Check:** nothing on an existing site; only themes that add the key or the filters change. Nothing to migrate.
**Undo:** `composer update taw/core:1.105.2`.

### v1.105.1: a publish with a delete reads again

**What changed.** A bug fix for publishing content (taw-fleet's `p`, `publish_content`). A record with no
changes (a page or option the publish would delete, `op: would-delete`) went out in the plan as `"changes": []`,
because PHP writes an empty array as a JSON array. taw-fleet reads `changes` as a map, so it refused the whole
plan ("the plan isn't readable: json: cannot unmarshal array…"), and nothing could be published to that site
until the delete was gone. A record's `changes` is now always a JSON object (`{}` when empty), from the publish
plan and from `content:import --dry-run --json`. In PHP, `Importer::plan()` still gives an array; the new
`Importer::forJson()` makes records ready for JSON. The plan has the same records as before.

**Check:** publish to a production site where Local deleted a page or a `_taw_*` option: the review opens and
lists the delete, unticked. Nothing to migrate. taw-fleet 1.35.1+ reads the old `[]` too, so a site still on
an older taw/core can be published to from an updated taw-fleet. **Undo:** `composer update taw/core:1.105.0`.

### v1.105.0: repeat blocks in mail templates

**What changed.** `MailTemplate` (and `Mailer::template()`) writes a `<!--repeat:name-->…<!--/repeat:name-->` block
once per row when `name` is a list of rows, each an array of its own variables (the template's other variables
still apply). Each row's optional blocks are resolved, and the markers are dropped. An empty list, or a value that
isn't a list, removes the block. Row values aren't escaped either: escape them before `setVariables()`.

**Check:** nothing on an existing site; only templates with the new markers change. Nothing to migrate.
**Undo:** `composer update taw/core:1.104.1`.

### v1.104.1: Emailit keeps Reply-To, Cc, Bcc and attachments

**What changed.** A bug fix for sites with `EmailConfig::useEmailit()` on. Up to v1.104.0, Emailit sent only the
recipients, subject and body: a `Reply-To`, `Cc` or `Bcc` header and every attachment were dropped. They now carry
over. If an attachment can't be read, that email goes through `wp_mail()` instead, so it's never sent without it
(logged as `mail.emailit_attachment_unreadable`). A `From` header is still ignored: Emailit sends from the address
given to `useEmailit()`.

**Check:** with Emailit on, send an email with an attachment; it arrives with it. Nothing to migrate.
**Undo:** `composer update taw/core:1.104.0`.

### v1.104.0: forms without an email; optional blocks in mail templates

**What changed.** Three things, none of which changes existing forms or templates:
- `Form::register([... 'email' => false])` sends no email at all, for a form whose `on_submit` callback sends
  its own (`Mailer` with computed variables). Without an `email` key a form still sends its plain-text email to
  `admin_email`.
- `MailTemplate` (and `Mailer::template()`) removes `<!--if:name-->…<!--/if:name-->` blocks when `name` is unset
  or empty. `MailTemplate::fill($html, $variables)` does the same for any HTML string.
- A bug fix: a value with `$1`, `$12` or `\0` in it (a price, a typed message) used to lose those characters,
  because values were inserted as regular-expression replacements. They're now inserted as typed.

**Check:** send a form whose message contains `$1`; it arrives as typed. Nothing to migrate.
**Undo:** `composer update taw/core:1.103.0`.

### v1.109.0: what themes compiled by TAW Studio need

**What changed.**
- `TAW\Core\Studio`, `taw studio:pages`, and an admin notice for pages the site still lacks. They do nothing in a theme
  without `src/studio/site.json`, which only TAW Studio writes.
- `Assets\Vite::block()` (block themes) loads a block's plain `.css` or view `.js` as it is when Vite's manifest doesn't
  have it. Before, it was left out and logged as missing. Files Vite built load as before.
- Theme deploys leave out a root `studio/` folder that holds a TAW Studio project (`taw.toml` or `generated.json`). A
  `studio/` folder of the site's own ships as before.

**Check:** nothing on a site that doesn't use TAW Studio. In a block theme whose build was out of date, a block may now
show styles that were missing. New classic themes ask for WordPress 7.0; existing themes keep what their `style.css` says.
Nothing to migrate.
**Undo:** `composer update taw/core:1.108.0`. Not in a theme compiled by TAW Studio: its pages call these classes.

### v1.109.1: an empty number stays empty

**What changed.** A bug fix. A `number` field that was empty when a post, term, user or options page was saved was stored
as 0, so a page could show "0" for something nobody filled in. Now it's stored empty, as every other field is. The same goes for
rows of a repeater, imports and `taw fields:set`. A row where nothing is filled in is no longer kept because of its
number. A 0 that someone types is still stored.

What is stored already doesn't change: those zeros stay until the post is saved with the field empty. In the block editor's data
panel (`"ui": "panel"`) an empty number still reads as 0: v1.109.2 fixes that.

**Check:** in the theme, look for sums with a number field's raw value, like `Metabox::get($id, 'price') * 2`. With an empty one PHP
stops with an error, as it always did for a post that was never saved. Use `Taw::post($id)->field('price')->float()`, or
`(float)`. Nothing to migrate.
**Undo:** `composer update taw/core:1.109.0`.

### v1.109.2: the data panel leaves empty numbers alone

**What changed.** A bug fix for sites that show fields in the block editor's data panel (`"ui": "panel"`). WordPress reads an
empty number as 0, and the editor sends every field back with each save, so changing one field stored 0 in all the empty
`number` and `range` fields of that post. Emptying a number made the save fail. Now an empty one shows as empty, stays empty, and can be
emptied. A `range` that was never set shows its default.

In REST responses for editing (`context=edit`, which needs a signed-in user), an empty number is `null` instead of 0. Public
responses still say 0. A `required` number that is empty now stops the save in the panel, as it does in a metabox.

**Check:** only if code of yours reads number fields with `context=edit`: allow for `null`. Zeros that were stored this way stay
until someone empties the field. Nothing to migrate.
**Undo:** `composer update taw/core:1.109.1`.

## Opt-in features you may want

These appeared since v1.22, and none is on until the site asks for it:
- **Fields:** the data panel (`"ui": "panel"`), the `link` field, and term and user fieldsets.
- **Reading and REST:** typed reads (`Taw::post()`), Block Bindings (`taw/field`), and options over REST.
- **Content:** content snapshots (`bin/taw content:export` / `content:import`).
- **Development:** TAW Lens (Enable Lens, then `taw lens`): point at the page, talk to Claude, edit text in place.
- **Lockdown:** editing policies (`Boot::editing()`), including `allowBound` for field-only blocks.
- **Integrations:** Lucide icons (`Lucide::enable()`), media folders (`MediaFolders::enable()`), the
  RAG chatbot, and the Bible, Catechism and Code of Canon Law readers.

The README of the installed version (`vendor/taw/core/README.md`) documents each one.
