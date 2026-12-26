/**
 * Queue Movies — Netflix-Grade UI Engine (Vanilla ES6, Zero Frameworks)
 *
 * Powers BOTH:
 * 1) Standalone zero-server preview (frontend-preview/index.html)
 * 2) Live AVideo YouPHPFlix2 enhancement (zero upstream core edits)
 *
 * Implements all 13 signature features with strict OWASP & Performance Guardrails:
 * - Zero raw HTML string injection (strict createElement + textContent only)
 * - Strict URL validation (https:, http:, relative /, ./, ../, blob:)
 * - Single floating hover portal on document.body (desktop hover:hover & pointer:fine only,
 *   disabled on saveData / 2g / slow-2g, 500ms debounce, max 1 active preview <video>)
 * - Instant search (250ms debounce + AbortController), Top 10 outlined SVG numerals,
 *   Continue Watching progress + dismiss, More Info lightbox with focus trap, optimistic My List + Toast
 */
(function () {
    'use strict';

    const SVG_NS = 'http://www.w3.org/2000/svg';
    const HOVER_DEBOUNCE_MS = 500;
    const SEARCH_DEBOUNCE_MS = 250;
    const HERO_PREVIEW_DELAY_MS = 1500;

    // Footer contact links. Fill in your real ones, for example:
    //   { label: 'WhatsApp', url: 'https://wa.me/2507XXXXXXXX' },
    //   { label: 'Instagram', url: 'https://instagram.com/your_page' },
    const FOOTER_LINKS = [];

    // -------------------------------------------------------------------------
    // Safe DOM & Guardrail Helpers
    // -------------------------------------------------------------------------
    function el(tag, className, attrs) {
        const node = document.createElement(tag);
        if (className) node.className = className;
        if (attrs) {
            Object.keys(attrs).forEach((k) => {
                if (attrs[k] !== undefined && attrs[k] !== null) {
                    node.setAttribute(k, String(attrs[k]));
                }
            });
        }
        return node;
    }

    function clearNode(node) {
        while (node.firstChild) {
            node.removeChild(node.firstChild);
        }
    }

    function sanitizeUrl(raw) {
        if (typeof raw !== 'string') return '';
        const trimmed = raw.trim();
        if (!trimmed) return '';
        if (trimmed.startsWith('/') || trimmed.startsWith('./') || trimmed.startsWith('../')) {
            return trimmed;
        }
        try {
            const u = new URL(trimmed, window.location.href);
            if (u.protocol === 'https:' || u.protocol === 'http:' || u.protocol === 'blob:') {
                return u.href;
            }
        } catch (_) {
            return '';
        }
        return '';
    }

    function isLowBandwidth() {
        const conn = navigator.connection || navigator.mozConnection || navigator.webkitConnection;
        if (!conn) return false;
        if (conn.saveData === true) return true;
        return conn.effectiveType === '2g' || conn.effectiveType === 'slow-2g';
    }

    function prefersReducedMotion() {
        return window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    }

    function supportsHoverPortal() {
        return Boolean(
            window.matchMedia &&
            window.matchMedia('(hover: hover) and (pointer: fine)').matches &&
            !isLowBandwidth() &&
            !prefersReducedMotion()
        );
    }

    function trapModalFocus(container, event) {
        if (event.key !== 'Tab') return;
        const focusables = Array.from(
            container.querySelectorAll('button:not([disabled]), a[href], input:not([disabled]), select:not([disabled]), [tabindex]:not([tabindex="-1"])')
        ).filter((n) => n.offsetParent !== null);
        if (focusables.length === 0) return;
        const first = focusables[0];
        const last = focusables[focusables.length - 1];
        if (event.shiftKey && document.activeElement === first) {
            event.preventDefault();
            last.focus();
        } else if (!event.shiftKey && document.activeElement === last) {
            event.preventDefault();
            first.focus();
        }
    }

    // Generates a crisp local offline SVG Blob URL poster (never uses untrusted data: URIs)
    const posterBlobCache = new Map();
    function createPosterBlobUrl(item, portrait) {
        const key = `${item.id || item.title}_${portrait ? 'p' : 'l'}`;
        if (posterBlobCache.has(key)) return posterBlobCache.get(key);

        const w = portrait ? 400 : 640;
        const h = portrait ? 600 : 360;
        const c1 = /^#[0-9A-Fa-f]{6}$/.test(item.colorA || '') ? item.colorA : '#1E293B';
        const c2 = /^#[0-9A-Fa-f]{6}$/.test(item.colorB || '') ? item.colorB : '#0B0F17';

        const svg = document.createElementNS(SVG_NS, 'svg');
        svg.setAttribute('xmlns', SVG_NS);
        svg.setAttribute('viewBox', `0 0 ${w} ${h}`);
        svg.setAttribute('width', String(w));
        svg.setAttribute('height', String(h));

        const defs = document.createElementNS(SVG_NS, 'defs');
        const grad = document.createElementNS(SVG_NS, 'linearGradient');
        grad.setAttribute('id', 'g');
        grad.setAttribute('x1', '0%');
        grad.setAttribute('y1', '0%');
        grad.setAttribute('x2', '100%');
        grad.setAttribute('y2', '100%');
        const s1 = document.createElementNS(SVG_NS, 'stop');
        s1.setAttribute('offset', '0%');
        s1.setAttribute('stop-color', c1);
        const s2 = document.createElementNS(SVG_NS, 'stop');
        s2.setAttribute('offset', '100%');
        s2.setAttribute('stop-color', c2);
        grad.appendChild(s1);
        grad.appendChild(s2);
        defs.appendChild(grad);
        svg.appendChild(defs);

        const bg = document.createElementNS(SVG_NS, 'rect');
        bg.setAttribute('width', String(w));
        bg.setAttribute('height', String(h));
        bg.setAttribute('fill', 'url(#g)');
        svg.appendChild(bg);

        // Cinema light orb
        const orb = document.createElementNS(SVG_NS, 'circle');
        orb.setAttribute('cx', String(Math.round(w * 0.78)));
        orb.setAttribute('cy', String(Math.round(h * 0.25)));
        orb.setAttribute('r', String(Math.round(w * 0.34)));
        orb.setAttribute('fill', 'rgba(255,255,255,0.08)');
        svg.appendChild(orb);

        // Subtle geometric cinema frame accent
        const stripe = document.createElementNS(SVG_NS, 'rect');
        stripe.setAttribute('x', String(Math.round(w * 0.06)));
        stripe.setAttribute('y', String(Math.round(h * 0.14)));
        stripe.setAttribute('width', '6');
        stripe.setAttribute('height', String(Math.round(h * 0.30)));
        stripe.setAttribute('rx', '3');
        stripe.setAttribute('fill', '#54D2F2');
        svg.appendChild(stripe);

        // Title watermark lines (safe textContent on SVG <text>)
        const words = String(item.title || 'Queue Movies').toUpperCase().split(/\s+/);
        const line1 = words.slice(0, 2).join(' ');
        const line2 = words.slice(2, 5).join(' ');

        const t1 = document.createElementNS(SVG_NS, 'text');
        t1.setAttribute('x', String(Math.round(w * 0.10)));
        t1.setAttribute('y', String(Math.round(h * 0.38)));
        t1.setAttribute('fill', 'rgba(245,247,250,0.92)');
        t1.setAttribute('font-family', 'Inter, system-ui, sans-serif');
        t1.setAttribute('font-weight', '900');
        t1.setAttribute('font-size', portrait ? '32' : '38');
        t1.textContent = line1;
        svg.appendChild(t1);

        if (line2) {
            const t2 = document.createElementNS(SVG_NS, 'text');
            t2.setAttribute('x', String(Math.round(w * 0.10)));
            t2.setAttribute('y', String(Math.round(h * 0.48)));
            t2.setAttribute('fill', 'rgba(245,247,250,0.72)');
            t2.setAttribute('font-family', 'Inter, system-ui, sans-serif');
            t2.setAttribute('font-weight', '800');
            t2.setAttribute('font-size', portrait ? '26' : '30');
            t2.textContent = line2;
            svg.appendChild(t2);
        }

        const serialized = new XMLSerializer().serializeToString(svg);
        const blobUrl = URL.createObjectURL(new Blob([serialized], { type: 'image/svg+xml' }));
        posterBlobCache.set(key, blobUrl);
        return blobUrl;
    }

    function createFallbackLogoBlobUrl(appName) {
        const svg = document.createElementNS(SVG_NS, 'svg');
        svg.setAttribute('xmlns', SVG_NS);
        svg.setAttribute('viewBox', '0 0 180 44');
        const rect = document.createElementNS(SVG_NS, 'rect');
        rect.setAttribute('width', '180');
        rect.setAttribute('height', '44');
        rect.setAttribute('rx', '8');
        rect.setAttribute('fill', '#141A26');
        const txt = document.createElementNS(SVG_NS, 'text');
        txt.setAttribute('x', '14');
        txt.setAttribute('y', '28');
        txt.setAttribute('fill', '#E43425');
        txt.setAttribute('font-family', 'Inter, system-ui, sans-serif');
        txt.setAttribute('font-weight', '900');
        txt.setAttribute('font-size', '18');
        txt.textContent = appName || 'QUEUE MOVIES';
        svg.appendChild(rect);
        svg.appendChild(txt);
        return URL.createObjectURL(new Blob([new XMLSerializer().serializeToString(svg)], { type: 'image/svg+xml' }));
    }

    function createTop10RankSvg(rank) {
        const svg = document.createElementNS(SVG_NS, 'svg');
        svg.setAttribute('class', 'nf-top10-rank');
        svg.setAttribute('viewBox', '0 0 110 170');
        svg.setAttribute('aria-hidden', 'true');
        const text = document.createElementNS(SVG_NS, 'text');
        text.setAttribute('x', rank === 10 ? '2' : '12');
        text.setAttribute('y', '152');
        text.setAttribute('fill', '#0B0F17');
        text.setAttribute('stroke', '#595F6D');
        text.setAttribute('stroke-width', '5');
        text.setAttribute('font-family', 'Inter, system-ui, sans-serif');
        text.setAttribute('font-weight', '900');
        text.setAttribute('font-size', rank === 10 ? '118' : '156');
        text.setAttribute('letter-spacing', '-8');
        text.textContent = String(rank);
        svg.appendChild(text);
        return svg;
    }

    // -------------------------------------------------------------------------
    // Global Single Active Preview Video Controller (Rule 4: max 1 video)
    // -------------------------------------------------------------------------
    const PreviewVideoGuard = {
        activeVideo: null,
        activate(videoEl, url) {
            this.stopAll();
            if (!videoEl || !url || isLowBandwidth() || prefersReducedMotion()) return;
            const safe = sanitizeUrl(url);
            if (!safe) return;
            videoEl.muted = true;
            videoEl.playsInline = true;
            videoEl.loop = true;
            videoEl.src = safe;
            this.activeVideo = videoEl;
            const p = videoEl.play();
            if (p && typeof p.catch === 'function') {
                p.catch(() => {
                    this.stop(videoEl);
                });
            }
        },
        stop(videoEl) {
            if (!videoEl) return;
            try {
                videoEl.pause();
                videoEl.removeAttribute('src');
                videoEl.load();
                videoEl.classList.remove('is-playing', 'is-visible');
            } catch (_) {
                // ignore
            }
            if (this.activeVideo === videoEl) {
                this.activeVideo = null;
            }
        },
        stopAll() {
            if (this.activeVideo) {
                this.stop(this.activeVideo);
            }
        },
    };

    // -------------------------------------------------------------------------
    // Main Netflix UI Controller
    // -------------------------------------------------------------------------
    class QueueNetflixUI {
        constructor(config) {
            this.config = config || {};
            this.isStandalone = Boolean(this.config.standalone);
            this.appName = this.config.appName || 'Queue Movies';
            this.categories = Array.isArray(this.config.categories) && this.config.categories.length
                ? this.config.categories
                : ['Agasobanuye', 'Action', 'Series', 'Comedy'];
            this.catalog = Array.isArray(this.config.catalog) ? this.config.catalog : [];
            this.metaEndpoint = this.config.metaEndpoint || '';

            this.myList = new Set(this._loadStoredSet('qm_mylist'));
            this.liked = new Set(this._loadStoredSet('qm_liked'));
            this.dismissedCw = new Set(this._loadStoredSet('qm_dismissed_cw'));
            this.activeNav = 'Home';
            this.activeSearchFilter = 'All';
            this.activeTranslatorFilter = 'All';
            this.searchDebounce = null;
            this.searchAbort = null;
            this.toastTimer = null;

            this.hoverTimer = null;
            this.portalHideTimer = null;
            this.portalItem = null;
            this.modalItem = null;
            this.modalPrevFocus = null;
            this.heroTimer = null;

            this._buildToast();
            this._buildHoverPortal();
            this._buildMoreInfoModal();

            document.addEventListener('visibilitychange', () => {
                if (document.hidden) {
                    PreviewVideoGuard.stopAll();
                    this._hidePortal(true);
                }
            });

            window.addEventListener('scroll', () => {
                this._hidePortal(true);
                if (this.navbar) {
                    this.navbar.classList.toggle('is-scrolled', window.scrollY > 50);
                }
            }, { passive: true });
        }

        _loadStoredSet(key) {
            try {
                const raw = window.localStorage.getItem(key);
                const parsed = raw ? JSON.parse(raw) : [];
                return Array.isArray(parsed) ? parsed.map(String) : [];
            } catch (_) {
                return [];
            }
        }

        _saveStoredSet(key, set) {
            try {
                window.localStorage.setItem(key, JSON.stringify(Array.from(set)));
            } catch (_) {
                // ignore storage quota errors
            }
        }

        showToast(message) {
            this.toast.textContent = message;
            this.toast.classList.add('is-visible');
            clearTimeout(this.toastTimer);
            this.toastTimer = setTimeout(() => {
                this.toast.classList.remove('is-visible');
            }, 2400);
        }

        _buildAccessBadge(item) {
            const isFree = String(item && item.accessTier ? item.accessTier : 'premium').toLowerCase() === 'free';
            const badge = el('span', isFree ? 'nf-badge nf-badge--free' : 'nf-badge nf-badge--premium');
            if (isFree) {
                badge.textContent = 'FREE';
            } else {
                const locked = !this.isStandalone && item && item.canPlayNow === false;
                badge.textContent = locked ? '🔒 PREMIUM' : 'PREMIUM';
            }
            return badge;
        }

        _registerServiceWorker() {
            if (this.isStandalone || this._swRegistered) return;
            this._swRegistered = true;
            if ('serviceWorker' in navigator && this.config.swUrl) {
                const swUrl = sanitizeUrl(this.config.swUrl);
                if (swUrl) {
                    const registerNow = () => {
                        navigator.serviceWorker.register(swUrl, { scope: '/' }).catch(() => {
                            // Service worker optional on unsupported contexts
                        });
                    };
                    registerNow();
                    window.addEventListener('load', () => {
                        setTimeout(registerNow, 400);
                    }, { once: true });
                }
            }
        }

        async startOfflineDownload(item, onProgressCb) {
            const resetUi = () => {
                if (typeof onProgressCb === 'function') {
                    onProgressCb(0, '');
                }
            };
            const vault = window.QueueOfflineVault;
            if (!vault || !vault.isSupported()) {
                resetUi();
                this.showToast('Offline vault requires HTTPS or localhost.');
                return;
            }
            if (!this.config.isLoggedIn) {
                resetUi();
                this.showToast('Sign in to save titles for offline watching.');
                return;
            }
            const isFree = String(item.accessTier || 'premium').toLowerCase() === 'free';
            if (!isFree && item.canPlayNow === false) {
                resetUi();
                this.showToast('Active Subscriber plan required to save Premium titles offline.');
                return;
            }
            const videoId = String(item.videos_id || item.id || '');
            if (!videoId) {
                resetUi();
                return;
            }

            let fullItem = item;
            if (!fullItem.videoUrl && this.metaEndpoint) {
                try {
                    const res = await fetch(`${this.metaEndpoint}?videos_id=${encodeURIComponent(videoId)}`, { credentials: 'same-origin' });
                    if (res.ok) {
                        const data = await res.json();
                        if (data && data.ok && data.video) {
                            fullItem = Object.assign({}, item, data.video);
                        }
                    }
                } catch (_) {
                    // keep existing item
                }
            }

            try {
                await vault.downloadTitle(fullItem, {
                    csrfToken: this.csrfToken || '',
                    offlineKeyEndpoint: this.config.offlineKeyEndpoint || '/plugin/CustomPlatform/api/offline_key.php',
                    maxTitles: this.config.offlineMaxTitles || 5,
                    onProgress: (p) => {
                        if (typeof onProgressCb === 'function') {
                            onProgressCb(p.percent, p.phase);
                        }
                    },
                });
                this.showToast(`Saved "${fullItem.title}" to Offline Downloads`);
                if (this.activeNav === 'Downloads') {
                    this._renderStandaloneRows();
                }
            } catch (err) {
                if (typeof onProgressCb === 'function') {
                    onProgressCb(0, '');
                }
                this.showToast(err && err.message ? err.message : 'Unable to save offline.');
            }
        }

        _buildToast() {
            this.toast = el('div', 'nf-toast', { role: 'status', 'aria-live': 'polite' });
            document.body.appendChild(this.toast);
        }

        toggleMyList(item, buttonEl) {
            const id = String(item.id);
            const adding = !this.myList.has(id);
            if (adding) {
                this.myList.add(id);
            } else {
                this.myList.delete(id);
            }
            this._saveStoredSet('qm_mylist', this.myList);
            if (buttonEl) {
                buttonEl.textContent = adding ? '✓' : '+';
                buttonEl.classList.toggle('is-active', adding);
                buttonEl.setAttribute('aria-label', adding ? 'Remove from My List' : 'Add to My List');
            }
            this.showToast(adding ? 'Added to My List' : 'Removed from My List');

            // Sync with AVideo Watch Later playlist when logged in on live site
            if (!this.isStandalone && this.config.myListEndpoint && this.config.isLoggedIn && this.csrfToken && item.videos_id) {
                const body = new URLSearchParams();
                body.set('videos_id', String(item.videos_id));
                body.set('globalToken', this.csrfToken);
                fetch(this.config.myListEndpoint, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                    body: body.toString(),
                }).catch(() => {
                    // optimistic local toggle already applied
                });
            }

            if ((this.isStandalone || this.isLiveHomeMounted) && this.activeNav === 'My List') {
                this._renderStandaloneRows();
            }
        }

        toggleLike(item, buttonEl) {
            const id = String(item.id);
            const liking = !this.liked.has(id);
            if (liking) this.liked.add(id);
            else this.liked.delete(id);
            this._saveStoredSet('qm_liked', this.liked);
            if (buttonEl) {
                buttonEl.classList.toggle('is-active', liking);
                buttonEl.setAttribute('aria-label', liking ? 'Unlike title' : 'Like title');
            }
            this.showToast(liking ? 'Marked as Liked' : 'Removed Like');
        }

        // ---------------------------------------------------------------------
        // Feature 3: Single Portal-Mounted Hover-to-Expand Preview Card
        // ---------------------------------------------------------------------
        _buildHoverPortal() {
            this.portal = el('div', 'nf-portal', {
                role: 'region',
                'aria-label': 'Title preview',
                'aria-hidden': 'true',
            });

            const media = el('div', 'nf-portal-media');
            this.portalPoster = el('img', 'nf-portal-poster', { alt: '' });
            this.portalVideo = el('video', 'nf-portal-video', { muted: '', playsinline: '', loop: '' });
            this.portalVideo.addEventListener('playing', () => this.portalVideo.classList.add('is-playing'));
            this.portalVideo.addEventListener('error', () => PreviewVideoGuard.stop(this.portalVideo));
            media.appendChild(this.portalPoster);
            media.appendChild(this.portalVideo);

            const body = el('div', 'nf-portal-body');
            const actions = el('div', 'nf-portal-actions');
            const left = el('div', 'nf-portal-actions-left');

            this.portalPlayBtn = el('button', 'nf-circle-btn nf-circle-btn--play', { type: 'button', 'aria-label': 'Play' });
            this.portalPlayBtn.textContent = '▶';
            this.portalListBtn = el('button', 'nf-circle-btn', { type: 'button', 'aria-label': 'Add to My List' });
            this.portalListBtn.textContent = '+';
            this.portalLikeBtn = el('button', 'nf-circle-btn', { type: 'button', 'aria-label': 'Like' });
            this.portalLikeBtn.textContent = '👍';
            left.appendChild(this.portalPlayBtn);
            left.appendChild(this.portalListBtn);
            left.appendChild(this.portalLikeBtn);

            this.portalInfoBtn = el('button', 'nf-circle-btn', { type: 'button', 'aria-label': 'More Info' });
            this.portalInfoBtn.textContent = '⌄';

            actions.appendChild(left);
            actions.appendChild(this.portalInfoBtn);

            this.portalTitle = el('h4', 'nf-portal-title');
            this.portalMeta = el('div', 'nf-portal-meta');
            this.portalGenres = el('div', 'nf-portal-genres');

            body.appendChild(actions);
            body.appendChild(this.portalTitle);
            body.appendChild(this.portalMeta);
            body.appendChild(this.portalGenres);

            this.portal.appendChild(media);
            this.portal.appendChild(body);
            document.body.appendChild(this.portal);

            this.portal.addEventListener('mouseenter', () => clearTimeout(this.portalHideTimer));
            this.portal.addEventListener('mouseleave', () => this._hidePortal(false));

            this.portalPlayBtn.addEventListener('click', () => {
                if (this.portalItem) {
                    const item = this.portalItem;
                    this._hidePortal(true);
                    this.playItem(item);
                }
            });
            this.portalListBtn.addEventListener('click', () => {
                if (this.portalItem) this.toggleMyList(this.portalItem, this.portalListBtn);
            });
            this.portalLikeBtn.addEventListener('click', () => {
                if (this.portalItem) this.toggleLike(this.portalItem, this.portalLikeBtn);
            });
            this.portalInfoBtn.addEventListener('click', () => {
                if (this.portalItem) {
                    const item = this.portalItem;
                    this._hidePortal(true);
                    this.openMoreInfo(item);
                }
            });
        }

        _schedulePortalShow(cardEl, item) {
            if (!supportsHoverPortal() || this.modalItem) return;
            clearTimeout(this.hoverTimer);
            clearTimeout(this.portalHideTimer);
            this.hoverTimer = setTimeout(() => {
                this._showPortal(cardEl, item);
            }, HOVER_DEBOUNCE_MS);
        }

        _showPortal(cardEl, item) {
            if (!supportsHoverPortal() || this.modalItem) return;
            const rect = cardEl.getBoundingClientRect();
            if (rect.width === 0 || rect.height === 0) return;

            this.portalItem = item;
            const posterUrl = sanitizeUrl(item.backdrop || item.poster || '') || createPosterBlobUrl(item, false);
            this.portalPoster.src = posterUrl;
            this.portalPoster.alt = item.title || '';
            this.portalPoster.onerror = () => {
                this.portalPoster.src = createPosterBlobUrl(item, false);
            };

            const inList = this.myList.has(String(item.id));
            const isLiked = this.liked.has(String(item.id));
            this.portalListBtn.textContent = inList ? '✓' : '+';
            this.portalListBtn.classList.toggle('is-active', inList);
            this.portalLikeBtn.classList.toggle('is-active', isLiked);

            this.portalTitle.textContent = item.title || '';
            clearNode(this.portalMeta);

            this.portalMeta.appendChild(this._buildAccessBadge(item));

            const hd = el('span', 'nf-badge nf-badge--hd');
            hd.textContent = 'HD';
            this.portalMeta.appendChild(hd);

            const dur = el('span');
            dur.textContent = `${item.year || 2025} • ${item.duration || '1h 48m'}`;
            this.portalMeta.appendChild(dur);

            if (item.translator) {
                const tr = el('span', 'nf-badge nf-badge--translator');
                tr.textContent = item.translator;
                this.portalMeta.appendChild(tr);
            }

            clearNode(this.portalGenres);
            const genres = Array.isArray(item.genres) ? item.genres : [];
            genres.slice(0, 3).forEach((g, idx) => {
                const span = el('span');
                span.textContent = idx === 0 ? g : `• ${g}`;
                this.portalGenres.appendChild(span);
            });

            // Compute safe clamped position so edge cards expand inward cleanly
            const portalW = 336;
            const margin = 16;
            const centerX = rect.left + rect.width / 2;
            const clampedLeft = Math.max(margin, Math.min(window.innerWidth - portalW - margin, centerX - portalW / 2));
            const clampedTop = Math.max(76, Math.min(window.innerHeight - 360, rect.top - 42));

            this.portal.style.transform = `translate3d(${Math.round(clampedLeft)}px, ${Math.round(clampedTop)}px, 0) scale(0.92)`;
            this.portal.classList.add('is-visible');
            this.portal.setAttribute('aria-hidden', 'false');
            requestAnimationFrame(() => {
                this.portal.style.transform = `translate3d(${Math.round(clampedLeft)}px, ${Math.round(clampedTop)}px, 0) scale(1.04)`;
            });

            if (item.previewUrl) {
                PreviewVideoGuard.activate(this.portalVideo, item.previewUrl);
            }
        }

        _hidePortal(immediate) {
            clearTimeout(this.hoverTimer);
            const hideNow = () => {
                PreviewVideoGuard.stop(this.portalVideo);
                this.portal.classList.remove('is-visible');
                this.portal.setAttribute('aria-hidden', 'true');
                this.portalItem = null;
            };
            if (immediate) {
                clearTimeout(this.portalHideTimer);
                hideNow();
            } else {
                this.portalHideTimer = setTimeout(hideNow, 120);
            }
        }

        // ---------------------------------------------------------------------
        // Feature 7: Cinematic "More Info" Modal (Zero Page Reload + Focus Trap)
        // ---------------------------------------------------------------------
        _buildMoreInfoModal() {
            this.modalBackdrop = el('div', 'nf-modal-backdrop', {
                role: 'dialog',
                'aria-modal': 'true',
                'aria-label': 'Title details',
                'aria-hidden': 'true',
            });
            this.modalBox = el('div', 'nf-modal');

            // Modal Hero Header
            const hero = el('div', 'nf-modal-hero');
            this.modalPoster = el('img', 'nf-hero-poster', { alt: '' });
            this.modalVideo = el('video', 'nf-hero-video', { muted: '', playsinline: '', loop: '' });
            this.modalVideo.addEventListener('playing', () => this.modalVideo.classList.add('is-visible'));
            this.modalVideo.addEventListener('error', () => PreviewVideoGuard.stop(this.modalVideo));
            const scrim = el('div', 'nf-hero-scrim-bottom');

            this.modalCloseBtn = el('button', 'nf-modal-close', { type: 'button', 'aria-label': 'Close details modal' });
            this.modalCloseBtn.textContent = '×';

            const overlay = el('div', 'nf-modal-hero-overlay');
            this.modalTitle = el('h2', 'nf-hero-title');
            this.modalTitle.style.fontSize = 'clamp(1.6rem, 3vw, 2.5rem)';

            const actionBar = el('div', 'nf-hero-actions');
            this.modalPlayBtn = el('button', 'nf-btn-play', { type: 'button' });
            this.modalPlayBtn.textContent = '▶ Play';
            this.modalOfflineBtn = el('button', 'nf-btn-glass nf-offline-btn', {
                type: 'button',
                'aria-label': 'Save title for offline viewing',
            });
            this.modalOfflineBtn.textContent = '⬇ Save Offline';
            this.modalOfflineCancelBtn = el('button', 'nf-btn-glass nf-offline-cancel', {
                type: 'button',
                'aria-label': 'Cancel offline download',
            });
            this.modalOfflineCancelBtn.textContent = 'Cancel';
            this.modalOfflineCancelBtn.style.display = 'none';
            this.modalListBtn = el('button', 'nf-circle-btn', { type: 'button', 'aria-label': 'Add to My List' });
            this.modalListBtn.textContent = '+';
            this.modalLikeBtn = el('button', 'nf-circle-btn', { type: 'button', 'aria-label': 'Like' });
            this.modalLikeBtn.textContent = '👍';
            actionBar.appendChild(this.modalPlayBtn);
            actionBar.appendChild(this.modalOfflineBtn);
            actionBar.appendChild(this.modalOfflineCancelBtn);
            actionBar.appendChild(this.modalListBtn);
            actionBar.appendChild(this.modalLikeBtn);

            this.modalOfflineProgress = el('div', 'nf-offline-progress');
            this.modalOfflineBar = el('div', 'nf-offline-progress-fill');
            this.modalOfflineProgress.appendChild(this.modalOfflineBar);
            this.modalOfflineProgress.style.display = 'none';

            overlay.appendChild(this.modalTitle);
            overlay.appendChild(actionBar);
            overlay.appendChild(this.modalOfflineProgress);

            hero.appendChild(this.modalPoster);
            hero.appendChild(this.modalVideo);
            hero.appendChild(scrim);
            hero.appendChild(this.modalCloseBtn);
            hero.appendChild(overlay);

            // Modal Body
            const body = el('div', 'nf-modal-body');
            const grid = el('div', 'nf-modal-grid');
            const leftCol = el('div');
            this.modalMetaLine = el('div', 'nf-hero-meta');
            this.modalSynopsis = el('p');
            this.modalSynopsis.style.lineHeight = '1.6';
            this.modalSynopsis.style.color = '#E5E7EB';
            this.modalSynopsis.style.margin = '12px 0 0';
            leftCol.appendChild(this.modalMetaLine);
            leftCol.appendChild(this.modalSynopsis);

            this.modalRightCol = el('div', 'nf-modal-meta-col');
            grid.appendChild(leftCol);
            grid.appendChild(this.modalRightCol);

            // Episodes Section (Series)
            this.modalEpisodesWrap = el('div');
            const epHead = el('div', 'nf-episodes-header');
            const epTitle = el('h3');
            epTitle.style.margin = '0';
            epTitle.textContent = 'Episodes';
            this.seasonSelect = el('select', 'nf-season-select', { 'aria-label': 'Select season' });
            epHead.appendChild(epTitle);
            epHead.appendChild(this.seasonSelect);
            this.episodeList = el('div', 'nf-episode-list');
            this.modalEpisodesWrap.appendChild(epHead);
            this.modalEpisodesWrap.appendChild(this.episodeList);

            // More Like This 3-Column Grid
            this.modalMoreWrap = el('div');
            const moreTitle = el('h3');
            moreTitle.style.margin = '0 0 14px';
            moreTitle.textContent = 'More Like This';
            this.moreGrid = el('div', 'nf-more-grid');
            this.modalMoreWrap.appendChild(moreTitle);
            this.modalMoreWrap.appendChild(this.moreGrid);

            body.appendChild(grid);
            body.appendChild(this.modalEpisodesWrap);
            body.appendChild(this.modalMoreWrap);

            this.modalBox.appendChild(hero);
            this.modalBox.appendChild(body);
            this.modalBackdrop.appendChild(this.modalBox);
            document.body.appendChild(this.modalBackdrop);

            this.modalCloseBtn.addEventListener('click', () => this.closeMoreInfo());
            this.modalBackdrop.addEventListener('click', (e) => {
                if (e.target === this.modalBackdrop) this.closeMoreInfo();
            });
            this.modalPlayBtn.addEventListener('click', () => {
                if (this.modalItem) {
                    const item = this.modalItem;
                    this.closeMoreInfo();
                    this.playItem(item);
                }
            });
            this.modalListBtn.addEventListener('click', () => {
                if (this.modalItem) this.toggleMyList(this.modalItem, this.modalListBtn);
            });
            this.modalLikeBtn.addEventListener('click', () => {
                if (this.modalItem) this.toggleLike(this.modalItem, this.modalLikeBtn);
            });
            this.modalOfflineBtn.addEventListener('click', () => {
                if (!this.modalItem) return;
                const vid = String(this.modalItem.videos_id || this.modalItem.id || '');
                if (this.modalOfflineBtn.dataset.saved === '1') {
                    this.closeMoreInfo();
                    this._goNav('Downloads');
                    return;
                }
                this.modalOfflineBtn.disabled = true;
                this.modalOfflineCancelBtn.style.display = 'inline-flex';
                this.modalOfflineProgress.style.display = 'block';
                this.modalOfflineBar.style.width = '4%';
                this.startOfflineDownload(this.modalItem, (pct, phase) => {
                    if (!this.modalItem || String(this.modalItem.videos_id || this.modalItem.id || '') !== vid) return;
                    if (pct >= 100) {
                        this.modalOfflineBar.style.width = '100%';
                        this.modalOfflineBtn.textContent = '✓ Saved Offline';
                        this.modalOfflineBtn.dataset.saved = '1';
                        this.modalOfflineBtn.disabled = false;
                        this.modalOfflineCancelBtn.style.display = 'none';
                        setTimeout(() => {
                            this.modalOfflineProgress.style.display = 'none';
                        }, 600);
                    } else if (pct > 0) {
                        this.modalOfflineBar.style.width = `${pct}%`;
                        this.modalOfflineBtn.textContent = phase || `Saving ${pct}%…`;
                    } else {
                        this.modalOfflineBtn.textContent = '⬇ Save Offline';
                        this.modalOfflineBtn.dataset.saved = '0';
                        this.modalOfflineBtn.disabled = false;
                        this.modalOfflineCancelBtn.style.display = 'none';
                        this.modalOfflineProgress.style.display = 'none';
                    }
                });
            });
            this.modalOfflineCancelBtn.addEventListener('click', () => {
                if (this.modalItem && window.QueueOfflineVault) {
                    window.QueueOfflineVault.cancelDownload(this.modalItem.videos_id || this.modalItem.id);
                }
            });
            this.seasonSelect.addEventListener('change', () => {
                if (this.modalItem) this._renderEpisodesForSeason(this.modalItem, Number(this.seasonSelect.value));
            });

            document.addEventListener('keydown', (e) => {
                if (!this.modalItem) return;
                if (window.QueueCinemaPlayer && window.QueueCinemaPlayer.isOpen) return;
                if (e.key === 'Escape') {
                    e.preventDefault();
                    e.stopImmediatePropagation();
                    this.closeMoreInfo();
                    return;
                }
                trapModalFocus(this.modalBackdrop, e);
            }, true);
        }

        async openMoreInfo(item) {
            this._hidePortal(true);
            PreviewVideoGuard.stopAll();
            this.modalPrevFocus = document.activeElement;

            let fullItem = item;
            if (!this.isStandalone && this.metaEndpoint && item.id) {
                try {
                    const url = `${this.metaEndpoint}?videos_id=${encodeURIComponent(String(item.id))}`;
                    const res = await fetch(url, { credentials: 'same-origin' });
                    if (res.ok) {
                        const data = await res.json();
                        if (data && data.ok && data.video) {
                            fullItem = Object.assign({}, item, data.video);
                        }
                    }
                } catch (_) {
                    // Graceful fallback to card metadata
                }
            }

            this.modalItem = fullItem;
            this.modalPoster.src = sanitizeUrl(fullItem.backdrop || fullItem.poster || '') || createPosterBlobUrl(fullItem, false);
            this.modalPoster.alt = fullItem.title || '';
            this.modalTitle.textContent = fullItem.title || '';
            const isFreeModal = String(fullItem.accessTier || 'premium').toLowerCase() === 'free';
            if (!this.isStandalone && fullItem.canPlayNow === false && !isFreeModal) {
                this.modalPlayBtn.textContent = this.config.isLoggedIn ? '🔒 Subscribe to Watch' : '🔒 Sign In to Watch';
            } else {
                this.modalPlayBtn.textContent = fullItem.progress > 0 ? '▶ Resume' : '▶ Play';
            }

            // Configure Save Offline button visibility & saved state
            const showOffline = Boolean(
                !this.isStandalone &&
                window.QueueOfflineVault &&
                window.QueueOfflineVault.isSupported() &&
                fullItem.videos_id &&
                (isFreeModal || fullItem.canPlayNow !== false)
            );
            this.modalOfflineBtn.style.display = showOffline ? 'inline-flex' : 'none';
            this.modalOfflineCancelBtn.style.display = 'none';
            this.modalOfflineProgress.style.display = 'none';
            this.modalOfflineBtn.disabled = false;
            this.modalOfflineBtn.dataset.saved = '0';
            this.modalOfflineBtn.textContent = '⬇ Save Offline';
            if (showOffline && window.QueueOfflineVault) {
                window.QueueOfflineVault.getItem(fullItem.videos_id).then((saved) => {
                    if (saved && this.modalItem && Number(this.modalItem.videos_id || this.modalItem.id) === Number(saved.videoId)) {
                        this.modalOfflineBtn.textContent = '✓ Saved Offline';
                        this.modalOfflineBtn.dataset.saved = '1';
                    }
                }).catch(() => {});
            }

            const inList = this.myList.has(String(fullItem.id));
            const isLiked = this.liked.has(String(fullItem.id));
            this.modalListBtn.textContent = inList ? '✓' : '+';
            this.modalListBtn.classList.toggle('is-active', inList);
            this.modalLikeBtn.classList.toggle('is-active', isLiked);

            clearNode(this.modalMetaLine);
            this.modalMetaLine.appendChild(this._buildAccessBadge(fullItem));
            const yr = el('span');
            yr.textContent = `${fullItem.year || 2025} • ${fullItem.duration || '1h 52m'}`;
            const hd = el('span', 'nf-badge nf-badge--hd');
            hd.textContent = fullItem.rating || 'HD';
            this.modalMetaLine.appendChild(yr);
            this.modalMetaLine.appendChild(hd);
            if (fullItem.translator) {
                const tr = el('span', 'nf-badge nf-badge--translator');
                tr.textContent = `Translator: ${fullItem.translator}`;
                this.modalMetaLine.appendChild(tr);
            }

            this.modalSynopsis.textContent = fullItem.synopsis || 'Watch in crisp HD with Agasobanuye narration or original audio.';

            clearNode(this.modalRightCol);
            const addMetaRow = (label, value) => {
                const p = el('div');
                const l = el('span', 'nf-meta-label');
                l.textContent = `${label}: `;
                const v = el('span');
                v.textContent = value;
                p.appendChild(l);
                p.appendChild(v);
                this.modalRightCol.appendChild(p);
            };
            addMetaRow('Cast', Array.isArray(fullItem.cast) && fullItem.cast.length ? fullItem.cast.join(', ') : 'Ensemble Cast');
            addMetaRow('Genres', Array.isArray(fullItem.genres) && fullItem.genres.length ? fullItem.genres.join(', ') : 'Cinema');
            addMetaRow('Audio', fullItem.translator ? `Agasobanuye (${fullItem.translator}), Original 5.1` : 'Original 5.1');

            // Seasons & Episodes
            const seasons = Array.isArray(fullItem.seasons) ? fullItem.seasons : [];
            if (seasons.length > 0) {
                this.modalEpisodesWrap.style.display = 'block';
                clearNode(this.seasonSelect);
                seasons.forEach((s) => {
                    const opt = el('option', '', { value: String(s.season) });
                    opt.textContent = `Season ${s.season} (${(s.episodes || []).length} Episodes)`;
                    this.seasonSelect.appendChild(opt);
                });
                this._renderEpisodesForSeason(fullItem, seasons[0].season);
            } else {
                this.modalEpisodesWrap.style.display = 'none';
            }

            // More Like This (3-column grid)
            const related = Array.isArray(fullItem.related) && fullItem.related.length
                ? fullItem.related
                : this.catalog.filter((c) => String(c.id) !== String(fullItem.id)).slice(0, 6);
            clearNode(this.moreGrid);
            if (related.length > 0) {
                this.modalMoreWrap.style.display = 'block';
                related.slice(0, 6).forEach((rel) => {
                    const card = el('button', 'nf-more-card', { type: 'button', 'aria-label': `Inspect ${rel.title}` });
                    const thumb = el('div', 'nf-more-thumb');
                    const img = el('img', '', { alt: rel.title || '' });
                    img.src = sanitizeUrl(rel.backdrop || rel.poster || '') || createPosterBlobUrl(rel, false);
                    thumb.appendChild(img);
                    if (rel.translator) {
                        const tb = el('span', 'nf-badge nf-badge--translator');
                        tb.style.position = 'absolute';
                        tb.style.top = '6px';
                        tb.style.right = '6px';
                        tb.textContent = rel.translator;
                        thumb.appendChild(tb);
                    }
                    const info = el('div', 'nf-more-info');
                    const t = el('div');
                    t.style.fontWeight = '700';
                    t.style.fontSize = '0.86rem';
                    t.textContent = rel.title || '';
                    const m = el('div');
                    m.style.fontSize = '0.75rem';
                    m.style.color = '#9CA3AF';
                    m.textContent = `${rel.year || 2025} • ${rel.duration || 'HD'}`;
                    info.appendChild(t);
                    info.appendChild(m);
                    card.appendChild(thumb);
                    card.appendChild(info);
                    card.addEventListener('click', () => this.openMoreInfo(rel));
                    this.moreGrid.appendChild(card);
                });
            } else {
                this.modalMoreWrap.style.display = 'none';
            }

            document.body.classList.add('nf-modal-open');
            this.modalBackdrop.classList.add('is-open');
            this.modalBackdrop.setAttribute('aria-hidden', 'false');
            this.modalCloseBtn.focus();

            if (fullItem.previewUrl) {
                PreviewVideoGuard.activate(this.modalVideo, fullItem.previewUrl);
            }
        }

        _renderEpisodesForSeason(seriesItem, seasonNumber) {
            clearNode(this.episodeList);
            const season = (seriesItem.seasons || []).find((s) => Number(s.season) === Number(seasonNumber));
            if (!season || !Array.isArray(season.episodes)) return;

            season.episodes.forEach((ep, idx) => {
                const row = el('button', 'nf-episode-row', {
                    type: 'button',
                    'aria-label': `Play Episode ${ep.number}: ${ep.title}`,
                });
                const num = el('div', 'nf-tabular');
                num.style.fontWeight = '800';
                num.style.color = '#9CA3AF';
                num.textContent = String(ep.number);

                const thumbWrap = el('div', 'nf-episode-thumb');
                const img = el('img', '', { alt: ep.title || '' });
                img.src = sanitizeUrl(ep.thumb || '') || createPosterBlobUrl({
                    id: `${seriesItem.id}_s${seasonNumber}e${ep.number}`,
                    title: `S${seasonNumber} E${ep.number}`,
                    colorA: seriesItem.colorA,
                    colorB: seriesItem.colorB,
                }, false);
                thumbWrap.appendChild(img);
                if (ep.progress > 0) {
                    const bar = el('div', 'nf-cw-bar');
                    const fill = el('div', 'nf-cw-fill');
                    fill.style.width = `${Math.min(100, ep.progress)}%`;
                    bar.appendChild(fill);
                    thumbWrap.appendChild(bar);
                }

                const meta = el('div');
                const head = el('div');
                head.style.display = 'flex';
                head.style.justifyContent = 'space-between';
                head.style.gap = '10px';
                const t = el('span');
                t.style.fontWeight = '700';
                t.textContent = ep.title || `Episode ${ep.number}`;
                const d = el('span', 'nf-tabular');
                d.style.color = '#9CA3AF';
                d.style.fontSize = '0.8rem';
                d.textContent = ep.duration || '48m';
                head.appendChild(t);
                head.appendChild(d);

                const syn = el('div');
                syn.style.fontSize = '0.82rem';
                syn.style.color = '#9CA3AF';
                syn.style.marginTop = '4px';
                syn.textContent = ep.synopsis || '';

                meta.appendChild(head);
                meta.appendChild(syn);

                row.appendChild(num);
                row.appendChild(thumbWrap);
                row.appendChild(meta);

                const nextEp = season.episodes[idx + 1] || null;
                row.addEventListener('click', () => {
                    this.closeMoreInfo();
                    this.playItem(seriesItem, {
                        episodeVideoId: ep.id,
                        streamUrl: ep.videoUrl || seriesItem.videoUrl,
                        episodeLabel: `S${seasonNumber}:E${ep.number} • ${ep.title}`,
                        nextEpisode: nextEp ? Object.assign({}, nextEp, {
                            thumb: sanitizeUrl(nextEp.thumb || '') || createPosterBlobUrl(seriesItem, false),
                        }) : null,
                        onNextEpisode: (nxt) => this.playItem(seriesItem, {
                            episodeVideoId: nxt.id,
                            streamUrl: nxt.videoUrl || seriesItem.videoUrl,
                            episodeLabel: `S${seasonNumber}:E${nxt.number} • ${nxt.title}`,
                        }),
                    });
                });
                this.episodeList.appendChild(row);
            });
        }

        closeMoreInfo() {
            if (!this.modalItem) return;
            PreviewVideoGuard.stop(this.modalVideo);
            this.modalItem = null;
            this.modalBackdrop.classList.remove('is-open');
            this.modalBackdrop.setAttribute('aria-hidden', 'true');
            document.body.classList.remove('nf-modal-open');
            if (this.modalPrevFocus && typeof this.modalPrevFocus.focus === 'function') {
                this.modalPrevFocus.focus();
            }
        }

        playItem(item, opts) {
            this._hidePortal(true);
            PreviewVideoGuard.stopAll();

            // Enforce account-gated PREMIUM paywall cleanly on Play (FREE titles stay zero-login; browsing stays open)
            if (!this.isStandalone && item.canPlayNow === false) {
                const baseSub = sanitizeUrl(this.config.subscribeUrl || '/plugin/CustomPlatform/subscribe.php') || '/plugin/CustomPlatform/subscribe.php';
                let movieReturn = '/';
                if (item.watchUrl) {
                    try {
                        const parsed = new URL(item.watchUrl, window.location.origin);
                        if (parsed.origin === window.location.origin && parsed.pathname.startsWith('/')) {
                            movieReturn = parsed.pathname + parsed.search;
                        }
                    } catch (_) {
                        movieReturn = '/';
                    }
                }
                const sep = baseSub.includes('?') ? '&' : '?';
                const targetUrl = `${baseSub}${sep}redirectUri=${encodeURIComponent(movieReturn)}`;
                this.showToast(this.config.isLoggedIn
                    ? 'Active Subscriber pass required — choose a plan to unlock'
                    : 'Sign in or create a free account to unlock PREMIUM movies');
                setTimeout(() => {
                    window.location.href = targetUrl;
                }, 420);
                return;
            }

            const options = Object.assign({}, opts || {});
            const streamCandidate = sanitizeUrl(options.streamUrl || item.videoUrl || '');
            if (streamCandidate && typeof window.openQueueCinemaPlayer === 'function') {
                options.streamUrl = streamCandidate;
                if (!options.nextEpisode && Array.isArray(item.seasons) && item.seasons[0] && item.seasons[0].episodes.length > 1) {
                    const ep2 = item.seasons[0].episodes[1];
                    options.nextEpisode = Object.assign({}, ep2, {
                        thumb: sanitizeUrl(ep2.backdrop || ep2.thumb || item.backdrop || '') || createPosterBlobUrl(item, false),
                    });
                }
                window.openQueueCinemaPlayer(item, options);
                return;
            }

            if (!this.isStandalone && item.watchUrl) {
                const safeWatch = sanitizeUrl(item.watchUrl);
                if (safeWatch) {
                    window.location.href = safeWatch;
                    return;
                }
            }

            if (typeof window.openQueueCinemaPlayer === 'function') {
                window.openQueueCinemaPlayer(item, options);
            }
        }

        // ---------------------------------------------------------------------
        // Standalone Zero-Server Preview Renderer (frontend-preview/index.html)
        // ---------------------------------------------------------------------
        mountStandalone(rootEl) {
            if (!rootEl) return;
            this.root = rootEl;
            this.root.className = 'nf-app';
            clearNode(this.root);

            this._renderStandaloneNavbar();
            this._renderSearchOverlay();
            this._renderStandaloneHero();

            this.mainEl = el('main', 'nf-main');
            this.root.appendChild(this.mainEl);
            this._renderFooter();
            this._renderBottomBar();

            // Show skeleton shimmer briefly, then render hydrated rows with smooth poster fade-in
            this._renderSkeletonRows();
            setTimeout(() => {
                this._renderStandaloneRows();
            }, 260);
        }

        _renderStandaloneNavbar() {
            this.navbar = el('header', 'nf-navbar');
            const left = el('div', 'nf-nav-left');

            const brandLink = el('a', 'nf-brand-link', { href: '#top', 'aria-label': `${this.appName} Home` });
            const logoImg = el('img', 'nf-brand-logo', { alt: this.appName });
            const primaryLogo = sanitizeUrl(this.config.logoUrl || '../view/img/brand/logo-navbar.png');
            const fallbackLogo = sanitizeUrl(this.config.fallbackLogoUrl || '../brand/logo.png');
            logoImg.src = primaryLogo || fallbackLogo;
            logoImg.onerror = () => {
                if (logoImg.dataset.fallbackUsed !== '1' && fallbackLogo && logoImg.src !== fallbackLogo) {
                    logoImg.dataset.fallbackUsed = '1';
                    logoImg.src = fallbackLogo;
                } else {
                    logoImg.src = createFallbackLogoBlobUrl(this.appName);
                }
            };
            const brandText = el('span');
            brandText.textContent = this.appName;
            brandLink.appendChild(logoImg);
            brandLink.appendChild(brandText);
            brandLink.addEventListener('click', (e) => {
                e.preventDefault();
                this.activeNav = 'Home';
                this.activeTranslatorFilter = 'All';
                this._closeSearchOverlay();
                this._updateNavActive();
                this._renderStandaloneRows();
                window.scrollTo({ top: 0, behavior: 'smooth' });
            });

            this.navList = el('ul', 'nf-nav-links');
            const navTabs = ['Home', 'Agasobanuye', 'Movies', 'Series', 'My List'];
            if (!this.isStandalone && window.QueueOfflineVault && window.QueueOfflineVault.isSupported()) {
                navTabs.push('Downloads');
            }
            navTabs.forEach((label) => {
                const li = el('li');
                const btn = el('button', 'nf-nav-link' + (label === this.activeNav ? ' is-active' : ''), {
                    type: 'button',
                    'data-nav': label,
                });
                btn.textContent = label;
                btn.addEventListener('click', () => {
                    this.activeNav = label;
                    this.activeTranslatorFilter = 'All';
                    this._closeSearchOverlay();
                    this._updateNavActive();
                    this._renderStandaloneRows();
                });
                li.appendChild(btn);
                this.navList.appendChild(li);
            });

            left.appendChild(brandLink);
            left.appendChild(this.navList);

            // Right Controls: Expanding Search, Translator/Category Dropdown, Profile Menu
            const right = el('div', 'nf-nav-right');

            this.searchWrap = el('div', 'nf-search-wrap');
            const searchBox = el('div', 'nf-search-box');
            this.searchInput = el('input', 'nf-search-input', {
                type: 'search',
                placeholder: 'Titles, genres, translators…',
                'aria-label': 'Search movies, series, and translators',
            });
            const clearBtn = el('button', 'nf-icon-btn', { type: 'button', 'aria-label': 'Close search' });
            clearBtn.style.width = '26px';
            clearBtn.style.height = '26px';
            clearBtn.textContent = '×';
            clearBtn.addEventListener('click', () => this._closeSearchOverlay());
            searchBox.appendChild(this.searchInput);
            searchBox.appendChild(clearBtn);

            this.searchToggleBtn = el('button', 'nf-icon-btn', { type: 'button', 'aria-label': 'Open search' });
            this.searchToggleBtn.textContent = '🔍';
            this.searchToggleBtn.addEventListener('click', () => {
                const open = !this.searchWrap.classList.contains('is-open');
                this.searchWrap.classList.toggle('is-open', open);
                if (open) {
                    this.searchInput.focus();
                    this._openSearchOverlay();
                } else {
                    this._closeSearchOverlay();
                }
            });

            this.searchInput.addEventListener('input', () => {
                clearTimeout(this.searchDebounce);
                this.searchDebounce = setTimeout(() => {
                    this._renderSearchResults();
                }, SEARCH_DEBOUNCE_MS);
            });

            this.searchWrap.appendChild(searchBox);
            this.searchWrap.appendChild(this.searchToggleBtn);

            // Translator / Category Dropdown
            const catDrop = el('div', 'nf-dropdown-wrap');
            const catBtn = el('button', 'nf-icon-btn', { type: 'button', 'aria-label': 'Filter by translator or category' });
            catBtn.textContent = '☰';
            const catMenu = el('div', 'nf-dropdown-menu', { role: 'menu' });
            const translators = Array.from(new Set(this.catalog.map((c) => c.translator).filter(Boolean)));
            ['All', ...translators].forEach((tr) => {
                const itemBtn = el('button', 'nf-dropdown-item', { type: 'button', role: 'menuitem' });
                itemBtn.textContent = tr === 'All' ? 'All Translators' : `🎙 ${tr}`;
                itemBtn.addEventListener('click', () => {
                    this.activeTranslatorFilter = tr;
                    this.activeNav = 'Home';
                    this._updateNavActive();
                    catDrop.classList.remove('is-open');
                    this._renderStandaloneRows();
                    this.showToast(tr === 'All' ? 'Showing all translators' : `Filtered by ${tr}`);
                });
                catMenu.appendChild(itemBtn);
            });
            catBtn.addEventListener('click', () => {
                profDrop.classList.remove('is-open');
                catDrop.classList.toggle('is-open');
            });
            catDrop.appendChild(catBtn);
            catDrop.appendChild(catMenu);

            // Subtle Admin Console link (strictly visible ONLY to logged-in admins)
            let adminLinkEl = null;
            if (this.config.isAdmin && this.config.adminUrl) {
                const safeAdmin = sanitizeUrl(this.config.adminUrl);
                if (safeAdmin) {
                    adminLinkEl = el('a', 'nf-admin-pill', {
                        href: safeAdmin,
                        'aria-label': 'Open Queue Movies Admin Console',
                    });
                    adminLinkEl.textContent = 'Admin';
                }
            }

            // Profile Avatar Menu
            const profDrop = el('div', 'nf-dropdown-wrap');
            const profBtn = el('button', 'nf-avatar-btn', { type: 'button', 'aria-label': 'Profile menu' });
            const initials = (this.config.userName || 'QM').trim().slice(0, 2).toUpperCase() || 'QM';
            profBtn.textContent = this.config.isLoggedIn ? initials : 'QM';
            const profMenu = el('div', 'nf-dropdown-menu', { role: 'menu' });

            const menuActions = [];
            if (!this.isStandalone) {
                if (this.config.isLoggedIn) {
                    menuActions.push(['Plans & Devices', () => { window.location.href = sanitizeUrl(this.config.subscribeUrl || '/plugin/CustomPlatform/subscribe.php') || '/plugin/CustomPlatform/subscribe.php'; }]);
                    menuActions.push(['My Profile & History', () => { window.location.href = sanitizeUrl(this.config.loginUrl || '/user') || '/user'; }]);
                    menuActions.push(['My List', () => { this.activeNav = 'My List'; this._updateNavActive(); this._renderStandaloneRows(); }]);
                    if (window.QueueOfflineVault && window.QueueOfflineVault.isSupported()) {
                        menuActions.push(['Offline Downloads', () => { this._goNav('Downloads'); }]);
                    }
                    if (this.config.isAdmin) {
                        if (this.config.adminUrl) {
                            menuActions.push(['Queue Admin Panel', () => { window.location.href = sanitizeUrl(this.config.adminUrl) || '/plugin/CustomPlatform/admin/'; }]);
                        }
                        menuActions.push(['AVideo Video Manager', () => { window.location.href = sanitizeUrl(this.config.uploadUrl || '/mvideos') || '/mvideos'; }]);
                    }
                    menuActions.push(['Sign Out', async () => {
                        if (window.QueueOfflineVault) {
                            try { await window.QueueOfflineVault.purgePremium(); } catch (_) {}
                        }
                        window.location.href = sanitizeUrl(this.config.logoutUrl || '/logoff') || '/logoff';
                    }]);
                } else {
                    menuActions.push(['Create Account', () => { window.location.href = '/plugin/CustomPlatform/signup.php'; }]);
                    menuActions.push(['Sign In', () => { window.location.href = sanitizeUrl(this.config.loginUrl || '/user') || '/user'; }]);
                    menuActions.push(['Plans & Pricing (500 RWF+)', () => { window.location.href = sanitizeUrl(this.config.subscribeUrl || '/plugin/CustomPlatform/subscribe.php') || '/plugin/CustomPlatform/subscribe.php'; }]);
                    menuActions.push(['My List', () => { this.activeNav = 'My List'; this._updateNavActive(); this._renderStandaloneRows(); }]);
                    if (window.QueueOfflineVault && window.QueueOfflineVault.isSupported()) {
                        menuActions.push(['Offline Downloads', () => { this._goNav('Downloads'); }]);
                    }
                }
            } else {
                menuActions.push(['My List', () => { this.activeNav = 'My List'; this._updateNavActive(); this._renderStandaloneRows(); }]);
                menuActions.push(['Continue Watching', () => {
                    const cw = document.getElementById('nf-row-cw');
                    if (cw) cw.scrollIntoView({ behavior: 'smooth' });
                }]);
                menuActions.push(['Active Subscriber Plan', () => this.showToast('Active Subscribers — HD & Agasobanuye Unlocked')]);
            }

            menuActions.forEach(([label, handler]) => {
                const b = el('button', 'nf-dropdown-item', { type: 'button', role: 'menuitem' });
                b.textContent = label;
                b.addEventListener('click', () => {
                    profDrop.classList.remove('is-open');
                    handler();
                });
                profMenu.appendChild(b);
            });
            profBtn.addEventListener('click', () => {
                catDrop.classList.remove('is-open');
                profDrop.classList.toggle('is-open');
            });
            profDrop.appendChild(profBtn);
            profDrop.appendChild(profMenu);

            document.addEventListener('click', (e) => {
                if (!catDrop.contains(e.target)) catDrop.classList.remove('is-open');
                if (!profDrop.contains(e.target)) profDrop.classList.remove('is-open');
            });

            right.appendChild(this.searchWrap);
            right.appendChild(catDrop);
            if (adminLinkEl) right.appendChild(adminLinkEl);
            right.appendChild(profDrop);

            this.navbar.appendChild(left);
            this.navbar.appendChild(right);
            this.root.appendChild(this.navbar);
        }

        _updateNavActive() {
            if (!this.navList) return;
            this.navList.querySelectorAll('.nf-nav-link').forEach((btn) => {
                btn.classList.toggle('is-active', btn.getAttribute('data-nav') === this.activeNav);
            });
            this._syncBottomBar();
        }

        // Go to a top-level section (used by the phone bottom bar and the footer)
        _goNav(label) {
            this.activeNav = label;
            this.activeTranslatorFilter = 'All';
            this._closeSearchOverlay();
            this._updateNavActive();
            this._renderStandaloneRows();
            window.scrollTo({ top: 0, behavior: 'smooth' });
        }

        // Phone-only bottom bar: Home, Search, My List, Account
        _renderBottomBar() {
            const svgNS = 'http://www.w3.org/2000/svg';
            const icon = (d) => {
                const svg = document.createElementNS(svgNS, 'svg');
                svg.setAttribute('viewBox', '0 0 24 24');
                svg.setAttribute('fill', 'none');
                svg.setAttribute('stroke', 'currentColor');
                svg.setAttribute('stroke-width', '2');
                svg.setAttribute('stroke-linecap', 'round');
                svg.setAttribute('stroke-linejoin', 'round');
                svg.setAttribute('aria-hidden', 'true');
                const path = document.createElementNS(svgNS, 'path');
                path.setAttribute('d', d);
                svg.appendChild(path);
                return svg;
            };
            const items = [
                { key: 'Home', label: 'Home', d: 'M3 11l9-8 9 8v9a1 1 0 0 1-1 1h-5v-6H9v6H4a1 1 0 0 1-1-1z', onClick: () => this._goNav('Home') },
                {
                    key: 'Search', label: 'Search', d: 'M11 4a7 7 0 1 0 0 14 7 7 0 0 0 0-14zm9 16l-4-4',
                    onClick: () => {
                        if (this.searchOverlay && this.searchOverlay.classList.contains('is-open')) {
                            this._closeSearchOverlay();
                        } else if (this.searchToggleBtn) {
                            this.searchToggleBtn.click();
                        }
                        this._syncBottomBar();
                    },
                },
                { key: 'My List', label: 'My List', d: 'M12 5v14M5 12h14', onClick: () => this._goNav('My List') },
                ...(!this.isStandalone && window.QueueOfflineVault && window.QueueOfflineVault.isSupported()
                    ? [{ key: 'Downloads', label: 'Downloads', d: 'M12 3v12m0 0l-4-4m4 4l4-4M4 17v2a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-2', onClick: () => this._goNav('Downloads') }]
                    : []),
                {
                    key: 'Account', label: 'Account', d: 'M20 21a8 8 0 0 0-16 0M12 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8z',
                    onClick: (e) => {
                        const avatar = this.navbar && this.navbar.querySelector('.nf-avatar-btn');
                        if (avatar) {
                            e.stopPropagation();
                            avatar.click();
                        }
                    },
                },
            ];
            this.bottomBar = el('nav', 'nf-bottom-bar', { 'aria-label': 'Main navigation' });
            items.forEach((it) => {
                const btn = el('button', 'nf-bottom-item', { type: 'button', 'data-bottom': it.key });
                btn.appendChild(icon(it.d));
                const span = el('span');
                span.textContent = it.label;
                btn.appendChild(span);
                btn.addEventListener('click', it.onClick);
                this.bottomBar.appendChild(btn);
            });
            this.root.appendChild(this.bottomBar);
            this._syncBottomBar();
        }

        _syncBottomBar() {
            if (!this.bottomBar) return;
            const searchOpen = Boolean(this.searchOverlay && this.searchOverlay.classList.contains('is-open'));
            this.bottomBar.querySelectorAll('.nf-bottom-item').forEach((btn) => {
                const key = btn.getAttribute('data-bottom');
                let active = false;
                if (key === 'Search') active = searchOpen;
                else if (key === 'Home' || key === 'My List' || key === 'Downloads') active = !searchOpen && this.activeNav === key;
                btn.classList.toggle('is-active', active);
            });
        }

        _renderFooter() {
            const footer = el('footer', 'nf-footer');
            const top = el('div', 'nf-footer-top');

            const brand = el('div', 'nf-footer-brand');
            const name = el('strong');
            name.textContent = this.appName;
            const tagline = el('p');
            tagline.textContent = 'Watch movies and series anytime, anywhere.';
            brand.appendChild(name);
            brand.appendChild(tagline);

            const links = el('nav', 'nf-footer-links', { 'aria-label': 'Footer' });
            ['Home', 'Movies', 'Series', 'My List'].forEach((label) => {
                const b = el('button', 'nf-footer-link', { type: 'button' });
                b.textContent = label;
                b.addEventListener('click', () => this._goNav(label));
                links.appendChild(b);
            });
            if (!this.isStandalone) {
                const legalLinks = [
                    { label: 'Subscribe', url: this.config.subscribeUrl || '/plugin/CustomPlatform/subscribe.php' },
                    { label: 'About', url: '/plugin/CustomPlatform/pages/about.php' },
                    { label: 'Terms', url: '/plugin/CustomPlatform/pages/terms.php' },
                    { label: 'Privacy', url: '/plugin/CustomPlatform/pages/privacy.php' },
                    { label: 'Refunds', url: '/plugin/CustomPlatform/pages/refunds.php' },
                    { label: 'DMCA', url: '/plugin/CustomPlatform/pages/dmca.php' },
                ];
                legalLinks.forEach((lnk) => {
                    const safe = sanitizeUrl(lnk.url);
                    if (!safe) return;
                    const a = el('a', 'nf-footer-link', { href: safe });
                    a.textContent = lnk.label;
                    links.appendChild(a);
                });
            }
            FOOTER_LINKS.forEach((lnk) => {
                const safe = sanitizeUrl(lnk && lnk.url);
                if (!safe || !lnk.label) return;
                const a = el('a', 'nf-footer-link', { href: safe, target: '_blank', rel: 'noopener noreferrer' });
                a.textContent = String(lnk.label);
                links.appendChild(a);
            });

            top.appendChild(brand);
            top.appendChild(links);
            const copy = el('p', 'nf-footer-copy');
            copy.textContent = `\u00A9 ${new Date().getFullYear()} ${this.appName}. All rights reserved.`;
            footer.appendChild(top);
            footer.appendChild(copy);
            this.root.appendChild(footer);
        }

        // Feature 8: Instant Search Overlay + Filter Chips
        _renderSearchOverlay() {
            this.searchOverlay = el('section', 'nf-search-overlay', {
                'aria-label': 'Instant search results',
                'aria-hidden': 'true',
            });
            this.searchHeading = el('h2');
            this.searchHeading.style.margin = '0';
            this.searchHeading.textContent = 'Explore Catalog';

            this.searchChips = el('div', 'nf-filter-chips');
            ['All', 'Free', 'Premium', ...this.categories].forEach((cat) => {
                const chip = el('button', 'nf-chip' + (cat === 'All' ? ' is-active' : ''), {
                    type: 'button',
                    'data-cat': cat,
                });
                chip.textContent = cat;
                chip.addEventListener('click', () => {
                    this.activeSearchFilter = cat;
                    this.searchChips.querySelectorAll('.nf-chip').forEach((c) => {
                        c.classList.toggle('is-active', c.getAttribute('data-cat') === cat);
                    });
                    this._renderSearchResults();
                });
                this.searchChips.appendChild(chip);
            });

            this.searchGrid = el('div', 'nf-search-grid');
            this.searchOverlay.appendChild(this.searchHeading);
            this.searchOverlay.appendChild(this.searchChips);
            this.searchOverlay.appendChild(this.searchGrid);
            this.root.appendChild(this.searchOverlay);

            document.addEventListener('keydown', (e) => {
                if (e.key === 'Escape' && this.searchOverlay.classList.contains('is-open') && !this.modalItem) {
                    if (window.QueueCinemaPlayer && window.QueueCinemaPlayer.isOpen) return;
                    this._closeSearchOverlay();
                }
            });
        }

        _openSearchOverlay() {
            this._hidePortal(true);
            this.searchOverlay.classList.add('is-open');
            this.searchOverlay.setAttribute('aria-hidden', 'false');
            this._renderSearchResults();
            this._syncBottomBar();
        }

        _closeSearchOverlay() {
            this.searchWrap.classList.remove('is-open');
            this.searchInput.value = '';
            this.searchOverlay.classList.remove('is-open');
            this.searchOverlay.setAttribute('aria-hidden', 'true');
            this._syncBottomBar();
        }

        _renderSearchResults() {
            if (this.searchAbort) this.searchAbort.abort();
            this.searchAbort = new AbortController();

            const q = (this.searchInput.value || '').trim().toLowerCase();
            const cat = this.activeSearchFilter;
            const matches = this.catalog.filter((item) => {
                const tier = String(item.accessTier || 'premium').toLowerCase();
                let catMatch = false;
                if (cat === 'All') {
                    catMatch = true;
                } else if (cat === 'Free') {
                    catMatch = tier === 'free';
                } else if (cat === 'Premium') {
                    catMatch = tier !== 'free';
                } else {
                    catMatch = (item.categories || []).includes(cat) || (item.genres || []).includes(cat);
                }
                if (!catMatch) return false;
                if (!q) return true;
                return (
                    (item.title || '').toLowerCase().includes(q) ||
                    (item.translator || '').toLowerCase().includes(q) ||
                    (item.synopsis || '').toLowerCase().includes(q) ||
                    (item.genres || []).some((g) => g.toLowerCase().includes(q))
                );
            });

            this.searchHeading.textContent = q
                ? `Results for "${this.searchInput.value.trim()}" (${matches.length})`
                : `${cat === 'All' ? 'Browse All Titles' : cat} (${matches.length})`;

            clearNode(this.searchGrid);
            if (matches.length === 0) {
                const empty = el('p');
                empty.style.color = '#9CA3AF';
                empty.textContent = 'No titles or translators matched your search.';
                this.searchGrid.appendChild(empty);
                return;
            }
            matches.forEach((item) => {
                this.searchGrid.appendChild(this._createCard(item, { portrait: false }));
            });
        }

        // Feature 1: Full-Bleed Hero Billboard (with graceful Queue Movies empty state)
        _renderStandaloneHero() {
            const featured = this.catalog.find((c) => c.isFeaturedHero) || this.catalog[0];
            if (!featured) {
                const emptyHero = el('section', 'nf-hero nf-hero--empty', { id: 'top', 'aria-label': `${this.appName} welcome` });
                const scrimBottom = el('div', 'nf-hero-scrim-bottom');
                const content = el('div', 'nf-hero-content');
                const badge = el('span', 'nf-badge nf-badge--new');
                badge.textContent = 'COMING SOON';
                const title = el('h1', 'nf-hero-title');
                title.textContent = 'New movies arriving soon';
                const synopsis = el('p', 'nf-hero-synopsis');
                synopsis.textContent = `${this.appName} is preparing fresh Agasobanuye releases, Action hits, Series, and Comedy favorites in HD.`;
                const actions = el('div', 'nf-hero-actions');
                if (this.config.isAdmin && this.config.adminUrl) {
                    const addLink = el('a', 'nf-btn-play', { href: sanitizeUrl(this.config.adminUrl) || '/plugin/CustomPlatform/admin/' });
                    addLink.style.textDecoration = 'none';
                    addLink.textContent = '+ Open Queue Admin';
                    actions.appendChild(addLink);
                } else if (!this.config.isLoggedIn && this.config.loginUrl) {
                    const signLink = el('a', 'nf-btn-play', { href: sanitizeUrl(this.config.loginUrl) || '/user' });
                    signLink.style.textDecoration = 'none';
                    signLink.textContent = 'Sign In';
                    actions.appendChild(signLink);
                }
                content.appendChild(badge);
                content.appendChild(title);
                content.appendChild(synopsis);
                content.appendChild(actions);
                emptyHero.appendChild(scrimBottom);
                emptyHero.appendChild(content);
                this.root.appendChild(emptyHero);
                return;
            }

            const hero = el('section', 'nf-hero', { id: 'top', 'aria-label': 'Featured spotlight' });
            const media = el('div', 'nf-hero-media');

            const poster = el('img', 'nf-hero-poster' + (!prefersReducedMotion() ? ' is-kenburns' : ''), {
                alt: featured.title || '',
            });
            poster.src = sanitizeUrl(featured.backdrop || '') || createPosterBlobUrl(featured, false);

            const video = el('video', 'nf-hero-video', { muted: '', playsinline: '', loop: '' });
            video.addEventListener('playing', () => {
                video.classList.add('is-visible');
                poster.classList.remove('is-kenburns');
            });
            video.addEventListener('error', () => {
                PreviewVideoGuard.stop(video);
            });

            media.appendChild(poster);
            media.appendChild(video);

            const scrimLeft = el('div', 'nf-hero-scrim-left');
            const scrimBottom = el('div', 'nf-hero-scrim-bottom');

            const content = el('div', 'nf-hero-content');
            const meta = el('div', 'nf-hero-meta');
            meta.appendChild(this._buildAccessBadge(featured));
            const newBadge = el('span', 'nf-badge nf-badge--new');
            newBadge.textContent = 'FEATURED';
            const hdBadge = el('span', 'nf-badge nf-badge--hd');
            hdBadge.textContent = 'HD';
            const yearEl = el('span');
            yearEl.textContent = `${featured.year || 2025} • ${featured.duration || '2h 08m'}`;
            meta.appendChild(newBadge);
            meta.appendChild(hdBadge);
            meta.appendChild(yearEl);
            if (featured.translator) {
                const tr = el('span', 'nf-badge nf-badge--translator');
                tr.textContent = `🎙 ${featured.translator}`;
                meta.appendChild(tr);
            }

            const title = el('h1', 'nf-hero-title');
            title.textContent = featured.title;

            const synopsis = el('p', 'nf-hero-synopsis');
            synopsis.textContent = featured.synopsis;

            const actions = el('div', 'nf-hero-actions');
            const playBtn = el('button', 'nf-btn-play', { type: 'button', 'aria-label': `Play ${featured.title}` });
            playBtn.textContent = '▶ Play';
            playBtn.addEventListener('click', () => this.playItem(featured));

            const infoBtn = el('button', 'nf-btn-glass', { type: 'button', 'aria-label': `More info about ${featured.title}` });
            infoBtn.textContent = 'ⓘ More Info';
            infoBtn.addEventListener('click', () => this.openMoreInfo(featured));

            actions.appendChild(playBtn);
            actions.appendChild(infoBtn);

            content.appendChild(meta);
            content.appendChild(title);
            content.appendChild(synopsis);
            content.appendChild(actions);

            const muteWrap = el('div', 'nf-hero-mute-wrap');
            const muteBtn = el('button', 'nf-mute-pill', { type: 'button', 'aria-label': 'Toggle hero preview audio' });
            muteBtn.textContent = '🔇';
            muteBtn.addEventListener('click', () => {
                video.muted = !video.muted;
                muteBtn.textContent = video.muted ? '🔇' : '🔊';
            });
            const rating = el('span', 'nf-hero-rating');
            rating.textContent = featured.rating || '16+';
            muteWrap.appendChild(muteBtn);
            muteWrap.appendChild(rating);

            hero.appendChild(media);
            hero.appendChild(scrimLeft);
            hero.appendChild(scrimBottom);
            hero.appendChild(content);
            hero.appendChild(muteWrap);
            this.root.appendChild(hero);

            // Auto-fade to muted looping trailer after 1500ms if network/motion allow
            if (featured.previewUrl && !isLowBandwidth() && !prefersReducedMotion()) {
                this.heroTimer = setTimeout(() => {
                    if (!this.modalItem && !(window.QueueCinemaPlayer && window.QueueCinemaPlayer.isOpen)) {
                        PreviewVideoGuard.activate(video, featured.previewUrl);
                    }
                }, HERO_PREVIEW_DELAY_MS);
            }
        }

        _renderSkeletonRows() {
            clearNode(this.mainEl);
            for (let r = 0; r < 3; r++) {
                const sec = el('section', 'nf-row-section');
                const titleSkel = el('div', 'nf-skeleton');
                titleSkel.style.width = '210px';
                titleSkel.style.height = '22px';
                titleSkel.style.marginBottom = '14px';
                const track = el('div', 'nf-carousel-track');
                for (let c = 0; c < 6; c++) {
                    const skel = el('div', 'nf-card nf-skeleton');
                    track.appendChild(skel);
                }
                sec.appendChild(titleSkel);
                sec.appendChild(track);
                this.mainEl.appendChild(sec);
            }
        }

        _renderStandaloneRows() {
            clearNode(this.mainEl);

            let scoped = this.catalog;
            if (this.activeTranslatorFilter !== 'All') {
                scoped = scoped.filter((i) => i.translator === this.activeTranslatorFilter);
            }
            if (this.activeNav === 'Downloads') {
                this._renderDownloadsView();
                return;
            }
            if (this.activeNav === 'My List') {
                const listItems = scoped.filter((i) => this.myList.has(String(i.id)));
                this.mainEl.appendChild(this._buildCarouselRow({
                    id: 'mylist',
                    title: `My List (${listItems.length})`,
                    items: listItems,
                    emptyText: 'Your list is empty. Hover any card and click + to save titles.',
                }));
                return;
            }
            if (this.activeNav === 'Agasobanuye') {
                scoped = scoped.filter((i) => Boolean(i.translator));
            } else if (this.activeNav === 'Movies') {
                scoped = scoped.filter((i) => !i.isSeries);
            } else if (this.activeNav === 'Series') {
                scoped = scoped.filter((i) => Boolean(i.isSeries));
            }

            // Continue Watching Row (Feature 6)
            const cwItems = scoped.filter((i) => i.progress > 0 && !this.dismissedCw.has(String(i.id)));
            if (cwItems.length > 0) {
                this.mainEl.appendChild(this._buildCarouselRow({
                    id: 'cw',
                    title: 'Continue Watching',
                    items: cwItems,
                    isContinueWatching: true,
                }));
            }

            // Top 10 in Rwanda Today (Feature 5: explicit admin-pinned top10Rank first, then views)
            const top10 = scoped
                .slice()
                .sort((a, b) => {
                    const ra = Number.isInteger(a.top10Rank) ? a.top10Rank : 999;
                    const rb = Number.isInteger(b.top10Rank) ? b.top10Rank : 999;
                    if (ra !== rb) return ra - rb;
                    return (b.views || 0) - (a.views || 0);
                })
                .slice(0, 10);
            // Only show "Top 10" once there are at least 3 titles, so a new catalog doesn't look empty
            if (top10.length >= 3 && this.activeTranslatorFilter === 'All' && this.activeNav === 'Home') {
                this.mainEl.appendChild(this._buildCarouselRow({
                    id: 'top10',
                    title: 'Top 10 in Rwanda Today',
                    items: top10,
                    isTop10: true,
                }));
            }

            // Free to Watch Row (instant zero-login playback)
            const freeItems = scoped.filter((i) => String(i.accessTier || 'premium').toLowerCase() === 'free');
            if (freeItems.length > 0 && this.activeNav === 'Home') {
                this.mainEl.appendChild(this._buildCarouselRow({
                    id: 'free-to-watch',
                    title: 'Free to Watch',
                    items: freeItems,
                }));
            }

            // Curated Category Rows
            const rowSpecs = [
                ['agasobanuye', 'Agasobanuye — Newly Translated', (i) => Boolean(i.translator)],
                ['action', 'Action', (i) => (i.categories || []).includes('Action')],
                ['series', 'Series', (i) => Boolean(i.isSeries) || (i.categories || []).includes('Series')],
                ['comedy', 'Comedy', (i) => (i.categories || []).includes('Comedy')],
            ];

            rowSpecs.forEach(([id, title, pred]) => {
                const items = scoped.filter(pred);
                if (items.length > 0) {
                    this.mainEl.appendChild(this._buildCarouselRow({ id, title, items }));
                }
            });
        }

        _renderDownloadsView() {
            const section = el('section', 'nf-row-section nf-downloads-section', { id: 'nf-row-downloads' });
            const header = el('div', 'nf-row-header');
            const title = el('h2', 'nf-row-title');
            title.textContent = 'Offline Downloads';
            const usagePill = el('span', 'nf-badge nf-badge--hd nf-tabular');
            usagePill.textContent = 'Loading…';
            header.appendChild(title);
            header.appendChild(usagePill);
            section.appendChild(header);

            const note = el('p', 'nf-downloads-note');
            note.textContent = 'Saved titles stay encrypted inside Queue Movies (AES-256-GCM) and remain playable without internet until expiry.';
            section.appendChild(note);

            const grid = el('div', 'nf-downloads-grid');
            section.appendChild(grid);
            this.mainEl.appendChild(section);

            const vault = window.QueueOfflineVault;
            if (!vault || !vault.isSupported()) {
                usagePill.textContent = 'Unavailable';
                const p = el('p');
                p.style.color = '#9CA3AF';
                p.textContent = 'Offline downloads require HTTPS (or localhost) with IndexedDB & Web Crypto support.';
                grid.appendChild(p);
                return;
            }

            vault.listItems().then(({ items, totalBytes }) => {
                const maxTitles = Number(this.config.offlineMaxTitles || 5);
                usagePill.textContent = `${items.length}/${maxTitles} titles • ${vault.formatBytes(totalBytes)}`;
                clearNode(grid);
                if (!items.length) {
                    const empty = el('p');
                    empty.style.color = '#9CA3AF';
                    empty.textContent = 'No offline titles saved yet. Open any title and click "⬇ Save Offline" to watch without internet.';
                    grid.appendChild(empty);
                    return;
                }
                items.forEach((saved) => {
                    const card = el('article', 'nf-downloads-card');
                    const thumbWrap = el('div', 'nf-downloads-thumb');
                    const img = el('img', '', { alt: saved.title || 'Saved title' });
                    if (saved.posterBlob instanceof Blob) {
                        img.src = URL.createObjectURL(saved.posterBlob);
                    } else {
                        img.src = createPosterBlobUrl({ id: saved.videoId, title: saved.title }, false);
                    }
                    thumbWrap.appendChild(img);

                    const body = el('div', 'nf-downloads-body');
                    const topMeta = el('div', 'nf-badge-group');
                    topMeta.appendChild(this._buildAccessBadge({ accessTier: saved.accessTier, canPlayNow: true }));
                    const expBadge = el('span', 'nf-badge nf-badge--hd nf-tabular');
                    expBadge.textContent = vault.formatRemaining(saved.expiresAt);
                    topMeta.appendChild(expBadge);

                    const h = el('h3', 'nf-downloads-title');
                    h.textContent = saved.title || 'Saved Title';

                    const meta = el('div', 'nf-downloads-meta nf-tabular');
                    const parts = [vault.formatBytes(saved.totalBytes), `${saved.segmentCount || 0} chunks`];
                    if (saved.translator) parts.unshift(`🎙 ${saved.translator}`);
                    meta.textContent = parts.join(' • ');

                    const actions = el('div', 'nf-downloads-actions');
                    const playBtn = el('button', 'nf-btn-play', { type: 'button' });
                    playBtn.style.padding = '8px 14px';
                    playBtn.style.fontSize = '0.84rem';
                    playBtn.textContent = '▶ Play Offline';
                    playBtn.addEventListener('click', () => {
                        if (typeof window.openQueueCinemaPlayer === 'function') {
                            window.openQueueCinemaPlayer(saved, {
                                offline: true,
                                streamUrl: `qm-offline://${saved.videoId}`,
                            });
                        }
                    });

                    const delBtn = el('button', 'nf-btn-glass', { type: 'button' });
                    delBtn.style.padding = '8px 12px';
                    delBtn.style.fontSize = '0.84rem';
                    delBtn.textContent = 'Delete';
                    delBtn.addEventListener('click', async () => {
                        await vault.deleteItem(saved.videoId);
                        this.showToast(`Deleted "${saved.title}" from Offline Downloads`);
                        this._renderStandaloneRows();
                    });

                    actions.appendChild(playBtn);
                    actions.appendChild(delBtn);

                    body.appendChild(topMeta);
                    body.appendChild(h);
                    body.appendChild(meta);
                    body.appendChild(actions);

                    card.appendChild(thumbWrap);
                    card.appendChild(body);
                    grid.appendChild(card);
                });
            }).catch(() => {
                usagePill.textContent = 'Error';
            });
        }

        _buildCarouselRow(spec) {
            const section = el('section', 'nf-row-section', { id: `nf-row-${spec.id}` });
            const header = el('div', 'nf-row-header');
            const title = el('h2', 'nf-row-title');
            title.textContent = spec.title;
            const dashesWrap = el('div', 'nf-row-dashes', { 'aria-hidden': 'true' });

            const dashCount = Math.max(1, Math.min(5, Math.ceil((spec.items.length || 1) / 3)));
            const dashes = [];
            for (let i = 0; i < dashCount; i++) {
                const d = el('span', 'nf-dash' + (i === 0 ? ' is-active' : ''));
                dashes.push(d);
                dashesWrap.appendChild(d);
            }

            header.appendChild(title);
            header.appendChild(dashesWrap);
            section.appendChild(header);

            if (!spec.items.length) {
                const empty = el('p');
                empty.style.color = '#9CA3AF';
                empty.textContent = spec.emptyText || 'No titles available.';
                section.appendChild(empty);
                return section;
            }

            const shell = el('div', 'nf-carousel-shell');
            const leftBtn = el('button', 'nf-chevron nf-chevron--left', {
                type: 'button',
                'aria-label': `Scroll ${spec.title} left`,
                disabled: '',
            });
            leftBtn.textContent = '‹';

            const rightBtn = el('button', 'nf-chevron nf-chevron--right', {
                type: 'button',
                'aria-label': `Scroll ${spec.title} right`,
            });
            rightBtn.textContent = '›';

            const track = el('div', 'nf-carousel-track');
            spec.items.forEach((item, index) => {
                if (spec.isTop10) {
                    const wrap = el('div', 'nf-top10-item');
                    wrap.appendChild(createTop10RankSvg(index + 1));
                    wrap.appendChild(this._createCard(item, { portrait: true, rank: index + 1 }));
                    track.appendChild(wrap);
                } else {
                    track.appendChild(this._createCard(item, {
                        portrait: false,
                        isContinueWatching: Boolean(spec.isContinueWatching),
                    }));
                }
            });

            const updateControls = () => {
                const maxScroll = Math.max(0, track.scrollWidth - track.clientWidth);
                leftBtn.disabled = track.scrollLeft <= 4;
                rightBtn.disabled = track.scrollLeft >= maxScroll - 4;
                const progress = maxScroll > 0 ? track.scrollLeft / maxScroll : 0;
                const activeIdx = Math.min(dashes.length - 1, Math.round(progress * (dashes.length - 1)));
                dashes.forEach((d, idx) => d.classList.toggle('is-active', idx === activeIdx));
            };

            leftBtn.addEventListener('click', () => {
                track.scrollBy({ left: -Math.max(300, track.clientWidth * 0.78), behavior: 'smooth' });
            });
            rightBtn.addEventListener('click', () => {
                track.scrollBy({ left: Math.max(300, track.clientWidth * 0.78), behavior: 'smooth' });
            });
            track.addEventListener('scroll', updateControls, { passive: true });
            requestAnimationFrame(updateControls);

            shell.appendChild(leftBtn);
            shell.appendChild(track);
            shell.appendChild(rightBtn);
            section.appendChild(shell);
            return section;
        }

        _createCard(item, opts) {
            const options = opts || {};
            const card = el('article', 'nf-card' + (options.portrait ? ' nf-card--portrait' : ''), {
                tabindex: '0',
                role: 'button',
                'aria-label': `${item.title}${item.translator ? `, translated by ${item.translator}` : ''}`,
            });

            const img = el('img', 'nf-card-img', { alt: item.title || '', loading: 'lazy' });
            const posterUrl = sanitizeUrl(options.portrait ? (item.poster || '') : (item.backdrop || ''))
                || createPosterBlobUrl(item, Boolean(options.portrait));
            img.addEventListener('load', () => img.classList.add('is-loaded'));
            img.addEventListener('error', () => {
                img.src = createPosterBlobUrl(item, Boolean(options.portrait));
            });
            img.src = posterUrl;

            const scrim = el('div', 'nf-card-scrim');

            // Top Corner Badges (Feature 10: clean, zero text clutter + FREE / PREMIUM tier pill)
            const topBadges = el('div', 'nf-card-badges-top');
            const leftGroup = el('div', 'nf-badge-group');
            leftGroup.appendChild(this._buildAccessBadge(item));
            if (options.rank && options.rank <= 10) {
                const t10 = el('span', 'nf-badge nf-badge--new');
                t10.textContent = 'TOP 10';
                leftGroup.appendChild(t10);
            } else if (item.isNew) {
                const nb = el('span', 'nf-badge nf-badge--new');
                nb.textContent = 'NEW';
                leftGroup.appendChild(nb);
            }
            const hd = el('span', 'nf-badge nf-badge--hd');
            hd.textContent = 'HD';
            leftGroup.appendChild(hd);
            topBadges.appendChild(leftGroup);

            if (item.translator && !options.isContinueWatching) {
                const tr = el('span', 'nf-badge nf-badge--translator');
                tr.textContent = item.translator;
                topBadges.appendChild(tr);
            }

            // Compact Title Overlay
            const footer = el('div', 'nf-card-footer');
            const titleEl = el('div', 'nf-card-title');
            titleEl.textContent = item.title || '';
            footer.appendChild(titleEl);

            if (options.isContinueWatching && item.remainingText) {
                const cap = el('div', 'nf-card-caption');
                cap.textContent = item.remainingText;
                footer.appendChild(cap);
            }

            card.appendChild(img);
            card.appendChild(scrim);
            card.appendChild(topBadges);
            card.appendChild(footer);

            // Continue Watching Flush Progress Bar + Dismiss Icon (Feature 6)
            if (options.isContinueWatching && item.progress > 0) {
                const bar = el('div', 'nf-cw-bar');
                const fill = el('div', 'nf-cw-fill');
                fill.style.width = `${Math.min(100, item.progress)}%`;
                bar.appendChild(fill);
                card.appendChild(bar);

                const dismiss = el('button', 'nf-cw-dismiss', {
                    type: 'button',
                    'aria-label': `Remove ${item.title} from Continue Watching`,
                });
                dismiss.textContent = '×';
                dismiss.addEventListener('click', (e) => {
                    e.stopPropagation();
                    this.dismissedCw.add(String(item.id));
                    this._saveStoredSet('qm_dismissed_cw', this.dismissedCw);
                    this._hidePortal(true);
                    this._renderStandaloneRows();
                    this.showToast(`Removed "${item.title}" from Continue Watching`);
                });
                card.appendChild(dismiss);
            }

            card.addEventListener('mouseenter', () => this._schedulePortalShow(card, item));
            card.addEventListener('mouseleave', () => clearTimeout(this.hoverTimer));
            card.addEventListener('click', () => this.openMoreInfo(item));
            card.addEventListener('keydown', (e) => {
                if (e.key === 'Enter' || e.key === ' ') {
                    e.preventDefault();
                    this.openMoreInfo(item);
                }
            });

            return card;
        }

        // ---------------------------------------------------------------------
        // Live AVideo YouPHPFlix2 Enhancement Mode (Zero Core File Edits)
        // Consolidated with translator badge rendering (single MutationObserver)
        // ---------------------------------------------------------------------
        enhanceLiveAVideo() {
            const TRANSLATOR_REGEX = /(?:translator|narrator|agasobanuye|interpreter)\s*[:\-]\s*([^|\r\n,;]+)/i;
            const showBadges = this.config.showTranslatorBadge !== false;
            this._registerServiceWorker();
            if (window.QueueOfflineVault) {
                window.QueueOfflineVault.purgeExpired().catch(() => {});
            }

            // On live homepage (/), mount the full Queue Movies Netflix-grade UI backed by catalog.php
            if (this.config.isHomePage && (this.config.catalogEndpoint || this.config.offlineBoot)) {
                if (typeof window.closeFlixFullScreen !== 'function') {
                    window.closeFlixFullScreen = function () {};
                }
                this.isLiveHomeMounted = true;
                document.body.classList.add('qm-netflix-home');
                let liveRoot = document.getElementById('nf-live-root');
                if (!liveRoot) {
                    liveRoot = el('div', 'nf-app', { id: 'nf-live-root' });
                    document.body.prepend(liveRoot);
                }

                // Mount instant navbar + skeleton shimmer while live catalog fetches
                this.root = liveRoot;
                clearNode(this.root);
                this._renderStandaloneNavbar();
                this._renderSearchOverlay();
                this.mainEl = el('main', 'nf-main');
                this.mainEl.style.marginTop = '84px';
                this.root.appendChild(this.mainEl);
                this._renderSkeletonRows();

                if (this.config.offlineBoot || !this.config.catalogEndpoint) {
                    this.catalog = [];
                    this.activeNav = 'Downloads';
                    this.mountStandalone(liveRoot);
                    return;
                }

                fetch(this.config.catalogEndpoint, { credentials: 'same-origin' })
                    .then((res) => (res.ok ? res.json() : null))
                    .then((payload) => {
                        if (!payload || !payload.ok) {
                            this.catalog = [];
                        } else {
                            this.catalog = Array.isArray(payload.catalog) ? payload.catalog : [];
                            this.appName = payload.appName || this.appName;
                            this.config.isLoggedIn = Boolean(payload.isLoggedIn);
                            this.config.isAdmin = Boolean(payload.isAdmin);
                            this.config.isSubscriber = Boolean(payload.isSubscriber);
                            this.config.subscriptionPlan = payload.subscriptionPlan || '';
                            this.config.maxDevices = Number(payload.maxDevices || 0);
                            this.config.deviceId = payload.deviceId || '';
                            this.config.heartbeatEndpoint = payload.heartbeatEndpoint || this.config.heartbeatEndpoint;
                            this.config.offlineKeyEndpoint = payload.offlineKeyEndpoint || this.config.offlineKeyEndpoint;
                            this.config.offlineMaxTitles = Number(payload.offlineMaxTitles || this.config.offlineMaxTitles || 5);
                            this.config.userName = payload.userName || '';
                            this.config.adminUrl = payload.adminUrl || '';
                            this.config.loginUrl = payload.loginUrl || this.config.loginUrl;
                            this.config.subscribeUrl = payload.subscribeUrl || this.config.subscribeUrl || '/plugin/CustomPlatform/subscribe.php';
                            this.config.categories = Array.isArray(payload.categories) ? payload.categories : this.config.categories;
                            this.csrfToken = payload.csrfToken || '';
                            if (Array.isArray(payload.myListIds)) {
                                this.myList = new Set(payload.myListIds.map(String));
                            }
                            // Wipe Premium offline vault titles if user logged out or subscription expired/revoked
                            if (window.QueueOfflineVault && (!this.config.isLoggedIn || (!this.config.isSubscriber && !this.config.isAdmin))) {
                                window.QueueOfflineVault.purgePremium().catch(() => {});
                            }
                        }
                        this.mountStandalone(liveRoot);
                    })
                    .catch(() => {
                        this.catalog = [];
                        if (navigator.onLine === false && window.QueueOfflineVault) {
                            this.activeNav = 'Downloads';
                        }
                        this.mountStandalone(liveRoot);
                    });
                return;
            }

            // Non-homepage pages (Watch page, Categories, Search): enhance cards + watch translator badge
            const nav = document.getElementById('mainNavBar');
            if (nav) {
                window.addEventListener('scroll', () => {
                    nav.classList.toggle('is-scrolled', window.scrollY > 50);
                }, { passive: true });
            }

            const createTranslatorBadge = (name, watchMode) => {
                const span = el('span', 'custom-platform-translator-badge ' + (
                    watchMode
                        ? 'custom-platform-translator-badge--watch'
                        : 'custom-platform-translator-badge--card'
                ));
                span.textContent = watchMode ? (`Translator / Narrator: ${name}`) : name;
                return span;
            };

            const mountWatchPageTranslator = () => {
                if (!showBadges) return;
                let translator = '';
                if (window.CUSTOM_PLATFORM_TRANSLATOR) {
                    translator = String(window.CUSTOM_PLATFORM_TRANSLATOR).trim();
                } else {
                    const fallbackEl = document.getElementById('custom-platform-watch-translator');
                    if (fallbackEl) {
                        translator = (fallbackEl.getAttribute('data-translator') || '').trim();
                    }
                }
                if (!translator || document.querySelector('.custom-platform-translator-badge--watch[data-mounted="1"]')) {
                    return;
                }
                const heading = document.querySelector('.videoDetailsHeader .SeoTags h1, .videoDetailsHeader h1, #videoTitle, .videoTitle');
                if (!heading) return;
                const badge = createTranslatorBadge(translator, true);
                badge.setAttribute('data-mounted', '1');
                heading.insertAdjacentElement('afterend', badge);
            };

            const extractTranslatorForCard = (card, cell) => {
                const explicit = (card.getAttribute('data-translator') || '').trim();
                if (explicit) return explicit;

                const crc = card.getAttribute('crc');
                if (crc) {
                    const posterPanel = document.getElementById(`poster${crc}`);
                    if (posterPanel) {
                        const infoEl = posterPanel.querySelector('.mainInfoText') || posterPanel;
                        const panelMatch = (infoEl.textContent || '').match(TRANSLATOR_REGEX);
                        if (panelMatch && panelMatch[1]) {
                            return panelMatch[1].trim();
                        }
                    }
                }

                const text = cell ? (cell.getAttribute('data-description') || cell.textContent || '') : '';
                const match = text.match(TRANSLATOR_REGEX);
                return (match && match[1]) ? match[1].trim() : '';
            };

            const bindFlixCards = (scope) => {
                const cards = (scope || document).querySelectorAll('.flix-carousel .thumbsImage, .galleryVideo .thumbsImage, .videosDetails .thumbsImage');
                cards.forEach((card) => {
                    const cell = card.closest('.carousel-cell, .galleryVideo, .videosDetails') || card.parentElement;
                    const translator = extractTranslatorForCard(card, cell);

                    if (showBadges && translator && translator.length <= 60 && !card.querySelector('.custom-platform-translator-badge--card')) {
                        const mount = card.querySelector('.tile__media') || card;
                        mount.appendChild(createTranslatorBadge(translator, false));
                    }

                    if (card.dataset.nfBound === '1') return;
                    card.dataset.nfBound = '1';
                    const link = cell ? cell.querySelector('a[href]') : null;
                    const img = card.querySelector('img');
                    const titleNode = cell ? cell.querySelector('h4, .title, a[title]') : null;
                    const videoId = card.getAttribute('videos_id') || (cell && cell.getAttribute('videos_id')) || '';
                    const item = {
                        id: videoId || (link ? link.getAttribute('href') : Math.random().toString(36).slice(2)),
                        title: (titleNode && (titleNode.getAttribute('title') || titleNode.textContent) || 'Watch Video').trim(),
                        backdrop: img ? (img.currentSrc || img.getAttribute('src') || '') : '',
                        watchUrl: link ? link.getAttribute('href') : '',
                        translator,
                    };
                    card.addEventListener('mouseenter', () => this._schedulePortalShow(card, item));
                    card.addEventListener('mouseleave', () => clearTimeout(this.hoverTimer));
                });
            };

            mountWatchPageTranslator();
            bindFlixCards(document);
            const container = document.getElementById('carouselRows')
                || document.getElementById('categoriesContainer')
                || document.getElementById('mainContainer');
            if (container && typeof MutationObserver !== 'undefined') {
                new MutationObserver((mutations) => {
                    for (let i = 0; i < mutations.length; i += 1) {
                        if (mutations[i].addedNodes && mutations[i].addedNodes.length > 0) {
                            bindFlixCards(container);
                            break;
                        }
                    }
                }).observe(container, { childList: true, subtree: true });
            }
        }
    }

    window.QueueNetflixUI = QueueNetflixUI;

    function boot() {
        if (window.QUEUE_PREVIEW_CONFIG) {
            const root = document.getElementById('nf-app-root');
            const ui = new QueueNetflixUI(Object.assign({ standalone: true }, window.QUEUE_PREVIEW_CONFIG));
            window.queueNetflixUIInstance = ui;
            ui.mountStandalone(root);
        } else if (window.CUSTOM_PLATFORM_FRONTEND) {
            const ui = new QueueNetflixUI(Object.assign({ standalone: false }, window.CUSTOM_PLATFORM_FRONTEND));
            window.queueNetflixUIInstance = ui;
            ui.enhanceLiveAVideo();
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', boot);
    } else {
        boot();
    }
})();
