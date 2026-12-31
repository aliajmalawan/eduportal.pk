-- EduPortal API: recruitment hardening (Ayesha AI Recruiter)  -- additive, safe to re-run.
--
-- BEFORE YOU RUN IT: select the EduPortal database first (phpMyAdmin: click the database name in the
-- left tree, then the SQL tab; mysql CLI: `mysql -u <user> -p <database> < add-recruitment-scopes.sql`).
-- The script works on whichever database is currently selected (DATABASE()); with none selected
-- it changes nothing. Never run it against a database that is not EduPortal's.
--
-- 1. ep_webhooks.payload_profile  (OPTIONAL)
--      full                  (default) the payload every webhook has always received
--      recruitment_minimal   job / job_application events only, with no applicant contact details,
--                            salary, notes, documents or job apply e-mail. Lead and blog events are
--                            never sent to a webhook with this profile.
--    The code works without this column (every webhook then behaves as "full").
--
-- 2. ep_recruitment_audit  (REQUIRED ONLY FOR THE NEW /recruitment WRITE ENDPOINTS)
--    One durable row per application status change / note append made through /recruitment/...
--    (ids, old/new status, a SHA-256 and the length of a note, API key id, request id, IP, time;
--    never the note text or applicant details). The code creates this table itself on first use when
--    the database user may CREATE; where it may not, run this script. Without the table those two
--    write endpoints answer 503 audit_unavailable and change nothing. Reads and every existing
--    endpoint are unaffected.
--
-- The new API scopes (recruitment_applicants, recruitment_reports, job_publishing) need NO schema
-- change: ep_api_key_permissions.module is a VARCHAR(40); rows are created from API Management.
--
-- Rollback (only if nothing uses them):
--   ALTER TABLE ep_webhooks DROP COLUMN payload_profile;
--   DROP TABLE ep_recruitment_audit;      -- this deletes the audit history: export it first

SET @has := (SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ep_webhooks' AND COLUMN_NAME = 'payload_profile');
SET @sql := IF(@has = 0,
  "ALTER TABLE ep_webhooks ADD COLUMN payload_profile VARCHAR(30) NOT NULL DEFAULT 'full' AFTER events",
  'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

CREATE TABLE IF NOT EXISTS ep_recruitment_audit (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  application_id INT UNSIGNED NOT NULL,
  action_type VARCHAR(20) NOT NULL,
  old_status VARCHAR(20) NULL DEFAULT NULL,
  new_status VARCHAR(20) NULL DEFAULT NULL,
  note_sha256 CHAR(64) NULL DEFAULT NULL,
  note_length INT UNSIGNED NULL DEFAULT NULL,
  marker VARCHAR(64) NULL DEFAULT NULL,
  api_key_id INT UNSIGNED NULL DEFAULT NULL,
  key_prefix VARCHAR(16) NOT NULL DEFAULT '',
  request_id VARCHAR(40) NOT NULL DEFAULT '',
  ip VARCHAR(45) NOT NULL DEFAULT '',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_rec_audit_app (application_id, created_at),
  KEY idx_rec_audit_key (api_key_id, created_at),
  KEY idx_rec_audit_time (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
