<?php
/**
 * User Profile, Buyer-to-Seller Upgrade & Password Management
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/helpers.php';

$pdo = get_db();
$user = require_login();
$userId = (int)$user['user_id'];

$profileErrors = [];
$passwordErrors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';

    if ($action === 'update_profile') {
        $fullName = trim((string)($_POST['full_name'] ?? ''));
        $phone    = trim((string)($_POST['phone'] ?? ''));
        $zone     = trim((string)($_POST['campus_location'] ?? 'Siriba Campus'));
        $bio      = mb_substr(trim((string)($_POST['bio'] ?? '')), 0, 500);

        if (mb_strlen($fullName) < 3 || mb_strlen($fullName) > 120) {
            $profileErrors[] = 'Full name must be between 3 and 120 characters.';
        }
        if (mb_strlen($phone) < 9 || mb_strlen($phone) > 30) {
            $profileErrors[] = 'Please enter a valid phone number.';
        }
        if (!in_array($zone, CAMPUS_LOCATIONS, true)) {
            $zone = 'Siriba Campus';
        }

        if (empty($profileErrors)) {
            $upd = $pdo->prepare('UPDATE users SET full_name = ?, username_hash = ?, phone = ?, campus_location = ?, bio = ? WHERE user_id = ?');
            $upd->execute([pii_encrypt($fullName), hash_identifier($fullName), pii_encrypt($phone), $zone, $bio, $userId]);
            set_flash('success', 'Your profile details have been updated.');
            redirect_to('profile');
        }
    }

    if ($action === 'upgrade_seller') {
        if ($user['role'] === 'buyer') {
            $pdo->prepare("UPDATE users SET role = 'seller' WHERE user_id = ?")->execute([$userId]);
            set_flash('success', 'Your account now has Seller access! You can post and manage listings.');
            redirect_to('listing_form');
        }
        redirect_to('dashboard');
    }

    if ($action === 'request_verification') {
        if ((int)$user['is_verified'] === 1) {
            set_flash('info', 'Your account already has the Verified Seller badge.');
            redirect_to('profile');
        }
        $pendingChk = $pdo->prepare("SELECT COUNT(*) FROM verification_requests WHERE user_id = ? AND status = 'pending'");
        $pendingChk->execute([$userId]);
        if ((int)$pendingChk->fetchColumn() > 0) {
            set_flash('info', 'Your verification request is already pending admin review.');
            redirect_to('profile');
        }

        $campusRef = mb_substr(trim((string)($_POST['campus_ref'] ?? '')), 0, 120);
        $bizName = mb_substr(trim((string)($_POST['business_name'] ?? '')), 0, 120);
        $notes = mb_substr(trim((string)($_POST['notes'] ?? '')), 0, 500);

        if (mb_strlen($campusRef) < 3) {
            set_flash('error', 'Please enter your Maseno student admission/hostel/stall reference (min 3 chars).');
            redirect_to('profile');
        }

        $pdo->prepare(
            'INSERT INTO verification_requests (user_id, campus_ref, business_name, notes, status) VALUES (?, ?, ?, ?, ?)'
        )->execute([
            $userId,
            $campusRef,
            $bizName !== '' ? $bizName : null,
            $notes !== '' ? $notes : null,
            'pending',
        ]);
        set_flash('success', 'Verification request submitted! An administrator will review it shortly.');
        redirect_to('profile');
    }

    if ($action === 'change_password') {
        $clientIp = (string)($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');
        $pwWait = check_action_rate_limit($pdo, 'pwchange_' . $userId, $clientIp);
        if ($pwWait !== null) {
            $mins = max(1, (int)ceil($pwWait / 60));
            $passwordErrors[] = "Too many incorrect password attempts. Please wait {$mins} minute(s) before trying again.";
        } else {
            $currentPwd = (string)($_POST['current_password'] ?? '');
            $newPwd     = (string)($_POST['new_password'] ?? '');
            $confirmPwd = (string)($_POST['confirm_password'] ?? '');

            $hashStmt = $pdo->prepare('SELECT password_hash FROM users WHERE user_id = ? LIMIT 1');
            $hashStmt->execute([$userId]);
            $currentHash = (string)$hashStmt->fetchColumn();

            if (!password_verify($currentPwd, $currentHash)) {
                record_action_attempt($pdo, 'pwchange_' . $userId, $clientIp);
                $passwordErrors[] = 'Your current password is incorrect.';
            }
            if (mb_strlen($newPwd) < 8 || mb_strlen($newPwd) > 128) {
                $passwordErrors[] = 'New password must be between 8 and 128 characters long.';
            }
            if ($newPwd !== $confirmPwd) {
                $passwordErrors[] = 'New password confirmation does not match.';
            }

            if (empty($passwordErrors)) {
                clear_login_rate_limit($pdo, '__action:pwchange_' . $userId, $clientIp);
                $pdo->prepare('UPDATE users SET password_hash = ? WHERE user_id = ?')
                    ->execute([password_hash($newPwd, PASSWORD_DEFAULT), $userId]);
                revoke_all_user_remember_tokens($pdo, $userId);
                issue_remember_token($pdo, $userId);
                session_regenerate_id(true);
                $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
                set_flash('success', 'Your password has been updated.');
                redirect_to('profile');
            }
        }
    }
}

$latestVerifyStmt = $pdo->prepare('SELECT * FROM verification_requests WHERE user_id = ? ORDER BY request_id DESC LIMIT 1');
$latestVerifyStmt->execute([$userId]);
$latestVerifyReq = $latestVerifyStmt->fetch() ?: null;

$wantUpgrade = (($_GET['upgrade'] ?? '') === 'seller') && $user['role'] === 'buyer';
$pageTitle = 'Profile & Account Settings';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="container form-wrap">
    <div class="page-head">
        <div>
            <h1>Profile &amp; Account Settings</h1>
            <p class="text-muted" style="margin:0.2rem 0 0;">
                Manage your Maseno campus profile, seller permissions, and account password.
            </p>
        </div>
        <div style="display:flex; gap:0.5rem; flex-wrap:wrap;">
            <a href="settings" class="btn btn-outline">Account Settings</a>
            <a href="./" class="btn btn-outline">&larr; Back to Marketplace</a>
        </div>
    </div>

    <?php if ($wantUpgrade): ?>
        <div class="alert alert-info mb-2">
            <span>Enable Seller access below to start posting items on MSU Plug while keeping your buyer history.</span>
        </div>
    <?php endif; ?>

    <?php if ($user['role'] === 'buyer'): ?>
        <div class="card mb-2" style="border-color: #b7d7c7; background: var(--primary-light);">
            <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:1rem;">
                <div>
                    <h2 style="margin:0; font-size:1.15rem;">Selling regularly on campus?</h2>
                    <p class="text-muted" style="margin:0.25rem 0 0; font-size:0.9rem;">
                        You can already post single items anytime from <strong>+ Sell an item</strong>. Switch to a Campus Vendor account anytime if you run a regular storefront.
                    </p>
                </div>
                <div style="display:flex; gap:0.5rem; flex-wrap:wrap;">
                    <a href="listing_form" class="btn btn-outline btn-pill">+ Post One Item</a>
                    <form method="post" action="profile">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="upgrade_seller">
                        <button type="submit" class="btn btn-primary btn-pill">Switch to Vendor Account</button>
                    </form>
                </div>
            </div>
        </div>
    <?php endif; ?>

    <div class="card mb-2">
        <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:0.5rem; margin-bottom:1rem;">
            <h2 style="margin:0; font-size:1.15rem;">Personal Details</h2>
            <div>
                <span class="role-pill" style="text-transform:capitalize;"><?= e($user['role']) ?></span>
                <?php if ((int)$user['is_verified'] === 1): ?>
                    <span class="verified-badge">&#10003; Verified</span>
                <?php else: ?>
                    <span class="badge badge-neutral">Unverified</span>
                <?php endif; ?>
            </div>
        </div>

        <?php if (!empty($profileErrors)): ?>
            <div class="alert alert-error mb-2">
                <ul style="margin:0; padding-left:1.1rem;">
                    <?php foreach ($profileErrors as $err): ?>
                        <li><?= e($err) ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>

        <form method="post" action="profile">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="update_profile">

            <div class="price-row">
                <div class="form-group">
                    <label for="profName">Full Name</label>
                    <input type="text" id="profName" name="full_name" class="form-control" value="<?= e($user['full_name']) ?>" required>
                </div>
                <div class="form-group">
                    <label for="profEmail">Email Address <small class="text-muted">(read-only)</small></label>
                    <input type="email" id="profEmail" class="form-control" value="<?= e($user['email']) ?>" disabled>
                </div>
            </div>

            <div class="price-row">
                <div class="form-group">
                    <label for="profPhone">Phone Number</label>
                    <input type="tel" id="profPhone" name="phone" class="form-control" value="<?= e($user['phone']) ?>" required>
                </div>
                <div class="form-group">
                    <label for="profZone">Campus / Local Zone</label>
                    <select id="profZone" name="campus_location" class="form-control">
                        <?php foreach (CAMPUS_LOCATIONS as $loc): ?>
                            <option value="<?= e($loc) ?>" <?= $user['campus_location'] === $loc ? 'selected' : '' ?>><?= e($loc) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <div class="form-group">
                <label for="profBio">Bio / Storefront Description</label>
                <textarea id="profBio" name="bio" rows="2" class="form-control" placeholder="Tell campus buyers/sellers a bit about you..."><?= e($user['bio'] ?? '') ?></textarea>
            </div>

            <button type="submit" class="btn btn-primary">Save Profile Changes</button>
        </form>
    </div>

    <div class="card mb-2">
        <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:0.5rem; margin-bottom:0.75rem;">
            <h2 style="margin:0; font-size:1.15rem;">Verified Seller Badge</h2>
            <?php if ((int)$user['is_verified'] === 1): ?>
                <span class="verified-badge">&#10003; Verified</span>
            <?php elseif ($latestVerifyReq && $latestVerifyReq['status'] === 'pending'): ?>
                <span class="badge badge-warning">Pending Review</span>
            <?php else: ?>
                <span class="badge badge-neutral">Not Verified</span>
            <?php endif; ?>
        </div>

        <?php if ((int)$user['is_verified'] === 1): ?>
            <p class="text-muted" style="margin:0;">Your account is verified on MSU Plug (+15 Trust Score bonus).</p>
        <?php elseif ($latestVerifyReq && $latestVerifyReq['status'] === 'pending'): ?>
            <p class="text-muted" style="margin:0;">
                Submitted <strong><?= e(time_ago((string)$latestVerifyReq['created_at'])) ?></strong>
                (Ref: <code><?= e($latestVerifyReq['campus_ref']) ?></code>). An administrator will review your request soon.
            </p>
        <?php else: ?>
            <?php if ($latestVerifyReq && $latestVerifyReq['status'] === 'rejected'): ?>
                <div class="alert alert-warning mb-2">
                    Your earlier request was declined<?= !empty($latestVerifyReq['admin_note']) ? ': ' . e($latestVerifyReq['admin_note']) : '.' ?> You can submit updated details below.
                </div>
            <?php endif; ?>
            <p class="text-muted" style="margin-top:0; font-size:0.9rem;">
                Request the Verified Seller badge (+15 Trust Score) by sharing your Maseno student admission number, hostel/hall, or campus shop location.
            </p>
            <form method="post" action="profile">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="request_verification">
                <div class="price-row">
                    <div class="form-group">
                        <label for="verifyCampusRef">Student ID / Hostel / Stall Reference</label>
                        <input type="text" id="verifyCampusRef" name="campus_ref" class="form-control" required maxlength="120" placeholder="e.g. CCS/00123/024 or Kilimanjaro Room 12">
                    </div>
                    <div class="form-group">
                        <label for="verifyBizName">Shop / Seller Name <small class="text-muted">(optional)</small></label>
                        <input type="text" id="verifyBizName" name="business_name" class="form-control" maxlength="120" placeholder="e.g. Siriba Tech Hub">
                    </div>
                </div>
                <div class="form-group">
                    <label for="verifyNotes">Details for Moderator <small class="text-muted">(optional)</small></label>
                    <textarea id="verifyNotes" name="notes" rows="2" class="form-control" maxlength="500" placeholder="What do you usually sell and where on campus do you deliver?"></textarea>
                </div>
                <button type="submit" class="btn btn-primary">Request Verified Badge</button>
            </form>
        <?php endif; ?>
    </div>

    <div class="card">
        <h2 style="margin-top:0; font-size:1.15rem;">Change Password</h2>

        <?php if (!empty($passwordErrors)): ?>
            <div class="alert alert-error mb-2">
                <ul style="margin:0; padding-left:1.1rem;">
                    <?php foreach ($passwordErrors as $err): ?>
                        <li><?= e($err) ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>

        <form method="post" action="profile">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="change_password">

            <div class="form-group">
                <label for="curPass">Current Password</label>
                <input type="password" id="curPass" name="current_password" class="form-control" required>
            </div>

            <div class="price-row">
                <div class="form-group">
                    <label for="newPass">New Password</label>
                    <input type="password" id="newPass" name="new_password" class="form-control" minlength="8" required placeholder="Min. 8 characters">
                </div>
                <div class="form-group">
                    <label for="confPass">Confirm New Password</label>
                    <input type="password" id="confPass" name="confirm_password" class="form-control" minlength="8" required>
                </div>
            </div>

            <button type="submit" class="btn btn-outline">Update Password</button>
        </form>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
