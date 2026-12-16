'use strict';

(() => {
    const root = document.documentElement;
    if (!window.hffSetPreference) return;
    document.querySelectorAll('[data-hff-preference]').forEach(control => {
        const key = control.dataset.hffPreference;
        control.value = root.dataset[key];
        control.addEventListener('change', () => window.hffSetPreference(key, control.value));
    });
    document.querySelectorAll('[data-hff-enhanced]').forEach(element => { element.hidden = false; });

    const sidebar = document.querySelector('#hff-sidebar');
    const mobileMenu = document.querySelector('.hff-mobile-menu');
    const railToggle = document.querySelector('.hff-rail-toggle');
    if (sidebar && mobileMenu && railToggle) {
        const narrow = matchMedia('(max-width: 56rem)');
        const shell = document.querySelector('#hff-shell');
        const setMobile = expanded => {
            shell.dataset.menu = expanded ? 'open' : 'closed';
            mobileMenu.setAttribute('aria-expanded', String(expanded));
        };
        railToggle.setAttribute('aria-expanded', String(root.dataset.rail === 'expanded'));
        railToggle.addEventListener('click', () => {
            const expanded = root.dataset.rail !== 'expanded';
            window.hffSetPreference('rail', expanded ? 'expanded' : 'collapsed');
            railToggle.setAttribute('aria-expanded', String(expanded));
        });
        mobileMenu.addEventListener('click', () => {
            const opening = shell.dataset.menu !== 'open';
            setMobile(opening);
            if (opening) (sidebar.querySelector('[aria-current="page"]') || sidebar.querySelector('nav a')).focus();
        });
        narrow.addEventListener('change', event => {
            if (!event.matches) setMobile(false);
            else if (shell.dataset.menu !== 'open' && sidebar.contains(document.activeElement)) mobileMenu.focus();
        });
        shell.addEventListener('keydown', event => {
            if (event.key === 'Escape' && narrow.matches && shell.dataset.menu === 'open' &&
                (sidebar.contains(event.target) || event.target === mobileMenu)) {
                setMobile(false);
                mobileMenu.focus();
            }
        });
    }

    document.querySelectorAll('.hff-preferences').forEach(panel => {
        panel.addEventListener('keydown', event => {
            if (event.key === 'Escape' && panel.open) {
                panel.open = false;
                panel.querySelector('summary').focus();
            }
        });
    });

    const passwordToggle = document.querySelector('#hff-password-toggle');
    if (passwordToggle) {
        const password = document.querySelector('#password');
        passwordToggle.addEventListener('click', () => {
            const reveal = password.type === 'password';
            password.type = reveal ? 'text' : 'password';
            passwordToggle.setAttribute('aria-pressed', String(reveal));
        });
    }
    const login = document.querySelector('.hff-login-form');
    if (login) {
        const submit = login.querySelector('button[type="submit"]');
        const status = document.querySelector('#hff-login-status');
        login.addEventListener('submit', event => {
            if (login.dataset.busy === 'true') {
                event.preventDefault();
                return;
            }
            login.dataset.busy = 'true';
            submit.setAttribute('aria-disabled', 'true');
            status.textContent = status.dataset.pending;
        });
        window.addEventListener('pageshow', () => {
            delete login.dataset.busy;
            submit.removeAttribute('aria-disabled');
            status.textContent = '';
        });
    }
    const error = document.querySelector('[data-hff-login-error]');
    if (error) error.focus();
})();
