<?php
/**
 * AI Blog Automation tests (plain PHP CLI). Local DB only; all HTTP to AI
 * providers / feeds is mocked, requests to the local site are real.
 *
 *   php tests/aiblog/run.php
 */
putenv('APP_ENV=local');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_HOST'] = 'localhost';
require_once dirname(__DIR__, 2) . '/includes/cms.php';
require_once dirname(__DIR__, 2) . '/includes/aiblog/pipeline.php';
if (!defined('EP_ENV') || EP_ENV !== 'local') {
    fwrite(STDERR, "Refusing to run outside local.\n");
    exit(2);
}
global $m;
aiblog_ensure_schema();
$GLOBALS['EP_AIBLOG_NO_SLEEP'] = true;
date_default_timezone_set('Asia/Karachi');

$pass = 0; $fail = 0; $failures = [];
function ok(bool $c, string $name, string $detail = ''): void {
    global $pass, $fail, $failures;
    if ($c) { $pass++; echo "  ok   $name\n"; } else { $fail++; $failures[] = $name; echo "  FAIL $name $detail\n"; }
}
function relax(): void { global $m; $m->rawQuery("UPDATE ep_ai_blog_jobs SET created_at = NOW() - INTERVAL 3 HOUR WHERE trigger_type IN ('manual','regenerate')"); }
function section(string $t): void { echo "\n== $t ==\n"; }

/* ---- baseline & backups so we can restore settings ---- */
$blogsBefore = (int) $m->rawQuery('SELECT COUNT(*) c FROM ep_blogs')[0]['c'];
$blogMax = (int) $m->rawQuery('SELECT COALESCE(MAX(id),0) i FROM ep_blogs')[0]['i'];
$settingsBackup = $m->rawQuery('SELECT * FROM ep_ai_blog_settings');
$jobBase = (int) $m->rawQuery('SELECT COALESCE(MAX(id),0) i FROM ep_ai_blog_jobs')[0]['i'];
$files = [];
// Snapshot every AI-blog table so the suite can restore real data exactly (jobs, history, logs, settings).
foreach (['ep_ai_blog_jobs', 'ep_ai_blog_topic_history', 'ep_ai_blog_provider_logs'] as $t) {
    $m->mysqli()->query("DROP TABLE IF EXISTS zz_bak_$t");
    $m->mysqli()->query("CREATE TABLE zz_bak_$t AS SELECT * FROM $t");
}

/* ---- mock world ---- */
$recent = static fn(int $daysAgo) => gmdate('D, d M Y H:i:s +0000', time() - $daysAgo * 86400);
$feedItems = [
    ['Schools adopt AI tutoring assistants across classrooms', 'https://news.test/ai-tutoring', 2],
    ['New cybersecurity guidance for school data systems', 'https://news.test/school-cyber', 3],
    ['Cloud platforms add attendance analytics for education', 'https://news.test/cloud-attendance', 4],
    ['Ancient story from last year about schools', 'https://news.test/old', 400],
];
$mode = ['openai' => 'ok', 'gemini' => 'ok', 'claude' => 'ok', 'image' => 'ok', 'badOnce' => false];
$calls = [];
$articleFor = function (string $title, array $srcUrls, int $words = 1350, bool $noFaq = false): string {
    $para = static fn($i) => '<p>School leaders evaluating technology need dependable evidence, clear rollout plans and measurable outcomes for every module they adopt, section ' . $i . ' of this guide explains one more practical consideration in plain language for busy administrators and teachers across Pakistan.</p>';
    $h = '<p>Intro: ' . $title . ' matters for schools. Read the <a href="' . $srcUrls[0] . '">original report</a> and see our <a href="/features/fee-management">fee management</a> and <a href="/features/attendance">attendance</a> modules.</p>';
    $n = 0;
    for ($s = 1; $s <= 4; $s++) {
        $h .= "<h2>Section $s</h2><h3>Detail $s</h3>";
        for ($i = 0; $i < 4; $i++) { $h .= $para(++$n); }
    }
    while (aiblog_word_count($h) < $words) { $h .= $para(++$n); }
    $h .= '<script>alert(1)</script><a href="https://evil.example/fake">unverified</a>';
    $h .= '<h2>Conclusion</h2><p>Final thoughts for school leaders.</p>';
    if (!$noFaq) {
        $h .= '<h2>Frequently Asked Questions</h2>';
        for ($q = 1; $q <= 4; $q++) { $h .= "<h3>Question $q?</h3><p>Answer $q.</p>"; }
    }
    $h .= '<h2>Sources</h2><ul><li><a href="' . $srcUrls[0] . '">Source</a></li></ul>';
    return $h;
};
$png = (function () { $im = imagecreatetruecolor(800, 500); imagefill($im, 0, 0, imagecolorallocate($im, 30, 90, 160)); ob_start(); imagepng($im); return ob_get_clean(); })();
$counter = 0; $GLOBALS['TEST_BROKEN_SOURCE'] = false;
$GLOBALS['EP_AIBLOG_HTTP'] = function (string $method, string $url, array $headers, ?string $body, int $timeout) use (&$mode, &$calls, $feedItems, $recent, $articleFor, $png, &$counter): array {
    $calls[] = "$method $url";
    if (str_starts_with($url, 'http://localhost/')) {            // real local site
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_FOLLOWLOCATION => true]);
        $b = curl_exec($ch); $s = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
        return [$s, (string) $b];
    }
    if ($url === 'https://feed.test/rss') {
        $x = '<?xml version="1.0"?><rss version="2.0"><channel><title>t</title>';
        foreach ($feedItems as [$t, $u, $d]) {
            $x .= '<item><title>' . htmlspecialchars($t) . '</title><link>' . $u . '</link><pubDate>' . $recent($d) . '</pubDate><description>Summary of ' . htmlspecialchars($t) . '</description></item>';
        }
        return [200, $x . '</channel></rss>'];
    }
    if (str_starts_with($url, 'https://news.test/')) {
        if ($url === 'https://news.test/school-cyber' && $GLOBALS['TEST_BROKEN_SOURCE'] ?? false) { return [404, 'nope']; }
        return [200, '<html><body><article>' . str_repeat('This is a verifiable paragraph of article text about education technology adoption. ', 20) . '</article></body></html>'];
    }
    $isModels = $method === 'GET' && (str_contains($url, '/models'));
    foreach (['openai' => 'api.openai.com', 'gemini' => 'generativelanguage.googleapis.com', 'claude' => 'api.anthropic.com'] as $p => $host) {
        if (!str_contains($url, $host)) { continue; }
        if (str_contains($url, 'images/generations') || ($p === 'gemini' && str_contains($url, 'image'))) {
            if ($mode['image'] !== 'ok') { return [500, '{"error":{"message":"image boom"}}']; }
            return $p === 'openai'
                ? [200, json_encode(['data' => [['b64_json' => base64_encode($png)]]])]
                : [200, json_encode(['candidates' => [['content' => ['parts' => [['inlineData' => ['mimeType' => 'image/png', 'data' => base64_encode($png)]]]]]]])];
        }
        if ($isModels) {
            return [200, json_encode($p === 'gemini' ? ['models' => [['name' => 'models/gemini-2.5-flash']]] : ['data' => [['id' => 'gpt-4.1'], ['id' => 'claude-sonnet-5-5']]])];
        }
        if ($mode[$p] === 'fail') { return [500, '{"error":{"message":"upstream down"}}']; }
        // article request: extract first source URL from prompt
        $src = ['https://news.test/ai-tutoring'];
        if (preg_match('#URL: (https://news\.test/[a-z\-]+)#', (string) $body, $mm)) { $src = [$mm[1]]; }
        $counter++;
        $wordsA = ['Quantum','Harbor','Lantern','Meadow','Orchid','Summit','Falcon','Ember','Glacier','Willow','Pixel','Voyage'];
        $wordsB = ['Robotics','Archives','Telemetry','Canteen','Observatory','Scholarships','Timetables','Biometrics','Curriculum','Mentorship','Gamification','Logistics'];
        $title = 'Why ' . $wordsA[$counter % 12] . ' ' . $wordsB[($counter * 5 + 3) % 12] . ' will reshape how principals plan ' . $wordsA[($counter * 7 + 1) % 12] . ' ' . $wordsB[($counter * 3) % 12] . ' budgets';
        $html = $articleFor($title, $src, 1350, $mode['badOnce']);
        if ($mode['badOnce']) { $mode['badOnce'] = false; }
        $json = json_encode([
            'title' => $title, 'seo_title' => 'School technology change ' . $counter, 'meta_description' => 'A practical guide for school leaders on adopting new classroom technology safely, with examples and FAQs. #' . $counter,
            'focus_keyword' => 'school technology', 'secondary_keywords' => ['edtech', 'school erp'], 'slug' => 'zzt-school-tech-' . $counter . '-' . substr(md5((string) microtime(true)), 0, 5),
            'excerpt' => 'A practical guide.', 'image_alt' => 'Abstract technology illustration', 'image_prompt' => 'abstract school technology', 'content_html' => $html,
        ]);
        return match ($p) {
            'openai' => [200, json_encode(['choices' => [['message' => ['content' => $json]]], 'usage' => ['prompt_tokens' => 100, 'completion_tokens' => 200]])],
            'gemini' => [200, json_encode(['candidates' => [['content' => ['parts' => [['text' => $json]]]]], 'usageMetadata' => ['promptTokenCount' => 100, 'candidatesTokenCount' => 200]])],
            'claude' => [200, json_encode(['content' => [['type' => 'text', 'text' => $json]], 'usage' => ['input_tokens' => 100, 'output_tokens' => 200]])],
        };
    }
    return [404, 'unmocked ' . $url];
};

/* ---- configure ---- */
aiblog_set('feed_urls', 'https://feed.test/rss');
aiblog_set('key_openai', 'sk-test-openai-1234567890');
aiblog_set('key_gemini', 'gem-test-key-1234567890');
aiblog_set('key_claude', 'sk-ant-test-1234567890');
aiblog_set('primary_provider', 'openai');
foreach (['openai','gemini','claude'] as $pp) { aiblog_set('enabled_' . $pp, '1'); }
aiblog_set('fallback_provider', 'claude');
aiblog_set('image_provider', 'openai');
aiblog_set('auto_publish', '1');
aiblog_set('max_attempts', '3');
aiblog_set('min_words', '1200');
aiblog_set('max_words', '1800');
// premium-editorial layers are covered by tests/aiblog/editorial.php; keep this suite focused on plumbing
foreach (['quality_gate', 'editorial_review', 'art_direction', 'image_review', 'inline_visuals'] as $__k) { aiblog_set($__k, '0'); }

section('Secure credential storage');
$raw = $m->rawQuery("SELECT setting_value FROM ep_ai_blog_settings WHERE setting_key='key_openai'")[0]['setting_value'];
ok(!str_contains($raw, 'sk-test-openai') && str_starts_with($raw, 'v1:'), 'key stored encrypted, not plaintext');
ok(aiblog_setting('key_openai') === 'sk-test-openai-1234567890', 'key decrypts correctly');
ok(aiblog_decrypt(substr($raw, 0, -4) . 'AAAA') === '', 'tampered ciphertext rejected');
ok(aiblog_mask('sk-test-openai-1234567890') === 'sk-••••••••7890', 'mask hides key');

section('Connection tests (3 providers)');
foreach (['openai', 'gemini', 'claude'] as $p) {
    $r = aiblog_test_connection($p);
    ok($r['ok'], "test connection $p", $r['message']);
}
aiblog_set('key_gemini', '');
ok(!aiblog_test_connection('gemini')['ok'], 'missing key reported');
aiblog_set('key_gemini', 'gem-test-key-1234567890');

section('Research');
$res = aiblog_research(['Artificial Intelligence', 'Education Technology']);
ok($res['url'] !== '' && count($res['sources']) >= 1, 'research returns verified sources');
ok(!str_contains($res['url'], 'old'), 'old (400-day) item excluded');
$GLOBALS['TEST_BROKEN_SOURCE'] = true;
$res2 = aiblog_research(['Cybersecurity']);
ok(!in_array('https://news.test/school-cyber', array_column($res2['sources'], 'url'), true), 'unreachable source (404) not used');
$GLOBALS['TEST_BROKEN_SOURCE'] = false;
ok(aiblog_similarity('AI tutoring assistants in schools', 'Schools adopt AI tutoring assistants') > 0.4, 'similarity detects related titles');
ok(!aiblog_is_safe_public_url('http://127.0.0.1/x') && !aiblog_is_safe_public_url('http://localhost/x') && aiblog_is_safe_public_url('https://news.test/x'), 'SSRF guard');

section('Sanitizer / validation');
$s = aiblog_sanitize_html('<h1>x</h1><script>a()</script><p onclick="x()">hi <a href="javascript:evil()">bad</a></p><iframe src=x></iframe>');
ok(!str_contains($s, 'script') && !str_contains($s, 'onclick') && !str_contains($s, 'javascript') && !str_contains($s, 'iframe') && str_contains($s, '<h2>'), 'script/attrs/js: links stripped');
try {
    aiblog_validate_article(['title' => 'A reasonably long title here', 'seo_title' => 'x', 'meta_description' => str_repeat('d', 90), 'focus_keyword' => 'k', 'slug' => 's', 'excerpt' => 'e', 'image_alt' => 'a', 'content_html' => '<h2>A</h2><p>short</p>'], ['sources' => [['url' => 'https://news.test/a']]], 1200, 1800);
    ok(false, 'short article rejected');
} catch (RuntimeException $e) { ok(str_contains($e->getMessage(), 'Word count'), 'short article rejected'); }

section('Full pipeline — OpenAI primary, auto publish');
[$okRun, $msg, $jid] = relax() ?: aiblog_run_manual('Education Technology');
$job = aiblog_get_job($jid);
ok($okRun && $job['status'] === 'published', 'manual run published', $msg);
ok($job['provider_used'] === 'openai' && $job['research_status'] === 'ok' && $job['generation_status'] === 'ok' && $job['image_status'] === 'ok', 'stage statuses recorded');
$blog = $m->rawQuery('SELECT * FROM ep_blogs WHERE id = ?', [(int) $job['blog_id']])[0] ?? null;
ok($blog && $blog['status'] === 'published' && $blog['category'] === 'Education Technology', 'row inserted in ep_blogs');
ok($blog && $blog['meta_title'] !== '' && $blog['meta_description'] !== '' && $blog['meta_keywords'] !== '' && str_contains($blog['canonical_url'], 'slug=' . $blog['slug']), 'SEO fields saved');
ok($blog && !str_contains($blog['content'], '<script') && !str_contains($blog['content'], 'evil.example') && str_contains($blog['content'], 'news.test'), 'unsafe/unverified content removed, verified source kept');
$jpg = $blog ? dirname(__DIR__, 2) . '/' . $blog['featured_image'] : '';
$files[] = $jpg; $files[] = $jpg . '.webp'; $files[] = dirname(__DIR__, 2) . '/' . $blog['blog_thumbnail']; $files[] = dirname(__DIR__, 2) . '/' . $blog['blog_thumbnail'] . '.webp';
ok(is_file($jpg) && getimagesize($jpg)[0] === 1200 && getimagesize($jpg)[1] === 630, 'featured image 1200x630 saved');
ok($blog && preg_match('#^assets/blog-thumbnail/zzt-school-tech#', $blog['featured_image']) === 1, 'meaningful image filename');
ok($job['public_url'] !== '' && !$job['error_message'], 'public URL verified (live page + sitemap + image URL)', (string) $job['error_message']);
ok($job['image_status'] === 'ok' && $job['image_model'] === 'gpt-image-2.6-flare' && $job['image_provider'] === 'openai' && $job['image_path'] === $blog['featured_image'], 'job records image status/provider/model/path');
ok(trim((string) $job['image_alt']) !== '' && $job['image_error'] === null, 'alt text stored, no image error');
ok(aiblog_verify_image_files(['featured' => $blog['featured_image'], 'card' => $blog['blog_thumbnail']]) === null, 'image files verified (JPEG, 1200x630 / 600x400)');
$imgBody = @file_get_contents('http://localhost/eduportal.pk/' . $blog['featured_image']);
ok($imgBody !== false && strlen($imgBody) > 4000 && getimagesizefromstring($imgBody)['mime'] === 'image/jpeg', 'featured image reachable at public URL as image/jpeg');
$sentPrompt = '';

$page = @file_get_contents($job['public_url']);
ok($page !== false && str_contains($page, 'BlogPosting') && str_contains($page, $blog['title']), 'article renders on public blog-post page with Article schema');
$list = @file_get_contents('http://localhost/eduportal.pk/blog.php');
ok($list !== false && str_contains($list, $blog['slug']), 'article appears on public blog listing');
ok(str_contains((string) @file_get_contents('http://localhost/eduportal.pk/sitemap.xml'), 'slug=' . $blog['slug']), 'sitemap lists the new article');
$logCount = (int) $m->rawQuery('SELECT COUNT(*) c FROM ep_ai_blog_provider_logs WHERE job_id = ? AND ok = 1', [$jid])[0]['c'];
ok($logCount >= 2, 'provider calls logged (article + image)');
ok((int) $m->rawQuery('SELECT COUNT(*) c FROM ep_ai_blog_topic_history WHERE job_id = ?', [$jid])[0]['c'] === 1, 'topic history recorded');

section('Topic duplication prevention');
$used = $job['source_url'];
$seen = [$used];
for ($i = 0; $i < 3; $i++) {
    [$o, $mm2, $j2] = relax() ?: aiblog_run_manual();
    $jj = aiblog_get_job($j2);
    if ($o) { ok(!in_array($jj['source_url'], $seen, true), 'run ' . ($i + 2) . ' picks a NEW topic'); $seen[] = $jj['source_url']; }
    else { ok(str_contains($mm2, 'none were new') || str_contains($mm2, 'no recent'), 'topics exhausted -> clean failure, no duplicate', $mm2); break; }
}
ok(count($seen) === count(array_unique($seen)), 'no source published twice');

section('Idempotency / locking / rate limit');
ok(aiblog_create_job('sched-TEST-W01', 'schedule') > 0 && aiblog_create_job('sched-TEST-W01', 'schedule') === null, 'duplicate job key rejected');
ok(aiblog_lock() && true, 'lock acquired');
$ok2 = relax() ?: aiblog_run_manual();
ok($ok2[0] === false, 'second run blocked while locked');
aiblog_unlock();
$m->rawQuery("DELETE FROM ep_ai_blog_jobs WHERE job_key = 'sched-TEST-W01'");

section('Schedule logic (Asia/Karachi, Monday 10:00)');
aiblog_set('enabled', '1'); aiblog_set('schedule_day', '1'); aiblog_set('schedule_time', '10:00'); aiblog_set('frequency_weeks', '1');
$tz = new DateTimeZone('Asia/Karachi');
$m->rawQuery("DELETE FROM ep_ai_blog_jobs WHERE job_key LIKE 'sched-%'");
ok(!aiblog_schedule_due(new DateTimeImmutable('2030-03-04 09:59', $tz)), 'Monday 09:59 -> not due');
ok(aiblog_schedule_due(new DateTimeImmutable('2030-03-04 10:00', $tz)), 'Monday 10:00 -> due');
ok(!aiblog_schedule_due(new DateTimeImmutable('2030-03-11 09:00', $tz)), 'next Monday 09:00 -> not due yet');
ok(aiblog_schedule_due(new DateTimeImmutable('2030-03-06 12:00', $tz)), 'Wednesday, week not yet run -> still due (catch-up)');
aiblog_create_job(aiblog_week_key(new DateTimeImmutable('2030-03-04 10:00', $tz)), 'schedule');
ok(!aiblog_schedule_due(new DateTimeImmutable('2030-03-06 12:00', $tz)), 'week already has a job -> not due again');
$m->rawQuery("DELETE FROM ep_ai_blog_jobs WHERE job_key LIKE 'sched-%'");
aiblog_set('enabled', '0');
ok(!aiblog_schedule_due(new DateTimeImmutable('2030-03-04 11:00', $tz)), 'disabled -> never due');

section('Fallback provider');
aiblog_set('feed_urls', 'https://feed.test/rss');
$feedItems2 = true;
$mode['openai'] = 'fail';
$m->rawQuery("DELETE FROM ep_ai_blog_topic_history WHERE topic LIKE '%school%' OR 1=1");
[$o, $mm3, $j3] = relax() ?: aiblog_run_manual();
$jb = aiblog_get_job($j3);
ok($o && $jb['provider_used'] === 'claude', 'OpenAI down -> Claude fallback used', $mm3);
ok((int) $m->rawQuery("SELECT COUNT(*) c FROM ep_ai_blog_provider_logs WHERE job_id = ? AND provider='openai' AND ok=0", [$j3])[0]['c'] >= 1, 'failed OpenAI attempts logged');
$mode['openai'] = 'ok';

section('Corrective retry on invalid article (missing FAQ)');
$m->rawQuery('DELETE FROM ep_ai_blog_topic_history');
$mode['badOnce'] = true;
[$o, $mm4, $j4] = relax() ?: aiblog_run_manual();
ok($o, 'second attempt passes after validation feedback', $mm4);

section('Image failure is reported as failure (no silent generic fallback)');
$m->rawQuery('DELETE FROM ep_ai_blog_topic_history');
$mode['image'] = 'fail';
[$o, $mm5, $j5] = relax() ?: aiblog_run_manual();
$jb5 = aiblog_get_job($j5);
ok($o, 'article still published when only the image failed', $mm5);
ok($jb5['image_status'] === 'failed' && $jb5['image_error'] !== null && str_contains($jb5['image_error'], 'image boom'), 'image_status = failed with the real error text');
$b5 = $m->rawQuery('SELECT featured_image FROM ep_blogs WHERE id = ?', [(int) $jb5['blog_id']])[0] ?? [];
ok(($b5['featured_image'] ?? '') !== 'assets/og-share.jpg' && str_contains($b5['featured_image'] ?? '', 'placeholder'), 'generic EduPortal banner NOT used; neutral placeholder used');
ok(aiblog_verify_image_files(['featured' => $b5['featured_image'], 'card' => $m->rawQuery('SELECT blog_thumbnail FROM ep_blogs WHERE id = ?', [(int) $jb5['blog_id']])[0]['blog_thumbnail']]) === null, 'placeholder files are valid JPEGs of the right size');
$lg = (int) $m->rawQuery("SELECT COUNT(*) c FROM ep_ai_blog_provider_logs WHERE job_id = ? AND purpose='image' AND ok=0 AND error_message LIKE 'IMAGE GENERATION FAILED%'", [$j5])[0]['c'];
ok($lg >= 1, 'image failure written to provider logs');
$files[] = dirname(__DIR__, 2) . '/' . $b5['featured_image'];
foreach ($m->rawQuery('SELECT featured_image, blog_thumbnail FROM ep_blogs WHERE id = ?', [(int) $jb5['blog_id']]) as $rr) { foreach ($rr as $pth) { $files[] = dirname(__DIR__, 2) . '/' . $pth; $files[] = dirname(__DIR__, 2) . '/' . $pth . '.webp'; } }
$mode['image'] = 'ok';

section('Placeholder + prompt relevance');
$p1 = aiblog_placeholder_png('Cybersecurity', 'a'); $p2 = aiblog_placeholder_png('Cloud Computing', 'b'); $p3 = aiblog_placeholder_png('Cybersecurity', 'a');
ok($p1 !== $p2 && $p1 === $p3, 'placeholder differs per category and is deterministic');
$pr = aiblog_image_prompt(['title' => 'AI Safety in Schools: Key Insights from Microsoft\'s New Guide', 'focus_keyword' => 'AI safety in schools', 'secondary_keywords' => ['student privacy'], 'image_prompt' => 'a protective shield over student laptops with privacy padlocks']);
ok(str_contains($pr, 'AI Safety in Schools') && str_contains($pr, 'protective shield') && str_contains($pr, 'Do NOT draw a generic school-management dashboard'), 'prompt built from the article title, keyword and its concept; bans generic dashboard');
$pr2 = aiblog_image_prompt(['title' => 'AI Safety in Schools', 'focus_keyword' => 'AI safety', 'secondary_keywords' => [], 'image_prompt' => 'abstract blue gradient waves purple unrelated vibes everywhere']);
ok(!str_contains($pr2, 'unrelated vibes'), 'concept sharing no vocabulary with the article is discarded');

section('Regenerate image only');
$j8blog = (int) $jb5['blog_id'];
$before = $m->rawQuery('SELECT slug, content, title, meta_description, featured_image FROM ep_blogs WHERE id = ?', [$j8blog])[0];
$mode['image'] = 'fail';
[$okx, $msgx] = aiblog_regenerate_image($j8blog);
$same = $m->rawQuery('SELECT featured_image FROM ep_blogs WHERE id = ?', [$j8blog])[0]['featured_image'];
ok(!$okx && $same === $before['featured_image'], 'failed regeneration leaves the current image untouched', $msgx);
$mode['image'] = 'ok';
[$okx, $msgx] = aiblog_regenerate_image($j8blog);
$after = $m->rawQuery('SELECT slug, content, title, meta_description, featured_image FROM ep_blogs WHERE id = ?', [$j8blog])[0];
ok($okx && $after['featured_image'] !== $before['featured_image'] && $after['slug'] === $before['slug'] && $after['content'] === $before['content'] && $after['title'] === $before['title'] && $after['meta_description'] === $before['meta_description'], 'successful regeneration replaces only the image', $msgx);
$jr = $m->rawQuery('SELECT image_status, image_error FROM ep_ai_blog_jobs WHERE blog_id = ? ORDER BY id DESC LIMIT 1', [$j8blog])[0];
ok($jr['image_status'] === 'ok' && $jr['image_error'] === null, 'job image status flips to ok only after a real success');
$files[] = dirname(__DIR__, 2) . '/' . $after['featured_image']; $files[] = dirname(__DIR__, 2) . '/' . $after['featured_image'] . '.webp';
$tb = $m->rawQuery('SELECT blog_thumbnail FROM ep_blogs WHERE id = ?', [$j8blog])[0]['blog_thumbnail']; $files[] = dirname(__DIR__, 2) . '/' . $tb; $files[] = dirname(__DIR__, 2) . '/' . $tb . '.webp';

section('Audit (SEO, canonical, links, image, duplicates)');
$aud = aiblog_audit_blog((int) $job['blog_id']);
// this suite wipes topic history between scenarios on purpose, so later articles reuse the same source; the audit correctly flags that
$dupFlag = array_filter($aud, static fn($c) => $c['status'] === 'fail' && $c['name'] === 'Source used by only one article');
ok((bool) $dupFlag, 'audit flags a source reused by several articles (test artefact, proves the check works)');
$failsA = array_filter($aud, static fn($c) => $c['status'] === 'fail' && $c['name'] !== 'Source used by only one article');
ok(!$failsA, 'audit of the first generated article has no other failures', json_encode(array_values(array_map(static fn($c) => $c['name'] . ': ' . $c['detail'], $failsA))));
$names = array_column($aud, 'name');
foreach (['Exactly one canonical tag', 'Canonical equals article URL', 'Article structured data (BlogPosting)', 'Listed in sitemap.xml', 'Source link reachable', 'Public image URL', 'Not the generic EduPortal banner', 'No near-duplicate title'] as $need) { ok(in_array($need, $names, true), 'audit covers: ' . $need); }
$alt = (string) $m->rawQuery('SELECT image_alt FROM ep_ai_blog_jobs WHERE id = ?', [$jid])[0]['image_alt'];
ok($alt !== '' && str_contains((string) @file_get_contents($job['public_url']), 'alt="' . htmlspecialchars($alt, ENT_QUOTES) . '"'), 'SEO alt text rendered on the public page');
$m->rawQuery('UPDATE ep_blogs SET featured_image = ? WHERE id = ?', ['assets/og-share.jpg', (int) $job['blog_id']]);
$bad = array_column(array_filter(aiblog_audit_blog((int) $job['blog_id']), static fn($c) => $c['status'] === 'fail'), 'name');
ok(in_array('Not the generic EduPortal banner', $bad, true), 'audit flags an article that uses the generic banner');

section('Draft mode + approve');
$m->rawQuery('DELETE FROM ep_ai_blog_topic_history');
aiblog_set('auto_publish', '0');
[$o, $mm6, $j6] = relax() ?: aiblog_run_manual();
$jb6 = aiblog_get_job($j6);
$b6 = $m->rawQuery('SELECT status, published_at FROM ep_blogs WHERE id = ?', [(int) $jb6['blog_id']])[0] ?? [];
ok($o && $jb6['status'] === 'draft' && ($b6['status'] ?? '') === 'draft', 'draft mode saves unpublished article', $mm6);
ok(!str_contains((string) @file_get_contents('http://localhost/eduportal.pk/sitemap.xml'), (string) $m->rawQuery('SELECT slug FROM ep_blogs WHERE id = ?', [(int) $jb6['blog_id']])[0]['slug']), 'draft not in sitemap');
aiblog_set('auto_publish', '1');

section('Failure, retry & notification');
$m->rawQuery('DELETE FROM ep_ai_blog_topic_history');
$mode['openai'] = 'fail'; $mode['claude'] = 'fail';
[$o, $mm7, $j7] = relax() ?: aiblog_run_manual();
$jb7 = aiblog_get_job($j7);
ok(!$o && $jb7['status'] === 'failed' && $jb7['next_retry_at'] !== null && (int) $jb7['attempts'] === 1, 'all providers down -> failed with retry scheduled');
$mode['openai'] = 'ok'; $mode['claude'] = 'ok';
$m->rawQuery('UPDATE ep_ai_blog_jobs SET next_retry_at = NOW() - INTERVAL 1 MINUTE WHERE id = ?', [$j7]);
$log = aiblog_cron_tick();
$jb7 = aiblog_get_job($j7);
ok($jb7['status'] === 'published' && (int) $jb7['attempts'] === 2, 'cron retried failed job and it succeeded', implode(' | ', $log) . ' ' . $jb7['error_message']);
ok(aiblog_setting('last_cron_run') !== '', 'cron heartbeat recorded');

section('Regenerate keeps URL');
$m->rawQuery('DELETE FROM ep_ai_blog_topic_history');
$beforeSlug = $m->rawQuery('SELECT slug, content FROM ep_blogs WHERE id = ?', [(int) $jb7['blog_id']])[0];
[$o, $mm8, $j8] = relax() ?: aiblog_run_retry($j7);
$after = $m->rawQuery('SELECT slug, content FROM ep_blogs WHERE id = ?', [(int) $jb7['blog_id']])[0];
ok($o && $after['slug'] === $beforeSlug['slug'] && $after['content'] !== $beforeSlug['content'], 'regenerate replaced content, same slug', $mm8);

section('Existing blog data untouched');
$createdIds = array_column($m->rawQuery('SELECT blog_id FROM ep_ai_blog_jobs WHERE id > ? AND blog_id IS NOT NULL', [$jobBase]), 'blog_id');
$orig = (int) $m->rawQuery('SELECT COUNT(*) c FROM ep_blogs WHERE id <= ?', [$blogMax])[0]['c'];
ok($orig === $blogsBefore, 'all pre-existing blog rows still present');
$ids = implode(',', array_map('intval', $createdIds)) ?: '0';
foreach ($m->rawQuery("SELECT featured_image, blog_thumbnail FROM ep_blogs WHERE id IN ($ids)") as $r) {
    foreach (['featured_image', 'blog_thumbnail'] as $c) { if (str_contains((string) $r[$c], 'zzt-school')) { $files[] = dirname(__DIR__, 2) . '/' . $r[$c]; $files[] = dirname(__DIR__, 2) . '/' . $r[$c] . '.webp'; } }
}

section('Admin page access control');
$ch = curl_init('http://localhost/eduportal.pk/cms/ai-blog.php');
curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false]);
curl_exec($ch);
ok(in_array((int) curl_getinfo($ch, CURLINFO_HTTP_CODE), [301, 302, 303, 403], true), 'unauthenticated request redirected/denied');
curl_close($ch);

/* ---- cleanup ---- */
$m->rawQuery("DELETE FROM ep_blogs WHERE id > ? AND slug LIKE 'zzt-school-tech-%'", [$blogMax]);
foreach (['ep_ai_blog_provider_logs', 'ep_ai_blog_topic_history', 'ep_ai_blog_jobs'] as $t) { $m->rawQuery("DELETE FROM $t"); }
foreach (['ep_ai_blog_jobs', 'ep_ai_blog_topic_history', 'ep_ai_blog_provider_logs'] as $t) {
    $m->mysqli()->query("INSERT INTO $t SELECT * FROM zz_bak_$t");
    $m->mysqli()->query("DROP TABLE zz_bak_$t");
}
foreach ($files as $f) { if ($f !== '' && is_file($f) && str_contains($f, 'zzt-school')) { @unlink($f); } }
$m->rawQuery('DELETE FROM ep_ai_blog_settings');
foreach ($settingsBackup as $r) {
    $m->rawQuery('INSERT INTO ep_ai_blog_settings (setting_key, setting_value, is_secret) VALUES (?,?,?)', [$r['setting_key'], $r['setting_value'], $r['is_secret']]);
}
echo "\n" . ($fail === 0 ? "ALL PASSED" : "FAILED") . ": $pass passed, $fail failed\n";
if ($fail) { echo implode("\n", $failures) . "\n"; }
exit($fail ? 1 : 0);
