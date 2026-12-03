<?php
/**
 * web-oauth.php — Google OAuth start, callback, and GA4 / Search Console property selection (Phase 5).
 * Redirect URI registered with Google Cloud:  https://237biz.net/web-oauth.php
 *   POST action=start  (listing_id, domain, csrf)  → Google consent (read-only scopes)
 *   GET  ?code&state   → callback: list properties the person can read, show only those that match the business domain
 *   POST action=pick   (ga4, gsc, csrf)            → confirm and save
 */
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/analytics.php';
require_once __DIR__ . '/includes/website-analytics.php';
requireLogin();
$u = currentUser();
$back = SITE_URL . '/website-analytics';
if (!webReady()) { flash('error', 'Website analytics is not set up yet.'); redirect($back); }

// ── 1. Start ────────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'start') {
    verifyCsrf();
    $bid = (int)($_POST['listing_id'] ?? 0);
    if (!$bid || !analyticsCanViewBusiness($bid)) { flash('error', 'You cannot connect analytics for that business.'); redirect($back); }
    $domain = webNormaliseDomain((string)($_POST['domain'] ?? ''));
    if (!$domain) { flash('error', 'Please enter your website domain, for example mybusiness.com.'); redirect($back . '?listing_id=' . $bid); }
    if (!webConfigured()) { flash('error', 'Google connection is not enabled yet.'); redirect($back . '?listing_id=' . $bid); }
    redirect(webStartAuth($bid, $domain, (int)$u['id']));
}

// ── 3. Confirm & save ───────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'pick') {
    verifyCsrf();
    $p = $_SESSION['web_pick'] ?? null; unset($_SESSION['web_pick']);
    if (!$p || time() - (int)$p['ts'] > 900 || (int)$p['user_id'] !== (int)$u['id'] || !analyticsCanViewBusiness((int)$p['business_id'])) { flash('error', 'That connection request expired. Please try again.'); redirect($back); }
    $bid = (int)$p['business_id'];
    $ga4 = null; $gsc = null;
    if (($_POST['ga4'] ?? '') !== '') foreach ($p['ga4'] as $x) if ($x['id'] === (string)$_POST['ga4'] && $x['match']) $ga4 = $x;              // only verified, matching properties
    if (($_POST['gsc'] ?? '') !== '') foreach ($p['gsc'] as $x) if ($x['url'] === (string)$_POST['gsc'] && $x['match']) $gsc = $x['url'];
    if (!$ga4 && !$gsc) { flash('error', 'Choose a Google Analytics property or Search Console site that belongs to ' . $p['domain'] . '.'); redirect($back . '?listing_id=' . $bid); }
    if (empty($p['tokens']['refresh_token'])) { flash('error', 'Google did not grant long-term access. Please try again and accept all requested permissions.'); redirect($back . '?listing_id=' . $bid); }
    $id = webSaveAccount($bid, $p['domain'], $p['tokens'], $p['email'], $ga4, $gsc, (int)$u['id']);
    $r = webSyncAccount($id, 'connect', (int)$u['id']);
    flash($r['status'] === 'failed' ? 'error' : 'success', 'Connected. ' . ($r['status'] === 'failed' ? 'The first sync failed: ' . $r['message'] : 'Initial data is loading — Search Console figures can lag by a couple of days.'));
    redirect($back . '?listing_id=' . $bid);
}

// ── 2. Callback ─────────────────────────────────────────────────────────────
$state = (string)($_GET['state'] ?? '');
if ($state === '') redirect($back);
$s = webTakeState($state);
if (!$s || (int)$s['user_id'] !== (int)$u['id'] || !analyticsCanViewBusiness((int)$s['business_id'])) { flash('error', 'The connection request could not be verified. Please start again.'); redirect($back); }
$bid = (int)$s['business_id']; $domain = $s['domain'];
if (!empty($_GET['error']) || empty($_GET['code'])) { webLog(null, $bid, 'connect', (int)$u['id'], 'failed', 0, 'Authorisation declined or cancelled'); flash('error', 'Authorisation was cancelled — nothing was connected.'); redirect($back . '?listing_id=' . $bid); }
$x = webExchange((string)$_GET['code']);
if (!$x['ok']) { webLog(null, $bid, 'connect', (int)$u['id'], 'failed', 0, $x['error']); flash('error', 'Could not complete the connection: ' . $x['error']); redirect($back . '?listing_id=' . $bid); }
$tok = $x['tokens'];
if (empty($tok['has_ga4']) && empty($tok['has_gsc'])) { flash('error', 'No analytics permissions were granted. Please try again and tick the permissions for Google Analytics and Search Console.'); redirect($back . '?listing_id=' . $bid); }
$ga4 = !empty($tok['has_ga4']) ? webListProperties($tok['access_token'], $domain) : ['error' => null, 'items' => []];
$gsc = !empty($tok['has_gsc']) ? webListSites($tok['access_token'], $domain) : ['error' => null, 'items' => []];
$_SESSION['web_pick'] = ['tokens' => $tok, 'email' => $x['email'], 'business_id' => $bid, 'domain' => $domain, 'user_id' => (int)$u['id'], 'ts' => time(), 'ga4' => $ga4['items'], 'gsc' => $gsc['items']];
$anyMatch = (bool)array_filter($ga4['items'], fn($i) => $i['match']) || (bool)array_filter($gsc['items'], fn($i) => $i['match']);

$pageTitle = 'Confirm website connection — 237Biz';
require_once __DIR__ . '/includes/header.php';
?>
<section class="page-section"><div class="container" style="max-width:700px;">
  <h1 style="font-family:'Fraunces',serif;font-size:1.6rem;"><?= t('Confirm your website connection', 'Confirmez la connexion de votre site') ?></h1>
  <p style="color:var(--muted);font-size:.9rem;"><?= t('Google account', 'Compte Google') ?>: <b><?= e($x['email'] ?? '—') ?></b> · <?= t('Website', 'Site web') ?>: <b><?= e($domain) ?></b>.
    <?= t('Only properties that belong to this website can be connected. We only read statistics.', 'Seules les propriétés de ce site peuvent être connectées. Nous lisons uniquement les statistiques.') ?></p>
  <?php foreach ([$ga4, $gsc] as $r) if ($r['error']): ?><div class="flash flash-error"><?= e($r['error']['message']) ?></div><?php endif; ?>
  <form method="POST" class="listing-widget">
    <input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="action" value="pick">
    <h3 style="font-size:1rem;margin-bottom:.4rem;">Google Analytics 4</h3>
    <?php if (empty($tok['has_ga4'])): ?><p class="sa-meta" style="font-size:.82rem;color:var(--muted);"><?= t('Analytics permission was not granted.', 'La permission Analytics n\'a pas été accordée.') ?></p>
    <?php elseif (!$ga4['items']): ?><p style="font-size:.85rem;color:var(--muted);"><?= t('No Google Analytics properties found for this Google account.', 'Aucune propriété Google Analytics trouvée.') ?></p>
    <?php else: ?>
      <label style="display:flex;gap:.6rem;padding:.35rem 0;"><input type="radio" name="ga4" value="" checked> <span style="font-size:.88rem;"><?= t('Do not connect Google Analytics', 'Ne pas connecter Google Analytics') ?></span></label>
      <?php foreach ($ga4['items'] as $i): $ok = (bool)$i['match']; ?>
        <label style="display:flex;gap:.6rem;padding:.4rem 0;border-top:1px solid var(--border);<?= $ok ? '' : 'opacity:.55;' ?>"><input type="radio" name="ga4" value="<?= e($i['id']) ?>" <?= $ok ? '' : 'disabled' ?>>
          <span style="min-width:0;font-size:.88rem;"><b><?= e($i['name']) ?></b> <span style="color:var(--muted);">(<?= e($i['account']) ?> · <?= e($i['id']) ?>)</span><br>
          <span style="font-size:.75rem;color:<?= $ok ? '#047857' : '#b45309' ?>;"><?= $ok ? '✓ ' . t('Website stream matches', 'Flux web correspondant') . ' ' . e($domain) : ($i['hosts'] ? t('Streams for: ', 'Flux pour : ') . e(implode(', ', $i['hosts'])) . ' — ' . t('does not match', 'ne correspond pas') : t('No web data stream', 'Aucun flux web')) ?></span></span></label>
      <?php endforeach; endif; ?>

    <h3 style="font-size:1rem;margin:1rem 0 .4rem;">Google Search Console</h3>
    <?php if (empty($tok['has_gsc'])): ?><p style="font-size:.82rem;color:var(--muted);"><?= t('Search Console permission was not granted.', 'La permission Search Console n\'a pas été accordée.') ?></p>
    <?php elseif (!$gsc['items']): ?><p style="font-size:.85rem;color:var(--muted);"><?= t('No verified Search Console sites found for this Google account.', 'Aucun site vérifié trouvé.') ?></p>
    <?php else: ?>
      <label style="display:flex;gap:.6rem;padding:.35rem 0;"><input type="radio" name="gsc" value="" checked> <span style="font-size:.88rem;"><?= t('Do not connect Search Console', 'Ne pas connecter Search Console') ?></span></label>
      <?php foreach ($gsc['items'] as $i): $ok = (bool)$i['match']; ?>
        <label style="display:flex;gap:.6rem;padding:.4rem 0;border-top:1px solid var(--border);<?= $ok ? '' : 'opacity:.55;' ?>"><input type="radio" name="gsc" value="<?= e($i['url']) ?>" <?= $ok ? '' : 'disabled' ?>>
          <span style="min-width:0;font-size:.88rem;word-break:break-all;"><b><?= e($i['url']) ?></b><br><span style="font-size:.75rem;color:<?= $ok ? '#047857' : '#b45309' ?>;"><?= $ok ? '✓ ' . t('Matches', 'Correspond à') . ' ' . e($domain) : t('Does not match', 'Ne correspond pas à') . ' ' . e($domain) ?></span></span></label>
      <?php endforeach; endif; ?>

    <?php if (!$anyMatch): ?><div class="flash flash-error" style="margin-top:1rem;"><?= t('None of the properties in this Google account belong to ' . e($domain) . '. Try again with the Google account that manages that website.', 'Aucune propriété de ce compte ne correspond à ' . e($domain) . '. Réessayez avec le compte Google qui gère ce site.') ?></div><?php endif; ?>
    <div style="display:flex;gap:.6rem;margin-top:1rem;flex-wrap:wrap;">
      <?php if ($anyMatch): ?><button class="btn btn-primary" type="submit"><?= t('Confirm connection', 'Confirmer la connexion') ?></button><?php endif; ?>
      <a class="btn btn-outline" href="<?= e($back . '?listing_id=' . $bid) ?>"><?= t('Cancel', 'Annuler') ?></a>
    </div>
  </form>
</div></section>
<?php require_once __DIR__ . '/includes/footer.php';
