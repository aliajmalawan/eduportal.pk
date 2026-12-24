# EduPortal.pk — SEO Phase 2A Report (Safe Technical Fixes)

**Date:** 22 Dec 2026 · **Status:** implemented and tested **locally only**. Nothing is staged, committed, pushed or deployed. Production has **not** been changed, so the live site still behaves as in the "Before" column below.

Source of the findings: `docs/SEO_AUDIT_REPORT.md` (T1, T2, T6, T9, T10, O2–O4).

## Untouched, as required
Database (no query writes, no migration), published blog content and headings, AI Blog Automation (`includes/aiblog/*`, settings, keys, cron), `session_start()` / `includes/callMe.php` and all cache/session behaviour, the public URL structure, no new landing page. No form was submitted; all tests were GET/HEAD.

---

## 1. Files modified (38 modified + this report)

| File(s) | Change |
|---|---|
| `.htaccess` | New canonical-host block (Task 1) |
| `includes/cms.php` | `ep_url()` now returns final URLs for `index.php`, `pricing.php`, `case-studies.php` (Tasks 1–2) |
| `features.php`, `index.php`, `blog.php`, `case-studies.php` | Hard-coded / explicit `pricing.php` and `index.php` links replaced; index.php Offer `url`s corrected (Task 2) |
| `sitemap.php` | `llms.php` excluded (Task 3) |
| 25 feature pages (`accounting-management.php` … `whatsapp-communication.php`) + `index.php` | Removed the invalid `SearchAction` (Task 4) |
| `features.php`, `attendance-management.php`, `student-information-system.php`, `certificates-id-cards.php`, `includes/booklet-pages.php` (Kuick Pay, Security), `about.php`, `contact.php`, `blog.php`, `team.php`, `docs.php` | Metadata (Task 5) |

## 2. Exact changes

### Task 1 — Redirects (`.htaccess`, new block before the careers rules)
```apache
RewriteCond %{REQUEST_METHOD} ^(GET|HEAD)$
RewriteCond %{HTTP_HOST} ^www\.eduportal\.pk(:[0-9]+)?$ [NC]
RewriteCond %{THE_REQUEST} \s[^\s]*/index\.php[\s?] [NC]
RewriteRule ^index\.php$ https://eduportal.pk/ [R=301,L]            # www + /index.php: ONE hop

RewriteCond %{REQUEST_METHOD} ^(GET|HEAD)$
RewriteCond %{HTTP_HOST} ^www\.eduportal\.pk(:[0-9]+)?$ [NC]
RewriteRule ^ https://eduportal.pk%{REQUEST_URI} [R=301,L]         # www -> apex, path + query kept

RewriteCond %{REQUEST_METHOD} ^(GET|HEAD)$
RewriteCond %{HTTP_HOST} ^eduportal\.pk(:[0-9]+)?$ [NC]
RewriteCond %{THE_REQUEST} \s([^\s]*/)index\.php[\s?] [NC]
RewriteRule ^index\.php$ https://eduportal.pk%1 [R=301,L]          # apex /index.php -> /

RewriteCond %{REQUEST_METHOD} ^(GET|HEAD)$                          # other hosts (localhost/staging)
RewriteCond %{THE_REQUEST} \s([^\s]*/)index\.php[\s?] [NC]
RewriteRule ^index\.php$ %1 [R=301,L]
```
Design decisions:
- **HTTP→HTTPS is intentionally not added.** It is already enforced in front of the origin (live test: `http://eduportal.pk/` → 301 `https://eduportal.pk/`). Behind Cloudflare an origin-side `%{HTTPS}` rule can loop. The target scheme is written out as `https`, so no rule here depends on what the origin sees.
- Only **GET/HEAD** are redirected so a POST body (forms, API calls) is never dropped by a 301.
- Only the **root** `index.php` is redirected (`^index\.php$`), so `/cms/index.php` and similar are untouched.
- `THE_REQUEST` is used so the server's internal DirectoryIndex lookup for `/` can never re-trigger the rule (no loop).
- **Chains:** `https://www.eduportal.pk/…` and `…/index.php` are one hop. `http://www.eduportal.pk/…` is **two hops** (edge http→https keeps `www`, then this rule) — the first hop happens in Cloudflare/cPanel before this file, so it can only be removed there (a Cloudflare redirect rule for `www` → apex).

### Task 2 — Internal redirect overhead
- Cause: the header/footer menu is database-driven (`ep_menu_items.url = 'pricing.php'`), plus a few literals. The database must not change, so the fix is in `ep_url()`:
  `index.php[#x]` → `/[#x]`, `pricing.php[?q]` → `/pricing[?q]`, `case-studies.php` → `/case-studies`. This also fixes the logo, "Book a Demo" and every feature-page "Home" breadcrumb that pointed at `index.php`, which would otherwise have started to 301 once Task 1 is live.
- Literal edits: `features.php` (View Pricing Plans, Back to Home), `index.php` (pricing link, 3 Offer `url`s in SoftwareApplication JSON-LD → `https://eduportal.pk/pricing`), `blog.php` / `case-studies.php` / `index.php` (`ep_url('pricing.php')` → `ep_url('pricing')`).
- Left as is on purpose: route identifiers in `includes/menu.php` (they are the stored script names used for active-menu highlighting), `sitemap.php` (file names), `cms/*`. See §8 for the AI link map.

### Task 3 — Sitemap
`sitemap.php`: `'llms.php'` added to `$excluded`. The file is still served (`/llms.php`, `/llms.txt`); only the sitemap entry is gone.

### Task 4 — SearchAction
Investigated: no search endpoint exists. `faqs.php` has a client-side filter box but neither PHP nor `js/faqs.js` reads a `q` parameter, so `…/faqs.php?q={term}` shows the unfiltered page. Therefore **only the `potentialAction`/`SearchAction` object was removed** from `WebSite` on the homepage and 25 feature pages (26 files). `WebSite`, `BreadcrumbList`, `SoftwareApplication`, `WebPage`, `FAQPage`, `Organization` are all preserved.

### Task 5 — Metadata (only clearly weak/truncated items)
| Page | Before | After |
|---|---|---|
| `/features.php` title (71) | All School ERP Features — Student, Fees, Exams & Parent App \| EduPortal | All School ERP Features — Fees, Exams, Attendance \| EduPortal (61) |
| `/features/attendance` title (68) | Digital Attendance — Face Recognition & QR Code \| EduPortal Pakistan | School Attendance Software — Face Recognition & QR \| EduPortal (62) |
| `/features/student-information` title (66) | …Pakistan \| EduPortal ERP | …Pakistan \| EduPortal (62) |
| `/features/certificates` title (65) | School Certificates & Character Certificate Generator \| EduPortal | School Certificate Generator — Character & Leaving \| EduPortal (62) |
| `/features/kuick-pay` title (66) | Online Fee Payment for Schools — Kuick Pay Integration \| EduPortal | Online Fee Payment for Schools — Kuick Pay \| EduPortal (54) |
| `/features/security` title (73) | School ERP Security — Permissions, Audit Logs & Daily Backups \| EduPortal | School ERP Security — Audit Logs & Daily Backups \| EduPortal (60) |
| `/about.php` description (197) | "Learn about EduPortal — Pakistan's trusted school management ERP since 2018, proudly serving N institutes across the country…" | "About EduPortal — Pakistan's school management ERP since 2018, serving N institutes with AI-powered tools for fees, attendance and parent communication." (155; same dynamic client count) |
| `/contact.php` description (79) | Contact EduPortal — demos, support, and office details in Shakargarh, Pakistan. | Contact EduPortal to book a school software demo, get support, or find our office in Shakargarh, Punjab, Pakistan. (114) |
| `/blog.php` description (102) | EduPortal blog — expert insights on edtech, school ERP, … | Practical guides on school ERP, digital fee collection, attendance and parent communication from the EduPortal team. (116) |
| `/team.php` title (24) | Team Members — EduPortal | EduPortal Team — The People Behind Our School ERP (49) |
| 26 `/docs/*` descriptions (51–72) | Fallback summary only, e.g. "Step-by-step guide to collecting fees in EduPortal." | Code fallback in `docs.php` appends verifiable facts from the page: "… 5 clear steps plus answers to 5 common questions, written for school staff." (≈127–139). Applies only when no stored `meta_description` exists and the summary is under 90 chars; the 1 doc with a good summary (attendance) is unchanged. No database edit. |

Not changed (judged acceptable or not clearly broken): homepage (title 63 / description 176), strong feature titles/descriptions of 60–72 chars not listed above, `/reviews.php`, `/videos.php`, DB-driven case-study and blog metadata (stored in the database, out of scope).
Titles remain unique; no claims were added beyond those already published on the site (the 500+ figure is the existing admin-driven `ep_site_metric`).

## 3. Before / after redirect behaviour

"Before" = measured on live production today. "After (local)" = measured on local Apache with the matching `Host` header (the local site lives in `/eduportal.pk/`, so local `Location` values contain that prefix — an artefact of XAMPP, absent on production).

| Request | Before (live) | After (local test) |
|---|---|---|
| `http://eduportal.pk/` | 301 → `https://eduportal.pk/` | unchanged (handled upstream) |
| `http://www.eduportal.pk/` | 301 → `https://www.eduportal.pk/` (then 200) | www rule → `https://eduportal.pk/…` after the existing edge hop (2 hops total) |
| `https://www.eduportal.pk/` | **200** | 301 → `https://eduportal.pk/…` |
| `https://www.eduportal.pk/pricing?x=1` | **200** | 301 → `https://eduportal.pk/pricing?x=1` (path and query kept) |
| `WWW.EDUPORTAL.PK`, `www.eduportal.pk:443` | 200 | 301 (case/port-insensitive) |
| `https://eduportal.pk/index.php` | **200** | 301 → `https://eduportal.pk/` |
| `https://eduportal.pk/index.php?utm=1` | 200 | 301 → `https://eduportal.pk/?utm=1` |
| `https://www.eduportal.pk/index.php` | 200 | 301 → `https://eduportal.pk/` (**single** hop) |
| `https://eduportal.pk/pricing.php` | 301 → `/pricing` | unchanged |
| `/index.phpx` | 404 | 404 (not redirected). `/cms/index.php` is not matched by the root-only rule `^index\.php$` (by rule design; not separately tested) |
| `localhost`, other hosts | – | www rules ignore them; index.php → relative `/` |
| POST to `www.eduportal.pk` | – | not redirected (rule is GET/HEAD only) |

`httpd -t` → **Syntax OK**.
**The apex-host and real-HTTPS behaviour could not be tested against production before deployment.** After deploying, run:
```
curl -sI https://www.eduportal.pk/pricing?x=1   # 301 → https://eduportal.pk/pricing?x=1
curl -sI https://www.eduportal.pk/index.php     # 301 → https://eduportal.pk/
curl -sI https://eduportal.pk/index.php?a=1     # 301 → https://eduportal.pk/?a=1
curl -sI http://www.eduportal.pk/               # expect ≤2 hops, final https://eduportal.pk/
curl -sI https://eduportal.pk/                  # 200, no redirect
```

## 4. Sitemap validation (generated by the local `sitemap.php`)
| Check | Result |
|---|---|
| HTTP status of `/sitemap.xml` | 200 |
| XML well-formed (parsed with `ElementTree`) | Yes |
| URLs / unique URLs | 113 / 113 (no duplicates) |
| `llms.php` present | **No** (was present on live) |
| Published blog URLs present | 31 `blog-post.php?slug=` entries (local database copy has 31 published posts; production has 32 and will list all of them — the sitemap code path for blogs is unchanged) |
| Non-canonical host/scheme | None; all URLs start with `https://eduportal.pk/` |
| Every URL fetched (local mirror) | 113 × HTTP 200 |
| URL's own canonical equals its sitemap `<loc>` | 113 / 113 |
| Redirecting or 404 URLs | None |

## 5. SearchAction / JSON-LD validation
- 207 `application/ld+json` blocks parsed across all 113 sitemap pages: **0 invalid JSON**, **0 `SearchAction`** remaining.
- `WebSite`, `BreadcrumbList`, `SoftwareApplication` (+ 3 Offers), `FAQPage`, `HowTo`, `JobPosting`, `BlogPosting` untouched.

## 6. PHP syntax
`php -l` on all 37 modified PHP files: **no syntax errors** (PHP 8.2 locally). Not verified on the production PHP runtime (header reports 7.4.33); the edits use only syntax already used elsewhere in these files (`preg_replace`, `mb_strlen`, `count`).

## 7. URL status and link checks (local mirror, GET/HEAD)
- All 113 sitemap pages: 200, canonical = URL.
- 97 unique internal links found on those pages were HEAD-checked: all 200 except **`/docs` → 301 `/docs/`** (see §8, risk R1).
- Links to `pricing.php` or `index.php` remaining in rendered HTML: **0** (before: `pricing.php` on all pages via the menu; the feature pages' "Pricing" href now resolves to `/pricing`, the logo and "Home" to `/`).
- Spot checks: `/features`, `/features.php`, `/about.php`, `/pricing`, `/compare`, `/docs/attendance`, `/sitemap.xml` all 200.

## 8. Unresolved issues and risks

**R1 — `docs/` folder will make `/docs` redirect to `/docs/` (needs your decision before deploying).** The documentation folder `docs/` now exists in the repository (the audit report created it). Once deployed, Apache's directory-slash handling answers `GET /docs` (the public documentation index, currently 200 on live) with a 301 to `/docs/`, even though a rewrite rule exists for it — reproduced locally. `/docs/` and every `/docs/{slug}` still return 200 and the sitemap does not list `/docs`, so nothing breaks, but the index would gain a redirect hop. Verified remedies: (a) **keep the reports outside a folder named `docs`** (e.g. `seo-reports/`, `documentation/`) — safest, no server change; or (b) add `DirectorySlash Off` to `.htaccess` (tested: `/docs` → 200) — but that also lets `/assets`, `/uploads` and other folders answer without the trailing-slash redirect, so it needs a deliberate decision. I did not apply either; the `docs/` path was a requirement of the task. `docs/*.md` files themselves are blocked by the existing `.md` deny rule.

**R2 — AI Blog Automation still links to `/pricing.php`.** `includes/aiblog/content.php` (`aiblog_internal_pages()`) lists `pricing.php` as a link target for generated articles. It was left alone because AI Blog Automation must not change in this phase. Effect is a harmless 301 for future AI posts; fix in a later phase (change the key to `pricing`).

**R3 — `http://www` takes two hops.** Only fixable in Cloudflare/cPanel (see §2 Task 1).

**R4 — Not tested on production**: the live www/apex rules, Cloudflare interaction, and live sitemap (118 URLs → 117 after `llms.php` is dropped). Use the post-deploy checklist in §3.

**R5 — Directory listing is enabled on production** (`https://eduportal.pk/assets/` and `/uploads/` return 200 listings). Not part of this phase and not changed; recommend `Options -Indexes` (separately and after checking nothing relies on it).

**R6 — Out of scope but observed:** descriptions >160 chars on several feature pages and homepage were deliberately left; DB-stored metadata (case studies, blog, docs with stored values) untouched; `features.php` vs `/features` duplicate (T8) and `.php` URL consistency (T5) are structure changes reserved for a later phase.

## 9. Git state
Run at the end of the task — see the final status output in the conversation. All changes are unstaged working-tree modifications plus the untracked `docs/` folder; no `git add`, commit, push or deploy was run.
