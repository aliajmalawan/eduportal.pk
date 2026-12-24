# SEO Phase 2B: Recommendations

Nothing here is implemented. Wait for approval. Evidence for each item is in `SEO_PHASE_2B_AUDIT_REPORT.md`; IDs match `SEO_PHASE_2B_ISSUES.csv`.

## Suggested order

| Step | ID | Action | Impact | Complexity | Needs approval |
|---|---|---|---|---|---|
| 0 | P2B-001 | **Applicant files on public GitHub.** Decide: are the CV PDF and photo real? Remove `public/uploads/careers/*` from `main` and, if real, from history (needs a history rewrite and a force-push), tell the candidate if required, and add `public/uploads/` ignore rules. | Privacy / legal | Medium | Yes (history rewrite) |
| 1 | repo | **Fix `main`.** `main` is the old layout plus 262 runtime files. Decide whether the real restructure branch (`restructure/public-layout`, `dca255d`) should be merged, and clean `public/` from `main`. | Correct base for all fixes | Medium | Yes |
| 2 | P2B-002 | Copy the 25 missing `assets/blog-thumbnail` files to production without overwriting. Recheck `og:image`. | High: images, social previews | Low | Yes (file upload) |
| 3 | P2B-004, P2B-007 | Article body headings to `h2`/`h3`. Use the article image in Article JSON-LD. | Medium | Low to Medium | Yes |
| 4 | P2B-003 | Profile slow TTFB (enable timing log, check the `session_start()` and DB cost). Then add anonymous-page caching. | High for LCP and crawling | Medium | Yes (session and cache are protected areas) |
| 5 | P2B-005 | 301 for `.php` duplicate and trailing-slash variants where a clean URL exists. | Medium | Medium | Yes |
| 6 | P2B-006 | Decide the URL scheme (`/about` and `/blog/<slug>`). If yes: new routes, 301s from old URLs, update canonicals and sitemap in one release. | Medium | High | Yes (URL structure) |
| 7 | P2B-010, 011, 014, 015 | Low-priority hygiene: single http-www hop, `Options -Indexes`, update robots after cut-over, confirm PHP runtime. | Low | Low | Yes |

## Data needed first

* Search Console exports (AUDIT_REPORT section 5.1).
* A PageSpeed API key or PSI/GSC Core Web Vitals results for the 7 pages (section 5.2).

## Do not do

* Do not run "Update from Remote" or "Deploy HEAD Commit" on the server until the repository state in step 1 is clear.
* Do not change URL structure without redirects.
* Do not touch AI Blog Automation, WhatsApp, cron or the database for Phase 2B.
