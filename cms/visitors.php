<?php
/**
 * Visitor & website analytics.
 *
 * Data source: ep_visitor_hits (one row per visitor, per page, per day — see
 * api/track-visit.php) plus the leads, applications, messages, content and API
 * tables for the conversion and "website health" panels. Every query goes
 * through an_rows() so a missing optional table (for example the API tables on
 * an older database) hides its panel instead of breaking the page.
 */
require_once __DIR__ . '/includes/layout.php';
global $m;

/* ───────────────────────────── helpers ───────────────────────────── */

function an_rows(string $sql, array $params = []): array
{
    global $m;
    try {
        return $m->rawQuery($sql, $params) ?: [];
    } catch (Throwable $e) {
        error_log('[EduPortal] analytics query failed: ' . $e->getMessage());
        return [];
    }
}

function an_val(string $sql, array $params = [], $default = 0)
{
    $rows = an_rows($sql, $params);
    if (!$rows) {
        return $default;
    }
    $first = reset($rows[0]);
    return $first === null ? $default : $first;
}

function an_delta($cur, $prev): ?float
{
    return $prev > 0 ? round((($cur - $prev) / $prev) * 100, 1) : null;
}

function an_delta_html($cur, $prev, bool $upIsGood = true): string
{
    $d = an_delta($cur, $prev);
    if ($d === null) {
        return $cur > 0 ? '<span class="an-delta an-flat">new</span>' : '<span class="an-delta an-flat">—</span>';
    }
    if ($d == 0.0) {
        return '<span class="an-delta an-flat">0%</span>';
    }
    $good = ($d > 0) === $upIsGood;
    return '<span class="an-delta ' . ($good ? 'an-up' : 'an-down') . '"><i class="bi bi-arrow-' . ($d > 0 ? 'up' : 'down') . '-short"></i>' . abs($d) . '%</span>';
}

function an_fmt($n): string
{
    return number_format((float) $n);
}

/** Page key -> section used for the "content sections" chart. */
function an_category(string $key): string
{
    if ($key === 'home' || $key === 'landing') { return 'Home'; }
    if ($key === 'pricing') { return 'Pricing'; }
    if ($key === 'blog-list' || strpos($key, 'blog:') === 0) { return 'Blog'; }
    if ($key === 'case-studies-list' || strpos($key, 'case-study:') === 0) { return 'Case studies'; }
    if ($key === 'careers') { return 'Careers'; }
    if ($key === 'contact' || $key === 'customer-support') { return 'Contact & support'; }
    if ($key === 'docs-index' || strpos($key, 'docs:') === 0) { return 'Documentation'; }
    if (in_array($key, ['about', 'team', 'reviews', 'faqs', 'videos-list', 'compare-index'], true)) { return 'Company & trust'; }
    return 'Product features';
}

function an_ua_device(string $ua): string
{
    $u = strtolower($ua);
    if (preg_match('/ipad|tablet|kindle|playbook|silk/', $u)) { return 'Tablet'; }
    if (strpos($u, 'android') !== false && strpos($u, 'mobile') === false) { return 'Tablet'; }
    if (preg_match('/mobi|android|iphone|ipod/', $u)) { return 'Mobile'; }
    return 'Desktop';
}

function an_ua_os(string $ua): string
{
    if (preg_match('/iphone|ipad|ipod/i', $ua)) { return 'iOS'; }
    if (stripos($ua, 'android') !== false) { return 'Android'; }
    if (stripos($ua, 'windows') !== false) { return 'Windows'; }
    if (stripos($ua, 'cros') !== false) { return 'ChromeOS'; }
    if (stripos($ua, 'mac os x') !== false || stripos($ua, 'macintosh') !== false) { return 'macOS'; }
    if (stripos($ua, 'linux') !== false) { return 'Linux'; }
    return 'Other';
}

function an_ua_browser(string $ua): string
{
    if (strpos($ua, 'Edg') !== false) { return 'Edge'; }
    if (strpos($ua, 'OPR/') !== false || stripos($ua, 'opera') !== false) { return 'Opera'; }
    if (stripos($ua, 'SamsungBrowser') !== false) { return 'Samsung Internet'; }
    if (stripos($ua, 'firefox') !== false || stripos($ua, 'fxios') !== false) { return 'Firefox'; }
    if (stripos($ua, 'chrome') !== false || stripos($ua, 'crios') !== false) { return 'Chrome'; }
    if (stripos($ua, 'safari') !== false) { return 'Safari'; }
    return 'Other';
}

function an_page_title(string $key, array $titles): string
{
    if (isset($titles[$key])) {
        return $titles[$key];
    }
    $label = $key;
    if (($p = strpos($key, ':')) !== false) {
        $label = substr($key, $p + 1);
    }
    return ucwords(str_replace(['-', '_'], ' ', $label));
}

function an_kpi(string $label, string $value, string $deltaHtml, string $icon, string $tone, string $sub = ''): void
{
    echo '<div class="col-6 col-md-4 col-xl-3"><div class="an-kpi an-' . ep_h($tone) . '">';
    echo '<div class="an-kpi-top"><span class="an-kpi-label">' . ep_h($label) . '</span><span class="an-kpi-icon"><i class="bi bi-' . ep_h($icon) . '"></i></span></div>';
    echo '<div class="an-kpi-value">' . $value . '</div>';
    echo '<div class="an-kpi-foot">' . $deltaHtml . ($sub !== '' ? '<span class="an-kpi-sub">' . ep_h($sub) . '</span>' : '') . '</div>';
    echo '</div></div>';
}

/* ───────────────────────────── filters ───────────────────────────── */

cms_require_permission('visitors.view');

$allowedRanges = [1 => 'Today', 7 => '7 days', 14 => '14 days', 30 => '30 days', 90 => '90 days', 180 => '6 months', 365 => '12 months'];
$days = isset($_GET['days']) ? (int) $_GET['days'] : 30;
if (!isset($allowedRanges[$days])) {
    $days = 30;
}
$incBots = !empty($_GET['bots']);

$end       = date('Y-m-d');
$start     = date('Y-m-d', strtotime('-' . ($days - 1) . ' days'));
$prevEnd   = date('Y-m-d', strtotime($start . ' -1 day'));
$prevStart = date('Y-m-d', strtotime($prevEnd . ' -' . ($days - 1) . ' days'));
$tsStart   = $start . ' 00:00:00';
$tsEnd     = $end . ' 23:59:59';
$ptsStart  = $prevStart . ' 00:00:00';
$ptsEnd    = $prevEnd . ' 23:59:59';

// Approximate bot filter. The distinct user-agents seen in the two compared
// periods (a few hundred at most) are classified once in PHP, then excluded by
// exact match. Per-row REGEXP/LIKE over every hit was far slower on MariaDB.
$botPattern = '~bot|crawl|spider|slurp|headless|lighthouse|pagespeed|gtmetrix|curl/|wget|python-requests|scrapy|httpclient|go-http|java/|uptime|monitor|facebookexternalhit|bingpreview|preview~i';
$botUas = $botUasAll = [];
if (true) {
    foreach (an_rows("SELECT DISTINCT user_agent FROM ep_visitor_hits WHERE visit_date >= ? AND user_agent IS NOT NULL AND user_agent <> ''", [$prevStart]) as $r) {
        if (preg_match($botPattern, (string) $r['user_agent'])) {
            $botUas[] = (string) $r['user_agent'];
        }
    }
    $botUasAll = $botUas;
    $botUas = array_slice($botUas, 0, 400); // SQL list stays a sane size
}
// Hex literals: exact byte match, nothing to escape.
$botIn = $botUas ? '0x' . implode(',0x', array_map('bin2hex', $botUas)) : '';
$botWhere = ($incBots || !$botUas) ? '' : ' AND (user_agent IS NULL OR user_agent NOT IN (' . $botIn . '))';
$W = 'visit_date BETWEEN ? AND ?' . $botWhere;

function an_url(array $override = []): string
{
    global $days, $incBots;
    $q = array_merge(['days' => $days, 'bots' => $incBots ? 1 : 0], $override);
    if (empty($q['bots'])) { unset($q['bots']); }
    return 'visitors.php?' . http_build_query($q);
}

/* ───────────────────────────── traffic data ───────────────────────────── */

// One pass per period at visitor level (one row per visitor), classified in PHP:
// totals, returning / single-page visitors, devices, OS, browsers and bots all
// come from it, instead of one slow COUNT(DISTINCT) query for each.
function an_visitors(string $from, string $to, array $botSet, bool $incBots): array
{
    $t = ['uv' => 0, 'views' => 0, 'returning' => 0, 'single' => 0, 'bots' => 0, 'dev' => [], 'os' => [], 'br' => []];
    foreach (an_rows("SELECT MIN(user_agent) ua, COUNT(*) v, COUNT(DISTINCT visit_date) d FROM ep_visitor_hits WHERE visit_date BETWEEN ? AND ? GROUP BY visitor_hash", [$from, $to]) as $r) {
        $ua = (string) $r['ua'];
        if (isset($botSet[$ua])) {
            $t['bots']++;
            if (!$incBots) { continue; }
        }
        $t['uv']++;
        $t['views'] += (int) $r['v'];
        if ((int) $r['d'] > 1) { $t['returning']++; }
        if ((int) $r['v'] === 1) { $t['single']++; }
        $dv = an_ua_device($ua); $o = an_ua_os($ua); $bw = an_ua_browser($ua);
        $t['dev'][$dv] = ($t['dev'][$dv] ?? 0) + 1;
        $t['os'][$o]   = ($t['os'][$o] ?? 0) + 1;
        $t['br'][$bw]  = ($t['br'][$bw] ?? 0) + 1;
    }
    return $t;
}
$botSet = array_flip($botUasAll);
$cur  = an_visitors($start, $end, $botSet, $incBots);
$prev = an_visitors($prevStart, $prevEnd, $botSet, $incBots);
$uv = $cur['uv'];       $views = $cur['views'];
$puv = $prev['uv'];     $pviews = $prev['views'];
$ppv = $uv > 0 ? round($views / $uv, 2) : 0;
$pppv = $puv > 0 ? round($pviews / $puv, 2) : 0;
$botVisitors = $incBots ? 0 : $cur['bots'];
$returning = $cur['returning'];
$single = $cur['single'];
$pReturning = $prev['returning'];
$returnRate = $uv > 0 ? round($returning / $uv * 100, 1) : 0;
$pReturnRate = $puv > 0 ? round($pReturning / $puv * 100, 1) : 0;
$singleRate = $uv > 0 ? round($single / $uv * 100, 1) : 0;

$activeNow = (int) an_val("SELECT COUNT(DISTINCT visitor_hash) FROM ep_visitor_hits WHERE created_at >= (NOW() - INTERVAL 30 MINUTE)" . $botWhere);

// Daily series, with zero-filled gaps, and the previous period aligned by day.
$dailyMap = [];
foreach (an_rows("SELECT visit_date d, COUNT(DISTINCT visitor_hash) uv, COUNT(*) views FROM ep_visitor_hits WHERE $W GROUP BY visit_date", [$start, $end]) as $r) {
    $dailyMap[$r['d']] = [(int) $r['uv'], (int) $r['views']];
}
$prevMap = [];
foreach (an_rows("SELECT visit_date d, COUNT(DISTINCT visitor_hash) uv FROM ep_visitor_hits WHERE $W GROUP BY visit_date", [$prevStart, $prevEnd]) as $r) {
    $prevMap[$r['d']] = (int) $r['uv'];
}
$dLabels = $dUv = $dViews = $dPrev = [];
$wd = array_fill(1, 7, [0, 0]); // DAYOFWEEK 1=Sun: [sum visitors, day count]
$peakDay = ['d' => '', 'uv' => 0];
for ($i = 0; $i < $days; $i++) {
    $d = date('Y-m-d', strtotime($start . ' +' . $i . ' days'));
    $pd = date('Y-m-d', strtotime($prevStart . ' +' . $i . ' days'));
    $v = $dailyMap[$d][0] ?? 0;
    $dLabels[] = date('M j', strtotime($d));
    $dUv[] = $v;
    $dViews[] = $dailyMap[$d][1] ?? 0;
    $dPrev[] = $prevMap[$pd] ?? 0;
    $w = (int) date('w', strtotime($d)) + 1;
    $wd[$w][0] += $v;
    $wd[$w][1]++;
    if ($v > $peakDay['uv']) { $peakDay = ['d' => $d, 'uv' => $v]; }
}
$wdNames = [1 => 'Sun', 2 => 'Mon', 3 => 'Tue', 4 => 'Wed', 5 => 'Thu', 6 => 'Fri', 7 => 'Sat'];
$wdLabels = $wdData = [];
foreach ([2, 3, 4, 5, 6, 7, 1] as $k) {
    $wdLabels[] = $wdNames[$k];
    $wdData[] = $wd[$k][1] > 0 ? round($wd[$k][0] / $wd[$k][1], 1) : 0;
}
$avgDaily = $days > 0 ? round($uv > 0 ? array_sum($dUv) / $days : 0, 1) : 0;

$hours = array_fill(0, 24, 0);
foreach (an_rows("SELECT HOUR(created_at) h, COUNT(*) c FROM ep_visitor_hits WHERE $W GROUP BY HOUR(created_at)", [$start, $end]) as $r) {
    $hours[(int) $r['h']] = (int) $r['c'];
}
$peakHour = array_search(max($hours), $hours, true);
$hourLabels = [];
for ($h = 0; $h < 24; $h++) { $hourLabels[] = sprintf('%02d:00', $h); }

// Pages
$titles = [];
foreach (an_rows("SELECT slug, title FROM ep_blogs") as $r) { $titles['blog:' . $r['slug']] = $r['title']; }
foreach (an_rows("SELECT slug, name FROM ep_case_studies") as $r) { $titles['case-study:' . $r['slug']] = $r['name']; }
foreach (an_rows("SELECT slug, title FROM ep_docs") as $r) { $titles['docs:' . $r['slug']] = $r['title']; }

$pages = an_rows("SELECT page_key, COUNT(DISTINCT visitor_hash) uv, COUNT(*) views FROM ep_visitor_hits WHERE $W GROUP BY page_key ORDER BY views DESC, uv DESC LIMIT 500", [$start, $end]);
$prevPages = [];
foreach (an_rows("SELECT page_key, COUNT(*) views FROM ep_visitor_hits WHERE $W GROUP BY page_key", [$prevStart, $prevEnd]) as $r) {
    $prevPages[$r['page_key']] = (int) $r['views'];
}
$catViews = [];
$pageUv = [];
foreach ($pages as $p) {
    $c = an_category((string) $p['page_key']);
    $catViews[$c] = ($catViews[$c] ?? 0) + (int) $p['views'];
    $pageUv[$p['page_key']] = (int) $p['uv'];
}
arsort($catViews);
$topBlogs = $topCases = [];
foreach ($pages as $p) {
    $k = (string) $p['page_key'];
    if (strpos($k, 'blog:') === 0 && count($topBlogs) < 5) { $topBlogs[] = $p; }
    if (strpos($k, 'case-study:') === 0 && count($topCases) < 5) { $topCases[] = $p; }
}

// Blog performance: every published post, ranked by views (posts with no
// traffic in the range sit at the bottom instead of disappearing).
$pageByKey = [];
foreach ($pages as $p) { $pageByKey[(string) $p['page_key']] = $p; }
$blogRank = [];
foreach (an_rows("SELECT slug, title, category FROM ep_blogs WHERE status = 'published'") as $r) {
    $k = 'blog:' . $r['slug'];
    $blogRank[] = [
        'title' => (string) $r['title'],
        'cat'   => (string) ($r['category'] ?? ''),
        'views' => (int) ($pageByKey[$k]['views'] ?? 0),
        'uv'    => (int) ($pageByKey[$k]['uv'] ?? 0),
        'prev'  => (int) ($prevPages[$k] ?? 0),
    ];
}
usort($blogRank, function ($a, $b) { return [$b['views'], $b['uv'], $a['title']] <=> [$a['views'], $a['uv'], $b['title']]; });
$blogTotalViews = array_sum(array_column($blogRank, 'views'));
$blogWithTraffic = count(array_filter($blogRank, function ($b) { return $b['views'] > 0; }));
$blogIndexViews = (int) ($pageByKey['blog-list']['views'] ?? 0);
$blogMax = $blogRank ? max(1, $blogRank[0]['views']) : 1;

// Audience (from the visitor-level pass above)
$dev = $cur['dev']; $os = $cur['os']; $br = $cur['br'];
arsort($dev); arsort($os); arsort($br);

/* ───────────────────────────── conversions ───────────────────────────── */

$leadsCur  = (int) an_val("SELECT COUNT(*) FROM ep_demo_leads WHERE archived_at IS NULL AND created_at BETWEEN ? AND ?", [$tsStart, $tsEnd]);
$leadsPrev = (int) an_val("SELECT COUNT(*) FROM ep_demo_leads WHERE archived_at IS NULL AND created_at BETWEEN ? AND ?", [$ptsStart, $ptsEnd]);
$leadsAll  = (int) an_val("SELECT COUNT(*) FROM ep_demo_leads WHERE archived_at IS NULL");
$convRate  = $uv > 0 ? round($leadsCur / $uv * 100, 2) : 0;
$pConvRate = $puv > 0 ? round($leadsPrev / $puv * 100, 2) : 0;

$leadStatus = [];
foreach (an_rows("SELECT status, COUNT(*) c FROM ep_demo_leads WHERE archived_at IS NULL AND created_at BETWEEN ? AND ? GROUP BY status", [$tsStart, $tsEnd]) as $r) {
    $leadStatus[(string) $r['status']] = (int) $r['c'];
}
$leadSources = an_rows("SELECT COALESCE(NULLIF(source_page, ''), '/') src, COUNT(*) c FROM ep_demo_leads WHERE archived_at IS NULL AND created_at BETWEEN ? AND ? GROUP BY src ORDER BY c DESC LIMIT 6", [$tsStart, $tsEnd]);

$appsCur  = (int) an_val("SELECT COUNT(*) FROM ep_job_applications WHERE applied_at BETWEEN ? AND ?", [$tsStart, $tsEnd]);
$appsPrev = (int) an_val("SELECT COUNT(*) FROM ep_job_applications WHERE applied_at BETWEEN ? AND ?", [$ptsStart, $ptsEnd]);
$appStatus = [];
foreach (an_rows("SELECT status, COUNT(*) c FROM ep_job_applications WHERE applied_at BETWEEN ? AND ? GROUP BY status", [$tsStart, $tsEnd]) as $r) {
    $appStatus[(string) $r['status']] = (int) $r['c'];
}
$topJobs = an_rows("SELECT COALESCE(NULLIF(job_title_snapshot, ''), 'General CV') job, COUNT(*) c FROM ep_job_applications WHERE applied_at BETWEEN ? AND ? GROUP BY job ORDER BY c DESC LIMIT 5", [$tsStart, $tsEnd]);
$msgCur  = (int) an_val("SELECT COUNT(*) FROM ep_contact_messages WHERE created_at BETWEEN ? AND ?", [$tsStart, $tsEnd]);
$msgPrev = (int) an_val("SELECT COUNT(*) FROM ep_contact_messages WHERE created_at BETWEEN ? AND ?", [$ptsStart, $ptsEnd]);

$ldMap = $apMap = [];
foreach (an_rows("SELECT DATE(created_at) d, COUNT(*) c FROM ep_demo_leads WHERE archived_at IS NULL AND created_at BETWEEN ? AND ? GROUP BY DATE(created_at)", [$tsStart, $tsEnd]) as $r) { $ldMap[$r['d']] = (int) $r['c']; }
foreach (an_rows("SELECT DATE(applied_at) d, COUNT(*) c FROM ep_job_applications WHERE applied_at BETWEEN ? AND ? GROUP BY DATE(applied_at)", [$tsStart, $tsEnd]) as $r) { $apMap[$r['d']] = (int) $r['c']; }
$dLeads = $dApps = [];
for ($i = 0; $i < $days; $i++) {
    $d = date('Y-m-d', strtotime($start . ' +' . $i . ' days'));
    $dLeads[] = $ldMap[$d] ?? 0;
    $dApps[]  = $apMap[$d] ?? 0;
}

$funnel = [
    ['Visitors', $uv],
    ['Viewed pricing', (int) ($pageUv['pricing'] ?? 0)],
    ['Requested a demo', $leadsCur],
    ['Qualified or closed', (int) (($leadStatus['qualified'] ?? 0) + ($leadStatus['closed'] ?? 0))],
];

/* ───────────────────────────── website snapshot ───────────────────────────── */

$live = "status IN ('published','Published','Active','active')";
$inv = [
    ['Blog posts',         (int) an_val("SELECT COUNT(*) FROM ep_blogs WHERE status = 'published'"), (int) an_val("SELECT COUNT(*) FROM ep_blogs WHERE status <> 'published'"), 'journal-text', 'blogs.php'],
    ['Case studies',       (int) an_val("SELECT COUNT(*) FROM ep_case_studies WHERE $live"), (int) an_val("SELECT COUNT(*) FROM ep_case_studies WHERE NOT ($live)"), 'building', 'case-studies.php'],
    ['Video testimonials', (int) an_val("SELECT COUNT(*) FROM ep_video_testimonials WHERE $live"), (int) an_val("SELECT COUNT(*) FROM ep_video_testimonials WHERE NOT ($live)"), 'camera-video', 'videos.php'],
    ['Feature pages',      (int) an_val("SELECT COUNT(*) FROM ep_features WHERE $live"), (int) an_val("SELECT COUNT(*) FROM ep_features WHERE NOT ($live)"), 'list-check', 'features-page.php'],
    ['Documentation',      (int) an_val("SELECT COUNT(*) FROM ep_docs WHERE $live"), (int) an_val("SELECT COUNT(*) FROM ep_docs WHERE NOT ($live)"), 'book', 'docs.php'],
    ['FAQs',               (int) an_val("SELECT COUNT(*) FROM ep_faqs WHERE $live"), (int) an_val("SELECT COUNT(*) FROM ep_faqs WHERE NOT ($live)"), 'question-circle', 'faqs.php'],
    ['Open jobs',          (int) an_val("SELECT COUNT(*) FROM ep_jobs WHERE $live"), (int) an_val("SELECT COUNT(*) FROM ep_jobs WHERE NOT ($live)"), 'briefcase', 'careers.php'],
    ['Team members',       (int) an_val("SELECT COUNT(*) FROM ep_team_members WHERE is_active = 1"), (int) an_val("SELECT COUNT(*) FROM ep_team_members WHERE is_active = 0"), 'people-fill', 'team-members.php'],
];
$revRow = an_rows("SELECT COUNT(*) c, AVG(rating) a FROM ep_google_reviews WHERE is_hidden = 0")[0] ?? ['c' => 0, 'a' => 0];
$mediaRow = an_rows("SELECT COUNT(*) c, COALESCE(SUM(file_size), 0) s FROM ep_media")[0] ?? ['c' => 0, 's' => 0];
$mediaMb = round(((float) $mediaRow['s']) / 1048576, 1);

$apiKeys = (int) an_val("SELECT COUNT(*) FROM ep_api_keys WHERE status = 'active'", [], -1);
$apiReq  = (int) an_val("SELECT COUNT(*) FROM ep_api_logs WHERE created_at BETWEEN ? AND ?", [$tsStart, $tsEnd], -1);
$apiErr  = (int) an_val("SELECT COUNT(*) FROM ep_api_logs WHERE status_code >= 400 AND created_at BETWEEN ? AND ?", [$tsStart, $tsEnd], 0);
$whRows = an_rows("SELECT status, COUNT(*) c FROM ep_webhook_deliveries WHERE created_at BETWEEN ? AND ? GROUP BY status", [$tsStart, $tsEnd]);
$wh = [];
foreach ($whRows as $r) { $wh[(string) $r['status']] = (int) $r['c']; }
$whTotal = array_sum($wh);
$whOk = $whTotal > 0 ? round(($wh['success'] ?? 0) / $whTotal * 100, 1) : null;

/* ───────────────────────────── CSV export ───────────────────────────── */

if (($_GET['export'] ?? '') === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="visitor-stats-' . $start . '_to_' . $end . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['Daily traffic', $start . ' to ' . $end]);
    fputcsv($out, ['Date', 'Unique visitors', 'Page views', 'Leads', 'Applications']);
    for ($i = 0; $i < $days; $i++) {
        $d = date('Y-m-d', strtotime($start . ' +' . $i . ' days'));
        fputcsv($out, [$d, $dUv[$i], $dViews[$i], $dLeads[$i], $dApps[$i]]);
    }
    fputcsv($out, []);
    fputcsv($out, ['Pages']);
    fputcsv($out, ['Page', 'Section', 'Unique visitors', 'Page views', 'Previous period views']);
    foreach ($pages as $p) {
        $k = (string) $p['page_key'];
        fputcsv($out, [an_page_title($k, $titles) . ' (' . $k . ')', an_category($k), (int) $p['uv'], (int) $p['views'], $prevPages[$k] ?? 0]);
    }
    fclose($out);
    exit;
}

/* ───────────────────────────── page ───────────────────────────── */

cms_page_start('Visitor Stats', 'visitors', 'visitors.view', true, 'Traffic, audience, conversions & website health');
$rangeLabel = $allowedRanges[$days];
$hasData = $views > 0;
?>
<style>
  .an-toolbar { background:#fff; border-radius:16px; padding:.9rem 1.1rem; box-shadow:0 1px 3px rgba(15,23,42,.06); display:flex; flex-wrap:wrap; gap:.75rem 1rem; align-items:center; justify-content:space-between; }
  .an-seg { display:inline-flex; background:#f1f5f9; border-radius:10px; padding:3px; flex-wrap:wrap; gap:2px; }
  .an-seg a { padding:.32rem .75rem; border-radius:8px; font-size:.8rem; font-weight:600; color:#475569; text-decoration:none; white-space:nowrap; }
  .an-seg a:hover { color:#0f172a; }
  .an-seg a.on { background:#fff; color:#1d4ed8; box-shadow:0 1px 3px rgba(15,23,42,.12); }
  .an-nav { position:sticky; top:62px; z-index:20; display:flex; gap:.4rem; flex-wrap:wrap; padding:.6rem 0; background:linear-gradient(#f0f4f8 70%, rgba(240,244,248,0)); }
  .an-nav a { font-size:.78rem; font-weight:600; color:#475569; background:#fff; border:1px solid #e2e8f0; border-radius:999px; padding:.25rem .8rem; text-decoration:none; }
  .an-nav a:hover { color:#1d4ed8; border-color:#93c5fd; }
  .an-section { scroll-margin-top:120px; }
  .an-h { font-size:.72rem; font-weight:700; letter-spacing:.09em; text-transform:uppercase; color:#64748b; margin:1.6rem 0 .75rem; display:flex; align-items:center; gap:.5rem; }
  .an-h::after { content:""; flex:1; height:1px; background:#e2e8f0; }
  .an-card { background:#fff; border-radius:16px; box-shadow:0 1px 3px rgba(15,23,42,.06); padding:1.1rem 1.25rem; height:100%; }
  .an-card h6 { font-size:.95rem; font-weight:700; color:#0f172a; margin:0; }
  .an-card .an-sub { font-size:.78rem; color:#64748b; margin:0 0 .75rem; }
  .an-kpi { background:#fff; border-radius:16px; box-shadow:0 1px 3px rgba(15,23,42,.06); padding:1rem 1.1rem; position:relative; overflow:hidden; height:100%; }
  .an-kpi::after { content:""; position:absolute; left:0; right:0; bottom:0; height:3px; background:var(--tone, #2563eb); }
  .an-kpi-top { display:flex; justify-content:space-between; align-items:center; }
  .an-kpi-label { font-size:.7rem; font-weight:700; letter-spacing:.06em; text-transform:uppercase; color:#64748b; }
  .an-kpi-icon { width:30px; height:30px; border-radius:9px; display:inline-flex; align-items:center; justify-content:center; background:var(--tone-bg, #dbeafe); color:var(--tone, #2563eb); font-size:.95rem; }
  .an-kpi-value { font-size:1.65rem; font-weight:700; color:#0f172a; letter-spacing:-.02em; margin:.35rem 0 .1rem; line-height:1.15; }
  .an-kpi-foot { display:flex; align-items:center; gap:.5rem; font-size:.75rem; min-height:1.1rem; }
  .an-kpi-sub { color:#94a3b8; }
  .an-blue { --tone:#2563eb; --tone-bg:#dbeafe; } .an-teal { --tone:#0d9488; --tone-bg:#ccfbf1; }
  .an-violet { --tone:#7c3aed; --tone-bg:#ede9fe; } .an-amber { --tone:#d97706; --tone-bg:#fef3c7; }
  .an-rose { --tone:#e11d48; --tone-bg:#ffe4e6; } .an-green { --tone:#16a34a; --tone-bg:#dcfce7; }
  .an-slate { --tone:#475569; --tone-bg:#e2e8f0; } .an-sky { --tone:#0284c7; --tone-bg:#e0f2fe; }
  .an-delta { display:inline-flex; align-items:center; font-weight:700; border-radius:6px; padding:0 .35rem; }
  .an-up { color:#15803d; background:#dcfce7; } .an-down { color:#b91c1c; background:#fee2e2; } .an-flat { color:#64748b; background:#f1f5f9; }
  .row > * { min-width:0; } .an-card, .an-chart, .an-chart-sm { min-width:0; } .an-chart canvas, .an-chart-sm canvas { max-width:100%; }
  .an-chart { position:relative; height:290px; } .an-chart-sm { position:relative; height:230px; }
  .an-live { display:inline-flex; align-items:center; gap:.4rem; font-size:.78rem; font-weight:600; color:#15803d; background:#dcfce7; border-radius:999px; padding:.25rem .7rem; }
  .an-live i { width:8px; height:8px; border-radius:50%; background:#16a34a; box-shadow:0 0 0 0 rgba(22,163,74,.6); animation:anPulse 1.8s infinite; }
  @keyframes anPulse { 70% { box-shadow:0 0 0 7px rgba(22,163,74,0); } 100% { box-shadow:0 0 0 0 rgba(22,163,74,0); } }
  .an-table { width:100%; font-size:.85rem; } .an-table th { font-size:.68rem; text-transform:uppercase; letter-spacing:.06em; color:#64748b; font-weight:700; padding:.45rem .5rem; border-bottom:1px solid #e2e8f0; white-space:nowrap; }
  .an-table td { padding:.55rem .5rem; border-bottom:1px solid #f1f5f9; vertical-align:middle; }
  .an-table tr:last-child td { border-bottom:0; }
  .an-page { font-weight:600; color:#0f172a; line-height:1.25; } .an-key { font-size:.7rem; color:#94a3b8; }
  .an-chip { display:inline-block; font-size:.66rem; font-weight:700; border-radius:999px; padding:.05rem .5rem; background:#eff6ff; color:#1d4ed8; margin-left:.35rem; vertical-align:middle; }
  .an-bar { height:6px; background:#f1f5f9; border-radius:99px; overflow:hidden; min-width:70px; } .an-bar > i { display:block; height:100%; background:linear-gradient(90deg,#2563eb,#60a5fa); border-radius:99px; }
  .an-funnel { display:flex; flex-direction:column; gap:.55rem; }
  .an-fstep { position:relative; background:#f1f5f9; border-radius:10px; height:42px; overflow:hidden; }
  .an-fstep > i { position:absolute; inset:0 auto 0 0; background:linear-gradient(90deg,#2563eb,#60a5fa); opacity:.9; border-radius:10px; min-width:4px; }
  .an-fstep span { position:relative; display:flex; justify-content:space-between; align-items:center; height:100%; padding:0 .8rem; font-size:.82rem; font-weight:600; color:#0f172a; }
  .an-fstep b { font-variant-numeric:tabular-nums; }
  .an-inv { display:flex; align-items:center; gap:.75rem; text-decoration:none; color:inherit; background:#fff; border-radius:14px; padding:.8rem .95rem; box-shadow:0 1px 3px rgba(15,23,42,.06); height:100%; transition:transform .15s, box-shadow .15s; }
  .an-inv:hover { transform:translateY(-2px); box-shadow:0 6px 18px rgba(15,23,42,.1); color:inherit; }
  .an-inv .ic { width:38px; height:38px; flex:none; border-radius:11px; display:inline-flex; align-items:center; justify-content:center; background:#eff6ff; color:#2563eb; font-size:1.05rem; }
  .an-inv .n { font-size:1.35rem; font-weight:700; line-height:1.1; color:#0f172a; } .an-inv .l { font-size:.76rem; color:#64748b; } .an-inv .d { font-size:.68rem; color:#94a3b8; }
  .an-dot { display:inline-block; width:10px; height:10px; border-radius:3px; margin-right:.35rem; vertical-align:-1px; }
  .an-blog-scroll { max-height:560px; overflow-y:auto; }
  .an-empty { text-align:center; color:#94a3b8; padding:2rem 1rem; font-size:.85rem; }
  .an-pill { display:inline-flex; align-items:center; gap:.35rem; font-size:.74rem; font-weight:600; border-radius:999px; padding:.15rem .6rem; background:#f1f5f9; color:#475569; }
  @media (max-width: 575.98px) { .an-nav { top:56px; } .an-kpi-value { font-size:1.35rem; } }
</style>

<!-- Toolbar -->
<div class="an-toolbar mb-2">
  <div class="d-flex align-items-center gap-3 flex-wrap">
    <div class="an-seg" role="group" aria-label="Date range">
      <?php foreach ($allowedRanges as $d => $lbl): ?>
      <a href="<?= ep_h(an_url(['days' => $d])) ?>" class="<?= $days === $d ? 'on' : '' ?>"><?= ep_h($lbl) ?></a>
      <?php endforeach; ?>
    </div>
    <span class="text-muted small"><?= ep_h(date('M j, Y', strtotime($start))) ?> – <?= ep_h(date('M j, Y', strtotime($end))) ?></span>
  </div>
  <div class="d-flex align-items-center gap-2 flex-wrap">
    <span class="an-live" title="Distinct visitors in the last 30 minutes"><i></i><?= an_fmt($activeNow) ?> active now</span>
    <a href="<?= ep_h(an_url(['bots' => $incBots ? 0 : 1])) ?>" class="an-pill text-decoration-none" title="Bots are detected from the user-agent and are approximate">
      <i class="bi bi-<?= $incBots ? 'toggle-on text-primary' : 'toggle-off' ?>"></i><?= $incBots ? 'Bots included' : 'Humans only' ?>
    </a>
    <a href="<?= ep_h(an_url(['export' => 'csv'])) ?>" class="btn btn-sm btn-outline-secondary"><i class="bi bi-download me-1"></i>Export CSV</a>
  </div>
</div>

<nav class="an-nav" aria-label="Sections">
  <a href="#an-overview">Overview</a><a href="#an-traffic">Traffic</a><a href="#an-pages">Pages</a><a href="#an-blogs">Blogs</a><a href="#an-audience">Audience</a><a href="#an-conversions">Conversions</a><a href="#an-website">Website</a>
</nav>

<?php if (!$hasData): ?>
<div class="an-card an-empty mb-3">
  <i class="bi bi-graph-up fs-1 d-block mb-2"></i>
  No visitor activity recorded for <?= ep_h(strtolower($rangeLabel)) ?><?= $incBots ? '' : ' (bots excluded)' ?>.
  Try a longer range<?= $incBots ? '' : ' or include bots' ?>. Conversion and website panels below still show their own data.
</div>
<?php endif; ?>

<!-- Overview -->
<div class="an-section" id="an-overview"></div>
<div class="row g-3">
  <?php
  an_kpi('Unique visitors', an_fmt($uv), an_delta_html($uv, $puv), 'people-fill', 'blue', 'vs previous ' . strtolower($rangeLabel));
  an_kpi('Page views', an_fmt($views), an_delta_html($views, $pviews), 'eye-fill', 'violet', 'unique page views');
  an_kpi('Pages / visitor', (string) $ppv, an_delta_html($ppv, $pppv), 'layers-fill', 'teal', 'engagement depth');
  an_kpi('Returning visitors', $returnRate . '%', an_delta_html($returnRate, $pReturnRate), 'arrow-repeat', 'green', an_fmt($returning) . ' came back');
  an_kpi('Single-page visits', $singleRate . '%', '<span class="an-delta an-flat">' . an_fmt($single) . '</span>', 'door-open-fill', 'amber', 'left after one page');
  an_kpi('Demo requests', an_fmt($leadsCur), an_delta_html($leadsCur, $leadsPrev), 'person-lines-fill', 'rose', 'new leads');
  an_kpi('Visitor → lead', $convRate . '%', an_delta_html($convRate, $pConvRate), 'bullseye', 'sky', 'conversion rate');
  an_kpi('Job applications', an_fmt($appsCur), an_delta_html($appsCur, $appsPrev), 'file-earmark-person-fill', 'slate', an_fmt($msgCur) . ' contact messages');
  ?>
</div>

<!-- Traffic -->
<div class="an-h an-section" id="an-traffic">Traffic</div>
<div class="row g-3">
  <div class="col-12">
    <div class="an-card">
      <div class="d-flex justify-content-between flex-wrap gap-2">
        <div><h6>Visitors &amp; page views</h6><p class="an-sub mb-0">Daily, with the previous period for comparison</p></div>
        <div class="text-muted small">
          Avg <strong><?= $avgDaily ?></strong>/day
          <?php if ($peakDay['uv'] > 0): ?> · Peak <strong><?= an_fmt($peakDay['uv']) ?></strong> on <?= ep_h(date('M j', strtotime($peakDay['d']))) ?><?php endif; ?>
        </div>
      </div>
      <div class="an-chart"><canvas id="anTrend" role="img" aria-label="Daily visitors and page views"></canvas></div>
    </div>
  </div>
  <div class="col-lg-7">
    <div class="an-card">
      <h6>Busiest hours</h6>
      <p class="an-sub">When visitors arrive, by hour of day<?= $hasData ? ' · peak around ' . ep_h(sprintf('%02d:00', (int) $peakHour)) : '' ?></p>
      <div class="an-chart-sm"><canvas id="anHours" role="img" aria-label="Page views by hour of day"></canvas></div>
    </div>
  </div>
  <div class="col-lg-5">
    <div class="an-card">
      <h6>Day of week</h6>
      <p class="an-sub">Average visitors per day</p>
      <div class="an-chart-sm"><canvas id="anWeekday" role="img" aria-label="Average visitors by weekday"></canvas></div>
    </div>
  </div>
</div>

<!-- Pages -->
<div class="an-h an-section" id="an-pages">Pages &amp; content</div>
<div class="row g-3">
  <div class="col-xl-8">
    <div class="an-card">
      <div class="d-flex justify-content-between align-items-start flex-wrap gap-2">
        <div><h6>Top pages</h6><p class="an-sub">Ranked by page views · change is versus the previous period</p></div>
        <span class="text-muted small"><?= an_fmt(count($pages)) ?> pages with traffic</span>
      </div>
      <?php if (!$pages): ?><div class="an-empty">No page views in this range.</div><?php else:
        $maxViews = max(1, (int) $pages[0]['views']); ?>
      <div class="table-responsive">
        <table class="an-table">
          <thead><tr><th>Page</th><th class="text-end">Visitors</th><th class="text-end">Views</th><th style="min-width:110px">Share</th><th class="text-end">Change</th></tr></thead>
          <tbody>
            <?php foreach ($pages as $i => $p):
              $k = (string) $p['page_key']; $hidden = $i >= 12; ?>
            <tr<?= $hidden ? ' class="an-more" hidden' : '' ?>>
              <td><div class="an-page"><?= ep_h(an_page_title($k, $titles)) ?><span class="an-chip"><?= ep_h(an_category($k)) ?></span></div><div class="an-key"><?= ep_h($k) ?></div></td>
              <td class="text-end"><?= an_fmt($p['uv']) ?></td>
              <td class="text-end fw-semibold"><?= an_fmt($p['views']) ?></td>
              <td><div class="an-bar"><i style="width:<?= round(((int) $p['views']) / $maxViews * 100) ?>%"></i></div></td>
              <td class="text-end"><?= an_delta_html((int) $p['views'], $prevPages[$k] ?? 0) ?></td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <?php if (count($pages) > 12): ?>
      <button type="button" class="btn btn-sm btn-light border mt-2" id="anShowAll">Show all <?= an_fmt(count($pages)) ?> pages</button>
      <?php endif; endif; ?>
    </div>
  </div>
  <div class="col-xl-4">
    <div class="an-card">
      <h6>Where people spend time</h6>
      <p class="an-sub">Page views by website section</p>
      <?php if (!$catViews): ?><div class="an-empty">No data.</div><?php else: ?>
      <div class="an-chart-sm"><canvas id="anSections" role="img" aria-label="Page views by section"></canvas></div>
      <?php endif; ?>
    </div>
  </div>
  <div class="col-lg-6">
    <div class="an-card">
      <h6>Top blog posts</h6><p class="an-sub">Unique visitors in this range</p>
      <?php if (!$topBlogs): ?><div class="an-empty">No blog traffic.</div><?php else: foreach ($topBlogs as $p): ?>
      <div class="d-flex justify-content-between gap-3 py-2 border-bottom"><span class="an-page small"><?= ep_h(an_page_title((string) $p['page_key'], $titles)) ?></span><span class="fw-semibold small"><?= an_fmt($p['uv']) ?></span></div>
      <?php endforeach; endif; ?>
    </div>
  </div>
  <div class="col-lg-6">
    <div class="an-card">
      <h6>Top case studies</h6><p class="an-sub">Unique visitors in this range</p>
      <?php if (!$topCases): ?><div class="an-empty">No case study traffic.</div><?php else: foreach ($topCases as $p): ?>
      <div class="d-flex justify-content-between gap-3 py-2 border-bottom"><span class="an-page small"><?= ep_h(an_page_title((string) $p['page_key'], $titles)) ?></span><span class="fw-semibold small"><?= an_fmt($p['uv']) ?></span></div>
      <?php endforeach; endif; ?>
    </div>
  </div>
</div>

<!-- Blog performance -->
<div class="an-h an-section" id="an-blogs">Blog performance</div>
<div class="row g-3">
  <div class="col-6 col-md-3"><div class="an-inv"><span class="ic"><i class="bi bi-journal-text"></i></span><span><span class="n d-block"><?= an_fmt(count($blogRank)) ?></span><span class="l d-block">Published posts</span><span class="d d-block"><?= an_fmt($blogWithTraffic) ?> got traffic</span></span></div></div>
  <div class="col-6 col-md-3"><div class="an-inv"><span class="ic"><i class="bi bi-eye-fill"></i></span><span><span class="n d-block"><?= an_fmt($blogTotalViews) ?></span><span class="l d-block">Post views</span><span class="d d-block"><?= $views > 0 ? round($blogTotalViews / $views * 100, 1) : 0 ?>% of all views</span></span></div></div>
  <div class="col-6 col-md-3"><div class="an-inv"><span class="ic"><i class="bi bi-trophy-fill"></i></span><span><span class="n d-block"><?= $blogRank ? an_fmt($blogRank[0]['views']) : 0 ?></span><span class="l d-block">Best post</span><span class="d d-block text-truncate" style="max-width:150px"><?= $blogRank && $blogRank[0]['views'] > 0 ? ep_h($blogRank[0]['title']) : 'no traffic yet' ?></span></span></div></div>
  <div class="col-6 col-md-3"><div class="an-inv"><span class="ic"><i class="bi bi-list-ul"></i></span><span><span class="n d-block"><?= an_fmt($blogIndexViews) ?></span><span class="l d-block">Blog index views</span><span class="d d-block">the /blog listing page</span></span></div></div>

  <div class="col-xl-8">
    <div class="an-card">
      <div class="d-flex justify-content-between align-items-start flex-wrap gap-2 mb-2">
        <div><h6>Posts ranked by views</h6><p class="an-sub mb-0">All published posts for <?= ep_h(strtolower($rangeLabel)) ?> · hover a bar for visitors and change</p></div>
        <div class="an-seg" role="group" aria-label="Sort order" id="anBlogSort">
          <a href="#" class="on" data-order="desc">Most viewed</a>
          <a href="#" data-order="asc">Least viewed</a>
        </div>
      </div>
      <?php if (!$blogRank): ?><div class="an-empty">No published blog posts.</div><?php else: ?>
      <div class="an-blog-scroll"><div id="anBlogWrap" style="position:relative;height:<?= max(260, count($blogRank) * 30 + 40) ?>px"><canvas id="anBlogs" role="img" aria-label="Blog posts ranked by views"></canvas></div></div>
      <div class="d-flex flex-wrap gap-3 small text-muted mt-2">
        <span><i class="an-dot" style="background:#16a34a"></i>Top 3</span>
        <span><i class="an-dot" style="background:#2563eb"></i>Middle</span>
        <span><i class="an-dot" style="background:#f59e0b"></i>Lowest 3 with traffic</span>
        <span><i class="an-dot" style="background:#cbd5e1"></i>No views</span>
      </div>
      <?php endif; ?>
    </div>
  </div>
  <div class="col-xl-4">
    <div class="an-card mb-3">
      <h6><i class="bi bi-graph-up-arrow text-success me-1"></i>Top performers</h6><p class="an-sub">Most views</p>
      <?php $shown = 0; foreach ($blogRank as $b): if ($b['views'] < 1 || $shown >= 5) { break; } $shown++; ?>
      <div class="d-flex justify-content-between gap-3 py-2 border-bottom small align-items-center">
        <span class="an-page text-truncate" title="<?= ep_h($b['title']) ?>"><?= $shown ?>. <?= ep_h($b['title']) ?></span>
        <span class="text-nowrap"><strong><?= an_fmt($b['views']) ?></strong> <?= an_delta_html($b['views'], $b['prev']) ?></span>
      </div>
      <?php endforeach; if ($shown === 0): ?><div class="an-empty py-3">No blog traffic in this range.</div><?php endif; ?>
    </div>
    <div class="an-card">
      <h6><i class="bi bi-exclamation-triangle text-warning me-1"></i>Needs attention</h6><p class="an-sub">Fewest views, including posts nobody opened</p>
      <?php $low = array_slice(array_reverse($blogRank), 0, 5); foreach ($low as $i => $b): ?>
      <div class="d-flex justify-content-between gap-3 py-2 border-bottom small align-items-center">
        <span class="an-page text-truncate" title="<?= ep_h($b['title']) ?>"><?= ep_h($b['title']) ?></span>
        <span class="text-nowrap"><strong><?= an_fmt($b['views']) ?></strong> <?= $b['views'] === 0 ? '<span class="an-delta an-down">none</span>' : an_delta_html($b['views'], $b['prev']) ?></span>
      </div>
      <?php endforeach; if (!$low): ?><div class="an-empty py-3">No posts.</div><?php endif; ?>
    </div>
  </div>
</div>

<!-- Audience -->
<div class="an-h an-section" id="an-audience">Audience</div>
<div class="row g-3">
  <div class="col-md-4"><div class="an-card"><h6>Devices</h6><p class="an-sub">Share of unique visitors</p>
    <?php if (!$dev): ?><div class="an-empty">No data.</div><?php else: ?><div class="an-chart-sm"><canvas id="anDevice" role="img" aria-label="Visitors by device"></canvas></div><?php endif; ?></div></div>
  <div class="col-md-4"><div class="an-card"><h6>Operating systems</h6><p class="an-sub">Unique visitors</p>
    <?php if (!$os): ?><div class="an-empty">No data.</div><?php else: ?><div class="an-chart-sm"><canvas id="anOs" role="img" aria-label="Visitors by operating system"></canvas></div><?php endif; ?></div></div>
  <div class="col-md-4"><div class="an-card"><h6>Browsers</h6><p class="an-sub">Unique visitors</p>
    <?php if (!$br): ?><div class="an-empty">No data.</div><?php else: ?><div class="an-chart-sm"><canvas id="anBrowser" role="img" aria-label="Visitors by browser"></canvas></div><?php endif; ?></div></div>
  <div class="col-12">
    <div class="an-card py-3 d-flex flex-wrap gap-3 align-items-center small text-muted">
      <i class="bi bi-robot fs-5 text-secondary"></i>
      <span>
        <?php if ($incBots): ?>Bots are <strong>included</strong> in every number on this page.
        <?php else: ?><strong><?= an_fmt($botVisitors) ?></strong> automated visitors (crawlers, monitors, headless browsers) were excluded from this range.<?php endif; ?>
        Detection reads the browser's user-agent, so it is approximate.
      </span>
      <span class="ms-auto">Country and referrer are not collected by the current tracker.</span>
    </div>
  </div>
</div>

<!-- Conversions -->
<div class="an-h an-section" id="an-conversions">Conversions</div>
<div class="row g-3">
  <div class="col-lg-5">
    <div class="an-card">
      <h6>Visitor → demo funnel</h6><p class="an-sub">For <?= ep_h(strtolower($rangeLabel)) ?></p>
      <div class="an-funnel">
        <?php $f0 = max(1, (int) $funnel[0][1]); foreach ($funnel as $step): $pct = min(100, round($step[1] / $f0 * 100, 1)); ?>
        <div class="an-fstep"><i style="width:<?= $pct ?>%"></i><span><?= ep_h($step[0]) ?><b><?= an_fmt($step[1]) ?> <small class="text-muted fw-normal">· <?= $pct ?>%</small></b></span></div>
        <?php endforeach; ?>
      </div>
      <p class="text-muted small mt-3 mb-0">Each step is shown against total visitors. A visitor who requests a demo without opening the pricing page still counts as a lead.</p>
    </div>
  </div>
  <div class="col-lg-7">
    <div class="an-card">
      <h6>Leads &amp; applications per day</h6><p class="an-sub">New demo requests and job applications</p>
      <div class="an-chart-sm"><canvas id="anConv" role="img" aria-label="Leads and applications per day"></canvas></div>
    </div>
  </div>
  <div class="col-md-6 col-xl-4">
    <div class="an-card"><h6>Lead status</h6><p class="an-sub">Demo requests received in range</p>
      <?php if (!$leadStatus): ?><div class="an-empty">No leads in this range.</div><?php else:
        $lt = max(1, array_sum($leadStatus)); foreach (['new' => 'Blue', 'contacted' => 'Amber', 'qualified' => 'Sky', 'closed' => 'Green', 'spam' => 'Slate'] as $s => $_):
          $c = $leadStatus[$s] ?? 0; ?>
      <div class="d-flex justify-content-between small mb-1"><span><?= ep_h(ucfirst($s)) ?></span><strong><?= an_fmt($c) ?></strong></div>
      <div class="an-bar mb-2"><i style="width:<?= round($c / $lt * 100) ?>%"></i></div>
      <?php endforeach; endif; ?>
    </div>
  </div>
  <div class="col-md-6 col-xl-4">
    <div class="an-card"><h6>Where leads come from</h6><p class="an-sub">Page the demo form was sent from</p>
      <?php if (!$leadSources): ?><div class="an-empty">No leads in this range.</div><?php else: foreach ($leadSources as $s): ?>
      <div class="d-flex justify-content-between gap-3 py-2 border-bottom small"><span class="text-truncate"><?= ep_h((string) $s['src']) ?></span><strong><?= an_fmt($s['c']) ?></strong></div>
      <?php endforeach; endif; ?>
    </div>
  </div>
  <div class="col-md-12 col-xl-4">
    <div class="an-card"><h6>Careers</h6><p class="an-sub">Applications by status &amp; most-applied roles</p>
      <?php if (!$appStatus && !$topJobs): ?><div class="an-empty">No applications in this range.</div><?php else: ?>
      <div class="d-flex flex-wrap gap-2 mb-3">
        <?php foreach ($appStatus as $s => $c): ?><span class="an-pill"><?= ep_h($s) ?> <strong><?= an_fmt($c) ?></strong></span><?php endforeach; ?>
      </div>
      <?php foreach ($topJobs as $j): ?>
      <div class="d-flex justify-content-between gap-3 py-2 border-bottom small"><span class="text-truncate"><?= ep_h((string) $j['job']) ?></span><strong><?= an_fmt($j['c']) ?></strong></div>
      <?php endforeach; endif; ?>
    </div>
  </div>
</div>

<!-- Website -->
<div class="an-h an-section" id="an-website">Website snapshot</div>
<div class="row g-3">
  <?php foreach ($inv as [$label, $liveN, $otherN, $icon, $href]): ?>
  <div class="col-6 col-md-4 col-xl-3">
    <a class="an-inv" href="<?= ep_h($href) ?>">
      <span class="ic"><i class="bi bi-<?= ep_h($icon) ?>"></i></span>
      <span><span class="n d-block"><?= an_fmt($liveN) ?></span><span class="l d-block"><?= ep_h($label) ?></span><span class="d d-block"><?= $otherN > 0 ? an_fmt($otherN) . ' not live' : 'all live' ?></span></span>
    </a>
  </div>
  <?php endforeach; ?>
  <div class="col-6 col-md-4 col-xl-3">
    <a class="an-inv" href="google-reviews.php"><span class="ic"><i class="bi bi-star-fill"></i></span>
      <span><span class="n d-block"><?= ((int) $revRow['c']) > 0 ? number_format((float) $revRow['a'], 1) : '—' ?></span><span class="l d-block">Google rating</span><span class="d d-block"><?= an_fmt($revRow['c']) ?> visible reviews</span></span></a>
  </div>
  <div class="col-6 col-md-4 col-xl-3">
    <a class="an-inv" href="leads.php"><span class="ic"><i class="bi bi-person-lines-fill"></i></span>
      <span><span class="n d-block"><?= an_fmt($leadsAll) ?></span><span class="l d-block">Leads in pipeline</span><span class="d d-block"><?= an_fmt($msgCur) ?> messages in range</span></span></a>
  </div>
  <div class="col-6 col-md-4 col-xl-3">
    <div class="an-inv"><span class="ic"><i class="bi bi-images"></i></span>
      <span><span class="n d-block"><?= an_fmt($mediaRow['c']) ?></span><span class="l d-block">Media files</span><span class="d d-block"><?= $mediaMb ?> MB stored</span></span></div>
  </div>
  <?php if ($apiKeys >= 0): ?>
  <div class="col-6 col-md-4 col-xl-3">
    <a class="an-inv" href="api-management.php"><span class="ic"><i class="bi bi-plug-fill"></i></span>
      <span><span class="n d-block"><?= an_fmt($apiReq) ?></span><span class="l d-block">API requests</span><span class="d d-block"><?= an_fmt($apiKeys) ?> active keys · <?= $apiReq > 0 ? round($apiErr / $apiReq * 100, 1) : 0 ?>% errors</span></span></a>
  </div>
  <div class="col-6 col-md-4 col-xl-3">
    <a class="an-inv" href="webhooks.php"><span class="ic"><i class="bi bi-broadcast"></i></span>
      <span><span class="n d-block"><?= $whOk === null ? '—' : $whOk . '%' ?></span><span class="l d-block">Webhook delivery</span><span class="d d-block"><?= an_fmt($whTotal) ?> events · <?= an_fmt($wh['failed'] ?? 0) ?> failed</span></span></a>
  </div>
  <?php endif; ?>
</div>

<!-- Daily breakdown -->
<div class="an-h">Daily breakdown</div>
<div class="an-card mb-4">
  <details>
    <summary class="fw-semibold" style="cursor:pointer">Show day-by-day numbers (<?= (int) $days ?> day<?= $days > 1 ? 's' : '' ?>)</summary>
    <div class="table-responsive mt-3" style="max-height:420px;overflow:auto">
      <table class="an-table">
        <thead><tr><th>Date</th><th class="text-end">Visitors</th><th class="text-end">Page views</th><th class="text-end">Pages / visitor</th><th class="text-end">Leads</th><th class="text-end">Applications</th></tr></thead>
        <tbody>
          <?php for ($i = $days - 1; $i >= 0; $i--): ?>
          <tr>
            <td><?= ep_h(date('D, M j, Y', strtotime($start . ' +' . $i . ' days'))) ?></td>
            <td class="text-end"><?= an_fmt($dUv[$i]) ?></td>
            <td class="text-end"><?= an_fmt($dViews[$i]) ?></td>
            <td class="text-end"><?= $dUv[$i] > 0 ? round($dViews[$i] / $dUv[$i], 2) : '—' ?></td>
            <td class="text-end"><?= an_fmt($dLeads[$i]) ?></td>
            <td class="text-end"><?= an_fmt($dApps[$i]) ?></td>
          </tr>
          <?php endfor; ?>
        </tbody>
      </table>
    </div>
  </details>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
  var btn = document.getElementById('anShowAll');
  if (btn) btn.addEventListener('click', function () {
    document.querySelectorAll('.an-more').forEach(function (r) { r.hidden = false; });
    btn.remove();
  });
  if (typeof Chart === 'undefined') return;

  Chart.defaults.font.family = "'Inter', system-ui, sans-serif";
  Chart.defaults.font.size = 12;
  Chart.defaults.color = '#64748b';
  var grid = { color: 'rgba(148,163,184,.18)', drawBorder: false };
  var tip  = { backgroundColor: '#0f172a', padding: 10, cornerRadius: 8, titleFont: { weight: '600' } };
  var pal  = ['#2563eb', '#0d9488', '#7c3aed', '#f59e0b', '#e11d48', '#0284c7', '#16a34a', '#94a3b8'];
  var $ = function (id) { return document.getElementById(id); };
  var days = <?= (int) $days ?>;

  // Trend
  if ($('anTrend')) {
    var ctx = $('anTrend').getContext('2d'), g = ctx.createLinearGradient(0, 0, 0, 290);
    g.addColorStop(0, 'rgba(37,99,235,.22)'); g.addColorStop(1, 'rgba(37,99,235,0)');
    new Chart($('anTrend'), { type: 'line', data: { labels: <?= json_encode($dLabels) ?>, datasets: [
      { label: 'Visitors', data: <?= json_encode($dUv) ?>, borderColor: '#2563eb', backgroundColor: g, fill: true, tension: .35, borderWidth: 2.5, pointRadius: days > 31 ? 0 : 3, pointHoverRadius: 5 },
      { label: 'Page views', data: <?= json_encode($dViews) ?>, borderColor: '#7c3aed', tension: .35, borderWidth: 2, pointRadius: 0, pointHoverRadius: 4 },
      { label: 'Previous period (visitors)', data: <?= json_encode($dPrev) ?>, borderColor: '#94a3b8', borderDash: [5, 5], tension: .35, borderWidth: 1.5, pointRadius: 0 }
    ] }, options: { responsive: true, maintainAspectRatio: false, interaction: { mode: 'index', intersect: false },
      plugins: { legend: { position: 'bottom', labels: { usePointStyle: true, boxWidth: 8 } }, tooltip: tip },
      scales: { x: { grid: { display: false }, ticks: { maxTicksLimit: 12 } }, y: { beginAtZero: true, grid: grid, ticks: { precision: 0 } } } } });
  }

  // Hours
  if ($('anHours')) new Chart($('anHours'), { type: 'bar', data: { labels: <?= json_encode($hourLabels) ?>, datasets: [{ label: 'Page views', data: <?= json_encode(array_values($hours)) ?>, backgroundColor: '#60a5fa', hoverBackgroundColor: '#2563eb', borderRadius: 4 }] },
    options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { display: false }, tooltip: tip },
      scales: { x: { grid: { display: false }, ticks: { maxTicksLimit: 12 } }, y: { beginAtZero: true, grid: grid, ticks: { precision: 0 } } } } });

  // Weekday
  if ($('anWeekday')) new Chart($('anWeekday'), { type: 'bar', data: { labels: <?= json_encode($wdLabels) ?>, datasets: [{ label: 'Avg visitors', data: <?= json_encode($wdData) ?>, backgroundColor: '#2dd4bf', hoverBackgroundColor: '#0d9488', borderRadius: 6 }] },
    options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { display: false }, tooltip: tip },
      scales: { x: { grid: { display: false } }, y: { beginAtZero: true, grid: grid } } } });

  function doughnut(id, labels, data) {
    if (!$(id)) return;
    new Chart($(id), { type: 'doughnut', data: { labels: labels, datasets: [{ data: data, backgroundColor: pal, borderWidth: 2, borderColor: '#fff' }] },
      options: { responsive: true, maintainAspectRatio: false, cutout: '64%', plugins: { legend: { position: 'bottom', labels: { usePointStyle: true, boxWidth: 8, padding: 12 } }, tooltip: tip } } });
  }
  doughnut('anSections', <?= json_encode(array_keys($catViews)) ?>, <?= json_encode(array_values($catViews)) ?>);
  doughnut('anDevice', <?= json_encode(array_keys($dev)) ?>, <?= json_encode(array_values($dev)) ?>);
  doughnut('anOs', <?= json_encode(array_keys($os)) ?>, <?= json_encode(array_values($os)) ?>);
  doughnut('anBrowser', <?= json_encode(array_keys($br)) ?>, <?= json_encode(array_values($br)) ?>);

  // Blog ranking (horizontal bars, best first; toggle flips the order)
  if ($('anBlogs')) {
    var blogs = <?= json_encode(array_map(function ($b) {
        return ['t' => $b['title'], 'v' => $b['views'], 'u' => $b['uv'], 'p' => $b['prev']];
    }, $blogRank), JSON_UNESCAPED_UNICODE) ?>;
    var blogChart, order = 'desc';
    function short(t) { return t.length > 46 ? t.slice(0, 45) + '…' : t; }
    function colourFor(list, i) {
      var v = list[i].v; if (v === 0) return '#cbd5e1';
      var ranked = blogs.filter(function (b) { return b.v > 0; }).length;
      var pos = blogs.slice().sort(function (a, b) { return b.v - a.v; }).indexOf(list[i]);
      if (pos < 3) return '#16a34a';
      if (pos >= ranked - 3 && ranked > 6) return '#f59e0b';
      return '#2563eb';
    }
    function draw() {
      var list = blogs.slice();
      if (order === 'asc') list.reverse();
      var data = { labels: list.map(function (b) { return short(b.t); }), datasets: [{ label: 'Views', data: list.map(function (b) { return b.v; }),
        backgroundColor: list.map(function (b, i) { return colourFor(list, i); }), borderRadius: 5, barThickness: 18 }] };
      var opts = { indexAxis: 'y', responsive: true, maintainAspectRatio: false,
        plugins: { legend: { display: false }, tooltip: Object.assign({}, tip, { callbacks: {
          title: function (items) { return list[items[0].dataIndex].t; },
          label: function (c) { var b = list[c.dataIndex], d = b.p > 0 ? Math.round((b.v - b.p) / b.p * 1000) / 10 : null;
            return [b.v + ' views · ' + b.u + ' visitors', d === null ? 'no previous data' : (d > 0 ? '+' : '') + d + '% vs previous period']; } } }) },
        scales: { x: { beginAtZero: true, grace: '8%', grid: grid, ticks: { precision: 0 } }, y: { grid: { display: false }, ticks: { autoSkip: false, font: { size: 11.5 } } } } };
      if (blogChart) { blogChart.data = data; blogChart.update(); }
      else blogChart = new Chart($('anBlogs'), { type: 'bar', data: data, options: opts });
    }
    draw();
    document.querySelectorAll('#anBlogSort a').forEach(function (a) {
      a.addEventListener('click', function (e) {
        e.preventDefault(); order = a.getAttribute('data-order');
        document.querySelectorAll('#anBlogSort a').forEach(function (x) { x.classList.toggle('on', x === a); });
        draw();
      });
    });
  }

  // Leads + applications
  if ($('anConv')) new Chart($('anConv'), { type: 'bar', data: { labels: <?= json_encode($dLabels) ?>, datasets: [
      { label: 'Demo requests', data: <?= json_encode($dLeads) ?>, backgroundColor: '#e11d48', borderRadius: 4 },
      { label: 'Job applications', data: <?= json_encode($dApps) ?>, backgroundColor: '#475569', borderRadius: 4 } ] },
    options: { responsive: true, maintainAspectRatio: false, interaction: { mode: 'index', intersect: false },
      plugins: { legend: { position: 'bottom', labels: { usePointStyle: true, boxWidth: 8 } }, tooltip: tip },
      scales: { x: { stacked: true, grid: { display: false }, ticks: { maxTicksLimit: 12 } }, y: { stacked: true, beginAtZero: true, grid: grid, ticks: { precision: 0 } } } } });
});
</script>

<?php cms_page_end(true); ?>
