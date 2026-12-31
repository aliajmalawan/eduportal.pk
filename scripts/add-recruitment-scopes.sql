-- EduPortal API: recruitment hardening (Ayesha AI Recruiter)  -- optional, additive, safe to re-run.
--
-- Adds ep_webhooks.payload_profile:
--   full                  (default) the payload every webhook has always received
--   recruitment_minimal   job / job_application events only, with no applicant contact details,
--                         salary, notes, documents or job apply e-mail. Lead and blog events are
--                         never sent to a webhook with this profile.
--
-- The code works without this column (every webhook then behaves as "full"), so it can be applied
-- before or after the code is deployed. The new API scopes (recruitment_applicants,
-- recruitment_reports, job_publishing) need NO schema change: ep_api_key_permissions.module is a
-- VARCHAR(40) and the rows are created from the API Management page.
--
-- Rollback: ALTER TABLE ep_webhooks DROP COLUMN payload_profile;   (only if no webhook uses it)

SET @has := (SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ep_webhooks' AND COLUMN_NAME = 'payload_profile');
SET @sql := IF(@has = 0,
  "ALTER TABLE ep_webhooks ADD COLUMN payload_profile VARCHAR(30) NOT NULL DEFAULT 'full' AFTER events",
  'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;
