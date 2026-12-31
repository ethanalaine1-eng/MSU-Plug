<?php
/**
 * Login Page
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/mailer.php';

$pdo = null;
$error = '';
$emailVal = '';

$isFreshDatabase = false;
try {
    $pdo = get_db();
    if (current_user()) {
        redirect_to('./');
    }
    $isFreshDatabase = (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn() === 0;
} catch (Throwable $dbErr) {
    $error = 'Database connection failed. If hosting on InfinityFree, configure MySQL in config/config.local.php (DB_DRIVER = "mysql") with your panel database credentials.';
}

$next = (string)($_GET['next'] ?? $_POST['next'] ?? '');

if ($pdo instanceof PDO && $_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $emailVal = trim((string)($_POST['email'] ?? ''));
    $password = (string)($_POST['password'] ?? '');
    $clientIp = (string)($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');

    if ($emailVal === '' || $password === '') {
        $error = 'Please enter both your email address and password.';
    } else {
        $lockedFor = check_login_rate_limit($pdo, $emailVal, $clientIp);
        if ($lockedFor !== null) {
            $mins = max(1, (int)ceil($lockedFor / 60));
            $error = "Too many failed login attempts. Please wait {$mins} minute(s) before trying again.";
        } else {
            $emailHash = hash_identifier($emailVal);
            $stmt = $pdo->prepare('SELECT * FROM users WHERE email_hash = ? LIMIT 1');
            $stmt->execute([$emailHash]);
            $user = $stmt->fetch();

            if (!$user || !password_verify($password, $user['password_hash'])) {
                record_failed_login($pdo, $emailVal, $clientIp);
                $error = 'Invalid email or password.';
            } elseif ($user['status'] !== 'active') {
                $error = 'Your account has been suspended. Please contact the marketplace administrator.';
            } elseif ((int)($user['email_verified'] ?? 1) === 0) {
                clear_login_rate_limit($pdo, $emailVal, $clientIp);
                $res = create_and_send_email_verification(
                    $pdo,
                    (int)$user['user_id'],
                    pii_decrypt($user['email']),
                    pii_decrypt($user['full_name'])
                );
                $_SESSION['pending_verify_user_id'] = (int)$user['user_id'];
                $_SESSION['pending_verify_next'] = $next;
                if (!empty($res['sim_code'])) {
                    $_SESSION['sim_verify_code'] = $res['sim_code'];
                } else {
                    unset($_SESSION['sim_verify_code']);
                }
                set_flash('warning', 'Please verify your email address with the 6-digit code we sent before logging in.');
                redirect_to('verify_email');
            } else {
                if (password_needs_rehash($user['password_hash'], PASSWORD_DEFAULT)) {
                    $pdo->prepare('UPDATE users SET password_hash = ? WHERE user_id = ?')
                        ->execute([password_hash($password, PASSWORD_DEFAULT), (int)$user['user_id']]);
                }
                clear_login_rate_limit($pdo, $emailVal, $clientIp);
                login_user($user);
                if (!empty($_POST['remember_me'])) {
                    issue_remember_token($pdo, (int)$user['user_id']);
                }
                set_flash('success', 'Welcome back, ' . pii_decrypt($user['full_name']) . '!');

                $safeNext = sanitize_local_redirect($next, '');
                if ($safeNext !== '' && $safeNext !== 'login') {
                    redirect_to($safeNext);
                }
                if ($user['role'] === 'admin') {
                    redirect_to('admin');
                }
                if ($user['role'] === 'seller') {
                    redirect_to('dashboard');
                }
                redirect_to('./');
            }
        }
    }
}

$pageTitle = 'Login';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="container auth-wrap">
    <div class="card">
        <h1 style="margin-top:0; font-size:1.5rem;">Sign In to <?= e(APP_NAME) ?></h1>
        <p class="text-muted" style="margin-top:0;">Access your M-Pesa orders, 48-hour returns, messages, and campus listings.</p>

        <?php if ($error !== ''): ?>
            <div class="alert alert-error mb-2"><?= e($error) ?></div>
        <?php endif; ?>

        <?php if ($isFreshDatabase): ?>
            <div class="alert alert-info mb-2">
                <span>No accounts exist yet. <a href="register" style="font-weight:700;">Register the first account</a> to set yourself up as Platform Administrator.</span>
            </div>
        <?php endif; ?>

        <form method="post" action="login">
            <?= csrf_field() ?>
            <input type="hidden" name="next" value="<?= e($next) ?>">

            <div class="form-group">
                <label for="loginEmail">Email Address</label>
                <input type="email" id="loginEmail" name="email" class="form-control" value="<?= e($emailVal) ?>" required autofocus placeholder="you@maseno.ac.ke">
            </div>

            <div class="form-group">
                <div style="display:flex; justify-content:space-between; align-items:center;">
                    <label for="loginPassword">Password</label>
                    <a href="forgot_password" style="font-size:0.82rem;">Forgot password?</a>
                </div>
                <input type="password" id="loginPassword" name="password" class="form-control" required placeholder="Enter your password">
            </div>

            <div class="form-group" style="display:flex; align-items:center; gap:0.5rem;">
                <input type="checkbox" id="rememberMe" name="remember_me" value="1" checked style="width:16px; height:16px; accent-color:var(--primary);">
                <label for="rememberMe" style="margin:0; font-weight:500; cursor:pointer;">Keep me signed in for 30 days</label>
            </div>

            <button type="submit" class="btn btn-primary" style="width:100%;">Log In</button>
        </form>

        <p class="mt-2" style="text-align:center; font-size:0.9rem; margin-bottom:0;">
            New to MSU Plug? <a href="register">Create an account</a>
        </p>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
