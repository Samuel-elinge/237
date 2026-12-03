<?php
/**
 * sales-performance.php — Enquiries, bookings, sales and revenue by source and campaign (Phase 6)
 * URL: /sales-performance  (?listing_id=N&range=30d)
 */
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/marketing-dashboard.php';
require_once __DIR__ . '/includes/leads.php';
requireLogin();
$u = currentUser();
$isAdmin = in_array($u['role'] ?? '', ['admin', 'operations_admin'], true);
if ($isAdmin) $myListings = db()->query("SELECT id,title FROM listings WHERE status='approved' ORDER BY title LIMIT 800")->fetchAll(PDO::FETCH_ASSOC);
else { $st = db()->prepare("SELECT id,title FROM listings WHERE user_id=? AND status='approved' ORDER BY featured DESC, title"); $st->execute([$u['id']]); $myListings = $st->fetchAll(PDO::FETCH_ASSOC); }
$lid = (int)($_GET['listing_id'] ?? ($myListings[0]['id'] ?? 0));
$l = null; foreach ($myListings as $ml) if ((int)$ml['id'] === $lid) { $l = $ml; break; }
if ($l && !leadCanManage($lid)) $l = null;
$ready = leadsReady();
$R = mpResolveRange($_GET);
$M = null;
if ($ready && $l) { leadsSync($lid); $M = leadMetrics($lid, $R['from'], $R['to']); }

// CSV export of the leads in the period
if ($M && ($_GET['export'] ?? '') === 'csv') {
    header('Content-Type: text/csv; charset=utf-8'); header('Content-Disposition: attachment; filename="leads-' . $lid . '-' . $R['from'] . '_' . $R['to'] . '.csv"');
    $o = fopen('php://output', 'w'); fputcsv($o, ['lead_ref', 'enquiry_date', 'source', 'campaign', 'type', 'status', 'outcome', 'sales_completed']);
    foreach (leadList($lid, ['from' => $R['from'], 'to' => $R['to']], 5000) as $r) fputcsv($o, [$r['lead_ref'], $r['enquiry_date'], $r['source'], $r['campaign_code'], $r['enquiry_type'], $r['status'], $r['outcome'], $r['sales_completed']]);
    exit;
}
$statuses = leadStatuses(); $sources = leadSources();
$lab = fn(array $x) => t($x[0], $x[1]);
$moneyList = function (array $byCur, string $key = 'v') { if (!$byCur) return '<span class="sp-na">—</span>'; $o = []; foreach ($byCur as $c => $x) $o[] = e(leadMoney((float)(is_array($x) ? $x[$key] : $x), $c)); return implode('<br>', $o); };
$pageTitle = t('Sales Performance', 'Performance des ventes') . ' — 237Biz';
require_once __DIR__ . '/includes/header.php';
?>
<style>
.sp-wrap{max-width:1100px;margin:0 auto}.sp-bar{display:flex;gap:.6rem;flex-wrap:wrap;align-items:flex-end;background:var(--card);border:1px solid var(--border);border-radius:12px;padding:.8rem 1rem;margin-bottom:1rem}
.sp-bar label{font-size:.7rem;color:var(--muted);display:block;margin-bottom:.15rem}.sp-sec{margin:1.6rem 0 .3rem;font-family:'Fraunces',serif;font-size:1.3rem}.sp-sub{font-size:.78rem;color:var(--muted);margin:0 0 .7rem}
.sp-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(190px,1fr));gap:.6rem;margin-bottom:.8rem}
.sp-k{background:var(--card);border:1px solid var(--border);border-radius:12px;padding:.7rem .9rem;min-width:0}.sp-k .l{font-size:.72rem;color:var(--muted)}.sp-k .v{font-size:1.55rem;font-weight:700;line-height:1.25}.sp-k .s{font-size:.72rem;color:var(--muted)}
.sp-card{background:var(--card);border:1px solid var(--border);border-radius:12px;padding:.8rem 1rem;min-width:0;overflow-x:auto;margin-bottom:.8rem}.sp-card table{min-width:560px;width:100%}
.sp-na{color:var(--muted);font-weight:600;font-size:.9rem}.sp-note{font-size:.76rem;color:var(--muted);margin-top:.4rem;line-height:1.5}
.sp-fun{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:.4rem;align-items:stretch}.sp-fun>div{border:1px solid var(--border);border-radius:10px;padding:.6rem .7rem}.sp-fun b{font-size:1.3rem;display:block}.sp-fun span{font-size:.72rem;color:var(--muted)}
</style>
<section class="page-section"><div class="container sp-wrap">
  <h1 style="font-family:'Fraunces',serif;font-weight:900;font-size:1.8rem;">💼 <?= t('Sales Performance', 'Performance des ventes') ?></h1>
<?php if (!$ready): ?><div class="listing-widget"><p><?= t('Lead tracking is being set up.', 'Le suivi est en cours de configuration.') ?></p></div>
<?php elseif (!$l): ?><div class="listing-widget"><p><?= t('You need an approved business listing.', 'Vous avez besoin d\'une fiche approuvée.') ?></p></div>
<?php else: $L = $M['leads']; $B = $M['bookings']; $W = $M['whatsapp']; ?>
  <form class="sp-bar" method="GET">
    <?php if (count($myListings) > 1): ?><div><label><?= t('Business', 'Entreprise') ?></label><select name="listing_id" onchange="this.form.submit()"><?php foreach ($myListings as $ml): ?><option value="<?= (int)$ml['id'] ?>" <?= (int)$ml['id'] === $lid ? 'selected' : '' ?>><?= e($ml['title']) ?></option><?php endforeach; ?></select></div><?php else: ?><input type="hidden" name="listing_id" value="<?= $lid ?>"><?php endif; ?>
    <div><label><?= t('Period', 'Période') ?></label><select name="range" onchange="this.form.submit()"><?php foreach (['7d', '30d', '90d', 'this_month', 'prev_month'] as $p): ?><option value="<?= $p ?>" <?= $R['preset'] === $p ? 'selected' : '' ?>><?= e(mpPresets()[$p]) ?></option><?php endforeach; ?></select></div>
    <div style="margin-left:auto;display:flex;gap:.4rem;flex-wrap:wrap;"><a class="btn btn-outline btn-sm" href="<?= SITE_URL ?>/leads?listing_id=<?= $lid ?>">🤝 <?= t('Manage leads', 'Gérer les prospects') ?></a><a class="btn btn-outline btn-sm" href="?<?= e(http_build_query(['listing_id' => $lid, 'range' => $R['preset'], 'export' => 'csv'])) ?>">⬇ CSV</a></div>
  </form>
  <p class="sp-note" style="margin-top:-.2rem;"><?= e($R['label']) ?>. <?= t('Lead figures count leads whose enquiry date is in this period. Revenue counts completed sales by sale date. Sales and outcomes are reported by the business and have not been independently verified.', 'Les prospects comptés ont une date de demande dans la période. Le chiffre d\'affaires compte les ventes terminées par date de vente. Les ventes sont déclarées par l\'entreprise.') ?></p>

  <h2 class="sp-sec"><?= t('Enquiries & conversion', 'Demandes et conversion') ?></h2>
  <div class="sp-grid">
    <div class="sp-k"><div class="l"><?= t('Total enquiries', 'Total des demandes') ?></div><div class="v"><?= $L['total'] ?></div><div class="s"><?= $L['open_n'] ?> <?= t('still open', 'encore ouvertes') ?></div></div>
    <div class="sp-k"><div class="l"><?= t('Qualified leads', 'Prospects qualifiés') ?></div><div class="v"><?= $L['qualified'] ?></div><div class="s"><?= e(leadRateText($L['qualified'], $L['total'])) ?></div></div>
    <div class="sp-k"><div class="l"><?= t('Converted leads', 'Prospects convertis') ?></div><div class="v"><?= $L['converted'] ?></div><div class="s"><?= $L['converted_no_sale'] ?> <?= t('with no sale recorded', 'sans vente enregistrée') ?></div></div>
    <div class="sp-k"><div class="l"><?= t('Lost enquiries', 'Demandes perdues') ?></div><div class="v"><?= $L['lost'] ?></div></div>
    <div class="sp-k"><div class="l"><?= t('Lead conversion rate', 'Taux de conversion') ?></div><?php $cr = leadRate($L['converted'], $L['total']); ?><?php if ($cr !== null): ?><div class="v"><?= number_format($cr, 1) ?>%</div><div class="s"><?= $L['converted'] ?> <?= t('of', 'sur') ?> <?= $L['total'] ?> <?= t('enquiries', 'demandes') ?></div><?php else: ?><div class="sp-na"><?= t('n/a — no enquiries', 'n/d — aucune demande') ?></div><?php endif; ?></div>
    <div class="sp-k"><div class="l"><?= t('Win rate of closed leads', 'Taux de réussite (clôturés)') ?></div><?php $cw = $L['converted'] + $L['lost']; $wr = leadRate($L['converted'], $cw); ?><?php if ($wr !== null): ?><div class="v"><?= number_format($wr, 1) ?>%</div><div class="s"><?= $L['converted'] ?> <?= t('won of', 'gagnés sur') ?> <?= $cw ?> <?= t('closed', 'clôturés') ?></div><?php else: ?><div class="sp-na"><?= t('n/a — none closed yet', 'n/d — aucun clôturé') ?></div><?php endif; ?></div>
  </div>
  <?php if ($L['open_n'] > 0): ?><div class="sp-note"><?= t('The conversion rate will rise as open enquiries are resolved — recent leads have not had time to convert.', 'Le taux augmentera quand les demandes ouvertes seront traitées.') ?></div><?php endif; ?>

  <h2 class="sp-sec"><?= t('Revenue', 'Chiffre d\'affaires') ?></h2><div class="sp-sub"><?= t('Reported by you, completed sales only. Each currency is shown separately — they are never added together.', 'Déclaré par vous, ventes terminées uniquement. Chaque devise est séparée.') ?></div>
  <div class="sp-grid">
    <div class="sp-k"><div class="l"><?= t('Reported revenue', 'CA déclaré') ?></div><div class="v" style="font-size:1.15rem;"><?= $moneyList($M['revenue']) ?></div><div class="s"><?= (int)$M['sales_count']['completed'] ?> <?= t('completed sales', 'ventes terminées') ?></div></div>
    <div class="sp-k"><div class="l"><?= t('Average sale value', 'Valeur moyenne') ?></div><div class="v" style="font-size:1.15rem;"><?= $moneyList($M['revenue'], 'avg') ?></div></div>
    <div class="sp-k"><div class="l"><?= t('Campaign-attributed revenue', 'CA attribué aux campagnes') ?></div><div class="v" style="font-size:1.15rem;"><?= $moneyList($M['camp_revenue']) ?></div><div class="s"><?= t('Sales from leads linked to a campaign', 'Ventes de prospects liés à une campagne') ?></div></div>
    <div class="sp-k"><div class="l"><?= t('Expected (not yet completed)', 'Attendu (non terminé)') ?></div><div class="v" style="font-size:1.15rem;"><?= $moneyList($M['pipeline']) ?></div><div class="s"><?= (int)$M['sales_count']['pending'] + (int)$M['sales_count']['confirmed'] ?> <?= t('pending / confirmed', 'en attente / confirmées') ?></div></div>
  </div>

  <h2 class="sp-sec"><?= t('Bookings', 'Réservations') ?></h2><div class="sp-sub"><?= t('From the 237Biz booking system — requests made in this period, with their status as it stands today. Booking source is the 237Biz booking page.', 'Depuis le système de réservation 237Biz — demandes faites sur la période, avec leur statut actuel.') ?></div>
  <div class="sp-grid">
    <div class="sp-k"><div class="l"><?= t('Booking requests', 'Demandes de réservation') ?></div><div class="v"><?= $B['req'] ?></div><div class="s"><?= $B['pending'] ?> <?= t('awaiting reply', 'en attente') ?></div></div>
    <div class="sp-k"><div class="l"><?= t('Confirmed bookings', 'Réservations confirmées') ?></div><div class="v"><?= $B['confirmed'] ?></div><div class="s"><?= e(leadRateText($B['confirmed'], $B['req'])) ?></div></div>
    <div class="sp-k"><div class="l"><?= t('Cancelled bookings', 'Réservations annulées') ?></div><div class="v"><?= $B['cancelled'] ?></div></div>
    <div class="sp-k"><div class="l"><?= t('Completed bookings', 'Réservations réalisées') ?></div><div class="v"><?= $B['completed'] ?></div><div class="s"><?= e(leadRateText($B['completed'], $B['confirmed'])) ?> <?= t('of confirmed', 'des confirmées') ?></div></div>
  </div>
  <?php if ($B['by_campaign'] && count($B['by_campaign']) > 0): ?><div class="sp-card"><table class="data-table"><thead><tr><th><?= t('Campaign', 'Campagne') ?></th><th><?= t('Requests', 'Demandes') ?></th><th><?= t('Confirmed', 'Confirmées') ?></th><th><?= t('Cancelled', 'Annulées') ?></th><th><?= t('Completed', 'Réalisées') ?></th></tr></thead><tbody>
    <?php foreach ($B['by_campaign'] as $r): ?><tr><td><?= $r['campaign_id'] ? e($r['name']) : '<span class="sp-na">' . t('No campaign linked', 'Aucune campagne') . '</span>' ?></td><td><?= (int)$r['req'] ?></td><td><?= (int)$r['confirmed'] ?></td><td><?= (int)$r['cancelled'] ?></td><td><?= (int)$r['completed'] ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?>
  <div class="sp-note"><?= t('"Completed" is confirmed by you on the lead (Leads → open the lead → "Booking took place"). Confirmed bookings include the completed ones.', '« Réalisée » est confirmé par vous sur le prospect. Les confirmées incluent les réalisées.') ?></div>

  <h2 class="sp-sec">💬 <?= t('WhatsApp: from click to sale', 'WhatsApp : du clic à la vente') ?></h2>
  <div class="sp-sub"><?= t('A click on your WhatsApp button shows interest only — it does not prove a conversation happened, and a conversation does not prove a sale. Each step below is counted separately; clicks are not turned into a conversion rate because they are not people or enquiries.', 'Un clic WhatsApp montre un intérêt, pas une conversation, et une conversation ne prouve pas une vente. Chaque étape est comptée séparément.') ?></div>
  <div class="sp-fun">
    <div><b><?= $W['clicks'] ?></b><span><?= t('WhatsApp button clicks (237Biz listing)', 'Clics WhatsApp (fiche 237Biz)') ?></span></div>
    <div><b><?= $W['enquiries'] ?></b><span><?= t('Confirmed WhatsApp enquiries (added by you)', 'Demandes WhatsApp confirmées (ajoutées par vous)') ?></span></div>
    <div><b><?= $W['qualified'] ?></b><span><?= t('Qualified', 'Qualifiées') ?> — <?= e(leadRateText($W['qualified'], $W['enquiries'])) ?></span></div>
    <div><b><?= $W['sales'] ?></b><span><?= t('Confirmed sales', 'Ventes confirmées') ?> — <?= e(leadRateText($W['converted'], $W['enquiries'])) ?> <?= t('of enquiries converted', 'des demandes converties') ?></span></div>
  </div>
  <div class="sp-note"><?= $W['clicks'] > 0 && $W['enquiries'] === 0 ? t('You had WhatsApp clicks but no WhatsApp enquiries recorded. Add the conversations that led somewhere under Leads so this funnel is complete.', 'Des clics mais aucune demande WhatsApp enregistrée. Ajoutez les conversations dans Prospects.') : t('WhatsApp conversations will be linked automatically if an authorised WhatsApp integration is connected in future. Until then, record them under Leads.', 'Les conversations pourront être liées automatiquement avec une intégration WhatsApp autorisée. En attendant, enregistrez-les dans Prospects.') ?></div>

  <h2 class="sp-sec"><?= t('By source', 'Par source') ?></h2>
  <div class="sp-card"><table class="data-table"><thead><tr><th><?= t('Source', 'Source') ?></th><th><?= t('Enquiries', 'Demandes') ?></th><th><?= t('Qualified', 'Qualifiés') ?></th><th><?= t('Converted', 'Convertis') ?></th><th><?= t('Lost', 'Perdus') ?></th><th><?= t('Conversion', 'Conversion') ?></th><th><?= t('Revenue', 'CA') ?></th></tr></thead><tbody>
  <?php foreach ($sources as $k => $x): $r = $M['by_source'][$k] ?? null; if (!$r) continue; ?>
    <tr><td><?= e($lab($x)) ?></td><td><?= $r['leads'] ?></td><td><?= $r['qualified'] ?></td><td><?= $r['converted'] ?></td><td><?= $r['lost'] ?></td><td style="font-size:.82rem;"><?= e(leadRateText($r['converted'], $r['leads'])) ?></td><td><?= $moneyList($r['rev']) ?></td></tr>
  <?php endforeach; if (!$M['by_source']): ?><tr><td colspan="7" class="sp-na"><?= t('No leads in this period.', 'Aucun prospect sur cette période.') ?></td></tr><?php endif; ?></tbody></table></div>

  <h2 class="sp-sec"><?= t('By campaign', 'Par campagne') ?></h2><div class="sp-sub"><?= t('Campaign association comes from the visitor\'s campaign link (237Biz enquiries and bookings) or from you. Leads with no campaign are not counted here.', 'L\'association vient du lien de campagne du visiteur ou de vous. Les prospects sans campagne ne sont pas comptés ici.') ?></div>
  <div class="sp-card"><table class="data-table"><thead><tr><th><?= t('Campaign', 'Campagne') ?></th><th><?= t('Leads', 'Prospects') ?></th><th><?= t('Qualified', 'Qualifiés') ?></th><th><?= t('Converted', 'Convertis') ?></th><th><?= t('Conversion', 'Conversion') ?></th><th><?= t('Revenue', 'CA') ?></th><th><?= t('Spend', 'Dépense') ?></th></tr></thead><tbody>
  <?php foreach ($M['by_campaign'] as $c): ?>
    <tr><td><b><?= e($c['name']) ?></b><br><span class="sp-note"><?= e($c['campaign_code']) ?></span></td><td><?= (int)$c['leads'] ?></td><td><?= (int)$c['qualified'] ?></td><td><?= (int)$c['converted'] ?></td><td style="font-size:.82rem;"><?= e(leadRateText((int)$c['converted'], (int)$c['leads'])) ?></td><td><?= $moneyList($c['rev']) ?></td>
      <td style="font-size:.82rem;"><?php if ($c['spend'] !== null && (float)$c['spend'] > 0): ?><?= e(leadMoney((float)$c['spend'], $c['spend_cur'])) ?><?php $same = $c['rev'][$c['spend_cur']] ?? null; if ($same !== null): ?><br><span class="sp-note"><?= t('Revenue ÷ spend', 'CA ÷ dépense') ?>: <?= number_format($same / (float)$c['spend'], 2) ?>×</span><?php endif; ?><?php else: ?><span class="sp-na">—</span><?php endif; ?></td></tr>
  <?php endforeach; if (!$M['by_campaign']): ?><tr><td colspan="7" class="sp-na"><?= t('No campaign-linked leads in this period.', 'Aucun prospect lié à une campagne.') ?></td></tr><?php endif; ?></tbody></table></div>
  <div class="sp-note"><?= t('Revenue ÷ spend is shown only when the sales are in the same currency as the campaign spend, and it is revenue, not profit.', 'Le ratio CA ÷ dépense n\'apparaît que si la devise est identique ; il s\'agit du chiffre d\'affaires, pas du bénéfice.') ?></div>
<?php endif; ?>
</div></section>
<?php require_once __DIR__ . '/includes/footer.php';
