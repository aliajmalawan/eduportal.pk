# Branch Comparison Report: `main` vs `restructure/public-layout`

Read-only analysis (`git log`, `git ls-tree`, `git diff`, `git reflog`, `git merge-tree`, `git archive` into a scratch folder outside the repo). No checkout, commit, push, merge, reset or file change was made in the repository. Secrets were not read or printed.

## 1. Heads and common ancestor

| Ref | Commit | Author / time | Message |
|---|---|---|---|
| `origin/main` = local `main` | `2ce496e` | ALI AJMAL AWAN, 2026-12-23 12:39 | Create SEO_PHASE_2A_DEPLOYMENT_READINESS.md |
| `origin/restructure/public-layout` = local | `dca255d` | ALI AJMAL AWAN, 2026-12-22 15:53 | website update |
| Common ancestor (`git merge-base`) | `de5e72b` | 2026-12-22 14:35 | Eduportal Website Update (**SEO Phase 2A**) |

Both branches contain Phase 2A (`de5e72b` is an ancestor of both).

## 2. Commits unique to each branch

| Branch | Commit | Effect (evidence: `git diff --shortstat`, `--name-status`) |
|---|---|---|
| `main` only | `d927371` 12-22 15:54 "Restructure project into public/ web root..." | **262 added files, 0 renames, 0 code moves.** All under `public/`: `assets/blog-thumbnail` 137, `assets/thumbnail` 68, `assets/team-photos` 30, `assets/video-testimonials` 16, `uploads/careers` 6, `assets/branding` 5. About 164 MB. |
| `main` only | `2ce496e` 12-23 12:39 | +1 file: `docs/SEO_PHASE_2A_DEPLOYMENT_READINESS.md` |
| `restructure/public-layout` only | `dca255d` 12-22 15:53 | 386 files changed (+1173 / -886). 11 added, 7 "deleted" (see note), 26 modified, 342 renames (243 at 100% similarity). This is the real restructure. |

Note on the 7 "D" entries (`ai-suite.php`, `executive-app.php`, `kuick-pay.php`, `onboarding-training.php`, `open-api.php`, `security-backups.php`, `staff-appraisal.php`): git did not pair them as renames, but the same names exist as `public/<name>.php` among the 11 added files. Nothing was lost.

## 3. Why `main` has 262 extra files under `public/`

Evidence chain (`git reflog`, newest last):

1. `HEAD@{5}` checkout main -> `restructure/public-layout`.
2. `HEAD@{4}` commit **`dca255d`** on `restructure/public-layout` at 15:53. This captured the staged renames and edits: all code files, but not files that the branch's `.gitignore` ignores.
3. `HEAD@{3}` checkout `restructure/public-layout` -> `main`. The working tree switched back to the old flat layout. Runtime folders under `public/` stayed on disk as untracked files (they are not part of either layout in git).
4. `HEAD@{2}` commit **`d927371`** on `main` at 15:54 (made by the assistant at the owner's request, using `git add -A`). `main`'s `.gitignore` is the old one, with no `/public/...` rules, so `add -A` picked up every runtime file. The renamed code was already committed on the other branch, so nothing of it entered `main`.

Reproduction: all 262 `public/` paths of `d927371` are matched (262/262) by the `.gitignore` of `dca255d`. On `main`'s old `.gitignore` none are. That is exactly why they were added on `main` and are absent from the restructure branch.

Consequences: the commit message of `d927371` is wrong (it does not restructure anything), and the earlier message "restructure pushed to main" was an error. On `main` the file sets of `public/` in the two branches are disjoint: 0 paths in common, 262 only in `main`, 266 only in the restructure.

## 4. Is `restructure/public-layout` complete?

Checked on an archive of `dca255d` extracted to a scratch folder (nothing checked out):

| Check | Result |
|---|---|
| Layout | root has only `.cpanel.yml .env.example .gitignore .htaccess README.md`; 266 files in `public/`, 42 in `app/`, 24 in `scripts/`, 35 in `database/`, 11 in `docs/`, 5 in `tests/` |
| All 53 root pages of `de5e72b` | present under `public/` (7 shown as D+A, see section 2) |
| `php -l` | 147 PHP files, 0 failures (PHP 8.2 locally, 8.1 not available) |
| Static `require`/`include` paths | 411 resolved; 1 unresolved = a docblock example in `app/partials/booklet-page.php` (not code) |
| Old `includes/` references | none in code. The `__DIR__ . '/includes/...'` hits are `public/cms/includes/` (CMS's own folder, valid) |
| Render smoke test via `php-cgi` with the local DB (read only) | `index`, `about`, `features`, `pricing`, `blog`, `sitemap`, `contact`, `faqs`: all produce output with 0 PHP errors or warnings, expected titles |
| Phase 2A content | present (ancestor `de5e72b`) |
| Runtime files tracked | none (`.gitignore` of `dca255d` ignores `/public/uploads/`, `/public/assets/{blog-thumbnail,team-photos,thumbnail,video-testimonials,case-study-thumbnail,branding}/`, `.env`, `error_log`) |
| Not re-run now | the API (209) and AI Blog (79 + 87) test suites. They passed before the commit; they write to the local DB, so they were not repeated in this read-only audit |

Answer: **yes, it contains the complete intended restructure.** It lacks only `docs/SEO_PHASE_2A_DEPLOYMENT_READINESS.md` (which exists only on `main`).

## 5. Merge feasibility (read-only simulation)

`git merge-tree <merge-base> origin/main origin/restructure/public-layout`: 0 conflicts, no "changed in both" files. A plain merge would work technically, **but** it would keep the 262 runtime files tracked (they are in `main`'s history and tree). They must be removed first (see recovery plan).
