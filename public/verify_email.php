<?php
/**
 * Email Verification Page (6-digit OTP)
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

function mask_email_address(string $email): string
{
    $parts = explode('@', $email, 2);
    if (count($parts) !== 2) {
        return $email;
    }
    $local = $parts[0];
    $prefix = mb_substr($local, 0, min(2, mb_strlen($local)));
    return $prefix . '***@' . $parts[1];
}

$pendingUserId = (int)($_SESSION['pending_verify_user_id'] ?? 0);
$pendingUser = null;
if ($pendingUserId > 0) {
    $uStmt = $pdo->prepare('SELECT * FROM users WHERE user_id = ? LIMIT 1');
    $uStmt->execute([$pendingUserId]);
    $row = $uStmt->fetch();
    if ($row && (int)($row['email_verified'] ?? 1) === 0 && $row['status'] === 'active') {
        $pendingUser = $row;
    } else {
        unset($_SESSION['pending_verify_user_id'], $_SESSION['sim_verify_code']);
        $pendingUserId = 0;
    }
}

$error = '';
$clientIp = (string)($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string)($_POST['action'] ?? 'verify_code');

    if ($action === 'lookup_email') {
        $email = trim((string)($_POST['email'] ?? ''));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error = 'Please enter a valid email address.';
        } else {
            $wait = check_action_rate_limit($pdo, 'verify_lookup_' . $clientIp, $clientIp);
            if ($wait !== null) {
                $error = 'Please wait a few minutes before requesting another verification email.';
            } else {
                record_action_attempt($pdo, 'verify_lookup_' . $clientIp, $clientIp);
                $stmt = $pdo->prepare('SELECT * FROM users WHERE email_hash = ? LIMIT 1');
                $stmt->execute([hash_identifier($email)]);
                $found = $stmt->fetch();

                if ($found && $found['status'] === 'active' && (int)($found['email_verified'] ?? 1) === 0) {
                    $res = create_and_send_email_verification(
                        $pdo,
                        (int)$found['user_id'],
                        pii_decrypt($found['email']),
                        pii_decrypt($found['full_name'])
                    );
                    $_SESSION['pending_verify_user_id'] = (int)$found['user_id'];
                    if (!empty($res['sim_code'])) {
                        $_SESSION['sim_verify_code'] = $res['sim_code'];
                    } else {
                        unset($_SESSION['sim_verify_code']);
                    }
                    set_flash($res['ok'] ? 'info' : 'warning', $res['ok']
                        ? 'A fresh 6-digit verification code has been sent.'
                        : ('Could not send email: ' . ($res['error'] ?? 'check mail settings')));
                    redirect_to('verify_email.php');
                }
                set_flash('info', 'If an unverified account matches that email, a verification code has been sent.');
                redirect_to('login.php');
            }
        }
    } elseif ($action === 'resend_code' && $pendingUser) {
        $lastResend = (int)($_SESSION['last_verify_resend_at'] ?? 0);
        $now = time();
        if (($now - $lastResend) < 60) {
            $remaining = 60 - ($now - $lastResend);
            $error = "Please wait {$remaining} second(s) before requesting another code.";
        } else {
            $_SESSION['last_verify_resend_at'] = $now;
            $res = create_and_send_email_verification(
                $pdo,
                (int)$pendingUser['user_id'],
                pii_decrypt($pendingUser['email']),
                pii_decrypt($pendingUser['full_name'])
            );
            if (!empty($res['sim_code'])) {
                $_SESSION['sim_verify_code'] = $res['sim_code'];
            } else {
                unset($_SESSION['sim_verify_code']);
            }
            if ($res['ok']) {
                set_flash('success', 'A new 6-digit verification code has been sent to your email.');
            } else {
                set_flash('error', 'Could not resend email: ' . ($res['error'] ?? 'check mail configuration.'));
            }
            redirect_to('verify_email.php');
        }
    } elseif ($action === 'verify_code' && $pendingUser) {
        $code = trim((string)($_POST['code'] ?? ''));
        $res = verify_email_code($pdo, (int)$pendingUser['user_id'], $code);
        if (!$res['ok']) {
            $error = $res['error'];
        } else {
            $nextTarget = sanitize_local_redirect((string)($_SESSION['pending_verify_next'] ?? ''), '');
            unset($_SESSION['pending_verify_user_id'], $_SESSION['pending_verify_next'], $_SESSION['sim_verify_code'], $_SESSION['last_verify_resend_at']);

            $freshStmt = $pdo->prepare('SELECT * FROM users WHERE user_id = ? LIMIT 1');
            $freshStmt->execute([(int)$pendingUser['user_id']]);
            $verifiedUser = $freshStmt->fetch();

            login_user($verifiedUser);
            issue_remember_token($pdo, (int)$verifiedUser['user_id']);
            set_flash('success', 'Email verified! Welcome to MSU Plug, ' . pii_decrypt($verifiedUser['full_name']) . '.');

            if ($nextTarget !== '' && $nextTarget !== 'verify_email.php' && $nextTarget !== 'login.php') {
                redirect_to($nextTarget);
            }
            redirect_to($verifiedUser['role'] === 'seller' ? 'dashboard.php' : 'index.php');
        }
    }
}

$simCode = (strtolower((string)MAIL_MODE) === 'simulation' && !empty($_SESSION['sim_verify_code']))
    ? (string)$_SESSION['sim_verify_code']
    : null;

$pageTitle = 'Verify Email';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="container auth-wrap">
    <div class="card">
        <h1 style="margin-top:0; font-size:1.45rem;">Verify Your Email</h1>

        <?php if ($error !== ''): ?>
            <div class="alert alert-error mb-2"><?= e($error) ?></div>
        <?php endif; ?>

        <?php if ($pendingUser): ?>
            <p class="text-muted" style="margin-top:0;">
                Enter the 6-digit code sent to <strong><?= e(mask_email_address(pii_decrypt($pendingUser['email']))) ?></strong> to activate your account.
            </p>

            <?php if ($simCode !== null): ?>
                <div class="safety-box mb-2" style="background:#f0fdf4; border-color:#bbf7d0; color:#14532d;">
                    <strong>Local Email Simulation Mode</strong><br>
                    Your verification code is <code style="font-size:1.05rem; font-weight:700; letter-spacing:0.12em;"><?= e($simCode) ?></code>
                    <div class="text-muted" style="font-size:0.78rem; margin-top:4px;">Configure <code>MAIL_MODE</code> in <code>config/config.local.php</code> (<code>brevo</code>, <code>resend</code>, or <code>smtp</code>) for live email delivery.</div>
                </div>
            <?php endif; ?>

            <form method="post" action="verify_email.php">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="verify_code">
                <div class="form-group">
                    <label for="verifyCode">6-Digit Verification Code</label>
                    <input type="text"
                           id="verifyCode"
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
                <button type="submit" class="btn btn-primary" style="width:100%;">Verify &amp; Continue</button>
            </form>

            <form method="post" action="verify_email.php" class="mt-2" style="text-align:center;">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="resend_code">
                <button type="submit" class="btn btn-outline btn-sm">Resend Verification Code</button>
            </form>
        <?php else: ?>
            <p class="text-muted" style="margin-top:0;">
                Enter the email address you registered with to receive a fresh 6-digit verification code.
            </p>
            <form method="post" action="verify_email.php">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="lookup_email">
                <div class="form-group">
                    <label for="lookupEmail">Email Address</label>
                    <input type="email" id="lookupEmail" name="email" class="form-control" required autofocus placeholder="you@maseno.ac.ke">
                </div>
                <button type="submit" class="btn btn-primary" style="width:100%;">Send Verification Code</button>
            </form>
        <?php endif; ?>

        <p class="mt-2" style="text-align:center; font-size:0.88rem; margin-bottom:0;">
            <a href="login.php">&larr; Back to Log in</a>
        </p>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
