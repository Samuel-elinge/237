<?php
/**
 * cron/analytics-aggregate.php — sync legacy tracking, rebuild daily summaries, apply retention.
 * cPanel cron, every 15 minutes (minute field: slash-15):
 *   command: /usr/local/bin/php /home/biz97h/public_html/cron/analytics-aggregate.php
 * Optional args: php analytics-aggregate.php [days_to_rebuild=3]
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/analytics.php';
require_once __DIR__ . '/../includes/marketing-campaigns.php';

$days = isset($argv[1]) ? max(1, (int)$argv[1]) : 3;
$t = microtime(true);
$sync = analyticsSyncLegacy(50000);
$agg  = analyticsAggregate($days);
$camp = mcAutoStatus();   // scheduled -> active on start date, finished campaigns -> completed
$pur  = (date('G') === '3') ? analyticsPurge() : ['skipped' => true];   // retention runs in the 03:00 hour
echo json_encode(['sync' => $sync, 'aggregate' => $agg, 'campaigns' => $camp, 'purge' => $pur, 'seconds' => round(microtime(true) - $t, 2)]) . "\n";
