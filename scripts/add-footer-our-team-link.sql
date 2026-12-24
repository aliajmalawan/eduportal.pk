-- Footer: "Our Team" under Company, below Careers.
--
-- The footer's link columns are built from ep_menu_items, so this belongs in
-- the database rather than in includes/partials/footer.php -- adding it to
-- the markup would put a link in the footer that the Menu Builder does not
-- know about and cannot edit.
--
-- team.php is already one of the routes ep_menu_routes() offers, so the item
-- is stored the same way its neighbours are: link_type 'route' with the
-- script name as the url. nav_key is left empty on purpose -- for a route,
-- ep_menu_row_to_item() derives it from the url, which keeps the two from
-- drifting apart if the page is ever renamed.
--
-- Idempotent: the INSERT ... SELECT only fires when there is no item on that
-- menu pointing at team.php, so a second run adds nothing. The sort order is
-- computed from whatever is already in the column rather than hardcoded to 5,
-- so it lands after Careers even if someone has reordered things.

SET NAMES utf8mb4;

INSERT INTO ep_menu_items (menu_id, parent_id, label, link_type, url, nav_key, open_new_tab, is_active, sort_order)
SELECT m.id,
       NULL,
       'Our Team',
       'route',
       'team.php',
       '',
       0,
       1,
       COALESCE((SELECT MAX(x.sort_order) FROM (SELECT * FROM ep_menu_items) x WHERE x.menu_id = m.id), 0) + 1
  FROM ep_menus m
 WHERE m.slug = 'footer-company'
   AND NOT EXISTS (
         SELECT 1 FROM (SELECT * FROM ep_menu_items) e
          WHERE e.menu_id = m.id AND e.url = 'team.php'
       );
