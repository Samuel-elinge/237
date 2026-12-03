<?php
/**
 * leads.php — Lead & sales tracking for a business (Marketing Performance, Phase 6)
 * URL: /leads  (?listing_id=N&status=&source=&range=90d)   Detail: /leads?listing_id=N&lead=ID
 */
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/marketing-dashboard.php';
require_once __DIR__ . '/includes/leads.php';
requireLogin();
$u = currentUser();
$isAdmin = in_array($u['role'] ?? '', ['admin', 'operations_admin'], true);
if ($isAdmin) $myListings = db()->query("SELECT id,title FROM listings WHERE status='approved' ORDER BY title LIMIT 800")->fetchAll(PDO::FETCH_ASSOC);
else { $st = db()->prepare("SELECT id,title FROM listings WHERE user_id=? AND status='approved' ORDER BY featured DESC, title"); $st->execute([$u['id']]); $myListings = $st->fetchAll(PDO::FETCH_ASSOC); }
$lid = (int)($_GET['listing_id'] ?? $_POST['listing_id'] ?? ($myListings[0]['id'] ?? 0));
$l = null; foreach ($myListings as $ml) if ((int)$ml['id'] === $lid) { $l = $ml; break; }
if ($l && !leadCanManage($lid)) $l = null;
$ready = leadsReady();
$statuses = leadStatuses(); $sources = leadSources(); $types = leadTypes();
$base = SITE_URL . '/leads?listing_id=' . $lid;

// ── Actions ─────────────────────────────────────────────────────────────────
if ($ready && $l && $_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $act = $_POST['action'] ?? ''; $leadId = (int)($_POST['lead_id'] ?? 0);
    $lead = $leadId ? leadGet($leadId) : null;
    if ($lead && (int)$lead['business_id'] !== $lid) $lead = null;               // a lead must belong to the business being managed
    $back = $lead ? $base . '&lead=' . $leadId : $base;
    $res = ['ok' => false, 'error' => 'Nothing was changed.'];
    if ($act === 'add_lead') { $res = leadCreateManual($lid, $_POST, $u); if ($res['ok']) $back = $base . '&lead=' . $res['id']; }
    elseif ($lead && $act === 'set_status') $res = leadSetStatus($leadId, (string)($_POST['status'] ?? ''), (int)$u['id'], ['outcome' => $_POST['outcome'] ?? null, 'outcome_note' => $_POST['outcome_note'] ?? null]);
    elseif ($lead && $act === 'update_details') $res = leadUpdateDetails($leadId, array_intersect_key($_POST, array_flip(['assigned_to', 'campaign_id', 'enquiry_type', 'notes'])), $lid);
    elseif ($lead && $act === 'record_sale') $res = leadRecordSale($leadId, $_POST, $u);
    elseif ($lead && $act === 'sale_status') { $chk = db()->prepare("SELECT 1 FROM sales WHERE id=? AND lead_id=?"); $chk->execute([(int)($_POST['sale_id'] ?? 0), $leadId]); $res = $chk->fetchColumn() ? leadSetSaleStatus((int)$_POST['sale_id'], (string)($_POST['sale_status'] ?? ''), $u) : $res; }
    elseif ($lead && $act === 'booking_done') $res = leadMarkBookingCompleted($leadId, ($_POST['done'] ?? '1') === '1');
    flash($res['ok'] ? 'success' : 'error', $res['ok'] ? 'Saved.' : ($res['error'] ?? 'Could not save.'));
    redirect($back);
}

if ($ready && $l) leadsSync($lid);

$_GET['range'] = $_GET['range'] ?? '90d';
$R = mpResolveRange($_GET);
$fStatus = isset($statuses[$_GET['status'] ?? '']) ? $_GET['status'] : '';
$fSource = isset($sources[$_GET['source'] ?? '']) ? $_GET['source'] : '';
$detail = ($ready && $l && !empty($_GET['lead'])) ? leadGet((int)$_GET['lead']) : null;
if ($detail && (int)$detail['business_id'] !== $lid) $detail = null;
$rows = ($ready && $l && !$detail) ? leadList($lid, ['status' => $fStatus, 'source' => $fSource, 'from' => $R['from'], 'to' => $R['to']]) : [];
$campaigns = ($ready && $l) ? leadCampaignOptions($lid) : [];
$assignees = ($ready && $l) ? leadAssigneeOptions($lid) : [];
$pageTitle = t('Leads & Sales', 'Prospects & Ventes') . ' — 237Biz';
$lab = fn(array $x) => t($x[0], $x[1]);
require_once __DIR__ . '/includes/header.php';
?>
<style>
.ld-wrap{max-width:1100px;margin:0 auto}.ld-bar{display:flex;gap:.6rem;flex-wrap:wrap;align-items:flex-end;background:var(--card);border:1px solid var(--border);border-radius:12px;padding:.8rem 1rem;margin-bottom:1rem}
.ld-bar label,.ld-f label{font-size:.7rem;color:var(--muted);display:block;margin-bottom:.15rem}
.ld-card{background:var(--card);border:1px solid var(--border);border-radius:12px;padding:1rem 1.1rem;margin-bottom:.9rem;min-width:0}
.ld-card h3{font-size:1rem;margin:0 0 .6rem}.ld-chip{display:inline-block;font-size:.72rem;font-weight:700;padding:.15rem .55rem;border-radius:99px;color:#fff;white-space:nowrap}
.ld-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:.7rem}.ld-f input,.ld-f select,.ld-f textarea{width:100%;max-width:100%;box-sizing:border-box}
.ld-meta{font-size:.8rem;color:var(--muted);line-height:1.6}.ld-tbl{overflow-x:auto}.ld-tbl table{min-width:760px;width:100%}
.ld-actions{display:flex;gap:.4rem;flex-wrap:wrap}.ld-actions form{margin:0}.ld-note{font-size:.76rem;color:var(--muted);margin-top:.4rem}
details.ld-add summary{cursor:pointer;font-weight:700}
</style>
<section class="page-section"><div class="container ld-wrap">
  <h1 style="font-family:'Fraunces',serif;font-weight:900;font-size:1.8rem;">🤝 <?= t('Leads & Sales', 'Prospects & Ventes') ?></h1>
  <p style="color:var(--muted);font-size:.88rem;margin:.2rem 0 1rem;"><?= t('Every enquiry and booking from 237Biz appears here automatically. Add the ones that reach you another way (phone, WhatsApp, your own website), then record what happened — it is what lets 237Biz show which marketing actually brings business. Figures you enter are your own reports.', 'Chaque demande et réservation 237Biz apparaît ici automatiquement. Ajoutez celles reçues autrement (téléphone, WhatsApp, votre site), puis enregistrez le résultat. Les chiffres saisis sont vos propres déclarations.') ?></p>
<?php if (!$ready): ?><div class="listing-widget"><p><?= t('Lead tracking is being set up. Please check back soon.', 'Le suivi des prospects est en cours de configuration.') ?></p></div>
<?php elseif (!$l): ?><div class="listing-widget"><p><?= t('You need an approved business listing to track leads.', 'Vous avez besoin d\'une fiche approuvée.') ?></p></div>
<?php else: ?>
  <form class="ld-bar" method="GET">
    <?php if (count($myListings) > 1): ?><div class="ld-f"><label><?= t('Business', 'Entreprise') ?></label><select name="listing_id" onchange="this.form.submit()"><?php foreach ($myListings as $ml): ?><option value="<?= (int)$ml['id'] ?>" <?= (int)$ml['id'] === $lid ? 'selected' : '' ?>><?= e($ml['title']) ?></option><?php endforeach; ?></select></div><?php else: ?><input type="hidden" name="listing_id" value="<?= $lid ?>"><?php endif; ?>
    <?php if (!$detail): ?>
    <div class="ld-f"><label><?= t('Period', 'Période') ?></label><select name="range" onchange="this.form.submit()"><?php foreach (['30d', '90d', 'this_month', 'prev_month'] as $p): ?><option value="<?= $p ?>" <?= $R['preset'] === $p ? 'selected' : '' ?>><?= e(mpPresets()[$p]) ?></option><?php endforeach; ?></select></div>
    <div class="ld-f"><label><?= t('Status', 'Statut') ?></label><select name="status" onchange="this.form.submit()"><option value=""><?= t('All', 'Tous') ?></option><?php foreach ($statuses as $k => $x): ?><option value="<?= $k ?>" <?= $fStatus === $k ? 'selected' : '' ?>><?= e($lab($x)) ?></option><?php endforeach; ?></select></div>
    <div class="ld-f"><label><?= t('Source', 'Source') ?></label><select name="source" onchange="this.form.submit()"><option value=""><?= t('All', 'Toutes') ?></option><?php foreach ($sources as $k => $x): ?><option value="<?= $k ?>" <?= $fSource === $k ? 'selected' : '' ?>><?= e($lab($x)) ?></option><?php endforeach; ?></select></div>
    <?php endif; ?>
    <div style="margin-left:auto;display:flex;gap:.4rem;flex-wrap:wrap;"><a class="btn btn-outline btn-sm" href="<?= SITE_URL ?>/sales-performance?listing_id=<?= $lid ?>">📊 <?= t('Sales performance', 'Performance des ventes') ?></a><?php if ($detail): ?><a class="btn btn-outline btn-sm" href="<?= e($base) ?>">← <?= t('All leads', 'Tous les prospects') ?></a><?php endif; ?></div>
  </form>

<?php if ($detail): $d = $detail; [$sl, $sf, $sc] = $statuses[$d['status']]; $sales = leadSalesFor((int)$d['id']); $hist = leadLogFor((int)$d['id']); $srcLab = $sources[$d['source']] ?? [$d['source'], $d['source']]; ?>
  <div class="ld-card">
    <div style="display:flex;gap:.6rem;flex-wrap:wrap;align-items:center;"><b style="font-size:1.1rem;"><?= e($d['lead_ref'] ?: '#' . $d['id']) ?></b><span class="ld-chip" style="background:<?= e($sc) ?>;"><?= e(t($sl, $sf)) ?></span><span style="font-size:.82rem;color:var(--muted);"><?= e($lab($srcLab)) ?> · <?= e(date('j M Y, H:i', strtotime($d['enquiry_date']))) ?></span></div>
    <div class="ld-meta" style="margin-top:.5rem;">
      <b><?= e($d['c_name'] ?: '—') ?></b><?php if ($d['c_phone']): ?> · <?= e($d['c_phone']) ?><?php endif; ?><?php if ($d['c_email']): ?> · <?= e($d['c_email']) ?><?php endif; ?><br>
      <?php if ($d['enquiry_ref']): ?><?= t('Enquiry', 'Demande') ?> <?= e($d['enquiry_ref']) ?> — <a href="<?= SITE_URL ?>/my-enquiries?listing_id=<?= $lid ?>"><?= t('open in My Enquiries', 'ouvrir dans Mes demandes') ?></a><br><?php endif; ?>
      <?php if ($d['booking_ref']): ?><?= t('Booking', 'Réservation') ?> <?= e($d['booking_ref']) ?> (<?= e($d['booking_status']) ?><?= $d['booking_service'] ? ', ' . e($d['booking_service']) : '' ?><?= $d['booking_date'] ? ', ' . e(date('j M Y', strtotime($d['booking_date']))) : '' ?>) — <a href="<?= SITE_URL ?>/manage-bookings?listing_id=<?= $lid ?>"><?= t('manage in Bookings', 'gérer dans Réservations') ?></a><br><?php endif; ?>
      <?= t('Campaign', 'Campagne') ?>: <b><?= $d['campaign_name'] ? e($d['campaign_name']) . ' <span style="font-size:.72rem;">(' . e($d['campaign_code']) . ', ' . ($d['campaign_attr'] === 'manual' ? t('set by you', 'défini par vous') : t('from the visitor\'s campaign link', 'via le lien de campagne du visiteur')) . ')</span>' : t('none', 'aucune') ?></b>
      <?php if ($d['status'] === 'lost' && $d['outcome']): ?><br><?= t('Lost because', 'Perdu car') ?>: <?= e(leadLostReasons()[$d['outcome']] ?? $d['outcome']) ?><?= $d['outcome_note'] ? ' — ' . e($d['outcome_note']) : '' ?><?php endif; ?>
    </div>
  </div>

  <div class="ld-card"><h3><?= t('Update status', 'Mettre à jour le statut') ?></h3>
    <div class="ld-actions" style="margin-bottom:.6rem;">
      <?php foreach ($statuses as $k => $x): if ($k === 'lost' || $k === $d['status']) continue; ?>
        <form method="POST"><input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="action" value="set_status"><input type="hidden" name="listing_id" value="<?= $lid ?>"><input type="hidden" name="lead_id" value="<?= (int)$d['id'] ?>"><input type="hidden" name="status" value="<?= $k ?>"><button class="btn btn-outline btn-sm"><?= e($lab($x)) ?></button></form>
      <?php endforeach; ?>
    </div>
    <?php if ($d['status'] !== 'lost'): ?><form method="POST" class="ld-grid ld-f" style="align-items:end;"><input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="action" value="set_status"><input type="hidden" name="listing_id" value="<?= $lid ?>"><input type="hidden" name="lead_id" value="<?= (int)$d['id'] ?>"><input type="hidden" name="status" value="lost">
      <div><label><?= t('Mark as lost — reason', 'Marquer perdu — raison') ?></label><select name="outcome" required><option value=""><?= t('Choose…', 'Choisir…') ?></option><?php foreach (leadLostReasons() as $k => $x): ?><option value="<?= $k ?>"><?= e($x) ?></option><?php endforeach; ?></select></div>
      <div><label><?= t('Note (optional)', 'Note (facultatif)') ?></label><input type="text" name="outcome_note" maxlength="255"></div><div><button class="btn btn-outline btn-sm">✕ <?= t('Mark lost', 'Marquer perdu') ?></button></div></form><?php endif; ?>
    <?php if ($d['booking_id'] && $d['booking_status'] === 'confirmed'): ?><form method="POST" style="margin-top:.7rem;"><input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="action" value="booking_done"><input type="hidden" name="listing_id" value="<?= $lid ?>"><input type="hidden" name="lead_id" value="<?= (int)$d['id'] ?>"><input type="hidden" name="done" value="<?= $d['booking_completed_at'] ? '0' : '1' ?>">
      <button class="btn btn-outline btn-sm"><?= $d['booking_completed_at'] ? '↩ ' . t('Booking was not completed', 'Réservation non réalisée') : '✅ ' . t('Booking took place (completed)', 'La réservation a eu lieu') ?></button><?php if ($d['booking_completed_at']): ?> <span class="ld-note"><?= t('Completed', 'Terminée') ?> <?= e(date('j M Y', strtotime($d['booking_completed_at']))) ?></span><?php endif; ?></form><?php endif; ?>
    <p class="ld-note"><?= t('Changing the status here also updates the linked enquiry in My Enquiries. Qualified means a real prospect who can buy from you; a recorded sale marks the lead Converted.', 'Le statut est aussi mis à jour dans Mes demandes. « Qualifié » = prospect réel pouvant acheter ; une vente enregistrée marque le prospect « Converti ».') ?></p>
  </div>

  <div class="ld-card"><h3>💰 <?= t('Sales', 'Ventes') ?></h3>
    <?php if ($sales): ?><div class="ld-tbl"><table class="data-table"><thead><tr><th>Ref</th><th><?= t('Product / service', 'Produit / service') ?></th><th><?= t('Value', 'Valeur') ?></th><th><?= t('Date', 'Date') ?></th><th><?= t('Status', 'Statut') ?></th></tr></thead><tbody>
      <?php foreach ($sales as $s): ?><tr><td style="font-size:.8rem;"><?= e($s['sale_ref']) ?></td><td><?= e($s['product_service'] ?: '—') ?><?= $s['customer_ref'] ? '<br><span class="ld-note">' . e($s['customer_ref']) . '</span>' : '' ?></td><td><b><?= e(leadMoney((float)$s['sale_value'], $s['currency'])) ?></b></td><td style="white-space:nowrap;"><?= e(date('j M Y', strtotime($s['sale_date']))) ?></td>
        <td><form method="POST" style="margin:0;display:flex;gap:.3rem;"><input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="action" value="sale_status"><input type="hidden" name="listing_id" value="<?= $lid ?>"><input type="hidden" name="lead_id" value="<?= (int)$d['id'] ?>"><input type="hidden" name="sale_id" value="<?= (int)$s['id'] ?>">
          <select name="sale_status" onchange="this.form.submit()"><?php foreach (saleStatuses() as $k => $x): ?><option value="<?= $k ?>" <?= $s['sale_status'] === $k ? 'selected' : '' ?>><?= e($lab($x)) ?></option><?php endforeach; ?></select></form></td></tr><?php endforeach; ?>
    </tbody></table></div><?php else: ?><p class="ld-note" style="margin:0 0 .6rem;"><?= t('No sale recorded for this lead yet.', 'Aucune vente enregistrée pour ce prospect.') ?></p><?php endif; ?>
    <?php if ($d['status'] !== 'lost'): ?>
    <details class="ld-add" style="margin-top:.8rem;" <?= !$sales ? 'open' : '' ?>><summary>➕ <?= t('Record a sale', 'Enregistrer une vente') ?></summary>
      <form method="POST" class="ld-grid ld-f" style="margin-top:.7rem;"><input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="action" value="record_sale"><input type="hidden" name="listing_id" value="<?= $lid ?>"><input type="hidden" name="lead_id" value="<?= (int)$d['id'] ?>">
        <div><label><?= t('Product or service', 'Produit ou service') ?></label><input type="text" name="product_service" maxlength="190"></div>
        <div><label><?= t('Sale value', 'Montant') ?> *</label><input type="text" inputmode="decimal" name="sale_value" required placeholder="50000"></div>
        <div><label><?= t('Currency', 'Devise') ?> *</label><select name="currency"><?php foreach (leadCurrencies() as $k => $c): ?><option value="<?= $k ?>"><?= $k ?> (<?= e($c[0]) ?>)</option><?php endforeach; ?></select></div>
        <div><label><?= t('Sale date', 'Date de vente') ?> *</label><input type="date" name="sale_date" value="<?= date('Y-m-d') ?>" max="<?= date('Y-m-d') ?>" required></div>
        <div><label><?= t('Status', 'Statut') ?></label><select name="sale_status"><?php foreach (saleStatuses() as $k => $x): if (in_array($k, ['cancelled', 'refunded'], true)) continue; ?><option value="<?= $k ?>" <?= $k === 'completed' ? 'selected' : '' ?>><?= e($lab($x)) ?></option><?php endforeach; ?></select></div>
        <div><label><?= t('Customer reference (optional)', 'Référence client (facultatif)') ?></label><input type="text" name="customer_ref" maxlength="80"></div>
        <div style="grid-column:1/-1;"><label><?= t('Note (optional)', 'Note (facultatif)') ?></label><input type="text" name="notes" maxlength="255"></div>
        <div><button class="btn btn-primary" type="submit"><?= t('Save sale', 'Enregistrer la vente') ?></button></div></form>
      <p class="ld-note"><?= t('Only Completed sales count towards reported revenue. Confirmed and Pending sales are shown separately as expected business.', 'Seules les ventes « Terminées » comptent dans le chiffre d\'affaires déclaré.') ?></p>
    </details><?php endif; ?>
  </div>

  <div class="ld-card"><h3><?= t('Details', 'Détails') ?></h3>
    <form method="POST" class="ld-grid ld-f"><input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="action" value="update_details"><input type="hidden" name="listing_id" value="<?= $lid ?>"><input type="hidden" name="lead_id" value="<?= (int)$d['id'] ?>">
      <div><label><?= t('Assigned to', 'Assigné à') ?></label><select name="assigned_to"><option value="0">—</option><?php foreach ($assignees as $k => $nm): ?><option value="<?= $k ?>" <?= (int)$d['assigned_to'] === $k ? 'selected' : '' ?>><?= e($nm) ?></option><?php endforeach; ?></select></div>
      <div><label><?= t('Campaign', 'Campagne') ?></label><select name="campaign_id"><option value="0"><?= t('None', 'Aucune') ?></option><?php foreach ($campaigns as $c): ?><option value="<?= (int)$c['id'] ?>" <?= (int)$d['campaign_id'] === (int)$c['id'] ? 'selected' : '' ?>><?= e($c['name']) ?> (<?= e($c['campaign_code']) ?>)</option><?php endforeach; ?></select></div>
      <div><label><?= t('Enquiry type', 'Type de demande') ?></label><select name="enquiry_type"><?php foreach ($types as $k => $x): ?><option value="<?= $k ?>" <?= $d['enquiry_type'] === $k ? 'selected' : '' ?>><?= e($lab($x)) ?></option><?php endforeach; ?></select></div>
      <div style="grid-column:1/-1;"><label><?= t('Notes', 'Notes') ?></label><textarea name="notes" rows="3"><?= e($d['notes'] ?? '') ?></textarea></div>
      <div><button class="btn btn-outline" type="submit"><?= t('Save details', 'Enregistrer') ?></button></div></form>
    <p class="ld-note"><?= t('Only set a campaign if you know this enquiry came from it — it moves revenue into that campaign\'s results.', 'Ne choisissez une campagne que si vous êtes certain que la demande en provient.') ?></p>
  </div>
  <?php if ($hist): ?><div class="ld-card"><h3><?= t('History', 'Historique') ?></h3><div class="ld-meta"><?php foreach ($hist as $h): ?><?= e(date('j M Y, H:i', strtotime($h['created_at']))) ?> — <?= $h['old_status'] && $h['old_status'] !== $h['new_status'] ? e(($statuses[$h['old_status']][0] ?? $h['old_status'])) . ' → ' : '' ?><b><?= e($statuses[$h['new_status']][0] ?? $h['new_status']) ?></b> <?= $h['note'] ? '· ' . e($h['note']) : '' ?> <span style="opacity:.7;">(<?= $h['by_name'] ? e($h['by_name']) : t('automatic', 'automatique') ?>)</span><br><?php endforeach; ?></div></div><?php endif; ?>

<?php else: /* ── list ── */ ?>
  <div class="ld-card"><details class="ld-add"><summary>➕ <?= t('Add a lead from phone, WhatsApp or your own website', 'Ajouter un prospect (téléphone, WhatsApp, votre site)') ?></summary>
    <form method="POST" class="ld-grid ld-f" style="margin-top:.7rem;"><input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="action" value="add_lead"><input type="hidden" name="listing_id" value="<?= $lid ?>">
      <div><label><?= t('Where did it come from?', 'Origine') ?> *</label><select name="source" required><option value=""><?= t('Choose…', 'Choisir…') ?></option><?php foreach ($sources as $k => $x): if ($x[2]) continue; ?><option value="<?= $k ?>"><?= e($lab($x)) ?></option><?php endforeach; ?></select></div>
      <div><label><?= t('Name', 'Nom') ?></label><input type="text" name="contact_name" maxlength="120"></div>
      <div><label><?= t('Phone', 'Téléphone') ?></label><input type="text" name="contact_phone" maxlength="40"></div>
      <div><label>Email</label><input type="email" name="contact_email" maxlength="160"></div>
      <div><label><?= t('Date of enquiry', 'Date de la demande') ?> *</label><input type="date" name="enquiry_date" value="<?= date('Y-m-d') ?>" max="<?= date('Y-m-d') ?>" required></div>
      <div><label><?= t('Type', 'Type') ?></label><select name="enquiry_type"><?php foreach ($types as $k => $x): ?><option value="<?= $k ?>"><?= e($lab($x)) ?></option><?php endforeach; ?></select></div>
      <div><label><?= t('Campaign (only if you know)', 'Campagne (si connue)') ?></label><select name="campaign_id"><option value="0"><?= t('None / not sure', 'Aucune / incertain') ?></option><?php foreach ($campaigns as $c): ?><option value="<?= (int)$c['id'] ?>"><?= e($c['name']) ?> (<?= e($c['campaign_code']) ?>)</option><?php endforeach; ?></select></div>
      <div><label><?= t('Assigned to', 'Assigné à') ?></label><select name="assigned_to"><option value="0">—</option><?php foreach ($assignees as $k => $nm): ?><option value="<?= $k ?>"><?= e($nm) ?></option><?php endforeach; ?></select></div>
      <div style="grid-column:1/-1;"><label><?= t('Notes', 'Notes') ?></label><input type="text" name="notes"></div>
      <div><button class="btn btn-primary" type="submit"><?= t('Add lead', 'Ajouter') ?></button></div></form>
    <p class="ld-note"><?= t('A click on your WhatsApp button is not an enquiry. Add a lead only when a real conversation, call or form message reached you.', 'Un clic sur le bouton WhatsApp n\'est pas une demande. N\'ajoutez un prospect que pour une vraie conversation, un appel ou un message.') ?></p>
  </details></div>

  <div class="ld-card ld-tbl"><div class="ld-note" style="margin:0 0 .5rem;"><?= count($rows) ?> <?= t('leads', 'prospects') ?> · <?= e($R['label']) ?></div>
  <table class="data-table"><thead><tr><th>Ref</th><th><?= t('Date', 'Date') ?></th><th><?= t('Contact', 'Contact') ?></th><th><?= t('Source', 'Source') ?></th><th><?= t('Campaign', 'Campagne') ?></th><th><?= t('Status', 'Statut') ?></th><th><?= t('Assigned', 'Assigné') ?></th><th><?= t('Sales', 'Ventes') ?></th></tr></thead><tbody>
  <?php foreach ($rows as $r): [$a1, $a2, $col] = $statuses[$r['status']]; ?>
    <tr><td><a href="<?= e($base . '&lead=' . (int)$r['id']) ?>"><b><?= e($r['lead_ref'] ?: '#' . $r['id']) ?></b></a></td><td style="white-space:nowrap;font-size:.8rem;"><?= e(date('j M Y', strtotime($r['enquiry_date']))) ?></td>
      <td><?= e($r['c_name'] ?: '—') ?><br><span class="ld-note"><?= e($r['c_phone'] ?: $r['c_email'] ?: '') ?></span></td><td style="font-size:.82rem;"><?= e($lab($sources[$r['source']] ?? [$r['source'], $r['source']])) ?></td>
      <td style="font-size:.82rem;"><?= $r['campaign_name'] ? e($r['campaign_name']) : '—' ?></td><td><span class="ld-chip" style="background:<?= e($col) ?>;"><?= e(t($a1, $a2)) ?></span></td>
      <td style="font-size:.82rem;"><?= e($r['assignee_name'] ?: '—') ?></td><td style="font-size:.82rem;"><?= (int)$r['sales_total'] ? (int)$r['sales_total'] : '—' ?></td></tr>
  <?php endforeach; if (!$rows): ?><tr><td colspan="8" style="color:var(--muted);padding:1.2rem 0;"><?= t('No leads in this period. Enquiries and bookings made on your 237Biz listing appear here automatically.', 'Aucun prospect sur cette période. Les demandes et réservations de votre fiche apparaissent ici automatiquement.') ?></td></tr><?php endif; ?>
  </tbody></table></div>
<?php endif; endif; ?>
</div></section>
<?php require_once __DIR__ . '/includes/footer.php';
