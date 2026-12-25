(function () {
    'use strict';

    if (window.MeramotConsoleMotion) return;

    const SPECULAR_SELECTOR = '.meramot-shop-tile, .meramot-console-tile, .meramot-btn-primary, .meramot-btn-secondary';
    const TILE_SELECTOR = '.meramot-shop-tile, .meramot-console-tile';
    const MAX_STAGGER_TILES = 8;
    const STAGGER_STEP_MS = 18;

    const prefersReducedMotion = () =>
        typeof window.matchMedia === 'function' &&
        window.matchMedia('(prefers-reduced-motion: reduce)').matches;

    const isLowEndDevice = () =>
        Boolean(window.__MERAMOT_LOW_END__) ||
        document.documentElement.classList.contains('meramot-low-end');

    const shouldSkipHeavyMotion = () =>
        isLowEndDevice() || prefersReducedMotion();

    const hasFineHoverPointer = () =>
        typeof window.matchMedia === 'function' &&
        window.matchMedia('(hover: hover) and (pointer: fine)').matches;

    let rafId = null;
    let pendingClientX = 0;
    let pendingClientY = 0;
    let activeTarget = null;
    let activeRect = null;
    let rectDirty = true;

    function flushSpecular() {
        rafId = null;
        if (!activeTarget || !activeTarget.isConnected) return;
        if (!activeRect || rectDirty) {
            activeRect = activeTarget.getBoundingClientRect();
            rectDirty = false;
        }
        if (!activeRect || activeRect.width <= 0 || activeRect.height <= 0) return;
        const x = Math.max(0, Math.min(activeRect.width, pendingClientX - activeRect.left));
        const y = Math.max(0, Math.min(activeRect.height, pendingClientY - activeRect.top));
        activeTarget.style.setProperty('--mx', x.toFixed(1) + 'px');
        activeTarget.style.setProperty('--my', y.toFixed(1) + 'px');
    }

    function initSpecularPointerTracking() {
        if (!hasFineHoverPointer() || shouldSkipHeavyMotion()) return;

        const markDirty = function () {
            rectDirty = true;
        };
        window.addEventListener('scroll', markDirty, { passive: true, capture: true });
        window.addEventListener('resize', markDirty, { passive: true });

        document.addEventListener('pointermove', function (ev) {
            if (ev.pointerType && ev.pointerType !== 'mouse' && ev.pointerType !== 'pen') return;
            const target = ev.target instanceof Element ? ev.target.closest(SPECULAR_SELECTOR) : null;
            if (!target) {
                if (activeTarget) {
                    activeTarget.style.removeProperty('--mx');
                    activeTarget.style.removeProperty('--my');
                    activeTarget = null;
                    activeRect = null;
                }
                return;
            }
            if (activeTarget !== target) {
                if (activeTarget) {
                    activeTarget.style.removeProperty('--mx');
                    activeTarget.style.removeProperty('--my');
                }
                activeTarget = target;
                activeRect = null;
                rectDirty = true;
            }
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
            if (activeTarget === target) {
                activeTarget = null;
                activeRect = null;
            }
        }, { capture: true, passive: true });
    }

    function animateTilesBatch(tiles, scopeEl, forceReflow) {
        if (!tiles.length) return;
        tiles.forEach(function (tile) {
            tile.dataset.consoleEntered = '1';
            tile.classList.remove('meramot-console-enter');
        });
        if (forceReflow && scopeEl) {
            void scopeEl.offsetWidth;
        }
        tiles.forEach(function (tile, idx) {
            tile.style.setProperty('--console-delay', (idx * STAGGER_STEP_MS) + 'ms');
            tile.classList.add('meramot-console-enter');
            const cleanup = function () {
                tile.classList.remove('meramot-console-enter');
                tile.style.removeProperty('--console-delay');
            };
            tile.addEventListener('animationend', cleanup, { once: true });
            window.setTimeout(cleanup, 480 + idx * STAGGER_STEP_MS);
        });
    }

    function applyEntrance(root) {
        if (shouldSkipHeavyMotion()) return;
        const scope = root && typeof root.querySelectorAll === 'function' ? root : document;
        const tiles = Array.from(scope.querySelectorAll(TILE_SELECTOR))
            .filter(function (tile) {
                return scope !== document || tile.dataset.consoleEntered !== '1';
            })
            .slice(0, MAX_STAGGER_TILES);
        if (!tiles.length) return;

        animateTilesBatch(tiles, scope === document ? null : scope, scope !== document);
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
                    behavior: shouldSkipHeavyMotion() ? 'auto' : 'smooth'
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
        if (shouldSkipHeavyMotion() || typeof MutationObserver !== 'function') return;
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
            if (!hasNewTiles || pendingTimer !== null) return;
            pendingTimer = window.requestAnimationFrame(function () {
                pendingTimer = null;
                if (isHomePath()) return;
                const freshTiles = Array.from(mainEl.querySelectorAll(TILE_SELECTOR))
                    .filter((t) => t.dataset.consoleEntered !== '1')
                    .slice(0, MAX_STAGGER_TILES);
                if (!freshTiles.length) return;
                animateTilesBatch(freshTiles, mainEl, true);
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
