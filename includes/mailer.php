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

/**
 * Generates a 6-digit OTP verification code, stores its keyed hash in email_verifications, and sends it.
 */
function create_and_send_email_verification(PDO $pdo, int $userId, string $email, string $fullName): array
{
    $code = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    $codeHash = hash_verification_code($userId, $code);
    $expiresAt = gmdate('Y-m-d H:i:s', time() + (EMAIL_VERIFY_TTL_MINUTES * 60));

    $pdo->prepare('DELETE FROM email_verifications WHERE user_id = ?')->execute([$userId]);
    $pdo->prepare(
        'INSERT INTO email_verifications (user_id, code_hash, attempts, expires_at) VALUES (?, ?, 0, ?)'
    )->execute([$userId, $codeHash, $expiresAt]);

    $subject = 'Your MSU Plug verification code: ' . $code;
    $textBody = "Hi {$fullName},\n\n"
        . "Use this 6-digit code to verify your MSU Plug email address:\n\n"
        . "    {$code}\n\n"
        . 'This code expires in ' . EMAIL_VERIFY_TTL_MINUTES . " minutes.\n"
        . "If you didn't create an account on MSU Plug, you can ignore this email.\n";
    $htmlBody = '<div style="font-family:sans-serif;max-width:480px;margin:0 auto;padding:20px;border:1px solid #e6e3da;border-radius:12px;">'
        . '<h2 style="color:#164433;margin-top:0;">Verify your MSU Plug email</h2>'
        . '<p>Hi ' . htmlspecialchars($fullName, ENT_QUOTES, 'UTF-8') . ',</p>'
        . '<p>Enter this 6-digit code to activate your account:</p>'
        . '<p style="font-size:28px;font-weight:700;letter-spacing:6px;color:#164433;background:#ebf3ef;padding:12px 18px;border-radius:10px;text-align:center;">' . $code . '</p>'
        . '<p style="color:#5d6661;font-size:13px;">This code expires in ' . EMAIL_VERIFY_TTL_MINUTES . ' minutes.</p>'
        . '</div>';

    $sendRes = send_app_email($email, $fullName, $subject, $textBody, $htmlBody);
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
 * Validates a submitted 6-digit OTP code and marks the user's email as verified on success.
 */
function verify_email_code(PDO $pdo, int $userId, string $rawCode): array
{
    $code = preg_replace('/\D+/', '', $rawCode) ?? '';
    if (!preg_match('/^\d{6}$/', $code)) {
        return ['ok' => false, 'error' => 'Please enter the 6-digit verification code sent to your email.'];
    }

    $stmt = $pdo->prepare('SELECT * FROM email_verifications WHERE user_id = ? LIMIT 1');
    $stmt->execute([$userId]);
    $row = $stmt->fetch();

    if (!$row) {
        return ['ok' => false, 'error' => 'No active verification code found. Click Resend Code below.'];
    }

    $expiresTs = strtotime((string)$row['expires_at'] . ' UTC');
    if ($expiresTs === false || $expiresTs <= time()) {
        $pdo->prepare('DELETE FROM email_verifications WHERE verification_id = ?')->execute([(int)$row['verification_id']]);
        return ['ok' => false, 'error' => 'That verification code has expired. Click Resend Code to get a new one.'];
    }

    if ((int)$row['attempts'] >= EMAIL_VERIFY_MAX_ATTEMPTS) {
        return ['ok' => false, 'error' => 'Too many incorrect attempts. Click Resend Code to generate a fresh code.'];
    }

    $expectedHash = (string)$row['code_hash'];
    $submittedHash = hash_verification_code($userId, $code);

    if (!hash_equals($expectedHash, $submittedHash)) {
        $pdo->prepare('UPDATE email_verifications SET attempts = attempts + 1 WHERE verification_id = ?')
            ->execute([(int)$row['verification_id']]);
        $remaining = max(0, EMAIL_VERIFY_MAX_ATTEMPTS - ((int)$row['attempts'] + 1));
        return ['ok' => false, 'error' => "Incorrect verification code. {$remaining} attempt(s) left."];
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
