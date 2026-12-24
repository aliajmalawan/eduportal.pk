-- Homepage CMS, Phase 2: AI cards, multi-campus panel, and the analytics
-- KPI strip -- the three sections named in Phase 1's own "not in this
-- phase" list. See scripts/add-home-sections.sql for Phase 1's tables
-- and the same idempotent-seed convention this file follows.
--
-- Two sections carry a layout assumption that is NOT re-engineered here
-- (see the admin page's own help text, not this file): multi-campus
-- positions both its columns assuming exactly 5 rows each, and the
-- analytics KPI icons are coloured by index for exactly 4 cards. Adding
-- or removing rows works; it may need a matching CSS/layout follow-up to
-- look right, and the admin UI says so plainly rather than pretending
-- the geometry is unlimited.

SET NAMES utf8mb4;

-- --------------------------------------------------------------------
-- 1. Schema
-- --------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS ep_home_ai_cards (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  viz_key ENUM('chart','flow','dots','gauge') NOT NULL DEFAULT 'chart',
  icon VARCHAR(60) NOT NULL,
  title VARCHAR(120) NOT NULL,
  body_text VARCHAR(500) NOT NULL DEFAULT '',
  sort_order INT NOT NULL DEFAULT 0,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ep_home_multicampus_items (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  item_type ENUM('campus','hub') NOT NULL,
  icon VARCHAR(60) NULL,
  title VARCHAR(120) NOT NULL,
  body_text VARCHAR(300) NULL,
  sort_order INT NOT NULL DEFAULT 0,
  PRIMARY KEY (id),
  KEY ix_multicampus_type (item_type, sort_order)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ep_home_analytics_kpis (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  icon VARCHAR(60) NOT NULL,
  label VARCHAR(80) NOT NULL,
  count_to DECIMAL(10,2) NOT NULL DEFAULT 0,
  decimals TINYINT UNSIGNED NOT NULL DEFAULT 0,
  group_thousands TINYINT(1) NOT NULL DEFAULT 0,
  prefix VARCHAR(20) NOT NULL DEFAULT '',
  suffix VARCHAR(20) NOT NULL DEFAULT '',
  direction ENUM('up','down') NOT NULL DEFAULT 'up',
  foot_text VARCHAR(120) NOT NULL DEFAULT '',
  sparkline_path TEXT NULL,
  sort_order INT NOT NULL DEFAULT 0,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------------------
-- 2. Seed: AI cards (current $aiCards array, index.php)
-- --------------------------------------------------------------------

SET @ep_ai_done := (SELECT COUNT(*) FROM ep_home_ai_cards);

INSERT INTO ep_home_ai_cards (viz_key, icon, title, body_text, sort_order, is_active)
SELECT viz_key, icon, title, body_text, sort_order, 1 FROM (
  SELECT 'chart' viz_key, 'trending-up' icon, 'Smart Analytics' title,
    'Attendance, fees and results read together, so a trend shows up as a number on a dashboard instead of a surprise at the end of term.' body_text, 1 sort_order
  UNION ALL SELECT 'flow', 'workflow', 'Automated Workflows',
    'Fee reminders, absence alerts and report generation run to a schedule, without anyone having to remember to start them.', 2
  UNION ALL SELECT 'dots', 'scan-search', 'Intelligent Insights',
    'The pattern behind the numbers: which classes are slipping, which families need a call, which fees are likely to come in late.', 3
  UNION ALL SELECT 'gauge', 'zap', 'Faster Decision Making',
    'The answer is ready when the question is asked, so a decision takes a meeting rather than a week of collecting spreadsheets.', 4
) AS seed
WHERE @ep_ai_done = 0;

-- --------------------------------------------------------------------
-- 3. Seed: multi-campus (current $mcCampuses + $mcCentral, index.php)
-- --------------------------------------------------------------------

SET @ep_mc_done := (SELECT COUNT(*) FROM ep_home_multicampus_items);

INSERT INTO ep_home_multicampus_items (item_type, icon, title, body_text, sort_order)
SELECT item_type, icon, title, body_text, sort_order FROM (
  SELECT 'campus' item_type, NULL icon, 'Campus 01' title, NULL body_text, 1 sort_order
  UNION ALL SELECT 'campus', NULL, 'Campus 02', NULL, 2
  UNION ALL SELECT 'campus', NULL, 'Campus 03', NULL, 3
  UNION ALL SELECT 'campus', NULL, 'Campus 04', NULL, 4
  UNION ALL SELECT 'campus', NULL, 'Campus 05', NULL, 5
  UNION ALL SELECT 'hub', 'bar-chart-3', 'Analytics', 'Every campus on one dashboard, or any one on its own.', 1
  UNION ALL SELECT 'hub', 'users', 'Student Data', 'One record per student, whichever campus they sit in.', 2
  UNION ALL SELECT 'hub', 'banknote', 'Fees', 'Collection and dues totalled across the group.', 3
  UNION ALL SELECT 'hub', 'clipboard-check', 'Attendance', 'This morning’s figures, per campus or combined.', 4
  UNION ALL SELECT 'hub', 'file-text', 'Reports', 'Group-wide or campus by campus, from the same data.', 5
) AS seed
WHERE @ep_mc_done = 0;

-- --------------------------------------------------------------------
-- 4. Seed: analytics KPI strip (current $anKpis array, index.php)
-- --------------------------------------------------------------------

SET @ep_kpi_done := (SELECT COUNT(*) FROM ep_home_analytics_kpis);

INSERT INTO ep_home_analytics_kpis
  (icon, label, count_to, decimals, group_thousands, prefix, suffix, direction, foot_text, sparkline_path, sort_order, is_active)
SELECT icon, label, count_to, decimals, group_thousands, prefix, suffix, direction, foot_text, sparkline_path, sort_order, 1
FROM (
  SELECT 'users' icon, 'Total Students' label, 1284 count_to, 0 decimals, 1 group_thousands, '' prefix, '' suffix,
    'up' direction, '+118 this month' foot_text,
    'M0,26 L20,22 L40,24 L60,17 L80,14 L100,15 L120,8 L140,5' sparkline_path, 1 sort_order
  UNION ALL SELECT 'clipboard-check', 'Attendance Today', 78.6, 1, 0, '', '%',
    'down', '-6.4% vs yesterday',
    'M0,10 L20,8 L40,13 L60,11 L80,17 L100,15 L120,21 L140,24', 2
  UNION ALL SELECT 'banknote', 'Collected This Month', 2.8, 1, 0, 'Rs. ', 'M',
    'up', '+12% vs last month',
    'M0,24 L20,20 L40,21 L60,15 L80,16 L100,11 L120,9 L140,4', 3
  UNION ALL SELECT 'receipt', 'Outstanding Dues', 1.5, 1, 0, 'Rs. ', 'M',
    'down', '-4% vs last month',
    'M0,8 L20,11 L40,9 L60,14 L80,13 L100,18 L120,17 L140,22', 4
) AS seed
WHERE @ep_kpi_done = 0;
