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

    function decorateWatchPage() {
        var translator = window.CUSTOM_PLATFORM_TRANSLATOR;
        if (!translator) {
            return;
        }
        var heading = document.querySelector('#videoTitle, .videoTitle, h1');
        if (!heading || document.querySelector('.custom-platform-translator-badge--watch[data-mounted="1"]')) {
            return;
        }
        var badge = createBadge(String(translator), true);
        badge.setAttribute('data-mounted', '1');
        heading.insertAdjacentElement('afterend', badge);
    }

    function decorateVideoCards() {
        var cards = document.querySelectorAll('.YouPHPFlix2 .thumbsImage, .galleryVideo .thumbsImage, .videosDetails .thumbsImage');
        cards.forEach(function (card) {
            if (card.querySelector('.custom-platform-translator-badge--card')) {
                return;
            }
            var dataTranslator = card.getAttribute('data-translator');
            if (!dataTranslator) {
                var container = card.closest('.galleryVideo, .carousel-cell, .videosDetails') || card.parentElement;
                var text = container ? (container.getAttribute('data-description') || container.textContent || '') : '';
                var match = text.match(TRANSLATOR_REGEX);
                if (match && match[1]) {
                    dataTranslator = match[1].trim();
                }
            }
            if (dataTranslator && dataTranslator.length <= 60) {
                card.appendChild(createBadge(dataTranslator, false));
            }
        });
    }

    function run() {
        decorateWatchPage();
        decorateVideoCards();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', run);
    } else {
        run();
    }
})();
