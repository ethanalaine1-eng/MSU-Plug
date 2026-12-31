<?php
/**
 * Database Connection & Bootstrapper (PDO)
 * Supports SQLite (default local) and MySQL (production/XAMPP)
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

function get_db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        cleanup_orphaned_records($pdo);

        return $pdo;
    }

    if (DB_DRIVER === 'mysql') {
        $dsn = sprintf(
            'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
            MYSQL_HOST,
            MYSQL_PORT,
            MYSQL_DB
        );
        $pdo = new PDO($dsn, MYSQL_USER, MYSQL_PASS, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        // Keep MySQL session timestamps in UTC to match SQLite CURRENT_TIMESTAMP & PHP gmdate()
        $pdo->exec("SET time_zone = '+00:00'");

        // Auto-initialize tables and seed admin/categories on fresh MySQL databases (e.g. InfinityFree)
        $hasUsersTable = (bool)$pdo->query("SHOW TABLES LIKE 'users'")->fetchColumn();
        if (!$hasUsersTable) {
            $schemaSql = (string)file_get_contents(__DIR__ . '/../database/schema.mysql.sql');
            $schemaSql = (string)preg_replace('/^\s*--.*$/m', '', $schemaSql);
            foreach (explode(';', $schemaSql) as $statement) {
                $stmt = trim($statement);
                if ($stmt !== '') {
                    $pdo->exec($stmt);
                }
            }
        }
        $catCount = (int)$pdo->query('SELECT COUNT(*) FROM categories')->fetchColumn();
        if ($catCount === 0) {
            require_once __DIR__ . '/../database/seed.php';
            seed_database($pdo);
        }

        // Ensure remember_tokens and order anti-bypass columns exist on already-deployed InfinityFree/MySQL databases
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS remember_tokens (
                token_id INT AUTO_INCREMENT PRIMARY KEY,
                user_id INT NOT NULL,
                token_hash VARCHAR(64) NOT NULL UNIQUE,
                expires_at DATETIME NOT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                CONSTRAINT fk_remember_user FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE CASCADE,
                INDEX idx_remember_user (user_id),
                INDEX idx_remember_expires (expires_at)
            ) ENGINE=InnoDB"
        );
        if (!$pdo->query("SHOW COLUMNS FROM orders LIKE 'payment_method'")->fetch()) {
            $pdo->exec("ALTER TABLE orders ADD COLUMN payment_method VARCHAR(24) NOT NULL DEFAULT 'unpaid' AFTER payment_status");
        }
        if (!$pdo->query("SHOW COLUMNS FROM orders LIKE 'meetup_code'")->fetch()) {
            $pdo->exec("ALTER TABLE orders ADD COLUMN meetup_code VARCHAR(12) NULL AFTER payment_method");
        }
        if (!$pdo->query("SHOW COLUMNS FROM orders LIKE 'completed_at'")->fetch()) {
            $pdo->exec("ALTER TABLE orders ADD COLUMN completed_at DATETIME NULL AFTER meetup_code");
        }
        if (!$pdo->query("SHOW COLUMNS FROM users LIKE 'email_verified'")->fetch()) {
            $pdo->exec("ALTER TABLE users ADD COLUMN email_verified TINYINT(1) NOT NULL DEFAULT 1 AFTER is_verified");
            $pdo->exec("ALTER TABLE users MODIFY COLUMN email_verified TINYINT(1) NOT NULL DEFAULT 0");
        }
        if (!$pdo->query("SHOW COLUMNS FROM users LIKE 'is_primary_admin'")->fetch()) {
            $pdo->exec("ALTER TABLE users ADD COLUMN is_primary_admin TINYINT(1) NOT NULL DEFAULT 0 AFTER email_verified");
        }
        if ((int)$pdo->query('SELECT COUNT(*) FROM users WHERE is_primary_admin = 1')->fetchColumn() === 0) {
            $pdo->exec("UPDATE users SET is_primary_admin = 1 WHERE role = 'admin' ORDER BY user_id ASC LIMIT 1");
        }
        if (!$pdo->query("SHOW COLUMNS FROM users LIKE 'is_away'")->fetch()) {
            $pdo->exec("ALTER TABLE users ADD COLUMN is_away TINYINT(1) NOT NULL DEFAULT 0 AFTER is_primary_admin");
        }
        if (!$pdo->query("SHOW COLUMNS FROM users LIKE 'notify_toasts'")->fetch()) {
            $pdo->exec("ALTER TABLE users ADD COLUMN notify_toasts TINYINT(1) NOT NULL DEFAULT 1 AFTER is_away");
        }
        if (!$pdo->query("SHOW COLUMNS FROM users LIKE 'notify_push'")->fetch()) {
            $pdo->exec("ALTER TABLE users ADD COLUMN notify_push TINYINT(1) NOT NULL DEFAULT 1 AFTER notify_toasts");
        }
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS email_verifications (
                verification_id INT AUTO_INCREMENT PRIMARY KEY,
                user_id INT NOT NULL UNIQUE,
                code_hash VARCHAR(64) NOT NULL,
                attempts INT NOT NULL DEFAULT 0,
                expires_at DATETIME NOT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                CONSTRAINT fk_email_verify_user FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE CASCADE,
                INDEX idx_email_verify_expires (expires_at)
            ) ENGINE=InnoDB"
        );
        if (!$pdo->query("SHOW COLUMNS FROM products LIKE 'stock_qty'")->fetch()) {
            $pdo->exec("ALTER TABLE products ADD COLUMN stock_qty INT NOT NULL DEFAULT 1 AFTER status");
        }
        if (!$pdo->query("SHOW COLUMNS FROM products LIKE 'bumped_at'")->fetch()) {
            $pdo->exec("ALTER TABLE products ADD COLUMN bumped_at DATETIME NULL AFTER stock_qty");
        }
        if (!$pdo->query("SHOW COLUMNS FROM products LIKE 'pickup_place'")->fetch()) {
            $pdo->exec("ALTER TABLE products ADD COLUMN pickup_place VARCHAR(160) NULL AFTER location");
        }
        if (!$pdo->query("SHOW COLUMNS FROM reports LIKE 'reported_user_id'")->fetch()) {
            $pdo->exec("ALTER TABLE reports ADD COLUMN reported_user_id INT NULL AFTER product_id");
        }
        if (!$pdo->query("SHOW COLUMNS FROM reports LIKE 'inquiry_id'")->fetch()) {
            $pdo->exec("ALTER TABLE reports ADD COLUMN inquiry_id INT NULL AFTER reported_user_id");
        }
        $repProdCol = $pdo->query("SHOW COLUMNS FROM reports LIKE 'product_id'")->fetch();
        if ($repProdCol && strtoupper((string)($repProdCol['Null'] ?? 'YES')) === 'NO') {
            try {
                $pdo->exec('ALTER TABLE reports DROP FOREIGN KEY fk_reports_product');
            } catch (Throwable $e) {
                // Ignore if FK name differs or does not exist
            }
            $pdo->exec('ALTER TABLE reports MODIFY COLUMN product_id INT NULL');
        }
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS password_resets (
                reset_id INT AUTO_INCREMENT PRIMARY KEY,
                user_id INT NOT NULL UNIQUE,
                code_hash VARCHAR(64) NOT NULL,
                attempts INT NOT NULL DEFAULT 0,
                expires_at DATETIME NOT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                CONSTRAINT fk_pw_reset_user FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE CASCADE,
                INDEX idx_pw_reset_expires (expires_at)
            ) ENGINE=InnoDB"
        );
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS user_blocks (
                block_id INT AUTO_INCREMENT PRIMARY KEY,
                blocker_id INT NOT NULL,
                blocked_id INT NOT NULL,
                inquiry_id INT NULL,
                reason VARCHAR(160) NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_user_block (blocker_id, blocked_id),
                CONSTRAINT fk_block_blocker FOREIGN KEY (blocker_id) REFERENCES users(user_id) ON DELETE CASCADE,
                CONSTRAINT fk_block_blocked FOREIGN KEY (blocked_id) REFERENCES users(user_id) ON DELETE CASCADE,
                INDEX idx_block_pair (blocker_id, blocked_id)
            ) ENGINE=InnoDB"
        );
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS verification_requests (
                request_id INT AUTO_INCREMENT PRIMARY KEY,
                user_id INT NOT NULL,
                campus_ref VARCHAR(120) NOT NULL,
                business_name VARCHAR(120) NULL,
                notes TEXT NULL,
                status ENUM('pending', 'approved', 'rejected') NOT NULL DEFAULT 'pending',
                admin_note VARCHAR(255) NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                reviewed_at DATETIME NULL,
                CONSTRAINT fk_verify_req_user FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE CASCADE,
                INDEX idx_verify_req_status (status, created_at)
            ) ENGINE=InnoDB"
        );
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS admin_action_requests (
                request_id INT AUTO_INCREMENT PRIMARY KEY,
                target_user_id INT NOT NULL,
                requested_by INT NOT NULL,
                action_type ENUM('suspend', 'delete') NOT NULL,
                reason VARCHAR(255) NULL,
                report_id INT NULL,
                status ENUM('pending', 'approved', 'rejected') NOT NULL DEFAULT 'pending',
                reviewed_by INT NULL,
                admin_note VARCHAR(255) NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                reviewed_at DATETIME NULL,
                CONSTRAINT fk_action_req_target FOREIGN KEY (target_user_id) REFERENCES users(user_id) ON DELETE CASCADE,
                CONSTRAINT fk_action_req_by FOREIGN KEY (requested_by) REFERENCES users(user_id) ON DELETE CASCADE,
                INDEX idx_action_req_status (status, created_at)
            ) ENGINE=InnoDB"
        );
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS email_change_requests (
                change_id INT AUTO_INCREMENT PRIMARY KEY,
                user_id INT NOT NULL UNIQUE,
                new_email VARCHAR(255) NOT NULL,
                new_email_hash VARCHAR(64) NOT NULL,
                code_hash VARCHAR(64) NOT NULL,
                attempts INT NOT NULL DEFAULT 0,
                expires_at DATETIME NOT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                CONSTRAINT fk_email_chg_user FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE CASCADE,
                INDEX idx_email_chg_expires (expires_at)
            ) ENGINE=InnoDB"
        );
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS order_returns (
                return_id INT AUTO_INCREMENT PRIMARY KEY,
                order_id INT NOT NULL UNIQUE,
                buyer_id INT NOT NULL,
                seller_id INT NOT NULL,
                reason VARCHAR(120) NOT NULL,
                details TEXT NULL,
                pickup_place VARCHAR(160) NOT NULL,
                status ENUM('requested', 'approved', 'rejected', 'returned') NOT NULL DEFAULT 'requested',
                seller_response VARCHAR(255) NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                resolved_at DATETIME NULL,
                CONSTRAINT fk_return_order FOREIGN KEY (order_id) REFERENCES orders(order_id) ON DELETE CASCADE,
                CONSTRAINT fk_return_buyer FOREIGN KEY (buyer_id) REFERENCES users(user_id) ON DELETE CASCADE,
                CONSTRAINT fk_return_seller FOREIGN KEY (seller_id) REFERENCES users(user_id) ON DELETE CASCADE,
                INDEX idx_return_status (status, created_at)
            ) ENGINE=InnoDB"
        );

        cleanup_orphaned_records($pdo);

        return $pdo;
    }

    $dbDir = dirname(SQLITE_PATH);
    if (!is_dir($dbDir)) {
        mkdir($dbDir, 0775, true);
    }

    $needsInit = !file_exists(SQLITE_PATH) || filesize(SQLITE_PATH) === 0;
    $pdo = new PDO('sqlite:' . SQLITE_PATH, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $pdo->exec('PRAGMA foreign_keys = ON;');

    if ($needsInit) {
        $schemaSql = file_get_contents(__DIR__ . '/../database/schema.sqlite.sql');
        $pdo->exec($schemaSql);
        require_once __DIR__ . '/../database/seed.php';
        seed_database($pdo);
    } else {
        // Ensure newer tables exist on existing prototype databases
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS orders (
                order_id INTEGER PRIMARY KEY AUTOINCREMENT,
                buyer_id INTEGER NOT NULL,
                seller_id INTEGER NOT NULL,
                product_id INTEGER NOT NULL,
                agreed_price REAL NOT NULL,
                meetup_location TEXT NOT NULL DEFAULT 'Main Gate / Student Center',
                notes TEXT,
                status TEXT NOT NULL DEFAULT 'pending' CHECK (status IN ('pending', 'confirmed', 'completed', 'cancelled')),
                payment_status TEXT NOT NULL DEFAULT 'unpaid' CHECK (payment_status IN ('unpaid', 'pending', 'paid')),
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                FOREIGN KEY (buyer_id) REFERENCES users(user_id) ON DELETE CASCADE,
                FOREIGN KEY (seller_id) REFERENCES users(user_id) ON DELETE CASCADE,
                FOREIGN KEY (product_id) REFERENCES products(product_id) ON DELETE CASCADE
            )"
        );
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS login_attempts (
                attempt_key TEXT PRIMARY KEY,
                attempts INTEGER NOT NULL DEFAULT 0,
                first_attempt_at INTEGER NOT NULL,
                locked_until INTEGER NOT NULL DEFAULT 0
            )"
        );
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS reviews (
                review_id INTEGER PRIMARY KEY AUTOINCREMENT,
                order_id INTEGER NOT NULL UNIQUE,
                reviewer_id INTEGER NOT NULL,
                seller_id INTEGER NOT NULL,
                rating INTEGER NOT NULL CHECK (rating BETWEEN 1 AND 5),
                comment TEXT,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                FOREIGN KEY (order_id) REFERENCES orders(order_id) ON DELETE CASCADE,
                FOREIGN KEY (reviewer_id) REFERENCES users(user_id) ON DELETE CASCADE,
                FOREIGN KEY (seller_id) REFERENCES users(user_id) ON DELETE CASCADE
            )"
        );
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS watchlist (
                user_id INTEGER NOT NULL,
                product_id INTEGER NOT NULL,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (user_id, product_id),
                FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE CASCADE,
                FOREIGN KEY (product_id) REFERENCES products(product_id) ON DELETE CASCADE
            )"
        );
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS mpesa_transactions (
                transaction_id INTEGER PRIMARY KEY AUTOINCREMENT,
                order_id INTEGER NOT NULL,
                buyer_id INTEGER NOT NULL,
                seller_id INTEGER NOT NULL,
                product_id INTEGER NOT NULL,
                phone_number TEXT NOT NULL,
                amount REAL NOT NULL,
                merchant_request_id TEXT NOT NULL,
                checkout_request_id TEXT NOT NULL UNIQUE,
                mpesa_receipt_number TEXT,
                result_code INTEGER,
                result_desc TEXT,
                mode TEXT NOT NULL DEFAULT 'simulation',
                status TEXT NOT NULL DEFAULT 'pending' CHECK (status IN ('pending', 'paid', 'failed', 'cancelled')),
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                FOREIGN KEY (order_id) REFERENCES orders(order_id) ON DELETE CASCADE,
                FOREIGN KEY (buyer_id) REFERENCES users(user_id) ON DELETE CASCADE,
                FOREIGN KEY (seller_id) REFERENCES users(user_id) ON DELETE CASCADE,
                FOREIGN KEY (product_id) REFERENCES products(product_id) ON DELETE CASCADE
            )"
        );

        // Migrate existing orders table if payment_status, payment_method, or meetup_code columns are missing
        $cols = $pdo->query('PRAGMA table_info(orders)')->fetchAll();
        $colNames = array_map(static fn(array $c): string => (string)($c['name'] ?? ''), $cols);
        if (!in_array('payment_status', $colNames, true)) {
            $pdo->exec("ALTER TABLE orders ADD COLUMN payment_status TEXT NOT NULL DEFAULT 'unpaid'");
        }
        if (!in_array('payment_method', $colNames, true)) {
            $pdo->exec("ALTER TABLE orders ADD COLUMN payment_method TEXT NOT NULL DEFAULT 'unpaid'");
        }
        if (!in_array('meetup_code', $colNames, true)) {
            $pdo->exec("ALTER TABLE orders ADD COLUMN meetup_code TEXT");
        }
        if (!in_array('completed_at', $colNames, true)) {
            $pdo->exec("ALTER TABLE orders ADD COLUMN completed_at DATETIME");
        }
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS product_images (
                image_id INTEGER PRIMARY KEY AUTOINCREMENT,
                product_id INTEGER NOT NULL,
                image_path TEXT NOT NULL,
                sort_order INTEGER NOT NULL DEFAULT 0,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                FOREIGN KEY (product_id) REFERENCES products(product_id) ON DELETE CASCADE
            )"
        );
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS remember_tokens (
                token_id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL,
                token_hash TEXT NOT NULL UNIQUE,
                expires_at DATETIME NOT NULL,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE CASCADE
            )"
        );

        // Migrate existing users table so legacy accounts remain verified while new ones start unverified
        $userCols = $pdo->query('PRAGMA table_info(users)')->fetchAll();
        $userColNames = array_map(static fn(array $c): string => (string)($c['name'] ?? ''), $userCols);
        if (!in_array('email_verified', $userColNames, true)) {
            $pdo->exec("ALTER TABLE users ADD COLUMN email_verified INTEGER NOT NULL DEFAULT 1");
        }
        if (!in_array('is_primary_admin', $userColNames, true)) {
            $pdo->exec("ALTER TABLE users ADD COLUMN is_primary_admin INTEGER NOT NULL DEFAULT 0");
        }
        if ((int)$pdo->query('SELECT COUNT(*) FROM users WHERE is_primary_admin = 1')->fetchColumn() === 0) {
            $pdo->exec("UPDATE users SET is_primary_admin = 1 WHERE user_id = (SELECT user_id FROM users WHERE role = 'admin' ORDER BY user_id ASC LIMIT 1)");
        }
        if (!in_array('is_away', $userColNames, true)) {
            $pdo->exec("ALTER TABLE users ADD COLUMN is_away INTEGER NOT NULL DEFAULT 0");
        }
        if (!in_array('notify_toasts', $userColNames, true)) {
            $pdo->exec("ALTER TABLE users ADD COLUMN notify_toasts INTEGER NOT NULL DEFAULT 1");
        }
        if (!in_array('notify_push', $userColNames, true)) {
            $pdo->exec("ALTER TABLE users ADD COLUMN notify_push INTEGER NOT NULL DEFAULT 1");
        }
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS email_verifications (
                verification_id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL UNIQUE,
                code_hash TEXT NOT NULL,
                attempts INTEGER NOT NULL DEFAULT 0,
                expires_at DATETIME NOT NULL,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE CASCADE
            )"
        );

        $prodCols = $pdo->query('PRAGMA table_info(products)')->fetchAll();
        $prodColNames = array_map(static fn(array $c): string => (string)($c['name'] ?? ''), $prodCols);
        if (!in_array('stock_qty', $prodColNames, true)) {
            $pdo->exec("ALTER TABLE products ADD COLUMN stock_qty INTEGER NOT NULL DEFAULT 1");
        }
        if (!in_array('bumped_at', $prodColNames, true)) {
            $pdo->exec("ALTER TABLE products ADD COLUMN bumped_at DATETIME");
        }
        if (!in_array('pickup_place', $prodColNames, true)) {
            $pdo->exec("ALTER TABLE products ADD COLUMN pickup_place TEXT");
        }
        $repCols = $pdo->query('PRAGMA table_info(reports)')->fetchAll();
        $repColNames = array_map(static fn(array $c): string => (string)($c['name'] ?? ''), $repCols);
        if (!in_array('reported_user_id', $repColNames, true)) {
            $pdo->exec("ALTER TABLE reports ADD COLUMN reported_user_id INTEGER");
        }
        if (!in_array('inquiry_id', $repColNames, true)) {
            $pdo->exec("ALTER TABLE reports ADD COLUMN inquiry_id INTEGER");
        }
        $repProdNotNull = false;
        foreach ($repCols as $rc) {
            if (($rc['name'] ?? '') === 'product_id' && (int)($rc['notnull'] ?? 0) === 1) {
                $repProdNotNull = true;
                break;
            }
        }
        if ($repProdNotNull) {
            $pdo->exec('PRAGMA foreign_keys = OFF');
            $pdo->exec(
                "CREATE TABLE reports_new (
                    report_id INTEGER PRIMARY KEY AUTOINCREMENT,
                    reporter_id INTEGER NOT NULL,
                    product_id INTEGER,
                    reported_user_id INTEGER,
                    inquiry_id INTEGER,
                    reason TEXT NOT NULL,
                    details TEXT,
                    status TEXT NOT NULL DEFAULT 'pending' CHECK (status IN ('pending', 'reviewed', 'resolved', 'dismissed')),
                    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                    FOREIGN KEY (reporter_id) REFERENCES users(user_id) ON DELETE CASCADE,
                    FOREIGN KEY (product_id) REFERENCES products(product_id) ON DELETE SET NULL
                )"
            );
            $pdo->exec('INSERT INTO reports_new (report_id, reporter_id, product_id, reported_user_id, inquiry_id, reason, details, status, created_at) SELECT report_id, reporter_id, product_id, reported_user_id, inquiry_id, reason, details, status, created_at FROM reports');
            $pdo->exec('DROP TABLE reports');
            $pdo->exec('ALTER TABLE reports_new RENAME TO reports');
            $pdo->exec('PRAGMA foreign_keys = ON');
        }
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS password_resets (
                reset_id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL UNIQUE,
                code_hash TEXT NOT NULL,
                attempts INTEGER NOT NULL DEFAULT 0,
                expires_at DATETIME NOT NULL,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE CASCADE
            )"
        );
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS user_blocks (
                block_id INTEGER PRIMARY KEY AUTOINCREMENT,
                blocker_id INTEGER NOT NULL,
                blocked_id INTEGER NOT NULL,
                inquiry_id INTEGER,
                reason TEXT,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                UNIQUE (blocker_id, blocked_id),
                FOREIGN KEY (blocker_id) REFERENCES users(user_id) ON DELETE CASCADE,
                FOREIGN KEY (blocked_id) REFERENCES users(user_id) ON DELETE CASCADE
            )"
        );
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS verification_requests (
                request_id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL,
                campus_ref TEXT NOT NULL,
                business_name TEXT,
                notes TEXT,
                status TEXT NOT NULL DEFAULT 'pending' CHECK (status IN ('pending', 'approved', 'rejected')),
                admin_note TEXT,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                reviewed_at DATETIME,
                FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE CASCADE
            )"
        );
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS admin_action_requests (
                request_id INTEGER PRIMARY KEY AUTOINCREMENT,
                target_user_id INTEGER NOT NULL,
                requested_by INTEGER NOT NULL,
                action_type TEXT NOT NULL CHECK (action_type IN ('suspend', 'delete')),
                reason TEXT,
                report_id INTEGER,
                status TEXT NOT NULL DEFAULT 'pending' CHECK (status IN ('pending', 'approved', 'rejected')),
                reviewed_by INTEGER,
                admin_note TEXT,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                reviewed_at DATETIME,
                FOREIGN KEY (target_user_id) REFERENCES users(user_id) ON DELETE CASCADE,
                FOREIGN KEY (requested_by) REFERENCES users(user_id) ON DELETE CASCADE
            )"
        );
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS email_change_requests (
                change_id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL UNIQUE,
                new_email TEXT NOT NULL,
                new_email_hash TEXT NOT NULL,
                code_hash TEXT NOT NULL,
                attempts INTEGER NOT NULL DEFAULT 0,
                expires_at DATETIME NOT NULL,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE CASCADE
            )"
        );
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS order_returns (
                return_id INTEGER PRIMARY KEY AUTOINCREMENT,
                order_id INTEGER NOT NULL UNIQUE,
                buyer_id INTEGER NOT NULL,
                seller_id INTEGER NOT NULL,
                reason TEXT NOT NULL,
                details TEXT,
                pickup_place TEXT NOT NULL,
                status TEXT NOT NULL DEFAULT 'requested' CHECK (status IN ('requested', 'approved', 'rejected', 'returned')),
                seller_response TEXT,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                resolved_at DATETIME,
                FOREIGN KEY (order_id) REFERENCES orders(order_id) ON DELETE CASCADE,
                FOREIGN KEY (buyer_id) REFERENCES users(user_id) ON DELETE CASCADE,
                FOREIGN KEY (seller_id) REFERENCES users(user_id) ON DELETE CASCADE
            )"
        );
    }

    cleanup_orphaned_records($pdo);

    return $pdo;
}

/**
 * Removes child rows left behind by deleted users or listings (protects SQLite/MyISAM deployments without FK cascade).
 */
function cleanup_orphaned_records(PDO $pdo): void
{
    $pdo->exec('DELETE FROM products WHERE NOT EXISTS (SELECT 1 FROM users u WHERE u.user_id = products.seller_id)');
    $pdo->exec('DELETE FROM orders WHERE NOT EXISTS (SELECT 1 FROM users u WHERE u.user_id = orders.buyer_id) OR NOT EXISTS (SELECT 1 FROM users u WHERE u.user_id = orders.seller_id) OR NOT EXISTS (SELECT 1 FROM products p WHERE p.product_id = orders.product_id)');
    $pdo->exec('DELETE FROM mpesa_transactions WHERE NOT EXISTS (SELECT 1 FROM users u WHERE u.user_id = mpesa_transactions.buyer_id) OR NOT EXISTS (SELECT 1 FROM users u WHERE u.user_id = mpesa_transactions.seller_id) OR NOT EXISTS (SELECT 1 FROM products p WHERE p.product_id = mpesa_transactions.product_id) OR NOT EXISTS (SELECT 1 FROM orders o WHERE o.order_id = mpesa_transactions.order_id)');
    $pdo->exec('DELETE FROM inquiries WHERE NOT EXISTS (SELECT 1 FROM users u WHERE u.user_id = inquiries.buyer_id) OR NOT EXISTS (SELECT 1 FROM products p WHERE p.product_id = inquiries.product_id)');
    $pdo->exec('DELETE FROM messages WHERE NOT EXISTS (SELECT 1 FROM inquiries i WHERE i.inquiry_id = messages.inquiry_id) OR NOT EXISTS (SELECT 1 FROM users u WHERE u.user_id = messages.sender_id) OR NOT EXISTS (SELECT 1 FROM users u WHERE u.user_id = messages.receiver_id)');
    $pdo->exec('DELETE FROM reviews WHERE NOT EXISTS (SELECT 1 FROM orders o WHERE o.order_id = reviews.order_id) OR NOT EXISTS (SELECT 1 FROM users u WHERE u.user_id = reviews.reviewer_id) OR NOT EXISTS (SELECT 1 FROM users u WHERE u.user_id = reviews.seller_id)');
    $pdo->exec('DELETE FROM reports WHERE NOT EXISTS (SELECT 1 FROM users u WHERE u.user_id = reports.reporter_id) OR (product_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM products p WHERE p.product_id = reports.product_id))');
    $pdo->exec('DELETE FROM watchlist WHERE NOT EXISTS (SELECT 1 FROM users u WHERE u.user_id = watchlist.user_id) OR NOT EXISTS (SELECT 1 FROM products p WHERE p.product_id = watchlist.product_id)');
    $pdo->exec('DELETE FROM product_images WHERE NOT EXISTS (SELECT 1 FROM products p WHERE p.product_id = product_images.product_id)');
    $pdo->exec('DELETE FROM remember_tokens WHERE NOT EXISTS (SELECT 1 FROM users u WHERE u.user_id = remember_tokens.user_id)');
    $pdo->exec('DELETE FROM email_verifications WHERE NOT EXISTS (SELECT 1 FROM users u WHERE u.user_id = email_verifications.user_id)');
    $pdo->exec('DELETE FROM password_resets WHERE NOT EXISTS (SELECT 1 FROM users u WHERE u.user_id = password_resets.user_id)');
    $pdo->exec('DELETE FROM user_blocks WHERE NOT EXISTS (SELECT 1 FROM users u WHERE u.user_id = user_blocks.blocker_id) OR NOT EXISTS (SELECT 1 FROM users u WHERE u.user_id = user_blocks.blocked_id)');
    $pdo->exec('DELETE FROM verification_requests WHERE NOT EXISTS (SELECT 1 FROM users u WHERE u.user_id = verification_requests.user_id)');
    $pdo->exec('DELETE FROM admin_action_requests WHERE NOT EXISTS (SELECT 1 FROM users u WHERE u.user_id = admin_action_requests.target_user_id) OR NOT EXISTS (SELECT 1 FROM users u WHERE u.user_id = admin_action_requests.requested_by)');
    $pdo->exec('DELETE FROM email_change_requests WHERE NOT EXISTS (SELECT 1 FROM users u WHERE u.user_id = email_change_requests.user_id)');
    $pdo->exec('DELETE FROM order_returns WHERE NOT EXISTS (SELECT 1 FROM orders o WHERE o.order_id = order_returns.order_id) OR NOT EXISTS (SELECT 1 FROM users u WHERE u.user_id = order_returns.buyer_id) OR NOT EXISTS (SELECT 1 FROM users u WHERE u.user_id = order_returns.seller_id)');
}
