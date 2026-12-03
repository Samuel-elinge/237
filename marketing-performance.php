<?php
/**
 * marketing-performance.php — Marketing Performance dashboard (Phase 3)
 * One business at a time. Owners see only their own listings; admins may open any.
 * URL: /marketing-performance  (?listing_id=N&range=30d&compare=1&gran=day)
 */
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/marketing-dashboard.php';
requireLogin();
$u = currentUser();

if (isAdmin() || in_array($u['role'] ?? '', ['operations_admin'], true)) {
    $myListings = db()->query("SELECT id,title,slug FROM listings WHERE status='approved' ORDER BY title LIMIT 800")->fetchAll(PDO::FETCH_ASSOC);
} else {
    $st = db()->prepare("SELECT id,title,slug FROM listings WHERE user_id=? AND status='approved' ORDER BY featured DESC, title");
    $st->execute([$u['id']]);
    $myListings = $st->fetchAll(PDO::FETCH_ASSOC);
}
$lid = (int)($_GET['listing_id'] ?? ($myListings[0]['id'] ?? 0));
$l = null;
foreach ($myListings as $ml) if ((int)$ml['id'] === $lid) { $l = $ml; break; }
if ($l && !analyticsCanViewBusiness($lid)) $l = null;      // defence in depth
$ready = analyticsTableExists('analytics_events');

$R = mpResolveRange($_GET);
$compare = !isset($_GET['range']) ? true : (($_GET['compare'] ?? '0') === '1');
$gran = in_array($_GET['gran'] ?? '', ['day', 'week'], true) ? $_GET['gran'] : ($R['days'] > 60 ? 'week' : 'day');
if ($R['days'] === 1) $gran = 'day';

// ── Data ────────────────────────────────────────────────────────────────────
$sync = ['ran' => false, 'remaining' => 0];
if ($l && $ready) {
    $sync = mpLazySync();
    $cur = mpCounts($lid, $R['from'], $R['to']);
    $prev = $compare ? mpCounts($lid, $R['prev_from'], $R['prev_to']) : [];
    $dCur = mpDaily($lid, $R['from'], $R['to']);
    $dPrev = $compare ? mpDaily($lid, $R['prev_from'], $R['prev_to']) : [];
    $since = mpTrackingStart($lid);
    $implOk = mpImpressionsSupported();
}

// ── CSV export ──────────────────────────────────────────────────────────────
if ($l && $ready && ($_GET['export'] ?? '') === 'csv') {
    $cols = ['listing_view' => 'listing_views', 'listing_impression' => 'impressions', 'whatsapp_click' => 'whatsapp_clicks', 'phone_click' => 'phone_clicks',
             'website_click' => 'website_clicks', 'directions_click' => 'directions_clicks', 'email_click' => 'email_clicks', 'booking_click' => 'booking_button_clicks',
             'enquiry_submit' => 'enquiries', 'booking_request' => 'booking_requests', 'campaign_visit' => 'campaign_link_visits', 'qr_scan' => 'qr_scans'];
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="marketing-performance-' . $lid . '-' . $R['from'] . '_' . $R['to'] . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, array_merge(['date'], array_values($cols)));
    for ($t = strtotime($R['from']); $t <= strtotime($R['to']); $t += 86400) {
        $d = date('Y-m-d', $t); $row = [$d];
        foreach (array_keys($cols) as $ty) $row[] = ($ty === 'listing_impression' && !$implOk) ? '' : ($dCur[$ty][$d] ?? 0);
        fputcsv($out, $row);
    }
    exit;
}

$qs = fn(array $o = []) => '?' . http_build_query(array_filter(array_merge(['listing_id' => $lid, 'range' => $R['preset'], 'from' => $R['preset'] === 'custom' ? $R['from'] : null,
        'to' => $R['preset'] === 'custom' ? $R['to'] : null, 'compare' => $compare ? 1 : 0, 'gran' => $gran], $o), fn($v) => $v !== null));

$pageTitle = t('Marketing Performance', 'Performance Marketing') . ' — 237Biz';
require_once __DIR__ . '/includes/header.php';

$num = fn($n) => number_format((int)$n);
$pctf = fn($n) => $n === null ? '—' : number_format($n, 1) . '%';
?>
<style>
.mp-wrap{max-width:1100px;margin:0 auto}
.mp-bar{display:flex;gap:.6rem;flex-wrap:wrap;align-items:flex-end;background:var(--card);border:1px solid var(--border);border-radius:12px;padding:.8rem 1rem;margin-bottom:1rem}
.mp-bar label{font-size:.7rem;color:var(--muted);display:block;margin-bottom:.15rem}
.mp-bar select,.mp-bar input[type=date]{max-width:100%}
.mp-tabs{display:flex;gap:.4rem;overflow-x:auto;padding:.2rem 0 .7rem;position:sticky;top:0;z-index:5;background:var(--bg);-webkit-overflow-scrolling:touch}
.mp-tabs a{white-space:nowrap;font-size:.8rem;padding:.4rem .8rem;border:1px solid var(--border);border-radius:99px;text-decoration:none;color:var(--text);background:var(--card)}
.mp-sec{margin:1.6rem 0 .6rem;font-family:'Fraunces',serif;font-size:1.35rem;scroll-margin-top:3.5rem}
.mp-sub{font-size:.78rem;color:var(--muted);margin:-.3rem 0 .8rem}
.mp-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(210px,1fr));gap:.7rem}
.mp-card{background:var(--card);border:1px solid var(--border);border-radius:12px;padding:.8rem .95rem;min-width:0}
.mp-card .l{font-size:.74rem;color:var(--muted)}
.mp-card .v{font-size:1.7rem;font-weight:700;line-height:1.15;margin:.15rem 0}
.mp-card .v.na{font-size:1rem;font-weight:600;color:var(--muted)}
.mp-card .d{font-size:.74rem}
.mp-card .def{font-size:.68rem;color:var(--muted);margin-top:.35rem;line-height:1.35}
.mp-up{color:#059669}.mp-down{color:#dc2626}.mp-flat{color:var(--muted)}
.mp-two{display:grid;grid-template-columns:repeat(auto-fit,minmax(320px,1fr));gap:.8rem}
.mp-box{background:var(--card);border:1px solid var(--border);border-radius:12px;padding:.85rem 1rem;min-width:0}
.mp-box h4{margin:0 0 .5rem;font-size:.92rem}
.mp-src{display:grid;grid-template-columns:minmax(120px,1.2fr) 3fr auto;gap:.5rem;align-items:center;font-size:.82rem;margin:.35rem 0}
.mp-src i{display:block;height:9px;border-radius:5px;background:var(--green,#08472F)}
.mp-note{font-size:.76rem;color:var(--muted);background:var(--card);border:1px dashed var(--border);border-radius:10px;padding:.55rem .8rem;margin:.6rem 0}
.mp-tbl{width:100%;border-collapse:collapse;font-size:.82rem}.mp-tbl th,.mp-tbl td{text-align:left;padding:.4rem .5rem;border-bottom:1px solid var(--border)}
.mp-scroll{overflow-x:auto}
@media(max-width:560px){.mp-src{grid-template-columns:1fr auto}.mp-src>div:nth-child(2){grid-column:1/-1;order:3}.mp-card .v{font-size:1.45rem}}
</style>

<div class="page-header"><div class="container">
  <h1 style="font-family:'Fraunces',serif;font-weight:900;font-size:2rem;">📈 <?= t('Marketing Performance','Performance Marketing') ?></h1>
  <p style="color:var(--muted);font-size:.85rem;margin-top:.3rem;"><?= t('Audience activity and business outcomes for your listing. Your listing quality score is shown separately at the bottom.','Activité de l\'audience et résultats pour votre annonce.') ?></p>
</div></div>
<section class="page-section"><div class="container mp-wrap">

<?php if (!$myListings): ?>
  <div class="listing-widget"><h4><?= t('No approved listing yet','Aucune annonce approuvée') ?></h4><p style="font-size:.9rem;"><?= t('Marketing Performance appears once you have an approved listing.','La performance marketing apparaît dès que votre annonce est approuvée.') ?></p><a class="btn btn-primary btn-sm" href="<?= e(SITE_URL) ?>/add-listing"><?= t('Add a listing','Ajouter une annonce') ?></a></div>
<?php elseif (!$l): ?>
  <div class="listing-widget"><h4><?= t('Listing not found','Annonce introuvable') ?></h4><p style="font-size:.9rem;"><?= t('You can only view your own listings.','Vous ne pouvez voir que vos propres annonces.') ?></p></div>
<?php elseif (!$ready): ?>
  <div class="listing-widget"><h4><?= t('Not available yet','Pas encore disponible') ?></h4><p style="font-size:.9rem;"><?= t('Marketing tracking is being set up on this site. Please check back soon.','Le suivi marketing est en cours de mise en place.') ?></p></div>
<?php else:
  $defs = mpMetricDefs();
  $metric = function (string $k) use ($defs, $cur, $prev, $compare, $implOk) {
      [$label, $def, $types] = $defs[$k];
      if ($k === 'impressions' && !$implOk) return ['label' => $label, 'def' => $def, 'na' => 'Not tracked yet', 'cur' => null];
      return ['label' => $label, 'def' => $def, 'cur' => mpSum($cur, $types), 'prev' => $compare ? mpSum($prev, $types) : null];
  };
?>

<form method="GET" class="mp-bar" id="mpForm">
  <div style="flex:1 1 220px;min-width:0;"><label for="mpL"><?= t('Business','Entreprise') ?></label>
    <select name="listing_id" id="mpL" style="width:100%" onchange="this.form.submit()"><?php foreach ($myListings as $ml): ?><option value="<?= (int)$ml['id'] ?>" <?= (int)$ml['id'] === $lid ? 'selected' : '' ?>><?= e($ml['title']) ?></option><?php endforeach; ?></select></div>
  <div><label for="mpR"><?= t('Period','Période') ?></label>
    <select name="range" id="mpR" onchange="mpToggle();this.form.submit()"><?php foreach (mpPresets() as $k => $lbl): ?><option value="<?= e($k) ?>" <?= $R['preset'] === $k ? 'selected' : '' ?>><?= e($lbl) ?></option><?php endforeach; ?></select></div>
  <div class="mp-custom" <?= $R['preset'] === 'custom' ? '' : 'hidden' ?>><label for="mpF"><?= t('From','Du') ?></label><input type="date" id="mpF" name="from" value="<?= e($R['from']) ?>" max="<?= e(date('Y-m-d')) ?>"></div>
  <div class="mp-custom" <?= $R['preset'] === 'custom' ? '' : 'hidden' ?>><label for="mpT"><?= t('To','Au') ?></label><input type="date" id="mpT" name="to" value="<?= e($R['to']) ?>" max="<?= e(date('Y-m-d')) ?>"></div>
  <div><label for="mpG"><?= t('Charts by','Graphiques par') ?></label><select name="gran" id="mpG"><option value="day" <?= $gran === 'day' ? 'selected' : '' ?>><?= t('Day','Jour') ?></option><option value="week" <?= $gran === 'week' ? 'selected' : '' ?>><?= t('Week','Semaine') ?></option></select></div>
  <div><label style="display:flex;gap:.35rem;align-items:center;font-size:.8rem;color:var(--text);"><input type="hidden" name="compare" value="0"><input type="checkbox" name="compare" value="1" <?= $compare ? 'checked' : '' ?>> <?= t('Compare with previous period','Comparer à la période précédente') ?></label></div>
  <div><button class="btn btn-primary btn-sm" type="submit"><?= t('Apply','Appliquer') ?></button></div>
</form>
<script>function mpToggle(){var c=document.getElementById('mpR').value==='custom';document.querySelectorAll('.mp-custom').forEach(function(e){e.hidden=!c});}</script>

<div class="mp-sub" style="margin-top:.2rem;">
  <b><?= e($R['label']) ?></b> (<?= (int)$R['days'] ?> <?= $R['days'] == 1 ? 'day' : 'days' ?>)<?= $compare ? ' · compared with ' . e($R['prev_label']) : '' ?>
  <?php if ($since && $R['from'] < $since): ?> · <span style="color:#b45309;">Tracking data for this business begins <?= e(date('j M Y', strtotime($since))) ?>; earlier days show no data rather than zero activity.</span><?php endif; ?>
  <?php if ($sync['remaining'] > 0): ?> · <span style="color:#b45309;">Importing older history (<?= number_format($sync['remaining']) ?> records left) — figures will keep filling in.</span><?php endif; ?>
</div>

<nav class="mp-tabs" aria-label="Sections">
  <a href="#overview"><?= t('Overview','Aperçu') ?></a><a href="#traffic"><?= t('Traffic & Discovery','Trafic') ?></a><a href="#campaigns"><?= t('Campaigns','Campagnes') ?></a>
  <a href="#engagement"><?= t('Customer Engagement','Engagement') ?></a><a href="#conversion"><?= t('Conversion Performance','Conversions') ?></a><a href="#reports"><?= t('Reports','Rapports') ?></a>
</nav>

<!-- 1. OVERVIEW -->
<h2 class="mp-sec" id="overview"><?= t('Overview','Aperçu') ?></h2>
<div class="mp-sub"><?= t('Key activity for','Activité clé pour') ?> <?= e($R['label']) ?>.</div>
<div class="mp-grid">
<?php foreach (array_keys($defs) as $k): $m = $metric($k); ?>
  <div class="mp-card"><div class="l"><?= e($m['label']) ?></div>
    <?php if ($m['cur'] === null): ?><div class="v na"><?= e($m['na']) ?></div><div class="d mp-flat">Search tracking is not live yet — no figure is shown rather than a misleading 0.</div>
    <?php else: $d = $compare ? mpDelta($m['cur'], (int)$m['prev']) : null; ?>
      <div class="v"><?= $num($m['cur']) ?></div>
      <?php if ($d): ?><div class="d <?= $d['dir'] > 0 ? 'mp-up' : ($d['dir'] < 0 ? 'mp-down' : 'mp-flat') ?>"><?= e($d['text']) ?> <span class="mp-flat">vs <?= $num($m['prev']) ?> before</span></div><?php endif; ?>
    <?php endif; ?>
    <div class="def"><?= e($m['def']) ?></div></div>
<?php endforeach; ?>
  <div class="mp-card" style="opacity:.8"><div class="l">Social reach</div><div class="v na">Not connected</div><div class="def">Appears when a social media account is linked to 237Biz.</div></div>
  <div class="mp-card" style="opacity:.8"><div class="l">Social engagement</div><div class="v na">Not connected</div><div class="def">Appears when a social media account is linked to 237Biz.</div></div>
</div>

<!-- 2. TRAFFIC & DISCOVERY -->
<h2 class="mp-sec" id="traffic"><?= t('Traffic & Discovery','Trafic & Découverte') ?></h2>
<div class="mp-sub"><?= t('How people found your listing.','Comment les visiteurs ont trouvé votre annonce.') ?></div>
<?php
 $chart = function (string $title, array $types, string $color, bool $withCompare = true) use ($dCur, $dPrev, $R, $gran, $compare) {
     [$lab, $val] = mpBuckets($dCur, $types, $R['from'], $R['to'], $gran);
     $cmp = null;
     if ($compare && $withCompare) { [, $pv] = mpBuckets($dPrev, $types, $R['prev_from'], $R['prev_to'], $gran); $cmp = array_slice(array_pad($pv, count($val), 0), 0, count($val)); }
     echo '<div class="mp-box"><h4>' . e($title) . ' <span style="font-weight:400;font-size:.72rem;color:var(--muted);">· total ' . number_format(array_sum($val)) . '</span></h4>';
     echo array_sum($val) + array_sum($cmp ?? []) === 0 ? '<p style="font-size:.82rem;color:var(--muted);margin:1.2rem 0;">No activity recorded in this period.</p>' : mpChart($lab, [$title => $val], [$color], $cmp, $title);
     echo '</div>';
 };
 $src = mpSources($lid, $R['from'], $R['to']);
?>
<div class="mp-two">
  <?php $chart('Listing views', ['listing_view'], '#08472F'); ?>
  <div class="mp-box"><h4>Traffic sources <span style="font-weight:400;font-size:.72rem;color:var(--muted);">· <?= $num($src['total']) ?> listing views</span></h4>
    <?php if (!$src['total']): ?><p style="font-size:.82rem;color:var(--muted);margin:1.2rem 0;">No listing views recorded in this period.</p>
    <?php else: foreach ($src['rows'] as $r): $p = round($r['count'] / $src['total'] * 100, 1); ?>
      <div class="mp-src"><span><?= e($r['label']) ?></span><div style="background:rgba(127,127,127,.15);border-radius:5px;"><i style="width:<?= max(2, $p) ?>%"></i></div><b><?= $num($r['count']) ?> <span style="font-weight:400;color:var(--muted);">(<?= $p ?>%)</span></b></div>
    <?php endforeach; endif; ?>
    <p class="mp-sub" style="margin:.6rem 0 0;">Visits without a recognisable referrer or tag are shown as Direct / unknown — never guessed.</p>
  </div>
</div>
<div class="mp-two" style="margin-top:.8rem;">
  <div class="mp-box"><h4>Traffic trend <span style="font-weight:400;font-size:.72rem;color:var(--muted);">· views vs campaign &amp; QR visits</span></h4>
    <?php [$lab, $v1] = mpBuckets($dCur, ['listing_view'], $R['from'], $R['to'], $gran); [, $v2] = mpBuckets($dCur, ['campaign_visit', 'qr_scan'], $R['from'], $R['to'], $gran);
    echo array_sum($v1) + array_sum($v2) === 0 ? '<p style="font-size:.82rem;color:var(--muted);margin:1.2rem 0;">No activity recorded in this period.</p>' : mpChart($lab, ['Listing views' => $v1, 'Campaign & QR visits' => $v2], ['#08472F', '#d97706'], null, 'Traffic trend'); ?>
    <p class="mp-sub" style="margin:.3rem 0 0;"><span style="color:#08472F">●</span> Listing views &nbsp; <span style="color:#d97706">●</span> Campaign &amp; QR visits (these are also counted in listing views)</p></div>
  <?php $chart('WhatsApp clicks', ['whatsapp_click'], '#25D366'); ?>
</div>

<!-- 3. CAMPAIGNS -->
<h2 class="mp-sec" id="campaigns"><?= t('Campaigns','Campagnes') ?></h2>
<?php
 $camps = mcReady() ? mcList($u, ['business_id' => $lid]) : [];
 $cv = $cur['campaign_visit'] ?? 0; $cq = $cur['qr_scan'] ?? 0;
?>
<div class="mp-sub">Results from tracked campaign links and QR codes in <?= e($R['label']) ?>.</div>
<div class="mp-two">
  <div class="mp-box"><h4>Campaign performance trend</h4>
    <?php [$lab, $a1] = mpBuckets($dCur, ['campaign_visit'], $R['from'], $R['to'], $gran); [, $a2] = mpBuckets($dCur, ['qr_scan'], $R['from'], $R['to'], $gran);
    echo array_sum($a1) + array_sum($a2) === 0 ? '<p style="font-size:.82rem;color:var(--muted);margin:1.2rem 0;">No campaign visits in this period.</p>' : mpChart($lab, ['Campaign link visits' => $a1, 'QR scans' => $a2], ['#08472F', '#d97706'], null, 'Campaign trend'); ?>
    <p class="mp-sub" style="margin:.3rem 0 0;"><span style="color:#08472F">●</span> Link visits (<?= $num($cv) ?>) &nbsp; <span style="color:#d97706">●</span> QR scans (<?= $num($cq) ?>)</p></div>
  <div class="mp-box"><h4>Campaigns for this business</h4>
  <?php if (!$camps): ?><p style="font-size:.85rem;color:var(--muted);">No campaigns yet. Campaigns run for your business by 237Biz or your marketing partner will appear here.</p>
  <?php else: ?><div class="mp-scroll"><table class="mp-tbl"><thead><tr><th>Campaign</th><th>Status</th><th>Visits</th><th>QR</th><th>Enquiries</th><th>Bookings</th><th>Cost / enquiry</th></tr></thead><tbody>
    <?php foreach (array_slice($camps, 0, 15) as $c): $cs = mcStats($c, $R['from'], $R['to']); ?>
      <tr><td><a href="<?= e(SITE_URL) ?>/campaign-performance.php?id=<?= (int)$c['id'] ?>&amp;from=<?= e($R['from']) ?>&amp;to=<?= e($R['to']) ?>"><?= e($c['name']) ?></a></td>
          <td><?= e(mcStatuses()[$c['status']] ?? $c['status']) ?></td><td><?= $num($cs['visits']['total'] - $cs['visits']['qr_scans']) ?></td><td><?= $num($cs['visits']['qr_scans']) ?></td>
          <td><?= $num($cs['headline']['enquiries']) ?></td><td><?= $num($cs['headline']['booking_requests']) ?></td>
          <td><?= $cs['cost']['cost_per_enquiry'] === null ? '—' : number_format($cs['cost']['cost_per_enquiry'], 2) . ' ' . e($c['currency']) ?></td></tr>
    <?php endforeach; ?></tbody></table></div>
    <p class="mp-sub" style="margin:.5rem 0 0;">Enquiries and bookings are credited by last touch within the visitor's same-day session. Open a campaign for first-touch and assisted views.</p>
  <?php endif; ?></div>
</div>

<!-- 4. CUSTOMER ENGAGEMENT -->
<h2 class="mp-sec" id="engagement"><?= t('Customer Engagement','Engagement client') ?></h2>
<div class="mp-sub">What visitors did on your listing.</div>
<div class="mp-two">
  <div class="mp-box"><h4>Engagement actions</h4><div class="mp-scroll"><table class="mp-tbl"><thead><tr><th>Action</th><th>This period</th><?php if ($compare): ?><th>Previous</th><th>Change</th><?php endif; ?></tr></thead><tbody>
    <?php foreach (mpEngagementDefs() as $ty => $lbl): $c1 = $cur[$ty] ?? 0; $c0 = $prev[$ty] ?? 0; $dl = mpDelta($c1, $c0); ?>
      <tr><td><?= e($lbl) ?></td><td><b><?= $num($c1) ?></b></td><?php if ($compare): ?><td><?= $num($c0) ?></td><td class="<?= $dl['dir'] > 0 ? 'mp-up' : ($dl['dir'] < 0 ? 'mp-down' : 'mp-flat') ?>"><?= e($dl['text']) ?></td><?php endif; ?></tr>
    <?php endforeach; ?></tbody></table></div></div>
  <?php $chart('Contact clicks (WhatsApp, phone, website, email, directions)', ['whatsapp_click', 'phone_click', 'website_click', 'email_click', 'directions_click'], '#0e7490'); ?>
</div>

<!-- 5. CONVERSION -->
<h2 class="mp-sec" id="conversion"><?= t('Conversion Performance','Performance de conversion') ?></h2>
<?php
 $views = $cur['listing_view'] ?? 0; $enq = $cur['enquiry_submit'] ?? 0; $bk = $cur['booking_request'] ?? 0;
 $contact = mpSum($cur, ['whatsapp_click', 'phone_click', 'website_click', 'email_click']);
 $red = mpRedemptions($lid, $R['from'], $R['to']);
 $rates = [['Enquiry rate', mpRatio($enq, $views), 'Enquiries per 100 listing views.'], ['Booking request rate', mpRatio($bk, $views), 'Booking requests per 100 listing views.'],
           ['Contact click rate', mpRatio($contact, $views), 'WhatsApp, phone, website and email clicks per 100 listing views.']];
?>
<div class="mp-sub">Outcomes in <?= e($R['label']) ?>. Rates are shown only when there are listing views to divide by.</div>
<div class="mp-grid">
  <div class="mp-card"><div class="l">Enquiries</div><div class="v"><?= $num($enq) ?></div><div class="def">Enquiry forms submitted.</div></div>
  <div class="mp-card"><div class="l">Booking requests</div><div class="v"><?= $num($bk) ?></div><div class="def">Booking forms submitted.</div></div>
  <div class="mp-card"><div class="l">Offer redemptions</div><?php if ($red === null): ?><div class="v na">Not tracked yet</div><?php else: ?><div class="v"><?= $num($red) ?></div><?php endif; ?><div class="def">Offer codes confirmed at the till for this business.</div></div>
  <?php foreach ($rates as [$lbl, $val, $dfn]): ?><div class="mp-card"><div class="l"><?= e($lbl) ?></div><div class="v <?= $val === null ? 'na' : '' ?>"><?= $val === null ? 'No views to measure' : e($pctf($val)) ?></div><div class="def"><?= e($dfn) ?></div></div><?php endforeach; ?>
</div>
<div class="mp-two" style="margin-top:.8rem;">
  <?php $chart('Enquiries', ['enquiry_submit'], '#7c3aed'); $chart('Booking requests', ['booking_request'], '#db2777'); ?>
</div>

<!-- 6. REPORTS -->
<h2 class="mp-sec" id="reports"><?= t('Reports','Rapports') ?></h2>
<div class="mp-two">
  <div class="mp-box"><h4>Download</h4>
    <p style="font-size:.85rem;margin:.2rem 0 .7rem;">Daily figures for <?= e($R['label']) ?> as a spreadsheet-ready CSV.</p>
    <a class="btn btn-primary btn-sm" href="<?= e($qs(['export' => 'csv'])) ?>">Download CSV</a>
    <?php if ($camps): ?><p style="font-size:.78rem;color:var(--muted);margin:.8rem 0 0;">Campaign data for other tools: <a href="<?= e(SITE_URL) ?>/api/campaigns/report?business_id=<?= (int)$lid ?>">JSON report</a>.</p><?php endif; ?></div>
  <div class="mp-box"><h4>Data notes</h4><ul style="font-size:.8rem;margin:.2rem 0 0 1rem;line-height:1.5;color:var(--muted);">
    <li>Figures come from the validated analytics event store; bots and visitors who opt out of tracking are excluded.</li>
    <li>Counts are events, not people. Repeat taps by the same visitor within 10 minutes count once.</li>
    <li>Tracking data for this business begins <?= $since ? e(date('j M Y', strtotime($since))) : 'when the first event is recorded' ?>.</li>
    <li>Impressions and social figures appear only when that tracking exists — they are never shown as 0 when unknown.</li>
    <li>Raw events are kept for <?= (int)ANALYTICS_RETENTION_MONTHS ?> months.</li></ul></div>
</div>
<div class="mp-box" style="margin-top:.8rem;"><h4>Metric definitions</h4><div class="mp-scroll"><table class="mp-tbl"><tbody>
  <?php foreach ($defs as $k => $d): ?><tr><td style="white-space:nowrap;"><b><?= e($d[0]) ?></b></td><td style="color:var(--muted);"><?= e($d[1]) ?></td></tr><?php endforeach; ?>
</tbody></table></div></div>

<!-- LISTING QUALITY (separate from marketing) -->
<?php
 $ps = null;
 try { $q = db()->prepare("SELECT score_pct, last_calculated FROM listing_profile_scores WHERE listing_id=?"); $q->execute([$lid]); $ps = $q->fetch(PDO::FETCH_ASSOC) ?: null; } catch (Throwable $e) {}
?>
<h2 class="mp-sec" id="quality">Listing quality <span style="font-size:.8rem;font-family:inherit;color:var(--muted);">— separate from marketing performance</span></h2>
<div class="mp-box" style="display:flex;gap:1rem;align-items:center;flex-wrap:wrap;">
  <div style="font-size:2rem;font-weight:700;"><?= $ps ? (int)$ps['score_pct'] . '%' : '—' ?></div>
  <div style="flex:1 1 240px;font-size:.82rem;color:var(--muted);">Profile completeness score. It measures how complete your listing is, not how much audience activity you get, so it is not part of any figure above.
    <?= $ps && $ps['last_calculated'] ? ' Last updated ' . e(date('j M Y', strtotime($ps['last_calculated']))) . '.' : '' ?></div>
  <a class="btn btn-outline btn-sm" href="<?= e(SITE_URL) ?>/analytics?listing_id=<?= (int)$lid ?>">View profile score &amp; tips</a>
</div>
<?php endif; ?>
</div></section>
<?php require_once __DIR__ . '/includes/footer.php'; ?>
