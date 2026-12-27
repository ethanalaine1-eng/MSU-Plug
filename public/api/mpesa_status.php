<?php
/**
 * Authenticated M-Pesa Payment Status Polling Endpoint
 */

declare(strict_types=1);

require_once __DIR__ . '/../../includes/db.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/helpers.php';
require_once __DIR__ . '/../../includes/mpesa.php';

send_security_headers();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');

$user = current_user();
if (!$user) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'Unauthorized']);
    exit;
}

$pdo = get_db();
$orderId = (int)($_GET['order_id'] ?? 0);

$ordStmt = $pdo->prepare('SELECT order_id, buyer_id, status, payment_status FROM orders WHERE order_id = ? LIMIT 1');
$ordStmt->execute([$orderId]);
$order = $ordStmt->fetch();

if (!$order || ((int)$order['buyer_id'] !== (int)$user['user_id'] && $user['role'] !== 'admin')) {
    http_response_code(404);
    echo json_encode(['ok' => false, 'error' => 'Order not found']);
    exit;
}

$txStmt = $pdo->prepare('SELECT * FROM mpesa_transactions WHERE order_id = ? ORDER BY transaction_id DESC LIMIT 1');
$txStmt->execute([$orderId]);
$tx = $txStmt->fetch();

// If live/sandbox STK Push is still pending after 5s, check Daraja STK Query as a fallback
if ($tx && $tx['status'] === 'pending' && $tx['mode'] !== 'simulation') {
    $createdTs = db_timestamp((string)$tx['created_at']);
    $elapsed = $createdTs !== false ? (time() - $createdTs) : 0;
    if ($elapsed >= 5) {
        mpesa_query_stk_status($pdo, $tx);
        $ordStmt->execute([$orderId]);
        $order = $ordStmt->fetch();
        $txStmt->execute([$orderId]);
        $tx = $txStmt->fetch();
    }
}

echo json_encode([
    'ok'             => true,
    'order_id'       => (int)$order['order_id'],
    'order_status'   => (string)$order['status'],
    'payment_status' => (string)($order['payment_status'] ?? 'unpaid'),
    'tx_status'      => $tx ? (string)$tx['status'] : 'none',
    'receipt'        => $tx['mpesa_receipt_number'] ?? null,
], JSON_UNESCAPED_SLASHES);
