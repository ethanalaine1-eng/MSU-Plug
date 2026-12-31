<?php
/**
 * Terms & Conditions Page
 */

declare(strict_types=1);

$pageTitle = 'Terms & Conditions';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="container form-wrap" style="max-width:860px;">
    <div class="page-head">
        <div>
            <h1>Terms &amp; Conditions</h1>
            <p class="text-muted" style="margin:0.2rem 0 0;">Last updated: <?= date('F j, Y') ?> &bull; Rules for trading on MSU Plug</p>
        </div>
        <div style="display:flex; gap:0.5rem; flex-wrap:wrap;">
            <a href="privacy" class="btn btn-outline">Privacy Policy</a>
            <a href="./" class="btn btn-outline">&larr; Back to Marketplace</a>
        </div>
    </div>

    <div class="card" style="display:flex; flex-direction:column; gap:1.15rem;">
        <section>
            <h2 style="margin:0 0 0.4rem; font-size:1.12rem;">1. Campus Eligibility &amp; Accounts</h2>
            <p class="text-muted" style="margin:0;">
                MSU Plug serves Maseno University students, staff, and verified local traders around Siriba, College Campus, Main Gate, Nyawita, Mabungo, Tsunami, and Maseno Town. You must register with an accurate email address (verified via 6-digit OTP) and keep your login credentials private.
            </p>
        </section>

        <section>
            <h2 style="margin:0 0 0.4rem; font-size:1.12rem;">2. Honest Listings &amp; Prohibited Items</h2>
            <p class="text-muted" style="margin:0;">
                Sellers must upload genuine photos of the item for sale, select the accurate category and condition, state a truthful price in KES, and specify a public Maseno University pickup place. Stolen goods, weapons, illegal substances, counterfeit items, and exam malpractice materials are strictly banned and will result in listing removal and account suspension.
            </p>
        </section>

        <section>
            <h2 style="margin:0 0 0.4rem; font-size:1.12rem;">3. Payments, Pickup &amp; Handover PINs</h2>
            <p class="text-muted" style="margin:0;">
                Orders are placed via M-Pesa checkout on MSU Plug, which keeps both parties&rsquo; phone numbers private and generates a private 6-digit handover PIN. Buyers and sellers must meet in daylight at public university landmarks and inspect items thoroughly before sharing the handover PIN or tapping <strong>Confirm Pickup Happened</strong>.
            </p>
        </section>

        <section>
            <h2 style="margin:0 0 0.4rem; font-size:1.12rem;">4. 48-Hour Campus Return Policy</h2>
            <p class="text-muted" style="margin:0;">
                If a paid item handed over at pickup is faulty, damaged, missing promised accessories, or materially different from its listing, the buyer may submit a return request inside <a href="orders">Orders</a> within <strong>48 hours</strong> of order completion. Approved returns are handed back at the seller&rsquo;s specified university pickup place. Requests after 48 hours or for buyer-caused damage are not eligible.
            </p>
        </section>

        <section>
            <h2 style="margin:0 0 0.4rem; font-size:1.12rem;">5. Reviews, Blocking &amp; Moderation</h2>
            <p class="text-muted" style="margin:0;">
                Star ratings and seller reviews are restricted strictly to verified completed M-Pesa orders. Users may block or report abusive accounts, scams, or pickup no-shows from listing pages, seller storefronts, or Orders. All permanent account bans and deletions are reviewed and approved by the Main Administrator.
            </p>
        </section>

        <section>
            <h2 style="margin:0 0 0.4rem; font-size:1.12rem;">6. Platform Role &amp; Disputes</h2>
            <p class="text-muted" style="margin:0;">
                MSU Plug provides the listing, order tracking, M-Pesa verification, and safety moderation platform for campus peers. If a dispute cannot be resolved between buyer and seller, submit a report on the order or contact <a href="<?= e(SUPPORT_WHATSAPP_URL) ?>" target="_blank" rel="noopener noreferrer">WhatsApp Support</a>.
            </p>
        </section>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
