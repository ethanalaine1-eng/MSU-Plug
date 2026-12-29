<?php
/**
 * Create / Edit Product Listing Form
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/helpers.php';

$pdo = get_db();
$user = require_login();
$userId = (int)$user['user_id'];
$isAdmin = ($user['role'] === 'admin');

$productId = (int)($_GET['id'] ?? $_POST['product_id'] ?? 0);
$editing = $productId > 0;
$existing = null;

if ($editing) {
    $stmt = $pdo->prepare('SELECT * FROM products WHERE product_id = ? LIMIT 1');
    $stmt->execute([$productId]);
    $existing = $stmt->fetch();
    if (!$existing || ((int)$existing['seller_id'] !== $userId && $user['role'] !== 'admin')) {
        set_flash('error', 'Listing not found or you do not have permission to edit it.');
        redirect_to('dashboard.php');
    }
}

$existingImages = [];
if ($editing) {
    $imgStmt = $pdo->prepare('SELECT image_path FROM product_images WHERE product_id = ? ORDER BY sort_order ASC, image_id ASC');
    $imgStmt->execute([$productId]);
    $existingImages = $imgStmt->fetchAll(PDO::FETCH_COLUMN);
    if (empty($existingImages) && !empty($existing['image_path'])) {
        $existingImages = [$existing['image_path']];
    }
}

$categories = $pdo->query('SELECT category_id, category_name FROM categories ORDER BY category_name ASC')->fetchAll();
$errors = [];

$form = [
    'title'             => $existing['title'] ?? '',
    'category_id'       => $editing ? (int)$existing['category_id'] : 0,
    'price'             => $existing['price'] ?? '',
    'compare_price'     => $existing['compare_price'] ?? '',
    'deal_label'        => $existing['deal_label'] ?? '',
    'is_negotiable'     => isset($existing['is_negotiable']) ? (int)$existing['is_negotiable'] : 1,
    'product_condition' => $existing['product_condition'] ?? 'Used - Good',
    'location'          => $existing['location'] ?? ($user['campus_location'] ?: 'Siriba Campus'),
    'status'            => $existing['status'] ?? 'available',
    'stock_qty'         => (int)($existing['stock_qty'] ?? 1),
    'description'       => $existing['description'] ?? '',
    'image_path'        => $existing['image_path'] ?? '',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (empty($_POST) && empty($_FILES) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        set_flash('error', 'Selected photos exceeded the server upload size limit. Try smaller photos or add them fewer at a time.');
        redirect_to('listing_form.php' . ($editing ? '?id=' . $productId : ''));
    }
    verify_csrf();

    $form['title']             = trim((string)($_POST['title'] ?? ''));
    $form['category_id']       = (int)($_POST['category_id'] ?? 0);
    $form['price']             = trim((string)($_POST['price'] ?? ''));
    if ($isAdmin) {
        $form['compare_price'] = trim((string)($_POST['compare_price'] ?? ''));
        $form['deal_label']    = trim((string)($_POST['deal_label'] ?? ''));
    } else {
        $form['compare_price'] = $editing ? (string)($existing['compare_price'] ?? '') : '';
        $form['deal_label']    = $editing ? (string)($existing['deal_label'] ?? '') : '';
    }
    $form['is_negotiable']     = !empty($_POST['is_negotiable']) ? 1 : 0;
    $form['product_condition'] = trim((string)($_POST['product_condition'] ?? 'Used - Good'));
    $form['location']          = trim((string)($_POST['location'] ?? 'Siriba Campus'));
    $form['status']            = trim((string)($_POST['status'] ?? 'available'));
    $form['stock_qty']         = (int)($_POST['stock_qty'] ?? 1);
    $form['description']       = trim((string)($_POST['description'] ?? ''));

    if (mb_strlen($form['title']) < 4 || mb_strlen($form['title']) > 160) {
        $errors[] = 'Product title must be between 4 and 160 characters.';
    }
    if ($form['category_id'] <= 0) {
        $errors[] = 'Please choose a category that matches your item.';
    } else {
        $catChk = $pdo->prepare('SELECT COUNT(*) FROM categories WHERE category_id = ?');
        $catChk->execute([$form['category_id']]);
        if ((int)$catChk->fetchColumn() === 0) {
            $errors[] = 'Selected category does not exist.';
        }
    }
    if (!is_numeric($form['price']) || (float)$form['price'] <= 0 || (float)$form['price'] > 10000000) {
        $errors[] = 'Price must be between 1 and 10,000,000 KES.';
    }
    $comparePriceVal = null;
    if ($isAdmin && $form['compare_price'] !== '') {
        if (!is_numeric($form['compare_price']) || (float)$form['compare_price'] <= (float)$form['price'] || (float)$form['compare_price'] > 10000000) {
            $errors[] = 'Original ("Was") price must be greater than your selling price so the discount % is valid.';
        } else {
            $comparePriceVal = (float)$form['compare_price'];
        }
    } elseif (!$isAdmin && $editing && !empty($existing['compare_price']) && (float)$existing['compare_price'] > (float)$form['price']) {
        $comparePriceVal = (float)$existing['compare_price'];
    }
    if (!$isAdmin) {
        $form['deal_label'] = $editing ? (string)($existing['deal_label'] ?? '') : '';
    }
    if ($form['deal_label'] !== '' && !in_array($form['deal_label'], DEAL_LABELS, true)) {
        $form['deal_label'] = '';
    }
    if (mb_strlen($form['description']) < 15 || mb_strlen($form['description']) > 4000) {
        $errors[] = 'Description must be between 15 and 4,000 characters.';
    }
    if (!in_array($form['product_condition'], PRODUCT_CONDITIONS, true)) {
        $form['product_condition'] = 'Used - Good';
    }
    if (!in_array($form['location'], CAMPUS_LOCATIONS, true)) {
        $form['location'] = 'Siriba Campus';
    }
    if ($form['stock_qty'] < 1 || $form['stock_qty'] > 9999) {
        $errors[] = 'Available quantity must be between 1 and 9,999.';
    }
    if (!in_array($form['status'], ['available', 'reserved', 'sold'], true)) {
        $form['status'] = 'available';
    }

    $keptImages = $existingImages;
    if ($editing && !empty($_POST['remove_images']) && is_array($_POST['remove_images'])) {
        $toRemove = array_map('strval', $_POST['remove_images']);
        $keptImages = array_values(array_filter($keptImages, static fn(string $p): bool => !in_array($p, $toRemove, true)));
    }

    $newlyUploaded = [];
    if (empty($errors)) {
        if (isset($_FILES['images']) && is_array($_FILES['images']['name'] ?? null)) {
            $hasUploadedFiles = false;
            foreach (($_FILES['images']['error'] ?? []) as $upErr) {
                if ((int)$upErr !== UPLOAD_ERR_NO_FILE) {
                    $hasUploadedFiles = true;
                    break;
                }
            }
            $remainingSlots = max(0, UPLOAD_MAX_FILES - count($keptImages));
            if ($hasUploadedFiles) {
                if ($remainingSlots === 0) {
                    $errors[] = 'You already have ' . UPLOAD_MAX_FILES . ' photos. Remove an existing photo before adding another.';
                } else {
                    $multiRes = handle_product_images_upload($_FILES['images'], $remainingSlots);
                    if (!$multiRes['ok']) {
                        $errors[] = $multiRes['error'];
                    } else {
                        $newlyUploaded = $multiRes['paths'];
                    }
                }
            }
        } elseif (isset($_FILES['image'])) {
            $uploadResult = handle_product_image_upload($_FILES['image']);
            if (!$uploadResult['ok']) {
                $errors[] = $uploadResult['error'];
            } elseif ($uploadResult['path'] !== null) {
                $newlyUploaded[] = $uploadResult['path'];
            }
        }
    }

    $finalImages = array_slice(array_values(array_unique(array_merge($keptImages, $newlyUploaded))), 0, UPLOAD_MAX_FILES);
    $uploadedPath = $finalImages[0] ?? '';

    if (empty($errors)) {
        if ($editing) {
            $upd = $pdo->prepare(
                'UPDATE products
                 SET category_id = ?, title = ?, description = ?, price = ?, compare_price = ?, deal_label = ?, is_negotiable = ?, product_condition = ?, location = ?, image_path = ?, status = ?, stock_qty = ?
                 WHERE product_id = ?'
            );
            $upd->execute([
                $form['category_id'],
                $form['title'],
                $form['description'],
                (float)$form['price'],
                $comparePriceVal,
                $form['deal_label'] !== '' ? $form['deal_label'] : null,
                $form['is_negotiable'],
                $form['product_condition'],
                $form['location'],
                $uploadedPath ?: null,
                $form['status'],
                $form['stock_qty'],
                $productId,
            ]);

            $pdo->prepare('DELETE FROM product_images WHERE product_id = ?')->execute([$productId]);
            $imgIns = $pdo->prepare('INSERT INTO product_images (product_id, image_path, sort_order) VALUES (?, ?, ?)');
            foreach ($finalImages as $idx => $imgPath) {
                $imgIns->execute([$productId, $imgPath, $idx]);
            }

            set_flash('success', 'Listing updated successfully.');
            redirect_to('product.php?id=' . $productId);
        } else {
            $ins = $pdo->prepare(
                'INSERT INTO products (seller_id, category_id, title, description, price, compare_price, deal_label, is_negotiable, product_condition, location, image_path, status, stock_qty)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $ins->execute([
                $userId,
                $form['category_id'],
                $form['title'],
                $form['description'],
                (float)$form['price'],
                $comparePriceVal,
                $form['deal_label'] !== '' ? $form['deal_label'] : null,
                $form['is_negotiable'],
                $form['product_condition'],
                $form['location'],
                $uploadedPath ?: null,
                $form['status'],
                $form['stock_qty'],
            ]);
            $newId = (int)$pdo->lastInsertId();

            $imgIns = $pdo->prepare('INSERT INTO product_images (product_id, image_path, sort_order) VALUES (?, ?, ?)');
            foreach ($finalImages as $idx => $imgPath) {
                $imgIns->execute([$newId, $imgPath, $idx]);
            }

            set_flash('success', 'Your item is now live on MSU Plug!');
            redirect_to('product.php?id=' . $newId);
        }
    }
}

$pageTitle = $editing ? 'Edit Listing' : 'Post New Listing';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="container form-wrap">
    <div class="page-head">
        <div>
            <h1><?= $editing ? 'Edit Listing' : 'Post an Item' ?></h1>
            <p class="text-muted" style="margin:0.2rem 0 0;">Post a single item or stock for your campus shop in under a minute.</p>
        </div>
        <a href="dashboard.php" class="btn btn-outline">&larr; Back to My Listings</a>
    </div>

    <div class="card">
        <?php if (!empty($errors)): ?>
            <div class="alert alert-error mb-2">
                <ul style="margin:0; padding-left:1.1rem;">
                    <?php foreach ($errors as $err): ?>
                        <li><?= e($err) ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>

        <form id="listingForm" method="post" action="listing_form.php<?= $editing ? '?id=' . $productId : '' ?>" enctype="multipart/form-data">
            <?= csrf_field() ?>
            <?php if ($editing): ?>
                <input type="hidden" name="product_id" value="<?= $productId ?>">
            <?php endif; ?>

            <div class="form-group">
                <label for="title">Item Title</label>
                <input type="text" id="title" name="title" class="form-control" value="<?= e($form['title']) ?>" required placeholder="e.g. HP ProBook 430 G6 or CIT 204 Textbook">
            </div>

            <div class="price-row">
                <div class="form-group">
                    <label for="category_id">Category</label>
                    <select id="category_id" name="category_id" class="form-control" required>
                        <option value="" disabled <?= (int)$form['category_id'] <= 0 ? 'selected' : '' ?>>Choose the matching category...</option>
                        <?php foreach ($categories as $cat): ?>
                            <option value="<?= (int)$cat['category_id'] ?>" <?= (int)$form['category_id'] === (int)$cat['category_id'] ? 'selected' : '' ?>>
                                <?= e($cat['category_name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <div id="categoryHint" class="category-hint" aria-live="polite"></div>
                </div>

                <div class="form-group">
                    <label for="price">Selling Price (KES)</label>
                    <input type="number" id="price" name="price" class="form-control" min="1" step="1" value="<?= e((string)$form['price']) ?>" required placeholder="e.g. 1500">
                </div>
            </div>

            <?php if ($isAdmin): ?>
                <div class="price-row">
                    <div class="form-group">
                        <label for="compare_price">Original &ldquo;Was&rdquo; Price <small class="text-muted">(admin offer only, shows % OFF badge)</small></label>
                        <input type="number" id="compare_price" name="compare_price" class="form-control" min="1" step="1" value="<?= e((string)$form['compare_price']) ?>" placeholder="e.g. 2200">
                        <small id="discountPreviewHint" class="text-muted"></small>
                    </div>

                    <div class="form-group">
                        <label for="deal_label">Deal / Offer Badge <small class="text-muted">(admin only)</small></label>
                        <select id="deal_label" name="deal_label" class="form-control">
                            <option value="">Regular Listing (No promo badge)</option>
                            <?php foreach (DEAL_LABELS as $dl): ?>
                                <option value="<?= e($dl) ?>" <?= $form['deal_label'] === $dl ? 'selected' : '' ?>><?= e($dl) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
            <?php endif; ?>

            <div class="form-group" style="display:flex; align-items:center; gap:0.5rem;">
                <input type="checkbox" id="is_negotiable" name="is_negotiable" value="1" <?= !empty($form['is_negotiable']) ? 'checked' : '' ?> style="width:16px; height:16px; accent-color:var(--primary);">
                <label for="is_negotiable" style="margin:0; font-weight:500; cursor:pointer;">Allow buyers to send price offers (&ldquo;Make an Offer&rdquo; / counter-offer)</label>
            </div>

            <div class="price-row">
                <div class="form-group">
                    <label for="product_condition">Condition</label>
                    <select id="product_condition" name="product_condition" class="form-control">
                        <?php foreach (PRODUCT_CONDITIONS as $cond): ?>
                            <option value="<?= e($cond) ?>" <?= $form['product_condition'] === $cond ? 'selected' : '' ?>><?= e($cond) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="form-group">
                    <label for="location">Pickup / Campus Zone</label>
                    <select id="location" name="location" class="form-control">
                        <?php foreach (CAMPUS_LOCATIONS as $loc): ?>
                            <option value="<?= e($loc) ?>" <?= $form['location'] === $loc ? 'selected' : '' ?>><?= e($loc) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <div class="price-row">
                <div class="form-group">
                    <label for="stock_qty">Quantity Available</label>
                    <input type="number" id="stock_qty" name="stock_qty" class="form-control" min="1" max="9999" value="<?= (int)$form['stock_qty'] ?>" required>
                    <small class="text-muted">Set to 1 for a single item, or higher if you have multiple in stock.</small>
                </div>

                <?php if ($editing): ?>
                    <div class="form-group">
                        <label for="status">Listing Status</label>
                        <select id="status" name="status" class="form-control">
                            <option value="available" <?= $form['status'] === 'available' ? 'selected' : '' ?>>Available</option>
                            <option value="reserved" <?= $form['status'] === 'reserved' ? 'selected' : '' ?>>Reserved</option>
                            <option value="sold" <?= $form['status'] === 'sold' ? 'selected' : '' ?>>Sold</option>
                        </select>
                    </div>
                <?php endif; ?>
            </div>

            <div class="form-group">
                <label for="description">Detailed Description</label>
                <textarea id="description" name="description" rows="4" class="form-control" required
                    placeholder="Describe specs, condition, accessories included, and preferred meetup points around Maseno..."><?= e($form['description']) ?></textarea>
            </div>

            <div class="form-group">
                <label for="productImageInput">Product Photos <small class="text-muted">(Up to <?= UPLOAD_MAX_FILES ?> photos &bull; pick all at once or add one by one &bull; auto-compressed)</small></label>
                <input type="file" id="productImageInput" name="images[]" class="form-control" accept="image/jpeg,image/png,image/webp,image/gif" multiple data-max-photos="<?= UPLOAD_MAX_FILES ?>" data-existing-photos="<?= count($existingImages) ?>">
                <small id="uploadCompressionStatus" class="text-muted" style="display:block; margin-top:0.35rem;"></small>
                <?php if (!empty($existingImages)): ?>
                    <div class="mt-1">
                        <small class="text-muted">Current photos (check any photo to remove it):</small>
                        <div class="edit-gallery-grid mt-1">
                            <?php foreach ($existingImages as $imgPath): ?>
                                <label class="edit-gallery-item">
                                    <img src="<?= e(product_image_url($imgPath)) ?>" alt="Current listing photo">
                                    <span><input type="checkbox" name="remove_images[]" value="<?= e($imgPath) ?>"> Remove</span>
                                </label>
                            <?php endforeach; ?>
                        </div>
                    </div>
                <?php endif; ?>
                <div id="productPreviewGrid" class="edit-gallery-grid mt-1"></div>
            </div>

            <div style="display:flex; gap:0.75rem; justify-content:flex-end;">
                <a href="dashboard.php" class="btn btn-outline">Cancel</a>
                <button type="submit" class="btn btn-primary"><?= $editing ? 'Save Changes' : 'Publish Listing' ?></button>
            </div>
        </form>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
