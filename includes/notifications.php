<?php
/**
 * Notification Aggregation Helpers (Orders, M-Pesa, Unread Messages & Admin Moderation)
 */

declare(strict_types=1);

require_once __DIR__ . '/helpers.php';

/**
 * Collects live actionable notifications and badge counts for the signed-in user.
 */
function get_user_notifications(PDO $pdo, int $userId, string $role = 'buyer'): array
{
    $items = [];

    // 1. Order & M-Pesa alerts (buying + selling)
    $ordStmt = $pdo->prepare(
        "SELECT o.order_id, o.buyer_id, o.seller_id, o.product_id, o.status, o.payment_status,
                o.payment_method, o.agreed_price, o.created_at, p.title AS product_title,
                b.full_name AS buyer_name, s.full_name AS seller_name,
                r.review_id,
                (SELECT mt.mpesa_receipt_number FROM mpesa_transactions mt
                 WHERE mt.order_id = o.order_id AND mt.mode = 'direct_send' AND mt.status = 'pending'
                 ORDER BY mt.transaction_id DESC LIMIT 1) AS pending_direct_code
         FROM orders o
         JOIN products p ON o.product_id = p.product_id
         JOIN users b ON o.buyer_id = b.user_id
         JOIN users s ON o.seller_id = s.user_id
         LEFT JOIN reviews r ON r.order_id = o.order_id
         WHERE (o.buyer_id = ? OR o.seller_id = ?)
           AND (
               o.status IN ('pending', 'confirmed')
               OR (o.buyer_id = ? AND o.status = 'completed' AND o.payment_status = 'paid' AND o.payment_method != 'cash_meetup' AND r.review_id IS NULL)
           )
         ORDER BY o.created_at DESC, o.order_id DESC
         LIMIT 8"
    );
    $ordStmt->execute([$userId, $userId, $userId]);
    $orderRows = $ordStmt->fetchAll();

    $orderAlertsCount = 0;
    foreach ($orderRows as $row) {
        $orderId = (int)$row['order_id'];
        $ordCode = 'ORD-' . str_pad((string)$orderId, 4, '0', STR_PAD_LEFT);
        $title = (string)$row['product_title'];
        $iAmSeller = (int)$row['seller_id'] === $userId;
        $iAmBuyer = (int)$row['buyer_id'] === $userId;
        $buyerFirst = explode(' ', pii_decrypt($row['buyer_name']))[0] ?: 'A buyer';
        $sellerFirst = explode(' ', pii_decrypt($row['seller_name']))[0] ?: 'the seller';
        $payStatus = (string)($row['payment_status'] ?? 'unpaid');
        $payMethod = (string)($row['payment_method'] ?? 'unpaid');
        $pendingCode = (string)($row['pending_direct_code'] ?? '');
        $timeLabel = time_ago((string)$row['created_at']);

        if ($iAmSeller && $pendingCode !== '') {
            $orderAlertsCount++;
            $items[] = [
                'id'    => "ord-mpesa-{$orderId}-{$pendingCode}",
                'type'  => 'order',
                'title' => "Verify M-Pesa Code (#{$ordCode})",
                'body'  => "{$buyerFirst} submitted {$pendingCode} for \"{$title}\".",
                'url'   => 'orders.php?view=selling',
                'time'  => $timeLabel,
            ];
        } elseif ($iAmSeller && $payStatus === 'pending' && $payMethod === 'cash_meetup') {
            $orderAlertsCount++;
            $items[] = [
                'id'    => "ord-cash-{$orderId}",
                'type'  => 'order',
                'title' => "Confirm Cash Payment (#{$ordCode})",
                'body'  => "{$buyerFirst} logged cash paid at meetup for \"{$title}\".",
                'url'   => 'orders.php?view=selling',
                'time'  => $timeLabel,
            ];
        } elseif ($iAmSeller && $row['status'] === 'pending') {
            $orderAlertsCount++;
            $items[] = [
                'id'    => "ord-new-{$orderId}",
                'type'  => 'order',
                'title' => "New Order Request (#{$ordCode})",
                'body'  => "{$buyerFirst} ordered \"{$title}\" (" . format_kes($row['agreed_price']) . ').',
                'url'   => 'orders.php?view=selling',
                'time'  => $timeLabel,
            ];
        } elseif ($iAmSeller && $row['status'] === 'confirmed') {
            $orderAlertsCount++;
            $items[] = [
                'id'    => "ord-seller-{$orderId}-{$payStatus}",
                'type'  => 'order',
                'title' => $payStatus === 'paid' ? "M-Pesa Paid (#{$ordCode})" : "Active Meetup (#{$ordCode})",
                'body'  => $payStatus === 'paid'
                    ? "Payment received for \"{$title}\". Ready for meetup handoff."
                    : "Meetup confirmed with {$buyerFirst} for \"{$title}\".",
                'url'   => 'orders.php?view=selling',
                'time'  => $timeLabel,
            ];
        } elseif ($iAmBuyer && $row['status'] === 'confirmed') {
            $orderAlertsCount++;
            $items[] = [
                'id'    => "ord-confirmed-{$orderId}-{$payStatus}",
                'type'  => 'order',
                'title' => "Order Confirmed (#{$ordCode})",
                'body'  => ($payStatus === 'paid' ? 'Paid & confirmed' : 'Seller confirmed') . " for \"{$title}\". Confirm meetup after pickup.",
                'url'   => 'orders.php?view=buying',
                'time'  => $timeLabel,
            ];
        } elseif ($iAmBuyer && $row['status'] === 'pending') {
            $orderAlertsCount++;
            $items[] = [
                'id'    => "ord-pending-{$orderId}-{$payStatus}",
                'type'  => 'order',
                'title' => $payStatus === 'pending' ? "M-Pesa Verification Pending (#{$ordCode})" : "Order Placed (#{$ordCode})",
                'body'  => $payStatus === 'pending'
                    ? "Waiting for payment confirmation on \"{$title}\"."
                    : "Pay with M-Pesa or await seller confirmation for \"{$title}\".",
                'url'   => 'orders.php?view=buying',
                'time'  => $timeLabel,
            ];
        } elseif ($iAmBuyer && $row['status'] === 'completed' && empty($row['review_id'])) {
            $orderAlertsCount++;
            $items[] = [
                'id'    => "ord-review-{$orderId}",
                'type'  => 'review',
                'title' => "Rate {$sellerFirst} (#{$ordCode})",
                'body'  => "Completed meetup for \"{$title}\". Tap to leave a review.",
                'url'   => 'orders.php?view=all',
                'time'  => $timeLabel,
            ];
        }
    }

    // 1b. Pending buyer offers (for sellers) & counter-offers (for buyers)
    $offerStmt = $pdo->prepare(
        "SELECT f.offer_id, f.buyer_id, f.seller_id, f.offered_price, f.counter_price, f.status, f.updated_at,
                p.title AS product_title, b.full_name AS buyer_name, s.full_name AS seller_name
         FROM offers f
         JOIN products p ON f.product_id = p.product_id
         JOIN users b ON f.buyer_id = b.user_id
         JOIN users s ON f.seller_id = s.user_id
         WHERE ((f.seller_id = ? AND f.status = 'pending') OR (f.buyer_id = ? AND f.status = 'countered'))
         ORDER BY f.updated_at DESC, f.offer_id DESC
         LIMIT 5"
    );
    $offerStmt->execute([$userId, $userId]);
    foreach ($offerStmt->fetchAll() as $oRow) {
        $orderAlertsCount++;
        $offerId = (int)$oRow['offer_id'];
        $pTitle = (string)$oRow['product_title'];
        $tAgo = time_ago((string)$oRow['updated_at']);
        if ((int)$oRow['seller_id'] === $userId && $oRow['status'] === 'pending') {
            $bFirst = explode(' ', pii_decrypt($oRow['buyer_name']))[0] ?: 'Buyer';
            $items[] = [
                'id'    => "offer-in-{$offerId}",
                'type'  => 'order',
                'title' => 'New Price Offer (' . format_kes($oRow['offered_price']) . ')',
                'body'  => "{$bFirst} made an offer on \"{$pTitle}\".",
                'url'   => 'orders.php#offersSection',
                'time'  => $tAgo,
            ];
        } else {
            $sFirst = explode(' ', pii_decrypt($oRow['seller_name']))[0] ?: 'Seller';
            $items[] = [
                'id'    => "offer-cnt-{$offerId}",
                'type'  => 'order',
                'title' => 'Counter-Offer (' . format_kes($oRow['counter_price']) . ')',
                'body'  => "{$sFirst} countered your offer on \"{$pTitle}\".",
                'url'   => 'orders.php#offersSection',
                'time'  => $tAgo,
            ];
        }
    }

    // 2. Unread Messages
    $msgCountStmt = $pdo->prepare('SELECT COUNT(*) FROM messages WHERE receiver_id = ? AND is_read = 0');
    $msgCountStmt->execute([$userId]);
    $unreadMessages = (int)$msgCountStmt->fetchColumn();

    if ($unreadMessages > 0) {
        $msgListStmt = $pdo->prepare(
            "SELECT m.message_id, m.product_id, m.sender_id, m.sent_at,
                    p.title AS product_title, u.full_name AS sender_name
             FROM messages m
             JOIN products p ON m.product_id = p.product_id
             JOIN users u ON m.sender_id = u.user_id
             WHERE m.receiver_id = ? AND m.is_read = 0
             ORDER BY m.sent_at DESC, m.message_id DESC
             LIMIT 4"
        );
        $msgListStmt->execute([$userId]);
        foreach ($msgListStmt->fetchAll() as $mRow) {
            $senderFirst = explode(' ', pii_decrypt($mRow['sender_name']))[0] ?: 'Someone';
            $items[] = [
                'id'    => 'msg-' . (int)$mRow['message_id'],
                'type'  => 'message',
                'title' => "Message from {$senderFirst}",
                'body'  => 'About "' . (string)$mRow['product_title'] . '"',
                'url'   => 'messages.php?product_id=' . (int)$mRow['product_id'] . '&with=' . (int)$mRow['sender_id'],
                'time'  => time_ago((string)$mRow['sent_at']),
            ];
        }
    }

    // 3. Admin pending reports
    $pendingReports = 0;
    if ($role === 'admin') {
        $pendingReports = (int)$pdo->query("SELECT COUNT(*) FROM reports WHERE status = 'pending'")->fetchColumn();
        if ($pendingReports > 0) {
            $items[] = [
                'id'    => "admin-reports-{$pendingReports}",
                'type'  => 'admin',
                'title' => 'Pending Listing Reports',
                'body'  => "{$pendingReports} report" . ($pendingReports === 1 ? ' awaits' : 's await') . ' admin review.',
                'url'   => 'admin.php?tab=reports',
                'time'  => 'Moderation',
            ];
        }
    }

    $totalCount = $orderAlertsCount + $unreadMessages + $pendingReports;

    return [
        'unread_messages' => $unreadMessages,
        'order_alerts'    => $orderAlertsCount,
        'pending_reports' => $pendingReports,
        'total'           => $totalCount,
        'items'           => array_slice($items, 0, 10),
    ];
}
