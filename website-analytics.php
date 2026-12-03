<?php
/**
 * website-analytics.php — connect / manage Google Analytics 4 + Search Console for a business (Phase 5).
 * URL: /website-analytics  (?listing_id=N)
 */
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/analytics.php';
require_once __DIR__ . '/includes/website-analytics.php';
requireLogin();
$u = currentUser();
$isAdmin = in_array($u['role'] ?? '', ['admin', 'operations_admin'], true);

if ($isAdmin) $myListings = db()->query("SELECT id,title,website FROM listings WHERE status='approved' ORDER BY title LIMIT 800")->fetchAll(PDO::FETCH_ASSOC);
else { $st = db()->prepare("SELECT id,title,website FROM listings WHERE user_id=? AND status='approved' ORDER BY featured DESC, title"); $st->execute([$u['id']]); $myListings = $st->fetchAll(PDO::FETCH_ASSOC); }
$lid = (int)($_GET['listing_id'] ?? ($myListings[0]['id'] ?? 0));
$l = null; foreach ($myListings as $ml) if ((int)$ml['id'] === $lid) { $l = $ml; break; }
if ($l && !analyticsCanViewBusiness($lid)) $l = null;
$ready = webReady();
$self = SITE_URL . '/website-analytics?listing_id=' . $lid;
$acc = ($ready && $l) ? webAccountFor($lid) : null;

if ($ready && $l && $acc && $_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $act = $_POST['action'] ?? '';
    if ($act === 'disconnect') { webDisconnect((int)$acc['id'], (int)$u['id']); flash('success', 'Google disconnected. Access has been revoked; previously collected figures are kept.'); }
    elseif ($act === 'refresh') {
        if (!$isAdmin && $acc['last_sync_at'] && strtotime($acc['last_sync_at']) > time() - 600) flash('error', 'Refreshed recently — please wait a few minutes.');
        elseif ($acc['status'] !== 'active') flash('error', 'Reconnect Google first.');
        else { $r = webSyncAccount((int)$acc['id'], 'manual', (int)$u['id']); flash(in_array($r['status'], ['success', 'partial'], true) ? 'success' : 'error', 'Refresh ' . $r['status'] . ': ' . $r['message']); }
    }
    redirect($self);
}
$log = ($ready && $l && $acc) ? webLogFor($lid, 10) : [];
$prefill = $acc['domain'] ?? (webNormaliseDomain((string)($l['website'] ?? '')) ?: '');
$pageTitle = t('Website Analytics', 'Analytique du site') . ' — 237Biz';
require_once __DIR__ . '/includes/header.php';
?>
<style>
.wa-wrap{max-width:900px;margin:0 auto}.wa-card{background:var(--card);border:1px solid var(--border);border-radius:12px;padding:1rem 1.1rem;margin-bottom:.8rem;min-width:0}
.wa-chip{display:inline-block;font-size:.72rem;font-weight:700;padding:.15rem .55rem;border-radius:99px;color:#fff}.wa-meta{font-size:.78rem;color:var(--muted);margin-top:.35rem;line-height:1.55}
.wa-row{display:flex;gap:.6rem;flex-wrap:wrap;align-items:center}.wa-btns{display:flex;gap:.4rem;flex-wrap:wrap;margin-left:auto}.wa-btns form{margin:0}
</style>
<section class="page-section"><div class="container wa-wrap">
  <h1 style="font-family:'Fraunces',serif;font-weight:900;font-size:1.8rem;">🌐 <?= t('Website Analytics', 'Analytique du site web') ?></h1>
  <p style="color:var(--muted);font-size:.88rem;margin:.2rem 0 1rem;"><?= t('Connect your own website\'s Google Analytics 4 and Google Search Console to see how your marketing brings visitors and enquiries to your site. You sign in with Google and approve read-only access — we never see your password and can never change your analytics. A website address alone is not enough: you must authorise access.', 'Connectez Google Analytics 4 et Search Console de votre site pour voir comment votre marketing génère des visites et des demandes. Vous vous connectez avec Google et autorisez un accès en lecture seule — nous ne voyons jamais votre mot de passe. Une simple adresse de site ne suffit pas : vous devez autoriser l\'accès.') ?></p>
<?php if (!$ready): ?>
  <div class="listing-widget"><p><?= t('Website analytics is being set up. Please check back soon.', 'L\'analytique du site est en cours de configuration.') ?></p></div>
<?php elseif (!$l): ?>
  <div class="listing-widget"><p><?= t('You need an approved business listing to connect website analytics.', 'Vous avez besoin d\'une fiche approuvée.') ?></p></div>
<?php else: ?>
  <?php if (count($myListings) > 1): ?><form method="GET" style="margin-bottom:1rem;"><label style="font-size:.78rem;color:var(--muted);display:block;"><?= t('Business', 'Entreprise') ?></label>
    <select name="listing_id" onchange="this.form.submit()" style="max-width:100%;"><?php foreach ($myListings as $ml): ?><option value="<?= (int)$ml['id'] ?>" <?= (int)$ml['id'] === $lid ? 'selected' : '' ?>><?= e($ml['title']) ?></option><?php endforeach; ?></select></form><?php endif; ?>

  <?php if ($acc): [$lbl, $col, $hint] = webStatusLabel($acc); $stale = webIsStale($acc); ?>
  <div class="wa-card">
    <div class="wa-row">
      <span style="font-size:1.5rem;">🌐</span>
      <div style="min-width:0;"><b><?= e($acc['domain']) ?></b><br><span style="font-size:.76rem;color:var(--muted);"><?= e($acc['google_email'] ?: 'Google account') ?></span></div>
      <span class="wa-chip" style="background:<?= e($col) ?>;"><?= e($lbl) ?></span>
      <div class="wa-btns">
        <?php if (in_array($acc['status'], ['expired', 'revoked'], true)): ?>
          <form method="POST" action="<?= SITE_URL ?>/web-oauth.php"><input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="action" value="start"><input type="hidden" name="listing_id" value="<?= $lid ?>"><input type="hidden" name="domain" value="<?= e($acc['domain']) ?>"><button class="btn btn-primary btn-sm"><?= t('Reconnect Google', 'Reconnecter Google') ?></button></form>
        <?php else: ?>
          <form method="POST"><input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="action" value="refresh"><button class="btn btn-outline btn-sm"><?= t('Refresh now', 'Actualiser') ?></button></form>
        <?php endif; ?>
        <form method="POST" onsubmit="return confirm('<?= e(t('Disconnect Google? We will stop collecting data and revoke our access. Past figures are kept.', 'Déconnecter Google ? Nous cesserons de collecter des données et révoquerons l\'accès. Les chiffres passés sont conservés.')) ?>');"><input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="action" value="disconnect"><button class="btn btn-outline btn-sm"><?= t('Disconnect', 'Déconnecter') ?></button></form>
      </div>
    </div>
    <div class="wa-meta">
      Google Analytics 4: <b><?= $acc['ga4_property_id'] ? e($acc['ga4_property_name'] . ' (' . $acc['ga4_property_id'] . ')') : t('not connected', 'non connecté') ?></b><br>
      Search Console: <b><?= $acc['gsc_site_url'] ? e($acc['gsc_site_url']) : t('not connected', 'non connecté') ?></b><br>
      <?= t('Last successful update', 'Dernière mise à jour réussie') ?>: <b><?= $acc['last_success_at'] ? e(date('j M Y, H:i', strtotime($acc['last_success_at']))) : t('never', 'jamais') ?></b> · <?= t('Last attempt', 'Dernière tentative') ?>: <?= $acc['last_sync_at'] ? e(date('j M Y, H:i', strtotime($acc['last_sync_at']))) : '—' ?>
      <?php if ($hint): ?><br><span style="color:<?= e($col) ?>;"><?= e($hint) ?></span><?php endif; ?>
      <?php if ($stale && $acc['last_success_at']): ?><br><b style="color:#b45309;"><?= t('Figures for this website may be out of date.', 'Les chiffres peuvent être obsolètes.') ?></b><?php endif; ?>
    </div>
    <p style="margin:.8rem 0 0;"><a class="btn btn-primary btn-sm" href="<?= SITE_URL ?>/website-performance?listing_id=<?= $lid ?>">📈 <?= t('View website performance', 'Voir la performance du site') ?></a></p>
  </div>
  <?php else: ?>
  <div class="wa-card">
    <h2 style="font-size:1.1rem;margin:0 0 .5rem;"><?= t('Connect your website', 'Connectez votre site') ?></h2>
    <?php if (webConfigured()): ?>
    <form method="POST" action="<?= SITE_URL ?>/web-oauth.php">
      <input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="action" value="start"><input type="hidden" name="listing_id" value="<?= $lid ?>">
      <label style="font-size:.8rem;color:var(--muted);display:block;"><?= t('Your website domain', 'Le domaine de votre site') ?></label>
      <input type="text" name="domain" value="<?= e($prefill) ?>" placeholder="mybusiness.com" required style="max-width:100%;width:340px;">
      <p class="wa-meta"><?= t('Next you\'ll sign in with Google, then choose the Analytics property and Search Console site for this domain. Only properties that belong to this website can be connected.', 'Ensuite, connectez-vous avec Google, puis choisissez la propriété Analytics et le site Search Console de ce domaine.') ?></p>
      <button class="btn btn-primary" type="submit">🔐 <?= t('Connect with Google', 'Se connecter avec Google') ?></button>
    </form>
    <?php else: ?><p style="font-size:.9rem;color:var(--muted);"><?= t('Google connection is coming soon.', 'La connexion Google arrive bientôt.') ?></p><?php endif; ?>
  </div>
  <?php endif; ?>

  <?php if ($log): ?><h2 style="font-size:1.05rem;margin:1.2rem 0 .5rem;"><?= t('Synchronisation history', 'Historique') ?></h2>
  <div class="wa-card" style="overflow-x:auto;"><table class="data-table" style="min-width:480px;"><thead><tr><th><?= t('When', 'Quand') ?></th><th><?= t('Result', 'Résultat') ?></th><th><?= t('Note', 'Note') ?></th></tr></thead><tbody>
    <?php foreach ($log as $r): ?><tr><td style="white-space:nowrap;font-size:.8rem;"><?= e(date('j M, H:i', strtotime($r['started_at']))) ?></td><td style="font-size:.8rem;"><?= e(str_replace('_', ' ', $r['status'])) ?> <span style="color:var(--muted);">(<?= e($r['trigger_type']) ?>)</span></td><td style="font-size:.78rem;color:var(--muted);"><?= e($r['message'] ?? '') ?></td></tr><?php endforeach; ?>
  </tbody></table></div><?php endif; ?>
<?php endif; ?>
</div></section>
<?php require_once __DIR__ . '/includes/footer.php';
