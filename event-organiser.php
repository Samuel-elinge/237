<?php
/**
 * event-organiser.php — create / edit your event organiser profile
 * URL: /event-organiser
 * Business, organisation or individual. Requires a logged-in (email-verified) 237Biz account.
 */
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/flash-any.php';
require_once __DIR__ . '/includes/events-helpers.php';
requireLogin();
$user = currentUser();
$uid  = (int)$user['id'];
$org  = evOrganiserForUser($uid);
$businesses = evUserBusinesses($uid);
$errors = [];

$orgTypes = ['Church / religious body','School / university','NGO / charity','Association / club','Event management company','Community organisation','Government body','Other'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $type = $_POST['organiser_type'] ?? 'individual';
    if (!in_array($type, ['business','organisation','individual'], true)) $type = 'individual';
    $bizId = null;
    if ($type === 'business') {
        $bizId = (int)($_POST['business_id'] ?? 0);
        $okIds = array_map('intval', array_column($businesses, 'id'));
        if (!in_array($bizId, $okIds, true)) { $errors[] = t('Choose one of your approved businesses.', 'Choisissez l\'une de vos entreprises approuvées.'); }
    }
    $name    = trim($_POST['organisation_name'] ?? '');
    $contact = trim($_POST['contact_name'] ?? '');
    $email   = trim($_POST['email'] ?? '');
    $phone   = trim($_POST['telephone'] ?? '');
    $wa      = trim($_POST['whatsapp'] ?? '') ?: null;
    $loc     = trim($_POST['location'] ?? '') ?: null;
    $desc    = trim($_POST['description'] ?? '') ?: null;
    $orgType = $type === 'organisation' ? (in_array($_POST['organisation_type'] ?? '', $orgTypes, true) ? $_POST['organisation_type'] : 'Other') : null;
    if ($type === 'individual' && $name === '') $name = $contact;
    if ($type === 'business' && $bizId) { foreach ($businesses as $b) if ((int)$b['id'] === $bizId) $name = $b['title']; }

    if ($name === '')    $errors[] = t('A name is required.', 'Un nom est obligatoire.');
    if ($contact === '') $errors[] = t('A contact person is required.', 'Une personne de contact est obligatoire.');
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) $errors[] = t('A valid email address is required.', 'Une adresse e-mail valide est obligatoire.');
    if ($phone === '')   $errors[] = t('A telephone number is required.', 'Un numéro de téléphone est obligatoire.');
    if (!$org && empty($_POST['accept_terms'])) $errors[] = t('Please accept the terms.', 'Veuillez accepter les conditions.');

    if (!$errors) {
        $logo = evSaveImage('logo', 'org-' . $uid) ?: ($org['logo'] ?? null);
        $verif = $type === 'business' ? 'verified' : ($org['verification_status'] ?? 'unverified');
        if ($org) {
            db()->prepare("UPDATE event_organisers SET organiser_type=?, business_id=?, organisation_type=?, organisation_name=?, contact_name=?, email=?, telephone=?, whatsapp=?, location=?, description=?, logo=?, verification_status=? WHERE id=? AND user_id=?")
                ->execute([$type, $bizId, $orgType, $name, $contact, $email, $phone, $wa, $loc, $desc, $logo, $verif, $org['id'], $uid]);
            evAudit(null, 'organiser.update', $name, null, null, 'organiser');
        } else {
            db()->prepare("INSERT INTO event_organisers (user_id, organiser_type, business_id, organisation_type, organisation_name, contact_name, email, telephone, whatsapp, location, description, logo, verification_status, terms_accepted_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,NOW())")
                ->execute([$uid, $type, $bizId, $orgType, $name, $contact, $email, $phone, $wa, $loc, $desc, $logo, $verif]);
            evAudit(null, 'organiser.create', $name, null, null, 'organiser');
        }
        flash('success', t('Organiser profile saved.', 'Profil d\'organisateur enregistré.'));
        $next = ($_GET['next'] ?? '') === 'new' ? '/event-edit' : '/my-events';
        redirect(SITE_URL . $next);
    }
    $org = array_merge($org ?: [], ['organiser_type'=>$type,'business_id'=>$bizId,'organisation_type'=>$orgType,'organisation_name'=>$name,'contact_name'=>$contact,'email'=>$email,'telephone'=>$phone,'whatsapp'=>$wa,'location'=>$loc,'description'=>$desc]);
}

$v = fn(string $k, $d = '') => htmlspecialchars((string)($org[$k] ?? $d), ENT_QUOTES, 'UTF-8');
$curType = $org['organiser_type'] ?? ($businesses ? 'business' : 'individual');
$flash = flashAny();
$pageTitle = t('Organiser profile', 'Profil d\'organisateur') . ' — 237Biz Events';
require_once __DIR__ . '/includes/header.php';
?>
<style>
.eo-wrap{max-width:760px;margin:0 auto;padding:1.5rem 1rem 3rem}
.eo-wrap h1{font-family:'Fraunces',serif;font-weight:900;font-size:1.7rem;color:#f0faf5;margin:0 0 .3rem}
.eo-sub{color:#8db8a8;font-size:.9rem;margin-bottom:1.2rem}
.eo-card{background:rgba(255,255,255,.03);border:1px solid rgba(0,168,120,.15);border-radius:14px;padding:1.4rem}
.eo-card label{display:block;font-size:.8rem;font-weight:700;color:#c9e6da;margin:.9rem 0 .3rem}
.eo-card input[type=text],.eo-card input[type=email],.eo-card input[type=tel],.eo-card select,.eo-card textarea{width:100%;background:#0c1f17;border:1px solid rgba(0,168,120,.25);color:#e8f5ee;border-radius:8px;padding:.6rem .7rem;font:inherit}
.eo-types{display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:.6rem}
.eo-type{border:1px solid rgba(0,168,120,.25);border-radius:10px;padding:.7rem .8rem;cursor:pointer;color:#c9e6da;font-size:.88rem}
.eo-type input{margin-right:.4rem}.eo-type small{display:block;color:#8db8a8;margin-top:.2rem}
.eo-row{display:grid;grid-template-columns:1fr 1fr;gap:1rem}@media(max-width:600px){.eo-row{grid-template-columns:1fr}}
.eo-err{background:rgba(239,68,68,.1);border:1px solid rgba(239,68,68,.3);color:#fca5a5;border-radius:8px;padding:.6rem .9rem;margin-bottom:1rem;font-size:.85rem}
.eo-btn{background:#00a878;color:#fff;border:0;border-radius:8px;padding:.7rem 1.4rem;font-weight:800;cursor:pointer;margin-top:1.2rem}
.eo-hide{display:none}
select option,select optgroup{background:#0c1f17;color:#e8f5ee}
</style>
<div class="eo-wrap">
  <h1><?= t('Event organiser profile', 'Profil d\'organisateur d\'événements') ?></h1>
  <p class="eo-sub"><?= t('Tell us who is organising. You can publish events as a business, an organisation or an individual — no business listing required.', 'Dites-nous qui organise. Vous pouvez publier en tant qu\'entreprise, organisation ou particulier — sans fiche d\'entreprise.') ?></p>
  <?php foreach ($errors as $er): ?><div class="eo-err"><?= htmlspecialchars($er) ?></div><?php endforeach; ?>
  <form class="eo-card" method="POST" enctype="multipart/form-data">
    <?= csrfField() ?>
    <label><?= t('I am organising as', 'J\'organise en tant que') ?></label>
    <div class="eo-types">
      <?php if ($businesses): ?><label class="eo-type"><input type="radio" name="organiser_type" value="business" <?= $curType==='business'?'checked':'' ?>><?= t('A business','Une entreprise') ?><small><?= t('Use one of your 237Biz listings','Utiliser l\'une de vos fiches 237Biz') ?></small></label><?php endif; ?>
      <label class="eo-type"><input type="radio" name="organiser_type" value="organisation" <?= $curType==='organisation'?'checked':'' ?>><?= t('An organisation','Une organisation') ?><small><?= t('Church, school, NGO, association…','Église, école, ONG, association…') ?></small></label>
      <label class="eo-type"><input type="radio" name="organiser_type" value="individual" <?= $curType==='individual'?'checked':'' ?>><?= t('An individual','Un particulier') ?><small><?= t('Publishing as yourself','Publier en votre nom') ?></small></label>
    </div>

    <div id="f-business" class="<?= $curType==='business'?'':'eo-hide' ?>">
      <label><?= t('Business', 'Entreprise') ?></label>
      <select name="business_id"><?php foreach ($businesses as $b): ?><option value="<?= (int)$b['id'] ?>" <?= (int)($org['business_id'] ?? 0)===(int)$b['id']?'selected':'' ?>><?= htmlspecialchars($b['title']) ?></option><?php endforeach; ?></select>
    </div>
    <div id="f-org" class="<?= $curType==='organisation'?'':'eo-hide' ?>">
      <label><?= t('Type of organisation','Type d\'organisation') ?></label>
      <select name="organisation_type"><?php foreach ($orgTypes as $ot): ?><option <?= ($org['organisation_type'] ?? '')===$ot?'selected':'' ?>><?= htmlspecialchars($ot) ?></option><?php endforeach; ?></select>
      <label><?= t('Organisation name','Nom de l\'organisation') ?></label>
      <input type="text" name="organisation_name" maxlength="200" value="<?= $v('organisation_name') ?>">
    </div>

    <div class="eo-row">
      <div><label><?= t('Contact person / full name','Personne de contact / nom complet') ?></label><input type="text" name="contact_name" maxlength="150" required value="<?= $v('contact_name', $user['name'] ?? '') ?>"></div>
      <div><label>Email</label><input type="email" name="email" required value="<?= $v('email', $user['email'] ?? '') ?>"></div>
    </div>
    <div class="eo-row">
      <div><label><?= t('Telephone','Téléphone') ?></label><input type="tel" name="telephone" required value="<?= $v('telephone', $user['phone'] ?? '') ?>"></div>
      <div><label>WhatsApp (<?= t('optional','facultatif') ?>)</label><input type="tel" name="whatsapp" value="<?= $v('whatsapp') ?>"></div>
    </div>
    <label><?= t('Location (city / region)','Localisation (ville / région)') ?></label>
    <input type="text" name="location" maxlength="200" value="<?= $v('location') ?>">
    <label><?= t('About you / your organisation','À propos de vous / votre organisation') ?></label>
    <textarea name="description" rows="4"><?= $v('description') ?></textarea>
    <label><?= t('Logo or photo (optional, JPG/PNG/WebP, max 5 MB)','Logo ou photo (facultatif, JPG/PNG/WebP, 5 Mo max)') ?></label>
    <input type="file" name="logo" accept="image/jpeg,image/png,image/webp">
    <?php if (!$org): ?>
    <label style="display:flex;gap:.5rem;align-items:flex-start;font-weight:600"><input type="checkbox" name="accept_terms" value="1" style="width:auto;margin-top:.2rem"><span><?= t('I accept the','J\'accepte les') ?> <a href="<?= SITE_URL ?>/terms" target="_blank" style="color:#00a878"><?= t('terms','conditions') ?></a> <?= t('for publishing events on 237Biz.','pour publier des événements sur 237Biz.') ?></span></label>
    <?php endif; ?>
    <button class="eo-btn" type="submit"><?= t('Save profile','Enregistrer le profil') ?></button>
  </form>
</div>
<script>
document.querySelectorAll('input[name=organiser_type]').forEach(function(r){r.addEventListener('change',function(){
  var t=document.querySelector('input[name=organiser_type]:checked').value;
  document.getElementById('f-business').classList.toggle('eo-hide',t!=='business');
  document.getElementById('f-org').classList.toggle('eo-hide',t!=='organisation');
});});
</script>
<?php require_once __DIR__ . '/includes/footer.php'; ?>
