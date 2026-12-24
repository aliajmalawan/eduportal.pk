<?php
/**
 * Re-encode any features-page image that is still a PNG or JPEG.
 *
 * cms_upload_feature_image() converts uploads to WebP, but anything uploaded
 * before that landed is still whatever it arrived as -- and a screenshot PNG
 * is roughly ten times the size of the same picture as WebP. This finds those
 * rows, converts the file, and points the row at the new one.
 *
 * Safe to run more than once: a row already on .webp is skipped, and a file
 * that cannot be read or encoded is left exactly as it is.
 *
 *   php scripts/optimize-feature-images.php          # report only
 *   php scripts/optimize-feature-images.php --apply  # convert and update
 */
require_once __DIR__ . '/../includes/cms.php';
require_once __DIR__ . '/../cms/includes/bootstrap.php';

global $m;
$apply = in_array('--apply', $argv, true);
$root = dirname(__DIR__);

$m->where('hero_image', '', '!=');
$rows = $m->get('ep_features') ?: [];

$done = 0;
$saved = 0;
$skipped = 0;

foreach ($rows as $f) {
    $rel = trim((string) $f['hero_image']);
    $ext = strtolower((string) pathinfo($rel, PATHINFO_EXTENSION));

    if ($ext === 'webp') {
        $skipped++;
        continue;
    }

    $abs = $root . '/' . ltrim($rel, '/');
    if (!is_file($abs)) {
        printf("  %-46s MISSING FILE  %s\n", mb_substr((string) $f['title'], 0, 46), $rel);
        continue;
    }

    // Images outside the features folder belong to something else -- the
    // shared dashboard screenshot is referenced by several rows and by the
    // hero, and converting it here would be a change nobody asked for.
    if (!str_starts_with($rel, 'assets/features/')) {
        printf("  %-46s SKIPPED (not ours)  %s\n", mb_substr((string) $f['title'], 0, 46), $rel);
        $skipped++;
        continue;
    }

    $before = filesize($abs);

    if (!$apply) {
        printf("  %-46s %7.0fKB  %s\n", mb_substr((string) $f['title'], 0, 46), $before / 1024, basename($rel));
        $done++;
        continue;
    }

    $new = cms_reencode_as_webp($abs, 1600, 82);
    if ($new === '') {
        printf("  %-46s COULD NOT ENCODE\n", mb_substr((string) $f['title'], 0, 46));
        continue;
    }

    $after = filesize($new);
    $dim = @getimagesize($new);
    $newRel = 'assets/features/' . basename($new);

    $m->where('id', (int) $f['id']);
    $ok = $m->update('ep_features', [
        'hero_image' => $newRel,
        'hero_w' => (int) ($dim[0] ?? 0),
        'hero_h' => (int) ($dim[1] ?? 0),
    ]);

    printf(
        "  %-46s %7.0fKB -> %6.0fKB  (-%.0f%%)  %s\n",
        mb_substr((string) $f['title'], 0, 46),
        $before / 1024,
        $after / 1024,
        (1 - $after / $before) * 100,
        $ok ? 'row updated' : 'ROW UPDATE FAILED'
    );

    $done++;
    $saved += $before - $after;
}

echo "\n";
if ($apply) {
    printf("  converted %d, already WebP %d, saved %.1fMB\n", $done, $skipped, $saved / 1048576);
} else {
    printf("  %d would be converted, %d already WebP. Re-run with --apply.\n", $done, $skipped);
}
