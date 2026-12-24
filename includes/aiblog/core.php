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

/*
 * ---------------------------------------------------------------- encryption
 * compatibility + one-time migration (Option A)
 *
 * Before a stable AI_BLOG_SECRET exists, the key is derived from DB_PASS and
 * DB_NAME as read from the ENVIRONMENT. A production install without a .env
 * file therefore encrypted with the constant material below ('' password and
 * the default database name). Moving DB_PASS / DB_NAME into .env changes the
 * derived key and the stored ciphertext would silently decrypt to ''.
 *
 * Decryption therefore tries, in order: the current key, the key derived from
 * DB_PASS|DB_NAME, and the legacy constant key. Encryption ALWAYS uses the
 * current key. aiblog_encryption_migrate() re-encrypts legacy values under a
 * stable AI_BLOG_SECRET (dry-run by default, backed up, idempotent).
 * Nothing here ever returns, logs or prints a plaintext secret.
 */
if (!defined('AIBLOG_ENC_LEGACY_MATERIAL')) {
    // '' (DB_PASS) | 'eduportal' (default DB_NAME) | version tag: what a server
    // with no .env produced before the migration.
    define('AIBLOG_ENC_LEGACY_MATERIAL', '|eduportal|eduportal-ai-blog-v1');
}
if (!defined('AIBLOG_ENC_MIN_SECRET_LEN')) {
    define('AIBLOG_ENC_MIN_SECRET_LEN', 32);
}

/** Candidate keys in trial order, de-duplicated: name => 32-byte binary key. */
function aiblog_key_candidates(): array
{
    $c = ['current' => aiblog_secret_key()];
    $extra = [
        'derived' => hash('sha256', ep_env('DB_PASS', '') . '|' . ep_env('DB_NAME', 'eduportal') . '|eduportal-ai-blog-v1', true),
        'legacy'  => hash('sha256', AIBLOG_ENC_LEGACY_MATERIAL, true),
    ];
    foreach ($extra as $name => $key) {
        if (!in_array($key, $c, true)) {
            $c[$name] = $key;
        }
    }
    return $c;
}

/** Decrypt with exactly one key. null = not decryptable with that key / malformed. */
function aiblog_decrypt_with(string $stored, string $key): ?string
{
    if ($stored === '' || !str_starts_with($stored, 'v1:')) {
        return null;
    }
    $raw = base64_decode(substr($stored, 3), true);
    if ($raw === false || strlen($raw) < 29) {
        return null;
    }
    $pt = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
    return $pt === false ? null : $pt;
}

/**
 * Decrypt and report which key worked.
 * 'via': current | derived | legacy | empty | invalid (not a v1 value) | none (no key fits).
 */
function aiblog_decrypt_ex(string $stored): array
{
    if ($stored === '') {
        return ['plain' => '', 'via' => 'empty'];
    }
    if (!str_starts_with($stored, 'v1:')) {
        return ['plain' => '', 'via' => 'invalid'];
    }
    foreach (aiblog_key_candidates() as $name => $key) {
        $pt = aiblog_decrypt_with($stored, $key);
        if ($pt !== null) {
            return ['plain' => $pt, 'via' => $name];
        }
    }
    return ['plain' => '', 'via' => 'none'];
}

function aiblog_decrypt(string $stored): string
{
    return aiblog_decrypt_ex($stored)['plain'];
}

/** Is a stable AI_BLOG_SECRET configured? 'ok' | 'missing' | 'weak'. Never returns the secret. */
function aiblog_enc_secret_state(): string
{
    $s = ep_env('AI_BLOG_SECRET', '');
    if ($s === '') {
        return 'missing';
    }
    return strlen($s) < AIBLOG_ENC_MIN_SECRET_LEN ? 'weak' : 'ok';
}

function aiblog_enc_table(string $table): string
{
    if (!preg_match('/^[a-z0-9_]{1,64}$/i', $table)) {
        throw new InvalidArgumentException('Invalid table name');
    }
    return $table;
}

/** Rows holding secrets: setting_key => stored ciphertext (read only). */
function aiblog_enc_rows(string $table): array
{
    global $m;
    $t = aiblog_enc_table($table);
    $out = [];
    foreach ($m->rawQuery("SELECT setting_key, setting_value FROM `$t` WHERE is_secret = 1 ORDER BY setting_key") ?: [] as $r) {
        $out[(string) $r['setting_key']] = (string) $r['setting_value'];
    }
    return $out;
}

/**
 * Read-only status of every secret row. Never writes. Values are not returned.
 * state: current (already under the stable key) | legacy | derived | undecryptable | invalid | empty
 */
function aiblog_encryption_status(string $table = 'ep_ai_blog_settings'): array
{
    $rows = [];
    foreach (aiblog_enc_rows($table) as $k => $v) {
        $d = aiblog_decrypt_ex($v);
        $state = ['current' => 'current', 'legacy' => 'legacy', 'derived' => 'derived', 'empty' => 'empty', 'invalid' => 'invalid'][$d['via']] ?? 'undecryptable';
        $rows[$k] = $state;
    }
    $secret = aiblog_enc_secret_state();
    $pending = count(array_filter($rows, static fn($s) => $s === 'legacy' || $s === 'derived'));
    return ['secret' => $secret, 'rows' => $rows, 'pending' => $pending, 'done' => $pending === 0 && $secret === 'ok'];
}

/**
 * One-time migration of legacy/derived ciphertext to the stable AI_BLOG_SECRET.
 *
 * Safety rules (each is tested):
 *  - dry-run unless $apply === true;
 *  - refuses without a strong AI_BLOG_SECRET (nothing is written);
 *  - a row that already decrypts with the current key is left alone (idempotent);
 *  - a row that cannot be decrypted is never touched;
 *  - the original ciphertext is copied to "<table>_enc_backup" first (INSERT IGNORE:
 *    an existing backup row is never replaced);
 *  - the new value is round-trip verified before it is written;
 *  - the write is compare-and-swap on the original ciphertext, so a concurrent
 *    change is not overwritten.
 *
 * Returns ['ok'=>bool,'apply'=>bool,'secret'=>string,'rows'=>[key=>status],'error'=>string].
 * status: already_current | would_migrate | migrated | undecryptable | invalid | empty |
 *         blocked_no_secret | blocked_weak_secret | backup_failed | verify_failed | conflict | error
 */
function aiblog_encryption_migrate(bool $apply = false, string $table = 'ep_ai_blog_settings'): array
{
    global $m;
    $res = ['ok' => true, 'apply' => $apply, 'secret' => aiblog_enc_secret_state(), 'rows' => [], 'error' => ''];
    try {
        $t = aiblog_enc_table($table);
        $rows = aiblog_enc_rows($t);
        if ($res['secret'] !== 'ok') {
            foreach ($rows as $k => $v) {
                $res['rows'][$k] = $res['secret'] === 'missing' ? 'blocked_no_secret' : 'blocked_weak_secret';
            }
            $res['ok'] = false;
            $res['error'] = $res['secret'] === 'missing' ? 'AI_BLOG_SECRET is not set' : 'AI_BLOG_SECRET is shorter than ' . AIBLOG_ENC_MIN_SECRET_LEN . ' characters';
            return $res;
        }
        $backup = $t . '_enc_backup';
        $backupReady = false;
        $mysqli = $m->mysqli();
        foreach ($rows as $k => $stored) {
            $d = aiblog_decrypt_ex($stored);
            if ($d['via'] === 'empty' || $d['via'] === 'invalid') {
                $res['rows'][$k] = $d['via'];
                continue;
            }
            if ($d['via'] === 'none') {
                $res['rows'][$k] = 'undecryptable';
                $res['ok'] = false;
                continue;
            }
            if ($d['via'] === 'current') {
                $res['rows'][$k] = 'already_current';
                continue;
            }
            if (!$apply) {
                $res['rows'][$k] = 'would_migrate';
                continue;
            }
            // 1. backup the original ciphertext (never replaced once present)
            if (!$backupReady) {
                $mysqli->query("CREATE TABLE IF NOT EXISTS `$backup` (
                    setting_key varchar(80) NOT NULL,
                    original_value mediumtext NOT NULL,
                    original_via varchar(16) NOT NULL,
                    backed_up_at datetime NOT NULL DEFAULT current_timestamp(),
                    PRIMARY KEY (setting_key)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
                $backupReady = true;
            }
            $st = $mysqli->prepare("INSERT IGNORE INTO `$backup` (setting_key, original_value, original_via) VALUES (?, ?, ?)");
            $st->bind_param('sss', $k, $stored, $d['via']);
            $st->execute();
            $st->close();
            $chk = $mysqli->prepare("SELECT COUNT(*) FROM `$backup` WHERE setting_key = ?");
            $chk->bind_param('s', $k);
            $chk->execute();
            $chk->bind_result($n);
            $chk->fetch();
            $chk->close();
            if ((int) $n !== 1) {
                $res['rows'][$k] = 'backup_failed';
                $res['ok'] = false;
                continue;
            }
            // 2. re-encrypt under the current (stable) key and verify the round trip
            $new = aiblog_encrypt($d['plain']);
            if ($new === '' || aiblog_decrypt_with($new, aiblog_secret_key()) !== $d['plain']) {
                $res['rows'][$k] = 'verify_failed';
                $res['ok'] = false;
                continue;
            }
            // 3. compare-and-swap on the original ciphertext
            $up = $mysqli->prepare("UPDATE `$t` SET setting_value = ? WHERE setting_key = ? AND setting_value = ? AND is_secret = 1");
            $up->bind_param('sss', $new, $k, $stored);
            $up->execute();
            $affected = $up->affected_rows;
            $up->close();
            $res['rows'][$k] = $affected === 1 ? 'migrated' : 'conflict';
            if ($affected !== 1) {
                $res['ok'] = false;
            }
        }
    } catch (Throwable $e) {
        // class name only: messages from the driver could contain query text
        $res['ok'] = false;
        $res['error'] = 'Migration aborted (' . get_class($e) . ')';
    }
    return $res;
}

/**
 * Restore the original ciphertext saved by aiblog_encryption_migrate().
 * Dry-run unless $apply. A row is restored only when its current value differs
 * from the backup; the restore is compare-and-swap on the current value.
 * status: would_restore | restored | already_original | no_backup | conflict | error
 */
function aiblog_encryption_rollback(bool $apply = false, string $table = 'ep_ai_blog_settings'): array
{
    global $m;
    $res = ['ok' => true, 'apply' => $apply, 'rows' => [], 'error' => ''];
    try {
        $t = aiblog_enc_table($table);
        $backup = $t . '_enc_backup';
        $mysqli = $m->mysqli();
        $exists = $mysqli->query("SHOW TABLES LIKE '" . $mysqli->real_escape_string($backup) . "'");
        if (!$exists || $exists->num_rows === 0) {
            $res['ok'] = false;
            $res['error'] = 'No backup table found';
            return $res;
        }
        foreach ($m->rawQuery("SELECT setting_key, original_value FROM `$backup` ORDER BY setting_key") ?: [] as $b) {
            $k = (string) $b['setting_key'];
            $orig = (string) $b['original_value'];
            $cur = $m->rawQuery("SELECT setting_value FROM `$t` WHERE setting_key = ? AND is_secret = 1", [$k]);
            if (!$cur) {
                $res['rows'][$k] = 'no_backup';
                $res['ok'] = false;
                continue;
            }
            $curVal = (string) $cur[0]['setting_value'];
            if ($curVal === $orig) {
                $res['rows'][$k] = 'already_original';
                continue;
            }
            if (!$apply) {
                $res['rows'][$k] = 'would_restore';
                continue;
            }
            $up = $mysqli->prepare("UPDATE `$t` SET setting_value = ? WHERE setting_key = ? AND setting_value = ? AND is_secret = 1");
            $up->bind_param('sss', $orig, $k, $curVal);
            $up->execute();
            $affected = $up->affected_rows;
            $up->close();
            $res['rows'][$k] = $affected === 1 ? 'restored' : 'conflict';
            if ($affected !== 1) {
                $res['ok'] = false;
            }
        }
    } catch (Throwable $e) {
        $res['ok'] = false;
        $res['error'] = 'Rollback aborted (' . get_class($e) . ')';
    }
    return $res;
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
