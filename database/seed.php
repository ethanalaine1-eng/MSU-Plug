<?php
/**
 * Database Seeder for MSU Plug
 * Seeds the core campus categories cleanly with zero hardcoded user/admin credentials.
 * The first registered account on a fresh database becomes the Platform Administrator.
 */

declare(strict_types=1);

function seed_database(PDO $pdo): void
{
    // Seed Categories (idempotent)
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
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    require_once __DIR__ . '/../includes/db.php';
    $pdo = get_db();
    seed_database($pdo);
    echo "Database seeded successfully.\n";
}
