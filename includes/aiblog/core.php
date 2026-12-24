<?php
/**
 * AI Blog Automation — core: schema, settings, secret storage, logging.
 *
 * Tables (ep_ prefix like the rest of the project; no existing table is
 * altered — ep_blogs is only ever INSERTed into by the publisher):
 *   ep_ai_blog_settings       key/value config; API keys stored encrypted
 *   ep_ai_blog_jobs           one row per generation run (unique job_key = idempotency)
 *   ep_ai_blog_provider_logs  every provider/HTTP call: usage, latency, errors
 *   ep_ai_blog_topic_history  topics + source URLs already covered
 *
 * scripts/add-ai-blog.sql is the same schema for hosts where the DB user
 * cannot CREATE at runtime. Requires PHP 8.0+ (production: ea-php81).
 */

const EP_AIBLOG_SCHEMA_VERSION = '4';

/** @return string[] CREATE TABLE statements (single source of truth). */
function aiblog_schema_sql(): array
{
    return [
        "CREATE TABLE IF NOT EXISTS ep_ai_blog_settings (
          setting_key varchar(80) NOT NULL,
          setting_value mediumtext DEFAULT NULL,
          is_secret tinyint(1) NOT NULL DEFAULT 0,
          updated_at datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
          PRIMARY KEY (setting_key)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        "CREATE TABLE IF NOT EXISTS ep_ai_blog_jobs (
          id int(10) unsigned NOT NULL AUTO_INCREMENT,
          job_key varchar(80) NOT NULL COMMENT 'idempotency key, e.g. sched-2026-W52 or manual-<id>',
          trigger_type enum('schedule','manual','retry','regenerate') NOT NULL DEFAULT 'schedule',
          status enum('queued','running','published','draft','failed') NOT NULL DEFAULT 'queued',
          stage varchar(30) DEFAULT NULL COMMENT 'research|generate|image|publish|verify',
          research_status varchar(20) DEFAULT NULL,
          generation_status varchar(20) DEFAULT NULL,
          image_status varchar(20) DEFAULT NULL,
          publish_status varchar(20) DEFAULT NULL,
          category varchar(80) DEFAULT NULL,
          topic varchar(255) DEFAULT NULL,
          source_url varchar(700) DEFAULT NULL,
          sources_json mediumtext DEFAULT NULL,
          provider_used varchar(20) DEFAULT NULL,
          image_provider varchar(20) DEFAULT NULL,
          image_model varchar(80) DEFAULT NULL,
          image_path varchar(500) DEFAULT NULL,
          image_alt varchar(255) DEFAULT NULL,
          image_error text DEFAULT NULL,
          word_count int(10) unsigned DEFAULT NULL,
          blog_id int(10) unsigned DEFAULT NULL,
          public_url varchar(500) DEFAULT NULL,
          attempts tinyint(3) unsigned NOT NULL DEFAULT 0,
          next_retry_at datetime DEFAULT NULL,
          error_message text DEFAULT NULL,
          started_at datetime DEFAULT NULL,
          finished_at datetime DEFAULT NULL,
          created_at datetime NOT NULL DEFAULT current_timestamp(),
          updated_at datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
          PRIMARY KEY (id),
          UNIQUE KEY uq_ep_ai_blog_jobs_key (job_key),
          KEY idx_ep_ai_blog_jobs_status (status, next_retry_at),
          KEY idx_ep_ai_blog_jobs_blog (blog_id),
          CONSTRAINT fk_ep_ai_blog_jobs_blog FOREIGN KEY (blog_id) REFERENCES ep_blogs (id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        "CREATE TABLE IF NOT EXISTS ep_ai_blog_provider_logs (
          id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
          job_id int(10) unsigned DEFAULT NULL,
          provider varchar(20) NOT NULL,
          purpose varchar(20) NOT NULL COMMENT 'article|image|test|research',
          model varchar(80) DEFAULT NULL,
          ok tinyint(1) NOT NULL DEFAULT 0,
          http_status smallint(5) unsigned DEFAULT NULL,
          latency_ms int(10) unsigned DEFAULT NULL,
          tokens_in int(10) unsigned DEFAULT NULL,
          tokens_out int(10) unsigned DEFAULT NULL,
          attempt tinyint(3) unsigned NOT NULL DEFAULT 1,
          error_message varchar(1000) DEFAULT NULL,
          created_at datetime NOT NULL DEFAULT current_timestamp(),
          PRIMARY KEY (id),
          KEY idx_ep_ai_blog_logs_job (job_id),
          KEY idx_ep_ai_blog_logs_created (created_at),
          CONSTRAINT fk_ep_ai_blog_logs_job FOREIGN KEY (job_id) REFERENCES ep_ai_blog_jobs (id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        "CREATE TABLE IF NOT EXISTS ep_ai_blog_topic_history (
          id int(10) unsigned NOT NULL AUTO_INCREMENT,
          job_id int(10) unsigned DEFAULT NULL,
          topic varchar(255) NOT NULL,
          topic_hash char(40) NOT NULL,
          source_url varchar(700) NOT NULL,
          source_hash char(40) NOT NULL,
          category varchar(80) DEFAULT NULL,
          created_at datetime NOT NULL DEFAULT current_timestamp(),
          PRIMARY KEY (id),
          UNIQUE KEY uq_ep_ai_blog_topic_source (source_hash),
          KEY idx_ep_ai_blog_topic_hash (topic_hash),
          KEY idx_ep_ai_blog_topic_job (job_id),
          CONSTRAINT fk_ep_ai_blog_topic_job FOREIGN KEY (job_id) REFERENCES ep_ai_blog_jobs (id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    ];
}

function aiblog_ensure_schema(): void
{
    global $m;
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    $have = $m->rawQuery("SELECT setting_value FROM ep_site_settings WHERE setting_key = 'ai_blog_schema_version' LIMIT 1");
    if ($have && ($have[0]['setting_value'] ?? '') === EP_AIBLOG_SCHEMA_VERSION) {
        return;
    }
    $db = $m->mysqli();
    foreach (aiblog_schema_sql() as $sql) {
        if (!$db->query($sql)) {
            throw new RuntimeException('AI blog schema error: ' . $db->error);
        }
    }
    // v2: image tracking columns on installs created with v1 (portable: checks first, no IF NOT EXISTS)
    foreach (['image_model' => 'varchar(80) DEFAULT NULL', 'image_path' => 'varchar(500) DEFAULT NULL', 'image_alt' => 'varchar(255) DEFAULT NULL', 'image_error' => 'text DEFAULT NULL'] as $col => $def) {
        $r = $db->query("SHOW COLUMNS FROM ep_ai_blog_jobs LIKE '" . $col . "'");
        if ($r && $r->num_rows === 0 && !$db->query('ALTER TABLE ep_ai_blog_jobs ADD COLUMN ' . $col . ' ' . $def . ' AFTER image_provider')) {
            throw new RuntimeException('AI blog schema upgrade error: ' . $db->error);
        }
    }
    // v4: editorial-quality tracking columns (premium editorial upgrade)
    foreach (['editorial_status' => 'varchar(20) DEFAULT NULL', 'quality_score' => 'decimal(4,1) DEFAULT NULL', 'quality_json' => 'mediumtext DEFAULT NULL',
              'art_direction' => 'mediumtext DEFAULT NULL', 'source_status' => 'varchar(20) DEFAULT NULL', 'revisions' => 'tinyint(3) unsigned NOT NULL DEFAULT 0',
              'draft_reason' => 'varchar(600) DEFAULT NULL'] as $col => $def) {
        $r = $db->query("SHOW COLUMNS FROM ep_ai_blog_jobs LIKE '" . $col . "'");
        if ($r && $r->num_rows === 0 && !$db->query('ALTER TABLE ep_ai_blog_jobs ADD COLUMN ' . $col . ' ' . $def) && $db->errno !== 1060) {   // 1060 = a concurrent request already added it
            throw new RuntimeException('AI blog schema upgrade error: ' . $db->error);
        }
    }
    // v3: the retired OpenAI image model is replaced; only an untouched stored value is rewritten.
    $m->rawQuery("UPDATE ep_ai_blog_settings SET setting_value = 'gpt-image-2.6-flare' WHERE setting_key = 'image_model_openai' AND setting_value = 'gpt-image-1'");
    $m->rawQuery("INSERT INTO ep_site_settings (setting_key, setting_value, setting_group) VALUES ('ai_blog_schema_version', ?, 'ai_blog')
                  ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)", [EP_AIBLOG_SCHEMA_VERSION]);
}

/* ------------------------------------------------------------------ settings */

/** @return array<string,array{default:string,secret?:bool}> */
function aiblog_setting_defs(): array
{
    return [
        'enabled'            => ['default' => '0'],
        'schedule_day'       => ['default' => '1'],          // ISO weekday 1=Mon
        'schedule_time'      => ['default' => '10:00'],
        'timezone'           => ['default' => 'Asia/Karachi'],
        'frequency_weeks'    => ['default' => '1'],
        'primary_provider'   => ['default' => 'openai'],
        'fallback_provider'  => ['default' => ''],
        'image_provider'     => ['default' => 'openai'],     // openai|gemini|none
        'model_openai'       => ['default' => 'gpt-4.1'],
        'model_gemini'       => ['default' => 'gemini-2.5-flash'],
        'model_claude'       => ['default' => 'claude-sonnet-5-5'],
        'image_model_openai' => ['default' => 'gpt-image-2.6-flare'],
        'image_model_gemini' => ['default' => 'gemini-2.5-flash-image'],
        'min_words'          => ['default' => '1200'],
        'max_words'          => ['default' => '1800'],
        'categories'         => ['default' => "Artificial Intelligence\nMachine Learning\nEducation Technology\nSchool Management Software\nSaaS Technologies\nSoftware Development\nAutomation\nCybersecurity\nCloud Computing\nDigital Transformation"],
        'auto_publish'       => ['default' => '1'],
        'feed_urls'          => ['default' => "https://www.edsurge.com/articles_rss\nhttps://www.edtechmagazine.com/k12/rss.xml\nhttps://www.thejournal.com/rss-feeds/news.aspx\nhttps://www.technologyreview.com/feed/\nhttps://blog.google/technology/ai/rss/\nhttps://aws.amazon.com/blogs/aws/feed/\nhttps://blog.cloudflare.com/rss/\nhttps://www.bleepingcomputer.com/feed/\nhttps://www.infoq.com/feed/\nhttps://techcrunch.com/category/artificial-intelligence/feed/\nhttps://huggingface.co/blog/feed.xml"],
        'max_source_age_days'=> ['default' => '21'],
        'notify_email'       => ['default' => ''],
        'max_attempts'       => ['default' => '3'],
        'retry_minutes'      => ['default' => '60'],
        'timeout_seconds'    => ['default' => '120'],
        'key_openai'         => ['default' => '', 'secret' => true],
        'key_gemini'         => ['default' => '', 'secret' => true],
        'key_claude'         => ['default' => '', 'secret' => true],
        'last_cron_run'      => ['default' => ''],
        'enabled_openai'       => ['default' => '1'],
        'test_status_openai'   => ['default' => ''],   // ''|ok|fail — only ever set by a REAL API test
        'test_kind_openai'     => ['default' => ''],
        'test_msg_openai'      => ['default' => ''],
        'test_at_openai'       => ['default' => ''],
        'test_ok_at_openai'    => ['default' => ''],
        'enabled_gemini'       => ['default' => '0'],
        'test_status_gemini'   => ['default' => ''],   // ''|ok|fail — only ever set by a REAL API test
        'test_kind_gemini'     => ['default' => ''],
        'test_msg_gemini'      => ['default' => ''],
        'test_at_gemini'       => ['default' => ''],
        'test_ok_at_gemini'    => ['default' => ''],
        'enabled_claude'       => ['default' => '0'],
        'test_status_claude'   => ['default' => ''],   // ''|ok|fail — only ever set by a REAL API test
        'test_kind_claude'     => ['default' => ''],
        'test_msg_claude'      => ['default' => ''],
        'test_at_claude'       => ['default' => ''],
        'test_ok_at_claude'    => ['default' => ''],
        'review_provider'    => ['default' => ''],
        // --- premium editorial upgrade (v4) ---
        'quality_gate'       => ['default' => '1'],    // deterministic checks decide publish vs draft
        'editorial_review'   => ['default' => '1'],    // AI editor pass + revisions
        'max_revisions'      => ['default' => '2'],
        'min_quality_score'  => ['default' => '7.0'],  // text, 0-10
        'min_image_score'    => ['default' => '6.5'],  // image, 0-10
        'art_direction'      => ['default' => '1'],    // model-written art direction (else deterministic)
        'image_overlay'      => ['default' => '1'],    // brand composition (chip, logo, headline)
        'image_review'       => ['default' => '1'],    // vision relevance/design review
        'inline_visuals'     => ['default' => '1'],    // source-backed in-article chart / process figure
    ];
}

function aiblog_secret_key(): string
{
    $k = ep_env('AI_BLOG_SECRET', '');
    if ($k === '') {
        // Fallback: derived from the DB credentials, so it is never stored in
        // the same database as the ciphertext. Set AI_BLOG_SECRET in .env to
        // use an independent key.
        $k = ep_env('DB_PASS', '') . '|' . ep_env('DB_NAME', 'eduportal') . '|eduportal-ai-blog-v1';
    }
    return hash('sha256', $k, true);
}

function aiblog_encrypt(string $plain): string
{
    if ($plain === '') {
        return '';
    }
    $iv = random_bytes(12);
    $tag = '';
    $ct = openssl_encrypt($plain, 'aes-256-gcm', aiblog_secret_key(), OPENSSL_RAW_DATA, $iv, $tag);
    if ($ct === false) {
        throw new RuntimeException('Encryption failed');
    }
    return 'v1:' . base64_encode($iv . $tag . $ct);
}

function aiblog_decrypt(string $stored): string
{
    if ($stored === '' || !str_starts_with($stored, 'v1:')) {
        return '';
    }
    $raw = base64_decode(substr($stored, 3), true);
    if ($raw === false || strlen($raw) < 29) {
        return '';
    }
    $pt = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', aiblog_secret_key(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
    return $pt === false ? '' : $pt;
}

/** All settings (secrets decrypted). Cached per request unless $fresh. */
function aiblog_settings(bool $fresh = false): array
{
    global $m;
    static $cache = null;
    if ($cache !== null && !$fresh) {
        return $cache;
    }
    $out = [];
    foreach (aiblog_setting_defs() as $k => $d) {
        $out[$k] = $d['default'];
    }
    foreach ($m->rawQuery('SELECT setting_key, setting_value, is_secret FROM ep_ai_blog_settings') ?: [] as $r) {
        if (!array_key_exists($r['setting_key'], $out)) {
            continue;
        }
        $out[$r['setting_key']] = (int) $r['is_secret'] === 1 ? aiblog_decrypt((string) $r['setting_value']) : (string) $r['setting_value'];
    }
    // .env wins for keys so they can live outside the database entirely.
    foreach (['openai' => 'OPENAI_API_KEY', 'gemini' => 'GEMINI_API_KEY', 'claude' => 'ANTHROPIC_API_KEY'] as $p => $env) {
        $e = ep_env($env, '');
        if ($e !== '') {
            $out['key_' . $p] = $e;
        }
    }
    return $cache = $out;
}

function aiblog_setting(string $key): string
{
    return aiblog_settings()[$key] ?? '';
}

function aiblog_set(string $key, string $value): void
{
    global $m;
    $defs = aiblog_setting_defs();
    if (!isset($defs[$key])) {
        return;
    }
    $secret = !empty($defs[$key]['secret']);
    $stored = $secret ? aiblog_encrypt($value) : $value;
    $m->rawQuery('INSERT INTO ep_ai_blog_settings (setting_key, setting_value, is_secret) VALUES (?, ?, ?)
                  ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), is_secret = VALUES(is_secret)', [$key, $stored, $secret ? 1 : 0]);
    aiblog_settings(true);
}

function aiblog_mask(string $secret): string
{
    $n = strlen($secret);
    return $n === 0 ? '' : ($n <= 8 ? str_repeat('•', $n) : substr($secret, 0, 3) . str_repeat('•', 8) . substr($secret, -4));
}

function aiblog_now(): DateTimeImmutable
{
    $tz = aiblog_setting('timezone') ?: 'Asia/Karachi';
    try {
        return new DateTimeImmutable('now', new DateTimeZone($tz));
    } catch (Throwable $e) {
        return new DateTimeImmutable('now', new DateTimeZone('Asia/Karachi'));
    }
}

/* ------------------------------------------------------------------ logging */

function aiblog_log_call(?int $jobId, string $provider, string $purpose, ?string $model, bool $ok, ?int $status, int $ms, ?int $tin, ?int $tout, int $attempt, ?string $error): void
{
    global $m;
    try {
        $m->rawQuery('INSERT INTO ep_ai_blog_provider_logs (job_id, provider, purpose, model, ok, http_status, latency_ms, tokens_in, tokens_out, attempt, error_message)
                      VALUES (?,?,?,?,?,?,?,?,?,?,?)',
            [$jobId, $provider, $purpose, $model, $ok ? 1 : 0, $status, $ms, $tin, $tout, $attempt, $error !== null ? mb_substr($error, 0, 1000) : null]);
    } catch (Throwable $e) {
        error_log('[AI Blog] log write failed: ' . $e->getMessage());
    }
}

function aiblog_job_update(int $jobId, array $fields): void
{
    global $m;
    if (!$fields) {
        return;
    }
    $m->where('id', $jobId);
    $m->update('ep_ai_blog_jobs', $fields);
}

function aiblog_notify_failure(string $subject, string $body): void
{
    $to = trim(aiblog_setting('notify_email'));
    error_log('[AI Blog] ' . $subject . ': ' . $body);
    if ($to !== '' && filter_var($to, FILTER_VALIDATE_EMAIL)) {
        @mail($to, '[EduPortal AI Blog] ' . $subject, $body, "From: no-reply@eduportal.pk\r\nContent-Type: text/plain; charset=UTF-8");
    }
}
