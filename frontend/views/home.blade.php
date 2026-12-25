@extends('layouts.app')

@section('title', 'Meramot (মেরামত) — Digital Electronic Repair Marketplace')

@section('content')
<div class="mx-auto max-w-7xl px-3 py-3 sm:px-4 md:px-6 md:py-5">
    <div class="space-y-4 sm:space-y-6 md:space-y-7">

        <!-- ── 1. Promotional Banners ── -->
        <section class="grid {{ count($offerCards) > 1 ? 'grid-cols-1 sm:grid-cols-2' : 'grid-cols-1' }} gap-3 md:gap-4" data-home-offer-grid data-offer-count="{{ count($offerCards) }}">
            @foreach($offerCards as $offer)
                <article class="meramot-console-tile flex flex-col justify-between p-4 sm:p-5 md:min-h-[172px] md:p-6 min-w-0">
                    <div class="min-w-0">
                        <div class="flex flex-wrap items-center gap-1.5">
                            <span class="inline-block rounded-full bg-[var(--mint-200)] px-2.5 py-0.5 text-[10px] font-bold uppercase tracking-wider text-[var(--accent-dark)] leading-tight" data-i18n="offer_available">
                                Featured Offer
                            </span>
                            @if(!empty($offer['voucher_pill']))
                                <span class="inline-flex items-center gap-1 rounded-full bg-white/90 dark:bg-[var(--card)] border border-[var(--border)] dark:border-[#4ade80]/35 px-2.5 py-0.5 text-[10px] font-semibold text-[var(--accent-dark)] leading-tight max-w-full truncate" data-home-offer-voucher-pill>
                                    <i class="fa-solid fa-ticket text-[9px] text-[var(--accent-dark)] shrink-0"></i>
                                    <span class="truncate">{{ $offer['voucher_pill'] }}</span>
                                </span>
                            @endif
                        </div>
                        <h2 class="mt-2 text-sm sm:text-lg sm:leading-snug md:text-2xl font-bold leading-snug text-[var(--foreground)] line-clamp-2 sm:line-clamp-none" @if(!empty($offer['title_key'])) data-i18n="{{ $offer['title_key'] }}" @endif>
                            {{ $offer['title'] }}
                        </h2>
                        <p class="mt-1 sm:mt-1.5 line-clamp-2 text-xs leading-relaxed md:max-w-xl md:text-sm text-[var(--muted-foreground)]" @if(!empty($offer['subtitle_key'])) data-i18n="{{ $offer['subtitle_key'] }}" @endif>
                            {{ $offer['subtitle'] }}
                        </p>
                    </div>

                    <div class="mt-3 sm:mt-4 flex flex-wrap items-center justify-between gap-2">
                        <a href="{{ $offer['href'] }}" class="meramot-btn-primary gap-1 px-3.5 py-2 sm:px-4 md:px-5 md:text-sm">
                            <span data-i18n="explore_btn">Explore</span><span class="hidden sm:inline" data-i18n="explore_shops_suffix">shops</span>
                        </a>
                        @if(!empty($offer['expires_label']))
                            <span class="text-[10px] sm:text-[11px] font-medium text-[var(--muted-foreground)] tabular-nums">
                                {{ $offer['expires_label'] }}
                            </span>
                        @endif
                    </div>
                </article>
            @endforeach
        </section>

        <!-- ── 1B. Console Quick Launch Hub ── -->
        @php
            $homeUser = auth()->user();
            $homeRole = $homeUser?->role;
            $primaryTile = match ($homeRole) {
                'vendor' => ['href' => '/vendor/dashboard', 'icon' => 'fa-store', 'title' => 'Vendor Console', 'meta' => 'Jobs, bids & reviews'],
                'delivery_agent', 'delivery' => ['href' => '/delivery', 'icon' => 'fa-motorcycle', 'title' => 'Rider Dispatch', 'meta' => 'Queue, GPS & earnings'],
                'admin' => ['href' => '/admin', 'icon' => 'fa-shield-halved', 'title' => 'Admin Console', 'meta' => 'Approvals & ledger'],
                default => ['href' => '/requests/create', 'icon' => 'fa-screwdriver-wrench', 'title' => 'Post Repair Request', 'meta' => 'Compare shop quotes'],
            };
            $quickLaunchTiles = [
                $primaryTile,
                ['href' => '/spare-parts?with_installation=1', 'icon' => 'fa-toolbox', 'title' => 'Parts + Installation', 'meta' => 'Components with fitting'],
                ['href' => '/packages/catalog', 'icon' => 'fa-box-open', 'title' => 'Fixed Packages', 'meta' => 'Upfront service pricing'],
                ['href' => '/ai-consultant/chat', 'icon' => 'fa-microchip', 'title' => 'Mistri AI', 'meta' => 'Fault & cost guidance'],
            ];
        @endphp
        <section aria-label="Quick Launch" data-home-quick-launch class="grid grid-cols-2 lg:grid-cols-4 gap-2.5 sm:gap-3.5">
            @foreach($quickLaunchTiles as $qt)
                <a href="{{ $qt['href'] }}" class="meramot-console-tile group flex items-center gap-3 p-3.5 sm:p-4 min-w-0">
                    <span class="meramot-inset flex h-10 w-10 sm:h-11 sm:w-11 shrink-0 items-center justify-center rounded-[14px] text-[var(--accent-dark)] group-hover:scale-105 transition">
                        <i class="fa-solid {{ $qt['icon'] }} text-sm sm:text-base"></i>
                    </span>
                    <div class="min-w-0 flex-1">
                        <h3 class="text-xs sm:text-sm font-bold text-[var(--foreground)] group-hover:text-[var(--accent-dark)] truncate transition-colors">
                            {{ $qt['title'] }}
                        </h3>
                        <p class="text-[10px] sm:text-xs text-[var(--muted-foreground)] truncate mt-0.5">
                            {{ $qt['meta'] }}
                        </p>
                    </div>
                    <i class="fa-solid fa-chevron-right text-[10px] text-[var(--muted-foreground)] group-hover:text-[var(--accent-dark)] group-hover:translate-x-0.5 transition shrink-0"></i>
                </a>
            @endforeach
        </section>

        <!-- ── 2. Featured Shops ── -->
        <section>
            <div class="mb-3 flex items-center justify-between gap-2 md:mb-4">
                <h2 class="text-lg font-bold text-[var(--foreground)] md:text-xl" data-i18n="featured_shops">
                    Featured shops
                </h2>
                <a href="/shops" class="text-xs font-semibold text-[var(--accent-dark)] hover:underline md:text-sm" data-i18n="view_all_arrow">
                    View all &rarr;
                </a>
            </div>

            <!-- Desktop Grid — 2 cols on md, 3 on lg -->
            <div class="hidden md:grid gap-3.5 md:grid-cols-2 lg:grid-cols-3">
                @foreach($featuredShops->slice(0, 6) as $shop)
                    <div class="h-full min-w-0">
                        <a href="/shops/{{ $shop->slug }}" class="meramot-shop-tile group flex h-full flex-col justify-between p-4 md:p-5 min-w-0">
                            <div>
                                <div class="flex items-start gap-3.5">
                                    @php $shopLogoSrc = $shop->display_logo_src ?? $shop->logo_url; @endphp
                                    <div class="flex h-12 w-12 shrink-0 items-center justify-center rounded-[16px] border border-[var(--border)] bg-[var(--mint-100)] text-lg font-bold text-[var(--accent-dark)] overflow-hidden md:h-14 md:w-14">
                                        @if($shopLogoSrc)
                                            <img src="{{ $shopLogoSrc }}" alt="{{ $shop->name }}" loading="lazy" decoding="async" onerror="this.onerror=null;this.src='/images/meramot.svg';" class="h-full w-full object-cover group-hover:scale-105 transition duration-300">
                                        @else
                                            {{ strtoupper(substr($shop->name, 0, 1)) }}
                                        @endif
                                    </div>

                                    <div class="min-w-0 flex-1">
                                        <div class="flex items-start justify-between gap-2.5">
                                            <div class="min-w-0">
                                                <div class="flex flex-wrap items-center gap-1.5">
                                                    <h3 class="line-clamp-2 text-sm font-semibold text-[var(--foreground)] md:text-base group-hover:text-[var(--accent-dark)] transition-colors">
                                                        {{ $shop->name }}
                                                    </h3>
                                                    @if($shop->display_branch_tag)
                                                        <span class="inline-flex items-center gap-1 rounded-full bg-[var(--accent-dark)] px-2.5 py-0.5 text-[10px] font-semibold text-[var(--accent-foreground)]">
                                                            <i class="fa-solid fa-code-branch text-[8px]"></i>
                                                            <span>{{ $shop->display_branch_tag }}</span>
                                                        </span>
                                                    @endif
                                                </div>
                                                <p class="mt-0.5 text-[var(--muted-foreground)] line-clamp-1 text-xs">
                                                    {{ $shop->public_address }}
                                                </p>
                                                <div class="mt-1.5 flex flex-wrap items-center gap-1.5 text-xs text-[var(--foreground)] tabular-nums">
                                                    @if((int) ($shop->review_count ?? 0) > 0)
                                                        <span class="inline-flex items-center gap-1 font-semibold"><i class="fa-solid fa-star text-amber-500 text-[11px]"></i> {{ number_format($shop->rating, 1) }}</span>
                                                        <span class="text-[var(--muted-foreground)]">({{ $shop->review_count }})</span>
                                                    @else
                                                        <span class="font-medium text-[var(--accent-dark)]" data-i18n="new_no_reviews">New · No reviews yet</span>
                                                    @endif
                                                </div>
                                            </div>

                                            <div class="flex shrink-0 flex-col items-end pl-2 text-right tabular-nums">
                                                <span class="font-medium text-[var(--muted-foreground)] uppercase tracking-wider text-[10px]" data-i18n="starting_from">
                                                    {{ $shop->inspection_fee !== null ? 'From' : 'Starts' }}
                                                </span>
                                                <span class="font-bold tracking-tight text-[var(--accent-dark)] leading-tight text-base md:text-lg">
                                                    ৳{{ number_format($shop->inspection_fee ?? ($shop->base_labor_fee ?? 350)) }}
                                                </span>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            @php
                                $homeShopVouchers = $shop->availableVouchers();
                                $homeShowCount = $homeShopVouchers->count() > 2 ? 1 : 2;
                            @endphp
                            <div class="mt-3.5 pt-3 border-t border-[var(--border)]/60 flex flex-wrap items-center justify-between gap-2 min-w-0 w-full">
                                <div class="flex flex-wrap gap-1.5 min-w-0 max-w-full">
                                    @foreach($homeShopVouchers->take($homeShowCount) as $hv)
                                        <span data-shop-voucher-badge="{{ $hv->code }}" class="flex w-fit items-center gap-1.5 rounded-full border border-[var(--border)] dark:border-[#4ade80]/30 bg-white dark:bg-[#1c2d22] px-2.5 py-1 text-[10px] font-bold text-[var(--accent-dark)] shadow-sm min-w-0 max-w-full overflow-hidden">
                                            <i class="fa-solid fa-ticket text-[9px] text-[var(--accent-dark)] shrink-0"></i>
                                            <span class="min-w-0 flex-1 truncate">{{ $hv->advertisedBadgeText() }}</span>
                                        </span>
                                    @endforeach
                                    @if($homeShopVouchers->count() > 2)
                                        <span class="inline-flex items-center rounded-full bg-[var(--mint-100)] border border-[var(--border)] px-2.5 py-1 text-[10px] font-bold text-[var(--accent-dark)] shadow-sm">
                                            +{{ $homeShopVouchers->count() - 1 }}
                                        </span>
                                    @elseif($homeShopVouchers->isEmpty() && !$shop->supportsCourierPickup() && $shop->supportsInShopRepair())
                                        <span class="rounded-full bg-[var(--mint-100)] border border-[var(--border)] px-2.5 py-0.5 text-[11px] font-medium text-[var(--accent-dark)]" data-i18n="in_shop_walk_in">
                                            In-Shop Walk-In
                                        </span>
                                    @endif
                                </div>
                                @if(!empty($shop->specialties) && $homeShopVouchers->isEmpty())
                                    <span class="truncate max-w-[180px] text-[11px] text-[var(--muted-foreground)]">
                                        {{ is_array($shop->specialties) ? implode(' · ', array_slice($shop->specialties, 0, 2)) : $shop->specialties }}
                                    </span>
                                @endif
                            </div>
                        </a>
                    </div>
                @endforeach
            </div>

            <!-- Mobile Grid — 2 cols, compact crisp cards -->
            <div class="grid grid-cols-2 gap-2.5 md:hidden">
                @foreach($featuredShops->slice(0, 4) as $shop)
                    @php
                        $mobVouchers = $shop->availableVouchers();
                        $topMobVoucher = $mobVouchers->first();
                    @endphp
                    <a href="/shops/{{ $shop->slug }}" class="meramot-shop-tile group relative flex flex-col justify-between p-3.5 min-h-[152px] min-w-0">
                        <!-- Top Row: Logo & Rating -->
                        @php $mobLogoSrc = $shop->display_logo_src ?? $shop->logo_url; @endphp
                        <div class="flex items-start justify-between gap-2">
                            <div class="flex h-9 w-9 shrink-0 items-center justify-center rounded-[14px] border border-[var(--border)] bg-[var(--mint-100)] text-xs font-bold text-[var(--accent-dark)] overflow-hidden">
                                @if($mobLogoSrc)
                                    <img src="{{ $mobLogoSrc }}" alt="{{ $shop->name }}" loading="lazy" decoding="async" onerror="this.onerror=null;this.src='/images/meramot.svg';" class="h-full w-full object-cover group-hover:scale-105 transition duration-300">
                                @else
                                    {{ strtoupper(substr($shop->name, 0, 1)) }}
                                @endif
                            </div>
                            <div class="flex shrink-0 items-center gap-0.5 rounded-full bg-[var(--mint-100)] px-2 py-0.5 text-[10px] font-semibold text-[var(--accent-dark)] tabular-nums">
                                {{ (int) ($shop->review_count ?? 0) > 0 ? '★ ' . number_format($shop->rating, 1) : 'New' }}
                            </div>
                        </div>

                        <!-- Title & Branch Tag -->
                        <div class="mt-2 min-w-0">
                            <h3 class="line-clamp-2 text-xs font-semibold leading-tight text-[var(--foreground)] group-hover:text-[var(--accent-dark)] transition-colors">
                                {{ $shop->name }}
                            </h3>
                            @if($shop->display_branch_tag)
                                <span class="mt-1 inline-flex max-w-full items-center gap-1 truncate rounded-full bg-[var(--accent-dark)] px-2 py-0.5 text-[8px] font-semibold text-[var(--accent-foreground)]">
                                    <i class="fa-solid fa-code-branch text-[7px]"></i>
                                    <span class="truncate">{{ $shop->display_branch_tag }}</span>
                                </span>
                            @endif
                        </div>

                        <!-- Bottom: Price & Alfresco Voucher Pill -->
                        <div class="mt-auto pt-2 space-y-1.5 min-w-0 w-full tabular-nums">
                            <div class="flex items-end justify-between gap-1 min-w-0">
                                <div class="flex flex-col min-w-0">
                                    <span class="text-[9px] font-medium uppercase text-[var(--muted-foreground)] leading-none truncate" data-i18n="starting_from">
                                        From
                                    </span>
                                    <div class="text-sm font-bold tracking-tight text-[var(--accent-dark)] leading-none mt-1 truncate">
                                        ৳{{ number_format($shop->inspection_fee ?? ($shop->base_labor_fee ?? 350)) }}
                                    </div>
                                </div>
                                @if($mobVouchers->count() > 1)
                                    <span class="rounded-full bg-[var(--mint-100)] border border-[var(--border)] px-2 py-0.5 text-[8px] font-bold text-[var(--accent-dark)] leading-none shrink-0 shadow-sm">
                                        +{{ $mobVouchers->count() - 1 }}
                                    </span>
                                @endif
                            </div>

                            @if($topMobVoucher)
                                <div class="flex w-fit min-w-0 max-w-full overflow-hidden items-center gap-1 rounded-full border border-[var(--border)] dark:border-[#4ade80]/30 bg-white dark:bg-[#1c2d22] px-2.5 py-0.5 text-[9px] font-bold text-[var(--accent-dark)] leading-tight shadow-sm">
                                    <i class="fa-solid fa-ticket text-[8px] text-[var(--accent-dark)] shrink-0"></i>
                                    <span class="min-w-0 flex-1 truncate">{{ $topMobVoucher->advertisedBadgeText() }}</span>
                                </div>
                            @endif
                        </div>
                    </a>
                @endforeach
            </div>

            <!-- Explore More Button -->
            <div class="mt-5 flex justify-center md:mt-6">
                <a href="/shops" class="meramot-btn-secondary px-6 py-2.5 text-xs sm:text-sm">
                    <span data-i18n="explore_more_featured">Explore More Featured Shops</span>
                    <i class="fa-solid fa-arrow-right text-xs"></i>
                </a>
            </div>
        </section>

        <!-- ── 3. Popular Categories ── -->
        <section class="space-y-3">
            <h2 class="text-lg font-bold text-[var(--foreground)] md:text-xl" data-i18n="popular_categories">
                Popular Categories
            </h2>

            <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-2.5 md:gap-3">
                @foreach($popularCategories as $item)
                    <a href="{{ $item['href'] }}" class="meramot-console-tile group flex min-w-0 flex-col items-center justify-center gap-2.5 p-3.5 text-center">
                        <div class="meramot-inset flex h-10 w-10 shrink-0 items-center justify-center rounded-[16px] text-[var(--accent-dark)] md:h-11 md:w-11 group-hover:scale-105 transition">
                            @if(str_starts_with((string) ($item['sprite'] ?? ''), 'fa-'))
                                <i class="fa-solid {{ $item['sprite'] }} text-base md:text-lg"></i>
                            @else
                                <span class="text-lg">{{ $item['sprite'] }}</span>
                            @endif
                        </div>
                        <div class="min-w-0 w-full">
                            <h3 class="text-xs font-semibold leading-tight text-[var(--foreground)] truncate md:text-sm">
                                {{ $item['label'] }}
                            </h3>
                            <p class="mt-0.5 line-clamp-1 text-[10px] text-[var(--muted-foreground)] md:text-[11px]">
                                {{ $item['trend'] }}
                            </p>
                        </div>
                    </a>
                @endforeach
            </div>
        </section>

        @if(isset($featuredSpareParts) && $featuredSpareParts->isNotEmpty())
        <!-- ── 3B. Featured Spare Parts ── -->
        <section class="space-y-3" data-home-featured-parts>
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h2 class="text-lg font-bold text-[var(--foreground)] md:text-xl">
                    Featured Spare Parts
                </h2>
                <div class="flex items-center gap-3 text-xs md:text-sm font-semibold">
                    <a href="/spare-parts?with_installation=1" class="text-[var(--accent-dark)] hover:underline">
                        With Installation &rarr;
                    </a>
                    <a href="/spare-parts" class="text-[var(--muted-foreground)] hover:text-[var(--foreground)] hover:underline">
                        View all &rarr;
                    </a>
                </div>
            </div>

            <div class="grid grid-cols-2 lg:grid-cols-4 gap-2.5 sm:gap-3.5">
                @foreach($featuredSpareParts as $part)
                    @php
                        $partOffer = $part->isOfferActive();
                        $partPrice = $part->effectiveBasePrice();
                        $partNormal = $part->resolvedNormalBasePrice();
                        $partInstallable = $part->isEligibleForInstallation($part->shop);
                    @endphp
                    <a href="{{ route('spare-parts.show', $part->slug) }}" class="meramot-shop-tile group flex flex-col min-w-0 overflow-hidden">
                        <div data-keep-light class="relative aspect-[4/3] bg-white dark:bg-[#edf5ed] border-b border-[var(--border)]/30 p-3 flex items-center justify-center overflow-hidden">
                            @if($partOffer)
                                <span class="absolute top-2.5 left-2.5 z-10 rounded-full bg-red-600 px-2 py-0.5 text-[10px] font-bold text-white shadow-sm">Sale!</span>
                            @endif
                            @if($partInstallable)
                                <span class="absolute top-2.5 right-2.5 z-10 rounded-full bg-[#163625] px-2 py-0.5 text-[9px] font-bold text-white shadow-sm">
                                    <i class="fa-solid fa-toolbox mr-0.5 text-[8px]"></i> Installable
                                </span>
                            @endif
                            <img src="{{ $part->image_url ?: $part->fallbackImageUrl() }}"
                                 alt="{{ $part->title }}"
                                 loading="lazy"
                                 decoding="async"
                                 onerror="this.onerror=null;this.src='{{ e($part->fallbackImageUrl()) }}';"
                                 class="h-full w-full object-contain group-hover:scale-105 transition duration-300">
                        </div>
                        <div class="p-3 sm:p-4 flex-1 flex flex-col justify-between gap-2 min-w-0">
                            <div class="min-w-0">
                                <span class="text-[10px] font-semibold uppercase tracking-wider text-[var(--muted-foreground)] truncate block">{{ $part->part_category }}</span>
                                <h3 class="mt-0.5 text-xs sm:text-sm font-semibold text-[var(--foreground)] group-hover:text-[var(--accent-dark)] line-clamp-2 transition-colors">
                                    {{ $part->title }}
                                </h3>
                            </div>
                            <div class="flex items-end justify-between gap-2 pt-2 border-t border-[var(--border)]/50 tabular-nums">
                                <div>
                                    @if($partOffer && $partNormal > $partPrice)
                                        <span class="text-[10px] text-[var(--muted-foreground)] line-through block leading-none">৳{{ number_format($partNormal, 0) }}</span>
                                    @endif
                                    <span class="text-sm sm:text-base font-bold {{ $partOffer ? 'text-red-600' : 'text-[var(--accent-dark)]' }}">
                                        ৳{{ number_format($partPrice, 0) }}
                                    </span>
                                </div>
                                @if($part->shop)
                                    <span class="text-[10px] text-[var(--muted-foreground)] truncate max-w-[110px]">{{ $part->shop->name }}</span>
                                @endif
                            </div>
                        </div>
                    </a>
                @endforeach
            </div>
        </section>
        @endif

        @if(isset($popularPackages) && $popularPackages->isNotEmpty())
        <!-- ── 3C. Popular Fixed Packages ── -->
        <section class="space-y-3" data-home-popular-packages>
            <div class="flex items-center justify-between gap-2">
                <h2 class="text-lg font-bold text-[var(--foreground)] md:text-xl">
                    Popular Fixed Packages
                </h2>
                <a href="/packages/catalog" class="text-xs font-semibold text-[var(--accent-dark)] hover:underline md:text-sm">
                    View all &rarr;
                </a>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-2.5 sm:gap-3.5">
                @foreach($popularPackages as $pkg)
                    <a href="/packages/catalog?q={{ urlencode($pkg->name) }}" class="meramot-console-tile group flex flex-col justify-between p-4 min-w-0">
                        <div class="space-y-1.5 min-w-0">
                            <span class="inline-flex items-center gap-1 rounded-full bg-[var(--mint-100)] border border-[var(--border)] px-2.5 py-0.5 text-[10px] font-bold uppercase text-[var(--accent-dark)]">
                                <i class="fa-solid fa-box-open text-[9px]"></i>
                                {{ $pkg->category ?: 'Fixed Service' }}
                            </span>
                            <h3 class="text-sm font-bold text-[var(--foreground)] group-hover:text-[var(--accent-dark)] line-clamp-2 transition-colors">
                                {{ $pkg->name }}
                            </h3>
                            @if(!empty($pkg->description))
                                <p class="text-xs text-[var(--muted-foreground)] line-clamp-2 leading-relaxed">
                                    {{ $pkg->description }}
                                </p>
                            @endif
                        </div>
                        <div class="mt-3 pt-2.5 border-t border-[var(--border)]/50 flex items-center justify-between gap-2 tabular-nums">
                            <span class="text-base font-bold text-[var(--accent-dark)]">৳{{ number_format((float) ($pkg->price ?? 0), 0) }}</span>
                            <span class="text-[11px] font-semibold text-[var(--muted-foreground)] group-hover:text-[var(--accent-dark)] transition">Book &rarr;</span>
                        </div>
                    </a>
                @endforeach
            </div>
        </section>
        @endif

        @if(!empty($recentlyViewed))
        <!-- ── 4. Recent Searches ── -->
        <section x-data="meramotHomeRecentSearches(@js($recentlyViewed))"
                 x-show="items.length > 0"
                 x-cloak
                 class="space-y-3"
                 data-recent-searches-section>
            <div class="flex items-center justify-between gap-3">
                <h2 class="text-lg font-bold text-[var(--foreground)] md:text-xl" data-i18n="recently_viewed">
                    Recent Searches
                </h2>

                <button type="button"
                        @click="clearAll()"
                        data-recent-clear-all
                        class="inline-flex items-center gap-1 rounded-md px-2 py-1 text-xs font-medium text-[var(--muted-foreground)] hover:bg-[var(--mint-100)] hover:text-[var(--foreground)] transition cursor-pointer"
                        data-i18n="clear_recent_searches">
                    Clear all
                </button>
            </div>

            <div class="flex flex-wrap gap-2">
                <template x-for="item in items" :key="item.normalized || item.label">
                    <div class="group inline-flex items-center rounded-full border border-[var(--border)] bg-[var(--card)] shadow-sm transition hover:border-[var(--accent-dark)]/50 hover:bg-[var(--mint-50)]">
                        <a :href="item.href"
                           :data-recent-search-query="item.label"
                           data-no-prefetch="true"
                           class="inline-flex items-center gap-2 pl-3 pr-2 py-2 text-xs sm:text-sm font-medium leading-none text-[var(--foreground)]">
                            <svg class="h-3.5 w-3.5 shrink-0 text-[var(--muted-foreground)] group-hover:text-[var(--accent-dark)] transition-colors" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <circle cx="12" cy="12" r="9"/>
                                <polyline points="12 7 12 12 15.5 14"/>
                            </svg>
                            <span x-text="item.label"></span>
                        </a>
                        <button type="button"
                                @click.prevent.stop="removeItem(item.label)"
                                :aria-label="'Remove recent search ' + item.label"
                                class="inline-flex h-6 w-6 mr-1 items-center justify-center rounded-full text-[11px] text-[var(--muted-foreground)] hover:bg-[var(--mint-100)] hover:text-[var(--foreground)] transition cursor-pointer">
                            ✕
                        </button>
                    </div>
                </template>
            </div>
        </section>
        @endif

    </div>
</div>
@endsection
