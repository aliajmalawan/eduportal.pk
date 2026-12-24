<?php
/**
 * Cron entry point: delivers queued outgoing webhooks and retries failures.
 *
 *   * * * * *  /usr/local/bin/php /home/<account>/public_html/scripts/webhook-worker.php
 *
 * Run it every minute. Each run delivers up to 100 due events (or stops after
 * ~50 s), applying each webhook's timeout, then prunes finished deliveries
 * older than 30 days. Overlapping runs are safe — rows are claimed atomically.
 * CLI only.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$_SERVER['HTTP_HOST'] = $_SERVER['HTTP_HOST'] ?? 'eduportal.pk';
require_once dirname(__DIR__) . '/includes/cms.php';
require_once dirname(__DIR__) . '/includes/api/schema.php';

api_ensure_schema();
$n = ep_webhook_run_due(100, 50);
if (mt_rand(1, 60) === 1) {
    ep_webhook_cleanup(30);
}
echo date('c') . " delivered/attempted: {$n}\n";
