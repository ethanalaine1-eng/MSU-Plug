<?php
/**
 * Database Seeder for MSU Plug
 * Seeds the core campus categories and the single primary Administrator account.
 * No demo accounts or fake listings are created.
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/crypto.php';

function seed_database(PDO $pdo): void
{
    // 1. Seed Categories (idempotent)
    $existingCats = (int)$pdo->query('SELECT COUNT(*) FROM categories')->fetchColumn();
    if ($existingCats === 0) {
        $categories = [
            ['Books & Textbooks', 'Course textbooks, revision manuals, novels & past papers', 'book'],
            ['Electronics & Accessories', 'Laptops, phones, chargers, earphones, calculators & adapters', 'laptop'],
            ['Hostel & Furniture', 'Mattresses, study desks, chairs, gas cookers, curtains & buckets', 'home'],
            ['Fashion & Clothing', 'Jackets, sneakers, hoodies, bags & casual wear', 'shirt'],
            ['Food & Commodities', 'Fresh snacks, groceries, meal deliveries & campus supplies', 'utensils'],
            ['Stationery & Printing', 'Notebooks, drawing instruments, printing & binding services', 'pen'],
            ['Services & Accommodation', 'Hostel rooms, laptop repair, tutoring & photography', 'briefcase'],
        ];

        $catStmt = $pdo->prepare('INSERT INTO categories (category_name, description, icon) VALUES (?, ?, ?)');
        foreach ($categories as $cat) {
            $catStmt->execute($cat);
        }
    }

    // 2. Seed Sole Primary Administrator Account (no demo accounts)
    $existingUsers = (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
    if ($existingUsers === 0) {
        $adminEmail = 'mashmellow2024@gmail.com';
        $adminName  = 'Mash Mellow';
        $adminPhone = '0700 000 000';
        // Pre-computed bcrypt hash of the administrator password
        $adminPasswordHash = '$2y$10$VXplpvB2rOyd8fK6/Q0tr.7shkUfVh4ysNd3c3pKs7Qa5RovyD9vy';

        $stmt = $pdo->prepare(
            'INSERT INTO users (full_name, email, email_hash, username_hash, phone, password_hash, role, status, campus_location, bio, is_verified, email_verified)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            pii_encrypt($adminName),
            pii_encrypt($adminEmail),
            hash_identifier($adminEmail),
            hash_identifier($adminName),
            pii_encrypt($adminPhone),
            $adminPasswordHash,
            'admin',
            'active',
            'Siriba Campus',
            'Primary Platform Administrator',
            1,
            1,
        ]);
    }
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    require_once __DIR__ . '/../includes/db.php';
    $pdo = get_db();
    seed_database($pdo);
    echo "Database seeded successfully.\n";
}
