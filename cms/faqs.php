<?php
/**
 * Admin — FAQs.
 *
 * Backs the public /faqs.php accordion, its category tabs, the homepage
 * "Featured" preview, and the FAQPage JSON-LD schema — includes/faqs-data.php
 * reads this table (falling back to a hardcoded list only if the table is
 * ever missing, e.g. before scripts/add-faqs.sql has been run).
 */
require_once __DIR__ . '/includes/layout.php';
global $m;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    cms_require_permission('faqs.manage');
    if (!cms_verify_csrf($_POST['_csrf'] ?? null)) {
        cms_flash('error', 'Invalid request token.');
        header('Location: faqs.php');
        exit;
    }

    $action = (string) ($_POST['action'] ?? 'save');
    $id = (int) ($_POST['id'] ?? 0);

    if ($action === 'delete' && $id > 0) {
        $m->where('id', $id);
        $m->delete('ep_faqs');
        cms_flash('success', 'FAQ deleted.');
        header('Location: faqs.php');
        exit;
    }

    $question = trim((string) ($_POST['question'] ?? ''));
    $answer = trim((string) ($_POST['answer'] ?? ''));
    $category = trim((string) ($_POST['category'] ?? ''));

    if ($question === '' || $answer === '') {
        cms_flash('error', 'A question and answer are both required.');
        header('Location: faqs.php' . ($id ? '?edit=' . $id : '?add=1'));
        exit;
    }

    $data = [
        'category'   => $category,
        'question'   => mb_substr($question, 0, 300),
        'answer'     => $answer,
        'featured'   => isset($_POST['featured']) ? 1 : 0,
        'status'     => ep_careers_pick((string) ($_POST['status'] ?? 'Active'), ['Draft', 'Active'], 'Active'),
        'sort_order' => (int) ($_POST['sort_order'] ?? 0),
    ];

    if ($id > 0) {
        $m->where('id', $id);
        $ok = $m->update('ep_faqs', $data);
        cms_flash($ok ? 'success' : 'error', $ok ? 'FAQ updated.' : 'No changes saved.');
    } else {
        $data['faq_key'] = cms_slugify($question) . '-' . substr(md5(uniqid('', true)), 0, 6);
        $ok = $m->insert('ep_faqs', $data);
        cms_flash($ok ? 'success' : 'error', $ok ? 'FAQ added.' : 'Could not save FAQ.');
    }
    header('Location: faqs.php');
    exit;
}

$m->orderBy('sort_order', 'ASC');
$categories = $m->get('ep_faq_categories') ?: [];
$categoryLabels = array_column($categories, 'label', 'cat_key');

$edit = null;
if (isset($_GET['edit'])) {
    $m->where('id', (int) $_GET['edit']);
    $edit = $m->getOne('ep_faqs');
}
$adding = isset($_GET['add']) && !$edit;

$filterCat = trim((string) ($_GET['category'] ?? ''));
if ($filterCat !== '') {
    $m->where('category', $filterCat);
}
$m->orderBy('category', 'ASC');
$m->orderBy('sort_order', 'ASC');
$faqs = $m->get('ep_faqs') ?: [];

cms_page_start('FAQs', 'faqs.manage', 'faqs.manage', false, 'Powers /faqs.php, its category tabs, the homepage preview and FAQPage schema');
?>

<?php if ($edit || $adding): ?>
<div class="card ep-card shadow-sm border-0 mb-4">
  <div class="card-header bg-white border-bottom py-3 px-4">
    <h5 class="mb-0 fw-semibold"><?= $edit ? 'Edit FAQ' : 'Add an FAQ' ?></h5>
  </div>
  <div class="card-body p-4">
    <form method="post" class="row g-3">
      <input type="hidden" name="_csrf" value="<?= ep_h(cms_csrf()) ?>">
      <input type="hidden" name="action" value="save">
      <input type="hidden" name="id" value="<?= ep_h((string) ($edit['id'] ?? 0)) ?>">

      <div class="col-12">
        <label class="form-label">Question</label>
        <input type="text" class="form-control" name="question" maxlength="300" required
               value="<?= ep_h((string) ($edit['question'] ?? '')) ?>">
      </div>

      <div class="col-12">
        <label class="form-label">Answer</label>
        <textarea class="form-control" name="answer" rows="5" required><?= ep_h((string) ($edit['answer'] ?? '')) ?></textarea>
        <small class="text-muted">Plain text. <code>{{total_clients}}</code> is replaced with the live school count.</small>
      </div>

      <div class="col-md-4">
        <label class="form-label">Category</label>
        <select class="form-select" name="category">
          <?php foreach ($categories as $cat): ?>
          <option value="<?= ep_h($cat['cat_key']) ?>"<?= (string) ($edit['category'] ?? '') === $cat['cat_key'] ? ' selected' : '' ?>><?= ep_h($cat['label']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>

      <div class="col-md-3">
        <label class="form-label">Sort order</label>
        <input type="number" class="form-control" name="sort_order" value="<?= ep_h((string) ($edit['sort_order'] ?? 0)) ?>">
      </div>

      <div class="col-md-2">
        <label class="form-label">Status</label>
        <select class="form-select" name="status">
          <?php foreach (['Draft', 'Active'] as $st): ?>
          <option value="<?= ep_h($st) ?>"<?= (string) ($edit['status'] ?? 'Active') === $st ? ' selected' : '' ?>><?= ep_h($st) ?></option>
          <?php endforeach; ?>
        </select>
      </div>

      <div class="col-md-3">
        <label class="form-label d-block">Featured</label>
        <div class="form-check form-switch mt-2">
          <input class="form-check-input" type="checkbox" name="featured" id="faqFeatured"
                 <?= !empty($edit['featured']) ? ' checked' : '' ?>>
          <label class="form-check-label" for="faqFeatured">Shown in the homepage preview</label>
        </div>
      </div>

      <div class="col-12 d-flex gap-2">
        <button type="submit" class="btn btn-primary"><i class="bi bi-check-lg me-1"></i><?= $edit ? 'Save changes' : 'Add FAQ' ?></button>
        <a href="faqs.php" class="btn btn-outline-secondary">Cancel</a>
      </div>
    </form>
  </div>
</div>
<?php endif; ?>

<div class="card ep-card shadow-sm border-0">
  <div class="card-header bg-white border-bottom py-3 px-4 d-flex align-items-center justify-content-between flex-wrap gap-2">
    <h5 class="mb-0 fw-semibold">FAQs (<?= count($faqs) ?>)</h5>
    <div class="d-flex align-items-center gap-2">
      <form method="get" class="d-flex align-items-center gap-2">
        <select name="category" class="form-select form-select-sm" onchange="this.form.submit()">
          <option value="">All categories</option>
          <?php foreach ($categories as $cat): ?>
          <option value="<?= ep_h($cat['cat_key']) ?>"<?= $filterCat === $cat['cat_key'] ? ' selected' : '' ?>><?= ep_h($cat['label']) ?></option>
          <?php endforeach; ?>
        </select>
      </form>
      <a href="faqs.php?add=1" class="btn btn-sm btn-primary"><i class="bi bi-plus-lg me-1"></i>Add FAQ</a>
    </div>
  </div>
  <div class="card-body p-0">
    <?php if (!$faqs): ?>
    <div class="p-4 text-muted">No FAQs<?= $filterCat ? ' in this category' : '' ?> yet.</div>
    <?php else: ?>
    <table class="table table-hover align-middle mb-0">
      <thead class="table-light">
        <tr>
          <th>Question</th>
          <th style="width:160px">Category</th>
          <th style="width:90px" class="text-center">Order</th>
          <th style="width:90px" class="text-center">Featured</th>
          <th style="width:100px">Status</th>
          <th style="width:120px"></th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($faqs as $faq): ?>
        <tr>
          <td class="fw-semibold"><?= ep_h((string) $faq['question']) ?></td>
          <td class="small text-muted"><?= ep_h($categoryLabels[$faq['category']] ?? $faq['category']) ?></td>
          <td class="text-center"><?= (int) $faq['sort_order'] ?></td>
          <td class="text-center">
            <?php if ((int) $faq['featured'] === 1): ?>
            <i class="bi bi-star-fill text-warning" title="Featured on homepage"></i>
            <?php endif; ?>
          </td>
          <td>
            <span class="badge <?= (string) $faq['status'] === 'Active' ? 'bg-success' : 'bg-secondary' ?>"><?= ep_h((string) $faq['status']) ?></span>
          </td>
          <td class="text-end text-nowrap">
            <a href="faqs.php?edit=<?= (int) $faq['id'] ?>" class="btn btn-sm btn-outline-secondary" title="Edit">
              <i class="bi bi-pencil"></i>
            </a>
            <form method="post" class="d-inline" onsubmit="return confirm('Delete this FAQ?');">
              <input type="hidden" name="_csrf" value="<?= ep_h(cms_csrf()) ?>">
              <input type="hidden" name="action" value="delete">
              <input type="hidden" name="id" value="<?= (int) $faq['id'] ?>">
              <button type="submit" class="btn btn-sm btn-outline-danger" title="Delete">
                <i class="bi bi-trash3"></i>
              </button>
            </form>
          </td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
    <?php endif; ?>
  </div>
</div>

<?php cms_page_end(); ?>
