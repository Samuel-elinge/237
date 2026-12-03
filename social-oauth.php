<?php
/**
 * social-oauth.php — OAuth start, callback and account picker (Phase 4).
 * The redirect URI registered with Meta / TikTok is exactly:  https://237biz.net/social-oauth.php
 *   POST action=start   (platform, listing_id, csrf)  → redirect to the platform's consent screen
 *   GET  ?code&state    → callback: exchange code, then connect (TikTok) or show the Page / Instagram picker (Meta)
 *   POST action=pick    (choice[], csrf)              → save the chosen accounts
 * Only read permissions are requested. Passwords are never seen or stored.
 */
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/analytics.php';
require_once __DIR__ . '/includes/social.php';
requireLogin();
$u = currentUser();
$back = SITE_URL . '/social-accounts';

if (!socialReady()) { flash('error', 'Social integrations are not set up yet.'); redirect($back); }

$platforms = socialPlatforms();

// ── 1. Start ────────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'start') {
    verifyCsrf();
    $platform = (string)($_POST['platform'] ?? '');
    $bid = (int)($_POST['listing_id'] ?? 0);
    if (!isset($platforms[$platform]) || !$bid || !analyticsCanViewBusiness($bid)) { flash('error', 'You cannot connect an account for that business.'); redirect($back); }
    if (!socialConfigured($platform)) { flash('error', $platforms[$platform]['label'] . ' integration is not enabled yet.'); redirect($back . '?listing_id=' . $bid); }
    $authPlatform = $platform === 'tiktok' ? 'tiktok' : $platform;   // Facebook and Instagram share one Facebook Login consent
    redirect(socialStartAuth($authPlatform, $bid, (int)$u['id']));
}

// ── 3. Save chosen accounts ─────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'pick') {
    verifyCsrf();
    $pick = $_SESSION['social_pick'] ?? null;
    unset($_SESSION['social_pick']);
    if (!$pick || time() - (int)$pick['ts'] > 900 || (int)$pick['user_id'] !== (int)$u['id'] || !analyticsCanViewBusiness((int)$pick['business_id'])) {
        flash('error', 'That connection request expired. Please try again.'); redirect($back);
    }
    $n = 0; $bid = (int)$pick['business_id'];
    foreach ((array)($_POST['choice'] ?? []) as $i) {
        $i = (int)$i;
        if (!isset($pick['candidates'][$i])) continue;
        $c = $pick['candidates'][$i];
        if (($pick['platform'] ?? '') === 'instagram' && $c['platform'] !== 'instagram') continue;
        try { $id = socialSaveAccount($bid, $c, (int)$u['id']); socialSyncAccount($id, 'connect', (int)$u['id']); $n++; }
        catch (Throwable $e) { flash('error', 'Could not save ' . $c['name'] . ': ' . socialScrub($e->getMessage())); }
    }
    if ($n) flash('success', $n . ' account' . ($n > 1 ? 's' : '') . ' connected. Initial data has been requested — some metrics can take up to 48 hours to appear.');
    else flash('error', 'No account was selected.');
    redirect($back . '?listing_id=' . $bid);
}

// ── 2. Callback ─────────────────────────────────────────────────────────────
$state = (string)($_GET['state'] ?? '');
if ($state === '' ) redirect($back);
$s = socialTakeState($state);
if (!$s || (int)$s['user_id'] !== (int)$u['id'] || !analyticsCanViewBusiness((int)$s['business_id'])) {
    flash('error', 'The connection request could not be verified. Please start again.'); redirect($back);
}
$bid = (int)$s['business_id'];
if (!empty($_GET['error']) || empty($_GET['code'])) {
    socialLog(null, $bid, $s['platform'], 'connect', (int)$u['id'], 'failed', 0, 'Authorisation declined or cancelled');
    flash('error', 'Authorisation was cancelled — nothing was connected.'); redirect($back . '?listing_id=' . $bid);
}
$x = socialExchange($s['platform'], (string)$_GET['code']);
if (!$x['ok']) {
    socialLog(null, $bid, $s['platform'], 'connect', (int)$u['id'], 'failed', 0, $x['error']);
    flash('error', 'Could not complete the connection: ' . $x['error']); redirect($back . '?listing_id=' . $bid);
}
$cands = $x['candidates'];
if ($s['platform'] === 'tiktok') {
    $c = $cands[0];
    $id = socialSaveAccount($bid, $c, (int)$u['id']);
    $r = socialSyncAccount($id, 'connect', (int)$u['id']);
    flash($r['status'] === 'failed' ? 'error' : 'success', 'TikTok account "' . $c['name'] . '" connected.' . ($r['status'] === 'failed' ? ' First sync failed: ' . $r['message'] : ''));
    redirect($back . '?listing_id=' . $bid);
}
if (!$cands) {
    flash('error', 'No Facebook Pages with analytics access were found for that login. You need to be able to analyse the Page (admin, editor or analyst role).'); redirect($back . '?listing_id=' . $bid);
}
$_SESSION['social_pick'] = ['candidates' => $cands, 'business_id' => $bid, 'user_id' => (int)$u['id'], 'ts' => time(), 'platform' => $s['platform']];

$bs = db()->prepare("SELECT title FROM listings WHERE id=?"); $bs->execute([$bid]);
$bizName = (string)$bs->fetchColumn();
$pageTitle = 'Choose accounts — 237Biz';
require_once __DIR__ . '/includes/header.php';
?>
<section class="page-section"><div class="container" style="max-width:640px;">
  <h1 style="font-family:'Fraunces',serif;font-size:1.6rem;"><?= t('Choose accounts to connect', 'Choisissez les comptes à connecter') ?></h1>
  <p style="color:var(--muted);font-size:.9rem;"><?= t('These will be linked to', 'Ils seront liés à') ?> <b><?= e($bizName) ?></b>. <?= t('We only read performance information; we can never post or message on your behalf.', 'Nous lisons uniquement les statistiques ; nous ne pouvons jamais publier ou écrire en votre nom.') ?></p>
  <form method="POST" class="listing-widget">
    <input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="action" value="pick">
    <?php foreach ($cands as $i => $c):
        if ($s['platform'] === 'instagram' && $c['platform'] !== 'instagram') continue;
        $p = $platforms[$c['platform']]; ?>
      <label style="display:flex;gap:.7rem;align-items:center;padding:.6rem 0;border-bottom:1px solid var(--border);cursor:pointer;">
        <input type="checkbox" name="choice[]" value="<?= (int)$i ?>" <?= count($cands) === 1 ? 'checked' : '' ?> style="width:1.1rem;height:1.1rem;">
        <span style="font-size:1.3rem;"><?= $p['icon'] ?></span>
        <span style="min-width:0;"><b><?= e($c['name']) ?></b><br><span style="font-size:.78rem;color:var(--muted);"><?= e($p['label']) ?><?= $c['username'] ? ' · @' . e($c['username']) : '' ?></span></span>
      </label>
    <?php endforeach; ?>
    <div style="display:flex;gap:.6rem;margin-top:1rem;flex-wrap:wrap;">
      <button class="btn btn-primary" type="submit"><?= t('Connect selected', 'Connecter la sélection') ?></button>
      <a class="btn btn-outline" href="<?= e($back . '?listing_id=' . $bid) ?>"><?= t('Cancel', 'Annuler') ?></a>
    </div>
  </form>
</div></section>
<?php require_once __DIR__ . '/includes/footer.php';
