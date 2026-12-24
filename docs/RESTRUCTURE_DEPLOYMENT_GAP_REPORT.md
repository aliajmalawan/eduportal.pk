# Restructure Deployment Gap Report

Scope: `restructure/public-layout` (`dca255d`) against the real production site (old flat layout, Phase 2A `de5e72b` live). Read-only; nothing deployed or changed. No secret values are shown. "Verified" = tested or read from git in this audit. "Unverified" = needs the server.

## 1. Structure comparison (Task 2)

| Item | State in `dca255d` | Finding |
|---|---|---|
| `public/` | 266 files: pages, `css/ js/ assets/ cms/ api/`, `.htaccess`, `robots.txt`, `privacy-policy.html` | Complete. No runtime data tracked (**verified**) |
| `app/` | 42 files (ex `includes/`), incl. `MysqliDb.php`, `callMe.php`, `cms.php`, `aiblog/*`, `api/*` | Complete. **Misplaced:** `app/api.zip` (an archive, excluded from deploy by `*.zip`) |
| `scripts/` | 24 files | All use `app/` and `public/` paths. Docblocks still show old cron paths |
| `database/` | `smsknowc_edupotalwebsite.sql` + 34 migrations | **Risk:** the full dump is tracked in a public repo and contains `INSERT`s for `ep_visitor_hits`, `ep_job_applications` and others (names only checked, values not read). Pre-existing since before the restructure |
| `docs/` | 11 files | Cron examples in 6 docs still say `public_html/scripts/...` (see 3.5) |
| `tests/` | 5 files | Updated to `public/` paths |
| `.env.example` | keys: `GOOGLE_PLACES_API_KEY GOOGLE_PLACE_ID APP_ENV DB_HOST DB_USER DB_PASS DB_NAME OPENAI/GEMINI/ANTHROPIC_API_KEY AI_BLOG_SECRET` | OK. No values |
| `.gitignore` | ignores `.env`, runtime dirs under `/public/`, `error_log` | OK. `main`'s old `.gitignore` does **not** (cause of the 262 files) |
| `.cpanel.yml` | `DEPLOYPATH=/home/smsknowc/eduportal_app/`, rsync without `--delete`, excludes `.git tests/ docs/ database/ *.sql *.md *.zip error_log` | Safe by design. `main`'s version still targets `/home/smsknowc/public_html/` |
| Duplicates | none; `public/` of both branches are disjoint | OK |

## 2. Gaps found

| # | Gap | Evidence | Severity |
|---|---|---|---|
| G1 | **Production may have no `.env`.** DB credentials in production appear to be hard-coded in the server-modified `includes/callMe.php` (owner statement). The restructured `app/callMe.php` reads `DB_*` from `.env` first (`ep_env('DB_PASS', $dbConfigs[...])`, lines 61-64) and only falls back to the committed dev values. After cut-over without a correct `.env`, the site would connect with the wrong credentials | `app/callMe.php:61-64`, `app/env.php` loads `<project root>/.env` | **Blocker** |
| G2 | The saved OpenAI key is decrypted with `AI_BLOG_SECRET`, or if absent a key derived from `DB_PASS`+`DB_NAME`. The new `.env` must carry the **same** DB values (or the same secret) or the stored key becomes unreadable | `app/aiblog/core.php` | High |
| G3 | `str_starts_with()` is used in `app/callMe.php:114` (non-production host branch, i.e. a test subdomain). It needs PHP 8.0+. The live header says `PHP/7.4.33`; cPanel says `ea-php81`. If the real runtime is 7.4, the subdomain test fatals | `app/callMe.php:114` | High until the runtime is proven |
| G4 | Runtime data absent from git must be copied: `.env`, `uploads/`, `assets/{blog-thumbnail, team-photos, thumbnail, video-testimonials, case-study-thumbnail, branding}`, server-only pages (`eduportal_privacy_policy.html`, `f-kohsar-school-college.html`, `f-shamim-grammar-school.html`, `CollegePortal/`) | `.gitignore` of `dca255d`; Phase 2B found 25 blog thumbnails already 404 on the live site | High |
| G5 | Cron paths: `ai-blog-cron.php`, `webhook-worker.php`, `sync-google-reviews.php` use `/home/smsknowc/public_html/...` and must change at cut-over | `docs/AI_BLOG_AUTOMATION.md:51`, `API_DEPLOYMENT.md:40`, `API_DOCUMENTATION.md:281`, `GOOGLE_REVIEWS_*.md`, docblocks in 4 scripts | High at cut-over |
| G6 | The cPanel repository path is `/home/smsknowc/public_html/eduportal.pk`. If that is the live docroot, pulling `restructure/public-layout` there would remove the old pages and break the site | `docs/PROJECT_STRUCTURE_DEPLOYMENT_AUDIT.md` R1; docroot not confirmed | **Blocker** |
| G7 | cPanel Git "Update from Remote" fails (cannot contact remote); server HEAD was `800f2bf` | owner screenshots | High |
| G8 | `app/callMe.php` hardcodes `https://eduportal.pk/` for the two production hosts. The test subdomain therefore builds URLs from its own host (good), but `ep_canonical_url()` is still hardcoded to the production host, so canonicals on the test host point to production (fine for a noindex test) | `app/callMe.php:103-106`, `app/cms.php` | Info |
| G9 | `x-powered-by: PHP/7.4.33` on production vs `ea-php81` | live headers (2026-12-23) | Medium |
| G10 | Public repo holds a full DB dump (above) | `database/smsknowc_edupotalwebsite.sql` | Medium (pre-existing) |
| G11 | Repo bloat: `main` history now carries about 164 MB of images and videos (`d927371`) | `git ls-tree -r -l d927371` | Low |

## 3. Runtime compatibility (Task 3)

| Area | Result |
|---|---|
| PHP 8.1 | `php -l` clean on 8.2. No syntax newer than 8.1 found (no `readonly class`, `json_validate`, `array_find`, `#[\Override]`, typed class constants). 8.0-only functions (`str_starts_with`, `match`, `?->`) are used in web code, so a real **7.4** runtime would fail (G3). 8.1 itself **unverified** |
| DB connection | `.env` at project root -> `DB_*` (G1, G2). Local connection worked in the `php-cgi` smoke test (read-only) |
| Upload / storage | `app/careers.php:1207` -> `public/uploads/careers`; CMS media `public/uploads/cms-media`; AI images `public/assets/blog-thumbnail`; CMS asset dirs `public/assets/*`. Directories are created at runtime; the PHP user must be able to write them (**unverified on the server**) |
| Sessions, cache | `session_start()` per page, no `session_save_path` set, no file cache directory; independent of the docroot |
| CMS / admin login | `public/cms/*` -> `app/cms.php` via `dirname(__DIR__, n)`; include paths resolve (411/411 static). Login not run in this audit |
| API | `public/api/v1/index.php` -> `app/api/core.php`. Earlier test suite 209/0. `public/api/v1/.htaccess` has no `RewriteOptions Inherit` (unchanged). Live `/api/v1/` -> 200 today |
| Blog and sitemap | `public/blog.php`, `public/blog-post.php`, `public/sitemap.php` render in the smoke test; `robots.txt` in `public/` |
| Cron jobs | see G5. Not modified |
| cPanel deploy | see `.cpanel.yml` row and G6 |
| Existing production docroot | **Unverified.** Must be read in cPanel > Domains |

## 4. Verified vs unverified

Verified: layout completeness, lint, include resolution, local render of 8 pages, ignore rules, merge feasibility, `.cpanel.yml` content.
Unverified: PHP 8.1 execution, real docroot, existence and content of the production `.env`, directory permissions, Cloudflare / LiteSpeed behaviour with docroot `public/`, CMS login, API, webhooks, cron, form submissions, AI Blog on the server.

## 5. Ready for integration?

**Code: yes. Deployment: no.** The branch can be integrated into Git (section "Recommended target" in the recovery plan). It must not be deployed until G1, G3, G4, G6 and G7 are resolved and a test subdomain passes.
