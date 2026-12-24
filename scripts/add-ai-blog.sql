-- EduPortal AI Blog Automation schema (version 1)
-- Safe to run more than once. The admin page / cron also create these tables
-- automatically; use this file only if the database user cannot CREATE TABLE.
-- Requires the existing ep_blogs table. No existing table is modified.

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS ep_ai_blog_settings (
  setting_key varchar(80) NOT NULL,
  setting_value mediumtext DEFAULT NULL,
  is_secret tinyint(1) NOT NULL DEFAULT 0,
  updated_at datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (setting_key)
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ep_ai_blog_jobs (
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
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ep_ai_blog_provider_logs (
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
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ep_ai_blog_topic_history (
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
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO ep_site_settings (setting_key, setting_value, setting_group) VALUES ('ai_blog_schema_version', '1', 'ai_blog')
  ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value);

-- v2 / v4 columns (image tracking + editorial quality) are added automatically on first use
-- by aiblog_ensure_schema() (checks SHOW COLUMNS first, so it is safe to re-run). Only if the
-- DB user cannot ALTER at runtime, run these once (skip any that already exist):
--   ALTER TABLE ep_ai_blog_jobs ADD COLUMN editorial_status varchar(20) DEFAULT NULL;
--   ALTER TABLE ep_ai_blog_jobs ADD COLUMN quality_score decimal(4,1) DEFAULT NULL;
--   ALTER TABLE ep_ai_blog_jobs ADD COLUMN quality_json mediumtext DEFAULT NULL;
--   ALTER TABLE ep_ai_blog_jobs ADD COLUMN art_direction mediumtext DEFAULT NULL;
--   ALTER TABLE ep_ai_blog_jobs ADD COLUMN source_status varchar(20) DEFAULT NULL;
--   ALTER TABLE ep_ai_blog_jobs ADD COLUMN revisions tinyint(3) unsigned NOT NULL DEFAULT 0;
--   ALTER TABLE ep_ai_blog_jobs ADD COLUMN draft_reason varchar(600) DEFAULT NULL;
