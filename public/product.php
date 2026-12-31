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
            u.is_away AS seller_away, u.bio AS seller_bio, u.created_at AS seller_joined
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
    echo '<div class="container mt-2"><div class="empty-state"><h2>Listing Not Found</h2><p>This item may have been removed or does not exist.</p><a href="./" class="btn btn-primary">Back to Marketplace</a></div></div>';
    require_once __DIR__ . '/../includes/footer.php';
    exit;
}

// Handle POST actions: report listing, place M-Pesa order, quick status, watchlist, confirm meetup
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';

    if ($action === 'report_listing') {
        $reporter = require_login();
        $repRes = submit_safety_report(
            $pdo,
            (int)$reporter['user_id'],
            (string)($_POST['reason'] ?? ''),
            (string)($_POST['details'] ?? ''),
            $productId,
            (int)$product['seller_id'],
            null,
            !empty($_POST['also_block'])
        );
        set_flash($repRes['flash_type'], $repRes['message']);
        redirect_to('product?id=' . $productId);
    }

    if ($action === 'toggle_block_seller') {
        $actor = require_login();
        $actorId = (int)$actor['user_id'];
        $targetSellerId = (int)$product['seller_id'];
        $blkState = is_chat_blocked($pdo, $actorId, $targetSellerId);
        if ($blkState['by_me']) {
            unblock_user_account($pdo, $actorId, $targetSellerId);
            set_flash('success', 'Seller unblocked. You can order their listings again.');
        } else {
            $blkRes = block_user_account($pdo, $actorId, $targetSellerId, 'Blocked from listing #' . $productId);
            set_flash($blkRes['flash_type'], $blkRes['message']);
        }
        redirect_to('product?id=' . $productId);
    }

    if ($action === 'reserve_order') {
        $buyer = require_login();
        if ((int)$buyer['user_id'] === (int)$product['seller_id']) {
            set_flash('warning', 'You cannot place an order on your own listing.');
            redirect_to('product?id=' . $productId);
        }
        $blockCheck = is_chat_blocked($pdo, (int)$buyer['user_id'], (int)$product['seller_id']);
        if ($blockCheck['blocked']) {
            set_flash('error', $blockCheck['by_me']
                ? 'You blocked this seller. Unblock them to place an order.'
                : 'You cannot place an order with this seller because one of you blocked the other.');
            redirect_to('product?id=' . $productId);
        }
        if ((int)($product['seller_away'] ?? 0) === 1) {
            set_flash('warning', 'This seller currently has Away Mode enabled and has paused new orders.');
            redirect_to('product?id=' . $productId);
        }
        if ($product['status'] !== 'available') {
            set_flash('warning', 'Only available items can be ordered.');
            redirect_to('product?id=' . $productId);
        }
        $meetup = format_pickup_place($product['pickup_place'] ?? null, (string)$product['location']);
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
                redirect_to('product?id=' . $productId);
            }

            $dupOrd = $pdo->prepare("SELECT order_id FROM orders WHERE buyer_id = ? AND product_id = ? AND status IN ('pending', 'confirmed') AND payment_status = 'unpaid' LIMIT 1");
            $dupOrd->execute([(int)$buyer['user_id'], $productId]);
            $existingOrderId = $dupOrd->fetchColumn();
            if ($existingOrderId) {
                $pdo->commit();
                if (!empty($_POST['pay_now'])) {
                    redirect_to('mpesa_pay?order_id=' . (int)$existingOrderId);
                }
                set_flash('info', 'You already have an active order for this item.');
                redirect_to('orders');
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
            redirect_to('product?id=' . $productId);
        }

        if (!empty($_POST['pay_now'])) {
            redirect_to('mpesa_pay?order_id=' . $newOrderId);
        }

        set_flash('success', 'M-Pesa order started! Complete payment to unlock pickup PIN.');
        redirect_to('orders');
    }

    if ($action === 'quick_status') {
        $actor = require_login();
        if ((int)$actor['user_id'] !== (int)$product['seller_id'] && $actor['role'] !== 'admin') {
            set_flash('error', 'Only the seller can update this listing status.');
            redirect_to('product?id=' . $productId);
        }
        $nextStatus = (string)($_POST['status'] ?? '');
        if (in_array($nextStatus, ['available', 'sold'], true)) {
            $pdo->prepare('UPDATE products SET status = ? WHERE product_id = ?')->execute([$nextStatus, $productId]);
            set_flash('success', $nextStatus === 'sold'
                ? 'Listing marked as Sold.'
                : 'Listing relisted as Available.');
        }
        redirect_to('product?id=' . $productId);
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
        redirect_to('product?id=' . $productId);
    }

    if ($action === 'confirm_meetup') {
        $buyer = require_login();
        $ordId = (int)($_POST['order_id'] ?? 0);
        $chk = $pdo->prepare("SELECT order_id, payment_status FROM orders WHERE order_id = ? AND buyer_id = ? AND product_id = ? AND status IN ('pending', 'confirmed') LIMIT 1");
        $chk->execute([$ordId, (int)$buyer['user_id'], $productId]);
        $ordRow = $chk->fetch();
        if ($ordRow) {
            if (($ordRow['payment_status'] ?? 'unpaid') !== 'paid') {
                set_flash('warning', 'Complete M-Pesa payment before confirming pickup.');
                redirect_to('mpesa_pay?order_id=' . $ordId);
            }
            $stockRes = complete_order_and_update_stock($pdo, $ordId);
            $stockNote = $stockRes['marked_sold'] ? ' Listing automatically marked Sold.' : '';
            set_flash('success', 'Pickup confirmed!' . $stockNote . ' You have 48 hours to request a return if needed, or rate the seller in Orders.');
        }
        redirect_to('product?id=' . $productId);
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
if ($user) {
    $aoStmt = $pdo->prepare("SELECT * FROM orders WHERE buyer_id = ? AND product_id = ? AND status IN ('pending', 'confirmed') ORDER BY order_id DESC LIMIT 1");
    $aoStmt->execute([(int)$user['user_id'], $productId]);
    $buyerActiveOrder = $aoStmt->fetch() ?: null;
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
        <a href="./">Marketplace</a> &rsaquo;
        <a href="./?category=<?= (int)$product['category_id'] ?>"><?= e($product['category_name']) ?></a> &rsaquo;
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
                            <form method="post" action="product?id=<?= (int)$product['product_id'] ?>" style="margin:0;">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="toggle_watchlist">
                                <input type="hidden" name="product_id" value="<?= (int)$product['product_id'] ?>">
                                <button type="submit" class="btn btn-sm <?= $isSaved ? 'btn-primary' : 'btn-outline' ?>" style="border-radius:999px;">
                                    <?= $isSaved ? 'Saved' : 'Save' ?>
                                </button>
                            </form>
                        <?php endif; ?>
                    </div>
                </div>
                <h1 style="margin:0.55rem 0 0; font-size:1.45rem;"><?= e($product['title']) ?></h1>
                <div class="detail-price"><?= format_kes($product['price']) ?></div>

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
                        <small>University Pickup Place</small>
                        <strong><?= e(format_pickup_place($product['pickup_place'] ?? null, (string)$product['location'])) ?></strong>
                    </div>
                    <?php $stockQty = max(1, (int)($product['stock_qty'] ?? 1)); ?>
                    <div class="spec-item">
                        <small>Availability &amp; Returns</small>
                        <strong>
                            <?php if ($product['status'] === 'sold'): ?>
                                Sold out
                            <?php elseif ($stockQty === 1): ?>
                                1 item &bull; <?= RETURN_WINDOW_HOURS ?>h Return Policy
                            <?php else: ?>
                                <?= $stockQty ?> units &bull; <?= RETURN_WINDOW_HOURS ?>h Return Policy
                            <?php endif; ?>
                        </strong>
                    </div>
                </div>

                <?php $sellerBlockState = ($user && (int)$user['user_id'] !== (int)$product['seller_id']) ? is_chat_blocked($pdo, (int)$user['user_id'], (int)$product['seller_id']) : ['blocked' => false, 'by_me' => false, 'by_other' => false]; ?>
                <?php if ($user && (int)$user['user_id'] === (int)$product['seller_id']): ?>
                    <div style="display:flex; gap:0.5rem; flex-wrap:wrap;">
                        <a href="listing_form?id=<?= (int)$product['product_id'] ?>" class="btn btn-primary" style="flex:1;">Edit My Listing</a>
                        <form method="post" action="product?id=<?= (int)$product['product_id'] ?>" style="margin:0;">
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
                        <a href="dashboard" class="btn btn-outline">My Listings</a>
                    </div>
                <?php elseif ($product['status'] === 'sold'): ?>
                    <div class="alert alert-info">This item has already been marked as <strong>Sold</strong>.</div>
                <?php elseif ($sellerBlockState['blocked']): ?>
                    <div class="alert alert-warning">
                        <span><?= $sellerBlockState['by_me'] ? 'You blocked this seller. Unblock them below if you want to buy from them again.' : 'Ordering from this seller is unavailable.' ?></span>
                    </div>
                <?php elseif ((int)($product['seller_away'] ?? 0) === 1): ?>
                    <div class="alert alert-warning">
                        <span><strong>Seller Away:</strong> This seller has temporarily paused new orders. Check back soon.</span>
                    </div>
                <?php elseif ($user): ?>
                    <?php if ($buyerActiveOrder): ?>
                        <?php $activeOrdPaid = ($buyerActiveOrder['payment_status'] ?? 'unpaid') === 'paid'; ?>
                        <div class="safety-box mb-2" style="background:var(--primary-light); border-color:#b7d7c7; color:var(--text);">
                            <strong>Active Order #<?= (int)$buyerActiveOrder['order_id'] ?></strong>
                            <div class="text-muted" style="font-size:0.83rem; margin:0.2rem 0 0.6rem;">
                                Pickup: <strong><?= e($buyerActiveOrder['meetup_location']) ?></strong> &bull;
                                Payment: <strong><?= e(ucfirst($buyerActiveOrder['payment_status'] ?? 'unpaid')) ?></strong>
                                <?php if ($activeOrdPaid && !empty($buyerActiveOrder['meetup_code'])): ?>
                                    &bull; Pickup PIN: <strong><code><?= e($buyerActiveOrder['meetup_code']) ?></code></strong>
                                <?php endif; ?>
                            </div>
                            <div style="display:flex; gap:0.5rem; flex-wrap:wrap;">
                                <?php if ($activeOrdPaid): ?>
                                    <form method="post" action="product?id=<?= (int)$product['product_id'] ?>" style="display:inline;">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="confirm_meetup">
                                        <input type="hidden" name="order_id" value="<?= (int)$buyerActiveOrder['order_id'] ?>">
                                        <button type="submit" class="btn btn-sm btn-primary">&#10003; Confirm pickup happened</button>
                                    </form>
                                <?php else: ?>
                                    <a href="mpesa_pay?order_id=<?= (int)$buyerActiveOrder['order_id'] ?>" class="btn btn-sm btn-accent">Pay with M-Pesa</a>
                                    <a href="orders" class="btn btn-sm btn-outline">Manage in Orders</a>
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php endif; ?>
                    <?php if ($product['status'] === 'available'): ?>
                        <button type="button" class="btn btn-accent" style="width:100%;" data-open-modal="mpesaOrderModal">Pay with M-Pesa</button>
                    <?php endif; ?>
                <?php else: ?>
                    <a href="login?next=<?= urlencode('product?id=' . $productId) ?>" class="btn btn-primary" style="width:100%;">
                        Log in to Buy with M-Pesa
                    </a>
                <?php endif; ?>
            </div>

            <!-- Seller Card -->
            <div class="card">
                <div style="display:flex; justify-content:space-between; align-items:start; gap:0.5rem;">
                    <div>
                        <small class="text-muted">Seller Profile</small>
                        <h3 style="margin:0.15rem 0; font-size:1.05rem;">
                            <a href="seller?id=<?= (int)$product['seller_user_id'] ?>"><?= e_pii($product['seller_name']) ?></a>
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
                    <a href="seller?id=<?= (int)$product['seller_user_id'] ?>" class="btn btn-sm btn-outline">View Seller Storefront</a>
                    <?php if ($user && (int)$user['user_id'] !== (int)$product['seller_id']): ?>
                        <div style="display:flex; gap:0.4rem; flex-wrap:wrap;">
                            <form method="post" action="product?id=<?= (int)$product['product_id'] ?>" style="margin:0;"
                                  <?= $sellerBlockState['by_me'] ? '' : 'data-confirm="Block this seller? Their listings will be hidden from you until you unblock them."' ?>>
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="toggle_block_seller">
                                <input type="hidden" name="product_id" value="<?= (int)$product['product_id'] ?>">
                                <button type="submit" class="btn btn-sm btn-outline">
                                    <?= $sellerBlockState['by_me'] ? 'Unblock Seller' : 'Block Seller' ?>
                                </button>
                            </form>
                            <button type="button" class="btn btn-sm btn-outline" data-open-modal="reportModal" style="color:var(--danger); border-color:#fecaca;">
                                Report
                            </button>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Safety Tips -->
            <div class="safety-box">
                <strong>Campus Safety &amp; 48h Returns:</strong> Collect paid orders during daylight at the seller&rsquo;s specified Maseno University pickup spot. Check the item at handover&mdash;if anything is wrong, submit a return request in <strong>Orders</strong> within 48 hours.
            </div>
        </aside>
    </div>

    <?php if (!empty($otherListings)): ?>
        <section class="mt-2">
            <h2 style="font-size:1.15rem;">More from <?= e_pii($product['seller_name']) ?></h2>
            <div class="product-grid">
                <?php foreach ($otherListings as $other): ?>
                    <article class="product-card">
                        <a href="product?id=<?= (int)$other['product_id'] ?>" class="product-thumb">
                            <img src="<?= e(product_image_url($other['image_path'])) ?>" alt="<?= e($other['title']) ?>">
                            <span class="badge <?= status_badge_class($other['status']) ?> badge-status"><?= e($other['status']) ?></span>
                        </a>
                        <div class="product-body">
                            <h3 class="product-title"><a href="product?id=<?= (int)$other['product_id'] ?>"><?= e($other['title']) ?></a></h3>
                            <div class="product-price"><?= format_kes($other['price']) ?></div>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>
        </section>
    <?php endif; ?>
</div>

<?php if ($user): ?>
<?php $sellerFixedPickup = format_pickup_place($product['pickup_place'] ?? null, (string)$product['location']); ?>
<div class="modal-backdrop" id="mpesaOrderModal" role="dialog" aria-modal="true" aria-labelledby="mpesaOrderTitle">
    <div class="modal-card">
        <div style="display:flex; justify-content:space-between; align-items:center;">
            <h3 id="mpesaOrderTitle" style="margin:0;">Checkout with M-Pesa</h3>
            <button type="button" class="alert-close" data-close-modal>&times;</button>
        </div>
        <p class="text-muted" style="font-size:0.86rem;">
            Pay <strong><?= format_kes($product['price']) ?></strong> via M-Pesa STK Push for <strong><?= e($product['title']) ?></strong>. Includes a <strong><?= RETURN_WINDOW_HOURS ?>-hour campus return option</strong> from handover and unlocks the seller&rsquo;s phone number &amp; 6-digit pickup PIN.
        </p>
        <form method="post" action="product?id=<?= (int)$product['product_id'] ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="reserve_order">
            <input type="hidden" name="product_id" value="<?= (int)$product['product_id'] ?>">
            <input type="hidden" name="pay_now" value="1">
            <div class="form-group">
                <label>Seller&rsquo;s University Pickup Place</label>
                <div class="form-control" style="background:var(--surface-soft); font-weight:600;"><?= e($sellerFixedPickup) ?></div>
            </div>
            <div class="form-group">
                <label for="mpesaOrderNotes">Pickup Time / Note (optional)</label>
                <textarea id="mpesaOrderNotes" name="notes" rows="2" class="form-control" placeholder="e.g. Picking up today at 2 PM"></textarea>
            </div>
            <div style="display:flex; justify-content:flex-end; gap:0.5rem;">
                <button type="button" class="btn btn-outline" data-close-modal>Cancel</button>
                <button type="submit" class="btn btn-primary">Continue to M-Pesa</button>
            </div>
        </form>
    </div>
</div>

<div class="modal-backdrop" id="reportModal" role="dialog" aria-modal="true" aria-labelledby="reportTitle">
    <div class="modal-card">
        <div style="display:flex; justify-content:space-between; align-items:center;">
            <h3 id="reportTitle" style="margin:0;">Report Listing or Seller</h3>
            <button type="button" class="alert-close" data-close-modal>&times;</button>
        </div>
        <p class="text-muted" style="font-size:0.86rem;">Reports are reviewed by MSU Plug administrators to protect the campus community.</p>
        <form method="post" action="product?id=<?= (int)$product['product_id'] ?>">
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
                    <option value="Abusive or suspicious seller">Abusive or suspicious seller</option>
                    <option value="Item already sold / duplicate post">Item already sold / duplicate post</option>
                    <option value="Verify safety check">Other / Safety verification</option>
                </select>
            </div>
            <div class="form-group">
                <label for="reportDetails">Additional Details</label>
                <textarea id="reportDetails" name="details" rows="3" class="form-control" placeholder="Provide brief context for the moderator..."></textarea>
            </div>
            <div class="form-group" style="display:flex; align-items:center; gap:0.5rem;">
                <input type="checkbox" id="alsoBlockSellerProduct" name="also_block" value="1" style="width:16px; height:16px; accent-color:var(--primary);">
                <label for="alsoBlockSellerProduct" style="margin:0; font-weight:500; cursor:pointer;">Also block this seller immediately</label>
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
