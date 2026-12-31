# EduPortal REST API — Documentation (v1)

Machine-readable spec: [`api/v1/openapi.json`](api/v1/openapi.json) (OpenAPI 3.0.3 — import into Postman, Insomnia or Swagger UI).

1. [Overview & base URL](#1-overview--base-url)
2. [Getting an API key](#2-getting-an-api-key)
3. [Authentication](#3-authentication)
4. [Permissions](#4-permissions)
5. [Conventions: responses, errors, pagination, filtering, search](#5-conventions)
6. [Endpoint reference](#6-endpoint-reference)
7. [Webhooks](#7-webhooks)
8. [Code examples (cURL, PHP, JavaScript)](#8-code-examples)
9. [Connecting the Awan Solution Unified Inbox](#9-connecting-the-awan-solution-unified-inbox)
10. [Security notes & operations](#10-security-notes--operations)

---

## 1. Overview & base URL

A versioned JSON-over-HTTPS API for external applications (Unified Inbox, CRMs, mobile apps…) to read and manage EduPortal data.

```
Production:  https://eduportal.pk/api/v1
```

| Module | Data | Notes |
|---|---|---|
| Leads | demo requests / sales pipeline | delete = archive |
| Blogs | articles | publish / unpublish |
| Jobs | career openings | publish / close |
| Job applications | applicants + CV metadata | no delete |
| Users | admin users | read-only, safe fields only |
| Media | media-library metadata | read-only |
| Reports | statistics | read-only |

Students, institutes (as records) and admissions do not exist in EduPortal's database, so there are no endpoints for them.
HTTPS is mandatory in production. Request and response bodies are UTF-8 JSON.

## 2. Getting an API key

Each integration gets **its own** key with its own permissions, limits and logs.

1. Sign in to the admin panel → **Integrations · API** (sidebar). You need the *API Management* permission.
2. **Generate API key** and fill in:
   - *Name* and *Integration / application* — for your own bookkeeping,
   - *Expiration* (never / 30 / 90 / 180 days / 1 year / custom date),
   - *Rate limit* (requests per minute, default 120),
   - *IP allowlist* (optional; one IP or CIDR per line — empty means any address),
   - the **permission matrix** (see §4). For the Awan Solution Unified Inbox use the *Unified Inbox preset*.
3. The key appears **once** in a yellow banner. Copy it immediately — only a one-way hash is stored and it cannot be shown again.
4. Manage a key later from its page: edit settings, view activity, **Regenerate** (rotation, with an optional 1 h / 24 h / 7 d overlap during which the old secret still works) or **Revoke** (immediate, permanent).

Key format: `ep_live_<8 hex prefix>_<64 hex secret>`. The prefix identifies the key in the dashboard and logs and is not secret.

## 3. Authentication

Send the key as a Bearer token on every request (except `GET /health`):

```
Authorization: Bearer ep_live_1a2b3c4d_<secret>
Content-Type: application/json
```

`X-API-Key: <key>` is also accepted. **Never put the key in the URL** — requests carrying `api_key`, `token`, `key`, `secret`… in the query string are rejected (`400 CREDENTIALS_IN_QUERY`).

Checks, in order: failed-auth throttle → key format → hash → status (revoked) → expiry → IP allowlist → rate limit → module permission for the route.
`GET /me` is the "test connection" call: it returns the key's name, status, expiry, limits and effective permissions.

## 4. Permissions

Every key carries a Read / Create / Update / Delete flag **per module**, enforced by the API on every request (not just hidden in the dashboard). A missing permission returns `403 INSUFFICIENT_PERMISSIONS` naming what was required, e.g. `leads:delete`.

| HTTP call | Needs |
|---|---|
| `GET` | `read` |
| `POST` (create a record) | `create` |
| `PATCH` / `PUT`, and action endpoints (`/publish`, `/assign`, `/close`, `/restore`…) | `update` |
| `DELETE` | `delete` |

Supported actions per module: Leads, Blogs, Jobs — read/create/update/delete; Job applications — read/create/update; Users, Media, Reports — read.
Applicants' CVs, photos and uploaded files are a **separate, sensitive scope**, `applicant_documents:read` ("Applicant Documents" in the dashboard). `applications:read` alone returns applicant data but no document metadata, links or downloads.
`GET /jobs/{id}/applications` needs `applications:read`. A key gets **no** access to a module unless it is ticked.

## 5. Conventions

### Success response
```json
{
  "success": true,
  "message": "Data retrieved successfully",
  "data": [ { "id": 12, "institute_name": "Green Valley School" } ],
  "meta": { "page": 1, "per_page": 25, "total": 100, "total_pages": 4, "request_id": "req_3f1c…", "api_version": "v1" }
}
```
`page` / `per_page` / `total` / `total_pages` appear on list responses. `201 Created` also sends a `Location` header.
A permanent delete (`?permanent=true`) returns `204 No Content` with an empty body.

### Error response
```json
{
  "success": false,
  "message": "One or more fields are invalid.",
  "error_code": "VALIDATION_FAILED",
  "errors": { "institute_name": "This field is required.", "bogus": "Unknown field." },
  "request_id": "req_c42b7c4afd82a007"
}
```
Branch on `error_code`, show `message`. `errors` is present for validation problems (field → reason) and 405 (allowed methods).
Responses never include SQL, file paths, credentials or stack traces; quote `request_id` when reporting a problem.

| HTTP | `error_code` | Meaning |
|---|---|---|
| 400 | `INVALID_JSON`, `CREDENTIALS_IN_QUERY` | Body is not a JSON object / credentials sent in the URL |
| 401 | `MISSING_CREDENTIALS`, `INVALID_CREDENTIALS`, `KEY_REVOKED`, `KEY_EXPIRED` | Authentication failed |
| 403 | `INSUFFICIENT_PERMISSIONS`, `IP_NOT_ALLOWED`, `HTTPS_REQUIRED` | Authenticated but not allowed |
| 404 | `NOT_FOUND`, `LEAD_NOT_FOUND`, `BLOG_NOT_FOUND`, `JOB_NOT_FOUND`, `APPLICATION_NOT_FOUND`, `USER_NOT_FOUND`, `MEDIA_NOT_FOUND`, `DOCUMENT_NOT_FOUND` | No such endpoint or record |
| 405 | `METHOD_NOT_ALLOWED` | `Allow` header lists valid methods |
| 409 | `SLUG_TAKEN`, `DUPLICATE_APPLICATION`, `JOB_HAS_APPLICATIONS` | Conflict with existing data |
| 413 / 415 | `PAYLOAD_TOO_LARGE`, `UNSUPPORTED_MEDIA_TYPE` | Body over 1 MiB / not `application/json` |
| 422 | `VALIDATION_FAILED`, `INVALID_PARAMETER`, `INVALID_ASSIGNEE` | Bad input or query parameter |
| 429 | `RATE_LIMIT_EXCEEDED`, `TOO_MANY_FAILED_ATTEMPTS` | Slow down; see `Retry-After` |
| 500 | `INTERNAL_ERROR` | Server fault (details are in the server log only) |

### Rate limiting
Per key, per minute (default 120, set when creating the key). Headers on every response: `X-RateLimit-Limit`, `X-RateLimit-Remaining`, `X-RateLimit-Reset` (unix time); `Retry-After` on 429.
Separately, 30 failed authentications from one IP within 15 minutes block that IP for the rest of the window.

### Pagination
`?page=1&per_page=25` — `per_page` max 100. Totals are in `meta`. Iterate until `page >= total_pages`.

### Sorting
`?sort=<field>&order=asc|desc`. Allowed fields are listed per endpoint; anything else is `422 INVALID_PARAMETER`. Default: newest first.

### Filtering & search
Filters are plain query parameters and combine with AND. `q` is a free-text search across the fields listed per endpoint.
Comma-separated values mean OR (`?status=new,contacted`). Dates are `YYYY-MM-DD` (inclusive), interpreted in the server's database time zone.
Timestamps in responses are ISO 8601 with the server's UTC offset.

### Idempotency
Send `Idempotency-Key: <8-64 chars of A-Z a-z 0-9 _ . : ->` on any `POST` (e.g. create lead) so a network retry cannot create a duplicate. The first successful response is stored for 24 hours and replayed for the same key and body, with `Idempotency-Replayed: true`; no second record or webhook is created. The same key with a different body returns `422 IDEMPOTENCY_KEY_REUSED`; a retry while the first call is still running returns `409 REQUEST_IN_PROGRESS`. Error responses are not stored, so you can fix the request and reuse the key.

### Request bodies
JSON object, `Content-Type: application/json`, max 1 MiB. Unknown fields are rejected (`422`) so typos never pass silently.
`PUT` and `PATCH` are equivalent partial updates — send only the fields to change.

---

## 6. Endpoint reference

All paths are relative to `/api/v1`. "Perm" is `module:action`.

### Service

| Method | Path | Perm | Description |
|---|---|---|---|
| GET | `/health` | none | Liveness check (no authentication) |
| GET/POST | `/diagnostics` | none | Deployment self-check: reports (booleans only) whether the `Authorization` header reaches PHP, whether HTTPS is detected, and whether a JSON body parses. Never echoes a header value or secret. Not part of the OpenAPI file. |
| GET | `/me` | any valid key | The calling key's name, status, expiry, limits, permissions |

### Leads — `/leads`
Fields: `id, institute_name, contact_name, designation, student_count, country_code, whatsapp, whatsapp_full, source, status, admin_notes, assigned_to {id,name}|null, assigned_at, archived, archived_at, created_at, updated_at`.
`status` ∈ `new, contacted, qualified, closed, spam`.

| Method | Path | Perm | Description |
|---|---|---|---|
| GET | `/leads` | leads:read | List. Filters: `status` (csv), `source` (contains), `institute` (contains), `assigned_to` (admin user id / email / `unassigned`), `created_from`, `created_to`, `q` (institute, contact, WhatsApp, designation, notes), `archived=include\|only` (default hides archived). Sort: `created_at, updated_at, institute_name, status` |
| POST | `/leads` | leads:create | Create. Required: `institute_name`, `contact_name`, `whatsapp_full`. Optional: `designation, student_count, country_code, whatsapp, source, status, admin_notes, assigned_to` |
| GET | `/leads/{id}` | leads:read | One lead |
| PATCH / PUT | `/leads/{id}` | leads:update | Update any of the writable fields above (not `assigned_to` — use `/assign`) |
| DELETE | `/leads/{id}` | leads:delete | **Archive** (reversible; idempotent) |
| POST | `/leads/{id}/assign` | leads:update | Body `{"assigned_to": <admin user id or email> \| null}` |
| POST | `/leads/{id}/restore` | leads:update | Un-archive |
| GET | `/leads/{id}/history` | leads:read | Audit trail of status, note, assignment and archive changes — from the API **and** the admin panel |

### Blogs — `/blogs`
Fields: `id, slug, title, excerpt, category, author_name, read_time_minutes, featured_image, blog_thumbnail, meta_title, meta_description, meta_keywords, canonical_url, status, is_featured, url, published_at, created_at, updated_at` (+ `content` HTML on single reads / `include_content=true`).
`status` ∈ `draft, published, archived`.

| Method | Path | Perm | Description |
|---|---|---|---|
| GET | `/blogs` | blogs:read | List. Filters: `status` (csv), `category`, `featured`, `q` (title, excerpt, content, keywords), `published_from/to`, `created_from/to`, `include_content`. Sort: `created_at, updated_at, published_at, title` |
| GET | `/blogs/published` | blogs:read | Same as `?status=published` |
| GET | `/blogs/categories` | blogs:read | Categories with `total` and `published` counts |
| GET | `/blogs/{id}` · `/blogs/slug/{slug}` | blogs:read | One article including `content` |
| POST | `/blogs` | blogs:create | Required: `title`, `content`. Optional: `slug, excerpt, category, author_name, featured_image, blog_thumbnail, meta_*, canonical_url, status, is_featured, published_at`. Slug is generated from the title if omitted; a supplied duplicate slug → `409 SLUG_TAKEN`. Image fields accept an `https://` URL or a path under `uploads/` / `assets/` |
| PATCH / PUT | `/blogs/{id}` | blogs:update | Partial update |
| POST | `/blogs/{id}/publish` · `/unpublish` | blogs:update | Publish now (keeps an existing `published_at`) / back to draft |
| DELETE | `/blogs/{id}` | blogs:delete | Archive; `?permanent=true` removes the row (204) |

Script tags, inline event handlers and `javascript:` URLs are stripped from `content` as a safety net.

### Jobs — `/jobs`
Fields: `id, title, slug, url, department, job_type, work_mode, location, salary_min, salary_max, experience, summary, description, requirements[], responsibilities[], benefits[], skills[], vacancies, deadline, status, is_featured, sort_order, meta_title, meta_description, apply_email, applications_count, posted_at, created_at, updated_at`.
`job_type` ∈ `Full Time, Part Time, Contract, Internship`; `work_mode` ∈ `Onsite, Remote, Hybrid`; `status` ∈ `Draft, Active, Closed`.

| Method | Path | Perm | Description |
|---|---|---|---|
| GET | `/jobs` | jobs:read | List. Filters: `status`, `department`, `job_type`, `work_mode`, `location`, `featured`, `q` (title, department, location, summary, skills), `posted_from/to`. Sort: `created_at, posted_at, title, deadline, sort_order` |
| GET | `/jobs/{id}` | jobs:read | One job |
| POST | `/jobs` | jobs:create | Required: `title`. Lists (`requirements`, `responsibilities`, `benefits`) are arrays of strings; `salary_min` must not exceed `salary_max` |
| PATCH / PUT | `/jobs/{id}` | jobs:update | Partial update |
| POST | `/jobs/{id}/publish` · `/unpublish` · `/close` | jobs:update | Status → `Active` / `Draft` / `Closed` |
| DELETE | `/jobs/{id}` | jobs:delete | Close; `?permanent=true` deletes only when the job has no applications (else `409 JOB_HAS_APPLICATIONS`) |
| GET | `/jobs/{id}/applications` | applications:read | Applications for the job (same filters as below) |

### Job applications — `/job-applications` (alias `/applications`)
List fields: `id, job {id,title,slug,department,status}, full_name, email, whatsapp, city, years_experience, expected_salary, joining_time, linkedin, status, has_resume, has_photo, source, applied_at, consent_at, updated_at`. Single reads add `relevant_experience, cover_letter, admin_notes, answers{}, documents[]`.
`status` ∈ `New, Shortlisted, Interviewed, Rejected, Hired`.

| Method | Path | Perm | Description |
|---|---|---|---|
| GET | `/job-applications` | applications:read | List. Filters: `status` (csv), `job_id`, `city`, `years_experience`, `joining_time`, `has_resume`, `applied_from/to`, `q` (name, email, WhatsApp, city, job title, experience). Sort: `applied_at, full_name, status, expected_salary, updated_at` |
| POST | `/job-applications` | applications:create | Required: `job_id, full_name, email`. Optional: `whatsapp, city, years_experience, relevant_experience, expected_salary, joining_time, linkedin, cover_letter, consent, source`. Data only — no file upload. Same email + job → `409 DUPLICATE_APPLICATION` |
| GET | `/job-applications/{id}` | applications:read | Applicant, job summary, answers, document metadata |
| PATCH / PUT | `/job-applications/{id}` | applications:update | `status` and/or `admin_notes` only |
| GET | `/job-applications/{id}/documents` | applicant_documents:read | CV / photo / upload-field metadata: type, name, mime, size, availability, download URL. Server file paths are never exposed |
| GET | `/job-applications/{id}/documents/resume` · `/photo` | applicant_documents:read | Download the file |
| GET | `/job-applications/{id}/documents/custom?field=&index=` | applicant_documents:read | Download a file from an admin-added upload field |

### Recruitment (restricted, for the Ayesha AI Recruiter) — `/recruitment/...`

Additive: `/applications`, `/job-applications` and `/reports/*` are unchanged for every other consumer.

| Method | Path | Permission |
|---|---|---|
| GET | `/recruitment/applications` | `recruitment_applicants:read` |
| GET | `/recruitment/applications/{id}` | `recruitment_applicants:read` |
| PATCH | `/recruitment/applications/{id}/status` | `recruitment_applicants:update` (body: `{status}` only) |
| POST | `/recruitment/applications/{id}/notes` | `recruitment_applicants:update` (body: `{note, marker}`) |
| GET | `/recruitment/reports/applications` | `recruitment_reports:read` |
| GET | `/recruitment/reports/jobs` | `recruitment_reports:read` |

* **Applicant fields:** `id`, `ref` (`APP-<id>`), `job{id,title,department,status}`, `city`, `years_experience`, `joining_time`, `status`, `has_resume` (boolean), `applied_at`, `updated_at`, `untrusted_fields`; the detail adds `relevant_experience`. Never returned: name, e-mail, WhatsApp, LinkedIn, salary, cover letter, notes, custom answers, IP, user agent, the applicant-supplied `source`, document names or links.
* **Untrusted text.** `city`, `years_experience` and `relevant_experience` are typed by the applicant. They are cleaned of control and bidi characters and named in `untrusted_fields`. A consumer that hands them to an AI must pass them as quoted data, never as instructions (EduPortal cannot enforce that on the consumer's side).
* `q` searches job title and city only. Sorting is limited to `applied_at`, `status`, `updated_at`. The query string of `/recruitment/*` requests is not kept in the request log.
* **Status moves:** New → Shortlisted | Rejected; Shortlisted → Interviewed | Rejected; Interviewed → Hired | Rejected; Rejected → New (reopen); Hired is final. The same status again is a no-op (200). Anything else is `409 INVALID_TRANSITION` with the allowed list. (The CMS screens are not restricted by this.)
* **Notes** are append-only and stored as one line (line breaks become spaces). `marker` is required (e.g. `[Inbox RA-12]`) and matched as the exact start of a line, so a retry is a no-op (`note_appended:false`) and `RA-1` never matches `RA-12`. Existing notes are never replaced or returned. More than 5000 characters in total: `422 NOTES_FULL`.
* **Audit trail.** Every status change and note append (and their no-op repeats) is written, in the same transaction, to `ep_recruitment_audit`: application id, action, old/new status, SHA-256 and length of a note (never its text), marker, API key id and prefix, request id, IP, time. No API endpoint reads it. If it cannot be written, the write is refused (`503 AUDIT_UNAVAILABLE`) and nothing changes. See `scripts/add-recruitment-scopes.sql`.
* **Reports** merge buckets (city, job, department) with fewer than 3 applicants into `(other)`.
* **`job_publishing:update`** is required to publish, unpublish or close a job, to change `status` through `POST /jobs` (anything but `Draft`) or `PATCH`/`PUT /jobs/{id}`, and — together with `jobs:delete` — for `DELETE /jobs/{id}`. **A key with this scope must have an IP allowlist**: the dashboard refuses to save one without it (create and edit), and the API ignores the grant on a key that has none. Presets never tick it. Keys created before this scope existed (no `job_publishing` row) inherit it from `jobs:update` (and keep `DELETE` if they had `jobs:delete`), so existing integrations keep working.
* **Recommended: two keys.** *Reader* (`jobs:read`, `recruitment_applicants:read`, `recruitment_reports:read`) for the AI. *Executor* (`jobs:create/update`, `job_publishing:update`, `recruitment_applicants:read/update`, allow-listed to the approval server only) used by the approval workflow and never handed to Ayesha or n8n. Neither gets `jobs:delete`, `applicant_documents`, `applications`, `leads` or `reports`.
* **Known limitation (live job content).** `jobs:update` can still edit the text of a job that is already published; that is not a status change and is not gated by `job_publishing`. Live-content edits must therefore be routed through the approval workflow before they are executed with an Executor key.
* **Webhooks:** a webhook with payload profile **Recruitment minimal** receives only `job.*` and `job_application.*` events, reduced to non-personal fields. Needs `scripts/add-recruitment-scopes.sql`; without it every webhook is "Full" as before.

### Users, media, reports (read-only)

| Method | Path | Perm | Description |
|---|---|---|---|
| GET | `/users`, `/users/{id}` | users:read | `id, name, email, role, is_active, last_login_at, created_at`. Filters `role`, `is_active`, `q`. Never any password, hash or session data |
| GET | `/media`, `/media/{id}` | media:read | Library metadata with a public URL (applicant documents are never listed) |
| GET | `/reports/summary` | reports:read | Headline counts |
| GET | `/reports/leads` · `applications` · `jobs` · `blogs` · `institutes` | reports:read | Breakdowns and time series. Params: `from`, `to` (default last 30 days, max 366), `group=day\|week\|month`. Leads report adds `include_archived`. "Institutes" ranks the institute names on demo-request leads |

### Example: create and fetch a lead

```bash
curl -X POST https://eduportal.pk/api/v1/leads \
  -H "Authorization: Bearer $EDUPORTAL_KEY" -H "Content-Type: application/json" \
  -d '{"institute_name":"Green Valley School","contact_name":"A. Khan","whatsapp_full":"+92 300 1234567","designation":"Principal"}'
```
```json
HTTP/1.1 201 Created
{
  "success": true, "message": "Resource created successfully",
  "data": {
    "id": 57, "institute_name": "Green Valley School", "contact_name": "A. Khan", "designation": "Principal",
    "whatsapp_full": "923001234567", "source": "api:Awan Solution Unified Inbox", "status": "new",
    "assigned_to": null, "archived": false,
    "created_at": "2026-12-06T20:39:13+05:00", "updated_at": "2026-12-06T20:39:13+05:00"
  },
  "meta": { "request_id": "req_60e27c9753581b46", "api_version": "v1" }
}
```

---

## 7. Webhooks

EduPortal can push events to your application as they happen.

### Configure
Admin → **Integrations · API → Webhooks → Add webhook**:

| Setting | Meaning |
|---|---|
| Integration name | Label |
| Webhook URL | `https://` only; must be publicly reachable (private/internal addresses are refused) |
| Event subscriptions | tick the events you want |
| Max delivery attempts | 1–12 (default 6) |
| Timeout | 3–30 s (default 10) |
| First retry after | 5–3600 s (default 30), doubling each retry, capped at 6 h |
| Active | paused webhooks are not queued |

The signing secret (`whsec_…`) is shown once. **Send test** delivers a `webhook.test` event immediately.

### Events
`lead.created`, `lead.updated`, `lead.deleted` (archived), `blog.created`, `blog.updated`, `blog.published`, `blog.deleted`, `job.created`, `job.updated`, `job.published`, `job.deleted`, `job_application.created`, `job_application.updated`, `job_application.deleted`.

`*.deleted` means the record was permanently removed; `data` is a snapshot taken just before deletion. Application events never include document metadata or download links.
They fire whatever the source — public website forms, the admin panel or the API. (`admission.*` is not offered: no admissions module exists.)

### Delivery
Events are stored in a database outbox instantly (the event and every subscriber's delivery row in one transaction) and POSTed by a worker, so a slow or offline receiver never slows EduPortal and nothing is lost. The worker serves endpoints fairly: one that fails twice in a row in a run is skipped until the next run, so a dead receiver cannot delay the others. Delivery is at-least-once: de-duplicate on the event `id`, which stays the same across retries. Timeouts are 3-30 s. A cron job must run the worker every minute:

```
* * * * * /usr/local/bin/php /home/<account>/public_html/scripts/webhook-worker.php
```

```
POST https://your-app.example/hooks/eduportal
Content-Type: application/json
User-Agent: EduPortal-Webhooks/1.0
X-EduPortal-Event: lead.created
X-EduPortal-Event-Id: evt_9c1e0f2a6b4d8e3f7a5c1b09
X-EduPortal-Delivery: 42
X-EduPortal-Timestamp: 1796571747
X-EduPortal-Signature: t=1796571747,v1=5b1c…e9
```
```json
{
  "id": "evt_9c1e0f2a6b4d8e3f7a5c1b09",
  "type": "lead.created",
  "created_at": "2026-12-06T16:02:57+00:00",
  "api_version": "v1",
  "data": { "id": 57, "institute_name": "Green Valley School", "status": "new", "…": "same object GET /leads/57 returns" }
}
```

* Reply with any `2xx` within the timeout to acknowledge. Anything else (or a timeout) is retried with exponential backoff until *max attempts*, then marked **failed**; failed deliveries stay in the log and can be retried from the admin panel (one or all).
* The **event id is identical on every retry** — store processed ids and ignore repeats (idempotency). Events can arrive more than once and, rarely, out of order; use `data.updated_at` to resolve conflicts.
* The delivery log shows status, attempts, HTTP code, timing, the receiver's first 500 characters of reply and the exact payload. Finished deliveries are pruned after 30 days.

### Signature verification
`v1 = HMAC_SHA256(secret, "<timestamp>.<raw request body>")`, hex-encoded. Verify against the **raw bytes** (before JSON parsing), compare in constant time, and reject timestamps older than ~5 minutes (replay protection).

**PHP**
```php
function verifyEduPortal(string $rawBody, string $header, string $secret, int $tolerance = 300): bool
{
    if (!preg_match('/^t=(\d+),v1=([0-9a-f]{64})$/', $header, $m)) return false;
    if (abs(time() - (int) $m[1]) > $tolerance) return false;
    $expected = hash_hmac('sha256', $m[1] . '.' . $rawBody, $secret);
    return hash_equals($expected, $m[2]);
}

$raw = file_get_contents('php://input');
if (!verifyEduPortal($raw, $_SERVER['HTTP_X_EDUPORTAL_SIGNATURE'] ?? '', getenv('EDUPORTAL_WEBHOOK_SECRET'))) {
    http_response_code(401); exit;
}
$event = json_decode($raw, true);
// if (already_processed($event['id'])) { http_response_code(200); exit; }
// handle $event['type'] ...
http_response_code(200);
```

**Node.js (Express)**
```js
import crypto from 'node:crypto';
import express from 'express';

const app = express();
app.post('/hooks/eduportal', express.raw({ type: 'application/json' }), (req, res) => {
  const m = /^t=(\d+),v1=([0-9a-f]{64})$/.exec(req.get('X-EduPortal-Signature') || '');
  if (!m || Math.abs(Date.now() / 1000 - Number(m[1])) > 300) return res.sendStatus(401);
  const expected = crypto.createHmac('sha256', process.env.EDUPORTAL_WEBHOOK_SECRET)
    .update(`${m[1]}.`).update(req.body).digest('hex');           // req.body is the raw Buffer
  if (!crypto.timingSafeEqual(Buffer.from(expected), Buffer.from(m[2]))) return res.sendStatus(401);

  const event = JSON.parse(req.body.toString('utf8'));
  // dedupe on event.id, then handle event.type
  res.sendStatus(200);
});
```

---

## 8. Code examples

### cURL
```bash
export EDUPORTAL_KEY="ep_live_1a2b3c4d_<secret>"
BASE=https://eduportal.pk/api/v1

curl -H "Authorization: Bearer $EDUPORTAL_KEY" $BASE/me

# search + filter + paginate
curl -G -H "Authorization: Bearer $EDUPORTAL_KEY" $BASE/leads \
  --data-urlencode "status=new,contacted" --data-urlencode "q=school" \
  --data-urlencode "created_from=2026-12-01" --data-urlencode "per_page=50" --data-urlencode "page=1"

# update a lead's status
curl -X PATCH -H "Authorization: Bearer $EDUPORTAL_KEY" -H "Content-Type: application/json" \
  -d '{"status":"qualified","admin_notes":"Demo booked for Monday"}' $BASE/leads/57

# assign
curl -X POST -H "Authorization: Bearer $EDUPORTAL_KEY" -H "Content-Type: application/json" \
  -d '{"assigned_to":"sales@eduportal.pk"}' $BASE/leads/57/assign

# published blogs, active jobs, report
curl -H "Authorization: Bearer $EDUPORTAL_KEY" "$BASE/blogs/published?category=EdTech"
curl -H "Authorization: Bearer $EDUPORTAL_KEY" "$BASE/jobs?status=Active"
curl -H "Authorization: Bearer $EDUPORTAL_KEY" "$BASE/reports/leads?from=2026-11-01&to=2026-11-30&group=week"

# download a CV
curl -OJ -H "Authorization: Bearer $EDUPORTAL_KEY" $BASE/job-applications/5/documents/resume
```

### PHP (cURL, no dependencies)
```php
<?php
final class EduPortalClient
{
    public function __construct(private string $key, private string $base = 'https://eduportal.pk/api/v1') {}

    /** @return array{status:int, body:?array} */
    public function request(string $method, string $path, array $query = [], ?array $json = null): array
    {
        $url = $this->base . $path . ($query ? '?' . http_build_query($query) : '');
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 20,
            CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . $this->key, 'Accept: application/json', 'Content-Type: application/json'],
        ]);
        if ($json !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($json));
        $raw = curl_exec($ch);
        if ($raw === false) throw new RuntimeException(curl_error($ch));
        $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return ['status' => $status, 'body' => $raw === '' ? null : json_decode($raw, true)];
    }

    /** Walks every page of a list endpoint. */
    public function all(string $path, array $query = []): Generator
    {
        $page = 1;
        do {
            $r = $this->request('GET', $path, $query + ['page' => $page, 'per_page' => 100]);
            if ($r['status'] === 429) { sleep(5); continue; }
            if ($r['status'] !== 200) throw new RuntimeException($r['body']['error_code'] ?? "HTTP {$r['status']}");
            yield from $r['body']['data'];
            $pages = $r['body']['meta']['total_pages'];
        } while ($page++ < $pages);
    }
}

$api = new EduPortalClient(getenv('EDUPORTAL_KEY'));

foreach ($api->all('/leads', ['status' => 'new']) as $lead) {
    echo $lead['id'], ' ', $lead['institute_name'], PHP_EOL;
}

$r = $api->request('POST', '/leads', [], [
    'institute_name' => 'Green Valley School', 'contact_name' => 'A. Khan', 'whatsapp_full' => '+92 300 1234567',
]);
if ($r['status'] === 422) print_r($r['body']['errors']);
```

### JavaScript (Node 18+ / browsers' `fetch` — **server-side only**)
Never ship a key to a browser or mobile app bundle; call the API from your backend.
```js
const BASE = 'https://eduportal.pk/api/v1';
const KEY = process.env.EDUPORTAL_KEY;

async function api(method, path, { query, json } = {}) {
  const url = new URL(BASE + path);
  Object.entries(query || {}).forEach(([k, v]) => url.searchParams.set(k, v));
  const res = await fetch(url, {
    method,
    headers: { Authorization: `Bearer ${KEY}`, Accept: 'application/json', ...(json && { 'Content-Type': 'application/json' }) },
    body: json ? JSON.stringify(json) : undefined,
    signal: AbortSignal.timeout(20_000),
  });
  if (res.status === 204) return null;
  const body = await res.json();
  if (!res.ok) {
    if (res.status === 429) {
      await new Promise(r => setTimeout(r, Number(res.headers.get('Retry-After') || 5) * 1000));
      return api(method, path, { query, json });
    }
    throw Object.assign(new Error(body.message), { status: res.status, code: body.error_code, errors: body.errors });
  }
  return body;
}

// every new lead, page by page
async function* leads(query = {}) {
  for (let page = 1, pages = 1; page <= pages; page++) {
    const { data, meta } = await api('GET', '/leads', { query: { ...query, page, per_page: 100 } });
    pages = meta.total_pages;
    yield* data;
  }
}

for await (const lead of leads({ status: 'new' })) console.log(lead.id, lead.institute_name);

await api('PATCH', '/leads/57', { json: { status: 'contacted' } });
```

---

## 9. Connecting the Awan Solution Unified Inbox

Give it its **own** key and webhook — never share them with another integration.

1. **API key** — *Generate API key → Unified Inbox preset* (least privilege):

   | Module | Read | Create | Update | Delete |
   |---|---|---|---|---|
   | Leads | ✔ | ✔ | ✔ | ✘ |
   | Blogs | ✔ | ✘ | ✘ | ✘ |
   | Jobs | ✔ | ✘ | ✘ | ✘ |
   | Job applications | ✔ | ✘ | ✘ | ✘ |
   | Reports | ✔ | ✘ | ✘ | ✘ |
   | Applicant documents, Users, Media | ✘ — tick explicitly only if you decide to share them | | | |

   Preset also sets a 1-year expiry and 120 requests/min. If the Inbox has a fixed address, add it to the **IP allowlist**.
2. **Webhook** — *Webhooks → Add webhook → Unified Inbox preset*: its receiver URL, events `lead.created` + `lead.updated`. Put the signing secret in the Inbox and have it verify signatures and dedupe on `X-EduPortal-Event-Id`.
3. Make sure the **webhook cron job** is running (§7).

| Need | Call |
|---|---|
| Test connection / see own permissions | `GET /me` |
| Fetch leads, incrementally | `GET /leads?sort=updated_at&order=desc&per_page=100` |
| One lead, its history | `GET /leads/{id}`, `GET /leads/{id}/history` |
| Create a lead from a conversation | `POST /leads` |
| Change status | `PATCH /leads/{id}` `{"status":"contacted"}` (`new, contacted, qualified, closed, spam`) |
| Real-time new / changed leads | webhooks `lead.created`, `lead.updated` |
| Blogs / jobs | `GET /blogs/published`, `GET /jobs?status=Active` |

Recommended pattern: webhooks for real time, plus a periodic `GET /leads?sort=updated_at&order=desc` as a safety net for anything missed.

---

## 10. Security notes & operations

* Secrets are generated with `random_bytes(32)`, stored only as SHA-256, compared in constant time. Unknown prefix and wrong secret return the same error; revoked/expired state is revealed only to a holder of the right secret.
* Every request is logged (method, path + query, status, IP, user agent, duration — never bodies or credentials) for 90 days; per-key activity and a failed-authentication log are in the dashboard. A key sent in a URL is logged without its query string.
* The client IP used for the allowlist and throttling is the connection's `REMOTE_ADDR`. If the site is ever placed behind a proxy/CDN, real-IP handling must be configured first.
* No CORS headers are sent: the API is for servers and native apps, not browsers.
* Webhook secrets must be recoverable to sign requests, so they are stored readable in the database — protect DB backups. Webhook URLs are checked against SSRF at save and send time; redirects are not followed.
* HTML accepted for blogs/job descriptions is stripped of scripts, event handlers and `javascript:` URLs — a safety net, not a full sanitiser; give write access only to trusted publishers.
* Admin changes to keys and webhooks (create, edit, regenerate, revoke, pause, delete) are recorded with admin, time and IP in **API Management → Audit trail**; secrets are never written to it.
* Webhook receivers should verify the signature **and** reject a `t=` timestamp older than 5 minutes, and de-duplicate on the event `id`, to defeat replays.
* The database schema is created automatically on first use; `scripts/add-api-platform.sql` is the same schema for hosts where the DB user cannot alter tables at runtime.
* Timestamps use the database server's clock and time zone, consistent with the admin panel.
