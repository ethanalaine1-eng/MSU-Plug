<?php
/**
 * M-Pesa STK Push Checkout & Payment Simulator Page
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/mpesa.php';

$pdo = get_db();
$user = require_login();
$userId = (int)$user['user_id'];
$orderId = (int)($_GET['order_id'] ?? $_POST['order_id'] ?? 0);

$stmt = $pdo->prepare(
    'SELECT o.*, p.title AS product_title, p.image_path, p.location AS item_location,
            s.full_name AS seller_name, s.phone AS seller_phone
     FROM orders o
     JOIN products p ON o.product_id = p.product_id
     JOIN users s ON o.seller_id = s.user_id
     WHERE o.order_id = ? LIMIT 1'
);
$stmt->execute([$orderId]);
$order = $stmt->fetch();

if (!$order || ((int)$order['buyer_id'] !== $userId && $user['role'] !== 'admin')) {
    http_response_code(404);
    set_flash('error', 'Order not found or access denied.');
    redirect_to('orders.php');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'initiate_stk') {
        if (!in_array($order['status'], ['pending', 'confirmed'], true)) {
            set_flash('error', 'Cannot initiate payment for a cancelled or completed order.');
            redirect_to('orders.php');
        }
        if (($order['payment_status'] ?? 'unpaid') === 'paid') {
            set_flash('info', 'This order is already paid.');
            redirect_to('mpesa_pay.php?order_id=' . $orderId);
        }

        $phone = trim((string)($_POST['phone_number'] ?? ''));
        $res = mpesa_initiate_stk_push($pdo, $order, $phone);
        if (!$res['ok']) {
            set_flash('error', $res['error']);
        } else {
            set_flash('success', $res['message']);
        }
        redirect_to('mpesa_pay.php?order_id=' . $orderId);
    }

    if ($action === 'simulate_callback') {
        $checkoutId = trim((string)($_POST['checkout_request_id'] ?? ''));
        $decision = (string)($_POST['decision'] ?? 'approve');

        // Confirm this checkout ID belongs to the current order & is simulation
        $txStmt = $pdo->prepare('SELECT * FROM mpesa_transactions WHERE checkout_request_id = ? AND order_id = ? LIMIT 1');
        $txStmt->execute([$checkoutId, $orderId]);
        $txRow = $txStmt->fetch();

        if ($txRow && $txRow['mode'] === 'simulation') {
            if ($decision === 'approve') {
                mpesa_complete_payment($pdo, $checkoutId, 0, 'The service request is processed successfully.');
                set_flash('success', 'M-Pesa payment confirmed! Your order is now paid and confirmed.');
            } else {
                mpesa_complete_payment($pdo, $checkoutId, 1032, 'Request cancelled by user.');
                set_flash('warning', 'M-Pesa payment was cancelled.');
            }
        }
        redirect_to('mpesa_pay.php?order_id=' . $orderId);
    }
}

// Fetch latest M-Pesa transaction for this order
$txStmt = $pdo->prepare('SELECT * FROM mpesa_transactions WHERE order_id = ? ORDER BY transaction_id DESC LIMIT 1');
$txStmt->execute([$orderId]);
$latestTx = $txStmt->fetch();

$isLiveMode = mpesa_is_live_configured();
$defaultPhone = $user['phone'] ?? '';

$pageTitle = 'Pay with M-Pesa';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="container form-wrap" style="max-width:640px;">
    <div class="page-head">
        <div>
            <h1>Pay with M-Pesa</h1>
            <p class="text-muted" style="margin:0.2rem 0 0;">
                Order #ORD-<?= str_pad((string)$orderId, 4, '0', STR_PAD_LEFT) ?> &bull;
                Mode: <strong><?= $isLiveMode ? 'Safaricom Daraja (' . e(ucfirst(MPESA_MODE)) . ')' : 'Local STK Sandbox Simulator' ?></strong>
            </p>
        </div>
        <a href="orders.php" class="btn btn-outline">&larr; Back to Orders</a>
    </div>

    <div class="card mb-2">
        <div class="table-item">
            <img src="<?= e(product_image_url($order['image_path'])) ?>" alt="" style="width:68px; height:68px;">
            <div style="flex:1;">
                <strong style="font-size:1.05rem;"><?= e($order['product_title']) ?></strong>
                <div class="text-muted" style="font-size:0.86rem;">
                    Seller: <?= e_pii($order['seller_name']) ?> &bull; Meetup: <?= e($order['meetup_location']) ?>
                </div>
                <div style="font-size:1.25rem; font-weight:700; color:var(--primary); margin-top:0.25rem;">
                    <?= format_kes($order['agreed_price']) ?>
                </div>
            </div>
        </div>
    </div>

    <?php if (($order['payment_status'] ?? 'unpaid') === 'paid' && $latestTx): ?>
        <div class="card" style="border-color:#bbf7d0; background:#f0fdf4;">
            <div style="display:flex; align-items:center; gap:0.65rem; margin-bottom:0.75rem;">
                <span class="badge badge-success">Paid via M-Pesa</span>
                <strong style="color:#15803d;">Receipt: <?= e($latestTx['mpesa_receipt_number']) ?></strong>
            </div>
            <p style="margin:0 0 0.75rem; font-size:0.93rem;">
                Payment of <strong><?= format_kes($latestTx['amount']) ?></strong> from <strong><?= e(mask_mpesa_phone($latestTx['phone_number'])) ?></strong> was confirmed on <?= e($latestTx['updated_at']) ?>.
            </p>
            <a href="orders.php" class="btn btn-primary">View Order Details</a>
        </div>

    <?php elseif ($latestTx && $latestTx['status'] === 'pending' && $latestTx['mode'] === 'direct_send'): ?>
        <div class="card" style="border-color:#fde68a; background:#fffbeb;">
            <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:0.5rem;">
                <h2 style="margin:0; font-size:1.15rem;">M-Pesa Code Submitted &mdash; Awaiting Seller Confirmation</h2>
                <span class="badge badge-warning">Pending Verification</span>
            </div>
            <p style="margin:0.65rem 0;">
                You submitted M-Pesa confirmation code <strong><?= e($latestTx['mpesa_receipt_number']) ?></strong>
                for <strong><?= format_kes($latestTx['amount']) ?></strong> sent from <strong><?= e(mask_mpesa_phone($latestTx['phone_number'])) ?></strong>
                to <strong><?= e_pii($order['seller_name']) ?> (<?= e_pii($order['seller_phone']) ?>)</strong>.
            </p>
            <p class="text-muted" style="margin:0 0 1rem; font-size:0.86rem;">
                The seller will verify the M-Pesa SMS on their phone and confirm your order from their Orders page.
            </p>
            <a href="orders.php" class="btn btn-primary">Go to My Orders</a>
        </div>

    <?php elseif ($latestTx && $latestTx['status'] === 'pending'): ?>
        <div class="card" <?= $latestTx['mode'] !== 'simulation' ? 'data-mpesa-poll-order="' . $orderId . '"' : '' ?>>
            <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:0.5rem;">
                <h2 style="margin:0; font-size:1.15rem;">Waiting for M-Pesa PIN Confirmation</h2>
                <span class="badge badge-warning">Pending</span>
            </div>
            <p class="text-muted" style="margin:0.5rem 0 1rem;">
                An STK Push prompt for <strong><?= format_kes($latestTx['amount']) ?></strong> has been initiated to <strong><?= e(mask_mpesa_phone($latestTx['phone_number'])) ?></strong>
                (Checkout ID: <code><?= e($latestTx['checkout_request_id']) ?></code>).
            </p>

            <?php if ($latestTx['mode'] === 'simulation'): ?>
                <div class="safety-box" style="background:#f0fdf4; border-color:#bbf7d0; color:#14532d; margin-bottom:1rem;">
                    <strong>M-Pesa STK Phone Prompt (Sandbox Simulation)</strong><br>
                    <em>&ldquo;Pay MSU Plug <?= format_kes($latestTx['amount']) ?> for Order #<?= $orderId ?>? Enter M-Pesa PIN.&rdquo;</em>
                    <form method="post" action="mpesa_pay.php?order_id=<?= $orderId ?>" style="display:flex; gap:0.6rem; flex-wrap:wrap; margin-top:0.85rem;">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="simulate_callback">
                        <input type="hidden" name="checkout_request_id" value="<?= e($latestTx['checkout_request_id']) ?>">
                        <button type="submit" name="decision" value="approve" class="btn btn-primary">Approve &amp; Confirm PIN</button>
                        <button type="submit" name="decision" value="cancel" class="btn btn-danger">Cancel Payment</button>
                    </form>
                </div>
            <?php else: ?>
                <p style="font-size:0.9rem;" id="mpesaPollStatus">Check your phone and enter your M-Pesa PIN. This page updates automatically once Safaricom confirms...</p>
                <a href="mpesa_pay.php?order_id=<?= $orderId ?>" class="btn btn-outline">Check Status Now</a>
            <?php endif; ?>
        </div>

    <?php else: ?>
        <?php if ($latestTx && in_array($latestTx['status'], ['failed', 'cancelled'], true)): ?>
            <div class="alert alert-warning mb-2">
                Previous attempt <?= e($latestTx['status']) ?>: <?= e($latestTx['result_desc']) ?>. You can retry below.
            </div>
        <?php endif; ?>

        <div class="card">
            <h2 style="margin-top:0; font-size:1.15rem;">Pay with M-Pesa STK Push (<?= $isLiveMode ? e(ucfirst(MPESA_MODE)) : 'Simulator' ?>)</h2>

            <form method="post" action="mpesa_pay.php?order_id=<?= $orderId ?>">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="initiate_stk">
                <input type="hidden" name="order_id" value="<?= $orderId ?>">

                <div class="form-group">
                    <label for="mpesaPhone">Safaricom M-Pesa Number</label>
                    <input type="tel" id="mpesaPhone" name="phone_number" class="form-control" value="<?= e($defaultPhone) ?>" required placeholder="e.g. 0712 345 678 or 254712345678">
                    <small class="text-muted" style="font-size:0.78rem;">Triggers an automated Lipa Na M-Pesa prompt on your phone for <?= format_kes($order['agreed_price']) ?>.</small>
                </div>

                <button type="submit" class="btn btn-primary" style="width:100%;">
                    Send M-Pesa STK Push (<?= format_kes($order['agreed_price']) ?>)
                </button>
            </form>
        </div>
    <?php endif; ?>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
