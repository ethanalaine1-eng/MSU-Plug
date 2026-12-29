/**
 * MSU Plug client scripts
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

        // Collapsible catalog filters toggle (desktop + mobile)
        const filterToggleBtn = target.closest('[data-toggle-filters], #filterToggleBtn');
        if (filterToggleBtn) {
            const marketLayout = document.getElementById('marketLayout');
            const filterCard = document.getElementById('filterCard');
            const barBtn = document.getElementById('filterToggleBtn');
            if (marketLayout && filterCard) {
                const isCollapsedNow = marketLayout.classList.toggle('filters-collapsed');
                const isOpen = !isCollapsedNow;
                filterCard.classList.toggle('open', isOpen);
                document.querySelectorAll('[data-toggle-filters]').forEach((b) => {
                    b.setAttribute('aria-expanded', String(isOpen));
                });
                if (barBtn) {
                    const cnt = parseInt(barBtn.getAttribute('data-active-count') || '0', 10);
                    const suffix = cnt > 0 ? ` (${cnt})` : '';
                    barBtn.textContent = isOpen ? `Hide Filters${suffix}` : `Filters${suffix}`;
                }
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

        // Multi-photo product gallery thumbnail click or prev/next step
        const setActiveGalleryIndex = (targetIdx) => {
            const galleryMain = document.getElementById('galleryMainImage');
            const galleryCounter = document.getElementById('galleryCounter');
            const galleryBtns = Array.from(document.querySelectorAll('[data-gallery-src]'));
            if (!galleryMain || galleryBtns.length === 0) return;
            const safeIdx = ((targetIdx % galleryBtns.length) + galleryBtns.length) % galleryBtns.length;
            const btn = galleryBtns[safeIdx];
            const src = btn.getAttribute('data-gallery-src');
            const labelIdx = btn.getAttribute('data-gallery-index') || String(safeIdx + 1);
            const total = btn.getAttribute('data-gallery-total') || String(galleryBtns.length);
            if (src) galleryMain.src = src;
            if (galleryCounter) galleryCounter.textContent = `${labelIdx} / ${total}`;
            galleryBtns.forEach((b) => b.classList.remove('active'));
            btn.classList.add('active');
            const lbImg = document.getElementById('lightboxImage');
            const lbCounter = document.getElementById('lightboxCounter');
            if (lbImg && src) lbImg.src = src;
            if (lbCounter) lbCounter.textContent = `${labelIdx} / ${total}`;
        };

        const galleryBtn = target.closest('[data-gallery-src]');
        if (galleryBtn) {
            const galleryBtns = Array.from(document.querySelectorAll('[data-gallery-src]'));
            const idx = galleryBtns.indexOf(galleryBtn);
            setActiveGalleryIndex(idx >= 0 ? idx : 0);
            return;
        }

        const galleryStepBtn = target.closest('[data-gallery-step]');
        if (galleryStepBtn) {
            const galleryBtns = Array.from(document.querySelectorAll('[data-gallery-src]'));
            const cur = galleryBtns.findIndex((b) => b.classList.contains('active'));
            const delta = parseInt(galleryStepBtn.getAttribute('data-gallery-step') || '1', 10);
            setActiveGalleryIndex((cur >= 0 ? cur : 0) + delta);
            return;
        }

        // Open product gallery lightbox zoom viewer
        if (target.closest('[data-open-lightbox]')) {
            const lb = document.getElementById('galleryLightbox');
            const lbImg = document.getElementById('lightboxImage');
            const lbCounter = document.getElementById('lightboxCounter');
            const galleryMain = document.getElementById('galleryMainImage');
            const galleryCounter = document.getElementById('galleryCounter');
            if (lb && lbImg && galleryMain) {
                lbImg.src = galleryMain.src;
                lbImg.classList.remove('zoomed');
                const zoomToggle = document.getElementById('lightboxZoomToggle');
                if (zoomToggle) zoomToggle.textContent = 'Zoom In';
                if (lbCounter && galleryCounter) lbCounter.textContent = galleryCounter.textContent;
                lb.classList.add('open');
            }
            return;
        }

        // Close Trust Score popover when tapping outside
        if (!target.closest('.trust-popover')) {
            document.querySelectorAll('.trust-popover[open]').forEach((d) => d.removeAttribute('open'));
        }

        // Offer percentage preset buttons in Make Offer modal
        const offerPresetBtn = target.closest('[data-offer-preset]');
        if (offerPresetBtn) {
            const val = offerPresetBtn.getAttribute('data-offer-preset');
            const offerInput = document.getElementById('offeredPriceInput');
            if (offerInput && val) offerInput.value = val;
            return;
        }

        // Jumia-style promo banner carousel navigation
        const promoStep = target.closest('[data-promo-step], [data-promo-goto]');
        if (promoStep) {
            const slides = Array.from(document.querySelectorAll('#promoCarousel .promo-slide'));
            const dots = Array.from(document.querySelectorAll('#promoDots .promo-dot'));
            if (slides.length > 0) {
                let idx = slides.findIndex((s) => s.classList.contains('active'));
                if (idx < 0) idx = 0;
                if (promoStep.hasAttribute('data-promo-goto')) {
                    idx = parseInt(promoStep.getAttribute('data-promo-goto') || '0', 10);
                } else {
                    const delta = parseInt(promoStep.getAttribute('data-promo-step') || '1', 10);
                    idx = ((idx + delta) % slides.length + slides.length) % slides.length;
                }
                slides.forEach((s, i) => s.classList.toggle('active', i === idx));
                dots.forEach((d, i) => d.classList.toggle('active', i === idx));
            }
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

    // Image upload live preview + client-side compression on listing form (supports selecting all at once OR adding one-by-one)
    const imageInput = document.getElementById('productImageInput');
    const previewImg = document.getElementById('productImagePreview');
    const previewGrid = document.getElementById('productPreviewGrid');
    const compressStatus = document.getElementById('uploadCompressionStatus');

    const formatBytes = (bytes) => {
        if (bytes < 1024) return `${bytes} B`;
        if (bytes < 1024 * 1024) return `${Math.round(bytes / 1024)} KB`;
        return `${(bytes / (1024 * 1024)).toFixed(1)} MB`;
    };

    const compressImageFile = (file) => new Promise((resolve) => {
        if (!file.type.startsWith('image/') || file.type === 'image/gif') {
            resolve({ file, origSize: file.size, finalSize: file.size, previewUrl: '' });
            return;
        }
        const img = new Image();
        const objUrl = URL.createObjectURL(file);
        img.onload = () => {
            URL.revokeObjectURL(objUrl);
            const maxSide = 1200;
            let w = img.naturalWidth || img.width;
            let h = img.naturalHeight || img.height;
            if (w <= 0 || h <= 0) {
                resolve({ file, origSize: file.size, finalSize: file.size, previewUrl: '' });
                return;
            }
            if (w > maxSide || h > maxSide) {
                if (w >= h) {
                    h = Math.round((h * maxSide) / w);
                    w = maxSide;
                } else {
                    w = Math.round((w * maxSide) / h);
                    h = maxSide;
                }
            }
            const canvas = document.createElement('canvas');
            canvas.width = w;
            canvas.height = h;
            const ctx = canvas.getContext('2d');
            if (!ctx) {
                resolve({ file, origSize: file.size, finalSize: file.size, previewUrl: '' });
                return;
            }
            ctx.drawImage(img, 0, 0, w, h);
            const outMime = file.type === 'image/webp' ? 'image/webp' : 'image/jpeg';
            const outExt = outMime === 'image/webp' ? '.webp' : '.jpg';
            canvas.toBlob((blob) => {
                if (!blob || blob.size >= file.size) {
                    resolve({ file, origSize: file.size, finalSize: file.size, previewUrl: '' });
                    return;
                }
                const cleanBase = file.name.replace(/\.[^.]+$/, '') || 'photo';
                const compressedFile = new File([blob], `${cleanBase}${outExt}`, {
                    type: outMime,
                    lastModified: Date.now(),
                });
                resolve({ file: compressedFile, origSize: file.size, finalSize: compressedFile.size, previewUrl: '' });
            }, outMime, 0.78);
        };
        img.onerror = () => {
            URL.revokeObjectURL(objUrl);
            resolve({ file, origSize: file.size, finalSize: file.size, previewUrl: '' });
        };
        img.src = objUrl;
    });

    if (imageInput && (previewGrid || previewImg)) {
        const maxPhotos = parseInt(imageInput.getAttribute('data-max-photos') || '4', 10);
        const existingPhotoCount = parseInt(imageInput.getAttribute('data-existing-photos') || '0', 10);
        let queuedUploads = [];

        const getAvailableSlots = () => {
            const removedCount = document.querySelectorAll('input[name="remove_images[]"]:checked').length;
            const keptExisting = Math.max(0, existingPhotoCount - removedCount);
            return Math.max(0, maxPhotos - keptExisting);
        };

        const syncInputAndPreview = () => {
            if (typeof DataTransfer !== 'undefined') {
                const dt = new DataTransfer();
                queuedUploads.forEach((p) => dt.items.add(p.file));
                imageInput.files = dt.files;
            }

            let totalOrig = 0;
            let totalFinal = 0;
            queuedUploads.forEach((p) => {
                totalOrig += p.origSize;
                totalFinal += p.finalSize;
            });

            if (compressStatus) {
                if (queuedUploads.length === 0) {
                    compressStatus.textContent = '';
                } else {
                    const slots = getAvailableSlots();
                    const note = queuedUploads.length < slots ? ` (you can still add ${slots - queuedUploads.length} more)` : '';
                    compressStatus.textContent = totalFinal < totalOrig
                        ? `Ready: ${queuedUploads.length} photo(s) compressed from ${formatBytes(totalOrig)} to ${formatBytes(totalFinal)}${note}`
                        : `Ready: ${queuedUploads.length} photo(s) (${formatBytes(totalFinal)})${note}`;
                }
            }

            if (previewGrid) {
                previewGrid.innerHTML = '';
                queuedUploads.forEach((entry, idx) => {
                    const renderCard = (dataUrl) => {
                        const item = document.createElement('div');
                        item.className = 'edit-gallery-item';
                        const img = document.createElement('img');
                        img.src = dataUrl;
                        img.alt = `Selected photo ${idx + 1}`;
                        const metaRow = document.createElement('div');
                        metaRow.style.display = 'flex';
                        metaRow.style.justifyContent = 'space-between';
                        metaRow.style.alignItems = 'center';
                        metaRow.style.gap = '4px';
                        const cap = document.createElement('span');
                        cap.className = 'text-muted';
                        const label = idx === 0 && existingPhotoCount === 0 ? 'Cover' : `Photo ${idx + 1}`;
                        cap.textContent = `${label} (${formatBytes(entry.finalSize)})`;
                        const rmBtn = document.createElement('button');
                        rmBtn.type = 'button';
                        rmBtn.className = 'btn btn-sm btn-outline';
                        rmBtn.style.padding = '0.1rem 0.4rem';
                        rmBtn.style.fontSize = '0.72rem';
                        rmBtn.textContent = '×';
                        rmBtn.title = 'Remove this photo';
                        rmBtn.addEventListener('click', () => {
                            queuedUploads.splice(idx, 1);
                            syncInputAndPreview();
                        });
                        metaRow.appendChild(cap);
                        metaRow.appendChild(rmBtn);
                        item.appendChild(img);
                        item.appendChild(metaRow);
                        previewGrid.appendChild(item);
                    };

                    if (entry.previewUrl) {
                        renderCard(entry.previewUrl);
                    } else {
                        const reader = new FileReader();
                        reader.onload = (ev) => {
                            if (!ev.target?.result) return;
                            entry.previewUrl = String(ev.target.result);
                            renderCard(entry.previewUrl);
                        };
                        reader.readAsDataURL(entry.file);
                    }
                });
            } else if (previewImg && queuedUploads[0]) {
                const reader = new FileReader();
                reader.onload = (ev) => {
                    if (ev.target?.result) {
                        previewImg.src = String(ev.target.result);
                        previewImg.style.display = 'block';
                    }
                };
                reader.readAsDataURL(queuedUploads[0].file);
            }
        };

        imageInput.addEventListener('change', async (e) => {
            const rawFiles = Array.from(e.target.files || []);
            if (rawFiles.length === 0) return;

            const availableSlots = getAvailableSlots();
            const remaining = Math.max(0, availableSlots - queuedUploads.length);
            if (remaining === 0) {
                alert(`Maximum of ${maxPhotos} photos reached. Remove one before adding another.`);
                syncInputAndPreview();
                return;
            }

            let chosen = rawFiles;
            if (chosen.length > remaining) {
                alert(`Only ${remaining} more photo slot(s) available (max ${maxPhotos}). The first ${remaining} photo(s) were added.`);
                chosen = chosen.slice(0, remaining);
            }

            const validFiles = [];
            for (const file of chosen) {
                if (file.size > 20 * 1024 * 1024) {
                    alert(`"${file.name}" exceeds 20 MB and was skipped.`);
                    continue;
                }
                validFiles.push(file);
            }
            if (validFiles.length === 0) {
                syncInputAndPreview();
                return;
            }

            if (compressStatus) {
                compressStatus.textContent = 'Compressing photos for fast campus upload...';
            }

            const processed = await Promise.all(validFiles.map(compressImageFile));
            queuedUploads = queuedUploads.concat(processed).slice(0, availableSlots);
            syncInputAndPreview();
        });
    }

    // Lightbox modal navigation, keyboard & swipe controls
    const galleryLightbox = document.getElementById('galleryLightbox');
    const lightboxImage = document.getElementById('lightboxImage');
    const lightboxCounter = document.getElementById('lightboxCounter');
    const lightboxZoomToggle = document.getElementById('lightboxZoomToggle');
    const lightboxClose = document.getElementById('lightboxClose');
    const lightboxPrev = document.getElementById('lightboxPrev');
    const lightboxNext = document.getElementById('lightboxNext');

    const stepGalleryFromLightbox = (delta) => {
        const galleryBtns = Array.from(document.querySelectorAll('[data-gallery-src]'));
        if (galleryBtns.length === 0) return;
        const cur = galleryBtns.findIndex((b) => b.classList.contains('active'));
        const nextIdx = (((cur >= 0 ? cur : 0) + delta) % galleryBtns.length + galleryBtns.length) % galleryBtns.length;
        galleryBtns[nextIdx].click();
        if (lightboxImage) lightboxImage.classList.remove('zoomed');
        if (lightboxZoomToggle) lightboxZoomToggle.textContent = 'Zoom In';
    };

    const toggleLightboxZoom = () => {
        if (!lightboxImage) return;
        const isZoomed = lightboxImage.classList.toggle('zoomed');
        if (lightboxZoomToggle) lightboxZoomToggle.textContent = isZoomed ? 'Reset Zoom' : 'Zoom In';
    };

    lightboxZoomToggle?.addEventListener('click', toggleLightboxZoom);
    lightboxImage?.addEventListener('click', toggleLightboxZoom);
    lightboxClose?.addEventListener('click', () => galleryLightbox?.classList.remove('open'));
    galleryLightbox?.addEventListener('click', (e) => {
        if (e.target === galleryLightbox) galleryLightbox.classList.remove('open');
    });
    lightboxPrev?.addEventListener('click', () => stepGalleryFromLightbox(-1));
    lightboxNext?.addEventListener('click', () => stepGalleryFromLightbox(1));

    let touchStartX = null;
    const galleryMainWrap = document.getElementById('productGalleryMain');
    [galleryMainWrap, galleryLightbox].forEach((el) => {
        if (!el) return;
        el.addEventListener('touchstart', (e) => {
            touchStartX = e.touches?.[0]?.clientX ?? null;
        }, { passive: true });
        el.addEventListener('touchend', (e) => {
            if (touchStartX === null) return;
            const endX = e.changedTouches?.[0]?.clientX ?? touchStartX;
            const diff = endX - touchStartX;
            touchStartX = null;
            if (Math.abs(diff) > 45) {
                stepGalleryFromLightbox(diff < 0 ? 1 : -1);
            }
        }, { passive: true });
    });

    // Keyboard navigation (Left/Right) for multi-photo gallery & lightbox
    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape' && galleryLightbox?.classList.contains('open')) {
            galleryLightbox.classList.remove('open');
            return;
        }
        const galleryMain = document.getElementById('galleryMainImage');
        const galleryBtns = Array.from(document.querySelectorAll('[data-gallery-src]'));
        if (!galleryMain || galleryBtns.length < 2) return;
        const tag = document.activeElement?.tagName;
        if (tag && ['INPUT', 'TEXTAREA', 'SELECT'].includes(tag)) return;
        if (e.key === 'ArrowRight') stepGalleryFromLightbox(1);
        if (e.key === 'ArrowLeft') stepGalleryFromLightbox(-1);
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
            text: 'Pay via on-platform M-Pesa STK Push (unlocks seller phone & 6-digit meetup PIN) or inspect in person first, then pay or log your direct M-Pesa code in Orders.',
            links: [{ label: 'Go to Orders', href: 'orders.php' }]
        },
        zones: {
            label: 'Safe campus meetup zones',
            text: 'Recommended daylight spots: Main Gate / Student Center, Siriba Campus, College Campus, Nyawita, Mabungo, or busy Maseno Town stages.',
            links: [{ label: 'Help & Safety Center', href: 'safety.php' }]
        },
        trust: {
            label: 'Seller Trust Score',
            text: 'Tap any Trust XX/100 pill to see its exact breakdown: confirmed student email, admin seller review, completed M-Pesa orders, verified reviews, and chat response rate.',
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
                        'I couldn\'t match that directly. Tap WhatsApp Support below to message our campus team.',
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

    // Auto-rotate Campus Deals promo carousel every 5 seconds
    const promoCarousel = document.getElementById('promoCarousel');
    if (promoCarousel) {
        const slides = Array.from(promoCarousel.querySelectorAll('.promo-slide'));
        const dots = Array.from(document.querySelectorAll('#promoDots .promo-dot'));
        if (slides.length > 1) {
            window.setInterval(() => {
                if (document.hidden) return;
                const cur = Math.max(0, slides.findIndex((s) => s.classList.contains('active')));
                const next = (cur + 1) % slides.length;
                slides.forEach((s, i) => s.classList.toggle('active', i === next));
                dots.forEach((d, i) => d.classList.toggle('active', i === next));
            }, 5000);
        }
    }

    // Live discount % preview on listing form
    const sellPriceEl = document.getElementById('price');
    const comparePriceEl = document.getElementById('compare_price');
    const discountHintEl = document.getElementById('discountPreviewHint');
    if (sellPriceEl && comparePriceEl && discountHintEl) {
        const updateDiscountHint = () => {
            const p = parseFloat(sellPriceEl.value || '0');
            const c = parseFloat(comparePriceEl.value || '0');
            if (!c || c <= 0) {
                discountHintEl.textContent = '';
                return;
            }
            if (p > 0 && c > p) {
                const pct = Math.round(((c - p) / c) * 100);
                discountHintEl.textContent = `Buyers will see a -${pct}% OFF badge.`;
            } else {
                discountHintEl.textContent = 'Must be higher than selling price to show a discount.';
            }
        };
        sellPriceEl.addEventListener('input', updateDiscountHint);
        comparePriceEl.addEventListener('input', updateDiscountHint);
        updateDiscountHint();
    }

    // Client-side category suggestion, mismatch check & price validation on listing form
    const listingForm = document.getElementById('listingForm');
    if (listingForm) {
        const titleInput = listingForm.querySelector('[name="title"]');
        const catSelect = listingForm.querySelector('[name="category_id"]');
        const catHint = document.getElementById('categoryHint');

        const categoryMatchers = [
            { keywords: /(shirt|t-shirt|tee|hoodie|jacket|jeans|trouser|dress|skirt|shoe|sneaker|boots|cap|hood|cloth|fashion|bag|sneakers)/i, match: /fashion|cloth/i },
            { keywords: /(laptop|hp |dell|lenovo|macbook|iphone|samsung|tecno|infinix|phone|tablet|charger|cable|mouse|keyboard|headphone|earpod|monitor|tv|router|flash|ssd)/i, match: /electron/i },
            { keywords: /(book|textbook|novel|notes|past paper|manual|calculator|dictionary|bible|revision|cit |mma |sch )/i, match: /book|textbook/i },
            { keywords: /(mattress|bed|pillow|duvet|kettle|gas|cylinder|cooker|fridge|chair|table|desk|bucket|basin|curtain|lamp|hostel|utensil)/i, match: /hostel|room|furnit|home|essential/i },
            { keywords: /(food|snack|cake|chapati|mandazi|samosa|juice|coffee|tea|meal|cook|pastry)/i, match: /food|snack/i },
            { keywords: /(bedsit|single room|apartment|house|rent|repair|tutor|printing|typing|laundry|barber|salon|graphic|service)/i, match: /service|stay|accom|rent/i },
        ];

        const detectSuggestedOption = (titleVal) => {
            if (!catSelect || titleVal.trim().length < 3) return null;
            const rule = categoryMatchers.find((r) => r.keywords.test(titleVal));
            if (!rule) return null;
            return Array.from(catSelect.options).find((opt) => opt.value && rule.match.test(opt.textContent || '')) || null;
        };

        const refreshCategoryHint = () => {
            if (!catHint || !catSelect || !titleInput) return;
            const suggested = detectSuggestedOption(titleInput.value);
            if (!suggested) {
                catHint.textContent = '';
                catHint.classList.remove('warn');
                return;
            }
            if (!catSelect.value) {
                catHint.classList.remove('warn');
                catHint.innerHTML = '';
                const label = document.createTextNode('Suggested category: ');
                const btn = document.createElement('button');
                btn.type = 'button';
                btn.textContent = `Use ${suggested.textContent.trim()}`;
                btn.addEventListener('click', () => {
                    catSelect.value = suggested.value;
                    refreshCategoryHint();
                });
                catHint.appendChild(label);
                catHint.appendChild(btn);
            } else if (catSelect.value !== suggested.value) {
                catHint.classList.add('warn');
                catHint.innerHTML = '';
                const label = document.createTextNode(`Tip: "${titleInput.value.trim()}" usually belongs in ${suggested.textContent.trim()}. `);
                const btn = document.createElement('button');
                btn.type = 'button';
                btn.textContent = 'Switch';
                btn.addEventListener('click', () => {
                    catSelect.value = suggested.value;
                    refreshCategoryHint();
                });
                catHint.appendChild(label);
                catHint.appendChild(btn);
            } else {
                catHint.textContent = '';
                catHint.classList.remove('warn');
            }
        };

        titleInput?.addEventListener('input', refreshCategoryHint);
        catSelect?.addEventListener('change', refreshCategoryHint);
        refreshCategoryHint();

        listingForm.addEventListener('submit', (e) => {
            if (catSelect && !catSelect.value) {
                e.preventDefault();
                alert('Please choose a category that matches your item before publishing.');
                catSelect.focus();
                return;
            }
            const price = parseFloat(listingForm.querySelector('[name="price"]')?.value || '0');
            if (Number.isNaN(price) || price <= 0) {
                e.preventDefault();
                alert('Please enter a valid price greater than 0 KES.');
            }
        });
    }

    // Automatic M-Pesa STK Push payment status polling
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
        clone.querySelectorAll('#promoCarousel').forEach((el) => el.remove());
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
            if (document.querySelector('.modal-backdrop.open, .lightbox-backdrop.open, .trust-popover[open]')) return;
            const mLayout = document.getElementById('marketLayout');
            if (mLayout && !mLayout.classList.contains('filters-collapsed')) return;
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
                        if (c.id === 'promoCarousel' || c.outerHTML === n.outerHTML) continue;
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
