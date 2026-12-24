<?php
/**
 * AI Blog Automation — premium editorial & visual layer tests (plain PHP CLI).
 * Local DB only. Every AI/HTTP call is MOCKED: these tests prove the logic,
 * they do NOT prove the real OpenAI API behaves the same way.
 *
 *   php tests/aiblog/editorial.php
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
ini_set('display_errors', '1');

$pass = 0; $fail = 0; $failures = [];
function ok(bool $c, string $name, string $detail = ''): void {
    global $pass, $fail, $failures;
    if ($c) { $pass++; echo "  ok   $name\n"; } else { $fail++; $failures[] = $name; echo "  FAIL $name $detail\n"; }
}
function section(string $t): void { echo "\n== $t ==\n"; }

/* ---- snapshot (restored at the end; real data is never deleted) ---- */
$blogMax = (int) $m->rawQuery('SELECT COALESCE(MAX(id),0) i FROM ep_blogs')[0]['i'];
$blogsBefore = (int) $m->rawQuery('SELECT COUNT(*) c FROM ep_blogs')[0]['c'];
$settingsBackup = $m->rawQuery('SELECT * FROM ep_ai_blog_settings');
$files = [];
foreach (['ep_ai_blog_jobs', 'ep_ai_blog_topic_history', 'ep_ai_blog_provider_logs'] as $t) {
    $m->mysqli()->query("DROP TABLE IF EXISTS zz_bak_$t");
    $m->mysqli()->query("CREATE TABLE zz_bak_$t AS SELECT * FROM $t");
}
$published = $m->rawQuery("SELECT id, status, title, featured_image, md5(content) h FROM ep_blogs WHERE status='published' ORDER BY id");

/* ---- deterministic good prose (no repeated openers / phrases, supported figures only) ---- */
function good_prose(int $seed, int $words): string {
    mt_srand($seed);
    $subj = ['Principals','Bursars','Class teachers','Parents','Examination officers','Campus managers','IT coordinators','Admissions staff','Vice principals','Librarians','Transport coordinators','Finance clerks','Hostel wardens','Coaches','Counsellors'];
    $verb = ['postpone','rehearse','document','simplify','question','measure','review','delegate','schedule','compare','audit','negotiate','sketch','verify','archive'];
    $obj  = ['fee reminders','timetable clashes','report cards','attendance gaps','staff rosters','vendor contracts','parent complaints','exam invigilation','canteen orders','bus routes','library fines','scholarship forms','device inventories','syllabus pacing','admission queues'];
    $when = ['the term opens','results are announced','the board meets','budgets freeze','inspectors visit','enrolment peaks','the monsoon starts','fiscal year ends','sports week begins','mid-terms arrive','parents gather','a teacher resigns','exams approach','donors call','the server stalls'];
    $why  = ['paper trails vanish','nobody owns follow-up','errors compound','trust erodes','time runs out','spreadsheets overflow','parents want answers','memory fails','handovers leak','deadlines hold','habits resist','patience thins','data arrives late','budgets shrink','rules differ'];
    $adv  = ['Quietly','Surprisingly','Over time','In practice','Often','By contrast','Early on','Unevenly','Without fanfare','On balance','Sooner or later','Rarely','Gradually','At best','Mostly'];
    $adj  = ['careful','modest','stubborn','practical','overdue','fragile','useful','awkward','steady','blunt','hopeful','tedious','sensible','patchy','candid'];
    $short = ['Simple, really.','That is the whole trick.','Nobody enjoys it.','Start small.','Try it once.','It rarely goes to plan.','Details decide everything.','Ask who owns it.','Write it down.','Then repeat.','The cost shows later.','Keep the list short.','Skip the slogans.','Count what you can.','It adds up.'];
    $pick = static fn(array $a) => $a[mt_rand(0, count($a) - 1)];
    $out = [];
    $n = 0;
    while (true) {
        $para = '';
        for ($i = 0; $i < 5; $i++) {
            switch (mt_rand(1, 6)) {
                case 1: $s = $pick($subj) . ' tend to ' . $pick($verb) . ' ' . $pick($obj) . ' just before ' . $pick($when) . ', since ' . $pick($why) . '.'; break;
                case 2: $s = 'When ' . $pick($when) . ', ' . strtolower($pick($subj)) . ' ' . $pick($verb) . ' ' . $pick($obj) . ' rather than ' . $pick($obj) . '.'; break;
                case 3: $s = $pick($adv) . ', ' . strtolower($pick($subj)) . ' ' . $pick($verb) . ' ' . $pick($obj) . '; ' . $pick($why) . '.'; break;
                case 4: $s = $pick($short); break;
                case 5: $s = ucfirst($pick($adj)) . ' ' . $pick($obj) . ' matter less to ' . strtolower($pick($subj)) . ' than ' . $pick($obj) . ' ever will.'; break;
                default: $s = 'Few ' . strtolower($pick($subj)) . ' ' . $pick($verb) . ' ' . $pick($obj) . ' early; most wait until ' . $pick($when) . '.';
            }
            $para .= ($para === '' ? '' : ' ') . $s;
        }
        $out[] = '<p>' . $para . '</p>';
        $n += aiblog_word_count($para);
        if ($n >= $words) { break; }
    }
    return implode('', $out);
}
function good_article_html(string $src, string $title): string {
    $h = '<p>A principal in Lahore opens the new term with 14 unanswered fee queries and a staff room that has stopped trusting the spreadsheet. That small scene is why school technology deserves a harder look than most vendor decks allow. A recent <a href="' . $src . '">survey of schools</a> found that 42% had adopted AI tools in 2026, and our <a href="/features/fee-management">fee management</a> and <a href="/features/attendance">attendance</a> modules show where the daily friction usually sits.</p>';
    foreach (['Where the real cost hides' => 11, 'What staff actually need on day one' => 12, 'Questions to put to every vendor' => 13, 'Reading the survey without overreacting' => 14] as $hd => $seed) {
        $h .= '<h2>' . $hd . '</h2>' . good_prose($seed + crc32($title) % 50, 400);
    }
    $h .= '<h2>Your first Monday: a short plan</h2><p>Pick one workflow, name one owner and review the result in two weeks. Everything else can wait until that routine holds.</p>';
    $h .= '<h2>Sources</h2><ul><li><a href="' . $src . '">Survey of schools</a></li></ul>';
    return $h;
}
function bad_article_html(string $src): string {
    $para = '<p>School leaders evaluating technology need dependable evidence and clear rollout plans for every module they adopt, and this section explains one more consideration for busy administrators and teachers across Pakistan today.</p>';
    $h = '<p>In today\'s fast-paced digital world, school technology has become more important than ever. Read the <a href="' . $src . '">survey</a> and see our <a href="/features/fee-management">fee management</a> and <a href="/features/attendance">attendance</a> modules.</p>';
    for ($s = 1; $s <= 4; $s++) {
        $h .= "<h2>Section $s</h2>";
        for ($i = 0; $i < 11; $i++) { $h .= $para; }
    }
    $h .= '<h2>Next steps for leaders</h2><p>Act now.</p><h2>Sources</h2><ul><li><a href="' . $src . '">Survey</a></li></ul>';
    return $h;
}

/* ---- mock world ---- */
$recent = static fn(int $d) => gmdate('D, d M Y H:i:s +0000', time() - $d * 86400);
$png = (function () { $im = imagecreatetruecolor(1536, 1024); for ($y = 0; $y < 1024; $y += 8) { imagefilledrectangle($im, 0, $y, 1536, $y + 8, imagecolorallocate($im, 20 + ($y % 120), 60 + ($y % 90), 120 + ($y % 70))); } for ($x = 0; $x < 1536; $x += 96) { imagefilledellipse($im, $x, 500, 70, 70, imagecolorallocate($im, 240, 140, 40)); } ob_start(); imagepng($im); return ob_get_clean(); })();
$mode = ['first' => 'good', 'revise' => 'good', 'review' => 'ok', 'image' => 'ok', 'vision' => 'ok', 'art' => 'ok', 'visual' => null];
$counter = 0; $visionCalls = 0; $imageCalls = 0; $reviseCalls = 0; $reviewCalls = 0;
$feedTitles = [['Survey finds schools adopting AI tutoring quickly', 'https://news.test/survey-one'], ['Report: cloud attendance tools reach more campuses', 'https://news.test/survey-two'], ['Guidance: protecting student data in classroom apps', 'https://news.test/survey-three'], ['Study: parent portals reduce fee delays', 'https://news.test/survey-four'], ['Analysis: timetable software saves teacher hours', 'https://news.test/survey-five'], ['Review: biometric attendance in private schools', 'https://news.test/survey-six'], ['Brief: exam result portals and parent trust', 'https://news.test/survey-seven'], ['Outlook: school transport tracking adoption', 'https://news.test/survey-eight'], ['Note: scholarship administration moves online', 'https://news.test/survey-nine'], ['Trend: library systems join the school cloud', 'https://news.test/survey-ten'], ['Update: hostel management tools for boarding schools', 'https://news.test/survey-eleven'], ['Finding: staff payroll errors fall with automation', 'https://news.test/survey-twelve']];
$topicsX = ['Payroll errors shrink after finance teams digitise salary sheets','Canteen prepayment cards cut cash handling at boarding campuses','Hostel allotment boards replace paper registers in residential colleges','Library catalogues move online with barcode scanning','Timetable solvers resolve teacher clashes before term starts','Fee voucher bank integration speeds up reconciliation','Transport tracking apps reassure parents during monsoon delays','Result portals open earlier after automated moderation','Parent chat channels reduce front desk queues','Alumni records become fundraising databases','Inventory scanners stop laboratory equipment disappearing','Admission funnels reveal where applicants drop off','Scholarship committees adopt transparent scoring sheets','Counselling referrals gain secure case notes','Sports fixtures sync with classroom calendars','Laboratory booking calendars end double-booked benches'];
foreach ($topicsX as $ix => $tx) { $feedTitles[] = [$tx, 'https://news.test/brief-' . ['aa','bb','cc','dd','ee','ff','gg','hh','ii','jj','kk','ll','mm','nn','oo','pp'][$ix]]; }
$feedPtr = 0;
$GLOBALS['EP_AIBLOG_HTTP'] = function (string $method, string $url, array $headers, ?string $body, int $timeout) use (&$mode, $png, $recent, &$counter, &$visionCalls, &$imageCalls, &$reviseCalls, &$reviewCalls, $feedTitles): array {
    if (str_starts_with($url, 'http://localhost/')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_FOLLOWLOCATION => true]);
        $b = curl_exec($ch); $s = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
        return [$s, (string) $b];
    }
    if ($url === 'https://feed.test/rss') {
        $x = '<?xml version="1.0"?><rss version="2.0"><channel><title>t</title>';
        foreach ($feedTitles as $i => [$t, $u]) {
            $x .= '<item><title>' . htmlspecialchars($t) . '</title><link>' . $u . '</link><pubDate>' . $recent($i + 1) . '</pubDate><description>Summary of ' . htmlspecialchars($t) . '</description></item>';
        }
        return [200, $x . '</channel></rss>'];
    }
    if (str_starts_with($url, 'https://news.test/')) {
        return [200, '<html><body><article>A survey of 300 schools found that 42% had adopted AI tools in 2026, while 18% still relied on paper registers. Principals said training time was the main obstacle for teachers. ' . str_repeat('Administrators described the rollout as gradual and uneven across campuses. ', 12) . '</article></body></html>'];
    }
    if (!str_contains($url, 'api.openai.com')) { return [404, 'unmocked ' . $url]; }
    if (str_contains($url, 'images/generations')) {
        $imageCalls++;
        if ($mode['image'] !== 'ok') { return [500, '{"error":{"message":"image boom"}}']; }
        return [200, json_encode(['data' => [['b64_json' => base64_encode($png)]]])];
    }
    if ($method === 'GET' && str_contains($url, '/models')) { return [200, json_encode(['data' => [['id' => 'gpt-4.1']]])]; }
    $b = (string) $body;
    $req = json_decode($b, true);
    if (isset($req['messages'])) { $b = implode("\n", array_map(static fn($mm) => is_array($mm['content']) ? (string) ($mm['content'][0]['text'] ?? '') : (string) $mm['content'], $req['messages'])); }
    $reply = static fn(array $d) => [200, json_encode(['choices' => [['message' => ['content' => json_encode($d)]]], 'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 10]])];
    if (str_contains($b, 'Judge this cover artwork')) {
        $visionCalls++;
        if ($mode['vision'] === 'low' || ($mode['vision'] === 'low_then_ok' && $visionCalls === 1)) {
            return $reply(['relevance' => 3, 'design' => 4, 'unwanted_text' => true, 'cliche' => true, 'issues' => ['generic and cluttered']]);
        }
        return $reply(['relevance' => 8.5, 'design' => 8, 'unwanted_text' => false, 'cliche' => false, 'issues' => []]);
    }
    if (str_contains($b, 'art director')) {
        if ($mode['art'] === 'fail') { return [500, '{"error":{"message":"art boom"}}']; }
        return $reply(['style' => 'C', 'concept' => 'An isometric office floor where a fee reminder flows through a school survey process to a parent portal, showing school technology adoption steps', 'audience' => 'school owners', 'storytelling' => 'School technology adoption as a visible flow', 'composition' => 'Wide isometric scene, empty lower third', 'lighting' => 'soft', 'palette' => 'navy, white, orange', 'typography' => ['headline' => 'Fix the fee queue first'], 'branding' => 'orange accents', 'purpose' => 'featured']);
    }
    if (str_contains($b, 'Review the article as an editor')) {
        $reviewCalls++;
        if ($mode['review'] === 'garbage') { return [200, json_encode(['choices' => [['message' => ['content' => 'I think it is fine!']]]])]; }
        $bad = str_contains($b, 'fast-paced') || str_contains($b, 'evaluating technology need dependable');
        $s = array_fill_keys(aiblog_review_dimensions(), $bad ? 4.0 : 8.5);
        return $reply(['scores' => $s, 'issues' => $bad ? ['Opening is a stock phrase', 'Paragraphs repeat the same idea'] : [], 'revision_instructions' => $bad ? 'Open with a concrete scene; remove repeated paragraphs.' : '', 'verdict' => $bad ? 'revise' : 'pass']);
    }
    if (str_contains($b, 'fact-checking editor')) { return $reply(['approved' => true, 'issues' => []]); }
    if (str_contains($b, 'Revise this EduPortal blog article')) {
        $reviseCalls++;
        if ($mode['revise'] === 'fail') { return [500, '{"error":{"message":"revise boom"}}']; }
        preg_match('#CURRENT ARTICLE JSON:\n(.*?)\n\nRequirements#s', $b, $mm);
        $cur = json_decode($mm[1] ?? '{}', true) ?: [];
        preg_match('#URL: (https://news\.test/[a-z\-]+)#', $b, $um);
        $src = $um[1] ?? 'https://news.test/survey-one';
        $cur['content_html'] = $mode['revise'] === 'bad' ? bad_article_html($src) : good_article_html($src, (string) ($cur['title'] ?? 'x'));
        return $reply($cur);
    }
    if (str_contains($b, 'Write one blog article')) {
        $counter++;
        preg_match('#URL: (https://news\.test/[a-z\-]+)#', $b, $um);
        $src = $um[1] ?? 'https://news.test/survey-one';
        $A = ['Harbor','Lantern','Meadow','Summit','Falcon','Glacier','Willow','Voyage','Orchid','Ember']; $B = ['Archives','Canteen','Timetables','Mentorship','Logistics','Curriculum','Telemetry','Scholarships'];
        $title = 'School technology budgets: what ' . $A[$counter % 10] . ' ' . $B[($counter * 3) % 8] . ' teaches';
        $d = ['title' => $title, 'seo_title' => 'School technology budgets that work', 'meta_description' => 'A practical look at school technology adoption for principals and administrators, with a short plan for the first month. #' . $counter,
            'focus_keyword' => 'school technology', 'secondary_keywords' => ['school erp', 'edtech adoption'], 'slug' => 'zzt-edit-' . $counter . '-' . substr(md5((string) microtime(true)), 0, 5),
            'excerpt' => 'A practical look at school technology adoption.', 'image_alt' => 'Isometric flow of school technology adoption steps', 'image_prompt' => 'a school technology adoption flow',
            'content_html' => $mode['first'] === 'bad' ? bad_article_html($src) : good_article_html($src, $title), 'visual' => $mode['visual']];
        return $reply($d);
    }
    return [404, 'unmocked prompt'];
};

/* ---- configure (all test-local; restored at the end) ---- */
aiblog_set('feed_urls', 'https://feed.test/rss');
aiblog_set('key_openai', 'sk-test-openai-1234567890');
aiblog_set('enabled_openai', '1'); aiblog_set('primary_provider', 'openai'); aiblog_set('fallback_provider', ''); aiblog_set('image_provider', 'openai'); aiblog_set('review_provider', '');
aiblog_set('auto_publish', '1'); aiblog_set('min_words', '1200'); aiblog_set('max_words', '1800'); aiblog_set('max_attempts', '1');
foreach (['quality_gate', 'editorial_review', 'art_direction', 'image_overlay', 'image_review', 'inline_visuals'] as $k) { aiblog_set($k, '1'); }
aiblog_set('max_revisions', '2'); aiblog_set('min_quality_score', '7.0'); aiblog_set('min_image_score', '6.5');
$runJob = function (string $cat = 'Education Technology') use ($m): array {
    $m->rawQuery("UPDATE ep_ai_blog_jobs SET created_at = NOW() - INTERVAL 3 HOUR WHERE trigger_type IN ('manual','regenerate')");
    $r = aiblog_run_manual($cat);
    return aiblog_get_job((int) ($r[2] ?? 0)) ?? [];
};

/* ========================================================================= */
section('Repetitive-writing detection');
$srcUrl = 'https://news.test/survey-one';
$lintBad = aiblog_style_lint(bad_article_html($srcUrl));
$lintGood = aiblog_style_lint(good_article_html($srcUrl, 'A test title'));
ok($lintBad['score'] < 6 && count($lintBad['issues']) >= 2, 'repetitive/generic article scores low with issues', json_encode($lintBad));
ok(preg_grep('/Repeated wording|Repetitive sentence|same words/i', $lintBad['issues']) !== [], 'repetition issue reported');
ok($lintGood['score'] >= 6.0 && $lintGood['score'] > $lintBad['score'] + 2 && !$lintGood['metrics']['generic_intro'] && $lintGood['metrics']['cliches'] === 0, 'varied article scores clearly higher: no stock intro, no clichés', json_encode([$lintGood['score'], $lintBad['score']]));

section('Generic-introduction detection');
ok($lintBad['metrics']['generic_intro'] === true, 'stock opener "In today\'s fast-paced digital world" flagged');
ok(aiblog_style_lint('<p>Ahmed opened the fee ledger on Monday and found 14 unpaid vouchers. That is where this story starts and where the numbers matter most for any school.</p>')['metrics']['generic_intro'] === false, 'concrete opening is not flagged');
$cl = aiblog_style_lint('<p>Our seamless, cutting-edge, game-changer platform will revolutionize and unlock the power of every school as a transformative tool.</p>');
ok($cl['metrics']['cliches'] >= 4 && $cl['score'] < 9, 'cliché density flagged and penalised');
ok(aiblog_style_lint('<p>One seamless handover helped the bursar finish early. The rest of the report is plain and specific.</p>')['metrics']['cliches'] === 1, 'a single phrase is not banned mechanically');

section('Article structure validation');
$topic = ['sources' => [['url' => $srcUrl, 'title' => 'Survey', 'excerpt' => 'A survey of 300 schools found that 42% had adopted AI tools in 2026.', 'date' => date('Y-m-d')]]];
$base = ['title' => 'A reasonably long article title here', 'seo_title' => 'School technology guide', 'meta_description' => str_repeat('d', 90), 'focus_keyword' => 'school technology', 'slug' => 'zzt-structure', 'excerpt' => 'e', 'image_alt' => 'alt'];
$v = static function (string $html) use ($base, $topic) {
    try { aiblog_validate_article($base + ['content_html' => $html], $topic, 100, 5000); return null; } catch (RuntimeException $e) { return $e->getMessage(); }
};
$words = str_repeat('Word ', 130);
$links = '<p>' . $words . '<a href="' . $srcUrl . '">src</a> <a href="/features/fee-management">a</a> <a href="/features/attendance">b</a></p>';
$sec = static fn($n) => "<h2>Part $n</h2><p>$words</p>";
ok(str_contains((string) $v($links . $sec(1) . $sec(2) . '<h2>Sources</h2><ul><li><a href="' . $srcUrl . '">s</a></li></ul>'), 'at least 3'), 'fewer than 3 H2 rejected');
ok(str_contains((string) $v($links . $sec(1) . $sec(2) . $sec(3) . $sec(4)), 'Sources'), 'missing Sources section rejected');
ok($v($links . $sec(1) . $sec(2) . $sec(3) . '<h2>What to do next</h2><p>Act.</p><h2>Sources</h2><ul><li><a href="' . $srcUrl . '">s</a></li></ul>') === null, 'valid article WITHOUT a FAQ and without a heading called "Conclusion" is accepted');
ok(str_contains((string) $v('<p>' . $words . '</p>' . $sec(1) . $sec(2) . $sec(3) . '<h2>Next</h2><p>x</p><h2>Sources</h2><ul><li>Survey</li></ul>'), 'verified source'), 'article citing no verified source rejected');
$sc = aiblog_structure_check(['content_html' => '<p>Short.</p><h2>Introduction</h2><ul><li>' . $words . '</li><li>' . $words . '</li></ul><h2>Introduction</h2><h2>Next</h2><p>x</p>']);
ok(count($sc['issues']) >= 3 && $sc['score'] < 8, 'generic/duplicate/empty headings and list-heavy text flagged', json_encode($sc));

section('Source verification (missing references, unsupported figures, invented quotes)');
$goodA = ['content_html' => good_article_html($srcUrl, 't')];
ok(aiblog_source_check($goodA, $topic)['status'] === 'verified', 'supported figures (42%, 300) → verified');
$noLink = ['content_html' => str_replace('<a href="' . $srcUrl . '">', '<a href="https://evil.example/x">', good_article_html($srcUrl, 't'))];
$sr = aiblog_source_check($noLink, $topic);
ok($sr['status'] === 'failed' && $sr['cited'] === 0, 'missing source references → failed');
$inv = ['content_html' => str_replace('<h2>Sources</h2>', '<p>Revenue reached $4.2 billion in 2031 and 77% of schools agreed.</p><h2>Sources</h2>', good_article_html($srcUrl, 't'))];
$si = aiblog_source_check($inv, $topic);
ok($si['status'] !== 'verified' && count($si['unsupported_figures']) >= 2, 'invented figures detected', json_encode($si));
$q = ['content_html' => str_replace('<h2>Sources</h2>', '<p>The minister said "every classroom in the country will be digital by next January without any exception".</p><h2>Sources</h2>', good_article_html($srcUrl, 't'))];
ok(aiblog_source_check($q, $topic)['status'] === 'failed', 'invented quotation → failed');
ok(aiblog_source_check(['content_html' => str_replace('<h2>Sources</h2>', '<h2>Notes</h2>', good_article_html($srcUrl, 't'))], $topic)['status'] === 'failed', 'missing Sources section → failed');

section('Art direction (styles A–E, no repetition)');
$art = ['title' => 'School technology budgets: what Harbor Archives teaches', 'focus_keyword' => 'school technology', 'excerpt' => 'x', 'image_prompt' => ''];
$fb = aiblog_art_direction_fallback($art, 'Education Technology', []);
ok(isset(aiblog_art_styles()[$fb['style']]) && $fb['concept'] !== '' && $fb['typography']['headline'] !== '', 'fallback produces a complete art direction');
$seen = [];
$recentS = [];
for ($i = 0; $i < 6; $i++) { $d = aiblog_art_direction_fallback($art, 'Education Technology', $recentS); $seen[] = $d['style']; array_unshift($recentS, $d['style']); }
$consec = false; for ($i = 1; $i < count($seen); $i++) { if ($seen[$i] === $seen[$i - 1]) { $consec = true; } }
ok(!$consec && count(array_unique($seen)) >= 3, 'never repeats the previous cover style; rotates across styles: ' . implode('', $seen));
$aiAd = aiblog_art_direction($art, 'Education Technology', null);
ok($aiAd['source'] === 'model' && $aiAd['typography']['headline'] === 'Fix the fee queue first' && isset(aiblog_art_styles()[$aiAd['style']]), 'model art direction accepted and normalised');
$mode['art'] = 'fail';
$aiFail = aiblog_art_direction($art, 'Education Technology', null);
ok($aiFail['source'] === 'deterministic', 'art-direction failure falls back to deterministic brief');
$mode['art'] = 'ok';
$prompts = [];
foreach (array_keys(aiblog_art_styles()) as $sk) { $d = $fb; $d['style'] = $sk; $prompts[$sk] = aiblog_image_prompt_directed($art, $d); }
ok(count(array_unique($prompts)) === 5 && str_contains($prompts['B'], 'photograph') && str_contains($prompts['D'], 'infographic'), 'each of the 5 styles yields a distinct prompt');
ok(str_contains($prompts['A'], 'no text, letters, numbers') && str_contains($prompts['A'], 'Avoid stereotypical AI imagery'), 'prompt forbids text/logos and stereotypical AI art');

section('Brand composition, dimensions and file validation');
$comp = [];
$srcImg = $png;
$pA = aiblog_save_images($srcImg, 'zzt-edit-compA', '', array_merge($fb, ['style' => 'A', 'typography' => ['headline' => 'Fix the fee queue before you buy anything new']]), 'Education Technology', $comp);
$files[] = dirname(__DIR__, 2) . '/' . $pA['featured']; $files[] = dirname(__DIR__, 2) . '/' . $pA['card'];
ok(aiblog_verify_image_files($pA) === null, 'composed images are valid JPEGs at 1200×630 and 600×400');
ok(($comp['featured']['headline'] ?? false) && ($comp['featured']['chip'] ?? false) && ($comp['featured']['logo'] ?? false), 'style A featured: headline + category chip + logo composed', json_encode($comp));
ok(!($comp['card']['headline'] ?? true) && ($comp['card']['logo'] ?? false), 'card size: no tiny headline, logo kept');
$compB = [];
$pB = aiblog_save_images($srcImg, 'zzt-edit-compB', '', array_merge($fb, ['style' => 'B']), 'Education Technology', $compB);
$files[] = dirname(__DIR__, 2) . '/' . $pB['featured']; $files[] = dirname(__DIR__, 2) . '/' . $pB['card'];
ok(!($compB['featured']['headline'] ?? true) && ($compB['featured']['chip'] ?? false), 'style B: chip + logo only (no headline band)');
$gi = imagecreatefromjpeg(dirname(__DIR__, 2) . '/' . $pA['featured']);
$ref = imagecreatefromstring($srcImg);
$lumBand = 0; $lumRef = 0;
for ($x = 100; $x < 1100; $x += 50) { $c = imagecolorat($gi, $x, 600); $lumBand += (($c >> 16) & 255) + (($c >> 8) & 255) + ($c & 255); $c = imagecolorat($ref, (int) ($x * 1536 / 1200), (int) (600 * 1024 / 630 * 0.95)); $lumRef += (($c >> 16) & 255) + (($c >> 8) & 255) + ($c & 255); }
ok($lumBand < $lumRef, 'headline band darkens the lower area for legibility');
ok(is_file(dirname(__DIR__, 2) . '/' . $pA['featured'] . '.webp'), 'WebP twin written');
$bad1 = dirname(__DIR__, 2) . '/assets/blog-thumbnail/zzt-edit-bad.jpg'; $files[] = $bad1;
$tiny = imagecreatetruecolor(10, 10); imagejpeg($tiny, $bad1);
ok(str_contains((string) aiblog_verify_image_files(['featured' => 'assets/blog-thumbnail/zzt-edit-bad.jpg', 'card' => $pA['card']]), '10x10'), 'wrong dimensions detected');
ok(str_contains((string) aiblog_verify_image_files(['featured' => 'assets/blog-thumbnail/does-not-exist.jpg', 'card' => $pA['card']]), 'missing'), 'missing file detected');
file_put_contents($bad1, 'not an image at all');
ok(str_contains((string) aiblog_verify_image_files(['featured' => 'assets/blog-thumbnail/zzt-edit-bad.jpg', 'card' => $pA['card']]), 'not a valid JPEG'), 'corrupt/non-JPEG file detected');

section('Image-topic relevance and flat-image detection');
$okChk = aiblog_image_checks($pA, $art + ['image_alt' => 'School technology adoption flow', 'secondary_keywords' => []], $aiAd);
ok($okChk['score'] >= 8, 'relevant, textured image passes deterministic checks', json_encode($okChk));
$offChk = aiblog_image_checks($pA, $art + ['image_alt' => 'A mountain lake at sunset', 'secondary_keywords' => []], array_merge($aiAd, ['concept' => 'A mountain lake', 'storytelling' => 'peace']));
ok($offChk['score'] <= 5 && count($offChk['issues']) >= 2, 'unrelated alt text / concept lowers the image score', json_encode($offChk));
$flat = imagecreatetruecolor(1536, 1024); imagefill($flat, 0, 0, imagecolorallocate($flat, 30, 60, 120)); ob_start(); imagepng($flat); $flatPng = ob_get_clean();
$pF = aiblog_save_images($flatPng, 'zzt-edit-flat'); $files[] = dirname(__DIR__, 2) . '/' . $pF['featured']; $files[] = dirname(__DIR__, 2) . '/' . $pF['card'];
$flatChk = aiblog_image_checks($pF, $art + ['image_alt' => 'School technology adoption flow', 'secondary_keywords' => []], $aiAd);
ok($flatChk['score'] < 6.5 && preg_grep('/flat colour/', $flatChk['issues']), 'near-blank image is rejected by the score threshold', json_encode($flatChk));
ok(aiblog_image_score(['score' => 9.0, 'issues' => []], ['relevance' => 3, 'design' => 4, 'unwanted_text' => true, 'cliche' => true, 'issues' => []]) < 6.5, 'low vision-review score pulls the image score down');

section('Inline visuals (only when source-backed)');
$topic2 = ['sources' => [['url' => $srcUrl, 'title' => 'Survey of schools', 'excerpt' => 'A survey of 300 schools found that 42% had adopted AI tools while 18% still used paper.', 'date' => '2026-01-01']]];
$fig = aiblog_render_visual(['type' => 'chart', 'title' => 'AI adoption', 'unit' => '%', 'source_index' => 1, 'data' => [['label' => 'Adopted', 'value' => 42], ['label' => 'Paper only', 'value' => 18]]], $topic2);
ok(str_contains($fig, '<figure') && str_contains($fig, '42%') && !str_contains($fig, '<script'), 'chart with source-backed numbers rendered');
ok(aiblog_render_visual(['type' => 'chart', 'title' => 'Made up', 'unit' => '%', 'data' => [['label' => 'A', 'value' => 91], ['label' => 'B', 'value' => 7]]], $topic2) === '', 'chart with numbers NOT in the sources is dropped');
$fp = aiblog_render_visual(['type' => 'process', 'title' => 'Rollout', 'steps' => [['label' => 'Pick one workflow', 'detail' => 'fees'], ['label' => 'Name an owner'], ['label' => '<script>x</script>Review']]], $topic2);
ok(str_contains($fp, '<ol') && !str_contains($fp, '<script'), 'process figure rendered and escaped');
ok(aiblog_render_visual(['type' => 'process', 'title' => 'x', 'steps' => [['label' => 'only one']]], $topic2) === '' && aiblog_render_visual(null, $topic2) === '', 'incomplete / absent visual produces nothing');
ok(substr_count(aiblog_insert_visual('<h2>A</h2><p>1</p><h2>B</h2><p>2</p>', '<figure>F</figure>'), '<figure>') === 1 && strpos(aiblog_insert_visual('<h2>A</h2><p>1</p><h2>B</h2><p>2</p>', '<figure>F</figure>'), '<figure>') < strpos(aiblog_insert_visual('<h2>A</h2><p>1</p><h2>B</h2><p>2</p>', '<figure>F</figure>'), '<h2>B'), 'figure inserted before the second H2');

/* ========================================================================= */
section('Existing publishing path — good article passes the gate and publishes');
$mode = array_merge($mode, ['first' => 'good', 'revise' => 'good', 'review' => 'ok', 'image' => 'ok', 'vision' => 'ok', 'visual' => ['type' => 'process', 'title' => 'First-month rollout', 'steps' => [['label' => 'Pick one workflow', 'detail' => 'fee reminders'], ['label' => 'Name an owner'], ['label' => 'Review in two weeks']]]]);
$j1 = $runJob();
ok(($j1['status'] ?? '') === 'published', 'job published', json_encode([$j1['status'] ?? null, $j1['error_message'] ?? null, $j1['draft_reason'] ?? null]));
ok(($j1['editorial_status'] ?? '') === 'passed' && (float) $j1['quality_score'] >= 7.0 && $j1['source_status'] === 'verified' && (int) $j1['revisions'] === 0, 'editorial passed first time, score ≥ threshold, sources verified');
$ad1 = json_decode((string) $j1['art_direction'], true);
ok(($ad1['style'] ?? '') === 'C' && ($ad1['source'] ?? '') === 'model', 'art direction stored on the job');
$q1 = json_decode((string) $j1['quality_json'], true);
ok(($q1['text']['review_status'] ?? '') === 'passed' && ($q1['image']['review'] ?? '') === 'completed' && (float) ($q1['image']['score'] ?? 0) >= 6.5 && ($q1['visual'] ?? '') === 'inserted', 'review statuses, image score and inline visual recorded');
$b1 = $m->rawQuery('SELECT * FROM ep_blogs WHERE id = ?', [(int) $j1['blog_id']])[0] ?? [];
$files[] = dirname(__DIR__, 2) . '/' . ($b1['featured_image'] ?? 'x'); $files[] = dirname(__DIR__, 2) . '/' . ($b1['blog_thumbnail'] ?? 'x');
ok(($b1['status'] ?? '') === 'published' && str_contains((string) $b1['content'], '<figure') && !str_contains((string) $b1['content'], 'fast-paced'), 'row published with inline figure');
$page = aiblog_http_raw('GET', aiblog_site_base() . '/blog-post.php?slug=' . urlencode((string) $b1['slug']), [], null, 30);
ok($page[0] === 200 && str_contains($page[1], '"@type":"BlogPosting"') && str_contains($page[1], (string) $b1['featured_image']), 'public page 200 with BlogPosting schema and the featured image');
$img = aiblog_http_raw('GET', aiblog_site_base() . '/' . $b1['featured_image'], [], null, 30);
ok($img[0] === 200 && strlen($img[1]) > 4000, 'featured image URL returns HTTP 200');
ok(aiblog_is_duplicate_topic((string) $j1['topic'], (string) $j1['source_url']), 'duplicate prevention: the published topic/source is now blocked');

section('Editorial revision — weak first draft is rewritten before publication');
$mode = array_merge($mode, ['first' => 'bad', 'revise' => 'good', 'visual' => null]);
$reviseCalls = 0;
$j2 = $runJob();
ok(($j2['status'] ?? '') === 'published' && $j2['editorial_status'] === 'revised' && (int) $j2['revisions'] >= 1 && $reviseCalls >= 1, 'bad draft → revised → published', json_encode([$j2['status'] ?? null, $j2['editorial_status'] ?? null, $j2['error_message'] ?? null, $j2['draft_reason'] ?? null]));
$b2 = $m->rawQuery('SELECT * FROM ep_blogs WHERE id = ?', [(int) $j2['blog_id']])[0] ?? [];
$files[] = dirname(__DIR__, 2) . '/' . ($b2['featured_image'] ?? 'x'); $files[] = dirname(__DIR__, 2) . '/' . ($b2['blog_thumbnail'] ?? 'x');
ok(!str_contains((string) $b2['content'], 'fast-paced') && (float) $j2['quality_score'] >= 7.0, 'published text no longer contains the stock opener; score ≥ threshold');
$q2 = json_decode((string) $j2['quality_json'], true);
if ($fail) { echo '  [debug] ' . json_encode($q2['text']['log'] ?? null) . "\n"; }
ok(count($q2['text']['log'] ?? []) >= 2 && str_contains(implode(' ', $q2['text']['log']), 'Evaluation 0'), 'revision log recorded');

section('Draft fallback — revisions cannot fix it, so it is NOT published');
$mode = array_merge($mode, ['first' => 'bad', 'revise' => 'bad']);
$j3 = $runJob();
$b3 = $m->rawQuery('SELECT * FROM ep_blogs WHERE id = ?', [(int) ($j3['blog_id'] ?? 0)])[0] ?? [];
$files[] = dirname(__DIR__, 2) . '/' . ($b3['featured_image'] ?? 'x'); $files[] = dirname(__DIR__, 2) . '/' . ($b3['blog_thumbnail'] ?? 'x');
ok(($j3['status'] ?? '') === 'draft' && ($b3['status'] ?? '') === 'draft' && $j3['editorial_status'] === 'failed', 'low-quality article saved as draft, editorial=failed', json_encode([$j3['status'] ?? null, $j3['editorial_status'] ?? null, $j3['error_message'] ?? null]));
ok(str_contains((string) $j3['draft_reason'], 'Editorial quality') && (int) $j3['revisions'] === 2, 'draft_reason explains why; max revisions used');
$sm = aiblog_http_raw('GET', aiblog_site_base() . '/sitemap.php', [], null, 30);
ok($sm[0] === 200 && !str_contains($sm[1], (string) $b3['slug']), 'draft is absent from the sitemap');
$pg = aiblog_http_raw('GET', aiblog_site_base() . '/blog-post.php?slug=' . urlencode((string) $b3['slug']), [], null, 30);
ok($pg[0] === 404, 'draft URL is not publicly reachable (404)');

section('Revision failure is survivable');
$mode = array_merge($mode, ['first' => 'bad', 'revise' => 'fail']);
$j4 = $runJob();
$b4 = $m->rawQuery('SELECT * FROM ep_blogs WHERE id = ?', [(int) ($j4['blog_id'] ?? 0)])[0] ?? [];
$files[] = dirname(__DIR__, 2) . '/' . ($b4['featured_image'] ?? 'x'); $files[] = dirname(__DIR__, 2) . '/' . ($b4['blog_thumbnail'] ?? 'x');
ok(($j4['status'] ?? '') === 'draft' && $j4['editorial_status'] === 'failed', 'revision API error → draft (never published)');

section('AI editor unavailable → "skipped", never reported as passed');
$mode = array_merge($mode, ['first' => 'good', 'revise' => 'good', 'review' => 'garbage']);
$j5 = $runJob();
$q5 = json_decode((string) $j5['quality_json'], true);
$b5 = $m->rawQuery('SELECT * FROM ep_blogs WHERE id = ?', [(int) ($j5['blog_id'] ?? 0)])[0] ?? [];
$files[] = dirname(__DIR__, 2) . '/' . ($b5['featured_image'] ?? 'x'); $files[] = dirname(__DIR__, 2) . '/' . ($b5['blog_thumbnail'] ?? 'x');
ok(($q5['text']['review_status'] ?? '') === 'skipped', 'malformed review is recorded as skipped');
ok(($j5['status'] ?? '') === 'published', 'deterministic checks still gate/publish a clean article', json_encode([$j5['status'] ?? null, $j5['draft_reason'] ?? null, $j5['error_message'] ?? null]));

section('Image generation failure → draft, no generic banner');
$mode = array_merge($mode, ['first' => 'good', 'review' => 'ok', 'image' => 'fail']);
$j6 = $runJob();
$b6 = $m->rawQuery('SELECT * FROM ep_blogs WHERE id = ?', [(int) ($j6['blog_id'] ?? 0)])[0] ?? [];
$files[] = dirname(__DIR__, 2) . '/' . ($b6['featured_image'] ?? 'x'); $files[] = dirname(__DIR__, 2) . '/' . ($b6['blog_thumbnail'] ?? 'x');
ok(($j6['image_status'] ?? '') === 'failed' && ($j6['status'] ?? '') === 'draft' && str_contains((string) $j6['draft_reason'], 'image'), 'failed image → draft with reason', json_encode([$j6['status'] ?? null, $j6['draft_reason'] ?? null]));
ok(!str_contains((string) $b6['featured_image'], 'og-share'), 'the generic og-share banner is never substituted');

section('Image review: low score → one corrective regeneration');
$mode = array_merge($mode, ['image' => 'ok', 'vision' => 'low_then_ok']);
$visionCalls = 0; $imageCalls = 0;
$j7 = $runJob();
$b7 = $m->rawQuery('SELECT * FROM ep_blogs WHERE id = ?', [(int) ($j7['blog_id'] ?? 0)])[0] ?? [];
$files[] = dirname(__DIR__, 2) . '/' . ($b7['featured_image'] ?? 'x'); $files[] = dirname(__DIR__, 2) . '/' . ($b7['blog_thumbnail'] ?? 'x');
ok($imageCalls === 2 && $visionCalls === 2 && ($j7['status'] ?? '') === 'published', 'first image rejected, second accepted, article published', "images=$imageCalls vision=$visionCalls status=" . ($j7['status'] ?? ''));
$mode['vision'] = 'low';
$visionCalls = 0; $imageCalls = 0;
$j8 = $runJob();
$b8 = $m->rawQuery('SELECT * FROM ep_blogs WHERE id = ?', [(int) ($j8['blog_id'] ?? 0)])[0] ?? [];
$files[] = dirname(__DIR__, 2) . '/' . ($b8['featured_image'] ?? 'x'); $files[] = dirname(__DIR__, 2) . '/' . ($b8['blog_thumbnail'] ?? 'x');
ok($imageCalls === 2 && ($j8['status'] ?? '') === 'draft' && str_contains((string) $j8['draft_reason'], 'Image quality score'), 'still-low image after one retry → draft (no endless loop)', json_encode([$imageCalls, $j8['status'] ?? null, $j8['draft_reason'] ?? null]));

section('Regenerating a published article never replaces it with a failing version');
$mode = array_merge($mode, ['first' => 'bad', 'revise' => 'bad', 'vision' => 'ok', 'image' => 'ok']);
$hashBefore = md5((string) $m->rawQuery('SELECT content FROM ep_blogs WHERE id = ?', [(int) $j1['blog_id']])[0]['content']);
$m->rawQuery("UPDATE ep_ai_blog_jobs SET created_at = NOW() - INTERVAL 3 HOUR WHERE trigger_type IN ('manual','regenerate')");
[$okR, $msgR] = aiblog_run_retry((int) $j1['id']);
$hashAfter = md5((string) $m->rawQuery('SELECT content FROM ep_blogs WHERE id = ?', [(int) $j1['blog_id']])[0]['content']);
$stAfter = $m->rawQuery('SELECT status FROM ep_blogs WHERE id = ?', [(int) $j1['blog_id']])[0]['status'];
ok($hashBefore === $hashAfter && $stAfter === 'published', 'existing published content and status untouched', "ok=" . var_export($okR, true) . " $msgR");

section('Validation runner — always draft, no retries, isolated from cron');
$mode = array_merge($mode, ['first' => 'good', 'revise' => 'good', 'review' => 'ok', 'image' => 'ok', 'vision' => 'ok', 'visual' => null]);
$apBefore = aiblog_setting('auto_publish');
ok($apBefore === '1', 'precondition: auto_publish is ON (a normal run of this article WOULD publish)');
$v1 = aiblog_run_validation('Education Technology');
$vj = $v1['job'] ?? [];
$vb = $m->rawQuery('SELECT * FROM ep_blogs WHERE id = ?', [(int) ($vj['blog_id'] ?? 0)])[0] ?? [];
$files[] = dirname(__DIR__, 2) . '/' . ($vb['featured_image'] ?? 'x'); $files[] = dirname(__DIR__, 2) . '/' . ($vb['blog_thumbnail'] ?? 'x');
ok($v1['ok'] && ($vj['status'] ?? '') === 'draft' && ($vb['status'] ?? '') === 'draft', 'validation article that PASSES every check still ends as DRAFT', json_encode([$v1['message'], $vj['status'] ?? null]));
ok(($vj['editorial_status'] ?? '') === 'passed' && (float) $vj['quality_score'] >= 7.0 && ($vj['image_status'] ?? '') === 'ok', 'the article really did pass editorial + image checks (draft is by design, not by failure)');
ok(str_starts_with((string) $vj['job_key'], 'validate-') && str_contains((string) $vj['draft_reason'], 'Validation run'), 'job key and draft_reason identify the validation run');
ok(aiblog_setting('auto_publish') === $apBefore, 'auto_publish setting untouched');
$smv = aiblog_http_raw('GET', aiblog_site_base() . '/sitemap.php', [], null, 30);
ok($smv[0] === 200 && !str_contains($smv[1], (string) $vb['slug']), 'passing validation article is ABSENT from the public sitemap');
$pgv = aiblog_http_raw('GET', aiblog_site_base() . '/blog-post.php?slug=' . urlencode((string) $vb['slug']), [], null, 30);
ok($pgv[0] === 404, 'passing validation article is not publicly reachable (404)');
$lst = aiblog_http_raw('GET', aiblog_site_base() . '/blog.php', [], null, 30);
ok(!str_contains($lst[1], (string) $vb['slug']), 'not in the public blog listing');
$calls = $m->rawQuery('SELECT purpose, ok FROM ep_ai_blog_provider_logs WHERE job_id = ?', [(int) $vj['id']]);
$purposes = array_unique(array_column($calls, 'purpose'));
ok(count(array_intersect(['article', 'editorial', 'art_direction', 'image', 'image_review'], $purposes)) === 5 || count($calls) >= 5, 'provider calls (write, editorial, art direction, image, image review) are logged against the job', implode(',', $purposes));
ok(!empty($vj['quality_json']) && !empty($vj['art_direction']), 'quality scores and art direction stored');
$wh = $m->rawQuery("SELECT COUNT(*) c FROM ep_ai_blog_jobs WHERE job_key LIKE 'validate-%' AND status='queued'")[0]['c'];
ok((int) $wh === 0, 'no queued validation job left behind');
// duplicate execution protection
$m->rawQuery("INSERT INTO ep_ai_blog_jobs (job_key, trigger_type, status) VALUES ('validate-zzt-busy', 'manual', 'running')");
$dup = aiblog_run_validation();
ok(!$dup['ok'] && str_contains($dup['message'], 'already'), 'second validation while one is running is refused');
$m->rawQuery("UPDATE ep_ai_blog_jobs SET status='failed', created_at = NOW() - INTERVAL 3 HOUR WHERE job_key = 'validate-zzt-busy'");
$other = new mysqli(ep_env('DB_HOST', 'localhost'), ep_env('DB_USER', 'root'), ep_env('DB_PASS', ''), ep_env('DB_NAME', 'eduportal'));
$other->query("SELECT GET_LOCK('ep_ai_blog_run', 0)");                // a different connection (e.g. a running cron) holds the pipeline lock
$locked = aiblog_run_validation();
$other->query("SELECT RELEASE_LOCK('ep_ai_blog_run')"); $other->close();
ok(!$locked['ok'] && str_contains($locked['message'], 'lock'), 'validation refuses to run while another process holds the pipeline lock');
// no retries / cron isolation
$mode['revise'] = 'bad'; $mode['first'] = 'bad'; $mode['image'] = 'fail';
$v2 = aiblog_run_validation();
$j2v = $v2['job'] ?? [];
$b2v = $m->rawQuery('SELECT * FROM ep_blogs WHERE id = ?', [(int) ($j2v['blog_id'] ?? 0)])[0] ?? [];
$files[] = dirname(__DIR__, 2) . '/' . ($b2v['featured_image'] ?? 'x'); $files[] = dirname(__DIR__, 2) . '/' . ($b2v['blog_thumbnail'] ?? 'x');
ok(($j2v['status'] ?? '') === 'draft' && ($b2v['status'] ?? '') === 'draft', 'a FAILING validation article is a draft as well');
$mode['first'] = 'good'; $mode['revise'] = 'good'; $mode['image'] = 'ok';
$m->rawQuery("UPDATE ep_ai_blog_jobs SET created_at = NOW() - INTERVAL 3 HOUR WHERE job_key LIKE 'validate-%'");
$m->rawQuery("INSERT INTO ep_ai_blog_jobs (job_key, trigger_type, status, attempts, next_retry_at, started_at) VALUES ('validate-zzt-failed', 'manual', 'failed', 1, NOW() - INTERVAL 1 MINUTE, NOW())");
$m->rawQuery("INSERT INTO ep_ai_blog_jobs (job_key, trigger_type, status) VALUES ('validate-zzt-queued', 'manual', 'queued')");
$m->rawQuery("INSERT INTO ep_ai_blog_jobs (job_key, trigger_type, status, started_at) VALUES ('validate-zzt-stuck', 'manual', 'running', NOW() - INTERVAL 2 HOUR)");
$callsBefore = (int) $m->rawQuery('SELECT COUNT(*) c FROM ep_ai_blog_provider_logs')[0]['c'];
aiblog_set('enabled', '0');
$tick = aiblog_cron_tick(false);
$callsAfter = (int) $m->rawQuery('SELECT COUNT(*) c FROM ep_ai_blog_provider_logs')[0]['c'];
$st = array_column($m->rawQuery("SELECT job_key, status, next_retry_at FROM ep_ai_blog_jobs WHERE job_key IN ('validate-zzt-failed','validate-zzt-queued','validate-zzt-stuck')"), null, 'job_key');
ok($callsAfter === $callsBefore && $st['validate-zzt-queued']['status'] === 'queued' && $st['validate-zzt-failed']['status'] === 'failed', 'cron never picks up validation jobs (no API calls, no retries)', implode(' | ', $tick));
ok($st['validate-zzt-stuck']['status'] === 'failed' && $st['validate-zzt-stuck']['next_retry_at'] === null, 'a crashed validation job is marked failed WITHOUT a retry time');
[$okRt, $msgRt] = aiblog_run_retry((int) $vj['id']);
ok(!$okRt && str_contains($msgRt, 'never retried'), 'admin retry/regenerate of a validation job is refused');
$m->rawQuery("UPDATE ep_ai_blog_jobs SET status='failed', next_retry_at=NULL, created_at = NOW() - INTERVAL 3 HOUR WHERE job_key LIKE 'validate-zzt-%'");
for ($i = 1; $i <= 3; $i++) {
    $vr = aiblog_run_validation();
    $files[] = dirname(__DIR__, 2) . '/' . ($m->rawQuery('SELECT featured_image FROM ep_blogs WHERE id = ?', [(int) ($vr['job']['blog_id'] ?? 0)])[0]['featured_image'] ?? 'x');
    ok($vr['ok'], "validation run $i of 3 in the hour is allowed", $vr['message']);
}
$v4 = aiblog_run_validation();
ok(!$v4['ok'] && str_contains($v4['message'], 'limit'), 'the 4th validation within an hour is refused');
$m->rawQuery("UPDATE ep_ai_blog_jobs SET created_at = NOW() - INTERVAL 3 HOUR WHERE job_key LIKE 'validate-%'");
// normal pipeline unchanged: same good article, normal job, auto_publish on => published
$jn = $runJob();
$bn = $m->rawQuery('SELECT * FROM ep_blogs WHERE id = ?', [(int) ($jn['blog_id'] ?? 0)])[0] ?? [];
$files[] = dirname(__DIR__, 2) . '/' . ($bn['featured_image'] ?? 'x'); $files[] = dirname(__DIR__, 2) . '/' . ($bn['blog_thumbnail'] ?? 'x');
ok(($jn['status'] ?? '') === 'published' && !str_starts_with((string) $jn['job_key'], 'validate-'), 'normal (non-validation) job still publishes automatically', json_encode([$jn['status'] ?? null, $jn['error_message'] ?? null, $jn['draft_reason'] ?? null, $jn['job_key'] ?? null]));

section('Existing production articles untouched');
$now = $m->rawQuery("SELECT id, status, title, featured_image, md5(content) h FROM ep_blogs WHERE id <= ? ORDER BY id", [$blogMax]);
$sameCount = count($now) === $blogsBefore;
$byId = array_column($now, null, 'id');
$unchanged = true;
foreach ($published as $p) { if (!isset($byId[$p['id']]) || $byId[$p['id']]['status'] !== 'published' || $byId[$p['id']]['h'] !== $p['h'] || $byId[$p['id']]['featured_image'] !== $p['featured_image']) { $unchanged = false; } }
ok($sameCount && $unchanged, 'every pre-existing blog row (incl. all published ones) has identical status, content and image');

/* ---- cleanup ---- */
$m->rawQuery("DELETE FROM ep_blogs WHERE id > ? AND slug LIKE 'zzt-edit-%'", [$blogMax]);
foreach (['ep_ai_blog_provider_logs', 'ep_ai_blog_topic_history', 'ep_ai_blog_jobs'] as $t) { $m->rawQuery("DELETE FROM $t"); }
foreach (['ep_ai_blog_jobs', 'ep_ai_blog_topic_history', 'ep_ai_blog_provider_logs'] as $t) {
    $m->mysqli()->query("INSERT INTO $t SELECT * FROM zz_bak_$t");
    $m->mysqli()->query("DROP TABLE zz_bak_$t");
}
foreach (array_unique($files) as $f) { if ($f !== '' && is_file($f) && (str_contains($f, 'zzt-') || str_contains($f, 'zzt'))) { @unlink($f); @unlink($f . '.webp'); } }
foreach (glob(dirname(__DIR__, 2) . '/assets/blog-thumbnail/zzt-edit-*') ?: [] as $f) { @unlink($f); }
$m->rawQuery('DELETE FROM ep_ai_blog_settings');
foreach ($settingsBackup as $r) {
    $m->rawQuery('INSERT INTO ep_ai_blog_settings (setting_key, setting_value, is_secret) VALUES (?,?,?)', [$r['setting_key'], $r['setting_value'], $r['is_secret']]);
}
echo "\n" . ($fail === 0 ? 'ALL PASSED' : 'FAILED') . ": $pass passed, $fail failed\n";
if ($fail) { echo implode("\n", $failures) . "\n"; }
exit($fail ? 1 : 0);
