# SEO Phase 2B: Technical SEO Audit Report

Audit-only. Date of live tests: 2026-12-23. No site file, `.htaccess`, `.env`, database or production setting was changed. No commit, push, pull, checkout or deploy was made for this audit. Scratch files lived outside the repository. Companion files: `SEO_PHASE_2B_ISSUES.csv`, `SEO_PHASE_2B_RECOMMENDATIONS.md`.

## 1. Executive summary

* **Phase 2A is live and working.** Verified by test, not assumed (section 4.1).
* **The sitemap and canonicals are clean on the 117 listed URLs:** all return 200 with one self-referencing canonical, no noindex, no redirecting URLs, no duplicate titles or descriptions.
* **Biggest verified SEO problems:**
  1. 25 of 32 blog thumbnails return 404 on production, including the `og:image` and `twitter:image` of those articles (High).
  2. Slow and unstable server response: time to first byte of 1.0 to 9.2 s on uncached dynamic pages, and one request timed out (High).
  3. Blog articles carry 12 to 19 `<h1>` tags each (Medium).
  4. The same page is reachable at several URLs that return 200 (Medium): `/features` vs `/features.php`, `/features/x/` vs `/features/x`, `/?utm_source=...`.
  5. Sitemap and canonical use `.php` URLs for 8 main pages and `?slug=` URLs for all 32 blog articles (Medium, design choice).
* **Repository state needs your attention before any Phase 2B fix (section 7).** The restructure is **not** on `main`, and `main` contains private upload files. This corrects what I told you earlier.
* **Not available:** Google Search Console data and PageSpeed / CrUX field data (section 5.1, 5.4).

**Verdict: NOT READY FOR PHASE 2B IMPLEMENTATION** (reasons in section 9).

## 2. Methodology

| Area | Method | Evidence kind |
|---|---|---|
| Redirects | Hop-by-hop `curl` without following, for the 5 requested URLs plus 6 variants | Verified live |
| Sitemap / canonicals | Fetched `sitemap.xml` (117 URLs). Fetched each URL with a no-redirect client and parsed canonical, robots, title, description, h1, X-Robots-Tag. Probed 24 URL variants | Verified live |
| Links and assets | Extracted `<a>`, `<img>`, `<script>`, `<link>` from all 117 pages. Checked 90 internal links, 257 assets and 25 external links | Verified live |
| Core Web Vitals | PageSpeed Insights API for 7 pages x 2 strategies. Every call returned HTTP 429 (no API key). Measured TTFB with `curl` from this machine (not CrUX, not Lighthouse) | PSI/CrUX unavailable. TTFB is a single-location lab measure |
| Search Console | No authenticated access in this session | Unavailable |
| Architecture | Read the repository (`git ls-tree`, reflog, `.htaccess`, `.cpanel.yml`, code search) | Verified from repo |

Crawler: read-only, 6 to 8 parallel GET requests, identifying itself as an audit bot.

## 3. Verified results

### 3.1 The five requested URLs

| URL | Status / Location | Hops |
|---|---|---|
| `https://www.eduportal.pk/features` | 301 -> `https://eduportal.pk/features` -> 200 | 1 |
| `https://eduportal.pk/index.php` | 301 -> `https://eduportal.pk/` -> 200 | 1 |
| `https://eduportal.pk/` | 200 | 0 |
| `https://eduportal.pk/sitemap.xml` | 200, `application/xml` | 0 |
| `https://eduportal.pk/robots.txt` | 200, `text/plain` | 0 |

Additional: `http://eduportal.pk/` -> 301 -> 200 (1 hop). `http://www.eduportal.pk/` -> 301 `https://www...` -> 301 `https://eduportal.pk/` -> 200 (**2 hops**). `https://www.eduportal.pk/index.php` -> 301 -> `https://eduportal.pk/` (1 hop). `/pricing.php` -> 301 -> `/pricing` (1 hop). `/index.php?x=1` -> 301 -> `/?x=1`. No redirect loops. No 302 on internal URLs.

### 3.2 Phase 2A deployment status (tested)

* `www` -> apex 301 and `/index.php` -> `/` 301 behave as designed.
* The home page no longer contains `SearchAction` (0 matches).
* Therefore Phase 2A is live. Server headers still show `x-powered-by: PHP/7.4.33` while cPanel is set to `ea-php81`; this is unexplained and unchanged.
* `llms.php` is not in the sitemap (0 matches) but is reachable (200, text/plain).

### 3.3 Sitemap and canonicals (117 URLs)

* Status: 117 x 200. Redirecting URLs: 0. Noindex (meta or header): 0. Missing canonical: 0. Multiple canonicals: 0. Canonical different from the sitemap URL: 0. Duplicate titles: 0. Duplicate descriptions: 0. `hreflang`: none (single language).
* Composition: 33 `/features/*`, 32 `blog-post.php?slug=*`, 6 `/case-studies/*`, 5 `/compare/*`, 3 `/careers/*`, 20+ `/docs/*`, and 12 main pages.
* 40 URLs contain `.php`: `about.php`, `blog.php`, `contact.php`, `faqs.php`, `features.php`, `reviews.php`, `team.php`, `videos.php` and the 32 article URLs.
* `robots.txt` blocks `/cms/`, `/uploads/careers/`, `/includes/`, `/scripts/`, `/api/` and names the sitemap. It does not block anything listed in the sitemap.

### 3.4 Duplicate-URL probes (all verified)

| Probe | Result | Note |
|---|---|---|
| `/features` and `/features.php` | both 200, canonical `https://eduportal.pk/features.php` | Duplicate pair; canonical consolidates it |
| `/features/accounting/` (trailing slash) | 200, canonical points to the no-slash URL | Handled by canonical, not by redirect |
| `/pricing/` | 200, canonical `/pricing` | Same |
| `/?utm_source=test` | 200, canonical `https://eduportal.pk/` | Handled by canonical |
| `/about`, `/contact`, `/blog`, `/faqs`, `/team` (no `.php`) | **404** | Clean URL does not exist for these pages |
| `/blog/<slug>` | 404 | Articles exist only at `blog-post.php?slug=` |
| `/nonexistent-page-xyz` | 404 | Correct hard 404 |
| `/uploads/`, `/assets/` | 200 directory listing | Pre-existing, reported in Phase 1 |

### 3.5 Links and assets

* Internal links: 90 tested: 89 x 200, 1 x 404 (`/cdn-cgi/l/email-protection`, a Cloudflare email-protection link; low risk).
* Assets: 257 tested: 232 x 200, **25 x 404**. All 25 are `assets/blog-thumbnail/*.jpg` files for 25 blog articles. The same files exist in the local working copy, so they were never uploaded to production. Affected pages: `blog.php` (listing) and each of the 25 articles. The same URL is used as `og:image` and `twitter:image`.
* External links: 25 tested: 22 x 200, 3 x 302 (`wa.me/923016138728`, `wa.me/923091920336` -> `api.whatsapp.com`, and `facebook.com/eduportal` -> `/eduPortal/`). These are normal. No external 4xx or 5xx.
* No 5xx on any tested URL. No redirect chains inside the site longer than 2 hops (only the `http://www` case).

### 3.6 Blog article structure

`blog-post.php?slug=best-school-management-software-in-pakistan` has 12 `<h1>` elements: the page title plus the article's own section headings written as `<h1>`. All 32 articles show 14 to 19. Article JSON-LD `image` points to `assets/logo_icon.jpg`, not the article image.

### 3.7 Response time (lab, single location, no CrUX)

Cloudflare reports `cf-cache-status: DYNAMIC` on all PHP pages, so every request reaches the origin.

| URL | TTFB observed |
|---|---|
| `/` | 9.2 s, 2.0 s, 3.5 s, 1.6 s |
| `/features` | 5.4 s, 1.0 s, 5.2 s, 1.7 s |
| `/features/fee-management` | 4.0 s |
| `/features/attendance` | 8.9 s (and a separate request to `/features/fee` timed out) |
| `/pricing`, `/blog.php`, article | 0.4 to 0.7 s |

(`/features/attendance-management` returned 404 because that is not the real URL; my first URL guess was wrong, not a site fault.)

## 4. Suspected issues (not proven)

* The TTFB variance may come from the shared host, `session_start()` on every page, or CMS queries. Cause not measured. No profiling was done.
* The 7.4.33 `x-powered-by` header may come from a proxy or a second handler. The site works either way.
* `/cdn-cgi/l/email-protection` 404 is probably Cloudflare's own endpoint answering a bot without the encoded email. Not confirmed in a browser.
* The `.php` main-page URLs may rank slightly worse than clean URLs. No ranking data is available to prove it.

## 5. Unavailable data

### 5.1 Google Search Console (nothing fabricated)

No authenticated access. Please export these, then I can analyse them:

1. **Performance** report, last 16 months: Pages and Queries tabs, with Clicks, Impressions, CTR, Position (CSV), plus a comparison of the last 3 months vs the previous 3 months for declining pages.
2. **Pages (indexing)** report: totals for Indexed and Not indexed, and the CSV for each reason: *Crawled - currently not indexed*, *Discovered - currently not indexed*, *Duplicate without user-selected canonical*, *Duplicate, Google chose different canonical than user*, *Page with redirect*, *Soft 404*, *Server error (5xx)*, *Not found (404)*.
3. **Sitemaps** report: the status, last read date, and "Discovered URLs" for `https://eduportal.pk/sitemap.xml` (and any old sitemap with a `www` or `.php` URL).
4. **URL Inspection** result for: `/`, `/features.php`, `/features`, `/about.php`, one article, one blog thumbnail URL. The "Google-selected canonical" field is what I need.
5. **Core Web Vitals** report (Mobile and Desktop) and the **Crawl stats** report (Settings -> Crawl stats).

### 5.2 Core Web Vitals

* **Field data (CrUX):** unavailable. PSI returned 429 for all 14 runs, so no LCP, INP or CLS values exist for any of the 7 requested pages. Nothing has been estimated.
* **Lab data (Lighthouse):** not run, because there is no Lighthouse or Chrome on this machine.
* To fill this gap: provide a free PageSpeed API key (Google Cloud Console, "PageSpeed Insights API"), or paste the PSI mobile and desktop results for the 7 pages, or the GSC Core Web Vitals report.

## 6. Production compatibility (Task 6)

* **PHP:** cPanel is `ea-php81` (confirmed by owner), the live header says 7.4.33. Code uses PHP 8.x features only in CLI scripts (`match`, `?->`, `str_contains`) in `scripts/ai-blog-*.php`, `minify-assets.php` and `optimize-feature-images.php`. Web pages are not affected. Local test PHP is 8.2, so 8.1 itself is untested.
* **Document root:** the live site serves the old flat layout (root pages, `includes/`). `main` also holds the old layout (section 7).
* **Runtime folders:** `assets/blog-thumbnail` is the one clearly out of sync with production (25 files missing). `uploads/`, `.env` and the other runtime asset folders are server-side and not in git, by design.
* **Deployment-related SEO risks:** (a) the image 404s above come from runtime files that were never copied; (b) any future cut-over to a `public/` docroot must copy those folders first, or every blog image 404s on day one; (c) `robots.txt` should keep working after the move (it is served from the docroot).

## 7. Repository state (important, corrects an earlier statement)

| Ref | What it really contains |
|---|---|
| `de5e72b` | Phase 2A (live). Old flat layout |
| `main` / `origin/main` = `2ce496e` (via `d927371`) | **Old flat layout plus 262 extra files under `public/`**. There is no `app/`. This is **not** the restructure. |
| `restructure/public-layout` = `dca255d` (also on origin) | The real restructure: `app/` (42 files), `public/` (266), `database/`, `docs/` |

* My earlier message "restructure pushed to main" was wrong. The commit I made on `main` took only the untracked `public/` files, not the renamed code. I should have verified after pushing.
* The 262 files in `main:public/` are runtime data: blog thumbnails (137), thumbnails (68), team photos (30), video testimonials (16), branding (5) and **6 files under `public/uploads/careers/`, including one CV PDF and one applicant photo**.
* The GitHub repository `aliajmalawan/eduportal.pk` is public, so those files are publicly downloadable now. See recommendation R-0.
* The local working copy is on `main`, i.e. the old layout. The `public/` folder on disk contains only those runtime files. The restructured code can only be seen on the `restructure/public-layout` branch.
* Because `main` has the old layout, `.cpanel.yml` on `main` still deploys to `/home/smsknowc/public_html/`.

## 8. Findings by priority

IDs match `SEO_PHASE_2B_ISSUES.csv`. Evidence is in the sections cited.

### Critical
* **P2B-001** Private applicant files (CV PDF, photo) committed to the public GitHub repo (section 7, `git ls-tree d927371`). Not an SEO ranking issue, but a privacy and compliance one that overrides everything else. **Verified.**

### High
* **P2B-002** 25 blog thumbnails 404 on production, including `og:image`/`twitter:image` (3.5). Affects `blog.php` and 25 article URLs. **Verified.**
* **P2B-003** Slow and unstable TTFB (1.0 to 9.2 s), one timeout, all pages `DYNAMIC` (3.7). **Verified (single location).**

### Medium
* **P2B-004** Blog articles contain 12 to 19 `<h1>` (3.6). 32 URLs. **Verified.**
* **P2B-005** Duplicate URLs return 200: `/features` vs `/features.php`, trailing slashes, tracking parameters (3.4). Canonicals contain it, redirects would be stronger. **Verified.**
* **P2B-006** Sitemap and canonical use `.php` for 8 main pages and `?slug=` for 32 articles, while the clean forms (`/about`, `/blog/<slug>`) do not exist (3.3, 3.4). **Verified.** Changing it is a URL-structure decision, outside Phase 2B's approved scope.
* **P2B-007** Article JSON-LD `image` is the site logo, not the article image (3.6). **Verified.**
* **P2B-008** Core Web Vitals field data missing for all 7 pages. **Unavailable.**
* **P2B-009** Search Console data missing. **Unavailable.**

### Low
* **P2B-010** `http://www.eduportal.pk/` needs 2 redirect hops (3.1). **Verified.**
* **P2B-011** Directory listing on `/assets/` and `/uploads/` (3.4). **Verified**, pre-existing.
* **P2B-012** `/cdn-cgi/l/email-protection` link answers 404 (3.5). **Suspected** Cloudflare artifact.
* **P2B-013** `llms.php` reachable at 200 but outside the sitemap (3.2). Intentional.
* **P2B-014** `robots.txt` still lists `/includes/` and `/scripts/`, which do not exist after the restructure, and has no rule for `/uploads/` other than careers. Harmless today.
* **P2B-015** `x-powered-by: PHP/7.4.33` vs `ea-php81` (3.2, 6). **Suspected** configuration mismatch.

## 9. Verdict

**NOT READY FOR PHASE 2B IMPLEMENTATION.**

1. The public repo holds private applicant files (P2B-001). This needs your decision first.
2. `main` is not what we believed (section 7). Fixes would be built on the wrong base until that is cleared up.
3. Search Console and Core Web Vitals data are missing, so priorities for items 1, 3 and 4 of your list cannot be finished.

Once 1 and 2 are settled and the data in 5.1 and 5.2 arrives, the fix order in `SEO_PHASE_2B_RECOMMENDATIONS.md` can start. No fix will be made until you approve.
