<?php
/**
 * The homepage showcase/ecosystem/icon-card sections, as they read with an
 * empty database.
 *
 * ep_get_home_showcase_tabs() / ep_get_home_ecosystem_rings() /
 * ep_get_home_icon_cards() are what index.php actually renders from. This
 * file is what they fall back to when their tables have no rows -- on a
 * deploy where the code has landed but scripts/add-home-sections.sql has
 * not been run yet, the homepage would otherwise lose these sections
 * entirely instead of showing the content it shipped with.
 *
 * It is a safety net, not a second source of truth: once the seed has run,
 * nothing here is read, and edits belong in the CMS (Admin -> Homepage
 * Showcase / Homepage Ecosystem / Homepage Cards).
 */

return [
    'showcase' => [
        [
            'key' => 'dashboard', 'icon' => 'layout-dashboard', 'label' => 'Dashboard',
            'shot' => 'dashboard.webp', 'w' => 1672, 'h' => 941,
            'alt'  => 'The EduPortal dashboard: fee received, receivables, today’s collection, monthly expenses and admission enquiries across the top, an earnings overview chart for the year, and the day’s attendance, challan status and admissions beneath it',
            'title' => 'Everything the office needs, on one screen',
            'text'  => 'Fee received, receivables, today’s collection, expenses, enquiries and commitments along the top. Earnings for the year, the day’s attendance, challan status and net enrolment underneath. The whole school, read in one look.',
            'steps' => [
                ['zoom' => 1.15, 'spot' => [11.0, 14.3, 84.6, 16.2], 'toast' => ['trending-up', 'Fee received +59.9%', 'vs last month · expenses +55%']],
                ['zoom' => 1.15, 'spot' => [11.0, 66.3, 84.6, 31.5], 'toast' => ['users', '1,235 active students', '612 boys · 623 girls · 49% of challans paid']],
            ],
        ],
        [
            'key' => 'admissions', 'icon' => 'user-check', 'label' => 'Admissions',
            'shot' => 'admissions.webp', 'w' => 1672, 'h' => 941,
            'alt'  => 'The Students Analytics Dashboard: total students, boys and girls, struck-off and re-enrolled counts, monthly admissions for the year, gender, age and religion distribution, and withdrawal trends',
            'title' => 'Every admission, counted and charted',
            'text'  => 'Total enrolment, boys and girls, struck-off and re-enrolled, admissions month by month and withdrawal trends across the year — with class-wise reports, admission trends and a blank admission form a click away.',
            'steps' => [
                ['zoom' => 2.6, 'spot' => [11.5, 38.5, 25.5, 29.0], 'toast' => ['bar-chart-3', 'Monthly admissions 2026', 'Jan 167 · Aug 60 · Sep 41']],
            ],
        ],
        [
            'key' => 'attendance', 'icon' => 'clipboard-check', 'label' => 'Digital Attendance',
            'shot' => 'attendance.webp', 'w' => 1672, 'h' => 941,
            'alt'  => 'A face-recognition attendance terminal at the school gate beside the attendance analytics screen: present, on-time, absent, late, leave and unmarked counts for the day, a seven-day average, a thirty-day daily attendance chart and the attendance reports available',
            'title' => 'Marked at the gate, on the dashboard by first period',
            'text'  => 'A face-recognition terminal at the gate marks each student as they walk in. Present, on-time, absent, late, on leave and still unmarked for the day, a seven-day average and a thirty-day trend — with QR attendance and the day’s reports sitting beside it.',
            'steps' => [
                ['zoom' => 3.0, 'spot' => [5.0, 24.0, 6.2, 18.5], 'toast' => ['scan-face', 'Face recognised at the gate', 'Attendance marked as the student walks in']],
                ['zoom' => 1.8, 'spot' => [31.3, 27.8, 52.0, 8.2], 'toast' => ['clipboard-check', '78.6% marked present', '729 present · 186 absent · 13 on leave']],
            ],
        ],
        [
            'key' => 'timetable', 'icon' => 'calendar-clock', 'label' => 'AI Time Table',
            'shot' => 'timetable.webp', 'w' => 1672, 'h' => 941,
            'alt'  => 'The AI Timetable Manager: a four-step generator with session, branch, class, period and working-day settings, beside a full week’s class timetable preview',
            'title' => 'Conflict-free timetables, generated in seconds',
            'text'  => 'Set the session, the class, the periods and the working days, turn the constraints on, and every period is placed without clashing a teacher or a room — then preview it class by class and export it.',
            'steps' => [
                ['zoom' => 2.2, 'spot' => [56.8, 44.8, 41.1, 38.0], 'toast' => ['sparkles', 'Timetable generated', 'Class 9 - A · no clashes']],
            ],
        ],
        [
            'key' => 'results', 'icon' => 'award', 'label' => 'Assessment & Results',
            'shot' => 'results.webp', 'w' => 1672, 'h' => 941,
            'alt'  => 'The examination module listing subject marksheets for a class and section, beside a printed EduPortal result card showing every subject, marks obtained, percentage, grade, position and teacher remarks',
            'title' => 'From marksheet entry to the printed result card',
            'text'  => 'Subject marksheets, exam results, progress reports, multi-exam comparisons, topper and failure analysis — and the result card itself, ready to print with grade, position, attendance summary and remarks.',
            'steps' => [
                ['zoom' => 1.7, 'spot' => [43.0, 44.0, 55.0, 37.5], 'toast' => ['award', 'First Annual Term 2026', 'Subject marksheets ready to print']],
                ['zoom' => 1.2, 'spot' => [0.3, 6.8, 36.7, 89.6], 'toast' => ['award', 'Result card ready to print', 'Grade A+ · Position 1st · attendance and remarks included']],
            ],
        ],
        [
            'key' => 'fees', 'icon' => 'banknote', 'label' => 'Fee Collection',
            'shot' => 'fee-collection.webp', 'w' => 1536, 'h' => 1024,
            'alt'  => 'The Fee Analytics Dashboard: amount received, discounts given and fee receivable for the month, today’s collection, advance fee, average daily collection and previous arrears, a thirty-day fee recovery trend, and the fee reports available',
            'title' => 'Collected, discounted, and still to come in',
            'text'  => 'Received, discounted and receivable for the month, with today’s figure, the average per collection day and what is carried over from before — and eight reports beside it, from the clearance timeline to the arrears list.',
            'steps' => [
                ['zoom' => 1.4, 'spot' => [1.2, 17.2, 67.5, 16.4], 'toast' => ['banknote', 'Rs. 293,550 received', 'September 2026 · Rs. 1,964,490 still receivable']],
            ],
        ],
        [
            'key' => 'challan', 'icon' => 'receipt', 'label' => 'Fee Challan',
            'shot' => 'fee-analytics-challan.webp', 'w' => 1672, 'h' => 941,
            'alt'  => 'A printed EduPortal fee voucher listing registration, paper fund, books and monthly fee with the amount paid against each, the net total and the balance remaining, beside the fee dashboard it was issued from',
            'title' => 'The challan the parent actually receives',
            'text'  => 'Every head on one voucher — registration, paper fund, books, monthly fee — with what was charged, what was discounted, what has been paid and on which date, down to the balance still owing.',
            'steps' => [
                ['zoom' => 1.8, 'spot' => [3.7, 33.4, 32.6, 54.2], 'toast' => ['receipt', 'Fee voucher · due 10-Sep-2026', 'Rs. 8,250 net · paid in two instalments · nothing remaining']],
            ],
        ],
        [
            'key' => 'ai-parent', 'icon' => 'bot', 'label' => 'AI-Parent Assistant',
            'shot' => 'ai-parent-assistant.webp', 'w' => 1808, 'h' => 870,
            'alt'  => 'The AI Parent Assistant: a chat with suggested questions about attendance, exam results, homework and fee status, quick action tiles, the parent’s own children and recent school updates',
            'title' => 'Parents ask the school, not the office phone',
            'text'  => 'Attendance and leave, exam results, homework, fee status, notices, transport and pickup — answered from the school’s own records, in a chat the parent already has open.',
            'steps' => [
                ['zoom' => 1.8, 'spot' => [7.5, 46.0, 33.5, 52.0], 'toast' => ['sparkles', 'AI Assistant online', 'Attendance, fees, homework, results']],
            ],
        ],
        [
            'key' => 'ai-monitoring', 'icon' => 'radar', 'label' => 'AI Monitoring',
            'shot' => 'ai-monitoring.webp', 'w' => 1671, 'h' => 941,
            'alt'  => 'The AI Monitoring screen: active cameras, students detected today, security alerts and average stay time, an hourly detection chart, a list of recent entries and unusual activity, and four live camera feeds',
            'title' => 'Who came in, when, and what looked wrong',
            'text'  => 'Live camera feeds with face recognition on entry, unrecognised faces and movement in restricted areas raised as alerts, and the day’s detections plotted hour by hour.',
            'steps' => [
                ['zoom' => 2.6, 'spot' => [44.0, 63.0, 24.5, 34.0], 'toast' => ['shield-check', 'Entry detected 08:12 AM', 'Ahsan Ali · Class 9 - A · Main Gate']],
            ],
        ],
        [
            'key' => 'activity', 'icon' => 'activity', 'label' => 'Live Activity Feed',
            'shot' => 'activity-logs.webp', 'w' => 1672, 'h' => 941,
            'alt'  => 'The User Activity Logs screen: total activities, active users and modules accessed, with a filterable table of who did what in which module, at what time and from which IP address',
            'title' => 'Every action, with a name and a time against it',
            'text'  => 'Logins, views, edits and deletions across every module, filtered by user or date and exportable — so who changed what, and when, is never a question anyone has to ask.',
            'steps' => [
                ['zoom' => 2.0, 'spot' => [7.5, 24.3, 45.5, 13.4], 'toast' => ['activity', '116 activities logged', '3 active users · 25 Sep 2026']],
            ],
        ],
    ],

    'ecosystem' => [
        [19.0957, 0, [
            ['users', 'Students'],
            ['clipboard-check', 'Digital Attendance'],
            ['banknote', 'Fee Collection'],
            ['graduation-cap', 'Exams'],
            ['award', 'Results'],
            ['calendar-clock', 'Timetable'],
        ]],
        [30.8263, 30.96, [
            ['bot', 'AI Assistant'],
            ['smartphone', 'Parent App'],
            ['laptop', 'Teacher App'],
            ['message-circle', 'WhatsApp SMS'],
            ['user-check', 'Admissions'],
            ['book-open', 'LMS'],
        ]],
        [42.082, 36.52, [
            ['layers', 'Multi-Campus'],
            ['headset', '24/7 Support'],
            ['landmark', 'Bank Integration'],
            ['library', 'Library'],
            ['bed-double', 'Hostel'],
        ]],
    ],

    'why_choose' => [
        ['lock', 'Secure Access', 'Role-based permissions decide who can see fees, results and records, over encrypted connections.'],
        ['zap', 'Quick to Use', 'Cloud-hosted and built to stay responsive when the fee counter is busy.'],
        ['headphones', 'Real Support', 'Guided onboarding, and a help desk {hours}.'],
        ['layers', 'Multi-campus', 'Manage branches, roles, and reporting from one dashboard.'],
        ['smartphone', 'Mobile-first', 'Android apps for parents and teachers, with live alerts and results.'],
        ['puzzle', 'Easy Integrations', 'Connect with Google, Zoom, payment gateways, and more.'],
        ['globe', 'Cloud Anywhere', 'Access your ERP securely from any device, anywhere.'],
        ['trending-up', 'Scalable Plans', 'Grow from 100 to 10,000+ students without switching tools.'],
        ['award', 'Proven at Scale', 'In daily use at {total_clients} institutions across Pakistan.'],
    ],

    'mobile_perks' => [
        ['bell-ring', 'Push Notifications', 'Instant alerts for fees, homework, results, events, and emergency announcements.'],
        ['bar-chart-3', 'Real-time Analytics', 'Live attendance, fee status, and performance insights on your phone.'],
        ['message-circle', 'Two-way Communication', 'Chat with teachers, receive diary updates, and share feedback securely.'],
        ['shield-check', 'Secure & Synced', 'Bank-level security synced with your EduPortal ERP in real time.'],
        ['video', 'Online Lectures', 'Access video lectures, study material, and date sheets on the go.'],
        ['wallet', 'Fee & Results', 'View fee history, download vouchers, and check exam results instantly.'],
    ],

    // [viz_key, icon, title, body_text]
    'ai_cards' => [
        ['chart', 'trending-up', 'Smart Analytics',
         'Attendance, fees and results read together, so a trend shows up as a number on a dashboard instead of a surprise at the end of term.'],
        ['flow', 'workflow', 'Automated Workflows',
         'Fee reminders, absence alerts and report generation run to a schedule, without anyone having to remember to start them.'],
        ['dots', 'scan-search', 'Intelligent Insights',
         'The pattern behind the numbers: which classes are slipping, which families need a call, which fees are likely to come in late.'],
        ['gauge', 'zap', 'Faster Decision Making',
         'The answer is ready when the question is asked, so a decision takes a meeting rather than a week of collecting spreadsheets.'],
    ],

    'multicampus_campuses' => ['Campus 01', 'Campus 02', 'Campus 03', 'Campus 04', 'Campus 05'],

    // [icon, title, body_text]
    'multicampus_hub' => [
        ['bar-chart-3', 'Analytics', 'Every campus on one dashboard, or any one on its own.'],
        ['users', 'Student Data', 'One record per student, whichever campus they sit in.'],
        ['banknote', 'Fees', 'Collection and dues totalled across the group.'],
        ['clipboard-check', 'Attendance', 'This morning’s figures, per campus or combined.'],
        ['file-text', 'Reports', 'Group-wide or campus by campus, from the same data.'],
    ],

    // Mobile-apps section: Parents/Teachers/Students/Executives screenshot
    // sliders. 'roles' lists which role chips (data-role on index.php's
    // .mobile-role buttons) open this slider -- Students currently share
    // the Parents slider. Each slide is [image_path, alt].
    'app_sliders' => [
        [
            'key' => 'parents-app', 'label' => 'Parents app screens', 'roles' => 'parents students',
            'w' => 941, 'h' => 1672,
            'slides' => [
                ['assets/parents-app/parents-app-01.webp', 'Smart dashboard: attendance percentage, fees due and the day’s diary in one view'],
                ['assets/parents-app/parents-app-02.webp', 'Attendance tracking: a monthly calendar with present, absent, late and holiday counts'],
                ['assets/parents-app/parents-app-03.webp', 'Complaints: a list of the parent’s complaints with their resolved or new status'],
                ['assets/parents-app/parents-app-04.webp', 'Date sheet: the exam schedule with dates, subjects and times'],
                ['assets/parents-app/parents-app-05.webp', 'Daily diary: the day’s homework with a photo of the diary page'],
                ['assets/parents-app/parents-app-06.webp', 'Exam results: subject-wise marks, grades and the term percentage'],
                ['assets/parents-app/parents-app-07.webp', 'Video lectures: recorded lessons by subject and class'],
                ['assets/parents-app/parents-app-08.webp', 'Attendance summary: present, absent, late and holiday totals for the month'],
                ['assets/parents-app/parents-app-09.webp', 'Complaints: each complaint with its status, including one in progress'],
                ['assets/parents-app/parents-app-10.webp', 'First-term date sheet listing each paper by date, subject and time'],
                ['assets/parents-app/parents-app-11.webp', 'Diary entry with the description of the day’s work and the diary photo'],
                ['assets/parents-app/parents-app-12.webp', 'First-term exam results with total and obtained marks'],
            ],
        ],
        [
            'key' => 'teachers-app', 'label' => 'Teachers app screens', 'roles' => 'teachers',
            'w' => 941, 'h' => 1672,
            'slides' => [
                ['assets/teachers-app/teachers-app-01.webp', 'Teacher dashboard: the next period, academic shortcuts and recent updates'],
                ['assets/teachers-app/teachers-app-02.webp', 'Timetable: the day’s periods with subject, time, class and period number'],
                ['assets/teachers-app/teachers-app-03.webp', 'Class diary: homework assigned by subject, with a photo of the diary page'],
                ['assets/teachers-app/teachers-app-04.webp', 'PTM reminders: a list of parent–teacher meeting notes with dates and classes'],
            ],
        ],
        [
            'key' => 'executives-app', 'label' => 'Executives app screens', 'roles' => 'executives',
            'w' => 540, 'h' => 1200,
            'slides' => [
                ['assets/executives-app/executives-app-01.webp', 'Home screen: Student Analytic and Attendance Intelligence shortcuts, plus today’s attendance, fee collection, new admissions and pending dues at a glance'],
                ['assets/executives-app/executives-app-02.webp', 'School Health Index: student growth, attendance, fee collection and discipline health scores for the school'],
                ['assets/executives-app/executives-app-03.webp', 'Attendance overview: absences, lateness and leave versus last month, with the month’s top-absentee groups'],
                ['assets/executives-app/executives-app-04.webp', 'Performance snapshot: enrolment growth, a trend chart, admissions versus withdrawals, and the admissions funnel from inquiries to interviews'],
                ['assets/executives-app/executives-app-05.webp', 'Notifications: alerts for high absenteeism and a transport route issue, with the time each was raised'],
            ],
        ],
    ],

    // Hero's "live" illustration toasts. [icon, variant, title, subtitle]
    'hero_toasts' => [
        ['check', 'ok', 'Fee voucher paid', 'Ayesha Khan · Class 8-B'],
        ['message-circle', 'default', 'Absence alert sent', '14 parents · WhatsApp'],
        ['sparkles', 'default', 'Result sheet ready', 'Mid-Term · Class 10'],
    ],

    // [icon, label, count_to, decimals, group_thousands, prefix, suffix, direction, foot_text, sparkline_path]
    'analytics_kpis' => [
        ['users', 'Total Students', 1284, 0, true, '', '', 'up', '+118 this month',
         'M0,26 L20,22 L40,24 L60,17 L80,14 L100,15 L120,8 L140,5'],
        ['clipboard-check', 'Attendance Today', 78.6, 1, false, '', '%', 'down', '-6.4% vs yesterday',
         'M0,10 L20,8 L40,13 L60,11 L80,17 L100,15 L120,21 L140,24'],
        ['banknote', 'Collected This Month', 2.8, 1, false, 'Rs. ', 'M', 'up', '+12% vs last month',
         'M0,24 L20,20 L40,21 L60,15 L80,16 L100,11 L120,9 L140,4'],
        ['receipt', 'Outstanding Dues', 1.5, 1, false, 'Rs. ', 'M', 'down', '-4% vs last month',
         'M0,8 L20,11 L40,9 L60,14 L80,13 L100,18 L120,17 L140,22'],
    ],
];
