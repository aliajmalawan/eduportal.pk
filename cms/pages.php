<?php
/**
 * Admin — All Pages.
 *
 * One directory of every manageable page on the public site, each card
 * linking straight to its own admin screen. Home Page is first and is the
 * only one that is fully consolidated into a single admin page (see
 * cms/home-page.php and its own doc-comment) — every other entry here
 * still links to its existing, unmodified admin screen; this page only
 * gives them one shared front door.
 *
 * No single permission gates the whole directory — cms_require_auth()
 * only — and each card is shown only to a user who can actually use it,
 * same rule the sidebar itself already applies per link.
 */
require_once __DIR__ . '/includes/layout.php';

$pages = [
    [
        'title' => 'Home Page',
        'url' => 'home-page.php',
        'perm' => 'home_sections.manage',
        'desc' => 'Every CMS-editable section of the public homepage — showcase tabs, the module ecosystem ring, Why-Choose & Mobile-Perks cards, AI cards, the multi-campus panel and the analytics KPI strip — in one place.',
        'badge' => 'Fully editable',
    ],
    [
        'title' => 'Features Page',
        'url' => 'features-page.php',
        'perm' => 'features.manage',
        'desc' => 'Backs the public /features.php — its heading, categories, blocks and images.',
    ],
    [
        'title' => 'FAQs',
        'url' => 'faqs.php',
        'perm' => 'faqs.manage',
        'desc' => 'Powers /faqs.php, its category tabs, the homepage preview and FAQPage schema.',
    ],
    [
        'title' => 'Documentation',
        'url' => 'docs.php',
        'perm' => 'docs.manage',
        'desc' => 'Public step-by-step guides at /docs.',
    ],
    [
        'title' => 'Careers',
        'url' => 'careers.php',
        'perm' => 'careers.manage',
        'desc' => 'Job listings published on the public careers page.',
    ],
    [
        'title' => 'Contact Details',
        'url' => 'contact-items.php',
        'perm' => 'contact.manage',
        'desc' => 'Phone numbers, addresses and emails shown across the public site and in the footer.',
    ],
];

$visible = array_values(array_filter($pages, static fn(array $p): bool => cms_can($p['perm'])));

cms_page_start('All Pages', 'home_sections.manage', null, false, 'Every page-like area of the site, one card each');
?>
<style>
.ep-page-tile { transition: box-shadow .15s ease, transform .15s ease; }
.ep-page-tile:hover { box-shadow: 0 .5rem 1.5rem rgba(0,0,0,.08) !important; transform: translateY(-2px); }
</style>

<?php if (!$visible): ?>
<div class="text-muted">No pages are available to your role yet.</div>
<?php else: ?>
<div class="row g-4">
  <?php foreach ($visible as $p): ?>
  <div class="col-md-6 col-lg-4">
    <a href="<?= ep_h($p['url']) ?>" class="card ep-card shadow-sm border-0 h-100 text-decoration-none text-reset ep-page-tile">
      <div class="card-body p-4">
        <div class="d-flex justify-content-between align-items-start mb-2">
          <h5 class="fw-semibold mb-0"><?= ep_h($p['title']) ?></h5>
          <?php if (!empty($p['badge'])): ?>
          <span class="badge bg-success-subtle text-success"><?= ep_h($p['badge']) ?></span>
          <?php endif; ?>
        </div>
        <p class="text-muted small mb-0"><?= ep_h($p['desc']) ?></p>
      </div>
    </a>
  </div>
  <?php endforeach; ?>
</div>
<?php endif; ?>

<?php cms_page_end(); ?>
