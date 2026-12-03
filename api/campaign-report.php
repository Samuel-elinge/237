<?php
/**
 * api/campaign-report.php — Campaign reporting API (JSON, read-only)
 * GET /api/campaigns/report?id=N[&from=YYYY-MM-DD&to=YYYY-MM-DD]   → one campaign's full report
 * GET /api/campaigns/report?business_id=N                          → campaigns visible to the caller for that business (summary)
 * GET /api/campaigns/report                                        → every campaign visible to the caller
 * Access: signed-in session only. Admins see all; assigned growth partners their campaigns; business owners their own
 * business's non-draft campaigns. An id the caller may not see returns 404 exactly like a missing one.
 */
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/marketing-campaigns.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

$out = function (int $code, array $body) { http_response_code($code); echo json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE); exit; };

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') $out(405, ['ok' => false, 'error' => 'method_not_allowed']);
if (!isLoggedIn()) $out(401, ['ok' => false, 'error' => 'authentication_required']);
$u = currentUser();
if (!mcReady()) $out(503, ['ok' => false, 'error' => 'campaigns_not_installed']);

$from = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['from'] ?? '') ? $_GET['from'] : null;
$to   = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['to'] ?? '') ? $_GET['to'] : null;

$meta = fn(array $c) => [
    'id' => (int)$c['id'], 'campaign_code' => $c['campaign_code'], 'name' => $c['name'], 'description' => $c['description'],
    'business_id' => (int)$c['business_id'], 'business' => $c['business_name'],
    'type' => $c['campaign_type'], 'channel' => $c['channel'], 'status' => $c['status'],
    'start_date' => $c['start_date'], 'end_date' => $c['end_date'],
    'budget' => $c['budget'] !== null ? (float)$c['budget'] : null, 'spend' => $c['spend'] !== null ? (float)$c['spend'] : null, 'currency' => $c['currency'],
    'objective' => $c['objective'], 'target_audience' => $c['target_audience'],
    'assigned_partner' => $c['partner_name'], 'created_at' => $c['created_at'],
    'utm' => ['source' => $c['utm_source'], 'medium' => $c['utm_medium'], 'campaign' => $c['utm_campaign'], 'content' => $c['utm_content'], 'term' => $c['utm_term']],
    'tracking_url' => mcTrackingUrl($c, false), 'qr_url' => mcTrackingUrl($c, true),
];

$id = (int)($_GET['id'] ?? 0);
if ($id) {
    $c = mcGet($id);
    if (!$c || !mcCanView($c, $u)) $out(404, ['ok' => false, 'error' => 'not_found']);
    $s = mcStats($c, $from, $to);
    $out(200, ['ok' => true, 'campaign' => $meta($c), 'range' => ['from' => $from, 'to' => $to], 'report' => $s]);
}

$rows = mcList($u, ['business_id' => (int)($_GET['business_id'] ?? 0) ?: null]);
$items = [];
foreach (array_slice($rows, 0, 100) as $c) {
    $s = mcStats($c, $from, $to);
    $items[] = $meta($c) + ['summary' => ['visits' => $s['visits']['total'], 'unique_visitors' => $s['visits']['unique_visitors'], 'qr_scans' => $s['visits']['qr_scans'],
        'whatsapp_clicks' => $s['headline']['whatsapp_clicks'], 'website_clicks' => $s['headline']['website_clicks'],
        'enquiries' => $s['headline']['enquiries'], 'booking_requests' => $s['headline']['booking_requests'],
        'cost_per_enquiry' => $s['cost']['cost_per_enquiry']]];
}
$out(200, ['ok' => true, 'count' => count($items), 'campaigns' => $items]);
