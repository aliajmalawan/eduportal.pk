-- Product showcase copy (STEP 6).
--
-- Two rows so the showcase heading and its supporting line are editable
-- from CMS -> Settings -> Home Page, like the hero, modules and AI copy.
-- index.php carries the same text as its default, so the section reads
-- correctly whether or not this has been run; the rows only put the
-- words in reach of an admin.
--
-- ON DUPLICATE KEY leaves an existing row untouched, so a second run --
-- or a run after someone has edited the copy -- changes nothing.

-- The copy contains an em dash.
SET NAMES utf8mb4;

INSERT INTO ep_site_settings (setting_key, setting_value, setting_group) VALUES
  ('home_showcase_heading',
   'See the software, not a brochure',
   'home_page'),
  ('home_showcase_sub',
   'This is the live dashboard, with every module pointed out on it. Pick one — or let it walk you through.',
   'home_page')
ON DUPLICATE KEY UPDATE setting_key = setting_key;
