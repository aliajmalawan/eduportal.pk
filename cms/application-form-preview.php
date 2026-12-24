<?php
/**
 * Admin — Application Form preview.
 *
 * Renders the real public form partial (includes/partials/application-form.php)
 * with the site's own stylesheets, so what the admin sees here is exactly what
 * an applicant sees: same fields, same order, same labels, placeholders, widths
 * and dropdown options, all read from the saved configuration.
 *
 * It is a preview, not a second copy of the form:
 *  - the partial runs in preview mode, so it has no action, no CSRF token and
 *    no "apply" flag, and its submit button is disabled -- nothing here can
 *    create an application, even if someone forces a POST;
 *  - the public header, footer and visitor tracking are left out, so opening
 *    the preview is not counted as a page view;
 *  - it is admin-only and marked noindex.
 */
require_once __DIR__ . '/includes/bootstrap.php';

cms_require_permission('applications.manage');

header('X-Robots-Tag: noindex, nofollow');

// Which heading to preview under. A role's form and a general CV submission
// use the same fields but different headings, so both are worth seeing.
$for = (string) ($_GET['for'] ?? 'job');
$openJobs = ep_get_open_jobs();
$job = ($for === 'general' || !$openJobs) ? null : $openJobs[0];
$for = $job ? 'job' : 'general';

// Embedded in the builder's preview dialog, the page drops its outer margin.
$embedded = isset($_GET['embed']);

// A live URL that will actually show the form: an open role if there is one,
// otherwise the general CV form on the careers page.
$liveUrl = $job
    ? ep_job_url($job) . '#apply'
    : ep_url('careers') . '?general=1#apply';

// Hidden fields are not on the form, which is the point -- but an admin
// looking at the preview should know they exist rather than think they were
// lost.
$hiddenLabels = [];
foreach (ep_application_field_defs() as $key => $def) {
    if (!ep_application_field_active($key)) {
        $hiddenLabels[] = (string) $def['label'];
    }
}

$formPreview = true;
$formErrors = [];
$formValues = [];

$pageTitle = 'Preview: application form';
$metaRobots = 'noindex, nofollow';
$extraStylesheets = ['css/shared.css', 'css/careers.css'];
$inlineStyles = '
.af-preview-bar{position:sticky;top:0;z-index:50;display:flex;flex-wrap:wrap;align-items:center;gap:.5rem 1rem;
  padding:.65rem 1rem;background:#0f172a;color:#e2e8f0;font:500 .8125rem/1.4 Inter,system-ui,sans-serif}
.af-preview-bar strong{color:#fff;font-weight:700}
.af-preview-bar .af-pv-note{color:#94a3b8}
.af-preview-bar .af-pv-spacer{flex:1 1 auto}
.af-preview-bar a{color:#e2e8f0;text-decoration:none;padding:.3rem .65rem;border:1px solid #334155;border-radius:8px;white-space:nowrap}
.af-preview-bar a:hover{border-color:#94a3b8;color:#fff}
.af-preview-bar a[aria-current="true"]{background:#fff;color:#0f172a;border-color:#fff}
.af-pv-hidden{margin:0 auto;max-width:880px;padding:.75rem 1rem 0;font:400 .8125rem/1.5 Inter,system-ui,sans-serif;color:#64748b}
.af-pv-embedded .apply-section{padding-top:1.25rem}
.apply-actions button[disabled]{opacity:.55;cursor:not-allowed;box-shadow:none}
';
$bodyClass = $embedded ? 'af-pv-embedded' : '';

require dirname(__DIR__) . '/includes/head.php';
?>
<div class="af-preview-bar" role="note">
  <strong>Preview</strong>
  <span class="af-pv-note">The saved form, exactly as applicants see it. Submitting is turned off.</span>
  <span class="af-pv-spacer"></span>
  <a href="application-form-preview.php?for=job<?= $embedded ? '&amp;embed=1' : '' ?>"
     <?= $for === 'job' ? 'aria-current="true"' : '' ?>
     <?= $openJobs ? '' : 'aria-disabled="true" title="No role is open at the moment"' ?>>For a role</a>
  <a href="application-form-preview.php?for=general<?= $embedded ? '&amp;embed=1' : '' ?>"
     <?= $for === 'general' ? 'aria-current="true"' : '' ?>>General CV</a>
  <a href="<?= ep_h($liveUrl) ?>" target="_blank" rel="noopener">View live form &#8599;</a>
</div>

<?php if ($hiddenLabels): ?>
<p class="af-pv-hidden">
  Not shown because they are Hidden:
  <?= ep_h(implode(', ', $hiddenLabels)) ?>.
</p>
<?php endif; ?>

<main>
<?php require dirname(__DIR__) . '/includes/partials/application-form.php'; ?>
</main>

<?php // No public footer: it carries the visitor tracking, and a preview
      // opened by an admin is not a page view. ?>
</body>
</html>
