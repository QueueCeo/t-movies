/**
 * Queue Movies — In-App Encrypted Offline Vault (IndexedDB + Web Crypto AES-256-GCM)
 *
 * Security & Storage Guarantees:
 * - Zero raw .mp4 file exports or <a download> triggers; all chunks stay inside IndexedDB.
 * - Each HLS .ts segment is encrypted with AES-256-GCM using a unique 12-byte random IV.
 * - Per-(user, video) AES key is imported as a non-exportable CryptoKey (extractable: false)
 *   and raw key bytes are immediately wiped from JS memory before storing in IndexedDB.
 * - Enforces offline expiry (min(subscription.expires_at, NOW + 7d)) before every playback,
 *   auto-purging expired titles and wiping Premium titles on logout or subscription revocation.
 * - Enforces title count cap (default 5) and handles QuotaExceededError cleanly with rollback.
 */
(function () {
    'use strict';

    const DB_NAME = 'qm_offline_vault';
    const DB_VERSION = 1;
    const STORE_ITEMS = 'items';
    const STORE_SEGMENTS = 'segments';
    const STORE_KEYS = 'keys';

    const activeDownloads = new Map();

    function hasCryptoSupport() {
        return Boolean(
            typeof window !== 'undefined' &&
            window.indexedDB &&
            window.crypto &&
            window.crypto.subtle &&
            typeof window.crypto.getRandomValues === 'function'
        );
    }

    function openDb() {
        return new Promise((resolve, reject) => {
            if (!window.indexedDB) {
                reject(new Error('IndexedDB is unavailable in this browser.'));
                return;
            }
            const req = window.indexedDB.open(DB_NAME, DB_VERSION);
            req.onupgradeneeded = () => {
                const db = req.result;
                if (!db.objectStoreNames.contains(STORE_ITEMS)) {
                    db.createObjectStore(STORE_ITEMS, { keyPath: 'videoId' });
                }
                if (!db.objectStoreNames.contains(STORE_SEGMENTS)) {
                    const segStore = db.createObjectStore(STORE_SEGMENTS, { keyPath: 'segKey' });
                    segStore.createIndex('by_video', 'videoId', { unique: false });
                }
                if (!db.objectStoreNames.contains(STORE_KEYS)) {
                    db.createObjectStore(STORE_KEYS, { keyPath: 'videoId' });
                }
            };
            req.onsuccess = () => resolve(req.result);
            req.onerror = () => reject(req.error || new Error('Unable to open offline storage.'));
        });
    }

    function txPromise(tx) {
        return new Promise((resolve, reject) => {
            tx.oncomplete = () => resolve();
            tx.onerror = () => reject(tx.error || new Error('Offline storage transaction failed.'));
            tx.onabort = () => reject(tx.error || new Error('Offline storage transaction aborted.'));
        });
    }

    function reqPromise(req) {
        return new Promise((resolve, reject) => {
            req.onsuccess = () => resolve(req.result);
            req.onerror = () => reject(req.error || new Error('Offline storage request failed.'));
        });
    }

    function base64ToBytes(b64) {
        const binary = window.atob(String(b64 || ''));
        const bytes = new Uint8Array(binary.length);
        for (let i = 0; i < binary.length; i += 1) {
            bytes[i] = binary.charCodeAt(i);
        }
        return bytes;
    }

    function resolvePlaylistUrl(baseUrl, relativeRef) {
        try {
            return new URL(relativeRef, new URL(baseUrl, window.location.href)).href;
        } catch (_) {
            return '';
        }
    }

    function pickBestOfflineVariant(masterText, masterUrl) {
        const lines = String(masterText || '').split(/\r?\n/);
        const variants = [];
        let pendingMeta = null;
        for (let i = 0; i < lines.length; i += 1) {
            const line = lines[i].trim();
            if (!line) continue;
            if (line.startsWith('#EXT-X-STREAM-INF:')) {
                const bwMatch = line.match(/BANDWIDTH=(\d+)/i);
                const resMatch = line.match(/RESOLUTION=(\d+)x(\d+)/i);
                pendingMeta = {
                    bandwidth: bwMatch ? Number(bwMatch[1]) : 99999999,
                    height: resMatch ? Number(resMatch[2]) : 9999,
                };
            } else if (!line.startsWith('#') && pendingMeta) {
                const resolved = resolvePlaylistUrl(masterUrl, line);
                if (resolved) {
                    variants.push(Object.assign({ url: resolved }, pendingMeta));
                }
                pendingMeta = null;
            }
        }
        if (variants.length === 0) return '';
        // Prefer <= 540p (480p mobile-friendly) or lowest bandwidth variant to conserve phone storage
        const mobileFriendly = variants.filter((v) => v.height <= 540).sort((a, b) => b.height - a.height);
        if (mobileFriendly.length > 0) return mobileFriendly[0].url;
        variants.sort((a, b) => a.bandwidth - b.bandwidth);
        return variants[0].url;
    }

    function parseMediaPlaylist(playlistText, playlistUrl) {
        const lines = String(playlistText || '').split(/\r?\n/);
        const segments = [];
        let targetDuration = 6;
        let currentDuration = 4.0;
        for (let i = 0; i < lines.length; i += 1) {
            const line = lines[i].trim();
            if (!line) continue;
            if (line.startsWith('#EXT-X-TARGETDURATION:')) {
                const val = Number(line.split(':')[1]);
                if (Number.isFinite(val) && val > 0) targetDuration = Math.ceil(val);
            } else if (line.startsWith('#EXTINF:')) {
                const dur = parseFloat(line.slice(8).split(',')[0]);
                currentDuration = Number.isFinite(dur) && dur > 0 ? dur : 4.0;
            } else if (!line.startsWith('#')) {
                const resolved = resolvePlaylistUrl(playlistUrl, line);
                if (resolved) {
                    segments.push({ url: resolved, duration: currentDuration });
                    currentDuration = 4.0;
                }
            }
        }
        return { segments, targetDuration };
    }

    function buildVirtualPlaylist(videoId, segments, targetDuration) {
        const out = [
            '#EXTM3U',
            '#EXT-X-VERSION:3',
            `#EXT-X-TARGETDURATION:${Math.max(1, Math.ceil(targetDuration || 6))}`,
            '#EXT-X-MEDIA-SEQUENCE:0',
            '#EXT-X-PLAYLIST-TYPE:VOD',
        ];
        for (let i = 0; i < segments.length; i += 1) {
            const dur = Number.isFinite(segments[i].duration) ? segments[i].duration.toFixed(3) : '4.000';
            out.push(`#EXTINF:${dur},`);
            out.push(`qm-offline-seg://${encodeURIComponent(String(videoId))}/${i}`);
        }
        out.push('#EXT-X-ENDLIST');
        return out.join('\n');
    }

    async function deleteVideoRecords(db, videoId) {
        const keyStr = String(videoId);
        const tx = db.transaction([STORE_ITEMS, STORE_SEGMENTS, STORE_KEYS], 'readwrite');
        tx.objectStore(STORE_ITEMS).delete(keyStr);
        tx.objectStore(STORE_KEYS).delete(keyStr);

        const segStore = tx.objectStore(STORE_SEGMENTS);
        const idx = segStore.index('by_video');
        await new Promise((resolve, reject) => {
            const cursorReq = idx.openCursor(IDBKeyRange.only(keyStr));
            cursorReq.onsuccess = () => {
                const cursor = cursorReq.result;
                if (cursor) {
                    cursor.delete();
                    cursor.continue();
                } else {
                    resolve();
                }
            };
            cursorReq.onerror = () => reject(cursorReq.error);
        });
        await txPromise(tx);
    }

    const QueueOfflineVault = {
        isSupported() {
            return hasCryptoSupport();
        },

        formatBytes(bytes) {
            const b = Math.max(0, Number(bytes) || 0);
            if (b < 1024) return `${b} B`;
            if (b < 1024 * 1024) return `${(b / 1024).toFixed(1)} KB`;
            if (b < 1024 * 1024 * 1024) return `${(b / (1024 * 1024)).toFixed(1)} MB`;
            return `${(b / (1024 * 1024 * 1024)).toFixed(2)} GB`;
        },

        formatRemaining(expiresAtMs) {
            const diff = Number(expiresAtMs) - Date.now();
            if (!Number.isFinite(diff) || diff <= 0) return 'Expired';
            const totalMinutes = Math.floor(diff / 60000);
            const days = Math.floor(totalMinutes / (60 * 24));
            const hours = Math.floor((totalMinutes % (60 * 24)) / 60);
            const mins = totalMinutes % 60;
            if (days > 0) return `${days}d ${hours}h left`;
            if (hours > 0) return `${hours}h ${mins}m left`;
            return `${Math.max(1, mins)}m left`;
        },

        isDownloading(videoId) {
            return activeDownloads.has(String(videoId));
        },

        cancelDownload(videoId) {
            const ctrl = activeDownloads.get(String(videoId));
            if (ctrl) {
                ctrl.abort();
                activeDownloads.delete(String(videoId));
                return true;
            }
            return false;
        },

        async purgeExpired() {
            if (!window.indexedDB) return 0;
            const db = await openDb();
            try {
                const tx = db.transaction(STORE_ITEMS, 'readonly');
                const all = await reqPromise(tx.objectStore(STORE_ITEMS).getAll());
                const now = Date.now();
                let removed = 0;
                for (let i = 0; i < all.length; i += 1) {
                    if (!all[i] || Number(all[i].expiresAt || 0) <= now) {
                        await deleteVideoRecords(db, all[i].videoId);
                        removed += 1;
                    }
                }
                return removed;
            } finally {
                db.close();
            }
        },

        async purgePremium() {
            if (!window.indexedDB) return 0;
            const db = await openDb();
            try {
                const tx = db.transaction(STORE_ITEMS, 'readonly');
                const all = await reqPromise(tx.objectStore(STORE_ITEMS).getAll());
                let removed = 0;
                for (let i = 0; i < all.length; i += 1) {
                    const tier = String(all[i] && all[i].accessTier ? all[i].accessTier : 'premium').toLowerCase();
                    if (tier !== 'free') {
                        await deleteVideoRecords(db, all[i].videoId);
                        removed += 1;
                    }
                }
                return removed;
            } finally {
                db.close();
            }
        },

        async deleteItem(videoId) {
            if (!window.indexedDB) return;
            this.cancelDownload(videoId);
            const db = await openDb();
            try {
                await deleteVideoRecords(db, String(videoId));
            } finally {
                db.close();
            }
        },

        async listItems() {
            if (!window.indexedDB) return { items: [], totalBytes: 0 };
            await this.purgeExpired();
            const db = await openDb();
            try {
                const tx = db.transaction(STORE_ITEMS, 'readonly');
                const all = await reqPromise(tx.objectStore(STORE_ITEMS).getAll());
                const items = (Array.isArray(all) ? all : []).sort((a, b) => (b.savedAt || 0) - (a.savedAt || 0));
                const totalBytes = items.reduce((sum, it) => sum + (Number(it.totalBytes) || 0), 0);
                return { items, totalBytes };
            } finally {
                db.close();
            }
        },

        async getItem(videoId) {
            if (!window.indexedDB) return null;
            const db = await openDb();
            try {
                const tx = db.transaction(STORE_ITEMS, 'readonly');
                const item = await reqPromise(tx.objectStore(STORE_ITEMS).get(String(videoId)));
                if (!item) return null;
                if (Number(item.expiresAt || 0) <= Date.now()) {
                    await deleteVideoRecords(db, String(videoId));
                    return null;
                }
                return item;
            } finally {
                db.close();
            }
        },

        async getPlayableEntry(videoId) {
            const keyStr = String(videoId);
            if (!hasCryptoSupport()) {
                return { ok: false, expired: false, error: 'Offline decryption requires a modern browser over HTTPS or localhost.' };
            }
            const db = await openDb();
            try {
                const tx = db.transaction([STORE_ITEMS, STORE_KEYS], 'readonly');
                const item = await reqPromise(tx.objectStore(STORE_ITEMS).get(keyStr));
                const keyRow = await reqPromise(tx.objectStore(STORE_KEYS).get(keyStr));
                if (!item || !keyRow || !keyRow.cryptoKey) {
                    return { ok: false, expired: false, error: 'Offline title not found in vault.' };
                }
                if (Number(item.expiresAt || 0) <= Date.now()) {
                    await deleteVideoRecords(db, keyStr);
                    return { ok: false, expired: true, error: 'Offline download expired. Reconnect to renew.' };
                }
                return {
                    ok: true,
                    item,
                    playlistText: item.playlistText || '',
                };
            } finally {
                db.close();
            }
        },

        async decryptSegment(videoId, segIndex) {
            const keyStr = String(videoId);
            const segKey = `${keyStr}:${segIndex}`;
            const db = await openDb();
            try {
                const tx = db.transaction([STORE_ITEMS, STORE_KEYS, STORE_SEGMENTS], 'readonly');
                const item = await reqPromise(tx.objectStore(STORE_ITEMS).get(keyStr));
                if (!item || Number(item.expiresAt || 0) <= Date.now()) {
                    await deleteVideoRecords(db, keyStr);
                    throw new Error('Offline download expired.');
                }
                const keyRow = await reqPromise(tx.objectStore(STORE_KEYS).get(keyStr));
                const segRow = await reqPromise(tx.objectStore(STORE_SEGMENTS).get(segKey));
                if (!keyRow || !keyRow.cryptoKey || !segRow || !segRow.cipher || !segRow.iv) {
                    throw new Error('Encrypted offline segment missing.');
                }
                const plainBuffer = await window.crypto.subtle.decrypt(
                    { name: 'AES-GCM', iv: segRow.iv },
                    keyRow.cryptoKey,
                    segRow.cipher
                );
                return plainBuffer;
            } finally {
                db.close();
            }
        },

        async downloadTitle(item, opts) {
            const options = opts || {};
            const onProgress = typeof options.onProgress === 'function' ? options.onProgress : () => {};
            if (!hasCryptoSupport()) {
                throw new Error('Offline vault requires HTTPS (or localhost) with Web Crypto & IndexedDB support.');
            }
            const videoId = String(item.videos_id || item.id || '');
            if (!videoId || !/^\d+$/.test(videoId)) {
                throw new Error('This title cannot be saved offline.');
            }
            if (activeDownloads.has(videoId)) {
                throw new Error('Download already in progress for this title.');
            }

            const cfg = window.CUSTOM_PLATFORM_FRONTEND || {};
            const maxTitles = Math.max(1, Number(options.maxTitles || cfg.offlineMaxTitles || 5));
            const existingList = await this.listItems();
            const alreadyExists = existingList.items.some((x) => String(x.videoId) === videoId);
            if (!alreadyExists && existingList.items.length >= maxTitles) {
                throw new Error(`Offline limit reached (max ${maxTitles} titles). Delete a saved title in Downloads first.`);
            }

            const offlineKeyEndpoint = options.offlineKeyEndpoint || cfg.offlineKeyEndpoint || '/plugin/CustomPlatform/api/offline_key.php';
            const csrfToken = options.csrfToken || '';
            const streamUrl = options.streamUrl || item.videoUrl || '';
            if (!streamUrl) {
                throw new Error('Playable HLS stream is required before saving offline.');
            }

            const controller = new AbortController();
            activeDownloads.set(videoId, controller);

            const db = await openDb();
            let startedWrite = false;

            try {
                onProgress({ percent: 2, phase: 'Authorizing offline key…', totalBytes: 0 });

                // 1. Request account-bound & expiry-bound AES-256-GCM key from server
                const keyForm = new URLSearchParams();
                keyForm.set('videos_id', videoId);
                if (csrfToken) keyForm.set('globalToken', csrfToken);
                const keyRes = await fetch(offlineKeyEndpoint, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                    body: keyForm.toString(),
                    signal: controller.signal,
                });
                const keyJson = await keyRes.json().catch(() => null);
                if (!keyRes.ok || !keyJson || !keyJson.ok || !keyJson.key_b64) {
                    throw new Error((keyJson && keyJson.error) || 'Unable to authorize offline download.');
                }

                // Import as NON-EXPORTABLE CryptoKey and wipe raw bytes immediately
                const rawBytes = base64ToBytes(keyJson.key_b64);
                let cryptoKey;
                try {
                    cryptoKey = await window.crypto.subtle.importKey(
                        'raw',
                        rawBytes,
                        { name: 'AES-GCM' },
                        false,
                        ['encrypt', 'decrypt']
                    );
                } finally {
                    rawBytes.fill(0);
                }

                // 2. Fetch HLS playlist (prefer 480p variant if master playlist)
                onProgress({ percent: 6, phase: 'Reading stream playlist…', totalBytes: 0 });
                const effectiveStream = keyJson.stream_url || streamUrl;
                let playlistUrl = new URL(effectiveStream, window.location.href).href;
                let plRes = await fetch(playlistUrl, { credentials: 'same-origin', signal: controller.signal });
                if (!plRes.ok) {
                    throw new Error(`Stream unavailable for offline saving (HTTP ${plRes.status}).`);
                }
                let plText = await plRes.text();
                if (plText.includes('#EXT-X-STREAM-INF')) {
                    const variantUrl = pickBestOfflineVariant(plText, playlistUrl);
                    if (!variantUrl) {
                        throw new Error('No playable HLS variant found.');
                    }
                    playlistUrl = variantUrl;
                    plRes = await fetch(playlistUrl, { credentials: 'same-origin', signal: controller.signal });
                    if (!plRes.ok) {
                        throw new Error(`HLS variant fetch failed (HTTP ${plRes.status}).`);
                    }
                    plText = await plRes.text();
                }

                const parsed = parseMediaPlaylist(plText, playlistUrl);
                if (!parsed.segments.length) {
                    throw new Error('No HLS video segments available to save offline.');
                }

                // Clear any older version of this video first
                await deleteVideoRecords(db, videoId);
                startedWrite = true;

                // 3. Download & AES-256-GCM encrypt each segment with a unique random 12-byte IV
                let totalBytes = 0;
                const totalCount = parsed.segments.length;
                for (let i = 0; i < totalCount; i += 1) {
                    const seg = parsed.segments[i];
                    const segRes = await fetch(seg.url, { credentials: 'same-origin', signal: controller.signal });
                    if (!segRes.ok) {
                        throw new Error(`Segment ${i + 1} download failed (HTTP ${segRes.status}).`);
                    }
                    const plainBuf = await segRes.arrayBuffer();
                    const iv = window.crypto.getRandomValues(new Uint8Array(12));
                    const cipherBuf = await window.crypto.subtle.encrypt(
                        { name: 'AES-GCM', iv },
                        cryptoKey,
                        plainBuf
                    );
                    totalBytes += cipherBuf.byteLength;

                    try {
                        const tx = db.transaction(STORE_SEGMENTS, 'readwrite');
                        tx.objectStore(STORE_SEGMENTS).put({
                            segKey: `${videoId}:${i}`,
                            videoId,
                            index: i,
                            iv,
                            cipher: cipherBuf,
                            byteLength: cipherBuf.byteLength,
                        });
                        await txPromise(tx);
                    } catch (storeErr) {
                        if (storeErr && (storeErr.name === 'QuotaExceededError' || /quota/i.test(String(storeErr.message || '')))) {
                            throw new Error('Not enough device storage space. Delete an older download and try again.');
                        }
                        throw storeErr;
                    }

                    const pct = Math.min(96, Math.round(8 + ((i + 1) / totalCount) * 88));
                    onProgress({
                        percent: pct,
                        loadedSegments: i + 1,
                        totalSegments: totalCount,
                        totalBytes,
                        phase: `Encrypting offline ${pct}% (${this.formatBytes(totalBytes)})`,
                    });
                }

                // 4. Optional local poster blob so Downloads tab works 100% offline
                let posterBlob = null;
                const posterCandidate = item.backdrop || item.poster || '';
                if (posterCandidate) {
                    try {
                        const imgRes = await fetch(posterCandidate, { credentials: 'same-origin', signal: controller.signal });
                        if (imgRes.ok) {
                            posterBlob = await imgRes.blob();
                        }
                    } catch (_) {
                        posterBlob = null;
                    }
                }

                const virtualPlaylist = buildVirtualPlaylist(videoId, parsed.segments, parsed.targetDuration);
                const savedItem = {
                    videoId,
                    id: Number(videoId),
                    videos_id: Number(videoId),
                    title: String(item.title || 'Saved Title'),
                    translator: String(item.translator || ''),
                    year: item.year || '',
                    duration: String(item.duration || 'HD'),
                    synopsis: String(item.synopsis || ''),
                    accessTier: String(keyJson.access_tier || item.accessTier || 'premium').toLowerCase() === 'free' ? 'free' : 'premium',
                    userId: Number(keyJson.user_id || 0),
                    segmentCount: totalCount,
                    totalBytes,
                    targetDuration: parsed.targetDuration,
                    playlistText: virtualPlaylist,
                    posterBlob,
                    savedAt: Date.now(),
                    expiresAt: Number(keyJson.offline_expires_ms || keyJson.expires_at_ms || (Date.now() + 7 * 86400 * 1000)),
                    introStart: Number(item.introStart || 0),
                    introEnd: Number(item.introEnd || 0),
                };

                try {
                    const finalTx = db.transaction([STORE_KEYS, STORE_ITEMS], 'readwrite');
                    finalTx.objectStore(STORE_KEYS).put({ videoId, cryptoKey });
                    finalTx.objectStore(STORE_ITEMS).put(savedItem);
                    await txPromise(finalTx);
                } catch (storeErr) {
                    if (storeErr && (storeErr.name === 'QuotaExceededError' || /quota/i.test(String(storeErr.message || '')))) {
                        throw new Error('Device storage full while finalizing download.');
                    }
                    throw storeErr;
                }

                onProgress({ percent: 100, loadedSegments: totalCount, totalSegments: totalCount, totalBytes, phase: 'Saved offline' });
                return savedItem;
            } catch (err) {
                if (startedWrite) {
                    try {
                        await deleteVideoRecords(db, videoId);
                    } catch (_) {
                        // ignore cleanup errors
                    }
                }
                if (err && err.name === 'AbortError') {
                    throw new Error('Download cancelled.');
                }
                throw err;
            } finally {
                activeDownloads.delete(videoId);
                db.close();
            }
        },
    };

    window.QueueOfflineVault = QueueOfflineVault;
})();
