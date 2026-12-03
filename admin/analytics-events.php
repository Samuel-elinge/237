<?php
/**
 * admin/analytics-events.php — Marketing Performance: event monitor (Phase 1)
 * Inspect tracked events, failures and sync/aggregation status; run sync on demand.
 */
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/ops-admin-helpers.php';
require_once __DIR__ . '/../includes/analytics.php';
requireAnyAdmin();

$notice = ''; $tablesOk = analyticsTableExists('analytics_events');

if ($tablesOk && $_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    if (($_POST['action'] ?? '') === 'sync') {
        try {
            $sync = analyticsSyncLegacy(20000);
            $agg  = analyticsAggregate(((int)($_POST['rebuild_all'] ?? 0)) ? 3650 : 3);
            $notice = sprintf('Synced %d impressions/clicks, %d page views, %d enquiries, %d bookings. Summaries rebuilt from %s (%d rows). Remaining backlog: %d.',
                $sync['impressions'], $sync['page_views'], $sync['enquiries'], $sync['bookings'], $agg['from'], $agg['summary_rows'], $sync['remaining']);
        } catch (Throwable $e) { $notice = 'Sync failed: ' . $e->getMessage(); }
    }
}

$k = ['h24' => 0, 'd7' => 0, 'failed24' => 0, 'total' => 0, 'last' => null, 'backlog' => 0, 'summaries' => 0];
$byType = []; $topBiz = []; $recent = []; $failures = []; $bySource = [];
if ($tablesOk) {
    $pdo = db();
    $k['h24']      = (int)$pdo->query("SELECT COUNT(*) FROM analytics_events WHERE created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)")->fetchColumn();
    $k['d7']       = (int)$pdo->query("SELECT COUNT(*) FROM analytics_events WHERE created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)")->fetchColumn();
    $k['total']    = (int)$pdo->query("SELECT COUNT(*) FROM analytics_events")->fetchColumn();
    $k['failed24'] = (int)$pdo->query("SELECT COUNT(*) FROM analytics_failed_events WHERE created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)")->fetchColumn();
    $k['last']     = $pdo->query("SELECT MAX(created_at) FROM analytics_events")->fetchColumn();
    $k['summaries']= (int)$pdo->query("SELECT COUNT(*) FROM analytics_daily_summaries")->fetchColumn();
    foreach (['marketplace_impressions','listing_views','listing_enquiries','listing_bookings'] as $t) {
        if (analyticsTableExists($t) && analyticsColumnExists($t, 'id')) {
            $s = $pdo->prepare("SELECT COUNT(*) FROM `{$t}` WHERE id > ?"); $s->execute([analyticsGetWatermark($t)]);
            $k['backlog'] += (int)$s->fetchColumn();
        }
    }
    $byType = $pdo->query("SELECT event_type,
                SUM(created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)) AS h24,
                SUM(created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)) AS d7,
                COUNT(*) AS total
            FROM analytics_events WHERE created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)
            GROUP BY event_type ORDER BY d7 DESC")->fetchAll();
    $topBiz = $pdo->query("SELECT e.business_id, l.title, COUNT(*) AS c
            FROM analytics_events e LEFT JOIN listings l ON l.id = e.business_id
            WHERE e.created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY) GROUP BY e.business_id, l.title ORDER BY c DESC LIMIT 10")->fetchAll();
    $bySource = $pdo->query("SELECT COALESCE(NULLIF(source,''),'direct') AS s, COALESCE(NULLIF(medium,''),'-') AS m, COUNT(*) AS c
            FROM analytics_events WHERE created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY) GROUP BY s, m ORDER BY c DESC LIMIT 10")->fetchAll();
    $recent = $pdo->query("SELECT e.id, e.created_at, e.event_type, e.business_id, l.title, e.source, e.medium, e.campaign, e.device, e.landing_page, e.legacy_ref
            FROM analytics_events e LEFT JOIN listings l ON l.id = e.business_id ORDER BY e.id DESC LIMIT 40")->fetchAll();
    $failures = $pdo->query("SELECT created_at, reason, payload FROM analytics_failed_events ORDER BY id DESC LIMIT 15")->fetchAll();
}

$pageTitle = 'Event Tracking — Admin';
require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/includes/nav.php';
adminNav('analytics-events'); adminNavAssets();
$box = 'background:var(--card);border:1px solid var(--border);border-radius:10px;padding:.7rem 1.1rem;min-width:120px;';
?>
<div class="page-header"><div class="container">
  <h1 style="font-family:'Fraunces',serif;font-weight:900;font-size:2rem;">📈 Event Tracking</h1>
  <p style="color:var(--muted);font-size:.85rem;margin-top:.3rem;">Marketing Performance — Phase 1. Existing listing analytics keep working; their history is synced into the new event store.</p>
</div></div>
<section class="page-section"><div class="container">

<?php if (!$tablesOk): ?>
  <div class="listing-widget" style="border-color:#f59e0b;">
    <h4>Migration needed</h4>
    <p style="font-size:.88rem;">Run <code>migrations/018_analytics_foundation.sql</code> on the database (phpMyAdmin → Import / SQL), then reload this page.</p>
  </div>
<?php else: ?>

<?php if ($notice): ?><div class="flash flash-success" style="margin-bottom:1rem;"><?= e($notice) ?></div><?php endif; ?>

<div style="display:flex;gap:.75rem;flex-wrap:wrap;margin-bottom:1.25rem;">
  <?php foreach ([['Events (24h)', $k['h24']], ['Events (7d)', $k['d7']], ['Events stored', $k['total']], ['Failed / rejected (24h)', $k['failed24']], ['Legacy rows awaiting sync', $k['backlog']], ['Daily summary rows', $k['summaries']]] as [$lbl, $val]): ?>
    <div style="<?= $box ?>"><div style="font-size:1.4rem;font-weight:700;"><?= number_format((int)$val) ?></div><div style="font-size:.7rem;color:var(--muted);"><?= e($lbl) ?></div></div>
  <?php endforeach; ?>
  <div style="<?= $box ?>"><div style="font-size:.9rem;font-weight:600;"><?= $k['last'] ? e($k['last']) : '—' ?></div><div style="font-size:.7rem;color:var(--muted);">Last event</div></div>
</div>

<form method="POST" style="display:flex;gap:.6rem;align-items:center;flex-wrap:wrap;margin-bottom:1.5rem;">
  <input type="hidden" name="csrf" value="<?= csrf() ?>">
  <input type="hidden" name="action" value="sync">
  <button class="btn btn-primary" type="submit">Sync existing analytics &amp; rebuild summaries</button>
  <label style="font-size:.78rem;color:var(--muted);"><input type="checkbox" name="rebuild_all" value="1"> rebuild all history (slower)</label>
  <span style="font-size:.74rem;color:var(--muted-2);">Each click imports up to 20,000 old rows; repeat while the backlog is above 0. A cron job (<code>cron/analytics-aggregate.php</code>) does this automatically.</span>
</form>

<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(320px,1fr));gap:1rem;margin-bottom:1rem;">
  <div class="listing-widget" style="margin:0;"><h4>By event type (30 days)</h4>
    <div style="overflow-x:auto;"><table class="data-table"><thead><tr><th>Event</th><th>24h</th><th>7d</th><th>30d</th></tr></thead><tbody>
    <?php foreach ($byType as $r): ?><tr><td><code><?= e($r['event_type']) ?></code></td><td><?= (int)$r['h24'] ?></td><td><?= (int)$r['d7'] ?></td><td><?= (int)$r['total'] ?></td></tr><?php endforeach; ?>
    <?php if (!$byType): ?><tr><td colspan="4" style="color:var(--muted);">No events yet — run the sync above.</td></tr><?php endif; ?>
    </tbody></table></div></div>
  <div class="listing-widget" style="margin:0;"><h4>Top businesses (7 days)</h4>
    <div style="overflow-x:auto;"><table class="data-table"><thead><tr><th>Business</th><th>Events</th></tr></thead><tbody>
    <?php foreach ($topBiz as $r): ?><tr><td><?= e($r['title'] ?? ('#' . $r['business_id'])) ?></td><td><?= (int)$r['c'] ?></td></tr><?php endforeach; ?>
    </tbody></table></div>
    <h4 style="margin-top:1.1rem;">Traffic sources (7 days)</h4>
    <div style="overflow-x:auto;"><table class="data-table"><thead><tr><th>Source</th><th>Medium</th><th>Events</th></tr></thead><tbody>
    <?php foreach ($bySource as $r): ?><tr><td><?= e($r['s']) ?></td><td><?= e($r['m']) ?></td><td><?= (int)$r['c'] ?></td></tr><?php endforeach; ?>
    </tbody></table></div></div>
</div>

<div class="listing-widget"><h4>Latest 40 events</h4>
  <div style="overflow-x:auto;"><table class="data-table"><thead><tr><th>Time</th><th>Event</th><th>Business</th><th>Source / medium</th><th>Campaign</th><th>Device</th><th>Page</th><th>Origin</th></tr></thead><tbody>
  <?php foreach ($recent as $r): ?>
    <tr style="font-size:.78rem;"><td style="white-space:nowrap;"><?= e($r['created_at']) ?></td><td><code><?= e($r['event_type']) ?></code></td>
      <td><?= e($r['title'] ?? ('#' . $r['business_id'])) ?></td><td><?= e(trim(($r['source'] ?? '') . ' / ' . ($r['medium'] ?? ''), ' /')) ?></td>
      <td><?= e($r['campaign'] ?? '') ?></td><td><?= e($r['device'] ?? '') ?></td><td><?= e($r['landing_page'] ?? '') ?></td>
      <td><?= $r['legacy_ref'] ? 'synced' : 'live' ?></td></tr>
  <?php endforeach; ?>
  </tbody></table></div></div>

<div class="listing-widget"><h4>Recent rejected / failed submissions</h4>
  <div style="overflow-x:auto;"><table class="data-table"><thead><tr><th>Time</th><th>Reason</th><th>Payload (sanitised)</th></tr></thead><tbody>
  <?php foreach ($failures as $r): ?><tr style="font-size:.78rem;"><td style="white-space:nowrap;"><?= e($r['created_at']) ?></td><td><?= e($r['reason']) ?></td><td><code><?= e($r['payload'] ?? '') ?></code></td></tr><?php endforeach; ?>
  <?php if (!$failures): ?><tr><td colspan="3" style="color:var(--muted);">None.</td></tr><?php endif; ?>
  </tbody></table></div></div>

<?php endif; ?>
</div></section>
<?php require_once __DIR__ . '/../includes/footer.php'; ?>
