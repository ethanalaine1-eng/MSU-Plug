<?php
/**
 * Home & Marketplace Browse Page
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/helpers.php';

$pdo = get_db();
$viewer = current_user();

// Read filter parameters
$q         = mb_substr(trim((string)($_GET['q'] ?? '')), 0, 100);
$category  = (int)($_GET['category'] ?? 0);
$location  = trim((string)($_GET['location'] ?? ''));
$condition = trim((string)($_GET['condition'] ?? ''));
$minPrice  = trim((string)($_GET['min_price'] ?? ''));
$maxPrice  = trim((string)($_GET['max_price'] ?? ''));
$status    = trim((string)($_GET['status'] ?? 'active_only'));
$sort      = trim((string)($_GET['sort'] ?? 'newest'));
$page      = max(1, (int)($_GET['page'] ?? 1));
$perPage   = 12;

$where = ["p.status != 'removed'"];
$params = [];

if ($status === 'available') {
    $where[] = "p.status = 'available'";
} elseif ($status === 'active_only') {
    $where[] = "p.status IN ('available', 'reserved')";
}

if ($q !== '') {
    $escapedQ = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q);
    $where[] = "(p.title LIKE ? ESCAPE '\\' OR p.description LIKE ? ESCAPE '\\' OR u.username_hash = ?)";
    $like = '%' . $escapedQ . '%';
    array_push($params, $like, $like, hash_identifier($q));
}

if ($category > 0) {
    $where[] = 'p.category_id = ?';
    $params[] = $category;
}

if ($location !== '') {
    $where[] = 'p.location = ?';
    $params[] = $location;
}

if ($condition !== '') {
    $where[] = 'p.product_condition = ?';
    $params[] = $condition;
}

if ($minPrice !== '' && is_numeric($minPrice)) {
    $where[] = 'p.price >= ?';
    $params[] = (float)$minPrice;
}

if ($maxPrice !== '' && is_numeric($maxPrice)) {
    $where[] = 'p.price <= ?';
    $params[] = (float)$maxPrice;
}

$orderBy = match ($sort) {
    'price_asc'  => 'p.price ASC, COALESCE(p.bumped_at, p.created_at) DESC',
    'price_desc' => 'p.price DESC, COALESCE(p.bumped_at, p.created_at) DESC',
    default      => 'COALESCE(p.bumped_at, p.created_at) DESC, p.product_id DESC',
};

$whereSql = implode(' AND ', $where) . " AND u.status = 'active' AND COALESCE(u.is_away, 0) = 0";
if ($viewer) {
    $viewerId = (int)$viewer['user_id'];
    $whereSql .= " AND NOT EXISTS (
        SELECT 1 FROM user_blocks ub
        WHERE (ub.blocker_id = {$viewerId} AND ub.blocked_id = u.user_id)
           OR (ub.blocker_id = u.user_id AND ub.blocked_id = {$viewerId})
    )";
}
$countStmt = $pdo->prepare(
    "SELECT COUNT(*) FROM products p
     JOIN categories c ON p.category_id = c.category_id
     JOIN users u ON p.seller_id = u.user_id
     WHERE {$whereSql}"
);
$countStmt->execute($params);
$totalMatches = (int)$countStmt->fetchColumn();
$totalPages = max(1, (int)ceil($totalMatches / $perPage));
if ($page > $totalPages) {
    $page = $totalPages;
}
$offset = ($page - 1) * $perPage;

$sql = "SELECT p.*, c.category_name, u.full_name AS seller_name, u.is_verified AS seller_verified,
               (SELECT COUNT(*) FROM product_images pi WHERE pi.product_id = p.product_id) AS photo_count
        FROM products p
        JOIN categories c ON p.category_id = c.category_id
        JOIN users u ON p.seller_id = u.user_id
        WHERE {$whereSql}
        ORDER BY {$orderBy}
        LIMIT {$perPage} OFFSET {$offset}";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$products = $stmt->fetchAll();

// Categories with live item counts (excluding paused/away sellers)
$categories = $pdo->query(
    "SELECT c.category_id, c.category_name, c.icon,
            COUNT(CASE WHEN p.status IN ('available', 'reserved') AND u.status = 'active' AND COALESCE(u.is_away, 0) = 0 THEN p.product_id END) AS item_count
     FROM categories c
     LEFT JOIN products p ON p.category_id = c.category_id
     LEFT JOIN users u ON p.seller_id = u.user_id
     GROUP BY c.category_id
     ORDER BY c.category_name ASC"
)->fetchAll();

$totalActiveListings = (int)$pdo->query(
    "SELECT COUNT(*) FROM products p
     JOIN users u ON p.seller_id = u.user_id
     WHERE p.status IN ('available', 'reserved') AND u.status = 'active' AND COALESCE(u.is_away, 0) = 0"
)->fetchColumn();
$totalCategories = count($categories);

// Simple crisp SVG icons per category slug
function category_svg(string $icon): string
{
    return match ($icon) {
        'book'      => '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4 19.5v-15A2.5 2.5 0 0 1 6.5 2H20v20H6.5a2.5 2.5 0 0 1 0-5H20"/></svg>',
        'laptop'    => '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect width="18" height="12" x="3" y="4" rx="2"/><line x1="2" x2="22" y1="20" y2="20"/></svg>',
        'home'      => '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m3 9 9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/><polyline points="9 22 9 12 15 12 15 22"/></svg>',
        'shirt'     => '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20.38 3.46 16 2a4 4 0 0 1-8 0L3.62 3.46a2 2 0 0 0-1.34 2.23l.58 3.47a1 1 0 0 0 .99.84H6v10c0 1.1.9 2 2 2h8a2 2 0 0 0 2-2V10h2.15a1 1 0 0 0 .99-.84l.58-3.47a2 2 0 0 0-1.34-2.23z"/></svg>',
        'utensils'  => '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 2v7c0 1.1.9 2 2 2h4a2 2 0 0 0 2-2V2"/><path d="M7 2v20"/><path d="M21 15V2v0a5 5 0 0 0-5 5v6c0 1.1.9 2 2 2h3Zm0 0v7"/></svg>',
        'pen'       => '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 20h9"/><path d="M16.5 3.5a2.12 2.12 0 0 1 3 3L7 19l-4 1 1-4Z"/></svg>',
        'briefcase' => '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect width="20" height="14" x="2" y="7" rx="2"/><path d="M16 21V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v16"/></svg>',
        default     => '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 2H2v10l9.29 9.29c.94.94 2.48.94 3.42 0l6.58-6.58c.94-.94.94-2.48 0-3.42L12 2Z"/><path d="M7 7h.01"/></svg>',
    };
}

$pageTitle = 'MSU Plug';
require_once __DIR__ . '/../includes/header.php';
?>

<section class="hero-editorial hero-fullbleed">
    <img class="hero-bg-img" src="assets/img/hero-campus-market.jpg?v=<?= (int)@filemtime(__DIR__ . '/assets/img/hero-campus-market.jpg') ?>" alt="Maseno University Main Gate">
    <div class="hero-scrim" aria-hidden="true"></div>
    <div class="container hero-fullbleed-inner">
        <div class="hero-copy">
            <span class="hero-pill">
                Maseno University Marketplace
            </span>

            <h1>
                Buy and sell <span class="text-highlight">around Maseno campus.</span>
            </h1>

            <p class="hero-lead">
                Textbooks, laptops, hostel essentials, clothes and food from students near Siriba, Nyawita and Maseno Town.
            </p>

            <form action="./#catalog" method="get" class="hero-search-form" role="search">
                <div class="hero-search-input-wrap">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/></svg>
                    <input type="search" name="q" value="<?= e($q) ?>" placeholder="What are you looking for?" aria-label="Search marketplace">
                </div>
                <button type="submit" class="btn btn-primary">Search</button>
            </form>

            <div class="hero-metrics">
                <span><strong><?= $totalActiveListings ?></strong> listings live</span>
                <span><strong><?= $totalCategories ?></strong> categories</span>
                <span><strong>8</strong> Maseno zones</span>
            </div>
        </div>
    </div>
</section>

<div class="container section-block" id="catalog">
    <div class="section-head">
        <h2>Browse by category</h2>
        <?php if ($category > 0 || $q !== '' || $location !== '' || $condition !== ''): ?>
            <a href="./#catalog" style="font-size:0.88rem; font-weight:600;">Clear all filters &rarr;</a>
        <?php else: ?>
            <span class="text-muted" style="font-size:0.88rem;">Select a category to filter Maseno campus listings</span>
        <?php endif; ?>
    </div>

    <div class="category-grid">
        <a href="./#catalog" class="cat-tile <?= $category === 0 ? 'active' : '' ?>">
            <span class="cat-tile-icon"><?= category_svg('tag') ?></span>
            <strong>All Listings</strong>
            <small><?= $totalActiveListings ?> active items</small>
        </a>
        <?php foreach ($categories as $cat): ?>
            <a href="./?category=<?= (int)$cat['category_id'] ?><?= $q !== '' ? '&q=' . urlencode($q) : '' ?>#catalog"
               class="cat-tile <?= $category === (int)$cat['category_id'] ? 'active' : '' ?>">
                <span class="cat-tile-icon"><?= category_svg((string)$cat['icon']) ?></span>
                <strong><?= e($cat['category_name']) ?></strong>
                <small><?= (int)$cat['item_count'] ?> item<?= (int)$cat['item_count'] === 1 ? '' : 's' ?></small>
            </a>
        <?php endforeach; ?>
    </div>

    <div class="zone-chips" aria-label="Quick campus zone filter">
        <?php
        $quickZones = [
            '' => 'All Zones',
            'Main Gate / Student Center' => 'Main Gate',
            'Siriba Campus' => 'Siriba Campus',
            'College Campus' => 'College Campus',
            'Nyawita' => 'Nyawita',
            'Tsunami Area' => 'Tsunami',
            'Mabungo' => 'Mabungo',
            'Maseno Town' => 'Maseno Town',
        ];
        foreach ($quickZones as $zVal => $zLabel):
            $zParams = array_filter([
                'q' => $q !== '' ? $q : null,
                'category' => $category > 0 ? $category : null,
                'location' => $zVal !== '' ? $zVal : null,
                'condition' => $condition !== '' ? $condition : null,
                'min_price' => $minPrice !== '' ? $minPrice : null,
                'max_price' => $maxPrice !== '' ? $maxPrice : null,
                'status' => $status !== 'active_only' ? $status : null,
                'sort' => $sort !== 'newest' ? $sort : null,
            ], static fn($v) => $v !== null);
            $zUrl = './' . (!empty($zParams) ? '?' . http_build_query($zParams) : '') . '#catalog';
        ?>
            <a href="<?= e($zUrl) ?>" class="zone-chip <?= $location === $zVal ? 'active' : '' ?>"><?= e($zLabel) ?></a>
        <?php endforeach; ?>
    </div>

    <?php
    $activeFilterCount = 0;
    if ($category > 0) $activeFilterCount++;
    if ($q !== '') $activeFilterCount++;
    if ($location !== '') $activeFilterCount++;
    if ($condition !== '') $activeFilterCount++;
    if ($minPrice !== '' || $maxPrice !== '') $activeFilterCount++;
    if ($status !== 'active_only') $activeFilterCount++;
    if ($sort !== 'newest') $activeFilterCount++;
    ?>
    <div class="market-layout filters-collapsed" id="marketLayout">
        <!-- Collapsible Filter Sidebar -->
        <aside class="filter-card" id="filterCard">
            <div class="filter-head-row" style="margin-bottom:0.9rem;">
                <h3>Filter &amp; Refine</h3>
                <button type="button" class="btn btn-outline btn-sm" data-toggle-filters aria-expanded="false" aria-controls="filterCard">
                    Hide
                </button>
            </div>
            <div class="filter-form-body" id="filterFormBody">
            <form action="./#catalog" method="get">
                <div class="form-group">
                    <label for="filterQ">Keyword</label>
                    <input type="text" id="filterQ" name="q" class="form-control" value="<?= e($q) ?>" placeholder="e.g. textbook, laptop, gas">
                </div>

                <div class="form-group">
                    <label for="filterCat">Category</label>
                    <select id="filterCat" name="category" class="form-control">
                        <option value="0">All Categories</option>
                        <?php foreach ($categories as $cat): ?>
                            <option value="<?= (int)$cat['category_id'] ?>" <?= $category === (int)$cat['category_id'] ? 'selected' : '' ?>>
                                <?= e($cat['category_name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="form-group">
                    <label for="filterLoc">Campus / Pickup Zone</label>
                    <select id="filterLoc" name="location" class="form-control">
                        <option value="">All Zones</option>
                        <?php foreach (CAMPUS_LOCATIONS as $loc): ?>
                            <option value="<?= e($loc) ?>" <?= $location === $loc ? 'selected' : '' ?>><?= e($loc) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="form-group">
                    <label for="filterCond">Condition</label>
                    <select id="filterCond" name="condition" class="form-control">
                        <option value="">Any Condition</option>
                        <?php foreach (PRODUCT_CONDITIONS as $cond): ?>
                            <option value="<?= e($cond) ?>" <?= $condition === $cond ? 'selected' : '' ?>><?= e($cond) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="form-group">
                    <label>Price Range (KES)</label>
                    <div class="price-row">
                        <input type="number" name="min_price" class="form-control" min="0" step="50" value="<?= e($minPrice) ?>" placeholder="Min">
                        <input type="number" name="max_price" class="form-control" min="0" step="50" value="<?= e($maxPrice) ?>" placeholder="Max">
                    </div>
                </div>

                <div class="form-group">
                    <label for="filterStatus">Availability</label>
                    <select id="filterStatus" name="status" class="form-control">
                        <option value="active_only" <?= $status === 'active_only' ? 'selected' : '' ?>>Available &amp; Reserved</option>
                        <option value="available" <?= $status === 'available' ? 'selected' : '' ?>>Available Only</option>
                        <option value="all" <?= $status === 'all' ? 'selected' : '' ?>>Include Sold Items</option>
                    </select>
                </div>

                <div class="form-group">
                    <label for="filterSort">Sort By</label>
                    <select id="filterSort" name="sort" class="form-control">
                        <option value="newest" <?= $sort === 'newest' ? 'selected' : '' ?>>Newest First</option>
                        <option value="price_asc" <?= $sort === 'price_asc' ? 'selected' : '' ?>>Price: Low to High</option>
                        <option value="price_desc" <?= $sort === 'price_desc' ? 'selected' : '' ?>>Price: High to Low</option>
                    </select>
                </div>

                <div style="display:flex; gap:0.5rem;">
                    <button type="submit" class="btn btn-primary" style="flex:1;">Apply Filters</button>
                    <a href="./#catalog" class="btn btn-outline">Reset</a>
                </div>
            </form>
            </div>
        </aside>

        <!-- Product Results Grid -->
        <section id="resultsGrid">
            <div class="results-bar">
                <div>
                    <h2>
                        <?= $totalMatches ?> Listing<?= $totalMatches === 1 ? '' : 's' ?> Found
                        <?php if ($q !== ''): ?>
                            <small class="text-muted" style="font-family:var(--font-sans); font-weight:400;">for &ldquo;<?= e($q) ?>&rdquo;</small>
                        <?php endif; ?>
                    </h2>
                    <span class="text-muted" style="font-size:0.84rem;">
                        <?php if ($totalPages > 1): ?>
                            Page <?= $page ?> of <?= $totalPages ?> &bull;
                        <?php endif; ?>
                        Pay via M-Pesa, collect at the seller&rsquo;s university pickup spot &bull; 48h return policy.
                    </span>
                </div>
                <form action="./#catalog" method="get" class="results-sort-form" style="display:flex; align-items:center; gap:0.55rem; flex-wrap:wrap;">
                    <button type="button" class="btn btn-outline btn-sm" id="filterToggleBtn" data-toggle-filters data-active-count="<?= $activeFilterCount ?>" aria-expanded="false" aria-controls="filterCard">
                        Filters<?= $activeFilterCount > 0 ? ' (' . $activeFilterCount . ')' : '' ?>
                    </button>
                    <?php if ($q !== ''): ?><input type="hidden" name="q" value="<?= e($q) ?>"><?php endif; ?>
                    <?php if ($category > 0): ?><input type="hidden" name="category" value="<?= $category ?>"><?php endif; ?>
                    <?php if ($location !== ''): ?><input type="hidden" name="location" value="<?= e($location) ?>"><?php endif; ?>
                    <?php if ($condition !== ''): ?><input type="hidden" name="condition" value="<?= e($condition) ?>"><?php endif; ?>
                    <?php if ($minPrice !== ''): ?><input type="hidden" name="min_price" value="<?= e($minPrice) ?>"><?php endif; ?>
                    <?php if ($maxPrice !== ''): ?><input type="hidden" name="max_price" value="<?= e($maxPrice) ?>"><?php endif; ?>
                    <?php if ($status !== 'active_only'): ?><input type="hidden" name="status" value="<?= e($status) ?>"><?php endif; ?>
                    <label for="quickSort" class="text-muted" style="font-size:0.82rem; font-weight:600;">Sort:</label>
                    <select id="quickSort" name="sort" class="form-control" data-auto-submit style="width:auto; min-width:155px; padding:0.35rem 0.65rem; font-size:0.84rem;">
                        <option value="newest" <?= $sort === 'newest' ? 'selected' : '' ?>>Newest First</option>
                        <option value="price_asc" <?= $sort === 'price_asc' ? 'selected' : '' ?>>Price: Low to High</option>
                        <option value="price_desc" <?= $sort === 'price_desc' ? 'selected' : '' ?>>Price: High to Low</option>
                    </select>
                </form>
            </div>

            <?php if (empty($products)): ?>
                <div class="empty-state">
                    <h3>No matching listings found</h3>
                    <p>Try clearing some filters or searching with broader keywords.</p>
                    <a href="./#catalog" class="btn btn-primary mt-1">View All Listings</a>
                </div>
            <?php else: ?>
                <div class="product-grid">
                    <?php foreach ($products as $item): ?>
                        <article class="product-card">
                            <a href="product?id=<?= (int)$item['product_id'] ?>" class="product-thumb">
                                <img src="<?= e(product_image_url($item['image_path'])) ?>" alt="<?= e($item['title']) ?>" loading="lazy">
                                <span class="badge <?= status_badge_class($item['status']) ?> badge-status">
                                    <?= e($item['status']) ?>
                                </span>
                                <?php if ((int)($item['photo_count'] ?? 0) > 1): ?>
                                    <span class="badge-photos" title="<?= (int)$item['photo_count'] ?> photos">
                                        <?= (int)$item['photo_count'] ?> photos
                                    </span>
                                <?php endif; ?>
                            </a>
                            <div class="product-body">
                                <div class="product-cat-row">
                                    <span class="product-cat">
                                        <?= e($item['category_name']) ?> &bull; <?= e($item['product_condition']) ?>
                                        <?php if ((int)($item['stock_qty'] ?? 1) > 1 && $item['status'] === 'available'): ?>
                                            &bull; <?= (int)$item['stock_qty'] ?> left
                                        <?php endif; ?>
                                    </span>
                                    <span class="product-age"><?= e(time_ago($item['created_at'])) ?></span>
                                </div>
                                <h3 class="product-title">
                                    <a href="product?id=<?= (int)$item['product_id'] ?>" style="color:inherit;">
                                        <?= e($item['title']) ?>
                                    </a>
                                </h3>
                                <div class="product-price"><?= format_kes($item['price']) ?></div>
                                <div class="product-meta">
                                    <span><?= e($item['location']) ?></span>
                                    <span>
                                        <?= e(explode(' ', pii_decrypt($item['seller_name']))[0]) ?>
                                        <?php if ((int)$item['seller_verified'] === 1): ?>
                                            <span class="verified-badge" title="Verified Campus Seller">&#10003; Verified</span>
                                        <?php endif; ?>
                                    </span>
                                </div>
                            </div>
                        </article>
                    <?php endforeach; ?>
                </div>

                <?php if ($totalPages > 1): ?>
                    <?php
                    $pageBaseParams = array_filter([
                        'q'         => $q !== '' ? $q : null,
                        'category'  => $category > 0 ? $category : null,
                        'location'  => $location !== '' ? $location : null,
                        'condition' => $condition !== '' ? $condition : null,
                        'min_price' => $minPrice !== '' ? $minPrice : null,
                        'max_price' => $maxPrice !== '' ? $maxPrice : null,
                        'status'    => $status !== 'active_only' ? $status : null,
                        'sort'      => $sort !== 'newest' ? $sort : null,
                    ], static fn($v) => $v !== null);
                    $buildPageUrl = static function (int $targetPage) use ($pageBaseParams): string {
                        $p = $pageBaseParams;
                        if ($targetPage > 1) {
                            $p['page'] = $targetPage;
                        }
                        return './' . (!empty($p) ? '?' . http_build_query($p) : '') . '#resultsGrid';
                    };
                    ?>
                    <nav class="pagination-bar" aria-label="Listings pages">
                        <?php if ($page > 1): ?>
                            <a href="<?= e($buildPageUrl($page - 1)) ?>" class="page-btn">&larr; Prev</a>
                        <?php endif; ?>
                        <?php for ($pn = max(1, $page - 2); $pn <= min($totalPages, $page + 2); $pn++): ?>
                            <a href="<?= e($buildPageUrl($pn)) ?>" class="page-btn <?= $pn === $page ? 'active' : '' ?>"><?= $pn ?></a>
                        <?php endfor; ?>
                        <?php if ($page < $totalPages): ?>
                            <a href="<?= e($buildPageUrl($page + 1)) ?>" class="page-btn">Next &rarr;</a>
                        <?php endif; ?>
                    </nav>
                <?php endif; ?>
            <?php endif; ?>
        </section>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
