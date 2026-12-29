<?php
/**
 * Product Detail Page
 * Shows item details, seller info, inquiry submission, and suspicious listing reporting.
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/helpers.php';

$pdo = get_db();
$user = current_user();
$productId = (int)($_GET['id'] ?? $_POST['product_id'] ?? 0);

$stmt = $pdo->prepare(
    "SELECT p.*, c.category_name, u.user_id AS seller_user_id, u.full_name AS seller_name,
            u.phone AS seller_phone, u.campus_location AS seller_zone, u.is_verified AS seller_verified,
            u.bio AS seller_bio, u.created_at AS seller_joined
     FROM products p
     JOIN categories c ON p.category_id = c.category_id
     JOIN users u ON p.seller_id = u.user_id
     WHERE p.product_id = ? AND u.status = 'active' LIMIT 1"
);
$stmt->execute([$productId]);
$product = $stmt->fetch();

if (!$product || ($product['status'] === 'removed' && (!$user || $user['role'] !== 'admin'))) {
    http_response_code(404);
    $pageTitle = 'Listing Not Found';
    require_once __DIR__ . '/../includes/header.php';
    echo '<div class="container mt-2"><div class="empty-state"><h2>Listing Not Found</h2><p>This item may have been removed or does not exist.</p><a href="index.php" class="btn btn-primary">Back to Marketplace</a></div></div>';
    require_once __DIR__ . '/../includes/footer.php';
    exit;
}

// Handle POST actions: send inquiry or report listing
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';

    if ($action === 'send_inquiry') {
        $buyer = require_login();
        if ((int)$buyer['user_id'] === (int)$product['seller_id']) {
            set_flash('warning', 'You cannot send an enquiry on your own listing.');
            redirect_to('product.php?id=' . $productId);
        }

        $blockCheck = is_chat_blocked($pdo, (int)$buyer['user_id'], (int)$product['seller_id']);
        if ($blockCheck['blocked']) {
            set_flash('error', $blockCheck['by_me']
                ? 'You blocked messaging with this seller. Unblock them from Messages to send an enquiry.'
                : 'You cannot send an enquiry to this seller because they blocked messaging.');
            redirect_to('product.php?id=' . $productId);
        }

        $msgText = trim((string)($_POST['message'] ?? ''));
        if (mb_strlen($msgText) < 5 || mb_strlen($msgText) > 2000) {
            set_flash('error', 'Enquiry message must be between 5 and 2,000 characters.');
            redirect_to('product.php?id=' . $productId);
        }

        $allowContacts = has_paid_order_between($pdo, (int)$buyer['user_id'], (int)$product['seller_id'], $productId);
        $filtered = sanitize_offplatform_contact($msgText, $allowContacts);
        $msgText = $filtered['text'];

        $pdo->beginTransaction();
        try {
            // Check if buyer already has an open/responded inquiry for this product
            $existing = $pdo->prepare('SELECT inquiry_id FROM inquiries WHERE buyer_id = ? AND product_id = ? ORDER BY inquiry_id DESC LIMIT 1');
            $existing->execute([(int)$buyer['user_id'], $productId]);
            $inquiryId = $existing->fetchColumn();

            if (!$inquiryId) {
                $inqIns = $pdo->prepare('INSERT INTO inquiries (buyer_id, product_id, message, status) VALUES (?, ?, ?, ?)');
                $inqIns->execute([(int)$buyer['user_id'], $productId, $msgText, 'open']);
                $inquiryId = (int)$pdo->lastInsertId();
            }

            $msgIns = $pdo->prepare(
                'INSERT INTO messages (inquiry_id, sender_id, receiver_id, product_id, message_text, is_read)
                 VALUES (?, ?, ?, ?, ?, 0)'
            );
            $msgIns->execute([$inquiryId, (int)$buyer['user_id'], (int)$product['seller_id'], $productId, $msgText]);

            $pdo->commit();
            if ($filtered['redacted']) {
                set_flash('warning', 'Enquiry sent! Numbers, spelled-out numbers, and external links are blocked in chat until an order is paid on MSU Plug.');
            } else {
                set_flash('success', 'Your enquiry has been sent to ' . pii_decrypt($product['seller_name']) . '. Check Messages for replies.');
            }
            redirect_to('messages.php?inquiry=' . $inquiryId);
        } catch (Throwable $e) {
            $pdo->rollBack();
            set_flash('error', 'Could not send enquiry. Please try again.');
            redirect_to('product.php?id=' . $productId);
        }
    }

    if ($action === 'report_listing') {
        $reporter = require_login();
        $reason = trim((string)($_POST['reason'] ?? ''));
        $details = mb_substr(trim((string)($_POST['details'] ?? '')), 0, 1000);

        if ($reason === '' || mb_strlen($reason) > 120) {
            set_flash('error', 'Please select a valid reason for reporting this listing.');
            redirect_to('product.php?id=' . $productId);
        }

        $repStmt = $pdo->prepare('INSERT INTO reports (reporter_id, product_id, reason, details, status) VALUES (?, ?, ?, ?, ?)');
        $repStmt->execute([(int)$reporter['user_id'], $productId, $reason, $details, 'pending']);

        set_flash('success', 'Thank you. Your report has been submitted for administrator review.');
        redirect_to('product.php?id=' . $productId);
    }

    if ($action === 'reserve_order') {
        $buyer = require_login();
        if ((int)$buyer['user_id'] === (int)$product['seller_id']) {
            set_flash('warning', 'You cannot place an order on your own listing.');
            redirect_to('product.php?id=' . $productId);
        }
        if ($product['status'] !== 'available') {
            set_flash('warning', 'Only available items can be reserved.');
            redirect_to('product.php?id=' . $productId);
        }
        $meetup = trim((string)($_POST['meetup_location'] ?? $product['location']));
        if (!in_array($meetup, CAMPUS_LOCATIONS, true)) {
            $meetup = $product['location'];
        }
        $notes = sanitize_offplatform_contact(
            mb_substr(trim((string)($_POST['notes'] ?? '')), 0, 500),
            false
        )['text'];

        $pdo->beginTransaction();
        try {
            $freshStmt = $pdo->prepare('SELECT status FROM products WHERE product_id = ? LIMIT 1');
            $freshStmt->execute([$productId]);
            if ($freshStmt->fetchColumn() !== 'available') {
                $pdo->rollBack();
                set_flash('warning', 'This item is no longer available.');
                redirect_to('product.php?id=' . $productId);
            }

            $dupOrd = $pdo->prepare("SELECT order_id FROM orders WHERE buyer_id = ? AND product_id = ? AND status IN ('pending', 'confirmed') AND payment_status = 'unpaid' LIMIT 1");
            $dupOrd->execute([(int)$buyer['user_id'], $productId]);
            $existingOrderId = $dupOrd->fetchColumn();
            if ($existingOrderId) {
                $pdo->commit();
                if (!empty($_POST['pay_now'])) {
                    redirect_to('mpesa_pay.php?order_id=' . (int)$existingOrderId);
                }
                set_flash('info', 'You already have an active order for this item.');
                redirect_to('orders.php');
            }

            $ordIns = $pdo->prepare(
                'INSERT INTO orders (buyer_id, seller_id, product_id, agreed_price, meetup_location, notes, status, payment_status)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $ordIns->execute([(int)$buyer['user_id'], (int)$product['seller_id'], $productId, (float)$product['price'], $meetup, $notes, 'pending', 'unpaid']);
            $newOrderId = (int)$pdo->lastInsertId();
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            set_flash('error', 'Could not place order. Please try again.');
            redirect_to('product.php?id=' . $productId);
        }

        if (!empty($_POST['pay_now'])) {
            redirect_to('mpesa_pay.php?order_id=' . $newOrderId);
        }

        set_flash('success', 'Meetup reservation placed! Track it on your Orders page.');
        redirect_to('orders.php');
    }

    if ($action === 'quick_status') {
        $actor = require_login();
        if ((int)$actor['user_id'] !== (int)$product['seller_id'] && $actor['role'] !== 'admin') {
            set_flash('error', 'Only the seller can update this listing status.');
            redirect_to('product.php?id=' . $productId);
        }
        $nextStatus = (string)($_POST['status'] ?? '');
        if (in_array($nextStatus, ['available', 'sold'], true)) {
            $pdo->prepare('UPDATE products SET status = ? WHERE product_id = ?')->execute([$nextStatus, $productId]);
            set_flash('success', $nextStatus === 'sold'
                ? 'Listing marked as Sold.'
                : 'Listing relisted as Available.');
        }
        redirect_to('product.php?id=' . $productId);
    }

    if ($action === 'toggle_watchlist') {
        $saver = require_login();
        $existsStmt = $pdo->prepare('SELECT COUNT(*) FROM watchlist WHERE user_id = ? AND product_id = ?');
        $existsStmt->execute([(int)$saver['user_id'], $productId]);
        if ((int)$existsStmt->fetchColumn() > 0) {
            $pdo->prepare('DELETE FROM watchlist WHERE user_id = ? AND product_id = ?')->execute([(int)$saver['user_id'], $productId]);
            set_flash('info', 'Removed from your saved items.');
        } else {
            $pdo->prepare('INSERT INTO watchlist (user_id, product_id) VALUES (?, ?)')->execute([(int)$saver['user_id'], $productId]);
            set_flash('success', 'Item saved to your watchlist.');
        }
        redirect_to('product.php?id=' . $productId);
    }

    if ($action === 'confirm_meetup') {
        $buyer = require_login();
        $ordId = (int)($_POST['order_id'] ?? 0);
        $chk = $pdo->prepare("SELECT order_id, payment_status FROM orders WHERE order_id = ? AND buyer_id = ? AND product_id = ? AND status IN ('pending', 'confirmed') LIMIT 1");
        $chk->execute([$ordId, (int)$buyer['user_id'], $productId]);
        $ordRow = $chk->fetch();
        if ($ordRow) {
            if (($ordRow['payment_status'] ?? 'unpaid') !== 'paid') {
                set_flash('warning', 'Complete M-Pesa payment (or log in-person cash in Orders) before confirming the meetup.');
                redirect_to('mpesa_pay.php?order_id=' . $ordId);
            }
            $pdo->prepare("UPDATE orders SET status = 'completed' WHERE order_id = ?")->execute([$ordId]);
            set_flash('success', 'Meetup confirmed! You can now rate the seller from your Orders page.');
        }
        redirect_to('product.php?id=' . $productId);
    }

    if ($action === 'submit_offer') {
        $buyer = require_login();
        if ((int)$buyer['user_id'] === (int)$product['seller_id']) {
            set_flash('warning', 'You cannot send an offer on your own listing.');
            redirect_to('product.php?id=' . $productId);
        }
        if ($product['status'] !== 'available') {
            set_flash('warning', 'Offers can only be made on available items.');
            redirect_to('product.php?id=' . $productId);
        }
        if (isset($product['is_negotiable']) && (int)$product['is_negotiable'] === 0) {
            set_flash('warning', 'The seller marked this item as Fixed Price.');
            redirect_to('product.php?id=' . $productId);
        }
        $blockCheck = is_chat_blocked($pdo, (int)$buyer['user_id'], (int)$product['seller_id']);
        if ($blockCheck['blocked']) {
            set_flash('error', 'Messaging and offers are blocked between you and this seller.');
            redirect_to('product.php?id=' . $productId);
        }

        $offeredPrice = (float)($_POST['offered_price'] ?? 0);
        if ($offeredPrice <= 0 || $offeredPrice > 10000000) {
            set_flash('error', 'Please enter a valid offer price in KES.');
            redirect_to('product.php?id=' . $productId);
        }
        $meetup = trim((string)($_POST['meetup_location'] ?? $product['location']));
        if (!in_array($meetup, CAMPUS_LOCATIONS, true)) {
            $meetup = $product['location'];
        }
        $note = sanitize_offplatform_contact(
            mb_substr(trim((string)($_POST['offer_note'] ?? '')), 0, 300),
            false
        )['text'];

        // Cancel any earlier open offer by this buyer on the same listing before creating the fresh one
        $pdo->prepare("UPDATE offers SET status = 'cancelled', updated_at = ? WHERE product_id = ? AND buyer_id = ? AND status IN ('pending', 'countered')")
            ->execute([gmdate('Y-m-d H:i:s'), $productId, (int)$buyer['user_id']]);

        $nowUtc = gmdate('Y-m-d H:i:s');
        $pdo->prepare(
            'INSERT INTO offers (product_id, buyer_id, seller_id, offered_price, meetup_location, note, status, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $productId,
            (int)$buyer['user_id'],
            (int)$product['seller_id'],
            $offeredPrice,
            $meetup,
            $note !== '' ? $note : null,
            'pending',
            $nowUtc,
            $nowUtc,
        ]);

        set_flash('success', 'Your offer of ' . format_kes($offeredPrice) . ' has been sent to the seller!');
        redirect_to('product.php?id=' . $productId);
    }

    if ($action === 'accept_counter_offer') {
        $buyer = require_login();
        $offerId = (int)($_POST['offer_id'] ?? 0);
        $offStmt = $pdo->prepare("SELECT * FROM offers WHERE offer_id = ? AND buyer_id = ? AND product_id = ? AND status = 'countered' LIMIT 1");
        $offStmt->execute([$offerId, (int)$buyer['user_id'], $productId]);
        $offRow = $offStmt->fetch();
        if ($offRow && (float)($offRow['counter_price'] ?? 0) > 0) {
            $agreedPrice = (float)$offRow['counter_price'];
            $pdo->beginTransaction();
            try {
                $ordIns = $pdo->prepare(
                    'INSERT INTO orders (buyer_id, seller_id, product_id, agreed_price, meetup_location, notes, status, payment_status)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
                );
                $ordIns->execute([
                    (int)$buyer['user_id'],
                    (int)$offRow['seller_id'],
                    $productId,
                    $agreedPrice,
                    (string)$offRow['meetup_location'],
                    'Agreed via counter-offer' . (!empty($offRow['note']) ? ': ' . $offRow['note'] : ''),
                    'confirmed',
                    'unpaid',
                ]);
                $newOrderId = (int)$pdo->lastInsertId();
                $pdo->prepare("UPDATE offers SET status = 'accepted', order_id = ?, updated_at = ? WHERE offer_id = ?")
                    ->execute([$newOrderId, gmdate('Y-m-d H:i:s'), $offerId]);
                $pdo->commit();
                set_flash('success', 'Counter-offer accepted at ' . format_kes($agreedPrice) . '! Complete M-Pesa payment or manage your order.');
                redirect_to('mpesa_pay.php?order_id=' . $newOrderId);
            } catch (Throwable $e) {
                $pdo->rollBack();
                set_flash('error', 'Could not accept counter-offer. Please try again.');
            }
        }
        redirect_to('product.php?id=' . $productId);
    }

    if ($action === 'cancel_offer') {
        $buyer = require_login();
        $offerId = (int)($_POST['offer_id'] ?? 0);
        $pdo->prepare("UPDATE offers SET status = 'cancelled', updated_at = ? WHERE offer_id = ? AND buyer_id = ? AND product_id = ? AND status IN ('pending', 'countered')")
            ->execute([gmdate('Y-m-d H:i:s'), $offerId, (int)$buyer['user_id'], $productId]);
        set_flash('info', 'Your offer was cancelled.');
        redirect_to('product.php?id=' . $productId);
    }
}

$galleryImages = get_product_images($pdo, $productId, $product['image_path']);
$trustBreakdown = seller_trust_breakdown($pdo, (int)$product['seller_id']);

$scheme = is_https_request() ? 'https' : 'http';
$rawHost = (string)($_SERVER['HTTP_HOST'] ?? '127.0.0.1:8080');
$host = preg_replace('/[^a-zA-Z0-9.\-:]/', '', $rawHost) ?: '127.0.0.1:8080';
$shareUrl = $scheme . '://' . $host . '/product.php?id=' . $productId;
$whatsappShareUrl = 'https://wa.me/?text=' . rawurlencode('Check out "' . $product['title'] . '" (' . format_kes($product['price']) . ') on MSU Plug: ' . $shareUrl);

$buyerActiveOrder = null;
$buyerActiveOffer = null;
if ($user) {
    $aoStmt = $pdo->prepare("SELECT * FROM orders WHERE buyer_id = ? AND product_id = ? AND status IN ('pending', 'confirmed') ORDER BY order_id DESC LIMIT 1");
    $aoStmt->execute([(int)$user['user_id'], $productId]);
    $buyerActiveOrder = $aoStmt->fetch() ?: null;

    $ofStmt = $pdo->prepare("SELECT * FROM offers WHERE buyer_id = ? AND product_id = ? AND status IN ('pending', 'countered') ORDER BY offer_id DESC LIMIT 1");
    $ofStmt->execute([(int)$user['user_id'], $productId]);
    $buyerActiveOffer = $ofStmt->fetch() ?: null;
}

$sellerPendingOffersCount = 0;
if ($user && (int)$user['user_id'] === (int)$product['seller_id']) {
    $spStmt = $pdo->prepare("SELECT COUNT(*) FROM offers WHERE product_id = ? AND seller_id = ? AND status = 'pending'");
    $spStmt->execute([$productId, (int)$user['user_id']]);
    $sellerPendingOffersCount = (int)$spStmt->fetchColumn();
}

$isSaved = false;
if ($user) {
    $savedStmt = $pdo->prepare('SELECT COUNT(*) FROM watchlist WHERE user_id = ? AND product_id = ?');
    $savedStmt->execute([(int)$user['user_id'], $productId]);
    $isSaved = (int)$savedStmt->fetchColumn() > 0;
}

$ratingStmt = $pdo->prepare('SELECT AVG(rating) AS avg_rating, COUNT(*) AS cnt FROM reviews WHERE seller_id = ?');
$ratingStmt->execute([(int)$product['seller_id']]);
$sellerRating = $ratingStmt->fetch();

// Fetch other listings from same seller
$otherStmt = $pdo->prepare(
    "SELECT product_id, title, price, image_path, status
     FROM products
     WHERE seller_id = ? AND product_id != ? AND status IN ('available', 'reserved')
     ORDER BY created_at DESC LIMIT 3"
);
$otherStmt->execute([(int)$product['seller_id'], $productId]);
$otherListings = $otherStmt->fetchAll();

$pageTitle = $product['title'];
require_once __DIR__ . '/../includes/header.php';
?>

<div class="container">
    <nav class="breadcrumb" aria-label="Breadcrumb">
        <a href="index.php">Marketplace</a> &rsaquo;
        <a href="index.php?category=<?= (int)$product['category_id'] ?>"><?= e($product['category_name']) ?></a> &rsaquo;
        <span><?= e($product['title']) ?></span>
    </nav>

    <div class="detail-grid">
        <div>
            <div class="detail-image-wrap gallery-main" id="productGalleryMain">
                <img id="galleryMainImage" src="<?= e(product_image_url($galleryImages[0])) ?>" alt="<?= e($product['title']) ?>" data-open-lightbox style="cursor:zoom-in;">
                <?php if (count($galleryImages) > 1): ?>
                    <button type="button" class="gallery-nav gallery-prev" data-gallery-step="-1" aria-label="Previous photo">&lsaquo;</button>
                    <button type="button" class="gallery-nav gallery-next" data-gallery-step="1" aria-label="Next photo">&rsaquo;</button>
                <?php endif; ?>
                <?php if (count($galleryImages) > 1): ?>
                    <span class="gallery-counter" id="galleryCounter">1 / <?= count($galleryImages) ?></span>
                <?php endif; ?>
            </div>
            <?php if (count($galleryImages) > 1): ?>
                <div class="gallery-thumbs" aria-label="Product photo thumbnails">
                    <?php foreach ($galleryImages as $idx => $gImg): ?>
                        <button type="button"
                                class="gallery-thumb-btn <?= $idx === 0 ? 'active' : '' ?>"
                                data-gallery-src="<?= e(product_image_url($gImg)) ?>"
                                data-gallery-index="<?= $idx + 1 ?>"
                                data-gallery-total="<?= count($galleryImages) ?>"
                                aria-label="View photo <?= $idx + 1 ?>">
                            <img src="<?= e(product_image_url($gImg)) ?>" alt="Thumbnail <?= $idx + 1 ?>">
                        </button>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <div class="card mt-2">
                <h2 style="margin-top:0; font-size:1.15rem;">Item Description</h2>
                <p style="white-space:pre-line; margin-bottom:0;"><?= e($product['description']) ?></p>
            </div>
        </div>

        <aside style="display:flex; flex-direction:column; gap:1rem;">
            <div class="card">
                <div style="display:flex; justify-content:space-between; align-items:center; gap:0.5rem;">
                    <span class="badge <?= status_badge_class($product['status']) ?>"><?= e($product['status']) ?></span>
                    <div style="display:flex; align-items:center; gap:0.5rem;">
                        <span class="text-muted" style="font-size:0.82rem;">Posted <?= e(time_ago($product['created_at'])) ?></span>
                        <?php if ($user): ?>
                            <form method="post" action="product.php?id=<?= (int)$product['product_id'] ?>" style="margin:0;">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="toggle_watchlist">
                                <input type="hidden" name="product_id" value="<?= (int)$product['product_id'] ?>">
                                <button type="submit" class="btn btn-sm <?= $isSaved ? 'btn-primary' : 'btn-outline' ?>" style="border-radius:999px;">
                                    <?= $isSaved ? '&#9829; Saved' : '&#9825; Save' ?>
                                </button>
                            </form>
                        <?php endif; ?>
                    </div>
                </div>
                <h1 style="margin:0.55rem 0 0; font-size:1.45rem;"><?= e($product['title']) ?></h1>
                <?php $detailDiscountPct = discount_percent($product['price'], $product['compare_price'] ?? null); ?>
                <div style="display:flex; align-items:center; gap:0.55rem; flex-wrap:wrap; margin-top:0.45rem;">
                    <div class="detail-price" style="margin:0;"><?= format_kes($product['price']) ?></div>
                    <?php if ($detailDiscountPct > 0): ?>
                        <del class="deal-was-price" style="font-size:1rem;"><?= format_kes($product['compare_price']) ?></del>
                        <span class="discount-pill inline">-<?= $detailDiscountPct ?>% OFF</span>
                    <?php endif; ?>
                    <?php if (!empty($product['deal_label'])): ?>
                        <span class="discount-pill promo inline"><?= e($product['deal_label']) ?></span>
                    <?php endif; ?>
                    <?php if (!empty($product['is_negotiable']) && $product['status'] === 'available'): ?>
                        <span class="badge badge-neutral">Negotiable / Offers Open</span>
                    <?php endif; ?>
                </div>

                <div class="share-row">
                    <a href="<?= e($whatsappShareUrl) ?>" target="_blank" rel="noopener noreferrer" class="btn btn-sm btn-outline btn-pill">
                        Share on WhatsApp
                    </a>
                    <button type="button" class="btn btn-sm btn-outline btn-pill" data-copy-link="<?= e($shareUrl) ?>">
                        Copy link
                    </button>
                </div>

                <div class="spec-list">
                    <div class="spec-item">
                        <small>Category</small>
                        <strong><?= e($product['category_name']) ?></strong>
                    </div>
                    <div class="spec-item">
                        <small>Condition</small>
                        <strong><?= e($product['product_condition']) ?></strong>
                    </div>
                    <div class="spec-item">
                        <small>Pickup Zone</small>
                        <strong><?= e($product['location']) ?></strong>
                    </div>
                    <div class="spec-item">
                        <small>Listing ID</small>
                        <strong>#MSM-<?= str_pad((string)$product['product_id'], 4, '0', STR_PAD_LEFT) ?></strong>
                    </div>
                    <?php $stockQty = max(1, (int)($product['stock_qty'] ?? 1)); ?>
                    <div class="spec-item">
                        <small>Availability</small>
                        <strong>
                            <?php if ($product['status'] === 'sold'): ?>
                                Sold out
                            <?php elseif ($stockQty === 1): ?>
                                1 item (Single stock)
                            <?php else: ?>
                                <?= $stockQty ?> units available
                            <?php endif; ?>
                        </strong>
                    </div>
                </div>

                <?php if ($user && (int)$user['user_id'] === (int)$product['seller_id']): ?>
                    <div style="display:flex; gap:0.5rem; flex-wrap:wrap;">
                        <a href="listing_form.php?id=<?= (int)$product['product_id'] ?>" class="btn btn-primary" style="flex:1;">Edit My Listing</a>
                        <form method="post" action="product.php?id=<?= (int)$product['product_id'] ?>" style="margin:0;">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="quick_status">
                            <input type="hidden" name="product_id" value="<?= (int)$product['product_id'] ?>">
                            <?php if ($product['status'] !== 'sold'): ?>
                                <input type="hidden" name="status" value="sold">
                                <button type="submit" class="btn btn-accent">&#10003; Mark Sold</button>
                            <?php else: ?>
                                <input type="hidden" name="status" value="available">
                                <button type="submit" class="btn btn-outline">Relist Available</button>
                            <?php endif; ?>
                        </form>
                        <a href="dashboard.php" class="btn btn-outline">My Listings</a>
                    </div>
                    <?php if ($sellerPendingOffersCount > 0): ?>
                        <div class="safety-box mt-1" style="background:#fff7ed; border-color:#fed7aa; color:#9a3412;">
                            You have <strong><?= $sellerPendingOffersCount ?></strong> pending price offer<?= $sellerPendingOffersCount === 1 ? '' : 's' ?> on this item.
                            <a href="orders.php#offersSection" style="font-weight:700; margin-left:4px;">Review Offer &rarr;</a>
                        </div>
                    <?php endif; ?>
                <?php elseif ($product['status'] === 'sold'): ?>
                    <div class="alert alert-info">This item has already been marked as <strong>Sold</strong>.</div>
                <?php elseif ($user): ?>
                    <?php if ($buyerActiveOrder): ?>
                        <?php $activeOrdPaid = ($buyerActiveOrder['payment_status'] ?? 'unpaid') === 'paid'; ?>
                        <div class="safety-box mb-2" style="background:var(--primary-light); border-color:#b7d7c7; color:var(--text);">
                            <strong>Active Order #ORD-<?= str_pad((string)$buyerActiveOrder['order_id'], 4, '0', STR_PAD_LEFT) ?></strong>
                            <div class="text-muted" style="font-size:0.83rem; margin:0.2rem 0 0.6rem;">
                                Meetup: <strong><?= e($buyerActiveOrder['meetup_location']) ?></strong> &bull;
                                Payment: <strong><?= e(ucfirst($buyerActiveOrder['payment_status'] ?? 'unpaid')) ?></strong>
                                <?php if ($activeOrdPaid && !empty($buyerActiveOrder['meetup_code'])): ?>
                                    &bull; Meetup PIN: <strong><code><?= e($buyerActiveOrder['meetup_code']) ?></code></strong>
                                <?php endif; ?>
                            </div>
                            <div style="display:flex; gap:0.5rem; flex-wrap:wrap;">
                                <?php if ($activeOrdPaid): ?>
                                    <form method="post" action="product.php?id=<?= (int)$product['product_id'] ?>" style="display:inline;">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="confirm_meetup">
                                        <input type="hidden" name="order_id" value="<?= (int)$buyerActiveOrder['order_id'] ?>">
                                        <button type="submit" class="btn btn-sm btn-primary">&#10003; Confirm meetup happened</button>
                                    </form>
                                <?php else: ?>
                                    <a href="mpesa_pay.php?order_id=<?= (int)$buyerActiveOrder['order_id'] ?>" class="btn btn-sm btn-accent">Pay with M-Pesa</a>
                                    <a href="orders.php" class="btn btn-sm btn-outline">Manage in Orders</a>
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php endif; ?>
                    <?php if ($buyerActiveOffer): ?>
                        <div class="safety-box mb-2" style="background:#fff7ed; border-color:#fed7aa; color:#7c2d12;">
                            <?php if ($buyerActiveOffer['status'] === 'countered'): ?>
                                <strong>Seller Counter-Offer: <?= format_kes($buyerActiveOffer['counter_price']) ?></strong>
                                <div class="text-muted" style="font-size:0.82rem; margin:0.2rem 0 0.55rem;">
                                    Your original offer was <?= format_kes($buyerActiveOffer['offered_price']) ?>. Accept to lock in this deal and pay via M-Pesa.
                                </div>
                                <div style="display:flex; gap:0.5rem; flex-wrap:wrap;">
                                    <form method="post" action="product.php?id=<?= (int)$product['product_id'] ?>" style="margin:0;">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="accept_counter_offer">
                                        <input type="hidden" name="product_id" value="<?= (int)$product['product_id'] ?>">
                                        <input type="hidden" name="offer_id" value="<?= (int)$buyerActiveOffer['offer_id'] ?>">
                                        <button type="submit" class="btn btn-sm btn-primary">Accept <?= format_kes($buyerActiveOffer['counter_price']) ?> &amp; Pay</button>
                                    </form>
                                    <form method="post" action="product.php?id=<?= (int)$product['product_id'] ?>" style="margin:0;">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="cancel_offer">
                                        <input type="hidden" name="product_id" value="<?= (int)$product['product_id'] ?>">
                                        <input type="hidden" name="offer_id" value="<?= (int)$buyerActiveOffer['offer_id'] ?>">
                                        <button type="submit" class="btn btn-sm btn-outline">Decline</button>
                                    </form>
                                </div>
                            <?php else: ?>
                                <strong>Your Offer Pending: <?= format_kes($buyerActiveOffer['offered_price']) ?></strong>
                                <div class="text-muted" style="font-size:0.82rem; margin:0.2rem 0 0.55rem;">
                                    Waiting for the seller to accept or send a counter-offer.
                                </div>
                                <form method="post" action="product.php?id=<?= (int)$product['product_id'] ?>" style="margin:0;">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="cancel_offer">
                                    <input type="hidden" name="product_id" value="<?= (int)$product['product_id'] ?>">
                                    <input type="hidden" name="offer_id" value="<?= (int)$buyerActiveOffer['offer_id'] ?>">
                                    <button type="submit" class="btn btn-sm btn-outline">Withdraw Offer</button>
                                </form>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                    <form method="post" action="product.php?id=<?= (int)$product['product_id'] ?>">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="send_inquiry">
                        <input type="hidden" name="product_id" value="<?= (int)$product['product_id'] ?>">
                        <div class="form-group">
                            <label for="inquiryMessage">Send Enquiry to Seller</label>
                            <textarea id="inquiryMessage" name="message" rows="3" class="form-control" required
                                placeholder="Ask about availability, condition, or propose a campus meetup at Student Center / Main Gate..."></textarea>
                        </div>
                        <div style="display:flex; gap:0.5rem; flex-wrap:wrap;">
                            <button type="submit" class="btn btn-primary" style="flex:1;">Send Enquiry &amp; Chat</button>
                            <?php if ($product['status'] === 'available'): ?>
                                <?php if (!isset($product['is_negotiable']) || (int)$product['is_negotiable'] === 1): ?>
                                    <button type="button" class="btn btn-outline" data-open-modal="offerModal">Make an Offer</button>
                                <?php endif; ?>
                                <button type="button" class="btn btn-outline" data-open-modal="reserveModal">Request Meetup</button>
                                <button type="button" class="btn btn-accent" data-open-modal="mpesaOrderModal">Pay with M-Pesa</button>
                            <?php endif; ?>
                        </div>
                    </form>
                <?php else: ?>
                    <a href="login.php?next=<?= urlencode('product.php?id=' . $productId) ?>" class="btn btn-primary" style="width:100%;">
                        Log in to Enquire &amp; Message Seller
                    </a>
                <?php endif; ?>
            </div>

            <!-- Seller Card -->
            <div class="card">
                <div style="display:flex; justify-content:space-between; align-items:start; gap:0.5rem;">
                    <div>
                        <small class="text-muted">Seller Profile</small>
                        <h3 style="margin:0.15rem 0; font-size:1.05rem;">
                            <a href="seller.php?id=<?= (int)$product['seller_user_id'] ?>"><?= e_pii($product['seller_name']) ?></a>
                        </h3>
                        <div style="display:flex; gap:0.4rem; flex-wrap:wrap; margin-top:0.25rem; align-items:center;">
                            <?= render_trust_badge_with_breakdown($trustBreakdown) ?>
                            <?php if ($sellerRating && (int)$sellerRating['cnt'] > 0): ?>
                                <span class="badge badge-warning">&#9733; <?= number_format((float)$sellerRating['avg_rating'], 1) ?> (<?= (int)$sellerRating['cnt'] ?> review<?= (int)$sellerRating['cnt'] === 1 ? '' : 's' ?>)</span>
                            <?php endif; ?>
                        </div>
                    </div>
                    <?php if ((int)$product['seller_verified'] === 1): ?>
                        <span class="verified-badge">&#10003; Verified</span>
                    <?php endif; ?>
                </div>
                <?php
                $sellerPhoneUnlocked = $user && has_paid_order_between($pdo, (int)$user['user_id'], (int)$product['seller_user_id'], $productId);
                ?>
                <p class="text-muted" style="font-size:0.86rem; margin:0.4rem 0;">
                    Zone: <strong><?= e($product['seller_zone']) ?></strong>
                    <?php if ($sellerPhoneUnlocked): ?>
                        &bull; Phone: <strong><?= e_pii($product['seller_phone']) ?></strong>
                    <?php else: ?>
                        &bull; Phone: <strong><?= e(mask_phone_number(pii_decrypt($product['seller_phone']))) ?></strong>
                        <small>(unlocks after on-platform M-Pesa payment)</small>
                    <?php endif; ?>
                </p>
                <?php if (!empty($product['seller_bio'])): ?>
                    <p style="font-size:0.86rem; margin:0.4rem 0 0.75rem;"><?= e($product['seller_bio']) ?></p>
                <?php endif; ?>
                <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:0.5rem;">
                    <a href="seller.php?id=<?= (int)$product['seller_user_id'] ?>" class="btn btn-sm btn-outline">View Seller Storefront</a>
                    <?php if ($user && (int)$user['user_id'] !== (int)$product['seller_id']): ?>
                        <button type="button" class="btn btn-sm btn-outline" data-open-modal="reportModal" style="color:var(--danger); border-color:#fecaca;">
                            Report Listing
                        </button>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Safety Tips -->
            <div class="safety-box">
                <strong>Campus Safety Reminder:</strong> Meet in daylight at public spots (Maseno Main Gate, Student Center, or Lecture Hall area). Inspect the item thoroughly before paying. Avoid sending advance payments to unverified accounts.
            </div>
        </aside>
    </div>

    <?php if (!empty($otherListings)): ?>
        <section class="mt-2">
            <h2 style="font-size:1.15rem;">More from <?= e_pii($product['seller_name']) ?></h2>
            <div class="product-grid">
                <?php foreach ($otherListings as $other): ?>
                    <article class="product-card">
                        <a href="product.php?id=<?= (int)$other['product_id'] ?>" class="product-thumb">
                            <img src="<?= e(product_image_url($other['image_path'])) ?>" alt="<?= e($other['title']) ?>">
                            <span class="badge <?= status_badge_class($other['status']) ?> badge-status"><?= e($other['status']) ?></span>
                        </a>
                        <div class="product-body">
                            <h3 class="product-title"><a href="product.php?id=<?= (int)$other['product_id'] ?>"><?= e($other['title']) ?></a></h3>
                            <div class="product-price"><?= format_kes($other['price']) ?></div>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>
        </section>
    <?php endif; ?>
</div>

<?php if ($user): ?>
<div class="modal-backdrop" id="reserveModal" role="dialog" aria-modal="true" aria-labelledby="reserveTitle">
    <div class="modal-card">
        <div style="display:flex; justify-content:space-between; align-items:center;">
            <h3 id="reserveTitle" style="margin:0;">Request Campus Meetup Order</h3>
            <button type="button" class="alert-close" data-close-modal>&times;</button>
        </div>
        <p class="text-muted" style="font-size:0.86rem;">
            Reserve <strong><?= e($product['title']) ?></strong> at <strong><?= format_kes($product['price']) ?></strong>. Meet in public, inspect first, then pay or log M-Pesa on-platform before handover.
        </p>
        <form method="post" action="product.php?id=<?= (int)$product['product_id'] ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="reserve_order">
            <input type="hidden" name="product_id" value="<?= (int)$product['product_id'] ?>">
            <div class="form-group">
                <label for="meetupZone">Preferred Campus Meetup Spot</label>
                <select id="meetupZone" name="meetup_location" class="form-control">
                    <?php foreach (CAMPUS_LOCATIONS as $loc): ?>
                        <option value="<?= e($loc) ?>" <?= $product['location'] === $loc ? 'selected' : '' ?>><?= e($loc) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group">
                <label for="orderNotes">Preferred Time / Notes</label>
                <textarea id="orderNotes" name="notes" rows="2" class="form-control" placeholder="e.g. Today afternoon at Student Center benches"></textarea>
            </div>
            <div style="display:flex; justify-content:flex-end; gap:0.5rem;">
                <button type="button" class="btn btn-outline" data-close-modal>Cancel</button>
                <button type="submit" class="btn btn-primary">Confirm Meetup Request</button>
            </div>
        </form>
    </div>
</div>

<div class="modal-backdrop" id="mpesaOrderModal" role="dialog" aria-modal="true" aria-labelledby="mpesaOrderTitle">
    <div class="modal-card">
        <div style="display:flex; justify-content:space-between; align-items:center;">
            <h3 id="mpesaOrderTitle" style="margin:0;">Checkout with M-Pesa</h3>
            <button type="button" class="alert-close" data-close-modal>&times;</button>
        </div>
        <p class="text-muted" style="font-size:0.86rem;">
            Pay <strong><?= format_kes($product['price']) ?></strong> via M-Pesa STK Push for <strong><?= e($product['title']) ?></strong>. Paying on-platform records your order, unlocks the seller&rsquo;s full phone number &amp; 6-digit meetup PIN, and qualifies for buyer reviews.
        </p>
        <form method="post" action="product.php?id=<?= (int)$product['product_id'] ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="reserve_order">
            <input type="hidden" name="product_id" value="<?= (int)$product['product_id'] ?>">
            <input type="hidden" name="pay_now" value="1">
            <div class="form-group">
                <label for="mpesaMeetupZone">Preferred Campus Pickup Spot</label>
                <select id="mpesaMeetupZone" name="meetup_location" class="form-control">
                    <?php foreach (CAMPUS_LOCATIONS as $loc): ?>
                        <option value="<?= e($loc) ?>" <?= $product['location'] === $loc ? 'selected' : '' ?>><?= e($loc) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group">
                <label for="mpesaOrderNotes">Pickup Note (optional)</label>
                <textarea id="mpesaOrderNotes" name="notes" rows="2" class="form-control" placeholder="e.g. Pickup at Student Center after class"></textarea>
            </div>
            <div style="display:flex; justify-content:flex-end; gap:0.5rem;">
                <button type="button" class="btn btn-outline" data-close-modal>Cancel</button>
                <button type="submit" class="btn btn-primary">Continue to M-Pesa</button>
            </div>
        </form>
    </div>
</div>

<div class="modal-backdrop" id="offerModal" role="dialog" aria-modal="true" aria-labelledby="offerModalTitle">
    <div class="modal-card">
        <div style="display:flex; justify-content:space-between; align-items:center;">
            <h3 id="offerModalTitle" style="margin:0;">Make a Price Offer</h3>
            <button type="button" class="alert-close" data-close-modal>&times;</button>
        </div>
        <p class="text-muted" style="font-size:0.86rem;">
            Listed price: <strong><?= format_kes($product['price']) ?></strong>. Propose a fair campus price for <strong><?= e($product['title']) ?></strong>:
        </p>
        <div class="offer-presets mb-1">
            <?php foreach ([10, 15, 20] as $pctOff): ?>
                <?php $presetPrice = max(1, (int)round(((float)$product['price']) * (1 - ($pctOff / 100)))); ?>
                <button type="button" class="btn btn-sm btn-outline" data-offer-preset="<?= $presetPrice ?>">
                    <?= format_kes($presetPrice) ?> (-<?= $pctOff ?>%)
                </button>
            <?php endforeach; ?>
        </div>
        <form method="post" action="product.php?id=<?= (int)$product['product_id'] ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="submit_offer">
            <input type="hidden" name="product_id" value="<?= (int)$product['product_id'] ?>">
            <div class="form-group">
                <label for="offeredPriceInput">Your Offer (KES)</label>
                <input type="number" id="offeredPriceInput" name="offered_price" class="form-control" min="1" max="10000000" step="1" value="<?= max(1, (int)round((float)$product['price'] * 0.9)) ?>" required>
            </div>
            <div class="form-group">
                <label for="offerMeetupZone">Preferred Campus Meetup Spot</label>
                <select id="offerMeetupZone" name="meetup_location" class="form-control">
                    <?php foreach (CAMPUS_LOCATIONS as $loc): ?>
                        <option value="<?= e($loc) ?>" <?= $product['location'] === $loc ? 'selected' : '' ?>><?= e($loc) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group">
                <label for="offerNoteInput">Note to Seller (optional, no phone numbers)</label>
                <textarea id="offerNoteInput" name="offer_note" rows="2" class="form-control" placeholder="e.g. Can pick up at Student Center today"></textarea>
            </div>
            <div style="display:flex; justify-content:flex-end; gap:0.5rem;">
                <button type="button" class="btn btn-outline" data-close-modal>Cancel</button>
                <button type="submit" class="btn btn-primary">Send Offer</button>
            </div>
        </form>
    </div>
</div>

<div class="modal-backdrop" id="reportModal" role="dialog" aria-modal="true" aria-labelledby="reportTitle">
    <div class="modal-card">
        <div style="display:flex; justify-content:space-between; align-items:center;">
            <h3 id="reportTitle" style="margin:0;">Report Suspicious Listing</h3>
            <button type="button" class="alert-close" data-close-modal>&times;</button>
        </div>
        <p class="text-muted" style="font-size:0.86rem;">Reports are reviewed by MSU Plug administrators to protect the campus community.</p>
        <form method="post" action="product.php?id=<?= (int)$product['product_id'] ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="report_listing">
            <input type="hidden" name="product_id" value="<?= (int)$product['product_id'] ?>">
            <div class="form-group">
                <label for="reportReason">Reason</label>
                <select id="reportReason" name="reason" class="form-control" required>
                    <option value="">Select a reason...</option>
                    <option value="Suspected fraud or scam">Suspected fraud or scam</option>
                    <option value="Misleading description or price">Misleading description or price</option>
                    <option value="Prohibited or unsafe item">Prohibited or unsafe item</option>
                    <option value="Item already sold / duplicate post">Item already sold / duplicate post</option>
                    <option value="Verify safety check">Other / Safety verification</option>
                </select>
            </div>
            <div class="form-group">
                <label for="reportDetails">Additional Details</label>
                <textarea id="reportDetails" name="details" rows="3" class="form-control" placeholder="Provide brief context for the moderator..."></textarea>
            </div>
            <div style="display:flex; justify-content:flex-end; gap:0.5rem;">
                <button type="button" class="btn btn-outline" data-close-modal>Cancel</button>
                <button type="submit" class="btn btn-danger">Submit Report</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<div class="lightbox-backdrop" id="galleryLightbox" role="dialog" aria-modal="true" aria-label="Product photo zoom viewer">
    <button type="button" class="lightbox-close" id="lightboxClose" aria-label="Close photo viewer">&times;</button>
    <?php if (count($galleryImages) > 1): ?>
        <button type="button" class="lightbox-nav lightbox-prev" id="lightboxPrev" aria-label="Previous photo">&lsaquo;</button>
        <button type="button" class="lightbox-nav lightbox-next" id="lightboxNext" aria-label="Next photo">&rsaquo;</button>
    <?php endif; ?>
    <div class="lightbox-stage">
        <img id="lightboxImage" src="<?= e(product_image_url($galleryImages[0])) ?>" alt="<?= e($product['title']) ?>">
    </div>
    <div class="lightbox-bar">
        <span id="lightboxCounter">1 / <?= count($galleryImages) ?></span>
        <button type="button" class="btn btn-sm btn-outline" id="lightboxZoomToggle" style="color:#fff; border-color:rgba(255,255,255,0.35);">Zoom In</button>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
