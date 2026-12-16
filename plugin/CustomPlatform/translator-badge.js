(function () {
    'use strict';

    var TRANSLATOR_REGEX = /(?:translator|narrator|agasobanuye|interpreter)\s*[:\-]\s*([^|\r\n,;]+)/i;

    function createBadge(name, watchMode) {
        var span = document.createElement('span');
        span.className = 'custom-platform-translator-badge ' + (
            watchMode
                ? 'custom-platform-translator-badge--watch'
                : 'custom-platform-translator-badge--card'
        );
        span.textContent = watchMode ? ('Translator / Narrator: ' + name) : name;
        return span;
    }

    function resolveWatchTranslator() {
        if (window.CUSTOM_PLATFORM_TRANSLATOR) {
            return String(window.CUSTOM_PLATFORM_TRANSLATOR).trim();
        }
        var fallbackEl = document.getElementById('custom-platform-watch-translator');
        if (fallbackEl) {
            var attr = fallbackEl.getAttribute('data-translator');
            if (attr && attr.trim()) {
                return attr.trim();
            }
        }
        return '';
    }

    function decorateWatchPage() {
        var translator = resolveWatchTranslator();
        if (!translator) {
            return;
        }
        if (document.querySelector('.custom-platform-translator-badge--watch[data-mounted="1"]')) {
            return;
        }
        // Target real AVideo watch-page headings (avoid navbar's hidden <h1>)
        var heading = document.querySelector('.videoDetailsHeader .SeoTags h1, .videoDetailsHeader h1, #videoTitle, .videoTitle');
        if (!heading) {
            return;
        }
        var badge = createBadge(translator, true);
        badge.setAttribute('data-mounted', '1');
        heading.insertAdjacentElement('afterend', badge);
    }

    function extractTranslatorForCard(card) {
        var explicit = card.getAttribute('data-translator');
        if (explicit && explicit.trim()) {
            return explicit.trim();
        }

        // Check YouPHPFlix2 sibling detail panel (#poster{crc}) where full video descriptions live
        var crc = card.getAttribute('crc');
        if (crc) {
            var posterPanel = document.getElementById('poster' + crc);
            if (posterPanel) {
                var infoEl = posterPanel.querySelector('.mainInfoText') || posterPanel;
                var panelMatch = (infoEl.textContent || '').match(TRANSLATOR_REGEX);
                if (panelMatch && panelMatch[1]) {
                    return panelMatch[1].trim();
                }
            }
        }

        var container = card.closest('.carousel-cell, .galleryVideo, .videosDetails') || card.parentElement;
        var text = container ? (container.getAttribute('data-description') || container.textContent || '') : '';
        var match = text.match(TRANSLATOR_REGEX);
        if (match && match[1]) {
            return match[1].trim();
        }
        return '';
    }

    function decorateVideoCards(root) {
        var scope = root || document;
        var cards = scope.querySelectorAll('.flix-carousel .thumbsImage, .galleryVideo .thumbsImage, .videosDetails .thumbsImage');
        cards.forEach(function (card) {
            if (card.querySelector('.custom-platform-translator-badge--card')) {
                return;
            }
            var translator = extractTranslatorForCard(card);
            if (translator && translator.length <= 60) {
                var mount = card.querySelector('.tile__media') || card;
                mount.appendChild(createBadge(translator, false));
            }
        });
    }

    function observeDynamicRows() {
        var target = document.getElementById('carouselRows')
            || document.getElementById('categoriesContainer')
            || document.getElementById('mainContainer');
        if (!target || typeof MutationObserver === 'undefined') {
            return;
        }
        var observer = new MutationObserver(function (mutations) {
            for (var i = 0; i < mutations.length; i++) {
                if (mutations[i].addedNodes && mutations[i].addedNodes.length > 0) {
                    decorateVideoCards(target);
                    break;
                }
            }
        });
        observer.observe(target, { childList: true, subtree: true });
    }

    function run() {
        decorateWatchPage();
        decorateVideoCards(document);
        observeDynamicRows();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', run);
    } else {
        run();
    }
})();
