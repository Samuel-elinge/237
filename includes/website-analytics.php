<?php
/**
 * includes/website-analytics.php — Website Analytics Integration (Marketing Performance, Phase 5)
 * Google Analytics 4 (Data API) + Google Search Console, via Google OAuth (read-only scopes).
 *
 * Rules enforced here:
 *  - the business must authorise Google access; a bare URL is never enough
 *  - the chosen GA4 property must own a web data stream for the business's domain, and the Search Console
 *    site must be that domain — otherwise it cannot be connected
 *  - tokens are AES-256-GCM encrypted (shared helpers in social.php); passwords are never seen
 *  - each report is fetched independently; refused/missing metrics are recorded as unavailable, never 0
 *  - stale / failed data is labelled with the last successful update, never shown as current
 *
 * Server constants (includes/social-config.php, server-only): SOCIAL_TOKEN_KEY, GOOGLE_CLIENT_ID, GOOGLE_CLIENT_SECRET
 *
 * web_breakdowns columns (m1..m4):
 *   ga4_page: views, users          ga4_landing: sessions, key events, engagement rate
 *   ga4_channel/ga4_source/ga4_campaign: sessions, key events      ga4_device: sessions     ga4_event: event count
 *   gsc_query/gsc_page: clicks, impressions, ctr, position
 */
require_once __DIR__ . '/social.php';   // encryption, HTTP helper, scrubbing, config file loader

function webConfigured(): bool {
    return defined('SOCIAL_TOKEN_KEY') && strlen((string)SOCIAL_TOKEN_KEY) >= 32
        && defined('GOOGLE_CLIENT_ID') && GOOGLE_CLIENT_ID && defined('GOOGLE_CLIENT_SECRET') && GOOGLE_CLIENT_SECRET;
}
function webReady(): bool {
    static $ok = null;
    if ($ok === null) { try { $ok = (bool)db()->query("SHOW TABLES LIKE 'web_accounts'")->fetchColumn(); } catch (Throwable $e) { $ok = false; } }
    return $ok;
}
function webRedirectUri(): string { return rtrim(SITE_URL, '/') . '/web-oauth.php'; }
function webScopes(): array {
    return ['openid', 'email', 'https://www.googleapis.com/auth/analytics.readonly', 'https://www.googleapis.com/auth/webmasters.readonly'];
}

// ── Domain handling ─────────────────────────────────────────────────────────
function webNormaliseDomain(string $in): ?string {
    $in = strtolower(trim($in));
    if ($in === '') return null;
    if (!preg_match('#^[a-z][a-z0-9+.-]*://#', $in)) $in = 'https://' . $in;
    $host = parse_url($in, PHP_URL_HOST);
    if (!$host) return null;
    $host = preg_replace('/^www\./', '', $host);
    return preg_match('/^(?=.{4,190}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,}$/', $host) ? $host : null;
}
function webHostsMatch(string $candidateHost, string $domain): bool {
    return webNormaliseDomain($candidateHost) === $domain;
}
/** Search Console property → does it cover exactly this domain? (sc-domain:example.com or a URL-prefix property on it) */
function webSiteMatches(string $siteUrl, string $domain): bool {
    if (strpos($siteUrl, 'sc-domain:') === 0) { $d = strtolower(substr($siteUrl, 10)); return $d === $domain || $d === 'www.' . $domain; }
    return webHostsMatch((string)parse_url($siteUrl, PHP_URL_HOST), $domain);
}

// ── Google errors ───────────────────────────────────────────────────────────
/** kind: expired | revoked | permission | rate_limit | outage | metric | other */
function webError(int $http, ?array $j): ?array {
    if ($http >= 200 && $http < 300 && !isset($j['error'])) return null;
    $er = $j['error'] ?? null;
    $status = is_array($er) ? (string)($er['status'] ?? '') : (string)($er ?? '');
    $msg = socialScrub(is_array($er) ? (string)($er['message'] ?? 'Google API error') : (string)($j['error_description'] ?? $er ?? ('HTTP ' . $http)));
    $reason = is_array($er) ? (string)($er['errors'][0]['reason'] ?? '') : '';
    $kind = 'other';
    if ($status === 'invalid_grant' || $er === 'invalid_grant') $kind = 'revoked';
    elseif ($http === 401 || $status === 'UNAUTHENTICATED') $kind = 'expired';
    elseif ($http === 429 || $status === 'RESOURCE_EXHAUSTED' || in_array($reason, ['rateLimitExceeded', 'userRateLimitExceeded', 'quotaExceeded', 'dailyLimitExceeded'], true)) $kind = 'rate_limit';
    elseif ($http === 403 || $status === 'PERMISSION_DENIED') $kind = 'permission';
    elseif ($http === 0 || $http >= 500) $kind = 'outage';
    elseif ($http === 400 || $status === 'INVALID_ARGUMENT') $kind = 'metric';
    return ['kind' => $kind, 'code' => 'google_' . ($status ?: $http), 'message' => $msg];
}
function webGet(string $url, string $tok, array $params = []): array { return socialHttp('GET', $url, $params, ['Authorization: Bearer ' . $tok]); }
function webPost(string $url, string $tok, array $body): array { return socialHttp('POST', $url, [], ['Authorization: Bearer ' . $tok, 'Content-Type: application/json'], json_encode($body)); }

// ── OAuth ───────────────────────────────────────────────────────────────────
function webStartAuth(int $businessId, string $domain, int $userId): string {
    // Signed, self-contained state: does not depend on the PHP session surviving the trip to Google.
    $payload = rtrim(strtr(base64_encode(json_encode(['b' => $businessId, 'd' => $domain, 'u' => $userId, 't' => time(), 'n' => bin2hex(random_bytes(6))])), '+/', '-_'), '=');
    $state = $payload . '.' . hash_hmac('sha256', $payload, hash('sha256', 'web-oauth-state|' . SOCIAL_TOKEN_KEY));
    return 'https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query([
        'client_id' => GOOGLE_CLIENT_ID, 'redirect_uri' => webRedirectUri(), 'response_type' => 'code', 'scope' => implode(' ', webScopes()),
        'access_type' => 'offline', 'prompt' => 'consent', 'state' => $state]);
}
function webTakeState(string $state): ?array {
    unset($_SESSION['web_oauth']);
    $parts = explode('.', $state, 2);
    if (count($parts) !== 2) return null;
    if (!hash_equals(hash_hmac('sha256', $parts[0], hash('sha256', 'web-oauth-state|' . SOCIAL_TOKEN_KEY)), $parts[1])) return null;
    $d = json_decode((string)base64_decode(strtr($parts[0], '-_', '+/')), true);
    if (!is_array($d) || time() - (int)($d['t'] ?? 0) > 600) return null;
    return ['business_id' => (int)$d['b'], 'domain' => (string)$d['d'], 'user_id' => (int)$d['u'], 'ts' => (int)$d['t']];
}
/** @return array{ok:bool,error?:string,tokens?:array,email?:?string} */
function webExchange(string $code): array {
    [$h, $j] = socialHttp('POST', 'https://oauth2.googleapis.com/token', ['code' => $code, 'client_id' => GOOGLE_CLIENT_ID, 'client_secret' => GOOGLE_CLIENT_SECRET,
        'redirect_uri' => webRedirectUri(), 'grant_type' => 'authorization_code'], ['Content-Type: application/x-www-form-urlencoded']);
    if (empty($j['access_token'])) return ['ok' => false, 'error' => socialScrub((string)($j['error_description'] ?? $j['error'] ?? 'Google did not return an access token.'))];
    $granted = (string)($j['scope'] ?? '');
    foreach (['analytics.readonly', 'webmasters.readonly'] as $need) {
        // Google lets people untick scopes on the consent screen — we need to know which parts were really granted.
        $j['has_' . ($need === 'analytics.readonly' ? 'ga4' : 'gsc')] = strpos($granted, $need) !== false;
    }
    [$h2, $u] = webGet('https://www.googleapis.com/oauth2/v3/userinfo', $j['access_token']);
    return ['ok' => true, 'tokens' => $j, 'email' => $u['email'] ?? null];
}

/** GA4 properties the user can read, each flagged by whether a web data stream matches the domain. */
function webListProperties(string $tok, string $domain): array {
    [$h, $j] = webGet('https://analyticsadmin.googleapis.com/v1beta/accountSummaries', $tok, ['pageSize' => 200]);
    if ($e = webError($h, $j)) return ['error' => $e, 'items' => []];
    $out = []; $n = 0;
    foreach (($j['accountSummaries'] ?? []) as $acc) foreach (($acc['propertySummaries'] ?? []) as $p) {
        if (++$n > 60) break 2;
        $pid = preg_replace('/\D/', '', (string)$p['property']);
        [$h2, $s] = webGet('https://analyticsadmin.googleapis.com/v1beta/properties/' . $pid . '/dataStreams', $tok, ['pageSize' => 50]);
        $hosts = []; $match = null;
        foreach (($s['dataStreams'] ?? []) as $ds) {
            $uri = $ds['webStreamData']['defaultUri'] ?? null;
            if ($uri) { $hh = webNormaliseDomain($uri); if ($hh) { $hosts[] = $hh; if ($hh === $domain) $match = $hh; } }
        }
        $out[] = ['id' => $pid, 'name' => (string)($p['displayName'] ?? $pid), 'account' => (string)($acc['displayName'] ?? ''), 'hosts' => array_values(array_unique($hosts)), 'match' => $match];
    }
    return ['error' => null, 'items' => $out];
}
function webListSites(string $tok, string $domain): array {
    [$h, $j] = webGet('https://www.googleapis.com/webmasters/v3/sites', $tok);
    if ($e = webError($h, $j)) return ['error' => $e, 'items' => []];
    $out = [];
    foreach (($j['siteEntry'] ?? []) as $s) {
        if (($s['permissionLevel'] ?? '') === 'siteUnverifiedUser') continue;
        $out[] = ['url' => $s['siteUrl'], 'level' => $s['permissionLevel'] ?? '', 'match' => webSiteMatches($s['siteUrl'], $domain)];
    }
    return ['error' => null, 'items' => $out];
}

function webLog(?int $accountId, ?int $businessId, string $trigger, ?int $userId, string $status, int $rows = 0, ?string $msg = null, ?string $started = null): void {
    try { db()->prepare("INSERT INTO web_sync_log (account_id,business_id,trigger_type,user_id,started_at,finished_at,status,rows_stored,message) VALUES (?,?,?,?,?,NOW(),?,?,?)")
        ->execute([$accountId, $businessId, $trigger, $userId, $started ?: date('Y-m-d H:i:s'), $status, $rows, $msg ? mb_substr($msg, 0, 500) : null]); } catch (Throwable $e) {}
}

/** Save the confirmed connection (one per business). */
function webSaveAccount(int $businessId, string $domain, array $tokens, ?string $email, ?array $ga4, ?string $gscUrl, int $userId): int {
    $pdo = db();
    $vals = [$domain, $email, socialEncrypt($tokens['access_token']), socialEncrypt($tokens['refresh_token'] ?? null), date('Y-m-d H:i:s', time() + (int)($tokens['expires_in'] ?? 3600)),
             (string)($tokens['scope'] ?? ''), $ga4['id'] ?? null, $ga4['name'] ?? null, $ga4['match'] ?? null, $gscUrl, $userId];
    $ex = $pdo->prepare("SELECT id FROM web_accounts WHERE business_id=?"); $ex->execute([$businessId]); $id = (int)$ex->fetchColumn();
    if ($id) {
        $pdo->prepare("UPDATE web_accounts SET domain=?, google_email=?, access_token_enc=?, refresh_token_enc=?, token_expires_at=?, scopes=?, ga4_property_id=?, ga4_property_name=?, ga4_verified_host=?, gsc_site_url=?, connected_by=?,
                       status='active', connected_at=NOW(), disconnected_at=NULL, last_error_code=NULL, last_error=NULL, retry_after=NULL, sync_status='pending' WHERE id=?")->execute(array_merge($vals, [$id]));
        $pdo->prepare("DELETE FROM web_metrics WHERE account_id=?")->execute([$id]);          // a different property/site must never mix with older figures
        $pdo->prepare("DELETE FROM web_breakdowns WHERE account_id=?")->execute([$id]);
    } else {
        $pdo->prepare("INSERT INTO web_accounts (domain,google_email,access_token_enc,refresh_token_enc,token_expires_at,scopes,ga4_property_id,ga4_property_name,ga4_verified_host,gsc_site_url,connected_by,business_id) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)")
            ->execute(array_merge($vals, [$businessId]));
        $id = (int)$pdo->lastInsertId();
    }
    webLog($id, $businessId, 'connect', $userId, 'connected', 0, 'Connected ' . $domain . ($ga4 ? ' · GA4 ' . $ga4['name'] : '') . ($gscUrl ? ' · Search Console ' . $gscUrl : ''));
    return $id;
}

function webDisconnect(int $accountId, int $userId): bool {
    $s = db()->prepare("SELECT * FROM web_accounts WHERE id=?"); $s->execute([$accountId]); $a = $s->fetch(PDO::FETCH_ASSOC);
    if (!$a) return false;
    if ($tok = socialDecrypt($a['refresh_token_enc'] ?: $a['access_token_enc'])) socialHttp('POST', 'https://oauth2.googleapis.com/revoke', ['token' => $tok], ['Content-Type: application/x-www-form-urlencoded']);
    db()->prepare("UPDATE web_accounts SET status='disconnected', access_token_enc=NULL, refresh_token_enc=NULL, token_expires_at=NULL, disconnected_at=NOW(), retry_after=NULL WHERE id=?")->execute([$accountId]);
    webLog($accountId, (int)$a['business_id'], 'manual', $userId, 'disconnected', 0, 'Disconnected by user');
    return true;
}

// ── Sync ────────────────────────────────────────────────────────────────────
function webStoreMetric(array $a, string $source, string $metric, string $date, float $v): void {
    db()->prepare("INSERT INTO web_metrics (account_id,business_id,source,metric,metric_date,value,retrieved_at) VALUES (?,?,?,?,?,?,NOW()) ON DUPLICATE KEY UPDATE value=VALUES(value), retrieved_at=NOW()")
        ->execute([$a['id'], $a['business_id'], $source, $metric, $date, $v]);
}
function webReplaceBreakdown(array $a, string $kind, array $rows, string $from, string $to): void {
    $pdo = db(); $pdo->prepare("DELETE FROM web_breakdowns WHERE account_id=? AND kind=?")->execute([$a['id'], $kind]);
    $ins = $pdo->prepare("INSERT INTO web_breakdowns (account_id,business_id,kind,item,range_from,range_to,m1,m2,m3,m4,retrieved_at) VALUES (?,?,?,?,?,?,?,?,?,?,NOW())");
    foreach ($rows as $r) $ins->execute([$a['id'], $a['business_id'], $kind, mb_substr((string)$r[0], 0, 400), $from, $to, $r[1] ?? null, $r[2] ?? null, $r[3] ?? null, $r[4] ?? null]);
}
function webTokenFor(array &$a): array {
    $tok = socialDecrypt($a['access_token_enc']);
    if ($tok && $a['token_expires_at'] && strtotime($a['token_expires_at']) > time() + 120) return [$tok, null];
    $rt = socialDecrypt($a['refresh_token_enc']);
    if (!$rt) return [null, ['kind' => 'expired', 'code' => 'no_refresh_token', 'message' => 'Google authorisation has expired. Please reconnect.']];
    [$h, $j] = socialHttp('POST', 'https://oauth2.googleapis.com/token', ['client_id' => GOOGLE_CLIENT_ID, 'client_secret' => GOOGLE_CLIENT_SECRET, 'refresh_token' => $rt, 'grant_type' => 'refresh_token'], ['Content-Type: application/x-www-form-urlencoded']);
    if (empty($j['access_token'])) { $e = webError($h ?: 400, $j) ?: ['kind' => 'revoked', 'code' => 'refresh_failed', 'message' => 'Google access was removed. Please reconnect.']; if (!in_array($e['kind'], ['rate_limit', 'outage'], true)) $e['kind'] = 'revoked'; return [null, $e]; }
    $exp = date('Y-m-d H:i:s', time() + (int)($j['expires_in'] ?? 3600));
    db()->prepare("UPDATE web_accounts SET access_token_enc=?, token_expires_at=? WHERE id=?")->execute([socialEncrypt($j['access_token']), $exp, $a['id']]);
    $a['token_expires_at'] = $exp;
    return [$j['access_token'], null];
}

/** One GA4 runReport. Returns [rows[], error|null]; each row = ['d'=>[dimension values], 'm'=>[metric values as floats]] */
function webGa4Report(string $tok, string $prop, array $dims, array $metrics, string $start, string $end, int $limit = 0, ?string $orderMetric = null): array {
    $body = ['dateRanges' => [['startDate' => $start, 'endDate' => $end]], 'dimensions' => array_map(fn($d) => ['name' => $d], $dims), 'metrics' => array_map(fn($m) => ['name' => $m], $metrics), 'keepEmptyRows' => false];
    if ($limit) $body['limit'] = $limit;
    if ($orderMetric) $body['orderBys'] = [['metric' => ['metricName' => $orderMetric], 'desc' => true]];
    [$h, $j] = webPost('https://analyticsdata.googleapis.com/v1beta/properties/' . $prop . ':runReport', $tok, $body);
    if ($e = webError($h, $j)) return [[], $e];
    $rows = [];
    foreach (($j['rows'] ?? []) as $r) $rows[] = ['d' => array_map(fn($x) => (string)($x['value'] ?? ''), $r['dimensionValues'] ?? []), 'm' => array_map(fn($x) => (float)($x['value'] ?? 0), $r['metricValues'] ?? [])];
    return [$rows, null];
}

function webSyncGa4(array $a, string $tok, bool $first): array {
    $stored = 0; $unav = []; $fatal = null; $prop = $a['ga4_property_id'];
    $start = $first ? '27daysAgo' : '5daysAgo';
    $map = ['activeUsers' => 'active_users', 'totalUsers' => 'total_users', 'sessions' => 'sessions', 'screenPageViews' => 'page_views', 'engagementRate' => 'engagement_rate', 'keyEvents' => 'key_events'];
    $metrics = array_keys($map);
    [$rows, $e] = webGa4Report($tok, $prop, ['date'], $metrics, $start, 'yesterday');
    if ($e && $e['kind'] === 'metric') {                                   // e.g. keyEvents unsupported on this property → retry without
        $metrics = array_values(array_diff($metrics, ['keyEvents'])); $unav[] = 'key_events';
        [$rows, $e] = webGa4Report($tok, $prop, ['date'], $metrics, $start, 'yesterday');
    }
    if ($e) return ['stored' => 0, 'unavailable' => $unav, 'fatal' => $e];
    foreach ($rows as $r) {
        $d = $r['d'][0]; $date = substr($d, 0, 4) . '-' . substr($d, 4, 2) . '-' . substr($d, 6, 2);
        foreach ($metrics as $i => $m) { webStoreMetric($a, 'ga4', $map[$m], $date, $r['m'][$i]); $stored++; }
    }
    // Ranked breakdowns for the last 28 complete days
    $from = date('Y-m-d', strtotime('-28 days')); $to = date('Y-m-d', strtotime('-1 day'));
    $reports = [
        'ga4_page'     => [['pagePath'], ['screenPageViews', 'activeUsers'], 20, 'screenPageViews'],
        'ga4_landing'  => [['landingPage'], ['sessions', 'keyEvents', 'engagementRate'], 20, 'sessions'],
        'ga4_channel'  => [['sessionDefaultChannelGroup'], ['sessions', 'keyEvents'], 15, 'sessions'],
        'ga4_source'   => [['sessionSourceMedium'], ['sessions', 'keyEvents'], 20, 'sessions'],
        'ga4_device'   => [['deviceCategory'], ['sessions'], 10, 'sessions'],
        'ga4_campaign' => [['sessionCampaignName'], ['sessions', 'keyEvents'], 30, 'sessions'],
        'ga4_event'    => [['eventName'], ['eventCount'], 80, 'eventCount'],
    ];
    foreach ($reports as $kind => [$dims, $ms, $lim, $ord]) {
        $full = $ms; $dropped = false;
        [$rr, $er] = webGa4Report($tok, $prop, $dims, $ms, '28daysAgo', 'yesterday', $lim, $ord);
        if ($er && $er['kind'] === 'metric' && in_array('keyEvents', $ms, true)) {
            $ms = array_values(array_diff($ms, ['keyEvents'])); $dropped = true; [$rr, $er] = webGa4Report($tok, $prop, $dims, $ms, '28daysAgo', 'yesterday', $lim, $ord);
            if (!$er) foreach ($rr as &$rw) { $m2 = []; $k = 0; foreach ($full as $fm) $m2[] = $fm === 'keyEvents' ? null : ($rw['m'][$k++] ?? null); $rw['m'] = $m2; } unset($rw);   // keep columns aligned; key events stay NULL ("n/a")
        }
        if ($er) { if ($er['kind'] === 'metric') { $unav[] = $kind; continue; } $fatal = $er; break; }
        $out = [];
        foreach ($rr as $r) { if ($kind === 'ga4_campaign' && in_array($r['d'][0], ['(not set)', '(direct)', '(organic)', '(referral)'], true)) continue; $out[] = array_merge([$r['d'][0]], $r['m']); }
        webReplaceBreakdown($a, $kind, $out, $from, $to); $stored += count($out);
    }
    return ['stored' => $stored, 'unavailable' => array_values(array_unique($unav)), 'fatal' => $fatal];
}

function webSyncGsc(array $a, string $tok, bool $first): array {
    $stored = 0; $unav = []; $fatal = null;
    $url = 'https://www.googleapis.com/webmasters/v3/sites/' . rawurlencode($a['gsc_site_url']) . '/searchAnalytics/query';
    $end = date('Y-m-d', strtotime('-2 days'));               // Search Console data trails by ~2 days
    $start = date('Y-m-d', strtotime($first ? '-30 days' : '-8 days'));
    [$h, $j] = webPost($url, $tok, ['startDate' => $start, 'endDate' => $end, 'dimensions' => ['date'], 'rowLimit' => 100]);
    if ($e = webError($h, $j)) return ['stored' => 0, 'unavailable' => [], 'fatal' => $e];
    foreach (($j['rows'] ?? []) as $r) {
        $d = $r['keys'][0];
        foreach (['clicks' => 'clicks', 'impressions' => 'impressions', 'ctr' => 'ctr', 'position' => 'position'] as $k => $m) if (isset($r[$k])) { webStoreMetric($a, 'gsc', $m, $d, (float)$r[$k]); $stored++; }
    }
    $bs = date('Y-m-d', strtotime('-29 days'));
    foreach (['gsc_query' => 'query', 'gsc_page' => 'page'] as $kind => $dim) {
        [$h, $j] = webPost($url, $tok, ['startDate' => $bs, 'endDate' => $end, 'dimensions' => [$dim], 'rowLimit' => 25]);
        if ($e = webError($h, $j)) { if ($e['kind'] === 'metric') { $unav[] = $kind; continue; } $fatal = $e; break; }
        $rows = array_map(fn($r) => [$r['keys'][0], $r['clicks'] ?? 0, $r['impressions'] ?? 0, $r['ctr'] ?? 0, $r['position'] ?? 0], $j['rows'] ?? []);
        webReplaceBreakdown($a, $kind, $rows, $bs, $end); $stored += count($rows);
    }
    return ['stored' => $stored, 'unavailable' => $unav, 'fatal' => $fatal];
}

function webSyncAccount(int $accountId, string $trigger = 'cron', ?int $userId = null): array {
    $pdo = db(); $started = date('Y-m-d H:i:s');
    $s = $pdo->prepare("SELECT * FROM web_accounts WHERE id=?"); $s->execute([$accountId]); $a = $s->fetch(PDO::FETCH_ASSOC);
    if (!$a) return ['status' => 'skipped', 'message' => 'Not found', 'stored' => 0];
    if ($a['status'] !== 'active') return ['status' => 'skipped', 'message' => 'Account is ' . $a['status'], 'stored' => 0];
    if (!webConfigured()) { webLog($accountId, (int)$a['business_id'], $trigger, $userId, 'skipped', 0, 'Google credentials are not configured', $started); return ['status' => 'skipped', 'message' => 'Integration not configured', 'stored' => 0]; }
    if ($a['retry_after'] && strtotime($a['retry_after']) > time() && $trigger === 'cron') return ['status' => 'skipped', 'message' => 'Waiting for retry window', 'stored' => 0];
    $pdo->prepare("UPDATE web_accounts SET last_sync_at=NOW() WHERE id=?")->execute([$accountId]);

    [$tok, $terr] = webTokenFor($a);
    if ($terr) return webFinish($a, $trigger, $userId, $started, ['stored' => 0, 'unavailable' => [], 'fatal' => $terr]);
    $first = !$a['last_success_at']; $stored = 0; $unav = []; $fatal = null;
    try {
        foreach ([['ga4_property_id', fn() => webSyncGa4($a, $tok, $first)], ['gsc_site_url', fn() => webSyncGsc($a, $tok, $first)]] as [$col, $run]) {
            if (!$a[$col]) continue;
            $r = $run(); $stored += $r['stored']; $unav = array_merge($unav, $r['unavailable']);
            if ($r['fatal']) { $fatal = $r['fatal']; break; }
        }
    } catch (Throwable $e) { $fatal = ['kind' => 'other', 'code' => 'exception', 'message' => socialScrub($e->getMessage())]; }
    return webFinish($a, $trigger, $userId, $started, ['stored' => $stored, 'unavailable' => array_values(array_unique($unav)), 'fatal' => $fatal]);
}

function webFinish(array $a, string $trigger, ?int $userId, string $started, array $r): array {
    $pdo = db(); $id = (int)$a['id']; $f = $r['fatal'] ?? null; $un = $r['unavailable'] ? implode(',', $r['unavailable']) : null;
    if ($f) {
        $kind = $f['kind']; $st = in_array($kind, ['expired', 'revoked'], true) ? $kind : 'active';
        $sync = $kind === 'rate_limit' ? 'rate_limited' : 'failed';
        $retry = $kind === 'rate_limit' ? date('Y-m-d H:i:s', time() + 3600) : ($kind === 'outage' ? date('Y-m-d H:i:s', time() + 1800) : null);
        $pdo->prepare("UPDATE web_accounts SET status=?, sync_status=?, last_error_code=?, last_error=?, retry_after=?, unavailable_metrics=? WHERE id=?")->execute([$st, $sync, $f['code'], $f['message'], $retry, $un, $id]);
        if ($r['stored'] > 0) $pdo->prepare("UPDATE web_accounts SET last_success_at=NOW() WHERE id=?")->execute([$id]);
        webLog($id, (int)$a['business_id'], $trigger, $userId, $sync, (int)$r['stored'], '[' . $kind . '] ' . $f['message'], $started);
        return ['status' => $sync, 'message' => $f['message'], 'stored' => (int)$r['stored'], 'kind' => $kind];
    }
    $partial = (bool)$r['unavailable'];
    $pdo->prepare("UPDATE web_accounts SET sync_status=?, last_success_at=NOW(), last_error_code=NULL, last_error=NULL, retry_after=NULL, unavailable_metrics=? WHERE id=?")->execute([$partial ? 'partial' : 'success', $un, $id]);
    webLog($id, (int)$a['business_id'], $trigger, $userId, $partial ? 'partial' : 'success', (int)$r['stored'], $partial ? 'Not provided by Google: ' . $un : 'Sync complete', $started);
    return ['status' => $partial ? 'partial' : 'success', 'message' => $partial ? 'Some reports were not available' : 'Synced', 'stored' => (int)$r['stored']];
}

function webSyncAll(int $max = 100): array {
    if (!webReady()) return ['skipped' => 'tables missing'];
    $ids = db()->query("SELECT id FROM web_accounts WHERE status='active' AND (last_sync_at IS NULL OR last_sync_at < NOW() - INTERVAL 20 HOUR OR (retry_after IS NOT NULL AND retry_after < NOW())) ORDER BY last_sync_at IS NULL DESC, last_sync_at LIMIT " . (int)$max)->fetchAll(PDO::FETCH_COLUMN);
    $res = ['accounts' => count($ids), 'success' => 0, 'partial' => 0, 'failed' => 0, 'skipped' => 0, 'rate_limited' => 0];
    foreach ($ids as $id) { $r = webSyncAccount((int)$id, 'cron'); $res[$r['status']] = ($res[$r['status']] ?? 0) + 1; usleep(300000); }
    return $res;
}

// ── Read side ───────────────────────────────────────────────────────────────
function webAccountFor(int $businessId): ?array {
    $s = db()->prepare("SELECT id,business_id,domain,google_email,ga4_property_id,ga4_property_name,ga4_verified_host,gsc_site_url,status,connected_at,last_sync_at,last_success_at,sync_status,last_error_code,last_error,retry_after,unavailable_metrics FROM web_accounts WHERE business_id=? AND status<>'disconnected'");
    $s->execute([$businessId]); $r = $s->fetch(PDO::FETCH_ASSOC); return $r ?: null;
}
function webIsStale(array $a): bool {
    if ($a['status'] !== 'active' || !$a['last_success_at']) return true;
    if (in_array($a['sync_status'], ['failed', 'rate_limited'], true)) return true;
    return strtotime($a['last_success_at']) < time() - SOCIAL_STALE_HOURS * 3600;
}
function webStatusLabel(array $a): array {
    return match (true) {
        $a['status'] === 'expired' => ['Authorisation expired', '#b45309', 'Reconnect Google to resume updates.'],
        $a['status'] === 'revoked' => ['Access revoked', '#b91c1c', 'Google access was removed. Reconnect to resume updates.'],
        $a['sync_status'] === 'rate_limited' => ['Rate limited', '#b45309', 'Google asked us to slow down. We will retry automatically.'],
        $a['sync_status'] === 'failed' => ['Sync failed', '#b91c1c', $a['last_error'] ?: 'The last synchronisation failed.'],
        $a['sync_status'] === 'pending' => ['Waiting for first sync', '#6b7280', 'The first synchronisation has not run yet.'],
        $a['sync_status'] === 'partial' => ['Connected — some data unavailable', '#047857', 'Some reports are not available from Google for this property.'],
        default => ['Connected', '#047857', ''],
    };
}
/** @return array<string,float> date => value */
function webSeries(int $accountId, string $source, string $metric, string $from, string $to): array {
    $s = db()->prepare("SELECT metric_date, value FROM web_metrics WHERE account_id=? AND source=? AND metric=? AND metric_date BETWEEN ? AND ? ORDER BY metric_date");
    $s->execute([$accountId, $source, $metric, $from, $to]); $o = []; foreach ($s as $r) $o[$r['metric_date']] = (float)$r['value']; return $o;
}
function webBreakdown(int $accountId, string $kind, int $limit = 10): array {
    $s = db()->prepare("SELECT item,m1,m2,m3,m4,range_from,range_to FROM web_breakdowns WHERE account_id=? AND kind=? ORDER BY m1 DESC LIMIT " . (int)$limit);
    $s->execute([$accountId, $kind]); return $s->fetchAll(PDO::FETCH_ASSOC);
}
function webLogFor(?int $businessId, int $limit = 25): array {
    return db()->query("SELECT l.*, a.domain FROM web_sync_log l LEFT JOIN web_accounts a ON a.id=l.account_id" . ($businessId ? " WHERE l.business_id=" . (int)$businessId : '') . " ORDER BY l.id DESC LIMIT " . (int)$limit)->fetchAll(PDO::FETCH_ASSOC);
}
