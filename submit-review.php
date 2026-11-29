<?php
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/notify.php';
requireLogin();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') redirect(SITE_URL . '/index.php');
verifyCsrf();

$listingId = (int)($_POST['listing_id'] ?? 0);
$rating    = (int)($_POST['rating'] ?? 0);
$comment   = trim($_POST['comment'] ?? '');
$u         = currentUser();

// Where to send the user back to (the business page)
$backSlug = '';
if ($listingId) {
    $bs = db()->prepare("SELECT slug FROM listings WHERE id = ?");
    $bs->execute([$listingId]);
    $backSlug = (string)($bs->fetchColumn() ?: '');
}
$backUrl = $backSlug ? SITE_URL . '/listing/' . $backSlug . '#review-form' : SITE_URL . '/listings.php';

// Reviews require a verified account
if (empty($u['verified'])) {
    flash('warning', t('Please verify your email before submitting a review.','Veuillez vérifier votre email avant de soumettre un avis.'));
    redirect(SITE_URL . '/resend-verify.php?next=' . urlencode($backUrl));
    exit;
}

if ($listingId && $rating >= 1 && $rating <= 5) {
    $st = db()->prepare("INSERT INTO reviews (listing_id, user_id, name, rating, comment, status) VALUES (?,?,?,?,?,'pending')");
    $st->execute([$listingId, $u['id'], $u['name'], $rating, $comment]);
    flash('success', t('Review submitted! It will appear after moderation.','Avis soumis ! Il apparaîtra après modération.'));

    // Notify listing owner of the new review (non-critical)
    try {
        $ls2 = db()->prepare("SELECT user_id, title, slug FROM listings WHERE id = ? LIMIT 1");
        $ls2->execute([$listingId]);
        $listing2 = $ls2->fetch();
        if ($listing2 && $listing2['user_id'] && (int)$listing2['user_id'] !== (int)$u['id']) {
            $stars = str_repeat('⭐', $rating);
            $reviewTitle = $listing2['title'];
            $reviewExcerpt = mb_substr($comment, 0, 100) . (mb_strlen($comment) > 100 ? '…' : '');
            dispatch_notification(
                (int)$listing2['user_id'],
                'bell',
                "New {$rating}-star review on {$reviewTitle}",
                "Nouvel avis {$stars} pour {$reviewTitle}",
                "{$u['name']} left a review: \"{$reviewExcerpt}\"",
                "{$u['name']} a laissé un avis.",
                '/listing/' . $listing2['slug'],
                'listing',
                $listingId,
                null  // always notify owner of reviews (no pref gating for this)
            );
            dispatch_notification(
                (int)$listing2['user_id'],
                'email',
                "New {$rating}-star review on {$reviewTitle}",
                "Nouvel avis {$stars} pour {$reviewTitle}",
                "{$u['name']} has left a {$rating}-star review on your listing \"{$reviewTitle}\":\n\n\"{$reviewExcerpt}\"\n\nYou can view and respond to reviews from your business dashboard.",
                "{$u['name']} a laissé un avis {$stars} pour votre annonce « {$reviewTitle} » :\n\n« {$reviewExcerpt} »\n\nVous pouvez consulter et répondre aux avis depuis votre tableau de bord.",
                '/listing/' . $listing2['slug'],
                'listing',
                $listingId,
                null  // no pref gating for review emails either
            );
        }
    } catch (Exception $e) { /* non-critical */ }
}

// Redirect back to listing
redirect($backSlug ? SITE_URL . '/listing/' . $backSlug . '#reviews' : SITE_URL . '/listings.php');
