-- "Modules in depth" section copy (STEP 7).
--
-- Two rows so the section heading and its supporting line are editable
-- from CMS -> Settings -> Home Page, like the hero, modules, AI and
-- showcase copy. index.php carries the same text as its default, so the
-- section reads correctly whether or not this has been run; the rows
-- only put the words in reach of an admin.
--
-- The module titles and capability lists themselves are NOT settings.
-- They are the product's contents page and are bound to the feature
-- pages each block links to, so they live in index.php next to those
-- links rather than in a settings table where the two could drift apart.
--
-- ON DUPLICATE KEY leaves an existing row untouched, so a second run --
-- or a run after someone has edited the copy -- changes nothing.

SET NAMES utf8mb4;

INSERT INTO ep_site_settings (setting_key, setting_value, setting_group) VALUES
  ('home_caps_heading',
   'What each module actually does',
   'home_page'),
  ('home_caps_sub',
   'The six modules a school day runs on, and what is inside each one. Every module has a page of its own if you want the detail.',
   'home_page')
ON DUPLICATE KEY UPDATE setting_key = setting_key;
