<?php
/**
 * includes/analytics.php — 237Biz central event tracking service
 * Marketing Performance Module, Phase 1.
 *
 *   analyticsTrack(array $event, array $opts = []): array
 *   analyticsSyncLegacy(int $maxRows = 20000): array
 *   analyticsAggregate(int $days = 3): array
 *   analyticsPurge(): array
 *
 * Design rules:
 *  - trusted values (timestamp, business existence, session, device) are derived server-side
 *  - no cookies, no raw IPs, no PII: session id = daily-rotating hash
 *  - existing tables are left untouched and synced in idempotently (legacy_ref)
 */
if (!defined('ANALYTICS_RETENTION_MONTHS')) define('ANALYTICS_RETENTION_MONTHS', 14);
if (!defined('ANALYTICS_RATE_PER_MIN'))     define('ANALYTICS_RATE_PER_MIN', 90);

/** Event type registry (code => [dedup_minutes, public]) — DB table is the source of truth, this is the fallback. */
function analyticsEventTypes(): array {
    static $types = null;
    if ($types !== null) return $types;
    $types = [];
    try {
        foreach (db()->query("SELECT code, dedup_minutes, accepts_public FROM analytics_event_types WHERE active=1") as $r) {
            $types[$r['code']] = ['dedup' => (int)$r['dedup_minutes'], 'public' => (bool)$r['accepts_public']];
        }
    } catch (Throwable $e) { /* table missing — fall through to defaults */ }
    if (!$types) {
        foreach (['listing_impression'=>5,'listing_view'=>30,'whatsapp_click'=>10,'phone_click'=>10,'email_click'=>10,
                  'website_click'=>10,'product_view'=>10,'offer_view'=>30,'qr_scan'=>30,'campaign_visit'=>30] as $c => $d) {
            $types[$c] = ['dedup' => $d, 'public' => true];
        }
    }
    return $types;
}

function analyticsClientIp(): string {
    return $_SERVER['HTTP_CF_CONNECTING_IP'] ?? $_SERVER['REMOTE_ADDR'] ?? '';
}

function analyticsUserAgent(): string {
    return mb_substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 300);
}

function analyticsIsBot(string $ua): bool {
    if ($ua === '') return true;
    return (bool)preg_match('/bot|crawl|spider|slurp|curl|wget|python-requests|httpclient|headless|phantom|scrapy|facebookexternalhit|preview|monitor|uptime/i', $ua);
}

function analyticsDevice(string $ua): string {
    if (preg_match('/ipad|tablet|kindle|silk/i', $ua)) return 'tablet';
    if (preg_match('/mobile|iphone|android|opera mini/i', $ua)) return 'mobile';
    return $ua === '' ? 'unknown' : 'desktop';
}

/** Daily-rotating, cookie-free visitor/session hash. */
function analyticsSessionHash(): string {
    $salt = defined('ANALYTICS_SALT') ? ANALYTICS_SALT : (defined('SITE_URL') ? SITE_URL : '237biz');
    return hash('sha256', analyticsClientIp() . '|' . analyticsUserAgent() . '|' . date('Y-m-d') . '|' . $salt);
}

/** Respect Do-Not-Track / Global Privacy Control and an explicit opt-out cookie. */
function analyticsOptedOut(): bool {
    if (($_SERVER['HTTP_DNT'] ?? '') === '1') return true;
    if (($_SERVER['HTTP_SEC_GPC'] ?? '') === '1') return true;
    if (($_COOKIE['analytics_consent'] ?? '') === '0') return true;
    return false;
}

/** Keep only a safe path (no query string / fragment). */
function analyticsCleanPath(?string $url, int $max = 255): ?string {
    $url = trim((string)$url);
    if ($url === '') return null;
    $p = parse_url($url);
    if ($p === false) return null;
    $path = ($p['path'] ?? '/');
    if (isset($p['host'])) {
        $siteHost = parse_url(defined('SITE_URL') ? SITE_URL : '', PHP_URL_HOST);
        if ($siteHost && strcasecmp($p['host'], $siteHost) !== 0) $path = $p['host'] . $path; // external referrer: host + path
    }
    return mb_substr($path, 0, $max);
}

function analyticsCleanTag(?string $v, int $max = 60): ?string {
    $v = strtolower(trim((string)$v));
    if ($v === '') return null;
    $v = preg_replace('/[^a-z0-9_\-\. ]/', '', $v);
    $v = trim(preg_replace('/\s+/', '_', $v), '_');
    return $v === '' ? null : mb_substr($v, 0, $max);
}

/** Drop anything that could be personal data from free-form metadata. */
function analyticsScrubMeta($meta): ?string {
    if (!is_array($meta) || !$meta) return null;
    $clean = [];
    foreach ($meta as $k => $v) {
        if (!is_string($k) || preg_match('/phone|tel|mobile|email|mail|name|address|password|token|secret|card|iban|ip/i', $k)) continue;
        if (is_array($v) || is_object($v)) continue;
        $v = (string)$v;
        if (preg_match('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', $v)) continue;       // looks like an email
        if (preg_match('/\+?\d[\d\s\-().]{7,}\d/', $v)) continue;                        // looks like a phone number
        $clean[mb_substr($k, 0, 40)] = mb_substr($v, 0, 120);
        if (count($clean) >= 10) break;
    }
    if (!$clean) return null;
    $json = json_encode($clean, JSON_UNESCAPED_UNICODE);
    return strlen($json) > 1000 ? null : $json;
}

function analyticsLogFailure(string $reason, array $in = []): void {
    try {
        $safe = [];
        foreach (['event_type','business_id','source','medium','campaign'] as $k) {
            if (isset($in[$k]) && !is_array($in[$k])) $safe[$k] = mb_substr((string)$in[$k], 0, 60);
        }
        db()->prepare("INSERT INTO analytics_failed_events (reason, payload, client_hash, created_at) VALUES (?,?,?,NOW())")
            ->execute([mb_substr($reason, 0, 40), json_encode($safe), substr(hash('sha256', analyticsClientIp()), 0, 16)]);
    } catch (Throwable $e) { /* never break the caller */ }
}

/**
 * Record one event.
 * $event: event_type, business_id, campaign_id?, source?, medium?, campaign?, referrer?, page?, entity_type?, entity_id?, meta?
 * $opts : 'trusted' => true skips the browser-origin checks (server-side calls)
 *         'legacy_ref' => idempotency key (mirrors a row already stored in a legacy table; implies no_dedup)
 *         'no_dedup' => true skips duplicate suppression
 * Returns ['ok'=>bool, 'status'=>'stored|deduped|skipped|rejected', 'error'=>?string]
 */
function analyticsTrack(array $event, array $opts = []): array {
    $trusted = !empty($opts['trusted']);
    try {
        if (analyticsOptedOut())               return ['ok' => true,  'status' => 'skipped', 'error' => 'opted_out'];

        $types = analyticsEventTypes();
        $type  = (string)($event['event_type'] ?? '');
        if (!isset($types[$type]))             { analyticsLogFailure('invalid_type', $event); return ['ok'=>false,'status'=>'rejected','error'=>'invalid_event_type']; }
        if (!$trusted && !$types[$type]['public']) { analyticsLogFailure('not_public', $event); return ['ok'=>false,'status'=>'rejected','error'=>'event_not_accepted']; }

        $ua = analyticsUserAgent();
        if (analyticsIsBot($ua))               return ['ok' => true,  'status' => 'skipped', 'error' => 'bot'];

        // Business must exist and be approved (trusted server-side identifier)
        $bid = (int)($event['business_id'] ?? 0);
        if ($bid <= 0)                         { analyticsLogFailure('no_business', $event); return ['ok'=>false,'status'=>'rejected','error'=>'business_required']; }
        $bs = db()->prepare("SELECT id FROM listings WHERE id=? AND status='approved' LIMIT 1");
        $bs->execute([$bid]);
        if (!$bs->fetchColumn())               { analyticsLogFailure('unknown_business', $event); return ['ok'=>false,'status'=>'rejected','error'=>'unknown_business']; }

        $session = analyticsSessionHash();

        // Rate limit per session
        $rl = db()->prepare("SELECT COUNT(*) FROM analytics_events WHERE session_hash=? AND created_at >= DATE_SUB(NOW(), INTERVAL 1 MINUTE)");
        $rl->execute([$session]);
        if ((int)$rl->fetchColumn() >= ANALYTICS_RATE_PER_MIN) { analyticsLogFailure('rate_limited', $event); return ['ok'=>false,'status'=>'rejected','error'=>'rate_limited']; }

        // Duplicate suppression
        $entityType = analyticsCleanTag($event['entity_type'] ?? null, 30);
        $entityId   = isset($event['entity_id']) ? (int)$event['entity_id'] : null;
        $dedup      = (int)$types[$type]['dedup'];
        $legacyRef  = !empty($opts['legacy_ref']) ? substr((string)$opts['legacy_ref'], 0, 40) : null;
        if ($dedup > 0 && !$legacyRef && empty($opts['no_dedup'])) {
            $d = db()->prepare("SELECT 1 FROM analytics_events
                                WHERE session_hash=? AND business_id=? AND event_type=? AND (entity_id <=> ?)
                                  AND created_at >= DATE_SUB(NOW(), INTERVAL {$dedup} MINUTE) LIMIT 1");
            $d->execute([$session, $bid, $type, $entityId ?: null]);
            if ($d->fetchColumn())             return ['ok' => true, 'status' => 'deduped'];
        }

        $source   = analyticsCleanTag($event['source'] ?? null);
        $medium   = analyticsCleanTag($event['medium'] ?? null);
        $campaign = analyticsCleanTag($event['campaign'] ?? null, 100);
        $device   = analyticsDevice($ua);
        $referrer = analyticsCleanPath($event['referrer'] ?? ($_SERVER['HTTP_REFERER'] ?? null));
        $landing  = analyticsCleanPath($event['page'] ?? null);

        $ins = db()->prepare("INSERT IGNORE INTO analytics_events
            (business_id, campaign_id, event_type, source, medium, campaign, referrer, landing_page, session_hash, device,
             entity_type, entity_id, metadata, legacy_ref, created_at)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,NOW())");
        $ins->execute([
              $bid,
              !empty($event['campaign_id']) ? (int)$event['campaign_id'] : null,
              $type, $source, $medium, $campaign, $referrer, $landing, $session, $device,
              $entityType, $entityId ?: null, analyticsScrubMeta($event['meta'] ?? null), $legacyRef,
          ]);
        if ($ins->rowCount() === 0) return ['ok' => true, 'status' => 'deduped'];

        // Session bookkeeping (first-touch attribution)
        db()->prepare("INSERT INTO analytics_sessions (session_hash, first_seen, last_seen, device, first_source, first_medium, first_campaign, event_count)
                       VALUES (?, NOW(), NOW(), ?, ?, ?, ?, 1)
                       ON DUPLICATE KEY UPDATE last_seen = NOW(), event_count = event_count + 1")
          ->execute([$session, $device, $source, $medium, $campaign]);

        return ['ok' => true, 'status' => 'stored'];
    } catch (Throwable $e) {
        error_log('[237biz analytics] ' . $e->getMessage());
        return ['ok' => false, 'status' => 'rejected', 'error' => 'server_error'];
    }
}

/** Pull UTM / campaign parameters from the current request (for server-side hooks). */
function analyticsRequestAttribution(): array {
    $src = analyticsCleanTag($_GET['utm_source'] ?? ($_GET['src'] ?? ($_GET['ref'] ?? null)));
    $med = analyticsCleanTag($_GET['utm_medium'] ?? null);
    $cmp = analyticsCleanTag($_GET['utm_campaign'] ?? ($_GET['campaign'] ?? null), 100);
    $cid = analyticsCleanTag($_GET['cid'] ?? null, 20);          // internal campaign code (CMP-XXXXXXXX)
    $isQr = ($src === 'qr') || ($med === 'qr') || (($_GET['qr'] ?? '') === '1');
    return ['source' => $src, 'medium' => $med, 'campaign' => $cmp, 'cid' => $cid, 'campaign_id' => null, 'qr' => $isQr,
            'content' => analyticsCleanTag($_GET['utm_content'] ?? null, 100), 'term' => analyticsCleanTag($_GET['utm_term'] ?? null, 100),
            'has' => (bool)($src || $med || $cmp || $cid || $isQr)];
}

/**
 * Server-side hook for the listing page: records qr_scan / campaign_visit when the URL carries attribution.
 * A campaign is attached only when its internal code (cid) — or, failing that, its UTM campaign + source —
 * matches an existing, live campaign for THIS business; anything else is stored as plain UTM traffic.
 */
function analyticsTrackListingVisit(int $listingId, string $path): void {
    try {
        $a = analyticsRequestAttribution();
        if (!$a['has']) return;
        $campaignId = null;
        $mcFile = __DIR__ . '/marketing-campaigns.php';
        if (is_file($mcFile)) {
            require_once $mcFile;
            if (function_exists('mcResolveVisit')) {
                $c = mcResolveVisit($listingId, $a);
                if ($c) {
                    $campaignId = (int)$c['id'];
                    $a['source'] = $c['utm_source']; $a['medium'] = $a['qr'] ? 'qr' : $c['utm_medium']; $a['campaign'] = $c['utm_campaign'];
                }
            }
        }
        $base = ['business_id' => $listingId, 'source' => $a['source'], 'medium' => $a['medium'],
                 'campaign' => $a['campaign'], 'campaign_id' => $campaignId, 'page' => $path,
                 'entity_type' => 'listing', 'entity_id' => $listingId,
                 'meta' => array_filter(['content' => $a['content'], 'term' => $a['term']])];
        if ($a['qr']) {
            analyticsTrack($base + ['event_type' => 'qr_scan'], ['trusted' => true]);
        } elseif ($a['source'] || $a['campaign'] || $campaignId) {
            analyticsTrack($base + ['event_type' => 'campaign_visit'], ['trusted' => true]);
        }
    } catch (Throwable $e) { /* never break the page */ }
}

/**
 * Mirror a row that a legacy table has just stored (click, enquiry, booking) into analytics_events with the
 * visitor's analytics session, so campaign attribution can see it. The legacy sync later skips it (legacy_ref).
 */
function analyticsMirror(string $legacyRef, int $businessId, string $type, array $extra = []): void {
    try {
        if ($businessId <= 0) return;
        analyticsTrack($extra + ['event_type' => $type, 'business_id' => $businessId, 'source' => 'site', 'medium' => 'organic',
                                 'entity_type' => 'listing', 'entity_id' => $businessId],
                       ['trusted' => true, 'legacy_ref' => $legacyRef]);
    } catch (Throwable $e) { /* never break the request */ }
}

// ─────────────────────────────────────────────────────────────────────────────
// Legacy sync: copy existing tracking into analytics_events (idempotent, watermarked)
// ─────────────────────────────────────────────────────────────────────────────

function analyticsTableExists(string $t): bool {
    try { return (bool)db()->query("SHOW TABLES LIKE " . db()->quote($t))->fetchColumn(); } catch (Throwable $e) { return false; }
}
function analyticsColumnExists(string $t, string $c): bool {
    try { return (bool)db()->query("SHOW COLUMNS FROM `{$t}` LIKE " . db()->quote($c))->fetchColumn(); } catch (Throwable $e) { return false; }
}
function analyticsGetWatermark(string $name): int {
    $s = db()->prepare("SELECT last_id FROM analytics_sync_state WHERE name=?");
    $s->execute([$name]);
    return (int)$s->fetchColumn();
}
function analyticsSetWatermark(string $name, int $id): void {
    db()->prepare("INSERT INTO analytics_sync_state (name,last_id,updated_at) VALUES (?,?,NOW())
                   ON DUPLICATE KEY UPDATE last_id=VALUES(last_id), updated_at=NOW()")->execute([$name, $id]);
}

/** Map a marketplace_impressions row to [event_type, source, medium] or null to skip. */
function analyticsMapImpression(string $entityType, ?string $sub, ?string $ctx): ?array {
    $sub = (string)$sub;
    $isCard = strpos($sub, 'card_') === 0;
    $src = $isCard ? 'digital_card' : 'site';
    $med = $isCard ? 'card' : 'organic';
    if ($isCard) $sub = substr($sub, 5);

    if ($entityType === 'offer') return [$sub === 'offer_click' ? 'offer_click' : 'offer_view', $src, $med];
    if ($entityType !== 'listing') return null;

    switch ($sub) {
        case '':                 return ['listing_view', $src, $med];
        case 'card_view':        return ['listing_view', $src, $med];
        case 'phone_click':      return ['phone_click', $src, $med];
        case 'whatsapp_click':   return ['whatsapp_click', $src, $med];
        case 'website_click':    return ['website_click', $src, $med];
        case 'booking_click':    return ['booking_click', $src, $med];
        case 'directions_click': return ['directions_click', $src, $med];
        case 'product_click':    return ['product_view', $src, $med];
        case 'offer_click':      return ['offer_click', $src, $med];
        default:                 return ['card_interaction', $src, $med]; // contact_download, social, profile, share, event
    }
}

function analyticsInsertBatch(array $rows): int {
    if (!$rows) return 0;
    $n = 0;
    foreach (array_chunk($rows, 200) as $chunk) {
        $ph = implode(',', array_fill(0, count($chunk), '(?,?,?,?,?,?,?,?,?,?,?)'));
        $vals = [];
        foreach ($chunk as $r) {
            array_push($vals, $r['business_id'], $r['event_type'], $r['source'], $r['medium'], $r['referrer'], $r['session_hash'],
                       $r['device'], $r['entity_type'], $r['entity_id'], $r['legacy_ref'], $r['created_at']);
        }
        $st = db()->prepare("INSERT IGNORE INTO analytics_events
            (business_id,event_type,source,medium,referrer,session_hash,device,entity_type,entity_id,legacy_ref,created_at) VALUES $ph");
        $st->execute($vals);
        $n += $st->rowCount();
    }
    return $n;
}

function analyticsSyncLegacy(int $maxRows = 20000): array {
    $out = ['impressions' => 0, 'page_views' => 0, 'enquiries' => 0, 'bookings' => 0, 'remaining' => 0, 'notes' => []];
    $budget = $maxRows;

    // 1) listing_views — server-side page loads (preferred source for listing_view when it has data)
    $usePageViews = false;
    if (analyticsTableExists('listing_views')) {
        $usePageViews = (bool)db()->query("SELECT 1 FROM listing_views LIMIT 1")->fetchColumn();
        if ($usePageViews) {
            $idCol = analyticsColumnExists('listing_views', 'id') ? 'id' : null;
            $wm = analyticsGetWatermark('listing_views');
            if ($idCol) {
                $q = db()->prepare("SELECT id, listing_id, referrer, viewed_at, ip_hash FROM listing_views WHERE id > ? ORDER BY id ASC LIMIT " . (int)$budget);
                $q->execute([$wm]);
                $rows = []; $max = $wm;
                foreach ($q as $r) {
                    $max = max($max, (int)$r['id']);
                    $rows[] = ['business_id' => (int)$r['listing_id'], 'event_type' => 'listing_view', 'source' => 'site', 'medium' => 'organic',
                               'referrer' => analyticsCleanPath($r['referrer'] ?? null), 'session_hash' => $r['ip_hash'] ? hash('sha256', $r['ip_hash']) : null,
                               'device' => 'unknown', 'entity_type' => 'listing', 'entity_id' => (int)$r['listing_id'],
                               'legacy_ref' => 'lv:' . $r['id'], 'created_at' => $r['viewed_at']];
                }
                $out['page_views'] = analyticsInsertBatch($rows);
                if ($max > $wm) analyticsSetWatermark('listing_views', $max);
                $budget -= count($rows);
            }
        }
    }

    // 2) marketplace_impressions — clicks, card events, offers (+ views only if listing_views has no data)
    if ($budget > 0 && analyticsTableExists('marketplace_impressions')) {
        $hasSub = analyticsColumnExists('marketplace_impressions', 'event_subtype');
        $wm = analyticsGetWatermark('marketplace_impressions');
        $sel = "i.id, i.entity_type, i.entity_id, i.page_context, i.visitor_hash, i.created_at" . ($hasSub ? ", i.event_subtype" : ", NULL AS event_subtype");
        $q = db()->prepare("SELECT $sel, o.listing_id AS offer_listing
                            FROM marketplace_impressions i
                            LEFT JOIN offers o ON i.entity_type='offer' AND o.id = i.entity_id
                            WHERE i.id > ? ORDER BY i.id ASC LIMIT " . (int)$budget);
        $q->execute([$wm]);
        $rows = []; $max = $wm; $count = 0;
        foreach ($q as $r) {
            $count++; $max = max($max, (int)$r['id']);
            $map = analyticsMapImpression($r['entity_type'], $r['event_subtype'], $r['page_context']);
            if (!$map) continue;
            if ($map[0] === 'listing_view' && $usePageViews && strpos((string)$r['event_subtype'], 'card_') !== 0) continue; // avoid double-counting views
            $bid = $r['entity_type'] === 'offer' ? (int)$r['offer_listing'] : (int)$r['entity_id'];
            if ($bid <= 0) continue;
            $rows[] = ['business_id' => $bid, 'event_type' => $map[0], 'source' => $map[1], 'medium' => $map[2], 'referrer' => null,
                       'session_hash' => $r['visitor_hash'], 'device' => 'unknown', 'entity_type' => $r['entity_type'],
                       'entity_id' => (int)$r['entity_id'], 'legacy_ref' => 'mi:' . $r['id'], 'created_at' => $r['created_at']];
        }
        $out['impressions'] = analyticsInsertBatch($rows);
        if ($max > $wm) analyticsSetWatermark('marketplace_impressions', $max);
        $budget -= $count;
    }

    // 3) enquiries and bookings → conversions
    foreach ([['listing_enquiries', 'enquiry_submit', 'enq', 'enquiries'], ['listing_bookings', 'booking_request', 'bk', 'bookings']] as [$tbl, $evt, $pfx, $key]) {
        if ($budget <= 0 || !analyticsTableExists($tbl)) continue;
        $wm = analyticsGetWatermark($tbl);
        $q = db()->prepare("SELECT id, listing_id, created_at FROM `{$tbl}` WHERE id > ? ORDER BY id ASC LIMIT " . (int)$budget);
        $q->execute([$wm]);
        $rows = []; $max = $wm;
        foreach ($q as $r) {
            $max = max($max, (int)$r['id']);
            $rows[] = ['business_id' => (int)$r['listing_id'], 'event_type' => $evt, 'source' => 'site', 'medium' => 'organic', 'referrer' => null,
                       'session_hash' => null, 'device' => 'unknown', 'entity_type' => 'listing', 'entity_id' => (int)$r['listing_id'],
                       'legacy_ref' => $pfx . ':' . $r['id'], 'created_at' => $r['created_at']];
        }
        $out[$key] = analyticsInsertBatch($rows);
        if ($max > $wm) analyticsSetWatermark($tbl, $max);
        $budget -= count($rows);
    }

    // Backlog estimate
    foreach (['marketplace_impressions' => 'marketplace_impressions', 'listing_views' => 'listing_views', 'listing_enquiries' => 'listing_enquiries', 'listing_bookings' => 'listing_bookings'] as $tbl => $_) {
        if (!analyticsTableExists($tbl) || !analyticsColumnExists($tbl, 'id')) continue;
        $s = db()->prepare("SELECT COUNT(*) FROM `{$tbl}` WHERE id > ?");
        $s->execute([analyticsGetWatermark($tbl)]);
        $out['remaining'] += (int)$s->fetchColumn();
    }
    if ($usePageViews) $out['notes'][] = 'listing_view taken from listing_views (server-side page loads); impression-table views skipped to avoid double counting.';
    return $out;
}

// ─────────────────────────────────────────────────────────────────────────────
// Aggregation + retention
// ─────────────────────────────────────────────────────────────────────────────

/** Rebuild daily summaries for the last $days days (idempotent). Pass a large number for a full rebuild. */
function analyticsAggregate(int $days = 3): array {
    $days = max(1, min($days, 3650));
    $pdo = db();
    $from = date('Y-m-d', strtotime("-{$days} days"));
    $pdo->beginTransaction();
    try {
        $pdo->prepare("DELETE FROM analytics_daily_summaries WHERE summary_date >= ?")->execute([$from]);
        $st = $pdo->prepare("INSERT INTO analytics_daily_summaries
              (summary_date, business_id, event_type, source, medium, campaign, event_count, unique_sessions)
            SELECT DATE(created_at), COALESCE(business_id,0), event_type, COALESCE(source,''), COALESCE(medium,''), COALESCE(campaign,''),
                   COUNT(*), COUNT(DISTINCT session_hash)
            FROM analytics_events
            WHERE created_at >= ?
            GROUP BY DATE(created_at), COALESCE(business_id,0), event_type, COALESCE(source,''), COALESCE(medium,''), COALESCE(campaign,'')");
        $st->execute([$from . ' 00:00:00']);
        $rows = $st->rowCount();
        $pdo->commit();
        return ['from' => $from, 'summary_rows' => $rows];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

/** Retention: raw events 14 months (summaries are kept), failures 30 days, idle sessions 90 days. */
function analyticsPurge(): array {
    $months = (int)ANALYTICS_RETENTION_MONTHS;
    $a = db()->exec("DELETE FROM analytics_events WHERE created_at < DATE_SUB(NOW(), INTERVAL {$months} MONTH)");
    $b = db()->exec("DELETE FROM analytics_failed_events WHERE created_at < DATE_SUB(NOW(), INTERVAL 30 DAY)");
    $c = db()->exec("DELETE FROM analytics_sessions WHERE last_seen < DATE_SUB(NOW(), INTERVAL 90 DAY)");
    return ['events' => (int)$a, 'failed' => (int)$b, 'sessions' => (int)$c];
}

/** True when the current user may read analytics for this business (admin, or the listing's owner). */
function analyticsCanViewBusiness(int $businessId): bool {
    if (!function_exists('isLoggedIn') || !isLoggedIn()) return false;
    $u = currentUser();
    if (!$u) return false;
    if (in_array($u['role'] ?? '', ['admin', 'operations_admin'], true)) return true;
    $s = db()->prepare("SELECT 1 FROM listings WHERE id=? AND user_id=? LIMIT 1");
    $s->execute([$businessId, $u['id']]);
    return (bool)$s->fetchColumn();
}
