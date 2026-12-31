<?php
/**
 * Helper for tests/api/recruitment.php: appends one note from a separate PHP process, so the test can
 * really race several writers against the same application row.
 *
 *   php tests/api/recruitment-worker.php <application_id> <api_key_id> <marker> <note>
 *
 * Prints the result word (appended|noop|full|missing). Local, disposable databases only.
 */
putenv('APP_ENV=local');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
if (!preg_match('/_(dev|test)$/', (string) getenv('DB_NAME'))) {
    fwrite(STDERR, "Refusing to run: DB_NAME must be a disposable database.\n");
    exit(2);
}
require_once dirname(__DIR__, 2) . '/includes/api/core.php';
require_once dirname(__DIR__, 2) . '/includes/api/webhooks.php';
if (!defined('EP_ENV') || EP_ENV !== 'local' || $argc < 5) {
    exit(2);
}
global $m;
api_ctx_set('key', ['id' => (int) $argv[2], 'key_prefix' => 'ep_live_worker0']);
api_ctx_set('request_id', 'req_w' . getmypid());
if (!api_rec_audit_ready()) {
    echo "audit_unavailable\n";
    exit(3);
}
echo api_rec_note_append((int) $argv[1], (string) $argv[4], (string) $argv[3]), "\n";
