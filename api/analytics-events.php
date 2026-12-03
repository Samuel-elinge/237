<?php
/**
 * api/analytics-events.php — POST /api/analytics/events
 * Central event intake for the Marketing Performance module.
 *
 * Body (JSON): { business_id, event_type, campaign_id?, source?, medium?, campaign?, page?, entity_type?, entity_id?, meta? }
 *   or { business_ids: [..], event_type: "listing_impression" }  (batch of up to 30, impressions only)
 * Trusted values (timestamp, device, session, referrer) are derived server-side; client values are ignored.
 */
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/analytics.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');

function aeOut(int $code, array $body): void { http_response_code($code); echo json_encode($body); exit; }

if ($_SERVER['REQUEST_METHOD'] !== 'POST') aeOut(405, ['ok' => false, 'error' => 'method_not_allowed']);

// Same-origin only (blocks cross-site submissions and most scripted abuse)
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
$ref    = $_SERVER['HTTP_REFERER'] ?? '';
$site   = defined('SITE_URL') ? SITE_URL : '';
$okOrigin = ($origin !== '' && strpos($origin, $site) === 0) || ($origin === '' && $ref !== '' && strpos($ref, $site) === 0);
if (!$okOrigin) { analyticsLogFailure('bad_origin', []); aeOut(403, ['ok' => false, 'error' => 'forbidden_origin']); }

$raw = file_get_contents('php://input', false, null, 0, 8192);
$in  = $raw ? json_decode($raw, true) : null;
if (!is_array($in)) $in = $_POST;
if (!is_array($in) || !$in) { analyticsLogFailure('bad_payload', []); aeOut(400, ['ok' => false, 'error' => 'invalid_payload']); }

// Batch impressions
if (!empty($in['business_ids']) && is_array($in['business_ids'])) {
    if (($in['event_type'] ?? '') !== 'listing_impression') aeOut(400, ['ok' => false, 'error' => 'batch_only_for_impressions']);
    $stored = 0;
    foreach (array_slice(array_unique(array_map('intval', $in['business_ids'])), 0, 30) as $bid) {
        $r = analyticsTrack(['event_type' => 'listing_impression', 'business_id' => $bid, 'source' => $in['source'] ?? null,
                             'medium' => $in['medium'] ?? null, 'campaign' => $in['campaign'] ?? null, 'page' => $in['page'] ?? null,
                             'entity_type' => 'listing', 'entity_id' => $bid]);
        if (($r['status'] ?? '') === 'stored') $stored++;
    }
    aeOut(202, ['ok' => true, 'stored' => $stored]);
}

$r = analyticsTrack([
    'event_type'  => $in['event_type']  ?? '',
    'business_id' => $in['business_id'] ?? 0,
    'campaign_id' => $in['campaign_id'] ?? null,
    'source'      => $in['source']      ?? null,
    'medium'      => $in['medium']      ?? null,
    'campaign'    => $in['campaign']    ?? null,
    'page'        => $in['page']        ?? null,
    'entity_type' => $in['entity_type'] ?? null,
    'entity_id'   => $in['entity_id']   ?? null,
    'meta'        => $in['meta']        ?? null,
]);

if ($r['ok']) aeOut(202, ['ok' => true, 'status' => $r['status']]);
$code = ['rate_limited' => 429, 'server_error' => 500][$r['error'] ?? ''] ?? 422;
aeOut($code, ['ok' => false, 'error' => $r['error'] ?? 'rejected']);
