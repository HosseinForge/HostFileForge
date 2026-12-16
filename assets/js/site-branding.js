'use strict';

(() => {
    const logo = document.querySelector('[data-default-logo]');
    if (logo) {
        function restore() {
            if (logo.getAttribute('src') !== logo.dataset.defaultLogo) logo.src = logo.dataset.defaultLogo;
        }
        logo.addEventListener('error', restore);
        if (logo.complete && !logo.naturalWidth) restore();
    }

    const icon = document.getElementById('site-icon');
    if (icon?.dataset.icon) {
        const probe = new Image();
        probe.referrerPolicy = 'no-referrer';
        probe.addEventListener('load', () => { icon.href = icon.dataset.icon; }, {once: true});
        probe.src = icon.dataset.icon;
    }
})();
