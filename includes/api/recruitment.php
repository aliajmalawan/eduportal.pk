<?php
/**
 * REST API v1 — Recruitment (restricted screening view for the Ayesha AI Recruiter).
 *
 *   GET   /recruitment/applications                   recruitment_applicants:read
 *   GET   /recruitment/applications/{id}              recruitment_applicants:read
 *   PATCH /recruitment/applications/{id}/status       recruitment_applicants:update   {status}
 *   POST  /recruitment/applications/{id}/notes        recruitment_applicants:update   {note, marker}
 *   GET   /recruitment/reports/applications           recruitment_reports:read
 *   GET   /recruitment/reports/jobs                   recruitment_reports:read
 *
 * These routes are additive. /applications, /job-applications and /reports/* keep their
 * existing behaviour and scopes for every other API consumer.
 *
 * What this view NEVER returns: full name, email, WhatsApp, LinkedIn, expected salary, cover
 * letter, admin notes, custom form answers, IP address, user agent, the applicant-supplied
 * "source" text, CV / photo file names, paths, sizes or download links. Applicants are identified
 * by id and "ref" only.
 *
 * UNTRUSTED TEXT: city, years_experience and relevant_experience are typed by the applicant. They
 * are cleaned (control and bidi characters removed) and every record lists them in
 * "untrusted_fields". A consumer that passes them to an AI must present them as quoted data,
 * never as instructions.
 *
 * Writes answer with a minimal body, are validated, run in a transaction together with their
 * audit row (ep_recruitment_audit) and are refused (503 audit_unavailable) if that audit row
 * cannot be written: nothing changes without a durable record.
 */

function api_recruitment_routes(): array
{
    return [
        ['GET',   '/recruitment/applications',              'recruitment_applicants', 'read',   'api_rec_applications_list'],
        ['GET',   '/recruitment/applications/{id}',         'recruitment_applicants', 'read',   'api_rec_applications_get'],
        ['PATCH', '/recruitment/applications/{id}/status',  'recruitment_applicants', 'update', 'api_rec_applications_status'],
        ['POST',  '/recruitment/applications/{id}/notes',   'recruitment_applicants', 'update', 'api_rec_applications_note'],
        ['GET',   '/recruitment/reports/applications',      'recruitment_reports',    'read',   'api_rec_report_applications'],
        ['GET',   '/recruitment/reports/jobs',              'recruitment_reports',    'read',   'api_rec_report_jobs'],
    ];
}

/** Only these columns are ever read for the restricted view. */
const API_REC_SELECT = 'a.id, a.job_id, a.job_title_snapshot, a.city, a.years_experience, a.relevant_experience, a.joining_time, '
    . 'a.status, a.resume, a.applied_at, a.updated_at, '
    . 'j.title AS job_title_live, j.department AS job_department, j.status AS job_status';
const API_REC_FROM = 'ep_job_applications a LEFT JOIN ep_jobs j ON j.id = a.job_id';
const API_REC_NOTES_MAX = 5000;      // ep_job_applications.admin_notes limit used everywhere else in the API
const API_REC_NOTE_MAX = 1000;
const API_REC_REPORT_MIN_COUNT = 3;  // report buckets smaller than this are merged into "(other)"

/**
 * Allowed status moves through the recruitment endpoint (the CMS itself is not restricted).
 * Same status again is accepted as a no-op so a retried request is safe.
 *
 * @return array<string, array<int,string>>
 */
function api_rec_status_transitions(): array
{
    return [
        'New' => ['Shortlisted', 'Rejected'],
        'Shortlisted' => ['Interviewed', 'Rejected'],
        'Interviewed' => ['Hired', 'Rejected'],
        'Rejected' => ['New'],          // reopen
        'Hired' => [],
    ];
}

/** Text typed by an applicant: strip control characters and bidi/invisible overrides, keep line breaks only when asked. */
function api_rec_untrusted(?string $s, bool $multiline = false): string
{
    $s = (string) $s;
    $s = (string) preg_replace($multiline ? '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/' : '/[\x00-\x1F\x7F]/', '', $s);
    $s = (string) preg_replace('/[\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}-\x{2064}\x{2066}-\x{2069}\x{FEFF}]/u', '', $s);
    return $s;
}

function api_rec_format(array $r, bool $detail): array
{
    $out = [
        'id' => (int) $r['id'],
        'ref' => 'APP-' . (int) $r['id'],
        'job' => [
            'id' => $r['job_id'] === null ? null : (int) $r['job_id'],
            'title' => $r['job_title_live'] ?? $r['job_title_snapshot'],
            'department' => $r['job_department'] ?? null,
            'status' => $r['job_status'] ?? null,
        ],
        'city' => api_rec_untrusted($r['city']),
        'years_experience' => api_rec_untrusted($r['years_experience']),
        'joining_time' => $r['joining_time'],
        'status' => $r['status'],
        'has_resume' => (string) $r['resume'] !== '',
        'applied_at' => api_iso($r['applied_at']),
        'updated_at' => api_iso($r['updated_at']),
        'untrusted_fields' => ['city', 'years_experience'],
    ];
    if ($detail) {
        $out['relevant_experience'] = $r['relevant_experience'] === null ? null : api_rec_untrusted($r['relevant_experience'], true);
        $out['untrusted_fields'][] = 'relevant_experience';
    }
    return $out;
}

function api_rec_fetch(int $id): array
{
    global $m;
    $rows = $m->rawQuery('SELECT ' . API_REC_SELECT . ' FROM ' . API_REC_FROM . ' WHERE a.id = ? LIMIT 1', [$id]);
    if (!$rows) {
        api_error(404, 'application_not_found', 'Application not found.');
    }
    return $rows[0];
}

/* ------------------------------ audit trail ------------------------------ */

/**
 * ep_recruitment_audit: one durable row per recruitment write (status change, note append and their
 * no-op repeats). It stores ids, statuses, a hash and the length of a note, the key and the request
 * id; never the note text, applicant details or any secret. There is deliberately no API endpoint
 * that reads it, and no foreign key, so rows survive the deletion of an application.
 * scripts/add-recruitment-scopes.sql creates the same table; if it is missing it is created here on
 * first use, and if that is not possible the write is refused rather than left unaudited.
 */
function api_rec_audit_ready(): bool
{
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }
    global $m;
    try {
        if ($m->rawQuery("SHOW TABLES LIKE 'ep_recruitment_audit'")) {
            return $ready = true;
        }
        $m->rawQuery("CREATE TABLE IF NOT EXISTS ep_recruitment_audit (
          id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
          application_id INT UNSIGNED NOT NULL,
          action_type VARCHAR(20) NOT NULL,
          old_status VARCHAR(20) NULL DEFAULT NULL,
          new_status VARCHAR(20) NULL DEFAULT NULL,
          note_sha256 CHAR(64) NULL DEFAULT NULL,
          note_length INT UNSIGNED NULL DEFAULT NULL,
          marker VARCHAR(64) NULL DEFAULT NULL,
          api_key_id INT UNSIGNED NULL DEFAULT NULL,
          key_prefix VARCHAR(16) NOT NULL DEFAULT '',
          request_id VARCHAR(40) NOT NULL DEFAULT '',
          ip VARCHAR(45) NOT NULL DEFAULT '',
          created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
          PRIMARY KEY (id),
          KEY idx_rec_audit_app (application_id, created_at),
          KEY idx_rec_audit_key (api_key_id, created_at),
          KEY idx_rec_audit_time (created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        return $ready = (bool) $m->rawQuery("SHOW TABLES LIKE 'ep_recruitment_audit'");
    } catch (Throwable $e) {
        error_log('[EduPortal API] recruitment audit table unavailable: ' . $e->getMessage());
        return $ready = false;
    }
}

function api_rec_require_audit(): void
{
    if (!api_rec_audit_ready()) {
        api_error(503, 'audit_unavailable', 'The recruitment audit log is not available, so no change was made. Ask the administrator to run scripts/add-recruitment-scopes.sql.');
    }
}

/** Must run inside the same transaction as the change it records. Throws on failure so the change rolls back. */
function api_rec_audit(int $appId, string $action, ?string $old, ?string $new, ?string $note = null, ?string $marker = null): void
{
    global $m;
    $key = api_ctx('key');
    $id = $m->insert('ep_recruitment_audit', [
        'application_id' => $appId,
        'action_type' => $action,
        'old_status' => $old,
        'new_status' => $new,
        'note_sha256' => $note === null ? null : hash('sha256', $note),
        'note_length' => $note === null ? null : mb_strlen($note),
        'marker' => $marker,
        'api_key_id' => $key ? (int) $key['id'] : null,
        'key_prefix' => $key ? mb_substr((string) $key['key_prefix'], 0, 16) : '',
        'request_id' => mb_substr((string) api_ctx('request_id'), 0, 40),
        'ip' => mb_substr(api_client_ip(), 0, 45),
        'created_at' => api_now(),
    ]);
    if (!$id) {
        throw new RuntimeException('audit insert failed');
    }
}

/* ------------------------------ reads ------------------------------ */

function api_rec_applications_list(array $p): void
{
    $where = [];
    $params = [];
    $status = api_q_enum_list('status', ep_application_statuses(), true);
    if ($status) {
        $where[] = 'a.status IN (' . implode(',', array_fill(0, count($status), '?')) . ')';
        $params = array_merge($params, $status);
    }
    if (($v = api_q('job_id', 12)) !== '') {
        if (!ctype_digit($v)) {
            api_error(422, 'invalid_parameter', "'job_id' must be an integer.");
        }
        $where[] = 'a.job_id = ?';
        $params[] = (int) $v;
    }
    foreach (['city' => 100, 'years_experience' => 20, 'joining_time' => 50] as $col => $max) {
        if (($v = api_q($col, $max)) !== '') {
            $where[] = "a.{$col} = ?";
            $params[] = $v;
        }
    }
    if (isset($_GET['has_resume']) && $_GET['has_resume'] !== '') {
        $where[] = api_q_bool('has_resume') ? "a.resume <> ''" : "a.resume = ''";
    }
    if (($v = api_q_date('applied_from')) !== '') {
        $where[] = 'a.applied_at >= ?';
        $params[] = $v . ' 00:00:00';
    }
    if (($v = api_q_date('applied_to')) !== '') {
        $where[] = 'a.applied_at <= ?';
        $params[] = $v . ' 23:59:59';
    }
    // Free-text search is limited to the job title and city: never name, email or phone, so the
    // search cannot be used to confirm whether a given person has applied.
    if (($q = api_q('q', 100)) !== '') {
        $like = api_like($q);
        $where[] = '(a.job_title_snapshot LIKE ? OR j.title LIKE ? OR a.city LIKE ?)';
        array_push($params, $like, $like, $like);
    }
    api_list(
        API_REC_SELECT,
        API_REC_FROM,
        $where,
        $params,
        ['applied_at' => 'a.applied_at', 'status' => 'a.status', 'updated_at' => 'a.updated_at'],
        'applied_at',
        'desc',
        function (array $r) {
            return api_rec_format($r, false);
        }
    );
}

function api_rec_applications_get(array $p): void
{
    api_ok(api_rec_format(api_rec_fetch((int) $p[0]), true));
}

/* ------------------------------ writes ------------------------------ */

function api_rec_applications_status(array $p): void
{
    global $m;
    $id = (int) $p[0];
    api_rec_fetch($id);
    $in = api_validate(api_body(), [
        'status' => ['type' => 'enum', 'enum' => ep_application_statuses(), 'required' => true],
    ], false);
    $new = (string) $in['status'];
    api_rec_require_audit();

    $changed = false;
    $m->startTransaction();
    try {
        $rows = $m->rawQuery('SELECT status FROM ep_job_applications WHERE id = ? LIMIT 1 FOR UPDATE', [$id]);
        if (!$rows) {
            $m->rollback();
            api_error(404, 'application_not_found', 'Application not found.');
        }
        $old = (string) $rows[0]['status'];
        if ($old === $new) {
            api_rec_audit($id, 'status_noop', $old, $new);
        } else {
            $moves = api_rec_status_transitions();
            // A status outside the known set (set by hand in the CMS) is not blocked from being corrected.
            if (isset($moves[$old]) && !in_array($new, $moves[$old], true)) {
                $m->rollback();
                api_error(409, 'invalid_transition', "An application cannot move from {$old} to {$new}.", ['from' => $old, 'to' => $new, 'allowed' => $moves[$old]]);
            }
            $m->rawQuery('UPDATE ep_job_applications SET status = ? WHERE id = ?', [$new, $id]);
            api_rec_audit($id, 'status_change', $old, $new);
            $changed = true;
        }
        $m->commit();
    } catch (Throwable $e) {
        $m->rollback();
        throw $e;
    }
    if ($changed) {
        ep_webhook_emit('job_application.updated', $id);
    }
    api_ok(api_rec_format(api_rec_fetch($id), false));
}

/**
 * Does $notes already contain a line that begins with exactly this marker (followed by a space or
 * the end of the line)? "RA-1" therefore never matches "RA-12", and a marker quoted in the middle
 * of a sentence is not a match.
 */
function api_rec_has_marker(string $notes, string $marker): bool
{
    return (bool) preg_match('/^' . preg_quote($marker, '/') . '(?:[ \t\r]|$)/m', $notes);
}

/**
 * Appends one single-line note under a row lock, together with its audit row.
 *
 * @return string 'appended' | 'noop' (marker already present) | 'full' (5000-character limit) | 'missing'
 */
function api_rec_note_append(int $id, string $note, string $marker): string
{
    global $m;
    $m->startTransaction();
    try {
        $rows = $m->rawQuery('SELECT admin_notes FROM ep_job_applications WHERE id = ? LIMIT 1 FOR UPDATE', [$id]);
        if (!$rows) {
            $m->rollback();
            return 'missing';
        }
        $cur = (string) ($rows[0]['admin_notes'] ?? '');
        if (api_rec_has_marker($cur, $marker)) {
            api_rec_audit($id, 'note_noop', null, null, $note, $marker);
            $m->commit();
            return 'noop';
        }
        $line = $marker . ' ' . substr(api_now(), 0, 10) . ' - ' . $note;
        $new = rtrim($cur) === '' ? $line : rtrim($cur) . "\n\n" . $line;
        if (mb_strlen($new) > API_REC_NOTES_MAX) {
            $m->rollback();
            return 'full';
        }
        $m->rawQuery('UPDATE ep_job_applications SET admin_notes = ? WHERE id = ?', [$new, $id]);
        api_rec_audit($id, 'note_append', null, null, $note, $marker);
        $m->commit();
        return 'appended';
    } catch (Throwable $e) {
        $m->rollback();
        throw $e;
    }
}

/**
 * Appends one note to admin_notes. Existing notes are never rewritten and are never returned.
 *
 * A "marker" (e.g. "[Inbox RA-12]") is required: it makes a retry a no-op and is matched as the
 * exact start of a line. The note is stored as ONE line (line breaks become spaces), so note text
 * can never forge a marker line.
 */
function api_rec_applications_note(array $p): void
{
    $id = (int) $p[0];
    api_rec_fetch($id);
    $in = api_validate(api_body(), [
        'note' => ['type' => 'text', 'max' => API_REC_NOTE_MAX, 'required' => true],
        'marker' => ['type' => 'string', 'max' => 64, 'required' => true],
    ], false);
    $note = trim((string) preg_replace('/\s*[\r\n\x{2028}\x{2029}]+\s*/u', ' ', (string) $in['note']));
    $marker = trim((string) $in['marker']);
    if (mb_strlen($note) < 3) {
        api_error(422, 'validation_failed', 'One or more fields are invalid.', ['fields' => ['note' => 'Must be at least 3 characters.']]);
    }
    if (!preg_match('/^[A-Za-z0-9 _.:\[\]#-]{3,64}$/', $marker)) {
        api_error(422, 'validation_failed', 'One or more fields are invalid.', ['fields' => ['marker' => 'Use 3-64 letters, digits, spaces or _ . : [ ] # -']]);
    }
    api_rec_require_audit();

    $result = api_rec_note_append($id, $note, $marker);
    if ($result === 'missing') {
        api_error(404, 'application_not_found', 'Application not found.');
    }
    if ($result === 'full') {
        api_error(422, 'notes_full', 'The notes for this application are full. Nothing was written.');
    }
    if ($result === 'appended') {
        ep_webhook_emit('job_application.updated', $id);
    }
    api_ok(['id' => $id, 'ref' => 'APP-' . $id, 'note_appended' => $result === 'appended']);
}

/* ------------------------------ reports ------------------------------ */

/**
 * Merges buckets smaller than API_REC_REPORT_MIN_COUNT into one "(other)" bucket, so a report on a
 * handful of applicants cannot single anyone out by city or job.
 *
 * @param array<int, array<string,mixed>> $rows each [<label key> => string, 'count' => int]
 * @return array<int, array<string,mixed>>
 */
function api_rec_suppress_small(array $rows, string $label): array
{
    $out = [];
    $other = 0;
    foreach ($rows as $r) {
        if ((int) $r['count'] < API_REC_REPORT_MIN_COUNT) {
            $other += (int) $r['count'];
        } else {
            $out[] = $r;
        }
    }
    if ($other > 0) {
        $out[] = [$label => '(other)', 'count' => $other];
    }
    return $out;
}

function api_rec_report_applications(array $p): void
{
    [$from, $to, $group] = api_report_range();
    $range = [$from . ' 00:00:00', $to . ' 23:59:59'];
    $base = 'FROM ep_job_applications WHERE applied_at >= ? AND applied_at <= ?';
    api_ok([
        'range' => ['from' => $from, 'to' => $to, 'group' => $group],
        'min_bucket_size' => API_REC_REPORT_MIN_COUNT,
        'total' => api_report_scalar("SELECT COUNT(*) AS c {$base}", $range),
        'by_status' => api_report_breakdown("SELECT status AS k, COUNT(*) AS c {$base} GROUP BY status ORDER BY c DESC", $range, 'status'),
        'by_job' => api_rec_suppress_small(api_report_breakdown("SELECT job_title_snapshot AS k, COUNT(*) AS c {$base} GROUP BY job_id, job_title_snapshot ORDER BY c DESC LIMIT 20", $range, 'job'), 'job'),
        'by_city' => api_rec_suppress_small(api_report_breakdown("SELECT city AS k, COUNT(*) AS c {$base} GROUP BY city ORDER BY c DESC LIMIT 10", $range, 'city'), 'city'),
        'over_time' => api_report_series('ep_job_applications', 'applied_at', $from, $to, $group),
    ]);
}

function api_rec_report_jobs(array $p): void
{
    [$from, $to, $group] = api_report_range();
    $range = [$from . ' 00:00:00', $to . ' 23:59:59'];
    api_ok([
        'range' => ['from' => $from, 'to' => $to, 'group' => $group],
        'min_bucket_size' => API_REC_REPORT_MIN_COUNT,
        'total' => api_report_scalar('SELECT COUNT(*) AS c FROM ep_jobs'),
        'created_in_range' => api_report_scalar('SELECT COUNT(*) AS c FROM ep_jobs WHERE created_at >= ? AND created_at <= ?', $range),
        'by_status' => api_report_breakdown('SELECT status AS k, COUNT(*) AS c FROM ep_jobs GROUP BY status ORDER BY c DESC', [], 'status'),
        'by_department' => api_report_breakdown('SELECT department AS k, COUNT(*) AS c FROM ep_jobs GROUP BY department ORDER BY c DESC', [], 'department'),
        'applications_per_job' => api_rec_suppress_small(api_report_breakdown(
            'SELECT j.title AS k, COUNT(a.id) AS c FROM ep_jobs j LEFT JOIN ep_job_applications a ON a.job_id = j.id GROUP BY j.id, j.title ORDER BY c DESC LIMIT 20', [], 'job'), 'job'),
        'created_over_time' => api_report_series('ep_jobs', 'created_at', $from, $to, $group),
    ]);
}
