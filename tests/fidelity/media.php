<?php
/**
 * Media brought by an import are found again on the next import (1.107):
 * `wp --user=admin eval-file media.php <command> …` on site B.
 *
 *   staged <dir>                  two images given as staged files (no URL, no sha256)
 *   url <uploads dir> <base URL>  two images downloaded from site A (with sha256)
 *
 * Each command imports the same media twice. WordPress converts the images
 * (AVIF, else WebP, as taw/core's output format does) and scales the big one
 * (`-scaled`), so the stored files differ from the entries by path, name and
 * bytes. The second import must match both and add no attachment; `staged`
 * then changes one file's bytes, which must plan as a new file.
 */

// No strict_types: `wp eval-file` evaluates this file.

use TAW\Core\Content\Importer;
use TAW\Core\Content\MediaResolver;

/** @param list<string> $lines */
function med_fail(string $what, array $lines = []): never
{
    fwrite(STDERR, "FAIL: {$what}\n" . implode('', array_map(static fn (string $l): string => "  {$l}\n", $lines)));
    exit(1);
}

/** An image with pixels from $seed: same seed, same bytes. */
function med_image(string $path, string $type, int $width, int $height, int $seed): void
{
    wp_mkdir_p(dirname($path));
    $image = imagecreatetruecolor($width, $height);
    mt_srand($seed);
    for ($i = 0; $i < 40; $i++) {
        $color = imagecolorallocate($image, mt_rand(0, 255), mt_rand(0, 255), mt_rand(0, 255));
        imagefilledrectangle($image, mt_rand(0, $width), mt_rand(0, $height), mt_rand(0, $width), mt_rand(0, $height), $color);
    }
    $type === 'png' ? imagepng($image, $path) : imagejpeg($image, $path, 90);
    imagedestroy($image);
}

function med_attachments(): int
{
    return count(get_posts(['post_type' => 'attachment', 'post_status' => 'inherit', 'posts_per_page' => -1, 'fields' => 'ids']));
}

/**
 * The plan's media records other than metadata updates (`create`, `missing`), by file name.
 *
 * @param array<string, mixed> $snapshot
 * @param array<string, string> $staged
 * @return list<string>
 */
function med_creates(array $snapshot, array $staged): array
{
    $plan = (new Importer())->plan($snapshot, ['media' => $staged]);
    $creates = [];
    foreach ($plan['records'] as $record) {
        if (($record['kind'] ?? '') === 'media' && ($record['op'] ?? '') !== 'update') {
            $creates[] = ($record['op'] ?? '?') . ' ' . basename((string) ($record['key'] ?? '?'));
        }
    }

    return $creates;
}

/**
 * @param array<string, mixed> $snapshot
 * @param array<string, string> $staged
 * @return array<string, mixed> the report
 */
function med_import(array $snapshot, array $staged): array
{
    $report = (new Importer())->apply($snapshot, ['policy' => 'update', 'media' => $staged]);
    $report['error'] === null || med_fail('import error: ' . $report['error']);

    return $report;
}

// What taw/core's output format setting does (Support\Performance), and a
// threshold the big image passes: WordPress stores other files than the entries name.
$format = wp_image_editor_supports(['mime_type' => 'image/avif']) ? 'image/avif'
    : (wp_image_editor_supports(['mime_type' => 'image/webp']) ? 'image/webp' : '');
if ($format !== '') {
    add_filter('image_editor_output_format', static fn (array $formats): array => ['image/jpeg' => $format, 'image/png' => $format] + $formats);
}
add_filter('big_image_size_threshold', static fn (): int => 1000);

/** @var list<string> $args the arguments after the file, set by `wp eval-file` */
$command = $args[0] ?? '';
$folder = $command === 'url' ? '2025/09' : '2025/08';
$files = [
    'photo' => ['file' => "{$folder}/fid-{$command}-photo.png", 'type' => 'png', 'w' => 400, 'h' => 300],
    'big'   => ['file' => "{$folder}/fid-{$command}-big.jpg", 'type' => 'jpg', 'w' => 1600, 'h' => 500],
];

switch ($command) {
    case 'staged':
        $dir = rtrim((string) ($args[1] ?? ''), '/');
        $dir !== '' || med_fail('usage: staged <dir>');
        $staged = [];
        $media = [];
        $id = 9001;
        foreach ($files as $f) {
            med_image("{$dir}/{$f['file']}", $f['type'], $f['w'], $f['h'], $id);
            $staged[$f['file']] = "{$dir}/{$f['file']}";
            $media[] = ['id' => $id++, 'filename' => basename($f['file']), 'file' => $f['file']];
        }
        break;

    case 'url':
        $uploads = rtrim((string) ($args[1] ?? ''), '/');
        $base = rtrim((string) ($args[2] ?? ''), '/');
        ($uploads !== '' && $base !== '') || med_fail('usage: url <uploads dir> <base URL>');
        $staged = [];
        $media = [];
        $id = 9101;
        foreach ($files as $f) {
            med_image("{$uploads}/{$f['file']}", $f['type'], $f['w'], $f['h'], $id);
            $media[] = ['id' => $id++, 'filename' => basename($f['file']), 'url' => "{$base}/{$f['file']}", 'file' => $f['file'],
                'sha256' => hash_file('sha256', "{$uploads}/{$f['file']}")];
        }
        break;

    default:
        med_fail("unknown command '{$command}'");
}

$snapshot = ['meta' => ['schema' => '1.9'], 'media' => $media];
$before = med_attachments();

$first = med_import($snapshot, $staged);
$first['media_sideloaded'] === 2 || med_fail("the first import brought {$first['media_sideloaded']} files, not 2", $first['warnings']);
$stored = [];
foreach ($files as $key => $f) {
    $local = (int) (get_posts(['post_type' => 'attachment', 'post_status' => 'inherit', 'posts_per_page' => 1, 'fields' => 'ids',
        'meta_query' => [['key' => MediaResolver::FILE_META, 'value' => $f['file']]]])[0] ?? 0);
    $local > 0 || med_fail("{$f['file']}: no attachment records it");
    $stored[$key] = (string) get_post_meta($local, '_wp_attached_file', true);
}
echo "first import: 2 files, stored as ", implode(', ', $stored), "\n";
str_contains($stored['big'], '-scaled') || med_fail('the big image was not scaled: the case under test did not happen');
if ($format !== '') {
    $extension = $format === 'image/avif' ? '.avif' : '.webp';
    str_ends_with($stored['photo'], $extension) || med_fail("the photo was not converted to {$extension}: the case under test did not happen");
} else {
    echo "  note: this host's image library writes neither AVIF nor WebP; only scaling is covered\n";
}

$creates = med_creates($snapshot, $staged);
$creates === [] || med_fail('the second plan would bring files again', $creates);
$second = med_import($snapshot, $staged);
$second['media_sideloaded'] === 0 || med_fail("the second import brought {$second['media_sideloaded']} files again", $second['warnings']);
($added = med_attachments() - $before) === 2 || med_fail("{$added} attachments added in all, not 2");
echo "second import: every file matched, no attachment added\n";

if ($command === 'staged') {
    // Other bytes under the same name: a new file.
    med_image($staged[$files['photo']['file']], 'png', 400, 300, 4242);
    $creates = med_creates($snapshot, $staged);
    $creates === ['create ' . basename($files['photo']['file'])] || med_fail('a changed file should plan as the one new file', $creates);
    echo "changed bytes: planned as a new file\n";
}
