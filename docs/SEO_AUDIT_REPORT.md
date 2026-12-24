# EduPortal.pk — Phase 1 SEO Audit (Read-Only)

**Audit date:** 22 Dec 2026 · **Scope:** codebase (`c:\xampp\htdocs\eduportal.pk`, branch `main`) + live site https://eduportal.pk (read-only GET/HEAD requests only)
**Nothing was changed:** no existing file, database record, setting, blog, cron job or AI Blog Automation config was touched. This file is the only addition.

> **Phase 2A status (22 Dec 2026):** findings **T1, T2, T6, T9, T10** and the metadata items in **O2–O4** (partly) are implemented **locally, not deployed** — see `docs/SEO_PHASE_2A_REPORT.md`. These findings below are left unchanged as the original audit record; treat them as "fixed locally, pending deploy".

## Evidence legend

| Tag | Meaning |
|---|---|
| **[CRAWL]** | Observed by fetching the live site: all 118 URLs listed in `sitemap.xml`, plus 91 unique internal links (HEAD) |
| **[CODE]** | Read directly from the repository |
| **[LAB]** | One-off Chromium run from the auditor's machine, no throttling, single run. **Not** field data and **not** a PageSpeed score |
| **[SERP]** | Qualitative result from a single web search (US-based search tool). Not a ranking measurement |
| **N/A** | Not available in this environment. Never estimated |

No search volumes, keyword difficulty, rankings, PageSpeed scores or Core Web Vitals field data are stated anywhere in this report because none were available.

---

## 1. Executive summary

EduPortal has a strong technical base for a hand-built PHP site: 118 sitemap URLs all return 200, no broken internal links, no missing alt attributes, a self-canonical on every page, a single H1 on every non-blog page, no duplicate titles or descriptions, gzip, long asset caching, WebP delivery, and rich, mostly valid JSON-LD (Organization, WebSite, BreadcrumbList, SoftwareApplication, WebPage, FAQPage, HowTo, JobPosting, BlogPosting). The commercial pages (30+ feature pages, pricing, 5 comparison pages, 25 docs pages) are well structured.

The site does **not yet have the architecture needed to win the target money keywords**. The biggest gaps:

1. **The blog, the site's largest content asset, is structurally weak.** 30 of 32 legacy posts contain **12–19 `<h1>` tags inside the article body** (plus the page's own H1), **zero links of any kind** (no internal, no external), no sources, and no images inside the body. Only the 2 AI-generated posts are clean.
2. **No dedicated landing page exists for the primary keyword** ("school management software Pakistan"). The homepage targets a generic, non-geo message and the only geo-targeted pages are blog posts, which compete with each other.
3. **Duplicate-host and duplicate-URL exposure:** `www.eduportal.pk` returns 200 (no redirect to the non-www host) and `/index.php` returns 200. Canonicals limit the damage but do not remove it.
4. **Every public HTML response is `Cache-Control: no-store` and sets a `PHPSESSID` cookie** because `includes/callMe.php` starts a PHP session on every page. This blocks CDN/HTML caching and back/forward cache, and is the largest lever for TTFB (observed ≈0.75–0.9 s in the lab).
5. **Inconsistent URL scheme:** `/pricing`, `/features/*`, `/careers/*`, `/docs/*`, `/compare/*`, `/case-studies/*` are clean, but About, Contact, FAQs, Blog, Reviews, Team and Videos are `*.php`, and blog posts are `blog-post.php?slug=…`. `/blog`, `/about`, `/contact`, `/faqs` return **404**.
6. **GSC/GA4 data was not accessible**, so no query-level conclusions can be drawn. Exact export instructions are in section 8.

Overall: **technical health is good (roughly "B"), topical/commercial SEO architecture is the constraint.** A Top-3 target in Pakistan is a content-and-authority problem more than a technical one, and cannot be quantified until Search Console data is exported.

---

## 2. Current website architecture

### 2.1 Stack and routing [CODE]
- Core procedural PHP, MysqliDb (`$m`), shared bootstrap `includes/cms.php` (via `includes/callMe.php`). Live PHP: **7.4.33** (header `x-powered-by`), LiteSpeed behind **Cloudflare** (`cf-cache-status: DYNAMIC`).
- Rendering: each page sets `$pageTitle`, `$pageDescription`, `$canonicalUrl`, `$jsonLdSchema`, `$extraHeadHtml`, then includes `includes/head.php` + `includes/header.php`. `head.php` centrally emits meta description, robots, canonical, Open Graph, Twitter Card, Organization JSON-LD, GA4 tag, optional Search Console/Bing verification tags.
- Routing: `.htaccess` rewrites for `/features/{slug}` (31 modules), `/careers`, `/case-studies`, `/docs`, `/compare`, `/pricing`, `/sitemap.xml`, `/llms.txt`; old `*-management.php` URLs 301 to the clean feature URLs.
- Content is CMS-driven (blogs, case studies, docs, comparisons, jobs, FAQs, site settings in DB tables `ep_*`).
- Reusable SEO components already present: `ep_canonical_url()`, `ep_organization_schema()`, central OG/Twitter block, `includes/partials/cta-band.php`, `includes/partials/demo-modal.php`, `sitemap.php`, `llms.php`, `includes/ai-crawler-log.php`.

### 2.2 Page inventory (all indexable, all HTTP 200 [CRAWL])

| URL | Purpose | Title / desc length | Schema present | SEO status | Recommendation |
|---|---|---|---|---|---|
| `/` | Home, conversion hub | T63 / D176 (both slightly long) | Org, WebSite, Breadcrumb, SoftwareApplication (+3 Offers), WebPage | Good base; messaging generic ("Run Your School Smarter…") | Add geo + primary keyword to H1/lede; shorten title/desc; FAQ links; internal links to money pages |
| `/pricing` | Plans, conversion | T61 / D146 | Breadcrumb, FAQPage | Good; prices published | Trim title by 1+ char; add `Offer` markup consistent with the page; link from every feature page (already) |
| `/features.php` | Module index | T71 / D148 | Breadcrumb, CollectionPage | Title 71 chars (truncates); no clean `/features` canonical | Shorten title; make `/features` the canonical |
| `/features/{31 slugs}` | Module pages (fee, attendance, timetable, multi-campus, SIS, …) | T44–73 / D119–171 | Breadcrumb, WebPage, FAQPage (+WebSite/SearchAction on 25) | Strongest pages on the site: ~1,800–2,250 words, 18 H2, 5 images, FAQ | Keyword-align titles (see §6); trim 9 titles >60; remove stray SearchAction |
| `/features/{ai-suite, kuick-pay, executive-app, staff-appraisal, open-api, security, onboarding}` | Newer "booklet" pages | T53–73 | Breadcrumb, WebPage, FAQPage | **Thin: 405–858 words** vs ~1,900 on sibling pages | Expand or consolidate |
| `/about.php` | Trust page | T60 / D197 (too long) | Organization | ~660 words; no team/expertise detail | Trim description; add E-E-A-T content |
| `/contact.php` | Conversion | T53 / **D79** (short) | Organization | ~250 words | Lengthen description; add LocalBusiness-style NAP only if verified |
| `/blog.php` | Blog index | T45 / **D102** | Organization only | No pagination (all posts on one page, limit 50), no Blog/CollectionPage schema | Add pagination/categories; richer description |
| `/blog-post.php?slug=…` (32) | Articles | T35–74 / D141–193 | BlogPosting, WebPage | **See §7** | See §7 |
| `/case-studies` + 6 | Social proof | T44–62 / D103–179 | Organization only | 6 studies; 4 are only ~200 words | Expand with outcomes; add Review/Article schema only where true |
| `/compare/{5}` | vs EduSuite, CapoBrain, SkoolZoom, GlowSIMS, ProDesk | T52–54 / D117–121 | Organization only | Good commercial-intent pages; ~580–730 words | Expand; add comparison table; verify competitor claims |
| `/docs/{26}` | Guides | T41–70 / **D51–80** | HowTo, FAQPage | **Meta descriptions 51–72 chars (too short)**; ~550–730 words | Rewrite descriptions to 120–155 chars |
| `/careers` + 3 jobs | Hiring | Valid | ItemList, JobPosting | Fine | None for SEO priority |
| `/faqs.php` | 62 FAQs | T60 / D160 | FAQPage (~60 Q&A) | ~4,660 words; good | Link answers to feature pages |
| `/reviews.php`, `/team.php`, `/videos.php` | Trust / media | Valid | Breadcrumb/Collection on reviews | `/team.php` title only 24 chars; thin (~190–265 words) | Improve titles/content |
| `/llms.php` | AI summary | none (text) | n/a | **Listed in `sitemap.xml` by mistake** | Exclude from sitemap |
| `/landing.php` | Ad landing | n/a | n/a | Reachable (200); excluded from sitemap | Confirm `noindex` or canonical to `/` |
| `/privacy-policy.html` | Legal | n/a | n/a | Static HTML; no Terms page (`/terms.php` 404) | Add terms page (trust signal) |

---

## 3. Technical SEO findings

### What works [CRAWL/CODE]
- HTTP→HTTPS 301 on both hosts. Old `*.php` module URLs and `/pricing.php` 301 to clean URLs. Real 404 status for unknown URLs (custom 404 body).
- `robots.txt` is correct: allows crawling, disallows `/cms/`, `/includes/`, `/scripts/`, `/api/`, `/uploads/careers/`; declares the sitemap; explicitly allows GPTBot, ClaudeBot, PerplexityBot, Google-Extended. CSS/JS not blocked.
- `X-Robots-Tag: noindex` is emitted for every non-production host (allowlist design) — good staging protection.
- Self-referencing canonical on all 118 pages; none disagrees with its URL.
- `meta robots` defaults to `index, follow`; viewport present on all pages.
- Open Graph + Twitter Card on every page (centralised in `head.php`), absolute image URLs, a purpose-built 1200×630 100 KB share image.
- JSON-LD is valid JSON everywhere. Types used are appropriate and not excessive.
- Security headers (X-Frame-Options, nosniff, Referrer-Policy), compression, immutable caching of images, WebP content negotiation, `.min` CSS/JS auto-serving.
- 0 images without `alt`; 0 broken internal links of 91 unique targets.

### Issues

| # | Issue | Evidence | Affected | Impact | Fix | Priority |
|---|---|---|---|---|---|---|
| T1 | **`www` host serves 200 instead of redirecting** | `https://www.eduportal.pk/` → 200 (identical 115,208 bytes) [CRAWL] | whole site | Duplicate host; link equity split; relies on canonical alone | 301 www → apex in `.htaccess`/Cloudflare rule | **High** |
| T2 | **`/index.php` returns 200** | → 200, canonical `/` [CRAWL] | `/` | Duplicate URL | 301 `/index.php` → `/` | Medium |
| T3 | **HTML never cacheable; session cookie on every page** | `Cache-Control: no-store, no-cache, must-revalidate`, `Expires: 1981…`, `Set-Cookie: PHPSESSID…`, `cf-cache-status: DYNAMIC` [CRAWL]; `includes/callMe.php:3-20` calls `session_start()` for all pages [CODE] | all public pages | No CDN HTML caching, no bfcache, higher TTFB/INP risk | Start sessions only where needed (forms/CMS), then allow short public caching | **High** |
| T4 | **Blog posts have no clean URL; `/blog` is 404** | `blog-post.php?slug=…`, `/blog` → 404 [CRAWL/CODE: `ep_blog_post_url()`] | 32 posts | Weak keyword-in-URL, harder to earn links | Add `/blog` and `/blog/{slug}` with 301s from old URLs; update sitemap | **High** |
| T5 | **Inconsistent clean URLs** | `/about`, `/contact`, `/faqs` → 404 while `/pricing` is clean [CRAWL] | about/contact/faqs/reviews/team/videos | Inconsistent structure; sitemap lists `.php` URLs | Extend rewrites + 301s as done for pricing | Medium |
| T6 | **`/llms.php` in sitemap** | `sitemap.php` `$excluded` list lacks it; crawl shows it among 118 URLs [CRAWL/CODE] | sitemap | Non-HTML URL submitted | Add to `$excluded` (keep `/llms.txt`) | Low |
| T7 | **Sitemap quality** | `changefreq`/`priority` on every URL (ignored by Google); `lastmod` for static pages = file mtime [CODE]; blogs use `?slug=` URLs | sitemap.php | Low accuracy; deploy changes alter all lastmods | Drop `changefreq/priority`; use real content dates | Low |
| T8 | **`/features.php` canonical vs `/features`** | Both 200, canonical = `features.php` [CRAWL/CODE] | features index | Index served at two URLs | Choose `/features` as canonical and 301 `.php` | Medium |
| T9 | **Redundant 301 on internal links** | `/pricing.php` linked from **117 pages** → 301; `/case-studies.php` from 1 [CRAWL] | menu/footer/index/pages (`includes/menu.php`, `index.php`: 5 refs each) | Wasted crawl + latency on every page | Link directly to `/pricing`, `/case-studies` | Medium |
| T10 | **`WebSite` + `SearchAction` points to non-working search** | `urlTemplate …/faqs.php?q={search_term_string}` on homepage and 25 feature pages; `faqs.php`/`js/faqs.js` do not read `?q=` [CODE] | homepage + 25 pages | Declares a capability that does not exist; Google retired the sitelinks search box | Remove `SearchAction` (keep `WebSite`) and emit `WebSite` only once, on the homepage | Medium |
| T11 | **FAQPage / HowTo markup has no rich-result value** | FAQPage on ~57 pages, HowTo on 26 docs [CRAWL] | feature, docs, pricing, faqs | Google restricts FAQ rich results to authoritative gov/health sites and removed HowTo; no harm, no benefit; markup still helps AI/LLM parsing | Keep where Q&A is visible on the page; stop adding more for rich results | Low |
| T12 | **Pagination absent** | `blog.php` lists up to 50 posts on one page; no `rel`/page links [CODE] | `/blog.php` | Does not scale with weekly AI posts | Paginated `/blog/page/2` with self-canonicals | Medium |
| T13 | **Breadcrumbs: schema only, no visible trail; missing on blog/compare/case studies** | `BreadcrumbList` JSON-LD on features/docs/pricing/reviews; 0 of 32 blog posts; compare & case-study pages have none [CRAWL] | blog, compare, case studies, about, contact | Breadcrumb rich result and navigation absent where it matters | Add visible breadcrumb + schema (Home › Blog › Post) | Medium |
| T14 | **OG image metadata is generic** | `head.php`: width/height hard-coded 1200×630 and `og:image:alt` = "EduPortal school management software dashboard" on every page [CODE] | all pages incl. blog | Wrong alt/dimensions for post images | Make alt/size per page | Low |
| T15 | **No HSTS header observed** | Not present in response headers [CRAWL]; `.htaccess` comments deliberately defer it [CODE] | site | Minor trust/security signal | Enable after confirming HTTPS on all subdomains (Cloudflare can do it) | Low |
| T16 | **Live PHP 7.4.33 (end of life)** | `x-powered-by` [CRAWL] vs `.htaccess` selecting `ea-php81` [CODE] — the header disagrees with the configured handler; investigate | server | Security/perf; not directly ranking | Confirm the actual runtime and upgrade | Medium |
| T17 | **Mobile responsiveness** | Viewport meta on 118/118; Chromium mobile (390 px) runs show CLS ≤ 0.02 [LAB]; no visual review of every template was done | all | Appears fine | Verify with Search Console "Mobile usability"/CrUX | Low |

---

## 4. On-page SEO findings

All non-blog pages have exactly one H1, a unique title and a unique description (no duplicates anywhere). Problems are length and targeting.

| # | Finding | Evidence | Priority |
|---|---|---|---|
| O1 | **Homepage H1 is brand-voice, not keyword-voice**: "Run Your School Smarter, Faster & Better." Title "EduPortal — School Management Software & ERP for Modern Schools" does carry the keyword but not "Pakistan" | [CRAWL] | **High** |
| O2 | **Titles over ~60 chars** (likely truncated): `/features.php` (71), `/features/security` (73), `/features/attendance` (68), `/features/student-information` (66), `/features/kuick-pay` (66), `/features/certificates` (65), plus 8 more incl. homepage (63); 6 of 32 blogs (up to 74) | [CRAWL] | Medium |
| O3 | **Descriptions over ~160 chars**: homepage (176), `/about.php` (197), `/case-studies/allied-science-school` (179), several features; **15 of 32 blog descriptions** (max 193) | [CRAWL] | Medium |
| O4 | **Descriptions too short**: all 26 `/docs/*` (51–80 chars), `/contact.php` (79), `/blog.php` (102), `/reviews.php` (103), `/team.php` title only 24 chars | [CRAWL] | Medium |
| O5 | **Thin pages**: 7 newer feature pages (405–858 words), 4 case studies (~200 words), `/contact.php` (250), `/reviews.php` (188) | [CRAWL] | Medium |
| O6 | **No page targets "School ERP Pakistan"/"multi campus" as a stand-alone commercial landing page**; closest are `/features/multi-campus` and blog posts | [CRAWL] | **High** |
| O7 | **Blog index** has only a generic title ("EduPortal Blog — EdTech & School ERP Insights") and no categories | [CODE] | Low |
| O8 | **Internal linking**: feature pages link to `/pricing`; blog posts link to nothing (30 of 32) | [CRAWL] | **High** |
| O9 | Conversion CTAs: "Book a Demo" modal on all templates, CTA band, `/pricing` plans, WhatsApp. Good coverage; blog CTA is a generic block | [CODE] | Low |
| O10 | Claim consistency: "Trusted by 500+ schools" comes from `ep_site_metric('total_clients')` (admin-driven) — verify it matches the number you can substantiate | [CODE] | Low |

---

## 5. Keyword opportunities and strategy

**Metrics policy:** search volume, difficulty and competitor positions are **N/A** here. No keyword research tool or Search Console data was accessible. Priorities below are by *intent fit and architecture*, not by demand.

| Keyword theme | Intent | Best landing page (today → recommended) | Existing competing URLs (cannibalisation risk) | Supporting content opportunity |
|---|---|---|---|---|
| School Management Software Pakistan | Commercial / navigational | `/` → **new `/school-management-software-pakistan`** (or retarget `/`) | Blog: `best-school-management-software-in-pakistan`, `top-10-school-management-software-in-pakistan-2026-edition` | Keep blog as informational comparison; point both at the landing page |
| School ERP Software Pakistan | Commercial | **new `/school-erp-software-pakistan`** (or merge with the above) | Blog: `how-to-choose-the-right-school-erp-system`, `top-5-school-erp-systems-in-the-world`, `15-essential-features-every-school-erp-should-have`, `why-modern-schools-need-a-cloud-based-erp-system` | Consolidate overlapping posts; link up to the landing page |
| School Management System | Informational → commercial | `/features` hub | `school-erp-vs-manual-administration…`, `complete-guide-to-school-automation` | Glossary/"what is" page |
| Fee Management Software (school fee software) | Commercial | `/features/fee-management` | 4 posts: `school-fee-management-system-complete-guide…`, `digital-fee-collection-benefits…`, `how-automated-fee-reminders…`, `how-schools-can-reduce-outstanding-fees…` | Pakistan specifics (fee vouchers/challans, bank/Kuick Pay flows) |
| Student Management System | Commercial | `/features/student-information` | — | "Student management system Pakistan" explainer |
| School Attendance Software | Commercial | `/features/attendance` | 3 posts: `biometric-attendance-systems…`, `rfid-vs-biometric…`, `student-attendance-management-system…` | Merge/cross-link; link to the feature page |
| School Timetable Software | Commercial | `/features/timetable` | none | Timetable generation guide (`/docs/timetable` exists) |
| School Management Software for Multiple Campuses | Commercial | `/features/multi-campus` | `how-multi-campus-schools-can-manage-operations-efficiently` | Multi-campus case study; city/campus-group pages |
| Competitor alternatives | Commercial investigation | `/compare/*` (5 pages exist) | — | Add pages for competitors seen in SERP (below) |

**Cannibalisation risks (from titles/slugs [CRAWL]):** three "best/top school management software/ERP" posts; four fee posts; three attendance posts; two LMS posts; three parent-engagement posts. Each cluster needs one canonical "pillar" plus supporting posts that link to it.

**Competitor gap analysis [SERP — qualitative, not rankings]:**
A single search for the target phrases surfaced Pakistan-focused vendors and directories, including SchoolERP.pk (Pearl Soft), eSchool.pk, SkoolPro, Schooli, EducationistPK, Karobar, SIMSIN ERP, HysabOne, Futuresol "Cloud Campus ERP", MjFour, and the international OpenEduCat (which has a dedicated "…in Pakistan" page); review directories (GoodFirms, GetApp, Slashdot, SourceForge) also appeared. Patterns visible in those results:
- Competitors have **dedicated Pakistan landing pages** and **city/product-specific pages** (e.g. Futuresol runs per-client/per-location pages and a "Best ERP software for schools in Pakistan (2026)" guide).
- Competitors publish **Pakistan-specific features** (fee vouchers, FBR tax integration, Urdu interface, low-bandwidth operation) — EduPortal should confirm which of these it genuinely supports before claiming them.
- **Third-party directories** (GoodFirms, GetApp, Capterra, SourceForge) give competitors backlinks and review citations. Whether EduPortal is listed there was not checked.
- EduPortal's five `/compare/*` pages target different competitors (EduSuite, CapoBrain, SkoolZoom, GlowSIMS, ProDesk) than the ones the SERP search surfaced; check in Search Console which comparisons actually earn impressions.

*Data still required:* real query list, impressions, current positions (Search Console), and a keyword tool export for Pakistan volumes.

---

## 6. Performance (Core Web Vitals)

**Field data (CrUX/PSI): N/A.** The public PageSpeed Insights API returned **HTTP 429 (daily quota exceeded)** for the unauthenticated project key, so no Lighthouse/PSI score was obtained and none is quoted. LCP/INP/CLS pass/fail status must come from Search Console → Core Web Vitals or PSI with an API key.

**Lab observations [LAB]** (Chromium, no CPU/network throttling, one run each; indicative only):

| Page | Device | TTFB | FCP | LCP (element) | CLS |
|---|---|---|---|---|---|
| `/` | mobile | 747 ms | 2.15 s | 2.64 s (`assets/dashboard.png`) | 0.001 |
| `/` | desktop | 766 ms | 1.72 s | 2.49 s (`dashboard.png`) | 0.001 |
| `/features/fee-management` | mobile | 740 ms | 1.70 s | 2.40 s (text) | 0.018 |
| `/pricing` | mobile | 876 ms | 1.94 s | 1.94 s | 0.004 |
| `/blog.php` | mobile | 802 ms | 2.09 s | **3.79 s** (post thumbnail) | 0.006 |
| `/blog-post.php?slug=best-school-management-software-in-pakistan` | mobile | 826 ms | 1.96 s | 1.96 s | 0.005 |

INP cannot be measured in a single non-interactive lab run (N/A). Curl timings from the same machine: TTFB 0.9–2.2 s on first hits (variable, includes cold TLS).

**Findings**

| # | Finding | Evidence | Priority |
|---|---|---|---|
| P1 | **TTFB 0.75–0.9 s lab** with HTML `no-store`/session cookie, `cf-cache-status: DYNAMIC` | §3 T3 | **High** |
| P2 | **Home LCP element is `assets/dashboard.png` (1.37 MB PNG)**; a 107 KB WebP variant is served only to WebP-capable browsers via `.htaccess`. No `<link rel="preload">` for it | [CRAWL/CODE: index.php:360] | Medium |
| P3 | **Render-blocking CSS: 6 first-party stylesheets + Google Fonts CSS** on the homepage (`shared`, `index`, `video-cards`, `lead-toast`, `faqs`, `reviews`) | [CRAWL] | Medium |
| P4 | **Blog index LCP 3.8 s mobile** (thumbnail above the fold) — images lack priority hints; 34 images on the page | [LAB] | Medium |
| P5 | Positives: JS is `defer` (1 synchronous script only), 31 of 35 homepage images lazy-loaded, all images have dimensions, gzip on, 1-year immutable image caching | [CRAWL] | — |
| P6 | Third-party: Google Fonts, jsDelivr (Bootstrap Icons, non-blocking via `media=print`), GA4 | [CRAWL] | Low |

---

## 7. Content and blog audit

32 published blog posts (2 from AI Blog Automation, 30 legacy), all authored by "EduPortal Team". Nothing below modifies any post; these are recommendations only.

| # | Finding | Evidence | Impact | Fix | Priority |
|---|---|---|---|---|---|
| B1 | **30 legacy posts have 12–19 `<h1>` in the body** (every section heading is an H1; the page template also renders the title as H1; the article's first H1 repeats the title) and 41–73 H2s | Body analysis of `#blogArticle` [CRAWL] | Broken heading hierarchy; diluted topical signals; accessibility | One-time content normalisation (H1→H2, H2→H3, drop duplicated title) — via a script reviewed before running | **Critical** |
| B2 | **Zero links in 30 of 32 posts** (0 internal, 0 external); only the 2 AI posts have 4–10 internal links | [CRAWL] | No topical clustering; money pages receive no blog equity | Add contextual links to `/features/*`, `/pricing`, pillar pages | **Critical** |
| B3 | **No sources/references** in legacy posts (1 of 30 mentions any) | [CRAWL] | Weak trust; AI/LLM citation unlikely | Add references where claims are made | High |
| B4 | **No in-body images** in any post; one featured image only | [CRAWL] | Low engagement/visual depth | Diagrams/screens (the AI pipeline already generates one inline visual) | Medium |
| B5 | **Author = "EduPortal Team", Organization schema author** for all posts | [CRAWL/CODE: blog-post.php] | Weak E-E-A-T | Named authors with bio pages and `Person` schema | High |
| B6 | **Cannibalising clusters** (see §5) | titles/slugs | Split rankings | Pillar + supporting structure; canonicalise or merge | High |
| B7 | **Topic drift in newest AI posts**: "hidden curriculum…" and "Microsoft AI safety guide…" are only loosely related to school software buying | titles [CRAWL] | Dilutes topical focus | Adjust topic guidance in AI Blog Automation *settings* in a later phase (not changed here) | Medium |
| B8 | **Blog meta lengths**: 15 of 32 descriptions >160 chars, 6 titles >60 | [CRAWL] | Truncated snippets | Rewrite | Medium |
| B9 | **BlogPosting schema is basic**: `author` is an Organization, `image` is a single URL, no `wordCount`/`inLanguage`/`keywords` | [CODE: blog-post.php] | Minor | Add `author` Person, extra properties | Low |
| B10 | Canonical on every post is correct and self-referencing; featured images present with alt (AI posts use stored SEO alt text) | [CRAWL] | — | — | — |
| B11 | Depth: legacy posts ~1,350–1,830 words, AI posts ~1,330–1,600. Adequate length; weak structure/links | [CRAWL] | — | — | — |

---

## 8. Google Search Console and GA4 availability

- **GA4:** a Google tag is rendered on the live site (`googletagmanager.com/gtag/js` present), so a GA property ID is configured in Admin → Settings. No report data is accessible from this environment. **N/A**
- **Search Console:** no `google-site-verification` tag is in the page HTML, but verification may be via DNS or Google Analytics, so **it cannot be concluded that the property is missing**. No API/MCP connection to Search Console exists here. **N/A**
- Therefore no query, click, impression, CTR, position, indexing, organic-session, landing-page, engagement or conversion analysis was performed.

### Exact exports to provide (last 3 months)

**Search Console** (property: Domain or URL-prefix for `https://eduportal.pk/`):
1. *Performance → Search results*, date range = Last 3 months, tick **Clicks, Impressions, CTR, Position** → tabs **Queries**, **Pages**, **Countries**, **Devices** → *Export → Download CSV* for each (or Google Sheets).
2. Same view filtered **Country = Pakistan**, tabs Queries + Pages.
3. *Indexing → Pages*: export the "Not indexed" and "Indexed" tables (reasons + example URLs).
4. *Indexing → Sitemaps*: screenshot of `sitemap.xml` status (submitted vs. indexed).
5. *Experience → Core Web Vitals* (mobile and desktop) and *Page Experience*: screenshots/CSV.
6. *Links → Top linking sites / Top linked pages*: export.
7. *Settings → Crawl stats* screenshot.

**GA4:**
1. *Reports → Acquisition → Traffic acquisition*, filter **Session default channel group = Organic Search**, last 3 months, export CSV.
2. *Reports → Engagement → Landing page*, with secondary dimension "Session default channel group = Organic Search": sessions, engaged sessions, engagement rate, average engagement time, key events.
3. *Admin → Events / Key events*: list which events are marked as key events (demo/lead forms), plus event counts per page for the demo modal and lead forms.
4. *Explore* (optional): Organic Search sessions → key events by landing page.
Please also state whether Search Console is linked to GA4 (Admin → Product links).

---

## 9. Issues by priority (consolidated)

**Critical**
- **B1** 30 blog posts with multiple H1s in the body.
- **B2** 30 blog posts with no internal or external links.

**High**
- **O6/§5** No dedicated Pakistan landing page for "School Management Software Pakistan" / "School ERP Pakistan".
- **O1** Homepage H1 is not keyword/geo oriented.
- **T1** `www` not redirected.
- **T3 / P1** Session cookie + `no-store` on all HTML.
- **T4** Blog lacks clean URLs; `/blog` is 404.
- **B5** No named authors / E-E-A-T on blog.
- **B6** Cannibalising blog clusters.
- **O8** Weak blog → money-page internal linking.

**Medium**
T2 `/index.php`, T5 inconsistent clean URLs, T8 `/features` duplicate, T9 redundant 301 internal links (117 pages), T10 non-functional SearchAction, T12 pagination, T13 breadcrumbs, T16 PHP version, O2–O5 metadata lengths and thin pages, P2–P4 performance items, B3, B4, B7, B8.

**Low**
T6 `llms.php` in sitemap, T7 sitemap tags, T11 FAQ/HowTo rich-result expectations, T14 OG alt/size, T15 HSTS, T17 mobile verification, O7, O9, O10, B9.

---

## 10. Recommended implementation plan

| Phase | Work | Effort | Dependencies |
|---|---|---|---|
| **2a – Safe technical fixes (days)** | www→apex 301, `/index.php` 301, direct links to `/pricing`, exclude `llms.php` from sitemap, remove SearchAction, trim titles/descriptions (O2–O4), docs descriptions | S (1–2 days) | `.htaccess`/Cloudflare access; staging check |
| **2b – Session/cache fix** | Move `session_start()` out of global `callMe.php` to routes that need it; allow short HTML caching | M (2–4 days + testing) | Regression testing of forms, CMS login, lead capture |
| **2c – Blog repair** | Normalise headings (reviewed script, backup first), add internal links, sources, named authors; blog/ clean URLs with 301s; pagination | M–L (1–2 weeks) | DB backup; approval of changes to published content; author bios |
| **3 – Commercial architecture** | New landing pages (see §11), strengthen thin feature pages, comparison pages, case studies | L (2–4 weeks) | Real facts about features/pricing/clients; copywriting |
| **4 – Authority & measurement** | GSC/GA4 review, directory listings, backlink plan, topic tuning of AI Blog Automation | Ongoing | Export of GSC/GA4 data; business decisions |
| **5 – Performance** | Preload/optimise hero LCP, trim render-blocking CSS, blog image priority | M | Phase 2b result; field data from GSC/CrUX |

---

## 11. Suggested SEO page architecture

```
/                                         Home — "School Management Software & ERP in Pakistan"
├─ /school-management-software-pakistan   NEW pillar (primary keyword)
├─ /school-erp-software-pakistan          NEW (or merged into the pillar to avoid cannibalisation)
├─ /features                              Hub (canonical)
│   ├─ /features/fee-management           Fee management software
│   ├─ /features/student-information      Student management system
│   ├─ /features/attendance               School attendance software
│   ├─ /features/timetable                School timetable software
│   ├─ /features/multi-campus             Multi-campus school management software
│   └─ …(other modules)
├─ /pricing
├─ /compare/*                             Add: SchoolERP.pk, Futuresol, eSchool, SkoolPro (verify claims first)
├─ /case-studies/*                        Real outcomes; link from pillar pages
├─ /blog                                  NEW clean index (paginated)
│   └─ /blog/{slug}                       NEW clean URLs; pillar + supporting clusters
├─ /docs/*                                Keep
└─ /about  /contact  /faqs                Clean URLs; add /terms
```

Cluster rule: each pillar/feature page receives contextual links from its supporting posts and links back to related pillars; one primary keyword per URL.

## 12. Expected effort and dependencies

- Technical fixes: ~3–5 working days total across 2a/2b, excluding testing windows.
- Blog repair: 1–2 weeks (needs written approval before touching published content).
- New landing pages and content expansion: 2–4 weeks depending on copywriting resources and verified product facts.
- Dependencies: Cloudflare/cPanel access; GSC + GA4 exports; verified claims (client count, features, integrations); decision on author/profile pages; **no** changes to AI Blog Automation settings are required until Phase 4.

## 13. Data still required

1. Search Console and GA4 exports (section 8).
2. PageSpeed Insights / CrUX field data (API key or manual runs on the top 10 URLs, mobile + desktop).
3. A Pakistan keyword research export (volumes/difficulty) from your chosen tool.
4. Backlink profile (Ahrefs/Semrush/GSC Links).
5. Confirmation of the live PHP runtime version (header says 7.4.33; `.htaccess` selects `ea-php81`).
6. Whether EduPortal is listed on GoodFirms / GetApp / Capterra / SourceForge.

*Method note: all crawling was read-only GET/HEAD against public URLs; crawler and lab scripts were kept outside the project in the session scratchpad.*
