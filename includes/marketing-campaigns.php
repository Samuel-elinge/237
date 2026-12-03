<?php
/**
 * includes/marketing-campaigns.php — Marketing Performance Module, Phase 2
 * Campaign management, tracking links, QR codes and attribution.
 *
 * Attribution model (cookie-free, privacy-first)
 * ─────────────────────────────────────────────
 * A "touch" is a campaign_visit or qr_scan event carrying a campaign_id. Later actions (WhatsApp / website /
 * phone clicks, enquiries, booking requests …) are linked to touches through the same analytics session
 * (daily-rotating hash of IP + user-agent, never a raw identifier) at the same business.
 *   first-touch : the earliest campaign touch in that session before the action
 *   last-touch  : the most recent campaign touch before the action
 *   assisted    : the campaign was touched earlier in the session but was not the last touch
 * Sessions cannot be followed across days or devices; nothing is guessed. Journeys that span days or devices
 * are simply not linked, so figures are conservative.
 */
require_once __DIR__ . '/analytics.php';

const MC_OUTCOME_CLICKS = ['whatsapp_click', 'phone_click', 'email_click', 'website_click', 'directions_click', 'booking_click', 'offer_click'];
const MC_OUTCOME_CONVERSIONS = ['enquiry_submit', 'booking_request'];

function mcTypes(): array {
    return [
        'social_media'      => 'Social media promotion',
        'business_spotlight'=> 'Business spotlight',
        'product_promotion' => 'Product promotion',
        'website_traffic'   => 'Website traffic campaign',
        'promotional_offer' => 'Promotional offer',
        'event_promotion'   => 'Event promotion',
        'paid_advertising'  => 'Paid advertising',
        'brand_awareness'   => 'General brand awareness',
    ];
}

/** channel => [label, default utm_medium] */
function mcChannels(): array {
    return [
        'facebook'   => ['Facebook', 'social'],
        'instagram'  => ['Instagram', 'social'],
        'tiktok'     => ['TikTok', 'social'],
        'x'          => ['X (Twitter)', 'social'],
        'linkedin'   => ['LinkedIn', 'social'],
        'youtube'    => ['YouTube', 'social'],
        'whatsapp'   => ['WhatsApp', 'messaging'],
        'email'      => ['Email', 'email'],
        'google_ads' => ['Google Ads', 'cpc'],
        'meta_ads'   => ['Meta Ads', 'paid_social'],
        'print_qr'   => ['Print / QR code', 'qr'],
        'partner'    => ['Partner referral', 'referral'],
        'other'      => ['Other', 'other'],
    ];
}

function mcStatuses(): array {
    return ['draft' => 'Draft', 'scheduled' => 'Scheduled', 'active' => 'Active', 'paused' => 'Paused', 'completed' => 'Completed', 'cancelled' => 'Cancelled'];
}

function mcTransitions(): array {
    return [
        'draft'     => ['scheduled', 'active', 'cancelled'],
        'scheduled' => ['draft', 'active', 'paused', 'cancelled'],
        'active'    => ['paused', 'completed', 'cancelled'],
        'paused'    => ['active', 'completed', 'cancelled'],
        'completed' => [],
        'cancelled' => ['draft'],
    ];
}

function mcReady(): bool {
    static $ok = null;
    if ($ok === null) $ok = analyticsTableExists('marketing_campaigns');
    return $ok;
}

function mcSlug(?string $v, int $max = 60): string {
    $v = strtolower(trim((string)$v));
    $v = preg_replace('/[^a-z0-9]+/', '_', $v);
    return substr(trim($v, '_'), 0, $max);
}

function mcGenerateCode(): string {
    $alpha = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    for ($try = 0; $try < 20; $try++) {
        $c = 'CMP-';
        for ($i = 0; $i < 8; $i++) $c .= $alpha[random_int(0, strlen($alpha) - 1)];
        $s = db()->prepare("SELECT 1 FROM marketing_campaigns WHERE campaign_code=?");
        $s->execute([$c]);
        if (!$s->fetchColumn()) return $c;
    }
    throw new RuntimeException('Could not generate a unique campaign code');
}

// ── Reads ────────────────────────────────────────────────────────────────────

function mcSelectSql(): string {
    return "SELECT c.*, l.title AS business_name, l.slug AS business_slug, l.user_id AS business_owner_id,
                   p.name AS partner_name, cb.name AS created_by_name
            FROM marketing_campaigns c
            LEFT JOIN listings l ON l.id = c.business_id
            LEFT JOIN users p ON p.id = c.assigned_partner_id
            LEFT JOIN users cb ON cb.id = c.created_by";
}

function mcGet(int $id): ?array {
    $s = db()->prepare(mcSelectSql() . " WHERE c.id=? LIMIT 1");
    $s->execute([$id]);
    return $s->fetch(PDO::FETCH_ASSOC) ?: null;
}

function mcIsAdmin(?array $u): bool { return $u && in_array($u['role'] ?? '', ['admin', 'operations_admin'], true); }

/** Admin / ops admin manage everything. Partners see campaigns assigned to them. Owners see their own business's non-draft campaigns. */
function mcCanView(array $c, ?array $u): bool {
    if (!$u) return false;
    if (mcIsAdmin($u)) return true;
    $uid = (int)$u['id'];
    if (($u['role'] ?? '') === 'growth_partner' && (int)$c['assigned_partner_id'] === $uid) return true;
    if ((int)($c['business_owner_id'] ?? 0) === $uid && $c['status'] !== 'draft') return true;
    return false;
}

function mcCanManage(?array $u): bool { return mcIsAdmin($u); }

/** Campaigns the user may see, newest first. */
function mcList(?array $u, array $f = []): array {
    if (!$u || !mcReady()) return [];
    $where = []; $p = [];
    if (!mcIsAdmin($u)) {
        $parts = ["(l.user_id = ? AND c.status <> 'draft')"]; $p[] = (int)$u['id'];
        if (($u['role'] ?? '') === 'growth_partner') { $parts[] = "c.assigned_partner_id = ?"; $p[] = (int)$u['id']; }
        $where[] = '(' . implode(' OR ', $parts) . ')';
    }
    if (!empty($f['status']) && isset(mcStatuses()[$f['status']])) { $where[] = "c.status=?"; $p[] = $f['status']; }
    if (!empty($f['business_id'])) { $where[] = "c.business_id=?"; $p[] = (int)$f['business_id']; }
    if (!empty($f['q'])) { $where[] = "(c.name LIKE ? OR c.campaign_code LIKE ? OR l.title LIKE ?)"; $q = '%' . $f['q'] . '%'; array_push($p, $q, $q, $q); }
    $sql = mcSelectSql() . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY c.created_at DESC, c.id DESC LIMIT 500';
    $s = db()->prepare($sql);
    $s->execute($p);
    return $s->fetchAll(PDO::FETCH_ASSOC);
}

/** Resolve the campaign a visit belongs to. Only campaigns of THIS business that are not draft/cancelled qualify. */
function mcResolveVisit(int $businessId, array $a): ?array {
    if (!mcReady()) return null;
    $live = "status IN ('scheduled','active','paused','completed')";
    if (!empty($a['cid'])) {
        $s = db()->prepare("SELECT id, utm_source, utm_medium, utm_campaign FROM marketing_campaigns WHERE campaign_code=? AND business_id=? AND $live LIMIT 1");
        $s->execute([strtoupper($a['cid']), $businessId]);
        $r = $s->fetch(PDO::FETCH_ASSOC);
        if ($r) return $r;
        return null; // a cid that does not belong to this business is never attributed
    }
    if (!empty($a['campaign']) && !empty($a['source'])) {
        $s = db()->prepare("SELECT id, utm_source, utm_medium, utm_campaign FROM marketing_campaigns
                            WHERE business_id=? AND utm_campaign=? AND utm_source=? AND $live ORDER BY id DESC LIMIT 1");
        $s->execute([$businessId, $a['campaign'], $a['source']]);
        $r = $s->fetch(PDO::FETCH_ASSOC);
        if ($r) return $r;
    }
    return null;
}

// ── Links & QR ───────────────────────────────────────────────────────────────

function mcLandingUrl(array $c): string {
    return rtrim(SITE_URL, '/') . '/listing/' . rawurlencode((string)$c['business_slug']);
}

/** Full tracking URL with UTM parameters and the internal campaign identifier. */
function mcTrackingUrl(array $c, bool $qr = false): string {
    $q = [
        'utm_source'   => $c['utm_source'],
        'utm_medium'   => $qr ? 'qr' : $c['utm_medium'],
        'utm_campaign' => $c['utm_campaign'],
    ];
    if (!empty($c['utm_content'])) $q['utm_content'] = $c['utm_content'];
    if (!empty($c['utm_term']))    $q['utm_term']    = $c['utm_term'];
    $q['cid'] = $c['campaign_code'];
    if ($qr) $q['qr'] = '1';
    return mcLandingUrl($c) . '?' . http_build_query($q, '', '&', PHP_QUERY_RFC3986);
}

function mcQrImageUrl(string $url, int $size = 300): string {
    return 'https://api.qrserver.com/v1/create-qr-code/?size=' . $size . 'x' . $size . '&margin=10&color=08472F&bgcolor=ffffff&data=' . rawurlencode($url);
}

// ── Writes ───────────────────────────────────────────────────────────────────

function mcLog(int $campaignId, ?int $userId, string $action, string $detail = ''): void {
    try {
        if (!analyticsTableExists('marketing_campaign_log')) return;
        db()->prepare("INSERT INTO marketing_campaign_log (campaign_id,user_id,action,detail) VALUES (?,?,?,?)")
            ->execute([$campaignId, $userId, $action, substr($detail, 0, 255)]);
    } catch (Throwable $e) {}
}

function mcDate(?string $v): ?string {
    $v = trim((string)$v);
    if ($v === '') return null;
    $d = DateTime::createFromFormat('Y-m-d', $v);
    return ($d && $d->format('Y-m-d') === $v) ? $v : false;
}

function mcMoney($v) {
    $v = trim((string)$v);
    if ($v === '') return null;
    if (!is_numeric($v) || (float)$v < 0 || (float)$v > 9999999999) return false;
    return round((float)$v, 2);
}

/**
 * Create or update. Returns ['ok'=>bool, 'errors'=>[], 'id'=>int].
 * Status is NOT changed here for existing campaigns (use mcSetStatus).
 */
function mcSave(array $in, ?int $id, array $user): array {
    $err = [];
    $name = trim((string)($in['name'] ?? ''));
    if ($name === '' || mb_strlen($name) > 150) $err[] = 'Give the campaign a name (max 150 characters).';

    $bid = (int)($in['business_id'] ?? 0);
    $biz = null;
    if ($bid > 0) { $s = db()->prepare("SELECT id, title, slug FROM listings WHERE id=?"); $s->execute([$bid]); $biz = $s->fetch(PDO::FETCH_ASSOC); }
    if (!$biz) $err[] = 'Choose the business this campaign is for.';

    $type = (string)($in['campaign_type'] ?? '');
    if (!isset(mcTypes()[$type])) $err[] = 'Choose a campaign type.';
    $channel = (string)($in['channel'] ?? '');
    if (!isset(mcChannels()[$channel])) $err[] = 'Choose a marketing channel.';

    $start = mcDate($in['start_date'] ?? ''); $end = mcDate($in['end_date'] ?? '');
    if ($start === false || $end === false) $err[] = 'Dates must be valid (YYYY-MM-DD).';
    elseif ($start && $end && $end < $start) $err[] = 'The end date cannot be before the start date.';

    $budget = mcMoney($in['budget'] ?? ''); $spend = mcMoney($in['spend'] ?? '');
    if ($budget === false) $err[] = 'Budget must be a positive number.';
    if ($spend === false)  $err[] = 'Expenditure must be a positive number.';
    $currency = strtoupper(preg_replace('/[^A-Za-z]/', '', (string)($in['currency'] ?? 'XAF'))) ?: 'XAF';

    $partnerId = (int)($in['assigned_partner_id'] ?? 0) ?: null;
    if ($partnerId) {
        $s = db()->prepare("SELECT 1 FROM users WHERE id=? AND role='growth_partner'"); $s->execute([$partnerId]);
        if (!$s->fetchColumn()) $err[] = 'The assigned partner must be an approved marketing / growth partner.';
    }

    $source = mcSlug($in['utm_source'] ?? '') ;
    $medium = mcSlug($in['utm_medium'] ?? '');
    $ucamp  = mcSlug($in['utm_campaign'] ?? '', 100);
    if ($channel && isset(mcChannels()[$channel])) {
        if ($source === '') $source = $channel;
        if ($medium === '') $medium = mcChannels()[$channel][1];
    }
    if ($ucamp === '') $ucamp = mcSlug($name, 100);
    if ($source === '' || $medium === '' || $ucamp === '') $err[] = 'UTM source, medium and campaign name are required.';
    $content = mcSlug($in['utm_content'] ?? '', 100) ?: null;
    $term    = mcSlug($in['utm_term'] ?? '', 100) ?: null;

    $status = (string)($in['status'] ?? 'draft');
    if (!$id && !in_array($status, ['draft', 'scheduled', 'active'], true)) $status = 'draft';

    if ($err) return ['ok' => false, 'errors' => $err, 'id' => (int)$id];

    $vals = [$name, trim((string)($in['description'] ?? '')) ?: null, $bid, $type, $channel, $start ?: null, $end ?: null,
             $budget, $spend, $currency, trim((string)($in['objective'] ?? '')) ?: null, trim((string)($in['target_audience'] ?? '')) ?: null,
             $partnerId, $source, $medium, $ucamp, $content, $term];
    if ($id) {
        $old = mcGet($id);
        if (!$old) return ['ok' => false, 'errors' => ['Campaign not found.'], 'id' => $id];
        db()->prepare("UPDATE marketing_campaigns SET name=?,description=?,business_id=?,campaign_type=?,channel=?,start_date=?,end_date=?,
                       budget=?,spend=?,currency=?,objective=?,target_audience=?,assigned_partner_id=?,utm_source=?,utm_medium=?,utm_campaign=?,utm_content=?,utm_term=?
                       WHERE id=?")->execute(array_merge($vals, [$id]));
        $note = [];
        if ((string)$old['spend'] !== (string)$spend) $note[] = 'spend ' . ($old['spend'] ?? '-') . ' → ' . ($spend ?? '-');
        if ($old['utm_source'] !== $source || $old['utm_medium'] !== $medium || $old['utm_campaign'] !== $ucamp) $note[] = 'UTM changed';
        mcLog($id, (int)$user['id'], 'updated', implode('; ', $note));
        return ['ok' => true, 'errors' => [], 'id' => $id];
    }
    $code = mcGenerateCode();
    db()->prepare("INSERT INTO marketing_campaigns
        (campaign_code,name,description,business_id,campaign_type,channel,start_date,end_date,budget,spend,currency,objective,target_audience,
         assigned_partner_id,utm_source,utm_medium,utm_campaign,utm_content,utm_term,status,created_by)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)")
        ->execute(array_merge([$code], $vals, [$status, (int)$user['id']]));
    $newId = (int)db()->lastInsertId();
    mcLog($newId, (int)$user['id'], 'created', $code);
    return ['ok' => true, 'errors' => [], 'id' => $newId];
}

function mcSetStatus(int $id, string $to, array $user): array {
    $c = mcGet($id);
    if (!$c) return ['ok' => false, 'error' => 'Campaign not found.'];
    if (!isset(mcStatuses()[$to])) return ['ok' => false, 'error' => 'Unknown status.'];
    if (!in_array($to, mcTransitions()[$c['status']] ?? [], true)) {
        return ['ok' => false, 'error' => "A {$c['status']} campaign cannot move to {$to}."];
    }
    db()->prepare("UPDATE marketing_campaigns SET status=? WHERE id=?")->execute([$to, $id]);
    mcLog($id, (int)$user['id'], 'status', $c['status'] . ' → ' . $to);
    return ['ok' => true];
}

/** Date-driven transitions (run by cron and on admin page load): scheduled → active on start date, active/paused/scheduled → completed after end date. */
function mcAutoStatus(): array {
    if (!mcReady()) return ['activated' => 0, 'completed' => 0];
    $pdo = db();
    $done = (int)$pdo->exec("UPDATE marketing_campaigns SET status='completed'
                             WHERE status IN ('scheduled','active','paused') AND end_date IS NOT NULL AND end_date < CURDATE()");
    $act = (int)$pdo->exec("UPDATE marketing_campaigns SET status='active'
                            WHERE status='scheduled' AND start_date IS NOT NULL AND start_date <= CURDATE()
                              AND (end_date IS NULL OR end_date >= CURDATE())");
    return ['activated' => $act, 'completed' => $done];
}

// ── Attribution & statistics ─────────────────────────────────────────────────

function mcRate(int $num, int $den): ?float { return $den > 0 ? round($num / $den * 100, 1) : null; }
function mcDiv(?float $num, int $den): ?float { return ($num !== null && $num > 0 && $den > 0) ? round($num / $den, 2) : null; }

/**
 * Full performance picture for one campaign.
 * $from/$to (Y-m-d) optionally narrow the window; default is everything recorded for the campaign.
 */
function mcStats(array $c, ?string $from = null, ?string $to = null): array {
    $pdo = db();
    $cid = (int)$c['id']; $bid = (int)$c['business_id'];
    $dateSql = ''; $dp = [];
    if ($from) { $dateSql .= " AND created_at >= ?"; $dp[] = $from . ' 00:00:00'; }
    if ($to)   { $dateSql .= " AND created_at <= ?"; $dp[] = $to . ' 23:59:59'; }

    // Visits (touches)
    $q = $pdo->prepare("SELECT event_type, COUNT(*) n, COUNT(DISTINCT session_hash) u FROM analytics_events
                        WHERE campaign_id=? AND event_type IN ('campaign_visit','qr_scan') $dateSql GROUP BY event_type");
    $q->execute(array_merge([$cid], $dp));
    $linkVisits = 0; $qrScans = 0; $qrVisitors = 0;
    foreach ($q as $r) {
        if ($r['event_type'] === 'campaign_visit') { $linkVisits = (int)$r['n']; }
        else { $qrScans = (int)$r['n']; $qrVisitors = (int)$r['u']; }
    }
    $q = $pdo->prepare("SELECT COUNT(DISTINCT session_hash) FROM analytics_events
                        WHERE campaign_id=? AND event_type IN ('campaign_visit','qr_scan') $dateSql");
    $q->execute(array_merge([$cid], $dp));
    $visitors = (int)$q->fetchColumn();
    $totalVisits = $linkVisits + $qrScans;

    // Daily series, devices, referrers
    $series = [];
    $q = $pdo->prepare("SELECT DATE(created_at) d, event_type, COUNT(*) n FROM analytics_events
                        WHERE campaign_id=? AND event_type IN ('campaign_visit','qr_scan') $dateSql GROUP BY DATE(created_at), event_type ORDER BY d");
    $q->execute(array_merge([$cid], $dp));
    foreach ($q as $r) { $series[$r['d']][$r['event_type']] = (int)$r['n']; }
    $q = $pdo->prepare("SELECT COALESCE(device,'unknown') k, COUNT(*) n FROM analytics_events
                        WHERE campaign_id=? AND event_type IN ('campaign_visit','qr_scan') $dateSql GROUP BY k ORDER BY n DESC");
    $q->execute(array_merge([$cid], $dp));
    $devices = $q->fetchAll(PDO::FETCH_KEY_PAIR);
    $q = $pdo->prepare("SELECT COALESCE(NULLIF(referrer,''),'(direct / none)') k, COUNT(*) n FROM analytics_events
                        WHERE campaign_id=? AND event_type IN ('campaign_visit','qr_scan') $dateSql GROUP BY k ORDER BY n DESC LIMIT 8");
    $q->execute(array_merge([$cid], $dp));
    $referrers = $q->fetchAll(PDO::FETCH_KEY_PAIR);

    // Attribution of follow-up actions
    $outTypes = array_merge(MC_OUTCOME_CLICKS, MC_OUTCOME_CONVERSIONS);
    $zero = ['first' => 0, 'last' => 0, 'assisted' => 0];
    $by = array_fill_keys($outTypes, $zero);
    $engagedSessions = []; $enquirySessions = []; $bookingSessions = []; $clickSessions = [];
    $otherCampaignAssists = 0;

    $q = $pdo->prepare("SELECT DISTINCT session_hash FROM analytics_events
                        WHERE campaign_id=? AND event_type IN ('campaign_visit','qr_scan') AND session_hash IS NOT NULL $dateSql LIMIT 20000");
    $q->execute(array_merge([$cid], $dp));
    $sessions = $q->fetchAll(PDO::FETCH_COLUMN);
    $outPh = implode(',', array_fill(0, count($outTypes), '?'));
    foreach (array_chunk($sessions, 400) as $chunk) {
        $ph = implode(',', array_fill(0, count($chunk), '?'));
        $tq = $pdo->prepare("SELECT session_hash, campaign_id, created_at, id FROM analytics_events
                             WHERE business_id=? AND session_hash IN ($ph) AND campaign_id IS NOT NULL AND event_type IN ('campaign_visit','qr_scan')
                             ORDER BY created_at, id");
        $tq->execute(array_merge([$bid], $chunk));
        $touches = [];
        foreach ($tq as $r) $touches[$r['session_hash']][] = $r;

        $oq = $pdo->prepare("SELECT session_hash, event_type, created_at, id FROM analytics_events
                             WHERE business_id=? AND session_hash IN ($ph) AND event_type IN ($outPh) $dateSql ORDER BY created_at, id");
        $oq->execute(array_merge([$bid], $chunk, $outTypes, $dp));
        foreach ($oq as $o) {
            $before = [];
            foreach ($touches[$o['session_hash']] ?? [] as $t) {
                if ($t['created_at'] <= $o['created_at']) $before[] = $t;
            }
            if (!$before) continue;                        // action happened before any campaign touch → not attributable
            $firstC = (int)$before[0]['campaign_id'];
            $lastC  = (int)$before[count($before) - 1]['campaign_id'];
            $ids = array_map(fn($t) => (int)$t['campaign_id'], $before);
            $type = $o['event_type'];
            if ($firstC === $cid) $by[$type]['first']++;
            if ($lastC === $cid) {
                $by[$type]['last']++;
                if (in_array($type, MC_OUTCOME_CLICKS, true)) $clickSessions[$o['session_hash']] = 1;
                if ($type === 'enquiry_submit') $enquirySessions[$o['session_hash']] = 1;
                if ($type === 'booking_request') $bookingSessions[$o['session_hash']] = 1;
            }
            if (in_array($cid, $ids, true) && $lastC !== $cid) $by[$type]['assisted']++;
        }
    }

    $sum = function (array $types, string $model) use ($by) { $n = 0; foreach ($types as $t) $n += $by[$t][$model]; return $n; };
    $clicksLast = $sum(MC_OUTCOME_CLICKS, 'last');
    $enq = $by['enquiry_submit']['last']; $bk = $by['booking_request']['last'];

    // Offer redemptions are recorded by staff at the till, so they carry no visitor session: report them
    // separately as business-wide redemptions within the campaign window (not session-attributed).
    $redemptions = null;
    if (analyticsTableExists('offer_redemptions') && analyticsTableExists('offers')) {
        $rs = !empty($c['start_date']) ? $c['start_date'] . ' 00:00:00' : null;
        $re = !empty($c['end_date']) ? $c['end_date'] . ' 23:59:59' : null;
        if ($rs) {
            $sql = "SELECT COUNT(*) FROM offer_redemptions r JOIN offers o ON o.id=r.offer_id
                    WHERE o.listing_id=? AND r.status='confirmed' AND r.redeemed_at >= ?" . ($re ? " AND r.redeemed_at <= ?" : '');
            $rq = $pdo->prepare($sql);
            $rq->execute($re ? [$bid, $rs, $re] : [$bid, $rs]);
            $redemptions = (int)$rq->fetchColumn();
        }
    }

    $spend = $c['spend'] !== null ? (float)$c['spend'] : null;
    return [
        'visits' => [
            'total' => $totalVisits, 'link_visits' => $linkVisits, 'qr_scans' => $qrScans, 'qr_unique_visitors' => $qrVisitors,
            'unique_visitors' => $visitors,
            'landing_page_views' => $totalVisits,
            'listing_views' => $totalVisits,   // every campaign link currently lands on the business listing page
        ],
        'attribution' => $by,
        'headline' => [
            'whatsapp_clicks' => $by['whatsapp_click']['last'],
            'website_clicks'  => $by['website_click']['last'],
            'phone_clicks'    => $by['phone_click']['last'],
            'total_clicks'    => $clicksLast,
            'enquiries'       => $enq,
            'booking_requests'=> $bk,
        ],
        'rates' => [
            'click_through_rate_pct'  => mcRate(count($clickSessions), $visitors),      // visitors who clicked a contact/booking action
            'enquiry_rate_pct'        => mcRate(count($enquirySessions), $visitors),
            'booking_rate_pct'        => mcRate(count($bookingSessions), $visitors),
        ],
        'cost' => [
            'currency' => $c['currency'], 'budget' => $c['budget'] !== null ? (float)$c['budget'] : null, 'spend' => $spend,
            'cost_per_visit'   => mcDiv($spend, $visitors),
            'cost_per_click'   => mcDiv($spend, $clicksLast),
            'cost_per_enquiry' => mcDiv($spend, $enq),
            'cost_per_booking' => mcDiv($spend, $bk),
            'budget_used_pct'  => ($spend !== null && !empty($c['budget']) && (float)$c['budget'] > 0) ? round($spend / (float)$c['budget'] * 100, 1) : null,
        ],
        'offer_redemptions_in_window' => $redemptions,
        'series' => $series, 'devices' => $devices, 'referrers' => $referrers,
        'notes' => [
            'Attribution links actions to a campaign only when they happen in the same anonymous session (same device and network, same day).',
            'Journeys across days or devices are not linked, and no identifiers are inferred.',
            'Rates are shown only when there are visitors to divide by.',
        ],
    ];
}
