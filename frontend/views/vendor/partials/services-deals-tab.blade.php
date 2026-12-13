@php
    $sdStats = $vendorServiceDealStats ?? [
        'package_count' => 0,
        'shop_service_count' => 0,
        'total_count' => 0,
        'active_deal_count' => 0,
        'scheduled_or_expired_count' => 0,
        'avg_discount_pct' => 0,
    ];
    $sdFilterVal = $svcFilter ?? 'all';
    $sdSearchVal = $svcSearch ?? '';
    $sdFixedPackages = $vendorFixedPackages ?? collect();
    $sdShopServices = $vendorShopServices ?? collect();
    $sdHasMultiBranch = count($branches ?? []) > 1;
@endphp

<div x-show="activeTab === 'services_deals'" x-cloak class="space-y-4 sm:space-y-6">
    {{-- Top Summary Banner & 4 KPI Cards --}}
    <div class="rounded-lg border border-[var(--border)] bg-[var(--card)] p-4 sm:p-5 shadow-sm">
        <div class="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-3 mb-4">
            <div>
                <h2 class="text-base sm:text-xl font-bold text-[var(--foreground)] flex items-center gap-2">
                    <i class="fa-solid fa-tags text-[var(--accent-dark)]"></i>
                    <span>Services &amp; Fixed Package Deals</span>
                </h2>
            </div>

            <div class="flex flex-wrap items-center gap-2 shrink-0">
                <a href="{{ $activeBranch ? '/vendor/setup-shop?shop_id=' . $activeBranch->id : '/vendor/setup-shop' }}"
                   class="px-3.5 py-2 rounded-md border border-[var(--border)] bg-[var(--mint-100)] hover:bg-[var(--mint-200)] text-[var(--accent-dark)] text-xs font-bold transition inline-flex items-center gap-1.5">
                    <i class="fa-solid fa-sliders"></i>
                    <span>Manage Services &amp; Packages</span>
                </a>
                @if($publicPreviewShop)
                    <a href="/shops/{{ $publicPreviewShop->slug }}"
                       class="px-3.5 py-2 rounded-md bg-[var(--accent-dark)] text-[var(--accent-foreground)] text-xs font-semibold shadow-sm hover:opacity-90 transition inline-flex items-center gap-1.5">
                        <i class="fa-solid fa-arrow-up-right-from-square text-[11px]"></i>
                        <span>View Storefront</span>
                    </a>
                @endif
            </div>
        </div>

        {{-- 4 KPI Stat Cards --}}
        <div class="grid grid-cols-2 lg:grid-cols-4 gap-2.5 sm:gap-3.5">
            <div class="rounded-lg border border-[var(--border)] bg-[var(--mint-50)]/70 p-3 sm:p-4">
                <div class="text-[10px] sm:text-xs font-bold uppercase text-[var(--muted-foreground)]">Fixed Packages</div>
                <div class="text-xl sm:text-2xl font-bold text-[var(--foreground)] mt-0.5 tabular-nums">{{ number_format($sdStats['package_count']) }}</div>
                <div class="text-[10px] text-[var(--muted-foreground)] mt-0.5">Offered in selected scope</div>
            </div>
            <div class="rounded-lg border border-[var(--border)] bg-[var(--mint-50)]/70 p-3 sm:p-4">
                <div class="text-[10px] sm:text-xs font-bold uppercase text-[var(--muted-foreground)]">Workshop Services</div>
                <div class="text-xl sm:text-2xl font-bold text-emerald-800 mt-0.5 tabular-nums">{{ number_format($sdStats['shop_service_count']) }}</div>
                <div class="text-[10px] text-[var(--muted-foreground)] mt-0.5">Fixed-price listings</div>
            </div>
            <div class="rounded-lg border border-red-200 bg-red-50/60 p-3 sm:p-4">
                <div class="text-[10px] sm:text-xs font-bold uppercase text-red-800">Active Deals</div>
                <div class="text-xl sm:text-2xl font-bold text-red-600 mt-0.5 tabular-nums">{{ number_format($sdStats['active_deal_count']) }}</div>
                <div class="text-[10px] text-red-800/80 mt-0.5">Visible to customers now</div>
            </div>
            <div class="rounded-lg border border-amber-200 bg-amber-50/60 p-3 sm:p-4">
                <div class="text-[10px] sm:text-xs font-bold uppercase text-amber-900">Avg. Discount</div>
                <div class="text-xl sm:text-2xl font-bold text-amber-900 mt-0.5 tabular-nums">{{ $sdStats['avg_discount_pct'] > 0 ? ($sdStats['avg_discount_pct'] . '%') : '—' }}</div>
                <div class="text-[10px] text-amber-900/80 mt-0.5">{{ $sdStats['scheduled_or_expired_count'] > 0 ? ($sdStats['scheduled_or_expired_count'] . ' scheduled or ended') : 'Across active deals' }}</div>
            </div>
        </div>
    </div>

    {{-- Deal Price Editor Drawer --}}
    <div id="vsdDealDrawer" class="hidden rounded-lg border-2 border-[var(--accent-dark)]/35 bg-[var(--card)] p-4 sm:p-6 shadow-md">
        <div class="flex items-start justify-between gap-3 pb-3 mb-4 border-b border-[var(--border)]">
            <div class="min-w-0">
                <div class="flex flex-wrap items-center gap-2 mb-1">
                    <span id="vsdDrawerKindBadge" class="px-2 py-0.5 rounded bg-[var(--mint-100)] border border-[var(--border)] text-[10px] font-bold uppercase text-[var(--accent-dark)]">
                        Fixed Package
                    </span>
                    <span id="vsdDrawerBranchBadge" class="px-2 py-0.5 rounded bg-slate-100 border border-slate-200 text-[10px] font-semibold text-slate-700">
                        Branch
                    </span>
                </div>
                <h3 id="vsdDrawerTitle" class="text-base sm:text-lg font-bold text-[var(--foreground)] truncate">
                    Configure Deal Price
                </h3>
            </div>
            <button type="button"
                    onclick="window.vsdCloseDrawer()"
                    class="px-3 py-1.5 rounded-md border border-[var(--border)] bg-white text-xs font-bold text-[var(--foreground)] hover:bg-rose-50 hover:text-rose-700 transition shrink-0">
                <i class="fa-solid fa-xmark mr-1"></i>Close
            </button>
        </div>

        <form id="vsdDealForm" method="POST" action="" class="space-y-4 text-xs" onsubmit="return window.vsdValidateForm()">
            @csrf
            <input type="hidden" name="_method" value="PUT">
            <input type="hidden" name="shop_id" id="vsdShopIdInput" value="">
            <input type="hidden" name="return_shop_id" value="{{ $selectedShopId }}">
            <input type="hidden" name="deal_enabled" value="0">

            <div class="rounded-lg border border-red-300 bg-red-50/55 p-4 space-y-4">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <label class="inline-flex items-center gap-2 cursor-pointer font-semibold text-sm text-red-900">
                        <input type="checkbox"
                               name="deal_enabled"
                               id="vsdDealEnabled"
                               value="1"
                               onchange="window.vsdSyncEnabledState()"
                               class="w-4 h-4 rounded text-red-600 focus:ring-red-600">
                        <span>Enable Promotional Deal Price</span>
                    </label>

                    <div class="inline-flex items-center gap-2">
                        <span class="text-[11px] font-semibold text-[var(--muted-foreground)]">
                            Regular Price: <strong id="vsdRegularPriceLabel" class="text-[var(--foreground)] tabular-nums">৳0</strong>
                        </span>
                        <span class="px-2.5 py-0.5 rounded bg-red-600 text-white text-[10px] font-semibold">
                            Leave "To" empty for indefinite deal
                        </span>
                    </div>
                </div>

                <div id="vsdDealConfigGrid" class="grid grid-cols-1 lg:grid-cols-12 gap-4 pt-1">
                    <div class="lg:col-span-8 space-y-3">
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                            <div>
                                <label for="vsdDealPrice" class="block font-semibold text-red-950 mb-1">
                                    Deal Price (BDT ৳) <span class="text-red-600">*</span>
                                </label>
                                <input type="number"
                                       step="1"
                                       min="1"
                                       name="deal_price"
                                       id="vsdDealPrice"
                                       oninput="window.vsdHandlePriceInput()"
                                       placeholder="e.g. 1200"
                                       class="w-full rounded-xl border border-red-300 bg-white px-3 py-2 text-sm font-semibold text-red-700 tabular-nums">
                                <span id="vsdPriceHint" class="text-[10px] text-red-800/80 block mt-0.5">
                                    Must be lower than the regular price.
                                </span>
                            </div>

                            <div>
                                <label for="vsdDealPct" class="block font-semibold text-red-950 mb-1">
                                    Or Discount %
                                </label>
                                <input type="number"
                                       step="0.5"
                                       min="0.5"
                                       max="90"
                                       name="deal_discount_pct"
                                       id="vsdDealPct"
                                       oninput="window.vsdHandlePctInput()"
                                       placeholder="e.g. 20"
                                       class="w-full rounded-xl border border-red-300 bg-white px-3 py-2 text-sm font-bold text-red-900 tabular-nums">
                                <span class="text-[10px] text-red-800/80 block mt-0.5">
                                    Synced automatically with deal price.
                                </span>
                            </div>
                        </div>

                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                            <div>
                                <label for="vsdDealStart" class="block font-semibold text-red-950 mb-1">
                                    Deal Period — From:
                                </label>
                                <input type="datetime-local"
                                       name="deal_starts_at"
                                       id="vsdDealStart"
                                       onchange="window.vsdUpdatePreview()"
                                       class="w-full rounded-xl border border-red-300 bg-white px-3 py-2 text-red-950 font-semibold">
                                <span class="text-[10px] text-red-800/80 block mt-0.5">Leave blank to activate immediately.</span>
                            </div>

                            <div>
                                <div class="flex items-center justify-between mb-1">
                                    <label for="vsdDealEnd" class="font-semibold text-red-950">
                                        To (Optional — Empty = Indefinite):
                                    </label>
                                    <button type="button"
                                            onclick="document.getElementById('vsdDealEnd').value=''; window.vsdUpdatePreview();"
                                            class="text-[10px] font-semibold text-red-700 underline">
                                        Keep Indefinite
                                    </button>
                                </div>
                                <input type="datetime-local"
                                       name="deal_ends_at"
                                       id="vsdDealEnd"
                                       onchange="window.vsdUpdatePreview()"
                                       class="w-full rounded-xl border border-red-300 bg-white px-3 py-2 text-red-950 font-semibold">
                                <span class="text-[10px] text-red-800/80 block mt-0.5">Leave empty so the deal stays active until turned off.</span>
                            </div>
                        </div>

                        @if($sdHasMultiBranch)
                            <div id="vsdApplyAllWrap" class="hidden pt-1">
                                <label class="inline-flex items-center gap-2 cursor-pointer rounded-lg border border-red-200 bg-white px-3 py-2 font-semibold text-[var(--foreground)]">
                                    <input type="checkbox"
                                           name="apply_all_branches"
                                           id="vsdApplyAllBranches"
                                           value="1"
                                           class="w-4 h-4 rounded text-[var(--accent-dark)] focus:ring-[var(--accent-dark)]">
                                    <span>Apply this deal to all branches offering this fixed package</span>
                                </label>
                            </div>
                        @endif

                        <p id="vsdValidationMsg" class="hidden rounded-md bg-rose-100 border border-rose-300 px-3 py-2 text-[11px] font-bold text-rose-800"></p>
                    </div>

                    {{-- Live Visual Preview --}}
                    <div class="lg:col-span-4 rounded-lg bg-white border border-red-200 p-3.5 flex items-center gap-3 shadow-xs">
                        <div class="relative w-16 h-16 rounded-xl border border-slate-200 bg-slate-50 flex items-center justify-center shrink-0 overflow-hidden">
                            <span id="vsdPrevCornerBadge" class="w-10 h-10 rounded-full bg-red-600 text-white text-[10px] font-bold flex items-center justify-center shadow">
                                Deal!
                            </span>
                        </div>
                        <div class="min-w-0 flex-1">
                            <div class="flex items-center gap-1.5 flex-wrap">
                                <span class="text-[10px] font-semibold uppercase text-red-700">Customer Preview</span>
                                <span id="vsdPrevPctPill" class="px-1.5 py-0.5 rounded bg-rose-100 border border-rose-300 text-[9px] font-bold text-rose-800">
                                    20% OFF
                                </span>
                            </div>
                            <div class="flex items-baseline gap-2 flex-wrap mt-1 tabular-nums">
                                <span id="vsdPrevNormal" class="text-xs text-slate-400 line-through font-semibold">৳0</span>
                                <span id="vsdPrevDeal" class="text-base font-bold text-red-600">৳0</span>
                            </div>
                            <div id="vsdPrevSavings" class="text-[10px] font-semibold text-emerald-800 mt-0.5">
                                Save ৳0
                            </div>
                            <div id="vsdPrevWindow" class="text-[10px] font-bold text-[var(--muted-foreground)] mt-0.5">
                                Ongoing (Indefinite)
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="flex flex-wrap items-center justify-end gap-2.5 pt-2 border-t border-[var(--border)]">
                <button type="button"
                        onclick="window.vsdCloseDrawer()"
                        class="px-5 py-2 rounded-md border border-[var(--border)] bg-white text-xs font-bold text-[var(--foreground)] hover:bg-slate-50 transition">
                    Cancel
                </button>
                <button type="submit"
                        id="vsdSaveBtn"
                        class="px-6 py-2 rounded-md bg-[var(--accent-dark)] text-[var(--accent-foreground)] text-xs font-bold shadow-sm hover:opacity-90 transition">
                    Save Deal Price
                </button>
            </div>
        </form>
    </div>

    {{-- Search & Filter Bar --}}
    <div data-live-region="vendor-services-deals" class="rounded-lg border border-[var(--border)] bg-[var(--card)] p-3.5 sm:p-4 shadow-sm space-y-4">
        <div class="flex flex-col md:flex-row md:items-center justify-between gap-2.5">
            <form action="{{ route('vendor.dashboard') }}" method="GET" class="flex-1 flex items-center gap-2">
                <input type="hidden" name="tab" value="services_deals">
                <input type="hidden" name="shop_id" value="{{ $selectedShopId }}">
                @if($sdFilterVal !== 'all')
                    <input type="hidden" name="svc_filter" value="{{ $sdFilterVal }}">
                @endif
                <input type="text"
                       name="svc_q"
                       value="{{ $sdSearchVal }}"
                       placeholder="Search fixed packages or workshop services by title, category, branch..."
                       class="flex-1 rounded-md border border-[var(--border)] bg-white px-4 py-2 text-xs font-semibold text-[var(--foreground)]">
                <button type="submit"
                        class="px-4 py-2 rounded-md bg-[var(--accent-dark)] text-[var(--accent-foreground)] text-xs font-bold shrink-0">
                    Search
                </button>
            </form>

            {{-- Filter Pills --}}
            <div class="flex items-center gap-1.5 overflow-x-auto no-scrollbar text-xs">
                @foreach([
                    'all' => 'All (' . number_format($sdStats['total_count']) . ')',
                    'active_deals' => 'Active Deals (' . number_format($sdStats['active_deal_count']) . ')',
                    'packages' => 'Fixed Packages (' . number_format($sdStats['package_count']) . ')',
                    'shop_services' => 'Workshop Services (' . number_format($sdStats['shop_service_count']) . ')',
                    'scheduled_expired' => 'Scheduled / Ended (' . number_format($sdStats['scheduled_or_expired_count']) . ')',
                ] as $fKey => $fLabel)
                    <a href="{{ route('vendor.dashboard', array_filter(['tab' => 'services_deals', 'shop_id' => $selectedShopId, 'svc_q' => $sdSearchVal ?: null, 'svc_filter' => $fKey === 'all' ? null : $fKey])) }}"
                       class="shrink-0 px-3 py-1.5 rounded-md font-bold border transition {{ $sdFilterVal === $fKey ? 'bg-[var(--accent-dark)] text-[var(--accent-foreground)] border-[var(--accent-dark)]' : 'bg-[var(--mint-50)] text-[var(--foreground)] border-[var(--border)] hover:bg-[var(--mint-100)]' }}">
                        {{ $fLabel }}
                    </a>
                @endforeach
            </div>
        </div>

        @if($sdFixedPackages->isEmpty() && $sdShopServices->isEmpty())
            <div class="py-10 text-center text-xs text-[var(--muted-foreground)]">
                <i class="fa-solid fa-tags text-2xl mb-2 opacity-60"></i>
                <p class="font-bold text-[var(--foreground)]">No fixed-price services or packages found for this scope.</p>
                <a href="{{ $activeBranch ? '/vendor/setup-shop?shop_id=' . $activeBranch->id : '/vendor/setup-shop' }}"
                   class="mt-3 inline-flex items-center gap-1.5 px-4 py-2 rounded-md bg-[var(--accent-dark)] text-[var(--accent-foreground)] font-bold">
                    <i class="fa-solid fa-sliders"></i>
                    <span>Configure Services &amp; Packages</span>
                </a>
            </div>
        @endif

        {{-- Section 1: Fixed-Price Repair Packages --}}
        @if($sdFixedPackages->isNotEmpty())
            <div class="space-y-3 pt-1">
                <div class="flex items-center justify-between gap-2 border-b border-[var(--border)] pb-2">
                    <h3 class="text-sm font-bold text-[var(--foreground)] flex items-center gap-2">
                        <i class="fa-solid fa-box-open text-[var(--accent-dark)]"></i>
                        <span>Fixed-Price Repair Packages ({{ $sdFixedPackages->count() }})</span>
                    </h3>
                </div>

                <div class="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-3.5">
                    @foreach($sdFixedPackages as $entry)
                        @php
                            $pkgShop = $entry['shop'];
                            $pkg = $entry['package'];
                            $deal = $entry['deal'];
                            $payload = [
                                'kind' => 'package',
                                'title' => $pkg->title,
                                'shop_id' => (int) $pkgShop->id,
                                'branch_label' => $pkgShop->display_branch_tag ?: ($pkgShop->area . ', ' . $pkgShop->city),
                                'update_url' => route('vendor.service-deals.packages.update', ['package' => $pkg->id]),
                                'normal_price' => (float) $deal['normal_price'],
                                'deal_enabled' => (bool) $deal['deal_enabled'],
                                'deal_price' => $deal['deal_price'],
                                'deal_discount_pct' => $deal['raw_discount_pct'] ?? $deal['discount_pct'],
                                'deal_starts_at' => $deal['deal_starts_at'] ? $deal['deal_starts_at']->format('Y-m-d\TH:i') : '',
                                'deal_ends_at' => $deal['deal_ends_at'] ? $deal['deal_ends_at']->format('Y-m-d\TH:i') : '',
                            ];
                        @endphp
                        <div class="relative rounded-lg border {{ $deal['is_deal_active'] ? 'border-red-300 bg-red-50/20' : 'border-[var(--border)] bg-[var(--mint-50)]/45' }} p-4 flex flex-col justify-between gap-3">
                            @if($deal['is_deal_active'])
                                <span class="absolute top-2.5 right-2.5 w-9 h-9 rounded-full bg-red-600 text-white text-[9px] font-bold flex items-center justify-center shadow">
                                    Deal!
                                </span>
                            @endif

                            <div>
                                <div class="flex flex-wrap items-center gap-1.5 pr-10">
                                    <span class="rounded bg-white border border-[var(--border)] px-2 py-0.5 text-[10px] font-bold text-[var(--accent-dark)]">
                                        {{ $pkg->device_category }}
                                    </span>
                                    <span class="rounded bg-[var(--mint-100)] border border-[var(--border)] px-2 py-0.5 text-[10px] font-semibold text-[var(--foreground)]">
                                        {{ $pkgShop->display_branch_tag ?: $pkgShop->area }}
                                    </span>
                                </div>

                                <h4 class="text-sm font-bold text-[var(--foreground)] mt-2 pr-10 leading-snug">
                                    {{ $pkg->title }}
                                </h4>

                                <div class="mt-2 flex flex-wrap items-baseline gap-2 tabular-nums">
                                    @if($deal['is_deal_active'])
                                        <span class="text-xs line-through text-[var(--muted-foreground)] font-semibold">
                                            ৳{{ number_format($deal['normal_price']) }}
                                        </span>
                                        <span class="text-lg font-bold text-red-600">
                                            ৳{{ number_format($deal['effective_price']) }}
                                        </span>
                                        @if(!empty($deal['discount_pct']))
                                            <span class="rounded bg-rose-100 border border-rose-300 px-2 py-0.5 text-[10px] font-bold text-rose-800">
                                                {{ $deal['discount_pct'] }}% OFF
                                            </span>
                                        @endif
                                    @else
                                        <span class="text-lg font-bold text-[var(--accent-dark)]">
                                            ৳{{ number_format($deal['normal_price']) }}
                                        </span>
                                    @endif
                                </div>

                                <div class="mt-1.5 flex flex-wrap items-center gap-1.5 text-[10px] font-semibold">
                                    @if($deal['deal_status'] === 'active')
                                        <span class="text-emerald-800">
                                            <i class="fa-solid fa-circle-check mr-0.5"></i>{{ $deal['window_label'] }}
                                        </span>
                                    @elseif($deal['deal_status'] === 'scheduled')
                                        <span class="text-amber-800">
                                            <i class="fa-solid fa-clock mr-0.5"></i>Scheduled (৳{{ number_format((float) $deal['deal_price']) }} · {{ $deal['window_label'] }})
                                        </span>
                                    @elseif($deal['deal_status'] === 'expired')
                                        <span class="text-slate-600">
                                            <i class="fa-solid fa-calendar-xmark mr-0.5"></i>{{ $deal['window_label'] }}
                                        </span>
                                    @else
                                        <span class="text-[var(--muted-foreground)]">Standard fixed package price</span>
                                    @endif
                                </div>
                            </div>

                            <div class="flex flex-wrap items-center gap-2 pt-2.5 border-t border-[var(--border)]/70">
                                <button type="button"
                                        data-deal-config="{{ e(json_encode($payload)) }}"
                                        onclick="window.vsdOpenDrawer(this)"
                                        class="flex-1 rounded-md bg-[var(--accent-dark)] px-3 py-1.5 text-[11px] font-bold text-[var(--accent-foreground)] hover:opacity-90 transition">
                                    <i class="fa-solid fa-tag mr-1"></i>{{ $deal['deal_enabled'] ? 'Edit Deal' : 'Set Deal Price' }}
                                </button>
                                @if($deal['deal_enabled'])
                                    <form method="POST" action="{{ route('vendor.service-deals.packages.toggle', ['package' => $pkg->id]) }}">
                                        @csrf
                                        <input type="hidden" name="shop_id" value="{{ $pkgShop->id }}">
                                        <input type="hidden" name="return_shop_id" value="{{ $selectedShopId }}">
                                        <button type="submit"
                                                class="rounded-md border border-rose-300 bg-white px-3 py-1.5 text-[11px] font-bold text-rose-700 hover:bg-rose-50 transition">
                                            Turn Off Deal
                                        </button>
                                    </form>
                                @endif
                            </div>
                        </div>
                    @endforeach
                </div>
            </div>
        @endif

        {{-- Section 2: Workshop Fixed-Price Services --}}
        @if($sdShopServices->isNotEmpty())
            <div class="space-y-3 pt-2">
                <div class="flex items-center justify-between gap-2 border-b border-[var(--border)] pb-2">
                    <h3 class="text-sm font-bold text-[var(--foreground)] flex items-center gap-2">
                        <i class="fa-solid fa-screwdriver-wrench text-[var(--accent-dark)]"></i>
                        <span>Workshop Fixed-Price Services ({{ $sdShopServices->count() }})</span>
                    </h3>
                </div>

                <div class="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-3.5">
                    @foreach($sdShopServices as $entry)
                        @php
                            $svcShop = $entry['shop'];
                            $svc = $entry['service'];
                            $deal = $entry['deal'];
                            $payload = [
                                'kind' => 'shop_service',
                                'title' => $svc->name,
                                'shop_id' => (int) ($svcShop?->id ?? $svc->shop_id),
                                'branch_label' => $svcShop?->display_branch_tag ?: (($svcShop?->area ?? '') . ', ' . ($svcShop?->city ?? '')),
                                'update_url' => route('vendor.service-deals.services.update', ['service' => $svc->id]),
                                'normal_price' => (float) $deal['normal_price'],
                                'deal_enabled' => (bool) $deal['deal_enabled'],
                                'deal_price' => $deal['deal_price'],
                                'deal_discount_pct' => $deal['raw_discount_pct'] ?? $deal['discount_pct'],
                                'deal_starts_at' => $deal['deal_starts_at'] ? $deal['deal_starts_at']->format('Y-m-d\TH:i') : '',
                                'deal_ends_at' => $deal['deal_ends_at'] ? $deal['deal_ends_at']->format('Y-m-d\TH:i') : '',
                            ];
                        @endphp
                        <div class="relative rounded-lg border {{ $deal['is_deal_active'] ? 'border-red-300 bg-red-50/20' : 'border-[var(--border)] bg-[var(--mint-50)]/45' }} p-4 flex flex-col justify-between gap-3">
                            @if($deal['is_deal_active'])
                                <span class="absolute top-2.5 right-2.5 w-9 h-9 rounded-full bg-red-600 text-white text-[9px] font-bold flex items-center justify-center shadow">
                                    Deal!
                                </span>
                            @endif

                            <div>
                                <div class="flex flex-wrap items-center gap-1.5 pr-10">
                                    <span class="rounded bg-white border border-[var(--border)] px-2 py-0.5 text-[10px] font-bold text-[var(--accent-dark)]">
                                        {{ $svc->pricing_type === 'STARTING_FROM' ? 'Starting From' : 'Fixed Service' }}
                                    </span>
                                    @if($svcShop)
                                        <span class="rounded bg-[var(--mint-100)] border border-[var(--border)] px-2 py-0.5 text-[10px] font-semibold text-[var(--foreground)]">
                                            {{ $svcShop->display_branch_tag ?: $svcShop->area }}
                                        </span>
                                    @endif
                                </div>

                                <h4 class="text-sm font-bold text-[var(--foreground)] mt-2 pr-10 leading-snug">
                                    {{ $svc->name }}
                                </h4>

                                <div class="mt-2 flex flex-wrap items-baseline gap-2 tabular-nums">
                                    @if($deal['is_deal_active'])
                                        <span class="text-xs line-through text-[var(--muted-foreground)] font-semibold">
                                            ৳{{ number_format($deal['normal_price']) }}
                                        </span>
                                        <span class="text-lg font-bold text-red-600">
                                            ৳{{ number_format($deal['effective_price']) }}
                                        </span>
                                        @if(!empty($deal['discount_pct']))
                                            <span class="rounded bg-rose-100 border border-rose-300 px-2 py-0.5 text-[10px] font-bold text-rose-800">
                                                {{ $deal['discount_pct'] }}% OFF
                                            </span>
                                        @endif
                                    @else
                                        <span class="text-lg font-bold text-[var(--accent-dark)]">
                                            ৳{{ number_format($deal['normal_price']) }}
                                        </span>
                                    @endif
                                </div>

                                <div class="mt-1.5 flex flex-wrap items-center gap-1.5 text-[10px] font-semibold">
                                    @if($deal['deal_status'] === 'active')
                                        <span class="text-emerald-800">
                                            <i class="fa-solid fa-circle-check mr-0.5"></i>{{ $deal['window_label'] }}
                                        </span>
                                    @elseif($deal['deal_status'] === 'scheduled')
                                        <span class="text-amber-800">
                                            <i class="fa-solid fa-clock mr-0.5"></i>Scheduled (৳{{ number_format((float) $deal['deal_price']) }} · {{ $deal['window_label'] }})
                                        </span>
                                    @elseif($deal['deal_status'] === 'expired')
                                        <span class="text-slate-600">
                                            <i class="fa-solid fa-calendar-xmark mr-0.5"></i>{{ $deal['window_label'] }}
                                        </span>
                                    @else
                                        <span class="text-[var(--muted-foreground)]">Standard workshop service price</span>
                                    @endif
                                </div>
                            </div>

                            <div class="flex flex-wrap items-center gap-2 pt-2.5 border-t border-[var(--border)]/70">
                                <button type="button"
                                        data-deal-config="{{ e(json_encode($payload)) }}"
                                        onclick="window.vsdOpenDrawer(this)"
                                        class="flex-1 rounded-md bg-[var(--accent-dark)] px-3 py-1.5 text-[11px] font-bold text-[var(--accent-foreground)] hover:opacity-90 transition">
                                    <i class="fa-solid fa-tag mr-1"></i>{{ $deal['deal_enabled'] ? 'Edit Deal' : 'Set Deal Price' }}
                                </button>
                                @if($deal['deal_enabled'])
                                    <form method="POST" action="{{ route('vendor.service-deals.services.toggle', ['service' => $svc->id]) }}">
                                        @csrf
                                        <input type="hidden" name="return_shop_id" value="{{ $selectedShopId }}">
                                        <button type="submit"
                                                class="rounded-md border border-rose-300 bg-white px-3 py-1.5 text-[11px] font-bold text-rose-700 hover:bg-rose-50 transition">
                                            Turn Off Deal
                                        </button>
                                    </form>
                                @endif
                            </div>
                        </div>
                    @endforeach
                </div>
            </div>
        @endif
    </div>
</div>

<script>
(function () {
    let activeNormalPrice = 0;

    function formatBdt(val) {
        const n = Math.round(Number(val) || 0);
        return '৳' + n.toLocaleString('en-BD');
    }

    window.vsdOpenDrawer = function (btn) {
        const raw = btn?.getAttribute('data-deal-config');
        if (!raw) return;
        let data;
        try {
            data = JSON.parse(raw);
        } catch (e) {
            return;
        }

        const drawer = document.getElementById('vsdDealDrawer');
        const form = document.getElementById('vsdDealForm');
        if (!drawer || !form) return;

        activeNormalPrice = Number(data.normal_price || 0);
        form.action = data.update_url;

        document.getElementById('vsdShopIdInput').value = data.shop_id || '';
        document.getElementById('vsdDrawerKindBadge').textContent = data.kind === 'package' ? 'Fixed Package' : 'Workshop Service';
        document.getElementById('vsdDrawerBranchBadge').textContent = data.branch_label || 'Workshop';
        document.getElementById('vsdDrawerTitle').textContent = data.title || 'Configure Deal Price';
        document.getElementById('vsdRegularPriceLabel').textContent = formatBdt(activeNormalPrice);

        const applyAllWrap = document.getElementById('vsdApplyAllWrap');
        const applyAllChk = document.getElementById('vsdApplyAllBranches');
        if (applyAllWrap && applyAllChk) {
            applyAllChk.checked = false;
            if (data.kind === 'package') {
                applyAllWrap.classList.remove('hidden');
            } else {
                applyAllWrap.classList.add('hidden');
            }
        }

        const enabledEl = document.getElementById('vsdDealEnabled');
        const priceEl = document.getElementById('vsdDealPrice');
        const pctEl = document.getElementById('vsdDealPct');
        const startEl = document.getElementById('vsdDealStart');
        const endEl = document.getElementById('vsdDealEnd');

        enabledEl.checked = data.deal_enabled !== false;

        if (data.deal_price && Number(data.deal_price) > 0 && Number(data.deal_price) < activeNormalPrice) {
            priceEl.value = Math.round(Number(data.deal_price));
            pctEl.value = data.deal_discount_pct ? Number(data.deal_discount_pct) : Math.round(((activeNormalPrice - Number(data.deal_price)) / activeNormalPrice) * 100);
        } else {
            const suggestedPct = 20;
            pctEl.value = suggestedPct;
            priceEl.value = Math.max(1, Math.round(activeNormalPrice * (1 - suggestedPct / 100)));
        }

        startEl.value = data.deal_starts_at || '';
        endEl.value = data.deal_ends_at || '';

        const errBox = document.getElementById('vsdValidationMsg');
        if (errBox) {
            errBox.classList.add('hidden');
            errBox.textContent = '';
        }

        window.vsdSyncEnabledState();
        drawer.classList.remove('hidden');
        drawer.scrollIntoView({ behavior: 'smooth', block: 'start' });
    };

    window.vsdCloseDrawer = function () {
        document.getElementById('vsdDealDrawer')?.classList.add('hidden');
    };

    window.vsdSyncEnabledState = function () {
        const enabled = document.getElementById('vsdDealEnabled')?.checked;
        const grid = document.getElementById('vsdDealConfigGrid');
        const btn = document.getElementById('vsdSaveBtn');
        if (grid) {
            grid.classList.toggle('opacity-55', !enabled);
            grid.querySelectorAll('input').forEach(inp => {
                if (inp.id !== 'vsdDealEnabled') {
                    inp.disabled = !enabled;
                }
            });
        }
        if (btn) {
            btn.textContent = enabled ? 'Save Deal Price' : 'Turn Off Deal';
        }
        window.vsdUpdatePreview();
    };

    window.vsdHandlePriceInput = function () {
        const p = Number(document.getElementById('vsdDealPrice')?.value || 0);
        const pctEl = document.getElementById('vsdDealPct');
        if (pctEl && activeNormalPrice > 0 && p > 0 && p < activeNormalPrice) {
            const pct = ((activeNormalPrice - p) / activeNormalPrice) * 100;
            pctEl.value = Math.round(pct * 2) / 2;
        }
        window.vsdUpdatePreview();
    };

    window.vsdHandlePctInput = function () {
        const pct = Number(document.getElementById('vsdDealPct')?.value || 0);
        const priceEl = document.getElementById('vsdDealPrice');
        if (priceEl && activeNormalPrice > 0 && pct > 0 && pct < 95) {
            priceEl.value = Math.max(1, Math.round(activeNormalPrice * (1 - pct / 100)));
        }
        window.vsdUpdatePreview();
    };

    window.vsdUpdatePreview = function () {
        const enabled = document.getElementById('vsdDealEnabled')?.checked;
        const rawPrice = Number(document.getElementById('vsdDealPrice')?.value || 0);
        const rawPct = Number(document.getElementById('vsdDealPct')?.value || 0);

        let effective = activeNormalPrice;
        if (enabled && rawPrice > 0 && rawPrice < activeNormalPrice) {
            effective = rawPrice;
        } else if (enabled && rawPct > 0 && rawPct < 95) {
            effective = Math.max(1, Math.round(activeNormalPrice * (1 - rawPct / 100)));
        }

        const pct = activeNormalPrice > 0 && effective < activeNormalPrice
            ? Math.round(((activeNormalPrice - effective) / activeNormalPrice) * 100)
            : 0;
        const savings = Math.max(0, activeNormalPrice - effective);

        const normEl = document.getElementById('vsdPrevNormal');
        const dealEl = document.getElementById('vsdPrevDeal');
        const pctPill = document.getElementById('vsdPrevPctPill');
        const savEl = document.getElementById('vsdPrevSavings');
        const winEl = document.getElementById('vsdPrevWindow');
        const badgeEl = document.getElementById('vsdPrevCornerBadge');

        if (normEl) {
            normEl.textContent = formatBdt(activeNormalPrice);
            normEl.classList.toggle('hidden', !enabled || effective >= activeNormalPrice);
        }
        if (dealEl) {
            dealEl.textContent = formatBdt(effective);
            dealEl.className = enabled && effective < activeNormalPrice
                ? 'text-base font-bold text-red-600'
                : 'text-base font-bold text-[var(--accent-dark)]';
        }
        if (pctPill) {
            pctPill.textContent = pct + '% OFF';
            pctPill.classList.toggle('hidden', !enabled || pct <= 0);
        }
        if (badgeEl) {
            badgeEl.textContent = enabled ? 'Deal!' : 'Std';
            badgeEl.className = enabled
                ? 'w-10 h-10 rounded-full bg-red-600 text-white text-[10px] font-bold flex items-center justify-center shadow'
                : 'w-10 h-10 rounded-full bg-slate-500 text-white text-[10px] font-bold flex items-center justify-center shadow';
        }
        if (savEl) {
            savEl.textContent = enabled && savings > 0 ? ('Customer saves ' + formatBdt(savings)) : 'Standard fixed pricing';
        }

        const startVal = document.getElementById('vsdDealStart')?.value || '';
        const endVal = document.getElementById('vsdDealEnd')?.value || '';
        if (winEl) {
            if (!enabled) {
                winEl.textContent = 'Deal disabled';
            } else if (!endVal) {
                winEl.textContent = startVal
                    ? `From ${startVal.replace('T', ' ')} · Indefinite`
                    : 'Ongoing (Indefinite)';
            } else {
                winEl.textContent = `Valid ${startVal ? startVal.split('T')[0] : 'Now'} → ${endVal.split('T')[0]}`;
            }
        }
    };

    window.vsdValidateForm = function () {
        const enabled = document.getElementById('vsdDealEnabled')?.checked;
        const errBox = document.getElementById('vsdValidationMsg');
        if (!enabled) {
            if (errBox) errBox.classList.add('hidden');
            return true;
        }

        const priceVal = Number(document.getElementById('vsdDealPrice')?.value || 0);
        const startVal = document.getElementById('vsdDealStart')?.value || '';
        const endVal = document.getElementById('vsdDealEnd')?.value || '';

        let error = '';
        if (!(priceVal > 0 && priceVal < activeNormalPrice)) {
            error = 'Deal price must be greater than ৳0 and strictly lower than ' + formatBdt(activeNormalPrice) + '.';
        } else if (startVal && endVal && new Date(endVal) <= new Date(startVal)) {
            error = 'End date must be after the start date.';
        }

        if (error) {
            if (errBox) {
                errBox.textContent = error;
                errBox.classList.remove('hidden');
            }
            return false;
        }
        if (errBox) errBox.classList.add('hidden');
        return true;
    };
})();
</script>
