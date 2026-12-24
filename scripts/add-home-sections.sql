-- Homepage CMS, Phase 1: showcase tabs, module ecosystem ring, and the
-- Why-Choose / Mobile-Perks icon cards -- the four homepage sections that
-- were hardcoded PHP arrays with no admin screen behind them.
--
-- Six new tables. Idempotent: each CREATE is IF NOT EXISTS, and each seed
-- INSERT is guarded on "this table is still empty", so running this a
-- second time (or against a database an admin has already edited through
-- the new CMS pages) changes nothing.
--
-- SET NAMES utf8mb4 matters here specifically because several of the
-- showcase/ecosystem strings use real em dashes, curly quotes and a
-- middle dot -- the same character class this codebase has previously
-- double-encoded by piping a migration through the Windows mysql CLI
-- without this (see scripts/add-home-tour-copy.sql's note on the same
-- issue). Run this one the same careful way.

SET NAMES utf8mb4;

-- --------------------------------------------------------------------
-- 1. Schema
-- --------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS ep_home_showcase_tabs (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  tab_key VARCHAR(60) NOT NULL,
  icon VARCHAR(60) NOT NULL DEFAULT 'layout-dashboard',
  label VARCHAR(80) NOT NULL,
  image_path VARCHAR(255) NOT NULL DEFAULT '',
  image_alt VARCHAR(400) NOT NULL DEFAULT '',
  image_w SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  image_h SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  title VARCHAR(160) NOT NULL DEFAULT '',
  body_text TEXT NULL,
  sort_order INT NOT NULL DEFAULT 0,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_showcase_tab_key (tab_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A tab's zoom/spotlight/toast walkthrough, 1-2 rows per tab. Coordinates
-- are percentages of the tab's own screenshot (see js/showcase.js), so
-- they stay correct as long as a replacement image frames the same UI --
-- replacing the image does not require re-entering these.
CREATE TABLE IF NOT EXISTS ep_home_showcase_steps (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  tab_id INT UNSIGNED NOT NULL,
  step_order INT NOT NULL DEFAULT 0,
  zoom DECIMAL(4,2) NOT NULL DEFAULT 1.00,
  spot_x DECIMAL(6,2) NOT NULL DEFAULT 0,
  spot_y DECIMAL(6,2) NOT NULL DEFAULT 0,
  spot_w DECIMAL(6,2) NOT NULL DEFAULT 0,
  spot_h DECIMAL(6,2) NOT NULL DEFAULT 0,
  toast_icon VARCHAR(60) NOT NULL DEFAULT '',
  toast_title VARCHAR(160) NOT NULL DEFAULT '',
  toast_subtitle VARCHAR(255) NOT NULL DEFAULT '',
  PRIMARY KEY (id),
  KEY ix_showcase_step_tab (tab_id),
  CONSTRAINT fk_home_showcase_steps_tab FOREIGN KEY (tab_id)
    REFERENCES ep_home_showcase_tabs(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One row per ring (currently 3: inner/middle/outer). radius_pct and
-- angle_offset_deg are the exact numbers this session found by brute-force
-- collision testing against the pill size and the stage's own wide (not
-- square) aspect ratio -- see the comment above $ecoRings in index.php.
-- Changing them is safe to expose to an admin, but the help text on the
-- ecosystem admin page must say plainly that a radius pushed too far out
-- (or a ring given more nodes than it has room for) can make chips
-- overlap, since nothing server-side re-verifies that automatically.
CREATE TABLE IF NOT EXISTS ep_home_ecosystem_rings (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  radius_pct DECIMAL(7,4) NOT NULL,
  angle_offset_deg DECIMAL(7,4) NOT NULL DEFAULT 0,
  sort_order INT NOT NULL DEFAULT 0,
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ep_home_ecosystem_nodes (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  ring_id INT UNSIGNED NOT NULL,
  icon VARCHAR(60) NOT NULL,
  label VARCHAR(40) NOT NULL,
  sort_order INT NOT NULL DEFAULT 0,
  PRIMARY KEY (id),
  KEY ix_ecosystem_node_ring (ring_id),
  CONSTRAINT fk_home_ecosystem_nodes_ring FOREIGN KEY (ring_id)
    REFERENCES ep_home_ecosystem_rings(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Why-Choose and Mobile-Perks are the same shape (icon + title + a short
-- line of body text, no image), so one table serves both, filtered by
-- section_key, rather than two near-identical tables and admin screens.
CREATE TABLE IF NOT EXISTS ep_home_icon_cards (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  section_key ENUM('why_choose','mobile_perks') NOT NULL,
  icon VARCHAR(60) NOT NULL,
  title VARCHAR(120) NOT NULL,
  body_text VARCHAR(500) NOT NULL DEFAULT '',
  sort_order INT NOT NULL DEFAULT 0,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  PRIMARY KEY (id),
  KEY ix_icon_cards_section (section_key, sort_order)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------------------
-- 2. Seed: showcase tabs + steps (current $showcase array, index.php)
-- --------------------------------------------------------------------

SET @ep_showcase_done := (SELECT COUNT(*) FROM ep_home_showcase_tabs);

INSERT INTO ep_home_showcase_tabs
  (tab_key, icon, label, image_path, image_alt, image_w, image_h, title, body_text, sort_order, is_active)
SELECT tab_key, icon, label, image_path, image_alt, image_w, image_h, title, body_text, sort_order, 1
FROM (
  SELECT 'dashboard' tab_key, 'layout-dashboard' icon, 'Dashboard' label,
    'assets/showcase/dashboard.webp' image_path,
    'The EduPortal dashboard: fee received, receivables, today’s collection, monthly expenses and admission enquiries across the top, an earnings overview chart for the year, and the day’s attendance, challan status and admissions beneath it' image_alt,
    1672 image_w, 941 image_h,
    'Everything the office needs, on one screen' title,
    'Fee received, receivables, today’s collection, expenses, enquiries and commitments along the top. Earnings for the year, the day’s attendance, challan status and net enrolment underneath. The whole school, read in one look.' body_text,
    1 sort_order
  UNION ALL
  SELECT 'admissions', 'user-check', 'Admissions',
    'assets/showcase/admissions.webp',
    'The Students Analytics Dashboard: total students, boys and girls, struck-off and re-enrolled counts, monthly admissions for the year, gender, age and religion distribution, and withdrawal trends',
    1672, 941,
    'Every admission, counted and charted',
    'Total enrolment, boys and girls, struck-off and re-enrolled, admissions month by month and withdrawal trends across the year — with class-wise reports, admission trends and a blank admission form a click away.',
    2
  UNION ALL
  SELECT 'attendance', 'clipboard-check', 'Digital Attendance',
    'assets/showcase/attendance.webp',
    'A face-recognition attendance terminal at the school gate beside the attendance analytics screen: present, on-time, absent, late, leave and unmarked counts for the day, a seven-day average, a thirty-day daily attendance chart and the attendance reports available',
    1672, 941,
    'Marked at the gate, on the dashboard by first period',
    'A face-recognition terminal at the gate marks each student as they walk in. Present, on-time, absent, late, on leave and still unmarked for the day, a seven-day average and a thirty-day trend — with QR attendance and the day’s reports sitting beside it.',
    3
  UNION ALL
  SELECT 'timetable', 'calendar-clock', 'AI Time Table',
    'assets/showcase/timetable.webp',
    'The AI Timetable Manager: a four-step generator with session, branch, class, period and working-day settings, beside a full week’s class timetable preview',
    1672, 941,
    'Conflict-free timetables, generated in seconds',
    'Set the session, the class, the periods and the working days, turn the constraints on, and every period is placed without clashing a teacher or a room — then preview it class by class and export it.',
    4
  UNION ALL
  SELECT 'results', 'award', 'Assessment & Results',
    'assets/showcase/results.webp',
    'The examination module listing subject marksheets for a class and section, beside a printed EduPortal result card showing every subject, marks obtained, percentage, grade, position and teacher remarks',
    1672, 941,
    'From marksheet entry to the printed result card',
    'Subject marksheets, exam results, progress reports, multi-exam comparisons, topper and failure analysis — and the result card itself, ready to print with grade, position, attendance summary and remarks.',
    5
  UNION ALL
  SELECT 'fees', 'banknote', 'Fee Collection',
    'assets/showcase/fee-collection.webp',
    'The Fee Analytics Dashboard: amount received, discounts given and fee receivable for the month, today’s collection, advance fee, average daily collection and previous arrears, a thirty-day fee recovery trend, and the fee reports available',
    1536, 1024,
    'Collected, discounted, and still to come in',
    'Received, discounted and receivable for the month, with today’s figure, the average per collection day and what is carried over from before — and eight reports beside it, from the clearance timeline to the arrears list.',
    6
  UNION ALL
  SELECT 'challan', 'receipt', 'Fee Challan',
    'assets/showcase/fee-analytics-challan.webp',
    'A printed EduPortal fee voucher listing registration, paper fund, books and monthly fee with the amount paid against each, the net total and the balance remaining, beside the fee dashboard it was issued from',
    1672, 941,
    'The challan the parent actually receives',
    'Every head on one voucher — registration, paper fund, books, monthly fee — with what was charged, what was discounted, what has been paid and on which date, down to the balance still owing.',
    7
  UNION ALL
  SELECT 'ai-parent', 'bot', 'AI-Parent Assistant',
    'assets/showcase/ai-parent-assistant.webp',
    'The AI Parent Assistant: a chat with suggested questions about attendance, exam results, homework and fee status, quick action tiles, the parent’s own children and recent school updates',
    1808, 870,
    'Parents ask the school, not the office phone',
    'Attendance and leave, exam results, homework, fee status, notices, transport and pickup — answered from the school’s own records, in a chat the parent already has open.',
    8
  UNION ALL
  SELECT 'ai-monitoring', 'radar', 'AI Monitoring',
    'assets/showcase/ai-monitoring.webp',
    'The AI Monitoring screen: active cameras, students detected today, security alerts and average stay time, an hourly detection chart, a list of recent entries and unusual activity, and four live camera feeds',
    1671, 941,
    'Who came in, when, and what looked wrong',
    'Live camera feeds with face recognition on entry, unrecognised faces and movement in restricted areas raised as alerts, and the day’s detections plotted hour by hour.',
    9
  UNION ALL
  SELECT 'activity', 'activity', 'Live Activity Feed',
    'assets/showcase/activity-logs.webp',
    'The User Activity Logs screen: total activities, active users and modules accessed, with a filterable table of who did what in which module, at what time and from which IP address',
    1672, 941,
    'Every action, with a name and a time against it',
    'Logins, views, edits and deletions across every module, filtered by user or date and exportable — so who changed what, and when, is never a question anyone has to ask.',
    10
) AS seed
WHERE @ep_showcase_done = 0;

SET @ep_showcase_done := (SELECT COUNT(*) FROM ep_home_showcase_steps);

INSERT INTO ep_home_showcase_steps
  (tab_id, step_order, zoom, spot_x, spot_y, spot_w, spot_h, toast_icon, toast_title, toast_subtitle)
SELECT t.id, s.step_order, s.zoom, s.spot_x, s.spot_y, s.spot_w, s.spot_h, s.toast_icon, s.toast_title, s.toast_subtitle
FROM ep_home_showcase_tabs t
JOIN (
  SELECT 'dashboard' tab_key, 1 step_order, 1.15 zoom, 11.0 spot_x, 14.3 spot_y, 84.6 spot_w, 16.2 spot_h, 'trending-up' toast_icon, 'Fee received +59.9%' toast_title, 'vs last month · expenses +55%' toast_subtitle
  UNION ALL SELECT 'dashboard', 2, 1.15, 11.0, 66.3, 84.6, 31.5, 'users', '1,235 active students', '612 boys · 623 girls · 49% of challans paid'
  UNION ALL SELECT 'admissions', 1, 2.6, 11.5, 38.5, 25.5, 29.0, 'bar-chart-3', 'Monthly admissions 2026', 'Jan 167 · Aug 60 · Sep 41'
  UNION ALL SELECT 'attendance', 1, 3.0, 5.0, 24.0, 6.2, 18.5, 'scan-face', 'Face recognised at the gate', 'Attendance marked as the student walks in'
  UNION ALL SELECT 'attendance', 2, 1.8, 31.3, 27.8, 52.0, 8.2, 'clipboard-check', '78.6% marked present', '729 present · 186 absent · 13 on leave'
  UNION ALL SELECT 'timetable', 1, 2.2, 56.8, 44.8, 41.1, 38.0, 'sparkles', 'Timetable generated', 'Class 9 - A · no clashes'
  UNION ALL SELECT 'results', 1, 1.7, 43.0, 44.0, 55.0, 37.5, 'award', 'First Annual Term 2026', 'Subject marksheets ready to print'
  UNION ALL SELECT 'results', 2, 1.2, 0.3, 6.8, 36.7, 89.6, 'award', 'Result card ready to print', 'Grade A+ · Position 1st · attendance and remarks included'
  UNION ALL SELECT 'fees', 1, 1.4, 1.2, 17.2, 67.5, 16.4, 'banknote', 'Rs. 293,550 received', 'September 2026 · Rs. 1,964,490 still receivable'
  UNION ALL SELECT 'challan', 1, 1.8, 3.7, 33.4, 32.6, 54.2, 'receipt', 'Fee voucher · due 10-Sep-2026', 'Rs. 8,250 net · paid in two instalments · nothing remaining'
  UNION ALL SELECT 'ai-parent', 1, 1.8, 7.5, 46.0, 33.5, 52.0, 'sparkles', 'AI Assistant online', 'Attendance, fees, homework, results'
  UNION ALL SELECT 'ai-monitoring', 1, 2.6, 44.0, 63.0, 24.5, 34.0, 'shield-check', 'Entry detected 08:12 AM', 'Ahsan Ali · Class 9 - A · Main Gate'
  UNION ALL SELECT 'activity', 1, 2.0, 7.5, 24.3, 45.5, 13.4, 'activity', '116 activities logged', '3 active users · 25 Sep 2026'
) AS s ON s.tab_key = t.tab_key
WHERE @ep_showcase_done = 0;

-- --------------------------------------------------------------------
-- 3. Seed: ecosystem rings + nodes (current $ecoRings array, index.php)
-- --------------------------------------------------------------------

SET @ep_eco_done := (SELECT COUNT(*) FROM ep_home_ecosystem_rings);

INSERT INTO ep_home_ecosystem_rings (radius_pct, angle_offset_deg, sort_order)
SELECT radius_pct, angle_offset_deg, sort_order FROM (
  SELECT 19.0957 radius_pct, 0 angle_offset_deg, 1 sort_order
  UNION ALL SELECT 30.8263, 30.96, 2
  UNION ALL SELECT 42.0820, 36.52, 3
) AS seed
WHERE @ep_eco_done = 0;

SET @ep_eco_nodes_done := (SELECT COUNT(*) FROM ep_home_ecosystem_nodes);

INSERT INTO ep_home_ecosystem_nodes (ring_id, icon, label, sort_order)
SELECT r.id, n.icon, n.label, n.sort_order
FROM ep_home_ecosystem_rings r
JOIN (
  SELECT 1 ring_sort, 'users' icon, 'Students' label, 1 sort_order
  UNION ALL SELECT 1, 'clipboard-check', 'Digital Attendance', 2
  UNION ALL SELECT 1, 'banknote', 'Fee Collection', 3
  UNION ALL SELECT 1, 'graduation-cap', 'Exams', 4
  UNION ALL SELECT 1, 'award', 'Results', 5
  UNION ALL SELECT 1, 'calendar-clock', 'Timetable', 6
  UNION ALL SELECT 2, 'bot', 'AI Assistant', 1
  UNION ALL SELECT 2, 'smartphone', 'Parent App', 2
  UNION ALL SELECT 2, 'laptop', 'Teacher App', 3
  UNION ALL SELECT 2, 'message-circle', 'WhatsApp SMS', 4
  UNION ALL SELECT 2, 'user-check', 'Admissions', 5
  UNION ALL SELECT 2, 'book-open', 'LMS', 6
  UNION ALL SELECT 3, 'layers', 'Multi-Campus', 1
  UNION ALL SELECT 3, 'headset', '24/7 Support', 2
  UNION ALL SELECT 3, 'landmark', 'Bank Integration', 3
  UNION ALL SELECT 3, 'library', 'Library', 4
  UNION ALL SELECT 3, 'bed-double', 'Hostel', 5
) AS n ON n.ring_sort = r.sort_order
WHERE @ep_eco_nodes_done = 0;

-- --------------------------------------------------------------------
-- 4. Seed: Why-Choose + Mobile-Perks icon cards
-- --------------------------------------------------------------------
--
-- Two cards interpolate a live value today (the "Real Support" hours and
-- the "Proven at Scale" client count). That stays true after this: their
-- body_text carries the literal tokens {hours} and {total_clients}, and
-- ep_get_home_icon_cards() substitutes them at render time. Editing the
-- surrounding wording in the admin keeps the live number live; typing
-- over the token itself turns that card back into plain static text,
-- which is a reasonable admin choice, not a bug.

SET @ep_cards_done := (SELECT COUNT(*) FROM ep_home_icon_cards);

INSERT INTO ep_home_icon_cards (section_key, icon, title, body_text, sort_order, is_active)
SELECT section_key, icon, title, body_text, sort_order, 1 FROM (
  SELECT 'why_choose' section_key, 'lock' icon, 'Secure Access' title,
    'Role-based permissions decide who can see fees, results and records, over encrypted connections.' body_text, 1 sort_order
  UNION ALL SELECT 'why_choose', 'zap', 'Quick to Use',
    'Cloud-hosted and built to stay responsive when the fee counter is busy.', 2
  UNION ALL SELECT 'why_choose', 'headphones', 'Real Support',
    'Guided onboarding, and a help desk {hours}.', 3
  UNION ALL SELECT 'why_choose', 'layers', 'Multi-campus',
    'Manage branches, roles, and reporting from one dashboard.', 4
  UNION ALL SELECT 'why_choose', 'smartphone', 'Mobile-first',
    'Android apps for parents and teachers, with live alerts and results.', 5
  UNION ALL SELECT 'why_choose', 'puzzle', 'Easy Integrations',
    'Connect with Google, Zoom, payment gateways, and more.', 6
  UNION ALL SELECT 'why_choose', 'globe', 'Cloud Anywhere',
    'Access your ERP securely from any device, anywhere.', 7
  UNION ALL SELECT 'why_choose', 'trending-up', 'Scalable Plans',
    'Grow from 100 to 10,000+ students without switching tools.', 8
  UNION ALL SELECT 'why_choose', 'award', 'Proven at Scale',
    'In daily use at {total_clients} institutions across Pakistan.', 9
  UNION ALL SELECT 'mobile_perks', 'bell-ring', 'Push Notifications',
    'Instant alerts for fees, homework, results, events, and emergency announcements.', 1
  UNION ALL SELECT 'mobile_perks', 'bar-chart-3', 'Real-time Analytics',
    'Live attendance, fee status, and performance insights on your phone.', 2
  UNION ALL SELECT 'mobile_perks', 'message-circle', 'Two-way Communication',
    'Chat with teachers, receive diary updates, and share feedback securely.', 3
  UNION ALL SELECT 'mobile_perks', 'shield-check', 'Secure & Synced',
    'Bank-level security synced with your EduPortal ERP in real time.', 4
  UNION ALL SELECT 'mobile_perks', 'video', 'Online Lectures',
    'Access video lectures, study material, and date sheets on the go.', 5
  UNION ALL SELECT 'mobile_perks', 'wallet', 'Fee & Results',
    'View fee history, download vouchers, and check exam results instantly.', 6
) AS seed
WHERE @ep_cards_done = 0;
