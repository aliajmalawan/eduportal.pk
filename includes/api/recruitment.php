<?php
/**
 * REST API v1 — Recruitment (restricted screening view for the Ayesha AI Recruiter).
 *
 *   GET   /recruitment/applications                   recruitment_applicants:read
 *   GET   /recruitment/applications/{id}              recruitment_applicants:read
 *   PATCH /recruitment/applications/{id}/status       recruitment_applicants:update   {status}
 *   POST  /recruitment/applications/{id}/notes        recruitment_applicants:update   {note, marker?}
 *   GET   /recruitment/reports/applications           recruitment_reports:read
 *   GET   /recruitment/reports/jobs                   recruitment_reports:read
 *
 * These routes are additive. /applications, /job-applications and /reports/* keep their
 * existing behaviour and scopes for every other API consumer.
 *
 * What this view NEVER returns: full name, email, WhatsApp, LinkedIn, expected salary,
 * cover letter, admin notes, custom form answers, IP address, user agent, CV / photo file
 * names, paths, sizes or download links. Applicants are identified by id and "ref" only.
 * relevant_experience (free text written by the applicant) is returned by the detail endpoint
 * only; it is the substance screening needs, and the reason it is not in the list.
 *
 * Writes answer with a minimal body too, so a key that may change a status never receives
 * applicant contact details back.
 */

function api_recruitment_routes(): array
{
    return [
        ['GET',   '/recruitment/applications',              'recruitment_applicants', 'read',   'api_rec_applications_list'],
        ['GET',   '/recruitment/applications/{id}',         'recruitment_applicants', 'read',   'api_rec_applications_get'],
        ['PATCH', '/recruitment/applications/{id}/status',  'recruitment_applicants', 'update', 'api_rec_applications_status'],
        ['POST',  '/recruitment/applications/{id}/notes',   'recruitment_applicants', 'update', 'api_rec_applications_note'],
        ['GET',   '/recruitment/reports/applications',      'recruitment_reports',    'read',   'api_report_applications'],
        ['GET',   '/recruitment/reports/jobs',              'recruitment_reports',    'read',   'api_report_jobs'],
    ];
}

/** Only these columns are ever read for the restricted view. */
const API_REC_SELECT = 'a.id, a.job_id, a.job_title_snapshot, a.city, a.years_experience, a.relevant_experience, a.joining_time, '
    . 'a.status, a.resume, a.source_page, a.applied_at, a.updated_at, '
    . 'j.title AS job_title_live, j.department AS job_department, j.status AS job_status';
const API_REC_FROM = 'ep_job_applications a LEFT JOIN ep_jobs j ON j.id = a.job_id';
const API_REC_NOTES_MAX = 5000;      // ep_job_applications.admin_notes limit used everywhere else in the API
const API_REC_NOTE_MAX = 1000;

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
        'city' => $r['city'],
        'years_experience' => $r['years_experience'],
        'joining_time' => $r['joining_time'],
        'status' => $r['status'],
        'has_resume' => (string) $r['resume'] !== '',
        'source' => $r['source_page'],
        'applied_at' => api_iso($r['applied_at']),
        'updated_at' => api_iso($r['updated_at']),
    ];
    if ($detail) {
        $out['relevant_experience'] = $r['relevant_experience'];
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

function api_rec_applications_status(array $p): void
{
    global $m;
    $id = (int) $p[0];
    api_rec_fetch($id);
    $in = api_validate(api_body(), [
        'status' => ['type' => 'enum', 'enum' => ep_application_statuses(), 'required' => true],
    ], false);
    $m->where('id', $id);
    $m->update('ep_job_applications', ['status' => $in['status']]);
    ep_webhook_emit('job_application.updated', $id);
    api_ok(api_rec_format(api_rec_fetch($id), false));
}

/**
 * Appends one note to admin_notes. Existing notes are never rewritten and are never returned.
 * A "marker" (e.g. "[Inbox RA-12]") makes a repeated call a no-op, so a retried approval cannot
 * write the same note twice.
 */
function api_rec_applications_note(array $p): void
{
    global $m;
    $id = (int) $p[0];
    api_rec_fetch($id);
    $in = api_validate(api_body(), [
        'note' => ['type' => 'text', 'max' => API_REC_NOTE_MAX, 'required' => true],
        'marker' => ['type' => 'string', 'max' => 64],
    ], false);
    $note = trim((string) $in['note']);
    $marker = trim((string) ($in['marker'] ?? ''));
    if (mb_strlen($note) < 3) {
        api_error(422, 'validation_failed', 'One or more fields are invalid.', ['fields' => ['note' => 'Must be at least 3 characters.']]);
    }
    if ($marker !== '' && !preg_match('/^[A-Za-z0-9 _.:\[\]#-]{3,64}$/', $marker)) {
        api_error(422, 'validation_failed', 'One or more fields are invalid.', ['fields' => ['marker' => 'Use 3-64 letters, digits, spaces or _ . : [ ] # -']]);
    }

    $m->startTransaction();
    try {
        $rows = $m->rawQuery('SELECT admin_notes FROM ep_job_applications WHERE id = ? LIMIT 1 FOR UPDATE', [$id]);
        $cur = (string) ($rows[0]['admin_notes'] ?? '');
        if ($marker !== '' && strpos($cur, $marker) !== false) {
            $m->commit();
            api_ok(['id' => $id, 'ref' => 'APP-' . $id, 'note_appended' => false]);
        }
        $line = ($marker !== '' ? $marker . ' ' : '') . substr(api_now(), 0, 10) . ' - ' . $note;
        $new = rtrim($cur) === '' ? $line : rtrim($cur) . "\n\n" . $line;
        if (mb_strlen($new) > API_REC_NOTES_MAX) {
            $m->rollback();
            api_error(422, 'notes_full', 'The notes for this application are full. Nothing was written.');
        }
        $m->rawQuery('UPDATE ep_job_applications SET admin_notes = ? WHERE id = ?', [$new, $id]);
        $m->commit();
    } catch (Throwable $e) {
        $m->rollback();
        throw $e;
    }
    ep_webhook_emit('job_application.updated', $id);
    api_ok(['id' => $id, 'ref' => 'APP-' . $id, 'note_appended' => true]);
}
