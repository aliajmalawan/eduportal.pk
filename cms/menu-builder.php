<?php
/**
 * Admin — Menu Builder.
 *
 * Named menus (the Header Menu plus footer link columns) made of nestable items.
 * Drag to reorder, indent an item to make it a dropdown entry, switch items on
 * or off, add and delete. includes/menu.php is what the public pages read.
 *
 *  - "Header Menu" (slug main) drives the navbar and cannot be deleted.
 *  - Any menu whose name starts with "Footer" becomes a footer column.
 */
require_once __DIR__ . '/includes/layout.php';
require_once dirname(__DIR__) . '/includes/menu.php';
global $m;

ep_menu_ensure_schema();

/** Direct children ids of an item, recursively (for cascade delete). */
function cms_menu_descendants(int $id): array
{
    global $m;
    $out = [];
    $m->where('parent_id', $id);
    foreach ($m->get('ep_menu_items', null, 'id') ?: [] as $row) {
        $out[] = (int) $row['id'];
        $out = array_merge($out, cms_menu_descendants((int) $row['id']));
    }
    return $out;
}

/** Depth-first flatten of one menu with a 'depth' on every row. */
function cms_menu_flatten(int $menuId): array
{
    global $m;
    $m->where('menu_id', $menuId);
    $m->orderBy('sort_order', 'ASC');
    $m->orderBy('id', 'ASC');
    $byParent = [];
    foreach ($m->get('ep_menu_items') ?: [] as $row) {
        $byParent[(int) ($row['parent_id'] ?? 0)][] = $row;
    }
    $walk = static function (int $parent, int $depth) use (&$walk, $byParent): array {
        $out = [];
        foreach ($byParent[$parent] ?? [] as $row) {
            $row['depth'] = $depth;
            $out[] = $row;
            $out = array_merge($out, $walk((int) $row['id'], $depth + 1));
        }
        return $out;
    };
    return $walk(0, 0);
}

/**
 * Persists a drag-and-drop arrangement. Depth can only grow one step at a time
 * so the parent chain is valid whatever the browser submitted, and only ids
 * that belong to this menu are touched.
 */
function cms_menu_save_structure(int $menuId, array $ids, array $depths): void
{
    global $m;
    $m->where('menu_id', $menuId);
    $owned = [];
    foreach ($m->get('ep_menu_items', null, 'id') ?: [] as $r) {
        $owned[(int) $r['id']] = true;
    }
    $pairs = [];
    foreach (array_values($ids) as $i => $id) {
        if (isset($owned[(int) $id])) {
            $pairs[] = [(int) $id, (int) ($depths[$i] ?? 0)];
        }
    }
    $stack = [];
    $prev = 0;
    foreach ($pairs as $i => [$id, $req]) {
        $depth = $i === 0 ? 0 : max(0, min($req, $prev + 1));
        $parent = $depth > 0 ? ($stack[$depth - 1] ?? null) : null;
        $m->where('id', $id);
        $m->update('ep_menu_items', ['sort_order' => $i + 1, 'parent_id' => $parent]);
        $stack[$depth] = $id;
        $prev = $depth;
    }
}

/** Turns the single "Link to" select into [link_type, url], or null with a flash. */
function cms_menu_resolve_target(): ?array
{
    $choice = (string) ($_POST['link_target'] ?? '');
    if ($choice === 'none') {
        return ['none', ''];
    }
    if ($choice === 'custom') {
        $url = trim((string) ($_POST['custom_url'] ?? ''));
        $ok = $url !== '' && (preg_match('#^(https?://|mailto:|tel:|/|\#)#i', $url) || !preg_match('#^[a-z][a-z0-9+.\-]*:#i', $url));
        if (!$ok) {
            cms_flash('error', 'Enter a full URL (https://…), a page path like pricing.php, mailto:, tel: or #anchor.');
            return null;
        }
        return ['custom', mb_substr($url, 0, 500)];
    }
    if (str_starts_with($choice, 'route:')) {
        $path = substr($choice, 6);
        if (isset(ep_menu_routes()[$path]) || isset(ep_menu_feature_routes()[$path])) {
            return ['route', $path];
        }
    }
    cms_flash('error', 'Choose where this menu item should link to.');
    return null;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    cms_require_permission('menu.manage');
    if (!cms_verify_csrf($_POST['_csrf'] ?? null)) {
        cms_flash('error', 'Invalid request token.');
        header('Location: menu-builder.php');
        exit;
    }

    $action = (string) ($_POST['action'] ?? '');
    $menuId = (int) ($_POST['menu_id'] ?? 0);
    $back = 'menu-builder.php' . ($menuId ? '?menu=' . $menuId : '');

    // --- menus
    if ($action === 'create_menu') {
        $name = mb_substr(trim((string) ($_POST['name'] ?? '')), 0, 80);
        if (mb_strlen($name) < 2) {
            cms_flash('error', 'Give the menu a name of at least 2 characters.');
            header('Location: menu-builder.php');
            exit;
        }
        $base = cms_slugify($name) ?: 'menu';
        $slug = $base;
        for ($n = 2; ; $n++) {
            $m->where('slug', $slug);
            if (!$m->getOne('ep_menus')) {
                break;
            }
            $slug = $base . '-' . $n;
        }
        $newId = (int) $m->insert('ep_menus', ['name' => $name, 'slug' => $slug]);
        cms_flash('success', 'Menu "' . $name . '" created. Add items to it on the right.'
            . (str_starts_with($slug, 'footer') ? ' It will show as a column in the website footer.' : ''));
        header('Location: menu-builder.php?menu=' . $newId);
        exit;
    }

    if ($action === 'rename_menu') {
        $name = mb_substr(trim((string) ($_POST['name'] ?? '')), 0, 80);
        if (mb_strlen($name) >= 2) {
            $m->where('id', $menuId);
            $m->update('ep_menus', ['name' => $name]);
            cms_flash('success', 'Menu renamed.');
        } else {
            cms_flash('error', 'The menu name must be at least 2 characters.');
        }
        header('Location: ' . $back);
        exit;
    }

    if ($action === 'delete_menu') {
        $m->where('id', $menuId);
        $menu = $m->getOne('ep_menus');
        if ($menu && $menu['slug'] === 'main') {
            cms_flash('error', 'The Header Menu cannot be deleted — the site navigation depends on it.');
        } elseif ($menu) {
            $m->where('menu_id', $menuId);
            $m->delete('ep_menu_items');
            $m->where('id', $menuId);
            $m->delete('ep_menus');
            cms_flash('success', 'Menu "' . $menu['name'] . '" deleted.');
            $back = 'menu-builder.php';
        }
        header('Location: ' . $back);
        exit;
    }

    // --- structure (drag-and-drop order + nesting)
    if ($action === 'structure') {
        $ids = array_map('intval', (array) ($_POST['order'] ?? []));
        $depths = array_map('intval', (array) ($_POST['depth'] ?? []));
        if (!$ids || count($ids) !== count($depths)) {
            cms_flash('error', 'The menu structure could not be read. Please try again.');
        } else {
            cms_menu_save_structure($menuId, $ids, $depths);
            cms_flash('success', 'Menu structure saved.');
        }
        header('Location: ' . $back);
        exit;
    }

    // --- items
    $itemId = (int) ($_POST['id'] ?? 0);

    if ($action === 'delete_item' || $action === 'toggle_item') {
        $m->where('id', $itemId);
        $item = $m->getOne('ep_menu_items');
        if ($item) {
            $back = 'menu-builder.php?menu=' . (int) $item['menu_id'];
            if ($action === 'delete_item') {
                $gone = cms_menu_descendants($itemId);
                foreach (array_merge([$itemId], $gone) as $rid) {
                    $m->where('id', $rid);
                    $m->delete('ep_menu_items');
                }
                cms_flash('success', '"' . $item['label'] . '" removed' . ($gone ? ' along with ' . count($gone) . ' sub-item(s).' : '.'));
            } else {
                $on = (int) $item['is_active'] === 1;
                $m->where('id', $itemId);
                $m->update('ep_menu_items', ['is_active' => $on ? 0 : 1]);
                cms_flash('success', '"' . $item['label'] . '" ' . ($on ? 'disabled — hidden from the site.' : 'enabled — now shown on the site.'));
            }
        }
        header('Location: ' . $back);
        exit;
    }

    if ($action === 'save_item') {
        $label = mb_substr(trim((string) ($_POST['label'] ?? '')), 0, 80);
        $editBack = $back . ($itemId ? '&edit=' . $itemId : '');
        if (mb_strlen($label) < 2) {
            cms_flash('error', 'A menu label of at least 2 characters is required.');
            header('Location: ' . $editBack);
            exit;
        }
        $target = cms_menu_resolve_target();
        if ($target === null) {
            header('Location: ' . $editBack);
            exit;
        }
        $data = [
            'label'        => $label,
            'link_type'    => $target[0],
            'url'          => $target[1],
            'open_new_tab' => isset($_POST['new_tab']) ? 1 : 0,
            'is_active'    => isset($_POST['is_active']) ? 1 : 0,
        ];
        $m->where('id', $itemId);
        $existing = $itemId ? $m->getOne('ep_menu_items') : null;
        if ($existing && (int) $existing['menu_id'] === $menuId) {
            $m->where('id', $itemId);
            $m->update('ep_menu_items', $data);
            cms_flash('success', 'Menu item updated.');
        } else {
            $m->where('menu_id', $menuId);
            $data['menu_id'] = $menuId;
            $data['parent_id'] = null;
            $data['sort_order'] = (int) $m->getValue('ep_menu_items', 'max(sort_order)') + 1;
            $m->insert('ep_menu_items', $data);
            cms_flash('success', 'Added to the end of the menu — drag it into place, then Save Structure.');
        }
        header('Location: ' . $back);
        exit;
    }

    header('Location: ' . $back);
    exit;
}

// ---------------------------------------------------------------- view data
$m->orderBy('id', 'ASC');
$menus = $m->get('ep_menus') ?: [];
$counts = [];
foreach ($m->rawQuery('SELECT menu_id, COUNT(*) c FROM ep_menu_items GROUP BY menu_id') ?: [] as $r) {
    $counts[(int) $r['menu_id']] = (int) $r['c'];
}

$activeId = (int) ($_GET['menu'] ?? ($menus[0]['id'] ?? 0));
$active = null;
foreach ($menus as $mu) {
    if ((int) $mu['id'] === $activeId) {
        $active = $mu;
    }
}
if (!$active && $menus) {
    $active = $menus[0];
    $activeId = (int) $active['id'];
}

$editing = null;
if (isset($_GET['edit']) && $active) {
    $m->where('id', (int) $_GET['edit']);
    $cand = $m->getOne('ep_menu_items');
    if ($cand && (int) $cand['menu_id'] === $activeId) {
        $editing = $cand;
    }
}
$rows = $active ? cms_menu_flatten($activeId) : [];
$isMain = $active && $active['slug'] === 'main';

$currentTarget = 'route:index.php#hero';
if ($editing) {
    $currentTarget = $editing['link_type'] === 'none' ? 'none'
        : ($editing['link_type'] === 'custom' ? 'custom' : 'route:' . $editing['url']);
}
$isCustom = $currentTarget === 'custom';

cms_page_start('Menu Builder', 'menu.manage', 'menu.manage', false, 'Header menu and footer link columns shown on every public page');
?>

<div class="card ep-card shadow-sm border-0 mb-4">
  <div class="card-body p-4">
    <div class="d-flex align-items-start justify-content-between gap-3 flex-wrap mb-3">
      <div>
        <h5 class="mb-1 fw-semibold">Menus</h5>
        <p class="text-muted small mb-0">Pick a menu to edit, or create another one.</p>
      </div>
      <form method="post" class="d-flex gap-2">
        <input type="hidden" name="_csrf" value="<?= ep_h(cms_csrf()) ?>">
        <input type="hidden" name="action" value="create_menu">
        <input type="text" name="name" class="form-control form-control-sm" style="width:200px" required
               placeholder="New menu name…" aria-label="New menu name">
        <button type="submit" class="btn btn-sm btn-primary text-nowrap"><i class="bi bi-plus-lg me-1"></i>Create</button>
      </form>
    </div>
    <div class="d-flex gap-2 flex-wrap">
      <?php foreach ($menus as $mu): $on = (int) $mu['id'] === $activeId; ?>
      <a href="menu-builder.php?menu=<?= (int) $mu['id'] ?>"
         class="btn btn-sm rounded-pill <?= $on ? 'btn-primary' : 'btn-outline-secondary' ?>">
        <?= ep_h($mu['name']) ?> <span class="ms-1 opacity-75"><?= $counts[(int) $mu['id']] ?? 0 ?></span>
      </a>
      <?php endforeach; ?>
    </div>
    <p class="text-muted small mt-3 mb-0">
      <strong>Header Menu</strong> is the navigation bar at the top of every page (desktop and mobile) and cannot be deleted.
      Menus named <strong>Footer — …</strong> appear as link columns in the website footer, titled with the name after the dash.
    </p>
  </div>
</div>

<?php if ($active): ?>
<div class="row g-4 align-items-start">

  <!-- ============ Structure ============ -->
  <div class="col-lg-7">
    <div class="card ep-card shadow-sm border-0">
      <div class="card-header bg-white border-bottom py-3 px-4 d-flex align-items-start justify-content-between gap-3 flex-wrap">
        <div class="min-w-0">
          <h5 class="mb-0 fw-semibold">Structure</h5>
          <small class="text-muted"><?= ep_h($active['description'] ?: $active['name']) ?></small>
        </div>
        <div class="d-flex gap-2">
          <form method="post" class="d-flex gap-1">
            <input type="hidden" name="_csrf" value="<?= ep_h(cms_csrf()) ?>">
            <input type="hidden" name="action" value="rename_menu">
            <input type="hidden" name="menu_id" value="<?= $activeId ?>">
            <input type="text" name="name" value="<?= ep_h($active['name']) ?>" class="form-control form-control-sm" style="width:150px" aria-label="Rename this menu">
            <button type="submit" class="btn btn-sm btn-outline-secondary">Rename</button>
          </form>
          <?php if (!$isMain): ?>
          <form method="post" onsubmit="return confirm('Delete the menu “<?= ep_h(addslashes($active['name'])) ?>” and all of its items?');">
            <input type="hidden" name="_csrf" value="<?= ep_h(cms_csrf()) ?>">
            <input type="hidden" name="action" value="delete_menu">
            <input type="hidden" name="menu_id" value="<?= $activeId ?>">
            <button type="submit" class="btn btn-sm btn-outline-danger">Delete Menu</button>
          </form>
          <?php endif; ?>
        </div>
      </div>
      <div class="card-body p-4">
        <?php if (!$rows): ?>
        <div class="text-center text-muted py-5 border rounded" style="border-style:dashed!important">
          <div class="fw-semibold">This menu is empty</div>
          <div class="small">Add the first item using the form on the right.</div>
        </div>
        <?php else: ?>
        <p class="text-muted small mb-3">
          Drag <strong>⠿</strong> to reorder · <strong>⇥</strong> makes an item a sub-item (dropdown) of the one above ·
          <strong>⇤</strong> moves it back out · the eye switches it on/off on the site · then press <strong>Save Structure</strong>.
        </p>
        <form method="post" id="structure-form">
          <input type="hidden" name="_csrf" value="<?= ep_h(cms_csrf()) ?>">
          <input type="hidden" name="action" value="structure">
          <input type="hidden" name="menu_id" value="<?= $activeId ?>">
          <div id="menu-tree" class="d-grid gap-2">
            <?php foreach ($rows as $row): $off = (int) $row['is_active'] !== 1; ?>
            <div class="menu-row d-flex align-items-center gap-2 border rounded bg-white px-3 py-2<?= $off ? ' opacity-50' : '' ?>"
                 draggable="true" data-depth="<?= (int) $row['depth'] ?>" style="margin-left:<?= (int) $row['depth'] * 26 ?>px">
              <span class="drag-grip text-muted user-select-none" style="cursor:grab" title="Drag to reorder" aria-hidden="true">⠿</span>
              <span class="flex-grow-1 min-w-0">
                <span class="fw-semibold small"><?= ep_h($row['label']) ?></span>
                <span class="d-block text-muted text-truncate" style="font-size:.75rem">
                  <?= $row['link_type'] === 'none' ? 'no link (dropdown heading)' : ep_h($row['url']) ?><?= (int) $row['open_new_tab'] === 1 ? ' ↗' : '' ?><?= $off ? ' · hidden' : '' ?>
                </span>
              </span>
              <button type="button" class="btn btn-sm btn-light menu-outdent" title="Move out a level" aria-label="Move out one level">⇤</button>
              <button type="button" class="btn btn-sm btn-light menu-indent" title="Make sub-item" aria-label="Make sub-item">⇥</button>
              <button type="button" class="btn btn-sm <?= $off ? 'btn-outline-secondary' : 'btn-success' ?> row-toggle"
                      data-id="<?= (int) $row['id'] ?>" title="<?= $off ? 'Hidden — click to show' : 'Shown — click to hide' ?>"
                      aria-label="<?= $off ? 'Enable' : 'Disable' ?> <?= ep_h($row['label']) ?>"><i class="bi bi-eye<?= $off ? '-slash' : '' ?>"></i></button>
              <a href="menu-builder.php?menu=<?= $activeId ?>&amp;edit=<?= (int) $row['id'] ?>" class="btn btn-sm btn-outline-secondary" title="Edit"><i class="bi bi-pencil"></i></a>
              <button type="button" class="btn btn-sm btn-outline-danger row-delete" data-id="<?= (int) $row['id'] ?>"
                      data-label="<?= ep_h($row['label']) ?>" title="Delete" aria-label="Delete <?= ep_h($row['label']) ?>"><i class="bi bi-trash3"></i></button>
              <input type="hidden" name="order[]" value="<?= (int) $row['id'] ?>">
              <input type="hidden" name="depth[]" value="<?= (int) $row['depth'] ?>">
            </div>
            <?php endforeach; ?>
          </div>
          <div class="mt-3 d-flex align-items-center gap-3">
            <button type="submit" class="btn btn-primary"><i class="bi bi-check-lg me-1"></i>Save Structure</button>
            <span id="structure-dirty" class="small fw-medium text-warning" hidden>Unsaved changes</span>
          </div>
        </form>
        <?php endif; ?>
      </div>
    </div>
  </div>

  <!-- ============ Add / Edit item ============ -->
  <div class="col-lg-5">
    <div class="card ep-card shadow-sm border-0">
      <div class="card-header bg-white border-bottom py-3 px-4 d-flex align-items-center justify-content-between">
        <h5 class="mb-0 fw-semibold"><?= $editing ? 'Edit Item' : 'Add Item' ?></h5>
        <?php if ($editing): ?><a href="menu-builder.php?menu=<?= $activeId ?>" class="btn btn-sm btn-outline-secondary">Cancel</a><?php endif; ?>
      </div>
      <div class="card-body p-4">
        <form method="post" class="row g-3">
          <input type="hidden" name="_csrf" value="<?= ep_h(cms_csrf()) ?>">
          <input type="hidden" name="action" value="save_item">
          <input type="hidden" name="menu_id" value="<?= $activeId ?>">
          <input type="hidden" name="id" value="<?= (int) ($editing['id'] ?? 0) ?>">

          <div class="col-12">
            <label for="item-label" class="form-label">Label <span class="text-danger">*</span></label>
            <input id="item-label" name="label" class="form-control" maxlength="80" required placeholder="Pricing"
                   value="<?= ep_h((string) ($editing['label'] ?? '')) ?>">
            <div class="form-text">The text visitors see. Keep it to one or two words.</div>
          </div>

          <div class="col-12">
            <label for="link-target" class="form-label">Link to <span class="text-danger">*</span></label>
            <select id="link-target" name="link_target" class="form-select">
              <optgroup label="Site pages">
                <?php foreach (ep_menu_routes() as $path => $name): ?>
                <option value="route:<?= ep_h($path) ?>"<?= $currentTarget === 'route:' . $path ? ' selected' : '' ?>><?= ep_h($name) ?></option>
                <?php endforeach; ?>
              </optgroup>
              <optgroup label="Module pages">
                <?php foreach (ep_menu_feature_routes() as $path => $name): ?>
                <option value="route:<?= ep_h($path) ?>"<?= $currentTarget === 'route:' . $path ? ' selected' : '' ?>><?= ep_h($name) ?></option>
                <?php endforeach; ?>
              </optgroup>
              <optgroup label="Other">
                <option value="none"<?= $currentTarget === 'none' ? ' selected' : '' ?>>Dropdown heading (no link)</option>
                <option value="custom"<?= $isCustom ? ' selected' : '' ?>>Custom URL…</option>
              </optgroup>
            </select>
            <div class="form-text">Choosing a page fills the label in for you when it is still blank.</div>
          </div>

          <div class="col-12" id="custom-url-group"<?= $isCustom ? '' : ' hidden' ?>>
            <label for="custom-url" class="form-label">Custom URL</label>
            <input id="custom-url" name="custom_url" class="form-control" maxlength="500" placeholder="https://…  or  pricing.php"
                   value="<?= $isCustom ? ep_h((string) $editing['url']) : '' ?>">
            <div class="form-text">A full address, or a page path on this site.</div>
          </div>

          <div class="col-12">
            <div class="form-check form-switch mb-2">
              <input class="form-check-input" type="checkbox" name="is_active" id="miActive" value="1"<?= (!$editing || (int) $editing['is_active'] === 1) ? ' checked' : '' ?>>
              <label class="form-check-label" for="miActive">Visible on the website</label>
            </div>
            <div class="form-check form-switch">
              <input class="form-check-input" type="checkbox" name="new_tab" id="miTab" value="1"<?= !empty($editing['open_new_tab']) ? ' checked' : '' ?>>
              <label class="form-check-label" for="miTab">Open in a new tab ↗</label>
            </div>
          </div>

          <div class="col-12 d-flex gap-2">
            <button type="submit" class="btn btn-primary"><?= $editing ? 'Update Item' : 'Add Item' ?></button>
            <?php if ($editing): ?>
            <button type="button" class="btn btn-outline-danger row-delete" data-id="<?= (int) $editing['id'] ?>"
                    data-label="<?= ep_h($editing['label']) ?>">Delete</button>
            <?php endif; ?>
          </div>
        </form>
      </div>
    </div>
  </div>
</div>

<?php /* Out-of-band action form — never nested inside another form */ ?>
<form id="row-action-form" method="post" class="d-none">
  <input type="hidden" name="_csrf" value="<?= ep_h(cms_csrf()) ?>">
  <input type="hidden" name="action" id="row-action" value="">
  <input type="hidden" name="id" id="row-action-id" value="">
  <input type="hidden" name="menu_id" value="<?= $activeId ?>">
</form>
<?php endif; ?>

<script>
(function () {
  "use strict";
  var actionForm = document.getElementById('row-action-form');
  function rowAction(action, id) {
    document.getElementById('row-action').value = action;
    document.getElementById('row-action-id').value = id;
    actionForm.submit();
  }
  document.querySelectorAll('.row-delete').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var label = btn.getAttribute('data-label') || 'this item';
      if (confirm('Delete “' + label + '” and any sub-items beneath it?')) rowAction('delete_item', btn.getAttribute('data-id'));
    });
  });
  document.querySelectorAll('.row-toggle').forEach(function (btn) {
    btn.addEventListener('click', function () { rowAction('toggle_item', btn.getAttribute('data-id')); });
  });

  var select = document.getElementById('link-target');
  var customGroup = document.getElementById('custom-url-group');
  var label = document.getElementById('item-label');
  if (select && customGroup) {
    select.addEventListener('change', function () {
      customGroup.hidden = select.value !== 'custom';
      if (select.value === 'custom') { document.getElementById('custom-url').focus(); return; }
      if (label && label.value.trim() === '' && select.value !== 'none') {
        label.value = select.options[select.selectedIndex].text.replace(/ \(all modules\)$/, '');
      }
    });
  }

  var tree = document.getElementById('menu-tree');
  if (!tree) return;
  var INDENT = 26, dragging = null, dirty = document.getElementById('structure-dirty');
  var rows = function () { return Array.prototype.slice.call(tree.querySelectorAll('.menu-row')); };
  var depthOf = function (r) { return parseInt(r.getAttribute('data-depth') || '0', 10); };
  var setDepth = function (r, d) {
    r.setAttribute('data-depth', String(d));
    r.style.marginLeft = (d * INDENT) + 'px';
    r.querySelector('input[name="depth[]"]').value = String(d);
  };
  var clamp = function () {
    var prev = -1;
    rows().forEach(function (r) {
      var d = Math.max(0, Math.min(depthOf(r), prev + 1));
      setDepth(r, d); prev = d;
    });
  };
  var markDirty = function () { if (dirty) dirty.hidden = false; };

  rows().forEach(function (row) {
    row.addEventListener('dragstart', function () {
      dragging = row;
      setTimeout(function () { row.style.opacity = '.4'; row.style.outline = '2px solid #f28c28'; }, 0);
    });
    row.addEventListener('dragend', function () {
      row.style.opacity = ''; row.style.outline = '';
      dragging = null; clamp(); markDirty();
    });
    row.querySelector('.menu-indent').addEventListener('click', function () { setDepth(row, depthOf(row) + 1); clamp(); markDirty(); });
    row.querySelector('.menu-outdent').addEventListener('click', function () { setDepth(row, Math.max(0, depthOf(row) - 1)); clamp(); markDirty(); });
  });
  tree.addEventListener('dragover', function (e) {
    e.preventDefault();
    if (!dragging) return;
    var before = null;
    rows().forEach(function (r) {
      if (r === dragging || before !== null) return;
      var box = r.getBoundingClientRect();
      if (e.clientY < box.top + box.height / 2) before = r;
    });
    if (before) tree.insertBefore(dragging, before); else tree.appendChild(dragging);
  });
  var form = document.getElementById('structure-form');
  if (form) form.addEventListener('submit', clamp);
})();
</script>

<?php cms_page_end(); ?>
