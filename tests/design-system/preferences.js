'use strict';

// Read synchronously before CSS is requested. Storage may be disabled.
window.hffPreferences = {
    keys: {
        theme: ['system', 'light', 'dark'],
        density: ['comfortable', 'compact'],
        locale: ['en', 'fa'],
    },
    apply(key, value, persist = true) {
        if (!this.keys[key].includes(value)) value = this.keys[key][0];
        const root = document.documentElement;
        if (key === 'locale') {
            root.lang = value;
            root.dir = value === 'fa' ? 'rtl' : 'ltr';
        } else {
            root.dataset[key] = value;
        }
        if (persist) {
            try { localStorage.setItem('hff.prototype.' + key, value); } catch { /* Optional preference. */ }
        }
    },
};

for (const key of Object.keys(window.hffPreferences.keys)) {
    let value;
    try { value = localStorage.getItem('hff.prototype.' + key); } catch { /* Use the default. */ }
    window.hffPreferences.apply(key, value, false);
}
