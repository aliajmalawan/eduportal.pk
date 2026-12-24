<?php
require_once __DIR__ . '/includes/cms.php';
require_once __DIR__ . '/includes/faqs-data.php';
require_once __DIR__ . '/includes/google-reviews.php';
// Capped at six so the grid fills whole rows at every breakpoint (6 = 3x2
// on desktop, 2x3 on tablet, 6x1 on mobile). Uncapped it rendered ten,
// leaving a single orphaned card in the last desktop row. This section is
// a preview -- the full set lives on /videos, which the CTA below links to.
$homeTestimonials = array_slice(ep_get_video_testimonials(true), 0, 6);
$homeFaqs = ep_faqs_featured();
// Reads only the local cache — never calls Google, and if the cache is
// empty (nothing synced yet, or Google's API has been down) the section
// below simply doesn't render, same as $homeTestimonials above when there
// are no videos. The rest of the homepage is unaffected either way.
// Homepage shows only 4/5-star reviews, newest first, capped at 6 — see
// ep_get_homepage_google_reviews(). The full /reviews.php page is
// unfiltered and shows every visible review.
$homeGoogleReviews = ep_get_homepage_google_reviews(6);
$homeGoogleReviewsSummary = ep_google_reviews_summary();
// Real, admin-verified Place ID (looked up from Google, never invented).
// Empty until configured, in which case the Google profile link below is
// simply not rendered rather than pointing somewhere guessed.
$homeGooglePlaceId = ep_google_place_id();

// NOTE: no aggregateRating is emitted anywhere in this graph, despite the
// real google_rating / google_review_count values being available. Google's
// review-snippet guidelines forbid it here — "Don't aggregate reviews or
// ratings from other websites", plus the self-serving rule that makes
// Organization markup carrying the entity's own Google Business reviews
// "ineligible for star review feature". Adding it would not render stars
// and risks a structured-data manual action. See reviews.php's $jsonLdSchema
// comment and GOOGLE_REVIEWS_SETUP.md for the full policy quotes.
$homeJsonLd = [
    '@context' => 'https://schema.org',
    '@graph' => [
        ep_organization_schema(),
        [
            '@type' => 'WebSite',
            '@id' => 'https://eduportal.pk/#website',
            'name' => ep_setting('site_name', 'EduPortal'),
            'url' => 'https://eduportal.pk/',
            'description' => 'EduPortal is AI-powered school management software (ERP) for attendance, fee collection, exams, parent apps and analytics. Trusted by ' . ep_site_metric('total_clients') . ' schools in Pakistan.',
            'publisher' => ['@id' => 'https://eduportal.pk/#organization'],
            'inLanguage' => 'en',
        ],
        [
            '@type' => 'BreadcrumbList',
            '@id' => 'https://eduportal.pk/#breadcrumb',
            'itemListElement' => [
                ['@type' => 'ListItem', 'position' => 1, 'name' => 'Home', 'item' => 'https://eduportal.pk/'],
            ],
        ],
        [
            '@type' => 'SoftwareApplication',
            '@id' => 'https://eduportal.pk/#software',
            'name' => ep_setting('site_name', 'EduPortal'),
            'applicationCategory' => 'BusinessApplication',
            'applicationSubCategory' => 'School Management Software',
            'operatingSystem' => 'Web, Android',
            'description' => 'EduPortal is AI-powered school management software (ERP) for attendance, fee collection, exam results, parent apps & analytics. Trusted by ' . ep_site_metric('total_clients') . ' schools in Pakistan.',
            'url' => 'https://eduportal.pk/',
            'image' => ['https://eduportal.pk/assets/dashboard.png', 'https://eduportal.pk/assets/parent-app.jpg'],
            'screenshot' => [
                ['@type' => 'ImageObject', 'url' => 'https://eduportal.pk/assets/dashboard.png'],
                ['@type' => 'ImageObject', 'url' => 'https://eduportal.pk/assets/parent-app.jpg'],
            ],
            'featureList' => [
                'Student Information System',
                'Attendance Management',
                'Fee Management',
                'Examination Management',
                'Timetable Management',
                'Lesson Plans & Syllabus Tracking',
                'Library Management',
                'Transport Management',
                'Hostel Management',
                'Canteen & POS System',
                'Parent Mobile App',
                'Teacher Mobile App',
                'SMS Messaging',
                'WhatsApp Communication',
                'ID Cards Generation',
                'Certificates & ID Cards',
                'Exam Datasheets & Roll Slips',
                'Accounting Management',
                'Payroll Management',
                'Expenses & Profit/Loss Tracking',
                'Inventory Management',
                'Multi-Campus Management',
                'Online Admissions',
                'Learning Management System (LMS)',
                'Customization Options',
                'Dedicated Customer Support',
            ],
            'offers' => [
                [
                    '@type' => 'Offer',
                    'name' => 'Silver',
                    'priceCurrency' => 'PKR',
                    'price' => 3600,
                    'availability' => 'https://schema.org/InStock',
                    'url' => 'https://eduportal.pk/pricing',
                ],
                [
                    '@type' => 'Offer',
                    'name' => 'Gold',
                    'priceCurrency' => 'PKR',
                    'price' => 6300,
                    'availability' => 'https://schema.org/InStock',
                    'url' => 'https://eduportal.pk/pricing',
                ],
                [
                    '@type' => 'Offer',
                    'name' => 'Diamond',
                    'priceCurrency' => 'PKR',
                    'price' => 10800,
                    'availability' => 'https://schema.org/InStock',
                    'url' => 'https://eduportal.pk/pricing',
                ],
            ],
            'provider' => ['@id' => 'https://eduportal.pk/#organization'],
        ],
        [
            '@type' => 'WebPage',
            '@id' => 'https://eduportal.pk/#webpage',
            'name' => 'EduPortal — School Management Software & ERP for Modern Schools',
            'description' => 'EduPortal is AI-powered school management software (ERP) for attendance, fee collection, exam results, parent apps & analytics. Trusted by ' . ep_site_metric('total_clients') . ' schools in Pakistan.',
            'url' => 'https://eduportal.pk/',
            'isPartOf' => ['@id' => 'https://eduportal.pk/#website'],
        ],
    ],
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta name="description" content="EduPortal is AI-powered school management software (ERP) for attendance, fee collection, exam results, parent apps &amp; analytics. Trusted by <?= ep_h(ep_site_metric('total_clients')) ?> schools in Pakistan &amp; worldwide.">
  <meta name="keywords" content="school management software, school ERP, EduPortal, student information system, fee management software, school attendance system, parent portal app, school management system Pakistan, edtech ERP, online school software">
  <meta name="robots" content="index, follow">
  <meta name="author" content="EduPortal">
  <link rel="canonical" href="<?= ep_h(ep_canonical_url()) ?>">
  <script type="application/ld+json" id="eduportal-schema"><?= json_encode($homeJsonLd, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
  <title>EduPortal — School Management Software &amp; ERP for Modern Schools</title>
  <meta property="og:type" content="website">
  <meta property="og:title" content="EduPortal — AI-Powered School Management ERP">
  <meta property="og:description" content="Run your entire school smarter with EduPortal — attendance, fees, exams, parent apps &amp; real-time analytics in one platform.">
  <?php // og:image must be an ABSOLUTE url — a relative path is dropped by
        // Facebook and WhatsApp, so the homepage previewed with no image at
        // all. ep_url() resolves against the site root in both environments.
        $homeOgImage = ep_url('assets/og-share.jpg'); ?>
  <meta property="og:site_name" content="EduPortal">
  <meta property="og:locale" content="en_PK">
  <meta property="og:url" content="<?= ep_h(ep_canonical_url()) ?>">
  <meta property="og:image" content="<?= ep_h($homeOgImage) ?>">
  <meta property="og:image:width" content="1200">
  <meta property="og:image:height" content="630">
  <meta property="og:image:alt" content="EduPortal school management software dashboard">
  <meta name="twitter:image" content="<?= ep_h($homeOgImage) ?>">
  <meta name="twitter:card" content="summary_large_image">
  <meta name="twitter:title" content="EduPortal — School Management Software">
  <meta name="twitter:description" content="AI-powered school ERP trusted by <?= ep_h(ep_site_metric('total_clients')) ?> schools. Automate fees, attendance, results &amp; parent communication.">
  <?php
  $indexFaviconPath = trim((string) ep_setting('favicon_path', ''));
  if ($indexFaviconPath === '' || !is_file(__DIR__ . '/' . ltrim($indexFaviconPath, '/'))) {
      $indexFaviconPath = 'assets/logo_icon.jpg';
  }
  $indexFaviconExt = strtolower(pathinfo($indexFaviconPath, PATHINFO_EXTENSION));
  $indexFaviconMime = ['png' => 'image/png', 'webp' => 'image/webp'][$indexFaviconExt] ?? 'image/jpeg';
  ?>
  <link rel="icon" href="<?= ep_h($indexFaviconPath) ?>" type="<?= ep_h($indexFaviconMime) ?>">
  <link rel="apple-touch-icon" href="<?= ep_h($indexFaviconPath) ?>">
  <?php // Marks the document as JS-capable BEFORE first paint, so the
        // .ep-pull reveal only ever parks content at opacity:0 when there is
        // JavaScript able to un-park it. With JS off the class is absent and
        // every revealed element renders at rest -- the site stays readable
        // for AI crawlers and no-JS visitors. ?>
  <script>document.documentElement.className += ' js';</script>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Archivo:wght@600;700&family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
  <?php // Bootstrap Icons draws only the footer social icons (Lucide 1.43 has no brand glyphs), which sit far below the fold. Loading its 85 KB stylesheet as print-then-all takes it off the render-blocking path; the noscript copy keeps the icons for visitors without JavaScript. ?>
  <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" media="print" onload="this.media='all'">
  <noscript><link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css"></noscript>
  <?php // Pinned deliberately. At @latest an upstream release could change or
        // break every icon on the site with no deploy here. Bump this version
        // intentionally, after checking the icons still render. ?>
  <?php // Self-hosted rather than unpkg: every icon on the site depends on this
      // one file, so a third-party outage blanks all of them. Same pinned
      // 1.43.0 build, now served from our own origin with our gzip and
      // cache-busting, and one fewer DNS + TLS handshake. ?>
  <script src="<?= ep_h(ep_asset_url('js/vendor/lucide-1.43.0.min.js')) ?>" defer></script>
  <link rel="stylesheet" href="<?= ep_h(ep_asset_url('css/shared.css')) ?>">
  <link rel="stylesheet" href="<?= ep_h(ep_asset_url('css/index.css')) ?>">
  <link rel="stylesheet" href="<?= ep_h(ep_asset_url('css/video-cards.css')) ?>">
  <link rel="stylesheet" href="<?= ep_h(ep_asset_url('css/lead-toast.css')) ?>">
  <link rel="stylesheet" href="<?= ep_h(ep_asset_url('css/faqs.css')) ?>">
  <link rel="stylesheet" href="<?= ep_h(ep_asset_url('css/reviews.css')) ?>">
  <?php // Mirrors the noscript block in includes/head.php — index.php builds
        // its own <head> rather than including that file, so the fallback has
        // to be repeated here. Below 992px the desktop nav is display:none and
        // the mobile drawer only opens via JS, leaving no navigation at all
        // with JS disabled. ?>
  <noscript><style>.faq-a,.home-faq-a,.fd-faq-a{max-height:none!important}.reveal,.reveal-fd{opacity:1!important;transform:none!important}@media(max-width:991px){.nav-toggle{display:none!important}.mobile-menu{position:static!important;transform:none!important;visibility:visible!important;overflow:visible!important;top:auto!important;inset:auto!important;border-top:1px solid var(--color-border)}}</style></noscript>
  <script src="<?= ep_h(ep_asset_url('js/country-codes.js')) ?>" defer></script>
  <script src="<?= ep_h(ep_asset_url('js/lead-form.js')) ?>" defer></script>
  <script src="<?= ep_h(ep_asset_url('js/faqs.js')) ?>" defer></script>
  <script src="<?= ep_h(ep_asset_url('js/video-thumbs.js')) ?>" defer></script>
  <script src="<?= ep_h(ep_asset_url('js/reviews-slider.js')) ?>" defer></script>
  <script src="<?= ep_h(ep_asset_url('js/hero-live.js')) ?>" defer></script>
  <script src="<?= ep_h(ep_asset_url('js/showcase.js')) ?>" defer></script>
  <script src="<?= ep_h(ep_asset_url('js/count-up.js')) ?>" defer></script>
  <script src="<?= ep_h(ep_asset_url('js/motion-budget.js')) ?>" defer></script>
  <script src="<?= ep_h(ep_asset_url('js/scroll-progress.js')) ?>" defer></script>
  <?php // GA4 conversions. index.php includes partials/footer.php directly
        // rather than includes/footer.php, so it does not pick up
        // site-scripts.php — the tag has to be added here too, and the demo
        // form lives on this page. ?>
  <script src="<?= ep_h(ep_asset_url('js/nav.js')) ?>" defer></script>
  <script src="<?= ep_h(ep_asset_url('js/reveal.js')) ?>" defer></script>
  <script src="<?= ep_h(ep_asset_url('js/conversions.js')) ?>" defer></script>
  <script src="<?= ep_h(ep_asset_url('js/role-slider.js')) ?>" defer></script>
<?php $gaId = ep_setting('google_analytics_id'); if (!empty($gaId)): ?>
<!-- Google tag (gtag.js) -->
<script async src="https://www.googletagmanager.com/gtag/js?id=<?= ep_h($gaId) ?>"></script>
<script>
  window.dataLayer = window.dataLayer || [];
  function gtag(){dataLayer.push(arguments);}
  gtag('js', new Date());

  gtag('config', '<?= ep_h($gaId) ?>');
</script>
<?php endif; ?>
</head>
<body>
<?php
require_once __DIR__ . '/includes/cms.php';
$navActive = 'home';
$useDemoModal = true;
// Homepage demo video, set from Settings -> Home Page (Task 6).
$demoVideo = ep_demo_video();
require __DIR__ . '/includes/header.php';
?>
<main id="main">

  <!-- Hero -->
  <section class="hero" id="hero">
    <div class="container">
      <div class="hero-stage">
        <div class="hero-copy">
          <span class="hero-badge"><i data-lucide="sparkles" aria-hidden="true"></i> <?= ep_h(ep_copy('home_hero_badge', 'AI-Powered School Management System')) ?></span>
          <?php // The badge carries the category ("AI-Powered School Management
                // System") so the headline is free to say what it does for the
                // school. Every line here is editable in Settings; the numbers
                // in the sentence below stay dynamic. ?>
          <h1><?= ep_h(ep_copy('home_hero_heading', 'Run Your School')) ?> <em><?= ep_h(ep_copy('home_hero_heading_accent', 'Smarter, Faster &amp; Better.')) ?></em></h1>
          <p class="hero-sub"><?= ep_h(ep_copy('home_hero_sub', 'Automate everyday school operations, connect parents and teachers, manage academics and fees, and get real-time insights — all from one powerful platform.')) ?></p>
          <div class="hero-ctas">
            <button type="button" class="btn btn-primary btn-lg js-open-modal">Book a Demo <i data-lucide="arrow-right" aria-hidden="true"></i></button>
            <a href="features.php" class="btn btn-outline btn-lg">Explore Features <i data-lucide="layout-grid" aria-hidden="true"></i></a>
            <p class="hero-cta-note">Free walkthrough &middot; No card required</p>
          <div class="hero-social">
            <div class="hero-avatars" aria-hidden="true">
              <span></span><span></span><span></span><span></span><span></span>
            </div>
            <span class="hero-social-text"><?= ep_h(ep_site_metric('total_clients')) ?> institutions</span>
            <?php
            // Google rating + review count for the hero pill. Both values come
            // from ep_site_settings, written only by the Business Profile sync
            // in includes/google-reviews.php -- this reads the cached numbers,
            // it never calls Google on a page load.
            //
            // This replaced a hardcoded "5.0" with five always-filled stars.
            // That number was not tied to any Google data, so it was an
            // invented rating on the most-visited page of the site. If no real
            // rating has synced yet the whole block is skipped rather than
            // falling back to a made-up score.
            $heroSummary = ep_google_reviews_summary();
            $heroRating = trim((string) ($heroSummary['average_rating'] ?? ''));
            $heroCount = trim((string) ($heroSummary['total_count'] ?? ''));
            $heroPlaceId = ep_google_place_id();
            $heroHasRating = $heroRating !== '' && is_numeric($heroRating) && (float) $heroRating > 0;
            ?>
            <?php if ($heroHasRating):
              $heroRatingValue = (float) $heroRating;
              // Floor + half star, never round(). round() would turn a real
              // 4.6 into five solid stars -- visually claiming a perfect score
              // the business does not have. Filling down is the only direction
              // that cannot overstate the rating.
              $heroRatingValue = max(0.0, min(5.0, $heroRatingValue));
              $heroFilled = (int) floor($heroRatingValue);
              $heroHalf = ($heroRatingValue - $heroFilled) >= 0.25 && $heroFilled < 5;
              $heroLabel = number_format($heroRatingValue, 1) . ' out of 5 stars on Google'
                . ($heroCount !== '' ? ' from ' . $heroCount . ' reviews' : '');
            ?>
            <span class="hero-rating">
              <span class="hero-stars" role="img" aria-label="<?= ep_h($heroLabel) ?>">
                <?php for ($i = 1; $i <= 5; $i++): ?><?php if ($i <= $heroFilled): ?><i data-lucide="star"></i><?php elseif ($heroHalf && $i === $heroFilled + 1): ?><i data-lucide="star-half"></i><?php else: ?><i data-lucide="star" class="is-empty"></i><?php endif; ?><?php endfor; ?>
              </span>
              <?= ep_h(number_format($heroRatingValue, 1)) ?>
              <?php if ($heroCount !== ''): ?>
                <?php if ($heroPlaceId !== ''): ?>
              <a class="hero-rating-link" href="<?= ep_h(ep_google_maps_place_url($heroPlaceId)) ?>" target="_blank" rel="noopener noreferrer"><?= ep_h($heroCount) ?> Google reviews</a>
                <?php else: ?>
              <span class="hero-rating-count"><?= ep_h($heroCount) ?> Google reviews</span>
                <?php endif; ?>
              <?php endif; ?>
            </span>
            <?php endif; ?>
          </div>
          </div>
        </div>
        <div class="hero-dashboard" id="heroDashboard">
          <?php /*
           * The product screen, alive.
           *
           * The screenshot and its video link are unchanged -- it is the real
           * dashboard, and clicking it still opens the demo. Everything added
           * here sits around it: an ambient glow behind, a float/zoom/parallax
           * wrapper, and three cards lifted off the screen showing what the
           * product does while you look at it.
           *
           * Layering is deliberate. Each wrapper owns exactly one transform,
           * because two CSS animations writing `transform` on one element
           * cancel each other out: .hero-screen carries the parallax offset in
           * `transform`, and its float and zoom ride on the independent
           * `translate` and `scale` properties alongside it.
           *
           * The overlay is decorative: aria-hidden, and pointer-events:none so
           * it never intercepts the click meant for the video.
           */ ?>
          <span class="hero-glow" aria-hidden="true"></span>
          <div class="hero-screen">
          <?php // Demo video comes from Settings -> Home Page (Task 6). The same
                // data-* attributes the video-testimonial cards use, so the
                // existing player script handles it with no special casing. ?>
          <?php // Same no-JS fallback as the testimonial cards below.
                $demoHref = $demoVideo['type'] === 'upload' && $demoVideo['file_url'] !== ''
                    ? $demoVideo['file_url']
                    : (!empty($demoVideo['youtube_id'])
                        ? 'https://www.youtube.com/watch?v=' . $demoVideo['youtube_id']
                          . ((int) $demoVideo['start'] > 0 ? '&t=' . (int) $demoVideo['start'] : '')
                        : ''); ?>
          <a<?= $demoHref !== '' ? ' href="' . ep_h($demoHref) . '"' : ' role="button" tabindex="0"' ?> class="dashboard-mockup js-open-video"
               aria-label="Play video: <?= ep_h($demoVideo['title']) ?>"
               data-video-type="<?= ep_h($demoVideo['type']) ?>"
               data-video-src="<?= ep_h($demoVideo['file_url']) ?>"
               data-youtube-id="<?= ep_h($demoVideo['youtube_id']) ?>"
               data-youtube-start="<?= (int) $demoVideo['start'] ?>">
            <img
              src="assets/dashboard.png"
              alt="EduPortal school ERP dashboard — attendance, fees, analytics, and live activity"
              class="dashboard-img"
              width="1400"
              height="900"
              fetchpriority="high"
              decoding="async"
            >
            <span class="dashboard-play-btn" aria-hidden="true">
              <span class="play-pulse"></span>
              <i data-lucide="play"></i>
            </span>
          </a>
          <?php
          /*
           * Illustration of the interface, in the interface's own numbers --
           * the same kind of sample data the screenshot behind it shows. It is
           * not a claim about the business, so unlike the hero's Google rating
           * it needs no live source; js/hero-live.js only animates it.
           *
           * The stat card and chart card are single values, so they come from
           * ep_setting() (same mechanism as the hero heading/subheading);
           * the three toasts are a list, so they come from
           * ep_get_home_hero_toasts(), which falls back to the original
           * three if the table is ever empty. Editable from Admin -> Pages
           * -> Home Page -> Hero "Live" Illustration.
           */
          $heroBars = array_map('trim', explode(',', (string) ep_setting('home_hero_live_chart_bars', '72,88,64,94,81,97')));
          $heroToasts = ep_get_home_hero_toasts();
          ?>
          <div class="hero-live" aria-hidden="true">
            <div class="hero-live-card hero-live-card--stat">
              <span class="hero-live-label"><?= ep_h((string) ep_setting('home_hero_live_stat_label', 'Fees collected today')) ?></span>
              <?php
              $heroStatPrefix = (string) ep_setting('home_hero_live_stat_prefix', 'Rs ');
              $heroStatValue = (int) ep_setting('home_hero_live_stat_value', '643250');
              ?>
              <strong class="hero-live-value" data-count-to="<?= $heroStatValue ?>" data-count-prefix="<?= ep_h($heroStatPrefix) ?>"><?= ep_h($heroStatPrefix) ?><?= ep_money_pk($heroStatValue) ?></strong>
              <span class="hero-live-trend"><i data-lucide="<?= ep_h((string) ep_setting('home_hero_live_stat_trend_icon', 'trending-up')) ?>"></i> <?= ep_h((string) ep_setting('home_hero_live_stat_trend_text', '12.4% vs last week')) ?></span>
            </div>
            <div class="hero-live-card hero-live-card--chart">
              <span class="hero-live-label"><?= ep_h((string) ep_setting('home_hero_live_chart_label', 'Attendance this week')) ?></span>
              <div class="hero-bars" id="heroBars">
                <?php foreach ($heroBars as $bar): ?>
                <span style="--h:<?= (int) $bar ?>%"></span>
                <?php endforeach; ?>
              </div>
              <span class="hero-live-foot"><b><?= ep_h((string) ep_setting('home_hero_live_chart_foot_value', '94.2%')) ?></b> <?= ep_h((string) ep_setting('home_hero_live_chart_foot_text', 'present')) ?></span>
            </div>
            <div class="hero-live-toasts">
              <?php foreach ($heroToasts as $toast): ?>
              <div class="hero-toast">
                <span class="hero-toast-icon<?= $toast['variant'] === 'ok' ? ' hero-toast-icon--ok' : '' ?>"><i data-lucide="<?= ep_h($toast['icon']) ?>"></i></span>
                <span class="hero-toast-body"><b><?= ep_h($toast['title']) ?></b><?= ep_h($toast['subtitle']) ?></span>
              </div>
              <?php endforeach; ?>
            </div>
          </div>
          </div>
        </div>
      </div>
    </div>
  </section>

  <!-- Video Modal -->
  <div class="video-modal-overlay" id="videoModal" role="dialog" aria-modal="true" aria-label="Testimonial video" aria-hidden="true">
    <div class="video-modal">
      <button type="button" class="video-close" id="videoClose" aria-label="Close video">&times;</button>
      <iframe id="youtubeFrame" title="<?= ep_h($demoVideo['title']) ?>" frameborder="0" loading="lazy" allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture" allowfullscreen></iframe>
      <video id="html5VideoPlayer" controls playsinline preload="metadata" style="display:none;width:100%;height:100%;background:#000;border-radius:inherit"></video>
    </div>
  </div>

  <!-- Get Started Modal -->
  <div class="modal-overlay" id="getStartedModal" role="dialog" aria-modal="true" aria-labelledby="modalTitle" aria-hidden="true">
    <div class="modal">
      <h2 id="modalTitle">Get Started with EduPortal</h2>
      <p class="modal-desc">Share a few details about your institute and we'll set up a quick, personalized demo for you.</p>
      <form id="getStartedForm" novalidate>
        <div class="form-row">
          <div class="form-group form-group--grow">
            <label for="instituteName">Institute Name</label>
            <input type="text" id="instituteName" name="instituteName" placeholder="Institute name" required>
          </div>
          <div class="form-group form-group--side">
            <label for="studentCount">Strength</label>
            <input type="text" id="studentCount" name="studentCount" placeholder="e.g. 500" inputmode="numeric">
          </div>
        </div>
        <div class="form-row">
          <div class="form-group form-group--grow">
            <label for="fullName">Contact Person Name</label>
            <input type="text" id="fullName" name="fullName" placeholder="Full name" required>
          </div>
          <div class="form-group form-group--side">
            <label for="designation">Designation / Role</label>
            <input type="text" id="designation" name="designation" placeholder="Role" required>
          </div>
        </div>
        <div class="form-group">
          <label for="whatsapp">WhatsApp Number</label>
          <div class="phone-input">
            <select id="countryCode" name="country_code" class="phone-country-select" aria-label="Country code"></select>
            <input type="tel" id="whatsapp" name="whatsapp" placeholder="300 1234567" inputmode="tel" autocomplete="tel-national" required>
          </div>
          <input type="hidden" id="whatsappFull" name="whatsapp_full" value="">
        </div>
        <div class="modal-actions">
          <button type="button" class="btn-modal-cancel" id="modalCancel">Cancel</button>
          <button type="submit" class="btn-modal-submit">Book now</button>
        </div>
      </form>
    </div>
  </div>

  <!-- AI -->
      <?php
      /*
       * The intelligence layer, introduced once.
       *
       * #analytics further down goes deep on the live dashboards. What was
       * missing was the sentence that puts the intelligence under one idea,
       * so a visitor meets "AI" as a capability of the platform rather than
       * as a demo further down the page.
       *
       * So this is a lead-in, not a second demo. Four cards, one line each,
       * and the proof is the screens below -- nothing here repeats what they
       * show. (It used to lead into #automation as well; that section has
       * since been removed from the page.)
       *
       * Each card carries a small visualisation instead of a flat icon: the
       * subject of every card is data doing something, and a static icon
       * cannot show that. They are decorative (aria-hidden) and gated on
       * .visible, so they play when the section arrives and never while it
       * is off screen. With JavaScript off, .visible is never added and each
       * one simply renders in its finished state.
       *
       * Content and the viz each card uses (chart/flow/dots/gauge) come from
       * ep_home_ai_cards (admin: Pages -> Home Page -> AI Section Cards);
       * ep_get_home_ai_cards() falls back to the original four if that table
       * is ever empty.
       */
      $aiCards = ep_get_home_ai_cards();
      ?>
      <section class="section section--alt ai" id="ai">
        <div class="container">
          <div class="section-header reveal">
            <span class="section-label">Artificial Intelligence</span>
            <h2 class="section-title"><?= ep_h(ep_copy('home_ai_heading', 'Smarter School Management with AI')) ?></h2>
            <p class="section-subtitle"><?= ep_h(ep_copy('home_ai_sub', 'EduPortal takes the repetitive work off your team — the reminders, the follow-ups, the monthly reports — and reads the school’s own data back to you as something you can act on the same day.')) ?></p>
          </div>
          <div class="ai-grid reveal">
            <?php foreach ($aiCards as $i => [$viz, $icon, $title, $text]): ?>
            <article class="ai-card" style="--i:<?= (int) $i ?>">
              <div class="ai-viz ai-viz--<?= ep_h($viz) ?>" aria-hidden="true">
                <?php if ($viz === 'chart'): ?>
                <?php // Draws itself once: the line is the claim, so it is
                      // worth watching it get made. ?>
                <svg class="ai-chart" viewBox="0 0 200 62" role="presentation" focusable="false">
                  <defs>
                    <linearGradient id="aiChartFill" x1="0" y1="0" x2="0" y2="1">
                      <stop offset="0%" stop-color="#f28c28" stop-opacity=".26"/>
                      <stop offset="100%" stop-color="#f28c28" stop-opacity="0"/>
                    </linearGradient>
                  </defs>
                  <path class="ai-chart-area" d="M4,48 L37,40 L70,44 L103,28 L136,32 L169,16 L196,9 L196,58 L4,58 Z" fill="url(#aiChartFill)"/>
                  <?php /* pathLength="100" so the dash maths is the same number
                     everywhere: the real path is 201.7 units long and the
                     stylesheet was hiding it behind a dasharray of 260, which
                     meant the line finished drawing at 78% of the duration and
                     then sat there for the last 336ms. Declaring the length as
                     100 makes "draw exactly once" the literal animation. */ ?>
                  <path class="ai-chart-line" pathLength="100" d="M4,48 L37,40 L70,44 L103,28 L136,32 L169,16 L196,9" fill="none" stroke="#f28c28" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"/>
                  <?php // A short segment that runs the line once in a while --
                        // the one thing here that says the number is still
                        // moving. Same path, so it cannot drift off it. ?>
                  <path class="ai-chart-glint" pathLength="100" d="M4,48 L37,40 L70,44 L103,28 L136,32 L169,16 L196,9" fill="none" stroke="#cf5109" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"/>
                </svg>
                <?php // The head of the line: the last point is (196,9) of a
                      // 200x62 box, so 98% across and 14.5% down whatever the
                      // svg is stretched to. Round because it is a CSS circle
                      // and no longer inside the stretched coordinate space. ?>
                <span class="ai-chart-head" aria-hidden="true"></span>
                <?php elseif ($viz === 'flow'): ?>
                <?php // Loops slowly, because the thing it describes is
                      // always running. ?>
                <div class="ai-flow">
                  <span class="ai-flow-track"><span class="ai-flow-fill"></span></span>
                  <span class="ai-flow-node" style="--i:0"><i data-lucide="bell-ring"></i></span>
                  <span class="ai-flow-node" style="--i:1"><i data-lucide="send"></i></span>
                  <span class="ai-flow-node" style="--i:2"><i data-lucide="check"></i></span>
                </div>
                <?php elseif ($viz === 'dots'): ?>
                <?php // A field of readings with a few that matter. The wave
                      // sweeps; the three flagged dots stay lit. ?>
                <div class="ai-dots">
                  <?php for ($d = 0; $d < 30; $d++): ?>
                  <span<?= in_array($d, [8, 16, 23], true) ? ' class="is-flag"' : '' ?> style="--i:<?= $d ?>"></span>
                  <?php endfor; ?>
                </div>
                <?php else: ?>
                <?php // Sweeps once and stays there. A gauge that keeps
                      // resetting reads as a loading state, not a result. ?>
                <div class="ai-gauge">
                  <svg viewBox="0 0 120 64" role="presentation" focusable="false">
                    <path class="ai-gauge-track" pathLength="100" d="M16,56 A44,44 0 0 1 104,56" fill="none" stroke="#e8eaed" stroke-width="8" stroke-linecap="round"/>
                    <path class="ai-gauge-fill" pathLength="100" d="M16,56 A44,44 0 0 1 104,56" fill="none" stroke="#f28c28" stroke-width="8" stroke-linecap="round"/>
                  </svg>
                  <span class="ai-gauge-label">Same-day</span>
                </div>
                <?php endif; ?>
              </div>
              <h3><i data-lucide="<?= ep_h($icon) ?>" aria-hidden="true"></i><?= ep_h($title) ?></h3>
              <p><?= ep_h($text) ?></p>
            </article>
            <?php endforeach; ?>
          </div>
        </div>
      </section>

  <!-- Product showcase -->
      <?php
      /*
       * The product, module by module -- ten real screens, one per tab.
       * 'spot' on each step is [x, y, w, h] as percentages of THAT tab's
       * own screenshot, not of the frame -- two of the ten are not 16:9,
       * so with object-fit: contain the image does not fill the frame and
       * js/showcase.js converts before it draws. A tab can walk through
       * more than one panel (the dashboard tab has two steps); the rest
       * have one each.
       *
       * Editable from Admin -> Homepage Showcase. ep_get_home_showcase_tabs()
       * reads ep_home_showcase_tabs/_steps and falls back to the page's
       * original content (includes/home-sections-defaults.php) if those
       * tables are ever empty, so an unmigrated database still renders
       * exactly what shipped here.
       */
      $showcase = ep_get_home_showcase_tabs();
      ?>
  <section class="section section--dark showcase" id="showcase">
    <div class="container">
      <div class="section-header reveal">
        <span class="section-label">AI Features in EduPortal</span>
        <h2 class="section-title"><?= ep_h(ep_copy('home_showcase_heading', 'See the software, not a brochure')) ?></h2>
        <p class="section-subtitle"><?= ep_h(ep_copy('home_showcase_sub', 'Ten screens out of the running product, one per module. Pick one — or let it walk you through.')) ?></p>
      </div>

      <div class="showcase-layout reveal" id="showcaseRoot">
        <?php // Real tabs: arrow keys move between them, Enter and Space
              // select, and each one owns the screen and the panel it names.
              // The auto-play in js/showcase.js drives the same code path a
              // click does. ?>
        <div class="showcase-tabs" role="tablist" aria-label="EduPortal modules">
          <?php foreach ($showcase as $i => $sc): ?>
          <button type="button"
                  class="showcase-tab<?= $i === 0 ? ' is-active' : '' ?>"
                  role="tab"
                  id="sc-tab-<?= $i ?>"
                  aria-controls="sc-panel-<?= $i ?>"
                  aria-selected="<?= $i === 0 ? 'true' : 'false' ?>"
                  tabindex="<?= $i === 0 ? '0' : '-1' ?>"
                  data-sc="<?= $i ?>"
                  data-steps="<?= ep_h((string) json_encode($sc['steps'])) ?>">
            <i data-lucide="<?= ep_h($sc['icon']) ?>" aria-hidden="true"></i>
            <span><?= ep_h($sc['label']) ?></span>
            <span class="showcase-tab-bar" aria-hidden="true"></span>
          </button>
          <?php endforeach; ?>
        </div>

        <div class="showcase-main">
          <div class="showcase-stage">
            <?php /*
             * All ten screens are in the markup, stacked, and the active one
             * is the only one at full opacity -- so the switch is a
             * cross-fade rather than a swap of src, which would flash white
             * while the next file loaded.
             *
             * The first is eager because it is what the section opens on;
             * the rest are lazy, so they arrive as the section does instead
             * of competing with the hero.
             */ ?>
            <div class="showcase-shots">
              <?php foreach ($showcase as $i => $sc): ?>
              <img src="<?= ep_h(ep_asset_url('assets/showcase/' . $sc['shot'])) ?>"
                   alt="<?= ep_h($sc['alt']) ?>"
                   class="showcase-img<?= $i === 0 ? ' is-active' : '' ?>"
                   width="<?= (int) $sc['w'] ?>" height="<?= (int) $sc['h'] ?>"
                   <?= $i === 0 ? 'fetchpriority="high"' : 'loading="lazy"' ?>
                   decoding="async">
              <?php endforeach; ?>
              <?php // Drawn inside the same layer as the images, so it pans
                    // and scales with them instead of drifting off the panel
                    // it is pointing at. Its border divides by --s, so a 2.6x
                    // zoom does not give a 2.6x border. ?>
              <span class="showcase-spot" id="showcaseSpot" aria-hidden="true"></span>
            </div>
            <?php // One toast element, re-filled per tab. Every line in it is
                  // a figure you can read in the screenshot behind it. ?>
            <div class="showcase-toast" id="showcaseToast" aria-hidden="true">
              <span class="showcase-toast-icon"><i data-lucide="activity"></i></span>
              <span class="showcase-toast-body"><b></b><span></span></span>
            </div>
          </div>

          <div class="showcase-panels">
            <?php foreach ($showcase as $i => $sc): ?>
            <div class="showcase-panel<?= $i === 0 ? ' is-active' : '' ?>"
                 role="tabpanel"
                 id="sc-panel-<?= $i ?>"
                 aria-labelledby="sc-tab-<?= $i ?>">
              <h3><?= ep_h($sc['title']) ?></h3>
              <p><?= ep_h($sc['text']) ?></p>
            </div>
            <?php endforeach; ?>
          </div>
        </div>
      </div>
    </div>
  </section>

  <!-- Module ecosystem -->
      

  <!-- Multi-campus -->
      <?php
      /*
       * Many campuses in, one consolidated view out.
       *
       * Deliberately NOT another ring. The ecosystem section above is a hub
       * with everything around it, and repeating that shape here would make
       * the two sections look like the same diagram drawn twice. This one
       * reads left to right because that is the actual direction of the
       * claim: five campuses feed one platform, and the platform gives back
       * five consolidated views. The arrows only ever point one way.
       *
       * The campus cards carry no invented numbers. A count of students per
       * campus would be a made-up figure on the most visited page of the
       * site; "Live" describes the connection the diagram is about, and
       * nothing more.
       *
       * Geometry: both columns are five equal rows and each card is centred
       * in its row, so row i's centre sits at exactly (i + 0.5) / 5 of the
       * column height whatever the cards contain. That is what lets the
       * connector coordinates below be constants rather than something
       * measured in script on every resize.
       *
       * Both lists come from ep_home_multicampus_items (admin: Pages ->
       * Home Page -> Multi-Campus Panel) via ep_get_home_multicampus(),
       * which falls back to the original five-and-five if that table is
       * ever empty. The "five equal rows" geometry above is not recalculated
       * from the live row count -- the admin page says so -- so the
       * connector lines below still assume five of each regardless of what
       * is actually fetched.
       */
      $mc = ep_get_home_multicampus();
      $mcCampuses = $mc['campuses'];
      $mcCentral = $mc['hub'];
      // Row centres, as percentages -- 10, 30, 50, 70, 90.
      $mcRow = static fn(int $i): float => ($i + 0.5) * (100 / 5);
      ?>
  <section class="section multi-campus" id="multi-campus">
    <div class="container">
      <div class="section-header reveal">
        <span class="section-label">Multi-campus</span>
        <h2 class="section-title"><?= ep_h(ep_copy('home_mc_heading', 'One Platform for Every Campus')) ?></h2>
        <p class="section-subtitle"><?= ep_h(ep_copy('home_mc_sub', 'Each campus runs its own day — its own staff, classes and fee structure — while the head office sees all of them together, and every campus head sees only their own.')) ?></p>
      </div>

      <div class="mc-stage reveal" id="mcStage">
        <div class="mc-col mc-col--campus">
          <?php foreach ($mcCampuses as $i => $name): ?>
          <div class="mc-campus" style="--i:<?= $i ?>">
            <span class="mc-campus-icon" aria-hidden="true"><i data-lucide="building-2"></i></span>
            <span class="mc-campus-name"><?= ep_h($name) ?></span>
            <span class="mc-live"><span class="mc-live-dot" aria-hidden="true"></span>Live</span>
          </div>
          <?php endforeach; ?>
        </div>

        <div class="mc-link">
          <?php /*
           * The connectors. preserveAspectRatio="none" lets the 0-100 box
           * stretch to whatever width this column ends up, and
           * non-scaling-stroke keeps the line 1px through that stretch.
           * pathLength="100" puts every curve on the same dash scale, so one
           * keyframe moves all ten pulses at the same apparent speed.
           */ ?>
          <svg class="mc-web" viewBox="0 0 100 100" preserveAspectRatio="none" aria-hidden="true" focusable="false">
            <?php for ($i = 0; $i < 5; $i++): $y = $mcRow($i); ?>
            <path class="mc-line" style="--i:<?= $i ?>" pathLength="100" d="M0,<?= $y ?> C28,<?= $y ?> 22,50 50,50"/>
            <path class="mc-line" style="--i:<?= $i ?>" pathLength="100" d="M50,50 C78,50 72,<?= $y ?> 100,<?= $y ?>"/>
            <?php endfor; ?>
            <?php for ($i = 0; $i < 5; $i++): $y = $mcRow($i); ?>
            <path class="mc-pulse" style="--i:<?= $i ?>" pathLength="100" d="M0,<?= $y ?> C28,<?= $y ?> 22,50 50,50"/>
            <path class="mc-pulse mc-pulse--out" style="--i:<?= $i ?>" pathLength="100" d="M50,50 C78,50 72,<?= $y ?> 100,<?= $y ?>"/>
            <?php endfor; ?>
          </svg>
          <div class="mc-hub">
            <span class="mc-hub-ring" aria-hidden="true"></span>
            <span class="mc-hub-mark"><?= ep_h(ep_setting('site_name', 'EduPortal')) ?></span>
            <span class="mc-hub-sub">Head office</span>
          </div>
        </div>

        <div class="mc-col mc-col--central">
          <?php foreach ($mcCentral as $i => [$icon, $title, $text]): ?>
          <div class="mc-central" style="--i:<?= $i ?>">
            <span class="mc-central-icon" aria-hidden="true"><i data-lucide="<?= ep_h($icon) ?>"></i></span>
            <span class="mc-central-body">
              <b><?= ep_h($title) ?></b>
              <span><?= ep_h($text) ?></span>
            </span>
          </div>
          <?php endforeach; ?>
        </div>
      </div>

      <p class="mc-note reveal">
        <i data-lucide="shield-check" aria-hidden="true"></i>
        <span>Per-campus roles: a campus head sees their own campus, the group sees all of them.</span>
        <a href="<?= ep_h(ep_feature_url('multi-campus-management.php')) ?>">How multi-campus works<i data-lucide="arrow-right" aria-hidden="true"></i></a>
      </p>
    </div>
  </section>

  <?php
      /*
       * Every module, and the fact that they are one system.
       *
       * The claim this section makes is not "there are this many of these" --
       * the grid near the top of the page already said that. It is that they
       * share a database, which is why a fee posted in accounts appears on
       * the student's profile and in the parent's app without anyone copying
       * it across. A ring around a single hub is the shape of that sentence.
       *
       * Built from real DOM nodes rather than SVG text: the labels are
       * selectable, translatable and readable by a screen reader, and the
       * same elements reflow into a plain grid on a phone, where a ring this
       * size would be unreadable. Only the connecting lines are SVG, and
       * they are decoration -- aria-hidden, and the section makes complete
       * sense with them switched off.
       *
       * Positions are worked out once here and used twice: the CSS places
       * each chip at (--x, --y), and the same numbers are the endpoints of
       * that chip's line. One source of truth, so the lines cannot drift off
       * the things they connect.
       *
       * Three rings on one WIDE stage (1.6:1, not square) -- the stage
       * spends the side space a square one left empty on a desktop screen,
       * and as a side effect a chip near the top or bottom of the ring
       * sits proportionally closer to the hub than one at the same radius
       * out to the side, which is what actually pulls the ring's weight
       * toward the two sides rather than stacking it above and below the
       * hub.
       *
       * This is a curated set, not the full feature list the page above
       * this section already renders in full. Moved to three (narrower)
       * rings from an earlier two (wider) rings specifically so the chip
       * itself could be wider without chips touching -- "Digital
       * Attendance" and "Bank Integration" are long enough that the old
       * two-ring chip width could not show either in full no matter how
       * the rest of the sizing was tuned, and a chip that is own to a
       * fixed width but too narrow for its own label has to either widen
       * or ellipsis; this is the widen half of that choice. Radii are set
       * by how many chips a ring holds, not by theme: a chip is a fixed
       * size, so a ring close to the hub has room for fewer of them
       * before adjacent chips touch, and a ring near the edge of the
       * stage cannot grow past the point where a chip on it would run off
       * the stage altogether -- both checked by brute force against the
       * actual chip box and the actual (wide, not square) stage shape,
       * not eyeballed. Every ring after the first is rotated so its chips
       * sit in the gaps of the ring inside it rather than lining up
       * radially with them, which is the other half of avoiding overlap.
       *
       * Editable from Admin -> Homepage Ecosystem -- both which nodes are
       * on a ring and, with a clear warning attached, the ring's own
       * radius/rotation. ep_get_home_ecosystem_rings() reads
       * ep_home_ecosystem_rings/_nodes and falls back to the ring layout
       * above (includes/home-sections-defaults.php) if those tables are
       * ever empty.
       */
      $ecoRings = ep_get_home_ecosystem_rings();

      // Flatten to chips with coordinates. Angles start at the top and run
      // clockwise, which is the order the eye reads a ring in.
      $ecoNodes = [];
      foreach ($ecoRings as [$radius, $offset, $mods]) {
          $step = 360 / count($mods);
          foreach ($mods as $i => [$icon, $label]) {
              $deg = -90 + $offset + $i * $step;
              $rad = deg2rad($deg);
              $ecoNodes[] = [
                  'icon'  => $icon,
                  'label' => $label,
                  'x'     => round(50 + $radius * cos($rad), 3),
                  'y'     => round(50 + $radius * sin($rad), 3),
              ];
          }
      }
      ?>
  <section class="section section--dark ecosystem" id="ecosystem">
    <div class="container">
      <div class="section-header reveal">
        <span class="section-label">The ecosystem</span>
        <h2 class="section-title"><?= ep_h(ep_copy('home_eco_heading', 'One Platform. Every School Workflow.')) ?></h2>
        <?php // No subheading here by default. The ring names every
              // module and the heading already makes the claim, so the
              // paragraph was saying a third time what the picture says
              // better. Still editable: put copy in CMS -> Settings ->
              // Home Page and it renders again. ?>
        <?php $ecoSub = trim(ep_copy('home_eco_sub', '')); ?>
        <?php if ($ecoSub !== ''): ?>
        <p class="section-subtitle"><?= ep_h($ecoSub) ?></p>
        <?php endif; ?>
      </div>

      <div class="eco-stage reveal" id="ecoStage">
        <?php /*
         * The lines. pathLength="100" normalises every path to the same
         * length in dash units, so one keyframe sends a pulse along every
         * one of them at the same apparent speed however long each one is --
         * without it the short inner lines would fire visibly faster.
         */ ?>
        <?php // preserveAspectRatio="none": the stage is wider than it is
              // tall, and without this the svg would keep its 100x100
              // viewBox circular and letterbox inside the wide box instead
              // of stretching to fill it -- which would leave the lines and
              // orbits pointing at a circle that no longer matches where
              // the HTML chips actually sit (they are positioned by plain
              // CSS percentages of the same box, which stretch by default). ?>
        <svg class="eco-web" viewBox="0 0 100 100" preserveAspectRatio="none" aria-hidden="true" focusable="false">
          <?php // The three orbits the modules sit on. Without them the ring
                // reads as chips that happen to be arranged in circles; with
                // them it reads as three rings, which is what the grouping
                // actually means. ?>
          <circle class="eco-orbit" cx="50" cy="50" r="19.0957"/>
          <circle class="eco-orbit" cx="50" cy="50" r="30.8263"/>
          <circle class="eco-orbit" cx="50" cy="50" r="42.082"/>
          <?php foreach ($ecoNodes as $i => $node): ?>
          <line class="eco-line" style="--i:<?= $i ?>" x1="50" y1="50" x2="<?= $node['x'] ?>" y2="<?= $node['y'] ?>" pathLength="100"/>
          <?php endforeach; ?>
          <?php foreach ($ecoNodes as $i => $node): ?>
          <line class="eco-pulse" style="--i:<?= $i ?>" x1="50" y1="50" x2="<?= $node['x'] ?>" y2="<?= $node['y'] ?>" pathLength="100"/>
          <?php endforeach; ?>
        </svg>

        <div class="eco-hub">
          <span class="eco-hub-ring" aria-hidden="true"></span>
          <span class="eco-hub-ring eco-hub-ring--2" aria-hidden="true"></span>
          <span class="eco-hub-mark"><?= ep_h(ep_setting('site_name', 'EduPortal')) ?></span>
          <span class="eco-hub-sub">One database</span>
        </div>

        <?php // The modules themselves: a real list, which is what a screen
              // reader reads out and what a phone shows as a grid. ?>
        <ul class="eco-nodes">
          <?php foreach ($ecoNodes as $i => $node): ?>
          <li class="eco-node" style="--x:<?= $node['x'] ?>%;--y:<?= $node['y'] ?>%;--i:<?= $i ?>" title="<?= ep_h($node['label']) ?>">
            <i data-lucide="<?= ep_h($node['icon']) ?>" aria-hidden="true"></i>
            <span><?= ep_h($node['label']) ?></span>
          </li>
          <?php endforeach; ?>
        </ul>
      </div>
    </div>
  </section>

  <!-- Analytics -->
  <section class="section section--alt analytics" id="analytics">
    <div class="container">
      <div class="section-header section-header--split reveal">
        <span class="section-label">Analytics</span>
        <h2 class="section-title"><?= ep_h(ep_copy('home_analytics_heading', 'Real-time Analytics for Better Decisions')) ?></h2>
        <p class="section-subtitle"><?= ep_h(ep_copy('home_analytics_sub', 'Attendance, collection, performance and enrolment on one screen, updating as the day happens rather than at the end of the month.')) ?></p>
      </div>
      <?php // Every figure in the cards below is made up, so the page says
            // so. These are what the dashboard looks like, not what any
            // school using it has achieved -- and a marketing page is
            // exactly where an invented number gets mistaken for a result. ?>
      <p class="analytics-sample reveal">
        <i data-lucide="info" aria-hidden="true"></i>
        Sample dashboard. The figures shown are illustrative, not customer data.
      </p>
      <div class="analytics-grid reveal">
        <?php
        /*
         * The KPI strip.
         *
         * The three chart cards below each held one number and a shape, and
         * the section opened straight onto them -- so the first thing a
         * visitor met was a chart with no headline figures, and the cards
         * carried a lot of white space under charts that did not need it.
         * A dashboard opens on its totals; this is that row.
         *
         * Every figure is illustrative, which the line above the grid says
         * plainly. The sparklines reuse .chart-line-path, so they draw
         * themselves with the same animation as the big charts rather than
         * introducing a second one.
         *
         * Rows come from ep_home_analytics_kpis (admin: Pages -> Home Page
         * -> Analytics KPI Strip) via ep_get_home_analytics_kpis(), which
         * formats "shown" and falls back to the original four KPIs if that
         * table is ever empty. .analytics-kpi-icon--0..3 below still colours
         * by position for exactly four cards -- the admin page says so.
         */
        // [icon, label, shown, count-to, decimals, group, prefix, suffix, dir, foot, sparkline]
        $anKpis = ep_get_home_analytics_kpis();
        ?>
        <?php foreach ($anKpis as $i => [$icon, $label, $shown, $to, $dec, $group, $prefix, $suffix, $dir, $foot, $spark]): ?>
        <div class="analytics-card analytics-kpi" style="--i:<?= $i ?>">
          <div class="analytics-kpi-top">
            <span class="analytics-kpi-icon analytics-kpi-icon--<?= $i ?>" aria-hidden="true"><i data-lucide="<?= ep_h($icon) ?>"></i></span>
            <span class="analytics-kpi-label"><?= ep_h($label) ?></span>
          </div>
          <span class="analytics-kpi-value"
                data-count-to="<?= ep_h((string) $to) ?>"
                <?= $group !== '' ? 'data-count-group="1"' : '' ?>
                <?= $prefix !== '' ? 'data-count-prefix="' . ep_h($prefix) . '"' : '' ?>
                <?= $suffix !== '' ? 'data-count-suffix="' . ep_h($suffix) . '"' : '' ?>
                <?= $dec > 0 ? 'data-count-decimals="' . (int) $dec . '"' : '' ?>><?= ep_h($shown) ?></span>
          <span class="analytics-kpi-foot <?= ep_h($dir) ?>"><?= $dir === 'up' ? '&#9650;' : '&#9660;' ?> <?= ep_h($foot) ?></span>
          <div class="analytics-kpi-spark" aria-hidden="true">
            <svg viewBox="0 0 140 30" width="100%" height="100%" preserveAspectRatio="none">
              <path class="chart-line-path" pathLength="100" d="<?= ep_h($spark) ?>" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
            </svg>
          </div>
        </div>
        <?php endforeach; ?>
        <div class="analytics-card analytics-card--lead" style="--i:4">
          <div class="analytics-card-head">
            <h3>Student Attendance</h3>
            <div class="analytics-metric"><span data-count-to="78.6" data-count-decimals="1" data-count-suffix="%">78.6%</span><small class="down">↓ 6.4% today</small></div>
          </div>
          <div class="chart-line">
            <svg viewBox="0 0 280 100" width="100%" height="100%" preserveAspectRatio="none">
              <defs><linearGradient id="ag1" x1="0" y1="0" x2="0" y2="1"><stop offset="0%" stop-color="#6366f1" stop-opacity=".3"/><stop offset="100%" stop-color="#6366f1" stop-opacity="0"/></linearGradient></defs>
              <path class="chart-line-area" d="M0,70 L40,55 L80,60 L120,40 L160,45 L200,25 L240,30 L280,15 L280,100 L0,100 Z" fill="url(#ag1)"/>
              <path class="chart-line-path" pathLength="100" d="M0,70 L40,55 L80,60 L120,40 L160,45 L200,25 L240,30 L280,15" fill="none" stroke="#6366f1" stroke-width="2.5"/>
            </svg>
          </div>
        </div>
        <div class="analytics-card" style="--i:5">
          <div class="analytics-card-head">
            <h3>Monthly Revenue</h3>
            <div class="analytics-metric"><span data-count-to="72" data-count-suffix="%">72%</span><small>Collected</small></div>
          </div>
          <div class="chart-donut">
            <?php // r=15.9 gives a circumference of very nearly 100, which is
                  // why the dash array can be read as a percentage directly. ?>
            <svg viewBox="0 0 36 36"><circle cx="18" cy="18" r="15.9" fill="none" stroke="#e8eaed" stroke-width="3"/><circle class="chart-donut-arc" cx="18" cy="18" r="15.9" fill="none" stroke="#f28c28" stroke-width="3" stroke-dasharray="72 100" stroke-linecap="round"/></svg>
            <div class="chart-donut-label"><span data-count-to="72" data-count-suffix="%">72%</span><small>Collected</small></div>
          </div>
        </div>
        <div class="analytics-card" style="--i:6">
          <div class="analytics-card-head">
            <h3>Fee Collection</h3>
            <div class="analytics-metric"><span data-count-to="672" data-count-prefix="Rs. " data-count-suffix="K">Rs. 672K</span><small>Today</small></div>
          </div>
          <div class="chart-bars">
            <span style="height:45%"></span><span style="height:70%"></span><span style="height:55%"></span><span style="height:90%"></span><span style="height:65%"></span><span style="height:80%"></span>
          </div>
        </div>
        <?php
        /*
         * Student performance and enrolment: the two views this dashboard
         * did not have, and the last two of the five the section claims to
         * show. Enrolment spans two columns so the second row fills
         * evenly -- five equal cards in a three-column grid would leave a
         * hole, and a wider box suits a twelve-month trend anyway.
         *
         * Both are built from the card and chart classes already in this
         * stylesheet. Only the grade bars are new, because a distribution
         * is the one shape the existing three charts cannot draw.
         */
        $anGrades = [['A', 34], ['B', 28], ['C', 22], ['D', 11], ['E', 5]];
        ?>
        <div class="analytics-card" style="--i:7">
          <div class="analytics-card-head">
            <h3>Student Performance</h3>
            <div class="analytics-metric"><span data-count-to="74" data-count-suffix="%">74%</span><small>Average grade</small></div>
          </div>
          <div class="chart-grades">
            <?php foreach ($anGrades as $i => [$band, $pct]): ?>
            <div class="grade-row" style="--i:<?= $i ?>">
              <span class="grade-band"><?= ep_h($band) ?></span>
              <span class="grade-track"><span class="grade-fill" style="--w:<?= $pct ?>%"></span></span>
              <span class="grade-pct"><?= $pct ?>%</span>
            </div>
            <?php endforeach; ?>
          </div>
        </div>
        <div class="analytics-card analytics-card--span2" style="--i:8">
          <div class="analytics-card-head">
            <h3>Enrollment</h3>
            <div class="analytics-metric"><span data-count-to="1284" data-count-group="1">1,284</span><small>↑ 118 this month</small></div>
          </div>
          <div class="chart-line chart-line--tall">
            <svg viewBox="0 0 280 100" width="100%" height="100%" preserveAspectRatio="none">
              <defs><linearGradient id="ag2" x1="0" y1="0" x2="0" y2="1"><stop offset="0%" stop-color="#f28c28" stop-opacity=".32"/><stop offset="100%" stop-color="#f28c28" stop-opacity="0"/></linearGradient></defs>
              <path class="chart-line-area" d="M0,82 L28,76 L56,78 L84,64 L112,58 L140,60 L168,46 L196,38 L224,40 L252,26 L280,18 L280,100 L0,100 Z" fill="url(#ag2)"/>
              <path class="chart-line-path" pathLength="100" d="M0,82 L28,76 L56,78 L84,64 L112,58 L140,60 L168,46 L196,38 L224,40 L252,26 L280,18" fill="none" stroke="#f28c28" stroke-width="2.5" stroke-linejoin="round" stroke-linecap="round"/>
            </svg>
          </div>
        </div>
        <?php
        /*
         * Top classes by attendance.
         *
         * The third card on the Enrollment row. That row used to be two
         * cards in a three-column grid with Enrollment stretched across two
         * of them, which gave a twelve-month line 767px of width to draw
         * eleven points in -- a lot of card for very little chart. A ranked
         * list is the one shape the other cards do not already use, and it
         * is the obvious question to ask next to an attendance average.
         *
         * Illustrative, like everything else in this grid.
         */
        $anTopClasses = [['10-A', 96], ['9-B', 94], ['8-A', 91], ['7-C', 89], ['6-B', 86]];
        ?>
        <div class="analytics-card analytics-rank" style="--i:9">
          <div class="analytics-card-head">
            <h3>Top Classes</h3>
            <span class="analytics-caption">Attendance &middot; last 30 days</span>
          </div>
          <ol class="rank-list">
            <?php foreach ($anTopClasses as $i => [$cls, $pct]): ?>
            <li class="rank-row" style="--i:<?= $i ?>">
              <span class="rank-pos"><?= $i + 1 ?></span>
              <span class="rank-name">Class <?= ep_h($cls) ?></span>
              <span class="rank-track"><span class="rank-fill" style="--w:<?= $pct ?>%"></span></span>
              <span class="rank-pct"><?= $pct ?>%</span>
            </li>
            <?php endforeach; ?>
          </ol>
        </div>
        <div class="analytics-card analytics-card-wide analytics-activity" style="--i:10">
          <div class="activity-top">
            <h3>Recent Activities <span class="activity-live"><i aria-hidden="true"></i>Live</span></h3>
            <span class="activity-viewall" aria-hidden="true">View all</span>
          </div>
          <div class="activity-layout">
            <div class="activity-list">
              <div class="activity-item" style="--i:0">
                <div class="activity-avatar activity-avatar--fee"><i data-lucide="wallet" style="width:16px"></i></div>
                <div class="activity-text"><strong>Fee payment received</strong><span>Parent — Grade 8</span></div>
                <div class="activity-meta"><em class="activity-tag activity-tag--fee">Paid</em><time>2 min ago</time></div>
              </div>
              <div class="activity-item" style="--i:1">
                <div class="activity-avatar activity-avatar--att"><i data-lucide="clipboard-check" style="width:16px"></i></div>
                <div class="activity-text"><strong>Attendance marked</strong><span>Mr. Davis — Class 10A</span></div>
                <div class="activity-meta"><em class="activity-tag activity-tag--att">Done</em><time>15 min ago</time></div>
              </div>
              <div class="activity-item" style="--i:2">
                <div class="activity-avatar activity-avatar--adm"><i data-lucide="user-plus" style="width:16px"></i></div>
                <div class="activity-text"><strong>New admission request</strong><span>Admissions Portal</span></div>
                <div class="activity-meta"><em class="activity-tag activity-tag--adm">New</em><time>1 hr ago</time></div>
              </div>
              <div class="activity-item" style="--i:3">
                <div class="activity-avatar activity-avatar--rep"><i data-lucide="file-text" style="width:16px"></i></div>
                <div class="activity-text"><strong>Report card published</strong><span>Term 2 — All Grades</span></div>
                <div class="activity-meta"><em class="activity-tag activity-tag--rep">Sent</em><time>3 hrs ago</time></div>
              </div>
              <div class="activity-item" style="--i:4">
                <div class="activity-avatar activity-avatar--sms"><i data-lucide="message-square" style="width:16px"></i></div>
                <div class="activity-text"><strong>Fee reminder SMS sent</strong><span>Accounts — 42 parents</span></div>
                <div class="activity-meta"><em class="activity-tag activity-tag--sms">Sent</em><time>5 hrs ago</time></div>
              </div>
              <div class="activity-item" style="--i:5">
                <div class="activity-avatar activity-avatar--tt"><i data-lucide="calendar-clock" style="width:16px"></i></div>
                <div class="activity-text"><strong>Timetable updated</strong><span>Ms. Farah — Class 9B</span></div>
                <div class="activity-meta"><em class="activity-tag activity-tag--tt">Edited</em><time>Yesterday</time></div>
              </div>
            </div>
            <aside class="activity-summary">
              <div class="activity-stat"><strong>17</strong><span>Pending alerts today</span></div>
              <div class="activity-stat activity-stat--blue"><strong>118</strong><span>New admissions this month</span></div>
              <div class="activity-stat"><strong>Live</strong><span>Synced with EduPortal ERP</span></div>
            </aside>
          </div>
        </div>
      </div>
    </div>
  </section>

  <!-- Why Choose Us -->
  <section class="section why-choose" id="why">
    <div class="container">
      <div class="section-header section-header--left reveal">
        <span class="section-label">Why EduPortal</span>
        <h2 class="section-title">Why Schools Choose EduPortal</h2>
        <p class="section-subtitle">Built for scale, security, and simplicity — from single campuses to multi-branch districts.</p>
      </div>
      <?php // Editable from Admin -> Homepage Cards -> Why Choose Us. Two
            // cards ("Real Support", "Proven at Scale") carry a live value
            // in their wording; ep_get_home_icon_cards() substitutes it
            // into the stored text, so that stays live even though the
            // wording itself is now admin-edited. ?>
      <div class="why-grid reveal">
        <?php foreach (ep_get_home_icon_cards('why_choose') as $card): ?>
        <div class="why-card"><i data-lucide="<?= ep_h($card['icon']) ?>" style="width:28px"></i><h3><?= ep_h($card['title']) ?></h3><p><?= ep_h($card['body']) ?></p></div>
        <?php endforeach; ?>
      </div>
    </div>
  </section>

  <!-- Mobile Apps -->
  <section class="section mobile-apps" id="mobile-apps">
    <div class="container">
      <div class="mobile-apps-grid reveal">
        <div class="mobile-apps-content">
          <span class="section-label">Mobile Apps</span>
          <h2 class="section-title">Powerful Mobile Apps for Students, Teachers &amp; Executives</h2>
          <p class="section-subtitle">Stay connected anywhere with native Android apps — push alerts, live dashboards, and role-based access built for every stakeholder in your school ecosystem.</p>
          <div class="mobile-roles">
            <button type="button" class="mobile-role mobile-role--accent" data-role="parents" aria-pressed="true">Parents</button>
            <button type="button" class="mobile-role" data-role="teachers" aria-pressed="false">Teachers</button>
            <button type="button" class="mobile-role" data-role="students" aria-pressed="false">Students</button>
            <button type="button" class="mobile-role" data-role="executives" aria-pressed="false">Executives</button>
          </div>
          <?php // Editable from Admin -> Homepage Cards -> Mobile Apps — Perks. ?>
          <div class="mobile-perks">
            <?php foreach (ep_get_home_icon_cards('mobile_perks') as $perk): ?>
            <div class="mobile-perk">
              <div class="mobile-perk-icon"><i data-lucide="<?= ep_h($perk['icon']) ?>"></i></div>
              <div><h3><?= ep_h($perk['title']) ?></h3><p><?= ep_h($perk['body']) ?></p></div>
            </div>
            <?php endforeach; ?>
          </div>
          <a href="https://play.google.com/store/apps/details?id=com.educationportal" target="_blank" rel="noopener noreferrer" class="feature-link" style="margin-top:1.25rem;display:inline-flex">Download on Google Play <i data-lucide="arrow-right" style="width:14px"></i></a>
        </div>
        <div class="app-showcase app-showcase--lg">
          <?php
          // The sliders, in the order the chips appear. "roles" lists the
          // chips that open each one -- Students have no screens of their
          // own yet, so they share the parents' slider. Editable from Admin
          // -> Pages -> Home Page -> App Slider Images; ep_get_home_app_sliders()
          // falls back to the original 3 sliders / 21 screens if the tables
          // are ever empty.
          $appSliders = ep_get_home_app_sliders();
          // Shown before a role is picked, and if JavaScript is off (see
          // role-slider.js's own comment). Editable from the same admin
          // section as the sliders above, just above the slider list.
          $appDefaultImage = trim((string) ep_setting('home_app_default_image', '')) ?: 'assets/home-page-app.png';
          ?>
          <img id="appShowcaseDefault" src="<?= ep_h(ep_asset_url($appDefaultImage)) ?>" alt="EduPortal mobile app for parents, teachers, and school executives" width="942" height="1670" loading="lazy" decoding="async">
          <?php foreach ($appSliders as $sl): ?>
          <?php $slW = $sl['w'] ?? 941; $slH = $sl['h'] ?? 1672; ?>
          <div class="app-slider" data-roles="<?= ep_h($sl['roles']) ?>" style="--ar: <?= $slW ?> / <?= $slH ?>" role="group" aria-roledescription="carousel" aria-label="<?= ep_h($sl['label']) ?>" hidden>
            <div class="app-slider-track">
              <?php foreach ($sl['slides'] as $i => [$path, $alt]): ?>
              <img src="<?= ep_h(ep_asset_url($path)) ?>" alt="<?= ep_h($alt) ?>" width="<?= $slW ?>" height="<?= $slH ?>" loading="lazy" decoding="async"<?= $i === 0 ? '' : ' aria-hidden="true"' ?>>
              <?php endforeach; ?>
            </div>
            <button type="button" class="app-slider-btn app-slider-prev" aria-label="Previous screen"><i data-lucide="chevron-left" aria-hidden="true"></i></button>
            <button type="button" class="app-slider-btn app-slider-next" aria-label="Next screen"><i data-lucide="chevron-right" aria-hidden="true"></i></button>
            <div class="app-slider-dots">
              <?php foreach ($sl['slides'] as $i => $slide): ?>
              <button type="button" class="app-slider-dot<?= $i === 0 ? ' is-active' : '' ?>" aria-label="Show screen <?= $i + 1 ?>"></button>
              <?php endforeach; ?>
            </div>
            <span class="app-slider-status" role="status" aria-live="polite"></span>
          </div>
          <?php endforeach; ?>
        </div>
      </div>
        <p class="section-next reveal"><a href="<?= ep_h(ep_url('videos.php')) ?>">Watch principals using it <i data-lucide="arrow-right" aria-hidden="true"></i></a></p>
    </div>
  </section>
  <!-- Testimonials -->
  <section class="section section--alt testimonials" id="testimonials">
    <div class="container">
      <div class="section-header reveal">
        <span class="section-label">Testimonials</span>
        <h2 class="section-title">What Our Users Say</h2>
        <p class="section-subtitle">Real stories from principals, directors, and school owners across Pakistan.</p>
      </div>
      <?php if ($homeTestimonials): ?>
      <div class="testimonial-grid reveal">
        <?php foreach ($homeTestimonials as $v):
          $vType     = ep_video_type($v);
          $thumbUrl  = ep_video_thumbnail_url($v);
          $fileUrl   = ep_video_file_url($v);
          if ($vType === 'upload' && $fileUrl === '') { $vType = 'youtube'; }
          $subtitle  = ep_video_subtitle($v);
          $ytId      = ep_h($v['youtube_video_id'] ?? '');
          $ytStart   = (int) ($v['youtube_start_seconds'] ?? 0);
          // Real destination for the card, mirroring videos.php:83-90. With JS
          // the inline openVideo() handler calls preventDefault() and opens the
          // modal, so this href never fires; without JS the card becomes an
          // ordinary link to the video rather than a dead <article
          // role="button"> that did nothing when clicked.
          $cardHref = '';
          if ($vType === 'youtube' && !empty($v['youtube_video_id'])) {
              $cardHref = 'https://www.youtube.com/watch?v=' . $v['youtube_video_id']
                  . ($ytStart > 0 ? '&t=' . $ytStart : '');
          } elseif ($vType === 'upload' && $fileUrl !== '') {
              $cardHref = $fileUrl;
          }
        ?>
        <a<?= $cardHref !== '' ? ' href="' . ep_h($cardHref) . '"' : ' role="button" tabindex="0"' ?> class="testimonial-card js-open-video"
          aria-label="<?= ep_h('Play testimonial from ' . $v['person_name']) ?>"
          data-video-type="<?= ep_h($vType) ?>"
          data-youtube-id="<?= $ytId ?>"
          data-youtube-start="<?= $ytStart ?>"
          data-video-src="<?= ep_h($fileUrl) ?>">
          <div class="testimonial-bg"<?= $thumbUrl ? ' data-custom-thumb="1"' : '' ?>>
            <?php if ($thumbUrl): ?>
            <img src="<?= ep_h($thumbUrl) ?>" alt="<?= ep_h($v['person_name']) ?>" width="480" height="320" loading="lazy" decoding="async">
            <?php endif; ?>
          </div>
          <span class="testimonial-play" aria-hidden="true"><span class="play-pulse"></span><i data-lucide="play"></i></span>
          <div class="testimonial-info"><strong><?= ep_h($v['person_name']) ?></strong><span><?= ep_h($subtitle) ?></span><?php if (!empty($v['description'])): ?><span class="testimonial-quote"><?= ep_h($v['description']) ?></span><?php endif; ?></div>
        </a>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>
      <?php
      /*
       * This said "See 100+ school leaders" while the table held 24 published
       * videos from 23 schools -- a figure around four times the truth, under
       * the word "real". It is counted now, so it cannot drift again, and it
       * says what it is counting.
       *
       * Counted here because this is the only place left that uses it. It
       * used to be worked out near the top of the page for the trust band,
       * which has since been removed.
       */
      $proofCounts = ep_social_proof_counts();
      ?>
      <div class="testimonials-cta reveal">
        <?php if ($proofCounts['videos'] > 0): ?>
        <p><strong>See <?= (int) $proofCounts['videos'] ?> school leaders</strong> share video feedback on how EduPortal changed the way their institution runs.</p>
        <?php else: ?>
        <p><strong>See school leaders</strong> share video feedback on how EduPortal changed the way their institution runs.</p>
        <?php endif; ?>
        <a href="videos.php" class="btn-videos">Watch All Video Reviews <i data-lucide="arrow-right" style="width:18px"></i></a>
        <p style="margin-top:1rem;font-size:0.875rem"><a href="<?= ep_h(ep_url('pricing')) ?>" class="feature-link">View pricing plans <i data-lucide="arrow-right" style="width:14px"></i></a></p>
      </div>
    </div>
  </section>

  <?php if ($homeGoogleReviews): ?>
  <!-- Google Reviews -->
  <section class="section home-google-reviews" id="google-reviews">
    <div class="container">
      <div class="section-header section-header--split reveal">
        <span class="section-label">Google Reviews</span>
        <h2 class="section-title">What Schools Say on Google</h2>
        <?php if ($homeGoogleReviewsSummary['average_rating'] !== '' && $homeGoogleReviewsSummary['total_count'] !== ''): ?>
        <p class="section-subtitle"><?= ep_h($homeGoogleReviewsSummary['average_rating']) ?> / 5 from <?= ep_h($homeGoogleReviewsSummary['total_count']) ?> Google reviews.</p>
        <?php endif; ?>
      </div>
      <p class="reviews-attribution-note reveal">Showing our 4- and 5-star Google reviews, newest first. <a href="<?= ep_h(ep_url('reviews.php')) ?>">See every review, including all ratings, on our full reviews page</a>.</p>
      <!--
        All review text below is server-rendered PHP, present in the raw
        HTML response exactly as it would be without JavaScript — the
        slider script (js/reviews-slider.js) only ever moves/animates this
        already-present markup (transform/visibility), it never fetches or
        injects review content. See STEP 20.
      -->
      <div class="reviews-slider reveal" data-reviews-slider>
        <div class="reviews-slider-viewport">
          <div class="reviews-slider-track">
            <?php foreach ($homeGoogleReviews as $r): ?>
            <article class="review-card reviews-slider-slide">
              <div class="review-card-header">
                <?php $avatarInitial = ep_h(mb_strtoupper(mb_substr($r['author_name'], 0, 1))); ?>
                <?php if (!empty($r['author_photo'])): ?>
                <?php // Falls back to the initial-letter avatar if Google's image
                      // URL has expired or is blocked, rather than showing a broken image. ?>
                <img class="review-card-avatar" src="<?= ep_h($r['author_photo']) ?>" alt="" width="44" height="44" loading="lazy" referrerpolicy="no-referrer"
                     onerror="this.style.display='none';this.nextElementSibling.style.display='flex';">
                <span class="review-card-avatar-fallback" aria-hidden="true" style="display:none"><?= $avatarInitial ?></span>
                <?php else: ?>
                <span class="review-card-avatar-fallback" aria-hidden="true"><?= $avatarInitial ?></span>
                <?php endif; ?>
                <div>
                  <div class="review-card-author"><?= ep_h($r['author_name']) ?></div>
                  <div class="review-card-stars" aria-label="<?= (int) $r['rating'] ?> out of 5 stars">
                    <?= ep_google_star_display((float) $r['rating']) ?>
                  </div>
                  <?php $reviewDateDisplay = ep_google_format_review_date($r['review_date'] ?? null); ?>
                  <?php if ($reviewDateDisplay !== ''): ?>
                  <div class="review-card-date"><?= ep_h($reviewDateDisplay) ?></div>
                  <?php endif; ?>
                </div>
              </div>
              <?php if (!empty($r['review_text'])): ?>
              <p><?= nl2br(ep_h($r['review_text'])) ?></p>
              <?php endif; ?>
              <span class="review-card-google-badge"><i data-lucide="badge-check" style="width:14px;height:14px" aria-hidden="true"></i> Google Review</span>
            </article>
            <?php endforeach; ?>
          </div>
        </div>
        <div class="reviews-slider-nav">
          <button type="button" class="reviews-slider-arrow reviews-slider-prev" aria-label="Previous reviews">
            <i data-lucide="chevron-left" aria-hidden="true"></i>
          </button>
          <div class="reviews-slider-dots" role="tablist" aria-label="Review slides"></div>
          <button type="button" class="reviews-slider-arrow reviews-slider-next" aria-label="Next reviews">
            <i data-lucide="chevron-right" aria-hidden="true"></i>
          </button>
        </div>
      </div>
      <div class="testimonials-cta reveal">
        <a href="<?= ep_h(ep_url('reviews.php')) ?>" class="btn-videos">See All Reviews <i data-lucide="arrow-right" style="width:18px"></i></a>
        <?php if ($homeGooglePlaceId !== ''): ?>
        <p style="margin-top:1rem;font-size:0.875rem">
          <a href="<?= ep_h(ep_google_maps_place_url($homeGooglePlaceId)) ?>" class="feature-link" target="_blank" rel="noopener noreferrer">View us on Google <i data-lucide="external-link" style="width:14px"></i></a>
        </p>
        <?php endif; ?>
      </div>
    </div>
  </section>
  <?php endif; ?>

  <!-- FAQs preview -->
  <section class="section section--alt home-faq" id="faqs">
    <div class="container">
      <div class="section-header section-header--left reveal">
        <span class="section-label">FAQs</span>
        <h2 class="section-title">Questions School Owners Ask</h2>
        <p class="section-subtitle">Quick answers about EduPortal school ERP in Pakistan — fees, apps, attendance, WhatsApp &amp; cloud hosting.</p>
      </div>
      <div class="home-faq-list reveal" id="homeFaqList">
        <?php foreach ($homeFaqs as $faq): ?>
        <div class="home-faq-item" data-id="<?= ep_h($faq['id']) ?>" data-category="<?= ep_h($faq['category']) ?>">
          <h3><button type="button" class="home-faq-q" aria-expanded="false">
            <span><?= ep_h($faq['q']) ?></span><i data-lucide="chevron-down"></i>
          </button></h3>
          <div class="home-faq-a"><div class="home-faq-a-inner"><p><?= ep_h($faq['a']) ?></p></div></div>
        </div>
        <?php endforeach; ?>
      </div>
      <div class="home-faq-cta reveal">
        <a href="faqs.php" class="btn btn-primary">View All FAQs <i data-lucide="arrow-right" style="width:18px"></i></a>
      </div>
    </div>
  </section>

    <?php // STORY BEAT: Conversion.
          // The page previously ended on the FAQ with no closing ask, so a
          // visitor who read to the bottom had nowhere to go. Assembled from
          // the existing system -- .section--dark carries the motivated band
          // and grain, .cta-row sets the primary/secondary relationship -- so
          // this introduces no new styling of its own. ?>
    <section class="section section--dark cta-final" id="get-started">
      <div class="container">
        <div class="section-header reveal">
          <span class="section-label">Get started</span>
          <h2 class="section-title"><?= ep_h(ep_copy('home_cta_heading', 'Ready to Transform Your School?')) ?></h2>
          <p class="section-subtitle"><?= ep_h(ep_copy('home_cta_sub', 'Bring your school operations, academics, communication and analytics together in one powerful platform.')) ?></p>
        </div>
        <div class="cta-row cta-row--center reveal">
          <?php // Book a Demo opens the lead modal, as it did before. Get
                // Started goes to Contact, which is where a school that has
                // already decided actually begins -- pointing both buttons at
                // the same modal would be two words for one action. ?>
          <button type="button" class="btn btn-primary btn-lg js-open-modal">Book a Demo <i data-lucide="arrow-right" aria-hidden="true"></i></button>
          <a href="<?= ep_h(ep_url('contact.php')) ?>" class="btn btn-outline-light btn-lg">Get Started</a>
          <?php // Pricing kept as a third, quieter path: it was one of the two
                // buttons here before, and removing the route entirely would
                // cost a visitor who is comparing plans rather than booking. ?>
          <p class="cta-note">
            Free walkthrough &middot; No card required &middot; Answers within one working day
            &middot; <a href="<?= ep_h(ep_url('pricing')) ?>">See pricing</a>
          </p>
        </div>
        <?php // The address, as a signature rather than a link: on the live
              // site this section already sits at that domain, so linking it
              // would point a visitor at the page they are standing on.
              // Editable, because the day the domain changes this should not
              // need a developer. ?>
        <p class="cta-site reveal"><i data-lucide="globe" aria-hidden="true"></i><?= ep_h(ep_copy('home_cta_site', 'www.eduportal.pk')) ?></p>
      </div>
    </section>

</main>
<?php require __DIR__ . '/includes/partials/footer.php'; ?>

  <!-- Pricing anchor (minimal) -->
  <div id="pricing" style="height:0;overflow:hidden" aria-hidden="true"></div>

  <script>
    document.addEventListener('DOMContentLoaded', () => {
      if (typeof lucide !== 'undefined') lucide.createIcons();
      if (window.initEduportalVideoThumbs) window.initEduportalVideoThumbs();
      if (window.initEduportalReviewsSlider) window.initEduportalReviewsSlider();

      // Navigation behaviour lives in js/nav.js.

      /* Scroll lock helper (fixes hero popup scrollbar) */
      let savedScrollY = 0;
      const lockScroll = () => {
        savedScrollY = window.scrollY;
        document.body.classList.add('modal-open');
        document.body.style.top = `-${savedScrollY}px`;
      };
      const unlockScroll = () => {
        if (modal.classList.contains('open') || videoModal.classList.contains('open')) return;
        document.body.classList.remove('modal-open');
        document.body.style.top = '';
        window.scrollTo(0, savedScrollY);
      };

      /* Get Started modal */
      const modal = document.getElementById('getStartedModal');
      const form = document.getElementById('getStartedForm');
      const countrySelect = document.getElementById('countryCode');
      const whatsappInput = document.getElementById('whatsapp');
      const whatsappFull = document.getElementById('whatsappFull');

      const phonePlaceholders = {
        PK: '300 1234567',
        US: '555 123 4567',
        GB: '7700 900123',
        AE: '50 123 4567',
        SA: '50 123 4567',
        IN: '98765 43210',
      };

      function changeCountryCode() {
        const iso = countrySelect?.value || 'PK';
        const dial = window.getSelectedDialCode?.(countrySelect) || '92';
        if (whatsappInput) {
          whatsappInput.placeholder = phonePlaceholders[iso] || 'Phone number';
        }
        if (whatsappFull && whatsappInput) {
          const num = whatsappInput.value.replace(/\D/g, '');
          whatsappFull.value = num ? '+' + dial + num : '';
        }
      }

      function initCountrySelect() {
        if (!countrySelect || !window.populateCountryCodeSelect) return;
        const applyDefault = (iso) => {
          window.populateCountryCodeSelect(countrySelect, iso);
          changeCountryCode();
        };
        applyDefault(window.detectDefaultCountryIso?.() || 'PK');
        countrySelect.addEventListener('change', changeCountryCode);
        whatsappInput?.addEventListener('input', changeCountryCode);
      }

      initCountrySelect();

      const openModal = (e) => {
        e?.preventDefault();
        modal.classList.add('open');
        modal.setAttribute('aria-hidden', 'false');
        lockScroll();
        mobileMenu.classList.remove('open');
        lucide?.createIcons();
        requestAnimationFrame(() => document.getElementById('instituteName')?.focus());
      };
      const closeModal = () => {
        modal.classList.remove('open');
        modal.setAttribute('aria-hidden', 'true');
        unlockScroll();
      };
      document.querySelectorAll('.js-open-modal').forEach(btn => {
        btn.addEventListener('click', openModal);
      });
      document.getElementById('modalCancel')?.addEventListener('click', closeModal);
      modal?.addEventListener('click', (e) => { if (e.target === modal) closeModal(); });
      form?.addEventListener('submit', (e) => {
        e.preventDefault();
        changeCountryCode();
        if (!window.handleLeadFormSubmit) return;
        window.handleLeadFormSubmit(form, {
          onSuccess: closeModal,
          onReset: initCountrySelect,
        });
      });

      /* Video reviews modal */
      const videoModal    = document.getElementById('videoModal');
      const youtubeFrame  = document.getElementById('youtubeFrame');
      const html5Player   = document.getElementById('html5VideoPlayer');
      const openVideo = (e) => {
        e?.preventDefault();
        const card      = e?.currentTarget;
        const vType     = card?.dataset.videoType || 'youtube';
        const ytId      = card?.dataset.youtubeId  || <?= json_encode($demoVideo['youtube_id']) ?>;
        const ytStart   = parseInt(card?.dataset.youtubeStart || '0', 10);
        const videoSrc  = card?.dataset.videoSrc   || '';
        if (vType === 'upload' && videoSrc) {
          youtubeFrame.style.display = 'none';
          youtubeFrame.removeAttribute('src');
          html5Player.style.display = '';
          html5Player.src = videoSrc;
          html5Player.play?.();
        } else {
          if (html5Player) { html5Player.style.display = 'none'; html5Player.removeAttribute('src'); html5Player.load(); }
          youtubeFrame.style.display = '';
          youtubeFrame.src = `https://www.youtube-nocookie.com/embed/${ytId}?start=${ytStart}&autoplay=1&rel=0&playsinline=1`;
        }
        videoModal.classList.add('open');
        videoModal.setAttribute('aria-hidden', 'false');
        lockScroll();
      };
      const closeVideo = () => {
        videoModal.classList.remove('open');
        videoModal.setAttribute('aria-hidden', 'true');
        youtubeFrame.removeAttribute('src');
        if (html5Player) { html5Player.pause?.(); html5Player.removeAttribute('src'); html5Player.load(); html5Player.style.display = 'none'; }
        youtubeFrame.style.display = '';
        unlockScroll();
      };
      document.querySelectorAll('.js-open-video').forEach(el => {
        el.addEventListener('click', openVideo);
        el.addEventListener('keydown', (e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); openVideo(e); } });
      });
      document.getElementById('videoClose')?.addEventListener('click', closeVideo);
      videoModal?.addEventListener('click', (e) => { if (e.target === videoModal) closeVideo(); });

      document.addEventListener('keydown', (e) => {
        if (e.key !== 'Escape') return;
        if (videoModal.classList.contains('open')) closeVideo();
        else if (modal.classList.contains('open')) closeModal();
      });

      // Scroll reveal now lives in js/reveal.js, shared by every page, so the
      // same gesture behaves identically site-wide.
    });
  </script>
<?php $epTrackPage = 'home'; require __DIR__ . '/includes/partials/public-track.php'; ?>
</body>
</html>
