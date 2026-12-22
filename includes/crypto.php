<?php
/**
 * Cryptographic Helpers:
 * - Blind-index HMAC-SHA256 hashing for usernames & emails
 * - AES-256-GCM authenticated encryption at rest for user PII
 */

declare(strict_types=1);

function get_app_key(): string
{
    static $key = null;
    if ($key !== null) {
        return $key;
    }

    if (defined('APP_KEY') && is_string(APP_KEY) && APP_KEY !== '') {
        $decoded = @hex2bin(trim(APP_KEY));
        $key = ($decoded !== false && strlen($decoded) === 32) ? $decoded : hash('sha256', APP_KEY, true);
        return $key;
    }

    $envKey = getenv('MSM_APP_KEY');
    if (is_string($envKey) && $envKey !== '') {
        $key = hash('sha256', $envKey, true);
        return $key;
    }

    $dotKeyFile = __DIR__ . '/../config/.app.key';
    $plainKeyFile = __DIR__ . '/../config/app.key';
    $keyFile = file_exists($dotKeyFile) ? $dotKeyFile : $plainKeyFile;

    if (!file_exists($keyFile)) {
        $dir = dirname($keyFile);
        if (!is_dir($dir)) {
            mkdir($dir, 0770, true);
        }
        $raw = bin2hex(random_bytes(32));
        file_put_contents($keyFile, $raw, LOCK_EX);
    }

    $hex = trim((string)file_get_contents($keyFile));
    $decoded = @hex2bin($hex);
    $key = ($decoded !== false && strlen($decoded) === 32) ? $decoded : hash('sha256', $hex, true);
    return $key;
}

/**
 * One-way keyed HMAC-SHA256 hash for normalized usernames & emails.
 */
function hash_identifier(string $value): string
{
    $normalized = mb_strtolower(trim($value), 'UTF-8');
    return hash_hmac('sha256', $normalized, get_app_key());
}

/**
 * Encrypts sensitive string values at rest using AES-256-GCM.
 */
function pii_encrypt(?string $plaintext): string
{
    $plaintext = (string)$plaintext;
    if ($plaintext === '' || str_starts_with($plaintext, 'enc:v1:')) {
        return $plaintext;
    }

    $iv = random_bytes(12);
    $tag = '';
    $ciphertext = openssl_encrypt($plaintext, 'aes-256-gcm', get_app_key(), OPENSSL_RAW_DATA, $iv, $tag);
    if ($ciphertext === false) {
        throw new RuntimeException('Failed to encrypt sensitive data.');
    }

    return 'enc:v1:' . base64_encode($iv . $tag . $ciphertext);
}

/**
 * Decrypts AES-256-GCM encrypted values; returns non-encrypted strings as-is.
 */
function pii_decrypt(?string $stored): string
{
    $stored = (string)$stored;
    if ($stored === '' || !str_starts_with($stored, 'enc:v1:')) {
        return $stored;
    }

    $blob = base64_decode(substr($stored, 7), true);
    if ($blob === false || strlen($blob) < 28) {
        return '';
    }

    $iv = substr($blob, 0, 12);
    $tag = substr($blob, 12, 16);
    $ciphertext = substr($blob, 28);

    $plaintext = openssl_decrypt($ciphertext, 'aes-256-gcm', get_app_key(), OPENSSL_RAW_DATA, $iv, $tag);
    return $plaintext === false ? '' : $plaintext;
}
