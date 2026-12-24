-- EduPortal REST API platform (v1) — schema.
--
-- You normally do NOT need to run this: the tables are created automatically
-- the first time the API or the admin panel loads (includes/api/schema.php).
-- Run it by hand only if the database user cannot CREATE / ALTER at runtime.
-- Safe to re-run: every statement is idempotent. Existing data is never
-- modified or deleted; the only changes to existing tables are three new
-- nullable columns on ep_demo_leads and one row in ep_site_settings.

CREATE TABLE IF NOT EXISTS ep_api_keys (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  key_uid VARCHAR(32) NOT NULL,
  key_prefix VARCHAR(20) NOT NULL,
  secret_hash CHAR(64) NOT NULL,
  prev_secret_hash CHAR(64) NULL DEFAULT NULL,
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ep_api_key_permissions (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ep_api_idempotency (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ep_api_audit (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ep_api_logs (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  api_key_id INT UNSIGNED NULL DEFAULT NULL,
  key_prefix VARCHAR(20) NULL DEFAULT NULL,
  request_id VARCHAR(24) NOT NULL DEFAULT '',
  method VARCHAR(10) NOT NULL DEFAULT '',
  path VARCHAR(255) NOT NULL DEFAULT '',
  status_code SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  outcome VARCHAR(20) NOT NULL DEFAULT 'ok',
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ep_lead_history (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- v2: outgoing webhooks -----------------------------------------------------
CREATE TABLE IF NOT EXISTS ep_webhooks (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  name VARCHAR(120) NOT NULL,
  url VARCHAR(500) NOT NULL,
  secret VARCHAR(80) NOT NULL,
  events TEXT NOT NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  max_attempts TINYINT UNSIGNED NOT NULL DEFAULT 6,
  timeout_seconds TINYINT UNSIGNED NOT NULL DEFAULT 10,
  backoff_seconds INT UNSIGNED NOT NULL DEFAULT 30,
  last_delivery_at DATETIME NULL DEFAULT NULL,
  last_response_code SMALLINT UNSIGNED NULL DEFAULT NULL,
  last_status VARCHAR(10) NULL DEFAULT NULL,
  consecutive_failures INT UNSIGNED NOT NULL DEFAULT 0,
  created_by INT UNSIGNED NULL DEFAULT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ep_webhook_events (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  event_id VARCHAR(40) NOT NULL,
  event_type VARCHAR(40) NOT NULL,
  resource_id INT UNSIGNED NOT NULL DEFAULT 0,
  payload MEDIUMTEXT NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_webhook_event_id (event_id),
  KEY idx_webhook_events_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ep_webhook_deliveries (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Extend the existing leads table (no parallel lead table is created).
-- Each ADD COLUMN is guarded by an information_schema check, so the script is
-- safe to re-run and works on both MySQL and MariaDB.
SET @ep_sql = (SELECT IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ep_demo_leads' AND COLUMN_NAME = 'assigned_to') = 0,
  'ALTER TABLE ep_demo_leads ADD COLUMN assigned_to INT UNSIGNED NULL DEFAULT NULL',
  'SELECT 1'));
PREPARE ep_stmt FROM @ep_sql; EXECUTE ep_stmt; DEALLOCATE PREPARE ep_stmt;
SET @ep_sql = (SELECT IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ep_demo_leads' AND COLUMN_NAME = 'assigned_at') = 0,
  'ALTER TABLE ep_demo_leads ADD COLUMN assigned_at DATETIME NULL DEFAULT NULL',
  'SELECT 1'));
PREPARE ep_stmt FROM @ep_sql; EXECUTE ep_stmt; DEALLOCATE PREPARE ep_stmt;
SET @ep_sql = (SELECT IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ep_demo_leads' AND COLUMN_NAME = 'archived_at') = 0,
  'ALTER TABLE ep_demo_leads ADD COLUMN archived_at DATETIME NULL DEFAULT NULL',
  'SELECT 1'));
PREPARE ep_stmt FROM @ep_sql; EXECUTE ep_stmt; DEALLOCATE PREPARE ep_stmt;

-- Mark the schema as installed so the runtime check is skipped.
INSERT INTO ep_site_settings (setting_key, setting_value, setting_group) VALUES ('api_schema_version', '3', 'api')
  ON DUPLICATE KEY UPDATE setting_value = '3';
