<?php
/**
 * The /features.php page's content, from the database.
 *
 * The page used to be 23 blocks of hardcoded markup. ep_features and
 * ep_feature_categories already existed with almost exactly the right shape
 * -- they had simply never been wired to anything -- so this reads them and
 * hands the page one structure to loop over.
 *
 * Everything an editor can change lives in those two tables plus six
 * ep_site_settings keys for the page's own heading and its closing panel.
 * Nothing on the page is markup any more except the markup itself.
 */

/**
 * Every active category with its published features, in display order.
 *
 * Falls back to includes/features-page-defaults.php when the table is empty.
 * That matters on a deploy where the code has landed but the migration has
 * not been run yet: without it the public page would render four empty
 * sections. The defaults are generated from the same extraction as the seed,
 * so they say the same thing, and once there are rows they are never read.
 *
 * @return array<int, array{slug:string,label:string,title:string,description:string,features:array}>
 */
function ep_features_page_categories(): array
{
    static $cache = null;
    if ($cache !== null) {
        return $cache;
    }

    $cache = [];
    $rows = [];
    $feats = [];

    try {
        global $m;
        if ($m instanceof MysqliDb) {
            $m->where('is_active', 1);
            $m->orderBy('sort_order', 'ASC');
            $m->orderBy('id', 'ASC');
            $rows = $m->get('ep_feature_categories') ?: [];

            $m->where('show_on_features_page', 1);
            $m->where('status', 'published');
            $m->orderBy('sort_order', 'ASC');
            $m->orderBy('id', 'ASC');
            $feats = $m->get('ep_features') ?: [];
        }
    } catch (Throwable $e) {
        // A features page that 500s because the database hiccuped is worse
        // than one showing the copy it shipped with.
        $rows = [];
        $feats = [];
    }

    if (!$rows || !$feats) {
        $defaults = require __DIR__ . '/features-page-defaults.php';
        $cache = $defaults['categories'];
        return $cache;
    }

    $byCat = [];
    foreach ($feats as $f) {
        $byCat[(int) ($f['category_id'] ?? 0)][] = $f;
    }

    foreach ($rows as $c) {
        $id = (int) $c['id'];
        // A category with nothing published in it is a heading over empty
        // space, so it does not render at all.
        if (empty($byCat[$id])) {
            continue;
        }
        $cache[] = [
            'slug' => (string) $c['slug'],
            'label' => (string) ($c['label'] ?? ''),
            'title' => (string) $c['title'],
            'description' => (string) ($c['description'] ?? ''),
            'features' => $byCat[$id],
        ];
    }

    if (!$cache) {
        $defaults = require __DIR__ . '/features-page-defaults.php';
        $cache = $defaults['categories'];
    }

    return $cache;
}

/**
 * One piece of the page's own copy -- its heading, or the closing panel.
 *
 * ep_copy() already reads ep_site_settings with a default; this only adds the
 * defaults file as the source of that default, so the fallback copy lives in
 * one place rather than being repeated in the template.
 */
function ep_features_page_copy(string $key): string
{
    static $defaults = null;
    if ($defaults === null) {
        $defaults = require __DIR__ . '/features-page-defaults.php';
    }

    [$group, $field] = explode('.', $key, 2) + [1 => ''];
    $fallback = (string) ($defaults[$group][$field] ?? '');

    return function_exists('ep_copy')
        ? (string) ep_copy('features_' . $group . '_' . $field, $fallback)
        : $fallback;
}

/**
 * The classes and the inline transform for one feature's visual.
 *
 * Four of the six images on this page are crops of one composite dashboard,
 * positioned with a CSS transform. That transform belongs to those specific
 * files, so it is stored per feature and simply not written for anything an
 * editor uploads later -- an uploaded image is its own picture and renders
 * whole.
 *
 * @return array{classes:string, style:string, is_image:bool}
 */
function ep_feature_visual(array $f): array
{
    $img = trim((string) ($f['hero_image'] ?? ''));
    $style = (string) ($f['visual_style'] ?? 'image');
    $crop = trim((string) ($f['hero_crop'] ?? ''));

    if ($img === '') {
        return [
            'classes' => 'feat-showcase feat-showcase--' . preg_replace('/[^a-z]/', '', $style ?: 'blue'),
            'style' => '',
            'is_image' => false,
        ];
    }

    $classes = 'feat-showcase ' . ($crop !== '' ? 'feat-showcase--crop' : 'feat-showcase--img');
    if (!empty($f['hero_wide'])) {
        $classes .= ' feat-showcase--wide';
    }

    return ['classes' => $classes, 'style' => $crop, 'is_image' => true];
}
