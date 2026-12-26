@extends('layouts.app')

@section('title', 'Spare Parts Marketplace — Mobile, Laptop & PC Components | Meramot')

@section('content')
@php
    $locLabel = collect([$customerLocation['area'] ?? null, $customerLocation['city'] ?? 'Dhaka'])
        ->filter()
        ->unique()
        ->implode(', ') ?: 'your area';

    $currentQuery = request()->query();
    $buildFilterUrl = function (array $overrides = [], array $remove = ['page']) use ($currentQuery) {
        $merged = array_merge($currentQuery, $overrides);
        foreach ($remove as $rKey) {
            unset($merged[$rKey]);
        }
        $merged = array_filter($merged, fn ($v) => $v !== null && $v !== '' && $v !== 'All');
        $qs = http_build_query($merged);
        return url('/spare-parts') . ($qs ? ('?' . $qs) : '');
    };

    $selectedSubCategory = $selectedSubCategory ?? '';
    $selectedSubCategoryLabel = $selectedSubCategoryLabel ?? '';
    $withInstallationOnly = (bool) ($withInstallationOnly ?? false);
    $defaultSort = !empty($hasActiveSearchQuery) ? 'best_match' : (!empty($hasSearchContext) ? 'best_deal' : 'alphabetical');
    $hasActiveFilters = ($search !== '' || $selectedCategory !== 'All' || $selectedSubCategory !== '' || $selectedBrand !== 'All' || $deviceType !== 'all' || $selectedGroup !== '' || $wholesaleOnly || $specsOnly || $localOnly || $onSaleOnly || $withInstallationOnly || $sort !== $defaultSort);

    $sortOptions = !empty($hasActiveSearchQuery)
        ? [
            'best_match' => 'Best Match (Relevance)',
            'best_deal' => 'Sub Total: Low to High (Best Deal)',
            'lowest_price' => 'Price: Low to High (Sub Total)',
            'highest_price' => 'Price: High to Low (Sub Total)',
            'distance' => 'Distance: nearest first',
            'fastest_eta' => 'Fastest Delivery',
            'popular' => 'Top Sold',
            'wholesale' => 'Best Wholesale',
            'alphabetical' => 'Alphabetical: A–Z',
        ]
        : (!empty($hasSearchContext)
        ? [
            'best_deal' => 'Sub Total: Low to High (Best Deal)',
            'lowest_price' => 'Price: Low to High (Sub Total)',
            'highest_price' => 'Price: High to Low (Sub Total)',
            'distance' => 'Distance: nearest first',
            'fastest_eta' => 'Fastest Delivery',
            'popular' => 'Top Sold',
            'wholesale' => 'Best Wholesale',
            'alphabetical' => 'Alphabetical: A–Z',
        ]
        : [
            'alphabetical' => 'Alphabetical: A–Z',
            'best_deal' => 'Sub Total: Low to High (Best Deal)',
            'lowest_price' => 'Price: Low to High (Sub Total)',
            'highest_price' => 'Price: High to Low (Sub Total)',
            'distance' => 'Distance: nearest first',
            'fastest_eta' => 'Fastest Delivery',
            'popular' => 'Top Sold',
            'wholesale' => 'Best Wholesale',
        ]);
    $activeSortLabel = $sortOptions[$sort] ?? (!empty($hasActiveSearchQuery) ? 'Best Match (Relevance)' : ($hasSearchContext ? 'Sub Total: Low to High (Best Deal)' : 'Alphabetical: A–Z'));

    $authVendorProfileId = null;
    if (auth()->check() && auth()->user()->role === 'vendor') {
        $authVendorProfileId = \App\Models\VendorProfile::where('user_id', auth()->id())->value('id');
    }
@endphp

<div class="max-w-7xl mx-auto px-2.5 sm:px-6 lg:px-8 py-3 sm:py-6">
    {{-- Compact Breadcrumb & Header --}}
    <div class="flex flex-col sm:flex-row sm:items-end sm:justify-between gap-2 sm:gap-3 mb-2.5 sm:mb-4">
        <div class="min-w-0">
            <nav class="text-[11px] sm:text-xs font-medium text-[var(--muted-foreground)] mb-0.5 flex items-center gap-1.5 truncate">
                <a href="{{ url('/') }}" class="hover:underline" data-i18n="home_nav">Home</a>
                <span>/</span>
                <span class="text-[var(--foreground)] font-semibold" data-i18n="nav_spare_parts">Spare Parts</span>
                @if($selectedCategory !== 'All')
                    <span>/</span>
                    <span class="text-[var(--accent-dark)] font-bold truncate">{{ $selectedCategory }}</span>
                @endif
                @if($selectedSubCategoryLabel !== '')
                    <span>/</span>
                    <span class="text-[var(--foreground)] font-semibold truncate">{{ $selectedSubCategoryLabel }}</span>
                @endif
                @if($selectedBrand !== 'All')
                    <span>/</span>
                    <span class="text-[var(--foreground)] font-semibold truncate">{{ $selectedBrand }}</span>
                @endif
            </nav>
            <h1 class="text-lg sm:text-2xl font-bold tracking-tight text-[var(--foreground)] leading-tight" data-i18n="spare_parts_market">
                Spare Parts Marketplace
            </h1>
            <p class="hidden sm:block text-xs sm:text-sm text-[var(--muted-foreground)] mt-0.5" data-i18n="spare_parts_subtitle">
                Genuine replacement components and precision repair tools from verified workshops.
            </p>
        </div>

        @auth
            @if(auth()->user()->role === 'vendor')
                <div class="flex items-center gap-1.5 sm:gap-2 shrink-0">
                    <a href="{{ url('/orders') }}" data-no-soft-nav="true"
                       class="meramot-btn-secondary min-h-[38px] px-3 py-1.5 sm:px-3.5 sm:py-2 text-[11px] sm:text-xs font-semibold">
                        <i class="fa-solid fa-box text-[11px]"></i> My Orders
                    </a>
                    <a href="{{ route('vendor.dashboard', ['tab' => 'spare_parts']) }}" data-no-soft-nav="true"
                       class="meramot-btn-primary min-h-[38px] px-3 py-1.5 sm:px-4 sm:py-2 text-[11px] sm:text-xs font-semibold">
                        + List My Parts
                    </a>
                </div>
            @endif
        @endauth
    </div>

    <div data-live-region="spare-parts-catalog" class="min-w-0 max-w-full">
    {{-- Unified Sleek Filter & Location Control Card --}}
    <div x-data class="relative z-40 meramot-panel p-2.5 sm:p-3.5 mb-3 sm:mb-4 space-y-2 sm:space-y-2.5 select-none">

        {{-- Row 1: Search Input (Desktop/Tablet; Mobile uses global header search) + 1-Line Delivery Location Controls --}}
        <div class="flex flex-col lg:flex-row lg:items-center gap-2">
            {{-- Compact Search Form (Shown md+; mobile header already provides full-width spare-parts search) --}}
            <form action="{{ url('/spare-parts') }}" method="GET" class="hidden md:flex flex-1 items-center gap-1.5 min-w-0">
                <input type="hidden" name="src" value="search">
                @if($deviceType !== 'all')
                    <input type="hidden" name="device_type" value="{{ $deviceType }}">
                @endif
                @if($selectedCategory !== 'All')
                    <input type="hidden" name="part_category" value="{{ $selectedCategory }}">
                @endif
                @if($selectedSubCategory !== '')
                    <input type="hidden" name="sub_category" value="{{ $selectedSubCategory }}">
                @endif
                @if($selectedBrand !== 'All')
                    <input type="hidden" name="brand" value="{{ $selectedBrand }}">
                @endif
                @if($sort !== $defaultSort)
                    <input type="hidden" name="sort" value="{{ $sort }}">
                @endif
                @if($onSaleOnly)
                    <input type="hidden" name="on_sale" value="1">
                @endif
                @if($withInstallationOnly)
                    <input type="hidden" name="with_installation" value="1">
                @endif

                <div class="relative flex-1 min-w-0"
                     x-data="meramotTypeahead(@js($search ?? ''), 'spare-parts')"
                     @click.outside="close()">
                    <input type="text"
                           name="q"
                           value="{{ $search }}"
                           x-model="query"
                           autocomplete="off"
                           @input.debounce.180ms="fetchSuggestions()"
                           @focus="onFocus()"
                           @keydown.down.prevent="moveSelection(1)"
                           @keydown.up.prevent="moveSelection(-1)"
                           @keydown.enter="onEnter($event)"
                           @keydown.escape="close()"
                           placeholder="Search displays, batteries, laptop keyboards, SSDs, models..."
                           data-i18n-placeholder="search_parts_placeholder"
                           class="w-full h-9 sm:h-10 pl-3.5 pr-16 rounded-md bg-[var(--mint-50)] border border-[var(--border)] text-xs sm:text-sm text-[var(--foreground)] placeholder-[var(--muted-foreground)] focus:outline-none focus:ring-2 focus:ring-emerald-800">
                    <button type="button"
                            data-console-plain
                            x-show="query.trim().length > 0"
                            x-cloak
                            @click="clearQuery($event)"
                            aria-label="Clear search"
                            class="absolute right-9 sm:right-2.5 top-1/2 -translate-y-1/2 w-6 h-6 rounded-md bg-emerald-900/10 flex items-center justify-center text-[11px] font-semibold text-[var(--foreground)] hover:text-red-600 cursor-pointer"
                            title="Clear search">✕</button>
                    <button type="submit"
                            data-console-plain
                            @click="close()"
                            aria-label="Search Parts"
                            class="sm:hidden absolute right-1 top-1/2 -translate-y-1/2 w-7 h-7 rounded-md bg-[var(--accent-dark)] text-[var(--accent-foreground)] flex items-center justify-center text-xs hover:opacity-90 transition">
                        <i class="fa-solid fa-magnifying-glass text-[11px]"></i>
                    </button>
                    @include('partials.search-suggest-dropdown')
                </div>

                <button type="submit"
                        class="hidden sm:inline-flex meramot-btn-primary px-4 h-10 text-xs sm:text-sm font-semibold shrink-0"
                        data-i18n="search_parts_btn">
                    Search Parts
                </button>
            </form>

            {{-- Compact Single-Line Delivery Destination Bar (Never wraps awkwardly on mobile) --}}
            <div class="flex items-center justify-between sm:justify-end gap-1.5 min-w-0">
                <button type="button"
                        onclick="if(window.openMeramotLocationModal){window.openMeramotLocationModal();}"
                        class="min-w-0 flex-1 sm:flex-initial inline-flex items-center gap-1.5 h-8 sm:h-10 px-2.5 sm:px-3.5 rounded-md bg-[var(--mint-50)] border border-[var(--border)] text-[11px] sm:text-xs text-[var(--foreground)] hover:bg-[var(--mint-100)] transition">
                    <i class="fa-solid fa-location-dot text-[var(--accent-dark)] text-xs shrink-0"></i>
                    <span class="text-[var(--muted-foreground)] hidden md:inline shrink-0" data-i18n="deliver_to">Deliver to:</span>
                    <strong class="font-semibold text-[var(--foreground)] truncate max-w-[165px] sm:max-w-[200px]" id="spActiveLocationLabel">{{ $locLabel }}</strong>
                    <span class="text-[10px] text-[var(--accent-dark)] font-semibold shrink-0 ml-auto sm:ml-0.5" data-i18n="change_dropdown">Change ▾</span>
                </button>
            </div>
        </div>

        {{-- Row 2 (Mobile): 4-Tab Segmented Switcher (Mobile / PC Parts / Tools / Sale!) — tap active tab to clear --}}
        <div class="grid grid-cols-4 gap-1 sm:hidden pt-0.5">
            <a href="{{ $buildFilterUrl(['device_type' => $deviceType === 'mobile' ? null : 'mobile', 'part_category' => null, 'sub_category' => null]) }}"
               class="text-center py-1.5 px-1.5 rounded-full text-[11px] font-semibold border transition truncate inline-flex items-center justify-center gap-1 {{ $deviceType === 'mobile' ? 'bg-emerald-900 text-white border-emerald-900 shadow-sm' : 'bg-[var(--mint-50)] text-[var(--foreground)] border-[var(--border)]' }}">
                <i class="fa-solid fa-mobile-screen-button text-[10px]"></i> Mobile
            </a>
            <a href="{{ $buildFilterUrl(['device_type' => $deviceType === 'pc' ? null : 'pc', 'part_category' => null, 'sub_category' => null]) }}"
               class="text-center py-1.5 px-1.5 rounded-full text-[11px] font-semibold border transition truncate inline-flex items-center justify-center gap-1 {{ $deviceType === 'pc' ? 'bg-emerald-900 text-white border-emerald-900 shadow-sm' : 'bg-[var(--mint-50)] text-[var(--foreground)] border-[var(--border)]' }}">
                <i class="fa-solid fa-laptop text-[10px]"></i> PC Parts
            </a>
            <a href="{{ $buildFilterUrl(['device_type' => $deviceType === 'others' ? null : 'others', 'part_category' => null, 'sub_category' => null]) }}"
               class="text-center py-1.5 px-1.5 rounded-full text-[11px] font-semibold border transition truncate inline-flex items-center justify-center gap-1 {{ $deviceType === 'others' ? 'bg-emerald-900 text-white border-emerald-900 shadow-sm' : 'bg-[var(--mint-50)] text-[var(--foreground)] border-[var(--border)]' }}">
                <i class="fa-solid fa-screwdriver-wrench text-[10px]"></i> Tools
            </a>
            <a href="{{ $buildFilterUrl(['on_sale' => $onSaleOnly ? null : '1']) }}"
               class="text-center py-1.5 px-1.5 rounded-full text-[11px] font-semibold border transition truncate inline-flex items-center justify-center gap-1 {{ $onSaleOnly ? 'bg-red-600 text-white border-red-600 shadow-sm' : 'bg-red-50 text-red-700 border-red-200' }}">
                <i class="fa-solid fa-tag text-[10px]"></i> Sale!
            </a>
        </div>
        <div class="flex sm:hidden items-center gap-1.5 overflow-x-auto no-scrollbar pt-0.5">
            <a href="{{ $buildFilterUrl(['with_installation' => $withInstallationOnly ? null : '1', 'device_type' => ($deviceType === 'others' && !$withInstallationOnly) ? null : ($deviceType !== 'all' ? $deviceType : null)]) }}"
               data-catalog-with-installation
               class="shrink-0 inline-flex items-center gap-1.5 px-3 py-1 rounded-full text-[11px] font-semibold border transition {{ $withInstallationOnly ? 'bg-emerald-900 text-white border-emerald-900 dark:bg-[#39ff7a] dark:text-[#07190d] shadow-sm' : 'bg-[var(--mint-50)] text-[var(--foreground)] border-[var(--border)]' }}">
                <i class="fa-solid fa-toolbox text-[10px]"></i> With Installation
            </a>
        </div>

        {{-- Desktop Catalog & Deal Toggles Row --}}
        <div class="hidden sm:flex items-center gap-2 min-w-0 border-t border-[var(--border)]/60 pt-2">
            <span class="w-20 shrink-0 text-[11px] font-semibold uppercase tracking-wider text-[var(--muted-foreground)]" data-i18n="catalog_label">Catalog:</span>
            <div class="flex-1 min-w-0 flex items-center gap-1.5 overflow-x-auto no-scrollbar py-0.5">
                @foreach([
                    'mobile' => ['icon' => 'fa-mobile-screen-button', 'label' => 'Mobile Parts'],
                    'pc' => ['icon' => 'fa-laptop', 'label' => 'Laptop & PC Parts'],
                    'others' => ['icon' => 'fa-screwdriver-wrench', 'label' => 'Tools & Soldering'],
                ] as $dtKey => $dtMeta)
                    <a href="{{ $buildFilterUrl(['device_type' => $deviceType === $dtKey ? null : $dtKey, 'with_installation' => $dtKey === 'others' ? null : ($withInstallationOnly ? '1' : null), 'part_category' => null, 'sub_category' => null]) }}"
                       class="shrink-0 inline-flex items-center gap-1.5 px-3.5 py-1.5 rounded-full text-xs font-semibold border transition {{ $deviceType === $dtKey ? 'bg-emerald-900 text-white border-emerald-900 shadow-sm' : 'bg-[var(--mint-50)] text-[var(--foreground)] border-[var(--border)] hover:bg-[var(--mint-100)]' }}">
                        <i class="fa-solid {{ $dtMeta['icon'] }} text-[11px] opacity-80"></i>
                        <span>{{ $dtMeta['label'] }}</span>
                    </a>
                @endforeach

                <a href="{{ $buildFilterUrl(['with_installation' => $withInstallationOnly ? null : '1', 'device_type' => ($deviceType === 'others' && !$withInstallationOnly) ? null : ($deviceType !== 'all' ? $deviceType : null)]) }}"
                   data-catalog-with-installation
                   class="shrink-0 inline-flex items-center gap-1.5 px-3.5 py-1.5 rounded-full text-xs font-semibold border transition {{ $withInstallationOnly ? 'bg-emerald-900 text-white border-emerald-900 dark:bg-[#39ff7a] dark:text-[#07190d] shadow-sm' : 'bg-[var(--mint-50)] text-[var(--foreground)] border-[var(--border)] hover:bg-[var(--mint-100)]' }}">
                    <i class="fa-solid fa-toolbox text-[11px] opacity-85"></i>
                    <span>With Installation</span>
                </a>

                <span class="text-[var(--border)] px-0.5">|</span>

                <a href="{{ $buildFilterUrl(['on_sale' => $onSaleOnly ? null : '1']) }}"
                   class="shrink-0 inline-flex items-center gap-1.5 px-3.5 py-1.5 rounded-full text-xs font-semibold border transition {{ $onSaleOnly ? 'bg-red-600 text-white border-red-600 shadow-sm' : 'bg-red-50 text-red-700 border-red-200 hover:bg-red-100' }}">
                    <i class="fa-solid fa-tag text-[11px]"></i> Sale! Offers
                </a>

                <a href="{{ $buildFilterUrl(['wholesale' => $wholesaleOnly ? null : '1']) }}"
                   class="shrink-0 inline-flex items-center gap-1.5 px-3.5 py-1.5 rounded-full text-xs font-semibold border transition {{ $wholesaleOnly ? 'bg-emerald-900 text-white border-emerald-900' : 'bg-[var(--mint-50)] text-[var(--foreground)] border-[var(--border)] hover:bg-[var(--mint-100)]' }}">
                    <i class="fa-solid fa-boxes-stacked text-[11px] opacity-80"></i> Wholesale (100+)
                </a>

                <a href="{{ $buildFilterUrl(['has_specs' => $specsOnly ? null : '1']) }}"
                   class="shrink-0 inline-flex items-center gap-1.5 px-3.5 py-1.5 rounded-full text-xs font-semibold border transition {{ $specsOnly ? 'bg-emerald-900 text-white border-emerald-900' : 'bg-[var(--mint-50)] text-[var(--foreground)] border-[var(--border)] hover:bg-[var(--mint-100)]' }}">
                    <i class="fa-solid fa-sliders text-[11px] opacity-80"></i> Multi-Spec Grades
                </a>

                <a href="{{ $buildFilterUrl(['local_only' => $localOnly ? null : '1']) }}"
                   class="shrink-0 inline-flex items-center gap-1.5 px-3.5 py-1.5 rounded-full text-xs font-semibold border transition {{ $localOnly ? 'bg-emerald-900 text-white border-emerald-900' : 'bg-[var(--mint-50)] text-[var(--foreground)] border-[var(--border)] hover:bg-[var(--mint-100)]' }}">
                    <i class="fa-solid fa-location-dot text-[11px] opacity-80"></i> Same-City ({{ $customerLocation['city'] ?? 'Dhaka' }})
                </a>
            </div>
        </div>
    </div>

    @include('partials.search-alt-category-prompt')

    {{-- Active Filter Pill Bar, Result Summary & Clean Sort Dropdown Bar --}}
    <div class="relative z-20 focus-within:z-30 flex flex-wrap items-center justify-between gap-2 mb-3 sm:mb-4 px-0.5 text-[11px] sm:text-sm text-[var(--muted-foreground)]" data-active-filter-bar>
        <div class="min-w-0 flex flex-wrap items-center gap-1.5 sm:gap-2">
            <span class="tabular-nums">
                Showing <strong class="text-[var(--foreground)] font-semibold">{{ number_format($listings->firstItem() ?? 0) }}–{{ number_format($listings->lastItem() ?? 0) }}</strong>
                of <strong class="text-[var(--foreground)] font-semibold">{{ number_format($totalListingsCount) }}</strong> results
            </span>
            @if($search !== '')
                <a href="{{ $buildFilterUrl(['q' => null]) }}"
                   class="inline-flex items-center gap-1 px-2 py-0.5 rounded bg-emerald-900/10 dark:bg-emerald-900/40 text-emerald-950 dark:text-emerald-200 text-[11px] font-semibold hover:bg-emerald-900/20">
                    "{{ $search }}" <span aria-hidden="true" class="text-red-600 dark:text-rose-400 font-bold">×</span>
                </a>
            @endif
            @if($deviceType !== 'all')
                <a href="{{ $buildFilterUrl(['device_type' => null]) }}"
                   class="inline-flex items-center gap-1 px-2 py-0.5 rounded bg-emerald-900/10 dark:bg-emerald-900/40 text-emerald-950 dark:text-emerald-200 text-[11px] font-semibold hover:bg-emerald-900/20">
                    {{ $deviceType === 'mobile' ? 'Mobile Parts' : ($deviceType === 'pc' ? 'PC & Laptop' : 'Tools') }} <span aria-hidden="true" class="text-red-600 dark:text-rose-400 font-bold">×</span>
                </a>
            @endif
            @if($selectedCategory !== 'All')
                <a href="{{ $buildFilterUrl(['part_category' => null, 'sub_category' => null, 'brand' => null]) }}"
                   class="inline-flex items-center gap-1 px-2 py-0.5 rounded bg-emerald-900/10 dark:bg-emerald-900/40 text-emerald-950 dark:text-emerald-200 text-[11px] font-semibold hover:bg-emerald-900/20">
                    {{ $selectedCategory }} <span aria-hidden="true" class="text-red-600 dark:text-rose-400 font-bold">×</span>
                </a>
            @endif
            @if($selectedSubCategory !== '' && $selectedSubCategoryLabel !== '')
                <a href="{{ $buildFilterUrl(['sub_category' => null]) }}"
                   class="inline-flex items-center gap-1 px-2 py-0.5 rounded bg-emerald-900/10 dark:bg-emerald-900/40 text-emerald-950 dark:text-emerald-200 text-[11px] font-semibold hover:bg-emerald-900/20">
                    {{ $selectedSubCategoryLabel }} <span aria-hidden="true" class="text-red-600 dark:text-rose-400 font-bold">×</span>
                </a>
            @endif
            @if($selectedBrand !== 'All')
                <a href="{{ $buildFilterUrl(['brand' => null]) }}"
                   class="inline-flex items-center gap-1 px-2 py-0.5 rounded bg-emerald-900/10 dark:bg-emerald-900/40 text-emerald-950 dark:text-emerald-200 text-[11px] font-semibold hover:bg-emerald-900/20">
                    Brand: {{ $selectedBrand }} <span aria-hidden="true" class="text-red-600 dark:text-rose-400 font-bold">×</span>
                </a>
            @endif
            @if($onSaleOnly)
                <a href="{{ $buildFilterUrl(['on_sale' => null]) }}"
                   class="inline-flex items-center gap-1 px-2 py-0.5 rounded bg-red-50 border border-red-200 text-red-800 text-[11px] font-semibold hover:bg-red-100">
                    On Sale <span aria-hidden="true" class="text-red-600 dark:text-rose-400 font-bold">×</span>
                </a>
            @endif
            @if($withInstallationOnly)
                <a href="{{ $buildFilterUrl(['with_installation' => null, 'installation' => null]) }}"
                   class="inline-flex items-center gap-1 px-2 py-0.5 rounded bg-emerald-900/10 dark:bg-emerald-900/40 text-emerald-950 dark:text-emerald-200 text-[11px] font-semibold hover:bg-emerald-900/20">
                    With Installation <span aria-hidden="true" class="text-red-600 dark:text-rose-400 font-bold">×</span>
                </a>
            @endif
            @if($wholesaleOnly)
                <a href="{{ $buildFilterUrl(['wholesale' => null]) }}"
                   class="inline-flex items-center gap-1 px-2 py-0.5 rounded bg-emerald-900/10 dark:bg-emerald-900/40 text-emerald-950 dark:text-emerald-200 text-[11px] font-semibold hover:bg-emerald-900/20">
                    Wholesale 100+ <span aria-hidden="true" class="text-red-600 dark:text-rose-400 font-bold">×</span>
                </a>
            @endif
            @if($specsOnly)
                <a href="{{ $buildFilterUrl(['has_specs' => null]) }}"
                   class="inline-flex items-center gap-1 px-2 py-0.5 rounded bg-emerald-900/10 dark:bg-emerald-900/40 text-emerald-950 dark:text-emerald-200 text-[11px] font-semibold hover:bg-emerald-900/20">
                    Multi-Spec <span aria-hidden="true" class="text-red-600 dark:text-rose-400 font-bold">×</span>
                </a>
            @endif
            @if($localOnly)
                <a href="{{ $buildFilterUrl(['local_only' => null]) }}"
                   class="inline-flex items-center gap-1 px-2 py-0.5 rounded bg-emerald-900/10 dark:bg-emerald-900/40 text-emerald-950 dark:text-emerald-200 text-[11px] font-semibold hover:bg-emerald-900/20">
                    Same-City <span aria-hidden="true" class="text-red-600 dark:text-rose-400 font-bold">×</span>
                </a>
            @endif
            @if($selectedGroup !== '')
                <a href="{{ $buildFilterUrl(['group' => null]) }}" class="text-[11px] sm:text-xs font-semibold text-emerald-800 underline">
                    ← All parts
                </a>
            @endif
            @if($hasActiveFilters)
                <a href="{{ url('/spare-parts') }}"
                   class="inline-flex items-center gap-1 rounded-md border border-red-300 bg-red-50 px-2.5 py-0.5 text-[11px] font-bold text-red-700 hover:bg-red-100 transition">
                    <i class="fa-solid fa-rotate-left text-[10px]"></i>
                    <span data-i18n="clear_all_filters">Clear filters</span>
                </a>
            @endif
        </div>

        <div class="ml-auto flex items-center gap-2 shrink-0">

            {{-- eBay-Style Sort Popover Dropdown --}}
            <div class="relative" x-data="{ sortOpen: false, alignLeft: false, toggleSort() { this.sortOpen = !this.sortOpen; if (this.sortOpen) { const r = this.$el.getBoundingClientRect(); this.alignLeft = r.right < 280; } } }" @click.away="sortOpen = false" @keydown.escape.window="sortOpen = false">
                <button type="button"
                        @click="toggleSort()"
                        aria-haspopup="true"
                        :aria-expanded="sortOpen"
                        class="meramot-btn-secondary !px-3.5 !py-1.5 text-[11px] sm:text-xs font-semibold">
                    <i class="fa-solid fa-arrow-up-wide-short text-[11px] text-[var(--muted-foreground)]"></i>
                    <span class="hidden sm:inline text-[var(--muted-foreground)] font-medium">Sort:</span>
                    <span class="truncate max-w-[140px] sm:max-w-[210px]">{{ $activeSortLabel }}</span>
                    <i class="fa-solid fa-chevron-down text-[9px] text-[var(--muted-foreground)]"></i>
                </button>

                <div x-show="sortOpen"
                     x-cloak
                     x-transition.opacity.duration.120ms
                     :class="alignLeft ? 'left-0' : 'right-0'"
                     class="meramot-sort-popover absolute mt-1.5 w-64 sm:w-72 rounded-[18px] bg-[#f7fef4] dark:bg-[#141e18] border border-[var(--tile-border-idle)] dark:border-[var(--border)] shadow-2xl py-1.5 z-50">
                    @foreach($sortOptions as $sKey => $sLabel)
                        @php
                            $isSortActive = $sort === $sKey;
                            $sortHref = $buildFilterUrl(['sort' => $sKey === $defaultSort ? null : $sKey]);
                        @endphp
                        <a href="{{ $sortHref }}"
                           @click="sortOpen = false"
                           class="flex items-center gap-2.5 px-3.5 py-2 text-xs transition {{ $isSortActive ? 'bg-emerald-50 dark:bg-emerald-950/50 text-emerald-950 dark:text-emerald-200 font-semibold' : 'text-[var(--foreground)] hover:bg-[var(--mint-50)] font-medium' }}">
                            <span class="w-4 h-4 rounded-full border-2 flex items-center justify-center shrink-0 {{ $isSortActive ? 'border-emerald-900 dark:border-[#39ff7a]' : 'border-slate-300 dark:border-slate-600' }}">
                                @if($isSortActive)
                                    <span class="w-2 h-2 rounded-full bg-emerald-900 dark:bg-[#39ff7a]"></span>
                                @endif
                            </span>
                            <span class="leading-snug">{{ $sLabel }}</span>
                        </a>
                    @endforeach
                </div>
            </div>
        </div>
    </div>

    @php
        $directoryTree = $directoryTree ?? [];
        $defaultOpenRoots = collect($directoryTree)->pluck('key')->values()->all();
        $defaultOpenSub = ($selectedCategory !== 'All' && $selectedSubCategory !== '') ? ($selectedCategory . '::' . $selectedSubCategory) : '';
        $defaultOpenBrandsKey = ($selectedCategory !== 'All' && $selectedBrand !== 'All')
            ? ($selectedSubCategory !== '' ? ($selectedCategory . '::' . $selectedSubCategory) : ($selectedCategory . '::__cat'))
            : '';

        // Keep entire category tree in one compact JSON payload rendered on-demand via ONE Alpine template (cuts ~200KB repeated markup)
        $dirRootsPayload = [];
        foreach ($directoryTree as $rNode) {
            $cats = [];
            foreach (($rNode['categories'] ?? []) as $cNode) {
                $cName = (string) ($cNode['name'] ?? '');
                if ($cName === '') {
                    continue;
                }
                $isActiveCat = strcasecmp($selectedCategory, $cName) === 0;
                $brandLimit = $isActiveCat ? 100 : 12;
                $subs = [];
                foreach (($cNode['sub_categories'] ?? []) as $sNode) {
                    $subs[] = [
                        'k' => (string) ($sNode['key'] ?? ''),
                        'l' => (string) ($sNode['label'] ?? ''),
                        'c' => (int) ($sNode['count'] ?? 0),
                        'b' => array_map(
                            fn ($bn) => ['n' => (string) ($bn['name'] ?? ''), 'c' => (int) ($bn['count'] ?? 0)],
                            array_slice($sNode['brands'] ?? [], 0, $brandLimit)
                        ),
                    ];
                }
                $catBrands = array_map(
                    fn ($bn) => ['n' => (string) ($bn['name'] ?? ''), 'c' => (int) ($bn['count'] ?? 0)],
                    array_slice($cNode['brands'] ?? [], 0, $brandLimit)
                );
                $cats[] = [
                    'n' => $cName,
                    'l' => (string) ($cNode['label'] ?? $cName),
                    'c' => (int) ($cNode['total'] ?? 0),
                    's' => $subs,
                    'b' => $catBrands,
                ];
            }
            $dirRootsPayload[] = [
                'k' => (string) ($rNode['key'] ?? ''),
                'l' => (string) ($rNode['label'] ?? ''),
                'c' => (int) ($rNode['total'] ?? 0),
                'cats' => $cats,
            ];
        }
        $treeBaseQuery = array_filter($currentQuery, fn ($v) => $v !== null && $v !== '' && $v !== 'All');
        unset($treeBaseQuery['page']);
    @endphp

    {{-- Main 2-Column Catalog Layout: Minimalistic Hierarchical Categories Tree + Product Grid --}}
    <div x-data="{
            mobileCatsOpen: false,
            openRoots: @js($defaultOpenRoots),
            openCat: @js($selectedCategory !== 'All' ? $selectedCategory : ''),
            openSub: @js($defaultOpenSub),
            openBrandsKey: @js($defaultOpenBrandsKey),
            selDevice: @js($deviceType),
            selCat: @js($selectedCategory),
            selSub: @js($selectedSubCategory),
            selBrand: @js($selectedBrand),
            baseUrl: @js(url('/spare-parts')),
            baseQuery: @js($treeBaseQuery),
            dirRoots: [],
            init() {
                try {
                    const node = this.$refs.dirTreeJson;
                    const parsed = node ? JSON.parse(node.textContent || '[]') : [];
                    this.dirRoots = Array.isArray(parsed) ? parsed : [];
                } catch (e) {
                    this.dirRoots = [];
                }
            },
            toggleRoot(k) {
                if (this.openRoots.includes(k)) {
                    this.openRoots = this.openRoots.filter(x => x !== k);
                } else {
                    this.openRoots = [...this.openRoots, k];
                }
            },
            isSameCI(a, b) {
                return String(a || '').toLowerCase() === String(b || '').toLowerCase();
            },
            fmtNum(n) {
                return Number(n || 0).toLocaleString();
            },
            buildTreeUrl(overrides) {
                const params = new URLSearchParams();
                const merged = Object.assign({}, this.baseQuery, overrides || {});
                Object.keys(merged).forEach((k) => {
                    const v = merged[k];
                    if (v === null || v === undefined || v === '' || v === 'All') return;
                    params.set(k, String(v));
                });
                const qs = params.toString();
                return this.baseUrl + (qs ? ('?' + qs) : '');
            }
         }"
         class="relative z-10 grid grid-cols-1 lg:grid-cols-[260px_minmax(0,1fr)] gap-4 items-start">
        <script type="application/json" id="meramot-parts-dir-tree" x-ref="dirTreeJson">@json($dirRootsPayload)</script>

        {{-- Mobile Collapsible Categories & Filters Trigger + Quick Mobile Toggle Pills --}}
        <div class="lg:hidden space-y-2">
            <button type="button"
                    @click="mobileCatsOpen = !mobileCatsOpen"
                    class="w-full flex items-center justify-between px-3.5 py-2.5 rounded-lg bg-[var(--card)] border border-[var(--border)] text-xs font-semibold text-[var(--foreground)] shadow-sm">
                <span class="inline-flex items-center gap-2">
                    <i class="fa-solid fa-sliders text-xs text-[var(--accent-dark)]"></i>
                    <span>Categories &amp; Extra Filters ({{ count($directoryTree) }} groups)</span>
                </span>
                <span class="text-[11px] font-bold text-[var(--accent-dark)]" x-text="mobileCatsOpen ? 'Hide ▴' : 'Open ▾'">Open ▾</span>
            </button>

            <div x-show="mobileCatsOpen" x-cloak class="sm:hidden grid grid-cols-3 gap-1.5">
                <a href="{{ $buildFilterUrl(['wholesale' => $wholesaleOnly ? null : '1']) }}"
                   class="text-center py-1.5 px-2 rounded-full text-[11px] font-semibold border transition truncate {{ $wholesaleOnly ? 'bg-[var(--accent-dark)] text-[var(--accent-foreground)] border-[var(--accent-dark)]' : 'bg-[var(--mint-100)] text-[var(--foreground)] border-[var(--border)]' }}">
                    Wholesale 100+
                </a>
                <a href="{{ $buildFilterUrl(['has_specs' => $specsOnly ? null : '1']) }}"
                   class="text-center py-1.5 px-2 rounded-full text-[11px] font-semibold border transition truncate {{ $specsOnly ? 'bg-[var(--accent-dark)] text-[var(--accent-foreground)] border-[var(--accent-dark)]' : 'bg-[var(--mint-100)] text-[var(--foreground)] border-[var(--border)]' }}">
                    Multi-Spec
                </a>
                <a href="{{ $buildFilterUrl(['local_only' => $localOnly ? null : '1']) }}"
                   class="text-center py-1.5 px-2 rounded-full text-[11px] font-semibold border transition truncate {{ $localOnly ? 'bg-[var(--accent-dark)] text-[var(--accent-foreground)] border-[var(--accent-dark)]' : 'bg-[var(--mint-100)] text-[var(--foreground)] border-[var(--border)]' }}">
                    Same-City
                </a>
            </div>
        </div>

        {{-- Left Minimalistic Hierarchical Categories Sidebar --}}
        <aside :class="mobileCatsOpen ? 'block' : 'hidden lg:block'"
               aria-label="Parts categories tree"
               class="meramot-panel overflow-hidden lg:sticky lg:top-24">
            <div class="px-3 py-2 border-b border-slate-200/75 dark:border-[var(--border)] flex items-center justify-between bg-slate-50/70 dark:bg-transparent">
                <div class="flex items-center gap-1.5 text-[11px] font-semibold uppercase tracking-wider text-slate-500 dark:text-[var(--muted-foreground)]">
                    <i class="fa-regular fa-folder text-[11px] text-slate-400"></i>
                    <span>CATEGORIES</span>
                </div>
                @if($deviceType !== 'all' || $selectedCategory !== 'All' || $selectedSubCategory !== '' || $selectedBrand !== 'All')
                    <a href="{{ $buildFilterUrl(['device_type' => null, 'part_category' => null, 'sub_category' => null, 'brand' => null]) }}"
                       class="text-[11px] font-medium text-emerald-700 hover:underline">
                        Show all
                    </a>
                @endif
            </div>

            <div class="p-2 text-[12px] space-y-1 max-h-[70vh] lg:max-h-[calc(100vh-130px)] overflow-y-auto">
                {{-- Top-Level Root Entry --}}
                <a href="{{ $buildFilterUrl(['device_type' => null, 'part_category' => null, 'sub_category' => null, 'brand' => null]) }}"
                   class="flex items-center justify-between gap-2 px-2 py-1 rounded-md transition {{ ($deviceType === 'all' && $selectedCategory === 'All') ? 'bg-emerald-50/90 text-emerald-900 font-semibold dark:bg-emerald-950/40 dark:text-emerald-200' : 'text-[var(--foreground)] hover:bg-slate-100/70 dark:hover:bg-white/5 font-medium' }}">
                    <span class="inline-flex items-center gap-1.5 min-w-0">
                        <i class="fa-regular fa-folder text-[11px] shrink-0 text-slate-400"></i>
                        <span class="truncate">All Spare Parts &amp; Tools</span>
                    </span>
                </a>

                {{-- Single Alpine-rendered tree backed by compact JSON payload --}}
                <template x-for="rootNode in dirRoots" :key="rootNode.k">
                    <div class="space-y-0.5 pt-0.5">
                        <div class="flex items-center gap-1 px-1 py-1 rounded-md"
                             :class="(selDevice === rootNode.k && selCat === 'All') ? 'bg-emerald-50/90 text-emerald-900 dark:bg-emerald-950/40 dark:text-emerald-200' : 'hover:bg-slate-100/70 dark:hover:bg-white/5 text-[var(--foreground)]'">
                            <button type="button"
                                    data-console-plain
                                    @click="toggleRoot(rootNode.k)"
                                    :aria-label="'Toggle ' + rootNode.l + ' folder'"
                                    class="w-4 h-4 flex items-center justify-center text-slate-400 hover:text-slate-700 shrink-0 transition-transform"
                                    :class="openRoots.includes(rootNode.k) ? 'rotate-90' : ''">
                                <i class="fa-solid fa-chevron-right text-[9px]"></i>
                            </button>
                            <a :href="buildTreeUrl({ device_type: (selDevice === rootNode.k && selCat === 'All') ? null : rootNode.k, part_category: null, sub_category: null, brand: null })"
                               class="flex-1 min-w-0 flex items-center justify-between gap-1.5">
                                <span class="inline-flex items-center gap-1.5 min-w-0">
                                    <i class="fa-regular fa-folder text-[11px] shrink-0" :class="(selDevice === rootNode.k && selCat === 'All') ? 'text-emerald-700' : 'text-slate-500'"></i>
                                    <span class="truncate font-semibold" x-text="rootNode.l"></span>
                                </span>
                                <span class="text-[10px] text-slate-400 tabular-nums shrink-0" x-text="fmtNum(rootNode.c)"></span>
                            </a>
                        </div>

                        <template x-if="openRoots.includes(rootNode.k)">
                            <div class="ml-3 pl-2.5 border-l border-slate-200/85 dark:border-[var(--border)] space-y-0.5">
                                <template x-for="catNode in rootNode.cats" :key="catNode.n">
                                    <div class="space-y-0.5">
                                        <div class="flex items-center gap-1 px-1 py-0.5 rounded-md transition"
                                             :class="isSameCI(selCat, catNode.n) ? 'bg-emerald-50/90 text-emerald-950 font-semibold dark:bg-emerald-950/40 dark:text-emerald-200' : 'text-slate-700 dark:text-[var(--foreground)] hover:bg-slate-100/70 dark:hover:bg-white/5'">
                                            <template x-if="(catNode.s && catNode.s.length > 0) || (catNode.b && catNode.b.length > 0)">
                                                <button type="button"
                                                        data-console-plain
                                                        @click="openCat = (openCat === catNode.n ? '' : catNode.n)"
                                                        :aria-label="'Toggle subfolders in ' + catNode.l"
                                                        class="w-4 h-4 flex items-center justify-center text-slate-400 hover:text-slate-700 shrink-0 transition-transform"
                                                        :class="openCat === catNode.n ? 'rotate-90' : ''">
                                                    <i class="fa-solid fa-chevron-right text-[8px]"></i>
                                                </button>
                                            </template>
                                            <template x-if="(!catNode.s || catNode.s.length === 0) && (!catNode.b || catNode.b.length === 0)">
                                                <span class="w-4 shrink-0"></span>
                                            </template>
                                            <a :href="buildTreeUrl({ device_type: null, part_category: (isSameCI(selCat, catNode.n) && selSub === '' && selBrand === 'All') ? null : catNode.n, sub_category: null, brand: null })"
                                               class="flex-1 min-w-0 flex items-center justify-between gap-1.5 py-0.5">
                                                <span class="inline-flex items-center gap-1.5 min-w-0">
                                                    <i class="fa-regular fa-folder text-[11px] shrink-0" :class="isSameCI(selCat, catNode.n) ? 'text-emerald-700' : 'text-slate-400'"></i>
                                                    <span class="truncate" :class="isSameCI(selCat, catNode.n) ? 'font-semibold' : 'font-medium'" x-text="catNode.l"></span>
                                                </span>
                                                <span class="text-[10px] text-slate-400 tabular-nums shrink-0" x-text="fmtNum(catNode.c)"></span>
                                            </a>
                                        </div>

                                        <template x-if="openCat === catNode.n && ((catNode.s && catNode.s.length > 0) || (catNode.b && catNode.b.length > 0))">
                                            <div class="ml-3 pl-2 border-l border-slate-200/80 dark:border-[var(--border)] space-y-0.5 py-0.5">
                                                <template x-for="subNode in (catNode.s || [])" :key="subNode.k">
                                                    <div class="space-y-0.5">
                                                        <div class="flex items-center gap-1 px-1 py-0.5 rounded transition"
                                                             :class="(isSameCI(selCat, catNode.n) && selSub === subNode.k) ? 'bg-emerald-900/10 text-emerald-950 font-semibold dark:bg-emerald-900/40 dark:text-emerald-200' : 'text-slate-600 dark:text-[var(--muted-foreground)] hover:text-slate-950 hover:bg-slate-100/70 dark:hover:bg-white/5'">
                                                            <template x-if="subNode.b && subNode.b.length > 0">
                                                                <button type="button"
                                                                        data-console-plain
                                                                        @click="openSub = (openSub === (catNode.n + '::' + subNode.k) ? '' : (catNode.n + '::' + subNode.k))"
                                                                        :aria-label="'Toggle brands in ' + subNode.l"
                                                                        class="w-3.5 h-3.5 flex items-center justify-center text-slate-400 hover:text-slate-700 shrink-0 transition-transform"
                                                                        :class="openSub === (catNode.n + '::' + subNode.k) ? 'rotate-90' : ''">
                                                                    <i class="fa-solid fa-chevron-right text-[8px]"></i>
                                                                </button>
                                                            </template>
                                                            <template x-if="!subNode.b || subNode.b.length === 0">
                                                                <span class="w-3.5 shrink-0"></span>
                                                            </template>
                                                            <a :href="buildTreeUrl({ device_type: null, part_category: catNode.n, sub_category: (isSameCI(selCat, catNode.n) && selSub === subNode.k && selBrand === 'All') ? null : subNode.k, brand: null })"
                                                               class="flex-1 min-w-0 flex items-center justify-between gap-1 text-[11px]">
                                                                <span class="truncate" x-text="subNode.l"></span>
                                                                <span class="text-[10px] text-slate-400 tabular-nums shrink-0" x-text="fmtNum(subNode.c)"></span>
                                                            </a>
                                                        </div>

                                                        <template x-if="subNode.b && subNode.b.length > 0 && openSub === (catNode.n + '::' + subNode.k)">
                                                            <div class="ml-3 pl-2 border-l border-slate-200/75 dark:border-[var(--border)] space-y-0.5 py-0.5">
                                                                <button type="button"
                                                                        @click="openBrandsKey = (openBrandsKey === (catNode.n + '::' + subNode.k) ? '' : (catNode.n + '::' + subNode.k))"
                                                                        class="w-full flex items-center justify-between gap-1.5 px-1.5 py-0.5 rounded text-[11px] text-slate-500 hover:text-slate-900 hover:bg-slate-100/70 dark:hover:bg-white/5 transition">
                                                                    <span class="inline-flex items-center gap-1.5 min-w-0">
                                                                        <i class="fa-regular fa-folder text-[10px] text-slate-400 shrink-0"></i>
                                                                        <span class="font-medium truncate" x-text="'Brands (' + subNode.b.length + ')'"></span>
                                                                    </span>
                                                                    <span class="text-[10px] text-slate-400" x-text="openBrandsKey === (catNode.n + '::' + subNode.k) ? '▾' : '▸'">▸</span>
                                                                </button>

                                                                <template x-if="openBrandsKey === (catNode.n + '::' + subNode.k)">
                                                                    <div class="ml-2.5 pl-2 border-l border-slate-200/75 dark:border-[var(--border)] space-y-0.5 mt-0.5">
                                                                        <template x-for="brandNode in subNode.b" :key="brandNode.n">
                                                                            <a :href="buildTreeUrl({ device_type: null, part_category: catNode.n, sub_category: subNode.k, brand: (isSameCI(selCat, catNode.n) && selSub === subNode.k && isSameCI(selBrand, brandNode.n)) ? null : brandNode.n })"
                                                                               class="flex items-center justify-between gap-1.5 px-1.5 py-0.5 rounded text-[11px] transition"
                                                                               :class="(isSameCI(selCat, catNode.n) && selSub === subNode.k && isSameCI(selBrand, brandNode.n)) ? 'bg-emerald-900 text-white dark:bg-[var(--accent-dark)] dark:text-[var(--accent-foreground)] font-semibold' : 'text-slate-500 hover:text-slate-950 hover:bg-slate-100/70 dark:text-[var(--muted-foreground)] dark:hover:bg-white/5'">
                                                                                <span class="truncate" x-text="brandNode.n"></span>
                                                                                <span class="text-[10px] tabular-nums shrink-0"
                                                                                      :class="(isSameCI(selCat, catNode.n) && selSub === subNode.k && isSameCI(selBrand, brandNode.n)) ? 'text-emerald-100 dark:text-[var(--accent-foreground)]/80' : 'text-slate-400'"
                                                                                      x-text="fmtNum(brandNode.c)"></span>
                                                                            </a>
                                                                        </template>
                                                                    </div>
                                                                </template>
                                                            </div>
                                                        </template>
                                                    </div>
                                                </template>

                                                <template x-if="(!catNode.s || catNode.s.length === 0) && (catNode.b && catNode.b.length > 0)">
                                                    <div class="pt-0.5">
                                                        <button type="button"
                                                                @click="openBrandsKey = (openBrandsKey === (catNode.n + '::__cat') ? '' : (catNode.n + '::__cat'))"
                                                                class="w-full flex items-center justify-between gap-1.5 px-1.5 py-0.5 rounded text-[11px] text-slate-500 hover:text-slate-900 hover:bg-slate-100/70 dark:hover:bg-white/5 transition">
                                                            <span class="inline-flex items-center gap-1.5 min-w-0">
                                                                <i class="fa-regular fa-folder text-[10px] text-slate-400 shrink-0"></i>
                                                                <span class="font-medium truncate" x-text="'Brands (' + catNode.b.length + ')'"></span>
                                                            </span>
                                                            <span class="text-[10px] text-slate-400" x-text="openBrandsKey === (catNode.n + '::__cat') ? '▾' : '▸'">▸</span>
                                                        </button>

                                                        <template x-if="openBrandsKey === (catNode.n + '::__cat')">
                                                            <div class="ml-2.5 pl-2 border-l border-slate-200/75 dark:border-[var(--border)] space-y-0.5 mt-0.5">
                                                                <template x-for="brandNode in catNode.b" :key="brandNode.n">
                                                                    <a :href="buildTreeUrl({ device_type: null, part_category: catNode.n, sub_category: null, brand: (isSameCI(selCat, catNode.n) && selSub === '' && isSameCI(selBrand, brandNode.n)) ? null : brandNode.n })"
                                                                       class="flex items-center justify-between gap-1.5 px-1.5 py-0.5 rounded text-[11px] transition"
                                                                       :class="(isSameCI(selCat, catNode.n) && selSub === '' && isSameCI(selBrand, brandNode.n)) ? 'bg-emerald-900 text-white font-semibold' : 'text-slate-500 hover:text-slate-950 hover:bg-slate-100/70 dark:text-[var(--muted-foreground)] dark:hover:bg-white/5'">
                                                                        <span class="truncate" x-text="brandNode.n"></span>
                                                                        <span class="text-[10px] tabular-nums shrink-0"
                                                                              :class="(isSameCI(selCat, catNode.n) && selSub === '' && isSameCI(selBrand, brandNode.n)) ? 'text-emerald-100' : 'text-slate-400'"
                                                                              x-text="fmtNum(brandNode.c)"></span>
                                                                    </a>
                                                                </template>
                                                            </div>
                                                        </template>
                                                    </div>
                                                </template>
                                            </div>
                                        </template>
                                    </div>
                                </template>
                            </div>
                        </template>
                    </div>
                </template>
            </div>
        </aside>

        {{-- Right Column: Spare Part Item Grid --}}
        <div class="min-w-0">
    @if($listings->isEmpty())
        <div class="meramot-panel p-8 sm:p-10 text-center">
            <div class="text-2xl text-[var(--muted-foreground)] mb-2"><i class="fa-solid fa-screwdriver-wrench"></i></div>
            <h2 class="text-base sm:text-lg font-bold text-[var(--foreground)]">No spare part listings matched your filters</h2>
            <p class="text-xs sm:text-sm text-[var(--muted-foreground)] mt-1 mb-4">Try adjusting your search keywords, clearing active filters, or browsing repair workshops.</p>
            <div class="flex flex-wrap items-center justify-center gap-2">
                <a href="{{ url('/spare-parts') }}" class="meramot-btn-primary px-5 py-2 text-xs font-semibold">
                    Browse All Spare Parts
                </a>
                <a href="{{ url('/shops') . ($search !== '' ? '?q=' . urlencode($search) : '') }}" class="meramot-btn-secondary px-4 py-2 text-xs font-semibold text-[var(--accent-dark)]">
                    Explore Repair Shops
                </a>
                <a href="{{ url('/packages/catalog') }}" class="meramot-btn-secondary px-4 py-2 text-xs font-semibold text-[var(--accent-dark)]">
                    Fixed Packages
                </a>
            </div>
        </div>
    @else
        <div class="grid grid-cols-2 sm:grid-cols-2 md:grid-cols-3 xl:grid-cols-4 gap-2.5 sm:gap-3">
            @foreach($listings as $item)
                @php
                    $shop = $item->shop;
                    $quote = $item->landed_quote ?? $item->calculateLandedQuote($customerLocation, 1);
                    $offerActive = $item->isOfferActive();
                    $effBase = $item->effectiveBasePrice();
                    $effMax = $item->effectiveMaxPrice();
                    $normalBase = $item->resolvedNormalBasePrice();
                    $isOwnVendorListing = $authVendorProfileId && $shop && ((int) $shop->vendor_profile_id === (int) $authVendorProfileId);
                    $detailUrl = route('spare-parts.show', array_filter([
                        'slug' => $item->slug,
                        'q' => $search !== '' ? $search : null,
                        'sort' => !empty($isPriceLowSort) ? $sort : null,
                    ]));
                    $showBestDealBadge = (!empty($hasActiveSearchQuery) && $item->is_best_deal && $item->seller_count > 1)
                        || (!empty($isPriceLowSort) && (($item->is_best_deal && $item->seller_count > 1) || !empty($item->is_page_best_deal)));
                @endphp

                <a href="{{ $detailUrl }}"
                   data-no-soft-nav="true"
                   class="meramot-console-tile meramot-perf-card group flex flex-col min-w-0 {{ $showBestDealBadge ? 'ring-1 ring-emerald-700/40 dark:ring-[var(--accent-dark)]/50' : '' }}">
                    {{-- Product Image with Compact Red "Sale!" Tag & Search-Only Best Deal Tag --}}
                    <div data-keep-light class="relative aspect-square rounded-t-[20px] bg-white dark:bg-[#edf5ed] border-b border-slate-100 dark:border-[var(--border)]/40 overflow-hidden p-2.5 sm:p-3">
                        @if($offerActive)
                            <span class="absolute top-2.5 left-2.5 z-10 rounded-full px-2 py-0.5 bg-red-600 text-white text-[10px] font-semibold tracking-tight leading-none shadow-sm select-none"
                                  title="{{ $item->offerWindowLabel() }}">
                                Sale!
                            </span>
                        @endif

                        @if($showBestDealBadge)
                            <span class="absolute top-2.5 right-2.5 z-10 px-2 py-0.5 rounded-full bg-emerald-800 text-white text-[9px] sm:text-[10px] font-semibold tracking-tight leading-none shadow-sm">
                                Best Deal
                            </span>
                        @elseif($isOwnVendorListing)
                            <span class="absolute top-2.5 right-2.5 z-10 px-2 py-0.5 rounded-full bg-amber-600 text-white text-[9px] sm:text-[10px] font-semibold leading-none shadow-sm">
                                Yours
                            </span>
                        @endif

                        <img src="{{ $item->image_url ?: $item->fallbackImageUrl() }}"
                             alt="{{ $item->title }}"
                             loading="lazy"
                             decoding="async"
                             onerror="this.onerror=null;this.src='{{ e($item->fallbackImageUrl()) }}';"
                             class="w-full h-full object-contain group-hover:scale-105 transition duration-300">
                    </div>

                    {{-- Minimalistic Card Body: Title + Vendor-Net Price (Excl. Platform Fee) + Delivery + Seller --}}
                    <div class="p-2.5 sm:p-3 flex-1 flex flex-col justify-between gap-2 min-w-0">
                        <h2 class="text-xs sm:text-[13px] font-medium text-[var(--foreground)] leading-snug line-clamp-2 group-hover:text-[var(--accent-dark)] transition">
                            {{ $item->title }}
                        </h2>
                        @if(!empty($item->is_installable_part))
                            <div class="flex flex-wrap items-center gap-1">
                                <span class="inline-flex items-center gap-1 rounded-full border border-emerald-700/25 dark:border-[#39ff7a]/35 bg-[var(--mint-100)] px-2 py-0.5 text-[10px] font-semibold text-[var(--accent-dark)] tabular-nums">
                                    <i class="fa-solid fa-toolbox text-[9px]"></i>
                                    @if(!empty($item->fixed_install_fee))
                                        <span>+৳{{ number_format((float) $item->fixed_install_fee, 0) }} Install</span>
                                    @else
                                        <span>Install Available</span>
                                    @endif
                                </span>
                            </div>
                        @endif

                        <div class="space-y-1.5 min-w-0">
                            {{-- Part Price / Spec Range + Strikethrough Normal Price --}}
                            <div class="tabular-nums">
                                @if($item->has_specs && $effMax && $effMax > $effBase)
                                    <div class="flex items-baseline gap-1 flex-wrap">
                                        @if($offerActive && $normalBase > $effBase)
                                            <span class="text-[11px] text-slate-400 line-through">৳{{ number_format($normalBase, 0) }}</span>
                                        @endif
                                        <span class="text-sm sm:text-base font-bold {{ $offerActive ? 'text-red-600' : 'text-[var(--foreground)]' }}">
                                            ৳{{ number_format($effBase, 0) }}<span class="text-xs font-semibold">–৳{{ number_format($effMax, 0) }}</span>
                                        </span>
                                    </div>
                                @else
                                    <div class="flex items-baseline gap-1.5 flex-wrap">
                                        @if($offerActive && $normalBase > $effBase)
                                            <span class="text-[11px] text-slate-400 line-through">৳{{ number_format($normalBase, 0) }}</span>
                                            <span class="text-sm sm:text-base font-bold text-red-600">৳{{ number_format($effBase, 0) }}</span>
                                        @else
                                            <span class="text-sm sm:text-base font-bold text-[var(--foreground)]">৳{{ number_format($effBase, 0) }}</span>
                                        @endif
                                    </div>
                                @endif
                            </div>

                            {{-- Minimalistic Unboxed Shipping + Fee + Sub Total Breakdown --}}
                            <div class="pt-1.5 border-t border-slate-200/70 dark:border-[var(--border)]/50 space-y-0.5 text-[10px] sm:text-[11px] tabular-nums">
                                <div class="flex items-center justify-between text-[var(--muted-foreground)] gap-1">
                                    <span>Delivery: ৳{{ number_format((float) $quote['delivery_fee'], 0) }}</span>
                                    <span class="hidden sm:inline truncate">{{ $quote['eta_label'] }}</span>
                                </div>
                                <div class="flex items-center justify-between text-[var(--muted-foreground)] gap-1">
                                    <span>Service Fee: ৳{{ number_format((float) ($quote['platform_fee'] ?? 0), 0) }}</span>
                                </div>
                                <div class="flex items-center justify-between text-[11px] sm:text-xs">
                                    <span class="text-[var(--muted-foreground)]">Sub Total</span>
                                    <span class="font-semibold text-[var(--foreground)]">
                                        {{ ($item->has_specs && $effMax && $effMax > $effBase) ? 'from ' : '' }}৳{{ number_format((float) ($quote['subtotal_amount'] ?? $quote['landed_total']), 0) }}
                                    </span>
                                </div>
                            </div>

                            {{-- Quiet 1-Line Seller Footer --}}
                            @if($shop)
                                <div class="flex items-center justify-between gap-1 text-[10px] sm:text-[11px] text-[var(--muted-foreground)] pt-0.5 min-w-0">
                                    <span class="truncate">{{ $shop->name }}</span>
                                    <span class="shrink-0 tabular-nums">★ {{ ((float) ($shop->rating ?? 0)) > 0 ? number_format((float) $shop->rating, 1) : '4.8' }}</span>
                                </div>
                            @endif
                        </div>
                    </div>
                </a>
            @endforeach
        </div>

        {{-- Pagination --}}
        @if($listings->hasPages())
            <div class="mt-6 sm:mt-7 max-w-full overflow-x-auto">
                {{ $listings->links() }}
            </div>
        @endif
    @endif
        </div>
    </div>
    </div>
</div>

<script>
    (function() {
        const isMobileScreen = window.innerWidth < 768;
        const targetPerPage = isMobileScreen ? 9 : 16;
        const currentPerPage = @js((int) $listings->perPage());

        try {
            document.cookie = 'sp_per_page=' + targetPerPage + '; path=/; max-age=604800; SameSite=Lax';
        } catch (e) {}

        const url = new URL(window.location.href);
        if (!url.searchParams.has('per_page') && currentPerPage !== targetPerPage && (!url.searchParams.has('page') || url.searchParams.get('page') === '1')) {
            url.searchParams.set('per_page', targetPerPage);
            window.location.replace(url.toString());
        }
    })();
</script>
@endsection
