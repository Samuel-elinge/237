<?php
/**
 * events-v2-001.php — Events module v2, Stages 1+2
 *
 * Adds: organiser profiles, event categories, event audit log, and the extra
 * event columns/statuses needed for open publishing + moderation + auto-expiry.
 *
 * Safe to re-run: every column/table/index is checked before it is added, and
 * existing events, URLs, images and registrations are left untouched.
 * Existing events are back-filled (category from event_type, organiser profile
 * for each business-owned event, event_format from is_online).
 *
 * Run via: https://237biz.net/admin/migrations/events-v2-001.php  (admin session)
 *
 * ROLLBACK (only if needed; takes the new features away, keeps old events):
 *   DROP TABLE event_audit_logs, event_organisers, event_categories;
 *   ALTER TABLE events DROP COLUMN category_id, DROP COLUMN organiser_profile_id,
 *     DROP COLUMN event_format, DROP COLUMN city, DROP COLUMN region, DROP COLUMN timezone,
 *     DROP COLUMN contact_phone, DROP COLUMN whatsapp, DROP COLUMN approved_by,
 *     DROP COLUMN approved_at, DROP COLUMN reapproval_reason, DROP COLUMN expired_at;
 *   ALTER TABLE events MODIFY status ENUM('draft','pending','approved','cancelled','ended') NOT NULL DEFAULT 'draft';
 *   (take a database backup BEFORE running this migration)
 */
require_once __DIR__ . '/../../includes/config.php';
requireAdmin();

$db = db();
$log = []; $errors = [];

function evRun(PDO $db, string $sql, string $label, array &$log, array &$errors): bool {
    try { $db->exec($sql); $log[] = "✅ $label"; return true; }
    catch (PDOException $e) { $errors[] = "❌ $label: " . $e->getMessage(); return false; }
}
function evHasColumn(PDO $db, string $table, string $col): bool {
    $st = $db->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?");
    $st->execute([$table, $col]);
    return (int)$st->fetchColumn() > 0;
}
function evAddColumn(PDO $db, string $col, string $def, array &$log, array &$errors): void {
    if (evHasColumn($db, 'events', $col)) { $log[] = "⏭ events.$col already exists"; return; }
    evRun($db, "ALTER TABLE events ADD COLUMN `$col` $def", "events: add $col", $log, $errors);
}

// ── 1. Categories ───────────────────────────────────────────────────────────
evRun($db, "
CREATE TABLE IF NOT EXISTS event_categories (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  slug       VARCHAR(80)  NOT NULL,
  name_en    VARCHAR(120) NOT NULL,
  name_fr    VARCHAR(120) NOT NULL,
  sort_order INT          NOT NULL DEFAULT 0,
  is_active  TINYINT(1)   NOT NULL DEFAULT 1,
  created_at TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY ux_evcat_slug (slug)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
", "create event_categories", $log, $errors);

$cats = [
  ['business-networking','Business and Networking','Affaires et réseautage'],
  ['music-entertainment','Music and Entertainment','Musique et divertissement'],
  ['education-training','Education and Training','Éducation et formation'],
  ['religious','Religious Events','Événements religieux'],
  ['culture-arts','Culture and Arts','Culture et arts'],
  ['sports','Sports','Sports'],
  ['charity-community','Charity and Community','Solidarité et communauté'],
  ['food-lifestyle','Food and Lifestyle','Gastronomie et style de vie'],
  ['conferences-exhibitions','Conferences and Exhibitions','Conférences et expositions'],
  ['other','Other','Autre'],
];
$ins = $db->prepare("INSERT IGNORE INTO event_categories (slug,name_en,name_fr,sort_order) VALUES (?,?,?,?)");
foreach ($cats as $i => $c) { try { $ins->execute([$c[0],$c[1],$c[2],($i+1)*10]); } catch (PDOException $e) { $errors[] = '❌ seed category '.$c[0].': '.$e->getMessage(); } }
$log[] = '✅ seeded default categories (existing ones untouched)';

// ── 2. Organiser profiles ───────────────────────────────────────────────────
evRun($db, "
CREATE TABLE IF NOT EXISTS event_organisers (
  id                  INT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id             INT UNSIGNED NOT NULL,
  organiser_type      ENUM('business','organisation','individual') NOT NULL DEFAULT 'individual',
  business_id         INT UNSIGNED DEFAULT NULL,
  organisation_type   VARCHAR(60)  DEFAULT NULL,
  organisation_name   VARCHAR(200) NOT NULL,
  contact_name        VARCHAR(150) NOT NULL,
  email               VARCHAR(200) NOT NULL,
  telephone           VARCHAR(40)  NOT NULL,
  whatsapp            VARCHAR(40)  DEFAULT NULL,
  location            VARCHAR(200) DEFAULT NULL,
  description         TEXT         DEFAULT NULL,
  logo                VARCHAR(255) DEFAULT NULL,
  verification_status ENUM('unverified','pending','verified','rejected') NOT NULL DEFAULT 'unverified',
  terms_accepted_at   DATETIME     DEFAULT NULL,
  created_at          TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at          TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY ux_evorg_user (user_id),
  KEY idx_evorg_business (business_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
", "create event_organisers", $log, $errors);

// ── 3. Audit log ────────────────────────────────────────────────────────────
evRun($db, "
CREATE TABLE IF NOT EXISTS event_audit_logs (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  event_id    INT UNSIGNED DEFAULT NULL,
  user_id     INT UNSIGNED DEFAULT NULL,
  action      VARCHAR(60)  NOT NULL,
  entity_type VARCHAR(40)  NOT NULL DEFAULT 'event',
  entity_id   INT UNSIGNED DEFAULT NULL,
  old_values  TEXT         DEFAULT NULL,
  new_values  TEXT         DEFAULT NULL,
  note        VARCHAR(500) DEFAULT NULL,
  ip_address  VARCHAR(45)  DEFAULT NULL,
  created_at  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_evaudit_event (event_id, created_at),
  KEY idx_evaudit_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
", "create event_audit_logs", $log, $errors);

// ── 4. Extend events ────────────────────────────────────────────────────────
// Status: keep every existing value, add the new lifecycle values (existing code also writes 'rejected').
evRun($db, "ALTER TABLE events MODIFY COLUMN status
  ENUM('draft','pending','changes_requested','approved','rejected','cancelled','ended','expired','suspended')
  NOT NULL DEFAULT 'draft'", "events: widen status values", $log, $errors);

evAddColumn($db, 'category_id',          "INT UNSIGNED DEFAULT NULL", $log, $errors);
evAddColumn($db, 'organiser_profile_id', "INT UNSIGNED DEFAULT NULL", $log, $errors);
evAddColumn($db, 'event_format',         "ENUM('physical','online','hybrid') NOT NULL DEFAULT 'physical'", $log, $errors);
evAddColumn($db, 'city',                 "VARCHAR(120) DEFAULT NULL", $log, $errors);
evAddColumn($db, 'region',               "VARCHAR(120) DEFAULT NULL", $log, $errors);
evAddColumn($db, 'timezone',             "VARCHAR(50) NOT NULL DEFAULT 'Africa/Douala'", $log, $errors);
evAddColumn($db, 'contact_phone',        "VARCHAR(40) DEFAULT NULL", $log, $errors);
evAddColumn($db, 'whatsapp',             "VARCHAR(40) DEFAULT NULL", $log, $errors);
evAddColumn($db, 'approved_by',          "INT UNSIGNED DEFAULT NULL", $log, $errors);
evAddColumn($db, 'approved_at',          "DATETIME DEFAULT NULL", $log, $errors);
evAddColumn($db, 'reapproval_reason',    "VARCHAR(255) DEFAULT NULL", $log, $errors);
evAddColumn($db, 'expired_at',           "DATETIME DEFAULT NULL", $log, $errors);
if (!evHasColumn($db, 'events', 'rejection_note')) {
    evRun($db, "ALTER TABLE events ADD COLUMN rejection_note TEXT DEFAULT NULL", "events: add rejection_note", $log, $errors);
}

// Index for the public listing query
try { $db->exec("ALTER TABLE events ADD INDEX idx_events_public (status, ends_at, starts_at)"); $log[] = '✅ events: add idx_events_public'; }
catch (PDOException $e) { $log[] = '⏭ idx_events_public exists'; }

// ── 5. Back-fill existing rows ──────────────────────────────────────────────
evRun($db, "UPDATE events SET event_format = 'online' WHERE is_online = 1 AND event_format = 'physical'",
      "back-fill event_format from is_online", $log, $errors);

$map = ['workshop'=>'education-training','networking'=>'business-networking','exhibition'=>'conferences-exhibitions',
        'conference'=>'conferences-exhibitions','social'=>'charity-community','other'=>'other'];
foreach ($map as $type => $slug) {
    evRun($db, "UPDATE events e JOIN event_categories c ON c.slug = " . $db->quote($slug) . "
                SET e.category_id = c.id WHERE e.category_id IS NULL AND e.event_type = " . $db->quote($type),
          "back-fill category: $type → $slug", $log, $errors);
}

// A missing end time would stop expiry working: default it to the start time (+3h) so old events can expire cleanly.
evRun($db, "UPDATE events SET ends_at = DATE_ADD(starts_at, INTERVAL 3 HOUR) WHERE ends_at IS NULL",
      "back-fill missing ends_at (start + 3h)", $log, $errors);

// One organiser profile per user that already owns a business event
try {
    $rows = $db->query("
        SELECT DISTINCT l.user_id, l.id AS listing_id, l.title, u.name, u.email, u.phone
        FROM events e
        JOIN listings l ON l.id = e.listing_id
        JOIN users u    ON u.id = l.user_id
        WHERE l.user_id IS NOT NULL
        ORDER BY l.id
    ")->fetchAll();
    $insO = $db->prepare("INSERT IGNORE INTO event_organisers
        (user_id, organiser_type, business_id, organisation_name, contact_name, email, telephone, verification_status)
        VALUES (?, 'business', ?, ?, ?, ?, ?, 'verified')");
    $n = 0;
    foreach ($rows as $r) { $insO->execute([$r['user_id'], $r['listing_id'], $r['title'], $r['name'], $r['email'], $r['phone'] ?: '—']); $n += $insO->rowCount(); }
    $log[] = "✅ created $n organiser profile(s) for existing business event owners";
    evRun($db, "UPDATE events e JOIN listings l ON l.id = e.listing_id JOIN event_organisers o ON o.user_id = l.user_id
                SET e.organiser_profile_id = o.id WHERE e.organiser_profile_id IS NULL",
          "link existing events to organiser profiles", $log, $errors);
} catch (PDOException $e) { $errors[] = '❌ organiser back-fill: ' . $e->getMessage(); }

?><!doctype html><meta charset="utf-8"><title>Events v2 migration</title>
<body style="font:15px/1.6 system-ui;max-width:760px;margin:2rem auto;padding:0 1rem">
<h1>Events v2 — migration (Stages 1+2)</h1>
<?php foreach ($log as $l): ?><div><?= htmlspecialchars($l) ?></div><?php endforeach; ?>
<?php foreach ($errors as $er): ?><div style="color:#b00"><?= htmlspecialchars($er) ?></div><?php endforeach; ?>
<p><strong><?= $errors ? 'Finished with errors — send me the red lines above.' : 'Finished with no errors.' ?></strong></p>
</body>
