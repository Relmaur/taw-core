<?php

declare(strict_types=1);

namespace TAW\Core\Content;

// No `if (!defined('ABSPATH')) exit;` guard: the `content:*` CLI
// commands autoload these classes *before* WordPress boots, and the
// guard's `exit` silently kills the command (v1.25.1 fix). They are
// pure class definitions with no include-time side effects — like
// TAW\Helpers\Framework and TAW\CLI\WpLoader, which omit it too.

/**
 * Resolves the `media[]` section of a snapshot against the target site.
 *
 * Matching is first by what an earlier import recorded on the attachment
 * it brought (the source URL or the entry's `file`, and the sha256 of the
 * bytes as they arrived, since WordPress may scale or convert them), then
 * by the file's **path under uploads** (`2024/05/photo.jpg`), then its
 * **filename**, never by numeric ID (IDs are meaningless across
 * environments). For each media entry: find an existing attachment
 * with that filename; if there is none and the entry carries a URL,
 * sideload it. The result is an `old id => new id` map the importer uses
 * to rewrite every attachment reference — in `post_content`
 * (`wp-image-<id>` classes, `"id":<id>` block attrs) and in `image` /
 * `files` field values — before anything is written.
 *
 * The string-rewriting half ({@see self::rewriteContent()},
 * {@see self::applyIdMap()}) is pure and unit-tested; the DB lookup and
 * sideload are thin wrappers over WordPress core.
 */
final class MediaResolver
{
    /** Tries per download before the file counts as failed. */
    public const DOWNLOAD_ATTEMPTS = 3;

    /** @var array<int, int> old (source) attachment id => new (target) attachment id */
    private array $idMap = [];

    /** @var list<string> */
    private array $warnings = [];

    private int $sideloadedCount = 0;

    /** @var array<string, string> a file's path under uploads (its `file`) => where its bytes are on disk */
    private array $staged = [];

    /** @var array<int, string> attachment id => sha256 of its original file ('' = no file) */
    private array $hashes = [];

    /** @var array<string, string> staged file => sha256 of its bytes */
    private array $stagedHashes = [];

    /**
     * Files to take from disk instead of downloading them: what a publish
     * uploaded ({@see Publish}), keyed by the entry's `file` (its original's
     * path under uploads). With any given, nothing is downloaded: an entry
     * whose file isn't among them is missing.
     *
     * @param array<string, string> $staged
     */
    public function withStaged(array $staged): self
    {
        $this->staged = $staged;

        return $this;
    }

    /**
     * How each entry resolved: `matched` (an attachment here), `sideloaded`,
     * `would-sideload` (a dry run), `missing` (not here, no URL) or `failed`
     * (the download failed).
     *
     * @var list<array{id: int, filename: string, path: string, url: string, status: string, local: int, entry: array<string, mixed>}>
     */
    private array $outcomes = [];

    /**
     * Build the ID map from a snapshot's `media[]` entries. Safe to call in
     * a dry run — pass $sideload=false to only match existing attachments
     * and record what *would* be sideloaded as a warning-style note.
     *
     * @param list<array<string, mixed>> $mediaEntries
     */
    public function build(array $mediaEntries, bool $sideload = true): void
    {
        foreach ($mediaEntries as $entry) {
            $sourceId = (int) ($entry['id'] ?? 0);
            $filename = (string) ($entry['filename'] ?? $entry['ref'] ?? '');

            if ($filename === '') {
                $this->warnings[] = 'Media entry with no filename skipped.';
                continue;
            }

            // The path under uploads first (`2024/05/photo.jpg`): two files
            // can share a name in different month folders.
            $url = (string) ($entry['url'] ?? '');
            $path = self::uploadsPath($url);
            $outcome = ['id' => $sourceId, 'filename' => $filename, 'path' => $path !== '' ? $path : $filename, 'url' => $url, 'status' => '', 'local' => 0, 'entry' => $entry];
            $file = ltrim((string) ($entry['file'] ?? $path), '/');
            $stagedFile = $this->staged[$file] ?? '';
            // What this import would bring: the staged bytes, else what the
            // entry says (1.8). Hashed only when a candidate needs it.
            $sha = (string) ($entry['sha256'] ?? '');
            $brings = fn (): string => $stagedFile !== '' ? $this->stagedHash($stagedFile) : $sha;
            // A file an earlier import brought first, by what it recorded: it
            // may have been renamed (`photo-1.jpg`), scaled or converted
            // (`photo.avif`) on the way. Then the path, then the name.
            $existing = $this->findImported($url, $file, $sha, $brings);
            if ($existing === null) {
                $existing = ($path !== '' ? self::findByPath($path) : null)
                    ?? self::findByFilename($filename, array_values($this->idMap), $url);
                if ($existing !== null && !$this->sameBytes($existing, $sha, $brings)) {
                    $existing = null;
                }
            }
            if ($existing !== null) {
                if ($sourceId > 0) {
                    $this->idMap[$sourceId] = $existing;
                }
                $this->outcomes[] = ['status' => 'matched', 'local' => $existing] + $outcome;
                continue;
            }

            if ($url === '' && $stagedFile === '') {
                $this->warnings[] = "Media '{$filename}' is not on the target site and has no URL to sideload from — references to it are cleared.";
                $this->outcomes[] = ['status' => 'missing'] + $outcome;
                continue;
            }

            // Checked before the dry-run stop, so a plan given the staged
            // files says what the apply does: not among them = missing.
            if ($this->staged !== [] && $stagedFile === '') {
                $this->warnings[] = "Media '{$filename}' wasn't uploaded — references to it are cleared.";
                $this->outcomes[] = ['status' => 'missing'] + $outcome;
                continue;
            }

            if (!$sideload) {
                $this->outcomes[] = ['status' => 'would-sideload'] + $outcome;
                continue;
            }

            $error = '';
            $newId = $this->sideload($url, $entry, $error, $stagedFile, $file);
            if ($newId === null) {
                $this->warnings[] = "Failed to sideload media '{$filename}' from {$url} ({$error}) — references to it are cleared.";
                $this->outcomes[] = ['status' => 'failed'] + $outcome;
                continue;
            }

            $this->sideloadedCount++;
            if ($sourceId > 0) {
                $this->idMap[$sourceId] = $newId;
            }
            $this->outcomes[] = ['status' => 'sideloaded', 'local' => $newId] + $outcome;
        }
    }

    /** @return array<int, int> */
    public function idMap(): array
    {
        return $this->idMap;
    }

    /**
     * @return list<array{id: int, filename: string, path: string, url: string, status: string, local: int, entry: array<string, mixed>}>
     */
    public function outcomes(): array
    {
        return $this->outcomes;
    }

    /**
     * Source IDs of entries this site doesn't have and won't get (no URL,
     * or the download failed): references to them are cleared.
     *
     * @return list<int>
     */
    public function missingIds(): array
    {
        return array_values(array_filter(array_map(
            static fn (array $o): int => in_array($o['status'], ['missing', 'failed'], true) ? $o['id'] : 0,
            $this->outcomes
        )));
    }

    /** @return list<string> */
    public function warnings(): array
    {
        return $this->warnings;
    }

    public function sideloadedCount(): int
    {
        return $this->sideloadedCount;
    }

    /**
     * Superseded by {@see BlockRefs::rewrite()}, which the importer uses: this
     * regex rewrites every block's `"id":N`, not only the attributes that
     * hold attachment IDs. Kept for callers outside the importer.
     *
     * Rewrite attachment IDs inside post_content — Gutenberg image blocks
     * (`wp-image-<id>` on the <img>, `"id":<id>` in the block comment) and
     * gallery blocks (`"ids":[...]`).
     *
     * @param array<int, int> $idMap
     */
    public static function rewriteContent(string $content, array $idMap): string
    {
        if ($idMap === []) {
            return $content;
        }

        $content = (string) preg_replace_callback(
            '/wp-image-(\d+)/',
            static fn (array $m): string => 'wp-image-' . ($idMap[(int) $m[1]] ?? $m[1]),
            $content
        );

        $content = (string) preg_replace_callback(
            '/"id":(\d+)/',
            static fn (array $m): string => '"id":' . ($idMap[(int) $m[1]] ?? $m[1]),
            $content
        );

        $content = (string) preg_replace_callback(
            '/"ids":\[([\d,\s]*)\]/',
            static function (array $m) use ($idMap): string {
                $ids = array_filter(array_map('trim', explode(',', $m[1])), static fn ($s): bool => $s !== '');
                $mapped = array_map(static fn ($id): int => $idMap[(int) $id] ?? (int) $id, $ids);
                return '"ids":[' . implode(',', $mapped) . ']';
            },
            $content
        );

        return $content;
    }

    /**
     * The basename of an attachment's file: a media entry's `filename`, and
     * `featured_media` before 1.9 ({@see self::attachmentPath()} since).
     * Falls back to the URL basename, then the ID.
     */
    public static function attachmentFilename(int $attachmentId): string
    {
        $file = get_post_meta($attachmentId, '_wp_attached_file', true);
        if (is_string($file) && $file !== '') {
            return wp_basename($file);
        }
        $url = wp_get_attachment_url($attachmentId);
        return is_string($url) && $url !== '' ? wp_basename($url) : (string) $attachmentId;
    }

    /**
     * An attachment's path under uploads (`2024/05/photo.jpg`, its
     * `_wp_attached_file`): how a snapshot names a featured image since 1.9,
     * since two files can share a name in different month folders. Falls
     * back to the URL's path under uploads, then {@see self::attachmentFilename()}.
     */
    public static function attachmentPath(int $attachmentId): string
    {
        $file = get_post_meta($attachmentId, '_wp_attached_file', true);
        if (is_string($file) && $file !== '') {
            return ltrim($file, '/');
        }
        $url = wp_get_attachment_url($attachmentId);
        $path = is_string($url) ? self::uploadsPath($url) : '';

        return $path !== '' ? $path : self::attachmentFilename($attachmentId);
    }

    /**
     * Whether two featured-image references name the same file: by path
     * when both are paths, by filename when either is a bare name (a
     * snapshot before 1.9, or a file at the uploads root).
     */
    public static function sameFile(string $a, string $b): bool
    {
        if ($a === '' || $b === '') {
            return $a === $b;
        }

        return str_contains($a, '/') && str_contains($b, '/') ? $a === $b : basename($a) === basename($b);
    }

    /**
     * The paths a media entry's file goes by: its URL's path under uploads
     * (what `_wp_attached_file` holds: `-scaled` for a large image) and its
     * original's (`file`, 1.8). Pure.
     *
     * @param array<string, mixed> $entry
     * @return list<string>
     */
    public static function entryPaths(array $entry): array
    {
        return array_values(array_unique(array_filter([
            self::uploadsPath((string) ($entry['url'] ?? '')),
            ltrim((string) ($entry['file'] ?? ''), '/'),
        ], static fn (string $p): bool => $p !== '')));
    }

    /** A media URL's path under the uploads folder, or '' when it isn't there. */
    public static function uploadsPath(string $url): string
    {
        return preg_match('#/wp-content/uploads/(.+)$#', (string) strtok($url, '?#'), $m) ? $m[1] : '';
    }

    /** Meta key holding the source URL of an attachment an import downloaded. */
    public const SOURCE_META = '_taw_interchange_source';

    /** Meta key holding the entry's `file` (its original's path under uploads) for an attachment an import brought. */
    public const FILE_META = '_taw_interchange_file';

    /**
     * Meta key holding the sha256 of the bytes an import brought, before
     * WordPress scaled (`-scaled`) or converted them (AVIF/WebP output).
     */
    public const SHA_META = '_taw_interchange_sha256';

    /**
     * An attachment an earlier import brought for this entry: downloaded
     * from $url, or taken from $file (a staged upload, or an entry without
     * a URL). Newest first; one that holds other bytes than this import
     * brings is skipped, so a changed file is a new file.
     *
     * @param callable(): string $brings sha256 of what this import brings ('' = unknown)
     */
    private function findImported(string $url, string $file, string $entrySha, callable $brings): ?int
    {
        $keys = [];
        if ($url !== '') {
            $keys[] = ['key' => self::SOURCE_META, 'value' => $url];
        }
        if ($file !== '') {
            $keys[] = ['key' => self::FILE_META, 'value' => $file];
        }
        if ($keys === []) {
            return null;
        }

        $matches = get_posts([
            'post_type'      => 'attachment',
            'post_status'    => 'inherit',
            'posts_per_page' => 20,
            'fields'         => 'ids',
            'orderby'        => 'ID',
            'order'          => 'DESC',
            'meta_query'     => count($keys) > 1 ? ['relation' => 'OR'] + $keys : $keys,
        ]);
        foreach ($matches as $id) {
            if ($this->sameBytes((int) $id, $entrySha, $brings)) {
                return (int) $id;
            }
        }

        return null;
    }

    /**
     * Whether attachment $id holds what this import brings. One an import
     * brought is compared by the hash it recorded (its file here may be a
     * scaled or converted copy); any other by its original file, and only
     * when the entry says what it holds (1.8), as before.
     *
     * @param callable(): string $brings
     */
    private function sameBytes(int $id, string $entrySha, callable $brings): bool
    {
        $recorded = (string) get_post_meta($id, self::SHA_META, true);
        if ($recorded !== '') {
            $incoming = $brings();

            return $incoming === '' || hash_equals($recorded, $incoming);
        }

        return $entrySha === '' || $this->fileHash($id) === $entrySha;
    }

    /** sha256 of a staged file, '' when it can't be read. */
    private function stagedHash(string $file): string
    {
        $key = 'staged:' . $file;
        if (!isset($this->stagedHashes[$key])) {
            $this->stagedHashes[$key] = is_file($file) ? (string) hash_file('sha256', $file) : '';
        }

        return $this->stagedHashes[$key];
    }

    /** The attachment an earlier import downloaded from $url. */
    public static function findBySource(string $url): ?int
    {
        $matches = get_posts([
            'post_type'      => 'attachment',
            'post_status'    => 'inherit',
            'posts_per_page' => 1,
            'fields'         => 'ids',
            'meta_query'     => [['key' => self::SOURCE_META, 'value' => $url]],
        ]);

        return isset($matches[0]) ? (int) $matches[0] : null;
    }

    /** The attachment whose `_wp_attached_file` is exactly $path. */
    public static function findByPath(string $path): ?int
    {
        $matches = get_posts([
            'post_type'      => 'attachment',
            'post_status'    => 'inherit',
            'posts_per_page' => 1,
            'fields'         => 'ids',
            'meta_query'     => [['key' => '_wp_attached_file', 'value' => $path]],
        ]);

        return isset($matches[0]) ? (int) $matches[0] : null;
    }

    /**
     * Locate an existing attachment whose file is named $filename
     * (basename match against `_wp_attached_file`). Never one in $taken
     * (already matched to another entry of this import), nor, given the
     * entry's $url, one an import downloaded from a different URL: two
     * `hero.jpg` in different month folders are two files.
     *
     * @param list<int> $taken
     */
    public static function findByFilename(string $filename, array $taken = [], string $url = ''): ?int
    {
        $filename = wp_basename($filename);

        foreach (self::filenameMatches($filename) as $id) {
            if (in_array($id, $taken, true)) {
                continue;
            }
            $source = $url !== '' ? (string) get_post_meta($id, self::SOURCE_META, true) : '';
            if ($source !== '' && $source !== $url) {
                continue;
            }

            return $id;
        }

        return null;
    }

    /**
     * The one attachment whose file is named $filename; null when there is
     * none, or when there are several ($ambiguous): a bare name can't tell
     * `2024/05/hero.jpg` from `2025/01/hero.jpg`, and guessing points a
     * post at another post's picture.
     */
    public static function findUniqueByFilename(string $filename, bool &$ambiguous = false): ?int
    {
        $matches = self::filenameMatches(wp_basename($filename));
        $ambiguous = count($matches) > 1;

        return count($matches) === 1 ? $matches[0] : null;
    }

    /**
     * Attachments whose `_wp_attached_file` has the basename $filename.
     *
     * @return list<int>
     */
    private static function filenameMatches(string $filename): array
    {
        $matches = get_posts([
            'post_type'      => 'attachment',
            'post_status'    => 'inherit',
            'posts_per_page' => 20,
            'fields'         => 'ids',
            'meta_query'     => [
                [
                    'key'     => '_wp_attached_file',
                    'value'   => '/' . $filename,
                    'compare' => 'LIKE',
                ],
            ],
        ]);

        if ($matches === []) {
            // Fall back to an exact basename match (files uploaded to the
            // uploads root have no '/' before the name).
            $matches = get_posts([
                'post_type'      => 'attachment',
                'post_status'    => 'inherit',
                'posts_per_page' => 20,
                'fields'         => 'ids',
                'meta_query'     => [
                    [
                        'key'     => '_wp_attached_file',
                        'value'   => $filename,
                        'compare' => 'LIKE',
                    ],
                ],
            ]);
        }

        $out = [];
        foreach ($matches as $id) {
            $file = get_post_meta((int) $id, '_wp_attached_file', true);
            if (is_string($file) && wp_basename($file) === $filename) {
                $out[] = (int) $id;
            }
        }

        return $out;
    }

    /**
     * Download a remote file to a temporary path, trying again when the
     * transfer fails: some hosts drop large files mid-way (cURL 56), and a
     * dropped file clears every reference to it.
     *
     * @return string|\WP_Error the temporary path, or the last attempt's error
     */
    public static function download(string $url, int $attempts = self::DOWNLOAD_ATTEMPTS): string|\WP_Error
    {
        $tmp = new \WP_Error('http_request_failed', 'not attempted');
        for ($i = 0; $i < max(1, $attempts); $i++) {
            $tmp = download_url($url);
            if (!is_wp_error($tmp)) {
                return $tmp;
            }
        }

        return $tmp;
    }

    /**
     * sha256 of an attachment's original file (WordPress's own `-scaled`
     * copy differs from site to site), '' when it has none.
     */
    private function fileHash(int $id): string
    {
        if (!isset($this->hashes[$id])) {
            $file = function_exists('wp_get_original_image_path') ? wp_get_original_image_path($id) : false;
            $file = is_string($file) && $file !== '' ? $file : get_attached_file($id);
            $this->hashes[$id] = is_string($file) && is_file($file) ? (string) hash_file('sha256', $file) : '';
        }

        return $this->hashes[$id];
    }

    /**
     * Sideload a remote file into the media library, or a file on disk
     * ($staged, which is copied: the original stays where it is).
     *
     * @param array<string, mixed> $entry
     * @param string               $error why it failed, when it did
     */
    private function sideload(string $url, array $entry, string &$error = '', string $staged = '', string $file = ''): ?int
    {
        $source = (string) ($entry['url'] ?? '');
        require_once ABSPATH . 'wp-admin/includes/media.php';
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/image.php';

        $name = wp_basename((string) ($entry['filename'] ?? parse_url($url, PHP_URL_PATH) ?? 'file'));
        if ($staged !== '') {
            // The original's bytes, under the original's name and folder.
            $original = (string) ($entry['file'] ?? '');
            $name = $original !== '' ? wp_basename($original) : (string) preg_replace('/-scaled(\.[a-z0-9]+)$/i', '$1', $name);
            $url = $original !== '' ? 'uploads://' . $original : $url;
            $tmp = wp_tempnam($name);
            if ($tmp === '' || !@copy($staged, $tmp)) {
                $error = "couldn't copy the uploaded file";
                return null;
            }
        } else {
            // A `-scaled` file is WordPress's copy of a large upload; uploaded
            // under that name it'd become `photo-scaled-1.jpg`. The original sits
            // beside it: download that, and WordPress makes the same copy here.
            $original = (string) preg_replace('/-scaled(\.[a-z0-9]+)$/i', '$1', $url);
            $tmp = $original !== $url ? self::download($original) : null;
            if ($tmp !== null && !is_wp_error($tmp)) {
                $name = (string) preg_replace('/-scaled(\.[a-z0-9]+)$/i', '$1', $name);
            } else {
                $tmp = self::download($url);
            }
            if (is_wp_error($tmp)) {
                $error = $tmp->get_error_message();
                return null;
            }
        }

        // What arrived, before WordPress scales or converts it: a later
        // import of the same file finds this attachment by it.
        $sha = (string) hash_file('sha256', $tmp);

        $fileArray = [
            'name'     => $name,
            'tmp_name' => $tmp,
        ];

        $postData = [];
        if (isset($entry['title']) && (string) $entry['title'] !== '') {
            $postData['post_title'] = sanitize_text_field((string) $entry['title']);
        }
        if (isset($entry['description']) && (string) $entry['description'] !== '') {
            $postData['post_content'] = wp_kses_post((string) $entry['description']);
        }

        // Keep the source's month folder (`2024/05/hero.jpg` stays there): a
        // second `hero.jpg` from another month doesn't become `hero-1.jpg`,
        // and an import back the other way finds each file by its path.
        $folder = str_starts_with($url, 'uploads://') ? dirname(substr($url, 10)) : dirname(self::uploadsPath($url));
        $keepFolder = static function (array $dirs) use ($folder): array {
            $dirs['subdir'] = '/' . $folder;
            $dirs['path'] = $dirs['basedir'] . $dirs['subdir'];
            $dirs['url'] = $dirs['baseurl'] . $dirs['subdir'];
            return $dirs;
        };
        $monthly = preg_match('#^\d{4}/\d{2}$#', $folder) === 1;
        if ($monthly) {
            add_filter('upload_dir', $keepFolder);
        }
        try {
            $id = media_handle_sideload($fileArray, 0, null, $postData);
        } finally {
            if ($monthly) {
                remove_filter('upload_dir', $keepFolder);
            }
        }

        if (is_wp_error($id)) {
            $error = $id->get_error_message();
            if (file_exists($tmp)) {
                wp_delete_file($tmp);
            }
            return null;
        }

        if ($source !== '') {
            update_post_meta($id, self::SOURCE_META, esc_url_raw($source));
        }
        if ($file !== '') {
            update_post_meta($id, self::FILE_META, $file);
        }
        if ($sha !== '') {
            update_post_meta($id, self::SHA_META, $sha);
        }
        if (!empty($entry['alt'])) {
            update_post_meta($id, '_wp_attachment_image_alt', sanitize_text_field((string) $entry['alt']));
        }
        if (!empty($entry['caption'])) {
            // A caption can carry markup (a link, emphasis): keep it as an editor would.
            wp_update_post(['ID' => $id, 'post_excerpt' => wp_kses_post((string) $entry['caption'])]);
        }

        return (int) $id;
    }
}
