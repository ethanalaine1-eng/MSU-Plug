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

    $ownerCheck = $pdo->prepare('SELECT seller_id, title FROM products WHERE product_id = ? LIMIT 1');
    $ownerCheck->execute([$productId]);
    $item = $ownerCheck->fetch();

    if (!$item || ((int)$item['seller_id'] !== $userId && $user['role'] !== 'admin')) {
        set_flash('error', 'Listing not found or permission denied.');
        redirect_to('dashboard.php');
    }

    if ($action === 'update_status') {
        $newStatus = (string)($_POST['status'] ?? '');
        if (in_array($newStatus, ['available', 'reserved', 'sold'], true)) {
            $upd = $pdo->prepare('UPDATE products SET status = ? WHERE product_id = ?');
            $upd->execute([$newStatus, $productId]);
            set_flash('success', 'Updated "' . $item['title'] . '" status to ' . ucfirst($newStatus) . '.');
        }
        redirect_to('dashboard.php');
    }

    if ($action === 'delete_listing') {
        $del = $pdo->prepare("UPDATE products SET status = 'removed' WHERE product_id = ?");
        $del->execute([$productId]);
        set_flash('info', 'Listing "' . $item['title'] . '" has been removed.');
        redirect_to('dashboard.php');
    }

    if ($action === 'set_promo') {
        if ($user['role'] !== 'admin') {
            set_flash('error', 'Only administrators can publish promotional offers.');
            redirect_to('dashboard.php');
        }
        $salePrice = (float)($_POST['sale_price'] ?? 0);
        $wasPriceRaw = trim((string)($_POST['compare_price'] ?? ''));
        $dealLabel = trim((string)($_POST['deal_label'] ?? ''));

        if ($salePrice <= 0 || $salePrice > 10000000) {
            set_flash('error', 'Please enter a valid offer price in KES.');
            redirect_to('dashboard.php');
        }
        $wasPrice = null;
        if ($wasPriceRaw !== '') {
            if (!is_numeric($wasPriceRaw) || (float)$wasPriceRaw <= $salePrice || (float)$wasPriceRaw > 10000000) {
                set_flash('error', 'Original ("Was") price must be higher than the offer price to show a % discount.');
                redirect_to('dashboard.php');
            }
            $wasPrice = (float)$wasPriceRaw;
        }
        if ($dealLabel !== '' && !in_array($dealLabel, DEAL_LABELS, true)) {
            $dealLabel = '';
        }

        $pdo->prepare('UPDATE products SET price = ?, compare_price = ?, deal_label = ? WHERE product_id = ?')
            ->execute([$salePrice, $wasPrice, $dealLabel !== '' ? $dealLabel : null, $productId]);
        set_flash('success', 'Offer / deal settings updated for "' . $item['title'] . '".');
        redirect_to('dashboard.php');
    }
}

$listingsStmt = $pdo->prepare(
    "SELECT p.*, c.category_name,
            (SELECT COUNT(*) FROM inquiries i WHERE i.product_id = p.product_id) AS inquiry_count
     FROM products p
     JOIN categories c ON p.category_id = c.category_id
     WHERE p.seller_id = ? AND p.status != 'removed'
     ORDER BY p.created_at DESC"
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
            <a href="orders.php" class="btn btn-outline">Orders &amp; M-Pesa</a>
            <a href="messages.php" class="btn btn-outline">Enquiries Inbox</a>
            <a href="listing_form.php" class="btn btn-accent">+ Sell an Item</a>
        </div>
    </div>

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
                <a href="listing_form.php" class="btn btn-primary mt-1">+ Post Your First Item</a>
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
                                            <a href="product.php?id=<?= (int)$item['product_id'] ?>" style="font-weight:600; color:var(--text);">
                                                <?= e($item['title']) ?>
                                            </a>
                                            <div class="text-muted" style="font-size:0.78rem;"><?= e($item['location']) ?> &bull; Qty: <?= max(1, (int)($item['stock_qty'] ?? 1)) ?> &bull; <?= e(time_ago($item['created_at'])) ?></div>
                                        </div>
                                    </div>
                                </td>
                                <td><?= e($item['category_name']) ?></td>
                                <td>
                                    <strong><?= format_kes($item['price']) ?></strong>
                                    <?php $dashPct = discount_percent($item['price'], $item['compare_price'] ?? null); ?>
                                    <?php if ($dashPct > 0): ?>
                                        <div style="font-size:0.76rem;">
                                            <del class="text-muted"><?= format_kes($item['compare_price']) ?></del>
                                            <span class="badge badge-warning">-<?= $dashPct ?>%</span>
                                        </div>
                                    <?php endif; ?>
                                    <?php if (!empty($item['deal_label'])): ?>
                                        <div style="font-size:0.74rem; color:var(--primary); font-weight:600;"><?= e($item['deal_label']) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <form method="post" action="dashboard.php" class="inline-form">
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
                                    <a href="messages.php"><?= (int)$item['inquiry_count'] ?> enquiry(s)</a>
                                </td>
                                <td>
                                    <div style="display:flex; gap:0.4rem; flex-wrap:wrap;">
                                        <?php if ($user['role'] === 'admin'): ?>
                                            <button type="button" class="btn btn-sm btn-accent" data-open-modal="promoModal<?= (int)$item['product_id'] ?>">Put on Offer</button>
                                        <?php endif; ?>
                                        <a href="listing_form.php?id=<?= (int)$item['product_id'] ?>" class="btn btn-sm btn-outline">Edit</a>
                                        <form method="post" action="dashboard.php" data-confirm="Remove this listing from the marketplace?">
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

<?php if ($user['role'] === 'admin'): ?>
<?php foreach ($listings as $item): ?>
    <div class="modal-backdrop" id="promoModal<?= (int)$item['product_id'] ?>" role="dialog" aria-modal="true" aria-labelledby="promoTitle<?= (int)$item['product_id'] ?>">
        <div class="modal-card">
            <div style="display:flex; justify-content:space-between; align-items:center;">
                <h3 id="promoTitle<?= (int)$item['product_id'] ?>" style="margin:0;">Put Item on Offer</h3>
                <button type="button" class="alert-close" data-close-modal>&times;</button>
            </div>
            <p class="text-muted" style="font-size:0.86rem;">
                Set a discounted price and promo tag for <strong><?= e($item['title']) ?></strong> so it appears in the Campus Deals banner and Flash Deals strip.
            </p>
            <form method="post" action="dashboard.php">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="set_promo">
                <input type="hidden" name="product_id" value="<?= (int)$item['product_id'] ?>">
                <div class="price-row">
                    <div class="form-group">
                        <label for="salePrice<?= (int)$item['product_id'] ?>">Offer / Sale Price (KES)</label>
                        <input type="number" id="salePrice<?= (int)$item['product_id'] ?>" name="sale_price" class="form-control" min="1" step="1" value="<?= (int)$item['price'] ?>" required>
                    </div>
                    <div class="form-group">
                        <label for="wasPrice<?= (int)$item['product_id'] ?>">Original &ldquo;Was&rdquo; Price (KES)</label>
                        <input type="number" id="wasPrice<?= (int)$item['product_id'] ?>" name="compare_price" class="form-control" min="1" step="1" value="<?= !empty($item['compare_price']) ? (int)$item['compare_price'] : '' ?>" placeholder="e.g. <?= (int)ceil((float)$item['price'] * 1.25) ?>">
                    </div>
                </div>
                <div class="form-group">
                    <label for="dealLabel<?= (int)$item['product_id'] ?>">Deal Badge</label>
                    <select id="dealLabel<?= (int)$item['product_id'] ?>" name="deal_label" class="form-control">
                        <option value="">None (Show % OFF only)</option>
                        <?php foreach (DEAL_LABELS as $dl): ?>
                            <option value="<?= e($dl) ?>" <?= ($item['deal_label'] ?? '') === $dl ? 'selected' : '' ?>><?= e($dl) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div style="display:flex; justify-content:flex-end; gap:0.5rem;">
                    <button type="button" class="btn btn-outline" data-close-modal>Cancel</button>
                    <button type="submit" class="btn btn-primary">Save Offer</button>
                </div>
            </form>
        </div>
    </div>
<?php endforeach; ?>
<?php endif; ?>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
