<?php
require_once __DIR__ . '/includes/cms.php';
$useDemoModal = true;

$slug = isset($_GET['slug']) ? trim((string) $_GET['slug']) : '';
$blog = $slug ? ep_get_blog_by_slug($slug) : null;

if (!$blog) {
    http_response_code(404);
    header('Content-Type: text/html; charset=UTF-8');
    echo '<!DOCTYPE html><html><head><title>Not found</title></head><body><h1>Blog post not found</h1><p><a href="' . ep_h(ep_url('blog.php')) . '">Back to blog</a></p></body></html>';
    exit;
}

$navActive = 'blog';
$related = ep_get_blogs(3, (int) $blog['id']);
// SEO alt text stored by AI Blog Automation (falls back to the title for every other post).
$heroAlt = (string) $blog['title'];
try {
    $altRow = $m->rawQuery('SELECT image_alt FROM ep_ai_blog_jobs WHERE blog_id = ? AND image_alt IS NOT NULL AND image_alt <> \'\' ORDER BY id DESC LIMIT 1', [(int) $blog['id']]);
    if ($altRow) {
        $heroAlt = (string) $altRow[0]['image_alt'];
    }
} catch (Throwable $e) {
}
$pageTitle = $blog['meta_title'] ?: ($blog['title'] . ' — EduPortal Blog');
$pageDescription = $blog['meta_description'] ?: $blog['excerpt'];
$canonicalUrl = trim((string) ($blog['canonical_url'] ?? '')) !== '' ? trim((string) $blog['canonical_url']) : ep_canonical_url();

// Article structured data + cover image for sharing (applies to every post).
$ogImage = trim((string) ($blog['featured_image'] ?? '')) !== '' ? trim((string) $blog['featured_image']) : 'assets/og-share.jpg';
$ogImageAbs = preg_match('#^https?://#i', $ogImage) ? $ogImage : 'https://eduportal.pk/' . ltrim($ogImage, '/');
$extraHeadHtml = '  <meta property="og:type" content="article">';
if (trim((string) ($blog['meta_keywords'] ?? '')) !== '') {
    $extraHeadHtml .= "\n" . '  <meta name="keywords" content="' . ep_h((string) $blog['meta_keywords']) . '">';
}
$jsonLdSchema = json_encode([
    '@context' => 'https://schema.org',
    '@type' => 'BlogPosting',
    'headline' => mb_substr((string) $blog['title'], 0, 110),
    'description' => (string) $pageDescription,
    'image' => [$ogImageAbs],
    'datePublished' => !empty($blog['published_at']) ? date('c', strtotime((string) $blog['published_at'])) : null,
    'dateModified' => !empty($blog['updated_at']) ? date('c', strtotime((string) $blog['updated_at'])) : null,
    'author' => ['@type' => 'Organization', 'name' => (string) ($blog['author_name'] ?: 'EduPortal Team')],
    'publisher' => ['@type' => 'Organization', 'name' => 'EduPortal', 'logo' => ['@type' => 'ImageObject', 'url' => 'https://eduportal.pk/assets/logo.jpg']],
    'mainEntityOfPage' => ['@type' => 'WebPage', '@id' => $canonicalUrl],
    'articleSection' => (string) ($blog['category'] ?? ''),
], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);
$extraStylesheets = ['css/shared.css', 'css/blog-post.css'];
$bodyClass = 'blog-post';

require __DIR__ . '/includes/head.php';
require __DIR__ . '/includes/header.php';
?>

  <main class="blog-post">
    <div class="container">
      <a href="<?= ep_h(ep_url('blog.php')) ?>" class="blog-back"><i data-lucide="arrow-left"></i> Back to Blog</a>

      <header class="blog-post-header">
        <?php if (!empty($blog['category'])): ?><span class="blog-tag"><?= ep_h($blog['category']) ?></span><?php endif; ?>
        <h1><?= ep_h($blog['title']) ?></h1>
        <div class="blog-post-meta">
          <span><?= ep_h(ep_format_date($blog['published_at'])) ?></span>
          <?php if ($blog['read_time_minutes']): ?><span><?= (int) $blog['read_time_minutes'] ?> min read</span><?php endif; ?>
          <span>By <?= ep_h($blog['author_name']) ?></span>
        </div>
      </header>

      <?php if (!empty($blog['featured_image']) && ($blog['thumb_type'] ?? '') === 'image'): ?>
      <div class="blog-post-hero">
        <img src="<?= ep_h(ep_asset($blog['featured_image'])) ?>" alt="<?= ep_h($heroAlt) ?>" fetchpriority="high" decoding="async">
      </div>
      <?php elseif (!empty($blog['thumb_gradient_class'])): ?>
      <div class="blog-post-hero <?= ep_h($blog['thumb_gradient_class']) ?>"></div>
      <?php endif; ?>

      <article class="blog-post-content" id="blogArticle">
        <?= $blog['content'] ?>
      </article>
      <script>
        (function () {
          var article = document.getElementById('blogArticle');
          if (!article) return;
          article.querySelectorAll('table').forEach(function (tbl) {
            if (tbl.parentElement.classList.contains('table-wrap')) return;
            var wrap = document.createElement('div');
            wrap.className = 'table-wrap';
            tbl.parentNode.insertBefore(wrap, tbl);
            wrap.appendChild(tbl);
          });
        })();
      </script>

      <div class="blog-post-cta">
        <h3>See EduPortal in action</h3>
        <p>Discover how AI-driven school ERP can simplify your daily operations.</p>
        <button type="button" class="btn btn-primary js-open-modal">Book a Demo</button>
      </div>

      <?php if ($related): ?>
      <section class="blog-related" aria-labelledby="related-heading">
        <h2 id="related-heading">More from the blog</h2>
        <div class="blog-related-grid">
          <?php foreach ($related as $rel):
            $relUrl = ep_blog_post_url($rel);
          ?>
          <a href="<?= ep_h($relUrl) ?>" class="blog-related-card">
            <?php if (!empty($rel['featured_image']) && ($rel['thumb_type'] ?? '') === 'image'): ?>
            <div class="blog-related-thumb"><img src="<?= ep_h(ep_asset($rel['featured_image'])) ?>" alt="" loading="lazy" decoding="async"></div>
            <?php else: ?>
            <div class="blog-related-thumb <?= ep_h($rel['thumb_gradient_class'] ?? '') ?>">
              <i data-lucide="<?= ep_h($rel['thumb_icon'] ?? 'sparkles') ?>"></i>
            </div>
            <?php endif; ?>
            <div class="blog-related-body">
              <?php if (!empty($rel['category'])): ?><span class="blog-related-tag"><?= ep_h($rel['category']) ?></span><?php endif; ?>
              <h3><?= ep_h($rel['title']) ?></h3>
              <p><?= ep_h($rel['excerpt']) ?></p>
            </div>
          </a>
          <?php endforeach; ?>
        </div>
      </section>
      <?php endif; ?>
    </div>
  </main>

<?php
$epTrackPage = 'blog:' . ($blog['slug'] ?? 'unknown');
require __DIR__ . '/includes/partials/demo-modal.php';
require __DIR__ . '/includes/footer.php';
