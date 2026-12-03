<?php
require_once __DIR__ . '/includes/config.php';

$slug = trim($_GET['slug'] ?? '');
if (!$slug) redirect(SITE_URL . '/listings');

$st = db()->prepare("
    SELECT l.*, c.name_en AS cat_en, c.name_fr AS cat_fr, c.icon AS cat_icon, c.slug AS cat_slug,
           loc.name_en AS loc_en, loc.slug AS loc_slug,
           COALESCE(sp.premium_star, 0) AS premium_star
    FROM listings l
    JOIN categories c ON c.id = l.category_id
    JOIN locations loc ON loc.id = l.location_id
    LEFT JOIN business_subscriptions bs
        ON bs.listing_id = l.id
        AND bs.status = 'active'
        AND (bs.ends_at IS NULL OR bs.ends_at > NOW())
    LEFT JOIN subscription_plans sp ON sp.id = bs.plan_id
    WHERE l.slug = ? AND l.status = 'approved'
");
$st->execute([$slug]);
$l = $st->fetch();
if (!$l) { http_response_code(404); die('Listing not found.'); }

// Marketing analytics: record QR scans / campaign visits when the URL carries attribution (never breaks the page)
if (file_exists(__DIR__ . '/includes/analytics.php')) {
    try {
        require_once __DIR__ . '/includes/analytics.php';
        analyticsTrackListingVisit((int)$l['id'], '/listing/' . $l['slug']);
    } catch (Throwable $e) { /* non-critical */ }
}

// Increment views
db()->prepare("UPDATE listings SET views = views + 1 WHERE id = ?")->execute([$l['id']]);

// Detailed view tracking
try {
    $ipHash   = hash('sha256', $_SERVER['REMOTE_ADDR'] ?? '');
    $referrer = mb_substr($_SERVER['HTTP_REFERER'] ?? '', 0, 255);
    $ipHash = hash('sha256', ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['REMOTE_ADDR'] ?? '') . date('Y-m-d'));
    $rv = db()->prepare("SELECT id FROM listing_views WHERE listing_id=? AND ip_hash=? AND viewed_at > DATE_SUB(NOW(), INTERVAL 1 HOUR)");
    $rv->execute([$l['id'], $ipHash]);
    if (!$rv->fetch()) {
        db()->prepare("INSERT INTO listing_views (listing_id, ip_hash, referrer) VALUES (?,?,?)")
             ->execute([$l['id'], $ipHash, $referrer ?: null]);
    }
} catch (Exception $e) { /* table may not exist yet */ }

// Images
$images = db()->prepare("SELECT * FROM listing_images WHERE listing_id = ? ORDER BY sort_order");
$images->execute([$l['id']]);
$images = $images->fetchAll();

// Reviews (with vote tallies + user's own vote)
$reviewUserId = isLoggedIn() ? (int)(currentUser()['id'] ?? 0) : 0;
$reviews = [];
try {
    $revQ = db()->prepare("
        SELECT
            r.*,
            COALESCE(vt.helpful,0)        AS helpful,
            COALESCE(vt.not_helpful,0)    AS not_helpful,
            COALESCE(uv.vote, 0)          AS user_vote
        FROM reviews r
        LEFT JOIN (
            SELECT review_id,
                   SUM(vote= 1) AS helpful,
                   SUM(vote=-1) AS not_helpful
            FROM review_votes GROUP BY review_id
        ) vt ON vt.review_id = r.id
        LEFT JOIN review_votes uv ON uv.review_id = r.id AND uv.user_id = ?
        WHERE r.listing_id = ? AND r.status = 'approved'
        ORDER BY r.created_at DESC
    ");
    $revQ->execute([$reviewUserId, $l['id']]);
    $reviews = $revQ->fetchAll();
} catch (Exception $e) {
    // review_votes table may not exist — fall back to simple reviews query
    try {
        $revQ2 = db()->prepare("
            SELECT r.*, 0 AS helpful, 0 AS not_helpful, 0 AS user_vote
            FROM reviews r
            WHERE r.listing_id = ? AND r.status = 'approved'
            ORDER BY r.created_at DESC
        ");
        $revQ2->execute([$l['id']]);
        $reviews = $revQ2->fetchAll();
    } catch (Exception $e2) { $reviews = []; }
}

// Products (featured listings only)
$products = [];
if ($l['featured']) {
    try {
        $pst = db()->prepare("SELECT * FROM listing_products WHERE listing_id=? ORDER BY sort_order, created_at DESC");
        $pst->execute([$l['id']]);
        $products = $pst->fetchAll();
    } catch (Exception $e) { /* table may not exist yet */ }
}

// FAQs (featured listings only)
$faqs = [];
if ($l['featured']) {
    try {
        $fq = db()->prepare("SELECT * FROM listing_faqs WHERE listing_id = ? ORDER BY sort_order LIMIT 4");
        $fq->execute([$l['id']]);
        $faqs = $fq->fetchAll();
    } catch (Exception $e) { /* table may not exist yet */ }
}
$avgRating = $reviews ? round(array_sum(array_column($reviews, 'rating')) / count($reviews), 1) : 0;

// Similar listings (with location, logo, rating)
$similar = db()->prepare("
    SELECT l.id, l.title, l.slug, l.logo, l.cover_image, l.featured, l.description,
           l.location_id,
           c.name_en AS cat_en, c.name_fr AS cat_fr, c.icon AS cat_icon,
           loc.name_en AS loc_en,
           COALESCE(rv.avg_rating, 0) AS avg_rating,
           COALESCE(rv.review_count, 0) AS review_count,
           COALESCE(sp.premium_star, 0)    AS premium_star,
           COALESCE(sp.search_priority, 0) AS search_priority
    FROM listings l
    JOIN categories c   ON c.id   = l.category_id
    JOIN locations  loc ON loc.id = l.location_id
    LEFT JOIN (
        SELECT listing_id,
               ROUND(AVG(rating), 1) AS avg_rating,
               COUNT(*) AS review_count
        FROM reviews WHERE status = 'approved'
        GROUP BY listing_id
    ) rv ON rv.listing_id = l.id
    LEFT JOIN business_subscriptions bs
        ON bs.listing_id = l.id
        AND bs.status = 'active'
        AND (bs.ends_at IS NULL OR bs.ends_at > NOW())
    LEFT JOIN subscription_plans sp ON sp.id = bs.plan_id
    WHERE l.category_id = ? AND l.id != ? AND l.status = 'approved'
    ORDER BY COALESCE(sp.search_priority, 0) DESC, l.featured DESC, rv.avg_rating DESC, l.created_at DESC
    LIMIT 4
");
$similar->execute([$l['category_id'], $l['id']]);
$similar = $similar->fetchAll();

// Booking — only show button when listing has booking_enabled = 1
$bookingEnabled = !empty($l['booking_enabled']);

// Active events linked to this listing
$listingEvents = [];
try {
    $evQ = db()->prepare("
        SELECT id, title, slug, starts_at, ends_at, image, description
        FROM events
        WHERE listing_id = ? AND status = 'published'
          AND (ends_at IS NULL OR ends_at >= CURDATE())
        ORDER BY starts_at ASC
        LIMIT 5
    ");
    $evQ->execute([$l['id']]);
    $listingEvents = $evQ->fetchAll();
} catch (Exception $e) { /* table may not exist yet */ }

// Active offers linked to this listing
$listingOffers = [];
try {
    $ofQ = db()->prepare("
        SELECT id, title, slug, expires_at, image, discount_value, offer_type, description
        FROM offers
        WHERE listing_id = ? AND status = 'published'
          AND (expires_at IS NULL OR expires_at >= CURDATE())
        ORDER BY created_at DESC
        LIMIT 5
    ");
    $ofQ->execute([$l['id']]);
    $listingOffers = $ofQ->fetchAll();
} catch (Exception $e) { /* table may not exist yet */ }

// Enquiry table check
$enquiryTableExists = false;
try {
    db()->query('SELECT 1 FROM listing_enquiries LIMIT 1');
    $enquiryTableExists = true;
} catch (Exception $e) {}

// Current user
$cu = currentUser();

// Cheapest active paid package, for the "Upgrade from X XAF" upsell text —
// pulled live so it never goes stale when prices change in admin/packages.php
$cheapestPaidPkg = null;
try {
    $cheapestPaidPkg = db()->query("
        SELECT * FROM listing_packages WHERE active=1 AND price_xaf > 0 ORDER BY price_xaf ASC LIMIT 1
    ")->fetch();
} catch (Exception $e) { /* table may not exist or column missing */ }

// Word limit helper
function wordLimit(string $text, int $limit): array {
    $words = preg_split('/\s+/', trim($text));
    $truncated = count($words) > $limit;
    return [
        'text'      => implode(' ', array_slice($words, 0, $limit)),
        'truncated' => $truncated,
        'total'     => count($words),
    ];
}

$pageTitle = e($l['title']) . ' — 237Biz';
$pageDesc  = e(mb_substr(strip_tags($l['description'] ?? ''), 0, 155));
// og:image: prefer cover image, fall back to logo, then site default
if (!empty($l['cover_image'])) {
    $pageImage = UPLOAD_URL . $l['cover_image'];
} elseif (!empty($l['logo'])) {
    $pageImage = UPLOAD_URL . $l['logo'];
}

// Structured data
$extraHead = '';
if (file_exists(__DIR__ . '/includes/schema.php')) {
    require_once __DIR__ . '/includes/schema.php';
    $catName = lang() === 'fr' ? $l['cat_fr'] : $l['cat_en'];

    $extraHead .= '<script type="application/ld+json">' . schemaLocalBusiness($l, $catName, $l['loc_en'], $avgRating, count($reviews)) . '</script>' . "\n";
    $extraHead .= '<script type="application/ld+json">' . schemaBreadcrumb([
        ['name' => 'Home', 'url' => SITE_URL . '/'],
        ['name' => $catName, 'url' => SITE_URL . '/listings?category=' . $l['cat_slug']],
        ['name' => $l['title']],
    ]) . '</script>' . "\n";
    if ($faqs) {
        $faqSchema = schemaFaq(array_map(fn($f) => ['question' => $f['question'], 'answer' => $f['answer']], $faqs));
        if ($faqSchema) $extraHead .= '<script type="application/ld+json">' . $faqSchema . '</script>' . "\n";
    }
}

require_once __DIR__ . '/includes/header.php';
?>

<div class="page-header">
  <div class="container">
    <nav class="breadcrumb">
      <a href="<?= SITE_URL ?>/"><?= t('Home','Accueil') ?></a> ›
      <a href="<?= SITE_URL ?>/listings?category=<?= e($l['cat_slug']) ?>"><?= e(lang()==='fr' ? $l['cat_fr'] : $l['cat_en']) ?></a> ›
      <span><?= e($l['title']) ?></span>
    </nav>
  </div>
</div>

<section class="page-section">
  <div class="container">
    <div class="listing-grid">

      <!-- ── MAIN CONTENT ── -->
      <div>

        <!-- Header card -->
        <div class="listing-widget">
          <div style="display:flex;gap:1.5rem;align-items:flex-start;">
            <div class="listing-hero-logo">
              <?php if ($l['logo']): ?>
                <img src="<?= e(UPLOAD_URL . $l['logo']) ?>" alt="<?= e($l['title']) ?>">
              <?php else: ?>
                <?= $l['cat_icon'] ?>
              <?php endif; ?>
            </div>
            <div style="flex:1;min-width:0;">
              <div style="display:flex;align-items:center;gap:0.75rem;flex-wrap:wrap;margin-bottom:0.35rem;">
                <span style="font-size:0.72rem;color:var(--green);font-weight:500;text-transform:uppercase;letter-spacing:0.08em;">
                  <?= e(lang()==='fr' ? $l['cat_fr'] : $l['cat_en']) ?>
                </span>
                <?php if ($l['premium_star']): ?>
                  <span style="background:rgba(252,209,22,0.12);color:#fcd116;border:1px solid rgba(252,209,22,0.3);border-radius:99px;font-size:0.65rem;font-weight:700;padding:2px 9px;letter-spacing:.04em;white-space:nowrap;">⭐ Premium</span>
                <?php elseif ($l['featured']): ?>
                  <span class="badge badge-approved">⭐ <?= t('Featured','En vedette') ?></span>
                <?php endif; ?>
                <?php if ($l['verified']): ?>
                  <span class="listing-verified">✓ <?= t('Verified','Vérifié') ?></span>
                <?php endif; ?>
              </div>
              <h1 style="font-family:'Fraunces',serif;font-weight:900;font-size:clamp(1.6rem,3vw,2.2rem);margin-bottom:0.4rem;"><?= e($l['title']) ?></h1>
              <p style="color:var(--muted);font-size:0.875rem;">
                📍 <?= e($l['loc_en']) ?>
                <?php if ($avgRating > 0): ?>
                  &nbsp;·&nbsp; ⭐ <?= $avgRating ?>/5 (<?= count($reviews) ?> <?= t('reviews','avis') ?>)
                <?php endif; ?>
                &nbsp;·&nbsp; 👁 <?= number_format($l['views']) ?> <?= t('views','vues') ?>
              </p>
            </div>
          </div>
        </div>

        <!-- Action row: Follow + Favourite -->
        <?php
        $followItemType = 'listing';
        $followItemId   = (int)$l['id'];
        $favItemType    = 'listing';
        $favItemId      = (int)$l['id'];
        ?>
        <div style="display:flex;align-items:center;gap:0.65rem;margin-bottom:1.25rem;flex-wrap:wrap;">
          <?php require __DIR__ . '/includes/follow-button.php'; ?>
          <?php require __DIR__ . '/includes/fav-button.php'; ?>
        </div>

        <!-- Cover image -->
        <?php if ($l['cover_image']): ?>
          <div style="border-radius:14px;overflow:hidden;margin-bottom:1.25rem;max-height:320px;">
            <img src="<?= e(UPLOAD_URL . $l['cover_image']) ?>" alt="<?= e($l['title']) ?>" style="width:100%;height:320px;object-fit:cover;">
          </div>
        <?php endif; ?>

        <!-- Gallery -->
        <?php if ($images): ?>
          <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(120px,1fr));gap:0.75rem;margin-bottom:1.25rem;">
            <?php foreach ($images as $img): ?>
              <div style="border-radius:8px;overflow:hidden;aspect-ratio:1;border:1px solid var(--border);">
                <img src="<?= e(UPLOAD_URL . $img['path']) ?>" alt="<?= e($l['title']) ?>" style="width:100%;height:100%;object-fit:cover;">
              </div>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>

        <!-- Description -->
        <div class="listing-widget">
          <h4><?= t('Business Overview','Aperçu de l\'Entreprise') ?></h4>
          <?php
          $desc = $l['description'] ?? '';
          if ($l['featured']): ?>
            <div style="color:var(--muted);font-size:0.9rem;line-height:1.8;"><?= $desc ?></div>
          <?php else:
              $plainDesc = strip_tags($desc);
              $wl = wordLimit($plainDesc, 30); ?>
            <p style="color:var(--muted);font-size:0.9rem;line-height:1.8;"><?= e($wl['text']) ?><?= $wl['truncated'] ? '...' : '' ?></p>
            <?php if ($wl['truncated']): ?>
              <div style="background:linear-gradient(135deg,#0D2E1A,#1A3A26);border:1px solid rgba(245,200,66,0.25);border-radius:10px;padding:1rem 1.25rem;margin-top:1rem;display:flex;align-items:center;justify-content:space-between;gap:1rem;flex-wrap:wrap;">
                <div>
                  <div style="font-size:0.78rem;color:var(--yellow);font-weight:500;text-transform:uppercase;letter-spacing:0.08em;margin-bottom:0.2rem;">⭐ <?= t('Featured Listing','Annonce Vedette') ?></div>
                  <div style="font-size:0.83rem;color:var(--muted);"><?= t('Upgrade to show your full description.','Passez à la vedette pour afficher votre description complète.') ?></div>
                </div>
                <?php if ($cu && $l['user_id'] && $l['user_id'] == $cu['id']): ?>
                  <a href="<?= SITE_URL ?>/upgrade-listing?listing_id=<?= $l['id'] ?>" class="btn btn-sm" style="background:var(--yellow);color:var(--dark);white-space:nowrap;flex-shrink:0;">
                    ⭐ <?php if ($cheapestPaidPkg): ?>
                      <?= t('Upgrade from','Améliorer à partir de') ?> <?= number_format($cheapestPaidPkg['price_xaf']) ?> XAF
                    <?php else: ?>
                      <?= t('Upgrade','Améliorer') ?>
                    <?php endif; ?>
                  </a>
                <?php endif; ?>
              </div>
            <?php endif; ?>
          <?php endif; ?>
        </div>

        <!-- FAQ -->
        <?php if ($faqs): ?>
        <div class="listing-widget">
          <h4>❓ <?= t('Frequently Asked Questions','Questions Fréquentes') ?></h4>
          <div style="display:flex;flex-direction:column;gap:0.25rem;margin-top:0.5rem;">
            <?php foreach ($faqs as $idx => $faq): ?>
              <details style="border-bottom:1px solid var(--border);padding:0.85rem 0;<?= $idx === count($faqs)-1 ? 'border-bottom:none;' : '' ?>">
                <summary style="cursor:pointer;font-size:0.9rem;color:var(--white);font-weight:500;list-style:none;display:flex;align-items:center;justify-content:space-between;">
                  <?= e($faq['question']) ?>
                  <span style="color:var(--green);font-size:0.8rem;">▾</span>
                </summary>
                <p style="font-size:0.85rem;color:var(--muted);line-height:1.7;margin-top:0.6rem;"><?= nl2br(e($faq['answer'])) ?></p>
              </details>
            <?php endforeach; ?>
          </div>
        </div>
        <?php endif; ?>

        <!-- Reviews -->
        <div class="listing-widget" id="reviews">
          <h4><?= t('Reviews','Avis') ?> (<?= count($reviews) ?>)</h4>
          <?php if ($reviews): ?>
            <?php foreach ($reviews as $r): ?>
              <?php $isOwner = isLoggedIn() && (int)(currentUser()['id'] ?? 0) === (int)$l['user_id']; ?>
              <div class="rv-card" data-rid="<?= $r['id'] ?>" style="border-bottom:1px solid var(--border);padding:1rem 0;">
                <!-- Reviewer row -->
                <div style="display:flex;justify-content:space-between;align-items:flex-start;margin-bottom:0.35rem;flex-wrap:wrap;gap:0.35rem;">
                  <div style="display:flex;align-items:center;gap:0.6rem;">
                    <div style="width:30px;height:30px;border-radius:50%;background:var(--green);display:flex;align-items:center;justify-content:center;font-weight:600;font-size:0.78rem;color:#fff;flex-shrink:0;">
                      <?= strtoupper(mb_substr($r['name'] ?? 'A', 0, 1)) ?>
                    </div>
                    <div>
                      <strong style="font-size:0.875rem;color:var(--white);"><?= e($r['name'] ?? t('Anonymous','Anonyme')) ?></strong>
                      <span style="font-size:0.7rem;color:var(--muted-2);margin-left:0.4rem;"><?= timeAgo($r['created_at']) ?></span>
                    </div>
                  </div>
                  <span style="color:var(--yellow);font-size:0.85rem;"><?= str_repeat('⭐', (int)$r['rating']) ?></span>
                </div>

                <!-- Comment -->
                <p style="color:var(--muted);font-size:0.83rem;margin:0.25rem 0 0.5rem;"><?= e($r['comment'] ?? '') ?></p>

                <!-- Owner reply -->
                <?php if (!empty($r['owner_reply'])): ?>
                <div style="background:rgba(0,168,120,0.07);border-left:3px solid var(--green);border-radius:0 8px 8px 0;padding:0.6rem 0.9rem;margin:0.6rem 0;">
                  <div style="font-size:0.68rem;color:var(--green);font-weight:600;margin-bottom:0.25rem;">
                    🏢 <?= t('Owner reply','Réponse du propriétaire') ?> · <?= timeAgo($r['owner_reply_at'] ?? $r['created_at']) ?>
                  </div>
                  <p style="color:var(--muted);font-size:0.82rem;margin:0;"><?= e($r['owner_reply']) ?></p>
                </div>
                <?php endif; ?>

                <!-- Helpfulness voting -->
                <div style="display:flex;align-items:center;gap:0.75rem;margin-top:0.4rem;flex-wrap:wrap;">
                  <span style="font-size:0.7rem;color:var(--muted-2);"><?= t('Helpful?','Utile ?') ?></span>
                  <?php if (isLoggedIn() && (int)$r['user_id'] !== $reviewUserId): ?>
                    <button class="vote-btn<?= $r['user_vote'] == 1  ? ' voted' : '' ?>"
                            onclick="castVote(<?= $r['id'] ?>, 1)"
                            style="background:transparent;border:1px solid var(--border);border-radius:6px;padding:0.2rem 0.55rem;font-size:0.72rem;color:var(--muted);cursor:pointer;display:flex;align-items:center;gap:0.3rem;"
                            data-type="helpful">
                      👍 <span id="h-<?= $r['id'] ?>"><?= (int)$r['helpful'] ?></span>
                    </button>
                    <button class="vote-btn<?= $r['user_vote'] == -1 ? ' voted' : '' ?>"
                            onclick="castVote(<?= $r['id'] ?>, -1)"
                            style="background:transparent;border:1px solid var(--border);border-radius:6px;padding:0.2rem 0.55rem;font-size:0.72rem;color:var(--muted);cursor:pointer;display:flex;align-items:center;gap:0.3rem;"
                            data-type="not_helpful">
                      👎 <span id="nh-<?= $r['id'] ?>"><?= (int)$r['not_helpful'] ?></span>
                    </button>
                  <?php else: ?>
                    <span style="font-size:0.72rem;color:var(--muted-2);">
                      👍 <?= (int)$r['helpful'] ?> &nbsp; 👎 <?= (int)$r['not_helpful'] ?>
                    </span>
                  <?php endif; ?>

                  <?php if ($isOwner && $r['status'] === 'approved'): ?>
                    <a href="<?= SITE_URL ?>/manage-reviews?lid=<?= $l['id'] ?>"
                       style="margin-left:auto;font-size:0.7rem;color:var(--green);text-decoration:none;">
                      <?= empty($r['owner_reply']) ? t('Reply →','Répondre →') : t('Edit reply →','Modifier →') ?>
                    </a>
                  <?php endif; ?>
                </div>

              </div>
            <?php endforeach; ?>
          <?php else: ?>
            <p style="color:var(--muted);font-size:0.875rem;"><?= t('No reviews yet. Be the first!','Pas encore d\'avis. Soyez le premier !') ?></p>
          <?php endif; ?>
          <?php $__rvBack = '/listing/' . $l['slug'] . '#review-form'; ?>
          <?php if (isLoggedIn() && empty(currentUser()['verified'])): ?>
            <div id="review-form" style="margin-top:1.5rem;background:rgba(240,165,0,.08);border:1px solid rgba(240,165,0,.35);border-radius:10px;padding:1rem;font-size:.85rem;line-height:1.6;">
              📧 <?= t('Verify your email to leave a review.','Vérifiez votre email pour laisser un avis.') ?>
              <a href="<?= SITE_URL ?>/resend-verify.php?next=<?= urlencode($__rvBack) ?>" style="color:var(--green);font-weight:600;"><?= t('Resend verification link →','Renvoyer le lien →') ?></a>
            </div>
          <?php elseif (isLoggedIn()): ?>
            <form id="review-form" action="<?= SITE_URL ?>/submit-review.php" method="POST" style="margin-top:1.5rem;scroll-margin-top:90px;">
              <input type="hidden" name="csrf" value="<?= csrf() ?>">
              <input type="hidden" name="listing_id" value="<?= $l['id'] ?>">
              <div class="form-group">
                <label><?= t('Your rating','Votre note') ?></label>
                <select name="rating" required>
                  <option value="5">⭐⭐⭐⭐⭐ Excellent</option>
                  <option value="4">⭐⭐⭐⭐ <?= t('Good','Bien') ?></option>
                  <option value="3">⭐⭐⭐ <?= t('Average','Moyen') ?></option>
                  <option value="2">⭐⭐ <?= t('Poor','Mauvais') ?></option>
                  <option value="1">⭐ <?= t('Terrible','Terrible') ?></option>
                </select>
              </div>
              <div class="form-group">
                <label><?= t('Your review','Votre avis') ?></label>
                <textarea name="comment" placeholder="<?= t('Share your experience...','Partagez votre expérience...') ?>"></textarea>
              </div>
              <button type="submit" class="btn btn-primary"><?= t('Submit Review','Soumettre l\'avis') ?></button>
            </form>
          <?php else: ?>
            <p style="margin-top:1rem;font-size:0.83rem;color:var(--muted);">
              <a href="<?= SITE_URL ?>/login"><?= t('Sign in','Connectez-vous') ?></a> <?= t('to leave a review.','pour laisser un avis.') ?>
            </p>
          <?php endif; ?>
        </div>

        <!-- Products & Services -->
        <?php if ($products): ?>
        <div class="listing-widget" id="products">
          <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:1.25rem;flex-wrap:wrap;gap:0.5rem;">
            <h4 style="margin:0;">🛍️ <?= t('Products & Services','Produits & Services') ?> (<?= count($products) ?>)</h4>
            <a href="<?= SITE_URL ?>/products" style="font-size:0.78rem;color:var(--green);"><?= t('Browse all →','Voir tout →') ?></a>
          </div>
          <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(190px,1fr));gap:1rem;">
            <?php foreach ($products as $prod): ?>
              <?php if (!$prod['in_stock']) continue; ?>
              <a href="<?= SITE_URL ?>/product/<?= $prod['id'] ?>"
                 style="text-decoration:none;color:inherit;background:rgba(255,255,255,0.03);border:1px solid var(--border);border-radius:10px;overflow:hidden;display:flex;flex-direction:column;transition:border-color 0.2s;"
                 onmouseover="this.style.borderColor='rgba(0,168,120,0.3)'" onmouseout="this.style.borderColor='var(--border)'">
                <!-- Image -->
                <div style="height:120px;background:rgba(255,255,255,0.04);position:relative;overflow:hidden;flex-shrink:0;">
                  <?php if ($prod['image']): ?>
                    <img src="<?= e(UPLOAD_URL . $prod['image']) ?>" alt="<?= e($prod['name']) ?>" style="width:100%;height:100%;object-fit:cover;">
                  <?php else: ?>
                    <div style="width:100%;height:100%;display:flex;align-items:center;justify-content:center;font-size:2rem;color:var(--muted-2);">🛍️</div>
                  <?php endif; ?>
                  <?php if ($prod['sale_price']): ?>
                    <span style="position:absolute;top:6px;left:6px;background:#e63946;color:#fff;font-size:0.6rem;font-weight:600;padding:0.15rem 0.45rem;border-radius:20px;">SALE</span>
                  <?php endif; ?>
                  <?php if ($prod['category_tag']): ?>
                    <span style="position:absolute;top:6px;right:6px;background:rgba(0,0,0,0.55);color:rgba(255,255,255,0.8);font-size:0.6rem;padding:0.15rem 0.45rem;border-radius:20px;"><?= e($prod['category_tag']) ?></span>
                  <?php endif; ?>
                </div>
                <!-- Details -->
                <div style="padding:0.75rem;flex:1;display:flex;flex-direction:column;">
                  <div style="font-size:0.82rem;font-weight:500;color:var(--white);margin-bottom:0.3rem;line-height:1.35;"><?= e(mb_substr($prod['name'], 0, 60)) ?></div>
                  <?php if ($prod['description']): ?>
                    <p style="font-size:0.73rem;color:var(--muted-2);line-height:1.5;flex:1;margin-bottom:0.5rem;"><?= e(mb_substr($prod['description'], 0, 80)) ?><?= mb_strlen($prod['description']) > 80 ? '…' : '' ?></p>
                  <?php endif; ?>
                  <div style="display:flex;align-items:baseline;gap:0.35rem;flex-wrap:wrap;">
                    <?php if ($prod['sale_price']): ?>
                      <span style="font-size:0.88rem;font-weight:700;color:#00A878;"><?= number_format($prod['sale_price']) ?> XAF</span>
                      <span style="font-size:0.7rem;color:var(--muted-2);text-decoration:line-through;"><?= number_format($prod['price']) ?></span>
                    <?php else: ?>
                      <span style="font-size:0.88rem;font-weight:700;color:var(--yellow);"><?= number_format($prod['price']) ?> XAF</span>
                    <?php endif; ?>
                  </div>
                  <div style="font-size:0.68rem;color:var(--green);margin-top:0.4rem;"><?= t('View details →','Voir les détails →') ?></div>
                </div>
              </a>
            <?php endforeach; ?>
          </div>
          <!-- Owner: link to manage -->
          <?php if ($cu && ($cu['id'] == $l['user_id'] || isAdmin())): ?>
            <div style="margin-top:1rem;padding-top:1rem;border-top:1px solid var(--border);">
              <a href="<?= SITE_URL ?>/manage-products?listing_id=<?= $l['id'] ?>" class="btn btn-outline btn-sm">
                ✏️ <?= t('Manage Products/Services','Gérer les Produits/Services') ?>
              </a>
            </div>
          <?php endif; ?>
        </div>
        <?php elseif ($l['featured'] && $cu && ($cu['id'] == $l['user_id'] || isAdmin())): ?>
        <div class="listing-widget" style="border-color:rgba(0,168,120,0.2);background:rgba(0,168,120,0.02);">
          <h4 style="margin-bottom:0.5rem;">🛍️ <?= t('Products & Services','Produits & Services') ?></h4>
          <p style="font-size:0.83rem;color:var(--muted);margin-bottom:0.75rem;"><?= t('Showcase what you sell directly on your listing.','Présentez ce que vous vendez directement sur votre annonce.') ?></p>
          <a href="<?= SITE_URL ?>/manage-products?listing_id=<?= $l['id'] ?>" class="btn btn-primary btn-sm">+ <?= t('Add Products/Services','Ajouter des Produits/Services') ?></a>
        </div>
        <?php endif; ?>

        <!-- Active Events linked to this listing -->
        <?php if ($listingEvents): ?>
        <div class="listing-widget" id="listing-events">
          <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:1.25rem;flex-wrap:wrap;gap:0.5rem;">
            <h4 style="margin:0;">📅 <?= t('Upcoming Events','Événements à venir') ?> (<?= count($listingEvents) ?>)</h4>
            <a href="<?= SITE_URL ?>/events?listing=<?= e($l['slug']) ?>" style="font-size:0.78rem;color:var(--green);"><?= t('See all →','Voir tout →') ?></a>
          </div>
          <div style="display:flex;flex-direction:column;gap:0.75rem;">
            <?php foreach ($listingEvents as $ev): ?>
              <a href="<?= SITE_URL ?>/event/<?= e($ev['slug']) ?>"
                 style="text-decoration:none;color:inherit;display:flex;gap:0.9rem;align-items:flex-start;background:rgba(255,255,255,0.03);border:1px solid var(--border);border-radius:10px;padding:0.85rem;transition:border-color 0.2s;"
                 onmouseover="this.style.borderColor='rgba(0,168,120,0.4)'" onmouseout="this.style.borderColor='var(--border)'">
                <?php if ($ev['image']): ?>
                  <div style="width:60px;height:60px;border-radius:8px;overflow:hidden;flex-shrink:0;">
                    <img src="<?= e(UPLOAD_URL . $ev['image']) ?>" alt="" style="width:100%;height:100%;object-fit:cover;">
                  </div>
                <?php else: ?>
                  <div style="width:60px;height:60px;border-radius:8px;background:rgba(0,168,120,0.12);display:flex;align-items:center;justify-content:center;font-size:1.6rem;flex-shrink:0;">📅</div>
                <?php endif; ?>
                <div style="flex:1;min-width:0;">
                  <div style="font-weight:600;font-size:0.88rem;color:var(--white);margin-bottom:0.2rem;line-height:1.3;"><?= e(mb_substr($ev['title'], 0, 70)) ?></div>
                  <?php if ($ev['starts_at']): ?>
                    <div style="font-size:0.73rem;color:var(--green);font-weight:500;margin-bottom:0.2rem;">
                      <?= date('j M Y', strtotime($ev['starts_at'])) ?>
                      <?php if ($ev['ends_at'] && $ev['ends_at'] !== $ev['starts_at']): ?>
                        — <?= date('j M Y', strtotime($ev['ends_at'])) ?>
                      <?php endif; ?>
                    </div>
                  <?php endif; ?>
                  <?php if ($ev['description']): ?>
                    <p style="font-size:0.78rem;color:var(--muted-2);margin:0;line-height:1.4;"><?= e(mb_substr($ev['description'], 0, 90)) ?><?= mb_strlen($ev['description']) > 90 ? '…' : '' ?></p>
                  <?php endif; ?>
                </div>
                <span style="color:var(--green);font-size:0.8rem;flex-shrink:0;">→</span>
              </a>
            <?php endforeach; ?>
          </div>
        </div>
        <?php endif; ?>

        <!-- Active Offers linked to this listing -->
        <?php if ($listingOffers): ?>
        <div class="listing-widget" id="listing-offers">
          <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:1.25rem;flex-wrap:wrap;gap:0.5rem;">
            <h4 style="margin:0;">🏷️ <?= t('Current Offers','Offres en cours') ?> (<?= count($listingOffers) ?>)</h4>
            <a href="<?= SITE_URL ?>/offers?listing=<?= e($l['slug']) ?>" style="font-size:0.78rem;color:var(--green);"><?= t('See all →','Voir tout →') ?></a>
          </div>
          <div style="display:flex;flex-direction:column;gap:0.75rem;">
            <?php foreach ($listingOffers as $of): ?>
              <a href="<?= SITE_URL ?>/offer/<?= e($of['slug']) ?>"
                 style="text-decoration:none;color:inherit;display:flex;gap:0.9rem;align-items:flex-start;background:rgba(255,255,255,0.03);border:1px solid var(--border);border-radius:10px;padding:0.85rem;transition:border-color 0.2s;"
                 onmouseover="this.style.borderColor='rgba(245,200,66,0.4)'" onmouseout="this.style.borderColor='var(--border)'">
                <?php if ($of['image']): ?>
                  <div style="width:60px;height:60px;border-radius:8px;overflow:hidden;flex-shrink:0;">
                    <img src="<?= e(UPLOAD_URL . $of['image']) ?>" alt="" style="width:100%;height:100%;object-fit:cover;">
                  </div>
                <?php else: ?>
                  <div style="width:60px;height:60px;border-radius:8px;background:rgba(245,200,66,0.1);display:flex;align-items:center;justify-content:center;font-size:1.6rem;flex-shrink:0;">🏷️</div>
                <?php endif; ?>
                <div style="flex:1;min-width:0;">
                  <div style="font-weight:600;font-size:0.88rem;color:var(--white);margin-bottom:0.2rem;line-height:1.3;"><?= e(mb_substr($of['title'], 0, 70)) ?></div>
                  <?php if (!empty($of['discount_value'])): ?>
                    <span style="display:inline-block;background:rgba(245,200,66,0.15);color:var(--yellow);font-size:0.68rem;font-weight:600;padding:0.1rem 0.5rem;border-radius:20px;margin-bottom:0.25rem;">
                      <?= e($of['offer_type'] === 'percentage' ? $of['discount_value'].'% OFF' : ($of['offer_type'] === 'fixed' ? '-'.$of['discount_value'] : $of['discount_value'])) ?>
                    </span>
                  <?php endif; ?>
                  <?php if ($of['expires_at']): ?>
                    <div style="font-size:0.73rem;color:var(--muted-2);"><?= t('Expires','Expire') ?> <?= date('j M Y', strtotime($of['expires_at'])) ?></div>
                  <?php endif; ?>
                  <?php if ($of['description']): ?>
                    <p style="font-size:0.78rem;color:var(--muted-2);margin:0.2rem 0 0;line-height:1.4;"><?= e(mb_substr($of['description'], 0, 90)) ?><?= mb_strlen($of['description']) > 90 ? '…' : '' ?></p>
                  <?php endif; ?>
                </div>
                <span style="color:var(--yellow);font-size:0.8rem;flex-shrink:0;">→</span>
              </a>
            <?php endforeach; ?>
          </div>
        </div>
        <?php endif; ?>

        <!-- Enquiry form -->
        <?php if ($enquiryTableExists && ($l['email'] || $l['user_id'])): ?>
        <div class="listing-widget" id="enquiry-form">
          <h4>📬 <?= t('Send an Enquiry','Envoyer une Demande') ?></h4>
          <p style="font-size:0.83rem;color:var(--muted-2);margin-bottom:1.25rem;">
            <?= t('Your message goes directly to this business. Your email is never shown publicly.','Votre message va directement à cette entreprise. Votre email n\'est jamais affiché publiquement.') ?>
          </p>
          <form method="POST" action="<?= SITE_URL ?>/enquiry.php">
            <input type="hidden" name="csrf" value="<?= csrf() ?>">
            <input type="hidden" name="listing_id" value="<?= $l['id'] ?>">
            <div style="position:absolute;left:-9999px;opacity:0;height:0;" aria-hidden="true">
              <input type="text" name="website_url" tabindex="-1" autocomplete="off" value="">
            </div>
            <div class="form-row">
              <div class="form-group">
                <label><?= t('Your Name *','Votre Nom *') ?></label>
                <input type="text" name="sender_name" id="enquiry-name" required
                       value="<?= e($cu ? $cu['name'] : '') ?>"
                       placeholder="<?= t('Full name','Nom complet') ?>">
              </div>
              <div class="form-group">
                <label><?= t('Your Email *','Votre Email *') ?></label>
                <input type="email" name="sender_email" required
                       value="<?= e($cu ? $cu['email'] : '') ?>"
                       placeholder="you@example.com">
              </div>
            </div>
            <div class="form-group">
              <label><?= t('Phone (optional)','Téléphone (optionnel)') ?></label>
              <input type="tel" name="sender_phone"
                     value="<?= e($cu ? ($cu['phone'] ?? '') : '') ?>"
                     placeholder="+237 6XX XXX XXX">
            </div>
            <div class="form-group">
              <label><?= t('Message *','Message *') ?></label>
              <textarea name="message" rows="4" required
                        placeholder="<?= t('Hi, I found your business on 237Biz and would like to enquire about...','Bonjour, j\'ai trouvé votre entreprise sur 237Biz et je voudrais me renseigner sur...') ?>"></textarea>
            </div>
            <button type="submit" class="btn btn-primary btn-full">
              📬 <?= t('Send Enquiry','Envoyer la Demande') ?>
            </button>
            <p style="font-size:0.72rem;color:var(--muted-2);margin-top:0.6rem;text-align:center;">
              🔒 <?= t('Your email is never shown publicly.','Votre email n\'est jamais affiché publiquement.') ?>
            </p>
          </form>
        </div>
        <?php endif; ?>

        <!-- Share this listing -->
        <div class="listing-widget">
          <div style="font-size:0.78rem;color:var(--muted-2);text-transform:uppercase;letter-spacing:0.06em;margin-bottom:0.75rem;"><?= t('Share this listing','Partager cette annonce') ?></div>
          <div style="display:flex;gap:0.5rem;flex-wrap:wrap;">
            <a href="https://wa.me/?text=<?= urlencode($l['title'] . ' on 237Biz — ' . SITE_URL . '/listing/' . $l['slug']) ?>"
               target="_blank" rel="noopener"
               class="btn btn-sm" style="background:rgba(37,211,102,0.12);color:#25D366;border:1px solid rgba(37,211,102,0.25);flex:1;text-align:center;">
              💬 WhatsApp
            </a>
            <a href="https://www.facebook.com/sharer/sharer.php?u=<?= urlencode(SITE_URL . '/listing/' . $l['slug']) ?>"
               target="_blank" rel="noopener"
               class="btn btn-sm" style="background:rgba(24,119,242,0.12);color:#1877f2;border:1px solid rgba(24,119,242,0.25);flex:1;text-align:center;">
              📘 Facebook
            </a>
            <button onclick="navigator.clipboard.writeText('<?= SITE_URL . '/listing/' . e($l['slug']) ?>').then(function(){var b=this;b.textContent='✓ Copied!';setTimeout(function(){b.textContent='🔗 Copy link'},2000)}.bind(this))"
                    class="btn btn-sm btn-outline" style="flex:1;">🔗 Copy link</button>
          </div>
        </div>

      </div><!-- end main content -->

      <!-- ── SIDEBAR ── -->
      <aside>

        <!-- Book Now CTA — paid listings with booking enabled -->
        <?php if ($bookingEnabled): ?>
        <div class="listing-widget" style="background:rgba(0,168,120,0.06);border-color:rgba(0,168,120,0.35);">
          <a href="<?= SITE_URL ?>/booking?slug=<?= e($l['slug']) ?>"
             class="btn btn-primary btn-full"
             style="font-size:1rem;padding:0.85rem 1rem;font-weight:700;letter-spacing:0.02em;">
            📅 <?= t('Book Now','Réserver maintenant') ?>
          </a>
          <p style="font-size:0.72rem;color:var(--muted-2);text-align:center;margin-top:0.5rem;margin-bottom:0;">
            <?= t('Request an appointment or booking with this business.','Demandez un rendez-vous ou une réservation auprès de cette entreprise.') ?>
          </p>
        </div>
        <?php endif; ?>

        <!-- Contact -->
        <div class="listing-widget">
          <h4>📞 <?= t('Contact','Contact') ?></h4>
          <?php if ($l['phone']): ?>
            <div class="contact-item">
              <span class="contact-icon">📞</span>
              <a href="tel:<?= e($l['phone']) ?>" class="track-click" data-subtype="phone_click" style="color:var(--muted);"><?= e($l['phone']) ?></a>
            </div>
          <?php endif; ?>
          <?php if ($l['whatsapp']): ?>
            <div class="contact-item">
              <span class="contact-icon">💬</span>
              <a href="https://wa.me/<?= e(preg_replace('/\D/','',$l['whatsapp'])) ?>" target="_blank" class="track-click" data-subtype="whatsapp_click" style="color:#25D366;">WhatsApp</a>
            </div>
          <?php endif; ?>
          <?php if ($l['email']): ?>
            <div class="contact-item">
              <span class="contact-icon">✉️</span>
              <a href="#enquiry-form"
                 onclick="document.getElementById('enquiry-form')?.scrollIntoView({behavior:'smooth'});document.getElementById('enquiry-name')?.focus();"
                 style="color:var(--green);">
                <?= t('Send a Message →','Envoyer un Message →') ?>
              </a>
            </div>
          <?php endif; ?>
          <?php if ($l['website']): ?>
            <div class="contact-item">
              <span class="contact-icon">🌐</span>
              <a href="<?= e($l['website']) ?>" target="_blank" rel="noopener" class="track-click" data-subtype="website_click" style="color:var(--green);">
                <?= e(parse_url($l['website'], PHP_URL_HOST) ?? $l['website']) ?>
              </a>
            </div>
          <?php endif; ?>
          <?php if ($l['facebook']): ?>
            <div class="contact-item">
              <span class="contact-icon">📘</span>
              <a href="<?= e($l['facebook']) ?>" target="_blank" style="color:var(--muted);">Facebook</a>
            </div>
          <?php endif; ?>
          <?php if (!empty($l['tiktok'])): ?>
            <div class="contact-item">
              <span class="contact-icon">🎵</span>
              <a href="<?= e($l['tiktok']) ?>" target="_blank" style="color:var(--muted);">TikTok</a>
            </div>
          <?php endif; ?>
          <?php if (!empty($l['instagram'])): ?>
            <div class="contact-item">
              <span class="contact-icon">📷</span>
              <a href="<?= e($l['instagram']) ?>" target="_blank" style="color:var(--muted);">Instagram</a>
            </div>
          <?php endif; ?>
          <?php if ($l['address']): ?>
            <div class="contact-item">
              <span class="contact-icon">📍</span>
              <span style="color:var(--muted);"><?= e($l['address']) ?></span>
            </div>
          <?php endif; ?>
        </div>

        <!-- Location -->
        <div class="listing-widget">
          <h4>📍 <?= t('Location','Localisation') ?></h4>
          <p style="color:var(--muted);font-size:0.875rem;"><?= e($l['loc_en']) ?>, Cameroon</p>
          <?php if ($l['lat'] && $l['lng']): ?>
            <div style="border-radius:10px;overflow:hidden;margin-top:0.75rem;">
              <iframe src="https://www.google.com/maps?q=<?= $l['lat'] ?>,<?= $l['lng'] ?>&output=embed"
                      width="100%" height="180" style="border:none;display:block;" loading="lazy"></iframe>
            </div>
          <?php elseif ($l['address']): ?>
            <div style="border-radius:10px;overflow:hidden;margin-top:0.75rem;">
              <iframe src="https://www.google.com/maps?q=<?= urlencode($l['address'] . ', ' . $l['loc_en'] . ', Cameroon') ?>&output=embed"
                      width="100%" height="180" style="border:none;display:block;" loading="lazy"></iframe>
            </div>
          <?php endif; ?>
          <a href="<?= SITE_URL ?>/location/<?= e($l['loc_slug']) ?>" class="btn btn-outline btn-sm" style="margin-top:0.75rem;display:inline-flex;">
            <?= t('More in','Plus à') ?> <?= e($l['loc_en']) ?> →
          </a>
        </div>

        <!-- Share -->
        <div class="listing-widget">
          <h4>🔗 <?= t('Share this Listing','Partager cette Annonce') ?></h4>
          <div style="display:flex;flex-direction:column;gap:0.5rem;">
            <button onclick="shareTikTok('<?= e(addslashes($l['title'])) ?>', window.location.href)"
                    class="btn btn-sm" style="background:rgba(0,0,0,0.4);color:#fff;border:1px solid rgba(255,255,255,0.15);display:flex;align-items:center;gap:0.6rem;justify-content:center;">
              <svg width="15" height="15" viewBox="0 0 24 24" fill="white"><path d="M19.59 6.69a4.83 4.83 0 01-3.77-4.25V2h-3.45v13.67a2.89 2.89 0 01-2.88 2.5 2.89 2.89 0 01-2.89-2.89 2.89 2.89 0 012.89-2.89c.28 0 .54.04.79.1V9.01a6.33 6.33 0 00-.79-.05 6.34 6.34 0 00-6.34 6.34 6.34 6.34 0 006.34 6.34 6.34 6.34 0 006.33-6.34V8.69a8.18 8.18 0 004.78 1.52V6.74a4.85 4.85 0 01-1.01-.05z"/></svg>
              TikTok
            </button>
            <button onclick="shareInstagram('<?= e(addslashes($l['title'])) ?>', window.location.href)"
                    class="btn btn-sm" style="background:linear-gradient(135deg,rgba(131,58,180,0.25),rgba(253,29,29,0.25),rgba(252,176,69,0.25));color:#fff;border:1px solid rgba(255,255,255,0.15);display:flex;align-items:center;gap:0.6rem;justify-content:center;">
              <svg width="15" height="15" viewBox="0 0 24 24" fill="white"><path d="M12 2.163c3.204 0 3.584.012 4.85.07 3.252.148 4.771 1.691 4.919 4.919.058 1.265.069 1.645.069 4.849 0 3.205-.012 3.584-.069 4.849-.149 3.225-1.664 4.771-4.919 4.919-1.266.058-1.644.07-4.85.07-3.204 0-3.584-.012-4.849-.07-3.26-.149-4.771-1.699-4.919-4.92-.058-1.265-.07-1.644-.07-4.849 0-3.204.013-3.583.07-4.849.149-3.227 1.664-4.771 4.919-4.919 1.266-.057 1.645-.069 4.849-.069zm0-2.163c-3.259 0-3.667.014-4.947.072-4.358.2-6.78 2.618-6.98 6.98-.059 1.281-.073 1.689-.073 4.948 0 3.259.014 3.668.072 4.948.2 4.358 2.618 6.78 6.98 6.98 1.281.058 1.689.072 4.948.072 3.259 0 3.668-.014 4.948-.072 4.354-.2 6.782-2.618 6.979-6.98.059-1.28.073-1.689.073-4.948 0-3.259-.014-3.667-.072-4.947-.196-4.354-2.617-6.78-6.979-6.98-1.281-.059-1.69-.073-4.949-.073zm0 5.838c-3.403 0-6.162 2.759-6.162 6.162s2.759 6.163 6.162 6.163 6.162-2.759 6.162-6.163c0-3.403-2.759-6.162-6.162-6.162zm0 10.162c-2.209 0-4-1.79-4-4 0-2.209 1.791-4 4-4s4 1.791 4 4c0 2.21-1.791 4-4 4zm6.406-11.845c-.796 0-1.441.645-1.441 1.44s.645 1.44 1.441 1.44c.795 0 1.439-.645 1.439-1.44s-.644-1.44-1.439-1.44z"/></svg>
              Instagram
            </button>
            <button onclick="shareFacebook(window.location.href)"
                    class="btn btn-sm" style="background:rgba(24,119,242,0.15);color:#1877f2;border:1px solid rgba(24,119,242,0.25);display:flex;align-items:center;gap:0.6rem;justify-content:center;">
              <svg width="15" height="15" viewBox="0 0 24 24" fill="#1877f2"><path d="M24 12.073c0-6.627-5.373-12-12-12s-12 5.373-12 12c0 5.99 4.388 10.954 10.125 11.854v-8.385H7.078v-3.47h3.047V9.43c0-3.007 1.792-4.669 4.533-4.669 1.312 0 2.686.235 2.686.235v2.953H15.83c-1.491 0-1.956.925-1.956 1.874v2.25h3.328l-.532 3.47h-2.796v8.385C19.612 23.027 24 18.062 24 12.073z"/></svg>
              Facebook
            </button>
            <button id="copy-link-btn" onclick="copyLink(window.location.href)"
                    class="btn btn-outline btn-sm" style="display:flex;align-items:center;gap:0.6rem;justify-content:center;">
              📋 <?= t('Copy Link','Copier le lien') ?>
            </button>
          </div>
        </div>

        <!-- Claim -->
        <?php if (!$l['user_id'] || !$cu || $l['user_id'] != $cu['id']): ?>
        <div class="listing-widget" style="background:rgba(245,200,66,0.03);border-color:rgba(245,200,66,0.15);">
          <h4 style="font-size:0.9rem;"><?= t('Is this your business?','Est-ce votre entreprise ?') ?></h4>
          <p style="font-size:0.8rem;color:var(--muted-2);margin-bottom:0.75rem;line-height:1.5;">
            <?= t('Claim ownership to manage your listing.','Revendiquez la propriété pour gérer votre annonce.') ?>
          </p>
          <a href="<?= SITE_URL ?>/claim-listing?slug=<?= e($l['slug']) ?>" class="btn btn-outline btn-sm btn-full">
            🏢 <?= t('Claim this Listing','Revendiquer cette Annonce') ?>
          </a>
        </div>
        <?php endif; ?>

        <!-- Owner actions -->
        <?php if ($cu && ($cu['id'] == $l['user_id'] || isAdmin())): ?>
        <div class="listing-widget">
          <h4><?= t('Manage Listing','Gérer l\'annonce') ?></h4>
          <a href="<?= SITE_URL ?>/edit-listing?id=<?= $l['id'] ?>" class="btn btn-primary btn-full" style="margin-bottom:0.5rem;">
            <?= t('Edit Listing','Modifier l\'annonce') ?>
          </a>
          <?php if (!$l['featured']): ?>
            <a href="<?= SITE_URL ?>/upgrade-listing?listing_id=<?= $l['id'] ?>" class="btn btn-full" style="background:rgba(245,200,66,0.15);color:var(--yellow);border:1px solid rgba(245,200,66,0.3);">
              ⭐ <?= t('Upgrade to Featured','Passer à la Vedette') ?>
            </a>
          <?php endif; ?>
        </div>
        <?php endif; ?>

      </aside>

    </div><!-- end listing-grid -->

    <!-- Similar listings -->
    <?php if ($similar): ?>
      <div style="margin-top:4rem;">
        <h3 style="font-family:'Fraunces',serif;font-size:1.5rem;margin-bottom:1.5rem;"><?= t('Similar Businesses','Entreprises similaires') ?></h3>
        <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(220px,1fr));gap:1rem;">
          <?php foreach ($similar as $s): ?>
            <?php $catLabel = $isFr ? ($s['cat_fr'] ?? $s['cat_en']) : $s['cat_en']; ?>
            <div style="background:var(--card);border:1px solid var(--border);border-radius:14px;overflow:hidden;display:flex;flex-direction:column;position:relative;transition:border-color .15s;" onmouseover="this.style.borderColor='var(--green)'" onmouseout="this.style.borderColor='var(--border)'">

              <!-- Cover image or category colour band -->
              <a href="<?= SITE_URL ?>/listing/<?= e($s['slug']) ?>" style="display:block;height:110px;overflow:hidden;text-decoration:none;flex-shrink:0;">
                <?php if ($s['cover_image']): ?>
                  <img src="<?= e(UPLOAD_URL . $s['cover_image']) ?>" alt="<?= e($s['title']) ?>"
                       style="width:100%;height:100%;object-fit:cover;">
                <?php else: ?>
                  <div style="width:100%;height:100%;background:rgba(0,168,120,0.12);display:flex;align-items:center;justify-content:center;font-size:2.5rem;">
                    <?= $s['cat_icon'] ?>
                  </div>
                <?php endif; ?>
              </a>

              <!-- Fav button — top-right overlay -->
              <?php
                $favItemType = 'listing';
                $favItemId   = (int)$s['id'];
                $_simFavLoggedIn = isLoggedIn();
                $_simFavSaved    = false;
                if ($_simFavLoggedIn) {
                    try {
                        $chkSim = db()->prepare("SELECT id FROM user_favourites WHERE user_id=? AND item_type='listing' AND item_id=? LIMIT 1");
                        $chkSim->execute([(int)currentUser()['id'], $favItemId]);
                        $_simFavSaved = (bool)$chkSim->fetch();
                    } catch (Exception $e) {}
                }
              ?>
              <div style="position:absolute;top:8px;right:8px;">
                <?php if ($_simFavLoggedIn): ?>
                  <button class="fav-heart-btn <?= $_simFavSaved ? 'is-saved' : '' ?>"
                          data-item-type="listing"
                          data-item-id="<?= $favItemId ?>"
                          data-fav-id="0"
                          data-csrf="<?= csrf() ?>"
                          aria-label="<?= t('Save','Enregistrer') ?>"
                          title="<?= $_simFavSaved ? t('Saved','Enregistré') : t('Save','Enregistrer') ?>"
                          style="width:32px;height:32px;font-size:0.85rem;">
                    <span class="fav-heart-icon"><?= $_simFavSaved ? '❤️' : '🤍' ?></span>
                  </button>
                <?php else: ?>
                  <a href="<?= SITE_URL ?>/login?redirect=<?= urlencode('/listing/' . $s['slug']) ?>"
                     class="fav-heart-btn" title="<?= t('Sign in to save','Connectez-vous pour enregistrer') ?>"
                     style="width:32px;height:32px;font-size:0.85rem;">
                    <span class="fav-heart-icon">🤍</span>
                  </a>
                <?php endif; ?>
              </div>

              <!-- Logo badge over cover -->
              <?php if ($s['logo']): ?>
              <div style="position:absolute;top:80px;left:12px;width:40px;height:40px;border-radius:8px;overflow:hidden;border:2px solid var(--card);background:var(--card);">
                <img src="<?= e(UPLOAD_URL . $s['logo']) ?>" alt="" style="width:100%;height:100%;object-fit:cover;">
              </div>
              <?php endif; ?>

              <!-- Card body -->
              <div style="padding:<?= $s['logo'] ? '0.6rem 0.9rem 0.9rem 3.6rem' : '0.75rem 0.9rem 0.9rem' ?>;">
                <?php if ($s['premium_star']): ?>
                  <span style="font-size:0.62rem;font-weight:700;letter-spacing:.05em;text-transform:uppercase;color:#fcd116;display:block;margin-bottom:0.2rem;">⭐ Premium</span>
                <?php elseif ($s['featured']): ?>
                  <span style="font-size:0.62rem;font-weight:600;letter-spacing:.05em;text-transform:uppercase;color:var(--green);display:block;margin-bottom:0.2rem;"><?= t('Featured','Mis en avant') ?></span>
                <?php endif; ?>
                <a href="<?= SITE_URL ?>/listing/<?= e($s['slug']) ?>" style="text-decoration:none;">
                  <div style="font-weight:600;font-size:0.9rem;color:var(--white);line-height:1.3;margin-bottom:0.25rem;"><?= e($s['title']) ?></div>
                </a>
                <div style="font-size:0.75rem;color:var(--muted);margin-bottom:0.4rem;"><?= e($catLabel) ?> · <?= e($s['loc_en']) ?></div>
                <?php if ((float)$s['avg_rating'] > 0): ?>
                  <div style="font-size:0.75rem;color:var(--yellow);">
                    <?= str_repeat('⭐', (int)round((float)$s['avg_rating'])) ?>
                    <span style="color:var(--muted);margin-left:0.2rem;"><?= $s['avg_rating'] ?> (<?= (int)$s['review_count'] ?>)</span>
                  </div>
                <?php endif; ?>
              </div>

            </div>
          <?php endforeach; ?>
        </div>
      </div>
    <?php endif; ?>

  </div>
</section>

<!-- TikTok share modal -->
<div id="tiktok-share-modal" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,0.8);z-index:600;align-items:center;justify-content:center;padding:1rem;">
  <div style="background:#122B1C;border:1px solid var(--border);border-radius:16px;padding:2rem;width:100%;max-width:420px;">
    <h3 style="font-family:'Fraunces',serif;font-weight:700;margin-bottom:1rem;">TikTok</h3>
    <ol style="list-style:decimal;padding-left:1.25rem;display:flex;flex-direction:column;gap:0.5rem;margin-bottom:1.25rem;">
      <li style="font-size:0.85rem;color:var(--muted);"><?= t('Caption copied to clipboard','Légende copiée dans le presse-papiers') ?></li>
      <li style="font-size:0.85rem;color:var(--muted);"><?= t('Open TikTok and record a video','Ouvrez TikTok et enregistrez une vidéo') ?></li>
      <li style="font-size:0.85rem;color:var(--muted);"><?= t('Paste the caption and post','Collez la légende et publiez') ?></li>
    </ol>
    <textarea id="tiktok-share-text" rows="3" readonly style="width:100%;background:rgba(255,255,255,0.04);border:1px solid var(--border);border-radius:6px;color:rgba(255,255,255,0.7);font-size:0.8rem;padding:0.75rem;resize:none;margin-bottom:1rem;"></textarea>
    <div style="display:flex;gap:0.75rem;">
      <a href="https://www.tiktok.com/" target="_blank" rel="noopener" style="flex:1;display:flex;align-items:center;justify-content:center;background:#000;color:#fff;padding:0.75rem;border-radius:6px;text-decoration:none;font-size:0.875rem;font-weight:500;">Open TikTok</a>
      <button onclick="document.getElementById('tiktok-share-modal').style.display='none'" class="btn btn-outline" style="flex:1;"><?= t('Close','Fermer') ?></button>
    </div>
  </div>
</div>

<!-- Instagram share modal -->
<div id="instagram-share-modal" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,0.8);z-index:600;align-items:center;justify-content:center;padding:1rem;">
  <div style="background:#122B1C;border:1px solid var(--border);border-radius:16px;padding:2rem;width:100%;max-width:420px;">
    <h3 style="font-family:'Fraunces',serif;font-weight:700;margin-bottom:1rem;">Instagram</h3>
    <p style="font-size:0.85rem;color:var(--muted);margin-bottom:1rem;"><?= t('Link copied! Here\'s how to share on Instagram:','Lien copié ! Voici comment partager sur Instagram :') ?></p>
    <ol style="list-style:decimal;padding-left:1.25rem;display:flex;flex-direction:column;gap:0.5rem;margin-bottom:1.5rem;">
      <li style="font-size:0.85rem;color:var(--muted);"><?= t('Open Instagram on your phone','Ouvrez Instagram sur votre téléphone') ?></li>
      <li style="font-size:0.85rem;color:var(--muted);"><?= t('Add to your bio link or Stories link sticker','Ajoutez à votre lien bio ou autocollant Stories') ?></li>
    </ol>
    <div style="display:flex;gap:0.75rem;">
      <a href="https://www.instagram.com/" target="_blank" rel="noopener" style="flex:1;display:flex;align-items:center;justify-content:center;background:linear-gradient(135deg,#833ab4,#fd1d1d,#fcb045);color:#fff;padding:0.75rem;border-radius:6px;text-decoration:none;font-size:0.875rem;font-weight:500;">Open Instagram</a>
      <button onclick="document.getElementById('instagram-share-modal').style.display='none'" class="btn btn-outline" style="flex:1;"><?= t('Close','Fermer') ?></button>
    </div>
  </div>
</div>

<?php if (isLoggedIn()): ?>
<script>
(function(){
  const CSRF = '<?= csrf() ?>';
  const API  = '<?= SITE_URL ?>/api/review-actions.php';

  window.castVote = function(rid, vote) {
    const fd = new FormData();
    fd.append('csrf',      CSRF);
    fd.append('action',    'vote');
    fd.append('review_id', rid);
    fd.append('vote',      vote);

    fetch(API, { method:'POST', body:fd })
      .then(r => r.json())
      .then(data => {
        if (!data.ok) return;
        const h  = document.getElementById('h-'  + rid);
        const nh = document.getElementById('nh-' + rid);
        if (h)  h.textContent  = data.helpful;
        if (nh) nh.textContent = data.not_helpful;
        // Highlight active vote button
        const card = document.querySelector('[data-rid="' + rid + '"]');
        if (card) {
          card.querySelectorAll('.vote-btn').forEach(function(b) {
            const type = b.dataset.type;
            const active = (vote === 1 && type === 'helpful') || (vote === -1 && type === 'not_helpful');
            b.style.borderColor = active ? 'var(--green)' : 'var(--border)';
            b.style.color       = active ? 'var(--green)' : 'var(--muted)';
          });
        }
      });
  };
})();
</script>
<?php endif; ?>

<script>
(function(){
  var LID = <?= (int)$l['id'] ?>;
  var TRACK_URL = '<?= SITE_URL ?>/api/track';
  document.querySelectorAll('.track-click').forEach(function(el) {
    el.addEventListener('click', function() {
      var sub = el.getAttribute('data-subtype') || '';
      if (!sub) return;
      fetch(TRACK_URL, {
        method: 'POST',
        headers: {'Content-Type':'application/json'},
        body: JSON.stringify({
          entity_type: 'listing',
          entity_id: LID,
          page_context: 'listing',
          event_subtype: sub
        }),
        keepalive: true
      }).catch(function(){});
    });
  });
})();
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
