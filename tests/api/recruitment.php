<?php
/**
 * EduPortal REST API - recruitment scopes tests (plain PHP CLI, no dependencies).
 *
 *   DB_NAME=eduportal_ayesha_dev API_TEST_BASE=http://127.0.0.1:8081/eduportal.pk/api/v1 php tests/api/recruitment.php
 *
 * Covers: restricted applicant view, recruitment reports scope, job_publishing scope,
 * append-only notes, the legacy-key compatibility rule and (when present) restricted webhook
 * payloads. Writes to the LOCAL database only: it refuses to run unless APP_ENV is local and
 * DB_NAME ends in _dev or _test, and it removes everything it created.
 * Exit code 0 = all passed.
 */
putenv('APP_ENV=local');
$_SERVER['REMOTE_ADDR'] = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
if (!preg_match('/_(dev|test)$/', (string) getenv('DB_NAME'))) {
    fwrite(STDERR, "Refusing to run: set DB_NAME to a disposable database (name ending in _dev or _test).\n");
    exit(2);
}
require_once dirname(__DIR__, 2) . '/includes/api/core.php';
require_once dirname(__DIR__, 2) . '/includes/api/webhooks.php';
if (!defined('EP_ENV') || EP_ENV !== 'local') {
    fwrite(STDERR, "Refusing to run: local environment only.\n");
    exit(2);
}
global $m;
api_ensure_schema();

$BASE = rtrim(getenv('API_TEST_BASE') ?: 'http://127.0.0.1:8081/eduportal.pk/api/v1', '/');
$TAG = 'ZZR' . substr(bin2hex(random_bytes(3)), 0, 6);
$pass = 0;
$fail = 0;
$failures = [];
$made = ['keys' => [], 'jobs' => [], 'apps' => [], 'hooks' => []];

function ok(string $name, bool $cond, string $detail = ''): void
{
    global $pass, $fail, $failures;
    if ($cond) {
        $pass++;
        echo "  [PASS] $name\n";
    } else {
        $fail++;
        $failures[] = $name . ($detail !== '' ? " -- $detail" : '');
        echo "  [FAIL] $name" . ($detail !== '' ? "  ($detail)" : '') . "\n";
    }
}

/** @return array{0:int,1:?array,2:string} status, json, raw body */
function http(string $method, string $path, ?string $token = null, $body = null, array $headers = []): array
{
    global $BASE;
    $h = ['Accept: application/json'];
    if ($token !== null) {
        $h[] = 'Authorization: Bearer ' . $token;
    }
    $payload = null;
    if ($body !== null) {
        $payload = is_string($body) ? $body : json_encode($body);
        $h[] = 'Content-Type: application/json';
    }
    foreach ($headers as $k => $v) {
        $h[] = "$k: $v";
    }
    $ch = curl_init($BASE . $path);
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $h, CURLOPT_TIMEOUT => 20]);
    if ($payload !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
    }
    $raw = (string) curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $json = json_decode($raw, true);
    return [$code, is_array($json) ? $json : null, $raw];
}

/**
 * Creates a key straight in the (disposable) DB, the way the dashboard does.
 * $skip lists modules that get NO permission row at all (a key that pre-dates the scope).
 *
 * @return array{0:int,1:string}
 */
function mkkey(array $perms, string $name, array $skip = []): array
{
    global $m, $made, $TAG;
    $c = api_generate_credentials();
    $id = $m->insert('ep_api_keys', [
        'key_uid' => $c['uid'], 'key_prefix' => $c['prefix'], 'secret_hash' => api_hash_secret($c['secret']),
        'name' => $TAG . ' ' . $name, 'app_name' => 'tests', 'status' => 'active', 'rate_limit_per_min' => 5000, 'created_at' => api_now(),
    ]);
    $made['keys'][] = (int) $id;
    foreach (api_modules() as $mod => $def) {
        if (in_array($mod, $skip, true)) {
            continue;
        }
        $row = ['api_key_id' => $id, 'module' => $mod];
        foreach (['read', 'create', 'update', 'delete'] as $a) {
            $row['can_' . $a] = !empty($perms[$mod]) && in_array($a, $perms[$mod], true) ? 1 : 0;
        }
        $m->insert('ep_api_key_permissions', $row);
    }
    return [(int) $id, $c['token']];
}

function required_of(?array $j): string
{
    return (string) ($j['errors']['required'] ?? '');
}

function keys_of(?array $j): array
{
    $k = array_keys((array) ($j['data'] ?? []));
    sort($k);
    return $k;
}

try {
    // ---- fixtures: one job, two applications with recognisable private data ----
    $jobId = (int) $m->insert('ep_jobs', ['title' => "$TAG Teacher", 'slug' => strtolower($TAG) . '-teacher', 'department' => 'Academics', 'status' => 'Draft', 'apply_email' => "hr-$TAG@example.invalid"]);
    $made['jobs'][] = $jobId;
    $PII = [
        'name' => "Zed $TAG Applicant", 'email' => "applicant-$TAG@example.invalid", 'wa' => '03001234567', 'linkedin' => "https://linkedin.example.invalid/in/$TAG",
        'cover' => "COVERLETTER-$TAG", 'notes' => "PRIVATENOTE-$TAG", 'resume' => "uploads/careers/cv/secret-$TAG.pdf", 'ip' => '203.0.113.77',
        'ua' => "UA-$TAG", 'orig' => "My-CV-$TAG.pdf", 'answers' => "CUSTOMANSWER-$TAG",
    ];
    $appId = (int) $m->insert('ep_job_applications', [
        'job_id' => $jobId, 'job_title_snapshot' => "$TAG Teacher", 'full_name' => $PII['name'], 'email' => $PII['email'], 'whatsapp' => $PII['wa'],
        'city' => 'Lahore', 'photo' => '', 'resume' => $PII['resume'], 'years_experience' => '3-5', 'relevant_experience' => "Taught maths $TAG",
        'expected_salary' => 123456, 'joining_time' => '1 month', 'linkedin' => $PII['linkedin'], 'status' => 'New', 'admin_notes' => $PII['notes'],
        'applied_at' => api_now(), 'resume_original_name' => $PII['orig'], 'resume_mime' => 'application/pdf', 'resume_size' => 1234,
        'cover_letter' => $PII['cover'], 'extra_fields' => json_encode(['q1' => $PII['answers']]), 'source_page' => 'careers', 'ip_address' => $PII['ip'], 'user_agent' => $PII['ua'],
    ]);
    $made['apps'][] = $appId;
    $app2 = (int) $m->insert('ep_job_applications', [
        'job_id' => $jobId, 'job_title_snapshot' => "$TAG Teacher", 'full_name' => 'Second Person', 'email' => "second-$TAG@example.invalid", 'city' => 'Karachi',
        'status' => 'Shortlisted', 'applied_at' => api_now(),
    ]);
    $made['apps'][] = $app2;

    $reader = mkkey(['jobs' => ['read'], 'recruitment_applicants' => ['read'], 'recruitment_reports' => ['read']], 'reader');
    $exec = mkkey(['jobs' => ['create', 'update'], 'job_publishing' => ['update'], 'recruitment_applicants' => ['read', 'update']], 'executor');
    $nopub = mkkey(['jobs' => ['read', 'create', 'update']], 'jobs-no-publish');   // explicit job_publishing = 0
    $legacy = mkkey(['jobs' => ['read', 'create', 'update'], 'applications' => ['read', 'update'], 'reports' => ['read']], 'legacy', ['job_publishing', 'recruitment_applicants', 'recruitment_reports']);
    $R = $reader[1];
    $E = $exec[1];
    $N = $nopub[1];
    $L = $legacy[1];

    echo "\n== 1. Restricted applicant list / detail\n";
    [$s, $j, $raw] = http('GET', '/recruitment/applications?job_id=' . $jobId, $R);
    ok('reader lists applications', $s === 200 && count($j['data'] ?? []) === 2, "got $s");
    $leaks = [];
    foreach ($PII as $k => $v) {
        if (strpos($raw, (string) $v) !== false) {
            $leaks[] = $k;
        }
    }
    foreach (['Second Person', 'second-' . $TAG, 'expected_salary', 'admin_notes', 'cover_letter', 'email', 'whatsapp', 'linkedin', 'full_name', 'documents', 'download_url', 'resume_original_name'] as $needle) {
        if (stripos($raw, $needle) !== false) {
            $leaks[] = $needle;
        }
    }
    ok('list contains no PII / salary / notes / document data', !$leaks, implode(',', $leaks));
    $row = $j['data'][0] ?? [];
    $k = array_keys($row);
    sort($k);
    ok('list item has exactly the screening fields', $k === ['applied_at', 'city', 'has_resume', 'id', 'job', 'joining_time', 'ref', 'source', 'status', 'updated_at', 'years_experience'], implode(',', $k));
    ok('pagination meta present', isset($j['meta']['total'], $j['meta']['page'], $j['meta']['per_page'], $j['meta']['total_pages']));

    [$s, $j, $raw] = http('GET', "/recruitment/applications/$appId", $R);
    ok('detail returns screening data incl. relevant_experience', $s === 200 && ($j['data']['relevant_experience'] ?? '') === "Taught maths $TAG" && ($j['data']['ref'] ?? '') === "APP-$appId", "got $s");
    $leaks = [];
    foreach ($PII as $kk => $v) {
        if (strpos($raw, (string) $v) !== false) {
            $leaks[] = $kk;
        }
    }
    ok('detail contains no PII / notes / answers / document names', !$leaks && ($j['data']['has_resume'] ?? null) === true, implode(',', $leaks));
    [$s] = http('GET', '/recruitment/applications/99999999', $R);
    ok('unknown application -> 404', $s === 404, "got $s");

    echo "\n== 2. Filters and search cannot reveal identity\n";
    [$s, $j] = http('GET', '/recruitment/applications?q=' . rawurlencode("applicant-$TAG@example.invalid"), $R);
    ok('q on an email address finds nothing', $s === 200 && ($j['meta']['total'] ?? -1) === 0, "got $s total=" . ($j['meta']['total'] ?? '?'));
    [$s, $j] = http('GET', '/recruitment/applications?q=' . rawurlencode("Zed $TAG"), $R);
    ok('q on an applicant name finds nothing', $s === 200 && ($j['meta']['total'] ?? -1) === 0);
    [$s, $j] = http('GET', '/recruitment/applications?q=' . rawurlencode($TAG . ' Teacher'), $R);
    ok('q on the job title matches', $s === 200 && ($j['meta']['total'] ?? 0) === 2);
    [$s, $j] = http('GET', '/recruitment/applications?status=Shortlisted&job_id=' . $jobId, $R);
    ok('status filter works', $s === 200 && ($j['meta']['total'] ?? 0) === 1);
    [$s, $j] = http('GET', '/recruitment/applications?has_resume=true&job_id=' . $jobId, $R);
    ok('has_resume filter works', $s === 200 && ($j['meta']['total'] ?? 0) === 1);
    [$s] = http('GET', '/recruitment/applications?sort=full_name', $R);
    ok('sort by full_name refused', $s === 422, "got $s");
    [$s] = http('GET', '/recruitment/applications?sort=expected_salary', $R);
    ok('sort by expected_salary refused', $s === 422, "got $s");
    [$s] = http('GET', '/recruitment/applications?status=Bogus', $R);
    ok('bad status -> 422', $s === 422, "got $s");

    echo "\n== 3. Reader key is read-only and cannot reach anything else\n";
    $deny = [
        ['PATCH', "/recruitment/applications/$appId/status", ['status' => 'Hired'], 'recruitment_applicants:update'],
        ['POST', "/recruitment/applications/$appId/notes", ['note' => 'hello there'], 'recruitment_applicants:update'],
        ['POST', "/jobs/$jobId/publish", null, 'job_publishing:update'],
        ['POST', "/jobs/$jobId/unpublish", null, 'job_publishing:update'],
        ['POST', "/jobs/$jobId/close", null, 'job_publishing:update'],
        ['PATCH', "/jobs/$jobId", ['title' => 'Changed'], 'jobs:update'],
        ['POST', '/jobs', ['title' => 'X'], 'jobs:create'],
        ['DELETE', "/jobs/$jobId", null, 'jobs:delete'],
        ['GET', '/applications', null, 'applications:read'],
        ['GET', "/applications/$appId", null, 'applications:read'],
        ['GET', "/jobs/$jobId/applications", null, 'applications:read'],
        ['GET', "/applications/$appId/documents", null, 'applicant_documents:read'],
        ['GET', "/applications/$appId/documents/resume", null, 'applicant_documents:read'],
        ['GET', '/leads', null, 'leads:read'],
        ['GET', '/blogs', null, 'blogs:read'],
        ['GET', '/users', null, 'users:read'],
        ['GET', '/reports/summary', null, 'reports:read'],
        ['GET', '/reports/leads', null, 'reports:read'],
        ['GET', '/reports/institutes', null, 'reports:read'],
        ['GET', '/reports/blogs', null, 'reports:read'],
        ['GET', '/reports/applications', null, 'reports:read'],
    ];
    foreach ($deny as [$meth, $path, $body, $need]) {
        [$s, $j] = http($meth, $path, $R, $body);
        ok("reader $meth $path -> 403 ($need)", $s === 403 && required_of($j) === $need, "got $s " . required_of($j));
    }
    [$s, $j] = http('GET', "/jobs/$jobId", $R);
    ok('reader may read a job', $s === 200 && ($j['data']['id'] ?? 0) === $jobId);

    echo "\n== 4. Recruitment reports\n";
    [$s, $j] = http('GET', '/recruitment/reports/applications', $R);
    ok('reader gets the applications report', $s === 200 && isset($j['data']['total'], $j['data']['by_status']), "got $s");
    [$s, $j, $raw] = http('GET', '/recruitment/reports/jobs', $R);
    ok('reader gets the jobs report', $s === 200 && isset($j['data']['by_status']), "got $s");
    ok('reports hold no applicant PII', strpos($raw, $PII['email']) === false && strpos($raw, $PII['name']) === false);
    [$s, $j] = http('GET', '/recruitment/reports/applications?from=2026-02-30', $R);
    ok('report validation still applies', $s === 422, "got $s");
    [$s, $j] = http('GET', '/recruitment/reports/applications', $E);
    ok('executor without recruitment_reports -> 403', $s === 403 && required_of($j) === 'recruitment_reports:read', "got $s");
    [$s] = http('GET', '/recruitment/reports/leads', $R);
    ok('no recruitment leads report exists', $s === 404, "got $s");

    echo "\n== 5. Executor: status change and append-only notes\n";
    [$s, $j, $raw] = http('PATCH', "/recruitment/applications/$appId/status", $E, ['status' => 'Shortlisted']);
    ok('status change -> 200, minimal body', $s === 200 && ($j['data']['status'] ?? '') === 'Shortlisted' && strpos($raw, $PII['email']) === false && strpos($raw, $PII['notes']) === false, "got $s");
    ok('status really changed in the DB', $m->rawQuery('SELECT status FROM ep_job_applications WHERE id = ?', [$appId])[0]['status'] === 'Shortlisted');
    [$s] = http('PATCH', "/recruitment/applications/$appId/status", $E, ['status' => 'Nope']);
    ok('invalid status -> 422', $s === 422, "got $s");
    [$s] = http('PATCH', "/recruitment/applications/$appId/status", $E, ['status' => 'Hired', 'admin_notes' => 'overwrite']);
    ok('extra field on status refused (admin_notes cannot be replaced)', $s === 422, "got $s");
    ok('...and nothing was written', $m->rawQuery('SELECT status FROM ep_job_applications WHERE id = ?', [$appId])[0]['status'] === 'Shortlisted');
    [$s] = http('PATCH', '/recruitment/applications/99999999/status', $E, ['status' => 'Hired']);
    ok('status on unknown application -> 404', $s === 404, "got $s");

    $marker = "[Inbox RA-$TAG]";
    [$s, $j, $raw] = http('POST', "/recruitment/applications/$appId/notes", $E, ['note' => 'Strong maths background', 'marker' => $marker]);
    $notes = (string) $m->rawQuery('SELECT admin_notes FROM ep_job_applications WHERE id = ?', [$appId])[0]['admin_notes'];
    ok('note appended', $s === 200 && ($j['data']['note_appended'] ?? null) === true && strpos($notes, 'Strong maths background') !== false, "got $s");
    ok('existing notes preserved, marker written', strpos($notes, $PII['notes']) === 0 && strpos($notes, $marker) !== false);
    ok('response never returns the notes', strpos($raw, $PII['notes']) === false && strpos($raw, 'admin_notes') === false);
    [$s, $j] = http('POST', "/recruitment/applications/$appId/notes", $E, ['note' => 'Strong maths background', 'marker' => $marker]);
    $notes2 = (string) $m->rawQuery('SELECT admin_notes FROM ep_job_applications WHERE id = ?', [$appId])[0]['admin_notes'];
    ok('same marker again is a no-op', $s === 200 && ($j['data']['note_appended'] ?? null) === false && $notes2 === $notes);
    [$s] = http('POST', "/recruitment/applications/$appId/notes", $E, ['note' => 'x']);
    ok('too-short note -> 422', $s === 422, "got $s");
    [$s] = http('POST', "/recruitment/applications/$appId/notes", $E, ['note' => 'fine note', 'marker' => "bad<marker>;"]);
    ok('bad marker -> 422', $s === 422, "got $s");
    [$s] = http('POST', "/recruitment/applications/$appId/notes", $E, ['note' => str_repeat('a', 1001)]);
    ok('over-long note -> 422', $s === 422, "got $s");
    $m->rawQuery('UPDATE ep_job_applications SET admin_notes = ? WHERE id = ?', [str_repeat('n', 4990), $app2]);
    [$s, $j] = http('POST', "/recruitment/applications/$app2/notes", $E, ['note' => str_repeat('b', 100)]);
    ok('notes that would exceed 5000 chars -> 422 notes_full, nothing written', $s === 422 && ($j['error_code'] ?? '') === 'NOTES_FULL'
        && mb_strlen((string) $m->rawQuery('SELECT admin_notes FROM ep_job_applications WHERE id = ?', [$app2])[0]['admin_notes']) === 4990, "got $s");
    [$s, $j] = http('POST', "/recruitment/applications/$appId/notes", $E, ['note' => 'Idempotent note body'], ['Idempotency-Key' => "idem-$TAG-1"]);
    [$s2, $j2] = http('POST', "/recruitment/applications/$appId/notes", $E, ['note' => 'Idempotent note body'], ['Idempotency-Key' => "idem-$TAG-1"]);
    $cnt = substr_count((string) $m->rawQuery('SELECT admin_notes FROM ep_job_applications WHERE id = ?', [$appId])[0]['admin_notes'], 'Idempotent note body');
    ok('Idempotency-Key replay writes the note once', $s === 200 && $s2 === 200 && $cnt === 1, "count=$cnt");

    echo "\n== 6. Executor boundaries\n";
    foreach ([['DELETE', "/jobs/$jobId", null, 'jobs:delete'], ['GET', "/applications/$appId/documents", null, 'applicant_documents:read'],
              ['GET', '/leads', null, 'leads:read'], ['GET', "/applications/$appId", null, 'applications:read'], ['GET', '/reports/summary', null, 'reports:read']] as [$meth, $path, $body, $need]) {
        [$s, $j] = http($meth, $path, $E, $body);
        ok("executor $meth $path -> 403 ($need)", $s === 403 && required_of($j) === $need, "got $s");
    }
    [$s, $j] = http('GET', '/me', $E);
    $pm = $j['data']['permissions'] ?? [];
    ok('/me shows the executor scopes', !empty($pm['job_publishing']['update']) && !empty($pm['recruitment_applicants']['update']) && empty($pm['jobs']['delete']) && empty($pm['applicant_documents']['read']));

    echo "\n== 7. job_publishing: status can only change with the scope\n";
    [$s, $j] = http('PATCH', "/jobs/$jobId", $N, ['title' => "$TAG Teacher v2"]);
    ok('jobs:update alone may still edit ordinary fields', $s === 200 && ($j['data']['title'] ?? '') === "$TAG Teacher v2", "got $s");
    [$s, $j] = http('PATCH', "/jobs/$jobId", $N, ['status' => 'Active']);
    ok('PATCH status Active without job_publishing -> 403', $s === 403 && required_of($j) === 'job_publishing:update', "got $s");
    [$s, $j] = http('PUT', "/jobs/$jobId", $N, ['status' => 'Closed']);
    ok('PUT status Closed without job_publishing -> 403', $s === 403 && required_of($j) === 'job_publishing:update', "got $s");
    [$s, $j] = http('PATCH', "/jobs/$jobId", $N, ['status' => 'Draft', 'summary' => 'same status is fine']);
    ok('sending the unchanged status is not a status change', $s === 200, "got $s");
    [$s, $j] = http('POST', '/jobs', $N, ['title' => "$TAG Live attempt", 'status' => 'Active']);
    ok('POST /jobs with status Active without job_publishing -> 403', $s === 403 && required_of($j) === 'job_publishing:update', "got $s");
    [$s, $j] = http('POST', '/jobs', $N, ['title' => "$TAG Draft job"]);
    if ($s === 201) {
        $made['jobs'][] = (int) $j['data']['id'];
    }
    ok('POST /jobs as Draft is allowed and is Draft', $s === 201 && ($j['data']['status'] ?? '') === 'Draft', "got $s");
    foreach (['publish', 'unpublish', 'close'] as $act) {
        [$s, $j] = http('POST', "/jobs/$jobId/$act", $N);
        ok("POST /jobs/{id}/$act without job_publishing -> 403", $s === 403 && required_of($j) === 'job_publishing:update', "got $s");
    }
    ok('job is still Draft after all refused attempts', $m->rawQuery('SELECT status FROM ep_jobs WHERE id = ?', [$jobId])[0]['status'] === 'Draft');
    [$s, $j] = http('POST', "/jobs/$jobId/publish", $E, null, ['Idempotency-Key' => "pub-$TAG-001"]);
    ok('executor publishes', $s === 200 && ($j['data']['status'] ?? '') === 'Active', "got $s");
    [$s, $j] = http('POST', "/jobs/$jobId/close", $E, null, ['Idempotency-Key' => "close-$TAG-01"]);
    ok('executor closes', $s === 200 && ($j['data']['status'] ?? '') === 'Closed', "got $s");
    [$s, $j] = http('PATCH', "/jobs/$jobId", $E, ['status' => 'Active']);
    ok('executor may set status through PATCH', $s === 200 && ($j['data']['status'] ?? '') === 'Active', "got $s");
    [$s, $j] = http('POST', '/jobs', $E, ['title' => "$TAG Exec job"]);
    if ($s === 201) {
        $made['jobs'][] = (int) $j['data']['id'];
    }
    ok('executor creates a job as Draft', $s === 201 && ($j['data']['status'] ?? '') === 'Draft', "got $s");

    echo "\n== 8. Backward compatibility: keys created before these scopes\n";
    [$s, $j] = http('PATCH', "/jobs/$jobId", $L, ['status' => 'Closed']);
    ok('legacy jobs:update key can still change status', $s === 200 && ($j['data']['status'] ?? '') === 'Closed', "got $s");
    [$s, $j] = http('POST', "/jobs/$jobId/publish", $L);
    ok('legacy jobs:update key can still publish', $s === 200 && ($j['data']['status'] ?? '') === 'Active', "got $s");
    [$s, $j] = http('POST', "/jobs/$jobId/unpublish", $L);
    ok('legacy jobs:update key can still unpublish', $s === 200, "got $s");
    [$s, $j] = http('GET', "/applications/$appId", $L);
    ok('existing /applications/{id} response unchanged (full detail)', $s === 200 && ($j['data']['email'] ?? '') === $PII['email'] && array_key_exists('admin_notes', $j['data']) && array_key_exists('cover_letter', $j['data']), "got $s");
    [$s, $j] = http('GET', '/applications?job_id=' . $jobId, $L);
    ok('existing /applications list unchanged', $s === 200 && ($j['data'][0]['email'] ?? '') !== '' && isset($j['data'][0]['whatsapp']));
    [$s, $j] = http('GET', '/reports/applications', $L);
    ok('existing /reports/applications unchanged', $s === 200 && isset($j['data']['by_status']));
    [$s, $j] = http('GET', '/recruitment/applications', $L);
    ok('legacy key gets NO recruitment access automatically', $s === 403 && required_of($j) === 'recruitment_applicants:read', "got $s");
    [$s, $j] = http('GET', '/me', $L);
    ok('/me for a legacy key shows inherited job_publishing', !empty($j['data']['permissions']['job_publishing']['update']));
    [$s, $j] = http('GET', '/me', $N);
    ok('/me for an explicit jobs-no-publish key shows none', empty($j['data']['permissions']['job_publishing']['update']));

    echo "\n== 9. Webhook payload profiles (events are only queued, never sent)\n";
    ok('payload_profile column is installed (scripts/add-recruitment-scopes.sql)', ep_webhook_profile_supported());
    $evs = json_encode(['job_application.updated', 'job.updated', 'job.published', 'lead.created', 'blog.published']);
    $mkhook = function (string $name, string $profile) use ($m, $TAG, $evs, &$made): int {
        $id = (int) $m->insert('ep_webhooks', ['name' => "$TAG $name", 'url' => 'https://hooks.example.invalid/' . $name, 'secret' => 'whsec_' . bin2hex(random_bytes(8)),
            'events' => $evs, 'payload_profile' => $profile, 'is_active' => 1]);
        $made['hooks'][] = $id;
        return $id;
    };
    $hFull = $mkhook('full', 'full');
    $hMin = $mkhook('min', 'recruitment_minimal');
    $payloadFor = function (int $hook, string $type, int $rid) use ($m): ?array {
        $r = $m->rawQuery('SELECT e.payload FROM ep_webhook_deliveries d JOIN ep_webhook_events e ON e.id = d.event_pk WHERE d.webhook_id = ? AND e.event_type = ? AND e.resource_id = ? ORDER BY d.id DESC LIMIT 1', [$hook, $type, $rid]);
        return $r ? json_decode((string) $r[0]['payload'], true) : null;
    };
    http('PATCH', "/recruitment/applications/$appId/status", $E, ['status' => 'Interviewed']);
    $pf = $payloadFor($hFull, 'job_application.updated', $appId);
    $pm = $payloadFor($hMin, 'job_application.updated', $appId);
    ok('full webhook still receives the historical full payload', $pf && ($pf['data']['email'] ?? '') === $PII['email'] && array_key_exists('admin_notes', $pf['data']));
    ok('minimal webhook receives a payload', $pm !== null && ($pm['data']['status'] ?? '') === 'Interviewed');
    $rawMin = json_encode($pm);
    $leaks = [];
    foreach ($PII as $kk => $v) {
        if (strpos($rawMin, (string) $v) !== false) {
            $leaks[] = $kk;
        }
    }
    foreach (['email', 'whatsapp', 'full_name', 'cover_letter', 'admin_notes', 'linkedin', 'expected_salary', 'answers', 'documents', 'relevant_experience', 'source'] as $needle) {
        if (strpos($rawMin, '"' . $needle . '"') !== false) {
            $leaks[] = $needle;
        }
    }
    ok('minimal application payload has no personal data', !$leaks, implode(',', $leaks));
    $k = array_keys($pm['data'] ?? []);
    sort($k);
    ok('minimal application payload has exactly the agreed fields', $k === ['applied_at', 'has_resume', 'id', 'job_id', 'job_title', 'ref', 'status', 'updated_at'], implode(',', $k));
    ok('the two receivers got different event ids', ($pf['id'] ?? 'a') !== ($pm['id'] ?? 'a'));
    http('PATCH', "/jobs/$jobId", $E, ['summary' => 'webhook check']);
    $pj = $payloadFor($hMin, 'job.updated', $jobId);
    ok('minimal job payload has no apply_email, description or salary', $pj && !array_intersect(['apply_email', 'description', 'salary_min', 'salary_max', 'meta_description', 'requirements'], array_keys($pj['data'])) && strpos(json_encode($pj), "hr-$TAG") === false);
    $pjf = $payloadFor($hFull, 'job.updated', $jobId);
    ok('full job payload unchanged (still has apply_email)', $pjf && ($pjf['data']['apply_email'] ?? '') === "hr-$TAG@example.invalid");
    $before = (int) $m->rawQuery('SELECT COUNT(*) c FROM ep_webhook_deliveries WHERE webhook_id = ?', [$hMin])[0]['c'];
    ep_webhook_emit('lead.created', 999999, ['id' => 999999, 'contact_name' => 'LEADPII']);
    ep_webhook_emit('blog.published', 999999, ['id' => 999999, 'title' => 'BLOGDATA']);
    $after = (int) $m->rawQuery('SELECT COUNT(*) c FROM ep_webhook_deliveries WHERE webhook_id = ?', [$hMin])[0]['c'];
    ok('lead and blog events are never queued for a minimal webhook', $before === $after);
    ok('...but are still queued for the full webhook', $payloadFor($hFull, 'lead.created', 999999) !== null);
    [$s] = http('POST', "/jobs/$jobId/unpublish", $E);
    $pd = $payloadFor($hMin, 'job.updated', $jobId);
    ok('status change reaches the minimal webhook', $s === 200 && ($pd['data']['status'] ?? '') === 'Draft');
    $snap = ep_webhook_build_data('job_application.updated', $appId);
    $min = ep_webhook_minimize('job_application.deleted', $snap);
    ok('deleted-event snapshots minimise the same way', $min !== null && !isset($min['email']) && ($min['ref'] ?? '') === "APP-$appId");
    ok('minimize() has no form for leads/blogs', ep_webhook_minimize('lead.created', ['id' => 1]) === null && ep_webhook_minimize('blog.updated', ['id' => 1]) === null);
} catch (Throwable $e) {
    $fail++;
    $failures[] = 'EXCEPTION ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine();
    echo '  [FAIL] exception: ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . "\n";
}

/* ------------------------------------------------------------- cleanup */
foreach ($made['keys'] as $id) {
    $m->rawQuery('DELETE FROM ep_api_logs WHERE api_key_id = ?', [$id]);
    $m->rawQuery('DELETE FROM ep_api_idempotency WHERE api_key_id = ?', [$id]);
    $m->rawQuery('DELETE FROM ep_api_key_permissions WHERE api_key_id = ?', [$id]);
    $m->rawQuery('DELETE FROM ep_api_keys WHERE id = ?', [$id]);
}
foreach ($made['apps'] as $id) {
    $m->rawQuery('DELETE FROM ep_job_applications WHERE id = ?', [$id]);
}
foreach ($made['jobs'] as $id) {
    $m->rawQuery('DELETE FROM ep_jobs WHERE id = ?', [$id]);
}
foreach ($made['hooks'] as $id) {
    $m->rawQuery('DELETE FROM ep_webhook_deliveries WHERE webhook_id = ?', [$id]);
    $m->rawQuery('DELETE FROM ep_webhooks WHERE id = ?', [$id]);
}
$m->rawQuery('DELETE FROM ep_webhook_events WHERE payload LIKE ? OR resource_id = 999999', ['%' . $TAG . '%']);

echo "\n$pass passed, $fail failed\n";
foreach ($failures as $f) {
    echo "  - $f\n";
}
exit($fail ? 1 : 0);
