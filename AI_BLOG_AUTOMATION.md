# AI Blog Automation

Weekly pipeline: **research → AI article → featured image → publish → verify**, run by server cron, managed from **CMS → Content → AI Blog Automation**.

## Architecture

| Part | File |
|---|---|
| Schema, settings, encrypted key storage, logging | `includes/aiblog/core.php` |
| OpenAI / Gemini / Claude services (text + image, retry, timeout, logging) | `includes/aiblog/providers.php` |
| RSS research, freshness + reachability checks, duplicate detection | `includes/aiblog/research.php` |
| Prompt, validation, sanitising, SEO fields, images, insert into `ep_blogs` | `includes/aiblog/content.php` |
| Jobs, locking, schedule, retry, verify, notifications | `includes/aiblog/pipeline.php` |
| Cron entry point | `scripts/ai-blog-cron.php` |
| Admin UI (permission `ai_blog.manage`) | `cms/ai-blog.php` |
| SQL for hosts without runtime CREATE | `scripts/add-ai-blog.sql` |
| Tests (mocked providers, real local site) | `tests/aiblog/run.php` |

New tables (existing tables are never altered; `ep_blogs` is only INSERTed into, and updated only for articles this system created):
`ep_ai_blog_settings`, `ep_ai_blog_jobs` (unique `job_key` = idempotency), `ep_ai_blog_provider_logs`, `ep_ai_blog_topic_history`. They are created automatically the first time the admin page or cron runs.

Also changed: `blog-post.php` now emits `BlogPosting` structured data, `og:type=article`, the post's cover image for sharing, `meta keywords`, and honours `canonical_url` when set (applies to every post, no data changed).
`sitemap.php` already lists published blogs from the database, so a new article appears in the sitemap automatically.

### How a run works
1. **Research** – reads the configured RSS/Atom feeds, keeps items with a real publication date within *Max source age* (default 21 days), drops anything already covered (topic history, existing blog titles, ≥60 % title similarity, same URL), fetches each source page (must answer HTTP 200 with enough text). Nothing is invented: the AI only sees these verified excerpts.
2. **Generate** – primary provider, then fallback provider. Output must be JSON; it is validated (word range, ≥4 H2, conclusion, FAQ with ≥3 questions, ≥1 verified source link, ≥2 valid internal links, title not a near-duplicate). Any external link that is not one of the verified source URLs is removed. One corrective retry feeds the validation error back to the model.
3. **Image** – the prompt is built from *this article's* title, focus keyword and a topic-specific concept (a concept that shares no vocabulary with the article is discarded; the prompt forbids text, logos and generic dashboards). OpenAI `gpt-image-2.6-flare` (or Gemini) → 1200×630 featured + 600×400 card JPEG (+WebP) in `assets/blog-thumbnail/`, verified (JPEG, exact size, file present) and later checked at its public URL. If generation or verification fails the job is recorded as **`image_status = failed`** with the real error (Logs tab → *Featured image generation*, plus email), and a neutral category placeholder drawn locally is used — never the generic EduPortal banner and never reported as success. Fix it later with **Generated Blogs → image button** (replaces only the image) or `php scripts/ai-blog-audit.php --regenerate-image <id|slug>`.
4. **Publish** – inserts into `ep_blogs` (status `published` or `draft` depending on *Automatic publishing*), saves SEO title, meta description, keywords, canonical URL; records topic history; fires the existing `blog.created/published` webhooks.
5. **Verify** – requests the public URL (must be 200 and contain the title) and checks `sitemap.xml` lists it.

SEO alt text is stored on the job (`image_alt`) and used by `blog-post.php`; other posts keep the title as alt.

## Setup

1. Upload the files listed in the deployment section; run `scripts/add-ai-blog.sql` in phpMyAdmin **only if** the DB user cannot create tables (otherwise it is automatic).
2. In CMS → **AI Blog Automation → AI API Settings** paste the keys (or put `OPENAI_API_KEY`, `GEMINI_API_KEY`, `ANTHROPIC_API_KEY` in the server `.env`). Press **Test** for each provider. API keys come from each provider's developer console – a ChatGPT/Claude/Gemini *subscription* does not include API access.
3. **Automation Settings**: choose providers, models, categories, schedule (default Monday 10:00 Asia/Karachi), tick *Enable*. Set a failure-notification email.
4. Add the cron job (below).
5. Press **Generate now** once and check the result before relying on the schedule.

Recommended: set `AI_BLOG_SECRET` in `.env` (any long random string). Without it the encryption key is derived from the DB credentials. If you change it later, re-enter the saved keys.

Models are plain text fields (defaults: `gpt-4.1`, `gemini-2.5-flash`, `claude-sonnet-5-5`, image `gpt-image-2.6-flare` / `gemini-2.5-flash-image`). Provider model names change over time — **Test** warns when the configured model is not in the provider's list.

## cPanel cron

Run **hourly**. The script itself decides (Asia/Karachi, from the settings) whether the weekly job is due, so it does not matter that cPanel cron uses the server's timezone, and failed jobs are retried by the same schedule.

```
0 * * * *  /usr/local/bin/ea-php81 /home/smsknowc/public_html/scripts/ai-blog-cron.php >> /home/smsknowc/ai-blog-cron.log 2>&1
```

(Use the same PHP path as your existing `webhook-worker.php` job; adjust the home path if the site root differs.)
If you prefer a literal weekly cron and the server clock is UTC: `0 5 * * 1 …` (Monday 10:00 PKT = 05:00 UTC); retries then only happen on that day, so hourly is preferred.

If you enable automation after Monday 10:00, the current week's article is "due" and will be generated at the next hourly tick.

Manual: `php scripts/ai-blog-cron.php --force` (one manual run), `--status` (enabled / next run).

Safety: MySQL named lock (no overlapping runs), unique job key per ISO week (one scheduled article per week even if cron fires twice), jobs stuck in *running* >30 min are marked failed and retried, up to *Max attempts* with increasing delay, email on final failure, 5 manual generations/hour limit.

## Admin usage
* **Overview** – status, next run, cron heartbeat, last job, *Generate now*.
* **Generated Blogs** – every job with stage statuses; *Edit* (opens the normal blog editor), *Approve* (drafts), *Retry* (failed), *Regenerate* (same URL, new text/image), *Delete* (confirmation).
* **Logs** – every provider call: latency, HTTP status, tokens, error.
* **Analytics** – totals, success rate, provider usage, monthly history.
* **Switching providers** – change Primary/Fallback in Automation Settings; no code change.

## Troubleshooting
| Symptom | Check |
|---|---|
| "No AI provider selected / key not configured" | AI API Settings; Test button |
| "Research found no recent items" | Feeds blocked/changed – edit the feed list; raise *Max source age* |
| "none were new, reachable and verifiable" | All recent items already covered – add feeds or wait |
| "Word count … outside" repeatedly | Try a stronger model or widen min/max words |
| Published but "not verified" | Public URL not 200 / sitemap cache – open the URL; check `.htaccess` |
| Cron heartbeat says "never" | Cron path wrong; run the command by hand in cPanel Terminal |
| 403/401 from a provider | Key revoked, billing not enabled, or model not available to the key |

## Tests
`php tests/aiblog/run.php` (local DB only; provider/feed HTTP is mocked, the local site is real; cleans up after itself).

## Auditing an article / testing images
* CMS: **Generated Blogs → Audit** (SEO lengths, canonical, OG, BlogPosting schema, sitemap, structure, every source link fetched live, image files + public URL, duplicates).
* CLI: `php scripts/ai-blog-audit.php <id|slug>`; `--test-image` makes one real image request (nothing published); `--regenerate-image <id|slug>`.
* Schema v2 adds `image_model`, `image_path`, `image_alt`, `image_error` to `ep_ai_blog_jobs`; they are added automatically (no SQL needed).

## Premium editorial & visual layer (v4)

Pipeline per article: research → **editorial write** → validate → **editorial review → revisions → quality score** → **art direction** → image (generate → vision review → optional one regeneration → brand composition → verify) → publish **or save as draft** → verify.

**Writing.** `includes/aiblog/editorial.php` holds the editor-in-chief prompts (varied voice, concrete examples, no invented numbers/quotes, structure chosen per topic: FAQ and tables only when useful; "Conclusion" need not be the heading, but a meaningful closing section and a final *Sources* section are required).

**Checks (deterministic, no API):** repeated sentence/paragraph openers, repeated 5-word phrases, generic introductions, stock-phrase density (a couple are tolerated — nothing is banned mechanically), monotonous rhythm, generic/duplicate/empty headings, list-heavy text, source verification (cited URLs must be research sources; figures, years and quotations must appear in the source text), SEO signals. **AI editor:** a second model pass scores naturalness, tone, repetition, factual consistency, readability, introduction, headings, conclusion, SEO and source accuracy and gives rewrite instructions; up to *Max revisions* rewrites are attempted, a revision that scores lower is discarded. If the AI editor is unavailable or answers malformed JSON its status is **skipped** (never "passed"). These are quality signals; they are **not** an AI-detector score and do not prove human authorship.

**Gate.** Overall text score (originality/usefulness, research reliability, naturalness, tone, depth, SEO — 0-10) must reach *Min text quality score* (default 7.0), no dimension may be < 5, sources must not be "failed", and the image score must reach *Min image score* (default 6.5) with a successful image. Otherwise the article is saved as a **draft** with `draft_reason`, is not in the sitemap/listing, and can be inspected in **AI Blog Automation → Review** and approved manually. Regenerating an already-published article never replaces it with a version that fails the gate.

**Images.** `includes/aiblog/visual.php`: art direction (style A Premium Editorial Cover, B Corporate Editorial Photography, C Professional Technology Illustration, D Premium Infographic, E Conceptual Technology Artwork; concept, audience, storytelling, composition, lighting, palette, headline, branding, purpose) is written per article and avoids repeating the previous cover's style. The image model creates artwork only (no text). Headline (styles A/E), category chip and the **real EduPortal logo** (`assets/logo.jpg`, proportional scale) are then composed with GD using Inter (`assets/fonts/`, SIL OFL). Outputs: 1200×630 featured + 600×400 card, JPEG + WebP, SEO file names, descriptive alt text. Vision review (relevance/design) triggers at most one corrective regeneration.

**Inline visuals.** The writer may return a `visual` (process steps or bar chart). It is rendered server-side only when valid, and a chart only when every plotted number appears in the sources.

**Settings** (Automation Settings → Editorial quality & visuals): quality gate, AI editorial review, max revisions, thresholds, AI art direction, brand composition, image review, in-article visuals. **Tests:** `php tests/aiblog/run.php` (plumbing, 79 checks) and `php tests/aiblog/editorial.php` (editorial/visual layer, all AI calls mocked).

## Real-world validation runner (`scripts/ai-blog-validate.php`)

Runs the complete pipeline once with the **real** providers (research → write → editorial review/revisions → art direction → image → vision review → composition → scoring) and **always leaves the article as a draft**. Use it before relying on scheduled publishing, or after changing models/thresholds.

```
# 1. Preflight — read-only, no API call, nothing written
APP_ENV=local php scripts/ai-blog-validate.php

# 2. One real validation run (BILLED API calls, several minutes). The article stays a draft.
APP_ENV=local php scripts/ai-blog-validate.php --confirm-real-api
#    optional: --category="Education Technology"
#    on a live server (not local): add --allow-production, e.g.
#    /usr/local/bin/ea-php81 scripts/ai-blog-validate.php --confirm-real-api --allow-production
```
PowerShell: `$env:APP_ENV='local'; C:\xampp\php\php.exe scripts\ai-blog-validate.php --confirm-real-api`.

**Guarantees.** `auto_publish` and every other setting are neither read for this decision nor changed; the job key starts with `validate-`, which forces draft status even when all checks pass. No webhooks are emitted. Cron ignores these jobs (no retries, no pickup of queued/stuck ones), and the admin Retry/Regenerate refuses them, so a failed validation can never trigger repeat API costs. One validation at a time (MySQL lock `ep_ai_blog_run` plus a running-job check), at most 3 per hour. Existing articles, topic history, settings and cron configuration are never modified. The topic used is recorded in topic history so the scheduled run will not duplicate it.

**Output.** Preflight settings, job fields, editorial scores/log/findings, art direction, image score and composition flags, every provider call (purpose, model, HTTP status, latency, tokens, error) and safety checks (blog is `draft`, public URL 404, absent from sitemap). Inspect the result in **CMS → AI Blog Automation → Review**. Approving or deleting it is a manual decision (the validation script never does either).
