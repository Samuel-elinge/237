<?php
/**
 * cron/web-sync.php — daily synchronisation of connected Google Analytics 4 / Search Console accounts (Phase 5).
 * cPanel cron every 6 hours (accounts are only re-synced if >20h old or their retry window has opened):
 *   0 *\/6 * * *   /usr/local/bin/php /home/biz97h/public_html/cron/web-sync.php >/dev/null 2>&1
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/website-analytics.php';
$t = microtime(true);
echo json_encode(['web' => webSyncAll(100), 'seconds' => round(microtime(true) - $t, 2)]) . "\n";
