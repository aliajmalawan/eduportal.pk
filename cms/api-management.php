<?php
/**
 * Admin — Settings → Integrations → API Management.
 *
 * Create and manage the API keys external applications (e.g. the Awan
 * Solution Unified Inbox) use against /api/v1. Secrets are shown exactly once
 * and only a SHA-256 hash is stored. Permissions are enforced by the API
 * itself (includes/api/core.php), not just by what this screen shows.
 */
require_once __DIR__ . '/includes/layout.php';
require_once dirname(__DIR__) . '/includes/api/core.php';
global $m;

const APIM_PAGE = 'api-management.php';

function apim_dt(?string $v): string
{
    if (!$v || strpos($v, '0000-00-00') === 0) {
        return '—';
    }
    $ts = strtotime($v);
    return $ts ? date('M j, Y H:i', $ts) : '—';
}

function apim_get_key(int $id): ?array
{
    global $m;
    $rows = $m->rawQuery('SELECT * FROM ep_api_keys WHERE id = ? LIMIT 1', [$id]);
    return $rows ? $rows[0] : null;
}

/** @return array<string, array<string, bool>> module => action => bool */
function apim_key_perms(int $keyId): array
{
    global $m;
    $out = [];
    foreach ((array) $m->rawQuery('SELECT * FROM ep_api_key_permissions WHERE api_key_id = ?', [$keyId]) as $p) {
        $out[$p['module']] = [
            'read' => (int) $p['can_read'] === 1,
            'create' => (int) $p['can_create'] === 1,
            'update' => (int) $p['can_update'] === 1,
            'delete' => (int) $p['can_delete'] === 1,
        ];
    }
    // A key that pre-dates the job_publishing scope is shown with the publish right it really has
    // (inherited from jobs:update), so saving the form does not silently take it away.
    return api_effective_perms($out);
}

function apim_save_perms(int $keyId, array $perms): void
{
    global $m;
    // Replace the whole permission set atomically: a failure can never leave
    // a key with a half-written (or silently widened) set.
    $m->startTransaction();
    try {
        $m->rawQuery('DELETE FROM ep_api_key_permissions WHERE api_key_id = ?', [$keyId]);
        foreach (api_modules() as $mod => $def) {
            $row = ['api_key_id' => $keyId, 'module' => $mod];
            foreach (['read', 'create', 'update', 'delete'] as $a) {
                $row['can_' . $a] = (!empty($perms[$mod][$a]) && in_array($a, $def['actions'], true)) ? 1 : 0;
            }
            if (!$m->insert('ep_api_key_permissions', $row)) {
                throw new RuntimeException('permission insert failed');
            }
        }
        $m->commit();
    } catch (Throwable $e) {
        $m->rollback();
        throw $e;
    }
}

/**
 * Reads and validates the create/edit form.
 *
 * @return array{0:array<string,mixed>,1:array<string,array<string,bool>>,2:array<int,string>}
 */
function apim_read_form(bool $isEdit): array
{
    $errors = [];
    $name = mb_substr(trim((string) ($_POST['name'] ?? '')), 0, 120);
    if ($name === '') {
        $errors[] = 'Give the key a name.';
    }
    $rate = (int) ($_POST['rate_limit_per_min'] ?? 120);
    if ($rate < 1 || $rate > 10000) {
        $errors[] = 'Rate limit must be between 1 and 10,000 requests per minute.';
        $rate = 120;
    }
    [$allow, $bad] = api_normalise_allowlist((string) ($_POST['ip_allowlist'] ?? ''));
    if ($bad) {
        $errors[] = 'Not a valid IP address or CIDR range: ' . implode(', ', array_slice($bad, 0, 5));
    }

    $data = [
        'name' => $name,
        'app_name' => mb_substr(trim((string) ($_POST['app_name'] ?? '')), 0, 120),
        'description' => mb_substr(trim((string) ($_POST['description'] ?? '')), 0, 500),
        'rate_limit_per_min' => $rate,
        'ip_allowlist' => $allow !== '' ? $allow : null,
    ];

    $preset = (string) ($_POST['expiry_preset'] ?? 'never');
    if ($preset === 'keep' && $isEdit) {
        // leave expires_at untouched
    } elseif ($preset === 'never') {
        $data['expires_at'] = null;
    } elseif (in_array($preset, ['30', '90', '180', '365'], true)) {
        $data['expires_at'] = substr(api_dt(time() + (int) $preset * 86400), 0, 10) . ' 23:59:59';
    } elseif ($preset === 'custom') {
        $d = trim((string) ($_POST['expires_custom'] ?? ''));
        $dt = DateTime::createFromFormat('!Y-m-d', $d);
        if (!$dt || $dt->format('Y-m-d') !== $d || $d . ' 23:59:59' <= api_now()) {
            $errors[] = 'Choose an expiry date in the future.';
        } else {
            $data['expires_at'] = $d . ' 23:59:59';
        }
    } else {
        $errors[] = 'Unknown expiry option.';
    }

    $perms = [];
    $posted = is_array($_POST['perm'] ?? null) ? $_POST['perm'] : [];
    foreach (api_modules() as $mod => $def) {
        foreach ($def['actions'] as $a) {
            $perms[$mod][$a] = !empty($posted[$mod][$a]);
        }
    }
    // Server-side rule (create AND edit; presets and hand-made form posts included): a key that may
    // publish, close or delete jobs must be locked to the IP address(es) of the approval server.
    if (!empty($perms['job_publishing']['update']) && $allow === '') {
        $errors[] = 'A key with Job Publishing permission must have an IP allowlist (the address of the approval server). Add the allowlist or untick Job Publishing.';
    }
    return [$data, $perms, $errors];
}

/* ------------------------------------------------------------------
 * POST actions
 * ---------------------------------------------------------------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    cms_require_permission('api.manage');
    if (!cms_verify_csrf($_POST['_csrf'] ?? null)) {
        cms_flash('error', 'Invalid request token.');
        header('Location: ' . APIM_PAGE);
        exit;
    }
    $action = (string) ($_POST['action'] ?? '');
    $keyId = (int) ($_POST['id'] ?? 0);
    $adminId = (int) (cms_user()['id'] ?? 0);

    if ($action === 'create') {
        [$data, $perms, $errors] = apim_read_form(false);
        if ($errors) {
            cms_flash('error', implode(' ', $errors));
            header('Location: ' . APIM_PAGE);
            exit;
        }
        $cred = api_generate_credentials();
        $data += [
            'key_uid' => $cred['uid'],
            'key_prefix' => $cred['prefix'],
            'secret_hash' => api_hash_secret($cred['secret']),
            'status' => 'active',
            'created_by' => $adminId ?: null,
            'created_at' => api_now(),
        ];
        $id = $m->insert('ep_api_keys', $data);
        if (!$id) {
            cms_flash('error', 'The key could not be created.');
            header('Location: ' . APIM_PAGE);
            exit;
        }
        try {
            apim_save_perms((int) $id, $perms);
        } catch (Throwable $e) {
            // Never leave a key behind without its permission set.
            $m->rawQuery('DELETE FROM ep_api_keys WHERE id = ?', [(int) $id]);
            error_log('API key creation rolled back: ' . $e->getMessage());
            cms_flash('error', 'The key could not be created. Nothing was saved.');
            header('Location: ' . APIM_PAGE);
            exit;
        }
        api_audit('key.create', 'key', (int) $id, (string) $data['name']);
        // Held in the admin's session for exactly one page view.
        $_SESSION['api_reveal'] = ['id' => (int) $id, 'token' => $cred['token'], 'event' => 'created'];
        header('Location: ' . APIM_PAGE . '?key=' . (int) $id);
        exit;
    }

    $key = $keyId > 0 ? apim_get_key($keyId) : null;
    if (!$key) {
        cms_flash('error', 'API key not found.');
        header('Location: ' . APIM_PAGE);
        exit;
    }

    if ($action === 'update') {
        [$data, $perms, $errors] = apim_read_form(true);
        if ($errors) {
            cms_flash('error', implode(' ', $errors));
        } else {
            $m->where('id', $keyId);
            $m->update('ep_api_keys', $data);
            apim_save_perms($keyId, $perms);
            api_audit('key.update', 'key', $keyId, 'Settings or permissions changed');
            cms_flash('success', 'API key settings saved.');
        }
        header('Location: ' . APIM_PAGE . '?key=' . $keyId);
        exit;
    }

    if ($action === 'regenerate') {
        if ($key['status'] !== 'active') {
            cms_flash('error', 'A revoked key cannot be regenerated. Create a new key instead.');
            header('Location: ' . APIM_PAGE . '?key=' . $keyId);
            exit;
        }
        $grace = (int) ($_POST['grace'] ?? 0);
        if (!in_array($grace, [0, 3600, 86400, 604800], true)) {
            $grace = 0;
        }
        $secret = bin2hex(random_bytes(32));
        $upd = [
            'secret_hash' => api_hash_secret($secret),
            'prev_secret_hash' => $grace > 0 ? $key['secret_hash'] : null,
            'prev_secret_expires_at' => $grace > 0 ? api_dt(time() + $grace) : null,
            'rotated_at' => api_now(),
        ];
        $m->where('id', $keyId);
        $m->update('ep_api_keys', $upd);
        api_audit('key.regenerate', 'key', $keyId, $grace > 0 ? 'Grace period ' . $grace . 's' : 'No grace period');
        $_SESSION['api_reveal'] = ['id' => $keyId, 'token' => $key['key_prefix'] . '_' . $secret, 'event' => 'regenerated', 'grace' => $grace];
        header('Location: ' . APIM_PAGE . '?key=' . $keyId);
        exit;
    }

    if ($action === 'revoke') {
        $m->where('id', $keyId);
        $m->update('ep_api_keys', [
            'status' => 'revoked',
            'revoked_at' => api_now(),
            'revoked_by' => $adminId ?: null,
            'prev_secret_hash' => null,
            'prev_secret_expires_at' => null,
        ]);
        api_audit('key.revoke', 'key', $keyId, (string) $key['name']);
        cms_flash('success', 'API key revoked. It stops working immediately.');
        header('Location: ' . APIM_PAGE . '?key=' . $keyId);
        exit;
    }

    header('Location: ' . APIM_PAGE);
    exit;
}

/* ------------------------------------------------------------------
 * Rendering helpers
 * ---------------------------------------------------------------- */
function apim_status_badge(string $status): string
{
    $map = ['active' => 'bg-success', 'revoked' => 'bg-danger', 'expired' => 'bg-secondary'];
    return '<span class="badge ' . ($map[$status] ?? 'bg-light text-dark') . '">' . ep_h(ucfirst($status)) . '</span>';
}

function apim_http_badge(int $code): string
{
    $cls = $code >= 500 ? 'bg-danger' : ($code >= 400 ? 'bg-warning text-dark' : 'bg-success');
    return '<span class="badge ' . $cls . '">' . $code . '</span>';
}

function apim_perm_matrix(array $current, bool $disabled = false): void
{
    ?>
    <div class="table-responsive">
      <table class="table table-sm align-middle mb-2">
        <thead class="table-light">
          <tr><th>Module</th><th class="text-center">Read</th><th class="text-center">Create</th><th class="text-center">Update</th><th class="text-center">Delete</th></tr>
        </thead>
        <tbody>
        <?php foreach (api_modules() as $mod => $def): ?>
          <tr>
            <td><div class="fw-semibold"><?= ep_h($def['label']) ?></div><div class="text-muted small"><?= ep_h($def['description']) ?></div></td>
            <?php foreach (['read', 'create', 'update', 'delete'] as $a): ?>
              <td class="text-center">
                <?php if (in_array($a, $def['actions'], true)): ?>
                  <input type="checkbox" class="form-check-input apim-perm" name="perm[<?= ep_h($mod) ?>][<?= $a ?>]" value="1"
                         data-action="<?= $a ?>"<?= !empty($current[$mod][$a]) ? ' checked' : '' ?><?= $disabled ? ' disabled' : '' ?>
                         aria-label="<?= ep_h($def['label'] . ' ' . $a) ?>">
                <?php else: ?>
                  <span class="text-muted" title="Not supported for this module">—</span>
                <?php endif; ?>
              </td>
            <?php endforeach; ?>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <div class="d-flex gap-2 mb-1">
      <button type="button" class="btn btn-sm btn-outline-secondary" data-apim-preset="read">Read-only</button>
      <button type="button" class="btn btn-sm btn-outline-secondary" data-apim-preset="all">Full access</button>
      <button type="button" class="btn btn-sm btn-outline-secondary" data-apim-preset="none">Clear</button>
      <span class="small text-muted align-self-center">Presets never tick Job Publishing or Applicant Documents; tick them by hand. Job Publishing needs an IP allowlist.</span>
    </div>
    <?php
}

function apim_expiry_field(bool $isEdit, ?string $current): void
{
    ?>
    <label class="form-label">Expiration</label>
    <select name="expiry_preset" class="form-select" id="apimExpiry">
      <?php if ($isEdit): ?><option value="keep" selected>Keep current (<?= $current ? ep_h(apim_dt($current)) : 'never expires' ?>)</option><?php endif; ?>
      <option value="never"<?= !$isEdit ? ' selected' : '' ?>>Never expires</option>
      <option value="30">In 30 days</option>
      <option value="90">In 90 days</option>
      <option value="180">In 180 days</option>
      <option value="365">In 1 year</option>
      <option value="custom">Custom date…</option>
    </select>
    <input type="date" name="expires_custom" class="form-control mt-2 d-none" id="apimExpiryCustom" min="<?= substr(api_dt(time() + 86400), 0, 10) ?>">
    <?php
}

function apim_key_form_fields(?array $key, array $perms): void
{
    $isEdit = $key !== null;
    ?>
    <?php if (!$isEdit): ?>
    <div class="alert alert-light border d-flex flex-wrap align-items-center justify-content-between gap-2 py-2 mb-3">
      <span class="small"><i class="bi bi-lightning-charge me-1"></i><strong>Quick start:</strong> fill the form for the Awan Solution Unified Inbox with least-privilege access.</span>
      <button type="button" class="btn btn-sm btn-outline-primary" id="apimPresetAwan">Unified Inbox preset</button>
    </div>
    <?php endif; ?>
    <div class="row g-3">
      <div class="col-md-6">
        <label class="form-label">API key name <span class="text-danger">*</span></label>
        <input type="text" name="name" class="form-control" maxlength="120" required value="<?= ep_h($key['name'] ?? '') ?>" placeholder="e.g. Unified Inbox — production">
      </div>
      <div class="col-md-6">
        <label class="form-label">Integration / application</label>
        <input type="text" name="app_name" class="form-control" maxlength="120" value="<?= ep_h($key['app_name'] ?? '') ?>" placeholder="e.g. Awan Solution Unified Inbox">
      </div>
      <div class="col-12">
        <label class="form-label">Description</label>
        <textarea name="description" class="form-control" rows="2" maxlength="500" placeholder="What is this key used for?"><?= ep_h($key['description'] ?? '') ?></textarea>
      </div>
      <div class="col-md-4"><?php apim_expiry_field($isEdit, $key['expires_at'] ?? null); ?></div>
      <div class="col-md-4">
        <label class="form-label">Rate limit (requests / minute)</label>
        <input type="number" name="rate_limit_per_min" class="form-control" min="1" max="10000" value="<?= (int) ($key['rate_limit_per_min'] ?? 120) ?>">
      </div>
      <div class="col-md-4">
        <label class="form-label">IP allowlist <span class="text-muted small">(optional)</span></label>
        <textarea name="ip_allowlist" class="form-control font-monospace" rows="2" placeholder="203.0.113.10&#10;198.51.100.0/24"><?= ep_h($key['ip_allowlist'] ?? '') ?></textarea>
        <div class="form-text">One IP or CIDR per line. Empty = any address.</div>
      </div>
      <div class="col-12">
        <label class="form-label fw-semibold">Module permissions</label>
        <div class="form-text mb-2">Enforced by the API on every request. A key can only do what is ticked here.</div>
        <?php apim_perm_matrix($perms); ?>
      </div>
    </div>
    <?php
}

/* ------------------------------------------------------------------
 * Data for the page
 * ---------------------------------------------------------------- */
$view = (string) ($_GET['view'] ?? 'keys');
if (!in_array($view, ['keys', 'logs', 'failed', 'audit', 'docs'], true)) {
    $view = 'keys';
}
$keyId = (int) ($_GET['key'] ?? 0);
$detailKey = $keyId > 0 ? apim_get_key($keyId) : null;
if ($keyId > 0 && !$detailKey) {
    cms_flash('error', 'API key not found.');
    header('Location: ' . APIM_PAGE);
    exit;
}

// One-time reveal — read and clear in a single step.
$reveal = null;
if (!empty($_SESSION['api_reveal']) && $detailKey && (int) $_SESSION['api_reveal']['id'] === (int) $detailKey['id']) {
    $reveal = $_SESSION['api_reveal'];
}
unset($_SESSION['api_reveal']);

$since24 = api_dt(time() - 86400);
$apiBase = rtrim(DOMAIN, '/') . '/api/v1';

cms_page_start('API Management', 'api.manage', 'api.manage', false, 'Settings → Integrations · API keys');
?>

<ul class="nav nav-pills mb-4 gap-1">
  <li class="nav-item"><a class="nav-link" href="webhooks.php"><i class="bi bi-broadcast me-1"></i>Webhooks</a></li>
  <?php foreach (['keys' => ['API keys', 'key'], 'logs' => ['Request logs', 'list-ul'], 'failed' => ['Failed authentication', 'shield-exclamation'], 'audit' => ['Audit trail', 'journal-text'], 'docs' => ['Quick reference', 'book']] as $v => [$label, $icon]): ?>
  <li class="nav-item"><a class="nav-link<?= $view === $v && !$detailKey ? ' active' : '' ?>" href="<?= APIM_PAGE ?>?view=<?= $v ?>"><i class="bi bi-<?= $icon ?> me-1"></i><?= ep_h($label) ?></a></li>
  <?php endforeach; ?>
</ul>

<?php if ($reveal): ?>
<div class="alert alert-warning border-0 shadow-sm">
  <h6 class="fw-bold mb-2"><i class="bi bi-exclamation-triangle-fill me-1"></i>
    <?= $reveal['event'] === 'created' ? 'API key created' : 'API key regenerated' ?> — copy it now. It will not be shown again.
  </h6>
  <p class="small mb-2">Only a one-way hash is stored, so this secret cannot be recovered later. If you lose it, regenerate the key.
    <?php if (!empty($reveal['grace'])): ?>The previous secret keeps working for <?= $reveal['grace'] >= 86400 ? ($reveal['grace'] / 86400) . ' day(s)' : ($reveal['grace'] / 3600) . ' hour(s)' ?> so you can switch over without downtime.<?php endif; ?>
  </p>
  <div class="input-group">
    <input type="text" readonly class="form-control font-monospace" id="apimRevealToken" value="<?= ep_h($reveal['token']) ?>" onclick="this.select()">
    <button type="button" class="btn btn-dark" data-copy-target="#apimRevealToken"><i class="bi bi-clipboard me-1"></i>Copy API key</button>
  </div>
  <p class="small text-muted mt-2 mb-0">Send it as <code>Authorization: Bearer &lt;key&gt;</code> over HTTPS. Never put it in a URL, front-end code or a public repository.</p>
</div>
<?php endif; ?>

<?php
/* =================================================================
 * KEY DETAIL
 * ============================================================== */
if ($detailKey):
    $k = $detailKey;
    $kPerms = apim_key_perms((int) $k['id']);
    $eff = api_key_effective_status($k);
    $kid = (int) $k['id'];
    $stat = $m->rawQuery(
        "SELECT COUNT(*) AS total,
                SUM(outcome = 'ok') AS ok_count,
                SUM(outcome IN ('client_error','forbidden')) AS client_err,
                SUM(outcome = 'server_error') AS server_err,
                SUM(outcome = 'rate_limited') AS throttled
         FROM ep_api_logs WHERE api_key_id = ? AND created_at >= ?",
        [$kid, $since24]
    );
    $s = $stat[0] ?? [];
    $outcomeFilter = (string) ($_GET['outcome'] ?? '');
    $logSql = 'SELECT * FROM ep_api_logs WHERE api_key_id = ?';
    $logParams = [$kid];
    if (in_array($outcomeFilter, ['ok', 'client_error', 'server_error', 'forbidden', 'rate_limited'], true)) {
        $logSql .= ' AND outcome = ?';
        $logParams[] = $outcomeFilter;
    }
    $logs = $m->rawQuery($logSql . ' ORDER BY id DESC LIMIT 100', $logParams);
    $failedForKey = $m->rawQuery("SELECT COUNT(*) AS c FROM ep_api_logs WHERE key_prefix = ? AND api_key_id IS NULL AND created_at >= ?", [$k['key_prefix'], $since24]);
?>
<div class="mb-3"><a href="<?= APIM_PAGE ?>" class="text-decoration-none small"><i class="bi bi-arrow-left me-1"></i>All API keys</a></div>

<div class="card ep-card shadow-sm border-0 mb-4">
  <div class="card-body p-4">
    <div class="d-flex flex-wrap justify-content-between align-items-start gap-3 mb-3">
      <div>
        <h4 class="mb-1"><?= ep_h($k['name']) ?> <?= apim_status_badge($eff) ?></h4>
        <div class="text-muted"><?= ep_h($k['app_name'] !== '' ? $k['app_name'] : 'No application set') ?></div>
        <?php if ($k['description'] !== ''): ?><div class="small mt-1"><?= ep_h($k['description']) ?></div><?php endif; ?>
      </div>
      <?php if ($k['status'] === 'active'): ?>
      <div class="d-flex gap-2">
        <button class="btn btn-outline-primary" data-bs-toggle="modal" data-bs-target="#apimRegenModal"><i class="bi bi-arrow-repeat me-1"></i>Regenerate</button>
        <form method="post" onsubmit="return confirm('Revoke this key? Every integration using it stops working immediately. This cannot be undone.');">
          <input type="hidden" name="_csrf" value="<?= ep_h(cms_csrf()) ?>"><input type="hidden" name="action" value="revoke"><input type="hidden" name="id" value="<?= $kid ?>">
          <button class="btn btn-outline-danger"><i class="bi bi-slash-circle me-1"></i>Revoke</button>
        </form>
      </div>
      <?php endif; ?>
    </div>
    <div class="row g-3 small">
      <div class="col-md-3"><div class="text-muted">API key ID</div><code><?= ep_h($k['key_uid']) ?></code> <button class="btn btn-link btn-sm p-0 ms-1" data-copy="<?= ep_h($k['key_uid']) ?>" title="Copy key ID"><i class="bi bi-clipboard"></i></button></div>
      <div class="col-md-3"><div class="text-muted">Key prefix</div><code><?= ep_h($k['key_prefix']) ?></code> <button class="btn btn-link btn-sm p-0 ms-1" data-copy="<?= ep_h($k['key_prefix']) ?>" title="Copy prefix"><i class="bi bi-clipboard"></i></button></div>
      <div class="col-md-3"><div class="text-muted">Created</div><?= ep_h(apim_dt($k['created_at'])) ?></div>
      <div class="col-md-3"><div class="text-muted">Expires</div><?= $k['expires_at'] ? ep_h(apim_dt($k['expires_at'])) : 'Never' ?></div>
      <div class="col-md-3"><div class="text-muted">Last used</div><?= ep_h(apim_dt($k['last_used_at'])) ?></div>
      <div class="col-md-3"><div class="text-muted">Last used IP</div><?= ep_h($k['last_used_ip'] ?: '—') ?></div>
      <div class="col-md-3"><div class="text-muted">Last rotated</div><?= ep_h(apim_dt($k['rotated_at'])) ?></div>
      <div class="col-md-3"><div class="text-muted"><?= $k['status'] === 'revoked' ? 'Revoked' : 'Rate limit' ?></div><?= $k['status'] === 'revoked' ? ep_h(apim_dt($k['revoked_at'])) : (int) $k['rate_limit_per_min'] . ' / min' ?></div>
    </div>
    <?php if (!empty($k['prev_secret_expires_at']) && api_epoch($k['prev_secret_expires_at']) > time()): ?>
      <div class="alert alert-info py-2 small mt-3 mb-0"><i class="bi bi-hourglass-split me-1"></i>The previous secret is still accepted until <?= ep_h(apim_dt($k['prev_secret_expires_at'])) ?>.</div>
    <?php endif; ?>
  </div>
</div>

<div class="row g-3 mb-4">
  <?php
  cms_stat_card('Requests (24h)', (int) ($s['total'] ?? 0), 'activity', 'primary');
  cms_stat_card('Successful', (int) ($s['ok_count'] ?? 0), 'check-circle', 'success');
  cms_stat_card('Client errors / denied', (int) ($s['client_err'] ?? 0), 'exclamation-circle', 'warning');
  cms_stat_card('Server errors · throttled', (int) ($s['server_err'] ?? 0) . ' · ' . (int) ($s['throttled'] ?? 0), 'bug', 'danger');
  ?>
</div>

<?php if ($k['status'] === 'active'): ?>
<form method="post" class="card ep-card shadow-sm border-0 mb-4">
  <div class="card-header bg-white border-0 pt-4 px-4"><h5 class="mb-0 fw-semibold">Settings &amp; permissions</h5></div>
  <div class="card-body px-4">
    <input type="hidden" name="_csrf" value="<?= ep_h(cms_csrf()) ?>"><input type="hidden" name="action" value="update"><input type="hidden" name="id" value="<?= $kid ?>">
    <?php apim_key_form_fields($k, $kPerms); ?>
  </div>
  <div class="card-footer bg-light border-0 px-4 py-3 text-end"><button class="btn btn-primary"><i class="bi bi-check-lg me-1"></i>Save changes</button></div>
</form>
<?php else: ?>
<div class="card ep-card shadow-sm border-0 mb-4"><div class="card-body px-4">
  <h5 class="fw-semibold">Permissions (read-only — key is not active)</h5>
  <?php apim_perm_matrix($kPerms, true); ?>
</div></div>
<?php endif; ?>

<div class="card ep-card shadow-sm border-0 mb-4">
  <div class="card-header bg-white border-0 pt-4 px-4 d-flex flex-wrap justify-content-between align-items-center gap-2">
    <h5 class="mb-0 fw-semibold">API activity <span class="text-muted small fw-normal">· latest 100 requests</span></h5>
    <form method="get" class="d-flex gap-2">
      <input type="hidden" name="key" value="<?= $kid ?>">
      <select name="outcome" class="form-select form-select-sm" onchange="this.form.submit()">
        <option value="">All outcomes</option>
        <?php foreach (['ok' => 'Successful', 'client_error' => 'Client error', 'forbidden' => 'Forbidden', 'rate_limited' => 'Rate limited', 'server_error' => 'Server error'] as $ov => $ol): ?>
        <option value="<?= $ov ?>"<?= $outcomeFilter === $ov ? ' selected' : '' ?>><?= $ol ?></option>
        <?php endforeach; ?>
      </select>
    </form>
  </div>
  <?php if ((int) ($failedForKey[0]['c'] ?? 0) > 0): ?>
  <div class="px-4 pt-2 small text-danger"><i class="bi bi-shield-exclamation me-1"></i><?= (int) $failedForKey[0]['c'] ?> failed authentication attempt(s) with this key's prefix in the last 24h — see <a href="<?= APIM_PAGE ?>?view=failed">Failed authentication</a>.</div>
  <?php endif; ?>
  <?php apim_render_log_table($logs, false); ?>
</div>

<!-- Regenerate modal -->
<div class="modal fade" id="apimRegenModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered"><form method="post" class="modal-content border-0 shadow">
    <input type="hidden" name="_csrf" value="<?= ep_h(cms_csrf()) ?>"><input type="hidden" name="action" value="regenerate"><input type="hidden" name="id" value="<?= $kid ?>">
    <div class="modal-header"><h5 class="modal-title">Regenerate API key</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
    <div class="modal-body">
      <p>A new secret is generated and the key prefix stays the same. The new key is shown once.</p>
      <label class="form-label">Keep the old secret working for</label>
      <select name="grace" class="form-select">
        <option value="0">Nothing — switch immediately</option>
        <option value="3600">1 hour (rotation window)</option>
        <option value="86400" selected>24 hours (rotation window)</option>
        <option value="604800">7 days (rotation window)</option>
      </select>
      <div class="form-text">Use a window to update the integration without downtime. Choose "immediately" if the old secret may be compromised.</div>
    </div>
    <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary">Regenerate</button></div>
  </form></div>
</div>

<?php
/* =================================================================
 * KEYS LIST
 * ============================================================== */
elseif ($view === 'keys'):
    $now = api_now();
    $q = trim((string) ($_GET['q'] ?? ''));
    $fs = (string) ($_GET['status'] ?? '');
    if (!in_array($fs, ['active', 'revoked', 'expired'], true)) {
        $fs = '';
    }
    $perPage = 10;
    $where = ['1=1'];
    $args = [];
    if ($q !== '') {
        $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
        $where[] = '(name LIKE ? OR app_name LIKE ? OR key_prefix LIKE ? OR key_uid LIKE ?)';
        array_push($args, $like, $like, $like, $like);
    }
    if ($fs === 'active') {
        $where[] = "status = 'active' AND (expires_at IS NULL OR expires_at > ?)";
        $args[] = $now;
    } elseif ($fs === 'revoked') {
        $where[] = "status = 'revoked'";
    } elseif ($fs === 'expired') {
        $where[] = "status = 'active' AND expires_at IS NOT NULL AND expires_at <= ?";
        $args[] = $now;
    }
    $whereSql = implode(' AND ', $where);
    $cnt = $m->rawQuery("SELECT COUNT(*) AS c FROM ep_api_keys WHERE $whereSql", $args);
    $totalRows = (int) ($cnt[0]['c'] ?? 0);
    $pages = max(1, (int) ceil($totalRows / $perPage));
    $pg = min(max(1, (int) ($_GET['page'] ?? 1)), $pages);
    $keys = $m->rawQuery("SELECT * FROM ep_api_keys WHERE $whereSql ORDER BY id DESC LIMIT " . (int) $perPage . ' OFFSET ' . (int) (($pg - 1) * $perPage), $args);

    $ks = $m->rawQuery("SELECT COUNT(*) AS total, SUM(status = 'active' AND (expires_at IS NULL OR expires_at > ?)) AS active, SUM(status = 'revoked') AS revoked FROM ep_api_keys", [$now]);
    $ks = $ks[0] ?? [];
    $ls = $m->rawQuery('SELECT COUNT(*) AS total, SUM(status_code >= 400) AS failed, MAX(created_at) AS last_at FROM ep_api_logs');
    $ls = $ls[0] ?? [];
    $ws = $m->rawQuery("SELECT COUNT(*) AS total, SUM(status = 'failed') AS failed FROM ep_webhook_deliveries");
    $ws = $ws[0] ?? [];

    $qs = function (array $over = []) use ($q, $fs) {
        $p = array_merge(['q' => $q, 'status' => $fs], $over);
        $p = array_filter($p, function ($v) { return $v !== '' && $v !== null && $v !== 1; });
        return APIM_PAGE . ($p ? '?' . http_build_query($p) : '');
    };
?>
<div class="row g-3 mb-4">
  <?php
  cms_stat_card('Total API keys', (int) ($ks['total'] ?? 0), 'key', 'primary');
  cms_stat_card('Active API keys', (int) ($ks['active'] ?? 0), 'check-circle', 'success');
  cms_stat_card('Revoked API keys', (int) ($ks['revoked'] ?? 0), 'slash-circle', 'danger');
  cms_stat_card('Total API requests', number_format((int) ($ls['total'] ?? 0)), 'activity', 'primary');
  cms_stat_card('Failed API requests', number_format((int) ($ls['failed'] ?? 0)), 'exclamation-triangle', 'danger');
  cms_stat_card('Webhook deliveries', number_format((int) ($ws['total'] ?? 0)), 'send', 'success');
  cms_stat_card('Failed webhooks', number_format((int) ($ws['failed'] ?? 0)), 'x-octagon', 'warning');
  cms_stat_card('Last API activity', !empty($ls['last_at']) ? apim_dt($ls['last_at']) : 'No activity', 'clock-history', 'primary');
  ?>
</div>
<p class="small text-muted mt-n2 mb-4">Request totals cover the retained log window (<?= (int) API_LOG_RETENTION_DAYS ?> days); webhook totals cover the retained delivery history.</p>

<div class="card ep-card shadow-sm border-0">
  <div class="card-header bg-white border-bottom py-3 px-4 d-flex flex-wrap align-items-center justify-content-between gap-2">
    <div><h5 class="mb-0 fw-semibold">API keys</h5><small class="text-muted"><?= $totalRows ?> key<?= $totalRows === 1 ? '' : 's' ?><?= ($q !== '' || $fs !== '') ? ' match' : '' ?> · <code><?= ep_h($apiBase) ?></code></small></div>
    <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#apimCreateModal"><i class="bi bi-plus-lg me-1"></i>Generate API key</button>
  </div>
  <form method="get" class="px-4 py-3 border-bottom bg-light d-flex flex-wrap gap-2 align-items-center">
    <div class="input-group" style="max-width:340px">
      <span class="input-group-text bg-white"><i class="bi bi-search"></i></span>
      <input type="search" name="q" value="<?= ep_h($q) ?>" class="form-control" placeholder="Search name, app, key ID or prefix">
    </div>
    <select name="status" class="form-select" style="max-width:170px" onchange="this.form.submit()">
      <option value="">All statuses</option>
      <?php foreach (['active' => 'Active', 'revoked' => 'Revoked', 'expired' => 'Expired'] as $sv => $sl): ?>
        <option value="<?= $sv ?>"<?= $fs === $sv ? ' selected' : '' ?>><?= $sl ?></option>
      <?php endforeach; ?>
    </select>
    <button class="btn btn-outline-secondary"><i class="bi bi-funnel me-1"></i>Filter</button>
    <?php if ($q !== '' || $fs !== ''): ?><a class="btn btn-link" href="<?= APIM_PAGE ?>">Clear</a><?php endif; ?>
  </form>
  <div class="table-responsive">
    <table class="table table-hover align-middle mb-0">
      <thead class="table-light"><tr>
        <th>Name / integration</th><th>Key ID · prefix</th><th>Status</th><th>Created</th><th>Expires</th><th>Last used</th><th class="text-end">Actions</th>
      </tr></thead>
      <tbody>
      <?php if (!$keys): ?><tr><td colspan="7" class="text-center text-muted py-5"><i class="bi bi-key fs-2 d-block mb-2"></i><?= ($q !== '' || $fs !== '') ? 'No keys match these filters.' : 'No API keys yet. Generate one to connect an external application.' ?></td></tr><?php endif; ?>
      <?php foreach ($keys as $kk): $eff = api_key_effective_status($kk); ?>
        <tr>
          <td><a class="fw-semibold text-decoration-none" href="<?= APIM_PAGE ?>?key=<?= (int) $kk['id'] ?>"><?= ep_h($kk['name']) ?></a><div class="small text-muted"><?= ep_h($kk['app_name']) ?></div></td>
          <td class="small"><code><?= ep_h($kk['key_uid']) ?></code><br><code class="text-muted"><?= ep_h($kk['key_prefix']) ?>_••••••••</code>
            <button type="button" class="btn btn-link btn-sm p-0 ms-1" data-copy="<?= ep_h($kk['key_prefix']) ?>" title="Copy key prefix (the secret cannot be recovered — regenerate to get a new one)"><i class="bi bi-clipboard"></i></button></td>
          <td><?= apim_status_badge($eff) ?></td>
          <td class="small text-muted text-nowrap"><?= ep_h(apim_dt($kk['created_at'])) ?></td>
          <td class="small text-muted text-nowrap"><?= $kk['expires_at'] ? ep_h(apim_dt($kk['expires_at'])) : 'Never' ?></td>
          <td class="small text-muted text-nowrap"><?= ep_h(apim_dt($kk['last_used_at'])) ?><br><?= ep_h($kk['last_used_ip'] ?: '') ?></td>
          <td class="text-end text-nowrap">
            <a class="btn btn-sm btn-outline-secondary" href="<?= APIM_PAGE ?>?key=<?= (int) $kk['id'] ?>"><i class="bi bi-gear me-1"></i>Manage</a>
            <a class="btn btn-sm btn-outline-secondary" href="<?= APIM_PAGE ?>?key=<?= (int) $kk['id'] ?>#activity" title="View activity"><i class="bi bi-activity"></i></a>
            <?php if ($kk['status'] === 'active'): ?>
            <form method="post" class="d-inline" onsubmit="return confirm('Revoke this key? Every integration using it stops working immediately. This cannot be undone.');">
              <input type="hidden" name="_csrf" value="<?= ep_h(cms_csrf()) ?>"><input type="hidden" name="action" value="revoke"><input type="hidden" name="id" value="<?= (int) $kk['id'] ?>">
              <button class="btn btn-sm btn-outline-danger" title="Revoke key"><i class="bi bi-slash-circle"></i></button>
            </form>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php if ($pages > 1): ?>
  <div class="card-footer bg-white d-flex flex-wrap justify-content-between align-items-center gap-2">
    <small class="text-muted">Page <?= $pg ?> of <?= $pages ?></small>
    <ul class="pagination pagination-sm mb-0">
      <li class="page-item<?= $pg <= 1 ? ' disabled' : '' ?>"><a class="page-link" href="<?= ep_h($qs(['page' => $pg - 1])) ?>">Previous</a></li>
      <?php for ($i = max(1, $pg - 2); $i <= min($pages, $pg + 2); $i++): ?>
        <li class="page-item<?= $i === $pg ? ' active' : '' ?>"><a class="page-link" href="<?= ep_h($qs(['page' => $i])) ?>"><?= $i ?></a></li>
      <?php endfor; ?>
      <li class="page-item<?= $pg >= $pages ? ' disabled' : '' ?>"><a class="page-link" href="<?= ep_h($qs(['page' => $pg + 1])) ?>">Next</a></li>
    </ul>
  </div>
  <?php endif; ?>
</div>

<!-- Create modal -->
<div class="modal fade" id="apimCreateModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-xl modal-dialog-scrollable modal-dialog-centered"><form method="post" class="modal-content border-0 shadow">
    <input type="hidden" name="_csrf" value="<?= ep_h(cms_csrf()) ?>"><input type="hidden" name="action" value="create">
    <div class="modal-header"><h5 class="modal-title">Generate API key</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
    <div class="modal-body"><?php apim_key_form_fields(null, []); ?></div>
    <div class="modal-footer bg-light"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary"><i class="bi bi-key me-1"></i>Generate key</button></div>
  </form></div>
</div>

<?php
/* =================================================================
 * REQUEST LOGS / FAILED AUTH
 * ============================================================== */
elseif ($view === 'audit'):
    $ap = max(1, (int) ($_GET['page'] ?? 1));
    $ac = $m->rawQuery('SELECT COUNT(*) AS c FROM ep_api_audit');
    $at = (int) ($ac[0]['c'] ?? 0);
    $apages = max(1, (int) ceil($at / 50));
    $ap = min($ap, $apages);
    $arows = $m->rawQuery('SELECT * FROM ep_api_audit ORDER BY id DESC LIMIT 50 OFFSET ' . (int) (($ap - 1) * 50));
?>
<div class="card ep-card shadow-sm border-0">
  <div class="card-header bg-white border-0 pt-4 px-4"><h5 class="mb-0 fw-semibold">Audit trail <span class="text-muted small fw-normal">· who changed API keys and webhooks · <?= number_format($at) ?> entries</span></h5></div>
  <div class="table-responsive"><table class="table table-sm table-hover align-middle mb-0">
    <thead class="table-light"><tr><th>When</th><th>Admin</th><th>Action</th><th>Target</th><th>Detail</th><th>IP</th></tr></thead>
    <tbody>
    <?php if (!$arows): ?><tr><td colspan="6" class="text-center text-muted py-4">No changes recorded yet.</td></tr><?php endif; ?>
    <?php foreach ($arows as $ar): ?>
      <tr><td class="small text-nowrap"><?= ep_h(apim_dt($ar['created_at'])) ?></td><td class="small"><?= ep_h($ar['admin_email'] ?: '—') ?></td>
        <td><code><?= ep_h($ar['action']) ?></code></td><td class="small"><?= ep_h($ar['target_type']) ?><?= $ar['target_id'] ? ' #' . (int) $ar['target_id'] : '' ?></td>
        <td class="small text-muted"><?= ep_h($ar['detail']) ?></td><td class="small text-muted"><?= ep_h($ar['ip']) ?></td></tr>
    <?php endforeach; ?>
    </tbody></table></div>
  <?php if ($apages > 1): ?><div class="card-footer bg-white d-flex justify-content-between align-items-center"><small class="text-muted">Page <?= $ap ?> of <?= $apages ?></small>
    <ul class="pagination pagination-sm mb-0"><li class="page-item<?= $ap <= 1 ? ' disabled' : '' ?>"><a class="page-link" href="?view=audit&amp;page=<?= $ap - 1 ?>">Previous</a></li><li class="page-item<?= $ap >= $apages ? ' disabled' : '' ?>"><a class="page-link" href="?view=audit&amp;page=<?= $ap + 1 ?>">Next</a></li></ul></div><?php endif; ?>
</div>

<?php
elseif ($view === 'logs' || $view === 'failed'):
    $perPage = 50;
    $page = max(1, (int) ($_GET['page'] ?? 1));
    $where = [];
    $params = [];
    if ($view === 'failed') {
        $where[] = "l.outcome = 'auth_failed'";
    } else {
        $fk = (int) ($_GET['key_filter'] ?? 0);
        if ($fk > 0) {
            $where[] = 'l.api_key_id = ?';
            $params[] = $fk;
        }
        $fo = (string) ($_GET['outcome'] ?? '');
        if (in_array($fo, ['ok', 'client_error', 'server_error', 'auth_failed', 'forbidden', 'rate_limited'], true)) {
            $where[] = 'l.outcome = ?';
            $params[] = $fo;
        }
    }
    $whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';
    $total = (int) ($m->rawQuery('SELECT COUNT(*) AS c FROM ep_api_logs l' . $whereSql, $params)[0]['c'] ?? 0);
    $pages = max(1, (int) ceil($total / $perPage));
    $page = min($page, $pages);
    $logs = $m->rawQuery(
        'SELECT l.*, k.name AS key_name FROM ep_api_logs l LEFT JOIN ep_api_keys k ON k.id = l.api_key_id' . $whereSql . ' ORDER BY l.id DESC LIMIT ' . $perPage . ' OFFSET ' . (($page - 1) * $perPage),
        $params
    );
    $allKeys = $m->rawQuery('SELECT id, name FROM ep_api_keys ORDER BY name');
    $topIps = $view === 'failed'
        ? $m->rawQuery("SELECT ip, COUNT(*) AS c FROM ep_api_logs WHERE outcome = 'auth_failed' AND created_at >= ? GROUP BY ip ORDER BY c DESC LIMIT 5", [$since24])
        : [];
?>
<?php if ($view === 'failed'): ?>
<div class="alert alert-light border small">
  Requests rejected for a missing, malformed, wrong, revoked or expired key. Each address is blocked for 15 minutes after <?= (int) API_AUTH_FAIL_LIMIT ?> failures.
  Credentials presented are never logged — only the non-secret key prefix when one was sent.
  <?php if ($topIps): ?><div class="mt-2"><strong>Top sources (24h):</strong> <?php foreach ($topIps as $ti): ?><code class="me-2"><?= ep_h($ti['ip']) ?> × <?= (int) $ti['c'] ?></code><?php endforeach; ?></div><?php endif; ?>
</div>
<?php else: ?>
<form method="get" class="d-flex flex-wrap gap-2 mb-3">
  <input type="hidden" name="view" value="logs">
  <select name="key_filter" class="form-select form-select-sm w-auto" onchange="this.form.submit()">
    <option value="">All keys</option>
    <?php foreach ($allKeys as $ak): ?><option value="<?= (int) $ak['id'] ?>"<?= (int) ($_GET['key_filter'] ?? 0) === (int) $ak['id'] ? ' selected' : '' ?>><?= ep_h($ak['name']) ?></option><?php endforeach; ?>
  </select>
  <select name="outcome" class="form-select form-select-sm w-auto" onchange="this.form.submit()">
    <option value="">All outcomes</option>
    <?php foreach (['ok' => 'Successful', 'client_error' => 'Client error', 'auth_failed' => 'Auth failed', 'forbidden' => 'Forbidden', 'rate_limited' => 'Rate limited', 'server_error' => 'Server error'] as $ov => $ol): ?>
    <option value="<?= $ov ?>"<?= (string) ($_GET['outcome'] ?? '') === $ov ? ' selected' : '' ?>><?= $ol ?></option>
    <?php endforeach; ?>
  </select>
</form>
<?php endif; ?>

<div class="card ep-card shadow-sm border-0">
  <div class="card-header bg-white border-0 pt-4 px-4"><h5 class="mb-0 fw-semibold"><?= $view === 'failed' ? 'Failed authentication log' : 'Request log' ?> <span class="text-muted small fw-normal">· <?= number_format($total) ?> entries · kept <?= (int) API_LOG_RETENTION_DAYS ?> days</span></h5></div>
  <?php apim_render_log_table($logs, true); ?>
  <?php if ($pages > 1): ?>
  <div class="card-footer bg-white d-flex justify-content-between align-items-center small">
    <span>Page <?= $page ?> of <?= $pages ?></span>
    <div class="btn-group">
      <?php $qs = $_GET; unset($qs['page']); ?>
      <?php if ($page > 1): ?><a class="btn btn-sm btn-outline-secondary" href="?<?= ep_h(http_build_query($qs + ['page' => $page - 1])) ?>">Newer</a><?php endif; ?>
      <?php if ($page < $pages): ?><a class="btn btn-sm btn-outline-secondary" href="?<?= ep_h(http_build_query($qs + ['page' => $page + 1])) ?>">Older</a><?php endif; ?>
    </div>
  </div>
  <?php endif; ?>
</div>

<?php
/* =================================================================
 * QUICK REFERENCE
 * ============================================================== */
else:
?>
<div class="card ep-card shadow-sm border-0 mb-4"><div class="card-body p-4">
  <h5 class="fw-semibold">Connecting an application</h5>
  <p class="text-muted">Base URL: <code><?= ep_h($apiBase) ?></code> · JSON over HTTPS · versioned (<code>v1</code>).</p>
<pre class="bg-dark text-light rounded p-3 small mb-3"><code>curl -H "Authorization: Bearer ep_live_xxxxxxxx_&lt;secret&gt;" \
     <?= ep_h($apiBase) ?>/leads?status=new&amp;per_page=25

curl -X POST -H "Authorization: Bearer …" -H "Content-Type: application/json" \
     -d '{"institute_name":"Green Valley School","contact_name":"A. Khan","whatsapp_full":"923001234567"}' \
     <?= ep_h($apiBase) ?>/leads</code></pre>
  <p class="small text-muted mb-0">Test a key with <code>GET /me</code>. Responses are <code>{ "success", "message", "data", "meta" }</code>; errors are <code>{ "success": false, "message", "error_code" }</code>. Full guide: <code>API_DOCUMENTATION.md</code> in the site root · OpenAPI spec: <a href="../api/v1/openapi.json" target="_blank" rel="noopener"><code>api/v1/openapi.json</code></a> (import into Postman / Swagger UI).</p>
</div></div>
<div class="card ep-card shadow-sm border-0"><div class="table-responsive">
  <table class="table table-sm align-middle mb-0">
    <thead class="table-light"><tr><th>Module</th><th>Endpoints</th><th>Permission</th></tr></thead>
    <tbody>
      <?php
      $routes = api_all_routes();
      $byModule = [];
      foreach ($routes as [$rm, $rp, $rmod, $ract]) {
          if ($rmod !== null && $rm !== 'PUT') {
              $byModule[$rmod][] = [$rm, $rp, $ract];
          }
      }
      foreach ($byModule as $mod => $list): foreach ($list as $i => [$rm, $rp, $ract]): ?>
      <tr>
        <td class="fw-semibold"><?= $i === 0 ? ep_h(api_modules()[$mod]['label']) : '' ?></td>
        <td><span class="badge bg-light text-dark border"><?= ep_h($rm) ?></span> <code><?= ep_h($rp) ?></code></td>
        <td class="small text-muted"><?= ep_h($mod . ':' . $ract) ?></td>
      </tr>
      <?php endforeach; endforeach; ?>
    </tbody>
  </table>
</div></div>
<?php endif; ?>

<?php
/** Shared log table. */
function apim_render_log_table(array $logs, bool $showKey): void
{
    ?>
    <div class="table-responsive">
      <table class="table table-sm table-hover align-middle mb-0">
        <thead class="table-light"><tr>
          <th>Time</th><?php if ($showKey): ?><th>Key</th><?php endif; ?><th>Request</th><th>Status</th><th>Error</th><th>IP</th><th class="text-end">ms</th>
        </tr></thead>
        <tbody>
        <?php if (!$logs): ?><tr><td colspan="7" class="text-center text-muted py-4">No requests recorded.</td></tr><?php endif; ?>
        <?php foreach ($logs as $l): ?>
          <tr>
            <td class="small text-nowrap text-muted"><?= ep_h(apim_dt($l['created_at'])) ?></td>
            <?php if ($showKey): ?><td class="small"><?= ep_h($l['key_name'] ?? ($l['key_prefix'] ?: '—')) ?></td><?php endif; ?>
            <td class="small"><span class="badge bg-light text-dark border"><?= ep_h($l['method']) ?></span> <code class="text-break"><?= ep_h($l['path']) ?></code></td>
            <td><?= apim_http_badge((int) $l['status_code']) ?></td>
            <td class="small text-muted"><?= ep_h($l['error_code'] ?? '') ?></td>
            <td class="small text-nowrap"><?= ep_h($l['ip']) ?></td>
            <td class="small text-end text-muted"><?= (int) $l['duration_ms'] ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php
}
?>

<script>
document.addEventListener('DOMContentLoaded', function () {
  function copy(text, btn) {
    var done = function () {
      if (!btn) return;
      var old = btn.innerHTML;
      btn.innerHTML = '<i class="bi bi-check2"></i> Copied';
      setTimeout(function () { btn.innerHTML = old; }, 1500);
    };
    if (navigator.clipboard && window.isSecureContext) {
      navigator.clipboard.writeText(text).then(done);
    } else {
      var t = document.createElement('textarea'); t.value = text; document.body.appendChild(t); t.select();
      try { document.execCommand('copy'); done(); } catch (e) {}
      document.body.removeChild(t);
    }
  }
  document.querySelectorAll('[data-copy]').forEach(function (b) {
    b.addEventListener('click', function () { copy(b.getAttribute('data-copy'), b); });
  });
  document.querySelectorAll('[data-copy-target]').forEach(function (b) {
    b.addEventListener('click', function () { copy(document.querySelector(b.getAttribute('data-copy-target')).value, b); });
  });
  document.querySelectorAll('select[name="expiry_preset"]').forEach(function (sel) {
    var custom = sel.parentNode.querySelector('input[name="expires_custom"]');
    sel.addEventListener('change', function () { if (custom) custom.classList.toggle('d-none', sel.value !== 'custom'); });
  });
  var awan = document.getElementById('apimPresetAwan');
  if (awan) {
    awan.addEventListener('click', function () {
      var f = awan.closest('form');
      f.querySelector('[name=name]').value = 'Awan Solution Unified Inbox';
      f.querySelector('[name=app_name]').value = 'Awan Solution Unified Inbox';
      f.querySelector('[name=description]').value = 'Unified Inbox: reads/creates/updates leads; read-only access to blogs, jobs, job applications and reports. No delete, no applicant documents, no users or media.';
      f.querySelector('[name=expiry_preset]').value = '365';
      f.querySelector('[name=rate_limit_per_min]').value = 120;
      var allow = { leads: ['read', 'create', 'update'], blogs: ['read'], jobs: ['read'], applications: ['read'], reports: ['read'] };
      f.querySelectorAll('.apim-perm').forEach(function (c) {
        var m = c.name.match(/perm\[(\w+)\]\[(\w+)\]/);
        c.checked = !!(m && allow[m[1]] && allow[m[1]].indexOf(m[2]) !== -1);
      });
    });
  }
  document.querySelectorAll('[data-apim-preset]').forEach(function (b) {
    b.addEventListener('click', function () {
      var mode = b.getAttribute('data-apim-preset');
      var scope = b.closest('.col-12') || document;
      scope.querySelectorAll('.apim-perm').forEach(function (c) {
        if (c.disabled) return;
        // Presets never tick the sensitive scopes: tick Job Publishing / Applicant Documents by hand
        // (Job Publishing is also refused by the server unless the key has an IP allowlist).
        if (/^perm\[(job_publishing|applicant_documents)\]/.test(c.name)) { c.checked = false; return; }
        c.checked = mode === 'all' || (mode === 'read' && c.getAttribute('data-action') === 'read');
      });
    });
  });
});
</script>

<?php cms_page_end(); ?>
