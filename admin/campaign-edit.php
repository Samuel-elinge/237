<?php
/**
 * admin/campaign-edit.php — create / edit a marketing campaign, with UTM link generator and QR code.
 */
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/ops-admin-helpers.php';
require_once __DIR__ . '/../includes/marketing-campaigns.php';
requireAnyAdmin();
$u = currentUser();
if (!mcReady()) { flash('error', 'Run migration 019 first.'); redirect(SITE_URL . '/admin/campaigns.php'); }

$id = (int)($_GET['id'] ?? 0);
$c = $id ? mcGet($id) : null;
if ($id && !$c) { flash('error', 'Campaign not found.'); redirect(SITE_URL . '/admin/campaigns.php'); }
$errors = [];
$v = $c ?: ['name' => '', 'description' => '', 'business_id' => (int)($_GET['business_id'] ?? 0), 'campaign_type' => 'brand_awareness', 'channel' => 'facebook',
            'start_date' => '', 'end_date' => '', 'budget' => '', 'spend' => '', 'currency' => 'XAF', 'objective' => '', 'target_audience' => '',
            'assigned_partner_id' => '', 'utm_source' => '', 'utm_medium' => '', 'utm_campaign' => '', 'utm_content' => '', 'utm_term' => '', 'status' => 'draft'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $in = $_POST;
    if (empty($in['business_id']) && preg_match('/#(\d+)\]?\s*$/', (string)($in['business_lookup'] ?? ''), $m)) $in['business_id'] = $m[1];
    $res = mcSave($in, $id ?: null, $u);
    if ($res['ok']) {
        flash('success', $id ? 'Campaign saved.' : 'Campaign created. Your tracking link and QR code are below.');
        redirect(SITE_URL . '/admin/campaign-edit.php?id=' . $res['id']);
    }
    $errors = $res['errors'];
    $v = array_merge($v, $in);
}

$biz = db()->query("SELECT id, title, slug FROM listings WHERE status='approved' ORDER BY title LIMIT 3000")->fetchAll(PDO::FETCH_ASSOC);
$bizMap = []; $bizLabel = '';
foreach ($biz as $b) { $bizMap[$b['id']] = $b['slug']; if ((int)$b['id'] === (int)$v['business_id']) $bizLabel = $b['title'] . ' [#' . $b['id'] . ']'; }
$partners = db()->query("SELECT id, name FROM users WHERE role='growth_partner' ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);
$log = $id ? db()->query("SELECT l.*, u.name AS uname FROM marketing_campaign_log l LEFT JOIN users u ON u.id=l.user_id WHERE l.campaign_id=" . (int)$id . " ORDER BY l.id DESC LIMIT 15")->fetchAll(PDO::FETCH_ASSOC) : [];

$pageTitle = ($c ? 'Edit campaign' : 'New campaign') . ' — Admin';
require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/includes/nav.php';
adminNav('campaign-edit'); adminNavAssets();
$in = 'width:100%;';
?>
<div class="page-header"><div class="container">
  <h1 style="font-family:'Fraunces',serif;font-weight:900;font-size:2rem;"><?= $c ? 'Edit campaign' : 'New campaign' ?></h1>
  <p style="font-size:.85rem;"><a href="<?= e(SITE_URL) ?>/admin/campaigns.php">← All campaigns</a><?= $c ? ' · <a href="' . e(SITE_URL) . '/campaign-performance.php?id=' . (int)$c['id'] . '">View results</a> · ID <code>' . e($c['campaign_code']) . '</code>' : '' ?></p>
</div></div>
<section class="page-section"><div class="container">
<?php foreach ($errors as $er): ?><div class="flash flash-error" style="margin-bottom:.5rem;"><?= e($er) ?></div><?php endforeach; ?>

<?php if ($c): $track = mcTrackingUrl($c, false); $qr = mcTrackingUrl($c, true); ?>
<div class="listing-widget"><h4>Tracking link &amp; QR code</h4>
  <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(280px,1fr));gap:1rem;align-items:start;">
    <div>
      <label style="font-size:.76rem;color:var(--muted);">Campaign link (share on social, email, WhatsApp, ads)</label>
      <textarea readonly rows="3" style="<?= $in ?>font-size:.78rem;" onclick="this.select()"><?= e($track) ?></textarea>
      <label style="font-size:.76rem;color:var(--muted);">QR link (for print — scans are counted separately)</label>
      <textarea readonly rows="3" style="<?= $in ?>font-size:.78rem;" onclick="this.select()"><?= e($qr) ?></textarea>
    </div>
    <div style="text-align:center;"><img src="<?= e(mcQrImageUrl($qr, 220)) ?>" width="180" height="180" alt="Campaign QR code" style="border:1px solid var(--border);border-radius:8px;background:#fff;">
      <div style="font-size:.78rem;margin-top:.4rem;"><a href="<?= e(mcQrImageUrl($qr, 1000)) ?>" target="_blank" rel="noopener">Open large version ↗</a></div></div>
  </div>
</div>
<?php endif; ?>

<form method="POST" class="listing-widget" id="mcForm">
  <input type="hidden" name="csrf" value="<?= csrf() ?>">
  <h4>Campaign details</h4>
  <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:.9rem;">
    <div><label>Campaign name *</label><input type="text" name="name" id="f-name" value="<?= e($v['name']) ?>" maxlength="150" required style="<?= $in ?>"></div>
    <div><label>Business *</label>
      <input type="text" name="business_lookup" id="f-biz" list="bizlist" value="<?= e($bizLabel) ?>" placeholder="Start typing a business name" autocomplete="off" required style="<?= $in ?>">
      <input type="hidden" name="business_id" id="f-bizid" value="<?= (int)$v['business_id'] ?: '' ?>">
      <datalist id="bizlist"><?php foreach ($biz as $b): ?><option value="<?= e($b['title'] . ' [#' . $b['id'] . ']') ?>"></option><?php endforeach; ?></datalist></div>
    <div><label>Campaign type *</label><select name="campaign_type" style="<?= $in ?>"><?php foreach (mcTypes() as $k => $l): ?><option value="<?= e($k) ?>" <?= $v['campaign_type'] === $k ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></div>
    <div><label>Marketing channel *</label><select name="channel" id="f-channel" style="<?= $in ?>"><?php foreach (mcChannels() as $k => $l): ?><option value="<?= e($k) ?>" <?= $v['channel'] === $k ? 'selected' : '' ?>><?= e($l[0]) ?></option><?php endforeach; ?></select></div>
    <div><label>Start date</label><input type="date" name="start_date" value="<?= e($v['start_date'] ?? '') ?>" style="<?= $in ?>"></div>
    <div><label>End date</label><input type="date" name="end_date" value="<?= e($v['end_date'] ?? '') ?>" style="<?= $in ?>"></div>
    <div><label>Budget</label><input type="number" step="0.01" min="0" name="budget" value="<?= e($v['budget'] ?? '') ?>" style="<?= $in ?>"></div>
    <div><label>Expenditure to date</label><input type="number" step="0.01" min="0" name="spend" value="<?= e($v['spend'] ?? '') ?>" style="<?= $in ?>"></div>
    <div><label>Currency</label><input type="text" name="currency" maxlength="8" value="<?= e($v['currency'] ?: 'XAF') ?>" style="<?= $in ?>"></div>
    <div><label>Assigned marketing partner</label><select name="assigned_partner_id" style="<?= $in ?>"><option value="">— none —</option>
      <?php foreach ($partners as $p): ?><option value="<?= (int)$p['id'] ?>" <?= (int)$v['assigned_partner_id'] === (int)$p['id'] ? 'selected' : '' ?>><?= e($p['name']) ?></option><?php endforeach; ?></select></div>
    <?php if (!$c): ?><div><label>Starting status</label><select name="status" style="<?= $in ?>"><?php foreach (['draft' => 'Draft', 'scheduled' => 'Scheduled', 'active' => 'Active'] as $k => $l): ?><option value="<?= $k ?>" <?= ($v['status'] ?? 'draft') === $k ? 'selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select>
      <div style="font-size:.7rem;color:var(--muted);">Draft campaigns record no visits; use Scheduled or Active before sharing the link.</div></div><?php endif; ?>
  </div>
  <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(300px,1fr));gap:.9rem;margin-top:.9rem;">
    <div><label>Description</label><textarea name="description" rows="3" style="<?= $in ?>"><?= e($v['description'] ?? '') ?></textarea></div>
    <div><label>Objective</label><textarea name="objective" rows="3" style="<?= $in ?>"><?= e($v['objective'] ?? '') ?></textarea></div>
    <div><label>Target audience</label><textarea name="target_audience" rows="3" style="<?= $in ?>"><?= e($v['target_audience'] ?? '') ?></textarea></div>
  </div>

  <h4 style="margin-top:1.2rem;">UTM link generator</h4>
  <p style="font-size:.78rem;color:var(--muted);">Filled in from the channel and name; adjust if you need to. Letters, numbers and underscores only.</p>
  <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:.9rem;">
    <div><label>utm_source</label><input type="text" name="utm_source" id="u-source" value="<?= e($v['utm_source']) ?>" style="<?= $in ?>"></div>
    <div><label>utm_medium</label><input type="text" name="utm_medium" id="u-medium" value="<?= e($v['utm_medium']) ?>" style="<?= $in ?>"></div>
    <div><label>utm_campaign</label><input type="text" name="utm_campaign" id="u-campaign" value="<?= e($v['utm_campaign']) ?>" style="<?= $in ?>"></div>
    <div><label>utm_content (optional)</label><input type="text" name="utm_content" id="u-content" value="<?= e($v['utm_content'] ?? '') ?>" style="<?= $in ?>"></div>
    <div><label>utm_term (optional)</label><input type="text" name="utm_term" id="u-term" value="<?= e($v['utm_term'] ?? '') ?>" style="<?= $in ?>"></div>
  </div>
  <div style="margin-top:.8rem;"><label style="font-size:.76rem;color:var(--muted);">Link preview (the internal campaign ID is added when you save)</label>
    <input type="text" readonly id="u-preview" style="<?= $in ?>font-size:.78rem;"></div>
  <div style="margin-top:1.1rem;display:flex;gap:.6rem;"><button class="btn btn-primary" type="submit"><?= $c ? 'Save changes' : 'Create campaign' ?></button>
    <a class="btn btn-outline" href="<?= e(SITE_URL) ?>/admin/campaigns.php">Cancel</a></div>
</form>

<?php if ($log): ?><div class="listing-widget"><h4>History</h4><table class="data-table"><tbody>
  <?php foreach ($log as $l): ?><tr style="font-size:.78rem;"><td style="white-space:nowrap;"><?= e($l['created_at']) ?></td><td><?= e($l['uname'] ?? 'system') ?></td><td><?= e($l['action']) ?></td><td><?= e($l['detail']) ?></td></tr><?php endforeach; ?>
</tbody></table></div><?php endif; ?>
</div></section>
<script>
(function(){
  var slugs = <?= json_encode((object)$bizMap) ?>, mediums = <?= json_encode(array_map(fn($c) => $c[1], mcChannels())) ?>;
  var $ = function(i){return document.getElementById(i)};
  var slug = function(s,m){return (s||'').toLowerCase().replace(/[^a-z0-9]+/g,'_').replace(/^_+|_+$/g,'').slice(0,m||60)};
  var touched = {};
  ['u-source','u-medium','u-campaign'].forEach(function(i){ if($(i).value) touched[i]=true; $(i).addEventListener('input',function(){touched[i]=true;preview()}) });
  function bizId(){ var m = ($('f-biz').value||'').match(/#(\d+)\]\s*$/); $('f-bizid').value = m ? m[1] : ''; return m ? m[1] : ''; }
  function fill(){
    if(!touched['u-source']) $('u-source').value = $('f-channel').value;
    if(!touched['u-medium']) $('u-medium').value = mediums[$('f-channel').value] || 'other';
    if(!touched['u-campaign']) $('u-campaign').value = slug($('f-name').value,100);
  }
  function preview(){
    var b = bizId(), base = '<?= e(rtrim(SITE_URL,'/')) ?>/listing/' + (slugs[b] || '{business}');
    var q = [['utm_source',$('u-source').value],['utm_medium',$('u-medium').value],['utm_campaign',$('u-campaign').value],['utm_content',$('u-content').value],['utm_term',$('u-term').value]]
      .filter(function(p){return p[1]}).map(function(p){return p[0]+'='+encodeURIComponent(slug(p[1],100))});
    $('u-preview').value = base + '?' + q.join('&') + '&cid=CMP-XXXXXXXX';
  }
  ['f-name','f-channel'].forEach(function(i){ $(i).addEventListener('input',function(){fill();preview()}) });
  ['f-biz','u-content','u-term'].forEach(function(i){ $(i).addEventListener('input',preview) });
  fill(); preview();
})();
</script>
<?php require_once __DIR__ . '/../includes/footer.php'; ?>
