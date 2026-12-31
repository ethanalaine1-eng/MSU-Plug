<?php
/**
 * Privacy Policy Page
 */

declare(strict_types=1);

$pageTitle = 'Privacy Policy';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="container form-wrap" style="max-width:860px;">
    <div class="page-head">
        <div>
            <h1>Privacy Policy</h1>
            <p class="text-muted" style="margin:0.2rem 0 0;">Last updated: <?= date('F j, Y') ?> &bull; Applies to MSU Plug</p>
        </div>
        <div style="display:flex; gap:0.5rem; flex-wrap:wrap;">
            <a href="terms" class="btn btn-outline">Terms &amp; Conditions</a>
            <a href="./" class="btn btn-outline">&larr; Back to Marketplace</a>
        </div>
    </div>

    <div class="card" style="display:flex; flex-direction:column; gap:1.15rem;">
        <section>
            <h2 style="margin:0 0 0.4rem; font-size:1.12rem;">1. Information We Collect</h2>
            <p class="text-muted" style="margin:0;">
                When you create an account or trade on <strong>MSU Plug</strong>, we collect only what is needed to run the Maseno University campus marketplace:
            </p>
            <ul style="margin:0.5rem 0 0; padding-left:1.25rem; color:var(--text-muted); font-size:0.93rem;">
                <li><strong>Account details:</strong> Full name, email address, Kenyan phone number, campus zone, and optional storefront bio.</li>
                <li><strong>Listing &amp; order data:</strong> Item descriptions, uploaded photos, university pickup places, order status, M-Pesa checkout/receipt references, and 48-hour return requests.</li>
                <li><strong>Safety &amp; security records:</strong> Login rate-limit keys, session tokens, user blocks, and safety reports submitted to moderators.</li>
            </ul>
        </section>

        <section>
            <h2 style="margin:0 0 0.4rem; font-size:1.12rem;">2. Encryption &amp; Contact Privacy</h2>
            <p class="text-muted" style="margin:0;">
                Your full name, email address, and phone number are encrypted at rest using <strong>AES-256-GCM</strong>, login lookups use keyed <strong>HMAC-SHA256</strong> hashes, and passwords are hashed with <strong>bcrypt</strong>. User phone numbers are kept completely private and are never displayed to other buyers, sellers, or in public listings or order pages.
            </p>
        </section>

        <section>
            <h2 style="margin:0 0 0.4rem; font-size:1.12rem;">3. Uploaded Photos</h2>
            <p class="text-muted" style="margin:0;">
                Product images uploaded to MSU Plug are re-encoded on upload to strip hidden EXIF camera and GPS location metadata before being displayed.
            </p>
        </section>

        <section>
            <h2 style="margin:0 0 0.4rem; font-size:1.12rem;">4. Cookies &amp; Local Storage</h2>
            <p class="text-muted" style="margin:0;">
                MSU Plug uses strict <code>HttpOnly</code> session cookies for sign-in and CSRF protection, optional 30-day &ldquo;Keep me signed in&rdquo; cookies (stored hashed on the server), and browser local storage solely to cache seen notification IDs and PWA install prompt dismissal. We do not run third-party ad trackers.
            </p>
        </section>

        <section>
            <h2 style="margin:0 0 0.4rem; font-size:1.12rem;">5. Emails &amp; Notifications</h2>
            <p class="text-muted" style="margin:0;">
                Email is used strictly for account security: 6-digit signup verification, password resets, and email-change OTP confirmations. We do not send marketing spam. In-app toast and browser alerts can be turned on or off anytime in <a href="settings">Account Settings</a>.
            </p>
        </section>

        <section>
            <h2 style="margin:0 0 0.4rem; font-size:1.12rem;">6. Your Controls</h2>
            <p class="text-muted" style="margin:0;">
                You can edit your profile or bio in <a href="profile">Profile</a>, verify a new email, pause listings with <strong>Seller Away Mode</strong>, unblock users, or sign out of all remembered devices from <a href="settings">Account Settings</a>. For account removal or data questions, contact <a href="<?= e(SUPPORT_WHATSAPP_URL) ?>" target="_blank" rel="noopener noreferrer">WhatsApp Support</a>.
            </p>
        </section>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
