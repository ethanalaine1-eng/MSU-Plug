<?php
/**
 * Local Configuration Template (Database + Encryption Key + M-Pesa Daraja)
 * Copy this file to config/config.local.php and fill in your hosting details.
 */

// --- Database Settings ---
// For InfinityFree / shared MySQL hosting, change 'sqlite' to 'mysql' and fill in your panel credentials:
define('DB_DRIVER', 'sqlite'); // 'sqlite' (local) or 'mysql' (InfinityFree / cPanel / XAMPP)
define('MYSQL_HOST', '127.0.0.1'); // e.g. 'sqlXXX.infinityfree.com'
define('MYSQL_PORT', '3306');
define('MYSQL_DB', 'maseno_marketplace'); // e.g. 'if0_12345678_msuplug'
define('MYSQL_USER', 'root');               // e.g. 'if0_12345678'
define('MYSQL_PASS', '');                   // your InfinityFree MySQL password

// --- M-Pesa (Safaricom Daraja) Settings ---
define('MPESA_MODE', 'sandbox'); // 'sandbox' for testing, 'live' for production
define('MPESA_CONSUMER_KEY', 'PASTE_YOUR_DARAJA_CONSUMER_KEY');
define('MPESA_CONSUMER_SECRET', 'PASTE_YOUR_DARAJA_CONSUMER_SECRET');
define('MPESA_SHORTCODE', '174379'); // Sandbox PayBill: 174379, or your live PayBill/Till
define('MPESA_PASSKEY', 'PASTE_YOUR_LIPA_NA_MPESA_PASSKEY');
define('MPESA_CALLBACK_URL', 'https://your-public-domain-or-ngrok/api/mpesa_callback.php');
define('MPESA_CALLBACK_SECRET', 'change-this-to-a-random-secret-token');

// --- Email Verification Settings ---
// Use 'brevo' or 'resend' (HTTPS API, works on InfinityFree) or 'smtp' (Gmail App Password)
define('MAIL_MODE', 'simulation'); // 'simulation', 'brevo', 'resend', or 'smtp'
define('MAIL_FROM_EMAIL', 'your-verified-sender@gmail.com');
define('MAIL_FROM_NAME', 'MSU Plug');
define('MAIL_API_KEY', 'PASTE_BREVO_OR_RESEND_API_KEY');
// Optional direct SMTP settings (when MAIL_MODE === 'smtp')
define('SMTP_HOST', 'smtp.gmail.com');
define('SMTP_PORT', 465); // 465 for 'ssl', 587 for 'tls'
define('SMTP_USER', 'your-email@gmail.com');
define('SMTP_PASS', 'YOUR_16_CHAR_APP_PASSWORD');
define('SMTP_ENCRYPTION', 'ssl');
