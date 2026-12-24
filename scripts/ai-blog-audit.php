<?php
/**
 * CLI: audit one blog (SEO, canonical, structured data, links, image, duplicates).
 *   php scripts/ai-blog-audit.php <blog_id|slug>
 *   php scripts/ai-blog-audit.php --regenerate-image <blog_id|slug>   (real image API call; text untouched)
 *   php scripts/ai-blog-audit.php --test-image                        (real image API call; nothing published)
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$_SERVER['HTTP_HOST'] = $_SERVER['HTTP_HOST'] ?? 'eduportal.pk';
require_once dirname(__DIR__) . '/includes/cms.php';
require_once dirname(__DIR__) . '/includes/aiblog/pipeline.php';
aiblog_ensure_schema();
global $m;

$args = array_slice($argv, 1);
$mode = 'audit';
if ($args && str_starts_with($args[0], '--')) {
    $mode = ltrim(array_shift($args), '-');
}
$resolve = static function (string $ref) use ($m): int {
    $r = ctype_digit($ref) ? $m->rawQuery('SELECT id FROM ep_blogs WHERE id = ?', [(int) $ref]) : $m->rawQuery('SELECT id FROM ep_blogs WHERE slug = ?', [$ref]);
    return $r ? (int) $r[0]['id'] : 0;
};
if ($mode === 'test-image') {
    [$ok, $msg] = aiblog_test_image();
    echo ($ok ? 'OK: ' : 'FAILED: ') . $msg . "\n";
    exit($ok ? 0 : 1);
}
$id = $resolve($args[0] ?? '');
if (!$id) {
    fwrite(STDERR, "Usage: php scripts/ai-blog-audit.php [--regenerate-image] <blog_id|slug>\n");
    exit(2);
}
if ($mode === 'regenerate-image') {
    [$ok, $msg] = aiblog_regenerate_image($id);
    echo ($ok ? 'OK: ' : 'FAILED: ') . $msg . "\n";
    exit($ok ? 0 : 1);
}
$fails = 0;
foreach (aiblog_audit_blog($id) as $c) {
    $fails += $c['status'] === 'fail' ? 1 : 0;
    printf("[%-4s] %-11s %-45s %s\n", strtoupper($c['status']), $c['group'], $c['name'], $c['detail']);
}
echo $fails ? "\n$fails check(s) FAILED\n" : "\nAll checks passed\n";
exit($fails ? 1 : 0);
