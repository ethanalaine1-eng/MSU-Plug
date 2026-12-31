<?php
/**
 * Public Seller Storefront, Rating Summary & Buyer Reviews
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/helpers.php';

$pdo = get_db();
$sellerId = (int)($_GET['id'] ?? 0);

$stmt = $pdo->prepare(
    "SELECT user_id, full_name, campus_location, bio, is_verified, is_away, role, status, created_at
     FROM users WHERE user_id = ? AND status = 'active' LIMIT 1"
);
$stmt->execute([$sellerId]);
$seller = $stmt->fetch();

if (!$seller) {
    http_response_code(404);
    $pageTitle = 'Seller Not Found';
    require_once __DIR__ . '/../includes/header.php';
    echo '<div class="container mt-2"><div class="empty-state"><h2>Seller Not Found</h2><a href="./" class="btn btn-primary">Back to Marketplace</a></div></div>';
    require_once __DIR__ . '/../includes/footer.php';
    exit;
}

$listStmt = $pdo->prepare(
    "SELECT p.*, c.category_name
     FROM products p
     JOIN categories c ON p.category_id = c.category_id
     WHERE p.seller_id = ? AND p.status != 'removed'
     ORDER BY p.created_at DESC"
);
$listStmt->execute([$sellerId]);
$listings = $listStmt->fetchAll();

$revStmt = $pdo->prepare(
    'SELECT r.*, u.full_name AS reviewer_name
     FROM reviews r
     JOIN users u ON r.reviewer_id = u.user_id
     WHERE r.seller_id = ?
     ORDER BY r.created_at DESC'
);
$revStmt->execute([$sellerId]);
$reviews = $revStmt->fetchAll();

$reviewCount = count($reviews);
$avgRating = $reviewCount > 0
    ? round(array_sum(array_column($reviews, 'rating')) / $reviewCount, 1)
    : null;

$trustBreakdown = seller_trust_breakdown($pdo, $sellerId);
$sellerName = pii_decrypt($seller['full_name']);
$pageTitle = $sellerName . ' — Seller Storefront';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="container mt-2">
    <div class="card mb-2">
        <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:1rem;">
            <div>
                <div style="display:flex; align-items:center; gap:0.6rem; flex-wrap:wrap;">
                    <h1 style="margin:0; font-size:1.5rem;"><?= e($sellerName) ?></h1>
                    <?= render_trust_badge_with_breakdown($trustBreakdown) ?>
                    <?php if ((int)$seller['is_verified'] === 1): ?>
                        <span class="verified-badge">&#10003; Verified Campus Seller</span>
                    <?php endif; ?>
                    <?php if ((int)($seller['is_away'] ?? 0) === 1): ?>
                        <span class="badge badge-warning">Away / Shop Paused</span>
                    <?php endif; ?>
                    <?php if ($avgRating !== null): ?>
                        <span class="badge badge-warning">&#9733; <?= number_format($avgRating, 1) ?> (<?= $reviewCount ?> review<?= $reviewCount === 1 ? '' : 's' ?>)</span>
                    <?php endif; ?>
                </div>
                <p class="text-muted" style="margin:0.3rem 0 0;">
                    Zone: <strong><?= e($seller['campus_location']) ?></strong> &bull;
                    Member since <?= date('M Y', (int)db_timestamp((string)$seller['created_at'])) ?> &bull;
                    <?= count($listings) ?> listing<?= count($listings) === 1 ? '' : 's' ?>
                </p>
                <?php if (!empty($seller['bio'])): ?>
                    <p style="margin:0.55rem 0 0;"><?= e($seller['bio']) ?></p>
                <?php endif; ?>
            </div>
            <a href="./" class="btn btn-outline">&larr; Back to Marketplace</a>
        </div>
    </div>

    <?php if ((int)($seller['is_away'] ?? 0) === 1): ?>
        <div class="alert alert-warning mb-2">
            <span>This seller currently has <strong>Away Mode</strong> enabled. Listings are paused until they return.</span>
        </div>
    <?php elseif (empty($listings)): ?>
        <div class="empty-state">
            <h3>No active listings yet</h3>
            <p>This seller has not posted any active items right now.</p>
        </div>
    <?php else: ?>
        <div class="product-grid">
            <?php foreach ($listings as $item): ?>
                <article class="product-card">
                    <a href="product?id=<?= (int)$item['product_id'] ?>" class="product-thumb">
                        <img src="<?= e(product_image_url($item['image_path'])) ?>" alt="<?= e($item['title']) ?>">
                        <span class="badge <?= status_badge_class($item['status']) ?> badge-status"><?= e($item['status']) ?></span>
                    </a>
                    <div class="product-body">
                        <span class="product-cat"><?= e($item['category_name']) ?> &bull; <?= e($item['product_condition']) ?></span>
                        <h3 class="product-title"><a href="product?id=<?= (int)$item['product_id'] ?>"><?= e($item['title']) ?></a></h3>
                        <div class="product-price"><?= format_kes($item['price']) ?></div>
                        <div class="product-meta">
                            <span><?= e($item['location']) ?></span>
                            <span><?= e(time_ago($item['created_at'])) ?></span>
                        </div>
                    </div>
                </article>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <section class="card mt-2">
        <h2 style="margin-top:0; font-size:1.2rem;">Buyer Reviews (<?= $reviewCount ?>)</h2>
        <?php if (empty($reviews)): ?>
            <p class="text-muted" style="margin-bottom:0;">No buyer reviews yet. Reviews appear after completed meetup orders.</p>
        <?php else: ?>
            <div style="display:flex; flex-direction:column; gap:0.85rem;">
                <?php foreach ($reviews as $rev): ?>
                    <div style="padding-bottom:0.85rem; border-bottom:1px solid #efede6;">
                        <div style="display:flex; justify-content:space-between; align-items:center; gap:0.5rem;">
                            <strong><?= e_pii($rev['reviewer_name']) ?></strong>
                            <span class="badge badge-warning">&#9733; <?= (int)$rev['rating'] ?>/5</span>
                        </div>
                        <?php if (!empty($rev['comment'])): ?>
                            <p style="margin:0.35rem 0 0.25rem; font-size:0.92rem;"><?= e($rev['comment']) ?></p>
                        <?php endif; ?>
                        <small class="text-muted"><?= e(time_ago($rev['created_at'])) ?></small>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
