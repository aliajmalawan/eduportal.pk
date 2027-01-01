<?php
/**
 * EduPortal outgoing webhooks — database-backed outbox + delivery engine.
 *
 * Flow
 *   1. Something happens (a lead is saved, a blog is published…). The code
 *      that did it calls ep_webhook_emit('lead.created', $id). That only
 *      writes rows to ep_webhook_events / ep_webhook_deliveries (a few local
 *      INSERTs) — it never makes an HTTP request, and never throws.
 *   2. scripts/webhook-worker.php (cron, every minute) calls
 *      ep_webhook_run_due() which POSTs each due delivery with a timeout.
 *      Where PHP supports fastcgi_finish_request() the same function also
 *      runs for a few deliveries *after* the visitor's response is sent, so
 *      delivery is near-instant without ever slowing the request.
 *   3. A failed delivery is retried with exponential backoff until
 *      max_attempts, then marked "failed" (a dead letter you can retry from
 *      the admin panel). Nothing is lost while the receiver is down.
 *
 * Request sent to the receiver
 *   POST <url>   Content-Type: application/json
 *   X-EduPortal-Event, X-EduPortal-Event-Id (stable across retries → use it
 *   for idempotency), X-EduPortal-Delivery, X-EduPortal-Timestamp, and
 *   X-EduPortal-Signature: t=<unix>,v1=<hex hmac_sha256(secret, "<t>.<body>")>
 *
 * All times use the database clock (NOW()), like the rest of the project.
 * Requires PHP 8.0+ (as does the rest of the site; production runs ea-php81).
 */

/** @return array<string, array{label:string, events:array<string,string>}> */
function ep_webhook_event_catalog(): array
{
    return [
        'lead' => ['label' => 'Leads', 'events' => [
            'lead.created' => 'Lead created',
            'lead.updated' => 'Lead updated (status, notes, assignment, restore)',
            'lead.deleted' => 'Lead archived',
        ]],
        'blog' => ['label' => 'Blogs', 'events' => [
            'blog.created' => 'Blog created',
            'blog.updated' => 'Blog updated',
            'blog.published' => 'Blog published',
            'blog.deleted' => 'Blog permanently deleted',
        ]],
        'job' => ['label' => 'Jobs', 'events' => [
            'job.created' => 'Job created',
            'job.updated' => 'Job updated',
            'job.published' => 'Job published',
            'job.deleted' => 'Job permanently deleted',
        ]],
        'job_application' => ['label' => 'Job applications', 'events' => [
            'job_application.created' => 'Application received',
            'job_application.updated' => 'Application updated (status / notes)',
            'job_application.deleted' => 'Application permanently deleted',
        ]],
    ];
}

function ep_webhook_all_event_types(): array
{
    $out = [];
    foreach (ep_webhook_event_catalog() as $g) {
        $out = array_merge($out, array_keys($g['events']));
    }
    return $out;
}

function ep_webhook_ready(): bool
{
    static $ready = null;
    if ($ready === null) {
        $ready = (int) ep_setting('api_schema_version', '0') >= 2;
    }
    return $ready;
}

/* ---------------------------------------------------------------------
 * Emitting (cheap, local, never throws)
 * ------------------------------------------------------------------ */

/** Builds the event's `data` object from the current database row, or null. */
function ep_webhook_build_data(string $type, int $id): ?array
{
    global $m;
    require_once __DIR__ . '/core.php';   // formatters shared with the REST API

    switch (explode('.', $type)[0]) {
        case 'lead':
            $r = $m->rawQuery('SELECT ' . API_LEAD_SELECT . ' FROM ' . API_LEAD_FROM . ' WHERE l.id = ? LIMIT 1', [$id]);
            return $r ? api_lead_format($r[0]) : null;
        case 'blog':
            $r = $m->rawQuery('SELECT * FROM ep_blogs WHERE id = ? LIMIT 1', [$id]);
            return $r ? api_blog_format($r[0], true) : null;
        case 'job':
            $r = $m->rawQuery('SELECT ' . API_JOB_SELECT . ' FROM ep_jobs j WHERE j.id = ? LIMIT 1', [$id]);
            return $r ? api_job_format($r[0]) : null;
        case 'job_application':
            $r = $m->rawQuery('SELECT ' . API_APP_SELECT . ' FROM ' . API_APP_FROM . ' WHERE a.id = ? LIMIT 1', [$id]);
            if (!$r) {
                return null;
            }
            // Webhook payloads never carry document metadata or links, and must not
            // depend on which API key (if any) triggered the event.
            $out = api_app_format($r[0], true);
            unset($out['documents']);
            return $out;
    }
    return null;
}

/** Webhook payload profiles. 'full' is the historical payload; the other keeps personal data out. */
const EP_WEBHOOK_PROFILE_FULL = 'full';
const EP_WEBHOOK_PROFILE_RECRUITMENT = 'recruitment_minimal';

/** @return array<string,string> profile => label */
function ep_webhook_profiles(): array
{
    return [
        EP_WEBHOOK_PROFILE_FULL => 'Full payload (all fields of the event)',
        EP_WEBHOOK_PROFILE_RECRUITMENT => 'Recruitment minimal (jobs and applications only, no personal data)',
    ];
}

/** True once scripts/add-recruitment-scopes.sql has been applied. Until then every webhook is "full". */
function ep_webhook_profile_supported(): bool
{
    static $ok = null;
    if ($ok === null) {
        global $m;
        try {
            $ok = (bool) $m->rawQuery("SHOW COLUMNS FROM ep_webhooks LIKE 'payload_profile'");
        } catch (Throwable $e) {
            $ok = false;
        }
    }
    return $ok;
}

/**
 * Reduces an event's full data to the recruitment-minimal shape, or null when the event type has
 * no minimal form (leads, blogs): those are not sent to such a webhook at all.
 * Works on the already-built data, so it also covers the snapshot of a *.deleted event.
 */
function ep_webhook_minimize(string $type, array $d): ?array
{
    switch (explode('.', $type)[0]) {
        case 'job_application':
            return [
                'id' => $d['id'] ?? null,
                'ref' => 'APP-' . (int) ($d['id'] ?? 0),
                'job_id' => $d['job']['id'] ?? null,
                'job_title' => $d['job']['title'] ?? null,
                'status' => $d['status'] ?? null,
                'has_resume' => !empty($d['has_resume']),
                'applied_at' => $d['applied_at'] ?? null,
                'updated_at' => $d['updated_at'] ?? null,
            ];
        case 'job':
            return [
                'id' => $d['id'] ?? null,
                'title' => $d['title'] ?? null,
                'department' => $d['department'] ?? null,
                'status' => $d['status'] ?? null,
                'posted_at' => $d['posted_at'] ?? null,
                'updated_at' => $d['updated_at'] ?? null,
            ];
    }
    return null;
}

/**
 * Records an event for every active webhook subscribed to it.
 * Safe to call from anywhere: it swallows its own errors.
 */
/**
 * Queues an event. For *.deleted events pass $data (a snapshot taken with
 * ep_webhook_build_data() BEFORE the row was removed), since the row is gone
 * by the time the event is built.
 */
function ep_webhook_emit(string $type, int $resourceId, ?array $data = null): void
{
    try {
        if (!ep_webhook_ready() || $resourceId < 1) {
            return;
        }
        global $m;
        // Targets grouped by payload profile. Without the payload_profile column everything is "full".
        $byProfile = [];
        $cols = ep_webhook_profile_supported() ? 'id, events, payload_profile' : 'id, events';
        foreach ((array) $m->rawQuery('SELECT ' . $cols . ' FROM ep_webhooks WHERE is_active = 1') as $w) {
            $subscribed = json_decode((string) $w['events'], true);
            if (is_array($subscribed) && in_array($type, $subscribed, true)) {
                $profile = (string) ($w['payload_profile'] ?? EP_WEBHOOK_PROFILE_FULL);
                $byProfile[isset(ep_webhook_profiles()[$profile]) ? $profile : EP_WEBHOOK_PROFILE_FULL][] = (int) $w['id'];
            }
        }
        if (!$byProfile) {
            return;
        }
        $data = $data ?? ep_webhook_build_data($type, $resourceId);
        if ($data === null) {
            return;
        }

        // One event row per profile, so each receiver only ever gets its own payload. The events
        // and all of their delivery rows are queued atomically: either every subscriber is queued
        // or nothing is (no half-queued events).
        $m->startTransaction();
        try {
            foreach ($byProfile as $profile => $targets) {
                $body = $profile === EP_WEBHOOK_PROFILE_FULL ? $data : ep_webhook_minimize($type, $data);
                if ($body === null) {
                    continue;   // this event type has no form for that profile: not sent
                }
                $eventId = 'evt_' . bin2hex(random_bytes(12));
                $payload = json_encode([
                    'id' => $eventId,
                    'type' => $type,
                    'created_at' => gmdate('c'),
                    'api_version' => 'v1',
                    'data' => $body,
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
                $pk = $m->insert('ep_webhook_events', [
                    'event_id' => $eventId,
                    'event_type' => $type,
                    'resource_id' => $resourceId,
                    'payload' => $payload,
                ]);
                if (!$pk) {
                    throw new RuntimeException('event insert failed');
                }
                foreach ($targets as $wid) {
                    // UNIQUE (webhook_id, event_pk) makes enqueueing idempotent.
                    $m->rawQuery(
                        "INSERT IGNORE INTO ep_webhook_deliveries (webhook_id, event_pk, event_id, event_type, status, next_attempt_at)
                         VALUES (?, ?, ?, ?, 'pending', NOW())",
                        [$wid, (int) $pk, $eventId, $type]
                    );
                }
            }
            $m->commit();
        } catch (Throwable $e) {
            $m->rollback();
            throw $e;
        }
        ep_webhook_schedule_dispatch();
    } catch (Throwable $e) {
        error_log('[EduPortal webhooks] emit ' . $type . ' failed: ' . $e->getMessage());
    }
}

/**
 * After the response has been flushed to the visitor, deliver a few due
 * events. Only where fastcgi_finish_request() exists; otherwise cron does it.
 */
function ep_webhook_schedule_dispatch(): void
{
    static $scheduled = false;
    if ($scheduled || !function_exists('fastcgi_finish_request')) {
        return;
    }
    $scheduled = true;
    register_shutdown_function(function () {
        try {
            @fastcgi_finish_request();
            ignore_user_abort(true);
            ep_webhook_run_due(3, 10);
        } catch (Throwable $e) {
            error_log('[EduPortal webhooks] post-response dispatch failed: ' . $e->getMessage());
        }
    });
}

/* ---------------------------------------------------------------------
 * Delivery
 * ------------------------------------------------------------------ */

function ep_webhook_is_local_env(): bool
{
    return defined('EP_ENV') && EP_ENV === 'local';
}

/**
 * True when an IP must never be a webhook destination: private, loopback,
 * link-local, carrier-grade NAT, cloud-metadata, multicast, documentation /
 * benchmarking ranges, and every IPv6 form that can wrap an IPv4 address
 * (IPv4-mapped, NAT64, 6to4, Teredo). Anything that does not parse is unsafe.
 *
 * PHP's FILTER_FLAG_NO_PRIV_RANGE | NO_RES_RANGE alone misses ::ffff:a.b.c.d,
 * 100.64.0.0/10 (includes 100.100.100.200), NAT64, 6to4 and multicast.
 */
function ep_webhook_ip_is_internal(string $ip): bool
{
    static $blocked = [
        // IPv4
        '0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16', '172.16.0.0/12',
        '192.0.0.0/24', '192.0.2.0/24', '192.88.99.0/24', '192.168.0.0/16', '198.18.0.0/15',
        '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4',
        // IPv6
        '::/96', '::ffff:0:0/96', '64:ff9b::/96', '64:ff9b:1::/48', '100::/64', '2001::/23',
        '2001:db8::/32', '2002::/16', 'fc00::/7', 'fe80::/10', 'fec0::/10', 'ff00::/8', '3fff::/20',
    ];
    $bin = @inet_pton(trim($ip, '[]'));
    if ($bin === false) {
        return true;
    }
    foreach ($blocked as $cidr) {
        [$net, $bits] = explode('/', $cidr);
        $netBin = inet_pton($net);
        if (strlen($netBin) !== strlen($bin)) {
            continue;
        }
        $bits = (int) $bits;
        $bytes = intdiv($bits, 8);
        if ($bytes > 0 && strncmp($bin, $netBin, $bytes) !== 0) {
            continue;
        }
        $rem = $bits % 8;
        if ($rem === 0 || ((ord($bin[$bytes]) ^ ord($netBin[$bytes])) & (0xFF << (8 - $rem)) & 0xFF) === 0) {
            return true;
        }
    }
    return false;
}

/**
 * Validates a webhook URL. Returns [error|null, resolvedIps]. Outside local
 * development the URL must be https and must not point at an internal
 * address (SSRF protection) — checked again at send time to resist DNS changes.
 *
 * @return array{0:?string,1:array<int,string>}
 */
function ep_webhook_check_url(string $url): array
{
    $parts = parse_url($url);
    if ($parts === false || empty($parts['scheme']) || empty($parts['host'])) {
        return ['Enter a full URL, e.g. https://example.com/webhooks/eduportal.', []];
    }
    if (!empty($parts['user']) || !empty($parts['pass'])) {
        return ['Credentials in the URL are not allowed.', []];
    }
    $scheme = strtolower($parts['scheme']);
    $local = ep_webhook_is_local_env();
    if ($scheme !== 'https' && !($local && $scheme === 'http')) {
        return ['The webhook URL must use https.', []];
    }
    $host = trim($parts['host'], '[]');
    $ips = [];
    if (filter_var($host, FILTER_VALIDATE_IP)) {
        $ips = [$host];
    } else {
        $ips = (array) @gethostbynamel($host);
        if (!$ips) {
            return $local ? [null, []] : ['That host name does not resolve.', []];
        }
    }
    if (!$local) {
        foreach ($ips as $ip) {
            if (ep_webhook_ip_is_internal($ip)) {
                return ['The webhook URL must not point at a private or internal address.', []];
            }
        }
    }
    return [null, $ips];
}

function ep_webhook_signature(string $secret, int $timestamp, string $body): string
{
    return 't=' . $timestamp . ',v1=' . hash_hmac('sha256', $timestamp . '.' . $body, $secret);
}

/** Seconds to wait before attempt number $attemptsDone+1: base * 2^(n-1), +≤10% jitter, capped at 6 h. */
function ep_webhook_backoff_seconds(int $base, int $attemptsDone): int
{
    $delay = $base * (2 ** max(0, $attemptsDone - 1));
    $delay = min($delay, 21600);
    return (int) ($delay + mt_rand(0, (int) ($delay * 0.1)));
}

/**
 * Sends one HTTP POST. Returns [httpCode|0, responseSnippet, error|null, ms].
 *
 * @return array{0:int,1:string,2:?string,3:int}
 */
function ep_webhook_http_post(string $url, string $body, array $headers, int $timeout): array
{
    [$err, $ips] = ep_webhook_check_url($url);
    if ($err !== null) {
        return [0, '', $err, 0];
    }
    if (!function_exists('curl_init')) {
        return [0, '', 'PHP cURL extension is not available.', 0];
    }
    $parts = parse_url($url);
    $port = (int) ($parts['port'] ?? (strtolower($parts['scheme']) === 'https' ? 443 : 80));
    $ch = curl_init($url);
    $opts = [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $body,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,      // a redirect could bounce us to an internal host
        CURLOPT_CONNECTTIMEOUT => min(5, $timeout),
        CURLOPT_TIMEOUT => $timeout,          // hard cap on the whole request
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_MAXFILESIZE => 1048576,
    ];
    if ($ips && !filter_var(trim($parts['host'], '[]'), FILTER_VALIDATE_IP)) {
        // Connect to the address we just validated (defeats DNS rebinding).
        $opts[CURLOPT_RESOLVE] = [$parts['host'] . ':' . $port . ':' . $ips[0]];
    }
    if (defined('CURLOPT_PROTOCOLS')) {
        $opts[CURLOPT_PROTOCOLS] = ep_webhook_is_local_env() ? (CURLPROTO_HTTP | CURLPROTO_HTTPS) : CURLPROTO_HTTPS;
    }
    curl_setopt_array($ch, $opts);
    $t0 = microtime(true);
    $resp = curl_exec($ch);
    $ms = (int) round((microtime(true) - $t0) * 1000);
    $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $error = $resp === false ? curl_error($ch) : null;
    curl_close($ch);

    $snippet = $resp === false ? '' : mb_substr((string) preg_replace('/[^\P{C}\n\t]+/u', '', (string) $resp), 0, 500);
    return [$code, $snippet, $error !== null ? mb_substr($error, 0, 250) : null, $ms];
}

/**
 * Attempts one delivery that this process has already claimed ('sending').
 * Updates the delivery and webhook rows. Returns true on a 2xx response.
 */
function ep_webhook_deliver(array $d): bool
{
    global $m;
    $rows = $m->rawQuery('SELECT w.*, e.payload FROM ep_webhooks w JOIN ep_webhook_events e ON e.id = ? WHERE w.id = ? LIMIT 1', [(int) $d['event_pk'], (int) $d['webhook_id']]);
    if (!$rows) {
        $m->rawQuery("UPDATE ep_webhook_deliveries SET status = 'failed', error = 'Webhook or event no longer exists', locked_until = NULL WHERE id = ?", [(int) $d['id']]);
        return false;
    }
    $w = $rows[0];
    $body = (string) $w['payload'];
    $ts = time();
    $headers = [
        'Content-Type: application/json',
        'Accept: application/json',
        'User-Agent: EduPortal-Webhooks/1.0',
        'X-EduPortal-Event: ' . $d['event_type'],
        'X-EduPortal-Event-Id: ' . $d['event_id'],
        'X-EduPortal-Delivery: ' . (int) $d['id'],
        'X-EduPortal-Timestamp: ' . $ts,
        'X-EduPortal-Signature: ' . ep_webhook_signature((string) $w['secret'], $ts, $body),
    ];
    $timeout = max(3, min(30, (int) $w['timeout_seconds']));
    [$code, $snippet, $error, $ms] = ep_webhook_http_post((string) $w['url'], $body, $headers, $timeout);

    $ok = $error === null && $code >= 200 && $code < 300;
    $attempts = (int) $d['attempts'] + 1;
    $max = max(1, (int) $w['max_attempts']);
    $errText = $ok ? null : ($error ?? ('Receiver responded with HTTP ' . $code));

    if ($ok) {
        $m->rawQuery(
            "UPDATE ep_webhook_deliveries SET status = 'success', attempts = ?, response_code = ?, response_snippet = ?, error = NULL,
                    duration_ms = ?, last_attempt_at = NOW(), delivered_at = NOW(), locked_until = NULL WHERE id = ?",
            [$attempts, $code, $snippet, $ms, (int) $d['id']]
        );
    } elseif ($attempts >= $max) {
        $m->rawQuery(
            "UPDATE ep_webhook_deliveries SET status = 'failed', attempts = ?, response_code = ?, response_snippet = ?, error = ?,
                    duration_ms = ?, last_attempt_at = NOW(), locked_until = NULL WHERE id = ?",
            [$attempts, $code ?: null, $snippet, $errText, $ms, (int) $d['id']]
        );
    } else {
        $wait = ep_webhook_backoff_seconds(max(5, (int) $w['backoff_seconds']), $attempts);
        $m->rawQuery(
            "UPDATE ep_webhook_deliveries SET status = 'retrying', attempts = ?, response_code = ?, response_snippet = ?, error = ?,
                    duration_ms = ?, last_attempt_at = NOW(), next_attempt_at = DATE_ADD(NOW(), INTERVAL ? SECOND), locked_until = NULL WHERE id = ?",
            [$attempts, $code ?: null, $snippet, $errText, $ms, $wait, (int) $d['id']]
        );
    }
    $m->rawQuery(
        'UPDATE ep_webhooks SET last_delivery_at = NOW(), last_response_code = ?, last_status = ?, consecutive_failures = ' . ($ok ? '0' : 'consecutive_failures + 1') . ' WHERE id = ?',
        [$code ?: null, $ok ? 'success' : 'failed', (int) $d['webhook_id']]
    );
    return $ok;
}

/**
 * Claims and delivers due deliveries. Safe to run concurrently: a row is
 * claimed with an atomic UPDATE, and a claim that is never finished (crashed
 * worker) expires and is picked up again.
 *
 * @return int number of deliveries attempted
 */
function ep_webhook_run_due(int $limit = 50, int $maxSeconds = 50): int
{
    global $m;
    if (!ep_webhook_ready()) {
        return 0;
    }
    $started = time();
    $done = 0;
    $fails = [];   // webhook id => consecutive failures during THIS run
    $dueSql = "(d.status IN ('pending','retrying') AND d.next_attempt_at <= NOW())
            OR (d.status = 'sending' AND d.locked_until < NOW())";

    // Sweep repeatedly until nothing is left or the time / count budget is used.
    do {
        $attempted = 0;
        // Fairness: take a few due rows PER webhook and interleave them, so one
        // endpoint with a deep backlog can never fill the batch and starve the rest.
        $hooks = (array) $m->rawQuery(
            "SELECT DISTINCT d.webhook_id FROM ep_webhook_deliveries d JOIN ep_webhooks w ON w.id = d.webhook_id AND w.is_active = 1 WHERE $dueSql"
        );
        $queues = [];
        foreach ($hooks as $h) {
            $wid = (int) $h['webhook_id'];
            if (($fails[$wid] ?? 0) >= 2) {
                continue;
            }
            $queues[$wid] = array_column((array) $m->rawQuery(
                "SELECT d.id FROM ep_webhook_deliveries d WHERE d.webhook_id = ? AND ($dueSql) ORDER BY d.next_attempt_at ASC LIMIT 5",
                [$wid]
            ), 'id');
        }
        for ($round = 0; $round < 5; $round++) {
            foreach ($queues as $wid => $ids) {
                // Isolation: an endpoint that fails twice in a row during this run is
                // left alone until the next run (its rows stay queued), so a dead or
                // slow receiver cannot consume the whole time budget.
                if (!isset($ids[$round]) || ($fails[$wid] ?? 0) >= 2) {
                    continue;
                }
                if (time() - $started >= $maxSeconds || $done >= $limit) {
                    break 3;
                }
                $id = (int) $ids[$round];
                $m->rawQuery(
                    "UPDATE ep_webhook_deliveries SET status = 'sending', locked_until = DATE_ADD(NOW(), INTERVAL 90 SECOND)
                      WHERE id = ? AND ((status IN ('pending','retrying') AND next_attempt_at <= NOW()) OR (status = 'sending' AND locked_until < NOW()))",
                    [$id]
                );
                if ($m->count !== 1) {
                    continue;   // another worker took it
                }
                $d = $m->rawQuery('SELECT * FROM ep_webhook_deliveries WHERE id = ? LIMIT 1', [$id]);
                if ($d) {
                    $okSend = ep_webhook_deliver($d[0]);
                    $fails[$wid] = $okSend ? 0 : (($fails[$wid] ?? 0) + 1);
                    $done++;
                    $attempted++;
                }
            }
        }
    } while ($attempted > 0 && $done < $limit && time() - $started < $maxSeconds);
    return $done;
}

/** Removes finished deliveries/events past retention (default 30 days). */
function ep_webhook_cleanup(int $days = 30): void
{
    global $m;
    $m->rawQuery("DELETE FROM ep_webhook_deliveries WHERE status IN ('success','failed') AND created_at < DATE_SUB(NOW(), INTERVAL ? DAY)", [$days]);
    $m->rawQuery('DELETE e FROM ep_webhook_events e LEFT JOIN ep_webhook_deliveries d ON d.event_pk = e.id WHERE d.id IS NULL AND e.created_at < DATE_SUB(NOW(), INTERVAL ? DAY)', [$days]);
}
