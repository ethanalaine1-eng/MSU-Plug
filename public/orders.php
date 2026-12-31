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
    $orderId = (int)($_POST['order_id'] ?? 0);

    $stmt = $pdo->prepare('SELECT * FROM orders WHERE order_id = ? LIMIT 1');
    $stmt->execute([$orderId]);
    $order = $stmt->fetch();

    if (!$order) {
        set_flash('error', 'Order not found.');
        redirect_to('orders');
    }

    $isSeller = (int)$order['seller_id'] === $userId;
    $isBuyer = (int)$order['buyer_id'] === $userId;
    $isAdmin = $user['role'] === 'admin';

    if ($action === 'leave_review') {
        $isMpesaVerifiedPaid = ($order['payment_status'] ?? 'unpaid') === 'paid' && ($order['payment_method'] ?? '') !== 'cash_meetup';
        if (!$isBuyer || $order['status'] !== 'completed' || !$isMpesaVerifiedPaid) {
            set_flash('error', 'Verified reviews are only unlocked for completed M-Pesa paid orders.');
            redirect_to('orders');
        }
        $rating = (int)($_POST['rating'] ?? 0);
        $comment = mb_substr(trim((string)($_POST['comment'] ?? '')), 0, 1000);
        if ($rating < 1 || $rating > 5) {
            set_flash('error', 'Please choose a rating between 1 and 5 stars.');
            redirect_to('orders');
        }
        try {
            $revIns = $pdo->prepare('INSERT INTO reviews (order_id, reviewer_id, seller_id, rating, comment) VALUES (?, ?, ?, ?, ?)');
            $revIns->execute([$orderId, $userId, (int)$order['seller_id'], $rating, $comment]);
            set_flash('success', 'Thank you! Your seller review has been published.');
        } catch (Throwable $e) {
            set_flash('warning', 'You have already reviewed this order.');
        }
        redirect_to('orders');
    }

    if ($action === 'request_return') {
        $reason = trim((string)($_POST['reason'] ?? ''));
        $details = trim((string)($_POST['details'] ?? ''));
        $retRes = submit_order_return($pdo, $order, $userId, $reason, $details);
        set_flash($retRes['flash_type'], $retRes['message']);
        redirect_to('orders');
    }

    if ($action === 'process_return') {
        $returnId = (int)($_POST['return_id'] ?? 0);
        $decision = (string)($_POST['decision'] ?? '');
        $responseNote = trim((string)($_POST['seller_response'] ?? ''));
        $retRes = process_order_return($pdo, $user, $returnId, $decision, $responseNote);
        set_flash($retRes['flash_type'], $retRes['message']);
        redirect_to('orders');
    }

    if ($action === 'report_order_user') {
        if (!$isSeller && !$isBuyer && !$isAdmin) {
            set_flash('error', 'Permission denied.');
            redirect_to('orders');
        }
        $counterpartyId = $isBuyer ? (int)$order['seller_id'] : (int)$order['buyer_id'];
        $repRes = submit_safety_report(
            $pdo,
            $userId,
            (string)($_POST['reason'] ?? ''),
            trim((string)($_POST['details'] ?? '')) . " (Order #{$orderId})",
            (int)$order['product_id'],
            $counterpartyId,
            null,
            !empty($_POST['also_block'])
        );
        set_flash($repRes['flash_type'], $repRes['message']);
        redirect_to('orders');
    }

    if ($action === 'toggle_block_counterparty') {
        if (!$isSeller && !$isBuyer) {
            set_flash('error', 'Permission denied.');
            redirect_to('orders');
        }
        $counterpartyId = $isBuyer ? (int)$order['seller_id'] : (int)$order['buyer_id'];
        $blkState = is_chat_blocked($pdo, $userId, $counterpartyId);
        if ($blkState['by_me']) {
            unblock_user_account($pdo, $userId, $counterpartyId);
            set_flash('success', 'User unblocked.');
        } else {
            $blkRes = block_user_account($pdo, $userId, $counterpartyId, "Blocked from Order #{$orderId}");
            set_flash($blkRes['flash_type'], $blkRes['message']);
        }
        redirect_to('orders');
    }

    if (!$isSeller && !$isBuyer && !$isAdmin) {
        set_flash('error', 'Permission denied.');
        redirect_to('orders');
    }

    if ($action === 'request_cash_payment') {
        if (!$isBuyer || !in_array($order['status'], ['pending', 'confirmed'], true) || ($order['payment_status'] ?? 'unpaid') !== 'unpaid') {
            set_flash('error', 'In-person cash logging is only available on unpaid active orders.');
            redirect_to('orders');
        }
        $pdo->prepare("UPDATE orders SET payment_status = 'pending', payment_method = 'cash_meetup' WHERE order_id = ?")
            ->execute([$orderId]);
        set_flash('info', 'Cash payment logged for Order #' . $orderId . '. Ask the seller to tap Confirm Cash Received at the meetup.');
        redirect_to('orders');
    }

    if ($action === 'confirm_cash_payment') {
        if ((!$isSeller && !$isAdmin) || ($order['payment_status'] ?? 'unpaid') !== 'pending' || ($order['payment_method'] ?? '') !== 'cash_meetup') {
            set_flash('error', 'Pending in-person cash payment confirmation not found.');
            redirect_to('orders');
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
        redirect_to('orders');
    }

    if ($action === 'confirm_meetup') {
        if (!$isBuyer || !in_array($order['status'], ['pending', 'confirmed'], true)) {
            set_flash('error', 'Only the buyer on an active order can confirm the meetup.');
            redirect_to('orders');
        }
        if (($order['payment_status'] ?? 'unpaid') !== 'paid') {
            set_flash('warning', 'Please pay via M-Pesa (or log cash payment) before confirming the meetup.');
            redirect_to('orders');
        }
        $stockRes = complete_order_and_update_stock($pdo, $orderId);
        $stockNote = $stockRes['marked_sold']
            ? ' Listing automatically marked Sold.'
            : ($stockRes['remaining_stock'] > 0 ? " {$stockRes['remaining_stock']} unit(s) left in stock." : '');
        set_flash('success', 'Meetup confirmed! Order #' . $orderId . ' is completed.' . $stockNote);
        redirect_to('orders');
    }

    if ($action === 'verify_direct_mpesa') {
        if (!$isSeller && !$isAdmin) {
            set_flash('error', 'Only the seller can verify a direct M-Pesa payment.');
            redirect_to('orders');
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
            redirect_to('orders');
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
        redirect_to('orders');
    }

    $newStatus = (string)($_POST['status'] ?? '');
    $isPaid = ($order['payment_status'] ?? 'unpaid') === 'paid';
    $allowed = false;
    if (($isSeller || $isAdmin) && in_array($newStatus, ['confirmed', 'completed', 'cancelled'], true)) {
        // Paid orders can only be cancelled by an administrator after payment resolution
        if ($newStatus === 'cancelled' && $isPaid && !$isAdmin) {
            set_flash('warning', 'Paid orders require administrator assistance to cancel or refund.');
            redirect_to('orders');
        }
        if ($newStatus === 'completed') {
            if (!$isPaid) {
                set_flash('warning', 'Orders cannot be marked Completed while unpaid. Have the buyer pay via M-Pesa or log in-person cash first.');
                redirect_to('orders');
            }
            $expectedPin = trim((string)($order['meetup_code'] ?? ''));
            $submittedPin = trim((string)($_POST['meetup_pin'] ?? ''));
            if (!$isAdmin && $expectedPin !== '' && !hash_equals($expectedPin, $submittedPin)) {
                set_flash('error', 'Enter the buyer\'s 6-digit Meetup PIN to mark this order Completed (or ask the buyer to tap Confirm Meetup Happened).');
                redirect_to('orders');
            }
        }
        $allowed = true;
    } elseif ($isBuyer && $newStatus === 'cancelled' && !$isPaid && in_array($order['status'], ['pending', 'confirmed'], true)) {
        $allowed = true;
    }

    if ($allowed) {
        try {
            if ($newStatus === 'completed') {
                $stockRes = complete_order_and_update_stock($pdo, $orderId);
                if ($stockRes['marked_sold']) {
                    set_flash('success', 'Order #' . $orderId . ' marked Completed and listing automatically marked Sold.');
                } else {
                    set_flash('success', 'Order #' . $orderId . ' marked Completed (' . $stockRes['remaining_stock'] . ' unit(s) remaining).');
                }
            } else {
                $pdo->prepare('UPDATE orders SET status = ? WHERE order_id = ?')->execute([$newStatus, $orderId]);
                set_flash('success', 'Order #' . $orderId . ' updated to ' . ucfirst($newStatus) . '.');
            }
        } catch (Throwable $e) {
            set_flash('error', 'Could not update order.');
        }
    }

    redirect_to('orders');
}

$ordersStmt = $pdo->prepare(
    "SELECT o.*, p.title AS product_title, p.image_path, p.pickup_place AS listing_pickup_place, p.location AS listing_zone,
            b.full_name AS buyer_name, b.phone AS buyer_phone,
            s.full_name AS seller_name, s.phone AS seller_phone,
            r.review_id, r.rating AS review_rating,
            rt.return_id, rt.status AS return_status, rt.reason AS return_reason, rt.details AS return_details,
            rt.pickup_place AS return_pickup_place, rt.seller_response AS return_seller_response,
            (SELECT mt.mpesa_receipt_number FROM mpesa_transactions mt WHERE mt.order_id = o.order_id AND mt.status = 'paid' ORDER BY mt.transaction_id DESC LIMIT 1) AS mpesa_receipt,
            (SELECT mt2.mpesa_receipt_number FROM mpesa_transactions mt2 WHERE mt2.order_id = o.order_id AND mt2.mode = 'direct_send' AND mt2.status = 'pending' ORDER BY mt2.transaction_id DESC LIMIT 1) AS pending_direct_code,
            (SELECT mt3.checkout_request_id FROM mpesa_transactions mt3 WHERE mt3.order_id = o.order_id AND mt3.mode = 'direct_send' AND mt3.status = 'pending' ORDER BY mt3.transaction_id DESC LIMIT 1) AS pending_direct_checkout
     FROM orders o
     JOIN products p ON o.product_id = p.product_id
     JOIN users b ON o.buyer_id = b.user_id
     JOIN users s ON o.seller_id = s.user_id
     LEFT JOIN reviews r ON r.order_id = o.order_id
     LEFT JOIN order_returns rt ON rt.order_id = o.order_id
     WHERE o.buyer_id = ? OR o.seller_id = ?
     ORDER BY o.created_at DESC, o.order_id DESC"
);
$ordersStmt->execute([$userId, $userId]);
$allOrders = $ordersStmt->fetchAll();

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

$pageTitle = 'Orders & Returns';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="container">
    <div class="page-head">
        <div>
            <h1>Orders &amp; 48h Returns</h1>
            <p class="text-muted" style="margin:0.2rem 0 0;">Track M-Pesa payments, seller university pickup places, handover confirmations, and 48-hour returns.</p>
        </div>
        <a href="./#catalog" class="btn btn-outline">Browse Listings</a>
    </div>

    <?php if ($counts['all'] > 0): ?>
        <div class="order-tabs" role="tablist" aria-label="Filter orders">
            <a href="orders?view=all" class="order-tab <?= $viewFilter === 'all' ? 'active' : '' ?>">All Orders (<?= $counts['all'] ?>)</a>
            <a href="orders?view=active" class="order-tab <?= $viewFilter === 'active' ? 'active' : '' ?>">Active Orders (<?= $counts['active'] ?>)</a>
            <a href="orders?view=buying" class="order-tab <?= $viewFilter === 'buying' ? 'active' : '' ?>">Buying (<?= $counts['buying'] ?>)</a>
            <a href="orders?view=selling" class="order-tab <?= $viewFilter === 'selling' ? 'active' : '' ?>">Selling (<?= $counts['selling'] ?>)</a>
        </div>
    <?php endif; ?>

    <?php if (empty($orders)): ?>
        <div class="empty-state">
            <h3>No orders yet</h3>
            <p>Tap <strong>Pay with M-Pesa</strong> on any listing page to order for collection at the seller&rsquo;s university pickup place.</p>
            <a href="./#catalog" class="btn btn-primary mt-1">Explore Marketplace</a>
        </div>
    <?php else: ?>
        <div class="card">
            <div class="table-wrap">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Order / Item</th>
                            <th>Counterparty</th>
                            <th>University Pickup Place</th>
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
                                            <a href="product?id=<?= (int)$ord['product_id'] ?>" style="font-weight:600; color:var(--text);">
                                                <?= e($ord['product_title']) ?>
                                            </a>
                                            <div class="text-muted" style="font-size:0.77rem;">
                                                Order #<?= (int)$ord['order_id'] ?> &bull; <?= e(time_ago($ord['created_at'])) ?>
                                            </div>
                                            <?php if (!empty($ord['notes'])): ?>
                                                <div class="text-muted" style="font-size:0.78rem;">Note: <?= e($ord['notes']) ?></div>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                </td>
                                <td>
                                    <?php
                                    $paySt = $ord['payment_status'] ?? 'unpaid';
                                    $payMethod = $ord['payment_method'] ?? 'unpaid';
                                    $counterpartyId = $iAmSeller ? (int)$ord['buyer_id'] : (int)$ord['seller_id'];
                                    $cpName = $iAmSeller ? e_pii($ord['buyer_name']) : e_pii($ord['seller_name']);
                                    $cpBlock = is_chat_blocked($pdo, $userId, $counterpartyId);
                                    ?>
                                    <strong><?= $iAmSeller ? 'Buyer: ' . $cpName : 'Seller: ' . $cpName ?></strong>
                                    <?php if ($paySt === 'paid'): ?>
                                        <div class="text-muted" style="font-size:0.78rem;"><?= $iAmSeller ? e_pii($ord['buyer_phone']) : e_pii($ord['seller_phone']) ?></div>
                                    <?php else: ?>
                                        <div class="text-muted" style="font-size:0.76rem;">Phone hidden until paid</div>
                                    <?php endif; ?>
                                    <?php if ($counterpartyId !== $userId): ?>
                                        <div style="display:flex; gap:0.45rem; flex-wrap:wrap; margin-top:0.3rem;">
                                            <button type="button" class="btn btn-sm btn-outline" style="padding:0.15rem 0.45rem; font-size:0.72rem; color:var(--danger); border-color:#fecaca;" data-open-modal="orderReportModal<?= (int)$ord['order_id'] ?>">
                                                Report
                                            </button>
                                            <form method="post" action="orders" style="margin:0;">
                                                <?= csrf_field() ?>
                                                <input type="hidden" name="action" value="toggle_block_counterparty">
                                                <input type="hidden" name="order_id" value="<?= (int)$ord['order_id'] ?>">
                                                <button type="submit" class="btn btn-sm btn-outline" style="padding:0.15rem 0.45rem; font-size:0.72rem;">
                                                    <?= $cpBlock['by_me'] ? 'Unblock' : 'Block' ?>
                                                </button>
                                            </form>
                                        </div>
                                        <div class="modal-backdrop" id="orderReportModal<?= (int)$ord['order_id'] ?>" role="dialog" aria-modal="true">
                                            <div class="modal-card">
                                                <div style="display:flex; justify-content:space-between; align-items:center;">
                                                    <h3 style="margin:0;">Report <?= $cpName ?></h3>
                                                    <button type="button" class="alert-close" data-close-modal>&times;</button>
                                                </div>
                                                <p class="text-muted" style="font-size:0.85rem;">Order #<?= (int)$ord['order_id'] ?> &bull; <?= e($ord['product_title']) ?></p>
                                                <form method="post" action="orders">
                                                    <?= csrf_field() ?>
                                                    <input type="hidden" name="action" value="report_order_user">
                                                    <input type="hidden" name="order_id" value="<?= (int)$ord['order_id'] ?>">
                                                    <div class="form-group">
                                                        <label>Reason</label>
                                                        <select name="reason" class="form-control" required>
                                                            <option value="No-show at campus pickup">No-show at campus pickup</option>
                                                            <option value="Suspected fraud or scam">Suspected fraud or scam</option>
                                                            <option value="Faulty or counterfeit item">Faulty or counterfeit item</option>
                                                            <option value="Harassment or abusive conduct">Harassment or abusive conduct</option>
                                                            <option value="Refused eligible 48h return">Refused eligible 48h return</option>
                                                        </select>
                                                    </div>
                                                    <div class="form-group">
                                                        <label>Details</label>
                                                        <textarea name="details" rows="3" class="form-control" placeholder="Describe what happened..."></textarea>
                                                    </div>
                                                    <div class="form-group" style="display:flex; align-items:center; gap:0.5rem;">
                                                        <input type="checkbox" id="alsoBlockOrder<?= (int)$ord['order_id'] ?>" name="also_block" value="1" style="width:16px; height:16px; accent-color:var(--primary);">
                                                        <label for="alsoBlockOrder<?= (int)$ord['order_id'] ?>" style="margin:0; font-weight:500; cursor:pointer;">Also block this user</label>
                                                    </div>
                                                    <div style="display:flex; justify-content:flex-end; gap:0.5rem;">
                                                        <button type="button" class="btn btn-outline" data-close-modal>Cancel</button>
                                                        <button type="submit" class="btn btn-danger">Submit Report</button>
                                                    </div>
                                                </form>
                                            </div>
                                        </div>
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
                                            <div class="text-muted" style="font-size:0.76rem; margin-top:2px;">Pickup PIN: <strong><code><?= e($ord['meetup_code']) ?></code></strong></div>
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
                                            <form method="post" action="orders" style="display:inline-flex; gap:0.35rem; flex-wrap:wrap;">
                                                <?= csrf_field() ?>
                                                <input type="hidden" name="action" value="verify_direct_mpesa">
                                                <input type="hidden" name="order_id" value="<?= (int)$ord['order_id'] ?>">
                                                <input type="hidden" name="checkout_request_id" value="<?= e($ord['pending_direct_checkout']) ?>">
                                                <button type="submit" name="decision" value="approve" class="btn btn-sm btn-primary">Confirm M-Pesa (<?= e($ord['pending_direct_code']) ?>)</button>
                                                <button type="submit" name="decision" value="reject" class="btn btn-sm btn-danger">Reject Code</button>
                                            </form>
                                        <?php endif; ?>
                                        <?php if (($iAmSeller || $user['role'] === 'admin') && $paySt === 'pending' && $payMethod === 'cash_meetup'): ?>
                                            <form method="post" action="orders" style="display:inline-flex; gap:0.35rem; flex-wrap:wrap;">
                                                <?= csrf_field() ?>
                                                <input type="hidden" name="action" value="confirm_cash_payment">
                                                <input type="hidden" name="order_id" value="<?= (int)$ord['order_id'] ?>">
                                                <button type="submit" name="decision" value="approve" class="btn btn-sm btn-primary">Confirm Cash Received</button>
                                                <button type="submit" name="decision" value="reject" class="btn btn-sm btn-danger">Reject</button>
                                            </form>
                                        <?php endif; ?>
                                        <?php if ($iAmBuyer && in_array($ord['status'], ['pending', 'confirmed'], true) && $paySt !== 'paid'): ?>
                                            <a href="mpesa_pay?order_id=<?= (int)$ord['order_id'] ?>" class="btn btn-sm btn-accent">
                                                <?= $paySt === 'pending' && $payMethod !== 'cash_meetup' ? 'Complete M-Pesa' : 'Pay with M-Pesa' ?>
                                            </a>
                                            <?php if ($paySt === 'unpaid'): ?>
                                                <form method="post" action="orders" style="display:inline;" data-confirm="Log that you paid cash in person at the meetup? Note: Cash deals do not unlock seller Trust Score points or star reviews.">
                                                    <?= csrf_field() ?>
                                                    <input type="hidden" name="action" value="request_cash_payment">
                                                    <input type="hidden" name="order_id" value="<?= (int)$ord['order_id'] ?>">
                                                    <button type="submit" class="btn btn-sm btn-outline">Paid Cash at Meetup</button>
                                                </form>
                                            <?php endif; ?>
                                        <?php endif; ?>
                                        <?php if ($iAmBuyer && in_array($ord['status'], ['pending', 'confirmed'], true) && $paySt === 'paid'): ?>
                                            <form method="post" action="orders" style="display:inline;">
                                                <?= csrf_field() ?>
                                                <input type="hidden" name="action" value="confirm_meetup">
                                                <input type="hidden" name="order_id" value="<?= (int)$ord['order_id'] ?>">
                                                <button type="submit" class="btn btn-sm btn-primary">Confirm Pickup Happened</button>
                                            </form>
                                        <?php endif; ?>
                                        <?php if (in_array($ord['status'], ['pending', 'confirmed'], true)): ?>
                                            <form method="post" action="orders" style="display:inline-flex; gap:0.35rem; flex-wrap:wrap; align-items:center;">
                                                <?= csrf_field() ?>
                                                <input type="hidden" name="action" value="update_status">
                                                <input type="hidden" name="order_id" value="<?= (int)$ord['order_id'] ?>">
                                                <?php if ($iAmSeller && $ord['status'] === 'pending'): ?>
                                                    <button type="submit" name="status" value="confirmed" class="btn btn-sm btn-outline">Confirm Order</button>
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
                                        <?php elseif ($ord['status'] === 'completed'): ?>
                                            <?php
                                            $retStatus = (string)($ord['return_status'] ?? '');
                                            $retElig = order_return_eligibility($ord);
                                            ?>
                                            <?php if ($iAmBuyer): ?>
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
                                                            <form method="post" action="orders">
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

                                                <?php if ($retStatus === 'requested'): ?>
                                                    <span class="badge badge-warning">Return Requested</span>
                                                <?php elseif ($retStatus === 'approved'): ?>
                                                    <span class="badge badge-info" title="Drop off at <?= e((string)$ord['return_pickup_place']) ?>">Return Approved (Drop at <?= e((string)$ord['return_pickup_place']) ?>)</span>
                                                <?php elseif ($retStatus === 'rejected'): ?>
                                                    <span class="badge badge-danger" title="<?= e((string)($ord['return_seller_response'] ?? 'Declined')) ?>">Return Declined</span>
                                                <?php elseif ($retStatus === 'returned'): ?>
                                                    <span class="badge badge-success">Returned &amp; Refunded</span>
                                                <?php elseif ($retElig['eligible']): ?>
                                                    <button type="button" class="btn btn-sm btn-outline" data-open-modal="returnModal<?= (int)$ord['order_id'] ?>">
                                                        Request Return (<?= (int)$retElig['hours_left'] ?>h left)
                                                    </button>
                                                    <div class="modal-backdrop" id="returnModal<?= (int)$ord['order_id'] ?>" role="dialog" aria-modal="true">
                                                        <div class="modal-card">
                                                            <div style="display:flex; justify-content:space-between; align-items:center;">
                                                                <h3 style="margin:0;">Request 48-Hour Return</h3>
                                                                <button type="button" class="alert-close" data-close-modal>&times;</button>
                                                            </div>
                                                            <p class="text-muted" style="font-size:0.85rem;">
                                                                Item: <strong><?= e($ord['product_title']) ?></strong><br>
                                                                Time remaining in 48h window: <strong><?= (int)$retElig['hours_left'] ?>h <?= (int)$retElig['minutes_left'] ?>m</strong><br>
                                                                University drop-off spot: <strong><?= e((string)$ord['meetup_location']) ?></strong>
                                                            </p>
                                                            <form method="post" action="orders">
                                                                <?= csrf_field() ?>
                                                                <input type="hidden" name="action" value="request_return">
                                                                <input type="hidden" name="order_id" value="<?= (int)$ord['order_id'] ?>">
                                                                <div class="form-group">
                                                                    <label>Return Reason</label>
                                                                    <select name="reason" class="form-control" required>
                                                                        <option value="Item not as described">Item not as described</option>
                                                                        <option value="Faulty or damaged at handover">Faulty or damaged</option>
                                                                        <option value="Wrong item / size / model">Wrong item, size, or model</option>
                                                                        <option value="Missing accessories">Missing parts or accessories</option>
                                                                    </select>
                                                                </div>
                                                                <div class="form-group">
                                                                    <label>Details</label>
                                                                    <textarea name="details" rows="3" class="form-control" required placeholder="Explain the issue briefly for the seller..."></textarea>
                                                                </div>
                                                                <div style="display:flex; justify-content:flex-end; gap:0.5rem;">
                                                                    <button type="button" class="btn btn-outline" data-close-modal>Cancel</button>
                                                                    <button type="submit" class="btn btn-danger">Submit Return Request</button>
                                                                </div>
                                                            </form>
                                                        </div>
                                                    </div>
                                                <?php elseif ($retElig['expired']): ?>
                                                    <span class="badge badge-neutral">48h Return Window Closed</span>
                                                <?php endif; ?>
                                            <?php elseif (($iAmSeller || $user['role'] === 'admin') && !empty($ord['return_id'])): ?>
                                                <?php if ($retStatus === 'requested'): ?>
                                                    <div style="display:flex; flex-direction:column; gap:0.35rem;">
                                                        <span class="badge badge-warning">Return Requested: <?= e((string)$ord['return_reason']) ?></span>
                                                        <?php if (!empty($ord['return_details'])): ?>
                                                            <small class="text-muted"><?= e((string)$ord['return_details']) ?></small>
                                                        <?php endif; ?>
                                                        <form method="post" action="orders" style="display:flex; gap:0.35rem; flex-wrap:wrap;">
                                                            <?= csrf_field() ?>
                                                            <input type="hidden" name="action" value="process_return">
                                                            <input type="hidden" name="order_id" value="<?= (int)$ord['order_id'] ?>">
                                                            <input type="hidden" name="return_id" value="<?= (int)$ord['return_id'] ?>">
                                                            <button type="submit" name="decision" value="approve" class="btn btn-sm btn-primary">Approve Return</button>
                                                            <button type="submit" name="decision" value="reject" class="btn btn-sm btn-danger">Decline</button>
                                                        </form>
                                                    </div>
                                                <?php elseif ($retStatus === 'approved'): ?>
                                                    <form method="post" action="orders" style="display:inline-flex; gap:0.35rem; flex-wrap:wrap; align-items:center;">
                                                        <?= csrf_field() ?>
                                                        <input type="hidden" name="action" value="process_return">
                                                        <input type="hidden" name="order_id" value="<?= (int)$ord['order_id'] ?>">
                                                        <input type="hidden" name="return_id" value="<?= (int)$ord['return_id'] ?>">
                                                        <span class="badge badge-info">Return Approved</span>
                                                        <button type="submit" name="decision" value="returned" class="btn btn-sm btn-primary">Confirm Returned &amp; Refunded</button>
                                                    </form>
                                                <?php elseif ($retStatus === 'returned'): ?>
                                                    <span class="badge badge-success">Returned &amp; Restocked</span>
                                                <?php elseif ($retStatus === 'rejected'): ?>
                                                    <span class="badge badge-danger">Return Declined</span>
                                                <?php endif; ?>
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
