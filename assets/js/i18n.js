'use strict';

const FilmBaz = (() => {
    const catalog = JSON.parse(document.getElementById('filmbaz-translations')?.textContent || '{}');
    const locale = document.documentElement.lang === 'fa' ? 'fa' : 'en';

    function t(key, parameters = {}) {
        const message = Object.hasOwn(catalog, key) ? catalog[key] : key;
        return message.replace(/\{([A-Za-z0-9_]+)\}/g, (original, name) =>
            Object.hasOwn(parameters, name) ? String(parameters[name]) : original);
    }

    function number(value, options) {
        return new Intl.NumberFormat(locale, options).format(value);
    }

    function date(value, options) {
        return new Intl.DateTimeFormat(locale, {calendar: 'gregory', ...options}).format(value);
    }

    return Object.freeze({t, number, date, locale});
})();
