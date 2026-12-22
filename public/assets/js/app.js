/**
 * MSU Plug — Client-side Enhancements & Validation (CSP strict, zero inline JS)
 */
document.addEventListener('DOMContentLoaded', () => {
    // Mobile navigation toggle
    const navToggle = document.getElementById('navToggle');
    const mainNav = document.getElementById('mainNav');
    if (navToggle && mainNav) {
        navToggle.addEventListener('click', () => {
            const isOpen = mainNav.classList.toggle('open');
            navToggle.setAttribute('aria-expanded', String(isOpen));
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

    // Dismiss flash alerts
    document.querySelectorAll('[data-dismiss-alert]').forEach((btn) => {
        btn.addEventListener('click', () => {
            btn.parentElement?.remove();
        });
    });

    // Auto-submit select controls
    document.querySelectorAll('[data-auto-submit]').forEach((el) => {
        el.addEventListener('change', () => {
            el.form?.submit();
        });
    });

    // Safe confirmation prompts on forms
    document.querySelectorAll('form[data-confirm], form[data-confirm-prefix]').forEach((form) => {
        form.addEventListener('submit', (e) => {
            const msg = form.getAttribute('data-confirm')
                || ((form.getAttribute('data-confirm-prefix') || '') + (form.getAttribute('data-confirm-target') || '') + '?');
            if (!window.confirm(msg)) {
                e.preventDefault();
            }
        });
    });

    // Set hidden input value before form submit
    document.querySelectorAll('[data-set-field]').forEach((btn) => {
        btn.addEventListener('click', () => {
            const fieldName = btn.getAttribute('data-set-field');
            const val = btn.getAttribute('data-set-value') ?? '';
            const input = fieldName && btn.form ? btn.form.querySelector(`[name="${fieldName}"]`) : null;
            if (input) {
                input.value = val;
            }
        });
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

    // Multi-photo product gallery thumbnail switcher (+ Left/Right arrow navigation)
    const galleryMain = document.getElementById('galleryMainImage');
    const galleryCounter = document.getElementById('galleryCounter');
    const galleryBtns = Array.from(document.querySelectorAll('[data-gallery-src]'));
    if (galleryMain && galleryBtns.length > 0) {
        let activeIdx = galleryBtns.findIndex((b) => b.classList.contains('active'));
        if (activeIdx < 0) activeIdx = 0;
        const selectGalleryBtn = (idx) => {
            const target = galleryBtns[idx];
            if (!target) return;
            activeIdx = idx;
            const src = target.getAttribute('data-gallery-src');
            const labelIdx = target.getAttribute('data-gallery-index') || String(idx + 1);
            const total = target.getAttribute('data-gallery-total') || String(galleryBtns.length);
            if (src) galleryMain.src = src;
            if (galleryCounter) galleryCounter.textContent = `${labelIdx} / ${total}`;
            galleryBtns.forEach((b) => b.classList.remove('active'));
            target.classList.add('active');
        };
        galleryBtns.forEach((btn, idx) => {
            btn.addEventListener('click', () => selectGalleryBtn(idx));
        });
        document.addEventListener('keydown', (e) => {
            if (galleryBtns.length < 2) return;
            const tag = document.activeElement?.tagName;
            if (tag && ['INPUT', 'TEXTAREA', 'SELECT'].includes(tag)) return;
            if (e.key === 'ArrowRight') {
                selectGalleryBtn((activeIdx + 1) % galleryBtns.length);
            } else if (e.key === 'ArrowLeft') {
                selectGalleryBtn((activeIdx - 1 + galleryBtns.length) % galleryBtns.length);
            }
        });
    }

    // Copy listing link button
    document.querySelectorAll('[data-copy-link]').forEach((btn) => {
        btn.addEventListener('click', async () => {
            const url = btn.getAttribute('data-copy-link') || window.location.href;
            const orig = btn.textContent;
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
                btn.textContent = 'Copied!';
            } catch (_) {
                btn.textContent = 'Copy failed';
            }
            window.setTimeout(() => {
                btn.textContent = orig;
            }, 2000);
        });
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
            text: 'Use the "Report Listing" button on any product page or chat directly with our Maseno Support desk on WhatsApp (+254705094378) with your order or listing ID.',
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
                        'Thanks for asking! For specific order or listing assistance, tap the green WhatsApp Support button below to send this question straight to our team (+254705094378).',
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

    // Modal handlers
    document.querySelectorAll('[data-open-modal]').forEach((btn) => {
        btn.addEventListener('click', () => {
            const id = btn.getAttribute('data-open-modal');
            const modal = id ? document.getElementById(id) : null;
            if (modal) modal.classList.add('open');
        });
    });

    document.querySelectorAll('[data-close-modal]').forEach((btn) => {
        btn.addEventListener('click', () => {
            const modal = btn.closest('.modal-backdrop');
            if (modal) modal.classList.remove('open');
        });
    });

    document.querySelectorAll('.modal-backdrop').forEach((backdrop) => {
        backdrop.addEventListener('click', (e) => {
            if (e.target === backdrop) {
                backdrop.classList.remove('open');
            }
        });
    });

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

    // Smart auto-refresh every 10 seconds on browse/dashboard/orders/admin/product pages
    // Pauses automatically while typing, focusing an input, viewing a modal, or when tab is hidden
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

    if (autoRefreshPages.has(pageName) && !mpesaPollEl) {
        const savedScrollKey = 'msm_scroll_' + window.location.pathname + window.location.search;
        const prevScroll = sessionStorage.getItem(savedScrollKey);
        if (prevScroll !== null) {
            sessionStorage.removeItem(savedScrollKey);
            const y = parseInt(prevScroll, 10);
            if (!Number.isNaN(y)) {
                window.scrollTo(0, y);
            }
        }

        let isDirty = false;
        document.querySelectorAll('input, textarea, select').forEach((field) => {
            field.addEventListener('input', () => { isDirty = true; });
        });

        window.setInterval(() => {
            if (document.hidden || isDirty) return;
            const active = document.activeElement;
            if (active && ['INPUT', 'TEXTAREA', 'SELECT'].includes(active.tagName)) return;
            if (document.querySelector('.modal-backdrop.open')) return;
            if (document.getElementById('assistantPanel')?.classList.contains('open')) return;
            if (document.getElementById('notifDropdown')?.classList.contains('open')) return;
            // Do not auto-reload if a flash alert is currently displayed
            if (document.querySelector('.flash-stack .alert')) return;

            sessionStorage.setItem(savedScrollKey, String(window.scrollY));
            window.location.reload();
        }, 10000);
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

    // PWA Service Worker registration & Dismissible Install App Pop-up
    if ('serviceWorker' in navigator) {
        navigator.serviceWorker.register('sw.js').catch(() => undefined);
    }

    const installBanner = document.getElementById('installBanner');
    const installBtn = document.getElementById('installAppBtn');
    const dismissInstallBtn = document.getElementById('dismissInstallBtn');
    const installModal = document.getElementById('installAppModal');
    const installDismissKey = 'msm_install_dismissed';
    let deferredInstallPrompt = null;

    const isStandaloneApp = window.matchMedia('(display-mode: standalone)').matches
        || window.navigator.standalone === true;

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

    if (installBanner && !isStandaloneApp && !isInstallDismissed()) {
        window.setTimeout(() => {
            if (!isStandaloneApp && !isInstallDismissed()) {
                installBanner.hidden = false;
            }
        }, 1200);
    }

    window.addEventListener('beforeinstallprompt', (e) => {
        e.preventDefault();
        deferredInstallPrompt = e;
        if (installBanner && !isStandaloneApp && !isInstallDismissed()) {
            installBanner.hidden = false;
        }
    });

    window.addEventListener('appinstalled', () => {
        deferredInstallPrompt = null;
        dismissInstallBanner(true);
        installModal?.classList.remove('open');
    });

    if (dismissInstallBtn) {
        dismissInstallBtn.addEventListener('click', () => dismissInstallBanner(true));
    }

    if (installBtn) {
        installBtn.addEventListener('click', async () => {
            if (deferredInstallPrompt) {
                deferredInstallPrompt.prompt();
                try {
                    const choice = await deferredInstallPrompt.userChoice;
                    if (choice && choice.outcome === 'accepted') {
                        dismissInstallBanner(true);
                    }
                } catch (_) {
                    // Ignore cancelled prompt errors
                }
                deferredInstallPrompt = null;
            } else if (installModal) {
                installModal.classList.add('open');
            }
        });
    }
});
