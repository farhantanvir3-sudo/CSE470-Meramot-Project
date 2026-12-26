@if(!empty($altCategorySuggestion))
    <div
        data-search-alt-prompt
        data-alt-section="{{ $altCategorySuggestion['section'] }}"
        class="mb-3 flex flex-wrap items-center justify-between gap-2.5 rounded-2xl border border-[var(--tile-border-idle)] bg-[var(--mint-50)] dark:bg-[#141e18] px-3.5 py-2.5 text-xs sm:text-[13px] shadow-sm"
    >
        <div class="flex min-w-0 items-center gap-2.5">
            <span class="flex h-7 w-7 shrink-0 items-center justify-center rounded-full bg-[var(--mint-200)] text-[var(--accent-dark)]">
                <i class="fa-solid {{ $altCategorySuggestion['icon'] }} text-xs"></i>
            </span>
            <p class="min-w-0 leading-snug text-[var(--foreground)]">
                <strong class="font-semibold">{{ $altCategorySuggestion['question'] }}</strong>
                <span class="hidden sm:inline text-[var(--muted-foreground)]">
                    &nbsp;({{ number_format((int) $altCategorySuggestion['count']) }} matching)
                </span>
            </p>
        </div>
        <a
            href="{{ $altCategorySuggestion['url'] }}"
            class="meramot-btn-secondary shrink-0 whitespace-nowrap !px-3.5 !py-1.5 text-[11px] sm:text-xs font-semibold"
        >
            <span>{{ $altCategorySuggestion['cta_label'] }}</span>
            <i class="fa-solid fa-arrow-right text-[10px]"></i>
        </a>
    </div>
@endif
