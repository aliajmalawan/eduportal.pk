# SEO Phase 2A: Deployment Readiness

Read-only preparation. Nothing was staged, committed, pushed, pulled, merged or deployed. No production file or database was touched. No credential values appear here.

**Verdict: NOT READY FOR DEPLOYMENT.** Git deployment must not be used. A selective file deployment is possible once the open items in section 8 are confirmed.

---

## 1. Stale assumption in the brief: the restructure IS on main

The brief says the public-layout restructure "has NOT been merged". That is no longer true.

| Ref | Commit | State |
|---|---|---|
| `de5e72b` | Phase 2A SEO | Ancestor of `origin/main` and of `HEAD` (confirmed) |
| `origin/main` = local `main` = `HEAD` | `d927371` "Restructure project into public/ web root..." | Contains the full restructure on top of `de5e72b`. Committed and pushed on 2026-12-22, at the owner's explicit request, after the brief's state was written. |
| `restructure/public-layout` (local and origin) | `dca255d` "website update" | Separate branch, based on `de5e72b`. It was **not** merged. It is not the same content as `d927371`. |
| Production repo (per brief) | `800f2bf` | Two commits behind `de5e72b`, three behind `main` |

Consequence: any `git pull`, "Update from Remote" or "Deploy HEAD Commit" of `main` now delivers the restructure, not just Phase 2A. That would remove the old root pages and `includes/` from the production working tree and break the live site. Phase 2A has to be deployed by a method that does not follow `main`.

## 2. Verified SEO commit

`de5e72b` "Eduportal Website Update" (2026-12-22): 40 files, +567 / -263. 2 added, 38 modified, 0 deleted, 0 renamed.

## 3. Exact file list

Added: `docs/SEO_AUDIT_REPORT.md`, `docs/SEO_PHASE_2A_REPORT.md` (documentation, not deployed).

Modified, 38 deployable files:

* Server config: `.htaccess`
* Shared code: `includes/cms.php`, `includes/booklet-pages.php`
* Pages: `index.php`, `about.php`, `blog.php`, `case-studies.php`, `contact.php`, `docs.php`, `features.php`, `sitemap.php`, `team.php`
* Feature pages: `accounting-management`, `attendance-management`, `canteen-pos`, `certificates-id-cards`, `customer-support`, `customization-options`, `exam-datasheets`, `examination-management`, `expenses-profit-loss`, `fee-management`, `hostel-management`, `id-cards-generation`, `inventory-management`, `lesson-plans-syllabus`, `library-management`, `lms-management`, `multi-campus-management`, `online-admissions`, `parent-mobile-app`, `payroll-management`, `sms-messaging`, `student-information-system`, `teacher-mobile-app`, `timetable-management`, `transport-management`, `whatsapp-communication` (each `.php`)

Confirmed **not** in `de5e72b`:

* No `app/` or `public/` migration (the only `docs/` paths are the two new reports).
* No `database/` migration and no `*.sql`.
* No `scripts/` change.
* No AI Blog files (`includes/aiblog/*`) and no API files (`includes/api/*`, `api/`).
* No `includes/callMe.php` and no `includes/api.zip`.
* The `.cpanel.yml` is not changed by it either.

## 4. Production-specific conflicts

| Production difference | Touched by `de5e72b`? | Result |
|---|---|---|
| `includes/callMe.php` (production DB password) | No | Safe. It must **not** be overwritten. Keep it out of every upload. |
| `includes/api.zip` deleted | No | Safe. The deletion stays as is. |
| `.htaccess` modified on the server | **Yes** | **Conflict.** `git pull` would abort ("local changes would be overwritten"), and a file upload would overwrite the server's version. Details below. |

PHP 8.1 handler: the `cPanel-generated handler` block (`AddHandler application/x-httpd-ea-php81___lsphp .php .php8 .phtml`, lines 1-8) is identical in `800f2bf` and `de5e72b`. `de5e72b` adds only one block inside `.htaccess`, after the `Referrer-Policy` header block and before the "Clean careers URLs" rules. The handler block itself is untouched.

What is **not known**: what the server's `.htaccess` modification actually is. It is not the handler, because the repo already has that handler. It could be a newer cPanel handler line or a hand edit. It has not been read, since production is off limits here.

Therefore `.htaccess` must be merged by hand, not overwritten: keep the server's file and insert only the Phase 2A block (the `# One canonical host (SEO Phase 2A)` comment plus the `<IfModule mod_rewrite.c>` ... `</IfModule>` that follows it, 41 lines; see `git show de5e72b -- .htaccess`).

## 5. Deployment method evaluation

| Method | Safe? | Why |
|---|---|---|
| cPanel "Update from Remote" / pull | **No** | Pulls `main` = restructure (section 1). Also fails today ("could not contact the remote repository"). Would abort on the modified `.htaccess` anyway. |
| "Deploy HEAD Commit" with the current `.cpanel.yml` | **No** | On `main` it deploys to `/home/smsknowc/eduportal_app/` (the new layout). Not Phase 2A. Do not run it. |
| "Deploy HEAD Commit" using `de5e72b`'s `.cpanel.yml` | **No** | Its `DEPLOYPATH` is `/home/smsknowc/public_html/`, which is the **parent** of the repository path `/home/smsknowc/public_html/eduportal.pk`. It would copy this site's files into the root of `public_html`, which may be another website's document root. Only safe if `public_html/` is verified to be eduportal.pk's docroot. Not verified. |
| **Selective upload of 38 files** (File Manager) | Yes, with conditions | Touches only the listed files. `callMe.php`, `api.zip` and `.env` are never involved. `.htaccess` is patched by hand instead. |

The existing package `C:\Users\MTS\Downloads\eduportal-phase2a-deploy.zip` was checked: 38 files, the same names as the 38 deployable files, no `.env`, `callMe.php`, `api.zip`, SQL or `.md`. Its content equals `de5e72b` **except line endings: all 38 files are CRLF** (Windows `autocrlf=true`). PHP and rewrite rules tolerate that, but for `.htaccess` it is better to ship LF. Rebuild with `git archive de5e72b` (LF) before use, and drop `.htaccess` from the archive because it is patched by hand.

Unverified: whether the production document root equals the cPanel repository path. If the live docroot is `public_html/`, the repository path `public_html/eduportal.pk` is a subfolder and the cPanel repo is not what is being served. The upload target must be the real docroot (cPanel > Domains > Document Root). This must be read, not assumed.

## 6. Backup requirements (before anything is uploaded)

1. Download or copy the live `.htaccess` as `.htaccess.pre-2a` in the same folder.
2. Back up the 37 other target files. cPanel Backup of the docroot, or a zip of exactly those paths, is enough.
3. Note the current Document Root and the PHP version (`ea-php81`) shown in MultiPHP Manager.
4. A DB backup is not required: Phase 2A has no DB change.
5. Record the live response of 5 URLs first (status, title, canonical): `/`, `/pricing`, `/features`, `/sitemap.xml`, `https://www.eduportal.pk/`.

## 7. Safe deployment procedure (after approval)

1. Build an LF archive of the 37 non-`.htaccess` files from `de5e72b`.
2. Upload it into the confirmed docroot, with "overwrite" only for those 37 files.
3. Edit the live `.htaccess` with the File Manager editor: insert the Phase 2A block at the position described in section 4. Do not touch lines 1-8.
4. Do not upload `includes/callMe.php`, `includes/api.zip` or any `.env`.
5. Purge Cloudflare cache for the URLs in the validation list.

## 8. Rollback

* `.htaccess`: restore `.htaccess.pre-2a` (instant, the whole redirect behaviour is reverted).
* Pages and includes: restore the 37 backed-up files. All changes are confined to the 38 files above, so there is nothing else to undo.
* No DB, cron or upload rollback is needed.
* Purge Cloudflare after a rollback.

## 9. Post-deployment validation checklist

* [ ] `https://eduportal.pk/` returns 200. `https://www.eduportal.pk/` and `https://www.eduportal.pk/features` return one 301 to the apex host.
* [ ] `/index.php` returns 301 to `/`. `/pricing` and `/case-studies` return 200 with no redirect chain.
* [ ] A POST to a form (contact or demo) still works and is not redirected. Only GET/HEAD are redirected.
* [ ] `/api/v1/` with a test key still returns 200/401 as before (known risk: `www` API calls now redirect for GET).
* [ ] `/sitemap.xml` lists no `llms.php` and no `index.php`.
* [ ] The homepage and one feature page have valid JSON-LD with no `SearchAction`.
* [ ] CMS login, a blog article, and a feature page render correctly. No new entries in `error_log`.
* [ ] Response headers still show PHP served by `ea-php81` handler (the 7.4.33 `x-powered-by` mismatch remains an open question).
* [ ] Search Console: re-submit `/sitemap.xml`.

## 10. Open items and final verdict

**NOT READY FOR DEPLOYMENT.** Blockers:

1. `main` now contains the restructure. Git, pull and Deploy HEAD Commit are all unsafe for Phase 2A (section 1).
2. The production Document Root is not confirmed against the repository path `/home/smsknowc/public_html/eduportal.pk`. The `.cpanel.yml` at `de5e72b` targets `/home/smsknowc/public_html/` (a parent folder). Not verified as safe, and the repo is not the deployment source for this.
3. The server's modified `.htaccess` has not been read, so the manual merge cannot be confirmed yet.
4. The existing ZIP is CRLF and includes `.htaccess` as a full file. Rebuild it as LF without `.htaccess`.

Ready as soon as: the owner confirms the real docroot path and shares (or checks) the server's `.htaccess` diff, and approves the selective upload of the 37 files plus the manual `.htaccess` patch.
