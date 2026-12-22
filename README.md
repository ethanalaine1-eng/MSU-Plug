# MSU Plug — Maseno University Campus Marketplace

Web-based digital marketplace for **Maseno University** students, student entrepreneurs, and surrounding local traders (School of Computing and Informatics — Group IT Project).

## Features Implemented
- **Security & Privacy Controls**:
  - Passwords hashed with bcrypt (`password_hash()` / `password_verify()`) and automatic `password_needs_rehash()` upgrades.
  - Usernames and emails indexed via keyed **HMAC-SHA256** (`username_hash`, `email_hash`) and encrypted at rest using **AES-256-GCM**.
  - CSRF tokens on all POST forms (including logout), HTTP security headers (`X-Frame-Options`, `X-Content-Type-Options`, `Referrer-Policy`, `CSP`), login brute-force rate limiting, open-redirect blocking, and PDO prepared statements.
- **Role-Based Access Control**: Buyer, Seller, and Administrator accounts (buyers can upgrade to dual Buyer & Seller accounts from `profile.php`).
- **Marketplace Catalog & Filtering**: Browse by Maseno categories, search by keyword, filter by campus zone, price range (KES), condition, and availability.
- **Seller Hub & Orders**: Create/edit/remove listings with validated photo uploads, track status (`available`, `reserved`, `sold`), coordinate campus meetup orders, and earn buyer star ratings/reviews.
- **M-Pesa Integration (Safaricom Daraja STK Push)**: Supports Lipa Na M-Pesa Online STK Push checkout (`mpesa_pay.php`), Daraja callback webhook (`public/api/mpesa_callback.php`), admin transaction monitoring (`admin.php?tab=payments`), and a zero-config local STK Sandbox Simulator.
- **Messaging, Watchlist & Admin Moderation**: Item-specific threaded enquiries, saved watchlist items, suspicious listing reports, weekly activity chart, and full admin moderation.

## Quick Start (Zero-Config SQLite)
Run from the project folder in PowerShell:
```powershell
.\start.ps1
```
Then open: `http://127.0.0.1:8080`

On first load, `database/maseno_marketplace.sqlite` is automatically initialized with the 7 campus categories and the primary administrator account (`mashmellow2024@gmail.com`).

## Hosting on InfinityFree (or cPanel / Apache)
1. Upload the entire project folder into your `htdocs/` directory (root `index.php` automatically routes visitors into `public/index.php`).
2. Create a MySQL database in your InfinityFree VistaPanel and copy `config/config.local.example.php` to `config/config.local.php` (or edit `config/config.local.php`) with:
   - `define('DB_DRIVER', 'mysql');`
   - `define('MYSQL_HOST', 'sqlXXX.infinityfree.com');`
   - `define('MYSQL_DB', 'if0_XXXXXXXX_dbname');`
   - `define('MYSQL_USER', 'if0_XXXXXXXX');`
   - `define('MYSQL_PASS', 'your_vpanel_password');`
3. Tables (`database/schema.mysql.sql`), categories, and the admin account (`mashmellow2024@gmail.com`) are auto-created on first visit—or you can manually import `database/schema.mysql.sql` in phpMyAdmin.
4. Make sure `config/app.key` (non-hidden) is uploaded so password/email hashing matches consistently.

## Using MySQL (XAMPP / Apache / MySQL 8)
1. Import `database/schema.mysql.sql` into MySQL.
2. Set environment variables (or edit `config/config.php`):
   - `MSM_DB_DRIVER=mysql`
   - `MSM_DB_HOST=127.0.0.1`
   - `MSM_DB_NAME=maseno_marketplace`
   - `MSM_DB_USER=root`
   - `MSM_DB_PASS=your_password`
3. Optionally run `database/seed.php` to initialize categories and the admin account.

## Using Live Safaricom Daraja M-Pesa API
By default `MPESA_MODE` is `'simulation'`, which provides an interactive STK Push confirmation simulator locally. To use Safaricom's Daraja Sandbox or Production API, set these environment variables (or edit `config/config.php`):
- `MSM_MPESA_MODE=sandbox` (or `live`)
- `MSM_MPESA_CONSUMER_KEY=...`
- `MSM_MPESA_CONSUMER_SECRET=...`
- `MSM_MPESA_SHORTCODE=...`
- `MSM_MPESA_PASSKEY=...`
- `MSM_MPESA_CALLBACK_URL=https://your-domain/api/mpesa_callback.php`
- `MSM_MPESA_CALLBACK_SECRET=...`

## Running Automated Tests
```powershell
php -c .\php.ini .\tests\run_tests.php
```
