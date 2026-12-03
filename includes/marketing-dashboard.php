<?php
/**
 * includes/marketing-dashboard.php — Marketing Performance Module, Phase 3 (data layer + chart helpers)
 *
 * Every figure comes from analytics_events (the validated event store). Nothing is estimated:
 *  - a metric whose tracking does not exist yet is reported as "not tracked", never as 0
 *  - ratios are returned as null when the denominator is 0
 */
require_once __DIR__ . '/analytics.php';
require_once __DIR__ . '/marketing-campaigns.php';

/** Metric catalogue: key => [label, definition, event types summed] */
function mpMetricDefs(): array {
    return [
        'listing_views'   => ['Listing views',      'Times your listing page was opened (server-side page loads, bots excluded; same count as your Analytics page). Digital card views are listed under Customer Engagement.', ['listing_view']],
        'impressions'     => ['Listing impressions','Times your listing appeared in search or browse results.', ['listing_impression']],
        'whatsapp_clicks' => ['WhatsApp clicks',    'Taps on your WhatsApp button (same visitor within 10 minutes counts once).', ['whatsapp_click']],
        'phone_clicks'    => ['Telephone clicks',   'Taps on your phone number (same visitor within 10 minutes counts once).', ['phone_click']],
        'website_clicks'  => ['Website clicks',     'Taps on the link to your own website (same visitor within 10 minutes counts once).', ['website_click']],
        'booking_requests'=> ['Booking requests',   'Booking forms submitted on your listing.', ['booking_request']],
        'enquiries'       => ['Enquiries',          'Enquiry forms submitted on your listing.', ['enquiry_submit']],
        'campaign_visits' => ['Campaign visits',    'Visits that arrived through a tracked campaign link or QR code (QR scans included).', ['campaign_visit', 'qr_scan']],
    ];
}

function mpEngagementDefs(): array {
    return [
        'whatsapp_click' => 'WhatsApp clicks', 'phone_click' => 'Telephone clicks', 'website_click' => 'Website clicks',
        'email_click' => 'Email clicks', 'directions_click' => 'Directions clicks', 'booking_click' => 'Booking button clicks',
        'offer_view' => 'Offers viewed', 'offer_click' => 'Offer clicks', 'product_view' => 'Products viewed', 'card_view' => 'Digital card views', 'card_interaction' => 'Digital card interactions',
    ];
}

function mpPresets(): array {
    return ['today' => 'Today', 'yesterday' => 'Yesterday', '7d' => 'Last 7 days', '30d' => 'Last 30 days', '90d' => 'Last 90 days',
            'this_month' => 'This month', 'prev_month' => 'Previous month', 'custom' => 'Custom range'];
}

function mpValidDate(?string $d): ?string {
    if (!$d || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) return null;
    $x = DateTime::createFromFormat('Y-m-d', $d);
    return ($x && $x->format('Y-m-d') === $d) ? $d : null;
}

/** @return array{preset:string,from:string,to:string,days:int,prev_from:string,prev_to:string,label:string,prev_label:string} */
function mpResolveRange(array $get): array {
    $today = date('Y-m-d');
    $preset = $get['range'] ?? '30d';
    if (!isset(mpPresets()[$preset])) $preset = '30d';
    switch ($preset) {
        case 'today':      $from = $to = $today; break;
        case 'yesterday':  $from = $to = date('Y-m-d', strtotime('-1 day')); break;
        case '7d':         $from = date('Y-m-d', strtotime('-6 days'));  $to = $today; break;
        case '90d':        $from = date('Y-m-d', strtotime('-89 days')); $to = $today; break;
        case 'this_month': $from = date('Y-m-01'); $to = $today; break;
        case 'prev_month': $from = date('Y-m-01', strtotime('first day of last month')); $to = date('Y-m-t', strtotime($from)); break;
        case 'custom':
            $from = mpValidDate($get['from'] ?? null); $to = mpValidDate($get['to'] ?? null);
            if (!$from || !$to) { $preset = '30d'; $from = date('Y-m-d', strtotime('-29 days')); $to = $today; break; }
            if ($from > $to) [$from, $to] = [$to, $from];
            if ($to > $today) $to = $today;
            if ($from > $to) $from = $to;
            if ((strtotime($to) - strtotime($from)) / 86400 > 365) $from = date('Y-m-d', strtotime($to . ' -365 days'));
            break;
        default:           $from = date('Y-m-d', strtotime('-29 days')); $to = $today;
    }
    $days = (int)round((strtotime($to) - strtotime($from)) / 86400) + 1;
    $pTo = date('Y-m-d', strtotime($from . ' -1 day'));
    $pFrom = date('Y-m-d', strtotime($pTo . ' -' . ($days - 1) . ' days'));
    $fmt = fn($a, $b) => $a === $b ? date('j M Y', strtotime($a)) : date('j M', strtotime($a)) . ' – ' . date('j M Y', strtotime($b));
    return ['preset' => $preset, 'from' => $from, 'to' => $to, 'days' => $days, 'prev_from' => $pFrom, 'prev_to' => $pTo,
            'label' => $fmt($from, $to), 'prev_label' => $fmt($pFrom, $pTo)];
}

/** Count of every event type for a business in [from,to]. */
function mpCounts(int $bid, string $from, string $to): array {
    $q = db()->prepare("SELECT IF(event_type='listing_view' AND source='digital_card','card_view',event_type) AS et, COUNT(*) n FROM analytics_events WHERE business_id=? AND created_at >= ? AND created_at <= ? GROUP BY et");
    $q->execute([$bid, $from . ' 00:00:00', $to . ' 23:59:59']);
    $out = [];
    foreach ($q as $r) $out[$r['et']] = (int)$r['n'];
    return $out;
}

function mpSum(array $counts, array $types): int { $n = 0; foreach ($types as $t) $n += $counts[$t] ?? 0; return $n; }

/** Daily counts per event type: [type][Y-m-d] = n */
function mpDaily(int $bid, string $from, string $to): array {
    $q = db()->prepare("SELECT DATE(created_at) d, IF(event_type='listing_view' AND source='digital_card','card_view',event_type) AS et, COUNT(*) n FROM analytics_events
                        WHERE business_id=? AND created_at >= ? AND created_at <= ? GROUP BY DATE(created_at), et");
    $q->execute([$bid, $from . ' 00:00:00', $to . ' 23:59:59']);
    $out = [];
    foreach ($q as $r) $out[$r['et']][$r['d']] = (int)$r['n'];
    return $out;
}

/** Turn a daily map into aligned buckets. $gran = day|week. Returns [labels[], values[]] for the given event types. */
function mpBuckets(array $daily, array $types, string $from, string $to, string $gran = 'day'): array {
    $labels = []; $vals = [];
    $ts = strtotime($from); $end = strtotime($to);
    if ($gran === 'week') {
        $buckets = [];
        for ($t = $ts; $t <= $end; $t += 86400) {
            $d = date('Y-m-d', $t);
            $monday = date('Y-m-d', strtotime('monday this week', $t));
            $key = max($monday, $from);
            $n = 0; foreach ($types as $ty) $n += $daily[$ty][$d] ?? 0;
            $buckets[$key] = ($buckets[$key] ?? 0) + $n;
        }
        foreach ($buckets as $k => $v) { $labels[] = 'Week of ' . date('j M', strtotime($k)); $vals[] = $v; }
        return [$labels, $vals];
    }
    for ($t = $ts; $t <= $end; $t += 86400) {
        $d = date('Y-m-d', $t);
        $n = 0; foreach ($types as $ty) $n += $daily[$ty][$d] ?? 0;
        $labels[] = date('j M', $t); $vals[] = $n;
    }
    return [$labels, $vals];
}

/** Traffic-source classification ─────────────────────────────────────────── */
function mpSourceLabels(): array {
    return ['237biz' => '237Biz search & discovery', 'tahirih' => 'The Tahirih Effect', 'facebook' => 'Facebook', 'instagram' => 'Instagram',
            'tiktok' => 'TikTok', 'google' => 'Google', 'qr' => 'QR codes', 'card' => 'Digital card', 'paid' => 'Paid advertising',
            'other_tagged' => 'Other tagged campaigns', 'referral' => 'Other referral websites', 'direct' => 'Direct / unknown'];
}

function mpClassifyReferrer(?string $ref): string {
    $ref = strtolower(trim((string)$ref));
    if ($ref === '') return 'direct';
    $host = preg_replace('#^https?://#', '', $ref);
    $host = explode('/', $host)[0];
    $host = preg_replace('/^(www|m|l|lm|mobile)\./', '', $host);
    if (preg_match('/(^|\.)(facebook|fb)\.(com|me)$/', $host) || $host === 'fb.com') return 'facebook';
    if (preg_match('/(^|\.)instagram\.com$/', $host)) return 'instagram';
    if (preg_match('/(^|\.)tiktok\.com$/', $host)) return 'tiktok';
    if (preg_match('/(^|\.)google\.[a-z.]+$/', $host)) return 'google';
    if (preg_match('/(^|\.)237biz\.net$/', $host)) return '237biz';
    return 'referral';
}

/** Classify by tracked source/medium (UTM). Returns null when nothing recognisable is tagged. */
function mpClassifyTagged(?string $source, ?string $medium): ?string {
    $s = strtolower((string)$source); $m = strtolower((string)$medium);
    if ($s === '' && $m === '') return null;
    if ($m === 'qr' || $s === 'qr') return 'qr';
    if (strpos($s, 'tahirih') !== false) return 'tahirih';
    if (in_array($m, ['cpc', 'ppc', 'paid', 'paid_social', 'display', 'paid_search'], true)) return 'paid';
    if (in_array($s, ['facebook', 'fb', 'meta'], true)) return 'facebook';
    if (in_array($s, ['instagram', 'ig'], true)) return 'instagram';
    if ($s === 'tiktok') return 'tiktok';
    if ($s === 'google') return 'google';
    if ($s === 'digital_card') return 'card';
    if ($s === 'site' || $s === '') return null;      // internal default tags carry no information
    return 'other_tagged';
}

/**
 * Traffic sources for listing views. Total always equals listing views in the period:
 *  1. every listing_view is classified by its referrer (or card origin) — anything unrecognised is Direct / unknown
 *  2. each tracked campaign/QR landing is the same page load, so it is moved from its referrer bucket to its tagged source
 */
function mpSources(int $bid, string $from, string $to): array {
    $pdo = db(); $lo = $from . ' 00:00:00'; $hi = $to . ' 23:59:59';
    $b = array_fill_keys(array_keys(mpSourceLabels()), 0);
    $q = $pdo->prepare("SELECT source, referrer, COUNT(*) n FROM analytics_events
                        WHERE business_id=? AND event_type='listing_view' AND (source IS NULL OR source<>'digital_card') AND created_at>=? AND created_at<=? GROUP BY source, referrer");
    $q->execute([$bid, $lo, $hi]);
    $total = 0;
    foreach ($q as $r) {
        $cls = mpClassifyReferrer($r['referrer']);
        $b[$cls] += (int)$r['n']; $total += (int)$r['n'];
    }
    $moved = 0; $unmatched = 0;
    $q = $pdo->prepare("SELECT source, medium, referrer, event_type, COUNT(*) n FROM analytics_events
                        WHERE business_id=? AND event_type IN ('campaign_visit','qr_scan') AND created_at>=? AND created_at<=? GROUP BY source, medium, referrer, event_type");
    $q->execute([$bid, $lo, $hi]);
    foreach ($q as $r) {
        $n = (int)$r['n'];
        $to_ = ($r['event_type'] === 'qr_scan') ? 'qr' : (mpClassifyTagged($r['source'], $r['medium']) ?? 'other_tagged');
        $from_ = mpClassifyReferrer($r['referrer']);
        $take = min($n, $b[$from_]);                 // never push a bucket below zero
        $b[$from_] -= $take; $b[$to_] += $take; $moved += $take; $unmatched += $n - $take;
    }
    $rows = [];
    foreach ($b as $k => $v) if ($v > 0) $rows[] = ['key' => $k, 'label' => mpSourceLabels()[$k], 'count' => $v];
    usort($rows, fn($a, $c) => $c['count'] <=> $a['count']);
    return ['rows' => $rows, 'total' => array_sum($b), 'listing_views' => $total, 'unmatched_campaign_visits' => $unmatched];
}

/** First recorded event for the business, so the page can say when tracking data begins. */
function mpTrackingStart(int $bid): ?string {
    $q = db()->prepare("SELECT MIN(created_at) FROM analytics_events WHERE business_id=?");
    $q->execute([$bid]);
    $v = $q->fetchColumn();
    return $v ? substr($v, 0, 10) : null;
}

/** Search-impression tracking exists only once at least one listing_impression has been recorded anywhere. */
function mpImpressionsSupported(): bool {
    static $v = null;
    if ($v === null) $v = (bool)db()->query("SELECT 1 FROM analytics_events WHERE event_type='listing_impression' LIMIT 1")->fetchColumn();
    return $v;
}

function mpRedemptions(int $bid, string $from, string $to): ?int {
    if (!analyticsTableExists('offer_redemptions') || !analyticsTableExists('offers')) return null;
    $q = db()->prepare("SELECT COUNT(*) FROM offer_redemptions r JOIN offers o ON o.id=r.offer_id
                        WHERE o.listing_id=? AND r.status='confirmed' AND r.redeemed_at>=? AND r.redeemed_at<=?");
    $q->execute([$bid, $from . ' 00:00:00', $to . ' 23:59:59']);
    return (int)$q->fetchColumn();
}

/** Opportunistic refresh so a business sees current figures even before the cron job is installed. */
function mpLazySync(): array {
    $info = ['ran' => false, 'remaining' => 0];
    try {
        if (!analyticsTableExists('analytics_events')) return $info;
        $last = analyticsGetWatermark('lazy_sync_ts');
        if (time() - $last > 300) {
            analyticsSetWatermark('lazy_sync_ts', time());
            $r = analyticsSyncLegacy(5000);
            $info['ran'] = true; $info['remaining'] = (int)$r['remaining'];
        }
    } catch (Throwable $e) {}
    return $info;
}

// ── Presentation helpers ─────────────────────────────────────────────────────

/** "+12%" / "new" / "—" text and a direction for colouring. */
function mpDelta(int $cur, int $prev): array {
    if ($prev === 0 && $cur === 0) return ['text' => '—', 'dir' => 0];
    if ($prev === 0) return ['text' => 'new', 'dir' => 1];
    $p = round(($cur - $prev) / $prev * 100);
    return ['text' => ($p > 0 ? '+' : '') . $p . '%', 'dir' => $cur <=> $prev];
}

function mpRatio(int $num, int $den): ?float { return $den > 0 ? round($num / $den * 100, 1) : null; }

/**
 * Inline SVG chart. $series = [name => values[]]; one series renders as bars (+ dashed previous-period line),
 * several render as lines. Responsive via viewBox.
 */
function mpChart(array $labels, array $series, array $colors, ?array $compare = null, string $alt = 'chart'): string {
    $n = count($labels);
    $all = [];
    foreach ($series as $v) $all = array_merge($all, $v);
    if ($compare) $all = array_merge($all, $compare);
    $max = max(1, (int)max($all ?: [0]));
    if ($max > 4) { $mag = pow(10, floor(log10($max))); $max = (int)(ceil($max / $mag * 2) / 2 * $mag); }
    $W = 600; $H = 190; $L = 34; $R = 8; $T = 10; $B = 26;
    $pw = $W - $L - $R; $ph = $H - $T - $B;
    $x = fn($i) => $L + ($n > 1 ? $i * $pw / ($n - 1) : $pw / 2);
    $y = fn($v) => $T + $ph - ($v / $max) * $ph;
    $s = '<svg viewBox="0 0 ' . $W . ' ' . $H . '" role="img" aria-label="' . htmlspecialchars($alt, ENT_QUOTES) . '" style="width:100%;height:auto;display:block;">';
    for ($g = 0; $g <= 4; $g++) {
        $gv = $max * $g / 4; $gy = $y($gv);
        $s .= '<line x1="' . $L . '" x2="' . ($W - $R) . '" y1="' . $gy . '" y2="' . $gy . '" stroke="currentColor" stroke-opacity=".12"/>';
        $s .= '<text x="' . ($L - 5) . '" y="' . ($gy + 3) . '" font-size="10" text-anchor="end" fill="currentColor" fill-opacity=".6">' . (floor($gv) == $gv ? (int)$gv : round($gv, 1)) . '</text>';
    }
    $keys = array_keys($series);
    if (count($series) === 1) {
        $vals = $series[$keys[0]]; $slot = $pw / max($n, 1); $bw = max(2, min(28, $slot * .7));
        foreach ($vals as $i => $v) {
            $bx = $L + $slot * $i + ($slot - $bw) / 2; $by = $y($v); $bh = max(0, $T + $ph - $by);
            $s .= '<rect x="' . round($bx, 1) . '" y="' . round($by, 1) . '" width="' . round($bw, 1) . '" height="' . round($bh, 1) . '" rx="2" fill="' . $colors[0] . '"><title>' . htmlspecialchars($labels[$i] . ': ' . $v . ' ' . $keys[0]) . '</title></rect>';
        }
        if ($compare) {
            $pts = []; foreach ($compare as $i => $v) $pts[] = round($L + $slot * $i + $slot / 2, 1) . ',' . round($y($v), 1);
            $s .= '<polyline points="' . implode(' ', $pts) . '" fill="none" stroke="currentColor" stroke-opacity=".55" stroke-width="1.6" stroke-dasharray="4 3"><title>Previous period</title></polyline>';
        }
        $xs = fn($i) => $L + $slot * $i + $slot / 2;
    } else {
        foreach ($keys as $ci => $k) {
            $pts = []; foreach ($series[$k] as $i => $v) $pts[] = round($x($i), 1) . ',' . round($y($v), 1);
            $s .= '<polyline points="' . implode(' ', $pts) . '" fill="none" stroke="' . $colors[$ci % count($colors)] . '" stroke-width="2.2" stroke-linejoin="round"><title>' . htmlspecialchars($k) . '</title></polyline>';
            foreach ($series[$k] as $i => $v) if ($n <= 40) $s .= '<circle cx="' . round($x($i), 1) . '" cy="' . round($y($v), 1) . '" r="2.4" fill="' . $colors[$ci % count($colors)] . '"><title>' . htmlspecialchars($labels[$i] . ' — ' . $k . ': ' . $v) . '</title></circle>';
        }
        $xs = $x;
    }
    $step = max(1, (int)ceil($n / 6));
    for ($i = 0; $i < $n; $i += $step) {
        $s .= '<text x="' . round($xs($i), 1) . '" y="' . ($H - 8) . '" font-size="10" text-anchor="middle" fill="currentColor" fill-opacity=".6">' . htmlspecialchars($labels[$i]) . '</text>';
    }
    return $s . '</svg>';
}
