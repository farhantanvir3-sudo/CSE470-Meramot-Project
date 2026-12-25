@extends('layouts.app')

@section('title', 'Customer Reviews & Ratings | Vendor Portal | Meramot')

@section('content')
@php
    $brandName = $vendorProfile->canonical_brand_name ?? ($branches->first()?->name ?? 'Workshop');
    $currentQuery = request()->query();
    $buildReviewUrl = function (array $overrides = []) use ($currentQuery) {
        $merged = array_merge($currentQuery, $overrides);
        unset($merged['page']);
        $merged = array_filter($merged, fn ($v) => $v !== null && $v !== '' && $v !== 'all');
        $qs = http_build_query($merged);
        return route('vendor.reviews') . ($qs ? ('?' . $qs) : '');
    };
@endphp

<div class="mx-auto max-w-7xl px-3 py-4 sm:px-4 sm:py-6 md:px-6 space-y-5 sm:space-y-6">
    <!-- Breadcrumb & Header -->
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 border-b border-[var(--border)] pb-4">
        <div class="min-w-0">
            <nav class="flex items-center gap-1.5 text-[11px] sm:text-xs text-[var(--muted-foreground)] mb-1 overflow-x-auto no-scrollbar max-w-full whitespace-nowrap">
                <a href="/" class="hover:underline">Home</a>
                <span>/</span>
                <a href="{{ route('vendor.dashboard') }}" class="hover:underline">Vendor Portal</a>
                <span>/</span>
                <span class="font-semibold text-[var(--foreground)]">Customer Reviews</span>
            </nav>
            <h1 class="text-xl sm:text-2xl font-bold tracking-tight text-[var(--foreground)] flex items-center gap-2">
                <i class="fa-solid fa-star text-amber-500"></i>
                <span>{{ $brandName }} — Customer Reviews</span>
            </h1>
            <p class="text-xs text-[var(--muted-foreground)] mt-1">
                Inspect verified customer feedback, filter by branch or star tier, and review linked repair orders.
            </p>
        </div>

        <div class="flex flex-wrap items-center gap-2 shrink-0">
            <a href="{{ route('vendor.dashboard', array_filter(['shop_id' => $selectedShopId !== 'all' ? $selectedShopId : null])) }}"
               class="meramot-btn-secondary min-h-[40px] sm:min-h-0">
                <i class="fa-solid fa-arrow-left"></i>
                <span>Vendor Dashboard</span>
            </a>
            @if($activeBranch)
                <a href="{{ route('shops.show', $activeBranch->slug) }}" class="meramot-btn-primary min-h-[40px] sm:min-h-0">
                    <i class="fa-solid fa-store"></i>
                    <span>Public Storefront</span>
                </a>
            @endif
        </div>
    </div>

    <div data-live-region="vendor-reviews" class="space-y-5">
        <!-- Branch Switcher Pills (Multi-Branch) -->
        @if($branches->count() > 1)
            <div class="flex flex-wrap items-center gap-2 text-xs">
                <a href="{{ $buildReviewUrl(['shop_id' => 'all']) }}"
                   class="inline-flex items-center gap-1.5 rounded-full px-4 py-2 font-semibold border transition {{ $selectedShopId === 'all' ? 'bg-[var(--accent-dark)] text-[var(--accent-foreground)] border-[var(--accent-dark)] shadow-sm' : 'bg-[var(--card)] text-[var(--foreground)] border-[var(--border)] hover:bg-[var(--mint-100)]' }}">
                    <i class="fa-solid fa-layer-group text-[11px]"></i>
                    <span>All Branches ({{ $branches->count() }})</span>
                </a>
                @foreach($branches as $br)
                    <a href="{{ $buildReviewUrl(['shop_id' => (string) $br->id]) }}"
                       class="inline-flex items-center gap-1.5 rounded-full px-4 py-2 font-semibold border transition {{ (string) $selectedShopId === (string) $br->id ? 'bg-[var(--accent-dark)] text-[var(--accent-foreground)] border-[var(--accent-dark)] shadow-sm' : 'bg-[var(--card)] text-[var(--foreground)] border-[var(--border)] hover:bg-[var(--mint-100)]' }}">
                        <i class="fa-solid fa-code-branch text-[10px]"></i>
                        <span>{{ $br->display_branch_tag ?: ($br->area ?: $br->name) }}</span>
                    </a>
                @endforeach
            </div>
        @endif

        <!-- Top Summary Console Grid -->
        <div class="grid grid-cols-1 lg:grid-cols-12 gap-4 tabular-nums">
            <div class="lg:col-span-4 grid grid-cols-2 gap-3">
                <div class="meramot-console-tile p-4 sm:p-5 flex flex-col justify-between min-w-0">
                    <div class="flex items-center justify-between gap-2">
                        <span class="text-[10px] sm:text-xs font-bold uppercase text-[var(--muted-foreground)]">Average Rating</span>
                        <span class="flex h-8 w-8 items-center justify-center rounded-[12px] bg-amber-100 dark:bg-amber-950/50 text-amber-700 dark:text-amber-300"><i class="fa-solid fa-star text-xs"></i></span>
                    </div>
                    <div class="mt-2">
                        <div class="text-2xl sm:text-3xl font-bold text-amber-500">★ {{ number_format($avgRating, 2) }}</div>
                        <p class="text-[11px] text-[var(--muted-foreground)] mt-0.5">{{ number_format($totalReviews) }} total {{ \Illuminate\Support\Str::plural('review', $totalReviews) }}</p>
                    </div>
                </div>

                <div class="meramot-console-tile p-4 sm:p-5 flex flex-col justify-between min-w-0">
                    <div class="flex items-center justify-between gap-2">
                        <span class="text-[10px] sm:text-xs font-bold uppercase text-[var(--muted-foreground)]">Verified Repairs</span>
                        <span class="flex h-8 w-8 items-center justify-center rounded-[12px] bg-emerald-100 dark:bg-emerald-950/50 text-emerald-800 dark:text-emerald-300"><i class="fa-solid fa-shield-halved text-xs"></i></span>
                    </div>
                    <div class="mt-2">
                        <div class="text-2xl sm:text-3xl font-bold text-[var(--accent-dark)]">{{ number_format($verifiedCount) }}</div>
                        <p class="text-[11px] text-[var(--muted-foreground)] mt-0.5">From completed orders</p>
                    </div>
                </div>
            </div>

            <!-- Interactive 5->1 Star Distribution Filter -->
            <div class="lg:col-span-8 meramot-panel p-4 sm:p-5 space-y-2.5">
                <div class="flex items-center justify-between gap-2">
                    <span class="text-xs font-bold uppercase tracking-wider text-[var(--muted-foreground)]">Filter by Star Rating</span>
                    @if($selectedRating !== null)
                        <a href="{{ $buildReviewUrl(['rating' => null]) }}" class="text-xs font-semibold text-[var(--accent-dark)] hover:underline">
                            Show all ratings
                        </a>
                    @endif
                </div>
                <div class="grid grid-cols-1 sm:grid-cols-5 gap-2">
                    @foreach([5, 4, 3, 2, 1] as $star)
                        @php
                            $cnt = (int) ($starDistribution[(string) $star] ?? 0);
                            $pct = $totalReviews > 0 ? round(($cnt / $totalReviews) * 100) : 0;
                            $isStarActive = $selectedRating === $star;
                        @endphp
                        <a href="{{ $buildReviewUrl(['rating' => $isStarActive ? null : $star]) }}"
                           class="meramot-console-tile p-3 flex flex-col justify-between gap-1.5 transition {{ $isStarActive ? 'ring-2 ring-[var(--tile-border-hover)] bg-[var(--mint-100)]' : '' }}">
                            <div class="flex items-center justify-between text-xs font-bold">
                                <span class="text-amber-600 dark:text-amber-400">{{ $star }}★</span>
                                <span class="font-mono text-[var(--foreground)]">{{ $cnt }}</span>
                            </div>
                            <div class="h-1.5 w-full rounded-full bg-[var(--mint-100)] overflow-hidden">
                                <div class="h-full rounded-full bg-amber-500" style="width: {{ $pct }}%"></div>
                            </div>
                            <span class="text-[10px] text-[var(--muted-foreground)]">{{ $pct }}% of total</span>
                        </a>
                    @endforeach
                </div>
            </div>
        </div>

        <!-- Search, Verified Filter & Sort Toolbar -->
        <form method="GET" action="{{ route('vendor.reviews') }}" class="meramot-panel p-3.5 sm:p-4 flex flex-col md:flex-row md:items-center gap-3 text-xs">
            @if($selectedShopId !== 'all')
                <input type="hidden" name="shop_id" value="{{ $selectedShopId }}">
            @endif
            @if($selectedRating !== null)
                <input type="hidden" name="rating" value="{{ $selectedRating }}">
            @endif

            <div class="relative flex-1 min-w-0">
                <i class="fa-solid fa-magnifying-glass absolute left-3.5 top-1/2 -translate-y-1/2 text-[var(--muted-foreground)] text-xs"></i>
                <input type="text"
                       name="q"
                       value="{{ $search }}"
                       placeholder="Search review comment, customer name, or service..."
                       class="meramot-input pl-9">
            </div>

            <div class="flex flex-wrap items-center gap-2 shrink-0">
                <label class="inline-flex items-center gap-2 rounded-full border border-[var(--border)] bg-[var(--mint-50)] px-3.5 py-2 cursor-pointer font-semibold text-[var(--foreground)]">
                    <input type="checkbox" name="verified_only" value="1" @checked($verifiedOnly) onchange="this.form.submit()" class="rounded border-[var(--border)] text-emerald-700 focus:ring-emerald-600">
                    <span>Verified only</span>
                </label>

                <select name="sort" onchange="this.form.submit()" aria-label="Sort reviews" class="meramot-input w-auto py-2 pr-8 font-semibold">
                    <option value="newest" @selected($sort === 'newest')>Newest first</option>
                    <option value="highest" @selected($sort === 'highest')>Highest rating</option>
                    <option value="lowest" @selected($sort === 'lowest')>Lowest rating</option>
                </select>

                <button type="submit" class="meramot-btn-primary px-4 py-2">
                    Apply
                </button>

                @if($search !== '' || $selectedRating !== null || $verifiedOnly || $sort !== 'newest')
                    <a href="{{ route('vendor.reviews', array_filter(['shop_id' => $selectedShopId !== 'all' ? $selectedShopId : null])) }}"
                       class="meramot-btn-secondary px-3.5 py-2">
                        Reset
                    </a>
                @endif
            </div>
        </form>

        <!-- Reviews List -->
        <div class="space-y-3">
            @forelse($reviews as $rev)
                <article class="meramot-console-tile p-4 sm:p-5 space-y-2.5 text-xs">
                    <div class="flex flex-wrap items-start justify-between gap-2">
                        <div class="min-w-0 space-y-1">
                            <div class="flex flex-wrap items-center gap-2">
                                <span class="font-bold text-sm text-[var(--foreground)]">{{ $rev->customer?->name ?? 'Verified Customer' }}</span>
                                <span class="inline-flex items-center gap-0.5 rounded-full bg-amber-100 dark:bg-amber-950/60 border border-amber-300/60 px-2.5 py-0.5 text-[11px] font-bold text-amber-800 dark:text-amber-300 tabular-nums">
                                    {{ str_repeat('★', (int) $rev->rating) }}{{ str_repeat('☆', max(0, 5 - (int) $rev->rating)) }}
                                    <span class="ml-1">{{ (int) $rev->rating }}.0</span>
                                </span>
                                @if($rev->is_verified_purchase)
                                    <span class="inline-flex items-center gap-1 rounded-full bg-emerald-100 dark:bg-emerald-950/60 border border-emerald-300/60 px-2.5 py-0.5 text-[10px] font-bold text-emerald-900 dark:text-emerald-300">
                                        <i class="fa-solid fa-circle-check text-[9px]"></i> Verified Repair
                                    </span>
                                @endif
                                @if($rev->shop)
                                    <span class="inline-flex items-center gap-1 rounded-full bg-[var(--mint-100)] border border-[var(--border)] px-2.5 py-0.5 text-[10px] font-semibold text-[var(--accent-dark)]">
                                        <i class="fa-solid fa-store text-[9px]"></i>
                                        {{ $rev->shop->display_branch_tag ?: $rev->shop->name }}
                                    </span>
                                @endif
                            </div>

                            @if(!empty($rev->service_provided))
                                <p class="text-[11px] font-semibold text-[var(--accent-dark)]">
                                    <i class="fa-solid fa-wrench mr-1"></i>{{ $rev->service_provided }}
                                </p>
                            @endif
                        </div>

                        <div class="flex items-center gap-2 shrink-0 text-[11px] text-[var(--muted-foreground)] tabular-nums">
                            <span>{{ \App\Support\BdTime::format($rev->created_at, 'M d, Y') }}</span>
                            @if(!empty($rev->repair_request_id))
                                <a href="{{ route('vendor.request-details', $rev->repair_request_id) }}"
                                   class="meramot-btn-secondary px-3 py-1 text-[11px]">
                                    Order #{{ $rev->repair_request_id }} &rarr;
                                </a>
                            @endif
                        </div>
                    </div>

                    <p class="text-xs sm:text-sm text-[var(--foreground)] leading-relaxed break-words">
                        {{ $rev->review_comment }}
                    </p>
                </article>
            @empty
                <div class="meramot-panel p-8 sm:p-10 text-center space-y-2">
                    <div class="text-2xl text-amber-500"><i class="fa-regular fa-star"></i></div>
                    <h2 class="text-base font-bold text-[var(--foreground)]">No customer reviews match these filters</h2>
                    <p class="text-xs text-[var(--muted-foreground)]">Completed customer orders and verified storefront reviews will appear here automatically.</p>
                </div>
            @endforelse
        </div>

        @if($reviews->hasPages())
            <div class="pt-2">
                {{ $reviews->links() }}
            </div>
        @endif
    </div>
</div>
@endsection
