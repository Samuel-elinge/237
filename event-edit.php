<?php
/**
 * event-edit.php — create or edit an event (organiser dashboard)
 * URL: /event-edit            (new)
 *      /event-edit?id=123     (edit)
 */
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/flash-any.php';
require_once __DIR__ . '/includes/events-helpers.php';
requireLogin();
$user = currentUser();
$uid  = (int)$user['id'];
evSweepExpired();

$org = evOrganiserForUser($uid);
if (!$org) { flash('error', t('Please complete your organiser profile first.', 'Veuillez d\'abord compléter votre profil d\'organisateur.')); redirect(SITE_URL . '/event-organiser?next=new'); }

$id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
$ev = null;
if ($id) {
    $st = db()->prepare("SELECT * FROM events WHERE id = ?");
    $st->execute([$id]);
    $ev = $st->fetch();
    if (!$ev || !evCanManage($ev, $uid)) { http_response_code(403); die('Forbidden'); }
}
$locked = $ev && in_array($ev['status'], ['cancelled','ended','expired'], true);   // read-only history
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$locked) {
    verifyCsrf();
    $action = $_POST['action'] ?? 'submit';

    if ($action === 'cancel' && $ev) {
        db()->prepare("UPDATE events SET status='cancelled' WHERE id=?")->execute([$id]);
        evAudit($id, 'event.cancel', trim($_POST['reason'] ?? '') ?: null, ['status'=>$ev['status']], ['status'=>'cancelled']);
        flash('success', t('Event cancelled.', 'Événement annulé.'));
        redirect(SITE_URL . '/my-events');
    }

    [$errors, $d] = evValidate($_POST, !$ev);
    $poster = evSaveImage('image', 'event-' . $org['id']);
    if (!$poster && (!$ev || !$ev['image'])) $errors[] = t('An event poster (JPG/PNG/WebP, max 5 MB) is required.', 'Une affiche (JPG/PNG/WebP, 5 Mo max) est obligatoire.');

    if (!$errors) {
        $d['image'] = $poster ?: ($ev['image'] ?? null);
        $d['event_type'] = $ev['event_type'] ?? 'other';
        if ($action === 'draft') {
            $newStatus = ($ev && $ev['status'] !== 'draft') ? $ev['status'] : 'draft';
            $reason = null;
        } else {
            $newStatus = 'pending'; $reason = null;
            // Editing an approved event: only material changes need re-approval; otherwise it stays live.
            if ($ev && $ev['status'] === 'approved') {
                $changed = [];
                foreach (evMaterialFields() as $f) if ((string)($ev[$f] ?? '') !== (string)($d[$f] ?? '')) $changed[] = $f;
                if (!$changed) { $newStatus = 'approved'; }
                else $reason = 'Material change: ' . implode(', ', $changed);
            }
        }
        $cols = ['title','title_fr','description','description_fr','category_id','event_format','is_online','venue_name','venue_address','city','region','location_id','online_link','ticket_url','contact_phone','whatsapp','capacity','is_free','ticket_price','starts_at','ends_at','image','event_type'];
        if ($ev) {
            $set = implode(',', array_map(fn($c) => "$c=?", $cols)) . ', status=?, reapproval_reason=?';
            $vals = array_map(fn($c) => $d[$c], $cols); $vals[] = $newStatus; $vals[] = $reason; $vals[] = $id;
            db()->prepare("UPDATE events SET $set WHERE id=?")->execute($vals);
            evAudit($id, 'event.update', $reason, array_intersect_key($ev, array_flip($cols)), array_intersect_key($d, array_flip($cols)));
            $msg = $newStatus === 'approved' ? t('Event updated.', 'Événement mis à jour.')
                 : ($newStatus === 'draft' ? t('Draft saved.', 'Brouillon enregistré.') : t('Event submitted for review.', 'Événement soumis pour examen.'));
        } else {
            $d['slug'] = evSlug($d['title']);
            $ins = array_merge($cols, ['slug','organiser_id','organiser_profile_id','listing_id','status']);
            $d['organiser_id'] = $uid; $d['organiser_profile_id'] = (int)$org['id'];
            $d['listing_id'] = $org['organiser_type'] === 'business' ? ((int)$org['business_id'] ?: null) : null;
            $d['status'] = $newStatus;
            $ph = implode(',', array_fill(0, count($ins), '?'));
            db()->prepare("INSERT INTO events (" . implode(',', $ins) . ") VALUES ($ph)")->execute(array_map(fn($c) => $d[$c], $ins));
            $id = (int)db()->lastInsertId();
            evAudit($id, 'event.create', $newStatus);
            $msg = $newStatus === 'draft' ? t('Draft saved.', 'Brouillon enregistré.') : t('Event submitted for review. We will email you once it is approved.', 'Événement soumis pour examen. Nous vous écrirons dès son approbation.');
        }
        flash('success', $msg);
        redirect(SITE_URL . '/my-events');
    }
    $ev = array_merge($ev ?: [], $_POST, ['id' => $id, 'image' => $ev['image'] ?? null, 'status' => $ev['status'] ?? 'draft']);
}

$cats = evCategories();
try { $locs = db()->query("SELECT id, name_en, name_fr FROM locations ORDER BY name_en")->fetchAll(); } catch (Throwable $e) { $locs = []; }
$h  = fn($k, $dflt = '') => htmlspecialchars((string)($ev[$k] ?? $dflt), ENT_QUOTES, 'UTF-8');
$dt = fn($k) => !empty($ev[$k]) ? date('Y-m-d\TH:i', strtotime($ev[$k])) : '';
$flash = flashAny();
$pageTitle = ($id ? t('Edit event', 'Modifier l\'événement') : t('New event', 'Nouvel événement')) . ' — 237Biz';
require_once __DIR__ . '/includes/header.php';
$fmt = $ev['event_format'] ?? 'physical';
?>
<style>
.ee-wrap{max-width:820px;margin:0 auto;padding:1.5rem 1rem 3rem}
.ee-wrap h1{font-family:'Fraunces',serif;font-weight:900;font-size:1.7rem;color:#f0faf5;margin:0 0 1rem}
.ee-card{background:rgba(255,255,255,.03);border:1px solid rgba(0,168,120,.15);border-radius:14px;padding:1.4rem;margin-bottom:1rem}
.ee-card h2{font-size:1rem;color:#00a878;margin:0 0 .4rem;text-transform:uppercase;letter-spacing:.06em}
.ee-card label{display:block;font-size:.8rem;font-weight:700;color:#c9e6da;margin:.9rem 0 .3rem}
.ee-card input[type=text],.ee-card input[type=url],.ee-card input[type=tel],.ee-card input[type=number],.ee-card input[type=datetime-local],.ee-card select,.ee-card textarea{width:100%;background:#0c1f17;border:1px solid rgba(0,168,120,.25);color:#e8f5ee;border-radius:8px;padding:.6rem .7rem;font:inherit}
.ee-row{display:grid;grid-template-columns:1fr 1fr;gap:1rem}@media(max-width:600px){.ee-row{grid-template-columns:1fr}}
.ee-err{background:rgba(239,68,68,.1);border:1px solid rgba(239,68,68,.3);color:#fca5a5;border-radius:8px;padding:.6rem .9rem;margin-bottom:.6rem;font-size:.85rem}
.ee-note{background:rgba(251,191,36,.08);border:1px solid rgba(251,191,36,.3);color:#fcd34d;border-radius:8px;padding:.7rem .9rem;margin-bottom:1rem;font-size:.85rem}
.ee-btns{display:flex;gap:.6rem;flex-wrap:wrap;margin-top:1rem}
.ee-btn{border:0;border-radius:8px;padding:.7rem 1.3rem;font-weight:800;cursor:pointer;background:#00a878;color:#fff}
.ee-btn.alt{background:transparent;border:1px solid rgba(0,168,120,.4);color:#8db8a8}
.ee-btn.danger{background:transparent;border:1px solid rgba(239,68,68,.5);color:#ef4444}
.ee-hide{display:none}.ee-poster{max-width:220px;border-radius:8px;margin-top:.5rem;display:block}
.ee-hint{color:#8db8a8;font-size:.78rem;margin-top:.25rem}
select option,select optgroup{background:#0c1f17;color:#e8f5ee}
</style>
<div class="ee-wrap">
  <h1><?= $id ? t('Edit event','Modifier l\'événement') : t('Create an event','Créer un événement') ?></h1>
  <?php foreach ($errors as $er): ?><div class="ee-err"><?= htmlspecialchars($er) ?></div><?php endforeach; ?>
  <?php if ($ev && $ev['status'] === 'changes_requested' && !empty($ev['rejection_note'])): ?><div class="ee-note"><strong><?= t('Changes requested:','Modifications demandées :') ?></strong> <?= htmlspecialchars($ev['rejection_note']) ?></div><?php endif; ?>
  <?php if ($ev && $ev['status'] === 'rejected' && !empty($ev['rejection_note'])): ?><div class="ee-err"><strong><?= t('Rejected:','Refusé :') ?></strong> <?= htmlspecialchars($ev['rejection_note']) ?></div><?php endif; ?>
  <?php if ($locked): ?><div class="ee-note"><?= t('This event has ended or been cancelled, so it is read-only. It stays in your history.','Cet événement est terminé ou annulé : il est en lecture seule et reste dans votre historique.') ?></div><?php endif; ?>
  <?php if ($ev && ($ev['status'] ?? '') === 'approved'): ?><div class="ee-note"><?= t('This event is live. Changing the date, venue, format or price sends it back for review.','Cet événement est en ligne. Modifier la date, le lieu, le format ou le prix le renvoie en examen.') ?></div><?php endif; ?>

  <form method="POST" enctype="multipart/form-data" id="evform">
    <?= csrfField() ?><input type="hidden" name="id" value="<?= (int)$id ?>">
    <fieldset <?= $locked ? 'disabled' : '' ?> style="border:0;padding:0;margin:0;min-width:0">
    <div class="ee-card"><h2><?= t('The basics','L\'essentiel') ?></h2>
      <label><?= t('Event title','Titre de l\'événement') ?> *</label><input type="text" name="title" maxlength="200" required value="<?= $h('title') ?>">
      <label><?= t('Title in French (optional)','Titre en français (facultatif)') ?></label><input type="text" name="title_fr" maxlength="200" value="<?= $h('title_fr') ?>">
      <div class="ee-row"><div><label><?= t('Category','Catégorie') ?> *</label>
        <select name="category_id" required><option value=""><?= t('Choose…','Choisir…') ?></option><?php foreach ($cats as $c): ?><option value="<?= (int)$c['id'] ?>" <?= (int)($ev['category_id'] ?? 0)===(int)$c['id']?'selected':'' ?>><?= htmlspecialchars(evCatName($c)) ?></option><?php endforeach; ?></select></div>
        <div><label><?= t('Format','Format') ?> *</label><select name="event_format" id="fmt"><option value="physical" <?= $fmt==='physical'?'selected':'' ?>><?= t('Physical','Présentiel') ?></option><option value="online" <?= $fmt==='online'?'selected':'' ?>><?= t('Online','En ligne') ?></option><option value="hybrid" <?= $fmt==='hybrid'?'selected':'' ?>><?= t('Hybrid','Hybride') ?></option></select></div></div>
      <label><?= t('Description','Description') ?> *</label><textarea name="description" rows="6" required><?= $h('description') ?></textarea>
      <label><?= t('Description in French (optional)','Description en français (facultatif)') ?></label><textarea name="description_fr" rows="4"><?= $h('description_fr') ?></textarea>
      <label><?= t('Event poster','Affiche de l\'événement') ?> * <span class="ee-hint">(JPG/PNG/WebP, max 5 MB)</span></label>
      <input type="file" name="image" accept="image/jpeg,image/png,image/webp">
      <?php if (!empty($ev['image'])): ?><img class="ee-poster" src="<?= SITE_URL ?>/uploads/<?= htmlspecialchars($ev['image']) ?>" alt=""><?php endif; ?>
    </div>

    <div class="ee-card"><h2><?= t('When','Quand') ?></h2>
      <div class="ee-row"><div><label><?= t('Starts','Début') ?> *</label><input type="datetime-local" name="starts_at" required value="<?= $dt('starts_at') ?>"></div>
      <div><label><?= t('Ends','Fin') ?> *</label><input type="datetime-local" name="ends_at" required value="<?= $dt('ends_at') ?>"></div></div>
      <div class="ee-hint"><?= t('Times are Cameroon time (WAT). Multi-day events are fine — just set the end date.','Heures du Cameroun (WAT). Les événements de plusieurs jours sont acceptés — indiquez la date de fin.') ?></div>
    </div>

    <div class="ee-card"><h2><?= t('Where','Où') ?></h2>
      <div id="f-phys">
        <label><?= t('Venue name','Nom du lieu') ?></label><input type="text" name="venue_name" maxlength="200" value="<?= $h('venue_name') ?>">
        <label><?= t('Address','Adresse') ?></label><input type="text" name="venue_address" value="<?= $h('venue_address') ?>">
        <div class="ee-row"><div><label><?= t('City / town','Ville') ?></label><input type="text" name="city" maxlength="120" value="<?= $h('city') ?>"></div>
        <div><label><?= t('Region','Région') ?></label><input type="text" name="region" maxlength="120" value="<?= $h('region') ?>"></div></div>
        <?php if ($locs): ?><label><?= t('Browse location (optional)','Zone de recherche (facultatif)') ?></label><select name="location_id"><option value=""></option><?php foreach ($locs as $l): ?><option value="<?= (int)$l['id'] ?>" <?= (int)($ev['location_id'] ?? 0)===(int)$l['id']?'selected':'' ?>><?= htmlspecialchars(lang()==='fr' ? ($l['name_fr'] ?: $l['name_en']) : $l['name_en']) ?></option><?php endforeach; ?></select><?php endif; ?>
      </div>
      <div id="f-online"><label><?= t('Online link','Lien en ligne') ?></label><input type="url" name="online_link" placeholder="https://" value="<?= $h('online_link') ?>"></div>
    </div>

    <div class="ee-card"><h2><?= t('Contact & tickets','Contact et billets') ?></h2>
      <div class="ee-row"><div><label><?= t('Contact telephone','Téléphone de contact') ?> *</label><input type="tel" name="contact_phone" required value="<?= $h('contact_phone', $org['telephone']) ?>"></div>
      <div><label>WhatsApp (<?= t('optional','facultatif') ?>)</label><input type="tel" name="whatsapp" value="<?= $h('whatsapp', $org['whatsapp'] ?? '') ?>"></div></div>
      <label><?= t('Website / booking link (optional)','Site / lien de réservation (facultatif)') ?></label><input type="url" name="ticket_url" placeholder="https://" value="<?= $h('ticket_url') ?>">
      <div class="ee-row"><div><label><?= t('Maximum capacity (optional)','Capacité maximale (facultatif)') ?></label><input type="number" name="capacity" min="1" value="<?= $h('capacity') ?>"></div>
      <div><label><?= t('Entry','Entrée') ?></label><label style="display:flex;gap:.5rem;align-items:center;font-weight:600"><input type="checkbox" name="is_free" id="isfree" value="1" style="width:auto" <?= (!isset($ev['is_free']) || $ev['is_free']) ? 'checked' : '' ?>> <?= t('Free event','Événement gratuit') ?></label></div></div>
      <div id="f-price"><label><?= t('Ticket price (FCFA)','Prix du billet (FCFA)') ?></label><input type="number" name="ticket_price" min="0" step="1" value="<?= $h('ticket_price') ?>"></div>
      <div class="ee-hint"><?= t('Multiple ticket types and online ticket sales are coming in the next release.','Plusieurs types de billets et la vente en ligne arrivent dans la prochaine version.') ?></div>
    </div>
    <?php if (!$locked): ?>
    <div class="ee-btns">
      <button class="ee-btn" type="submit" name="action" value="submit"><?= $ev && ($ev['status'] ?? '')==='approved' ? t('Save changes','Enregistrer') : t('Submit for review','Soumettre pour examen') ?></button>
      <?php if (!$ev || in_array($ev['status'], ['draft','changes_requested'], true)): ?><button class="ee-btn alt" type="submit" name="action" value="draft" formnovalidate><?= t('Save as draft','Enregistrer en brouillon') ?></button><?php endif; ?>
      <a class="ee-btn alt" style="text-decoration:none" href="<?= SITE_URL ?>/my-events"><?= t('Back','Retour') ?></a>
    </div>
    <?php endif; ?>
    </fieldset>
  </form>
  <?php if ($ev && $id && !$locked): ?>
  <form method="POST" style="margin-top:1.2rem" onsubmit="return confirm('<?= t('Cancel this event? Attendees will no longer see it as upcoming.','Annuler cet événement ?') ?>')">
    <?= csrfField() ?><input type="hidden" name="id" value="<?= (int)$id ?>"><input type="hidden" name="action" value="cancel">
    <input type="text" name="reason" placeholder="<?= t('Reason (optional)','Motif (facultatif)') ?>" style="background:#0c1f17;border:1px solid rgba(239,68,68,.3);color:#e8f5ee;border-radius:8px;padding:.55rem .7rem;margin-right:.5rem">
    <button class="ee-btn danger" type="submit"><?= t('Cancel event','Annuler l\'événement') ?></button>
  </form>
  <?php endif; ?>
</div>
<script>
(function(){
  var fmt=document.getElementById('fmt'),free=document.getElementById('isfree');
  function sync(){var f=fmt.value;document.getElementById('f-phys').classList.toggle('ee-hide',f==='online');document.getElementById('f-online').classList.toggle('ee-hide',f==='physical');document.getElementById('f-price').classList.toggle('ee-hide',free.checked);}
  fmt.addEventListener('change',sync);free.addEventListener('change',sync);sync();
})();
</script>
<?php require_once __DIR__ . '/includes/footer.php'; ?>
