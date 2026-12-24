<?php
/**
 * One-off maintenance: shrink already-uploaded images that are stored larger
 * than any page ever renders them.
 *
 * The CMS now caps new uploads (cms_compress_blog_image_to_file), but files
 * uploaded before that change are still at the old ceiling -- video
 * testimonial thumbnails, for instance, were stored at 1200x675 while the
 * widest slot on any page or viewport renders them at 429px.
 *
 * These folders are excluded from git (they are admin content), so this has to
 * run wherever the files live. Safe to re-run: anything already small enough is
 * skipped. Regenerate the .webp siblings afterwards with
 * scripts/convert-images-to-webp.php.
 *
 *   php scripts/downscale-uploaded-images.php          # report only
 *   php scripts/downscale-uploaded-images.php --apply  # actually rewrite
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}
require_once dirname(__DIR__) . '/cms/includes/bootstrap.php';

// Widest rendered width measured across every page at 390-1920px, doubled for
// retina and rounded up. dashboard.png and careers-team.jpg are deliberately
// absent: the product tour scales dashboard.png up to 1450px, and the careers
// hero is full-bleed to 1905px.
$limits = [
    'assets/thumbnail'            => 900,
    'assets/case-study-thumbnail' => 900,
    'assets/blog-thumbnail'       => 1000,
    'assets/team-photos'          => 800,
    'assets/branding'             => 512,
];

$apply = in_array('--apply', $argv, true);
$root = dirname(__DIR__);
$totalBefore = $totalAfter = 0;
$changed = $skipped = 0;

foreach ($limits as $rel => $max) {
    $dir = $root . '/' . $rel;
    if (!is_dir($dir)) {
        continue;
    }
    foreach (glob($dir . '/*') as $abs) {
        if (!is_file($abs) || preg_match('/\.webp$/i', $abs)) {
            continue;   // .webp siblings are rebuilt from the source afterwards
        }
        $info = @getimagesize($abs);
        if (!$info) {
            continue;
        }
        [$w, $h] = $info;
        $before = filesize($abs);
        // Skip anything already at or near the ceiling. Re-encoding an
        // 803x800 photo down to 800x797 costs a generation of JPEG quality
        // and saves nothing, so only act on a worthwhile reduction.
        if (max($w, $h) <= (int) round($max * 1.1)) {
            $skipped++;
            continue;
        }
        $totalBefore += $before;
        if ($apply) {
            cms_downscale_image_in_place($abs, $max);
            clearstatcache(true, $abs);
            $after = filesize($abs);
            [$nw, $nh] = getimagesize($abs);
        } else {
            $scale = min($max / $w, $max / $h);
            $nw = (int) round($w * $scale);
            $nh = (int) round($h * $scale);
            $after = (int) ($before * $scale * $scale);   // rough estimate only
        }
        $totalAfter += $after;
        $changed++;
        printf(
            "  %-52s %5dx%-5d %7.0f KB -> %5dx%-5d %7.0f KB\n",
            basename($abs), $w, $h, $before / 1024, $nw, $nh, $after / 1024
        );
    }
}

printf(
    "\n%s: %d file(s) resized, %d already small enough. %.1f MB -> %.1f MB%s\n",
    $apply ? 'Applied' : 'Dry run (estimate)',
    $changed, $skipped, $totalBefore / 1048576, $totalAfter / 1048576,
    $apply ? '' : "  — re-run with --apply to write"
);
if ($apply && $changed) {
    echo "Now run: php scripts/convert-images-to-webp.php\n";
}
