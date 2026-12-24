-- FAQs — moves the 56 hardcoded entries in includes/faqs-data.php into the
-- CMS so the marketing team can add/edit/reorder them without a code change.
-- Run once on production via phpMyAdmin. Idempotent.
--
-- ep_faqs.faq_key mirrors the old array's 'id' (a stable slug, kept for the
-- FAQPage JSON-LD and so existing links/anchors do not shift). Category is a
-- loose reference to ep_faq_categories.cat_key, not a foreign key, matching
-- how other CMS tables in this codebase reference each other by string key
-- rather than an enforced constraint.

CREATE TABLE IF NOT EXISTS ep_faq_categories (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  cat_key VARCHAR(40) NOT NULL COMMENT 'Stable id used by ep_faqs.category and the tab/filter UI',
  label VARCHAR(80) NOT NULL,
  icon VARCHAR(60) NOT NULL DEFAULT '' COMMENT 'Lucide icon name',
  sort_order INT NOT NULL DEFAULT 0,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY cat_key_uq (cat_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ep_faqs (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  faq_key VARCHAR(160) NOT NULL COMMENT 'Stable slug, e.g. for anchors and JSON-LD',
  category VARCHAR(40) NOT NULL DEFAULT '' COMMENT 'References ep_faq_categories.cat_key',
  question VARCHAR(300) NOT NULL,
  answer TEXT NOT NULL,
  featured TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'Shown in the homepage FAQ preview',
  status VARCHAR(20) NOT NULL DEFAULT 'Active' COMMENT 'Draft / Active',
  sort_order INT NOT NULL DEFAULT 0,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY faq_key_uq (faq_key),
  KEY status_idx (status, category, sort_order)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
