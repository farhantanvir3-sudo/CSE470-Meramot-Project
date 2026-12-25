<div
    x-show="activeField === '{{ $field }}' && dropdownOpen && (modelSuggestions.length > 0 || isAppliance || isRubbish)"
    x-cloak
    @click.away="if (activeField === '{{ $field }}') closeDropdown()"
    class="absolute left-0 right-0 top-full mt-1 z-40 rounded-[18px] border border-[var(--tile-border-idle)] dark:border-[var(--border)] bg-white dark:bg-[var(--card)] shadow-xl overflow-hidden"
>
    <div x-show="isAppliance" class="px-3.5 py-2.5 bg-rose-50 dark:bg-rose-950/40 text-rose-800 dark:text-rose-200 text-[11px] font-medium flex items-center gap-2">
        <i class="fa-solid fa-circle-info shrink-0"></i>
        <span>Large home appliances (fridges, AC, washing machines) are not supported.</span>
    </div>

    <div x-show="isRubbish && !isAppliance" class="px-3.5 py-2.5 bg-amber-50 dark:bg-amber-950/40 text-amber-900 dark:text-amber-200 text-[11px] font-medium flex items-center gap-2">
        <i class="fa-solid fa-circle-info shrink-0"></i>
        <span>Please enter a valid consumer electronic device brand or model.</span>
    </div>

    <div x-show="modelSuggestions.length > 0 && !isAppliance && !isRubbish" class="divide-y divide-slate-100 dark:divide-[var(--border)]">
        <template x-for="(sug, idx) in modelSuggestions" :key="'{{ $field }}-' + idx">
            <button
                type="button"
                @mousedown.prevent="pickSuggestion(sug)"
                @mouseenter="highlightedIndex = idx"
                :class="highlightedIndex === idx ? 'bg-slate-100 dark:bg-[var(--mint-200)]' : 'bg-white dark:bg-[var(--card)] hover:bg-slate-50 dark:hover:bg-[var(--mint-100)]'"
                class="w-full px-3.5 py-2 text-left flex items-start gap-2.5 transition"
            >
                <i class="fa-solid fa-magnifying-glass text-[11px] text-slate-400 dark:text-[var(--muted-foreground)] mt-1 shrink-0"></i>
                <div class="min-w-0 flex-1">
                    <div class="text-xs font-semibold text-slate-900 dark:text-[var(--foreground)] truncate" x-text="((sug.brand || '') + ' ' + (sug.model || '')).trim()"></div>
                    <div x-show="sug.specs" class="text-[11px] text-slate-500 dark:text-[var(--muted-foreground)] truncate mt-0.5" x-text="sug.specs"></div>
                </div>
            </button>
        </template>
        <div class="px-3.5 py-2 bg-slate-50 dark:bg-[var(--mint-100)] flex items-center justify-between text-[11px]">
            <button
                type="button"
                @mousedown.prevent="searchDeeper()"
                class="font-semibold text-[var(--accent-dark)] hover:underline"
                x-text="deeperSearch ? 'Search again' : 'Not listed? Search deeper'"
            ></button>
            <button type="button" @mousedown.prevent="closeDropdown()" class="text-slate-500 dark:text-[var(--muted-foreground)] hover:text-slate-700 dark:hover:text-[var(--foreground)]">
                Close
            </button>
        </div>
    </div>
</div>
