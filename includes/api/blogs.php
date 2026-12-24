<?php
/**
 * REST API v1 — Blogs (table: ep_blogs).
 *
 *   GET    /blogs                    list / search / filter  (?status=published for live articles)
 *   GET    /blogs/published          shortcut for ?status=published
 *   GET    /blogs/categories         categories with article counts
 *   GET    /blogs/{id}               fetch one (includes full HTML content)
 *   GET    /blogs/slug/{slug}        fetch one by slug
 *   POST   /blogs                    create
 *   PATCH  /blogs/{id}               update (PUT is an alias)
 *   DELETE /blogs/{id}               archive; ?permanent=true removes the row
 *   POST   /blogs/{id}/publish       publish now (or at published_at)
 *   POST   /blogs/{id}/unpublish     back to draft
 */

function api_blogs_routes(): array
{
    return [
        ['GET',    '/blogs',                  'blogs', 'read',   'api_blogs_list'],
        ['GET',    '/blogs/published',        'blogs', 'read',   'api_blogs_list_published'],
        ['GET',    '/blogs/categories',       'blogs', 'read',   'api_blogs_categories'],
        ['GET',    '/blogs/slug/{slug}',      'blogs', 'read',   'api_blogs_get_by_slug'],
        ['POST',   '/blogs',                  'blogs', 'create', 'api_blogs_create'],
        ['GET',    '/blogs/{id}',             'blogs', 'read',   'api_blogs_get'],
        ['PATCH',  '/blogs/{id}',             'blogs', 'update', 'api_blogs_update'],
        ['PUT',    '/blogs/{id}',             'blogs', 'update', 'api_blogs_update'],
        ['DELETE', '/blogs/{id}',             'blogs', 'delete', 'api_blogs_delete'],
        ['POST',   '/blogs/{id}/publish',     'blogs', 'update', 'api_blogs_publish'],
        ['POST',   '/blogs/{id}/unpublish',   'blogs', 'update', 'api_blogs_unpublish'],
    ];
}

function api_blog_statuses(): array
{
    return ['draft', 'published', 'archived'];
}

function api_blog_format(array $r, bool $withContent): array
{
    $out = [
        'id' => (int) $r['id'],
        'slug' => $r['slug'],
        'title' => $r['title'],
        'excerpt' => $r['excerpt'],
        'category' => $r['category'],
        'author_name' => $r['author_name'],
        'read_time_minutes' => $r['read_time_minutes'] === null ? null : (int) $r['read_time_minutes'],
        'featured_image' => $r['featured_image'],
        'blog_thumbnail' => $r['blog_thumbnail'],
        'meta_title' => $r['meta_title'],
        'meta_description' => $r['meta_description'],
        'meta_keywords' => $r['meta_keywords'],
        'canonical_url' => $r['canonical_url'],
        'status' => $r['status'],
        'is_featured' => (int) $r['is_featured'] === 1,
        'url' => ep_blog_post_url($r),
        'published_at' => api_iso($r['published_at']),
        'created_at' => api_iso($r['created_at']),
        'updated_at' => api_iso($r['updated_at']),
    ];
    if ($withContent) {
        $out['content'] = $r['content'];
    }
    return $out;
}

function api_blog_fetch(int $id): array
{
    global $m;
    $rows = $m->rawQuery('SELECT * FROM ep_blogs WHERE id = ? LIMIT 1', [$id]);
    if (!$rows) {
        api_error(404, 'blog_not_found', 'Blog not found.');
    }
    return $rows[0];
}

function api_blogs_list_published(array $p): void
{
    $_GET['status'] = 'published';
    api_blogs_list($p);
}

function api_blogs_list(array $p): void
{
    $where = [];
    $params = [];
    $status = api_q_enum_list('status', api_blog_statuses(), true);
    if ($status) {
        $where[] = 'status IN (' . implode(',', array_fill(0, count($status), '?')) . ')';
        $params = array_merge($params, $status);
    }
    if (($v = api_q('category', 80)) !== '') {
        $where[] = 'category = ?';
        $params[] = $v;
    }
    if (isset($_GET['featured']) && $_GET['featured'] !== '') {
        $where[] = 'is_featured = ?';
        $params[] = api_q_bool('featured') ? 1 : 0;
    }
    if (($q = api_q('q')) !== '') {
        $like = api_like($q);
        $where[] = '(title LIKE ? OR excerpt LIKE ? OR content LIKE ? OR meta_keywords LIKE ?)';
        array_push($params, $like, $like, $like, $like);
    }
    if (($v = api_q_date('published_from')) !== '') {
        $where[] = 'published_at >= ?';
        $params[] = $v . ' 00:00:00';
    }
    if (($v = api_q_date('published_to')) !== '') {
        $where[] = 'published_at <= ?';
        $params[] = $v . ' 23:59:59';
    }
    if (($v = api_q_date('created_from')) !== '') {
        $where[] = 'created_at >= ?';
        $params[] = $v . ' 00:00:00';
    }
    if (($v = api_q_date('created_to')) !== '') {
        $where[] = 'created_at <= ?';
        $params[] = $v . ' 23:59:59';
    }

    $withContent = api_q_bool('include_content');
    $cols = 'id, slug, title, excerpt, category, author_name, read_time_minutes, featured_image, blog_thumbnail, meta_title, meta_description, meta_keywords, canonical_url, status, is_featured, published_at, created_at, updated_at'
        . ($withContent ? ', content' : '');
    api_list(
        $cols,
        'ep_blogs',
        $where,
        $params,
        ['created_at' => 'created_at', 'updated_at' => 'updated_at', 'published_at' => 'published_at', 'title' => 'title'],
        'created_at',
        'desc',
        function (array $r) use ($withContent) {
            return api_blog_format($r, $withContent);
        }
    );
}

function api_blogs_categories(array $p): void
{
    global $m;
    $rows = $m->rawQuery("SELECT category, COUNT(*) AS total, SUM(status = 'published') AS published FROM ep_blogs WHERE category IS NOT NULL AND category <> '' GROUP BY category ORDER BY category");
    $out = [];
    foreach ((array) $rows as $r) {
        $out[] = ['category' => $r['category'], 'total' => (int) $r['total'], 'published' => (int) $r['published']];
    }
    api_ok($out);
}

function api_blogs_get(array $p): void
{
    api_ok(api_blog_format(api_blog_fetch((int) $p[0]), true));
}

function api_blogs_get_by_slug(array $p): void
{
    global $m;
    $rows = $m->rawQuery('SELECT * FROM ep_blogs WHERE slug = ? LIMIT 1', [(string) $p[0]]);
    if (!$rows) {
        api_error(404, 'blog_not_found', 'Blog not found.');
    }
    api_ok(api_blog_format($rows[0], true));
}

/** A featured_image / thumbnail value: an https URL or a relative asset path — never a traversal. */
function api_blog_check_image(string $field, $v): void
{
    if ($v === null || $v === '') {
        return;
    }
    $ok = preg_match('#^https://[^\s]+$#i', $v)
        || (preg_match('#^(uploads|assets)/[A-Za-z0-9._/-]+$#', $v) && strpos($v, '..') === false);
    if (!$ok) {
        api_error(422, 'validation_failed', 'One or more fields are invalid.', [
            'fields' => [$field => 'Must be an https URL or a path under uploads/ or assets/.'],
        ]);
    }
}

function api_blog_spec(): array
{
    return [
        'title' => ['type' => 'string', 'max' => 255, 'required' => true],
        'content' => ['type' => 'text', 'max' => 400000, 'required' => true],
        'slug' => ['type' => 'string', 'max' => 160],
        'excerpt' => ['type' => 'text', 'max' => 2000, 'nullable' => true],
        'category' => ['type' => 'string', 'max' => 80, 'nullable' => true],
        'author_name' => ['type' => 'string', 'max' => 120],
        'featured_image' => ['type' => 'string', 'max' => 500, 'nullable' => true],
        'blog_thumbnail' => ['type' => 'string', 'max' => 200, 'nullable' => true],
        'meta_title' => ['type' => 'string', 'max' => 255, 'nullable' => true],
        'meta_description' => ['type' => 'string', 'max' => 500, 'nullable' => true],
        'meta_keywords' => ['type' => 'string', 'max' => 500, 'nullable' => true],
        'canonical_url' => ['type' => 'url', 'max' => 500, 'nullable' => true],
        'status' => ['type' => 'enum', 'enum' => api_blog_statuses()],
        'is_featured' => ['type' => 'bool'],
        'published_at' => ['type' => 'datetime', 'nullable' => true],
    ];
}

function api_blog_read_minutes(string $html): int
{
    $plain = trim(strip_tags($html));
    return $plain === '' ? 1 : max(1, (int) ceil(str_word_count($plain) / 200));
}

function api_blogs_create(array $p): void
{
    global $m;
    $in = api_validate(api_body(), api_blog_spec(), false);
    api_blog_check_image('featured_image', $in['featured_image'] ?? null);
    api_blog_check_image('blog_thumbnail', $in['blog_thumbnail'] ?? null);

    if (isset($in['slug']) && $in['slug'] !== '') {
        $slug = api_slugify($in['slug']);
        if ($slug === '') {
            api_error(422, 'validation_failed', 'One or more fields are invalid.', ['fields' => ['slug' => 'Must contain letters or digits.']]);
        }
        if ($m->rawQuery('SELECT id FROM ep_blogs WHERE slug = ? LIMIT 1', [$slug])) {
            api_error(409, 'slug_taken', 'A blog with this slug already exists.');
        }
    } else {
        $slug = api_unique_slug('ep_blogs', $in['title'], 160);
    }

    $content = api_clean_html($in['content']);
    $excerpt = (string) ($in['excerpt'] ?? '');
    $status = $in['status'] ?? 'draft';
    $image = (string) ($in['featured_image'] ?? '');

    $publishedAt = $in['published_at'] ?? null;
    if ($status === 'published' && !$publishedAt) {
        $publishedAt = api_now();
    }
    if ($status !== 'published' && !array_key_exists('published_at', $in)) {
        $publishedAt = null;
    }

    $row = [
        'slug' => $slug,
        'title' => $in['title'],
        'excerpt' => $excerpt,
        'content' => $content,
        'category' => $in['category'] ?? '',
        'author_name' => $in['author_name'] ?? 'EduPortal Team',
        'read_time_minutes' => api_blog_read_minutes($content),
        'featured_image' => $image,
        'blog_thumbnail' => $in['blog_thumbnail'] ?? '',
        'thumb_type' => $image !== '' ? 'image' : 'gradient',
        'thumb_icon' => 'sparkles',
        'thumb_gradient_class' => '',
        'meta_title' => $in['meta_title'] ?? $in['title'],
        'meta_description' => $in['meta_description'] ?? ($excerpt !== '' ? $excerpt : mb_substr(trim(strip_tags($content)), 0, 160)),
        'meta_keywords' => $in['meta_keywords'] ?? null,
        'canonical_url' => $in['canonical_url'] ?? null,
        'status' => $status,
        'is_featured' => $in['is_featured'] ?? 0,
        'published_at' => $publishedAt,
    ];
    $id = $m->insert('ep_blogs', $row);
    if (!$id) {
        api_error(500, 'create_failed', 'The blog could not be created.');
    }
    ep_webhook_emit('blog.created', (int) $id);
    if ($status === 'published') {
        ep_webhook_emit('blog.published', (int) $id);
    }
    header('Location: ' . api_self_url('/blogs/' . (int) $id));
    api_ok(api_blog_format(api_blog_fetch((int) $id), true), [], 201);
}

function api_blogs_update(array $p): void
{
    global $m;
    $id = (int) $p[0];
    $cur = api_blog_fetch($id);
    $in = api_validate(api_body(), api_blog_spec(), true);
    if (!$in) {
        api_error(422, 'validation_failed', 'Provide at least one field to update.');
    }
    foreach (['title', 'content'] as $f) {
        if (array_key_exists($f, $in) && $in[$f] === '') {
            api_error(422, 'validation_failed', 'One or more fields are invalid.', ['fields' => [$f => 'This field cannot be empty.']]);
        }
    }
    if (array_key_exists('featured_image', $in)) {
        api_blog_check_image('featured_image', $in['featured_image']);
    }
    if (array_key_exists('blog_thumbnail', $in)) {
        api_blog_check_image('blog_thumbnail', $in['blog_thumbnail']);
    }

    $upd = $in;
    if (isset($in['slug'])) {
        $slug = api_slugify($in['slug']);
        if ($slug === '') {
            api_error(422, 'validation_failed', 'One or more fields are invalid.', ['fields' => ['slug' => 'Must contain letters or digits.']]);
        }
        if ($m->rawQuery('SELECT id FROM ep_blogs WHERE slug = ? AND id <> ? LIMIT 1', [$slug, $id])) {
            api_error(409, 'slug_taken', 'A blog with this slug already exists.');
        }
        $upd['slug'] = $slug;
    }
    if (isset($in['content'])) {
        $upd['content'] = api_clean_html($in['content']);
        $upd['read_time_minutes'] = api_blog_read_minutes($upd['content']);
    }
    foreach (['excerpt', 'category', 'featured_image', 'blog_thumbnail'] as $f) {
        if (array_key_exists($f, $upd) && $upd[$f] === null) {
            $upd[$f] = '';
        }
    }
    if (array_key_exists('featured_image', $upd)) {
        $upd['thumb_type'] = $upd['featured_image'] !== '' ? 'image' : 'gradient';
    }
    if (isset($in['status'])) {
        if ($in['status'] === 'published' && empty($cur['published_at']) && empty($in['published_at'])) {
            $upd['published_at'] = api_now();
        }
    }
    $m->where('id', $id);
    $m->update('ep_blogs', $upd);
    ep_webhook_emit('blog.updated', $id);
    if (isset($in['status']) && $in['status'] === 'published' && $cur['status'] !== 'published') {
        ep_webhook_emit('blog.published', $id);
    }
    api_ok(api_blog_format(api_blog_fetch($id), true));
}

function api_blogs_publish(array $p): void
{
    global $m;
    $id = (int) $p[0];
    $cur = api_blog_fetch($id);
    $at = !empty($cur['published_at']) ? $cur['published_at'] : api_now();
    $m->where('id', $id);
    $m->update('ep_blogs', ['status' => 'published', 'published_at' => $at]);
    if ($cur['status'] !== 'published') {
        ep_webhook_emit('blog.published', $id);
    }
    ep_webhook_emit('blog.updated', $id);
    api_ok(api_blog_format(api_blog_fetch($id), true));
}

function api_blogs_unpublish(array $p): void
{
    global $m;
    $id = (int) $p[0];
    api_blog_fetch($id);
    $m->where('id', $id);
    $m->update('ep_blogs', ['status' => 'draft']);
    ep_webhook_emit('blog.updated', $id);
    api_ok(api_blog_format(api_blog_fetch($id), true));
}

function api_blogs_delete(array $p): void
{
    global $m;
    $id = (int) $p[0];
    api_blog_fetch($id);
    if (api_q_bool('permanent')) {
        $snap = ep_webhook_build_data('blog.updated', $id);
        $m->where('id', $id);
        $m->delete('ep_blogs');
        if ($snap) {
            ep_webhook_emit('blog.deleted', $id, $snap);
        }
        api_no_content();
    }
    $m->where('id', $id);
    $m->update('ep_blogs', ['status' => 'archived']);
    ep_webhook_emit('blog.updated', $id);
    api_ok(api_blog_format(api_blog_fetch($id), false));
}
