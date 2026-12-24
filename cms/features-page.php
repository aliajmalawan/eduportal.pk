<?php
/**
 * Admin — the /features.php page.
 *
 * Not to be confused with features.php next door, which manages the
 * homepage's product-tour cards (ep_home_feature_cards). This one backs the
 * public All Features page: its heading, its four category sections, the 23
 * blocks inside them, and the image on each block.
 *
 * ep_features and ep_feature_categories already existed and had never been
 * wired to anything -- the page was 23 blocks of hardcoded markup.
 * scripts/add-features-page-cms.sql seeds them from exactly what the page
 * said, so switching it over changed no words at all.
 */
require_once __DIR__ . '/includes/layout.php';
global $m;

// Shares the permission with the homepage tour: both are "the features
// content", and inventing a second permission would leave every existing
// admin locked out of this page until someone granted it.
const FP_PERM = 'features.manage';

/** The colours a block can use when it has no image of its own. */
const FP_STYLES = ['image', 'blue', 'green', 'purple', 'indigo', 'amber', 'rose', 'coral', 'orange', 'teal'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    cms_require_permission(FP_PERM);
    if (!cms_verify_csrf($_POST['_csrf'] ?? null)) {
        cms_flash('error', 'Invalid request token.');
        header('Location: features-page.php');
        exit;
    }

    $action = (string) ($_POST['action'] ?? '');

    // ---- the page's own heading and its closing panel --------------------
    if ($action === 'save_copy') {
        // Upserting by hand, the way cms/settings.php does -- there is no
        // shared writer for ep_site_settings, only ep_setting() for reads.
        $keys = ['hero_label', 'hero_title', 'hero_text', 'cta_label', 'cta_title', 'cta_text'];
        foreach ($keys as $k) {
            $key = 'features_' . $k;
            $val = trim((string) ($_POST[$k] ?? ''));
            $m->where('setting_key', $key);
            $row = $m->getOne('ep_site_settings');
            if ($row) {
                $m->where('setting_key', $key);
                $m->update('ep_site_settings', ['setting_value' => $val]);
            } else {
                $m->insert('ep_site_settings', [
                    'setting_key' => $key,
                    'setting_value' => $val,
                    'setting_group' => 'features_page',
                ]);
            }
        }
        cms_flash('success', 'Page heading and call-to-action saved.');
        header('Location: features-page.php');
        exit;
    }

    // ---- a category ------------------------------------------------------
    if ($action === 'save_category') {
        $id = (int) ($_POST['id'] ?? 0);
        $title = trim((string) ($_POST['title'] ?? ''));
        if ($title === '') {
            cms_flash('error', 'A category needs a heading.');
            header('Location: features-page.php');
            exit;
        }
        $data = [
            'label' => mb_substr(trim((string) ($_POST['label'] ?? '')), 0, 80),
            'title' => mb_substr($title, 0, 160),
            'description' => trim((string) ($_POST['description'] ?? '')),
            'sort_order' => (int) ($_POST['sort_order'] ?? 0),
            'is_active' => isset($_POST['is_active']) ? 1 : 0,
        ];
        if ($id > 0) {
            $m->where('id', $id);
            $ok = $m->update('ep_feature_categories', $data);
        } else {
            // The slug is the section's #anchor on the public page, so it is
            // generated once and then left alone -- changing it later would
            // break any link pointing at that section.
            $data['slug'] = cms_slugify($title) ?: ('category-' . substr(md5(uniqid('', true)), 0, 6));
            $ok = $m->insert('ep_feature_categories', $data);
        }
        cms_flash($ok ? 'success' : 'error', $ok ? 'Category saved.' : 'No changes saved.');
        header('Location: features-page.php');
        exit;
    }

    // ---- a feature block -------------------------------------------------
    if ($action === 'save_feature') {
        $id = (int) ($_POST['id'] ?? 0);
        $title = trim((string) ($_POST['title'] ?? ''));
        if ($title === '') {
            cms_flash('error', 'A block needs a title.');
            header('Location: features-page.php' . ($id ? '?edit=' . $id : ''));
            exit;
        }

        $existing = [];
        if ($id > 0) {
            $m->where('id', $id);
            $existing = $m->getOne('ep_features') ?: [];
        }

        $slugHint = (string) ($existing['slug'] ?? cms_slugify($title));
        [$path, $w, $h] = cms_upload_feature_image(
            $_FILES['hero_image_file'] ?? null,
            (string) ($existing['hero_image'] ?? ''),
            $slugHint
        );

        $style = (string) ($_POST['visual_style'] ?? 'image');
        if (!in_array($style, FP_STYLES, true)) {
            $style = 'image';
        }

        $data = [
            'category_id' => (int) ($_POST['category_id'] ?? 0) ?: null,
            'title' => mb_substr($title, 0, 200),
            'description' => trim((string) ($_POST['description'] ?? '')),
            'icon' => mb_substr(trim((string) ($_POST['icon'] ?? 'sparkles')), 0, 60) ?: 'sparkles',
            'hero_image' => $path,
            'hero_alt' => mb_substr(trim((string) ($_POST['hero_alt'] ?? '')), 0, 255),
            'visual_style' => $style,
            'layout_align' => ($_POST['layout_align'] ?? 'left') === 'right' ? 'right' : 'left',
            'page_url' => mb_substr(trim((string) ($_POST['page_url'] ?? '')), 0, 255),
            'cta_label' => mb_substr(trim((string) ($_POST['cta_label'] ?? '')), 0, 120),
            'cta2_label' => mb_substr(trim((string) ($_POST['cta2_label'] ?? '')), 0, 120),
            'cta2_url' => mb_substr(trim((string) ($_POST['cta2_url'] ?? '')), 0, 255),
            'sort_order' => (int) ($_POST['sort_order'] ?? 0),
            'show_on_features_page' => isset($_POST['show_on_features_page']) ? 1 : 0,
            'status' => ($_POST['status'] ?? 'published') === 'draft' ? 'draft' : 'published',
        ];

        // Only overwrite the stored size when a new file actually arrived --
        // a save that changes only the wording must not blank the dimensions
        // the existing image was measured at.
        if ($w > 0) {
            $data['hero_w'] = $w;
            $data['hero_h'] = $h;
            // An uploaded picture is its own image, not a crop of the shared
            // dashboard, so the legacy transform is dropped with it.
            $data['hero_crop'] = '';
        }

        if (isset($_POST['remove_image'])) {
            $data['hero_image'] = '';
            $data['hero_crop'] = '';
            $data['hero_w'] = 0;
            $data['hero_h'] = 0;
        }

        if ($id > 0) {
            $m->where('id', $id);
            $ok = $m->update('ep_features', $data);
            cms_flash($ok ? 'success' : 'error', $ok ? 'Block saved.' : 'No changes saved.');
        } else {
            $data['slug'] = cms_slugify($title) . '-' . substr(md5(uniqid('', true)), 0, 6);
            $data['tagline'] = '';
            $data['published_at'] = date('Y-m-d H:i:s');
            $ok = $m->insert('ep_features', $data);
            cms_flash($ok ? 'success' : 'error', $ok ? 'Block added.' : 'Could not add the block.');
        }
        header('Location: features-page.php');
        exit;
    }

    if ($action === 'delete_feature') {
        $m->where('id', (int) ($_POST['id'] ?? 0));
        $ok = $m->delete('ep_features');
        cms_flash($ok ? 'success' : 'error', $ok ? 'Block deleted.' : 'Delete failed.');
        header('Location: features-page.php');
        exit;
    }

    header('Location: features-page.php');
    exit;
}

// ---------------------------------------------------------------- read ----
$m->orderBy('sort_order', 'ASC');
$m->orderBy('id', 'ASC');
$cats = $m->get('ep_feature_categories') ?: [];
$catTitle = array_column($cats, 'title', 'id');

$m->orderBy('sort_order', 'ASC');
$m->orderBy('id', 'ASC');
$features = $m->get('ep_features') ?: [];

$edit = null;
if (isset($_GET['edit'])) {
    $m->where('id', (int) $_GET['edit']);
    $edit = $m->getOne('ep_features');
}
$editCat = null;
if (isset($_GET['cat'])) {
    $m->where('id', (int) $_GET['cat']);
    $editCat = $m->getOne('ep_feature_categories');
}
$addingFeature = isset($_GET['add']) && !$edit;
$addingCat = isset($_GET['addcat']) && !$editCat;

$byCat = [];
foreach ($features as $f) {
    $byCat[(int) ($f['category_id'] ?? 0)][] = $f;
}

$copy = static fn(string $k, string $d = ''): string => (string) ep_copy('features_' . $k, $d);

cms_page_start('Features Page', FP_PERM, FP_PERM, false, 'Backs the public /features.php — its heading, categories, blocks and images');
?>

<?php if ($edit || $addingFeature): ?>
<div class="card ep-card shadow-sm border-0 mb-4">
  <div class="card-header bg-white border-bottom py-3 px-4 d-flex justify-content-between align-items-center">
    <h5 class="mb-0 fw-semibold"><?= $edit ? 'Edit block' : 'Add a block' ?></h5>
    <a href="features-page.php" class="btn btn-sm btn-outline-secondary">Cancel</a>
  </div>
  <div class="card-body p-4">
    <form method="post" enctype="multipart/form-data" class="row g-3">
      <input type="hidden" name="_csrf" value="<?= ep_h(cms_csrf()) ?>">
      <input type="hidden" name="action" value="save_feature">
      <input type="hidden" name="id" value="<?= ep_h((string) ($edit['id'] ?? 0)) ?>">

      <div class="col-md-8">
        <label class="form-label">Title</label>
        <input type="text" class="form-control" name="title" maxlength="200" required
               value="<?= ep_h((string) ($edit['title'] ?? '')) ?>">
      </div>
      <div class="col-md-4">
        <label class="form-label">Section</label>
        <select class="form-select" name="category_id">
          <?php foreach ($cats as $c): ?>
          <option value="<?= (int) $c['id'] ?>" <?= (int) ($edit['category_id'] ?? 0) === (int) $c['id'] ? 'selected' : '' ?>>
            <?= ep_h((string) $c['title']) ?><?= (int) $c['is_active'] ? '' : ' (hidden)' ?>
          </option>
          <?php endforeach; ?>
        </select>
      </div>

      <div class="col-12">
        <label class="form-label">Description</label>
        <textarea class="form-control" name="description" rows="4"><?= ep_h((string) ($edit['description'] ?? '')) ?></textarea>
        <small class="text-muted">Plain text. <code>&lt;strong&gt;</code> and <code>&lt;em&gt;</code> are allowed; everything else is stripped before it renders.</small>
      </div>

      <div class="col-12"><hr class="my-2"></div>

      <div class="col-md-6">
        <label class="form-label">Image</label>
        <input type="file" class="form-control" name="hero_image_file" accept=".png,.jpg,.jpeg,.webp">
        <small class="text-muted">PNG, JPG or WebP, up to 6&nbsp;MB. Stored at up to 1600px wide; its size is recorded so the page reserves the space before it loads.</small>
        <?php if (!empty($edit['hero_image'])): ?>
        <div class="d-flex align-items-center gap-3 mt-2">
          <img src="<?= ep_h(ep_url((string) $edit['hero_image'])) ?>" alt="" style="height:52px;width:auto;border-radius:6px;border:1px solid #e5e7eb">
          <div class="small text-muted">
            <?= ep_h(basename((string) $edit['hero_image'])) ?><br>
            <?= (int) ($edit['hero_w'] ?? 0) ?>&times;<?= (int) ($edit['hero_h'] ?? 0) ?>
          </div>
          <div class="form-check">
            <input class="form-check-input" type="checkbox" name="remove_image" id="rm<?= (int) $edit['id'] ?>">
            <label class="form-check-label small" for="rm<?= (int) $edit['id'] ?>">Remove</label>
          </div>
        </div>
        <?php if (!empty($edit['hero_crop'])): ?>
        <div class="alert alert-warning py-2 px-3 mt-2 mb-0 small">
          This block shows a cropped area of a shared screenshot. Uploading an image of its own replaces the crop.
        </div>
        <?php endif; ?>
        <?php endif; ?>
      </div>

      <div class="col-md-6">
        <label class="form-label">Image description (alt text)</label>
        <input type="text" class="form-control" name="hero_alt" maxlength="255"
               value="<?= ep_h((string) ($edit['hero_alt'] ?? '')) ?>">
        <small class="text-muted">What the picture shows, for screen readers and for when it fails to load.</small>
      </div>

      <div class="col-md-4">
        <label class="form-label">When there is no image</label>
        <select class="form-select" name="visual_style">
          <?php foreach (FP_STYLES as $st): if ($st === 'image') { continue; } ?>
          <option value="<?= ep_h($st) ?>" <?= ($edit['visual_style'] ?? '') === $st ? 'selected' : '' ?>><?= ep_h(ucfirst($st)) ?></option>
          <?php endforeach; ?>
        </select>
        <small class="text-muted">The colour of the icon panel shown instead.</small>
      </div>
      <div class="col-md-4">
        <label class="form-label">Icon</label>
        <input type="text" class="form-control" name="icon" maxlength="60"
               value="<?= ep_h((string) ($edit['icon'] ?? 'sparkles')) ?>">
        <small class="text-muted">A <a href="https://lucide.dev/icons/" target="_blank" rel="noopener">Lucide</a> name, e.g. <code>award</code>.</small>
      </div>
      <div class="col-md-4">
        <label class="form-label">Side</label>
        <select class="form-select" name="layout_align">
          <option value="left" <?= ($edit['layout_align'] ?? 'left') === 'left' ? 'selected' : '' ?>>Image on the left</option>
          <option value="right" <?= ($edit['layout_align'] ?? '') === 'right' ? 'selected' : '' ?>>Image on the right</option>
        </select>
      </div>

      <div class="col-12"><hr class="my-2"></div>

      <div class="col-md-6">
        <label class="form-label">Links to</label>
        <input type="text" class="form-control" name="page_url" maxlength="255"
               value="<?= ep_h((string) ($edit['page_url'] ?? '')) ?>">
        <small class="text-muted">A feature page file name, e.g. <code>fee-management.php</code>. Leave empty for no link.</small>
      </div>
      <div class="col-md-6">
        <label class="form-label">Link wording</label>
        <input type="text" class="form-control" name="cta_label" maxlength="120" placeholder="Explore feature"
               value="<?= ep_h((string) ($edit['cta_label'] ?? '')) ?>">
      </div>
      <div class="col-md-6">
        <label class="form-label">Second link wording <span class="text-muted fw-normal">(optional)</span></label>
        <input type="text" class="form-control" name="cta2_label" maxlength="120"
               value="<?= ep_h((string) ($edit['cta2_label'] ?? '')) ?>">
      </div>
      <div class="col-md-6">
        <label class="form-label">Second link target</label>
        <input type="text" class="form-control" name="cta2_url" maxlength="255"
               value="<?= ep_h((string) ($edit['cta2_url'] ?? '')) ?>">
      </div>

      <div class="col-md-3">
        <label class="form-label">Order</label>
        <input type="number" class="form-control" name="sort_order" value="<?= (int) ($edit['sort_order'] ?? 0) ?>">
      </div>
      <div class="col-md-3">
        <label class="form-label">Status</label>
        <select class="form-select" name="status">
          <option value="published" <?= ($edit['status'] ?? 'published') === 'published' ? 'selected' : '' ?>>Published</option>
          <option value="draft" <?= ($edit['status'] ?? '') === 'draft' ? 'selected' : '' ?>>Draft</option>
        </select>
      </div>
      <div class="col-md-6 d-flex align-items-end">
        <div class="form-check">
          <input class="form-check-input" type="checkbox" name="show_on_features_page" id="sofp"
                 <?= (int) ($edit['show_on_features_page'] ?? 1) ? 'checked' : '' ?>>
          <label class="form-check-label" for="sofp">Show on the features page</label>
        </div>
      </div>

      <div class="col-12 pt-2">
        <button class="btn btn-primary px-4" type="submit"><?= $edit ? 'Save block' : 'Add block' ?></button>
        <a href="features-page.php" class="btn btn-link">Cancel</a>
      </div>
    </form>
  </div>
</div>
<?php endif; ?>

<?php if ($editCat || $addingCat): ?>
<div class="card ep-card shadow-sm border-0 mb-4">
  <div class="card-header bg-white border-bottom py-3 px-4">
    <h5 class="mb-0 fw-semibold"><?= $editCat ? 'Edit section' : 'Add a section' ?></h5>
  </div>
  <div class="card-body p-4">
    <form method="post" class="row g-3">
      <input type="hidden" name="_csrf" value="<?= ep_h(cms_csrf()) ?>">
      <input type="hidden" name="action" value="save_category">
      <input type="hidden" name="id" value="<?= ep_h((string) ($editCat['id'] ?? 0)) ?>">
      <div class="col-md-4">
        <label class="form-label">Small label above the heading</label>
        <input type="text" class="form-control" name="label" maxlength="80"
               value="<?= ep_h((string) ($editCat['label'] ?? '')) ?>">
      </div>
      <div class="col-md-8">
        <label class="form-label">Heading</label>
        <input type="text" class="form-control" name="title" maxlength="160" required
               value="<?= ep_h((string) ($editCat['title'] ?? '')) ?>">
      </div>
      <div class="col-12">
        <label class="form-label">Intro paragraph</label>
        <textarea class="form-control" name="description" rows="3"><?= ep_h((string) ($editCat['description'] ?? '')) ?></textarea>
      </div>
      <div class="col-md-3">
        <label class="form-label">Order</label>
        <input type="number" class="form-control" name="sort_order" value="<?= (int) ($editCat['sort_order'] ?? 0) ?>">
      </div>
      <div class="col-md-9 d-flex align-items-end">
        <div class="form-check">
          <input class="form-check-input" type="checkbox" name="is_active" id="cact" <?= (int) ($editCat['is_active'] ?? 1) ? 'checked' : '' ?>>
          <label class="form-check-label" for="cact">Show this section</label>
        </div>
      </div>
      <div class="col-12 pt-2">
        <button class="btn btn-primary px-4" type="submit">Save section</button>
        <a href="features-page.php" class="btn btn-link">Cancel</a>
      </div>
    </form>
  </div>
</div>
<?php endif; ?>

<div class="card ep-card shadow-sm border-0 mb-4">
  <div class="card-header bg-white border-bottom py-3 px-4">
    <h5 class="mb-0 fw-semibold">Page heading &amp; closing panel</h5>
  </div>
  <div class="card-body p-4">
    <form method="post" class="row g-3">
      <input type="hidden" name="_csrf" value="<?= ep_h(cms_csrf()) ?>">
      <input type="hidden" name="action" value="save_copy">
      <div class="col-md-3">
        <label class="form-label">Label</label>
        <input type="text" class="form-control" name="hero_label" value="<?= ep_h($copy('hero_label')) ?>">
      </div>
      <div class="col-md-9">
        <label class="form-label">Page heading</label>
        <input type="text" class="form-control" name="hero_title" value="<?= ep_h($copy('hero_title')) ?>">
      </div>
      <div class="col-12">
        <label class="form-label">Intro paragraph</label>
        <textarea class="form-control" name="hero_text" rows="2"><?= ep_h($copy('hero_text')) ?></textarea>
      </div>
      <div class="col-12"><hr class="my-2"></div>
      <div class="col-md-3">
        <label class="form-label">Closing label</label>
        <input type="text" class="form-control" name="cta_label" value="<?= ep_h($copy('cta_label')) ?>">
      </div>
      <div class="col-md-9">
        <label class="form-label">Closing heading</label>
        <input type="text" class="form-control" name="cta_title" value="<?= ep_h($copy('cta_title')) ?>">
      </div>
      <div class="col-12">
        <label class="form-label">Closing paragraph</label>
        <textarea class="form-control" name="cta_text" rows="2"><?= ep_h($copy('cta_text')) ?></textarea>
      </div>
      <div class="col-12 pt-2">
        <button class="btn btn-primary px-4" type="submit">Save</button>
      </div>
    </form>
  </div>
</div>

<div class="card ep-card shadow-sm border-0">
  <div class="card-header bg-white border-bottom py-3 px-4 d-flex justify-content-between align-items-center">
    <h5 class="mb-0 fw-semibold">Sections &amp; blocks</h5>
    <div class="d-flex gap-2">
      <a href="features-page.php?addcat=1" class="btn btn-sm btn-outline-secondary">Add section</a>
      <a href="features-page.php?add=1" class="btn btn-sm btn-primary">Add block</a>
      <a href="<?= ep_h(ep_url('features.php')) ?>" target="_blank" rel="noopener" class="btn btn-sm btn-outline-secondary">View page</a>
    </div>
  </div>
  <div class="card-body p-0">
    <?php foreach ($cats as $c): $list = $byCat[(int) $c['id']] ?? []; ?>
    <div class="px-4 py-3 border-bottom bg-light d-flex justify-content-between align-items-center">
      <div>
        <?php if (trim((string) ($c['label'] ?? '')) !== ''): ?>
        <div class="text-uppercase text-muted small fw-semibold" style="letter-spacing:.06em"><?= ep_h((string) $c['label']) ?></div>
        <?php endif; ?>
        <strong><?= ep_h((string) $c['title']) ?></strong>
        <span class="text-muted small ms-2"><?= count($list) ?> block<?= count($list) === 1 ? '' : 's' ?></span>
        <?php if (!(int) $c['is_active']): ?><span class="badge bg-secondary ms-2">Hidden</span><?php endif; ?>
      </div>
      <a href="features-page.php?cat=<?= (int) $c['id'] ?>" class="btn btn-sm btn-outline-secondary">Edit section</a>
    </div>
    <?php if (!$list): ?>
    <div class="px-4 py-3 text-muted small">No blocks in this section yet — a section with nothing published in it does not appear on the page.</div>
    <?php else: ?>
    <div class="table-responsive">
      <table class="table align-middle mb-0">
        <tbody>
        <?php foreach ($list as $f): ?>
          <tr>
            <td style="width:74px">
              <?php if (!empty($f['hero_image'])): ?>
              <img src="<?= ep_h(ep_url((string) $f['hero_image'])) ?>" alt=""
                   style="width:58px;height:38px;object-fit:cover;border-radius:5px;border:1px solid #e5e7eb">
              <?php else: ?>
              <span class="d-inline-flex align-items-center justify-content-center text-muted"
                    style="width:58px;height:38px;border-radius:5px;border:1px dashed #cbd5e1;font-size:10px">
                <?= ep_h((string) ($f['visual_style'] ?? 'blue')) ?>
              </span>
              <?php endif; ?>
            </td>
            <td>
              <div class="fw-semibold"><?= ep_h((string) $f['title']) ?></div>
              <div class="text-muted small text-truncate" style="max-width:52ch"><?= ep_h(mb_substr(strip_tags((string) $f['description']), 0, 130)) ?></div>
            </td>
            <td class="text-muted small" style="width:110px"><?= ep_h((string) ($f['layout_align'] ?? 'left')) ?></td>
            <td style="width:110px">
              <?php if (($f['status'] ?? '') !== 'published' || !(int) ($f['show_on_features_page'] ?? 1)): ?>
              <span class="badge bg-warning text-dark">Hidden</span>
              <?php else: ?>
              <span class="badge bg-success-subtle text-success">Live</span>
              <?php endif; ?>
            </td>
            <td class="text-end" style="width:170px">
              <a href="features-page.php?edit=<?= (int) $f['id'] ?>" class="btn btn-sm btn-outline-primary">Edit</a>
              <form method="post" class="d-inline" onsubmit="return confirm('Delete this block? This cannot be undone.');">
                <input type="hidden" name="_csrf" value="<?= ep_h(cms_csrf()) ?>">
                <input type="hidden" name="action" value="delete_feature">
                <input type="hidden" name="id" value="<?= (int) $f['id'] ?>">
                <button class="btn btn-sm btn-outline-danger" type="submit">Delete</button>
              </form>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php endif; ?>
    <?php endforeach; ?>
  </div>
</div>

<?php cms_page_end(); ?>
