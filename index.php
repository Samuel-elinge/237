<?php
/**
 * index.php — 237Biz Homepage
 * Mobile-first, bilingual EN/FR business discovery hub.
 * Spec: 237biz Homepage & Mobile Engagement Enhancement v1.0 — 21 Oct 2026
 */
require_once __DIR__ . '/includes/config.php';

// Fallback: csrfField() normally comes from config.php / partner-helpers.php; define it here
// so the homepage and newsletter form can never fatal if it is missing.
if (!function_exists('csrfField')) {
    function csrfField(): string {
        return '<input type="hidden" name="csrf" value="' . htmlspecialchars((string)csrf(), ENT_QUOTES, 'UTF-8') . '">';
    }
}

$isFr = lang() === 'fr';

// ── Data queries ──────────────────────────────────────────────────────────────

// Locations for search dropdown
$locs = db()->query("SELECT * FROM locations ORDER BY sort_order")->fetchAll();

// Categories (only those with at least one approved listing)
$cats = db()->query("
    SELECT c.*, COUNT(l.id) AS listing_count
    FROM categories c
    INNER JOIN listings l ON l.category_id = c.id AND l.status = 'approved'
    GROUP BY c.id
    ORDER BY c.sort_order
")->fetchAll();

// Featured listings (genuine ratings only)
$featured = db()->query("
    SELECT l.*, c.name_en AS cat_en, c.name_fr AS cat_fr, c.icon AS cat_icon,
           loc.name_en AS loc_en,
           (SELECT AVG(r.rating) FROM reviews r WHERE r.listing_id = l.id AND r.status = 'approved') AS avg_rating,
           (SELECT COUNT(*) FROM reviews r WHERE r.listing_id = l.id AND r.status = 'approved') AS review_count,
           COALESCE(sp.premium_star, 0)    AS premium_star,
           COALESCE(sp.search_priority, 0) AS search_priority
    FROM listings l
    JOIN categories c   ON c.id  = l.category_id
    JOIN locations  loc ON loc.id = l.location_id
    LEFT JOIN business_subscriptions bs
        ON bs.listing_id = l.id
        AND bs.status = 'active'
        AND (bs.ends_at IS NULL OR bs.ends_at > NOW())
    LEFT JOIN subscription_plans sp ON sp.id = bs.plan_id
    WHERE l.status = 'approved' AND l.featured = 1
    ORDER BY COALESCE(sp.search_priority, 0) DESC, l.views DESC
    LIMIT 6
")->fetchAll();

// Bookable businesses (booking_enabled = 1, approved)
$bookables = [];
try {
    $__featIds = implode(',', array_map('intval', array_column($featured, 'id')) ?: [0]);
    $bookables = db()->query("
        SELECT l.*, c.name_en AS cat_en, c.name_fr AS cat_fr, c.icon AS cat_icon,
               loc.name_en AS loc_en,
               (SELECT AVG(r.rating) FROM reviews r WHERE r.listing_id = l.id AND r.status = 'approved') AS avg_rating,
               (SELECT COUNT(*) FROM reviews r WHERE r.listing_id = l.id AND r.status = 'approved') AS review_count
        FROM listings l
        JOIN categories c   ON c.id  = l.category_id
        JOIN locations  loc ON loc.id = l.location_id
        WHERE l.status = 'approved' AND l.booking_enabled = 1
          AND l.id NOT IN ($__featIds)
        ORDER BY l.views DESC
        LIMIT 6
    ")->fetchAll();
} catch (Exception $e) { $bookables = []; }

// Special offers (approved + active + not expired)
$offers = [];
try {
    $offers = db()->query("
        SELECT o.*, l.title AS biz_title, l.slug AS biz_slug,
               c.name_en AS cat_en, c.name_fr AS cat_fr, c.icon AS cat_icon,
               l.whatsapp
        FROM offers o
        JOIN listings l ON l.id = o.listing_id AND l.status = 'approved'
        JOIN categories c ON c.id = l.category_id
        WHERE o.status = 'active'
          AND (o.expires_at IS NULL OR o.expires_at > NOW())
          AND o.starts_at <= NOW()
        ORDER BY o.created_at DESC
        LIMIT 6
    ")->fetchAll();
} catch (Exception $e) { $offers = []; }

// Upcoming events (approved + future)
$events = [];
try {
    $events = db()->query("
        SELECT e.*, loc.name_en AS loc_en, loc.name_fr AS loc_fr
        FROM events e
        LEFT JOIN locations loc ON loc.id = e.location_id
        WHERE e.status = 'approved' AND e.starts_at > NOW()
        ORDER BY e.starts_at ASC
        LIMIT 4
    ")->fetchAll();
} catch (Exception $e) { $events = []; }

// Recent approved reviews (authentic only)
$reviews = [];
try {
    $reviews = db()->query("
        SELECT r.*, l.title AS listing_title, l.slug AS listing_slug, c.icon AS cat_icon
        FROM reviews r
        JOIN listings l ON l.id = r.listing_id
        JOIN categories c ON c.id = l.category_id
        WHERE r.status = 'approved'
        ORDER BY r.created_at DESC
        LIMIT 6
    ")->fetchAll();
} catch (Exception $e) { $reviews = []; }

// City listing counts
$cityCounts = [];
try {
    $cc = db()->query("
        SELECT loc.id, loc.name_en, loc.slug,
               COUNT(l.id) AS cnt, SUM(l.featured) AS featured_cnt
        FROM locations loc
        LEFT JOIN listings l ON l.location_id = loc.id AND l.status = 'approved'
        GROUP BY loc.id ORDER BY cnt DESC LIMIT 8
    ")->fetchAll();
    foreach ($cc as $row) $cityCounts[$row['id']] = $row;
} catch (Exception $e) {}

$pageTitle = t("237Biz — Cameroon's Business Hub", "237Biz — Le Hub des Entreprises du Cameroun");
$pageDesc  = t(
    "Discover, connect and grow with Cameroon's Business Hub. Find local businesses, book services, or earn as a Affiliate.",
    "Découvrez, connectez et grandissez avec le Hub des Entreprises du Cameroun."
);

// ── Structured data (JSON-LD) ─────────────────────────────────────────────────
$jsonLd = [
    '@context' => 'https://schema.org',
    '@graph'   => [
        [
            '@type'  => 'WebSite',
            '@id'    => SITE_URL . '/#website',
            'url'    => SITE_URL . '/',
            'name'   => '237Biz',
            'description' => 'Cameroon\'s Business Hub — discover, connect and grow.',
            'inLanguage'  => ['en-CM', 'fr-CM'],
            'potentialAction' => [
                '@type'       => 'SearchAction',
                'target'      => ['@type' => 'EntryPoint', 'urlTemplate' => SITE_URL . '/listings?q={search_term_string}'],
                'query-input' => 'required name=search_term_string',
            ],
        ],
        [
            '@type'     => 'Organization',
            '@id'       => SITE_URL . '/#organization',
            'name'      => '237Biz',
            'url'       => SITE_URL . '/',
            'logo'      => ['@type' => 'ImageObject', 'url' => SITE_URL . '/assets/images/logo.png'],
            'sameAs'    => [],
            'areaServed' => ['@type' => 'Country', 'name' => 'Cameroon'],
        ],
    ],
];
$extraHead = '<script type="application/ld+json">' . json_encode($jsonLd, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . '</script>';

require_once __DIR__ . '/includes/header.php';
?>

<style>
/* ═══════════════════════════════════════════════
   HOMEPAGE STYLES
═══════════════════════════════════════════════ */

/* ── Hero ── */
.hero {
  position: relative; overflow: hidden;
  background: linear-gradient(160deg, #05280F 0%, #081C10 55%, #0e2a18 100%);
  padding: 96px 0 80px;
  text-align: center;
}
.hero::before {
  content: ''; position: absolute; inset: 0;
  background: radial-gradient(ellipse 80% 60% at 50% 0%, rgba(0,168,120,0.12), transparent);
  pointer-events: none;
}
.hero-label {
  display: inline-flex; align-items: center; gap: 7px;
  background: rgba(252,209,22,0.1); border: 1px solid rgba(252,209,22,0.25);
  border-radius: 99px; padding: 5px 16px; font-size: 12.5px; font-weight: 700;
  color: #fcd116; margin-bottom: 22px; letter-spacing: .03em;
}
.hero h1 {
  font-family: 'Fraunces', serif; font-weight: 900;
  font-size: clamp(2rem, 6vw, 3.8rem); color: #fff;
  line-height: 1.1; margin-bottom: 14px;
}
.hero-tagline {
  font-size: clamp(0.95rem, 2vw, 1.2rem); color: rgba(255,255,255,0.6);
  margin-bottom: 36px; letter-spacing: .02em;
}
.hero-tagline span { color: #00A878; font-weight: 600; }

/* Search bar */
.hero-search {
  display: flex; max-width: 720px; margin: 0 auto 32px;
  background: rgba(255,255,255,0.06); border: 1.5px solid rgba(255,255,255,0.12);
  border-radius: 14px; overflow: hidden; backdrop-filter: blur(8px);
  transition: border-color .2s;
}
.hero-search:focus-within { border-color: rgba(0,168,120,0.5); }
.hero-search input, .hero-search select {
  background: none; border: none; color: #fff; font-family: inherit;
  font-size: 15px; padding: 16px 18px; flex: 1; min-width: 0; outline: none;
}
.hero-search input::placeholder { color: rgba(255,255,255,0.4); }
.hero-search select option { background: #0e2a18; color: #fff; }
.hero-search .search-div { width: 1px; background: rgba(255,255,255,0.1); margin: 12px 0; flex-shrink: 0; }
.hero-search button {
  padding: 0 28px; background: #00A878; color: #fff; border: none;
  font-size: 15px; font-weight: 700; cursor: pointer; font-family: inherit;
  transition: background .2s; white-space: nowrap; flex-shrink: 0;
}
.hero-search button:hover { background: #008f67; }

/* Hero CTA buttons */
.hero-actions { display: flex; gap: 12px; justify-content: center; flex-wrap: wrap; margin-top: 8px; }
.hero-action {
  padding: 13px 28px; border-radius: 10px; font-size: 14.5px; font-weight: 700;
  text-decoration: none; transition: all .2s; white-space: nowrap;
}
.hero-action.secondary {
  border: 2px solid rgba(255,255,255,0.22); color: rgba(255,255,255,0.88);
  background: rgba(255,255,255,0.05);
}
.hero-action.secondary:hover { border-color: rgba(255,255,255,0.5); color: #fff; background: rgba(255,255,255,0.1); }
.hero-action.primary { background: #fcd116; color: #0A1A0F; border: 2px solid #fcd116; }
.hero-action.primary:hover { background: #ffe44d; border-color: #ffe44d; }

/* ── Growth section columns ── */
.growth-cols { display: grid; grid-template-columns: repeat(3, 1fr); gap: 20px; margin-bottom: 40px; }
.growth-col {
  background: rgba(255,255,255,0.03); border: 1px solid rgba(255,255,255,0.08);
  border-radius: 18px; padding: 32px 26px; display: flex; flex-direction: column; gap: 12px;
}
.growth-col:hover { border-color: rgba(0,168,120,0.3); background: rgba(0,168,120,0.04); transition: all .2s; }
.growth-col-icon { font-size: 2.2rem; line-height: 1; }
.growth-col-title { font-family: 'Fraunces', serif; font-size: 1.1rem; font-weight: 900; color: #fff; }
.growth-col-desc { font-size: 13.5px; color: rgba(255,255,255,0.58); line-height: 1.65; flex: 1; }
.growth-col-tags { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 4px; }
.growth-col-tag {
  background: rgba(0,168,120,0.1); border: 1px solid rgba(0,168,120,0.2);
  color: #00A878; border-radius: 99px; font-size: 11.5px; font-weight: 700; padding: 3px 10px;
}

/* ── Sections ── */
.hp-section { padding: 72px 0; }
.hp-section + .hp-section { border-top: 1px solid rgba(255,255,255,0.05); }
.section-header { text-align: center; margin-bottom: 40px; }
.section-label {
  display: inline-block; background: rgba(0,168,120,0.1); color: #00A878;
  border: 1px solid rgba(0,168,120,0.25); border-radius: 99px;
  padding: 4px 14px; font-size: 12px; font-weight: 700; margin-bottom: 12px;
  text-transform: uppercase; letter-spacing: .06em;
}
.section-title {
  font-family: 'Fraunces', serif; font-weight: 900;
  font-size: clamp(1.5rem, 3vw, 2.2rem); color: #fff; margin-bottom: 10px;
}
.section-sub { color: rgba(255,255,255,0.55); font-size: 15px; max-width: 520px; margin: 0 auto; }

/* View all link */
.view-all {
  display: inline-flex; align-items: center; gap: 6px;
  font-size: 13.5px; font-weight: 700; color: #00A878; text-decoration: none;
  padding: 8px 18px; border: 1.5px solid rgba(0,168,120,0.35); border-radius: 8px;
  transition: all .2s;
}
.view-all:hover { background: rgba(0,168,120,0.08); border-color: rgba(0,168,120,0.6); }

/* ── Business cards ── */
.biz-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(280px, 1fr)); gap: 16px; }
.biz-card {
  background: rgba(255,255,255,0.02); border: 1px solid rgba(255,255,255,0.08);
  border-radius: 16px; overflow: hidden; transition: all .2s; display: flex; flex-direction: column;
}
.biz-card:hover { border-color: rgba(0,168,120,0.3); transform: translateY(-2px); box-shadow: 0 8px 32px rgba(0,0,0,0.3); }
.biz-card-img {
  width: 100%; aspect-ratio: 16/9; object-fit: cover; background: #0a2015;
  display: flex; align-items: center; justify-content: center; font-size: 2.5rem;
}
.biz-card-img img { width: 100%; height: 100%; object-fit: cover; }
.biz-card-body { padding: 16px 18px; flex: 1; display: flex; flex-direction: column; gap: 6px; }
.biz-card-name { font-size: 15px; font-weight: 700; color: #fff; }
.biz-card-meta { display: flex; align-items: center; gap: 6px; flex-wrap: wrap; font-size: 12.5px; color: rgba(255,255,255,0.5); }
.biz-badge { display: inline-flex; align-items: center; gap: 3px; padding: 2px 8px; border-radius: 99px; font-size: 11.5px; font-weight: 700; }
.badge-featured { background: rgba(252,209,22,0.12); color: #fcd116; border: 1px solid rgba(252,209,22,0.2); }
.badge-verified { background: rgba(0,168,120,0.12); color: #00A878; border: 1px solid rgba(0,168,120,0.2); }
.biz-rating { display: flex; align-items: center; gap: 4px; font-size: 12.5px; color: #fcd116; }
.biz-card-actions { display: flex; gap: 8px; margin-top: auto; padding-top: 10px; }
.biz-btn {
  flex: 1; padding: 8px 10px; border-radius: 8px; font-size: 12.5px; font-weight: 600;
  text-align: center; text-decoration: none; transition: all .15s; cursor: pointer; border: none; font-family: inherit;
}
.biz-btn-wa   { background: rgba(37,211,102,0.12); color: #25d366; border: 1px solid rgba(37,211,102,0.2); }
.biz-btn-wa:hover { background: rgba(37,211,102,0.22); }
.biz-btn-tel  { background: rgba(138,180,248,0.1); color: #8ab4f8; border: 1px solid rgba(138,180,248,0.2); }
.biz-btn-tel:hover { background: rgba(138,180,248,0.2); }
.biz-btn-view { background: rgba(0,168,120,0.12); color: #00A878; border: 1px solid rgba(0,168,120,0.2); }
.biz-btn-view:hover { background: rgba(0,168,120,0.22); }
.biz-btn-book { background: rgba(252,209,22,0.12); color: #fcd116; border: 1px solid rgba(252,209,22,0.2); }
.biz-btn-book:hover { background: rgba(252,209,22,0.22); }

/* ── Categories ── */
.cat-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(130px, 1fr)); gap: 12px; }
.cat-card {
  background: rgba(255,255,255,0.03); border: 1px solid rgba(255,255,255,0.08);
  border-radius: 14px; padding: 20px 14px; text-align: center; text-decoration: none;
  transition: all .2s; display: flex; flex-direction: column; align-items: center; gap: 8px;
}
.cat-card:hover { background: rgba(0,168,120,0.08); border-color: rgba(0,168,120,0.3); transform: translateY(-2px); }
.cat-card .ci { font-size: 1.8rem; }
.cat-card .cn { font-size: 13px; font-weight: 600; color: rgba(255,255,255,0.8); }
.cat-card .cc { font-size: 11.5px; color: rgba(255,255,255,0.4); }

/* ── Offer cards ── */
.offer-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(270px, 1fr)); gap: 16px; }
.offer-card {
  background: rgba(255,255,255,0.02); border: 1px solid rgba(255,255,255,0.08);
  border-radius: 16px; overflow: hidden; transition: all .2s; display: flex; flex-direction: column;
}
.offer-card:hover { border-color: rgba(252,209,22,0.3); transform: translateY(-2px); }
.offer-badge {
  background: linear-gradient(135deg, rgba(252,209,22,0.15), rgba(252,209,22,0.05));
  border-bottom: 1px solid rgba(252,209,22,0.15); padding: 10px 16px;
  display: flex; align-items: center; gap: 8px;
}
.offer-tag {
  background: #fcd116; color: #0A1A0F; border-radius: 6px; padding: 3px 10px;
  font-size: 12px; font-weight: 800; white-space: nowrap;
}
.offer-biz { font-size: 12px; color: rgba(255,255,255,0.6); }
.offer-body { padding: 16px; flex: 1; display: flex; flex-direction: column; gap: 8px; }
.offer-title { font-size: 15px; font-weight: 700; color: #fff; }
.offer-desc { font-size: 12.5px; color: rgba(255,255,255,0.55); line-height: 1.5; }
.offer-expiry { font-size: 11.5px; color: rgba(255,165,0,0.8); margin-top: auto; }
.offer-actions { display: flex; gap: 8px; padding: 0 16px 16px; }

/* ── Event cards ── */
.event-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(260px, 1fr)); gap: 14px; }
.event-card {
  background: rgba(255,255,255,0.02); border: 1px solid rgba(255,255,255,0.08);
  border-radius: 16px; overflow: hidden; transition: all .2s; display: flex; flex-direction: column;
  text-decoration: none;
}
.event-card:hover { border-color: rgba(0,168,120,0.3); transform: translateY(-2px); }
.event-date-band {
  background: linear-gradient(135deg, rgba(0,168,120,0.2), rgba(0,168,120,0.05));
  border-bottom: 1px solid rgba(0,168,120,0.15); padding: 12px 16px;
  display: flex; align-items: center; gap: 12px;
}
.event-day { text-align: center; }
.event-day .num { font-family: 'Fraunces', serif; font-size: 1.8rem; font-weight: 900; color: #00A878; line-height: 1; }
.event-day .mon { font-size: 11px; color: rgba(255,255,255,0.5); text-transform: uppercase; letter-spacing: .08em; }
.event-meta-row { display: flex; flex-direction: column; gap: 3px; }
.event-time { font-size: 12px; color: rgba(255,255,255,0.6); }
.event-loc  { font-size: 12px; color: rgba(255,255,255,0.5); }
.event-body { padding: 14px 16px; flex: 1; display: flex; flex-direction: column; gap: 6px; }
.event-title { font-size: 14.5px; font-weight: 700; color: #fff; }
.event-type { font-size: 11.5px; color: #00A878; font-weight: 600; }
.event-free { display: inline-block; background: rgba(0,168,120,0.12); color: #00A878;
  border: 1px solid rgba(0,168,120,0.25); border-radius: 6px; padding: 2px 8px; font-size: 11px; font-weight: 700; }
.event-paid { display: inline-block; background: rgba(252,209,22,0.1); color: #fcd116;
  border: 1px solid rgba(252,209,22,0.2); border-radius: 6px; padding: 2px 8px; font-size: 11px; font-weight: 700; }

/* ── Review cards ── */
.review-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(280px, 1fr)); gap: 14px; }
.review-card {
  background: rgba(255,255,255,0.02); border: 1px solid rgba(255,255,255,0.08);
  border-radius: 14px; padding: 20px 22px; display: flex; flex-direction: column; gap: 10px;
}
.review-stars { color: #fcd116; font-size: 13px; letter-spacing: 1px; }
.review-text  { font-size: 13.5px; color: rgba(255,255,255,0.75); line-height: 1.65; font-style: italic; }
.review-author { font-weight: 600; color: #fff; }
.review-biz    { color: var(--muted); font-size: 12px; }

/* ── Business owner section ── */
.owner-section { background: linear-gradient(135deg, rgba(8,28,16,0.9), rgba(14,46,24,0.9)); }
.owner-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 60px; align-items: center; }
.benefit-list { list-style: none; padding: 0; margin: 20px 0 28px; display: flex; flex-direction: column; gap: 10px; }
.benefit-list li { display: flex; align-items: flex-start; gap: 10px; font-size: 14px; color: rgba(255,255,255,0.78); line-height: 1.5; }
.benefit-list li span { color: #00A878; font-size: 1.1rem; flex-shrink: 0; margin-top: 1px; }

/* ── Partner section ── */
.partner-split { display: grid; grid-template-columns: 1fr 1fr; gap: 20px; }
.partner-card {
  border-radius: 18px; padding: 36px 32px; display: flex; flex-direction: column; gap: 0;
}
.partner-card.agent   { background: linear-gradient(135deg, rgba(61,111,191,0.15), rgba(61,111,191,0.05)); border: 1px solid rgba(138,180,248,0.2); }
.partner-card.creator { background: linear-gradient(135deg, rgba(155,79,173,0.15), rgba(155,79,173,0.05)); border: 1px solid rgba(224,123,224,0.2); }
.partner-card h3 { font-family: 'Fraunces', serif; font-weight: 900; font-size: 1.35rem; margin: 10px 0 6px; }
.partner-card p  { font-size: 13.5px; color: rgba(255,255,255,0.6); margin-bottom: 18px; line-height: 1.6; }
.journey-mini { display: flex; align-items: center; gap: 6px; flex-wrap: wrap; margin-bottom: 22px; }
.journey-mini-step  { font-size: 12px; font-weight: 600; color: rgba(255,255,255,0.7); }
.journey-mini-arrow { font-size: 10px; color: rgba(255,255,255,0.25); }

/* ── Mobile bottom nav ── */
.mobile-bottom-nav {
  display: none;
  position: fixed; bottom: 0; left: 0; right: 0; z-index: 800;
  background: rgba(8,28,16,0.98); backdrop-filter: blur(12px);
  border-top: 1px solid rgba(255,255,255,0.08);
  padding: 8px 0 calc(8px + env(safe-area-inset-bottom, 0px));
}
.mobile-nav-inner { display: flex; justify-content: space-around; align-items: center; }
.mobile-nav-item {
  display: flex; flex-direction: column; align-items: center; gap: 4px;
  text-decoration: none; padding: 6px 12px; border-radius: 10px;
  transition: background .15s; min-width: 56px;
}
.mobile-nav-item.active { background: rgba(0,168,120,0.15); }
.mobile-nav-icon { font-size: 1.35rem; line-height: 1; }
.mobile-nav-label { font-size: 10.5px; font-weight: 600; color: rgba(255,255,255,0.5); letter-spacing: .02em; }
.mobile-nav-item.active .mobile-nav-label { color: #00A878; }

/* ── Responsive ── */
@media (max-width: 900px) {
  .growth-cols { grid-template-columns: 1fr !important; }
  .owner-grid  { grid-template-columns: 1fr !important; }
  .partner-split { grid-template-columns: 1fr !important; }
}
@media (max-width: 600px) {
  .hero { padding: 80px 0 44px; }
  .hero-search { flex-direction: column; border-radius: 12px; }
  .hero-search .search-div { width: 100%; height: 1px; margin: 0 16px; }
  .hero-search button { padding: 14px; }
  .hero-actions { flex-direction: column; align-items: stretch; padding: 0 8px; }
  .mobile-bottom-nav { display: block; }
  /* Add bottom padding on mobile so content isn't hidden by bottom nav */
  body { padding-bottom: 72px; }
}
</style>
<script>
/* 237Biz homepage click tracker — fires against /api/track (no PII) */
(function(){
  function track(type, id, subtype, ctx) {
    try {
      fetch('/api/track', {
        method:'POST', keepalive:true,
        headers:{'Content-Type':'application/json'},
        body:JSON.stringify({entity_type:type, entity_id:id, page_context:ctx||'homepage', event_subtype:subtype})
      });
    } catch(e){}
  }
  document.addEventListener('click', function(e){
    var el = e.target.closest('[data-track]');
    if (!el) return;
    var d = el.dataset;
    track(d.trackType||'listing', parseInt(d.trackId)||0, d.track, 'homepage');
  });
  /* Homepage subscribe form submission */
  var f = document.getElementById('hp-notify-form');
  if (f) f.addEventListener('submit', function(){
    track('listing', 0, 'offer_click', 'homepage_subscribe');
  });
})();
</script>

<!-- ══ HERO ══════════════════════════════════════════════ -->
<section class="hero">
  <div class="container">
    <div class="hero-label">
      🇨🇲 <?= t('Cameroon\'s Business Hub', 'Le Hub des Entreprises du Cameroun') ?>
    </div>
    <h1><?= t('Discover Trusted Businesses in Cameroon — Or Grow Your Own.', 'Découvrez des Entreprises de Confiance au Cameroun — Ou Développez la Vôtre.') ?></h1>
    <p class="hero-tagline">
      <?= t('Douala, Yaoundé and beyond — find local services, book appointments, or list your business free.', 'Douala, Yaoundé et partout — trouvez des services locaux, réservez ou listez votre entreprise gratuitement.') ?>
    </p>

    <!-- Search: keyword + city -->
    <form action="<?= SITE_URL ?>/listings" method="GET" class="hero-search">
      <input type="text" name="q"
             placeholder="<?= e(t('Plumber, restaurant, lawyer…', 'Plombier, restaurant, avocat…')) ?>"
             value="<?= e($_GET['q'] ?? '') ?>" autocomplete="off">
      <div class="search-div"></div>
      <select name="location">
        <option value=""><?= t('All Cities', 'Toutes les villes') ?></option>
        <?php foreach ($locs as $loc): ?>
        <option value="<?= e($loc['slug']) ?>" <?= ($_GET['location'] ?? '') === $loc['slug'] ? 'selected' : '' ?>>
          📍 <?= e($isFr ? ($loc['name_fr'] ?? $loc['name_en']) : $loc['name_en']) ?>
        </option>
        <?php endforeach; ?>
      </select>
      <button type="submit">🔍 <?= t('Search', 'Rechercher') ?></button>
    </form>

    <div class="hero-actions">
      <a href="<?= SITE_URL ?>/listings" class="hero-action secondary">🏪 <?= t('Search Businesses', 'Rechercher des Entreprises') ?></a>
      <a href="<?= SITE_URL ?>/join" class="hero-action primary">🚀 <?= t('List &amp; Grow Your Business — Free', 'Listez &amp; Développez Votre Entreprise — Gratuit') ?></a>
    </div>
  </div>
</section>

<!-- ══ BROWSE CATEGORIES ══════════════════════════════════ -->
<?php if ($cats): ?>
<section class="hp-section">
  <div class="container">
    <div class="section-header">
      <div class="section-label">📂 <?= t('Categories', 'Catégories') ?></div>
      <h2 class="section-title"><?= t('Browse by Category', 'Parcourir par Catégorie') ?></h2>
      <p class="section-sub"><?= t('From restaurants to tech services — find every type of business in Cameroon.', 'Des restaurants aux services tech — trouvez chaque type d\'entreprise au Cameroun.') ?></p>
    </div>
    <div class="cat-grid">
      <?php foreach ($cats as $cat):
        $slug    = $cat['slug'] ?? strtolower(preg_replace('/[^a-z0-9]/i', '-', $cat['name_en']));
        $catName = $isFr ? $cat['name_fr'] : $cat['name_en'];
      ?>
      <a href="<?= SITE_URL ?>/category/<?= e($slug) ?>" class="cat-card">
        <div class="ci"><?= $cat['icon'] ?></div>
        <div class="cn"><?= e($catName) ?></div>
        <?php if ((int)$cat['listing_count'] > 0): ?>
        <div class="cc"><?= (int)$cat['listing_count'] ?> <?= t('businesses', 'entreprises') ?></div>
        <?php endif; ?>
      </a>
      <?php endforeach; ?>
    </div>
    <div style="text-align:center;margin-top:28px;">
      <a href="<?= SITE_URL ?>/listings" class="view-all"><?= t('View All Categories', 'Toutes les catégories') ?> →</a>
    </div>
  </div>
</section>
<?php endif; ?>

<!-- ══ APPOINTMENT BOOKING DISCOVERY ═════════════════════ -->
<?php if ($bookables): ?>
<section class="hp-section" style="background:rgba(252,209,22,0.02);border-top:1px solid rgba(252,209,22,0.08) !important;">
  <div class="container">
    <div class="section-header">
      <div class="section-label" style="background:rgba(252,209,22,0.1);color:#fcd116;border-color:rgba(252,209,22,0.25);">
        📅 <?= t('BOOK ONLINE', 'RÉSERVEZ EN LIGNE') ?>
      </div>
      <h2 class="section-title"><?= t('Book an Appointment', 'Prendre un Rendez-vous') ?></h2>
      <p class="section-sub"><?= t('Browse businesses that accept online bookings — confirm your appointment without a phone call.', 'Parcourez les entreprises qui acceptent les réservations en ligne — confirmez votre rendez-vous sans appel téléphonique.') ?></p>
    </div>
    <div class="biz-grid">
      <?php foreach ($bookables as $biz):
        $catName = $isFr ? $biz['cat_fr'] : $biz['cat_en'];
        $rating  = $biz['avg_rating'] ? round((float)$biz['avg_rating'], 1) : null;
        $stars   = $rating ? str_repeat('★', (int)round($rating)) . str_repeat('☆', 5 - (int)round($rating)) : null;
        $instant = !empty($biz['booking_instant']); // instant confirm vs request
      ?>
      <div class="biz-card">
        <div class="biz-card-img">
          <?php if (!empty($biz['logo'])): ?>
          <img src="<?= SITE_URL ?>/uploads/<?= e($biz['logo']) ?>" alt="<?= e($biz['title']) ?>" loading="lazy">
          <?php else: ?>
          <span><?= $biz['cat_icon'] ?></span>
          <?php endif; ?>
        </div>
        <div class="biz-card-body">
          <div style="display:flex;gap:5px;flex-wrap:wrap;">
            <?php if ($instant): ?>
            <span class="biz-badge" style="background:rgba(0,168,120,0.12);color:#00A878;border:1px solid rgba(0,168,120,0.2);">⚡ <?= t('Instant Confirm', 'Confirmation Immédiate') ?></span>
            <?php else: ?>
            <span class="biz-badge" style="background:rgba(255,255,255,0.06);color:rgba(255,255,255,0.6);border:1px solid rgba(255,255,255,0.1);">📩 <?= t('Request Appt.', 'Demande RDV') ?></span>
            <?php endif; ?>
          </div>
          <div class="biz-card-name"><?= e($biz['title']) ?></div>
          <div class="biz-card-meta">
            <span><?= $biz['cat_icon'] ?> <?= e($catName) ?></span>
            <span>·</span>
            <span>📍 <?= e($biz['loc_en']) ?></span>
          </div>
          <?php if ($rating): ?>
          <div class="biz-rating">
            <span><?= $stars ?></span>
            <span style="color:rgba(255,255,255,0.5);font-size:12px;"><?= $rating ?> (<?= (int)$biz['review_count'] ?>)</span>
          </div>
          <?php endif; ?>
          <div class="biz-card-actions">
            <a href="<?= SITE_URL ?>/booking?listing_id=<?= $biz['id'] ?>" class="biz-btn biz-btn-book"
               data-track="booking_click" data-track-type="listing" data-track-id="<?= $biz['id'] ?>">
              📅 <?= $instant ? t('Book Now', 'Réserver') : t('Request Appt.', 'Demander RDV') ?>
            </a>
            <a href="<?= SITE_URL ?>/listing/<?= e($biz['slug']) ?>" class="biz-btn biz-btn-view">👁 <?= t('View', 'Voir') ?></a>
          </div>
        </div>
      </div>
      <?php endforeach; ?>
    </div>
    <div style="text-align:center;margin-top:32px;">
      <a href="<?= SITE_URL ?>/listings?booking=1" class="view-all" style="color:#fcd116;border-color:rgba(252,209,22,0.3);">
        <?= t('View All Bookable Businesses', 'Voir toutes les entreprises réservables') ?> →
      </a>
    </div>
  </div>
</section>
<?php endif; ?>

<!-- ══ FEATURED BUSINESSES ════════════════════════════════ -->
<?php if ($featured): ?>
<section class="hp-section">
  <div class="container">
    <div class="section-header">
      <div class="section-label">⭐ <?= t('Featured', 'Vedettes') ?></div>
      <h2 class="section-title"><?= t('Featured Businesses', 'Entreprises Vedettes') ?></h2>
      <p class="section-sub"><?= t('Verified, trusted businesses standing out in their communities.', 'Entreprises vérifiées et de confiance qui se démarquent dans leurs communautés.') ?></p>
    </div>
    <div class="biz-grid">
      <?php foreach ($featured as $biz):
        $catName = $isFr ? $biz['cat_fr'] : $biz['cat_en'];
        $rating  = $biz['avg_rating'] ? round((float)$biz['avg_rating'], 1) : null;
        $stars   = $rating ? str_repeat('★', (int)round($rating)) . str_repeat('☆', 5 - (int)round($rating)) : null;
        $waNum   = preg_replace('/\D/', '', $biz['whatsapp'] ?? '');
        $waMsg   = rawurlencode(t('Hi, I found your business on 237Biz and would like to enquire about your services.', 'Bonjour, j\'ai trouvé votre entreprise sur 237Biz et je souhaite me renseigner.'));
      ?>
      <div class="biz-card">
        <div class="biz-card-img">
          <?php if (!empty($biz['logo'])): ?>
          <img src="<?= SITE_URL ?>/uploads/<?= e($biz['logo']) ?>" alt="<?= e($biz['title']) ?>" loading="lazy">
          <?php else: ?>
          <span><?= $biz['cat_icon'] ?></span>
          <?php endif; ?>
        </div>
        <div class="biz-card-body">
          <div style="display:flex;gap:5px;flex-wrap:wrap;">
            <?php if ($biz['premium_star'] ?? false): ?>
              <span style="background:rgba(252,209,22,0.12);color:#fcd116;border:1px solid rgba(252,209,22,0.3);border-radius:99px;font-size:0.65rem;font-weight:700;padding:2px 8px;letter-spacing:.04em;white-space:nowrap;">⭐ Premium</span>
            <?php elseif ($biz['featured']): ?>
              <span class="biz-badge badge-featured">⭐ <?= t('Featured', 'Vedette') ?></span>
            <?php endif; ?>
            <?php if ($biz['verified'] ?? false): ?><span class="biz-badge badge-verified">✅ <?= t('Verified', 'Vérifiée') ?></span><?php endif; ?>
          </div>
          <div class="biz-card-name"><?= e($biz['title']) ?></div>
          <div class="biz-card-meta">
            <span><?= $biz['cat_icon'] ?> <?= e($catName) ?></span>
            <span>·</span>
            <span>📍 <?= e($biz['loc_en']) ?></span>
          </div>
          <?php if ($rating): ?>
          <div class="biz-rating">
            <span><?= $stars ?></span>
            <span style="color:rgba(255,255,255,0.5);font-size:12px;"><?= $rating ?> (<?= (int)$biz['review_count'] ?>)</span>
          </div>
          <?php endif; ?>
          <div class="biz-card-actions">
            <?php if ($waNum): ?>
            <a href="https://wa.me/<?= $waNum ?>?text=<?= $waMsg ?>" target="_blank" class="biz-btn biz-btn-wa"
               data-track="whatsapp_click" data-track-type="listing" data-track-id="<?= $biz['id'] ?>">💬 WhatsApp</a>
            <?php endif; ?>
            <?php if (!empty($biz['phone'])): ?>
            <a href="tel:<?= e($biz['phone']) ?>" class="biz-btn biz-btn-tel">📞 <?= t('Call', 'Appel') ?></a>
            <?php endif; ?>
            <a href="<?= SITE_URL ?>/listing/<?= e($biz['slug']) ?>" class="biz-btn biz-btn-view">👁 <?= t('View', 'Voir') ?></a>
          </div>
        </div>
      </div>
      <?php endforeach; ?>
    </div>
    <div style="text-align:center;margin-top:32px;">
      <a href="<?= SITE_URL ?>/listings?sort=featured" class="view-all">
        <?= t('View All Featured Businesses', 'Voir toutes les entreprises vedettes') ?> →
      </a>
    </div>
  </div>
</section>
<?php endif; ?>

<!-- ══ GROWTH VALUE SECTION ═══════════════════════════════ -->
<section class="hp-section" style="background:rgba(0,168,120,0.02);border-top:1px solid rgba(0,168,120,0.1) !important;">
  <div class="container">
    <div class="section-header">
      <div class="section-label">💡 <?= t('MORE THAN A DIRECTORY', 'BIEN PLUS QU\'UN ANNUAIRE') ?></div>
      <h2 class="section-title"><?= t('Everything You Need to Win Customers Online', 'Tout ce qu\'il Faut pour Gagner des Clients en Ligne') ?></h2>
      <p class="section-sub"><?= t('A free listing is just the start. 237Biz gives your business the tools to get found, get customers, and get online.', 'Un listing gratuit n\'est que le début. 237Biz offre à votre entreprise les outils pour être trouvée, attirer des clients et être visible en ligne.') ?></p>
    </div>

    <div class="growth-cols">
      <!-- Get Found -->
      <div class="growth-col">
        <div class="growth-col-icon">🔍</div>
        <div class="growth-col-title"><?= t('Get Found', 'Soyez Trouvé') ?></div>
        <div class="growth-col-desc">
          <?= t('Your business appears in search results the moment you list it. Customers in Douala, Yaoundé and beyond find you by name, category or location.', 'Votre entreprise apparaît dans les résultats de recherche dès que vous la listez. Les clients à Douala, Yaoundé et au-delà vous trouvent par nom, catégorie ou lieu.') ?>
        </div>
        <div class="growth-col-tags">
          <span class="growth-col-tag"><?= t('Search visibility', 'Visibilité') ?></span>
          <span class="growth-col-tag"><?= t('Category listing', 'Catégorie') ?></span>
          <span class="growth-col-tag"><?= t('City pages', 'Pages villes') ?></span>
        </div>
      </div>

      <!-- Get Customers -->
      <div class="growth-col">
        <div class="growth-col-icon">💬</div>
        <div class="growth-col-title"><?= t('Get Customers', 'Obtenez des Clients') ?></div>
        <div class="growth-col-desc">
          <?= t('Customers contact you directly by WhatsApp, phone or online booking — no middleman. Collect reviews that build your reputation and drive repeat business.', 'Les clients vous contactent directement par WhatsApp, téléphone ou réservation en ligne — sans intermédiaire. Collectez des avis qui renforcent votre réputation.') ?>
        </div>
        <div class="growth-col-tags">
          <span class="growth-col-tag"><?= t('WhatsApp enquiries', 'WhatsApp') ?></span>
          <span class="growth-col-tag"><?= t('Online booking', 'Réservation') ?></span>
          <span class="growth-col-tag"><?= t('Verified reviews', 'Avis clients') ?></span>
        </div>
      </div>

      <!-- Get Online -->
      <div class="growth-col">
        <div class="growth-col-icon">🌐</div>
        <div class="growth-col-title"><?= t('Get Online', 'Soyez en Ligne') ?></div>
        <div class="growth-col-desc">
          <?= t('Your profile is a mini website — photos, services, opening hours, location map, and special offers. Update it any time from your phone.', 'Votre profil est un mini-site web — photos, services, horaires, carte et offres spéciales. Mettez-le à jour à tout moment depuis votre téléphone.') ?>
        </div>
        <div class="growth-col-tags">
          <span class="growth-col-tag"><?= t('Business profile', 'Profil') ?></span>
          <span class="growth-col-tag"><?= t('Special offers', 'Offres') ?></span>
          <span class="growth-col-tag"><?= t('Mobile-friendly', 'Mobile') ?></span>
        </div>
      </div>
    </div>

    <div style="text-align:center;">
      <a href="<?= SITE_URL ?>/join" class="hero-action primary" style="display:inline-flex;align-items:center;gap:8px;padding:14px 32px;border-radius:10px;font-size:15px;font-weight:700;background:#fcd116;color:#0A1A0F;border:none;text-decoration:none;">
        🚀 <?= t('List Your Business Free — Takes 2 Minutes', 'Listez Votre Entreprise Gratuitement — En 2 Minutes') ?>
      </a>
    </div>
  </div>
</section>

<!-- ══ GROW WITH 237BIZ BANNER ════════════════════════════ -->
<section style="background:linear-gradient(135deg,#06231a 0%,#0a2e1e 60%,#07190d 100%);border-top:1px solid rgba(0,168,120,0.15);border-bottom:1px solid rgba(0,168,120,0.1);padding:40px 20px;">
  <div class="container" style="max-width:860px;display:flex;flex-wrap:wrap;align-items:center;gap:24px;justify-content:space-between;">
    <div style="flex:1;min-width:260px;">
      <div style="font-size:11px;font-weight:800;text-transform:uppercase;letter-spacing:.1em;color:#00A878;margin-bottom:8px;">
        💰 <?= t('EARN WITH 237BIZ','GAGNEZ AVEC 237BIZ') ?>
      </div>
      <h3 style="font-family:'Fraunces',serif;font-weight:900;font-size:clamp(1.2rem,3vw,1.6rem);color:#fff;margin:0 0 6px;line-height:1.25;">
        <?= t('Grow with 237Biz','Grandissez avec 237Biz') ?>
      </h3>
      <p style="font-size:14px;color:rgba(255,255,255,0.55);margin:0;line-height:1.6;">
        <?= t('Create content or manage accounts. Earn commissions via MTN MoMo or Orange Money.','Créez du contenu ou gérez des comptes. Gagnez des commissions via MTN MoMo ou Orange Money.') ?>
      </p>
    </div>
    <div style="display:flex;gap:12px;flex-wrap:wrap;">
      <a href="<?= SITE_URL ?>/join?path=creator"
         style="display:inline-flex;align-items:center;gap:7px;padding:12px 22px;border-radius:10px;font-size:14px;font-weight:700;background:#e07be0;color:#fff;text-decoration:none;white-space:nowrap;transition:opacity .15s;"
         onmouseover="this.style.opacity='.85'" onmouseout="this.style.opacity='1'">
        🎬 <?= t('Become a Creator','Devenez Créateur') ?>
      </a>
      <a href="<?= SITE_URL ?>/join?path=growth_partner"
         style="display:inline-flex;align-items:center;gap:7px;padding:12px 22px;border-radius:10px;font-size:14px;font-weight:700;background:#00A878;color:#fff;text-decoration:none;white-space:nowrap;transition:opacity .15s;"
         onmouseover="this.style.opacity='.85'" onmouseout="this.style.opacity='1'">
        🤝 <?= t('Become a Growth Partner','Devenir Partenaire de Croissance') ?>
      </a>
    </div>
  </div>
</section>

<!-- ══ SPECIAL OFFERS & PROMOTIONS ═══════════════════════ -->
<?php if ($offers): ?>
<section class="hp-section" style="background:rgba(252,209,22,0.01);border-top:1px solid rgba(252,209,22,0.06) !important;">
  <div class="container">
    <div class="section-header">
      <div class="section-label" style="background:rgba(252,209,22,0.1);color:#fcd116;border-color:rgba(252,209,22,0.25);">
        🏷️ <?= t('OFFERS', 'OFFRES') ?>
      </div>
      <h2 class="section-title"><?= t('Special Offers & Promotions', 'Offres Spéciales & Promotions') ?></h2>
      <p class="section-sub"><?= t('Exclusive deals from local businesses — grab them before they expire.', 'Offres exclusives des entreprises locales — profitez-en avant expiration.') ?></p>
    </div>
    <div class="offer-grid">
      <?php foreach ($offers as $offer):
        $title  = ($isFr && $offer['title_fr']) ? $offer['title_fr'] : $offer['title'];
        $desc   = ($isFr && $offer['description_fr']) ? $offer['description_fr'] : ($offer['description'] ?? '');
        $waNum  = preg_replace('/\D/', '', $offer['whatsapp'] ?? '');
        $waMsg  = rawurlencode(t('Hi, I saw your offer on 237Biz and would like to know more.', 'Bonjour, j\'ai vu votre offre sur 237Biz et je voudrais en savoir plus.'));
        // Format discount label
        $discountLabel = '';
        if ($offer['offer_type'] === 'percent_off' && $offer['discount_value']) {
            $discountLabel = (int)$offer['discount_value'] . '% ' . t('OFF', 'RÉDUC.');
        } elseif ($offer['offer_type'] === 'fixed_off' && $offer['discount_value']) {
            $discountLabel = number_format((float)$offer['discount_value']) . ' XAF ' . t('OFF', 'RÉDUC.');
        } elseif ($offer['offer_type'] === 'bogo') {
            $discountLabel = t('Buy 1 Get 1', '1 Acheté = 1 Offert');
        } elseif ($offer['offer_type'] === 'free_item') {
            $discountLabel = t('Free Item', 'Article Offert');
        } else {
            $discountLabel = t('Special Deal', 'Offre Spéciale');
        }
      ?>
      <div class="offer-card">
        <div class="offer-badge">
          <span class="offer-tag"><?= e($discountLabel) ?></span>
          <span class="offer-biz"><?= $offer['cat_icon'] ?> <?= e($offer['biz_title']) ?></span>
        </div>
        <div class="offer-body">
          <div class="offer-title"><?= e($title) ?></div>
          <?php if ($desc): ?>
          <div class="offer-desc"><?= e(mb_substr($desc, 0, 120)) ?><?= mb_strlen($desc) > 120 ? '…' : '' ?></div>
          <?php endif; ?>
          <?php if ($offer['expires_at']): ?>
          <div class="offer-expiry">⏳ <?= t('Expires', 'Expire le') ?> <?= date('d M Y', strtotime($offer['expires_at'])) ?></div>
          <?php endif; ?>
        </div>
        <div class="offer-actions">
          <?php if ($waNum): ?>
          <a href="https://wa.me/<?= $waNum ?>?text=<?= $waMsg ?>" target="_blank" class="biz-btn biz-btn-wa" style="flex:1;padding:9px 10px;"
             data-track="offer_click" data-track-type="offer" data-track-id="<?= $offer['id'] ?>">💬 <?= t('Enquire', 'Renseignements') ?></a>
          <?php endif; ?>
          <a href="<?= SITE_URL ?>/listing/<?= e($offer['biz_slug']) ?>" class="biz-btn biz-btn-view" style="flex:1;padding:9px 10px;">👁 <?= t('View Business', 'Voir l\'entreprise') ?></a>
        </div>
      </div>
      <?php endforeach; ?>
    </div>
    <div style="text-align:center;margin-top:32px;">
      <a href="<?= SITE_URL ?>/offers" class="view-all" style="color:#fcd116;border-color:rgba(252,209,22,0.3);">
        <?= t('View All Offers', 'Voir toutes les offres') ?> →
      </a>
    </div>
  </div>
</section>
<?php endif; ?>

<!-- ══ UPCOMING EVENTS ════════════════════════════════════ -->
<?php if ($events): ?>
<section class="hp-section" style="background:rgba(255,255,255,0.01);">
  <div class="container">
    <div class="section-header">
      <div class="section-label">🎉 <?= t('EVENTS', 'ÉVÉNEMENTS') ?></div>
      <h2 class="section-title"><?= t('Upcoming Events', 'Événements à Venir') ?></h2>
      <p class="section-sub"><?= t('Workshops, networking, exhibitions and more — happening across Cameroon.', 'Ateliers, réseautage, expositions et plus — partout au Cameroun.') ?></p>
    </div>
    <div class="event-grid">
      <?php foreach ($events as $ev):
        $evTitle = ($isFr && !empty($ev['title_fr'])) ? $ev['title_fr'] : $ev['title'];
        $evDesc  = ($isFr && !empty($ev['description_fr'])) ? $ev['description_fr'] : ($ev['description'] ?? '');
        $dt      = new DateTime($ev['starts_at']);
        $locName = $ev['loc_en'] ?? '';
        $typeMap = [
          'workshop' => t('Workshop','Atelier'),
          'networking' => t('Networking','Réseautage'),
          'exhibition' => t('Exhibition','Exposition'),
          'conference' => t('Conference','Conférence'),
          'social' => t('Social','Social'),
          'other' => t('Event','Événement'),
        ];
        $typeLabel = $typeMap[$ev['event_type'] ?? 'other'] ?? t('Event','Événement');
      ?>
      <a href="<?= SITE_URL ?>/event/<?= e($ev['slug']) ?>" class="event-card"
         data-track="website_click" data-track-type="event" data-track-id="<?= $ev['id'] ?>">
        <div class="event-date-band">
          <div class="event-day">
            <div class="num"><?= $dt->format('d') ?></div>
            <?php
              $frMonths = ['','jan','fév','mar','avr','mai','juin','juil','aoû','sep','oct','nov','déc'];
              $monLabel = $isFr ? $frMonths[(int)$dt->format('n')] : $dt->format('M');
            ?>
            <div class="mon"><?= $monLabel ?></div>
          </div>
          <div class="event-meta-row">
            <div class="event-time">🕐 <?= $dt->format('H:i') ?></div>
            <?php if ($locName): ?><div class="event-loc">📍 <?= e($locName) ?></div><?php endif; ?>
          </div>
        </div>
        <div class="event-body">
          <div class="event-type"><?= $typeLabel ?></div>
          <div class="event-title"><?= e($evTitle) ?></div>
          <?php if ($evDesc): ?>
          <div style="font-size:12.5px;color:rgba(255,255,255,0.5);line-height:1.5;"><?= e(mb_substr($evDesc, 0, 100)) ?><?= mb_strlen($evDesc) > 100 ? '…' : '' ?></div>
          <?php endif; ?>
          <?php if ($ev['is_free']): ?>
          <span class="event-free"><?= t('FREE', 'GRATUIT') ?></span>
          <?php elseif ($ev['ticket_price']): ?>
          <span class="event-paid"><?= number_format((float)$ev['ticket_price']) ?> XAF</span>
          <?php endif; ?>
        </div>
      </a>
      <?php endforeach; ?>
    </div>
    <div style="text-align:center;margin-top:32px;">
      <a href="<?= SITE_URL ?>/events" class="view-all"><?= t('Explore All Events', 'Explorer tous les événements') ?> →</a>
    </div>
  </div>
</section>
<?php endif; ?>

<!-- ══ CUSTOMER REVIEWS ════════════════════════════════════ -->
<?php if (count($reviews) >= 3): ?>
<section class="hp-section" style="background:rgba(255,255,255,0.01);">
  <div class="container">
    <div class="section-header">
      <div class="section-label">⭐ <?= t('Reviews', 'Avis') ?></div>
      <h2 class="section-title"><?= t('What customers are saying', 'Ce que disent les clients') ?></h2>
      <p class="section-sub"><?= t('Authentic reviews from real customers across Cameroon.', 'Vrais avis de vrais clients à travers le Cameroun.') ?></p>
    </div>
    <div class="review-grid">
      <?php foreach (array_slice($reviews, 0, 6) as $rev): ?>
      <div class="review-card">
        <div class="review-stars">
          <?= str_repeat('★', (int)$rev['rating']) ?><?= str_repeat('☆', 5 - (int)$rev['rating']) ?>
        </div>
        <div class="review-text">
          "<?= e(mb_substr($rev['comment'] ?? '', 0, 160)) ?><?= mb_strlen($rev['comment'] ?? '') > 160 ? '…' : '' ?>"
        </div>
        <div class="review-meta" style="display:flex;align-items:center;gap:8px;font-size:12.5px;">
          <div>
            <div class="review-author"><?= e($rev['reviewer_name'] ?? 'Customer') ?></div>
            <a href="<?= SITE_URL ?>/listing/<?= e($rev['listing_slug']) ?>" class="review-biz" style="text-decoration:none;color:var(--muted);">
              <?= $rev['cat_icon'] ?> <?= e($rev['listing_title']) ?>
            </a>
          </div>
        </div>
      </div>
      <?php endforeach; ?>
    </div>
    <div style="text-align:center;margin-top:32px;">
      <a href="<?= SITE_URL ?>/reviews" class="view-all"><?= t('Explore All Reviews', 'Explorer tous les avis') ?> →</a>
    </div>
  </div>
</section>
<?php endif; ?>

<!-- ══ NOTIFICATION SUBSCRIPTION ═════════════════════════ -->
<section class="hp-section" style="background:rgba(0,168,120,0.04);border-top:1px solid rgba(0,168,120,0.12) !important;">
  <div class="container">
    <div style="max-width:560px;margin:0 auto;text-align:center">
      <div style="font-size:2rem;margin-bottom:0.75rem">🔔</div>
      <div class="section-label" style="margin-bottom:0.5rem"><?= t('STAY INFORMED', 'RESTEZ INFORMÉ') ?></div>
      <h2 class="section-title" style="margin-bottom:0.5rem">
        <?= t('Get offers &amp; events in your inbox', 'Recevez les offres et événements par e-mail') ?>
      </h2>
      <p class="section-sub" style="margin-bottom:1.75rem">
        <?= t('Subscribe to 237biz updates — special offers from local businesses and upcoming events near you. Free. Unsubscribe any time.', 'Abonnez-vous aux actualités 237biz — offres spéciales et événements à venir. Gratuit. Désabonnez-vous à tout moment.') ?>
      </p>
      <!-- Mini inline subscribe form -->
      <form method="POST" action="/notify-subscribe.php"
            style="display:flex;gap:0.6rem;flex-wrap:wrap;justify-content:center;margin-bottom:1rem"
            id="hp-notify-form">
        <?= csrfField() ?>
        <input type="hidden" name="lang"         value="<?= t('en', 'fr') ?>">
        <input type="hidden" name="source"       value="homepage">
        <input type="hidden" name="interests[]"  value="special_offers">
        <input type="hidden" name="interests[]"  value="events">
        <input type="email" name="email"
               placeholder="<?= t('Your email address', 'Votre adresse e-mail') ?>"
               required autocomplete="email" maxlength="254"
               style="flex:1;min-width:220px;max-width:300px;padding:0.75rem 1rem;background:rgba(255,255,255,0.1);border:1px solid rgba(255,255,255,0.25);border-radius:8px;color:#fff;font-size:0.9rem;">
        <button type="submit"
                style="padding:0.75rem 1.5rem;background:#00A878;color:#fff;border:none;border-radius:8px;cursor:pointer;font-weight:700;font-size:0.9rem;white-space:nowrap;">
          <?= t('Subscribe free →', 'S\'abonner →') ?>
        </button>
      </form>
      <p style="font-size:0.75rem;color:rgba(255,255,255,0.35)">
        <?= t('Or <a href="/notify-subscribe.php" style="color:rgba(255,255,255,0.45)">choose specific updates</a>',
               'Ou <a href="/notify-subscribe.php?lang=fr" style="color:rgba(255,255,255,0.45)">choisir les mises à jour</a>') ?>
      </p>
    </div>
  </div>
</section>

<!-- ══ BUSINESS OWNER CTA ═════════════════════════════════ -->
<section class="hp-section owner-section">
  <div class="container">
    <div class="owner-grid">
      <div>
        <div class="section-label" style="text-align:left;">🏪 <?= t('FOR BUSINESSES', 'POUR LES ENTREPRISES') ?></div>
        <h2 class="section-title" style="text-align:left;margin-top:10px;">
          <?= t('Ready to Grow Your Business?', 'Prêt à Développer Votre Entreprise ?') ?>
        </h2>
        <p style="color:rgba(255,255,255,0.6);font-size:15px;line-height:1.7;margin-bottom:4px;">
          <?= t('Join Cameroonian businesses connecting with customers through 237Biz.', 'Rejoignez les entreprises camerounaises qui connectent avec des clients via 237Biz.') ?>
        </p>
        <ul class="benefit-list">
          <?php foreach ([
            t('Get discovered by local customers', 'Soyez découvert par les clients locaux'),
            t('Manage your business profile 24/7', 'Gérez votre profil d\'entreprise 24h/24'),
            t('Collect verified customer reviews', 'Collectez des avis clients vérifiés'),
            t('Receive WhatsApp enquiries directly', 'Recevez des demandes WhatsApp directement'),
            t('Accept online appointment bookings', 'Acceptez les prises de rendez-vous en ligne'),
            t('Post promotions and announcements', 'Publiez des promotions et annonces'),
            t('Improve your online presence & SEO', 'Améliorez votre présence en ligne et SEO'),
          ] as $benefit): ?>
          <li><span>✓</span> <?= $benefit ?></li>
          <?php endforeach; ?>
        </ul>
        <div style="display:flex;gap:12px;flex-wrap:wrap;">
          <a href="<?= SITE_URL ?>/add-listing" class="view-all">+ <?= t('List Your Business', 'Lister mon Entreprise') ?></a>
          <a href="<?= SITE_URL ?>/dashboard" class="view-all" style="color:#fcd116;border-color:rgba(252,209,22,0.3);">📊 <?= t('Explore Business Tools', 'Explorer les Outils Business') ?></a>
        </div>
      </div>
      <div>
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px;">
          <?php foreach ([
            ['📊', t('Analytics Dashboard','Tableau Analytique'),   t('Track views, enquiries and bookings','Suivez vues, demandes et réservations')],
            ['📅', t('Appointment Booking','Prise de Rendez-vous'), t('Let customers book directly','Permettez aux clients de réserver')],
            ['📢', t('Announcements','Annonces'),                   t('Post offers and promotions','Publiez offres et promotions')],
            ['💬', t('WhatsApp Widget','Widget WhatsApp'),          t('Instant customer contact','Contact client instantané')],
            ['📱', t('QR Code','Code QR'),                         t('Print and share your listing','Imprimez et partagez votre annonce')],
            ['⭐', t('Reviews','Avis'),                            t('Build your reputation','Construisez votre réputation')],
          ] as [$icon, $name, $desc]): ?>
          <div style="background:rgba(255,255,255,0.03);border:1px solid rgba(255,255,255,0.08);border-radius:12px;padding:16px;">
            <div style="font-size:1.4rem;margin-bottom:6px;"><?= $icon ?></div>
            <div style="font-size:13px;font-weight:700;color:#fff;margin-bottom:3px;"><?= $name ?></div>
            <div style="font-size:12px;color:rgba(255,255,255,0.5);"><?= $desc ?></div>
          </div>
          <?php endforeach; ?>
        </div>
      </div>
    </div>
  </div>
</section>

<!-- ══ 237BIZ PARTNER NETWORK ══════════════════════════════ -->
<section class="hp-section" style="background:rgba(252,209,22,0.02);border-top:1px solid rgba(252,209,22,0.08) !important;">
  <div class="container">
    <div class="section-header">
      <div class="section-label" style="background:rgba(252,209,22,0.1);color:#fcd116;border-color:rgba(252,209,22,0.25);">
        🤝 <?= t('PARTNER PROGRAMME', 'PROGRAMME PARTENAIRES') ?>
      </div>
      <h2 class="section-title"><?= t('Earn by helping Cameroon businesses grow', 'Gagnez en aidant les entreprises camerounaises à grandir') ?></h2>
      <p class="section-sub"><?= t('Join as an Affiliate (10% commission), Content Creator (15% new, 10% renewal), or Growth Partner and earn commissions.', 'Rejoignez en tant qu\'Affilié, Créateur de Contenu ou Growth Partner et gagnez des commissions.') ?></p>
    </div>
    <div class="partner-split">
      <!-- Affiliates -->
      <div class="partner-card agent">
        <div style="font-size:2.5rem;margin-bottom:8px;">👔</div>
        <h3 style="color:#8ab4f8;"><?= t('Affiliates', 'Affiliés') ?></h3>
        <p><?= t('Actively approach local businesses, encourage them to join 237Biz and earn a commission for every featured listing you refer.', 'Approchez activement les entreprises locales et gagnez une commission pour chaque annonce vedette que vous référez.') ?></p>
        <div class="journey-mini">
          <?php foreach ([t('Find Businesses','Trouvez'), t('Refer','Référez'), t('They Join','Ils Rejoignent'), t('Earn','Gagnez')] as $i => $step): ?>
          <?php if ($i > 0): ?><span class="journey-mini-arrow">→</span><?php endif; ?>
          <span class="journey-mini-step"><?= $step ?></span>
          <?php endforeach; ?>
        </div>
        <div style="display:flex;gap:10px;flex-wrap:wrap;margin-top:auto;">
          <a href="<?= SITE_URL ?>/join?path=agent" style="padding:11px 22px;background:#8ab4f8;color:#0a1a2e;border-radius:9px;font-size:13.5px;font-weight:700;text-decoration:none;">
            <?= t('Become an Affiliate', 'Devenir Affilié') ?>
          </a>
          <a href="<?= SITE_URL ?>/login" style="padding:11px 22px;border:1.5px solid rgba(138,180,248,0.3);color:#8ab4f8;border-radius:9px;font-size:13.5px;font-weight:600;text-decoration:none;">
            <?= t('Affiliate Login', 'Connexion Affilié') ?>
          </a>
        </div>
      </div>
      <!-- Content Creators -->
      <div class="partner-card creator">
        <div style="font-size:2.5rem;margin-bottom:8px;">🎬</div>
        <h3 style="color:#e07be0;"><?= t('Content Creators', 'Créateurs de Contenu') ?></h3>
        <p><?= t('TikTok, Instagram, Facebook or YouTube creator? Share your referral link, create content about 237Biz, and earn rewards every time a business joins through you.', 'Créateur TikTok, Instagram, Facebook ou YouTube ? Partagez votre lien de parrainage et gagnez des récompenses.') ?></p>
        <div class="journey-mini">
          <?php foreach ([t('Create Content','Créez'), t('Share Link','Partagez'), t('Business Joins','Ils Rejoignent'), t('Earn Rewards','Gagnez')] as $i => $step): ?>
          <?php if ($i > 0): ?><span class="journey-mini-arrow">→</span><?php endif; ?>
          <span class="journey-mini-step"><?= $step ?></span>
          <?php endforeach; ?>
        </div>
        <div style="display:flex;gap:10px;flex-wrap:wrap;margin-top:auto;">
          <a href="<?= SITE_URL ?>/join?path=creator" style="padding:11px 22px;background:#e07be0;color:#0a1a2e;border-radius:9px;font-size:13.5px;font-weight:700;text-decoration:none;">
            <?= t('Become a Creator', 'Devenir Créateur') ?>
          </a>
          <a href="<?= SITE_URL ?>/login" style="padding:11px 22px;border:1.5px solid rgba(224,123,224,0.3);color:#e07be0;border-radius:9px;font-size:13.5px;font-weight:600;text-decoration:none;">
            <?= t('Creator Login', 'Connexion Créateur') ?>
          </a>
        </div>
      </div>
    </div>
    <div style="text-align:center;margin-top:28px;">
      <a href="<?= SITE_URL ?>/partners" class="view-all" style="color:#fcd116;border-color:rgba(252,209,22,0.3);">
        <?= t('Learn more about the Partner Programme', 'En savoir plus sur le Programme Partenaires') ?> →
      </a>
    </div>
  </div>
</section>

<!-- ══ WEBSITES WE BUILD ═══════════════════════════════════ -->
<section class="hp-section" style="background:rgba(255,255,255,0.01);border-top:1px solid rgba(255,255,255,0.06) !important;">
  <div class="container">
    <div class="section-header">
      <div class="section-label">🌐 <?= t('WEB DESIGN', 'CRÉATION DE SITES') ?></div>
      <h2 class="section-title"><?= t('Websites Built &amp; Managed by 237Biz', 'Sites web créés &amp; gérés par 237Biz') ?></h2>
      <p class="section-sub"><?= t('We don\'t just list businesses — we build their online presence. Here\'s some of our web work.', 'Nous ne listons pas seulement des entreprises — nous construisons leur présence en ligne.') ?></p>
    </div>
    <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(260px,1fr));gap:16px;margin-bottom:32px;">
      <?php
      $showcaseSites = [
        ['name'=>'The Tahirih Effect','url'=>'https://thetahiriheffect.com','icon'=>'🎯','bg'=>'#1a1f3a','color'=>'#e85d04',
         'tag'=>t('Marketing Agency','Agence Marketing'),
         'desc'=>t('Cameroon\'s Business Visibility Agency','Agence de visibilité des entreprises'),
         'badge'=>t('First Build','Premier site')],
        ['name'=>'Sabi Pot Restaurant','url'=>'https://sabi-pot.com','icon'=>'🍲','bg'=>'#1a0a00','color'=>'#c1440e',
         'tag'=>t('Restaurant','Restaurant'),
         'desc'=>t('Rich, slow-cooked African flavours','Les saveurs africaines mijotées'),
         'badge'=>t('Latest Build','Dernière réalisation')],
      ];
      foreach ($showcaseSites as $site): ?>
      <a href="<?= htmlspecialchars($site['url']) ?>" target="_blank" rel="noopener"
         style="display:flex;flex-direction:column;background:rgba(255,255,255,0.02);border:1px solid rgba(255,255,255,0.08);border-radius:16px;overflow:hidden;text-decoration:none;transition:all .2s;"
         onmouseover="this.style.borderColor='rgba(0,168,120,0.3)';this.style.transform='translateY(-2px)'"
         onmouseout="this.style.borderColor='rgba(255,255,255,0.08)';this.style.transform='none'">
        <!-- Mini browser mockup -->
        <div style="background:<?= $site['bg'] ?>;padding:1.25rem;display:flex;align-items:center;justify-content:center;min-height:120px;">
          <div style="width:85%;background:#1e1e1e;border-radius:8px;overflow:hidden;box-shadow:0 8px 24px rgba(0,0,0,0.5);">
            <div style="background:#2a2a2a;padding:5px 8px;display:flex;align-items:center;gap:4px;">
              <div style="width:8px;height:8px;border-radius:50%;background:#ff5f57;"></div>
              <div style="width:8px;height:8px;border-radius:50%;background:#febc2e;"></div>
              <div style="width:8px;height:8px;border-radius:50%;background:#28c840;"></div>
              <div style="flex:1;background:#3a3a3a;border-radius:3px;padding:2px 6px;font-size:9px;color:#888;font-family:monospace;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;"><?= str_replace('https://','',$site['url']) ?></div>
            </div>
            <div style="background:<?= $site['bg'] ?>;height:60px;display:flex;align-items:center;justify-content:center;font-size:2rem;"><?= $site['icon'] ?></div>
          </div>
        </div>
        <!-- Info -->
        <div style="padding:14px 16px;flex:1;">
          <div style="display:flex;align-items:center;gap:6px;margin-bottom:5px;">
            <span style="font-size:0.68rem;font-weight:700;color:rgba(255,255,255,0.4);text-transform:uppercase;letter-spacing:.08em;"><?= htmlspecialchars($site['tag']) ?></span>
            <span style="font-size:0.65rem;font-weight:700;padding:1px 7px;border-radius:20px;color:#fff;background:<?= $site['color'] ?>;"><?= htmlspecialchars($site['badge']) ?></span>
          </div>
          <div style="font-size:14px;font-weight:700;color:#fff;margin-bottom:3px;"><?= htmlspecialchars($site['name']) ?></div>
          <div style="font-size:12px;color:rgba(255,255,255,0.5);font-style:italic;">"<?= htmlspecialchars($site['desc']) ?>"</div>
        </div>
        <div style="padding:0 16px 14px;">
          <span style="font-size:12px;font-weight:600;color:#00A878;">🌐 <?= t('View live site','Voir le site') ?> →</span>
        </div>
      </a>
      <?php endforeach; ?>
    </div>
    <div style="text-align:center;display:flex;gap:12px;justify-content:center;flex-wrap:wrap;">
      <a href="<?= SITE_URL ?>/websites" class="view-all">🌐 <?= t('See All Our Web Work', 'Voir nos réalisations web') ?> →</a>
      <a href="<?= SITE_URL ?>/contact?type=website" class="view-all" style="color:#fcd116;border-color:rgba(252,209,22,0.3);">💬 <?= t('Get a Website', 'Obtenir un site') ?></a>
    </div>
  </div>
</section>

<!-- ══ FOOTER CTA ═════════════════════════════════════════ -->
<section style="background:linear-gradient(135deg,#08472F,#081C10);padding:70px 0;text-align:center;">
  <div class="container">
    <h2 style="font-family:'Fraunces',serif;font-weight:900;font-size:clamp(1.5rem,3vw,2.2rem);margin-bottom:10px;">
      <?= t('Ready to get started?', 'Prêt à commencer ?') ?>
    </h2>
    <p style="color:rgba(255,255,255,0.6);font-size:15px;margin-bottom:32px;max-width:500px;margin-left:auto;margin-right:auto;">
      <?= t('Join Cameroon\'s Business Hub today — free for businesses, customers and partners.', 'Rejoignez le Hub des Entreprises du Cameroun — gratuit pour les entreprises, clients et partenaires.') ?>
    </p>
    <div style="display:flex;gap:14px;justify-content:center;flex-wrap:wrap;">
      <a href="<?= SITE_URL ?>/join" style="padding:14px 32px;background:#fcd116;color:#0A1A0F;border-radius:10px;font-size:15px;font-weight:700;text-decoration:none;">+ <?= t('Join 237Biz', 'Rejoindre 237Biz') ?></a>
      <a href="<?= SITE_URL ?>/listings" style="padding:14px 32px;border:2px solid rgba(255,255,255,0.2);color:rgba(255,255,255,0.8);border-radius:10px;font-size:15px;font-weight:600;text-decoration:none;">🔍 <?= t('Browse Businesses', 'Parcourir les Entreprises') ?></a>
    </div>
  </div>
</section>

<!-- ══ MOBILE BOTTOM NAV ══════════════════════════════════ -->
<nav class="mobile-bottom-nav" role="navigation" aria-label="<?= t('Bottom navigation','Navigation principale') ?>">
  <div class="mobile-nav-inner">
    <a href="<?= SITE_URL ?>/" class="mobile-nav-item active">
      <span class="mobile-nav-icon">🏠</span>
      <span class="mobile-nav-label"><?= t('Home', 'Accueil') ?></span>
    </a>
    <a href="<?= SITE_URL ?>/listings" class="mobile-nav-item">
      <span class="mobile-nav-icon">🔍</span>
      <span class="mobile-nav-label"><?= t('Explore', 'Explorer') ?></span>
    </a>
    <a href="<?= SITE_URL ?>/listings?booking=1" class="mobile-nav-item">
      <span class="mobile-nav-icon">📅</span>
      <span class="mobile-nav-label"><?= t('Bookings', 'Réservations') ?></span>
    </a>
    <a href="<?= SITE_URL ?>/<?= isLoggedIn() ? 'customer-dashboard' : 'login' ?>" class="mobile-nav-item">
      <span class="mobile-nav-icon">👤</span>
      <span class="mobile-nav-label"><?= t('Account', 'Compte') ?></span>
    </a>
  </div>
</nav>

<?php if (file_exists(__DIR__ . '/includes/event-popup.php')) { require __DIR__ . '/includes/event-popup.php'; } ?>
<?php require_once __DIR__ . '/includes/footer.php'; ?>
