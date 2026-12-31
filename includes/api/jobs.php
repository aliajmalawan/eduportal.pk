<?php
/**
 * REST API v1 — Jobs (table: ep_jobs).
 *
 *   GET    /jobs                  list / search / filter
 *   GET    /jobs/{id}             fetch one
 *   POST   /jobs                  create
 *   PATCH  /jobs/{id}             update (PUT is an alias)
 *   DELETE /jobs/{id}             archive = status "Closed"; ?permanent=true deletes
 *                                 (refused with 409 while applications exist)
 *   POST   /jobs/{id}/publish     status "Active"
 *   POST   /jobs/{id}/close       status "Closed"
 *   GET    /jobs/{id}/applications  applications for this job (needs applications:read)
 */

function api_jobs_routes(): array
{
    return [
        ['GET',    '/jobs',                    'jobs', 'read',   'api_jobs_list'],
        ['POST',   '/jobs',                    'jobs', 'create', 'api_jobs_create'],
        ['GET',    '/jobs/{id}',               'jobs', 'read',   'api_jobs_get'],
        ['PATCH',  '/jobs/{id}',               'jobs', 'update', 'api_jobs_update'],
        ['PUT',    '/jobs/{id}',               'jobs', 'update', 'api_jobs_update'],
        ['DELETE', '/jobs/{id}',               'jobs', 'delete', 'api_jobs_delete'],
        // Changing a job's status needs the separate job_publishing scope (see api_job_require_status_right()).
        ['POST',   '/jobs/{id}/publish',       'job_publishing', 'update', 'api_jobs_publish'],
        ['POST',   '/jobs/{id}/unpublish',     'job_publishing', 'update', 'api_jobs_unpublish'],
        ['POST',   '/jobs/{id}/close',         'job_publishing', 'update', 'api_jobs_close'],
        ['GET',    '/jobs/{id}/applications',  'applications', 'read', 'api_jobs_applications'],
    ];
}

const API_JOB_SELECT = 'j.*, (SELECT COUNT(*) FROM ep_job_applications a WHERE a.job_id = j.id) AS applications_count';

function api_job_format(array $r): array
{
    $skills = array_values(array_filter(array_map('trim', explode(',', (string) $r['skills'])), 'strlen'));
    return [
        'id' => (int) $r['id'],
        'title' => $r['title'],
        'slug' => $r['slug'],
        'url' => ep_job_url($r),
        'department' => $r['department'],
        'job_type' => $r['job_type'],
        'work_mode' => $r['work_mode'],
        'location' => $r['location'],
        'salary_min' => $r['salary_min'] === null ? null : (int) $r['salary_min'],
        'salary_max' => $r['salary_max'] === null ? null : (int) $r['salary_max'],
        'experience' => $r['experience'],
        'summary' => $r['summary'],
        'description' => $r['description'],
        'requirements' => ep_job_bullets($r['requirements']),
        'responsibilities' => ep_job_bullets($r['responsibilities']),
        'benefits' => ep_job_bullets($r['benefits']),
        'skills' => $skills,
        'vacancies' => (int) $r['vacancies'],
        'deadline' => $r['deadline'],
        'status' => $r['status'],
        'is_featured' => (int) $r['is_featured'] === 1,
        'sort_order' => (int) $r['sort_order'],
        'meta_title' => $r['meta_title'],
        'meta_description' => $r['meta_description'],
        'apply_email' => $r['apply_email'],
        'applications_count' => (int) ($r['applications_count'] ?? 0),
        'posted_at' => api_iso($r['posted_at']),
        'created_at' => api_iso($r['created_at']),
        'updated_at' => api_iso($r['updated_at']),
    ];
}

function api_job_fetch(int $id): array
{
    global $m;
    $rows = $m->rawQuery('SELECT ' . API_JOB_SELECT . ' FROM ep_jobs j WHERE j.id = ? LIMIT 1', [$id]);
    if (!$rows) {
        api_error(404, 'job_not_found', 'Job not found.');
    }
    return $rows[0];
}

function api_jobs_list(array $p): void
{
    $where = [];
    $params = [];
    $status = api_q_enum_list('status', ep_job_statuses(), true);
    if ($status) {
        $where[] = 'j.status IN (' . implode(',', array_fill(0, count($status), '?')) . ')';
        $params = array_merge($params, $status);
    }
    foreach (['department' => 'j.department', 'location' => 'j.location'] as $q => $col) {
        if (($v = api_q($q, 150)) !== '') {
            $where[] = "{$col} = ?";
            $params[] = $v;
        }
    }
    foreach (['job_type' => ep_job_types(), 'work_mode' => ep_job_work_modes()] as $q => $allowed) {
        $vals = api_q_enum_list($q, $allowed, true);
        if ($vals) {
            $where[] = "j.{$q} IN (" . implode(',', array_fill(0, count($vals), '?')) . ')';
            $params = array_merge($params, $vals);
        }
    }
    if (isset($_GET['featured']) && $_GET['featured'] !== '') {
        $where[] = 'j.is_featured = ?';
        $params[] = api_q_bool('featured') ? 1 : 0;
    }
    if (($q = api_q('q')) !== '') {
        $like = api_like($q);
        $where[] = '(j.title LIKE ? OR j.department LIKE ? OR j.location LIKE ? OR j.summary LIKE ? OR j.skills LIKE ?)';
        array_push($params, $like, $like, $like, $like, $like);
    }
    if (($v = api_q_date('posted_from')) !== '') {
        $where[] = 'j.posted_at >= ?';
        $params[] = $v . ' 00:00:00';
    }
    if (($v = api_q_date('posted_to')) !== '') {
        $where[] = 'j.posted_at <= ?';
        $params[] = $v . ' 23:59:59';
    }
    api_list(
        API_JOB_SELECT,
        'ep_jobs j',
        $where,
        $params,
        ['created_at' => 'j.created_at', 'posted_at' => 'j.posted_at', 'title' => 'j.title', 'deadline' => 'j.deadline', 'sort_order' => 'j.sort_order'],
        'created_at',
        'desc',
        'api_job_format'
    );
}

function api_jobs_get(array $p): void
{
    api_ok(api_job_format(api_job_fetch((int) $p[0])));
}

function api_job_spec(): array
{
    return [
        'title' => ['type' => 'string', 'max' => 150, 'required' => true],
        'department' => ['type' => 'string', 'max' => 100],
        'job_type' => ['type' => 'enum', 'enum' => ep_job_types()],
        'work_mode' => ['type' => 'enum', 'enum' => ep_job_work_modes()],
        'location' => ['type' => 'string', 'max' => 150],
        'salary_min' => ['type' => 'int', 'min' => 0, 'max' => 4000000000, 'nullable' => true],
        'salary_max' => ['type' => 'int', 'min' => 0, 'max' => 4000000000, 'nullable' => true],
        'experience' => ['type' => 'string', 'max' => 50],
        'summary' => ['type' => 'string', 'max' => 500],
        'description' => ['type' => 'text', 'max' => 60000, 'nullable' => true],
        'requirements' => ['type' => 'list'],
        'responsibilities' => ['type' => 'list'],
        'benefits' => ['type' => 'list'],
        'skills' => ['type' => 'string', 'max' => 500],
        'vacancies' => ['type' => 'int', 'min' => 1, 'max' => 9999],
        'deadline' => ['type' => 'date', 'nullable' => true],
        'status' => ['type' => 'enum', 'enum' => ep_job_statuses()],
        'is_featured' => ['type' => 'bool'],
        'sort_order' => ['type' => 'int', 'min' => -100000, 'max' => 100000],
        'meta_title' => ['type' => 'string', 'max' => 190],
        'meta_description' => ['type' => 'string', 'max' => 320],
        'apply_email' => ['type' => 'email', 'max' => 190],
        'slug' => ['type' => 'string', 'max' => 180],
    ];
}

/** Converts validated input into ep_jobs columns (bullet lists become the JSON the site stores). */
function api_job_row(array $in): array
{
    $row = $in;
    foreach (['requirements', 'responsibilities', 'benefits'] as $f) {
        if (array_key_exists($f, $row)) {
            $row[$f] = ep_job_bullets_encode($row[$f]);
        }
    }
    foreach (['salary_min', 'salary_max'] as $f) {
        if (array_key_exists($f, $row) && (int) $row[$f] <= 0) {
            $row[$f] = null;
        }
    }
    if (array_key_exists('description', $row) && $row['description'] !== null) {
        $row['description'] = api_clean_html($row['description']);
    }
    unset($row['slug']);
    return $row;
}

function api_job_check_salary(array $row, ?array $cur): void
{
    $min = array_key_exists('salary_min', $row) ? $row['salary_min'] : ($cur['salary_min'] ?? null);
    $max = array_key_exists('salary_max', $row) ? $row['salary_max'] : ($cur['salary_max'] ?? null);
    if ($min !== null && $max !== null && (int) $min > (int) $max) {
        api_error(422, 'validation_failed', 'One or more fields are invalid.', ['fields' => ['salary_min' => 'Must not exceed salary_max.']]);
    }
}

/**
 * Setting a job's status through create/update is publishing too, so it needs the same scope as
 * /publish, /unpublish and /close. Without this, jobs:update alone could publish with
 * PATCH {"status":"Active"}.
 */
function api_job_require_status_right(): void
{
    api_authorize('job_publishing', 'update');
}

/**
 * DELETE /jobs/{id} requires job_publishing:update on top of jobs:delete. A key that pre-dates the
 * scope (no job_publishing row) and could delete jobs keeps that ability.
 */
function api_job_require_close_right(): void
{
    if (api_ctx('legacy_close')) {
        return;
    }
    api_authorize('job_publishing', 'update');
}

function api_jobs_create(array $p): void
{
    global $m;
    $in = api_validate(api_body(), api_job_spec(), false);
    if (isset($in['status']) && $in['status'] !== 'Draft') {
        api_job_require_status_right();
    }
    $row = api_job_row($in);
    api_job_check_salary($row, null);

    $row['slug'] = api_unique_slug('ep_jobs', ($in['slug'] ?? '') !== '' ? $in['slug'] : $in['title'], 180);
    $row += ['status' => 'Draft'];
    $row['posted_at'] = $row['status'] === 'Active' ? api_now() : null;

    $id = $m->insert('ep_jobs', $row);
    if (!$id) {
        api_error(500, 'create_failed', 'The job could not be created.');
    }
    ep_webhook_emit('job.created', (int) $id);
    if ($row['status'] === 'Active') {
        ep_webhook_emit('job.published', (int) $id);
    }
    header('Location: ' . api_self_url('/jobs/' . (int) $id));
    api_ok(api_job_format(api_job_fetch((int) $id)), [], 201);
}

function api_jobs_update(array $p): void
{
    global $m;
    $id = (int) $p[0];
    $cur = api_job_fetch($id);
    $in = api_validate(api_body(), api_job_spec(), true);
    if (!$in) {
        api_error(422, 'validation_failed', 'Provide at least one field to update.');
    }
    if (array_key_exists('title', $in) && $in['title'] === '') {
        api_error(422, 'validation_failed', 'One or more fields are invalid.', ['fields' => ['title' => 'This field cannot be empty.']]);
    }
    if (isset($in['status']) && $in['status'] !== $cur['status']) {
        api_job_require_status_right();
    }
    $row = api_job_row($in);
    api_job_check_salary($row, $cur);

    if (isset($in['slug']) && $in['slug'] !== '') {
        $row['slug'] = api_unique_slug('ep_jobs', $in['slug'], 180, $id);
    }
    foreach (['department', 'location', 'experience', 'summary', 'skills', 'meta_title', 'meta_description', 'apply_email'] as $f) {
        if (array_key_exists($f, $row) && $row[$f] === null) {
            $row[$f] = '';
        }
    }
    if (isset($row['status']) && $row['status'] === 'Active' && empty($cur['posted_at'])) {
        $row['posted_at'] = api_now();
    }
    $m->where('id', $id);
    $m->update('ep_jobs', $row);
    ep_webhook_emit('job.updated', $id);
    if (isset($row['status']) && $row['status'] === 'Active' && $cur['status'] !== 'Active') {
        ep_webhook_emit('job.published', $id);
    }
    api_ok(api_job_format(api_job_fetch($id)));
}

function api_job_set_status(int $id, string $status): void
{
    global $m;
    $cur = api_job_fetch($id);
    $upd = ['status' => $status];
    if ($status === 'Active' && empty($cur['posted_at'])) {
        $upd['posted_at'] = api_now();
    }
    $m->where('id', $id);
    $m->update('ep_jobs', $upd);
    ep_webhook_emit('job.updated', $id);
    if ($status === 'Active' && $cur['status'] !== 'Active') {
        ep_webhook_emit('job.published', $id);
    }
    api_ok(api_job_format(api_job_fetch($id)));
}

function api_jobs_publish(array $p): void
{
    api_job_set_status((int) $p[0], 'Active');
}

function api_jobs_unpublish(array $p): void
{
    api_job_set_status((int) $p[0], 'Draft');
}

function api_jobs_close(array $p): void
{
    api_job_set_status((int) $p[0], 'Closed');
}

function api_jobs_delete(array $p): void
{
    global $m;
    // DELETE closes the job (or removes it): jobs:delete alone is not enough, it needs the publishing scope as well.
    api_job_require_close_right();
    $id = (int) $p[0];
    $cur = api_job_fetch($id);
    if (api_q_bool('permanent')) {
        if ((int) $cur['applications_count'] > 0) {
            api_error(409, 'job_has_applications', 'This job has applications and cannot be permanently deleted. Close it instead.', [
                'applications_count' => (int) $cur['applications_count'],
            ]);
        }
        $snap = ep_webhook_build_data('job.updated', $id);
        $m->where('id', $id);
        $m->delete('ep_jobs');
        if ($snap) {
            ep_webhook_emit('job.deleted', $id, $snap);
        }
        api_no_content();
    }
    api_job_set_status($id, 'Closed');
}

function api_jobs_applications(array $p): void
{
    api_job_fetch((int) $p[0]);
    $_GET['job_id'] = (string) (int) $p[0];
    api_applications_list([]);
}
