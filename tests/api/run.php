<?php
/**
 * EduPortal REST API - integration tests (plain PHP CLI, no dependencies).
 *
 *   php tests/api/run.php            run everything
 *   php tests/api/run.php webhooks   run only sections whose title contains the word
 *
 * Needs the local site served over HTTP (default http://localhost/eduportal.pk/api/v1,
 * override with API_TEST_BASE). It writes to the LOCAL database and deletes
 * everything it created; it refuses to run when the environment is not local.
 * Exit code 0 = all passed.
 */
putenv('APP_ENV=local');
$_SERVER['REMOTE_ADDR'] = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
require_once dirname(__DIR__, 2) . '/includes/api/core.php';
require_once dirname(__DIR__, 2) . '/includes/api/webhooks.php';

if (!defined('EP_ENV') || EP_ENV !== 'local') {
    fwrite(STDERR, "Refusing to run: these tests write to the database and must only run locally.\n");
    exit(2);
}
global $m;
api_ensure_schema();

$BASE = rtrim(getenv('API_TEST_BASE') ?: 'http://localhost/eduportal.pk/api/v1', '/');
$ONLY = $argv[1] ?? '';
$TAG = 'ZZT' . substr(bin2hex(random_bytes(3)), 0, 6);
$pass = 0;
$fail = 0;
$failures = [];
$made = ['keys' => [], 'leads' => [], 'blogs' => [], 'jobs' => [], 'apps' => [], 'hooks' => []];
$baseline = [
    'logs' => (int) ($m->rawQuery('SELECT COALESCE(MAX(id),0) AS i FROM ep_api_logs')[0]['i'] ?? 0),
    'events' => (int) ($m->rawQuery('SELECT COALESCE(MAX(id),0) AS i FROM ep_webhook_events')[0]['i'] ?? 0),
];
$recv = ['proc' => null, 'log' => '', 'mode' => ''];
$testJob = 0;
$cleanupFiles = [];

/* ---------------------------------------------------------------- helpers */
function section(string $name): bool
{
    global $ONLY;
    if ($ONLY !== '' && stripos($name, $ONLY) === false) {
        return false;
    }
    echo "\n== $name\n";
    return true;
}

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

/** @return array{0:int,1:?array,2:array,3:string} status, json, headers (lowercase keys), raw body */
function http(string $method, string $path, ?string $token = null, $body = null, array $headers = []): array
{
    global $BASE;
    $url = (strpos($path, 'http') === 0) ? $path : $BASE . $path;
    $h = ['Accept: application/json'];
    if ($token !== null) {
        $h[] = 'Authorization: Bearer ' . $token;
    }
    $payload = null;
    if ($body !== null) {
        $payload = is_string($body) ? $body : json_encode($body);
        if (!isset($headers['Content-Type'])) {
            $headers['Content-Type'] = 'application/json';
        }
    }
    foreach ($headers as $k => $v) {
        $h[] = "$k: $v";
    }
    $resp = [];
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => $h,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_HEADERFUNCTION => function ($c, $line) use (&$resp) {
            if (strpos($line, ':') !== false) {
                [$k, $v] = explode(':', $line, 2);
                $resp[strtolower(trim($k))] = trim($v);
            }
            return strlen($line);
        },
    ]);
    if ($payload !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
    }
    $raw = (string) curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $json = json_decode($raw, true);
    return [$code, is_array($json) ? $json : null, $resp, $raw];
}

/** Creates a key straight in the DB, the way the dashboard does. @return array{0:int,1:string} id, token */
function mkkey(array $perms, array $o = []): array
{
    global $m, $made, $TAG;
    $c = api_generate_credentials();
    $id = $m->insert('ep_api_keys', [
        'key_uid' => $c['uid'], 'key_prefix' => $c['prefix'], 'secret_hash' => api_hash_secret($c['secret']),
        'name' => $TAG . ' ' . ($o['name'] ?? 'key'), 'app_name' => 'tests',
        'status' => $o['status'] ?? 'active', 'expires_at' => $o['expires_at'] ?? null,
        'rate_limit_per_min' => $o['rate'] ?? 600, 'ip_allowlist' => $o['allow'] ?? null, 'created_at' => api_now(),
    ]);
    $made['keys'][] = (int) $id;
    foreach (api_modules() as $mod => $def) {
        $row = ['api_key_id' => $id, 'module' => $mod];
        foreach (['read', 'create', 'update', 'delete'] as $a) {
            $row['can_' . $a] = !empty($perms[$mod]) && in_array($a, $perms[$mod], true) ? 1 : 0;
        }
        $m->insert('ep_api_key_permissions', $row);
    }
    return [(int) $id, $c['token']];
}

function lead_body(string $suffix = ''): array
{
    global $TAG;
    return ['institute_name' => "$TAG Inst $suffix", 'contact_name' => "$TAG Contact", 'whatsapp_full' => '+923001234567'];
}

function code_of(?array $j): string
{
    return (string) ($j['error_code'] ?? '');
}

function recv_lines(): array
{
    global $recv;
    $out = [];
    foreach (@file($recv['log'], FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $l) {
        $out[] = json_decode($l, true);
    }
    return $out;
}

/**
 * Starts a throw-away webhook receiver. The command is passed as an ARRAY so PHP
 * launches php.exe directly (no cmd.exe wrapper); proc_terminate() then really
 * kills it. A string command leaks the server on Windows and keeps pipes open.
 */
function start_receiver(int $port, array $env)
{
    $null = DIRECTORY_SEPARATOR === chr(92) ? 'NUL' : '/dev/null';
    return proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, __DIR__ . DIRECTORY_SEPARATOR . 'receiver.php'],
        [0 => ['pipe', 'r'], 1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']], $pipes, null, $env);
}

function recv_reset(string $mode = '200'): void
{
    global $recv;
    @unlink($recv['log']);
    file_put_contents($recv['mode'], $mode);
}

function delivery_for(int $hook, int $leadId, string $type = 'lead.created'): ?array
{
    global $m;
    $r = $m->rawQuery('SELECT d.* FROM ep_webhook_deliveries d JOIN ep_webhook_events e ON e.id = d.event_pk WHERE d.webhook_id = ? AND e.resource_id = ? AND e.event_type = ?', [$hook, $leadId, $type]);
    return $r[0] ?? null;
}

/* ------------------------------------------------------------- run tests */
try {
    $all = ['leads' => ['read', 'create', 'update', 'delete'], 'blogs' => ['read', 'create', 'update', 'delete'],
            'jobs' => ['read', 'create', 'update', 'delete'], 'applications' => ['read', 'create', 'update'],
            'users' => ['read'], 'media' => ['read'], 'reports' => ['read'], 'job_publishing' => ['update']];
    [$adminId, $ADMIN] = mkkey($all, ['name' => 'full', 'allow' => '127.0.0.1']);   // job_publishing needs an IP allowlist

    if (section('1. API key generation')) {
        $a = api_generate_credentials();
        $b = api_generate_credentials();
        ok('token format ep_live_<8hex>_<64hex>', (bool) preg_match('/^ep_live_[0-9a-f]{8}_[0-9a-f]{64}$/', $a['token']));
        ok('two keys differ (prefix, secret, uid)', $a['token'] !== $b['token'] && $a['prefix'] !== $b['prefix'] && $a['uid'] !== $b['uid']);
        ok('secret is 256 bits (64 hex)', strlen($a['secret']) === 64);
        $row = $m->rawQuery('SELECT * FROM ep_api_keys WHERE id = ?', [$adminId])[0];
        ok('stored hash is SHA-256 of the secret', $row['secret_hash'] === hash('sha256', substr($ADMIN, 17)));
        ok('plaintext secret is not stored anywhere in the key row', strpos(json_encode($row), substr($ADMIN, 17)) === false);
        ok('only the non-secret prefix is stored', $row['key_prefix'] === substr($ADMIN, 0, 16));
    }

    if (section('2. Authentication')) {
        [$s, $j] = http('GET', '/leads?per_page=1', $ADMIN);
        ok('valid key -> 200 with envelope', $s === 200 && ($j['success'] ?? false) === true && isset($j['meta']['request_id']), "got $s");
        [$s, $j] = http('GET', '/leads');
        ok('no credentials -> 401', $s === 401 && ($j['success'] ?? null) === false, "got $s");
        [$s] = http('GET', '/leads', 'garbage');
        ok('malformed key -> 401', $s === 401);
        [$s1, $j1] = http('GET', '/leads', 'ep_live_00000000_' . str_repeat('a', 64));
        ok('unknown prefix -> 401', $s1 === 401);
        [$s2, $j2] = http('GET', '/leads', substr($ADMIN, 0, 17) . str_repeat('0', 64));
        ok('right prefix, wrong secret -> 401', $s2 === 401);
        ok('unknown prefix and wrong secret are indistinguishable', code_of($j1) === code_of($j2) && ($j1['message'] ?? 'a') === ($j2['message'] ?? 'b'));
        [$s] = http('GET', '/leads?api_key=' . urlencode($ADMIN));
        ok('credential in query string refused (400)', $s === 400, "got $s");
        [$s] = http('GET', '/leads', null, null, ['Authorization' => 'Basic ' . base64_encode('a:b')]);
        ok('non-Bearer scheme refused (401)', $s === 401, "got $s");
        [$s, $j] = http('GET', '/health');
        ok('/health is public and reveals nothing sensitive', $s === 200 && !preg_match('/mysql|password|secret/i', json_encode($j)));
        $row = $m->rawQuery('SELECT last_used_at FROM ep_api_keys WHERE id = ?', [$adminId])[0];
        ok('last_used_at is updated on use', !empty($row['last_used_at']));
    }

    if (section('3. Revoked and expired keys')) {
        [$rid, $rtok] = mkkey(['leads' => ['read']], ['name' => 'to-revoke']);
        [$s] = http('GET', '/leads?per_page=1', $rtok);
        ok('key works before revocation', $s === 200);
        $m->rawQuery("UPDATE ep_api_keys SET status = 'revoked', revoked_at = ? WHERE id = ?", [api_now(), $rid]);
        [$s, $j] = http('GET', '/leads?per_page=1', $rtok);
        ok('revoked key rejected (401/403)', in_array($s, [401, 403], true), "got $s " . code_of($j));
        [, $etok] = mkkey(['leads' => ['read']], ['name' => 'expired', 'expires_at' => api_dt(time() - 3600)]);
        [$s, $j] = http('GET', '/leads?per_page=1', $etok);
        ok('expired key rejected (401/403)', in_array($s, [401, 403], true), "got $s " . code_of($j));
        [, $ftok] = mkkey(['leads' => ['read']], ['name' => 'future', 'expires_at' => api_dt(time() + 86400)]);
        [$s] = http('GET', '/leads?per_page=1', $ftok);
        ok('key that has not expired yet still works', $s === 200);
        [$s, $j] = http('GET', '/leads?per_page=1', substr($rtok, 0, 17) . str_repeat('1', 64));
        ok('revoked key + WRONG secret does not reveal its status', $s === 401 && stripos(json_encode($j), 'revoked') === false);
    }

    if (section('4. Permission enforcement')) {
        [, $ro] = mkkey(['leads' => ['read']], ['name' => 'leads-ro']);
        [, $none] = mkkey([], ['name' => 'none']);
        [$s] = http('GET', '/leads?per_page=1', $ro);
        ok('read-only key can read leads', $s === 200);
        [$s, $j] = http('POST', '/leads', $ro, lead_body('perm'));
        ok('read-only key cannot create (403)', $s === 403 && code_of($j) === 'INSUFFICIENT_PERMISSIONS', "got $s");
        [$s] = http('PATCH', '/leads/1', $ro, ['status' => 'contacted']);
        ok('read-only key cannot update (403)', $s === 403);
        [$s] = http('DELETE', '/leads/1', $ro);
        ok('read-only key cannot delete (403)', $s === 403);
        [$s] = http('GET', '/blogs', $ro);
        ok('key without blogs module -> 403', $s === 403);
        [$s] = http('GET', '/jobs', $ro);
        ok('key without jobs module -> 403', $s === 403);
        [$s] = http('GET', '/users', $ro);
        ok('key without users module -> 403', $s === 403);
        [$s] = http('GET', '/reports/summary', $ro);
        ok('key without reports module -> 403', $s === 403);
        [$s] = http('GET', '/leads?per_page=1', $none);
        ok('key with no permissions -> 403', $s === 403);
        [$s] = http('GET', '/job-applications', $ro);
        ok('applications module is separate from leads', $s === 403);
        [, $appsOnly] = mkkey(['applications' => ['read']], ['name' => 'apps-no-docs']);
        [$s, $j] = http('GET', '/job-applications/1/documents', $appsOnly);
        ok('applications:read alone cannot reach applicant documents', $s === 403 && ($j['errors']['required'] ?? '') === 'applicant_documents:read', "got $s");
        [$s] = http('GET', '/students');
        ok('unauthenticated request to any route -> 401', $s === 401);
        [$s] = http('GET', '/students', $ADMIN);
        ok('modules that do not exist (students) -> 404', $s === 404);
    }

    if (section('5. Leads CRUD')) {
        [$s, $j] = http('POST', '/leads', $ADMIN, lead_body('crud'));
        ok('create lead -> 201', $s === 201 && !empty($j['data']['id']), "got $s " . json_encode($j['errors'] ?? ''));
        $lid = (int) ($j['data']['id'] ?? 0);
        $made['leads'][] = $lid;
        [$s, $j] = http('GET', "/leads/$lid", $ADMIN);
        ok('read lead', $s === 200 && ($j['data']['institute_name'] ?? '') === "$TAG Inst crud");
        [$s, $j] = http('PATCH', "/leads/$lid", $ADMIN, ['status' => 'contacted', 'admin_notes' => 'called']);
        ok('update lead (PATCH)', $s === 200 && ($j['data']['status'] ?? '') === 'contacted', "got $s " . json_encode($j['errors'] ?? ''));
        [$s, $j] = http('GET', "/leads/$lid/history", $ADMIN);
        ok('history records the change', $s === 200 && count($j['data'] ?? []) >= 1);
        [$s] = http('DELETE', "/leads/$lid", $ADMIN);
        ok('delete = archive (soft delete)', in_array($s, [200, 204], true), "got $s");
        $row = $m->rawQuery('SELECT archived_at FROM ep_demo_leads WHERE id = ?', [$lid]);
        ok('row still exists with archived_at set', $row && $row[0]['archived_at'] !== null);
        [$s, $j] = http('GET', "/leads?q=$TAG%20Inst%20crud", $ADMIN);
        ok('archived lead hidden from the default list', $s === 200 && count($j['data']) === 0);
        [$s, $j] = http('POST', "/leads/$lid/restore", $ADMIN);
        ok('restore lead', $s === 200 && empty($j['data']['archived_at']), "got $s");
        [$s, $j] = http('POST', '/leads', $ADMIN, ['institute_name' => 'x']);
        ok('create with missing fields -> 422 with field errors', $s === 422 && !empty($j['errors']), "got $s");
        [$s] = http('POST', '/leads', $ADMIN, lead_body() + ['hacker_field' => 1]);
        ok('unknown field rejected (422)', $s === 422);
        [$s] = http('POST', '/leads', $ADMIN, '{bad json');
        ok('malformed JSON -> 400', $s === 400);
        [$s] = http('POST', '/leads', $ADMIN, 'a=b', ['Content-Type' => 'application/x-www-form-urlencoded']);
        ok('non-JSON content type -> 415', $s === 415, "got $s");
        [$s] = http('GET', '/leads/99999999', $ADMIN);
        ok('missing lead -> 404', $s === 404);
        [$s] = http('PATCH', '/leads/99999999', $ADMIN, ['status' => 'contacted']);
        ok('update of a missing lead -> 404', $s === 404);
        [$s] = http('PATCH', "/leads/$lid", $ADMIN, ['status' => 'not-a-status']);
        ok('invalid status value -> 422', $s === 422, "got $s");
        [$s] = http('POST', '/leads', $ADMIN, str_repeat('x', 1200000));
        ok('oversized body -> 413', $s === 413, "got $s");
        [$s] = http('PUT', '/leads', $ADMIN);
        ok('wrong method on a collection -> 405', $s === 405, "got $s");
    }

    if (section('6. Blog APIs')) {
        [$s, $j] = http('POST', '/blogs', $ADMIN, ['title' => "$TAG Blog", 'content' => '<p>Hello</p><script>alert(1)</script><img src=x onerror=alert(2)>', 'category' => 'Tests']);
        ok('create blog -> 201', $s === 201 && !empty($j['data']['id']), "got $s " . json_encode($j['errors'] ?? ''));
        $bid = (int) ($j['data']['id'] ?? 0);
        $made['blogs'][] = $bid;
        $slug = (string) ($j['data']['slug'] ?? '');
        [$s, $j] = http('GET', "/blogs/$bid?include_content=1", $ADMIN);
        $content = json_encode($j['data'] ?? []);
        ok('script tags and event handlers are stripped from stored HTML', $s === 200 && stripos($content, '<script') === false && stripos($content, 'onerror') === false);
        [$s, $j] = http('GET', "/blogs/slug/$slug", $ADMIN);
        ok('read by slug', $s === 200 && (int) ($j['data']['id'] ?? 0) === $bid);
        [$s, $j] = http('GET', '/blogs/published?per_page=100', $ADMIN);
        ok('draft is not in the published list', $s === 200 && !in_array($bid, array_column($j['data'] ?? [], 'id'), true));
        [$s] = http('POST', "/blogs/$bid/publish", $ADMIN);
        ok('publish', $s === 200, "got $s");
        [, $j] = http('GET', '/blogs/published?per_page=100', $ADMIN);
        ok('published blog appears in the published list', in_array($bid, array_column($j['data'] ?? [], 'id'), true));
        [$s, $j] = http('PATCH', "/blogs/$bid", $ADMIN, ['title' => "$TAG Blog v2"]);
        ok('update blog', $s === 200 && ($j['data']['title'] ?? '') === "$TAG Blog v2");
        [$s] = http('POST', "/blogs/$bid/unpublish", $ADMIN);
        ok('unpublish', $s === 200);
        [$s] = http('GET', '/blogs/categories', $ADMIN);
        ok('categories endpoint', $s === 200);
        [$s] = http('POST', '/blogs', $ADMIN, ['title' => 'no content']);
        ok('create without content -> 422', $s === 422);
        [$s, $j] = http('DELETE', "/blogs/$bid", $ADMIN);
        ok('DELETE archives by default (soft delete, 200)', $s === 200 && ($j['data']['status'] ?? '') === 'archived', "got $s");
        [$s] = http('GET', "/blogs/$bid", $ADMIN);
        ok('archived blog is still retrievable', $s === 200);
        [$s] = http('DELETE', "/blogs/$bid?permanent=1", $ADMIN);
        ok('DELETE ?permanent=1 removes it (204)', $s === 204, "got $s");
        [$s] = http('GET', "/blogs/$bid", $ADMIN);
        ok('permanently deleted blog -> 404', $s === 404);
    }

    if (section('7. Job APIs')) {
        [$s, $j] = http('POST', '/jobs', $ADMIN, ['title' => "$TAG Job", 'department' => 'Tests', 'description' => 'Desc']);
        ok('create job -> 201', $s === 201 && !empty($j['data']['id']), "got $s " . json_encode($j['errors'] ?? ''));
        $jid = (int) ($j['data']['id'] ?? 0);
        $made['jobs'][] = $jid;
        $testJob = $jid;
        [$s, $j] = http('GET', "/jobs/$jid", $ADMIN);
        ok('read job', $s === 200 && ($j['data']['title'] ?? '') === "$TAG Job");
        [$s, $j] = http('PATCH', "/jobs/$jid", $ADMIN, ['location' => 'Lahore']);
        ok('update job', $s === 200 && ($j['data']['location'] ?? '') === 'Lahore');
        [$s] = http('POST', "/jobs/$jid/publish", $ADMIN);
        ok('publish job', $s === 200, "got $s");
        [$s] = http('POST', "/jobs/$jid/close", $ADMIN);
        ok('close job', $s === 200, "got $s");
        [$s] = http('POST', "/jobs/$jid/unpublish", $ADMIN);
        ok('unpublish job', $s === 200, "got $s");
        [$s] = http('POST', '/jobs', $ADMIN, ['department' => 'x']);
        ok('create job without title -> 422', $s === 422);
        [$s] = http('POST', '/jobs', $ADMIN, ['title' => "$TAG x", 'salary_min' => 'abc']);
        ok('non-numeric salary -> 422', $s === 422, "got $s");
        [$s] = http('GET', '/jobs/99999999', $ADMIN);
        ok('missing job -> 404', $s === 404);
    }

    if (section('8. Application APIs')) {
        $jid = $testJob;
        if ($jid === 0) {
            [, $jj] = http('POST', '/jobs', $ADMIN, ['title' => "$TAG Job B"]);
            $jid = (int) ($jj['data']['id'] ?? 0);
            $made['jobs'][] = $jid;
        }
        [$s, $j] = http('POST', '/job-applications', $ADMIN, ['job_id' => $jid, 'full_name' => "$TAG Applicant", 'email' => 'zzt@example.com', 'city' => 'Lahore']);
        ok('create application -> 201', $s === 201 && !empty($j['data']['id']), "got $s " . json_encode($j['errors'] ?? ''));
        $aid = (int) ($j['data']['id'] ?? 0);
        $made['apps'][] = $aid;
        [$s, $j] = http('GET', "/job-applications/$aid", $ADMIN);
        ok('read application via /job-applications', $s === 200 && ($j['data']['full_name'] ?? '') === "$TAG Applicant");
        ok('detail without the documents scope has no document metadata', $s === 200 && !array_key_exists('documents', $j['data'] ?? []));
        [$s] = http('GET', "/applications/$aid", $ADMIN);
        ok('/applications alias also works', $s === 200);
        [$s, $j] = http('PATCH', "/job-applications/$aid", $ADMIN, ['status' => 'shortlisted', 'admin_notes' => 'good']);
        ok('update status', $s === 200 && strcasecmp((string) ($j['data']['status'] ?? ''), 'shortlisted') === 0, "got $s " . json_encode($j['errors'] ?? ''));
        [$s, $j] = http('GET', "/job-applications?job_id=$jid", $ADMIN);
        ok('filter by job_id', $s === 200 && in_array($aid, array_column($j['data'] ?? [], 'id'), true));
        [$s, $j] = http('GET', "/jobs/$jid/applications", $ADMIN);
        ok('applications for a job', $s === 200 && in_array($aid, array_column($j['data'] ?? [], 'id'), true));
        [$s] = http('POST', '/job-applications', $ADMIN, ['job_id' => 99999999, 'full_name' => 'x', 'email' => 'a@b.co']);
        ok('apply to a missing job -> 404/422', in_array($s, [404, 422], true), "got $s");
        [$s] = http('POST', '/job-applications', $ADMIN, ['job_id' => $jid, 'full_name' => 'x', 'email' => 'not-an-email']);
        ok('invalid email -> 422', $s === 422);
        [$s] = http('PATCH', "/job-applications/$aid", $ADMIN, ['status' => 'bogus']);
        ok('invalid status -> 422', $s === 422);
        [$s] = http('GET', '/job-applications/99999999', $ADMIN);
        ok('missing application -> 404', $s === 404);
        [$s] = http('DELETE', "/job-applications/$aid", $ADMIN);
        ok('applications cannot be deleted through the API (404/405)', in_array($s, [404, 405], true), "got $s");
        [, $docKey] = mkkey(['applications' => ['read'], 'applicant_documents' => ['read']], ['name' => 'docs']);
        [$s] = http('GET', "/job-applications/$aid/documents", $docKey);
        ok('document metadata allowed with applicant_documents:read', $s === 200, "got $s");
        [$s, $j] = http('GET', "/job-applications/$aid", $docKey);
        ok('detail includes documents only with that scope', $s === 200 && array_key_exists('documents', $j['data'] ?? []));
    }

    if (section('9. Pagination')) {
        for ($i = 1; $i <= 5; $i++) {
            [, $j] = http('POST', '/leads', $ADMIN, lead_body("pg$i"));
            $made['leads'][] = (int) ($j['data']['id'] ?? 0);
        }
        [$s, $j] = http('GET', "/leads?q=$TAG%20Inst%20pg&per_page=2&page=1&sort=institute_name&order=asc", $ADMIN);
        ok('per_page respected', $s === 200 && count($j['data']) === 2 && (int) $j['meta']['per_page'] === 2);
        ok('meta has correct total / total_pages', (int) $j['meta']['total'] === 5 && (int) $j['meta']['total_pages'] === 3, json_encode($j['meta'] ?? ''));
        $p1 = array_column($j['data'], 'id');
        [, $j] = http('GET', "/leads?q=$TAG%20Inst%20pg&per_page=2&page=2&sort=institute_name&order=asc", $ADMIN);
        ok('page 2 differs from page 1', array_intersect($p1, array_column($j['data'], 'id')) === []);
        [$s, $j] = http('GET', "/leads?q=$TAG%20Inst%20pg&per_page=2&page=99", $ADMIN);
        ok('page past the end -> empty list, not an error', $s === 200 && $j['data'] === []);
        [$s, $j] = http('GET', '/leads?per_page=100000', $ADMIN);
        ok('per_page is capped (<= 100)', $s === 200 && (int) $j['meta']['per_page'] <= 100, 'per_page=' . ($j['meta']['per_page'] ?? '?'));
        [$s, $j] = http('GET', '/leads?per_page=-5&page=-3', $ADMIN);
        ok('negative paging values are sanitised', $s === 200 && (int) $j['meta']['page'] >= 1 && (int) $j['meta']['per_page'] >= 1);
        [$s] = http('GET', '/leads?per_page=abc&page=xyz', $ADMIN);
        ok('non-numeric paging values are sanitised', $s === 200);
    }

    if (section('10. Search and filtering')) {
        [, $j] = http('POST', '/leads', $ADMIN, lead_body('findme') + ['status' => 'contacted', 'source' => 'tests']);
        $fid = (int) ($j['data']['id'] ?? 0);
        $made['leads'][] = $fid;
        [, $j2] = http('POST', '/leads', $ADMIN, lead_body('findme2'));
        $made['leads'][] = (int) ($j2['data']['id'] ?? 0);
        [$s, $j] = http('GET', "/leads?q=$TAG%20Inst%20findme", $ADMIN);
        ok('search finds the record', $s === 200 && in_array($fid, array_column($j['data'], 'id'), true));
        [, $j] = http('GET', '/leads?q=zzzz_no_such_text_' . $TAG, $ADMIN);
        ok('search with no match -> empty', $j['data'] === [] && (int) $j['meta']['total'] === 0);
        [, $j] = http('GET', "/leads?q=$TAG&status=contacted&per_page=100", $ADMIN);
        $statuses = array_values(array_unique(array_column($j['data'], 'status')));
        ok('status filter returns only that status', $statuses === ['contacted'] && in_array($fid, array_column($j['data'], 'id'), true), json_encode($statuses));
        [, $j] = http('GET', "/leads?q=$TAG&source=tests&per_page=100", $ADMIN);
        ok('source filter', in_array($fid, array_column($j['data'], 'id'), true));
        [, $j] = http('GET', "/leads?q=$TAG&per_page=100&sort=institute_name&order=desc", $ADMIN);
        $names = array_column($j['data'], 'institute_name');
        $sorted = $names;
        rsort($sorted);
        ok('sort institute_name order=desc', $names === $sorted && count($names) > 1, json_encode(array_slice($names, 0, 4)));
        [$s] = http('GET', '/leads?sort=secret_hash', $ADMIN);
        ok('sorting by a non-whitelisted column is refused (400/422), never passed to SQL', in_array($s, [400, 422], true), "got $s");
        [$s] = http('GET', '/leads?created_from=not-a-date', $ADMIN);
        ok('malformed date filter is handled (200 or 422, never 5xx)', in_array($s, [200, 422], true), "got $s");
        [, $j] = http('GET', '/leads?created_from=2999-01-01', $ADMIN);
        ok('date filter in the future -> empty', $j['data'] === []);
        [$s] = http('GET', '/jobs?status=Draft&per_page=100', $ADMIN);
        ok('jobs status filter', $s === 200);
        [$s] = http('GET', '/blogs?q=' . $TAG, $ADMIN);
        ok('blogs search', $s === 200);
    }

    if (section('11. SQL injection resistance')) {
        $payloads = ["' OR '1'='1", "'; DROP TABLE ep_api_keys; --", '" OR ""="', '1) UNION SELECT secret_hash,2,3 FROM ep_api_keys -- ', "%' OR 1=1 -- ", '\\'];
        $bad = 0;
        $leak = 0;
        foreach (['/leads', '/blogs', '/jobs', '/job-applications'] as $ep) {
            foreach ($payloads as $pl) {
                foreach (['q', 'status', 'sort', 'order', 'city', 'department', 'category', 'source'] as $param) {
                    [$s, , , $raw] = http('GET', $ep . '?' . $param . '=' . rawurlencode($pl), $ADMIN);
                    if ($s >= 500) {
                        $bad++;
                    }
                    if (preg_match('/SQLSTATE|mysqli|You have an error in your SQL|ep_api_keys|secret_hash/i', $raw)) {
                        $leak++;
                    }
                }
            }
        }
        ok('no 5xx for any injection payload in query parameters', $bad === 0, "$bad server errors");
        ok('no SQL text, table names or hashes in any response', $leak === 0, "$leak leaks");
        [$s, $j] = http('GET', '/leads?per_page=100&q=' . rawurlencode("' OR '1'='1"), $ADMIN);
        ok("tautology in q matches nothing (' OR '1'='1)", $s === 200 && (int) $j['meta']['total'] === 0);
        [$s] = http('GET', '/leads/' . rawurlencode('1 OR 1=1'), $ADMIN);
        ok('injection in the path id -> 404', $s === 404);
        [$s] = http('GET', '/leads/1;DROP%20TABLE%20ep_demo_leads', $ADMIN);
        ok('stacked statement in the path -> 404', $s === 404, "got $s");
        $evil = "$TAG x'); DROP TABLE ep_demo_leads; -- \"quote\" \\ back";
        [$s, $j] = http('POST', '/leads', $ADMIN, ['institute_name' => $evil, 'contact_name' => "O'Brien", 'whatsapp_full' => '+923001234567']);
        $eid = (int) ($j['data']['id'] ?? 0);
        $made['leads'][] = $eid;
        ok('hostile text in a body is accepted as plain data', $s === 201, "got $s");
        [, $j] = http('GET', "/leads/$eid", $ADMIN);
        ok('hostile text is stored and returned verbatim (bound parameters)', ($j['data']['institute_name'] ?? '') === $evil && ($j['data']['contact_name'] ?? '') === "O'Brien");
        ok('tables still exist after the attacks', (bool) $m->rawQuery('SHOW TABLES LIKE "ep_api_keys"') && (bool) $m->rawQuery('SHOW TABLES LIKE "ep_demo_leads"'));
        [$s, , , $raw] = http('GET', '/leads', "ep_live_' OR 1=1 --_" . str_repeat('a', 64));
        ok('injection in the Bearer token -> plain 401', $s === 401 && stripos($raw, 'sql') === false);
        [$s] = http('GET', '/leads?per_page=1', $ADMIN, null, ['X-Forwarded-For' => "1.1.1.1' OR '1'='1"]);
        ok('injection in a header is harmless', $s === 200);
    }

    if (section('12. Unauthorized data access')) {
        [$s, , , $raw] = http('GET', '/users?per_page=100', $ADMIN);
        ok('users endpoint works for an authorised key', $s === 200);
        ok('no password / hash / token / session fields in users output', !preg_match('/password|pass_hash|remember|session|csrf|reset_token|secret/i', $raw));
        [$s, , , $raw] = http('GET', '/media?per_page=100', $ADMIN);
        ok('media output has no private careers uploads or server paths', $s === 200 && stripos($raw, 'uploads/careers') === false && !preg_match('#[A-Za-z]:\\\\|/home/|xampp#i', $raw));
        [, , , $raw] = http('GET', '/leads?per_page=100', $ADMIN);
        ok('responses never contain key material', !preg_match('/secret_hash|ep_live_/', $raw));
        [$s, $j] = http('GET', '/job-applications?per_page=100', $ADMIN);
        ok('application list carries no private file paths', $s === 200 && !preg_match('#uploads/careers|[A-Za-z]:\\\\#i', json_encode($j)));
        [, $keyA] = mkkey(['leads' => ['create']], ['name' => 'tenantA']);
        [, $keyB] = mkkey(['leads' => ['create']], ['name' => 'tenantB']);
        $idem = ['Idempotency-Key' => 'zzt-' . $TAG . '-shared'];
        [, $j1] = http('POST', '/leads', $keyA, lead_body('idemA'), $idem);
        $made['leads'][] = (int) ($j1['data']['id'] ?? 0);
        [$s2, $j2, $h2] = http('POST', '/leads', $keyB, lead_body('idemB'), $idem);
        $made['leads'][] = (int) ($j2['data']['id'] ?? 0);
        ok("another key cannot replay my idempotent response", $s2 === 201 && !isset($h2['idempotency-replayed']) && ($j1['data']['id'] ?? 1) !== ($j2['data']['id'] ?? 1));
        [$s] = http('GET', '/job-applications/1/documents/resume', $keyA);
        ok('create-only key cannot download applicant files (403)', $s === 403);
        [$s] = http('GET', '/..%2f..%2fincludes%2fcms.php', $ADMIN);
        ok('path traversal -> 404', $s === 404);
        [$s, , , $raw] = http('GET', '/job-applications/1/documents/custom?field=../../../../etc/passwd&index=0', $ADMIN);
        ok('traversal in the download field serves nothing', $s !== 200 && stripos($raw, 'root:') === false, "got $s");
        [, , $h] = http('GET', '/leads?per_page=1', $ADMIN, null, ['Origin' => 'https://evil.example']);
        ok('no Access-Control-Allow-Origin header', !isset($h['access-control-allow-origin']));
        ok('responses are not cacheable (no-store)', stripos($h['cache-control'] ?? '', 'no-store') !== false);
    }

    if (section('13. Rate limiting')) {
        [, $rtok] = mkkey(['leads' => ['read']], ['name' => 'rate', 'rate' => 5]);
        $codes = [];
        $last = [0, null, []];
        for ($i = 0; $i < 8; $i++) {
            $last = http('GET', '/leads?per_page=1', $rtok);
            $codes[] = $last[0];
        }
        ok('first 5 requests within the limit succeed', array_slice($codes, 0, 5) === [200, 200, 200, 200, 200], implode(',', $codes));
        ok('requests over the limit -> 429', in_array(429, array_slice($codes, 5), true), implode(',', $codes));
        ok('429 carries Retry-After and an error code', ($last[2]['retry-after'] ?? '') !== '' && code_of($last[1]) !== '', code_of($last[1]));
        [, , $h] = http('GET', '/leads?per_page=1', $ADMIN);
        ok('X-RateLimit-* headers present', isset($h['x-ratelimit-limit']) && isset($h['x-ratelimit-remaining']));
        [$s] = http('GET', '/leads?per_page=1', $ADMIN);
        ok('limits are per key (another key is unaffected)', $s === 200);
    }

    if (section('14. Webhooks')) {
        $recv['log'] = sys_get_temp_dir() . DIRECTORY_SEPARATOR . "zzt_recv_$TAG.log";
        $recv['mode'] = sys_get_temp_dir() . DIRECTORY_SEPARATOR . "zzt_mode_$TAG.txt";
        $port = 18000 + random_int(100, 900);
        recv_reset('200');
        $env = array_merge(getenv(), ['RECV_LOG' => $recv['log'], 'RECV_MODE' => $recv['mode']]);
        $recv['proc'] = start_receiver($port, $env);
        for ($i = 0; $i < 30; $i++) {
            if (@fsockopen('127.0.0.1', $port, $e1, $e2, 0.2)) {
                break;
            }
            usleep(200000);
        }
        $secret = 'whsec_' . bin2hex(random_bytes(16));
        $hid = (int) $m->insert('ep_webhooks', ['name' => "$TAG hook", 'url' => "http://127.0.0.1:$port/hook", 'secret' => $secret,
            'events' => json_encode(['lead.created']), 'is_active' => 1, 'max_attempts' => 3, 'timeout_seconds' => 5, 'backoff_seconds' => 30]);
        $made['hooks'][] = $hid;

        // --- delivery
        [, $j] = http('POST', '/leads', $ADMIN, lead_body('wh1'));
        $L1 = (int) ($j['data']['id'] ?? 0);
        $made['leads'][] = $L1;
        $ev = $m->rawQuery("SELECT * FROM ep_webhook_events WHERE event_type = 'lead.created' AND resource_id = ?", [$L1]);
        ok('creating a lead through the API queues exactly one outbox event', count($ev) === 1);
        $d = delivery_for($hid, $L1);
        ok('lead create did not call the endpoint inline (delivery pending, nothing received)', $d !== null && $d['status'] === 'pending' && recv_lines() === []);
        ep_webhook_run_due();
        $got = recv_lines();
        ok('worker delivers to the endpoint', count($got) === 1);
        $r = $got[0] ?? ['headers' => [], 'body' => ''];
        $sig = (string) ($r['headers']['HTTP_X_EDUPORTAL_SIGNATURE'] ?? '');
        preg_match('/t=(\d+),v1=([0-9a-f]{64})/', $sig, $mm);
        ok('signature header t=<ts>,v1=<hmac> present', count($mm) === 3, $sig);
        ok('HMAC-SHA256 signature verifies with the secret', count($mm) === 3 && hash_equals(ep_webhook_signature($secret, (int) $mm[1], $r['body']), $sig));
        ok('a wrong secret does NOT verify', count($mm) === 3 && !hash_equals(ep_webhook_signature('wrong-secret', (int) $mm[1], $r['body']), $sig));
        ok('timestamp is fresh (receivers can reject replays)', count($mm) === 3 && abs(time() - (int) $mm[1]) < 120);
        $pl = json_decode($r['body'], true);
        ok('payload has id, type and the record', ($pl['type'] ?? '') === 'lead.created' && !empty($pl['id']) && (int) ($pl['data']['id'] ?? 0) === $L1);
        $d = delivery_for($hid, $L1);
        ok('delivery marked success with response code 200', $d !== null && $d['status'] === 'success' && (int) $d['response_code'] === 200);

        // --- duplicate protection
        recv_reset('200');
        ep_webhook_run_due();
        ep_webhook_run_due();
        ok('a delivered event is never sent again', recv_lines() === []);
        try {
            $m->rawQuery('INSERT INTO ep_webhook_deliveries (webhook_id, event_pk, event_id, event_type) VALUES (?, ?, ?, ?)', [$hid, (int) $d['event_pk'], 'dup', 'lead.created']);
        } catch (Throwable $e) {
            // expected: unique key
        }
        $cnt = (int) $m->rawQuery('SELECT COUNT(*) AS c FROM ep_webhook_deliveries WHERE webhook_id = ? AND event_pk = ?', [$hid, (int) $d['event_pk']])[0]['c'];
        ok('database allows only one delivery per webhook + event (unique key)', $cnt === 1, "rows=$cnt");
        $idem = ['Idempotency-Key' => "zzt-$TAG-wh-dup"];
        [, $j1] = http('POST', '/leads', $ADMIN, lead_body('wh2'), $idem);
        $L2 = (int) ($j1['data']['id'] ?? 0);
        $made['leads'][] = $L2;
        [$s2, , $h2] = http('POST', '/leads', $ADMIN, lead_body('wh2'), $idem);
        $evCnt = (int) $m->rawQuery("SELECT COUNT(*) AS c FROM ep_webhook_events WHERE event_type = 'lead.created' AND resource_id = ?", [$L2])[0]['c'];
        ok('retried POST with the same Idempotency-Key replays and emits only ONE event', $s2 === 201 && ($h2['idempotency-replayed'] ?? '') === 'true' && $evCnt === 1, "events=$evCnt");
        ep_webhook_run_due();

        // --- retries
        recv_reset('500');
        [, $j] = http('POST', '/leads', $ADMIN, lead_body('wh3'));
        $L3 = (int) ($j['data']['id'] ?? 0);
        $made['leads'][] = $L3;
        ep_webhook_run_due();
        $d3 = delivery_for($hid, $L3);
        ok('endpoint answering 500 -> retrying, attempts=1', $d3 !== null && $d3['status'] === 'retrying' && (int) $d3['attempts'] === 1, ($d3['status'] ?? '?') . '/' . ($d3['attempts'] ?? '?'));
        ok('next attempt is scheduled in the future (backoff)', $d3 !== null && api_epoch($d3['next_attempt_at']) > time());
        $first = recv_lines();
        $firstId = json_decode($first[0]['body'] ?? '{}', true)['id'] ?? '';
        $m->rawQuery('UPDATE ep_webhook_deliveries SET next_attempt_at = ? WHERE id = ?', [api_dt(time() - 5), $d3['id']]);
        recv_reset('200');
        ep_webhook_run_due();
        $d3b = delivery_for($hid, $L3);
        $second = recv_lines();
        ok('retry succeeds once the endpoint recovers (attempts=2)', $d3b['status'] === 'success' && (int) $d3b['attempts'] === 2, $d3b['status'] . '/' . $d3b['attempts']);
        ok('retry re-sends the SAME event id (receivers can de-duplicate)', $firstId !== '' && (json_decode($second[0]['body'] ?? '{}', true)['id'] ?? '') === $firstId);

        // --- dead letter
        recv_reset('500');
        [, $j] = http('POST', '/leads', $ADMIN, lead_body('wh4'));
        $L4 = (int) ($j['data']['id'] ?? 0);
        $made['leads'][] = $L4;
        for ($i = 0; $i < 4; $i++) {
            ep_webhook_run_due();
            $m->rawQuery("UPDATE ep_webhook_deliveries SET next_attempt_at = ? WHERE status = 'retrying' AND webhook_id = ?", [api_dt(time() - 5), $hid]);
        }
        $d4 = delivery_for($hid, $L4);
        ok('after max_attempts the delivery is dead-lettered (failed)', $d4 !== null && $d4['status'] === 'failed' && (int) $d4['attempts'] === 3, ($d4['status'] ?? '?') . '/' . ($d4['attempts'] ?? '?'));
        $n = count(recv_lines());
        ep_webhook_run_due();
        ok('failed deliveries are not retried automatically', count(recv_lines()) === $n);

        // --- routing
        recv_reset('200');
        $m->rawQuery('UPDATE ep_webhooks SET is_active = 0 WHERE id = ?', [$hid]);
        [, $j] = http('POST', '/leads', $ADMIN, lead_body('wh5'));
        $L5 = (int) ($j['data']['id'] ?? 0);
        $made['leads'][] = $L5;
        ok('inactive webhook receives nothing', delivery_for($hid, $L5) === null);
        $m->rawQuery('UPDATE ep_webhooks SET is_active = 1 WHERE id = ?', [$hid]);
        http('PATCH', "/leads/$L5", $ADMIN, ['status' => 'contacted']);
        ok('events the webhook is not subscribed to (lead.updated) are not queued for it', delivery_for($hid, $L5, 'lead.updated') === null);

        // --- SSRF guard
        // (ep_webhook_check_url deliberately allows http/internal hosts in the local env so this
        // receiver works; production blocking is the IP classifier below, tested directly.)
        $internal = ['127.0.0.1', '127.1.2.3', '10.0.0.1', '172.16.0.1', '172.31.255.255', '192.168.1.1', '169.254.169.254', '100.64.0.1',
            '100.100.100.200', '0.0.0.0', '0.1.2.3', '192.0.0.1', '192.0.2.1', '198.18.0.1', '198.51.100.1', '203.0.113.1', '224.0.0.1',
            '239.255.255.255', '240.0.0.1', '255.255.255.255', '::', '::1', 'fe80::1', 'fc00::1', 'fd00::1', 'fd00:ec2::254',
            '::ffff:127.0.0.1', '::ffff:7f00:1', '::ffff:10.0.0.1', '::ffff:a9fe:a9fe', '64:ff9b::7f00:1', '64:ff9b::a9fe:a9fe',
            '2002:7f00:1::', '2002:a9fe:a9fe::', 'ff02::1', '2001:db8::1', '100::1', '2001::1', '::127.0.0.1', '::10.0.0.1', '[::1]', 'not-an-ip', ''];
        $badIps = array_filter($internal, function ($ip) { return !ep_webhook_ip_is_internal($ip); });
        ok('every private / loopback / link-local / CGNAT / metadata / multicast / mapped / NAT64 / 6to4 address is blocked', $badIps === [], implode(',', $badIps));
        $public = ['8.8.8.8', '1.1.1.1', '104.16.0.1', '172.32.0.1', '100.128.0.1', '2606:4700:4700::1111', '2a00:1450:4001:80b::200e'];
        $wrong = array_filter($public, function ($ip) { return ep_webhook_ip_is_internal($ip); });
        ok('public IPv4 / IPv6 addresses are NOT blocked', $wrong === [], implode(',', $wrong));
        // redirects must never be followed (a 302 to an internal host is the classic SSRF bounce)
        recv_reset('302');
        [, $j] = http('POST', '/leads', $ADMIN, lead_body('wh-redirect'));
        $LR = (int) ($j['data']['id'] ?? 0);
        $made['leads'][] = $LR;
        ep_webhook_run_due();
        $dr = delivery_for($hid, $LR);
        ok('a 302 response is NOT followed (exactly one request reached the receiver)', count(recv_lines()) === 1);
        ok('a redirect counts as a failed attempt (retrying)', $dr !== null && $dr['status'] === 'retrying' && (int) $dr['response_code'] === 302, json_encode($dr['response_code'] ?? null));
        $chk = ep_webhook_check_url('ftp://example.com/x');
        ok('non-http(s) scheme is rejected', is_array($chk) && !empty($chk[0]));
    }

    if (section('15. Webhook worker')) {
        $tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR;
        $env = array_merge(getenv(), ['APP_ENV' => 'local']);
        $mk = function (string $name) use ($tmp, $TAG, $env, &$recv) {
            $log = $tmp . "zzt_{$name}_$TAG.log";
            $mode = $tmp . "zzt_{$name}_$TAG.mode";
            file_put_contents($mode, '200');
            @unlink($log);
            $port = 19000 + random_int(0, 900);
            $proc = start_receiver($port, $env + ['RECV_LOG' => $log, 'RECV_MODE' => $mode]);
            $recv['extra'][] = [$proc, $log, $mode];
            for ($i = 0; $i < 40; $i++) {
                $f = @fsockopen('127.0.0.1', $port, $e1, $e2, 0.2);
                if ($f) { fclose($f); break; }
                usleep(150000);
            }
            return [$port, $log, $mode];
        };
        $lines = function (string $log) {
            $o = [];
            foreach (@file($log, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $l) { $o[] = json_decode($l, true); }
            return $o;
        };
        $hook = function (string $name, int $port, array $o = []) use ($m, &$made, $TAG) {
            $id = (int) $m->insert('ep_webhooks', ['name' => "$TAG $name", 'url' => "http://127.0.0.1:$port/h", 'secret' => 'whsec_' . bin2hex(random_bytes(8)),
                'events' => json_encode(['lead.created']), 'is_active' => 1, 'max_attempts' => $o['max'] ?? 6, 'timeout_seconds' => $o['timeout'] ?? 5, 'backoff_seconds' => 30]);
            $made['hooks'][] = $id;
            return $id;
        };
        $leadRow = function () use ($ADMIN, &$made) {
            [, $j] = http('POST', '/leads', $ADMIN, lead_body('worker'));
            $id = (int) ($j['data']['id'] ?? 0);
            $made['leads'][] = $id;
            return $id;
        };

        // --- cron entry point
        $url = preg_replace('#/api/v1$#', '', $BASE) . '/scripts/webhook-worker.php';
        [$s] = http('GET', $url);
        ok('worker script is not runnable over HTTP (403/404)', in_array($s, [403, 404], true), "got $s");
        $out = [];
        exec('"' . PHP_BINARY . '" "' . dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'scripts' . DIRECTORY_SEPARATOR . 'webhook-worker.php"', $out, $rc);
        putenv('APP_ENV=local');
        ok('worker CLI run exits 0 and reports a count', $rc === 0 && preg_match('/delivered\/attempted: \d+/', implode("\n", $out)) === 1, implode(' | ', $out));

        // --- isolation + fairness: a hung endpoint with a deep OLD backlog must not starve a healthy one
        [$pSlow, $logSlow, $modeSlow] = $mk('slow');
        [$pOk, $logOk, $modeOk] = $mk('ok');
        file_put_contents($modeSlow, 'sleep:6');
        $lead = $leadRow();
        $hSlow = $hook('slow', $pSlow, ['timeout' => 3]);
        for ($i = 0; $i < 7; $i++) { ep_webhook_emit('lead.created', $lead); }
        $m->rawQuery('UPDATE ep_webhook_deliveries SET next_attempt_at = ? WHERE webhook_id = ?', [api_dt(time() - 600), $hSlow]);
        $hOk = $hook('ok', $pOk);
        $evs = $m->rawQuery('SELECT id, event_id, event_type FROM ep_webhook_events WHERE resource_id = ? AND event_type = ? ORDER BY id DESC LIMIT 3', [$lead, 'lead.created']);
        foreach ($evs as $e) {
            $m->rawQuery("INSERT IGNORE INTO ep_webhook_deliveries (webhook_id, event_pk, event_id, event_type, status, next_attempt_at) VALUES (?, ?, ?, ?, 'pending', ?)", [$hOk, $e['id'], $e['event_id'], $e['event_type'], api_now()]);
        }
        $t0 = microtime(true);
        ep_webhook_run_due(100, 30);
        $el = microtime(true) - $t0;
        $okDone = (int) $m->rawQuery("SELECT COUNT(*) AS c FROM ep_webhook_deliveries WHERE webhook_id = ? AND status = 'success'", [$hOk])[0]['c'];
        $slowRows = $m->rawQuery('SELECT * FROM ep_webhook_deliveries WHERE webhook_id = ?', [$hSlow]);
        $slowTried = count(array_filter($slowRows, function ($r) { return (int) $r['attempts'] > 0; }));
        $slowQueued = count(array_filter($slowRows, function ($r) { return (int) $r['attempts'] === 0; }));
        ok('healthy webhook is fully delivered even though a hung one has a 7-event older backlog', $okDone === 3, "delivered=$okDone");
        ok('hung endpoint is abandoned for the run after 2 consecutive failures', $slowTried <= 2 && $slowQueued >= 5, "tried=$slowTried queued=$slowQueued");
        ok('the run did not wait on every queued event of the hung endpoint (2 timeouts, not 7)', $el < 12, round($el, 1) . 's');
        $tr = array_values(array_filter($slowRows, function ($r) { return (int) $r['attempts'] > 0; }))[0] ?? null;
        ok('timeout is logged: error text present, no response code, duration about the 3s timeout', $tr !== null && $tr['error'] !== null && $tr['error'] !== '' && $tr['response_code'] === null && (int) $tr['duration_ms'] >= 2800 && (int) $tr['duration_ms'] < 5000, json_encode($tr ? [$tr['error'], $tr['duration_ms']] : null));
        ok('timed-out delivery is scheduled for retry', $tr !== null && $tr['status'] === 'retrying');
        $m->rawQuery('UPDATE ep_webhooks SET is_active = 0 WHERE id IN (?, ?)', [$hSlow, $hOk]);

        // --- concurrency: 3 workers at once -> every event delivered exactly once
        [$pC, $logC, $modeC] = $mk('conc');
        $leadC = $leadRow();
        $hC = $hook('conc', $pC);
        $m->rawQuery('UPDATE ep_webhook_deliveries SET status = "failed" WHERE webhook_id <> ? AND status IN ("pending","retrying","sending")', [$hC]);
        for ($i = 0; $i < 24; $i++) { ep_webhook_emit('lead.created', $leadC); }
        $procs = [];
        for ($i = 0; $i < 3; $i++) {
            $procs[] = proc_open([PHP_BINARY, dirname(__DIR__, 2) . '/scripts/webhook-worker.php'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pp, null, $env);
        }
        foreach ($procs as $pr) { proc_close($pr); }
        for ($i = 0; $i < 5; $i++) { ep_webhook_run_due(100, 20); }   // mop up anything a racing worker skipped
        $got = $lines($logC);
        $ids = array_map(function ($r) { return json_decode($r['body'], true)['id'] ?? ''; }, $got);
        $dl = $m->rawQuery('SELECT status, attempts FROM ep_webhook_deliveries WHERE webhook_id = ?', [$hC]);
        ok('24 events queued, 24 delivered (nothing lost)', count($got) === 24 && count($dl) === 24, 'received=' . count($got) . ' rows=' . count($dl));
        ok('no event delivered twice across 3 concurrent workers', count(array_unique($ids)) === count($ids), count($ids) . ' requests, ' . count(array_unique($ids)) . ' unique');
        ok('every delivery row is success with exactly 1 attempt', count(array_filter($dl, function ($r) { return $r['status'] === 'success' && (int) $r['attempts'] === 1; })) === 24);

        // --- crash recovery: a worker that died mid-send leaves status=sending; the lock expires and another run takes over
        $m->rawQuery('UPDATE ep_webhooks SET is_active = 0 WHERE id = ?', [$hC]);
        $leadR = $leadRow();
        $hR = $hook('crash', $pC);
        file_put_contents($modeC, '200');
        @unlink($logC);
        ep_webhook_emit('lead.created', $leadR);
        $dr = delivery_for($hR, $leadR);
        $m->rawQuery("UPDATE ep_webhook_deliveries SET status = 'sending', locked_until = ? WHERE id = ?", [api_dt(time() + 60), $dr['id']]);
        ep_webhook_run_due();
        ok('a delivery locked by a live worker is not stolen', count($lines($logC)) === 0);
        $m->rawQuery('UPDATE ep_webhook_deliveries SET locked_until = ? WHERE id = ?', [api_dt(time() - 5), $dr['id']]);
        ep_webhook_run_due();
        $dr = delivery_for($hR, $leadR);
        ok('an expired lock (crashed worker) is reclaimed and delivered', count($lines($logC)) === 1 && $dr['status'] === 'success');

        // --- delivery log fields
        ok('delivery log records response code, duration and timestamps', $dr['response_code'] !== null && (int) $dr['duration_ms'] >= 0 && !empty($dr['delivered_at']) && !empty($dr['last_attempt_at']));
        $m->rawQuery('UPDATE ep_webhooks SET is_active = 0 WHERE id IN (?, ?)', [$hC, $hR]);
    }

    if (section('16. Event coverage (every API write emits the right event)')) {
        $allTypes = ep_webhook_all_event_types();
        $hAll = (int) $m->insert('ep_webhooks', ['name' => "$TAG all", 'url' => 'http://127.0.0.1:1/never', 'secret' => 'whsec_x', 'events' => json_encode($allTypes),
            'is_active' => 1, 'max_attempts' => 1, 'timeout_seconds' => 1, 'backoff_seconds' => 30]);
        $made['hooks'][] = $hAll;
        $types = function (int $rid, string $prefix) use ($m, $baseline) {
            $r = $m->rawQuery('SELECT event_type FROM ep_webhook_events WHERE id > ? AND resource_id = ? AND event_type LIKE ?', [$baseline['events'], $rid, $prefix . '.%']);
            return array_column($r, 'event_type');
        };
        $expectNew = function (string $label, int $rid, string $prefix, $type, array &$seen) use ($types) {
            $now = $types($rid, $prefix);
            $diff = $now;
            foreach ($seen as $t) { $k = array_search($t, $diff, true); if ($k !== false) { unset($diff[$k]); } }
            $seen = $now;
            $want = (array) $type;
        ok($label . ' -> ' . implode(' + ', $want), array_diff($want, $diff) === [], 'new events: ' . implode(',', $diff));
        };
        // leads
        [$s, $j] = http('POST', '/leads', $ADMIN, lead_body('cov'));
        $lid = (int) ($j['data']['id'] ?? 0); $made['leads'][] = $lid; $seen = [];
        $expectNew('POST /leads', $lid, 'lead', 'lead.created', $seen);
        http('PATCH', "/leads/$lid", $ADMIN, ['status' => 'contacted']);
        $expectNew('PATCH /leads/{id}', $lid, 'lead', 'lead.updated', $seen);
        http('DELETE', "/leads/$lid", $ADMIN);
        $expectNew('DELETE /leads/{id} (archive)', $lid, 'lead', 'lead.deleted', $seen);
        http('POST', "/leads/$lid/restore", $ADMIN);
        $expectNew('POST /leads/{id}/restore', $lid, 'lead', 'lead.updated', $seen);
        // blogs
        [, $j] = http('POST', '/blogs', $ADMIN, ['title' => "$TAG CovBlog", 'content' => '<p>x</p>', 'status' => 'published']);
        $bid = (int) ($j['data']['id'] ?? 0); $made['blogs'][] = $bid; $seen = [];
        $expectNew('POST /blogs (published)', $bid, 'blog', ['blog.created', 'blog.published'], $seen);
        http('PATCH', "/blogs/$bid", $ADMIN, ['title' => "$TAG CovBlog2"]);
        $expectNew('PATCH /blogs/{id}', $bid, 'blog', 'blog.updated', $seen);
        http('POST', "/blogs/$bid/unpublish", $ADMIN);
        $expectNew('POST /blogs/{id}/unpublish', $bid, 'blog', 'blog.updated', $seen);
        http('POST', "/blogs/$bid/publish", $ADMIN);
        $expectNew('POST /blogs/{id}/publish', $bid, 'blog', 'blog.published', $seen);
        http('DELETE', "/blogs/$bid", $ADMIN);
        $expectNew('DELETE /blogs/{id} (archive)', $bid, 'blog', 'blog.updated', $seen);
        http('DELETE', "/blogs/$bid?permanent=1", $ADMIN);
        $expectNew('DELETE /blogs/{id}?permanent=1', $bid, 'blog', 'blog.deleted', $seen);
        $row = $m->rawQuery("SELECT payload FROM ep_webhook_events WHERE id > ? AND resource_id = ? AND event_type = 'blog.deleted'", [$baseline['events'], $bid]);
        $pl = json_decode($row[0]['payload'] ?? '{}', true);
        ok('blog.deleted payload carries a snapshot of the removed record', ($pl['data']['id'] ?? 0) === $bid && !empty($pl['data']['title']));
        // jobs
        [, $j] = http('POST', '/jobs', $ADMIN, ['title' => "$TAG CovJob", 'status' => 'Active']);
        $jid = (int) ($j['data']['id'] ?? 0); $made['jobs'][] = $jid; $seen = [];
        $expectNew('POST /jobs (Active)', $jid, 'job', ['job.created', 'job.published'], $seen);
        http('PATCH', "/jobs/$jid", $ADMIN, ['location' => 'X']);
        $expectNew('PATCH /jobs/{id}', $jid, 'job', 'job.updated', $seen);
        http('POST', "/jobs/$jid/close", $ADMIN);
        $expectNew('POST /jobs/{id}/close', $jid, 'job', 'job.updated', $seen);
        http('POST', "/jobs/$jid/unpublish", $ADMIN);
        $expectNew('POST /jobs/{id}/unpublish', $jid, 'job', 'job.updated', $seen);
        http('POST', "/jobs/$jid/publish", $ADMIN);
        $expectNew('POST /jobs/{id}/publish', $jid, 'job', 'job.published', $seen);
        // applications (keep the job until the application is gone)
        [, $j] = http('POST', '/job-applications', $ADMIN, ['job_id' => $jid, 'full_name' => "$TAG CovApp", 'email' => 'cov@example.com']);
        $aid = (int) ($j['data']['id'] ?? 0); $made['apps'][] = $aid; $seen = [];
        $expectNew('POST /job-applications', $aid, 'job_application', 'job_application.created', $seen);
        http('PATCH', "/job-applications/$aid", $ADMIN, ['status' => 'Shortlisted']);
        $expectNew('PATCH /job-applications/{id}', $aid, 'job_application', 'job_application.updated', $seen);
        $ev = $m->rawQuery("SELECT payload FROM ep_webhook_events WHERE id > ? AND resource_id = ? AND event_type LIKE 'job_application.%'", [$baseline['events'], $aid]);
        $leaky = array_filter($ev, function ($r) { return strpos($r['payload'], '"documents"') !== false || strpos($r['payload'], 'download_url') !== false; });
        ok('application webhook payloads never include document metadata or download links', $ev && !$leaky);
        $m->rawQuery('DELETE FROM ep_job_applications WHERE id = ?', [$aid]);
        http('DELETE', "/jobs/$jid?permanent=1", $ADMIN);
        $seen2 = [];
        $expectNew('DELETE /jobs/{id}?permanent=1', $jid, 'job', 'job.deleted', $seen2);
        // write attempts that must NOT emit
        $before = (int) $m->rawQuery('SELECT COUNT(*) AS c FROM ep_webhook_events WHERE id > ?', [$baseline['events']])[0]['c'];
        http('POST', '/leads', $ADMIN, ['institute_name' => 'x']);
        http('PATCH', '/leads/99999999', $ADMIN, ['status' => 'contacted']);
        [, $roKey] = mkkey(['leads' => ['read']], ['name' => 'cov-ro']);
        http('POST', '/leads', $roKey, lead_body('denied'));
        $after = (int) $m->rawQuery('SELECT COUNT(*) AS c FROM ep_webhook_events WHERE id > ?', [$baseline['events']])[0]['c'];
        ok('rejected writes (422 / 404 / 403) emit nothing', $before === $after, "before=$before after=$after");
        $m->rawQuery('UPDATE ep_webhooks SET is_active = 0 WHERE id = ?', [$hAll]);
    }

    if (section('17. Private applicant documents')) {
        $root = dirname(__DIR__, 2);
        $dir = $root . '/uploads/careers';
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        $rel = "uploads/careers/zzt-$TAG.pdf";
        $payload = "%PDF-1.4 zzt-test-document-$TAG";
        file_put_contents($root . '/' . $rel, $payload);
        $cleanupFiles[] = $root . '/' . $rel;
        [, $j] = http('POST', '/jobs', $ADMIN, ['title' => "$TAG DocJob"]);
        $jid = (int) ($j['data']['id'] ?? 0);
        $made['jobs'][] = $jid;
        [, $j] = http('POST', '/job-applications', $ADMIN, ['job_id' => $jid, 'full_name' => "$TAG DocApp", 'email' => 'doc@example.com']);
        $aid = (int) ($j['data']['id'] ?? 0);
        $made['apps'][] = $aid;
        $m->rawQuery("UPDATE ep_job_applications SET resume = ?, resume_original_name = 'cv.pdf', resume_mime = 'application/pdf' WHERE id = ?", [$rel, $aid]);
        [, $docKey] = mkkey(['applications' => ['read'], 'applicant_documents' => ['read']], ['name' => 'doc-ok']);
        [, $noScope] = mkkey(['applications' => ['read', 'update']], ['name' => 'doc-no-scope']);

        [$s, , $h, $raw] = http('GET', "/job-applications/$aid/documents/resume", $docKey);
        ok('key with applicant_documents:read downloads the file (200, exact bytes)', $s === 200 && $raw === $payload, "got $s");
        ok('download is an attachment, nosniff, sandboxed by CSP, not cacheable', stripos($h['content-disposition'] ?? '', 'attachment') === 0 && ($h['x-content-type-options'] ?? '') === 'nosniff' && stripos($h['content-security-policy'] ?? '', 'sandbox') !== false && stripos($h['cache-control'] ?? '', 'no-store') !== false, json_encode([$h['content-disposition'] ?? null, $h['cache-control'] ?? null]));
        [$s] = http('GET', "/job-applications/$aid/documents/resume", $noScope);
        ok('key with applications:read+update but NOT the documents scope is refused (403)', $s === 403);
        [$s] = http('GET', "/job-applications/$aid/documents/resume");
        ok('no credentials -> 401', $s === 401);
        [$s, $j] = http('GET', "/job-applications/$aid/documents", $docKey);
        ok('document listing exposes download URLs, not server paths', $s === 200 && stripos(json_encode($j), $dir) === false && stripos(json_encode($j), 'xampp') === false && strpos(json_encode($j), 'zzt-' . $TAG . '.pdf') === false);

        foreach (['uploads/careers/../../includes/cms.php' => 'dot-dot traversal', 'includes/cms.php' => 'path outside uploads/careers', 'C:/xampp/htdocs/eduportal.pk/includes/cms.php' => 'absolute path', 'uploads/careers/../careers/zzt-' . $TAG . '.pdf' => 'dot-dot inside the prefix', '/etc/passwd' => 'unix absolute path'] as $evil => $label) {
            $m->rawQuery('UPDATE ep_job_applications SET resume = ? WHERE id = ?', [$evil, $aid]);
            [$s, , , $raw] = http('GET', "/job-applications/$aid/documents/resume", $docKey);
            ok("tampered database value is never served: $label", $s === 404 && strpos($raw, '<?php') === false && strpos($raw, 'root:') === false, "got $s");
        }
        $m->rawQuery("UPDATE ep_job_applications SET resume = ?, resume_mime = 'text/html' WHERE id = ?", [$rel, $aid]);
        [$s, , $h] = http('GET', "/job-applications/$aid/documents/resume", $docKey);
        ok('even with a hostile stored MIME type the response is forced to attachment + nosniff + sandbox', $s === 200 && stripos($h['content-disposition'] ?? '', 'attachment') === 0 && ($h['x-content-type-options'] ?? '') === 'nosniff' && stripos($h['content-security-policy'] ?? '', 'sandbox') !== false);
        [$s] = http('GET', "/job-applications/$aid/documents/photo", $docKey);
        ok('missing photo -> 404, no error leak', $s === 404);
        [$s] = http('POST', "/job-applications/$aid/documents/resume", $docKey, 'x');
        ok('POST/PUT to a document URL is not allowed (404/405)', in_array($s, [404, 405], true), "got $s");
    }

    if (section('18. Permission matrix over all OpenAPI operations')) {
        $spec = json_decode(file_get_contents(dirname(__DIR__, 2) . '/api/v1/openapi.json'), true);
        $ops = [];
        foreach ($spec['paths'] as $p => $methods) {
            foreach ($methods as $verb => $op) {
                if (!in_array($verb, ['get', 'post', 'put', 'patch', 'delete'], true)) { continue; }
                $ops[] = ['m' => strtoupper($verb), 'p' => $p, 'perm' => $op['x-required-permission'] ?? null, 'also' => $op['x-also-requires'] ?? []];
            }
        }
        ok('OpenAPI file lists 56 operations', count($ops) === 56, (string) count($ops));
        $url = function (string $p) { return str_replace(['{id}', '{slug}', '{type}'], ['99999999', 'zzt-none', 'resume'], $p); };
        $send = function (array $o, ?string $tok) use ($url) {
            return http($o['m'], $url($o['p']), $tok, in_array($o['m'], ['POST', 'PUT', 'PATCH'], true) ? '{}' : null);
        };
        $all = $m->rawQuery('SELECT 1')[0] ? api_modules() : [];
        $perms = [];
        foreach ($all as $mod => $def) { $perms[$mod] = $def['actions']; }
        [, $fullKey] = mkkey($perms, ['name' => 'matrix-full', 'rate' => 5000, 'allow' => '127.0.0.1']);
        $needs = array_values(array_unique(array_filter(array_column($ops, 'perm'))));
        sort($needs);
        $bad = [];
        $m->rawQuery("DELETE FROM ep_api_logs WHERE id > ? AND outcome = 'auth_failed'", [$baseline['logs']]);
        $n = 0;
        foreach ($ops as $o) {
            if ($o['p'] === '/health' || ($n++ % 3) !== 0) { continue; }   // /health is intentionally public   // unauthenticated sample (the failed-auth throttle caps this at 30)
            [$s] = $send($o, null);
            if ($s !== 401) { $bad[] = "{$o['m']} {$o['p']} unauth=$s"; }
        }
        ok('sampled operations reject missing credentials (401)', $bad === [], implode('; ', $bad));
        $bad = [];
        foreach ($ops as $o) {
            [$s] = $send($o, $fullKey);
            if (in_array($s, [401, 403, 405], true) || $s >= 500) { $bad[] = "{$o['m']} {$o['p']} full=$s"; }
        }
        ok('a fully-permitted key is never blocked by permissions on any of the 56 operations', $bad === [], implode('; ', $bad));
        $bad = [];
        $checked = 0;
        foreach ($needs as $need) {
            [$mod, $act] = explode(':', $need);
            [, $one] = mkkey([$mod => [$act]], ['name' => "matrix-$need", 'rate' => 5000, 'allow' => '127.0.0.1']);
            foreach ($ops as $o) {
                if ($o['perm'] === null) { continue; }
                [$s, $j] = $send($o, $one);
                $checked++;
                if ($o['perm'] === $need && !$o['also']) {   // an operation that needs a second permission is never open to a key holding only one
                    if (in_array($s, [401, 403, 405], true) || $s >= 500) { $bad[] = "{$o['m']} {$o['p']} with $need=$s"; }
                } elseif ($s !== 403) {
                    $bad[] = "{$o['m']} {$o['p']} needs {$o['perm']} but key has only $need => $s";
                }
            }
        }
        ok("least privilege: a key holding exactly one permission can use only that permission's operations ($checked checks across " . count($needs) . ' permissions)', $bad === [], implode('; ', array_slice($bad, 0, 5)));
        [, $none] = mkkey([], ['name' => 'matrix-none', 'rate' => 5000]);
        $bad = [];
        foreach ($ops as $o) {
            if ($o['perm'] === null) { continue; }
            [$s] = $send($o, $none);
            if ($s !== 403) { $bad[] = "{$o['m']} {$o['p']}=$s"; }
        }
        ok('a key with no permissions is refused (403) on every protected operation', $bad === [], implode('; ', array_slice($bad, 0, 5)));
        $route = [];
        foreach ($ops as $o) { $route[$o['m'] . ' ' . $o['p']] = true; }
        ok('every protected operation declares its required permission in the spec', count(array_filter($ops, function ($o) { return $o['perm'] === null; })) <= 3, implode(', ', array_map(function ($o) { return $o['m'] . ' ' . $o['p']; }, array_filter($ops, function ($o) { return $o['perm'] === null; }))));
    }
} catch (Throwable $e) {
    $fail++;
    $failures[] = 'EXCEPTION: ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine();
    echo "\n  [FAIL] unexpected exception: " . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ")\n";
} finally {
    /* ------------------------------------------------------------ cleanup */
    if ($recv['proc']) {
        proc_terminate($recv['proc']);
        proc_close($recv['proc']);
    }
    foreach ($recv['extra'] ?? [] as [$xp, $xl, $xm]) {
        proc_terminate($xp);
        proc_close($xp);
        @unlink($xl);
        @unlink($xm);
    }
    foreach ($cleanupFiles as $cf) {
        @unlink($cf);
    }
    if ($recv['log'] !== '') {
        @unlink($recv['log']);
        @unlink($recv['mode']);
    }
    $in = function (array $ids) {
        $ids = array_values(array_filter(array_map('intval', $ids)));
        return $ids ? implode(',', $ids) : '0';
    };
    $m->rawQuery('DELETE FROM ep_webhook_events WHERE id > ?', [$baseline['events']]);
    foreach ($made['hooks'] as $h) {
        $m->rawQuery('DELETE FROM ep_webhooks WHERE id = ?', [$h]);
    }
    $m->rawQuery('DELETE FROM ep_lead_history WHERE lead_id IN (' . $in($made['leads']) . ')');
    $m->rawQuery('DELETE FROM ep_demo_leads WHERE id IN (' . $in($made['leads']) . ") OR institute_name LIKE '" . $TAG . "%'");
    $m->rawQuery('DELETE FROM ep_job_applications WHERE id IN (' . $in($made['apps']) . ") OR full_name LIKE '" . $TAG . "%'");
    $m->rawQuery('DELETE FROM ep_jobs WHERE id IN (' . $in($made['jobs']) . ") OR title LIKE '" . $TAG . "%'");
    $m->rawQuery('DELETE FROM ep_blogs WHERE id IN (' . $in($made['blogs']) . ") OR title LIKE '" . $TAG . "%'");
    $m->rawQuery('DELETE FROM ep_api_idempotency WHERE api_key_id IN (' . $in($made['keys']) . ')');
    $m->rawQuery('DELETE FROM ep_api_logs WHERE id > ?', [$baseline['logs']]);
    $m->rawQuery('DELETE FROM ep_api_keys WHERE id IN (' . $in($made['keys']) . ')');
    echo "\n--------------------------------------------\n";
    echo "Passed: $pass   Failed: $fail\n";
    foreach ($failures as $f) {
        echo "  - $f\n";
    }
}
exit($fail > 0 ? 1 : 0);
