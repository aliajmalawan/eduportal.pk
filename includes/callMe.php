<?php 

if (session_status() === PHP_SESSION_NONE) {
    // Hardened session cookie: httponly stops an XSS payload anywhere on the
    // site from reading the cookie via document.cookie; samesite=Lax blocks
    // it being sent on a cross-site navigation/form post; secure is enabled
    // only when the request actually arrived over HTTPS, so local HTTP
    // development keeps working. None of this was previously set, so every
    // session -- including admin logins -- ran on PHP's insecure defaults.
    $isHttps = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'domain'   => '',
        'secure'   => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    ini_set('session.use_strict_mode', '1');
    session_start();
}

require_once('MysqliDb.php');
require_once __DIR__ . '/env.php';

if (!defined('EP_ENV')) {
    // APP_ENV in .env wins when set (needed for CLI/cron runs, which have
    // no HTTP_HOST). Otherwise a localhost-style host means local XAMPP,
    // and anything else — including CLI on the live server — is production.
    $appEnv = strtolower(ep_env('APP_ENV'));
    if ($appEnv === 'local' || $appEnv === 'production') {
        define('EP_ENV', $appEnv);
    } else {
        $reqHost = strtolower(preg_replace('/:\d+$/', '', $_SERVER['HTTP_HOST'] ?? ''));
        $isLocalHost = in_array($reqHost, ['localhost', '127.0.0.1', '::1', '[::1]'], true)
            || str_ends_with($reqHost, '.test')
            || str_ends_with($reqHost, '.local');
        define('EP_ENV', $isLocalHost ? 'local' : 'production');
    }
}

// Database settings per environment. The production password is never
// written here: it comes from DB_PASS in the server's .env (gitignored),
// so it cannot leak through the repository. DB_HOST/DB_USER/DB_NAME in
// .env override the defaults below for either environment.
$dbConfigs = [
    'local' => [
        'host' => 'localhost',
        'user' => 'root',
        'pass' => '',
        'name' => 'eduportal',
    ],
    'production' => [
        'host' => 'localhost',
        'user' => 'smsknowc_edupotalwebsite_user',
        'pass' => '',
        'name' => 'smsknowc_edupotalwebsite',
    ],
];
$dbConfig = [
    'host' => ep_env('DB_HOST', $dbConfigs[EP_ENV]['host']),
    'user' => ep_env('DB_USER', $dbConfigs[EP_ENV]['user']),
    'pass' => ep_env('DB_PASS', $dbConfigs[EP_ENV]['pass']),
    'name' => ep_env('DB_NAME', $dbConfigs[EP_ENV]['name']),
];
unset($dbConfigs);

if (!isset($m) || !($m instanceof MysqliDb)) {
    try {
        // MysqliDb connects lazily: the constructor only stores settings,
        // and the real connection is made inside connect() when mysqli()
        // is first called — which is why the @ belongs on that call, not
        // on the constructor.
        //
        // The @ is deliberate. A failed connection makes mysqli emit a PHP
        // *warning* (the host name and the absolute path to MysqliDb.php)
        // before it ever throws, and a warning cannot be caught — with
        // display_errors on it prints straight into the public response,
        // ahead of the clean 503 message below. Nothing is lost by
        // suppressing it: the exception is caught and logged in full.
        $m = new MysqliDb($dbConfig['host'], $dbConfig['user'], $dbConfig['pass'], $dbConfig['name']);
        $db = @$m->mysqli();
        if ($db->connect_errno) {
            throw new RuntimeException('MySQL connect error ' . $db->connect_errno . ': ' . $db->connect_error);
        }
        mysqli_set_charset($db, 'utf8mb4');
    } catch (Throwable $e) {
        // Full diagnostics go to the server error log only. The public
        // response deliberately names no file, database engine or
        // credential location — the previous message pointed visitors
        // straight at includes/callMe.php as the place credentials live.
        error_log('[EduPortal] Database connection failed (' . EP_ENV . '): ' . $e->getMessage()
            . ' (see includes/callMe.php and .env for connection settings)');
        http_response_code(503);
        header('Content-Type: text/plain; charset=UTF-8');
        header('Retry-After: 120');
        exit('Service temporarily unavailable. Please try again in a few minutes.');
    }
}

if (!defined('DOMAIN')) {
    $host = $_SERVER['HTTP_HOST'] ?? '';
    if ($host === 'eduportal.pk' || $host === 'www.eduportal.pk') {
        // Production
        define('DOMAIN', 'https://eduportal.pk/');
        define('ADMIN', 'https://eduportal.pk/cms/');
    } else {
        // Local/dev: build the base URL from the actual host + sub-folder
        // (e.g. http://localhost/eduportal/) so links never leak to production.
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $siteRoot = str_replace('\\', '/', rtrim(dirname(__DIR__), '/\\'));
        $docRoot = str_replace('\\', '/', rtrim($_SERVER['DOCUMENT_ROOT'] ?? '', '/'));
        $basePath = ($docRoot !== '' && str_starts_with($siteRoot, $docRoot))
            ? substr($siteRoot, strlen($docRoot))
            : '';
        define('DOMAIN', $scheme . '://' . $host . $basePath . '/');
        define('ADMIN', $scheme . '://' . $host . $basePath . '/cms/');
    }
}

?>