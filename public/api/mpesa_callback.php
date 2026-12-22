<?php
/**
 * Safaricom Daraja STK Push Callback Webhook
 * Receives asynchronous payment confirmation from Safaricom servers.
 */

declare(strict_types=1);

require_once __DIR__ . '/../../includes/db.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/mpesa.php';

send_security_headers();
header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ResultCode' => 1, 'ResultDesc' => 'Method Not Allowed']);
    exit;
}

// Fail closed in sandbox/live mode if callback secret is missing or invalid
if (MPESA_MODE !== 'simulation' && MPESA_CALLBACK_SECRET === '') {
    http_response_code(403);
    echo json_encode(['ResultCode' => 1, 'ResultDesc' => 'Callback secret not configured']);
    exit;
}

if (MPESA_CALLBACK_SECRET !== '') {
    $provided = (string)($_GET['token'] ?? '');
    if (!hash_equals(MPESA_CALLBACK_SECRET, $provided)) {
        http_response_code(403);
        echo json_encode(['ResultCode' => 1, 'ResultDesc' => 'Forbidden']);
        exit;
    }
}

$raw = (string)file_get_contents('php://input', false, null, 0, 65536);
$payload = json_decode($raw, true);
$stk = $payload['Body']['stkCallback'] ?? null;

if (!is_array($stk) || empty($stk['CheckoutRequestID'])) {
    http_response_code(400);
    echo json_encode(['ResultCode' => 1, 'ResultDesc' => 'Invalid Callback Payload']);
    exit;
}

$checkoutRequestId = (string)$stk['CheckoutRequestID'];
$resultCode = (int)($stk['ResultCode'] ?? 1);
$resultDesc = mb_substr((string)($stk['ResultDesc'] ?? 'Processed'), 0, 250);
$receipt = null;
$paidAmount = null;

if ($resultCode === 0 && !empty($stk['CallbackMetadata']['Item']) && is_array($stk['CallbackMetadata']['Item'])) {
    foreach ($stk['CallbackMetadata']['Item'] as $item) {
        $name = (string)($item['Name'] ?? '');
        if ($name === 'MpesaReceiptNumber' && !empty($item['Value'])) {
            $receipt = (string)$item['Value'];
        } elseif ($name === 'Amount' && isset($item['Value']) && is_numeric($item['Value'])) {
            $paidAmount = (float)$item['Value'];
        }
    }
}

$pdo = get_db();
mpesa_complete_payment($pdo, $checkoutRequestId, $resultCode, $resultDesc, $receipt, $paidAmount);

echo json_encode(['ResultCode' => 0, 'ResultDesc' => 'Accepted']);
