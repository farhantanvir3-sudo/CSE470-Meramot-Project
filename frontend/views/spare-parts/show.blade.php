@extends('layouts.app')

@section('title', $listing->title . ' — Spare Parts Marketplace | Meramot')

@section('content')
@php
    $shop = $listing->shop;
    $branchTag = $shop?->display_branch_tag;
    $locLabel = collect([$customerLocation['area'] ?? null, $customerLocation['city'] ?? 'Dhaka'])
        ->filter()
        ->unique()
        ->implode(', ') ?: 'your area';

    $offerActive = $listing->isOfferActive();
    $offerWindow = $listing->offerWindowLabel();
    $effBase = $listing->effectiveBasePrice();
    $effMax = $listing->effectiveMaxPrice();
    $normalBase = $listing->resolvedNormalBasePrice();
    $normalMax = $listing->normal_max_price !== null ? (float) $listing->normal_max_price : null;

    $gallery = collect([$listing->image_url])
        ->merge(is_array($listing->gallery_urls) ? $listing->gallery_urls : [])
        ->filter(fn ($u) => is_string($u) && trim($u) !== '')
        ->unique()
        ->values()
        ->all();

    if (empty($gallery)) {
        $gallery = [$listing->fallbackImageUrl()];
    }

    $rawHighlights = is_array($listing->highlights) ? $listing->highlights : [];
    $highlights = [];
    foreach ($rawHighlights as $rawHl) {
        $hlText = trim((string) preg_replace('/\s+/', ' ', (string) $rawHl));
        if ($hlText === '' || preg_match('/^[^:]+:\s*$/', $hlText) === 1) {
            continue;
        }
        $hlText = (string) preg_replace('/\s*:\s*/', ': ', $hlText, 1);
        if (preg_match('/^(?:Assemble|Service)\s+Charge\s*:?\s*(\d+)\s*tk\b.*/i', $hlText, $m) === 1) {
            $hlText = 'Optional Workshop Installation: ৳' . number_format((int) $m[1]) . ' per unit';
        } elseif (preg_match('/^Delivery:\s*Only\s+Bangladesh$/i', $hlText) === 1) {
            $hlText = 'Nationwide Courier Delivery Available';
        } elseif (preg_match('/^Warranty\s*:/i', $hlText) === 1) {
            if ($listing->warranty_days <= 0) {
                $hlText = 'Warranty: 7-Day Platform Buyer Protection (No Vendor Warranty)';
            } else {
                $hlText = 'Warranty: ' . $listing->warranty_days . ' Days';
            }
        }
        $highlights[] = $hlText;
    }
    if (empty($highlights)) {
        $highlights = array_values(array_filter([
            'Condition: ' . ($listing->condition_label ?: 'Brand New'),
            $listing->compatible_model ? ('Compatible Model: ' . $listing->compatible_model) : null,
            'Brand: ' . ($listing->brand ?: 'Universal'),
            $listing->warranty_days > 0
                ? ('Replacement Warranty: ' . $listing->warranty_days . ' Days')
                : 'Quality-Inspected & Tested Prior to Dispatch',
        ]));
    }

    $authRole = auth()->check() ? auth()->user()->role : null;
    $authVendorProfileId = null;
    if ($authRole === 'vendor') {
        $authVendorProfileId = \App\Models\VendorProfile::where('user_id', auth()->id())->value('id');
    }
    $isOwnVendorListing = $authVendorProfileId && $shop && ((int) $shop->vendor_profile_id === (int) $authVendorProfileId);

    $initialQty = max(1, min((int) ($listing->stock_quantity ?: 1), (int) request('qty', 1)));
    $deliveryFee = (float) ($activeQuote['delivery_fee'] ?? 60);
    $commissionRatePct = (float) ($commissionRatePct ?? \App\Services\MarketplacePricingService::resolveOrderFeeRatePct($shop, $customerLocation ?? [], [
        'item_type' => 'spare_part',
        'part_category' => $listing->part_category,
    ]));
    $initialSubtotal = (float) ($activeQuote['subtotal'] ?? ($effBase * $initialQty));
    $initialPlatformFee = $initialSubtotal > 0 ? round($initialSubtotal * ($commissionRatePct / 100), 2) : 0.0;
    $initialCheckoutTotal = round($initialSubtotal + $initialPlatformFee + $deliveryFee, 2);

    $deviceSegment = $deviceSegment ?? (
        in_array($listing->part_category, \App\Http\Controllers\SparePartController::PC_CATEGORIES, true)
            ? ['key' => 'pc', 'label' => 'Laptop & PC Parts']
            : (in_array($listing->part_category, \App\Http\Controllers\SparePartController::MOBILE_CATEGORIES, true)
                ? ['key' => 'mobile', 'label' => 'Mobile Parts']
                : ['key' => 'others', 'label' => 'Repair Tools & Soldering'])
    );

    $installPricing = ($authRole === 'vendor')
        ? ['eligible' => false, 'mode' => 'NONE', 'fee_per_unit' => null, 'source' => null]
        : $listing->resolveInstallationPricing($shop);
    $supportsInstallation = (bool) ($installPricing['eligible'] ?? false);
    $installMode = (string) ($installPricing['mode'] ?? 'NONE');
    $installationFeePerUnit = ($supportsInstallation && $installMode === 'FIXED')
        ? round((float) ($installPricing['fee_per_unit'] ?? 0), 2)
        : 0.0;
    $maxInstallQty = $listing->maxInstallationQuantity();

    $jsPricingConfig = [
        'hasSpecs' => (bool) $listing->has_specs,
        'specLabel' => $listing->spec_label ?: 'Quality',
        'specOptions' => array_values($specOptions),
        'selectedSpecCode' => $selectedSpec['code'] ?? '',
        'effBasePrice' => (float) $effBase,
        'effMaxPrice' => $effMax !== null ? (float) $effMax : null,
        'normalBasePrice' => (float) $normalBase,
        'normalMaxPrice' => $normalMax,
        'offerActive' => (bool) $offerActive,
        'wholesaleEnabled' => (bool) $listing->wholesale_enabled,
        'wholesaleMinQty' => max(2, (int) ($listing->wholesale_min_qty ?: 100)),
        'wholesaleBasePct' => (float) ($listing->wholesale_base_discount_pct ?? 5),
        'wholesaleStepQty' => max(1, (int) ($listing->wholesale_step_qty ?: 100)),
        'wholesaleStepPct' => (float) ($listing->wholesale_step_discount_pct ?? 2),
        'wholesaleMaxPct' => (float) ($listing->wholesale_max_discount_pct ?? 25),
        'supportsInstallation' => $supportsInstallation,
        'installationMode' => $installMode,
        'installationFeePerUnit' => $installationFeePerUnit,
        'maxInstallQty' => $maxInstallQty,
        'commissionRatePct' => $commissionRatePct,
        'deliveryFee' => $deliveryFee,
        'locLabel' => (string) ($locLabel ?? ''),
        'maxStock' => max(0, (int) $listing->stock_quantity),
    ];
@endphp

<div class="max-w-7xl mx-auto px-2.5 sm:px-6 lg:px-8 py-3 sm:py-6">
    {{-- Top Destination Bar (Clean single location pin — no redundant quick city pills) --}}
    <div class="relative z-20 meramot-panel px-3.5 py-2.5 sm:px-4 sm:py-3 mb-3.5 sm:mb-5 flex flex-wrap items-center justify-between gap-2">
        <div class="flex flex-wrap items-center gap-2 text-[11px] sm:text-xs text-[var(--foreground)] min-w-0">
            <div class="flex items-center gap-1.5 min-w-0">
                <span class="font-semibold text-emerald-800 dark:text-[var(--accent-dark)] shrink-0 inline-flex items-center gap-1"><i class="fa-solid fa-location-dot text-emerald-700 dark:text-[var(--accent-dark)]"></i> {{ $supportsInstallation ? 'Pickup &amp; Delivery To:' : 'Deliver To:' }}</span>
                <strong class="px-2.5 py-0.5 rounded-full bg-[var(--mint-50)] border border-[var(--border)] font-semibold truncate max-w-[160px] sm:max-w-none">{{ $locLabel }}</strong>
            </div>
            <span class="text-[var(--muted-foreground)] shrink-0 tabular-nums inline-flex items-center gap-1">
                <i class="fa-solid fa-truck text-[11px]"></i> Platform Courier: <strong class="text-[var(--foreground)] font-semibold">৳{{ number_format($deliveryFee, 0) }}</strong>
                <span class="hidden sm:inline">({{ $activeQuote['distance_formatted'] ?? '—' }}, ETA {{ $activeQuote['eta_label'] ?? 'Same day' }})</span>
                <span class="sm:hidden">({{ $activeQuote['eta_label'] ?? 'Same day' }})</span>
            </span>
        </div>
        <button type="button"
                onclick="if(window.openMeramotLocationModal){window.openMeramotLocationModal();}"
                class="meramot-btn-primary shrink-0 px-3.5 py-1.5 text-[11px]">
            <i class="fa-solid fa-location-dot text-[10px]"></i><span>Change Location</span>
        </button>
    </div>

    {{-- Main 2-Column Product Showcase --}}
    <div class="grid grid-cols-1 lg:grid-cols-12 gap-3.5 sm:gap-6">
        {{-- Left Column: Product Gallery + Seller Card (Desktop) --}}
        <div class="lg:col-span-5 space-y-4">
            <div class="meramot-panel p-3 sm:p-4">
                {{-- Main Image Frame with Compact Red "Sale!" Tag on Top-Left --}}
                <div data-keep-light class="relative aspect-[4/3] sm:aspect-square max-h-[280px] sm:max-h-none rounded-md bg-white dark:bg-[#edf5ed] border border-[var(--border)] overflow-hidden flex items-center justify-center p-2.5 sm:p-4">
                    @if($offerActive)
                        <span id="spSaleCircleBadge"
                              class="absolute top-2.5 left-2.5 sm:top-3 sm:left-3 z-20 rounded px-2 py-0.5 bg-red-600 text-white text-[11px] font-semibold tracking-tight leading-none shadow-sm select-none"
                              title="{{ $offerWindow }}">
                            Sale!
                        </span>
                    @endif

                    @if(!empty($hasActiveSearchQuery) && $listing->is_best_deal && $competingListings->count() > 1)
                        <span class="absolute top-2.5 right-2.5 sm:top-3 sm:right-3 z-20 px-2.5 py-1 rounded bg-emerald-900 text-white text-[10px] sm:text-xs font-semibold shadow-sm">
                            Best Deal
                        </span>
                    @endif

                    <img id="spMainProductImage"
                         src="{{ $gallery[0] ?: $listing->fallbackImageUrl() }}"
                         alt="{{ $listing->title }}"
                         decoding="async"
                         onerror="this.onerror=null;this.src='{{ e($listing->fallbackImageUrl()) }}';"
                         class="w-full h-full object-contain transition duration-300">
                </div>

                {{-- Thumbnail Strip --}}
                @if(count($gallery) > 1)
                    <div class="flex items-center gap-2.5 mt-3 overflow-x-auto no-scrollbar pb-1">
                        @foreach($gallery as $gIdx => $gUrl)
                            <button type="button"
                                    onclick="window.spSwitchGalleryImage('{{ e($gUrl) }}', this)"
                                    data-keep-light
                                    class="sp-thumb-btn w-16 h-16 rounded-xl border-2 {{ $gIdx === 0 ? 'border-emerald-800 ring-2 ring-emerald-700/25' : 'border-emerald-900/15 opacity-80 hover:opacity-100' }} bg-white dark:bg-[#edf5ed] p-1.5 shrink-0 overflow-hidden transition">
                                <img src="{{ $gUrl ?: $listing->fallbackImageUrl() }}"
                                     alt="Thumbnail {{ $gIdx + 1 }}"
                                     loading="lazy"
                                     decoding="async"
                                     onerror="this.onerror=null;this.src='{{ e($listing->fallbackImageUrl()) }}';"
                                     class="w-full h-full object-contain">
                            </button>
                        @endforeach
                    </div>
                @endif
            </div>

            {{-- Attached Seller / Workshop Card (Desktop Left Column) --}}
            @if($shop)
                <div class="hidden lg:block meramot-shop-tile p-4 space-y-3">
                    <div class="flex items-start justify-between gap-3">
                        <div>
                            <div class="text-[11px] font-semibold uppercase tracking-wider text-[var(--accent-dark)]">Sold &amp; Dispatched By</div>
                            <div class="flex items-center gap-1.5 flex-wrap mt-0.5">
                                <span class="text-emerald-700 font-bold">✔</span>
                                <h2 class="text-base font-semibold text-[var(--foreground)]">{{ $shop->name }}</h2>
                                @if($branchTag)
                                    <span class="px-2 py-0.5 rounded bg-[var(--accent-dark)] text-[var(--accent-foreground)] text-[11px] font-bold">
                                        {{ $branchTag }}
                                    </span>
                                @endif
                            </div>
                            <p class="text-xs text-[var(--muted-foreground)] mt-1">
                                📍 {{ collect([$shop->address, $shop->area, $shop->city])->filter()->unique()->implode(', ') }}
                            </p>
                        </div>
                        <div class="text-right shrink-0 tabular-nums">
                            <div class="inline-flex items-center gap-1 px-2.5 py-1 rounded-md bg-amber-50 border border-amber-200 text-xs font-semibold text-amber-900">
                                ★ {{ ((float) ($shop->rating ?? 0)) > 0 ? number_format((float) $shop->rating, 1) : '4.8' }}
                            </div>
                            <div class="text-[11px] text-[var(--muted-foreground)] mt-1">
                                {{ $activeQuote['distance_formatted'] ?? '' }} away
                            </div>
                        </div>
                    </div>

                    <div class="grid grid-cols-3 gap-2 pt-2 border-t border-[var(--border)] text-center text-xs tabular-nums">
                        <div class="meramot-inset p-2">
                            <div class="text-[10px] text-[var(--muted-foreground)] font-semibold">Dispatch</div>
                            <div class="font-semibold text-[var(--foreground)]">~{{ max(1, (int) $listing->handling_hours) }}h</div>
                        </div>
                        <div class="meramot-inset p-2">
                            <div class="text-[10px] text-[var(--muted-foreground)] font-semibold">Courier Fee</div>
                            <div class="font-semibold text-[var(--foreground)]">৳{{ number_format($deliveryFee, 0) }}</div>
                        </div>
                        <div class="meramot-inset p-2">
                            <div class="text-[10px] text-[var(--muted-foreground)] font-semibold">Warranty</div>
                            <div class="font-semibold text-[var(--foreground)]">
                                {{ $listing->warranty_days > 0 ? ($listing->warranty_days . ' Days') : 'Check-on-Delivery' }}
                            </div>
                        </div>
                    </div>

                    <div class="flex flex-wrap items-center gap-2 pt-1">
                        <a href="{{ route('spare-parts.index', ['seller_shop_id' => $shop->id]) }}"
                           class="meramot-btn-secondary flex-1 min-h-[40px] text-center">
                            🔩 All Parts from Seller
                        </a>
                        <a href="{{ route('shops.show', ['slug' => $shop->slug]) }}"
                           class="meramot-btn-secondary flex-1 min-h-[40px] text-center bg-[var(--card)]">
                            🏪 Workshop Profile
                        </a>
                    </div>
                </div>
            @endif
        </div>

        {{-- Right Column: Specs, Offer Price, Wholesale Tiers & Order Form --}}
        <div class="lg:col-span-7 space-y-4">
            <div class="meramot-panel p-4 sm:p-6 space-y-4">
                {{-- Compact Horizontally-Slidable Folder-Path Breadcrumb (Mobile & Desktop Friendly) --}}
                @php
                    $inferredSubCategory = \App\Http\Controllers\SparePartController::inferSubCategoryForListing($listing);
                @endphp
                <nav aria-label="Category folder path"
                     class="flex items-center gap-1.5 overflow-x-auto no-scrollbar whitespace-nowrap px-3 py-1.5 rounded-md bg-[var(--mint-100)] border border-[var(--border)] text-[11px] sm:text-xs font-mono text-[var(--foreground)]">
                    <a href="{{ route('spare-parts.index') }}" class="shrink-0 font-bold text-[var(--accent-dark)] hover:underline">
                        📁 Spare Parts
                    </a>
                    <span class="opacity-40 shrink-0">/</span>
                    <a href="{{ route('spare-parts.index', ['device_type' => $deviceSegment['key']]) }}" class="shrink-0 font-semibold text-[var(--foreground)] hover:underline">
                        {{ $deviceSegment['label'] }}
                    </a>
                    <span class="opacity-40 shrink-0">/</span>
                    <a href="{{ route('spare-parts.index', ['part_category' => $listing->part_category]) }}" class="shrink-0 font-bold text-[var(--foreground)] hover:underline">
                        {{ $listing->part_category }}
                    </a>
                    @if($inferredSubCategory)
                        <span class="opacity-40 shrink-0">/</span>
                        <a href="{{ route('spare-parts.index', ['part_category' => $listing->part_category, 'sub_category' => $inferredSubCategory['key']]) }}" class="shrink-0 font-bold text-[var(--accent-dark)] hover:underline">
                            {{ $inferredSubCategory['label'] }}
                        </a>
                    @endif
                    <span class="opacity-40 shrink-0">/</span>
                    <a href="{{ route('spare-parts.index', array_filter(['part_category' => $listing->part_category, 'sub_category' => $inferredSubCategory['key'] ?? null, 'brand' => $listing->brand])) }}" class="shrink-0 font-semibold text-[var(--accent-dark)] hover:underline">
                        {{ $listing->brand }}
                    </a>
                    @if($listing->sku)
                        <span class="opacity-40 shrink-0">/</span>
                        <span class="shrink-0 text-[var(--muted-foreground)]">SKU: {{ $listing->sku }}</span>
                    @endif
                </nav>

                {{-- Title --}}
                <h1 class="text-xl sm:text-2xl font-bold tracking-tight text-[var(--foreground)] leading-snug">
                    {{ $listing->title }}
                </h1>

                {{-- Sold Count + Stock Pill (LaptopWorld / Etel Style) --}}
                <div class="flex flex-wrap items-center gap-2.5">
                    <span class="inline-flex items-center px-3 py-1 rounded-md bg-amber-300/90 dark:bg-amber-500/20 text-emerald-950 dark:text-amber-200 dark:border dark:border-amber-400/40 text-xs font-semibold shadow-sm">
                        Total sold - {{ number_format((int) $listing->sold_count) }}
                    </span>

                    @if($isOwnVendorListing && (int) ($listing->returned_count ?? 0) > 0)
                        <span class="inline-flex items-center px-2.5 py-1 rounded-md bg-slate-100 text-slate-800 text-xs font-semibold border border-slate-300">
                            Returned - {{ number_format((int) $listing->returned_count) }}
                        </span>
                    @endif

                    @if($listing->stock_quantity > 0)
                        <span class="inline-flex items-center gap-1 px-2.5 py-1 rounded-md bg-emerald-100 text-emerald-900 text-xs font-bold">
                            ● In Stock (<span id="spStockCountLabel">{{ number_format((int) $listing->stock_quantity) }}</span> available)
                        </span>
                    @else
                        <span class="inline-flex items-center gap-1 px-2.5 py-1 rounded-md bg-red-100 text-red-800 text-xs font-bold">
                            ● Out of Stock
                        </span>
                    @endif

                    @if($competingListings->count() > 1)
                        <a href="#compare-sellers"
                           onclick="event.preventDefault(); const el = document.getElementById('compare-sellers'); if (el) el.scrollIntoView({ behavior: 'smooth', block: 'start' });"
                           class="inline-flex items-center gap-1 px-2.5 py-1 rounded-md bg-emerald-50 border border-emerald-900/15 text-emerald-900 text-xs font-bold hover:bg-emerald-100 transition">
                            ⚖️ {{ $competingListings->count() }} Sellers from ৳{{ number_format($competingListings->min(fn($c) => $c->effectiveBasePrice()), 0) }}
                        </a>
                    @endif
                </div>

                {{-- Price & Offer Banner Block --}}
                <div class="rounded-[18px] {{ $offerActive ? 'bg-red-50/70 dark:bg-rose-950/30 border-red-200 dark:border-rose-500/35' : 'bg-emerald-50/70 dark:bg-emerald-950/30 border-emerald-900/15 dark:border-[var(--border)]' }} border p-4 space-y-1.5">
                    @if($offerActive)
                        <div class="flex flex-wrap items-center gap-2 mb-1">
                            <span class="inline-flex items-center gap-1 px-2.5 py-0.5 rounded bg-red-600 text-white text-[11px] font-semibold uppercase tracking-wide">
                                🔴 Sale! {{ number_format($listing->effectiveOfferPercent(), 0) }}% Off
                            </span>
                            <span class="text-xs font-bold text-red-800 dark:text-rose-200">
                                {{ $offerWindow }}
                            </span>
                        </div>
                    @endif

                    <div id="spPriceDisplayRow" class="flex items-baseline gap-2.5 flex-wrap tabular-nums">
                        @if($listing->has_specs && !$selectedSpec && $effMax && $effMax > $effBase)
                            @if($offerActive && $normalBase > $effBase)
                                <span class="text-sm sm:text-base font-semibold text-slate-400 line-through">
                                    ৳{{ number_format($normalBase, 2) }}{{ $normalMax && $normalMax > $normalBase ? (' – ৳' . number_format($normalMax, 2)) : '' }}
                                </span>
                            @endif
                            <span class="text-2xl sm:text-3xl font-semibold {{ $offerActive ? 'text-red-600 dark:text-rose-400' : 'text-emerald-950 dark:text-[var(--foreground)]' }}">
                                ৳{{ number_format($effBase, 2) }} – ৳{{ number_format($effMax, 2) }}
                            </span>
                        @else
                            @php
                                $dispPrice = $selectedSpec ? (float) $selectedSpec['price'] : $effBase;
                                $dispNormal = $selectedSpec ? (float) ($selectedSpec['normal_price'] ?? $dispPrice) : $normalBase;
                            @endphp
                            @if($offerActive && $dispNormal > $dispPrice)
                                <span class="text-base sm:text-lg font-semibold text-slate-400 line-through">
                                    ৳{{ number_format($dispNormal, 2) }}
                                </span>
                            @endif
                            <span class="text-2xl sm:text-3xl font-semibold {{ ($offerActive && $dispNormal > $dispPrice) ? 'text-red-600 dark:text-rose-400' : 'text-emerald-950 dark:text-[var(--foreground)]' }}">
                                ৳{{ number_format($dispPrice, 2) }}
                            </span>
                        @endif
                        <span class="text-xs font-semibold text-emerald-900/70 dark:text-[var(--muted-foreground)]" id="spPerUnitHint">per unit</span>
                    </div>

                    @if((!empty($hasActiveSearchQuery) || !empty($isPriceLowSort)) && !$listing->is_best_deal && $bestDealListing)
                        <div class="pt-1 text-xs text-amber-900 dark:text-amber-200 font-semibold flex flex-wrap items-center gap-2">
                            <span>Lower Sub Total available from <strong>{{ $bestDealListing->shop?->name }}</strong> at <strong>৳{{ number_format($bestDealListing->landed_quote['subtotal_amount'] ?? $bestDealListing->landed_quote['landed_total'], 0) }}</strong>.</span>
                            <a href="{{ route('spare-parts.show', array_filter(['slug' => $bestDealListing->slug, 'q' => $activeSearchQuery ?? null, 'sort' => !empty($isPriceLowSort) ? 'lowest_price' : null])) }}" class="underline font-semibold text-emerald-900 dark:text-[var(--accent-dark)]">
                                View Best Deal →
                            </a>
                        </div>
                    @endif
                </div>

                {{-- Highlights Card (Etel & LaptopWorld Style) --}}
                <div class="meramot-inset p-3.5 sm:p-4">
                    <div class="text-xs font-semibold uppercase tracking-wider text-[var(--accent-dark)] mb-2">Highlights &amp; Specifications</div>
                    <ul class="space-y-1.5 text-xs sm:text-sm text-[var(--foreground)]">
                        @foreach($highlights as $hl)
                            <li class="flex items-start gap-2">
                                <span class="text-emerald-700 font-bold mt-0.5">•</span>
                                <span>{{ $hl }}</span>
                            </li>
                        @endforeach
                    </ul>
                </div>

                {{-- Separate Meramot Warranty Protection Registry Card --}}
                @php
                    $spWarranty = $listing->warrantyCoverage;
                    $effWarrantyDays = (int) ($spWarranty?->duration_days ?? $listing->warranty_days ?? 0);
                @endphp
                @if($spWarranty || $effWarrantyDays > 0)
                    @php
                        $spRemedies = $spWarranty
                            ? $spWarranty->remedyBadges()
                            : ['Replacement', 'Free Repair', 'Refund'];
                    @endphp
                    <div class="rounded-lg bg-emerald-50/75 border border-emerald-700/25 p-3 sm:p-3.5 space-y-2" data-listing-warranty-card>
                        <div class="inline-flex items-center gap-1.5 text-xs font-bold text-emerald-950">
                            <i class="fa-solid fa-shield-halved text-emerald-700"></i>
                            <span>Meramot Verified {{ $effWarrantyDays }}-Day Warranty</span>
                        </div>
                        <div class="flex flex-wrap items-center gap-1.5 text-[10px]">
                            <span class="text-emerald-900/75 font-semibold">Covered remedies:</span>
                            @foreach($spRemedies as $remLabel)
                                <span class="rounded bg-white border border-emerald-700/25 px-2 py-0.5 font-bold text-emerald-900">✓ {{ $remLabel }}</span>
                            @endforeach
                        </div>
                        @if($spWarranty?->terms)
                            <p class="text-[11px] text-emerald-900/80 leading-snug">
                                {{ $spWarranty->terms }}
                            </p>
                        @endif
                    </div>
                @else
                    <div class="rounded-lg bg-amber-50/90 border border-amber-400/75 p-3 sm:p-3.5 space-y-2" data-listing-platform-warranty-card>
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <div class="inline-flex items-center gap-1.5 text-xs font-bold text-amber-950">
                                <i class="fa-solid fa-shield-halved text-amber-600"></i>
                                <span>Meramot 7-Day Platform Buyer Protection</span>
                            </div>
                            <span class="rounded bg-amber-100 border border-amber-300 px-2 py-0.5 text-[10px] font-bold text-amber-900">
                                No Vendor Warranty
                            </span>
                        </div>
                        <p class="text-[11px] text-amber-950/90 leading-relaxed">
                            No extended vendor warranty is offered for this item. Your order is still protected by Meramot for 7 days after delivery — if the item arrives defective or not as described, submit a proof-backed claim from your Past Orders for Admin settlement.
                        </p>
                        <div class="flex flex-wrap items-center justify-between gap-2 text-[10px]">
                            <div class="flex flex-wrap items-center gap-1.5">
                                <span class="rounded bg-white border border-amber-300 px-2 py-0.5 font-bold text-amber-900">✓ 7-Day Window</span>
                                <span class="rounded bg-white border border-amber-300 px-2 py-0.5 font-bold text-amber-900">✓ Proof-Based Review</span>
                                <span class="rounded bg-white border border-amber-300 px-2 py-0.5 font-bold text-amber-900">✓ Admin-Settled Claim</span>
                            </div>
                            <a href="{{ route('about') }}#buyer-protection" class="font-bold text-amber-900 underline hover:text-amber-700">
                                How protection works &rarr;
                            </a>
                        </div>
                    </div>
                @endif

                {{-- Order / Add-to-Cart Form --}}
                <form id="spOrderForm" action="{{ route('cart.add') }}" method="POST" class="space-y-4">
                    @csrf
                    <input type="hidden" name="spare_part_id" value="{{ $listing->id }}">
                    <input type="hidden" name="buy_now" id="spBuyNowInput" value="0">

                    {{-- Dynamic Spec Selector (Etel / LaptopWorld Quality Grades) --}}
                    @if($listing->has_specs && !empty($specOptions))
                        <div id="spSpecContainer" class="rounded-[18px] bg-emerald-50/60 dark:bg-emerald-950/35 border border-emerald-900/20 dark:border-[var(--border)] p-3.5 sm:p-4 space-y-2.5">
                            <div class="flex items-center justify-between gap-2">
                                <label for="spSpecSelect" class="text-xs sm:text-sm font-semibold text-emerald-950 dark:text-[var(--foreground)]">
                                    {{ $listing->spec_label ?: 'Quality' }}:
                                </label>
                                <span class="px-2 py-0.5 rounded bg-amber-100 text-amber-900 border border-amber-300 text-[10px] font-semibold uppercase">
                                    Required — Prices Vary by Spec
                                </span>
                            </div>

                            {{-- Dropdown Select (Compact single spec picker) --}}
                            <select id="spSpecSelect"
                                    name="spec_code"
                                    onchange="window.spOnSpecChange(this.value)"
                                    class="meramot-input font-bold">
                                <option value="">Choose an option</option>
                                @foreach($specOptions as $opt)
                                    @php $optStock = max(0, (int) ($opt['stock'] ?? 0)); @endphp
                                    <option value="{{ $opt['code'] }}"
                                            {{ $optStock <= 0 ? 'disabled' : '' }}
                                            {{ ($selectedSpec && $selectedSpec['code'] === $opt['code']) ? 'selected' : '' }}>
                                        {{ $opt['name'] }}{{ !empty($opt['subtitle']) ? (' — ' . $opt['subtitle']) : '' }}
                                        (৳{{ number_format((float) $opt['price'], 0) }}){{ $optStock <= 0 ? ' — Out of stock' : '' }}
                                    </option>
                                @endforeach
                            </select>

                            <p id="spSpecValidationError" class="hidden text-xs font-semibold text-red-600 pt-1">
                                ⚠ Please select a {{ $listing->spec_label ?: 'Quality' }} option above before adding to cart.
                            </p>
                        </div>
                    @endif

                    {{-- AliExpress-Style Progressive Wholesale Tiers --}}
                    @if($listing->wholesale_enabled && !empty($wholesaleTiers))
                        <div class="rounded-[18px] bg-amber-50/75 dark:bg-amber-950/30 border border-amber-300/70 p-3.5 sm:p-4 space-y-2.5">
                            <div class="flex flex-wrap items-center justify-between gap-1.5">
                                <div class="text-xs sm:text-sm font-semibold text-emerald-950 dark:text-[var(--foreground)] flex flex-wrap items-center gap-1.5">
                                    <span>📦 Wholesale Bulk Discount</span>
                                    <span class="px-2.5 py-0.5 rounded bg-emerald-900 text-white text-[10px] font-semibold">
                                        Save {{ number_format((float) $listing->wholesale_base_discount_pct, 0) }}% on {{ (int) $listing->wholesale_min_qty }}+ pcs • Extra {{ number_format((float) $listing->wholesale_step_discount_pct, 0) }}% off / {{ (int) $listing->wholesale_step_qty }} pcs
                                    </span>
                                </div>
                                <span class="text-[11px] font-semibold text-emerald-900/75 dark:text-[var(--muted-foreground)]">Click any tier to apply qty</span>
                            </div>

                            <div class="grid grid-cols-2 sm:grid-cols-5 gap-2" id="spWholesaleTierGrid">
                                @foreach($wholesaleTiers as $tIdx => $tier)
                                    <button type="button"
                                            data-min-qty="{{ $tier['min_qty'] }}"
                                            data-max-qty="{{ $tier['max_qty'] ?? '' }}"
                                            data-pct="{{ $tier['discount_pct'] }}"
                                            onclick="window.spApplyQuantity({{ (int) $tier['min_qty'] }})"
                                            class="sp-wholesale-card rounded-md p-2 text-left border transition tabular-nums {{ $tIdx === 0 ? 'bg-[var(--accent-dark)] text-[var(--accent-foreground)] border-[var(--accent-dark)]' : 'bg-white dark:bg-[var(--card)] hover:bg-amber-100/60 text-[var(--foreground)] border-amber-300/80' }}">
                                        <div class="text-[10px] font-bold opacity-85">{{ $tier['range_label'] }}</div>
                                        <div class="sp-tier-price text-xs sm:text-sm font-semibold mt-0.5">
                                            ৳{{ number_format((float) $tier['unit_price'], 0) }}
                                        </div>
                                        <div class="text-[10px] font-semibold {{ $tier['discount_pct'] > 0 ? 'text-red-600 sp-tier-badge' : 'opacity-70' }}">
                                            {{ $tier['discount_pct'] > 0 ? (number_format((float) $tier['discount_pct'], 0) . '% OFF') : 'Standard' }}
                                        </div>
                                    </button>
                                @endforeach
                            </div>
                        </div>
                    @endif

                    {{-- Optional Certified Workshop Installation (Industry-Standard Retail Cap: Max 3 units) --}}
                    @if($supportsInstallation)
                        <label id="spInstallToggleCard"
                               for="spIncludeInstallation"
                               class="flex items-start gap-3 rounded-lg border border-[var(--border)] bg-white dark:bg-[var(--mint-100)] p-3.5 cursor-pointer hover:border-[var(--accent-dark)]/50 transition">
                            <input type="checkbox"
                                   id="spIncludeInstallation"
                                   name="include_installation"
                                   value="1"
                                   onchange="window.spRecalculateLiveQuote()"
                                   {{ $initialQty > $maxInstallQty ? 'disabled' : '' }}
                                   class="mt-0.5 h-4 w-4 rounded border-[var(--border)] text-[var(--accent-dark)] focus:ring-[var(--accent-dark)]">
                            <div class="min-w-0 flex-1">
                                <div class="flex flex-wrap items-center justify-between gap-2">
                                    <span class="text-xs sm:text-sm font-semibold text-[var(--foreground)]">
                                        Include Certified Workshop Installation
                                    </span>
                                    @if($installMode === 'FIXED')
                                        <span class="px-2 py-0.5 rounded bg-emerald-100 text-emerald-950 text-[11px] font-semibold tabular-nums">
                                            +৳{{ number_format($installationFeePerUnit, 0) }} / unit
                                        </span>
                                    @else
                                        <span class="px-2 py-0.5 rounded bg-amber-100 text-amber-900 text-[11px] font-semibold">
                                            Request Vendor Quote
                                        </span>
                                    @endif
                                </div>
                                <p class="text-[11px] text-[var(--muted-foreground)] mt-0.5">
                                    @if($installMode === 'FIXED')
                                        Fitted at {{ $shop?->name ?? 'seller workshop' }} by certified technicians • Limited to retail orders of 1–{{ $maxInstallQty }} units.
                                    @else
                                        Ask {{ $shop?->name ?? 'workshop' }} to quote installation price per unit • Limited to retail orders of 1–{{ $maxInstallQty }} units.
                                    @endif
                                </p>
                                <p id="spInstallLimitNotice" class="{{ $initialQty > $maxInstallQty ? '' : 'hidden' }} text-[11px] font-bold text-amber-800 dark:text-amber-300 mt-1">
                                    Workshop installation is capped at {{ $maxInstallQty }} units and is automatically disabled for bulk/wholesale quantities.
                                </p>
                            </div>
                        </label>
                    @endif

                    {{-- Quantity Stepper + Live Landed Total Calculator --}}
                    <div class="rounded-lg bg-[var(--mint-100)] border border-[var(--border)] p-3.5 sm:p-4 space-y-3">
                        <div class="flex flex-wrap items-center justify-between gap-3">
                            <div>
                                <label for="spQuantityInput" class="block text-xs font-semibold text-[var(--foreground)]">
                                    Order Quantity
                                </label>
                                <span class="text-[11px] text-[var(--muted-foreground)]">
                                    Available for single-unit orders and bulk trade quantities
                                </span>
                            </div>

                            <div class="flex items-center gap-1.5">
                                <button type="button"
                                        data-console-plain
                                        onclick="window.spStepQuantity(-1)"
                                        class="w-9 h-9 rounded-md bg-white dark:bg-[var(--card)] border border-[var(--border)] text-[var(--foreground)] font-semibold hover:bg-[var(--mint-200)] transition">
                                    −
                                </button>
                                <input type="number"
                                       id="spQuantityInput"
                                       name="quantity"
                                       min="1"
                                       max="{{ max(1, (int) $listing->stock_quantity) }}"
                                       value="{{ $initialQty }}"
                                       oninput="window.spRecalculateLiveQuote()"
                                       class="w-20 h-9 rounded-md bg-white dark:bg-[var(--card)] border border-[var(--border)] text-center text-sm font-semibold text-[var(--foreground)] tabular-nums focus:outline-none focus:ring-2 focus:ring-[var(--accent-dark)]">
                                <button type="button"
                                        data-console-plain
                                        onclick="window.spStepQuantity(1)"
                                        class="w-9 h-9 rounded-md bg-white dark:bg-[var(--card)] border border-[var(--border)] text-[var(--foreground)] font-semibold hover:bg-[var(--mint-200)] transition">
                                    +
                                </button>
                            </div>
                        </div>

                        {{-- Live Transparent Fee Breakdown --}}
                        <div class="rounded-[14px] bg-white/95 dark:bg-[var(--card)] border border-[var(--border)] p-3 space-y-1.5 text-xs tabular-nums">
                            <div class="flex items-center justify-between">
                                <span class="text-emerald-900/80 dark:text-[var(--muted-foreground)]">Unit Price:</span>
                                <span class="font-semibold text-emerald-950 dark:text-[var(--foreground)]">
                                    <span id="spLiveUnitPrice">৳{{ number_format((float) $activeQuote['effective_unit_price'], 2) }}</span>
                                    <span id="spWholesaleActivePill" class="hidden ml-1 px-2 py-0.5 rounded bg-emerald-900 text-white text-[10px] font-semibold"></span>
                                </span>
                            </div>
                            <div class="flex items-center justify-between">
                                <span class="text-emerald-900/80 dark:text-[var(--muted-foreground)]">Items Subtotal (<span id="spLiveQtyLabel">{{ $initialQty }}</span> pcs):</span>
                                <span class="font-bold text-emerald-950 dark:text-[var(--foreground)]" id="spLiveSubtotal">৳{{ number_format($initialSubtotal, 2) }}</span>
                            </div>
                            <div id="spLiveInstallRow" class="hidden items-center justify-between {{ $installMode === 'FIXED' ? 'text-emerald-900 dark:text-emerald-300' : 'text-amber-800 dark:text-amber-300' }} font-semibold">
                                <span id="spLiveInstallLabel">Workshop Installation (<span id="spLiveInstallQty">0</span> × ৳{{ number_format($installationFeePerUnit, 0) }}):</span>
                                <span id="spLiveInstallFee">৳0.00</span>
                            </div>
                            <div id="spLiveSavingsRow" class="{{ (($activeQuote['wholesale_savings'] ?? 0) + ($activeQuote['offer_savings'] ?? 0)) > 0 ? 'flex' : 'hidden' }} items-center justify-between text-red-600 dark:text-rose-400 font-bold">
                                <span>Total Promo &amp; Wholesale Savings:</span>
                                <span id="spLiveSavingsAmount">−৳{{ number_format((float) (($activeQuote['wholesale_savings'] ?? 0) + ($activeQuote['offer_savings'] ?? 0)), 2) }}</span>
                            </div>
                            <div class="flex items-center justify-between">
                                <span class="text-emerald-900/80 dark:text-[var(--muted-foreground)]">Service &amp; Buyer Protection Fee:</span>
                                <span class="font-bold text-amber-800 dark:text-amber-300" id="spLivePlatformFee">৳{{ number_format($initialPlatformFee, 2) }}</span>
                            </div>
                            <div class="flex items-center justify-between">
                                <span id="spLiveDeliveryLabel" class="text-emerald-900/80 dark:text-[var(--muted-foreground)]">Courier Delivery ({{ $locLabel }}):</span>
                                <span class="font-bold text-emerald-950 dark:text-[var(--foreground)]">৳{{ number_format($deliveryFee, 2) }}</span>
                            </div>
                            <div class="flex items-center justify-between pt-1.5 border-t border-emerald-900/10 dark:border-[var(--border)] text-sm">
                                <span class="font-semibold text-emerald-950 dark:text-[var(--foreground)]">Sub Total:</span>
                                <span class="font-semibold text-emerald-900 dark:text-[var(--accent-dark)] text-base" id="spLiveLandedTotal">
                                    ৳{{ number_format($initialCheckoutTotal, 2) }}
                                </span>
                            </div>
                        </div>
                    </div>

                    {{-- Role-Aware Purchase Actions --}}
                    @if($authRole === 'admin')
                        <div class="rounded-xl bg-amber-50 border border-amber-300 p-3 text-xs font-bold text-amber-950">
                            Admin Preview Mode — Ordering is disabled for administrator accounts.
                        </div>
                    @elseif($isOwnVendorListing)
                        <div class="rounded-xl bg-amber-50 border border-amber-300 p-3.5 space-y-2">
                            <div class="text-xs font-semibold text-amber-950">
                                Listed by your workshop &middot; {{ $shop->name }}
                            </div>
                            <p class="text-xs text-amber-900">
                                You can order spare parts from any <strong>other</strong> vendor on Meramot, or manage your stock, offer dates, and wholesale tiers in your Vendor Dashboard.
                            </p>
                            <div class="flex flex-wrap gap-2 pt-1">
                                <a href="{{ route('vendor.dashboard', ['tab' => 'spare_parts', 'sp_q' => $listing->title]) }}"
                                   class="meramot-btn-primary px-4 py-2 text-xs font-bold">
                                    ✏️ Edit Listing in Vendor Dashboard
                                </a>
                                @if($competingListings->count() > 1)
                                    <a href="#compare-sellers"
                                       onclick="event.preventDefault(); const el = document.getElementById('compare-sellers'); if (el) el.scrollIntoView({ behavior: 'smooth', block: 'start' });"
                                       class="meramot-btn-secondary px-4 py-2 text-xs font-bold">
                                        Order from Another Seller ({{ $competingListings->count() - 1 }})
                                    </a>
                                @endif
                            </div>
                        </div>
                    @elseif($listing->stock_quantity <= 0)
                        <button type="button" disabled
                                class="w-full py-3 rounded-full bg-slate-300 dark:bg-slate-700 text-slate-600 dark:text-slate-200 text-sm font-semibold cursor-not-allowed">
                            Currently Out of Stock
                        </button>
                    @else
                        @if($authRole === 'vendor')
                            <div class="rounded-xl bg-emerald-50 border border-emerald-900/20 px-3.5 py-2 text-xs text-emerald-950 font-semibold">
                                🤝 <strong>B2B Workshop Procurement:</strong> Signed in as a Vendor — you can purchase spare parts &amp; bulk wholesale stock directly from other verified sellers.
                            </div>
                        @endif

                        <div class="grid grid-cols-2 gap-2.5 sm:gap-3">
                            <button type="submit"
                                    id="spAddToCartBtn"
                                    onclick="return window.spPrepareSubmit(false)"
                                    class="meramot-btn-secondary w-full min-h-[44px] py-2.5 sm:py-3 px-3 sm:px-5 text-xs sm:text-sm disabled:opacity-50 disabled:cursor-not-allowed">
                                🛒 Add to Cart
                            </button>
                            <button type="submit"
                                    id="spOrderNowBtn"
                                    onclick="return window.spPrepareSubmit(true)"
                                    class="meramot-btn-primary w-full min-h-[44px] py-2.5 sm:py-3 px-3 sm:px-5 text-xs sm:text-sm disabled:opacity-50 disabled:cursor-not-allowed">
                                ⚡ Order Now
                            </button>
                        </div>
                    @endif
                </form>
            </div>

            {{-- Attached Seller / Workshop Card (Mobile — placed cleanly after CTA) --}}
            @if($shop)
                <div class="lg:hidden meramot-shop-tile p-4 space-y-2.5">
                    <div class="flex items-start justify-between gap-2.5">
                        <div class="min-w-0">
                            <div class="text-[10px] font-semibold uppercase tracking-wider text-emerald-800">Sold &amp; Dispatched By</div>
                            <div class="flex items-center gap-1.5 flex-wrap mt-0.5">
                                <span class="text-emerald-700 font-bold">✔</span>
                                <h2 class="text-sm font-semibold text-[var(--foreground)]">{{ $shop->name }}</h2>
                                @if($branchTag)
                                    <span class="px-1.5 py-0.5 rounded bg-emerald-900 text-white text-[10px] font-bold">
                                        {{ $branchTag }}
                                    </span>
                                @endif
                            </div>
                            <p class="text-[11px] text-[var(--muted-foreground)] mt-0.5 truncate">
                                📍 {{ collect([$shop->area, $shop->city])->filter()->unique()->implode(', ') }}
                            </p>
                        </div>
                        <div class="text-right shrink-0">
                            <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded bg-amber-50 border border-amber-200 text-[11px] font-semibold text-amber-900">
                                ★ {{ ((float) ($shop->rating ?? 0)) > 0 ? number_format((float) $shop->rating, 1) : '4.8' }}
                            </span>
                            <div class="text-[10px] text-[var(--muted-foreground)] mt-0.5">{{ $activeQuote['distance_formatted'] ?? '' }}</div>
                        </div>
                    </div>

                    <div class="grid grid-cols-2 gap-2 pt-1">
                        <a href="{{ route('spare-parts.index', ['seller_shop_id' => $shop->id]) }}"
                           class="meramot-btn-secondary min-h-[40px] text-center text-[11px] py-2">
                            🔩 All Parts from Seller
                        </a>
                        <a href="{{ route('shops.show', ['slug' => $shop->slug]) }}"
                           class="meramot-btn-secondary min-h-[40px] text-center bg-[var(--card)] text-[11px] py-2">
                            🏪 Workshop Profile
                        </a>
                    </div>
                </div>
            @endif
        </div>
    </div>

    {{-- Multi-Seller Comparison Table (eBay / Location-Aware Best Deal Engine) --}}
    <section id="compare-sellers" class="mt-8 meramot-panel p-4 sm:p-6">
        <div class="mb-4">
            <h2 class="text-lg sm:text-xl font-semibold text-[var(--foreground)]">
                Compare All {{ $competingListings->count() }} {{ Str::plural('Seller', $competingListings->count()) }}
            </h2>
            <p class="text-xs text-[var(--muted-foreground)]">
                Compare verified workshop offers side by side, with estimated doorstep delivery to {{ $locLabel }}.
            </p>
        </div>

        <div class="space-y-3">
            @foreach($competingListings as $sellerListing)
                @php
                    $cShop = $sellerListing->shop;
                    $cQuote = $sellerListing->landed_quote;
                    $cIsCurrent = $sellerListing->id === $listing->id;
                    $cOffer = $sellerListing->isOfferActive();
                    $cNormal = (float) ($cQuote['normal_unit_price'] ?? $sellerListing->resolvedNormalBasePrice());
                    $cRaw = (float) ($cQuote['raw_unit_price'] ?? $sellerListing->effectiveBasePrice());
                    $cBranch = $cShop?->display_branch_tag;
                    $cRate = \App\Services\MarketplacePricingService::resolveOrderFeeRatePct($cShop, $customerLocation ?? [], [
                        'item_type' => 'spare_part',
                        'part_category' => $sellerListing->part_category,
                    ]);
                    $cPlatformFee = round((float) ($cQuote['platform_fee'] ?? ($cRaw * ($cRate / 100))), 2);
                    $cCheckoutTotal = round((float) ($cQuote['subtotal_amount'] ?? $cQuote['landed_total']), 2);
                @endphp
                @php
                    $showRowBestDeal = (!empty($hasActiveSearchQuery) || !empty($isPriceLowSort)) && $sellerListing->is_best_deal && $competingListings->count() > 1;
                @endphp
                <div class="meramot-console-tile p-4 sm:p-5 flex flex-col lg:flex-row lg:items-center justify-between gap-3 {{ $showRowBestDeal ? 'ring-1 ring-emerald-700/35 dark:ring-[#39ff7a]/45' : '' }}">
                    <div class="space-y-1">
                        <div class="flex items-center gap-2 flex-wrap">
                            @if($showRowBestDeal)
                                <span class="px-2.5 py-0.5 rounded-full bg-emerald-900 dark:bg-[var(--accent-dark)] text-white dark:text-[var(--accent-foreground)] text-[10px] font-semibold uppercase">
                                    Best Deal
                                </span>
                            @endif
                            @if($cOffer)
                                <span class="px-2 py-0.5 rounded-full bg-red-600 text-white text-[10px] font-semibold">
                                    Sale!
                                </span>
                            @endif
                            <span class="font-semibold text-sm text-[var(--foreground)]">{{ $cShop?->name ?? 'Verified Seller' }}</span>
                            @if($cBranch)
                                <span class="px-2 py-0.5 rounded-full bg-[var(--accent-dark)] text-[var(--accent-foreground)] text-[10px] font-bold">{{ $cBranch }}</span>
                            @endif
                            @if($cIsCurrent)
                                <span class="px-2.5 py-0.5 rounded-full bg-[var(--mint-200)] text-[var(--foreground)] text-[10px] font-semibold">
                                    Currently Viewing
                                </span>
                            @endif
                        </div>

                        <div class="text-xs text-[var(--muted-foreground)] flex flex-wrap items-center gap-x-3 gap-y-1">
                            <span>📍 {{ collect([$cShop?->area, $cShop?->city])->filter()->unique()->implode(', ') }} ({{ $cQuote['distance_formatted'] }})</span>
                            <span>🚚 ETA: <strong class="text-[var(--foreground)]">{{ $cQuote['eta_label'] }}</strong></span>
                            <span class="text-amber-700 dark:text-amber-300 font-semibold">★ {{ ((float) ($cShop?->rating ?? 0)) > 0 ? number_format((float) $cShop->rating, 1) : '4.8' }}</span>
                            @if($sellerListing->wholesale_enabled)
                                <span class="text-amber-900 dark:text-amber-300 font-bold">
                                    📦 Wholesale: {{ number_format((float) $sellerListing->wholesale_base_discount_pct, 0) }}% off ({{ (int) $sellerListing->wholesale_min_qty }}+ pcs)
                                </span>
                            @endif
                        </div>
                    </div>

                    <div class="flex flex-wrap sm:flex-nowrap items-center justify-between lg:justify-end gap-4 pt-2 lg:pt-0 border-t lg:border-t-0 border-[var(--border)]">
                        <div class="text-left sm:text-right tabular-nums">
                            <div class="text-[11px] text-[var(--muted-foreground)]">
                                Part:
                                @if($cOffer && $cNormal > $cRaw)
                                    <span class="line-through text-slate-400">৳{{ number_format($cNormal, 0) }}</span>
                                @endif
                                <strong class="{{ $cOffer ? 'text-red-600 dark:text-rose-400' : 'text-[var(--foreground)]' }}">৳{{ number_format($cRaw, 0) }}</strong>
                                + Service Fee: <strong class="text-[var(--foreground)]">৳{{ number_format($cPlatformFee, 0) }}</strong>
                                + Courier: <strong class="text-[var(--foreground)]">৳{{ number_format((float) $cQuote['delivery_fee'], 0) }}</strong>
                            </div>
                            <div class="text-base font-semibold text-[var(--foreground)]">
                                Sub Total: ৳{{ number_format($cCheckoutTotal, 0) }}
                            </div>
                        </div>

                        @if($cIsCurrent)
                            <span class="px-4 py-2 rounded-full bg-[var(--mint-100)] border border-[var(--border)] text-[var(--foreground)] text-xs font-semibold shrink-0">
                                Selected Seller
                            </span>
                        @else
                            <a href="{{ route('spare-parts.show', array_filter(['slug' => $sellerListing->slug, 'spec' => $selectedSpec['code'] ?? null, 'q' => $activeSearchQuery ?? null, 'sort' => !empty($isPriceLowSort) ? 'lowest_price' : null])) }}"
                               class="meramot-btn-primary shrink-0">
                                Switch Seller →
                            </a>
                        @endif
                    </div>
                </div>
            @endforeach
        </div>
    </section>

    {{-- Detailed Description --}}
    @if(!empty($listing->description))
        <section class="mt-6 meramot-panel p-4 sm:p-6">
            <h2 class="text-base sm:text-lg font-semibold text-[var(--foreground)] mb-2">Product Details &amp; Compatibility Notes</h2>
            <div class="text-xs sm:text-sm text-[var(--muted-foreground)] leading-relaxed whitespace-pre-line">{{ $listing->description }}</div>
        </section>
    @endif

    {{-- Verified Buyer Reviews for This Spare Part Listing --}}
    @if(isset($partReviews) && $partReviews->isNotEmpty())
        <section class="mt-6 meramot-panel p-4 sm:p-6 space-y-3" data-part-verified-reviews>
            <div class="flex flex-wrap items-center justify-between gap-2 border-b border-[var(--border)] pb-2.5">
                <h2 class="text-base sm:text-lg font-semibold text-[var(--foreground)] flex items-center gap-2">
                    <i class="fa-solid fa-star text-amber-500 text-sm"></i>
                    <span>Verified Spare Part Buyer Reviews ({{ $partReviews->count() }})</span>
                </h2>
                @if($listing->shop)
                    <a href="{{ route('shops.show', $listing->shop->slug) }}" class="text-xs font-semibold text-[var(--accent-dark)] hover:underline">
                        Sold by {{ $listing->shop->name }} &rarr;
                    </a>
                @endif
            </div>

            <div class="space-y-3">
                @foreach($partReviews as $pRev)
                    <article class="meramot-console-tile p-3.5 text-xs space-y-1.5">
                        <div class="flex items-center justify-between gap-2">
                            <div class="flex flex-wrap items-center gap-2">
                                <span class="font-bold text-[var(--foreground)]">{{ $pRev->customer?->name ?? 'Verified Buyer' }}</span>
                                <span class="rounded bg-emerald-100 border border-emerald-300 px-2 py-0.5 text-[10px] font-bold text-emerald-900">
                                    Verified Purchase
                                </span>
                                <span class="text-[11px] text-[var(--muted-foreground)]">{{ $pRev->created_at?->diffForHumans() }}</span>
                            </div>
                            <div class="text-amber-500 shrink-0">
                                @for($s = 1; $s <= 5; $s++)
                                    <i class="fa-solid fa-star text-[10px] {{ $s <= (int) $pRev->rating ? 'text-amber-500' : 'text-slate-300 dark:text-slate-600' }}"></i>
                                @endfor
                            </div>
                        </div>
                        <p class="text-[var(--foreground)] opacity-90 leading-relaxed">"{{ $pRev->review_comment }}"</p>
                    </article>
                @endforeach
            </div>
        </section>
    @endif

    {{-- Related Spare Parts --}}
    @if($relatedListings->isNotEmpty())
        <section class="mt-8">
            <div class="flex items-center justify-between mb-3">
                <h2 class="text-lg font-semibold text-[var(--foreground)]">More in {{ $listing->part_category }}</h2>
                <a href="{{ route('spare-parts.index', ['part_category' => $listing->part_category]) }}"
                   class="meramot-btn-secondary !px-3.5 !py-1.5 text-xs font-semibold text-[var(--accent-dark)]">
                    View all →
                </a>
            </div>
            <div class="grid grid-cols-2 sm:grid-cols-2 lg:grid-cols-4 gap-2.5 sm:gap-4">
                @foreach($relatedListings as $rel)
                    @php
                        $rOffer = $rel->isOfferActive();
                        $rEff = $rel->effectiveBasePrice();
                        $rNorm = $rel->resolvedNormalBasePrice();
                        $rQuote = $rel->landed_quote ?? $rel->calculateLandedQuote($customerLocation, 1);
                    @endphp
                    <a href="{{ route('spare-parts.show', ['slug' => $rel->slug]) }}"
                       class="meramot-console-tile group flex flex-col justify-between min-w-0">
                        <div data-keep-light class="relative aspect-square rounded-t-[20px] bg-white dark:bg-[#edf5ed] border-b border-slate-100 dark:border-[var(--border)]/40 overflow-hidden p-2.5 sm:p-3">
                            @if($rOffer)
                                <span class="absolute top-2 left-2 z-10 w-9 h-9 rounded-full bg-red-600 text-white text-[10px] font-semibold flex items-center justify-center shadow-sm">
                                    Sale!
                                </span>
                            @endif
                            <img src="{{ $rel->image_url ?: $rel->fallbackImageUrl() }}"
                                 alt="{{ $rel->title }}"
                                 loading="lazy"
                                 decoding="async"
                                 onerror="this.onerror=null;this.src='{{ e($rel->fallbackImageUrl()) }}';"
                                 class="w-full h-full object-contain group-hover:scale-105 transition">
                        </div>
                        <div class="p-2.5 sm:p-3.5 flex-1 flex flex-col justify-between gap-1.5 min-w-0">
                            <h3 class="text-xs sm:text-[13px] font-semibold text-[var(--foreground)] line-clamp-2 leading-snug">{{ $rel->title }}</h3>
                            <div class="space-y-1">
                                <div>
                                    @if($rOffer && $rNorm > $rEff)
                                        <span class="text-[11px] text-slate-400 line-through mr-1">৳{{ number_format($rNorm, 0) }}</span>
                                    @endif
                                    <span class="text-sm sm:text-base font-semibold {{ $rOffer ? 'text-red-600' : 'text-[var(--foreground)]' }}">
                                        ৳{{ number_format($rEff, 0) }}
                                    </span>
                                </div>
                                <div class="pt-1.5 border-t border-slate-200/70 dark:border-[var(--border)]/50 space-y-0.5 text-[10px] sm:text-[11px]">
                                    <div class="text-[var(--muted-foreground)]">Delivery: ৳{{ number_format((float) $rQuote['delivery_fee'], 0) }}</div>
                                    <div class="flex items-center justify-between text-[11px] sm:text-xs">
                                        <span class="text-[var(--muted-foreground)]">Total</span>
                                        <span class="font-semibold text-[var(--foreground)]">৳{{ number_format((float) $rQuote['landed_total'], 0) }}</span>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </a>
                @endforeach
            </div>
        </section>
    @endif
</div>

<script>
(function () {
    const cfg = @json($jsPricingConfig);
    const baseListingMaxStock = Math.max(0, Number(cfg.maxStock || 0));

    function formatBdt(amount, decimals = 2) {
        const num = Number(amount || 0);
        return '৳' + num.toLocaleString('en-BD', {
            minimumFractionDigits: decimals,
            maximumFractionDigits: decimals,
        });
    }

    function calcWholesalePct(qty) {
        if (!cfg.wholesaleEnabled || qty < cfg.wholesaleMinQty) {
            return 0;
        }
        const extraSteps = Math.floor((qty - cfg.wholesaleMinQty) / cfg.wholesaleStepQty);
        const pct = cfg.wholesaleBasePct + (extraSteps * cfg.wholesaleStepPct);
        return Math.min(cfg.wholesaleMaxPct, Math.round(pct * 100) / 100);
    }

    function findSpec(code) {
        if (!cfg.hasSpecs || !code) return null;
        return (cfg.specOptions || []).find(o => o.code === code) || null;
    }

    window.spSwitchGalleryImage = function (url, btn) {
        const img = document.getElementById('spMainProductImage');
        if (img && url) img.src = url;
        document.querySelectorAll('.sp-thumb-btn').forEach(el => {
            el.classList.remove('border-emerald-800', 'ring-2', 'ring-emerald-700/25');
            el.classList.add('border-emerald-900/15', 'opacity-80');
        });
        if (btn) {
            btn.classList.remove('border-emerald-900/15', 'opacity-80');
            btn.classList.add('border-emerald-800', 'ring-2', 'ring-emerald-700/25');
        }
    };

    window.spOnSpecChange = function (code) {
        cfg.selectedSpecCode = code || '';
        const err = document.getElementById('spSpecValidationError');
        if (err && code) err.classList.add('hidden');

        const spec = findSpec(code);
        const stockLabel = document.getElementById('spStockCountLabel');
        const resolvedMaxStock = spec
            ? Math.min(baseListingMaxStock, Math.max(0, Number(spec.stock ?? baseListingMaxStock)))
            : baseListingMaxStock;
        cfg.maxStock = resolvedMaxStock;
        if (stockLabel) {
            stockLabel.textContent = resolvedMaxStock.toLocaleString('en-BD');
        }
        const qtyInput = document.getElementById('spQuantityInput');
        if (qtyInput) {
            qtyInput.max = String(Math.max(1, resolvedMaxStock));
            if (resolvedMaxStock > 0 && Number(qtyInput.value || 1) > resolvedMaxStock) {
                qtyInput.value = String(resolvedMaxStock);
            }
        }
        const addBtn = document.getElementById('spAddToCartBtn');
        const orderBtn = document.getElementById('spOrderNowBtn');
        const isSpecOut = Boolean(spec && resolvedMaxStock <= 0);
        if (addBtn) addBtn.disabled = isSpecOut;
        if (orderBtn) orderBtn.disabled = isSpecOut;

        // Update top price header
        const priceRow = document.getElementById('spPriceDisplayRow');
        if (priceRow) {
            if (spec) {
                const showOld = spec.has_offer && spec.normal_price > spec.price;
                priceRow.innerHTML =
                    (showOld ? `<span class="text-base sm:text-lg font-semibold text-slate-400 line-through">${formatBdt(spec.normal_price, 2)}</span>` : '') +
                    `<span class="text-2xl sm:text-3xl font-semibold ${showOld ? 'text-red-600 dark:text-rose-400' : 'text-emerald-950 dark:text-[var(--foreground)]'}">${formatBdt(spec.price, 2)}</span>` +
                    `<span class="text-xs font-semibold text-emerald-900/70 dark:text-[var(--muted-foreground)]">for ${spec.name}</span>`;
            } else if (cfg.hasSpecs && cfg.effMaxPrice && cfg.effMaxPrice > cfg.effBasePrice) {
                const showOld = cfg.offerActive && cfg.normalBasePrice > cfg.effBasePrice;
                priceRow.innerHTML =
                    (showOld ? `<span class="text-sm sm:text-base font-semibold text-slate-400 line-through">${formatBdt(cfg.normalBasePrice, 2)}</span>` : '') +
                    `<span class="text-2xl sm:text-3xl font-semibold ${showOld ? 'text-red-600 dark:text-rose-400' : 'text-emerald-950 dark:text-[var(--foreground)]'}">${formatBdt(cfg.effBasePrice, 2)} – ${formatBdt(cfg.effMaxPrice, 2)}</span>` +
                    `<span class="text-xs font-semibold text-emerald-900/70 dark:text-[var(--muted-foreground)]">per unit</span>`;
            }
        }

        // Refresh wholesale tier preview unit prices
        const baseUnit = spec ? Number(spec.price) : Number(cfg.effBasePrice);
        document.querySelectorAll('.sp-wholesale-card').forEach(card => {
            const pct = Number(card.getAttribute('data-pct') || 0);
            const tierUnit = Math.round(baseUnit * (1 - pct / 100));
            const priceEl = card.querySelector('.sp-tier-price');
            if (priceEl) priceEl.textContent = formatBdt(tierUnit, 0);
        });

        window.spRecalculateLiveQuote();
    };

    window.spStepQuantity = function (delta) {
        const input = document.getElementById('spQuantityInput');
        if (!input) return;
        const max = Math.max(1, Number(cfg.maxStock || 10000));
        const next = Math.max(1, Math.min(max, Number(input.value || 1) + delta));
        input.value = next;
        window.spRecalculateLiveQuote();
    };

    window.spApplyQuantity = function (qty) {
        const input = document.getElementById('spQuantityInput');
        if (!input) return;
        const max = Math.max(1, Number(cfg.maxStock || 10000));
        input.value = Math.max(1, Math.min(max, Number(qty || 1)));
        window.spRecalculateLiveQuote();
    };

    window.spRecalculateLiveQuote = function () {
        const input = document.getElementById('spQuantityInput');
        const qty = Math.max(1, Number(input ? input.value : 1) || 1);
        const spec = findSpec(cfg.selectedSpecCode);

        const rawUnit = spec ? Number(spec.price) : Number(cfg.effBasePrice);
        const normalUnit = spec ? Number(spec.normal_price || spec.price) : Number(cfg.normalBasePrice || cfg.effBasePrice);
        const pct = calcWholesalePct(qty);
        const effUnit = pct > 0 ? Math.round(rawUnit * (1 - pct / 100) * 100) / 100 : rawUnit;
        const partSubtotal = Math.round(effUnit * qty * 100) / 100;

        // Industry-standard installation cap: auto-disable & uncheck above maxInstallQty (e.g. > 3 units)
        const installCb = document.getElementById('spIncludeInstallation');
        const installCard = document.getElementById('spInstallToggleCard');
        const installNotice = document.getElementById('spInstallLimitNotice');
        const installRow = document.getElementById('spLiveInstallRow');
        const installQtyEl = document.getElementById('spLiveInstallQty');
        const installFeeEl = document.getElementById('spLiveInstallFee');
        const maxInstall = Number(cfg.maxInstallQty || 3);
        const installChecked = Boolean(cfg.supportsInstallation && installCb && installCb.checked && qty <= maxInstall);
        const isQuoteInstall = installChecked && cfg.installationMode === 'QUOTE_REQUIRED';
        let installTotal = 0;

        if (cfg.supportsInstallation && installCb) {
            if (qty > maxInstall) {
                installCb.checked = false;
                installCb.disabled = true;
                if (installCard) installCard.classList.add('opacity-70');
                if (installNotice) installNotice.classList.remove('hidden');
            } else {
                installCb.disabled = false;
                if (installCard) installCard.classList.remove('opacity-70');
                if (installNotice) installNotice.classList.add('hidden');
                if (installCb.checked && cfg.installationMode === 'FIXED') {
                    installTotal = Math.round(Number(cfg.installationFeePerUnit || 0) * qty * 100) / 100;
                }
            }
        }

        const installLabelEl = document.getElementById('spLiveInstallLabel');
        if (installRow) {
            if (isQuoteInstall) {
                if (installLabelEl) installLabelEl.textContent = 'Workshop Installation:';
                if (installFeeEl) installFeeEl.textContent = 'Quote requested from vendor';
                installRow.classList.remove('hidden');
                installRow.classList.add('flex');
            } else if (installTotal > 0) {
                if (installLabelEl) installLabelEl.innerHTML = `Workshop Installation (<span id="spLiveInstallQty">${qty.toLocaleString('en-BD')}</span> × ৳${Number(cfg.installationFeePerUnit || 0).toLocaleString('en-BD')}):`;
                if (installFeeEl) installFeeEl.textContent = formatBdt(installTotal, 2);
                installRow.classList.remove('hidden');
                installRow.classList.add('flex');
            } else {
                installRow.classList.add('hidden');
                installRow.classList.remove('flex');
            }
        }

        const workshopSubtotal = Math.round((partSubtotal + installTotal) * 100) / 100;
        const wholesaleSavings = Math.max(0, Math.round((rawUnit * qty - partSubtotal) * 100) / 100);
        const offerSavings = (cfg.offerActive && normalUnit > rawUnit) ? Math.round((normalUnit - rawUnit) * qty * 100) / 100 : 0;
        const totalSavings = wholesaleSavings + offerSavings;
        const feePct = Number(cfg.commissionRatePct || 8);
        const platformFee = workshopSubtotal > 0 ? Math.round(workshopSubtotal * (feePct / 100) * 100) / 100 : 0;
        const landed = Math.round((workshopSubtotal + platformFee + Number(cfg.deliveryFee || 0)) * 100) / 100;

        const unitEl = document.getElementById('spLiveUnitPrice');
        const pillEl = document.getElementById('spWholesaleActivePill');
        const qtyEl = document.getElementById('spLiveQtyLabel');
        const subEl = document.getElementById('spLiveSubtotal');
        const feeEl = document.getElementById('spLivePlatformFee');
        const delivLabelEl = document.getElementById('spLiveDeliveryLabel');
        const savRow = document.getElementById('spLiveSavingsRow');
        const savEl = document.getElementById('spLiveSavingsAmount');
        const totEl = document.getElementById('spLiveLandedTotal');

        if (delivLabelEl) {
            const locText = cfg.locLabel || '';
            delivLabelEl.textContent = (installChecked ? 'Pickup & Installation' : 'Courier Delivery') + (locText ? ` (${locText}):` : ':');
        }

        if (unitEl) unitEl.textContent = formatBdt(effUnit, 2);
        if (qtyEl) qtyEl.textContent = qty.toLocaleString('en-BD');
        if (subEl) subEl.textContent = formatBdt(partSubtotal, 2);
        if (feeEl) feeEl.textContent = formatBdt(platformFee, 2);
        if (totEl) totEl.textContent = formatBdt(landed, 2);

        if (pillEl) {
            if (pct > 0) {
                pillEl.textContent = `${pct}% Wholesale Off`;
                pillEl.classList.remove('hidden');
            } else {
                pillEl.classList.add('hidden');
            }
        }

        if (savRow && savEl) {
            if (totalSavings > 0) {
                savEl.textContent = '−' + formatBdt(totalSavings, 2);
                savRow.classList.remove('hidden');
                savRow.classList.add('flex');
            } else {
                savRow.classList.add('hidden');
                savRow.classList.remove('flex');
            }
        }

        // Highlight active wholesale tier card
        document.querySelectorAll('.sp-wholesale-card').forEach(card => {
            const minQ = Number(card.getAttribute('data-min-qty') || 1);
            const maxAttr = card.getAttribute('data-max-qty');
            const maxQ = maxAttr ? Number(maxAttr) : Infinity;
            const active = qty >= minQ && qty <= maxQ;
            card.className = 'sp-wholesale-card rounded-md p-2 text-left border transition tabular-nums ' +
                (active
                    ? 'bg-[var(--accent-dark)] text-[var(--accent-foreground)] border-[var(--accent-dark)] shadow-sm'
                    : 'bg-white dark:bg-[var(--card)] hover:bg-amber-100/60 text-[var(--foreground)] border-amber-300/80');
            const badge = card.querySelector('.sp-tier-badge');
            if (badge) {
                badge.className = 'text-[10px] font-semibold sp-tier-badge ' + (active ? 'text-amber-300 dark:text-[var(--accent-foreground)]' : 'text-red-600 dark:text-rose-400');
            }
        });
    };

    window.spPrepareSubmit = function (buyNow) {
        const buyInput = document.getElementById('spBuyNowInput');
        if (buyInput) buyInput.value = buyNow ? '1' : '0';

        if (cfg.hasSpecs) {
            const sel = document.getElementById('spSpecSelect');
            if (!sel || !sel.value) {
                const err = document.getElementById('spSpecValidationError');
                const box = document.getElementById('spSpecContainer');
                if (err) err.classList.remove('hidden');
                if (box) {
                    box.classList.add('ring-2', 'ring-red-500');
                    box.scrollIntoView({ behavior: 'smooth', block: 'center' });
                }
                if (sel) sel.focus();
                return false;
            }
        }
        return true;
    };

    window.spRecalculateLiveQuote();
})();
</script>
@endsection
