-- Application form builder: one row per field, one row per option.
--
-- Replaces seven JSON values in ep_site_settings (application_custom_fields,
-- application_field_labels, application_form_fields, application_field_active,
-- application_field_order, application_field_settings,
-- application_field_options).
--
-- YOU DO NOT NORMALLY NEED TO RUN THIS. Both tables create themselves the first
-- time any page reads the application form (ep_application_form_ready() in
-- includes/careers.php), and are filled from those settings in the same step,
-- inside a transaction. Run this only if the live database user is not allowed
-- to CREATE TABLE -- then load any page with the form (a job page, or
-- CMS > Careers > Application Form) and the data is copied in automatically.
--
-- The seven settings are left in place, untouched, as a backup. Nothing reads
-- them once the tables have rows.

CREATE TABLE IF NOT EXISTS ep_application_form_fields (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  field_key VARCHAR(60) NOT NULL COMMENT 'Stable name: the ep_job_applications column for a built-in field, the extra_fields key for a custom one',
  is_core TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = built in; its key and type cannot change',
  field_label VARCHAR(150) NOT NULL,
  field_type VARCHAR(20) NOT NULL DEFAULT 'text' COMMENT 'A key of ep_application_field_types()',
  hint_text VARCHAR(255) NOT NULL DEFAULT '',
  is_required TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'Kept while the field is Hidden, so un-hiding restores it',
  status VARCHAR(20) NOT NULL DEFAULT 'Active' COMMENT 'Active / Hidden',
  placeholder VARCHAR(150) NULL COMMENT 'NULL = the field''s built-in default',
  default_value VARCHAR(255) NULL,
  css_class VARCHAR(100) NULL,
  field_width VARCHAR(10) NULL COMMENT 'half / full',
  min_length SMALLINT UNSIGNED NULL COMMENT 'NULL = built-in default, 0 = none',
  max_length SMALLINT UNSIGNED NULL COMMENT 'NULL = built-in default, 0 = none; always capped at what the column stores',
  input_pattern VARCHAR(255) NULL COMMENT 'Regular expression the whole answer must match',
  validation_rule VARCHAR(20) NULL COMMENT 'A key of ep_application_field_rules()',
  sort_order INT(11) NOT NULL DEFAULT 0,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  deleted_at DATETIME NULL COMMENT 'Soft delete: kept because applications answered it',
  PRIMARY KEY (id),
  UNIQUE KEY field_key_uq (field_key),
  KEY form_idx (deleted_at, sort_order)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ep_application_form_field_options (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  field_id INT UNSIGNED NOT NULL,
  option_label VARCHAR(150) NOT NULL COMMENT 'What the applicant sees',
  option_value VARCHAR(150) NOT NULL COMMENT 'What is stored with the application',
  sort_order INT(11) NOT NULL DEFAULT 0,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY field_idx (field_id, sort_order),
  CONSTRAINT fk_ep_application_form_field_options FOREIGN KEY (field_id)
    REFERENCES ep_application_form_fields (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Custom-field answers: widen from TEXT (64 KB) to MEDIUMTEXT. This server's
-- sql_mode is not strict, so answers larger than TEXT holds would otherwise be
-- silently cut into invalid JSON. Existing values are kept as they are.
-- Also applied automatically by ep_ensure_careers_schema() on the next admin
-- page load.
ALTER TABLE ep_job_applications MODIFY extra_fields MEDIUMTEXT NULL DEFAULT NULL;
