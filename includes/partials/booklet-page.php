<?php
/**
 * Generic module-page renderer for the pages defined in includes/booklet-pages.php.
 * Usage from a page stub:  require __DIR__ . '/includes/partials/booklet-page.php';
 * (the stub sets $bookletScript = basename(__FILE__) first).
 */
require_once dirname(__DIR__) . '/cms.php';
require_once dirname(__DIR__) . '/booklet-pages.php';

$bp = ep_booklet_pages()[$bookletScript] ?? null;
if ($bp === null) {
    http_response_code(404);
    exit;
}

$pageTitle        = $bp['metaTitle'];
$pageDescription  = $bp['metaDesc'];
$canonicalUrl     = ep_feature_canonical($bookletScript);
$navActive        = 'features';
$useDemoModal     = true;
$extraStylesheets = ['css/shared.css', 'css/feature-detail.css', 'css/lead-toast.css'];
$extraBodyScripts = ['js/country-codes.js', 'js/lead-form.js', 'js/feature-detail.js'];
$epTrackPage      = $bp['slug'];

$moduleFaqs = array_map(static fn($f) => ['q' => $f[0], 'a' => $f[1]], $bp['faqs']);

$jsonLdSchema = json_encode([
    '@context' => 'https://schema.org',
    '@graph' => [
        [
            '@type' => 'BreadcrumbList',
            '@id' => $canonicalUrl . '#breadcrumb',
            'itemListElement' => [
                ['@type' => 'ListItem', 'position' => 1, 'name' => 'Home', 'item' => 'https://eduportal.pk/'],
                ['@type' => 'ListItem', 'position' => 2, 'name' => 'Features', 'item' => 'https://eduportal.pk/features.php'],
                ['@type' => 'ListItem', 'position' => 3, 'name' => $bp['name'], 'item' => $canonicalUrl],
            ],
        ],
        [
            '@type' => 'WebPage',
            '@id' => $canonicalUrl . '#webpage',
            'name' => $bp['metaTitle'],
            'description' => $bp['metaDesc'],
            'url' => $canonicalUrl,
            'isPartOf' => ['@id' => 'https://eduportal.pk/#website'],
        ],
    ],
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
$jsonLdSchema = ep_append_faq_schema($jsonLdSchema, $moduleFaqs, $canonicalUrl);

$extraHeadHtml = '  <meta property="og:type" content="website">' . "\n"
    . '  <meta property="og:title" content="' . ep_h($bp['metaTitle']) . '">' . "\n"
    . '  <meta property="og:description" content="' . ep_h($bp['metaDesc']) . '">' . "\n"
    . '  <meta property="og:image" content="assets/dashboard.png">';

require dirname(__DIR__) . '/head.php';
require dirname(__DIR__) . '/header.php';
?>

    <div class="container fd-breadcrumb">
      <nav aria-label="Breadcrumb">
        <ol>
          <li><a href="<?= ep_h(ep_url('index.php')) ?>">Home</a></li>
          <li><a href="<?= ep_h(ep_url('features.php')) ?>">Features</a></li>
          <li><span aria-current="page"><?= ep_h($bp['name']) ?></span></li>
        </ol>
      </nav>
    </div>

    <section class="fd-hero">
      <div class="container fd-hero-grid reveal-fd">
        <div>
          <span class="fd-hero-badge"><i data-lucide="<?= ep_h($bp['icon']) ?>" style="width:16px;height:16px"></i> School ERP Pakistan</span>
          <h1><?= ep_h($bp['h1']) ?></h1>
          <p class="fd-hero-lead"><?= ep_h($bp['lead']) ?></p>
          <div class="fd-hero-actions">
            <button type="button" class="btn btn-primary js-open-modal">Book a Demo</button>
            <a href="<?= ep_h(ep_url('contact.php')) ?>" class="btn btn-dark">Contact Sales</a>
          </div>
        </div>
        <div class="fd-hero-visual">
          <img src="<?= ep_h(ep_url('assets/dashboard.png')) ?>" alt="EduPortal <?= ep_h($bp['name']) ?>" width="640" height="400" loading="eager">
          <div class="fd-hero-stat">
            <span><?= ep_h(ep_site_metric('total_clients')) ?> schools trust EduPortal</span>
            <span>Full school ERP Pakistan</span>
          </div>
        </div>
      </div>
    </section>

    <section class="fd-ai-section" aria-labelledby="ai-overview">
      <div class="container">
        <div class="fd-section-header reveal-fd">
          <span class="section-label">Overview</span>
          <h2 id="ai-overview">About <?= ep_h($bp['name']) ?></h2>
        </div>
        <div class="fd-ai-grid">
          <?php foreach ($bp['overview'] as $o): ?>
          <article class="fd-ai-card reveal-fd">
            <h2><i data-lucide="help-circle"></i> <?= ep_h($o[0]) ?></h2>
            <p><?= ep_h($o[1]) ?></p>
          </article>
          <?php endforeach; ?>
        </div>
      </div>
    </section>

    <section class="fd-section fd-section--alt" aria-labelledby="benefits-heading">
      <div class="container">
        <div class="fd-section-header reveal-fd">
          <span class="section-label">Key Benefits</span>
          <h2 id="benefits-heading">Why schools choose EduPortal <?= ep_h($bp['name']) ?></h2>
        </div>
        <div class="fd-benefits-grid">
          <?php foreach ($bp['benefits'] as $b): ?>
          <article class="fd-benefit-card reveal-fd">
            <div class="fd-benefit-icon"><i data-lucide="<?= ep_h($b[0]) ?>"></i></div>
            <h3><?= ep_h($b[1]) ?></h3>
            <p><?= ep_h($b[2]) ?></p>
          </article>
          <?php endforeach; ?>
        </div>
      </div>
    </section>

    <section class="fd-section" aria-labelledby="breakdown-heading">
      <div class="container">
        <div class="fd-section-header reveal-fd">
          <span class="section-label">What's Included</span>
          <h2 id="breakdown-heading">Capabilities at a glance</h2>
        </div>
        <div class="fd-breakdown-grid">
          <?php foreach ($bp['capabilities'] as $c): ?>
          <article class="fd-breakdown-item reveal-fd">
            <div class="fd-breakdown-icon"><i data-lucide="<?= ep_h($c[0]) ?>"></i></div>
            <div>
              <h3><?= ep_h($c[1]) ?></h3>
              <p><?= ep_h($c[2]) ?></p>
            </div>
          </article>
          <?php endforeach; ?>
        </div>
      </div>
    </section>

    <section class="fd-section fd-section--alt" aria-labelledby="faq-heading">
      <div class="container">
        <div class="fd-section-header reveal-fd">
          <span class="section-label">FAQ</span>
          <h2 id="faq-heading"><?= ep_h($bp['name']) ?> — frequently asked questions</h2>
        </div>
        <div class="fd-faq-list">
          <?php ep_render_faq_accordion($moduleFaqs); ?>
        </div>
      </div>
    </section>

    <?php
    $ctaLabel     = 'Get Started';
    $ctaHeading   = 'See ' . $bp['name'] . ' in action';
    $ctaText      = 'Book a personalized demo and see how EduPortal school ERP fits your institution.';
    $ctaPrimary   = 'demo';
    $ctaSecondary = ['href' => ep_url('contact.php'), 'label' => 'Contact Sales'];
    require dirname(__DIR__) . '/partials/cta-band.php';
    ?>

    <section class="fd-related">
      <div class="container reveal-fd">
        <div class="fd-section-header" style="margin-bottom:0">
          <span class="section-label">Related Features</span>
          <h2>Explore more EduPortal modules</h2>
        </div>
        <div class="fd-related-links"><?php foreach ($bp['related'] as $r): ?><a href="<?= ep_h(ep_feature_url($r)) ?>"><?= ep_h(ucwords(str_replace('-', ' ', preg_replace('/\.php$/', '', $r)))) ?></a>
<?php endforeach; ?></div>
      </div>
    </section>
<?php require dirname(__DIR__) . '/partials/demo-modal.php'; ?>
<?php require dirname(__DIR__) . '/footer.php'; ?>
