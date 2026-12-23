/**
 * MSU Plug — Client-side Enhancements & Validation (CSP strict, zero inline JS)
 */
let msuDeferredInstallPrompt = null;

if ('serviceWorker' in navigator) {
    navigator.serviceWorker.register('sw.js', { updateViaCache: 'none' }).catch(() => undefined);
}

window.addEventListener('beforeinstallprompt', (e) => {
    e.preventDefault();
    msuDeferredInstallPrompt = e;
    window.dispatchEvent(new CustomEvent('msu-install-ready'));
});

document.addEventListener('DOMContentLoaded', () => {
    // Mobile navigation toggle & outside-tap dismissal
    const navToggle = document.getElementById('navToggle');
    const mainNav = document.getElementById('mainNav');
    if (navToggle && mainNav) {
        navToggle.addEventListener('click', (e) => {
            e.stopPropagation();
            const isOpen = mainNav.classList.toggle('open');
            navToggle.setAttribute('aria-expanded', String(isOpen));
        });
        mainNav.addEventListener('click', (e) => e.stopPropagation());
        document.addEventListener('click', () => {
            mainNav.classList.remove('open');
            navToggle.setAttribute('aria-expanded', 'false');
        });
    }

    // Avatar dropdown menu
    const avatarBtn = document.getElementById('avatarMenuBtn');
    const avatarDropdown = document.getElementById('avatarDropdown');
    if (avatarBtn && avatarDropdown) {
        avatarBtn.addEventListener('click', (e) => {
            e.stopPropagation();
            const open = avatarDropdown.classList.toggle('open');
            avatarBtn.setAttribute('aria-expanded', String(open));
        });
        document.addEventListener('click', () => {
            avatarDropdown.classList.remove('open');
            avatarBtn.setAttribute('aria-expanded', 'false');
        });
    }

    // Delegated UI handlers (survive silent background content updates)
    document.addEventListener('click', async (e) => {
        const target = e.target instanceof Element ? e.target : null;
        if (!target) return;

        // Dismiss flash alerts
        const dismissBtn = target.closest('[data-dismiss-alert]');
        if (dismissBtn) {
            dismissBtn.parentElement?.remove();
            return;
        }

        // Mobile catalog filter toggle
        const filterToggleBtn = target.closest('#filterToggleBtn');
        if (filterToggleBtn) {
            const filterCard = document.getElementById('filterCard');
            if (filterCard) {
                const isOpen = filterCard.classList.toggle('open');
                filterToggleBtn.setAttribute('aria-expanded', String(isOpen));
                filterToggleBtn.textContent = isOpen ? 'Hide filters' : 'Show filters';
            }
            return;
        }

        // Set hidden input value before form submit
        const setFieldBtn = target.closest('[data-set-field]');
        if (setFieldBtn instanceof HTMLButtonElement) {
            const fieldName = setFieldBtn.getAttribute('data-set-field');
            const val = setFieldBtn.getAttribute('data-set-value') ?? '';
            const input = fieldName && setFieldBtn.form ? setFieldBtn.form.querySelector(`[name="${fieldName}"]`) : null;
            if (input) {
                input.value = val;
            }
        }

        // Multi-photo product gallery thumbnail click
        const galleryBtn = target.closest('[data-gallery-src]');
        if (galleryBtn) {
            const galleryMain = document.getElementById('galleryMainImage');
            const galleryCounter = document.getElementById('galleryCounter');
            const galleryBtns = document.querySelectorAll('[data-gallery-src]');
            const src = galleryBtn.getAttribute('data-gallery-src');
            const labelIdx = galleryBtn.getAttribute('data-gallery-index') || '1';
            const total = galleryBtn.getAttribute('data-gallery-total') || String(galleryBtns.length);
            if (galleryMain && src) galleryMain.src = src;
            if (galleryCounter) galleryCounter.textContent = `${labelIdx} / ${total}`;
            galleryBtns.forEach((b) => b.classList.remove('active'));
            galleryBtn.classList.add('active');
            return;
        }

        // Copy listing link button
        const copyBtn = target.closest('[data-copy-link]');
        if (copyBtn) {
            const url = copyBtn.getAttribute('data-copy-link') || window.location.href;
            const orig = copyBtn.textContent;
            try {
                if (navigator.clipboard && navigator.clipboard.writeText) {
                    await navigator.clipboard.writeText(url);
                } else {
                    const tmp = document.createElement('input');
                    tmp.value = url;
                    document.body.appendChild(tmp);
                    tmp.select();
                    document.execCommand('copy');
                    tmp.remove();
                }
                copyBtn.textContent = 'Copied!';
            } catch (_) {
                copyBtn.textContent = 'Copy failed';
            }
            window.setTimeout(() => {
                copyBtn.textContent = orig;
            }, 2000);
            return;
        }

        // Modal open/close & backdrop click
        const openModalBtn = target.closest('[data-open-modal]');
        if (openModalBtn) {
            const id = openModalBtn.getAttribute('data-open-modal');
            const modal = id ? document.getElementById(id) : null;
            if (modal) modal.classList.add('open');
            return;
        }

        const closeModalBtn = target.closest('[data-close-modal]');
        if (closeModalBtn) {
            closeModalBtn.closest('.modal-backdrop')?.classList.remove('open');
            return;
        }

        if (target.classList.contains('modal-backdrop')) {
            target.classList.remove('open');
        }
    });

    // Auto-submit select controls
    document.addEventListener('change', (e) => {
        const el = e.target instanceof Element ? e.target.closest('[data-auto-submit]') : null;
        if (el && el.form) {
            el.form.submit();
        }
    });

    // Safe confirmation prompts on forms
    document.addEventListener('submit', (e) => {
        const form = e.target;
        if (!(form instanceof HTMLFormElement)) return;
        if (form.hasAttribute('data-confirm') || form.hasAttribute('data-confirm-prefix')) {
            const msg = form.getAttribute('data-confirm')
                || ((form.getAttribute('data-confirm-prefix') || '') + (form.getAttribute('data-confirm-target') || '') + '?');
            if (!window.confirm(msg)) {
                e.preventDefault();
            }
        }
    });

    // Image upload live preview on listing form (single or up to 4 photos)
    const imageInput = document.getElementById('productImageInput');
    const previewImg = document.getElementById('productImagePreview');
    const previewGrid = document.getElementById('productPreviewGrid');
    if (imageInput && (previewGrid || previewImg)) {
        imageInput.addEventListener('change', (e) => {
            const files = Array.from(e.target.files || []);
            if (files.length > 4) {
                alert('You can upload up to 4 photos per listing.');
                imageInput.value = '';
                if (previewGrid) previewGrid.innerHTML = '';
                return;
            }
            for (const file of files) {
                if (file.size > 8 * 1024 * 1024) {
                    alert('Each image must be 8 MB or smaller.');
                    imageInput.value = '';
                    if (previewGrid) previewGrid.innerHTML = '';
                    return;
                }
            }
            if (previewGrid) {
                previewGrid.innerHTML = '';
                files.forEach((file, idx) => {
                    const reader = new FileReader();
                    reader.onload = (ev) => {
                        if (!ev.target?.result) return;
                        const item = document.createElement('div');
                        item.className = 'edit-gallery-item';
                        const img = document.createElement('img');
                        img.src = String(ev.target.result);
                        img.alt = `Selected photo ${idx + 1}`;
                        const cap = document.createElement('span');
                        cap.className = 'text-muted';
                        cap.textContent = idx === 0 ? 'Cover photo' : `Photo ${idx + 1}`;
                        item.appendChild(img);
                        item.appendChild(cap);
                        previewGrid.appendChild(item);
                    };
                    reader.readAsDataURL(file);
                });
            } else if (previewImg && files[0]) {
                const reader = new FileReader();
                reader.onload = (ev) => {
                    if (ev.target?.result) {
                        previewImg.src = String(ev.target.result);
                        previewImg.style.display = 'block';
                    }
                };
                reader.readAsDataURL(files[0]);
            }
        });
    }

    // Keyboard navigation (Left/Right) for multi-photo gallery
    document.addEventListener('keydown', (e) => {
        const galleryMain = document.getElementById('galleryMainImage');
        const galleryCounter = document.getElementById('galleryCounter');
        const galleryBtns = Array.from(document.querySelectorAll('[data-gallery-src]'));
        if (!galleryMain || galleryBtns.length < 2) return;
        const tag = document.activeElement?.tagName;
        if (tag && ['INPUT', 'TEXTAREA', 'SELECT'].includes(tag)) return;
        let activeIdx = galleryBtns.findIndex((b) => b.classList.contains('active'));
        if (activeIdx < 0) activeIdx = 0;
        let nextIdx = -1;
        if (e.key === 'ArrowRight') nextIdx = (activeIdx + 1) % galleryBtns.length;
        if (e.key === 'ArrowLeft') nextIdx = (activeIdx - 1 + galleryBtns.length) % galleryBtns.length;
        if (nextIdx >= 0) {
            const target = galleryBtns[nextIdx];
            const src = target.getAttribute('data-gallery-src');
            const labelIdx = target.getAttribute('data-gallery-index') || String(nextIdx + 1);
            const total = target.getAttribute('data-gallery-total') || String(galleryBtns.length);
            if (src) galleryMain.src = src;
            if (galleryCounter) galleryCounter.textContent = `${labelIdx} / ${total}`;
            galleryBtns.forEach((b) => b.classList.remove('active'));
            target.classList.add('active');
        }
    });

    // Floating MSU Plug Help & Support Assistant widget
    const assistantToggle = document.getElementById('assistantToggle');
    const assistantPanel = document.getElementById('assistantPanel');
    const assistantClose = document.getElementById('assistantClose');
    const assistantMessages = document.getElementById('assistantMessages');
    const assistantForm = document.getElementById('assistantForm');
    const assistantInput = document.getElementById('assistantInput');
    const assistantWaBtn = document.getElementById('assistantWhatsappBtn');

    const faqEntries = {
        buy: {
            label: 'How to buy safely',
            text: 'Message the seller on-platform, check their Trust Score, and inspect the item in person at a busy campus zone before paying.',
            links: [{ label: 'Browse Listings', href: 'index.php#catalog' }, { label: 'Safety Rules', href: 'safety.php' }]
        },
        sell: {
            label: 'How to sell & upload photos',
            text: 'Click "+ Sell an item", upload up to 4 clear photos (8 MB max each), set your price, and mark the listing Sold only when your stock runs out.',
            links: [{ label: '+ Sell an item', href: 'listing_form.php' }, { label: 'My Listings', href: 'dashboard.php' }]
        },
        mpesa: {
            label: 'M-Pesa payment & meetup',
            text: 'Open your order in Orders to pay via M-Pesa STK Push or submit a direct Send Money confirmation code. Tap "Confirm Meetup Happened" once collected.',
            links: [{ label: 'Go to Orders', href: 'orders.php' }]
        },
        zones: {
            label: 'Safe campus meetup zones',
            text: 'Recommended daylight spots: Main Gate / Student Center, Siriba Campus, College Campus, Nyawita, Mabungo, or busy Maseno Town stages.',
            links: [{ label: 'Help & Safety Center', href: 'safety.php' }]
        },
        trust: {
            label: 'Seller Trust Score',
            text: 'Trust Scores (0-100) combine verified campus account status, completed meetup orders, and buyer star ratings visible on listings and seller storefronts.',
            links: [{ label: 'Safety Guide', href: 'safety.php' }]
        },
        report: {
            label: 'Report a listing or dispute',
            text: 'Use the "Report Listing" button on any product page or tap WhatsApp Support below with your order or listing ID.',
            links: [{ label: 'Help Center', href: 'safety.php' }]
        },
        account: {
            label: 'Account, login & password',
            text: 'Manage your profile, campus zone, or password from your account profile menu. Need help accessing your account? Reach out on WhatsApp.',
            links: [{ label: 'My Profile', href: 'profile.php' }, { label: 'Log in', href: 'login.php' }]
        }
    };

    const appendAssistantMsg = (sender, text, links = []) => {
        if (!assistantMessages) return;
        const wrap = document.createElement('div');
        wrap.className = `assistant-msg ${sender}`;
        const p = document.createElement('p');
        p.textContent = text;
        wrap.appendChild(p);
        if (links.length > 0) {
            const linkRow = document.createElement('div');
            linkRow.className = 'assistant-msg-links';
            links.forEach((lk) => {
                const a = document.createElement('a');
                a.className = 'assistant-msg-link';
                a.href = lk.href;
                a.textContent = lk.label;
                linkRow.appendChild(a);
            });
            wrap.appendChild(linkRow);
        }
        assistantMessages.appendChild(wrap);
        assistantMessages.scrollTop = assistantMessages.scrollHeight;
    };

    const updateWhatsappPrefill = (contextText) => {
        if (!assistantWaBtn) return;
        const base = assistantWaBtn.getAttribute('data-whatsapp-base');
        if (!base) return;
        const msg = `Hello MSU Plug Support, I need help with: ${contextText}`;
        assistantWaBtn.href = `${base}?text=${encodeURIComponent(msg)}`;
    };

    const matchSupportQuery = (rawQuery) => {
        const q = rawQuery.toLowerCase();
        if (/(mpesa|pay|stk|till|code|refund|money|order)/.test(q)) return faqEntries.mpesa;
        if (/(sell|post|list|photo|image|upload|edit|sold)/.test(q)) return faqEntries.sell;
        if (/(zone|where|meet|siriba|nyawita|mabungo|gate|tsunami)/.test(q)) return faqEntries.zones;
        if (/(trust|score|rating|review|verify|verified)/.test(q)) return faqEntries.trust;
        if (/(report|scam|fake|fraud|suspend|dispute|help|support|problem)/.test(q)) return faqEntries.report;
        if (/(account|login|register|password|profile)/.test(q)) return faqEntries.account;
        if (/(buy|safe|inspect|chat|message)/.test(q)) return faqEntries.buy;
        return null;
    };

    const openAssistant = () => {
        if (!assistantPanel) return;
        assistantPanel.classList.add('open');
        assistantToggle?.setAttribute('aria-expanded', 'true');
        assistantInput?.focus();
    };

    if (assistantToggle && assistantPanel) {
        assistantToggle.addEventListener('click', () => {
            const isOpen = assistantPanel.classList.toggle('open');
            assistantToggle.setAttribute('aria-expanded', String(isOpen));
            if (isOpen) assistantInput?.focus();
        });
        if (assistantClose) {
            assistantClose.addEventListener('click', () => {
                assistantPanel.classList.remove('open');
                assistantToggle.setAttribute('aria-expanded', 'false');
            });
        }
        document.querySelectorAll('[data-open-assistant]').forEach((btn) => {
            btn.addEventListener('click', openAssistant);
        });
        document.querySelectorAll('[data-faq-topic]').forEach((chip) => {
            chip.addEventListener('click', () => {
                const topic = chip.getAttribute('data-faq-topic') || '';
                const entry = faqEntries[topic];
                if (!entry) return;
                appendAssistantMsg('user', entry.label);
                appendAssistantMsg('bot', entry.text, entry.links || []);
                updateWhatsappPrefill(entry.label);
            });
        });
        if (assistantForm && assistantInput) {
            assistantForm.addEventListener('submit', (e) => {
                e.preventDefault();
                const q = assistantInput.value.trim();
                if (!q) return;
                assistantInput.value = '';
                appendAssistantMsg('user', q);
                updateWhatsappPrefill(q);
                const match = matchSupportQuery(q);
                if (match) {
                    appendAssistantMsg('bot', match.text, match.links || []);
                } else {
                    appendAssistantMsg(
                        'bot',
                        'Thanks for asking! For specific order or listing assistance, tap the green WhatsApp Support button below to send this question straight to our support team.',
                        [{ label: 'Visit Help Center', href: 'safety.php' }]
                    );
                }
            });
        }
    }

    // Escape key closes open modals and the Assistant drawer
    document.addEventListener('keydown', (e) => {
        if (e.key !== 'Escape') return;
        document.querySelectorAll('.modal-backdrop.open').forEach((m) => m.classList.remove('open'));
        if (assistantPanel && assistantPanel.classList.contains('open')) {
            assistantPanel.classList.remove('open');
            assistantToggle?.setAttribute('aria-expanded', 'false');
        }
    });

    // Back-to-top floating button
    const backToTop = document.getElementById('backToTop');
    if (backToTop) {
        const updateTopBtn = () => {
            backToTop.classList.toggle('visible', window.scrollY > 360);
        };
        window.addEventListener('scroll', updateTopBtn, { passive: true });
        updateTopBtn();
        backToTop.addEventListener('click', () => {
            window.scrollTo({ top: 0, behavior: 'smooth' });
        });
    }

    // Auto-scroll message chat box to newest message
    const chatBox = document.getElementById('chatBox');
    if (chatBox) {
        chatBox.scrollTop = chatBox.scrollHeight;
    }

    // Client-side price validation
    const listingForm = document.getElementById('listingForm');
    if (listingForm) {
        listingForm.addEventListener('submit', (e) => {
            const price = parseFloat(listingForm.querySelector('[name="price"]')?.value || '0');
            if (Number.isNaN(price) || price <= 0) {
                e.preventDefault();
                alert('Please enter a valid price greater than 0 KES.');
            }
        });
    }

    // Automatic M-Pesa STK Push payment status polling (strict CSP safe)
    const mpesaPollEl = document.querySelector('[data-mpesa-poll-order]');
    if (mpesaPollEl) {
        const orderId = mpesaPollEl.getAttribute('data-mpesa-poll-order');
        let attempts = 0;
        const maxAttempts = 40; // ~2 minutes
        const timer = window.setInterval(async () => {
            attempts++;
            if (attempts > maxAttempts) {
                window.clearInterval(timer);
                const statusMsg = document.getElementById('mpesaPollStatus');
                if (statusMsg) {
                    statusMsg.textContent = 'Still waiting for confirmation. Click "Check Status Now" after entering your M-Pesa PIN.';
                }
                return;
            }
            try {
                const resp = await fetch(`api/mpesa_status.php?order_id=${encodeURIComponent(orderId || '')}`, {
                    credentials: 'same-origin',
                    cache: 'no-store',
                });
                if (!resp.ok) return;
                const data = await resp.json();
                if (data.ok && (data.payment_status === 'paid' || data.tx_status === 'failed' || data.tx_status === 'cancelled')) {
                    window.clearInterval(timer);
                    window.location.reload();
                }
            } catch (_) {
                // Ignore transient network errors while polling
            }
        }, 3000);
    }

    // Silent background refresh every 12 seconds (no full-page reload or screen shake)
    // Fetches updated content silently and only updates <main> if actual listing/order/message content changed.
    const pageName = (window.location.pathname.split('/').pop() || 'index.php').toLowerCase();
    const autoRefreshPages = new Set([
        '',
        'index.php',
        'dashboard.php',
        'orders.php',
        'admin.php',
        'product.php',
        'seller.php',
        'watchlist.php',
        'messages.php',
    ]);

    const normalizeMainSignature = (mainEl) => {
        const clone = mainEl.cloneNode(true);
        clone.querySelectorAll('.flash-stack, input[name="csrf_token"]').forEach((el) => el.remove());
        clone.querySelectorAll('.modal-backdrop.open').forEach((el) => el.classList.remove('open'));
        return clone.innerHTML.replace(/\s+/g, ' ').trim();
    };

    if (autoRefreshPages.has(pageName) && !mpesaPollEl) {
        let isDirty = false;
        let refreshBusy = false;
        document.addEventListener('input', (e) => {
            if (e.target instanceof Element && e.target.closest('main.site-main')) {
                isDirty = true;
            }
        });

        window.setInterval(async () => {
            if (refreshBusy || document.hidden || isDirty) return;
            const active = document.activeElement;
            if (active && ['INPUT', 'TEXTAREA', 'SELECT'].includes(active.tagName)) return;
            if (document.querySelector('.modal-backdrop.open')) return;
            if (document.getElementById('assistantPanel')?.classList.contains('open')) return;
            if (document.getElementById('notifDropdown')?.classList.contains('open')) return;
            if (document.querySelector('.flash-stack .alert')) return;

            const curMain = document.querySelector('main.site-main');
            if (!curMain) return;

            refreshBusy = true;
            try {
                const resp = await fetch(window.location.href, {
                    credentials: 'same-origin',
                    cache: 'no-store',
                });
                if (!resp.ok) return;
                const finalPath = new URL(resp.url, window.location.origin).pathname.toLowerCase();
                if (finalPath.endsWith('/login.php') && pageName !== 'login.php') return;

                const html = await resp.text();
                const doc = new DOMParser().parseFromString(html, 'text/html');
                const nextMain = doc.querySelector('main.site-main');
                if (!nextMain) return;

                if (normalizeMainSignature(curMain) === normalizeMainSignature(nextMain)) {
                    return;
                }

                const syncElement = (curEl, nextEl) => {
                    const curKids = Array.from(curEl.children);
                    const nextKids = Array.from(nextEl.children);
                    if (curKids.length !== nextKids.length) {
                        curEl.replaceChildren(...Array.from(nextEl.childNodes).map((n) => document.importNode(n, true)));
                        return;
                    }
                    for (let i = 0; i < curKids.length; i++) {
                        const c = curKids[i];
                        const n = nextKids[i];
                        if (c.outerHTML === n.outerHTML) continue;
                        if (c.tagName !== n.tagName) {
                            c.replaceWith(document.importNode(n, true));
                            continue;
                        }
                        if (c.tagName === 'IMG') {
                            const nextSrc = n.getAttribute('src') || '';
                            if (c.getAttribute('src') !== nextSrc && c.id !== 'galleryMainImage') {
                                c.setAttribute('src', nextSrc);
                            }
                            const nextAlt = n.getAttribute('alt');
                            if (nextAlt !== null) c.setAttribute('alt', nextAlt);
                            continue;
                        }
                        if (c.children.length > 0 && c.children.length === n.children.length) {
                            syncElement(c, n);
                        } else {
                            c.replaceWith(document.importNode(n, true));
                        }
                    }
                };

                // Preserve active gallery slide if still present on product.php
                const prevGallerySrc = document.getElementById('galleryMainImage')?.getAttribute('src');
                const prevChatEl = document.getElementById('chatBox');
                const prevChatAtBottom = prevChatEl
                    ? (prevChatEl.scrollHeight - prevChatEl.scrollTop - prevChatEl.clientHeight) < 30
                    : false;

                syncElement(curMain, nextMain);

                if (prevGallerySrc) {
                    const matchBtn = Array.from(curMain.querySelectorAll('[data-gallery-src]'))
                        .find((b) => b.getAttribute('data-gallery-src') === prevGallerySrc);
                    if (matchBtn instanceof HTMLElement) {
                        matchBtn.click();
                    }
                }

                const newChatEl = document.getElementById('chatBox');
                if (newChatEl && prevChatAtBottom) {
                    newChatEl.scrollTop = newChatEl.scrollHeight;
                }
            } catch (_) {
                // Ignore transient background fetch errors
            } finally {
                refreshBusy = false;
            }
        }, 12000);
    }

    // Notifications Bell Dropdown, Browser Alert Opt-in & Live Polling (orders, messages, reports)
    const notifBellBtn = document.getElementById('notifBellBtn');
    const notifDropdown = document.getElementById('notifDropdown');
    const notifBellCount = document.getElementById('notifBellCount');
    const notifList = document.getElementById('notifList');
    const enableBrowserNotifsBtn = document.getElementById('enableBrowserNotifsBtn');
    const notifToastStack = document.getElementById('notifToastStack');

    if (notifBellBtn && notifDropdown) {
        notifBellBtn.addEventListener('click', (e) => {
            e.stopPropagation();
            avatarDropdown?.classList.remove('open');
            avatarBtn?.setAttribute('aria-expanded', 'false');
            const open = notifDropdown.classList.toggle('open');
            notifBellBtn.setAttribute('aria-expanded', String(open));
        });
        notifDropdown.addEventListener('click', (e) => e.stopPropagation());
        document.addEventListener('click', () => {
            notifDropdown.classList.remove('open');
            notifBellBtn.setAttribute('aria-expanded', 'false');
        });
    }

    if (enableBrowserNotifsBtn && 'Notification' in window) {
        const syncNotifPermBtn = () => {
            enableBrowserNotifsBtn.hidden = Notification.permission !== 'default';
        };
        syncNotifPermBtn();
        enableBrowserNotifsBtn.addEventListener('click', async () => {
            try {
                await Notification.requestPermission();
            } catch (_) {
                // Ignore permission prompt errors
            }
            syncNotifPermBtn();
        });
    }

    const showToastNotification = (item) => {
        if (!notifToastStack) return;
        const a = document.createElement('a');
        a.className = 'notif-toast';
        a.href = item.url || 'orders.php';
        const strong = document.createElement('strong');
        strong.textContent = item.title || 'MSU Plug Update';
        const span = document.createElement('span');
        span.textContent = item.body || '';
        a.appendChild(strong);
        a.appendChild(span);
        notifToastStack.appendChild(a);
        window.setTimeout(() => a.remove(), 6500);
    };

    const showNativeBrowserNotif = async (item) => {
        if (!('Notification' in window) || Notification.permission !== 'granted') return;
        try {
            if ('serviceWorker' in navigator) {
                const reg = await navigator.serviceWorker.getRegistration();
                if (reg && reg.showNotification) {
                    reg.showNotification(item.title || 'MSU Plug', {
                        body: item.body || '',
                        icon: 'assets/img/icon-192.png',
                        tag: item.id || 'msu-plug-alert',
                    });
                    return;
                }
            }
            const n = new Notification(item.title || 'MSU Plug', {
                body: item.body || '',
                icon: 'assets/img/icon-192.png',
            });
            n.onclick = () => {
                window.focus();
                if (item.url) window.location.href = item.url;
            };
        } catch (_) {
            // Ignore notification errors in restricted contexts
        }
    };

    const renderNotifList = (items) => {
        if (!notifList) return;
        notifList.innerHTML = '';
        if (!items || items.length === 0) {
            const empty = document.createElement('div');
            empty.className = 'notif-empty';
            empty.textContent = 'You are all caught up! New orders, M-Pesa updates, and messages appear here.';
            notifList.appendChild(empty);
            return;
        }
        items.forEach((item) => {
            const a = document.createElement('a');
            a.className = `notif-item notif-type-${item.type || 'order'}`;
            a.href = item.url || 'orders.php';

            const top = document.createElement('div');
            top.className = 'notif-item-top';
            const strong = document.createElement('strong');
            strong.textContent = item.title || '';
            const small = document.createElement('small');
            small.textContent = item.time || '';
            top.appendChild(strong);
            top.appendChild(small);

            const desc = document.createElement('span');
            desc.textContent = item.body || '';

            a.appendChild(top);
            a.appendChild(desc);
            notifList.appendChild(a);
        });
    };

    if (notifBellBtn) {
        const seenStorageKey = 'msm_seen_notif_ids';
        let seenIds = new Set();
        let hasBaseline = false;
        try {
            const raw = localStorage.getItem(seenStorageKey);
            if (raw) {
                seenIds = new Set(JSON.parse(raw));
                hasBaseline = true;
            }
        } catch (_) {
            seenIds = new Set();
        }

        const pollNotifications = async () => {
            try {
                const resp = await fetch('api/notifications.php', {
                    credentials: 'same-origin',
                    cache: 'no-store',
                });
                if (!resp.ok) return;
                const data = await resp.json();
                if (!data.ok) return;

                if (notifBellCount) {
                    const total = Number(data.total || 0);
                    notifBellCount.hidden = total <= 0;
                    notifBellCount.textContent = total > 99 ? '99+' : String(total);
                }
                const ordersBadge = document.getElementById('ordersNavBadge');
                if (ordersBadge) {
                    const oCount = Number(data.order_alerts || 0);
                    ordersBadge.hidden = oCount <= 0;
                    ordersBadge.textContent = String(oCount);
                }

                renderNotifList(data.items || []);

                const incomingIds = (data.items || []).map((i) => i.id).filter(Boolean);
                if (hasBaseline) {
                    (data.items || []).forEach((item) => {
                        if (item.id && !seenIds.has(item.id)) {
                            showToastNotification(item);
                            showNativeBrowserNotif(item);
                        }
                    });
                }
                seenIds = new Set(incomingIds);
                hasBaseline = true;
                try {
                    localStorage.setItem(seenStorageKey, JSON.stringify(Array.from(seenIds).slice(0, 40)));
                } catch (_) {
                    // Ignore storage errors
                }
            } catch (_) {
                // Ignore transient network errors
            }
        };

        pollNotifications();
        window.setInterval(() => {
            if (!document.hidden) {
                pollNotifications();
            }
        }, 15000);
    }

    // PWA Dismissible Install App Pop-up (native install prompt on supported browsers + mobile fallback)
    const installBanner = document.getElementById('installBanner');
    const dismissInstallBtn = document.getElementById('dismissInstallBtn');
    const installModal = document.getElementById('installAppModal');
    const installDismissKey = 'msu_plug_install_dismissed_v3';

    const isStandaloneApp = window.matchMedia('(display-mode: standalone)').matches
        || window.navigator.standalone === true;
    const isMobileDevice = window.matchMedia('(pointer: coarse)').matches
        || /Android|iPhone|iPad|iPod|Mobile/i.test(navigator.userAgent);

    const isInstallDismissed = () => {
        try {
            return localStorage.getItem(installDismissKey) === '1';
        } catch (_) {
            return false;
        }
    };

    const dismissInstallBanner = (persist = true) => {
        if (installBanner) {
            installBanner.hidden = true;
        }
        if (persist) {
            try {
                localStorage.setItem(installDismissKey, '1');
            } catch (_) {
                // Ignore storage errors
            }
        }
    };

    const showInstallBannerIfEligible = () => {
        if (!installBanner || isStandaloneApp || isInstallDismissed()) return;
        if (msuDeferredInstallPrompt || isMobileDevice) {
            installBanner.hidden = false;
        }
    };

    showInstallBannerIfEligible();
    window.setTimeout(showInstallBannerIfEligible, 1000);
    window.addEventListener('msu-install-ready', showInstallBannerIfEligible);

    window.addEventListener('appinstalled', () => {
        msuDeferredInstallPrompt = null;
        dismissInstallBanner(true);
        installModal?.classList.remove('open');
    });

    if (dismissInstallBtn) {
        dismissInstallBtn.addEventListener('click', () => dismissInstallBanner(true));
    }

    document.querySelectorAll('[data-install-app]').forEach((btn) => {
        btn.addEventListener('click', async () => {
            if (msuDeferredInstallPrompt) {
                const promptEvent = msuDeferredInstallPrompt;
                msuDeferredInstallPrompt = null;
                await promptEvent.prompt();
                try {
                    const choice = await promptEvent.userChoice;
                    if (choice && choice.outcome === 'accepted') {
                        dismissInstallBanner(true);
                    }
                } catch (_) {
                    // Ignore cancelled prompt errors
                }
            } else if (installBanner && !installBanner.hidden && isMobileDevice) {
                const sub = installBanner.querySelector('.install-popup-copy span');
                if (sub) {
                    const isIos = /iPad|iPhone|iPod/.test(navigator.userAgent) && !window.MSStream;
                    sub.textContent = isIos
                        ? 'Tap Share (↑) at the bottom, then "Add to Home Screen"'
                        : 'Tap browser menu (⋮) → "Install app" or "Add to Home screen"';
                }
            } else if (installModal) {
                installModal.classList.add('open');
            }
        });
    });
});
