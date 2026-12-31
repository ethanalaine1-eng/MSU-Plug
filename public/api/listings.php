<?php
/**
 * JSON API Endpoint for Product Search & Filtering
 */

declare(strict_types=1);

require_once __DIR__ . '/../../includes/db.php';
require_once __DIR__ . '/../../includes/auth.php';

send_security_headers();
header('Content-Type: application/json; charset=utf-8');

$pdo = get_db();
$q = mb_substr(trim((string)($_GET['q'] ?? '')), 0, 100);
$category = (int)($_GET['category'] ?? 0);
$location = trim((string)($_GET['location'] ?? ''));
if ($location !== '' && !in_array($location, CAMPUS_LOCATIONS, true)) {
    $location = '';
}

$where = ["p.status IN ('available', 'reserved')", "u.status = 'active'", 'COALESCE(u.is_away, 0) = 0'];
$params = [];

if ($q !== '') {
    $escapedQ = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q);
    $where[] = "(p.title LIKE ? ESCAPE '\\' OR p.description LIKE ? ESCAPE '\\')";
    $like = '%' . $escapedQ . '%';
    $params[] = $like;
    $params[] = $like;
}
if ($category > 0) {
    $where[] = 'p.category_id = ?';
    $params[] = $category;
}
if ($location !== '') {
    $where[] = 'p.location = ?';
    $params[] = $location;
}

$sql = "SELECT p.product_id, p.title, p.price, p.product_condition, p.location, p.status, p.image_path, p.created_at,
               c.category_name, u.full_name AS seller_name, u.is_verified AS seller_verified
        FROM products p
        JOIN categories c ON p.category_id = c.category_id
        JOIN users u ON p.seller_id = u.user_id
        WHERE " . implode(' AND ', $where) . "
        ORDER BY COALESCE(p.bumped_at, p.created_at) DESC, p.product_id DESC LIMIT 50";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$items = $stmt->fetchAll();

foreach ($items as &$it) {
    $it['seller_name'] = pii_decrypt($it['seller_name']);
}
unset($it);

echo json_encode([
    'count' => count($items),
    'items' => $items,
], JSON_UNESCAPED_SLASHES);
