-- Module ecosystem copy (STEP 8).
--
-- Two rows so the section heading and its supporting line are editable
-- from CMS -> Settings -> Home Page, like the rest of the homepage copy.
-- index.php carries the same text as its default, so the section reads
-- correctly whether or not this has been run.
--
-- The sixteen module names are NOT settings. They are bound to the ring
-- geometry that positions them, so they live in index.php beside that
-- calculation rather than in a table where the two could drift apart.
--
-- ON DUPLICATE KEY leaves an existing row untouched, so a second run --
-- or a run after someone has edited the copy -- changes nothing.

SET NAMES utf8mb4;

INSERT INTO ep_site_settings (setting_key, setting_value, setting_group) VALUES
  ('home_eco_heading',
   'One Platform. Every School Workflow.',
   'home_page'),
  ('home_eco_sub',
   'Sixteen modules on one database. A fee posted in accounts shows on the student’s profile and in the parent’s app the same second — not because the two were synced, but because it is the same record.',
   'home_page')
ON DUPLICATE KEY UPDATE setting_key = setting_key;
