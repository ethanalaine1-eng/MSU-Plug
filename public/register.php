<?php
/**
 * Registration Page (Buyer or Seller)
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/mailer.php';

$pdo = get_db();
if (current_user()) {
    redirect_to('./');
}

$isFirstUserSetup = (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn() === 0;

$errors = [];
$form = [
    'full_name' => '',
    'email' => '',
    'phone' => '',
    'role' => ($_GET['role'] ?? 'buyer') === 'seller' ? 'seller' : 'buyer',
    'campus_location' => 'Siriba Campus',
    'bio' => '',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $clientIp = (string)($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');
    $regWait = check_action_rate_limit($pdo, 'register', $clientIp);
    if ($regWait !== null) {
        $errors[] = 'Too many registration attempts from your network. Please wait a few minutes.';
    }

    $form['full_name']       = trim((string)($_POST['full_name'] ?? ''));
    $form['email']           = trim((string)($_POST['email'] ?? ''));
    $form['phone']           = trim((string)($_POST['phone'] ?? ''));
    $form['role']            = ($_POST['role'] ?? 'buyer') === 'seller' ? 'seller' : 'buyer';
    $form['campus_location'] = trim((string)($_POST['campus_location'] ?? 'Siriba Campus'));
    $form['bio']             = mb_substr(trim((string)($_POST['bio'] ?? '')), 0, 500);
    $password                = (string)($_POST['password'] ?? '');
    $confirm                 = (string)($_POST['confirm_password'] ?? '');

    if (mb_strlen($form['full_name']) < 3 || mb_strlen($form['full_name']) > 120) {
        $errors[] = 'Full name must be between 3 and 120 characters.';
    }
    if (!filter_var($form['email'], FILTER_VALIDATE_EMAIL) || mb_strlen($form['email']) > 160) {
        $errors[] = 'Please enter a valid email address.';
    }
    if (mb_strlen($form['phone']) < 9 || mb_strlen($form['phone']) > 30) {
        $errors[] = 'Please enter a valid Kenyan phone number (e.g. 0712 345 678).';
    }
    if (!in_array($form['campus_location'], CAMPUS_LOCATIONS, true)) {
        $form['campus_location'] = 'Siriba Campus';
    }
    if (mb_strlen($password) < 8 || mb_strlen($password) > 128) {
        $errors[] = 'Password must be between 8 and 128 characters long.';
    }
    if ($password !== $confirm) {
        $errors[] = 'Password confirmation does not match.';
    }
    if (empty($_POST['accept_terms'])) {
        $errors[] = 'Please accept the Terms & Conditions and Privacy Policy to continue.';
    }

    if (!empty($errors)) {
        record_action_attempt($pdo, 'register', $clientIp);
    }

    if (empty($errors)) {
        $emailHash = hash_identifier($form['email']);
        $dup = $pdo->prepare('SELECT COUNT(*) FROM users WHERE email_hash = ?');
        $dup->execute([$emailHash]);
        if ((int)$dup->fetchColumn() > 0) {
            $errors[] = 'An account with this email already exists.';
        }
    }

    if (empty($errors)) {
        // First registered user on a clean database becomes the sole Platform Administrator; subsequent accounts are buyer/seller
        $pdo->beginTransaction();
        try {
            $isFirstAdmin = (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn() === 0;
            $assignedRole = $isFirstAdmin ? 'admin' : $form['role'];
            $assignedVerified = $isFirstAdmin ? 1 : 0;
            $assignedPrimaryAdmin = $isFirstAdmin ? 1 : 0;

            $stmt = $pdo->prepare(
                'INSERT INTO users (full_name, email, email_hash, username_hash, phone, password_hash, role, status, campus_location, bio, is_verified, email_verified, is_primary_admin)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $stmt->execute([
                pii_encrypt($form['full_name']),
                pii_encrypt(strtolower($form['email'])),
                hash_identifier($form['email']),
                hash_identifier($form['full_name']),
                pii_encrypt($form['phone']),
                password_hash($password, PASSWORD_DEFAULT),
                $assignedRole,
                'active',
                $form['campus_location'],
                $form['bio'],
                $assignedVerified,
                0,
                $assignedPrimaryAdmin,
            ]);

            $newId = (int)$pdo->lastInsertId();
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        $mailRes = create_and_send_email_verification($pdo, $newId, strtolower($form['email']), $form['full_name']);
        $_SESSION['pending_verify_user_id'] = $newId;
        $_SESSION['pending_verify_next'] = $assignedRole === 'admin'
            ? 'admin'
            : ($assignedRole === 'seller' ? 'dashboard' : './');
        if (!empty($mailRes['sim_code'])) {
            $_SESSION['sim_verify_code'] = $mailRes['sim_code'];
        } else {
            unset($_SESSION['sim_verify_code']);
        }

        if ($mailRes['ok']) {
            set_flash('info', $isFirstAdmin
                ? 'Administrator account created! Enter the 6-digit verification code sent to your email to sign in.'
                : 'Account created! Enter the 6-digit verification code sent to your email to sign in.');
        } else {
            set_flash('warning', 'Account created, but email delivery failed (' . ($mailRes['error'] ?? 'check mail config') . '). Click Resend Code after fixing mail settings.');
        }
        redirect_to('verify_email');
    }
}

$pageTitle = 'Create Account';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="container auth-wrap" style="max-width:560px;">
    <div class="card">
        <h1 style="margin-top:0; font-size:1.5rem;"><?= $isFirstUserSetup ? 'Create Administrator Account' : 'Create Your Account' ?></h1>
        <p class="text-muted" style="margin-top:0;">
            <?= $isFirstUserSetup
                ? 'Fresh setup: the first verified account you create becomes the Platform Administrator.'
                : 'Join Maseno students and local traders buying and selling on campus.' ?>
        </p>

        <?php if ($isFirstUserSetup): ?>
            <div class="alert alert-info mb-2">
                <span>No accounts exist yet. Registering this first account gives you full <strong>Administrator</strong> access once you verify your email.</span>
            </div>
        <?php endif; ?>

        <?php if (!empty($errors)): ?>
            <div class="alert alert-error mb-2">
                <ul style="margin:0; padding-left:1.1rem;">
                    <?php foreach ($errors as $err): ?>
                        <li><?= e($err) ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>

        <form method="post" action="register">
            <?= csrf_field() ?>

            <?php if ($isFirstUserSetup): ?>
                <input type="hidden" name="role" value="seller">
            <?php else: ?>
                <div class="form-group">
                    <label for="regRole">Account Type <small class="text-muted">(any account can buy &amp; sell items)</small></label>
                    <select id="regRole" name="role" class="form-control">
                        <option value="buyer" <?= $form['role'] === 'buyer' ? 'selected' : '' ?>>Personal Account (Buy &amp; sell single items anytime)</option>
                        <option value="seller" <?= $form['role'] === 'seller' ? 'selected' : '' ?>>Campus Vendor / Shop (Frequent seller storefront)</option>
                    </select>
                </div>
            <?php endif; ?>

            <div class="form-group">
                <label for="regName">Full Name</label>
                <input type="text" id="regName" name="full_name" class="form-control" value="<?= e($form['full_name']) ?>" required placeholder="e.g. Jane Achieng">
            </div>

            <div class="price-row">
                <div class="form-group">
                    <label for="regEmail">Email Address</label>
                    <input type="email" id="regEmail" name="email" class="form-control" value="<?= e($form['email']) ?>" required placeholder="name@maseno.ac.ke">
                    <small class="text-muted" style="font-size:0.75rem;">Verification badges are granted by an administrator after review.</small>
                </div>

                <div class="form-group">
                    <label for="regPhone">Phone Number</label>
                    <input type="tel" id="regPhone" name="phone" class="form-control" value="<?= e($form['phone']) ?>" required placeholder="0712 345 678">
                </div>
            </div>

            <div class="form-group">
                <label for="regZone">Campus / Local Zone</label>
                <select id="regZone" name="campus_location" class="form-control">
                    <?php foreach (CAMPUS_LOCATIONS as $loc): ?>
                        <option value="<?= e($loc) ?>" <?= $form['campus_location'] === $loc ? 'selected' : '' ?>><?= e($loc) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="form-group">
                <label for="regBio">Short Bio / Shop Description <small class="text-muted">(optional)</small></label>
                <input type="text" id="regBio" name="bio" class="form-control" value="<?= e($form['bio']) ?>" placeholder="e.g. 3rd-year BSc IT student selling textbooks near Nyawita">
            </div>

            <div class="price-row">
                <div class="form-group">
                    <label for="regPass">Password</label>
                    <input type="password" id="regPass" name="password" class="form-control" minlength="8" required placeholder="Min. 8 characters">
                </div>
                <div class="form-group">
                    <label for="regPassConfirm">Confirm Password</label>
                    <input type="password" id="regPassConfirm" name="confirm_password" class="form-control" minlength="8" required placeholder="Repeat password">
                </div>
            </div>

            <div class="form-group" style="display:flex; align-items:flex-start; gap:0.5rem;">
                <input type="checkbox" id="acceptTerms" name="accept_terms" value="1" required style="width:16px; height:16px; margin-top:3px; accent-color:var(--primary);">
                <label for="acceptTerms" style="margin:0; font-weight:500; font-size:0.86rem; cursor:pointer;">
                    I agree to MSU Plug&rsquo;s <a href="terms" target="_blank">Terms &amp; Conditions</a> and <a href="privacy" target="_blank">Privacy Policy</a>.
                </label>
            </div>

            <button type="submit" class="btn btn-primary" style="width:100%;">Create Account</button>
        </form>

        <p class="mt-2" style="text-align:center; font-size:0.9rem;">
            Already registered? <a href="login">Sign in here</a>
        </p>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
