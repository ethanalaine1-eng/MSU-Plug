<?php
/**
 * Authenticated Notifications Polling Endpoint
 */

declare(strict_types=1);

require_once __DIR__ . '/../../includes/db.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/notifications.php';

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
$summary = get_user_notifications($pdo, (int)$user['user_id'], (string)$user['role']);

echo json_encode([
    'ok'              => true,
    'unread_messages' => $summary['unread_messages'],
    'order_alerts'    => $summary['order_alerts'],
    'pending_reports' => $summary['pending_reports'],
    'total'           => $summary['total'],
    'items'           => $summary['items'],
]);
