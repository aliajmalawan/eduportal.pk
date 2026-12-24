-- AI section copy (STEP 5).
--
-- Two new rows so the heading and its supporting line are editable from
-- CMS -> Settings -> Home Page, the same way the hero and modules copy is.
-- index.php carries the identical text as its default, so the section
-- reads correctly whether or not this script has been run; adding the rows
-- only puts the words in reach of an admin.
--
-- ON DUPLICATE KEY leaves an existing row exactly as it is, so running
-- this twice -- or after someone has edited the copy -- changes nothing.

-- The copy contains an em dash and a typographic apostrophe. Without this
-- a client that connects as latin1 stores them mangled.
SET NAMES utf8mb4;

INSERT INTO ep_site_settings (setting_key, setting_value, setting_group) VALUES
  ('home_ai_heading',
   'Smarter School Management with AI',
   'home_page'),
  ('home_ai_sub',
   'EduPortal takes the repetitive work off your team — the reminders, the follow-ups, the monthly reports — and reads the school’s own data back to you as something you can act on the same day.',
   'home_page')
ON DUPLICATE KEY UPDATE setting_key = setting_key;
