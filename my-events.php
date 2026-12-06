<?php
/**
 * my-events.php — organiser dashboard: all events you manage, with status and registration counts
 * URL: /my-events
 */
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/flash-any.php';
require_once __DIR__ . '/includes/events-helpers.php';
requireLogin();
$user = currentUser();
$uid  = (int)$user['id'];
evSweepExpired();

$org = evOrganiserForUser($uid);
if (!$org) redirect(SITE_URL . '/event-organiser?next=new');

$filter = $_GET['s'] ?? 'all';
try {
    $st = db()->prepare("
        SELECT e.*, c.name_en AS cat_en, c.name_fr AS cat_fr, COUNT(r.id) AS reg_total
        FROM events e
        LEFT JOIN event_categories c ON c.id = e.category_id
        LEFT JOIN event_registrations r ON r.event_id = e.id AND r.status <> 'cancelled'
        WHERE e.organiser_profile_id = ? OR e.listing_id IN (SELECT id FROM listings WHERE user_id = ?)
        GROUP BY e.id
        ORDER BY e.starts_at DESC");
    $st->execute([(int)$org['id'], $uid]);
    $events = $st->fetchAll();
} catch (Throwable $e) { $events = []; }

$groups = ['all'=>null, 'live'=>['approved'], 'review'=>['pending','changes_requested'], 'draft'=>['draft'], 'past'=>['expired','ended','cancelled','rejected','suspended']];
$counts = []; foreach ($groups as $k => $sts) $counts[$k] = $sts ? count(array_filter($events, fn($x) => in_array($x['status'], $sts, true))) : count($events);
if (!isset($groups[$filter])) $filter = 'all';
$shown = $groups[$filter] ? array_values(array_filter($events, fn($x) => in_array($x['status'], $groups[$filter], true))) : $events;

$label = ['draft'=>[t('Draft','Brouillon'),'#8db8a8'],'pending'=>[t('In review','En examen'),'#fbbf24'],'changes_requested'=>[t('Changes requested','Modifications demandées'),'#fb923c'],
          'approved'=>[t('Live','En ligne'),'#4ade80'],'rejected'=>[t('Rejected','Refusé'),'#ef4444'],'cancelled'=>[t('Cancelled','Annulé'),'#5a8878'],
          'ended'=>[t('Ended','Terminé'),'#5a8878'],'expired'=>[t('Ended','Terminé'),'#5a8878'],'suspended'=>[t('Suspended','Suspendu'),'#ef4444']];
$flash = flashAny();
$pageTitle = t('My events', 'Mes événements') . ' — 237Biz';
require_once __DIR__ . '/includes/header.php';
?>
<style>
.me-wrap{max-width:980px;margin:0 auto;padding:1.5rem 1rem 3rem}
.me-head{display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:.8rem;margin-bottom:1rem}
.me-head h1{font-family:'Fraunces',serif;font-weight:900;font-size:1.7rem;color:#f0faf5;margin:0}
.me-org{color:#8db8a8;font-size:.85rem}.me-org a{color:#00a878}
.me-btn{background:#00a878;color:#fff;border-radius:8px;padding:.6rem 1.1rem;font-weight:800;text-decoration:none;font-size:.9rem}
.me-tabs{display:flex;flex-wrap:wrap;gap:.4rem;margin-bottom:1rem}
.me-tab{padding:.35rem .85rem;border-radius:99px;font-size:.82rem;font-weight:700;text-decoration:none;background:rgba(255,255,255,.04);border:1px solid rgba(0,168,120,.12);color:#8db8a8}
.me-tab.on{background:rgba(0,168,120,.14);color:#e8f5ee;border-color:rgba(0,168,120,.4)}
.me-card{display:grid;grid-template-columns:84px 1fr auto;gap:.9rem;align-items:center;background:rgba(255,255,255,.03);border:1px solid rgba(0,168,120,.12);border-radius:12px;padding:.8rem;margin-bottom:.7rem}
.me-card img,.me-ph{width:84px;height:84px;object-fit:cover;border-radius:8px;background:#0c1f17}
.me-t{font-weight:800;color:#f0faf5}.me-m{color:#8db8a8;font-size:.82rem;margin-top:.2rem}
.me-pill{display:inline-block;padding:.12rem .55rem;border-radius:99px;font-size:.72rem;font-weight:800;border:1px solid currentColor;margin-right:.4rem}
.me-act a{display:inline-block;margin:.15rem;padding:.4rem .8rem;border-radius:7px;border:1px solid rgba(0,168,120,.35);color:#c9e6da;text-decoration:none;font-size:.8rem;font-weight:700}
.me-empty{color:#8db8a8;padding:2rem;text-align:center;border:1px dashed rgba(0,168,120,.2);border-radius:12px}
@media(max-width:620px){.me-card{grid-template-columns:64px 1fr}.me-card img,.me-ph{width:64px;height:64px}.me-act{grid-column:1/-1}}
</style>
<div class="me-wrap">
  <div class="me-head">
    <div><h1><?= t('My events','Mes événements') ?></h1>
      <div class="me-org"><?= htmlspecialchars($org['organisation_name']) ?> · <?= htmlspecialchars(ucfirst($org['organiser_type'])) ?> · <a href="<?= SITE_URL ?>/event-organiser"><?= t('Edit profile','Modifier le profil') ?></a></div></div>
    <a class="me-btn" href="<?= SITE_URL ?>/event-edit">+ <?= t('New event','Nouvel événement') ?></a>
  </div>
  <?php if (!empty($flash)): $fl = is_array($flash) ? $flash : ['type'=>'success','msg'=>$flash]; ?><div style="background:rgba(74,222,128,.1);border:1px solid rgba(74,222,128,.25);color:#4ade80;border-radius:8px;padding:.6rem .9rem;margin-bottom:1rem;font-size:.85rem"><?= htmlspecialchars($fl['msg'] ?? $fl['message'] ?? '') ?></div><?php endif; ?>
  <div class="me-tabs">
    <?php foreach (['all'=>t('All','Tous'),'live'=>t('Live','En ligne'),'review'=>t('In review','En examen'),'draft'=>t('Drafts','Brouillons'),'past'=>t('Past & closed','Passés et clos')] as $k => $lbl): ?>
      <a class="me-tab <?= $filter===$k?'on':'' ?>" href="?s=<?= $k ?>"><?= $lbl ?> (<?= (int)$counts[$k] ?>)</a>
    <?php endforeach; ?>
  </div>
  <?php if (!$shown): ?><div class="me-empty"><?= t('No events here yet.','Aucun événement ici pour le moment.') ?></div><?php endif; ?>
  <?php foreach ($shown as $e): [$lb, $col] = $label[$e['status']] ?? [$e['status'], '#8db8a8']; ?>
  <div class="me-card">
    <?php if ($e['image']): ?><img src="<?= SITE_URL ?>/uploads/<?= htmlspecialchars($e['image']) ?>" alt=""><?php else: ?><div class="me-ph"></div><?php endif; ?>
    <div>
      <div class="me-t"><?= htmlspecialchars($e['title']) ?></div>
      <div class="me-m"><span class="me-pill" style="color:<?= $col ?>"><?= $lb ?></span><?= date('j M Y, H:i', strtotime($e['starts_at'])) ?><?= $e['cat_en'] ? ' · ' . htmlspecialchars(lang()==='fr' ? ($e['cat_fr'] ?: $e['cat_en']) : $e['cat_en']) : '' ?> · <?= (int)$e['reg_total'] ?> <?= t('registered','inscrits') ?></div>
      <?php if (in_array($e['status'], ['changes_requested','rejected'], true) && $e['rejection_note']): ?><div class="me-m" style="color:#fb923c"><?= htmlspecialchars($e['rejection_note']) ?></div><?php endif; ?>
    </div>
    <div class="me-act">
      <a href="<?= SITE_URL ?>/event-edit?id=<?= (int)$e['id'] ?>"><?= in_array($e['status'], ['cancelled','ended','expired'], true) ? t('View','Voir') : t('Edit','Modifier') ?></a>
      <?php if ($e['status'] === 'approved'): ?><a href="<?= SITE_URL ?>/event/<?= urlencode($e['slug']) ?>"><?= t('Public page','Page publique') ?></a><?php endif; ?>
    </div>
  </div>
  <?php endforeach; ?>
</div>
<?php require_once __DIR__ . '/includes/footer.php'; ?>
