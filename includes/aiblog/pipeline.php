<?php
/**
 * AI Blog Automation — job pipeline: scheduling, locking, idempotency,
 * research -> generate -> image -> publish -> verify, retries, notifications.
 */
require_once __DIR__ . '/core.php';
require_once __DIR__ . '/providers.php';
require_once __DIR__ . '/research.php';
require_once __DIR__ . '/content.php';
if (!function_exists('cms_slugify')) {
    require_once dirname(__DIR__, 2) . '/cms/includes/bootstrap.php';
}

function aiblog_site_base(): string
{
    $o = ep_env('AIBLOG_SITE_URL', '');
    if ($o !== '') {
        return rtrim($o, '/');
    }
    return (defined('EP_ENV') && EP_ENV === 'local') ? 'http://localhost/eduportal.pk' : 'https://eduportal.pk';
}

/* ------------------------------------------------------------------ locking */

function aiblog_lock(): bool
{
    global $m;
    $r = $m->rawQuery("SELECT GET_LOCK('ep_ai_blog_run', 0) AS l");
    return (int) ($r[0]['l'] ?? 0) === 1;
}

function aiblog_unlock(): void
{
    global $m;
    $m->rawQuery("SELECT RELEASE_LOCK('ep_ai_blog_run')");
}

/* ------------------------------------------------------------------ schedule */

/** Scheduled moment for the ISO week containing $now (in the configured timezone). */
function aiblog_scheduled_moment(DateTimeImmutable $now): DateTimeImmutable
{
    $day = min(7, max(1, (int) aiblog_setting('schedule_day')));
    [$h, $i] = array_map('intval', explode(':', aiblog_setting('schedule_time') ?: '10:00') + [0, 0]);
    $monday = $now->modify('monday this week')->setTime(0, 0);
    return $monday->modify('+' . ($day - 1) . ' days')->setTime($h, $i);
}

function aiblog_week_key(DateTimeImmutable $d): string
{
    return 'sched-' . $d->format('o-\WW');
}

/** Is a scheduled run due right now? */
function aiblog_schedule_due(?DateTimeImmutable $now = null): bool
{
    global $m;
    if (aiblog_setting('enabled') !== '1') {
        return false;
    }
    $now ??= aiblog_now();
    if ($now < aiblog_scheduled_moment($now)) {
        return false;
    }
    if ($m->rawQuery('SELECT id FROM ep_ai_blog_jobs WHERE job_key = ? LIMIT 1', [aiblog_week_key($now)])) {
        return false;                         // this week already has its job (idempotency)
    }
    $freq = max(1, (int) aiblog_setting('frequency_weeks'));
    if ($freq > 1) {
        $last = $m->rawQuery("SELECT created_at FROM ep_ai_blog_jobs WHERE trigger_type = 'schedule' ORDER BY id DESC LIMIT 1");
        if ($last) {
            $days = (time() - strtotime((string) $last[0]['created_at'])) / 86400;
            if ($days < $freq * 7 - 1) {
                return false;
            }
        }
    }
    return true;
}

function aiblog_next_run(): ?DateTimeImmutable
{
    if (aiblog_setting('enabled') !== '1') {
        return null;
    }
    $now = aiblog_now();
    if (aiblog_schedule_due($now)) {
        return $now;                            // due now; runs at the next cron tick
    }
    $next = aiblog_scheduled_moment($now);
    if ($next <= $now) {
        $next = aiblog_scheduled_moment($now->modify('+1 week'));
    }
    $freq = max(1, (int) aiblog_setting('frequency_weeks'));
    if ($freq > 1) {
        global $m;
        $last = $m->rawQuery("SELECT created_at FROM ep_ai_blog_jobs WHERE trigger_type = 'schedule' ORDER BY id DESC LIMIT 1");
        if ($last) {
            $earliest = (new DateTimeImmutable((string) $last[0]['created_at']))->modify('+' . ($freq * 7 - 1) . ' days');
            while ($next < $earliest) {
                $next = $next->modify('+1 week');
            }
        }
    }
    return $next;
}

/* ------------------------------------------------------------------ job rows */

function aiblog_create_job(string $key, string $trigger, ?string $category = null, ?array $reuse = null): ?int
{
    global $m;
    $row = [
        'job_key' => $key,
        'trigger_type' => $trigger,
        'status' => 'queued',
        'category' => $category,
    ];
    if ($reuse) {
        foreach (['topic', 'source_url', 'sources_json', 'category', 'blog_id'] as $f) {
            if (isset($reuse[$f])) {
                $row[$f] = $reuse[$f];
            }
        }
    }
    try {
        $id = $m->insert('ep_ai_blog_jobs', $row);
    } catch (Throwable $e) {
        return null;
    }
    return $id ? (int) $id : null;      // null => unique key hit: already exists
}

function aiblog_get_job(int $id): ?array
{
    global $m;
    $r = $m->rawQuery('SELECT * FROM ep_ai_blog_jobs WHERE id = ? LIMIT 1', [$id]);
    return $r[0] ?? null;
}

/** Manual-run throttle: at most 5 jobs created per hour. */
function aiblog_rate_limited(): bool
{
    global $m;
    $r = $m->rawQuery("SELECT COUNT(*) AS c FROM ep_ai_blog_jobs WHERE trigger_type IN ('manual','regenerate') AND created_at > (NOW() - INTERVAL 1 HOUR)");
    return (int) ($r[0]['c'] ?? 0) >= 5;
}

/* ------------------------------------------------------------------ execution */

/**
 * Run (or resume) one job. Returns the final job row. Never throws.
 * The caller must hold the run lock.
 */
function aiblog_execute_job(int $jobId): array
{
    @set_time_limit(max(600, (int) aiblog_setting('timeout_seconds') * 6));   // write + review + revisions + art direction + image(s)
    $job = aiblog_get_job($jobId);
    if (!$job) {
        throw new RuntimeException('Job not found.');
    }
    $validation = str_starts_with((string) $job['job_key'], 'validate-');      // dedicated validation run: always draft, never retried
    $attempt = (int) $job['attempts'] + 1;
    aiblog_job_update($jobId, ['status' => 'running', 'attempts' => $attempt, 'started_at' => date('Y-m-d H:i:s'), 'error_message' => null, 'next_retry_at' => null]);
    $stage = 'research';
    try {
        $cats = array_values(array_filter(array_map('trim', preg_split('/\R/', aiblog_setting('categories')))));
        $min = max(300, (int) aiblog_setting('min_words'));
        $max = max($min + 100, (int) aiblog_setting('max_words'));

        // 1. research (reused on retry / regenerate)
        aiblog_job_update($jobId, ['stage' => 'research']);
        $topic = null;
        if (!empty($job['sources_json'])) {
            $sources = json_decode((string) $job['sources_json'], true);
            if (is_array($sources) && $sources) {
                $topic = ['topic' => (string) $job['topic'], 'url' => (string) $job['source_url'], 'sources' => $sources,
                    'category' => (string) ($job['category'] ?: aiblog_pick_category((string) $job['topic'], $cats))];
            }
        }
        if (!$topic) {
            $topic = aiblog_research($cats, $jobId);
            if (!empty($job['category']) && in_array($job['category'], $cats, true)) {
                $topic['category'] = $job['category'];
            }
        }
        aiblog_job_update($jobId, ['research_status' => 'ok', 'topic' => mb_substr($topic['topic'], 0, 255), 'source_url' => mb_substr($topic['url'], 0, 700),
            'sources_json' => json_encode($topic['sources'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'category' => $topic['category']]);

        // 2. generate (one corrective retry if validation fails)
        $stage = 'generate';
        aiblog_job_update($jobId, ['stage' => 'generate']);
        $article = null;
        $used = null;
        $lastErr = '';
        $internal = aiblog_internal_pages();
        for ($try = 1; $try <= 2; $try++) {
            $prompt = aiblog_editorial_user_prompt($topic, $internal, $min, $max, $topic['category']);
            if ($lastErr !== '') {
                $prompt .= "\n\nYour previous answer was rejected: {$lastErr}\nFix exactly that and return the full JSON again.";
            }
            $res = aiblog_text_with_fallback(aiblog_editorial_system_prompt(), $prompt, $jobId, $used, 9000);
            try {
                $article = aiblog_validate_article(aiblog_parse_json($res['text']), $topic, $min, $max);
                $issue = aiblog_review_article($article, $topic, $jobId, (string) $used);
                if ($issue !== null) {
                    throw new RuntimeException('Content review rejected the article: ' . $issue);
                }
                break;
            } catch (Throwable $e) {
                $lastErr = $e->getMessage();
                aiblog_log_call($jobId, (string) $used, 'article', $res['model'] ?? null, false, 200, 0, null, null, $try, 'Validation: ' . $lastErr);
            }
        }
        if (!$article) {
            throw new RuntimeException('Article failed validation: ' . $lastErr);
        }
        aiblog_job_update($jobId, ['generation_status' => 'ok', 'provider_used' => $used, 'word_count' => $article['word_count']]);

        // 2b. editorial review -> revisions -> quality score (can only make the article better or hold it as a draft)
        $stage = 'editorial';
        aiblog_job_update($jobId, ['stage' => 'editorial']);
        $reasons = [];
        $quality = [];
        if (aiblog_setting('quality_gate') === '1') {
            $ed = aiblog_editorial_run($article, $topic, $min, $max, $jobId, (string) $used);
            $article = $ed['article'];
            $ev = $ed['eval'];
            $quality['text'] = ['overall' => $ev['overall'], 'dimensions' => $ev['dimensions'], 'passed' => $ev['passed'], 'blockers' => $ev['blockers'],
                'issues' => array_slice($ev['issues'], 0, 14), 'review_status' => $ev['review_status'], 'review_scores' => $ev['review']['scores'] ?? null,
                'lint' => $ev['lint']['metrics'], 'revisions' => $ed['revisions'], 'log' => $ed['log'], 'source' => $ev['source']];
            aiblog_job_update($jobId, ['editorial_status' => $ed['status'], 'quality_score' => $ev['overall'], 'source_status' => $ev['source']['status'], 'revisions' => $ed['revisions']]);
            if (!$ev['passed']) {
                $reasons[] = 'Editorial quality check failed after ' . $ed['revisions'] . ' revision(s): ' . implode(' ', array_slice($ev['blockers'], 0, 3));
            }
        } else {
            $quality['text'] = ['overall' => null, 'passed' => null, 'note' => 'Quality gate disabled in settings.'];
            aiblog_job_update($jobId, ['editorial_status' => 'off']);
        }
        if (aiblog_setting('inline_visuals') === '1') {
            $fig = aiblog_render_visual($article['visual'] ?? null, $topic);
            $quality['visual'] = $fig !== '' ? 'inserted' : (empty($article['visual']) ? 'none' : 'skipped (data not verifiable from sources)');
            $article['content_html'] = aiblog_insert_visual($article['content_html'], $fig);
        }

        // 3. art direction + image
        $stage = 'image';
        aiblog_job_update($jobId, ['stage' => 'image']);
        $direction = aiblog_art_direction($article, (string) $topic['category'], $jobId);
        aiblog_job_update($jobId, ['art_direction' => json_encode($direction, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
        $img = aiblog_make_image($article, $jobId, (string) $topic['category'], $direction);
        $imgs = $img['paths'];
        $quality['image'] = ['score' => $img['score'], 'issues' => $img['checks']['issues'] ?? [], 'review' => $img['review'] ? 'completed' : 'skipped', 'vision' => $img['review'],
            'composition' => $img['composition'], 'attempts' => $img['attempts']];
        aiblog_job_update($jobId, ['image_status' => $img['status'], 'image_provider' => $img['provider'], 'image_model' => $img['model'],
            'image_path' => $imgs['featured'], 'image_alt' => $img['alt'], 'image_error' => $img['error'], 'quality_json' => json_encode($quality, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
        if ($img['status'] !== 'ok') {
            $reasons[] = 'Featured image generation failed: ' . mb_substr((string) $img['error'], 0, 200);
            aiblog_notify_failure('Featured image generation failed (job #' . $jobId . ')', (string) $img['error'] . "\nThe article was saved as a draft. Regenerate the image from AI Blog Automation > Generated Blogs.");
        } elseif (aiblog_setting('quality_gate') === '1' && (float) $img['score'] < (float) aiblog_setting('min_image_score')) {
            $reasons[] = 'Image quality score ' . $img['score'] . ' is below the threshold ' . aiblog_setting('min_image_score') . '.';
        }

        // 4. publish
        $stage = 'publish';
        aiblog_job_update($jobId, ['stage' => 'publish']);
        if ($validation) {
            $reasons[] = 'Validation run: held as draft by design (never auto-published).';
        }
        $publish = aiblog_setting('auto_publish') === '1' && !$reasons;
        $existing = !empty($job['blog_id']) ? (int) $job['blog_id'] : null;
        if ($existing) {
            $row = $GLOBALS['m']->rawQuery('SELECT slug, status FROM ep_blogs WHERE id = ? LIMIT 1', [$existing]);
            if (!$row) {
                $existing = null;
            } else {
                if ($reasons && $row[0]['status'] === 'published') {
                    // never replace a live article with a version that failed the quality gate
                    throw new RuntimeException('The regenerated version did not meet the quality standard, so the existing published article was left untouched: ' . implode(' ', $reasons));
                }
                $article['slug'] = (string) $row[0]['slug'];          // regenerate keeps the URL
                $publish = $publish || $row[0]['status'] === 'published';
            }
        }
        $blogId = aiblog_publish_article($article, $imgs, $topic['category'], $publish, $existing);
        $slug = $existing ? $article['slug'] : (string) $GLOBALS['m']->rawQuery('SELECT slug FROM ep_blogs WHERE id = ?', [$blogId])[0]['slug'];
        $publicUrl = aiblog_site_base() . '/blog-post.php?slug=' . rawurlencode($slug);
        $GLOBALS['m']->rawQuery('INSERT IGNORE INTO ep_ai_blog_topic_history (job_id, topic, topic_hash, source_url, source_hash, category) VALUES (?,?,?,?,?,?)',
            [$jobId, mb_substr($topic['topic'], 0, 255), sha1(aiblog_norm_title($topic['topic'])), mb_substr($topic['url'], 0, 700), sha1($topic['url']), $topic['category']]);
        if (function_exists('ep_webhook_emit') && !$existing && !$validation) {
            ep_webhook_emit('blog.created', $blogId);
            if ($publish) {
                ep_webhook_emit('blog.published', $blogId);
            }
        }
        aiblog_job_update($jobId, ['blog_id' => $blogId, 'public_url' => $publicUrl, 'publish_status' => $publish ? 'published' : 'draft',
            'draft_reason' => $reasons ? mb_substr(implode(' ', $reasons), 0, 600) : null]);
        if ($reasons && !($validation && count($reasons) === 1)) {
            aiblog_notify_failure('AI blog saved as draft for manual review (job #' . $jobId . ')', implode("\n", $reasons) . "\nReview it under AI Blog Automation > Review.");
        }

        // 5. verify (published posts only)
        $stage = 'verify';
        $note = null;
        if ($publish) {
            $note = aiblog_verify_public($publicUrl, $article['title'], $slug, $imgs['featured']);
        }
        aiblog_job_update($jobId, [
            'status' => $publish ? 'published' : 'draft',
            'stage' => 'done',
            'finished_at' => date('Y-m-d H:i:s'),
            'error_message' => $note,
            'publish_status' => $note ? 'unverified' : ($publish ? 'published' : 'draft'),
        ]);
        if ($note) {
            aiblog_notify_failure('Published but not verified', $publicUrl . "\n" . $note);
        }
    } catch (Throwable $e) {
        $max = max(1, (int) aiblog_setting('max_attempts'));
        $retryAt = (!$validation && $attempt < $max) ? date('Y-m-d H:i:s', time() + max(5, (int) aiblog_setting('retry_minutes')) * 60 * $attempt) : null;
        $fields = ['status' => 'failed', 'stage' => $stage, 'error_message' => mb_substr($e->getMessage(), 0, 2000), 'finished_at' => date('Y-m-d H:i:s'), 'next_retry_at' => $retryAt];
        $fields[$stage === 'research' ? 'research_status' : ($stage === 'generate' || $stage === 'editorial' ? 'generation_status' : ($stage === 'image' ? 'image_status' : 'publish_status'))] = 'failed';
        aiblog_job_update($jobId, $fields);
        if ($retryAt === null) {
            aiblog_notify_failure('Generation failed (job #' . $jobId . ', stage ' . $stage . ')', $e->getMessage());
        }
    }
    return aiblog_get_job($jobId) ?? [];
}

/** Check the public page responds, contains the title, and the sitemap lists it. Returns a problem note or null. */
function aiblog_verify_public(string $url, string $title, string $slug, string $imagePath = ''): ?string
{
    $get = static function (string $u): array {
        if (!empty($GLOBALS['EP_AIBLOG_HTTP']) && is_callable($GLOBALS['EP_AIBLOG_HTTP'])) {
            return ($GLOBALS['EP_AIBLOG_HTTP'])('GET', $u, [], null, 30);
        }
        $ch = curl_init($u);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3, CURLOPT_SSL_VERIFYPEER => true]);
        $b = curl_exec($ch);
        $s = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return [$s, $b === false ? '' : (string) $b];
    };
    [$st, $body] = $get($url);
    if ($st !== 200) {
        return 'Public URL returned HTTP ' . $st . ': ' . $url;
    }
    if (stripos($body, htmlspecialchars($title, ENT_QUOTES)) === false && stripos($body, $title) === false) {
        return 'Public page does not contain the article title.';
    }
    if ($imagePath !== '') {
        [$sti, $imgBody] = $get(aiblog_site_base() . '/' . ltrim($imagePath, '/'));
        if ($sti !== 200 || strlen($imgBody) < 4000) {
            return 'Featured image URL returned HTTP ' . $sti . ': ' . $imagePath;
        }
    }
    [$st2, $sm] = $get(aiblog_site_base() . '/sitemap.xml');
    if ($st2 === 200 && stripos($sm, 'slug=' . rawurlencode($slug)) === false) {
        return 'Article is not listed in sitemap.xml.';
    }
    return null;
}

/* ------------------------------------------------------------------ entry points */

/**
 * Cron entry: stale-job cleanup, queued/retryable jobs, then the weekly job.
 *
 * @return string[] human-readable log lines
 */
function aiblog_cron_tick(bool $force = false): array
{
    global $m;
    aiblog_ensure_schema();
    $log = [];
    aiblog_set('last_cron_run', date('c'));
    if (!aiblog_lock()) {
        return ['Another run holds the lock — exiting.'];
    }
    try {
        // jobs stuck in "running" (crashed process) -> failed so they can retry
        $m->rawQuery("UPDATE ep_ai_blog_jobs SET status='failed', error_message='Run timed out or was interrupted.', next_retry_at=NOW() WHERE status='running' AND job_key NOT LIKE 'validate-%' AND started_at < (NOW() - INTERVAL 30 MINUTE)");
        $m->rawQuery("UPDATE ep_ai_blog_jobs SET status='failed', error_message='Validation run was interrupted.', next_retry_at=NULL WHERE status='running' AND job_key LIKE 'validate-%' AND started_at < (NOW() - INTERVAL 30 MINUTE)");

        $max = max(1, (int) aiblog_setting('max_attempts'));
        $work = $m->rawQuery("SELECT id FROM ep_ai_blog_jobs WHERE job_key NOT LIKE 'validate-%' AND ((status='queued') OR (status='failed' AND attempts < ? AND next_retry_at IS NOT NULL AND next_retry_at <= NOW())) ORDER BY id LIMIT 3", [$max]);
        foreach ($work ?: [] as $w) {
            $r = aiblog_execute_job((int) $w['id']);
            $log[] = 'Job #' . $w['id'] . ' -> ' . ($r['status'] ?? '?') . (!empty($r['error_message']) ? ' (' . $r['error_message'] . ')' : '');
        }

        if ($force || aiblog_schedule_due()) {
            $key = aiblog_week_key(aiblog_now());
            if ($force) {
                $key = 'manual-' . bin2hex(random_bytes(5));
            }
            $id = aiblog_create_job($key, $force ? 'manual' : 'schedule');
            if ($id === null) {
                $log[] = 'Job ' . $key . ' already exists — skipped (idempotent).';
            } else {
                $r = aiblog_execute_job($id);
                $log[] = 'Scheduled job #' . $id . ' -> ' . ($r['status'] ?? '?') . (!empty($r['error_message']) ? ' (' . $r['error_message'] . ')' : '');
            }
        } elseif (!$work) {
            $log[] = aiblog_setting('enabled') === '1' ? 'Nothing due.' : 'Automation is disabled.';
        }
    } finally {
        aiblog_unlock();
    }
    return $log;
}

/** Admin "Generate now": create + run inline. Returns [ok, message, jobId]. */
function aiblog_run_manual(?string $category = null): array
{
    aiblog_ensure_schema();
    if (aiblog_rate_limited()) {
        return [false, 'Rate limit: at most 5 manual generations per hour.', 0];
    }
    if (!aiblog_lock()) {
        return [false, 'Another generation is already running. Try again in a few minutes.', 0];
    }
    try {
        $id = aiblog_create_job('manual-' . bin2hex(random_bytes(5)), 'manual', $category);
        if (!$id) {
            return [false, 'Could not create job.', 0];
        }
        $r = aiblog_execute_job($id);
        $ok = in_array($r['status'] ?? '', ['published', 'draft'], true);
        return [$ok, $ok ? 'Article ' . $r['status'] . ': ' . ($r['topic'] ?? '') : 'Failed: ' . ($r['error_message'] ?? 'unknown error'), $id];
    } finally {
        aiblog_unlock();
    }
}

/** Re-run a job (retry a failed one, or regenerate an existing article from the same sources). */
function aiblog_run_retry(int $jobId): array
{
    aiblog_ensure_schema();
    $job = aiblog_get_job($jobId);
    if (!$job) {
        return [false, 'Job not found.', 0];
    }
    if (str_starts_with((string) $job['job_key'], 'validate-')) {
        return [false, 'Validation jobs are never retried or regenerated automatically (to avoid duplicate API cost). Start a new validation run from the CLI.', $jobId];
    }
    if ($job['status'] === 'running') {
        return [false, 'Job is currently running.', $jobId];
    }
    if (!aiblog_lock()) {
        return [false, 'Another generation is already running.', 0];
    }
    try {
        if ($job['status'] === 'failed') {
            aiblog_job_update($jobId, ['attempts' => 0]);
            $r = aiblog_execute_job($jobId);
            $id = $jobId;
        } else {
            if (aiblog_rate_limited()) {
                return [false, 'Rate limit: at most 5 manual generations per hour.', 0];
            }
            $id = aiblog_create_job('regen-' . bin2hex(random_bytes(5)), 'regenerate', null, $job);
            if (!$id) {
                return [false, 'Could not create job.', 0];
            }
            $r = aiblog_execute_job($id);
        }
        $ok = in_array($r['status'] ?? '', ['published', 'draft'], true);
        return [$ok, $ok ? 'Done: ' . ($r['topic'] ?? '') : 'Failed: ' . ($r['error_message'] ?? ''), $id];
    } finally {
        aiblog_unlock();
    }
}


/* ------------------------------------------------------------------ validation runner */

/**
 * Real-world validation of the complete pipeline. Differences from a normal run:
 *  - the job key starts with "validate-": the article is ALWAYS saved as a draft (auto_publish is never read or changed),
 *  - no webhooks, no retries (cron ignores these jobs), no retry/regenerate from the admin,
 *  - at most one running validation and 3 per hour.
 * Everything else (providers, editorial review, art direction, image, composition, scoring) is the normal pipeline.
 *
 * @return array{ok:bool,message:string,job_id:int,job:?array}
 */
function aiblog_run_validation(?string $category = null): array
{
    global $m;
    aiblog_ensure_schema();
    $busy = $m->rawQuery("SELECT id FROM ep_ai_blog_jobs WHERE job_key LIKE 'validate-%' AND status IN ('queued','running') AND created_at > (NOW() - INTERVAL 30 MINUTE) LIMIT 1");
    if ($busy) {
        return ['ok' => false, 'message' => 'A validation job (#' . $busy[0]['id'] . ') is already queued/running.', 'job_id' => (int) $busy[0]['id'], 'job' => null];
    }
    $recent = (int) $m->rawQuery("SELECT COUNT(*) c FROM ep_ai_blog_jobs WHERE job_key LIKE 'validate-%' AND created_at > (NOW() - INTERVAL 1 HOUR)")[0]['c'];
    if ($recent >= 3) {
        return ['ok' => false, 'message' => 'Validation limit reached: at most 3 validation runs per hour.', 'job_id' => 0, 'job' => null];
    }
    if (!aiblog_lock()) {
        return ['ok' => false, 'message' => 'Another AI blog run holds the lock. Try again shortly.', 'job_id' => 0, 'job' => null];
    }
    try {
        $id = aiblog_create_job('validate-' . date('YmdHis') . '-' . bin2hex(random_bytes(3)), 'manual', $category);
        if (!$id) {
            return ['ok' => false, 'message' => 'Could not create the validation job.', 'job_id' => 0, 'job' => null];
        }
        $job = aiblog_execute_job($id);
        $ok = ($job['status'] ?? '') === 'draft';
        return ['ok' => $ok, 'message' => $ok ? 'Validation article saved as DRAFT.' : 'Validation job ended as ' . ($job['status'] ?? '?') . ': ' . ($job['error_message'] ?? ''), 'job_id' => $id, 'job' => $job];
    } finally {
        aiblog_unlock();
    }
}
