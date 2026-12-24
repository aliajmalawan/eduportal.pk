-- Make the /features.php page editable from the CMS.
--
-- ep_features and ep_feature_categories were created at some point and
-- then never wired to anything: the categories table holds four rows, the
-- features table is empty, and no file in the project reads either of
-- them. The page itself is 23 blocks of hardcoded markup. This connects
-- the two -- the schema was already almost the right shape, so most of
-- this is seeding it with what the page already says.
--
-- Idempotent: the schema changes are guarded on information_schema, and
-- the seed keys on slug, so a second run changes nothing.

SET NAMES utf8mb4;

-- --------------------------------------------------------------------
-- 1. Schema
-- --------------------------------------------------------------------

-- The section label above each category heading ("Core Modules").
SET @sql := (SELECT IF(COUNT(*) = 0,
  'ALTER TABLE ep_feature_categories ADD COLUMN label VARCHAR(80) NULL AFTER slug',
  'DO 0') FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ep_feature_categories' AND COLUMN_NAME = 'label');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- The CSS transform on the four images that are crops of one composite dashboard.
SET @sql := (SELECT IF(COUNT(*) = 0,
  'ALTER TABLE ep_features ADD COLUMN hero_crop VARCHAR(255) NULL AFTER hero_alt',
  'DO 0') FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ep_features' AND COLUMN_NAME = 'hero_crop');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- Intrinsic size, so the browser reserves the box before the image lands.
SET @sql := (SELECT IF(COUNT(*) = 0,
  'ALTER TABLE ep_features ADD COLUMN hero_w SMALLINT UNSIGNED NOT NULL DEFAULT 0 AFTER hero_crop',
  'DO 0') FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ep_features' AND COLUMN_NAME = 'hero_w');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := (SELECT IF(COUNT(*) = 0,
  'ALTER TABLE ep_features ADD COLUMN hero_h SMALLINT UNSIGNED NOT NULL DEFAULT 0 AFTER hero_w',
  'DO 0') FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ep_features' AND COLUMN_NAME = 'hero_h');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- Whether the visual spans wider than the column (feat-showcase--wide).
SET @sql := (SELECT IF(COUNT(*) = 0,
  'ALTER TABLE ep_features ADD COLUMN hero_wide TINYINT(1) NOT NULL DEFAULT 0 AFTER hero_h',
  'DO 0') FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ep_features' AND COLUMN_NAME = 'hero_wide');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- The wording of the first learn-more link -- it is not always "Explore feature".
SET @sql := (SELECT IF(COUNT(*) = 0,
  'ALTER TABLE ep_features ADD COLUMN cta_label VARCHAR(120) NULL AFTER page_url',
  'DO 0') FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ep_features' AND COLUMN_NAME = 'cta_label');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- Four blocks carry a second link.
SET @sql := (SELECT IF(COUNT(*) = 0,
  'ALTER TABLE ep_features ADD COLUMN cta2_label VARCHAR(120) NULL AFTER cta_label',
  'DO 0') FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ep_features' AND COLUMN_NAME = 'cta2_label');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := (SELECT IF(COUNT(*) = 0,
  'ALTER TABLE ep_features ADD COLUMN cta2_url VARCHAR(255) NULL AFTER cta2_label',
  'DO 0') FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ep_features' AND COLUMN_NAME = 'cta2_url');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- The page uses three colours the enum did not have.
ALTER TABLE ep_features MODIFY COLUMN visual_style
  ENUM('image','blue','green','purple','indigo','amber','rose','coral','orange','teal')
  NOT NULL DEFAULT 'image';

-- --------------------------------------------------------------------
-- 2. Categories
--
-- The four rows already in this table were seeded from an older plan and
-- do not match the page: 'operations' has never appeared on it and
-- 'premium' is missing. The three that do match are retitled to the
-- page's own wording, 'premium' is added, and 'operations' is switched
-- off rather than deleted -- nothing points at it, but a delete is not
-- reversible and an inactive row costs nothing.
-- --------------------------------------------------------------------

INSERT INTO ep_feature_categories (slug, label, title, description, sort_order, is_active)
VALUES ('key-features', 'Core Modules', 'Academics & Daily Operations', 'The modules a school runs on every day — student records, attendance, fees, exams, timetables, lesson plans, library, transport, hostel and canteen.', 1, 1)
ON DUPLICATE KEY UPDATE label = VALUES(label), title = VALUES(title),
  description = VALUES(description), sort_order = VALUES(sort_order), is_active = 1;

INSERT INTO ep_feature_categories (slug, label, title, description, sort_order, is_active)
VALUES ('communication', 'Stay Connected', 'Communication & Engagement', 'Reach parents and staff instantly — mobile apps, messaging, and branded documents that strengthen trust with your school community.', 2, 1)
ON DUPLICATE KEY UPDATE label = VALUES(label), title = VALUES(title),
  description = VALUES(description), sort_order = VALUES(sort_order), is_active = 1;

INSERT INTO ep_feature_categories (slug, label, title, description, sort_order, is_active)
VALUES ('finance', 'Back Office', 'Finance & Administration', 'Full visibility into school finances, payroll, inventory, and multi-branch operations — built for owners and accountants.', 3, 1)
ON DUPLICATE KEY UPDATE label = VALUES(label), title = VALUES(title),
  description = VALUES(description), sort_order = VALUES(sort_order), is_active = 1;

INSERT INTO ep_feature_categories (slug, label, title, description, sort_order, is_active)
VALUES ('premium', 'Enterprise', 'Premium Support & Customization', 'White-glove onboarding and tailored workflows for schools that need more than out-of-the-box software.', 4, 1)
ON DUPLICATE KEY UPDATE label = VALUES(label), title = VALUES(title),
  description = VALUES(description), sort_order = VALUES(sort_order), is_active = 1;

UPDATE ep_feature_categories SET is_active = 0
 WHERE slug = 'operations' AND NOT EXISTS (
   SELECT 1 FROM (SELECT * FROM ep_features) f
    WHERE f.category_id = ep_feature_categories.id);

-- --------------------------------------------------------------------
-- 3. The 23 blocks, read off the page itself
-- --------------------------------------------------------------------

-- Academics & Daily Operations
INSERT INTO ep_features
  (category_id, slug, title, tagline, description, icon, hero_image, hero_alt,
   hero_crop, hero_w, hero_h, hero_wide, visual_style, layout_align, page_url, cta_label,
   cta2_label, cta2_url, show_on_features_page, sort_order, status, published_at)
SELECT c.id, 'student-information-profile-management', 'Student Information & Profile Management', '', 'Maintain complete digital student records — admission details, guardians, medical notes, documents, and class history in one searchable profile. Principals and admins get instant visibility across every section without digging through paper files.', 'sparkles', 'assets/dashboard.png', 'EduPortal student records and school dashboard',
       '', 1536, 1024, 1, 'image', 'left', 'student-information-system.php', 'Explore feature',
       'Online admissions', 'online-admissions.php', 1, 1, 'published', NOW()
  FROM ep_feature_categories c WHERE c.slug = 'key-features'
ON DUPLICATE KEY UPDATE slug = ep_features.slug;

INSERT INTO ep_features
  (category_id, slug, title, tagline, description, icon, hero_image, hero_alt,
   hero_crop, hero_w, hero_h, hero_wide, visual_style, layout_align, page_url, cta_label,
   cta2_label, cta2_url, show_on_features_page, sort_order, status, published_at)
SELECT c.id, 'digital-attendance-face-recognition-qr', 'Digital Attendance — Face Recognition & QR', '', 'AI-based face recognition machine with <strong>1-second scanning</strong> — auto-syncs from software photos, no manual student registration on device. Works for students &amp; staff. Or choose affordable <strong>QR card scanning</strong> on ID cards auto-printed from EduPortal. Manual &amp; app marking also included.', 'sparkles', 'assets/dashboard.png', 'EduPortal class attendance heatmap showing attendance per section across the week',
       'transform: translate(-33%, -183%) scale(2.8);', 1536, 1024, 0, 'image', 'right', 'attendance-management.php', 'Explore digital attendance',
       '', '', 1, 2, 'published', NOW()
  FROM ep_feature_categories c WHERE c.slug = 'key-features'
ON DUPLICATE KEY UPDATE slug = ep_features.slug;

INSERT INTO ep_features
  (category_id, slug, title, tagline, description, icon, hero_image, hero_alt,
   hero_crop, hero_w, hero_h, hero_wide, visual_style, layout_align, page_url, cta_label,
   cta2_label, cta2_url, show_on_features_page, sort_order, status, published_at)
SELECT c.id, 'fee-management-automated-fee-vouchers', 'Fee Management & Automated Fee Vouchers', '', 'Define fee structures, concessions, and installments per class. Generate printable or digital fee vouchers in bulk, track collections, defaulters, and send payment reminders via SMS or app — reducing front-desk workload.', 'sparkles', 'assets/dashboard.png', 'EduPortal fee collection and outstanding receivables panel',
       'transform: translate(-18.18%, 0%) scale(2.2);', 1536, 1024, 0, 'image', 'left', 'fee-management.php', 'Explore feature',
       '', '', 1, 3, 'published', NOW()
  FROM ep_feature_categories c WHERE c.slug = 'key-features'
ON DUPLICATE KEY UPDATE slug = ep_features.slug;

INSERT INTO ep_features
  (category_id, slug, title, tagline, description, icon, hero_image, hero_alt,
   hero_crop, hero_w, hero_h, hero_wide, visual_style, layout_align, page_url, cta_label,
   cta2_label, cta2_url, show_on_features_page, sort_order, status, published_at)
SELECT c.id, 'exams-results-report-cards', 'Exams Results & Report Cards', '', 'Configure exam types, grading scales, and subject-wise marks entry. Publish results securely to the parent portal and print professional report cards with school branding — ready for board compliance and parent meetings.', 'award', '', '',
       '', 0, 0, 0, 'purple', 'right', 'examination-management.php', 'Explore feature',
       '', '', 1, 4, 'published', NOW()
  FROM ep_feature_categories c WHERE c.slug = 'key-features'
ON DUPLICATE KEY UPDATE slug = ep_features.slug;

INSERT INTO ep_features
  (category_id, slug, title, tagline, description, icon, hero_image, hero_alt,
   hero_crop, hero_w, hero_h, hero_wide, visual_style, layout_align, page_url, cta_label,
   cta2_label, cta2_url, show_on_features_page, sort_order, status, published_at)
SELECT c.id, 'timetable-academic-planning', 'AI TimeTable & Academic Planning', '', 'Build clash-free timetables for teachers, rooms, and sections with drag-and-drop simplicity. Share live schedules with staff and students so substitutions and period changes stay coordinated across the campus.', 'calendar-days', '', '',
       '', 0, 0, 0, 'indigo', 'left', 'timetable-management.php', 'Explore feature',
       '', '', 1, 5, 'published', NOW()
  FROM ep_feature_categories c WHERE c.slug = 'key-features'
ON DUPLICATE KEY UPDATE slug = ep_features.slug;

INSERT INTO ep_features
  (category_id, slug, title, tagline, description, icon, hero_image, hero_alt,
   hero_crop, hero_w, hero_h, hero_wide, visual_style, layout_align, page_url, cta_label,
   cta2_label, cta2_url, show_on_features_page, sort_order, status, published_at)
SELECT c.id, 'daily-lesson-plans-syllabus-tracking', 'Daily Lesson Plans & Syllabus Tracking', '', 'Teachers log daily lesson plans aligned to your syllabus coverage targets. Academic coordinators monitor progress by subject and class, ensuring curriculum completion before board exams and inspections.', 'book-open', '', '',
       '', 0, 0, 0, 'teal', 'right', 'lesson-plans-syllabus.php', 'Explore feature',
       'LMS module', 'lms-management.php', 1, 6, 'published', NOW()
  FROM ep_feature_categories c WHERE c.slug = 'key-features'
ON DUPLICATE KEY UPDATE slug = ep_features.slug;

INSERT INTO ep_features
  (category_id, slug, title, tagline, description, icon, hero_image, hero_alt,
   hero_crop, hero_w, hero_h, hero_wide, visual_style, layout_align, page_url, cta_label,
   cta2_label, cta2_url, show_on_features_page, sort_order, status, published_at)
SELECT c.id, 'library-book-issuance-system', 'Library & Book Issuance System', '', 'Catalog books, manage ISBNs, and track issuance and returns per student or staff member. Overdue reminders and fine calculations keep your library organized without manual registers.', 'library', '', '',
       '', 0, 0, 0, 'amber', 'left', 'library-management.php', 'Explore feature',
       '', '', 1, 7, 'published', NOW()
  FROM ep_feature_categories c WHERE c.slug = 'key-features'
ON DUPLICATE KEY UPDATE slug = ep_features.slug;

INSERT INTO ep_features
  (category_id, slug, title, tagline, description, icon, hero_image, hero_alt,
   hero_crop, hero_w, hero_h, hero_wide, visual_style, layout_align, page_url, cta_label,
   cta2_label, cta2_url, show_on_features_page, sort_order, status, published_at)
SELECT c.id, 'transport-route-management', 'Transport & Route Management', '', 'Assign students to routes and vehicles, manage driver details, and link transport fees to billing. Parents see pickup points and route info in the app — improving safety and communication for daily commutes.', 'bus', '', '',
       '', 0, 0, 0, 'coral', 'right', 'transport-management.php', 'Explore feature',
       '', '', 1, 8, 'published', NOW()
  FROM ep_feature_categories c WHERE c.slug = 'key-features'
ON DUPLICATE KEY UPDATE slug = ep_features.slug;

INSERT INTO ep_features
  (category_id, slug, title, tagline, description, icon, hero_image, hero_alt,
   hero_crop, hero_w, hero_h, hero_wide, visual_style, layout_align, page_url, cta_label,
   cta2_label, cta2_url, show_on_features_page, sort_order, status, published_at)
SELECT c.id, 'hostel-accommodation-management', 'Hostel & Accommodation Management', '', 'Allocate rooms and beds, track boarding students, and manage hostel-specific fees and attendance. Wardens get dashboards for occupancy, leave requests, and discipline notes in residential campuses.', 'home', '', '',
       '', 0, 0, 0, 'purple', 'left', 'hostel-management.php', 'Explore feature',
       '', '', 1, 9, 'published', NOW()
  FROM ep_feature_categories c WHERE c.slug = 'key-features'
ON DUPLICATE KEY UPDATE slug = ep_features.slug;

INSERT INTO ep_features
  (category_id, slug, title, tagline, description, icon, hero_image, hero_alt,
   hero_crop, hero_w, hero_h, hero_wide, visual_style, layout_align, page_url, cta_label,
   cta2_label, cta2_url, show_on_features_page, sort_order, status, published_at)
SELECT c.id, 'canteen-point-of-sale-pos-system', 'Canteen & Point of Sale (POS) System', '', 'Run canteen sales with a fast POS tied to student wallets or cash. Track daily revenue, stock consumption, and popular items — ideal for schools offering prepaid meal accounts or snack counters.', 'shopping-cart', '', '',
       '', 0, 0, 0, 'orange', 'right', 'canteen-pos.php', 'Explore feature',
       '', '', 1, 10, 'published', NOW()
  FROM ep_feature_categories c WHERE c.slug = 'key-features'
ON DUPLICATE KEY UPDATE slug = ep_features.slug;

-- Communication & Engagement
INSERT INTO ep_features
  (category_id, slug, title, tagline, description, icon, hero_image, hero_alt,
   hero_crop, hero_w, hero_h, hero_wide, visual_style, layout_align, page_url, cta_label,
   cta2_label, cta2_url, show_on_features_page, sort_order, status, published_at)
SELECT c.id, 'parents-portal-mobile-app', 'Parents Portal & Mobile App', '', 'Dedicated apps for parents, teachers, and admins — view attendance, fees, results, homework, and school notices on the go. Push notifications keep families engaged without phone calls to the office.', 'sparkles', 'assets/parent-app.jpg', 'EduPortal ParentsConnect mobile app for parents and teachers',
       '', 2452, 4857, 0, 'image', 'left', 'parent-mobile-app.php', 'Explore feature',
       'Teacher app', 'teacher-mobile-app.php', 1, 1, 'published', NOW()
  FROM ep_feature_categories c WHERE c.slug = 'communication'
ON DUPLICATE KEY UPDATE slug = ep_features.slug;

INSERT INTO ep_features
  (category_id, slug, title, tagline, description, icon, hero_image, hero_alt,
   hero_crop, hero_w, hero_h, hero_wide, visual_style, layout_align, page_url, cta_label,
   cta2_label, cta2_url, show_on_features_page, sort_order, status, published_at)
SELECT c.id, 'mobile-sim-messaging', 'Mobile SIM Messaging', '', 'Send bulk SMS for fee reminders, holidays, exam schedules, and emergencies using your school\'s SIM integration. Reach thousands of parents in minutes with delivery logs for accountability.', 'message-square', '', '',
       '', 0, 0, 0, 'green', 'right', 'sms-messaging.php', 'Explore feature',
       '', '', 1, 2, 'published', NOW()
  FROM ep_feature_categories c WHERE c.slug = 'communication'
ON DUPLICATE KEY UPDATE slug = ep_features.slug;

INSERT INTO ep_features
  (category_id, slug, title, tagline, description, icon, hero_image, hero_alt,
   hero_crop, hero_w, hero_h, hero_wide, visual_style, layout_align, page_url, cta_label,
   cta2_label, cta2_url, show_on_features_page, sort_order, status, published_at)
SELECT c.id, 'whatsapp-messaging', 'WhatsApp Messaging', '', 'Deliver notices and alerts on WhatsApp where parents already chat daily. Template-based messages for fee dues, events, and results — SMS not included, so you control channel costs separately.', 'message-circle', '', '',
       '', 0, 0, 0, 'teal', 'left', 'whatsapp-communication.php', 'Explore feature',
       '', '', 1, 3, 'published', NOW()
  FROM ep_feature_categories c WHERE c.slug = 'communication'
ON DUPLICATE KEY UPDATE slug = ep_features.slug;

INSERT INTO ep_features
  (category_id, slug, title, tagline, description, icon, hero_image, hero_alt,
   hero_crop, hero_w, hero_h, hero_wide, visual_style, layout_align, page_url, cta_label,
   cta2_label, cta2_url, show_on_features_page, sort_order, status, published_at)
SELECT c.id, 'id-cards-generation', 'ID Cards Generation', '', 'Auto-design &amp; batch-print student and staff ID cards with <strong>QR codes embedded automatically</strong>. Photos pull from software profiles — cards link directly to QR attendance scanning. Perfect for admission season and budget-friendly digital check-in.', 'id-card', '', '',
       '', 0, 0, 0, 'coral', 'right', 'id-cards-generation.php', 'Explore ID cards',
       'QR attendance', 'attendance-management.php', 1, 4, 'published', NOW()
  FROM ep_feature_categories c WHERE c.slug = 'communication'
ON DUPLICATE KEY UPDATE slug = ep_features.slug;

INSERT INTO ep_features
  (category_id, slug, title, tagline, description, icon, hero_image, hero_alt,
   hero_crop, hero_w, hero_h, hero_wide, visual_style, layout_align, page_url, cta_label,
   cta2_label, cta2_url, show_on_features_page, sort_order, status, published_at)
SELECT c.id, 'customized-certificates', 'Customized Certificates', '', 'Design and print leaving certificates, character certificates, and achievement awards with your logo and layout. Batch generation saves hours during graduation seasons.', 'award', '', '',
       '', 0, 0, 0, 'amber', 'left', 'certificates-id-cards.php', 'Explore certificates',
       '', '', 1, 5, 'published', NOW()
  FROM ep_feature_categories c WHERE c.slug = 'communication'
ON DUPLICATE KEY UPDATE slug = ep_features.slug;

INSERT INTO ep_features
  (category_id, slug, title, tagline, description, icon, hero_image, hero_alt,
   hero_crop, hero_w, hero_h, hero_wide, visual_style, layout_align, page_url, cta_label,
   cta2_label, cta2_url, show_on_features_page, sort_order, status, published_at)
SELECT c.id, 'datasheets-roll-no-slips', 'Datasheets & Roll No. Slips', '', 'Export exam datasheets, seating plans, and roll number slips formatted for board exams and internal assessments. Coordinators print accurate room-wise lists in one click before exam day.', 'file-spreadsheet', '', '',
       '', 0, 0, 0, 'indigo', 'right', 'exam-datasheets.php', 'Explore feature',
       '', '', 1, 6, 'published', NOW()
  FROM ep_feature_categories c WHERE c.slug = 'communication'
ON DUPLICATE KEY UPDATE slug = ep_features.slug;

-- Finance & Administration
INSERT INTO ep_features
  (category_id, slug, title, tagline, description, icon, hero_image, hero_alt,
   hero_crop, hero_w, hero_h, hero_wide, visual_style, layout_align, page_url, cta_label,
   cta2_label, cta2_url, show_on_features_page, sort_order, status, published_at)
SELECT c.id, 'accounts-finance-financial-statements', 'Accounts Finance & Financial Statements', '', 'General ledger, chart of accounts, and automated financial statements — balance sheet, P&amp;L, and cash flow — aligned with how schools report to owners and auditors. No separate accounting software required.', 'landmark', '', '',
       '', 0, 0, 0, 'purple', 'left', 'accounting-management.php', 'Explore feature',
       '', '', 1, 1, 'published', NOW()
  FROM ep_feature_categories c WHERE c.slug = 'finance'
ON DUPLICATE KEY UPDATE slug = ep_features.slug;

INSERT INTO ep_features
  (category_id, slug, title, tagline, description, icon, hero_image, hero_alt,
   hero_crop, hero_w, hero_h, hero_wide, visual_style, layout_align, page_url, cta_label,
   cta2_label, cta2_url, show_on_features_page, sort_order, status, published_at)
SELECT c.id, 'payroll-staff-salary-management', 'Payroll & Staff Salary Management', '', 'Manage staff profiles, salary structures, deductions, and monthly payroll runs. Generate payslips and payment summaries while linking attendance and leave data for accurate compensation.', 'sparkles', 'assets/dashboard.png', 'EduPortal staff productivity panel tracking attendance marking, diary completion and result submission',
       'transform: translate(-81.52%, -180%) scale(2.8);', 1536, 1024, 0, 'image', 'right', 'payroll-management.php', 'Explore feature',
       '', '', 1, 2, 'published', NOW()
  FROM ep_feature_categories c WHERE c.slug = 'finance'
ON DUPLICATE KEY UPDATE slug = ep_features.slug;

INSERT INTO ep_features
  (category_id, slug, title, tagline, description, icon, hero_image, hero_alt,
   hero_crop, hero_w, hero_h, hero_wide, visual_style, layout_align, page_url, cta_label,
   cta2_label, cta2_url, show_on_features_page, sort_order, status, published_at)
SELECT c.id, 'expenses-profit-loss-tracking', 'Expenses Profit & Loss Tracking', '', 'Record daily expenses by category — utilities, maintenance, supplies — and see real-time profit and loss against fee income. School owners make informed budget decisions with clear monthly dashboards.', 'sparkles', 'assets/dashboard.png', 'EduPortal revenue overview chart plotting income and expense against the collection target',
       'transform: translate(-17.47%, -70.48%) scale(2.1);', 1536, 1024, 0, 'image', 'left', 'expenses-profit-loss.php', 'Explore feature',
       '', '', 1, 3, 'published', NOW()
  FROM ep_feature_categories c WHERE c.slug = 'finance'
ON DUPLICATE KEY UPDATE slug = ep_features.slug;

INSERT INTO ep_features
  (category_id, slug, title, tagline, description, icon, hero_image, hero_alt,
   hero_crop, hero_w, hero_h, hero_wide, visual_style, layout_align, page_url, cta_label,
   cta2_label, cta2_url, show_on_features_page, sort_order, status, published_at)
SELECT c.id, 'inventory-stock-management', 'Inventory & Stock Management', '', 'Track uniforms, books, lab supplies, and stationery stock with inward/outward logs. Low-stock alerts and vendor-wise purchase history prevent shortages before the new academic session.', 'package', '', '',
       '', 0, 0, 0, 'blue', 'right', 'inventory-management.php', 'Explore feature',
       '', '', 1, 4, 'published', NOW()
  FROM ep_feature_categories c WHERE c.slug = 'finance'
ON DUPLICATE KEY UPDATE slug = ep_features.slug;

INSERT INTO ep_features
  (category_id, slug, title, tagline, description, icon, hero_image, hero_alt,
   hero_crop, hero_w, hero_h, hero_wide, visual_style, layout_align, page_url, cta_label,
   cta2_label, cta2_url, show_on_features_page, sort_order, status, published_at)
SELECT c.id, 'multi-campus-management', 'Multi-Campus Management', '', 'Operate multiple branches or franchises from a single owner dashboard — consolidated reports, per-campus data isolation, and shared policies. Scale your school group without duplicate systems.', 'building-2', '', '',
       '', 0, 0, 0, 'amber', 'left', 'multi-campus-management.php', 'Explore feature',
       '', '', 1, 5, 'published', NOW()
  FROM ep_feature_categories c WHERE c.slug = 'finance'
ON DUPLICATE KEY UPDATE slug = ep_features.slug;

-- Premium Support & Customization
INSERT INTO ep_features
  (category_id, slug, title, tagline, description, icon, hero_image, hero_alt,
   hero_crop, hero_w, hero_h, hero_wide, visual_style, layout_align, page_url, cta_label,
   cta2_label, cta2_url, show_on_features_page, sort_order, status, published_at)
SELECT c.id, 'dedicated-customer-support', 'Dedicated Customer Support', '', 'Priority support from EduPortal specialists who understand school operations — setup help, training sessions, and fast resolution when exams or fee season cannot wait. Your success team stays with you year-round.', 'headphones', '', '',
       '', 0, 0, 0, 'teal', 'left', 'customer-support.php', 'Explore feature',
       '', '', 1, 1, 'published', NOW()
  FROM ep_feature_categories c WHERE c.slug = 'premium'
ON DUPLICATE KEY UPDATE slug = ep_features.slug;

INSERT INTO ep_features
  (category_id, slug, title, tagline, description, icon, hero_image, hero_alt,
   hero_crop, hero_w, hero_h, hero_wide, visual_style, layout_align, page_url, cta_label,
   cta2_label, cta2_url, show_on_features_page, sort_order, status, published_at)
SELECT c.id, 'customization-options-available', 'Customization Options Available', '', 'Adapt reports, workflows, and fields to match your school\'s unique processes — custom fee heads, report layouts, and role permissions. Schools get flexible configuration without changing core stability.', 'settings-2', '', '',
       '', 0, 0, 0, 'coral', 'right', 'customization-options.php', 'Explore feature',
       '', '', 1, 2, 'published', NOW()
  FROM ep_feature_categories c WHERE c.slug = 'premium'
ON DUPLICATE KEY UPDATE slug = ep_features.slug;

-- --------------------------------------------------------------------
-- 4. The page's own heading and closing panel
-- --------------------------------------------------------------------

INSERT INTO ep_site_settings (setting_key, setting_value, setting_group) VALUES
  ('features_hero_label', 'EduPortal ERP', 'features_page'),
  ('features_hero_title', 'All Features', 'features_page'),
  ('features_hero_text', 'Essential modules every school needs — from admissions to daily operations, built for Pakistani and international campuses.', 'features_page'),
  ('features_cta_label', 'Get Started', 'features_page'),
  ('features_cta_title', 'Find the right plan for your school', 'features_page'),
  ('features_cta_text', 'Book a demo to see EduPortal live on your campus and discover how every module works together.', 'features_page')
ON DUPLICATE KEY UPDATE setting_key = setting_key;
