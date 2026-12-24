<?php
require_once __DIR__ . '/includes/cms.php';
require_once __DIR__ . '/includes/features-page.php';

$pageTitle        = 'All School ERP Features — Fees, Exams, Attendance | EduPortal';
$pageDescription  = 'Explore 22+ EduPortal features: student records, digital attendance, fee management, exams, parent mobile app, finance, hostel and multi-campus ERP.';
$canonicalUrl     = ep_canonical_url();
$navActive        = 'features';
// On: this page lists every module, so it is where a visitor is most likely
// to be ready to ask for a demo. With it off, the nav's "Book a Demo" fell
// back to a plain link to the homepage and this page could not convert.
$useDemoModal     = true;
$extraStylesheets = ['css/shared.css'];
$epTrackPage      = 'features';
$inlineStyles     = '
    .nav-links a.active { font-weight: 600; color: var(--color-text); }

    .social-links { display: flex; gap: 0.75rem; }
    .social-links a {
      display: flex;
      align-items: center;
      justify-content: center;
      width: 36px;
      height: 36px;
      border-radius: 50%;
      border: 1px solid var(--color-border);
      color: var(--color-text-muted);
      transition: color var(--transition), border-color var(--transition);
    }
    .social-links a:hover { color: var(--color-primary); border-color: var(--color-primary); }
    .footer-contact li {
      display: flex;
      gap: 0.5rem;
      font-size: 0.875rem;
      color: var(--color-text-muted);
    }
    /* Category sections */
    .feat-category { padding: 2rem 0 1rem; }
    /* The hairline under the hero had 112px above it and 32px below,
       which read as the rule belonging to the content rather than
       closing the hero. Evened out: 80 above, 64 below.

       Selected as the category next to the hero, not :first-of-type --
       of-type counts tags, and the first <section> on this page is the
       hero, so :first-of-type matched nothing at all. */
    .feat-hero + .feat-category { padding-top: 4rem; }
    .feat-category:nth-child(even) { background: var(--color-bg-alt); }
    /* Individual feature blocks */
    .feat-block {
      display: grid;
      grid-template-columns: 1fr;
      gap: 2rem;
      align-items: center;
      padding: 2.75rem 0;
      border-bottom: 1px solid var(--color-border);
    }
    .feat-category .feat-block:last-child { border-bottom: none; }
    @media (min-width: 992px) {
      .feat-block {
        grid-template-columns: 1fr 1fr;
        gap: 3.5rem;
        padding: 3.25rem 0;
      }
      .feat-block--right .feat-visual { order: 2; }
      .feat-block--right .feat-content { order: 1; text-align: right; }
    }

    .feat-visual {
      display: flex;
      justify-content: center;
      align-items: stretch;
      width: 100%;
    }
    .feat-showcase {
      position: relative;
      width: 100%;
      max-width: 520px;
      min-height: 300px;
      border-radius: 24px;
      overflow: hidden;
      box-shadow: 0 20px 50px rgba(15,23,42,.12);
      border: 1px solid rgba(255,255,255,.6);
      display: flex;
      flex-direction: column;
      justify-content: flex-end;
      padding: 1.75rem;
      transition: transform var(--transition), box-shadow var(--transition);
    }
    .feat-block:hover .feat-showcase {
      transform: translateY(-6px);
      box-shadow: 0 28px 60px rgba(15,23,42,.16);
    }
    .feat-showcase-bg {
      position: absolute;
      inset: 0;
      z-index: 0;
    }
    .feat-showcase-bg::after {
      content: "";
      position: absolute;
      width: 200px;
      height: 200px;
      border-radius: 50%;
      background: rgba(255,255,255,.15);
      top: -60px;
      right: -40px;
    }
    .feat-showcase-icon {
      position: absolute;
      top: 1.5rem;
      left: 1.5rem;
      width: 56px;
      height: 56px;
      border-radius: 16px;
      background: rgba(255,255,255,.92);
      display: flex;
      align-items: center;
      justify-content: center;
      box-shadow: 0 8px 24px rgba(0,0,0,.08);
      z-index: 2;
    }
    .feat-showcase-icon i { width: 28px; height: 28px; }
    .feat-showcase-mock {
      position: relative;
      z-index: 1;
      background: rgba(255,255,255,.94);
      backdrop-filter: blur(8px);
      border-radius: 14px;
      padding: 1rem 1.15rem;
      box-shadow: 0 4px 20px rgba(0,0,0,.06);
    }
    .feat-showcase-mock span {
      display: block;
      height: 8px;
      border-radius: 4px;
      background: #e8eaed;
      margin-bottom: 8px;
    }
    .feat-showcase-mock span:first-child { width: 55%; background: var(--color-primary); opacity: .7; }
    .feat-showcase-mock span:nth-child(2) { width: 80%; }
    .feat-showcase-mock span:nth-child(3) { width: 65%; margin-bottom: 0; }
    .feat-showcase--orange .feat-showcase-bg { background: linear-gradient(145deg, #f28c28, #ffb347); }
    .feat-showcase--orange .feat-showcase-icon { color: #e07a10; }
    .feat-showcase--blue .feat-showcase-bg { background: linear-gradient(145deg, #2563eb, #60a5fa); }
    .feat-showcase--blue .feat-showcase-icon { color: #2563eb; }
    .feat-showcase--green .feat-showcase-bg { background: linear-gradient(145deg, #059669, #34d399); }
    .feat-showcase--green .feat-showcase-icon { color: #059669; }
    .feat-showcase--purple .feat-showcase-bg { background: linear-gradient(145deg, #7c3aed, #a78bfa); }
    .feat-showcase--purple .feat-showcase-icon { color: #7c3aed; }
    .feat-showcase--indigo .feat-showcase-bg { background: linear-gradient(145deg, #4f46e5, #818cf8); }
    .feat-showcase--indigo .feat-showcase-icon { color: #4f46e5; }
    .feat-showcase--teal .feat-showcase-bg { background: linear-gradient(145deg, #0d9488, #2dd4bf); }
    .feat-showcase--teal .feat-showcase-icon { color: #0d9488; }
    .feat-showcase--coral .feat-showcase-bg { background: linear-gradient(145deg, #e11d48, #fb7185); }
    .feat-showcase--coral .feat-showcase-icon { color: #e11d48; }
    .feat-showcase--amber .feat-showcase-bg { background: linear-gradient(145deg, #d97706, #fbbf24); }
    .feat-showcase--amber .feat-showcase-icon { color: #d97706; }
    .feat-showcase--img {
      padding: 0;
      min-height: auto;
      background: #f8fafc;
    }
    .feat-showcase--img img {
      width: 100%;
      height: auto;
      display: block;
      border-radius: 24px;
    }
    /* A 1536px-wide dashboard shown at ~305px on a phone is unreadable --
       the same fault the homepage hero had. Below 640px crop to the top stat
       strip so real figures stay legible, instead of shrinking the whole
       board. Scoped to --wide because the parent-app card is a tall phone
       screenshot that must keep its own aspect ratio. */
    @media (max-width: 640px) {
        /* Keep the frame at the same ratio as the source image so the
           transform maps 1:1, exactly as the --crop cards do; changing the
           aspect ratio breaks that mapping and lands on blank canvas. The
         Activity Feed window from the homepage tour, which shows real student
         record events (admissions, attendance marked) at readable size. */
      .feat-showcase--wide { aspect-ratio: 1536 / 1024; }
      .feat-showcase--wide img {
        width: 100%;
        height: 100%;
        object-fit: cover;
        border-radius: 0;
        transform-origin: 0 0;
        transform: translate(-130%, -81.96%) scale(2.3);
      }
    }
    /* Real-screenshot crop: zooms the actual dashboard.png (the same asset
       used on the homepage product tour) into the panel that matches this
       feature, instead of the generic icon + fake mock-bars placeholder.
       Only applied where the dashboard genuinely shows that feature\'s data
       -- the transform values match the pre-verified homepage tour crops,
       not new guesses. Static (no JS): each card always shows its own
       region, there is nothing to scroll-drive here. */
    .feat-showcase--crop {
      padding: 0;
      min-height: auto;
      background: #fff;
      aspect-ratio: 1536 / 1024;
    }
    .feat-showcase--crop img {
      display: block;
      width: 100%;
      height: 100%;
      object-fit: cover;
      transform-origin: 0 0;
    }

    .feat-content h2 {
      font-size: clamp(1.25rem, 2.5vw, 1.5rem);
      font-weight: 700;
      letter-spacing: -0.02em;
      margin-bottom: 0.75rem;
      line-height: 1.3;
    }
    .feat-content p {
      color: var(--color-text-muted);
      font-size: 1rem;
      line-height: 1.7;
      margin-bottom: 1.25rem;
    }

    /* Bottom CTA */
    .feat-cta {
      padding: 5rem 0;
      text-align: center;
      background: linear-gradient(180deg, var(--color-bg-alt), #fff);
    }
    .feat-cta-inner {
      max-width: 640px;
      margin: 0 auto;
    }
    .feat-cta h2 {
      font-size: clamp(1.75rem, 4vw, 2.25rem);
      font-weight: 800;
      letter-spacing: -0.03em;
      margin-bottom: 0.75rem;
    }
    .feat-cta p {
      color: var(--color-text-muted);
      font-size: 1.0625rem;
      margin-bottom: 2rem;
      line-height: 1.65;
    }
    .feat-cta-btns {
      display: flex;
      flex-wrap: wrap;
      gap: 1rem;
      justify-content: center;
    }
    .btn-outline {
      display: inline-flex;
      align-items: center;
      justify-content: center;
      gap: 0.5rem;
      padding: 0.75rem 1.5rem;
      font-size: 0.9375rem;
      font-weight: 600;
      border-radius: 999px;
      border: 2px solid var(--color-border);
      color: var(--color-text);
      transition: border-color var(--transition), color var(--transition), transform var(--transition);
    }
    .btn-outline:hover {
      border-color: var(--color-primary);
      color: var(--color-primary);
      transform: translateY(-2px);
    }
    .feat-learn-more {
      display: inline-flex;
      align-items: center;
      gap: 0.35rem;
      font-size: 0.9375rem;
      font-weight: 600;
      color: var(--color-primary);
      margin-top: 0.25rem;
      transition: gap var(--transition);
    }
    .feat-learn-more:hover { gap: 0.55rem; }
    .feat-content h2 a:hover { color: var(--color-primary); }

    /* ========== Hero ==========
       Three things: the eyebrow, the headline, the line under it.

       It used to carry two buttons, a strip of counters and a row of
       category chips as well. The counters were the real problem --
       500+ Schools and 300,000+ Students are the same invented figures
       that were taken off the homepage, and a page that opens on
       numbers nobody can stand behind is not a premium page. The
       buttons repeated the Book a Demo already sitting in the nav, and
       the chips were a table of contents for four sections you meet a
       screen later.

       So the polish is in the setting rather than in more elements: a
       taller stage, a headline with room around it, and a ground built
       from three layers -- a warm glow behind the type, a fine grid
       that fades out before it reaches the copy, and a hairline that
       hands over to the first category. */
    .feat-hero {
      position: relative;
      overflow: hidden;
      padding-top: clamp(6rem, 11vw, 9.5rem);
      padding-bottom: clamp(3rem, 6vw, 5rem);
    }
    /* The hairline is on the section rather than the backdrop, so it
       sits at the true bottom edge whatever the decor is masked to.
       Fading at both ends keeps it from reading as a hard divider. */
    .feat-hero::after {
      content: \'\';
      position: absolute;
      left: 0;
      right: 0;
      bottom: 0;
      height: 1px;
      background: linear-gradient(90deg, transparent, var(--color-border) 22%, var(--color-border) 78%, transparent);
    }
    .feat-hero-decor {
      position: absolute;
      inset: 0;
      z-index: 0;
      pointer-events: none;
      background:
        radial-gradient(760px 420px at 50% 12%, rgba(242, 140, 40, .16), transparent 68%),
        radial-gradient(520px 360px at 88% 4%, rgba(242, 140, 40, .07), transparent 60%),
        radial-gradient(circle, var(--color-border) 1px, transparent 1px);
      background-size: auto, auto, 30px 30px;
      /* The grid stops well before the copy does, so the words sit on
         clean paper rather than on a pattern. */
      mask-image: linear-gradient(180deg, #000 0%, rgba(0, 0, 0, .45) 52%, transparent 82%);
      -webkit-mask-image: linear-gradient(180deg, #000 0%, rgba(0, 0, 0, .45) 52%, transparent 82%);
    }
    .feat-hero-inner { position: relative; z-index: 1; }

    /* The eyebrow as a pill rather than bare small caps: it is the only
       mark above the headline now, so it has to hold that space. */
    .feat-hero-badge {
      display: inline-flex;
      align-items: center;
      gap: .45rem;
      padding: .4rem .85rem;
      border-radius: 999px;
      border: 1px solid rgba(242, 140, 40, .28);
      background: linear-gradient(180deg, rgba(255, 255, 255, .9), var(--color-primary-light));
      box-shadow: 0 1px 2px rgba(16, 24, 40, .04), inset 0 1px 0 #fff;
      color: var(--flame-ink);
      margin-bottom: 1.6rem;
    }
    .feat-hero-badge :is(i, svg) { width: 14px; height: 14px; }

    .feat-hero h1 {
      font-size: clamp(2.35rem, 6vw, 4rem);
      line-height: 1.04;
      letter-spacing: -.035em;
      max-width: 18ch;
      margin-inline: auto;
      margin-bottom: 1.35rem;
      text-wrap: balance;
    }

    .feat-hero-lead {
      max-width: 60ch;
      margin-inline: auto;
      margin-bottom: 0;
      font-size: clamp(1rem, 1.5vw, 1.1875rem);
      line-height: 1.65;
      color: var(--color-text-muted);
      text-wrap: pretty;
    }

    /* Staged entrance, same curve and order as the homepage hero. */
    .js .feat-hero-badge,
    .js .feat-hero h1,
    .js .feat-hero-lead {
      opacity: 0;
      transform: translateY(12px);
      animation: featHeroLift var(--t-scene) var(--ease) forwards;
    }
    .js .feat-hero-badge { animation-delay: 40ms; }
    .js .feat-hero h1    { animation-delay: 110ms; }
    .js .feat-hero-lead  { animation-delay: 190ms; }
    @keyframes featHeroLift { to { opacity: 1; transform: none; } }

    @media (max-width: 767.98px) {
      .feat-hero-decor { background-size: auto, auto, 24px 24px; }
      .feat-hero h1 { max-width: 15ch; letter-spacing: -.03em; }
    }
';

$jsonLdSchema = <<<'JSON'
{
    "@context": "https://schema.org",
    "@graph": [
        {
            "@type": "WebSite",
            "@id": "https://eduportal.pk/#website",
            "name": "EduPortal",
            "url": "https://eduportal.pk",
            "publisher": {
                "@id": "https://eduportal.pk/#organization"
            }
        },
        {
            "@type": "BreadcrumbList",
            "@id": "https://eduportal.pk/features.php#breadcrumb",
            "itemListElement": [
                {
                    "@type": "ListItem",
                    "position": 1,
                    "name": "Home",
                    "item": "https://eduportal.pk/"
                },
                {
                    "@type": "ListItem",
                    "position": 2,
                    "name": "Features",
                    "item": "https://eduportal.pk/features.php"
                }
            ]
        },
        {
            "@type": "CollectionPage",
            "@id": "https://eduportal.pk/features.php#collection",
            "name": "EduPortal Features",
            "description": "Explore 22+ EduPortal features: student records, digital attendance, fee management, exams, parent mobile app, finance, hostel and multi-campus ERP.",
            "url": "https://eduportal.pk/features.php",
            "isPartOf": {
                "@id": "https://eduportal.pk/#website"
            }
        }
    ]
}
JSON;

require __DIR__ . '/includes/head.php';
require __DIR__ . '/includes/header.php';
?>

  <?php
  /*
   * Everything below comes out of ep_features and ep_feature_categories.
   *
   * This page used to be 23 blocks of hardcoded markup -- every title,
   * paragraph, link and colour typed into the template, so changing a word
   * meant a deploy. The two tables it now reads already existed with almost
   * the right shape and had simply never been wired to anything.
   *
   * The markup itself is unchanged: same classes, same structure, same
   * left/right alternation. Only the source of the words moved.
   */
  $featCategories = ep_features_page_categories();
  ?>
  <main>
    <section class="page-hero feat-hero">
      <div class="feat-hero-decor" aria-hidden="true"></div>
      <div class="container feat-hero-inner">
        <?php $hl = ep_features_page_copy('hero.label'); ?>
        <?php if ($hl !== ''): ?>
        <span class="section-label feat-hero-badge"><i data-lucide="layout-grid" aria-hidden="true"></i><?= ep_h($hl) ?></span>
        <?php endif; ?>
        <h1><?= ep_h(ep_features_page_copy('hero.title')) ?></h1>
        <?php $ht = ep_features_page_copy('hero.text'); ?>
        <?php if ($ht !== ''): ?><p class="feat-hero-lead"><?= ep_h($ht) ?></p><?php endif; ?>

      </div>
    </section>

    <?php foreach ($featCategories as $cat): ?>
    <section class="feat-category" id="<?= ep_h($cat['slug']) ?>">
      <div class="container">
        <?php foreach ($cat['features'] as $f): ?>
        <?php
        $vis = ep_feature_visual($f);
        $href = trim((string) ($f['page_url'] ?? ''));
        $href = $href !== '' ? ep_feature_url($href) : '';
        ?>
        <article class="feat-block feat-block--<?= ep_h(($f['layout_align'] ?? 'left') === 'right' ? 'right' : 'left') ?>">
          <div class="feat-visual">
            <div class="<?= ep_h($vis['classes']) ?>">
              <?php if ($vis['is_image']): ?>
              <img src="<?= ep_h(ep_asset_url($f['hero_image'])) ?>"
                   alt="<?= ep_h($f['hero_alt'] ?? $f['title']) ?>"
                   <?= (int) ($f['hero_w'] ?? 0) > 0 ? 'width="' . (int) $f['hero_w'] . '" height="' . (int) $f['hero_h'] . '"' : '' ?>
                   loading="lazy" decoding="async"
                   <?= $vis['style'] !== '' ? 'style="' . ep_h($vis['style']) . '"' : '' ?>>
              <?php else: ?>
              <div class="feat-showcase-bg"></div>
              <div class="feat-showcase-icon"><i data-lucide="<?= ep_h($f['icon'] ?: 'sparkles') ?>"></i></div>
              <div class="feat-showcase-mock"><span></span><span></span><span></span></div>
              <?php endif; ?>
            </div>
          </div>
          <div class="feat-content">
            <h2><?php if ($href !== ''): ?><a href="<?= ep_h($href) ?>"><?= ep_h($f['title']) ?></a><?php else: ?><?= ep_h($f['title']) ?><?php endif; ?></h2>
            <?php // The description is the one field that may carry markup:
                  // a few of them bold a phrase. Only <strong> survives. ?>
            <p><?= strip_tags((string) $f['description'], '<strong><em><br>') ?></p>
            <?php if ($href !== '' && trim((string) ($f['cta_label'] ?? '')) !== ''): ?>
            <a href="<?= ep_h($href) ?>" class="feat-learn-more"><?= ep_h($f['cta_label']) ?> <i data-lucide="arrow-right"></i></a>
            <?php endif; ?>
            <?php if (trim((string) ($f['cta2_url'] ?? '')) !== '' && trim((string) ($f['cta2_label'] ?? '')) !== ''): ?>
            <a href="<?= ep_h(ep_feature_url($f['cta2_url'])) ?>" class="feat-learn-more" style="margin-left:1rem"><?= ep_h($f['cta2_label']) ?> <i data-lucide="arrow-right"></i></a>
            <?php endif; ?>
          </div>
        </article>
        <?php endforeach; ?>
      </div>
    </section>
    <?php endforeach; ?>

    <section class="feat-category" id="more-capabilities">
      <div class="container">
        <h2 style="text-align:center;margin-bottom:1.5rem">More EduPortal capabilities</h2>
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:1.25rem">
          <a href="<?= ep_h(ep_feature_url('ai-suite.php')) ?>" style="display:block;padding:1.25rem;border:1px solid #e5e7eb;border-radius:12px;text-decoration:none;color:inherit;background:#fff"><i data-lucide="sparkles"></i><h3 style="margin:.6rem 0 .3rem;font-size:1.05rem">AI Suite</h3><p style="margin:0;font-size:.92rem;opacity:.8">Role-based AI for CEO, Head Office, Principal, Coordinator, Teacher and Parent, plus fee recovery, dropout risk and admissions forecasting.</p></a>
          <a href="<?= ep_h(ep_feature_url('kuick-pay.php')) ?>" style="display:block;padding:1.25rem;border:1px solid #e5e7eb;border-radius:12px;text-decoration:none;color:inherit;background:#fff"><i data-lucide="credit-card"></i><h3 style="margin:.6rem 0 .3rem;font-size:1.05rem">Kuick Pay Online Payments</h3><p style="margin:0;font-size:.92rem;opacity:.8">Collect fees online with the Kuick Pay integration connected to fee management.</p></a>
          <a href="<?= ep_h(ep_feature_url('executive-app.php')) ?>" style="display:block;padding:1.25rem;border:1px solid #e5e7eb;border-radius:12px;text-decoration:none;color:inherit;background:#fff"><i data-lucide="smartphone"></i><h3 style="margin:.6rem 0 .3rem;font-size:1.05rem">Executive App</h3><p style="margin:0;font-size:.92rem;opacity:.8">A mobile app and API for owners and directors.</p></a>
          <a href="<?= ep_h(ep_feature_url('staff-appraisal.php')) ?>" style="display:block;padding:1.25rem;border:1px solid #e5e7eb;border-radius:12px;text-decoration:none;color:inherit;background:#fff"><i data-lucide="award"></i><h3 style="margin:.6rem 0 .3rem;font-size:1.05rem">Staff Appraisal</h3><p style="margin:0;font-size:.92rem;opacity:.8">Performance reviews inside HR and payroll.</p></a>
          <a href="<?= ep_h(ep_feature_url('open-api.php')) ?>" style="display:block;padding:1.25rem;border:1px solid #e5e7eb;border-radius:12px;text-decoration:none;color:inherit;background:#fff"><i data-lucide="plug"></i><h3 style="margin:.6rem 0 .3rem;font-size:1.05rem">Open API & Integrations</h3><p style="margin:0;font-size:.92rem;opacity:.8">Open API, webhooks, full export, migration, WhatsApp Business and biometric devices.</p></a>
          <a href="<?= ep_h(ep_feature_url('security-backups.php')) ?>" style="display:block;padding:1.25rem;border:1px solid #e5e7eb;border-radius:12px;text-decoration:none;color:inherit;background:#fff"><i data-lucide="shield-check"></i><h3 style="margin:.6rem 0 .3rem;font-size:1.05rem">Security & Backups</h3><p style="margin:0;font-size:.92rem;opacity:.8">Role and campus permissions, audit logs, daily backups and access isolation.</p></a>
          <a href="<?= ep_h(ep_feature_url('onboarding-training.php')) ?>" style="display:block;padding:1.25rem;border:1px solid #e5e7eb;border-radius:12px;text-decoration:none;color:inherit;background:#fff"><i data-lucide="rocket"></i><h3 style="margin:.6rem 0 .3rem;font-size:1.05rem">Onboarding & Training</h3><p style="margin:0;font-size:.92rem;opacity:.8">SOP-based onboarding, role-based training and ticketed support.</p></a>
        </div>
      </div>
    </section>

    <section class="feat-cta">
      <div class="container feat-cta-inner">
        <?php $cl = ep_features_page_copy('cta.label'); ?>
        <?php if ($cl !== ''): ?><span class="section-label"><?= ep_h($cl) ?></span><?php endif; ?>
        <h2><?= ep_h(ep_features_page_copy('cta.title')) ?></h2>
        <?php $ct = ep_features_page_copy('cta.text'); ?>
        <?php if ($ct !== ''): ?><p><?= ep_h($ct) ?></p><?php endif; ?>
        <div class="feat-cta-btns">
          <a href="<?= ep_h(ep_url('pricing')) ?>" class="btn btn-primary">View Pricing Plans</a>
          <a href="<?= ep_h(ep_url('')) ?>" class="btn btn-outline">Back to Home</a>
        </div>
      </div>
    </section>
  </main>

<?php require __DIR__ . '/includes/partials/demo-modal.php'; ?>
<?php require __DIR__ . '/includes/footer.php'; ?>
