<?php
/**
 * Site menus — the header navbar (desktop + mobile) and the footer link
 * columns, managed from CMS → Menu Builder.
 *
 * Model: named menus (ep_menus) holding nestable items (ep_menu_items).
 *  - slug "main" is the header menu and cannot be deleted;
 *  - every menu whose slug starts with "footer-" is rendered as a footer column,
 *    titled with the menu's name (a leading "Footer — " is dropped).
 * If the tables are missing the original hardcoded menus are used, so a site
 * that has not run scripts/add-menu-items.sql renders exactly as before.
 */

/** Built-in destinations an admin can point a menu item at (path => label). */
function ep_menu_routes(): array
{
    return [
        'index.php#hero'      => 'Home',
        'features.php'        => 'Features (all modules)',
        'pricing.php'         => 'Pricing',
        'blog.php'            => 'Blogs',
        'about.php'           => 'About Us',
        'team.php'            => 'Team',
        'videos.php'          => 'Video Reviews',
        'reviews.php'         => 'Google Reviews',
        'case-studies.php'    => 'Case Studies',
        'faqs.php'            => 'FAQs',
        'docs.php'            => 'Documentation',
        'compare.php'         => 'Comparisons',
        'careers'             => 'Careers',
        'contact.php'         => 'Contact',
        'index.php#mobile-apps' => 'Mobile App',
    ];
}

/** Module pages as destinations (path => label), e.g. features/attendance. */
function ep_menu_feature_routes(): array
{
    $out = [];
    foreach (ep_feature_pages() as $script => $slug) {
        $out['features/' . $slug] = ucwords(str_replace('-', ' ', $slug));
    }
    asort($out);
    return $out;
}

/** Link types: route = built-in/module page, custom = any URL, none = heading only. */
function ep_menu_link_types(): array
{
    return ['route' => 'Site page', 'custom' => 'Custom URL', 'none' => 'Dropdown heading (no link)'];
}

function ep_menu_tables_ready(): bool
{
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }
    global $m;
    try {
        $a = $m->mysqli()->query("SHOW TABLES LIKE 'ep_menus'");
        $b = $m->mysqli()->query("SHOW COLUMNS FROM ep_menu_items LIKE 'menu_id'");
        $ready = $a && $a->num_rows > 0 && $b && $b->num_rows > 0;
    } catch (Throwable $e) {
        $ready = false;
    }
    return $ready;
}

/**
 * The original menu: fallback when the tables are missing, and the seed.
 * @return array<string, array{name: string, description: string, items: array<int, array{0: string, 1: string}>}>
 */
function ep_menu_defaults(): array
{
    return [
        'main' => ['name' => 'Header Menu', 'description' => 'The main navigation bar at the top of every page.', 'items' => [
            ['Home', 'index.php#hero'], ['Features', 'features.php'], ['Pricing', 'pricing.php'], ['Blogs', 'blog.php'],
            ['About Us', 'about.php'], ['Video Reviews', 'videos.php'], ['Careers', 'careers'], ['Contact', 'contact.php'],
        ]],
        'footer-product' => ['name' => 'Footer — Product', 'description' => 'First link column in the website footer.', 'items' => [
            ['Features', 'features.php'], ['Pricing', 'pricing.php'], ['Video Testimonials', 'videos.php'],
            ['Google Reviews', 'reviews.php'], ['Mobile App', 'index.php#mobile-apps'],
        ]],
        'footer-company' => ['name' => 'Footer — Company', 'description' => 'Second link column in the website footer.', 'items' => [
            ['About Us', 'about.php'], ['Contact', 'contact.php'], ['Blog', 'blog.php'], ['Careers', 'careers'],
        ]],
        'footer-support' => ['name' => 'Footer — Support', 'description' => 'Third link column in the website footer.', 'items' => [
            ['Contact', 'contact.php'], ['Pricing', 'pricing.php'],
        ]],
    ];
}

/** Turns a stored URL into an href: site-relative paths go through ep_url(). */
function ep_menu_href(string $url): string
{
    $url = trim($url);
    if ($url === '') {
        return '#';
    }
    if (preg_match('#^(https?://|mailto:|tel:|//|\#)#i', $url)) {
        return $url;
    }
    return ep_url($url);
}

/** Page key used to highlight the current page's menu item. */
function ep_menu_nav_key(string $url): string
{
    static $map = [
        'index.php#hero' => 'home', 'features.php' => 'features', 'pricing.php' => 'pricing',
        'blog.php' => 'blog', 'about.php' => 'about', 'videos.php' => 'videos', 'careers' => 'careers',
        'contact.php' => 'contact', 'reviews.php' => 'reviews', 'case-studies.php' => 'case-studies',
    ];
    return $map[trim($url)] ?? '';
}

function ep_menu_row_to_item(array $r): array
{
    $type = (string) ($r['link_type'] ?? 'route');
    return [
        'key'      => (string) ($r['nav_key'] ?? '') !== '' ? (string) $r['nav_key'] : ($type === 'route' ? ep_menu_nav_key((string) $r['url']) : ''),
        'href'     => $type === 'none' ? '' : ep_menu_href((string) $r['url']),
        'label'    => (string) $r['label'],
        'new_tab'  => !empty($r['open_new_tab']),
        'children' => [],
    ];
}

/**
 * Enabled items of one menu as a tree (top level + children, two levels deep;
 * anything deeper is folded into its top-level parent's dropdown).
 *
 * A disabled parent hides its whole dropdown.
 *
 * @return array<int, array{key: string, href: string, label: string, new_tab: bool, children: array}>
 */
function ep_menu_tree(string $slug): array
{
    static $cache = [];
    if (isset($cache[$slug])) {
        return $cache[$slug];
    }

    $tree = [];
    if (ep_menu_tables_ready()) {
        global $m;
        $rows = $m->rawQuery(
            'SELECT i.* FROM ep_menu_items i JOIN ep_menus mu ON mu.id = i.menu_id
             WHERE mu.slug = ? ORDER BY i.sort_order ASC, i.id ASC',
            [$slug]
        ) ?: [];
        $byId = [];
        foreach ($rows as $r) {
            $byId[(int) $r['id']] = $r;
        }
        $topOf = static function (array $r) use ($byId): ?int {
            $guard = 0;
            while (!empty($r['parent_id']) && isset($byId[(int) $r['parent_id']]) && $guard++ < 10) {
                $r = $byId[(int) $r['parent_id']];
            }
            return empty($r['parent_id']) ? (int) $r['id'] : null;
        };
        $index = [];
        foreach ($rows as $r) {
            if (empty($r['parent_id']) && (int) $r['is_active'] === 1) {
                $index[(int) $r['id']] = count($tree);
                $tree[] = ep_menu_row_to_item($r);
            }
        }
        foreach ($rows as $r) {
            if (empty($r['parent_id']) || (int) $r['is_active'] !== 1) {
                continue;
            }
            $top = $topOf($r);
            if ($top !== null && isset($index[$top])) {
                $tree[$index[$top]]['children'][] = ep_menu_row_to_item($r);
            }
        }
    } else {
        foreach (ep_menu_defaults()[$slug]['items'] ?? [] as [$label, $url]) {
            $tree[] = ep_menu_row_to_item(['label' => $label, 'url' => $url, 'link_type' => 'route']);
        }
    }
    return $cache[$slug] = $tree;
}

/** Flat top-level enabled items (footer columns). */
function ep_menu_items(string $slug): array
{
    return ep_menu_tree($slug);
}

/**
 * Footer columns: every "footer-*" menu that has at least one enabled item.
 * @return array<int, array{title: string, items: array}>
 */
function ep_menu_footer_columns(): array
{
    $slugs = [];
    $names = [];
    if (ep_menu_tables_ready()) {
        global $m;
        $m->where('slug', 'footer-%', 'LIKE');
        $m->orderBy('id', 'ASC');
        foreach ($m->get('ep_menus') ?: [] as $mu) {
            $slugs[] = $mu['slug'];
            $names[$mu['slug']] = $mu['name'];
        }
    } else {
        foreach (ep_menu_defaults() as $slug => $d) {
            if (str_starts_with($slug, 'footer-')) {
                $slugs[] = $slug;
                $names[$slug] = $d['name'];
            }
        }
    }
    $cols = [];
    foreach ($slugs as $slug) {
        $items = ep_menu_items($slug);
        if ($items) {
            $cols[] = ['title' => trim((string) preg_replace('/^Footer\s*[—–-]\s*/u', '', $names[$slug])), 'items' => $items];
        }
    }
    return $cols;
}

/** Attribute string for a menu link opening in a new tab. */
function ep_menu_target_attrs(array $item): string
{
    return !empty($item['new_tab']) ? ' target="_blank" rel="noopener noreferrer"' : '';
}

/**
 * Creates / upgrades the menu tables and seeds the current menu when empty.
 * Idempotent; called by the Menu Builder page so no manual step is required.
 */
function ep_menu_ensure_schema(): void
{
    global $m;
    $db = $m->mysqli();

    $db->query("CREATE TABLE IF NOT EXISTS ep_menus (
      id INT UNSIGNED NOT NULL AUTO_INCREMENT,
      name VARCHAR(80) NOT NULL,
      slug VARCHAR(80) NOT NULL,
      description VARCHAR(200) NOT NULL DEFAULT '',
      created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      PRIMARY KEY (id),
      UNIQUE KEY slug_uq (slug)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $db->query("CREATE TABLE IF NOT EXISTS ep_menu_items (
      id INT UNSIGNED NOT NULL AUTO_INCREMENT,
      menu_id INT UNSIGNED NOT NULL DEFAULT 0,
      parent_id INT UNSIGNED NULL,
      label VARCHAR(80) NOT NULL,
      link_type VARCHAR(10) NOT NULL DEFAULT 'route',
      url VARCHAR(500) NOT NULL DEFAULT '',
      nav_key VARCHAR(40) NOT NULL DEFAULT '',
      open_new_tab TINYINT(1) NOT NULL DEFAULT 0,
      is_active TINYINT(1) NOT NULL DEFAULT 1,
      sort_order INT NOT NULL DEFAULT 0,
      updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
      created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      PRIMARY KEY (id),
      KEY menu_idx (menu_id, sort_order),
      KEY parent_idx (parent_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $has = static function (string $col) use ($db): bool {
        $r = $db->query("SHOW COLUMNS FROM ep_menu_items LIKE '" . $db->real_escape_string($col) . "'");
        return $r && $r->num_rows > 0;
    };

    // Upgrade the first (flat, "location") version of the table in place.
    if (!$has('menu_id')) {
        $db->query('ALTER TABLE ep_menu_items ADD COLUMN menu_id INT UNSIGNED NOT NULL DEFAULT 0 AFTER id');
    }
    if (!$has('parent_id')) {
        $db->query('ALTER TABLE ep_menu_items ADD COLUMN parent_id INT UNSIGNED NULL AFTER menu_id');
    }
    if (!$has('link_type')) {
        $db->query("ALTER TABLE ep_menu_items ADD COLUMN link_type VARCHAR(10) NOT NULL DEFAULT 'route' AFTER label");
    }

    foreach (ep_menu_defaults() as $slug => $d) {
        $m->where('slug', $slug);
        if (!$m->getOne('ep_menus')) {
            $m->insert('ep_menus', ['name' => $d['name'], 'slug' => $slug, 'description' => $d['description']]);
        }
    }

    if ($has('location')) {
        $map = ['header' => 'main', 'footer_product' => 'footer-product', 'footer_company' => 'footer-company', 'footer_support' => 'footer-support'];
        foreach ($map as $loc => $slug) {
            $m->where('slug', $slug);
            $mu = $m->getOne('ep_menus');
            if ($mu) {
                $db->query("UPDATE ep_menu_items SET menu_id = " . (int) $mu['id'] . " WHERE menu_id = 0 AND location = '" . $db->real_escape_string($loc) . "'");
            }
        }
        $db->query('ALTER TABLE ep_menu_items DROP COLUMN location');
    }

    // Empty install: copy the current hardcoded menu in.
    if ((int) $m->getValue('ep_menu_items', 'count(*)') === 0) {
        foreach (ep_menu_defaults() as $slug => $d) {
            $m->where('slug', $slug);
            $mu = $m->getOne('ep_menus');
            foreach ($d['items'] as $i => [$label, $url]) {
                $m->insert('ep_menu_items', [
                    'menu_id' => (int) $mu['id'], 'label' => $label, 'link_type' => 'route',
                    'url' => $url, 'is_active' => 1, 'sort_order' => $i + 1,
                ]);
            }
        }
    }
}
