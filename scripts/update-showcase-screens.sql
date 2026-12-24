-- Product showcase: real module screenshots.
--
-- The section used to be one composite dashboard with every module
-- spotlighted on a different corner of it, and the supporting line said so:
-- "This is the live dashboard, with every module pointed out on it." That is
-- no longer what the section does -- each tab now carries a screenshot of
-- its own module -- so the line describes something the visitor cannot see.
--
-- The heading is untouched: "See the software, not a brochure" is if
-- anything truer than it was.
--
-- Guarded twice over, so this is safe to run on live and safe to run twice:
--
--   * the UPDATE only fires where the value is still the exact old sentence,
--     so a line someone has since edited in CMS -> Settings -> Home Page is
--     left alone, and a second run matches nothing;
--   * the INSERT covers the case where the row was never created, and
--     ON DUPLICATE KEY makes it a no-op when it was.
--
-- index.php carries the new sentence as its own default, so the section
-- reads correctly whether or not this has been run.

-- Both sentences contain an em dash: without this the client can connect as
-- latin1 and the WHERE below then matches nothing at all.
SET NAMES utf8mb4;

UPDATE ep_site_settings
   SET setting_value = 'Ten screens out of the running product, one per module. Pick one — or let it walk you through.'
 WHERE setting_key = 'home_showcase_sub'
   AND setting_value = 'This is the live dashboard, with every module pointed out on it. Pick one — or let it walk you through.';

INSERT INTO ep_site_settings (setting_key, setting_value, setting_group) VALUES
  ('home_showcase_sub',
   'Ten screens out of the running product, one per module. Pick one — or let it walk you through.',
   'home_page')
ON DUPLICATE KEY UPDATE setting_key = setting_key;
