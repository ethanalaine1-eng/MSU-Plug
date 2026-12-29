<?php
/**
 * Administrator Moderation & Management Panel
 * Weekly activity chart + Users, Listings, Categories, Reports & flags, All orders, Conversations.
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/mpesa.php';

$pdo = get_db();
$admin = require_role(['admin']);
$tab = (string)($_GET['tab'] ?? 'users');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';
    $allowedTabs = ['users', 'listings', 'categories', 'reports', 'orders', 'payments', 'conversations'];
    $redirectTab = (string)($_POST['tab'] ?? 'users');
    if (!in_array($redirectTab, $allowedTabs, true)) {
        $redirectTab = 'users';
    }

    if ($action === 'resolve_report') {
        $reportId = (int)($_POST['report_id'] ?? 0);
        $newStatus = (string)($_POST['status'] ?? 'reviewed');
        $removeListing = !empty($_POST['remove_listing']);
        $suspendUser = !empty($_POST['suspend_user']);
        $productId = (int)($_POST['product_id'] ?? 0);
        $reportedUserId = (int)($_POST['reported_user_id'] ?? 0);

        if (in_array($newStatus, ['reviewed', 'resolved', 'dismissed'], true)) {
            $pdo->prepare('UPDATE reports SET status = ? WHERE report_id = ?')->execute([$newStatus, $reportId]);
            if ($removeListing && $productId > 0) {
                $pdo->prepare("UPDATE products SET status = 'removed' WHERE product_id = ?")->execute([$productId]);
            }
            if ($suspendUser && $reportedUserId > 0 && $reportedUserId !== (int)$admin['user_id']) {
                $pdo->prepare("UPDATE users SET status = 'suspended' WHERE user_id = ? AND role != 'admin'")
                    ->execute([$reportedUserId]);
            }
            set_flash('success', 'Report updated successfully.');
        }
    }

    if ($action === 'moderate_product') {
        $productId = (int)($_POST['product_id'] ?? 0);
        $newStatus = (string)($_POST['status'] ?? 'available');
        if (in_array($newStatus, ['available', 'reserved', 'sold', 'removed'], true)) {
            $pdo->prepare('UPDATE products SET status = ? WHERE product_id = ?')->execute([$newStatus, $productId]);
            set_flash('success', 'Listing status updated to ' . $newStatus . '.');
        }
    }

    if ($action === 'admin_set_promo') {
        $productId = (int)($_POST['product_id'] ?? 0);
        $salePrice = (float)($_POST['sale_price'] ?? 0);
        $wasPriceRaw = trim((string)($_POST['compare_price'] ?? ''));
        $dealLabel = trim((string)($_POST['deal_label'] ?? ''));

        if ($productId <= 0 || $salePrice <= 0 || $salePrice > 10000000) {
            set_flash('error', 'Please enter a valid offer price in KES.');
            redirect_to('admin.php?tab=listings');
        }
        $wasPrice = null;
        if ($wasPriceRaw !== '') {
            if (!is_numeric($wasPriceRaw) || (float)$wasPriceRaw <= $salePrice || (float)$wasPriceRaw > 10000000) {
                set_flash('error', 'Original ("Was") price must be higher than the offer price to show a % discount.');
                redirect_to('admin.php?tab=listings');
            }
            $wasPrice = (float)$wasPriceRaw;
        }
        if ($dealLabel !== '' && !in_array($dealLabel, DEAL_LABELS, true)) {
            $dealLabel = '';
        }

        $pdo->prepare('UPDATE products SET price = ?, compare_price = ?, deal_label = ? WHERE product_id = ?')
            ->execute([$salePrice, $wasPrice, $dealLabel !== '' ? $dealLabel : null, $productId]);
        set_flash('success', 'Promotional offer updated for listing #' . $productId . '.');
    }

    if ($action === 'admin_clear_promo') {
        $productId = (int)($_POST['product_id'] ?? 0);
        $wasRowStmt = $pdo->prepare('SELECT compare_price FROM products WHERE product_id = ? LIMIT 1');
        $wasRowStmt->execute([$productId]);
        $wasVal = $wasRowStmt->fetchColumn();
        if (is_numeric($wasVal) && (float)$wasVal > 0) {
            $pdo->prepare('UPDATE products SET price = ?, compare_price = NULL, deal_label = NULL WHERE product_id = ?')
                ->execute([(float)$wasVal, $productId]);
        } else {
            $pdo->prepare('UPDATE products SET compare_price = NULL, deal_label = NULL WHERE product_id = ?')
                ->execute([$productId]);
        }
        set_flash('info', 'Removed promotional offer from listing #' . $productId . '.');
    }

    if ($action === 'toggle_verify') {
        $targetId = (int)($_POST['user_id'] ?? 0);
        if ($targetId === (int)$admin['user_id']) {
            set_flash('warning', 'You cannot change your own verification from this shortcut.');
        } else {
            $val = (int)($_POST['is_verified'] ?? 0) ? 1 : 0;
            $pdo->prepare('UPDATE users SET is_verified = ? WHERE user_id = ?')->execute([$val, $targetId]);
            set_flash('success', 'User verification status updated.');
        }
    }

    if ($action === 'toggle_user_status') {
        $targetId = (int)($_POST['user_id'] ?? 0);
        if ($targetId === (int)$admin['user_id']) {
            set_flash('warning', "You can't suspend yourself.");
        } else {
            $newStatus = ($_POST['status'] ?? 'active') === 'suspended' ? 'suspended' : 'active';
            $pdo->prepare('UPDATE users SET status = ? WHERE user_id = ?')->execute([$newStatus, $targetId]);
            set_flash('success', 'User account status updated to ' . $newStatus . '.');
        }
    }

    if ($action === 'toggle_admin_role') {
        $targetId = (int)($_POST['user_id'] ?? 0);
        if ($targetId === (int)$admin['user_id']) {
            set_flash('warning', "You can't demote yourself.");
        } else {
            $targetRole = ($_POST['role'] ?? 'seller') === 'admin' ? 'admin' : 'seller';
            $pdo->prepare('UPDATE users SET role = ? WHERE user_id = ?')->execute([$targetRole, $targetId]);
            set_flash('success', 'User role updated to ' . $targetRole . '.');
        }
    }

    if ($action === 'delete_user') {
        $targetId = (int)($_POST['user_id'] ?? 0);
        if ($targetId === (int)$admin['user_id']) {
            set_flash('warning', "You can't delete your own administrator account.");
        } else {
            $pdo->prepare('DELETE FROM users WHERE user_id = ?')->execute([$targetId]);
            cleanup_orphaned_records($pdo);
            set_flash('info', 'User account deleted.');
        }
    }

    if ($action === 'update_order_status') {
        $orderId = (int)($_POST['order_id'] ?? 0);
        $newStatus = (string)($_POST['status'] ?? '');
        if (in_array($newStatus, ['pending', 'confirmed', 'completed', 'cancelled'], true)) {
            $pdo->prepare('UPDATE orders SET status = ? WHERE order_id = ?')->execute([$newStatus, $orderId]);
            set_flash('success', 'Order status updated to ' . $newStatus . '.');
        }
    }

    if ($action === 'admin_close_inquiry') {
        $inqId = (int)($_POST['inquiry_id'] ?? 0);
        $newInqStatus = (string)($_POST['inquiry_status'] ?? 'closed');
        if ($inqId > 0 && in_array($newInqStatus, ['open', 'responded', 'closed'], true)) {
            $pdo->prepare('UPDATE inquiries SET status = ? WHERE inquiry_id = ?')->execute([$newInqStatus, $inqId]);
            set_flash('success', 'Conversation #' . $inqId . ' marked as ' . $newInqStatus . '.');
        }
        redirect_to('admin.php?tab=conversations&view=' . $inqId);
    }

    if ($action === 'add_category') {
        $catName = trim((string)($_POST['category_name'] ?? ''));
        $catDesc = trim((string)($_POST['description'] ?? ''));
        if ($catName !== '' && mb_strlen($catName) <= 80 && mb_strlen($catDesc) <= 255) {
            try {
                $pdo->prepare('INSERT INTO categories (category_name, description, icon) VALUES (?, ?, ?)')->execute([$catName, $catDesc, 'tag']);
                set_flash('success', 'Category "' . $catName . '" added.');
            } catch (Throwable $e) {
                set_flash('error', 'Category already exists or could not be saved.');
            }
        }
    }

    redirect_to('admin.php?tab=' . urlencode($redirectTab));
}

// Summary Metrics
$metrics = [
    'users'           => (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn(),
    'listings'        => (int)$pdo->query("SELECT COUNT(*) FROM products WHERE status != 'removed'")->fetchColumn(),
    'pending_reports' => (int)$pdo->query("SELECT COUNT(*) FROM reports WHERE status = 'pending'")->fetchColumn(),
    'orders'          => (int)$pdo->query('SELECT COUNT(*) FROM orders')->fetchColumn(),
    'inquiries'       => (int)$pdo->query('SELECT COUNT(*) FROM inquiries')->fetchColumn(),
];

// Weekly Activity Chart Data (last 8 weeks)
$weekBuckets = [];
$todayMonday = strtotime('monday this week');
for ($i = 7; $i >= 0; $i--) {
    $start = strtotime("-{$i} weeks", $todayMonday);
    $end = strtotime('+7 days', $start);
    $weekBuckets[] = [
        'label' => date('j M', $start),
        'start' => $start,
        'end'   => $end,
        'count' => 0,
    ];
}

foreach ($pdo->query('SELECT created_at FROM products')->fetchAll() as $row) {
    $ts = (int)db_timestamp((string)$row['created_at']);
    foreach ($weekBuckets as &$b) {
        if ($ts >= $b['start'] && $ts < $b['end']) {
            $b['count']++;
            break;
        }
    }
    unset($b);
}
foreach ($pdo->query('SELECT created_at FROM orders')->fetchAll() as $row) {
    $ts = (int)db_timestamp((string)$row['created_at']);
    foreach ($weekBuckets as &$b) {
        if ($ts >= $b['start'] && $ts < $b['end']) {
            $b['count']++;
            break;
        }
    }
    unset($b);
}

$maxCount = max(3, ...array_column($weekBuckets, 'count'));
$yTop = (int)ceil($maxCount / 4) * 4;
if ($yTop < 4) {
    $yTop = 4;
}

$allUsers = $pdo->query("SELECT * FROM users ORDER BY CASE WHEN role = 'admin' THEN 1 ELSE 0 END, created_at DESC")->fetchAll();

$allProducts = $pdo->query(
    "SELECT p.*, c.category_name, u.full_name AS seller_name
     FROM products p
     JOIN categories c ON p.category_id = c.category_id
     JOIN users u ON p.seller_id = u.user_id
     ORDER BY p.created_at DESC"
)->fetchAll();

$categories = $pdo->query('SELECT * FROM categories ORDER BY category_name ASC')->fetchAll();

$reports = $pdo->query(
    "SELECT r.*, p.title AS product_title, p.status AS product_status, u.full_name AS reporter_name,
            ru.full_name AS reported_user_name, ru.role AS reported_user_role
     FROM reports r
     JOIN products p ON r.product_id = p.product_id
     JOIN users u ON r.reporter_id = u.user_id
     LEFT JOIN users ru ON r.reported_user_id = ru.user_id
     ORDER BY CASE WHEN r.status = 'pending' THEN 0 ELSE 1 END, r.created_at DESC"
)->fetchAll();

$allOrders = $pdo->query(
    "SELECT o.*, p.title AS product_title, b.full_name AS buyer_name, s.full_name AS seller_name
     FROM orders o
     JOIN products p ON o.product_id = p.product_id
     JOIN users b ON o.buyer_id = b.user_id
     JOIN users s ON o.seller_id = s.user_id
     ORDER BY o.created_at DESC, o.order_id DESC"
)->fetchAll();

$allConversations = $pdo->query(
    "SELECT i.*, p.title AS product_title, b.full_name AS buyer_name, s.full_name AS seller_name,
            (SELECT COUNT(*) FROM messages m WHERE m.inquiry_id = i.inquiry_id) AS msg_count
     FROM inquiries i
     JOIN products p ON i.product_id = p.product_id
     JOIN users b ON i.buyer_id = b.user_id
     JOIN users s ON p.seller_id = s.user_id
     ORDER BY i.inquiry_id DESC"
)->fetchAll();

$viewInquiryId = (int)($_GET['view'] ?? 0);
$viewConversation = null;
$viewMessages = [];
if ($tab === 'conversations' && $viewInquiryId > 0) {
    foreach ($allConversations as $c) {
        if ((int)$c['inquiry_id'] === $viewInquiryId) {
            $viewConversation = $c;
            break;
        }
    }
    if ($viewConversation) {
        $vmStmt = $pdo->prepare(
            'SELECT m.*, u.full_name AS sender_name
             FROM messages m
             JOIN users u ON m.sender_id = u.user_id
             WHERE m.inquiry_id = ?
             ORDER BY m.message_id ASC'
        );
        $vmStmt->execute([$viewInquiryId]);
        $viewMessages = $vmStmt->fetchAll();
    }
}

$allPayments = $pdo->query(
    "SELECT mt.*, p.title AS product_title, b.full_name AS buyer_name
     FROM mpesa_transactions mt
     JOIN products p ON mt.product_id = p.product_id
     JOIN users b ON mt.buyer_id = b.user_id
     ORDER BY mt.transaction_id DESC"
)->fetchAll();

$paidVolume = 0.0;
foreach ($allPayments as $tx) {
    if (($tx['status'] ?? '') === 'paid') {
        $paidVolume += (float)$tx['amount'];
    }
}
$metrics['orders'] = count($allOrders);
$metrics['inquiries'] = count($allConversations);

$pageTitle = 'Admin Panel';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="container">
    <div class="page-head">
        <div>
            <h1>Admin Panel</h1>
            <p class="text-muted" style="margin:0.2rem 0 0;">Manage campus users, moderate listings, review flags, and monitor marketplace activity.</p>
        </div>
    </div>

    <div class="stats-grid">
        <div class="stat-card">
            <small>Users</small>
            <strong><?= $metrics['users'] ?></strong>
        </div>
        <div class="stat-card">
            <small>Listings</small>
            <strong><?= $metrics['listings'] ?></strong>
        </div>
        <div class="stat-card">
            <small>Pending Reports</small>
            <strong style="color:<?= $metrics['pending_reports'] > 0 ? 'var(--danger)' : 'var(--primary)' ?>;">
                <?= $metrics['pending_reports'] ?>
            </strong>
        </div>
        <div class="stat-card">
            <small>Meetup Orders</small>
            <strong><?= $metrics['orders'] ?></strong>
        </div>
        <div class="stat-card">
            <small>Conversations</small>
            <strong><?= $metrics['inquiries'] ?></strong>
        </div>
        <div class="stat-card">
            <small>M-Pesa Paid</small>
            <strong><?= format_kes($paidVolume) ?></strong>
        </div>
    </div>

    <!-- Weekly Activity Bar Chart -->
    <section class="chart-card" aria-label="Weekly Marketplace Activity">
        <div class="chart-head">
            <h2>Weekly Marketplace Activity (Listings &amp; Orders)</h2>
            <span class="text-muted" style="font-size:0.82rem;">Last 8 weeks</span>
        </div>
        <div class="activity-chart">
            <div class="chart-yaxis">
                <span><?= $yTop ?></span>
                <span><?= (int)($yTop * 0.75) ?></span>
                <span><?= (int)($yTop * 0.5) ?></span>
                <span><?= (int)($yTop * 0.25) ?></span>
                <span>0</span>
            </div>
            <div class="chart-plot">
                <?php foreach ($weekBuckets as $wb): ?>
                    <?php $pct = $yTop > 0 ? min(100, round(($wb['count'] / $yTop) * 100, 1)) : 0; ?>
                    <div class="chart-col" title="<?= e($wb['label']) ?>: <?= (int)$wb['count'] ?> activity items">
                        <?php if ($wb['count'] > 0): ?>
                            <div class="chart-bar" style="height: <?= $pct ?>%;"></div>
                        <?php endif; ?>
                        <span class="chart-xlabel"><?= e($wb['label']) ?></span>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    </section>

    <!-- Navigation Pill Tabs -->
    <div class="tabs" role="tablist">
        <a href="admin.php?tab=users" class="tab-btn <?= $tab === 'users' ? 'active' : '' ?>">Users</a>
        <a href="admin.php?tab=listings" class="tab-btn <?= $tab === 'listings' ? 'active' : '' ?>">Listings</a>
        <a href="admin.php?tab=categories" class="tab-btn <?= $tab === 'categories' ? 'active' : '' ?>">Categories</a>
        <a href="admin.php?tab=reports" class="tab-btn <?= $tab === 'reports' ? 'active' : '' ?>">Reports &amp; flags</a>
        <a href="admin.php?tab=orders" class="tab-btn <?= $tab === 'orders' ? 'active' : '' ?>">All orders</a>
        <a href="admin.php?tab=payments" class="tab-btn <?= $tab === 'payments' ? 'active' : '' ?>">M-Pesa payments</a>
        <a href="admin.php?tab=conversations" class="tab-btn <?= $tab === 'conversations' ? 'active' : '' ?>">Conversations</a>
    </div>

    <?php if ($tab === 'users'): ?>
        <div class="user-list-card">
            <?php foreach ($allUsers as $u): ?>
                <?php $isSelf = (int)$u['user_id'] === (int)$admin['user_id']; ?>
                <div class="user-row">
                    <div class="user-row-left">
                        <div class="user-avatar-lg"><?= e(user_initials($u['full_name'])) ?></div>
                        <div>
                            <div class="user-name-line">
                                <strong><?= e_pii($u['full_name']) ?></strong>
                                <?php if ($u['role'] === 'admin'): ?>
                                    <span class="role-pill">Administrator</span>
                                <?php elseif ($u['role'] === 'seller'): ?>
                                    <span class="role-pill">Seller</span>
                                <?php endif; ?>
                                <?php if ($u['status'] === 'suspended'): ?>
                                    <span class="badge badge-danger">Suspended</span>
                                <?php endif; ?>
                            </div>
                            <div class="user-email-sub"><?= e_pii($u['email']) ?></div>
                        </div>
                    </div>

                    <div class="user-row-actions">
                        <?php if ((int)$u['is_verified'] === 1): ?>
                            <span class="verify-text-on">Verified</span>
                            <span class="verify-doc-tag"><?= str_ends_with(strtolower(pii_decrypt($u['email'])), '@maseno.ac.ke') ? 'Campus ID' : 'Document' ?></span>
                        <?php else: ?>
                            <span class="verify-text-off">Unverified</span>
                        <?php endif; ?>

                        <?php if ($isSelf): ?>
                            <button type="button" class="btn-pill-outline" disabled>Unverify</button>
                        <?php else: ?>
                            <form method="post" action="admin.php" class="inline-form">
                                <?= csrf_field() ?>
                                <input type="hidden" name="tab" value="users">
                                <input type="hidden" name="action" value="toggle_verify">
                                <input type="hidden" name="user_id" value="<?= (int)$u['user_id'] ?>">
                                <input type="hidden" name="is_verified" value="<?= (int)$u['is_verified'] === 1 ? '0' : '1' ?>">
                                <button type="submit" class="btn-pill-outline">
                                    <?= (int)$u['is_verified'] === 1 ? 'Unverify' : 'Verify' ?>
                                </button>
                            </form>

                            <form method="post" action="admin.php" class="inline-form">
                                <?= csrf_field() ?>
                                <input type="hidden" name="tab" value="users">
                                <input type="hidden" name="action" value="toggle_user_status">
                                <input type="hidden" name="user_id" value="<?= (int)$u['user_id'] ?>">
                                <input type="hidden" name="status" value="<?= $u['status'] === 'active' ? 'suspended' : 'active' ?>">
                                <button type="submit" class="btn-pill-suspend">
                                    <?= $u['status'] === 'active' ? 'Suspend' : 'Activate' ?>
                                </button>
                            </form>

                            <form method="post" action="admin.php" class="inline-form">
                                <?= csrf_field() ?>
                                <input type="hidden" name="tab" value="users">
                                <input type="hidden" name="action" value="toggle_admin_role">
                                <input type="hidden" name="user_id" value="<?= (int)$u['user_id'] ?>">
                                <input type="hidden" name="role" value="<?= $u['role'] === 'admin' ? 'seller' : 'admin' ?>">
                                <button type="submit" class="btn-pill-outline">
                                    <?= $u['role'] === 'admin' ? 'Remove admin' : 'Make admin' ?>
                                </button>
                            </form>

                            <form method="post" action="admin.php" class="inline-form" data-confirm-prefix="Permanently delete account for " data-confirm-target="<?= e_pii($u['full_name']) ?>">
                                <?= csrf_field() ?>
                                <input type="hidden" name="tab" value="users">
                                <input type="hidden" name="action" value="delete_user">
                                <input type="hidden" name="user_id" value="<?= (int)$u['user_id'] ?>">
                                <button type="submit" class="btn-pill-delete">Delete account</button>
                            </form>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>

    <?php elseif ($tab === 'listings'): ?>
        <div class="card">
            <h2 style="margin-top:0; font-size:1.15rem;">All Marketplace Listings</h2>
            <div class="table-wrap">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Listing</th>
                            <th>Seller</th>
                            <th>Category</th>
                            <th>Price</th>
                            <th>Status</th>
                            <th>Offer / Promo</th>
                            <th>Set Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($allProducts as $p): ?>
                            <?php $admPct = discount_percent($p['price'], $p['compare_price'] ?? null); ?>
                            <tr>
                                <td><a href="product.php?id=<?= (int)$p['product_id'] ?>" style="font-weight:600;"><?= e($p['title']) ?></a></td>
                                <td><?= e_pii($p['seller_name']) ?></td>
                                <td><?= e($p['category_name']) ?></td>
                                <td>
                                    <strong><?= format_kes($p['price']) ?></strong>
                                    <?php if ($admPct > 0): ?>
                                        <div style="font-size:0.75rem;"><del class="text-muted"><?= format_kes($p['compare_price']) ?></del> <span class="badge badge-warning">-<?= $admPct ?>%</span></div>
                                    <?php endif; ?>
                                </td>
                                <td><span class="badge <?= status_badge_class($p['status']) ?>"><?= e($p['status']) ?></span></td>
                                <td>
                                    <div style="display:flex; gap:0.35rem; flex-wrap:wrap; align-items:center;">
                                        <button type="button" class="btn btn-sm btn-accent" data-open-modal="adminPromoModal<?= (int)$p['product_id'] ?>">
                                            <?= ($admPct > 0 || !empty($p['deal_label'])) ? 'Edit Offer' : 'Put on Offer' ?>
                                        </button>
                                        <?php if ($admPct > 0 || !empty($p['deal_label'])): ?>
                                            <?php if (!empty($p['deal_label'])): ?>
                                                <span class="badge badge-neutral"><?= e($p['deal_label']) ?></span>
                                            <?php endif; ?>
                                            <form method="post" action="admin.php" class="inline-form">
                                                <?= csrf_field() ?>
                                                <input type="hidden" name="tab" value="listings">
                                                <input type="hidden" name="action" value="admin_clear_promo">
                                                <input type="hidden" name="product_id" value="<?= (int)$p['product_id'] ?>">
                                                <button type="submit" class="btn btn-sm btn-outline">Clear</button>
                                            </form>
                                        <?php endif; ?>
                                    </div>
                                </td>
                                <td>
                                    <form method="post" action="admin.php" class="inline-form">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="tab" value="listings">
                                        <input type="hidden" name="action" value="moderate_product">
                                        <input type="hidden" name="product_id" value="<?= (int)$p['product_id'] ?>">
                                        <select name="status" class="form-control" style="padding:0.25rem 0.45rem; font-size:0.82rem;" data-auto-submit>
                                            <?php foreach (['available', 'reserved', 'sold', 'removed'] as $st): ?>
                                                <option value="<?= $st ?>" <?= $p['status'] === $st ? 'selected' : '' ?>><?= ucfirst($st) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>

    <?php elseif ($tab === 'categories'): ?>
        <div class="market-layout admin-cat-layout">
            <div class="card">
                <h2 style="margin-top:0; font-size:1.15rem;">Marketplace Categories</h2>
                <div class="table-wrap">
                <table class="data-table">
                    <thead>
                        <tr><th>Category</th><th>Description</th></tr>
                    </thead>
                    <tbody>
                        <?php foreach ($categories as $c): ?>
                            <tr>
                                <td><strong><?= e($c['category_name']) ?></strong></td>
                                <td class="text-muted"><?= e($c['description']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
                </div>
            </div>
            <div class="card">
                <h2 style="margin-top:0; font-size:1.15rem;">Add New Category</h2>
                <form method="post" action="admin.php">
                    <?= csrf_field() ?>
                    <input type="hidden" name="tab" value="categories">
                    <input type="hidden" name="action" value="add_category">
                    <div class="form-group">
                        <label for="catName">Category Name</label>
                        <input type="text" id="catName" name="category_name" class="form-control" required placeholder="e.g. Sports & Fitness">
                    </div>
                    <div class="form-group">
                        <label for="catDesc">Description</label>
                        <textarea id="catDesc" name="description" rows="2" class="form-control" placeholder="Brief summary of items in this category"></textarea>
                    </div>
                    <button type="submit" class="btn btn-primary" style="width:100%;">Add Category</button>
                </form>
            </div>
        </div>

    <?php elseif ($tab === 'reports'): ?>
        <div class="card">
            <h2 style="margin-top:0; font-size:1.15rem;">Reports &amp; Flags Queue</h2>
            <?php if (empty($reports)): ?>
                <p class="text-muted">No reports submitted yet.</p>
            <?php else: ?>
                <div class="table-wrap">
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th>Listing</th>
                                <th>Reported By</th>
                                <th>Reason &amp; Details</th>
                                <th>Status</th>
                                <th>Moderation Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($reports as $rep): ?>
                                <tr>
                                    <td>
                                        <a href="product.php?id=<?= (int)$rep['product_id'] ?>" style="font-weight:600;"><?= e($rep['product_title']) ?></a>
                                        <div class="text-muted" style="font-size:0.78rem;">Listing: <?= e($rep['product_status']) ?></div>
                                        <?php if (!empty($rep['reported_user_id']) && !empty($rep['reported_user_name'])): ?>
                                            <div style="margin-top:0.2rem; font-size:0.78rem;">
                                                <span class="badge badge-warning">Chat Report</span>
                                                User: <strong><?= e_pii($rep['reported_user_name']) ?></strong>
                                            </div>
                                        <?php endif; ?>
                                    </td>
                                    <td><?= e_pii($rep['reporter_name']) ?></td>
                                    <td>
                                        <strong><?= e($rep['reason']) ?></strong>
                                        <?php if (!empty($rep['details'])): ?>
                                            <div class="text-muted" style="font-size:0.82rem;"><?= e($rep['details']) ?></div>
                                        <?php endif; ?>
                                    </td>
                                    <td><span class="badge <?= status_badge_class($rep['status']) ?>"><?= e($rep['status']) ?></span></td>
                                    <td>
                                        <form method="post" action="admin.php" style="display:flex; gap:0.35rem; flex-wrap:wrap;">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="tab" value="reports">
                                            <input type="hidden" name="action" value="resolve_report">
                                            <input type="hidden" name="report_id" value="<?= (int)$rep['report_id'] ?>">
                                            <input type="hidden" name="product_id" value="<?= (int)$rep['product_id'] ?>">
                                            <input type="hidden" name="reported_user_id" value="<?= (int)($rep['reported_user_id'] ?? 0) ?>">
                                            <button type="submit" name="status" value="resolved" class="btn btn-sm btn-primary">Mark Resolved</button>
                                            <button type="submit" name="status" value="dismissed" class="btn btn-sm btn-outline">Dismiss</button>
                                            <button type="submit" name="status" value="resolved" data-set-field="remove_listing" data-set-value="1" class="btn btn-sm btn-danger">Remove Item</button>
                                            <input type="hidden" name="remove_listing" value="">
                                            <?php if (!empty($rep['reported_user_id']) && ($rep['reported_user_role'] ?? '') !== 'admin'): ?>
                                                <button type="submit" name="status" value="resolved" data-set-field="suspend_user" data-set-value="1" class="btn btn-sm btn-danger">Suspend User</button>
                                                <input type="hidden" name="suspend_user" value="">
                                            <?php endif; ?>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>

    <?php elseif ($tab === 'orders'): ?>
        <div class="card">
            <h2 style="margin-top:0; font-size:1.15rem;">All Campus Meetup Orders</h2>
            <?php if (empty($allOrders)): ?>
                <p class="text-muted">No orders recorded yet.</p>
            <?php else: ?>
                <div class="table-wrap">
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th>Order</th>
                                <th>Item</th>
                                <th>Buyer</th>
                                <th>Seller</th>
                                <th>Price</th>
                                <th>Meetup Zone</th>
                                <th>Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($allOrders as $ord): ?>
                                <tr>
                                    <td>#ORD-<?= str_pad((string)$ord['order_id'], 4, '0', STR_PAD_LEFT) ?></td>
                                    <td><a href="product.php?id=<?= (int)$ord['product_id'] ?>"><?= e($ord['product_title']) ?></a></td>
                                    <td><?= e_pii($ord['buyer_name']) ?></td>
                                    <td><?= e_pii($ord['seller_name']) ?></td>
                                    <td><strong><?= format_kes($ord['agreed_price']) ?></strong></td>
                                    <td><?= e($ord['meetup_location']) ?></td>
                                    <td>
                                        <form method="post" action="admin.php" class="inline-form">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="tab" value="orders">
                                            <input type="hidden" name="action" value="update_order_status">
                                            <input type="hidden" name="order_id" value="<?= (int)$ord['order_id'] ?>">
                                            <select name="status" class="form-control" style="padding:0.25rem 0.45rem; font-size:0.82rem;" data-auto-submit>
                                                <?php foreach (['pending', 'confirmed', 'completed', 'cancelled'] as $ost): ?>
                                                    <option value="<?= $ost ?>" <?= $ord['status'] === $ost ? 'selected' : '' ?>><?= ucfirst($ost) ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>

    <?php elseif ($tab === 'payments'): ?>
        <div class="card">
            <h2 style="margin-top:0; font-size:1.15rem;">M-Pesa STK Push Transactions</h2>
            <?php if (empty($allPayments)): ?>
                <p class="text-muted">No M-Pesa transactions recorded yet.</p>
            <?php else: ?>
                <div class="table-wrap">
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th>Receipt / Checkout ID</th>
                                <th>Order &amp; Item</th>
                                <th>Buyer</th>
                                <th>Phone</th>
                                <th>Amount</th>
                                <th>Mode</th>
                                <th>Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($allPayments as $tx): ?>
                                <tr>
                                    <td>
                                        <strong><?= !empty($tx['mpesa_receipt_number']) ? e($tx['mpesa_receipt_number']) : '—' ?></strong>
                                        <div class="text-muted" style="font-size:0.74rem;"><?= e($tx['checkout_request_id']) ?></div>
                                    </td>
                                    <td>
                                        #ORD-<?= str_pad((string)$tx['order_id'], 4, '0', STR_PAD_LEFT) ?> &bull;
                                        <a href="product.php?id=<?= (int)$tx['product_id'] ?>"><?= e($tx['product_title']) ?></a>
                                    </td>
                                    <td><?= e_pii($tx['buyer_name']) ?></td>
                                    <td><?= e(mask_mpesa_phone($tx['phone_number'])) ?></td>
                                    <td><strong><?= format_kes($tx['amount']) ?></strong></td>
                                    <td class="text-muted"><?= e($tx['mode']) ?></td>
                                    <td><span class="badge <?= status_badge_class($tx['status'] === 'paid' ? 'available' : ($tx['status'] === 'pending' ? 'pending' : 'removed')) ?>"><?= e($tx['status']) ?></span></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>

    <?php elseif ($tab === 'conversations'): ?>
        <?php if ($viewConversation): ?>
            <div class="card mb-2">
                <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:0.65rem; padding-bottom:0.75rem; border-bottom:1px solid var(--border);">
                    <div>
                        <h2 style="margin:0; font-size:1.12rem;">
                            Conversation #<?= (int)$viewConversation['inquiry_id'] ?> &mdash;
                            <a href="product.php?id=<?= (int)$viewConversation['product_id'] ?>"><?= e($viewConversation['product_title']) ?></a>
                        </h2>
                        <div class="text-muted" style="font-size:0.84rem; margin-top:0.2rem;">
                            Buyer: <strong><?= e_pii($viewConversation['buyer_name']) ?></strong> &bull;
                            Seller: <strong><?= e_pii($viewConversation['seller_name']) ?></strong> &bull;
                            Status: <span class="badge <?= status_badge_class($viewConversation['status']) ?>"><?= e($viewConversation['status']) ?></span>
                        </div>
                    </div>
                    <div style="display:flex; gap:0.45rem; flex-wrap:wrap; align-items:center;">
                        <?php if ($viewConversation['status'] !== 'closed'): ?>
                            <form method="post" action="admin.php" style="margin:0;">
                                <?= csrf_field() ?>
                                <input type="hidden" name="tab" value="conversations">
                                <input type="hidden" name="action" value="admin_close_inquiry">
                                <input type="hidden" name="inquiry_id" value="<?= (int)$viewConversation['inquiry_id'] ?>">
                                <input type="hidden" name="inquiry_status" value="closed">
                                <button type="submit" class="btn btn-sm btn-outline">Close Thread</button>
                            </form>
                        <?php else: ?>
                            <form method="post" action="admin.php" style="margin:0;">
                                <?= csrf_field() ?>
                                <input type="hidden" name="tab" value="conversations">
                                <input type="hidden" name="action" value="admin_close_inquiry">
                                <input type="hidden" name="inquiry_id" value="<?= (int)$viewConversation['inquiry_id'] ?>">
                                <input type="hidden" name="inquiry_status" value="open">
                                <button type="submit" class="btn btn-sm btn-outline">Reopen Thread</button>
                            </form>
                        <?php endif; ?>
                        <a href="admin.php?tab=conversations" class="btn btn-sm btn-primary">&times; Close Viewer</a>
                    </div>
                </div>

                <div class="chat-box" style="margin-top:0.85rem; max-height:340px;">
                    <?php if (empty($viewMessages)): ?>
                        <p class="text-muted" style="margin:0;">No messages recorded in this thread yet.</p>
                    <?php else: ?>
                        <?php foreach ($viewMessages as $vm): ?>
                            <?php $fromBuyer = (int)$vm['sender_id'] === (int)$viewConversation['buyer_id']; ?>
                            <div class="msg-bubble <?= $fromBuyer ? 'theirs' : 'mine' ?>">
                                <div><?= nl2br(e($vm['message_text'])) ?></div>
                                <span class="msg-time">
                                    <?= e_pii($vm['sender_name']) ?> (<?= $fromBuyer ? 'Buyer' : 'Seller' ?>) &bull;
                                    <?= e(time_ago($vm['sent_at'])) ?> (<?= e(format_local_time($vm['sent_at'])) ?>)
                                </span>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>
        <?php endif; ?>

        <div class="card">
            <h2 style="margin-top:0; font-size:1.15rem;">All Marketplace Conversations</h2>
            <?php if (empty($allConversations)): ?>
                <p class="text-muted">No buyer-seller conversations yet.</p>
            <?php else: ?>
                <div class="table-wrap">
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th>Listing</th>
                                <th>Buyer</th>
                                <th>Seller</th>
                                <th>Initial Enquiry</th>
                                <th>Messages</th>
                                <th>Status</th>
                                <th>Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($allConversations as $conv): ?>
                                <tr>
                                    <td><a href="product.php?id=<?= (int)$conv['product_id'] ?>" style="font-weight:600;"><?= e($conv['product_title']) ?></a></td>
                                    <td><?= e_pii($conv['buyer_name']) ?></td>
                                    <td><?= e_pii($conv['seller_name']) ?></td>
                                    <td class="text-muted" style="max-width:300px;"><?= e($conv['message']) ?></td>
                                    <td><?= (int)$conv['msg_count'] ?></td>
                                    <td>
                                        <a href="admin.php?tab=conversations&amp;view=<?= (int)$conv['inquiry_id'] ?>"
                                           class="badge <?= status_badge_class($conv['status']) ?>"
                                           title="Open conversation transcript"
                                           style="text-decoration:none;"><?= e($conv['status']) ?></a>
                                    </td>
                                    <td>
                                        <a href="admin.php?tab=conversations&amp;view=<?= (int)$conv['inquiry_id'] ?>"
                                           class="btn btn-sm btn-outline">View Chat</a>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    <?php endif; ?>
</div>

<?php if ($tab === 'listings'): ?>
    <?php foreach ($allProducts as $p): ?>
        <div class="modal-backdrop" id="adminPromoModal<?= (int)$p['product_id'] ?>" role="dialog" aria-modal="true" aria-labelledby="adminPromoTitle<?= (int)$p['product_id'] ?>">
            <div class="modal-card">
                <div style="display:flex; justify-content:space-between; align-items:center;">
                    <h3 id="adminPromoTitle<?= (int)$p['product_id'] ?>" style="margin:0;">Publish Offer (Admin Only)</h3>
                    <button type="button" class="alert-close" data-close-modal>&times;</button>
                </div>
                <p class="text-muted" style="font-size:0.86rem;">
                    Feature <strong><?= e($p['title']) ?></strong> (Seller: <?= e_pii($p['seller_name']) ?>) in the Campus Clearance banner and Flash Deals strip.
                </p>
                <form method="post" action="admin.php">
                    <?= csrf_field() ?>
                    <input type="hidden" name="tab" value="listings">
                    <input type="hidden" name="action" value="admin_set_promo">
                    <input type="hidden" name="product_id" value="<?= (int)$p['product_id'] ?>">
                    <div class="price-row">
                        <div class="form-group">
                            <label for="admSalePrice<?= (int)$p['product_id'] ?>">Offer / Sale Price (KES)</label>
                            <input type="number" id="admSalePrice<?= (int)$p['product_id'] ?>" name="sale_price" class="form-control" min="1" step="1" value="<?= (int)$p['price'] ?>" required>
                        </div>
                        <div class="form-group">
                            <label for="admWasPrice<?= (int)$p['product_id'] ?>">Original &ldquo;Was&rdquo; Price (KES)</label>
                            <input type="number" id="admWasPrice<?= (int)$p['product_id'] ?>" name="compare_price" class="form-control" min="1" step="1" value="<?= !empty($p['compare_price']) ? (int)$p['compare_price'] : '' ?>" placeholder="e.g. <?= (int)ceil((float)$p['price'] * 1.25) ?>">
                        </div>
                    </div>
                    <div class="form-group">
                        <label for="admDealLabel<?= (int)$p['product_id'] ?>">Deal Badge</label>
                        <select id="admDealLabel<?= (int)$p['product_id'] ?>" name="deal_label" class="form-control">
                            <option value="">None (Show % OFF only)</option>
                            <?php foreach (DEAL_LABELS as $dl): ?>
                                <option value="<?= e($dl) ?>" <?= ($p['deal_label'] ?? '') === $dl ? 'selected' : '' ?>><?= e($dl) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div style="display:flex; justify-content:flex-end; gap:0.5rem;">
                        <button type="button" class="btn btn-outline" data-close-modal>Cancel</button>
                        <button type="submit" class="btn btn-primary">Publish Offer</button>
                    </div>
                </form>
            </div>
        </div>
    <?php endforeach; ?>
<?php endif; ?>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
