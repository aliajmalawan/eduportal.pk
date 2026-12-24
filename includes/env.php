<?php
/**
 * Minimal .env loader — no Composer/vendor dependency exists in this
 * project, so this is a small dependency-free parser rather than pulling
 * in vlucas/phpdotenv for two variables.
 *
 * Only for secrets that must never touch the database, git, or frontend
 * code (currently: GOOGLE_PLACES_API_KEY, GOOGLE_PLACE_ID) — everything
 * else in this project continues to use ep_site_settings, which remains
 * the right place for non-secret/admin-editable configuration.
 */

// The live server runs PHP 7.4, which lacks these PHP 8 helpers. includes/
// cms.php has the same polyfills, but callMe.php and the Google Reviews cron
// load this file before cms.php, so they must exist here too.
if (!function_exists('str_contains')) {
    function str_contains(string $haystack, string $needle): bool {
        return $needle === '' || strpos($haystack, $needle) !== false;
    }
}
if (!function_exists('str_starts_with')) {
    function str_starts_with(string $haystack, string $needle): bool {
        return $needle === '' || strncmp($haystack, $needle, strlen($needle)) === 0;
    }
}
if (!function_exists('str_ends_with')) {
    function str_ends_with(string $haystack, string $needle): bool {
        return $needle === '' || substr($haystack, -strlen($needle)) === $needle;
    }
}

if (!function_exists('ep_load_env')) {
    function ep_load_env(): void
    {
        static $loaded = false;
        if ($loaded) {
            return;
        }
        $loaded = true;

        $path = dirname(__DIR__) . '/.env';
        if (!is_file($path) || !is_readable($path)) {
            return;
        }

        foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            if (!str_contains($line, '=')) {
                continue;
            }
            [$key, $value] = explode('=', $line, 2);
            $key = trim($key);
            $value = trim($value);
            if ($value !== '' && $value[0] === '"' && substr($value, -1) === '"') {
                $value = substr($value, 1, -1);
            } elseif ($value !== '' && $value[0] === "'" && substr($value, -1) === "'") {
                $value = substr($value, 1, -1);
            }
            if ($key === '') {
                continue;
            }
            // getenv(false)-safe: only set if not already defined by the
            // real server environment, which always takes precedence.
            if (getenv($key) === false) {
                putenv($key . '=' . $value);
            }
        }
    }
}

if (!function_exists('ep_env')) {
    function ep_env(string $key, string $default = ''): string
    {
        ep_load_env();
        $value = getenv($key);
        return $value === false ? $default : $value;
    }
}
