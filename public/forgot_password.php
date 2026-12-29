<?php
/**
 * Forgot Password Page (6-digit Email OTP Reset)
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/mailer.php';

$pdo = get_db();
if (current_user()) {
    redirect_to('index.php');
}

$pendingUserId = (int)($_SESSION['pending_reset_user_id'] ?? 0);
$pendingUser = null;
if ($pendingUserId > 0) {
    $uStmt = $pdo->prepare('SELECT * FROM users WHERE user_id = ? LIMIT 1');
    $uStmt->execute([$pendingUserId]);
    $row = $uStmt->fetch();
    if ($row && $row['status'] === 'active') {
        $pendingUser = $row;
    } else {
        unset($_SESSION['pending_reset_user_id'], $_SESSION['sim_reset_code']);
        $pendingUserId = 0;
    }
}

$error = '';
$emailVal = '';
$clientIp = (string)($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string)($_POST['action'] ?? 'request_reset');

    if ($action === 'change_email') {
        unset($_SESSION['pending_reset_user_id'], $_SESSION['sim_reset_code'], $_SESSION['last_reset_resend_at']);
        redirect_to('forgot_password.php');
    } elseif ($action === 'request_reset') {
        $emailVal = trim((string)($_POST['email'] ?? ''));
        if (!filter_var($emailVal, FILTER_VALIDATE_EMAIL)) {
            $error = 'Please enter a valid email address.';
        } else {
            $wait = check_action_rate_limit($pdo, 'pwreset_' . $clientIp, $clientIp);
            if ($wait !== null) {
                $error = 'Too many reset requests. Please wait a few minutes before trying again.';
            } else {
                record_action_attempt($pdo, 'pwreset_' . $clientIp, $clientIp);
                $stmt = $pdo->prepare('SELECT * FROM users WHERE email_hash = ? LIMIT 1');
                $stmt->execute([hash_identifier($emailVal)]);
                $found = $stmt->fetch();

                if ($found && $found['status'] === 'active') {
                    $res = create_and_send_password_reset(
                        $pdo,
                        (int)$found['user_id'],
                        pii_decrypt($found['email']),
                        pii_decrypt($found['full_name'])
                    );
                    $_SESSION['pending_reset_user_id'] = (int)$found['user_id'];
                    $_SESSION['last_reset_resend_at'] = time();
                    if (!empty($res['sim_code'])) {
                        $_SESSION['sim_reset_code'] = $res['sim_code'];
                    } else {
                        unset($_SESSION['sim_reset_code']);
                    }
                    set_flash($res['ok'] ? 'info' : 'warning', $res['ok']
                        ? 'If an active account matches that email, we sent a 6-digit password reset code.'
                        : ('Could not send reset email: ' . ($res['error'] ?? 'check mail settings')));
                    redirect_to('forgot_password.php');
                }

                // Do not reveal whether the email exists
                set_flash('info', 'If an active account matches that email, a 6-digit password reset code has been sent.');
                redirect_to('forgot_password.php');
            }
        }
    } elseif ($action === 'resend_code' && $pendingUser) {
        $lastResend = (int)($_SESSION['last_reset_resend_at'] ?? 0);
        $now = time();
        if (($now - $lastResend) < 60) {
            $remaining = 60 - ($now - $lastResend);
            $error = "Please wait {$remaining} second(s) before requesting another code.";
        } else {
            $_SESSION['last_reset_resend_at'] = $now;
            $res = create_and_send_password_reset(
                $pdo,
                (int)$pendingUser['user_id'],
                pii_decrypt($pendingUser['email']),
                pii_decrypt($pendingUser['full_name'])
            );
            if (!empty($res['sim_code'])) {
                $_SESSION['sim_reset_code'] = $res['sim_code'];
            } else {
                unset($_SESSION['sim_reset_code']);
            }
            set_flash($res['ok'] ? 'success' : 'error', $res['ok']
                ? 'A fresh 6-digit reset code has been sent to your email.'
                : ('Could not resend email: ' . ($res['error'] ?? 'check mail configuration.')));
            redirect_to('forgot_password.php');
        }
    } elseif ($action === 'reset_password' && $pendingUser) {
        $code = trim((string)($_POST['code'] ?? ''));
        $newPwd = (string)($_POST['new_password'] ?? '');
        $confirmPwd = (string)($_POST['confirm_password'] ?? '');

        if ($newPwd !== $confirmPwd) {
            $error = 'Password confirmation does not match.';
        } else {
            $res = verify_and_consume_password_reset($pdo, (int)$pendingUser['user_id'], $code, $newPwd);
            if (!$res['ok']) {
                $error = $res['error'];
            } else {
                clear_login_rate_limit($pdo, pii_decrypt($pendingUser['email']), $clientIp);
                unset($_SESSION['pending_reset_user_id'], $_SESSION['sim_reset_code'], $_SESSION['last_reset_resend_at']);
                set_flash('success', 'Your password has been reset! You can now log in with your new password.');
                redirect_to('login.php');
            }
        }
    }
}

$simCode = (strtolower((string)MAIL_MODE) === 'simulation' && !empty($_SESSION['sim_reset_code']))
    ? (string)$_SESSION['sim_reset_code']
    : null;

$pageTitle = 'Forgot Password';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="container auth-wrap">
    <div class="card">
        <h1 style="margin-top:0; font-size:1.45rem;">Reset Your Password</h1>

        <?php if ($error !== ''): ?>
            <div class="alert alert-error mb-2"><?= e($error) ?></div>
        <?php endif; ?>

        <?php if ($pendingUser): ?>
            <p class="text-muted" style="margin-top:0;">
                Enter the 6-digit code sent to <strong><?= e(mask_email_address(pii_decrypt($pendingUser['email']))) ?></strong> and choose a new password.
            </p>

            <?php if ($simCode !== null): ?>
                <div class="safety-box mb-2" style="background:#f0fdf4; border-color:#bbf7d0; color:#14532d;">
                    <strong>Local Email Simulation Mode</strong><br>
                    Your password reset code is <code style="font-size:1.05rem; font-weight:700; letter-spacing:0.12em;"><?= e($simCode) ?></code>
                </div>
            <?php endif; ?>

            <form method="post" action="forgot_password.php">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="reset_password">

                <div class="form-group">
                    <label for="resetCode">6-Digit Reset Code</label>
                    <input type="text"
                           id="resetCode"
                           name="code"
                           class="form-control"
                           inputmode="numeric"
                           autocomplete="one-time-code"
                           pattern="[0-9]{6}"
                           maxlength="6"
                           required
                           autofocus
                           placeholder="e.g. 482910"
                           style="font-size:1.25rem; letter-spacing:0.25em; text-align:center; font-weight:700;">
                </div>

                <div class="form-group">
                    <label for="newResetPassword">New Password</label>
                    <input type="password" id="newResetPassword" name="new_password" class="form-control" required minlength="8" placeholder="At least 8 characters">
                </div>

                <div class="form-group">
                    <label for="confirmResetPassword">Confirm New Password</label>
                    <input type="password" id="confirmResetPassword" name="confirm_password" class="form-control" required minlength="8" placeholder="Repeat new password">
                </div>

                <button type="submit" class="btn btn-primary" style="width:100%;">Reset Password</button>
            </form>

            <div style="display:flex; justify-content:center; gap:0.6rem; flex-wrap:wrap;" class="mt-2">
                <form method="post" action="forgot_password.php" style="margin:0;">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="resend_code">
                    <button type="submit" class="btn btn-outline btn-sm">Resend Code</button>
                </form>
                <form method="post" action="forgot_password.php" style="margin:0;">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="change_email">
                    <button type="submit" class="btn btn-outline btn-sm">Use Another Email</button>
                </form>
            </div>
        <?php else: ?>
            <p class="text-muted" style="margin-top:0;">
                Enter the email address for your MSU Plug account and we&rsquo;ll send a 6-digit password reset code.
            </p>
            <form method="post" action="forgot_password.php">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="request_reset">
                <div class="form-group">
                    <label for="resetEmail">Email Address</label>
                    <input type="email" id="resetEmail" name="email" class="form-control" value="<?= e($emailVal) ?>" required autofocus placeholder="you@maseno.ac.ke">
                </div>
                <button type="submit" class="btn btn-primary" style="width:100%;">Send Reset Code</button>
            </form>
        <?php endif; ?>

        <p class="mt-2" style="text-align:center; font-size:0.88rem; margin-bottom:0;">
            <a href="login.php">&larr; Back to Log in</a>
        </p>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
