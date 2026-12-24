<?php
/**
 * Content for the module pages that come from the EduPortal Product Booklet.
 *
 * Each key is the page script (also its entry in ep_feature_pages()). The
 * pages themselves are one-line stubs that call ep_render_booklet_page(); the
 * layout lives in includes/partials/booklet-page.php. Copy is limited to what
 * the booklet states.
 *
 * @return array<string, array<string, mixed>>
 */
function ep_booklet_pages(): array
{
    return [

    'ai-suite.php' => [
        'slug' => 'ai-suite',
        'name' => 'AI Suite',
        'icon' => 'sparkles',
        'metaTitle' => 'AI for Schools — Role-Based AI Suite for School ERP | EduPortal',
        'metaDesc' => 'Role-based AI for CEOs, principals, coordinators, teachers and parents: fee recovery, dropout risk, admissions forecasting, AI reports and smart data import in EduPortal.',
        'h1' => 'AI Suite — Role-Based AI for Every Level of Your School',
        'lead' => 'EduPortal puts AI inside the daily workflow: a dedicated AI view for each role, from the CEO to the parent, plus tools for fee recovery, dropout risk, admissions forecasting, reports and data import.',
        'overview' => [
            ['What is the EduPortal AI Suite?', 'A set of AI capabilities built into the EduPortal school ERP. Each role — CEO, Head Office, Principal, Coordinator, Teacher and Parent — gets AI assistance tuned to the decisions that role makes.'],
            ['Why does it matter?', 'Leaders spend less time assembling reports and chasing numbers, and more time acting on them. Early warnings on fees, dropouts and admissions let schools respond before a problem grows.'],
            ['How does it work?', 'The AI works on the data already in EduPortal — fees, attendance, admissions, results — so there is nothing separate to maintain. Insights appear in the dashboards and apps your team already uses.'],
            ['Who is it for?', 'Single-campus schools and multi-campus groups alike. Directors can use the Directors\' AI Centre, while principals, coordinators, teachers and parents see the AI that fits their role.'],
        ],
        'benefits' => [
            ['user-check', 'An AI for every role', 'CEO AI, Head Office AI, Principal AI, Coordinator AI, Teacher AI and Parent AI — each focused on what that person needs to decide.'],
            ['building-2', 'Directors\' AI Centre', 'A single place for directors and owners to see AI-driven insight across the institution.'],
            ['wallet', 'Faster fee recovery', 'AI fee recovery helps teams prioritise follow-ups on outstanding fees instead of working through long defaulter lists by hand.'],
            ['trending-down', 'Early dropout warning', 'Dropout risk analysis flags students who may be at risk of leaving so staff can step in sooner.'],
            ['line-chart', 'Admissions forecasting', 'Forecast admissions so enrolment targets and planning are based on data, not guesswork.'],
            ['file-bar-chart', 'Reports written for you', 'AI DPPR, AI Monthly Report and AI Growth Reports turn raw numbers into readable summaries.'],
            ['upload', 'Smart data import', 'AI Smart Import and Arrears Import reduce the manual effort of loading student and arrears data.'],
            ['scan-face', 'Facial-recognition attendance', 'AI attendance uses face recognition to mark attendance quickly and accurately.'],
        ],
        'capabilities' => [
            ['crown', 'CEO AI', 'Institution-wide AI insight for the person at the top.'],
            ['landmark', 'Head Office AI', 'Cross-campus AI support for head-office teams.'],
            ['graduation-cap', 'Principal AI', 'Campus-level AI for principals.'],
            ['clipboard-list', 'Coordinator AI', 'AI support for academic coordinators.'],
            ['book-open', 'Teacher AI', 'AI help for teachers in the classroom workflow.'],
            ['heart-handshake', 'Parent AI', 'AI assistance for parents through the parent experience.'],
            ['layout-dashboard', 'Directors\' AI Centre', 'One AI hub for directors.'],
            ['banknote', 'AI Fee Recovery', 'Smarter follow-up on outstanding fees.'],
            ['user-minus', 'Dropout Risk', 'Identify students at risk of dropping out.'],
            ['users', 'Admissions Forecasting', 'Forecast incoming admissions.'],
            ['file-text', 'AI DPPR', 'AI-generated progress reporting.'],
            ['calendar-range', 'AI Monthly Report', 'Monthly summaries generated automatically.'],
            ['sprout', 'AI Growth Reports', 'Student growth reporting powered by AI.'],
            ['file-up', 'AI Smart Import', 'Intelligent import of existing data.'],
            ['receipt', 'AI Arrears Import', 'Bring arrears data in with less manual work.'],
            ['scan-face', 'AI Attendance (facial)', 'Face-recognition attendance marking.'],
            ['heart-pulse', 'Data Health Checker', 'Find and fix gaps and errors in your data.'],
            ['message-circle', 'WhatsApp AI Assistant', 'An AI assistant on WhatsApp for parent communication.'],
        ],
        'faqs' => [
            ['Which roles get their own AI?', 'CEO, Head Office, Principal, Coordinator, Teacher and Parent each have a dedicated AI, and directors also have the Directors\' AI Centre.'],
            ['Does the AI work on our own school data?', 'Yes. It works on the data already held in EduPortal, such as fees, attendance and admissions, so there is no separate system to feed.'],
            ['Can AI help us recover outstanding fees?', 'EduPortal includes AI fee recovery to help staff follow up on outstanding fees more effectively.'],
            ['Does EduPortal support facial-recognition attendance?', 'Yes. AI attendance with facial recognition is part of the platform.'],
            ['What is the Data Health Checker?', 'A tool that reviews your data for problems so reports and AI insights are built on clean records.'],
            ['How do we see it in action?', 'Book a free demo and we will walk through the AI features for your school\'s roles.'],
        ],
        'related' => ['fee-management.php', 'attendance-management.php', 'whatsapp-communication.php'],
    ],

    'kuick-pay.php' => [
        'slug' => 'kuick-pay',
        'name' => 'Kuick Pay Online Fee Payment',
        'icon' => 'credit-card',
        'metaTitle' => 'Online Fee Payment for Schools — Kuick Pay | EduPortal',
        'metaDesc' => 'Let parents pay school fees online. EduPortal integrates Kuick Pay with fee management so payments are recorded against the right student automatically.',
        'h1' => 'Kuick Pay — Online Fee Collection Built Into EduPortal',
        'lead' => 'Collect school fees online through the Kuick Pay integration, with payments flowing straight into EduPortal fee management.',
        'overview' => [
            ['What is Kuick Pay in EduPortal?', 'Kuick Pay is the online payment option integrated with EduPortal\'s fee management, so families can pay fees online.'],
            ['Why use online fee payment?', 'Fewer queues and cash handling at the office, and less manual reconciliation of who has paid.'],
            ['How does it work?', 'Fees are generated in EduPortal; payment through Kuick Pay is connected to the fee records so the school does not have to match payments by hand.'],
            ['Who uses it?', 'Accounts and fee staff on the school side, and parents who want a convenient way to pay.'],
        ],
        'benefits' => [
            ['credit-card', 'Online payment for parents', 'Parents can pay fees online instead of visiting the school or a bank.'],
            ['refresh-cw', 'Connected to fee records', 'Payments tie back to the fee management module, reducing manual entry.'],
            ['clock', 'Less cash handling', 'Online collection reduces the volume of cash and queues at the fee counter.'],
            ['bar-chart-3', 'Clear recovery view', 'Fee reports and dashboards reflect what has been collected and what is outstanding.'],
        ],
        'capabilities' => [
            ['wallet', 'Online fee payments', 'Pay fees online through Kuick Pay.'],
            ['receipt', 'Fee management link', 'Works with EduPortal fee vouchers and records.'],
            ['bell', 'Parent communication', 'Combine with parent app, SMS and WhatsApp reminders.'],
            ['file-spreadsheet', 'Reports & export', 'Review collections with PDF and Excel export.'],
        ],
        'faqs' => [
            ['Does EduPortal support online fee payment?', 'Yes. Kuick Pay is integrated for online fee collection.'],
            ['Is it connected to fee management?', 'Yes. It is part of the fee management workflow, so the school does not run a separate system.'],
            ['How do I get it set up?', 'Contact us or book a demo and our team will explain how to enable it for your school.'],
        ],
        'related' => ['fee-management.php', 'accounting-management.php', 'parent-mobile-app.php'],
    ],

    'executive-app.php' => [
        'slug' => 'executive-app',
        'name' => 'Executive App',
        'icon' => 'smartphone',
        'metaTitle' => 'Executive App for School Owners & Directors | EduPortal',
        'metaDesc' => 'Monitor your school group from your phone. The EduPortal Executive App gives owners and directors live visibility, and the Executive App API extends it.',
        'h1' => 'Executive App — Your Whole Institution in Your Pocket',
        'lead' => 'A mobile app for owners and directors to keep an eye on the institution wherever they are, with an Executive App API for custom integrations.',
        'overview' => [
            ['What is the Executive App?', 'One of EduPortal\'s mobile apps, alongside Teachers Connect and the Parent App, designed for owners and directors.'],
            ['Why do leaders need it?', 'Decisions do not wait for the office. A mobile view keeps leadership informed between meetings and visits.'],
            ['What about the API?', 'The Executive App API makes executive data available for integration with other tools.'],
            ['Who is it for?', 'Owners, directors and senior leadership of single schools and multi-campus groups.'],
        ],
        'benefits' => [
            ['smartphone', 'Always available', 'Check the institution from your phone.'],
            ['layout-dashboard', 'Leadership focus', 'Built for owners and directors, not daily office tasks.'],
            ['plug', 'Executive App API', 'Extend executive data to other tools through the API.'],
            ['building-2', 'Works across campuses', 'Pairs with EduPortal multi-campus management.'],
        ],
        'capabilities' => [
            ['smartphone', 'Executive App', 'Mobile access for leadership.'],
            ['code', 'Executive App API', 'API access to executive-level data.'],
            ['sparkles', 'Directors\' AI Centre', 'AI insight for directors.'],
            ['bar-chart-3', 'Dashboards', 'Leadership dashboards and reports.'],
        ],
        'faqs' => [
            ['What mobile apps does EduPortal have?', 'Teachers Connect, the Parent App and the Executive App.'],
            ['Is there an API for the Executive App?', 'Yes, EduPortal offers an Executive App API.'],
            ['Can I see it before buying?', 'Yes — book a demo and we will show you the app.'],
        ],
        'related' => ['multi-campus-management.php', 'parent-mobile-app.php', 'teacher-mobile-app.php'],
    ],

    'staff-appraisal.php' => [
        'slug' => 'staff-appraisal',
        'name' => 'Staff Appraisal',
        'icon' => 'award',
        'metaTitle' => 'Staff Appraisal & HR Performance Management | EduPortal',
        'metaDesc' => 'Run staff appraisals inside EduPortal HR & payroll: structured performance reviews for teachers and staff, connected to your HR records.',
        'h1' => 'Staff Appraisal — Performance Reviews Inside HR & Payroll',
        'lead' => 'Staff Appraisal is part of EduPortal\'s HR and payroll module, so performance reviews live next to staff records instead of in separate files.',
        'overview' => [
            ['What is Staff Appraisal?', 'A feature of the HR and payroll module for reviewing staff performance in a structured, recorded way.'],
            ['Why use it?', 'Consistent appraisals support fair decisions and give staff clear feedback.'],
            ['How does it work?', 'Appraisals are kept with each employee\'s HR record, alongside payroll and other staff data.'],
            ['Who uses it?', 'School owners, principals and HR teams.'],
        ],
        'benefits' => [
            ['award', 'Structured reviews', 'A consistent way to review performance across staff.'],
            ['folder-open', 'One staff record', 'Appraisal sits with HR and payroll data.'],
            ['shield-check', 'Role-based access', 'Permissions control who sees what.'],
            ['file-text', 'Reports & export', 'Export to PDF or Excel when needed.'],
        ],
        'capabilities' => [
            ['award', 'Staff Appraisal', 'Performance reviews for staff.'],
            ['users', 'HR records', 'Employee records in one place.'],
            ['banknote', 'Payroll', 'Connected to payroll management.'],
            ['lock', 'Permissions', 'Role-based and campus-based access.'],
        ],
        'faqs' => [
            ['Where does Staff Appraisal fit?', 'It is part of the HR and payroll module.'],
            ['Can we control who sees appraisals?', 'Yes, EduPortal uses role and campus permissions.'],
            ['Can we try it?', 'Book a demo and we will walk through it.'],
        ],
        'related' => ['payroll-management.php', 'multi-campus-management.php', 'customization-options.php'],
    ],

    'open-api.php' => [
        'slug' => 'open-api',
        'name' => 'Open API & Integrations',
        'icon' => 'plug',
        'metaTitle' => 'School ERP Open API, Webhooks & Data Export | EduPortal',
        'metaDesc' => 'EduPortal offers an Open API, webhooks, full data export, migration support and integrations with Kuick Pay, WhatsApp Business and biometric devices.',
        'h1' => 'Open API & Integrations — Your Data, Your Systems',
        'lead' => 'EduPortal connects with the tools around your school: an Open API, webhooks, full data export, migration, backup and restore, and integrations such as Kuick Pay, WhatsApp Business and biometric devices.',
        'overview' => [
            ['What does EduPortal integrate with?', 'Kuick Pay for online payments, WhatsApp Business for messaging and biometric devices for attendance, plus an Open API and webhooks for your own systems.'],
            ['Can we get our data out?', 'Yes. Full data export, backup and restore are part of the platform, with PDF and Excel export across reports.'],
            ['What about moving from another system?', 'Migration support helps bring existing data into EduPortal.'],
            ['Is data kept separate?', 'Access isolation keeps each school\'s data separate.'],
        ],
        'benefits' => [
            ['code', 'Open API', 'Build your own tools on top of EduPortal data.'],
            ['webhook', 'Webhooks', 'Get notified when things happen in EduPortal.'],
            ['download', 'Full data export', 'Your data stays yours.'],
            ['database-backup', 'Backup & restore', 'Protect and recover your data.'],
            ['truck', 'Migration', 'Move from your current system with help.'],
            ['fingerprint', 'Biometric devices', 'Connect attendance devices.'],
        ],
        'capabilities' => [
            ['code', 'Open API', 'Programmatic access to your data.'],
            ['webhook', 'Webhooks', 'Event notifications to your endpoints.'],
            ['download', 'Full export', 'Complete data export.'],
            ['truck', 'Migration', 'Data migration assistance.'],
            ['database-backup', 'Backup & restore', 'Protect your records.'],
            ['shield', 'Access isolation', 'Separate data per institution.'],
            ['credit-card', 'Kuick Pay', 'Online fee payments.'],
            ['message-circle', 'WhatsApp Business', 'Official WhatsApp messaging.'],
            ['fingerprint', 'Biometric devices', 'Device-based attendance.'],
        ],
        'faqs' => [
            ['Does EduPortal have an API?', 'Yes, an Open API and webhooks are available.'],
            ['Can we export all our data?', 'Yes, full data export is supported.'],
            ['Do you help with migration?', 'Yes, migration support is part of onboarding.'],
            ['Which integrations exist?', 'Kuick Pay, WhatsApp Business and biometric devices.'],
        ],
        'related' => ['whatsapp-communication.php', 'attendance-management.php', 'fee-management.php'],
    ],

    'security-backups.php' => [
        'slug' => 'security',
        'name' => 'Security, Audit Logs & Backups',
        'icon' => 'shield-check',
        'metaTitle' => 'School ERP Security — Audit Logs & Daily Backups | EduPortal',
        'metaDesc' => 'Role and campus permissions, audit logs, daily backups and access isolation keep school data safe and accountable in EduPortal.',
        'h1' => 'Security, Audit Logs & Daily Backups',
        'lead' => 'School data is sensitive. EduPortal controls access by role and campus, records activity in audit logs, backs data up daily and isolates each institution.',
        'overview' => [
            ['How is access controlled?', 'Role-based and campus-based permissions decide who can see and do what.'],
            ['Is activity tracked?', 'Audit logs record actions so there is accountability.'],
            ['What about backups?', 'Daily backups, plus backup and restore, protect against data loss.'],
            ['Is our data separate from others?', 'Yes, access isolation keeps each institution\'s data separate.'],
        ],
        'benefits' => [
            ['lock', 'Role & campus permissions', 'Give each person only the access they need.'],
            ['scroll-text', 'Audit logs', 'See who did what.'],
            ['database-backup', 'Daily backups', 'Data is backed up every day.'],
            ['shield', 'Access isolation', 'Your data is separated from other schools.'],
        ],
        'capabilities' => [
            ['lock', 'Permissions', 'By role and by campus.'],
            ['scroll-text', 'Audit logs', 'Activity records.'],
            ['database-backup', 'Daily backups', 'Automatic daily backups.'],
            ['rotate-ccw', 'Backup & restore', 'Recover when needed.'],
            ['shield', 'Access isolation', 'Per-institution separation.'],
            ['download', 'Data export', 'Take your data with you.'],
        ],
        'faqs' => [
            ['Are backups automatic?', 'Yes, EduPortal takes daily backups.'],
            ['Can we limit staff access?', 'Yes, with role and campus permissions.'],
            ['Do you keep audit logs?', 'Yes.'],
        ],
        'related' => ['customization-options.php', 'multi-campus-management.php', 'customer-support.php'],
    ],

    'onboarding-training.php' => [
        'slug' => 'onboarding',
        'name' => 'Onboarding & Training',
        'icon' => 'rocket',
        'metaTitle' => 'School ERP Onboarding, Training & Support | EduPortal',
        'metaDesc' => 'SOP-based onboarding, role-based training and ticketed support help your school go from demo to go-live with EduPortal.',
        'h1' => 'Onboarding & Training — From Demo to Go-Live',
        'lead' => 'Software succeeds when people use it. EduPortal combines a user-friendly system with SOP-based onboarding, role-based training and ticketed support.',
        'overview' => [
            ['What decides success?', 'Two things: a system that is easy for staff to use, and onboarding that follows clear standard operating procedures.'],
            ['Is training role-based?', 'Yes. Teachers, accounts staff, principals and owners are trained for what they do.'],
            ['How is support handled?', 'Ticketed support keeps requests tracked until they are resolved.'],
            ['What size schools do you work with?', 'Small, medium and enterprise institutions, including multi-campus groups.'],
        ],
        'benefits' => [
            ['route', 'Structured onboarding', 'A defined path from demo to go-live.'],
            ['users', 'Role-based training', 'Training matched to each role.'],
            ['life-buoy', 'Ticketed support', 'Requests are tracked.'],
            ['smile', 'User-friendly', 'Designed so staff adopt it quickly.'],
        ],
        'capabilities' => [
            ['route', 'Onboarding framework', 'SOP-based onboarding.'],
            ['users', 'Role-based training', 'Per-role sessions.'],
            ['life-buoy', 'Ticketed support', 'Tracked support requests.'],
            ['truck', 'Migration', 'Bring existing data across.'],
        ],
        'faqs' => [
            ['How long does go-live take?', 'It depends on your size and modules; the team will agree a plan with you during the demo.'],
            ['Is training included?', 'Yes, role-based training is part of onboarding.'],
            ['How do we get support?', 'Through ticketed support.'],
        ],
        'related' => ['customer-support.php', 'customization-options.php', 'multi-campus-management.php'],
    ],

    ];
}
