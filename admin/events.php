<?php
/**
 * admin/events.php — Admin: event moderation queue
 * URL: /admin/events
 */
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/flash-any.php';
require_once __DIR__ . '/../includes/ops-admin-helpers.php';
require_once __DIR__ . '/../includes/events-helpers.php';
evSweepExpired();
requireAnyAdmin();
$isFr = lang() === 'fr';

// ── Handle actions ────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $action = $_POST['action'] ?? '';
    $eid    = (int)($_POST['event_id'] ?? 0);
    if (!$eid) { redirect(SITE_URL . '/admin/events'); }

    requirePermission('event.manage');
    switch ($action) {
        case 'approve':
            db()->prepare("UPDATE events SET status='approved', rejection_note=NULL, reapproval_reason=NULL, approved_by=?, approved_at=NOW() WHERE id=?")->execute([(int)(currentUser()['id'] ?? 0), $eid]);
            opsAuditLog('event.approve', 'event', $eid);
            evAudit($eid, 'event.approve');
            flash('success', t('Event approved.','Événement approuvé.'));
            break;
        case 'reject':
            $note = trim($_POST['rejection_note'] ?? '');
            if (!$note) { flash('error', t('Please provide a rejection reason.','Veuillez indiquer un motif de refus.')); break; }
            db()->prepare("UPDATE events SET status='rejected', rejection_note=? WHERE id=?")->execute([$note, $eid]);
            opsAuditLog('event.reject', 'event', $eid, $note);
            evAudit($eid, 'event.reject', $note);
            flash('success', t('Event rejected.','Événement refusé.'));
            break;
        case 'cancel':
            db()->prepare("UPDATE events SET status='cancelled' WHERE id=?")->execute([$eid]);
            opsAuditLog('event.cancel', 'event', $eid);
            evAudit($eid, 'event.cancel', 'by admin');
            flash('success', t('Event cancelled.','Événement annulé.'));
            break;
        case 'feature':
            db()->prepare("UPDATE events SET featured=IF(featured,0,1) WHERE id=?")->execute([$eid]);
            opsAuditLog('event.toggle_featured', 'event', $eid);
            flash('success', t('Featured status toggled.','Statut "à la une" modifié.'));
            break;
        case 'request_changes':
            $note = trim($_POST['rejection_note'] ?? '');
            if (!$note) { flash('error', t('Please say what needs changing.','Veuillez indiquer ce qui doit être modifié.')); break; }
            db()->prepare("UPDATE events SET status='changes_requested', rejection_note=? WHERE id=?")->execute([$note, $eid]);
            opsAuditLog('event.request_changes', 'event', $eid, $note);
            evAudit($eid, 'event.request_changes', $note);
            flash('success', t('Changes requested — the organiser can edit and resubmit.','Modifications demandées — l\'organisateur peut corriger et soumettre à nouveau.'));
            break;
        case 'suspend':
            $note = trim($_POST['rejection_note'] ?? '');
            db()->prepare("UPDATE events SET status='suspended', rejection_note=? WHERE id=? AND status='approved'")->execute([$note ?: null, $eid]);
            opsAuditLog('event.suspend', 'event', $eid, $note);
            evAudit($eid, 'event.suspend', $note ?: null);
            flash('success', t('Event suspended and hidden from the public.','Événement suspendu et masqué au public.'));
            break;
        case 'unsuspend':
            db()->prepare("UPDATE events SET status='approved', rejection_note=NULL WHERE id=? AND status='suspended'")->execute([$eid]);
            opsAuditLog('event.unsuspend', 'event', $eid);
            evAudit($eid, 'event.unsuspend');
            flash('success', t('Event restored.','Événement rétabli.'));
            break;
        case 'delete':
            requireAnyAdmin('super'); // delete is super-admin-only
            db()->prepare("DELETE FROM events WHERE id=?")->execute([$eid]);
            opsAuditLog('event.delete', 'event', $eid);
            flash('success', t('Event deleted.','Événement supprimé.'));
            break;
    }
    redirect(SITE_URL . '/admin/events' . ($_SERVER['QUERY_STRING'] ? '?' . $_SERVER['QUERY_STRING'] : ''));
}

// ── Filters ───────────────────────────────────────────────────────────────
$tab    = in_array($_GET['tab'] ?? '', ['pending','changes_requested','approved','suspended','rejected','cancelled','expired','all']) ? $_GET['tab'] : 'pending';
$search = trim($_GET['q'] ?? '');
$fCat  = (int)($_GET['cat'] ?? 0);
$fFrom = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['from'] ?? '') ? $_GET['from'] : '';
$fTo   = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['to'] ?? '') ? $_GET['to'] : '';
$fCity = trim($_GET['city'] ?? '');
$page   = max(1, (int)($_GET['page'] ?? 1));
$perPage = 25;

// ── Status counts ─────────────────────────────────────────────────────────
try {
    $counts = db()->query("
        SELECT status, COUNT(*) AS n FROM events GROUP BY status
    ")->fetchAll(PDO::FETCH_KEY_PAIR);
} catch (Exception $e) { $counts = []; }

// ── Build query ───────────────────────────────────────────────────────────
$where  = [];
$params = [];
if ($tab !== 'all') {
    $where[]  = 'e.status = ?';
    $params[] = $tab;
}
if ($search) {
    $where[]  = '(e.title LIKE ? OR e.title_fr LIKE ? OR l.title LIKE ? OR o.organisation_name LIKE ?)';
    $s = '%' . $search . '%';
    array_push($params, $s, $s, $s, $s);
}
if ($fCat)  { $where[] = 'e.category_id = ?'; $params[] = $fCat; }
if ($fFrom) { $where[] = 'DATE(e.starts_at) >= ?'; $params[] = $fFrom; }
if ($fTo)   { $where[] = 'DATE(e.starts_at) <= ?'; $params[] = $fTo; }
if ($fCity) { $where[] = '(e.city LIKE ? OR e.region LIKE ?)'; array_push($params, "%$fCity%", "%$fCity%"); }
$whereClause = $where ? 'WHERE ' . implode(' AND ', $where) : '';

try {
    $cnt = db()->prepare("SELECT COUNT(*) FROM events e LEFT JOIN listings l ON l.id=e.listing_id LEFT JOIN event_organisers o ON o.id=e.organiser_profile_id $whereClause");
    $cnt->execute($params);
    $total = (int)$cnt->fetchColumn();
} catch (Exception $e) { $total = 0; }

$pages = max(1, (int)ceil($total / $perPage));
$page  = min($page, $pages);

try {
    $st = db()->prepare("
        SELECT e.*,
               l.title AS biz_name, l.slug AS biz_slug,
               o.organisation_name AS org_name, o.organiser_type AS org_type, o.verification_status AS org_verif,
               o.email AS org_email, o.telephone AS org_phone,
               c.name_en AS cat_en,
               (SELECT COUNT(*) FROM events e2 WHERE e2.organiser_profile_id = e.organiser_profile_id AND e.organiser_profile_id IS NOT NULL) AS org_events,
               COUNT(er.id) AS reg_count
        FROM events e
        LEFT JOIN listings l ON l.id = e.listing_id
        LEFT JOIN event_organisers o ON o.id = e.organiser_profile_id
        LEFT JOIN event_categories c ON c.id = e.category_id
        LEFT JOIN event_registrations er ON er.event_id = e.id
        $whereClause
        GROUP BY e.id
        ORDER BY FIELD(e.status,'pending','changes_requested','approved','suspended','rejected','cancelled','expired') ASC, e.created_at DESC
        LIMIT $perPage OFFSET " . (($page - 1) * $perPage)
    );
    $st->execute($params);
    $events = $st->fetchAll();
} catch (Exception $e) { $events = []; }

$flash = flashAny();
$pageTitle = t('Events Moderation','Modération des Événements') . ' — Admin';
require_once __DIR__ . '/../includes/header.php';

function adminEvUrl(array $ov = []): string {
    $p = array_merge([
        'tab'  => $_GET['tab']  ?? 'pending',
        'q'    => $_GET['q']    ?? '',
        'page' => $_GET['page'] ?? '',
    ], $ov);
    $p = array_filter($p, fn($v) => $v !== '');
    return SITE_URL . '/admin/events' . ($p ? '?' . http_build_query($p) : '');
}

$typeEmoji = [
    'workshop'=>'🛠','networking'=>'🤝','exhibition'=>'🖼',
    'conference'=>'🎤','social'=>'🎉','other'=>'📌',
];
$statusColour = [
    'changes_requested' => '#fb923c', 'suspended' => '#ef4444', 'expired' => '#5a8878',
    'pending'   => '#fbbf24',
    'approved'  => '#4ade80',
    'rejected'  => '#ef4444',
    'cancelled' => '#5a8878',
    'ended'     => '#5a8878',
];
?>
<style>
.ae-wrap  { max-width:1100px; margin:0 auto; padding:1.5rem 1rem; }
.ae-h1    { font-family:'Fraunces',serif; font-weight:900; font-size:1.7rem;
  color:#f0faf5; margin-bottom:1.2rem; }

.ae-top-bar { display:flex; flex-wrap:wrap; align-items:center;
  justify-content:space-between; gap:0.75rem; margin-bottom:1rem; }
.ae-search { display:flex; gap:0.4rem; }
.ae-search input {
  background:rgba(0,0,0,0.3); border:1px solid rgba(0,168,120,0.2);
  color:#e8f5ee; border-radius:9px; padding:0.5rem 0.85rem; font-size:0.85rem; width:220px;
}
.ae-search button {
  background:#00A878; color:#fff; border:none; border-radius:9px;
  padding:0.5rem 1rem; font-weight:700; font-size:0.85rem; cursor:pointer;
}

/* Tabs */
.ae-tabs { display:flex; flex-wrap:wrap; gap:0.35rem; margin-bottom:1.2rem; }
.ae-tab {
  padding:0.35rem 0.9rem; border-radius:99px; font-size:0.82rem; font-weight:700;
  text-decoration:none; background:rgba(255,255,255,0.03);
  border:1px solid rgba(0,168,120,0.1); color:#8db8a8; transition:all 0.12s;
}
.ae-tab:hover, .ae-tab.active {
  background:rgba(0,168,120,0.12); color:#e8f5ee; border-color:rgba(0,168,120,0.3);
}
.ae-tab.active { font-weight:800; }
.ae-badge {
  display:inline-block; background:rgba(0,168,120,0.2); color:#00A878;
  font-size:0.65rem; font-weight:900; padding:0.05rem 0.4rem;
  border-radius:99px; margin-left:0.25rem; vertical-align:middle;
}
.ae-badge.red { background:rgba(239,68,68,0.2); color:#ef4444; }
.ae-badge.yellow { background:rgba(251,191,36,0.2); color:#fbbf24; }

.ae-flash-ok  { background:rgba(74,222,128,0.1); border:1px solid rgba(74,222,128,0.25);
  color:#4ade80; border-radius:8px; padding:0.6rem 0.9rem; margin-bottom:1rem; font-size:0.85rem; }
.ae-flash-err { background:rgba(239,68,68,0.1); border:1px solid rgba(239,68,68,0.25);
  color:#ef4444; border-radius:8px; padding:0.6rem 0.9rem; margin-bottom:1rem; font-size:0.85rem; }

/* Table */
.ae-table-wrap { overflow-x:auto; }
table.ae-table { width:100%; border-collapse:collapse; font-size:0.82rem; }
.ae-table th {
  text-align:left; padding:0.5rem 0.75rem; font-size:0.7rem; font-weight:800;
  letter-spacing:0.06em; text-transform:uppercase; color:#5a8878;
  border-bottom:1px solid rgba(0,168,120,0.1); white-space:nowrap;
}
.ae-table td {
  padding:0.7rem 0.75rem; border-bottom:1px solid rgba(255,255,255,0.04);
  color:#8db8a8; vertical-align:top;
}
.ae-table tr:hover td { background:rgba(255,255,255,0.02); }
.ae-ev-title { font-weight:700; color:#e8f5ee; font-size:0.88rem; }
.ae-ev-date  { font-size:0.75rem; color:#5a8878; }
.ae-status {
  font-size:0.7rem; font-weight:800; padding:0.18rem 0.6rem; border-radius:99px;
  display:inline-block;
}

/* Action buttons */
.ae-actions { display:flex; flex-wrap:wrap; gap:0.3rem; }
.ae-btn {
  font-size:0.72rem; font-weight:700; padding:0.22rem 0.65rem; border-radius:6px;
  cursor:pointer; border:none; text-decoration:none; display:inline-block;
}
.ae-btn-approve { background:rgba(74,222,128,0.15); color:#4ade80; }
.ae-btn-reject  { background:rgba(239,68,68,0.12); color:#ef4444; }
.ae-btn-cancel  { background:rgba(251,191,36,0.12); color:#fbbf24; }
.ae-btn-feature { background:rgba(0,168,120,0.12); color:#00A878; }
.ae-btn-delete  { background:rgba(239,68,68,0.08); color:#ef4444; }
.ae-btn-view    { background:rgba(96,165,250,0.12); color:#60a5fa; }

/* Inline reject form row */
.ae-mod-row { display:none; }
.ae-mod-row td {
  background:rgba(239,68,68,0.05); border-bottom:2px solid rgba(239,68,68,0.15);
}
.ae-mod-inner { display:flex; gap:0.5rem; align-items:flex-start; }
.ae-mod-inner input {
  flex:1; background:rgba(0,0,0,0.3); border:1px solid rgba(239,68,68,0.25);
  color:#e8f5ee; border-radius:8px; padding:0.5rem 0.7rem; font-size:0.83rem;
}
.ae-mod-inner input:focus { outline:none; border-color:#ef4444; }

/* Empty */
.ae-empty { text-align:center; padding:3.5rem; color:#5a8878; }

/* Pagination */
.ae-pages { display:flex; gap:0.35rem; justify-content:center; margin-top:1.2rem; flex-wrap:wrap; }
.ae-pages a, .ae-pages span {
  padding:0.28rem 0.75rem; border-radius:6px; font-size:0.8rem; text-decoration:none;
  background:rgba(255,255,255,0.03); border:1px solid rgba(0,168,120,0.1); color:#8db8a8;
}
.ae-pages a:hover { border-color:rgba(0,168,120,0.35); color:#e8f5ee; }
.ae-pages .cur    { background:#00A878; color:#fff; border-color:#00A878; }
select option,select optgroup{background:#0c1f17;color:#e8f5ee}
</style>

<div class="ae-wrap">
  <h1 class="ae-h1">📅 <?= t('Events Moderation','Modération des Événements') ?></h1>

  <!-- Top bar -->
  <div class="ae-top-bar">
    <form method="GET" action="<?= SITE_URL ?>/admin/events" class="ae-search">
      <input type="hidden" name="tab" value="<?= htmlspecialchars($tab, ENT_QUOTES, 'UTF-8') ?>">
      <input type="text" name="q" value="<?= htmlspecialchars($search, ENT_QUOTES, 'UTF-8') ?>"
             placeholder="<?= t('Search events…','Chercher…') ?>">
      <button type="submit">🔍</button>
    </form>
    <a href="<?= SITE_URL ?>/admin/event-categories" class="ae-btn" style="margin-right:.5rem"><?= t('Categories','Catégories') ?></a>
    <a href="<?= SITE_URL ?>/events" target="_blank"
       style="font-size:0.82rem;color:#5a8878;text-decoration:none;">
      👁 <?= t('View public events','Voir les événements publics') ?>
    </a>
  </div>

  <!-- Filters -->
  <form method="GET" action="<?= SITE_URL ?>/admin/events" class="ae-search" style="flex-wrap:wrap;margin-bottom:1rem;">
    <input type="hidden" name="tab" value="<?= htmlspecialchars($tab, ENT_QUOTES, 'UTF-8') ?>">
    <select name="cat" style="background:#0c1f17;color:#e8f5ee;border:1px solid rgba(0,168,120,.25);border-radius:8px;padding:.4rem;">
      <option value=""><?= t('All categories','Toutes catégories') ?></option>
      <?php foreach (evCategories(false) as $c): ?><option value="<?= (int)$c['id'] ?>" <?= $fCat===(int)$c['id']?'selected':'' ?>><?= htmlspecialchars(evCatName($c)) ?></option><?php endforeach; ?>
    </select>
    <input type="text" name="city" value="<?= htmlspecialchars($fCity, ENT_QUOTES, 'UTF-8') ?>" placeholder="<?= t('City / region','Ville / région') ?>">
    <input type="date" name="from" value="<?= htmlspecialchars($fFrom) ?>" title="<?= t('Event date from','Événement à partir du') ?>">
    <input type="date" name="to" value="<?= htmlspecialchars($fTo) ?>" title="<?= t('Event date to','Événement jusqu\'au') ?>">
    <input type="hidden" name="q" value="<?= htmlspecialchars($search, ENT_QUOTES, 'UTF-8') ?>">
    <button type="submit"><?= t('Filter','Filtrer') ?></button>
  </form>

  <!-- Tabs -->
  <div class="ae-tabs">
    <?php
    $tabs = [
      'pending'   => ['label'=>t('Pending','En attente'),   'cls'=>'yellow'],
      'changes_requested' => ['label'=>t('Changes requested','Modifs demandées'), 'cls'=>'yellow'],
      'approved'  => ['label'=>t('Approved','Approuvés'),   'cls'=>''],
      'suspended' => ['label'=>t('Suspended','Suspendus'), 'cls'=>'red'],
      'expired'   => ['label'=>t('Expired','Expirés'), 'cls'=>''],
      'rejected'  => ['label'=>t('Rejected','Refusés'),     'cls'=>'red'],
      'cancelled' => ['label'=>t('Cancelled','Annulés'),    'cls'=>''],
      'all'       => ['label'=>t('All','Tous'),             'cls'=>''],
    ];
    foreach ($tabs as $tv => $td):
      $n = $tv === 'all' ? array_sum($counts) : ($counts[$tv] ?? 0);
    ?>
      <a href="<?= adminEvUrl(['tab'=>$tv,'page'=>'']) ?>" class="ae-tab <?= $tab===$tv?'active':'' ?>">
        <?= $td['label'] ?>
        <?php if ($n > 0): ?>
          <span class="ae-badge <?= $td['cls'] ?>"><?= $n ?></span>
        <?php endif; ?>
      </a>
    <?php endforeach; ?>
  </div>

  <!-- Flash -->
  <?php if ($flash): ?>
    <div class="ae-flash-<?= $flash['type']==='success'?'ok':'err' ?>">
      <?= htmlspecialchars($flash['msg'] ?? '', ENT_QUOTES, 'UTF-8') ?>
    </div>
  <?php endif; ?>

  <!-- Table -->
  <div class="ae-table-wrap">
    <?php if ($events): ?>
      <table class="ae-table">
        <thead>
          <tr>
            <th><?= t('Event','Événement') ?></th>
            <th><?= t('Organiser','Organisateur') ?></th>
            <th><?= t('Date','Date') ?></th>
            <th><?= t('Type','Type') ?></th>
            <th><?= t('Regs','Inscrits') ?></th>
            <th><?= t('Status','Statut') ?></th>
            <th><?= t('Actions','Actions') ?></th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($events as $ev):
            $sc = $statusColour[$ev['status']] ?? '#8db8a8';
            $et = htmlspecialchars($ev['title'], ENT_QUOTES, 'UTF-8');
          ?>
            <tr id="row-<?= $ev['id'] ?>">
              <td>
                <div class="ae-ev-title"><?= $et ?></div>
                <?php if ($ev['title_fr']): ?>
                  <div class="ae-ev-date"><?= htmlspecialchars($ev['title_fr'], ENT_QUOTES, 'UTF-8') ?></div>
                <?php endif; ?>
                <?php if ($ev['featured']): ?>
                  <span style="font-size:0.65rem;color:#00A878;">⭐ <?= t('Featured','À la une') ?></span>
                <?php endif; ?>
              </td>
              <td>
                <?php if ($ev['org_name']): ?>
                  <div style="font-size:.82rem;color:#e8f5ee;font-weight:700;"><?= htmlspecialchars($ev['org_name'], ENT_QUOTES, 'UTF-8') ?></div>
                  <div class="ae-ev-date"><?= htmlspecialchars(ucfirst($ev['org_type']), ENT_QUOTES, 'UTF-8') ?> · <?= htmlspecialchars($ev['org_verif'], ENT_QUOTES, 'UTF-8') ?> · <?= (int)$ev['org_events'] ?> <?= t('events','événements') ?></div>
                  <div class="ae-ev-date"><?= htmlspecialchars((string)$ev['org_email'], ENT_QUOTES, 'UTF-8') ?> · <?= htmlspecialchars((string)$ev['org_phone'], ENT_QUOTES, 'UTF-8') ?></div>
                <?php endif; ?>
                <?php if (!empty($ev['reapproval_reason'])): ?><div class="ae-ev-date" style="color:#fbbf24;"><?= htmlspecialchars($ev['reapproval_reason'], ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>
                <?php if ($ev['biz_name']): ?>
                  <a href="<?= SITE_URL ?>/listing/<?= htmlspecialchars($ev['biz_slug'], ENT_QUOTES, 'UTF-8') ?>"
                     target="_blank" style="color:#00A878;text-decoration:none;font-size:0.8rem;">
                    <?= htmlspecialchars($ev['biz_name'], ENT_QUOTES, 'UTF-8') ?>
                  </a>
                <?php elseif (!$ev['org_name']): ?>
                  <span style="color:#5a8878;">—</span>
                <?php endif; ?>
              </td>
              <td>
                <div class="ae-ev-date"><?= date('d M Y', strtotime($ev['starts_at'])) ?></div>
                <div class="ae-ev-date"><?= date('H:i', strtotime($ev['starts_at'])) ?></div>
              </td>
              <td><?= ($typeEmoji[$ev['event_type']] ?? '📌') ?> <?= htmlspecialchars($ev['event_type'], ENT_QUOTES, 'UTF-8') ?></td>
              <td style="text-align:center;"><?= $ev['reg_count'] ?><?= $ev['capacity'] ? '/'.$ev['capacity'] : '' ?></td>
              <td>
                <span class="ae-status" style="background:<?= $sc ?>22;color:<?= $sc ?>;">
                  <?= ucfirst(str_replace('_',' ',$ev['status'])) ?>
                </span>
              </td>
              <td>
                <div class="ae-actions">
                  <?php if ($ev['status'] === 'approved'): ?>
                    <a href="<?= SITE_URL ?>/event/<?= htmlspecialchars($ev['slug'], ENT_QUOTES, 'UTF-8') ?>"
                       target="_blank" class="ae-btn ae-btn-view">👁</a>
                  <?php endif; ?>

                  <?php if ($ev['status'] === 'pending'): ?>
                    <form method="POST" style="display:inline;">
                      <?= csrf() ?>
                      <input type="hidden" name="action" value="approve">
                      <input type="hidden" name="event_id" value="<?= $ev['id'] ?>">
                      <button type="submit" class="ae-btn ae-btn-approve">✔ <?= t('Approve','Approuver') ?></button>
                    </form>
                    <button class="ae-btn ae-btn-reject" onclick="toggleModRow(<?= $ev['id'] ?>, 'reject')">
                      ✕ <?= t('Reject','Refuser') ?>
                    </button>
                    <button class="ae-btn" style="background:rgba(251,146,60,.15);color:#fb923c;" onclick="toggleModRow(<?= $ev['id'] ?>, 'request_changes')">
                      ✎ <?= t('Request changes','Demander des modifs') ?>
                    </button>
                  <?php endif; ?>
                  <?php if ($ev['status'] === 'suspended'): ?>
                    <form method="POST" style="display:inline;"><?= csrf() ?><input type="hidden" name="action" value="unsuspend"><input type="hidden" name="event_id" value="<?= $ev['id'] ?>">
                      <button type="submit" class="ae-btn ae-btn-approve">↺ <?= t('Restore','Rétablir') ?></button></form>
                  <?php endif; ?>
                  <?php if ($ev['status'] === 'approved'): ?>
                    <button class="ae-btn ae-btn-cancel" onclick="toggleModRow(<?= $ev['id'] ?>, 'suspend')">⏸ <?= t('Suspend','Suspendre') ?></button>
                  <?php endif; ?>

                  <?php if ($ev['status'] === 'rejected'): ?>
                    <form method="POST" style="display:inline;">
                      <?= csrf() ?>
                      <input type="hidden" name="action" value="approve">
                      <input type="hidden" name="event_id" value="<?= $ev['id'] ?>">
                      <button type="submit" class="ae-btn ae-btn-approve">↺ <?= t('Reactivate','Réactiver') ?></button>
                    </form>
                  <?php endif; ?>

                  <?php if ($ev['status'] === 'approved'): ?>
                    <form method="POST" style="display:inline;">
                      <?= csrf() ?>
                      <input type="hidden" name="action" value="cancel">
                      <input type="hidden" name="event_id" value="<?= $ev['id'] ?>">
                      <button type="submit" class="ae-btn ae-btn-cancel"
                              onclick="return confirm('<?= t('Cancel this event?','Annuler cet événement ?') ?>')">
                        ✕ <?= t('Cancel','Annuler') ?>
                      </button>
                    </form>
                    <form method="POST" style="display:inline;">
                      <?= csrf() ?>
                      <input type="hidden" name="action" value="feature">
                      <input type="hidden" name="event_id" value="<?= $ev['id'] ?>">
                      <button type="submit" class="ae-btn ae-btn-feature">
                        <?= $ev['featured'] ? '★' : '☆' ?> <?= t('Feature','À la une') ?>
                      </button>
                    </form>
                  <?php endif; ?>

                  <?php if (isSuperAdmin()): ?>
                  <form method="POST" style="display:inline;">
                    <?= csrf() ?>
                    <input type="hidden" name="action" value="delete">
                    <input type="hidden" name="event_id" value="<?= $ev['id'] ?>">
                    <button type="submit" class="ae-btn ae-btn-delete"
                            onclick="return confirm('<?= t('Delete permanently?','Supprimer définitivement ?') ?>')">
                      🗑
                    </button>
                  </form>
                  <?php endif; ?>
                </div>
              </td>
            </tr>

            <!-- Inline reject form -->
            <tr class="ae-mod-row" id="mod-<?= $ev['id'] ?>">
              <td colspan="7">
                <form method="POST">
                  <?= csrf() ?>
                  <input type="hidden" name="action" value="reject" class="mod-action">
                  <input type="hidden" name="event_id" value="<?= $ev['id'] ?>">
                  <div class="ae-mod-inner">
                    <input type="text" name="rejection_note"
                           placeholder="<?= t('Reason / what needs changing (shown to organiser)','Motif / modifications demandées (affiché à l\'organisateur)') ?>">
                    <button type="submit" class="ae-btn ae-btn-reject">
                      <?= t('Confirm','Confirmer') ?>
                    </button>
                    <button type="button" class="ae-btn" onclick="toggleModRow(<?= $ev['id'] ?>)"
                            style="background:rgba(255,255,255,0.06);color:#8db8a8;">
                      <?= t('Cancel','Annuler') ?>
                    </button>
                  </div>
                </form>
              </td>
            </tr>

          <?php endforeach; ?>
        </tbody>
      </table>

    <?php else: ?>
      <div class="ae-empty">
        📅 <?= t('No events found.','Aucun événement trouvé.') ?>
      </div>
    <?php endif; ?>
  </div>

  <!-- Pagination -->
  <?php if ($pages > 1): ?>
    <div class="ae-pages">
      <?php for ($p = 1; $p <= min($pages, 10); $p++): ?>
        <?php if ($p === $page): ?>
          <span class="cur"><?= $p ?></span>
        <?php else: ?>
          <a href="<?= adminEvUrl(['page' => $p]) ?>"><?= $p ?></a>
        <?php endif; ?>
      <?php endfor; ?>
    </div>
  <?php endif; ?>
</div>

<script>
function toggleModRow(id, action) {
  const row = document.getElementById('mod-' + id);
  if (!row) return;
  const open = row.style.display === 'table-row';
  // close all
  document.querySelectorAll('.ae-mod-row').forEach(r => r.style.display = 'none');
  if (!open) {
    row.style.display = 'table-row';
    if (action) { const a = row.querySelector('.mod-action'); if (a) a.value = action; }
    row.querySelector('input[type=text]')?.focus();
  }
}
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
