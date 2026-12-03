<?php
/**
 * cron/social-sync.php — daily synchronisation of connected social accounts (Phase 4).
 * cPanel cron, every 6 hours is plenty (accounts are only re-synced if >20h old or their retry window has opened):
 *   0 *\/6 * * *   /usr/local/bin/php /home/biz97h/public_html/cron/social-sync.php >/dev/null 2>&1
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/social.php';
$t = microtime(true);
$res = socialSyncAll(100);
echo json_encode(['social' => $res, 'seconds' => round(microtime(true) - $t, 2)]) . "\n";
