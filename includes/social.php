<?php
/**
 * includes/social.php — Social Media Analytics Integration (Marketing Performance, Phase 4)
 *
 * Platforms: Facebook Pages, Instagram professional accounts (via the Page's Facebook Login), TikTok (Display API).
 * Rules enforced here:
 *  - official OAuth only; passwords are never requested; tokens are stored AES-256-GCM encrypted
 *  - only read permissions are requested
 *  - every metric is fetched independently; if a platform refuses one it is recorded as unavailable, never as 0
 *  - metrics stay per platform; reach is never summed across platforms
 *  - every sync is logged; stale / failed data is flagged, never shown as current
 *
 * Server config constants (includes/social-config.php, server-only, not in git):
 *   SOCIAL_TOKEN_KEY                      32+ random chars (required before any account can be connected)
 *   META_APP_ID, META_APP_SECRET          Facebook + Instagram
 *   TIKTOK_CLIENT_KEY, TIKTOK_CLIENT_SECRET
 */
// Server-only secrets (never committed): copy social-config.sample.php to social-config.php and fill in.
if (is_file(__DIR__ . '/social-config.php')) require_once __DIR__ . '/social-config.php';
if (!defined('SOCIAL_GRAPH_VERSION')) define('SOCIAL_GRAPH_VERSION', 'v25.0');
if (!defined('SOCIAL_STALE_HOURS'))   define('SOCIAL_STALE_HOURS', 36);   // data older than this is labelled out of date

function socialPlatforms(): array {
    return [
        'facebook'  => ['label' => 'Facebook',  'color' => '#1877f2', 'icon' => '📘', 'noun' => 'Page'],
        'instagram' => ['label' => 'Instagram', 'color' => '#c13584', 'icon' => '📸', 'noun' => 'professional account'],
        'tiktok'    => ['label' => 'TikTok',    'color' => '#111111', 'icon' => '🎵', 'noun' => 'account'],
    ];
}

function socialReady(): bool {
    static $ok = null;
    if ($ok === null) { try { $ok = (bool)db()->query("SHOW TABLES LIKE 'social_accounts'")->fetchColumn(); } catch (Throwable $e) { $ok = false; } }
    return $ok;
}

/** App credentials present AND encryption key present? */
function socialConfigured(string $platform): bool {
    if (!defined('SOCIAL_TOKEN_KEY') || strlen((string)SOCIAL_TOKEN_KEY) < 32) return false;
    if ($platform === 'tiktok') return defined('TIKTOK_CLIENT_KEY') && TIKTOK_CLIENT_KEY && defined('TIKTOK_CLIENT_SECRET') && TIKTOK_CLIENT_SECRET;
    return defined('META_APP_ID') && META_APP_ID && defined('META_APP_SECRET') && META_APP_SECRET;
}

function socialRedirectUri(): string { return rtrim(SITE_URL, '/') . '/social-oauth.php'; }

// ── Encryption ──────────────────────────────────────────────────────────────
function socialEncrypt(?string $plain): ?string {
    if ($plain === null || $plain === '') return null;
    if (!defined('SOCIAL_TOKEN_KEY') || strlen((string)SOCIAL_TOKEN_KEY) < 32) throw new RuntimeException('SOCIAL_TOKEN_KEY is not configured');
    $key = hash('sha256', SOCIAL_TOKEN_KEY, true);
    $iv = random_bytes(12);
    $tag = '';
    $ct = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
    if ($ct === false) throw new RuntimeException('Encryption failed');
    return base64_encode($iv . $tag . $ct);
}
function socialDecrypt(?string $blob): ?string {
    if (!$blob || !defined('SOCIAL_TOKEN_KEY')) return null;
    $raw = base64_decode($blob, true);
    if ($raw === false || strlen($raw) < 29) return null;
    $key = hash('sha256', SOCIAL_TOKEN_KEY, true);
    $out = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
    return $out === false ? null : $out;
}

// ── HTTP ────────────────────────────────────────────────────────────────────
/** @return array{0:int,1:?array,2:string} [http status, decoded json, raw body] */
function socialHttp(string $method, string $url, array $params = [], array $headers = [], ?string $jsonBody = null): array {
    if (isset($GLOBALS['SOCIAL_HTTP_MOCK']) && is_callable($GLOBALS['SOCIAL_HTTP_MOCK'])) return ($GLOBALS['SOCIAL_HTTP_MOCK'])($method, $url, $params, $headers, $jsonBody);   // test hook
    $ch = curl_init();
    if ($method === 'GET' && $params) $url .= (strpos($url, '?') === false ? '?' : '&') . http_build_query($params);
    curl_setopt_array($ch, [CURLOPT_URL => $url, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 25, CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_FOLLOWLOCATION => false, CURLOPT_HTTPHEADER => $headers, CURLOPT_USERAGENT => '237Biz-SocialSync/1.0']);
    if ($method === 'POST') {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $jsonBody !== null ? $jsonBody : http_build_query($params));
    }
    $raw = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    if ($raw === false) { $raw = ''; $code = 0; }
    curl_close($ch);
    $j = json_decode($raw, true);
    return [$code, is_array($j) ? $j : null, (string)$raw];
}

function socialGraph(string $path, array $params, string $token): array {
    $params['access_token'] = $token;
    if (defined('META_APP_SECRET') && META_APP_SECRET) $params['appsecret_proof'] = hash_hmac('sha256', $token, META_APP_SECRET);
    return socialHttp('GET', 'https://graph.facebook.com/' . SOCIAL_GRAPH_VERSION . '/' . ltrim($path, '/'), $params);
}

function socialScrub(string $s): string {
    $s = preg_replace('/(access_token|refresh_token|client_secret|appsecret_proof|code)=[^&\s"]+/i', '$1=***', $s);
    return mb_substr(trim($s), 0, 240);
}

/**
 * Turn a platform response into a normalised error, or null when the call succeeded.
 * kind: expired | revoked | permission | rate_limit | outage | metric | other
 */
function socialError(string $platform, int $http, ?array $j): ?array {
    if ($platform === 'tiktok') {
        $code = $j['error']['code'] ?? null;
        if ($http >= 200 && $http < 300 && ($code === null || $code === 'ok')) return null;
        $msg = (string)($j['error']['message'] ?? ('HTTP ' . $http));
        $c = (string)($code ?? ('http_' . $http));
        $kind = 'other';
        if (in_array($c, ['access_token_invalid', 'access_token_expired', 'invalid_grant', 'refresh_token_expired'], true) || $http === 401) $kind = 'expired';
        elseif (in_array($c, ['scope_not_authorized', 'scope_permission_missed'], true)) $kind = 'permission';
        elseif ($c === 'rate_limit_exceeded' || $http === 429) $kind = 'rate_limit';
        elseif ($http === 0 || $http >= 500 || $c === 'internal_error') $kind = 'outage';
        return ['kind' => $kind, 'code' => $c, 'message' => socialScrub($msg)];
    }
    // Meta Graph
    if (isset($j['error'])) {
        $er = $j['error']; $c = (int)($er['code'] ?? 0); $sub = (int)($er['error_subcode'] ?? 0);
        $msg = socialScrub((string)($er['message'] ?? 'Graph API error'));
        $kind = 'other';
        if ($c === 190) $kind = ($sub === 458) ? 'revoked' : 'expired';   // 458 = app removed by the user; 460/463/464/467 = password change / expiry / invalid session
        elseif (in_array($c, [10, 200, 299, 3, 283], true) || ($c >= 200 && $c < 300)) $kind = 'permission';
        elseif (in_array($c, [4, 17, 32, 341, 613, 80001, 80002, 80003, 80004, 80005, 80006, 80008, 80009, 80014], true)) $kind = 'rate_limit';
        elseif (in_array($c, [1, 2], true) || $http >= 500) $kind = 'outage';
        elseif ($c === 100) $kind = 'metric';
        return ['kind' => $kind, 'code' => 'meta_' . $c . ($sub ? '_' . $sub : ''), 'message' => $msg];
    }
    if ($http === 0 || $http >= 500) return ['kind' => 'outage', 'code' => 'http_' . $http, 'message' => 'Platform unreachable (HTTP ' . $http . ')'];
    if ($http >= 400) return ['kind' => 'other', 'code' => 'http_' . $http, 'message' => 'HTTP ' . $http];
    return null;
}

// ── OAuth ───────────────────────────────────────────────────────────────────
function socialScopes(string $platform): array {
    return $platform === 'tiktok'
        ? ['user.info.basic', 'user.info.stats', 'video.list']
        : ['pages_show_list', 'pages_read_engagement', 'read_insights', 'instagram_basic', 'instagram_manage_insights'];
}

/** Start an authorisation. The state is signed (HMAC) and carries who/what, so the callback does not depend on the PHP session surviving the round-trip to the platform. */
function socialStartAuth(string $platform, int $businessId, int $userId): string {
    $payload = rtrim(strtr(base64_encode(json_encode(['p' => $platform, 'b' => $businessId, 'u' => $userId, 't' => time(), 'n' => bin2hex(random_bytes(6))])), '+/', '-_'), '=');
    $state = $payload . '.' . hash_hmac('sha256', $payload, hash('sha256', 'oauth-state|' . SOCIAL_TOKEN_KEY));
    if ($platform === 'tiktok') {
        return 'https://www.tiktok.com/v2/auth/authorize/?' . http_build_query([
            'client_key' => TIKTOK_CLIENT_KEY, 'scope' => implode(',', socialScopes('tiktok')), 'response_type' => 'code',
            'redirect_uri' => socialRedirectUri(), 'state' => $state]);
    }
    return 'https://www.facebook.com/' . SOCIAL_GRAPH_VERSION . '/dialog/oauth?' . http_build_query([
        'client_id' => META_APP_ID, 'redirect_uri' => socialRedirectUri(), 'state' => $state,
        'scope' => implode(',', socialScopes($platform)), 'response_type' => 'code']);
}

/** Validate the returned state: valid signature, under 10 minutes old. Returns platform / business / user, or null. */
function socialTakeState(string $state): ?array {
    unset($_SESSION['social_oauth']);
    $parts = explode('.', $state, 2);
    if (count($parts) !== 2) return null;
    $expect = hash_hmac('sha256', $parts[0], hash('sha256', 'oauth-state|' . SOCIAL_TOKEN_KEY));
    if (!hash_equals($expect, $parts[1])) return null;
    $d = json_decode((string)base64_decode(strtr($parts[0], '-_', '+/')), true);
    if (!is_array($d) || time() - (int)($d['t'] ?? 0) > 600) return null;
    return ['platform' => (string)$d['p'], 'business_id' => (int)$d['b'], 'user_id' => (int)$d['u'], 'ts' => (int)$d['t']];
}

/**
 * Exchange the OAuth code. Meta: returns candidates = Pages (+ linked Instagram accounts) the user can analyse.
 * TikTok: returns a single candidate with its tokens. Candidate tokens stay server-side in the session until chosen.
 * @return array{ok:bool, error?:string, candidates?:array}
 */
function socialExchange(string $platform, string $code): array {
    if ($platform === 'tiktok') {
        [$h, $j] = socialHttp('POST', 'https://open.tiktokapis.com/v2/oauth/token/', [
            'client_key' => TIKTOK_CLIENT_KEY, 'client_secret' => TIKTOK_CLIENT_SECRET, 'code' => $code,
            'grant_type' => 'authorization_code', 'redirect_uri' => socialRedirectUri()],
            ['Content-Type: application/x-www-form-urlencoded']);
        if (empty($j['access_token'])) return ['ok' => false, 'error' => socialScrub((string)($j['error_description'] ?? $j['error'] ?? 'TikTok did not return an access token.'))];
        $tok = $j['access_token'];
        [$h2, $u] = socialHttp('GET', 'https://open.tiktokapis.com/v2/user/info/', ['fields' => 'open_id,display_name,avatar_url,profile_deep_link'], ['Authorization: Bearer ' . $tok]);
        $user = $u['data']['user'] ?? [];
        $oid = (string)($user['open_id'] ?? $j['open_id'] ?? '');
        if ($oid === '') return ['ok' => false, 'error' => 'Could not read your TikTok profile.'];
        return ['ok' => true, 'candidates' => [[
            'platform' => 'tiktok', 'external_id' => $oid, 'name' => (string)($user['display_name'] ?? 'TikTok account'), 'username' => null,
            'url' => $user['profile_deep_link'] ?? null, 'token' => $tok, 'refresh' => $j['refresh_token'] ?? null,
            'expires' => date('Y-m-d H:i:s', time() + (int)($j['expires_in'] ?? 86400)), 'scopes' => (string)($j['scope'] ?? '')]]];
    }
    // Meta: code → short-lived user token → long-lived user token → Pages (page tokens derived from a long-lived token do not expire)
    [$h, $j] = socialHttp('GET', 'https://graph.facebook.com/' . SOCIAL_GRAPH_VERSION . '/oauth/access_token', [
        'client_id' => META_APP_ID, 'client_secret' => META_APP_SECRET, 'redirect_uri' => socialRedirectUri(), 'code' => $code]);
    if (empty($j['access_token'])) return ['ok' => false, 'error' => socialScrub((string)($j['error']['message'] ?? 'Facebook did not return an access token.'))];
    [$h, $j2] = socialHttp('GET', 'https://graph.facebook.com/' . SOCIAL_GRAPH_VERSION . '/oauth/access_token', [
        'grant_type' => 'fb_exchange_token', 'client_id' => META_APP_ID, 'client_secret' => META_APP_SECRET, 'fb_exchange_token' => $j['access_token']]);
    $userTok = $j2['access_token'] ?? $j['access_token'];
    [$h, $pg] = socialGraph('me/accounts', ['fields' => 'id,name,username,link,access_token,tasks,instagram_business_account{id,username,name}', 'limit' => 100], $userTok);
    if ($e = socialError('facebook', $h, $pg)) return ['ok' => false, 'error' => $e['message']];
    $out = [];
    foreach (($pg['data'] ?? []) as $p) {
        if (empty($p['access_token'])) continue;
        $tasks = $p['tasks'] ?? [];
        if ($tasks && !in_array('ANALYZE', $tasks, true) && !in_array('MANAGE', $tasks, true)) continue;   // needs the "analyze" task for insights
        $scopes = implode(',', socialScopes('facebook'));
        $out[] = ['platform' => 'facebook', 'external_id' => (string)$p['id'], 'name' => (string)$p['name'], 'username' => $p['username'] ?? null,
                  'url' => $p['link'] ?? null, 'token' => $p['access_token'], 'refresh' => null, 'expires' => null, 'scopes' => $scopes];
        if (!empty($p['instagram_business_account']['id'])) {
            $ig = $p['instagram_business_account'];
            $out[] = ['platform' => 'instagram', 'external_id' => (string)$ig['id'], 'name' => (string)($ig['name'] ?? $ig['username'] ?? 'Instagram'),
                      'username' => $ig['username'] ?? null, 'url' => !empty($ig['username']) ? 'https://www.instagram.com/' . $ig['username'] . '/' : null,
                      'token' => $p['access_token'], 'refresh' => null, 'expires' => null, 'scopes' => $scopes, 'via_page' => (string)$p['id']];
        }
    }
    return ['ok' => true, 'candidates' => $out];
}

function socialLog(?int $accountId, ?int $businessId, ?string $platform, string $trigger, ?int $userId, string $status, int $stored = 0, ?string $msg = null, ?string $started = null): void {
    try {
        db()->prepare("INSERT INTO social_sync_log (account_id,business_id,platform,trigger_type,user_id,started_at,finished_at,status,metrics_stored,message) VALUES (?,?,?,?,?,?,NOW(),?,?,?)")
            ->execute([$accountId, $businessId, $platform, $trigger, $userId, $started ?: date('Y-m-d H:i:s'), $status, $stored, $msg ? mb_substr($msg, 0, 500) : null]);
    } catch (Throwable $e) { /* logging must never break a request */ }
}

/** Store a chosen candidate as a connected account for a business (re-activates a previously expired/disconnected one). */
function socialSaveAccount(int $businessId, array $c, int $userId): int {
    $pdo = db();
    $ex = $pdo->prepare("SELECT id FROM social_accounts WHERE business_id=? AND platform=? AND external_id=?");
    $ex->execute([$businessId, $c['platform'], $c['external_id']]);
    $id = (int)$ex->fetchColumn();
    $vals = [socialEncrypt($c['token']), socialEncrypt($c['refresh'] ?? null), $c['expires'] ?? null, $c['scopes'] ?? null,
             $c['name'], $c['username'] ?? null, $c['url'] ?? null, $userId];
    if ($id) {
        $pdo->prepare("UPDATE social_accounts SET status='active', access_token_enc=?, refresh_token_enc=?, token_expires_at=?, scopes=?, display_name=?, username=?, profile_url=?, connected_by=?,
                       connected_at=NOW(), disconnected_at=NULL, last_error_code=NULL, last_error=NULL, retry_after=NULL, sync_status='pending' WHERE id=?")->execute(array_merge($vals, [$id]));
    } else {
        $pdo->prepare("INSERT INTO social_accounts (access_token_enc,refresh_token_enc,token_expires_at,scopes,display_name,username,profile_url,connected_by,business_id,platform,external_id)
                       VALUES (?,?,?,?,?,?,?,?,?,?,?)")->execute(array_merge($vals, [$businessId, $c['platform'], $c['external_id']]));
        $id = (int)$pdo->lastInsertId();
    }
    socialLog($id, $businessId, $c['platform'], 'connect', $userId, 'connected', 0, 'Account connected: ' . $c['name']);
    return $id;
}

function socialDisconnect(int $accountId, int $userId): bool {
    $s = db()->prepare("SELECT * FROM social_accounts WHERE id=?");
    $s->execute([$accountId]);
    $a = $s->fetch(PDO::FETCH_ASSOC);
    if (!$a) return false;
    if ($a['platform'] === 'tiktok' && ($tok = socialDecrypt($a['access_token_enc'])) && socialConfigured('tiktok')) {
        socialHttp('POST', 'https://open.tiktokapis.com/v2/oauth/revoke/', ['client_key' => TIKTOK_CLIENT_KEY, 'client_secret' => TIKTOK_CLIENT_SECRET, 'token' => $tok], ['Content-Type: application/x-www-form-urlencoded']);
    }
    // Tokens are wiped; historical snapshots stay so past performance can still be compared.
    db()->prepare("UPDATE social_accounts SET status='disconnected', access_token_enc=NULL, refresh_token_enc=NULL, token_expires_at=NULL, disconnected_at=NOW(), retry_after=NULL WHERE id=?")->execute([$accountId]);
    socialLog($accountId, (int)$a['business_id'], $a['platform'], 'manual', $userId, 'disconnected', 0, 'Account disconnected by user');
    return true;
}

// ── Storage helpers ─────────────────────────────────────────────────────────
function socialStoreMetric(array $a, string $metric, string $period, string $date, float $value): void {
    db()->prepare("INSERT INTO social_metrics (account_id,business_id,platform,metric,period,metric_date,value,retrieved_at) VALUES (?,?,?,?,?,?,?,NOW())
                   ON DUPLICATE KEY UPDATE value=VALUES(value), retrieved_at=NOW()")
        ->execute([$a['id'], $a['business_id'], $a['platform'], $metric, $period, $date, $value]);
}
function socialStorePost(array $a, array $p): void {
    db()->prepare("INSERT INTO social_posts (account_id,business_id,platform,external_id,posted_at,title,permalink,media_type,is_video,views,reach,likes,comments,shares,saves,retrieved_at)
                   VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,NOW())
                   ON DUPLICATE KEY UPDATE posted_at=VALUES(posted_at), title=VALUES(title), permalink=VALUES(permalink), media_type=VALUES(media_type), is_video=VALUES(is_video),
                     views=VALUES(views), reach=VALUES(reach), likes=VALUES(likes), comments=VALUES(comments), shares=VALUES(shares), saves=VALUES(saves), retrieved_at=NOW()")
        ->execute([$a['id'], $a['business_id'], $a['platform'], $p['id'], $p['posted_at'] ?? null, isset($p['title']) ? mb_substr($p['title'], 0, 300) : null,
                   $p['permalink'] ?? null, $p['media_type'] ?? null, !empty($p['is_video']) ? 1 : 0,
                   $p['views'] ?? null, $p['reach'] ?? null, $p['likes'] ?? null, $p['comments'] ?? null, $p['shares'] ?? null, $p['saves'] ?? null]);
}
function socialNullInt($v): ?int { return ($v === null || $v === '' || !is_numeric($v)) ? null : max(0, (int)$v); }

// ── Platform syncs (each returns ['stored'=>int,'unavailable'=>[], 'fatal'=>?error]) ──
function socialSyncFacebook(array $a, string $tok, int $days): array {
    $stored = 0; $unavail = []; $fatal = null;
    $today = date('Y-m-d');
    [$h, $j] = socialGraph($a['external_id'], ['fields' => 'followers_count,fan_count,name,username,link'], $tok);
    if ($e = socialError('facebook', $h, $j)) return ['stored' => 0, 'unavailable' => [], 'fatal' => $e];
    $f = $j['followers_count'] ?? $j['fan_count'] ?? null;
    if ($f !== null) { socialStoreMetric($a, 'followers', 'snapshot', $today, (float)$f); $stored++; } else $unavail[] = 'followers';
    // Daily Page metrics: our key => Graph metric name. Each requested alone so a refused metric cannot hide the others.
    $map = ['views' => 'page_media_view', 'reach' => 'page_total_media_view_unique', 'engagement' => 'page_post_engagements', 'video_views' => 'page_video_views'];
    $since = strtotime('-' . $days . ' days'); $until = strtotime('today');
    foreach ($map as $key => $gm) {
        [$h, $j] = socialGraph($a['external_id'] . '/insights', ['metric' => $gm, 'period' => 'day', 'since' => $since, 'until' => $until], $tok);
        if ($e = socialError('facebook', $h, $j)) {
            if (in_array($e['kind'], ['expired', 'revoked', 'permission', 'rate_limit', 'outage'], true)) { $fatal = $e; break; }
            $unavail[] = $key; continue;
        }
        $vals = $j['data'][0]['values'] ?? [];
        if (!$vals) { $unavail[] = $key; continue; }
        foreach ($vals as $v) {
            if (!isset($v['value']) || is_array($v['value']) || empty($v['end_time'])) continue;
            socialStoreMetric($a, $key, 'day', date('Y-m-d', strtotime($v['end_time']) - 86400), (float)$v['value']); $stored++;
        }
    }
    if (!$fatal) {
        [$h, $j] = socialGraph($a['external_id'] . '/posts', ['fields' => 'id,created_time,message,permalink_url,shares,reactions.summary(total_count).limit(0),comments.summary(total_count).limit(0),attachments{media_type}', 'limit' => 25], $tok);
        if ($e = socialError('facebook', $h, $j)) { if ($e['kind'] !== 'metric') $fatal = $e; else $unavail[] = 'posts'; }
        else foreach (($j['data'] ?? []) as $p) {
            $mt = strtolower((string)($p['attachments']['data'][0]['media_type'] ?? 'post'));
            socialStorePost($a, ['id' => $p['id'], 'posted_at' => date('Y-m-d H:i:s', strtotime($p['created_time'])), 'title' => $p['message'] ?? '', 'permalink' => $p['permalink_url'] ?? null,
                'media_type' => $mt, 'is_video' => $mt === 'video', 'likes' => socialNullInt($p['reactions']['summary']['total_count'] ?? null),
                'comments' => socialNullInt($p['comments']['summary']['total_count'] ?? null), 'shares' => socialNullInt($p['shares']['count'] ?? 0)]); $stored++;
        }
    }
    return ['stored' => $stored, 'unavailable' => array_values(array_unique($unavail)), 'fatal' => $fatal];
}

function socialSyncInstagram(array $a, string $tok, int $days): array {
    $stored = 0; $unavail = []; $fatal = null;
    [$h, $j] = socialGraph($a['external_id'], ['fields' => 'followers_count,media_count,username,name'], $tok);
    if ($e = socialError('instagram', $h, $j)) return ['stored' => 0, 'unavailable' => [], 'fatal' => $e];
    if (isset($j['followers_count'])) { socialStoreMetric($a, 'followers', 'snapshot', date('Y-m-d'), (float)$j['followers_count']); $stored++; } else $unavail[] = 'followers';
    // impressions was retired by Meta (Apr 2025) — "views" is the replacement. Insights lag up to 48h, so the window ends yesterday.
    $map = ['reach' => 'reach', 'views' => 'views', 'engaged_accounts' => 'accounts_engaged', 'engagement' => 'total_interactions',
            'likes' => 'likes', 'comments' => 'comments', 'shares' => 'shares', 'saves' => 'saves', 'profile_taps' => 'profile_links_taps'];
    $ok = $map;
    for ($d = $days; $d >= 1 && !$fatal; $d--) {
        $since = strtotime('-' . $d . ' days midnight');
        $q = ['period' => 'day', 'metric_type' => 'total_value', 'since' => $since, 'until' => $since + 86400];
        $date = date('Y-m-d', $since);
        [$h, $j] = socialGraph($a['external_id'] . '/insights', $q + ['metric' => implode(',', $ok)], $tok);
        $e = socialError('instagram', $h, $j);
        if ($e && $e['kind'] === 'metric') {                      // a metric was refused — find which, keep the rest
            foreach ($ok as $key => $gm) {
                [$h, $j] = socialGraph($a['external_id'] . '/insights', $q + ['metric' => $gm], $tok);
                $e2 = socialError('instagram', $h, $j);
                if ($e2) { if ($e2['kind'] === 'metric') { $unavail[] = $key; unset($ok[$key]); continue; } $fatal = $e2; break; }
                foreach (($j['data'] ?? []) as $m) if (isset($m['total_value']['value'])) { socialStoreMetric($a, $key, 'day', $date, (float)$m['total_value']['value']); $stored++; }
            }
            continue;
        }
        if ($e) { $fatal = $e; break; }
        $flip = array_flip($map);
        foreach (($j['data'] ?? []) as $m) {
            $key = $flip[$m['name'] ?? ''] ?? null;
            if ($key && isset($m['total_value']['value'])) { socialStoreMetric($a, $key, 'day', $date, (float)$m['total_value']['value']); $stored++; }
        }
    }
    if (!$fatal) {
        [$h, $j] = socialGraph($a['external_id'] . '/media', ['fields' => 'id,caption,media_type,media_product_type,permalink,timestamp,like_count,comments_count', 'limit' => 25], $tok);
        if ($e = socialError('instagram', $h, $j)) { if ($e['kind'] !== 'metric') $fatal = $e; }
        else foreach (array_values($j['data'] ?? []) as $i => $m) {
            $isVideo = ($m['media_type'] ?? '') === 'VIDEO' || ($m['media_product_type'] ?? '') === 'REELS';
            $post = ['id' => $m['id'], 'posted_at' => !empty($m['timestamp']) ? date('Y-m-d H:i:s', strtotime($m['timestamp'])) : null, 'title' => $m['caption'] ?? '',
                     'permalink' => $m['permalink'] ?? null, 'media_type' => strtolower((string)($m['media_product_type'] ?? $m['media_type'] ?? 'post')), 'is_video' => $isVideo,
                     'likes' => socialNullInt($m['like_count'] ?? null), 'comments' => socialNullInt($m['comments_count'] ?? null)];
            if ($i < 12) {                                          // per-post insights for the most recent posts only (API budget)
                [$h2, $j2] = socialGraph($m['id'] . '/insights', ['metric' => 'reach,views,saved,shares'], $tok);
                if (!socialError('instagram', $h2, $j2)) foreach (($j2['data'] ?? []) as $im) {
                    $v = $im['values'][0]['value'] ?? null;
                    match ($im['name'] ?? '') { 'reach' => $post['reach'] = socialNullInt($v), 'views' => $post['views'] = socialNullInt($v),
                        'saved' => $post['saves'] = socialNullInt($v), 'shares' => $post['shares'] = socialNullInt($v), default => null };
                }
            }
            socialStorePost($a, $post); $stored++;
        }
    }
    return ['stored' => $stored, 'unavailable' => array_values(array_unique($unavail)), 'fatal' => $fatal];
}

function socialTikTokRefresh(array &$a): ?array {
    $rt = socialDecrypt($a['refresh_token_enc']);
    if (!$rt) return ['kind' => 'expired', 'code' => 'no_refresh_token', 'message' => 'TikTok authorisation has expired. Please reconnect.'];
    [$h, $j] = socialHttp('POST', 'https://open.tiktokapis.com/v2/oauth/token/', ['client_key' => TIKTOK_CLIENT_KEY, 'client_secret' => TIKTOK_CLIENT_SECRET,
        'grant_type' => 'refresh_token', 'refresh_token' => $rt], ['Content-Type: application/x-www-form-urlencoded']);
    if (empty($j['access_token'])) {
        $e = socialError('tiktok', $h, $j) ?: ['kind' => 'expired', 'code' => 'refresh_failed', 'message' => 'TikTok authorisation has expired. Please reconnect.'];
        if ($e['kind'] !== 'rate_limit' && $e['kind'] !== 'outage') $e['kind'] = 'expired';
        return $e;
    }
    $exp = date('Y-m-d H:i:s', time() + (int)($j['expires_in'] ?? 86400));
    db()->prepare("UPDATE social_accounts SET access_token_enc=?, refresh_token_enc=?, token_expires_at=? WHERE id=?")
        ->execute([socialEncrypt($j['access_token']), socialEncrypt($j['refresh_token'] ?? $rt), $exp, $a['id']]);
    $a['access_token_enc'] = socialEncrypt($j['access_token']); $a['token_expires_at'] = $exp;
    return null;
}

function socialSyncTikTok(array $a, string $tok): array {
    $stored = 0; $unavail = []; $fatal = null; $today = date('Y-m-d');
    $auth = ['Authorization: Bearer ' . $tok];
    [$h, $j] = socialHttp('GET', 'https://open.tiktokapis.com/v2/user/info/', ['fields' => 'open_id,display_name,follower_count,following_count,likes_count,video_count'], $auth);
    if ($e = socialError('tiktok', $h, $j)) return ['stored' => 0, 'unavailable' => [], 'fatal' => $e];
    $u = $j['data']['user'] ?? [];
    foreach (['follower_count' => 'followers', 'following_count' => 'following', 'likes_count' => 'total_likes', 'video_count' => 'video_count'] as $f => $key) {
        if (isset($u[$f])) { socialStoreMetric($a, $key, 'snapshot', $today, (float)$u[$f]); $stored++; } else $unavail[] = $key;
    }
    $cursor = null; $viewsTotal = 0; $seen = 0;
    for ($page = 0; $page < 2; $page++) {
        $body = ['max_count' => 20] + ($cursor ? ['cursor' => $cursor] : []);
        [$h, $j] = socialHttp('POST', 'https://open.tiktokapis.com/v2/video/list/?fields=' . urlencode('id,title,create_time,share_url,view_count,like_count,comment_count,share_count,duration'),
            [], $auth + [1 => 'Content-Type: application/json'], json_encode($body));
        if ($e = socialError('tiktok', $h, $j)) { if ($e['kind'] === 'other') { $unavail[] = 'videos'; } else { $fatal = $e; } break; }
        foreach (($j['data']['videos'] ?? []) as $v) {
            socialStorePost($a, ['id' => (string)$v['id'], 'posted_at' => !empty($v['create_time']) ? date('Y-m-d H:i:s', (int)$v['create_time']) : null, 'title' => $v['title'] ?? '',
                'permalink' => $v['share_url'] ?? null, 'media_type' => 'video', 'is_video' => true, 'views' => socialNullInt($v['view_count'] ?? null),
                'likes' => socialNullInt($v['like_count'] ?? null), 'comments' => socialNullInt($v['comment_count'] ?? null), 'shares' => socialNullInt($v['share_count'] ?? null)]);
            $viewsTotal += (int)($v['view_count'] ?? 0); $seen++; $stored++;
        }
        if (empty($j['data']['has_more']) || empty($j['data']['cursor'])) break;
        $cursor = $j['data']['cursor'];
    }
    if ($seen) { socialStoreMetric($a, 'video_views_total', 'snapshot', $today, (float)$viewsTotal); $stored++; }
    $unavail[] = 'audience_insights';   // not offered by the Display API — recorded so the dashboard can say so plainly
    return ['stored' => $stored, 'unavailable' => array_values(array_unique($unavail)), 'fatal' => $fatal];
}

/**
 * Sync one account. Always logs. Returns ['status'=>success|partial|failed|rate_limited|skipped, 'message'=>..., 'stored'=>n]
 */
function socialSyncAccount(int $accountId, string $trigger = 'cron', ?int $userId = null): array {
    $pdo = db(); $started = date('Y-m-d H:i:s');
    $s = $pdo->prepare("SELECT * FROM social_accounts WHERE id=?"); $s->execute([$accountId]);
    $a = $s->fetch(PDO::FETCH_ASSOC);
    if (!$a) return ['status' => 'skipped', 'message' => 'Account not found', 'stored' => 0];
    if ($a['status'] !== 'active') return ['status' => 'skipped', 'message' => 'Account is ' . $a['status'], 'stored' => 0];
    if (!socialConfigured($a['platform'])) { socialLog($accountId, (int)$a['business_id'], $a['platform'], $trigger, $userId, 'skipped', 0, 'Platform app credentials are not configured', $started); return ['status' => 'skipped', 'message' => 'Integration not configured', 'stored' => 0]; }
    if ($a['retry_after'] && strtotime($a['retry_after']) > time() && $trigger === 'cron') return ['status' => 'skipped', 'message' => 'Waiting for retry window', 'stored' => 0];

    $pdo->prepare("UPDATE social_accounts SET last_sync_at=NOW() WHERE id=?")->execute([$accountId]);
    if ($a['platform'] === 'tiktok' && $a['token_expires_at'] && strtotime($a['token_expires_at']) < time() + 7200) {
        if ($e = socialTikTokRefresh($a)) return socialFinish($a, $trigger, $userId, $started, ['stored' => 0, 'unavailable' => [], 'fatal' => $e]);
    }
    $tok = socialDecrypt($a['access_token_enc']);
    if (!$tok) return socialFinish($a, $trigger, $userId, $started, ['stored' => 0, 'unavailable' => [], 'fatal' => ['kind' => 'expired', 'code' => 'no_token', 'message' => 'No valid authorisation stored. Please reconnect.']]);

    $first = !$a['last_success_at'];
    try {
        $r = match ($a['platform']) {
            'facebook'  => socialSyncFacebook($a, $tok, $first ? 28 : 5),
            'instagram' => socialSyncInstagram($a, $tok, $first ? 14 : 4),
            'tiktok'    => socialSyncTikTok($a, $tok),
        };
    } catch (Throwable $e) {
        $r = ['stored' => 0, 'unavailable' => [], 'fatal' => ['kind' => 'other', 'code' => 'exception', 'message' => socialScrub($e->getMessage())]];
    }
    return socialFinish($a, $trigger, $userId, $started, $r);
}

function socialFinish(array $a, string $trigger, ?int $userId, string $started, array $r): array {
    $pdo = db(); $id = (int)$a['id']; $f = $r['fatal'] ?? null;
    $un = $r['unavailable'] ? implode(',', $r['unavailable']) : null;
    if ($f) {
        $kind = $f['kind'];
        $newStatus = in_array($kind, ['expired', 'revoked'], true) ? $kind : 'active';
        $syncStatus = $kind === 'rate_limit' ? 'rate_limited' : 'failed';
        $retry = $kind === 'rate_limit' ? date('Y-m-d H:i:s', time() + 3600) : ($kind === 'outage' ? date('Y-m-d H:i:s', time() + 1800) : null);
        $pdo->prepare("UPDATE social_accounts SET status=?, sync_status=?, last_error_code=?, last_error=?, retry_after=?, unavailable_metrics=? WHERE id=?")
            ->execute([$newStatus, $syncStatus, $f['code'], $f['message'], $retry, $un, $id]);
        if ($r['stored'] > 0) $pdo->prepare("UPDATE social_accounts SET last_success_at=NOW() WHERE id=?")->execute([$id]);   // partial data did land
        socialLog($id, (int)$a['business_id'], $a['platform'], $trigger, $userId, $kind === 'rate_limit' ? 'rate_limited' : 'failed', (int)$r['stored'], '[' . $kind . '] ' . $f['message'], $started);
        return ['status' => $syncStatus, 'message' => $f['message'], 'stored' => (int)$r['stored'], 'kind' => $kind];
    }
    $partial = (bool)array_diff($r['unavailable'], ['audience_insights']);
    $pdo->prepare("UPDATE social_accounts SET sync_status=?, last_success_at=NOW(), last_error_code=NULL, last_error=NULL, retry_after=NULL, unavailable_metrics=? WHERE id=?")
        ->execute([$partial ? 'partial' : 'success', $un, $id]);
    socialLog($id, (int)$a['business_id'], $a['platform'], $trigger, $userId, $partial ? 'partial' : 'success', (int)$r['stored'],
        $partial ? 'Metrics not provided by the platform: ' . $un : 'Sync complete', $started);
    return ['status' => $partial ? 'partial' : 'success', 'message' => $partial ? 'Some metrics are not available from the platform' : 'Synced', 'stored' => (int)$r['stored']];
}

/** Cron entry: sync every active account not synced in the last ~20h (or whose retry window has opened). */
function socialSyncAll(int $max = 100): array {
    if (!socialReady()) return ['skipped' => 'tables missing'];
    $rows = db()->query("SELECT id FROM social_accounts WHERE status='active' AND (last_sync_at IS NULL OR last_sync_at < NOW() - INTERVAL 20 HOUR OR (retry_after IS NOT NULL AND retry_after < NOW()))
                         ORDER BY last_sync_at IS NULL DESC, last_sync_at ASC LIMIT " . (int)$max)->fetchAll(PDO::FETCH_COLUMN);
    $res = ['accounts' => count($rows), 'success' => 0, 'partial' => 0, 'failed' => 0, 'skipped' => 0, 'rate_limited' => 0];
    foreach ($rows as $id) { $r = socialSyncAccount((int)$id, 'cron'); $res[$r['status']] = ($res[$r['status']] ?? 0) + 1; usleep(300000); }
    return $res;
}

// ── Read side ───────────────────────────────────────────────────────────────
function socialAccountsFor(int $businessId, bool $includeDisconnected = false): array {
    $q = "SELECT id,business_id,platform,external_id,display_name,username,profile_url,status,token_expires_at,connected_at,disconnected_at,last_sync_at,last_success_at,sync_status,last_error_code,last_error,retry_after,unavailable_metrics
          FROM social_accounts WHERE business_id=?" . ($includeDisconnected ? '' : " AND status<>'disconnected'") . " ORDER BY platform, display_name";
    $s = db()->prepare($q); $s->execute([$businessId]);
    return $s->fetchAll(PDO::FETCH_ASSOC);
}

/** Is this account's data out of date (failed/expired/old)? Used to label — never hide — stale data. */
function socialIsStale(array $a): bool {
    if ($a['status'] !== 'active') return true;
    if (!$a['last_success_at']) return true;
    if (in_array($a['sync_status'], ['failed', 'rate_limited'], true)) return true;
    return strtotime($a['last_success_at']) < time() - SOCIAL_STALE_HOURS * 3600;
}

function socialStatusLabel(array $a): array {
    return match (true) {
        $a['status'] === 'expired'      => ['Authorisation expired', '#b45309', 'Reconnect this account to resume updates.'],
        $a['status'] === 'revoked'      => ['Permission revoked', '#b91c1c', 'Access was removed on the platform. Reconnect to resume updates.'],
        $a['status'] === 'disconnected' => ['Disconnected', '#6b7280', 'Not syncing.'],
        $a['sync_status'] === 'rate_limited' => ['Rate limited', '#b45309', 'The platform asked us to slow down. We will retry automatically.'],
        $a['sync_status'] === 'failed'  => ['Sync failed', '#b91c1c', $a['last_error'] ?: 'The last synchronisation failed.'],
        $a['sync_status'] === 'pending' => ['Waiting for first sync', '#6b7280', 'The first synchronisation has not run yet.'],
        $a['sync_status'] === 'partial' => ['Connected — some metrics unavailable', '#047857', 'Some metrics are not provided by the platform for this account.'],
        default                         => ['Connected', '#047857', ''],
    };
}

/** @return array<string,float> date => value for one metric */
function socialSeries(int $businessId, int $accountId, string $metric, string $from, string $to, string $period = 'day'): array {
    $s = db()->prepare("SELECT metric_date, value FROM social_metrics WHERE business_id=? AND account_id=? AND metric=? AND period=? AND metric_date BETWEEN ? AND ? ORDER BY metric_date");
    $s->execute([$businessId, $accountId, $metric, $period, $from, $to]);
    $o = []; foreach ($s as $r) $o[$r['metric_date']] = (float)$r['value'];
    return $o;
}

function socialTopPosts(int $accountId, int $limit = 6): array {
    $s = db()->prepare("SELECT * FROM social_posts WHERE account_id=? ORDER BY COALESCE(views,0)+COALESCE(likes,0)+COALESCE(comments,0)*2+COALESCE(shares,0)*3+COALESCE(saves,0)*2 DESC, posted_at DESC LIMIT " . (int)$limit);
    $s->execute([$accountId]);
    return $s->fetchAll(PDO::FETCH_ASSOC);
}

function socialLogFor(?int $businessId, int $limit = 25): array {
    $q = "SELECT l.*, a.display_name FROM social_sync_log l LEFT JOIN social_accounts a ON a.id=l.account_id" . ($businessId ? " WHERE l.business_id=" . (int)$businessId : '') . " ORDER BY l.id DESC LIMIT " . (int)$limit;
    return db()->query($q)->fetchAll(PDO::FETCH_ASSOC);
}

/** Manual refresh allowed? admins always; owners at most every 10 minutes per account. */
function socialCanRefresh(array $a, array $u): array {
    $isAdmin = in_array($u['role'] ?? '', ['admin', 'operations_admin'], true);
    if ($a['status'] !== 'active') return [false, 'Reconnect the account first.'];
    if (!$isAdmin && $a['last_sync_at'] && strtotime($a['last_sync_at']) > time() - 600) return [false, 'Refreshed recently — please wait a few minutes.'];
    return [true, ''];
}
