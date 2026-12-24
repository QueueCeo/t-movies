/**
 * Queue Movies — PWA Service Worker (App Shell + Offline Vault Support)
 *
 * Caches only the static UI shell so Queue Movies opens cleanly offline and
 * plays AES-GCM encrypted titles stored inside IndexedDB (qm_offline_vault).
 * Never caches authenticated API responses, signed streams, or encryption keys.
 */
'use strict';

const CACHE_NAME = 'qm-shell-v1';
const SHELL_ASSETS = [
    '/',
    '/manifest.json',
    '/view/css/brand-theme.css',
    '/view/js/netflix-ui.js',
    '/view/js/netflix-player.js',
    '/view/js/offline-vault.js',
    '/node_modules/hls.js/dist/hls.min.js',
    '/view/img/brand/logo-navbar.png',
    '/view/img/brand/icon-192.png',
    '/view/img/brand/icon-512.png',
];

const NEVER_CACHE_PREFIXES = [
    '/plugin/CustomPlatform/stream.php',
    '/plugin/CustomPlatform/api/',
    '/plugin/CustomPlatform/webhook.php',
    '/plugin/CustomPlatform/admin/',
    '/plugin/CustomPlatform/subscribe.php',
    '/videos/',
    '/user',
    '/logoff',
    '/mvideos',
    '/objects/',
];

function isNeverCachedPath(pathname) {
    for (let i = 0; i < NEVER_CACHE_PREFIXES.length; i += 1) {
        if (pathname.startsWith(NEVER_CACHE_PREFIXES[i])) {
            return true;
        }
    }
    return false;
}

function isStaticShellPath(pathname) {
    return (
        pathname === '/manifest.json' ||
        pathname.startsWith('/view/css/brand-theme.css') ||
        pathname.startsWith('/view/js/netflix-ui.js') ||
        pathname.startsWith('/view/js/netflix-player.js') ||
        pathname.startsWith('/view/js/offline-vault.js') ||
        pathname.startsWith('/node_modules/hls.js/dist/') ||
        pathname.startsWith('/view/img/brand/')
    );
}

self.addEventListener('install', (event) => {
    event.waitUntil((async () => {
        const cache = await caches.open(CACHE_NAME);
        await Promise.all(
            SHELL_ASSETS.map(async (url) => {
                try {
                    const req = new Request(url, { credentials: 'same-origin' });
                    const res = await fetch(req);
                    if (res && res.ok) {
                        await cache.put(url, res);
                    }
                } catch (_) {
                    // Skip optional or temporarily unreachable shell asset during install
                }
            })
        );
        await self.skipWaiting();
    })());
});

self.addEventListener('activate', (event) => {
    event.waitUntil((async () => {
        const names = await caches.keys();
        await Promise.all(
            names
                .filter((name) => name.startsWith('qm-shell-') && name !== CACHE_NAME)
                .map((name) => caches.delete(name))
        );
        await self.clients.claim();
    })());
});

function buildFallbackOfflineShell() {
    const html = [
        '<!doctype html>',
        '<html lang="en">',
        '<head>',
        '<meta charset="utf-8">',
        '<meta name="viewport" content="width=device-width,initial-scale=1">',
        '<title>Queue Movies — Offline Downloads</title>',
        '<link rel="manifest" href="/manifest.json">',
        '<link rel="stylesheet" href="/view/css/brand-theme.css">',
        '</head>',
        '<body class="qm-netflix-home">',
        '<div id="nf-live-root" class="nf-app"></div>',
        '<script>',
        'window.CUSTOM_PLATFORM_FRONTEND={isHomePage:true,offlineBoot:true,appName:"Queue Movies",categories:["Agasobanuye","Action","Series","Comedy"],logoUrl:"/view/img/brand/logo-navbar.png",fallbackLogoUrl:"/view/img/brand/logo-small.png",catalogEndpoint:"",metaEndpoint:"",offlineMaxTitles:5};',
        '</script>',
        '<script src="/node_modules/hls.js/dist/hls.min.js" defer></script>',
        '<script src="/view/js/offline-vault.js" defer></script>',
        '<script src="/view/js/netflix-player.js" defer></script>',
        '<script src="/view/js/netflix-ui.js" defer></script>',
        '</body>',
        '</html>',
    ].join('');
    return new Response(html, {
        status: 200,
        headers: { 'Content-Type': 'text/html; charset=utf-8' },
    });
}

self.addEventListener('fetch', (event) => {
    const req = event.request;
    if (req.method !== 'GET') return;

    let url;
    try {
        url = new URL(req.url);
    } catch (_) {
        return;
    }
    if (url.origin !== self.location.origin) return;
    if (isNeverCachedPath(url.pathname)) return;

    // Navigation requests to homepage / offline view: network-first with cached shell fallback
    if (req.mode === 'navigate' && (url.pathname === '/' || url.pathname === '/offline' || url.pathname === '/index.php')) {
        event.respondWith((async () => {
            const cache = await caches.open(CACHE_NAME);
            try {
                const netRes = await fetch(req);
                if (netRes && netRes.ok && url.pathname === '/') {
                    cache.put('/', netRes.clone()).catch(() => {});
                }
                return netRes;
            } catch (_) {
                const cached = await cache.match('/');
                return cached || buildFallbackOfflineShell();
            }
        })());
        return;
    }

    // Static app shell assets: network-first with query-agnostic cache fallback
    if (isStaticShellPath(url.pathname)) {
        event.respondWith((async () => {
            const cache = await caches.open(CACHE_NAME);
            try {
                const netRes = await fetch(req);
                if (netRes && netRes.ok) {
                    cache.put(url.pathname, netRes.clone()).catch(() => {});
                }
                return netRes;
            } catch (_) {
                const cached = await cache.match(url.pathname);
                if (cached) return cached;
                return new Response('', { status: 503, statusText: 'Offline' });
            }
        })());
    }
});
