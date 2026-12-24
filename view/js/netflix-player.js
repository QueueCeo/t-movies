/**
 * Queue Movies — Clean Cinema Video Player Overlay (Vanilla ES6, Zero Frameworks)
 *
 * Features:
 * - Full-screen theater modal (preview) + AVideo player overlay support
 * - Center animated play/pause & seek ripple, ±10s skip buttons, arrow/double-tap seek
 * - Timeline scrub bar with floating timestamp preview
 * - Floating "Skip Intro" button (active during intro window)
 * - "Next Episode" countdown overlay with animated 10s SVG ring + Play Now / Watch Credits
 * - Audio / Subtitle track toggle menu (Agasobanuye vs Original, font size)
 * - Hotkeys: Space (play/pause), M (mute), F (fullscreen), Left/Right (±10s), Esc (close)
 * - Offline-resilient canvas playback fallback if network/video fails (zero uncaught errors)
 * - Strict XSS safety: DOM nodes via document.createElement + .textContent only
 */
(function () {
    'use strict';

    const SVG_NS = 'http://www.w3.org/2000/svg';

    function el(tag, className, attrs) {
        const node = document.createElement(tag);
        if (className) node.className = className;
        if (attrs) {
            Object.keys(attrs).forEach((key) => {
                if (attrs[key] !== undefined && attrs[key] !== null) {
                    node.setAttribute(key, String(attrs[key]));
                }
            });
        }
        return node;
    }

    function sanitizeMediaUrl(raw) {
        if (typeof raw !== 'string') return '';
        const trimmed = raw.trim();
        if (!trimmed) return '';
        if (/^qm-offline:\/\/\d+$/.test(trimmed)) {
            return trimmed;
        }
        if (trimmed.startsWith('/') || trimmed.startsWith('./') || trimmed.startsWith('../')) {
            return trimmed;
        }
        try {
            const parsed = new URL(trimmed, window.location.href);
            if (parsed.protocol === 'https:' || parsed.protocol === 'http:' || parsed.protocol === 'blob:') {
                return parsed.href;
            }
        } catch (_) {
            return '';
        }
        return '';
    }

    function createOfflineVaultHlsLoader(BaseLoader) {
        return class OfflineVaultHlsLoader extends BaseLoader {
            constructor(config) {
                super(config);
                this._aborted = false;
            }

            abort() {
                this._aborted = true;
                if (super.abort) super.abort();
            }

            load(context, config, callbacks) {
                const url = String(context && context.url ? context.url : '');
                if (url.startsWith('qm-offline://')) {
                    const videoId = url.slice('qm-offline://'.length);
                    const now = performance.now();
                    const vault = window.QueueOfflineVault;
                    if (!vault) {
                        callbacks.onError({ code: 500, text: 'Offline vault unavailable' }, context, null);
                        return;
                    }
                    vault.getPlayableEntry(videoId).then((res) => {
                        if (this._aborted) return;
                        if (!res || !res.ok) {
                            callbacks.onError({
                                code: res && res.expired ? 410 : 404,
                                text: (res && res.error) || 'Offline title expired',
                            }, context, null);
                            return;
                        }
                        const data = res.playlistText || '';
                        const stats = {
                            aborted: false,
                            loaded: data.length,
                            total: data.length,
                            retry: 0,
                            chunkCount: 1,
                            bwEstimate: 0,
                            loading: { start: now, first: performance.now(), end: performance.now() },
                            parsing: { start: 0, end: 0 },
                            buffering: { start: 0, first: 0, end: 0 },
                        };
                        callbacks.onSuccess({ url, data }, stats, context, null);
                    }).catch((err) => {
                        if (this._aborted) return;
                        callbacks.onError({ code: 500, text: err ? err.message : 'Offline load error' }, context, null);
                    });
                    return;
                }

                if (url.startsWith('qm-offline-seg://')) {
                    const rest = url.slice('qm-offline-seg://'.length);
                    const parts = rest.split('/');
                    const videoId = decodeURIComponent(parts[0] || '');
                    const segIndex = Number(parts[1] || 0);
                    const now = performance.now();
                    const vault = window.QueueOfflineVault;
                    if (!vault) {
                        callbacks.onError({ code: 500, text: 'Offline vault unavailable' }, context, null);
                        return;
                    }
                    vault.decryptSegment(videoId, segIndex).then((plainBuffer) => {
                        if (this._aborted) return;
                        const byteLen = plainBuffer ? plainBuffer.byteLength : 0;
                        const stats = {
                            aborted: false,
                            loaded: byteLen,
                            total: byteLen,
                            retry: 0,
                            chunkCount: 1,
                            bwEstimate: 0,
                            loading: { start: now, first: performance.now(), end: performance.now() },
                            parsing: { start: 0, end: 0 },
                            buffering: { start: 0, first: 0, end: 0 },
                        };
                        callbacks.onSuccess({ url, data: plainBuffer }, stats, context, null);
                    }).catch((err) => {
                        if (this._aborted) return;
                        callbacks.onError({ code: 410, text: err ? err.message : 'Offline decrypt error' }, context, null);
                    });
                    return;
                }

                super.load(context, config, callbacks);
            }
        };
    }

    function formatTime(totalSeconds) {
        const secs = Math.max(0, Math.floor(Number.isFinite(totalSeconds) ? totalSeconds : 0));
        const h = Math.floor(secs / 3600);
        const m = Math.floor((secs % 3600) / 60);
        const s = secs % 60;
        const pad = (n) => (n < 10 ? '0' + n : String(n));
        return h > 0 ? `${h}:${pad(m)}:${pad(s)}` : `${pad(m)}:${pad(s)}`;
    }

    function trapFocus(container, event) {
        if (event.key !== 'Tab') return;
        const focusables = Array.from(
            container.querySelectorAll('button:not([disabled]), input:not([disabled]), select:not([disabled]), [tabindex]:not([tabindex="-1"])')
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

    class NetflixPlayer {
        constructor() {
            this.isOpen = false;
            this.currentItem = null;
            this.nextEpisode = null;
            this.onNextEpisode = null;
            this.previousFocus = null;

            this.usingSimulated = false;
            this.simPlaying = false;
            this.simCurrent = 0;
            this.simDuration = 120;
            this.simTimer = null;
            this.hlsInstance = null;
            this.activeStreamVideoId = 0;
            this.isOfflinePlayback = false;
            this.lastTokenRefreshAt = 0;
            this.tokenRefreshing = false;
            this.heartbeatTimer = null;
            this.deviceLimitOpen = false;

            this.idleTimer = null;
            this.nextEpTimer = null;
            this.nextEpRemaining = 10;
            this.nextEpDismissed = false;
            this.introStart = 5;
            this.introEnd = 24;

            this.audioMode = 'agasobanuye';
            this.subtitleLang = 'en';
            this.subtitleSize = 'medium';
            this.lastTapTime = 0;

            this._buildDom();
            this._bindEvents();
        }

        _buildDom() {
            this.overlay = el('div', 'nf-player-overlay', {
                role: 'dialog',
                'aria-modal': 'true',
                'aria-label': 'Cinema video player',
                'aria-hidden': 'true',
            });

            this.stage = el('div', 'nf-player');

            // Real HTML5 Video Element
            this.video = el('video', 'nf-player-video', {
                playsinline: '',
                preload: 'metadata',
            });

            // Offline Fallback Cinema Canvas (animated playback if offline/video fails)
            this.canvas = el('canvas', 'nf-player-canvas');
            this.canvas.width = 1280;
            this.canvas.height = 720;
            this.canvas.style.display = 'none';

            // Center Play/Pause/Seek Ripple
            this.ripple = el('div', 'nf-player-ripple', { 'aria-hidden': 'true' });

            // Subtitle Line
            this.subtitleLine = el('div', 'nf-subtitle-line', { 'aria-live': 'polite' });
            this.subtitleLine.style.display = 'none';

            // Top Bar
            this.topbar = el('div', 'nf-player-topbar');
            const leftTop = el('div', 'nf-controls-group');
            this.backBtn = el('button', 'nf-icon-btn', { type: 'button', 'aria-label': 'Close player' });
            this.backBtn.textContent = '←';
            this.titleEl = el('div');
            this.titleMain = el('div');
            this.titleMain.style.fontWeight = '800';
            this.titleMain.style.fontSize = '1.05rem';
            this.titleSub = el('div');
            this.titleSub.style.fontSize = '0.82rem';
            this.titleSub.style.color = '#9CA3AF';
            this.titleEl.appendChild(this.titleMain);
            this.titleEl.appendChild(this.titleSub);
            leftTop.appendChild(this.backBtn);
            leftTop.appendChild(this.titleEl);

            const rightTop = el('div', 'nf-controls-group');
            this.offlineSaveBtn = el('button', 'nf-btn-glass nf-player-offline-btn', {
                type: 'button',
                'aria-label': 'Save title offline',
            });
            this.offlineSaveBtn.textContent = '⬇ Save Offline';
            this.offlineSaveBtn.style.display = 'none';
            this.translatorBadge = el('span', 'nf-badge nf-badge--translator');
            rightTop.appendChild(this.offlineSaveBtn);
            rightTop.appendChild(this.translatorBadge);
            this.topbar.appendChild(leftTop);
            this.topbar.appendChild(rightTop);

            // Simultaneous Device Limit / Offline Expiry Notice Modal
            this.noticeBackdrop = el('div', 'nf-player-notice-backdrop', {
                role: 'alertdialog',
                'aria-modal': 'true',
                'aria-hidden': 'true',
            });
            this.noticeCard = el('div', 'nf-player-notice-card');
            this.noticeTitle = el('h3', 'nf-player-notice-title');
            this.noticeMsg = el('p', 'nf-player-notice-msg');
            this.noticeDevices = el('ul', 'nf-player-notice-devices');
            this.noticeActions = el('div', 'nf-player-notice-actions');
            this.noticeManageLink = el('a', 'nf-btn-glass', { href: '/plugin/CustomPlatform/subscribe.php#devices' });
            this.noticeManageLink.textContent = 'Manage Devices';
            this.noticeUpgradeLink = el('a', 'nf-btn-play', { href: '/plugin/CustomPlatform/subscribe.php' });
            this.noticeUpgradeLink.textContent = 'Upgrade to Monthly (10,000 RWF)';
            this.noticeCloseBtn = el('button', 'nf-btn-glass', { type: 'button' });
            this.noticeCloseBtn.textContent = 'Close';
            this.noticeActions.appendChild(this.noticeUpgradeLink);
            this.noticeActions.appendChild(this.noticeManageLink);
            this.noticeActions.appendChild(this.noticeCloseBtn);
            this.noticeCard.appendChild(this.noticeTitle);
            this.noticeCard.appendChild(this.noticeMsg);
            this.noticeCard.appendChild(this.noticeDevices);
            this.noticeCard.appendChild(this.noticeActions);
            this.noticeBackdrop.appendChild(this.noticeCard);

            // Floating Skip Intro Button
            this.skipIntroBtn = el('button', 'nf-skip-intro', {
                type: 'button',
                'aria-label': 'Skip intro',
            });
            this.skipIntroBtn.textContent = 'Skip Intro ⏭';

            // Next Episode Countdown Card (10s SVG Ring)
            this.nextEpCard = el('div', 'nf-next-ep', { 'aria-label': 'Next episode countdown' });
            const nextHead = el('div', 'nf-next-ep-head');
            this.nextEpThumb = el('img', 'nf-next-ep-thumb', { alt: 'Next episode thumbnail' });
            const nextMeta = el('div');
            this.nextEpEyebrow = el('div');
            this.nextEpEyebrow.style.fontSize = '0.75rem';
            this.nextEpEyebrow.style.fontWeight = '800';
            this.nextEpEyebrow.style.color = 'var(--brand-accent)';
            this.nextEpTitle = el('div');
            this.nextEpTitle.style.fontWeight = '800';
            this.nextEpTitle.style.fontSize = '0.94rem';
            this.nextEpTitle.style.marginTop = '2px';
            nextMeta.appendChild(this.nextEpEyebrow);
            nextMeta.appendChild(this.nextEpTitle);
            nextHead.appendChild(this.nextEpThumb);
            nextHead.appendChild(nextMeta);

            const nextActions = el('div', 'nf-controls-group');
            this.playNextBtn = el('button', 'nf-btn-play', { type: 'button', 'aria-label': 'Play next episode now' });
            this.playNextBtn.style.padding = '8px 14px';
            this.playNextBtn.style.fontSize = '0.84rem';

            // Animated SVG 10s Ring inside Play Now button
            const ringSvg = document.createElementNS(SVG_NS, 'svg');
            ringSvg.setAttribute('width', '20');
            ringSvg.setAttribute('height', '20');
            ringSvg.setAttribute('viewBox', '0 0 24 24');
            ringSvg.setAttribute('aria-hidden', 'true');
            const bgCircle = document.createElementNS(SVG_NS, 'circle');
            bgCircle.setAttribute('cx', '12');
            bgCircle.setAttribute('cy', '12');
            bgCircle.setAttribute('r', '9');
            bgCircle.setAttribute('fill', 'none');
            bgCircle.setAttribute('stroke', 'rgba(11,15,23,0.25)');
            bgCircle.setAttribute('stroke-width', '3');
            this.ringProgress = document.createElementNS(SVG_NS, 'circle');
            this.ringProgress.setAttribute('cx', '12');
            this.ringProgress.setAttribute('cy', '12');
            this.ringProgress.setAttribute('r', '9');
            this.ringProgress.setAttribute('fill', 'none');
            this.ringProgress.setAttribute('stroke', '#0B0F17');
            this.ringProgress.setAttribute('stroke-width', '3');
            this.ringProgress.setAttribute('stroke-dasharray', '56.55');
            this.ringProgress.setAttribute('stroke-dashoffset', '0');
            this.ringProgress.setAttribute('transform', 'rotate(-90 12 12)');
            ringSvg.appendChild(bgCircle);
            ringSvg.appendChild(this.ringProgress);

            this.playNextLabel = el('span', 'nf-tabular');
            this.playNextLabel.textContent = 'Play Now (10s)';
            this.playNextBtn.appendChild(ringSvg);
            this.playNextBtn.appendChild(this.playNextLabel);

            this.watchCreditsBtn = el('button', 'nf-btn-glass', { type: 'button', 'aria-label': 'Watch credits' });
            this.watchCreditsBtn.style.padding = '8px 14px';
            this.watchCreditsBtn.style.fontSize = '0.84rem';
            this.watchCreditsBtn.textContent = 'Watch Credits';

            nextActions.appendChild(this.playNextBtn);
            nextActions.appendChild(this.watchCreditsBtn);
            this.nextEpCard.appendChild(nextHead);
            this.nextEpCard.appendChild(nextActions);

            // Audio & Subtitle Popover
            this.trackPopover = el('div', 'nf-track-popover', { role: 'region', 'aria-label': 'Audio and subtitle settings' });
            const audioTitle = el('div');
            audioTitle.style.fontWeight = '800';
            audioTitle.style.fontSize = '0.82rem';
            audioTitle.style.color = 'var(--brand-accent)';
            audioTitle.textContent = 'AUDIO TRACK';
            this.audioChips = el('div', 'nf-controls-group');
            this.audioAgasBtn = el('button', 'nf-chip is-active', { type: 'button' });
            this.audioAgasBtn.textContent = 'Agasobanuye';
            this.audioOrigBtn = el('button', 'nf-chip', { type: 'button' });
            this.audioOrigBtn.textContent = 'Original';
            this.audioChips.appendChild(this.audioAgasBtn);
            this.audioChips.appendChild(this.audioOrigBtn);

            const subTitle = el('div');
            subTitle.style.fontWeight = '800';
            subTitle.style.fontSize = '0.82rem';
            subTitle.style.color = 'var(--brand-accent)';
            subTitle.textContent = 'SUBTITLES & SIZE';
            this.subChips = el('div', 'nf-controls-group');
            this.subOffBtn = el('button', 'nf-chip', { type: 'button' });
            this.subOffBtn.textContent = 'Off';
            this.subEnBtn = el('button', 'nf-chip is-active', { type: 'button' });
            this.subEnBtn.textContent = 'English';
            this.subRwBtn = el('button', 'nf-chip', { type: 'button' });
            this.subRwBtn.textContent = 'Kinyarwanda';
            this.subChips.appendChild(this.subOffBtn);
            this.subChips.appendChild(this.subEnBtn);
            this.subChips.appendChild(this.subRwBtn);

            this.sizeChips = el('div', 'nf-controls-group');
            ['Small', 'Medium', 'Large'].forEach((label) => {
                const b = el('button', 'nf-chip' + (label === 'Medium' ? ' is-active' : ''), {
                    type: 'button',
                    'data-sub-size': label.toLowerCase(),
                });
                b.textContent = label;
                this.sizeChips.appendChild(b);
            });

            this.trackPopover.appendChild(audioTitle);
            this.trackPopover.appendChild(this.audioChips);
            this.trackPopover.appendChild(subTitle);
            this.trackPopover.appendChild(this.subChips);
            this.trackPopover.appendChild(this.sizeChips);

            // Bottom Controls Bar
            this.controls = el('div', 'nf-player-controls');
            const scrubberWrap = el('div', 'nf-scrubber-wrap');
            this.scrubberTooltip = el('div', 'nf-scrubber-tooltip');
            this.timeCurrent = el('span', 'nf-tabular');
            this.timeCurrent.style.fontSize = '0.82rem';
            this.timeCurrent.textContent = '00:00';
            this.scrubber = el('input', 'nf-scrubber', {
                type: 'range',
                min: '0',
                max: '1000',
                value: '0',
                'aria-label': 'Playback timeline',
            });
            this.timeTotal = el('span', 'nf-tabular');
            this.timeTotal.style.fontSize = '0.82rem';
            this.timeTotal.style.color = '#9CA3AF';
            this.timeTotal.textContent = '00:00';
            scrubberWrap.appendChild(this.scrubberTooltip);
            scrubberWrap.appendChild(this.timeCurrent);
            scrubberWrap.appendChild(this.scrubber);
            scrubberWrap.appendChild(this.timeTotal);

            const controlsRow = el('div', 'nf-controls-row');
            const leftCtrls = el('div', 'nf-controls-group');
            this.playPauseBtn = el('button', 'nf-icon-btn', { type: 'button', 'aria-label': 'Play or pause' });
            this.playPauseBtn.textContent = '⏸';
            this.back10Btn = el('button', 'nf-icon-btn', { type: 'button', 'aria-label': 'Rewind 10 seconds' });
            this.back10Btn.textContent = '↺10';
            this.back10Btn.style.fontSize = '0.72rem';
            this.fwd10Btn = el('button', 'nf-icon-btn', { type: 'button', 'aria-label': 'Forward 10 seconds' });
            this.fwd10Btn.textContent = '10↻';
            this.fwd10Btn.style.fontSize = '0.72rem';
            this.muteBtn = el('button', 'nf-icon-btn', { type: 'button', 'aria-label': 'Toggle mute' });
            this.muteBtn.textContent = '🔊';
            leftCtrls.appendChild(this.playPauseBtn);
            leftCtrls.appendChild(this.back10Btn);
            leftCtrls.appendChild(this.fwd10Btn);
            leftCtrls.appendChild(this.muteBtn);

            const rightCtrls = el('div', 'nf-controls-group');
            this.tracksBtn = el('button', 'nf-btn-glass', { type: 'button', 'aria-label': 'Audio and subtitles' });
            this.tracksBtn.style.padding = '7px 14px';
            this.tracksBtn.style.fontSize = '0.82rem';
            this.tracksBtn.textContent = 'Audio & CC';
            this.fullscreenBtn = el('button', 'nf-icon-btn', { type: 'button', 'aria-label': 'Toggle fullscreen' });
            this.fullscreenBtn.textContent = '⛶';
            rightCtrls.appendChild(this.tracksBtn);
            rightCtrls.appendChild(this.fullscreenBtn);

            controlsRow.appendChild(leftCtrls);
            controlsRow.appendChild(rightCtrls);

            this.controls.appendChild(scrubberWrap);
            this.controls.appendChild(controlsRow);

            this.stage.appendChild(this.video);
            this.stage.appendChild(this.canvas);
            this.stage.appendChild(this.subtitleLine);
            this.stage.appendChild(this.ripple);
            this.stage.appendChild(this.topbar);
            this.stage.appendChild(this.skipIntroBtn);
            this.stage.appendChild(this.nextEpCard);
            this.stage.appendChild(this.trackPopover);
            this.stage.appendChild(this.controls);
            this.stage.appendChild(this.noticeBackdrop);

            this.overlay.appendChild(this.stage);
            document.body.appendChild(this.overlay);
        }

        _bindEvents() {
            this.backBtn.addEventListener('click', () => this.close());
            this.noticeCloseBtn.addEventListener('click', () => this.close());
            this.offlineSaveBtn.addEventListener('click', () => {
                if (this.currentItem && window.queueNetflixUIInstance && typeof window.queueNetflixUIInstance.startOfflineDownload === 'function') {
                    window.queueNetflixUIInstance.startOfflineDownload(this.currentItem, (pct, phase) => {
                        if (pct >= 100) {
                            this.offlineSaveBtn.textContent = '✓ Saved Offline';
                            this.offlineSaveBtn.disabled = true;
                        } else if (pct > 0) {
                            this.offlineSaveBtn.textContent = `⬇ ${pct}%`;
                        } else if (phase) {
                            this.offlineSaveBtn.textContent = '⬇ Save Offline';
                            this.offlineSaveBtn.disabled = false;
                        }
                    });
                }
            });
            window.addEventListener('pagehide', () => this._sendStopBeacon());
            this.playPauseBtn.addEventListener('click', () => this.togglePlay());
            this.back10Btn.addEventListener('click', () => this.seekBy(-10));
            this.fwd10Btn.addEventListener('click', () => this.seekBy(10));
            this.muteBtn.addEventListener('click', () => this.toggleMute());
            this.fullscreenBtn.addEventListener('click', () => this.toggleFullscreen());
            this.tracksBtn.addEventListener('click', () => {
                this.trackPopover.classList.toggle('is-open');
                this._resetIdle();
            });

            this.skipIntroBtn.addEventListener('click', () => {
                this.seekTo(this.introEnd + 1);
                this._showRipple('⏭');
            });

            this.playNextBtn.addEventListener('click', () => this._triggerNextEpisode());
            this.watchCreditsBtn.addEventListener('click', () => {
                this.nextEpDismissed = true;
                this._stopNextEpCountdown();
            });

            // Audio & Subtitle toggles
            this.audioAgasBtn.addEventListener('click', () => {
                this.audioMode = 'agasobanuye';
                this.audioAgasBtn.classList.add('is-active');
                this.audioOrigBtn.classList.remove('is-active');
                this._renderSubtitleLine();
            });
            this.audioOrigBtn.addEventListener('click', () => {
                this.audioMode = 'original';
                this.audioOrigBtn.classList.add('is-active');
                this.audioAgasBtn.classList.remove('is-active');
                this._renderSubtitleLine();
            });
            [
                [this.subOffBtn, 'off'],
                [this.subEnBtn, 'en'],
                [this.subRwBtn, 'rw'],
            ].forEach(([btn, lang]) => {
                btn.addEventListener('click', () => {
                    this.subtitleLang = lang;
                    [this.subOffBtn, this.subEnBtn, this.subRwBtn].forEach((b) => b.classList.remove('is-active'));
                    btn.classList.add('is-active');
                    this._renderSubtitleLine();
                });
            });
            this.sizeChips.addEventListener('click', (e) => {
                const btn = e.target.closest('[data-sub-size]');
                if (!btn) return;
                this.subtitleSize = btn.getAttribute('data-sub-size') || 'medium';
                this.sizeChips.querySelectorAll('.nf-chip').forEach((c) => c.classList.remove('is-active'));
                btn.classList.add('is-active');
                this._renderSubtitleLine();
            });

            // Scrubber interaction + floating timestamp tooltip
            this.scrubber.addEventListener('input', () => {
                const dur = this._getDuration();
                const target = (Number(this.scrubber.value) / 1000) * dur;
                this.seekTo(target);
            });
            this.scrubber.addEventListener('mousemove', (e) => {
                const rect = this.scrubber.getBoundingClientRect();
                const ratio = Math.max(0, Math.min(1, (e.clientX - rect.left) / Math.max(1, rect.width)));
                const dur = this._getDuration();
                this.scrubberTooltip.textContent = formatTime(ratio * dur);
                this.scrubberTooltip.style.left = `${rect.left - this.scrubber.parentElement.getBoundingClientRect().left + ratio * rect.width}px`;
                this.scrubberTooltip.classList.add('is-visible');
            });
            this.scrubber.addEventListener('mouseleave', () => {
                this.scrubberTooltip.classList.remove('is-visible');
            });

            // Video surface click / double-tap left-right seek
            const handleSurfaceTap = (e) => {
                if (e.target !== this.video && e.target !== this.canvas) return;
                this.trackPopover.classList.remove('is-open');
                const now = Date.now();
                const rect = this.stage.getBoundingClientRect();
                const xRatio = (e.clientX - rect.left) / Math.max(1, rect.width);
                if (now - this.lastTapTime < 280) {
                    if (xRatio < 0.35) this.seekBy(-10);
                    else if (xRatio > 0.65) this.seekBy(10);
                    else this.togglePlay();
                    this.lastTapTime = 0;
                } else {
                    this.lastTapTime = now;
                    this.togglePlay();
                }
                this._resetIdle();
            };
            this.video.addEventListener('click', handleSurfaceTap);
            this.canvas.addEventListener('click', handleSurfaceTap);

            this.stage.addEventListener('mousemove', () => this._resetIdle());

            // HTML5 Video lifecycle + graceful offline fallback
            this.video.addEventListener('timeupdate', () => this._onTimeTick());
            this.video.addEventListener('play', () => {
                this.playPauseBtn.textContent = '⏸';
                this._resetIdle();
            });
            this.video.addEventListener('pause', () => {
                this.playPauseBtn.textContent = '▶';
                this.stage.classList.remove('is-idle');
            });
            this.video.addEventListener('ended', () => {
                if (this.nextEpisode && !this.nextEpDismissed) {
                    this._startNextEpCountdown();
                }
            });
            this.video.addEventListener('error', () => {
                if (this.isOpen && !this.usingSimulated) {
                    this._activateSimulatedFallback();
                }
            });

            // Keyboard hotkeys + Focus Trap (capture phase so Esc never triggers legacy handlers)
            document.addEventListener('keydown', (e) => {
                if (!this.isOpen) return;
                if (e.key === 'Escape') {
                    e.preventDefault();
                    e.stopImmediatePropagation();
                    this.close();
                    return;
                }
                trapFocus(this.overlay, e);
                if (e.target && (e.target.tagName === 'INPUT' || e.target.tagName === 'SELECT')) {
                    if (e.key === 'ArrowLeft' || e.key === 'ArrowRight') return;
                }
                if (e.code === 'Space' || e.key === 'k') {
                    e.preventDefault();
                    this.togglePlay();
                } else if (e.key === 'm' || e.key === 'M') {
                    e.preventDefault();
                    this.toggleMute();
                } else if (e.key === 'f' || e.key === 'F') {
                    e.preventDefault();
                    this.toggleFullscreen();
                } else if (e.key === 'ArrowLeft') {
                    e.preventDefault();
                    this.seekBy(-10);
                } else if (e.key === 'ArrowRight') {
                    e.preventDefault();
                    this.seekBy(10);
                }
            });
        }

        open(item, options) {
            const opts = options || {};
            this.previousFocus = document.activeElement;
            this.currentItem = item || {};
            this.activeStreamVideoId = Number(opts.episodeVideoId || this.currentItem.videos_id || this.currentItem.id || 0) || 0;
            this.isOfflinePlayback = Boolean(opts.offline) || /^qm-offline:\/\//.test(String(opts.streamUrl || item.videoUrl || ''));
            this.lastTokenRefreshAt = 0;
            this.tokenRefreshing = false;
            this._hidePlayerNotice();
            this._stopStreamHeartbeat(false);
            this.nextEpisode = opts.nextEpisode || null;
            this.onNextEpisode = typeof opts.onNextEpisode === 'function' ? opts.onNextEpisode : null;
            this.introStart = Number.isFinite(item.introStart) ? item.introStart : 5;
            this.introEnd = Number.isFinite(item.introEnd) ? item.introEnd : 24;
            this.nextEpDismissed = false;
            this._stopNextEpCountdown();
            this._stopSimulated();
            this.trackPopover.classList.remove('is-open');

            this.titleMain.textContent = item.title || 'Now Playing';
            this.titleSub.textContent = this.isOfflinePlayback
                ? 'Offline Vault • AES-256 Encrypted'
                : (opts.episodeLabel || (item.year ? `${item.year} • ${item.duration || 'HD'}` : 'HD Cinema'));
            if (item.translator) {
                this.translatorBadge.textContent = `Translator: ${item.translator}`;
                this.translatorBadge.style.display = 'inline-flex';
                this.audioAgasBtn.textContent = `Agasobanuye (${item.translator})`;
            } else {
                this.translatorBadge.style.display = 'none';
                this.audioAgasBtn.textContent = 'Agasobanuye';
            }

            // Show Save Offline button in player topbar for online eligible streams
            const cfg = window.CUSTOM_PLATFORM_FRONTEND || {};
            const uiInst = window.queueNetflixUIInstance;
            const canSaveOffline = Boolean(
                !this.isOfflinePlayback &&
                window.QueueOfflineVault &&
                window.QueueOfflineVault.isSupported() &&
                uiInst &&
                !uiInst.isStandalone &&
                (uiInst.config.isLoggedIn || cfg.isLoggedIn) &&
                this.activeStreamVideoId > 0 &&
                (item.accessTier === 'free' || item.canPlayNow !== false)
            );
            this.offlineSaveBtn.style.display = canSaveOffline ? 'inline-flex' : 'none';
            this.offlineSaveBtn.disabled = false;
            this.offlineSaveBtn.textContent = '⬇ Save Offline';
            if (canSaveOffline && window.QueueOfflineVault) {
                window.QueueOfflineVault.getItem(this.activeStreamVideoId).then((saved) => {
                    if (saved && this.isOpen && this.activeStreamVideoId === Number(saved.videoId)) {
                        this.offlineSaveBtn.textContent = '✓ Saved Offline';
                        this.offlineSaveBtn.disabled = true;
                    }
                }).catch(() => {});
            }

            if (this.nextEpisode) {
                this.nextEpEyebrow.textContent = 'NEXT EPISODE';
                this.nextEpTitle.textContent = this.nextEpisode.title || 'Next Episode';
                const safeThumb = sanitizeMediaUrl(this.nextEpisode.thumb || item.backdrop || '');
                if (safeThumb) this.nextEpThumb.src = safeThumb;
            }

            const streamUrl = sanitizeMediaUrl(opts.streamUrl || item.videoUrl || '');
            this.isOpen = true;
            document.body.classList.add('nf-modal-open');
            this.overlay.classList.add('is-open');
            this.overlay.setAttribute('aria-hidden', 'false');

            if (this.isOfflinePlayback && streamUrl && typeof window.Hls === 'function' && window.Hls.isSupported()) {
                this._destroyHls();
                this.usingSimulated = false;
                this.canvas.style.display = 'none';
                this.video.style.display = 'block';
                this.video.muted = false;
                this.muteBtn.textContent = '🔊';
                const startPlay = () => {
                    const playPromise = this.video.play();
                    if (playPromise && typeof playPromise.catch === 'function') {
                        playPromise.catch(() => {
                            this.video.muted = true;
                            this.muteBtn.textContent = '🔇';
                            this.video.play().catch(() => {});
                        });
                    }
                };
                this._attachOfflineHlsStream(streamUrl, Number.isFinite(opts.startSeconds) ? opts.startSeconds : 0, startPlay);
            } else if (streamUrl && navigator.onLine !== false) {
                this._destroyHls();
                this.usingSimulated = false;
                this.canvas.style.display = 'none';
                this.video.style.display = 'block';
                this.video.muted = false;
                this.muteBtn.textContent = '🔊';
                const startAt = Number.isFinite(opts.startSeconds) ? opts.startSeconds : 0;
                const onLoaded = () => {
                    this.video.removeEventListener('loadedmetadata', onLoaded);
                    if (startAt > 0 && startAt < (this.video.duration || 9999)) {
                        this.video.currentTime = startAt;
                    }
                    this._onTimeTick();
                };
                this.video.addEventListener('loadedmetadata', onLoaded);

                const startPlay = () => {
                    const playPromise = this.video.play();
                    if (playPromise && typeof playPromise.catch === 'function') {
                        playPromise.catch(() => {
                            this.video.muted = true;
                            this.muteBtn.textContent = '🔇';
                            this.video.play().catch(() => this._activateSimulatedFallback());
                        });
                    }
                };

                const isHls = /(\.m3u8(\b|[?&]|$)|\/plugin\/CustomPlatform\/stream\.php\b)/i.test(streamUrl);
                if (isHls && typeof window.Hls === 'function' && window.Hls.isSupported()) {
                    this._attachHlsStream(streamUrl, startAt, startPlay);
                } else {
                    this.video.src = streamUrl;
                    startPlay();
                }
                this._startStreamHeartbeat();
            } else {
                this._activateSimulatedFallback(Number.isFinite(opts.startSeconds) ? opts.startSeconds : 4);
            }

            this._renderSubtitleLine();
            this._resetIdle();
            this.backBtn.focus();
        }

        _attachOfflineHlsStream(offlineUrl, startAt, startPlay) {
            this._destroyHls();
            const BaseLoader = window.Hls.DefaultConfig.loader;
            const hls = new window.Hls({
                enableWorker: false,
                loader: createOfflineVaultHlsLoader(BaseLoader),
            });
            this.hlsInstance = hls;
            hls.on(window.Hls.Events.MANIFEST_PARSED, () => {
                if (startAt > 0 && Number.isFinite(startAt)) {
                    try {
                        this.video.currentTime = startAt;
                    } catch (_) {
                        // ignore
                    }
                }
                startPlay();
            });
            hls.on(window.Hls.Events.ERROR, (_ev, data) => {
                if (!data || !this.isOpen) return;
                const code = Number(data.response && data.response.code ? data.response.code : 0);
                if (code === 410 || data.fatal) {
                    this._destroyHls();
                    this.video.pause();
                    this._showOfflineExpiredNotice((data.response && data.response.text) || 'This offline download has expired. Reconnect to renew.');
                }
            });
            hls.loadSource(offlineUrl);
            hls.attachMedia(this.video);
        }

        _attachHlsStream(streamUrl, startAt, startPlay) {
            this._destroyHls();
            const hls = new window.Hls({
                enableWorker: true,
                xhrSetup: (xhr) => {
                    xhr.withCredentials = true;
                },
            });
            this.hlsInstance = hls;
            hls.on(window.Hls.Events.MANIFEST_PARSED, () => {
                if (startAt > 0 && Number.isFinite(startAt)) {
                    try {
                        this.video.currentTime = startAt;
                    } catch (_) {
                        // seek applied on loadedmetadata if not yet ready
                    }
                }
                startPlay();
            });
            hls.on(window.Hls.Events.ERROR, (_ev, data) => {
                if (!data || !this.isOpen || this.usingSimulated) return;
                const httpCode = Number(data.response && data.response.code ? data.response.code : 0);
                // Simultaneous device limit reached (HTTP 429)
                if (httpCode === 429) {
                    let parsed = null;
                    try {
                        const rawText = data.networkDetails && data.networkDetails.responseText
                            ? data.networkDetails.responseText
                            : (data.response && data.response.data ? String(data.response.data) : '');
                        if (rawText) parsed = JSON.parse(rawText);
                    } catch (_) {
                        parsed = null;
                    }
                    this._showDeviceLimitNotice(parsed || {});
                    return;
                }
                // Seamless recovery on mid-playback IP change (e.g. Wi-Fi <-> 4G) or token expiry (HTTP 403)
                if (httpCode === 403 && this._canRefreshSignedStream()) {
                    const resumeAt = Number.isFinite(this.video.currentTime) && this.video.currentTime > 0
                        ? this.video.currentTime
                        : startAt;
                    this._refreshSignedStreamAndResume(resumeAt, startPlay);
                    return;
                }
                if (data.fatal) {
                    this._destroyHls();
                    this._activateSimulatedFallback(startAt);
                }
            });
            hls.loadSource(streamUrl);
            hls.attachMedia(this.video);
        }

        _startStreamHeartbeat() {
            this._stopStreamHeartbeat(false);
            if (this.isOfflinePlayback || this.activeStreamVideoId <= 0) return;
            const cfg = window.CUSTOM_PLATFORM_FRONTEND || {};
            const uiInst = window.queueNetflixUIInstance;
            const endpoint = sanitizeMediaUrl(cfg.heartbeatEndpoint || (uiInst && uiInst.config && uiInst.config.heartbeatEndpoint) || '');
            const isLoggedIn = Boolean((uiInst && uiInst.config && uiInst.config.isLoggedIn) || cfg.isLoggedIn);
            if (!endpoint || !isLoggedIn) return;

            const ping = () => {
                if (!this.isOpen || this.isOfflinePlayback || this.deviceLimitOpen) return;
                const body = new URLSearchParams();
                body.set('videos_id', String(this.activeStreamVideoId));
                if (uiInst && uiInst.config && uiInst.config.deviceId) {
                    body.set('device_id', String(uiInst.config.deviceId));
                }
                fetch(endpoint, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                    body: body.toString(),
                })
                    .then((res) => res.json().catch(() => null).then((data) => ({ status: res.status, data })))
                    .then(({ status, data }) => {
                        if (!this.isOpen) return;
                        if (status === 429 || (data && data.code === 'DEVICE_LIMIT_REACHED')) {
                            this._showDeviceLimitNotice(data || {});
                        }
                    })
                    .catch(() => {
                        // Tolerate brief mobile Wi-Fi <-> 4G handoff hiccups
                    });
            };

            ping();
            this.heartbeatTimer = setInterval(ping, 30000);
        }

        _stopStreamHeartbeat(sendStop) {
            if (this.heartbeatTimer) {
                clearInterval(this.heartbeatTimer);
                this.heartbeatTimer = null;
            }
            if (sendStop && !this.isOfflinePlayback && this.activeStreamVideoId > 0) {
                this._sendStopBeacon();
            }
        }

        _sendStopBeacon() {
            if (!this.isOpen || this.isOfflinePlayback || this.activeStreamVideoId <= 0) return;
            const cfg = window.CUSTOM_PLATFORM_FRONTEND || {};
            const uiInst = window.queueNetflixUIInstance;
            const endpoint = sanitizeMediaUrl(cfg.heartbeatEndpoint || (uiInst && uiInst.config && uiInst.config.heartbeatEndpoint) || '');
            const isLoggedIn = Boolean((uiInst && uiInst.config && uiInst.config.isLoggedIn) || cfg.isLoggedIn);
            if (!endpoint || !isLoggedIn) return;

            const body = new URLSearchParams();
            body.set('action', 'stop');
            body.set('videos_id', String(this.activeStreamVideoId));
            if (uiInst && uiInst.config && uiInst.config.deviceId) {
                body.set('device_id', String(uiInst.config.deviceId));
            }
            if (navigator.sendBeacon) {
                try {
                    navigator.sendBeacon(endpoint, new Blob([body.toString()], { type: 'application/x-www-form-urlencoded' }));
                    return;
                } catch (_) {
                    // fall back to keepalive fetch
                }
            }
            fetch(endpoint, {
                method: 'POST',
                credentials: 'same-origin',
                keepalive: true,
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: body.toString(),
            }).catch(() => {});
        }

        _showDeviceLimitNotice(payload) {
            this.deviceLimitOpen = true;
            this._stopStreamHeartbeat(false);
            this._destroyHls();
            this.video.pause();
            const maxDevices = Number(payload.max_devices || 1);
            const activeCount = Number(payload.active_count || maxDevices);
            const subUrl = sanitizeMediaUrl(payload.subscribe_url || '/plugin/CustomPlatform/subscribe.php') || '/plugin/CustomPlatform/subscribe.php';
            const manageUrl = sanitizeMediaUrl(payload.manage_devices_url || `${subUrl}#devices`) || '/plugin/CustomPlatform/subscribe.php#devices';

            this.noticeTitle.textContent = 'Device Limit Reached';
            this.noticeMsg.textContent = `You're watching on the maximum number of devices for your plan (${activeCount}/${maxDevices}). Stop another stream, disconnect a device in Account, or upgrade to Monthly (10,000 RWF) for 2 devices at once.`;
            this.noticeManageLink.href = manageUrl;
            this.noticeManageLink.style.display = 'inline-flex';
            this.noticeUpgradeLink.href = subUrl;
            this.noticeUpgradeLink.style.display = 'inline-flex';

            while (this.noticeDevices.firstChild) {
                this.noticeDevices.removeChild(this.noticeDevices.firstChild);
            }
            const activeDevices = Array.isArray(payload.active_devices) ? payload.active_devices : [];
            if (activeDevices.length > 0) {
                this.noticeDevices.style.display = 'block';
                activeDevices.forEach((dev) => {
                    const li = el('li');
                    const label = typeof dev === 'string' ? dev : (dev && dev.device_label ? dev.device_label : 'Browser');
                    li.textContent = `Active: ${label}`;
                    this.noticeDevices.appendChild(li);
                });
            } else {
                this.noticeDevices.style.display = 'none';
            }

            this.noticeBackdrop.classList.add('is-open');
            this.noticeBackdrop.setAttribute('aria-hidden', 'false');
            this.noticeCloseBtn.focus();
        }

        _showOfflineExpiredNotice(message) {
            this.deviceLimitOpen = true;
            this.noticeTitle.textContent = 'Offline Download Expired';
            this.noticeMsg.textContent = message || 'Your offline download has expired. Reconnect to the internet to renew.';
            this.noticeDevices.style.display = 'none';
            this.noticeManageLink.style.display = 'none';
            this.noticeUpgradeLink.style.display = 'none';
            this.noticeBackdrop.classList.add('is-open');
            this.noticeBackdrop.setAttribute('aria-hidden', 'false');
            this.noticeCloseBtn.focus();
        }

        _hidePlayerNotice() {
            this.deviceLimitOpen = false;
            if (this.noticeBackdrop) {
                this.noticeBackdrop.classList.remove('is-open');
                this.noticeBackdrop.setAttribute('aria-hidden', 'true');
            }
        }

        _canRefreshSignedStream() {
            const cfg = window.CUSTOM_PLATFORM_FRONTEND || {};
            if (!cfg.metaEndpoint || this.activeStreamVideoId <= 0 || this.tokenRefreshing) {
                return false;
            }
            return (Date.now() - this.lastTokenRefreshAt) >= 15000;
        }

        _refreshSignedStreamAndResume(resumeAt, startPlay) {
            const cfg = window.CUSTOM_PLATFORM_FRONTEND || {};
            const metaEndpoint = sanitizeMediaUrl(cfg.metaEndpoint || '');
            if (!metaEndpoint || this.activeStreamVideoId <= 0) return;

            this.tokenRefreshing = true;
            this.lastTokenRefreshAt = Date.now();
            const sep = metaEndpoint.includes('?') ? '&' : '?';
            fetch(`${metaEndpoint}${sep}videos_id=${encodeURIComponent(String(this.activeStreamVideoId))}`, {
                credentials: 'same-origin',
            })
                .then((res) => (res.ok ? res.json() : null))
                .then((payload) => {
                    this.tokenRefreshing = false;
                    if (!this.isOpen) return;
                    const freshUrl = payload && payload.ok && payload.video && payload.video.canPlayNow
                        ? sanitizeMediaUrl(payload.video.videoUrl || '')
                        : '';
                    if (freshUrl) {
                        this._attachHlsStream(freshUrl, resumeAt, startPlay);
                        return;
                    }
                    // Session expired or subscription revoked: stop playback cleanly instead of looping
                    this.close();
                })
                .catch(() => {
                    this.tokenRefreshing = false;
                    if (this.isOpen && !this.usingSimulated) {
                        this._destroyHls();
                        this._activateSimulatedFallback(resumeAt);
                    }
                });
        }

        _destroyHls() {
            if (this.hlsInstance) {
                try {
                    this.hlsInstance.destroy();
                } catch (_) {
                    // ignore teardown errors
                }
                this.hlsInstance = null;
            }
        }

        close() {
            if (!this.isOpen) return;
            this._stopStreamHeartbeat(true);
            this._hidePlayerNotice();
            this.isOpen = false;
            this.isOfflinePlayback = false;
            this._stopNextEpCountdown();
            this._stopSimulated();
            this._destroyHls();
            clearTimeout(this.idleTimer);
            this.video.pause();
            this.video.removeAttribute('src');
            this.video.load();
            if (document.fullscreenElement) {
                document.exitFullscreen().catch(() => {});
            }
            this.overlay.classList.remove('is-open');
            this.overlay.setAttribute('aria-hidden', 'true');
            document.body.classList.remove('nf-modal-open');
            if (this.previousFocus && typeof this.previousFocus.focus === 'function') {
                this.previousFocus.focus();
            }
        }

        _activateSimulatedFallback(startSec) {
            this.usingSimulated = true;
            this.video.pause();
            this.video.style.display = 'none';
            this.canvas.style.display = 'block';
            this.simDuration = 95;
            this.simCurrent = Number.isFinite(startSec) ? startSec : 4;
            this.simPlaying = true;
            this.playPauseBtn.textContent = '⏸';
            this._drawSimFrame();
            this.simTimer = setInterval(() => {
                if (!this.simPlaying) return;
                this.simCurrent = Math.min(this.simDuration, this.simCurrent + 0.5);
                this._drawSimFrame();
                this._onTimeTick();
                if (this.simCurrent >= this.simDuration) {
                    this.simPlaying = false;
                    this.playPauseBtn.textContent = '▶';
                }
            }, 500);
        }

        _stopSimulated() {
            if (this.simTimer) {
                clearInterval(this.simTimer);
                this.simTimer = null;
            }
            this.usingSimulated = false;
            this.simPlaying = false;
        }

        _drawSimFrame() {
            const ctx = this.canvas.getContext('2d');
            if (!ctx) return;
            const w = this.canvas.width;
            const h = this.canvas.height;
            const grad = ctx.createLinearGradient(0, 0, w, h);
            grad.addColorStop(0, '#0B0F17');
            grad.addColorStop(0.55, '#1D2536');
            grad.addColorStop(1, '#3B1218');
            ctx.fillStyle = grad;
            ctx.fillRect(0, 0, w, h);

            // Subtle cinema grain bars & playback indicator
            ctx.fillStyle = 'rgba(255,255,255,0.06)';
            const pulse = 180 + Math.sin(this.simCurrent * 1.4) * 40;
            ctx.beginPath();
            ctx.arc(w * 0.5, h * 0.48, pulse, 0, Math.PI * 2);
            ctx.fill();

            ctx.fillStyle = '#F5F7FA';
            ctx.font = '800 44px Inter, system-ui, sans-serif';
            ctx.textAlign = 'center';
            ctx.fillText(this.currentItem?.title || 'Queue Movies Cinema', w / 2, h * 0.45);

            ctx.fillStyle = '#54D2F2';
            ctx.font = '600 22px Inter, system-ui, sans-serif';
            ctx.fillText(
                `Offline Cinema Preview • ${formatTime(this.simCurrent)} / ${formatTime(this.simDuration)}`,
                w / 2,
                h * 0.52
            );
        }

        _getCurrentTime() {
            return this.usingSimulated ? this.simCurrent : (this.video.currentTime || 0);
        }

        _getDuration() {
            return this.usingSimulated ? this.simDuration : (Number.isFinite(this.video.duration) && this.video.duration > 0 ? this.video.duration : 100);
        }

        togglePlay() {
            if (this.usingSimulated) {
                this.simPlaying = !this.simPlaying;
                this.playPauseBtn.textContent = this.simPlaying ? '⏸' : '▶';
                this._showRipple(this.simPlaying ? '▶' : '⏸');
                return;
            }
            if (this.video.paused) {
                this.video.play().catch(() => {});
                this._showRipple('▶');
            } else {
                this.video.pause();
                this._showRipple('⏸');
            }
        }

        seekBy(deltaSeconds) {
            const target = Math.max(0, Math.min(this._getDuration(), this._getCurrentTime() + deltaSeconds));
            this.seekTo(target);
            this._showRipple(deltaSeconds > 0 ? '+10s' : '-10s');
        }

        seekTo(seconds) {
            if (this.usingSimulated) {
                this.simCurrent = Math.max(0, Math.min(this.simDuration, seconds));
                this._drawSimFrame();
            } else {
                this.video.currentTime = Math.max(0, Math.min(this._getDuration(), seconds));
            }
            this._onTimeTick();
        }

        toggleMute() {
            if (this.usingSimulated) {
                const muted = this.muteBtn.textContent === '🔊';
                this.muteBtn.textContent = muted ? '🔇' : '🔊';
                this._showRipple(muted ? '🔇' : '🔊');
                return;
            }
            this.video.muted = !this.video.muted;
            this.muteBtn.textContent = this.video.muted ? '🔇' : '🔊';
            this._showRipple(this.video.muted ? '🔇' : '🔊');
        }

        toggleFullscreen() {
            if (!document.fullscreenElement && this.stage.requestFullscreen) {
                this.stage.requestFullscreen().catch(() => {});
            } else if (document.fullscreenElement && document.exitFullscreen) {
                document.exitFullscreen().catch(() => {});
            }
        }

        _showRipple(symbol) {
            this.ripple.textContent = symbol;
            this.ripple.classList.remove('is-burst');
            void this.ripple.offsetWidth;
            this.ripple.classList.add('is-burst');
        }

        _onTimeTick() {
            const cur = this._getCurrentTime();
            const dur = this._getDuration();
            this.timeCurrent.textContent = formatTime(cur);
            this.timeTotal.textContent = formatTime(dur);
            if (dur > 0) {
                this.scrubber.value = String(Math.round((cur / dur) * 1000));
            }

            // Show floating Skip Intro button strictly during intro range
            const inIntro = cur >= this.introStart && cur <= this.introEnd;
            this.skipIntroBtn.classList.toggle('is-visible', inIntro);

            // Show Next Episode countdown in final 15s when a next episode exists
            if (this.nextEpisode && !this.nextEpDismissed && dur > 25 && dur - cur <= 15) {
                if (!this.nextEpTimer) {
                    this._startNextEpCountdown();
                }
            } else if (this.nextEpTimer && dur - cur > 16) {
                this._stopNextEpCountdown();
            }

            this._renderSubtitleLine();
        }

        _renderSubtitleLine() {
            if (this.subtitleLang === 'off') {
                this.subtitleLine.style.display = 'none';
                return;
            }
            const fontSizes = { small: '0.9rem', medium: '1.15rem', large: '1.45rem' };
            this.subtitleLine.style.fontSize = fontSizes[this.subtitleSize] || '1.15rem';
            this.subtitleLine.style.display = 'block';
            const narrator = this.currentItem?.translator || 'Narrator';
            if (this.subtitleLang === 'rw') {
                this.subtitleLine.textContent = this.audioMode === 'agasobanuye'
                    ? `[${narrator}] Turakomeje inkuru — ntucikwe n'iki gice!`
                    : 'Amagambo mu Kinyarwanda (Original Audio)';
            } else {
                this.subtitleLine.textContent = this.audioMode === 'agasobanuye'
                    ? `[${narrator} — Agasobanuye] The mission moves into its final phase.`
                    : 'Original Soundtrack — English Closed Captions';
            }
        }

        _startNextEpCountdown() {
            this.nextEpRemaining = 10;
            this.nextEpCard.classList.add('is-visible');
            this._updateNextRing();
            this.nextEpTimer = setInterval(() => {
                this.nextEpRemaining -= 1;
                this._updateNextRing();
                if (this.nextEpRemaining <= 0) {
                    this._triggerNextEpisode();
                }
            }, 1000);
        }

        _updateNextRing() {
            const circumference = 56.55;
            const offset = circumference * (1 - Math.max(0, this.nextEpRemaining) / 10);
            this.ringProgress.setAttribute('stroke-dashoffset', offset.toFixed(2));
            this.playNextLabel.textContent = `Play Now (${Math.max(0, this.nextEpRemaining)}s)`;
        }

        _stopNextEpCountdown() {
            if (this.nextEpTimer) {
                clearInterval(this.nextEpTimer);
                this.nextEpTimer = null;
            }
            this.nextEpCard.classList.remove('is-visible');
        }

        _triggerNextEpisode() {
            const next = this.nextEpisode;
            const cb = this.onNextEpisode;
            this._stopNextEpCountdown();
            if (next && cb) {
                cb(next);
            } else if (next) {
                this.open(Object.assign({}, this.currentItem, {
                    title: next.title || this.currentItem.title,
                    videoUrl: next.videoUrl || this.currentItem.videoUrl,
                }));
            }
        }

        _resetIdle() {
            this.stage.classList.remove('is-idle');
            clearTimeout(this.idleTimer);
            this.idleTimer = setTimeout(() => {
                const playing = this.usingSimulated ? this.simPlaying : !this.video.paused;
                if (this.isOpen && playing && !this.trackPopover.classList.contains('is-open')) {
                    this.stage.classList.add('is-idle');
                }
            }, 3500);
        }
    }

    window.NetflixPlayer = NetflixPlayer;
    window.QueueCinemaPlayer = null;

    function ensurePlayer() {
        if (!window.QueueCinemaPlayer) {
            window.QueueCinemaPlayer = new NetflixPlayer();
        }
        return window.QueueCinemaPlayer;
    }

    window.openQueueCinemaPlayer = function (item, options) {
        return ensurePlayer().open(item, options);
    };
})();
