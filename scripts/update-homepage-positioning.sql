-- Homepage positioning: "AI-Powered School Management System".
--
-- The homepage reads its copy from ep_site_settings through ep_copy(), so the
-- stored value wins over the default in index.php. This updates that stored
-- copy and adds the three new lines the updated homepage uses.
--
-- Each UPDATE matches the exact previous wording, so copy an admin has already
-- edited is never overwritten -- and running this twice changes nothing the
-- second time.

-- The copy below contains em dashes and a middle dot. Without this line a
-- client that connects as latin1 mangles them on the way in, and the
-- guarded WHERE clauses silently match nothing.
SET NAMES utf8mb4;

UPDATE ep_site_settings
   SET setting_value = 'AI-Powered School Management System'
 WHERE setting_key = 'home_hero_badge'
   AND setting_value = 'AI-powered · Built for Pakistani institutions';

UPDATE ep_site_settings
   SET setting_value = 'Run your school'
 WHERE setting_key = 'home_hero_heading'
   AND setting_value = 'School management software that runs your';

UPDATE ep_site_settings
   SET setting_value = 'smarter, faster & better'
 WHERE setting_key = 'home_hero_heading_accent'
   AND setting_value = 'entire institution';

-- New lines. INSERT IGNORE-style guard: an existing row is left as it is.
INSERT INTO ep_site_settings (setting_key, setting_value, setting_group) VALUES
  ('home_hero_sub',
   'Manage your entire school from one powerful platform — admissions, attendance, fees, exams, LMS, timetable, finance and parent communication, with AI automation and live analytics.',
   'home_page'),
  ('home_modules_heading',
   'Everything your school runs on',
   'home_page'),
  ('home_modules_sub',
   'One platform for the whole institution — every module below is included, and works with the others out of the box.',
   'home_page')
ON DUPLICATE KEY UPDATE setting_key = setting_key;
