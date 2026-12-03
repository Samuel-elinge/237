<?php
/**
 * includes/campaign-dashboard-view.php — renders one campaign's performance dashboard (content only).
 * Caller has already checked mcCanView(). Usage: mcRenderDashboard($campaign, $stats, ['from'=>..,'to'=>..,'base'=>'/campaign-performance.php','manage'=>bool]);
 */
function mcRenderDashboard(array $c, array $s, array $o = []): void {
    $v = $s['visits']; $h = $s['headline']; $r = $s['rates']; $k = $s['cost']; $a = $s['attribution'];
    $cur = $k['currency'] ?: 'XAF';
    $fmt = fn($n) => $n === null ? '—' : number_format((float)$n, ((float)$n == floor((float)$n)) ? 0 : 2);
    $pct = fn($n) => $n === null ? '—' : number_format((float)$n, 1) . '%';
    $money = fn($n) => $n === null ? '—' : number_format((float)$n, 2) . ' ' . $cur;
    $trackUrl = mcTrackingUrl($c, false); $qrUrl = mcTrackingUrl($c, true);
    $labels = [
        'whatsapp_click' => 'WhatsApp clicks', 'website_click' => 'Website clicks', 'phone_click' => 'Phone clicks', 'email_click' => 'Email clicks',
        'directions_click' => 'Directions clicks', 'booking_click' => 'Booking button clicks', 'offer_click' => 'Offer clicks',
        'enquiry_submit' => 'Enquiries', 'booking_request' => 'Booking requests',
    ];
    $statusColour = ['draft' => '#6b7280', 'scheduled' => '#2563eb', 'active' => '#059669', 'paused' => '#d97706', 'completed' => '#7c3aed', 'cancelled' => '#dc2626'][$c['status']] ?? '#6b7280';
    $maxDay = 1; foreach ($s['series'] as $d) $maxDay = max($maxDay, array_sum($d));
    ?>
<style>
.mcd-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:.7rem;margin-bottom:1.1rem}
.mcd-card{background:var(--card);border:1px solid var(--border);border-radius:10px;padding:.75rem 1rem}
.mcd-card b{display:block;font-size:1.45rem;line-height:1.2}.mcd-card span{font-size:.72rem;color:var(--muted)}
.mcd-two{display:grid;grid-template-columns:repeat(auto-fit,minmax(300px,1fr));gap:1rem;margin-bottom:1rem}
.mcd-url{display:flex;gap:.5rem;align-items:stretch;margin:.35rem 0 .9rem}
.mcd-url input{flex:1;min-width:0;font-size:.78rem;padding:.5rem .6rem;border:1px solid var(--border);border-radius:8px;background:var(--bg);color:var(--text)}
.mcd-bars{display:flex;align-items:flex-end;gap:3px;height:90px;overflow-x:auto;padding-bottom:2px}
.mcd-bar{flex:0 0 14px;background:var(--green,#08472F);border-radius:3px 3px 0 0;min-height:2px}
.mcd-bar.qr{background:#d97706}
.mcd-pill{display:inline-block;font-size:.72rem;font-weight:700;color:#fff;border-radius:99px;padding:.15rem .6rem}
</style>

<div style="display:flex;gap:.6rem;align-items:center;flex-wrap:wrap;margin-bottom:.9rem;">
  <span class="mcd-pill" style="background:<?= $statusColour ?>"><?= e(mcStatuses()[$c['status']] ?? $c['status']) ?></span>
  <span style="font-size:.82rem;color:var(--muted);"><?= e($c['business_name'] ?? '') ?> · <?= e(mcTypes()[$c['campaign_type']] ?? $c['campaign_type']) ?> · <?= e(mcChannels()[$c['channel']][0] ?? $c['channel']) ?></span>
  <span style="font-size:.78rem;color:var(--muted-2);">ID <code><?= e($c['campaign_code']) ?></code></span>
  <?php if (!empty($o['manage'])): ?><a class="btn btn-outline btn-sm" href="<?= e(SITE_URL) ?>/admin/campaign-edit.php?id=<?= (int)$c['id'] ?>">Edit campaign</a><?php endif; ?>
</div>

<form method="GET" style="display:flex;gap:.5rem;align-items:center;flex-wrap:wrap;margin-bottom:1rem;font-size:.8rem;">
  <input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
  <label>From <input type="date" name="from" value="<?= e($o['from'] ?? '') ?>"></label>
  <label>To <input type="date" name="to" value="<?= e($o['to'] ?? '') ?>"></label>
  <button class="btn btn-outline btn-sm" type="submit">Apply</button>
  <?php if (!empty($o['from']) || !empty($o['to'])): ?><a href="?id=<?= (int)$c['id'] ?>" style="font-size:.78rem;">Clear</a><?php endif; ?>
  <a href="<?= e(SITE_URL) ?>/api/campaigns/report?id=<?= (int)$c['id'] ?>" style="margin-left:auto;font-size:.78rem;">JSON report ↗</a>
</form>

<div class="mcd-grid">
  <div class="mcd-card"><b><?= $fmt($v['total']) ?></b><span>Total visits</span></div>
  <div class="mcd-card"><b><?= $fmt($v['unique_visitors']) ?></b><span>Unique visitors</span></div>
  <div class="mcd-card"><b><?= $fmt($v['listing_views']) ?></b><span>Listing views</span></div>
  <div class="mcd-card"><b><?= $fmt($h['total_clicks']) ?></b><span>Contact / booking clicks</span></div>
  <div class="mcd-card"><b><?= $pct($r['click_through_rate_pct']) ?></b><span>Click-through rate</span></div>
  <div class="mcd-card"><b><?= $fmt($h['whatsapp_clicks']) ?></b><span>WhatsApp clicks</span></div>
  <div class="mcd-card"><b><?= $fmt($h['website_clicks']) ?></b><span>Website clicks</span></div>
  <div class="mcd-card"><b><?= $fmt($h['enquiries']) ?></b><span>Enquiries</span></div>
  <div class="mcd-card"><b><?= $fmt($h['booking_requests']) ?></b><span>Booking requests</span></div>
  <div class="mcd-card"><b><?= $pct($r['enquiry_rate_pct']) ?></b><span>Enquiry rate (visitors)</span></div>
  <div class="mcd-card"><b><?= $pct($r['booking_rate_pct']) ?></b><span>Booking rate (visitors)</span></div>
  <div class="mcd-card"><b><?= $fmt($v['qr_scans']) ?></b><span>QR scans</span></div>
</div>

<div class="mcd-two">
  <div class="listing-widget" style="margin:0;"><h4>Tracking links</h4>
    <div style="font-size:.76rem;color:var(--muted);">Campaign link</div>
    <div class="mcd-url"><input type="text" readonly value="<?= e($trackUrl) ?>" id="mcd-link" onclick="this.select()"><button class="btn btn-outline btn-sm" type="button" onclick="mcdCopy('mcd-link',this)">Copy</button></div>
    <div style="font-size:.76rem;color:var(--muted);">QR code link (scans are counted separately)</div>
    <div class="mcd-url"><input type="text" readonly value="<?= e($qrUrl) ?>" id="mcd-qrlink" onclick="this.select()"><button class="btn btn-outline btn-sm" type="button" onclick="mcdCopy('mcd-qrlink',this)">Copy</button></div>
    <div style="display:flex;gap:1rem;align-items:center;flex-wrap:wrap;">
      <img src="<?= e(mcQrImageUrl($qrUrl, 180)) ?>" alt="QR code for <?= e($c['name']) ?>" width="150" height="150" style="border:1px solid var(--border);border-radius:8px;background:#fff;">
      <div style="font-size:.78rem;color:var(--muted);">
        <a href="<?= e(mcQrImageUrl($qrUrl, 800)) ?>" target="_blank" rel="noopener">Open large QR (800×800) ↗</a><br>
        Right-click or long-press to save it for print.
      </div>
    </div>
  </div>

  <div class="listing-widget" style="margin:0;"><h4>Spend &amp; cost</h4>
    <table class="data-table"><tbody>
      <tr><td>Budget</td><td><?= $money($k['budget']) ?></td></tr>
      <tr><td>Expenditure to date</td><td><?= $money($k['spend']) ?><?= $k['budget_used_pct'] !== null ? ' <span style="color:var(--muted);font-size:.75rem;">(' . $pct($k['budget_used_pct']) . ' of budget)</span>' : '' ?></td></tr>
      <tr><td>Cost per visitor</td><td><?= $money($k['cost_per_visit']) ?></td></tr>
      <tr><td>Cost per click</td><td><?= $money($k['cost_per_click']) ?></td></tr>
      <tr><td>Cost per enquiry</td><td><?= $money($k['cost_per_enquiry']) ?></td></tr>
      <tr><td>Cost per booking request</td><td><?= $money($k['cost_per_booking']) ?></td></tr>
    </tbody></table>
    <p style="font-size:.72rem;color:var(--muted);margin-top:.5rem;">Costs appear only once expenditure has been recorded and there is something to divide by.</p>
  </div>
</div>

<div class="listing-widget"><h4>Attribution of actions</h4>
  <div style="overflow-x:auto;"><table class="data-table"><thead><tr><th>Action</th><th title="Most recent campaign touch before the action">Last touch</th><th title="Earliest campaign touch before the action">First touch</th><th title="This campaign touched the visitor earlier, but another campaign was the last touch">Assisted</th></tr></thead><tbody>
  <?php foreach ($labels as $type => $label): ?>
    <tr><td><?= e($label) ?></td><td><b><?= (int)$a[$type]['last'] ?></b></td><td><?= (int)$a[$type]['first'] ?></td><td><?= (int)$a[$type]['assisted'] ?></td></tr>
  <?php endforeach; ?>
  <tr><td>Offer redemptions <span style="color:var(--muted);font-size:.72rem;">(business-wide during campaign dates, not session-linked)</span></td>
      <td colspan="3"><?= $s['offer_redemptions_in_window'] === null ? '—' : (int)$s['offer_redemptions_in_window'] ?></td></tr>
  </tbody></table></div>
  <p style="font-size:.72rem;color:var(--muted);margin-top:.5rem;"><?= e(implode(' ', $s['notes'])) ?></p>
</div>

<div class="mcd-two">
  <div class="listing-widget" style="margin:0;"><h4>Visits per day</h4>
    <?php if ($s['series']): ?>
      <div class="mcd-bars">
      <?php foreach ($s['series'] as $day => $row): $link = $row['campaign_visit'] ?? 0; $qr = $row['qr_scan'] ?? 0; ?>
        <div title="<?= e($day) ?>: <?= $link ?> link visits, <?= $qr ?> QR scans" style="display:flex;flex-direction:column;justify-content:flex-end;height:100%;flex:0 0 14px;">
          <div class="mcd-bar qr" style="height:<?= round($qr / $maxDay * 80) ?>px"></div>
          <div class="mcd-bar" style="height:<?= round($link / $maxDay * 80) ?>px"></div>
        </div>
      <?php endforeach; ?>
      </div>
      <div style="font-size:.72rem;color:var(--muted);margin-top:.4rem;">Green: link visits · Orange: QR scans · <?= e(array_key_first($s['series'])) ?> → <?= e(array_key_last($s['series'])) ?></div>
    <?php else: ?><p style="color:var(--muted);font-size:.85rem;">No visits recorded yet. Share the campaign link or QR code to start.</p><?php endif; ?>
  </div>
  <div class="listing-widget" style="margin:0;"><h4>Devices &amp; referrers</h4>
    <table class="data-table"><tbody>
      <?php foreach ($s['devices'] as $d => $n): ?><tr><td>Device: <?= e($d) ?></td><td><?= (int)$n ?></td></tr><?php endforeach; ?>
      <?php foreach ($s['referrers'] as $d => $n): ?><tr><td>From: <?= e($d) ?></td><td><?= (int)$n ?></td></tr><?php endforeach; ?>
      <?php if (!$s['devices'] && !$s['referrers']): ?><tr><td style="color:var(--muted);">Nothing yet.</td></tr><?php endif; ?>
    </tbody></table>
    <p style="font-size:.72rem;color:var(--muted);margin-top:.5rem;">QR scans: <?= (int)$v['qr_scans'] ?> (<?= (int)$v['qr_unique_visitors'] ?> unique) · Link visits: <?= (int)$v['link_visits'] ?></p>
  </div>
</div>
<script>
function mcdCopy(id,btn){var i=document.getElementById(id);i.select();var done=function(){var t=btn.textContent;btn.textContent='Copied';setTimeout(function(){btn.textContent=t},1500)};
 if(navigator.clipboard&&navigator.clipboard.writeText){navigator.clipboard.writeText(i.value).then(done,function(){document.execCommand('copy');done()})}else{document.execCommand('copy');done()}}
</script>
<?php
}
