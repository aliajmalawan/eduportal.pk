-- Homepage CMS, Phase 4: the hero's "live" illustration -- the stat card,
-- the attendance bar chart, and the three toast notifications beside the
-- dashboard screenshot. This was explicitly left out of Phase 2 ("stays
-- hardcoded this phase") because it is decorative sample data, not a real
-- business claim (see index.php's own comment above the markup) -- but it
-- is still content an admin may want to reword or re-badge over time, so
-- it gets the same CMS treatment as everything else on the page now.
--
-- The stat card and chart card are each a handful of single scalar values
-- (one label, one number, one trend line -- nothing that repeats), so they
-- reuse the existing ep_site_settings key/value mechanism rather than a new
-- table for a handful of fields -- same approach already used for the hero
-- heading/subheading. Only the toasts are a real repeating list, so only
-- they get a table, matching ep_home_icon_cards' shape.

SET NAMES utf8mb4;

-- --------------------------------------------------------------------
-- 1. Schema
-- --------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS ep_home_hero_toasts (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  icon VARCHAR(60) NOT NULL,
  variant ENUM('default','ok') NOT NULL DEFAULT 'default',
  title VARCHAR(120) NOT NULL,
  subtitle VARCHAR(200) NOT NULL DEFAULT '',
  sort_order INT NOT NULL DEFAULT 0,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------------------
-- 2. Seed: the 3 toasts (current index.php markup)
-- --------------------------------------------------------------------

SET @ep_toasts_done := (SELECT COUNT(*) FROM ep_home_hero_toasts);

INSERT INTO ep_home_hero_toasts (icon, variant, title, subtitle, sort_order, is_active)
SELECT icon, variant, title, subtitle, sort_order, 1 FROM (
  SELECT 'check' icon, 'ok' variant, 'Fee voucher paid' title, 'Ayesha Khan · Class 8-B' subtitle, 1 sort_order
  UNION ALL SELECT 'message-circle', 'default', 'Absence alert sent', '14 parents · WhatsApp', 2
  UNION ALL SELECT 'sparkles', 'default', 'Result sheet ready', 'Mid-Term · Class 10', 3
) AS seed
WHERE @ep_toasts_done = 0;

-- --------------------------------------------------------------------
-- 3. Seed: the stat card + chart card scalar fields (ep_site_settings)
-- --------------------------------------------------------------------

INSERT INTO ep_site_settings (setting_key, setting_value, setting_group)
SELECT k, v, 'home_page' FROM (
  SELECT 'home_hero_live_stat_label' k, 'Fees collected today' v
  UNION ALL SELECT 'home_hero_live_stat_prefix', 'Rs '
  UNION ALL SELECT 'home_hero_live_stat_value', '643250'
  UNION ALL SELECT 'home_hero_live_stat_trend_icon', 'trending-up'
  UNION ALL SELECT 'home_hero_live_stat_trend_text', '12.4% vs last week'
  UNION ALL SELECT 'home_hero_live_chart_label', 'Attendance this week'
  UNION ALL SELECT 'home_hero_live_chart_bars', '72,88,64,94,81,97'
  UNION ALL SELECT 'home_hero_live_chart_foot_value', '94.2%'
  UNION ALL SELECT 'home_hero_live_chart_foot_text', 'present'
) AS seed
WHERE NOT EXISTS (SELECT 1 FROM ep_site_settings WHERE setting_key = seed.k);
