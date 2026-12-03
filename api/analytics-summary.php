<?php
/**
 * api/analytics-summary.php — GET /api/analytics/summary?business_id=ID&days=30
 * Returns totals per event type, a daily series and traffic sources for ONE business.
 * Access: admin / operations admin, or the owner of that listing. Everyone else gets 403.
 */
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/analytics.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');

if (!isLoggedIn()) { http_response_code(401); echo json_encode(['ok' => false, 'error' => 'login_required']); exit; }

$bid  = (int)($_GET['business_id'] ?? 0);
$days = max(1, min((int)($_GET['days'] ?? 30), 365));
if ($bid <= 0 || !analyticsCanViewBusiness($bid)) { http_response_code(403); echo json_encode(['ok' => false, 'error' => 'forbidden']); exit; }

$from  = date('Y-m-d', strtotime('-' . ($days - 1) . ' days'));
$today = date('Y-m-d');
$pdo = db();

// Closed days from the pre-aggregated table, today from raw events (small, indexed)
$q = $pdo->prepare("SELECT summary_date AS d, event_type AS t, source AS s, SUM(event_count) AS c, SUM(unique_sessions) AS u
                    FROM analytics_daily_summaries WHERE business_id=? AND summary_date >= ? AND summary_date < ?
                    GROUP BY summary_date, event_type, source");
$q->execute([$bid, $from, $today]);
$rows = $q->fetchAll();

$q2 = $pdo->prepare("SELECT DATE(created_at) AS d, event_type AS t, COALESCE(source,'') AS s, COUNT(*) AS c, COUNT(DISTINCT session_hash) AS u
                     FROM analytics_events WHERE business_id=? AND created_at >= ?
                     GROUP BY DATE(created_at), event_type, COALESCE(source,'')");
$q2->execute([$bid, $today . ' 00:00:00']);
$rows = array_merge($rows, $q2->fetchAll());

$totals = []; $daily = []; $sources = [];
foreach ($rows as $r) {
    $totals[$r['t']] = ($totals[$r['t']] ?? 0) + (int)$r['c'];
    $daily[$r['d']][$r['t']] = ($daily[$r['d']][$r['t']] ?? 0) + (int)$r['c'];
    $s = $r['s'] !== '' ? $r['s'] : 'direct';
    $sources[$s] = ($sources[$s] ?? 0) + (int)$r['c'];
}
ksort($daily); arsort($totals); arsort($sources);

echo json_encode(['ok' => true, 'business_id' => $bid, 'from' => $from, 'to' => $today, 'days' => $days,
                  'totals' => $totals, 'daily' => $daily, 'sources' => $sources]);
