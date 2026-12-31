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
                rt.status AS return_status,
                (SELECT mt.mpesa_receipt_number FROM mpesa_transactions mt
                 WHERE mt.order_id = o.order_id AND mt.mode = 'direct_send' AND mt.status = 'pending'
                 ORDER BY mt.transaction_id DESC LIMIT 1) AS pending_direct_code
         FROM orders o
         JOIN products p ON o.product_id = p.product_id
         JOIN users b ON o.buyer_id = b.user_id
         JOIN users s ON o.seller_id = s.user_id
         LEFT JOIN reviews r ON r.order_id = o.order_id
         LEFT JOIN order_returns rt ON rt.order_id = o.order_id
         WHERE (o.buyer_id = ? OR o.seller_id = ?)
           AND (
               o.status IN ('pending', 'confirmed')
               OR (o.buyer_id = ? AND o.status = 'completed' AND o.payment_status = 'paid' AND o.payment_method != 'cash_meetup' AND r.review_id IS NULL)
               OR (rt.return_id IS NOT NULL AND rt.status IN ('requested', 'approved'))
           )
         ORDER BY o.created_at DESC, o.order_id DESC
         LIMIT 8"
    );
    $ordStmt->execute([$userId, $userId, $userId]);
    $orderRows = $ordStmt->fetchAll();

    $orderAlertsCount = 0;
    foreach ($orderRows as $row) {
        $orderId = (int)$row['order_id'];
        $ordCode = (string)$orderId;
        $title = (string)$row['product_title'];
        $iAmSeller = (int)$row['seller_id'] === $userId;
        $iAmBuyer = (int)$row['buyer_id'] === $userId;
        $buyerFirst = explode(' ', pii_decrypt($row['buyer_name']))[0] ?: 'A buyer';
        $sellerFirst = explode(' ', pii_decrypt($row['seller_name']))[0] ?: 'the seller';
        $payStatus = (string)($row['payment_status'] ?? 'unpaid');
        $payMethod = (string)($row['payment_method'] ?? 'unpaid');
        $pendingCode = (string)($row['pending_direct_code'] ?? '');
        $timeLabel = time_ago((string)$row['created_at']);

        if ($iAmSeller && ($row['return_status'] ?? '') === 'requested') {
            $orderAlertsCount++;
            $items[] = [
                'id'    => "ord-return-req-{$orderId}",
                'type'  => 'order',
                'title' => "Return Request (#{$ordCode})",
                'body'  => "{$buyerFirst} requested a 48h return for \"{$title}\".",
                'url'   => 'orders?view=selling',
                'time'  => $timeLabel,
            ];
        } elseif ($iAmBuyer && ($row['return_status'] ?? '') === 'approved') {
            $orderAlertsCount++;
            $items[] = [
                'id'    => "ord-return-ok-{$orderId}",
                'type'  => 'order',
                'title' => "Return Approved (#{$ordCode})",
                'body'  => "{$sellerFirst} approved your return for \"{$title}\". Check Orders for drop-off details.",
                'url'   => 'orders?view=buying',
                'time'  => $timeLabel,
            ];
        }

        if ($iAmSeller && $pendingCode !== '') {
            $orderAlertsCount++;
            $items[] = [
                'id'    => "ord-mpesa-{$orderId}-{$pendingCode}",
                'type'  => 'order',
                'title' => "Verify M-Pesa Code (#{$ordCode})",
                'body'  => "{$buyerFirst} submitted {$pendingCode} for \"{$title}\".",
                'url'   => 'orders?view=selling',
                'time'  => $timeLabel,
            ];
        } elseif ($iAmSeller && $payStatus === 'pending' && $payMethod === 'cash_meetup') {
            $orderAlertsCount++;
            $items[] = [
                'id'    => "ord-cash-{$orderId}",
                'type'  => 'order',
                'title' => "Confirm Cash Payment (#{$ordCode})",
                'body'  => "{$buyerFirst} logged cash paid at meetup for \"{$title}\".",
                'url'   => 'orders?view=selling',
                'time'  => $timeLabel,
            ];
        } elseif ($iAmSeller && $row['status'] === 'pending') {
            $orderAlertsCount++;
            $items[] = [
                'id'    => "ord-new-{$orderId}",
                'type'  => 'order',
                'title' => "New Order Request (#{$ordCode})",
                'body'  => "{$buyerFirst} ordered \"{$title}\" (" . format_kes($row['agreed_price']) . ').',
                'url'   => 'orders?view=selling',
                'time'  => $timeLabel,
            ];
        } elseif ($iAmSeller && $row['status'] === 'confirmed') {
            $orderAlertsCount++;
            $items[] = [
                'id'    => "ord-seller-{$orderId}-{$payStatus}",
                'type'  => 'order',
                'title' => $payStatus === 'paid' ? "M-Pesa Paid (#{$ordCode})" : "Active Order (#{$ordCode})",
                'body'  => $payStatus === 'paid'
                    ? "Payment received for \"{$title}\". Ready for campus pickup handoff."
                    : "Order confirmed with {$buyerFirst} for \"{$title}\".",
                'url'   => 'orders?view=selling',
                'time'  => $timeLabel,
            ];
        } elseif ($iAmBuyer && $row['status'] === 'confirmed') {
            $orderAlertsCount++;
            $items[] = [
                'id'    => "ord-confirmed-{$orderId}-{$payStatus}",
                'type'  => 'order',
                'title' => "Order Confirmed (#{$ordCode})",
                'body'  => ($payStatus === 'paid' ? 'Paid & confirmed' : 'Seller confirmed') . " for \"{$title}\". Confirm pickup after handover.",
                'url'   => 'orders?view=buying',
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
                'url'   => 'orders?view=buying',
                'time'  => $timeLabel,
            ];
        } elseif ($iAmBuyer && $row['status'] === 'completed' && empty($row['review_id'])) {
            $orderAlertsCount++;
            $items[] = [
                'id'    => "ord-review-{$orderId}",
                'type'  => 'review',
                'title' => "Rate {$sellerFirst} (#{$ordCode})",
                'body'  => "Completed pickup for \"{$title}\". Tap to leave a review.",
                'url'   => 'orders?view=all',
                'time'  => $timeLabel,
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
                'url'   => 'messages?product_id=' . (int)$mRow['product_id'] . '&with=' . (int)$mRow['sender_id'],
                'time'  => time_ago((string)$mRow['sent_at']),
            ];
        }
    }

    // 3. Admin pending reports, verification requests, and (Main Admin) account ban/deletion approvals
    $pendingReports = 0;
    $pendingVerifications = 0;
    $pendingAccountActions = 0;
    if ($role === 'admin') {
        $pendingReports = (int)$pdo->query("SELECT COUNT(*) FROM reports WHERE status = 'pending'")->fetchColumn();
        if ($pendingReports > 0) {
            $items[] = [
                'id'    => "admin-reports-{$pendingReports}",
                'type'  => 'admin',
                'title' => 'Pending Listing Reports',
                'body'  => "{$pendingReports} report" . ($pendingReports === 1 ? ' awaits' : 's await') . ' admin review.',
                'url'   => 'admin?tab=reports',
                'time'  => 'Moderation',
            ];
        }
        $pendingVerifications = (int)$pdo->query("SELECT COUNT(*) FROM verification_requests WHERE status = 'pending'")->fetchColumn();
        if ($pendingVerifications > 0) {
            $items[] = [
                'id'    => "admin-verify-{$pendingVerifications}",
                'type'  => 'admin',
                'title' => 'Seller Verification Requests',
                'body'  => "{$pendingVerifications} seller verification request" . ($pendingVerifications === 1 ? '' : 's') . ' pending review.',
                'url'   => 'admin?tab=users',
                'time'  => 'Moderation',
            ];
        }
        $primaryStmt = $pdo->prepare('SELECT is_primary_admin FROM users WHERE user_id = ? LIMIT 1');
        $primaryStmt->execute([$userId]);
        if ((int)$primaryStmt->fetchColumn() === 1) {
            $pendingAccountActions = (int)$pdo->query("SELECT COUNT(*) FROM admin_action_requests WHERE status = 'pending'")->fetchColumn();
            if ($pendingAccountActions > 0) {
                $items[] = [
                    'id'    => "admin-actions-{$pendingAccountActions}",
                    'type'  => 'admin',
                    'title' => 'Account Ban / Deletion Approvals',
                    'body'  => "{$pendingAccountActions} moderation action request" . ($pendingAccountActions === 1 ? '' : 's') . ' awaiting Main Admin approval.',
                    'url'   => 'admin?tab=users',
                    'time'  => 'Approval',
                ];
            }
        }
    }

    $totalCount = $orderAlertsCount + $unreadMessages + $pendingReports + $pendingVerifications + $pendingAccountActions;

    return [
        'unread_messages' => $unreadMessages,
        'order_alerts'    => $orderAlertsCount,
        'pending_reports' => $pendingReports + $pendingVerifications + $pendingAccountActions,
        'total'           => $totalCount,
        'items'           => array_slice($items, 0, 10),
    ];
}
