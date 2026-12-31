<?php
/**
 * Authentication, Session Hardening, Security Headers, Rate Limiting, CSRF & RBAC
 */

declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/crypto.php';

const REMEMBER_COOKIE_NAME = 'msu_plug_remember';
const REMEMBER_TTL_DAYS = 30;

function send_security_headers(): void
{
    if (PHP_SAPI === 'cli' || headers_sent()) {
        return;
    }

    header('X-Frame-Options: DENY');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('X-Permitted-Cross-Domain-Policies: none');
    header('Cross-Origin-Opener-Policy: same-origin');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    header('Expires: 0');
    if (is_https_request()) {
        header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
    }
    header(
        "Content-Security-Policy: default-src 'self'; " .
        "script-src 'self'; " .
        "worker-src 'self'; " .
        "manifest-src 'self'; " .
        "style-src 'self' 'unsafe-inline' https://fonts.googleapis.com; " .
        "font-src 'self' https://fonts.gstatic.com; " .
        "img-src 'self' data: blob:; " .
        "object-src 'none'; " .
        "frame-ancestors 'none'; base-uri 'self'; form-action 'self'"
    );
}

function is_https_request(): bool
{
    if (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off') {
        return true;
    }
    if ((int)($_SERVER['SERVER_PORT'] ?? 0) === 443) {
        return true;
    }
    if (strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https') {
        return true;
    }
    if (!empty($_SERVER['HTTP_CF_VISITOR']) && str_contains((string)$_SERVER['HTTP_CF_VISITOR'], '"https"')) {
        return true;
    }
    return false;
}

function start_app_session(): void
{
    send_security_headers();

    if (session_status() === PHP_SESSION_NONE && PHP_SAPI !== 'cli') {
        $defaultSavePath = session_save_path();
        if ($defaultSavePath === '' || !@is_writable($defaultSavePath)) {
            $fallbackSessionsDir = __DIR__ . '/../database/sessions';
            if (!is_dir($fallbackSessionsDir)) {
                @mkdir($fallbackSessionsDir, 0700, true);
            }
            if (is_dir($fallbackSessionsDir) && @is_writable($fallbackSessionsDir)) {
                session_save_path($fallbackSessionsDir);
            }
        }

        session_name('maseno_market_sid');
        session_set_cookie_params([
            'lifetime' => 0,
            'path'     => '/',
            'secure'   => is_https_request(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_start();

        // Enforce 24-hour session idle timeout, UA binding, and 15-minute session ID rotation
        $now = time();
        $uaHash = hash('sha256', (string)($_SERVER['HTTP_USER_AGENT'] ?? ''));
        if (isset($_SESSION['ua_hash']) && !hash_equals((string)$_SESSION['ua_hash'], $uaHash)) {
            $_SESSION = [];
            session_regenerate_id(true);
        } elseif (isset($_SESSION['last_activity']) && ($now - (int)$_SESSION['last_activity']) > 86400) {
            $_SESSION = [];
            session_regenerate_id(true);
        } elseif (isset($_SESSION['last_regen']) && ($now - (int)$_SESSION['last_regen']) > 900) {
            session_regenerate_id(true);
            $_SESSION['last_regen'] = $now;
        }
        $_SESSION['ua_hash'] = $uaHash;
        $_SESSION['last_activity'] = $now;
        if (!isset($_SESSION['last_regen'])) {
            $_SESSION['last_regen'] = $now;
        }
    }
}

function sanitize_local_redirect(?string $target, string $fallback = 'index.php'): string
{
    $target = trim((string)$target);
    if ($target === '' || preg_match('/[\r\n\0\\\\]/', $target)) {
        return $fallback;
    }
    if (str_starts_with($target, '//')) {
        return $fallback;
    }

    $parts = parse_url($target);
    if ($parts === false || isset($parts['scheme']) || isset($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
        return $fallback;
    }

    $path = ltrim($parts['path'] ?? '', '/');
    if ($path === '') {
        return isset($parts['query']) ? ('./?' . $parts['query']) : './';
    }
    if (str_contains($path, '..') || !preg_match('/^[a-zA-Z0-9_\-\/]+(?:\.php)?$/', $path)) {
        return $fallback;
    }

    return isset($parts['query']) ? ($path . '?' . $parts['query']) : $path;
}

function set_remember_cookie(string $rawToken, int $expiresTs): void
{
    $_COOKIE[REMEMBER_COOKIE_NAME] = $rawToken;
    if (PHP_SAPI === 'cli' || headers_sent()) {
        return;
    }
    setcookie(REMEMBER_COOKIE_NAME, $rawToken, [
        'expires'  => $expiresTs,
        'path'     => '/',
        'secure'   => is_https_request(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

function clear_remember_cookie(): void
{
    unset($_COOKIE[REMEMBER_COOKIE_NAME]);
    if (PHP_SAPI === 'cli' || headers_sent()) {
        return;
    }
    setcookie(REMEMBER_COOKIE_NAME, '', [
        'expires'  => time() - 42000,
        'path'     => '/',
        'secure'   => is_https_request(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

/**
 * Generates a 30-day Remember Me token, stores its SHA-256 hash in the DB, and sends an HttpOnly cookie.
 */
function issue_remember_token(PDO $pdo, int $userId, int $days = REMEMBER_TTL_DAYS): string
{
    $rawToken = bin2hex(random_bytes(32));
    $tokenHash = hash('sha256', $rawToken);
    $now = time();
    $expiresTs = $now + ($days * 86400);
    $expiresAt = gmdate('Y-m-d H:i:s', $expiresTs);

    $pdo->prepare('DELETE FROM remember_tokens WHERE expires_at <= ?')->execute([gmdate('Y-m-d H:i:s', $now)]);
    $pdo->prepare('INSERT INTO remember_tokens (user_id, token_hash, expires_at) VALUES (?, ?, ?)')
        ->execute([$userId, $tokenHash, $expiresAt]);

    set_remember_cookie($rawToken, $expiresTs);
    return $rawToken;
}

/**
 * Looks up a valid Remember Me token cookie, restores a fresh PHP session, and returns the user row.
 */
function restore_user_from_remember_token(PDO $pdo, ?string $rawToken = null): ?array
{
    $rawToken = trim((string)($rawToken ?? $_COOKIE[REMEMBER_COOKIE_NAME] ?? ''));
    if (!preg_match('/^[a-f0-9]{64}$/i', $rawToken)) {
        return null;
    }

    $tokenHash = hash('sha256', strtolower($rawToken));
    $stmt = $pdo->prepare(
        'SELECT rt.token_id, rt.expires_at,
                u.user_id, u.full_name, u.email, u.phone, u.role, u.status, u.campus_location, u.bio, u.is_verified, u.email_verified, u.is_primary_admin, u.is_away, u.notify_toasts, u.notify_push, u.created_at
         FROM remember_tokens rt
         JOIN users u ON rt.user_id = u.user_id
         WHERE rt.token_hash = ? LIMIT 1'
    );
    $stmt->execute([$tokenHash]);
    $row = $stmt->fetch();

    if (!$row) {
        clear_remember_cookie();
        return null;
    }

    $expiresTs = strtotime((string)$row['expires_at'] . ' UTC');
    if ($expiresTs === false || $expiresTs <= time() || $row['status'] !== 'active' || (int)($row['email_verified'] ?? 1) !== 1) {
        $pdo->prepare('DELETE FROM remember_tokens WHERE token_id = ?')->execute([(int)$row['token_id']]);
        clear_remember_cookie();
        return null;
    }

    // Extend sliding 30-day expiry in DB + cookie and start a fresh PHP session
    $newExpiresTs = time() + (REMEMBER_TTL_DAYS * 86400);
    $pdo->prepare('UPDATE remember_tokens SET expires_at = ? WHERE token_id = ?')
        ->execute([gmdate('Y-m-d H:i:s', $newExpiresTs), (int)$row['token_id']]);
    set_remember_cookie($rawToken, $newExpiresTs);

    unset($row['token_id'], $row['expires_at']);
    login_user($row);
    return $row;
}

function revoke_remember_token(PDO $pdo, ?string $rawToken = null): void
{
    $rawToken = trim((string)($rawToken ?? $_COOKIE[REMEMBER_COOKIE_NAME] ?? ''));
    if (preg_match('/^[a-f0-9]{64}$/i', $rawToken)) {
        $tokenHash = hash('sha256', strtolower($rawToken));
        $pdo->prepare('DELETE FROM remember_tokens WHERE token_hash = ?')->execute([$tokenHash]);
    }
    clear_remember_cookie();
}

function revoke_all_user_remember_tokens(PDO $pdo, int $userId): void
{
    $pdo->prepare('DELETE FROM remember_tokens WHERE user_id = ?')->execute([$userId]);
}

function current_user(): ?array
{
    start_app_session();
    $pdo = get_db();

    static $cached = null;
    if (empty($_SESSION['user_id'])) {
        $restored = restore_user_from_remember_token($pdo);
        if (!$restored) {
            return null;
        }
        $user = $restored;
    } else {
        if ($cached !== null && (int)$cached['user_id'] === (int)$_SESSION['user_id']) {
            return $cached;
        }

        $stmt = $pdo->prepare(
            'SELECT user_id, full_name, email, phone, role, status, campus_location, bio, is_verified, email_verified, is_primary_admin, is_away, notify_toasts, notify_push, created_at
             FROM users WHERE user_id = ? LIMIT 1'
        );
        $stmt->execute([(int)$_SESSION['user_id']]);
        $user = $stmt->fetch();

        if (!$user || $user['status'] !== 'active' || (int)($user['email_verified'] ?? 1) !== 1) {
            unset($_SESSION['user_id']);
            return null;
        }
    }

    $user['full_name'] = pii_decrypt($user['full_name']);
    $user['email']     = pii_decrypt($user['email']);
    $user['phone']     = pii_decrypt($user['phone']);

    $cached = $user;
    return $user;
}

function login_user(array $user): void
{
    start_app_session();
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_regenerate_id(true);
    }
    $_SESSION['user_id'] = (int)$user['user_id'];
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    $_SESSION['last_activity'] = time();
    $_SESSION['last_regen'] = time();
    $_SESSION['ua_hash'] = hash('sha256', (string)($_SERVER['HTTP_USER_AGENT'] ?? ''));
}

function logout_user(): void
{
    start_app_session();
    revoke_remember_token(get_db());
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_destroy();
    }
}

function csrf_token(): string
{
    start_app_session();
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf_token" value="' . htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') . '">';
}

function verify_csrf(): void
{
    start_app_session();
    $token = $_POST['csrf_token'] ?? '';
    if (!is_string($token) || empty($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $token)) {
        set_flash('error', 'Your session expired or cookies were blocked. Please try again.');
        $safeTarget = sanitize_local_redirect($_SERVER['HTTP_REFERER'] ?? './', './');
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        header('Location: ' . $safeTarget);
        exit;
    }
}

function login_attempt_key(string $email, string $ip): string
{
    return hash('sha256', strtolower(trim($email)) . '|' . $ip);
}

function check_login_rate_limit(PDO $pdo, string $email, string $ip): ?int
{
    $key = login_attempt_key($email, $ip);
    $stmt = $pdo->prepare('SELECT attempts, first_attempt_at, locked_until FROM login_attempts WHERE attempt_key = ? LIMIT 1');
    $stmt->execute([$key]);
    $row = $stmt->fetch();
    if (!$row) {
        return null;
    }

    $now = time();
    if ((int)$row['locked_until'] > $now) {
        return (int)$row['locked_until'] - $now;
    }

    return null;
}

function record_failed_login(PDO $pdo, string $email, string $ip): void
{
    $key = login_attempt_key($email, $ip);
    $now = time();
    $windowSeconds = 600; // 10 minutes
    $maxAttempts = 5;

    $stmt = $pdo->prepare('SELECT attempts, first_attempt_at FROM login_attempts WHERE attempt_key = ? LIMIT 1');
    $stmt->execute([$key]);
    $row = $stmt->fetch();

    if (!$row || ($now - (int)$row['first_attempt_at']) > $windowSeconds) {
        $attempts = 1;
        $firstAttempt = $now;
    } else {
        $attempts = (int)$row['attempts'] + 1;
        $firstAttempt = (int)$row['first_attempt_at'];
    }

    $lockedUntil = ($attempts >= $maxAttempts) ? ($now + $windowSeconds) : 0;

    $del = $pdo->prepare('DELETE FROM login_attempts WHERE attempt_key = ?');
    $del->execute([$key]);
    $ins = $pdo->prepare('INSERT INTO login_attempts (attempt_key, attempts, first_attempt_at, locked_until) VALUES (?, ?, ?, ?)');
    $ins->execute([$key, $attempts, $firstAttempt, $lockedUntil]);
}

function clear_login_rate_limit(PDO $pdo, string $email, string $ip): void
{
    $key = login_attempt_key($email, $ip);
    $pdo->prepare('DELETE FROM login_attempts WHERE attempt_key = ?')->execute([$key]);
}

function check_action_rate_limit(PDO $pdo, string $bucket, string $ip): ?int
{
    return check_login_rate_limit($pdo, '__action:' . $bucket, $ip);
}

function record_action_attempt(PDO $pdo, string $bucket, string $ip): void
{
    record_failed_login($pdo, '__action:' . $bucket, $ip);
}

function set_flash(string $type, string $message): void
{
    start_app_session();
    $_SESSION['flash'][] = ['type' => $type, 'message' => $message];
}

function consume_flashes(): array
{
    start_app_session();
    $flashes = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $flashes;
}

function require_login(string $redirect = 'login'): array
{
    $user = current_user();
    if (!$user) {
        set_flash('warning', 'Please log in to continue.');
        $safeNext = sanitize_local_redirect($_SERVER['REQUEST_URI'] ?? './', './');
        header('Location: ' . $redirect . '?next=' . urlencode($safeNext));
        exit;
    }
    return $user;
}

function is_primary_admin(?array $user): bool
{
    return $user !== null
        && ($user['role'] ?? '') === 'admin'
        && (int)($user['is_primary_admin'] ?? 0) === 1;
}

function require_role(array $allowedRoles): array
{
    $user = require_login();
    if (!in_array($user['role'], $allowedRoles, true)) {
        http_response_code(403);
        set_flash('error', 'You do not have permission to access that page.');
        header('Location: ./');
        exit;
    }
    return $user;
}

function unread_message_count(int $userId): int
{
    $pdo = get_db();
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM messages WHERE receiver_id = ? AND is_read = 0');
    $stmt->execute([$userId]);
    return (int)$stmt->fetchColumn();
}

function user_listing_count(int $userId): int
{
    $pdo = get_db();
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM products WHERE seller_id = ? AND status != 'removed'");
    $stmt->execute([$userId]);
    return (int)$stmt->fetchColumn();
}
