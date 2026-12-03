<?php
/**
 * website-performance.php — Website Performance dashboard (Phase 5): GA4 traffic, sources, pages, conversions,
 * Search Console performance, enquiry / WhatsApp events where tracked, and campaign attribution.
 * URL: /website-performance  (?listing_id=N&days=7|28|90)
 */
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/analytics.php';
require_once __DIR__ . '/includes/marketing-dashboard.php';
require_once __DIR__ . '/includes/website-analytics.php';
requireLogin();
$u = currentUser();
$isAdmin = in_array($u['role'] ?? '', ['admin', 'operations_admin'], true);
if ($isAdmin) $myListings = db()->query("SELECT id,title FROM listings WHERE status='approved' ORDER BY title LIMIT 800")->fetchAll(PDO::FETCH_ASSOC);
else { $st = db()->prepare("SELECT id,title FROM listings WHERE user_id=? AND status='approved' ORDER BY featured DESC, title"); $st->execute([$u['id']]); $myListings = $st->fetchAll(PDO::FETCH_ASSOC); }
$lid = (int)($_GET['listing_id'] ?? ($myListings[0]['id'] ?? 0));
$l = null; foreach ($myListings as $ml) if ((int)$ml['id'] === $lid) { $l = $ml; break; }
if ($l && !analyticsCanViewBusiness($lid)) $l = null;
$ready = webReady();
$days = in_array((int)($_GET['days'] ?? 28), [7, 28, 90], true) ? (int)($_GET['days'] ?? 28) : 28;
$to = date('Y-m-d', strtotime('-1 day')); $from = date('Y-m-d', strtotime('-' . $days . ' days'));
$a = ($ready && $l) ? webAccountFor($lid) : null;
$num = fn($n) => number_format((int)round($n));
$pct = fn($n) => number_format($n * 100, 1) . '%';

// Campaign map (utm_campaign → 237Biz campaign) for attribution
$campMap = [];
if ($a && analyticsTableExists('marketing_campaigns')) {
    $cs = db()->prepare("SELECT campaign_code,name,utm_campaign FROM marketing_campaigns WHERE business_id=?"); $cs->execute([$lid]);
    foreach ($cs as $c) $campMap[strtolower($c['utm_campaign'])] = $c;
}
$pageTitle = t('Website Performance', 'Performance du site') . ' — 237Biz';
require_once __DIR__ . '/includes/header.php';
?>
<style>
.wp-wrap{max-width:1100px;margin:0 auto}.wp-bar{display:flex;gap:.6rem;flex-wrap:wrap;align-items:flex-end;background:var(--card);border:1px solid var(--border);border-radius:12px;padding:.8rem 1rem;margin-bottom:1rem}
.wp-bar label{font-size:.7rem;color:var(--muted);display:block;margin-bottom:.15rem}
.wp-sec{margin:1.6rem 0 .5rem;font-family:'Fraunces',serif;font-size:1.3rem}.wp-sub{font-size:.78rem;color:var(--muted);margin:-.2rem 0 .7rem}
.wp-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(190px,1fr));gap:.6rem;margin-bottom:.8rem}
.wp-k{background:var(--card);border:1px solid var(--border);border-radius:12px;padding:.7rem .9rem;min-width:0}.wp-k .l{font-size:.72rem;color:var(--muted)}.wp-k .v{font-size:1.55rem;font-weight:700;line-height:1.2}.wp-k .s{font-size:.7rem;color:var(--muted)}
.wp-na{font-size:.9rem;font-weight:600;color:var(--muted)}
.wp-warn{background:#fef3c7;color:#78350f;border:1px solid #f59e0b;border-radius:10px;padding:.55rem .8rem;font-size:.82rem;margin:.4rem 0 .8rem}
@media (prefers-color-scheme:dark){.wp-warn{background:#3a2a05;color:#fde68a}}
.wp-two{display:grid;grid-template-columns:repeat(auto-fit,minmax(300px,1fr));gap:.8rem}
.wp-card{background:var(--card);border:1px solid var(--border);border-radius:12px;padding:.8rem 1rem;min-width:0;overflow-x:auto}.wp-card h4{font-size:.85rem;margin:0 0 .4rem}.wp-card table{min-width:300px;width:100%}
.wp-note{font-size:.76rem;color:var(--muted);margin-top:.4rem}
</style>
<section class="page-section"><div class="container wp-wrap">
  <h1 style="font-family:'Fraunces',serif;font-weight:900;font-size:1.8rem;">📈 <?= t('Website Performance', 'Performance du site') ?></h1>
<?php if (!$ready): ?><div class="listing-widget"><p><?= t('Website analytics is being set up.', 'L\'analytique du site est en cours de configuration.') ?></p></div>
<?php elseif (!$l): ?><div class="listing-widget"><p><?= t('You need an approved business listing.', 'Vous avez besoin d\'une fiche approuvée.') ?></p></div>
<?php else: ?>
  <form class="wp-bar" method="GET">
    <?php if (count($myListings) > 1): ?><div><label><?= t('Business', 'Entreprise') ?></label><select name="listing_id" onchange="this.form.submit()" style="max-width:100%;"><?php foreach ($myListings as $ml): ?><option value="<?= (int)$ml['id'] ?>" <?= (int)$ml['id'] === $lid ? 'selected' : '' ?>><?= e($ml['title']) ?></option><?php endforeach; ?></select></div><?php else: ?><input type="hidden" name="listing_id" value="<?= $lid ?>"><?php endif; ?>
    <div><label><?= t('Period', 'Période') ?></label><select name="days" onchange="this.form.submit()"><?php foreach ([7, 28, 90] as $d): ?><option value="<?= $d ?>" <?= $d === $days ? 'selected' : '' ?>><?= t('Last ' . $d . ' days', $d . ' derniers jours') ?></option><?php endforeach; ?></select></div>
    <div style="margin-left:auto;"><a class="btn btn-outline btn-sm" href="<?= SITE_URL ?>/website-analytics?listing_id=<?= $lid ?>">⚙ <?= t('Connection', 'Connexion') ?></a></div>
  </form>
<?php if (!$a): ?>
  <div class="listing-widget"><p><?= t('No website connected for this business yet.', 'Aucun site connecté pour cette entreprise.') ?></p><a class="btn btn-primary btn-sm" href="<?= SITE_URL ?>/website-analytics?listing_id=<?= $lid ?>"><?= t('Connect your website', 'Connecter votre site') ?></a></div>
<?php else:
  $id = (int)$a['id']; [$lbl, $col, $hint] = webStatusLabel($a); $stale = webIsStale($a);
  $asOf = $a['last_success_at'] ? date('j M Y, H:i', strtotime($a['last_success_at'])) : null;
  $hasGa = (bool)$a['ga4_property_id']; $hasGsc = (bool)$a['gsc_site_url'];
  $unav = $a['unavailable_metrics'] ? explode(',', $a['unavailable_metrics']) : [];
  $S = fn($m) => webSeries($id, 'ga4', $m, $from, $to);
  $sum = fn($s) => $s ? array_sum($s) : null;
  $sess = $S('sessions'); $pv = $S('page_views'); $au = $S('active_users'); $ke = $S('key_events'); $er = $S('engagement_rate');
  $erW = null; if ($er && $sess) { $n = 0; $d = 0; foreach ($er as $dt => $v) if (isset($sess[$dt])) { $n += $v * $sess[$dt]; $d += $sess[$dt]; } $erW = $d ? $n / $d : null; }
  $G = fn($m) => webSeries($id, 'gsc', $m, $from, $to);
  $clicks = $G('clicks'); $impr = $G('impressions'); $pos = $G('position');
  $cl = $sum($clicks); $im = $sum($impr); $ctr = ($cl !== null && $im) ? $cl / $im : null;
  $posAvg = null; if ($pos && $impr) { $n = 0; $d = 0; foreach ($pos as $dt => $v) if (!empty($impr[$dt])) { $n += $v * $impr[$dt]; $d += $impr[$dt]; } $posAvg = $d ? $n / $d : null; }
  $fill = function (array $s) use ($from, $to) { $lb = []; $vs = []; for ($t = strtotime($from); $t <= strtotime($to); $t += 86400) { $d = date('Y-m-d', $t); $lb[] = date('j M', $t); $vs[] = $s[$d] ?? 0; } return [$lb, $vs]; };
  $firstDay = $sess ? array_key_first($sess) : null;
  $na = fn($k) => in_array($k, $unav, true) ? 'Not provided by Google' : ($a['last_success_at'] ? 'No data yet' : 'Waiting for first sync');
  $tbl = function (array $rows, array $heads, callable $cells) { if (!$rows) return '<div class="wp-note">No data yet.</div>'; $h = '<table class="data-table"><thead><tr>'; foreach ($heads as $x) $h .= '<th>' . e($x) . '</th>'; $h .= '</tr></thead><tbody>'; foreach ($rows as $r) $h .= '<tr>' . $cells($r) . '</tr>'; return $h . '</tbody></table>'; };
?>
  <div class="wp-note" style="margin:-.2rem 0 .6rem;"><b><?= e($a['domain']) ?></b> · <?= t('Last successful update', 'Dernière mise à jour réussie') ?>: <b><?= $asOf ? e($asOf) : t('never', 'jamais') ?></b> · <span style="color:<?= e($col) ?>;font-weight:700;"><?= e($lbl) ?></span></div>
  <?php if ($stale): ?><div class="wp-warn">⚠ <?= $asOf ? t('This data is not current — the figures below are the latest we could collect, as of ' . $asOf . '.', 'Ces données ne sont pas à jour — derniers chiffres collectés au ' . $asOf . '.') : t('No data has been collected yet.', 'Aucune donnée collectée.') ?> <?= e($hint) ?>
    <?php if (in_array($a['status'], ['expired', 'revoked'], true)): ?><a href="<?= SITE_URL ?>/website-analytics?listing_id=<?= $lid ?>"><b><?= t('Reconnect', 'Reconnecter') ?></b></a><?php endif; ?></div><?php endif; ?>
  <p class="wp-note"><?= t('Figures come straight from Google Analytics 4 and Search Console and use Google\'s own definitions; they will not match the 237Biz listing analytics, which measure visits to your 237Biz page. Google Analytics counts up to yesterday and Search Console trails by about two days.', 'Les chiffres proviennent directement de Google Analytics 4 et Search Console. Ils ne correspondent pas aux statistiques de votre fiche 237Biz. Google Analytics compte jusqu\'à hier ; Search Console a ~2 jours de retard.') ?></p>

  <h2 class="wp-sec"><?= t('Website traffic', 'Trafic du site') ?></h2>
  <?php if (!$hasGa): ?><div class="wp-note"><?= t('Google Analytics 4 is not connected.', 'Google Analytics 4 n\'est pas connecté.') ?></div><?php else: ?>
  <div class="wp-grid">
    <?php foreach ([[t('Sessions', 'Sessions'), $sum($sess), 'sessions'], [t('Page views', 'Pages vues'), $sum($pv), 'page_views'], [t('Avg daily active users', 'Utilisateurs actifs/jour'), $au ? array_sum($au) / count($au) : null, 'active_users'], [t('Key events', 'Événements clés'), $sum($ke), 'key_events']] as [$lb, $v, $k]): ?>
      <div class="wp-k"><div class="l"><?= e($lb) ?></div><?php if ($v !== null): ?><div class="v"><?= $num($v) ?></div><div class="s"><?= count($sess) ?> <?= t('days of data', 'jours de données') ?></div><?php else: ?><div class="wp-na"><?= e($na($k)) ?></div><?php endif; ?></div>
    <?php endforeach; ?>
    <div class="wp-k"><div class="l"><?= t('Engagement rate', 'Taux d\'engagement') ?></div><?php if ($erW !== null): ?><div class="v"><?= $pct($erW) ?></div><div class="s"><?= t('weighted by sessions', 'pondéré par les sessions') ?></div><?php else: ?><div class="wp-na"><?= e($na('engagement_rate')) ?></div><?php endif; ?></div>
  </div>
  <?php if ($sess && count($sess) >= 2): [$lb, $vs] = $fill($sess); ?><div class="wp-card"><h4><?= t('Sessions per day', 'Sessions par jour') ?></h4><?= mpChart($lb, [$vs], ['#2563eb'], null, 'Sessions per day') ?></div><?php endif; ?>
  <?php if ($firstDay && $firstDay > $from): ?><div class="wp-note"><?= t('We hold data from ' . date('j M Y', strtotime($firstDay)) . ' — older days were not collected.', 'Données disponibles depuis le ' . date('j M Y', strtotime($firstDay)) . '.') ?></div><?php endif; ?>
  <div class="wp-note"><?= t('"Active users" are shown as a daily average because daily user counts cannot be added into unique visitors.', 'Les utilisateurs actifs sont une moyenne quotidienne : les comptes quotidiens ne s\'additionnent pas en visiteurs uniques.') ?></div>

  <h2 class="wp-sec"><?= t('Traffic sources', 'Sources de trafic') ?></h2><div class="wp-sub"><?= t('Last 28 days', '28 derniers jours') ?></div>
  <div class="wp-two">
    <div class="wp-card"><h4><?= t('Channels', 'Canaux') ?></h4><?= $tbl(webBreakdown($id, 'ga4_channel', 10), ['Channel', 'Sessions', 'Key events'], fn($r) => '<td>' . e($r['item']) . '</td><td>' . $num($r['m1']) . '</td><td>' . ($r['m2'] === null ? 'n/a' : $num($r['m2'])) . '</td>') ?></div>
    <div class="wp-card"><h4><?= t('Source / medium', 'Source / support') ?></h4><?= $tbl(webBreakdown($id, 'ga4_source', 10), ['Source / medium', 'Sessions', 'Key events'], fn($r) => '<td style="word-break:break-word;">' . e($r['item']) . '</td><td>' . $num($r['m1']) . '</td><td>' . ($r['m2'] === null ? 'n/a' : $num($r['m2'])) . '</td>') ?></div>
    <div class="wp-card"><h4><?= t('Devices', 'Appareils') ?></h4><?= $tbl(webBreakdown($id, 'ga4_device', 5), ['Device', 'Sessions'], fn($r) => '<td>' . e(ucfirst($r['item'])) . '</td><td>' . $num($r['m1']) . '</td>') ?></div>
  </div>

  <h2 class="wp-sec"><?= t('Popular pages', 'Pages populaires') ?></h2><div class="wp-sub"><?= t('Last 28 days', '28 derniers jours') ?></div>
  <div class="wp-card"><?= $tbl(webBreakdown($id, 'ga4_page', 10), ['Page', 'Views', 'Active users'], fn($r) => '<td style="word-break:break-all;font-size:.82rem;">' . e($r['item']) . '</td><td>' . $num($r['m1']) . '</td><td>' . $num($r['m2']) . '</td>') ?></div>

  <h2 class="wp-sec"><?= t('Website conversions', 'Conversions') ?></h2><div class="wp-sub"><?= t('Key events are the actions you have marked as important in Google Analytics.', 'Les événements clés sont les actions que vous avez marquées comme importantes dans Google Analytics.') ?></div>
  <div class="wp-two">
    <div class="wp-card"><h4><?= t('Landing pages', 'Pages d\'atterrissage') ?></h4><?= $tbl(webBreakdown($id, 'ga4_landing', 10), ['Landing page', 'Sessions', 'Key events', 'Engagement'], fn($r) => '<td style="word-break:break-all;font-size:.82rem;">' . e($r['item']) . '</td><td>' . $num($r['m1']) . '</td><td>' . ($r['m2'] === null ? 'n/a' : $num($r['m2'])) . '</td><td>' . ($r['m3'] === null ? 'n/a' : $pct($r['m3'])) . '</td>') ?></div>
    <?php $ev = array_values(array_filter(webBreakdown($id, 'ga4_event', 80), fn($r) => preg_match('/lead|enquir|inquir|contact|whatsapp|wa_|click_to_chat|form_submit|book|quote|call|phone|purchase/i', $r['item']))); ?>
    <div class="wp-card"><h4><?= t('Enquiry & WhatsApp events', 'Demandes et WhatsApp') ?></h4>
      <?php if ($ev): ?><?= $tbl($ev, ['Event', 'Count'], fn($r) => '<td>' . e($r['item']) . '</td><td>' . $num($r['m1']) . '</td>') ?>
      <?php else: ?><div class="wp-note"><?= t('No enquiry or WhatsApp events are being recorded in this Google Analytics property. If your website sends events such as generate_lead or whatsapp_click, they will appear here automatically.', 'Aucun événement de demande ou WhatsApp n\'est enregistré dans cette propriété. S\'il en existe (ex. generate_lead, whatsapp_click), ils apparaîtront ici.') ?></div><?php endif; ?></div>
  </div>

  <h2 class="wp-sec"><?= t('Campaign attribution', 'Attribution des campagnes') ?></h2><div class="wp-sub"><?= t('Website sessions that arrived through a campaign-tagged link (utm_campaign).', 'Sessions issues d\'un lien de campagne (utm_campaign).') ?></div>
  <?php $cam = webBreakdown($id, 'ga4_campaign', 20); ?>
  <div class="wp-card"><?= $tbl($cam, ['Campaign tag', '237Biz campaign', 'Sessions', 'Key events'], function ($r) use ($campMap, $num) { $m = $campMap[strtolower($r['item'])] ?? null;
      return '<td>' . e($r['item']) . '</td><td>' . ($m ? e($m['name']) . ' <span style="color:var(--muted);font-size:.72rem;">' . e($m['campaign_code']) . '</span>' : '<span style="color:var(--muted);">Not a 237Biz campaign</span>') . '</td><td>' . $num($r['m1']) . '</td><td>' . ($r['m2'] === null ? 'n/a' : $num($r['m2'])) . '</td>'; }) ?>
    <div class="wp-note"><?= t('Campaign tags from 237Biz tracking links match automatically. Visits to your own website only appear here if your link to that site carries the same campaign tag.', 'Les balises des liens 237Biz correspondent automatiquement. Les visites de votre site n\'apparaissent ici que si votre lien porte la même balise.') ?></div></div>
  <?php endif; // hasGa ?>

  <h2 class="wp-sec"><?= t('Search performance', 'Performance dans la recherche') ?></h2>
  <?php if (!$hasGsc): ?><div class="wp-note"><?= t('Search Console is not connected.', 'Search Console n\'est pas connecté.') ?></div><?php else: ?>
  <div class="wp-grid">
    <div class="wp-k"><div class="l"><?= t('Search clicks', 'Clics') ?></div><?php if ($cl !== null): ?><div class="v"><?= $num($cl) ?></div><?php else: ?><div class="wp-na"><?= e($na('clicks')) ?></div><?php endif; ?></div>
    <div class="wp-k"><div class="l"><?= t('Search impressions', 'Impressions') ?></div><?php if ($im !== null): ?><div class="v"><?= $num($im) ?></div><?php else: ?><div class="wp-na"><?= e($na('impressions')) ?></div><?php endif; ?></div>
    <div class="wp-k"><div class="l"><?= t('Click-through rate', 'Taux de clic') ?></div><?php if ($ctr !== null): ?><div class="v"><?= $pct($ctr) ?></div><?php else: ?><div class="wp-na">—</div><?php endif; ?></div>
    <div class="wp-k"><div class="l"><?= t('Average position', 'Position moyenne') ?></div><?php if ($posAvg !== null): ?><div class="v"><?= number_format($posAvg, 1) ?></div><div class="s"><?= t('lower is better', 'plus bas = mieux') ?></div><?php else: ?><div class="wp-na">—</div><?php endif; ?></div>
  </div>
  <?php if ($clicks && count($clicks) >= 2): [$lb, $vs] = $fill($clicks); ?><div class="wp-card"><h4><?= t('Search clicks per day', 'Clics par jour') ?></h4><?= mpChart($lb, [$vs], ['#047857'], null, 'Search clicks per day') ?></div><?php endif; ?>
  <div class="wp-two" style="margin-top:.8rem;">
    <div class="wp-card"><h4><?= t('Top search queries', 'Principales requêtes') ?></h4><div class="wp-sub" style="margin:0 0 .4rem;"><?= t('Last 28 days', '28 derniers jours') ?></div><?= $tbl(webBreakdown($id, 'gsc_query', 10), ['Query', 'Clicks', 'Impr.', 'Pos.'], fn($r) => '<td style="word-break:break-word;">' . e($r['item']) . '</td><td>' . $num($r['m1']) . '</td><td>' . $num($r['m2']) . '</td><td>' . number_format((float)$r['m4'], 1) . '</td>') ?></div>
    <div class="wp-card"><h4><?= t('Top landing pages in search', 'Pages en recherche') ?></h4><div class="wp-sub" style="margin:0 0 .4rem;"><?= t('Last 28 days', '28 derniers jours') ?></div><?= $tbl(webBreakdown($id, 'gsc_page', 10), ['Page', 'Clicks', 'Impr.', 'CTR'], fn($r) => '<td style="word-break:break-all;font-size:.8rem;">' . e(preg_replace('#^https?://[^/]+#', '', $r['item']) ?: '/') . '</td><td>' . $num($r['m1']) . '</td><td>' . $num($r['m2']) . '</td><td>' . $pct((float)$r['m3']) . '</td>') ?></div>
  </div>
  <p class="wp-note"><?= t('Search Console shows privacy-filtered data: very rare queries are left out, so totals can differ slightly from the sum of the queries listed.', 'Search Console filtre les données pour la confidentialité : les requêtes très rares sont omises.') ?></p>
  <?php endif; ?>
<?php endif; endif; ?>
</div></section>
<?php require_once __DIR__ . '/includes/footer.php';
