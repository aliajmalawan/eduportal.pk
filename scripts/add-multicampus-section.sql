-- Multi-campus section copy (STEP 9).
--
-- Two rows so the section heading and its supporting line are editable
-- from CMS -> Settings -> Home Page, like the rest of the homepage copy.
-- index.php carries the same text as its default, so the section reads
-- correctly whether or not this has been run.
--
-- ON DUPLICATE KEY leaves an existing row untouched, so a second run --
-- or a run after someone has edited the copy -- changes nothing.

SET NAMES utf8mb4;

INSERT INTO ep_site_settings (setting_key, setting_value, setting_group) VALUES
  ('home_mc_heading',
   'One Platform for Every Campus',
   'home_page'),
  ('home_mc_sub',
   'Each campus runs its own day — its own staff, classes and fee structure — while the head office sees all of them together, and every campus head sees only their own.',
   'home_page')
ON DUPLICATE KEY UPDATE setting_key = setting_key;
