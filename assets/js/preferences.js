'use strict';

(() => {
    const root = document.documentElement;
    const prefix = 'hff.preferences.' + (document.currentScript.dataset.install || '/') + '.';
    const choices = {theme: ['system', 'light', 'dark'], density: ['comfortable', 'compact'], rail: ['expanded', 'collapsed']};
    function set(key, value, persist = true) {
        if (!Object.hasOwn(choices, key)) return;
        const selected = choices[key].includes(value) ? value : choices[key][0];
        root.dataset[key] = selected;
        if (persist) {
            try { localStorage.setItem(prefix + key, selected); } catch { /* The preference still applies to this page. */ }
        }
    }
    for (const key of Object.keys(choices)) {
        let value;
        try { value = localStorage.getItem(prefix + key); } catch { /* Apply the default. */ }
        set(key, value, false);
    }
    window.hffSetPreference = set;
    root.classList.add('hff-enhanced');
})();
