<?php
/**
 * Cron entry point for AI Blog Automation. CLI only.
 *
 * Run it HOURLY (it decides for itself, in the configured timezone —
 * Asia/Karachi by default — whether the weekly article is due, and also
 * retries failed jobs):
 *
 *   0 * * * *  /usr/local/bin/ea-php81 /home/<cpanel-user>/public_html/scripts/ai-blog-cron.php >> /home/<cpanel-user>/ai-blog-cron.log 2>&1
 *
 * Options:  --force   create and run a manual job now, ignoring the schedule
 *           --status  print settings summary and exit
 * Overlap is prevented with a MySQL named lock; a week can publish only once
 * (unique job key sched-YYYY-Www).
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$_SERVER['HTTP_HOST'] = $_SERVER['HTTP_HOST'] ?? 'eduportal.pk';
require_once dirname(__DIR__) . '/includes/cms.php';
require_once dirname(__DIR__) . '/includes/aiblog/pipeline.php';

date_default_timezone_set('Asia/Karachi');
aiblog_ensure_schema();
if (in_array('--status', $argv ?? [], true)) {
    $n = aiblog_next_run();
    echo 'enabled=' . aiblog_setting('enabled') . ' next=' . ($n ? $n->format('c') : 'n/a') . "\n";
    exit(0);
}
foreach (aiblog_cron_tick(in_array('--force', $argv ?? [], true)) as $line) {
    echo date('c') . ' ' . $line . "\n";
}
