<?php
/**
 * includes/events-helpers.php — Events module v2 (organisers, categories, expiry, audit)
 * Requires includes/config.php (db(), currentUser(), t(), lang()).
 */

const EV_TZ = 'Africa/Douala';

/** Current time in the event timezone, formatted for DATETIME comparison. */
function evNow(): string {
    return (new DateTime('now', new DateTimeZone(EV_TZ)))->format('Y-m-d H:i:s');
}

/** SQL fragment: the moment an event is over (end time, falling back to start). */
function evEndSql(string $alias = 'e'): string {
    return "COALESCE($alias.ends_at, $alias.starts_at)";
}

/**
 * Mark finished events as expired. Cheap and idempotent; called lazily on public/organiser pages
 * (and can also be run from cron). Records are kept — only status/expired_at change.
 */
function evSweepExpired(): void {
    static $done = false;
    if ($done) return; $done = true;
    try {
        db()->prepare("UPDATE events SET status='expired', expired_at=?
                       WHERE status IN ('approved') AND COALESCE(ends_at, starts_at) < ?")
            ->execute([evNow(), evNow()]);
    } catch (Throwable $e) { /* never break a page over housekeeping */ }
}

/** Public-visibility WHERE fragment: approved, not over, not cancelled/suspended. */
function evPublicWhere(string $alias = 'e'): string {
    return "$alias.status = 'approved' AND " . evEndSql($alias) . " >= " . db()->quote(evNow());
}

function evCategories(bool $onlyActive = true): array {
    try {
        $sql = "SELECT * FROM event_categories" . ($onlyActive ? " WHERE is_active = 1" : "") . " ORDER BY sort_order, name_en";
        return db()->query($sql)->fetchAll();
    } catch (Throwable $e) { return []; }
}

function evCatName(array $c): string { return lang() === 'fr' ? ($c['name_fr'] ?: $c['name_en']) : $c['name_en']; }

/** The organiser profile for a user, or null. */
function evOrganiserForUser(int $userId): ?array {
    try {
        $st = db()->prepare("SELECT * FROM event_organisers WHERE user_id = ? LIMIT 1");
        $st->execute([$userId]);
        return $st->fetch() ?: null;
    } catch (Throwable $e) { return null; }
}

/** Does this user own an approved business listing? (used to pre-fill business organisers) */
function evUserBusinesses(int $userId): array {
    try {
        $st = db()->prepare("SELECT id, title FROM listings WHERE user_id = ? AND status = 'approved' ORDER BY title");
        $st->execute([$userId]);
        return $st->fetchAll();
    } catch (Throwable $e) { return []; }
}

/** Can the current user manage this event? Owner (via organiser profile / business) or any admin. */
function evCanManage(array $ev, int $userId): bool {
    if (function_exists('isAdmin') && isAdmin()) return true;
    $org = evOrganiserForUser($userId);
    if ($org && (int)$ev['organiser_profile_id'] === (int)$org['id']) return true;
    if (!empty($ev['listing_id'])) {
        try {
            $st = db()->prepare("SELECT 1 FROM listings WHERE id = ? AND user_id = ?");
            $st->execute([(int)$ev['listing_id'], $userId]);
            if ($st->fetchColumn()) return true;
        } catch (Throwable $e) {}
    }
    return false;
}

function evAudit(?int $eventId, string $action, ?string $note = null, $old = null, $new = null, string $entity = 'event'): void {
    try {
        $u = function_exists('currentUser') ? currentUser() : null;
        db()->prepare("INSERT INTO event_audit_logs (event_id, user_id, action, entity_type, entity_id, old_values, new_values, note, ip_address)
                       VALUES (?,?,?,?,?,?,?,?,?)")
            ->execute([$eventId, $u['id'] ?? null, $action, $entity, $eventId,
                       $old === null ? null : json_encode($old, JSON_UNESCAPED_UNICODE),
                       $new === null ? null : json_encode($new, JSON_UNESCAPED_UNICODE),
                       $note, $_SERVER['REMOTE_ADDR'] ?? null]);
    } catch (Throwable $e) { /* audit must never break the action */ }
}

function evSlug(string $title): string {
    $s = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower(iconv('UTF-8', 'ASCII//TRANSLIT', $title) ?: $title)), '-');
    return ($s !== '' ? $s : 'event') . '-' . substr(md5(uniqid('', true)), 0, 6);
}

/** Validate + store an uploaded image under /uploads/events/. Returns relative path ('events/x.jpg') or null. */
function evSaveImage(string $field, string $prefix): ?string {
    if (empty($_FILES[$field]['tmp_name']) || $_FILES[$field]['error'] !== UPLOAD_ERR_OK) return null;
    if ($_FILES[$field]['size'] > 5 * 1024 * 1024) return null;
    $info = @getimagesize($_FILES[$field]['tmp_name']);
    $allowed = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'];
    if (!$info || !isset($allowed[$info[2]])) return null;
    $dir = __DIR__ . '/../uploads/events/';
    if (!is_dir($dir)) @mkdir($dir, 0755, true);
    $fn = $prefix . '-' . time() . '-' . substr(bin2hex(random_bytes(4)), 0, 8) . '.' . $allowed[$info[2]];
    return move_uploaded_file($_FILES[$field]['tmp_name'], $dir . $fn) ? 'events/' . $fn : null;
}

/** Fields whose change on an approved event forces re-approval. */
function evMaterialFields(): array { return ['starts_at', 'ends_at', 'venue_name', 'venue_address', 'city', 'is_free', 'ticket_price', 'event_format']; }

/** Validate submitted event data. Returns [errors[], cleaned[]]. */
function evValidate(array $in, bool $isNew): array {
    $err = []; $d = [];
    $d['title']        = trim($in['title'] ?? '');
    $d['title_fr']     = trim($in['title_fr'] ?? '') ?: null;
    $d['description']  = trim($in['description'] ?? '');
    $d['description_fr'] = trim($in['description_fr'] ?? '') ?: null;
    $d['category_id']  = (int)($in['category_id'] ?? 0) ?: null;
    $d['event_format'] = in_array($in['event_format'] ?? '', ['physical','online','hybrid'], true) ? $in['event_format'] : 'physical';
    $d['is_online']    = $d['event_format'] === 'online' ? 1 : 0;
    $d['venue_name']   = trim($in['venue_name'] ?? '') ?: null;
    $d['venue_address']= trim($in['venue_address'] ?? '') ?: null;
    $d['city']         = trim($in['city'] ?? '') ?: null;
    $d['region']       = trim($in['region'] ?? '') ?: null;
    $d['location_id']  = (int)($in['location_id'] ?? 0) ?: null;
    $d['online_link']  = trim($in['online_link'] ?? '') ?: null;
    $d['ticket_url']   = trim($in['ticket_url'] ?? '') ?: null;
    $d['contact_phone']= trim($in['contact_phone'] ?? '');
    $d['whatsapp']     = trim($in['whatsapp'] ?? '') ?: null;
    $d['capacity']     = (int)($in['capacity'] ?? 0) ?: null;
    $d['is_free']      = isset($in['is_free']) ? 1 : 0;
    $d['ticket_price'] = $d['is_free'] ? null : (floatval($in['ticket_price'] ?? 0) ?: null);

    // Dates entered as datetime-local (Africa/Douala wall time)
    $s = trim($in['starts_at'] ?? ''); $e = trim($in['ends_at'] ?? '');
    $ts = $s ? strtotime($s) : false; $te = $e ? strtotime($e) : false;
    $d['starts_at'] = $ts ? date('Y-m-d H:i:s', $ts) : null;
    $d['ends_at']   = $te ? date('Y-m-d H:i:s', $te) : null;

    if ($d['title'] === '' || mb_strlen($d['title']) > 200) $err[] = t('A title (max 200 characters) is required.', 'Un titre (200 caractères max) est obligatoire.');
    if ($d['description'] === '') $err[] = t('A description is required.', 'Une description est obligatoire.');
    if (!$d['category_id']) $err[] = t('Please choose a category.', 'Veuillez choisir une catégorie.');
    if (!$d['starts_at'] || !$d['ends_at']) $err[] = t('Start and end date/time are required.', 'Les dates et heures de début et de fin sont obligatoires.');
    elseif ($d['ends_at'] <= $d['starts_at']) $err[] = t('The end must be after the start.', 'La fin doit être postérieure au début.');
    elseif ($isNew && $d['starts_at'] < evNow()) $err[] = t('The start cannot be in the past.', 'Le début ne peut pas être dans le passé.');
    if (in_array($d['event_format'], ['physical','hybrid'], true) && !$d['venue_name'] && !$d['city']) $err[] = t('A venue or city is required for physical events.', 'Un lieu ou une ville est obligatoire pour les événements physiques.');
    if (in_array($d['event_format'], ['online','hybrid'], true) && !$d['online_link']) $err[] = t('An online link is required for online events.', 'Un lien en ligne est obligatoire pour les événements en ligne.');
    if ($d['contact_phone'] === '') $err[] = t('A contact telephone number is required.', 'Un numéro de téléphone de contact est obligatoire.');
    foreach (['online_link', 'ticket_url'] as $f) if ($d[$f] && !preg_match('#^https?://#i', $d[$f])) $err[] = t('Links must start with http:// or https://', 'Les liens doivent commencer par http:// ou https://');
    return [array_values(array_unique($err)), $d];
}
