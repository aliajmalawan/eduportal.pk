<?php
/**
 * EduPortal REST API — database schema.
 *
 * Follows the project's existing cms_ensure_*_tables() pattern: idempotent,
 * safe to call on every request because it is gated by a version flag in
 * ep_site_settings (so steady state costs one cached settings lookup).
 *
 * Tables created:
 *   ep_api_keys             one row per integration credential
 *   ep_api_key_permissions  per-key, per-module Read/Create/Update/Delete
 *   ep_api_logs             request log + failed-authentication log
 *   ep_lead_history         audit trail for leads (API + admin panel)
 *   ep_webhooks             outgoing webhook endpoints (v2)
 *   ep_webhook_events       outbox: one row per event (v2)
 *   ep_webhook_deliveries   one row per event x endpoint, with retry state (v2)
 *
 * Columns added to the existing ep_demo_leads table (no duplicate lead
 * table is created):
 *   assigned_to, assigned_at, archived_at
 *
 * scripts/add-api-platform.sql is the same schema for hosts where the
 * database user cannot CREATE/ALTER at runtime.
 *
 * Requires PHP 8.0+ (as does the rest of the site; production runs ea-php81).
 */

const EP_API_SCHEMA_VERSION = '3';

/**
 * The modules the API exposes, and which of the four CRUD actions each one
 * genuinely supports. The admin dashboard renders its permission matrix from
 * this list and the dispatcher enforces from it, so the two cannot drift.
 *
 * @return array<string, array{label:string, description:string, actions:array<int,string>}>
 */
function api_modules(): array
{
    return [
        'leads' => [
            'label' => 'Leads',
            'description' => 'Demo requests and the sales pipeline (delete = archive)',
            'actions' => ['read', 'create', 'update', 'delete'],
        ],
        'blogs' => [
            'label' => 'Blogs',
            'description' => 'Articles, categories, publish / unpublish (delete = archive)',
            'actions' => ['read', 'create', 'update', 'delete'],
        ],
        'jobs' => [
            'label' => 'Jobs',
            'description' => 'Career openings (delete = close)',
            'actions' => ['read', 'create', 'update', 'delete'],
        ],
        'applications' => [
            'label' => 'Job Applications',
            'description' => 'Applicants, status updates, CV / document metadata',
            'actions' => ['read', 'create', 'update'],
        ],
        'applicant_documents' => [
            'label' => 'Applicant Documents',
            'description' => 'SENSITIVE: download applicants\' CVs, photos and uploaded files. Grant only when truly needed.',
            'actions' => ['read'],
        ],
        'users' => [
            'label' => 'Users',
            'description' => 'Admin users, read-only; never exposes passwords or sessions',
            'actions' => ['read'],
        ],
        'media' => [
            'label' => 'Media',
            'description' => 'Media library metadata, read-only (public URLs only)',
            'actions' => ['read'],
        ],
        'reports' => [
            'label' => 'Reports & Analytics',
            'description' => 'Lead, application, job, blog and institute statistics',
            'actions' => ['read'],
        ],
        // Recruitment-specific scopes (Ayesha AI Recruiter). They never expose applicant contact
        // details, salary, notes, documents, leads, blogs or institute data.
        'recruitment_applicants' => [
            'label' => 'Recruitment Applicants (restricted)',
            'description' => 'Screening view of applicants (no email, phone, salary, notes or documents); update = change status and append notes',
            'actions' => ['read', 'update'],
        ],
        'recruitment_reports' => [
            'label' => 'Recruitment Reports',
            'description' => 'Application and job statistics only; no leads, blogs or institutes',
            'actions' => ['read'],
        ],
        'job_publishing' => [
            'label' => 'Job Publishing',
            'description' => 'Publish, unpublish, close or delete jobs, or change a job\'s status. Executor keys only, never an AI/read key. REQUIRES an IP allowlist on the key.',
            'actions' => ['update'],
        ],
    ];
}

function api_ensure_schema(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    global $m;
    if (ep_setting('api_schema_version') === EP_API_SCHEMA_VERSION) {
        return;
    }

    $db = $m->mysqli();

    $db->query("CREATE TABLE IF NOT EXISTS ep_api_keys (
      id INT UNSIGNED NOT NULL AUTO_INCREMENT,
      key_uid VARCHAR(32) NOT NULL COMMENT 'public unique id, e.g. key_ab12...',
      key_prefix VARCHAR(20) NOT NULL COMMENT 'non-secret lookup prefix, e.g. ep_live_1a2b3c4d',
      secret_hash CHAR(64) NOT NULL COMMENT 'SHA-256 of the secret; the secret itself is never stored',
      prev_secret_hash CHAR(64) NULL DEFAULT NULL COMMENT 'old secret kept valid during a rotation grace period',
      prev_secret_expires_at DATETIME NULL DEFAULT NULL,
      name VARCHAR(120) NOT NULL,
      app_name VARCHAR(120) NOT NULL DEFAULT '',
      description VARCHAR(500) NOT NULL DEFAULT '',
      status ENUM('active','revoked') NOT NULL DEFAULT 'active',
      expires_at DATETIME NULL DEFAULT NULL,
      ip_allowlist TEXT NULL,
      rate_limit_per_min INT UNSIGNED NOT NULL DEFAULT 120,
      last_used_at DATETIME NULL DEFAULT NULL,
      last_used_ip VARCHAR(45) NULL DEFAULT NULL,
      rotated_at DATETIME NULL DEFAULT NULL,
      created_by INT UNSIGNED NULL DEFAULT NULL,
      created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
      revoked_at DATETIME NULL DEFAULT NULL,
      revoked_by INT UNSIGNED NULL DEFAULT NULL,
      PRIMARY KEY (id),
      UNIQUE KEY uq_api_key_uid (key_uid),
      UNIQUE KEY uq_api_key_prefix (key_prefix)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $db->query("CREATE TABLE IF NOT EXISTS ep_api_key_permissions (
      id INT UNSIGNED NOT NULL AUTO_INCREMENT,
      api_key_id INT UNSIGNED NOT NULL,
      module VARCHAR(40) NOT NULL,
      can_read TINYINT(1) NOT NULL DEFAULT 0,
      can_create TINYINT(1) NOT NULL DEFAULT 0,
      can_update TINYINT(1) NOT NULL DEFAULT 0,
      can_delete TINYINT(1) NOT NULL DEFAULT 0,
      PRIMARY KEY (id),
      UNIQUE KEY uq_api_key_module (api_key_id, module),
      CONSTRAINT fk_ep_api_key_permissions_key FOREIGN KEY (api_key_id) REFERENCES ep_api_keys(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    // Idempotency-Key store: a retried POST replays the first response
    // instead of creating a duplicate record. Rows expire after 24 hours.
    $db->query("CREATE TABLE IF NOT EXISTS ep_api_idempotency (
      id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
      api_key_id INT UNSIGNED NOT NULL,
      idem_key VARCHAR(64) NOT NULL,
      request_hash CHAR(64) NOT NULL,
      status_code SMALLINT UNSIGNED NOT NULL DEFAULT 0,
      response_body MEDIUMTEXT NULL,
      created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      PRIMARY KEY (id),
      UNIQUE KEY uq_idem (api_key_id, idem_key),
      KEY idx_idem_created (created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    // Admin-side audit trail for key / webhook management.
    $db->query("CREATE TABLE IF NOT EXISTS ep_api_audit (
      id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
      admin_id INT UNSIGNED NULL DEFAULT NULL,
      admin_email VARCHAR(190) NOT NULL DEFAULT '',
      action VARCHAR(40) NOT NULL,
      target_type VARCHAR(20) NOT NULL DEFAULT '',
      target_id INT UNSIGNED NULL DEFAULT NULL,
      detail VARCHAR(255) NOT NULL DEFAULT '',
      ip VARCHAR(45) NOT NULL DEFAULT '',
      created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      PRIMARY KEY (id),
      KEY idx_audit_created (created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $db->query("CREATE TABLE IF NOT EXISTS ep_api_logs (
      id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
      api_key_id INT UNSIGNED NULL DEFAULT NULL,
      key_prefix VARCHAR(20) NULL DEFAULT NULL,
      request_id VARCHAR(24) NOT NULL DEFAULT '',
      method VARCHAR(10) NOT NULL DEFAULT '',
      path VARCHAR(255) NOT NULL DEFAULT '',
      status_code SMALLINT UNSIGNED NOT NULL DEFAULT 0,
      outcome VARCHAR(20) NOT NULL DEFAULT 'ok' COMMENT 'ok, client_error, server_error, auth_failed, forbidden, rate_limited',
      error_code VARCHAR(40) NULL DEFAULT NULL,
      ip VARCHAR(45) NOT NULL DEFAULT '',
      user_agent VARCHAR(255) NOT NULL DEFAULT '',
      duration_ms INT UNSIGNED NOT NULL DEFAULT 0,
      created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      PRIMARY KEY (id),
      KEY idx_api_logs_key_time (api_key_id, created_at),
      KEY idx_api_logs_ip_outcome (ip, outcome, created_at),
      KEY idx_api_logs_outcome_time (outcome, created_at),
      KEY idx_api_logs_time (created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $db->query("CREATE TABLE IF NOT EXISTS ep_lead_history (
      id INT UNSIGNED NOT NULL AUTO_INCREMENT,
      lead_id INT UNSIGNED NOT NULL,
      event VARCHAR(30) NOT NULL,
      field_name VARCHAR(40) NULL DEFAULT NULL,
      old_value VARCHAR(255) NULL DEFAULT NULL,
      new_value VARCHAR(255) NULL DEFAULT NULL,
      actor_type VARCHAR(10) NOT NULL DEFAULT 'api',
      actor_label VARCHAR(120) NOT NULL DEFAULT '',
      created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      PRIMARY KEY (id),
      KEY idx_lead_history_lead (lead_id, id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $db->query("CREATE TABLE IF NOT EXISTS ep_webhooks (
      id INT UNSIGNED NOT NULL AUTO_INCREMENT,
      name VARCHAR(120) NOT NULL,
      url VARCHAR(500) NOT NULL,
      secret VARCHAR(80) NOT NULL COMMENT 'HMAC-SHA256 signing key (needed to sign, so stored; shown once)',
      events TEXT NOT NULL COMMENT 'JSON array of subscribed event types',
      is_active TINYINT(1) NOT NULL DEFAULT 1,
      max_attempts TINYINT UNSIGNED NOT NULL DEFAULT 6,
      timeout_seconds TINYINT UNSIGNED NOT NULL DEFAULT 10,
      backoff_seconds INT UNSIGNED NOT NULL DEFAULT 30 COMMENT 'delay before retry 1; doubles each retry',
      last_delivery_at DATETIME NULL DEFAULT NULL,
      last_response_code SMALLINT UNSIGNED NULL DEFAULT NULL,
      last_status VARCHAR(10) NULL DEFAULT NULL,
      consecutive_failures INT UNSIGNED NOT NULL DEFAULT 0,
      created_by INT UNSIGNED NULL DEFAULT NULL,
      created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
      PRIMARY KEY (id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $db->query("CREATE TABLE IF NOT EXISTS ep_webhook_events (
      id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
      event_id VARCHAR(40) NOT NULL,
      event_type VARCHAR(40) NOT NULL,
      resource_id INT UNSIGNED NOT NULL DEFAULT 0,
      payload MEDIUMTEXT NOT NULL,
      created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      PRIMARY KEY (id),
      UNIQUE KEY uq_webhook_event_id (event_id),
      KEY idx_webhook_events_created (created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $db->query("CREATE TABLE IF NOT EXISTS ep_webhook_deliveries (
      id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
      webhook_id INT UNSIGNED NOT NULL,
      event_pk BIGINT UNSIGNED NOT NULL,
      event_id VARCHAR(40) NOT NULL,
      event_type VARCHAR(40) NOT NULL,
      status ENUM('pending','sending','retrying','success','failed') NOT NULL DEFAULT 'pending',
      attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
      next_attempt_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      locked_until DATETIME NULL DEFAULT NULL,
      last_attempt_at DATETIME NULL DEFAULT NULL,
      delivered_at DATETIME NULL DEFAULT NULL,
      response_code SMALLINT UNSIGNED NULL DEFAULT NULL,
      response_snippet VARCHAR(600) NULL DEFAULT NULL,
      error VARCHAR(300) NULL DEFAULT NULL,
      duration_ms INT UNSIGNED NULL DEFAULT NULL,
      created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      PRIMARY KEY (id),
      UNIQUE KEY uq_delivery_once (webhook_id, event_pk),
      KEY idx_delivery_due (status, next_attempt_at),
      KEY idx_delivery_webhook (webhook_id, id),
      CONSTRAINT fk_wh_delivery_webhook FOREIGN KEY (webhook_id) REFERENCES ep_webhooks(id) ON DELETE CASCADE,
      CONSTRAINT fk_wh_delivery_event FOREIGN KEY (event_pk) REFERENCES ep_webhook_events(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    // Extend the existing leads table rather than creating a parallel one.
    $have = [];
    $res = $db->query('SHOW COLUMNS FROM ep_demo_leads');
    if ($res) {
        while ($row = $res->fetch_assoc()) {
            $have[$row['Field']] = true;
        }
    }
    if ($have) {
        if (empty($have['assigned_to'])) {
            $db->query('ALTER TABLE ep_demo_leads ADD COLUMN assigned_to INT UNSIGNED NULL DEFAULT NULL');
        }
        if (empty($have['assigned_at'])) {
            $db->query('ALTER TABLE ep_demo_leads ADD COLUMN assigned_at DATETIME NULL DEFAULT NULL');
        }
        if (empty($have['archived_at'])) {
            $db->query('ALTER TABLE ep_demo_leads ADD COLUMN archived_at DATETIME NULL DEFAULT NULL');
        }
    }

    $m->rawQuery(
        "INSERT INTO ep_site_settings (setting_key, setting_value, setting_group) VALUES ('api_schema_version', ?, 'api')
         ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)",
        [EP_API_SCHEMA_VERSION]
    );
}

/** Records an admin action on API keys / webhooks. Never stores secrets. Never throws. */
function api_audit(string $action, string $type, ?int $targetId, string $detail = ''): void
{
    global $m;
    try {
        $u = function_exists('cms_user') ? cms_user() : [];
        $m->insert('ep_api_audit', [
            'admin_id' => (int) ($u['id'] ?? 0) ?: null,
            'admin_email' => mb_substr((string) ($u['email'] ?? ''), 0, 190),
            'action' => $action,
            'target_type' => $type,
            'target_id' => $targetId,
            'detail' => mb_substr($detail, 0, 255),
            'ip' => mb_substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45),
            'created_at' => api_now(),
        ]);
    } catch (\Throwable $e) {
        error_log('api_audit failed: ' . $e->getMessage());
    }
}

/**
 * Appends one row to a lead's audit trail. Never throws: history is a
 * convenience, and a failed history write must not fail the real change.
 */
function api_lead_history_log(int $leadId, string $event, ?string $field, $old, $new, string $actorType, string $actorLabel): void
{
    global $m;
    try {
        $m->insert('ep_lead_history', [
            'lead_id' => $leadId,
            'event' => mb_substr($event, 0, 30),
            'field_name' => $field,
            'old_value' => $old === null ? null : mb_substr((string) $old, 0, 255),
            'new_value' => $new === null ? null : mb_substr((string) $new, 0, 255),
            'actor_type' => $actorType,
            'actor_label' => mb_substr($actorLabel, 0, 120),
        ]);
    } catch (Throwable $e) {
        error_log('[EduPortal API] lead history write failed: ' . $e->getMessage());
    }
}
