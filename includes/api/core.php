<?php
/**
 * EduPortal REST API v1 — core: bootstrap, responses, authentication,
 * rate limiting, request logging, validation, routing.
 *
 * Requires PHP 8.0+ (as does the rest of the site; production runs ea-php81). Verified on 8.2 only.
 */

// The shared bootstrap (includes/callMe.php) starts a PHP session for the
// website. An API call must not create session files or send a cookie, so a
// do-nothing save handler is installed before it runs.
if (session_status() === PHP_SESSION_NONE) {
    session_set_save_handler(new class implements SessionHandlerInterface {
        #[\ReturnTypeWillChange]
        public function open($path, $name) { return true; }
        #[\ReturnTypeWillChange]
        public function close() { return true; }
        #[\ReturnTypeWillChange]
        public function read($id) { return ''; }
        #[\ReturnTypeWillChange]
        public function write($id, $data) { return true; }
        #[\ReturnTypeWillChange]
        public function destroy($id) { return true; }
        #[\ReturnTypeWillChange]
        public function gc($max) { return 0; }
    }, true);
}

require_once dirname(__DIR__) . '/cms.php';       // also loads callMe.php ($m) and env.php
require_once dirname(__DIR__) . '/careers.php';   // job / application vocabularies
require_once __DIR__ . '/schema.php';

const API_VERSION = 'v1';
const API_MAX_BODY_BYTES = 1048576;      // 1 MiB
const API_MAX_PER_PAGE = 100;
const API_DEFAULT_PER_PAGE = 25;
const API_AUTH_FAIL_LIMIT = 30;          // failed auths per IP ...
const API_AUTH_FAIL_WINDOW = 900;        // ... per 15 minutes
const API_LOG_RETENTION_DAYS = 90;

/* ---------------------------------------------------------------------
 * Request context
 * ------------------------------------------------------------------ */

$GLOBALS['api_ctx'] = [
    'request_id' => '',
    'start' => microtime(true),
    'key' => null,            // authenticated ep_api_keys row
    'perms' => [],            // module => [read, create, update, delete] booleans
    'key_prefix' => null,     // for logging failed attempts (prefix only, never the secret)
    'error_code' => null,
    'rate' => null,           // [limit, remaining, reset]
    'logged' => false,
    'skip_log' => false,
    'path' => '',
];

function api_ctx(string $k)
{
    return $GLOBALS['api_ctx'][$k] ?? null;
}

function api_ctx_set(string $k, $v): void
{
    $GLOBALS['api_ctx'][$k] = $v;
}

function api_client_ip(): string
{
    // REMOTE_ADDR only — X-Forwarded-For is client-controlled and would let a
    // caller dodge both the IP allowlist and the failed-auth throttle.
    return mb_substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
}

/**
 * Time handling. Every timestamp in this project's tables is written by
 * MySQL's own clock (DEFAULT CURRENT_TIMESTAMP) in the database session's
 * timezone, which need not match PHP's. All API timestamps — stored, compared
 * and returned — are therefore kept in the database's clock so the two never
 * disagree: api_dt()/api_epoch() convert between epoch seconds and DB-local
 * strings, and api_iso() labels a DB-local value with its real UTC offset.
 */
function api_db_offset(): int
{
    static $off = null;
    if ($off === null) {
        global $m;
        $r = $m->rawQuery('SELECT TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(), NOW()) AS o');
        $off = (int) round(((int) ($r[0]['o'] ?? 0)) / 900) * 900;   // quarter-hour precision
    }
    return $off;
}

/** DB-local datetime string for an epoch. */
function api_dt(int $epoch): string
{
    return gmdate('Y-m-d H:i:s', $epoch + api_db_offset());
}

/** Epoch for a DB-local datetime string (0 when unparseable). */
function api_epoch(?string $dbLocal): int
{
    $ts = $dbLocal ? strtotime($dbLocal . ' UTC') : false;
    return $ts === false ? 0 : $ts - api_db_offset();
}

function api_now(): string
{
    return api_dt(time());
}

function api_iso(?string $dt): ?string
{
    if ($dt === null || $dt === '' || strpos($dt, '0000-00-00') === 0) {
        return null;
    }
    $ts = strtotime($dt . ' UTC');
    if ($ts === false) {
        return null;
    }
    $off = api_db_offset();
    $sign = $off < 0 ? '-' : '+';
    $abs = abs($off);
    return gmdate('Y-m-d\TH:i:s', $ts) . sprintf('%s%02d:%02d', $sign, intdiv($abs, 3600), intdiv($abs % 3600, 60));
}

/* ---------------------------------------------------------------------
 * Responses (+ request logging)
 * ------------------------------------------------------------------ */

function api_send_headers(int $status): void
{
    if (headers_sent()) {
        return;
    }
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store, max-age=0');
    header('Pragma: no-cache');
    header('X-Request-Id: ' . (string) api_ctx('request_id'));
    header('X-API-Version: ' . API_VERSION);
    $rate = api_ctx('rate');
    if (is_array($rate)) {
        header('X-RateLimit-Limit: ' . $rate[0]);
        header('X-RateLimit-Remaining: ' . max(0, $rate[1]));
        header('X-RateLimit-Reset: ' . $rate[2]);
    }
}

function api_outcome_for_status(int $status): string
{
    if ($status === 401) {
        return 'auth_failed';
    }
    if ($status === 403) {
        return 'forbidden';
    }
    if ($status === 429) {
        return 'rate_limited';
    }
    if ($status >= 500) {
        return 'server_error';
    }
    if ($status >= 400) {
        return 'client_error';
    }
    return 'ok';
}

/** Writes the request-log row. Never throws and runs at most once per request. */
function api_log_request(int $status): void
{
    if (api_ctx('logged') || api_ctx('skip_log')) {
        return;
    }
    api_ctx_set('logged', true);
    global $m;
    try {
        $key = api_ctx('key');
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '');
        $m->insert('ep_api_logs', [
            'api_key_id' => $key ? (int) $key['id'] : null,
            'key_prefix' => $key ? (string) $key['key_prefix'] : api_ctx('key_prefix'),
            'request_id' => (string) api_ctx('request_id'),
            'method' => mb_substr((string) ($_SERVER['REQUEST_METHOD'] ?? ''), 0, 10),
            'path' => mb_substr(api_ctx('strip_query') ? (string) parse_url($uri, PHP_URL_PATH) : $uri, 0, 255),
            'status_code' => $status,
            'outcome' => api_outcome_for_status($status),
            'error_code' => api_ctx('error_code'),
            'ip' => api_client_ip(),
            'user_agent' => mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255),
            'duration_ms' => (int) round((microtime(true) - (float) api_ctx('start')) * 1000),
            'created_at' => api_now(),
        ]);
        // Cheap housekeeping: ~1% of requests prune rows past retention.
        if (mt_rand(1, 100) === 1) {
            $m->rawQuery('DELETE FROM ep_api_logs WHERE created_at < ?', [
                api_dt(time() - API_LOG_RETENTION_DAYS * 86400),
            ]);
        }
    } catch (Throwable $e) {
        error_log('[EduPortal API] request log failed: ' . $e->getMessage());
    }
}

function api_json_out(int $status, array $payload): void
{
    api_send_headers($status);
    $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
    api_log_request($status);
    api_idem_store($status, $json === false ? '' : $json);
    echo $json === false ? '{"success":false,"message":"Response could not be encoded.","error_code":"ENCODING_ERROR"}' : $json;
    exit;
}

/** Default success message by method / status. */
function api_default_message(int $status): string
{
    $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    if ($status === 201) {
        return 'Resource created successfully';
    }
    if ($method === 'GET') {
        return 'Data retrieved successfully';
    }
    if ($method === 'PATCH' || $method === 'PUT') {
        return 'Resource updated successfully';
    }
    if ($method === 'DELETE') {
        return 'Resource deleted successfully';
    }
    return 'Request completed successfully';
}

/**
 * Success envelope: { success, message, data, meta }.
 * Pagination (page, per_page, total, total_pages) is flattened into meta.
 *
 * @param mixed $data
 */
function api_ok($data, array $meta = [], int $status = 200, ?string $message = null): void
{
    if (isset($meta['pagination']) && is_array($meta['pagination'])) {
        $meta = $meta['pagination'] + $meta;
        unset($meta['pagination']);
    }
    $meta['request_id'] = api_ctx('request_id');
    $meta['api_version'] = API_VERSION;
    api_json_out($status, [
        'success' => true,
        'message' => $message ?? api_default_message($status),
        'data' => $data,
        'meta' => $meta,
    ]);
}

/** 204 No Content (used after a permanent delete). */
function api_no_content(): void
{
    if (!headers_sent()) {
        http_response_code(204);
        header('Cache-Control: no-store, max-age=0');
        header('X-Request-Id: ' . (string) api_ctx('request_id'));
        header('X-API-Version: ' . API_VERSION);
    }
    api_log_request(204);
    api_idem_store(204, '');
    exit;
}

/**
 * Error envelope: { success:false, message, error_code, errors?, request_id }.
 * $code is a snake_case slug; it is published upper-cased (e.g. INVALID_CREDENTIALS).
 */
function api_error(int $status, string $code, string $message, array $details = []): void
{
    api_ctx_set('error_code', $code);
    $body = [
        'success' => false,
        'message' => $message,
        'error_code' => strtoupper($code),
    ];
    if ($details) {
        $body['errors'] = isset($details['fields']) && count($details) === 1 ? $details['fields'] : $details;
    }
    $body['request_id'] = api_ctx('request_id');
    api_json_out($status, $body);
}

/* ---------------------------------------------------------------------
 * Request input
 * ------------------------------------------------------------------ */

/** Decoded JSON body (associative array). Exits 400/413/415 on a bad one. */
function api_body(): array
{
    static $body = null;
    if ($body !== null) {
        return $body;
    }
    $len = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
    if ($len > API_MAX_BODY_BYTES) {
        api_error(413, 'payload_too_large', 'Request body must be at most ' . API_MAX_BODY_BYTES . ' bytes.');
    }
    $raw = (string) file_get_contents('php://input', false, null, 0, API_MAX_BODY_BYTES + 1);
    if (strlen($raw) > API_MAX_BODY_BYTES) {
        api_error(413, 'payload_too_large', 'Request body must be at most ' . API_MAX_BODY_BYTES . ' bytes.');
    }
    if (trim($raw) === '') {
        return $body = [];
    }
    $ctype = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
    if (strpos($ctype, 'application/json') === false) {
        api_error(415, 'unsupported_media_type', 'Send the body as JSON with Content-Type: application/json.');
    }
    $decoded = json_decode($raw, true);
    if (!is_array($decoded) || (json_last_error() !== JSON_ERROR_NONE) || ($decoded !== [] && array_keys($decoded) === range(0, count($decoded) - 1))) {
        api_error(400, 'invalid_json', 'The request body must be a valid JSON object.');
    }
    return $body = $decoded;
}

/** Query-string value as a trimmed string ('' when absent). */
function api_q(string $name, int $max = 200): string
{
    $v = $_GET[$name] ?? '';
    if (!is_string($v)) {
        return '';
    }
    return mb_substr(trim($v), 0, $max);
}

function api_q_bool(string $name): bool
{
    return in_array(strtolower(api_q($name, 10)), ['1', 'true', 'yes'], true);
}

/** A validated YYYY-MM-DD query value, '' when absent; 422 when malformed. */
function api_q_date(string $name): string
{
    $v = api_q($name, 10);
    if ($v === '') {
        return '';
    }
    $d = DateTime::createFromFormat('!Y-m-d', $v);
    if (!$d || $d->format('Y-m-d') !== $v) {
        api_error(422, 'invalid_parameter', "Query parameter '{$name}' must be a date in YYYY-MM-DD format.");
    }
    return $v;
}

/** Comma-separated query value validated against an allowed set. */
function api_q_enum_list(string $name, array $allowed, bool $caseInsensitive = false): array
{
    $raw = api_q($name, 200);
    if ($raw === '') {
        return [];
    }
    $out = [];
    foreach (explode(',', $raw) as $part) {
        $part = trim($part);
        if ($part === '') {
            continue;
        }
        $hit = null;
        foreach ($allowed as $a) {
            if ($part === $a || ($caseInsensitive && strcasecmp($part, $a) === 0)) {
                $hit = $a;
                break;
            }
        }
        if ($hit === null) {
            api_error(422, 'invalid_parameter', "Query parameter '{$name}' has an unsupported value.", ['allowed' => array_values($allowed)]);
        }
        $out[] = $hit;
    }
    return array_values(array_unique($out));
}

function api_like(string $s): string
{
    return '%' . addcslashes($s, '%_\\') . '%';
}

/** @return array{0:int,1:int,2:int} page, per_page, offset */
function api_paging(): array
{
    $page = max(1, (int) ($_GET['page'] ?? 1));
    $per = (int) ($_GET['per_page'] ?? API_DEFAULT_PER_PAGE);
    $per = max(1, min(API_MAX_PER_PAGE, $per > 0 ? $per : API_DEFAULT_PER_PAGE));
    return [$page, $per, ($page - 1) * $per];
}

/**
 * Runs a filtered, sorted, paginated list query and sends the response.
 *
 * @param string   $select  column list (may include joins' columns)
 * @param string   $from    FROM clause body (table + joins)
 * @param string[] $where   parameterised conditions
 * @param array    $params  bind values for $where
 * @param array    $sortMap allowed sort key => SQL column
 * @param callable $format  row formatter
 */
function api_list(string $select, string $from, array $where, array $params, array $sortMap, string $defaultSort, string $defaultOrder, callable $format): void
{
    global $m;
    [$page, $per, $offset] = api_paging();

    $sort = api_q('sort', 40);
    if ($sort === '') {
        $sort = $defaultSort;
    }
    if (!isset($sortMap[$sort])) {
        api_error(422, 'invalid_parameter', "Unsupported 'sort' value.", ['allowed' => array_keys($sortMap)]);
    }
    $order = strtolower(api_q('order', 4)) ?: $defaultOrder;
    if (!in_array($order, ['asc', 'desc'], true)) {
        api_error(422, 'invalid_parameter', "'order' must be asc or desc.");
    }

    $whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';
    $countRow = $m->rawQuery("SELECT COUNT(*) AS c FROM {$from}{$whereSql}", $params);
    $total = (int) ($countRow[0]['c'] ?? 0);

    $rows = $m->rawQuery(
        "SELECT {$select} FROM {$from}{$whereSql} ORDER BY {$sortMap[$sort]} " . strtoupper($order) . " LIMIT {$per} OFFSET {$offset}",
        $params
    );
    $out = [];
    foreach ((array) $rows as $r) {
        $out[] = $format($r);
    }
    api_ok($out, [
        'pagination' => [
            'page' => $page,
            'per_page' => $per,
            'total' => $total,
            'total_pages' => (int) ceil($total / $per),
        ],
    ]);
}

/* ---------------------------------------------------------------------
 * Validation
 * ------------------------------------------------------------------ */

/**
 * Validates a JSON body against a field spec and returns only the cleaned
 * fields that were supplied. Unknown fields are rejected (422) so a typo is
 * never silently ignored. $partial = true for PATCH (nothing is required).
 *
 * Spec keys per field: type (string|text|int|bool|enum|email|url|date|datetime|list|phone),
 * max, min, required, enum, nullable.
 *
 * @return array<string, mixed>
 */
function api_validate(array $in, array $spec, bool $partial, array $extraKeys = []): array
{
    $errors = [];
    $unknown = array_diff(array_keys($in), array_keys($spec), $extraKeys);
    foreach ($unknown as $u) {
        $errors[(string) $u] = 'Unknown field.';
    }

    $out = [];
    foreach ($spec as $field => $def) {
        $present = array_key_exists($field, $in);
        if (!$present) {
            if (!$partial && !empty($def['required'])) {
                $errors[$field] = 'This field is required.';
            }
            continue;
        }
        $v = $in[$field];
        if ($v === null) {
            if (!empty($def['nullable'])) {
                $out[$field] = null;
            } else {
                $errors[$field] = 'This field cannot be null.';
            }
            continue;
        }
        $type = $def['type'] ?? 'string';
        $res = api_validate_value($v, $type, $def);
        if (is_string($res) && strncmp($res, "\0err:", 5) === 0) {
            $errors[$field] = substr($res, 5);
            continue;
        }
        if (!empty($def['required']) && ($res === '' || $res === [])) {
            $errors[$field] = 'This field is required.';
            continue;
        }
        $out[$field] = $res;
    }

    if ($errors) {
        api_error(422, 'validation_failed', 'One or more fields are invalid.', ['fields' => $errors]);
    }
    return $out;
}

/** Returns the cleaned value, or "\0err:message" on a validation failure. */
function api_validate_value($v, string $type, array $def)
{
    $e = function (string $msg): string {
        return "\0err:" . $msg;
    };
    $max = (int) ($def['max'] ?? 255);

    switch ($type) {
        case 'string':
        case 'text':
        case 'phone':
        case 'email':
        case 'url':
            if (!is_scalar($v) || is_bool($v)) {
                return $e('Must be a string.');
            }
            $s = trim((string) $v);
            $s = (string) preg_replace($type === 'text' ? '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u' : '/[\x00-\x1F\x7F]/u', '', $s);
            if (mb_strlen($s) > $max) {
                return $e("Must be at most {$max} characters.");
            }
            if (isset($def['min']) && mb_strlen($s) < (int) $def['min'] && $s !== '') {
                return $e('Must be at least ' . (int) $def['min'] . ' characters.');
            }
            if ($type === 'email' && $s !== '' && !filter_var($s, FILTER_VALIDATE_EMAIL)) {
                return $e('Must be a valid email address.');
            }
            if ($type === 'url' && $s !== '' && !preg_match('#^https?://[^\s]+$#i', $s)) {
                return $e('Must be an http(s) URL.');
            }
            if ($type === 'phone' && $s !== '') {
                $digits = preg_replace('/\D+/', '', $s);
                if (strlen($digits) < 7 || strlen($digits) > 15) {
                    return $e('Must be a phone number of 7-15 digits.');
                }
                return $digits;
            }
            return $s;

        case 'int':
            if (is_string($v) && preg_match('/^-?\d{1,12}$/', trim($v))) {
                $v = (int) $v;
            }
            if (!is_int($v)) {
                return $e('Must be an integer.');
            }
            if (isset($def['min']) && $v < $def['min']) {
                return $e('Must be at least ' . $def['min'] . '.');
            }
            if (isset($def['max']) && $v > $def['max']) {
                return $e('Must be at most ' . $def['max'] . '.');
            }
            return $v;

        case 'bool':
            if (is_bool($v)) {
                return $v ? 1 : 0;
            }
            if (in_array($v, [1, '1', 'true', 'TRUE'], true)) {
                return 1;
            }
            if (in_array($v, [0, '0', 'false', 'FALSE'], true)) {
                return 0;
            }
            return $e('Must be true or false.');

        case 'enum':
            if (!is_string($v)) {
                return $e('Must be a string.');
            }
            foreach ((array) $def['enum'] as $allowed) {
                if (strcasecmp($v, (string) $allowed) === 0) {
                    return $allowed;
                }
            }
            return $e('Must be one of: ' . implode(', ', (array) $def['enum']) . '.');

        case 'date':
            if (!is_string($v)) {
                return $e('Must be a date in YYYY-MM-DD format.');
            }
            $d = DateTime::createFromFormat('!Y-m-d', trim($v));
            if (!$d || $d->format('Y-m-d') !== trim($v)) {
                return $e('Must be a date in YYYY-MM-DD format.');
            }
            return $d->format('Y-m-d');

        case 'datetime':
            if (!is_string($v) || ($ts = strtotime($v)) === false) {
                return $e('Must be an ISO-8601 date-time, e.g. 2026-01-31T09:30:00Z.');
            }
            return api_dt($ts);

        case 'list':
            if (is_string($v)) {
                $v = ep_job_bullets_from_lines($v);
            }
            if (!is_array($v) || ($v !== [] && array_keys($v) !== range(0, count($v) - 1))) {
                return $e('Must be an array of strings.');
            }
            if (count($v) > 50) {
                return $e('At most 50 items are allowed.');
            }
            $items = [];
            foreach ($v as $item) {
                if (!is_scalar($item) || is_bool($item)) {
                    return $e('Every item must be a string.');
                }
                $item = trim((string) $item);
                if ($item !== '') {
                    $items[] = mb_substr($item, 0, 300);
                }
            }
            return $items;
    }
    return $e('Unsupported field type.');
}

/**
 * Best-effort cleanup of HTML supplied through the API before it is stored
 * and later rendered on the public site: drops script/style/object-type
 * elements, inline event handlers and javascript: URLs. Trusted admin-panel
 * content is not routed through this; API keys with blog write access should
 * still be treated as trusted publishers.
 */
function api_clean_html(string $html): string
{
    $html = (string) preg_replace('#<\s*(script|style|object|embed|applet|meta|link|base|form)\b[^>]*>.*?<\s*/\s*\1\s*>#is', '', $html);
    $html = (string) preg_replace('#<\s*/?\s*(script|style|object|embed|applet|meta|link|base|form)\b[^>]*>#i', '', $html);
    $html = (string) preg_replace('#\son[a-z]+\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)#i', '', $html);
    $html = (string) preg_replace('#(href|src|xlink:href|action|formaction)\s*=\s*(["\']?)\s*(javascript|vbscript|data):#i', '$1=$2#blocked:', $html);
    return $html;
}

function api_slugify(string $text): string
{
    $text = strtolower(trim($text));
    $text = (string) preg_replace('/[^a-z0-9]+/', '-', $text);
    return trim($text, '-');
}

/** A slug unique within $table.slug, optionally ignoring one row. */
function api_unique_slug(string $table, string $desired, int $maxLen, int $ignoreId = 0): string
{
    global $m;
    $base = substr(api_slugify($desired) ?: 'item', 0, $maxLen - 8);
    $slug = $base;
    $n = 1;
    while (true) {
        $sql = "SELECT id FROM `{$table}` WHERE slug = ?" . ($ignoreId > 0 ? ' AND id <> ' . (int) $ignoreId : '') . ' LIMIT 1';
        if (!$m->rawQuery($sql, [$slug])) {
            return $slug;
        }
        $n++;
        $slug = $base . '-' . $n;
    }
}

/* ---------------------------------------------------------------------
 * Authentication, authorisation, throttling
 * ------------------------------------------------------------------ */

/** @return array{0:string,1:string} the raw Authorization header and where PHP found it ('none' when absent) */
function api_auth_header(): array
{
    foreach (['HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION'] as $k) {
        if (!empty($_SERVER[$k])) {
            return [(string) $_SERVER[$k], $k];
        }
    }
    if (function_exists('getallheaders')) {
        foreach ((array) getallheaders() as $k => $v) {
            if (strcasecmp((string) $k, 'Authorization') === 0 && (string) $v !== '') {
                return [(string) $v, 'getallheaders'];
            }
        }
    }
    return ['', 'none'];
}

function api_extract_token(): string
{
    [$h] = api_auth_header();
    if (preg_match('/^Bearer\s+(\S+)$/i', trim($h), $mm)) {
        return $mm[1];
    }
    return trim((string) ($_SERVER['HTTP_X_API_KEY'] ?? ''));
}

/** Failed-auth throttle per client IP — blunts credential guessing. */
function api_check_auth_throttle(): void
{
    global $m;
    $rows = $m->rawQuery(
        "SELECT COUNT(*) AS c FROM ep_api_logs WHERE ip = ? AND outcome = 'auth_failed' AND created_at >= ?",
        [api_client_ip(), api_dt(time() - API_AUTH_FAIL_WINDOW)]
    );
    if ((int) ($rows[0]['c'] ?? 0) >= API_AUTH_FAIL_LIMIT) {
        header('Retry-After: ' . API_AUTH_FAIL_WINDOW);
        api_error(429, 'too_many_failed_attempts', 'Too many failed authentication attempts from this address. Try again later.');
    }
}

function api_fail_auth(string $code, string $message): void
{
    header('WWW-Authenticate: Bearer realm="EduPortal API"');
    api_error(401, $code, $message);
}

/** Hash of an API secret as stored. High-entropy random secret, so SHA-256 is appropriate. */
function api_hash_secret(string $secret): string
{
    return hash('sha256', $secret);
}

/** @return array<string, mixed> the authenticated key row (also stored in the context) */
function api_authenticate(): array
{
    global $m;
    api_check_auth_throttle();

    $token = api_extract_token();
    if ($token === '') {
        api_fail_auth('missing_credentials', 'Provide your API key as "Authorization: Bearer <key>".');
    }
    if (!preg_match('/^(ep_live_[0-9a-f]{8})_([0-9a-f]{64})$/', $token, $mm)) {
        api_fail_auth('invalid_credentials', 'The API key is invalid.');
    }
    [, $prefix, $secret] = $mm;
    api_ctx_set('key_prefix', $prefix);

    $rows = $m->rawQuery('SELECT * FROM ep_api_keys WHERE key_prefix = ? LIMIT 1', [$prefix]);
    $key = $rows ? $rows[0] : null;

    $presented = api_hash_secret($secret);
    $valid = false;
    if ($key) {
        $valid = hash_equals((string) $key['secret_hash'], $presented);
        if (!$valid && !empty($key['prev_secret_hash']) && !empty($key['prev_secret_expires_at'])
            && api_epoch((string) $key['prev_secret_expires_at']) > time()) {
            $valid = hash_equals((string) $key['prev_secret_hash'], $presented);
        }
    } else {
        // Same work for an unknown prefix, so response timing does not reveal which prefixes exist.
        hash_equals(str_repeat('0', 64), $presented);
    }
    if (!$valid) {
        api_fail_auth('invalid_credentials', 'The API key is invalid.');
    }

    // Only a caller holding the real secret learns the key's state.
    if ($key['status'] !== 'active') {
        api_fail_auth('key_revoked', 'This API key has been revoked.');
    }
    if (!empty($key['expires_at']) && api_epoch((string) $key['expires_at']) <= time()) {
        api_fail_auth('key_expired', 'This API key has expired.');
    }

    api_ctx_set('key', $key);

    $allow = trim((string) ($key['ip_allowlist'] ?? ''));
    if ($allow !== '' && !api_ip_allowed(api_client_ip(), $allow)) {
        api_error(403, 'ip_not_allowed', 'This API key cannot be used from your IP address.');
    }

    // Per-key rate limit, measured from the request log (excluding already-throttled calls).
    $limit = max(1, (int) $key['rate_limit_per_min']);
    $cnt = $m->rawQuery(
        "SELECT COUNT(*) AS c FROM ep_api_logs WHERE api_key_id = ? AND created_at >= ? AND outcome <> 'rate_limited'",
        [(int) $key['id'], api_dt(time() - 60)]
    );
    $used = (int) ($cnt[0]['c'] ?? 0);
    api_ctx_set('rate', [$limit, $limit - $used - 1, time() + 60]);
    if ($used >= $limit) {
        header('Retry-After: 60');
        api_error(429, 'rate_limit_exceeded', "Rate limit of {$limit} requests per minute exceeded.");
    }

    $m->rawQuery('UPDATE ep_api_keys SET last_used_at = ?, last_used_ip = ? WHERE id = ?', [api_now(), api_client_ip(), (int) $key['id']]);

    // Permissions.
    $perms = [];
    foreach ((array) $m->rawQuery('SELECT * FROM ep_api_key_permissions WHERE api_key_id = ?', [(int) $key['id']]) as $p) {
        $perms[(string) $p['module']] = [
            'read' => (int) $p['can_read'] === 1,
            'create' => (int) $p['can_create'] === 1,
            'update' => (int) $p['can_update'] === 1,
            'delete' => (int) $p['can_delete'] === 1,
        ];
    }
    // A key with no job_publishing row (created before that scope existed) keeps what it had; DELETE /jobs/{id}
    // closes a job, so a legacy key that could delete jobs may still do so.
    api_ctx_set('legacy_close', !isset($perms['job_publishing']) && !empty($perms['jobs']['delete']));
    api_ctx_set('perms', api_effective_perms($perms, $allow));
    return $key;
}

/**
 * Permissions as enforced. A key created before the job_publishing scope existed has no row for
 * it and keeps the publish/close ability it already had through jobs:update; a key that has a
 * job_publishing row (every key saved from the dashboard after this scope was added) is judged
 * by that row alone. Missing recruitment_* rows mean "no access".
 *
 * $ipAllowlist (the key's stored allowlist) is passed only when enforcing: an explicit
 * job_publishing grant on a key WITHOUT an IP allowlist is ignored, so the rule "publishing needs an
 * allowlist" also holds if a row was written by anything other than the dashboard. The dashboard
 * passes null so it shows what is stored.
 *
 * @param array<string, array<string,bool>> $perms module => action => bool
 * @return array<string, array<string,bool>>
 */
function api_effective_perms(array $perms, ?string $ipAllowlist = null): array
{
    if (!isset($perms['job_publishing'])) {
        $perms['job_publishing'] = ['read' => false, 'create' => false, 'update' => !empty($perms['jobs']['update']), 'delete' => false];
    } elseif ($ipAllowlist !== null && trim($ipAllowlist) === '' && !empty($perms['job_publishing']['update'])) {
        $perms['job_publishing']['update'] = false;
    }
    return $perms;
}

/** Backend permission gate — every route goes through this. */
function api_authorize(string $module, string $action): void
{
    $modules = api_modules();
    $perms = api_ctx('perms');
    if (!isset($modules[$module]) || !in_array($action, $modules[$module]['actions'], true) || empty($perms[$module][$action])) {
        api_error(403, 'insufficient_permissions', 'This API key is not permitted to perform this action.', [
            'required' => $module . ':' . $action,
        ]);
    }
}

/**
 * Idempotency-Key support for POST. The first request with a key runs
 * normally and its response is stored; a retry with the same key and the
 * same body replays that response (header Idempotency-Replayed: true)
 * without running the handler, so no duplicate record or webhook is made.
 * Re-using a key with a different request is rejected.
 */
function api_idem_begin(string $path): void
{
    global $m;
    $hdr = $_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? '';
    if ($hdr === '') {
        return;
    }
    $hdr = trim((string) $hdr);
    if (!preg_match('/^[A-Za-z0-9_.:-]{8,64}$/', $hdr)) {
        api_error(400, 'invalid_idempotency_key', 'Idempotency-Key must be 8-64 characters: letters, digits, _ . : -');
    }
    $keyId = (int) (api_ctx('key')['id'] ?? 0);
    if ($keyId <= 0) {
        return;
    }
    if (mt_rand(1, 100) === 1) {
        $m->rawQuery('DELETE FROM ep_api_idempotency WHERE created_at < ?', [api_dt(time() - 86400)]);
    }
    $raw = (string) file_get_contents('php://input', false, null, 0, API_MAX_BODY_BYTES + 1);
    $hash = hash('sha256', 'POST ' . $path . "\n" . $raw);

    $row = $m->rawQuery('SELECT * FROM ep_api_idempotency WHERE api_key_id = ? AND idem_key = ?', [$keyId, $hdr]);
    if ($row && (int) $row[0]['status_code'] === 0 && api_epoch((string) $row[0]['created_at']) < time() - 60) {
        // Abandoned in-flight claim (the first attempt crashed): release it.
        $m->rawQuery('DELETE FROM ep_api_idempotency WHERE id = ?', [(int) $row[0]['id']]);
        $row = [];
    }
    if (!$row) {
        $m->rawQuery('INSERT IGNORE INTO ep_api_idempotency (api_key_id, idem_key, request_hash, status_code, created_at) VALUES (?, ?, ?, 0, ?)', [$keyId, $hdr, $hash, api_now()]);
        if ((int) $m->count === 1) {
            api_ctx_set('idem_key', $hdr);
            return;
        }
        $row = $m->rawQuery('SELECT * FROM ep_api_idempotency WHERE api_key_id = ? AND idem_key = ?', [$keyId, $hdr]);
        if (!$row) {
            return;
        }
    }
    $row = $row[0];
    if (!hash_equals((string) $row['request_hash'], $hash)) {
        api_error(422, 'idempotency_key_reused', 'This Idempotency-Key was already used with a different request.');
    }
    if ((int) $row['status_code'] === 0) {
        api_error(409, 'request_in_progress', 'A request with this Idempotency-Key is still being processed. Retry shortly.');
    }
    api_ctx_set('idem_replay', true);
    if (!headers_sent()) {
        header('Idempotency-Replayed: true');
    }
    $status = (int) $row['status_code'];
    if ($status === 204) {
        api_no_content();
    }
    api_send_headers($status);
    api_log_request($status);
    echo (string) $row['response_body'];
    exit;
}

/** Saves the response for the active Idempotency-Key. Errors are not stored, so a corrected request can reuse the key. */
function api_idem_store(int $status, string $body): void
{
    global $m;
    $key = api_ctx('idem_key');
    if (!$key || api_ctx('idem_replay')) {
        return;
    }
    api_ctx_set('idem_key', null);
    if ($status >= 400) {
        $m->rawQuery('DELETE FROM ep_api_idempotency WHERE api_key_id = ? AND idem_key = ?', [(int) (api_ctx('key')['id'] ?? 0), $key]);
        return;
    }
    $m->rawQuery('UPDATE ep_api_idempotency SET status_code = ?, response_body = ? WHERE api_key_id = ? AND idem_key = ?', [$status, $body, (int) (api_ctx('key')['id'] ?? 0), $key]);
}

/** Matches an IPv4/IPv6 address against a comma/space/newline list of IPs and CIDR ranges. */
function api_ip_allowed(string $ip, string $list): bool
{
    $ipBin = @inet_pton($ip);
    if ($ipBin === false) {
        return false;
    }
    foreach (preg_split('/[\s,;]+/', $list, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $entry) {
        $bits = null;
        if (strpos($entry, '/') !== false) {
            [$entry, $bitsStr] = explode('/', $entry, 2);
            $bits = (int) $bitsStr;
        }
        $netBin = @inet_pton($entry);
        if ($netBin === false || strlen($netBin) !== strlen($ipBin)) {
            continue;
        }
        $max = strlen($netBin) * 8;
        if ($bits === null) {
            $bits = $max;
        }
        if ($bits < 0 || $bits > $max) {
            continue;
        }
        $bytes = intdiv($bits, 8);
        if ($bytes > 0 && substr($ipBin, 0, $bytes) !== substr($netBin, 0, $bytes)) {
            continue;
        }
        $rem = $bits % 8;
        if ($rem === 0) {
            return true;
        }
        $mask = (0xFF << (8 - $rem)) & 0xFF;
        if ((ord($ipBin[$bytes]) & $mask) === (ord($netBin[$bytes]) & $mask)) {
            return true;
        }
    }
    return false;
}

/** Validates an allowlist textarea; returns [normalised string, invalid entries]. */
function api_normalise_allowlist(string $raw): array
{
    $good = [];
    $bad = [];
    foreach (preg_split('/[\s,;]+/', trim($raw), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $entry) {
        $ip = $entry;
        $bits = null;
        if (strpos($entry, '/') !== false) {
            [$ip, $b] = explode('/', $entry, 2);
            $bits = ctype_digit($b) ? (int) $b : -1;
        }
        $bin = @inet_pton($ip);
        if ($bin === false || ($bits !== null && ($bits < 0 || $bits > strlen($bin) * 8))) {
            $bad[] = $entry;
        } else {
            $good[] = $entry;
        }
    }
    return [implode("\n", array_values(array_unique($good))), $bad];
}

/* ---------------------------------------------------------------------
 * Key lifecycle (used by the admin dashboard)
 * ------------------------------------------------------------------ */

/** @return array{prefix:string, secret:string, token:string, uid:string} */
function api_generate_credentials(): array
{
    $prefix = 'ep_live_' . bin2hex(random_bytes(4));
    $secret = bin2hex(random_bytes(32));
    return [
        'prefix' => $prefix,
        'secret' => $secret,
        'token' => $prefix . '_' . $secret,
        'uid' => 'key_' . bin2hex(random_bytes(8)),
    ];
}

function api_key_effective_status(array $key): string
{
    if ($key['status'] === 'revoked') {
        return 'revoked';
    }
    if (!empty($key['expires_at']) && api_epoch((string) $key['expires_at']) <= time()) {
        return 'expired';
    }
    return 'active';
}

/* ---------------------------------------------------------------------
 * Routing
 * ------------------------------------------------------------------ */

/** Path below /api/v1, always starting with "/". */
function api_route_path(): string
{
    $uri = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
    $pos = strpos($uri, '/api/v1');
    $path = $pos === false ? '/' : substr($uri, $pos + 7);
    $path = preg_replace('#^/index\.php#', '', (string) $path);
    $path = '/' . trim((string) $path, '/');
    // /job-applications is the canonical name; /applications remains as an alias.
    $path = (string) preg_replace('#^/job-applications(?=/|$)#', '/applications', $path);
    return rawurldecode($path);
}

function api_all_routes(): array
{
    return array_merge(
        [
            ['GET', '/me', null, null, 'api_handle_me'],
        ],
        api_leads_routes(),
        api_blogs_routes(),
        api_jobs_routes(),
        api_applications_routes(),
        api_extras_routes(),
        api_recruitment_routes()
    );
}

function api_handle_me(array $p): void
{
    $key = api_ctx('key');
    api_ok([
        'key_id' => $key['key_uid'],
        'key_prefix' => $key['key_prefix'],
        'name' => $key['name'],
        'application' => $key['app_name'],
        'status' => api_key_effective_status($key),
        'expires_at' => api_iso($key['expires_at'] ?? null),
        'rate_limit_per_minute' => (int) $key['rate_limit_per_min'],
        'permissions' => api_ctx('perms'),
    ]);
}

function api_run(): void
{
    global $m;

    ini_set('display_errors', '0');
    // callMe.php opened a (no-op) session; make sure no session cookie leaves with an API response.
    header_remove('Set-Cookie');
    api_ctx_set('request_id', 'req_' . bin2hex(random_bytes(8)));

    set_exception_handler(function ($e) {
        error_log('[EduPortal API] ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
        api_ctx_set('error_code', 'internal_error');
        if (!headers_sent()) {
            api_json_out(500, [
                'success' => false,
                'message' => 'An unexpected error occurred. Quote the request id when contacting support.',
                'error_code' => 'INTERNAL_ERROR',
                'request_id' => api_ctx('request_id'),
            ]);
        }
    });

    // X-Forwarded-Proto is client-controllable, so it is honoured only when the
    // connection itself comes from a local/private proxy (never from the internet).
    $viaLocalProxy = function_exists('ep_webhook_ip_is_internal') && ep_webhook_ip_is_internal((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || ($viaLocalProxy && strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https');
    if (!$isHttps && defined('EP_ENV') && EP_ENV === 'production') {
        api_error(403, 'https_required', 'The API is only available over HTTPS.');
    }

    try {
        api_ensure_schema();
    } catch (Throwable $e) {
        error_log('EduPortal API schema check failed: ' . $e->getMessage());
        api_error(503, 'service_unavailable', 'The API is not installed on this server yet. Ask the administrator to run scripts/add-api-platform.sql.');
    }

    $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    $path = api_route_path();
    api_ctx_set('path', $path);
    if (strpos($path, '/recruitment/') === 0) {
        // Recruitment filters can carry free text about applicants: keep the query string out of our request log.
        api_ctx_set('strip_query', true);
    }

    if ($method === 'OPTIONS') {
        api_ctx_set('skip_log', true);
        header('Allow: GET, POST, PATCH, PUT, DELETE, OPTIONS');
        http_response_code(204);
        exit;
    }
    if ($path === '/diagnostics') {
        // Deployment self-check: tells you whether rewrite rules, the Authorization
        // header, HTTPS and JSON parsing work on THIS host. Booleans only: no header
        // value, key, path or version is ever echoed.
        api_ctx_set('skip_log', true);
        [$ah, $src] = api_auth_header();
        $parsed = null;
        if ($method === 'POST') {
            $raw = (string) file_get_contents('php://input', false, null, 0, 65536);
            $parsed = is_array(json_decode($raw, true));
        }
        api_ok([
            'routing_ok' => true,
            'https' => ['detected' => $isHttps, 'enforced' => defined('EP_ENV') && EP_ENV === 'production'],
            'authorization_header' => [
                'received' => $ah !== '',
                'delivered_via' => $src,
                'scheme_is_bearer' => (bool) preg_match('/^Bearer\s+\S+$/i', trim($ah)),
                'looks_like_eduportal_key' => (bool) preg_match('/^Bearer\s+ep_live_[0-9a-f]{8}_[0-9a-f]{64}$/i', trim($ah)),
            ],
            'json_body_parsed' => $parsed,
            'options_supported' => true,
        ], [], 200, 'Diagnostics (no secrets are returned).');
    }
    if ($path === '/health' || $path === '/') {
        api_ctx_set('skip_log', true);
        api_ok(['status' => 'ok', 'version' => API_VERSION, 'time' => gmdate('c')]);
    }

    // Credentials are accepted in headers only. A key in a URL ends up in
    // browser history, proxy and server logs, so such requests are refused
    // outright (and the query string is kept out of our own log).
    foreach (['api_key', 'apikey', 'key', 'token', 'access_token', 'secret', 'authorization'] as $leak) {
        if (isset($_GET[$leak])) {
            api_ctx_set('strip_query', true);
            api_error(400, 'credentials_in_query', 'Send credentials in the Authorization header, never in the URL.');
        }
    }

    api_authenticate();

    $allowed = [];
    foreach (api_all_routes() as $route) {
        [$rMethod, $rPath, $rModule, $rAction, $rHandler] = $route;
        $regex = '#^' . preg_replace(['#\{id\}#', '#\{slug\}#', '#\{type\}#'], ['(\d+)', '([A-Za-z0-9_-]{1,190})', '(resume|photo)'], $rPath) . '$#';
        if (!preg_match($regex, $path, $mm)) {
            continue;
        }
        if ($rMethod !== $method) {
            $allowed[$rMethod] = true;
            continue;
        }
        if ($rModule !== null) {
            api_authorize($rModule, $rAction);
        }
        if ($method === 'POST') {
            api_idem_begin($path);
        }
        array_shift($mm);
        $handlerParams = [];
        foreach ($mm as $val) {
            $handlerParams[] = ctype_digit($val) ? (int) $val : $val;
        }
        $rHandler($handlerParams);
        return;
    }
    if ($allowed) {
        header('Allow: ' . implode(', ', array_keys($allowed)));
        api_error(405, 'method_not_allowed', 'Method not allowed for this endpoint.', ['allowed' => array_keys($allowed)]);
    }
    api_error(404, 'not_found', 'No such endpoint.');
}

/* Resource handlers. */
require_once __DIR__ . '/leads.php';
require_once __DIR__ . '/blogs.php';
require_once __DIR__ . '/jobs.php';
require_once __DIR__ . '/applications.php';
require_once __DIR__ . '/extras.php';
require_once __DIR__ . '/recruitment.php';
