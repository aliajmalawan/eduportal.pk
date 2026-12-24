<?php
require_once __DIR__ . '/includes/layout.php';
global $m;

// Numeric metric fields are stored the same way they're displayed on the
// public site (e.g. "500+", "300,000+") — not bare digits — so validation
// accepts digits with optional comma separators and an optional trailing
// "+", rather than requiring a plain integer.
$numericMetricKeys = ['total_clients', 'total_students', 'total_cities'];
$numericMetricPattern = '/^[0-9][0-9,]*\+?$/';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!cms_verify_csrf($_POST['_csrf'] ?? null)) {
        cms_flash('error', 'Invalid request token.');
        header('Location: settings.php');
        exit;
    }

    // Demo video file upload (Home Page -> Demo Video). Handled separately
    // from the generic settings[] loop below since it's a file, not a plain
    // text value — reuses the same upload/validation the video testimonials
    // use (mp4/webm/mov, 200MB max, MOV auto-converted to MP4).
    $demoFile = $_FILES['demo_video_file'] ?? null;
    if (is_array($demoFile) && ($demoFile['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        $m->where('setting_key', 'demo_video_file_path');
        $existingDemoFileRow = $m->getOne('ep_site_settings');
        $existingDemoPath = $existingDemoFileRow ? (string) $existingDemoFileRow['setting_value'] : '';
        $newDemoPath = ep_normalize_public_path(
            cms_upload_video_file($demoFile, $existingDemoPath, 'demo-video'),
            'assets/video-testimonials'
        );
        if ($existingDemoFileRow) {
            $m->where('setting_key', 'demo_video_file_path');
            $m->update('ep_site_settings', ['setting_value' => $newDemoPath]);
        } else {
            $m->insert('ep_site_settings', [
                'setting_key' => 'demo_video_file_path',
                'setting_value' => $newDemoPath,
                'setting_group' => 'home_page',
            ]);
        }
    }

    // Logo / favicon uploads (Branding). Same reasoning as the demo video
    // file above: these are files, not plain text, so they're handled here
    // rather than through the generic settings[] loop below.
    $logoFile = $_FILES['logo_file'] ?? null;
    if (is_array($logoFile) && ($logoFile['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        $m->where('setting_key', 'logo_path');
        $existingLogoRow = $m->getOne('ep_site_settings');
        $existingLogoPath = $existingLogoRow ? (string) $existingLogoRow['setting_value'] : '';
        $newLogoPath = cms_upload_branding_image(
            $logoFile,
            $existingLogoPath,
            'logo',
            ['png', 'jpg', 'jpeg', 'webp'],
            5 * 1024 * 1024
        );
        if ($newLogoPath !== $existingLogoPath) {
            if ($existingLogoRow) {
                $m->where('setting_key', 'logo_path');
                $m->update('ep_site_settings', ['setting_value' => $newLogoPath]);
            } else {
                $m->insert('ep_site_settings', [
                    'setting_key' => 'logo_path',
                    'setting_value' => $newLogoPath,
                    'setting_group' => 'branding',
                ]);
            }
        } elseif (!$existingLogoRow) {
            cms_flash('error', 'Logo not saved — please upload a PNG, JPG or WebP under 5 MB.');
        }
    }

    $faviconFile = $_FILES['favicon_file'] ?? null;
    if (is_array($faviconFile) && ($faviconFile['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        $m->where('setting_key', 'favicon_path');
        $existingFaviconRow = $m->getOne('ep_site_settings');
        $existingFaviconPath = $existingFaviconRow ? (string) $existingFaviconRow['setting_value'] : '';
        $newFaviconPath = cms_upload_branding_image(
            $faviconFile,
            $existingFaviconPath,
            'favicon',
            ['png', 'jpg', 'jpeg'],
            1 * 1024 * 1024
        );
        if ($newFaviconPath !== $existingFaviconPath) {
            if ($existingFaviconRow) {
                $m->where('setting_key', 'favicon_path');
                $m->update('ep_site_settings', ['setting_value' => $newFaviconPath]);
            } else {
                $m->insert('ep_site_settings', [
                    'setting_key' => 'favicon_path',
                    'setting_value' => $newFaviconPath,
                    'setting_group' => 'branding',
                ]);
            }
        } elseif (!$existingFaviconRow) {
            cms_flash('error', 'Favicon not saved — please upload a square PNG or JPG under 1 MB.');
        }
    }

    // Careers page hero image. Same upload helper as the logo, so it gets the
    // same MIME sniffing, extension allow-list and size cap. Capped at 1920px:
    // the hero renders full-bleed up to 1905px on a large desktop.
    $careersImg = $_FILES['careers_hero_file'] ?? null;
    if (is_array($careersImg) && ($careersImg['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        $m->where('setting_key', 'careers_hero_image');
        $existingRow = $m->getOne('ep_site_settings');
        $existingPath = $existingRow ? (string) $existingRow['setting_value'] : '';
        $newPath = cms_upload_branding_image(
            $careersImg,
            $existingPath,
            'careers-hero',
            ['png', 'jpg', 'jpeg', 'webp'],
            8 * 1024 * 1024,
            1920
        );
        if ($newPath !== $existingPath) {
            if ($existingRow) {
                $m->where('setting_key', 'careers_hero_image');
                $m->update('ep_site_settings', ['setting_value' => $newPath]);
            } else {
                $m->insert('ep_site_settings', [
                    'setting_key' => 'careers_hero_image',
                    'setting_value' => $newPath,
                    'setting_group' => 'careers',
                ]);
            }
        } elseif (!$existingRow) {
            cms_flash('error', 'Careers image not saved — please upload a PNG, JPG or WebP under 8 MB.');
        }
    }

    $pairs = $_POST['settings'] ?? [];
    if (is_array($pairs)) {
        $errors = [];
        foreach ($pairs as $key => $value) {
            $key = trim((string) $key);
            if ($key === '') {
                continue;
            }
            // google_reviews keys (OAuth credentials/tokens) are gated behind
            // the separate reviews.manage permission — never writable from this
            // generic form, even by an admin who can reach this page.
            $m->where('setting_key', $key);
            $existingRow = $m->getOne('ep_site_settings');
            if ($existingRow && $existingRow['setting_group'] === 'google_reviews') {
                continue;
            }
            $value = trim((string) $value);

            if ($key === 'demo_video_type' && !in_array($value, ['youtube', 'upload'], true)) {
                $value = 'youtube';
            }

            if (in_array($key, $numericMetricKeys, true) && $value !== '' && !preg_match($numericMetricPattern, $value)) {
                $errors[] = "\"$key\" must be a number (digits only, optionally with commas and a trailing +) — got \"$value\".";
                continue;
            }
            if ($key === 'metrics_updated_date' && ($value !== strip_tags($value) || mb_strlen($value) > 60)) {
                $errors[] = '"metrics_updated_date" contains invalid characters or is too long.';
                continue;
            }

            if ($existingRow) {
                $m->where('setting_key', $key);
                $m->update('ep_site_settings', ['setting_value' => $value]);
            } else {
                $m->insert('ep_site_settings', [
                    'setting_key' => $key,
                    'setting_value' => $value,
                    'setting_group' => 'general',
                ]);
            }
        }
        if ($errors) {
            cms_flash('error', 'Some values were not saved: ' . implode(' ', $errors));
        } else {
            cms_flash('success', 'Settings updated.');
        }
    }
    header('Location: settings.php');
    exit;
}

// google_reviews holds OAuth credentials/tokens — managed exclusively via
// the dedicated cms/google-reviews.php page, never shown as a plain-text
// input here.
$m->where('setting_group', 'google_reviews', '!=');
$m->orderBy('setting_group', 'ASC');
$m->orderBy('setting_key', 'ASC');
$rows = $m->get('ep_site_settings');

$groupOrder = ['home_page', 'company', 'site_content', 'general', 'branding', 'contact', 'careers', 'media'];
$groupLabels = [
    'home_page' => 'Home Page',
    'company' => 'Company Facts (About page)',
    'site_content' => 'Site Content',
    'general' => 'General',
    'branding' => 'Branding',
    'contact' => 'Contact',
    'media' => 'Media',
    'careers' => 'Careers Page',
];
$fieldHelp = [
    'total_clients' => 'Shown as the headline "institutes/clients" stat on the About page, homepage, and landing page.',
    'total_students' => 'Shown as the "students managed" stat on the About page.',
    'total_cities' => 'Shown as the coverage stat on the About page once filled in. Leave empty to keep showing "Nationwide".',
    'metrics_updated_date' => 'Shown as the small "Verified as of..." line under the stats on the About page. Leave empty to hide it.',
    'careers_intro_heading' => 'Headline at the top of the public careers page.',
    'careers_intro_text' => 'Intro paragraph under the careers headline.',
    'careers_no_jobs_text' => 'Message shown on the careers page when no positions are open. The general CV form is displayed underneath it.',
    'careers_notify_email' => 'Address that receives a notification for each new application. A job can override this with its own notification email.',
    'careers_hr_whatsapp' => 'HR WhatsApp number shown to applicants, e.g. 923001234567. Leave empty to hide it.',
    'founder_name' => 'Published in plain text on the About page. Leave empty to omit the line entirely.',
    'team_size' => 'e.g. "25+ people" or "40". Shown on the About page; leave empty to omit.',
    'founding_year' => 'e.g. 2018. Shown on the About page and used in the company structured data.',
    'reg_pseb' => 'Pakistan Software Export Board registration number or status. Leave empty if not registered — do not enter a placeholder.',
    'reg_secp' => 'SECP incorporation number. Leave empty if not applicable.',
    'reg_chamber' => 'Chamber of Commerce membership number and chamber name. Leave empty if not a member.',
    'demo_video_url' => 'Paste the full YouTube link for the demo video played from the homepage hero, e.g. https://www.youtube.com/watch?v=xxxxxxxxxxx. youtu.be, /embed/ and /shorts/ links all work, and a ?t= start time is respected. Leave empty to keep the built-in demo.',
    'demo_video_title' => 'Short title for the demo video. Used as the accessible label on the play button and as the video player title.',
];
// Groups rendered as labelled text fields rather than the raw key/value
// table used for everything else.
$labelledGroups = ['home_page', 'company', 'site_content'];
$fieldWidths = [
    'demo_video_url' => 'col-12',
    'demo_video_title' => 'col-sm-6',
];
$fieldLabels = [
    'total_clients' => 'Total Clients / Institutions',
    'total_students' => 'Total Students',
    'total_cities' => 'Total Cities',
    'metrics_updated_date' => 'Metrics Updated Date',
    'founder_name' => 'Founder Name',
    'team_size' => 'Team Size',
    'reg_pseb' => 'PSEB Registration',
    'reg_secp' => 'SECP Registration',
    'reg_chamber' => 'Chamber of Commerce',
    'founding_year' => 'Founding Year',
    'home_hero_badge' => 'Hero — Small Badge Above the Headline',
    'home_hero_heading' => 'Hero — Headline',
    'home_hero_heading_accent' => 'Hero — Headline (highlighted words)',
    'home_hero_sub' => 'Hero — Supporting Sentence',
    'home_analytics_heading' => 'Analytics — Heading',
    'home_analytics_sub' => 'Analytics — Subheading',
    'home_mc_heading' => 'Multi-Campus — Heading',
    'home_mc_sub' => 'Multi-Campus — Subheading',
    'home_eco_heading' => 'Module Ecosystem — Heading',
    'home_eco_sub' => 'Module Ecosystem — Subheading',
    'home_showcase_heading' => 'Product Showcase — Heading',
    'home_showcase_sub' => 'Product Showcase — Subheading',
    'home_ai_heading' => 'AI Section — Heading',
    'home_ai_sub' => 'AI Section — Subheading',
    'home_cta_heading' => 'Closing Call-to-Action — Heading',
    'home_cta_sub' => 'Closing Call-to-Action — Supporting Text',
    'home_cta_site' => 'Closing Call-to-Action — Website Address',
    'demo_video_url' => 'Demo Video — YouTube Link',
    'demo_video_title' => 'Demo Video — Title',
];

// Current careers hero image, for the preview beside its upload field.
$careersHeroPath = trim((string) ($rows ? (array_column($rows, 'setting_value', 'setting_key')['careers_hero_image'] ?? '') : ''));
if ($careersHeroPath === '' || !is_file(dirname(__DIR__) . '/' . ltrim($careersHeroPath, '/'))) {
    $careersHeroPath = 'assets/careers-team.jpg';
}

// Settings for homepage sections that were deliberately removed from
// index.php (the hero problem statement, and the Modules/LMS/Capabilities
// sections cut in "Homepage: delete the sections that no longer render").
// The rows are left in the database -- deleting data isn't necessary just
// to stop showing a field -- but the field itself is hidden, since an
// editable box that saves into nothing is worse than no box at all.
$homePageDeadKeys = [
    'home_problem_text', 'home_problem_answer',
    'home_modules_heading', 'home_modules_sub',
    'home_lms_heading', 'home_lms_sub',
    'home_caps_heading', 'home_caps_sub',
];

$grouped = [];
foreach ($rows as $row) {
    // careers_hero_image holds an upload path, set by the file field in the
    // Careers section. Showing it as an editable text box as well would let
    // someone type a path to a file that does not exist.
    if ($row['setting_key'] === 'careers_hero_image') {
        continue;
    }
    if (in_array($row['setting_key'], $homePageDeadKeys, true)) {
        continue;
    }
    // The hero's "live" stat/chart card fields have their own dedicated UI
    // on Admin -> Pages -> Home Page -> Hero "Live" Illustration (sliders,
    // a number field, previewed bars) -- a plain text box here would be a
    // second, worse way to edit the same values.
    if (str_starts_with((string) $row['setting_key'], 'home_hero_live_')) {
        continue;
    }
    $grouped[$row['setting_group']][] = $row;
}
uksort($grouped, function ($a, $b) use ($groupOrder) {
    $ia = array_search($a, $groupOrder, true);
    $ib = array_search($b, $groupOrder, true);
    $ia = $ia === false ? count($groupOrder) : $ia;
    $ib = $ib === false ? count($groupOrder) : $ib;
    return $ia <=> $ib;
});

$homePageOrder = ['home_hero_badge', 'home_hero_heading', 'home_hero_heading_accent',
    'home_cta_heading', 'demo_video_url', 'demo_video_title'];
if (isset($grouped['home_page'])) {
    usort($grouped['home_page'], function ($a, $b) use ($homePageOrder) {
        $ia = array_search($a['setting_key'], $homePageOrder, true);
        $ib = array_search($b['setting_key'], $homePageOrder, true);
        return ($ia === false ? 99 : $ia) <=> ($ib === false ? 99 : $ib);
    });
}

$siteContentOrder = ['total_clients', 'total_students', 'total_cities', 'metrics_updated_date'];
if (isset($grouped['site_content'])) {
    usort($grouped['site_content'], function ($a, $b) use ($siteContentOrder) {
        $ia = array_search($a['setting_key'], $siteContentOrder, true);
        $ib = array_search($b['setting_key'], $siteContentOrder, true);
        return ($ia === false ? 99 : $ia) <=> ($ib === false ? 99 : $ib);
    });
}

// Demo video (Home Page): rendered as a bespoke type-toggle block below
// rather than through the generic labelled-group loop, since a file upload
// and a conditional YouTube/upload panel don't fit the plain-text-field
// pattern the rest of that loop assumes. Pulled out of $grouped so it isn't
// also rendered a second time by that generic loop.
$demoVideoType = trim((string) ep_setting('demo_video_type', 'youtube')) === 'upload' ? 'upload' : 'youtube';
$demoVideoUrl = trim((string) ep_setting('demo_video_url', ''));
$demoVideoTitleValue = trim((string) ep_setting('demo_video_title', ''));
$demoVideoFilePath = trim((string) ep_setting('demo_video_file_path', ''));
$demoVideoFileExists = $demoVideoFilePath !== '' && is_file(dirname(__DIR__) . '/' . ltrim(
    ep_normalize_public_path($demoVideoFilePath, 'assets/video-testimonials'),
    '/'
));
if (isset($grouped['home_page'])) {
    $grouped['home_page'] = array_values(array_filter(
        $grouped['home_page'],
        static fn (array $row): bool => !in_array(
            $row['setting_key'],
            ['demo_video_url', 'demo_video_title', 'demo_video_type', 'demo_video_file_path'],
            true
        )
    ));
    if (!$grouped['home_page']) {
        unset($grouped['home_page']);
    }
}

// Logo / favicon (Branding): same reasoning as the demo video block above —
// pulled out of $grouped and rendered as a bespoke upload block instead of
// a plain-text row.
$logoPath = trim((string) ep_setting('logo_path', ''));
$logoExists = $logoPath !== '' && is_file(dirname(__DIR__) . '/' . ltrim($logoPath, '/'));
$faviconPath = trim((string) ep_setting('favicon_path', ''));
$faviconExists = $faviconPath !== '' && is_file(dirname(__DIR__) . '/' . ltrim($faviconPath, '/'));
if (isset($grouped['branding'])) {
    $grouped['branding'] = array_values(array_filter(
        $grouped['branding'],
        static fn (array $row): bool => !in_array($row['setting_key'], ['logo_path', 'favicon_path'], true)
    ));
    if (!$grouped['branding']) {
        unset($grouped['branding']);
    }
}

cms_page_start('Site Settings', 'settings', 'settings.manage');
?>
<div class="panel">
  <?php if (cms_can('api.manage')): ?>
  <div class="alert alert-info d-flex align-items-start gap-2 mb-4">
    <i class="bi bi-plug-fill mt-1"></i>
    <span>Integrations — API keys, permissions, rate limits and request logs for external apps such as the Awan Solution Unified Inbox — are managed under <a href="api-management.php" class="alert-link">Settings &rarr; Integrations &rarr; API Management</a>.</span>
  </div>
  <?php endif; ?>
  <?php if (cms_can('reviews.manage')): ?>
  <?php // The google_reviews setting group is deliberately excluded from the
        // grid below (it holds OAuth credentials/tokens), so point admins at
        // the page that does manage it rather than leaving them to wonder. ?>
  <div class="alert alert-info d-flex align-items-start gap-2 mb-4">
    <i class="bi bi-star-fill mt-1"></i>
    <span>Google Reviews settings — API connection, business location, Place ID, and which reviews are shown publicly — are managed on their own page: <a href="google-reviews.php" class="alert-link">open Google Reviews</a>.</span>
  </div>
  <?php endif; ?>
  <form method="post" enctype="multipart/form-data">
    <input type="hidden" name="_csrf" value="<?= ep_h(cms_csrf()) ?>">

    <h2>Home Page</h2>
    <div class="mb-4">
      <label class="form-label fw-semibold">Demo Video</label>
      <div class="form-text mb-2">Played from the homepage hero's play button. Use a YouTube link, or upload a video file directly.</div>

      <div class="btn-group mb-3" role="group" aria-label="Demo video source">
        <input type="radio" class="btn-check" name="settings[demo_video_type]" id="demoVideoTypeYoutube" value="youtube" autocomplete="off" <?= $demoVideoType === 'youtube' ? 'checked' : '' ?>>
        <label class="btn btn-outline-primary" for="demoVideoTypeYoutube">YouTube link</label>

        <input type="radio" class="btn-check" name="settings[demo_video_type]" id="demoVideoTypeUpload" value="upload" autocomplete="off" <?= $demoVideoType === 'upload' ? 'checked' : '' ?>>
        <label class="btn btn-outline-primary" for="demoVideoTypeUpload">Upload from computer</label>
      </div>

      <div id="demoVideoYoutubePanel" class="<?= $demoVideoType === 'upload' ? 'd-none' : '' ?>">
        <label class="form-label" for="set-demo_video_url">Demo Video — YouTube Link</label>
        <input type="text" id="set-demo_video_url" name="settings[demo_video_url]" class="form-control" value="<?= ep_h($demoVideoUrl) ?>" placeholder="https://www.youtube.com/watch?v=xxxxxxxxxxx">
        <div class="form-text">youtu.be, /embed/ and /shorts/ links all work, and a ?t= start time is respected. Leave empty to keep the built-in demo.</div>
      </div>

      <div id="demoVideoUploadPanel" class="<?= $demoVideoType === 'upload' ? '' : 'd-none' ?>">
        <label class="form-label" for="demoVideoFile">Video file</label>
        <?php if ($demoVideoFileExists): ?>
        <p class="small text-success mb-2"><i class="bi bi-check-circle me-1"></i>Current file: <?= ep_h(basename($demoVideoFilePath)) ?></p>
        <?php endif; ?>
        <input type="file" id="demoVideoFile" name="demo_video_file" class="form-control" accept="video/mp4,video/webm,video/quicktime,.mp4,.webm,.mov">
        <div class="form-text">MP4, WebM, or MOV — maximum 200 MB. Choosing a new file replaces the current one. Leave empty to keep it.</div>
      </div>

      <div class="mt-3" style="max-width:360px">
        <label class="form-label" for="set-demo_video_title">Demo Video — Title</label>
        <input type="text" id="set-demo_video_title" name="settings[demo_video_title]" class="form-control" value="<?= ep_h($demoVideoTitleValue) ?>">
        <div class="form-text">Short title for the demo video. Used as the accessible label on the play button and as the video player title.</div>
      </div>
    </div>
    <div class="mb-4">
      <button class="btn btn-primary"><i class="bi bi-check-lg me-1"></i>Save</button>
    </div>
    <script>
      (function () {
        var y = document.getElementById('demoVideoTypeYoutube');
        var u = document.getElementById('demoVideoTypeUpload');
        var yPanel = document.getElementById('demoVideoYoutubePanel');
        var uPanel = document.getElementById('demoVideoUploadPanel');
        function sync() {
          yPanel.classList.toggle('d-none', !y.checked);
          uPanel.classList.toggle('d-none', !u.checked);
        }
        y.addEventListener('change', sync);
        u.addEventListener('change', sync);
      })();
    </script>

    <h2>Branding — Logo &amp; Favicon</h2>
    <div class="row g-4 mb-4">
      <div class="col-sm-6">
        <label class="form-label fw-semibold" for="logoFile">Logo</label>
        <div class="form-text mb-2">Shown in the navbar and footer on every page. PNG, JPG or WebP, up to 5&nbsp;MB — a transparent-background PNG works best.</div>
        <?php if ($logoExists): ?>
        <div class="mb-2 p-2 border rounded d-inline-block bg-light">
          <img src="../<?= ep_h($logoPath) ?>" alt="Current logo" style="max-height:48px;max-width:220px;display:block">
        </div>
        <?php endif; ?>
        <input type="file" id="logoFile" name="logo_file" class="form-control" accept="image/png,image/jpeg,image/webp">
        <div class="form-text">Choosing a new file replaces the current one. Leave empty to keep it.</div>
      </div>
      <div class="col-sm-6">
        <label class="form-label fw-semibold" for="faviconFile">Favicon</label>
        <div class="form-text mb-2">The small icon shown in the browser tab and on phone home screens. Square PNG or JPG, up to 1&nbsp;MB — 512&times;512px or larger works best.</div>
        <?php if ($faviconExists): ?>
        <div class="mb-2 p-2 border rounded d-inline-block bg-light">
          <img src="../<?= ep_h($faviconPath) ?>" alt="Current favicon" style="height:32px;width:32px;display:block;object-fit:contain">
        </div>
        <?php endif; ?>
        <input type="file" id="faviconFile" name="favicon_file" class="form-control" accept="image/png,image/jpeg">
        <div class="form-text">Choosing a new file replaces the current one. Leave empty to keep it.</div>
      </div>
    </div>
    <div class="mb-4">
      <button class="btn btn-primary"><i class="bi bi-check-lg me-1"></i>Save</button>
    </div>

    <?php foreach ($grouped as $groupKey => $groupRows): ?>
    <h2><?= ep_h($groupLabels[$groupKey] ?? ucfirst($groupKey)) ?></h2>

    <?php // The careers hero photo is a file, so it gets an upload field here
          // rather than a path in the key/value table below. ?>
    <?php if ($groupKey === 'careers'): ?>
    <div class="row g-4 mb-4">
      <div class="col-sm-8">
        <label class="form-label fw-semibold" for="careersHeroFile">Careers page photo</label>
        <div class="form-text mb-2">The wide image at the top of the public careers page. JPG, PNG or WebP, up to 8&nbsp;MB. It runs the full width of the page, so use a wide shot &mdash; anything over 1920px is scaled down on upload.</div>
        <div class="mb-2 p-2 border rounded d-inline-block bg-light">
          <img src="../<?= ep_h($careersHeroPath) ?>" alt="Current careers page photo" style="max-height:110px;max-width:320px;display:block;border-radius:6px">
        </div>
        <input type="file" id="careersHeroFile" name="careers_hero_file" class="form-control" accept="image/png,image/jpeg,image/webp">
        <div class="form-text">Choosing a new file replaces the current one. Leave empty to keep it.</div>
      </div>
    </div>
    <?php endif; ?>
    <?php if (in_array($groupKey, $labelledGroups, true)): ?>
    <div class="row g-3 mb-3">
      <?php foreach ($groupRows as $row): ?>
      <div class="<?= ep_h($fieldWidths[$row['setting_key']] ?? 'col-sm-6') ?>">
        <label class="form-label" for="set-<?= ep_h($row['setting_key']) ?>"><?= ep_h($fieldLabels[$row['setting_key']] ?? $row['setting_key']) ?></label>
        <input type="text" id="set-<?= ep_h($row['setting_key']) ?>" name="settings[<?= ep_h($row['setting_key']) ?>]" class="form-control" value="<?= ep_h($row['setting_value']) ?>">
        <?php if (!empty($fieldHelp[$row['setting_key']])): ?>
        <div class="form-text"><?= ep_h($fieldHelp[$row['setting_key']]) ?></div>
        <?php endif; ?>
      </div>
      <?php endforeach; ?>
    </div>
    <?php // Save button for this section. It submits the same form as the one
          // at the bottom of the page, so any other edits are saved too. ?>
    <div class="mb-4">
      <button class="btn btn-primary"><i class="bi bi-check-lg me-1"></i>Save</button>
    </div>
    <?php else: ?>
    <table class="table table-hover align-middle mb-4">
      <thead class="table-light"><tr><th>Key</th><th>Value</th></tr></thead>
      <tbody>
        <?php foreach ($groupRows as $row): ?>
        <tr>
          <td>
            <?php if (!empty($fieldLabels[$row['setting_key']])): ?>
            <div class="fw-semibold"><?= ep_h($fieldLabels[$row['setting_key']]) ?></div>
            <code class="small text-muted"><?= ep_h($row['setting_key']) ?></code>
            <?php else: ?>
            <code><?= ep_h($row['setting_key']) ?></code>
            <?php endif; ?>
            <?php if (!empty($fieldHelp[$row['setting_key']])): ?>
            <div class="small text-muted"><?= ep_h($fieldHelp[$row['setting_key']]) ?></div>
            <?php endif; ?>
          </td>
          <td><input name="settings[<?= ep_h($row['setting_key']) ?>]" class="form-control" value="<?= ep_h($row['setting_value']) ?>"></td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
    <?php endif; ?>
    <?php endforeach; ?>
    <button class="btn btn-primary" style="margin-top:10px">Save Settings</button>
  </form>
</div>
<?php cms_page_end(); ?>
