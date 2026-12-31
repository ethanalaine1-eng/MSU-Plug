# MSU Plug

Campus marketplace for Maseno University students and local traders around Siriba, College Campus, Main Gate, Nyawita, Mabungo, Tsunami, and Maseno Town.

## Main Features
- User accounts (Buyer, Seller, Admin) with 6-digit email OTP verification (`verify_email.php`), bcrypt password hashing, AES-256-GCM PII encryption, HMAC-SHA256 email/username lookup, CSRF protection, rate limiting, and 30-day Remember Me sessions.
- Product listings with up to 4 photos, seller-specified Maseno University pickup places, category/zone/price/condition filtering, and seller storefronts with Trust Scores and verified buyer reviews.
- M-Pesa checkout (STK Push & Direct M-Pesa confirmation codes), 6-digit handover PINs, automatic stock decrement, and a 48-hour campus return workflow.
- Account Settings with 6-digit OTP email change, Seller Away Mode, device logout, blocked users manager, and live notification alerts.
- Installable PWA (`manifest.json`, `sw.js`), live notification center, and admin moderation tools.

## Local Setup (SQLite)
Run from the project folder in PowerShell:
```powershell
.\start.ps1
```
Open `http://127.0.0.1:8080`. On first run, `database/maseno_marketplace.sqlite` is created and seeded with the 7 categories (zero hardcoded accounts; the first account you register becomes the Platform Administrator).

## Hosting on InfinityFree / Apache / MySQL
1. Upload the project files into `htdocs/` (root `index.php` routes to `public/index.php`).
2. Copy `config/config.local.example.php` to `config/config.local.php` and fill in your MySQL host, database name, username, and password with `define('DB_DRIVER', 'mysql');`.
3. Import `database/schema.mysql.sql` in phpMyAdmin (or let the app auto-create tables and seed initial data on first visit).
4. Ensure `config/app.key` is present in `config/`.

## Email Verification Configuration
By default `MAIL_MODE` is `'simulation'`, which displays the 6-digit OTP on `verify_email.php` for local testing. To send real verification emails on InfinityFree or production, set `MAIL_MODE` in `config/config.local.php`:
- `'brevo'` or `'resend'` (HTTPS API via `MAIL_API_KEY`, recommended for shared hosting)
- `'smtp'` (direct SSL/TLS SMTP, e.g. `smtp.gmail.com:465` with a Google App Password)

## Running Tests
```powershell
php -c .\php.ini .\tests\run_tests.php
```
