-- LMS section copy (STEP 11).
--
-- Two rows so the section heading and its supporting line are editable
-- from CMS -> Settings -> Home Page, like the rest of the homepage copy.
-- index.php carries the same text as its default, so the section reads
-- correctly whether or not this has been run.
--
-- The eight capability names are not settings: they are the module's
-- contents and belong beside the link to its feature page, not in a
-- table where the two could drift apart.
--
-- ON DUPLICATE KEY leaves an existing row untouched.

SET NAMES utf8mb4;

INSERT INTO ep_site_settings (setting_key, setting_value, setting_group) VALUES
  ('home_lms_heading',
   'The Classroom, Online Too',
   'home_page'),
  ('home_lms_sub',
   'Lessons, material and homework go out from one place, and the work, the marks and the feedback come back to the same place — so a parent can see what was set and what was handed in.',
   'home_page')
ON DUPLICATE KEY UPDATE setting_key = setting_key;
