<?php
/**
 * Shared Header & Editorial Navigation (Clean Light Topbar)
 */

declare(strict_types=1);

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/notifications.php';

$currentUser = current_user();
$notifSummary = $currentUser
    ? get_user_notifications(get_db(), (int)$currentUser['user_id'], (string)$currentUser['role'])
    : ['unread_messages' => 0, 'order_alerts' => 0, 'pending_reports' => 0, 'total' => 0, 'items' => []];
$unreadCount = (int)$notifSummary['unread_messages'];
$orderAlertCount = (int)$notifSummary['order_alerts'];
$pendingReportCount = (int)$notifSummary['pending_reports'];
$totalNotifCount = (int)$notifSummary['total'];
$myListingCount = $currentUser ? user_listing_count((int)$currentUser['user_id']) : 0;
$flashes = consume_flashes();
$currentPage = basename($_SERVER['PHP_SELF'] ?? 'index.php');
$pageTitle = isset($pageTitle) && $pageTitle !== ''
    ? (str_contains($pageTitle, APP_NAME) ? $pageTitle : $pageTitle . ' — ' . APP_NAME)
    : APP_NAME . ' — Maseno University';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= e($pageTitle) ?></title>
    <link rel="icon" type="image/svg+xml" href="assets/img/favicon.svg">
    <link rel="icon" type="image/png" sizes="64x64" href="assets/img/favicon.png">
    <link rel="shortcut icon" href="favicon.ico">
    <link rel="manifest" href="manifest.webmanifest">
    <meta name="theme-color" content="#164433">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <meta name="apple-mobile-web-app-title" content="MSU Plug">
    <link rel="apple-touch-icon" href="assets/img/icon-192.png">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Fraunces:opsz,wght@9..144,500;9..144,600;9..144,700&family=Plus+Jakarta+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="assets/css/style.css">
</head>
<body>
<header class="site-header">
    <div class="container header-inner">
        <a href="index.php" class="brand">
            <span class="brand-mark" aria-hidden="true">M</span>
            <span class="brand-text">
                <strong>MSU Plug</strong>
                <small>Maseno University</small>
            </span>
        </a>

        <nav class="main-nav" id="mainNav">
            <a href="index.php#catalog" class="<?= $currentPage === 'index.php' ? 'active' : '' ?>">Browse</a>
            <?php if ($currentUser && (in_array($currentUser['role'], ['seller', 'admin'], true) || $myListingCount > 0)): ?>
                <a href="dashboard.php" class="<?= $currentPage === 'dashboard.php' ? 'active' : '' ?>">My listings</a>
            <?php endif; ?>
            <a href="messages.php" class="<?= $currentPage === 'messages.php' ? 'active' : '' ?>">
                Messages
                <?php if ($unreadCount > 0): ?>
                    <span class="nav-pill"><?= $unreadCount ?></span>
                <?php endif; ?>
            </a>
            <?php if ($currentUser): ?>
                <a href="orders.php" class="<?= $currentPage === 'orders.php' ? 'active' : '' ?>">
                    Orders
                    <?php if ($orderAlertCount > 0): ?>
                        <span class="nav-pill" id="ordersNavBadge"><?= $orderAlertCount ?></span>
                    <?php endif; ?>
                </a>
            <?php endif; ?>
            <a href="safety.php" class="<?= $currentPage === 'safety.php' ? 'active' : '' ?>">Help &amp; Safety</a>
            <?php if ($currentUser && $currentUser['role'] === 'admin'): ?>
                <a href="admin.php" class="<?= $currentPage === 'admin.php' ? 'active' : '' ?>">
                    Admin
                    <?php if ($pendingReportCount > 0): ?>
                        <span class="nav-pill nav-pill-warn" id="adminNavBadge"><?= $pendingReportCount ?></span>
                    <?php endif; ?>
                </a>
            <?php endif; ?>
        </nav>

        <form action="index.php#catalog" method="get" class="header-search" role="search">
            <span class="search-icon" aria-hidden="true">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/></svg>
            </span>
            <input type="search" name="q" value="<?= e($_GET['q'] ?? '') ?>" placeholder="Search textbooks, laptops..." aria-label="Search marketplace listings">
        </form>

        <div class="header-actions">
            <button type="button" class="btn btn-outline btn-pill install-app-btn" id="installAppBtn" title="Install MSU Plug app on your phone or computer">
                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
                <span>Install App</span>
            </button>
            <?php if ($currentUser): ?>
                <div class="notif-menu">
                    <button type="button" class="icon-btn" id="notifBellBtn" title="Notifications" aria-label="Notifications" aria-expanded="false">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><path d="M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9"/><path d="M10.3 21a1.94 1.94 0 0 0 3.4 0"/></svg>
                        <span class="bell-count" id="notifBellCount"<?= $totalNotifCount > 0 ? '' : ' hidden' ?>>
                            <?= $totalNotifCount > 99 ? '99+' : $totalNotifCount ?>
                        </span>
                    </button>
                    <div class="notif-dropdown" id="notifDropdown" role="region" aria-label="Notifications list">
                        <div class="notif-dropdown-head">
                            <strong>Notifications</strong>
                            <button type="button" class="notif-perm-btn" id="enableBrowserNotifsBtn" hidden>Enable alerts</button>
                        </div>
                        <div class="notif-list" id="notifList">
                            <?php if (empty($notifSummary['items'])): ?>
                                <div class="notif-empty">You&rsquo;re all caught up! New orders, M-Pesa updates, and messages appear here.</div>
                            <?php else: ?>
                                <?php foreach ($notifSummary['items'] as $nItem): ?>
                                    <a href="<?= e($nItem['url']) ?>" class="notif-item notif-type-<?= e($nItem['type']) ?>">
                                        <div class="notif-item-top">
                                            <strong><?= e($nItem['title']) ?></strong>
                                            <small><?= e($nItem['time']) ?></small>
                                        </div>
                                        <span><?= e($nItem['body']) ?></span>
                                    </a>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
                <a href="listing_form.php" class="btn btn-primary btn-pill">+ Sell an item</a>
                <div class="avatar-menu">
                    <button type="button" class="avatar-btn" id="avatarMenuBtn" aria-expanded="false" title="<?= e($currentUser['full_name']) ?>">
                        <?= e(user_initials($currentUser['full_name'])) ?>
                    </button>
                    <div class="avatar-dropdown" id="avatarDropdown">
                        <div class="avatar-dropdown-head">
                            <strong><?= e($currentUser['full_name']) ?></strong>
                            <small><?= e($currentUser['email']) ?> &bull; <?= e(ucfirst($currentUser['role'])) ?></small>
                        </div>
                        <a href="profile.php">Profile &amp; Password</a>
                        <a href="watchlist.php">Saved Items</a>
                        <a href="dashboard.php">My Listings</a>
                        <a href="listing_form.php">Post an Item</a>
                        <a href="messages.php">Messages &amp; Enquiries</a>
                        <a href="orders.php">Orders &amp; Reservations</a>
                        <?php if ($currentUser['role'] === 'admin'): ?>
                            <a href="admin.php">Admin Moderation</a>
                        <?php endif; ?>
                        <form method="post" action="logout.php" style="margin:0;">
                            <?= csrf_field() ?>
                            <button type="submit" class="avatar-logout-btn">Log out</button>
                        </form>
                    </div>
                </div>
            <?php else: ?>
                <a href="login.php" class="btn btn-outline btn-pill">Log in</a>
                <a href="login.php?next=listing_form.php" class="btn btn-primary btn-pill">+ Sell an item</a>
            <?php endif; ?>

            <button type="button" class="nav-toggle" id="navToggle" aria-expanded="false" aria-controls="mainNav" aria-label="Toggle navigation">
                <span></span><span></span><span></span>
            </button>
        </div>
    </div>
</header>

<main class="site-main">
    <?php if (!empty($flashes)): ?>
        <div class="container flash-stack">
            <?php foreach ($flashes as $flash): ?>
                <div class="alert alert-<?= e($flash['type']) ?>" role="alert">
                    <span><?= e($flash['message']) ?></span>
                    <button type="button" class="alert-close" data-dismiss-alert aria-label="Dismiss">&times;</button>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
