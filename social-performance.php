<?php
/**
 * social-performance.php — Social Performance dashboard (Phase 4).
 * Each connected platform account is shown separately. Reach is never added across platforms.
 * Stale / failed data is always labelled with the date of the last successful update.
 * URL: /social-performance  (?listing_id=N&days=7|30|90)
 */
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/analytics.php';
require_once __DIR__ . '/includes/marketing-dashboard.php';
require_once __DIR__ . '/includes/social.php';
requireLogin();
$u = currentUser();
$isAdmin = in_array($u['role'] ?? '', ['admin', 'operations_admin'], true);

if ($isAdmin) $myListings = db()->query("SELECT id,title FROM listings WHERE status='approved' ORDER BY title LIMIT 800")->fetchAll(PDO::FETCH_ASSOC);
else { $st = db()->prepare("SELECT id,title FROM listings WHERE user_id=? AND status='approved' ORDER BY featured DESC, title"); $st->execute([$u['id']]); $myListings = $st->fetchAll(PDO::FETCH_ASSOC); }
$lid = (int)($_GET['listing_id'] ?? ($myListings[0]['id'] ?? 0));
$l = null; foreach ($myListings as $ml) if ((int)$ml['id'] === $lid) { $l = $ml; break; }
if ($l && !analyticsCanViewBusiness($lid)) $l = null;
$ready = socialReady();
$days = in_array((int)($_GET['days'] ?? 30), [7, 30, 90], true) ? (int)($_GET['days'] ?? 30) : 30;
$to = date('Y-m-d'); $from = date('Y-m-d', strtotime('-' . ($days - 1) . ' days'));
$platforms = socialPlatforms();
$accounts = ($ready && $l) ? socialAccountsFor($lid) : [];

/** Helpers */
$num = fn($n) => number_format((int)round($n));
/** Fill a daily series across the range (null gaps → shown as gaps by using previous... we keep 0 only for charting when the metric exists) */
$fill = function (array $s) use ($from, $to) {
    $labels = []; $vals = [];
    for ($t = strtotime($from); $t <= strtotime($to); $t += 86400) { $d = date('Y-m-d', $t); $labels[] = date('j M', $t); $vals[] = $s[$d] ?? 0; }
    return [$labels, $vals];
};

$pageTitle = t('Social Performance', 'Performance sociale') . ' — 237Biz';
require_once __DIR__ . '/includes/header.php';
?>
<style>
.sp-wrap{max-width:1100px;margin:0 auto}
.sp-bar{display:flex;gap:.6rem;flex-wrap:wrap;align-items:flex-end;background:var(--card);border:1px solid var(--border);border-radius:12px;padding:.8rem 1rem;margin-bottom:1rem}
.sp-bar label{font-size:.7rem;color:var(--muted);display:block;margin-bottom:.15rem}
.sp-plat{background:var(--card);border:1px solid var(--border);border-radius:14px;padding:1rem 1.1rem;margin-bottom:1.2rem;min-width:0}
.sp-head{display:flex;gap:.6rem;flex-wrap:wrap;align-items:center;margin-bottom:.6rem}
.sp-chip{display:inline-block;font-size:.72rem;font-weight:700;padding:.15rem .55rem;border-radius:99px;color:#fff}
.sp-warn{background:#fef3c7;color:#78350f;border:1px solid #f59e0b;border-radius:10px;padding:.55rem .8rem;font-size:.82rem;margin:.4rem 0 .8rem}
@media (prefers-color-scheme:dark){.sp-warn{background:#3a2a05;color:#fde68a}}
.sp-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(180px,1fr));gap:.6rem;margin-bottom:.8rem}
.sp-k{border:1px solid var(--border);border-radius:10px;padding:.65rem .8rem;min-width:0}
.sp-k .l{font-size:.72rem;color:var(--muted)} .sp-k .v{font-size:1.5rem;font-weight:700;line-height:1.2} .sp-k .s{font-size:.7rem;color:var(--muted)}
.sp-na{font-size:.9rem;font-weight:600;color:var(--muted)}
.sp-charts{display:grid;grid-template-columns:repeat(auto-fit,minmax(280px,1fr));gap:.8rem;margin-bottom:.8rem}
.sp-charts h4{font-size:.82rem;margin:0 0 .25rem}
.sp-tbl{overflow-x:auto}
.sp-tbl table{min-width:560px}
.sp-note{font-size:.76rem;color:var(--muted);margin-top:.4rem}
</style>
<section class="page-section"><div class="container sp-wrap">
  <h1 style="font-family:'Fraunces',serif;font-weight:900;font-size:1.8rem;">📊 <?= t('Social Performance', 'Performance sociale') ?></h1>
  <p style="color:var(--muted);font-size:.86rem;margin:.2rem 0 1rem;"><?= t('Each platform is reported separately, using that platform\'s own definitions. Figures are never added together across platforms.', 'Chaque plateforme est présentée séparément, selon ses propres définitions. Les chiffres ne sont jamais additionnés entre plateformes.') ?></p>

<?php if (!$ready): ?>
  <div class="listing-widget"><p><?= t('Social integrations are being set up.', 'Les intégrations sociales sont en cours de configuration.') ?></p></div>
<?php elseif (!$l): ?>
  <div class="listing-widget"><p><?= t('You need an approved business listing to see social performance.', 'Vous avez besoin d\'une fiche approuvée.') ?></p></div>
<?php else: ?>
  <form class="sp-bar" method="GET">
    <?php if (count($myListings) > 1): ?><div><label><?= t('Business', 'Entreprise') ?></label><select name="listing_id" onchange="this.form.submit()" style="max-width:100%;"><?php foreach ($myListings as $ml): ?><option value="<?= (int)$ml['id'] ?>" <?= (int)$ml['id'] === $lid ? 'selected' : '' ?>><?= e($ml['title']) ?></option><?php endforeach; ?></select></div>
    <?php else: ?><input type="hidden" name="listing_id" value="<?= $lid ?>"><?php endif; ?>
    <div><label><?= t('Period', 'Période') ?></label><select name="days" onchange="this.form.submit()"><?php foreach ([7 => '7', 30 => '30', 90 => '90'] as $d => $x): ?><option value="<?= $d ?>" <?= $d === $days ? 'selected' : '' ?>><?= t('Last ' . $x . ' days', $x . ' derniers jours') ?></option><?php endforeach; ?></select></div>
    <div style="margin-left:auto;"><a class="btn btn-outline btn-sm" href="<?= SITE_URL ?>/social-accounts?listing_id=<?= $lid ?>">🔗 <?= t('Manage accounts', 'Gérer les comptes') ?></a></div>
  </form>

  <?php if (!$accounts): ?>
    <div class="listing-widget"><p><?= t('No social accounts connected for this business yet.', 'Aucun compte social connecté pour cette entreprise.') ?></p>
      <a class="btn btn-primary btn-sm" href="<?= SITE_URL ?>/social-accounts?listing_id=<?= $lid ?>"><?= t('Connect an account', 'Connecter un compte') ?></a></div>
  <?php endif; ?>

  <?php foreach ($accounts as $a):
      $p = $platforms[$a['platform']]; $aid = (int)$a['id']; $unav = $a['unavailable_metrics'] ? explode(',', $a['unavailable_metrics']) : [];
      [$lbl, $col, $hint] = socialStatusLabel($a); $stale = socialIsStale($a);
      $asOf = $a['last_success_at'] ? date('j M Y, H:i', strtotime($a['last_success_at'])) : null;
      $fol = socialSeries($lid, $aid, 'followers', $from, $to, 'snapshot');
      $folAll = socialSeries($lid, $aid, 'followers', date('Y-m-d', strtotime('-400 days')), $to, 'snapshot');
      $latestFol = $folAll ? end($folAll) : null; $latestFolDate = $folAll ? array_key_last($folAll) : null;
      $folFirst = $fol ? reset($fol) : null; $folLast = $fol ? end($fol) : null;
      $growth = (count($fol) >= 2) ? $folLast - $folFirst : null;
      $metricSum = function (string $m) use ($lid, $aid, $from, $to) { $s = socialSeries($lid, $aid, $m, $from, $to); return $s ? ['sum' => array_sum($s), 'avg' => array_sum($s) / count($s), 'days' => count($s), 'series' => $s] : null; };
      $reach = $metricSum('reach'); $views = $metricSum('views'); $eng = $metricSum('engagement'); $vv = $metricSum('video_views');
      $top = socialTopPosts($aid, 6);
      $videos = array_values(array_filter($top, fn($r) => $r['is_video']));
      $na = function (string $key) use ($unav, $p, $a) { return in_array($key, $unav, true) ? 'Not provided by ' . $p['label'] : ($a['last_success_at'] ? 'No data yet' : 'Waiting for first sync'); };
  ?>
  <div class="sp-plat" style="border-top:4px solid <?= e($p['color']) ?>;">
    <div class="sp-head">
      <span style="font-size:1.5rem;"><?= $p['icon'] ?></span>
      <div style="min-width:0;"><b style="font-size:1.1rem;"><?= e($p['label']) ?></b> — <?= e($a['display_name']) ?><?= $a['username'] ? ' <span style="color:var(--muted);font-size:.8rem;">@' . e($a['username']) . '</span>' : '' ?></div>
      <span class="sp-chip" style="background:<?= e($col) ?>;"><?= e($lbl) ?></span>
    </div>
    <div class="sp-note" style="margin:-.2rem 0 .5rem;"><?= t('Last successful update', 'Dernière mise à jour réussie') ?>: <b><?= $asOf ? e($asOf) : t('never', 'jamais') ?></b></div>
    <?php if ($stale): ?><div class="sp-warn">⚠ <?= $asOf
        ? t('This data is not current. The figures below are the latest we could collect, as of ' . $asOf . '.', 'Ces données ne sont pas à jour. Les chiffres ci-dessous sont les derniers collectés, au ' . $asOf . '.')
        : t('No data has been collected for this account yet.', 'Aucune donnée n\'a encore été collectée.') ?>
        <?php if ($hint): ?> <?= e($hint) ?><?php endif; ?>
        <?php if (in_array($a['status'], ['expired', 'revoked'], true)): ?> <a href="<?= SITE_URL ?>/social-accounts?listing_id=<?= $lid ?>"><b><?= t('Reconnect', 'Reconnecter') ?></b></a><?php endif; ?></div><?php endif; ?>

    <div class="sp-grid">
      <div class="sp-k"><div class="l"><?= t('Followers', 'Abonnés') ?><?= $stale && $latestFolDate ? ' · ' . e(date('j M', strtotime($latestFolDate))) : '' ?></div>
        <?php if ($latestFol !== null): ?><div class="v"><?= $num($latestFol) ?></div>
          <div class="s"><?php if ($growth !== null): ?><?= ($growth >= 0 ? '+' : '−') . $num(abs($growth)) ?> <?= t('in this period', 'sur la période') ?><?php else: ?><?= t('Growth tracking started ', 'Suivi de la croissance depuis le ') . e(date('j M Y', strtotime(array_key_first($folAll)))) ?><?php endif; ?></div>
        <?php else: ?><div class="sp-na"><?= e($na('followers')) ?></div><?php endif; ?></div>

      <?php if ($a['platform'] !== 'tiktok'): ?>
      <div class="sp-k"><div class="l"><?= t('Reach — average per day', 'Portée — moyenne par jour') ?></div>
        <?php if ($reach): ?><div class="v"><?= $num($reach['avg']) ?></div><div class="s"><?= $reach['days'] ?> <?= t('days of data · accounts reached on this platform', 'jours de données') ?></div>
        <?php else: ?><div class="sp-na"><?= e($na('reach')) ?></div><?php endif; ?></div>
      <div class="sp-k"><div class="l"><?= t('Views', 'Vues') ?></div>
        <?php if ($views): ?><div class="v"><?= $num($views['sum']) ?></div><div class="s"><?= $views['days'] ?> <?= t('days of data', 'jours de données') ?></div>
        <?php else: ?><div class="sp-na"><?= e($na('views')) ?></div><?php endif; ?></div>
      <div class="sp-k"><div class="l"><?= $a['platform'] === 'facebook' ? t('Post engagement', 'Engagement') : t('Interactions', 'Interactions') ?></div>
        <?php if ($eng): ?><div class="v"><?= $num($eng['sum']) ?></div><div class="s"><?= $eng['days'] ?> <?= t('days of data', 'jours de données') ?></div>
        <?php else: ?><div class="sp-na"><?= e($na('engagement')) ?></div><?php endif; ?></div>
      <?php if ($a['platform'] === 'facebook'): ?>
      <div class="sp-k"><div class="l"><?= t('Video views', 'Vues vidéo') ?></div>
        <?php if ($vv): ?><div class="v"><?= $num($vv['sum']) ?></div><div class="s"><?= $vv['days'] ?> <?= t('days of data', 'jours de données') ?></div><?php else: ?><div class="sp-na"><?= e($na('video_views')) ?></div><?php endif; ?></div>
      <?php else:
          foreach (['likes' => 'Likes', 'comments' => 'Comments', 'shares' => 'Shares', 'saves' => 'Saves', 'profile_taps' => 'Profile link taps'] as $mk => $ml2): $m = $metricSum($mk); ?>
      <div class="sp-k"><div class="l"><?= e($ml2) ?></div><?php if ($m): ?><div class="v"><?= $num($m['sum']) ?></div><div class="s"><?= $m['days'] ?> <?= t('days of data', 'jours de données') ?></div><?php else: ?><div class="sp-na"><?= e($na($mk)) ?></div><?php endif; ?></div>
      <?php endforeach; endif; ?>
      <?php else: // TikTok
          $tl = socialSeries($lid, $aid, 'total_likes', date('Y-m-d', strtotime('-400 days')), $to, 'snapshot');
          $tv = socialSeries($lid, $aid, 'video_views_total', date('Y-m-d', strtotime('-400 days')), $to, 'snapshot');
          $vc = socialSeries($lid, $aid, 'video_count', date('Y-m-d', strtotime('-400 days')), $to, 'snapshot'); ?>
      <div class="sp-k"><div class="l"><?= t('Total likes (all videos)', 'J\'aime au total') ?></div><?php if ($tl): ?><div class="v"><?= $num(end($tl)) ?></div><?php else: ?><div class="sp-na"><?= e($na('total_likes')) ?></div><?php endif; ?></div>
      <div class="sp-k"><div class="l"><?= t('Videos', 'Vidéos') ?></div><?php if ($vc): ?><div class="v"><?= $num(end($vc)) ?></div><?php else: ?><div class="sp-na"><?= e($na('video_count')) ?></div><?php endif; ?></div>
      <div class="sp-k"><div class="l"><?= t('Views on recent videos', 'Vues des vidéos récentes') ?></div><?php if ($tv): ?><div class="v"><?= $num(end($tv)) ?></div><div class="s"><?= t('Lifetime views of the latest videos (up to 40)', 'Vues cumulées des dernières vidéos') ?></div><?php else: ?><div class="sp-na"><?= e($na('videos')) ?></div><?php endif; ?></div>
      <div class="sp-k"><div class="l"><?= t('Audience insights', 'Données d\'audience') ?></div><div class="sp-na"><?= t('Not provided by TikTok', 'Non fournies par TikTok') ?></div></div>
      <?php endif; ?>
    </div>

    <?php if ($a['platform'] !== 'tiktok'): $charts = [];
        if ($fol && count($fol) >= 2) $charts[] = [t('Audience growth (followers)', 'Croissance de l\'audience'), $fol, $p['color'], 'snap'];
        if ($reach) $charts[] = [t('Reach per day', 'Portée par jour'), $reach['series'], $p['color'], 'day'];
        if ($eng) $charts[] = [t('Engagement per day', 'Engagement par jour'), $eng['series'], '#f59e0b', 'day'];
        if ($charts): ?><div class="sp-charts"><?php foreach ($charts as [$ct, $cs, $cc, $kind]):
            [$labels, $vals] = $fill($cs); ?>
          <div><h4><?= e($ct) ?></h4><?= mpChart($labels, [$vals], [$cc], null, $ct . ' — ' . $p['label']) ?></div>
        <?php endforeach; ?></div><?php endif; ?>
    <?php elseif (count($fol) >= 2): [$labels, $vals] = $fill($fol); ?>
      <div class="sp-charts"><div><h4><?= t('Audience growth (followers)', 'Croissance de l\'audience') ?></h4><?= mpChart($labels, [$vals], [$p['color']], null, 'Followers — TikTok') ?></div></div>
    <?php endif; ?>
    <?php if ($a['platform'] !== 'tiktok' && $reach): ?><div class="sp-note"><?= t('Reach is the number of accounts reached on ' . $p['label'] . ' each day. Daily figures cannot be added up to a count of unique people.', 'La portée est le nombre de comptes touchés chaque jour. Les chiffres quotidiens ne s\'additionnent pas en personnes uniques.') ?></div><?php endif; ?>

    <h3 style="font-size:.98rem;margin:1rem 0 .4rem;"><?= t('Content performance', 'Performance des contenus') ?></h3>
    <?php if (!$top): ?><div class="sp-note"><?= e($na('posts')) ?></div>
    <?php else: ?><div class="sp-tbl"><table class="data-table"><thead><tr><th><?= t('Content', 'Contenu') ?></th><th><?= t('Posted', 'Publié') ?></th><th>Views</th><th>Reach</th><th>Likes</th><th>Comments</th><th>Shares</th><th>Saves</th></tr></thead><tbody>
      <?php foreach ($top as $r): $cell = fn($v) => $v === null ? '<span style="color:var(--muted);" title="Not provided by the platform">n/a</span>' : $num($v); ?>
        <tr><td style="max-width:260px;font-size:.82rem;"><?php $tt = trim((string)$r['title']) !== '' ? mb_strimwidth($r['title'], 0, 70, '…') : ucfirst((string)($r['media_type'] ?: 'post'));
            echo $r['permalink'] ? '<a href="' . e($r['permalink']) . '" target="_blank" rel="noopener">' . e($tt) . '</a>' : e($tt); ?><?= $r['is_video'] ? ' 🎬' : '' ?></td>
          <td style="white-space:nowrap;font-size:.78rem;"><?= $r['posted_at'] ? e(date('j M Y', strtotime($r['posted_at']))) : '—' ?></td>
          <td><?= $cell($r['views']) ?></td><td><?= $cell($r['reach']) ?></td><td><?= $cell($r['likes']) ?></td><td><?= $cell($r['comments']) ?></td><td><?= $cell($r['shares']) ?></td><td><?= $cell($r['saves']) ?></td></tr>
      <?php endforeach; ?></tbody></table></div>
      <div class="sp-note"><?= t('Content totals are lifetime figures as of the last update. "n/a" means the platform did not provide that figure — it is not zero.', 'Les totaux sont cumulés à la dernière mise à jour. « n/a » signifie que la plateforme n\'a pas fourni le chiffre — ce n\'est pas zéro.') ?></div>
    <?php endif; ?>

    <?php if ($videos): ?>
      <?php $vs = array_sum(array_map(fn($r) => (int)$r['views'], $videos)); ?>
      <div class="sp-note" style="margin-top:.6rem;"><b><?= t('Video performance', 'Performance vidéo') ?>:</b> <?= count($videos) ?> <?= t('video(s) among your top content', 'vidéo(s) parmi vos meilleurs contenus') ?><?= $a['platform'] !== 'facebook' && array_filter($videos, fn($r) => $r['views'] !== null) ? ', ' . $num($vs) . ' ' . t('views', 'vues') : '' ?>.</div>
    <?php endif; ?>
  </div>
  <?php endforeach; ?>
<?php endif; ?>
</div></section>
<?php require_once __DIR__ . '/includes/footer.php';
