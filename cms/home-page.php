<?php
/**
 * Admin — the Home Page, as one screen.
 *
 * Every section of index.php that has a database table behind it lives
 * here: the product showcase tabs, the module ecosystem ring, the
 * Why-Choose / Mobile-Perks icon cards (all three from Phase 1), the AI
 * cards, multi-campus panel and analytics KPI strip from Phase 2, the
 * Parents/Teachers/Students/Executives app-screenshot sliders from Phase 3,
 * and the hero's "live" stat/chart/toasts illustration from Phase 4.
 * One file, one URL, rather than Phase 1's three separate admin pages --
 * see scripts/add-home-sections*.sql for the tables this reads and writes,
 * and includes/cms.php's ep_get_home_*() functions for how index.php reads
 * them back (with a hardcoded fallback if a table is ever empty).
 *
 * Each section keeps its own action name in one shared POST handler,
 * and its own inline edit-panel toggled by ?section=X&edit=N (or &add=1)
 * -- the same pattern Phase 1's three pages used, just all on one page
 * now. Reached from the sidebar via Pages -> Home Page (cms/pages.php).
 */
require_once __DIR__ . '/includes/layout.php';
global $m;

const HP_PERM = 'home_sections.manage';
const HP_CARD_SECTIONS = [
    'why_choose' => 'Why Choose Us',
    'mobile_perks' => 'Mobile Apps — Perks',
];
const HP_MC_WARNING = 'Both multi-campus columns are positioned assuming exactly 5 rows each. Adding or removing a row here still saves correctly, but may need a matching layout follow-up to look right on the homepage.';
const HP_RING_WARNING = 'Radius and rotation were hand-tuned to a specific chip size so chips on this ring (and the ring next to it) do not overlap. Changing them, or adding more nodes than this ring had before, is not re-checked automatically — preview the homepage after saving.';
const HP_KPI_WARNING = 'The four KPI icon backgrounds are coloured by position (1st–4th) in the homepage CSS. A 5th card will show with an unstyled icon background until a matching colour rule is added.';

/**
 * Upserts one ep_site_settings row -- the hero's stat/chart fields are
 * each a single scalar value rather than a list, so they live in the
 * existing settings table (group 'home_page', same as the hero heading)
 * instead of a one-row table of their own.
 */
function cms_hp_save_setting(string $key, string $value): void
{
    global $m;
    $m->where('setting_key', $key);
    $existing = $m->getOne('ep_site_settings');
    if ($existing) {
        $m->where('setting_key', $key);
        $m->update('ep_site_settings', ['setting_value' => $value]);
    } else {
        $m->insert('ep_site_settings', ['setting_key' => $key, 'setting_value' => $value, 'setting_group' => 'home_page']);
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    cms_require_permission(HP_PERM);
    if (!cms_verify_csrf($_POST['_csrf'] ?? null)) {
        cms_flash('error', 'Invalid request token.');
        header('Location: home-page.php');
        exit;
    }

    $action = (string) ($_POST['action'] ?? '');

    // ========================================================= hero ====
    if ($action === 'hero_save') {
        $bars = [];
        foreach ((array) ($_POST['bars'] ?? []) as $b) {
            $bars[] = max(0, min(100, (int) $b));
        }
        while (count($bars) < 6) {
            $bars[] = 75;
        }
        $bars = array_slice($bars, 0, 6);

        cms_hp_save_setting('home_hero_live_stat_label', mb_substr(trim((string) ($_POST['stat_label'] ?? '')), 0, 80));
        // Not trim()'d -- "Rs " carries a meaningful trailing space that
        // separates the currency mark from the number.
        cms_hp_save_setting('home_hero_live_stat_prefix', mb_substr((string) ($_POST['stat_prefix'] ?? ''), 0, 20));
        cms_hp_save_setting('home_hero_live_stat_value', (string) max(0, (int) ($_POST['stat_value'] ?? 0)));
        cms_hp_save_setting('home_hero_live_stat_trend_icon', mb_substr(trim((string) ($_POST['stat_trend_icon'] ?? 'trending-up')), 0, 60) ?: 'trending-up');
        cms_hp_save_setting('home_hero_live_stat_trend_text', mb_substr(trim((string) ($_POST['stat_trend_text'] ?? '')), 0, 80));
        cms_hp_save_setting('home_hero_live_chart_label', mb_substr(trim((string) ($_POST['chart_label'] ?? '')), 0, 80));
        cms_hp_save_setting('home_hero_live_chart_bars', implode(',', $bars));
        cms_hp_save_setting('home_hero_live_chart_foot_value', mb_substr(trim((string) ($_POST['chart_foot_value'] ?? '')), 0, 40));
        cms_hp_save_setting('home_hero_live_chart_foot_text', mb_substr(trim((string) ($_POST['chart_foot_text'] ?? '')), 0, 60));

        cms_flash('success', 'Hero illustration saved.');
        header('Location: home-page.php#section-hero');
        exit;
    }
    if ($action === 'hero_toast_save') {
        $id = (int) ($_POST['id'] ?? 0);
        $title = trim((string) ($_POST['title'] ?? ''));
        if ($title === '') {
            cms_flash('error', 'A toast needs a title.');
            header('Location: home-page.php#section-hero');
            exit;
        }
        $variant = (string) ($_POST['variant'] ?? 'default');
        $data = [
            'icon' => mb_substr(trim((string) ($_POST['icon'] ?? 'bell')), 0, 60) ?: 'bell',
            'variant' => $variant === 'ok' ? 'ok' : 'default',
            'title' => mb_substr($title, 0, 120),
            'subtitle' => mb_substr(trim((string) ($_POST['subtitle'] ?? '')), 0, 200),
            'sort_order' => (int) ($_POST['sort_order'] ?? 0),
            'is_active' => isset($_POST['is_active']) ? 1 : 0,
        ];
        if ($id > 0) {
            $m->where('id', $id);
            $ok = $m->update('ep_home_hero_toasts', $data);
        } else {
            $ok = $m->insert('ep_home_hero_toasts', $data);
        }
        cms_flash($ok ? 'success' : 'error', $ok ? 'Toast saved.' : 'No changes saved.');
        header('Location: home-page.php#section-hero');
        exit;
    }
    if ($action === 'hero_toast_delete') {
        $m->where('id', (int) ($_POST['id'] ?? 0));
        $ok = $m->delete('ep_home_hero_toasts');
        cms_flash($ok ? 'success' : 'error', $ok ? 'Toast deleted.' : 'Delete failed.');
        header('Location: home-page.php#section-hero');
        exit;
    }

    // ================================================== showcase tabs ====
    if ($action === 'showcase_save_tab') {
        $id = (int) ($_POST['id'] ?? 0);
        $label = trim((string) ($_POST['label'] ?? ''));
        $tabKey = trim((string) ($_POST['tab_key'] ?? ''));
        if ($label === '' || $tabKey === '') {
            cms_flash('error', 'A tab needs a key and a label.');
            header('Location: home-page.php#section-showcase');
            exit;
        }
        $existing = [];
        if ($id > 0) {
            $m->where('id', $id);
            $existing = $m->getOne('ep_home_showcase_tabs') ?: [];
        }
        [$path, $w, $h] = cms_upload_showcase_image(
            $_FILES['image_file'] ?? null,
            (string) ($existing['image_path'] ?? ''),
            $tabKey
        );
        $data = [
            'tab_key' => mb_substr($tabKey, 0, 60),
            'icon' => mb_substr(trim((string) ($_POST['icon'] ?? 'layout-dashboard')), 0, 60) ?: 'layout-dashboard',
            'label' => mb_substr($label, 0, 80),
            'image_path' => $path,
            'image_alt' => mb_substr(trim((string) ($_POST['image_alt'] ?? '')), 0, 400),
            'title' => mb_substr(trim((string) ($_POST['title'] ?? '')), 0, 160),
            'body_text' => trim((string) ($_POST['body_text'] ?? '')),
            'sort_order' => (int) ($_POST['sort_order'] ?? 0),
            'is_active' => isset($_POST['is_active']) ? 1 : 0,
        ];
        if ($w > 0) {
            $data['image_w'] = $w;
            $data['image_h'] = $h;
        }

        $db = $m->mysqli();
        $db->begin_transaction();
        if ($id > 0) {
            $m->where('id', $id);
            $ok = $m->update('ep_home_showcase_tabs', $data);
        } else {
            $ok = $m->insert('ep_home_showcase_tabs', $data);
            $id = (int) $m->getInsertId();
        }
        if ($ok && $id > 0) {
            $m->where('tab_id', $id);
            $m->delete('ep_home_showcase_steps');
            foreach ((array) ($_POST['steps'] ?? []) as $i => $step) {
                $toastTitle = trim((string) ($step['toast_title'] ?? ''));
                if ($toastTitle === '') {
                    continue;
                }
                $m->insert('ep_home_showcase_steps', [
                    'tab_id' => $id,
                    'step_order' => (int) $i,
                    'zoom' => (float) ($step['zoom'] ?? 1),
                    'spot_x' => (float) ($step['spot_x'] ?? 0),
                    'spot_y' => (float) ($step['spot_y'] ?? 0),
                    'spot_w' => (float) ($step['spot_w'] ?? 0),
                    'spot_h' => (float) ($step['spot_h'] ?? 0),
                    'toast_icon' => mb_substr(trim((string) ($step['toast_icon'] ?? '')), 0, 60),
                    'toast_title' => mb_substr($toastTitle, 0, 160),
                    'toast_subtitle' => mb_substr(trim((string) ($step['toast_subtitle'] ?? '')), 0, 255),
                ]);
            }
        }
        if ($ok) {
            $db->commit();
            cms_flash('success', 'Tab saved.');
        } else {
            $db->rollback();
            cms_flash('error', 'No changes saved.');
        }
        header('Location: home-page.php#section-showcase');
        exit;
    }
    if ($action === 'showcase_delete_tab') {
        $m->where('id', (int) ($_POST['id'] ?? 0));
        $ok = $m->delete('ep_home_showcase_tabs');
        cms_flash($ok ? 'success' : 'error', $ok ? 'Tab deleted.' : 'Delete failed.');
        header('Location: home-page.php#section-showcase');
        exit;
    }

    // ================================================== ecosystem ring ====
    if ($action === 'eco_save_ring') {
        $id = (int) ($_POST['id'] ?? 0);
        $m->where('id', $id);
        $ok = $m->update('ep_home_ecosystem_rings', [
            'radius_pct' => (float) ($_POST['radius_pct'] ?? 0),
            'angle_offset_deg' => (float) ($_POST['angle_offset_deg'] ?? 0),
            'sort_order' => (int) ($_POST['sort_order'] ?? 0),
        ]);
        cms_flash($ok ? 'success' : 'error', $ok ? 'Ring saved.' : 'No changes saved.');
        header('Location: home-page.php#section-ecosystem');
        exit;
    }
    if ($action === 'eco_save_node') {
        $id = (int) ($_POST['id'] ?? 0);
        $label = trim((string) ($_POST['label'] ?? ''));
        if ($label === '') {
            cms_flash('error', 'A node needs a label.');
            header('Location: home-page.php#section-ecosystem');
            exit;
        }
        $data = [
            'ring_id' => (int) ($_POST['ring_id'] ?? 0),
            'icon' => mb_substr(trim((string) ($_POST['icon'] ?? 'circle')), 0, 60) ?: 'circle',
            'label' => mb_substr($label, 0, 40),
            'sort_order' => (int) ($_POST['sort_order'] ?? 0),
        ];
        if ($id > 0) {
            $m->where('id', $id);
            $ok = $m->update('ep_home_ecosystem_nodes', $data);
        } else {
            $ok = $m->insert('ep_home_ecosystem_nodes', $data);
        }
        cms_flash($ok ? 'success' : 'error', $ok ? 'Node saved.' : 'No changes saved.');
        header('Location: home-page.php#section-ecosystem');
        exit;
    }
    if ($action === 'eco_delete_node') {
        $m->where('id', (int) ($_POST['id'] ?? 0));
        $ok = $m->delete('ep_home_ecosystem_nodes');
        cms_flash($ok ? 'success' : 'error', $ok ? 'Node deleted.' : 'Delete failed.');
        header('Location: home-page.php#section-ecosystem');
        exit;
    }

    // ============================================= why-choose / perks ====
    if ($action === 'card_save') {
        $id = (int) ($_POST['id'] ?? 0);
        $section = (string) ($_POST['section_key'] ?? '');
        if (!isset(HP_CARD_SECTIONS[$section])) {
            cms_flash('error', 'Unknown section.');
            header('Location: home-page.php#section-cards');
            exit;
        }
        $title = trim((string) ($_POST['title'] ?? ''));
        if ($title === '') {
            cms_flash('error', 'A card needs a title.');
            header('Location: home-page.php#section-cards');
            exit;
        }
        $data = [
            'section_key' => $section,
            'icon' => mb_substr(trim((string) ($_POST['icon'] ?? 'sparkles')), 0, 60) ?: 'sparkles',
            'title' => mb_substr($title, 0, 120),
            'body_text' => mb_substr(trim((string) ($_POST['body_text'] ?? '')), 0, 500),
            'sort_order' => (int) ($_POST['sort_order'] ?? 0),
            'is_active' => isset($_POST['is_active']) ? 1 : 0,
        ];
        if ($id > 0) {
            $m->where('id', $id);
            $ok = $m->update('ep_home_icon_cards', $data);
        } else {
            $ok = $m->insert('ep_home_icon_cards', $data);
        }
        cms_flash($ok ? 'success' : 'error', $ok ? 'Card saved.' : 'No changes saved.');
        header('Location: home-page.php#section-cards');
        exit;
    }
    if ($action === 'card_delete') {
        $m->where('id', (int) ($_POST['id'] ?? 0));
        $ok = $m->delete('ep_home_icon_cards');
        cms_flash($ok ? 'success' : 'error', $ok ? 'Card deleted.' : 'Delete failed.');
        header('Location: home-page.php#section-cards');
        exit;
    }

    // =========================================================== AI ====
    if ($action === 'ai_save') {
        $id = (int) ($_POST['id'] ?? 0);
        $title = trim((string) ($_POST['title'] ?? ''));
        if ($title === '') {
            cms_flash('error', 'A card needs a title.');
            header('Location: home-page.php#section-ai');
            exit;
        }
        $viz = (string) ($_POST['viz_key'] ?? 'chart');
        if (!in_array($viz, ['chart', 'flow', 'dots', 'gauge'], true)) {
            $viz = 'chart';
        }
        $data = [
            'viz_key' => $viz,
            'icon' => mb_substr(trim((string) ($_POST['icon'] ?? 'sparkles')), 0, 60) ?: 'sparkles',
            'title' => mb_substr($title, 0, 120),
            'body_text' => mb_substr(trim((string) ($_POST['body_text'] ?? '')), 0, 500),
            'sort_order' => (int) ($_POST['sort_order'] ?? 0),
            'is_active' => isset($_POST['is_active']) ? 1 : 0,
        ];
        if ($id > 0) {
            $m->where('id', $id);
            $ok = $m->update('ep_home_ai_cards', $data);
        } else {
            $ok = $m->insert('ep_home_ai_cards', $data);
        }
        cms_flash($ok ? 'success' : 'error', $ok ? 'Card saved.' : 'No changes saved.');
        header('Location: home-page.php#section-ai');
        exit;
    }
    if ($action === 'ai_delete') {
        $m->where('id', (int) ($_POST['id'] ?? 0));
        $ok = $m->delete('ep_home_ai_cards');
        cms_flash($ok ? 'success' : 'error', $ok ? 'Card deleted.' : 'Delete failed.');
        header('Location: home-page.php#section-ai');
        exit;
    }

    // ================================================= multi-campus ====
    if ($action === 'mc_save') {
        $id = (int) ($_POST['id'] ?? 0);
        $type = (string) ($_POST['item_type'] ?? '');
        if (!in_array($type, ['campus', 'hub'], true)) {
            cms_flash('error', 'Unknown item type.');
            header('Location: home-page.php#section-multicampus');
            exit;
        }
        $title = trim((string) ($_POST['title'] ?? ''));
        if ($title === '') {
            cms_flash('error', 'An item needs a title.');
            header('Location: home-page.php#section-multicampus');
            exit;
        }
        $data = [
            'item_type' => $type,
            'icon' => $type === 'hub' ? (mb_substr(trim((string) ($_POST['icon'] ?? 'circle')), 0, 60) ?: 'circle') : null,
            'title' => mb_substr($title, 0, 120),
            'body_text' => $type === 'hub' ? mb_substr(trim((string) ($_POST['body_text'] ?? '')), 0, 300) : null,
            'sort_order' => (int) ($_POST['sort_order'] ?? 0),
        ];
        if ($id > 0) {
            $m->where('id', $id);
            $ok = $m->update('ep_home_multicampus_items', $data);
        } else {
            $ok = $m->insert('ep_home_multicampus_items', $data);
        }
        cms_flash($ok ? 'success' : 'error', $ok ? 'Item saved.' : 'No changes saved.');
        header('Location: home-page.php#section-multicampus');
        exit;
    }
    if ($action === 'mc_delete') {
        $m->where('id', (int) ($_POST['id'] ?? 0));
        $ok = $m->delete('ep_home_multicampus_items');
        cms_flash($ok ? 'success' : 'error', $ok ? 'Item deleted.' : 'Delete failed.');
        header('Location: home-page.php#section-multicampus');
        exit;
    }

    // ==================================================== analytics ====
    if ($action === 'kpi_save') {
        $id = (int) ($_POST['id'] ?? 0);
        $label = trim((string) ($_POST['label'] ?? ''));
        if ($label === '') {
            cms_flash('error', 'A KPI needs a label.');
            header('Location: home-page.php#section-analytics');
            exit;
        }
        $dir = (string) ($_POST['direction'] ?? 'up');
        $data = [
            'icon' => mb_substr(trim((string) ($_POST['icon'] ?? 'activity')), 0, 60) ?: 'activity',
            'label' => mb_substr($label, 0, 80),
            'count_to' => (float) ($_POST['count_to'] ?? 0),
            'decimals' => max(0, (int) ($_POST['decimals'] ?? 0)),
            'group_thousands' => isset($_POST['group_thousands']) ? 1 : 0,
            // Not trim()'d -- "Rs. " and similar prefixes carry a meaningful
            // trailing space that separates the currency mark from the
            // number, which trim() would silently strip on every re-save.
            'prefix' => mb_substr((string) ($_POST['prefix'] ?? ''), 0, 20),
            'suffix' => mb_substr((string) ($_POST['suffix'] ?? ''), 0, 20),
            'direction' => $dir === 'down' ? 'down' : 'up',
            'foot_text' => mb_substr(trim((string) ($_POST['foot_text'] ?? '')), 0, 120),
            'sparkline_path' => trim((string) ($_POST['sparkline_path'] ?? '')),
            'sort_order' => (int) ($_POST['sort_order'] ?? 0),
            'is_active' => isset($_POST['is_active']) ? 1 : 0,
        ];
        if ($id > 0) {
            $m->where('id', $id);
            $ok = $m->update('ep_home_analytics_kpis', $data);
        } else {
            $ok = $m->insert('ep_home_analytics_kpis', $data);
        }
        cms_flash($ok ? 'success' : 'error', $ok ? 'KPI saved.' : 'No changes saved.');
        header('Location: home-page.php#section-analytics');
        exit;
    }
    if ($action === 'kpi_delete') {
        $m->where('id', (int) ($_POST['id'] ?? 0));
        $ok = $m->delete('ep_home_analytics_kpis');
        cms_flash($ok ? 'success' : 'error', $ok ? 'KPI deleted.' : 'Delete failed.');
        header('Location: home-page.php#section-analytics');
        exit;
    }

    // ==================================================== app sliders ====
    if ($action === 'appslider_save') {
        $id = (int) ($_POST['id'] ?? 0);
        $label = trim((string) ($_POST['label'] ?? ''));
        $roles = trim((string) ($_POST['roles'] ?? ''));
        if ($label === '' || $roles === '') {
            cms_flash('error', 'A slider needs a label and at least one role.');
            header('Location: home-page.php#section-appsliders');
            exit;
        }
        $m->where('id', $id);
        $ok = $m->update('ep_home_app_sliders', [
            'label' => mb_substr($label, 0, 120),
            'roles' => mb_substr($roles, 0, 100),
            'image_w' => max(1, (int) ($_POST['image_w'] ?? 941)),
            'image_h' => max(1, (int) ($_POST['image_h'] ?? 1672)),
            'is_active' => isset($_POST['is_active']) ? 1 : 0,
        ]);
        cms_flash($ok ? 'success' : 'error', $ok ? 'Slider saved.' : 'No changes saved.');
        header('Location: home-page.php#section-appsliders');
        exit;
    }
    if ($action === 'appslide_save') {
        $id = (int) ($_POST['id'] ?? 0);
        $sliderId = (int) ($_POST['slider_id'] ?? 0);
        $m->where('id', $sliderId);
        $slider = $m->getOne('ep_home_app_sliders');
        if (!$slider) {
            cms_flash('error', 'Unknown slider.');
            header('Location: home-page.php#section-appsliders');
            exit;
        }
        $existing = [];
        if ($id > 0) {
            $m->where('id', $id);
            $existing = $m->getOne('ep_home_app_slides') ?: [];
        }
        [$path] = cms_upload_app_slide_image(
            $_FILES['image_file'] ?? null,
            (string) ($existing['image_path'] ?? ''),
            (string) $slider['slider_key']
        );
        if ($path === '') {
            cms_flash('error', 'A slide needs an image.');
            header('Location: home-page.php#section-appsliders');
            exit;
        }
        // Every slide in this slider shares one box (the slider's own
        // image_w/image_h) -- crop a freshly uploaded screenshot to that
        // exact ratio now, so the homepage never has to crop or letterbox
        // it at render time.
        if ($path !== (string) ($existing['image_path'] ?? '')) {
            cms_crop_to_ratio(dirname(__DIR__) . '/' . $path, (int) $slider['image_w'], (int) $slider['image_h']);
        }
        $data = [
            'slider_id' => $sliderId,
            'image_path' => $path,
            'image_alt' => mb_substr(trim((string) ($_POST['image_alt'] ?? '')), 0, 400),
            'sort_order' => (int) ($_POST['sort_order'] ?? 0),
        ];
        if ($id > 0) {
            $m->where('id', $id);
            $ok = $m->update('ep_home_app_slides', $data);
        } else {
            $ok = $m->insert('ep_home_app_slides', $data);
        }
        cms_flash($ok ? 'success' : 'error', $ok ? 'Slide saved.' : 'No changes saved.');
        header('Location: home-page.php#section-appsliders');
        exit;
    }
    if ($action === 'appslide_delete') {
        $m->where('id', (int) ($_POST['id'] ?? 0));
        $ok = $m->delete('ep_home_app_slides');
        cms_flash($ok ? 'success' : 'error', $ok ? 'Slide deleted.' : 'Delete failed.');
        header('Location: home-page.php#section-appsliders');
        exit;
    }
    if ($action === 'appdefault_save') {
        $m->where('setting_key', 'home_app_default_image');
        $existingRow = $m->getOne('ep_site_settings');
        $existingPath = $existingRow ? (string) $existingRow['setting_value'] : '';
        [$path] = cms_upload_app_slide_image($_FILES['image_file'] ?? null, $existingPath, 'default-app-screen');
        if ($path === '') {
            cms_flash('error', 'Please choose an image to upload.');
            header('Location: home-page.php#section-appsliders');
            exit;
        }
        if ($existingRow) {
            $m->where('setting_key', 'home_app_default_image');
            $ok = $m->update('ep_site_settings', ['setting_value' => $path]);
        } else {
            $ok = $m->insert('ep_site_settings', [
                'setting_key' => 'home_app_default_image',
                'setting_value' => $path,
                'setting_group' => 'home',
            ]);
        }
        cms_flash($ok ? 'success' : 'error', $ok ? 'Default image saved.' : 'No changes saved.');
        header('Location: home-page.php#section-appsliders');
        exit;
    }

    header('Location: home-page.php');
    exit;
}

// ---------------------------------------------------------------- read ----
$section = (string) ($_GET['section'] ?? '');
$editId = isset($_GET['edit']) ? (int) $_GET['edit'] : 0;
$adding = isset($_GET['add']);

$heroStat = [
    'label' => (string) ep_setting('home_hero_live_stat_label', 'Fees collected today'),
    'prefix' => (string) ep_setting('home_hero_live_stat_prefix', 'Rs '),
    'value' => (int) ep_setting('home_hero_live_stat_value', '643250'),
    'trend_icon' => (string) ep_setting('home_hero_live_stat_trend_icon', 'trending-up'),
    'trend_text' => (string) ep_setting('home_hero_live_stat_trend_text', '12.4% vs last week'),
];
$heroChart = [
    'label' => (string) ep_setting('home_hero_live_chart_label', 'Attendance this week'),
    'bars' => array_map('trim', explode(',', (string) ep_setting('home_hero_live_chart_bars', '72,88,64,94,81,97'))),
    'foot_value' => (string) ep_setting('home_hero_live_chart_foot_value', '94.2%'),
    'foot_text' => (string) ep_setting('home_hero_live_chart_foot_text', 'present'),
];
$m->orderBy('sort_order', 'ASC');
$m->orderBy('id', 'ASC');
$heroToasts = $m->get('ep_home_hero_toasts') ?: [];
$heroToastEdit = null;
if ($section === 'hero' && $editId) {
    $m->where('id', $editId);
    $heroToastEdit = $m->getOne('ep_home_hero_toasts');
}
$heroToastAdding = $section === 'hero' && $adding && !$heroToastEdit;

$m->orderBy('sort_order', 'ASC');
$m->orderBy('id', 'ASC');
$showcaseTabs = $m->get('ep_home_showcase_tabs') ?: [];
$showcaseEdit = null;
$showcaseEditSteps = [];
if ($section === 'showcase' && $editId) {
    $m->where('id', $editId);
    $showcaseEdit = $m->getOne('ep_home_showcase_tabs');
    if ($showcaseEdit) {
        $m->where('tab_id', $editId);
        $m->orderBy('step_order', 'ASC');
        $showcaseEditSteps = $m->get('ep_home_showcase_steps') ?: [];
    }
}
$showcaseAdding = $section === 'showcase' && $adding && !$showcaseEdit;
$showcaseStepSlots = $showcaseEditSteps;
$showcaseStepSlots[] = [];
if (!$showcaseEdit) {
    $showcaseStepSlots = [[]];
}

$m->orderBy('sort_order', 'ASC');
$ecoRings = $m->get('ep_home_ecosystem_rings') ?: [];
$m->orderBy('ring_id', 'ASC');
$m->orderBy('sort_order', 'ASC');
$ecoNodes = $m->get('ep_home_ecosystem_nodes') ?: [];
$ecoNodesByRing = [];
foreach ($ecoNodes as $n) {
    $ecoNodesByRing[(int) $n['ring_id']][] = $n;
}
$ecoEditRing = null;
if ($section === 'ecosystem' && isset($_GET['editring'])) {
    $m->where('id', (int) $_GET['editring']);
    $ecoEditRing = $m->getOne('ep_home_ecosystem_rings');
}
$ecoEditNode = null;
if ($section === 'ecosystem' && $editId) {
    $m->where('id', $editId);
    $ecoEditNode = $m->getOne('ep_home_ecosystem_nodes');
}
$ecoAddRingId = ($section === 'ecosystem' && isset($_GET['add'])) ? (int) $_GET['add'] : 0;
$ringLabel = static function (int $i): string {
    $names = [1 => 'Inner ring', 2 => 'Middle ring', 3 => 'Outer ring'];
    return $names[$i] ?? ('Ring ' . $i);
};

$cardTab = (string) ($_GET['tab'] ?? 'why_choose');
if (!isset(HP_CARD_SECTIONS[$cardTab])) {
    $cardTab = 'why_choose';
}
$m->where('section_key', $cardTab);
$m->orderBy('sort_order', 'ASC');
$m->orderBy('id', 'ASC');
$cards = $m->get('ep_home_icon_cards') ?: [];
$cardEdit = null;
if ($section === 'cards' && $editId) {
    $m->where('id', $editId);
    $cardEdit = $m->getOne('ep_home_icon_cards');
}
$cardAdding = $section === 'cards' && $adding && !$cardEdit;

$m->orderBy('sort_order', 'ASC');
$aiCards = $m->get('ep_home_ai_cards') ?: [];
$aiEdit = null;
if ($section === 'ai' && $editId) {
    $m->where('id', $editId);
    $aiEdit = $m->getOne('ep_home_ai_cards');
}
$aiAdding = $section === 'ai' && $adding && !$aiEdit;

$m->orderBy('sort_order', 'ASC');
$m->orderBy('id', 'ASC');
$mcItems = $m->get('ep_home_multicampus_items') ?: [];
$mcByType = ['campus' => [], 'hub' => []];
foreach ($mcItems as $it) {
    $mcByType[(string) $it['item_type']][] = $it;
}
$mcEdit = null;
if ($section === 'multicampus' && $editId) {
    $m->where('id', $editId);
    $mcEdit = $m->getOne('ep_home_multicampus_items');
}
$mcAddType = ($section === 'multicampus' && isset($_GET['add'])) ? (string) $_GET['add'] : '';

$m->orderBy('sort_order', 'ASC');
$kpis = $m->get('ep_home_analytics_kpis') ?: [];
$kpiEdit = null;
if ($section === 'analytics' && $editId) {
    $m->where('id', $editId);
    $kpiEdit = $m->getOne('ep_home_analytics_kpis');
}
$kpiAdding = $section === 'analytics' && $adding && !$kpiEdit;

$kpiShown = static function (array $k): string {
    $n = number_format((float) $k['count_to'], (int) $k['decimals'], '.', (int) $k['group_thousands'] ? ',' : '');
    return $k['prefix'] . $n . $k['suffix'];
};

$m->orderBy('sort_order', 'ASC');
$appSliders = $m->get('ep_home_app_sliders') ?: [];
$m->orderBy('slider_id', 'ASC');
$m->orderBy('sort_order', 'ASC');
$m->orderBy('id', 'ASC');
$appSlidesAll = $m->get('ep_home_app_slides') ?: [];
$appSlidesBySlider = [];
foreach ($appSlidesAll as $s) {
    $appSlidesBySlider[(int) $s['slider_id']][] = $s;
}
$appSliderEdit = null;
if ($section === 'appsliders' && isset($_GET['editslider'])) {
    $m->where('id', (int) $_GET['editslider']);
    $appSliderEdit = $m->getOne('ep_home_app_sliders');
}
$appSlideEdit = null;
if ($section === 'appsliders' && $editId) {
    $m->where('id', $editId);
    $appSlideEdit = $m->getOne('ep_home_app_slides');
}
$appSlideAddSliderId = ($section === 'appsliders' && isset($_GET['add'])) ? (int) $_GET['add'] : 0;
$appDefaultImagePath = trim((string) ep_setting('home_app_default_image', '')) ?: 'assets/home-page-app.png';

cms_page_start('Home Page', 'home-page', HP_PERM, false, 'Every editable section of the public homepage, in one place');
?>

<p class="mb-4">
  <a href="<?= ep_h(ep_url('index.php')) ?>" target="_blank" rel="noopener" class="btn btn-sm btn-outline-secondary"><i class="bi bi-box-arrow-up-right me-1"></i>View homepage</a>
  <a href="pages.php" class="btn btn-sm btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i>All pages</a>
</p>

<?php
// Jump bar -- in the order each section actually appears on the public
// page, so "scroll past what I don't need" matches what an admin would
// expect from looking at index.php itself.
$hpSections = [
    'section-hero' => 'Hero',
    'section-ai' => 'AI Cards',
    'section-showcase' => 'Showcase',
    'section-multicampus' => 'Multi-Campus',
    'section-ecosystem' => 'Ecosystem',
    'section-analytics' => 'Analytics KPIs',
    'section-cards' => 'Why-Choose / Perks',
    'section-appsliders' => 'App Sliders',
];
?>
<nav class="ep-hp-jumpnav mb-4" aria-label="Jump to section">
  <?php foreach ($hpSections as $anchorId => $label): ?>
  <a href="#<?= ep_h($anchorId) ?>"><?= ep_h($label) ?></a>
  <?php endforeach; ?>
</nav>
<style>
.ep-hp-jumpnav { display: flex; flex-wrap: wrap; gap: .5rem; position: sticky; top: 0; z-index: 20; background: #f8f9fb; padding: .75rem 0; }
.ep-hp-jumpnav a { padding: .35rem .9rem; border-radius: 999px; background: #fff; border: 1px solid #e5e7eb; font-size: .8125rem; font-weight: 600; color: #374151; text-decoration: none; white-space: nowrap; }
.ep-hp-jumpnav a:hover { border-color: var(--bs-primary, #0d6efd); color: var(--bs-primary, #0d6efd); }
</style>

<!-- =============================================================== Hero -->
<div class="card ep-card shadow-sm border-0 mb-4" id="section-hero">
  <div class="card-header bg-white border-bottom py-3 px-4">
    <h5 class="mb-0 fw-semibold">Hero "Live" Illustration</h5>
  </div>
  <div class="card-body p-4">
    <p class="text-muted small">The stat card, the attendance chart and the three toast notifications beside the dashboard screenshot at the very top of the homepage. This is a decorative illustration, not a live business figure — see the note on index.php itself.</p>

    <form method="post" class="row g-3 mb-4 pb-4 border-bottom">
      <input type="hidden" name="_csrf" value="<?= ep_h(cms_csrf()) ?>">
      <input type="hidden" name="action" value="hero_save">

      <div class="col-12"><strong>Stat card</strong></div>
      <div class="col-md-4"><label class="form-label">Label</label><input type="text" class="form-control" name="stat_label" maxlength="80" value="<?= ep_h($heroStat['label']) ?>"></div>
      <div class="col-md-2"><label class="form-label">Prefix</label><input type="text" class="form-control" name="stat_prefix" maxlength="20" value="<?= ep_h($heroStat['prefix']) ?>" placeholder="Rs "></div>
      <div class="col-md-3"><label class="form-label">Number</label><input type="number" min="0" class="form-control" name="stat_value" value="<?= (int) $heroStat['value'] ?>"></div>
      <div class="col-md-3"><label class="form-label">Trend icon</label><input type="text" class="form-control" name="stat_trend_icon" maxlength="60" value="<?= ep_h($heroStat['trend_icon']) ?>"></div>
      <div class="col-12"><label class="form-label">Trend text</label><input type="text" class="form-control" name="stat_trend_text" maxlength="80" value="<?= ep_h($heroStat['trend_text']) ?>"></div>

      <div class="col-12 pt-2"><strong>Chart card</strong></div>
      <div class="col-md-6"><label class="form-label">Label</label><input type="text" class="form-control" name="chart_label" maxlength="80" value="<?= ep_h($heroChart['label']) ?>"></div>
      <div class="col-md-3"><label class="form-label">Footer value (bold)</label><input type="text" class="form-control" name="chart_foot_value" maxlength="40" value="<?= ep_h($heroChart['foot_value']) ?>"></div>
      <div class="col-md-3"><label class="form-label">Footer text</label><input type="text" class="form-control" name="chart_foot_text" maxlength="60" value="<?= ep_h($heroChart['foot_text']) ?>"></div>
      <div class="col-12">
        <label class="form-label">Bar heights (%)</label>
        <div class="d-flex gap-2 flex-wrap">
          <?php for ($i = 0; $i < 6; $i++): ?>
          <input type="number" min="0" max="100" class="form-control" style="width:80px" name="bars[]" value="<?= (int) ($heroChart['bars'][$i] ?? 75) ?>">
          <?php endfor; ?>
        </div>
        <small class="text-muted">Only the look on first load / without JavaScript — js/hero-live.js randomises them every few seconds afterward.</small>
      </div>

      <div class="col-12 pt-2"><button class="btn btn-primary px-4" type="submit">Save hero illustration</button></div>
    </form>

    <div class="d-flex justify-content-between align-items-center mb-2">
      <strong>Toast notifications <span class="text-muted small fw-normal">(<?= count($heroToasts) ?>)</span></strong>
      <a href="home-page.php?section=hero&add=1#section-hero" class="btn btn-sm btn-primary">Add toast</a>
    </div>

    <?php if ($heroToastEdit || $heroToastAdding): ?>
    <div class="border rounded p-3 mb-3 bg-light">
      <div class="d-flex justify-content-between align-items-center mb-3">
        <strong><?= $heroToastEdit ? 'Edit toast' : 'Add a toast' ?></strong>
        <a href="home-page.php#section-hero" class="btn btn-sm btn-outline-secondary">Cancel</a>
      </div>
      <form method="post" class="row g-3">
        <input type="hidden" name="_csrf" value="<?= ep_h(cms_csrf()) ?>">
        <input type="hidden" name="action" value="hero_toast_save">
        <input type="hidden" name="id" value="<?= ep_h((string) ($heroToastEdit['id'] ?? 0)) ?>">
        <div class="col-md-3"><label class="form-label">Icon</label><input type="text" class="form-control" name="icon" maxlength="60" value="<?= ep_h((string) ($heroToastEdit['icon'] ?? 'bell')) ?>"></div>
        <div class="col-md-3">
          <label class="form-label">Style</label>
          <select class="form-select" name="variant">
            <option value="default" <?= ($heroToastEdit['variant'] ?? 'default') === 'default' ? 'selected' : '' ?>>Neutral</option>
            <option value="ok" <?= ($heroToastEdit['variant'] ?? '') === 'ok' ? 'selected' : '' ?>>Green (success)</option>
          </select>
        </div>
        <div class="col-md-6"><label class="form-label">Title</label><input type="text" class="form-control" name="title" maxlength="120" required value="<?= ep_h((string) ($heroToastEdit['title'] ?? '')) ?>"></div>
        <div class="col-md-9"><label class="form-label">Subtitle</label><input type="text" class="form-control" name="subtitle" maxlength="200" value="<?= ep_h((string) ($heroToastEdit['subtitle'] ?? '')) ?>"></div>
        <div class="col-md-3"><label class="form-label">Order</label><input type="number" class="form-control" name="sort_order" value="<?= (int) ($heroToastEdit['sort_order'] ?? 0) ?>"></div>
        <div class="col-12 d-flex align-items-end"><div class="form-check"><input class="form-check-input" type="checkbox" name="is_active" id="hp_toast_active" <?= !isset($heroToastEdit['is_active']) || (int) $heroToastEdit['is_active'] === 1 ? 'checked' : '' ?>><label class="form-check-label" for="hp_toast_active">Show this toast</label></div></div>
        <div class="col-12 pt-2"><button class="btn btn-primary px-4" type="submit"><?= $heroToastEdit ? 'Save toast' : 'Add toast' ?></button> <a href="home-page.php#section-hero" class="btn btn-link">Cancel</a></div>
      </form>
    </div>
    <?php endif; ?>

    <?php if (!$heroToasts): ?>
    <div class="text-muted small">No toasts yet.</div>
    <?php else: ?>
    <table class="table align-middle mb-0">
      <thead class="table-light"><tr><th style="width:90px">Icon</th><th style="width:100px">Style</th><th>Title</th><th>Subtitle</th><th style="width:70px">Order</th><th style="width:100px">Status</th><th class="text-end" style="width:150px">Actions</th></tr></thead>
      <tbody>
        <?php foreach ($heroToasts as $t): ?>
        <tr>
          <td><code class="small"><?= ep_h((string) $t['icon']) ?></code></td>
          <td><span class="badge <?= $t['variant'] === 'ok' ? 'bg-success-subtle text-success' : 'bg-light text-dark border' ?>"><?= $t['variant'] === 'ok' ? 'Green' : 'Neutral' ?></span></td>
          <td><?= ep_h((string) $t['title']) ?></td>
          <td class="text-muted small"><?= ep_h((string) $t['subtitle']) ?></td>
          <td><?= (int) $t['sort_order'] ?></td>
          <td><span class="badge <?= (int) $t['is_active'] ? 'bg-success' : 'bg-secondary' ?>"><?= (int) $t['is_active'] ? 'Shown' : 'Hidden' ?></span></td>
          <td class="text-end">
            <a href="home-page.php?section=hero&edit=<?= (int) $t['id'] ?>#section-hero" class="btn btn-sm btn-outline-primary">Edit</a>
            <form method="post" class="d-inline" onsubmit="return confirm('Delete this toast?');">
              <input type="hidden" name="_csrf" value="<?= ep_h(cms_csrf()) ?>">
              <input type="hidden" name="action" value="hero_toast_delete">
              <input type="hidden" name="id" value="<?= (int) $t['id'] ?>">
              <button class="btn btn-sm btn-outline-danger" type="submit">Delete</button>
            </form>
          </td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
    <?php endif; ?>
  </div>
</div>

<!-- ============================================================ Showcase -->
<div class="card ep-card shadow-sm border-0 mb-4" id="section-showcase">
  <div class="card-header bg-white border-bottom py-3 px-4 d-flex justify-content-between align-items-center">
    <h5 class="mb-0 fw-semibold">Product Showcase Tabs <span class="text-muted small fw-normal">(<?= count($showcaseTabs) ?>)</span></h5>
    <a href="home-page.php?section=showcase&add=1#section-showcase" class="btn btn-sm btn-primary">Add tab</a>
  </div>
  <div class="card-body p-4">
    <?php if ($showcaseEdit || $showcaseAdding): ?>
    <div class="border rounded p-3 mb-4 bg-light">
      <div class="d-flex justify-content-between align-items-center mb-3">
        <strong><?= $showcaseEdit ? 'Edit tab' : 'Add a tab' ?></strong>
        <a href="home-page.php#section-showcase" class="btn btn-sm btn-outline-secondary">Cancel</a>
      </div>
      <form method="post" enctype="multipart/form-data" class="row g-3">
        <input type="hidden" name="_csrf" value="<?= ep_h(cms_csrf()) ?>">
        <input type="hidden" name="action" value="showcase_save_tab">
        <input type="hidden" name="id" value="<?= ep_h((string) ($showcaseEdit['id'] ?? 0)) ?>">

        <div class="col-md-3">
          <label class="form-label">Key</label>
          <input type="text" class="form-control" name="tab_key" maxlength="60" required value="<?= ep_h((string) ($showcaseEdit['tab_key'] ?? '')) ?>">
        </div>
        <div class="col-md-3">
          <label class="form-label">Icon</label>
          <input type="text" class="form-control" name="icon" maxlength="60" value="<?= ep_h((string) ($showcaseEdit['icon'] ?? 'layout-dashboard')) ?>">
          <small class="text-muted">A <a href="https://lucide.dev/icons/" target="_blank" rel="noopener">Lucide</a> name.</small>
        </div>
        <div class="col-md-6">
          <label class="form-label">Tab label</label>
          <input type="text" class="form-control" name="label" maxlength="80" required value="<?= ep_h((string) ($showcaseEdit['label'] ?? '')) ?>">
        </div>

        <div class="col-md-6">
          <label class="form-label">Screenshot</label>
          <input type="file" class="form-control" name="image_file" accept=".png,.jpg,.jpeg,.webp">
          <small class="text-muted">PNG, JPG or WebP, up to 6&nbsp;MB.</small>
          <?php if (!empty($showcaseEdit['image_path'])): ?>
          <div class="d-flex align-items-center gap-3 mt-2">
            <img src="<?= ep_h(ep_url((string) $showcaseEdit['image_path'])) ?>" alt="" style="height:52px;width:auto;border-radius:6px;border:1px solid #e5e7eb">
            <div class="small text-muted"><?= (int) ($showcaseEdit['image_w'] ?? 0) ?>&times;<?= (int) ($showcaseEdit['image_h'] ?? 0) ?></div>
          </div>
          <?php endif; ?>
        </div>
        <div class="col-md-6">
          <label class="form-label">Image description (alt text)</label>
          <textarea class="form-control" name="image_alt" rows="2" maxlength="400"><?= ep_h((string) ($showcaseEdit['image_alt'] ?? '')) ?></textarea>
        </div>

        <div class="col-12">
          <label class="form-label">Heading</label>
          <input type="text" class="form-control" name="title" maxlength="160" value="<?= ep_h((string) ($showcaseEdit['title'] ?? '')) ?>">
        </div>
        <div class="col-12">
          <label class="form-label">Body paragraph</label>
          <textarea class="form-control" name="body_text" rows="3"><?= ep_h((string) ($showcaseEdit['body_text'] ?? '')) ?></textarea>
        </div>

        <div class="col-md-3">
          <label class="form-label">Order</label>
          <input type="number" class="form-control" name="sort_order" value="<?= (int) ($showcaseEdit['sort_order'] ?? 0) ?>">
        </div>
        <div class="col-md-9 d-flex align-items-end">
          <div class="form-check">
            <input class="form-check-input" type="checkbox" name="is_active" id="hp_sc_active" <?= !isset($showcaseEdit['is_active']) || (int) $showcaseEdit['is_active'] === 1 ? 'checked' : '' ?>>
            <label class="form-check-label" for="hp_sc_active">Show this tab</label>
          </div>
        </div>

        <div class="col-12"><hr class="my-2"></div>
        <div class="col-12">
          <h6 class="fw-semibold mb-1">Walkthrough steps</h6>
          <p class="text-muted small">Position/size are percentages of the screenshot's own width/height. Leave a step's toast title blank to drop it.</p>
        </div>
        <?php foreach ($showcaseStepSlots as $i => $step): ?>
        <div class="col-12">
          <div class="border rounded p-3 mb-2 bg-white">
            <div class="row g-2">
              <div class="col-md-2"><label class="form-label small">Zoom</label><input type="number" step="0.05" class="form-control form-control-sm" name="steps[<?= $i ?>][zoom]" value="<?= ep_h((string) ($step['zoom'] ?? '1.00')) ?>"></div>
              <div class="col-md-2"><label class="form-label small">Spot X%</label><input type="number" step="0.1" class="form-control form-control-sm" name="steps[<?= $i ?>][spot_x]" value="<?= ep_h((string) ($step['spot_x'] ?? '')) ?>"></div>
              <div class="col-md-2"><label class="form-label small">Spot Y%</label><input type="number" step="0.1" class="form-control form-control-sm" name="steps[<?= $i ?>][spot_y]" value="<?= ep_h((string) ($step['spot_y'] ?? '')) ?>"></div>
              <div class="col-md-2"><label class="form-label small">Spot W%</label><input type="number" step="0.1" class="form-control form-control-sm" name="steps[<?= $i ?>][spot_w]" value="<?= ep_h((string) ($step['spot_w'] ?? '')) ?>"></div>
              <div class="col-md-2"><label class="form-label small">Spot H%</label><input type="number" step="0.1" class="form-control form-control-sm" name="steps[<?= $i ?>][spot_h]" value="<?= ep_h((string) ($step['spot_h'] ?? '')) ?>"></div>
              <div class="col-md-2"><label class="form-label small">Toast icon</label><input type="text" class="form-control form-control-sm" name="steps[<?= $i ?>][toast_icon]" value="<?= ep_h((string) ($step['toast_icon'] ?? '')) ?>"></div>
              <div class="col-md-6"><label class="form-label small">Toast title</label><input type="text" class="form-control form-control-sm" name="steps[<?= $i ?>][toast_title]" value="<?= ep_h((string) ($step['toast_title'] ?? '')) ?>"></div>
              <div class="col-md-6"><label class="form-label small">Toast subtitle</label><input type="text" class="form-control form-control-sm" name="steps[<?= $i ?>][toast_subtitle]" value="<?= ep_h((string) ($step['toast_subtitle'] ?? '')) ?>"></div>
            </div>
          </div>
        </div>
        <?php endforeach; ?>

        <div class="col-12 pt-2">
          <button class="btn btn-primary px-4" type="submit"><?= $showcaseEdit ? 'Save tab' : 'Add tab' ?></button>
          <a href="home-page.php#section-showcase" class="btn btn-link">Cancel</a>
        </div>
      </form>
    </div>
    <?php endif; ?>

    <?php if (!$showcaseTabs): ?>
    <div class="text-muted small">No tabs yet.</div>
    <?php else: ?>
    <table class="table align-middle mb-0">
      <thead class="table-light"><tr><th style="width:74px"></th><th>Label</th><th>Heading</th><th style="width:70px">Order</th><th style="width:100px">Status</th><th class="text-end" style="width:150px">Actions</th></tr></thead>
      <tbody>
        <?php foreach ($showcaseTabs as $t): ?>
        <tr>
          <td>
            <?php if (!empty($t['image_path'])): ?>
            <img src="<?= ep_h(ep_url((string) $t['image_path'])) ?>" alt="" style="width:58px;height:38px;object-fit:cover;border-radius:5px;border:1px solid #e5e7eb">
            <?php else: ?>
            <span class="d-inline-flex align-items-center justify-content-center text-muted" style="width:58px;height:38px;border-radius:5px;border:1px dashed #cbd5e1;font-size:10px">no image</span>
            <?php endif; ?>
          </td>
          <td><?= ep_h((string) $t['label']) ?></td>
          <td class="text-muted small text-truncate" style="max-width:36ch"><?= ep_h((string) $t['title']) ?></td>
          <td><?= (int) $t['sort_order'] ?></td>
          <td><span class="badge <?= (int) $t['is_active'] ? 'bg-success' : 'bg-secondary' ?>"><?= (int) $t['is_active'] ? 'Shown' : 'Hidden' ?></span></td>
          <td class="text-end">
            <a href="home-page.php?section=showcase&edit=<?= (int) $t['id'] ?>#section-showcase" class="btn btn-sm btn-outline-primary">Edit</a>
            <form method="post" class="d-inline" onsubmit="return confirm('Delete this tab and its steps?');">
              <input type="hidden" name="_csrf" value="<?= ep_h(cms_csrf()) ?>">
              <input type="hidden" name="action" value="showcase_delete_tab">
              <input type="hidden" name="id" value="<?= (int) $t['id'] ?>">
              <button class="btn btn-sm btn-outline-danger" type="submit">Delete</button>
            </form>
          </td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
    <?php endif; ?>
  </div>
</div>

<!-- =========================================================== Ecosystem -->
<div class="card ep-card shadow-sm border-0 mb-4" id="section-ecosystem">
  <div class="card-header bg-white border-bottom py-3 px-4">
    <h5 class="mb-0 fw-semibold">Module Ecosystem Ring</h5>
  </div>
  <div class="card-body p-4">
    <?php if ($ecoEditRing): ?>
    <div class="border rounded p-3 mb-4 bg-light">
      <div class="d-flex justify-content-between align-items-center mb-3">
        <strong>Edit <?= ep_h(mb_strtolower($ringLabel((int) $ecoEditRing['sort_order']))) ?> geometry</strong>
        <a href="home-page.php#section-ecosystem" class="btn btn-sm btn-outline-secondary">Cancel</a>
      </div>
      <div class="alert alert-warning small"><?= ep_h(HP_RING_WARNING) ?></div>
      <form method="post" class="row g-3">
        <input type="hidden" name="_csrf" value="<?= ep_h(cms_csrf()) ?>">
        <input type="hidden" name="action" value="eco_save_ring">
        <input type="hidden" name="id" value="<?= (int) $ecoEditRing['id'] ?>">
        <div class="col-md-4"><label class="form-label">Radius (% of stage)</label><input type="number" step="0.0001" class="form-control" name="radius_pct" value="<?= ep_h((string) $ecoEditRing['radius_pct']) ?>"></div>
        <div class="col-md-4"><label class="form-label">Rotation offset (degrees)</label><input type="number" step="0.01" class="form-control" name="angle_offset_deg" value="<?= ep_h((string) $ecoEditRing['angle_offset_deg']) ?>"></div>
        <div class="col-md-4"><label class="form-label">Order (inner → outer)</label><input type="number" class="form-control" name="sort_order" value="<?= (int) $ecoEditRing['sort_order'] ?>"></div>
        <div class="col-12 pt-2"><button class="btn btn-primary px-4" type="submit">Save ring</button> <a href="home-page.php#section-ecosystem" class="btn btn-link">Cancel</a></div>
      </form>
    </div>
    <?php endif; ?>

    <?php if ($ecoEditNode || $ecoAddRingId > 0): ?>
    <div class="border rounded p-3 mb-4 bg-light">
      <div class="d-flex justify-content-between align-items-center mb-3">
        <strong><?= $ecoEditNode ? 'Edit node' : 'Add a node' ?></strong>
        <a href="home-page.php#section-ecosystem" class="btn btn-sm btn-outline-secondary">Cancel</a>
      </div>
      <form method="post" class="row g-3">
        <input type="hidden" name="_csrf" value="<?= ep_h(cms_csrf()) ?>">
        <input type="hidden" name="action" value="eco_save_node">
        <input type="hidden" name="id" value="<?= ep_h((string) ($ecoEditNode['id'] ?? 0)) ?>">
        <input type="hidden" name="ring_id" value="<?= (int) ($ecoEditNode['ring_id'] ?? $ecoAddRingId) ?>">
        <div class="col-md-4"><label class="form-label">Icon</label><input type="text" class="form-control" name="icon" maxlength="60" value="<?= ep_h((string) ($ecoEditNode['icon'] ?? 'circle')) ?>"></div>
        <div class="col-md-5"><label class="form-label">Label</label><input type="text" class="form-control" name="label" maxlength="40" required value="<?= ep_h((string) ($ecoEditNode['label'] ?? '')) ?>"><small class="text-muted">Keep it short — around 10 characters. Longer labels ellipsis with the full text on hover rather than breaking the layout.</small></div>
        <div class="col-md-3"><label class="form-label">Order</label><input type="number" class="form-control" name="sort_order" value="<?= (int) ($ecoEditNode['sort_order'] ?? 0) ?>"></div>
        <div class="col-12 pt-2"><button class="btn btn-primary px-4" type="submit"><?= $ecoEditNode ? 'Save node' : 'Add node' ?></button> <a href="home-page.php#section-ecosystem" class="btn btn-link">Cancel</a></div>
      </form>
    </div>
    <?php endif; ?>

    <?php foreach ($ecoRings as $ring): $list = $ecoNodesByRing[(int) $ring['id']] ?? []; ?>
    <div class="border rounded mb-3">
      <div class="d-flex justify-content-between align-items-center p-3 bg-light">
        <div>
          <strong><?= ep_h($ringLabel((int) $ring['sort_order'])) ?></strong>
          <span class="text-muted small ms-2">radius <?= ep_h((string) $ring['radius_pct']) ?>% · rotated <?= ep_h((string) $ring['angle_offset_deg']) ?>° · <?= count($list) ?> node<?= count($list) === 1 ? '' : 's' ?></span>
        </div>
        <div class="d-flex gap-2">
          <a href="home-page.php?section=ecosystem&editring=<?= (int) $ring['id'] ?>#section-ecosystem" class="btn btn-sm btn-outline-secondary">Edit geometry</a>
          <a href="home-page.php?section=ecosystem&add=<?= (int) $ring['id'] ?>#section-ecosystem" class="btn btn-sm btn-primary">Add node</a>
        </div>
      </div>
      <?php if ($list): ?>
      <table class="table align-middle mb-0">
        <tbody>
          <?php foreach ($list as $n): ?>
          <tr>
            <td style="width:100px"><code class="small"><?= ep_h((string) $n['icon']) ?></code></td>
            <td><?= ep_h((string) $n['label']) ?></td>
            <td style="width:60px"><?= (int) $n['sort_order'] ?></td>
            <td class="text-end" style="width:150px">
              <a href="home-page.php?section=ecosystem&edit=<?= (int) $n['id'] ?>#section-ecosystem" class="btn btn-sm btn-outline-primary">Edit</a>
              <form method="post" class="d-inline" onsubmit="return confirm('Delete this node?');">
                <input type="hidden" name="_csrf" value="<?= ep_h(cms_csrf()) ?>">
                <input type="hidden" name="action" value="eco_delete_node">
                <input type="hidden" name="id" value="<?= (int) $n['id'] ?>">
                <button class="btn btn-sm btn-outline-danger" type="submit">Delete</button>
              </form>
            </td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
      <?php else: ?>
      <div class="px-3 py-2 text-muted small">No nodes on this ring yet.</div>
      <?php endif; ?>
    </div>
    <?php endforeach; ?>
  </div>
</div>

<!-- =============================================== Why-Choose / Perks -->
<div class="card ep-card shadow-sm border-0 mb-4" id="section-cards">
  <div class="card-header bg-white border-bottom py-3 px-4">
    <h5 class="mb-0 fw-semibold">Why-Choose &amp; Mobile-Perks Cards</h5>
  </div>
  <div class="card-body p-4">
    <ul class="nav nav-tabs mb-3">
      <?php foreach (HP_CARD_SECTIONS as $key => $label): ?>
      <li class="nav-item"><a class="nav-link<?= $cardTab === $key ? ' active' : '' ?>" href="home-page.php?section=cards&tab=<?= ep_h($key) ?>#section-cards"><?= ep_h($label) ?></a></li>
      <?php endforeach; ?>
    </ul>

    <?php if ($cardEdit || $cardAdding): ?>
    <div class="border rounded p-3 mb-4 bg-light">
      <div class="d-flex justify-content-between align-items-center mb-3">
        <strong><?= $cardEdit ? 'Edit card' : 'Add a card' ?></strong>
        <a href="home-page.php?section=cards&tab=<?= ep_h($cardTab) ?>#section-cards" class="btn btn-sm btn-outline-secondary">Cancel</a>
      </div>
      <form method="post" class="row g-3">
        <input type="hidden" name="_csrf" value="<?= ep_h(cms_csrf()) ?>">
        <input type="hidden" name="action" value="card_save">
        <input type="hidden" name="id" value="<?= ep_h((string) ($cardEdit['id'] ?? 0)) ?>">
        <input type="hidden" name="section_key" value="<?= ep_h($cardTab) ?>">
        <div class="col-md-3"><label class="form-label">Icon</label><input type="text" class="form-control" name="icon" maxlength="60" value="<?= ep_h((string) ($cardEdit['icon'] ?? 'sparkles')) ?>"></div>
        <div class="col-md-9"><label class="form-label">Title</label><input type="text" class="form-control" name="title" maxlength="120" required value="<?= ep_h((string) ($cardEdit['title'] ?? '')) ?>"></div>
        <div class="col-12"><label class="form-label">Body text</label><textarea class="form-control" name="body_text" rows="2" maxlength="500"><?= ep_h((string) ($cardEdit['body_text'] ?? '')) ?></textarea>
          <small class="text-muted"><code>{total_clients}</code> and <code>{hours}</code> are replaced with live values wherever they appear.</small>
        </div>
        <div class="col-md-3"><label class="form-label">Order</label><input type="number" class="form-control" name="sort_order" value="<?= (int) ($cardEdit['sort_order'] ?? 0) ?>"></div>
        <div class="col-md-9 d-flex align-items-end"><div class="form-check"><input class="form-check-input" type="checkbox" name="is_active" id="hp_card_active" <?= !isset($cardEdit['is_active']) || (int) $cardEdit['is_active'] === 1 ? 'checked' : '' ?>><label class="form-check-label" for="hp_card_active">Show this card</label></div></div>
        <div class="col-12 pt-2"><button class="btn btn-primary px-4" type="submit"><?= $cardEdit ? 'Save card' : 'Add card' ?></button> <a href="home-page.php?section=cards&tab=<?= ep_h($cardTab) ?>#section-cards" class="btn btn-link">Cancel</a></div>
      </form>
    </div>
    <?php endif; ?>

    <div class="d-flex justify-content-end mb-2">
      <a href="home-page.php?section=cards&tab=<?= ep_h($cardTab) ?>&add=1#section-cards" class="btn btn-sm btn-primary">Add card</a>
    </div>
    <?php if (!$cards): ?>
    <div class="text-muted small">No cards yet.</div>
    <?php else: ?>
    <table class="table align-middle mb-0">
      <thead class="table-light"><tr><th style="width:100px">Icon</th><th>Title</th><th>Body</th><th style="width:70px">Order</th><th style="width:100px">Status</th><th class="text-end" style="width:150px">Actions</th></tr></thead>
      <tbody>
        <?php foreach ($cards as $c): ?>
        <tr>
          <td><code class="small"><?= ep_h((string) $c['icon']) ?></code></td>
          <td><?= ep_h((string) $c['title']) ?></td>
          <td class="text-muted small text-truncate" style="max-width:36ch"><?= ep_h((string) $c['body_text']) ?></td>
          <td><?= (int) $c['sort_order'] ?></td>
          <td><span class="badge <?= (int) $c['is_active'] ? 'bg-success' : 'bg-secondary' ?>"><?= (int) $c['is_active'] ? 'Shown' : 'Hidden' ?></span></td>
          <td class="text-end">
            <a href="home-page.php?section=cards&tab=<?= ep_h($cardTab) ?>&edit=<?= (int) $c['id'] ?>#section-cards" class="btn btn-sm btn-outline-primary">Edit</a>
            <form method="post" class="d-inline" onsubmit="return confirm('Delete this card?');">
              <input type="hidden" name="_csrf" value="<?= ep_h(cms_csrf()) ?>">
              <input type="hidden" name="action" value="card_delete">
              <input type="hidden" name="id" value="<?= (int) $c['id'] ?>">
              <button class="btn btn-sm btn-outline-danger" type="submit">Delete</button>
            </form>
          </td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
    <?php endif; ?>
  </div>
</div>

<!-- ==================================================================== AI -->
<div class="card ep-card shadow-sm border-0 mb-4" id="section-ai">
  <div class="card-header bg-white border-bottom py-3 px-4 d-flex justify-content-between align-items-center">
    <h5 class="mb-0 fw-semibold">AI Section Cards <span class="text-muted small fw-normal">(<?= count($aiCards) ?>)</span></h5>
    <a href="home-page.php?section=ai&add=1#section-ai" class="btn btn-sm btn-primary">Add card</a>
  </div>
  <div class="card-body p-4">
    <?php if ($aiEdit || $aiAdding): ?>
    <div class="border rounded p-3 mb-4 bg-light">
      <div class="d-flex justify-content-between align-items-center mb-3">
        <strong><?= $aiEdit ? 'Edit card' : 'Add a card' ?></strong>
        <a href="home-page.php#section-ai" class="btn btn-sm btn-outline-secondary">Cancel</a>
      </div>
      <form method="post" class="row g-3">
        <input type="hidden" name="_csrf" value="<?= ep_h(cms_csrf()) ?>">
        <input type="hidden" name="action" value="ai_save">
        <input type="hidden" name="id" value="<?= ep_h((string) ($aiEdit['id'] ?? 0)) ?>">
        <div class="col-md-3">
          <label class="form-label">Illustration</label>
          <select class="form-select" name="viz_key">
            <?php foreach (['chart' => 'Line chart', 'flow' => 'Workflow steps', 'dots' => 'Dot grid', 'gauge' => 'Gauge'] as $vk => $vl): ?>
            <option value="<?= ep_h($vk) ?>" <?= ($aiEdit['viz_key'] ?? 'chart') === $vk ? 'selected' : '' ?>><?= ep_h($vl) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="col-md-3"><label class="form-label">Icon</label><input type="text" class="form-control" name="icon" maxlength="60" value="<?= ep_h((string) ($aiEdit['icon'] ?? 'sparkles')) ?>"></div>
        <div class="col-md-6"><label class="form-label">Title</label><input type="text" class="form-control" name="title" maxlength="120" required value="<?= ep_h((string) ($aiEdit['title'] ?? '')) ?>"></div>
        <div class="col-12"><label class="form-label">Body text</label><textarea class="form-control" name="body_text" rows="2" maxlength="500"><?= ep_h((string) ($aiEdit['body_text'] ?? '')) ?></textarea></div>
        <div class="col-md-3"><label class="form-label">Order</label><input type="number" class="form-control" name="sort_order" value="<?= (int) ($aiEdit['sort_order'] ?? 0) ?>"></div>
        <div class="col-md-9 d-flex align-items-end"><div class="form-check"><input class="form-check-input" type="checkbox" name="is_active" id="hp_ai_active" <?= !isset($aiEdit['is_active']) || (int) $aiEdit['is_active'] === 1 ? 'checked' : '' ?>><label class="form-check-label" for="hp_ai_active">Show this card</label></div></div>
        <div class="col-12 pt-2"><button class="btn btn-primary px-4" type="submit"><?= $aiEdit ? 'Save card' : 'Add card' ?></button> <a href="home-page.php#section-ai" class="btn btn-link">Cancel</a></div>
      </form>
    </div>
    <?php endif; ?>
    <?php if (!$aiCards): ?>
    <div class="text-muted small">No cards yet.</div>
    <?php else: ?>
    <table class="table align-middle mb-0">
      <thead class="table-light"><tr><th style="width:110px">Illustration</th><th style="width:100px">Icon</th><th>Title</th><th style="width:70px">Order</th><th style="width:100px">Status</th><th class="text-end" style="width:150px">Actions</th></tr></thead>
      <tbody>
        <?php foreach ($aiCards as $c): ?>
        <tr>
          <td><span class="badge bg-light text-dark border"><?= ep_h((string) $c['viz_key']) ?></span></td>
          <td><code class="small"><?= ep_h((string) $c['icon']) ?></code></td>
          <td><?= ep_h((string) $c['title']) ?></td>
          <td><?= (int) $c['sort_order'] ?></td>
          <td><span class="badge <?= (int) $c['is_active'] ? 'bg-success' : 'bg-secondary' ?>"><?= (int) $c['is_active'] ? 'Shown' : 'Hidden' ?></span></td>
          <td class="text-end">
            <a href="home-page.php?section=ai&edit=<?= (int) $c['id'] ?>#section-ai" class="btn btn-sm btn-outline-primary">Edit</a>
            <form method="post" class="d-inline" onsubmit="return confirm('Delete this card?');">
              <input type="hidden" name="_csrf" value="<?= ep_h(cms_csrf()) ?>">
              <input type="hidden" name="action" value="ai_delete">
              <input type="hidden" name="id" value="<?= (int) $c['id'] ?>">
              <button class="btn btn-sm btn-outline-danger" type="submit">Delete</button>
            </form>
          </td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
    <?php endif; ?>
  </div>
</div>

<!-- ========================================================= Multi-Campus -->
<div class="card ep-card shadow-sm border-0 mb-4" id="section-multicampus">
  <div class="card-header bg-white border-bottom py-3 px-4">
    <h5 class="mb-0 fw-semibold">Multi-Campus Panel</h5>
  </div>
  <div class="card-body p-4">
    <div class="alert alert-warning small"><?= ep_h(HP_MC_WARNING) ?></div>

    <?php if ($mcEdit || $mcAddType): ?>
    <div class="border rounded p-3 mb-4 bg-light">
      <div class="d-flex justify-content-between align-items-center mb-3">
        <strong><?= $mcEdit ? 'Edit item' : 'Add ' . ($mcAddType === 'campus' ? 'a campus' : 'a hub item') ?></strong>
        <a href="home-page.php#section-multicampus" class="btn btn-sm btn-outline-secondary">Cancel</a>
      </div>
      <?php $mcType = (string) ($mcEdit['item_type'] ?? $mcAddType); ?>
      <form method="post" class="row g-3">
        <input type="hidden" name="_csrf" value="<?= ep_h(cms_csrf()) ?>">
        <input type="hidden" name="action" value="mc_save">
        <input type="hidden" name="id" value="<?= ep_h((string) ($mcEdit['id'] ?? 0)) ?>">
        <input type="hidden" name="item_type" value="<?= ep_h($mcType) ?>">
        <?php if ($mcType === 'hub'): ?>
        <div class="col-md-3"><label class="form-label">Icon</label><input type="text" class="form-control" name="icon" maxlength="60" value="<?= ep_h((string) ($mcEdit['icon'] ?? 'circle')) ?>"></div>
        <div class="col-md-9"><label class="form-label">Title</label><input type="text" class="form-control" name="title" maxlength="120" required value="<?= ep_h((string) ($mcEdit['title'] ?? '')) ?>"></div>
        <div class="col-12"><label class="form-label">Body text</label><textarea class="form-control" name="body_text" rows="2" maxlength="300"><?= ep_h((string) ($mcEdit['body_text'] ?? '')) ?></textarea></div>
        <?php else: ?>
        <div class="col-md-8"><label class="form-label">Campus name</label><input type="text" class="form-control" name="title" maxlength="120" required value="<?= ep_h((string) ($mcEdit['title'] ?? '')) ?>"></div>
        <?php endif; ?>
        <div class="col-md-4"><label class="form-label">Order</label><input type="number" class="form-control" name="sort_order" value="<?= (int) ($mcEdit['sort_order'] ?? 0) ?>"></div>
        <div class="col-12 pt-2"><button class="btn btn-primary px-4" type="submit"><?= $mcEdit ? 'Save item' : 'Add item' ?></button> <a href="home-page.php#section-multicampus" class="btn btn-link">Cancel</a></div>
      </form>
    </div>
    <?php endif; ?>

    <div class="row g-4">
      <div class="col-md-6">
        <div class="d-flex justify-content-between align-items-center mb-2">
          <strong>Campuses <span class="text-muted small fw-normal">(<?= count($mcByType['campus']) ?>)</span></strong>
          <a href="home-page.php?section=multicampus&add=campus#section-multicampus" class="btn btn-sm btn-primary">Add campus</a>
        </div>
        <table class="table table-sm align-middle mb-0">
          <tbody>
            <?php foreach ($mcByType['campus'] as $it): ?>
            <tr>
              <td><?= ep_h((string) $it['title']) ?></td>
              <td style="width:50px"><?= (int) $it['sort_order'] ?></td>
              <td class="text-end" style="width:120px">
                <a href="home-page.php?section=multicampus&edit=<?= (int) $it['id'] ?>#section-multicampus" class="btn btn-sm btn-outline-primary">Edit</a>
                <form method="post" class="d-inline" onsubmit="return confirm('Delete?');">
                  <input type="hidden" name="_csrf" value="<?= ep_h(cms_csrf()) ?>">
                  <input type="hidden" name="action" value="mc_delete">
                  <input type="hidden" name="id" value="<?= (int) $it['id'] ?>">
                  <button class="btn btn-sm btn-outline-danger" type="submit">Delete</button>
                </form>
              </td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <div class="col-md-6">
        <div class="d-flex justify-content-between align-items-center mb-2">
          <strong>Hub items <span class="text-muted small fw-normal">(<?= count($mcByType['hub']) ?>)</span></strong>
          <a href="home-page.php?section=multicampus&add=hub#section-multicampus" class="btn btn-sm btn-primary">Add hub item</a>
        </div>
        <table class="table table-sm align-middle mb-0">
          <tbody>
            <?php foreach ($mcByType['hub'] as $it): ?>
            <tr>
              <td style="width:90px"><code class="small"><?= ep_h((string) $it['icon']) ?></code></td>
              <td><?= ep_h((string) $it['title']) ?></td>
              <td style="width:50px"><?= (int) $it['sort_order'] ?></td>
              <td class="text-end" style="width:120px">
                <a href="home-page.php?section=multicampus&edit=<?= (int) $it['id'] ?>#section-multicampus" class="btn btn-sm btn-outline-primary">Edit</a>
                <form method="post" class="d-inline" onsubmit="return confirm('Delete?');">
                  <input type="hidden" name="_csrf" value="<?= ep_h(cms_csrf()) ?>">
                  <input type="hidden" name="action" value="mc_delete">
                  <input type="hidden" name="id" value="<?= (int) $it['id'] ?>">
                  <button class="btn btn-sm btn-outline-danger" type="submit">Delete</button>
                </form>
              </td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
  </div>
</div>

<!-- =========================================================== Analytics -->
<div class="card ep-card shadow-sm border-0 mb-4" id="section-analytics">
  <div class="card-header bg-white border-bottom py-3 px-4 d-flex justify-content-between align-items-center">
    <h5 class="mb-0 fw-semibold">Analytics KPI Strip <span class="text-muted small fw-normal">(<?= count($kpis) ?>)</span></h5>
    <a href="home-page.php?section=analytics&add=1#section-analytics" class="btn btn-sm btn-primary">Add KPI</a>
  </div>
  <div class="card-body p-4">
    <div class="alert alert-warning small"><?= ep_h(HP_KPI_WARNING) ?></div>

    <?php if ($kpiEdit || $kpiAdding): ?>
    <div class="border rounded p-3 mb-4 bg-light">
      <div class="d-flex justify-content-between align-items-center mb-3">
        <strong><?= $kpiEdit ? 'Edit KPI' : 'Add a KPI' ?></strong>
        <a href="home-page.php#section-analytics" class="btn btn-sm btn-outline-secondary">Cancel</a>
      </div>
      <form method="post" class="row g-3">
        <input type="hidden" name="_csrf" value="<?= ep_h(cms_csrf()) ?>">
        <input type="hidden" name="action" value="kpi_save">
        <input type="hidden" name="id" value="<?= ep_h((string) ($kpiEdit['id'] ?? 0)) ?>">
        <div class="col-md-3"><label class="form-label">Icon</label><input type="text" class="form-control" name="icon" maxlength="60" value="<?= ep_h((string) ($kpiEdit['icon'] ?? 'activity')) ?>"></div>
        <div class="col-md-9"><label class="form-label">Label</label><input type="text" class="form-control" name="label" maxlength="80" required value="<?= ep_h((string) ($kpiEdit['label'] ?? '')) ?>"></div>

        <div class="col-md-2"><label class="form-label">Number</label><input type="number" step="0.01" class="form-control" name="count_to" value="<?= ep_h((string) ($kpiEdit['count_to'] ?? 0)) ?>"></div>
        <div class="col-md-2"><label class="form-label">Decimals</label><input type="number" min="0" max="4" class="form-control" name="decimals" value="<?= ep_h((string) ($kpiEdit['decimals'] ?? 0)) ?>"></div>
        <div class="col-md-2"><label class="form-label">Prefix</label><input type="text" class="form-control" name="prefix" maxlength="20" value="<?= ep_h((string) ($kpiEdit['prefix'] ?? '')) ?>" placeholder="Rs. "></div>
        <div class="col-md-2"><label class="form-label">Suffix</label><input type="text" class="form-control" name="suffix" maxlength="20" value="<?= ep_h((string) ($kpiEdit['suffix'] ?? '')) ?>" placeholder="%"></div>
        <div class="col-md-4 d-flex align-items-end"><div class="form-check"><input class="form-check-input" type="checkbox" name="group_thousands" id="hp_kpi_group" <?= (int) ($kpiEdit['group_thousands'] ?? 0) ? 'checked' : '' ?>><label class="form-check-label" for="hp_kpi_group">Group thousands (1,284)</label></div></div>

        <div class="col-md-3">
          <label class="form-label">Trend</label>
          <select class="form-select" name="direction">
            <option value="up" <?= ($kpiEdit['direction'] ?? 'up') === 'up' ? 'selected' : '' ?>>Up (green)</option>
            <option value="down" <?= ($kpiEdit['direction'] ?? '') === 'down' ? 'selected' : '' ?>>Down (red)</option>
          </select>
        </div>
        <div class="col-md-9"><label class="form-label">Footer text</label><input type="text" class="form-control" name="foot_text" maxlength="120" value="<?= ep_h((string) ($kpiEdit['foot_text'] ?? '')) ?>" placeholder="+118 this month"></div>

        <div class="col-12">
          <label class="form-label">Sparkline path <span class="text-muted fw-normal">(advanced, optional)</span></label>
          <textarea class="form-control" name="sparkline_path" rows="2" style="font-family:monospace;font-size:.8rem"><?= ep_h((string) ($kpiEdit['sparkline_path'] ?? '')) ?></textarea>
          <small class="text-muted">Raw SVG path data for the little trend line, e.g. <code>M0,26 L20,22 L40,24...</code>. Leave blank for no line — not a broken one.</small>
        </div>

        <div class="col-12 d-flex align-items-end"><div class="form-check"><input class="form-check-input" type="checkbox" name="is_active" id="hp_kpi_active" <?= !isset($kpiEdit['is_active']) || (int) $kpiEdit['is_active'] === 1 ? 'checked' : '' ?>><label class="form-check-label" for="hp_kpi_active">Show this KPI</label></div></div>
        <div class="col-12 pt-2"><button class="btn btn-primary px-4" type="submit"><?= $kpiEdit ? 'Save KPI' : 'Add KPI' ?></button> <a href="home-page.php#section-analytics" class="btn btn-link">Cancel</a></div>
      </form>
    </div>
    <?php endif; ?>

    <?php if (!$kpis): ?>
    <div class="text-muted small">No KPIs yet.</div>
    <?php else: ?>
    <table class="table align-middle mb-0">
      <thead class="table-light"><tr><th style="width:100px">Icon</th><th>Label</th><th>Shown as</th><th style="width:90px">Trend</th><th style="width:70px">Order</th><th style="width:100px">Status</th><th class="text-end" style="width:150px">Actions</th></tr></thead>
      <tbody>
        <?php foreach ($kpis as $k): ?>
        <tr>
          <td><code class="small"><?= ep_h((string) $k['icon']) ?></code></td>
          <td><?= ep_h((string) $k['label']) ?></td>
          <td><strong><?= ep_h($kpiShown($k)) ?></strong> <span class="text-muted small"><?= ep_h((string) $k['foot_text']) ?></span></td>
          <td><span class="badge <?= $k['direction'] === 'up' ? 'bg-success-subtle text-success' : 'bg-danger-subtle text-danger' ?>"><?= $k['direction'] === 'up' ? '▲' : '▼' ?></span></td>
          <td><?= (int) $k['sort_order'] ?></td>
          <td><span class="badge <?= (int) $k['is_active'] ? 'bg-success' : 'bg-secondary' ?>"><?= (int) $k['is_active'] ? 'Shown' : 'Hidden' ?></span></td>
          <td class="text-end">
            <a href="home-page.php?section=analytics&edit=<?= (int) $k['id'] ?>#section-analytics" class="btn btn-sm btn-outline-primary">Edit</a>
            <form method="post" class="d-inline" onsubmit="return confirm('Delete this KPI?');">
              <input type="hidden" name="_csrf" value="<?= ep_h(cms_csrf()) ?>">
              <input type="hidden" name="action" value="kpi_delete">
              <input type="hidden" name="id" value="<?= (int) $k['id'] ?>">
              <button class="btn btn-sm btn-outline-danger" type="submit">Delete</button>
            </form>
          </td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
    <?php endif; ?>
  </div>
</div>

<!-- ======================================================= App Sliders -->
<div class="card ep-card shadow-sm border-0 mb-4" id="section-appsliders">
  <div class="card-header bg-white border-bottom py-3 px-4">
    <h5 class="mb-0 fw-semibold">App Slider Images <span class="text-muted small fw-normal">(Parents / Teachers / Students / Executives)</span></h5>
  </div>
  <div class="card-body p-4">
    <p class="text-muted small">Students currently show the same screens as Parents (no screens of their own yet) — that is set by a slider's "Roles" field below, not fixed in code.</p>

    <div class="border rounded p-3 mb-4">
      <strong class="d-block mb-2">Default phone image</strong>
      <p class="text-muted small mb-3">Shown in the phone frame before a role chip is picked, and if the visitor has JavaScript turned off. Replacing it does not affect the Parents/Teachers/Executives sliders below.</p>
      <form method="post" enctype="multipart/form-data" class="d-flex align-items-end gap-3 flex-wrap">
        <input type="hidden" name="_csrf" value="<?= ep_h(cms_csrf()) ?>">
        <input type="hidden" name="action" value="appdefault_save">
        <img src="<?= ep_h(ep_url($appDefaultImagePath)) ?>" alt="" style="height:140px;width:auto;border-radius:8px;border:1px solid #e5e7eb">
        <div>
          <label class="form-label">Replace image</label>
          <input type="file" class="form-control" name="image_file" accept=".png,.jpg,.jpeg,.webp" required>
          <small class="text-muted">PNG, JPG or WebP, up to 6&nbsp;MB.</small>
        </div>
        <button class="btn btn-primary px-4" type="submit">Upload</button>
      </form>
    </div>

    <?php if ($appSliderEdit): ?>
    <div class="border rounded p-3 mb-4 bg-light">
      <div class="d-flex justify-content-between align-items-center mb-3">
        <strong>Edit slider: <?= ep_h((string) $appSliderEdit['label']) ?></strong>
        <a href="home-page.php#section-appsliders" class="btn btn-sm btn-outline-secondary">Cancel</a>
      </div>
      <form method="post" class="row g-3">
        <input type="hidden" name="_csrf" value="<?= ep_h(cms_csrf()) ?>">
        <input type="hidden" name="action" value="appslider_save">
        <input type="hidden" name="id" value="<?= (int) $appSliderEdit['id'] ?>">
        <div class="col-md-6"><label class="form-label">Label (internal name)</label><input type="text" class="form-control" name="label" maxlength="120" required value="<?= ep_h((string) $appSliderEdit['label']) ?>"></div>
        <div class="col-md-6">
          <label class="form-label">Roles (which chips open this slider)</label>
          <input type="text" class="form-control" name="roles" maxlength="100" required value="<?= ep_h((string) $appSliderEdit['roles']) ?>">
          <small class="text-muted">Space-separated: <code>parents</code>, <code>teachers</code>, <code>students</code>, <code>executives</code>.</small>
        </div>
        <div class="col-md-3"><label class="form-label">Image width (px)</label><input type="number" class="form-control" name="image_w" value="<?= (int) $appSliderEdit['image_w'] ?>"></div>
        <div class="col-md-3"><label class="form-label">Image height (px)</label><input type="number" class="form-control" name="image_h" value="<?= (int) $appSliderEdit['image_h'] ?>"></div>
        <div class="col-md-6 d-flex align-items-end"><div class="form-check"><input class="form-check-input" type="checkbox" name="is_active" id="hp_as_active" <?= (int) $appSliderEdit['is_active'] ? 'checked' : '' ?>><label class="form-check-label" for="hp_as_active">Show this slider</label></div></div>
        <div class="col-12 pt-2"><button class="btn btn-primary px-4" type="submit">Save slider</button> <a href="home-page.php#section-appsliders" class="btn btn-link">Cancel</a></div>
      </form>
    </div>
    <?php endif; ?>

    <?php if ($appSlideEdit || $appSlideAddSliderId > 0): ?>
    <?php $appSlideSliderId = (int) ($appSlideEdit['slider_id'] ?? $appSlideAddSliderId); ?>
    <div class="border rounded p-3 mb-4 bg-light">
      <div class="d-flex justify-content-between align-items-center mb-3">
        <strong><?= $appSlideEdit ? 'Edit slide' : 'Add a slide' ?></strong>
        <a href="home-page.php#section-appsliders" class="btn btn-sm btn-outline-secondary">Cancel</a>
      </div>
      <form method="post" enctype="multipart/form-data" class="row g-3">
        <input type="hidden" name="_csrf" value="<?= ep_h(cms_csrf()) ?>">
        <input type="hidden" name="action" value="appslide_save">
        <input type="hidden" name="id" value="<?= ep_h((string) ($appSlideEdit['id'] ?? 0)) ?>">
        <input type="hidden" name="slider_id" value="<?= $appSlideSliderId ?>">
        <div class="col-md-6">
          <label class="form-label">Screenshot</label>
          <input type="file" class="form-control" name="image_file" accept=".png,.jpg,.jpeg,.webp" <?= $appSlideEdit ? '' : 'required' ?>>
          <small class="text-muted">PNG, JPG or WebP, up to 6&nbsp;MB.</small>
          <?php if (!empty($appSlideEdit['image_path'])): ?>
          <div class="mt-2"><img src="<?= ep_h(ep_url((string) $appSlideEdit['image_path'])) ?>" alt="" style="height:90px;width:auto;border-radius:6px;border:1px solid #e5e7eb"></div>
          <?php endif; ?>
        </div>
        <div class="col-md-6"><label class="form-label">Alt text (what this screen shows)</label><textarea class="form-control" name="image_alt" rows="3" maxlength="400"><?= ep_h((string) ($appSlideEdit['image_alt'] ?? '')) ?></textarea></div>
        <div class="col-md-3"><label class="form-label">Order</label><input type="number" class="form-control" name="sort_order" value="<?= (int) ($appSlideEdit['sort_order'] ?? 0) ?>"></div>
        <div class="col-12 pt-2"><button class="btn btn-primary px-4" type="submit"><?= $appSlideEdit ? 'Save slide' : 'Add slide' ?></button> <a href="home-page.php#section-appsliders" class="btn btn-link">Cancel</a></div>
      </form>
    </div>
    <?php endif; ?>

    <?php foreach ($appSliders as $asl): $slides = $appSlidesBySlider[(int) $asl['id']] ?? []; ?>
    <div class="border rounded mb-3">
      <div class="d-flex justify-content-between align-items-center p-3 bg-light">
        <div>
          <strong><?= ep_h((string) $asl['label']) ?></strong>
          <span class="text-muted small ms-2">roles: <code><?= ep_h((string) $asl['roles']) ?></code> · <?= (int) $asl['image_w'] ?>&times;<?= (int) $asl['image_h'] ?> · <?= count($slides) ?> slide<?= count($slides) === 1 ? '' : 's' ?></span>
          <span class="badge <?= (int) $asl['is_active'] ? 'bg-success' : 'bg-secondary' ?> ms-2"><?= (int) $asl['is_active'] ? 'Shown' : 'Hidden' ?></span>
        </div>
        <div class="d-flex gap-2">
          <a href="home-page.php?section=appsliders&editslider=<?= (int) $asl['id'] ?>#section-appsliders" class="btn btn-sm btn-outline-secondary">Edit slider</a>
          <a href="home-page.php?section=appsliders&add=<?= (int) $asl['id'] ?>#section-appsliders" class="btn btn-sm btn-primary">Add slide</a>
        </div>
      </div>
      <?php if ($slides): ?>
      <div class="d-flex flex-wrap gap-3 p-3">
        <?php foreach ($slides as $sd): ?>
        <div class="text-center" style="width:120px">
          <img src="<?= ep_h(ep_url((string) $sd['image_path'])) ?>" alt="" style="width:100%;height:150px;object-fit:cover;border-radius:6px;border:1px solid #e5e7eb">
          <div class="small text-muted mt-1">#<?= (int) $sd['sort_order'] ?></div>
          <div class="d-flex justify-content-center gap-1 mt-1">
            <a href="home-page.php?section=appsliders&edit=<?= (int) $sd['id'] ?>#section-appsliders" class="btn btn-sm btn-outline-primary py-0 px-2">Edit</a>
            <form method="post" class="d-inline" onsubmit="return confirm('Delete this slide?');">
              <input type="hidden" name="_csrf" value="<?= ep_h(cms_csrf()) ?>">
              <input type="hidden" name="action" value="appslide_delete">
              <input type="hidden" name="id" value="<?= (int) $sd['id'] ?>">
              <button class="btn btn-sm btn-outline-danger py-0 px-2" type="submit">Del</button>
            </form>
          </div>
        </div>
        <?php endforeach; ?>
      </div>
      <?php else: ?>
      <div class="px-3 py-2 text-muted small">No slides in this slider yet — it will not show on the homepage until it has at least one.</div>
      <?php endif; ?>
    </div>
    <?php endforeach; ?>
  </div>
</div>

<?php cms_page_end(); ?>
