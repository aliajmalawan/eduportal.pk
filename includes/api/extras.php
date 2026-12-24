<?php
/**
 * REST API v1 — Users (read-only), Media (read-only metadata), Reports.
 *
 *   GET /users, /users/{id}          admin users, safe fields only
 *   GET /media, /media/{id}          ep_media metadata (public URL only, never server paths)
 *   GET /reports/summary
 *   GET /reports/leads | applications | jobs | blogs | institutes
 *        ?from=YYYY-MM-DD&to=YYYY-MM-DD&group=day|week|month   (default: last 30 days, by day)
 *
 * Students, institutes (as records) and admissions do not exist in this
 * project's database, so there are no endpoints for them; "institutes" in
 * reports means the institute names captured on demo-request leads.
 */

function api_extras_routes(): array
{
    return [
        ['GET', '/users',                 'users',   'read', 'api_users_list'],
        ['GET', '/users/{id}',            'users',   'read', 'api_users_get'],
        ['GET', '/media',                 'media',   'read', 'api_media_list'],
        ['GET', '/media/{id}',            'media',   'read', 'api_media_get'],
        ['GET', '/reports/summary',       'reports', 'read', 'api_report_summary'],
        ['GET', '/reports/leads',         'reports', 'read', 'api_report_leads'],
        ['GET', '/reports/applications',  'reports', 'read', 'api_report_applications'],
        ['GET', '/reports/jobs',          'reports', 'read', 'api_report_jobs'],
        ['GET', '/reports/blogs',         'reports', 'read', 'api_report_blogs'],
        ['GET', '/reports/institutes',    'reports', 'read', 'api_report_institutes'],
    ];
}

/* ------------------------------ Users ------------------------------ */

/** Whitelisted columns only: no password hash, no sessions, no login-attempt data. */
function api_user_format(array $r): array
{
    return [
        'id' => (int) $r['id'],
        'name' => $r['name'],
        'email' => $r['email'],
        'role' => $r['role'],
        'is_active' => (int) $r['is_active'] === 1,
        'last_login_at' => api_iso($r['last_login_at']),
        'created_at' => api_iso($r['created_at']),
    ];
}

const API_USER_COLS = 'id, name, email, role, is_active, last_login_at, created_at';

function api_users_list(array $p): void
{
    $where = [];
    $params = [];
    $roles = api_q_enum_list('role', ['super_admin', 'editor']);
    if ($roles) {
        $where[] = 'role IN (' . implode(',', array_fill(0, count($roles), '?')) . ')';
        $params = array_merge($params, $roles);
    }
    if (isset($_GET['is_active']) && $_GET['is_active'] !== '') {
        $where[] = 'is_active = ?';
        $params[] = api_q_bool('is_active') ? 1 : 0;
    }
    if (($q = api_q('q')) !== '') {
        $where[] = '(name LIKE ? OR email LIKE ?)';
        array_push($params, api_like($q), api_like($q));
    }
    api_list(API_USER_COLS, 'ep_admin_users', $where, $params,
        ['name' => 'name', 'created_at' => 'created_at', 'last_login_at' => 'last_login_at'], 'name', 'asc', 'api_user_format');
}

function api_users_get(array $p): void
{
    global $m;
    $rows = $m->rawQuery('SELECT ' . API_USER_COLS . ' FROM ep_admin_users WHERE id = ? LIMIT 1', [(int) $p[0]]);
    if (!$rows) {
        api_error(404, 'user_not_found', 'User not found.');
    }
    api_ok(api_user_format($rows[0]));
}

/* ------------------------------ Media ------------------------------ */

function api_media_format(array $r): array
{
    $rel = (string) $r['file_path'];
    $public = preg_match('#^(uploads|assets)/[A-Za-z0-9._/-]+$#', $rel) && strpos($rel, '..') === false
        && strpos($rel, 'uploads/careers/') !== 0;   // applicant documents are private
    return [
        'id' => (int) $r['id'],
        'file_name' => $r['file_name'],
        'mime_type' => $r['mime_type'],
        'size_bytes' => $r['file_size'] === null ? null : (int) $r['file_size'],
        'alt_text' => $r['alt_text'],
        'url' => $public ? ep_url($rel) : null,
        'created_at' => api_iso($r['created_at']),
    ];
}

function api_media_list(array $p): void
{
    $where = [];
    $params = [];
    if (($v = api_q('mime_type', 80)) !== '') {
        $where[] = 'mime_type LIKE ?';
        $params[] = api_like($v);
    }
    if (($q = api_q('q')) !== '') {
        $where[] = '(file_name LIKE ? OR alt_text LIKE ?)';
        array_push($params, api_like($q), api_like($q));
    }
    api_list('id, file_name, file_path, mime_type, file_size, alt_text, created_at', 'ep_media', $where, $params,
        ['created_at' => 'created_at', 'file_name' => 'file_name'], 'created_at', 'desc', 'api_media_format');
}

function api_media_get(array $p): void
{
    global $m;
    $rows = $m->rawQuery('SELECT * FROM ep_media WHERE id = ? LIMIT 1', [(int) $p[0]]);
    if (!$rows) {
        api_error(404, 'media_not_found', 'Media item not found.');
    }
    api_ok(api_media_format($rows[0]));
}

/* ----------------------------- Reports ----------------------------- */

/** @return array{0:string,1:string,2:string} from, to (YYYY-MM-DD, DB clock), group */
function api_report_range(): array
{
    $today = substr(api_now(), 0, 10);
    $to = api_q_date('to') ?: $today;
    $from = api_q_date('from') ?: gmdate('Y-m-d', strtotime($to . ' UTC') - 29 * 86400);
    if ($from > $to) {
        api_error(422, 'invalid_parameter', "'from' must not be after 'to'.");
    }
    if (strtotime($to . ' UTC') - strtotime($from . ' UTC') > 366 * 86400) {
        api_error(422, 'invalid_parameter', 'The date range may be at most 366 days.');
    }
    $group = api_q('group', 8) ?: 'day';
    if (!in_array($group, ['day', 'week', 'month'], true)) {
        api_error(422, 'invalid_parameter', "'group' must be day, week or month.");
    }
    return [$from, $to, $group];
}

/** Rows per period for $table.$col within the range, plus optional extra condition. */
function api_report_series(string $table, string $col, string $from, string $to, string $group, string $extra = ''): array
{
    global $m;
    $fmt = ['day' => '%Y-%m-%d', 'week' => '%x-W%v', 'month' => '%Y-%m'][$group];
    $rows = $m->rawQuery(
        "SELECT DATE_FORMAT({$col}, '{$fmt}') AS period, COUNT(*) AS c FROM {$table}
         WHERE {$col} >= ? AND {$col} <= ? {$extra} GROUP BY period ORDER BY period",
        [$from . ' 00:00:00', $to . ' 23:59:59']
    );
    $out = [];
    foreach ((array) $rows as $r) {
        $out[] = ['period' => $r['period'], 'count' => (int) $r['c']];
    }
    return $out;
}

function api_report_breakdown(string $sql, array $params, string $label = 'label'): array
{
    global $m;
    $out = [];
    foreach ((array) $m->rawQuery($sql, $params) as $r) {
        $out[] = [$label => $r['k'] === null || $r['k'] === '' ? '(none)' : $r['k'], 'count' => (int) $r['c']];
    }
    return $out;
}

function api_report_scalar(string $sql, array $params = []): int
{
    global $m;
    $r = $m->rawQuery($sql, $params);
    return (int) ($r[0]['c'] ?? 0);
}

function api_report_leads(array $p): void
{
    [$from, $to, $group] = api_report_range();
    $inc = api_q_bool('include_archived');
    $arch = $inc ? '' : ' AND archived_at IS NULL';
    $range = [$from . ' 00:00:00', $to . ' 23:59:59'];
    $base = "FROM ep_demo_leads WHERE created_at >= ? AND created_at <= ?{$arch}";
    $total = api_report_scalar("SELECT COUNT(*) AS c {$base}", $range);
    $closed = api_report_scalar("SELECT COUNT(*) AS c {$base} AND status = 'closed'", $range);
    api_ok([
        'range' => ['from' => $from, 'to' => $to, 'group' => $group],
        'total' => $total,
        'closed' => $closed,
        'conversion_rate_percent' => $total > 0 ? round($closed / $total * 100, 1) : 0,
        'unassigned' => api_report_scalar("SELECT COUNT(*) AS c {$base} AND assigned_to IS NULL", $range),
        'by_status' => api_report_breakdown("SELECT status AS k, COUNT(*) AS c {$base} GROUP BY status ORDER BY c DESC", $range, 'status'),
        'by_source' => api_report_breakdown("SELECT source_page AS k, COUNT(*) AS c {$base} GROUP BY source_page ORDER BY c DESC LIMIT 20", $range, 'source'),
        'over_time' => api_report_series('ep_demo_leads', 'created_at', $from, $to, $group, $arch),
    ]);
}

function api_report_applications(array $p): void
{
    [$from, $to, $group] = api_report_range();
    $range = [$from . ' 00:00:00', $to . ' 23:59:59'];
    $base = 'FROM ep_job_applications WHERE applied_at >= ? AND applied_at <= ?';
    api_ok([
        'range' => ['from' => $from, 'to' => $to, 'group' => $group],
        'total' => api_report_scalar("SELECT COUNT(*) AS c {$base}", $range),
        'by_status' => api_report_breakdown("SELECT status AS k, COUNT(*) AS c {$base} GROUP BY status ORDER BY c DESC", $range, 'status'),
        'by_job' => api_report_breakdown("SELECT job_title_snapshot AS k, COUNT(*) AS c {$base} GROUP BY job_id, job_title_snapshot ORDER BY c DESC LIMIT 20", $range, 'job'),
        'by_city' => api_report_breakdown("SELECT city AS k, COUNT(*) AS c {$base} GROUP BY city ORDER BY c DESC LIMIT 10", $range, 'city'),
        'over_time' => api_report_series('ep_job_applications', 'applied_at', $from, $to, $group),
    ]);
}

function api_report_jobs(array $p): void
{
    [$from, $to, $group] = api_report_range();
    $range = [$from . ' 00:00:00', $to . ' 23:59:59'];
    api_ok([
        'range' => ['from' => $from, 'to' => $to, 'group' => $group],
        'total' => api_report_scalar('SELECT COUNT(*) AS c FROM ep_jobs'),
        'created_in_range' => api_report_scalar('SELECT COUNT(*) AS c FROM ep_jobs WHERE created_at >= ? AND created_at <= ?', $range),
        'by_status' => api_report_breakdown('SELECT status AS k, COUNT(*) AS c FROM ep_jobs GROUP BY status ORDER BY c DESC', [], 'status'),
        'by_department' => api_report_breakdown('SELECT department AS k, COUNT(*) AS c FROM ep_jobs GROUP BY department ORDER BY c DESC', [], 'department'),
        'applications_per_job' => api_report_breakdown(
            'SELECT j.title AS k, COUNT(a.id) AS c FROM ep_jobs j LEFT JOIN ep_job_applications a ON a.job_id = j.id GROUP BY j.id, j.title ORDER BY c DESC LIMIT 20', [], 'job'),
        'created_over_time' => api_report_series('ep_jobs', 'created_at', $from, $to, $group),
    ]);
}

function api_report_blogs(array $p): void
{
    [$from, $to, $group] = api_report_range();
    api_ok([
        'range' => ['from' => $from, 'to' => $to, 'group' => $group],
        'total' => api_report_scalar('SELECT COUNT(*) AS c FROM ep_blogs'),
        'by_status' => api_report_breakdown('SELECT status AS k, COUNT(*) AS c FROM ep_blogs GROUP BY status ORDER BY c DESC', [], 'status'),
        'by_category' => api_report_breakdown("SELECT category AS k, COUNT(*) AS c FROM ep_blogs WHERE status = 'published' GROUP BY category ORDER BY c DESC LIMIT 20", [], 'category'),
        'published_over_time' => api_report_series('ep_blogs', 'published_at', $from, $to, $group, "AND status = 'published'"),
    ]);
}

function api_report_institutes(array $p): void
{
    [$from, $to, $group] = api_report_range();
    global $m;
    $rows = $m->rawQuery(
        "SELECT institute_name, COUNT(*) AS leads, SUM(status = 'closed') AS closed, MAX(created_at) AS latest
         FROM ep_demo_leads WHERE created_at >= ? AND created_at <= ? AND archived_at IS NULL
         GROUP BY institute_name ORDER BY leads DESC, latest DESC LIMIT 25",
        [$from . ' 00:00:00', $to . ' 23:59:59']
    );
    $out = [];
    foreach ((array) $rows as $r) {
        $out[] = ['institute' => $r['institute_name'], 'leads' => (int) $r['leads'], 'closed' => (int) $r['closed'], 'latest_lead_at' => api_iso($r['latest'])];
    }
    api_ok([
        'range' => ['from' => $from, 'to' => $to],
        'distinct_institutes' => api_report_scalar('SELECT COUNT(DISTINCT institute_name) AS c FROM ep_demo_leads WHERE created_at >= ? AND created_at <= ? AND archived_at IS NULL', [$from . ' 00:00:00', $to . ' 23:59:59']),
        'top_institutes_by_leads' => $out,
    ]);
}

function api_report_summary(array $p): void
{
    api_ok([
        'leads' => ['total' => api_report_scalar('SELECT COUNT(*) AS c FROM ep_demo_leads WHERE archived_at IS NULL'),
                    'new' => api_report_scalar("SELECT COUNT(*) AS c FROM ep_demo_leads WHERE archived_at IS NULL AND status = 'new'")],
        'applications' => ['total' => api_report_scalar('SELECT COUNT(*) AS c FROM ep_job_applications'),
                           'new' => api_report_scalar("SELECT COUNT(*) AS c FROM ep_job_applications WHERE status = 'New'")],
        'jobs' => ['total' => api_report_scalar('SELECT COUNT(*) AS c FROM ep_jobs'),
                   'active' => api_report_scalar("SELECT COUNT(*) AS c FROM ep_jobs WHERE status = 'Active'")],
        'blogs' => ['total' => api_report_scalar('SELECT COUNT(*) AS c FROM ep_blogs'),
                    'published' => api_report_scalar("SELECT COUNT(*) AS c FROM ep_blogs WHERE status = 'published'")],
    ]);
}
