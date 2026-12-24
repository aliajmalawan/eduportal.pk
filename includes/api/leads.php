<?php
/**
 * REST API v1 — Leads (table: ep_demo_leads).
 *
 *   GET    /leads                 list / search / filter
 *   POST   /leads                 create
 *   GET    /leads/{id}            fetch one
 *   PATCH  /leads/{id}            update (PUT is an alias)
 *   DELETE /leads/{id}            archive (soft delete; reversible)
 *   POST   /leads/{id}/assign     assign to an admin user (or clear)
 *   POST   /leads/{id}/restore    un-archive
 *   GET    /leads/{id}/history    audit trail
 */

function api_leads_routes(): array
{
    return [
        ['GET',    '/leads',                'leads', 'read',   'api_leads_list'],
        ['POST',   '/leads',                'leads', 'create', 'api_leads_create'],
        ['GET',    '/leads/{id}',           'leads', 'read',   'api_leads_get'],
        ['PATCH',  '/leads/{id}',           'leads', 'update', 'api_leads_update'],
        ['PUT',    '/leads/{id}',           'leads', 'update', 'api_leads_update'],
        ['DELETE', '/leads/{id}',           'leads', 'delete', 'api_leads_archive'],
        ['POST',   '/leads/{id}/assign',    'leads', 'update', 'api_leads_assign'],
        ['POST',   '/leads/{id}/restore',   'leads', 'update', 'api_leads_restore'],
        ['GET',    '/leads/{id}/history',   'leads', 'read',   'api_leads_history'],
    ];
}

function api_lead_statuses(): array
{
    return ['new', 'contacted', 'qualified', 'closed', 'spam'];
}

function api_lead_actor(): array
{
    $key = api_ctx('key');
    return ['api', 'api:' . ($key ? $key['name'] : 'unknown')];
}

function api_lead_format(array $r): array
{
    return [
        'id' => (int) $r['id'],
        'institute_name' => $r['institute_name'],
        'contact_name' => $r['contact_name'],
        'designation' => $r['designation'],
        'student_count' => $r['student_count'],
        'country_code' => $r['country_code'],
        'whatsapp' => $r['whatsapp'],
        'whatsapp_full' => $r['whatsapp_full'],
        'source' => $r['source_page'],
        'status' => $r['status'],
        'admin_notes' => $r['admin_notes'],
        'assigned_to' => !empty($r['assigned_to']) ? [
            'id' => (int) $r['assigned_to'],
            'name' => $r['assignee_name'] ?? null,
        ] : null,
        'assigned_at' => api_iso($r['assigned_at'] ?? null),
        'archived' => !empty($r['archived_at']),
        'archived_at' => api_iso($r['archived_at'] ?? null),
        'created_at' => api_iso($r['created_at']),
        'updated_at' => api_iso($r['updated_at']),
    ];
}

const API_LEAD_SELECT = 'l.*, u.name AS assignee_name';
const API_LEAD_FROM = 'ep_demo_leads l LEFT JOIN ep_admin_users u ON u.id = l.assigned_to';

function api_lead_fetch(int $id, bool $forUpdate = false): array
{
    global $m;
    $rows = $m->rawQuery('SELECT ' . API_LEAD_SELECT . ' FROM ' . API_LEAD_FROM . ' WHERE l.id = ? LIMIT 1', [$id]);
    if (!$rows) {
        api_error(404, 'lead_not_found', 'Lead not found.');
    }
    return $rows[0];
}

function api_leads_list(array $p): void
{
    $where = [];
    $params = [];

    $status = api_q_enum_list('status', api_lead_statuses(), true);
    if ($status) {
        $where[] = 'l.status IN (' . implode(',', array_fill(0, count($status), '?')) . ')';
        $params = array_merge($params, $status);
    }
    if (($v = api_q('source')) !== '') {
        $where[] = 'l.source_page LIKE ?';
        $params[] = api_like($v);
    }
    if (($v = api_q('institute')) !== '') {
        $where[] = 'l.institute_name LIKE ?';
        $params[] = api_like($v);
    }
    $assigned = api_q('assigned_to', 190);
    if ($assigned === 'unassigned') {
        $where[] = 'l.assigned_to IS NULL';
    } elseif ($assigned !== '') {
        $uid = api_resolve_admin_user($assigned);
        $where[] = 'l.assigned_to = ?';
        $params[] = $uid;
    }
    if (($v = api_q_date('created_from')) !== '') {
        $where[] = 'l.created_at >= ?';
        $params[] = $v . ' 00:00:00';
    }
    if (($v = api_q_date('created_to')) !== '') {
        $where[] = 'l.created_at <= ?';
        $params[] = $v . ' 23:59:59';
    }
    if (($q = api_q('q')) !== '') {
        $like = api_like($q);
        $where[] = '(l.institute_name LIKE ? OR l.contact_name LIKE ? OR l.whatsapp_full LIKE ? OR l.designation LIKE ? OR l.admin_notes LIKE ?)';
        array_push($params, $like, $like, $like, $like, $like);
    }
    // Archived leads are hidden unless asked for.
    $arch = api_q('archived', 8);
    if ($arch === 'only') {
        $where[] = 'l.archived_at IS NOT NULL';
    } elseif ($arch !== 'include') {
        $where[] = 'l.archived_at IS NULL';
    }

    api_list(
        API_LEAD_SELECT,
        API_LEAD_FROM,
        $where,
        $params,
        ['created_at' => 'l.created_at', 'updated_at' => 'l.updated_at', 'institute_name' => 'l.institute_name', 'status' => 'l.status'],
        'created_at',
        'desc',
        'api_lead_format'
    );
}

function api_leads_get(array $p): void
{
    api_ok(api_lead_format(api_lead_fetch((int) $p[0])));
}

function api_lead_spec(): array
{
    return [
        'institute_name' => ['type' => 'string', 'max' => 200, 'required' => true],
        'contact_name' => ['type' => 'string', 'max' => 120, 'required' => true],
        'designation' => ['type' => 'string', 'max' => 120],
        'student_count' => ['type' => 'string', 'max' => 40, 'nullable' => true],
        'country_code' => ['type' => 'string', 'max' => 10, 'nullable' => true],
        'whatsapp' => ['type' => 'string', 'max' => 30, 'nullable' => true],
        'whatsapp_full' => ['type' => 'phone', 'max' => 30, 'required' => true],
        'source' => ['type' => 'string', 'max' => 255, 'nullable' => true],
        'status' => ['type' => 'enum', 'enum' => api_lead_statuses()],
        'admin_notes' => ['type' => 'text', 'max' => 5000, 'nullable' => true],
    ];
}

function api_leads_create(array $p): void
{
    global $m;
    $in = api_validate(api_body(), api_lead_spec() + ['assigned_to' => ['type' => 'string', 'max' => 190, 'nullable' => true]], false);

    $key = api_ctx('key');
    $assignee = null;
    if (isset($in['assigned_to']) && $in['assigned_to'] !== '') {
        $assignee = api_resolve_admin_user((string) $in['assigned_to']);
    }
    $now = api_now();
    $row = [
        'institute_name' => $in['institute_name'],
        'student_count' => $in['student_count'] ?? null,
        'contact_name' => $in['contact_name'],
        'designation' => $in['designation'] ?? '',
        'country_code' => $in['country_code'] ?? null,
        'whatsapp' => $in['whatsapp'] ?? null,
        'whatsapp_full' => $in['whatsapp_full'],
        'source_page' => $in['source'] ?? ('api:' . ($key['app_name'] !== '' ? $key['app_name'] : $key['name'])),
        'ip_address' => null,
        'user_agent' => mb_substr('api:' . $key['name'], 0, 500),
        'status' => $in['status'] ?? 'new',
        'admin_notes' => $in['admin_notes'] ?? null,
        'assigned_to' => $assignee,
        'assigned_at' => $assignee ? $now : null,
    ];
    $id = $m->insert('ep_demo_leads', $row);
    if (!$id) {
        api_error(500, 'create_failed', 'The lead could not be created.');
    }
    [$at, $label] = api_lead_actor();
    api_lead_history_log((int) $id, 'created', null, null, $row['status'], $at, $label);
    if ($assignee) {
        api_lead_history_log((int) $id, 'assigned', 'assigned_to', null, (string) $assignee, $at, $label);
    }
    ep_webhook_emit('lead.created', (int) $id);
    header('Location: ' . api_self_url('/leads/' . (int) $id));
    api_ok(api_lead_format(api_lead_fetch((int) $id)), [], 201);
}

function api_leads_update(array $p): void
{
    global $m;
    $id = (int) $p[0];
    $cur = api_lead_fetch($id);

    $spec = api_lead_spec();
    $in = api_validate(api_body(), $spec, true);
    if (!$in) {
        api_error(422, 'validation_failed', 'Provide at least one field to update.');
    }

    $update = [];
    foreach ($in as $field => $val) {
        $col = $field === 'source' ? 'source_page' : $field;
        if ($field === 'institute_name' || $field === 'contact_name' || $field === 'whatsapp_full') {
            if ($val === '') {
                api_error(422, 'validation_failed', 'One or more fields are invalid.', ['fields' => [$field => 'This field cannot be empty.']]);
            }
        }
        if ($field === 'designation' && $val === null) {
            $val = '';
        }
        $update[$col] = $val;
    }
    if ($update) {
        $m->where('id', $id);
        $m->update('ep_demo_leads', $update);
    }

    [$at, $label] = api_lead_actor();
    foreach ($update as $col => $val) {
        if ((string) ($cur[$col] ?? '') !== (string) ($val ?? '')) {
            $event = $col === 'status' ? 'status_changed' : ($col === 'admin_notes' ? 'note_changed' : 'updated');
            $mask = $col === 'admin_notes' ? ['(text)', '(text)'] : [$cur[$col] ?? null, $val];
            api_lead_history_log($id, $event, $col, $mask[0], $mask[1], $at, $label);
        }
    }
    ep_webhook_emit('lead.updated', $id);
    api_ok(api_lead_format(api_lead_fetch($id)));
}

function api_leads_archive(array $p): void
{
    global $m;
    $id = (int) $p[0];
    $cur = api_lead_fetch($id);
    if (empty($cur['archived_at'])) {
        $m->where('id', $id);
        $m->update('ep_demo_leads', ['archived_at' => api_now()]);
        [$at, $label] = api_lead_actor();
        api_lead_history_log($id, 'archived', null, null, null, $at, $label);
        ep_webhook_emit('lead.deleted', $id);
    }
    api_ok(api_lead_format(api_lead_fetch($id)));
}

function api_leads_restore(array $p): void
{
    global $m;
    $id = (int) $p[0];
    $cur = api_lead_fetch($id);
    if (!empty($cur['archived_at'])) {
        $m->rawQuery('UPDATE ep_demo_leads SET archived_at = NULL WHERE id = ?', [$id]);
        [$at, $label] = api_lead_actor();
        api_lead_history_log($id, 'restored', null, null, null, $at, $label);
        ep_webhook_emit('lead.updated', $id);
    }
    api_ok(api_lead_format(api_lead_fetch($id)));
}

/** Accepts an admin user id or email; 422 if it does not match an active admin user. */
function api_resolve_admin_user(string $ref): int
{
    global $m;
    $ref = trim($ref);
    if (ctype_digit($ref)) {
        $rows = $m->rawQuery('SELECT id FROM ep_admin_users WHERE id = ? AND is_active = 1 LIMIT 1', [(int) $ref]);
    } else {
        $rows = $m->rawQuery('SELECT id FROM ep_admin_users WHERE email = ? AND is_active = 1 LIMIT 1', [$ref]);
    }
    if (!$rows) {
        api_error(422, 'invalid_assignee', 'No active EduPortal user matches that id or email.');
    }
    return (int) $rows[0]['id'];
}

function api_leads_assign(array $p): void
{
    global $m;
    $id = (int) $p[0];
    $cur = api_lead_fetch($id);
    $in = api_validate(api_body(), ['assigned_to' => ['type' => 'string', 'max' => 190, 'nullable' => true, 'required' => true]], false);

    $new = null;
    if ($in['assigned_to'] !== null && $in['assigned_to'] !== '') {
        $new = api_resolve_admin_user((string) $in['assigned_to']);
    }
    $m->rawQuery('UPDATE ep_demo_leads SET assigned_to = ?, assigned_at = ? WHERE id = ?', [$new, $new ? api_now() : null, $id]);

    [$at, $label] = api_lead_actor();
    if ((string) ($cur['assigned_to'] ?? '') !== (string) ($new ?? '')) {
        api_lead_history_log($id, $new ? 'assigned' : 'unassigned', 'assigned_to', $cur['assigned_to'] ?? null, $new === null ? null : (string) $new, $at, $label);
        ep_webhook_emit('lead.updated', $id);
    }
    api_ok(api_lead_format(api_lead_fetch($id)));
}

function api_leads_history(array $p): void
{
    global $m;
    $id = (int) $p[0];
    api_lead_fetch($id);
    $rows = $m->rawQuery('SELECT * FROM ep_lead_history WHERE lead_id = ? ORDER BY id DESC LIMIT 500', [$id]);
    $out = [];
    foreach ((array) $rows as $r) {
        $out[] = [
            'id' => (int) $r['id'],
            'event' => $r['event'],
            'field' => $r['field_name'],
            'old_value' => $r['old_value'],
            'new_value' => $r['new_value'],
            'actor' => $r['actor_label'],
            'actor_type' => $r['actor_type'],
            'created_at' => api_iso($r['created_at']),
        ];
    }
    api_ok($out, ['count' => count($out)]);
}

/** Absolute URL of an API path, for Location headers. */
function api_self_url(string $path): string
{
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $uri = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
    $pos = strpos($uri, '/api/v1');
    $base = $pos === false ? '/api/v1' : substr($uri, 0, $pos + 7);
    return $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . $base . $path;
}
