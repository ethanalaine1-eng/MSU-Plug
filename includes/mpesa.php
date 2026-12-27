<?php
/**
 * M-Pesa Integration Service (Safaricom Daraja STK Push + Local Simulation Mode)
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

/**
 * Normalizes Kenyan phone numbers (07..., 01..., +2547..., 2547...) to 2547XXXXXXXX / 2541XXXXXXXX.
 */
function normalize_kenyan_phone(string $raw): ?string
{
    $digits = preg_replace('/\D+/', '', $raw) ?? '';
    if (preg_match('/^0([71]\d{8})$/', $digits, $m)) {
        return '254' . $m[1];
    }
    if (preg_match('/^254([71]\d{8})$/', $digits)) {
        return $digits;
    }
    if (preg_match('/^([71]\d{8})$/', $digits)) {
        return '254' . $digits;
    }
    return null;
}

function mask_mpesa_phone(string $phone254): string
{
    if (strlen($phone254) >= 9) {
        return substr($phone254, 0, 5) . '***' . substr($phone254, -3);
    }
    return $phone254;
}

function mpesa_is_live_configured(): bool
{
    return MPESA_MODE !== 'simulation'
        && MPESA_CONSUMER_KEY !== ''
        && MPESA_CONSUMER_SECRET !== ''
        && MPESA_SHORTCODE !== ''
        && MPESA_PASSKEY !== '';
}

function mpesa_base_url(): string
{
    return MPESA_MODE === 'live'
        ? 'https://api.safaricom.co.ke'
        : 'https://sandbox.safaricom.co.ke';
}

function mpesa_http_request(string $url, array $headers, ?string $jsonBody = null, ?string $basicAuth = null): array
{
    if (!function_exists('curl_init')) {
        return ['ok' => false, 'status' => 0, 'error' => 'PHP cURL extension is required for live Daraja requests.'];
    }

    $ch = curl_init($url);
    $curlOpts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 20,
        CURLOPT_HTTPHEADER     => $headers,
    ];
    $caPath = __DIR__ . '/../config/cacert.pem';
    if (file_exists($caPath)) {
        $curlOpts[CURLOPT_CAINFO] = $caPath;
    }
    curl_setopt_array($ch, $curlOpts);

    if ($basicAuth !== null) {
        curl_setopt($ch, CURLOPT_USERPWD, $basicAuth);
    }

    if ($jsonBody !== null) {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $jsonBody);
    }

    $body = curl_exec($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);

    if ($body === false) {
        return ['ok' => false, 'status' => $httpCode, 'error' => $err ?: 'Network error contacting Safaricom API.'];
    }

    $decoded = json_decode($body, true);
    return [
        'ok'     => $httpCode >= 200 && $httpCode < 300,
        'status' => $httpCode,
        'data'   => is_array($decoded) ? $decoded : [],
        'raw'    => $body,
    ];
}

function mpesa_get_access_token(): ?string
{
    $url = mpesa_base_url() . '/oauth/v1/generate?grant_type=client_credentials';
    $resp = mpesa_http_request(
        $url,
        ['Accept: application/json'],
        null,
        MPESA_CONSUMER_KEY . ':' . MPESA_CONSUMER_SECRET
    );
    if (!$resp['ok']) {
        return null;
    }
    return $resp['data']['access_token'] ?? null;
}

/**
 * Initiates an M-Pesa STK Push for an order.
 */
function mpesa_initiate_stk_push(PDO $pdo, array $order, string $rawPhone): array
{
    $phone = normalize_kenyan_phone($rawPhone);
    if ($phone === null) {
        return ['ok' => false, 'error' => 'Please enter a valid Safaricom/Kenyan mobile number (e.g. 0712 345 678).'];
    }

    $amount = (int)ceil((float)$order['agreed_price']);
    if ($amount < 1) {
        return ['ok' => false, 'error' => 'Order amount must be at least KES 1.'];
    }

    $orderId = (int)$order['order_id'];

    // Prevent rapid duplicate STK Push spam for the same order (60-second cooldown)
    $recentStmt = $pdo->prepare(
        "SELECT created_at FROM mpesa_transactions
         WHERE order_id = ? AND status = 'pending'
         ORDER BY transaction_id DESC LIMIT 1"
    );
    $recentStmt->execute([$orderId]);
    $recentCreated = $recentStmt->fetchColumn();
    $recentTs = $recentCreated !== false ? db_timestamp((string)$recentCreated) : false;
    if ($recentTs !== false && (time() - $recentTs) < 60) {
        return ['ok' => false, 'error' => 'An M-Pesa prompt was already sent recently. Please complete or wait 60 seconds before retrying.'];
    }

    $mode = mpesa_is_live_configured() ? ('daraja_' . MPESA_MODE) : 'simulation';

    if ($mode !== 'simulation') {
        $token = mpesa_get_access_token();
        if (!$token) {
            return ['ok' => false, 'error' => 'Could not authenticate with Safaricom Daraja API. Check consumer key/secret.'];
        }

        $timestamp = date('YmdHis');
        $password = base64_encode(MPESA_SHORTCODE . MPESA_PASSKEY . $timestamp);
        $callbackUrl = MPESA_CALLBACK_URL;
        if (MPESA_CALLBACK_SECRET !== '') {
            $sep = str_contains($callbackUrl, '?') ? '&' : '?';
            $callbackUrl .= $sep . 'token=' . urlencode(MPESA_CALLBACK_SECRET);
        }

        $payload = [
            'BusinessShortCode' => MPESA_SHORTCODE,
            'Password'          => $password,
            'Timestamp'         => $timestamp,
            'TransactionType'   => 'CustomerPayBillOnline',
            'Amount'            => $amount,
            'PartyA'            => $phone,
            'PartyB'            => MPESA_SHORTCODE,
            'PhoneNumber'       => $phone,
            'CallBackURL'       => $callbackUrl,
            'AccountReference'  => 'MSM-ORD-' . $orderId,
            'TransactionDesc'   => 'MSU Plug Order #' . $orderId,
        ];

        $resp = mpesa_http_request(
            mpesa_base_url() . '/mpesa/stkpush/v1/processrequest',
            [
                'Content-Type: application/json',
                'Authorization: Bearer ' . $token,
            ],
            json_encode($payload, JSON_UNESCAPED_SLASHES)
        );

        $data = $resp['data'] ?? [];
        if (!$resp['ok'] || ($data['ResponseCode'] ?? '') !== '0') {
            $msg = $data['errorMessage'] ?? $data['ResponseDescription'] ?? ($resp['error'] ?? 'STK Push rejected.');
            return ['ok' => false, 'error' => 'M-Pesa request failed: ' . $msg];
        }

        $merchantReqId = (string)$data['MerchantRequestID'];
        $checkoutReqId = (string)$data['CheckoutRequestID'];
        $customerMsg = (string)($data['CustomerMessage'] ?? 'STK Push sent. Enter your M-Pesa PIN on your phone.');
    } else {
        $merchantReqId = 'MRQ-' . strtoupper(bin2hex(random_bytes(6)));
        $checkoutReqId = 'ws_CO_' . date('YmdHis') . '_' . bin2hex(random_bytes(5));
        $customerMsg = 'Success. Request accepted for processing (Sandbox Simulation).';
    }

    $pdo->beginTransaction();
    try {
        $nowStr = gmdate('Y-m-d H:i:s');
        $ins = $pdo->prepare(
            'INSERT INTO mpesa_transactions
             (order_id, buyer_id, seller_id, product_id, phone_number, amount, merchant_request_id, checkout_request_id, result_desc, mode, status, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $ins->execute([
            $orderId,
            (int)$order['buyer_id'],
            (int)$order['seller_id'],
            (int)$order['product_id'],
            $phone,
            $amount,
            $merchantReqId,
            $checkoutReqId,
            $customerMsg,
            $mode,
            'pending',
            $nowStr,
            $nowStr,
        ]);

        $pdo->prepare("UPDATE orders SET payment_status = 'pending' WHERE order_id = ?")->execute([$orderId]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        return ['ok' => false, 'error' => 'Could not record M-Pesa transaction.'];
    }

    return [
        'ok'                  => true,
        'mode'                => $mode,
        'checkout_request_id' => $checkoutReqId,
        'merchant_request_id' => $merchantReqId,
        'message'             => $customerMsg,
    ];
}

/**
 * Finalizes an M-Pesa transaction (called from Daraja callback or local simulator).
 */
function mpesa_complete_payment(PDO $pdo, string $checkoutRequestId, int $resultCode, string $resultDesc, ?string $receipt = null, ?float $paidAmount = null): bool
{
    $stmt = $pdo->prepare('SELECT * FROM mpesa_transactions WHERE checkout_request_id = ? LIMIT 1');
    $stmt->execute([$checkoutRequestId]);
    $tx = $stmt->fetch();
    if (!$tx) {
        return false;
    }

    // Only pending transactions can transition (blocks callback replay tampering)
    if ($tx['status'] !== 'pending') {
        return $tx['status'] === 'paid';
    }

    $isSuccess = ($resultCode === 0);
    if ($isSuccess && $paidAmount !== null && $paidAmount + 0.01 < (float)$tx['amount']) {
        $isSuccess = false;
        $resultCode = 1;
        $resultDesc = 'Amount mismatch: paid amount was less than order total.';
    }
    $newStatus = $isSuccess ? 'paid' : ($resultCode === 1032 ? 'cancelled' : 'failed');
    if ($isSuccess && empty($receipt)) {
        $receipt = !empty($tx['mpesa_receipt_number'])
            ? (string)$tx['mpesa_receipt_number']
            : ('MSM' . strtoupper(bin2hex(random_bytes(4))));
    } elseif (!$isSuccess && $tx['mode'] === 'direct_send') {
        $receipt = $tx['mpesa_receipt_number'];
    }

    $pdo->beginTransaction();
    try {
        $pdo->prepare(
            'UPDATE mpesa_transactions
             SET status = ?, result_code = ?, result_desc = ?, mpesa_receipt_number = ?, updated_at = CURRENT_TIMESTAMP
             WHERE transaction_id = ?'
        )->execute([$newStatus, $resultCode, $resultDesc, $receipt, (int)$tx['transaction_id']]);

        if ($isSuccess) {
            $payMethod = ($tx['mode'] === 'direct_send') ? 'direct_mpesa' : 'mpesa_stk';
            $meetupCode = str_pad((string)random_int(100000, 999999), 6, '0', STR_PAD_LEFT);
            $pdo->prepare(
                "UPDATE orders
                 SET payment_status = 'paid',
                     payment_method = ?,
                     meetup_code = COALESCE(meetup_code, ?),
                     status = CASE WHEN status = 'pending' THEN 'confirmed' ELSE status END
                 WHERE order_id = ?"
            )->execute([$payMethod, $meetupCode, (int)$tx['order_id']]);
        } else {
            $pdo->prepare("UPDATE orders SET payment_status = 'unpaid' WHERE order_id = ? AND payment_status = 'pending'")
                ->execute([(int)$tx['order_id']]);
        }

        $pdo->commit();
        return true;
    } catch (Throwable $e) {
        $pdo->rollBack();
        return false;
    }
}

/**
 * Fallback query against Daraja STK Query API when a live/sandbox transaction is still pending.
 */
function mpesa_query_stk_status(PDO $pdo, array $tx): void
{
    if (($tx['status'] ?? '') !== 'pending' || ($tx['mode'] ?? 'simulation') === 'simulation' || !mpesa_is_live_configured()) {
        return;
    }

    $token = mpesa_get_access_token();
    if (!$token) {
        return;
    }

    $timestamp = date('YmdHis');
    $password = base64_encode(MPESA_SHORTCODE . MPESA_PASSKEY . $timestamp);
    $payload = [
        'BusinessShortCode' => MPESA_SHORTCODE,
        'Password'          => $password,
        'Timestamp'         => $timestamp,
        'CheckoutRequestID' => $tx['checkout_request_id'],
    ];

    $resp = mpesa_http_request(
        mpesa_base_url() . '/mpesa/stkpushquery/v1/query',
        [
            'Content-Type: application/json',
            'Authorization: Bearer ' . $token,
        ],
        json_encode($payload, JSON_UNESCAPED_SLASHES)
    );

    $data = $resp['data'] ?? [];
    if ($resp['ok'] && isset($data['ResultCode'])) {
        $rawCode = (string)$data['ResultCode'];
        $desc = (string)($data['ResultDesc'] ?? 'Queried status');
        // 4999 / 500.001.1001 mean Daraja is still waiting for the customer to enter their PIN
        if ($rawCode === '4999' || str_starts_with($rawCode, '500.') || stripos($desc, 'still under processing') !== false) {
            return;
        }
        $code = (int)$rawCode;
        mpesa_complete_payment($pdo, (string)$tx['checkout_request_id'], $code, $desc);
    }
}

/**
 * Records a buyer's Direct M-Pesa Send Money transaction code for seller verification.
 */
function mpesa_submit_direct_code(PDO $pdo, array $order, string $rawPhone, string $rawCode): array
{
    $phone = normalize_kenyan_phone($rawPhone);
    if ($phone === null) {
        return ['ok' => false, 'error' => 'Please enter the Safaricom phone number you paid from (e.g. 0712 345 678).'];
    }

    $code = strtoupper(preg_replace('/\s+/', '', $rawCode) ?? '');
    if (!preg_match('/^[A-Z0-9]{8,14}$/', $code)) {
        return ['ok' => false, 'error' => 'Enter a valid M-Pesa confirmation code (8–14 letters/digits, e.g. ULK6X76M2T).'];
    }

    $orderId = (int)$order['order_id'];
    $amount = (int)ceil((float)$order['agreed_price']);

    $dupStmt = $pdo->prepare(
        "SELECT COUNT(*) FROM mpesa_transactions
         WHERE mpesa_receipt_number = ? AND status IN ('pending', 'paid')"
    );
    $dupStmt->execute([$code]);
    if ((int)$dupStmt->fetchColumn() > 0) {
        return ['ok' => false, 'error' => 'This M-Pesa confirmation code has already been used on another order.'];
    }

    $pendingOrderStmt = $pdo->prepare(
        "SELECT COUNT(*) FROM mpesa_transactions
         WHERE order_id = ? AND mode = 'direct_send' AND status = 'pending'"
    );
    $pendingOrderStmt->execute([$orderId]);
    if ((int)$pendingOrderStmt->fetchColumn() > 0) {
        return ['ok' => false, 'error' => 'A confirmation code is already pending seller verification for this order.'];
    }

    $nowStr = gmdate('Y-m-d H:i:s');
    $checkoutId = 'DIR_' . date('YmdHis') . '_' . bin2hex(random_bytes(5));
    $merchantId = 'DIRECT-' . strtoupper(bin2hex(random_bytes(5)));

    $pdo->beginTransaction();
    try {
        $ins = $pdo->prepare(
            'INSERT INTO mpesa_transactions
             (order_id, buyer_id, seller_id, product_id, phone_number, amount, merchant_request_id, checkout_request_id, mpesa_receipt_number, result_desc, mode, status, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $ins->execute([
            $orderId,
            (int)$order['buyer_id'],
            (int)$order['seller_id'],
            (int)$order['product_id'],
            $phone,
            $amount,
            $merchantId,
            $checkoutId,
            $code,
            'Direct Send Money code submitted for seller verification.',
            'direct_send',
            'pending',
            $nowStr,
            $nowStr,
        ]);

        $pdo->prepare("UPDATE orders SET payment_status = 'pending' WHERE order_id = ?")->execute([$orderId]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        return ['ok' => false, 'error' => 'Could not save M-Pesa confirmation code.'];
    }

    return [
        'ok'                  => true,
        'checkout_request_id' => $checkoutId,
        'code'                => $code,
        'message'             => "M-Pesa code {$code} submitted! The seller will confirm receipt shortly.",
    ];
}
