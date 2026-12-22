<?php
/**
 * Saved / Watchlist Items Page
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/helpers.php';

$pdo = get_db();
$user = require_login();
$userId = (int)$user['user_id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $productId = (int)($_POST['product_id'] ?? 0);
    $pdo->prepare('DELETE FROM watchlist WHERE user_id = ? AND product_id = ?')->execute([$userId, $productId]);
    set_flash('info', 'Removed item from your saved list.');
    redirect_to('watchlist.php');
}

$stmt = $pdo->prepare(
    "SELECT p.*, c.category_name, u.full_name AS seller_name, u.is_verified AS seller_verified
     FROM watchlist w
     JOIN products p ON w.product_id = p.product_id
     JOIN categories c ON p.category_id = c.category_id
     JOIN users u ON p.seller_id = u.user_id
     WHERE w.user_id = ? AND p.status != 'removed'
     ORDER BY w.created_at DESC"
);
$stmt->execute([$userId]);
$savedItems = $stmt->fetchAll();

$pageTitle = 'Saved Items';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="container">
    <div class="page-head">
        <div>
            <h1>Saved Items</h1>
            <p class="text-muted" style="margin:0.2rem 0 0;">Listings you bookmarked to compare prices and follow up later.</p>
        </div>
        <a href="index.php#catalog" class="btn btn-outline">Browse More</a>
    </div>

    <?php if (empty($savedItems)): ?>
        <div class="empty-state">
            <h3>No saved items yet</h3>
            <p>Click &ldquo;Save Item&rdquo; on any product page to keep track of listings you are interested in.</p>
            <a href="index.php#catalog" class="btn btn-primary mt-1">Explore Marketplace</a>
        </div>
    <?php else: ?>
        <div class="product-grid">
            <?php foreach ($savedItems as $item): ?>
                <article class="product-card">
                    <a href="product.php?id=<?= (int)$item['product_id'] ?>" class="product-thumb">
                        <img src="<?= e(product_image_url($item['image_path'])) ?>" alt="<?= e($item['title']) ?>">
                        <span class="badge <?= status_badge_class($item['status']) ?> badge-status"><?= e($item['status']) ?></span>
                    </a>
                    <div class="product-body">
                        <span class="product-cat"><?= e($item['category_name']) ?> &bull; <?= e($item['product_condition']) ?></span>
                        <h3 class="product-title"><a href="product.php?id=<?= (int)$item['product_id'] ?>"><?= e($item['title']) ?></a></h3>
                        <div class="product-price"><?= format_kes($item['price']) ?></div>
                        <div class="product-meta">
                            <span><?= e($item['location']) ?></span>
                            <form method="post" action="watchlist.php" style="margin:0;">
                                <?= csrf_field() ?>
                                <input type="hidden" name="product_id" value="<?= (int)$item['product_id'] ?>">
                                <button type="submit" class="btn btn-sm btn-outline" style="padding:0.2rem 0.55rem; font-size:0.75rem;">Remove</button>
                            </form>
                        </div>
                    </div>
                </article>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
