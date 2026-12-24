<?php
/**
 * AI Blog: one-time migration of saved API keys to a stable AI_BLOG_SECRET.
 *
 *   php scripts/ai-blog-encryption-migrate.php                 status (read only)
 *   php scripts/ai-blog-encryption-migrate.php --migrate       dry-run of the migration
 *   php scripts/ai-blog-encryption-migrate.php --migrate --apply   write
 *   php scripts/ai-blog-encryption-migrate.php --rollback          dry-run of the rollback
 *   php scripts/ai-blog-encryption-migrate.php --rollback --apply  restore the backed-up originals
 *
 * Output contains setting names and status words only: never a key, a secret,
 * a ciphertext or a masked fragment of either. CLI only; nothing runs on a web hit.
 * See docs/AI_BLOG_ENCRYPTION_MIGRATION.md.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "CLI only.\n";
    exit(1);
}

// Works in both layouts: includes/ (flat) and app/ (public/ layout).
$root = dirname(__DIR__);
$lib = is_dir($root . '/app') ? $root . '/app' : $root . '/includes';
require_once $lib . '/env.php';
require_once $lib . '/callMe.php';
require_once $lib . '/aiblog/core.php';

$args = array_slice($argv, 1);
$apply = in_array('--apply', $args, true);
$mode = in_array('--rollback', $args, true) ? 'rollback' : (in_array('--migrate', $args, true) ? 'migrate' : 'status');

$line = static function (string $k, string $v): void {
    echo str_pad($k, 26) . $v . "\n";
};

echo "AI Blog encryption migration  [" . $mode . ($apply && $mode !== 'status' ? ', APPLY' : ', dry-run') . "]\n";
echo str_repeat('-', 60) . "\n";
$line('Environment', defined('EP_ENV') ? EP_ENV : 'unknown');
$line('Stable AI_BLOG_SECRET', aiblog_enc_secret_state() === 'ok' ? 'set' : (aiblog_enc_secret_state() === 'weak' ? 'set but too short (min ' . AIBLOG_ENC_MIN_SECRET_LEN . ')' : 'NOT SET'));

if ($mode === 'status') {
    $s = aiblog_encryption_status();
    foreach ($s['rows'] as $k => $state) {
        $line($k, $state);
    }
    $line('Pending migration', (string) $s['pending']);
    $line('Migration complete', $s['done'] ? 'yes' : 'no');
    exit(0);
}

if ($mode === 'migrate') {
    $r = aiblog_encryption_migrate($apply);
} else {
    $r = aiblog_encryption_rollback($apply);
}
foreach ($r['rows'] as $k => $status) {
    $line($k, $status);
}
if ($r['error'] !== '') {
    $line('Error', $r['error']);
}
$line('Result', $r['ok'] ? 'OK' : 'FAILED / BLOCKED');
if ($mode === 'migrate' && !$apply && $r['ok']) {
    echo "\nDry-run only. Nothing was written. Re-run with --apply after taking a database backup.\n";
}
exit($r['ok'] ? 0 : 1);
