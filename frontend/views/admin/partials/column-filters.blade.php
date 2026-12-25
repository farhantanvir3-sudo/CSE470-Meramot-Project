<style>
    .admin-col-th-btn {
        display: inline-flex;
        align-items: center;
        gap: 5px;
        max-width: 100%;
        padding: 3px 6px;
        margin: -3px -6px;
        border-radius: 6px;
        border: 1px solid transparent;
        background: transparent;
        color: inherit;
        font: inherit;
        text-transform: inherit;
        letter-spacing: inherit;
        cursor: pointer;
        transition: background-color 0.15s ease, border-color 0.15s ease, color 0.15s ease;
    }
    .admin-col-th-btn:hover {
        background-color: rgba(33, 76, 52, 0.08);
        border-color: rgba(33, 76, 52, 0.22);
        color: var(--foreground, #173626);
    }
    .admin-col-th-btn.is-active {
        background-color: rgba(33, 76, 52, 0.14);
        border-color: rgba(33, 76, 52, 0.45);
        color: var(--accent-dark, #163625);
    }
    .admin-col-th-icon {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        font-size: 9px;
        opacity: 0.65;
        flex-shrink: 0;
    }
    .admin-col-th-btn.is-active .admin-col-th-icon {
        opacity: 1;
        color: var(--accent-dark, #163625);
    }
    .admin-col-th-count {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        min-width: 15px;
        height: 15px;
        padding: 0 4px;
        border-radius: 9999px;
        background: var(--accent-dark, #163625);
        color: var(--accent-foreground, #ffffff);
        font-size: 9px;
        font-weight: 800;
        line-height: 1;
    }
    .admin-col-popover {
        position: fixed;
        z-index: 9999;
        width: 272px;
        max-width: calc(100vw - 20px);
        background: var(--card, #ffffff);
        color: var(--foreground, #173626);
        border: 1px solid var(--border, #d7e2d2);
        border-radius: 10px;
        box-shadow: 0 18px 40px -10px rgba(22, 54, 37, 0.28), 0 4px 12px rgba(0, 0, 0, 0.08);
        font-size: 12px;
        overflow: hidden;
    }
    .admin-col-check-row {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 8px;
        padding: 5px 8px;
        border-radius: 6px;
        cursor: pointer;
        user-select: none;
        transition: background-color 0.12s ease;
    }
    .admin-col-check-row:hover {
        background: var(--mint-100, #eef6ea);
    }
    .admin-col-tick-wrap {
        position: relative;
        width: 16px;
        height: 16px;
        flex-shrink: 0;
        display: inline-flex;
        align-items: center;
        justify-content: center;
    }
    .admin-col-tick-input {
        position: absolute;
        opacity: 0;
        width: 16px;
        height: 16px;
        margin: 0;
        cursor: pointer;
    }
    .admin-col-tick-box {
        width: 16px;
        height: 16px;
        border-radius: 4px;
        border: 1.5px solid #9ab39e;
        background: #ffffff;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        transition: all 0.12s ease;
        pointer-events: none;
    }
    .admin-col-tick-input:checked + .admin-col-tick-box {
        background: var(--accent-dark, #163625);
        border-color: var(--accent-dark, #163625);
    }
    .admin-col-tick-box svg {
        width: 11px;
        height: 11px;
        opacity: 0;
        color: var(--accent-foreground, #ffffff);
        transition: opacity 0.1s ease;
    }
    .admin-col-tick-input:checked + .admin-col-tick-box svg {
        opacity: 1;
    }
    .dark .admin-col-th-btn:hover {
        background-color: rgba(181, 228, 168, 0.12);
        border-color: rgba(181, 228, 168, 0.28);
        color: var(--foreground, #f0fde8);
    }
    .dark .admin-col-th-btn.is-active {
        background-color: rgba(181, 228, 168, 0.18);
        border-color: rgba(181, 228, 168, 0.48);
        color: var(--accent-dark, #b5e4a8);
    }
    .dark .admin-col-tick-box {
        background: #141c16;
        border-color: rgba(181, 228, 168, 0.35);
    }
    .dark .admin-col-popover {
        background: #141e18;
        border-color: rgba(74, 222, 128, 0.28);
        box-shadow: 0 20px 44px -10px rgba(0, 0, 0, 0.65), 0 4px 14px rgba(0, 0, 0, 0.35);
    }
    @media (max-width: 767px) {
        .admin-col-check-row {
            min-height: 36px;
            padding: 7px 10px;
        }
    }
    .admin-col-chips-bar {
        position: relative;
        z-index: 30;
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        gap: 6px;
        margin-bottom: 10px;
        padding: 7px 10px;
        border-radius: 14px;
        border: 1px solid var(--tile-border-idle, #d7e2d2);
        background: var(--mint-100, #e4f3df);
        font-size: 11px;
    }
</style>

<script>
(function () {
    if (window.__meramotAdminColFiltersInit) return;
    window.__meramotAdminColFiltersInit = true;

    const SKIP_LABELS = new Set([
        '',
        'action',
        'actions',
        'governance & storefront',
        'governance action',
        'verify / reject / delete',
    ]);

    let activePopover = null;
    let activeCleanup = null;

    function normalizeText(raw) {
        return String(raw || '')
            .replace(/\s+/g, ' ')
            .trim();
    }

    function parseJsonAttr(el, attr, fallback) {
        const raw = el.getAttribute(attr);
        if (!raw) return fallback;
        try {
            const parsed = JSON.parse(raw);
            return parsed ?? fallback;
        } catch (e) {
            return fallback;
        }
    }

    function closePopover() {
        if (activePopover && activePopover.parentNode) {
            activePopover.parentNode.removeChild(activePopover);
        }
        activePopover = null;
        if (typeof activeCleanup === 'function') {
            activeCleanup();
            activeCleanup = null;
        }
    }

    function positionPopover(popover, anchorEl) {
        const rect = anchorEl.getBoundingClientRect();
        const popRect = popover.getBoundingClientRect();
        const pad = 8;
        let top = rect.bottom + 6;
        if (top + popRect.height > window.innerHeight - pad) {
            const above = rect.top - popRect.height - 6;
            top = above >= pad ? above : Math.max(pad, window.innerHeight - popRect.height - pad);
        }
        let left = rect.left;
        if (left + popRect.width > window.innerWidth - pad) {
            left = Math.max(pad, rect.right - popRect.width);
        }
        left = Math.max(pad, Math.min(left, window.innerWidth - popRect.width - pad));
        popover.style.top = Math.round(top) + 'px';
        popover.style.left = Math.round(left) + 'px';
    }

    function escapeHtml(str) {
        return String(str)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function getCellValue(td) {
        if (!td) return '';
        const explicit = td.getAttribute('data-filter-value');
        if (explicit !== null) return normalizeText(explicit);
        return normalizeText(td.textContent || '');
    }

    function getCellTokens(td) {
        if (!td) return [];
        const tokensAttr = td.getAttribute('data-filter-tokens');
        if (tokensAttr) {
            return tokensAttr
                .split('|')
                .map((s) => normalizeText(s))
                .filter(Boolean);
        }
        const val = getCellValue(td);
        return val ? [val] : [];
    }

    function parseSortNumber(str) {
        const cleaned = String(str || '').replace(/[৳,\s]/g, '');
        const match = cleaned.match(/^-?\d+(\.\d+)?/);
        return match ? parseFloat(match[0]) : null;
    }

    function attachTableFilters(table, tableIdx) {
        if (table.dataset.colFiltersReady === '1') return;
        const thead = table.querySelector('thead');
        const tbody = table.querySelector('tbody');
        if (!thead || !tbody) return;

        const headerRows = thead.querySelectorAll('tr');
        if (headerRows.length === 0) return;
        const headerCells = Array.from(headerRows[headerRows.length - 1].children).filter(
            (el) => el.tagName === 'TH'
        );
        if (headerCells.length === 0) return;

        table.dataset.colFiltersReady = '1';
        const isServerMode = table.getAttribute('data-server-filter-table') === 'true';
        const actionUrl = table.getAttribute('data-filter-action') || window.location.pathname;

        const mountContainer = table.closest('.overflow-x-auto') || table;
        if (mountContainer.previousElementSibling && mountContainer.previousElementSibling.classList.contains('admin-col-chips-bar')) {
            mountContainer.previousElementSibling.remove();
        }
        const chipsBar = document.createElement('div');
        chipsBar.className = 'admin-col-chips-bar hidden';
        mountContainer.parentNode.insertBefore(chipsBar, mountContainer);

        function navigateServer(targetUrl) {
            closePopover();
            const liveRegion = table.closest('[data-live-region]');
            if (liveRegion && window.MeramotLiveNav && typeof window.MeramotLiveNav.visit === 'function') {
                window.MeramotLiveNav.visit(targetUrl, { regionEl: liveRegion });
                return;
            }
            window.location.assign(targetUrl);
        }

        // Track client-side filter state per column
        const clientState = {
            filters: {}, // colIndex -> { search: '', selected: Set|null }
            sortCol: null,
            sortDir: null,
            emptyRow: null,
        };

        const dataRows = () =>
            Array.from(tbody.querySelectorAll('tr')).filter(
                (tr) => !tr.classList.contains('admin-col-empty-row') && !tr.querySelector('td[colspan]')
            );

        function buildServerUrl(mutator) {
            const url = new URL(actionUrl, window.location.origin);
            const currentParams = new URLSearchParams(window.location.search);
            currentParams.forEach((v, k) => url.searchParams.append(k, v));
            url.searchParams.delete('page');
            mutator(url.searchParams);
            return url.toString();
        }

        function refreshServerChipsAndButtons() {
            const params = new URLSearchParams(window.location.search);
            const sortCol = params.get('sort_col') || '';
            const sortDir = params.get('sort_dir') || '';
            const chips = [];

            headerCells.forEach((th) => {
                const btn = th.querySelector('.admin-col-th-btn');
                if (!btn) return;
                const searchParam = th.getAttribute('data-col-search-param') || '';
                const checkParam = th.getAttribute('data-col-check-param') || '';
                const sortKey = th.getAttribute('data-col-sort-key') || '';
                const label = th.getAttribute('data-col-label') || normalizeText(th.textContent);

                const activeSearch = searchParam ? normalizeText(th.getAttribute('data-col-search-value') || params.get(searchParam) || '') : '';
                const selectedArr = parseJsonAttr(th, 'data-col-selected', []);
                const optionsArr = parseJsonAttr(th, 'data-col-options', []);
                const optionLabelMap = {};
                optionsArr.forEach((o) => {
                    optionLabelMap[String(o.value)] = String(o.label || o.value);
                });

                let count = 0;
                if (activeSearch) {
                    count++;
                    chips.push({
                        text: label + ': "' + activeSearch + '"',
                        onRemove: () => {
                            navigateServer(
                                buildServerUrl((sp) => {
                                    sp.delete(searchParam);
                                })
                            );
                        },
                    });
                }
                if (Array.isArray(selectedArr) && selectedArr.length > 0) {
                    count += selectedArr.length;
                    selectedArr.forEach((val) => {
                        const valStr = String(val);
                        chips.push({
                            text: label + ': ' + (optionLabelMap[valStr] || valStr),
                            onRemove: () => {
                                navigateServer(
                                    buildServerUrl((sp) => {
                                        const remaining = sp.getAll(checkParam + '[]').filter((x) => x !== valStr);
                                        const remainingPlain = sp.getAll(checkParam).filter((x) => x !== valStr);
                                        sp.delete(checkParam + '[]');
                                        sp.delete(checkParam);
                                        remaining.concat(remainingPlain).forEach((x) => sp.append(checkParam + '[]', x));
                                    })
                                );
                            },
                        });
                    });
                }
                const isSorted = sortKey && sortCol === sortKey;
                if (isSorted) {
                    count++;
                    chips.push({
                        text: 'Sort ' + label + ': ' + (sortDir === 'desc' ? 'Z→A' : 'A→Z'),
                        onRemove: () => {
                            navigateServer(
                                buildServerUrl((sp) => {
                                    sp.delete('sort_col');
                                    sp.delete('sort_dir');
                                })
                            );
                        },
                    });
                }

                btn.classList.toggle('is-active', count > 0);
                const badge = btn.querySelector('.admin-col-th-count');
                if (badge) {
                    badge.textContent = count > 0 ? String(count) : '';
                    badge.classList.toggle('hidden', count === 0);
                }
            });

            renderChipsBar(chips, null, () => {
                navigateServer(
                    buildServerUrl((sp) => {
                        headerCells.forEach((th) => {
                            const searchP = th.getAttribute('data-col-search-param');
                            const checkP = th.getAttribute('data-col-check-param');
                            if (searchP) sp.delete(searchP);
                            if (checkP) {
                                sp.delete(checkP + '[]');
                                sp.delete(checkP);
                            }
                        });
                        sp.delete('sort_col');
                        sp.delete('sort_dir');
                    })
                );
            });
        }

        function collectClientColumnOptions(colIndex) {
            const counts = new Map();
            dataRows().forEach((tr) => {
                const td = tr.children[colIndex];
                const tokens = getCellTokens(td);
                const seenInRow = new Set();
                tokens.forEach((tok) => {
                    if (seenInRow.has(tok)) return;
                    seenInRow.add(tok);
                    counts.set(tok, (counts.get(tok) || 0) + 1);
                });
            });
            return Array.from(counts.entries())
                .sort((a, b) => a[0].localeCompare(b[0]))
                .map(([value, count]) => ({ value, label: value, count }));
        }

        function applyClientFiltersAndSort() {
            const rows = dataRows();
            let visibleCount = 0;

            rows.forEach((tr) => {
                let show = true;
                for (const [colIdxStr, state] of Object.entries(clientState.filters)) {
                    const colIdx = parseInt(colIdxStr, 10);
                    const td = tr.children[colIdx];
                    const cellText = getCellValue(td).toLowerCase();
                    const tokens = getCellTokens(td);

                    if (state.search) {
                        const needle = state.search.toLowerCase();
                        const tokenHit = tokens.some((t) => t.toLowerCase().includes(needle));
                        if (!cellText.includes(needle) && !tokenHit) {
                            show = false;
                            break;
                        }
                    }

                    if (state.selected instanceof Set) {
                        if (state.selected.size === 0) {
                            show = false;
                            break;
                        }
                        const anyTick = tokens.some((t) => state.selected.has(t));
                        if (!anyTick) {
                            show = false;
                            break;
                        }
                    }
                }
                tr.style.display = show ? '' : 'none';
                if (show) visibleCount++;
            });

            if (clientState.sortCol !== null && clientState.sortDir) {
                const colIdx = clientState.sortCol;
                const dir = clientState.sortDir === 'desc' ? -1 : 1;
                const sorted = rows.slice().sort((rA, rB) => {
                    const aTxt = getCellValue(rA.children[colIdx]);
                    const bTxt = getCellValue(rB.children[colIdx]);
                    const aNum = parseSortNumber(aTxt);
                    const bNum = parseSortNumber(bTxt);
                    if (aNum !== null && bNum !== null && !Number.isNaN(aNum) && !Number.isNaN(bNum)) {
                        if (aNum !== bNum) return (aNum - bNum) * dir;
                    }
                    return aTxt.localeCompare(bTxt, undefined, { numeric: true, sensitivity: 'base' }) * dir;
                });
                sorted.forEach((r) => tbody.appendChild(r));
            }

            // Handle empty state row cleanly
            if (visibleCount === 0 && rows.length > 0) {
                if (!clientState.emptyRow) {
                    const emptyTr = document.createElement('tr');
                    emptyTr.className = 'admin-col-empty-row';
                    const emptyTd = document.createElement('td');
                    emptyTd.colSpan = headerCells.length;
                    emptyTd.className = 'px-4 py-6 text-center text-xs text-[var(--muted-foreground)]';
                    emptyTd.textContent = 'No rows match the selected column filters.';
                    emptyTr.appendChild(emptyTd);
                    clientState.emptyRow = emptyTr;
                }
                tbody.appendChild(clientState.emptyRow);
            } else if (clientState.emptyRow && clientState.emptyRow.parentNode) {
                clientState.emptyRow.parentNode.removeChild(clientState.emptyRow);
            }

            // Update header indicators and chips bar
            const chips = [];
            headerCells.forEach((th, idx) => {
                const btn = th.querySelector('.admin-col-th-btn');
                if (!btn) return;
                const label = th.getAttribute('data-col-label') || normalizeText(th.textContent);
                const state = clientState.filters[idx] || {};
                let count = 0;

                if (state.search) {
                    count++;
                    chips.push({
                        text: label + ': "' + state.search + '"',
                        onRemove: () => {
                            state.search = '';
                            applyClientFiltersAndSort();
                        },
                    });
                }
                if (state.selected instanceof Set) {
                    const allOpts = collectClientColumnOptions(idx);
                    if (state.selected.size < allOpts.length) {
                        count += Math.max(1, state.selected.size);
                        if (state.selected.size === 0) {
                            chips.push({
                                text: label + ': None',
                                onRemove: () => {
                                    state.selected = null;
                                    applyClientFiltersAndSort();
                                },
                            });
                        } else {
                            Array.from(state.selected).forEach((val) => {
                                chips.push({
                                    text: label + ': ' + val,
                                    onRemove: () => {
                                        state.selected.delete(val);
                                        if (state.selected.size === 0 || state.selected.size >= allOpts.length) {
                                            state.selected = null;
                                        }
                                        applyClientFiltersAndSort();
                                    },
                                });
                            });
                        }
                    } else {
                        state.selected = null;
                    }
                }
                if (clientState.sortCol === idx && clientState.sortDir) {
                    count++;
                    chips.push({
                        text: 'Sort ' + label + ': ' + (clientState.sortDir === 'desc' ? 'Z→A' : 'A→Z'),
                        onRemove: () => {
                            clientState.sortCol = null;
                            clientState.sortDir = null;
                            applyClientFiltersAndSort();
                        },
                    });
                }

                btn.classList.toggle('is-active', count > 0);
                const badge = btn.querySelector('.admin-col-th-count');
                if (badge) {
                    badge.textContent = count > 0 ? String(count) : '';
                    badge.classList.toggle('hidden', count === 0);
                }
            });

            const summaryText = rows.length > 0 && chips.length > 0 ? visibleCount + ' of ' + rows.length + ' shown' : null;
            renderChipsBar(chips, summaryText, () => {
                clientState.filters = {};
                clientState.sortCol = null;
                clientState.sortDir = null;
                applyClientFiltersAndSort();
            });
        }

        function renderChipsBar(chips, countLabel, onClearAll) {
            chipsBar.innerHTML = '';
            if (!chips || chips.length === 0) {
                chipsBar.classList.add('hidden');
                return;
            }
            chipsBar.classList.remove('hidden');

            const prefix = document.createElement('span');
            prefix.className = 'font-bold uppercase tracking-wider text-[10px] text-[var(--accent-dark)] mr-1';
            prefix.textContent = countLabel ? 'Filtered (' + countLabel + '):' : 'Active Filters:';
            chipsBar.appendChild(prefix);

            chips.forEach((chip) => {
                const span = document.createElement('span');
                span.className = 'inline-flex items-center gap-1.5 rounded-md border border-[var(--border)] bg-[var(--card)] px-2 py-0.5 text-[11px] font-semibold text-[var(--foreground)]';
                const labelEl = document.createElement('span');
                labelEl.textContent = chip.text;
                const xBtn = document.createElement('button');
                xBtn.type = 'button';
                xBtn.className = 'text-[var(--muted-foreground)] hover:text-rose-700 font-bold leading-none cursor-pointer';
                xBtn.setAttribute('aria-label', 'Remove filter ' + chip.text);
                xBtn.textContent = '×';
                xBtn.addEventListener('click', chip.onRemove);
                span.appendChild(labelEl);
                span.appendChild(xBtn);
                chipsBar.appendChild(span);
            });

            const clearBtn = document.createElement('button');
            clearBtn.type = 'button';
            clearBtn.className = 'ml-auto rounded border border-rose-200 bg-rose-50 px-2 py-0.5 text-[10px] font-bold text-rose-800 hover:bg-rose-100 cursor-pointer';
            clearBtn.textContent = 'Clear all';
            clearBtn.addEventListener('click', onClearAll);
            chipsBar.appendChild(clearBtn);
        }

        function openColumnPopover(th, colIndex, btnEl) {
            if (activePopover && activePopover.dataset.ownerId === btnEl.dataset.btnId) {
                closePopover();
                return;
            }
            closePopover();

            const label = th.getAttribute('data-col-label') || normalizeText(th.textContent);
            const searchParam = th.getAttribute('data-col-search-param') || '';
            const checkParam = th.getAttribute('data-col-check-param') || '';
            const sortKey = th.getAttribute('data-col-sort-key') || '';
            const allowSearch = isServerMode ? Boolean(searchParam) || !checkParam : true;

            const urlParams = new URLSearchParams(window.location.search);
            const options = isServerMode
                ? parseJsonAttr(th, 'data-col-options', [])
                : collectClientColumnOptions(colIndex);

            let draftSearch = isServerMode
                ? (searchParam ? (th.getAttribute('data-col-search-value') || urlParams.get(searchParam) || '') : '')
                : ((clientState.filters[colIndex] && clientState.filters[colIndex].search) || '');

            let draftSelected = null;
            if (isServerMode) {
                const pre = parseJsonAttr(th, 'data-col-selected', []);
                draftSelected = new Set(Array.isArray(pre) ? pre.map(String) : []);
            } else {
                const existingSet = clientState.filters[colIndex] && clientState.filters[colIndex].selected;
                draftSelected = existingSet instanceof Set
                    ? new Set(existingSet)
                    : new Set(options.map((o) => String(o.value)));
            }

            let draftSortDir = isServerMode
                ? (urlParams.get('sort_col') === sortKey ? (urlParams.get('sort_dir') || '') : '')
                : (clientState.sortCol === colIndex ? (clientState.sortDir || '') : '');

            const pop = document.createElement('div');
            pop.className = 'admin-col-popover';
            pop.dataset.ownerId = btnEl.dataset.btnId;

            const showSort = isServerMode ? Boolean(sortKey) : true;
            const showChecks = options.length > 0 && (!isServerMode || Boolean(checkParam));

            pop.innerHTML = `
                <div class="flex items-center justify-between px-3 py-2 border-b border-[var(--border)] bg-[var(--mint-100)]/70">
                    <span class="font-bold text-[11px] uppercase tracking-wider text-[var(--foreground)] truncate">${escapeHtml(label)}</span>
                    <button type="button" data-pop-close class="text-[var(--muted-foreground)] hover:text-[var(--foreground)] font-bold text-xs cursor-pointer" aria-label="Close filter">✕</button>
                </div>
                <div class="p-2.5 space-y-2.5">
                    ${allowSearch ? `
                        <div class="relative">
                            <input
                                type="text"
                                data-pop-search
                                value="${escapeHtml(draftSearch)}"
                                placeholder="${escapeHtml(isServerMode && !searchParam ? 'Filter options...' : 'Search ' + label.toLowerCase() + '...')}"
                                class="w-full rounded-md border border-[var(--border)] bg-white dark:bg-[var(--mint-100)] pl-7 pr-2.5 py-1.5 text-xs text-[var(--foreground)] placeholder:text-[var(--muted-foreground)] outline-none focus:border-[var(--accent-dark)]"
                            >
                            <i class="fa-solid fa-magnifying-glass text-[10px] text-[var(--muted-foreground)] absolute left-2.5 top-1/2 -translate-y-1/2 pointer-events-none"></i>
                        </div>
                    ` : ''}
                    ${showSort ? `
                        <div class="grid grid-cols-2 gap-1.5 text-[11px]">
                            <button type="button" data-pop-sort="asc" class="rounded border px-2 py-1 font-bold transition cursor-pointer ${draftSortDir === 'asc' ? 'bg-[var(--accent-dark)] text-[var(--accent-foreground)] border-[var(--accent-dark)]' : 'bg-[var(--mint-100)] text-[var(--foreground)] border-[var(--border)] hover:bg-[var(--mint-200)]'}">
                                <i class="fa-solid fa-arrow-up-a-z mr-1"></i>Asc
                            </button>
                            <button type="button" data-pop-sort="desc" class="rounded border px-2 py-1 font-bold transition cursor-pointer ${draftSortDir === 'desc' ? 'bg-[var(--accent-dark)] text-[var(--accent-foreground)] border-[var(--accent-dark)]' : 'bg-[var(--mint-100)] text-[var(--foreground)] border-[var(--border)] hover:bg-[var(--mint-200)]'}">
                                <i class="fa-solid fa-arrow-down-z-a mr-1"></i>Desc
                            </button>
                        </div>
                    ` : ''}
                    ${showChecks ? `
                        <div class="space-y-1">
                            <div class="flex items-center justify-between text-[10px] font-bold px-0.5">
                                <span class="text-[var(--muted-foreground)] uppercase tracking-wider">Values</span>
                                <span class="flex items-center gap-2">
                                    <button type="button" data-pop-select-all class="text-[var(--accent-dark)] hover:underline cursor-pointer">Select all</button>
                                    <button type="button" data-pop-clear-checks class="text-rose-700 dark:text-rose-400 hover:underline cursor-pointer">Clear</button>
                                </span>
                            </div>
                            <div data-pop-list class="max-h-44 overflow-y-auto space-y-0.5 pr-0.5"></div>
                        </div>
                    ` : ''}
                    <div class="flex items-center justify-between gap-2 pt-1.5 border-t border-[var(--border)]">
                        <button type="button" data-pop-reset class="rounded border border-[var(--border)] bg-[var(--mint-100)] px-2.5 py-1 text-[11px] font-bold text-[var(--muted-foreground)] hover:text-[var(--foreground)] cursor-pointer">Clear</button>
                        ${isServerMode
                            ? '<button type="button" data-pop-apply class="rounded bg-[var(--accent-dark)] px-3.5 py-1 text-[11px] font-bold text-[var(--accent-foreground)] hover:opacity-90 cursor-pointer">Apply</button>'
                            : '<button type="button" data-pop-done class="rounded bg-[var(--accent-dark)] px-3.5 py-1 text-[11px] font-bold text-[var(--accent-foreground)] hover:opacity-90 cursor-pointer">Done</button>'
                        }
                    </div>
                </div>
            `;

            document.body.appendChild(pop);
            activePopover = pop;

            const searchInput = pop.querySelector('[data-pop-search]');
            const listEl = pop.querySelector('[data-pop-list]');

            function renderChecklist() {
                if (!listEl) return;
                const filterTerm = searchInput ? normalizeText(searchInput.value).toLowerCase() : '';
                const visibleOpts = options.filter((opt) => {
                    if (!filterTerm) return true;
                    return String(opt.label || opt.value).toLowerCase().includes(filterTerm);
                });

                listEl.innerHTML = '';
                if (visibleOpts.length === 0) {
                    const empty = document.createElement('div');
                    empty.className = 'py-3 text-center text-[11px] text-[var(--muted-foreground)]';
                    empty.textContent = 'No matching values';
                    listEl.appendChild(empty);
                    return;
                }

                visibleOpts.forEach((opt) => {
                    const valStr = String(opt.value);
                    const lblStr = String(opt.label || opt.value);
                    const row = document.createElement('label');
                    row.className = 'admin-col-check-row';

                    const left = document.createElement('span');
                    left.className = 'flex items-center gap-2 min-w-0 flex-1';

                    const tickWrap = document.createElement('span');
                    tickWrap.className = 'admin-col-tick-wrap';

                    const cb = document.createElement('input');
                    cb.type = 'checkbox';
                    cb.className = 'admin-col-tick-input';
                    cb.value = valStr;
                    cb.checked = draftSelected.has(valStr);

                    const box = document.createElement('span');
                    box.className = 'admin-col-tick-box';
                    box.innerHTML = '<svg viewBox="0 0 12 12" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><polyline points="2.2 6.3 4.8 8.9 9.8 3.2"></polyline></svg>';

                    tickWrap.appendChild(cb);
                    tickWrap.appendChild(box);

                    const textSpan = document.createElement('span');
                    textSpan.className = 'truncate text-[11px] font-medium text-[var(--foreground)]';
                    textSpan.textContent = lblStr;

                    left.appendChild(tickWrap);
                    left.appendChild(textSpan);
                    row.appendChild(left);

                    if (typeof opt.count === 'number') {
                        const cnt = document.createElement('span');
                        cnt.className = 'text-[10px] font-mono text-[var(--muted-foreground)] shrink-0';
                        cnt.textContent = String(opt.count);
                        row.appendChild(cnt);
                    }

                    cb.addEventListener('change', () => {
                        if (cb.checked) {
                            draftSelected.add(valStr);
                        } else {
                            draftSelected.delete(valStr);
                        }
                        if (!isServerMode) {
                            clientState.filters[colIndex] = clientState.filters[colIndex] || {};
                            clientState.filters[colIndex].selected =
                                draftSelected.size >= options.length ? null : new Set(draftSelected);
                            applyClientFiltersAndSort();
                        }
                    });

                    listEl.appendChild(row);
                });
            }

            renderChecklist();
            positionPopover(pop, btnEl);

            if (searchInput) {
                setTimeout(() => searchInput.focus(), 10);
                searchInput.addEventListener('input', () => {
                    draftSearch = searchInput.value;
                    renderChecklist();
                    if (!isServerMode) {
                        clientState.filters[colIndex] = clientState.filters[colIndex] || {};
                        clientState.filters[colIndex].search = normalizeText(draftSearch);
                        applyClientFiltersAndSort();
                    }
                });
                searchInput.addEventListener('keydown', (ev) => {
                    if (ev.key === 'Enter' && isServerMode) {
                        ev.preventDefault();
                        applyServer();
                    }
                });
            }

            function applyServer() {
                const targetUrl = buildServerUrl((sp) => {
                    if (searchParam) {
                        const clean = normalizeText(draftSearch);
                        if (clean) sp.set(searchParam, clean);
                        else sp.delete(searchParam);
                    }
                    if (checkParam) {
                        sp.delete(checkParam + '[]');
                        sp.delete(checkParam);
                        Array.from(draftSelected).forEach((v) => sp.append(checkParam + '[]', v));
                    }
                    if (sortKey) {
                        if (draftSortDir) {
                            sp.set('sort_col', sortKey);
                            sp.set('sort_dir', draftSortDir);
                        } else if (sp.get('sort_col') === sortKey) {
                            sp.delete('sort_col');
                            sp.delete('sort_dir');
                        }
                    }
                });
                navigateServer(targetUrl);
            }

            pop.querySelectorAll('[data-pop-sort]').forEach((sBtn) => {
                sBtn.addEventListener('click', () => {
                    const dir = sBtn.getAttribute('data-pop-sort');
                    draftSortDir = draftSortDir === dir ? '' : dir;
                    if (isServerMode) {
                        applyServer();
                    } else {
                        clientState.sortCol = draftSortDir ? colIndex : null;
                        clientState.sortDir = draftSortDir || null;
                        applyClientFiltersAndSort();
                        closePopover();
                    }
                });
            });

            const selAllBtn = pop.querySelector('[data-pop-select-all]');
            if (selAllBtn) {
                selAllBtn.addEventListener('click', () => {
                    options.forEach((o) => draftSelected.add(String(o.value)));
                    renderChecklist();
                    if (!isServerMode) {
                        clientState.filters[colIndex] = clientState.filters[colIndex] || {};
                        clientState.filters[colIndex].selected = null;
                        applyClientFiltersAndSort();
                    }
                });
            }

            const clrChecksBtn = pop.querySelector('[data-pop-clear-checks]');
            if (clrChecksBtn) {
                clrChecksBtn.addEventListener('click', () => {
                    draftSelected.clear();
                    renderChecklist();
                    if (!isServerMode) {
                        clientState.filters[colIndex] = clientState.filters[colIndex] || {};
                        clientState.filters[colIndex].selected = new Set();
                        applyClientFiltersAndSort();
                    }
                });
            }

            const resetBtn = pop.querySelector('[data-pop-reset]');
            if (resetBtn) {
                resetBtn.addEventListener('click', () => {
                    draftSearch = '';
                    draftSelected.clear();
                    draftSortDir = '';
                    if (isServerMode) {
                        applyServer();
                    } else {
                        delete clientState.filters[colIndex];
                        if (clientState.sortCol === colIndex) {
                            clientState.sortCol = null;
                            clientState.sortDir = null;
                        }
                        applyClientFiltersAndSort();
                        closePopover();
                    }
                });
            }

            const applyBtn = pop.querySelector('[data-pop-apply]');
            if (applyBtn) applyBtn.addEventListener('click', applyServer);

            const doneBtn = pop.querySelector('[data-pop-done]');
            if (doneBtn) doneBtn.addEventListener('click', closePopover);

            const closeBtn = pop.querySelector('[data-pop-close]');
            if (closeBtn) closeBtn.addEventListener('click', closePopover);

            function onOutsideClick(ev) {
                if (!pop.contains(ev.target) && !btnEl.contains(ev.target)) {
                    closePopover();
                }
            }
            function onKeyDown(ev) {
                if (ev.key === 'Escape') closePopover();
            }
            function onResizeOrScroll() {
                if (activePopover === pop) {
                    positionPopover(pop, btnEl);
                }
            }

            setTimeout(() => {
                document.addEventListener('mousedown', onOutsideClick);
                document.addEventListener('keydown', onKeyDown);
                window.addEventListener('resize', onResizeOrScroll);
            }, 0);

            activeCleanup = () => {
                document.removeEventListener('mousedown', onOutsideClick);
                document.removeEventListener('keydown', onKeyDown);
                window.removeEventListener('resize', onResizeOrScroll);
            };
        }

        headerCells.forEach((th, colIndex) => {
            if (th.getAttribute('data-col-filter') === 'off') return;
            if (th.querySelector('input[type="checkbox"]')) return;
            const rawLabel = normalizeText(th.textContent);
            if (SKIP_LABELS.has(rawLabel.toLowerCase())) return;

            th.setAttribute('data-col-label', rawLabel);
            const btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'admin-col-th-btn';
            btn.dataset.btnId = 'col-' + tableIdx + '-' + colIndex;
            btn.setAttribute('aria-label', 'Filter ' + rawLabel);
            btn.innerHTML = `
                <span>${escapeHtml(rawLabel)}</span>
                <span class="admin-col-th-count hidden"></span>
                <span class="admin-col-th-icon"><i class="fa-solid fa-filter"></i></span>
            `;

            th.textContent = '';
            th.appendChild(btn);

            btn.addEventListener('click', (ev) => {
                ev.preventDefault();
                ev.stopPropagation();
                openColumnPopover(th, colIndex, btn);
            });
        });

        if (isServerMode) {
            refreshServerChipsAndButtons();
        }
    }

    function initAllAdminTables(root) {
        const scope = root && typeof root.querySelectorAll === 'function' ? root : document;
        const tables = Array.from(scope.querySelectorAll('table'));
        tables.forEach((table, idx) => attachTableFilters(table, Date.now() + '-' + idx));
    }

    window.MeramotAdminColFilters = { init: initAllAdminTables };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', () => initAllAdminTables(document));
    } else {
        initAllAdminTables(document);
    }
})();
</script>
