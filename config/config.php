<?php
/**
 * Application Configuration
 * Smart Online Marketplace System - Maseno University
 */

declare(strict_types=1);

date_default_timezone_set('Africa/Nairobi');

define('APP_NAME', 'MSU Plug');
define('APP_TAGLINE', 'Trusted Campus & Local Trading for Maseno University');
define('APP_VERSION', '1.0.0');

// Load optional local overrides (git-ignored) first so DB, APP_KEY, and M-Pesa settings all take effect
$localConfigFile = __DIR__ . '/config.local.php';
if (file_exists($localConfigFile)) {
    require_once $localConfigFile;
}

// Optional split mail config (git-ignored) so mail settings can deploy without touching DB config
$mailConfigFile = __DIR__ . '/config.mail.php';
if (file_exists($mailConfigFile)) {
    require_once $mailConfigFile;
}

// Database configuration: 'sqlite' (zero-config local) or 'mysql' (InfinityFree / XAMPP / MySQL80)
defined('DB_DRIVER') || define('DB_DRIVER', getenv('MSM_DB_DRIVER') ?: 'sqlite');
defined('SQLITE_PATH') || define('SQLITE_PATH', __DIR__ . '/../database/maseno_marketplace.sqlite');

// MySQL settings (used when DB_DRIVER === 'mysql')
defined('MYSQL_HOST') || define('MYSQL_HOST', getenv('MSM_DB_HOST') ?: '127.0.0.1');
defined('MYSQL_PORT') || define('MYSQL_PORT', getenv('MSM_DB_PORT') ?: '3306');
defined('MYSQL_DB') || define('MYSQL_DB', getenv('MSM_DB_NAME') ?: 'maseno_marketplace');
defined('MYSQL_USER') || define('MYSQL_USER', getenv('MSM_DB_USER') ?: 'root');
defined('MYSQL_PASS') || define('MYSQL_PASS', getenv('MSM_DB_PASS') ?: '');

// Upload settings
define('UPLOAD_DIR', __DIR__ . '/../public/uploads');
define('UPLOAD_MAX_BYTES', 8 * 1024 * 1024); // 8 MB
define('UPLOAD_MAX_FILES', 4);

// Official On-Platform Support WhatsApp (no third-party external contacts)
define('SUPPORT_PHONE_DISPLAY', '+254705094378');
define('SUPPORT_WHATSAPP_NUMBER', '254705094378');
define('SUPPORT_WHATSAPP_URL', 'https://wa.me/254705094378?text=Hello%20MSU%20Plug%20Support');

// Campus location zones
define('CAMPUS_LOCATIONS', [
    'Siriba Campus',
    'College Campus',
    'Main Gate / Student Center',
    'Nyawita',
    'Mabungo',
    'Tsunami Area',
    'Maseno Town',
    'Kombewa Road',
]);

define('UNIVERSITY_PICKUP_PLACES', [
    'Main Gate Security Desk',
    'Student Center Lobby',
    'Siriba Library Steps',
    'College Campus Administration Block',
    'Main Dining Hall (DH) Entrance',
    'Science Complex Courtyard',
    'Graduation Square',
    'Kilimanjaro Hall Reception',
]);

define('RETURN_WINDOW_HOURS', 48);

define('PRODUCT_CONDITIONS', [
    'New',
    'Like New',
    'Used - Good',
    'Used - Fair',
    'Service / Rental',
]);

// M-Pesa (Safaricom Daraja API) settings
// 'simulation' works locally out-of-the-box; set to 'sandbox' or 'live' with your Daraja credentials
defined('MPESA_MODE') || define('MPESA_MODE', getenv('MSM_MPESA_MODE') ?: 'simulation');
defined('MPESA_CONSUMER_KEY') || define('MPESA_CONSUMER_KEY', getenv('MSM_MPESA_CONSUMER_KEY') ?: '');
defined('MPESA_CONSUMER_SECRET') || define('MPESA_CONSUMER_SECRET', getenv('MSM_MPESA_CONSUMER_SECRET') ?: '');
defined('MPESA_SHORTCODE') || define('MPESA_SHORTCODE', getenv('MSM_MPESA_SHORTCODE') ?: '174379');
defined('MPESA_PASSKEY') || define('MPESA_PASSKEY', getenv('MSM_MPESA_PASSKEY') ?: '');
defined('MPESA_CALLBACK_URL') || define('MPESA_CALLBACK_URL', getenv('MSM_MPESA_CALLBACK_URL') ?: 'https://your-domain.example/api/mpesa_callback.php');
defined('MPESA_CALLBACK_SECRET') || define('MPESA_CALLBACK_SECRET', getenv('MSM_MPESA_CALLBACK_SECRET') ?: '');

// Email Verification Mailer settings
// 'simulation' works locally out-of-the-box; set to 'brevo', 'resend', or 'smtp' (Gmail/SMTP) for live delivery
defined('MAIL_MODE') || define('MAIL_MODE', getenv('MSM_MAIL_MODE') ?: 'simulation');
defined('MAIL_FROM_EMAIL') || define('MAIL_FROM_EMAIL', getenv('MSM_MAIL_FROM_EMAIL') ?: 'no-reply@msu-plug.local');
defined('MAIL_FROM_NAME') || define('MAIL_FROM_NAME', getenv('MSM_MAIL_FROM_NAME') ?: APP_NAME);
defined('MAIL_API_KEY') || define('MAIL_API_KEY', getenv('MSM_MAIL_API_KEY') ?: '');
defined('SMTP_HOST') || define('SMTP_HOST', getenv('MSM_SMTP_HOST') ?: 'smtp.gmail.com');
defined('SMTP_PORT') || define('SMTP_PORT', (int)(getenv('MSM_SMTP_PORT') ?: 465));
defined('SMTP_USER') || define('SMTP_USER', getenv('MSM_SMTP_USER') ?: '');
defined('SMTP_PASS') || define('SMTP_PASS', getenv('MSM_SMTP_PASS') ?: '');
defined('SMTP_ENCRYPTION') || define('SMTP_ENCRYPTION', getenv('MSM_SMTP_ENCRYPTION') ?: 'ssl');
