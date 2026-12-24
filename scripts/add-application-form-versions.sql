-- Version history for the application form builder (cms/application-form.php).
--
-- Optional: the table creates itself the first time the builder saves
-- anything (ep_application_versions_ready() in includes/careers.php). Run this
-- only if the database user on the live server cannot CREATE TABLE.
--
-- Snapshots are kept here rather than in ep_site_settings because
-- setting_value is TEXT (64 KB); a history stored there would be silently
-- truncated into invalid JSON as it grew.

CREATE TABLE IF NOT EXISTS ep_application_form_versions (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  created_at DATETIME NOT NULL,
  admin_id INT UNSIGNED NULL,
  admin_name VARCHAR(150) NOT NULL DEFAULT '',
  action VARCHAR(190) NOT NULL DEFAULT '',
  config_hash CHAR(40) NOT NULL,
  config MEDIUMTEXT NOT NULL,
  PRIMARY KEY (id),
  KEY created_idx (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
