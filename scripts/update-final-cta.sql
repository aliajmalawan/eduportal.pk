-- Final call-to-action copy (STEP 13).
--
-- home_cta_heading already exists and holds the previous wording, so it
-- is UPDATEd rather than inserted -- guarded on that exact text, so a
-- heading an admin has since edited is left alone and a second run
-- changes nothing.
--
-- The supporting line and the website address are new rows. index.php
-- carries the same text as its defaults, so the section reads correctly
-- whether or not this has been run.

SET NAMES utf8mb4;

UPDATE ep_site_settings
   SET setting_value = 'Ready to Transform Your School?'
 WHERE setting_key = 'home_cta_heading'
   AND setting_value = 'See EduPortal running your institution';

INSERT INTO ep_site_settings (setting_key, setting_value, setting_group) VALUES
  ('home_cta_sub',
   'Bring your school operations, academics, communication and analytics together in one powerful platform.',
   'home_page'),
  ('home_cta_site',
   'www.eduportal.pk',
   'home_page')
ON DUPLICATE KEY UPDATE setting_key = setting_key;
