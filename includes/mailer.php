<?php
/**
 * Email Delivery & 6-Digit Account Verification Helpers
 * Supports Brevo HTTPS API, Resend HTTPS API, Direct SMTP (TLS/SSL), and Local Simulation.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/crypto.php';

const EMAIL_VERIFY_TTL_MINUTES = 15;
const EMAIL_VERIFY_MAX_ATTEMPTS = 5;

function mailer_http_post(string $url, array $headers, string $jsonBody): array
{
    if (!function_exists('curl_init')) {
        return ['ok' => false, 'error' => 'PHP cURL extension is required for API email delivery.'];
    }

    $ch = curl_init($url);
    $opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 20,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $jsonBody,
        CURLOPT_HTTPHEADER     => $headers,
    ];
    $caPath = __DIR__ . '/../config/cacert.pem';
    if (file_exists($caPath)) {
        $opts[CURLOPT_CAINFO] = $caPath;
    }
    curl_setopt_array($ch, $opts);

    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);

    if ($body === false) {
        return ['ok' => false, 'error' => $err ?: 'Could not reach email provider.'];
    }
    if ($code < 200 || $code >= 300) {
        return ['ok' => false, 'error' => "Email provider returned HTTP {$code}."];
    }
    return ['ok' => true];
}

function smtp_read_response($sock): array
{
    $lines = '';
    $code = 0;
    while (!feof($sock)) {
        $line = fgets($sock, 512);
        if ($line === false) {
            break;
        }
        $lines .= $line;
        if (preg_match('/^(\d{3})([ \-])/', $line, $m)) {
            $code = (int)$m[1];
            if ($m[2] === ' ') {
                break;
            }
        }
    }
    return [$code, $lines];
}

function smtp_send_command($sock, string $cmd, array $expectedCodes): bool
{
    fwrite($sock, $cmd . "\r\n");
    [$code] = smtp_read_response($sock);
    return in_array($code, $expectedCodes, true);
}

function send_via_smtp(string $toEmail, string $toName, string $subject, string $textBody): array
{
    if (SMTP_HOST === '' || SMTP_USER === '' || SMTP_PASS === '') {
        return ['ok' => false, 'error' => 'SMTP credentials are not configured in config/config.local.php.'];
    }

    $enc = strtolower((string)SMTP_ENCRYPTION);
    $remote = ($enc === 'ssl' ? 'ssl://' : 'tcp://') . SMTP_HOST . ':' . (int)SMTP_PORT;
    $ctxOpts = [];
    $caPath = __DIR__ . '/../config/cacert.pem';
    if (file_exists($caPath)) {
        $ctxOpts['ssl'] = [
            'verify_peer'      => true,
            'verify_peer_name' => true,
            'cafile'           => $caPath,
        ];
    }
    $ctx = stream_context_create($ctxOpts);
    $sock = @stream_socket_client($remote, $errno, $errstr, 15, STREAM_CLIENT_CONNECT, $ctx);
    if (!$sock) {
        return ['ok' => false, 'error' => "Could not connect to SMTP server ({$errstr})."];
    }
    stream_set_timeout($sock, 15);

    try {
        [$greet] = smtp_read_response($sock);
        if ($greet !== 220) {
            return ['ok' => false, 'error' => 'SMTP server refused connection.'];
        }
        $host = preg_replace('/[^a-zA-Z0-9.\-]/', '', $_SERVER['HTTP_HOST'] ?? 'localhost') ?: 'localhost';
        if (!smtp_send_command($sock, "EHLO {$host}", [250])) {
            return ['ok' => false, 'error' => 'SMTP EHLO failed.'];
        }
        if ($enc === 'tls') {
            if (!smtp_send_command($sock, 'STARTTLS', [220])) {
                return ['ok' => false, 'error' => 'SMTP STARTTLS failed.'];
            }
            if (!@stream_socket_enable_crypto($sock, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                return ['ok' => false, 'error' => 'Could not negotiate TLS with SMTP server.'];
            }
            if (!smtp_send_command($sock, "EHLO {$host}", [250])) {
                return ['ok' => false, 'error' => 'SMTP EHLO after TLS failed.'];
            }
        }
        if (!smtp_send_command($sock, 'AUTH LOGIN', [334])) {
            return ['ok' => false, 'error' => 'SMTP AUTH LOGIN not accepted.'];
        }
        if (!smtp_send_command($sock, base64_encode(SMTP_USER), [334])) {
            return ['ok' => false, 'error' => 'SMTP username rejected.'];
        }
        if (!smtp_send_command($sock, base64_encode(SMTP_PASS), [235])) {
            return ['ok' => false, 'error' => 'SMTP password rejected.'];
        }

        $fromAddr = MAIL_FROM_EMAIL !== 'no-reply@msu-plug.local' ? MAIL_FROM_EMAIL : SMTP_USER;
        if (!smtp_send_command($sock, "MAIL FROM:<{$fromAddr}>", [250])) {
            return ['ok' => false, 'error' => 'SMTP MAIL FROM failed.'];
        }
        if (!smtp_send_command($sock, "RCPT TO:<{$toEmail}>", [250, 251])) {
            return ['ok' => false, 'error' => 'SMTP recipient rejected.'];
        }
        if (!smtp_send_command($sock, 'DATA', [354])) {
            return ['ok' => false, 'error' => 'SMTP DATA rejected.'];
        }

        $safeSubject = str_replace(["\r", "\n"], '', $subject);
        $safeFromName = str_replace(["\r", "\n", '"'], '', MAIL_FROM_NAME);
        $safeToName = str_replace(["\r", "\n", '"'], '', $toName);
        $cleanBody = preg_replace('/^\./m', '..', str_replace("\r\n", "\n", $textBody));
        $cleanBody = str_replace("\n", "\r\n", $cleanBody);

        $mime = "From: \"{$safeFromName}\" <{$fromAddr}>\r\n"
            . "To: \"{$safeToName}\" <{$toEmail}>\r\n"
            . "Subject: {$safeSubject}\r\n"
            . "MIME-Version: 1.0\r\n"
            . "Content-Type: text/plain; charset=UTF-8\r\n"
            . "Content-Transfer-Encoding: 8bit\r\n\r\n"
            . $cleanBody . "\r\n.";

        if (!smtp_send_command($sock, $mime, [250])) {
            return ['ok' => false, 'error' => 'SMTP message delivery failed.'];
        }
        smtp_send_command($sock, 'QUIT', [221, 250]);
        return ['ok' => true];
    } finally {
        fclose($sock);
    }
}

/**
 * Sends a transactional email using the configured MAIL_MODE ('simulation', 'brevo', 'resend', 'smtp').
 */
function send_app_email(string $toEmail, string $toName, string $subject, string $textBody, ?string $htmlBody = null): array
{
    $mode = strtolower((string)MAIL_MODE);

    if ($mode === 'simulation') {
        return ['ok' => true, 'mode' => 'simulation'];
    }

    if ($mode === 'brevo') {
        if (MAIL_API_KEY === '') {
            return ['ok' => false, 'error' => 'Brevo API key (MAIL_API_KEY) is not configured.'];
        }
        $payload = [
            'sender'      => ['name' => MAIL_FROM_NAME, 'email' => MAIL_FROM_EMAIL],
            'to'          => [['email' => $toEmail, 'name' => $toName]],
            'subject'     => $subject,
            'textContent' => $textBody,
        ];
        if ($htmlBody !== null) {
            $payload['htmlContent'] = $htmlBody;
        }
        return mailer_http_post(
            'https://api.brevo.com/v3/smtp/email',
            ['accept: application/json', 'content-type: application/json', 'api-key: ' . MAIL_API_KEY],
            json_encode($payload, JSON_UNESCAPED_SLASHES)
        );
    }

    if ($mode === 'resend') {
        if (MAIL_API_KEY === '') {
            return ['ok' => false, 'error' => 'Resend API key (MAIL_API_KEY) is not configured.'];
        }
        $payload = [
            'from'    => MAIL_FROM_NAME . ' <' . MAIL_FROM_EMAIL . '>',
            'to'      => [$toEmail],
            'subject' => $subject,
            'text'    => $textBody,
        ];
        if ($htmlBody !== null) {
            $payload['html'] = $htmlBody;
        }
        return mailer_http_post(
            'https://api.resend.com/emails',
            ['Content-Type: application/json', 'Authorization: Bearer ' . MAIL_API_KEY],
            json_encode($payload, JSON_UNESCAPED_SLASHES)
        );
    }

    if ($mode === 'smtp') {
        return send_via_smtp($toEmail, $toName, $subject, $textBody);
    }

    return ['ok' => false, 'error' => 'Unsupported MAIL_MODE configured.'];
}

function hash_verification_code(int $userId, string $code): string
{
    return hash_hmac('sha256', $userId . '|' . trim($code), get_app_key());
}

function hash_password_reset_code(int $userId, string $code): string
{
    return hash_hmac('sha256', 'reset|' . $userId . '|' . trim($code), get_app_key());
}

function hash_email_change_code(int $userId, string $newEmailHash, string $code): string
{
    return hash_hmac('sha256', 'chg|' . $userId . '|' . $newEmailHash . '|' . trim($code), get_app_key());
}

/**
 * Generates and emails a 6-digit OTP code for either email verification or password reset.
 */
function dispatch_user_otp(
    PDO $pdo,
    int $userId,
    string $email,
    string $fullName,
    string $table,
    string $subjectPrefix,
    string $heading,
    string $introLine,
    callable $hasher
): array {
    $code = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    $codeHash = $hasher($userId, $code);
    $expiresAt = gmdate('Y-m-d H:i:s', time() + (EMAIL_VERIFY_TTL_MINUTES * 60));

    $pdo->prepare("DELETE FROM {$table} WHERE user_id = ?")->execute([$userId]);
    $pdo->prepare(
        "INSERT INTO {$table} (user_id, code_hash, attempts, expires_at) VALUES (?, ?, 0, ?)"
    )->execute([$userId, $codeHash, $expiresAt]);

    $subject = $subjectPrefix . ': ' . $code;
    $textBody = "Hi {$fullName},\n\n"
        . "{$introLine}\n\n"
        . "    {$code}\n\n"
        . 'This code expires in ' . EMAIL_VERIFY_TTL_MINUTES . " minutes.\n"
        . "If you didn't request this on MSU Plug, you can safely ignore this email.\n";
    $htmlBody = '<div style="font-family:sans-serif;max-width:480px;margin:0 auto;padding:20px;border:1px solid #e6e3da;border-radius:12px;">'
        . '<h2 style="color:#164433;margin-top:0;">' . htmlspecialchars($heading, ENT_QUOTES, 'UTF-8') . '</h2>'
        . '<p>Hi ' . htmlspecialchars($fullName, ENT_QUOTES, 'UTF-8') . ',</p>'
        . '<p>' . htmlspecialchars($introLine, ENT_QUOTES, 'UTF-8') . '</p>'
        . '<p style="font-size:28px;font-weight:700;letter-spacing:6px;color:#164433;background:#ebf3ef;padding:12px 18px;border-radius:10px;text-align:center;">' . $code . '</p>'
        . '<p style="color:#5d6661;font-size:13px;">This code expires in ' . EMAIL_VERIFY_TTL_MINUTES . ' minutes.</p>'
        . '</div>';

    $sendRes = send_app_email($email, $fullName, $subject, $textBody, $htmlBody);
    if (!$sendRes['ok']) {
        return ['ok' => false, 'error' => $sendRes['error'] ?? 'Could not send email.'];
    }

    return [
        'ok'       => true,
        'mode'     => strtolower((string)MAIL_MODE),
        'sim_code' => strtolower((string)MAIL_MODE) === 'simulation' ? $code : null,
    ];
}

/**
 * Validates a 6-digit OTP code stored in an OTP table and increments attempts on mismatch.
 */
function check_user_otp(
    PDO $pdo,
    int $userId,
    string $rawCode,
    string $table,
    string $pkColumn,
    callable $hasher
): array {
    $code = preg_replace('/\D+/', '', $rawCode) ?? '';
    if (!preg_match('/^\d{6}$/', $code)) {
        return ['ok' => false, 'error' => 'Please enter the 6-digit code sent to your email.'];
    }

    $stmt = $pdo->prepare("SELECT * FROM {$table} WHERE user_id = ? LIMIT 1");
    $stmt->execute([$userId]);
    $row = $stmt->fetch();

    if (!$row) {
        return ['ok' => false, 'error' => 'No active code found. Request a fresh code and try again.'];
    }

    $expiresTs = strtotime((string)$row['expires_at'] . ' UTC');
    if ($expiresTs === false || $expiresTs <= time()) {
        $pdo->prepare("DELETE FROM {$table} WHERE {$pkColumn} = ?")->execute([(int)$row[$pkColumn]]);
        return ['ok' => false, 'error' => 'That code has expired. Request a new code to continue.'];
    }

    if ((int)$row['attempts'] >= EMAIL_VERIFY_MAX_ATTEMPTS) {
        return ['ok' => false, 'error' => 'Too many incorrect attempts. Request a fresh code to continue.'];
    }

    if (!hash_equals((string)$row['code_hash'], $hasher($userId, $code))) {
        $pdo->prepare("UPDATE {$table} SET attempts = attempts + 1 WHERE {$pkColumn} = ?")
            ->execute([(int)$row[$pkColumn]]);
        $remaining = max(0, EMAIL_VERIFY_MAX_ATTEMPTS - ((int)$row['attempts'] + 1));
        return ['ok' => false, 'error' => "Incorrect code. {$remaining} attempt(s) left."];
    }

    return ['ok' => true];
}

/**
 * Generates a 6-digit OTP verification code, stores its keyed hash in email_verifications, and sends it.
 */
function create_and_send_email_verification(PDO $pdo, int $userId, string $email, string $fullName): array
{
    return dispatch_user_otp(
        $pdo,
        $userId,
        $email,
        $fullName,
        'email_verifications',
        'Your MSU Plug verification code',
        'Verify your MSU Plug email',
        'Use this 6-digit code to verify your MSU Plug email address:',
        'hash_verification_code'
    );
}

/**
 * Validates a submitted 6-digit OTP code and marks the user's email as verified on success.
 */
function verify_email_code(PDO $pdo, int $userId, string $rawCode): array
{
    $chk = check_user_otp($pdo, $userId, $rawCode, 'email_verifications', 'verification_id', 'hash_verification_code');
    if (!$chk['ok']) {
        return $chk;
    }

    $pdo->beginTransaction();
    try {
        $pdo->prepare('UPDATE users SET email_verified = 1 WHERE user_id = ?')->execute([$userId]);
        $pdo->prepare('DELETE FROM email_verifications WHERE user_id = ?')->execute([$userId]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        return ['ok' => false, 'error' => 'Could not finalize verification. Please try again.'];
    }

    return ['ok' => true];
}

/**
 * Generates a 6-digit password reset OTP, stores its keyed hash in password_resets, and sends it.
 */
function create_and_send_password_reset(PDO $pdo, int $userId, string $email, string $fullName): array
{
    return dispatch_user_otp(
        $pdo,
        $userId,
        $email,
        $fullName,
        'password_resets',
        'Your MSU Plug password reset code',
        'Reset your MSU Plug password',
        'Use this 6-digit code to reset your MSU Plug password:',
        'hash_password_reset_code'
    );
}

/**
 * Validates the password reset OTP, updates the password hash, marks email verified, and revokes remember tokens.
 */
function verify_and_consume_password_reset(PDO $pdo, int $userId, string $rawCode, string $newPassword): array
{
    if (mb_strlen($newPassword) < 8 || mb_strlen($newPassword) > 128) {
        return ['ok' => false, 'error' => 'New password must be between 8 and 128 characters long.'];
    }

    $chk = check_user_otp($pdo, $userId, $rawCode, 'password_resets', 'reset_id', 'hash_password_reset_code');
    if (!$chk['ok']) {
        return $chk;
    }

    $newHash = password_hash($newPassword, PASSWORD_DEFAULT);
    $pdo->beginTransaction();
    try {
        $pdo->prepare('UPDATE users SET password_hash = ?, email_verified = 1 WHERE user_id = ?')
            ->execute([$newHash, $userId]);
        $pdo->prepare('DELETE FROM password_resets WHERE user_id = ?')->execute([$userId]);
        $pdo->prepare('DELETE FROM remember_tokens WHERE user_id = ?')->execute([$userId]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        return ['ok' => false, 'error' => 'Could not reset your password. Please try again.'];
    }

    return ['ok' => true];
}

/**
 * Generates and sends a 6-digit OTP to a user's proposed new email address.
 */
function create_and_send_email_change_otp(PDO $pdo, int $userId, string $newEmail, string $fullName): array
{
    $cleanEmail = strtolower(trim($newEmail));
    if (!filter_var($cleanEmail, FILTER_VALIDATE_EMAIL) || mb_strlen($cleanEmail) > 160) {
        return ['ok' => false, 'error' => 'Please enter a valid new email address.'];
    }

    $newHash = hash_identifier($cleanEmail);
    $dupStmt = $pdo->prepare('SELECT COUNT(*) FROM users WHERE email_hash = ? AND user_id != ?');
    $dupStmt->execute([$newHash, $userId]);
    if ((int)$dupStmt->fetchColumn() > 0) {
        return ['ok' => false, 'error' => 'That email address is already registered to another account.'];
    }

    $code = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    $codeHash = hash_email_change_code($userId, $newHash, $code);
    $expiresAt = gmdate('Y-m-d H:i:s', time() + (EMAIL_VERIFY_TTL_MINUTES * 60));

    $pdo->prepare('DELETE FROM email_change_requests WHERE user_id = ?')->execute([$userId]);
    $pdo->prepare(
        'INSERT INTO email_change_requests (user_id, new_email, new_email_hash, code_hash, attempts, expires_at) VALUES (?, ?, ?, ?, 0, ?)'
    )->execute([$userId, pii_encrypt($cleanEmail), $newHash, $codeHash, $expiresAt]);

    $subject = 'Your MSU Plug email change code: ' . $code;
    $textBody = "Hi {$fullName},\n\n"
        . "Use this 6-digit code to confirm switching your MSU Plug login email to {$cleanEmail}:\n\n"
        . "    {$code}\n\n"
        . 'This code expires in ' . EMAIL_VERIFY_TTL_MINUTES . " minutes.\n"
        . "If you didn't request this change, ignore this email.\n";
    $htmlBody = '<div style="font-family:sans-serif;max-width:480px;margin:0 auto;padding:20px;border:1px solid #e6e3da;border-radius:12px;">'
        . '<h2 style="color:#164433;margin-top:0;">Confirm your new MSU Plug email</h2>'
        . '<p>Hi ' . htmlspecialchars($fullName, ENT_QUOTES, 'UTF-8') . ',</p>'
        . '<p>Enter this 6-digit code in Settings to update your login email to <strong>' . htmlspecialchars($cleanEmail, ENT_QUOTES, 'UTF-8') . '</strong>:</p>'
        . '<p style="font-size:28px;font-weight:700;letter-spacing:6px;color:#164433;background:#ebf3ef;padding:12px 18px;border-radius:10px;text-align:center;">' . $code . '</p>'
        . '<p style="color:#5d6661;font-size:13px;">This code expires in ' . EMAIL_VERIFY_TTL_MINUTES . ' minutes.</p>'
        . '</div>';

    $sendRes = send_app_email($cleanEmail, $fullName, $subject, $textBody, $htmlBody);
    if (!$sendRes['ok']) {
        return ['ok' => false, 'error' => $sendRes['error'] ?? 'Could not send verification email.'];
    }

    return [
        'ok'       => true,
        'mode'     => strtolower((string)MAIL_MODE),
        'sim_code' => strtolower((string)MAIL_MODE) === 'simulation' ? $code : null,
    ];
}

/**
 * Verifies the 6-digit email-change OTP and updates the user's encrypted email & lookup hash.
 */
function verify_and_apply_email_change(PDO $pdo, int $userId, string $rawCode): array
{
    $code = preg_replace('/\D+/', '', $rawCode) ?? '';
    if (!preg_match('/^\d{6}$/', $code)) {
        return ['ok' => false, 'error' => 'Please enter the 6-digit code sent to your new email.'];
    }

    $stmt = $pdo->prepare('SELECT * FROM email_change_requests WHERE user_id = ? LIMIT 1');
    $stmt->execute([$userId]);
    $row = $stmt->fetch();
    if (!$row) {
        return ['ok' => false, 'error' => 'No pending email change request found.'];
    }

    $expiresTs = strtotime((string)$row['expires_at'] . ' UTC');
    if ($expiresTs === false || $expiresTs <= time()) {
        $pdo->prepare('DELETE FROM email_change_requests WHERE change_id = ?')->execute([(int)$row['change_id']]);
        return ['ok' => false, 'error' => 'That verification code has expired. Request a new code.'];
    }

    if ((int)$row['attempts'] >= EMAIL_VERIFY_MAX_ATTEMPTS) {
        return ['ok' => false, 'error' => 'Too many incorrect attempts. Cancel and request a new code.'];
    }

    if (!hash_equals((string)$row['code_hash'], hash_email_change_code($userId, (string)$row['new_email_hash'], $code))) {
        $pdo->prepare('UPDATE email_change_requests SET attempts = attempts + 1 WHERE change_id = ?')
            ->execute([(int)$row['change_id']]);
        $remaining = max(0, EMAIL_VERIFY_MAX_ATTEMPTS - ((int)$row['attempts'] + 1));
        return ['ok' => false, 'error' => "Incorrect code. {$remaining} attempt(s) left."];
    }

    $dupStmt = $pdo->prepare('SELECT COUNT(*) FROM users WHERE email_hash = ? AND user_id != ?');
    $dupStmt->execute([(string)$row['new_email_hash'], $userId]);
    if ((int)$dupStmt->fetchColumn() > 0) {
        $pdo->prepare('DELETE FROM email_change_requests WHERE change_id = ?')->execute([(int)$row['change_id']]);
        return ['ok' => false, 'error' => 'That email address was already claimed by another account.'];
    }

    $pdo->beginTransaction();
    try {
        $pdo->prepare('UPDATE users SET email = ?, email_hash = ?, email_verified = 1 WHERE user_id = ?')
            ->execute([(string)$row['new_email'], (string)$row['new_email_hash'], $userId]);
        $pdo->prepare('DELETE FROM email_change_requests WHERE user_id = ?')->execute([$userId]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return ['ok' => false, 'error' => 'Could not update your email address. Please try again.'];
    }

    return ['ok' => true, 'new_email' => pii_decrypt((string)$row['new_email'])];
}
