<?php
/**
 * Site Footer & Support Widget
 */

declare(strict_types=1);
?>
</main>

<footer class="site-footer">
    <div class="container footer-grid">
        <div>
            <div class="brand footer-brand">
                <span class="brand-mark" aria-hidden="true">M</span>
                <span class="brand-text">
                    <strong style="color:#fff;">MSU Plug</strong>
                    <small style="color:#a7c4b5;">Maseno University Campus Trade</small>
                </span>
            </div>
            <p class="footer-note">
                Campus buy-and-sell around Maseno University: Siriba, Nyawita, Mabungo and Maseno Town.
            </p>
        </div>
        <div>
            <h4>Marketplace</h4>
            <ul>
                <li><a href="./#catalog">Browse Listings</a></li>
                <li><a href="listing_form">Sell an Item</a></li>
                <li><a href="orders">Orders &amp; 48h Returns</a></li>
                <li><a href="safety">Campus Safety Guide</a></li>
                <li><a href="privacy">Privacy Policy</a></li>
                <li><a href="terms">Terms &amp; Conditions</a></li>
                <li><button type="button" class="footer-install-link" data-install-app>Install MSU Plug App</button></li>
            </ul>
        </div>
        <div>
            <h4>Campus Pickup Zones</h4>
            <ul>
                <li>Main Gate &amp; Student Center</li>
                <li>Siriba &amp; College Campus</li>
                <li>Nyawita &amp; Tsunami Hostels</li>
                <li>Mabungo &amp; Maseno Town</li>
            </ul>
        </div>
        <div>
            <h4>Safe Trading &amp; Support</h4>
            <p class="footer-note">
                Checkout with M-Pesa on MSU Plug to keep phone numbers private, generate your 6-digit pickup PIN, collect at the seller&rsquo;s university pickup place, and use our 48-hour campus return option if anything is wrong.
            </p>
            <p class="footer-note" style="margin-top:10px;">
                <a href="safety" class="footer-support-link" style="margin-right:12px;">Help &amp; Safety Center</a>
                <a href="<?= e(SUPPORT_WHATSAPP_URL) ?>" target="_blank" rel="noopener noreferrer" class="footer-support-link">
                    WhatsApp Support
                </a>
            </p>
        </div>
    </div>
    <div class="container footer-bottom">
        <span>&copy; <?= date('Y') ?> MSU Plug. All rights reserved.</span>
        <span style="display:flex; gap:1rem; flex-wrap:wrap;">
            <a href="privacy">Privacy Policy</a>
            <a href="terms">Terms &amp; Conditions</a>
            <a href="safety">Safety &amp; Help</a>
        </span>
    </div>
</footer>

<div class="notif-toast-stack" id="notifToastStack" aria-live="polite"></div>

<button type="button" class="back-to-top" id="backToTop" title="Back to top" aria-label="Back to top">
    &uarr; Top
</button>

<div class="assistant-widget" aria-live="polite">
    <div class="assistant-panel" id="assistantPanel" role="dialog" aria-label="MSU Plug Help and Support Assistant">
        <div class="assistant-head">
            <div>
                <strong>MSU Plug Help &amp; Support</strong>
                <small><span class="assistant-online-dot" aria-hidden="true"></span>Maseno Campus Support Desk</small>
            </div>
            <button type="button" class="assistant-close" id="assistantClose" aria-label="Close assistant">&times;</button>
        </div>
        <div class="assistant-body">
            <div class="assistant-messages" id="assistantMessages">
                <div class="assistant-msg bot">
                    <p>Hi! Pick a topic below or ask a question about buying, selling, or M-Pesa on MSU Plug.</p>
                </div>
            </div>
            <div class="assistant-chips">
                <button type="button" class="assistant-chip" data-faq-topic="buy">Buy safely</button>
                <button type="button" class="assistant-chip" data-faq-topic="sell">Sell &amp; photos</button>
                <button type="button" class="assistant-chip" data-faq-topic="mpesa">M-Pesa help</button>
                <button type="button" class="assistant-chip" data-faq-topic="zones">Pickup places</button>
                <button type="button" class="assistant-chip" data-faq-topic="trust">Trust Score</button>
                <button type="button" class="assistant-chip" data-faq-topic="report">Report issue</button>
            </div>
            <form class="assistant-form" id="assistantForm" autocomplete="off">
                <input type="text" id="assistantInput" class="assistant-input" maxlength="200" placeholder="Type a question (e.g. refund, photos)..." aria-label="Ask a support question">
                <button type="submit" class="assistant-send">Ask</button>
            </form>
            <div class="assistant-footer-actions">
                <a href="safety" class="assistant-center-link">Visit Help Center</a>
                <a href="<?= e(SUPPORT_WHATSAPP_URL) ?>"
                   id="assistantWhatsappBtn"
                   data-whatsapp-base="<?= e('https://wa.me/' . SUPPORT_WHATSAPP_NUMBER) ?>"
                   target="_blank"
                   rel="noopener noreferrer"
                   class="btn btn-primary btn-sm assistant-wa-btn">
                    Chat on WhatsApp Support
                </a>
            </div>
        </div>
    </div>
    <button type="button" class="assistant-fab" id="assistantToggle" aria-expanded="false" aria-controls="assistantPanel">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg>
        <span>Help &amp; Support</span>
    </button>
</div>

<div class="install-popup" id="installBanner" role="dialog" aria-label="Install MSU Plug app" hidden>
    <img src="assets/img/icon-192.png" alt="MSU Plug icon" class="install-popup-icon">
    <div class="install-popup-copy">
        <strong>Install MSU Plug App</strong>
        <span>Quick access from your home screen</span>
    </div>
    <button type="button" class="btn btn-primary btn-sm install-popup-cta" id="installAppBtn" data-install-app>Install</button>
    <button type="button" class="install-popup-close" id="dismissInstallBtn" title="Dismiss" aria-label="Dismiss install prompt">&times;</button>
</div>

<div class="modal-backdrop" id="installAppModal" role="dialog" aria-modal="true" aria-labelledby="installAppTitle">
    <div class="modal-card">
        <div style="display:flex; justify-content:space-between; align-items:center;">
            <h3 id="installAppTitle" style="margin:0;">Install MSU Plug App</h3>
            <button type="button" class="alert-close" data-close-modal>&times;</button>
        </div>
        <p class="text-muted" style="font-size:0.88rem; margin:0.45rem 0 0.85rem;">
            Add <strong>MSU Plug</strong> to your home screen or desktop for faster access like a native app.
        </p>
        <div class="install-steps">
            <div class="install-step">
                <strong>Android (Chrome / Edge)</strong>
                <span class="text-muted">Tap the browser menu (&vellip;) and select <strong>Install app</strong> or <strong>Add to Home screen</strong>.</span>
            </div>
            <div class="install-step">
                <strong>iPhone / iPad (Safari)</strong>
                <span class="text-muted">Tap the <strong>Share</strong> icon (&uarr;) at the bottom bar, then choose <strong>Add to Home Screen</strong>.</span>
            </div>
            <div class="install-step">
                <strong>Windows / Mac (Chrome / Edge)</strong>
                <span class="text-muted">Click the install icon in the right side of the address bar or open browser menu &rarr; <strong>Install MSU Plug</strong>.</span>
            </div>
        </div>
        <div style="display:flex; justify-content:flex-end; margin-top:1rem;">
            <button type="button" class="btn btn-primary" data-close-modal>Got it</button>
        </div>
    </div>
</div>

<script src="assets/js/app.js?v=<?= (int)@filemtime(__DIR__ . '/../public/assets/js/app.js') ?>"></script>
</body>
</html>
