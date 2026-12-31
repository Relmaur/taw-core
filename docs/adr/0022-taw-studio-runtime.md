# ADR-0022: What themes compiled by TAW Studio need at runtime

## Status

Accepted (2026-12-31). The decisions come from TAW Studio's ADR-0010 (collections) and ADR-0012 (the
taw-gutenberg target) and ADR-0013 (the taw-theme target). This one records what lives in taw/core.

## Context

TAW Studio compiles a site's source files into a TAW theme: one block per component, one per page, plain PHP
templates. Some of what those templates do is easy to get wrong, and a mistake would be copied into every site:
escaping, addresses that can run code, rich text, dates, the order of entries.

## Decision

1. **The careful parts are in `TAW\Core\Studio`,** so a fix reaches every site with one update. The generated code
   only calls them.

   | Class | Does |
   |---|---|
   | `Out` | Prints: text, attributes, addresses, `srcset`, rich text, numbers, dates |
   | `Val` | What conditions, `==` and `book.title` mean |
   | `Props` | A component's props, each as its kind, with defaults |
   | `Entry`, `Entries` | Entries of a post type, lists in order, archives |
   | `Component`, `Slots` | Shows a component in a page, with its styles and script |
   | `Page` | A whole page in a classic theme |
   | `Head` | A page's title and description, unless an SEO plugin is active |
   | `Site`, `Pages` | Reads `src/studio/site.json`; pages the site still lacks |

2. **Nothing happens in other themes.** `Boot::data()` adds one `init` check. Without `src/studio/site.json` it stops
   there.
3. **`site.json` holds only what must be known before a template runs:** which pages the site needs, and the order and
   number of entries in an archive, which WordPress uses for its main query. Titles and lists are in the generated
   PHP: a block theme makes the page's content before it prints `<head>`.
4. **Order:** entries without a value come last, both ways round, and equal ones go by their slug. WordPress's own way
   to order by a field leaves out the entries that don't have it.
5. **Behind a password,** an entry gives its title, address and date, and WordPress's form in place of the body. Its
   fields stay empty.
6. **Missing pages** are named in an admin notice with a button, and by `taw studio:pages`. Nothing is created until
   someone asks (umbrella ADR-0004: both ways do the same).
7. **`Vite::block()` loads a block's plain `.css` and view `.js` as they are** when Vite didn't build them. Before, they
   counted as missing. An editor script still needs the build.
8. **Entries without a page of their own** (`no_page` in `site.json`) answer 404 and stay out of the sitemap. WordPress
   itself can't have an archive without pages for its entries.
9. **`<body>` keeps the browser's margin** unless the project's CSS says otherwise. WordPress takes it away in every
   block theme, and the page would then not look as it does in Studio.

10. **Classic themes get the same blocks,** from `Blocks/Studio/*/block.json`, which `Site` registers. A template calls
    `Page::show()`. It makes the page first and prints `<head>` after it, so that the title and styles are known.
11. **A page can go without the theme's own CSS and JS** (`ViteLoader::leaveOutThemeAssets()`). `Page` does. The theme's
    other pages keep theirs and get Studio's tokens only where they use one of its components.
12. **Where `SeoMeta` prints the head tags, `Head` gives it the source's title and description.** What someone wrote for
    the page in WordPress comes before the source, and the source before `SeoMeta`'s fallback. Each tag prints once.
13. **In classic themes the body's margin is put back twice,** also after the footer: WordPress adds its global styles
    there, after `wp_enqueue_scripts` has run.

## Tested

Unit tests for values, printing, `site.json` and missing pages. On WordPress 7.2 with taw-gutenberg, with blocks written
by hand as Studio will write them: lists by date, title and a number field; an archive on two pages; a single entry with
every field type; a page block inside an entry's own body; a password; a component with a slot; both editors; the notice,
the button and the command, with an image already at one of the addresses.

With taw-theme, compiled by the engine: every page against the static one, a page written by hand with a component in it,
titles from WordPress and from the source, the post editor, and the theme's own checks.

## Consequences

- These classes are an interface for generated code. Changing one breaks themes that were compiled earlier, so they only
  grow in 1.x.
- `Val` and the engine's `value.rs` hold the same rules in two languages. A change belongs in both.
- In a classic theme, straight quotes stay as they are.
- WordPress still turns straight quotes into curly ones on the finished page, as in every block theme.
