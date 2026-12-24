<?php
/**
 * AI Blog Automation — provider services (OpenAI, Google Gemini, Anthropic Claude).
 *
 * Every provider exposes the same two operations:
 *   aiblog_text($provider, $system, $user, $jobId)   -> ['text'=>..., 'model'=>..., 'tokens_in'=>..., 'tokens_out'=>...]
 *   aiblog_image($provider, $prompt, $jobId)         -> ['bytes'=>binary image, 'model'=>...]
 * plus aiblog_test_connection($provider) which calls the cheap "list models"
 * endpoint (no tokens consumed). All calls go through aiblog_http() which
 * applies timeout + retry and writes ep_ai_blog_provider_logs.
 *
 * Tests can replace the transport: $GLOBALS['EP_AIBLOG_HTTP'] = fn($method,$url,$headers,$body,$timeout) => [status, body].
 */

function aiblog_providers(): array
{
    return [
        'openai' => 'OpenAI',
        'gemini' => 'Google Gemini',
        'claude' => 'Anthropic Claude',
    ];
}

/** API failure with a machine-readable kind (invalid_key|no_credits|model_unavailable|rate_limited|transport|server|other). */
class AiBlogApiError extends RuntimeException
{
    public string $kind = 'other';
    public int $status = 0;
}

/** Remove anything that looks like an API key (and every configured key) from text before it is logged or shown. */
function aiblog_redact(string $text): string
{
    foreach (array_keys(aiblog_providers()) as $p) {
        $k = trim(aiblog_setting('key_' . $p));
        if (strlen($k) >= 8) {
            $text = str_replace($k, '[redacted]', $text);
        }
    }
    return preg_replace('/(sk-[A-Za-z0-9_\-\*]{6,}|AIza[0-9A-Za-z_\-\*]{10,}|Bearer\s+\S+)/', '[redacted]', $text);
}

function aiblog_classify_error(int $status, ?array $data, string $raw): string
{
    $msg = strtolower((string) (is_array($data) ? ($data['error']['message'] ?? $data['error'] ?? '') : '') . ' ' . (is_array($data) ? (string) ($data['error']['code'] ?? '') . ' ' . (string) ($data['error']['type'] ?? '') . ' ' . (string) ($data['error']['status'] ?? '') : ''));
    if ($status === 0) {
        return 'transport';
    }
    if (str_contains($msg, 'insufficient_quota') || str_contains($msg, 'credit balance') || str_contains($msg, 'billing') || str_contains($msg, 'exceeded your current quota') || $status === 402) {
        return 'no_credits';
    }
    if ($status === 401 || str_contains($msg, 'api key not valid') || str_contains($msg, 'api_key_invalid') || str_contains($msg, 'invalid x-api-key') || str_contains($msg, 'incorrect api key') || str_contains($msg, 'invalid_api_key') || str_contains($msg, 'authentication')) {
        return 'invalid_key';
    }
    if (str_contains($msg, 'must be verified') || str_contains($msg, 'organization verification')) {
        return 'model_unavailable';
    }
    if ($status === 404 || str_contains($msg, 'model_not_found') || str_contains($msg, 'does not exist') || str_contains($msg, 'not found') || str_contains($msg, 'not supported for generatecontent')) {
        return 'model_unavailable';
    }
    if ($status === 403) {
        return 'invalid_key';       // key valid but not permitted == unusable for our purpose
    }
    if ($status === 429) {
        return 'rate_limited';
    }
    return $status >= 500 ? 'server' : 'other';
}

/** @return array{0:int,1:string} [http status, body] — status 0 = transport failure */
function aiblog_http_raw(string $method, string $url, array $headers, ?string $body, int $timeout): array
{
    if (!empty($GLOBALS['EP_AIBLOG_HTTP']) && is_callable($GLOBALS['EP_AIBLOG_HTTP'])) {
        return ($GLOBALS['EP_AIBLOG_HTTP'])($method, $url, $headers, $body, $timeout);
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_SSL_VERIFYPEER => true,
    ]);
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    }
    $resp = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($resp === false) {
        return [0, $err !== '' ? $err : 'transport error'];
    }
    return [$status, (string) $resp];
}

/**
 * JSON call with retry (network errors, 408/429/5xx) and logging.
 *
 * @return array{status:int,data:?array,raw:string}
 * @throws RuntimeException after the last failed attempt (message has no secrets)
 */
function aiblog_http_json(string $provider, string $purpose, ?string $model, string $method, string $url, array $headers, ?array $payload, ?int $jobId, int $retries = 2): array
{
    $timeout = max(20, (int) aiblog_setting('timeout_seconds'));
    $body = $payload !== null ? json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null;
    $headers[] = 'Content-Type: application/json';
    $last = '';
    $lastStatus = 0;
    $lastData = null;
    for ($attempt = 1; $attempt <= $retries + 1; $attempt++) {
        $t0 = microtime(true);
        [$status, $raw] = aiblog_http_raw($method, $url, $headers, $body, $timeout);
        $ms = (int) round((microtime(true) - $t0) * 1000);
        $data = json_decode($raw, true);
        $ok = $status >= 200 && $status < 300 && is_array($data);
        $tin = $tout = null;
        if ($ok) {
            $u = $data['usage'] ?? $data['usageMetadata'] ?? [];
            $tin = $u['prompt_tokens'] ?? $u['input_tokens'] ?? $u['promptTokenCount'] ?? null;
            $tout = $u['completion_tokens'] ?? $u['output_tokens'] ?? $u['candidatesTokenCount'] ?? null;
        } else {
            $msg = is_array($data) ? ($data['error']['message'] ?? ($data['error'] ?? '')) : '';
            $last = aiblog_redact('HTTP ' . $status . ': ' . (is_string($msg) && $msg !== '' ? $msg : mb_substr($status === 0 ? $raw : strip_tags($raw), 0, 300)));
            $lastStatus = $status;
            $lastData = is_array($data) ? $data : null;
        }
        aiblog_log_call($jobId, $provider, $purpose, $model, $ok, $status ?: null, $ms, $tin !== null ? (int) $tin : null, $tout !== null ? (int) $tout : null, $attempt, $ok ? null : $last);
        if ($ok) {
            return ['status' => $status, 'data' => $data, 'raw' => $raw];
        }
        $retryable = ($status === 0 || $status === 408 || $status === 429 || $status >= 500)
            && aiblog_classify_error($status, is_array($data) ? $data : null, '') !== 'no_credits';
        if (!$retryable || $attempt > $retries) {
            break;
        }
        if (empty($GLOBALS["EP_AIBLOG_NO_SLEEP"])) {
            sleep(min(20, 2 ** $attempt * 2));
        }
    }
    $e = new AiBlogApiError($provider . ' request failed — ' . $last);
    $e->status = $lastStatus;
    $e->kind = aiblog_classify_error($lastStatus, $lastData, '');
    throw $e;
}

function aiblog_key(string $provider): string
{
    $k = trim(aiblog_setting('key_' . $provider));
    if ($k === '') {
        throw new RuntimeException(aiblog_providers()[$provider] . ' API key is not configured.');
    }
    return $k;
}

/** Text generation. */
function aiblog_text(string $provider, string $system, string $user, ?int $jobId = null, int $maxTokens = 7000): array
{
    $key = aiblog_key($provider);
    $model = aiblog_setting('model_' . $provider);
    switch ($provider) {
        case 'openai':
            $r = aiblog_http_json('openai', 'article', $model, 'POST', 'https://api.openai.com/v1/chat/completions',
                ['Authorization: Bearer ' . $key],
                [
                    'model' => $model,
                    'messages' => [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => $user]],
                    'response_format' => ['type' => 'json_object'],
                    'max_completion_tokens' => $maxTokens,
                ], $jobId);
            $text = (string) ($r['data']['choices'][0]['message']['content'] ?? '');
            $in = $r['data']['usage']['prompt_tokens'] ?? null;
            $out = $r['data']['usage']['completion_tokens'] ?? null;
            break;
        case 'gemini':
            $r = aiblog_http_json('gemini', 'article', $model, 'POST',
                'https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode($model) . ':generateContent',
                ['x-goog-api-key: ' . $key],
                [
                    'systemInstruction' => ['parts' => [['text' => $system]]],
                    'contents' => [['role' => 'user', 'parts' => [['text' => $user]]]],
                    'generationConfig' => ['responseMimeType' => 'application/json', 'maxOutputTokens' => $maxTokens],
                ], $jobId);
            $text = '';
            foreach ($r['data']['candidates'][0]['content']['parts'] ?? [] as $part) {
                $text .= (string) ($part['text'] ?? '');
            }
            $in = $r['data']['usageMetadata']['promptTokenCount'] ?? null;
            $out = $r['data']['usageMetadata']['candidatesTokenCount'] ?? null;
            break;
        case 'claude':
            $r = aiblog_http_json('claude', 'article', $model, 'POST', 'https://api.anthropic.com/v1/messages',
                ['x-api-key: ' . $key, 'anthropic-version: 2023-06-01'],
                [
                    'model' => $model,
                    'max_tokens' => $maxTokens,
                    'system' => $system,
                    'messages' => [['role' => 'user', 'content' => $user]],
                ], $jobId);
            $text = '';
            foreach ($r['data']['content'] ?? [] as $blk) {
                if (($blk['type'] ?? '') === 'text') {
                    $text .= (string) $blk['text'];
                }
            }
            $in = $r['data']['usage']['input_tokens'] ?? null;
            $out = $r['data']['usage']['output_tokens'] ?? null;
            break;
        default:
            throw new InvalidArgumentException('Unknown provider: ' . $provider);
    }
    if (trim($text) === '') {
        throw new RuntimeException($provider . ' returned an empty response.');
    }
    return ['text' => $text, 'model' => $model, 'tokens_in' => $in, 'tokens_out' => $out];
}

/** Image generation (OpenAI and Gemini; Anthropic has no image API). */
function aiblog_image(string $provider, string $prompt, ?int $jobId = null): array
{
    $key = aiblog_key($provider);
    if ($provider === 'openai') {
        $model = aiblog_setting('image_model_openai');
        // Landscape, medium quality. If the model rejects an optional parameter (HTTP 400 naming it),
        // retry with fewer parameters; any other error is surfaced unchanged.
        $variants = [
            ['size' => '1536x1024', 'quality' => 'medium'],
            ['size' => '1536x1024'],
            [],
        ];
        $r = null;
        foreach ($variants as $i => $extra) {
            try {
                $r = aiblog_http_json('openai', 'image', $model, 'POST', 'https://api.openai.com/v1/images/generations',
                    ['Authorization: Bearer ' . $key],
                    ['model' => $model, 'prompt' => $prompt, 'n' => 1] + $extra, $jobId, 1);
                break;
            } catch (AiBlogApiError $e) {
                $paramProblem = $e->status === 400 && preg_match('/\b(quality|size|unknown parameter|unsupported parameter|invalid value)\b/i', $e->getMessage());
                if (!$paramProblem || $i === count($variants) - 1) {
                    throw $e;
                }
            }
        }
        $b64 = $r['data']['data'][0]['b64_json'] ?? '';
        if ($b64 === '' && !empty($r['data']['data'][0]['url'])) {
            [$st, $bin] = aiblog_http_raw('GET', (string) $r['data']['data'][0]['url'], [], null, 60);
            if ($st === 200 && $bin !== '') {
                return ['bytes' => $bin, 'model' => $model];
            }
        }
        $bytes = $b64 !== '' ? base64_decode($b64, true) : false;
    } elseif ($provider === 'gemini') {
        $model = aiblog_setting('image_model_gemini');
        $r = aiblog_http_json('gemini', 'image', $model, 'POST',
            'https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode($model) . ':generateContent',
            ['x-goog-api-key: ' . $key],
            ['contents' => [['parts' => [['text' => $prompt]]]], 'generationConfig' => ['responseModalities' => ['TEXT', 'IMAGE']]], $jobId, 1);
        $bytes = false;
        foreach ($r['data']['candidates'][0]['content']['parts'] ?? [] as $part) {
            $d = $part['inlineData']['data'] ?? ($part['inline_data']['data'] ?? '');
            if ($d !== '') {
                $bytes = base64_decode($d, true);
                break;
            }
        }
    } else {
        throw new InvalidArgumentException('Image provider must be openai or gemini.');
    }
    if (!is_string($bytes) || strlen($bytes) < 1000) {
        throw new RuntimeException($provider . ' returned no usable image data.');
    }
    return ['bytes' => $bytes, 'model' => $model];
}

/** Saved key present and provider switched on. */
function aiblog_provider_usable(string $p): bool
{
    return isset(aiblog_providers()[$p]) && trim(aiblog_setting('key_' . $p)) !== '' && aiblog_setting('enabled_' . $p) !== '0';
}

/** Saved key present, enabled and the last REAL connection test succeeded. */
function aiblog_provider_verified(string $p): bool
{
    return aiblog_provider_usable($p) && aiblog_setting('test_status_' . $p) === 'ok';
}

/** Short human text for an error kind. */
function aiblog_kind_label(string $kind): string
{
    return [
        'invalid_key' => 'Invalid API key',
        'no_credits' => 'Insufficient API credits / quota',
        'model_unavailable' => 'Model not available',
        'rate_limited' => 'Rate limited by the provider',
        'transport' => 'Connection failed',
        'server' => 'Provider server error',
        'not_configured' => 'No API key saved',
        'disabled' => 'Provider is disabled',
        'other' => 'Request rejected',
    ][$kind] ?? 'Error';
}

/**
 * Real connection test: (1) list models with the key, (2) confirm the
 * configured model exists, (3) send one tiny generation request (<=16 output
 * tokens) so billing/credit problems surface. Every step is a real HTTP call to
 * the provider; the result is only persisted when no test transport is
 * installed, so mocked runs can never show up as "Connected".
 *
 * @return array{ok:bool,kind:string,message:string,mock:bool}
 */
function aiblog_test_connection(string $provider): array
{
    $mock = !empty($GLOBALS['EP_AIBLOG_HTTP']);
    $res = ['ok' => false, 'kind' => 'other', 'message' => '', 'mock' => $mock];
    try {
        if (!isset(aiblog_providers()[$provider])) {
            throw new InvalidArgumentException('Unknown provider.');
        }
        if (trim(aiblog_setting('key_' . $provider)) === '') {
            $res['kind'] = 'not_configured';
            throw new RuntimeException('No API key saved for this provider.');
        }
        $key = aiblog_key($provider);
        $model = aiblog_setting('model_' . $provider);
        if ($provider === 'openai') {
            $r = aiblog_http_json('openai', 'test', $model, 'GET', 'https://api.openai.com/v1/models', ['Authorization: Bearer ' . $key], null, null, 0);
            $ids = array_column($r['data']['data'] ?? [], 'id');
        } elseif ($provider === 'gemini') {
            $r = aiblog_http_json('gemini', 'test', $model, 'GET', 'https://generativelanguage.googleapis.com/v1beta/models?pageSize=200', ['x-goog-api-key: ' . $key], null, null, 0);
            $ids = array_map(static fn($x) => preg_replace('#^models/#', '', (string) ($x['name'] ?? '')), $r['data']['models'] ?? []);
        } else {
            $r = aiblog_http_json('claude', 'test', $model, 'GET', 'https://api.anthropic.com/v1/models?limit=100', ['x-api-key: ' . $key, 'anthropic-version: 2023-06-01'], null, null, 0);
            $ids = array_column($r['data']['data'] ?? [], 'id');
        }
        if ($model === '' || !in_array($model, $ids, true)) {
            $res['kind'] = 'model_unavailable';
            $sample = implode(', ', array_slice(array_filter($ids, static fn($i) => $provider !== 'openai' || preg_match('/^(gpt|o\d)/', $i)), 0, 8));
            throw new RuntimeException('Key accepted, but model "' . $model . '" is not available to this key.' . ($sample !== '' ? ' Some available models: ' . $sample . '.' : ''));
        }
        // tiny real generation: proves the model answers and billing is active
        if ($provider === 'openai') {
            aiblog_http_json('openai', 'test', $model, 'POST', 'https://api.openai.com/v1/chat/completions', ['Authorization: Bearer ' . $key],
                ['model' => $model, 'messages' => [['role' => 'user', 'content' => 'Reply with the word OK.']], 'max_completion_tokens' => 16], null, 0);
        } elseif ($provider === 'gemini') {
            aiblog_http_json('gemini', 'test', $model, 'POST', 'https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode($model) . ':generateContent', ['x-goog-api-key: ' . $key],
                ['contents' => [['role' => 'user', 'parts' => [['text' => 'Reply with the word OK.']]]], 'generationConfig' => ['maxOutputTokens' => 16]], null, 0);
        } else {
            aiblog_http_json('claude', 'test', $model, 'POST', 'https://api.anthropic.com/v1/messages', ['x-api-key: ' . $key, 'anthropic-version: 2023-06-01'],
                ['model' => $model, 'max_tokens' => 16, 'messages' => [['role' => 'user', 'content' => 'Reply with the word OK.']]], null, 0);
        }
        $res = ['ok' => true, 'kind' => 'ok', 'message' => 'Connection successful. Model "' . $model . '" answered a test request.', 'mock' => $mock];
    } catch (Throwable $e) {
        if ($e instanceof AiBlogApiError) {
            $res['kind'] = $e->kind;
        }
        $res['message'] = aiblog_kind_label($res['kind']) . ' — ' . aiblog_redact($e->getMessage());
    }
    if (!$mock && isset(aiblog_providers()[$provider])) {
        aiblog_set('test_status_' . $provider, $res['ok'] ? 'ok' : 'fail');
        aiblog_set('test_kind_' . $provider, $res['kind']);
        aiblog_set('test_msg_' . $provider, mb_substr($res['message'], 0, 400));
        aiblog_set('test_at_' . $provider, date('Y-m-d H:i:s'));
        if ($res['ok']) {
            aiblog_set('test_ok_at_' . $provider, date('Y-m-d H:i:s'));
        }
    }
    return $res;
}

/** Forget the stored test result (after the key / model changes). */
function aiblog_reset_test(string $p): void
{
    foreach (['test_status_', 'test_kind_', 'test_msg_', 'test_at_'] as $k) {
        aiblog_set($k . $p, '');
    }
}

/** Run text generation on primary then fallback provider (only enabled providers with a key). */
function aiblog_text_with_fallback(string $system, string $user, ?int $jobId, ?string &$usedProvider = null, int $maxTokens = 7000): array
{
    $order = array_values(array_unique(array_filter([aiblog_setting('primary_provider'), aiblog_setting('fallback_provider')], static fn($p) => aiblog_provider_usable((string) $p))));
    if (!$order) {
        throw new RuntimeException('No enabled AI provider with a saved API key is selected. Configure one under AI API Settings.');
    }
    $errors = [];
    foreach ($order as $p) {
        try {
            $res = aiblog_text($p, $system, $user, $jobId, $maxTokens);
            $usedProvider = $p;
            return $res;
        } catch (Throwable $e) {
            $errors[] = aiblog_redact($e->getMessage());
        }
    }
    throw new RuntimeException(implode(' | ', $errors));
}
