<?php
/**
 * Help, Support & Campus Safety Center
 */

declare(strict_types=1);

$pageTitle = 'Help & Campus Safety';
require_once __DIR__ . '/../includes/header.php';

$waBase = 'https://wa.me/' . SUPPORT_WHATSAPP_NUMBER;
$supportTopics = [
    [
        'title' => 'M-Pesa & Payment Help',
        'desc'  => 'STK Push timeout, direct M-Pesa confirmation code, or payment dispute.',
        'msg'   => 'Hello MSU Plug Support, I need help with an M-Pesa order payment.',
    ],
    [
        'title' => 'Report Listing or User',
        'desc'  => 'Flag suspicious pricing, counterfeit items, or a no-show meetup.',
        'msg'   => 'Hello MSU Plug Support, I would like to report a suspicious listing or user.',
    ],
    [
        'title' => 'Account & Verification',
        'desc'  => 'Help upgrading to seller, verification status, or account access.',
        'msg'   => 'Hello MSU Plug Support, I need help with my account or verification.',
    ],
    [
        'title' => 'General Question',
        'desc'  => 'Ask anything about buying, selling, or campus pickup zones.',
        'msg'   => 'Hello MSU Plug Support, I have a question about the marketplace.',
    ],
];
?>

<div class="container mt-2">
    <div class="page-head">
        <div>
            <h1>Help, Support &amp; Campus Safety</h1>
            <p class="text-muted" style="margin:0.2rem 0 0;">Guides, quick answers, and direct WhatsApp support for Maseno University traders.</p>
        </div>
        <div style="display:flex; gap:0.55rem; flex-wrap:wrap;">
            <button type="button" class="btn btn-outline" data-open-assistant>Open Support Assistant</button>
            <a href="<?= e(SUPPORT_WHATSAPP_URL) ?>" target="_blank" rel="noopener noreferrer" class="btn btn-primary">
                WhatsApp Support
            </a>
        </div>
    </div>

    <div class="card support-hero-card mb-2">
        <div class="support-hero-inner">
            <div>
                <span class="verified-badge" style="margin-bottom:0.45rem;">Official Campus Support Desk</span>
                <h2 style="margin:0 0 0.35rem; font-size:1.3rem;">Need immediate help with an order or listing?</h2>
                <p class="text-muted" style="margin:0;">
                    Message our MSU Plug support team directly on WhatsApp, or pick a specific topic below to start a pre-filled chat.
                </p>
            </div>
            <div class="support-hero-actions">
                <a href="<?= e(SUPPORT_WHATSAPP_URL) ?>" target="_blank" rel="noopener noreferrer" class="btn btn-primary">
                    Chat on WhatsApp Now
                </a>
                <a href="orders.php" class="btn btn-outline">Check My Orders</a>
            </div>
        </div>

        <div class="support-topic-grid">
            <?php foreach ($supportTopics as $topic): ?>
                <a href="<?= e($waBase . '?text=' . rawurlencode($topic['msg'])) ?>"
                   target="_blank"
                   rel="noopener noreferrer"
                   class="support-topic-btn">
                    <strong><?= e($topic['title']) ?> &rarr;</strong>
                    <span class="text-muted"><?= e($topic['desc']) ?></span>
                </a>
            <?php endforeach; ?>
        </div>
    </div>

    <h2 class="serif-heading" style="margin:1.5rem 0 0.75rem; font-size:1.3rem;">Campus Safety Guidelines</h2>
    <div class="stats-grid" style="grid-template-columns: repeat(auto-fit, minmax(240px, 1fr));">
        <div class="card">
            <h3 style="margin-top:0; font-size:1.05rem; color:var(--primary);">1. Meet in Public Campus Spots</h3>
            <p class="text-muted" style="margin-bottom:0;">
                Arrange item inspections during daylight hours at busy, well-lit locations such as Maseno Main Gate, the Student Center, or near Lecture Halls. Avoid isolated rooms when meeting first-time sellers or buyers.
            </p>
        </div>
        <div class="card">
            <h3 style="margin-top:0; font-size:1.05rem; color:var(--primary);">2. How M-Pesa &amp; Inspection Work</h3>
            <p class="text-muted" style="margin-bottom:0;">
                Always test electronics and inspect items at a public spot. You can either pay via <strong>M-Pesa STK Push</strong> on MSU Plug (which records your order, unlocks the seller&rsquo;s phone number, and gives you a 6-digit handover PIN) or reserve first, inspect in person, and then pay or log your M-Pesa code on-platform at the meetup. Never send unrecorded off-platform deposits.
            </p>
        </div>
        <div class="card">
            <h3 style="margin-top:0; font-size:1.05rem; color:var(--primary);">3. Keep Enquiries on Platform</h3>
            <p class="text-muted" style="margin-bottom:0;">
                Use the built-in <strong>Messages</strong> thread so your enquiry history, agreed price, and meetup details stay tied to the specific listing ID. Report suspicious posts immediately.
            </p>
        </div>
        <div class="card">
            <h3 style="margin-top:0; font-size:1.05rem; color:var(--primary);">4. Check Seller Trust Score</h3>
            <p class="text-muted" style="margin-bottom:0;">
                Tap any <strong>Trust XX/100</strong> badge on a listing or seller storefront to view its full breakdown: confirmed student email, admin seller verification, completed M-Pesa orders, verified buyer reviews, and chat response rate.
            </p>
        </div>
    </div>

    <div class="card mt-2">
        <h2 class="serif-heading" style="margin:0 0 0.9rem; font-size:1.3rem;">Frequently Asked Questions</h2>
        <div class="faq-list">
            <details class="faq-item" open>
                <summary>How do M-Pesa STK Push and Direct Send Money work?</summary>
                <p class="text-muted">
                    After reserving an item on its listing page or opening an order in <strong>Orders</strong>, click <strong>Pay with M-Pesa</strong>. You can pay via STK Push or send directly to the seller&rsquo;s phone and submit your M-Pesa confirmation code for verification.
                </p>
            </details>
            <details class="faq-item">
                <summary>Why isn&rsquo;t a listing automatically marked &ldquo;Sold&rdquo; after one payment?</summary>
                <p class="text-muted">
                    Sellers who stock multiple units (such as textbooks, food, or accessories) keep their listing active for other buyers. Sellers manually switch a listing to <strong>Sold</strong> in <strong>My Listings</strong> once stock is finished.
                </p>
            </details>
            <details class="faq-item">
                <summary>How do I confirm a meetup and rate the seller?</summary>
                <p class="text-muted">
                    Once you receive and inspect your item at the campus meetup spot, tap <strong>Confirm Meetup Happened</strong> on the listing page or inside <strong>Orders</strong>. You can then leave a 1&ndash;5 star review for the seller.
                </p>
            </details>
            <details class="faq-item">
                <summary>How many photos can I upload for a listing?</summary>
                <p class="text-muted">
                    You can upload up to <strong>4 photos</strong> per listing (up to 8 MB each in JPG, PNG, WebP, or GIF format). Clear multi-angle photos help buyers inspect your item before meeting.
                </p>
            </details>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
