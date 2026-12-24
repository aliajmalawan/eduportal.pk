-- Ecosystem section: drop the subheading.
--
-- The paragraph under "One Platform. Every School Workflow." read:
--
--   "Sixteen modules on one database. A fee posted in accounts shows on the
--    student's profile and in the parent's app the same second -- not because
--    the two were synced, but because it is the same record."
--
-- The ring underneath it names all sixteen modules and the heading already
-- makes the claim, so the paragraph was saying for a third time what the
-- picture says better.
--
-- The row is emptied rather than deleted, so the field stays in
-- CMS -> Settings -> Home Page and an admin can put a subheading back
-- whenever they want one. index.php now renders the paragraph only when that
-- value is non-empty, so the section is correct whether or not this has run.
--
-- Guarded on the opening sentence rather than the whole string: the original
-- contains a curly apostrophe and an em dash, and matching those byte for
-- byte across clients is exactly the kind of thing that silently matches
-- nothing. A value someone has since replaced does not start this way and is
-- left alone; a second run matches nothing either way.

-- The value being matched is not ASCII, so the client has to agree about the
-- encoding before the WHERE below can match anything at all.
SET NAMES utf8mb4;

UPDATE ep_site_settings
   SET setting_value = ''
 WHERE setting_key = 'home_eco_sub'
   AND setting_value LIKE 'Sixteen modules on one database.%';
