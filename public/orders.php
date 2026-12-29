<?php
/**
 * Orders & Campus Meetup Reservations Page
 * Buyers track meetup requests & leave seller reviews on completed orders;
 * Sellers confirm, complete, or cancel orders.
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/mpesa.php';

$pdo = get_db();
$user = require_login();
$userId = (int)$user['user_id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string)($_POST['action'] ?? 'update_status');

    if ($action === 'offer_respond') {
        $offerId = (int)($_POST['offer_id'] ?? 0);
        $decision = (string)($_POST['decision'] ?? '');

        $offStmt = $pdo->prepare('SELECT * FROM offers WHERE offer_id = ? LIMIT 1');
        $offStmt->execute([$offerId]);
        $offer = $offStmt->fetch();

        if (!$offer) {
            set_flash('error', 'Offer not found.');
            redirect_to('orders.php#offersSection');
        }

        $offIsSeller = (int)$offer['seller_id'] === $userId;
        $offIsBuyer = (int)$offer['buyer_id'] === $userId;
        $nowUtc = gmdate('Y-m-d H:i:s');

        if ($offIsSeller && $offer['status'] === 'pending') {
            if ($decision === 'accept') {
                $agreed = (float)$offer['offered_price'];
                $pdo->beginTransaction();
                try {
                    $ordIns = $pdo->prepare(
                        'INSERT INTO orders (buyer_id, seller_id, product_id, agreed_price, meetup_location, notes, status, payment_status)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
                    );
                    $ordIns->execute([
                        (int)$offer['buyer_id'],
                        (int)$offer['seller_id'],
                        (int)$offer['product_id'],
                        $agreed,
                        (string)$offer['meetup_location'],
                        'Accepted offer' . (!empty($offer['note']) ? ': ' . $offer['note'] : ''),
                        'confirmed',
                        'unpaid',
                    ]);
                    $newOrdId = (int)$pdo->lastInsertId();
                    $pdo->prepare("UPDATE offers SET status = 'accepted', order_id = ?, updated_at = ? WHERE offer_id = ?")
                        ->execute([$newOrdId, $nowUtc, $offerId]);
                    $pdo->commit();
                    set_flash('success', 'Offer accepted at ' . format_kes($agreed) . '! Order #' . $newOrdId . ' created.');
                } catch (Throwable $e) {
                    $pdo->rollBack();
                    set_flash('error', 'Could not accept offer.');
                }
            } elseif ($decision === 'counter') {
                $counterPrice = (float)($_POST['counter_price'] ?? 0);
                if ($counterPrice <= 0 || $counterPrice > 10000000) {
                    set_flash('error', 'Enter a valid counter-offer price in KES.');
                } else {
                    $pdo->prepare("UPDATE offers SET status = 'countered', counter_price = ?, updated_at = ? WHERE offer_id = ?")
                        ->execute([$counterPrice, $nowUtc, $offerId]);
                    set_flash('success', 'Counter-offer of ' . format_kes($counterPrice) . ' sent to the buyer.');
                }
            } elseif ($decision === 'decline') {
                $pdo->prepare("UPDATE offers SET status = 'declined', updated_at = ? WHERE offer_id = ?")
                    ->execute([$nowUtc, $offerId]);
                set_flash('info', 'Offer declined.');
            }
        } elseif ($offIsBuyer) {
            if ($decision === 'buyer_accept_counter' && $offer['status'] === 'countered' && (float)($offer['counter_price'] ?? 0) > 0) {
                $agreed = (float)$offer['counter_price'];
                $pdo->beginTransaction();
                try {
                    $ordIns = $pdo->prepare(
                        'INSERT INTO orders (buyer_id, seller_id, product_id, agreed_price, meetup_location, notes, status, payment_status)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
                    );
                    $ordIns->execute([
                        (int)$offer['buyer_id'],
                        (int)$offer['seller_id'],
                        (int)$offer['product_id'],
                        $agreed,
                        (string)$offer['meetup_location'],
                        'Agreed via counter-offer' . (!empty($offer['note']) ? ': ' . $offer['note'] : ''),
                        'confirmed',
                        'unpaid',
                    ]);
                    $newOrdId = (int)$pdo->lastInsertId();
                    $pdo->prepare("UPDATE offers SET status = 'accepted', order_id = ?, updated_at = ? WHERE offer_id = ?")
                        ->execute([$newOrdId, $nowUtc, $offerId]);
                    $pdo->commit();
                    set_flash('success', 'Counter-offer accepted at ' . format_kes($agreed) . '! Proceed with M-Pesa payment.');
                    redirect_to('mpesa_pay.php?order_id=' . $newOrdId);
                } catch (Throwable $e) {
                    $pdo->rollBack();
                    set_flash('error', 'Could not accept counter-offer.');
                }
            } elseif ($decision === 'cancel' && in_array($offer['status'], ['pending', 'countered'], true)) {
                $pdo->prepare("UPDATE offers SET status = 'cancelled', updated_at = ? WHERE offer_id = ?")
                    ->execute([$nowUtc, $offerId]);
                set_flash('info', 'Offer cancelled.');
            }
        }

        redirect_to('orders.php#offersSection');
    }

    $orderId = (int)($_POST['order_id'] ?? 0);

    $stmt = $pdo->prepare('SELECT * FROM orders WHERE order_id = ? LIMIT 1');
    $stmt->execute([$orderId]);
    $order = $stmt->fetch();

    if (!$order) {
        set_flash('error', 'Order not found.');
        redirect_to('orders.php');
    }

    $isSeller = (int)$order['seller_id'] === $userId;
    $isBuyer = (int)$order['buyer_id'] === $userId;
    $isAdmin = $user['role'] === 'admin';

    if ($action === 'leave_review') {
        $isMpesaVerifiedPaid = ($order['payment_status'] ?? 'unpaid') === 'paid' && ($order['payment_method'] ?? '') !== 'cash_meetup';
        if (!$isBuyer || $order['status'] !== 'completed' || !$isMpesaVerifiedPaid) {
            set_flash('error', 'Verified reviews are only unlocked for completed M-Pesa paid orders.');
            redirect_to('orders.php');
        }
        $rating = (int)($_POST['rating'] ?? 0);
        $comment = mb_substr(trim((string)($_POST['comment'] ?? '')), 0, 1000);
        if ($rating < 1 || $rating > 5) {
            set_flash('error', 'Please choose a rating between 1 and 5 stars.');
            redirect_to('orders.php');
        }
        try {
            $revIns = $pdo->prepare('INSERT INTO reviews (order_id, reviewer_id, seller_id, rating, comment) VALUES (?, ?, ?, ?, ?)');
            $revIns->execute([$orderId, $userId, (int)$order['seller_id'], $rating, $comment]);
            set_flash('success', 'Thank you! Your seller review has been published.');
        } catch (Throwable $e) {
            set_flash('warning', 'You have already reviewed this order.');
        }
        redirect_to('orders.php');
    }

    if (!$isSeller && !$isBuyer && !$isAdmin) {
        set_flash('error', 'Permission denied.');
        redirect_to('orders.php');
    }

    if ($action === 'request_cash_payment') {
        if (!$isBuyer || !in_array($order['status'], ['pending', 'confirmed'], true) || ($order['payment_status'] ?? 'unpaid') !== 'unpaid') {
            set_flash('error', 'In-person cash logging is only available on unpaid active orders.');
            redirect_to('orders.php');
        }
        $pdo->prepare("UPDATE orders SET payment_status = 'pending', payment_method = 'cash_meetup' WHERE order_id = ?")
            ->execute([$orderId]);
        set_flash('info', 'Cash payment logged for Order #' . $orderId . '. Ask the seller to tap Confirm Cash Received at the meetup.');
        redirect_to('orders.php');
    }

    if ($action === 'confirm_cash_payment') {
        if ((!$isSeller && !$isAdmin) || ($order['payment_status'] ?? 'unpaid') !== 'pending' || ($order['payment_method'] ?? '') !== 'cash_meetup') {
            set_flash('error', 'Pending in-person cash payment confirmation not found.');
            redirect_to('orders.php');
        }
        $decision = (string)($_POST['decision'] ?? 'approve');
        if ($decision === 'approve') {
            $meetupPin = !empty($order['meetup_code'])
                ? (string)$order['meetup_code']
                : str_pad((string)random_int(100000, 999999), 6, '0', STR_PAD_LEFT);
            $pdo->prepare(
                "UPDATE orders
                 SET payment_status = 'paid',
                     payment_method = 'cash_meetup',
                     meetup_code = COALESCE(meetup_code, ?),
                     status = CASE WHEN status = 'pending' THEN 'confirmed' ELSE status END
                 WHERE order_id = ?"
            )->execute([$meetupPin, $orderId]);
            set_flash('success', 'Cash payment confirmed for Order #' . $orderId . '.');
        } else {
            $pdo->prepare("UPDATE orders SET payment_status = 'unpaid', payment_method = 'unpaid' WHERE order_id = ?")
                ->execute([$orderId]);
            set_flash('warning', 'In-person cash claim rejected for Order #' . $orderId . '.');
        }
        redirect_to('orders.php');
    }

    if ($action === 'confirm_meetup') {
        if (!$isBuyer || !in_array($order['status'], ['pending', 'confirmed'], true)) {
            set_flash('error', 'Only the buyer on an active order can confirm the meetup.');
            redirect_to('orders.php');
        }
        if (($order['payment_status'] ?? 'unpaid') !== 'paid') {
            set_flash('warning', 'Please pay via M-Pesa (or log cash payment) before confirming the meetup.');
            redirect_to('orders.php');
        }
        $pdo->prepare("UPDATE orders SET status = 'completed' WHERE order_id = ?")->execute([$orderId]);
        set_flash('success', 'Meetup confirmed! Order #' . $orderId . ' is completed.');
        redirect_to('orders.php');
    }

    if ($action === 'verify_direct_mpesa') {
        if (!$isSeller && !$isAdmin) {
            set_flash('error', 'Only the seller can verify a direct M-Pesa payment.');
            redirect_to('orders.php');
        }
        $checkoutId = trim((string)($_POST['checkout_request_id'] ?? ''));
        $decision = (string)($_POST['decision'] ?? 'approve');

        $txStmt = $pdo->prepare(
            "SELECT * FROM mpesa_transactions
             WHERE checkout_request_id = ? AND order_id = ? AND mode = 'direct_send' AND status = 'pending' LIMIT 1"
        );
        $txStmt->execute([$checkoutId, $orderId]);
        $txRow = $txStmt->fetch();

        if (!$txRow) {
            set_flash('warning', 'Pending direct M-Pesa transaction not found.');
            redirect_to('orders.php');
        }

        if ($decision === 'approve') {
            mpesa_complete_payment(
                $pdo,
                $checkoutId,
                0,
                'Direct M-Pesa payment confirmed by seller.',
                (string)$txRow['mpesa_receipt_number']
            );
            set_flash('success', 'Confirmed M-Pesa receipt ' . $txRow['mpesa_receipt_number'] . '! Order is now paid & confirmed.');
        } else {
            mpesa_complete_payment(
                $pdo,
                $checkoutId,
                1,
                'M-Pesa code rejected by seller — payment not found.',
                (string)$txRow['mpesa_receipt_number']
            );
            set_flash('warning', 'M-Pesa code ' . $txRow['mpesa_receipt_number'] . ' was rejected. Buyer can resubmit.');
        }
        redirect_to('orders.php');
    }

    $newStatus = (string)($_POST['status'] ?? '');
    $isPaid = ($order['payment_status'] ?? 'unpaid') === 'paid';
    $allowed = false;
    if (($isSeller || $isAdmin) && in_array($newStatus, ['confirmed', 'completed', 'cancelled'], true)) {
        // Paid orders can only be cancelled by an administrator after payment resolution
        if ($newStatus === 'cancelled' && $isPaid && !$isAdmin) {
            set_flash('warning', 'Paid orders require administrator assistance to cancel or refund.');
            redirect_to('orders.php');
        }
        if ($newStatus === 'completed') {
            if (!$isPaid) {
                set_flash('warning', 'Orders cannot be marked Completed while unpaid. Have the buyer pay via M-Pesa or log in-person cash first.');
                redirect_to('orders.php');
            }
            $expectedPin = trim((string)($order['meetup_code'] ?? ''));
            $submittedPin = trim((string)($_POST['meetup_pin'] ?? ''));
            if (!$isAdmin && $expectedPin !== '' && !hash_equals($expectedPin, $submittedPin)) {
                set_flash('error', 'Enter the buyer\'s 6-digit Meetup PIN to mark this order Completed (or ask the buyer to tap Confirm Meetup Happened).');
                redirect_to('orders.php');
            }
        }
        $allowed = true;
    } elseif ($isBuyer && $newStatus === 'cancelled' && !$isPaid && in_array($order['status'], ['pending', 'confirmed'], true)) {
        $allowed = true;
    }

    if ($allowed) {
        try {
            $pdo->prepare('UPDATE orders SET status = ? WHERE order_id = ?')->execute([$newStatus, $orderId]);
            if ($newStatus === 'completed') {
                set_flash('success', 'Order #' . $orderId . ' marked Completed. If you have no more units left, mark the item as Sold in My Listings.');
            } else {
                set_flash('success', 'Order #' . $orderId . ' updated to ' . ucfirst($newStatus) . '.');
            }
        } catch (Throwable $e) {
            set_flash('error', 'Could not update order.');
        }
    }

    redirect_to('orders.php');
}

$ordersStmt = $pdo->prepare(
    "SELECT o.*, p.title AS product_title, p.image_path,
            b.full_name AS buyer_name, b.phone AS buyer_phone,
            s.full_name AS seller_name, s.phone AS seller_phone,
            r.review_id, r.rating AS review_rating,
            (SELECT mt.mpesa_receipt_number FROM mpesa_transactions mt WHERE mt.order_id = o.order_id AND mt.status = 'paid' ORDER BY mt.transaction_id DESC LIMIT 1) AS mpesa_receipt,
            (SELECT mt2.mpesa_receipt_number FROM mpesa_transactions mt2 WHERE mt2.order_id = o.order_id AND mt2.mode = 'direct_send' AND mt2.status = 'pending' ORDER BY mt2.transaction_id DESC LIMIT 1) AS pending_direct_code,
            (SELECT mt3.checkout_request_id FROM mpesa_transactions mt3 WHERE mt3.order_id = o.order_id AND mt3.mode = 'direct_send' AND mt3.status = 'pending' ORDER BY mt3.transaction_id DESC LIMIT 1) AS pending_direct_checkout
     FROM orders o
     JOIN products p ON o.product_id = p.product_id
     JOIN users b ON o.buyer_id = b.user_id
     JOIN users s ON o.seller_id = s.user_id
     LEFT JOIN reviews r ON r.order_id = o.order_id
     WHERE o.buyer_id = ? OR o.seller_id = ?
     ORDER BY o.created_at DESC, o.order_id DESC"
);
$ordersStmt->execute([$userId, $userId]);
$allOrders = $ordersStmt->fetchAll();

$offersStmt = $pdo->prepare(
    "SELECT f.*, p.title AS product_title, p.price AS listed_price, p.image_path,
            b.full_name AS buyer_name, s.full_name AS seller_name
     FROM offers f
     JOIN products p ON f.product_id = p.product_id
     JOIN users b ON f.buyer_id = b.user_id
     JOIN users s ON f.seller_id = s.user_id
     WHERE f.buyer_id = ? OR f.seller_id = ?
     ORDER BY CASE WHEN f.status IN ('pending', 'countered') THEN 0 ELSE 1 END, f.updated_at DESC, f.offer_id DESC"
);
$offersStmt->execute([$userId, $userId]);
$myOffers = $offersStmt->fetchAll();

$viewFilter = (string)($_GET['view'] ?? 'all');
if (!in_array($viewFilter, ['all', 'buying', 'selling', 'active'], true)) {
    $viewFilter = 'all';
}

$counts = ['all' => count($allOrders), 'buying' => 0, 'selling' => 0, 'active' => 0];
$orders = [];
foreach ($allOrders as $oRow) {
    $asBuyer = (int)$oRow['buyer_id'] === $userId;
    $asSeller = (int)$oRow['seller_id'] === $userId;
    $isAct = in_array($oRow['status'], ['pending', 'confirmed'], true);
    if ($asBuyer) $counts['buying']++;
    if ($asSeller) $counts['selling']++;
    if ($isAct) $counts['active']++;

    if ($viewFilter === 'buying' && !$asBuyer) continue;
    if ($viewFilter === 'selling' && !$asSeller) continue;
    if ($viewFilter === 'active' && !$isAct) continue;
    $orders[] = $oRow;
}

$pageTitle = 'Orders & Meetup Reservations';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="container">
    <div class="page-head">
        <div>
            <h1>Orders &amp; Meetup Reservations</h1>
            <p class="text-muted" style="margin:0.2rem 0 0;">Track campus meetup reservations, M-Pesa payments, and buyer meetup confirmations.</p>
        </div>
        <a href="index.php#catalog" class="btn btn-outline">Browse Listings</a>
    </div>

    <?php if (!empty($myOffers)): ?>
        <section class="card mb-2" id="offersSection">
            <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:0.5rem; margin-bottom:0.75rem;">
                <div>
                    <h2 style="margin:0; font-size:1.15rem;">Price Offers &amp; Negotiations (<?= count($myOffers) ?>)</h2>
                    <small class="text-muted">Accepting an offer creates a confirmed order at the negotiated price.</small>
                </div>
            </div>
            <div class="table-wrap">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Item &amp; Party</th>
                            <th>Listed Price</th>
                            <th>Offer</th>
                            <th>Status</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($myOffers as $off): ?>
                            <?php
                            $offIsSeller = (int)$off['seller_id'] === $userId;
                            $offIsBuyer = (int)$off['buyer_id'] === $userId;
                            ?>
                            <tr>
                                <td>
                                    <div class="table-item">
                                        <img src="<?= e(product_image_url($off['image_path'])) ?>" alt="">
                                        <div>
                                            <a href="product.php?id=<?= (int)$off['product_id'] ?>" style="font-weight:600; color:var(--text);">
                                                <?= e($off['product_title']) ?>
                                            </a>
                                            <div class="text-muted" style="font-size:0.78rem;">
                                                <?= $offIsSeller ? 'From Buyer: ' . e_pii($off['buyer_name']) : 'To Seller: ' . e_pii($off['seller_name']) ?> &bull;
                                                <?= e(time_ago($off['updated_at'])) ?>
                                            </div>
                                            <?php if (!empty($off['note'])): ?>
                                                <div class="text-muted" style="font-size:0.78rem;">Note: <?= e($off['note']) ?></div>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                </td>
                                <td class="text-muted"><?= format_kes($off['listed_price']) ?></td>
                                <td>
                                    <strong><?= format_kes($off['offered_price']) ?></strong>
                                    <?php if (!empty($off['counter_price'])): ?>
                                        <div style="font-size:0.78rem; color:#9a3412;">Counter: <strong><?= format_kes($off['counter_price']) ?></strong></div>
                                    <?php endif; ?>
                                </td>
                                <td><span class="badge <?= status_badge_class($off['status']) ?>"><?= e($off['status']) ?></span></td>
                                <td>
                                    <?php if ($offIsSeller && $off['status'] === 'pending'): ?>
                                        <div style="display:flex; gap:0.35rem; flex-wrap:wrap; align-items:center;">
                                            <form method="post" action="orders.php" style="margin:0;">
                                                <?= csrf_field() ?>
                                                <input type="hidden" name="action" value="offer_respond">
                                                <input type="hidden" name="offer_id" value="<?= (int)$off['offer_id'] ?>">
                                                <input type="hidden" name="decision" value="accept">
                                                <button type="submit" class="btn btn-sm btn-primary">Accept</button>
                                            </form>
                                            <form method="post" action="orders.php" style="display:flex; gap:0.25rem; align-items:center; margin:0;">
                                                <?= csrf_field() ?>
                                                <input type="hidden" name="action" value="offer_respond">
                                                <input type="hidden" name="offer_id" value="<?= (int)$off['offer_id'] ?>">
                                                <input type="hidden" name="decision" value="counter">
                                                <input type="number" name="counter_price" min="1" step="1" class="form-control" style="width:92px; padding:0.24rem 0.45rem; font-size:0.8rem;" placeholder="Counter" required>
                                                <button type="submit" class="btn btn-sm btn-outline">Counter</button>
                                            </form>
                                            <form method="post" action="orders.php" style="margin:0;">
                                                <?= csrf_field() ?>
                                                <input type="hidden" name="action" value="offer_respond">
                                                <input type="hidden" name="offer_id" value="<?= (int)$off['offer_id'] ?>">
                                                <input type="hidden" name="decision" value="decline">
                                                <button type="submit" class="btn btn-sm btn-outline">Decline</button>
                                            </form>
                                        </div>
                                    <?php elseif ($offIsBuyer && $off['status'] === 'countered'): ?>
                                        <div style="display:flex; gap:0.35rem; flex-wrap:wrap;">
                                            <form method="post" action="orders.php" style="margin:0;">
                                                <?= csrf_field() ?>
                                                <input type="hidden" name="action" value="offer_respond">
                                                <input type="hidden" name="offer_id" value="<?= (int)$off['offer_id'] ?>">
                                                <input type="hidden" name="decision" value="buyer_accept_counter">
                                                <button type="submit" class="btn btn-sm btn-primary">Accept <?= format_kes($off['counter_price']) ?></button>
                                            </form>
                                            <form method="post" action="orders.php" style="margin:0;">
                                                <?= csrf_field() ?>
                                                <input type="hidden" name="action" value="offer_respond">
                                                <input type="hidden" name="offer_id" value="<?= (int)$off['offer_id'] ?>">
                                                <input type="hidden" name="decision" value="cancel">
                                                <button type="submit" class="btn btn-sm btn-outline">Decline</button>
                                            </form>
                                        </div>
                                    <?php elseif ($offIsBuyer && $off['status'] === 'pending'): ?>
                                        <form method="post" action="orders.php" style="margin:0;">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="action" value="offer_respond">
                                            <input type="hidden" name="offer_id" value="<?= (int)$off['offer_id'] ?>">
                                            <input type="hidden" name="decision" value="cancel">
                                            <button type="submit" class="btn btn-sm btn-outline">Withdraw</button>
                                        </form>
                                    <?php elseif ($off['status'] === 'accepted' && !empty($off['order_id'])): ?>
                                        <span class="badge badge-success">Order #ORD-<?= str_pad((string)$off['order_id'], 4, '0', STR_PAD_LEFT) ?></span>
                                    <?php else: ?>
                                        <span class="text-muted" style="font-size:0.8rem;">&mdash;</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>
    <?php endif; ?>

    <?php if ($counts['all'] > 0): ?>
        <div class="order-tabs" role="tablist" aria-label="Filter orders">
            <a href="orders.php?view=all" class="order-tab <?= $viewFilter === 'all' ? 'active' : '' ?>">All Orders (<?= $counts['all'] ?>)</a>
            <a href="orders.php?view=active" class="order-tab <?= $viewFilter === 'active' ? 'active' : '' ?>">Active Meetups (<?= $counts['active'] ?>)</a>
            <a href="orders.php?view=buying" class="order-tab <?= $viewFilter === 'buying' ? 'active' : '' ?>">Buying (<?= $counts['buying'] ?>)</a>
            <a href="orders.php?view=selling" class="order-tab <?= $viewFilter === 'selling' ? 'active' : '' ?>">Selling (<?= $counts['selling'] ?>)</a>
        </div>
    <?php endif; ?>

    <?php if (empty($orders)): ?>
        <div class="empty-state">
            <h3>No orders or reservations yet</h3>
            <p>Reserve an item from any listing page to coordinate pickup at a Maseno campus zone.</p>
            <a href="index.php#catalog" class="btn btn-primary mt-1">Explore Marketplace</a>
        </div>
    <?php else: ?>
        <div class="card">
            <div class="table-wrap">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Order / Item</th>
                            <th>Counterparty</th>
                            <th>Meetup Zone</th>
                            <th>Agreed Price</th>
                            <th>Payment</th>
                            <th>Status</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($orders as $ord): ?>
                            <?php
                            $iAmSeller = (int)$ord['seller_id'] === $userId;
                            $iAmBuyer = (int)$ord['buyer_id'] === $userId;
                            ?>
                            <tr>
                                <td>
                                    <div class="table-item">
                                        <img src="<?= e(product_image_url($ord['image_path'])) ?>" alt="">
                                        <div>
                                            <a href="product.php?id=<?= (int)$ord['product_id'] ?>" style="font-weight:600; color:var(--text);">
                                                <?= e($ord['product_title']) ?>
                                            </a>
                                            <div class="text-muted" style="font-size:0.77rem;">
                                                Order #ORD-<?= str_pad((string)$ord['order_id'], 4, '0', STR_PAD_LEFT) ?> &bull; <?= e(time_ago($ord['created_at'])) ?>
                                            </div>
                                            <?php if (!empty($ord['notes'])): ?>
                                                <div class="text-muted" style="font-size:0.78rem;">Note: <?= e($ord['notes']) ?></div>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                </td>
                                <td>
                                    <?php $paySt = $ord['payment_status'] ?? 'unpaid'; ?>
                                    <?php $payMethod = $ord['payment_method'] ?? 'unpaid'; ?>
                                    <strong><?= $iAmSeller ? 'Buyer: ' . e_pii($ord['buyer_name']) : 'Seller: ' . e_pii($ord['seller_name']) ?></strong>
                                    <?php if ($paySt === 'paid'): ?>
                                        <div class="text-muted" style="font-size:0.78rem;"><?= $iAmSeller ? e_pii($ord['buyer_phone']) : e_pii($ord['seller_phone']) ?></div>
                                    <?php else: ?>
                                        <div class="text-muted" style="font-size:0.76rem;">Phone hidden until paid</div>
                                    <?php endif; ?>
                                </td>
                                <td><?= e($ord['meetup_location']) ?></td>
                                <td><strong><?= format_kes($ord['agreed_price']) ?></strong></td>
                                <td>
                                    <?php if ($paySt === 'paid'): ?>
                                        <span class="badge badge-success"><?= $payMethod === 'cash_meetup' ? 'Paid (Cash)' : 'Paid (M-Pesa)' ?></span>
                                        <?php if (!empty($ord['mpesa_receipt'])): ?>
                                            <div class="text-muted" style="font-size:0.74rem;"><?= e($ord['mpesa_receipt']) ?></div>
                                        <?php endif; ?>
                                        <?php if ($iAmBuyer && !empty($ord['meetup_code']) && $ord['status'] !== 'completed'): ?>
                                            <div class="text-muted" style="font-size:0.76rem; margin-top:2px;">Meetup PIN: <strong><code><?= e($ord['meetup_code']) ?></code></strong></div>
                                        <?php endif; ?>
                                    <?php elseif ($paySt === 'pending'): ?>
                                        <span class="badge badge-warning"><?= $payMethod === 'cash_meetup' ? 'Cash Claim Pending' : 'M-Pesa Pending' ?></span>
                                        <?php if (!empty($ord['pending_direct_code'])): ?>
                                            <div class="text-muted" style="font-size:0.74rem;">Code: <strong><?= e($ord['pending_direct_code']) ?></strong></div>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <span class="badge badge-neutral">Unpaid</span>
                                    <?php endif; ?>
                                </td>
                                <td><span class="badge <?= status_badge_class($ord['status'] === 'confirmed' ? 'reserved' : ($ord['status'] === 'completed' ? 'available' : ($ord['status'] === 'cancelled' ? 'removed' : 'pending'))) ?>"><?= e($ord['status']) ?></span></td>
                                <td>
                                    <div style="display:flex; gap:0.4rem; flex-wrap:wrap; align-items:center;">
                                        <?php if (($iAmSeller || $user['role'] === 'admin') && !empty($ord['pending_direct_checkout'])): ?>
                                            <form method="post" action="orders.php" style="display:inline-flex; gap:0.35rem; flex-wrap:wrap;">
                                                <?= csrf_field() ?>
                                                <input type="hidden" name="action" value="verify_direct_mpesa">
                                                <input type="hidden" name="order_id" value="<?= (int)$ord['order_id'] ?>">
                                                <input type="hidden" name="checkout_request_id" value="<?= e($ord['pending_direct_checkout']) ?>">
                                                <button type="submit" name="decision" value="approve" class="btn btn-sm btn-primary">Confirm M-Pesa (<?= e($ord['pending_direct_code']) ?>)</button>
                                                <button type="submit" name="decision" value="reject" class="btn btn-sm btn-danger">Reject Code</button>
                                            </form>
                                        <?php endif; ?>
                                        <?php if (($iAmSeller || $user['role'] === 'admin') && $paySt === 'pending' && $payMethod === 'cash_meetup'): ?>
                                            <form method="post" action="orders.php" style="display:inline-flex; gap:0.35rem; flex-wrap:wrap;">
                                                <?= csrf_field() ?>
                                                <input type="hidden" name="action" value="confirm_cash_payment">
                                                <input type="hidden" name="order_id" value="<?= (int)$ord['order_id'] ?>">
                                                <button type="submit" name="decision" value="approve" class="btn btn-sm btn-primary">Confirm Cash Received</button>
                                                <button type="submit" name="decision" value="reject" class="btn btn-sm btn-danger">Reject</button>
                                            </form>
                                        <?php endif; ?>
                                        <?php if ($iAmBuyer && in_array($ord['status'], ['pending', 'confirmed'], true) && $paySt !== 'paid'): ?>
                                            <a href="mpesa_pay.php?order_id=<?= (int)$ord['order_id'] ?>" class="btn btn-sm btn-accent">
                                                <?= $paySt === 'pending' && $payMethod !== 'cash_meetup' ? 'Complete M-Pesa' : 'Pay with M-Pesa' ?>
                                            </a>
                                            <?php if ($paySt === 'unpaid'): ?>
                                                <form method="post" action="orders.php" style="display:inline;" data-confirm="Log that you paid cash in person at the meetup? Note: Cash deals do not unlock seller Trust Score points or star reviews.">
                                                    <?= csrf_field() ?>
                                                    <input type="hidden" name="action" value="request_cash_payment">
                                                    <input type="hidden" name="order_id" value="<?= (int)$ord['order_id'] ?>">
                                                    <button type="submit" class="btn btn-sm btn-outline">Paid Cash at Meetup</button>
                                                </form>
                                            <?php endif; ?>
                                        <?php endif; ?>
                                        <?php if ($iAmBuyer && in_array($ord['status'], ['pending', 'confirmed'], true) && $paySt === 'paid'): ?>
                                            <form method="post" action="orders.php" style="display:inline;">
                                                <?= csrf_field() ?>
                                                <input type="hidden" name="action" value="confirm_meetup">
                                                <input type="hidden" name="order_id" value="<?= (int)$ord['order_id'] ?>">
                                                <button type="submit" class="btn btn-sm btn-primary">Confirm Meetup Happened</button>
                                            </form>
                                        <?php endif; ?>
                                        <?php if (in_array($ord['status'], ['pending', 'confirmed'], true)): ?>
                                            <form method="post" action="orders.php" style="display:inline-flex; gap:0.35rem; flex-wrap:wrap; align-items:center;">
                                                <?= csrf_field() ?>
                                                <input type="hidden" name="action" value="update_status">
                                                <input type="hidden" name="order_id" value="<?= (int)$ord['order_id'] ?>">
                                                <?php if ($iAmSeller && $ord['status'] === 'pending'): ?>
                                                    <button type="submit" name="status" value="confirmed" class="btn btn-sm btn-outline">Confirm Slot</button>
                                                <?php endif; ?>
                                                <?php if ($iAmSeller && $paySt === 'paid'): ?>
                                                    <?php if (!empty($ord['meetup_code'])): ?>
                                                        <input type="text" name="meetup_pin" maxlength="6" pattern="[0-9]{6}" class="form-control" placeholder="Buyer PIN" style="width:92px; padding:0.28rem 0.45rem; font-size:0.8rem;">
                                                    <?php endif; ?>
                                                    <button type="submit" name="status" value="completed" class="btn btn-sm btn-outline">Verify &amp; Complete</button>
                                                <?php endif; ?>
                                                <?php if ($paySt !== 'paid' || $user['role'] === 'admin'): ?>
                                                    <button type="submit" name="status" value="cancelled" class="btn btn-sm btn-danger">Cancel</button>
                                                <?php endif; ?>
                                            </form>
                                        <?php elseif ($ord['status'] === 'completed' && $iAmBuyer): ?>
                                            <?php if ($payMethod === 'cash_meetup'): ?>
                                                <span class="badge badge-neutral" title="Reviews require verified M-Pesa payment">Cash Logged (No Review)</span>
                                            <?php elseif (!empty($ord['review_id'])): ?>
                                                <span class="verified-badge">&#9733; Rated <?= (int)$ord['review_rating'] ?>/5</span>
                                            <?php else: ?>
                                                <button type="button" class="btn btn-sm btn-outline" data-open-modal="reviewModal<?= (int)$ord['order_id'] ?>">
                                                    &#9733; Rate Seller
                                                </button>
                                                <div class="modal-backdrop" id="reviewModal<?= (int)$ord['order_id'] ?>" role="dialog" aria-modal="true">
                                                    <div class="modal-card">
                                                        <div style="display:flex; justify-content:space-between; align-items:center;">
                                                            <h3 style="margin:0;">Rate Seller: <?= e_pii($ord['seller_name']) ?></h3>
                                                            <button type="button" class="alert-close" data-close-modal>&times;</button>
                                                        </div>
                                                        <p class="text-muted" style="font-size:0.85rem;">Item: <?= e($ord['product_title']) ?></p>
                                                        <form method="post" action="orders.php">
                                                            <?= csrf_field() ?>
                                                            <input type="hidden" name="action" value="leave_review">
                                                            <input type="hidden" name="order_id" value="<?= (int)$ord['order_id'] ?>">
                                                            <div class="form-group">
                                                                <label>Rating</label>
                                                                <select name="rating" class="form-control" required>
                                                                    <option value="5">5 Stars — Excellent</option>
                                                                    <option value="4">4 Stars — Good</option>
                                                                    <option value="3">3 Stars — Okay</option>
                                                                    <option value="2">2 Stars — Below Average</option>
                                                                    <option value="1">1 Star — Poor</option>
                                                                </select>
                                                            </div>
                                                            <div class="form-group">
                                                                <label>Comment</label>
                                                                <textarea name="comment" rows="3" class="form-control" placeholder="Share your experience with punctuality and item condition..."></textarea>
                                                            </div>
                                                            <div style="display:flex; justify-content:flex-end; gap:0.5rem;">
                                                                <button type="button" class="btn btn-outline" data-close-modal>Cancel</button>
                                                                <button type="submit" class="btn btn-primary">Submit Review</button>
                                                            </div>
                                                        </form>
                                                    </div>
                                                </div>
                                            <?php endif; ?>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    <?php endif; ?>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
