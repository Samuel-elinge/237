<?php
/**
 * campaign-performance.php — Marketing campaign performance (read-only).
 * Who may open what: admins → every campaign; assigned growth partners → their campaigns;
 * business owners → their own business's non-draft campaigns. Everyone else gets a 404-style refusal.
 * URL: /campaign-performance.php  or  /campaign-performance.php?id=N
 */
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/marketing-campaigns.php';
require_once __DIR__ . '/includes/campaign-dashboard-view.php';
requireLogin();
$u = currentUser();

$ready = mcReady();
$id = (int)($_GET['id'] ?? 0);
$c = null; $stats = null;
$from = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['from'] ?? '') ? $_GET['from'] : null;
$to   = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['to'] ?? '') ? $_GET['to'] : null;

if ($ready && $id) {
    $c = mcGet($id);
    if (!$c || !mcCanView($c, $u)) {            // same response whether it does not exist or is not yours
        http_response_code(404);
        $pageTitle = 'Campaign not found — 237Biz';
        require_once __DIR__ . '/includes/header.php';
        echo '<section class="page-section"><div class="container"><div class="listing-widget"><h4>Campaign not found</h4><p>This campaign does not exist or you do not have access to it.</p><a class="btn btn-outline btn-sm" href="' . e(SITE_URL) . '/campaign-performance.php">Your campaigns</a></div></div></section>';
        require_once __DIR__ . '/includes/footer.php';
        exit;
    }
    $stats = mcStats($c, $from, $to);
}
$list = ($ready && !$id) ? mcList($u) : [];

$pageTitle = ($c ? $c['name'] . ' — ' : '') . 'Campaign performance — 237Biz';
require_once __DIR__ . '/includes/header.php';
?>
<div class="page-header"><div class="container">
  <h1 style="font-family:'Fraunces',serif;font-weight:900;font-size:2rem;">📣 <?= $c ? e($c['name']) : 'Campaign performance' ?></h1>
  <?php if ($c): ?><p style="color:var(--muted);font-size:.85rem;margin-top:.3rem;"><a href="<?= e(SITE_URL) ?>/campaign-performance.php">← All campaigns</a><?php if ($c['objective']): ?> · Objective: <?= e($c['objective']) ?><?php endif; ?></p><?php endif; ?>
</div></div>
<section class="page-section"><div class="container">
<?php if (!$ready): ?>
  <div class="listing-widget"><p>Campaign tracking is not set up yet.</p></div>
<?php elseif ($c): mcRenderDashboard($c, $stats, ['from' => $from, 'to' => $to, 'manage' => mcCanManage($u)]); ?>
<?php else: ?>
  <?php if (!$list): ?>
    <div class="listing-widget"><h4>No campaigns yet</h4><p style="font-size:.9rem;">Campaigns run for your business by 237Biz or your marketing partner will appear here with their results.</p></div>
  <?php else: ?>
    <div class="listing-widget"><div style="overflow-x:auto;"><table class="data-table"><thead><tr><th>Campaign</th><th>Business</th><th>Channel</th><th>Dates</th><th>Status</th><th></th></tr></thead><tbody>
    <?php foreach ($list as $r): ?>
      <tr><td><b><?= e($r['name']) ?></b><br><span style="font-size:.72rem;color:var(--muted);"><?= e($r['campaign_code']) ?></span></td>
          <td><?= e($r['business_name']) ?></td><td><?= e(mcChannels()[$r['channel']][0] ?? $r['channel']) ?></td>
          <td style="white-space:nowrap;font-size:.8rem;"><?= e($r['start_date'] ?: '—') ?> → <?= e($r['end_date'] ?: '—') ?></td>
          <td><?= e(mcStatuses()[$r['status']] ?? $r['status']) ?></td>
          <td><a class="btn btn-outline btn-sm" href="?id=<?= (int)$r['id'] ?>">View results</a></td></tr>
    <?php endforeach; ?>
    </tbody></table></div></div>
  <?php endif; ?>
<?php endif; ?>
</div></section>
<?php require_once __DIR__ . '/includes/footer.php'; ?>
