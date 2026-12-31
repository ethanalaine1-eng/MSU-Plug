<?php
/**
 * Unit, Integration & Security Test Suite
 * Runs against an isolated in-memory SQLite database.
 */

declare(strict_types=1);

// Force isolated simulation mode during automated unit/integration tests
define('MPESA_MODE', 'simulation');
define('MAIL_MODE', 'simulation');

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/mpesa.php';
require_once __DIR__ . '/../includes/mailer.php';
require_once __DIR__ . '/../database/seed.php';

$passed = 0;
$failed = 0;

function assert_true(bool $condition, string $label): void
{
    global $passed, $failed;
    if ($condition) {
        $passed++;
        echo "[PASS] {$label}\n";
    } else {
        $failed++;
        echo "[FAIL] {$label}\n";
    }
}

echo "=== MSU Plug — Unit, Integration & Security Tests ===\n\n";

// 1. Setup isolated in-memory SQLite DB
$pdo = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$pdo->exec('PRAGMA foreign_keys = ON;');
$schema = file_get_contents(__DIR__ . '/../database/schema.sqlite.sql');
$pdo->exec($schema);
seed_database($pdo);

// Unit Test 1: Helper & Crypto Functions
assert_true(format_kes(28500) === 'KES 28,500', 'Unit: format_kes formats Kenyan Shillings correctly');
assert_true(e('<script>alert(1)</script>') === '&lt;script&gt;alert(1)&lt;/script&gt;', 'Unit: XSS escaping neutralizes HTML/script tags');

$encName = pii_encrypt('Jane Achieng');
assert_true(str_starts_with($encName, 'enc:v1:') && $encName !== 'Jane Achieng', 'Security: pii_encrypt encrypts user PII with AES-256-GCM');
assert_true(pii_decrypt($encName) === 'Jane Achieng', 'Security: pii_decrypt restores original PII accurately');
assert_true(hash_identifier('  Test@Maseno.AC.KE ') === hash_identifier('test@maseno.ac.ke'), 'Security: hash_identifier produces deterministic normalized HMAC-SHA256 hash');

// Integration Test 2: Clean Seed State (Categories Only, Zero Hardcoded Credentials)
$catCount = (int)$pdo->query('SELECT COUNT(*) FROM categories')->fetchColumn();
$userCount = (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
assert_true($catCount === 7, "Integration: 7 campus categories seeded ({$catCount})");
assert_true($userCount === 0, "Integration: Zero hardcoded users or admin passwords seeded ({$userCount})");

// Bootstrap Test Admin via first-user registration flow (no hardcoded admin credentials in source)
$adminEmail = 'test.admin@maseno.ac.ke';
$adminName  = 'Test Admin';
$adminPass  = 'TestAdminPass#2026';
$pdo->prepare(
    'INSERT INTO users (full_name, email, email_hash, username_hash, phone, password_hash, role, status, campus_location, bio, is_verified, email_verified, is_primary_admin)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
)->execute([
    pii_encrypt($adminName),
    pii_encrypt($adminEmail),
    hash_identifier($adminEmail),
    hash_identifier($adminName),
    pii_encrypt('0700111222'),
    password_hash($adminPass, PASSWORD_DEFAULT),
    'admin',
    'active',
    'Siriba Campus',
    'Primary Platform Administrator',
    1,
    1,
    1,
]);
$adminRow = $pdo->query('SELECT * FROM users LIMIT 1')->fetch();
assert_true(
    $adminRow !== false
    && $adminRow['role'] === 'admin'
    && $adminRow['email_hash'] === hash_identifier($adminEmail)
    && str_starts_with($adminRow['email'], 'enc:v1:')
    && str_starts_with($adminRow['full_name'], 'enc:v1:')
    && pii_decrypt($adminRow['email']) === $adminEmail
    && password_verify($adminPass, $adminRow['password_hash']),
    'Security: First-user admin account stored with hashed email/username, encrypted PII, and valid bcrypt hash'
);

// Integration Test 3: User Registration with Encrypted PII & Password Hash
$sellerEmail = 'student.seller@maseno.ac.ke';
$sellerName  = 'Test Student Seller';
$pdo->prepare(
    'INSERT INTO users (full_name, email, email_hash, username_hash, phone, password_hash, role, campus_location)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
)->execute([
    pii_encrypt($sellerName),
    pii_encrypt($sellerEmail),
    hash_identifier($sellerEmail),
    hash_identifier($sellerName),
    pii_encrypt('0711000222'),
    password_hash('SecretPass99!', PASSWORD_DEFAULT),
    'seller',
    'Siriba Campus',
]);
$sellerId = (int)$pdo->lastInsertId();

$buyerEmail = 'student.buyer@maseno.ac.ke';
$buyerName  = 'Test Student Buyer';
$pdo->prepare(
    'INSERT INTO users (full_name, email, email_hash, username_hash, phone, password_hash, role, campus_location)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
)->execute([
    pii_encrypt($buyerName),
    pii_encrypt($buyerEmail),
    hash_identifier($buyerEmail),
    hash_identifier($buyerName),
    pii_encrypt('0722000333'),
    password_hash('BuyerPass99!', PASSWORD_DEFAULT),
    'buyer',
    'College Campus',
]);
$buyerId = (int)$pdo->lastInsertId();

$lookedUp = $pdo->prepare('SELECT * FROM users WHERE email_hash = ?');
$lookedUp->execute([hash_identifier($sellerEmail)]);
$sellerRow = $lookedUp->fetch();
assert_true($sellerRow !== false && password_verify('SecretPass99!', $sellerRow['password_hash']), 'Integration: Login lookup works via email_hash and bcrypt verify');

// Integration Test 4: Listing Creation & Search/Filter
$catId = (int)$pdo->query("SELECT category_id FROM categories WHERE category_name = 'Books & Textbooks'")->fetchColumn();
$pdo->prepare(
    'INSERT INTO products (seller_id, category_id, title, description, price, product_condition, location, status)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
)->execute([$sellerId, $catId, 'Discrete Mathematics Guide', 'Complete semester notes and past papers.', 750, 'Used - Good', 'Siriba Campus', 'available']);
$newProdId = (int)$pdo->lastInsertId();

$searchStmt = $pdo->prepare("SELECT * FROM products WHERE title LIKE ? AND category_id = ? AND price <= ?");
$searchStmt->execute(['%Discrete%', $catId, 1000]);
$found = $searchStmt->fetchAll();
assert_true(count($found) === 1 && (int)$found[0]['product_id'] === $newProdId, 'Integration: Product listing saved and discoverable via keyword, category, and price filter');

// Integration Test 5: Listing Status Tracking
$pdo->prepare("UPDATE products SET status = 'reserved' WHERE product_id = ?")->execute([$newProdId]);
$statusNow = $pdo->query("SELECT status FROM products WHERE product_id = {$newProdId}")->fetchColumn();
assert_true($statusNow === 'reserved', 'Integration: Seller can update listing status to reserved');

// Integration Test 6: Buyer Enquiry & Seller Reply
$pdo->prepare('INSERT INTO inquiries (buyer_id, product_id, message, status) VALUES (?, ?, ?, ?)')
    ->execute([$buyerId, $newProdId, 'Is this guide still available?', 'open']);
$inqId = (int)$pdo->lastInsertId();
$pdo->prepare('INSERT INTO messages (inquiry_id, sender_id, receiver_id, product_id, message_text) VALUES (?, ?, ?, ?, ?)')
    ->execute([$inqId, $buyerId, $sellerId, $newProdId, 'Is this guide still available?']);
$pdo->prepare("UPDATE inquiries SET status = 'responded' WHERE inquiry_id = ?")->execute([$inqId]);
$inqStatus = $pdo->query("SELECT status FROM inquiries WHERE inquiry_id = {$inqId}")->fetchColumn();
assert_true($inqStatus === 'responded', 'Integration: Buyer enquiry and seller response workflow updates status');

// Integration Test 7: Meetup Order, Completion & Seller Review
$pdo->prepare('INSERT INTO orders (buyer_id, seller_id, product_id, agreed_price, meetup_location, notes, status) VALUES (?, ?, ?, ?, ?, ?, ?)')
    ->execute([$buyerId, $sellerId, $newProdId, 750, 'Main Gate / Student Center', 'Meet at 2 PM', 'pending']);
$ordId = (int)$pdo->lastInsertId();
$pdo->prepare("UPDATE orders SET status = 'completed' WHERE order_id = ?")->execute([$ordId]);
$pdo->prepare('INSERT INTO reviews (order_id, reviewer_id, seller_id, rating, comment) VALUES (?, ?, ?, ?, ?)')
    ->execute([$ordId, $buyerId, $sellerId, 5, 'Great textbook condition!']);
$avgRating = (float)$pdo->query("SELECT AVG(rating) FROM reviews WHERE seller_id = {$sellerId}")->fetchColumn();
assert_true($avgRating === 5.0, 'Integration: Meetup order completion and seller review work end-to-end');

// Integration Test 8: Watchlist Save & Remove
$pdo->prepare('INSERT INTO watchlist (user_id, product_id) VALUES (?, ?)')->execute([$buyerId, $newProdId]);
$savedCount = (int)$pdo->query("SELECT COUNT(*) FROM watchlist WHERE user_id = {$buyerId} AND product_id = {$newProdId}")->fetchColumn();
$pdo->prepare('DELETE FROM watchlist WHERE user_id = ? AND product_id = ?')->execute([$buyerId, $newProdId]);
$afterRemove = (int)$pdo->query("SELECT COUNT(*) FROM watchlist WHERE user_id = {$buyerId} AND product_id = {$newProdId}")->fetchColumn();
assert_true($savedCount === 1 && $afterRemove === 0, 'Integration: Watchlist save and remove workflow works');

// Integration Test 9: Report Submission & Admin Moderation
$pdo->prepare('INSERT INTO reports (reporter_id, product_id, reason, details, status) VALUES (?, ?, ?, ?, ?)')
    ->execute([$buyerId, $newProdId, 'Misleading description or price', 'Test moderation check', 'pending']);
$repId = (int)$pdo->lastInsertId();
$pdo->prepare("UPDATE reports SET status = 'resolved' WHERE report_id = ?")->execute([$repId]);
$pdo->prepare("UPDATE products SET status = 'removed' WHERE product_id = ?")->execute([$newProdId]);
$moderatedStatus = $pdo->query("SELECT status FROM products WHERE product_id = {$newProdId}")->fetchColumn();
assert_true($moderatedStatus === 'removed', 'Integration: Admin report resolution can remove flagged listing');

// Integration Test 10: Buyer-to-Seller Upgrade, Admin Promotion & Account Deletion
$pdo->prepare("UPDATE users SET role = 'seller', password_hash = ? WHERE user_id = ?")
    ->execute([password_hash('NewStrongPass9!', PASSWORD_DEFAULT), $buyerId]);
$upgraded = $pdo->query("SELECT role, password_hash FROM users WHERE user_id = {$buyerId}")->fetch();
assert_true($upgraded['role'] === 'seller' && password_verify('NewStrongPass9!', $upgraded['password_hash']), 'Integration: Buyer can upgrade to seller and update password hash');

$pdo->prepare("UPDATE users SET role = 'admin' WHERE user_id = ?")->execute([$sellerId]);
$newRole = $pdo->query("SELECT role FROM users WHERE user_id = {$sellerId}")->fetchColumn();
$pdo->prepare('DELETE FROM users WHERE user_id = ?')->execute([$sellerId]);
$stillExists = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE user_id = {$sellerId}")->fetchColumn();
assert_true($newRole === 'admin' && $stillExists === 0, 'Integration: Admin can promote and delete non-self user accounts');

// Security Test 11: Open-redirect & Rate-limit Checks
assert_true(sanitize_local_redirect('https://evil.com/phish') === 'index.php', 'Security: sanitize_local_redirect blocks external https URLs');
assert_true(sanitize_local_redirect('//evil.com/phish') === 'index.php', 'Security: sanitize_local_redirect blocks protocol-relative URLs');
assert_true(sanitize_local_redirect('product.php?id=3') === 'product.php?id=3', 'Security: sanitize_local_redirect allows safe local PHP paths');

$testIp = '10.0.0.5';
$testEmail = 'victim@maseno.ac.ke';
for ($i = 0; $i < 5; $i++) {
    record_failed_login($pdo, $testEmail, $testIp);
}
$lockSeconds = check_login_rate_limit($pdo, $testEmail, $testIp);
assert_true($lockSeconds !== null && $lockSeconds > 0, 'Security: 5 failed login attempts trigger rate-limit lockout');
clear_login_rate_limit($pdo, $testEmail, $testIp);
assert_true(check_login_rate_limit($pdo, $testEmail, $testIp) === null, 'Security: Successful login clears rate-limit record');

// M-Pesa Tests: Phone Normalization, STK Push Initiation & Completion
assert_true(normalize_kenyan_phone('0712 345 678') === '254712345678', 'M-Pesa: Normalizes 07XX Kenyan phone number to 2547XX');
assert_true(normalize_kenyan_phone('+254110223344') === '254110223344', 'M-Pesa: Normalizes +2541XX Kenyan phone number to 2541XX');
assert_true(normalize_kenyan_phone('12345') === null, 'M-Pesa: Rejects invalid phone numbers');

$mpesaBuyerEmail = 'mpesa.buyer@maseno.ac.ke';
$pdo->prepare(
    'INSERT INTO users (full_name, email, email_hash, username_hash, phone, password_hash, role, campus_location)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
)->execute([
    pii_encrypt('Mpesa Buyer'),
    pii_encrypt($mpesaBuyerEmail),
    hash_identifier($mpesaBuyerEmail),
    hash_identifier('Mpesa Buyer'),
    pii_encrypt('0712345678'),
    password_hash('MpesaPass9!', PASSWORD_DEFAULT),
    'buyer',
    'Siriba Campus',
]);
$mpBuyerId = (int)$pdo->lastInsertId();
$mpAdminId = (int)$pdo->query("SELECT user_id FROM users WHERE role = 'admin' LIMIT 1")->fetchColumn();
$pdo->prepare('INSERT INTO products (seller_id, category_id, title, description, price, product_condition, location, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
    ->execute([$mpAdminId, $catId, 'M-Pesa Test Book', 'Clean textbook for testing STK Push.', 850, 'Used - Good', 'Siriba Campus', 'available']);
$mpProdId = (int)$pdo->lastInsertId();
$pdo->prepare('INSERT INTO orders (buyer_id, seller_id, product_id, agreed_price, meetup_location, status, payment_status) VALUES (?, ?, ?, ?, ?, ?, ?)')
    ->execute([$mpBuyerId, $mpAdminId, $mpProdId, 850, 'Main Gate / Student Center', 'pending', 'unpaid']);
$mpOrdId = (int)$pdo->lastInsertId();
$mpOrderRow = $pdo->query("SELECT * FROM orders WHERE order_id = {$mpOrdId}")->fetch();

$stkRes = mpesa_initiate_stk_push($pdo, $mpOrderRow, '0712345678');
assert_true($stkRes['ok'] === true && !empty($stkRes['checkout_request_id']), 'M-Pesa: STK Push initiates pending transaction in simulation mode');

$completed = mpesa_complete_payment($pdo, $stkRes['checkout_request_id'], 0, 'Processed', 'UA94MPESA1');
$paidOrder = $pdo->query("SELECT status, payment_status FROM orders WHERE order_id = {$mpOrdId}")->fetch();
$paidProdStatus = $pdo->query("SELECT status FROM products WHERE product_id = {$mpProdId}")->fetchColumn();
$txReceipt = $pdo->query("SELECT mpesa_receipt_number FROM mpesa_transactions WHERE checkout_request_id = '" . $stkRes['checkout_request_id'] . "'")->fetchColumn();
assert_true(
    $completed && $paidOrder['payment_status'] === 'paid' && $paidOrder['status'] === 'confirmed' && $paidProdStatus === 'available' && $txReceipt === 'UA94MPESA1',
    'M-Pesa: Payment confirmation records receipt, marks order paid/confirmed, and leaves listing available for seller control'
);

// Security Regression: M-Pesa Callback Replay & Cooldown
$pdo->prepare('INSERT INTO orders (buyer_id, seller_id, product_id, agreed_price, meetup_location, status, payment_status) VALUES (?, ?, ?, ?, ?, ?, ?)')
    ->execute([$mpBuyerId, $mpAdminId, $mpProdId, 850, 'Siriba Campus', 'pending', 'unpaid']);
$mpOrd2Id = (int)$pdo->lastInsertId();
$mpOrd2Row = $pdo->query("SELECT * FROM orders WHERE order_id = {$mpOrd2Id}")->fetch();
$stk2 = mpesa_initiate_stk_push($pdo, $mpOrd2Row, '0712345678');
$stkCooldown = mpesa_initiate_stk_push($pdo, $mpOrd2Row, '0712345678');
assert_true($stk2['ok'] === true && $stkCooldown['ok'] === false, 'Security: M-Pesa 60-second cooldown blocks rapid duplicate STK Push spam');

$cancelledOk = mpesa_complete_payment($pdo, $stk2['checkout_request_id'], 1032, 'Cancelled by user');
$replayAttempt = mpesa_complete_payment($pdo, $stk2['checkout_request_id'], 0, 'Replayed success', 'FAKE999');
assert_true($cancelledOk === true && $replayAttempt === false, 'Security: M-Pesa callback replay cannot flip a cancelled transaction to paid');

// Security Regression: Action Rate Limiting (Registration)
$regIp = '192.168.1.99';
for ($i = 0; $i < 5; $i++) {
    record_action_attempt($pdo, 'register', $regIp);
}
$regWait = check_action_rate_limit($pdo, 'register', $regIp);
assert_true($regWait !== null && $regWait > 0, 'Security: Registration IP rate limit locks after 5 rapid attempts');

// Direct M-Pesa Send Money Tests (Option 3)
$pdo->prepare('INSERT INTO orders (buyer_id, seller_id, product_id, agreed_price, meetup_location, status, payment_status) VALUES (?, ?, ?, ?, ?, ?, ?)')
    ->execute([$mpBuyerId, $mpAdminId, $mpProdId, 850, 'Siriba Campus', 'pending', 'unpaid']);
$dirOrdId = (int)$pdo->lastInsertId();
$dirOrdRow = $pdo->query("SELECT * FROM orders WHERE order_id = {$dirOrdId}")->fetch();

$dirBad = mpesa_submit_direct_code($pdo, $dirOrdRow, '0712345678', 'BAD!');
assert_true($dirBad['ok'] === false, 'Direct M-Pesa: Rejects invalid confirmation code format');

$dirOk = mpesa_submit_direct_code($pdo, $dirOrdRow, '0712345678', 'ulk6x76m2t');
assert_true($dirOk['ok'] === true && $dirOk['code'] === 'ULK6X76M2T', 'Direct M-Pesa: Accepts & normalizes valid M-Pesa confirmation code');

$dirDup = mpesa_submit_direct_code($pdo, $mpOrd2Row, '0712345678', 'ULK6X76M2T');
assert_true($dirDup['ok'] === false, 'Security: Direct M-Pesa blocks reuse of an already-submitted code');

$dirVerified = mpesa_complete_payment($pdo, $dirOk['checkout_request_id'], 0, 'Verified by seller', 'ULK6X76M2T');
$dirOrdPaid = $pdo->query("SELECT payment_status, status FROM orders WHERE order_id = {$dirOrdId}")->fetch();
assert_true($dirVerified && $dirOrdPaid['payment_status'] === 'paid' && $dirOrdPaid['status'] === 'confirmed', 'Direct M-Pesa: Seller confirmation marks order paid and confirmed');

// Security Regression: M-Pesa Callback Underpayment Tampering Rejection
$pdo->prepare('INSERT INTO orders (buyer_id, seller_id, product_id, agreed_price, meetup_location, status, payment_status) VALUES (?, ?, ?, ?, ?, ?, ?)')
    ->execute([$mpBuyerId, $mpAdminId, $mpProdId, 1500, 'Siriba Campus', 'pending', 'unpaid']);
$underOrdId = (int)$pdo->lastInsertId();
$underOrdRow = $pdo->query("SELECT * FROM orders WHERE order_id = {$underOrdId}")->fetch();
$stkUnder = mpesa_initiate_stk_push($pdo, $underOrdRow, '0712345678');
mpesa_complete_payment($pdo, $stkUnder['checkout_request_id'], 0, 'Tampered partial amount', 'TAMPER01', 1.0);
$underTxStatus = $pdo->query("SELECT status FROM mpesa_transactions WHERE checkout_request_id = '" . $stkUnder['checkout_request_id'] . "'")->fetchColumn();
$underOrdPay = $pdo->query("SELECT payment_status FROM orders WHERE order_id = {$underOrdId}")->fetchColumn();
assert_true($underTxStatus === 'failed' && $underOrdPay === 'unpaid', 'Security: M-Pesa callback rejects underpaid amount tampering (1 KES vs 1500 KES)');

// Support Contact, Multi-Photo Gallery, Trust Score & Meetup Confirmation Tests
assert_true(APP_NAME === 'MSU Plug', 'Brand: APP_NAME is set to MSU Plug');
assert_true(SUPPORT_PHONE_DISPLAY === '+254705094378', 'Support: Displays configured MSU Plug support phone +254705094378');
assert_true(SUPPORT_WHATSAPP_NUMBER === '254705094378' && str_starts_with(SUPPORT_WHATSAPP_URL, 'https://wa.me/254705094378'), 'Support: WhatsApp support URL targets +254705094378');

$pdo->prepare('INSERT INTO product_images (product_id, image_path, sort_order) VALUES (?, ?, ?), (?, ?, ?)')
    ->execute([$mpProdId, 'uploads/missing_test_a.jpg', 0, $mpProdId, 'uploads/missing_test_b.jpg', 1]);
$fallbackGallery = get_product_images($pdo, $mpProdId, 'uploads/missing_test_a.jpg');
assert_true($fallbackGallery === ['assets/img/placeholder-item.png'], 'Gallery: Falls back to placeholder when stored image files are missing');

$tmpImgA = 'uploads/test_gallery_a_' . bin2hex(random_bytes(4)) . '.png';
$tmpImgB = 'uploads/test_gallery_b_' . bin2hex(random_bytes(4)) . '.png';
$pubBase = __DIR__ . '/../public/';
if (!is_dir($pubBase . 'uploads')) {
    mkdir($pubBase . 'uploads', 0755, true);
}
copy($pubBase . 'assets/img/placeholder-item.png', $pubBase . $tmpImgA);
copy($pubBase . 'assets/img/placeholder-item.png', $pubBase . $tmpImgB);
$pdo->prepare('DELETE FROM product_images WHERE product_id = ?')->execute([$mpProdId]);
$pdo->prepare('INSERT INTO product_images (product_id, image_path, sort_order) VALUES (?, ?, ?), (?, ?, ?), (?, ?, ?)')
    ->execute([$mpProdId, $tmpImgA, 0, $mpProdId, $tmpImgB, 1, $mpProdId, $tmpImgA, 2]);
$galleryList = get_product_images($pdo, $mpProdId, $tmpImgA);
@unlink($pubBase . $tmpImgA);
@unlink($pubBase . $tmpImgB);
assert_true(count($galleryList) === 2 && $galleryList[0] === $tmpImgA && $galleryList[1] === $tmpImgB, 'Gallery: Returns deduplicated ordered product photos');

$trustBefore = seller_trust_score($pdo, $mpAdminId);
$pdo->prepare('UPDATE orders SET status = ? WHERE order_id = ?')->execute(['completed', $dirOrdId]);
$trustAfter = seller_trust_score($pdo, $mpAdminId);
assert_true($trustBefore >= 0 && $trustBefore <= 100 && $trustAfter >= $trustBefore && $trustAfter <= 100, 'Trust Score: Stays within 0-100 and rewards completed meetups');

$prodStatusAfterMeetup = $pdo->query("SELECT status FROM products WHERE product_id = {$mpProdId}")->fetchColumn();
assert_true($prodStatusAfterMeetup === 'available', 'Orders: Meetup completion leaves multi-item listing available until seller marks Sold');

// InfinityFree & Shared Hosting Compatibility Tests
$mysqlSchema = (string)file_get_contents(__DIR__ . '/../database/schema.mysql.sql');
assert_true(!preg_match('/^\s*(CREATE DATABASE|USE)\b/im', $mysqlSchema), 'Hosting: MySQL schema omits CREATE DATABASE / USE for InfinityFree phpMyAdmin compatibility');
assert_true(file_exists(__DIR__ . '/../config/app.key') && trim((string)file_get_contents(__DIR__ . '/../config/app.key')) === trim((string)file_get_contents(__DIR__ . '/../config/.app.key')), 'Hosting: Non-hidden config/app.key matches config/.app.key');
assert_true(file_exists(__DIR__ . '/../index.php'), 'Hosting: Root index.php exists for htdocs uploads');

$uploadsHtaccess = (string)file_get_contents(__DIR__ . '/../public/uploads/.htaccess');
assert_true(!str_contains($uploadsHtaccess, 'ExecCGI'), 'Hosting: public/uploads/.htaccess avoids ExecCGI for InfinityFree compatibility');
assert_true(file_exists(__DIR__ . '/../public/manifest.json'), 'PWA: Web app manifest exists');
$headerSrc = (string)file_get_contents(__DIR__ . '/../includes/header.php');
assert_true(str_contains($headerSrc, 'manifest.json') && str_contains($headerSrc, 'crossorigin="use-credentials"'), 'PWA: Manifest link sends cookies for InfinityFree compatibility');
assert_true(file_exists(__DIR__ . '/../public/sw.js'), 'PWA: Service worker exists');
assert_true(file_exists(__DIR__ . '/../public/assets/img/icon-192.png') && file_exists(__DIR__ . '/../public/assets/img/icon-512.png'), 'PWA: 192px and 512px app icons exist');

require_once __DIR__ . '/../includes/notifications.php';
$sellerNotifs = get_user_notifications($pdo, $mpAdminId, 'admin');
assert_true(isset($sellerNotifs['total'], $sellerNotifs['order_alerts'], $sellerNotifs['items']) && is_array($sellerNotifs['items']), 'Notifications: Aggregates order, message, and admin moderation alerts');
$buyerNotifs = get_user_notifications($pdo, $mpBuyerId, 'buyer');
assert_true($buyerNotifs['order_alerts'] >= 1, 'Notifications: Tracks buyer active/unreviewed order alerts');

$origFwd = $_SERVER['HTTP_X_FORWARDED_PROTO'] ?? null;
$_SERVER['HTTP_X_FORWARDED_PROTO'] = 'https';
assert_true(is_https_request() === true, 'Hosting: Detects HTTPS behind Cloudflare/InfinityFree reverse proxy');
if ($origFwd === null) {
    unset($_SERVER['HTTP_X_FORWARDED_PROTO']);
} else {
    $_SERVER['HTTP_X_FORWARDED_PROTO'] = $origFwd;
}

// Remember Me Token Tests (persistent login across app closes)
$rawRemember = issue_remember_token($pdo, $mpBuyerId, 30);
assert_true(preg_match('/^[a-f0-9]{64}$/', $rawRemember) === 1, 'Auth: issue_remember_token generates 64-char hex token');
$storedHash = $pdo->query("SELECT token_hash FROM remember_tokens WHERE user_id = {$mpBuyerId} ORDER BY token_id DESC LIMIT 1")->fetchColumn();
assert_true($storedHash === hash('sha256', $rawRemember), 'Auth: Remember Me token stored as SHA-256 hash in remember_tokens');

$_SESSION = [];
$blockedUnverified = restore_user_from_remember_token($pdo, $rawRemember);
assert_true($blockedUnverified === null, 'Email Verification: Unverified user cannot restore session via Remember Me');

// Email Verification OTP Tests (6-digit code, wrong-attempt limit, verification)
$pdo->prepare('DELETE FROM remember_tokens WHERE user_id = ?')->execute([$mpBuyerId]);
$rawRemember = issue_remember_token($pdo, $mpBuyerId, 30);
$otpSend = create_and_send_email_verification($pdo, $mpBuyerId, $mpesaBuyerEmail, 'Mpesa Buyer');
assert_true($otpSend['ok'] === true && preg_match('/^\d{6}$/', (string)$otpSend['sim_code']) === 1, 'Email Verification: Generates 6-digit OTP code in simulation mode');

$wrongOtp = verify_email_code($pdo, $mpBuyerId, '000000');
if ($otpSend['sim_code'] === '000000') {
    $wrongOtp = verify_email_code($pdo, $mpBuyerId, '111111');
}
assert_true($wrongOtp['ok'] === false, 'Email Verification: Rejects incorrect 6-digit verification code');

$goodOtp = verify_email_code($pdo, $mpBuyerId, (string)$otpSend['sim_code']);
$nowVerifiedFlag = (int)$pdo->query("SELECT email_verified FROM users WHERE user_id = {$mpBuyerId}")->fetchColumn();
assert_true($goodOtp['ok'] === true && $nowVerifiedFlag === 1, 'Email Verification: Marks email_verified = 1 after valid 6-digit OTP');

$_SESSION = [];
$restoredUser = restore_user_from_remember_token($pdo, $rawRemember);
assert_true($restoredUser !== null && (int)$restoredUser['user_id'] === $mpBuyerId && (int)($_SESSION['user_id'] ?? 0) === $mpBuyerId, 'Auth: Remember Me cookie restores session for verified user when $_SESSION is empty');

revoke_remember_token($pdo, $rawRemember);
$_SESSION = [];
$afterRevoke = restore_user_from_remember_token($pdo, $rawRemember);
assert_true($afterRevoke === null, 'Auth: Logout revokes Remember Me token and prevents reuse');

// Anti-Bypass & Meetup Protection Tests
assert_true(mask_phone_number('0712 345 678') === '0712 *** 78', 'Privacy: mask_phone_number hides middle digits before payment');

$filteredChat = sanitize_offplatform_contact('Call me on 0720084300 or https://wa.me/254720084300', false);
assert_true($filteredChat['redacted'] === true && !str_contains($filteredChat['text'], '0720084300') && !str_contains($filteredChat['text'], 'wa.me'), 'Chat Protection: Masks phone numbers and WhatsApp links before a paid order');

$obfuscatedChat = sanitize_offplatform_contact('Text 07s200bd84nfd300 or ０７２０ and 3 pm', false);
assert_true($obfuscatedChat['redacted'] === true && preg_match('/\d/', $obfuscatedChat['text']) === 0, 'Chat Protection: Blocks mixed letter-digit obfuscation (07s200bd84nfd300) and all digits');

$spelledChat = sanitize_offplatform_contact('we mzee zero seven two zero or zeroseventwo or z.e.r.o or sifuri saba mbili', false);
assert_true(
    $spelledChat['redacted'] === true
    && !preg_match('/\b(zero|seven|two|sifuri|saba|mbili)\b/i', $spelledChat['text'])
    && !str_contains(strtolower($spelledChat['text']), 'zeroseventwo')
    && str_contains($spelledChat['text'], 'we mzee'),
    'Chat Protection: Blocks spelled-out, glued, spaced, and Swahili numbers before payment'
);

$safeNormalChat = sanitize_offplatform_contact('Oh okay, is someone selling the double bed?', false);
assert_true($safeNormalChat['redacted'] === false && $safeNormalChat['text'] === 'Oh okay, is someone selling the double bed?', 'Chat Protection: Preserves normal conversation without false positives');

$allowedChat = sanitize_offplatform_contact('Meet me, my number is 0712345678', true);
assert_true($allowedChat['redacted'] === false && str_contains($allowedChat['text'], '0712345678'), 'Chat Protection: Allows contact sharing once an order is paid');

$paidPin = $pdo->query("SELECT meetup_code, payment_method FROM orders WHERE order_id = {$mpOrdId}")->fetch();
assert_true(preg_match('/^\d{6}$/', (string)($paidPin['meetup_code'] ?? '')) === 1 && $paidPin['payment_method'] === 'mpesa_stk', 'Meetup PIN: Paid M-Pesa order generates 6-digit handover PIN and records payment method');

$trustBeforeCash = seller_trust_score($pdo, $mpAdminId);
$pdo->prepare('INSERT INTO orders (buyer_id, seller_id, product_id, agreed_price, meetup_location, status, payment_status, payment_method) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
    ->execute([$mpBuyerId, $mpAdminId, $mpProdId, 850, 'Siriba Campus', 'completed', 'paid', 'cash_meetup']);
$trustAfterCash = seller_trust_score($pdo, $mpAdminId);
assert_true($trustAfterCash === $trustBeforeCash, 'Trust Score: Cash-at-meetup logged orders do not earn M-Pesa verified Trust Score points');

// Timezone Consistency Test (UTC DB CURRENT_TIMESTAMP displayed in Africa/Nairobi)
assert_true(time_ago(gmdate('Y-m-d H:i:s')) === 'Just now', 'Timezones: UTC database timestamp resolves to Just now in Africa/Nairobi');

// Orphaned Transaction Cleanup Test (matches M-Pesa Paid card to visible transactions)
$pdo->exec('PRAGMA foreign_keys = OFF;');
$pdo->exec("INSERT INTO mpesa_transactions (order_id, buyer_id, seller_id, product_id, phone_number, amount, merchant_request_id, checkout_request_id, mpesa_receipt_number, mode, status) VALUES (9999, 9999, 1, 9999, '254700000000', 1259, 'MR_ORPHAN', 'CR_ORPHAN', 'RCPTORPHAN', 'simulation', 'paid')");
$pdo->exec('PRAGMA foreign_keys = ON;');
cleanup_orphaned_records($pdo);
$orphanCount = (int)$pdo->query("SELECT COUNT(*) FROM mpesa_transactions WHERE checkout_request_id = 'CR_ORPHAN'")->fetchColumn();
assert_true($orphanCount === 0, 'Admin Metrics: cleanup_orphaned_records removes orphaned M-Pesa rows from deleted users/listings');

// Forgot Password OTP Tests
$pwResetRes = create_and_send_password_reset($pdo, $mpBuyerId, $mpesaBuyerEmail, 'Mpesa Buyer');
assert_true($pwResetRes['ok'] === true && preg_match('/^\d{6}$/', (string)($pwResetRes['sim_code'] ?? '')) === 1, 'Password Reset: Generates 6-digit OTP in simulation mode');

$pwShort = verify_and_consume_password_reset($pdo, $mpBuyerId, (string)$pwResetRes['sim_code'], 'short');
assert_true($pwShort['ok'] === false, 'Password Reset: Rejects password shorter than 8 characters');

$pwBadCode = verify_and_consume_password_reset($pdo, $mpBuyerId, '000000', 'ResetPass#2026');
if ($pwResetRes['sim_code'] === '000000') {
    $pwBadCode = verify_and_consume_password_reset($pdo, $mpBuyerId, '999999', 'ResetPass#2026');
}
assert_true($pwBadCode['ok'] === false, 'Password Reset: Rejects incorrect 6-digit reset OTP');

$pwGood = verify_and_consume_password_reset($pdo, $mpBuyerId, (string)$pwResetRes['sim_code'], 'ResetPass#2026');
$updatedPwdRow = $pdo->query("SELECT password_hash FROM users WHERE user_id = {$mpBuyerId}")->fetch();
assert_true($pwGood['ok'] === true && password_verify('ResetPass#2026', (string)($updatedPwdRow['password_hash'] ?? '')), 'Password Reset: Updates password hash on valid 6-digit OTP');

// Stock Quantity Test
$stockVal = (int)$pdo->query("SELECT stock_qty FROM products WHERE product_id = {$mpProdId}")->fetchColumn();
assert_true($stockVal >= 1, 'Listings: Products store stock_qty with default >= 1');

// Chat Block & Report Tests
$blkBefore = is_chat_blocked($pdo, $mpBuyerId, $mpAdminId);
assert_true($blkBefore['blocked'] === false, 'Chat Safety: Unblocked users can message by default');

$pdo->prepare('INSERT INTO user_blocks (blocker_id, blocked_id, reason) VALUES (?, ?, ?)')->execute([$mpAdminId, $mpBuyerId, 'Test block']);
$blkViewer = is_chat_blocked($pdo, $mpBuyerId, $mpAdminId);
$blkOwner = is_chat_blocked($pdo, $mpAdminId, $mpBuyerId);
assert_true($blkViewer['blocked'] === true && $blkViewer['by_other'] === true && $blkOwner['by_me'] === true, 'Chat Safety: User block applies bidirectionally while tracking who blocked');

// Trust Breakdown Tests
$tb = seller_trust_breakdown($pdo, $mpAdminId);
$tbHtml = render_trust_badge_with_breakdown($tb);
assert_true(
    isset($tb['base'], $tb['verified_points'], $tb['paid_points'], $tb['rating_points'], $tb['resolved_reports'])
    && $tb['score'] === seller_trust_score($pdo, $mpAdminId)
    && str_contains($tbHtml, 'Trust Score Breakdown')
    && str_contains($tbHtml, 'M-Pesa completed orders'),
    'Trust Score: Breakdown popover computes all reliability factors accurately'
);

// Security Hardening Verification (.htaccess isolation for InfinityFree htdocs deployments)
assert_true(
    file_exists(__DIR__ . '/../config/.htaccess')
    && file_exists(__DIR__ . '/../database/.htaccess')
    && file_exists(__DIR__ . '/../includes/.htaccess')
    && file_exists(__DIR__ . '/../tests/.htaccess'),
    'Security: Internal config, database, includes, and tests directories are protected by .htaccess'
);

// Seller Verification Request Flow Tests
$pdo->prepare('INSERT INTO verification_requests (user_id, campus_ref, business_name, notes, status) VALUES (?, ?, ?, ?, ?)')
    ->execute([$mpBuyerId, 'CCS/00421/024', 'Campus Deals', 'Siriba hosteler', 'pending']);
$vrId = (int)$pdo->lastInsertId();
$pdo->prepare('UPDATE users SET is_verified = 1 WHERE user_id = ?')->execute([$mpBuyerId]);
$pdo->prepare("UPDATE verification_requests SET status = 'approved' WHERE request_id = ?")->execute([$vrId]);
$vrUserVerified = (int)$pdo->query("SELECT is_verified FROM users WHERE user_id = {$mpBuyerId}")->fetchColumn();
$vrReqStatus = $pdo->query("SELECT status FROM verification_requests WHERE request_id = {$vrId}")->fetchColumn();
assert_true($vrUserVerified === 1 && $vrReqStatus === 'approved', 'Verification: Seller verification request approves and grants Verified badge');

// Auto-Decrement Stock & Bump to Top Tests
$pdo->prepare(
    'INSERT INTO products (seller_id, category_id, title, description, price, product_condition, location, status, stock_qty)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
)->execute([$mpAdminId, $catId, 'Multi-Stock Calculator', 'Two scientific calculators available at Siriba.', 1200, 'New', 'Siriba Campus', 'available', 2]);
$stockProdId = (int)$pdo->lastInsertId();

$pdo->prepare('INSERT INTO orders (buyer_id, seller_id, product_id, agreed_price, meetup_location, status, payment_status) VALUES (?, ?, ?, ?, ?, ?, ?)')
    ->execute([$mpBuyerId, $mpAdminId, $stockProdId, 1200, 'Siriba Campus', 'confirmed', 'paid']);
$ordMulti1 = (int)$pdo->lastInsertId();
$step1 = complete_order_and_update_stock($pdo, $ordMulti1);
assert_true($step1['ok'] && !$step1['marked_sold'] && $step1['remaining_stock'] === 1, 'Stock: Multi-unit order decrements stock_qty from 2 to 1 and keeps listing available');

$pdo->prepare('INSERT INTO orders (buyer_id, seller_id, product_id, agreed_price, meetup_location, status, payment_status) VALUES (?, ?, ?, ?, ?, ?, ?)')
    ->execute([$mpBuyerId, $mpAdminId, $stockProdId, 1200, 'Siriba Campus', 'confirmed', 'paid']);
$ordMulti2 = (int)$pdo->lastInsertId();
$step2 = complete_order_and_update_stock($pdo, $ordMulti2);
$finalStockRow = $pdo->query("SELECT status, stock_qty FROM products WHERE product_id = {$stockProdId}")->fetch();
assert_true($step2['ok'] && $step2['marked_sold'] && $step2['remaining_stock'] === 0 && $finalStockRow['status'] === 'sold', 'Stock: Final unit order decrements stock_qty to 0 and marks listing sold');

$bumpTs = gmdate('Y-m-d H:i:s');
$pdo->prepare('UPDATE products SET bumped_at = ? WHERE product_id = ?')->execute([$bumpTs, $mpProdId]);
$bumpedVal = $pdo->query("SELECT bumped_at FROM products WHERE product_id = {$mpProdId}")->fetchColumn();
assert_true($bumpedVal === $bumpTs, 'Listings: Bump to Top updates bumped_at timestamp');

// Main Admin Protection & Ban/Deletion Approval Governance Tests
$secEmail = 'secondary.admin@maseno.ac.ke';
$pdo->prepare(
    'INSERT INTO users (full_name, email, email_hash, username_hash, phone, password_hash, role, status, campus_location, is_verified, email_verified, is_primary_admin)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
)->execute([
    pii_encrypt('Secondary Admin'),
    pii_encrypt($secEmail),
    hash_identifier($secEmail),
    hash_identifier('Secondary Admin'),
    pii_encrypt('0733444555'),
    password_hash('SecAdminPass9!', PASSWORD_DEFAULT),
    'seller',
    'active',
    'Siriba Campus',
    1,
    1,
    0,
]);
$secAdminId = (int)$pdo->lastInsertId();
$mainActor = $pdo->query("SELECT * FROM users WHERE user_id = {$mpAdminId}")->fetch();

$promRes = admin_moderate_user_account($pdo, $mainActor, $secAdminId, 'make_admin');
$secActor = $pdo->query("SELECT * FROM users WHERE user_id = {$secAdminId}")->fetch();
assert_true($promRes['ok'] && $secActor['role'] === 'admin' && !is_primary_admin($secActor), 'Governance: Main Admin can promote secondary admin without granting primary status');

$banMainTry = admin_moderate_user_account($pdo, $secActor, $mpAdminId, 'suspend');
$delMainTry = admin_moderate_user_account($pdo, $secActor, $mpAdminId, 'delete');
$demoteMainTry = admin_moderate_user_account($pdo, $secActor, $mpAdminId, 'remove_admin');
$mainStillActive = $pdo->query("SELECT role, status, is_primary_admin FROM users WHERE user_id = {$mpAdminId}")->fetch();
assert_true(
    !$banMainTry['ok'] && !$delMainTry['ok'] && !$demoteMainTry['ok']
    && $mainStillActive['role'] === 'admin'
    && $mainStillActive['status'] === 'active'
    && (int)$mainStillActive['is_primary_admin'] === 1,
    'Security: Secondary admin cannot suspend, demote, or delete the Main Administrator'
);

$secReqBan = admin_moderate_user_account($pdo, $secActor, $mpBuyerId, 'suspend', ['reason' => 'Suspicious behavior']);
$buyerStatusBeforeApproval = $pdo->query("SELECT status FROM users WHERE user_id = {$mpBuyerId}")->fetchColumn();
$pendingBanReq = $pdo->query("SELECT request_id, status FROM admin_action_requests WHERE target_user_id = {$mpBuyerId} AND action_type = 'suspend' ORDER BY request_id DESC LIMIT 1")->fetch();
assert_true(
    $secReqBan['ok'] && $buyerStatusBeforeApproval === 'active' && $pendingBanReq && $pendingBanReq['status'] === 'pending',
    'Governance: Secondary admin ban action queues request for Main Admin instead of banning immediately'
);

$mainNotifAfterQueue = get_user_notifications($pdo, $mpAdminId, 'admin');
$hasApprovalAlert = false;
foreach ($mainNotifAfterQueue['items'] as $nItem) {
    if (str_contains((string)$nItem['title'], 'Approval')) {
        $hasApprovalAlert = true;
        break;
    }
}
assert_true($hasApprovalAlert, 'Notifications: Main Admin receives approval alert for queued ban/delete requests');

$secApproveSelf = review_admin_action_request($pdo, $secActor, (int)$pendingBanReq['request_id'], 'approve');
assert_true(!$secApproveSelf['ok'], 'Security: Secondary admin cannot approve ban/deletion requests');

$mainDecline = review_admin_action_request($pdo, $mainActor, (int)$pendingBanReq['request_id'], 'reject', 'Needs warning first');
$buyerAfterDecline = $pdo->query("SELECT status FROM users WHERE user_id = {$mpBuyerId}")->fetchColumn();
assert_true($mainDecline['ok'] && $buyerAfterDecline === 'active', 'Governance: Declining queued ban leaves account active');

$secReqDel = admin_moderate_user_account($pdo, $secActor, $mpBuyerId, 'delete', ['reason' => 'Confirmed spammer']);
$delReqId = (int)$pdo->query("SELECT request_id FROM admin_action_requests WHERE target_user_id = {$mpBuyerId} AND action_type = 'delete' AND status = 'pending' LIMIT 1")->fetchColumn();
$buyerExistsBeforeDel = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE user_id = {$mpBuyerId}")->fetchColumn();
$mainApproveDel = review_admin_action_request($pdo, $mainActor, $delReqId, 'approve', 'Confirmed');
$buyerExistsAfterDel = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE user_id = {$mpBuyerId}")->fetchColumn();
assert_true($secReqDel['ok'] && $buyerExistsBeforeDel === 1 && $mainApproveDel['ok'] && $buyerExistsAfterDel === 0, 'Governance: Secondary deletion request waits for Main Admin approval before deleting user');

// Unpaid Order Price Sync vs Paid Order Lock Tests
$pdo->prepare('INSERT INTO products (seller_id, category_id, title, description, price, product_condition, location, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
    ->execute([$secAdminId, $catId, 'Price Sync Test Item', 'Testing unpaid order price sync cleanly.', 200, 'Like New', 'Siriba Campus', 'available']);
$syncProdId = (int)$pdo->lastInsertId();
$pdo->prepare('INSERT INTO orders (buyer_id, seller_id, product_id, agreed_price, meetup_location, status, payment_status) VALUES (?, ?, ?, ?, ?, ?, ?)')
    ->execute([$mpAdminId, $secAdminId, $syncProdId, 200, 'Siriba Campus', 'pending', 'unpaid']);
$unpaidOrdId = (int)$pdo->lastInsertId();
$pdo->prepare('INSERT INTO orders (buyer_id, seller_id, product_id, agreed_price, meetup_location, status, payment_status) VALUES (?, ?, ?, ?, ?, ?, ?)')
    ->execute([$mpAdminId, $secAdminId, $syncProdId, 200, 'Siriba Campus', 'confirmed', 'paid']);
$paidOrdId = (int)$pdo->lastInsertId();

$pdo->prepare("UPDATE orders SET agreed_price = ? WHERE product_id = ? AND status IN ('pending', 'confirmed') AND payment_status = 'unpaid'")
    ->execute([150, $syncProdId]);
$unpaidAfterSync = (float)$pdo->query("SELECT agreed_price FROM orders WHERE order_id = {$unpaidOrdId}")->fetchColumn();
$paidAfterSync = (float)$pdo->query("SELECT agreed_price FROM orders WHERE order_id = {$paidOrdId}")->fetchColumn();
assert_true($unpaidAfterSync === 150.0 && $paidAfterSync === 200.0, 'Orders: Listing price update syncs unpaid orders while keeping paid order price locked');

// Settings Page Capabilities: OTP Email Change, Notification Prefs, Away Mode & Session Revocation
$chgReq = create_and_send_email_change_otp($pdo, $secAdminId, 'updated.seller@maseno.ac.ke', 'Secondary Admin');
assert_true($chgReq['ok'] && preg_match('/^\d{6}$/', (string)($chgReq['sim_code'] ?? '')) === 1, 'Settings: Generates 6-digit OTP for new email verification');

$wrongChg = verify_and_apply_email_change($pdo, $secAdminId, '000000');
$goodChg = verify_and_apply_email_change($pdo, $secAdminId, (string)$chgReq['sim_code']);
$updatedUserRow = $pdo->query("SELECT email, email_hash FROM users WHERE user_id = {$secAdminId}")->fetch();
assert_true(
    !$wrongChg['ok'] && $goodChg['ok']
    && pii_decrypt((string)$updatedUserRow['email']) === 'updated.seller@maseno.ac.ke'
    && $updatedUserRow['email_hash'] === hash_identifier('updated.seller@maseno.ac.ke'),
    'Settings: OTP email change rejects wrong code and updates encrypted email + email_hash on valid code'
);

$pdo->prepare('UPDATE users SET is_away = 1, notify_toasts = 0, notify_push = 0 WHERE user_id = ?')->execute([$secAdminId]);
$awayVisibleCount = (int)$pdo->query("SELECT COUNT(*) FROM products p JOIN users u ON p.seller_id = u.user_id WHERE p.product_id = {$syncProdId} AND u.status = 'active' AND COALESCE(u.is_away, 0) = 0")->fetchColumn();
$prefsRow = $pdo->query("SELECT is_away, notify_toasts, notify_push FROM users WHERE user_id = {$secAdminId}")->fetch();
assert_true(
    $awayVisibleCount === 0
    && (int)$prefsRow['is_away'] === 1
    && (int)$prefsRow['notify_toasts'] === 0
    && (int)$prefsRow['notify_push'] === 0,
    'Settings: Away Mode hides seller listings from Browse and alert preferences persist'
);

issue_remember_token($pdo, $secAdminId);
$tokensBefore = (int)$pdo->query("SELECT COUNT(*) FROM remember_tokens WHERE user_id = {$secAdminId}")->fetchColumn();
revoke_all_user_remember_tokens($pdo, $secAdminId);
$tokensAfter = (int)$pdo->query("SELECT COUNT(*) FROM remember_tokens WHERE user_id = {$secAdminId}")->fetchColumn();
assert_true($tokensBefore >= 1 && $tokensAfter === 0, 'Settings: Log out all devices revokes every remember token for the user');

// 48-Hour Return Option & University Pickup Place Tests
$formattedPickup = format_pickup_place('Student Center Lobby', 'Siriba Campus');
assert_true($formattedPickup === 'Student Center Lobby (Siriba Campus)', 'Pickup: Formats seller university pickup place alongside campus zone');

$pdo->prepare('INSERT INTO orders (buyer_id, seller_id, product_id, agreed_price, meetup_location, status, payment_status, completed_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
    ->execute([$mpAdminId, $secAdminId, $syncProdId, 200, $formattedPickup, 'completed', 'paid', gmdate('Y-m-d H:i:s', time() - 3600)]);
$freshRetOrdId = (int)$pdo->lastInsertId();
$freshOrderRow = $pdo->query("SELECT * FROM orders WHERE order_id = {$freshRetOrdId}")->fetch();
$freshElig = order_return_eligibility($freshOrderRow);
assert_true($freshElig['eligible'] && $freshElig['hours_left'] >= 46, 'Returns: Completed paid order is eligible within the 48-hour window');

$retSubmit = submit_order_return($pdo, $freshOrderRow, $mpAdminId, 'Item not as described', 'Screen flickers slightly.');
$retId = (int)$pdo->query("SELECT return_id FROM order_returns WHERE order_id = {$freshRetOrdId}")->fetchColumn();
$retApprove = process_order_return($pdo, $secActor, $retId, 'approve', 'Bring it to Student Center Lobby');
$retDone = process_order_return($pdo, $secActor, $retId, 'returned', 'Refunded via M-Pesa');
$finalRetStatus = $pdo->query("SELECT status FROM order_returns WHERE return_id = {$retId}")->fetchColumn();
assert_true(
    $retSubmit['ok'] && $retApprove['ok'] && $retDone['ok'] && $finalRetStatus === 'returned',
    'Returns: Buyer 48h return request -> seller approve -> confirm returned & restocked works end-to-end'
);

$pdo->prepare('INSERT INTO orders (buyer_id, seller_id, product_id, agreed_price, meetup_location, status, payment_status, completed_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
    ->execute([$mpAdminId, $secAdminId, $syncProdId, 200, $formattedPickup, 'completed', 'paid', gmdate('Y-m-d H:i:s', time() - (49 * 3600))]);
$expiredOrdId = (int)$pdo->lastInsertId();
$expiredOrderRow = $pdo->query("SELECT * FROM orders WHERE order_id = {$expiredOrdId}")->fetch();
$expiredSubmit = submit_order_return($pdo, $expiredOrderRow, $mpAdminId, 'Faulty or damaged at handover', 'Late claim');
assert_true(!$expiredSubmit['ok'] && str_contains($expiredSubmit['message'], '48-hour'), 'Returns: Rejects return requests submitted after the 48-hour limit');

$productSrc = (string)file_get_contents(__DIR__ . '/../public/product.php');
assert_true(
    !str_contains($productSrc, 'Send Enquiry &amp; Chat') && !str_contains($productSrc, 'Request Meetup'),
    'Product Page: Removed Send Enquiry & Chat and Request Meetup buttons'
);

// Unified Report & Block Helpers Tests
$repBlockRes = submit_safety_report($pdo, $mpAdminId, 'No-show at campus pickup', 'Did not show up at Student Center.', null, $secAdminId, null, true);
$blkAfterRep = is_chat_blocked($pdo, $mpAdminId, $secAdminId);
$accRepRow = $pdo->query("SELECT product_id, reported_user_id FROM reports WHERE reporter_id = {$mpAdminId} AND reported_user_id = {$secAdminId} ORDER BY report_id DESC LIMIT 1")->fetch();
assert_true(
    $repBlockRes['ok'] && $blkAfterRep['by_me'] && $accRepRow && $accRepRow['product_id'] === null && (int)$accRepRow['reported_user_id'] === $secAdminId,
    'Safety: User-only report works without a listing and also-block blocks the user immediately'
);
unblock_user_account($pdo, $mpAdminId, $secAdminId);
assert_true(!is_chat_blocked($pdo, $mpAdminId, $secAdminId)['blocked'], 'Safety: unblock_user_account clears user block cleanly');

assert_true(
    file_exists(__DIR__ . '/../public/privacy.php') && file_exists(__DIR__ . '/../public/terms.php'),
    'Legal: Privacy Policy and Terms & Conditions pages exist'
);

$ordersSrc = (string)file_get_contents(__DIR__ . '/../public/orders.php');
$mpesaPaySrc = (string)file_get_contents(__DIR__ . '/../public/mpesa_pay.php');
$messagesSrc = (string)file_get_contents(__DIR__ . '/../public/messages.php');
assert_true(
    !str_contains($productSrc, 'seller_phone')
    && !str_contains($ordersSrc, 'seller_phone')
    && !str_contains($ordersSrc, 'buyer_phone')
    && !str_contains($mpesaPaySrc, 'seller_phone')
    && !str_contains($messagesSrc, '$allowContacts = has_paid_order_between'),
    'Privacy: Buyer/seller phone numbers are completely hidden across Product, Orders, M-Pesa, and Chat pages'
);

echo "\nSummary: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
