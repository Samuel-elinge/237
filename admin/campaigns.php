<?php
/**
 * admin/campaigns.php — Marketing campaigns (Phase 2): list, filter, status control.
 */
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/ops-admin-helpers.php';
require_once __DIR__ . '/../includes/marketing-campaigns.php';
requireAnyAdmin();
$u = currentUser();
$ready = mcReady();

if ($ready && $_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $res = mcSetStatus((int)($_POST['id'] ?? 0), (string)($_POST['status'] ?? ''), $u);
    flash($res['ok'] ? 'success' : 'error', $res['ok'] ? 'Campaign status updated.' : $res['error']);
    redirect(SITE_URL . '/admin/campaigns.php' . (!empty($_GET['status']) ? '?status=' . urlencode($_GET['status']) : ''));
}
if ($ready) mcAutoStatus();

$f = ['status' => $_GET['status'] ?? '', 'q' => trim($_GET['q'] ?? '')];
$list = $ready ? mcList($u, $f) : [];
$counts = [];
if ($ready) foreach (db()->query("SELECT status, COUNT(*) n FROM marketing_campaigns GROUP BY status") as $r) $counts[$r['status']] = (int)$r['n'];

$pageTitle = 'Campaigns — Admin';
require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/includes/nav.php';
adminNav('campaigns'); adminNavAssets();
?>
<div class="page-header"><div class="container">
  <h1 style="font-family:'Fraunces',serif;font-weight:900;font-size:2rem;">📣 Marketing Campaigns</h1>
  <p style="color:var(--muted);font-size:.85rem;margin-top:.3rem;">Create campaigns for businesses, generate tracking links and QR codes, and measure what each one delivers.</p>
</div></div>
<section class="page-section"><div class="container">
<?php if (!$ready): ?>
  <div class="listing-widget" style="border-color:#f59e0b;"><h4>Migration needed</h4><p style="font-size:.88rem;">Run <code>migrations/019_marketing_campaigns.sql</code>, then reload.</p></div>
<?php else: ?>
<div style="display:flex;gap:.6rem;flex-wrap:wrap;align-items:center;margin-bottom:1rem;">
  <a class="btn btn-primary" href="<?= e(SITE_URL) ?>/admin/campaign-edit.php">+ New campaign</a>
  <form method="GET" style="display:flex;gap:.4rem;flex-wrap:wrap;align-items:center;margin-left:auto;">
    <input type="text" name="q" value="<?= e($f['q']) ?>" placeholder="Search name, code, business">
    <select name="status" onchange="this.form.submit()"><option value="">All statuses</option>
      <?php foreach (mcStatuses() as $k => $lbl): ?><option value="<?= e($k) ?>" <?= $f['status'] === $k ? 'selected' : '' ?>><?= e($lbl) ?> (<?= (int)($counts[$k] ?? 0) ?>)</option><?php endforeach; ?>
    </select>
    <button class="btn btn-outline btn-sm" type="submit">Filter</button>
  </form>
</div>
<div class="listing-widget"><div style="overflow-x:auto;"><table class="data-table"><thead><tr>
  <th>Campaign</th><th>Business</th><th>Type / channel</th><th>Dates</th><th>Budget / spend</th><th>Partner</th><th>Status</th><th></th></tr></thead><tbody>
<?php foreach ($list as $r): $next = mcTransitions()[$r['status']] ?? []; ?>
  <tr>
    <td><b><?= e($r['name']) ?></b><br><span style="font-size:.72rem;color:var(--muted);"><?= e($r['campaign_code']) ?></span></td>
    <td><?= e($r['business_name'] ?? ('#' . $r['business_id'])) ?></td>
    <td style="font-size:.8rem;"><?= e(mcTypes()[$r['campaign_type']] ?? $r['campaign_type']) ?><br><span style="color:var(--muted);"><?= e(mcChannels()[$r['channel']][0] ?? $r['channel']) ?></span></td>
    <td style="white-space:nowrap;font-size:.8rem;"><?= e($r['start_date'] ?: '—') ?><br>→ <?= e($r['end_date'] ?: '—') ?></td>
    <td style="font-size:.8rem;white-space:nowrap;"><?= $r['budget'] !== null ? number_format((float)$r['budget']) : '—' ?> / <?= $r['spend'] !== null ? number_format((float)$r['spend']) : '—' ?> <?= e($r['currency']) ?></td>
    <td style="font-size:.8rem;"><?= e($r['partner_name'] ?: '—') ?></td>
    <td>
      <form method="POST" style="display:flex;gap:.3rem;align-items:center;">
        <input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
        <b style="font-size:.8rem;"><?= e(mcStatuses()[$r['status']] ?? $r['status']) ?></b>
        <?php if ($next): ?><select name="status" style="font-size:.75rem;"><?php foreach ($next as $n): ?><option value="<?= e($n) ?>">→ <?= e(mcStatuses()[$n]) ?></option><?php endforeach; ?></select>
        <button class="btn btn-outline btn-sm" type="submit">Set</button><?php endif; ?>
      </form>
    </td>
    <td style="white-space:nowrap;"><a class="btn btn-outline btn-sm" href="<?= e(SITE_URL) ?>/campaign-performance.php?id=<?= (int)$r['id'] ?>">Results</a>
      <a class="btn btn-outline btn-sm" href="<?= e(SITE_URL) ?>/admin/campaign-edit.php?id=<?= (int)$r['id'] ?>">Edit</a></td>
  </tr>
<?php endforeach; ?>
<?php if (!$list): ?><tr><td colspan="8" style="color:var(--muted);">No campaigns yet — create the first one.</td></tr><?php endif; ?>
</tbody></table></div></div>
<?php endif; ?>
</div></section>
<?php require_once __DIR__ . '/../includes/footer.php'; ?>
