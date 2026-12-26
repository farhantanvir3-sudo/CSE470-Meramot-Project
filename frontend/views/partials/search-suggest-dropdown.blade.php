{{-- Shared Live Search Typeahead Dropdown (used by header desktop, header mobile, and spare-parts catalog search) --}}
<div
    x-show="open && ((!(query && query.trim().length >= 2) && (recentSearches.length > 0 || (Array.isArray(trendingChips) && trendingChips.length > 0))) || loading || hasResults || (query && query.trim().length >= 2 && fetchedOnce))"
    x-cloak
    x-transition.opacity.duration.120ms
    @keydown.escape.window="if (open) close()"
    role="listbox"
    aria-label="Search suggestions"
    class="absolute left-0 right-0 top-full mt-2 z-[95] rounded-[22px] bg-[#f7fef4] dark:bg-[#141e18] text-slate-900 dark:text-[var(--foreground)] border border-[var(--tile-border-idle)] dark:border-[var(--border)] shadow-2xl overflow-hidden max-h-[70vh] overflow-y-auto"
>
    {{-- Empty-query Focus State: User/Demo Recent Searches + Trending Quick-Chips --}}
    <template x-if="!(query && query.trim().length >= 2) && (recentSearches.length > 0 || (Array.isArray(trendingChips) && trendingChips.length > 0))">
        <div class="py-1.5">
            <template x-if="recentSearches.length > 0">
                <div>
                    <div class="px-3.5 py-1.5 flex items-center justify-between gap-2 border-b border-emerald-900/10 dark:border-[var(--border)] bg-emerald-50/40 dark:bg-[var(--mint-100)]/60">
                        <span class="text-[10px] font-semibold uppercase tracking-wider text-emerald-900/75 dark:text-emerald-300/80"
                              x-text="window.MeramotI18n ? window.MeramotI18n.t('recently_viewed', 'Recent Searches') : 'Recent Searches'"></span>
                        <button type="button"
                                @mousedown.prevent.stop="clearAllRecent()"
                                class="text-[11px] font-medium text-slate-500 dark:text-[var(--muted-foreground)] hover:text-emerald-900 dark:hover:text-[#39ff7a] transition cursor-pointer"
                                x-text="window.MeramotI18n ? window.MeramotI18n.t('clear_recent_searches', 'Clear all') : 'Clear all'"></button>
                    </div>
                    <div class="p-1.5 space-y-0.5">
                        <template x-for="(item, idx) in recentSearches" :key="'recent-' + (item.normalized || item.label)">
                            <div :class="isItemActive('recent', idx) ? 'bg-[#14532d]/10 dark:bg-[#39ff7a]/15 ring-1 ring-[#14532d]/35 dark:ring-[#39ff7a]/55' : 'hover:bg-emerald-50/75 dark:hover:bg-[#39ff7a]/10'"
                                 class="flex items-center justify-between gap-2 rounded-xl px-3 py-2 transition">
                                <a :href="item.href"
                                   :data-recent-search-query="item.label"
                                   data-no-prefetch="true"
                                   @click="selectRecentItem(item)"
                                   class="flex items-center gap-2.5 min-w-0 flex-1 text-left text-xs sm:text-sm font-medium text-slate-800 dark:text-[var(--foreground)]">
                                    <svg class="h-3.5 w-3.5 shrink-0 text-slate-400 dark:text-[var(--muted-foreground)]" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                        <circle cx="12" cy="12" r="9"/>
                                        <polyline points="12 7 12 12 15.5 14"/>
                                    </svg>
                                    <span class="truncate" x-text="item.label"></span>
                                </a>
                                <button type="button"
                                        @mousedown.prevent.stop="removeRecent(item.label)"
                                        :aria-label="'Remove recent search ' + item.label"
                                        class="inline-flex h-6 w-6 shrink-0 items-center justify-center rounded text-[11px] text-slate-400 dark:text-[var(--muted-foreground)] hover:bg-slate-200/70 hover:text-slate-700 transition cursor-pointer">
                                    ✕
                                </button>
                            </div>
                        </template>
                    </div>
                </div>
            </template>

            <template x-if="Array.isArray(trendingChips) && trendingChips.length > 0">
                <div class="px-3.5 pt-2 pb-2.5 bg-emerald-50/30 dark:bg-[var(--mint-100)]/40" :class="recentSearches.length > 0 ? 'border-t border-emerald-900/10 dark:border-[var(--border)]' : ''">
                    <div class="flex items-center justify-between gap-2 mb-1.5">
                        <span class="text-[10px] font-semibold uppercase tracking-wider text-emerald-900/75 dark:text-emerald-300/80">Trending Searches</span>
                        <span class="hidden sm:inline text-[10px] text-slate-400 dark:text-[var(--muted-foreground)]">Esc to close</span>
                    </div>
                    <div class="flex flex-wrap gap-1.5">
                        <template x-for="(chip, idx) in trendingChips" :key="'trending-' + chip">
                            <a :href="trendingUrl(chip)"
                               @click="selectRecentItem({ label: chip })"
                               :class="isItemActive('trending', idx) ? 'bg-[#14532d] dark:bg-[#39ff7a] text-white dark:text-[#07190d] border-[#14532d] dark:border-[#39ff7a] shadow-sm' : 'bg-white dark:bg-[var(--mint-100)] text-emerald-900 dark:text-[var(--foreground)] border-emerald-900/20 dark:border-[var(--tile-border-idle)] hover:bg-emerald-100 dark:hover:bg-[var(--mint-200)]'"
                               class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-full border text-[11px] font-semibold transition">
                                <i class="fa-solid fa-magnifying-glass text-[9px] opacity-70" aria-hidden="true"></i>
                                <span x-text="chip"></span>
                            </a>
                        </template>
                    </div>
                </div>
            </template>
        </div>
    </template>

    <template x-if="(query && query.trim().length >= 2) && loading && !hasResults">
        <div class="px-4 py-3 text-xs text-slate-500 dark:text-[var(--muted-foreground)] flex items-center gap-2">
            <span class="inline-block w-3 h-3 rounded-full border-2 border-emerald-700 dark:border-[#39ff7a] border-t-transparent animate-spin"></span>
            <span>Searching Meramot catalog...</span>
        </div>
    </template>

    <template x-if="!loading && fetchedOnce && !hasResults">
        <div class="px-4 py-3 text-xs text-slate-600 dark:text-[var(--muted-foreground)] flex items-center justify-between gap-2">
            <span>No quick matches found for "<strong x-text="query.trim()"></strong>".</span>
            <span class="text-emerald-800 dark:text-[#39ff7a] font-semibold shrink-0">Press Enter for full search →</span>
        </div>
    </template>

    <div class="flex flex-col">
        {{-- Matching Fixed Packages --}}
        <template x-if="packages.length > 0">
            <div
                :class="primarySection === 'packages' ? 'order-1' : 'order-4 border-t border-emerald-900/10 dark:border-[var(--border)]'"
                class="py-1.5 meramot-suggest-tint"
            >
                <div class="px-3.5 py-1 text-[10px] font-semibold uppercase tracking-wider text-emerald-900/70 dark:text-emerald-300/80">
                    Fixed Service Packages
                </div>
                <div class="px-1.5 space-y-0.5">
                    <template x-for="(pkg, idx) in packages" :key="'pkg-' + pkg.id + '-' + idx">
                        <a
                            :href="pkg.url"
                            @click="close()"
                            :class="isItemActive('pkg', idx) ? 'bg-[#14532d]/10 dark:bg-[#39ff7a]/15 ring-1 ring-[#14532d]/35 dark:ring-[#39ff7a]/55' : 'hover:bg-emerald-50/75 dark:hover:bg-[#39ff7a]/10'"
                            class="flex items-center justify-between gap-3 rounded-xl px-3 py-2 transition text-left"
                        >
                            <div class="min-w-0">
                                <div class="text-xs sm:text-sm font-bold text-slate-900 dark:text-[var(--foreground)] truncate" x-text="pkg.title"></div>
                                <div class="text-[11px] text-slate-500 dark:text-[var(--muted-foreground)] truncate">
                                    <span x-text="pkg.device_category"></span> · Flat-rate service
                                </div>
                            </div>
                            <span class="text-xs font-semibold text-emerald-900 dark:text-[#39ff7a] shrink-0 tabular-nums">
                                ৳<span x-text="Number(pkg.fixed_price || 0).toLocaleString()"></span>
                            </span>
                        </a>
                    </template>
                </div>
            </div>
        </template>

        {{-- Matching Categories --}}
        <template x-if="categories.length > 0">
            <div
                :class="primarySection === 'shops' || primarySection === 'packages' ? 'order-2' : 'order-1'"
                class="px-3 pt-2.5 pb-2 border-b border-emerald-900/10 dark:border-[var(--border)] meramot-suggest-tint"
            >
                <div class="text-[10px] font-semibold uppercase tracking-wider text-emerald-900/70 dark:text-emerald-300/80 mb-1.5">
                    Categories
                </div>
                <div class="flex flex-wrap gap-1.5">
                    <template x-for="(cat, idx) in categories" :key="'cat-' + idx">
                        <a
                            :href="cat.url"
                            @click="close()"
                            :class="isItemActive('cat', idx) ? 'bg-[#14532d] dark:bg-[#39ff7a] text-white dark:text-[#07190d] border-[#14532d] dark:border-[#39ff7a] shadow-sm' : 'bg-white dark:bg-[var(--mint-100)] text-emerald-900 dark:text-[var(--foreground)] border-emerald-900/20 dark:border-[var(--tile-border-idle)] hover:bg-emerald-100 dark:hover:bg-[var(--mint-200)]'"
                            class="inline-flex items-center gap-1 px-3 py-1 rounded-full border text-[11px] font-semibold transition"
                        >
                            <span x-text="cat.label"></span>
                        </a>
                    </template>
                </div>
            </div>
        </template>

        {{-- Matching Spare Parts --}}
        <template x-if="parts.length > 0">
            <div
                :class="primarySection === 'shops' || primarySection === 'packages' ? 'order-3' : 'order-2'"
                class="py-1.5"
            >
                <div class="px-3.5 py-1 text-[10px] font-semibold uppercase tracking-wider text-emerald-900/70 dark:text-emerald-300/80">
                    Spare Parts
                </div>
                <div class="px-1.5 space-y-0.5">
                    <template x-for="(part, idx) in parts" :key="'part-' + part.slug + '-' + idx">
                        <a
                            :href="part.url"
                            @click="close()"
                            :class="isItemActive('part', idx) ? 'bg-[#14532d]/10 dark:bg-[#39ff7a]/15 ring-1 ring-[#14532d]/35 dark:ring-[#39ff7a]/55' : 'hover:bg-emerald-50/75 dark:hover:bg-[#39ff7a]/10'"
                            class="flex items-center gap-3 rounded-xl px-3 py-2 transition text-left"
                        >
                            <img
                                :src="part.image_url || '/images/meramot.svg'"
                                :alt="part.title"
                                class="w-9 h-9 rounded-xl object-contain bg-slate-50 border border-slate-200 shrink-0 p-0.5"
                                loading="lazy"
                                onerror="this.style.display='none'"
                            >
                            <div class="min-w-0 flex-1">
                                <div class="text-xs sm:text-sm font-bold text-slate-900 dark:text-[var(--foreground)] truncate" x-text="part.title"></div>
                                <div class="text-[11px] text-slate-500 dark:text-[var(--muted-foreground)] truncate">
                                    <span x-text="part.brand"></span>
                                    <template x-if="part.brand && part.part_category">
                                        <span> · </span>
                                    </template>
                                    <span x-text="part.part_category"></span>
                                </div>
                            </div>
                            <span class="text-xs font-semibold text-emerald-900 dark:text-[#39ff7a] shrink-0 tabular-nums">
                                ৳<span x-text="Number(part.price || 0).toLocaleString()"></span>
                            </span>
                        </a>
                    </template>
                </div>
            </div>
        </template>

        {{-- Matching Repair Shops --}}
        <template x-if="shops.length > 0">
            <div
                :class="primarySection === 'shops' ? 'order-1' : (primarySection === 'packages' ? 'order-4 border-t border-emerald-900/10 dark:border-[var(--border)]' : 'order-3 border-t border-emerald-900/10 dark:border-[var(--border)]')"
                class="py-1.5"
            >
                <div class="px-3.5 py-1 text-[10px] font-semibold uppercase tracking-wider text-emerald-900/70 dark:text-emerald-300/80">
                    Verified Repair Shops
                </div>
                <div class="px-1.5 space-y-0.5">
                    <template x-for="(shop, idx) in shops" :key="'shop-' + shop.slug + '-' + idx">
                        <a
                            :href="shop.url"
                            @click="close()"
                            :class="isItemActive('shop', idx) ? 'bg-[#14532d]/10 dark:bg-[#39ff7a]/15 ring-1 ring-[#14532d]/35 dark:ring-[#39ff7a]/55' : 'hover:bg-emerald-50/75 dark:hover:bg-[#39ff7a]/10'"
                            class="flex items-center justify-between gap-3 rounded-xl px-3 py-2 transition text-left"
                        >
                            <div class="min-w-0">
                                <div class="text-xs sm:text-sm font-bold text-slate-900 dark:text-[var(--foreground)] truncate" x-text="shop.name"></div>
                                <div class="text-[11px] text-slate-500 dark:text-[var(--muted-foreground)] truncate">
                                    <span x-text="[shop.area, shop.city].filter(Boolean).join(', ')"></span>
                                </div>
                            </div>
                            <span class="text-[11px] font-bold text-amber-700 dark:text-amber-300 shrink-0">
                                ★ <span x-text="Number(shop.rating || 4.8).toFixed(1)"></span>
                            </span>
                        </a>
                    </template>
                </div>
            </div>
        </template>
    </div>

    {{-- Footer submit CTA --}}
    <template x-if="hasResults">
        <button
            type="button"
            @mousedown.prevent="submitParentForm($el)"
            class="w-full px-4 py-2 text-xs font-semibold text-emerald-900 dark:text-[#39ff7a] bg-emerald-50/70 dark:bg-[var(--mint-100)]/70 hover:bg-emerald-100/80 dark:hover:bg-[var(--mint-200)] border-t border-emerald-900/10 dark:border-[var(--border)] text-left flex items-center justify-between transition"
        >
            <span>See all results for "<span x-text="query.trim()"></span>"</span>
            <span x-text="scope === 'all' ? (primarySection === 'packages' ? 'Fixed Packages ↵' : (primarySection === 'shops' ? 'Repair Shops ↵' : 'Spare Parts ↵')) : 'Enter ↵'"></span>
        </button>
    </template>
</div>
