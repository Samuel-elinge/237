<?php
/**
 * admin/social-integrations.php — integration monitoring (Phase 4): configuration, account health, recent sync log, manual refresh.
 */
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/ops-admin-helpers.php';
require_once __DIR__ . '/../includes/social.php';
require_once __DIR__ . '/../includes/website-analytics.php';
requireAnyAdmin();
$u = currentUser();
$ready = socialReady();
$platforms = socialPlatforms();

if ($ready && $_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $id = (int)($_POST['account_id'] ?? 0);
    if (($_POST['action'] ?? '') === 'refresh' && $id) { $r = socialSyncAccount($id, 'manual', (int)$u['id']); flash(in_array($r['status'], ['success', 'partial'], true) ? 'success' : 'error', 'Refresh ' . $r['status'] . ': ' . $r['message']); }
    if (($_POST['action'] ?? '') === 'web_refresh' && $id && webReady()) { $r = webSyncAccount($id, 'manual', (int)$u['id']); flash(in_array($r['status'], ['success', 'partial'], true) ? 'success' : 'error', 'Website refresh ' . $r['status'] . ': ' . $r['message']); }
    redirect(SITE_URL . '/admin/social-integrations.php');
}

$rows = $ready ? db()->query("SELECT a.*, l.title AS biz FROM social_accounts a LEFT JOIN listings l ON l.id=a.business_id WHERE a.status<>'disconnected' ORDER BY (a.status<>'active') DESC, (a.sync_status IN ('failed','rate_limited')) DESC, a.platform, l.title LIMIT 500")->fetchAll(PDO::FETCH_ASSOC) : [];
$counts = ['total' => count($rows), 'attention' => 0];
foreach ($rows as $r) if (socialIsStale($r)) $counts['attention']++;
$log = $ready ? socialLogFor(null, 40) : [];

$pageTitle = 'Social Integrations — Admin';
require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/includes/nav.php';
adminNav('social-integrations'); adminNavAssets();
?>
<div class="page-header"><div class="container">
  <h1 style="font-family:'Fraunces',serif;font-weight:900;font-size:2rem;">🔗 Social Integrations</h1>
  <p style="color:var(--muted);font-size:.85rem;margin-top:.3rem;">Connected Facebook, Instagram and TikTok accounts, their sync health and recent activity.</p>
</div></div>
<section class="page-section"><div class="container">
<?php if (!$ready): ?>
  <div class="listing-widget" style="border-color:#f59e0b;"><h4>Migration needed</h4><p style="font-size:.88rem;">Run <code>migrations/020_social_integrations.sql</code>, then reload.</p></div>
<?php else: ?>
  <div class="listing-widget"><h4>Configuration</h4><div style="display:flex;gap:.6rem;flex-wrap:wrap;margin-top:.4rem;">
    <?php foreach ($platforms as $k => $p): $c = socialConfigured($k); ?>
      <span style="font-size:.82rem;padding:.3rem .7rem;border-radius:99px;border:1px solid var(--border);"><?= $p['icon'] ?> <?= e($p['label']) ?>: <b style="color:<?= $c ? '#047857' : '#b45309' ?>;"><?= $c ? 'App credentials set' : 'Not configured' ?></b></span>
    <?php endforeach; ?>
    <span style="font-size:.82rem;padding:.3rem .7rem;border-radius:99px;border:1px solid var(--border);">🔐 Token encryption: <b style="color:<?= defined('SOCIAL_TOKEN_KEY') && strlen((string)SOCIAL_TOKEN_KEY) >= 32 ? '#047857' : '#b91c1c' ?>;"><?= defined('SOCIAL_TOKEN_KEY') && strlen((string)SOCIAL_TOKEN_KEY) >= 32 ? 'Key set' : 'Key missing' ?></b></span>
  </div>
  <p style="font-size:.76rem;color:var(--muted);margin-top:.5rem;">OAuth redirect URI to register with Meta and TikTok: <code><?= e(socialRedirectUri()) ?></code></p></div>

  <div class="listing-widget"><h4>Connected accounts — <?= (int)$counts['total'] ?> total, <b style="color:<?= $counts['attention'] ? '#b45309' : '#047857' ?>;"><?= (int)$counts['attention'] ?> need attention</b></h4>
  <div style="overflow-x:auto;"><table class="data-table"><thead><tr><th>Business</th><th>Platform</th><th>Account</th><th>Status</th><th>Last success</th><th>Last attempt</th><th>Issue</th><th></th></tr></thead><tbody>
  <?php foreach ($rows as $a): [$lbl, $col] = socialStatusLabel($a); ?>
    <tr><td><?= e($a['biz'] ?: '#' . $a['business_id']) ?></td><td><?= e($platforms[$a['platform']]['label'] ?? $a['platform']) ?></td><td><?= e($a['display_name']) ?></td>
      <td><span style="color:<?= e($col) ?>;font-weight:700;font-size:.8rem;"><?= e($lbl) ?></span></td>
      <td style="white-space:nowrap;font-size:.8rem;"><?= $a['last_success_at'] ? e(date('j M, H:i', strtotime($a['last_success_at']))) : '—' ?></td>
      <td style="white-space:nowrap;font-size:.8rem;"><?= $a['last_sync_at'] ? e(date('j M, H:i', strtotime($a['last_sync_at']))) : '—' ?></td>
      <td style="font-size:.76rem;color:var(--muted);max-width:260px;"><?= e(($a['last_error_code'] ? $a['last_error_code'] . ': ' : '') . ($a['last_error'] ?? '')) ?></td>
      <td><?php if ($a['status'] === 'active'): ?><form method="POST"><input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="action" value="refresh"><input type="hidden" name="account_id" value="<?= (int)$a['id'] ?>"><button class="btn btn-outline btn-sm">Refresh</button></form><?php endif; ?></td></tr>
  <?php endforeach; if (!$rows): ?><tr><td colspan="8" style="color:var(--muted);">No accounts connected yet.</td></tr><?php endif; ?>
  </tbody></table></div></div>

  <div class="listing-widget"><h4>Recent synchronisation log</h4><div style="overflow-x:auto;"><table class="data-table"><thead><tr><th>When</th><th>Platform</th><th>Account</th><th>Trigger</th><th>Result</th><th>Rows</th><th>Message</th></tr></thead><tbody>
  <?php foreach ($log as $r): ?><tr><td style="white-space:nowrap;font-size:.8rem;"><?= e(date('j M, H:i', strtotime($r['started_at']))) ?></td><td><?= e($r['platform'] ?? '—') ?></td><td><?= e($r['display_name'] ?? '—') ?></td><td><?= e($r['trigger_type']) ?></td><td><?= e(str_replace('_', ' ', $r['status'])) ?></td><td><?= (int)$r['metrics_stored'] ?></td><td style="font-size:.76rem;color:var(--muted);"><?= e($r['message'] ?? '') ?></td></tr><?php endforeach; ?>
  </tbody></table></div></div>
<?php endif; ?>

  <?php $wready = webReady(); $wrows = $wready ? db()->query("SELECT a.*, l.title AS biz FROM web_accounts a LEFT JOIN listings l ON l.id=a.business_id WHERE a.status<>'disconnected' ORDER BY (a.status<>'active') DESC, l.title LIMIT 500")->fetchAll(PDO::FETCH_ASSOC) : []; $wlog = $wready ? webLogFor(null, 25) : []; ?>
  <h2 style="font-family:'Fraunces',serif;font-size:1.4rem;margin:2rem 0 .6rem;">🌐 Website analytics (Google Analytics 4 &amp; Search Console)</h2>
  <?php if (!$wready): ?><div class="listing-widget" style="border-color:#f59e0b;"><p style="font-size:.88rem;">Run <code>migrations/021_website_analytics.sql</code>, then reload.</p></div><?php else: ?>
  <div class="listing-widget"><h4>Configuration</h4><span style="font-size:.82rem;padding:.3rem .7rem;border-radius:99px;border:1px solid var(--border);display:inline-block;margin-top:.4rem;">Google OAuth client: <b style="color:<?= webConfigured() ? '#047857' : '#b45309' ?>;"><?= webConfigured() ? 'Credentials set' : 'Not configured' ?></b></span>
    <p style="font-size:.76rem;color:var(--muted);margin-top:.5rem;">OAuth redirect URI to register with Google Cloud: <code><?= e(webRedirectUri()) ?></code></p></div>
  <div class="listing-widget"><h4>Connected websites — <?= count($wrows) ?></h4><div style="overflow-x:auto;"><table class="data-table"><thead><tr><th>Business</th><th>Domain</th><th>GA4</th><th>Search Console</th><th>Status</th><th>Last success</th><th>Issue</th><th></th></tr></thead><tbody>
  <?php foreach ($wrows as $a): [$lbl, $col] = webStatusLabel($a); ?>
    <tr><td><?= e($a['biz'] ?: '#' . $a['business_id']) ?></td><td><?= e($a['domain']) ?></td><td style="font-size:.78rem;"><?= e($a['ga4_property_id'] ?: '—') ?></td><td style="font-size:.78rem;word-break:break-all;"><?= e($a['gsc_site_url'] ?: '—') ?></td>
      <td><span style="color:<?= e($col) ?>;font-weight:700;font-size:.8rem;"><?= e($lbl) ?></span></td><td style="white-space:nowrap;font-size:.8rem;"><?= $a['last_success_at'] ? e(date('j M, H:i', strtotime($a['last_success_at']))) : '—' ?></td>
      <td style="font-size:.76rem;color:var(--muted);max-width:240px;"><?= e(($a['last_error_code'] ? $a['last_error_code'] . ': ' : '') . ($a['last_error'] ?? '')) ?></td>
      <td><?php if ($a['status'] === 'active'): ?><form method="POST"><input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="action" value="web_refresh"><input type="hidden" name="account_id" value="<?= (int)$a['id'] ?>"><button class="btn btn-outline btn-sm">Refresh</button></form><?php endif; ?></td></tr>
  <?php endforeach; if (!$wrows): ?><tr><td colspan="8" style="color:var(--muted);">No websites connected yet.</td></tr><?php endif; ?>
  </tbody></table></div></div>
  <div class="listing-widget"><h4>Recent website sync log</h4><div style="overflow-x:auto;"><table class="data-table"><thead><tr><th>When</th><th>Domain</th><th>Trigger</th><th>Result</th><th>Rows</th><th>Message</th></tr></thead><tbody>
  <?php foreach ($wlog as $r): ?><tr><td style="white-space:nowrap;font-size:.8rem;"><?= e(date('j M, H:i', strtotime($r['started_at']))) ?></td><td><?= e($r['domain'] ?? '—') ?></td><td><?= e($r['trigger_type']) ?></td><td><?= e(str_replace('_', ' ', $r['status'])) ?></td><td><?= (int)($r['rows_stored'] ?? 0) ?></td><td style="font-size:.76rem;color:var(--muted);"><?= e($r['message'] ?? '') ?></td></tr><?php endforeach; ?>
  </tbody></table></div></div>
  <?php endif; ?>
</div></section>
<?php require_once __DIR__ . '/../includes/footer.php';
