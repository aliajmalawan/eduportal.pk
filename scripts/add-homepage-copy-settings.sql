-- Editable homepage copy  (run once, in phpMyAdmin)
--
-- The hero headline, the problem statement under it, and the closing
-- call-to-action were written into index.php, so changing a word meant
-- editing PHP and redeploying. They are the highest-converting lines on the
-- site, and the people who own that wording are not the people with file
-- access.
--
-- These keys appear under Admin -> Settings -> Home Page. index.php falls
-- back to the original wording when a value is blank, so a half-filled table
-- never renders an empty headline.
--
-- NOTE: this file contains a UTF-8 middle dot (·). Import it through
-- phpMyAdmin, or with `mysql --default-character-set=utf8mb4`. Piping it
-- through the Windows mysql CLI without that flag double-encodes it.
--
-- Idempotent: INSERT IGNORE leaves existing values untouched on a re-run.

INSERT IGNORE INTO ep_site_settings (setting_key, setting_value, setting_group) VALUES
  ('home_hero_badge',
   'AI-powered · Built for Pakistani institutions',
   'home_page'),
  ('home_hero_heading',
   'School management software that runs your entire institution',
   'home_page'),
  ('home_problem_text',
   'Most institutions still run on paper registers, WhatsApp groups and a spreadsheet only one person understands.',
   'home_page'),
  ('home_problem_answer',
   'EduPortal replaces all three.',
   'home_page'),
  ('home_cta_heading',
   'See EduPortal running your institution',
   'home_page');
