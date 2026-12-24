# EduPortal API Platform: Deployment and Rollback Plan

Nothing in this plan has been run against production. Run it on staging first.
Verified so far: PHP 8.2 / Apache 2.4 / MariaDB 10.4 locally. **Not verified:** PHP 8.1 (production `ea-php81`),
LiteSpeed/lsphp Authorization-header forwarding, a real production DB copy.

## 0. Pre-flight (staging, same cPanel/PHP version as production)
1. Confirm PHP version in cPanel is `ea-php81` (or newer). The code needs PHP 8.0+. PHP 7.4 is not supported.
2. Confirm the DB user can CREATE/ALTER (runtime migration) **or** plan to run `scripts/add-api-platform.sql` manually (step 3).
3. Run the test suite against a **staging/scratch** DB only (`php tests/api/run.php` refuses non-local hosts).

## 1. Backups (mandatory, before any change)
1. Files: cPanel > Backup, or `tar czf eduportal-files-$(date +%F).tgz public_html/` (include `.htaccess`).
2. Database: `mysqldump --single-transaction --routines --triggers DBNAME > eduportal-pre-api-$(date +%F).sql`
   Download both copies off the server. Check that the dump is non-empty and ends with `-- Dump completed`.
3. Record the current git commit (`c67771b`) as the rollback point.

## 2. Upload files (additive; no existing data touched)
New: `api/v1/`, `includes/api/`, `cms/api-management.php`, `cms/webhooks.php`, `scripts/`, `API_DOCUMENTATION.md`.
Modified: `cms/blogs.php`, `cms/careers.php`, `cms/job-applications.php`, `cms/leads.php`, `cms/settings.php`,
`cms/includes/bootstrap.php`, `cms/includes/layout.php`, `includes/careers.php`, `includes/cms.php`.
Do not upload `tests/` to production.
Keep the existing `includes/callMe.php` and its production DB credentials untouched.

## 3. Database migration (pick one)
- **Automatic:** the first admin page load runs `api_ensure_schema()` (needs DDL rights). On failure the API returns 503
  `service_unavailable` and the CMS continues to work (error is logged).
- **Manual (recommended if the DB user is DML-only):** import `scripts/add-api-platform.sql` in phpMyAdmin.
  It is idempotent (safe to run repeatedly) and creates only `ep_api_*` / `ep_webhook_*` tables plus guarded ALTERs.
Verify: `SHOW TABLES LIKE 'ep\_%';` lists the new tables; existing row counts are unchanged.

## 4. Configure
1. Log in to the CMS as an admin with `api.manage` and open Settings > Integrations > API keys.
2. Create the key(s). The full key is shown once; store it in the integrator's secret manager.
3. Restrict by IP allowlist where the integrator has a fixed IP.
4. Webhooks: add endpoints (HTTPS URLs on public hosts only; private/internal ranges are blocked).

## 5. Webhook worker (cron)
cPanel > Cron Jobs, every minute:
`* * * * * /usr/local/bin/ea-php81 /home/USER/public_html/scripts/webhook-worker.php >> /home/USER/webhook-worker.log 2>&1`
The script is CLI-only (404 over HTTP). Overlapping runs are safe (atomic claims + 90 s lock).

## 6. Smoke tests (after deploy)
1. `curl -i https://DOMAIN/api/v1/health` returns 200 and `success:true`.
2. `curl -i https://DOMAIN/api/v1/diagnostics -H "Authorization: Bearer ep_live_x_x"` and check
   `authorization_header.received: true`. **If false on LiteSpeed**, the header is stripped: see Troubleshooting.
3. `curl -i http://DOMAIN/api/v1/health` is refused or redirected (HTTPS enforced in production).
4. A real key: `GET /api/v1/leads?per_page=1` returns 200; the same call with a bad key returns 401; a key without the scope returns 403.
5. Create a webhook to a test receiver, trigger an event, and check the delivery log status is `delivered`.
6. Check the existing site: public pages, the lead form, the careers page, and CMS login.

## 7. Troubleshooting
- Authorization missing (LiteSpeed/CGI): `api/v1/.htaccess` already has `RewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]`;
  if the host still strips it, ask the host to forward the Authorization header (there is no alternate header; the API accepts Bearer only).
- 503 `service_unavailable`: the migration has not run. Do step 3 manually.
- Deliveries stuck `pending`: the cron is not running (check the log) or the receiver is blocked as internal.

## 8. Rollback
Order matters; each step is independent.
1. **Stop outgoing traffic:** remove/disable the cron line; in the CMS pause all webhooks; revoke API keys if needed (or rename `api/v1/` to `api/v1.off/`: API becomes 404 and the CMS is unaffected).
2. **Code:** restore the files from the step 1 backup (or `git checkout c67771b -- cms includes` plus delete the new files listed in step 2).
3. **Database (optional):** the new tables are additive and unused by the old code, so they can safely stay.
   To remove them: `DROP TABLE ep_webhook_deliveries, ep_webhook_events, ep_webhooks, ep_api_idempotency, ep_api_audit, ep_api_key_permissions, ep_api_logs, ep_api_keys;` (confirm names with `SHOW TABLES LIKE 'ep\_%'` first; `ep_lead_history` also comes from the migration and holds lead change history, so keep it unless you are sure). Leads/blogs/jobs/applications are never altered by the API schema, but if you must go back to the full pre-API state, restore `eduportal-pre-api-*.sql` (this loses any content created since).
4. Re-run the smoke tests from step 6 against the old site (CMS login, public forms).

## 9. Known operational notes
- Webhook delivery is at-least-once; receivers must de-duplicate on the event `id`.
- Default worker throughput is up to about 100 deliveries per run; run more often or raise the limit if needed.
- Receivers that only resolve over IPv6 are rejected (DNS resolution is IPv4-only).
- Application webhook events carry applicant PII (documents excluded). Only point them at trusted receivers.
