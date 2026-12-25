(function () {
    'use strict';

    if (window.MeramotConsoleMotion) return;

    const SPECULAR_SELECTOR = '.meramot-shop-tile, .meramot-console-tile, .meramot-btn-primary, .meramot-btn-secondary';
    const TILE_SELECTOR = '.meramot-shop-tile, .meramot-console-tile';
    const MAX_STAGGER_TILES = 12;
    const STAGGER_STEP_MS = 28;

    const prefersReducedMotion = () =>
        typeof window.matchMedia === 'function' &&
        window.matchMedia('(prefers-reduced-motion: reduce)').matches;

    const hasFineHoverPointer = () =>
        typeof window.matchMedia === 'function' &&
        window.matchMedia('(hover: hover) and (pointer: fine)').matches;

    let rafId = null;
    let pendingTarget = null;
    let pendingClientX = 0;
    let pendingClientY = 0;
    let activeTarget = null;

    function flushSpecular() {
        rafId = null;
        if (!pendingTarget || !pendingTarget.isConnected) return;
        const rect = pendingTarget.getBoundingClientRect();
        if (rect.width <= 0 || rect.height <= 0) return;
        const x = Math.max(0, Math.min(rect.width, pendingClientX - rect.left));
        const y = Math.max(0, Math.min(rect.height, pendingClientY - rect.top));
        pendingTarget.style.setProperty('--mx', x.toFixed(1) + 'px');
        pendingTarget.style.setProperty('--my', y.toFixed(1) + 'px');
    }

    function initSpecularPointerTracking() {
        if (!hasFineHoverPointer() || prefersReducedMotion()) return;

        document.addEventListener('pointermove', function (ev) {
            if (ev.pointerType && ev.pointerType !== 'mouse' && ev.pointerType !== 'pen') return;
            const target = ev.target instanceof Element ? ev.target.closest(SPECULAR_SELECTOR) : null;
            if (!target) {
                if (activeTarget) {
                    activeTarget.style.removeProperty('--mx');
                    activeTarget.style.removeProperty('--my');
                    activeTarget = null;
                }
                return;
            }
            if (activeTarget && activeTarget !== target) {
                activeTarget.style.removeProperty('--mx');
                activeTarget.style.removeProperty('--my');
            }
            activeTarget = target;
            pendingTarget = target;
            pendingClientX = ev.clientX;
            pendingClientY = ev.clientY;
            if (rafId === null) {
                rafId = window.requestAnimationFrame(flushSpecular);
            }
        }, { passive: true });

        document.addEventListener('pointerleave', function (ev) {
            const target = ev.target instanceof Element ? ev.target.closest(SPECULAR_SELECTOR) : null;
            if (!target) return;
            target.style.removeProperty('--mx');
            target.style.removeProperty('--my');
            if (activeTarget === target) activeTarget = null;
        }, { capture: true, passive: true });
    }

    function applyEntrance(root) {
        if (prefersReducedMotion()) return;
        const scope = root && typeof root.querySelectorAll === 'function' ? root : document;
        const tiles = Array.from(scope.querySelectorAll(TILE_SELECTOR)).slice(0, MAX_STAGGER_TILES);
        if (!tiles.length) return;

        tiles.forEach(function (tile, idx) {
            if (tile.dataset.consoleEntered === '1' && scope === document) return;
            tile.dataset.consoleEntered = '1';
            tile.style.setProperty('--console-delay', (idx * STAGGER_STEP_MS) + 'ms');
            tile.classList.remove('meramot-console-enter');
            // Force reflow only when re-triggering on a swapped live region
            if (scope !== document) {
                void tile.offsetWidth;
            }
            tile.classList.add('meramot-console-enter');

            const cleanup = function () {
                tile.classList.remove('meramot-console-enter');
                tile.style.removeProperty('--console-delay');
            };
            tile.addEventListener('animationend', cleanup, { once: true });
            window.setTimeout(cleanup, 650 + idx * STAGGER_STEP_MS);
        });
    }

    function initKeyboardFocusScroll() {
        document.addEventListener('focusin', function (ev) {
            const target = ev.target instanceof Element ? ev.target.closest(TILE_SELECTOR) : null;
            if (!target) return;
            let isKeyboardFocus = true;
            try {
                isKeyboardFocus = target.matches(':focus-visible') ||
                    (ev.target instanceof Element && ev.target.matches(':focus-visible'));
            } catch (e) {}
            if (!isKeyboardFocus) return;
            try {
                target.scrollIntoView({
                    block: 'nearest',
                    inline: 'nearest',
                    behavior: prefersReducedMotion() ? 'auto' : 'smooth'
                });
            } catch (e) {}
        }, { passive: true });
    }

    function isHomePath(urlOverride) {
        try {
            if (urlOverride) {
                const parsed = new URL(urlOverride, window.location.origin);
                return parsed.pathname === '/';
            }
        } catch (e) {}
        return window.location.pathname === '/';
    }

    initSpecularPointerTracking();
    initKeyboardFocusScroll();

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', function () {
            applyEntrance(document);
        }, { once: true });
    } else {
        applyEntrance(document);
    }

    window.addEventListener('meramot:region-updated', function (ev) {
        const regionEl = ev && ev.detail && ev.detail.element ? ev.detail.element : document;
        applyEntrance(regionEl);
    });

    window.addEventListener('meramot-softnav-complete', function (ev) {
        const targetUrl = ev && ev.detail && ev.detail.url ? ev.detail.url : null;
        if (isHomePath(targetUrl)) return;
        const mainEl = document.getElementById('meramot-main-content');
        if (mainEl) {
            applyEntrance(mainEl);
        }
    });

    window.addEventListener('meramot:tab-changed', function (ev) {
        if (isHomePath()) return;
        const scope = ev && ev.detail && ev.detail.element
            ? ev.detail.element
            : document.getElementById('meramot-main-content');
        if (scope) {
            applyEntrance(scope);
        }
    });

    function initNonHomeDomSwapObserver() {
        if (prefersReducedMotion() || typeof MutationObserver !== 'function') return;
        const mainEl = document.getElementById('meramot-main-content');
        if (!mainEl) return;

        let pendingTimer = null;
        const observer = new MutationObserver(function (mutations) {
            if (isHomePath()) return;
            let hasNewTiles = false;
            for (const mutation of mutations) {
                if (!mutation.addedNodes || !mutation.addedNodes.length) continue;
                for (const node of mutation.addedNodes) {
                    if (!(node instanceof Element)) continue;
                    if (node.matches(TILE_SELECTOR) || node.querySelector(TILE_SELECTOR)) {
                        hasNewTiles = true;
                        break;
                    }
                }
                if (hasNewTiles) break;
            }
            if (!hasNewTiles) return;
            if (pendingTimer !== null) return;
            pendingTimer = window.requestAnimationFrame(function () {
                pendingTimer = null;
                if (isHomePath()) return;
                const freshTiles = Array.from(mainEl.querySelectorAll(TILE_SELECTOR))
                    .filter((t) => t.dataset.consoleEntered !== '1')
                    .slice(0, MAX_STAGGER_TILES);
                if (!freshTiles.length) return;
                freshTiles.forEach(function (tile, idx) {
                    tile.dataset.consoleEntered = '1';
                    tile.style.setProperty('--console-delay', (idx * STAGGER_STEP_MS) + 'ms');
                    tile.classList.remove('meramot-console-enter');
                    void tile.offsetWidth;
                    tile.classList.add('meramot-console-enter');
                    const cleanup = function () {
                        tile.classList.remove('meramot-console-enter');
                        tile.style.removeProperty('--console-delay');
                    };
                    tile.addEventListener('animationend', cleanup, { once: true });
                    window.setTimeout(cleanup, 650 + idx * STAGGER_STEP_MS);
                });
            });
        });
        observer.observe(mainEl, { childList: true, subtree: true });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initNonHomeDomSwapObserver, { once: true });
    } else {
        initNonHomeDomSwapObserver();
    }

    window.MeramotConsoleMotion = { applyEntrance };
})();
