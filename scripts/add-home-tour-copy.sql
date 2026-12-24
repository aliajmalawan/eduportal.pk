-- Homepage product tour copy  (run once, in phpMyAdmin)
--
-- Background: the product tour replaced the old homepage feature cards, which
-- left the "Homepage Features" admin page editing six rows that no page
-- rendered. An admin could change them and nothing on the site would move.
--
-- This repoints that page at real output: the tour now reads its heading and
-- body from ep_home_feature_cards, ordered by sort_order. Crop geometry stays
-- in index.php, because each step is bound to exact pixel coordinates inside
-- assets/dashboard.png -- that is engineering detail, not editorial copy.
--
-- The six existing rows are replaced. They describe the retired feature cards
-- ("Attendance Tracking", "Fee Management", ...) and appear nowhere on the
-- site today, so nothing a visitor can see is lost.
--
-- Idempotent: the guard below makes a second run a no-op, so re-running this
-- will not wipe copy that has since been edited in the admin panel.

SET @ep_tour_done := (SELECT COUNT(*) FROM ep_home_feature_cards WHERE sort_order = 7);

DELETE FROM ep_home_feature_cards WHERE @ep_tour_done = 0;

INSERT INTO ep_home_feature_cards (title, description, sort_order, is_active)
SELECT title, description, sort_order, is_active FROM (
  SELECT 'One screen the office actually runs on' AS title,
         'Collections, receivables, admissions, attendance and open alerts sit together, so the morning question — what needs attention today — is answered before anyone opens a register.' AS description,
         1 AS sort_order, 1 AS is_active
  UNION ALL
  SELECT 'Money in, money outstanding, and who is behind' AS title,
         'Today''s collection and total receivables update as payments post, and the defaulters panel names the families to chase rather than leaving it to a spreadsheet.' AS description,
         2 AS sort_order, 1 AS is_active
  UNION ALL
  SELECT 'Every section, every day, at a glance' AS title,
         'The class heatmap shows attendance per section across the week, so a class slipping below target is visible immediately instead of at month end.' AS description,
         3 AS sort_order, 1 AS is_active
  UNION ALL
  SELECT 'From first inquiry to confirmed admission' AS title,
         'The funnel tracks inquiries through campus visits, assessments and follow-ups, so the drop-off between interest and enrolment is a number the office can act on.' AS description,
         4 AS sort_order, 1 AS is_active
  UNION ALL
  SELECT 'Revenue against the target you set' AS title,
         'Income and expense are plotted against the collection target, with a school health score summarising finance, academics, attendance, admissions and compliance.' AS description,
         5 AS sort_order, 1 AS is_active
  UNION ALL
  SELECT 'Whether the work is actually getting done' AS title,
         'Attendance marking, diary completion, result submission and fee follow-ups are tracked per staff member, turning "is it done" into a figure rather than a phone call.' AS description,
         6 AS sort_order, 1 AS is_active
  UNION ALL
  SELECT 'What happened, and what still needs a reply' AS title,
         'A live feed records fees received, admissions, attendance marked and complaints resolved, while the priorities panel turns each one into a reminder, a call or a resolution.' AS description,
         7 AS sort_order, 1 AS is_active
) AS seed
WHERE @ep_tour_done = 0;
