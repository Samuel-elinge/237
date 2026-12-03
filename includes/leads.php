<?php
/**
 * includes/leads.php — Lead, Booking and Sales Tracking (Marketing Performance, Phase 6)
 *
 * Principles
 *  - No second booking or enquiry system: every row in listing_enquiries / listing_bookings is linked to a `leads` row
 *    (leads.enquiry_id / leads.booking_id). Contact details stay in the original record and are read from it.
 *  - Manual leads cover channels the platform cannot see (telephone, WhatsApp conversations, own website forms,
 *    landing pages, social campaigns). A WhatsApp *click* is never an enquiry: a lead exists only when the business records it.
 *  - Campaign association: derived automatically (last campaign touch in the visitor's analytics session) for enquiries and
 *    bookings made on 237Biz, or set manually by the business. Never guessed.
 *  - Sales are reported by the business. Revenue = status 'completed' only. Money is never added across currencies.
 *  - Conversion rates are shown only when numerator and denominator are the same population (leads created in the period),
 *    always with the counts, and never as clicks ÷ people.
 */
require_once __DIR__ . '/analytics.php';

function leadStatuses(): array {
    return [
        'new'       => ['New', 'Nouveau', '#2563eb'],
        'contacted' => ['Contacted', 'Contacté', '#7c3aed'],
        'qualified' => ['Qualified', 'Qualifié', '#0891b2'],
        'pending'   => ['Pending', 'En attente', '#b45309'],
        'converted' => ['Converted', 'Converti', '#047857'],
        'lost'      => ['Lost', 'Perdu', '#b91c1c'],
    ];
}
function leadRank(string $s): int { return ['new' => 0, 'contacted' => 1, 'qualified' => 2, 'pending' => 3, 'converted' => 4, 'lost' => 4][$s] ?? 0; }
function leadTerminal(string $s): bool { return $s === 'converted' || $s === 'lost'; }
function leadSources(): array {
    return [   // code => [label en, label fr, recorded automatically?]
        'listing'      => ['237Biz listing enquiry', 'Demande via la fiche 237Biz', true],
        'booking'      => ['Booking request', 'Demande de réservation', true],
        'whatsapp'     => ['WhatsApp conversation', 'Conversation WhatsApp', false],
        'phone'        => ['Telephone', 'Téléphone', false],
        'website_form' => ['Website enquiry form', 'Formulaire du site web', false],
        'landing_page' => ['Campaign landing page', 'Page de destination', false],
        'social'       => ['Social media campaign', 'Campagne réseaux sociaux', false],
    ];
}
function leadTypes(): array {
    return ['general' => ['General enquiry', 'Demande générale'], 'quote' => ['Quote request', 'Demande de devis'], 'booking' => ['Booking', 'Réservation'],
            'product' => ['Product enquiry', 'Demande produit'], 'support' => ['Support / aftercare', 'Support'], 'other' => ['Other', 'Autre']];
}
function leadLostReasons(): array {
    return ['no_response' => 'No response', 'not_interested' => 'Not interested', 'price' => 'Price too high', 'competitor' => 'Chose a competitor',
            'unavailable' => 'Service unavailable / out of area', 'booking_cancelled' => 'Booking cancelled', 'spam' => 'Spam / not a real enquiry', 'other' => 'Other'];
}
function saleStatuses(): array {
    return ['pending' => ['Pending', 'En attente'], 'confirmed' => ['Confirmed', 'Confirmée'], 'completed' => ['Completed', 'Terminée'],
            'cancelled' => ['Cancelled', 'Annulée'], 'refunded' => ['Refunded', 'Remboursée']];
}
function leadCurrencies(): array {   // code => [display, decimals, prefix?]
    return ['XAF' => ['FCFA', 0, false], 'XOF' => ['CFA', 0, false], 'EUR' => ['€', 2, true], 'GBP' => ['£', 2, true], 'USD' => ['$', 2, true], 'CAD' => ['CA$', 2, true], 'NGN' => ['₦', 2, true]];
}
function leadMoney(float $v, string $cur): string {
    $c = leadCurrencies()[$cur] ?? [$cur, 2, false];
    $n = number_format($v, $c[1]);
    return $c[2] ? $c[0] . $n : $n . ' ' . $c[0];
}
function leadRate(int $num, int $den): ?float { return $den > 0 ? round($num / $den * 100, 1) : null; }
/** "12.5% (1 of 8)" or "n/a" — the counts always travel with the percentage. */
function leadRateText(int $num, int $den): string { $r = leadRate($num, $den); return $r === null ? 'n/a' : number_format($r, 1) . '% (' . $num . ' of ' . $den . ')'; }

function leadsReady(): bool {
    static $ok = null;
    if ($ok === null) { try { $ok = (bool)db()->query("SHOW TABLES LIKE 'leads'")->fetchColumn() && (bool)db()->query("SHOW TABLES LIKE 'sales'")->fetchColumn(); } catch (Throwable $e) { $ok = false; } }
    return $ok;
}
function leadCanManage(int $businessId): bool { return $businessId > 0 && analyticsCanViewBusiness($businessId); }

// ── Campaign association ────────────────────────────────────────────────────
/** Last campaign touch (campaign link visit / QR scan) in the same analytics session before the enquiry / booking was made. */
function leadResolveCampaign(int $businessId, string $legacyRef): ?int {
    try {
        $s = db()->prepare("SELECT session_hash, created_at FROM analytics_events WHERE legacy_ref=? AND business_id=? LIMIT 1");
        $s->execute([$legacyRef, $businessId]);
        $e = $s->fetch(PDO::FETCH_ASSOC);
        if (!$e || !$e['session_hash']) return null;
        $t = db()->prepare("SELECT campaign_id FROM analytics_events WHERE business_id=? AND session_hash=? AND campaign_id IS NOT NULL
                            AND event_type IN ('campaign_visit','qr_scan') AND created_at <= ? ORDER BY created_at DESC, id DESC LIMIT 1");
        $t->execute([$businessId, $e['session_hash'], $e['created_at']]);
        $c = $t->fetchColumn();
        return $c ? (int)$c : null;
    } catch (Throwable $e) { return null; }
}
function leadCampaignOptions(int $businessId): array {
    if (!analyticsTableExists('marketing_campaigns')) return [];
    $s = db()->prepare("SELECT id, campaign_code, name, status FROM marketing_campaigns WHERE business_id=? AND status<>'draft' ORDER BY id DESC");
    $s->execute([$businessId]); return $s->fetchAll(PDO::FETCH_ASSOC);
}
function leadCampaignBelongs(int $campaignId, int $businessId): bool {
    if ($campaignId <= 0 || !analyticsTableExists('marketing_campaigns')) return false;
    $s = db()->prepare("SELECT 1 FROM marketing_campaigns WHERE id=? AND business_id=? AND status<>'draft'"); $s->execute([$campaignId, $businessId]); return (bool)$s->fetchColumn();
}
function leadAssigneeOptions(int $businessId): array {
    $o = [];
    $s = db()->prepare("SELECT u.id, u.name FROM listings l JOIN users u ON u.id=l.user_id WHERE l.id=?"); $s->execute([$businessId]);
    foreach ($s as $r) $o[(int)$r['id']] = $r['name'] . ' (owner)';
    if (analyticsTableExists('marketing_campaigns')) {
        $s = db()->prepare("SELECT DISTINCT u.id, u.name FROM marketing_campaigns c JOIN users u ON u.id=c.assigned_partner_id WHERE c.business_id=?"); $s->execute([$businessId]);
        foreach ($s as $r) $o[(int)$r['id']] ??= $r['name'] . ' (partner)';
    }
    return $o;
}

// ── Creation ────────────────────────────────────────────────────────────────
function leadLog(int $leadId, ?string $old, string $new, ?int $by, ?string $note = null): void {
    try { db()->prepare("INSERT INTO lead_status_log (lead_id,old_status,new_status,changed_by,note) VALUES (?,?,?,?,?)")->execute([$leadId, $old, $new, $by, $note ? mb_substr($note, 0, 255) : null]); } catch (Throwable $e) {}
}
function leadStampRef(int $id, string $created): void {
    db()->prepare("UPDATE leads SET lead_ref=? WHERE id=? AND lead_ref IS NULL")->execute(['LD-' . date('Ym', strtotime($created)) . '-' . str_pad((string)$id, 4, '0', STR_PAD_LEFT), $id]);
}
/** Insert a lead; returns its id (existing id if the enquiry / booking is already linked). */
function leadInsert(array $d): int {
    $ins = db()->prepare("INSERT IGNORE INTO leads (business_id,source,campaign_id,campaign_attr,enquiry_id,booking_id,enquiry_type,contact_name,contact_phone,contact_email,
                          enquiry_date,status,assigned_to,notes,qualified_at,created_by)
                          VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)");
    $ins->execute([(int)$d['business_id'], $d['source'], $d['campaign_id'] ?? null, $d['campaign_attr'] ?? null, $d['enquiry_id'] ?? null, $d['booking_id'] ?? null,
        $d['enquiry_type'] ?? 'general', $d['contact_name'] ?? null, $d['contact_phone'] ?? null, $d['contact_email'] ?? null,
        $d['enquiry_date'], $d['status'] ?? 'new', $d['assigned_to'] ?? null, $d['notes'] ?? null,
        in_array($d['status'] ?? 'new', ['qualified', 'pending', 'converted'], true) ? $d['enquiry_date'] : null, $d['created_by'] ?? null]);
    $id = (int)db()->lastInsertId();
    if ($id) { leadStampRef($id, $d['enquiry_date']); leadLog($id, null, $d['status'] ?? 'new', $d['created_by'] ?? null, 'Lead created'); return $id; }
    foreach (['enquiry_id', 'booking_id'] as $k) if (!empty($d[$k])) { $s = db()->prepare("SELECT id FROM leads WHERE $k=?"); $s->execute([$d[$k]]); if ($x = $s->fetchColumn()) return (int)$x; }
    return 0;
}
function leadStatusFromEnquiry(?string $crm): string { return ['new' => 'new', 'contacted' => 'contacted', 'quoted' => 'pending', 'won' => 'converted', 'lost' => 'lost'][$crm ?? 'new'] ?? 'new'; }
function leadStatusFromBooking(?string $st): string { return ['pending' => 'new', 'confirmed' => 'qualified', 'cancelled' => 'lost'][$st ?? 'pending'] ?? 'new'; }

function leadFromEnquiry(int $enquiryId): int {
    $s = db()->prepare("SELECT id, listing_id, created_at, crm_status FROM listing_enquiries WHERE id=?"); $s->execute([$enquiryId]);
    $e = $s->fetch(PDO::FETCH_ASSOC); if (!$e) return 0;
    $cid = leadResolveCampaign((int)$e['listing_id'], 'enq:' . $enquiryId);
    $st = leadStatusFromEnquiry($e['crm_status'] ?? 'new');
    $id = leadInsert(['business_id' => $e['listing_id'], 'source' => 'listing', 'campaign_id' => $cid, 'campaign_attr' => $cid ? 'last_touch' : null, 'enquiry_id' => $enquiryId,
                      'enquiry_type' => 'general', 'enquiry_date' => $e['created_at'], 'status' => $st]);
    if ($id && leadTerminal($st)) db()->prepare("UPDATE leads SET " . ($st === 'converted' ? 'converted_at' : 'lost_at') . "=COALESCE(" . ($st === 'converted' ? 'converted_at' : 'lost_at') . ",NOW()) WHERE id=?")->execute([$id]);
    return $id;
}
function leadFromBooking(int $bookingId): int {
    $s = db()->prepare("SELECT id, listing_id, created_at, status FROM listing_bookings WHERE id=?"); $s->execute([$bookingId]);
    $b = $s->fetch(PDO::FETCH_ASSOC); if (!$b) return 0;
    $cid = leadResolveCampaign((int)$b['listing_id'], 'bk:' . $bookingId);
    $st = leadStatusFromBooking($b['status'] ?? 'pending');
    $id = leadInsert(['business_id' => $b['listing_id'], 'source' => 'booking', 'campaign_id' => $cid, 'campaign_attr' => $cid ? 'last_touch' : null, 'booking_id' => $bookingId,
                      'enquiry_type' => 'booking', 'enquiry_date' => $b['created_at'], 'status' => $st]);
    if ($id && $st === 'lost') db()->prepare("UPDATE leads SET lost_at=COALESCE(lost_at,NOW()), outcome=COALESCE(outcome,'booking_cancelled') WHERE id=?")->execute([$id]);
    return $id;
}

/** Link any enquiries / bookings not yet linked, and move linked leads forward when the original record has moved on. Cheap; once per request. */
function leadsSync(int $businessId): void {
    static $done = [];
    if (isset($done[$businessId]) || !leadsReady()) return;
    $done[$businessId] = true;
    try {
        $q = db()->prepare("SELECT e.id FROM listing_enquiries e LEFT JOIN leads l ON l.enquiry_id=e.id WHERE e.listing_id=? AND l.id IS NULL ORDER BY e.id LIMIT 300");
        $q->execute([$businessId]); foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $id) leadFromEnquiry((int)$id);
        $q = db()->prepare("SELECT b.id FROM listing_bookings b LEFT JOIN leads l ON l.booking_id=b.id WHERE b.listing_id=? AND l.id IS NULL ORDER BY b.id LIMIT 300");
        $q->execute([$businessId]); foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $id) leadFromBooking((int)$id);
        // forward sync (never overrides a converted / lost lead, never moves a lead backwards)
        $q = db()->prepare("SELECT l.id, l.status, e.crm_status, e.lost_reason FROM leads l JOIN listing_enquiries e ON e.id=l.enquiry_id WHERE l.business_id=? AND l.status NOT IN ('converted','lost')");
        $q->execute([$businessId]);
        foreach ($q as $r) { $to = leadStatusFromEnquiry($r['crm_status']); if (leadRank($to) > leadRank($r['status'])) leadSetStatus((int)$r['id'], $to, null, ['note' => 'Updated in My Enquiries', 'outcome_note' => $r['lost_reason'], 'writeback' => false]); }
        $q = db()->prepare("SELECT l.id, l.status, b.status AS bs FROM leads l JOIN listing_bookings b ON b.id=l.booking_id WHERE l.business_id=? AND l.status NOT IN ('converted','lost')");
        $q->execute([$businessId]);
        foreach ($q as $r) { $to = leadStatusFromBooking($r['bs']); if (leadRank($to) > leadRank($r['status'])) leadSetStatus((int)$r['id'], $to, null, ['note' => 'Booking ' . $r['bs'], 'outcome' => $to === 'lost' ? 'booking_cancelled' : null, 'writeback' => false]); }
    } catch (Throwable $e) { error_log('[237biz leads] sync: ' . $e->getMessage()); }
}

// ── Reading ─────────────────────────────────────────────────────────────────
function leadSelectSql(): string {
    return "SELECT l.*, COALESCE(l.contact_name, e.sender_name, b.customer_name) AS c_name, COALESCE(l.contact_phone, e.sender_phone, b.customer_phone) AS c_phone,
                   COALESCE(l.contact_email, e.sender_email, b.customer_email) AS c_email, e.ref AS enquiry_ref, b.reference AS booking_ref, b.status AS booking_status,
                   b.service_name AS booking_service, b.preferred_date AS booking_date, mc.name AS campaign_name, mc.campaign_code, u.name AS assignee_name,
                   (SELECT COALESCE(SUM(CASE WHEN s.sale_status='completed' THEN 1 ELSE 0 END),0) FROM sales s WHERE s.lead_id=l.id) AS sales_completed,
                   (SELECT COUNT(*) FROM sales s WHERE s.lead_id=l.id) AS sales_total
            FROM leads l
            LEFT JOIN listing_enquiries e ON e.id=l.enquiry_id
            LEFT JOIN listing_bookings b ON b.id=l.booking_id
            LEFT JOIN marketing_campaigns mc ON mc.id=l.campaign_id
            LEFT JOIN users u ON u.id=l.assigned_to";
}
function leadGet(int $id): ?array {
    $s = db()->prepare(leadSelectSql() . " WHERE l.id=?"); $s->execute([$id]); $r = $s->fetch(PDO::FETCH_ASSOC); return $r ?: null;
}
function leadList(int $businessId, array $f = [], int $limit = 200): array {
    $w = ["l.business_id=?"]; $p = [$businessId];
    if (!empty($f['status']) && isset(leadStatuses()[$f['status']])) { $w[] = "l.status=?"; $p[] = $f['status']; }
    if (!empty($f['source']) && isset(leadSources()[$f['source']])) { $w[] = "l.source=?"; $p[] = $f['source']; }
    if (!empty($f['campaign_id'])) { $w[] = "l.campaign_id=?"; $p[] = (int)$f['campaign_id']; }
    if (!empty($f['from'])) { $w[] = "l.enquiry_date >= ?"; $p[] = $f['from'] . ' 00:00:00'; }
    if (!empty($f['to']))   { $w[] = "l.enquiry_date <= ?"; $p[] = $f['to'] . ' 23:59:59'; }
    $s = db()->prepare(leadSelectSql() . " WHERE " . implode(' AND ', $w) . " ORDER BY l.enquiry_date DESC, l.id DESC LIMIT " . (int)$limit);
    $s->execute($p); return $s->fetchAll(PDO::FETCH_ASSOC);
}
function leadSalesFor(int $leadId): array {
    $s = db()->prepare("SELECT * FROM sales WHERE lead_id=? ORDER BY sale_date DESC, id DESC"); $s->execute([$leadId]); return $s->fetchAll(PDO::FETCH_ASSOC);
}
function leadLogFor(int $leadId, int $limit = 12): array {
    $s = db()->prepare("SELECT g.*, u.name AS by_name FROM lead_status_log g LEFT JOIN users u ON u.id=g.changed_by WHERE g.lead_id=? ORDER BY g.id DESC LIMIT " . (int)$limit);
    $s->execute([$leadId]); return $s->fetchAll(PDO::FETCH_ASSOC);
}

// ── Writing ─────────────────────────────────────────────────────────────────
/** @return array{ok:bool,error?:string,id?:int} */
function leadCreateManual(int $businessId, array $in, array $user): array {
    $src = (string)($in['source'] ?? '');
    if (!isset(leadSources()[$src]) || leadSources()[$src][2]) return ['ok' => false, 'error' => 'Choose where this enquiry came from.'];
    $name = trim((string)($in['contact_name'] ?? '')); $phone = trim((string)($in['contact_phone'] ?? '')); $email = trim((string)($in['contact_email'] ?? ''));
    if ($name === '' && $phone === '' && $email === '') return ['ok' => false, 'error' => 'Enter at least a name, phone number or email so you can recognise this lead.'];
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) return ['ok' => false, 'error' => 'That email address does not look right.'];
    $d = (string)($in['enquiry_date'] ?? date('Y-m-d'));
    $dt = DateTime::createFromFormat('Y-m-d', $d);
    if (!$dt || $dt->format('Y-m-d') !== $d || $d > date('Y-m-d')) return ['ok' => false, 'error' => 'The enquiry date cannot be in the future.'];
    $type = isset(leadTypes()[$in['enquiry_type'] ?? '']) ? $in['enquiry_type'] : 'general';
    $cid = (int)($in['campaign_id'] ?? 0); if ($cid && !leadCampaignBelongs($cid, $businessId)) return ['ok' => false, 'error' => 'That campaign does not belong to this business.'];
    $as = (int)($in['assigned_to'] ?? 0); if ($as && !isset(leadAssigneeOptions($businessId)[$as])) $as = 0;
    $id = leadInsert(['business_id' => $businessId, 'source' => $src, 'campaign_id' => $cid ?: null, 'campaign_attr' => $cid ? 'manual' : null, 'enquiry_type' => $type,
        'contact_name' => mb_substr($name, 0, 120) ?: null, 'contact_phone' => mb_substr($phone, 0, 40) ?: null, 'contact_email' => mb_substr($email, 0, 160) ?: null,
        'enquiry_date' => $d . ' ' . ($d === date('Y-m-d') ? date('H:i:s') : '12:00:00'), 'status' => 'new', 'assigned_to' => $as ?: null,
        'notes' => trim((string)($in['notes'] ?? '')) ?: null, 'created_by' => (int)$user['id']]);
    return $id ? ['ok' => true, 'id' => $id] : ['ok' => false, 'error' => 'Could not save the lead.'];
}

/** Move a lead to a new status (logs it, stamps dates, mirrors to the linked enquiry). $by null = automatic. */
function leadSetStatus(int $leadId, string $to, ?int $by, array $o = []): array {
    if (!isset(leadStatuses()[$to])) return ['ok' => false, 'error' => 'Unknown status.'];
    $l = leadGet($leadId); if (!$l) return ['ok' => false, 'error' => 'Lead not found.'];
    $old = $l['status'];
    $outcome = $o['outcome'] ?? null; $note = trim((string)($o['outcome_note'] ?? '')) ?: null;
    if ($to === 'lost') {
        if ($by !== null && !isset(leadLostReasons()[$outcome ?? ''])) return ['ok' => false, 'error' => 'Please say why this lead was lost.'];
        $outcome = $outcome ?: 'other';
    } elseif ($to !== 'converted') { $outcome = null; $note = null; }
    if ($to === $old && $outcome === ($l['outcome'] ?? null)) return ['ok' => true];
    $set = ["status=?", "outcome=?", "outcome_note=?"]; $p = [$to, $outcome ?? ($to === 'converted' ? $l['outcome'] : null), $note];
    if (in_array($to, ['qualified', 'pending', 'converted'], true)) $set[] = "qualified_at=COALESCE(qualified_at,NOW())";
    if ($to === 'converted') { $set[] = "converted_at=COALESCE(converted_at,NOW())"; $set[] = "lost_at=NULL"; }
    elseif ($to === 'lost') { $set[] = "lost_at=COALESCE(lost_at,NOW())"; $set[] = "converted_at=NULL"; }
    else { $set[] = "converted_at=NULL"; $set[] = "lost_at=NULL"; }
    $p[] = $leadId;
    db()->prepare("UPDATE leads SET " . implode(',', $set) . " WHERE id=?")->execute($p);
    leadLog($leadId, $old, $to, $by, $o['note'] ?? $note ?? ($outcome && $to === 'lost' ? (leadLostReasons()[$outcome] ?? $outcome) : null));
    if (($o['writeback'] ?? true) && $l['enquiry_id']) leadWritebackEnquiry((int)$l['enquiry_id'], $to, $outcome, $by);
    return ['ok' => true];
}
/** Keep My Enquiries in step when the lead is changed on the Leads page. */
function leadWritebackEnquiry(int $enquiryId, string $leadStatus, ?string $outcome, ?int $by): void {
    try {
        $map = ['new' => 'new', 'contacted' => 'contacted', 'qualified' => 'contacted', 'pending' => 'quoted', 'converted' => 'won', 'lost' => 'lost'];
        $to = $map[$leadStatus]; $s = db()->prepare("SELECT crm_status FROM listing_enquiries WHERE id=?"); $s->execute([$enquiryId]); $cur = $s->fetchColumn();
        if ($cur === false || $cur === $to) return;
        db()->prepare("UPDATE listing_enquiries SET crm_status=?, won_at=IF(?='won',COALESCE(won_at,NOW()),won_at), lost_at=IF(?='lost',COALESCE(lost_at,NOW()),lost_at),
                       lost_reason=IF(?='lost',COALESCE(lost_reason,?),lost_reason) WHERE id=?")
          ->execute([$to, $to, $to, $to, $outcome ? (leadLostReasons()[$outcome] ?? $outcome) : null, $enquiryId]);
        if ($by) db()->prepare("INSERT INTO enquiry_status_log (enquiry_id,old_status,new_status,changed_by,note) VALUES (?,?,?,?,?)")->execute([$enquiryId, $cur, $to, $by, 'Updated from Leads']);
    } catch (Throwable $e) { error_log('[237biz leads] writeback: ' . $e->getMessage()); }
}
function leadUpdateDetails(int $leadId, array $in, int $businessId): array {
    $set = []; $p = [];
    if (array_key_exists('assigned_to', $in)) { $as = (int)$in['assigned_to']; if ($as && !isset(leadAssigneeOptions($businessId)[$as])) return ['ok' => false, 'error' => 'That person cannot be assigned.']; $set[] = "assigned_to=?"; $p[] = $as ?: null; }
    if (array_key_exists('campaign_id', $in)) {
        $cid = (int)$in['campaign_id']; if ($cid && !leadCampaignBelongs($cid, $businessId)) return ['ok' => false, 'error' => 'That campaign does not belong to this business.'];
        $set[] = "campaign_id=?"; $p[] = $cid ?: null; $set[] = "campaign_attr=?"; $p[] = $cid ? 'manual' : null;
    }
    if (array_key_exists('enquiry_type', $in) && isset(leadTypes()[$in['enquiry_type']])) { $set[] = "enquiry_type=?"; $p[] = $in['enquiry_type']; }
    if (array_key_exists('notes', $in)) { $set[] = "notes=?"; $p[] = trim((string)$in['notes']) ?: null; }
    if (!$set) return ['ok' => true];
    $p[] = $leadId; db()->prepare("UPDATE leads SET " . implode(',', $set) . " WHERE id=?")->execute($p);
    if (array_key_exists('campaign_id', $in)) db()->prepare("UPDATE sales SET campaign_id=? WHERE lead_id=?")->execute([((int)$in['campaign_id']) ?: null, $leadId]);   // sales follow the lead
    if (array_key_exists('assigned_to', $in)) { $l = leadGet($leadId); if ($l && $l['enquiry_id']) { try { db()->prepare("UPDATE listing_enquiries SET assigned_to=? WHERE id=?")->execute([((int)$in['assigned_to']) ?: null, $l['enquiry_id']]); } catch (Throwable $e) {} } }
    return ['ok' => true];
}
function leadMarkBookingCompleted(int $leadId, bool $done): array {
    $l = leadGet($leadId);
    if (!$l || !$l['booking_id']) return ['ok' => false, 'error' => 'This lead has no booking.'];
    if ($done && $l['booking_status'] !== 'confirmed') return ['ok' => false, 'error' => 'Only a confirmed booking can be marked completed. Confirm it in Bookings first.'];
    db()->prepare("UPDATE leads SET booking_completed_at=" . ($done ? "COALESCE(booking_completed_at,NOW())" : "NULL") . " WHERE id=?")->execute([$leadId]);
    leadLog($leadId, $l['status'], $l['status'], null, $done ? 'Booking marked completed' : 'Booking completion removed');
    return ['ok' => true];
}

// ── Sales ───────────────────────────────────────────────────────────────────
function leadRecordSale(int $leadId, array $in, array $user): array {
    $l = leadGet($leadId); if (!$l) return ['ok' => false, 'error' => 'Lead not found.'];
    $val = str_replace([' ', ','], ['', ''], trim((string)($in['sale_value'] ?? '')));
    if (!is_numeric($val) || (float)$val <= 0 || (float)$val > 99999999999) return ['ok' => false, 'error' => 'Enter the sale value as a number greater than zero.'];
    $cur = strtoupper((string)($in['currency'] ?? '')); if (!isset(leadCurrencies()[$cur])) return ['ok' => false, 'error' => 'Choose a currency.'];
    $d = (string)($in['sale_date'] ?? date('Y-m-d')); $dt = DateTime::createFromFormat('Y-m-d', $d);
    if (!$dt || $dt->format('Y-m-d') !== $d) return ['ok' => false, 'error' => 'Enter a valid sale date.'];
    if ($d > date('Y-m-d')) return ['ok' => false, 'error' => 'The sale date cannot be in the future.'];
    $st = (string)($in['sale_status'] ?? 'completed'); if (!isset(saleStatuses()[$st])) return ['ok' => false, 'error' => 'Choose a sale status.'];
    $ps = trim((string)($in['product_service'] ?? '')); $cr = trim((string)($in['customer_ref'] ?? ''));
    db()->prepare("INSERT INTO sales (business_id,lead_id,customer_ref,product_service,sale_value,currency,sale_date,sale_status,source,campaign_id,notes,recorded_by) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)")
      ->execute([$l['business_id'], $leadId, mb_substr($cr, 0, 80) ?: null, mb_substr($ps, 0, 190) ?: null, round((float)$val, 2), $cur, $d, $st, $l['source'], $l['campaign_id'] ?: null,
                 mb_substr(trim((string)($in['notes'] ?? '')), 0, 255) ?: null, (int)$user['id']]);
    $id = (int)db()->lastInsertId();
    db()->prepare("UPDATE sales SET sale_ref=? WHERE id=?")->execute(['SL-' . date('Ym', strtotime($d)) . '-' . str_pad((string)$id, 4, '0', STR_PAD_LEFT), $id]);
    if (in_array($st, ['confirmed', 'completed'], true) && $l['status'] !== 'converted') leadSetStatus($leadId, 'converted', (int)$user['id'], ['outcome' => 'sale_' . $st, 'note' => 'Sale recorded']);
    return ['ok' => true, 'id' => $id];
}
function leadSetSaleStatus(int $saleId, string $to, array $user): array {
    if (!isset(saleStatuses()[$to])) return ['ok' => false, 'error' => 'Unknown sale status.'];
    $s = db()->prepare("SELECT * FROM sales WHERE id=?"); $s->execute([$saleId]); $sale = $s->fetch(PDO::FETCH_ASSOC);
    if (!$sale || !leadCanManage((int)$sale['business_id'])) return ['ok' => false, 'error' => 'Sale not found.'];
    db()->prepare("UPDATE sales SET sale_status=? WHERE id=?")->execute([$to, $saleId]);
    $l = leadGet((int)$sale['lead_id']);
    if ($l) {
        $q = db()->prepare("SELECT COUNT(*) FROM sales WHERE lead_id=? AND sale_status IN ('confirmed','completed')"); $q->execute([$l['id']]); $valid = (int)$q->fetchColumn();
        if ($valid > 0 && $l['status'] !== 'converted') leadSetStatus((int)$l['id'], 'converted', (int)$user['id'], ['outcome' => 'sale_' . $to, 'note' => 'Sale ' . $to]);
        elseif ($valid === 0 && $l['status'] === 'converted' && strpos((string)$l['outcome'], 'sale_') === 0) leadSetStatus((int)$l['id'], 'pending', (int)$user['id'], ['note' => 'No valid sale left (sale ' . $to . ')']);
    }
    return ['ok' => true];
}

// ── Metrics ─────────────────────────────────────────────────────────────────
/**
 * Everything the sales dashboard shows for one business and period.
 * Lead figures use a COHORT: leads whose enquiry date falls in the period. Revenue uses the SALE date.
 */
function leadMetrics(int $bid, string $from, string $to): array {
    $pdo = db(); $a = $from . ' 00:00:00'; $b = $to . ' 23:59:59';
    $s = $pdo->prepare("SELECT COUNT(*) total, COALESCE(SUM(status='converted'),0) converted, COALESCE(SUM(status='lost'),0) lost,
                               COALESCE(SUM(qualified_at IS NOT NULL),0) qualified, COALESCE(SUM(status IN ('new','contacted','qualified','pending')),0) open_n,
                               COALESCE(SUM(status='converted' AND NOT EXISTS (SELECT 1 FROM sales x WHERE x.lead_id=leads.id AND x.sale_status IN ('confirmed','completed'))),0) converted_no_sale
                        FROM leads WHERE business_id=? AND enquiry_date BETWEEN ? AND ?");
    $s->execute([$bid, $a, $b]); $m = array_map('intval', $s->fetch(PDO::FETCH_ASSOC));
    // sales (by sale date)
    $s = $pdo->prepare("SELECT currency, sale_status, COUNT(*) n, SUM(sale_value) v FROM sales WHERE business_id=? AND sale_date BETWEEN ? AND ? GROUP BY currency, sale_status");
    $s->execute([$bid, $from, $to]);
    $rev = []; $pipe = []; $cnt = ['pending' => 0, 'confirmed' => 0, 'completed' => 0, 'cancelled' => 0, 'refunded' => 0];
    foreach ($s as $r) {
        $cnt[$r['sale_status']] = ($cnt[$r['sale_status']] ?? 0) + (int)$r['n'];
        if ($r['sale_status'] === 'completed') $rev[$r['currency']] = ['n' => (int)$r['n'], 'v' => (float)$r['v'], 'avg' => (int)$r['n'] ? (float)$r['v'] / (int)$r['n'] : null];
        if (in_array($r['sale_status'], ['pending', 'confirmed'], true)) { $pipe[$r['currency']]['n'] = ($pipe[$r['currency']]['n'] ?? 0) + (int)$r['n']; $pipe[$r['currency']]['v'] = ($pipe[$r['currency']]['v'] ?? 0) + (float)$r['v']; }
    }
    $s = $pdo->prepare("SELECT currency, COUNT(*) n, SUM(sale_value) v FROM sales WHERE business_id=? AND sale_status='completed' AND campaign_id IS NOT NULL AND sale_date BETWEEN ? AND ? GROUP BY currency");
    $s->execute([$bid, $from, $to]);
    $campRev = []; foreach ($s as $r) $campRev[$r['currency']] = ['n' => (int)$r['n'], 'v' => (float)$r['v']];
    // by source (lead cohort + revenue by sale date)
    $s = $pdo->prepare("SELECT source, COUNT(*) leads, SUM(qualified_at IS NOT NULL) qualified, SUM(status='converted') converted, SUM(status='lost') lost FROM leads
                        WHERE business_id=? AND enquiry_date BETWEEN ? AND ? GROUP BY source");
    $s->execute([$bid, $a, $b]); $bySource = []; foreach ($s as $r) { $k = $r['source']; unset($r['source']); $bySource[$k] = array_map('intval', $r) + ['rev' => []]; }
    $s = $pdo->prepare("SELECT source, currency, SUM(sale_value) v FROM sales WHERE business_id=? AND sale_status='completed' AND sale_date BETWEEN ? AND ? GROUP BY source, currency");
    $s->execute([$bid, $from, $to]); foreach ($s as $r) { $bySource[$r['source']] ??= ['leads' => 0, 'qualified' => 0, 'converted' => 0, 'lost' => 0, 'rev' => []]; $bySource[$r['source']]['rev'][$r['currency']] = (float)$r['v']; }
    // by campaign
    $byCamp = [];
    if (analyticsTableExists('marketing_campaigns')) {
        $s = $pdo->prepare("SELECT l.campaign_id, mc.name, mc.campaign_code, mc.spend, mc.currency spend_cur, COUNT(*) leads, SUM(l.qualified_at IS NOT NULL) qualified, SUM(l.status='converted') converted, SUM(l.status='lost') lost
                            FROM leads l JOIN marketing_campaigns mc ON mc.id=l.campaign_id WHERE l.business_id=? AND l.enquiry_date BETWEEN ? AND ? GROUP BY l.campaign_id, mc.name, mc.campaign_code, mc.spend, mc.currency ORDER BY leads DESC");
        $s->execute([$bid, $a, $b]); foreach ($s as $r) $byCamp[(int)$r['campaign_id']] = $r + ['rev' => []];
        $s = $pdo->prepare("SELECT x.campaign_id, mc.name, mc.campaign_code, mc.spend, mc.currency spend_cur, x.currency, SUM(x.sale_value) v FROM sales x JOIN marketing_campaigns mc ON mc.id=x.campaign_id
                            WHERE x.business_id=? AND x.sale_status='completed' AND x.sale_date BETWEEN ? AND ? GROUP BY x.campaign_id, mc.name, mc.campaign_code, mc.spend, mc.currency, x.currency");
        $s->execute([$bid, $from, $to]);
        foreach ($s as $r) { $k = (int)$r['campaign_id']; $byCamp[$k] ??= ['campaign_id' => $k, 'name' => $r['name'], 'campaign_code' => $r['campaign_code'], 'spend' => $r['spend'], 'spend_cur' => $r['spend_cur'], 'leads' => 0, 'qualified' => 0, 'converted' => 0, 'lost' => 0, 'rev' => []]; $byCamp[$k]['rev'][$r['currency']] = (float)$r['v']; }
    }
    // bookings (cohort: requests made in the period; statuses as they stand now)
    $s = $pdo->prepare("SELECT COUNT(*) req, COALESCE(SUM(status='pending'),0) pending, COALESCE(SUM(status='confirmed'),0) confirmed, COALESCE(SUM(status='cancelled'),0) cancelled FROM listing_bookings WHERE listing_id=? AND created_at BETWEEN ? AND ?");
    $s->execute([$bid, $a, $b]); $bk = array_map('intval', $s->fetch(PDO::FETCH_ASSOC));
    $s = $pdo->prepare("SELECT COUNT(*) FROM leads l JOIN listing_bookings k ON k.id=l.booking_id WHERE l.business_id=? AND k.created_at BETWEEN ? AND ? AND l.booking_completed_at IS NOT NULL");
    $s->execute([$bid, $a, $b]); $bk['completed'] = (int)$s->fetchColumn();
    $bk['by_campaign'] = [];
    if (analyticsTableExists('marketing_campaigns')) {
        $s = $pdo->prepare("SELECT COALESCE(mc.name,'') name, l.campaign_id, COUNT(*) req, SUM(k.status='confirmed') confirmed, SUM(k.status='cancelled') cancelled, SUM(l.booking_completed_at IS NOT NULL) completed
                            FROM leads l JOIN listing_bookings k ON k.id=l.booking_id LEFT JOIN marketing_campaigns mc ON mc.id=l.campaign_id
                            WHERE l.business_id=? AND k.created_at BETWEEN ? AND ? GROUP BY l.campaign_id, mc.name ORDER BY req DESC");
        $s->execute([$bid, $a, $b]); $bk['by_campaign'] = $s->fetchAll(PDO::FETCH_ASSOC);
    }
    // WhatsApp funnel (clicks are intent signals, not conversations)
    $s = $pdo->prepare("SELECT COUNT(*) FROM analytics_events WHERE business_id=? AND event_type='whatsapp_click' AND created_at BETWEEN ? AND ?");
    $s->execute([$bid, $a, $b]); $wa = ['clicks' => (int)$s->fetchColumn()];
    $w = $bySource['whatsapp'] ?? ['leads' => 0, 'qualified' => 0, 'converted' => 0, 'lost' => 0, 'rev' => []];
    $wa += ['enquiries' => (int)$w['leads'], 'qualified' => (int)$w['qualified'], 'converted' => (int)$w['converted'], 'rev' => $w['rev']];
    $s = $pdo->prepare("SELECT COUNT(*) FROM sales x JOIN leads l ON l.id=x.lead_id WHERE l.business_id=? AND l.source='whatsapp' AND x.sale_status IN ('confirmed','completed') AND l.enquiry_date BETWEEN ? AND ?");
    $s->execute([$bid, $a, $b]); $wa['sales'] = (int)$s->fetchColumn();
    return ['leads' => $m, 'sales_count' => $cnt, 'revenue' => $rev, 'pipeline' => $pipe, 'camp_revenue' => $campRev, 'by_source' => $bySource, 'by_campaign' => array_values($byCamp), 'bookings' => $bk, 'whatsapp' => $wa];
}
