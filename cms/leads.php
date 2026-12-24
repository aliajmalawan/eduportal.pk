<?php
require_once __DIR__ . '/includes/layout.php';
global $m;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (cms_verify_csrf($_POST['_csrf'] ?? null) && ($_POST['action'] ?? '') === 'status') {
        $id      = (int) ($_POST['id'] ?? 0);
        $status  = (string) ($_POST['status'] ?? 'new');
        $allowed = ['new', 'contacted', 'qualified', 'closed', 'spam'];
        if (!in_array($status, $allowed, true)) { $status = 'new'; }
        $m->where('id', $id);
        $prevLead = $m->getOne('ep_demo_leads', 'status, admin_notes');
        $newNotes = trim((string) ($_POST['admin_notes'] ?? ''));
        $m->where('id', $id);
        $ok = $m->update('ep_demo_leads', ['status' => $status, 'admin_notes' => $newNotes]);
        if ($ok && $prevLead && ((string) $prevLead['status'] !== $status || (string) ($prevLead['admin_notes'] ?? '') !== $newNotes)) {
            ep_webhook_emit('lead.updated', $id);
        }
        if ($ok && $prevLead) {
            // Same audit trail the REST API writes (GET /api/v1/leads/{id}/history).
            $adminLabel = 'admin:' . (string) (cms_user()['name'] ?? 'unknown');
            if ((string) $prevLead['status'] !== $status) {
                api_lead_history_log($id, 'status_changed', 'status', $prevLead['status'], $status, 'admin', $adminLabel);
            }
            if ((string) ($prevLead['admin_notes'] ?? '') !== $newNotes) {
                api_lead_history_log($id, 'note_changed', 'admin_notes', '(text)', '(text)', 'admin', $adminLabel);
            }
        }
        cms_flash($ok ? 'success' : 'error', $ok ? 'Lead updated.' : 'No change made.');
    }
    header('Location: leads.php');
    exit;
}

// Leads archived through the REST API are hidden from the pipeline.
$leads = $m->rawQuery('SELECT * FROM ep_demo_leads WHERE archived_at IS NULL ORDER BY created_at DESC LIMIT 200');

// Pipeline counts
$counts = ['new' => 0, 'contacted' => 0, 'qualified' => 0, 'closed' => 0, 'spam' => 0];
foreach ($leads as $l) {
    $s = (string) $l['status'];
    if (isset($counts[$s])) $counts[$s]++;
}
$total      = count($leads);
$convRate   = $total > 0 ? round(($counts['closed'] / $total) * 100, 1) : 0;
$activeCount = $counts['new'] + $counts['contacted'] + $counts['qualified'];

cms_page_start('Leads', 'leads', 'leads.manage', false, 'Demo requests & lead pipeline management');
?>

<!-- Pipeline summary -->
<div class="row g-3 mb-4">
  <?php
  $summary = [
    ['New',       $counts['new'],       'bg-primary',   'primary'],
    ['Contacted', $counts['contacted'], 'bg-warning',   'warning'],
    ['Qualified', $counts['qualified'], 'bg-info',      'info'],
    ['Closed',    $counts['closed'],    'bg-success',   'success'],
    ['Spam',      $counts['spam'],      'bg-secondary', 'secondary'],
  ];
  foreach ($summary as [$slabel, $scount, $sbadge, $stone]):
    $spct = $total > 0 ? round(($scount / $total) * 100) : 0;
  ?>
  <div class="col-6 col-lg">
    <div class="card ep-card shadow-sm border-0 ep-stat-<?= $stone ?>">
      <div class="card-body px-3 py-3">
        <div class="d-flex justify-content-between align-items-start mb-2">
          <span class="ep-stat-label"><?= $slabel ?></span>
          <span class="badge <?= $sbadge ?> badge-status"><?= $scount ?></span>
        </div>
        <div class="ep-stat-value" style="font-size:1.5rem"><?= $spct ?>%</div>
        <div class="ep-pipeline-bar mt-1">
          <div class="ep-pipeline-bar-fill <?= $sbadge ?>" style="width:<?= $spct ?>%"></div>
        </div>
      </div>
    </div>
  </div>
  <?php endforeach; ?>
  <div class="col-6 col-lg">
    <div class="card ep-card shadow-sm border-0 ep-stat-teal">
      <div class="card-body px-3 py-3">
        <div class="d-flex justify-content-between align-items-start mb-2">
          <span class="ep-stat-label">Conversion</span>
          <span class="badge bg-teal badge-status" style="background:#0d9488!important"><?= $convRate ?>%</span>
        </div>
        <div class="ep-stat-value" style="font-size:1.5rem"><?= $convRate ?>%</div>
        <div class="ep-pipeline-bar mt-1">
          <div class="ep-pipeline-bar-fill bg-success" style="width:<?= $convRate ?>%"></div>
        </div>
      </div>
    </div>
  </div>
</div>

<!-- Leads table -->
<style>
  .ep-leads-toolbar { gap:.75rem; }
  .ep-leads-chips { display:flex; flex-wrap:wrap; gap:.4rem; }
  .ep-chip { border:1px solid #e5e7eb; background:#fff; color:#475569; border-radius:999px; padding:.28rem .8rem; font-size:.8rem; font-weight:500; line-height:1.2; cursor:pointer; transition:all .15s; }
  .ep-chip:hover { border-color:#94a3b8; color:#0f172a; }
  .ep-chip.active { background:#0f172a; border-color:#0f172a; color:#fff; }
  .ep-chip .n { opacity:.65; font-weight:600; margin-left:.25rem; }
  .ep-leads-search { position:relative; }
  .ep-leads-search i { position:absolute; left:.7rem; top:50%; transform:translateY(-50%); color:#94a3b8; pointer-events:none; }
  .ep-leads-search .form-control { padding-left:2.2rem !important; width:290px; max-width:100%; }
  #leadsTable thead th { position:sticky; top:0; z-index:2; background:#f8fafc; font-size:.7rem; text-transform:uppercase; letter-spacing:.05em; color:#64748b; font-weight:700; border-bottom:1px solid #e5e7eb; white-space:nowrap; }
  .ep-leads-wrap { max-height:72vh; }
  #leadsTable { width:100%; min-width:900px; }
  #leadsTable th, #leadsTable td { padding-left:.5rem; padding-right:.5rem; }
  #leadsTable th:first-child, #leadsTable td:first-child { padding-left:1.1rem; }
  #leadsTable th:last-child, #leadsTable td:last-child { padding-right:1.1rem; }
  #leadsTable tbody td { padding-top:.7rem; padding-bottom:.7rem; border-color:#f1f5f9; }
  #leadsTable td[data-col="designation"] { max-width:130px; }
  #leadsTable td[data-col="contact"] { max-width:140px; }
  #leadsTable tbody tr { transition:background .12s; }
  .ep-lead-inst { font-weight:600; color:#0f172a; }
  .ep-pill { display:inline-flex; align-items:center; gap:.35rem; background:#eff6ff; color:#1d4ed8; border-radius:999px; padding:.18rem .6rem; font-size:.78rem; font-weight:600; white-space:nowrap; }
  .ep-pill-muted { background:#f1f5f9; color:#94a3b8; font-weight:500; }
  .ep-wa { display:inline-flex; align-items:center; gap:.3rem; color:#15803d; background:#f0fdf4; border:1px solid #bbf7d0; border-radius:8px; padding:.2rem .45rem; font-size:.78rem; font-weight:500; text-decoration:none; white-space:nowrap; }
  .ep-wa:hover { background:#dcfce7; color:#166534; }
  .ep-status-select { font-weight:600; font-size:.8rem; border-width:1px; min-width:96px; }
  .ep-status-select[data-s="new"]       { background-color:#eff6ff; border-color:#bfdbfe; color:#1d4ed8; }
  .ep-status-select[data-s="contacted"] { background-color:#fffbeb; border-color:#fde68a; color:#b45309; }
  .ep-status-select[data-s="qualified"] { background-color:#ecfeff; border-color:#a5f3fc; color:#0e7490; }
  .ep-status-select[data-s="closed"]    { background-color:#f0fdf4; border-color:#bbf7d0; color:#15803d; }
  .ep-status-select[data-s="spam"]      { background-color:#f1f5f9; border-color:#e2e8f0; color:#64748b; }
  .ep-lead-notes { width:100%; min-width:120px; resize:vertical; font-size:.82rem; }
  .ep-save-btn { opacity:.35; pointer-events:none; transition:opacity .15s; }
  .ep-save-btn.dirty { opacity:1; pointer-events:auto; }
  #leadsTable tr.ep-row-dirty { background:#fffdf5; }
  .ep-leads-foot { font-size:.8rem; color:#64748b; }
</style>

<div class="card ep-card shadow-sm border-0 mb-4">
  <div class="card-header bg-white border-0 pt-4 px-4 pb-3">
    <div class="d-flex flex-wrap align-items-start justify-content-between ep-leads-toolbar">
      <div>
        <h5 class="mb-0 fw-semibold">Lead Pipeline</h5>
        <p class="text-muted small mb-0">
          <?= $total ?> total ·
          <span class="text-primary fw-semibold"><?= $counts['new'] ?> new</span> ·
          <span class="text-warning fw-semibold"><?= $activeCount ?> active</span> ·
          <span class="text-success fw-semibold"><?= $counts['closed'] ?> closed</span>
        </p>
      </div>
      <div class="d-flex gap-2 align-items-center flex-wrap">
        <div class="ep-leads-search">
          <i class="bi bi-search"></i>
          <input type="search" id="leadSearch" class="form-control form-control-sm" placeholder="Search leads…" aria-label="Search leads">
        </div>
        <button type="button" class="btn btn-sm btn-outline-secondary" id="leadExport" title="Download the leads currently shown as a CSV file">
          <i class="bi bi-download me-1"></i>Export CSV
        </button>
      </div>
    </div>
    <div class="ep-leads-chips mt-3" id="leadChips" role="group" aria-label="Filter by status">
      <button type="button" class="ep-chip active" data-filter="all">All<span class="n"><?= $total ?></span></button>
      <?php foreach (['new' => 'New', 'contacted' => 'Contacted', 'qualified' => 'Qualified', 'closed' => 'Closed', 'spam' => 'Spam'] as $fv => $fl): ?>
      <button type="button" class="ep-chip" data-filter="<?= $fv ?>"><?= $fl ?><span class="n"><?= (int) $counts[$fv] ?></span></button>
      <?php endforeach; ?>
    </div>
  </div>

  <div class="table-responsive ep-leads-wrap">
    <table class="table table-hover align-middle mb-0" id="leadsTable">
      <thead>
        <tr>
          <th>Date</th>
          <th style="width:20%">Institute</th>
          <th>Strength</th>
          <th>Contact</th>
          <th>Designation</th>
          <th>WhatsApp</th>
          <th>Status</th>
          <th style="width:20%">Notes</th>
          <th class="text-end" style="width:48px"></th>
        </tr>
      </thead>
      <tbody>
        <?php if (!$leads): ?>
        <tr class="ep-empty"><td colspan="9" class="text-muted py-5 text-center">
          <i class="bi bi-inbox fs-2 d-block mb-2 text-secondary"></i>
          No leads yet. Demo requests from your website will appear here.
        </td></tr>
        <?php endif; ?>

        <?php foreach ($leads as $lead):
          $status = (string) $lead['status'];
          if (!isset($counts[$status])) { $status = 'new'; }
          $lid = (int) $lead['id'];
          $waDigits = preg_replace('/\D/', '', (string) $lead['whatsapp_full']);
          $strength = trim((string) ($lead['student_count'] ?? ''));
        ?>
        <tr data-status="<?= ep_h($status) ?>" data-id="<?= $lid ?>">
          <td class="text-muted small text-nowrap" data-col="date"><?= ep_h(ep_format_date($lead['created_at'], 'M j, Y')) ?><br><span style="font-size:.7rem"><?= ep_h(ep_format_date($lead['created_at'], 'H:i')) ?></span></td>
          <td data-col="institute"><div class="ep-lead-inst"><?= ep_h($lead['institute_name']) ?></div></td>
          <td data-col="strength">
            <?php if ($strength !== ''): ?>
            <span class="ep-pill"><i class="bi bi-people-fill"></i><?= ep_h($strength) ?></span>
            <?php else: ?>
            <span class="ep-pill ep-pill-muted">—</span>
            <?php endif; ?>
          </td>
          <td data-col="contact"><?= ep_h($lead['contact_name']) ?></td>
          <td class="small text-muted" data-col="designation"><?= ep_h($lead['designation']) ?></td>
          <td class="text-nowrap" data-col="whatsapp">
            <?php if ($waDigits !== ''): ?>
            <a class="ep-wa" href="https://wa.me/<?= $waDigits ?>" target="_blank" rel="noopener" title="Open WhatsApp chat">
              <i class="bi bi-whatsapp"></i><?= ep_h($lead['whatsapp_full']) ?>
            </a>
            <?php else: ?>
            <span class="text-muted">—</span>
            <?php endif; ?>
          </td>
          <td>
            <?php // One form per lead; the controls in the neighbouring cells join it via the form="" attribute so the markup stays valid. ?>
            <form method="post" id="lf<?= $lid ?>" class="ep-lead-form">
              <input type="hidden" name="_csrf" value="<?= ep_h(cms_csrf()) ?>">
              <input type="hidden" name="action" value="status">
              <input type="hidden" name="id" value="<?= $lid ?>">
            </form>
            <select name="status" form="lf<?= $lid ?>" class="form-select form-select-sm ep-status-select" data-s="<?= ep_h($status) ?>" data-orig="<?= ep_h($status) ?>" aria-label="Status for <?= ep_h($lead['institute_name']) ?>">
              <?php foreach (['new', 'contacted', 'qualified', 'closed', 'spam'] as $s): ?>
              <option value="<?= $s ?>"<?= $status === $s ? ' selected' : '' ?>><?= ucfirst($s) ?></option>
              <?php endforeach; ?>
            </select>
          </td>
          <td>
            <textarea name="admin_notes" form="lf<?= $lid ?>" class="form-control form-control-sm ep-lead-notes" rows="2" placeholder="Add notes…" data-orig="<?= ep_h($lead['admin_notes'] ?? '') ?>" aria-label="Notes for <?= ep_h($lead['institute_name']) ?>"><?= ep_h($lead['admin_notes'] ?? '') ?></textarea>
          </td>
          <td class="text-end">
            <button class="btn btn-sm btn-primary ep-save-btn" type="submit" form="lf<?= $lid ?>" title="Save status and notes" aria-label="Save lead"><i class="bi bi-check-lg"></i></button>
          </td>
        </tr>
        <?php endforeach; ?>
        <tr class="ep-nomatch" style="display:none"><td colspan="9" class="text-muted py-5 text-center">
          <i class="bi bi-search fs-2 d-block mb-2 text-secondary"></i>No leads match your search or filter.
        </td></tr>
      </tbody>
    </table>
  </div>
  <div class="card-footer bg-white border-0 px-4 py-3 d-flex flex-wrap justify-content-between gap-2 ep-leads-foot">
    <span id="leadCount">Showing <?= $total ?> of <?= $total ?></span>
    <?php if ($total >= 200): ?>
    <span>Showing the latest 200 leads.</span>
    <?php endif; ?>
  </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
  var table  = document.getElementById('leadsTable');
  var search = document.getElementById('leadSearch');
  var chips  = document.querySelectorAll('#leadChips .ep-chip');
  var count  = document.getElementById('leadCount');
  var rows   = Array.prototype.slice.call(table.querySelectorAll('tbody tr[data-id]'));
  var noMatch = table.querySelector('.ep-nomatch');
  var filter = 'all';

  function apply() {
    var q = (search.value || '').toLowerCase().trim(), shown = 0;
    rows.forEach(function (r) {
      var okStatus = filter === 'all' || r.getAttribute('data-status') === filter;
      var hay = r.textContent + ' ' + (r.querySelector('textarea') ? r.querySelector('textarea').value : '');
      var ok = okStatus && (q === '' || hay.toLowerCase().indexOf(q) !== -1);
      r.style.display = ok ? '' : 'none';
      if (ok) shown++;
    });
    if (noMatch) noMatch.style.display = (rows.length && !shown) ? '' : 'none';
    count.textContent = 'Showing ' + shown + ' of ' + rows.length;
  }

  chips.forEach(function (c) {
    c.addEventListener('click', function () {
      chips.forEach(function (x) { x.classList.remove('active'); });
      c.classList.add('active');
      filter = c.getAttribute('data-filter');
      apply();
    });
  });
  search.addEventListener('input', apply);

  // Save button lights up only when this row's status or notes changed.
  rows.forEach(function (r) {
    var sel = r.querySelector('select'), ta = r.querySelector('textarea'), btn = r.querySelector('.ep-save-btn');
    function check() {
      sel.setAttribute('data-s', sel.value);
      var dirty = sel.value !== sel.getAttribute('data-orig') || ta.value !== ta.getAttribute('data-orig');
      btn.classList.toggle('dirty', dirty);
      r.classList.toggle('ep-row-dirty', dirty);
    }
    sel.addEventListener('change', check);
    ta.addEventListener('input', check);
  });

  // CSV of the rows currently visible.
  document.getElementById('leadExport').addEventListener('click', function () {
    var cols = ['date', 'institute', 'strength', 'contact', 'designation', 'whatsapp'];
    var head = ['Date', 'Institute', 'School Strength', 'Contact', 'Designation', 'WhatsApp', 'Status', 'Notes'];
    var out = [head];
    rows.forEach(function (r) {
      if (r.style.display === 'none') return;
      var line = cols.map(function (c) {
        var td = r.querySelector('[data-col="' + c + '"]');
        return td ? td.textContent.replace(/\s+/g, ' ').trim() : '';
      });
      line.push(r.querySelector('select').value);
      line.push(r.querySelector('textarea').value);
      out.push(line);
    });
    var csv = out.map(function (l) {
      return l.map(function (v) { return '"' + String(v).replace(/"/g, '""') + '"'; }).join(',');
    }).join('\r\n');
    var a = document.createElement('a');
    a.href = URL.createObjectURL(new Blob(['\ufeff' + csv], { type: 'text/csv;charset=utf-8' }));
    a.download = 'leads-' + new Date().toISOString().slice(0, 10) + '.csv';
    document.body.appendChild(a); a.click(); a.remove();
  });
});
</script>

<?php cms_page_end(); ?>
