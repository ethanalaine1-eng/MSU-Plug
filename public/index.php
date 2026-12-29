<?php
/**
 * Home & Marketplace Browse Page
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/helpers.php';

$pdo = get_db();

// Read filter parameters
$q         = mb_substr(trim((string)($_GET['q'] ?? '')), 0, 100);
$category  = (int)($_GET['category'] ?? 0);
$location  = trim((string)($_GET['location'] ?? ''));
$condition = trim((string)($_GET['condition'] ?? ''));
$minPrice  = trim((string)($_GET['min_price'] ?? ''));
$maxPrice  = trim((string)($_GET['max_price'] ?? ''));
$status    = trim((string)($_GET['status'] ?? 'active_only'));
$dealsOnly = !empty($_GET['deals']);
$sort      = trim((string)($_GET['sort'] ?? 'newest'));

$where = ["p.status != 'removed'"];
$params = [];

if ($status === 'available') {
    $where[] = "p.status = 'available'";
} elseif ($status === 'active_only') {
    $where[] = "p.status IN ('available', 'reserved')";
}
if ($dealsOnly) {
    $where[] = "((p.compare_price IS NOT NULL AND p.compare_price > p.price) OR (p.deal_label IS NOT NULL AND p.deal_label != ''))";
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
    'price_asc'  => 'p.price ASC, p.created_at DESC',
    'price_desc' => 'p.price DESC, p.created_at DESC',
    'discount'   => 'CASE WHEN p.compare_price IS NOT NULL AND p.compare_price > p.price THEN ((p.compare_price - p.price) / p.compare_price) ELSE 0 END DESC, p.created_at DESC',
    default      => 'p.created_at DESC, p.product_id DESC',
};

$sql = "SELECT p.*, c.category_name, u.full_name AS seller_name, u.is_verified AS seller_verified,
               (SELECT COUNT(*) FROM product_images pi WHERE pi.product_id = p.product_id) AS photo_count
        FROM products p
        JOIN categories c ON p.category_id = c.category_id
        JOIN users u ON p.seller_id = u.user_id
        WHERE " . implode(' AND ', $where) . " AND u.status = 'active'
        ORDER BY {$orderBy}";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$products = $stmt->fetchAll();

// Top Campus Deals & Offers strip (discounted or promo-badged listings, falling back to latest active deals)
$dealsList = $pdo->query(
    "SELECT p.*, c.category_name, u.is_verified AS seller_verified
     FROM products p
     JOIN categories c ON p.category_id = c.category_id
     JOIN users u ON p.seller_id = u.user_id
     WHERE p.status IN ('available', 'reserved')
       AND u.status = 'active'
       AND ((p.compare_price IS NOT NULL AND p.compare_price > p.price) OR (p.deal_label IS NOT NULL AND p.deal_label != ''))
     ORDER BY CASE WHEN p.compare_price IS NOT NULL AND p.compare_price > p.price THEN ((p.compare_price - p.price) / p.compare_price) ELSE 0.05 END DESC, p.created_at DESC
     LIMIT 10"
)->fetchAll();

$maxDiscountPct = 0;
foreach ($dealsList as $dlRow) {
    $pct = discount_percent($dlRow['price'], $dlRow['compare_price'] ?? null);
    if ($pct > $maxDiscountPct) {
        $maxDiscountPct = $pct;
    }
}
$hasAdminPromos = !empty($dealsList);
if (empty($dealsList)) {
    $dealsList = $pdo->query(
        "SELECT p.*, c.category_name, u.is_verified AS seller_verified
         FROM products p
         JOIN categories c ON p.category_id = c.category_id
         JOIN users u ON p.seller_id = u.user_id
         WHERE p.status = 'available' AND u.status = 'active'
         ORDER BY p.created_at DESC LIMIT 8"
    )->fetchAll();
}

// Categories with live item counts
$categories = $pdo->query(
    "SELECT c.category_id, c.category_name, c.icon,
            COUNT(p.product_id) AS item_count
     FROM categories c
     LEFT JOIN products p ON p.category_id = c.category_id AND p.status IN ('available', 'reserved')
     GROUP BY c.category_id
     ORDER BY c.category_name ASC"
)->fetchAll();

$totalActiveListings = (int)$pdo->query("SELECT COUNT(*) FROM products WHERE status IN ('available', 'reserved')")->fetchColumn();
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
$hideHeroAndDeals = ($dealsOnly || $category > 0 || $q !== '' || $location !== '' || $condition !== '' || $minPrice !== '' || $maxPrice !== '');
$promoThumbs = [];
foreach ($dealsList as $pThumb) {
    $imgUrl = product_image_url($pThumb['image_path'] ?? null);
    if ($imgUrl !== 'assets/img/placeholder-item.png') {
        $promoThumbs[] = $imgUrl;
        if (count($promoThumbs) >= 3) {
            break;
        }
    }
}
?>

<?php if (!$hideHeroAndDeals): ?>
<section class="hero-editorial hero-fullbleed">
    <img class="hero-bg-img" src="assets/img/hero-campus-market.jpg" alt="Maseno University Main Gate">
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

            <form action="index.php#catalog" method="get" class="hero-search-form" role="search">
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
<?php endif; ?>

<?php if (!$hideHeroAndDeals && ($hasAdminPromos || !empty($dealsList))): ?>
<div class="container section-block" id="dealsBannerSection" style="padding-top:1.35rem; padding-bottom:0;">
    <div class="promo-carousel" id="promoCarousel" aria-label="Campus Offers &amp; Deals">
        <div class="promo-slide active" style="background:linear-gradient(120deg, #6d0e14 0%, #9b1b24 55%, #4a0a0e 100%);">
            <div class="promo-slide-inner" style="display:flex; align-items:center; justify-content:space-between; gap:1.5rem; width:100%; max-width:none;">
                <div>
                    <span class="promo-kicker">MSU PLUG DEALS</span>
                    <h2 class="promo-headline">CAMPUS CLEARANCE</h2>
                    <p class="promo-sub">
                        <?= $maxDiscountPct > 0 ? "UP TO {$maxDiscountPct}% OFF CAMPUS PICKS" : 'LIMITED CAMPUS OFFERS &amp; DEALS' ?>
                    </p>
                    <a href="<?= $hasAdminPromos ? 'index.php?deals=1#resultsGrid' : '#resultsGrid' ?>" class="btn promo-cta">Shop Deals &rarr;</a>
                </div>
                <?php if (!empty($promoThumbs)): ?>
                    <div class="promo-thumbs" aria-hidden="true" style="display:flex; gap:0.65rem; flex-wrap:wrap;">
                        <?php foreach ($promoThumbs as $thumbUrl): ?>
                            <img src="<?= e($thumbUrl) ?>" alt="" style="width:82px; height:82px; object-fit:cover; border-radius:10px; border:2px solid rgba(255,255,255,0.45);">
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>
        <div class="promo-slide" style="background:linear-gradient(120deg, #113a2b 0%, #1d5c45 55%, #0b281d 100%);">
            <div class="promo-slide-inner" style="display:flex; align-items:center; justify-content:space-between; gap:1.5rem; width:100%; max-width:none;">
                <div>
                    <span class="promo-kicker">FLASH OFFERS</span>
                    <h2 class="promo-headline">SEMESTER DEALS</h2>
                    <p class="promo-sub">TEXTBOOKS, ELECTRONICS, FASHION &amp; HOSTEL GEAR</p>
                    <a href="index.php?sort=discount#resultsGrid" class="btn promo-cta">Explore Offers &rarr;</a>
                </div>
                <?php if (!empty($promoThumbs)): ?>
                    <div class="promo-thumbs" aria-hidden="true" style="display:flex; gap:0.65rem; flex-wrap:wrap;">
                        <?php foreach ($promoThumbs as $thumbUrl): ?>
                            <img src="<?= e($thumbUrl) ?>" alt="" style="width:82px; height:82px; object-fit:cover; border-radius:10px; border:2px solid rgba(255,255,255,0.45);">
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>
        <div class="promo-slide" style="background:linear-gradient(120deg, #9a4a0a 0%, #c86414 55%, #6d3305 100%);">
            <div class="promo-slide-inner" style="display:flex; align-items:center; justify-content:space-between; gap:1.5rem; width:100%; max-width:none;">
                <div>
                    <span class="promo-kicker">NAME YOUR PRICE</span>
                    <h2 class="promo-headline">MAKE AN OFFER</h2>
                    <p class="promo-sub">SEND OFFERS TO SELLERS &amp; PAY SAFELY WITH M-PESA</p>
                    <a href="#resultsGrid" class="btn promo-cta">Browse Listings &rarr;</a>
                </div>
                <?php if (!empty($promoThumbs)): ?>
                    <div class="promo-thumbs" aria-hidden="true" style="display:flex; gap:0.65rem; flex-wrap:wrap;">
                        <?php foreach ($promoThumbs as $thumbUrl): ?>
                            <img src="<?= e($thumbUrl) ?>" alt="" style="width:82px; height:82px; object-fit:cover; border-radius:10px; border:2px solid rgba(255,255,255,0.45);">
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>
        <button type="button" class="promo-nav promo-prev" data-promo-step="-1" aria-label="Previous promo slide">&lsaquo;</button>
        <button type="button" class="promo-nav promo-next" data-promo-step="1" aria-label="Next promo slide">&rsaquo;</button>
        <div class="promo-dots" id="promoDots">
            <button type="button" class="promo-dot active" data-promo-goto="0" aria-label="Slide 1"></button>
            <button type="button" class="promo-dot" data-promo-goto="1" aria-label="Slide 2"></button>
            <button type="button" class="promo-dot" data-promo-goto="2" aria-label="Slide 3"></button>
        </div>
    </div>

    <?php if (count($dealsList) >= 2): ?>
        <div class="deals-shelf <?= $hasAdminPromos ? 'mt-2' : '' ?>">
            <div class="deals-shelf-head">
                <div>
                    <h2><?= $hasAdminPromos ? 'Campus Offers' : 'Recent Finds' ?></h2>
                </div>
                <a href="<?= $hasAdminPromos ? 'index.php?deals=1#resultsGrid' : '#resultsGrid' ?>" class="btn btn-sm btn-accent">See All &rarr;</a>
            </div>
            <div class="deals-strip" aria-label="Featured campus items">
                <?php foreach ($dealsList as $dItem): ?>
                    <?php $dPct = discount_percent($dItem['price'], $dItem['compare_price'] ?? null); ?>
                    <a href="product.php?id=<?= (int)$dItem['product_id'] ?>" class="deal-mini-card">
                        <div class="deal-mini-thumb">
                            <img src="<?= e(product_image_url($dItem['image_path'])) ?>" alt="<?= e($dItem['title']) ?>" loading="lazy">
                            <?php if ($dPct > 0): ?>
                                <span class="discount-pill">-<?= $dPct ?>%</span>
                            <?php elseif (!empty($dItem['deal_label'])): ?>
                                <span class="discount-pill promo"><?= e($dItem['deal_label']) ?></span>
                            <?php endif; ?>
                        </div>
                        <div class="deal-mini-body">
                            <div class="deal-mini-title"><?= e($dItem['title']) ?></div>
                            <div class="deal-mini-price"><?= format_kes($dItem['price']) ?></div>
                            <?php if ($dPct > 0): ?>
                                <del class="deal-was-price"><?= format_kes($dItem['compare_price']) ?></del>
                            <?php endif; ?>
                        </div>
                    </a>
                <?php endforeach; ?>
            </div>
        </div>
    <?php endif; ?>
</div>
<?php endif; ?>

<div class="container section-block" id="catalog">
    <?php if ($dealsOnly): ?>
        <div class="card mb-2" style="background:linear-gradient(120deg, #6d0e14 0%, #9b1b24 100%); color:#fff; border:none; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:0.75rem;">
            <div>
                <span class="promo-kicker">MSU PLUG DEALS</span>
                <h2 style="margin:0.3rem 0 0.15rem; color:#fff; font-size:1.35rem;">Active Campus Deals &amp; Discounts</h2>
                <p style="margin:0; font-size:0.86rem; color:rgba(255,255,255,0.88);">Discounted listings and featured offers verified by MSU Plug.</p>
            </div>
            <a href="index.php#catalog" class="btn btn-sm promo-cta">&larr; View All Listings</a>
        </div>
    <?php endif; ?>

    <div class="section-head">
        <h2>Browse by category</h2>
        <?php if ($category > 0 || $q !== '' || $location !== '' || $condition !== '' || $dealsOnly): ?>
            <a href="index.php#catalog" style="font-size:0.88rem; font-weight:600;">Clear all filters &rarr;</a>
        <?php else: ?>
            <span class="text-muted" style="font-size:0.88rem;">Select a category to filter Maseno campus listings</span>
        <?php endif; ?>
    </div>

    <div class="category-grid">
        <a href="index.php#catalog" class="cat-tile <?= $category === 0 ? 'active' : '' ?>">
            <span class="cat-tile-icon"><?= category_svg('tag') ?></span>
            <strong>All Listings</strong>
            <small><?= $totalActiveListings ?> active items</small>
        </a>
        <?php foreach ($categories as $cat): ?>
            <a href="index.php?category=<?= (int)$cat['category_id'] ?><?= $q !== '' ? '&q=' . urlencode($q) : '' ?>#catalog"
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
                'deals' => $dealsOnly ? '1' : null,
                'sort' => $sort !== 'newest' ? $sort : null,
            ], static fn($v) => $v !== null);
            $zUrl = 'index.php' . (!empty($zParams) ? '?' . http_build_query($zParams) : '') . '#catalog';
        ?>
            <a href="<?= e($zUrl) ?>" class="zone-chip <?= $location === $zVal ? 'active' : '' ?>"><?= e($zLabel) ?></a>
        <?php endforeach; ?>
        <?php
        $dealsToggleParams = array_filter([
            'q' => $q !== '' ? $q : null,
            'category' => $category > 0 ? $category : null,
            'location' => $location !== '' ? $location : null,
            'condition' => $condition !== '' ? $condition : null,
            'deals' => $dealsOnly ? null : '1',
        ], static fn($v) => $v !== null);
        $dealsToggleUrl = 'index.php' . (!empty($dealsToggleParams) ? '?' . http_build_query($dealsToggleParams) : '') . '#catalog';
        ?>
        <a href="<?= e($dealsToggleUrl) ?>" class="zone-chip <?= $dealsOnly ? 'active' : '' ?>" style="<?= $dealsOnly ? '' : 'border-color:#f59e0b; color:#9a3412; background:#fff7ed;' ?>">
            Deals &amp; Discounts
        </a>
    </div>

    <?php
    $activeFilterCount = 0;
    if ($category > 0) $activeFilterCount++;
    if ($q !== '') $activeFilterCount++;
    if ($location !== '') $activeFilterCount++;
    if ($condition !== '') $activeFilterCount++;
    if ($minPrice !== '' || $maxPrice !== '') $activeFilterCount++;
    if ($status !== 'active_only') $activeFilterCount++;
    if ($dealsOnly) $activeFilterCount++;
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
            <form action="index.php#catalog" method="get">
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
                        <option value="discount" <?= $sort === 'discount' ? 'selected' : '' ?>>Biggest Discount (% Off)</option>
                        <option value="price_asc" <?= $sort === 'price_asc' ? 'selected' : '' ?>>Price: Low to High</option>
                        <option value="price_desc" <?= $sort === 'price_desc' ? 'selected' : '' ?>>Price: High to Low</option>
                    </select>
                </div>

                <div class="form-group" style="display:flex; align-items:center; gap:0.45rem;">
                    <input type="checkbox" id="filterDeals" name="deals" value="1" <?= $dealsOnly ? 'checked' : '' ?> style="width:15px; height:15px; accent-color:var(--primary);">
                    <label for="filterDeals" style="margin:0; font-weight:500; cursor:pointer;">Show Deals &amp; Offers Only</label>
                </div>

                <div style="display:flex; gap:0.5rem;">
                    <button type="submit" class="btn btn-primary" style="flex:1;">Apply Filters</button>
                    <a href="index.php#catalog" class="btn btn-outline">Reset</a>
                </div>
            </form>
            </div>
        </aside>

        <!-- Product Results Grid -->
        <section id="resultsGrid">
            <div class="results-bar">
                <div>
                    <h2>
                        <?= count($products) ?> Listing<?= count($products) === 1 ? '' : 's' ?> Found
                        <?php if ($q !== ''): ?>
                            <small class="text-muted" style="font-family:var(--font-sans); font-weight:400;">for &ldquo;<?= e($q) ?>&rdquo;</small>
                        <?php endif; ?>
                    </h2>
                    <span class="text-muted" style="font-size:0.84rem;">Meet at public campus spots &amp; inspect before paying.</span>
                </div>
                <form action="index.php#catalog" method="get" class="results-sort-form" style="display:flex; align-items:center; gap:0.55rem; flex-wrap:wrap;">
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
                    <?php if ($dealsOnly): ?><input type="hidden" name="deals" value="1"><?php endif; ?>
                    <label for="quickSort" class="text-muted" style="font-size:0.82rem; font-weight:600;">Sort:</label>
                    <select id="quickSort" name="sort" class="form-control" data-auto-submit style="width:auto; min-width:155px; padding:0.35rem 0.65rem; font-size:0.84rem;">
                        <option value="newest" <?= $sort === 'newest' ? 'selected' : '' ?>>Newest First</option>
                        <option value="discount" <?= $sort === 'discount' ? 'selected' : '' ?>>Biggest Discount</option>
                        <option value="price_asc" <?= $sort === 'price_asc' ? 'selected' : '' ?>>Price: Low to High</option>
                        <option value="price_desc" <?= $sort === 'price_desc' ? 'selected' : '' ?>>Price: High to Low</option>
                    </select>
                </form>
            </div>

            <?php if (empty($products)): ?>
                <div class="empty-state">
                    <h3>No matching listings found</h3>
                    <p>Try clearing some filters or searching with broader keywords.</p>
                    <a href="index.php#catalog" class="btn btn-primary mt-1">View All Listings</a>
                </div>
            <?php else: ?>
                <div class="product-grid">
                    <?php foreach ($products as $item): ?>
                        <?php $itemDiscountPct = discount_percent($item['price'], $item['compare_price'] ?? null); ?>
                        <article class="product-card">
                            <a href="product.php?id=<?= (int)$item['product_id'] ?>" class="product-thumb">
                                <img src="<?= e(product_image_url($item['image_path'])) ?>" alt="<?= e($item['title']) ?>" loading="lazy">
                                <span class="badge <?= status_badge_class($item['status']) ?> badge-status">
                                    <?= e($item['status']) ?>
                                </span>
                                <?php if ($itemDiscountPct > 0): ?>
                                    <span class="discount-pill">-<?= $itemDiscountPct ?>%</span>
                                <?php elseif (!empty($item['deal_label'])): ?>
                                    <span class="discount-pill promo"><?= e($item['deal_label']) ?></span>
                                <?php endif; ?>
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
                                    <a href="product.php?id=<?= (int)$item['product_id'] ?>" style="color:inherit;">
                                        <?= e($item['title']) ?>
                                    </a>
                                </h3>
                                <div class="product-price" style="display:flex; align-items:baseline; gap:0.45rem; flex-wrap:wrap;">
                                    <span><?= format_kes($item['price']) ?></span>
                                    <?php if ($itemDiscountPct > 0): ?>
                                        <del class="deal-was-price"><?= format_kes($item['compare_price']) ?></del>
                                    <?php endif; ?>
                                </div>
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
            <?php endif; ?>
        </section>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
