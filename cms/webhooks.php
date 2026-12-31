<?php
/**
 * Admin — Integrations → Webhooks.
 *
 * Configure the endpoints that receive EduPortal events (lead.created,
 * blog.published, job_application.created …). Events are written to a
 * database outbox and delivered by scripts/webhook-worker.php with retries,
 * so a receiver being down never loses an event. See includes/api/webhooks.php.
 */
require_once __DIR__ . '/includes/layout.php';
require_once dirname(__DIR__) . '/includes/api/core.php';
global $m;

const WHK_PAGE = 'webhooks.php';

function whk_dt(?string $v): string
{
    if (!$v || strpos($v, '0000-00-00') === 0) {
        return '—';
    }
    $ts = strtotime($v);
    return $ts ? date('M j, Y H:i:s', $ts) : '—';
}

function whk_get(int $id): ?array
{
    global $m;
    $r = $m->rawQuery('SELECT * FROM ep_webhooks WHERE id = ? LIMIT 1', [$id]);
    return $r ? $r[0] : null;
}

/** @return array{0:array<string,mixed>,1:array<int,string>} */
function whk_read_form(): array
{
    $errors = [];
    $name = mb_substr(trim((string) ($_POST['name'] ?? '')), 0, 120);
    if ($name === '') {
        $errors[] = 'Give the integration a name.';
    }
    $url = trim((string) ($_POST['url'] ?? ''));
    if (mb_strlen($url) > 500) {
        $errors[] = 'The URL is too long (500 characters max).';
    } else {
        [$urlErr] = ep_webhook_check_url($url);
        if ($urlErr !== null) {
            $errors[] = $urlErr;
        }
    }
    $valid = ep_webhook_all_event_types();
    $events = array_values(array_intersect($valid, is_array($_POST['events'] ?? null) ? array_map('strval', $_POST['events']) : []));
    if (!$events) {
        $errors[] = 'Subscribe to at least one event.';
    }
    $max = (int) ($_POST['max_attempts'] ?? 6);
    $timeout = (int) ($_POST['timeout_seconds'] ?? 10);
    $backoff = (int) ($_POST['backoff_seconds'] ?? 30);
    if ($max < 1 || $max > 12) {
        $errors[] = 'Attempts must be between 1 and 12.';
    }
    if ($timeout < 3 || $timeout > 30) {
        $errors[] = 'Timeout must be between 3 and 30 seconds.';
    }
    if ($backoff < 5 || $backoff > 3600) {
        $errors[] = 'First-retry delay must be between 5 and 3600 seconds.';
    }
    $profile = (string) ($_POST['payload_profile'] ?? EP_WEBHOOK_PROFILE_FULL);
    if (!isset(ep_webhook_profiles()[$profile])) {
        $errors[] = 'Unknown payload profile.';
        $profile = EP_WEBHOOK_PROFILE_FULL;
    }
    if ($profile === EP_WEBHOOK_PROFILE_RECRUITMENT && !array_filter($events, static fn($e) => strpos($e, 'job') === 0)) {
        $errors[] = 'The recruitment minimal profile only carries job and job application events; subscribe to at least one of them.';
    }
    $row = [
        'name' => $name,
        'url' => $url,
        'events' => json_encode($events),
        'is_active' => !empty($_POST['is_active']) ? 1 : 0,
        'max_attempts' => max(1, min(12, $max)),
        'timeout_seconds' => max(3, min(30, $timeout)),
        'backoff_seconds' => max(5, min(3600, $backoff)),
    ];
    if (ep_webhook_profile_supported()) {
        $row['payload_profile'] = $profile;
    } elseif ($profile !== EP_WEBHOOK_PROFILE_FULL) {
        $errors[] = 'Payload profiles are not installed yet: run scripts/add-recruitment-scopes.sql first.';
    }
    return [$row, $errors];
}

function whk_new_secret(): string
{
    return 'whsec_' . bin2hex(random_bytes(32));
}

/* ------------------------------ POST ------------------------------ */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    cms_require_permission('api.manage');
    if (!cms_verify_csrf($_POST['_csrf'] ?? null)) {
        cms_flash('error', 'Invalid request token.');
        header('Location: ' . WHK_PAGE);
        exit;
    }
    $action = (string) ($_POST['action'] ?? '');
    $id = (int) ($_POST['id'] ?? 0);

    if ($action === 'create') {
        [$data, $errors] = whk_read_form();
        if ($errors) {
            cms_flash('error', implode(' ', $errors));
            header('Location: ' . WHK_PAGE);
            exit;
        }
        $secret = whk_new_secret();
        $data['secret'] = $secret;
        $data['created_by'] = (int) (cms_user()['id'] ?? 0) ?: null;
        $newId = $m->insert('ep_webhooks', $data);
        if (!$newId) {
            cms_flash('error', 'The webhook could not be created.');
            header('Location: ' . WHK_PAGE);
            exit;
        }
        api_audit('webhook.create', 'webhook', (int) $newId, (string) ($data['name'] ?? ''));
        $_SESSION['whk_reveal'] = ['id' => (int) $newId, 'secret' => $secret, 'event' => 'created'];
        header('Location: ' . WHK_PAGE . '?webhook=' . (int) $newId);
        exit;
    }

    $hook = $id > 0 ? whk_get($id) : null;
    if (!$hook) {
        cms_flash('error', 'Webhook not found.');
        header('Location: ' . WHK_PAGE);
        exit;
    }
    $back = WHK_PAGE . '?webhook=' . $id;

    if ($action === 'update') {
        [$data, $errors] = whk_read_form();
        if ($errors) {
            cms_flash('error', implode(' ', $errors));
        } else {
            $m->where('id', $id);
            $m->update('ep_webhooks', $data);
            api_audit('webhook.update', 'webhook', $id, 'Settings changed');
            cms_flash('success', 'Webhook saved.');
        }
    } elseif ($action === 'toggle') {
        $m->where('id', $id);
        $m->update('ep_webhooks', ['is_active' => $hook['is_active'] ? 0 : 1]);
        api_audit($hook['is_active'] ? 'webhook.pause' : 'webhook.activate', 'webhook', $id);
        cms_flash('success', $hook['is_active'] ? 'Webhook paused. Events are not queued while it is inactive.' : 'Webhook activated.');
    } elseif ($action === 'rotate') {
        $secret = whk_new_secret();
        $m->where('id', $id);
        $m->update('ep_webhooks', ['secret' => $secret]);
        api_audit('webhook.rotate_secret', 'webhook', $id);
        $_SESSION['whk_reveal'] = ['id' => $id, 'secret' => $secret, 'event' => 'rotated'];
    } elseif ($action === 'delete') {
        $m->where('id', $id);
        $m->delete('ep_webhooks');
        api_audit('webhook.delete', 'webhook', $id, (string) ($hook['name'] ?? ''));
        cms_flash('success', 'Webhook deleted along with its delivery log.');
        $back = WHK_PAGE;
    } elseif ($action === 'test') {
        // Sent immediately so the admin sees the receiver's answer; this is an
        // admin click, not a visitor request.
        $eventId = 'evt_' . bin2hex(random_bytes(12));
        $payload = json_encode([
            'id' => $eventId, 'type' => 'webhook.test', 'created_at' => gmdate('c'), 'api_version' => 'v1',
            'data' => ['message' => 'Test event from the EduPortal admin panel.', 'webhook_id' => $id],
        ], JSON_UNESCAPED_SLASHES);
        $pk = $m->insert('ep_webhook_events', ['event_id' => $eventId, 'event_type' => 'webhook.test', 'resource_id' => $id, 'payload' => $payload]);
        $m->rawQuery("INSERT INTO ep_webhook_deliveries (webhook_id, event_pk, event_id, event_type, status, next_attempt_at, locked_until)
                      VALUES (?, ?, ?, 'webhook.test', 'sending', NOW(), DATE_ADD(NOW(), INTERVAL 60 SECOND))", [$id, (int) $pk, $eventId]);
        $did = (int) $m->getInsertId();
        if ($did < 1) {
            $r = $m->rawQuery('SELECT id FROM ep_webhook_deliveries WHERE event_pk = ? LIMIT 1', [(int) $pk]);
            $did = (int) ($r[0]['id'] ?? 0);
        }
        $row = $m->rawQuery('SELECT * FROM ep_webhook_deliveries WHERE id = ?', [$did]);
        $ok = $row ? ep_webhook_deliver($row[0]) : false;
        $res = $m->rawQuery('SELECT response_code, error FROM ep_webhook_deliveries WHERE id = ?', [$did]);
        $codeTxt = $res && $res[0]['response_code'] ? 'HTTP ' . (int) $res[0]['response_code'] : ($res[0]['error'] ?? 'no response');
        cms_flash($ok ? 'success' : 'error', $ok ? 'Test delivered — receiver answered ' . $codeTxt . '.' : 'Test failed — ' . $codeTxt . '. See the delivery log below.');
    } elseif ($action === 'retry' || $action === 'retry_failed') {
        if ($action === 'retry') {
            $m->rawQuery("UPDATE ep_webhook_deliveries SET status = 'pending', attempts = 0, next_attempt_at = NOW(), locked_until = NULL
                          WHERE id = ? AND webhook_id = ? AND status IN ('failed','retrying')", [(int) ($_POST['delivery'] ?? 0), $id]);
        } else {
            $m->rawQuery("UPDATE ep_webhook_deliveries SET status = 'pending', attempts = 0, next_attempt_at = NOW(), locked_until = NULL
                          WHERE webhook_id = ? AND status = 'failed'", [$id]);
        }
        cms_flash('success', 'Queued for another attempt. The worker picks it up within a minute.');
    }
    header('Location: ' . $back);
    exit;
}

/* ------------------------------ Render ------------------------------ */
function whk_badge(string $status): string
{
    $map = ['success' => 'bg-success', 'failed' => 'bg-danger', 'retrying' => 'bg-warning text-dark', 'pending' => 'bg-secondary', 'sending' => 'bg-info text-dark'];
    return '<span class="badge ' . ($map[$status] ?? 'bg-light text-dark') . '">' . ep_h(ucfirst($status)) . '</span>';
}

function whk_event_checkboxes(array $selected): void
{
    foreach (ep_webhook_event_catalog() as $group) {
        echo '<div class="mb-2"><div class="fw-semibold small text-muted text-uppercase mb-1">' . ep_h($group['label']) . '</div>';
        foreach ($group['events'] as $type => $label) {
            $on = in_array($type, $selected, true) ? ' checked' : '';
            echo '<div class="form-check"><input class="form-check-input" type="checkbox" name="events[]" value="' . ep_h($type) . '" id="ev_' . ep_h($type) . '"' . $on . '>'
               . '<label class="form-check-label" for="ev_' . ep_h($type) . '"><code>' . ep_h($type) . '</code> <span class="text-muted small">— ' . ep_h($label) . '</span></label></div>';
        }
        echo '</div>';
    }
}

function whk_form_fields(?array $h): void
{
    $events = $h ? (array) json_decode((string) $h['events'], true) : ['lead.created'];
    ?>
    <?php if (!$h): ?>
    <div class="alert alert-light border d-flex flex-wrap align-items-center justify-content-between gap-2 py-2 mb-3">
      <span class="small"><i class="bi bi-lightning-charge me-1"></i><strong>Quick start:</strong> Awan Solution Unified Inbox receives new and updated leads.</span>
      <button type="button" class="btn btn-sm btn-outline-primary" id="whkPresetAwan">Unified Inbox preset</button>
    </div>
    <?php endif; ?>
    <div class="row g-3">
      <div class="col-md-5"><label class="form-label">Integration name <span class="text-danger">*</span></label>
        <input type="text" name="name" class="form-control" maxlength="120" required value="<?= ep_h($h['name'] ?? '') ?>" placeholder="e.g. Awan Solution Unified Inbox"></div>
      <div class="col-md-7"><label class="form-label">Webhook URL <span class="text-danger">*</span></label>
        <input type="url" name="url" class="form-control font-monospace" maxlength="500" required value="<?= ep_h($h['url'] ?? '') ?>" placeholder="https://inbox.example.com/hooks/eduportal">
        <div class="form-text">Must be https and publicly reachable (private/internal addresses are refused).</div></div>
      <div class="col-md-4"><label class="form-label">Max delivery attempts</label>
        <input type="number" name="max_attempts" class="form-control" min="1" max="12" value="<?= (int) ($h['max_attempts'] ?? 6) ?>"></div>
      <div class="col-md-4"><label class="form-label">Timeout (seconds)</label>
        <input type="number" name="timeout_seconds" class="form-control" min="3" max="30" value="<?= (int) ($h['timeout_seconds'] ?? 10) ?>"></div>
      <div class="col-md-4"><label class="form-label">First retry after (seconds)</label>
        <input type="number" name="backoff_seconds" class="form-control" min="5" max="3600" value="<?= (int) ($h['backoff_seconds'] ?? 30) ?>">
        <div class="form-text">Doubles each retry (30 s, 1 m, 2 m, 4 m…), capped at 6 h.</div></div>
      <?php if (ep_webhook_profile_supported()): ?>
      <div class="col-12"><label class="form-label">Payload profile</label>
        <select name="payload_profile" class="form-select">
          <?php foreach (ep_webhook_profiles() as $pv => $pl): ?>
            <option value="<?= ep_h($pv) ?>"<?= ($h['payload_profile'] ?? EP_WEBHOOK_PROFILE_FULL) === $pv ? ' selected' : '' ?>><?= ep_h($pl) ?></option>
          <?php endforeach; ?>
        </select>
        <div class="form-text">Use "Recruitment minimal" for an AI/automation receiver: it never gets e-mail, phone, salary, notes, documents or lead data.</div></div>
      <?php endif; ?>
      <div class="col-12"><label class="form-label fw-semibold">Event subscriptions</label><?php whk_event_checkboxes($events); ?></div>
      <div class="col-12"><div class="form-check form-switch">
        <input class="form-check-input" type="checkbox" role="switch" name="is_active" value="1" id="whkActive"<?= !$h || $h['is_active'] ? ' checked' : '' ?>>
        <label class="form-check-label" for="whkActive">Active</label></div></div>
    </div>
    <?php
}

$hookId = (int) ($_GET['webhook'] ?? 0);
$detail = $hookId > 0 ? whk_get($hookId) : null;
if ($hookId > 0 && !$detail) {
    cms_flash('error', 'Webhook not found.');
    header('Location: ' . WHK_PAGE);
    exit;
}
$reveal = null;
if (!empty($_SESSION['whk_reveal']) && $detail && (int) $_SESSION['whk_reveal']['id'] === (int) $detail['id']) {
    $reveal = $_SESSION['whk_reveal'];
}
unset($_SESSION['whk_reveal']);

cms_page_start('Webhooks', 'api.manage', 'api.manage', false, 'Outgoing events to external apps');
?>
<ul class="nav nav-pills mb-4 gap-1">
  <li class="nav-item"><a class="nav-link" href="api-management.php"><i class="bi bi-key me-1"></i>API keys</a></li>
  <li class="nav-item"><a class="nav-link active" href="<?= WHK_PAGE ?>"><i class="bi bi-broadcast me-1"></i>Webhooks</a></li>
</ul>

<?php if ($reveal): ?>
<div class="alert alert-warning border-0 shadow-sm">
  <h6 class="fw-bold mb-2"><i class="bi bi-exclamation-triangle-fill me-1"></i>Signing secret <?= $reveal['event'] === 'created' ? 'created' : 'rotated' ?> — copy it now. It will not be shown again.</h6>
  <div class="input-group">
    <input type="text" readonly class="form-control font-monospace" id="whkSecret" value="<?= ep_h($reveal['secret']) ?>" onclick="this.select()">
    <button type="button" class="btn btn-dark" data-copy-target="#whkSecret"><i class="bi bi-clipboard me-1"></i>Copy secret</button>
  </div>
  <p class="small text-muted mt-2 mb-0">The receiver verifies <code>X-EduPortal-Signature</code> with this secret. After a rotation the old secret stops signing immediately — update the receiver first or expect failures until you do.</p>
</div>
<?php endif; ?>

<?php if ($detail): $w = $detail; $wid = (int) $w['id'];
    $filter = (string) ($_GET['status'] ?? '');
    $sql = 'SELECT id, event_id, event_type, status, attempts, response_code, error, duration_ms, next_attempt_at, last_attempt_at, created_at FROM ep_webhook_deliveries WHERE webhook_id = ?';
    $params = [$wid];
    if (in_array($filter, ['pending', 'sending', 'retrying', 'success', 'failed'], true)) {
        $sql .= ' AND status = ?';
        $params[] = $filter;
    }
    $deliveries = $m->rawQuery($sql . ' ORDER BY id DESC LIMIT 100', $params);
    $counts = [];
    foreach ((array) $m->rawQuery('SELECT status, COUNT(*) AS c FROM ep_webhook_deliveries WHERE webhook_id = ? GROUP BY status', [$wid]) as $r) {
        $counts[$r['status']] = (int) $r['c'];
    }
    $viewId = (int) ($_GET['delivery'] ?? 0);
    $view = $viewId > 0 ? $m->rawQuery('SELECT d.*, e.payload FROM ep_webhook_deliveries d JOIN ep_webhook_events e ON e.id = d.event_pk WHERE d.id = ? AND d.webhook_id = ?', [$viewId, $wid]) : [];
?>
<div class="mb-3"><a href="<?= WHK_PAGE ?>" class="text-decoration-none small"><i class="bi bi-arrow-left me-1"></i>All webhooks</a></div>
<div class="card ep-card shadow-sm border-0 mb-4"><div class="card-body p-4">
  <div class="d-flex flex-wrap justify-content-between align-items-start gap-3">
    <div>
      <h4 class="mb-1"><?= ep_h($w['name']) ?> <?= $w['is_active'] ? '<span class="badge bg-success">Active</span>' : '<span class="badge bg-secondary">Inactive</span>' ?></h4>
      <code class="text-break"><?= ep_h($w['url']) ?></code>
      <div class="small text-muted mt-2">Signing secret: <code><?= ep_h(substr((string) $w['secret'], 0, 10)) ?>••••••••</code> ·
        Last delivery: <?= ep_h(whk_dt($w['last_delivery_at'])) ?><?= $w['last_response_code'] ? ' (HTTP ' . (int) $w['last_response_code'] . ')' : '' ?> ·
        Consecutive failures: <?= (int) $w['consecutive_failures'] ?></div>
    </div>
    <div class="d-flex flex-wrap gap-2">
      <?php foreach ([['test', 'btn-outline-primary', 'send', 'Send test', null], ['toggle', 'btn-outline-secondary', $w['is_active'] ? 'pause-circle' : 'play-circle', $w['is_active'] ? 'Pause' : 'Activate', null],
                      ['rotate', 'btn-outline-warning', 'arrow-repeat', 'Rotate secret', 'Rotate the signing secret? The old secret stops working immediately.'],
                      ['delete', 'btn-outline-danger', 'trash', 'Delete', 'Delete this webhook and its delivery log?']] as [$act, $cls, $ic, $lbl, $conf]): ?>
      <form method="post"<?= $conf ? ' onsubmit="return confirm(' . ep_h(json_encode($conf)) . ');"' : '' ?>>
        <input type="hidden" name="_csrf" value="<?= ep_h(cms_csrf()) ?>"><input type="hidden" name="action" value="<?= $act ?>"><input type="hidden" name="id" value="<?= $wid ?>">
        <button class="btn <?= $cls ?>"><i class="bi bi-<?= $ic ?> me-1"></i><?= $lbl ?></button>
      </form>
      <?php endforeach; ?>
    </div>
  </div>
</div></div>

<form method="post" class="card ep-card shadow-sm border-0 mb-4">
  <div class="card-header bg-white border-0 pt-4 px-4"><h5 class="mb-0 fw-semibold">Settings</h5></div>
  <div class="card-body px-4">
    <input type="hidden" name="_csrf" value="<?= ep_h(cms_csrf()) ?>"><input type="hidden" name="action" value="update"><input type="hidden" name="id" value="<?= $wid ?>">
    <?php whk_form_fields($w); ?>
  </div>
  <div class="card-footer bg-light border-0 px-4 py-3 text-end"><button class="btn btn-primary"><i class="bi bi-check-lg me-1"></i>Save changes</button></div>
</form>

<?php if ($view): $v = $view[0]; ?>
<div class="card ep-card shadow-sm border-0 mb-4"><div class="card-body p-4">
  <div class="d-flex justify-content-between"><h5 class="fw-semibold">Delivery #<?= (int) $v['id'] ?> · <code><?= ep_h($v['event_type']) ?></code> <?= whk_badge($v['status']) ?></h5>
    <a class="btn-close" href="<?= WHK_PAGE ?>?webhook=<?= $wid ?>"></a></div>
  <div class="small text-muted mb-2">Event <code><?= ep_h($v['event_id']) ?></code> · attempts <?= (int) $v['attempts'] ?> · response <?= $v['response_code'] ? (int) $v['response_code'] : '—' ?> · <?= (int) $v['duration_ms'] ?> ms<?= $v['error'] ? ' · ' . ep_h($v['error']) : '' ?></div>
  <?php if ($v['response_snippet'] !== null && $v['response_snippet'] !== ''): ?><div class="small"><strong>Receiver response:</strong> <code class="text-break"><?= ep_h($v['response_snippet']) ?></code></div><?php endif; ?>
  <div class="small fw-semibold mt-3">Payload sent</div>
  <pre class="bg-dark text-light rounded p-3 small mb-0" style="max-height:340px;overflow:auto"><?= ep_h((string) json_encode(json_decode((string) $v['payload']), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) ?></pre>
</div></div>
<?php endif; ?>

<div class="card ep-card shadow-sm border-0 mb-4">
  <div class="card-header bg-white border-0 pt-4 px-4 d-flex flex-wrap justify-content-between align-items-center gap-2">
    <h5 class="mb-0 fw-semibold">Delivery log <span class="text-muted small fw-normal">· latest 100 · kept 30 days</span></h5>
    <div class="d-flex gap-2">
      <?php if (!empty($counts['failed'])): ?>
      <form method="post"><input type="hidden" name="_csrf" value="<?= ep_h(cms_csrf()) ?>"><input type="hidden" name="action" value="retry_failed"><input type="hidden" name="id" value="<?= $wid ?>">
        <button class="btn btn-sm btn-outline-danger">Retry all failed (<?= (int) $counts['failed'] ?>)</button></form>
      <?php endif; ?>
      <form method="get"><input type="hidden" name="webhook" value="<?= $wid ?>">
        <select name="status" class="form-select form-select-sm" onchange="this.form.submit()">
          <option value="">All (<?= array_sum($counts) ?>)</option>
          <?php foreach (['success', 'retrying', 'pending', 'failed'] as $st): ?><option value="<?= $st ?>"<?= $filter === $st ? ' selected' : '' ?>><?= ucfirst($st) ?> (<?= (int) ($counts[$st] ?? 0) ?>)</option><?php endforeach; ?>
        </select></form>
    </div>
  </div>
  <div class="table-responsive">
    <table class="table table-sm table-hover align-middle mb-0">
      <thead class="table-light"><tr><th>#</th><th>Event</th><th>Status</th><th>Attempts</th><th>Response</th><th>Time</th><th>Last attempt</th><th>Next retry</th><th></th></tr></thead>
      <tbody>
      <?php if (!$deliveries): ?><tr><td colspan="9" class="text-center text-muted py-4">No deliveries yet.</td></tr><?php endif; ?>
      <?php foreach ($deliveries as $d): ?>
        <tr>
          <td class="small text-muted"><?= (int) $d['id'] ?></td>
          <td><code><?= ep_h($d['event_type']) ?></code><div class="small text-muted"><?= ep_h($d['event_id']) ?></div></td>
          <td><?= whk_badge($d['status']) ?></td>
          <td class="small"><?= (int) $d['attempts'] ?> / <?= (int) $w['max_attempts'] ?></td>
          <td class="small"><?= $d['response_code'] ? (int) $d['response_code'] : '—' ?><?= $d['error'] ? '<div class="text-danger" style="max-width:240px">' . ep_h($d['error']) . '</div>' : '' ?></td>
          <td class="small text-muted"><?= $d['duration_ms'] !== null ? (int) $d['duration_ms'] . ' ms' : '—' ?></td>
          <td class="small text-muted text-nowrap"><?= ep_h(whk_dt($d['last_attempt_at'])) ?></td>
          <td class="small text-muted text-nowrap"><?= in_array($d['status'], ['pending', 'retrying'], true) ? ep_h(whk_dt($d['next_attempt_at'])) : '—' ?></td>
          <td class="text-end text-nowrap">
            <a class="btn btn-sm btn-outline-secondary" href="<?= WHK_PAGE ?>?webhook=<?= $wid ?>&delivery=<?= (int) $d['id'] ?>">View</a>
            <?php if (in_array($d['status'], ['failed', 'retrying'], true)): ?>
            <form method="post" class="d-inline"><input type="hidden" name="_csrf" value="<?= ep_h(cms_csrf()) ?>"><input type="hidden" name="action" value="retry"><input type="hidden" name="id" value="<?= $wid ?>"><input type="hidden" name="delivery" value="<?= (int) $d['id'] ?>">
              <button class="btn btn-sm btn-outline-primary">Retry</button></form>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<?php else:
    $hooks = $m->rawQuery('SELECT w.*, (SELECT COUNT(*) FROM ep_webhook_deliveries d WHERE d.webhook_id = w.id AND d.status IN (\'pending\',\'retrying\',\'sending\')) AS queued,
                                  (SELECT COUNT(*) FROM ep_webhook_deliveries d WHERE d.webhook_id = w.id AND d.status = \'failed\') AS dead
                           FROM ep_webhooks w ORDER BY w.id DESC');
    $lastRun = $m->rawQuery("SELECT MAX(last_attempt_at) AS t FROM ep_webhook_deliveries");
?>
<div class="alert alert-light border small">
  <i class="bi bi-clock-history me-1"></i><strong>Delivery worker:</strong> add a cron job that runs every minute —
  <code>php <?= ep_h(dirname(__DIR__)) ?>/scripts/webhook-worker.php</code>.
  Last delivery attempt: <?= ep_h(whk_dt($lastRun[0]['t'] ?? null)) ?>.
  Events are saved to the outbox instantly and delivered by the worker (and, where the server allows, right after the visitor's response), so a slow or offline receiver never slows the site or loses an event.
</div>
<div class="card ep-card shadow-sm border-0">
  <div class="card-header bg-white border-bottom py-3 px-4 d-flex flex-wrap align-items-center justify-content-between gap-2">
    <div><h5 class="mb-0 fw-semibold">Webhooks</h5><small class="text-muted"><?= count($hooks) ?> endpoint<?= count($hooks) === 1 ? '' : 's' ?></small></div>
    <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#whkCreate"><i class="bi bi-plus-lg me-1"></i>Add webhook</button>
  </div>
  <div class="table-responsive"><table class="table table-hover align-middle mb-0">
    <thead class="table-light"><tr><th>Integration</th><th>URL</th><th>Events</th><th>Status</th><th>Last delivery</th><th>Queue</th><th></th></tr></thead>
    <tbody>
    <?php if (!$hooks): ?><tr><td colspan="7" class="text-center text-muted py-5"><i class="bi bi-broadcast fs-2 d-block mb-2"></i>No webhooks yet. Add one to push events (e.g. <code>lead.created</code>) to another application.</td></tr><?php endif; ?>
    <?php foreach ($hooks as $h): $evs = (array) json_decode((string) $h['events'], true); ?>
      <tr>
        <td><a class="fw-semibold text-decoration-none" href="<?= WHK_PAGE ?>?webhook=<?= (int) $h['id'] ?>"><?= ep_h($h['name']) ?></a></td>
        <td class="small text-break" style="max-width:260px"><code><?= ep_h($h['url']) ?></code></td>
        <td class="small"><?= count($evs) ?> event<?= count($evs) === 1 ? '' : 's' ?></td>
        <td><?= $h['is_active'] ? '<span class="badge bg-success">Active</span>' : '<span class="badge bg-secondary">Inactive</span>' ?>
            <?php if ((int) $h['consecutive_failures'] >= 3): ?><span class="badge bg-danger" title="Consecutive failed attempts">failing ×<?= (int) $h['consecutive_failures'] ?></span><?php endif; ?></td>
        <td class="small text-muted text-nowrap"><?= ep_h(whk_dt($h['last_delivery_at'])) ?><?= $h['last_response_code'] ? '<br>HTTP ' . (int) $h['last_response_code'] : '' ?></td>
        <td class="small"><?= (int) $h['queued'] ?> queued<?= (int) $h['dead'] ? ' · <span class="text-danger">' . (int) $h['dead'] . ' failed</span>' : '' ?></td>
        <td class="text-end"><a class="btn btn-sm btn-outline-secondary" href="<?= WHK_PAGE ?>?webhook=<?= (int) $h['id'] ?>"><i class="bi bi-gear me-1"></i>Manage</a></td>
      </tr>
    <?php endforeach; ?>
    </tbody></table></div>
</div>

<div class="modal fade" id="whkCreate" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-lg modal-dialog-scrollable modal-dialog-centered"><form method="post" class="modal-content border-0 shadow">
    <input type="hidden" name="_csrf" value="<?= ep_h(cms_csrf()) ?>"><input type="hidden" name="action" value="create">
    <div class="modal-header"><h5 class="modal-title">Add webhook</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
    <div class="modal-body"><?php whk_form_fields(null); ?></div>
    <div class="modal-footer bg-light"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary">Create &amp; show secret</button></div>
  </form></div>
</div>
<?php endif; ?>

<script>
document.addEventListener('DOMContentLoaded', function () {
  var awan = document.getElementById('whkPresetAwan');
  if (awan) {
    awan.addEventListener('click', function () {
      var f = awan.closest('form');
      f.querySelector('[name=name]').value = 'Awan Solution Unified Inbox';
      f.querySelectorAll('input[name="events[]"]').forEach(function (c) {
        c.checked = ['lead.created', 'lead.updated'].indexOf(c.value) !== -1;
      });
    });
  }
  document.querySelectorAll('[data-copy-target]').forEach(function (b) {
    b.addEventListener('click', function () {
      var el = document.querySelector(b.getAttribute('data-copy-target')); el.select();
      var done = function () { b.innerHTML = '<i class="bi bi-check2"></i> Copied'; };
      if (navigator.clipboard && window.isSecureContext) { navigator.clipboard.writeText(el.value).then(done); }
      else { try { document.execCommand('copy'); done(); } catch (e) {} }
    });
  });
});
</script>
<?php cms_page_end(); ?>
