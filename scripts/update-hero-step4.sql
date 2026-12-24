-- Hero section: headline, highlight and supporting text (STEP 4).
--
-- The hero reads its copy from ep_site_settings through ep_copy(), so a
-- stored value wins over the default in index.php. Run this after
-- update-homepage-positioning.sql -- each UPDATE matches the wording that
-- script left behind, so copy an admin has edited since is never
-- overwritten, and a second run changes nothing.
--
-- If the earlier script was never run, nothing here matches and nothing
-- changes; index.php's defaults are already the STEP 4 wording, so the
-- hero still reads correctly. Run the earlier script only if the rows
-- exist with the pre-STEP 3 text.

-- The copy below contains em dashes. Without this line a client that
-- connects as latin1 mangles them on the way in, and the guarded WHERE
-- clauses silently match nothing.
SET NAMES utf8mb4;

-- Headline, now in the brand's title case with its closing full stop.
UPDATE ep_site_settings
   SET setting_value = 'Run Your School'
 WHERE setting_key = 'home_hero_heading'
   AND setting_value = 'Run your school';

UPDATE ep_site_settings
   SET setting_value = 'Smarter, Faster & Better.'
 WHERE setting_key = 'home_hero_heading_accent'
   AND setting_value = 'smarter, faster & better';

-- Supporting text. The previous line ended by repeating the client count,
-- which the social-proof pill directly below it already carries.
UPDATE ep_site_settings
   SET setting_value = 'Automate everyday school operations, connect parents and teachers, manage academics and fees, and get real-time insights — all from one powerful platform.'
-- Matched on the opening words rather than the whole sentence: the rest of
-- it contains an em dash, and a prefix this specific cannot match anything
-- but the line STEP 3 wrote.
 WHERE setting_key = 'home_hero_sub'
   AND setting_value LIKE 'Manage your entire school from one powerful platform%';

-- The highlight above the headline is unchanged from STEP 3
-- ('AI-Powered School Management System'), so it is not touched here.
