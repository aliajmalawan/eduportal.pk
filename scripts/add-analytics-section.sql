-- Analytics section copy (STEP 10).
--
-- The section already existed; these two rows make its heading and
-- supporting line editable from CMS -> Settings -> Home Page, like the
-- rest of the homepage copy. index.php carries the same text as its
-- default, so the section reads correctly whether or not this has run.
--
-- The heading row matches the wording that was hardcoded before, so an
-- existing site sees no change in what the page says.
--
-- ON DUPLICATE KEY leaves an existing row untouched.

SET NAMES utf8mb4;

INSERT INTO ep_site_settings (setting_key, setting_value, setting_group) VALUES
  ('home_analytics_heading',
   'Real-time Analytics for Better Decisions',
   'home_page'),
  ('home_analytics_sub',
   'Attendance, collection, performance and enrolment on one screen, updating as the day happens rather than at the end of the month.',
   'home_page')
ON DUPLICATE KEY UPDATE setting_key = setting_key;
