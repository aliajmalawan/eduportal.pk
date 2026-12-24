<?php
/**
 * REST API v1 — Job applications (table: ep_job_applications).
 *
 *   GET   /applications                         list / search / filter
 *   POST  /applications                         create (data only; files are uploaded via the website form)
 *   GET   /applications/{id}                    fetch one (applicant info + job summary)
 *   PATCH /applications/{id}                    update status / admin notes (PUT is an alias)
 *   GET   /applications/{id}/documents          CV / photo / uploaded-file metadata
 *   GET   /applications/{id}/documents/{type}   download resume | photo
 *   GET   /applications/{id}/documents/custom   download an admin-added upload field (?field=&index=)
 *
 * Applications are never deleted through the API (the module has no delete action).
 */

function api_applications_routes(): array
{
    return [
        ['GET',   '/applications',                          'applications', 'read',   'api_applications_list'],
        ['POST',  '/applications',                          'applications', 'create', 'api_applications_create'],
        ['GET',   '/applications/{id}',                     'applications', 'read',   'api_applications_get'],
        ['PATCH', '/applications/{id}',                     'applications', 'update', 'api_applications_update'],
        ['PUT',   '/applications/{id}',                     'applications', 'update', 'api_applications_update'],
        ['GET',   '/applications/{id}/documents',           'applicant_documents', 'read',   'api_applications_documents'],
        ['GET',   '/applications/{id}/documents/custom',    'applicant_documents', 'read',   'api_applications_download_custom'],
        ['GET',   '/applications/{id}/documents/{type}',    'applicant_documents', 'read',   'api_applications_download'],
    ];
}

const API_APP_SELECT = 'a.*, j.title AS job_title_live, j.slug AS job_slug, j.department AS job_department, j.status AS job_status';
const API_APP_FROM = 'ep_job_applications a LEFT JOIN ep_jobs j ON j.id = a.job_id';

/** Removes server file paths from stored answers; keeps name/size only. */
function api_app_scrub_extra($v)
{
    if (!is_array($v)) {
        return $v;
    }
    if (array_key_exists('path', $v)) {
        return ['name' => $v['name'] ?? 'file', 'size' => (int) ($v['size'] ?? 0), 'type' => 'file'];
    }
    $out = [];
    foreach ($v as $k => $item) {
        $out[$k] = api_app_scrub_extra($item);
    }
    return $out;
}

function api_app_format(array $r, bool $detail): array
{
    $out = [
        'id' => (int) $r['id'],
        'job' => [
            'id' => $r['job_id'] === null ? null : (int) $r['job_id'],
            'title' => $r['job_title_live'] ?? $r['job_title_snapshot'],
            'slug' => $r['job_slug'] ?? null,
            'department' => $r['job_department'] ?? null,
            'status' => $r['job_status'] ?? null,
        ],
        'full_name' => $r['full_name'],
        'email' => $r['email'],
        'whatsapp' => $r['whatsapp'],
        'city' => $r['city'],
        'years_experience' => $r['years_experience'],
        'expected_salary' => $r['expected_salary'] === null ? null : (int) $r['expected_salary'],
        'joining_time' => $r['joining_time'],
        'linkedin' => $r['linkedin'],
        'status' => $r['status'],
        'has_resume' => $r['resume'] !== '',
        'has_photo' => $r['photo'] !== '',
        'source' => $r['source_page'],
        'applied_at' => api_iso($r['applied_at']),
        'consent_at' => api_iso($r['consent_at']),
        'updated_at' => api_iso($r['updated_at']),
    ];
    if ($detail) {
        $extra = json_decode((string) ($r['extra_fields'] ?? ''), true);
        $out['relevant_experience'] = $r['relevant_experience'];
        $out['cover_letter'] = $r['cover_letter'];
        $out['admin_notes'] = $r['admin_notes'];
        $out['answers'] = is_array($extra) ? api_app_scrub_extra($extra) : new stdClass();
        // Document metadata and download links need the separate, explicit scope.
        $dperm = api_ctx('perms');
        if (!empty($dperm['applicant_documents']['read'])) {
            $out['documents'] = api_app_documents($r);
        }
    }
    return $out;
}

function api_app_documents(array $r): array
{
    $docs = [];
    $id = (int) $r['id'];
    if ($r['resume'] !== '') {
        $abs = ep_careers_file_abs_path((string) $r['resume']);
        $docs[] = [
            'type' => 'resume',
            'name' => $r['resume_original_name'] !== '' ? $r['resume_original_name'] : basename((string) $r['resume']),
            'mime_type' => $r['resume_mime'],
            'size_bytes' => (int) $r['resume_size'] ?: ($abs !== '' ? (int) @filesize($abs) : 0),
            'available' => $abs !== '' && is_file($abs),
            'download_url' => api_self_url("/job-applications/{$id}/documents/resume"),
        ];
    }
    if ($r['photo'] !== '') {
        $abs = ep_careers_file_abs_path((string) $r['photo']);
        $docs[] = [
            'type' => 'photo',
            'name' => 'photo.jpg',
            'mime_type' => 'image/jpeg',
            'size_bytes' => $abs !== '' ? (int) @filesize($abs) : 0,
            'available' => $abs !== '' && is_file($abs),
            'download_url' => api_self_url("/job-applications/{$id}/documents/photo"),
        ];
    }
    foreach (ep_careers_extra_field_files($r) as $f) {
        $docs[] = [
            'type' => 'custom',
            'field' => $f['field'],
            'label' => $f['label'],
            'index' => $f['index'],
            'name' => $f['name'],
            'mime_type' => null,
            'size_bytes' => $f['size'],
            'available' => ep_careers_extra_field_path($r, $f['field'], $f['index']) !== '',
            'download_url' => api_self_url("/job-applications/{$id}/documents/custom?field=" . rawurlencode($f['field']) . '&index=' . (int) $f['index']),
        ];
    }
    return $docs;
}

function api_app_fetch(int $id): array
{
    global $m;
    $rows = $m->rawQuery('SELECT ' . API_APP_SELECT . ' FROM ' . API_APP_FROM . ' WHERE a.id = ? LIMIT 1', [$id]);
    if (!$rows) {
        api_error(404, 'application_not_found', 'Application not found.');
    }
    return $rows[0];
}

function api_applications_list(array $p): void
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
    if (($v = api_q('city', 100)) !== '') {
        $where[] = 'a.city = ?';
        $params[] = $v;
    }
    if (($v = api_q('years_experience', 20)) !== '') {
        $where[] = 'a.years_experience = ?';
        $params[] = $v;
    }
    if (($v = api_q('joining_time', 50)) !== '') {
        $where[] = 'a.joining_time = ?';
        $params[] = $v;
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
    if (($q = api_q('q')) !== '') {
        $like = api_like($q);
        $where[] = '(a.full_name LIKE ? OR a.email LIKE ? OR a.whatsapp LIKE ? OR a.city LIKE ? OR a.job_title_snapshot LIKE ? OR a.relevant_experience LIKE ?)';
        array_push($params, $like, $like, $like, $like, $like, $like);
    }
    api_list(
        API_APP_SELECT,
        API_APP_FROM,
        $where,
        $params,
        ['applied_at' => 'a.applied_at', 'full_name' => 'a.full_name', 'status' => 'a.status', 'expected_salary' => 'a.expected_salary', 'updated_at' => 'a.updated_at'],
        'applied_at',
        'desc',
        function (array $r) {
            return api_app_format($r, false);
        }
    );
}

function api_applications_get(array $p): void
{
    api_ok(api_app_format(api_app_fetch((int) $p[0]), true));
}

function api_applications_create(array $p): void
{
    global $m;
    $in = api_validate(api_body(), [
        'job_id' => ['type' => 'int', 'min' => 1, 'required' => true],
        'full_name' => ['type' => 'string', 'max' => 150, 'required' => true],
        'email' => ['type' => 'email', 'max' => 150, 'required' => true],
        'whatsapp' => ['type' => 'phone', 'max' => 20],
        'city' => ['type' => 'string', 'max' => 100],
        'years_experience' => ['type' => 'string', 'max' => 20],
        'relevant_experience' => ['type' => 'text', 'max' => 5000, 'nullable' => true],
        'expected_salary' => ['type' => 'int', 'min' => 0, 'max' => 4000000000, 'nullable' => true],
        'joining_time' => ['type' => 'string', 'max' => 50],
        'linkedin' => ['type' => 'url', 'max' => 300],
        'cover_letter' => ['type' => 'text', 'max' => 10000, 'nullable' => true],
        'consent' => ['type' => 'bool'],
        'source' => ['type' => 'string', 'max' => 190],
    ], false);

    $jobRows = $m->rawQuery('SELECT id, title FROM ep_jobs WHERE id = ? LIMIT 1', [(int) $in['job_id']]);
    if (!$jobRows) {
        api_error(422, 'validation_failed', 'One or more fields are invalid.', ['fields' => ['job_id' => 'No such job.']]);
    }
    if ($m->rawQuery('SELECT id FROM ep_job_applications WHERE job_id = ? AND email = ? LIMIT 1', [(int) $in['job_id'], $in['email']])) {
        api_error(409, 'duplicate_application', 'An application from this email already exists for this job.');
    }

    $key = api_ctx('key');
    $now = api_now();
    $row = [
        'job_id' => (int) $in['job_id'],
        'job_title_snapshot' => $jobRows[0]['title'],
        'full_name' => $in['full_name'],
        'email' => $in['email'],
        'whatsapp' => $in['whatsapp'] ?? '',
        'city' => $in['city'] ?? '',
        'years_experience' => $in['years_experience'] ?? '',
        'relevant_experience' => $in['relevant_experience'] ?? null,
        'expected_salary' => isset($in['expected_salary']) && $in['expected_salary'] > 0 ? $in['expected_salary'] : null,
        'joining_time' => $in['joining_time'] ?? '',
        'linkedin' => $in['linkedin'] ?? '',
        'cover_letter' => $in['cover_letter'] ?? null,
        'status' => 'New',
        'applied_at' => $now,
        'consent_at' => !empty($in['consent']) ? $now : null,
        'source_page' => $in['source'] ?? mb_substr('api:' . $key['name'], 0, 190),
        'user_agent' => mb_substr('api:' . $key['name'], 0, 255),
    ];
    $id = $m->insert('ep_job_applications', $row);
    if (!$id) {
        api_error(500, 'create_failed', 'The application could not be created.');
    }
    ep_webhook_emit('job_application.created', (int) $id);
    header('Location: ' . api_self_url('/job-applications/' . (int) $id));
    api_ok(api_app_format(api_app_fetch((int) $id), true), [], 201);
}

function api_applications_update(array $p): void
{
    global $m;
    $id = (int) $p[0];
    api_app_fetch($id);
    $in = api_validate(api_body(), [
        'status' => ['type' => 'enum', 'enum' => ep_application_statuses()],
        'admin_notes' => ['type' => 'text', 'max' => 5000, 'nullable' => true],
    ], true);
    if (!$in) {
        api_error(422, 'validation_failed', 'Provide status and/or admin_notes.');
    }
    $m->where('id', $id);
    $m->update('ep_job_applications', $in);
    ep_webhook_emit('job_application.updated', $id);
    api_ok(api_app_format(api_app_fetch($id), true));
}

function api_applications_documents(array $p): void
{
    api_ok(api_app_documents(api_app_fetch((int) $p[0])));
}

/** Streams a file already resolved to a verified absolute path. */
function api_stream_file(string $abs, string $name, string $contentType, bool $inline): void
{
    $size = (int) filesize($abs);
    http_response_code(200);
    header('Content-Type: ' . $contentType);
    header('Content-Length: ' . $size);
    header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . str_replace(['"', "\r", "\n"], '', $name) . '"');
    header('X-Content-Type-Options: nosniff');
    header("Content-Security-Policy: default-src 'none'; sandbox");
    header('Cache-Control: private, no-store, max-age=0');
    header('X-Request-Id: ' . (string) api_ctx('request_id'));
    api_log_request(200);
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    readfile($abs);
    exit;
}

function api_download_name(array $r, string $name): string
{
    $prefix = trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/[^A-Za-z0-9 _-]+/', '', (string) $r['full_name'])));
    return ($prefix !== '' ? $prefix . ' - ' : '') . $name;
}

function api_applications_download(array $p): void
{
    $r = api_app_fetch((int) $p[0]);
    $type = (string) $p[1];
    if ($type === 'resume') {
        $rel = (string) $r['resume'];
        $name = $r['resume_original_name'] !== '' ? $r['resume_original_name'] : 'resume.' . pathinfo($rel, PATHINFO_EXTENSION);
        $ctype = $r['resume_mime'] !== '' ? (string) $r['resume_mime'] : 'application/octet-stream';
        $inline = false;
    } else {
        $rel = (string) $r['photo'];
        $name = 'photo.jpg';
        $ctype = 'image/jpeg';
        $inline = true;
    }
    $abs = $rel === '' ? '' : ep_careers_file_abs_path($rel);
    if ($abs === '' || !is_file($abs)) {
        api_error(404, 'document_not_found', 'This document is not available.');
    }
    api_stream_file($abs, api_download_name($r, $name), $ctype, $inline);
}

function api_applications_download_custom(array $p): void
{
    $r = api_app_fetch((int) $p[0]);
    $field = api_q('field', 80);
    $index = max(0, (int) ($_GET['index'] ?? 0));
    $rel = $field === '' ? '' : ep_careers_extra_field_path($r, $field, $index);
    $abs = $rel === '' ? '' : ep_careers_file_abs_path($rel);
    if ($abs === '' || !is_file($abs)) {
        api_error(404, 'document_not_found', 'This document is not available.');
    }
    $name = 'file.' . pathinfo($rel, PATHINFO_EXTENSION);
    foreach (ep_careers_extra_field_files($r) as $f) {
        if ($f['field'] === $field && $f['index'] === $index) {
            $name = $f['name'];
            break;
        }
    }
    api_stream_file($abs, api_download_name($r, $name), 'application/octet-stream', false);
}
