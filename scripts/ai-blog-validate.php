<?php
/**
 * CLI: validate the COMPLETE AI blog pipeline end to end, with the real providers,
 * without ever publishing.
 *
 *   php scripts/ai-blog-validate.php                      preflight only (no API call, nothing written)
 *   php scripts/ai-blog-validate.php --confirm-real-api   run ONE validation job: REAL API calls, billed
 *   Options: --category="Education Technology"   --allow-production (required when not on a local install)
 *
 * Guarantees: the article is always saved as a DRAFT (auto_publish is neither read nor changed),
 * no retries (cron ignores validation jobs), one validation at a time, max 3 per hour,
 * topic/blog/settings/cron data of existing content is never modified or deleted.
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

$confirm = false;
$allowProd = false;
$category = null;
foreach (array_slice($argv, 1) as $a) {
    if ($a === '--confirm-real-api') { $confirm = true; }
    elseif ($a === '--allow-production') { $allowProd = true; }
    elseif (str_starts_with($a, '--category=')) { $category = trim(substr($a, 11), " \"'"); }
    else { fwrite(STDERR, "Unknown option: $a\n"); exit(2); }
}
$isLocal = defined('EP_ENV') && EP_ENV === 'local';
$line = static fn(string $k, $v) => printf("  %-26s %s\n", $k . ':', is_bool($v) ? ($v ? 'yes' : 'no') : (string) $v);

echo "== EduPortal AI Blog — validation runner ==\n";
echo "Environment: " . (defined('EP_ENV') ? EP_ENV : '?') . "   Site: " . aiblog_site_base() . "\n\n-- Preflight (read-only) --\n";
$prov = aiblog_setting('primary_provider');
$line('Primary provider', $prov . ' / ' . aiblog_setting('model_' . $prov));
$line('Image provider/model', aiblog_setting('image_provider') . ' / ' . aiblog_setting('image_model_openai'));
$line('API key saved', aiblog_provider_usable($prov) ? 'yes (' . aiblog_mask(aiblog_setting('key_' . $prov)) . ')' : 'NO');
$line('Last connection test', aiblog_setting('test_status_' . $prov) ?: 'never');
$line('Editorial review / revisions', aiblog_setting('editorial_review') . ' / max ' . aiblog_setting('max_revisions'));
$line('Thresholds text / image', aiblog_setting('min_quality_score') . ' / ' . aiblog_setting('min_image_score'));
$line('Art dir / image review', aiblog_setting('art_direction') . ' / ' . aiblog_setting('image_review'));
$line('Brand composition', aiblog_setting('image_overlay') . ' (FreeType ' . (aiblog_can_typeset() ? 'OK' : 'MISSING — headline/chip skipped') . ')');
$line('auto_publish (untouched)', aiblog_setting('auto_publish') . '  -> validation ignores it, always draft');
$line('Cron schedule (untouched)', 'day ' . aiblog_setting('schedule_day') . ' ' . aiblog_setting('schedule_time') . ' ' . aiblog_setting('timezone') . ', automation enabled=' . aiblog_setting('enabled'));
$free = aiblog_lock();
if ($free) { aiblog_unlock(); }
$line('Run lock free', $free);
$busy = $m->rawQuery("SELECT id FROM ep_ai_blog_jobs WHERE job_key LIKE 'validate-%' AND status IN ('queued','running') AND created_at > (NOW() - INTERVAL 30 MINUTE)");
$line('Validation already running', (bool) $busy);

if (!$confirm) {
    echo "\nPreflight only. No API call was made and nothing was written.\nTo run ONE real validation (billed API calls; result stays a draft):\n  php scripts/ai-blog-validate.php --confirm-real-api\n";
    exit(0);
}
if (!$isLocal && !$allowProd) {
    fwrite(STDERR, "\nRefusing: this is not a local install. Add --allow-production to create a validation DRAFT on this site.\n");
    exit(2);
}
if (!aiblog_provider_usable($prov)) {
    fwrite(STDERR, "\nRefusing: no usable API key for '$prov'.\n");
    exit(2);
}

echo "\n-- Running ONE validation job (real API calls; can take several minutes) --\n";
$t0 = microtime(true);
$res = aiblog_run_validation($category);
$secs = (int) round(microtime(true) - $t0);
echo ($res['ok'] ? 'RESULT: ' : 'RESULT (not ok): ') . $res['message'] . "  [{$secs}s]\n";
$job = $res['job'];
if (!$job) {
    exit(1);
}
$jid = (int) $job['id'];
$q = json_decode((string) $job['quality_json'], true) ?: [];
$ad = json_decode((string) $job['art_direction'], true) ?: [];
echo "\n-- Job #$jid --\n";
foreach (['status', 'stage', 'topic', 'category', 'provider_used', 'word_count', 'editorial_status', 'quality_score', 'source_status', 'revisions', 'image_status', 'image_model', 'image_path', 'image_alt', 'draft_reason', 'error_message', 'attempts'] as $k) {
    $line($k, (string) ($job[$k] ?? ''));
}
echo "\n-- Editorial --\n";
$line('Writing review', $q['text']['review_status'] ?? '-');
foreach (($q['text']['dimensions'] ?? []) as $k => $v) { $line('  ' . $k, $v); }
foreach (($q['text']['log'] ?? []) as $l) { echo "  log: $l\n"; }
foreach (($q['text']['issues'] ?? []) as $i) { echo "  finding: $i\n"; }
echo "\n-- Image --\n";
$line('Art style', ($ad['style'] ?? '-') . ' ' . ($ad['style_name'] ?? ''));
$line('Concept', mb_substr((string) ($ad['concept'] ?? ''), 0, 160));
$line('Headline (composed)', $ad['typography']['headline'] ?? '-');
$line('Image score', $q['image']['score'] ?? '-');
$line('Vision review', $q['image']['review'] ?? '-');
$line('Composition', json_encode($q['image']['composition'] ?? []));
$line('Inline visual', $q['visual'] ?? '-');
echo "\n-- Provider calls (ep_ai_blog_provider_logs) --\n";
foreach ($m->rawQuery('SELECT purpose, model, ok, http_status, latency_ms, tokens_in, tokens_out, attempt, error_message FROM ep_ai_blog_provider_logs WHERE job_id = ? ORDER BY id', [$jid]) as $c) {
    printf("  %-13s %-22s %-4s http=%-4s %6sms in=%-6s out=%-6s try=%s %s\n", $c['purpose'], (string) $c['model'], $c['ok'] ? 'ok' : 'FAIL', (string) $c['http_status'], (string) $c["latency_ms"], (string) $c['tokens_in'], (string) $c['tokens_out'], $c['attempt'], mb_substr((string) $c["error_message"], 0, 120));
}
echo "\n-- Safety checks --\n";
$blog = $job['blog_id'] ? ($m->rawQuery('SELECT id, slug, status, featured_image FROM ep_blogs WHERE id = ?', [(int) $job['blog_id']])[0] ?? null) : null;
if ($blog) {
    $line('Blog #' . $blog['id'] . ' status', $blog['status'] . ($blog['status'] === 'draft' ? '  (OK)' : '  <-- UNEXPECTED'));
    $base = aiblog_site_base();
    $page = aiblog_http_raw('GET', $base . '/blog-post.php?slug=' . urlencode((string) $blog['slug']), [], null, 30);
    $site = aiblog_http_raw('GET', $base . '/sitemap.php', [], null, 30);
    $line('Public URL (expect 404)', $page[0] . ($page[0] === 404 ? '  (OK)' : '  <-- UNEXPECTED'));
    $line('In sitemap (expect no)', str_contains($site[1], (string) $blog['slug']) ? 'YES <-- UNEXPECTED' : 'no  (OK)');
    echo "\nInspect it: CMS > AI Blog Automation > Review > job #$jid  (Approve is a manual decision; nothing was published)\n";
}
exit($res['ok'] ? 0 : 1);
