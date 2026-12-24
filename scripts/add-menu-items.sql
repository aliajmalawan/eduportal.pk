-- Menu Builder — named menus (header + footer columns) with nestable items,
-- editable from CMS → Menu Builder. Run once on production via phpMyAdmin.
-- Idempotent.
--
-- The tables can be left empty: the first time an admin opens the Menu Builder
-- it seeds the current site menu (header + three footer columns) automatically,
-- so nothing changes on the live site until someone edits it. (It also upgrades
-- the earlier flat "location" version of ep_menu_items in place.)

CREATE TABLE IF NOT EXISTS ep_menus (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  name VARCHAR(80) NOT NULL,
  slug VARCHAR(80) NOT NULL COMMENT 'main = header (cannot be deleted); footer-* = footer columns',
  description VARCHAR(200) NOT NULL DEFAULT '',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY slug_uq (slug)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ep_menu_items (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  menu_id INT UNSIGNED NOT NULL DEFAULT 0,
  parent_id INT UNSIGNED NULL COMMENT 'NULL = top level; set = dropdown child',
  label VARCHAR(80) NOT NULL,
  link_type VARCHAR(10) NOT NULL DEFAULT 'route' COMMENT 'route / custom / none',
  url VARCHAR(500) NOT NULL DEFAULT '' COMMENT 'Site path (features.php) or a full URL',
  nav_key VARCHAR(40) NOT NULL DEFAULT '',
  open_new_tab TINYINT(1) NOT NULL DEFAULT 0,
  is_active TINYINT(1) NOT NULL DEFAULT 1 COMMENT '0 hides it on the public site',
  sort_order INT NOT NULL DEFAULT 0,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY menu_idx (menu_id, sort_order),
  KEY parent_idx (parent_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
