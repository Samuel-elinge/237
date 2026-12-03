<?php
/**
 * social-accounts.php — Social Accounts (Phase 4): connect, view status, refresh, disconnect, reconnect.
 * URL: /social-accounts  (?listing_id=N)
 */
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/analytics.php';
require_once __DIR__ . '/includes/social.php';
requireLogin();
$u = currentUser();
$isAdmin = in_array($u['role'] ?? '', ['admin', 'operations_admin'], true);

if ($isAdmin) {
    $myListings = db()->query("SELECT id,title FROM listings WHERE status='approved' ORDER BY title LIMIT 800")->fetchAll(PDO::FETCH_ASSOC);
} else {
    $st = db()->prepare("SELECT id,title FROM listings WHERE user_id=? AND status='approved' ORDER BY featured DESC, title"); $st->execute([$u['id']]);
    $myListings = $st->fetchAll(PDO::FETCH_ASSOC);
}
$lid = (int)($_GET['listing_id'] ?? ($myListings[0]['id'] ?? 0));
$l = null; foreach ($myListings as $ml) if ((int)$ml['id'] === $lid) { $l = $ml; break; }
if ($l && !analyticsCanViewBusiness($lid)) $l = null;
$ready = socialReady();
$platforms = socialPlatforms();
$self = SITE_URL . '/social-accounts?listing_id=' . $lid;

if ($ready && $l && $_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $act = $_POST['action'] ?? ''; $aid = (int)($_POST['account_id'] ?? 0);
    $acc = null; foreach (socialAccountsFor($lid) as $x) if ((int)$x['id'] === $aid) $acc = $x;
    if ($act === 'disconnect' && $acc) {
        socialDisconnect($aid, (int)$u['id']);
        flash('success', e($acc['display_name']) . ' disconnected. Access has been removed; previously collected figures are kept for comparison.');
    } elseif ($act === 'refresh' && $acc) {
        [$okR, $why] = socialCanRefresh($acc, $u);
        if (!$okR) flash('error', $why);
        else { $r = socialSyncAccount($aid, 'manual', (int)$u['id']); flash(in_array($r['status'], ['success', 'partial'], true) ? 'success' : 'error', 'Refresh ' . $r['status'] . ': ' . $r['message']); }
    }
    redirect($self);
}

$accounts = ($ready && $l) ? socialAccountsFor($lid) : [];
$log = ($ready && $l) ? socialLogFor($lid, 12) : [];
$pageTitle = t('Social Accounts', 'Comptes sociaux') . ' — 237Biz';
require_once __DIR__ . '/includes/header.php';
?>
<style>
.sa-wrap{max-width:980px;margin:0 auto}
.sa-card{background:var(--card);border:1px solid var(--border);border-radius:12px;padding:1rem 1.1rem;margin-bottom:.8rem;min-width:0}
.sa-chip{display:inline-block;font-size:.72rem;font-weight:700;padding:.15rem .55rem;border-radius:99px;color:#fff}
.sa-row{display:flex;gap:.6rem;flex-wrap:wrap;align-items:center}
.sa-meta{font-size:.78rem;color:var(--muted);margin-top:.35rem;line-height:1.5}
.sa-btns{display:flex;gap:.4rem;flex-wrap:wrap;margin-left:auto}
.sa-btns form{margin:0}
.sa-connect{display:grid;grid-template-columns:repeat(auto-fill,minmax(230px,1fr));gap:.7rem}
</style>
<section class="page-section"><div class="container sa-wrap">
  <h1 style="font-family:'Fraunces',serif;font-weight:900;font-size:1.8rem;">🔗 <?= t('Social Accounts', 'Comptes sociaux') ?></h1>
  <p style="color:var(--muted);font-size:.88rem;margin:.2rem 0 1rem;"><?= t('Connect your Facebook Page, Instagram professional account and TikTok account so 237Biz can show how your social media performs. We use each platform\'s official sign-in, only read statistics, and never see or store your passwords.', 'Connectez votre Page Facebook, votre compte professionnel Instagram et votre compte TikTok pour suivre vos performances. Nous utilisons la connexion officielle de chaque plateforme, nous lisons uniquement les statistiques et ne voyons jamais vos mots de passe.') ?></p>

<?php if (!$ready): ?>
  <div class="listing-widget" style="border-color:#f59e0b;"><p style="font-size:.9rem;"><?= t('Social integrations are being set up. Please check back soon.', 'Les intégrations sociales sont en cours de configuration.') ?></p></div>
<?php elseif (!$l): ?>
  <div class="listing-widget"><p><?= t('You need an approved business listing to connect social accounts.', 'Vous avez besoin d\'une fiche approuvée pour connecter des comptes sociaux.') ?></p></div>
<?php else: ?>
  <?php if (count($myListings) > 1): ?>
  <form method="GET" style="margin-bottom:1rem;"><label style="font-size:.78rem;color:var(--muted);display:block;"><?= t('Business', 'Entreprise') ?></label>
    <select name="listing_id" onchange="this.form.submit()" style="max-width:100%;"><?php foreach ($myListings as $ml): ?><option value="<?= (int)$ml['id'] ?>" <?= (int)$ml['id'] === $lid ? 'selected' : '' ?>><?= e($ml['title']) ?></option><?php endforeach; ?></select></form>
  <?php endif; ?>

  <h2 style="font-size:1.1rem;margin:1rem 0 .5rem;"><?= t('Connected accounts', 'Comptes connectés') ?> — <?= e($l['title']) ?></h2>
  <?php if (!$accounts): ?><div class="sa-card" style="color:var(--muted);font-size:.9rem;"><?= t('No accounts connected yet.', 'Aucun compte connecté pour le moment.') ?></div><?php endif; ?>
  <?php foreach ($accounts as $a): $p = $platforms[$a['platform']] ?? ['label' => $a['platform'], 'color' => '#666', 'icon' => '🔗'];
        [$lbl, $col, $hint] = socialStatusLabel($a); $stale = socialIsStale($a); [$canRef, $refWhy] = socialCanRefresh($a, $u); ?>
    <div class="sa-card">
      <div class="sa-row">
        <span style="font-size:1.5rem;"><?= $p['icon'] ?></span>
        <div style="min-width:0;"><b><?= e($a['display_name']) ?></b><?= $a['username'] ? ' <span style="color:var(--muted);font-size:.8rem;">@' . e($a['username']) . '</span>' : '' ?><br>
          <span style="font-size:.76rem;color:var(--muted);"><?= e($p['label']) ?></span></div>
        <span class="sa-chip" style="background:<?= e($col) ?>;"><?= e($lbl) ?></span>
        <div class="sa-btns">
          <?php if (in_array($a['status'], ['expired', 'revoked'], true) || ($a['status'] === 'active' && $a['sync_status'] === 'failed' && in_array($a['last_error_code'], ['no_token', 'no_refresh_token'], true))): ?>
            <form method="POST" action="<?= SITE_URL ?>/social-oauth.php"><input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="action" value="start"><input type="hidden" name="platform" value="<?= e($a['platform']) ?>"><input type="hidden" name="listing_id" value="<?= $lid ?>">
              <button class="btn btn-primary btn-sm" type="submit"><?= t('Reconnect', 'Reconnecter') ?></button></form>
          <?php elseif ($a['status'] === 'active'): ?>
            <form method="POST"><input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="action" value="refresh"><input type="hidden" name="account_id" value="<?= (int)$a['id'] ?>">
              <button class="btn btn-outline btn-sm" type="submit" <?= $canRef ? '' : 'disabled title="' . e($refWhy) . '"' ?>><?= t('Refresh now', 'Actualiser') ?></button></form>
          <?php endif; ?>
          <form method="POST" onsubmit="return confirm('<?= e(t('Disconnect this account? We will stop collecting data and delete our access. Past figures are kept.', 'Déconnecter ce compte ? Nous cesserons de collecter des données. Les chiffres passés sont conservés.')) ?>');">
            <input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="action" value="disconnect"><input type="hidden" name="account_id" value="<?= (int)$a['id'] ?>">
            <button class="btn btn-outline btn-sm" type="submit"><?= t('Disconnect', 'Déconnecter') ?></button></form>
        </div>
      </div>
      <div class="sa-meta">
        <?= t('Last successful update', 'Dernière mise à jour réussie') ?>: <b><?= $a['last_success_at'] ? e(date('j M Y, H:i', strtotime($a['last_success_at']))) : t('never', 'jamais') ?></b>
        · <?= t('Last attempt', 'Dernière tentative') ?>: <?= $a['last_sync_at'] ? e(date('j M Y, H:i', strtotime($a['last_sync_at']))) : '—' ?>
        <?php if ($hint): ?><br><span style="color:<?= e($col) ?>;"><?= e($hint) ?></span><?php endif; ?>
        <?php if ($stale && $a['last_success_at']): ?><br><b style="color:#b45309;"><?= t('Figures shown for this account may be out of date.', 'Les chiffres de ce compte peuvent être obsolètes.') ?></b><?php endif; ?>
        <?php if ($a['unavailable_metrics']): ?><br><?= t('Not provided by the platform:', 'Non fournis par la plateforme :') ?> <?= e(str_replace('_', ' ', $a['unavailable_metrics'])) ?><?php endif; ?>
      </div>
    </div>
  <?php endforeach; ?>

  <h2 style="font-size:1.1rem;margin:1.4rem 0 .5rem;"><?= t('Connect an account', 'Connecter un compte') ?></h2>
  <div class="sa-connect">
  <?php foreach ($platforms as $k => $p): $cfg = socialConfigured($k); ?>
    <div class="sa-card" style="margin:0;">
      <div style="font-size:1.4rem;"><?= $p['icon'] ?></div><b><?= e($p['label']) ?></b>
      <p class="sa-meta" style="min-height:3.2em;"><?= match ($k) {
          'facebook'  => t('A Facebook Page you can analyse (admin, editor or analyst role).', 'Une Page Facebook que vous pouvez analyser.'),
          'instagram' => t('An Instagram professional account linked to a Facebook Page.', 'Un compte professionnel Instagram lié à une Page Facebook.'),
          default     => t('Follower, video and engagement figures. TikTok does not share audience insights with apps like this one.', 'Abonnés, vidéos et engagement. TikTok ne partage pas les données d\'audience.') } ?></p>
      <?php if ($cfg): ?>
        <form method="POST" action="<?= SITE_URL ?>/social-oauth.php"><input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="action" value="start"><input type="hidden" name="platform" value="<?= e($k) ?>"><input type="hidden" name="listing_id" value="<?= $lid ?>">
          <button class="btn btn-primary btn-sm" type="submit"><?= t('Connect', 'Connecter') ?> <?= e($p['label']) ?></button></form>
      <?php else: ?>
        <button class="btn btn-outline btn-sm" disabled><?= t('Coming soon', 'Bientôt disponible') ?></button>
      <?php endif; ?>
    </div>
  <?php endforeach; ?>
  </div>

  <p style="margin:1.4rem 0 .4rem;"><a class="btn btn-outline btn-sm" href="<?= SITE_URL ?>/social-performance?listing_id=<?= $lid ?>">📊 <?= t('View social performance', 'Voir les performances sociales') ?></a></p>

  <?php if ($log): ?>
  <h2 style="font-size:1.1rem;margin:1.4rem 0 .5rem;"><?= t('Synchronisation history', 'Historique de synchronisation') ?></h2>
  <div class="sa-card" style="overflow-x:auto;"><table class="data-table" style="min-width:520px;"><thead><tr><th><?= t('When', 'Quand') ?></th><th><?= t('Account', 'Compte') ?></th><th><?= t('Result', 'Résultat') ?></th><th><?= t('Note', 'Note') ?></th></tr></thead><tbody>
    <?php foreach ($log as $r): ?><tr><td style="white-space:nowrap;font-size:.8rem;"><?= e(date('j M, H:i', strtotime($r['started_at']))) ?></td><td style="font-size:.8rem;"><?= e($r['display_name'] ?: ucfirst((string)$r['platform'])) ?></td>
      <td style="font-size:.8rem;"><?= e(str_replace('_', ' ', $r['status'])) ?> <span style="color:var(--muted);">(<?= e($r['trigger_type']) ?>)</span></td><td style="font-size:.78rem;color:var(--muted);"><?= e($r['message'] ?? '') ?></td></tr><?php endforeach; ?>
  </tbody></table></div>
  <?php endif; ?>
<?php endif; ?>
</div></section>
<?php require_once __DIR__ . '/includes/footer.php';
