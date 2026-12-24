<?php
require_once __DIR__ . '/includes/layout.php';
require_once dirname(__DIR__) . '/includes/aiblog/pipeline.php';
cms_require_permission('ai_blog.manage');
global $m;
aiblog_ensure_schema();

$tabs = ['overview' => 'Overview', 'settings' => 'Automation Settings', 'api' => 'AI API Settings', 'blogs' => 'Generated Blogs', 'review' => 'Review', 'logs' => 'Logs', 'analytics' => 'Analytics', 'audit' => 'Audit'];
$tab = isset($_GET['tab'], $tabs[$_GET['tab']]) ? $_GET['tab'] : 'overview';

/* ------------------------------------------------------------ POST actions */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $rt = (string) ($_POST['return_tab'] ?? 'overview');
    $back = 'ai-blog.php?tab=' . urlencode(isset($tabs[$rt]) ? $rt : 'overview');
    if (!cms_verify_csrf($_POST['_csrf'] ?? null)) {
        cms_flash('error', 'Invalid request token.');
        header('Location: ' . $back);
        exit;
    }
    $action = (string) ($_POST['action'] ?? '');
    $providers = aiblog_providers();

    if ($action === 'save_settings') {
        $in = $_POST;
        aiblog_set('enabled', isset($in['enabled']) ? '1' : '0');
        aiblog_set('auto_publish', isset($in['auto_publish']) ? '1' : '0');
        aiblog_set('schedule_day', (string) min(7, max(1, (int) ($in['schedule_day'] ?? 1))));
        $time = preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', (string) ($in['schedule_time'] ?? '')) ? $in['schedule_time'] : '10:00';
        aiblog_set('schedule_time', $time);
        $tz = (string) ($in['timezone'] ?? 'Asia/Karachi');
        aiblog_set('timezone', in_array($tz, DateTimeZone::listIdentifiers(), true) ? $tz : 'Asia/Karachi');
        aiblog_set('frequency_weeks', (string) min(8, max(1, (int) ($in['frequency_weeks'] ?? 1))));
        $min = min(3000, max(500, (int) ($in['min_words'] ?? 1200)));
        $max = min(4000, max($min + 100, (int) ($in['max_words'] ?? 1800)));
        aiblog_set('min_words', (string) $min);
        aiblog_set('max_words', (string) $max);
        $cats = array_values(array_unique(array_filter(array_map(static fn($c) => mb_substr(trim(strip_tags($c)), 0, 80), preg_split('/\R/', (string) ($in['categories'] ?? ''))))));
        aiblog_set('categories', implode("\n", $cats ?: ['Education Technology']));
        $feeds = [];
        foreach (preg_split('/\R/', (string) ($in['feed_urls'] ?? '')) as $f) {
            $f = trim($f);
            if ($f !== '' && aiblog_is_safe_public_url($f)) {
                $feeds[] = $f;
            }
        }
        aiblog_set('feed_urls', implode("\n", array_unique($feeds)));
        aiblog_set('max_source_age_days', (string) min(90, max(3, (int) ($in['max_source_age_days'] ?? 21))));
        $mail = trim((string) ($in['notify_email'] ?? ''));
        aiblog_set('notify_email', $mail === '' || filter_var($mail, FILTER_VALIDATE_EMAIL) ? $mail : '');
        aiblog_set('max_attempts', (string) min(10, max(1, (int) ($in['max_attempts'] ?? 3))));
        aiblog_set('retry_minutes', (string) min(1440, max(5, (int) ($in['retry_minutes'] ?? 60))));
        aiblog_set('timeout_seconds', (string) min(300, max(30, (int) ($in['timeout_seconds'] ?? 120))));
        foreach (['quality_gate', 'editorial_review', 'art_direction', 'image_overlay', 'image_review', 'inline_visuals'] as $sw) {
            aiblog_set($sw, isset($in[$sw]) ? '1' : '0');
        }
        aiblog_set('max_revisions', (string) min(4, max(0, (int) ($in['max_revisions'] ?? 2))));
        aiblog_set('min_quality_score', number_format(min(10, max(3, (float) ($in['min_quality_score'] ?? 7))), 1, '.', ''));
        aiblog_set('min_image_score', number_format(min(10, max(3, (float) ($in['min_image_score'] ?? 6.5))), 1, '.', ''));
        cms_flash('success', 'Automation settings saved.');
    } elseif ($action === 'save_provider' || $action === 'remove_key' || $action === 'test_provider') {
        $p = (string) ($_POST['provider'] ?? '');
        if (!isset($providers[$p])) {
            cms_flash('error', 'Unknown provider.');
            header('Location: ' . $back);
            exit;
        }
        $back = 'ai-blog.php?tab=api#card-' . $p;
        $label = $providers[$p];
        if ($action === 'save_provider') {
            $changed = false;
            $notes = [];
            $key = trim((string) ($_POST['key_' . $p] ?? ''));
            if ($key !== '') {
                if (ep_env(['openai' => 'OPENAI_API_KEY', 'gemini' => 'GEMINI_API_KEY', 'claude' => 'ANTHROPIC_API_KEY'][$p], '') !== '') {
                    cms_flash('error', $label . ': a key is set in the server .env, which takes priority; remove it there to manage the key here.');
                    header('Location: ' . $back);
                    exit;
                }
                if (!preg_match('/^[A-Za-z0-9_\-\.]{16,400}$/', $key)) {
                    cms_flash('error', $label . ': that does not look like a valid API key (16–400 letters, digits, - _ . only, no spaces). Nothing was saved.');
                    header('Location: ' . $back);
                    exit;
                }
                aiblog_set('key_' . $p, $key);
                $changed = true;
                $notes[] = 'API key saved (encrypted)';
            }
            $model = trim((string) ($_POST['model_' . $p] ?? ''));
            if ($model !== '' && preg_match('/^[A-Za-z0-9._:\-]{2,80}$/', $model) && $model !== aiblog_setting('model_' . $p)) {
                aiblog_set('model_' . $p, $model);
                $changed = true;
                $notes[] = 'model updated';
            } elseif ($model !== '' && !preg_match('/^[A-Za-z0-9._:\-]{2,80}$/', $model)) {
                cms_flash('error', $label . ': invalid model name.');
                header('Location: ' . $back);
                exit;
            }
            foreach (['openai' => 'image_model_openai', 'gemini' => 'image_model_gemini'] as $pp => $ik) {
                $im = trim((string) ($_POST[$ik] ?? ''));
                if ($pp === $p && $im !== '' && preg_match('/^[A-Za-z0-9._:\-]{2,80}$/', $im) && $im !== aiblog_setting($ik)) {
                    aiblog_set($ik, $im);
                    $notes[] = 'image model updated';
                }
            }
            $en = isset($_POST['enabled_' . $p]) ? '1' : '0';
            if ($en !== aiblog_setting('enabled_' . $p)) {
                aiblog_set('enabled_' . $p, $en);
                $notes[] = $en === '1' ? 'enabled' : 'disabled';
            }
            if ($changed) {
                aiblog_reset_test($p);        // old test result no longer describes this key/model
            }
            // a provider that cannot be used must not stay selected anywhere
            foreach (['primary_provider', 'fallback_provider', 'review_provider', 'image_provider'] as $sel) {
                if (aiblog_setting($sel) === $p && !aiblog_provider_usable($p)) {
                    aiblog_set($sel, $sel === 'image_provider' ? 'none' : '');
                    $notes[] = 'removed from "' . str_replace('_', ' ', $sel) . '"';
                }
            }
            cms_flash('success', $notes ? $label . ': ' . implode(', ', $notes) . '. Press Test Connection to verify.' : $label . ': nothing changed.');
        } elseif ($action === 'remove_key') {
            aiblog_set('key_' . $p, '');
            aiblog_reset_test($p);
            aiblog_set('test_ok_at_' . $p, '');
            foreach (['primary_provider', 'fallback_provider', 'review_provider', 'image_provider'] as $sel) {
                if (aiblog_setting($sel) === $p) {
                    aiblog_set($sel, $sel === 'image_provider' ? 'none' : '');
                }
            }
            cms_flash('success', $label . ': saved key removed.');
        } else {
            if (($_SESSION['aiblog_last_test'] ?? 0) > time() - 3) {
                cms_flash('error', 'Please wait a few seconds between tests.');
            } else {
                $_SESSION['aiblog_last_test'] = time();
                $r = aiblog_test_connection($p);
                cms_flash($r['ok'] ? 'success' : 'error', $label . ': ' . $r['message']);
            }
        }
    } elseif ($action === 'save_providers') {
        $cur = ['primary_provider' => aiblog_setting('primary_provider'), 'fallback_provider' => aiblog_setting('fallback_provider'), 'review_provider' => aiblog_setting('review_provider'), 'image_provider' => aiblog_setting('image_provider')];
        $new = [];
        $err = null;
        foreach ($cur as $k => $old) {
            $v = (string) ($_POST[$k] ?? '');
            if ($k === 'image_provider' && $v === 'none') { $new[$k] = 'none'; continue; }
            if ($v === '') {
                if ($k === 'primary_provider') { $err = 'Choose a primary provider.'; }
                $new[$k] = $k === 'image_provider' ? 'none' : '';
                continue;
            }
            if (!isset($providers[$v])) { $err = 'Unknown provider selected.'; break; }
            if ($k === 'image_provider' && $v === 'claude') { $err = 'Anthropic Claude has no image-generation API.'; break; }
            // must have a verified connection, unless it is already the saved choice and still usable
            if (!aiblog_provider_verified($v) && !($v === $old && aiblog_provider_usable($v) && aiblog_setting('test_status_' . $v) !== 'fail')) {
                $err = $providers[$v] . ' has no verified connection — save its key and press Test Connection first.';
                break;
            }
            $new[$k] = $v;
        }
        if ($err === null && $new['fallback_provider'] !== '' && $new['fallback_provider'] === $new['primary_provider']) {
            $err = 'Fallback provider must differ from the primary provider.';
        }
        if ($err !== null) {
            cms_flash('error', $err . ' Nothing was changed.');
        } else {
            foreach ($new as $k => $v) {
                aiblog_set($k, $v);
            }
            cms_flash('success', 'Provider selection saved.');
        }
        $back = 'ai-blog.php?tab=api#selection';
    } elseif ($action === 'regenerate_image') {
        $bid = (int) ($_POST['blog_id'] ?? 0);
        if (aiblog_rate_limited()) {
            cms_flash('error', 'Rate limit: at most 5 manual generations per hour.');
        } elseif (!aiblog_lock()) {
            cms_flash('error', 'Another generation is running. Try again shortly.');
        } else {
            try {
                [$ok, $msg] = aiblog_regenerate_image($bid);
                cms_flash($ok ? 'success' : 'error', $msg);
            } finally {
                aiblog_unlock();
            }
        }
        $back = !empty($_POST['review_job']) ? 'ai-blog.php?tab=review&job=' . (int) $_POST['review_job'] : 'ai-blog.php?tab=blogs';
    } elseif ($action === 'test_image') {
        if (($_SESSION['aiblog_last_img_test'] ?? 0) > time() - 20) {
            cms_flash('error', 'Please wait 20 seconds between image tests.');
        } else {
            $_SESSION['aiblog_last_img_test'] = time();
            [$ok, $msg] = aiblog_test_image();
            cms_flash($ok ? 'success' : 'error', 'Image test (real API request): ' . $msg);
        }
        $back = 'ai-blog.php?tab=api#card-openai';
    } elseif ($action === 'run_now') {
        $cat = trim((string) ($_POST['category'] ?? ''));
        [$ok, $msg] = aiblog_run_manual($cat !== '' ? $cat : null);
        cms_flash($ok ? 'success' : 'error', $msg);
        $back = 'ai-blog.php?tab=blogs';
    } elseif ($action === 'retry_job' || $action === 'regenerate') {
        [$ok, $msg] = aiblog_run_retry((int) ($_POST['job_id'] ?? 0));
        cms_flash($ok ? 'success' : 'error', $msg);
        $back = 'ai-blog.php?tab=blogs';
    } elseif ($action === 'approve') {
        $job = aiblog_get_job((int) ($_POST['job_id'] ?? 0));
        if ($job && $job['status'] === 'draft' && $job['blog_id']) {
            $m->where('id', (int) $job['blog_id']);
            $m->update('ep_blogs', ['status' => 'published', 'published_at' => date('Y-m-d H:i:s')]);
            aiblog_job_update((int) $job['id'], ['status' => 'published', 'publish_status' => 'published']);
            if (function_exists('ep_webhook_emit')) {
                ep_webhook_emit('blog.published', (int) $job['blog_id']);
            }
            cms_flash('success', 'Draft approved and published.');
        } else {
            cms_flash('error', 'Only drafts can be approved.');
        }
        $back = !empty($_POST['review_job']) ? 'ai-blog.php?tab=review&job=' . (int) $_POST['review_job'] : 'ai-blog.php?tab=blogs';
    } elseif ($action === 'delete_article') {
        // Only articles this system created can be deleted from here.
        $job = aiblog_get_job((int) ($_POST['job_id'] ?? 0));
        if ($job && $job['blog_id']) {
            $snap = function_exists('ep_webhook_build_data') ? ep_webhook_build_data('blog.updated', (int) $job['blog_id']) : null;
            $m->where('id', (int) $job['blog_id']);
            $ok = $m->delete('ep_blogs');
            if ($ok && $snap && function_exists('ep_webhook_emit')) {
                ep_webhook_emit('blog.deleted', (int) $job['blog_id'], $snap);
            }
            cms_flash($ok ? 'success' : 'error', $ok ? 'Article deleted.' : 'Delete failed.');
        } else {
            cms_flash('error', 'Article not found.');
        }
        $back = 'ai-blog.php?tab=blogs';
    }
    header('Location: ' . $back);
    exit;
}

/* ------------------------------------------------------------ data */
$S = aiblog_settings(true);
$next = aiblog_next_run();
$lastJob = ($m->rawQuery('SELECT * FROM ep_ai_blog_jobs ORDER BY id DESC LIMIT 1'))[0] ?? null;
$stat = ($m->rawQuery("SELECT COUNT(*) total, SUM(status='published') published, SUM(status='draft') drafts, SUM(status='failed') failed FROM ep_ai_blog_jobs"))[0] ?? [];
$csrf = ep_h(cms_csrf());
$badge = static function (string $s): string {
    $c = ['published' => 'success', 'draft' => 'secondary', 'failed' => 'danger', 'running' => 'warning', 'queued' => 'info', 'ok' => 'success', 'fallback' => 'warning'][$s] ?? 'light';
    return '<span class="badge text-bg-' . $c . '">' . ep_h($s !== '' ? $s : '—') . '</span>';
};

/** Compact editorial/image quality summary for a job row. */
function aiblog_quality_cell(array $j): string
{
    $q = json_decode((string) ($j['quality_json'] ?? ''), true) ?: [];
    $ad = json_decode((string) ($j['art_direction'] ?? ''), true) ?: [];
    $b = static fn(string $t, string $c) => '<span class="badge text-bg-' . $c . '">' . ep_h($t) . '</span>';
    $ed = (string) ($j['editorial_status'] ?? '');
    $edc = ['passed' => 'success', 'revised' => 'success', 'failed' => 'danger', 'off' => 'light'][$ed] ?? 'light';
    $src = (string) ($j['source_status'] ?? '');
    $srcc = ['verified' => 'success', 'partial' => 'warning', 'failed' => 'danger'][$src] ?? 'light';
    $h = 'Editorial ' . $b($ed ?: '—', $edc) . ' · score ' . ($j['quality_score'] !== null ? '<strong>' . ep_h((string) $j['quality_score']) . '</strong>/10' : '—');
    $h .= '<br>Writing review ' . $b((string) ($q['text']['review_status'] ?? '—'), 'light') . ' · revisions ' . (int) ($j['revisions'] ?? 0);
    $h .= '<br>Sources ' . $b($src ?: '—', $srcc);
    $h .= '<br>Art ' . ($ad ? $b($ad['style'] . ' · ' . ($ad['style_name'] ?? ''), 'info') : '—');
    $h .= '<br>Image ' . $b((string) ($j['image_status'] ?: '—'), ($j['image_status'] ?? '') === 'ok' ? 'success' : (($j['image_status'] ?? '') === 'failed' ? 'danger' : 'light')) . ' · score ' . (isset($q['image']['score']) ? '<strong>' . ep_h((string) $q['image']['score']) . '</strong>/10' : '—') . ' · review ' . ep_h((string) ($q['image']['review'] ?? '—'));
    return $h;
}
$lastCron = $S['last_cron_run'] !== '' ? date('d M Y H:i', strtotime($S['last_cron_run'])) : 'never';
$hasKeys = array_filter(array_keys(aiblog_providers()), static fn($p) => trim($S['key_' . $p]) !== '');
$envNames = ['openai' => 'OPENAI_API_KEY', 'gemini' => 'GEMINI_API_KEY', 'claude' => 'ANTHROPIC_API_KEY'];

cms_page_start('AI Blog Automation', 'ai_blog.manage', 'ai_blog.manage', $tab === 'analytics', 'Weekly research → AI article → image → publish');
?>
<ul class="nav nav-tabs mb-4">
  <?php foreach ($tabs as $k => $label): if ($k === 'audit' && $tab !== 'audit') { continue; } ?>
  <li class="nav-item"><a class="nav-link<?= $tab === $k ? ' active' : '' ?>" href="ai-blog.php?tab=<?= $k ?>"><?= ep_h($label) ?></a></li>
  <?php endforeach; ?>
</ul>

<?php if ($tab === 'overview'): ?>
<div class="row g-3 mb-4">
  <div class="col-md-3"><div class="card h-100"><div class="card-body"><div class="text-muted small">Automation</div>
    <div class="fs-4"><?= $S['enabled'] === '1' ? '<span class="text-success">Enabled</span>' : '<span class="text-danger">Disabled</span>' ?></div>
    <div class="small text-muted">Mode: <?= $S['auto_publish'] === '1' ? 'Automatic publishing' : 'Draft for approval' ?></div></div></div></div>
  <div class="col-md-3"><div class="card h-100"><div class="card-body"><div class="text-muted small">Next scheduled run</div>
    <div class="fs-5"><?= $next ? ep_h($next->format('D, d M Y H:i')) : '—' ?></div><div class="small text-muted"><?= ep_h($S['timezone']) ?></div></div></div></div>
  <div class="col-md-3"><div class="card h-100"><div class="card-body"><div class="text-muted small">Last cron heartbeat</div>
    <div class="fs-5"><?= ep_h($lastCron) ?></div><div class="small text-muted">Cron should run hourly</div></div></div></div>
  <div class="col-md-3"><div class="card h-100"><div class="card-body"><div class="text-muted small">Last job</div>
    <div class="fs-5"><?= $lastJob ? $badge((string) $lastJob['status']) : '—' ?></div>
    <div class="small text-muted"><?= $lastJob ? ep_h(mb_substr((string) ($lastJob['topic'] ?: 'no topic yet'), 0, 50)) : 'No runs yet' ?></div></div></div></div>
</div>
<?php if (!$hasKeys): ?><div class="alert alert-warning">No AI API key is configured yet. Add one under <a href="?tab=api">AI API Settings</a>.</div><?php endif; ?>
<?php if ($lastJob && $lastJob['status'] === 'failed'): ?><div class="alert alert-danger"><strong>Last job failed</strong> (stage <?= ep_h((string) $lastJob['stage']) ?>): <?= ep_h((string) $lastJob['error_message']) ?></div><?php endif; ?>
<div class="card mb-4"><div class="card-body">
  <h5>Run a generation now</h5>
  <p class="text-muted small mb-3">Runs the whole pipeline (research → article → image → publish) in this request — it can take 1–3 minutes. Limited to 5 per hour.</p>
  <form method="post" class="row g-2 align-items-end" onsubmit="var b=this.querySelector('button');b.disabled=true;b.textContent='Generating… please wait';">
    <input type="hidden" name="_csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="run_now"><input type="hidden" name="return_tab" value="blogs">
    <div class="col-md-4"><label class="form-label small">Category (optional)</label>
      <select name="category" class="form-select"><option value="">Auto (best fit for the topic)</option>
      <?php foreach (preg_split('/\R/', $S['categories']) as $c): if (trim($c) === '') continue; ?><option><?= ep_h(trim($c)) ?></option><?php endforeach; ?></select></div>
    <div class="col-auto"><button class="btn btn-primary" <?= $hasKeys ? '' : 'disabled' ?>><i class="bi bi-magic"></i> Generate now</button></div>
  </form>
</div></div>

<?php elseif ($tab === 'settings'): ?>
<form method="post" class="card"><div class="card-body">
  <input type="hidden" name="_csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="save_settings"><input type="hidden" name="return_tab" value="settings">
  <div class="row g-3">
    <div class="col-12"><div class="form-check form-switch"><input class="form-check-input" type="checkbox" name="enabled" id="en" <?= $S['enabled'] === '1' ? 'checked' : '' ?>><label class="form-check-label" for="en"><strong>Enable weekly automation</strong></label></div></div>
    <div class="col-12"><div class="form-check form-switch"><input class="form-check-input" type="checkbox" name="auto_publish" id="ap" <?= $S['auto_publish'] === '1' ? 'checked' : '' ?>><label class="form-check-label" for="ap"><strong>Automatic publishing</strong> <span class="text-muted">(off = save as draft for admin approval)</span></label></div></div>
    <div class="col-md-3"><label class="form-label">Day of week</label><select name="schedule_day" class="form-select">
      <?php foreach ([1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday'] as $k => $v): ?><option value="<?= $k ?>" <?= (int) $S['schedule_day'] === $k ? 'selected' : '' ?>><?= $v ?></option><?php endforeach; ?></select></div>
    <div class="col-md-3"><label class="form-label">Time</label><input type="time" name="schedule_time" class="form-control" value="<?= ep_h($S['schedule_time']) ?>"></div>
    <div class="col-md-3"><label class="form-label">Timezone</label><input name="timezone" class="form-control" list="tzs" value="<?= ep_h($S['timezone']) ?>"><datalist id="tzs"><option value="Asia/Karachi"><option value="UTC"></datalist></div>
    <div class="col-md-3"><label class="form-label">Publish every N weeks</label><input type="number" min="1" max="8" name="frequency_weeks" class="form-control" value="<?= ep_h($S['frequency_weeks']) ?>"></div>
    <div class="col-md-3"><label class="form-label">Min words</label><input type="number" name="min_words" class="form-control" value="<?= ep_h($S['min_words']) ?>"></div>
    <div class="col-md-3"><label class="form-label">Max words</label><input type="number" name="max_words" class="form-control" value="<?= ep_h($S['max_words']) ?>"></div>
    <div class="col-md-3"><label class="form-label">Max source age (days)</label><input type="number" name="max_source_age_days" class="form-control" value="<?= ep_h($S['max_source_age_days']) ?>"></div>
    <div class="col-md-3"><label class="form-label">Failure notification email</label><input type="email" name="notify_email" class="form-control" value="<?= ep_h($S['notify_email']) ?>"></div>
    <div class="col-md-4"><label class="form-label">Max attempts per job</label><input type="number" name="max_attempts" class="form-control" value="<?= ep_h($S['max_attempts']) ?>"></div>
    <div class="col-md-4"><label class="form-label">Retry delay (minutes)</label><input type="number" name="retry_minutes" class="form-control" value="<?= ep_h($S['retry_minutes']) ?>"></div>
    <div class="col-md-4"><label class="form-label">API timeout (seconds)</label><input type="number" name="timeout_seconds" class="form-control" value="<?= ep_h($S['timeout_seconds']) ?>"></div>
    <div class="col-md-6"><label class="form-label">Blog categories (one per line)</label><textarea name="categories" rows="8" class="form-control"><?= ep_h($S['categories']) ?></textarea></div>
    <div class="col-md-6"><label class="form-label">Research RSS/Atom feeds (one per line)</label><textarea name="feed_urls" rows="8" class="form-control"><?= ep_h($S['feed_urls']) ?></textarea></div>
  </div>
  <h6 class="mt-4 mb-2">Editorial quality &amp; visuals</h6>
  <div class="row g-3">
    <?php foreach (['quality_gate' => ['Quality gate', 'Score every article; below-threshold articles are saved as drafts and never auto-published'], 'editorial_review' => ['AI editorial review + revisions', 'A second AI pass reviews tone, repetition, facts and SEO, then rewrites'], 'art_direction' => ['AI art direction', 'Write a unique visual brief (style A–E) per article'], 'image_overlay' => ['Brand composition', 'Add headline, category chip and the real EduPortal logo after generation'], 'image_review' => ['Image review', 'Vision check of relevance/design; one regeneration if it scores low'], 'inline_visuals' => ['In-article visuals', 'Add a source-backed chart or process figure only when the data supports it']] as $sk => [$sl, $sd]): ?>
    <div class="col-md-6"><div class="form-check form-switch"><input class="form-check-input" type="checkbox" name="<?= $sk ?>" id="sw_<?= $sk ?>" <?= $S[$sk] === '1' ? 'checked' : '' ?>><label class="form-check-label" for="sw_<?= $sk ?>"><strong><?= $sl ?></strong> <span class="text-muted small">— <?= $sd ?></span></label></div></div>
    <?php endforeach; ?>
    <div class="col-md-4"><label class="form-label">Max revisions</label><input type="number" min="0" max="4" name="max_revisions" class="form-control" value="<?= ep_h($S['max_revisions']) ?>"></div>
    <div class="col-md-4"><label class="form-label">Min text quality score (0–10)</label><input type="number" step="0.1" min="3" max="10" name="min_quality_score" class="form-control" value="<?= ep_h($S['min_quality_score']) ?>"></div>
    <div class="col-md-4"><label class="form-label">Min image score (0–10)</label><input type="number" step="0.1" min="3" max="10" name="min_image_score" class="form-control" value="<?= ep_h($S['min_image_score']) ?>"></div>
  </div>
  <button class="btn btn-primary mt-4">Save settings</button>
</div></form>

<?php elseif ($tab === 'api'): ?>
<?php
$meta = [
    'openai' => ['name' => 'OpenAI', 'color' => '#10a37f', 'letter' => 'O', 'docs' => 'https://platform.openai.com/docs/api-reference', 'env' => 'OPENAI_API_KEY', 'keyhint' => 'sk-…', 'console' => 'https://platform.openai.com/api-keys'],
    'gemini' => ['name' => 'Google Gemini', 'color' => '#4285f4', 'letter' => 'G', 'docs' => 'https://ai.google.dev/gemini-api/docs', 'env' => 'GEMINI_API_KEY', 'keyhint' => 'AIza…', 'console' => 'https://aistudio.google.com/apikey'],
    'claude' => ['name' => 'Anthropic Claude', 'color' => '#d97757', 'letter' => 'A', 'docs' => 'https://docs.anthropic.com/', 'env' => 'ANTHROPIC_API_KEY', 'keyhint' => 'sk-ant-…', 'console' => 'https://console.anthropic.com/settings/keys'],
];
$ago = static fn(string $t): string => $t === '' ? '—' : date('d M Y, H:i', strtotime($t));
?>
<div class="alert alert-info small">Keys are encrypted (AES-256-GCM) before they are stored and are never sent back to the browser — only a masked tail is shown. Leave the key field empty to keep the saved key; type a new key to replace it. A ChatGPT / Claude / Gemini <em>subscription</em> does not include API access: create keys in each provider's developer console.</div>
<div class="alert alert-secondary small"><strong>OpenAI-only mode.</strong> OpenAI is the active provider. Gemini and Claude stay installed but disabled; to use them later, expand the section below, add a key, switch the provider on, test it and select it under Provider roles.</div>
<?php $others = []; ob_start(); ?>
<div class="row g-3 mb-4">
<?php foreach ($meta as $p => $mt):
    if ($p !== 'openai') { ob_start(); }
    $fromEnv = ep_env($mt['env'], '') !== '';
    $hasKey = trim($S['key_' . $p]) !== '';
    $en = $S['enabled_' . $p] !== '0';
    $ts = $S['test_status_' . $p];
    if (!$hasKey) { $st = ['secondary', 'Not configured']; }
    elseif (!$en) { $st = ['secondary', 'Disabled']; }
    elseif ($ts === 'ok') { $st = ['success', 'Connected']; }
    elseif ($ts === 'fail') { $st = ['danger', aiblog_kind_label($S['test_kind_' . $p])]; }
    else { $st = ['warning', 'Saved — not tested yet']; }
?>
<div class="col-xl-4 col-lg-6" id="card-<?= $p ?>"><div class="card h-100"><div class="card-body d-flex flex-column">
  <div class="d-flex align-items-center mb-3">
    <svg width="40" height="40" viewBox="0 0 40 40" class="me-3" role="img" aria-label="<?= ep_h($mt['name']) ?>"><circle cx="20" cy="20" r="20" fill="<?= $mt['color'] ?>"/><text x="20" y="27" text-anchor="middle" font-family="Arial" font-weight="700" font-size="20" fill="#fff"><?= $mt['letter'] ?></text></svg>
    <div><h5 class="mb-0"><?= ep_h($mt['name']) ?></h5><a class="small" target="_blank" rel="noopener" href="<?= ep_h($mt['docs']) ?>">API documentation ↗</a></div>
    <span class="badge text-bg-<?= $st[0] ?> ms-auto"><?= ep_h($st[1]) ?></span>
  </div>
  <dl class="row small mb-3">
    <dt class="col-5 text-muted fw-normal">Configuration</dt><dd class="col-7"><?= $hasKey ? ($fromEnv ? 'Key set in server .env' : 'Key saved · <code>' . ep_h(aiblog_mask($S['key_' . $p])) . '</code>') : 'No key saved' ?></dd>
    <dt class="col-5 text-muted fw-normal">Last successful connection</dt><dd class="col-7"><?= ep_h($ago($S['test_ok_at_' . $p])) ?></dd>
    <dt class="col-5 text-muted fw-normal">Last test</dt><dd class="col-7"><?= $ts === '' ? 'Never tested' : ep_h($ago($S['test_at_' . $p])) ?></dd>
  </dl>
  <?php if ($ts === 'fail' && $S['test_msg_' . $p] !== ''): ?><div class="small py-2 px-3 rounded mb-3" style="background:#fdecea;color:#b42318;border:1px solid #f5c2bd"><?= ep_h($S['test_msg_' . $p]) ?></div><?php endif; ?>
  <?php if ($ts === 'ok'): ?><div class="small py-2 px-3 rounded mb-3" style="background:#e7f6ec;color:#146c2e;border:1px solid #b8e0c4"><?= ep_h($S['test_msg_' . $p]) ?></div><?php endif; ?>
  <form method="post" autocomplete="off">
    <input type="hidden" name="_csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="save_provider"><input type="hidden" name="provider" value="<?= $p ?>"><input type="hidden" name="return_tab" value="api">
    <label class="form-label small mb-1"><?= ep_h($mt['name']) ?> API key</label>
    <input type="password" name="key_<?= $p ?>" class="form-control mb-1" autocomplete="new-password" spellcheck="false" placeholder="<?= $fromEnv ? 'Managed in .env' : ($hasKey ? 'Saved — type a new key to replace it' : 'Paste API key (' . ep_h($mt['keyhint']) . ')') ?>" <?= $fromEnv ? 'disabled' : '' ?>>
    <div class="small text-muted mb-3">Empty = keep the saved key. <a target="_blank" rel="noopener" href="<?= ep_h($mt['console']) ?>">Get a key ↗</a></div>
    <label class="form-label small mb-1">Model name</label>
    <input name="model_<?= $p ?>" class="form-control mb-3" value="<?= ep_h($S['model_' . $p]) ?>" spellcheck="false">
    <?php if ($p === 'openai'): ?><label class="form-label small mb-1">Image generation model</label><input name="image_model_openai" class="form-control mb-3" value="<?= ep_h($S['image_model_openai']) ?>" spellcheck="false"><?php endif; ?>
    <?php if ($p === 'gemini'): ?><label class="form-label small mb-1">Image generation model</label><input name="image_model_gemini" class="form-control mb-3" value="<?= ep_h($S['image_model_gemini']) ?>" spellcheck="false"><?php endif; ?>
    <div class="form-check form-switch mb-3"><input class="form-check-input" type="checkbox" name="enabled_<?= $p ?>" id="en-<?= $p ?>" <?= $en ? 'checked' : '' ?>><label class="form-check-label" for="en-<?= $p ?>">Provider enabled</label></div>
    <button class="btn btn-primary btn-sm"><i class="bi bi-save"></i> Save</button>
  </form>
  <div class="mt-2 d-flex gap-2 flex-wrap">
    <form method="post" onsubmit="var b=this.querySelector('button');b.disabled=true;b.textContent='Testing… (up to 30 s)';">
      <input type="hidden" name="_csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="test_provider"><input type="hidden" name="provider" value="<?= $p ?>"><input type="hidden" name="return_tab" value="api">
      <button class="btn btn-outline-primary btn-sm" <?= $hasKey ? '' : 'disabled' ?>><i class="bi bi-plug"></i> Test Connection</button></form>
    <?php if ($p === 'openai' && $hasKey): ?>
    <form method="post" onsubmit="var b=this.querySelector('button');b.disabled=true;b.textContent='Generating image… (up to 2 min)';"><input type="hidden" name="_csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="test_image"><input type="hidden" name="return_tab" value="api">
      <button class="btn btn-outline-primary btn-sm" title="Makes one real image request (costs a few cents) — nothing is published"><i class="bi bi-image"></i> Test image generation</button></form>
    <?php endif; ?>
    <?php if ($hasKey && !$fromEnv): ?>
    <form method="post" onsubmit="return confirm('Remove the saved <?= ep_h($mt['name']) ?> key?')"><input type="hidden" name="_csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="remove_key"><input type="hidden" name="provider" value="<?= $p ?>"><input type="hidden" name="return_tab" value="api">
      <button class="btn btn-outline-danger btn-sm"><i class="bi bi-trash"></i> Remove key</button></form>
    <?php endif; ?>
  </div>
</div></div></div>
<?php
    if ($p !== 'openai') { $others[] = ob_get_clean(); }
endforeach; ?>
</div>
<?php $openaiCard = ob_get_clean(); echo str_replace('col-xl-4 col-lg-6', 'col-xl-6 col-lg-8', $openaiCard); ?>
<details class="mb-4"<?= (trim($S['key_gemini']) !== '' || trim($S['key_claude']) !== '' || $S['enabled_gemini'] === '1' || $S['enabled_claude'] === '1') ? ' open' : '' ?>><summary class="mb-3 fw-semibold" style="cursor:pointer">Other providers — disabled, reserved for future use</summary>
<div class="row g-3"><?= implode('', $others) ?></div></details>

<?php
$opts = static function (string $sel, bool $allowNone = false, array $exclude = []) use ($S): string {
    $h = '<option value="">' . ($allowNone ? 'None' : '— choose —') . '</option>';
    foreach (aiblog_providers() as $p => $label) {
        if (in_array($p, $exclude, true)) { continue; }
        $verified = aiblog_provider_verified($p);
        if (!$verified && ($p !== $sel || $S['test_status_' . $p] === 'fail')) { continue; }
        if (!aiblog_provider_usable($p)) { continue; }
        $h .= '<option value="' . $p . '"' . ($p === $sel ? ' selected' : '') . '>' . ep_h($label) . ($verified ? '' : ' (not verified)') . '</option>';
    }
    return $h;
};
$imgOpts = '<option value="none"' . ($S['image_provider'] === 'none' ? ' selected' : '') . '>None (use fallback image)</option>';
foreach (['openai', 'gemini'] as $p) {
    if (!aiblog_provider_usable($p) || (!aiblog_provider_verified($p) && ($S['image_provider'] !== $p || $S['test_status_' . $p] === 'fail'))) { continue; }
    $imgOpts .= '<option value="' . $p . '"' . ($S['image_provider'] === $p ? ' selected' : '') . '>' . ep_h(aiblog_providers()[$p]) . ' images' . (aiblog_provider_verified($p) ? '' : ' (not verified)') . '</option>';
}
?>
<form method="post" class="card" id="selection"><div class="card-body">
  <h5>Provider roles</h5>
  <p class="small text-muted">Only providers with a saved key, switched on and with a successful real connection test are offered. Test a provider above to make it selectable.</p>
  <input type="hidden" name="_csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="save_providers"><input type="hidden" name="return_tab" value="api">
  <div class="row g-3">
    <div class="col-md-3"><label class="form-label">Primary AI provider</label><select name="primary_provider" class="form-select"><?= $opts($S['primary_provider']) ?></select></div>
    <div class="col-md-3"><label class="form-label">Fallback AI provider</label><select name="fallback_provider" class="form-select"><?= $opts($S['fallback_provider'], true) ?></select></div>
    <div class="col-md-3"><label class="form-label">Content review provider</label><select name="review_provider" class="form-select"><?= $opts($S['review_provider'], true) ?></select><div class="form-text">Optional second fact-check of each article against its sources.</div></div>
    <div class="col-md-3"><label class="form-label">Image generation provider</label><select name="image_provider" class="form-select"><?= $imgOpts ?></select><div class="form-text">Claude has no image API.</div></div>
  </div>
  <button class="btn btn-primary mt-3">Save provider selection</button>
</div></form>

<?php elseif ($tab === 'blogs'): ?>
<?php
$jobs = $m->rawQuery('SELECT j.*, b.title AS blog_title FROM ep_ai_blog_jobs j LEFT JOIN ep_blogs b ON b.id = j.blog_id ORDER BY j.id DESC LIMIT 100');
$hid = static fn(string $a, int $id): string => '<input type="hidden" name="_csrf" value="' . ep_h(cms_csrf()) . '"><input type="hidden" name="action" value="' . $a . '"><input type="hidden" name="job_id" value="' . $id . '"><input type="hidden" name="return_tab" value="blogs">';
?>
<div class="card"><div class="table-responsive"><table class="table table-hover align-middle mb-0">
  <thead class="table-light"><tr><th>#</th><th>Article / topic</th><th>Status</th><th>Stages</th><th>Editorial / image quality</th><th>Provider</th><th>Words</th><th>When</th><th style="width:250px">Actions</th></tr></thead>
  <tbody>
  <?php if (!$jobs): ?><tr><td colspan="9" class="text-center text-muted py-4">No generation jobs yet.</td></tr><?php endif; ?>
  <?php foreach ($jobs as $j): $jid = (int) $j['id']; ?>
    <tr>
      <td class="text-muted small"><?= $jid ?></td>
      <td style="max-width:320px"><strong><?= ep_h((string) ($j['blog_title'] ?: $j['topic'] ?: '—')) ?></strong>
        <div class="small text-muted"><?= ep_h((string) $j['category']) ?> · <?= ep_h((string) $j['trigger_type']) ?></div>
        <?php if ($j['public_url'] && $j['status'] === 'published'): ?><a class="small" target="_blank" rel="noopener" href="<?= ep_h((string) $j['public_url']) ?>">View public page</a><?php endif; ?>
        <?php if ($j['image_status'] === 'failed'): ?><div class="small text-danger"><strong>Image failed</strong> (placeholder used): <?= ep_h(mb_substr((string) $j['image_error'], 0, 200)) ?></div><?php endif; ?>
        <?php if (!empty($j['draft_reason'])): ?><div class="small" style="color:#b45309"><strong>Held as draft:</strong> <?= ep_h(mb_substr((string) $j['draft_reason'], 0, 240)) ?></div><?php endif; ?>
        <?php if ($j['error_message']): ?><div class="small text-danger"><?= ep_h(mb_substr((string) $j['error_message'], 0, 220)) ?></div><?php endif; ?></td>
      <td><?= $badge((string) $j['status']) ?><?php if ($j['status'] === 'failed' && $j['next_retry_at']): ?><div class="small text-muted">retry <?= ep_h(date('d M H:i', strtotime((string) $j['next_retry_at']))) ?></div><?php endif; ?></td>
      <td class="small">R <?= $badge((string) $j['research_status']) ?> G <?= $badge((string) $j['generation_status']) ?> I <?= $badge((string) $j['image_status']) ?> P <?= $badge((string) $j['publish_status']) ?></td>
      <td class="small"><?= aiblog_quality_cell($j) ?></td>
      <td class="small"><?= ep_h((string) $j['provider_used']) ?></td>
      <td class="small"><?= $j['word_count'] ? (int) $j['word_count'] : '—' ?></td>
      <td class="small"><?= ep_h(date('d M Y H:i', strtotime((string) $j['created_at']))) ?></td>
      <td>
        <?php if ($j['blog_id']): ?><a class="btn btn-sm btn-outline-secondary" href="ai-blog.php?tab=review&job=<?= $jid ?>">Review</a> <a class="btn btn-sm btn-outline-secondary" href="blogs.php?edit=<?= (int) $j['blog_id'] ?>">Edit</a><?php endif; ?>
        <?php if ($j['status'] === 'draft'): ?><form method="post" class="d-inline"><?= $hid('approve', $jid) ?><button class="btn btn-sm btn-success">Approve</button></form><?php endif; ?>
        <?php if ($j['status'] === 'failed'): ?><form method="post" class="d-inline" onsubmit="this.querySelector('button').disabled=true"><?= $hid('retry_job', $jid) ?><button class="btn btn-sm btn-warning">Retry</button></form>
        <?php elseif (in_array($j['status'], ['published', 'draft'], true)): ?><form method="post" class="d-inline" onsubmit="return confirm('Regenerate this article? Its text and image will be replaced (same URL).')"><?= $hid('regenerate', $jid) ?><button class="btn btn-sm btn-outline-primary">Regenerate</button></form><?php endif; ?>
        <?php if ($j['blog_id']): ?><a class="btn btn-sm btn-outline-secondary" href="ai-blog.php?tab=audit&blog=<?= (int) $j['blog_id'] ?>">Audit</a>
        <form method="post" class="d-inline" onsubmit="if(!confirm('Generate a NEW featured image for this article? Text and URL stay the same.')){return false;}this.querySelector('button').disabled=true"><input type="hidden" name="_csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="regenerate_image"><input type="hidden" name="blog_id" value="<?= (int) $j['blog_id'] ?>"><input type="hidden" name="return_tab" value="blogs"><button class="btn btn-sm btn-outline-primary" title="Replace only the featured image"><i class="bi bi-image"></i></button></form><?php endif; ?>
        <?php if ($j['blog_id']): ?><form method="post" class="d-inline" onsubmit="return confirm('Permanently delete this article from the blog?')"><?= $hid('delete_article', $jid) ?><button class="btn btn-sm btn-outline-danger"><i class="bi bi-trash"></i></button></form><?php endif; ?>
      </td>
    </tr>
  <?php endforeach; ?>
  </tbody></table></div></div>

<?php elseif ($tab === 'review'): ?>
<?php
$jid = (int) ($_GET['job'] ?? 0);
$rj = $jid ? aiblog_get_job($jid) : null;
if (!$rj):
    $pending = $m->rawQuery("SELECT j.*, b.title AS blog_title FROM ep_ai_blog_jobs j LEFT JOIN ep_blogs b ON b.id = j.blog_id WHERE j.blog_id IS NOT NULL ORDER BY (j.status = 'draft') DESC, j.id DESC LIMIT 30");
?>
<div class="card"><div class="card-body"><p class="text-muted mb-3">Inspect an article and its image <strong>before</strong> it goes live. Drafts held by the quality gate (or by &ldquo;Automatic publishing&rdquo; being off) are listed first.</p>
<table class="table table-sm align-middle mb-0"><thead class="table-light"><tr><th>#</th><th>Article</th><th>Status</th><th>Quality</th><th></th></tr></thead><tbody>
<?php foreach ($pending as $pj): ?><tr><td><?= (int) $pj['id'] ?></td><td><?= ep_h((string) ($pj['blog_title'] ?: $pj['topic'])) ?><?php if (!empty($pj['draft_reason'])): ?><div class="small" style="color:#b45309"><?= ep_h(mb_substr((string) $pj['draft_reason'], 0, 160)) ?></div><?php endif; ?></td><td><?= $badge((string) $pj['status']) ?></td><td class="small"><?= aiblog_quality_cell($pj) ?></td><td><a class="btn btn-sm btn-primary" href="ai-blog.php?tab=review&job=<?= (int) $pj['id'] ?>">Inspect</a></td></tr><?php endforeach; ?>
<?php if (!$pending): ?><tr><td colspan="5" class="text-center text-muted py-4">No generated articles yet.</td></tr><?php endif; ?>
</tbody></table></div></div>
<?php else:
    $blog = $rj['blog_id'] ? ($m->rawQuery('SELECT * FROM ep_blogs WHERE id = ? LIMIT 1', [(int) $rj['blog_id']])[0] ?? null) : null;
    $q = json_decode((string) ($rj['quality_json'] ?? ''), true) ?: [];
    $ad = json_decode((string) ($rj['art_direction'] ?? ''), true) ?: [];
    $kv = static function (array $rows): string {
        $h = '<table class="table table-sm mb-0"><tbody>';
        foreach ($rows as $k => $v) { $h .= '<tr><th style="width:34%" class="text-muted fw-normal">' . ep_h((string) $k) . '</th><td>' . $v . '</td></tr>'; }
        return $h . '</tbody></table>';
    };
    $rhid = '<input type="hidden" name="_csrf" value="' . $csrf . '"><input type="hidden" name="job_id" value="' . $jid . '"><input type="hidden" name="review_job" value="' . $jid . '"><input type="hidden" name="return_tab" value="review">';
?>
<p><a href="ai-blog.php?tab=review">&larr; All articles</a></p>
<div class="row g-3">
  <div class="col-lg-7">
    <div class="card"><div class="card-body">
      <div class="d-flex flex-wrap gap-2 align-items-center mb-2"><?= $badge((string) $rj['status']) ?><strong><?= ep_h((string) ($blog['title'] ?? $rj['topic'])) ?></strong></div>
      <?php if (!empty($rj['draft_reason'])): ?><div class="alert alert-warning py-2 small"><strong>Held as draft:</strong> <?= ep_h((string) $rj['draft_reason']) ?></div><?php endif; ?>
      <?php if ($blog): ?>
        <?php if ($blog['featured_image']): ?><img src="../<?= ep_h((string) $blog['featured_image']) ?>" alt="<?= ep_h((string) $rj['image_alt']) ?>" style="width:100%;border-radius:10px;margin-bottom:12px"><?php endif; ?>
        <p class="text-muted small"><?= ep_h((string) $blog['excerpt']) ?></p>
        <div class="border rounded p-3" style="max-height:560px;overflow:auto;background:#fff"><?= $blog['content'] ?></div>
      <?php else: ?><p class="text-muted">No article saved for this job.</p><?php endif; ?>
    </div></div>
  </div>
  <div class="col-lg-5">
    <div class="card mb-3"><div class="card-body">
      <h6>Actions</h6>
      <div class="d-flex flex-wrap gap-2">
        <?php if ($rj['status'] === 'draft' && $blog): ?><form method="post"><input type="hidden" name="action" value="approve"><?= $rhid ?><button class="btn btn-success">Approve &amp; publish</button></form><?php endif; ?>
        <?php if ($blog): ?><form method="post" onsubmit="if(!confirm('Generate a NEW featured image? Text and URL stay the same.')){return false;}this.querySelector('button').disabled=true"><input type="hidden" name="action" value="regenerate_image"><input type="hidden" name="blog_id" value="<?= (int) $blog['id'] ?>"><?= $rhid ?><button class="btn btn-outline-primary"><i class="bi bi-image"></i> Regenerate image</button></form>
        <a class="btn btn-outline-secondary" href="blogs.php?edit=<?= (int) $blog['id'] ?>">Edit text</a>
        <a class="btn btn-outline-secondary" href="ai-blog.php?tab=audit&blog=<?= (int) $blog['id'] ?>">Audit</a><?php endif; ?>
      </div>
    </div></div>
    <div class="card mb-3"><div class="card-body"><h6>Quality</h6>
      <?= $kv([
        'Editorial status' => ep_h((string) ($rj['editorial_status'] ?: '—')),
        'Content quality score' => $rj['quality_score'] !== null ? '<strong>' . ep_h((string) $rj['quality_score']) . '</strong> / 10 (threshold ' . ep_h($S['min_quality_score']) . ')' : '—',
        'Writing review (AI editor)' => ep_h((string) ($q['text']['review_status'] ?? '—')) . ' · ' . (int) $rj['revisions'] . ' revision(s)',
        'Source verification' => ep_h((string) ($rj['source_status'] ?: '—')),
        'Image generation' => ep_h((string) ($rj['image_status'] ?: '—')) . ' · ' . ep_h((string) $rj['image_model']),
        'Image score' => isset($q['image']['score']) ? '<strong>' . ep_h((string) $q['image']['score']) . '</strong> / 10 (threshold ' . ep_h($S['min_image_score']) . ') · review ' . ep_h((string) ($q['image']['review'] ?? '—')) : '—',
        'In-article visual' => ep_h((string) ($q['visual'] ?? '—')),
      ]) ?>
      <?php if (!empty($q['text']['dimensions'])): ?><h6 class="mt-3">Score breakdown</h6><?php $rows = []; foreach ($q['text']['dimensions'] as $dk => $dv) { $rows[ucwords(str_replace('_', ' ', $dk))] = ep_h((string) $dv) . ' / 10'; } echo $kv($rows); endif; ?>
      <?php $iss = array_merge($q['text']['issues'] ?? [], $q['image']['issues'] ?? []); if ($iss): ?><h6 class="mt-3">Findings</h6><ul class="small mb-0"><?php foreach ($iss as $i) { echo '<li>' . ep_h((string) $i) . '</li>'; } ?></ul><?php endif; ?>
      <?php if (!empty($q['text']['log'])): ?><h6 class="mt-3">Revision log</h6><ul class="small mb-0"><?php foreach ($q['text']['log'] as $l) { echo '<li>' . ep_h((string) $l) . '</li>'; } ?></ul><?php endif; ?>
      <p class="small text-muted mt-3 mb-0">Scores are editorial quality signals (repetition, specificity, sourcing, structure, SEO, AI-editor review). They are not an &ldquo;AI-detector&rdquo; result and do not prove human authorship.</p>
    </div></div>
    <?php if ($ad): ?><div class="card"><div class="card-body"><h6>Image art direction</h6>
      <?= $kv([
        'Style' => ep_h($ad['style'] . ' — ' . ($ad['style_name'] ?? '')),
        'Concept' => ep_h((string) ($ad['concept'] ?? '')),
        'Audience' => ep_h((string) ($ad['audience'] ?? '')),
        'Storytelling' => ep_h((string) ($ad['storytelling'] ?? '')),
        'Composition' => ep_h((string) ($ad['composition'] ?? '')),
        'Lighting' => ep_h((string) ($ad['lighting'] ?? '')),
        'Palette' => ep_h((string) ($ad['palette'] ?? '')),
        'Headline (composed)' => ep_h((string) ($ad['typography']['headline'] ?? '')),
        'Branding' => ep_h((string) ($ad['branding'] ?? '')),
        'Purpose' => ep_h((string) ($ad['purpose'] ?? '')),
        'Brief written by' => ep_h((string) ($ad['source'] ?? '')),
      ]) ?></div></div><?php endif; ?>
  </div>
</div>
<?php endif; ?>

<?php elseif ($tab === 'logs'): ?>
<?php $imgJobs = $m->rawQuery('SELECT j.id, j.image_status, j.image_provider, j.image_model, j.image_path, j.image_alt, j.image_error, j.created_at, b.title FROM ep_ai_blog_jobs j LEFT JOIN ep_blogs b ON b.id = j.blog_id WHERE j.image_status IS NOT NULL ORDER BY j.id DESC LIMIT 30'); ?>
<h6 class="mb-2">Featured image generation</h6>
<div class="card mb-4"><div class="table-responsive"><table class="table table-sm align-middle mb-0">
  <thead class="table-light"><tr><th>Job</th><th>Article</th><th>Status</th><th>Provider / model</th><th>File</th><th>Alt text</th><th>Error</th></tr></thead><tbody>
  <?php if (!$imgJobs): ?><tr><td colspan="7" class="text-center text-muted py-3">No image generations yet.</td></tr><?php endif; ?>
  <?php foreach ($imgJobs as $ij): ?><tr class="<?= $ij['image_status'] === 'ok' ? '' : 'table-danger' ?>"><td>#<?= (int) $ij['id'] ?></td><td class="small"><?= ep_h(mb_substr((string) $ij['title'], 0, 60)) ?></td><td><?= $badge((string) $ij['image_status']) ?></td><td class="small"><?= ep_h(trim($ij['image_provider'] . ' / ' . $ij['image_model'], ' /')) ?></td><td class="small"><?= ep_h((string) $ij['image_path']) ?></td><td class="small"><?= ep_h((string) $ij['image_alt']) ?></td><td class="small text-danger"><?= ep_h((string) $ij['image_error']) ?></td></tr><?php endforeach; ?>
  </tbody></table></div></div>
<h6 class="mb-2">Provider calls</h6>
<?php $logs = $m->rawQuery('SELECT * FROM ep_ai_blog_provider_logs ORDER BY id DESC LIMIT 150'); ?>
<div class="card"><div class="table-responsive"><table class="table table-sm align-middle mb-0">
  <thead class="table-light"><tr><th>Time</th><th>Job</th><th>Provider</th><th>Purpose</th><th>Model</th><th>OK</th><th>HTTP</th><th>ms</th><th>Tokens in/out</th><th>Error</th></tr></thead><tbody>
  <?php if (!$logs): ?><tr><td colspan="10" class="text-center text-muted py-4">No provider calls logged yet.</td></tr><?php endif; ?>
  <?php foreach ($logs as $l): ?><tr class="<?= $l['ok'] ? '' : 'table-danger' ?>"><td class="small"><?= ep_h((string) $l['created_at']) ?></td><td><?= $l['job_id'] ? '#' . (int) $l['job_id'] : '—' ?></td><td><?= ep_h((string) $l['provider']) ?></td><td><?= ep_h((string) $l['purpose']) ?></td><td class="small"><?= ep_h((string) $l['model']) ?></td><td><?= $l['ok'] ? '✓' : '✗' ?></td><td><?= ep_h((string) $l['http_status']) ?></td><td><?= (int) $l['latency_ms'] ?></td><td class="small"><?= ep_h((string) $l['tokens_in']) ?> / <?= ep_h((string) $l['tokens_out']) ?></td><td class="small"><?= ep_h((string) $l['error_message']) ?></td></tr><?php endforeach; ?>
  </tbody></table></div></div>

<?php elseif ($tab === 'audit'): ?>
<?php $checks = aiblog_audit_blog((int) ($_GET['blog'] ?? 0)); $nf = count(array_filter($checks, static fn($c) => $c['status'] === 'fail')); $nw = count(array_filter($checks, static fn($c) => $c['status'] === 'warn')); ?>
<p><a href="ai-blog.php?tab=blogs">&larr; Back to Generated Blogs</a></p>
<div class="alert alert-<?= $nf ? 'danger' : ($nw ? 'warning' : 'success') ?>"><?= $nf ? $nf . ' check(s) failed' : 'All critical checks passed' ?><?= $nw ? ', ' . $nw . ' warning(s)' : '' ?>. Each external source link is fetched live, so this page can take a few seconds.</div>
<div class="card"><div class="table-responsive"><table class="table table-sm align-middle mb-0"><thead class="table-light"><tr><th>Area</th><th>Check</th><th>Result</th><th>Detail</th></tr></thead><tbody>
<?php foreach ($checks as $c): ?><tr><td><?= ep_h($c['group']) ?></td><td><?= ep_h($c['name']) ?></td><td><span class="badge text-bg-<?= ['pass' => 'success', 'warn' => 'warning', 'fail' => 'danger'][$c['status']] ?>"><?= ep_h($c['status']) ?></span></td><td class="small"><?= ep_h($c['detail']) ?></td></tr><?php endforeach; ?></tbody></table></div></div>

<?php elseif ($tab === 'analytics'): ?>
<?php
$prov = $m->rawQuery("SELECT provider, COUNT(*) calls, SUM(ok) ok_calls FROM ep_ai_blog_provider_logs WHERE purpose IN ('article','image') GROUP BY provider");
$usedBy = $m->rawQuery("SELECT provider_used, COUNT(*) c FROM ep_ai_blog_jobs WHERE provider_used IS NOT NULL AND status IN ('published','draft') GROUP BY provider_used");
$monthly = $m->rawQuery("SELECT DATE_FORMAT(created_at,'%Y-%m') ym, COUNT(*) total, SUM(status='published') published, SUM(status='failed') failed FROM ep_ai_blog_jobs GROUP BY ym ORDER BY ym DESC LIMIT 12");
$total = (int) ($stat['total'] ?? 0);
$okJobs = (int) ($stat['published'] ?? 0) + (int) ($stat['drafts'] ?? 0);
$rate = $total > 0 ? round($okJobs * 100 / $total) : 0;
?>
<div class="row g-3 mb-4">
  <div class="col-md-3"><div class="card"><div class="card-body"><div class="text-muted small">Generated blogs</div><div class="fs-3"><?= $okJobs ?></div></div></div></div>
  <div class="col-md-3"><div class="card"><div class="card-body"><div class="text-muted small">Published</div><div class="fs-3"><?= (int) ($stat['published'] ?? 0) ?></div></div></div></div>
  <div class="col-md-3"><div class="card"><div class="card-body"><div class="text-muted small">Failed jobs</div><div class="fs-3"><?= (int) ($stat['failed'] ?? 0) ?></div></div></div></div>
  <div class="col-md-3"><div class="card"><div class="card-body"><div class="text-muted small">Success rate</div><div class="fs-3"><?= $rate ?>%</div></div></div></div>
</div>
<div class="row g-3">
  <div class="col-md-6"><div class="card"><div class="card-body"><h6>Provider usage (API calls)</h6><table class="table table-sm mb-0"><thead><tr><th>Provider</th><th>Calls</th><th>Successful</th></tr></thead><tbody>
    <?php foreach ($prov as $p): ?><tr><td><?= ep_h((string) $p['provider']) ?></td><td><?= (int) $p['calls'] ?></td><td><?= (int) $p['ok_calls'] ?></td></tr><?php endforeach; if (!$prov): ?><tr><td colspan="3" class="text-muted">No data yet</td></tr><?php endif; ?></tbody></table>
    <div class="small text-muted mt-2">Articles written by: <?php foreach ($usedBy as $u) { echo ep_h((string) $u['provider_used']) . ' ×' . (int) $u['c'] . ' '; } ?></div></div></div></div>
  <div class="col-md-6"><div class="card"><div class="card-body"><h6>Monthly history</h6><table class="table table-sm mb-0"><thead><tr><th>Month</th><th>Jobs</th><th>Published</th><th>Failed</th></tr></thead><tbody>
    <?php foreach ($monthly as $mo): ?><tr><td><?= ep_h((string) $mo['ym']) ?></td><td><?= (int) $mo['total'] ?></td><td><?= (int) $mo['published'] ?></td><td><?= (int) $mo['failed'] ?></td></tr><?php endforeach; if (!$monthly): ?><tr><td colspan="4" class="text-muted">No data yet</td></tr><?php endif; ?></tbody></table></div></div></div>
</div>
<?php endif; ?>
<?php cms_page_end($tab === 'analytics'); ?>
