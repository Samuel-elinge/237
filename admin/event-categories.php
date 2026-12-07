<?php
/**
 * admin/event-categories.php — manage event categories
 * URL: /admin/event-categories
 */
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/flash-any.php';
require_once __DIR__ . '/../includes/ops-admin-helpers.php';
require_once __DIR__ . '/../includes/events-helpers.php';
requireAnyAdmin();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    requirePermission('event.manage');
    $a  = $_POST['action'] ?? '';
    $id = (int)($_POST['id'] ?? 0);
    $en = trim($_POST['name_en'] ?? ''); $fr = trim($_POST['name_fr'] ?? '') ?: $en;
    $so = (int)($_POST['sort_order'] ?? 0);
    try {
        if ($a === 'add' && $en !== '') {
            $slug = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($en)), '-') ?: 'category';
            $n = 0; $base = $slug;
            while (db()->query("SELECT 1 FROM event_categories WHERE slug=" . db()->quote($slug))->fetchColumn()) { $slug = $base . '-' . (++$n); }
            db()->prepare("INSERT INTO event_categories (slug,name_en,name_fr,sort_order,is_active) VALUES (?,?,?,?,1)")->execute([$slug, $en, $fr, $so]);
            opsAuditLog('event_category.add', 'event_category', (int)db()->lastInsertId(), $en);
            flash('success', t('Category added.', 'Catégorie ajoutée.'));
        } elseif ($a === 'save' && $id && $en !== '') {
            db()->prepare("UPDATE event_categories SET name_en=?, name_fr=?, sort_order=? WHERE id=?")->execute([$en, $fr, $so, $id]);
            opsAuditLog('event_category.update', 'event_category', $id, $en);
            flash('success', t('Category saved.', 'Catégorie enregistrée.'));
        } elseif ($a === 'toggle' && $id) {
            db()->prepare("UPDATE event_categories SET is_active = 1 - is_active WHERE id=?")->execute([$id]);
            opsAuditLog('event_category.toggle', 'event_category', $id);
            flash('success', t('Category updated.', 'Catégorie mise à jour.'));
        }
    } catch (Throwable $e) { flash('error', t('Could not save the category.', 'Impossible d\'enregistrer la catégorie.')); }
    redirect(SITE_URL . '/admin/event-categories');
}

$cats = evCategories(false);
$counts = [];
try { foreach (db()->query("SELECT category_id, COUNT(*) c FROM events WHERE category_id IS NOT NULL GROUP BY category_id") as $r) $counts[(int)$r['category_id']] = (int)$r['c']; } catch (Throwable $e) {}
$flash = flashAny();
$pageTitle = t('Event categories', 'Catégories d\'événements') . ' — Admin';
require_once __DIR__ . '/../includes/header.php';
?>
<style>
.ec-wrap{max-width:860px;margin:0 auto;padding:1.5rem 1rem 3rem}
.ec-wrap h1{font-family:'Fraunces',serif;font-weight:900;color:#f0faf5;font-size:1.6rem;margin:0 0 1rem}
.ec-row{display:grid;grid-template-columns:1fr 1fr 70px auto;gap:.5rem;align-items:center;background:rgba(255,255,255,.03);border:1px solid rgba(0,168,120,.12);border-radius:10px;padding:.6rem;margin-bottom:.5rem}
.ec-row input{background:#0c1f17;color:#e8f5ee;border:1px solid rgba(0,168,120,.25);border-radius:7px;padding:.45rem;width:100%;font:inherit}
.ec-row.off{opacity:.55}
.ec-btn{background:#00a878;color:#fff;border:0;border-radius:7px;padding:.45rem .8rem;font-weight:700;cursor:pointer}
.ec-btn.alt{background:rgba(255,255,255,.08);color:#c9e6da}
.ec-meta{color:#8db8a8;font-size:.78rem;margin:.1rem 0 .6rem}
@media(max-width:640px){.ec-row{grid-template-columns:1fr 1fr}}
select option,select optgroup{background:#0c1f17;color:#e8f5ee}
</style>
<div class="ec-wrap">
  <p class="ec-meta"><a href="<?= SITE_URL ?>/admin/events" style="color:#00a878">← <?= t('Events moderation','Modération des événements') ?></a></p>
  <h1><?= t('Event categories','Catégories d\'événements') ?></h1>
  <?php if (!empty($flash)): ?><div style="background:rgba(74,222,128,.1);border:1px solid rgba(74,222,128,.25);color:#4ade80;border-radius:8px;padding:.6rem .9rem;margin-bottom:1rem;font-size:.85rem"><?= htmlspecialchars($flash['msg'] ?? '') ?></div><?php endif; ?>

  <form method="POST" class="ec-row">
    <?= csrf() ?><input type="hidden" name="action" value="add">
    <input name="name_en" placeholder="English name" required maxlength="120">
    <input name="name_fr" placeholder="Nom français" maxlength="120">
    <input name="sort_order" type="number" value="<?= count($cats) + 1 ?>" title="Order">
    <button class="ec-btn"><?= t('Add','Ajouter') ?></button>
  </form>
  <p class="ec-meta"><?= t('Deactivated categories are hidden from new events and filters; existing events keep them.','Les catégories désactivées sont masquées pour les nouveaux événements et les filtres ; les événements existants les conservent.') ?></p>

  <?php foreach ($cats as $c): ?>
    <div class="ec-row <?= $c['is_active'] ? '' : 'off' ?>">
      <form method="POST" style="display:contents">
        <?= csrf() ?><input type="hidden" name="action" value="save"><input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
        <input name="name_en" value="<?= htmlspecialchars($c['name_en'], ENT_QUOTES, 'UTF-8') ?>" required maxlength="120">
        <input name="name_fr" value="<?= htmlspecialchars($c['name_fr'], ENT_QUOTES, 'UTF-8') ?>" maxlength="120">
        <input name="sort_order" type="number" value="<?= (int)$c['sort_order'] ?>">
        <span><button class="ec-btn"><?= t('Save','Enregistrer') ?></button></span>
      </form>
      <form method="POST" style="grid-column:1/-1;display:flex;gap:.6rem;align-items:center">
        <?= csrf() ?><input type="hidden" name="action" value="toggle"><input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
        <button class="ec-btn alt"><?= $c['is_active'] ? t('Deactivate','Désactiver') : t('Activate','Activer') ?></button>
        <span class="ec-meta" style="margin:0"><?= (int)($counts[(int)$c['id']] ?? 0) ?> <?= t('events','événements') ?></span>
      </form>
    </div>
  <?php endforeach; ?>
</div>
<?php require_once __DIR__ . '/../includes/footer.php'; ?>
