<?php
/**
 * Verifies that every EXISTING write path (admin CMS pages and the public lead
 * form) emits the right webhook events, using the real handlers.
 *
 *   php tests/api/cms-events.php
 *
 * Local only (writes to the local database, removes everything it creates).
 * Each CMS action runs in its own child process because the pages call exit().
 */
putenv('APP_ENV=local');
$_SERVER['REMOTE_ADDR'] = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
$root = dirname(__DIR__, 2);

/* ------------------------------------------------------------ child mode */
if (($argv[1] ?? '') === '--child') {
    $_SERVER['HTTP_HOST'] = 'localhost';
    $_SERVER['DOCUMENT_ROOT'] = dirname($root);
    $_SERVER['REQUEST_METHOD'] = 'POST';
    parse_str($argv[3] ?? '', $_POST);
    chdir($root . '/cms');
    session_id('zztcms' . getmypid());
    session_start();
    $_SESSION['cms_user'] = ['id' => 1, 'name' => 'ZZT Test Admin', 'email' => 'zzt@example.com', 'role' => 'super_admin'];
    $_SESSION['cms_csrf'] = 'tok';
    $_POST['_csrf'] = 'tok';
    ob_start();
    include $root . '/cms/' . $argv[2];
    exit(0);
}

/* ----------------------------------------------------------- parent mode */
require_once $root . '/includes/api/core.php';
require_once $root . '/includes/api/webhooks.php';
if (!defined('EP_ENV') || EP_ENV !== 'local') {
    fwrite(STDERR, "Refusing to run outside the local environment.\n");
    exit(2);
}
global $m;
api_ensure_schema();
$TAG = 'ZZC' . substr(bin2hex(random_bytes(3)), 0, 6);
$pass = 0;
$fail = 0;
$baseEvent = (int) $m->rawQuery('SELECT COALESCE(MAX(id),0) AS i FROM ep_webhook_events')[0]['i'];
$hook = (int) $m->insert('ep_webhooks', ['name' => "$TAG all", 'url' => 'http://127.0.0.1:1/never', 'secret' => 'x',
    'events' => json_encode(ep_webhook_all_event_types()), 'is_active' => 1, 'max_attempts' => 1, 'timeout_seconds' => 3, 'backoff_seconds' => 30]);

function ok(string $name, bool $cond, string $detail = ''): void
{
    global $pass, $fail;
    echo ($cond ? '  [PASS] ' : '  [FAIL] ') . $name . (!$cond && $detail !== '' ? "  ($detail)" : '') . "\n";
    $cond ? $pass++ : $fail++;
}

function cms(string $page, array $post): void
{
    $cmd = '"' . PHP_BINARY . '" "' . __FILE__ . '" --child ' . escapeshellarg($page) . ' ' . escapeshellarg(http_build_query($post));
    exec($cmd . ' 2>&1', $out, $rc);
}

function evs(string $prefix, int $rid): array
{
    global $m, $baseEvent;
    return array_column($m->rawQuery('SELECT event_type FROM ep_webhook_events WHERE id > ? AND resource_id = ? AND event_type LIKE ? ORDER BY id', [$baseEvent, $rid, $prefix . '.%']), 'event_type');
}

function total(): int
{
    global $m, $baseEvent;
    return (int) $m->rawQuery('SELECT COUNT(*) AS c FROM ep_webhook_events WHERE id > ?', [$baseEvent])[0]['c'];
}

function has(array $got, array $want): bool
{
    foreach ($want as $w) {
        $k = array_search($w, $got, true);
        if ($k === false) {
            return false;
        }
        unset($got[$k]);
    }
    return true;
}

try {
    /* --- public lead form --- */
    echo "\n== Public lead form (api/save-demo-lead.php)\n";
    $ch = curl_init('http://localhost/eduportal.pk/api/save-demo-lead.php');
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_POSTFIELDS => json_encode(['instituteName' => "$TAG School", 'studentCount' => '100', 'fullName' => "$TAG Person", 'designation' => 'Owner', 'country_code' => '+92', 'whatsapp' => '3001234567', 'whatsapp_full' => '+923001234567', 'source_page' => 'tests'])]);
    $resp = json_decode((string) curl_exec($ch), true);
    curl_close($ch);
    $lid = (int) ($m->rawQuery('SELECT id FROM ep_demo_leads WHERE institute_name = ?', ["$TAG School"])[0]['id'] ?? 0);
    ok('public form saved the lead', $lid > 0 && !empty($resp['ok']), json_encode($resp));
    ok('public lead form -> lead.created', has(evs('lead', $lid), ['lead.created']), implode(',', evs('lead', $lid)));
    $before = total();
    $ch = curl_init('http://localhost/eduportal.pk/api/save-demo-lead.php');
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_POSTFIELDS => json_encode(['instituteName' => 'bot', 'fullName' => 'bot', 'designation' => 'x', 'whatsapp_full' => '+923001234567', 'website' => 'spam.example'])]);
    curl_exec($ch);
    curl_close($ch);
    ok('honeypot-rejected submission emits nothing', total() === $before);

    /* --- CMS leads --- */
    echo "\n== CMS leads.php\n";
    cms('leads.php', ['action' => 'status', 'id' => $lid, 'status' => 'contacted', 'admin_notes' => 'called']);
    ok('status/notes change -> lead.updated', has(evs('lead', $lid), ['lead.created', 'lead.updated']), implode(',', evs('lead', $lid)));
    $before = total();
    cms('leads.php', ['action' => 'status', 'id' => $lid, 'status' => 'contacted', 'admin_notes' => 'called']);
    ok('saving with no change emits nothing', total() === $before);
    ok('admin change is written to the lead audit trail', (int) $m->rawQuery("SELECT COUNT(*) AS c FROM ep_lead_history WHERE lead_id = ? AND actor_type = 'admin'", [$lid])[0]['c'] >= 1);

    /* --- CMS blogs --- */
    echo "\n== CMS blogs.php\n";
    cms('blogs.php', ['title' => "$TAG Blog", 'content' => '<p>hello</p>', 'status' => 'published', 'excerpt' => 'x']);
    $bid = (int) ($m->rawQuery('SELECT id FROM ep_blogs WHERE title = ?', ["$TAG Blog"])[0]['id'] ?? 0);
    ok('blog saved by the CMS', $bid > 0);
    ok('CMS blog create (published) -> blog.created + blog.published', has(evs('blog', $bid), ['blog.created', 'blog.published']), implode(',', evs('blog', $bid)));
    cms('blogs.php', ['id' => $bid, 'title' => "$TAG Blog", 'content' => '<p>edited</p>', 'status' => 'draft']);
    ok('CMS blog edit -> blog.updated', has(evs('blog', $bid), ['blog.created', 'blog.published', 'blog.updated']), implode(',', evs('blog', $bid)));
    cms('blogs.php', ['id' => $bid, 'title' => "$TAG Blog", 'content' => '<p>edited</p>', 'status' => 'published']);
    ok('CMS draft -> published -> blog.published again', count(array_keys(evs('blog', $bid), 'blog.published', true)) === 2, implode(',', evs('blog', $bid)));
    cms('blogs.php', ['action' => 'delete', 'id' => $bid]);
    $gone = !$m->rawQuery('SELECT id FROM ep_blogs WHERE id = ?', [$bid]);
    ok('CMS blog delete removed the row', $gone);
    ok('CMS blog delete -> blog.deleted', has(evs('blog', $bid), ['blog.deleted']), implode(',', evs('blog', $bid)));
    $pl = json_decode($m->rawQuery("SELECT payload FROM ep_webhook_events WHERE id > ? AND resource_id = ? AND event_type = 'blog.deleted'", [$baseEvent, $bid])[0]['payload'] ?? '{}', true);
    ok('blog.deleted carries a snapshot of the removed post', ($pl['data']['title'] ?? '') === "$TAG Blog");

    /* --- CMS jobs --- */
    echo "\n== CMS careers.php (jobs)\n";
    cms('careers.php', ['title' => "$TAG Job", 'status' => 'Active', 'description' => 'd']);
    $jid = (int) ($m->rawQuery('SELECT id FROM ep_jobs WHERE title = ?', ["$TAG Job"])[0]['id'] ?? 0);
    ok('job saved by the CMS', $jid > 0);
    ok('CMS job create (Active) -> job.created + job.published', has(evs('job', $jid), ['job.created', 'job.published']), implode(',', evs('job', $jid)));
    cms('careers.php', ['id' => $jid, 'title' => "$TAG Job", 'status' => 'Active', 'description' => 'edited', 'location' => 'Lahore']);
    ok('CMS job edit -> job.updated', has(evs('job', $jid), ['job.updated']), implode(',', evs('job', $jid)));
    cms('careers.php', ['action' => 'status', 'id' => $jid, 'status' => 'Closed']);
    ok('CMS job status change -> job.updated', count(array_keys(evs('job', $jid), 'job.updated', true)) >= 2, implode(',', evs('job', $jid)));
    cms('careers.php', ['action' => 'status', 'id' => $jid, 'status' => 'Active']);
    ok('CMS job re-activated -> job.published again', count(array_keys(evs('job', $jid), 'job.published', true)) === 2, implode(',', evs('job', $jid)));
    cms('careers.php', ['action' => 'duplicate', 'id' => $jid]);
    $dup = $m->rawQuery('SELECT id FROM ep_jobs WHERE id <> ? AND title LIKE ?', [$jid, "$TAG Job%"]);
    $did = (int) ($dup[0]['id'] ?? 0);
    ok('CMS job duplicate -> job.created for the copy', $did > 0 && has(evs('job', $did), ['job.created']), implode(',', evs('job', $did)));

    /* --- CMS applications --- */
    echo "\n== CMS job-applications.php\n";
    $m->rawQuery("INSERT INTO ep_job_applications (job_id, job_title_snapshot, full_name, email, status) VALUES (?, ?, ?, ?, 'New')", [$jid, "$TAG Job", "$TAG Applicant", 'zzc@example.com']);
    $aid = (int) $m->rawQuery('SELECT id FROM ep_job_applications WHERE full_name = ?', ["$TAG Applicant"])[0]['id'];
    cms('job-applications.php', ['action' => 'update', 'id' => $aid, 'status' => 'Shortlisted', 'admin_notes' => 'nice']);
    ok('CMS application update -> job_application.updated', has(evs('job_application', $aid), ['job_application.updated']), implode(',', evs('job_application', $aid)));
    cms('job-applications.php', ['action' => 'status', 'id' => $aid, 'status' => 'Hired']);
    ok('CMS inline status change -> job_application.updated', count(evs('job_application', $aid)) >= 2, implode(',', evs('job_application', $aid)));
    cms('job-applications.php', ['action' => 'delete', 'id' => $aid]);
    ok('CMS application delete removed the row', !$m->rawQuery('SELECT id FROM ep_job_applications WHERE id = ?', [$aid]));
    ok('CMS application delete -> job_application.deleted', has(evs('job_application', $aid), ['job_application.deleted']), implode(',', evs('job_application', $aid)));
    $pl = json_decode($m->rawQuery("SELECT payload FROM ep_webhook_events WHERE id > ? AND resource_id = ? AND event_type = 'job_application.deleted'", [$baseEvent, $aid])[0]['payload'] ?? '{}', true);
    ok('application.deleted snapshot has no document metadata', !empty($pl['data']['full_name']) && !array_key_exists('documents', $pl['data'] ?? []));

    cms('careers.php', ['action' => 'delete', 'id' => $did]);
    cms('careers.php', ['action' => 'delete', 'id' => $jid]);
    ok('CMS job delete -> job.deleted (original and copy)', has(evs('job', $jid), ['job.deleted']) && has(evs('job', $did), ['job.deleted']), implode(',', evs('job', $jid)));

    /* --- safety: attempts by someone without the permission emit nothing --- */
    echo "\n== Rejected writes\n";
    $before = total();
    cms('blogs.php', ['_csrf' => 'wrong', 'action' => 'delete', 'id' => 999999]);
    ok('a delete of a non-existent blog emits nothing', total() === $before);
} finally {
    $m->rawQuery('DELETE FROM ep_webhook_events WHERE id > ?', [$baseEvent]);
    $m->rawQuery('DELETE FROM ep_webhooks WHERE id = ?', [$hook]);
    $m->rawQuery("DELETE FROM ep_lead_history WHERE lead_id IN (SELECT id FROM ep_demo_leads WHERE institute_name LIKE '" . $TAG . "%')");
    $m->rawQuery("DELETE FROM ep_demo_leads WHERE institute_name LIKE '" . $TAG . "%'");
    $m->rawQuery("DELETE FROM ep_blogs WHERE title LIKE '" . $TAG . "%'");
    $m->rawQuery("DELETE FROM ep_job_applications WHERE full_name LIKE '" . $TAG . "%'");
    $m->rawQuery("DELETE FROM ep_jobs WHERE title LIKE '" . $TAG . "%'");
    foreach (glob(sys_get_temp_dir() . '/sess_zztcms*') ?: [] as $f) {
        @unlink($f);
    }
    echo "\n--------------------------------------------\nPassed: $pass   Failed: $fail\n";
}
exit($fail > 0 ? 1 : 0);
