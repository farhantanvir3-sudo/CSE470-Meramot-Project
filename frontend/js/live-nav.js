(function () {
    'use strict';

    if (window.MeramotLiveNav) return;

    const controllers = new Map();
    const debounceTimers = new WeakMap();

    function injectStyles() {
        if (document.getElementById('meramot-live-nav-styles')) return;
        const style = document.createElement('style');
        style.id = 'meramot-live-nav-styles';
        style.textContent = `
            [data-live-region].meramot-live-loading {
                position: relative;
                opacity: 0.72;
                transform: scale(0.996);
                pointer-events: none;
                transition: opacity 180ms cubic-bezier(0.22, 1, 0.36, 1), transform 180ms cubic-bezier(0.22, 1, 0.36, 1);
            }
            [data-live-region].meramot-live-loading::before {
                content: '';
                position: absolute;
                top: 0;
                left: 0;
                right: 0;
                height: 3px;
                z-index: 40;
                background: linear-gradient(90deg, transparent, #14532d, #10b981, transparent);
                background-size: 50% 100%;
                animation: meramotLiveSlide 0.85s cubic-bezier(0.22, 1, 0.36, 1) infinite;
                border-radius: 9999px;
                box-shadow: 0 0 10px rgba(20, 83, 45, 0.32);
            }
            .dark [data-live-region].meramot-live-loading::before {
                background: linear-gradient(90deg, transparent, #39ff7a, #4ade80, transparent);
                box-shadow: 0 0 14px rgba(57, 255, 122, 0.65);
            }
            @keyframes meramotLiveSlide {
                0% { background-position: -60% 0; }
                100% { background-position: 160% 0; }
            }
            @media (prefers-reduced-motion: reduce) {
                [data-live-region].meramot-live-loading {
                    transform: none;
                }
            }
        `;
        document.head.appendChild(style);
    }

    function showToast(message, type) {
        if (!message) return;
        window.dispatchEvent(new CustomEvent('meramot-toast', {
            detail: { message: message, type: type || 'success' }
        }));
    }

    function resolveTargetRegions(regionEl, explicitSync) {
        const ids = [];
        if (explicitSync) {
            explicitSync.split(',').map((s) => s.trim()).filter(Boolean).forEach((id) => {
                if (!ids.includes(id)) ids.push(id);
            });
        }
        if (regionEl) {
            const ownId = regionEl.getAttribute('data-live-region');
            if (ownId && !ids.includes(ownId)) ids.unshift(ownId);
        }
        return ids;
    }

    function captureFocusState(regionEl) {
        const active = document.activeElement;
        if (!active || !regionEl || !regionEl.contains(active)) return null;
        if (!['INPUT', 'TEXTAREA', 'SELECT'].includes(active.tagName)) return null;
        const name = active.getAttribute('name');
        if (!name) return null;
        let selStart = null;
        let selEnd = null;
        try {
            if (typeof active.selectionStart === 'number') {
                selStart = active.selectionStart;
                selEnd = active.selectionEnd;
            }
        } catch (e) {}
        return { name, tagName: active.tagName, selStart, selEnd };
    }

    function restoreFocusState(regionEl, focusState) {
        if (!focusState || !regionEl) return;
        const selector = focusState.tagName.toLowerCase() + '[name="' + CSS.escape(focusState.name) + '"]';
        const target = regionEl.querySelector(selector);
        if (!target) return;
        try {
            target.focus({ preventScroll: true });
            if (focusState.selStart !== null && typeof target.setSelectionRange === 'function') {
                target.setSelectionRange(focusState.selStart, focusState.selEnd ?? focusState.selStart);
            }
        } catch (e) {}
    }

    function swapFromDocument(doc, regionIds, primaryEl) {
        let swappedAny = false;
        const focusState = captureFocusState(primaryEl);

        regionIds.forEach((id) => {
            const current = document.querySelector('[data-live-region="' + CSS.escape(id) + '"]');
            const incoming = doc.querySelector('[data-live-region="' + CSS.escape(id) + '"]');
            if (!current || !incoming) return;

            current.innerHTML = incoming.innerHTML;
            current.classList.remove('meramot-live-loading');
            swappedAny = true;

            if (window.MeramotAdminColFilters && typeof window.MeramotAdminColFilters.init === 'function') {
                window.MeramotAdminColFilters.init(current);
            }

            if (window.MeramotInputGuard && typeof window.MeramotInputGuard.applyFieldAttributes === 'function') {
                window.MeramotInputGuard.applyFieldAttributes(current);
            }

            if (window.MeramotI18n && typeof window.MeramotI18n.apply === 'function') {
                window.MeramotI18n.apply();
            }

            if (current === primaryEl && focusState) {
                restoreFocusState(current, focusState);
            }

            window.dispatchEvent(new CustomEvent('meramot:region-updated', {
                detail: { regionId: id, element: current }
            }));
        });

        return swappedAny;
    }

    function extractFlashFromDoc(doc) {
        const successBanner = doc.querySelector('main .bg-emerald-50 span, main .bg-emerald-50');
        if (successBanner && successBanner.textContent.trim()) {
            return { message: successBanner.textContent.trim(), type: 'success' };
        }
        const errBanner = doc.querySelector('main .bg-rose-50 span, main .bg-rose-50');
        if (errBanner && errBanner.textContent.trim()) {
            return { message: errBanner.textContent.trim(), type: 'error' };
        }
        return null;
    }

    async function visit(url, opts = {}) {
        injectStyles();

        const targetUrl = new URL(url, window.location.origin);
        let regionEl = opts.regionEl || null;
        if (!regionEl && opts.regionId) {
            regionEl = document.querySelector('[data-live-region="' + CSS.escape(opts.regionId) + '"]');
        }

        const regionIds = resolveTargetRegions(regionEl, opts.syncRegions || '');
        if (regionIds.length === 0) {
            window.location.assign(targetUrl.toString());
            return false;
        }

        const primaryId = regionIds[0];
        if (!regionEl) {
            regionEl = document.querySelector('[data-live-region="' + CSS.escape(primaryId) + '"]');
        }
        if (!regionEl) {
            window.location.assign(targetUrl.toString());
            return false;
        }

        if (controllers.has(primaryId)) {
            controllers.get(primaryId).abort();
        }
        const ctrl = new AbortController();
        controllers.set(primaryId, ctrl);

        regionIds.forEach((id) => {
            const el = document.querySelector('[data-live-region="' + CSS.escape(id) + '"]');
            if (el && !opts.silent) el.classList.add('meramot-live-loading');
        });

        try {
            const res = await fetch(targetUrl.toString(), {
                method: 'GET',
                headers: {
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-Meramot-Live': '1',
                    'Accept': 'text/html,application/xhtml+xml'
                },
                credentials: 'same-origin',
                signal: ctrl.signal
            });

            if (!res.ok) {
                if (!opts.silent) window.location.assign(targetUrl.toString());
                return false;
            }

            const finalUrl = new URL(res.url || targetUrl.toString(), window.location.origin);
            if (finalUrl.pathname !== window.location.pathname) {
                if (!opts.silent) window.location.assign(finalUrl.toString());
                return false;
            }

            const ctype = (res.headers.get('content-type') || '').toLowerCase();
            if (!ctype.includes('text/html')) {
                if (!opts.silent) window.location.assign(finalUrl.toString());
                return false;
            }

            const html = await res.text();
            const doc = new DOMParser().parseFromString(html, 'text/html');

            if (opts.pushState !== false) {
                window.history.pushState({ meramotLive: true, regionIds }, '', finalUrl.pathname + finalUrl.search + finalUrl.hash);
            }

            const swapped = swapFromDocument(doc, regionIds, regionEl);
            if (!swapped) {
                if (!opts.silent) window.location.assign(finalUrl.toString());
                return false;
            }

            return true;
        } catch (err) {
            if (err && err.name === 'AbortError') return false;
            if (!opts.silent) window.location.assign(targetUrl.toString());
            return false;
        } finally {
            regionIds.forEach((id) => {
                const el = document.querySelector('[data-live-region="' + CSS.escape(id) + '"]');
                if (el) el.classList.remove('meramot-live-loading');
            });
        }
    }

    async function submitPost(form) {
        injectStyles();
        const regionEl = form.closest('[data-live-region]');
        const syncAttr = form.getAttribute('data-live-sync') || '';
        const regionIds = resolveTargetRegions(regionEl, syncAttr);
        if (regionIds.length === 0) {
            form.submit();
            return;
        }

        const submitBtn = form.querySelector('button[type="submit"], input[type="submit"]');
        if (submitBtn) submitBtn.disabled = true;

        regionIds.forEach((id) => {
            const el = document.querySelector('[data-live-region="' + CSS.escape(id) + '"]');
            if (el) el.classList.add('meramot-live-loading');
        });

        try {
            const res = await fetch(form.action || window.location.href, {
                method: 'POST',
                headers: {
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-Meramot-Live': '1',
                    'Accept': 'text/html,application/xhtml+xml'
                },
                body: new FormData(form),
                credentials: 'same-origin'
            });

            if (!res.ok) {
                form.submit();
                return;
            }

            const finalUrl = new URL(res.url || window.location.href, window.location.origin);
            if (finalUrl.pathname !== window.location.pathname) {
                window.location.assign(finalUrl.toString());
                return;
            }

            const html = await res.text();
            const doc = new DOMParser().parseFromString(html, 'text/html');
            const swapped = swapFromDocument(doc, regionIds, regionEl);
            if (!swapped) {
                window.location.assign(finalUrl.toString());
                return;
            }

            const flash = extractFlashFromDoc(doc);
            if (flash) {
                showToast(flash.message, flash.type);
            }
        } catch (err) {
            form.submit();
        } finally {
            if (submitBtn) submitBtn.disabled = false;
            regionIds.forEach((id) => {
                const el = document.querySelector('[data-live-region="' + CSS.escape(id) + '"]');
                if (el) el.classList.remove('meramot-live-loading');
            });
        }
    }

    function buildGetFormUrl(form) {
        const rawAction = form.getAttribute('action') || window.location.pathname;
        const actionUrl = new URL(rawAction, window.location.origin);
        const fd = new FormData(form);
        const resultUrl = new URL(actionUrl.pathname + actionUrl.search, window.location.origin);

        // Remove keys controlled by this form before re-applying so unchecked boxes/cleared inputs clear properly
        const formKeys = new Set();
        Array.from(form.elements).forEach((el) => {
            if (el.name) formKeys.add(el.name);
        });
        formKeys.forEach((key) => {
            resultUrl.searchParams.delete(key);
        });

        // Also preserve active column filters on the current URL if form action has no query string
        if (!actionUrl.search) {
            const currentParams = new URLSearchParams(window.location.search);
            currentParams.forEach((v, k) => {
                if (!formKeys.has(k) && k !== 'page') {
                    resultUrl.searchParams.append(k, v);
                }
            });
        }

        for (const [k, v] of fd.entries()) {
            if (typeof v !== 'string') continue;
            const trimmed = v.trim();
            if (trimmed !== '') {
                resultUrl.searchParams.append(k, trimmed);
            }
        }

        resultUrl.searchParams.delete('page');
        return resultUrl;
    }

    function findTargetRegionForForm(form) {
        const explicitId = form.getAttribute('data-live-target');
        if (explicitId) {
            return document.querySelector('[data-live-region="' + CSS.escape(explicitId) + '"]');
        }
        return form.closest('[data-live-region]');
    }

    function shouldInterceptGetForm(form) {
        if (!form || form.dataset.live === 'off') return false;
        const method = (form.getAttribute('method') || 'GET').toUpperCase();
        if (method !== 'GET') return false;
        const regionEl = findTargetRegionForForm(form);
        if (!regionEl) return false;
        const actionUrl = new URL(form.getAttribute('action') || window.location.href, window.location.origin);
        return actionUrl.origin === window.location.origin && actionUrl.pathname === window.location.pathname;
    }

    document.addEventListener('submit', function (ev) {
        const form = ev.target;
        if (!(form instanceof HTMLFormElement)) return;

        if (form.dataset.livePost === 'true') {
            ev.preventDefault();
            submitPost(form);
            return;
        }

        if (shouldInterceptGetForm(form)) {
            ev.preventDefault();
            const regionEl = findTargetRegionForForm(form);
            const url = buildGetFormUrl(form);
            visit(url.toString(), { regionEl, syncRegions: form.getAttribute('data-live-sync') || '' });
        }
    });

    document.addEventListener('input', function (ev) {
        const input = ev.target;
        if (!(input instanceof HTMLInputElement)) return;
        if (!['text', 'search', ''].includes((input.type || '').toLowerCase())) return;
        if (input.closest('.admin-col-popover')) return;
        if (input.closest('[x-data^="meramotTypeahead"]')) return;
        if (input.dataset.liveDebounce === 'off') return;

        const form = input.form;
        if (!form || form.dataset.liveDebounce === 'off' || !shouldInterceptGetForm(form)) return;

        const existing = debounceTimers.get(form);
        if (existing) clearTimeout(existing);

        debounceTimers.set(form, setTimeout(() => {
            const regionEl = findTargetRegionForForm(form);
            const url = buildGetFormUrl(form);
            visit(url.toString(), { regionEl, syncRegions: form.getAttribute('data-live-sync') || '' });
        }, 360));
    });

    document.addEventListener('change', function (ev) {
        const target = ev.target;
        if (!(target instanceof HTMLElement)) return;
        if (target.closest('.admin-col-popover')) return;
        if (target.dataset.liveAuto === 'off') return;
        if (!['SELECT', 'INPUT'].includes(target.tagName)) return;
        if (target.tagName === 'INPUT' && !['checkbox', 'radio'].includes((target.type || '').toLowerCase())) return;

        const form = target.form;
        if (!form || form.dataset.liveAuto === 'off' || !shouldInterceptGetForm(form)) return;

        const regionEl = findTargetRegionForForm(form);
        const url = buildGetFormUrl(form);
        visit(url.toString(), { regionEl, syncRegions: form.getAttribute('data-live-sync') || '' });
    });

    document.addEventListener('click', function (ev) {
        if (ev.defaultPrevented) return;
        if (ev.metaKey || ev.ctrlKey || ev.shiftKey || ev.altKey || ev.button !== 0) return;

        const anchor = ev.target instanceof Element ? ev.target.closest('a[href]') : null;
        if (!anchor) return;
        if (anchor.target === '_blank' || anchor.hasAttribute('download') || anchor.dataset.live === 'off') return;

        const rawHref = anchor.getAttribute('href') || '';
        if (!rawHref || rawHref.startsWith('#') || rawHref.startsWith('javascript:')) return;

        const regionEl = anchor.closest('[data-live-region]');
        if (!regionEl) return;

        let linkUrl;
        try {
            linkUrl = new URL(anchor.href, window.location.origin);
        } catch (e) {
            return;
        }
        if (linkUrl.origin !== window.location.origin || linkUrl.pathname !== window.location.pathname) return;
        if (linkUrl.hash && linkUrl.search === window.location.search) return;

        const isPagination = Boolean(
            anchor.closest('nav[role="navigation"], .pagination') ||
            anchor.getAttribute('rel') === 'prev' ||
            anchor.getAttribute('rel') === 'next'
        );
        const isExplicit = anchor.hasAttribute('data-live-link');
        const label = (anchor.textContent || '').trim().toLowerCase();
        const isFilterReset = linkUrl.search === '' && (label === 'reset' || label === 'clear' || label === 'all' || label.includes('clear filter'));
        const isSamePageFilter = linkUrl.search !== '';

        if (!isPagination && !isExplicit && !isSamePageFilter && !isFilterReset) return;

        ev.preventDefault();
        visit(linkUrl.toString(), {
            regionEl,
            syncRegions: anchor.getAttribute('data-live-sync') || ''
        });
    });

    window.addEventListener('popstate', function () {
        const firstRegion = document.querySelector('[data-live-region]');
        if (!firstRegion) return;
        const allIds = Array.from(document.querySelectorAll('[data-live-region]'))
            .map((el) => el.getAttribute('data-live-region'))
            .filter(Boolean);
        visit(window.location.href, {
            regionEl: firstRegion,
            syncRegions: allIds.join(','),
            pushState: false
        });
    });

    window.MeramotLiveNav = { visit, submitPost };
})();
