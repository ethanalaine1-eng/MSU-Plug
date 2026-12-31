<?php
/**
 * Seller Dashboard
 * Manage product listings, track status (available/reserved/sold), and monitor enquiries.
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/helpers.php';

$pdo = get_db();
$user = require_login();
$userId = (int)$user['user_id'];

// Handle listing status update or removal
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';
    $productId = (int)($_POST['product_id'] ?? 0);

    $ownerCheck = $pdo->prepare('SELECT seller_id, title, status, bumped_at FROM products WHERE product_id = ? LIMIT 1');
    $ownerCheck->execute([$productId]);
    $item = $ownerCheck->fetch();

    if (!$item || ((int)$item['seller_id'] !== $userId && $user['role'] !== 'admin')) {
        set_flash('error', 'Listing not found or permission denied.');
        redirect_to('dashboard');
    }

    if ($action === 'update_status') {
        $newStatus = (string)($_POST['status'] ?? '');
        if (in_array($newStatus, ['available', 'reserved', 'sold'], true)) {
            $upd = $pdo->prepare('UPDATE products SET status = ? WHERE product_id = ?');
            $upd->execute([$newStatus, $productId]);
            set_flash('success', 'Updated "' . $item['title'] . '" status to ' . ucfirst($newStatus) . '.');
        }
        redirect_to('dashboard');
    }

    if ($action === 'bump_listing') {
        if ($item['status'] !== 'available') {
            set_flash('warning', 'Only available listings can be bumped to the top.');
            redirect_to('dashboard');
        }
        $lastBumpTs = !empty($item['bumped_at']) ? db_timestamp((string)$item['bumped_at']) : false;
        if ($lastBumpTs !== false && (time() - $lastBumpTs) < 86400) {
            $hoursLeft = max(1, (int)ceil((86400 - (time() - $lastBumpTs)) / 3600));
            set_flash('warning', "You can bump \"{$item['title']}\" again in {$hoursLeft} hour(s).");
            redirect_to('dashboard');
        }
        $pdo->prepare('UPDATE products SET bumped_at = ? WHERE product_id = ?')->execute([gmdate('Y-m-d H:i:s'), $productId]);
        set_flash('success', '"' . $item['title'] . '" bumped to the top of Browse!');
        redirect_to('dashboard');
    }

    if ($action === 'delete_listing') {
        $del = $pdo->prepare("UPDATE products SET status = 'removed' WHERE product_id = ?");
        $del->execute([$productId]);
        set_flash('info', 'Listing "' . $item['title'] . '" has been removed.');
        redirect_to('dashboard');
    }
}

$listingsStmt = $pdo->prepare(
    "SELECT p.*, c.category_name,
            (SELECT COUNT(*) FROM inquiries i WHERE i.product_id = p.product_id) AS inquiry_count
     FROM products p
     JOIN categories c ON p.category_id = c.category_id
     WHERE p.seller_id = ? AND p.status != 'removed'
     ORDER BY COALESCE(p.bumped_at, p.created_at) DESC, p.product_id DESC"
);
$listingsStmt->execute([$userId]);
$listings = $listingsStmt->fetchAll();

$stats = ['available' => 0, 'reserved' => 0, 'sold' => 0, 'inquiries' => 0];
foreach ($listings as $row) {
    if (isset($stats[$row['status']])) {
        $stats[$row['status']]++;
    }
    $stats['inquiries'] += (int)$row['inquiry_count'];
}

$pageTitle = 'My Listings';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="container">
    <div class="page-head">
        <div>
            <h1>My Listings</h1>
            <p class="text-muted" style="margin:0.2rem 0 0;">
                Manage items you&rsquo;ve posted or update availability as items sell.
                <?php if ((int)$user['is_verified'] === 1): ?>
                    <span class="verified-badge">&#10003; Verified</span>
                <?php endif; ?>
            </p>
        </div>
        <div style="display:flex; gap:0.6rem; flex-wrap:wrap;">
            <a href="orders" class="btn btn-outline">Orders &amp; M-Pesa</a>
            <a href="messages" class="btn btn-outline">Enquiries Inbox</a>
            <a href="settings" class="btn btn-outline">Settings</a>
            <a href="listing_form" class="btn btn-accent">+ Sell an Item</a>
        </div>
    </div>

    <?php if ((int)($user['is_away'] ?? 0) === 1): ?>
        <div class="alert alert-warning mb-2">
            <span><strong>Seller Away Mode is ON:</strong> Your listings are temporarily hidden from buyers and new orders are paused. <a href="settings" style="font-weight:700;">Turn off in Settings &rarr;</a></span>
        </div>
    <?php endif; ?>

    <div class="stats-grid">
        <div class="stat-card">
            <small>Total Active Listings</small>
            <strong><?= $stats['available'] + $stats['reserved'] ?></strong>
        </div>
        <div class="stat-card">
            <small>Available Now</small>
            <strong><?= $stats['available'] ?></strong>
        </div>
        <div class="stat-card">
            <small>Reserved</small>
            <strong><?= $stats['reserved'] ?></strong>
        </div>
        <div class="stat-card">
            <small>Sold Items</small>
            <strong><?= $stats['sold'] ?></strong>
        </div>
        <div class="stat-card">
            <small>Total Enquiries</small>
            <strong><?= $stats['inquiries'] ?></strong>
        </div>
    </div>

    <div class="card">
        <h2 style="margin-top:0; font-size:1.15rem;">My Product Listings</h2>

        <?php if (empty($listings)): ?>
            <div class="empty-state">
                <h3>You have no listings yet</h3>
                <p>Post textbooks, electronics, hostel items, or services for the Maseno community.</p>
                <a href="listing_form" class="btn btn-primary mt-1">+ Post Your First Item</a>
            </div>
        <?php else: ?>
            <div class="table-wrap">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Product</th>
                            <th>Category</th>
                            <th>Price</th>
                            <th>Status</th>
                            <th>Enquiries</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($listings as $item): ?>
                            <tr>
                                <td>
                                    <div class="table-item">
                                        <img src="<?= e(product_image_url($item['image_path'])) ?>" alt="">
                                        <div>
                                            <a href="product?id=<?= (int)$item['product_id'] ?>" style="font-weight:600; color:var(--text);">
                                                <?= e($item['title']) ?>
                                            </a>
                                            <div class="text-muted" style="font-size:0.78rem;"><?= e($item['location']) ?> &bull; Qty: <?= max(1, (int)($item['stock_qty'] ?? 1)) ?> &bull; <?= e(time_ago($item['created_at'])) ?></div>
                                        </div>
                                    </div>
                                </td>
                                <td><?= e($item['category_name']) ?></td>
                                <td><strong><?= format_kes($item['price']) ?></strong></td>
                                <td>
                                    <form method="post" action="dashboard" class="inline-form">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="update_status">
                                        <input type="hidden" name="product_id" value="<?= (int)$item['product_id'] ?>">
                                        <select name="status" class="form-control" style="padding:0.28rem 0.5rem; font-size:0.82rem; width:auto;" data-auto-submit>
                                            <option value="available" <?= $item['status'] === 'available' ? 'selected' : '' ?>>Available</option>
                                            <option value="reserved" <?= $item['status'] === 'reserved' ? 'selected' : '' ?>>Reserved</option>
                                            <option value="sold" <?= $item['status'] === 'sold' ? 'selected' : '' ?>>Sold</option>
                                        </select>
                                    </form>
                                </td>
                                <td>
                                    <a href="messages"><?= (int)$item['inquiry_count'] ?> enquiry(s)</a>
                                </td>
                                <td>
                                    <?php
                                    $bumpTs = !empty($item['bumped_at']) ? db_timestamp((string)$item['bumped_at']) : false;
                                    $bumpCooldown = ($bumpTs !== false && (time() - $bumpTs) < 86400);
                                    ?>
                                    <div style="display:flex; gap:0.4rem; flex-wrap:wrap;">
                                        <?php if ($item['status'] === 'available'): ?>
                                            <form method="post" action="dashboard" style="margin:0;">
                                                <?= csrf_field() ?>
                                                <input type="hidden" name="action" value="bump_listing">
                                                <input type="hidden" name="product_id" value="<?= (int)$item['product_id'] ?>">
                                                <button type="submit" class="btn btn-sm btn-outline" <?= $bumpCooldown ? 'disabled title="Available again 24h after last bump"' : '' ?>>
                                                    <?= $bumpCooldown ? 'Bumped' : 'Bump to Top' ?>
                                                </button>
                                            </form>
                                        <?php endif; ?>
                                        <a href="listing_form?id=<?= (int)$item['product_id'] ?>" class="btn btn-sm btn-outline">Edit</a>
                                        <form method="post" action="dashboard" data-confirm="Remove this listing from the marketplace?">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="action" value="delete_listing">
                                            <input type="hidden" name="product_id" value="<?= (int)$item['product_id'] ?>">
                                            <button type="submit" class="btn btn-sm btn-danger">Remove</button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
