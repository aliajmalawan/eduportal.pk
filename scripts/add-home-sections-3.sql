-- Homepage CMS, Phase 3: the Parents/Teachers/Students/Executives mobile
-- app screenshot sliders in the "Mobile Apps" section (index.php's
-- $appSliders array). See scripts/add-home-sections.sql and
-- scripts/add-home-sections-2.sql for the same idempotent-seed convention.
--
-- The four role chips themselves (Parents/Teachers/Students/Executives)
-- stay as fixed buttons in index.php -- what is editable here is which
-- slider each one shows (via "roles") and that slider's own ordered list
-- of screenshot slides. Students currently share the Parents slider (no
-- screens of their own yet), which is why there are 3 sliders for 4 role
-- chips -- that mapping is data now (ep_home_app_sliders.roles), not code.
--
-- Existing screenshots are NOT moved or re-encoded by this migration --
-- the seed just points at the files already in assets/parents-app/,
-- assets/teachers-app/ and assets/executives-app/. New uploads through the
-- admin page land in assets/app-slides/ instead (cms_upload_app_slide_image()).

SET NAMES utf8mb4;

-- --------------------------------------------------------------------
-- 1. Schema
-- --------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS ep_home_app_sliders (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  slider_key VARCHAR(40) NOT NULL,
  label VARCHAR(120) NOT NULL,
  roles VARCHAR(100) NOT NULL,
  image_w SMALLINT UNSIGNED NOT NULL DEFAULT 941,
  image_h SMALLINT UNSIGNED NOT NULL DEFAULT 1672,
  sort_order INT NOT NULL DEFAULT 0,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  PRIMARY KEY (id),
  UNIQUE KEY ux_slider_key (slider_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ep_home_app_slides (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  slider_id INT UNSIGNED NOT NULL,
  image_path VARCHAR(255) NOT NULL,
  image_alt VARCHAR(400) NOT NULL DEFAULT '',
  sort_order INT NOT NULL DEFAULT 0,
  PRIMARY KEY (id),
  KEY ix_slide_slider (slider_id, sort_order)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------------------
-- 2. Seed: the 3 sliders (current $appSliders array, index.php)
-- --------------------------------------------------------------------

SET @ep_sliders_done := (SELECT COUNT(*) FROM ep_home_app_sliders);

INSERT INTO ep_home_app_sliders (slider_key, label, roles, image_w, image_h, sort_order, is_active)
SELECT slider_key, label, roles, image_w, image_h, sort_order, 1 FROM (
  SELECT 'parents-app' slider_key, 'Parents app screens' label, 'parents students' roles, 941 image_w, 1672 image_h, 1 sort_order
  UNION ALL SELECT 'teachers-app', 'Teachers app screens', 'teachers', 941, 1672, 2
  UNION ALL SELECT 'executives-app', 'Executives app screens', 'executives', 540, 1200, 3
) AS seed
WHERE @ep_sliders_done = 0;

-- --------------------------------------------------------------------
-- 3. Seed: the slides, pointing at the existing screenshot files
-- --------------------------------------------------------------------

SET @ep_slides_done := (SELECT COUNT(*) FROM ep_home_app_slides);

INSERT INTO ep_home_app_slides (slider_id, image_path, image_alt, sort_order)
SELECT (SELECT id FROM ep_home_app_sliders WHERE slider_key = seed.slider_key), seed.image_path, seed.image_alt, seed.sort_order
FROM (
  SELECT 'parents-app' slider_key, 'assets/parents-app/parents-app-01.webp' image_path, 'Smart dashboard: attendance percentage, fees due and the day’s diary in one view' image_alt, 1 sort_order
  UNION ALL SELECT 'parents-app', 'assets/parents-app/parents-app-02.webp', 'Attendance tracking: a monthly calendar with present, absent, late and holiday counts', 2
  UNION ALL SELECT 'parents-app', 'assets/parents-app/parents-app-03.webp', 'Complaints: a list of the parent’s complaints with their resolved or new status', 3
  UNION ALL SELECT 'parents-app', 'assets/parents-app/parents-app-04.webp', 'Date sheet: the exam schedule with dates, subjects and times', 4
  UNION ALL SELECT 'parents-app', 'assets/parents-app/parents-app-05.webp', 'Daily diary: the day’s homework with a photo of the diary page', 5
  UNION ALL SELECT 'parents-app', 'assets/parents-app/parents-app-06.webp', 'Exam results: subject-wise marks, grades and the term percentage', 6
  UNION ALL SELECT 'parents-app', 'assets/parents-app/parents-app-07.webp', 'Video lectures: recorded lessons by subject and class', 7
  UNION ALL SELECT 'parents-app', 'assets/parents-app/parents-app-08.webp', 'Attendance summary: present, absent, late and holiday totals for the month', 8
  UNION ALL SELECT 'parents-app', 'assets/parents-app/parents-app-09.webp', 'Complaints: each complaint with its status, including one in progress', 9
  UNION ALL SELECT 'parents-app', 'assets/parents-app/parents-app-10.webp', 'First-term date sheet listing each paper by date, subject and time', 10
  UNION ALL SELECT 'parents-app', 'assets/parents-app/parents-app-11.webp', 'Diary entry with the description of the day’s work and the diary photo', 11
  UNION ALL SELECT 'parents-app', 'assets/parents-app/parents-app-12.webp', 'First-term exam results with total and obtained marks', 12

  UNION ALL SELECT 'teachers-app', 'assets/teachers-app/teachers-app-01.webp', 'Teacher dashboard: the next period, academic shortcuts and recent updates', 1
  UNION ALL SELECT 'teachers-app', 'assets/teachers-app/teachers-app-02.webp', 'Timetable: the day’s periods with subject, time, class and period number', 2
  UNION ALL SELECT 'teachers-app', 'assets/teachers-app/teachers-app-03.webp', 'Class diary: homework assigned by subject, with a photo of the diary page', 3
  UNION ALL SELECT 'teachers-app', 'assets/teachers-app/teachers-app-04.webp', 'PTM reminders: a list of parent–teacher meeting notes with dates and classes', 4

  UNION ALL SELECT 'executives-app', 'assets/executives-app/executives-app-01.webp', 'Home screen: Student Analytic and Attendance Intelligence shortcuts, plus today’s attendance, fee collection, new admissions and pending dues at a glance', 1
  UNION ALL SELECT 'executives-app', 'assets/executives-app/executives-app-02.webp', 'School Health Index: student growth, attendance, fee collection and discipline health scores for the school', 2
  UNION ALL SELECT 'executives-app', 'assets/executives-app/executives-app-03.webp', 'Attendance overview: absences, lateness and leave versus last month, with the month’s top-absentee groups', 3
  UNION ALL SELECT 'executives-app', 'assets/executives-app/executives-app-04.webp', 'Performance snapshot: enrolment growth, a trend chart, admissions versus withdrawals, and the admissions funnel from inquiries to interviews', 4
  UNION ALL SELECT 'executives-app', 'assets/executives-app/executives-app-05.webp', 'Notifications: alerts for high absenteeism and a transport route issue, with the time each was raised', 5
) AS seed
WHERE @ep_slides_done = 0;
