# `main` Recovery Plan

Planning only. Nothing in this plan has been run. Repository stays **public**. The CV and the applicant photo under `public/uploads/careers/` are dummy files from the owner, so this is **not** treated as a privacy incident and no history rewrite is proposed.

## 1. Situation (evidence in `BRANCH_COMPARISON_REPORT.md`)

* `main` = `2ce496e` = old flat layout + 262 runtime files under `public/` (`d927371`, about 164 MB) + one doc.
* `restructure/public-layout` = `dca255d` = the complete restructure, from the same ancestor `de5e72b` (Phase 2A).
* Phase 2A is live on production (Phase 2B tests) and is contained in both branches.
* The local working copy is on `main` (old layout). Its `public/` folder holds the only local copies of runtime files (blog thumbnails, uploads, videos). **Do not run `git revert`, `git clean`, `git rm` or `git checkout` in that folder:** it would delete those files from disk.

## 2. Recommended target branch

**`main`**, reached through a pull request from a new branch `recovery/main-restructure`, built in a **fresh clone** (a separate folder), so the current working copy and its runtime files are never touched. Non-destructive: no force-push, no history rewrite.

## 3. Proposed commit sequence (exact)

Step 0 is the only thing done in the current folder: copy, never move.

0. **Safety copies**
   * Copy (do not move) these folders to a backup folder outside the project: `public/uploads`, `public/assets/{blog-thumbnail,team-photos,thumbnail,video-testimonials,case-study-thumbnail,branding}`, `.env`.
   * Tag the current commits on GitHub: `backup/main-2ce496e` -> `2ce496e`, `backup/restructure-dca255d` -> `dca255d`.
1. `git clone https://github.com/aliajmalawan/eduportal.pk.git eduportal.pk-recovery` and `git switch -c recovery/main-restructure origin/main`.
2. **Commit A:** `git revert --no-edit d927371` — removes the 262 runtime files from `main`'s tree (message: "Revert runtime files committed by mistake"). `2ce496e` (the doc) stays.
3. **Commit B (merge):** `git merge --no-ff origin/restructure/public-layout` -> expected 0 conflicts (simulated). Message: "Merge public/ layout restructure (dca255d)".
4. **Verify on the merged result, before any push:**
   * `git ls-files | grep -E '^public/(uploads|assets/(blog-thumbnail|team-photos|thumbnail|video-testimonials|case-study-thumbnail|branding))/'` -> must print nothing.
   * Root contains only `.cpanel.yml .env.example .gitignore .htaccess README.md app database docs public scripts tests`.
   * `php -l` on all PHP; static include resolution; the three test suites against a local DB copy (they write to the DB, so use a throwaway copy, not production).
   * `git diff de5e72b -- public/.htaccess` keeps the Phase 2A block and the `ea-php81` handler.
5. **Commit C (docs only, optional):** fix the cron paths in the 6 docs and 4 script docblocks (`/home/smsknowc/eduportal_app/scripts/...`), and add `docs/SEO_PHASE_2A_DEPLOYMENT_READINESS.md` handling (already on `main`).
6. Push `recovery/main-restructure`, open a PR into `main`, review, merge. Result: `main` = Phase 2A + restructure, no runtime files.
7. **Only then** update your normal working folder: copy the backup of runtime folders aside again, then `git switch main && git pull`. The runtime files stay ignored by the new `.gitignore`.

Why revert and not reset: a revert is a normal commit, nothing is rewritten, and any clone or the cPanel remote stays consistent. The runtime files remain in old history (about 164 MB), which is accepted. An optional history clean (e.g. `git filter-repo`) is possible later but is not recommended now.

## 4. Preserving Phase 2A, runtime data and uploads

| Item | How |
|---|---|
| Phase 2A (`de5e72b`) | common ancestor of both branches; kept as is. Its block in `public/.htaccess` is checked in step 4 |
| Production Phase 2A | already live; no action. Do not redeploy it |
| Production-specific files (`callMe.php` credentials, deleted `api.zip`) | never touched by this plan. Credentials move into `.env` at cut-over (gap G1) |
| Local runtime data | step 0 copies; step 1 uses a separate clone |
| Production runtime data | copied with no-overwrite at cut-over (list in `RESTRUCTURE_DEPLOYMENT_GAP_REPORT.md` G4; commands in `docs/PROJECT_STRUCTURE_DEPLOYMENT_AUDIT.md` section 5) |

## 5. Test environment

1. In cPanel create a subdomain (e.g. `new.eduportal.pk`) with Document Root `/home/smsknowc/eduportal_app/public`, PHP `ea-php81`. `public/.htaccess` already sends `X-Robots-Tag: noindex, nofollow` for non-production hosts.
2. Place the merged code there from a **ZIP built with `git archive`** (the cPanel Git remote is broken; do not point cPanel Git at the live folder).
3. Create `eduportal_app/.env` with `DB_HOST/DB_USER/DB_PASS/DB_NAME` (same DB values as production) and `AI_BLOG_SECRET` if used; `chmod 600`.
4. Copy runtime folders (no overwrite).
5. Run the checklist in `docs/PROJECT_STRUCTURE_DEPLOYMENT_AUDIT.md` section 7, plus: confirm `php -v` is 8.1 on the subdomain (resolves G3 and G9).
6. Use a copy of the database for any write test (form submissions, CMS edits), not production.

## 6. Production cut-over (only after explicit approval)

1. Full cPanel backup + DB dump; note the current Document Root and cron entries.
2. Re-copy runtime data (no overwrite), confirm `.env` is present.
3. Switch the domain's Document Root to `/home/smsknowc/eduportal_app/public`.
4. Change the three cron paths to `/home/smsknowc/eduportal_app/scripts/...` (schedules unchanged).
5. Purge Cloudflare; smoke test the 20 URLs, `/cms/` login, a form, `/api/v1/`, `/sitemap.xml`, `/robots.txt`; re-run the Phase 2A redirect checks (`www`, `/index.php`).

## 7. Risks and rollback

| Risk | Mitigation / rollback |
|---|---|
| Local runtime files deleted by a careless `revert`/`clean` | plan uses a fresh clone + step 0 copies |
| Revert conflicts or leaves a tracked runtime file | step 4 check; abort the branch and delete it (nothing pushed yet) |
| Merge result differs from `dca255d` | `git diff origin/restructure/public-layout` must show only the doc and the revert |
| Production has no `.env` (G1) | create it from the secure source before cut-over; test on the subdomain first |
| PHP is really 7.4 (G3, G9) | test on the subdomain; if 7.4, stop: the restructure needs 8.0+ code in `callMe.php` |
| Pulling into the live cPanel repo breaks the site (G6) | never "Update from Remote" or "Deploy HEAD" on the live path until docroot is confirmed |
| Bad PR merge | `git revert -m 1 <merge>` on `main`; tags `backup/main-2ce496e` and `backup/restructure-dca255d` keep both original heads |
| Cut-over failure | set Document Root back to the old folder, restore the old cron paths, purge Cloudflare. The old site is never modified |

## 8. Readiness

* **Ready for Git integration: yes**, via the sequence above (no conflicts expected, restructure verified, nothing destructive).
* **Ready for deployment / cut-over: no.** Open items: G1 (`.env` on production), G3/G9 (real PHP version), G4 (runtime copy), G5 (cron), G6 (docroot vs repo path), G7 (cPanel Git).
* Nothing has been implemented. Awaiting your approval for step 0 onward.
