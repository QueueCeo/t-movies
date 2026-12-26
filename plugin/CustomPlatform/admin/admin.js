/**
 * Queue Movies Branded Admin Console — Vanilla ES6 Client
 *
 * Security Guardrails:
 * - Zero raw HTML string injection (strict document.createElement + .textContent only)
 * - Strict URL validation on all href/src attributes
 * - Sends CSRF globalToken on every POST state-changing action
 */
(function () {
    'use strict';

    const BOOT = window.QM_ADMIN_BOOT || {};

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
        while (node && node.firstChild) node.removeChild(node.firstChild);
    }

    function safeUrl(raw) {
        if (typeof raw !== 'string') return '';
        const t = raw.trim();
        if (!t) return '';
        if (t.startsWith('/') || t.startsWith('./') || t.startsWith('../')) return t;
        try {
            const p = new URL(t, window.location.href);
            if (p.protocol === 'https:' || p.protocol === 'http:') return p.href;
        } catch (_) {
            return '';
        }
        return '';
    }

    class QueueAdminApp {
        constructor(root) {
            this.root = root;
            this.activeTab = 'overview';
            this.overview = null;
            this.videos = [];
            this.users = [];
            this.payments = [];
            this.videoFilters = { q: '', category_id: '0', sample: 'all' };
            this.userQuery = '';
            this.toastTimer = null;

            this._buildShell();
            this._buildModal();
            this._buildToast();
            this.loadAll();
        }

        showToast(msg) {
            this.toast.textContent = msg;
            this.toast.classList.add('is-visible');
            clearTimeout(this.toastTimer);
            this.toastTimer = setTimeout(() => this.toast.classList.remove('is-visible'), 3000);
        }

        async apiGet(action, params) {
            const url = new URL(BOOT.apiUrl, window.location.href);
            url.searchParams.set('action', action);
            if (params) {
                Object.keys(params).forEach((k) => {
                    if (params[k] !== undefined && params[k] !== null && params[k] !== '') {
                        url.searchParams.set(k, String(params[k]));
                    }
                });
            }
            const res = await fetch(url.toString(), { credentials: 'same-origin' });
            const data = await res.json();
            if (!res.ok || data.error) {
                throw new Error(data.msg || `Request failed (${res.status})`);
            }
            return data;
        }

        async apiPost(action, fields) {
            const form = new FormData();
            form.set('action', action);
            form.set('globalToken', BOOT.csrfToken || '');
            if (fields) {
                Object.keys(fields).forEach((k) => {
                    if (fields[k] !== undefined && fields[k] !== null) {
                        form.set(k, fields[k]);
                    }
                });
            }
            const res = await fetch(BOOT.apiUrl, {
                method: 'POST',
                credentials: 'same-origin',
                body: form,
            });
            const data = await res.json();
            if (!res.ok || data.error) {
                throw new Error(data.msg || `Action failed (${res.status})`);
            }
            return data;
        }

        uploadVideoWithProgress(formData, onProgress) {
            return new Promise((resolve, reject) => {
                formData.set('action', 'save_video');
                formData.set('globalToken', BOOT.csrfToken || '');
                const xhr = new XMLHttpRequest();
                xhr.open('POST', BOOT.apiUrl, true);
                xhr.withCredentials = true;
                xhr.upload.addEventListener('progress', (e) => {
                    if (e.lengthComputable && typeof onProgress === 'function') {
                        onProgress(Math.round((e.loaded / e.total) * 100));
                    }
                });
                xhr.addEventListener('load', () => {
                    try {
                        const data = JSON.parse(xhr.responseText || '{}');
                        if (xhr.status >= 200 && xhr.status < 300 && !data.error) {
                            resolve(data);
                        } else {
                            reject(new Error(data.msg || `Upload failed (${xhr.status})`));
                        }
                    } catch (_) {
                        reject(new Error('Invalid server response'));
                    }
                });
                xhr.addEventListener('error', () => reject(new Error('Network error during upload')));
                xhr.send(formData);
            });
        }

        _buildShell() {
            clearNode(this.root);

            const topbar = el('header', 'qma-topbar');
            const brand = el('div', 'qma-brand');
            const logo = el('img', '', { alt: BOOT.appName || 'Queue Movies' });
            logo.src = safeUrl(BOOT.logoUrl) || safeUrl(BOOT.fallbackLogoUrl);
            const titleBox = el('div');
            const h1 = el('h1', 'qma-brand-title');
            h1.textContent = `${BOOT.appName || 'Queue Movies'} Admin`;
            const sub = el('div', 'qma-brand-sub');
            sub.textContent = `Signed in as ${BOOT.adminName || 'Administrator'}`;
            titleBox.appendChild(h1);
            titleBox.appendChild(sub);
            brand.appendChild(logo);
            brand.appendChild(titleBox);

            const actions = el('div', 'qma-top-actions');
            const viewSite = el('a', 'qma-btn', { href: safeUrl(BOOT.homeUrl) || '/' });
            viewSite.textContent = '← View Live Site';
            const addBtn = el('button', 'qma-btn qma-btn--primary', { type: 'button' });
            addBtn.textContent = '+ Add Movie / Episode';
            addBtn.addEventListener('click', () => this.openVideoForm(null));
            actions.appendChild(viewSite);
            actions.appendChild(addBtn);

            topbar.appendChild(brand);
            topbar.appendChild(actions);
            this.root.appendChild(topbar);

            this.tabsBar = el('nav', 'qma-tabs', { 'aria-label': 'Admin sections' });
            [
                ['overview', '1. Overview'],
                ['videos', '2. Movies & Series'],
                ['subscribers', '3. Subscribers & Payments'],
                ['brand', '4. Homepage & Brand'],
                ['security', '5. Security & Status'],
            ].forEach(([key, label]) => {
                const btn = el('button', 'qma-tab' + (key === this.activeTab ? ' is-active' : ''), {
                    type: 'button',
                    'data-tab': key,
                });
                btn.textContent = label;
                btn.addEventListener('click', () => {
                    this.activeTab = key;
                    this._syncTabs();
                    this.renderActiveTab();
                });
                this.tabsBar.appendChild(btn);
            });
            this.root.appendChild(this.tabsBar);

            this.panel = el('main');
            this.root.appendChild(this.panel);
        }

        _buildModal() {
            this.modalBg = el('div', 'qma-modal-bg', { role: 'dialog', 'aria-modal': 'true', 'aria-hidden': 'true' });
            this.modalBox = el('div', 'qma-modal');
            this.modalBg.appendChild(this.modalBox);
            this.modalBg.addEventListener('click', (e) => {
                if (e.target === this.modalBg) this.closeModal();
            });
            document.addEventListener('keydown', (e) => {
                if (e.key === 'Escape' && this.modalBg.classList.contains('is-open')) {
                    this.closeModal();
                }
            });
            document.body.appendChild(this.modalBg);
        }

        openModal(contentNode) {
            clearNode(this.modalBox);
            this.modalBox.appendChild(contentNode);
            this.modalBg.classList.add('is-open');
            this.modalBg.setAttribute('aria-hidden', 'false');
        }

        closeModal() {
            this.modalBg.classList.remove('is-open');
            this.modalBg.setAttribute('aria-hidden', 'true');
        }

        _buildToast() {
            this.toast = el('div', 'qma-toast', { role: 'status', 'aria-live': 'polite' });
            document.body.appendChild(this.toast);
        }

        _syncTabs() {
            this.tabsBar.querySelectorAll('.qma-tab').forEach((b) => {
                b.classList.toggle('is-active', b.getAttribute('data-tab') === this.activeTab);
            });
        }

        async loadAll() {
            try {
                const [ov, vid, usr] = await Promise.all([
                    this.apiGet('overview'),
                    this.apiGet('videos', this.videoFilters),
                    this.apiGet('users', { q: this.userQuery }),
                ]);
                this.overview = ov;
                this.videos = vid.videos || [];
                this.users = usr.users || [];
                this.payments = usr.payments || [];
                this.orders = usr.orders || [];
                this.renderActiveTab();
            } catch (err) {
                this.showToast(err.message || 'Unable to load admin data');
            }
        }

        renderActiveTab() {
            clearNode(this.panel);
            if (!this.overview) {
                const loading = el('div', 'qma-card');
                loading.textContent = 'Loading Queue Movies data…';
                this.panel.appendChild(loading);
                return;
            }
            if (this.activeTab === 'overview') this._renderOverview();
            else if (this.activeTab === 'videos') this._renderVideos();
            else if (this.activeTab === 'subscribers') this._renderSubscribers();
            else if (this.activeTab === 'brand') this._renderBrandControls();
            else if (this.activeTab === 'security') this._renderSecurity();
        }

        // TAB 1: Overview Dashboard
        _renderOverview() {
            const st = this.overview.stats || {};

            if (st.sampleTitles > 0) {
                const banner = el('section', 'qma-banner');
                const left = el('div');
                const h = el('strong');
                h.textContent = `${st.sampleTitles} Temporary Sample Preview Titles Active`;
                const p = el('div', 'qma-stat-sub');
                p.style.color = '#E5E7EB';
                p.textContent = 'These placeholder movies let you preview the Netflix layout. Remove all of them safely in 1 click without touching real uploaded movies.';
                left.appendChild(h);
                left.appendChild(p);

                const purgeBtn = el('button', 'qma-btn qma-btn--danger', { type: 'button' });
                purgeBtn.textContent = 'Remove All Sample Videos';
                purgeBtn.addEventListener('click', () => this._openPurgeConfirmModal(st.sampleTitles));

                banner.appendChild(left);
                banner.appendChild(purgeBtn);
                this.panel.appendChild(banner);
            }

            const grid = el('section', 'qma-stats-grid');
            [
                ['Total Titles', String(st.totalTitles || 0), `${st.realTitles || 0} Real • ${st.sampleTitles || 0} Sample`],
                ['Real Movies & Series', String(st.realTitles || 0), 'Permanent catalog'],
                ['Registered Users', String(st.registeredUsers || 0), 'Active accounts'],
                ['Active Subscribers', String(st.activeSubscribers || 0), 'Active Subscribers group'],
                ['Verified Payments (30d)', String(st.recentPayments || 0), 'HMAC-verified webhooks'],
            ].forEach(([label, val, sub]) => {
                const c = el('div', 'qma-stat-card');
                const l = el('div', 'qma-stat-label');
                l.textContent = label;
                const v = el('div', 'qma-stat-value');
                v.textContent = val;
                const s = el('div', 'qma-stat-sub');
                s.textContent = sub;
                c.appendChild(l);
                c.appendChild(v);
                c.appendChild(s);
                grid.appendChild(c);
            });
            this.panel.appendChild(grid);

            const quick = el('section', 'qma-card');
            const qHead = el('div', 'qma-card-head');
            const qTitle = el('h2', 'qma-card-title');
            qTitle.textContent = 'Quick Daily Actions';
            qHead.appendChild(qTitle);
            quick.appendChild(qHead);

            const qBtns = el('div', 'qma-actions');
            const b1 = el('button', 'qma-btn qma-btn--primary', { type: 'button' });
            b1.textContent = '+ Upload New Movie / Episode';
            b1.addEventListener('click', () => this.openVideoForm(null));
            const b2 = el('button', 'qma-btn', { type: 'button' });
            b2.textContent = 'Manage Subscribers (+30d / Revoke)';
            b2.addEventListener('click', () => { this.activeTab = 'subscribers'; this._syncTabs(); this.renderActiveTab(); });
            const b3 = el('button', 'qma-btn', { type: 'button' });
            b3.textContent = 'Pick Featured Hero & Categories';
            b3.addEventListener('click', () => { this.activeTab = 'brand'; this._syncTabs(); this.renderActiveTab(); });
            qBtns.appendChild(b1);
            qBtns.appendChild(b2);
            qBtns.appendChild(b3);
            quick.appendChild(qBtns);
            this.panel.appendChild(quick);
        }

        _openPurgeConfirmModal(sampleCount) {
            const box = el('div');
            const h = el('h2', 'qma-card-title');
            h.textContent = `Remove All ${sampleCount} Sample Videos?`;
            const p = el('p', 'qma-stat-sub');
            p.style.color = '#D1D5DB';
            p.textContent = 'This deletes ONLY videos marked SAMPLE along with their sample posters and HLS clips. Real uploaded movies are never touched. Type REMOVE SAMPLES below to confirm.';

            const input = el('input', 'qma-input', { type: 'text', placeholder: 'Type REMOVE SAMPLES', style: 'width:100%;margin:12px 0;' });
            const row = el('div', 'qma-actions');
            const cancelBtn = el('button', 'qma-btn', { type: 'button' });
            cancelBtn.textContent = 'Cancel';
            cancelBtn.addEventListener('click', () => this.closeModal());

            const confirmBtn = el('button', 'qma-btn qma-btn--danger', { type: 'button' });
            confirmBtn.textContent = 'Confirm & Remove Sample Videos';
            confirmBtn.addEventListener('click', async () => {
                if (input.value.trim() !== 'REMOVE SAMPLES') {
                    this.showToast('Please type REMOVE SAMPLES exactly to confirm.');
                    return;
                }
                try {
                    confirmBtn.disabled = true;
                    const res = await this.apiPost('purge_samples', { confirm_phrase: 'REMOVE SAMPLES' });
                    this.closeModal();
                    this.showToast(res.msg || 'Sample videos removed.');
                    await this.loadAll();
                } catch (err) {
                    confirmBtn.disabled = false;
                    this.showToast(err.message);
                }
            });

            row.appendChild(cancelBtn);
            row.appendChild(confirmBtn);
            box.appendChild(h);
            box.appendChild(p);
            box.appendChild(input);
            box.appendChild(row);
            this.openModal(box);
            input.focus();
        }

        // TAB 2: Movies & Series Manager
        _renderVideos() {
            const card = el('section', 'qma-card');
            const head = el('div', 'qma-card-head');
            const h = el('h2', 'qma-card-title');
            h.textContent = `Movies & Series (${this.videos.length})`;
            const addBtn = el('button', 'qma-btn qma-btn--primary', { type: 'button' });
            addBtn.textContent = '+ Add Movie / Episode';
            addBtn.addEventListener('click', () => this.openVideoForm(null));
            head.appendChild(h);
            head.appendChild(addBtn);
            card.appendChild(head);

            const filters = el('div', 'qma-filters');
            const searchIn = el('input', 'qma-input qma-input--grow', {
                type: 'search',
                placeholder: 'Search title, translator, or category…',
                value: this.videoFilters.q,
            });
            const catSel = el('select', 'qma-select');
            const allOpt = el('option', '', { value: '0' });
            allOpt.textContent = 'All Categories';
            catSel.appendChild(allOpt);
            (this.overview.categories || []).forEach((c) => {
                const o = el('option', '', { value: String(c.id) });
                o.textContent = c.name;
                if (String(c.id) === String(this.videoFilters.category_id)) o.selected = true;
                catSel.appendChild(o);
            });
            const sampleSel = el('select', 'qma-select');
            [['all', 'All Titles'], ['real', 'Real Only'], ['sample', 'Samples Only']].forEach(([val, lbl]) => {
                const o = el('option', '', { value: val });
                o.textContent = lbl;
                if (val === this.videoFilters.sample) o.selected = true;
                sampleSel.appendChild(o);
            });

            const reloadVideos = async () => {
                this.videoFilters.q = searchIn.value.trim();
                this.videoFilters.category_id = catSel.value;
                this.videoFilters.sample = sampleSel.value;
                try {
                    const data = await this.apiGet('videos', this.videoFilters);
                    this.videos = data.videos || [];
                    this.renderActiveTab();
                } catch (err) {
                    this.showToast(err.message);
                }
            };
            const applyBtn = el('button', 'qma-btn', { type: 'button' });
            applyBtn.textContent = 'Filter';
            applyBtn.addEventListener('click', reloadVideos);
            searchIn.addEventListener('keydown', (e) => { if (e.key === 'Enter') reloadVideos(); });
            catSel.addEventListener('change', reloadVideos);
            sampleSel.addEventListener('change', reloadVideos);

            filters.appendChild(searchIn);
            filters.appendChild(catSel);
            filters.appendChild(sampleSel);
            filters.appendChild(applyBtn);
            card.appendChild(filters);

            const wrap = el('div', 'qma-table-wrap');
            const table = el('table', 'qma-table');
            const thead = el('thead');
            const hr = el('tr');
            ['Poster', 'Title & Translator', 'Category', 'Access', 'Status', 'Hero / Top 10', 'Actions'].forEach((col) => {
                const th = el('th');
                th.textContent = col;
                hr.appendChild(th);
            });
            thead.appendChild(hr);
            table.appendChild(thead);

            const tbody = el('tbody');
            if (!this.videos.length) {
                const tr = el('tr');
                const td = el('td', '', { colspan: '7' });
                td.textContent = 'No titles matched this filter.';
                tr.appendChild(td);
                tbody.appendChild(tr);
            } else {
                this.videos.forEach((v) => {
                    const tr = el('tr');

                    const tdThumb = el('td');
                    if (v.thumb) {
                        const img = el('img', 'qma-thumb', { alt: v.title, loading: 'lazy' });
                        img.src = safeUrl(v.thumb);
                        tdThumb.appendChild(img);
                    } else {
                        const ph = el('div', 'qma-thumb');
                        tdThumb.appendChild(ph);
                    }

                    const tdTitle = el('td');
                    const titleStrong = el('div');
                    titleStrong.style.fontWeight = '700';
                    titleStrong.textContent = v.title;
                    tdTitle.appendChild(titleStrong);
                    const subRow = el('div', 'qma-actions');
                    subRow.style.marginTop = '5px';
                    if (v.translator_name) {
                        const tPill = el('span', 'qma-pill qma-pill--accent');
                        tPill.textContent = `🎙 ${v.translator_name}`;
                        subRow.appendChild(tPill);
                    }
                    if (v.is_sample) {
                        const sPill = el('span', 'qma-pill qma-pill--sample');
                        sPill.textContent = 'SAMPLE';
                        subRow.appendChild(sPill);
                    }
                    tdTitle.appendChild(subRow);

                    const tdCat = el('td');
                    tdCat.textContent = v.category_name;

                    const tdTier = el('td');
                    const isFree = String(v.access_tier || '').toLowerCase() === 'free';
                    const tierBtn = el('button', 'qma-btn qma-btn--sm ' + (isFree ? 'qma-pill--live' : 'qma-pill--sample'), {
                        type: 'button',
                        title: isFree ? 'Click to switch to PREMIUM (Subscribers Only)' : 'Click to switch to FREE (Anyone can watch)',
                        'aria-label': `Toggle access tier for ${v.title} (currently ${isFree ? 'FREE' : 'PREMIUM'})`,
                    });
                    tierBtn.textContent = isFree ? 'FREE' : 'PREMIUM';
                    tierBtn.addEventListener('click', async () => {
                        const nextTier = isFree ? 'premium' : 'free';
                        try {
                            const res = await this.apiPost('set_access_tier', {
                                videos_id: v.id,
                                access_tier: nextTier,
                            });
                            this.showToast(res.msg || `Access tier set to ${nextTier.toUpperCase()}.`);
                            await this.loadAll();
                        } catch (err) { this.showToast(err.message); }
                    });
                    tdTier.appendChild(tierBtn);

                    const tdStatus = el('td');
                    const statusWrap = el('div', 'qma-actions');
                    const stPill = el('span', v.is_hidden ? 'qma-pill qma-pill--hidden' : 'qma-pill qma-pill--live');
                    stPill.textContent = v.is_hidden ? 'Hidden' : 'Live';
                    statusWrap.appendChild(stPill);

                    const encMap = {
                        ready: ['HLS Ready', 'qma-pill--live'],
                        queued: ['Queued', 'qma-pill--sample'],
                        encoding: ['Encoding…', 'qma-pill--accent'],
                        failed: ['Encode Failed', 'qma-pill--hidden'],
                    };
                    const encKey = String(v.encode_status || '').toLowerCase();
                    if (encMap[encKey]) {
                        const encPill = el('span', 'qma-pill ' + encMap[encKey][1], v.encode_error ? { title: v.encode_error } : undefined);
                        encPill.textContent = encMap[encKey][0];
                        statusWrap.appendChild(encPill);
                    }
                    tdStatus.appendChild(statusWrap);

                    const tdPin = el('td');
                    const pinRow = el('div', 'qma-actions');
                    const heroBtn = el('button', 'qma-btn qma-btn--sm' + (v.is_featured_hero ? ' qma-btn--primary' : ''), { type: 'button' });
                    heroBtn.textContent = v.is_featured_hero ? '★ Hero' : 'Set Hero';
                    heroBtn.addEventListener('click', async () => {
                        try {
                            const r = await this.apiPost('set_hero', { videos_id: v.id });
                            this.showToast(r.msg);
                            await this.loadAll();
                        } catch (err) { this.showToast(err.message); }
                    });

                    const rankSel = el('select', 'qma-select', { 'aria-label': `Top 10 rank for ${v.title}` });
                    rankSel.style.padding = '4px 6px';
                    rankSel.style.fontSize = '0.76rem';
                    const noneOpt = el('option', '', { value: '' });
                    noneOpt.textContent = 'Top 10: —';
                    rankSel.appendChild(noneOpt);
                    for (let r = 1; r <= 10; r += 1) {
                        const o = el('option', '', { value: String(r) });
                        o.textContent = `#${r}`;
                        if (v.top10_rank === r) o.selected = true;
                        rankSel.appendChild(o);
                    }
                    rankSel.addEventListener('change', async () => {
                        try {
                            const res = await this.apiPost('set_top10', { videos_id: v.id, top10_rank: rankSel.value });
                            this.showToast(res.msg);
                            await this.loadAll();
                        } catch (err) { this.showToast(err.message); }
                    });

                    pinRow.appendChild(heroBtn);
                    pinRow.appendChild(rankSel);
                    tdPin.appendChild(pinRow);

                    const tdAct = el('td');
                    const actRow = el('div', 'qma-actions');
                    const editBtn = el('button', 'qma-btn qma-btn--sm', { type: 'button' });
                    editBtn.textContent = 'Edit';
                    editBtn.addEventListener('click', () => this.openVideoForm(v));

                    const hideBtn = el('button', 'qma-btn qma-btn--sm', { type: 'button' });
                    hideBtn.textContent = v.is_hidden ? 'Unhide' : 'Hide';
                    hideBtn.addEventListener('click', async () => {
                        try {
                            const res = await this.apiPost('toggle_takedown', { videos_id: v.id, hide: v.is_hidden ? 0 : 1 });
                            this.showToast(res.msg);
                            await this.loadAll();
                        } catch (err) { this.showToast(err.message); }
                    });

                    const delBtn = el('button', 'qma-btn qma-btn--sm qma-btn--danger', { type: 'button' });
                    delBtn.textContent = 'Delete';
                    delBtn.addEventListener('click', async () => {
                        if (!window.confirm(`Delete "${v.title}" permanently?`)) return;
                        try {
                            const res = await this.apiPost('delete_video', { videos_id: v.id });
                            this.showToast(res.msg);
                            await this.loadAll();
                        } catch (err) { this.showToast(err.message); }
                    });

                    actRow.appendChild(editBtn);
                    actRow.appendChild(hideBtn);
                    actRow.appendChild(delBtn);
                    tdAct.appendChild(actRow);

                    tr.appendChild(tdThumb);
                    tr.appendChild(tdTitle);
                    tr.appendChild(tdCat);
                    tr.appendChild(tdTier);
                    tr.appendChild(tdStatus);
                    tr.appendChild(tdPin);
                    tr.appendChild(tdAct);
                    tbody.appendChild(tr);
                });
            }

            table.appendChild(tbody);
            wrap.appendChild(table);
            card.appendChild(wrap);
            this.panel.appendChild(card);
        }

        openVideoForm(existing) {
            const v = existing || {};
            const form = el('form');
            const h = el('h2', 'qma-card-title');
            h.style.marginBottom = '16px';
            h.textContent = v.id ? `Edit: ${v.title}` : '+ Add Movie / Episode';
            form.appendChild(h);

            const grid = el('div', 'qma-form-grid');
            const addField = (labelText, inputEl, full) => {
                const wrap = el('div', 'qma-field' + (full ? ' qma-field--full' : ''));
                const lbl = el('label', 'qma-label');
                lbl.textContent = labelText;
                wrap.appendChild(lbl);
                wrap.appendChild(inputEl);
                grid.appendChild(wrap);
            };

            const titleIn = el('input', 'qma-input', { type: 'text', name: 'title', required: '', value: v.title || '' });
            const descIn = el('textarea', 'qma-textarea', { name: 'description', rows: '3' });
            descIn.value = v.description || '';

            const catSel = el('select', 'qma-select', { name: 'categories_id' });
            (this.overview && this.overview.categories || []).forEach((c) => {
                const o = el('option', '', { value: String(c.id) });
                o.textContent = c.name;
                if (v.category_id === c.id) o.selected = true;
                catSel.appendChild(o);
            });

            const transIn = el('input', 'qma-input', { type: 'text', name: 'translator_name', placeholder: 'e.g. Rocky, Sankara, PK', value: v.translator_name || '' });

            const tierSel = el('select', 'qma-select', { name: 'access_tier', required: '' });
            const currentTier = String(v.access_tier || 'premium').toLowerCase() === 'free' ? 'free' : 'premium';
            [
                ['premium', 'PREMIUM — Requires active Daily/Weekly/Monthly pass'],
                ['free', 'FREE — Anyone can watch (no account required)'],
            ].forEach(([val, lbl]) => {
                const o = el('option', '', { value: val });
                o.textContent = lbl;
                if (currentTier === val) o.selected = true;
                tierSel.appendChild(o);
            });

            const introStartIn = el('input', 'qma-input', { type: 'number', name: 'intro_start_sec', min: '0', value: String(v.intro_start_sec || 0) });
            const introEndIn = el('input', 'qma-input', { type: 'number', name: 'intro_end_sec', min: '0', value: String(v.intro_end_sec || 0) });

            const posterIn = el('input', 'qma-input', { type: 'file', name: 'poster', accept: '.jpg,.jpeg,.png,.webp' });
            const videoIn = el('input', 'qma-input', { type: 'file', name: 'video_file', accept: '.mp4,video/mp4' });

            addField('Title *', titleIn, true);
            addField('Description / Synopsis', descIn, true);
            addField('Category', catSel, false);
            addField('Translator / Narrator', transIn, false);
            addField('Access Tier *', tierSel, true);
            addField('Skip Intro Start (sec)', introStartIn, false);
            addField('Skip Intro End (sec)', introEndIn, false);
            addField('Poster Image (JPG / PNG / WebP, max 10MB)', posterIn, false);
            addField('Video File (.mp4 only — auto-packaged to HLS)', videoIn, true);

            form.appendChild(grid);

            const progWrap = el('div', 'qma-progress-wrap');
            const progBar = el('div', 'qma-progress-bar');
            progWrap.appendChild(progBar);
            form.appendChild(progWrap);

            const btnRow = el('div', 'qma-actions');
            btnRow.style.marginTop = '18px';
            const cancel = el('button', 'qma-btn', { type: 'button' });
            cancel.textContent = 'Cancel';
            cancel.addEventListener('click', () => this.closeModal());
            const submit = el('button', 'qma-btn qma-btn--primary', { type: 'submit' });
            submit.textContent = v.id ? 'Save Changes' : 'Publish Title';
            btnRow.appendChild(cancel);
            btnRow.appendChild(submit);
            form.appendChild(btnRow);

            form.addEventListener('submit', async (e) => {
                e.preventDefault();
                submit.disabled = true;
                progWrap.classList.add('is-active');
                progBar.style.width = '8%';
                try {
                    const fd = new FormData(form);
                    if (v.id) fd.set('videos_id', String(v.id));
                    if (v.top10_rank) fd.set('top10_rank', String(v.top10_rank));
                    if (v.is_featured_hero) fd.set('is_featured_hero', '1');
                    const res = await this.uploadVideoWithProgress(fd, (pct) => {
                        progBar.style.width = `${pct}%`;
                    });
                    this.closeModal();
                    this.showToast(res.msg || 'Saved.');
                    await this.loadAll();
                } catch (err) {
                    submit.disabled = false;
                    progWrap.classList.remove('is-active');
                    this.showToast(err.message);
                }
            });

            this.openModal(form);
            titleIn.focus();
        }

        // TAB 3: Subscribers & Payments
        _renderSubscribers() {
            const card = el('section', 'qma-card');
            const head = el('div', 'qma-card-head');
            const h = el('h2', 'qma-card-title');
            h.textContent = `Users & Subscriptions (${this.users.length})`;
            head.appendChild(h);
            card.appendChild(head);

            const mullaNote = el('p');
            mullaNote.style.margin = '0 0 12px';
            mullaNote.style.fontSize = '0.84rem';
            mullaNote.style.color = '#9CA3AF';
            mullaNote.textContent = 'Note: Mulla does not send refund or chargeback webhooks — use Revoke below to manually cancel access after any MoMo/Airtel refund or dispute.';
            card.appendChild(mullaNote);

            const filterBar = el('div', 'qma-filters');
            const uSearch = el('input', 'qma-input qma-input--grow', {
                type: 'search',
                placeholder: 'Search username, name, or email…',
                value: this.userQuery,
            });
            const goBtn = el('button', 'qma-btn', { type: 'button' });
            goBtn.textContent = 'Search';
            const runSearch = async () => {
                this.userQuery = uSearch.value.trim();
                try {
                    const data = await this.apiGet('users', { q: this.userQuery });
                    this.users = data.users || [];
                    this.payments = data.payments || [];
                    this.orders = data.orders || [];
                    this.renderActiveTab();
                } catch (err) { this.showToast(err.message); }
            };
            goBtn.addEventListener('click', runSearch);
            uSearch.addEventListener('keydown', (e) => { if (e.key === 'Enter') runSearch(); });
            filterBar.appendChild(uSearch);
            filterBar.appendChild(goBtn);
            card.appendChild(filterBar);

            const wrap = el('div', 'qma-table-wrap');
            const table = el('table', 'qma-table');
            const thead = el('thead');
            const hr = el('tr');
            ['User', 'Email', 'Plan Status', 'Expiry Date', 'Actions'].forEach((c) => {
                const th = el('th');
                th.textContent = c;
                hr.appendChild(th);
            });
            thead.appendChild(hr);
            table.appendChild(thead);

            const tbody = el('tbody');
            this.users.forEach((u) => {
                const tr = el('tr');
                const tdU = el('td');
                tdU.textContent = `${u.name || u.username} (@${u.username})${u.isAdmin ? ' • Admin' : ''}`;
                const tdE = el('td');
                tdE.textContent = u.email || '—';
                const tdS = el('td');
                const pill = el('span', u.isActiveSubscriber ? 'qma-pill qma-pill--live' : 'qma-pill qma-pill--muted');
                pill.textContent = u.isActiveSubscriber ? 'Active Subscriber' : 'Free';
                tdS.appendChild(pill);
                const tdExp = el('td');
                tdExp.textContent = u.expiresAt || (u.isAdmin ? 'Unlimited' : '—');

                const tdAct = el('td');
                const row = el('div', 'qma-actions');
                const grantBtn = el('button', 'qma-btn qma-btn--sm qma-btn--primary', { type: 'button' });
                grantBtn.textContent = '+30 Days Access';
                grantBtn.addEventListener('click', async () => {
                    try {
                        const r = await this.apiPost('subscriber_action', { users_id: u.id, sub_action: 'grant_30d' });
                        this.showToast(r.msg);
                        await this.loadAll();
                    } catch (err) { this.showToast(err.message); }
                });
                const revokeBtn = el('button', 'qma-btn qma-btn--sm qma-btn--danger', { type: 'button' });
                revokeBtn.textContent = 'Revoke';
                revokeBtn.addEventListener('click', async () => {
                    try {
                        const r = await this.apiPost('subscriber_action', { users_id: u.id, sub_action: 'revoke' });
                        this.showToast(r.msg);
                        await this.loadAll();
                    } catch (err) { this.showToast(err.message); }
                });
                const histBtn = el('button', 'qma-btn qma-btn--sm', { type: 'button' });
                histBtn.textContent = 'View History';
                histBtn.addEventListener('click', () => this._openUserHistory(u));

                row.appendChild(grantBtn);
                row.appendChild(revokeBtn);
                row.appendChild(histBtn);
                tdAct.appendChild(row);

                tr.appendChild(tdU);
                tr.appendChild(tdE);
                tr.appendChild(tdS);
                tr.appendChild(tdExp);
                tr.appendChild(tdAct);
                tbody.appendChild(tr);
            });
            table.appendChild(tbody);
            wrap.appendChild(table);
            card.appendChild(wrap);
            this.panel.appendChild(card);

            // Payment Orders & Mulla Fee Breakdown (Read-Only)
            const ordCard = el('section', 'qma-card');
            const oHead = el('div', 'qma-card-head');
            const oH = el('h2', 'qma-card-title');
            oH.textContent = 'Payment Orders & Mulla Fees (Read-Only)';
            oHead.appendChild(oH);
            ordCard.appendChild(oHead);

            const oWrap = el('div', 'qma-table-wrap');
            const oTable = el('table', 'qma-table');
            const oThead = el('thead');
            const oHr = el('tr');
            ['Order Ref', 'User', 'Plan', 'Plan Amount', 'Mulla Fee', 'Total Charged', 'Status', 'Created At'].forEach((c) => {
                const th = el('th');
                th.textContent = c;
                oHr.appendChild(th);
            });
            oThead.appendChild(oHr);
            oTable.appendChild(oThead);
            const oBody = el('tbody');
            const ordersList = this.orders || [];
            if (!ordersList.length) {
                const tr = el('tr');
                const td = el('td', '', { colspan: '8' });
                td.textContent = 'No payment orders recorded yet.';
                tr.appendChild(td);
                oBody.appendChild(tr);
            } else {
                ordersList.forEach((ord) => {
                    const tr = el('tr');
                    [ord.ref, ord.user, ord.plan_code, ord.plan_amount, ord.mulla_fee, ord.total_charged, ord.status, ord.created_at].forEach((val, idx) => {
                        const td = el('td');
                        if (idx === 6) {
                            const pill = el('span', val === 'paid' ? 'qma-pill qma-pill--live' : (val === 'pending' ? 'qma-pill qma-pill--sample' : 'qma-pill qma-pill--muted'));
                            pill.textContent = String(val || '').toUpperCase();
                            td.appendChild(pill);
                        } else {
                            td.textContent = String(val || '—');
                        }
                        tr.appendChild(td);
                    });
                    oBody.appendChild(tr);
                });
            }
            oTable.appendChild(oBody);
            oWrap.appendChild(oTable);
            ordCard.appendChild(oWrap);
            this.panel.appendChild(ordCard);

            // Read-Only Verified Payment Events
            const payCard = el('section', 'qma-card');
            const pHead = el('div', 'qma-card-head');
            const pH = el('h2', 'qma-card-title');
            pH.textContent = 'Verified Payment Events (Read-Only)';
            pHead.appendChild(pH);
            payCard.appendChild(pHead);

            const pWrap = el('div', 'qma-table-wrap');
            const pTable = el('table', 'qma-table');
            const pThead = el('thead');
            const pHr = el('tr');
            ['Event Ref', 'Provider', 'Status / Event Type', 'Processed At'].forEach((c) => {
                const th = el('th');
                th.textContent = c;
                pHr.appendChild(th);
            });
            pThead.appendChild(pHr);
            pTable.appendChild(pThead);
            const pBody = el('tbody');
            if (!this.payments.length) {
                const tr = el('tr');
                const td = el('td', '', { colspan: '4' });
                td.textContent = 'No verified webhook payment events recorded yet.';
                tr.appendChild(td);
                pBody.appendChild(tr);
            } else {
                this.payments.forEach((ev) => {
                    const tr = el('tr');
                    [ev.event_id, ev.provider, ev.event_type, ev.processed_at].forEach((val) => {
                        const td = el('td');
                        td.textContent = val;
                        tr.appendChild(td);
                    });
                    pBody.appendChild(tr);
                });
            }
            pTable.appendChild(pBody);
            pWrap.appendChild(pTable);
            payCard.appendChild(pWrap);
            this.panel.appendChild(payCard);
        }

        async _openUserHistory(user) {
            const box = el('div');
            const h = el('h2', 'qma-card-title');
            h.textContent = `Watch History — ${user.name || user.username}`;
            box.appendChild(h);
            const list = el('div');
            list.style.marginTop = '12px';
            list.textContent = 'Loading…';
            box.appendChild(list);
            const closeBtn = el('button', 'qma-btn', { type: 'button', style: 'margin-top:14px;' });
            closeBtn.textContent = 'Close';
            closeBtn.addEventListener('click', () => this.closeModal());
            box.appendChild(closeBtn);
            this.openModal(box);

            try {
                const data = await this.apiGet('user_history', { users_id: user.id });
                clearNode(list);
                const rows = data.history || [];
                if (!rows.length) {
                    list.textContent = 'No watch history recorded for this user yet.';
                } else {
                    rows.forEach((item) => {
                        const r = el('div');
                        r.style.padding = '8px 0';
                        r.style.borderBottom = '1px solid rgba(255,255,255,0.08)';
                        const mins = Math.max(1, Math.round((item.watched_sec || 0) / 60));
                        r.textContent = `${item.title} — ${mins} min watched (${item.modified})`;
                        list.appendChild(r);
                    });
                }
            } catch (err) {
                list.textContent = err.message;
            }
        }

        // TAB 4: Homepage & Brand Controls
        _renderBrandControls() {
            const cfg = this.overview.brandSettings || {};
            const card = el('section', 'qma-card');
            const h = el('h2', 'qma-card-title');
            h.style.marginBottom = '16px';
            h.textContent = 'Homepage & Brand Controls';
            card.appendChild(h);

            const form = el('form');
            const grid = el('div', 'qma-form-grid');
            const addField = (lblText, node, full) => {
                const f = el('div', 'qma-field' + (full ? ' qma-field--full' : ''));
                const l = el('label', 'qma-label');
                l.textContent = lblText;
                f.appendChild(l);
                f.appendChild(node);
                grid.appendChild(f);
            };

            const heroSel = el('select', 'qma-select', { name: 'featured_hero_id' });
            const autoOpt = el('option', '', { value: '0' });
            autoOpt.textContent = 'Auto (Latest Featured Title)';
            heroSel.appendChild(autoOpt);
            this.videos.forEach((v) => {
                const o = el('option', '', { value: String(v.id) });
                o.textContent = v.title + (v.is_sample ? ' [SAMPLE]' : '');
                if (cfg.featuredHeroId === v.id) o.selected = true;
                heroSel.appendChild(o);
            });

            const catsIn = el('input', 'qma-input', {
                type: 'text',
                name: 'categories_csv',
                value: (cfg.categories || []).join(', '),
            });
            const transIn = el('input', 'qma-input', {
                type: 'text',
                name: 'translators_csv',
                value: cfg.translators || 'Rocky, Sankara, PK, Junior Giti',
            });

            const loginChkWrap = el('label');
            loginChkWrap.style.display = 'flex';
            loginChkWrap.style.alignItems = 'center';
            loginChkWrap.style.gap = '8px';
            const loginChk = el('input', '', { type: 'checkbox', name: 'require_login_to_watch', value: '1' });
            if (cfg.requireLoginToWatch) loginChk.checked = true;
            const loginTxt = el('span');
            loginTxt.textContent = 'Require Login to Watch (browsing stays open to guests)';
            loginChkWrap.appendChild(loginChk);
            loginChkWrap.appendChild(loginTxt);

            const dlChkWrap = el('label');
            dlChkWrap.style.display = 'flex';
            dlChkWrap.style.alignItems = 'center';
            dlChkWrap.style.gap = '8px';
            const dlChk = el('input', '', { type: 'checkbox', name: 'allow_raw_downloads', value: '1' });
            if (cfg.allowRawDownloads) dlChk.checked = true;
            const dlTxt = el('span');
            dlTxt.textContent = 'Allow Raw File Downloads (keep OFF to protect HLS streams)';
            dlChkWrap.appendChild(dlChk);
            dlChkWrap.appendChild(dlTxt);

            addField('Default Featured Hero Title', heroSel, true);
            addField('Homepage Category Rows (comma-separated order)', catsIn, true);
            addField('Translator / Narrator List (comma-separated)', transIn, true);
            addField('Playback Access Policy', loginChkWrap, true);
            addField('Download Policy', dlChkWrap, true);

            form.appendChild(grid);

            const saveBtn = el('button', 'qma-btn qma-btn--primary', { type: 'submit', style: 'margin-top:16px;' });
            saveBtn.textContent = 'Save Homepage & Brand Settings';
            form.appendChild(saveBtn);

            form.addEventListener('submit', async (e) => {
                e.preventDefault();
                try {
                    const res = await this.apiPost('save_brand_settings', {
                        featured_hero_id: heroSel.value,
                        categories_csv: catsIn.value,
                        translators_csv: transIn.value,
                        require_login_to_watch: loginChk.checked ? '1' : '0',
                        allow_raw_downloads: dlChk.checked ? '1' : '0',
                    });
                    this.showToast(res.msg || 'Settings saved.');
                    await this.loadAll();
                } catch (err) { this.showToast(err.message); }
            });

            card.appendChild(form);
            this.panel.appendChild(card);
        }

        // TAB 5: Security & System Status (Read-Only)
        _renderSecurity() {
            const sec = this.overview.security || {};
            const card = el('section', 'qma-card');
            const head = el('div', 'qma-card-head');
            const h = el('h2', 'qma-card-title');
            h.textContent = 'Security & System Status (Read-Only)';
            const nativeLink = el('a', 'qma-btn', { href: safeUrl(BOOT.nativeAdminUrl) || '/admin/' });
            nativeLink.textContent = 'Open Native AVideo Admin →';
            head.appendChild(h);
            head.appendChild(nativeLink);
            card.appendChild(head);

            const table = el('table', 'qma-table');
            const tbody = el('tbody');
            const addRow = (label, ok, statusText) => {
                const tr = el('tr');
                const td1 = el('td');
                td1.textContent = label;
                const td2 = el('td');
                const pill = el('span', ok ? 'qma-pill qma-pill--live' : 'qma-pill qma-pill--sample');
                pill.textContent = statusText;
                td2.appendChild(pill);
                tr.appendChild(td1);
                tr.appendChild(td2);
                tbody.appendChild(tr);
            };

            addRow('AVideo Database Schema Version', true, `v${sec.avideoSchemaVersion || '30.4'} (WWBN/AVideo 29.15.x)`);
            addRow('Active PAYMENT_PROVIDER', true, String(sec.paymentProvider || 'mulla').toUpperCase());
            const keyMode = String(sec.mullaKeyMode || 'unconfigured');
            const mullaKeyOk = Boolean(sec.mullaApiSecretConfigured) && !sec.mullaProdSandboxMismatch;
            const mullaKeyLabel = sec.mullaProdSandboxMismatch
                ? 'BLOCKED: Sandbox key (sk_test_) in production!'
                : (sec.mullaApiSecretConfigured
                    ? `Configured (${keyMode === 'live' ? 'Live' : (keyMode === 'sandbox' ? 'Sandbox' : 'Custom')})`
                    : 'Missing');
            addRow('MULLA_API_SECRET', mullaKeyOk, mullaKeyLabel);
            addRow('MULLA_WEBHOOK_SECRET (HMAC-SHA512)', Boolean(sec.mullaWebhookSecretConfigured), sec.mullaWebhookSecretConfigured ? 'Configured' : 'Missing');
            addRow('MULLA_BASE_URL Host / Checkout Mode', true, `${sec.mullaBaseUrlHost || 'core.mulla.app'} (${sec.mullaCheckoutMode || 'hosted'})`);
            const feeOk = Boolean(sec.mullaFeePercentConfigured);
            const feeLabel = sec.mullaFeeBearer === 'merchant'
                ? 'Merchant pays (0 RWF customer fee)'
                : (feeOk
                    ? `Customer pays ${sec.mullaFeePercent}% (${sec.mullaFeeRounding || 'ceil'})`
                    : 'WARNING: MULLA_FEE_PERCENT is blank (showing "+ MoMo fee")');
            addRow('MULLA_FEE Display Configuration', feeOk, feeLabel);
            addRow('Legacy PAYMENT_WEBHOOK_SECRET', Boolean(sec.webhookSecretConfigured), sec.webhookSecretConfigured ? 'Configured' : 'Missing');
            addRow('CVE-2026-154350: video_password Protection Disabled (User-Group Gating)', Boolean(sec.videoPasswordDisabled), sec.videoPasswordDisabled ? 'Locked / Disabled' : 'Enabled (Review)');
            (sec.riskyPlugins || []).forEach((p) => {
                addRow(`Attack-Surface Plugin Lockdown: ${p.name}`, Boolean(p.locked), p.status);
            });

            table.appendChild(tbody);
            card.appendChild(table);
            this.panel.appendChild(card);
        }
    }

    function init() {
        const root = document.getElementById('qma-root');
        if (root) {
            new QueueAdminApp(root);
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
