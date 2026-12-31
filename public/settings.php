<?php
/**
 * Account Settings Page
 * - OTP-verified login email change
 * - Notification pop-up & browser alert toggles (no email notifications)
 * - Seller Away Mode (pause listings & orders)
 * - Log out of all devices
 * - Blocked users manager
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/mailer.php';

$pdo = get_db();
$user = require_login();
$userId = (int)$user['user_id'];

$emailErrors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'request_email_change') {
        $newEmail = strtolower(trim((string)($_POST['new_email'] ?? '')));
        $curPass = (string)($_POST['current_password'] ?? '');

        $pwStmt = $pdo->prepare('SELECT password_hash FROM users WHERE user_id = ? LIMIT 1');
        $pwStmt->execute([$userId]);
        $pwHash = (string)$pwStmt->fetchColumn();

        if ($curPass === '' || !password_verify($curPass, $pwHash)) {
            $emailErrors[] = 'Current password is incorrect.';
        } elseif (!filter_var($newEmail, FILTER_VALIDATE_EMAIL) || mb_strlen($newEmail) > 160) {
            $emailErrors[] = 'Please enter a valid new email address.';
        } elseif ($newEmail === strtolower((string)$user['email'])) {
            $emailErrors[] = 'The new email address matches your current email.';
        } else {
            $clientIp = (string)($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');
            $rateWait = check_action_rate_limit($pdo, 'email_chg:' . $userId, $clientIp);
            if ($rateWait !== null) {
                $emailErrors[] = 'Too many email change requests. Please wait a few minutes.';
            } else {
                record_action_attempt($pdo, 'email_chg:' . $userId, $clientIp);
                $res = create_and_send_email_change_otp($pdo, $userId, $newEmail, (string)$user['full_name']);
                if (!$res['ok']) {
                    $emailErrors[] = (string)($res['error'] ?? 'Could not send verification code.');
                } else {
                    if (!empty($res['sim_code'])) {
                        $_SESSION['sim_email_change_code'] = $res['sim_code'];
                    } else {
                        unset($_SESSION['sim_email_change_code']);
                    }
                    set_flash('info', 'We sent a 6-digit confirmation code to ' . $newEmail . '. Enter it below to complete the switch.');
                    redirect_to('settings');
                }
            }
        }
    }

    if ($action === 'confirm_email_change') {
        $otpCode = (string)($_POST['otp_code'] ?? '');
        $res = verify_and_apply_email_change($pdo, $userId, $otpCode);
        if (!$res['ok']) {
            $emailErrors[] = (string)($res['error'] ?? 'Could not verify code.');
        } else {
            unset($_SESSION['sim_email_change_code']);
            set_flash('success', 'Your login email has been updated to ' . ($res['new_email'] ?? '') . '.');
            redirect_to('settings');
        }
    }

    if ($action === 'cancel_email_change') {
        $pdo->prepare('DELETE FROM email_change_requests WHERE user_id = ?')->execute([$userId]);
        unset($_SESSION['sim_email_change_code']);
        set_flash('info', 'Pending email change request cancelled.');
        redirect_to('settings');
    }

    if ($action === 'update_notifications') {
        $toasts = !empty($_POST['notify_toasts']) ? 1 : 0;
        $push = !empty($_POST['notify_push']) ? 1 : 0;
        $pdo->prepare('UPDATE users SET notify_toasts = ?, notify_push = ? WHERE user_id = ?')
            ->execute([$toasts, $push, $userId]);
        set_flash('success', 'Notification preferences saved.');
        redirect_to('settings');
    }

    if ($action === 'toggle_away_mode') {
        $isAway = !empty($_POST['is_away']) ? 1 : 0;
        $pdo->prepare('UPDATE users SET is_away = ? WHERE user_id = ?')->execute([$isAway, $userId]);
        set_flash(
            $isAway ? 'info' : 'success',
            $isAway
                ? 'Seller Away Mode is now ON. Your listings are hidden from buyers and new orders are paused.'
                : 'Seller Away Mode is OFF. Your listings are visible to buyers again.'
        );
        redirect_to('settings');
    }

    if ($action === 'logout_all_devices') {
        revoke_all_user_remember_tokens($pdo, $userId);
        logout_user();
        set_flash('info', 'Signed out of all devices and remembered logins. Please log in again.');
        redirect_to('login');
    }

    if ($action === 'unblock_user') {
        $blockedId = (int)($_POST['blocked_id'] ?? 0);
        if ($blockedId > 0) {
            $pdo->prepare('DELETE FROM user_blocks WHERE blocker_id = ? AND blocked_id = ?')
                ->execute([$userId, $blockedId]);
            set_flash('success', 'User unblocked. You can message each other again.');
        }
        redirect_to('settings#blocked-users');
    }
}

$pendingEmailStmt = $pdo->prepare('SELECT new_email, expires_at FROM email_change_requests WHERE user_id = ? LIMIT 1');
$pendingEmailStmt->execute([$userId]);
$pendingEmailReq = $pendingEmailStmt->fetch();
if ($pendingEmailReq) {
    $expTs = strtotime((string)$pendingEmailReq['expires_at'] . ' UTC');
    if ($expTs === false || $expTs <= time()) {
        $pdo->prepare('DELETE FROM email_change_requests WHERE user_id = ?')->execute([$userId]);
        unset($_SESSION['sim_email_change_code']);
        $pendingEmailReq = false;
    }
}

$rtStmt = $pdo->prepare('SELECT COUNT(*) FROM remember_tokens WHERE user_id = ? AND expires_at > ?');
$rtStmt->execute([$userId, gmdate('Y-m-d H:i:s')]);
$activeRememberedCount = (int)$rtStmt->fetchColumn();

$blockedStmt = $pdo->prepare(
    'SELECT ub.blocked_id, ub.reason, ub.created_at, u.full_name, u.campus_location
     FROM user_blocks ub
     JOIN users u ON ub.blocked_id = u.user_id
     WHERE ub.blocker_id = ?
     ORDER BY ub.created_at DESC'
);
$blockedStmt->execute([$userId]);
$blockedUsers = $blockedStmt->fetchAll();

$simEmailChangeCode = (string)($_SESSION['sim_email_change_code'] ?? '');
$isAwayNow = (int)($user['is_away'] ?? 0) === 1;
$notifyToastsNow = (int)($user['notify_toasts'] ?? 1) === 1;
$notifyPushNow = (int)($user['notify_push'] ?? 1) === 1;

$pageTitle = 'Account Settings';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="container form-wrap">
    <div class="page-head">
        <div>
            <h1>Account Settings</h1>
            <p class="text-muted" style="margin:0.2rem 0 0;">
                Manage your login email, alert preferences, seller break mode, sessions, and blocked accounts.
            </p>
        </div>
        <div style="display:flex; gap:0.5rem; flex-wrap:wrap;">
            <a href="profile" class="btn btn-outline">Edit Profile &amp; Password</a>
            <a href="./" class="btn btn-outline">&larr; Back to Marketplace</a>
        </div>
    </div>

    <!-- 1. Change Email Address (with 6-digit OTP verification) -->
    <div class="card mb-2" id="email-settings">
        <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:0.5rem; margin-bottom:0.8rem;">
            <h2 style="margin:0; font-size:1.15rem;">Login Email Address</h2>
            <span class="badge badge-success">Verified</span>
        </div>

        <p class="text-muted" style="margin-top:0; font-size:0.88rem;">
            Current email: <strong><?= e($user['email']) ?></strong>. Switching your email requires confirming a 6-digit code sent to the new address.
        </p>

        <?php if (!empty($emailErrors)): ?>
            <div class="alert alert-error mb-2">
                <ul style="margin:0; padding-left:1.1rem;">
                    <?php foreach ($emailErrors as $err): ?>
                        <li><?= e($err) ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>

        <?php if ($pendingEmailReq): ?>
            <?php $pendingEmailPlain = pii_decrypt((string)$pendingEmailReq['new_email']); ?>
            <div class="alert alert-info mb-2">
                <span>Pending switch to <strong><?= e($pendingEmailPlain) ?></strong>. Enter the 6-digit code sent to that inbox below.</span>
            </div>

            <?php if ($simEmailChangeCode !== '' && strtolower((string)MAIL_MODE) === 'simulation'): ?>
                <div class="demo-box mb-2">
                    <strong>Local Mail Simulation Code:</strong>
                    <code><?= e($simEmailChangeCode) ?></code>
                </div>
            <?php endif; ?>

            <form method="post" action="settings">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="confirm_email_change">
                <div class="form-group">
                    <label for="emailOtpInput">6-Digit Confirmation Code</label>
                    <input type="text" id="emailOtpInput" name="otp_code" class="form-control" maxlength="6" pattern="[0-9]{6}" inputmode="numeric" required placeholder="Enter 6-digit code" style="max-width:240px; letter-spacing:0.15em; font-weight:700;">
                </div>
                <div style="display:flex; gap:0.5rem; flex-wrap:wrap;">
                    <button type="submit" class="btn btn-primary">Verify &amp; Switch Email</button>
                </div>
            </form>

            <form method="post" action="settings" style="margin-top:0.65rem;">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="cancel_email_change">
                <button type="submit" class="btn btn-sm btn-outline">Cancel Request</button>
            </form>
        <?php else: ?>
            <form method="post" action="settings">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="request_email_change">
                <div class="price-row">
                    <div class="form-group">
                        <label for="newEmailInput">New Email Address</label>
                        <input type="email" id="newEmailInput" name="new_email" class="form-control" required maxlength="160" placeholder="new-address@maseno.ac.ke">
                    </div>
                    <div class="form-group">
                        <label for="emailConfirmPass">Current Password</label>
                        <input type="password" id="emailConfirmPass" name="current_password" class="form-control" required placeholder="Confirm your password">
                    </div>
                </div>
                <button type="submit" class="btn btn-primary">Send 6-Digit Verification Code</button>
            </form>
        <?php endif; ?>
    </div>

    <!-- 2. Browser & In-App Notification Preferences (No Email Notifications) -->
    <div class="card mb-2" id="notifications">
        <h2 style="margin-top:0; font-size:1.15rem;">In-App &amp; Browser Alerts</h2>
        <p class="text-muted" style="margin-top:0; font-size:0.88rem;">
            Control live alerts for new orders, M-Pesa confirmations, and messages while browsing MSU Plug.
        </p>

        <form method="post" action="settings">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="update_notifications">

            <div class="form-group" style="display:flex; align-items:flex-start; gap:0.6rem;">
                <input type="checkbox" id="notifyToasts" name="notify_toasts" value="1" <?= $notifyToastsNow ? 'checked' : '' ?> style="width:17px; height:17px; margin-top:2px; accent-color:var(--primary);">
                <label for="notifyToasts" style="margin:0; font-weight:500; cursor:pointer;">
                    <strong>Live on-page toast pop-ups</strong><br>
                    <small class="text-muted">Show slide-in banners inside MSU Plug when an order or chat update arrives.</small>
                </label>
            </div>

            <div class="form-group" style="display:flex; align-items:flex-start; gap:0.6rem;">
                <input type="checkbox" id="notifyPush" name="notify_push" value="1" <?= $notifyPushNow ? 'checked' : '' ?> style="width:17px; height:17px; margin-top:2px; accent-color:var(--primary);">
                <label for="notifyPush" style="margin:0; font-weight:500; cursor:pointer;">
                    <strong>Browser / device alerts</strong><br>
                    <small class="text-muted">Allow native browser notifications when you grant permission in the bell menu.</small>
                </label>
            </div>

            <button type="submit" class="btn btn-outline">Save Alert Preferences</button>
        </form>
    </div>

    <!-- 3. Seller Away Mode -->
    <div class="card mb-2" id="away-mode">
        <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:0.5rem; margin-bottom:0.65rem;">
            <h2 style="margin:0; font-size:1.15rem;">Seller Away Mode</h2>
            <?php if ($isAwayNow): ?>
                <span class="badge badge-warning">Away (Shop Paused)</span>
            <?php else: ?>
                <span class="badge badge-success">Active (Visible to Buyers)</span>
            <?php endif; ?>
        </div>
        <p class="text-muted" style="margin-top:0; font-size:0.88rem;">
            Going home for holidays or sitting exams? Turn on Away Mode to hide your active listings from Browse and pause new enquiries/orders without deleting anything.
        </p>

        <form method="post" action="settings">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="toggle_away_mode">
            <div class="form-group" style="display:flex; align-items:center; gap:0.6rem;">
                <input type="checkbox" id="awayModeToggle" name="is_away" value="1" <?= $isAwayNow ? 'checked' : '' ?> style="width:17px; height:17px; accent-color:var(--primary);">
                <label for="awayModeToggle" style="margin:0; font-weight:600; cursor:pointer;">Pause my listings and mark me as Away</label>
            </div>
            <button type="submit" class="btn <?= $isAwayNow ? 'btn-primary' : 'btn-outline' ?>">
                <?= $isAwayNow ? 'Save Away Status' : 'Update Availability' ?>
            </button>
        </form>
    </div>

    <!-- 4. Security & Active Sessions -->
    <div class="card mb-2" id="sessions">
        <h2 style="margin-top:0; font-size:1.15rem;">Sessions &amp; Remembered Devices</h2>
        <p class="text-muted" style="margin-top:0; font-size:0.88rem;">
            You currently have <strong><?= $activeRememberedCount ?></strong> active 30-day &ldquo;Keep me signed in&rdquo; token<?= $activeRememberedCount === 1 ? '' : 's' ?> stored on this account.
            If you signed in on a shared hostel or cyber-cafe computer, sign out everywhere immediately.
        </p>
        <form method="post" action="settings" data-confirm="Log out of all remembered devices and end your current session?">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="logout_all_devices">
            <button type="submit" class="btn btn-danger">Log Out of All Devices</button>
        </form>
    </div>

    <!-- 5. Blocked Users Manager -->
    <div class="card" id="blocked-users">
        <h2 style="margin-top:0; font-size:1.15rem;">Blocked Users</h2>
        <p class="text-muted" style="margin-top:0; font-size:0.88rem;">
            People you block in Messages cannot send you enquiries or replies until you unblock them here.
        </p>

        <?php if (empty($blockedUsers)): ?>
            <p class="text-muted" style="margin:0;">You haven&rsquo;t blocked anyone.</p>
        <?php else: ?>
            <div class="user-list-card">
                <?php foreach ($blockedUsers as $bu): ?>
                    <div class="user-row">
                        <div class="user-row-left">
                            <div class="user-avatar-lg"><?= e(user_initials((string)$bu['full_name'])) ?></div>
                            <div>
                                <strong><?= e_pii((string)$bu['full_name']) ?></strong>
                                <div class="user-email-sub">
                                    <?= e((string)$bu['campus_location']) ?>
                                    <?php if (!empty($bu['reason'])): ?>
                                        &bull; <?= e((string)$bu['reason']) ?>
                                    <?php endif; ?>
                                    &bull; Blocked <?= e(time_ago((string)$bu['created_at'])) ?>
                                </div>
                            </div>
                        </div>
                        <div class="user-row-actions">
                            <form method="post" action="settings" class="inline-form">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="unblock_user">
                                <input type="hidden" name="blocked_id" value="<?= (int)$bu['blocked_id'] ?>">
                                <button type="submit" class="btn-pill-outline">Unblock</button>
                            </form>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
