@extends('layouts.app')

@section('title', 'Vendor Control Center & Multi-Branch Dashboard | Meramot')

{{-- ==========================================================================
     FEATURE R11 & R15: Vendor Control Center, Multi-Branch Expansion & Dual Locations
     Assigned Member: Farhan Tanvir [Student ID: 22299179] (Team Lead)
     ========================================================================== --}}

@section('content')
@php
    $requestedTab = request('tab');
    if (!$requestedTab && (request()->has('sp_page') || request()->has('sp_q') || request()->has('sp_filter'))) {
        $requestedTab = 'spare_parts';
    } elseif (!$requestedTab && (request()->has('svc_q') || request()->has('svc_filter'))) {
        $requestedTab = 'services_deals';
    }
    $initialTab = in_array($requestedTab, ['overview', 'marketplace', 'direct_orders', 'assigned_jobs', 'branches', 'services_deals', 'spare_parts', 'vouchers', 'payouts'], true)
        ? $requestedTab
        : 'overview';
    $brandTitle = $vendorProfile->canonical_brand_name ?? 'ProTech Solutions';
    $publicPreviewShop = $activeBranch ?? ($branches->first() ?? null);
    $vendorPhone = trim((string) (auth()->user()?->phone ?: $vendorProfile->alert_phone ?: $vendorProfile->phone ?: ''));
    $isPhoneVerified = (bool) (auth()->user()?->is_phone_verified ?? false);
@endphp
<div
    class="mx-auto max-w-7xl px-3 py-3 sm:px-4 sm:py-6 md:px-6"
    x-data="{
        activeTab: @js($initialTab),
        mapTarget: 'new',
        editingBranchId: null,
        phoneVerified: @js($isPhoneVerified),
        vendorPhone: @js($vendorPhone),
        phoneModalOpen: false,
        phoneOtpStepSent: false,
        phoneOtpCode: '',
        phoneOtpSending: false,
        phoneOtpVerifying: false,
        phoneOtpFeedback: '',
        phoneOtpError: '',
        openPhoneVerifyModal() {
            this.phoneOtpStepSent = false;
            this.phoneOtpCode = '';
            this.phoneOtpFeedback = '';
            this.phoneOtpError = '';
            this.phoneModalOpen = true;
        },
        async sendPhoneOtp() {
            this.phoneOtpSending = true;
            this.phoneOtpError = '';
            this.phoneOtpFeedback = '';
            try {
                const resp = await fetch('/api/verification/send-otp', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content
                    },
                    body: JSON.stringify({ channel: 'phone', phone: (this.vendorPhone || '').trim() })
                });
                const data = await resp.json();
                if (!resp.ok) throw new Error(data.message || 'Could not send verification SMS.');
                if (data.phone) this.vendorPhone = data.phone;
                this.phoneOtpFeedback = data.message || 'Verification code sent.';
                this.phoneOtpStepSent = true;
            } catch (err) {
                this.phoneOtpError = err.message || 'Failed to send verification code.';
            } finally {
                this.phoneOtpSending = false;
            }
        },
        async verifyPhoneOtp() {
            if (!this.phoneOtpCode || this.phoneOtpCode.trim().length < 6) {
                this.phoneOtpError = 'Enter the 6-digit SMS verification code.';
                return;
            }
            this.phoneOtpVerifying = true;
            this.phoneOtpError = '';
            try {
                const resp = await fetch('/api/verification/verify-otp', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content
                    },
                    body: JSON.stringify({ channel: 'phone', otp: this.phoneOtpCode.trim() })
                });
                const data = await resp.json();
                if (!resp.ok) throw new Error(data.message || 'Invalid verification code.');
                this.phoneVerified = true;
                this.phoneModalOpen = false;
            } catch (err) {
                this.phoneOtpError = err.message || 'Verification failed.';
            } finally {
                this.phoneOtpVerifying = false;
            }
        },
        newBranch: {
            branchName: '',
            primaryBranchName: @js($branches->first()?->area ? $branches->first()->area . ' Main Branch' : 'Main Branch'),
            gpsAddress: '',
            vendorAddress: '',
            sameAsGps: false,
            lat: '23.793700',
            lng: '90.406600',
            city: 'Dhaka',
            area: ''
        },
        openMapFor(target) {
            this.mapTarget = target;
            this.$dispatch('meramot-open-location-modal');
        },
        handleMapPicked(loc) {
            if (!loc) return;
            if (this.mapTarget === 'new') {
                this.newBranch.gpsAddress = loc.address || '';
                this.newBranch.lat = typeof loc.lat === 'number' ? loc.lat.toFixed(6) : this.newBranch.lat;
                this.newBranch.lng = typeof loc.lng === 'number' ? loc.lng.toFixed(6) : this.newBranch.lng;
                if (loc.city) {
                    this.newBranch.city = window.MeramotLocationCatalog
                        ? window.MeramotLocationCatalog.findDistrict(loc.city)
                        : loc.city;
                }
                if (loc.area) this.newBranch.area = loc.area;
                if (this.newBranch.sameAsGps) {
                    this.newBranch.vendorAddress = this.newBranch.gpsAddress;
                }
            } else {
                window.dispatchEvent(new CustomEvent('vendor-branch-map-picked-' + this.mapTarget, { detail: loc }));
            }
        }
    }"
    @meramot-location-changed.window="handleMapPicked($event.detail)"
>

    <!-- Header -->
    <div class="mb-3 sm:mb-5 flex flex-col md:flex-row md:items-center md:justify-between gap-2.5 sm:gap-4">
        <div class="min-w-0">
            <div class="flex items-center justify-between gap-2 mb-1">
                <div class="flex items-center gap-1.5 sm:gap-2 text-[11px] sm:text-xs text-[var(--muted-foreground)] min-w-0 truncate">
                    <a href="/" class="hover:underline">Home</a>
                    <span>/</span>
                    <span class="text-[var(--foreground)] font-semibold">Vendor Portal</span>
                    <span>/</span>
                    <span class="text-[var(--accent-dark)] font-bold capitalize" x-text="activeTab.replace('_', ' ')">Overview</span>
                </div>
                @if($vendorProfile->is_branched)
                    <span class="sm:hidden inline-flex shrink-0 items-center gap-1 rounded bg-[var(--accent-dark)] px-2.5 py-0.5 text-[10px] font-bold text-[var(--accent-foreground)]">
                        <i class="fa-solid fa-code-branch text-[9px]"></i>
                        <span>{{ count($branches) }} Branches</span>
                    </span>
                @endif
            </div>
            <h1 class="text-lg sm:text-2xl font-bold text-[var(--foreground)] leading-tight flex flex-wrap items-center gap-x-2 gap-y-1">
                <span><i class="fa-solid fa-store text-[var(--accent-dark)] mr-1.5 text-base sm:text-xl"></i>{{ $brandTitle }} — Operations Dashboard</span>
                @if($vendorProfile->is_branched)
                    <span class="hidden sm:inline-flex items-center gap-1 rounded bg-[var(--accent-dark)] px-3 py-0.5 text-xs font-bold text-[var(--accent-foreground)]">
                        <i class="fa-solid fa-code-branch text-[10px]"></i>
                        <span>Multi-Branch Brand ({{ count($branches) }} Shops)</span>
                    </span>
                @endif
            </h1>
            <p class="text-[11px] sm:text-xs text-[var(--muted-foreground)] mt-0.5 flex flex-wrap items-center gap-1.5 sm:gap-2">
                <span class="dev-only-badge px-2 py-0.5 rounded bg-emerald-100 text-emerald-900 font-mono text-[10px] border border-emerald-300">
                    Feature R11 &amp; R15 • Assigned: Farhan Tanvir [22299179] (Lead)
                </span>
                <span>
                    Viewing:
                    <strong class="text-[var(--foreground)]">
                        {{ $activeBranch ? ($activeBranch->display_branch_tag ?: $activeBranch->area) . ' (' . $activeBranch->city . ')' : 'All Branches (' . count($branches) . ' Workshops)' }}
                    </strong>
                </span>
                <template x-if="phoneVerified">
                    <span class="inline-flex items-center gap-1 rounded px-2 py-0.5 text-[10px] font-bold bg-emerald-100 text-emerald-900 border border-emerald-300">
                        <i class="fa-solid fa-circle-check"></i> Phone Verified
                    </span>
                </template>
                <a href="/vendor/alert-settings" class="inline-flex items-center gap-1 rounded px-2 py-0.5 text-[10px] font-bold bg-[var(--mint-100)] text-[var(--accent-dark)] border border-[var(--border)] hover:bg-[var(--mint-200)] transition">
                    <i class="fa-solid fa-tower-broadcast"></i> SMS &amp; Alerts
                </a>
            </p>
        </div>

        <div class="grid grid-cols-3 sm:flex sm:flex-wrap items-center gap-1.5 sm:gap-2.5 shrink-0">
            <button
                type="button"
                @click="activeTab = 'branches'"
                class="min-h-[40px] sm:min-h-0 justify-center rounded-md bg-[var(--accent-dark)] text-[var(--accent-foreground)] text-[11px] sm:text-xs font-bold px-2.5 py-2 sm:px-4 flex items-center gap-1 sm:gap-1.5 shadow-sm hover:opacity-90 transition whitespace-nowrap"
            >
                <i class="fa-solid fa-code-branch"></i>
                <span class="sm:hidden">Branches</span>
                <span class="hidden sm:inline">Manage Branches</span>
            </button>
            <a href="{{ $activeBranch ? '/vendor/setup-shop?shop_id=' . $activeBranch->id : '/vendor/setup-shop' }}" class="min-h-[40px] sm:min-h-0 justify-center rounded-md border border-[var(--border)] bg-[var(--mint-100)] px-2.5 py-2 sm:px-4 text-[11px] sm:text-xs font-bold text-[var(--accent-dark)] hover:bg-[var(--mint-200)] transition flex items-center gap-1 whitespace-nowrap">
                <i class="fa-solid fa-sliders"></i>
                <span class="sm:hidden">Pricing</span>
                <span class="hidden sm:inline">Pricing &amp; Services</span>
            </a>
            @if($publicPreviewShop)
                <a href="/shops/{{ $publicPreviewShop->slug }}" class="min-h-[40px] sm:min-h-0 justify-center rounded-md border border-[var(--border)] bg-[var(--card)] px-2.5 py-2 sm:px-4 text-[11px] sm:text-xs font-semibold text-[var(--foreground)] hover:bg-[var(--mint-50)] transition flex items-center whitespace-nowrap">
                    <span class="sm:hidden">Public Shop &rarr;</span>
                    <span class="hidden sm:inline">View Public Shop &rarr;</span>
                </a>
            @endif
        </div>
    </div>

    <!-- Flash & Error Messages -->
    @if(session('success'))
        <div class="mb-2.5 sm:mb-5 rounded-xl sm:rounded-lg border border-emerald-400 bg-emerald-50 px-3 py-2 sm:px-4 sm:py-3 text-[11px] sm:text-xs font-bold text-emerald-900 flex items-center justify-between gap-2 shadow-sm">
            <div class="flex items-center gap-2 min-w-0">
                <i class="fa-solid fa-circle-check text-emerald-700 shrink-0"></i>
                <span class="truncate sm:whitespace-normal">{{ session('success') }}</span>
            </div>
        </div>
    @endif

    @if($errors->any())
        <div class="mb-2.5 sm:mb-5 rounded-xl sm:rounded-lg border border-rose-300 bg-rose-50 px-3 py-2 sm:px-4 sm:py-3 text-[11px] sm:text-xs text-rose-800 space-y-1">
            @foreach($errors->all() as $err)
                <div class="font-semibold"><i class="fa-solid fa-circle-exclamation mr-1"></i>{{ $err }}</div>
            @endforeach
        </div>
    @endif

    <!-- Phone Number Verification Bar (when unverified) -->
    <div
        x-show="!phoneVerified"
        x-cloak
        class="mb-3 sm:mb-5 rounded-lg border border-amber-300 bg-amber-50 px-4 py-3 text-xs text-amber-950 flex flex-wrap items-center justify-between gap-3"
    >
        <div class="flex items-center gap-2.5">
            <i class="fa-solid fa-mobile-screen-button text-amber-700 text-base"></i>
            <div>
                <span class="font-bold">Phone number not verified</span>
                <span class="text-amber-900/90 ml-1" x-text="vendorPhone ? '(' + vendorPhone + ')' : '(No number saved)'"></span>
            </div>
        </div>
        <button
            type="button"
            @click="openPhoneVerifyModal()"
            class="rounded-full bg-[var(--accent-dark)] px-4 py-1.5 text-[11px] font-bold text-[var(--accent-foreground)] hover:opacity-90 transition"
        >
            Verify Phone Number
        </button>
    </div>

    <!-- ── Multi-Branch Switcher Bar ── -->
    <div class="mb-3 sm:mb-5 rounded-lg border border-[var(--border)] bg-[var(--card)] p-2.5 sm:p-3.5 shadow-sm text-xs">
        <div class="flex items-center justify-between gap-2 mb-1.5 md:hidden">
            <span class="font-bold uppercase tracking-wider text-[10px] text-[var(--muted-foreground)]">
                <i class="fa-solid fa-building-circle-check text-[var(--accent-dark)] mr-1"></i>Active Scope:
            </span>
            <button
                type="button"
                @click="activeTab = 'branches'"
                class="text-[11px] font-bold text-[var(--accent-dark)] hover:underline shrink-0"
            >
                + Add / Manage
            </button>
        </div>
        <div class="flex items-center justify-between gap-3">
            <div class="flex items-center gap-1.5 sm:gap-2 overflow-x-auto md:flex-wrap no-scrollbar max-w-full pb-0.5 md:pb-0">
                <span class="hidden md:inline-flex items-center font-bold uppercase tracking-wider text-[10px] text-[var(--muted-foreground)] shrink-0">
                    <i class="fa-solid fa-building-circle-check text-[var(--accent-dark)] mr-1"></i>Active Scope:
                </span>
                <a
                    href="/vendor/dashboard?shop_id=all"
                    :href="'/vendor/dashboard?shop_id=all&tab=' + activeTab"
                    class="min-h-[40px] sm:min-h-0 inline-flex items-center shrink-0 whitespace-nowrap rounded-md px-3 sm:px-3.5 py-1.5 text-[11px] sm:text-xs font-bold transition {{ $selectedShopId === 'all' ? 'bg-[var(--accent-dark)] text-[var(--accent-foreground)] shadow-sm' : 'bg-[var(--mint-100)] text-[var(--foreground)] border border-[var(--border)] hover:bg-[var(--mint-200)]' }}"
                >
                    All Branches ({{ count($branches) }})
                </a>
                @foreach($branches as $bItem)
                    <a
                        href="/vendor/dashboard?shop_id={{ $bItem->id }}"
                        :href="'/vendor/dashboard?shop_id={{ $bItem->id }}&tab=' + activeTab"
                        class="min-h-[40px] sm:min-h-0 shrink-0 whitespace-nowrap rounded-md px-3 sm:px-3.5 py-1.5 text-[11px] sm:text-xs font-semibold transition flex items-center gap-1 sm:gap-1.5 {{ (string) $selectedShopId === (string) $bItem->id ? 'bg-[var(--accent-dark)] text-[var(--accent-foreground)] font-bold shadow-sm' : 'bg-[var(--mint-100)] text-[var(--foreground)] border border-[var(--border)] hover:bg-[var(--mint-200)]' }}"
                    >
                        <i class="fa-solid fa-code-branch text-[10px]"></i>
                        <span>{{ $bItem->display_branch_tag ?: ($bItem->area . ' Shop') }}</span>
                        <span class="opacity-75 text-[10px]">({{ $bItem->city }})</span>
                    </a>
                @endforeach
            </div>

            <button
                type="button"
                @click="activeTab = 'branches'"
                class="hidden md:inline-block text-[11px] font-bold text-[var(--accent-dark)] hover:underline shrink-0"
            >
                + Add Branch / Manage Locations
            </button>
        </div>
    </div>

    <!-- ── Dashboard Navigation Tabs ── -->
    <div class="grid grid-cols-2 gap-1.5 sm:flex sm:flex-wrap sm:gap-1.5 lg:gap-2 border-b border-[var(--border)] pb-2.5 sm:pb-3 mb-3.5 sm:mb-6 text-[11px] sm:text-xs xl:text-sm min-w-0">
        <button
            type="button"
            @click="activeTab = 'overview'"
            :class="activeTab === 'overview' ? 'bg-[var(--card)] text-[var(--accent-dark)] font-bold border border-[var(--accent-dark)]/40 sm:border-[var(--border)] shadow-sm' : 'bg-[var(--mint-100)]/60 sm:bg-transparent text-[var(--muted-foreground)] hover:bg-[var(--mint-50)] border border-[var(--border)]/60 sm:border-transparent'"
            class="min-h-[40px] justify-between sm:justify-start rounded-xl sm:rounded-md md:rounded-t-2xl px-2.5 sm:px-3.5 lg:px-4 py-2 transition flex items-center gap-1.5 min-w-0"
        >
            <span class="flex items-center gap-1.5 truncate">
                <i class="fa-solid fa-chart-pie text-xs shrink-0"></i>
                <span class="truncate">Overview</span>
            </span>
        </button>

        <button
            type="button"
            @click="activeTab = 'branches'"
            :class="activeTab === 'branches' ? 'bg-[var(--card)] text-[var(--accent-dark)] font-bold border border-[var(--accent-dark)]/40 sm:border-[var(--border)] shadow-sm' : 'bg-[var(--mint-100)]/60 sm:bg-transparent text-[var(--muted-foreground)] hover:bg-[var(--mint-50)] border border-[var(--border)]/60 sm:border-transparent'"
            class="min-h-[40px] justify-between sm:justify-start rounded-xl sm:rounded-md md:rounded-t-2xl px-2.5 sm:px-3.5 lg:px-4 py-2 transition flex items-center gap-1.5 min-w-0"
        >
            <span class="flex items-center gap-1.5 truncate">
                <i class="fa-solid fa-code-branch text-xs text-[var(--accent-dark)] shrink-0"></i>
                <span class="sm:hidden truncate">Branches</span>
                <span class="hidden sm:inline">Branches &amp; Dual Locations</span>
            </span>
            <span class="shrink-0 rounded bg-[var(--accent-dark)] px-2 py-0.5 text-[10px] text-[var(--accent-foreground)] font-bold">{{ count($branches) }}</span>
        </button>

        <button
            type="button"
            @click="activeTab = 'marketplace'"
            :class="activeTab === 'marketplace' ? 'bg-[var(--card)] text-[var(--accent-dark)] font-bold border border-[var(--accent-dark)]/40 sm:border-[var(--border)] shadow-sm' : 'bg-[var(--mint-100)]/60 sm:bg-transparent text-[var(--muted-foreground)] hover:bg-[var(--mint-50)] border border-[var(--border)]/60 sm:border-transparent'"
            class="min-h-[40px] justify-between sm:justify-start rounded-xl sm:rounded-md md:rounded-t-2xl px-2.5 sm:px-3.5 lg:px-4 py-2 transition flex items-center gap-1.5 min-w-0"
        >
            <span class="flex items-center gap-1.5 truncate">
                <i class="fa-solid fa-gavel text-xs text-amber-600 shrink-0"></i>
                <span class="sm:hidden truncate">Market Bids</span>
                <span class="hidden sm:inline">Marketplace Bids</span>
            </span>
            <span class="shrink-0 rounded bg-[var(--accent-dark)] px-2 py-0.5 text-[10px] text-[var(--accent-foreground)] font-bold">{{ ($marketplaceRequests ?? collect())->count() }} Open</span>
        </button>

        <button
            type="button"
            @click="activeTab = 'direct_orders'"
            :class="activeTab === 'direct_orders' ? 'bg-[var(--card)] text-[var(--accent-dark)] font-bold border border-[var(--accent-dark)]/40 sm:border-[var(--border)] shadow-sm' : 'bg-[var(--mint-100)]/60 sm:bg-transparent text-[var(--muted-foreground)] hover:bg-[var(--mint-50)] border border-[var(--border)]/60 sm:border-transparent'"
            class="min-h-[40px] justify-between sm:justify-start rounded-xl sm:rounded-md md:rounded-t-2xl px-2.5 sm:px-3.5 lg:px-4 py-2 transition flex items-center gap-1.5 min-w-0"
        >
            <span class="flex items-center gap-1.5 truncate">
                <i class="fa-solid fa-box text-xs text-emerald-700 shrink-0"></i>
                <span class="truncate">Direct Orders</span>
            </span>
            <span class="shrink-0 rounded bg-emerald-800 px-2 py-0.5 text-[10px] text-white font-bold">{{ ($directOrders ?? collect())->count() }}</span>
        </button>

        <button
            type="button"
            @click="activeTab = 'assigned_jobs'"
            :class="activeTab === 'assigned_jobs' ? 'bg-[var(--card)] text-[var(--accent-dark)] font-bold border border-[var(--accent-dark)]/40 sm:border-[var(--border)] shadow-sm' : 'bg-[var(--mint-100)]/60 sm:bg-transparent text-[var(--muted-foreground)] hover:bg-[var(--mint-50)] border border-[var(--border)]/60 sm:border-transparent'"
            class="min-h-[40px] justify-between sm:justify-start rounded-xl sm:rounded-md md:rounded-t-2xl px-2.5 sm:px-3.5 lg:px-4 py-2 transition flex items-center gap-1.5 min-w-0"
        >
            <span class="flex items-center gap-1.5 truncate">
                <i class="fa-solid fa-screwdriver-wrench text-xs text-[var(--accent-dark)] shrink-0"></i>
                <span class="sm:hidden truncate">Orders &amp; Jobs</span>
                <span class="hidden sm:inline">Orders &amp; Repair Jobs</span>
            </span>
            @php
                $totalAssignedBadge = (isset($activeJobs) && method_exists($activeJobs, 'total') ? $activeJobs->total() : ($activeJobs ?? collect())->count())
                    + (isset($sparePartOrders) && method_exists($sparePartOrders, 'total') ? $sparePartOrders->total() : ($sparePartOrders ?? collect())->count());
            @endphp
            <span class="shrink-0 rounded bg-[var(--accent-dark)] px-2 py-0.5 text-[10px] text-[var(--accent-foreground)] font-bold">{{ $totalAssignedBadge }}<span class="hidden sm:inline"> Active</span></span>
        </button>

        <button
            type="button"
            @click="activeTab = 'services_deals'"
            data-vendor-services-deals-tab-btn
            :class="activeTab === 'services_deals' ? 'bg-[var(--card)] text-[var(--accent-dark)] font-bold border border-[var(--accent-dark)]/40 sm:border-[var(--border)] shadow-sm' : 'bg-[var(--mint-100)]/60 sm:bg-transparent text-[var(--muted-foreground)] hover:bg-[var(--mint-50)] border border-[var(--border)]/60 sm:border-transparent'"
            class="min-h-[40px] justify-between sm:justify-start rounded-xl sm:rounded-md md:rounded-t-2xl px-2.5 sm:px-3.5 lg:px-4 py-2 transition flex items-center gap-1.5 min-w-0"
        >
            <span class="flex items-center gap-1.5 truncate">
                <i class="fa-solid fa-tags text-xs text-red-600 shrink-0"></i>
                <span class="sm:hidden truncate">Deals</span>
                <span class="hidden sm:inline">Services &amp; Deals</span>
            </span>
            <span class="shrink-0 rounded {{ ($vendorServiceDealStats['active_deal_count'] ?? 0) > 0 ? 'bg-red-600 text-white' : 'bg-[var(--accent-dark)] text-white' }} px-2 py-0.5 text-[10px] font-bold">
                {{ number_format(($vendorServiceDealStats['active_deal_count'] ?? 0) > 0 ? $vendorServiceDealStats['active_deal_count'] : ($vendorServiceDealStats['total_count'] ?? 0)) }}
            </span>
        </button>

        <button
            type="button"
            @click="activeTab = 'spare_parts'"
            :class="activeTab === 'spare_parts' ? 'bg-[var(--card)] text-[var(--accent-dark)] font-bold border border-[var(--accent-dark)]/40 sm:border-[var(--border)] shadow-sm' : 'bg-[var(--mint-100)]/60 sm:bg-transparent text-[var(--muted-foreground)] hover:bg-[var(--mint-50)] border border-[var(--border)]/60 sm:border-transparent'"
            class="min-h-[40px] justify-between sm:justify-start rounded-xl sm:rounded-md md:rounded-t-2xl px-2.5 sm:px-3.5 lg:px-4 py-2 transition flex items-center gap-1.5 min-w-0"
        >
            <span class="flex items-center gap-1.5 truncate">
                <i class="fa-solid fa-microchip text-xs text-rose-600 shrink-0"></i>
                <span class="truncate">Spare Parts</span>
            </span>
            <span class="shrink-0 rounded bg-rose-600 px-2 py-0.5 text-[10px] text-white font-bold">{{ number_format($vendorSparePartStats['total_count'] ?? 0) }}</span>
        </button>

        <button
            type="button"
            @click="activeTab = 'vouchers'"
            data-vendor-vouchers-tab-btn
            :class="activeTab === 'vouchers' ? 'bg-[var(--card)] text-[var(--accent-dark)] font-bold border border-[var(--accent-dark)]/40 sm:border-[var(--border)] shadow-sm' : 'bg-[var(--mint-100)]/60 sm:bg-transparent text-[var(--muted-foreground)] hover:bg-[var(--mint-50)] border border-[var(--border)]/60 sm:border-transparent'"
            class="min-h-[40px] justify-between sm:justify-start rounded-xl sm:rounded-md md:rounded-t-2xl px-2.5 sm:px-3.5 lg:px-4 py-2 transition flex items-center gap-1.5 min-w-0"
        >
            <span class="flex items-center gap-1.5 truncate">
                <i class="fa-solid fa-ticket text-xs text-[var(--accent-dark)] shrink-0"></i>
                <span class="truncate">Vouchers</span>
            </span>
            <span class="shrink-0 rounded bg-[var(--accent-dark)] px-2 py-0.5 text-[10px] text-white font-bold">{{ ($vendorVouchers ?? collect())->count() }}</span>
        </button>

        <button
            type="button"
            @click="activeTab = 'payouts'"
            :class="activeTab === 'payouts' ? 'bg-[var(--card)] text-[var(--accent-dark)] font-bold border border-[var(--accent-dark)]/40 sm:border-[var(--border)] shadow-sm' : 'bg-[var(--mint-100)]/60 sm:bg-transparent text-[var(--muted-foreground)] hover:bg-[var(--mint-50)] border border-[var(--border)]/60 sm:border-transparent'"
            class="min-h-[40px] justify-between sm:justify-start rounded-xl sm:rounded-md md:rounded-t-2xl px-2.5 sm:px-3.5 lg:px-4 py-2 transition flex items-center gap-1.5 min-w-0"
        >
            <span class="flex items-center gap-1.5 truncate">
                <i class="fa-solid fa-money-bill-transfer text-xs text-emerald-700 shrink-0"></i>
                <span class="sm:hidden truncate">Payouts</span>
                <span class="hidden sm:inline">Earnings &amp; Payouts</span>
            </span>
            <span class="shrink-0 rounded bg-emerald-700 px-2 py-0.5 text-[10px] text-white font-bold">৳{{ number_format($branchMetrics['available_to_request'] ?? 0, 0) }}</span>
        </button>
    </div>

    <!-- ── TAB 1: OVERVIEW ── -->
    @php
        $va = $vendorAnalytics ?? [];
        $vaFeePct = rtrim(rtrim(number_format((float) ($va['commission_rate_pct'] ?? $vendorProfile->effectiveCommissionRatePct()), 2), '0'), '.');
        $vaTrend = $va['earnings_trend'] ?? [];
        $vaDir = $vaTrend['direction'] ?? 'STEADY';
        $vaDelta = (float) ($vaTrend['rate_delta_pct'] ?? 0);
        $vaSvc = $va['services'] ?? [];
        $vaParts = $va['spare_parts'] ?? [];
        $vaBidding = $va['bidding'] ?? [
            'total_bids' => (int) ($va['total_bids_submitted'] ?? 0),
            'accepted_bids' => (int) ($va['accepted_jobs'] ?? 0),
            'active_bids' => 0,
            'declined_bids' => 0,
            'withdrawn_bids' => 0,
            'win_rate_pct' => (float) ($va['bidding_win_rate_percentage'] ?? 0),
        ];
        $vaFin = $va['financials'] ?? [];
        $vaLifetime = $vaFin['lifetime_escrow'] ?? [
            'gross_inflow' => (float) ($branchMetrics['gross_inflow'] ?? 0),
            'net_allocated' => (float) ($branchMetrics['net_allocated'] ?? 0),
            'counter_cash_commission_offset' => 0.0,
            'commission_deducted' => (float) ($branchMetrics['commission_deducted'] ?? 0),
            'paid_out' => (float) ($branchMetrics['paid_out'] ?? 0),
            'pending_requested' => (float) ($branchMetrics['pending_requested'] ?? 0),
            'unsettled_balance' => (float) ($branchMetrics['available_to_request'] ?? 0),
            'available_to_request' => (float) ($branchMetrics['available_to_request'] ?? 0),
        ];
        $vaTurnaround = $va['turnaround_sla'] ?? [
            'completed_jobs' => 0,
            'active_jobs' => (int) ($branchMetrics['active_jobs_count'] ?? 0),
            'avg_turnaround_hours' => 0.0,
            'avg_turnaround_days' => 0.0,
            'sla_evaluated_jobs' => 0,
            'sla_on_time_jobs' => 0,
            'sla_compliance_pct' => null,
        ];
        $vaRatings = $va['ratings'] ?? [
            'average_rating' => (float) ($branchMetrics['avg_rating'] ?? 0),
            'total_reviews' => (int) ($branchMetrics['total_reviews'] ?? 0),
            'star_distribution' => ['5' => 0, '4' => 0, '3' => 0, '2' => 0, '1' => 0],
        ];
        $vaArchetypes = !empty($va['archetype_breakdown']) ? $va['archetype_breakdown'] : [
            ['archetype' => 'SPARE_PART_RETAIL', 'label' => 'Spare Parts Retail', 'total_orders' => 0, 'completed_orders' => 0, 'active_orders' => 0, 'revenue' => 0.0, 'share_pct' => 0.0],
            ['archetype' => 'SPARE_PART_WITH_INSTALL', 'label' => 'Parts + Installation', 'total_orders' => 0, 'completed_orders' => 0, 'active_orders' => 0, 'revenue' => 0.0, 'share_pct' => 0.0],
            ['archetype' => 'DIRECT_SERVICE_PACKAGE', 'label' => 'Direct Service Package', 'total_orders' => 0, 'completed_orders' => 0, 'active_orders' => 0, 'revenue' => 0.0, 'share_pct' => 0.0],
            ['archetype' => 'CUSTOM_REPAIR_BID', 'label' => 'Custom Repair Bid', 'total_orders' => 0, 'completed_orders' => 0, 'active_orders' => 0, 'revenue' => 0.0, 'share_pct' => 0.0],
        ];
        $vaRollup = $va['branch_rollup'] ?? [];
        $vaPeriod = (string) ($va['scope']['period'] ?? request('period', 'all'));
        $vaExportHref = '/vendor/analytics/export?shop_id=' . urlencode((string) $selectedShopId) . '&period=' . urlencode($vaPeriod);
    @endphp

    @once
    <script>
    window.meramotVendorOverview = function (initialAnalytics, initialShopId) {
        const safeInitial = (initialAnalytics && typeof initialAnalytics === 'object') ? initialAnalytics : {};
        return {
            analytics: safeInitial,
            shopId: String(initialShopId || 'all'),
            period: (safeInitial.scope && safeInitial.scope.period) ? String(safeInitial.scope.period) : 'all',
            hasPeriodFetch: false,
            chartMetric: 'earning',
            hoveredIndex: null,
            selectedArchetype: null,
            loading: false,
            error: '',
            periods: [
                { key: '7d', label: '7D' },
                { key: '30d', label: '30D' },
                { key: '90d', label: '90D' },
                { key: 'all', label: 'All Time' }
            ],
            metrics: [
                { key: 'earning', label: 'Earnings (৳)', color: '#047857' },
                { key: 'orders', label: 'Orders', color: '#0369a1' },
                { key: 'counter_cash_offset', label: 'Counter-Cash Offset', color: '#b45309' }
            ],
            get exportUrl() {
                return '/vendor/analytics/export?shop_id=' + encodeURIComponent(this.shopId) + '&period=' + encodeURIComponent(this.period);
            },
            async setPeriod(nextPeriod) {
                if (this.loading) return;
                this.loading = true;
                this.error = '';
                try {
                    const url = '/vendor/analytics?shop_id=' + encodeURIComponent(this.shopId) + '&period=' + encodeURIComponent(nextPeriod);
                    const resp = await fetch(url, {
                        method: 'GET',
                        headers: { 'Accept': 'application/json' },
                        credentials: 'same-origin'
                    });
                    const payload = await resp.json();
                    if (!resp.ok || payload.status !== 'success' || !payload.data) {
                        throw new Error((payload && payload.message) ? payload.message : 'Unable to refresh analytics.');
                    }
                    this.analytics = payload.data;
                    this.period = (payload.data.scope && payload.data.scope.period) ? String(payload.data.scope.period) : nextPeriod;
                    this.hasPeriodFetch = true;
                    this.hoveredIndex = null;
                } catch (err) {
                    this.error = (err && err.message) ? err.message : 'Failed to refresh analytics.';
                } finally {
                    this.loading = false;
                }
            },
            formatMoney(val, decimals) {
                const d = typeof decimals === 'number' ? decimals : 2;
                const num = Number(val || 0);
                if (!Number.isFinite(num)) return d === 0 ? '0' : '0.00';
                return num.toLocaleString('en-US', { minimumFractionDigits: d, maximumFractionDigits: d });
            },
            formatNumber(val) {
                const num = Number(val || 0);
                return Number.isFinite(num) ? num.toLocaleString('en-US') : '0';
            },
            get activeMetricMeta() {
                return this.metrics.find(m => m.key === this.chartMetric) || this.metrics[0];
            },
            get chartModel() {
                const pts = (this.analytics && this.analytics.earnings_trend && Array.isArray(this.analytics.earnings_trend.points))
                    ? this.analytics.earnings_trend.points
                    : [];
                const metric = this.chartMetric;
                const svgW = Number(this.analytics?.earnings_trend?.svg_width || 640);
                const svgH = Number(this.analytics?.earnings_trend?.svg_height || 170);
                const padX = 34;
                const padTop = 18;
                const padBottom = 24;
                const plotH = svgH - padTop - padBottom;
                const plotW = svgW - (2 * padX);
                const values = pts.map(p => Number(p && p[metric] !== undefined ? p[metric] : 0));
                const minCeiling = metric === 'orders' ? 4 : 100;
                const maxVal = Math.max(minCeiling, ...values);
                const count = Math.max(1, pts.length);

                const mapped = pts.map((p, idx) => {
                    const rawVal = Number(p && p[metric] !== undefined ? p[metric] : 0);
                    const x = count > 1 ? Math.round((padX + (idx * (plotW / (count - 1)))) * 10) / 10 : Math.round((svgW / 2) * 10) / 10;
                    const y = Math.round((padTop + plotH - ((rawVal / maxVal) * plotH)) * 10) / 10;
                    return {
                        label: String(p?.label || ''),
                        earning: Number(p?.earning || 0),
                        orders: Number(p?.orders || 0),
                        counter_cash_offset: Number(p?.counter_cash_offset || 0),
                        value: rawVal,
                        x: x,
                        y: y
                    };
                });

                const poly = mapped.map(p => p.x + ',' + p.y).join(' ');
                const firstX = mapped.length ? mapped[0].x : padX;
                const lastX = mapped.length ? mapped[mapped.length - 1].x : (svgW - padX);
                const baseY = padTop + plotH;
                const area = mapped.length ? (firstX + ',' + baseY + ' ' + poly + ' ' + lastX + ',' + baseY) : '';

                return { svgW, svgH, points: mapped, polyline: poly, area: area, maxVal: maxVal };
            },
            get activePoint() {
                const pts = this.chartModel.points;
                if (!pts.length || this.hoveredIndex === null || !pts[this.hoveredIndex]) return null;
                return pts[this.hoveredIndex];
            },
            starBarWidth(starKey) {
                const dist = this.analytics?.ratings?.star_distribution || {};
                const counts = ['5', '4', '3', '2', '1'].map(s => Number(dist[s] || 0));
                const total = counts.reduce((a, b) => a + b, 0);
                if (total <= 0) return 0;
                return Math.round((Number(dist[starKey] || 0) / total) * 100);
            },
            archetypeBarClass(code) {
                if (code === 'SPARE_PART_RETAIL') return 'bg-emerald-600';
                if (code === 'SPARE_PART_WITH_INSTALL') return 'bg-teal-600';
                if (code === 'DIRECT_SERVICE_PACKAGE') return 'bg-sky-600';
                return 'bg-amber-600';
            }
        };
    };
    </script>
    @endonce

    <div
        x-show="activeTab === 'overview'"
        x-data="window.meramotVendorOverview(@js($va), @js($selectedShopId))"
        class="space-y-4 sm:space-y-6"
    >
        <!-- R15 Analytics Toolbar -->
        <div class="meramot-card p-3 sm:p-4 shadow-sm flex flex-col sm:flex-row sm:items-center justify-between gap-3">
            <div class="flex flex-wrap items-center gap-2 text-xs min-w-0">
                <span class="rounded bg-[var(--accent-dark)] px-2.5 py-1 text-[10px] font-bold uppercase tracking-wide text-[var(--accent-foreground)]">
                    {{ $activeBranch ? ($activeBranch->display_branch_tag ?: $activeBranch->area) : (count($branches) > 1 ? 'Multi-Branch Rollup (' . count($branches) . ')' : 'Workshop Overview') }}
                </span>
                <span class="text-[11px] font-semibold text-[var(--muted-foreground)]" x-text="'Window: ' + (periods.find(p => p.key === period)?.label || 'All Time')">
                    Window: {{ $vaPeriod === 'all' ? 'All Time' : strtoupper($vaPeriod) }}
                </span>
                <span x-show="loading" x-cloak class="inline-flex items-center gap-1 text-[11px] font-semibold text-[var(--accent-dark)]">
                    <i class="fa-solid fa-spinner fa-spin"></i> Updating...
                </span>
                <span x-show="error" x-cloak class="text-[11px] font-semibold text-rose-700" x-text="error"></span>
            </div>

            <div class="flex flex-wrap items-center justify-between sm:justify-end gap-2">
                <div class="inline-flex rounded-lg border border-[var(--border)] bg-[var(--mint-100)] p-0.5 text-[11px]" role="group" aria-label="Analytics Period Filter">
                    <template x-for="p in periods" :key="p.key">
                        <button
                            type="button"
                            @click="setPeriod(p.key)"
                            :disabled="loading"
                            :aria-pressed="period === p.key"
                            :class="period === p.key ? 'bg-[var(--accent-dark)] text-[var(--accent-foreground)] font-bold shadow-sm' : 'text-[var(--foreground)] hover:bg-[var(--mint-200)] font-semibold'"
                            class="rounded-md px-2.5 py-1 transition whitespace-nowrap"
                            x-text="p.label"
                        ></button>
                    </template>
                </div>

                <a
                    href="{{ $vaExportHref }}"
                    :href="exportUrl"
                    x-data="{ exporting: false }"
                    @click="exporting = true; setTimeout(() => { exporting = false; }, 1800)"
                    class="min-h-[40px] sm:min-h-0 inline-flex items-center gap-1.5 rounded-md border border-[var(--border)] bg-[var(--mint-100)] px-3 py-1.5 text-[11px] font-bold text-[var(--accent-dark)] hover:bg-[var(--mint-200)] transition whitespace-nowrap"
                >
                    <i class="fa-solid" :class="exporting ? 'fa-circle-notch fa-spin' : 'fa-file-csv'"></i>
                    <span x-text="exporting ? 'Exporting...' : 'Export CSV'">Export CSV</span>
                </a>
            </div>
        </div>

        <!-- 4 Summary KPI Cards -->
        <div class="grid grid-cols-2 lg:grid-cols-4 gap-2.5 sm:gap-4 tabular-nums">
            <div class="meramot-card p-3 sm:p-5 min-w-0 shadow-sm">
                <div class="flex items-center justify-between gap-1.5 mb-1">
                    <span class="text-[10px] sm:text-xs text-[var(--muted-foreground)] uppercase font-bold leading-tight">Gross Inflow</span>
                    <span class="flex h-6 w-6 sm:h-8 sm:w-8 shrink-0 items-center justify-center rounded-lg sm:rounded-xl bg-[var(--mint-100)] text-[var(--accent-dark)]"><i class="fa-solid fa-sack-dollar text-[10px] sm:text-xs"></i></span>
                </div>
                <span class="text-lg sm:text-2xl font-bold text-[var(--accent-dark)] whitespace-nowrap">৳{{ number_format($branchMetrics['gross_inflow'] ?? 48500) }}</span>
                <span class="text-[10px] text-[var(--muted-foreground)] block mt-0.5 sm:mt-1 truncate"><i class="fa-solid fa-arrow-trend-up text-[var(--accent-dark)]"></i> {{ $activeBranch ? ($activeBranch->display_branch_tag ?: $activeBranch->area) : 'Across ' . count($branches) . ' branches' }}</span>
            </div>
            <div class="meramot-card p-3 sm:p-5 min-w-0 shadow-sm">
                <div class="flex items-center justify-between gap-1.5 mb-1">
                    <span class="text-[10px] sm:text-xs text-[var(--muted-foreground)] uppercase font-bold leading-tight">Active Repair Jobs</span>
                    <span class="flex h-6 w-6 sm:h-8 sm:w-8 shrink-0 items-center justify-center rounded-lg sm:rounded-xl bg-[var(--mint-100)] text-[var(--accent-dark)]"><i class="fa-solid fa-screwdriver-wrench text-[10px] sm:text-xs"></i></span>
                </div>
                <span class="text-lg sm:text-2xl font-bold text-[var(--foreground)]">{{ $branchMetrics['active_jobs_count'] ?? 8 }}</span>
                <span class="text-[10px] text-[var(--muted-foreground)] block mt-0.5 sm:mt-1 truncate">Bench &amp; rider queue</span>
            </div>
            <div class="meramot-card p-3 sm:p-5 min-w-0 shadow-sm">
                <div class="flex items-center justify-between gap-1.5 mb-1">
                    <span class="text-[10px] sm:text-xs text-[var(--muted-foreground)] uppercase font-bold leading-tight">Active Shop Branches</span>
                    <span class="flex h-6 w-6 sm:h-8 sm:w-8 shrink-0 items-center justify-center rounded-lg sm:rounded-xl bg-[var(--mint-100)] text-[var(--accent-dark)]"><i class="fa-solid fa-code-branch text-[10px] sm:text-xs"></i></span>
                </div>
                <span class="text-lg sm:text-2xl font-bold text-[var(--foreground)]">{{ count($branches) }}</span>
                <span class="text-[10px] text-[var(--accent-dark)] font-semibold block mt-0.5 sm:mt-1 truncate">{{ $vendorProfile->is_branched ? 'Branch Tags Active on Tiles' : 'Single Storefront Mode' }}</span>
            </div>
            <div class="meramot-card p-3 sm:p-5 min-w-0 shadow-sm">
                <div class="flex items-center justify-between gap-1.5 mb-1">
                    <span class="text-[10px] sm:text-xs text-[var(--muted-foreground)] uppercase font-bold leading-tight">Customer Rating</span>
                    <span class="flex h-6 w-6 sm:h-8 sm:w-8 shrink-0 items-center justify-center rounded-lg sm:rounded-xl bg-amber-100 text-amber-700"><i class="fa-solid fa-star text-[10px] sm:text-xs"></i></span>
                </div>
                <span class="text-lg sm:text-2xl font-bold text-amber-500 whitespace-nowrap">★ {{ number_format($branchMetrics['avg_rating'] ?? 4.9, 1) }}</span>
                <span class="text-[10px] text-[var(--muted-foreground)] block mt-0.5 sm:mt-1 truncate">Based on {{ number_format($branchMetrics['total_reviews'] ?? 84) }} reviews</span>
            </div>
        </div>

        <!-- R15 Detailed Performance KPI Cards (Win Rate, Net vs Offsets, Turnaround & SLA, Ratings Distribution) -->
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-2.5 sm:gap-4 text-xs">
            <!-- Bid Win Rate -->
            <div class="meramot-card p-3.5 sm:p-5 min-w-0 shadow-sm space-y-2">
                <div class="flex items-center justify-between gap-2">
                    <span class="text-[10px] sm:text-xs text-[var(--muted-foreground)] uppercase font-bold">Bid Win Rate</span>
                    <span class="flex h-7 w-7 shrink-0 items-center justify-center rounded-lg bg-[var(--mint-100)] text-[var(--accent-dark)]"><i class="fa-solid fa-gavel text-xs"></i></span>
                </div>
                <div class="text-xl sm:text-2xl font-bold text-[var(--accent-dark)] font-mono" x-text="Number(analytics.bidding?.win_rate_pct ?? 0).toFixed(1) + '%'">
                    {{ number_format((float) ($vaBidding['win_rate_pct'] ?? 0), 1) }}%
                </div>
                <p class="text-[11px] font-semibold text-[var(--foreground)]" x-text="formatNumber(analytics.bidding?.accepted_bids ?? 0) + ' / ' + formatNumber(analytics.bidding?.total_bids ?? 0) + ' bids accepted'">
                    {{ $vaBidding['accepted_bids'] ?? 0 }} / {{ $vaBidding['total_bids'] ?? 0 }} bids accepted
                </p>
                <div class="flex flex-wrap gap-1.5 text-[10px] text-[var(--muted-foreground)]">
                    <span class="rounded bg-[var(--mint-100)] px-1.5 py-0.5 border border-[var(--border)]" x-text="'Active: ' + formatNumber(analytics.bidding?.active_bids ?? 0)">Active: {{ $vaBidding['active_bids'] ?? 0 }}</span>
                    <span class="rounded bg-[var(--mint-100)] px-1.5 py-0.5 border border-[var(--border)]" x-text="'Declined: ' + formatNumber(analytics.bidding?.declined_bids ?? 0)">Declined: {{ $vaBidding['declined_bids'] ?? 0 }}</span>
                </div>
            </div>

            <!-- Revenue & Net Earnings vs Counter-Cash Offset -->
            <div class="meramot-card p-3.5 sm:p-5 min-w-0 shadow-sm space-y-2">
                <div class="flex items-center justify-between gap-2">
                    <span class="text-[10px] sm:text-xs text-[var(--muted-foreground)] uppercase font-bold">Period Net After Offsets</span>
                    <span class="flex h-7 w-7 shrink-0 items-center justify-center rounded-lg bg-emerald-100 text-emerald-800"><i class="fa-solid fa-scale-balanced text-xs"></i></span>
                </div>
                <div class="text-xl sm:text-2xl font-bold text-[var(--foreground)] font-mono whitespace-nowrap" x-text="'৳' + formatMoney(analytics.financials?.period_net_earnings_after_offsets ?? 0)">
                    ৳{{ number_format((float) ($vaFin['period_net_earnings_after_offsets'] ?? 0), 2) }}
                </div>
                <div class="space-y-0.5 text-[11px]">
                    <div class="flex justify-between gap-2">
                        <span class="text-[var(--muted-foreground)]">Period Revenue</span>
                        <span class="font-mono font-semibold text-[var(--foreground)]" x-text="'৳' + formatMoney(analytics.financials?.period_revenue ?? 0)">৳{{ number_format((float) ($vaFin['period_revenue'] ?? 0), 2) }}</span>
                    </div>
                    <div class="flex justify-between gap-2">
                        <span class="text-[var(--muted-foreground)]">Counter-Cash Offset</span>
                        <span class="font-mono font-semibold text-amber-700" x-text="'-৳' + formatMoney(analytics.financials?.period_counter_cash_commission_offset ?? 0)">-৳{{ number_format((float) ($vaFin['period_counter_cash_commission_offset'] ?? 0), 2) }}</span>
                    </div>
                </div>
            </div>

            <!-- Turnaround & SLA Compliance -->
            <div class="meramot-card p-3.5 sm:p-5 min-w-0 shadow-sm space-y-2">
                <div class="flex items-center justify-between gap-2">
                    <span class="text-[10px] sm:text-xs text-[var(--muted-foreground)] uppercase font-bold">Turnaround &amp; SLA</span>
                    <span class="flex h-7 w-7 shrink-0 items-center justify-center rounded-lg bg-[var(--mint-100)] text-[var(--accent-dark)]"><i class="fa-solid fa-stopwatch text-xs"></i></span>
                </div>
                <div class="flex items-baseline gap-1.5">
                    <span class="text-xl sm:text-2xl font-bold text-[var(--foreground)] font-mono" x-text="Number(analytics.turnaround_sla?.avg_turnaround_hours ?? 0).toFixed(1) + 'h'">
                        {{ number_format((float) ($vaTurnaround['avg_turnaround_hours'] ?? 0), 1) }}h
                    </span>
                    <span class="text-xs font-mono text-[var(--muted-foreground)]" x-text="'(' + Number(analytics.turnaround_sla?.avg_turnaround_days ?? 0).toFixed(2) + 'd)'">
                        ({{ number_format((float) ($vaTurnaround['avg_turnaround_days'] ?? 0), 2) }}d)
                    </span>
                </div>
                <p class="text-[11px] font-semibold text-[var(--accent-dark)]"
                   x-text="analytics.turnaround_sla?.sla_compliance_pct !== null && analytics.turnaround_sla?.sla_compliance_pct !== undefined
                        ? Number(analytics.turnaround_sla.sla_compliance_pct).toFixed(1) + '% SLA On-Time (' + formatNumber(analytics.turnaround_sla.sla_on_time_jobs) + '/' + formatNumber(analytics.turnaround_sla.sla_evaluated_jobs) + ')'
                        : 'No SLA-tracked jobs in window'">
                    @if(($vaTurnaround['sla_compliance_pct'] ?? null) !== null)
                        {{ number_format((float) $vaTurnaround['sla_compliance_pct'], 1) }}% SLA On-Time ({{ $vaTurnaround['sla_on_time_jobs'] ?? 0 }}/{{ $vaTurnaround['sla_evaluated_jobs'] ?? 0 }})
                    @else
                        No SLA-tracked jobs in window
                    @endif
                </p>
                <div class="flex flex-wrap gap-1.5 text-[10px] text-[var(--muted-foreground)]">
                    <span class="rounded bg-[var(--mint-100)] px-1.5 py-0.5 border border-[var(--border)]" x-text="'Completed: ' + formatNumber(analytics.turnaround_sla?.completed_jobs ?? 0)">Completed: {{ $vaTurnaround['completed_jobs'] ?? 0 }}</span>
                    <span class="rounded bg-[var(--mint-100)] px-1.5 py-0.5 border border-[var(--border)]" x-text="'Active: ' + formatNumber(analytics.turnaround_sla?.active_jobs ?? 0)">Active: {{ $vaTurnaround['active_jobs'] ?? 0 }}</span>
                </div>
            </div>

            <!-- Ratings & 5->1 Star Distribution -->
            <div class="meramot-card p-3.5 sm:p-5 min-w-0 shadow-sm space-y-2">
                <div class="flex items-center justify-between gap-2">
                    <span class="text-[10px] sm:text-xs text-[var(--muted-foreground)] uppercase font-bold">Ratings Breakdown</span>
                    <span class="flex items-center gap-1 font-bold text-amber-600 text-xs">
                        <span>★</span>
                        <span x-text="Number(analytics.ratings?.average_rating ?? 0).toFixed(2)">{{ number_format((float) ($vaRatings['average_rating'] ?? 0), 2) }}</span>
                        <span class="text-[10px] text-[var(--muted-foreground)] font-normal" x-text="'(' + formatNumber(analytics.ratings?.total_reviews ?? 0) + ')'">({{ $vaRatings['total_reviews'] ?? 0 }})</span>
                    </span>
                </div>
                <div class="space-y-1">
                    @foreach(['5', '4', '3', '2', '1'] as $starKey)
                        @php
                            $sDist = $vaRatings['star_distribution'] ?? [];
                            $sCount = (int) ($sDist[$starKey] ?? 0);
                            $sSum = max(1, array_sum(array_map('intval', $sDist)));
                            $sWidth = $sCount > 0 ? round(($sCount / $sSum) * 100) : 0;
                        @endphp
                        <div class="flex items-center gap-2 text-[10px]">
                            <span class="w-5 font-bold text-[var(--foreground)] shrink-0">{{ $starKey }}★</span>
                            <div class="flex-1 h-1.5 rounded-full bg-[var(--mint-100)] overflow-hidden">
                                <div class="h-full rounded-full bg-amber-500 transition-all duration-300" style="width: {{ $sWidth }}%" :style="'width: ' + starBarWidth('{{ $starKey }}') + '%'"></div>
                            </div>
                            <span class="w-6 text-right font-mono text-[var(--muted-foreground)] shrink-0" x-text="formatNumber(analytics.ratings?.star_distribution?.['{{ $starKey }}'] ?? 0)">{{ $sCount }}</span>
                        </div>
                    @endforeach
                </div>
            </div>
        </div>

        <!-- Financial Settlement Strip: Period vs Lifetime Escrow Wallet -->
        <div class="meramot-card p-4 sm:p-5 shadow-sm grid grid-cols-1 lg:grid-cols-2 gap-4 text-xs">
            <div class="rounded-lg border border-[var(--border)] p-3.5 space-y-2" style="background-color: color-mix(in srgb, var(--mint-100) 45%, transparent);">
                <div class="flex items-center justify-between border-b border-[var(--border)] pb-2">
                    <h3 class="font-bold text-[var(--foreground)]">Period Financial Summary</h3>
                    <span class="text-[10px] font-bold uppercase text-[var(--accent-dark)]" x-text="periods.find(p => p.key === period)?.label || 'All Time'">{{ $vaPeriod === 'all' ? 'All Time' : strtoupper($vaPeriod) }}</span>
                </div>
                <div class="grid grid-cols-2 sm:grid-cols-3 gap-2.5">
                    <div>
                        <span class="block text-[10px] text-[var(--muted-foreground)]">Gross Revenue</span>
                        <span class="font-mono font-bold text-[var(--foreground)]" x-text="'৳' + formatMoney(analytics.financials?.period_revenue ?? 0)">৳{{ number_format((float) ($vaFin['period_revenue'] ?? 0), 2) }}</span>
                    </div>
                    <div>
                        <span class="block text-[10px] text-[var(--muted-foreground)]">Counter-Cash Gross</span>
                        <span class="font-mono font-bold text-[var(--foreground)]" x-text="'৳' + formatMoney(analytics.financials?.period_counter_cash_gross ?? 0)">৳{{ number_format((float) ($vaFin['period_counter_cash_gross'] ?? 0), 2) }}</span>
                    </div>
                    <div>
                        <span class="block text-[10px] text-[var(--muted-foreground)]">Counter-Cash Offset</span>
                        <span class="font-mono font-bold text-amber-700" x-text="'-৳' + formatMoney(analytics.financials?.period_counter_cash_commission_offset ?? 0)">-৳{{ number_format((float) ($vaFin['period_counter_cash_commission_offset'] ?? 0), 2) }}</span>
                    </div>
                    <div>
                        <span class="block text-[10px] text-[var(--muted-foreground)]">Refund Clawback</span>
                        <span class="font-mono font-bold text-rose-700" x-text="'-৳' + formatMoney(analytics.financials?.period_refund_clawback ?? 0)">-৳{{ number_format((float) ($vaFin['period_refund_clawback'] ?? 0), 2) }}</span>
                    </div>
                    <div class="col-span-2 sm:col-span-2">
                        <span class="block text-[10px] text-[var(--muted-foreground)]">Net Earnings After Offsets</span>
                        <span class="font-mono font-bold text-[var(--accent-dark)] text-sm" x-text="'৳' + formatMoney(analytics.financials?.period_net_earnings_after_offsets ?? 0)">৳{{ number_format((float) ($vaFin['period_net_earnings_after_offsets'] ?? 0), 2) }}</span>
                    </div>
                </div>
            </div>

            <div class="rounded-lg border border-[var(--border)] p-3.5 space-y-2" style="background-color: color-mix(in srgb, var(--mint-100) 45%, transparent);">
                <div class="flex items-center justify-between border-b border-[var(--border)] pb-2">
                    <h3 class="font-bold text-[var(--foreground)]">Lifetime Escrow Wallet</h3>
                    <button type="button" @click="activeTab = 'payouts'" class="text-[11px] font-bold text-[var(--accent-dark)] hover:underline">Manage Payouts &rarr;</button>
                </div>
                <div class="grid grid-cols-2 sm:grid-cols-3 gap-2.5">
                    <div>
                        <span class="block text-[10px] text-[var(--muted-foreground)]">Net Allocated</span>
                        <span class="font-mono font-bold text-[var(--foreground)]" x-text="'৳' + formatMoney(analytics.financials?.lifetime_escrow?.net_allocated ?? 0)">৳{{ number_format((float) ($vaLifetime['net_allocated'] ?? 0), 2) }}</span>
                    </div>
                    <div>
                        <span class="block text-[10px] text-[var(--muted-foreground)]">Counter-Cash Offset</span>
                        <span class="font-mono font-bold text-amber-700" x-text="'-৳' + formatMoney(analytics.financials?.lifetime_escrow?.counter_cash_commission_offset ?? 0)">-৳{{ number_format((float) ($vaLifetime['counter_cash_commission_offset'] ?? 0), 2) }}</span>
                    </div>
                    <div>
                        <span class="block text-[10px] text-[var(--muted-foreground)]">Paid Out</span>
                        <span class="font-mono font-bold text-[var(--foreground)]" x-text="'৳' + formatMoney(analytics.financials?.lifetime_escrow?.paid_out ?? 0)">৳{{ number_format((float) ($vaLifetime['paid_out'] ?? 0), 2) }}</span>
                    </div>
                    <div>
                        <span class="block text-[10px] text-[var(--muted-foreground)]">Pending Payouts</span>
                        <span class="font-mono font-bold text-[var(--foreground)]" x-text="'৳' + formatMoney(analytics.financials?.lifetime_escrow?.pending_requested ?? 0)">৳{{ number_format((float) ($vaLifetime['pending_requested'] ?? 0), 2) }}</span>
                    </div>
                    <div>
                        <span class="block text-[10px] text-[var(--muted-foreground)]">Unsettled Balance</span>
                        <span class="font-mono font-bold text-[var(--foreground)]" x-text="'৳' + formatMoney(analytics.financials?.lifetime_escrow?.unsettled_balance ?? 0)">৳{{ number_format((float) ($vaLifetime['unsettled_balance'] ?? 0), 2) }}</span>
                    </div>
                    <div>
                        <span class="block text-[10px] text-[var(--muted-foreground)]">Available to Request</span>
                        <span class="font-mono font-bold text-emerald-700 text-sm" x-text="'৳' + formatMoney(analytics.financials?.lifetime_escrow?.available_to_request ?? 0)">৳{{ number_format((float) ($vaLifetime['available_to_request'] ?? 0), 2) }}</span>
                    </div>
                </div>
            </div>
        </div>

        <!-- Interactive Charts Grid: Revenue/Orders/Offset Trend + 4-Archetype Breakdown -->
        <div class="grid grid-cols-1 lg:grid-cols-12 gap-4 sm:gap-5">
            <!-- Interactive Chronological Workshop Trend Chart -->
            <div class="meramot-card p-4 sm:p-6 shadow-sm space-y-4 lg:col-span-7">
                <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 border-b border-[var(--border)] pb-3">
                    <div class="space-y-1">
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="rounded bg-[var(--accent-dark)] px-2.5 py-0.5 text-[10px] font-bold uppercase tracking-wide text-[var(--accent-foreground)]">
                                Workshop Base Rate: {{ $vaFeePct }}%
                            </span>
                            <span
                                class="rounded px-2.5 py-0.5 text-[10px] font-bold border"
                                :class="(analytics.earnings_trend?.direction === 'UP') ? 'bg-emerald-100 text-emerald-900 border-emerald-300' : ((analytics.earnings_trend?.direction === 'DOWN') ? 'bg-rose-100 text-rose-900 border-rose-300' : 'bg-[var(--mint-100)] text-[var(--accent-dark)] border-[var(--border)]')"
                                x-text="(analytics.earnings_trend?.trend_label || 'Steady ●') + ' (' + ((Number(analytics.earnings_trend?.rate_delta_pct || 0) > 0 ? '+' : '') + Number(analytics.earnings_trend?.rate_delta_pct || 0) + '%') + ')'"
                            >
                                {{ $vaTrend['trend_label'] ?? 'Steady ●' }} ({{ $vaDelta > 0 ? '+' : '' }}{{ $vaDelta }}%)
                            </span>
                        </div>
                        <h2 class="text-sm sm:text-base font-bold text-[var(--foreground)]">Workshop Revenue Growth &amp; Performance Analytics</h2>
                    </div>

                    <div class="grid grid-cols-3 gap-1.5 text-xs shrink-0">
                        <div class="rounded-lg border border-[var(--border)] px-2.5 py-1.5 text-center" style="background-color: color-mix(in srgb, var(--mint-100) 55%, transparent);">
                            <span class="block text-[9px] font-bold uppercase text-[var(--muted-foreground)]">Earnings</span>
                            <span class="font-mono font-bold text-[var(--accent-dark)]" x-text="'৳' + formatMoney(analytics.earnings_trend?.total_earning ?? 0, 0)">৳{{ number_format($vaTrend['total_earning'] ?? 0, 0) }}</span>
                        </div>
                        <div class="rounded-lg border border-[var(--border)] px-2.5 py-1.5 text-center" style="background-color: color-mix(in srgb, var(--mint-100) 55%, transparent);">
                            <span class="block text-[9px] font-bold uppercase text-[var(--muted-foreground)]">Orders</span>
                            <span class="font-mono font-bold text-[var(--foreground)]" x-text="formatNumber(analytics.earnings_trend?.total_orders ?? 0)">{{ $vaTrend['total_orders'] ?? 0 }}</span>
                        </div>
                        <div class="rounded-lg border border-[var(--border)] px-2.5 py-1.5 text-center" style="background-color: color-mix(in srgb, var(--mint-100) 55%, transparent);">
                            <span class="block text-[9px] font-bold uppercase text-[var(--muted-foreground)]">Cash Offset</span>
                            <span class="font-mono font-bold text-amber-700" x-text="'৳' + formatMoney(analytics.earnings_trend?.total_counter_cash_offset ?? 0, 0)">৳{{ number_format($vaTrend['total_counter_cash_offset'] ?? 0, 0) }}</span>
                        </div>
                    </div>
                </div>

                <!-- Metric Switcher & Point Inspector -->
                <div class="flex flex-wrap items-center justify-between gap-2 text-[11px]">
                    <div class="inline-flex rounded-lg border border-[var(--border)] bg-[var(--mint-100)] p-0.5" role="group" aria-label="Trend Chart Metric">
                        <template x-for="m in metrics" :key="m.key">
                            <button
                                type="button"
                                @click="chartMetric = m.key; hoveredIndex = null"
                                :class="chartMetric === m.key ? 'bg-[var(--accent-dark)] text-[var(--accent-foreground)] font-bold shadow-sm' : 'text-[var(--foreground)] hover:bg-[var(--mint-200)] font-semibold'"
                                class="rounded-md px-2.5 py-1 transition whitespace-nowrap"
                                x-text="m.label"
                            ></button>
                        </template>
                    </div>
                    <div class="text-[11px] font-mono text-[var(--muted-foreground)] min-h-[1.25rem]">
                        <template x-if="activePoint">
                            <span class="inline-flex flex-wrap items-center gap-2 rounded border border-[var(--border)] bg-[var(--mint-100)] px-2.5 py-0.5 text-[var(--foreground)] font-semibold">
                                <strong x-text="activePoint.label"></strong>
                                <span x-text="'৳' + formatMoney(activePoint.earning)"></span>
                                <span>&bull;</span>
                                <span x-text="formatNumber(activePoint.orders) + ' orders'"></span>
                                <span>&bull;</span>
                                <span class="text-amber-700" x-text="'Offset ৳' + formatMoney(activePoint.counter_cash_offset)"></span>
                            </span>
                        </template>
                        <template x-if="!activePoint">
                            <span>Tap or hover any point to inspect values</span>
                        </template>
                    </div>
                </div>

                <div class="rounded-lg border border-[var(--border)] p-3" style="background-color: color-mix(in srgb, var(--mint-100) 35%, transparent);">
                    <svg
                        viewBox="0 0 {{ $vaTrend['svg_width'] ?? 640 }} {{ $vaTrend['svg_height'] ?? 170 }}"
                        :viewBox="'0 0 ' + chartModel.svgW + ' ' + chartModel.svgH"
                        class="w-full h-36 sm:h-44 overflow-visible"
                        role="img"
                        aria-label="Vendor Earnings Trend Chart"
                    >
                        <defs>
                            <linearGradient id="meramotVendorGrad" x1="0" y1="0" x2="0" y2="1">
                                <stop offset="0%" stop-color="#047857" :stop-color="activeMetricMeta.color" stop-opacity="0.28"/>
                                <stop offset="100%" stop-color="#047857" :stop-color="activeMetricMeta.color" stop-opacity="0.02"/>
                            </linearGradient>
                        </defs>
                        @foreach([18, 60, 102, 146] as $gy)
                            <line x1="30" y1="{{ $gy }}" x2="610" y2="{{ $gy }}" stroke="currentColor" stroke-opacity="0.12" stroke-dasharray="4 4"/>
                        @endforeach
                        @if(!empty($vaTrend['area_earning']))
                            <polygon points="{{ $vaTrend['area_earning'] }}" :points="chartModel.area" fill="url(#meramotVendorGrad)"/>
                        @else
                            <polygon points="" :points="chartModel.area" fill="url(#meramotVendorGrad)"/>
                        @endif
                        @if(!empty($vaTrend['polyline_earning']))
                            <polyline fill="none" stroke="#047857" :stroke="activeMetricMeta.color" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" points="{{ $vaTrend['polyline_earning'] }}" :points="chartModel.polyline"/>
                        @else
                            <polyline fill="none" stroke="#047857" :stroke="activeMetricMeta.color" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" points="" :points="chartModel.polyline"/>
                        @endif
                        @php $ssrTrendPoints = $vaTrend['points'] ?? []; @endphp
                        @for($pIdx = 0; $pIdx < 12; $pIdx++)
                            @php $ssrPt = $ssrTrendPoints[$pIdx] ?? null; @endphp
                            <g x-show="Boolean(chartModel.points[{{ $pIdx }}])" @if(!$ssrPt) x-cloak @endif>
                                <circle
                                    cx="{{ $ssrPt['x'] ?? 0 }}"
                                    cy="{{ $ssrPt['y'] ?? 0 }}"
                                    :cx="chartModel.points[{{ $pIdx }}]?.x ?? 0"
                                    :cy="chartModel.points[{{ $pIdx }}]?.y ?? 0"
                                    :r="hoveredIndex === {{ $pIdx }} ? 6.5 : 4.5"
                                    r="4.5"
                                    fill="#047857"
                                    :fill="activeMetricMeta.color"
                                    stroke="#ffffff"
                                    stroke-width="1.5"
                                ></circle>
                                <circle
                                    cx="{{ $ssrPt['x'] ?? 0 }}"
                                    cy="{{ $ssrPt['y'] ?? 0 }}"
                                    :cx="chartModel.points[{{ $pIdx }}]?.x ?? 0"
                                    :cy="chartModel.points[{{ $pIdx }}]?.y ?? 0"
                                    r="14"
                                    fill="transparent"
                                    class="cursor-pointer"
                                    tabindex="0"
                                    @mouseenter="hoveredIndex = {{ $pIdx }}"
                                    @focus="hoveredIndex = {{ $pIdx }}"
                                    @click="hoveredIndex = (hoveredIndex === {{ $pIdx }} ? null : {{ $pIdx }})"
                                >
                                    <title>{{ $ssrPt ? ($ssrPt['label'] . ': ৳' . number_format($ssrPt['earning'], 2) . ' (' . $ssrPt['orders'] . ' orders)') : '' }}</title>
                                </circle>
                                <text
                                    x="{{ $ssrPt['x'] ?? 0 }}"
                                    :x="chartModel.points[{{ $pIdx }}]?.x ?? 0"
                                    y="164"
                                    text-anchor="middle"
                                    fill="currentColor"
                                    opacity="0.72"
                                    font-size="10"
                                    font-weight="700"
                                    x-text="chartModel.points[{{ $pIdx }}]?.label ?? ''"
                                >{{ $ssrPt['label'] ?? '' }}</text>
                            </g>
                        @endfor
                    </svg>
                </div>
            </div>

            <!-- 4-Archetype Breakdown Interactive Chart -->
            <div class="meramot-card p-4 sm:p-6 shadow-sm space-y-3.5 lg:col-span-5 text-xs">
                <div class="flex items-center justify-between border-b border-[var(--border)] pb-3">
                    <div>
                        <h3 class="text-sm sm:text-base font-bold text-[var(--foreground)]">Order Archetype Mix</h3>
                        <p class="text-[11px] text-[var(--muted-foreground)]">Orders and revenue across all 4 fulfillment workflows.</p>
                    </div>
                    <span class="rounded bg-[var(--mint-100)] border border-[var(--border)] px-2.5 py-0.5 text-[10px] font-bold text-[var(--accent-dark)]">4 Workflows</span>
                </div>

                <div class="space-y-3">
                    @foreach($vaArchetypes as $archIdx => $arch)
                        @php
                            $archCode = (string) ($arch['archetype'] ?? 'CUSTOM_REPAIR_BID');
                            $archShare = (float) ($arch['share_pct'] ?? 0);
                            $archBarColor = match ($archCode) {
                                'SPARE_PART_RETAIL' => 'bg-emerald-600',
                                'SPARE_PART_WITH_INSTALL' => 'bg-teal-600',
                                'DIRECT_SERVICE_PACKAGE' => 'bg-sky-600',
                                default => 'bg-amber-600',
                            };
                        @endphp
                        <div
                            @click="selectedArchetype = (selectedArchetype === '{{ $archCode }}' ? null : '{{ $archCode }}')"
                            :class="selectedArchetype === '{{ $archCode }}' ? 'border-[var(--accent-dark)]' : 'border-[var(--border)]'"
                            :style="selectedArchetype === '{{ $archCode }}' ? 'background-color: color-mix(in srgb, var(--mint-100) 75%, transparent);' : 'background-color: color-mix(in srgb, var(--mint-100) 35%, transparent);'"
                            class="rounded-lg border p-2.5 space-y-1.5 cursor-pointer transition"
                        >
                            <div class="flex items-center justify-between gap-2">
                                <span class="font-bold text-[var(--foreground)]">{{ $arch['label'] }}</span>
                                <span class="font-mono font-bold text-[var(--accent-dark)]" x-text="Number(analytics.archetype_breakdown?.[{{ $archIdx }}]?.share_pct ?? 0).toFixed(1) + '%'">
                                    {{ number_format($archShare, 1) }}%
                                </span>
                            </div>
                            <div class="h-2 w-full rounded-full bg-[var(--card)] overflow-hidden border" style="border-color: color-mix(in srgb, var(--border) 50%, transparent);">
                                <div
                                    class="h-full rounded-full transition-all duration-300 {{ $archBarColor }}"
                                    style="width: {{ max(0, min(100, $archShare)) }}%"
                                    :style="'width: ' + Math.max(0, Math.min(100, Number(analytics.archetype_breakdown?.[{{ $archIdx }}]?.share_pct ?? 0))) + '%'"
                                ></div>
                            </div>
                            <div class="flex flex-wrap items-center justify-between gap-2 text-[10px] text-[var(--muted-foreground)]">
                                <span x-text="formatNumber(analytics.archetype_breakdown?.[{{ $archIdx }}]?.total_orders ?? 0) + ' orders (' + formatNumber(analytics.archetype_breakdown?.[{{ $archIdx }}]?.completed_orders ?? 0) + ' done, ' + formatNumber(analytics.archetype_breakdown?.[{{ $archIdx }}]?.active_orders ?? 0) + ' active)'">
                                    {{ $arch['total_orders'] ?? 0 }} orders ({{ $arch['completed_orders'] ?? 0 }} done, {{ $arch['active_orders'] ?? 0 }} active)
                                </span>
                                <span class="font-mono font-bold text-[var(--foreground)]" x-text="'৳' + formatMoney(analytics.archetype_breakdown?.[{{ $archIdx }}]?.revenue ?? 0)">
                                    ৳{{ number_format((float) ($arch['revenue'] ?? 0), 2) }}
                                </span>
                            </div>
                        </div>
                    @endforeach
                </div>
            </div>
        </div>

        <!-- Multi-Branch Rollup Comparison Table & Mobile Cards -->
        <div class="meramot-card p-4 sm:p-6 shadow-sm space-y-3 text-xs">
            <div class="flex flex-wrap items-center justify-between gap-2 border-b border-[var(--border)] pb-2.5">
                <div>
                    <h3 class="text-sm sm:text-base font-bold text-[var(--foreground)]">Multi-Branch Performance Rollup</h3>
                    <p class="text-[11px] text-[var(--muted-foreground)]">Compare bids, orders, revenue, counter-cash offsets, turnaround, and ratings across branches.</p>
                </div>
                <span class="rounded bg-[var(--mint-100)] border border-[var(--border)] px-2.5 py-0.5 text-[10px] font-bold text-[var(--accent-dark)]" x-text="formatNumber((analytics.branch_rollup || []).length) + ' Branch(es)'">
                    {{ count($vaRollup) }} Branch(es)
                </span>
            </div>

            <!-- Desktop / Tablet Horizontal Table -->
            <div class="hidden md:block overflow-x-auto">
                <table class="w-full text-left border-collapse">
                    <thead>
                        <tr class="border-b border-[var(--border)] text-[10px] font-bold uppercase text-[var(--muted-foreground)]">
                            <th class="py-2 pr-3">Branch</th>
                            <th class="py-2 px-2 text-right whitespace-nowrap">Bids (Win %)</th>
                            <th class="py-2 px-2 text-right whitespace-nowrap">Orders</th>
                            <th class="py-2 px-2 text-right whitespace-nowrap">Gross Rev</th>
                            <th class="py-2 px-2 text-right whitespace-nowrap">Cash Offset</th>
                            <th class="py-2 px-2 text-right whitespace-nowrap">Unsettled</th>
                            <th class="py-2 px-2 text-right whitespace-nowrap">Turnaround</th>
                            <th class="py-2 px-2 text-right whitespace-nowrap">Rating</th>
                            <th class="py-2 pl-2 text-right whitespace-nowrap">Scope</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-[var(--border)]">
                        @forelse($vaRollup as $bIdx => $bRow)
                            <tr class="hover:bg-[var(--mint-100)] transition">
                                <td class="py-2.5 pr-3">
                                    <div class="font-bold text-[var(--foreground)]">{{ $bRow['branch_tag'] ?: $bRow['name'] }}</div>
                                    <div class="text-[10px] text-[var(--muted-foreground)]">{{ $bRow['area'] ? $bRow['area'] . ', ' : '' }}{{ $bRow['city'] }}</div>
                                </td>
                                <td class="py-2.5 px-2 text-right font-mono whitespace-nowrap" x-text="formatNumber(analytics.branch_rollup?.[{{ $bIdx }}]?.accepted_bids ?? 0) + '/' + formatNumber(analytics.branch_rollup?.[{{ $bIdx }}]?.total_bids ?? 0) + ' (' + Number(analytics.branch_rollup?.[{{ $bIdx }}]?.win_rate_pct ?? 0).toFixed(1) + '%)'">
                                    {{ $bRow['accepted_bids'] }}/{{ $bRow['total_bids'] }} ({{ number_format((float) $bRow['win_rate_pct'], 1) }}%)
                                </td>
                                <td class="py-2.5 px-2 text-right font-mono whitespace-nowrap" x-text="formatNumber(analytics.branch_rollup?.[{{ $bIdx }}]?.completed_orders ?? 0) + '/' + formatNumber(analytics.branch_rollup?.[{{ $bIdx }}]?.total_orders ?? 0)">
                                    {{ $bRow['completed_orders'] }}/{{ $bRow['total_orders'] }}
                                </td>
                                <td class="py-2.5 px-2 text-right font-mono font-semibold text-[var(--foreground)] whitespace-nowrap" x-text="'৳' + formatMoney(analytics.branch_rollup?.[{{ $bIdx }}]?.gross_revenue ?? 0)">
                                    ৳{{ number_format((float) $bRow['gross_revenue'], 2) }}
                                </td>
                                <td class="py-2.5 px-2 text-right font-mono text-amber-700 whitespace-nowrap" x-text="'-৳' + formatMoney(analytics.branch_rollup?.[{{ $bIdx }}]?.counter_cash_commission_offset ?? 0)">
                                    -৳{{ number_format((float) $bRow['counter_cash_commission_offset'], 2) }}
                                </td>
                                <td class="py-2.5 px-2 text-right font-mono font-bold text-[var(--accent-dark)] whitespace-nowrap" x-text="'৳' + formatMoney(analytics.branch_rollup?.[{{ $bIdx }}]?.unsettled_balance ?? 0)">
                                    ৳{{ number_format((float) $bRow['unsettled_balance'], 2) }}
                                </td>
                                <td class="py-2.5 px-2 text-right font-mono whitespace-nowrap" x-text="Number(analytics.branch_rollup?.[{{ $bIdx }}]?.avg_turnaround_hours ?? 0).toFixed(1) + 'h'">
                                    {{ number_format((float) $bRow['avg_turnaround_hours'], 1) }}h
                                </td>
                                <td class="py-2.5 px-2 text-right font-mono whitespace-nowrap" x-text="'★ ' + Number(analytics.branch_rollup?.[{{ $bIdx }}]?.avg_rating ?? 0).toFixed(2) + ' (' + formatNumber(analytics.branch_rollup?.[{{ $bIdx }}]?.review_count ?? 0) + ')'">
                                    ★ {{ number_format((float) $bRow['avg_rating'], 2) }} ({{ $bRow['review_count'] }})
                                </td>
                                <td class="py-2.5 pl-2 text-right whitespace-nowrap">
                                    <a href="/vendor/dashboard?shop_id={{ $bRow['shop_id'] }}" class="inline-flex items-center rounded border border-[var(--border)] bg-[var(--mint-100)] px-2.5 py-1 text-[10px] font-bold text-[var(--accent-dark)] hover:bg-[var(--mint-200)] transition">
                                        Open Branch
                                    </a>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="9" class="py-5 text-center text-[var(--muted-foreground)]">No branch data available.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            <!-- Mobile Stacked Cards (390px zero horizontal overflow) -->
            <div class="md:hidden space-y-2.5">
                @forelse($vaRollup as $bIdx => $bRow)
                    <div class="rounded-lg border border-[var(--border)] p-3 space-y-2" style="background-color: color-mix(in srgb, var(--mint-100) 40%, transparent);">
                        <div class="flex items-center justify-between gap-2">
                            <div class="min-w-0">
                                <div class="font-bold text-[var(--foreground)] truncate">{{ $bRow['branch_tag'] ?: $bRow['name'] }}</div>
                                <div class="text-[10px] text-[var(--muted-foreground)]">{{ $bRow['area'] ? $bRow['area'] . ', ' : '' }}{{ $bRow['city'] }}</div>
                            </div>
                            <a href="/vendor/dashboard?shop_id={{ $bRow['shop_id'] }}" class="shrink-0 rounded border border-[var(--border)] bg-[var(--card)] px-2.5 py-1 text-[10px] font-bold text-[var(--accent-dark)]">
                                Open
                            </a>
                        </div>
                        <div class="grid grid-cols-2 gap-2 text-[11px]">
                            <div>
                                <span class="block text-[10px] text-[var(--muted-foreground)]">Bids (Win %)</span>
                                <span class="font-mono font-semibold" x-text="formatNumber(analytics.branch_rollup?.[{{ $bIdx }}]?.accepted_bids ?? 0) + '/' + formatNumber(analytics.branch_rollup?.[{{ $bIdx }}]?.total_bids ?? 0) + ' (' + Number(analytics.branch_rollup?.[{{ $bIdx }}]?.win_rate_pct ?? 0).toFixed(1) + '%)'">
                                    {{ $bRow['accepted_bids'] }}/{{ $bRow['total_bids'] }} ({{ number_format((float) $bRow['win_rate_pct'], 1) }}%)
                                </span>
                            </div>
                            <div>
                                <span class="block text-[10px] text-[var(--muted-foreground)]">Gross Revenue</span>
                                <span class="font-mono font-semibold" x-text="'৳' + formatMoney(analytics.branch_rollup?.[{{ $bIdx }}]?.gross_revenue ?? 0)">৳{{ number_format((float) $bRow['gross_revenue'], 2) }}</span>
                            </div>
                            <div>
                                <span class="block text-[10px] text-[var(--muted-foreground)]">Cash Offset</span>
                                <span class="font-mono font-semibold text-amber-700" x-text="'-৳' + formatMoney(analytics.branch_rollup?.[{{ $bIdx }}]?.counter_cash_commission_offset ?? 0)">-৳{{ number_format((float) $bRow['counter_cash_commission_offset'], 2) }}</span>
                            </div>
                            <div>
                                <span class="block text-[10px] text-[var(--muted-foreground)]">Unsettled</span>
                                <span class="font-mono font-bold text-[var(--accent-dark)]" x-text="'৳' + formatMoney(analytics.branch_rollup?.[{{ $bIdx }}]?.unsettled_balance ?? 0)">৳{{ number_format((float) $bRow['unsettled_balance'], 2) }}</span>
                            </div>
                            <div>
                                <span class="block text-[10px] text-[var(--muted-foreground)]">Turnaround</span>
                                <span class="font-mono" x-text="Number(analytics.branch_rollup?.[{{ $bIdx }}]?.avg_turnaround_hours ?? 0).toFixed(1) + 'h'">{{ number_format((float) $bRow['avg_turnaround_hours'], 1) }}h</span>
                            </div>
                            <div>
                                <span class="block text-[10px] text-[var(--muted-foreground)]">Rating</span>
                                <span class="font-mono" x-text="'★ ' + Number(analytics.branch_rollup?.[{{ $bIdx }}]?.avg_rating ?? 0).toFixed(2) + ' (' + formatNumber(analytics.branch_rollup?.[{{ $bIdx }}]?.review_count ?? 0) + ')'">★ {{ number_format((float) $bRow['avg_rating'], 2) }} ({{ $bRow['review_count'] }})</span>
                            </div>
                        </div>
                    </div>
                @empty
                    <p class="text-center text-[var(--muted-foreground)] py-3">No branch data available.</p>
                @endforelse
            </div>
        </div>

        <!-- 2x2 Demand & Rating Matrix (Services & Spare Parts Improvement Insights) -->
        <div class="grid grid-cols-1 lg:grid-cols-2 gap-4 sm:gap-5 text-xs">
            <!-- Services: Most vs Least Demanding (Sales) -->
            <div class="meramot-card p-4 sm:p-5 shadow-sm space-y-3">
                <div class="flex items-center justify-between border-b border-[var(--border)] pb-2.5">
                    <div>
                        <h3 class="font-bold text-sm text-[var(--foreground)]">Services Demand (Sales Volume)</h3>
                        <p class="text-[11px] text-[var(--muted-foreground)]">Spot top-booked repairs and underperforming services to revise or upgrade.</p>
                    </div>
                    <span class="rounded bg-[var(--mint-100)] px-2.5 py-0.5 text-[10px] font-bold text-[var(--accent-dark)]" x-text="formatNumber(analytics.services?.total_count ?? 0) + ' Active'">{{ $vaSvc['total_count'] ?? 0 }} Active</span>
                </div>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <div class="rounded-xl border border-emerald-200 bg-emerald-50/50 dark:bg-emerald-950/20 p-3 space-y-2">
                        <p class="text-[10px] font-semibold uppercase tracking-wider text-emerald-800 dark:text-emerald-300">▲ Most Demanding</p>
                        <div x-show="!hasPeriodFetch" class="space-y-2">
                            @forelse($vaSvc['most_demanding'] ?? [] as $row)
                                <div class="border-b border-emerald-200/60 last:border-0 pb-1.5 last:pb-0">
                                    <div class="font-bold text-[var(--foreground)] leading-snug">{{ $row['name'] }}</div>
                                    <div class="text-[10px] text-[var(--muted-foreground)] flex justify-between mt-0.5">
                                        <span class="font-bold text-emerald-700">{{ $row['sales_count'] }} orders</span>
                                        <span class="font-mono">৳{{ number_format($row['price'], 0) }}</span>
                                    </div>
                                </div>
                            @empty
                                <p class="text-[11px] text-[var(--muted-foreground)]">No service listings yet.</p>
                            @endforelse
                        </div>
                        <div x-show="hasPeriodFetch" x-cloak class="space-y-2">
                            <template x-for="(row, rIdx) in (analytics.services?.most_demanding || [])" :key="'smd-' + rIdx">
                                <div class="border-b border-emerald-200/60 last:border-0 pb-1.5 last:pb-0">
                                    <div class="font-bold text-[var(--foreground)] leading-snug" x-text="row.name"></div>
                                    <div class="text-[10px] text-[var(--muted-foreground)] flex justify-between mt-0.5">
                                        <span class="font-bold text-emerald-700" x-text="formatNumber(row.sales_count) + ' orders'"></span>
                                        <span class="font-mono" x-text="'৳' + formatMoney(row.price, 0)"></span>
                                    </div>
                                </div>
                            </template>
                            <p x-show="!(analytics.services?.most_demanding || []).length" class="text-[11px] text-[var(--muted-foreground)]">No service listings yet.</p>
                        </div>
                    </div>
                    <div class="rounded-xl border border-amber-200 bg-amber-50/50 dark:bg-amber-950/20 p-3 space-y-2">
                        <p class="text-[10px] font-semibold uppercase tracking-wider text-amber-800 dark:text-amber-300">▼ Least Demanding (Upgrade/Reprice)</p>
                        <div x-show="!hasPeriodFetch" class="space-y-2">
                            @forelse($vaSvc['least_demanding'] ?? [] as $row)
                                <div class="border-b border-amber-200/60 last:border-0 pb-1.5 last:pb-0">
                                    <div class="font-bold text-[var(--foreground)] leading-snug">{{ $row['name'] }}</div>
                                    <div class="text-[10px] text-[var(--muted-foreground)] flex justify-between mt-0.5">
                                        <span class="font-bold text-amber-700">{{ $row['sales_count'] }} orders</span>
                                        <span class="font-mono">৳{{ number_format($row['price'], 0) }}</span>
                                    </div>
                                </div>
                            @empty
                                <p class="text-[11px] text-[var(--muted-foreground)]">No service listings yet.</p>
                            @endforelse
                        </div>
                        <div x-show="hasPeriodFetch" x-cloak class="space-y-2">
                            <template x-for="(row, rIdx) in (analytics.services?.least_demanding || [])" :key="'sld-' + rIdx">
                                <div class="border-b border-amber-200/60 last:border-0 pb-1.5 last:pb-0">
                                    <div class="font-bold text-[var(--foreground)] leading-snug" x-text="row.name"></div>
                                    <div class="text-[10px] text-[var(--muted-foreground)] flex justify-between mt-0.5">
                                        <span class="font-bold text-amber-700" x-text="formatNumber(row.sales_count) + ' orders'"></span>
                                        <span class="font-mono" x-text="'৳' + formatMoney(row.price, 0)"></span>
                                    </div>
                                </div>
                            </template>
                            <p x-show="!(analytics.services?.least_demanding || []).length" class="text-[11px] text-[var(--muted-foreground)]">No service listings yet.</p>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Services: Most vs Least Popular (Ratings) -->
            <div class="meramot-card p-4 sm:p-5 shadow-sm space-y-3">
                <div class="flex items-center justify-between border-b border-[var(--border)] pb-2.5">
                    <div>
                        <h3 class="font-bold text-sm text-[var(--foreground)]">Services Popularity (Customer Ratings)</h3>
                        <p class="text-[11px] text-[var(--muted-foreground)]">Identify highest-rated repairs vs lower-rated offerings that need QA upgrades.</p>
                    </div>
                    <span class="rounded bg-amber-100 px-2.5 py-0.5 text-[10px] font-bold text-amber-800">★ Quality Score</span>
                </div>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <div class="rounded-xl border border-emerald-200 bg-emerald-50/50 dark:bg-emerald-950/20 p-3 space-y-2">
                        <p class="text-[10px] font-semibold uppercase tracking-wider text-emerald-800 dark:text-emerald-300">★ Most Popular (Top Rated)</p>
                        <div x-show="!hasPeriodFetch" class="space-y-2">
                            @forelse($vaSvc['most_popular'] ?? [] as $row)
                                <div class="border-b border-emerald-200/60 last:border-0 pb-1.5 last:pb-0">
                                    <div class="font-bold text-[var(--foreground)] leading-snug">{{ $row['name'] }}</div>
                                    <div class="text-[10px] text-[var(--muted-foreground)] flex justify-between mt-0.5">
                                        <span class="font-bold text-amber-600">{{ $row['avg_rating'] !== null ? '★ ' . number_format($row['avg_rating'], 1) : 'No ratings' }}</span>
                                        <span>{{ $row['review_count'] }} reviews</span>
                                    </div>
                                </div>
                            @empty
                                <p class="text-[11px] text-[var(--muted-foreground)]">No service reviews matched yet.</p>
                            @endforelse
                        </div>
                        <div x-show="hasPeriodFetch" x-cloak class="space-y-2">
                            <template x-for="(row, rIdx) in (analytics.services?.most_popular || [])" :key="'smp-' + rIdx">
                                <div class="border-b border-emerald-200/60 last:border-0 pb-1.5 last:pb-0">
                                    <div class="font-bold text-[var(--foreground)] leading-snug" x-text="row.name"></div>
                                    <div class="text-[10px] text-[var(--muted-foreground)] flex justify-between mt-0.5">
                                        <span class="font-bold text-amber-600" x-text="row.avg_rating !== null ? '★ ' + Number(row.avg_rating).toFixed(1) : 'No ratings'"></span>
                                        <span x-text="formatNumber(row.review_count) + ' reviews'"></span>
                                    </div>
                                </div>
                            </template>
                            <p x-show="!(analytics.services?.most_popular || []).length" class="text-[11px] text-[var(--muted-foreground)]">No service reviews matched yet.</p>
                        </div>
                    </div>
                    <div class="rounded-xl border border-rose-200 bg-rose-50/50 dark:bg-rose-950/20 p-3 space-y-2">
                        <p class="text-[10px] font-semibold uppercase tracking-wider text-rose-800 dark:text-rose-300">▼ Least Popular (Needs Improvement)</p>
                        <div x-show="!hasPeriodFetch" class="space-y-2">
                            @forelse($vaSvc['least_popular'] ?? [] as $row)
                                <div class="border-b border-rose-200/60 last:border-0 pb-1.5 last:pb-0">
                                    <div class="font-bold text-[var(--foreground)] leading-snug">{{ $row['name'] }}</div>
                                    <div class="text-[10px] text-[var(--muted-foreground)] flex justify-between mt-0.5">
                                        <span class="font-bold text-rose-700">{{ $row['avg_rating'] !== null ? '★ ' . number_format($row['avg_rating'], 1) : 'Unrated' }}</span>
                                        <span>{{ $row['review_count'] }} reviews</span>
                                    </div>
                                </div>
                            @empty
                                <p class="text-[11px] text-[var(--muted-foreground)]">No service reviews matched yet.</p>
                            @endforelse
                        </div>
                        <div x-show="hasPeriodFetch" x-cloak class="space-y-2">
                            <template x-for="(row, rIdx) in (analytics.services?.least_popular || [])" :key="'slp-' + rIdx">
                                <div class="border-b border-rose-200/60 last:border-0 pb-1.5 last:pb-0">
                                    <div class="font-bold text-[var(--foreground)] leading-snug" x-text="row.name"></div>
                                    <div class="text-[10px] text-[var(--muted-foreground)] flex justify-between mt-0.5">
                                        <span class="font-bold text-rose-700" x-text="row.avg_rating !== null ? '★ ' + Number(row.avg_rating).toFixed(1) : 'Unrated'"></span>
                                        <span x-text="formatNumber(row.review_count) + ' reviews'"></span>
                                    </div>
                                </div>
                            </template>
                            <p x-show="!(analytics.services?.least_popular || []).length" class="text-[11px] text-[var(--muted-foreground)]">No service reviews matched yet.</p>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Spare Parts: Most vs Least Demanding (Sales) -->
            <div class="meramot-card p-4 sm:p-5 shadow-sm space-y-3">
                <div class="flex items-center justify-between border-b border-[var(--border)] pb-2.5">
                    <div>
                        <h3 class="font-bold text-sm text-[var(--foreground)]">Spare Parts Demand (Units Sold)</h3>
                        <p class="text-[11px] text-[var(--muted-foreground)]">Track fast-moving SKUs to restock vs slow-moving parts to discount or swap.</p>
                    </div>
                    <span class="rounded bg-[var(--mint-100)] px-2.5 py-0.5 text-[10px] font-bold text-[var(--accent-dark)]" x-text="formatNumber(analytics.spare_parts?.total_count ?? 0) + ' SKUs'">{{ $vaParts['total_count'] ?? 0 }} SKUs</span>
                </div>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <div class="rounded-xl border border-emerald-200 bg-emerald-50/50 dark:bg-emerald-950/20 p-3 space-y-2">
                        <p class="text-[10px] font-semibold uppercase tracking-wider text-emerald-800 dark:text-emerald-300">▲ Most Demanding Parts</p>
                        <div x-show="!hasPeriodFetch" class="space-y-2">
                            @forelse($vaParts['most_demanding'] ?? [] as $row)
                                <div class="border-b border-emerald-200/60 last:border-0 pb-1.5 last:pb-0">
                                    <div class="font-bold text-[var(--foreground)] leading-snug">{{ \Illuminate\Support\Str::limit($row['title'], 44) }}</div>
                                    <div class="text-[10px] text-[var(--muted-foreground)] flex justify-between mt-0.5">
                                        <span class="font-bold text-emerald-700">{{ $row['sales_count'] }} sold</span>
                                        <span class="font-mono">৳{{ number_format($row['price'], 0) }}</span>
                                    </div>
                                </div>
                            @empty
                                <p class="text-[11px] text-[var(--muted-foreground)]">No spare part listings yet.</p>
                            @endforelse
                        </div>
                        <div x-show="hasPeriodFetch" x-cloak class="space-y-2">
                            <template x-for="(row, rIdx) in (analytics.spare_parts?.most_demanding || [])" :key="'pmd-' + rIdx">
                                <div class="border-b border-emerald-200/60 last:border-0 pb-1.5 last:pb-0">
                                    <div class="font-bold text-[var(--foreground)] leading-snug" x-text="String(row.title || '').slice(0, 44)"></div>
                                    <div class="text-[10px] text-[var(--muted-foreground)] flex justify-between mt-0.5">
                                        <span class="font-bold text-emerald-700" x-text="formatNumber(row.sales_count) + ' sold'"></span>
                                        <span class="font-mono" x-text="'৳' + formatMoney(row.price, 0)"></span>
                                    </div>
                                </div>
                            </template>
                            <p x-show="!(analytics.spare_parts?.most_demanding || []).length" class="text-[11px] text-[var(--muted-foreground)]">No spare part listings yet.</p>
                        </div>
                    </div>
                    <div class="rounded-xl border border-amber-200 bg-amber-50/50 dark:bg-amber-950/20 p-3 space-y-2">
                        <p class="text-[10px] font-semibold uppercase tracking-wider text-amber-800 dark:text-amber-300">▼ Least Demanding Parts</p>
                        <div x-show="!hasPeriodFetch" class="space-y-2">
                            @forelse($vaParts['least_demanding'] ?? [] as $row)
                                <div class="border-b border-amber-200/60 last:border-0 pb-1.5 last:pb-0">
                                    <div class="font-bold text-[var(--foreground)] leading-snug">{{ \Illuminate\Support\Str::limit($row['title'], 44) }}</div>
                                    <div class="text-[10px] text-[var(--muted-foreground)] flex justify-between mt-0.5">
                                        <span class="font-bold text-amber-700">{{ $row['sales_count'] }} sold</span>
                                        <span class="font-mono">৳{{ number_format($row['price'], 0) }}</span>
                                    </div>
                                </div>
                            @empty
                                <p class="text-[11px] text-[var(--muted-foreground)]">No spare part listings yet.</p>
                            @endforelse
                        </div>
                        <div x-show="hasPeriodFetch" x-cloak class="space-y-2">
                            <template x-for="(row, rIdx) in (analytics.spare_parts?.least_demanding || [])" :key="'pld-' + rIdx">
                                <div class="border-b border-amber-200/60 last:border-0 pb-1.5 last:pb-0">
                                    <div class="font-bold text-[var(--foreground)] leading-snug" x-text="String(row.title || '').slice(0, 44)"></div>
                                    <div class="text-[10px] text-[var(--muted-foreground)] flex justify-between mt-0.5">
                                        <span class="font-bold text-amber-700" x-text="formatNumber(row.sales_count) + ' sold'"></span>
                                        <span class="font-mono" x-text="'৳' + formatMoney(row.price, 0)"></span>
                                    </div>
                                </div>
                            </template>
                            <p x-show="!(analytics.spare_parts?.least_demanding || []).length" class="text-[11px] text-[var(--muted-foreground)]">No spare part listings yet.</p>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Spare Parts: Most vs Least Popular (Ratings) -->
            <div class="meramot-card p-4 sm:p-5 shadow-sm space-y-3">
                <div class="flex items-center justify-between border-b border-[var(--border)] pb-2.5">
                    <div>
                        <h3 class="font-bold text-sm text-[var(--foreground)]">Spare Parts Popularity (Ratings)</h3>
                        <p class="text-[11px] text-[var(--muted-foreground)]">Compare customer-loved components vs low-rated batches to upgrade suppliers.</p>
                    </div>
                    <span class="rounded bg-amber-100 px-2.5 py-0.5 text-[10px] font-bold text-amber-800">★ Part Feedback</span>
                </div>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <div class="rounded-xl border border-emerald-200 bg-emerald-50/50 dark:bg-emerald-950/20 p-3 space-y-2">
                        <p class="text-[10px] font-semibold uppercase tracking-wider text-emerald-800 dark:text-emerald-300">★ Most Popular Parts</p>
                        <div x-show="!hasPeriodFetch" class="space-y-2">
                            @forelse($vaParts['most_popular'] ?? [] as $row)
                                <div class="border-b border-emerald-200/60 last:border-0 pb-1.5 last:pb-0">
                                    <div class="font-bold text-[var(--foreground)] leading-snug">{{ \Illuminate\Support\Str::limit($row['title'], 44) }}</div>
                                    <div class="text-[10px] text-[var(--muted-foreground)] flex justify-between mt-0.5">
                                        <span class="font-bold text-amber-600">{{ $row['avg_rating'] !== null ? '★ ' . number_format($row['avg_rating'], 1) : 'No ratings' }}</span>
                                        <span>{{ $row['review_count'] }} reviews</span>
                                    </div>
                                </div>
                            @empty
                                <p class="text-[11px] text-[var(--muted-foreground)]">No part feedback matched yet.</p>
                            @endforelse
                        </div>
                        <div x-show="hasPeriodFetch" x-cloak class="space-y-2">
                            <template x-for="(row, rIdx) in (analytics.spare_parts?.most_popular || [])" :key="'pmp-' + rIdx">
                                <div class="border-b border-emerald-200/60 last:border-0 pb-1.5 last:pb-0">
                                    <div class="font-bold text-[var(--foreground)] leading-snug" x-text="String(row.title || '').slice(0, 44)"></div>
                                    <div class="text-[10px] text-[var(--muted-foreground)] flex justify-between mt-0.5">
                                        <span class="font-bold text-amber-600" x-text="row.avg_rating !== null ? '★ ' + Number(row.avg_rating).toFixed(1) : 'No ratings'"></span>
                                        <span x-text="formatNumber(row.review_count) + ' reviews'"></span>
                                    </div>
                                </div>
                            </template>
                            <p x-show="!(analytics.spare_parts?.most_popular || []).length" class="text-[11px] text-[var(--muted-foreground)]">No part feedback matched yet.</p>
                        </div>
                    </div>
                    <div class="rounded-xl border border-rose-200 bg-rose-50/50 dark:bg-rose-950/20 p-3 space-y-2">
                        <p class="text-[10px] font-semibold uppercase tracking-wider text-rose-800 dark:text-rose-300">▼ Least Popular Parts</p>
                        <div x-show="!hasPeriodFetch" class="space-y-2">
                            @forelse($vaParts['least_popular'] ?? [] as $row)
                                <div class="border-b border-rose-200/60 last:border-0 pb-1.5 last:pb-0">
                                    <div class="font-bold text-[var(--foreground)] leading-snug">{{ \Illuminate\Support\Str::limit($row['title'], 44) }}</div>
                                    <div class="text-[10px] text-[var(--muted-foreground)] flex justify-between mt-0.5">
                                        <span class="font-bold text-rose-700">{{ $row['avg_rating'] !== null ? '★ ' . number_format($row['avg_rating'], 1) : 'Unrated' }}</span>
                                        <span>{{ $row['review_count'] }} reviews</span>
                                    </div>
                                </div>
                            @empty
                                <p class="text-[11px] text-[var(--muted-foreground)]">No part feedback matched yet.</p>
                            @endforelse
                        </div>
                        <div x-show="hasPeriodFetch" x-cloak class="space-y-2">
                            <template x-for="(row, rIdx) in (analytics.spare_parts?.least_popular || [])" :key="'plp-' + rIdx">
                                <div class="border-b border-rose-200/60 last:border-0 pb-1.5 last:pb-0">
                                    <div class="font-bold text-[var(--foreground)] leading-snug" x-text="String(row.title || '').slice(0, 44)"></div>
                                    <div class="text-[10px] text-[var(--muted-foreground)] flex justify-between mt-0.5">
                                        <span class="font-bold text-rose-700" x-text="row.avg_rating !== null ? '★ ' + Number(row.avg_rating).toFixed(1) : 'Unrated'"></span>
                                        <span x-text="formatNumber(row.review_count) + ' reviews'"></span>
                                    </div>
                                </div>
                            </template>
                            <p x-show="!(analytics.spare_parts?.least_popular || []).length" class="text-[11px] text-[var(--muted-foreground)]">No part feedback matched yet.</p>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Recent Performance Grid -->
        <div class="grid grid-cols-1 lg:grid-cols-3 gap-4 sm:gap-6">
            <div class="meramot-card p-4 sm:p-6 shadow-sm lg:col-span-2">
                <h3 class="font-bold text-sm sm:text-base text-[var(--foreground)] mb-3 flex items-center justify-between gap-2">
                    <span>Recent Repair Activity &amp; Completed Milestones</span>
                    <button type="button" @click="activeTab = 'assigned_jobs'" class="text-xs font-bold text-[var(--accent-dark)] hover:underline whitespace-nowrap shrink-0">View All &rarr;</button>
                </h3>
                <div class="divide-y divide-[var(--border)] text-xs">
                    @forelse(($activeJobs ?? collect())->take(4) as $rJob)
                        <div class="py-3 flex flex-wrap sm:flex-nowrap items-start sm:items-center justify-between gap-2.5">
                            <div class="min-w-0 flex-1">
                                <span class="break-words font-bold text-[var(--foreground)] block">
                                    #{{ $rJob->id }} — {{ $rJob->repairRequest?->brand }} {{ $rJob->repairRequest?->model_name }} ({{ $rJob->repairRequest?->title ?? 'Hardware Service' }})
                                </span>
                                <span class="text-[var(--muted-foreground)]">
                                    {{ $rJob->shop?->display_branch_tag ?? ($rJob->shop?->name ?? 'Workshop') }} • Customer: {{ $rJob->repairRequest?->customer?->name ?? 'Meramot Customer' }}
                                </span>
                            </div>
                            <span class="rounded bg-[var(--mint-100)] border border-[var(--border)] text-[var(--accent-dark)] font-bold px-3 py-1 text-[10px] shrink-0">
                                {{ $rJob->status }}
                            </span>
                        </div>
                    @empty
                        <div class="py-6 text-center text-[var(--muted-foreground)]">
                            No active repair jobs under this branch scope yet. Submit a marketplace estimate or accept a direct order to begin.
                        </div>
                    @endforelse
                </div>
            </div>

            <!-- Selected Shop Location Summary -->
            <div class="meramot-card p-4 sm:p-6 shadow-sm space-y-3 sm:space-y-4">
                <h3 class="font-bold text-base text-[var(--foreground)]">
                    {{ $publicPreviewShop ? ($publicPreviewShop->display_branch_tag ?: $publicPreviewShop->name) : 'Shop Settings' }}
                </h3>
                @if($publicPreviewShop)
                    <div class="space-y-2.5 text-xs">
                        <div class="rounded-xl bg-[var(--mint-100)] p-3 border border-[var(--border)]">
                            <span class="text-[10px] uppercase font-bold text-[var(--muted-foreground)] block">1. Map Coordinates (Private)</span>
                            <span class="font-semibold text-[var(--foreground)] block mt-0.5">{{ $publicPreviewShop->gps_address ?: 'Pinned on Service Map' }}</span>
                            <span class="font-mono text-[10px] text-[var(--accent-dark)]">{{ number_format((float)$publicPreviewShop->latitude, 5) }}, {{ number_format((float)$publicPreviewShop->longitude, 5) }}</span>
                        </div>
                        <div class="rounded-xl bg-[var(--mint-100)] p-3 border border-[var(--border)]">
                            <div class="flex items-center justify-between">
                                <span class="text-[10px] uppercase font-bold text-[var(--muted-foreground)]">2. Public Storefront Address</span>
                                @if($publicPreviewShop->same_as_gps_location)
                                    <span class="rounded bg-emerald-100 px-2 py-0.5 text-[9px] font-bold text-emerald-900">Synced with Map</span>
                                @endif
                            </div>
                            <span class="font-semibold text-[var(--foreground)] block mt-0.5">{{ $publicPreviewShop->public_address }}</span>
                        </div>
                        <div class="flex justify-between items-center pt-1">
                            <span class="text-[var(--muted-foreground)]">Inspection / Labor:</span>
                            <span class="font-bold text-[var(--accent-dark)]">৳{{ number_format($publicPreviewShop->inspection_fee ?? 300) }} / ৳{{ number_format($publicPreviewShop->base_labor_fee ?? 500) }}</span>
                        </div>
                    </div>
                @endif
                <button
                    type="button"
                    @click="activeTab = 'branches'"
                    class="block w-full text-center rounded-xl bg-[var(--accent-dark)] py-2.5 text-xs font-bold text-[var(--accent-foreground)] hover:opacity-90 transition"
                >
                    Manage Branches &amp; Locations
                </button>
            </div>
        </div>
    </div>

    <!-- ── TAB 5: MULTI-BRANCH EXPANSION & DUAL SHOP ADDRESSES ── -->
    <div x-show="activeTab === 'branches'" x-cloak class="space-y-4 sm:space-y-6">

        <!-- Section A: Branching Option Control Banner -->
        <div class="meramot-card p-4 sm:p-6 shadow-sm">
            <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-4">
                <div>
                    <span class="text-[10px] font-semibold uppercase tracking-wider px-2.5 py-0.5 rounded bg-[var(--mint-100)] text-[var(--accent-dark)] border border-[var(--border)]">
                        Multi-Branch Architecture
                    </span>
                    <h2 class="text-lg font-bold text-[var(--foreground)] mt-1.5">
                        Brand Expansion &amp; Branch Tag Control ({{ $brandTitle }})
                    </h2>
                    <p class="text-xs text-[var(--muted-foreground)] mt-1 max-w-2xl">
                        Operate multiple repair workshops across any neighborhood or district in Bangladesh under the same brand name <strong>{{ $brandTitle }}</strong>. When Branching is active, every shop tile displays its exact <strong>Branch Tag</strong> so customers can distinguish your branches immediately.
                    </p>
                </div>

                @if(!$vendorProfile->is_branched)
                    <form method="POST" action="{{ route('vendor.branches.toggle') }}" class="flex flex-col sm:flex-row items-stretch sm:items-center gap-2 shrink-0">
                        @csrf
                        <input type="hidden" name="vendor_profile_id" value="{{ $vendorProfile->id }}">
                        <input
                            type="text"
                            name="primary_branch_name"
                            value="{{ ($branches->first()?->area ?? 'Main') . ' Flagship' }}"
                            placeholder="Primary Branch Tag (e.g. Banani HQ)"
                            required
                            class="rounded-xl border border-[var(--border)] bg-[var(--mint-100)] px-3.5 py-2 text-xs font-semibold text-[var(--foreground)] outline-none"
                        >
                        <button type="submit" class="rounded-md bg-[var(--accent-dark)] px-5 py-2.5 text-xs font-bold text-[var(--accent-foreground)] shadow hover:opacity-90 transition whitespace-nowrap">
                            <i class="fa-solid fa-code-branch mr-1"></i> Enable Branching Option
                        </button>
                    </form>
                @else
                    <div class="rounded-lg bg-emerald-100 border border-emerald-300 px-4 py-3 text-xs font-bold text-emerald-900 shrink-0">
                        <i class="fa-solid fa-circle-check text-emerald-700 mr-1"></i>
                        Branching Enabled • {{ count($branches) }} Active {{ count($branches) === 1 ? 'Branch' : 'Branches' }}
                    </div>
                @endif
            </div>
        </div>

        <!-- Section B: Existing Shops / Branches & Dual-Address Editors -->
        <div class="grid grid-cols-1 lg:grid-cols-2 gap-4 sm:gap-5">
            @foreach($branches as $branch)
                <div
                    class="meramot-card p-3.5 sm:p-5 shadow-sm flex flex-col justify-between space-y-3 sm:space-y-4"
                    x-data="{
                        editing: false,
                        bName: @js($branch->branch_name ?? ''),
                        gpsAddr: @js($branch->gps_address ?? $branch->address ?? ''),
                        pubAddr: @js($branch->address ?? ''),
                        sameGps: {{ $branch->same_as_gps_location ? 'true' : 'false' }},
                        lat: @js((string) ($branch->latitude ?? '23.790428')),
                        lng: @js((string) ($branch->longitude ?? '90.398003')),
                        city: @js($branch->city ?? 'Dhaka'),
                        area: @js($branch->area ?? ''),
                        phone: @js($branch->phone ?? ''),
                        init() {
                            window.addEventListener('vendor-branch-map-picked-{{ $branch->id }}', (e) => {
                                const loc = e.detail;
                                if (!loc) return;
                                this.gpsAddr = loc.address || '';
                                this.lat = typeof loc.lat === 'number' ? loc.lat.toFixed(6) : this.lat;
                                this.lng = typeof loc.lng === 'number' ? loc.lng.toFixed(6) : this.lng;
                                if (loc.city) {
                                    this.city = window.MeramotLocationCatalog
                                        ? window.MeramotLocationCatalog.findDistrict(loc.city)
                                        : loc.city;
                                }
                                if (loc.area) this.area = loc.area;
                                if (this.sameGps) this.pubAddr = this.gpsAddr;
                            });
                        }
                    }"
                >
                    <div>
                        <div class="flex flex-col sm:flex-row sm:items-start justify-between gap-3">
                            <div class="min-w-0">
                                <div class="flex flex-wrap items-center gap-2">
                                    <h3 class="text-base font-bold text-[var(--foreground)]">{{ $branch->name }}</h3>
                                    @if($branch->display_branch_tag)
                                        <span class="inline-flex items-center gap-1 rounded bg-[var(--accent-dark)] px-2.5 py-0.5 text-[10px] font-bold text-[var(--accent-foreground)]">
                                            <i class="fa-solid fa-code-branch text-[8px]"></i>
                                            <span>{{ $branch->display_branch_tag }}</span>
                                        </span>
                                    @else
                                        <span class="rounded bg-[var(--mint-100)] border border-[var(--border)] px-2.5 py-0.5 text-[10px] font-semibold text-[var(--muted-foreground)]">
                                            Standalone Storefront
                                        </span>
                                    @endif
                                </div>
                                <p class="text-[11px] text-[var(--muted-foreground)] mt-0.5">
                                    {{ $branch->area }}, {{ $branch->city }} • ★ {{ number_format($branch->rating, 1) }} ({{ $branch->review_count }} reviews)
                                </p>
                            </div>

                            <div class="flex items-center gap-2 shrink-0">
                                <a href="/shops/{{ $branch->slug }}" class="rounded-md border border-[var(--border)] bg-[var(--mint-100)] px-3 py-1 text-[11px] font-bold text-[var(--accent-dark)] hover:bg-[var(--mint-200)] transition">
                                    View Tile
                                </a>
                                <button
                                    type="button"
                                    @click="editing = !editing"
                                    class="rounded-md bg-[var(--accent-dark)] px-3 py-1 text-[11px] font-bold text-[var(--accent-foreground)] hover:opacity-90 transition"
                                >
                                    <span x-text="editing ? 'Cancel' : 'Edit Locations'">Edit Locations</span>
                                </button>
                            </div>
                        </div>

                        <!-- Read-only Dual Address Summary -->
                        <div x-show="!editing" class="mt-4 grid grid-cols-1 sm:grid-cols-2 gap-3 text-xs">
                            <div class="rounded-lg border border-[var(--border)] bg-[var(--mint-100)]/70 p-3">
                                <span class="text-[10px] font-semibold uppercase tracking-wider text-[var(--muted-foreground)] block">
                                    1. GPS Approximate Location
                                </span>
                                <p class="font-semibold text-[var(--foreground)] mt-1">{{ $branch->gps_address ?: 'Pinned on Map' }}</p>
                                <p class="font-mono text-[10px] text-[var(--accent-dark)] mt-1">
                                    {{ number_format((float)$branch->latitude, 5) }}, {{ number_format((float)$branch->longitude, 5) }}
                                </p>
                            </div>

                            <div class="rounded-lg border border-[var(--border)] bg-[var(--mint-100)]/70 p-3">
                                <div class="flex items-center justify-between gap-1">
                                    <span class="text-[10px] font-semibold uppercase tracking-wider text-[var(--muted-foreground)]">
                                        2. Public Storefront Address
                                    </span>
                                    @if($branch->same_as_gps_location)
                                        <span class="rounded bg-emerald-100 px-2 py-0.5 text-[9px] font-bold text-emerald-900">Matches Map Pin</span>
                                    @else
                                        <span class="rounded bg-amber-100 px-2 py-0.5 text-[9px] font-bold text-amber-900">Custom Storefront</span>
                                    @endif
                                </div>
                                <p class="font-semibold text-[var(--foreground)] mt-1">{{ $branch->public_address }}</p>
                            </div>
                        </div>

                        <!-- Inline Edit Branch Addresses Form -->
                        <form
                            x-show="editing"
                            x-cloak
                            method="POST"
                            action="{{ route('vendor.branches.update', $branch->id) }}"
                            class="mt-4 pt-4 border-t border-[var(--border)] space-y-3 text-xs"
                        >
                            @csrf
                            @method('PATCH')

                            @if($branch->is_branch)
                                <div>
                                    <label class="block font-bold text-[var(--foreground)] mb-1">Exact Branch Tag Name *</label>
                                    <input
                                        type="text"
                                        name="branch_name"
                                        x-model="bName"
                                        required
                                        class="w-full rounded-xl border border-[var(--border)] bg-[var(--mint-100)] px-3 py-2 text-xs font-semibold outline-none"
                                    >
                                </div>
                            @endif

                            <div>
                                <div class="flex items-center justify-between mb-1">
                                    <label class="font-bold text-[var(--foreground)]">1. Map Pin Address *</label>
                                    <button
                                        type="button"
                                        @click="openMapFor({{ $branch->id }})"
                                        class="rounded bg-[var(--accent-dark)] px-2.5 py-1 text-[10px] font-bold text-[var(--accent-foreground)]"
                                    >
                                        <i class="fa-solid fa-map-location-dot mr-1"></i>Pick on Map
                                    </button>
                                </div>
                                <input
                                    type="text"
                                    name="gps_address"
                                    x-model="gpsAddr"
                                    @input="if (sameGps) pubAddr = gpsAddr"
                                    required
                                    class="w-full rounded-xl border border-[var(--border)] bg-[var(--mint-100)] px-3 py-2 text-xs outline-none"
                                >
                                <input type="hidden" name="latitude" :value="lat">
                                <input type="hidden" name="longitude" :value="lng">
                            </div>

                            <label class="flex items-center gap-2 cursor-pointer rounded-xl border border-[var(--border)] bg-[var(--mint-100)] px-3 py-2 font-bold">
                                <input
                                    type="checkbox"
                                    name="same_as_gps_location"
                                    value="1"
                                    x-model="sameGps"
                                    @change="if (sameGps) pubAddr = gpsAddr"
                                    class="accent-[#244229]"
                                >
                                <span>Use pinned map coordinates as my public storefront address</span>
                            </label>

                            <div>
                                <label class="block font-bold text-[var(--foreground)] mb-1">2. Public Storefront Address *</label>
                                <input
                                    type="text"
                                    name="address"
                                    x-model="pubAddr"
                                    :readonly="sameGps"
                                    required
                                    class="w-full rounded-xl border border-[var(--border)] bg-[var(--mint-300)] px-3 py-2 text-xs outline-none"
                                >
                            </div>

                            <div class="space-y-3">
                                @include('vendor.partials.branch-location-picker-fields', [
                                    'cityExpr' => 'city',
                                    'areaExpr' => 'area',
                                    'latExpr' => 'lat',
                                    'lngExpr' => 'lng',
                                    'gpsAddressExpr' => 'gpsAddr',
                                    'addressExpr' => 'pubAddr',
                                    'sameAsGpsExpr' => 'sameGps',
                                    'contextKey' => 'edit-branch-' . $branch->id,
                                    'cityLabel' => 'District / City',
                                    'areaSelectLabel' => 'Narrowed-Down Location',
                                    'areaInputLabel' => 'Area / Place Name',
                                ])
                                <div>
                                    <label class="block text-[10px] font-bold text-[var(--muted-foreground)] mb-1">Phone</label>
                                    <input
                                        type="tel"
                                        name="phone"
                                        x-model="phone"
                                        autocomplete="tel"
                                        inputmode="tel"
                                        maxlength="14"
                                        placeholder="01XXXXXXXXX"
                                        class="w-full rounded-xl border border-[var(--border)] bg-[var(--mint-100)] px-3 py-2 text-xs outline-none focus:border-[var(--accent-dark)]"
                                    >
                                </div>
                            </div>

                            <button type="submit" class="w-full rounded-full bg-[var(--accent-dark)] py-2 text-xs font-bold text-[var(--accent-foreground)] shadow hover:opacity-90 transition">
                                Save Dual Locations &amp; Branch Info
                            </button>
                        </form>
                    </div>
                </div>
            @endforeach
        </div>

        <!-- Section C: Spread Business — Open a New Shop Branch Anywhere in Bangladesh -->
        <div class="meramot-card p-3.5 sm:p-6 md:p-7 shadow-sm">
            <div class="mb-4 sm:mb-5 border-b border-[var(--border)] pb-3 sm:pb-4 flex flex-wrap items-center justify-between gap-3">
                <div>
                    <span class="text-[10px] font-semibold uppercase tracking-wider text-[var(--accent-dark)]">Business Expansion</span>
                    <h3 class="text-lg font-bold text-[var(--foreground)]">Open a New Shop Branch Under "{{ $brandTitle }}"</h3>
                    <p class="text-xs text-[var(--muted-foreground)] mt-0.5">
                        Your new branch keeps the exact brand name <strong>{{ $brandTitle }}</strong> and displays its <strong>Branch Tag</strong> on all shop name tiles.
                    </p>
                </div>
                <button
                    type="button"
                    @click="openMapFor('new')"
                    class="inline-flex items-center gap-1.5 rounded-md bg-[var(--accent-dark)] px-4 py-2 text-xs font-bold text-[var(--accent-foreground)] shadow-sm hover:opacity-90 transition"
                >
                    <i class="fa-solid fa-map-location-dot"></i>
                    <span>Pin New Branch on Map</span>
                </button>
            </div>

            <form method="POST" action="{{ route('vendor.branches.store') }}" class="space-y-4 text-xs">
                @csrf
                <input type="hidden" name="vendor_profile_id" value="{{ $vendorProfile->id }}">

                <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                    <div>
                        <label class="block font-bold text-[var(--foreground)] mb-1">Brand / Shop Name (Shared Across Branches)</label>
                        <input
                            type="text"
                            value="{{ $brandTitle }}"
                            readonly
                            class="w-full rounded-lg border border-[var(--border)] bg-[var(--mint-100)] p-3 text-xs font-bold text-[var(--accent-dark)] cursor-not-allowed"
                        >
                    </div>

                    <div>
                        <label class="block font-bold text-[var(--foreground)] mb-1">New Branch Exact Tag Name * <span class="font-normal text-[var(--muted-foreground)]">(Shown on shop tiles)</span></label>
                        <input
                            type="text"
                            name="branch_name"
                            x-model="newBranch.branchName"
                            placeholder="e.g. Sylhet Zindabazar Hub or Dhanmondi 27"
                            required
                            class="w-full rounded-lg border-2 border-[var(--border)] bg-[var(--mint-300)] focus:bg-[var(--mint-100)] p-3 text-xs outline-none"
                        >
                    </div>
                </div>

                @if(!$vendorProfile->is_branched)
                    <div class="rounded-lg border border-amber-300 bg-amber-50/80 p-3.5">
                        <label class="block font-bold text-amber-950 mb-1">
                            Branch Tag for Your Existing First Shop ({{ $branches->first()?->area ?? 'HQ' }}) *
                        </label>
                        <input
                            type="text"
                            name="primary_branch_name"
                            x-model="newBranch.primaryBranchName"
                            required
                            class="w-full sm:w-96 rounded-xl border border-amber-300 bg-white px-3 py-2 text-xs font-semibold text-[var(--foreground)] outline-none"
                        >
                    </div>
                @endif

                <div class="rounded-lg border border-[var(--border)] bg-[var(--mint-100)]/60 p-4 space-y-3">
                    <div>
                        <label class="block font-bold text-[var(--foreground)] mb-1">
                            1. Map Pin Address * <span class="font-normal text-[var(--muted-foreground)]">(Pin on map or enter street and neighborhood)</span>
                        </label>
                        <input
                            type="text"
                            name="gps_address"
                            x-model="newBranch.gpsAddress"
                            @input="if (newBranch.sameAsGps) newBranch.vendorAddress = newBranch.gpsAddress"
                            placeholder="e.g. Zindabazar Point, Sylhet"
                            required
                            class="w-full rounded-lg border border-[var(--border)] bg-[var(--card)] p-3 text-xs outline-none"
                        >
                        <div class="mt-2.5 space-y-3">
                            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                <div>
                                    <label class="block text-[10px] font-bold text-[var(--muted-foreground)] mb-0.5">GPS Latitude *</label>
                                    <input type="number" step="any" min="-90" max="90" name="latitude" x-model="newBranch.lat" required class="w-full rounded-xl border border-[var(--border)] bg-[var(--card)] px-3 py-1.5 text-xs font-mono">
                                </div>
                                <div>
                                    <label class="block text-[10px] font-bold text-[var(--muted-foreground)] mb-0.5">GPS Longitude *</label>
                                    <input type="number" step="any" min="-180" max="180" name="longitude" x-model="newBranch.lng" required class="w-full rounded-xl border border-[var(--border)] bg-[var(--card)] px-3 py-1.5 text-xs font-mono">
                                </div>
                            </div>
                            @include('vendor.partials.branch-location-picker-fields', [
                                'cityExpr' => 'newBranch.city',
                                'areaExpr' => 'newBranch.area',
                                'latExpr' => 'newBranch.lat',
                                'lngExpr' => 'newBranch.lng',
                                'gpsAddressExpr' => 'newBranch.gpsAddress',
                                'addressExpr' => 'newBranch.vendorAddress',
                                'sameAsGpsExpr' => 'newBranch.sameAsGps',
                                'contextKey' => 'new-branch',
                            ])
                        </div>
                    </div>

                    <label class="flex items-center gap-2.5 cursor-pointer rounded-xl border border-[var(--border)] bg-[var(--card)] px-3.5 py-2.5 font-bold text-[var(--foreground)]">
                        <input
                            type="checkbox"
                            name="same_as_gps_location"
                            value="1"
                            x-model="newBranch.sameAsGps"
                            @change="if (newBranch.sameAsGps) newBranch.vendorAddress = newBranch.gpsAddress"
                            class="h-4 w-4 accent-[#244229]"
                        >
                        <span>Use GPS approximate location as Vendor-Provided Public Shop Address (1 &amp; 2 same)</span>
                    </label>

                    <div>
                        <label class="block font-bold text-[var(--foreground)] mb-1">
                            2. Vendor-Provided Public Storefront Address * <span class="font-normal text-[var(--muted-foreground)]">(Shown on shop profile &amp; cards)</span>
                        </label>
                        <input
                            type="text"
                            name="address"
                            x-model="newBranch.vendorAddress"
                            :readonly="newBranch.sameAsGps"
                            :class="newBranch.sameAsGps ? 'opacity-75 cursor-not-allowed bg-[var(--card)]' : 'bg-[var(--mint-300)] focus:bg-[var(--mint-100)]'"
                            placeholder="e.g. Level 2, Shop 218, Al-Hamra Shopping City, Zindabazar, Sylhet"
                            required
                            class="w-full rounded-lg border-2 border-[var(--border)] p-3 text-xs outline-none"
                        >
                    </div>
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
                    <div>
                        <label class="block font-bold text-[var(--foreground)] mb-1">Branch Contact Phone</label>
                        <input type="tel" name="phone" autocomplete="tel" inputmode="tel" maxlength="14" placeholder="+88017XXXXXXXX" class="w-full rounded-lg border border-[var(--border)] bg-[var(--mint-300)] p-2.5 text-xs">
                    </div>
                    <div>
                        <label class="block font-bold text-[var(--foreground)] mb-1">Inspection Fee (৳)</label>
                        <input type="number" min="0" step="0.01" name="inspection_fee" value="250" onwheel="this.blur()" class="w-full rounded-lg border border-[var(--border)] bg-[var(--mint-300)] p-2.5 text-xs">
                    </div>
                    <div>
                        <label class="block font-bold text-[var(--foreground)] mb-1">Base Labor Fee (৳)</label>
                        <input type="number" min="0" step="0.01" name="base_labor_fee" value="500" onwheel="this.blur()" class="w-full rounded-lg border border-[var(--border)] bg-[var(--mint-300)] p-2.5 text-xs">
                    </div>
                </div>

                <button type="submit" class="rounded-md bg-[var(--accent-dark)] px-7 py-3 text-xs font-bold text-[var(--accent-foreground)] shadow-md hover:opacity-90 transition">
                    <i class="fa-solid fa-plus mr-1.5"></i> Launch New Branch Under {{ $brandTitle }}
                </button>
            </form>
        </div>

        @if(isset($aiShop) && $aiShop)
        <!-- Mistri AI Service Suggestions Card -->
        <div class="rounded-lg border border-[var(--border)] bg-[var(--card)] p-4 sm:p-6 shadow-sm space-y-4">
            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 border-b border-[var(--border)] pb-3">
                <div>
                    <h2 class="text-base sm:text-lg font-bold text-[var(--foreground)] flex items-center gap-2">
                        <img src="/images/mistri-ai-avatar.png" alt="Mistri AI" class="h-7 w-7 rounded-lg bg-[var(--mint-100)] border border-[var(--border)] p-0.5 object-contain shrink-0">
                        <span>AI Service Suggestions</span>
                        <span class="rounded bg-[var(--mint-100)] border border-[var(--border)] px-2 py-0.5 text-[10px] font-semibold text-[var(--accent-dark)]">Mistri AI</span>
                    </h2>
                    <p class="text-xs text-[var(--muted-foreground)] mt-0.5">
                        Let AI suggest relevant new fixed-price services for <strong>{{ $aiShop->name }}</strong> based on your specialties and existing catalog.
                    </p>
                </div>
                <form method="POST" action="{{ route('vendor.ai-suggestions.preferences') }}" class="flex items-center gap-2 shrink-0">
                    @csrf
                    @method('PATCH')
                    <input type="hidden" name="shop_id" value="{{ $aiShop->id }}">
                    <input type="hidden" name="ai_suggestions_enabled" value="{{ $aiShop->ai_suggestions_enabled ? '0' : '1' }}">
                    <button
                        type="submit"
                        class="rounded-full px-3.5 py-1.5 text-[11px] font-bold border transition {{ $aiShop->ai_suggestions_enabled ? 'bg-[var(--accent-dark)] text-white border-[var(--accent-dark)]' : 'bg-[var(--mint-100)] text-[var(--muted-foreground)] border-[var(--border)]' }}"
                    >
                        {{ $aiShop->ai_suggestions_enabled ? 'AI Suggestions: ON' : 'AI Suggestions: OFF' }}
                    </button>
                </form>
            </div>

            <div class="flex flex-wrap items-center justify-between gap-3">
                <form method="POST" action="{{ route('vendor.ai-suggestions.generate') }}">
                    @csrf
                    <input type="hidden" name="shop_id" value="{{ $aiShop->id }}">
                    <button
                        type="submit"
                        @disabled(!$aiShop->ai_suggestions_enabled)
                        class="rounded-md bg-[var(--accent-dark)] hover:opacity-90 disabled:opacity-50 px-5 py-2.5 text-xs font-bold text-[var(--accent-foreground)] shadow transition inline-flex items-center gap-2"
                    >
                        <i class="fa-solid fa-lightbulb text-amber-300"></i>
                        <span>Get AI Suggestions</span>
                    </button>
                </form>
                <span class="text-[11px] text-[var(--muted-foreground)]">Services are not published to your storefront until you click Add Service.</span>
            </div>

            @if(($vendorAiSuggestions ?? collect())->isNotEmpty())
                <div class="grid grid-cols-1 md:grid-cols-2 gap-3.5 pt-1">
                    @foreach($vendorAiSuggestions as $sug)
                        <div class="rounded-lg border border-[var(--border)] bg-[var(--mint-100)]/65 p-4 flex flex-col justify-between gap-3">
                            <div>
                                <div class="flex flex-wrap items-center gap-1.5 mb-1.5">
                                    @if($sug->device_type)
                                        <span class="rounded bg-[var(--card)] border border-[var(--border)] px-2 py-0.5 text-[10px] font-bold text-[var(--accent-dark)]">{{ $sug->device_type }}</span>
                                    @endif
                                    @if($sug->issue_category)
                                        <span class="rounded bg-[var(--card)] border border-[var(--border)] px-2 py-0.5 text-[10px] font-semibold text-[var(--muted-foreground)]">{{ $sug->issue_category }}</span>
                                    @endif
                                </div>
                                <h3 class="text-sm font-bold text-[var(--foreground)]">{{ $sug->suggested_name }}</h3>
                                @if($sug->suggested_desc)
                                    <p class="text-xs text-[var(--muted-foreground)] mt-1 leading-relaxed">{{ $sug->suggested_desc }}</p>
                                @endif
                            </div>

                            <div class="flex flex-wrap items-center justify-between gap-2 pt-2 border-t border-[var(--border)]/60">
                                <form method="POST" action="{{ route('vendor.ai-suggestions.accept', $sug->id) }}" class="flex items-center gap-2 flex-1">
                                    @csrf
                                    <input type="hidden" name="shop_id" value="{{ $aiShop->id }}">
                                    <div class="flex items-center rounded border border-[var(--border)] bg-[var(--card)] px-2 py-1 text-xs">
                                        <span class="text-[var(--muted-foreground)] mr-1 font-bold">৳</span>
                                        <input
                                            type="number"
                                            name="price"
                                            min="50"
                                            step="1"
                                            value="{{ (int) ($sug->suggested_price ?? 1500) }}"
                                            class="w-20 bg-transparent font-bold text-[var(--foreground)] outline-none"
                                        >
                                    </div>
                                    <button type="submit" class="rounded-md bg-[var(--accent-dark)] hover:opacity-90 px-3 py-1.5 text-[11px] font-bold text-white transition">
                                        <i class="fa-solid fa-plus mr-1"></i>Add Service
                                    </button>
                                </form>
                                <form method="POST" action="{{ route('vendor.ai-suggestions.reject', $sug->id) }}">
                                    @csrf
                                    <input type="hidden" name="shop_id" value="{{ $aiShop->id }}">
                                    <button type="submit" class="rounded-md border border-[var(--border)] bg-[var(--card)] hover:bg-rose-50 hover:text-rose-800 px-3 py-1.5 text-[11px] font-bold text-[var(--muted-foreground)] transition">
                                        Dismiss
                                    </button>
                                </form>
                            </div>
                        </div>
                    @endforeach
                </div>
            @endif
        </div>
        @endif
    </div>

    <!-- ── TAB 2: MARKETPLACE BIDDING (Real Database Tickets & Bid Persistence) ── -->
    <div x-show="activeTab === 'marketplace'" x-cloak class="space-y-4 sm:space-y-6">
        <div class="rounded-lg bg-[var(--mint-100)] border border-[var(--border)] p-3.5 sm:p-4 flex flex-col sm:flex-row sm:items-center justify-between gap-3 text-xs">
            <div class="flex items-center gap-3">
                <i class="fa-solid fa-bullhorn text-amber-700 text-lg"></i>
                <span>Marketplace Estimating: Submit itemized parts cost, labor fees, and turnaround days directly to customer repair tickets.</span>
            </div>
            <div class="flex items-center gap-2 shrink-0">
                <a href="/vendor/alert-settings" class="rounded-md border border-[var(--border)] bg-[var(--card)] text-[var(--foreground)] px-3.5 py-1.5 font-bold hover:bg-[var(--mint-50)] transition">
                    SMS Alerts
                </a>
                <a href="/vendor/bidding-board" class="rounded-md bg-[var(--accent-dark)] text-white px-4 py-1.5 font-bold hover:opacity-90 transition">
                    Full Board View
                </a>
            </div>
        </div>

        <div class="grid grid-cols-1 lg:grid-cols-2 gap-4 sm:gap-5">
            @forelse($marketplaceRequests ?? [] as $mReq)
                <div class="meramot-card p-4 sm:p-6 shadow-sm flex flex-col justify-between">
                    <div>
                        <div class="flex items-center justify-between mb-2 gap-2">
                            <span class="text-[10px] font-bold uppercase tracking-wider bg-emerald-800 text-white px-2.5 py-0.5 rounded">
                                Bidding Open • #{{ $mReq->id }} ({{ $mReq->bids->count() }} {{ Str::plural('bid', $mReq->bids->count()) }})
                            </span>
                            <a href="{{ route('requests.track', $mReq->id) }}" class="text-[11px] font-bold text-[var(--accent-dark)] hover:underline shrink-0">
                                Customer View &rarr;
                            </a>
                        </div>
                        <h3 class="font-bold text-lg text-[var(--foreground)]">{{ $mReq->brand }} {{ $mReq->model_name }}</h3>
                        <p class="text-xs font-semibold text-[var(--accent-dark)] mt-1">{{ $mReq->title }}</p>
                        <p class="text-xs text-[var(--muted-foreground)] mt-2 leading-relaxed line-clamp-3">
                            {{ $mReq->description }}
                        </p>
                        <div class="mt-3 text-[11px] text-[var(--muted-foreground)] flex flex-wrap items-center gap-3">
                            <span><i class="fa-solid fa-location-dot text-[var(--accent-dark)]"></i> {{ $mReq->pickup_address ?? 'Dhaka' }}</span>
                            <span><i class="fa-solid fa-truck text-[var(--accent-dark)]"></i> {{ ucwords(str_replace('_', ' ', $mReq->preferred_service_type ?? 'Pickup & Dropoff')) }}</span>
                        </div>
                    </div>

                    <div class="mt-5 pt-4 border-t border-[var(--border)]">
                        @include('vendor.partials.bid-quote-widget', [
                            'req' => $mReq,
                            'shopOptions' => $branches,
                            'lockedShopId' => $activeBranch?->id,
                        ])
                    </div>
                </div>
            @empty
                <div class="lg:col-span-2 meramot-card p-8 text-center text-xs text-[var(--muted-foreground)]">
                    No open marketplace tickets awaiting estimates at this time.
                </div>
            @endforelse
        </div>
    </div>

    <!-- ── TAB 3: DIRECT ORDERS (Direct-Order Cart Queue) ── -->
    <div x-show="activeTab === 'direct_orders'" x-cloak class="space-y-4">
        @include('vendor.partials.quote-builder-script')
        <div x-data="window.meramotVendorBatchQueue()" class="meramot-card p-4 sm:p-5 shadow-sm space-y-3">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h3 class="font-bold text-sm text-[var(--foreground)]">AI Pending Queue</h3>
                    <p class="text-[11px] text-[var(--muted-foreground)]">Prepare draft quotes and replies across all pending orders, jobs, bids, and messages.</p>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <input
                        type="text"
                        x-model="instruction"
                        placeholder="Optional pricing/turnaround note..."
                        class="rounded-lg border border-[var(--border)] bg-[var(--card)] px-2.5 py-1.5 text-xs outline-none"
                    >
                    <button
                        type="button"
                        @click="prepareBatch()"
                        :disabled="loading"
                        class="rounded-md bg-[var(--accent-dark)] hover:opacity-90 disabled:opacity-50 px-3.5 py-1.5 text-xs font-bold text-white transition"
                        x-text="loading ? 'Preparing...' : 'Prepare Pending Orders with AI'"
                    ></button>
                </div>
            </div>
            <div x-show="error" class="text-xs font-semibold text-rose-700" x-text="error"></div>
            <div x-show="open && hasLoaded" x-cloak class="space-y-2.5 pt-2 border-t border-[var(--border)]">
                <div x-show="items.length === 0" class="text-xs text-[var(--muted-foreground)]">
                    No pending orders, installation quotes, bench jobs, open bids, or unanswered customer messages right now.
                </div>
                <template x-for="bItem in items" :key="bItem.id">
                    <div class="rounded-lg border border-[var(--border)] bg-[var(--mint-100)]/45 p-3 space-y-1.5 text-xs">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <span class="rounded bg-emerald-800 text-white px-2 py-0.5 text-[10px] font-bold uppercase" x-text="bItem.category_label"></span>
                            <span class="text-[11px] text-[var(--muted-foreground)]" x-text="bItem.shop_name + ' • ' + bItem.customer_name"></span>
                        </div>
                        <div class="font-bold text-[var(--foreground)]" x-text="bItem.title"></div>
                        <div class="text-[11px] text-[var(--muted-foreground)]" x-text="bItem.summary"></div>
                        <template x-if="bItem.category === 'customer_inquiry'">
                            <textarea rows="2" x-model="bItem.draft_reply" :disabled="Boolean(bItem._result)" class="w-full rounded border border-[var(--border)] bg-[var(--card)] p-2 text-xs outline-none"></textarea>
                        </template>
                        <div x-show="bItem._error" class="text-[11px] font-semibold text-rose-700" x-text="bItem._error"></div>
                        <div x-show="bItem._result" class="text-[11px] font-bold text-emerald-800" x-text="bItem._result?.message"></div>
                        <template x-if="!bItem._result">
                            <div class="flex flex-wrap gap-2 pt-1">
                                <button type="button" @click="executeItem(bItem, false)" :disabled="bItem._busy" class="rounded bg-[var(--accent-dark)] px-3 py-1.5 text-[11px] font-bold text-white" x-text="bItem._busy ? 'Sending...' : bItem.confirm_label"></button>
                                <button x-show="bItem.secondary_label" type="button" @click="executeItem(bItem, true)" :disabled="bItem._busy" class="rounded border border-[var(--border)] bg-[var(--card)] px-3 py-1.5 text-[11px] font-bold text-[var(--foreground)]" x-text="bItem.secondary_label"></button>
                            </div>
                        </template>
                    </div>
                </template>
            </div>
        </div>
        <div class="meramot-card p-4 sm:p-6 shadow-sm" x-data="{ orderQ: '', orderMode: 'all' }">
            <div class="flex flex-wrap items-center justify-between gap-2 mb-3">
                <div>
                    <h3 class="font-bold text-base text-[var(--foreground)]">Incoming Direct Orders</h3>
                    <p class="text-xs text-[var(--muted-foreground)] mt-0.5">Fixed-price package and workshop service bookings awaiting confirmation.</p>
                </div>
                <a href="/packages/catalog" class="text-xs font-bold text-[var(--accent-dark)] hover:underline whitespace-nowrap">View Service Packages &rarr;</a>
            </div>
            @if(($directOrders ?? collect())->isNotEmpty())
                <div class="mb-4 flex flex-col sm:flex-row sm:items-center gap-2 rounded-lg border border-[var(--border)] bg-[var(--mint-50)]/70 p-2.5 text-xs">
                    <div class="relative flex-1 min-w-0">
                        <i class="fa-solid fa-magnifying-glass absolute left-3 top-1/2 -translate-y-1/2 text-[11px] text-[var(--muted-foreground)]"></i>
                        <input type="text"
                               x-model="orderQ"
                               placeholder="Filter direct orders by #ID, title, or customer..."
                               class="w-full min-h-[40px] sm:min-h-[34px] rounded-md border border-[var(--border)] bg-white pl-8 pr-8 py-1.5 text-xs text-[var(--foreground)] outline-none">
                        <button type="button"
                                x-show="orderQ.trim().length > 0"
                                x-cloak
                                @click="orderQ = ''"
                                aria-label="Clear direct order filter"
                                class="absolute right-2 top-1/2 -translate-y-1/2 h-6 w-6 rounded text-xs text-[var(--muted-foreground)] hover:text-[var(--foreground)] cursor-pointer">✕</button>
                    </div>
                    <div class="flex flex-wrap items-center gap-1.5 shrink-0">
                        <select x-model="orderMode" class="min-h-[40px] sm:min-h-[34px] rounded-md border border-[var(--border)] bg-white px-2.5 py-1.5 text-xs font-semibold text-[var(--foreground)] outline-none">
                            <option value="all">All Handovers</option>
                            <option value="courier">Courier</option>
                            <option value="inshop">In-Shop / Pickup</option>
                        </select>
                        <button type="button"
                                x-show="orderQ.trim().length > 0 || orderMode !== 'all'"
                                x-cloak
                                @click="orderQ = ''; orderMode = 'all'"
                                class="min-h-[40px] sm:min-h-[34px] rounded-md border border-rose-300 bg-rose-50 px-3 py-1.5 text-xs font-bold text-rose-700 hover:bg-rose-100 transition">
                            Reset
                        </button>
                    </div>
                </div>
            @endif
            <div class="space-y-3 sm:space-y-4 text-xs">
                @forelse($directOrders ?? [] as $order)
                    @php
                        $orderNeedsCourier = $order->requiresCourierLogistics();
                        $orderPricing = \App\Services\OrderPricingEngine::forRepairRequest($order);
                        $hasPickupCourier = $order->hasPickupCourierLeg();
                        $hasReturnCourier = $order->hasReturnCourierLeg();
                        $isPurePart = \App\Services\OrderWorkflowResolver::isPureSparePart($order);
                        $orderPayCtx = \App\Services\OrderWorkflowResolver::resolvePaymentContext($order, $orderPricing);
                        $installQuoteStatus = $orderPricing['installation_quote_status'] ?? null;
                        $quotedInstallQty = collect($orderPricing['quote_items'] ?? [])
                            ->filter(fn ($it) => !empty($it['include_installation']))
                            ->sum(fn ($it) => max(1, (int) ($it['quantity'] ?? 1)));
                        $orderQuoteItems = !empty($orderPricing['quote_items'])
                            ? $orderPricing['quote_items']
                            : (is_array($order->repairJob?->final_quote_items) ? $order->repairJob->final_quote_items : []);
                        $rawDesc = (string) ($order->description ?? '');
                        $customerProblemNote = trim((string) ($order->problem_note ?? ''));
                        if ($customerProblemNote === '' && $rawDesc !== '') {
                            $noteSplit = preg_split('/\n\s*(?:Ordered Spare Parts:|Booked Services:|Booked Direct Services:|Payment:)/i', $rawDesc, 2);
                            $candidateNote = trim((string) ($noteSplit[0] ?? ''));
                            if ($candidateNote !== '' && !preg_match('/^(?:Ordered Spare Parts:|Booked Services:|Booked Direct Services:)/i', $candidateNote)) {
                                $customerProblemNote = $candidateNote;
                            }
                        }
                        if ($orderPayCtx['is_paid']) {
                            $orderPayBadgeClass = 'bg-emerald-100 border border-emerald-300 text-emerald-900';
                            $orderPayBadgeText = strtoupper((string) ($orderPayCtx['paid_txn']?->payment_method ?? '')) === 'CASH' ? 'PAID (CASH)' : 'PAID ONLINE';
                        } elseif ($orderPayCtx['requires_counter_cash_collection']) {
                            $orderPayBadgeClass = 'bg-amber-100 border border-amber-300 text-amber-950';
                            $orderPayBadgeText = 'COLLECT ৳' . number_format($orderPayCtx['total_payable'], 2) . ' CASH AT COUNTER';
                        } elseif ($orderPayCtx['requires_rider_cod_collection']) {
                            $orderPayBadgeClass = 'bg-amber-100 border border-amber-300 text-amber-950';
                            $orderPayBadgeText = 'COD VIA RIDER (৳' . number_format($orderPayCtx['total_payable'], 2) . ')';
                        } else {
                            $orderPayBadgeClass = 'bg-slate-100 border border-slate-300 text-slate-800';
                            $orderPayBadgeText = strtoupper($orderPayCtx['payment_badge_text']);
                        }
                        $existingQuoteFeePerUnit = collect($orderQuoteItems)
                            ->first(fn ($it) => !empty($it['include_installation']))['installation_fee_per_unit']
                            ?? ($quotedInstallQty > 0 ? round(((float) ($orderPricing['quoted_installation_subtotal'] ?? 0)) / $quotedInstallQty, 2) : null);
                    @endphp
                    <div x-show="(!orderQ.trim() || @js(strtolower('#' . $order->id . ' ' . $order->title . ' ' . ($order->customer->name ?? ''))).includes(orderQ.trim().toLowerCase())) && (orderMode === 'all' || (orderMode === 'courier' && {{ $orderNeedsCourier ? 'true' : 'false' }}) || (orderMode === 'inshop' && {{ $orderNeedsCourier ? 'false' : 'true' }}))"
                         class="p-3.5 sm:p-4 rounded-lg bg-[var(--mint-100)] border-2 border-emerald-600 flex flex-col gap-3 shadow-sm">
                        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                            <div class="min-w-0 flex-1">
                                <div class="flex flex-wrap items-center gap-2">
                                    <span class="rounded bg-emerald-800 text-white font-bold text-[10px] px-2 py-0.5 uppercase whitespace-nowrap">Direct Order #{{ $order->id }}</span>
                                    <span class="rounded px-2 py-0.5 text-[10px] font-bold uppercase whitespace-nowrap {{ $orderNeedsCourier ? 'bg-sky-100 text-sky-900' : 'bg-emerald-200/80 text-emerald-950' }}">
                                        {{ $order->handoverSummaryLabel() }}
                                    </span>
                                    <span class="rounded px-2 py-0.5 text-[10px] font-bold uppercase whitespace-nowrap {{ $orderPayBadgeClass }}">
                                        {{ $orderPayBadgeText }}
                                    </span>
                                    @if($installQuoteStatus === 'REQUESTED')
                                        <span class="rounded bg-amber-100 border border-amber-300 text-amber-900 px-2 py-0.5 text-[10px] font-bold uppercase whitespace-nowrap">
                                            Installation Quote Needed ({{ max(1, $quotedInstallQty) }} qty)
                                        </span>
                                    @elseif($installQuoteStatus === 'QUOTED')
                                        <span class="rounded bg-amber-100 border border-amber-300 text-amber-900 px-2 py-0.5 text-[10px] font-bold uppercase whitespace-nowrap">
                                            Awaiting Customer Choice
                                        </span>
                                    @elseif($installQuoteStatus === 'UNAVAILABLE')
                                        <span class="rounded bg-rose-100 border border-rose-300 text-rose-800 px-2 py-0.5 text-[10px] font-bold uppercase whitespace-nowrap">
                                            Installation Declined • Awaiting Customer
                                        </span>
                                    @endif
                                    <span class="text-[11px] font-bold text-[var(--accent-dark)] break-words">
                                        {{ $order->requestedShop->name ?? 'Assigned Workshop' }}{{ optional($order->requestedShop)->display_branch_tag ? ' [' . $order->requestedShop->display_branch_tag . ']' : '' }}
                                    </span>
                                    <a href="{{ route('requests.track', $order->id) }}" class="text-[11px] font-semibold text-[var(--accent-dark)] underline whitespace-nowrap">View Order</a>
                                </div>
                                <h4 class="font-bold text-sm text-[var(--foreground)] mt-1 break-words">{{ $order->title }}</h4>
                                <p class="text-[var(--muted-foreground)] break-words">
                                    Customer: {{ $order->customer->name ?? 'Meramot Customer' }}
                                    @if($orderNeedsCourier)
                                        • {{ $order->pickup_address ?? 'Dhaka' }} • {{ strtoupper((string) ($order->delivery_type ?? 'REGULAR')) === 'EXPRESS' ? 'Express Courier' : 'Standard Courier' }}
                                    @else
                                        • {{ $order->handoverSummaryLabel() }} (৳0 Courier)
                                    @endif
                                </p>

                                @if(!empty($orderQuoteItems))
                                    <ul class="mt-2 space-y-1 rounded-lg border border-[var(--border)] bg-white/80 dark:bg-[var(--card)] px-3 py-2 text-[11px]">
                                        @foreach($orderQuoteItems as $qItem)
                                            @php
                                                $qQty = max(1, (int) ($qItem['quantity'] ?? 1));
                                                $qUnit = (float) ($qItem['price'] ?? $qItem['unit_price'] ?? 0);
                                                $qTitle = $qItem['title'] ?? $qItem['name'] ?? 'Item';
                                                $qSpec = trim((string) ($qItem['spec_name'] ?? ''));
                                            @endphp
                                            <li class="flex flex-wrap items-center justify-between gap-2 text-[var(--foreground)]">
                                                <div class="flex flex-wrap items-center gap-1.5 min-w-0">
                                                    <span class="font-semibold">{{ $qTitle }}</span>
                                                    @if($qSpec !== '')
                                                        <span class="rounded border border-[var(--border)] bg-[var(--mint-100)] px-1.5 py-0.5 text-[10px] font-bold text-[var(--accent-dark)]">{{ $qSpec }}</span>
                                                    @endif
                                                    <span class="text-[var(--muted-foreground)]">&times; {{ $qQty }}</span>
                                                </div>
                                                <span class="font-mono font-semibold tabular-nums whitespace-nowrap">
                                                    {{ $qQty }} &times; ৳{{ number_format($qUnit, 2) }}
                                                </span>
                                            </li>
                                        @endforeach
                                    </ul>
                                @endif

                                @if($customerProblemNote !== '')
                                    <p class="mt-2 rounded-lg border border-amber-200 bg-amber-50/80 dark:bg-[var(--card)] px-3 py-1.5 text-[11px] text-[var(--foreground)] break-words">
                                        <strong class="text-amber-900 dark:text-amber-300">Customer Note:</strong> {{ $customerProblemNote }}
                                    </p>
                                @endif

                                <div class="mt-1.5 flex flex-wrap items-center gap-x-3 gap-y-0.5 tabular-nums">
                                    <span class="font-semibold text-[var(--accent-dark)] text-sm">Workshop Earning: ৳{{ number_format($orderPricing['items_subtotal'], 2) }}</span>
                                    <span class="text-[11px] text-[var(--muted-foreground)]">Customer Total: ৳{{ number_format($orderPricing['total_payable'], 2) }}</span>
                                </div>
                            </div>
                            <div class="grid grid-cols-2 sm:flex sm:flex-wrap items-center gap-2 shrink-0 w-full sm:w-auto">
                                @if(!in_array($installQuoteStatus, ['REQUESTED', 'QUOTED', 'UNAVAILABLE'], true))
                                    <form method="POST" action="{{ route('vendor.direct-orders.respond', $order->id) }}" class="w-full sm:w-auto">
                                        @csrf
                                        <input type="hidden" name="decision" value="accept">
                                        <button type="submit" class="w-full sm:w-auto rounded-md bg-[var(--accent-dark)] text-[var(--accent-foreground)] font-bold px-3 sm:px-4 py-2 hover:opacity-90 shadow-sm transition whitespace-nowrap text-[11px] sm:text-xs">
                                            @if($isPurePart && $hasReturnCourier)
                                                Confirm Spare Parts Order
                                            @elseif($isPurePart)
                                                Accept Store Pickup Order
                                            @elseif($hasPickupCourier)
                                                Accept &amp; Dispatch Rider
                                            @elseif($order->resolvedPickupMethod() === 'NONE' && $hasReturnCourier)
                                                Accept &amp; Dispatch Delivery
                                            @else
                                                Accept Repair Booking
                                            @endif
                                        </button>
                                    </form>
                                @endif
                                <form method="POST" action="{{ route('vendor.direct-orders.respond', $order->id) }}" class="w-full sm:w-auto">
                                    @csrf
                                    <input type="hidden" name="decision" value="decline">
                                    <button type="submit" class="w-full sm:w-auto rounded-md border border-rose-300 bg-white text-rose-700 font-bold px-3 sm:px-4 py-2 hover:bg-rose-50 transition whitespace-nowrap text-[11px] sm:text-xs">
                                        Decline Order
                                    </button>
                                </form>
                            </div>
                        </div>

                        @if(in_array($installQuoteStatus, ['REQUESTED', 'QUOTED'], true))
                            <div class="rounded-lg border border-amber-300 bg-white/95 dark:bg-[var(--card)] p-3 space-y-2">
                                @if($installQuoteStatus === 'QUOTED')
                                    <p class="text-[11px] font-semibold text-amber-950 dark:text-amber-300">
                                        Quoted +৳{{ number_format((float) ($orderPricing['quoted_installation_subtotal'] ?? 0), 2) }} installation — waiting for customer to proceed with quote or part-only. You can revise the quote below:
                                    </p>
                                @else
                                    <p class="text-[11px] font-bold text-amber-950 dark:text-amber-300">
                                        Customer requested workshop installation for {{ max(1, $quotedInstallQty) }} {{ Str::plural('unit', max(1, $quotedInstallQty)) }}. Set a quote price per quantity or decline installation:
                                    </p>
                                @endif
                                <div class="flex flex-wrap items-center gap-2">
                                    <form method="POST" action="{{ route('vendor.direct-orders.installation-quote', $order->id) }}" class="flex flex-wrap items-center gap-2 flex-1 min-w-[260px]">
                                        @csrf
                                        <input type="hidden" name="quote_action" value="quote">
                                        <input
                                            type="number"
                                            name="fee_per_unit"
                                            min="1"
                                            step="1"
                                            required
                                            value="{{ $existingQuoteFeePerUnit !== null && $existingQuoteFeePerUnit > 0 ? $existingQuoteFeePerUnit : '' }}"
                                            placeholder="৳ per qty"
                                            class="w-28 rounded border border-[var(--border)] bg-[var(--mint-50)] px-2.5 py-1.5 font-semibold text-[var(--foreground)] outline-none"
                                        >
                                        <input
                                            type="text"
                                            name="note"
                                            maxlength="400"
                                            placeholder="Optional note (e.g. includes thermal paste)"
                                            class="flex-1 min-w-[160px] rounded border border-[var(--border)] bg-[var(--mint-50)] px-2.5 py-1.5 text-[var(--foreground)] outline-none"
                                        >
                                        <button type="submit" class="rounded-md bg-[var(--accent-dark)] px-3.5 py-1.5 text-[11px] font-bold text-[var(--accent-foreground)] hover:opacity-90 transition whitespace-nowrap">
                                            {{ $installQuoteStatus === 'QUOTED' ? 'Revise Quote' : 'Send Quote' }}
                                        </button>
                                    </form>
                                    <form method="POST" action="{{ route('vendor.direct-orders.installation-quote', $order->id) }}">
                                        @csrf
                                        <input type="hidden" name="quote_action" value="unavailable">
                                        <button type="submit" class="rounded-md border border-amber-400 bg-amber-50 px-3 py-1.5 text-[11px] font-bold text-amber-950 hover:bg-amber-100 transition whitespace-nowrap">
                                            Don't Offer Installation
                                        </button>
                                    </form>
                                </div>
                            </div>
                        @endif
                    </div>
                @empty
                    <div class="rounded-lg border border-[var(--border)] bg-[var(--mint-100)]/40 py-8 text-center text-[var(--muted-foreground)]">
                        No pending direct orders for this branch.
                    </div>
                @endforelse
            </div>
        </div>
    </div>

    <!-- ── TAB 4: ORDERS & REPAIR JOBS (Separated Spare Parts E-Commerce + Bench Jobs) ── -->
    <div x-show="activeTab === 'assigned_jobs'" x-cloak class="space-y-5">
        @php
            $spOrdersList = $sparePartOrders ?? collect();
            $spOrdersIsPaginator = method_exists($spOrdersList, 'links') && method_exists($spOrdersList, 'hasPages');
            $spOrdersTotal = $spOrdersIsPaginator && method_exists($spOrdersList, 'total') ? $spOrdersList->total() : $spOrdersList->count();
            $activeJobsIsPaginator = isset($activeJobs) && method_exists($activeJobs, 'links') && method_exists($activeJobs, 'hasPages');
        @endphp

        <!-- Section A: Pure Spare Parts Orders (E-Commerce Workflow) -->
        <div class="meramot-card p-3.5 sm:p-6 shadow-sm space-y-4" x-data="{ spOrderQ: '', spOrderStatus: 'all' }">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h3 class="font-bold text-base text-[var(--foreground)] flex items-center gap-2">
                        <i class="fa-solid fa-boxes-stacked text-[var(--accent-dark)]"></i>
                        <span>Spare Parts Orders</span>
                    </h3>
                    <p class="text-xs text-[var(--muted-foreground)]">Pack orders, hand off to courier or notify for store pickup, and confirm counter cash before closing.</p>
                </div>
                <span class="rounded bg-[var(--mint-100)] border border-[var(--border)] px-3 py-1 text-[11px] font-bold text-[var(--accent-dark)]">
                    {{ $spOrdersTotal }} Order{{ $spOrdersTotal === 1 ? '' : 's' }}
                </span>
            </div>
            @if($spOrdersTotal > 0)
                <div class="flex flex-col sm:flex-row sm:items-center gap-2 rounded-lg border border-[var(--border)] bg-[var(--mint-50)]/70 p-2.5 text-xs">
                    <div class="relative flex-1 min-w-0">
                        <i class="fa-solid fa-magnifying-glass absolute left-3 top-1/2 -translate-y-1/2 text-[11px] text-[var(--muted-foreground)]"></i>
                        <input type="text"
                               x-model="spOrderQ"
                               placeholder="Search spare parts orders by #ID, item, or customer..."
                               class="w-full min-h-[40px] sm:min-h-[34px] rounded-md border border-[var(--border)] bg-white pl-8 pr-8 py-1.5 text-xs text-[var(--foreground)] outline-none">
                        <button type="button"
                                x-show="spOrderQ.trim().length > 0"
                                x-cloak
                                @click="spOrderQ = ''"
                                aria-label="Clear spare parts order filter"
                                class="absolute right-2 top-1/2 -translate-y-1/2 h-6 w-6 rounded text-xs text-[var(--muted-foreground)] hover:text-[var(--foreground)] cursor-pointer">✕</button>
                    </div>
                    <div class="flex flex-wrap items-center gap-1.5 shrink-0">
                        <select x-model="spOrderStatus" class="min-h-[40px] sm:min-h-[34px] rounded-md border border-[var(--border)] bg-white px-2.5 py-1.5 text-xs font-semibold text-[var(--foreground)] outline-none">
                            <option value="all">All Statuses</option>
                            <option value="active">Active</option>
                            <option value="completed">Completed</option>
                        </select>
                        <button type="button"
                                x-show="spOrderQ.trim().length > 0 || spOrderStatus !== 'all'"
                                x-cloak
                                @click="spOrderQ = ''; spOrderStatus = 'all'"
                                class="min-h-[40px] sm:min-h-[34px] rounded-md border border-rose-300 bg-rose-50 px-3 py-1.5 text-xs font-bold text-rose-700 hover:bg-rose-100 transition">
                            Reset
                        </button>
                    </div>
                </div>
            @endif

            <div class="divide-y divide-[var(--border)] text-xs">
                @forelse($spOrdersList as $spOrder)
                    @php
                        $spReq = $spOrder->repairRequest;
                        $spHasReturnCourier = $spReq?->hasReturnCourierLeg() ?? false;
                        $spPricing = $spReq ? \App\Services\OrderPricingEngine::forRepairRequest($spReq) : null;
                        $spPayCtx = $spReq ? \App\Services\OrderWorkflowResolver::resolvePaymentContext($spReq, $spPricing) : null;
                        $spStatusUpper = strtoupper((string) ($spReq?->status ?? $spOrder->status ?? 'ASSIGNED'));
                        $spJobStatusUpper = strtoupper((string) ($spOrder->status ?? 'ASSIGNED'));
                        $spDeliveries = $spReq?->deliveryJobs?->sortBy('id') ?? collect();
                        $spActiveDelivery = $spDeliveries->first(fn ($d) => in_array(strtoupper((string) $d->status), ['PENDING', 'SCHEDULED', 'DISPATCHED', 'PICKED_UP', 'IN_TRANSIT'], true));
                        $spOutboundTrip = $spDeliveries->first(fn ($d) => strtoupper((string) $d->direction) === 'TO_CUSTOMER');
                        $spItems = !empty($spPricing['quote_items'])
                            ? $spPricing['quote_items']
                            : (is_array($spOrder->final_quote_items) ? $spOrder->final_quote_items : []);
                        $spEarning = $spPricing ? round((float) $spPricing['items_subtotal'], 2) : round((float) ($spOrder->final_quoted_amount ?? 0), 2);
                        $spRequiresCounterCash = !$spHasReturnCourier && (bool) ($spPayCtx['requires_counter_cash_collection'] ?? false);

                        if ($spPayCtx && $spPayCtx['is_paid']) {
                            $spPayBadgeClass = 'bg-emerald-100 border border-emerald-300 text-emerald-900';
                            $spPayBadgeText = strtoupper((string) ($spPayCtx['paid_txn']?->payment_method ?? '')) === 'CASH' ? 'PAID (CASH)' : 'PAID ONLINE';
                        } elseif ($spRequiresCounterCash) {
                            $spPayBadgeClass = 'bg-amber-100 border border-amber-300 text-amber-950';
                            $spPayBadgeText = 'COLLECT ৳' . number_format($spPayCtx['total_payable'], 2) . ' CASH AT COUNTER';
                        } elseif ($spPayCtx && $spPayCtx['requires_rider_cod_collection']) {
                            $spPayBadgeClass = 'bg-amber-100 border border-amber-300 text-amber-950';
                            $spPayBadgeText = 'COD VIA RIDER (৳' . number_format($spPayCtx['total_payable'], 2) . ')';
                        } else {
                            $spPayBadgeClass = 'bg-slate-100 border border-slate-300 text-slate-800';
                            $spPayBadgeText = strtoupper((string) ($spPayCtx['payment_badge_text'] ?? 'PENDING'));
                        }

                        $spCanPack = in_array($spStatusUpper, ['ASSIGNED', 'CONFIRMED', 'ACCEPTED', 'PACKING', 'PENDING'], true)
                            && in_array($spJobStatusUpper, ['ASSIGNED', 'CONFIRMED', 'ACCEPTED', 'PACKING', 'AT_SHOP'], true);
                        $spCanComplete = $spStatusUpper !== 'COMPLETED'
                            && $spJobStatusUpper !== 'COMPLETED'
                            && !$spActiveDelivery
                            && !$spCanPack;
                    @endphp
                    <div x-show="(!spOrderQ.trim() || @js(strtolower('#' . ($spReq?->id ?? $spOrder->id) . ' ' . ($spReq?->title ?? '') . ' ' . ($spReq?->customer?->name ?? ''))).includes(spOrderQ.trim().toLowerCase())) && (spOrderStatus === 'all' || (spOrderStatus === 'completed' && {{ $spStatusUpper === 'COMPLETED' ? 'true' : 'false' }}) || (spOrderStatus === 'active' && {{ $spStatusUpper !== 'COMPLETED' ? 'true' : 'false' }}))"
                         class="py-4 space-y-3">
                        <div class="flex flex-col lg:flex-row lg:items-start justify-between gap-4">
                            <div class="min-w-0 flex-1 space-y-1.5">
                                <div class="flex flex-wrap items-center gap-2">
                                    <span class="break-words font-bold text-sm text-[var(--foreground)]">
                                        Order #{{ $spReq?->id ?? $spOrder->id }}: {{ $spReq?->title ?? 'Spare Parts Order' }}
                                    </span>
                                    <span class="rounded bg-[var(--mint-100)] text-[var(--accent-dark)] border border-[var(--border)] font-bold text-[10px] px-2.5 py-0.5 uppercase">
                                        {{ $spStatusUpper }}
                                    </span>
                                    <span class="rounded px-2 py-0.5 text-[10px] font-bold uppercase {{ $spHasReturnCourier ? 'bg-sky-100 text-sky-900 border border-sky-200' : 'bg-emerald-200/80 text-emerald-950' }}">
                                        {{ $spHasReturnCourier ? 'Courier Delivery' : 'Store Pickup' }}
                                    </span>
                                    <span class="rounded px-2 py-0.5 text-[10px] font-bold uppercase {{ $spPayBadgeClass }}">
                                        {{ $spPayBadgeText }}
                                    </span>
                                    @if($spOrder->shop?->display_branch_tag)
                                        <span class="rounded bg-emerald-800 text-white font-bold text-[10px] px-2 py-0.5">
                                            {{ $spOrder->shop->display_branch_tag }}
                                        </span>
                                    @endif
                                </div>

                                <p class="text-xs text-[var(--muted-foreground)] break-words">
                                    Customer: {{ $spReq?->customer?->name ?? 'Meramot Customer' }}
                                    • Store Earning: <strong>৳{{ number_format($spEarning, 2) }}</strong>
                                    @if($spPricing)
                                        • Customer Total: <strong>৳{{ number_format($spPricing['total_payable'], 2) }}</strong>
                                    @endif
                                    @if($spReq)
                                        • <a href="{{ route('requests.track', $spReq->id) }}" class="font-bold text-[var(--accent-dark)] hover:underline">Track Order #{{ $spReq->id }} &rarr;</a>
                                    @endif
                                </p>

                                @if(!empty($spItems))
                                    <ul class="mt-1.5 space-y-1 rounded-lg border border-[var(--border)] bg-[var(--mint-100)]/45 px-3 py-2 text-[11px]">
                                        @foreach($spItems as $it)
                                            @php
                                                $itQty = max(1, (int) ($it['quantity'] ?? 1));
                                                $itUnit = (float) ($it['price'] ?? $it['unit_price'] ?? 0);
                                                $itTitle = $it['title'] ?? $it['name'] ?? 'Spare Part';
                                                $itSpec = trim((string) ($it['spec_name'] ?? ''));
                                            @endphp
                                            <li class="flex flex-wrap items-center justify-between gap-2 text-[var(--foreground)]">
                                                <div class="flex flex-wrap items-center gap-1.5 min-w-0">
                                                    <span class="font-semibold">{{ $itTitle }}</span>
                                                    @if($itSpec !== '')
                                                        <span class="rounded border border-[var(--border)] bg-white dark:bg-[var(--card)] px-1.5 py-0.5 text-[10px] font-bold text-[var(--accent-dark)]">{{ $itSpec }}</span>
                                                    @endif
                                                </div>
                                                <span class="font-mono font-semibold tabular-nums whitespace-nowrap">
                                                    {{ $itQty }} &times; ৳{{ number_format($itUnit, 2) }} = <strong>৳{{ number_format($itQty * $itUnit, 2) }}</strong>
                                                </span>
                                            </li>
                                        @endforeach
                                    </ul>
                                @endif
                            </div>

                            <div class="flex flex-col items-stretch sm:items-end gap-2 shrink-0 w-full lg:w-auto lg:min-w-[260px]">
                                @if($spStatusUpper === 'COMPLETED' || $spJobStatusUpper === 'COMPLETED')
                                    <span class="inline-flex items-center justify-center gap-1.5 rounded-md border border-emerald-300 bg-emerald-100 px-3.5 py-2 text-[11px] font-bold text-emerald-900">
                                        <i class="fa-solid fa-circle-check"></i> Completed &amp; Handed Over
                                    </span>
                                @elseif($spCanPack)
                                    <form method="POST" action="{{ route('vendor.jobs.status', $spOrder->id) }}" class="w-full">
                                        @csrf
                                        <input type="hidden" name="status" value="{{ $spHasReturnCourier ? 'READY_FOR_DISPATCH' : 'READY_FOR_PICKUP' }}">
                                        <button type="submit" class="w-full rounded-md bg-[var(--accent-dark)] px-4 py-2 text-xs font-bold text-[var(--accent-foreground)] hover:opacity-90 transition whitespace-nowrap">
                                            {{ $spHasReturnCourier ? 'Packed & Ready for Courier' : 'Ready for Store Pickup' }}
                                        </button>
                                    </form>
                                @elseif($spActiveDelivery)
                                    <span class="inline-flex items-center justify-center gap-1.5 rounded-md border border-sky-200 bg-sky-50 px-3.5 py-2 text-[11px] font-bold text-sky-900">
                                        <i class="fa-solid fa-truck-fast"></i> With Courier ({{ $spActiveDelivery->milestone_label }})
                                    </span>
                                @elseif($spCanComplete)
                                    <form method="POST" action="{{ route('vendor.jobs.status', $spOrder->id) }}" class="w-full space-y-2 rounded-lg border border-[var(--border)] bg-[var(--mint-100)]/50 p-3">
                                        @csrf
                                        <input type="hidden" name="status" value="COMPLETED">
                                        @if($spRequiresCounterCash)
                                            <input type="hidden" name="enforce_cod_gate" value="1">
                                            <label class="flex items-start gap-2 rounded-lg border border-amber-300 bg-amber-50 px-2.5 py-2 text-[11px] font-semibold text-amber-950 cursor-pointer">
                                                <input type="checkbox" name="cod_cash_collected" value="1" required class="mt-0.5 h-4 w-4 rounded accent-amber-700 shrink-0">
                                                <span>Cash collected at counter (৳{{ number_format((float) ($spPayCtx['total_payable'] ?? 0), 2) }})</span>
                                            </label>
                                            <input
                                                type="text"
                                                name="pickup_code"
                                                maxlength="12"
                                                placeholder="Pickup code (optional)"
                                                class="w-full rounded-lg border border-[var(--border)] bg-white dark:bg-[var(--card)] px-2.5 py-1.5 text-[11px] font-mono text-[var(--foreground)] outline-none"
                                            >
                                        @endif
                                        <button type="submit" class="w-full rounded-md bg-[var(--accent-dark)] px-4 py-2 text-xs font-bold text-[var(--accent-foreground)] hover:opacity-90 transition whitespace-nowrap">
                                            Complete &amp; Hand Over
                                        </button>
                                    </form>
                                @endif
                            </div>
                        </div>

                        @if($spOutboundTrip)
                            @php
                                $spTripStatus = strtoupper((string) $spOutboundTrip->status);
                                $spReleaseCode = in_array($spTripStatus, ['PENDING', 'SCHEDULED', 'DISPATCHED'], true) ? $spOutboundTrip->pickup_otp : null;
                                $spTripIsActive = in_array($spTripStatus, ['PENDING', 'SCHEDULED', 'DISPATCHED', 'PICKED_UP', 'IN_TRANSIT'], true);
                            @endphp
                            <div class="rounded-xl border border-[var(--border)] bg-[var(--mint-100)]/55 p-3 flex flex-wrap items-center justify-between gap-2 text-[11px]">
                                <div class="flex flex-wrap items-center gap-2 min-w-0">
                                    <span class="rounded bg-white dark:bg-[var(--card)] border border-[var(--border)] px-2 py-0.5 font-bold text-[var(--accent-dark)]">Parts Courier</span>
                                    <span class="font-bold text-[var(--foreground)]">{{ $spOutboundTrip->milestone_label }}</span>
                                    @if($spOutboundTrip->rider_name || $spOutboundTrip->deliveryAgent?->user?->name)
                                        <span class="text-[var(--muted-foreground)]">&bull; {{ $spOutboundTrip->rider_name ?? $spOutboundTrip->deliveryAgent?->user?->name }}</span>
                                    @endif
                                </div>
                                <div class="flex flex-wrap items-center gap-2">
                                    @if($spReleaseCode)
                                        <span class="rounded-lg border border-amber-300 bg-amber-50 px-2.5 py-0.5 font-mono font-bold text-amber-950">
                                            Store Release Code: {{ $spReleaseCode }}
                                        </span>
                                    @endif
                                    @if($spOutboundTrip->delivery_agent_id && $spTripIsActive)
                                        <a href="/support/rider-chat/{{ $spOutboundTrip->delivery_agent_id }}?delivery_job_id={{ $spOutboundTrip->id }}"
                                           class="inline-flex items-center gap-1.5 rounded-md bg-[var(--accent-dark)] px-3 py-1 text-[11px] font-bold text-[var(--accent-foreground)] hover:opacity-90 transition whitespace-nowrap">
                                            <i class="fa-solid fa-comments"></i>
                                            <span>Chat with Courier</span>
                                        </a>
                                    @endif
                                </div>
                            </div>
                        @elseif($spActiveDelivery && $spActiveDelivery->delivery_agent_id)
                            <div class="rounded-xl border border-[var(--border)] p-3 flex flex-wrap items-center justify-between gap-2 text-[11px]" style="background-color: color-mix(in srgb, var(--mint-100) 55%, transparent);">
                                <div class="flex flex-wrap items-center gap-2 min-w-0">
                                    <span class="rounded bg-white dark:bg-[var(--card)] border border-[var(--border)] px-2 py-0.5 font-bold text-[var(--accent-dark)]">Parts Courier</span>
                                    <span class="font-bold text-[var(--foreground)]">{{ $spActiveDelivery->milestone_label }}</span>
                                    @if($spActiveDelivery->rider_name || $spActiveDelivery->deliveryAgent?->user?->name)
                                        <span class="text-[var(--muted-foreground)]">&bull; {{ $spActiveDelivery->rider_name ?? $spActiveDelivery->deliveryAgent?->user?->name }}</span>
                                    @endif
                                </div>
                                <a href="/support/rider-chat/{{ $spActiveDelivery->delivery_agent_id }}?delivery_job_id={{ $spActiveDelivery->id }}"
                                   class="inline-flex items-center gap-1.5 rounded-md bg-[var(--accent-dark)] px-3 py-1 text-[11px] font-bold text-[var(--accent-foreground)] hover:opacity-90 transition whitespace-nowrap">
                                    <i class="fa-solid fa-comments"></i>
                                    <span>Chat with Courier</span>
                                </a>
                            </div>
                        @endif
                    </div>
                @empty
                    <div class="py-6 text-center text-[var(--muted-foreground)]">
                        No active spare parts orders in this branch right now.
                    </div>
                @endforelse
            </div>

            @if($spOrdersIsPaginator && $spOrdersList->hasPages())
                <div class="pt-2 border-t border-[var(--border)]">
                    {{ $spOrdersList->links() }}
                </div>
            @endif
        </div>

        <!-- Section B: Repair & Installation Jobs (Workshop Bench Workflow) -->
        <div class="meramot-card p-3.5 sm:p-6 shadow-sm" x-data="{ jobQ: '', jobStatus: 'all' }">
            <div class="flex flex-wrap items-center justify-between gap-2 mb-3">
                <div>
                    <h3 class="font-bold text-base text-[var(--foreground)]">Repair &amp; Installation Jobs</h3>
                    <p class="text-xs text-[var(--muted-foreground)]">Update bench status, issue diagnostic quotes on custom repairs, or mark jobs completed to settle workshop escrow.</p>
                </div>
            </div>
            @if(($activeJobs ?? collect())->isNotEmpty())
                <div class="mb-3 flex flex-col sm:flex-row sm:items-center gap-2 rounded-lg border border-[var(--border)] bg-[var(--mint-50)]/70 p-2.5 text-xs">
                    <div class="relative flex-1 min-w-0">
                        <i class="fa-solid fa-magnifying-glass absolute left-3 top-1/2 -translate-y-1/2 text-[11px] text-[var(--muted-foreground)]"></i>
                        <input type="text"
                               x-model="jobQ"
                               placeholder="Search bench jobs by #ID, device, or customer..."
                               class="w-full min-h-[40px] sm:min-h-[34px] rounded-md border border-[var(--border)] bg-white pl-8 pr-8 py-1.5 text-xs text-[var(--foreground)] outline-none">
                        <button type="button"
                                x-show="jobQ.trim().length > 0"
                                x-cloak
                                @click="jobQ = ''"
                                aria-label="Clear job filter"
                                class="absolute right-2 top-1/2 -translate-y-1/2 h-6 w-6 rounded text-xs text-[var(--muted-foreground)] hover:text-[var(--foreground)] cursor-pointer">✕</button>
                    </div>
                    <div class="flex flex-wrap items-center gap-1.5 shrink-0">
                        <select x-model="jobStatus" class="min-h-[40px] sm:min-h-[34px] rounded-md border border-[var(--border)] bg-white px-2.5 py-1.5 text-xs font-semibold text-[var(--foreground)] outline-none">
                            <option value="all">All Stages</option>
                            <option value="AT_SHOP">At Shop</option>
                            <option value="DIAGNOSING">Diagnosing</option>
                            <option value="WAITING_APPROVAL">Waiting Approval</option>
                            <option value="REPAIRING">Repairing</option>
                            <option value="RETURN_SCHEDULED">Ready / Return</option>
                            <option value="COMPLETED">Completed</option>
                        </select>
                        <button type="button"
                                x-show="jobQ.trim().length > 0 || jobStatus !== 'all'"
                                x-cloak
                                @click="jobQ = ''; jobStatus = 'all'"
                                class="min-h-[40px] sm:min-h-[34px] rounded-md border border-rose-300 bg-rose-50 px-3 py-1.5 text-xs font-bold text-rose-700 hover:bg-rose-100 transition">
                            Reset
                        </button>
                    </div>
                </div>
            @endif
            <div class="divide-y divide-[var(--border)] text-xs">
                @include('vendor.partials.quote-builder-script')
                @forelse($activeJobs ?? [] as $job)
                    @php
                        $jobArchetype = $job->repairRequest
                            ? \App\Services\OrderWorkflowResolver::resolveArchetype($job->repairRequest)
                            : \App\Services\OrderWorkflowResolver::ARCHETYPE_CUSTOM_REPAIR;
                        $isCustomRepair = $jobArchetype === \App\Services\OrderWorkflowResolver::ARCHETYPE_CUSTOM_REPAIR;
                        $jobHasReturnCourier = $job->repairRequest?->hasReturnCourierLeg() ?? true;
                        $initialSelectStatus = $job->status === 'READY_TO_RETURN' ? 'RETURN_SCHEDULED' : $job->status;
                        $jobDeliveries = $job->repairRequest?->deliveryJobs?->sortBy('id') ?? collect();
                        $resolvedJobParts = $job->resolvedPartsItems();
                        $resolvedJobPartsCost = $job->resolvedPartsCost();
                        $resolvedJobLaborCost = $job->resolvedLaborCost();
                        $resolvedJobHasWarranty = $job->hasWarrantyCoverage();
                        $resolvedJobWarrantyDays = $job->resolvedWarrantyDays();
                        $jobPricing = $job->repairRequest
                            ? \App\Services\OrderPricingEngine::forRepairRequest($job->repairRequest)
                            : null;
                        $jobPayCtx = $job->repairRequest
                            ? \App\Services\OrderWorkflowResolver::resolvePaymentContext($job->repairRequest, $jobPricing)
                            : null;
                        $jobRequiresCounterCash = !$jobHasReturnCourier && (bool) ($jobPayCtx['requires_counter_cash_collection'] ?? false);
                        if ($jobPayCtx && $jobPayCtx['is_paid']) {
                            $jobPayBadgeClass = 'bg-emerald-100 border border-emerald-300 text-emerald-900';
                            $jobPayBadgeText = strtoupper((string) ($jobPayCtx['paid_txn']?->payment_method ?? '')) === 'CASH' ? 'PAID (CASH)' : 'PAID ONLINE';
                        } elseif ($jobRequiresCounterCash) {
                            $jobPayBadgeClass = 'bg-amber-100 border border-amber-300 text-amber-950';
                            $jobPayBadgeText = 'COLLECT ৳' . number_format($jobPayCtx['total_payable'], 2) . ' CASH AT COUNTER';
                        } elseif ($jobPayCtx && $jobPayCtx['requires_rider_cod_collection']) {
                            $jobPayBadgeClass = 'bg-amber-100 border border-amber-300 text-amber-950';
                            $jobPayBadgeText = 'COD VIA RIDER (৳' . number_format($jobPayCtx['total_payable'], 2) . ')';
                        } else {
                            $jobPayBadgeClass = 'bg-slate-100 border border-slate-300 text-slate-800';
                            $jobPayBadgeText = strtoupper((string) ($jobPayCtx['payment_badge_text'] ?? 'AWAITING QUOTE'));
                        }
                        $jobWorkshopEarning = $jobPricing
                            ? round((float) $jobPricing['items_subtotal'], 2)
                            : round((float) ($job->final_quoted_amount ?? ($resolvedJobPartsCost + $resolvedJobLaborCost)), 2);
                        $savedQuotePayload = [
                            'parts_items' => $resolvedJobParts,
                            'parts_cost' => $resolvedJobPartsCost,
                            'labor_cost' => $resolvedJobLaborCost,
                            'final_quoted_amount' => $jobWorkshopEarning,
                            'has_warranty' => $resolvedJobHasWarranty,
                            'warranty_days' => $resolvedJobWarrantyDays,
                            'diagnosis_notes' => (string) ($job->diagnosis_notes ?? ''),
                        ];
                    @endphp
                    <div
                        class="py-4 space-y-3"
                        x-show="(!jobQ.trim() || @js(strtolower('#' . $job->id . ' ' . ($job->repairRequest?->brand ?? '') . ' ' . ($job->repairRequest?->model_name ?? '') . ' ' . ($job->repairRequest?->title ?? '') . ' ' . ($job->repairRequest?->customer?->name ?? ''))).includes(jobQ.trim().toLowerCase())) && (jobStatus === 'all' || jobStatus === @js($initialSelectStatus))"
                        x-data="window.meramotJobQuoteForm({
                            initialStatus: @js($initialSelectStatus),
                            openInitially: @js($isCustomRepair && $initialSelectStatus === 'WAITING_APPROVAL'),
                            savedQuote: @js($savedQuotePayload)
                        })"
                    >
                        <form method="POST" action="{{ route('vendor.jobs.status', $job->id) }}" class="space-y-3">
                            @csrf
                            <div class="flex flex-col lg:flex-row lg:items-start justify-between gap-4">
                                <div class="min-w-0 flex-1 space-y-1.5">
                                    <div class="flex flex-wrap items-center gap-2">
                                        <span class="break-words font-bold text-sm text-[var(--foreground)]">
                                            Job #{{ $job->id }}: {{ $job->repairRequest?->brand }} {{ $job->repairRequest?->model_name }} — {{ $job->repairRequest?->title ?? 'Hardware Service' }}
                                        </span>
                                        <span class="rounded bg-[var(--mint-100)] text-[var(--accent-dark)] border border-[var(--border)] font-bold text-[10px] px-2.5 py-0.5">
                                            {{ $job->status }}
                                        </span>
                                        <span class="rounded px-2 py-0.5 text-[10px] font-bold uppercase {{ $jobPayBadgeClass }}">
                                            {{ $jobPayBadgeText }}
                                        </span>
                                        @if($job->shop?->display_branch_tag)
                                            <span class="rounded bg-emerald-800 text-white font-bold text-[10px] px-2 py-0.5">
                                                {{ $job->shop->display_branch_tag }}
                                            </span>
                                        @endif
                                    </div>

                                    <p class="text-xs text-[var(--muted-foreground)] break-words">
                                        Customer: {{ $job->repairRequest?->customer?->name ?? 'Meramot Customer' }}
                                        • Workshop Earning: <strong>৳{{ number_format($jobWorkshopEarning, 2) }}</strong>
                                        @if($jobPricing)
                                            • Customer Total: <strong>৳{{ number_format($jobPricing['total_payable'], 2) }}</strong>
                                        @endif
                                        @if($job->repairRequest)
                                            • <a href="{{ route('requests.track', $job->repairRequest->id) }}" class="font-bold text-[var(--accent-dark)] hover:underline">Track Ticket #{{ $job->repairRequest->id }} &rarr;</a>
                                        @endif
                                    </p>

                                    <!-- Saved Itemized Quote & Per-Part Warranty Preview Strip -->
                                    @php
                                        $resolvedJobWarrantySummary = \App\Models\Bid::formatPartsWarrantySummary($resolvedJobParts, $resolvedJobHasWarranty, $resolvedJobWarrantyDays);
                                    @endphp
                                    <div class="flex flex-wrap items-center gap-1.5 pt-0.5 text-[11px]">
                                        @foreach($resolvedJobParts as $pIdx => $pRow)
                                            @php
                                                $pRowDays = (int) ($pRow['warranty_days'] ?? 0);
                                                $pRowWarranty = (bool) ($pRow['has_warranty'] ?? ($pRowDays > 0)) && $pRowDays > 0;
                                            @endphp
                                            <span class="inline-flex flex-wrap items-center gap-1 rounded border border-[var(--border)] bg-[var(--mint-100)]/60 px-2.5 py-0.5 text-[var(--foreground)]">
                                                <strong class="text-[var(--accent-dark)]">{{ $pIdx + 1 }}.</strong>
                                                <span>{{ $pRow['name'] }}:</span>
                                                <strong>৳{{ number_format($pRow['cost'], 2) }}</strong>
                                                <span class="rounded px-1.5 py-0.5 text-[9px] font-bold {{ $pRowWarranty ? 'bg-emerald-100 text-emerald-900' : 'bg-[var(--card)] text-[var(--muted-foreground)]' }}">
                                                    {{ $pRowWarranty ? "{$pRowDays}d warranty" : 'No warranty' }}
                                                </span>
                                            </span>
                                        @endforeach
                                        <span class="inline-flex items-center gap-1 rounded border border-[var(--border)] bg-[var(--card)] px-2.5 py-0.5 text-[var(--foreground)]">
                                            Labor: <strong>৳{{ number_format($resolvedJobLaborCost, 2) }}</strong>
                                        </span>
                                        <span class="inline-flex items-center gap-1 rounded px-2.5 py-0.5 font-bold {{ $resolvedJobHasWarranty ? 'bg-emerald-100 text-emerald-900 border border-emerald-300' : 'bg-[var(--card)] text-[var(--muted-foreground)] border border-[var(--border)]' }}">
                                            <i class="{{ $resolvedJobHasWarranty ? 'fa-solid fa-shield-halved text-emerald-700' : 'fa-regular fa-circle-xmark' }}"></i>
                                            {{ $resolvedJobWarrantySummary }}
                                        </span>
                                    </div>
                                </div>

                                <div class="flex flex-col items-stretch gap-2 w-full lg:w-auto shrink-0">
                                    <div class="flex flex-wrap sm:flex-nowrap items-center gap-2 w-full lg:w-auto shrink-0">
                                        <select name="status" x-model="chosenStatus" class="w-full sm:w-auto min-w-0 max-w-full rounded-xl border border-[var(--border)] bg-[var(--mint-300)] p-2 font-bold text-xs outline-none">
                                            <option value="AT_SHOP">At Shop (Received)</option>
                                            <option value="DIAGNOSING">Diagnosing Bench</option>
                                            @if($isCustomRepair)
                                                <option value="WAITING_APPROVAL">Send Final Quote (Await Approval)</option>
                                            @endif
                                            <option value="REPAIRING">Repairing / Servicing</option>
                                            <option value="RETURN_SCHEDULED">{{ $jobHasReturnCourier ? 'Ready for Return Delivery (Dispatch Courier)' : 'Ready for Customer Pickup (At Shop)' }}</option>
                                            <option value="COMPLETED">Completed (Settle Ledger)</option>
                                        </select>

                                        @if($isCustomRepair)
                                            <button
                                                type="button"
                                                x-show="chosenStatus !== 'WAITING_APPROVAL'"
                                                @click="toggleQuoteEditor()"
                                                class="flex-1 sm:flex-initial rounded-md border border-[var(--border)] bg-[var(--mint-100)] px-3.5 py-2 text-xs font-bold text-[var(--accent-dark)] hover:bg-[var(--mint-200)] transition shrink-0 whitespace-nowrap"
                                                x-text="editingQuote ? 'Hide Quote Editor' : 'Edit Final Quote'"
                                            ></button>
                                        @endif

                                        <button type="submit" class="flex-1 sm:flex-initial rounded-md bg-[var(--accent-dark)] px-4 py-2 text-xs font-bold text-white hover:opacity-90 transition shrink-0 whitespace-nowrap">
                                            Save Status
                                        </button>
                                    </div>

                                    @if($jobRequiresCounterCash)
                                        <div x-show="chosenStatus === 'COMPLETED'" x-cloak class="rounded-lg border border-amber-300 bg-amber-50 p-2.5 space-y-2 text-[11px]">
                                            <input type="hidden" name="enforce_cod_gate" value="1">
                                            <label class="flex items-start gap-2 font-semibold text-amber-950 cursor-pointer">
                                                <input type="checkbox" name="cod_cash_collected" value="1" :required="chosenStatus === 'COMPLETED'" class="mt-0.5 h-4 w-4 rounded accent-amber-700 shrink-0">
                                                <span>Cash collected at counter (৳{{ number_format((float) ($jobPayCtx['total_payable'] ?? 0), 2) }})</span>
                                            </label>
                                            <input
                                                type="text"
                                                name="pickup_code"
                                                maxlength="12"
                                                placeholder="Pickup code (optional)"
                                                class="w-full rounded-lg border border-[var(--border)] bg-white dark:bg-[var(--card)] px-2.5 py-1.5 text-[11px] font-mono text-[var(--foreground)] outline-none"
                                            >
                                        </div>
                                    @endif
                                </div>
                            </div>

                            <!-- Collapsible Bench Quote 2 Builder (Only for Custom Repair Bids) -->
                            @if($isCustomRepair)
                            <template x-if="showQuoteBuilder">
                                <div class="rounded-lg border border-amber-400/80 bg-amber-50/70 dark:bg-[var(--mint-100)]/10 p-3.5 sm:p-4 space-y-3 text-xs">
                                    <div class="flex flex-wrap items-center justify-between gap-2">
                                        <div>
                                            <span class="text-[10px] font-bold uppercase tracking-wider text-amber-900 dark:text-amber-300">
                                                Bench Diagnosis — Final Quote Breakdown
                                            </span>
                                            <p class="text-[11px] text-[var(--muted-foreground)]">
                                                Update itemized replacement parts, bench labor, and customer warranty terms before saving.
                                            </p>
                                        </div>
                                        <div class="text-right">
                                            <span class="block text-[10px] font-bold uppercase text-[var(--muted-foreground)]">Final Bench Total</span>
                                            <span class="text-base font-bold text-[var(--accent-dark)]">৳<span x-text="formatMoney(totalQuote)">0.00</span></span>
                                        </div>
                                    </div>

                                    <div class="rounded-lg border border-amber-300/80 bg-white/80 dark:bg-[var(--card)] p-2.5 space-y-1.5">
                                        <div class="flex flex-wrap items-center gap-2">
                                            <input
                                                type="text"
                                                x-model="aiPrompt"
                                                placeholder="Describe parts, prices, labor & warranty for AI to draft this quote..."
                                                class="flex-1 min-w-[200px] rounded-lg border border-[var(--border)] bg-[var(--mint-100)]/40 px-2.5 py-1.5 text-[11px] text-[var(--foreground)] outline-none"
                                            >
                                            <button
                                                type="button"
                                                @click="generateAiQuote({{ (int) $job->id }}, {{ (int) ($job->repair_request_id ?? 0) }})"
                                                :disabled="aiLoading"
                                                class="shrink-0 rounded-md border border-[var(--accent-dark)] bg-white px-3 py-1.5 text-[11px] font-bold text-[var(--accent-dark)] hover:bg-[var(--mint-100)] disabled:opacity-50 transition"
                                                x-text="aiLoading ? 'Drafting...' : 'Draft Quote with AI'"
                                            ></button>
                                        </div>
                                        <div x-show="aiError" class="text-[10px] font-semibold text-rose-700" x-text="aiError"></div>
                                        <div x-show="aiSummary" class="text-[10px] text-[var(--muted-foreground)]" x-text="aiSummary"></div>
                                    </div>

                                    @include('vendor.partials.parts-and-warranty-fields', [
                                        'containerBg' => 'bg-white/80 dark:bg-[var(--card)]',
                                        'partFieldBg' => 'bg-[var(--mint-100)]/40 dark:bg-[var(--mint-300)]/20',
                                    ])

                                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-2.5">
                                        <div>
                                            <label class="block text-[10px] font-bold text-[var(--muted-foreground)] mb-1">Bench Labor (৳)</label>
                                            <input
                                                type="number"
                                                step="0.01"
                                                min="0"
                                                name="labor_cost"
                                                x-model="laborCost"
                                                onwheel="this.blur()"
                                                placeholder="900"
                                                class="w-full rounded-xl border border-amber-400/70 bg-white dark:bg-[var(--mint-300)] px-3 py-2 text-xs font-bold text-[var(--foreground)] outline-none"
                                            >
                                        </div>
                                        <div class="sm:col-span-2">
                                            <label class="block text-[10px] font-bold text-[var(--muted-foreground)] mb-1">Diagnosis Notes</label>
                                            <input
                                                type="text"
                                                name="diagnosis_notes"
                                                x-model="diagnosisNotes"
                                                placeholder="Bench findings & component health summary..."
                                                class="w-full rounded-xl border border-amber-400/70 bg-white dark:bg-[var(--mint-300)] px-3 py-2 text-xs text-[var(--foreground)] outline-none"
                                            >
                                        </div>
                                    </div>
                                    <input type="hidden" name="final_quoted_amount" :value="totalQuote.toFixed(2)">
                                </div>
                            </template>
                            @endif
                        </form>

                        @if($jobDeliveries->isNotEmpty())
                            <div class="rounded-xl border border-[var(--border)] bg-[var(--mint-100)]/55 p-3 space-y-2">
                                @foreach($jobDeliveries as $trip)
                                    @php
                                        $isReturn = strtoupper((string) $trip->direction) === 'TO_CUSTOMER';
                                        $tripStatus = strtoupper((string) $trip->status);
                                        $tripIsActive = in_array($tripStatus, ['PENDING', 'SCHEDULED', 'DISPATCHED', 'PICKED_UP', 'IN_TRANSIT'], true);
                                        $shopHandoverCode = !$isReturn
                                            ? ($tripStatus !== 'DELIVERED' ? $trip->dropoff_otp : null)
                                            : (in_array($tripStatus, ['PENDING', 'SCHEDULED', 'DISPATCHED'], true) ? $trip->pickup_otp : null);
                                    @endphp
                                    <div class="flex flex-wrap items-center justify-between gap-2 text-[11px]">
                                        <div class="flex flex-wrap items-center gap-2 min-w-0">
                                            <span class="rounded bg-white border border-[var(--border)] px-2 py-0.5 font-bold text-[var(--accent-dark)]">
                                                {{ $isReturn ? 'Return Courier' : 'Inbound Courier' }}
                                            </span>
                                            <span class="font-bold text-[var(--foreground)]">{{ $trip->milestone_label }}</span>
                                            @if($trip->rider_name || $trip->deliveryAgent?->user?->name)
                                                <span class="text-[var(--muted-foreground)]">&bull; {{ $trip->rider_name ?? $trip->deliveryAgent?->user?->name }}</span>
                                            @endif
                                        </div>
                                        <div class="flex flex-wrap items-center gap-2">
                                            @if($shopHandoverCode)
                                                <span class="rounded-lg border border-amber-300 bg-amber-50 px-2.5 py-0.5 font-mono font-bold text-amber-950">
                                                    {{ $isReturn ? 'Workshop Release Code:' : 'Workshop Check-In Code:' }} {{ $shopHandoverCode }}
                                                </span>
                                            @endif
                                            @if($trip->delivery_agent_id && $tripIsActive)
                                                <a href="/support/rider-chat/{{ $trip->delivery_agent_id }}?delivery_job_id={{ $trip->id }}"
                                                   class="inline-flex items-center gap-1.5 rounded-md bg-[var(--accent-dark)] px-3 py-1 text-[11px] font-bold text-[var(--accent-foreground)] hover:opacity-90 transition whitespace-nowrap">
                                                    <i class="fa-solid fa-comments"></i>
                                                    <span>Chat with Courier</span>
                                                </a>
                                            @endif
                                        </div>
                                    </div>
                                @endforeach
                            </div>
                        @endif
                    </div>
                @empty
                    <div class="py-8 text-center text-[var(--muted-foreground)]">
                        No assigned repair jobs in this branch queue right now.
                    </div>
                @endforelse
            </div>

            @if($activeJobsIsPaginator && $activeJobs->hasPages())
                <div class="pt-3 mt-2 border-t border-[var(--border)]">
                    {{ $activeJobs->links() }}
                </div>
            @endif
        </div>
    </div>

    <!-- ── TAB 6: EARNINGS & PAYOUTS (Feature R18) ── -->
    <div x-show="activeTab === 'payouts'" x-cloak class="space-y-4 sm:space-y-6">
        <div class="grid grid-cols-2 lg:grid-cols-5 gap-2.5 sm:gap-4 text-xs">
            <div class="rounded-lg border border-[var(--border)] bg-[var(--card)] p-3 sm:p-4 shadow-sm min-w-0">
                <p class="text-[10px] font-semibold uppercase tracking-wider text-[var(--muted-foreground)] leading-tight">Gross Customer Inflow</p>
                <p class="text-base sm:text-xl font-bold text-[var(--foreground)] mt-1 whitespace-nowrap">৳{{ number_format($branchMetrics['gross_inflow'] ?? 0, 2) }}</p>
            </div>
            <div class="rounded-lg border border-[var(--border)] bg-[var(--card)] p-3 sm:p-4 shadow-sm min-w-0">
                <p class="text-[10px] font-semibold uppercase tracking-wider text-[var(--muted-foreground)] leading-tight">Platform Service Fee</p>
                <p class="text-base sm:text-xl font-bold text-amber-800 mt-1 whitespace-nowrap">৳{{ number_format($branchMetrics['commission_deducted'] ?? 0, 2) }}</p>
            </div>
            <div class="rounded-lg border border-[var(--border)] bg-[var(--card)] p-3 sm:p-4 shadow-sm min-w-0">
                <p class="text-[10px] font-semibold uppercase tracking-wider text-[var(--muted-foreground)] leading-tight">100% Vendor Escrow Allocated</p>
                <p class="text-base sm:text-xl font-bold text-[var(--accent-dark)] mt-1 whitespace-nowrap">৳{{ number_format($branchMetrics['net_allocated'] ?? 0, 2) }}</p>
            </div>
            <div class="rounded-lg border border-[var(--border)] bg-[var(--card)] p-3 sm:p-4 shadow-sm min-w-0">
                <p class="text-[10px] font-semibold uppercase tracking-wider text-[var(--muted-foreground)] leading-tight">Already Disbursed</p>
                <p class="text-base sm:text-xl font-bold text-[var(--foreground)] mt-1 whitespace-nowrap">৳{{ number_format($branchMetrics['paid_out'] ?? 0, 2) }}</p>
            </div>
            <div class="col-span-2 lg:col-span-1 rounded-lg border border-emerald-400 bg-emerald-50 p-3 sm:p-4 shadow-sm min-w-0">
                <p class="text-[10px] font-semibold uppercase tracking-wider text-emerald-900 leading-tight">Available to Withdraw</p>
                <p class="text-lg sm:text-xl font-bold text-emerald-800 mt-1 whitespace-nowrap">৳{{ number_format($branchMetrics['available_to_request'] ?? 0, 2) }}</p>
            </div>
        </div>

        <div class="grid grid-cols-1 lg:grid-cols-12 gap-4 sm:gap-5 text-xs">
            <!-- Request Payout Form -->
            <div class="lg:col-span-6 rounded-lg border border-[var(--border)] bg-[var(--card)] p-4 sm:p-6 shadow-sm space-y-4">
                <div class="flex items-center justify-between gap-2">
                    <div>
                        <h2 class="text-base font-bold text-[var(--foreground)]">Request Net Escrow Withdrawal</h2>
                        <p class="text-[11px] text-[var(--muted-foreground)] mt-0.5">Withdraw 100% of your listed service &amp; spare part earnings to your registered MFS or bank account.</p>
                    </div>
                    <span class="rounded bg-[var(--mint-100)] border border-[var(--border)] px-3 py-1 text-[10px] font-bold text-[var(--accent-dark)]">100% Vendor Share</span>
                </div>

                <form method="POST" action="{{ route('vendor.payouts.request') }}" class="space-y-3">
                    @csrf
                    <div>
                        <label class="block font-bold text-[var(--foreground)] mb-1">Workshop Branch</label>
                        <select name="shop_id" class="w-full rounded-xl border border-[var(--border)] bg-white px-3.5 py-2.5 font-bold text-[var(--foreground)]">
                            @foreach($branches as $bShop)
                                <option value="{{ $bShop->id }}" @selected($activeBranch && $activeBranch->id === $bShop->id)>
                                    {{ $bShop->name }} ({{ $bShop->area }}, {{ $bShop->city }})
                                </option>
                            @endforeach
                        </select>
                    </div>
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label class="block font-bold text-[var(--foreground)] mb-1">Withdrawal Amount (৳)</label>
                            <input type="number" step="0.01" min="100" name="amount"
                                   value="{{ number_format(max(100, (float) ($branchMetrics['available_to_request'] ?? 0)), 2, '.', '') }}"
                                   class="w-full rounded-xl border border-[var(--border)] bg-white px-3.5 py-2.5 font-mono font-bold text-[var(--foreground)]">
                        </div>
                        <div>
                            <label class="block font-bold text-[var(--foreground)] mb-1">Channel</label>
                            <select name="payout_method" class="w-full rounded-xl border border-[var(--border)] bg-white px-3.5 py-2.5 font-bold text-[var(--foreground)]">
                                @foreach(['BKASH' => 'bKash Merchant/Personal', 'NAGAD' => 'Nagad', 'ROCKET' => 'Rocket', 'BANK' => 'BEFTN Bank Transfer'] as $mCode => $mLbl)
                                    <option value="{{ $mCode }}" @selected(($vendorProfile->payout_method ?? 'BKASH') === $mCode)>{{ $mLbl }}</option>
                                @endforeach
                            </select>
                        </div>
                    </div>
                    <div>
                        <label class="block font-bold text-[var(--foreground)] mb-1">Account / Wallet Number</label>
                        <input type="text" name="payout_account_number" required
                               value="{{ $vendorProfile->payout_account_number ?? $vendorProfile->phone ?? auth()->user()?->phone ?? '' }}"
                               placeholder="017XXXXXXXX or Bank Account Number"
                               class="w-full rounded-xl border border-[var(--border)] bg-white px-3.5 py-2.5 font-mono font-bold text-[var(--foreground)]">
                    </div>
                    <button type="submit" class="w-full rounded-md bg-[var(--accent-dark)] hover:opacity-90 text-[var(--accent-foreground)] py-3 px-5 font-bold transition shadow">
                        <i class="fa-solid fa-paper-plane mr-1"></i> Submit Payout Withdrawal Request
                    </button>
                </form>
            </div>

            <!-- Default Payout Account Settings -->
            <div class="lg:col-span-6 rounded-lg border border-[var(--border)] bg-[var(--card)] p-4 sm:p-6 shadow-sm space-y-4">
                <div>
                    <h2 class="text-base font-bold text-[var(--foreground)]">Saved Settlement Destination</h2>
                    <p class="text-[11px] text-[var(--muted-foreground)] mt-0.5">Used for automated batch settlements and direct withdrawals.</p>
                </div>

                <form method="POST" action="{{ route('vendor.payouts.settings') }}" class="space-y-3">
                    @csrf
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label class="block font-bold text-[var(--foreground)] mb-1">Default Method</label>
                            <select name="payout_method" class="w-full rounded-xl border border-[var(--border)] bg-white px-3 py-2.5 font-bold text-[var(--foreground)]">
                                @foreach(['BKASH' => 'bKash', 'NAGAD' => 'Nagad', 'ROCKET' => 'Rocket', 'BANK' => 'Bank BEFTN'] as $mCode => $mLbl)
                                    <option value="{{ $mCode }}" @selected(($vendorProfile->payout_method ?? 'BKASH') === $mCode)>{{ $mLbl }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div>
                            <label class="block font-bold text-[var(--foreground)] mb-1">Account Holder Name</label>
                            <input type="text" name="payout_account_name"
                                   value="{{ $vendorProfile->payout_account_name ?? auth()->user()?->name ?? '' }}"
                                   class="w-full rounded-xl border border-[var(--border)] bg-white px-3 py-2.5 font-semibold text-[var(--foreground)]">
                        </div>
                    </div>
                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                        <div>
                            <label class="block font-bold text-[var(--foreground)] mb-1">Wallet / Account No.</label>
                            <input type="text" name="payout_account_number" required
                                   value="{{ $vendorProfile->payout_account_number ?? $vendorProfile->phone ?? '' }}"
                                   class="w-full rounded-xl border border-[var(--border)] bg-white px-3 py-2.5 font-mono font-bold text-[var(--foreground)]">
                        </div>
                        <div>
                            <label class="block font-bold text-[var(--foreground)] mb-1">Bank Name (Optional)</label>
                            <input type="text" name="payout_bank_name" value="{{ $vendorProfile->payout_bank_name ?? '' }}" placeholder="BRAC / City Bank"
                                   class="w-full rounded-xl border border-[var(--border)] bg-white px-3 py-2.5 text-[var(--foreground)]">
                        </div>
                        <div>
                            <label class="block font-bold text-[var(--foreground)] mb-1">Branch (Optional)</label>
                            <input type="text" name="payout_branch_name" value="{{ $vendorProfile->payout_branch_name ?? '' }}" placeholder="Banani"
                                   class="w-full rounded-xl border border-[var(--border)] bg-white px-3 py-2.5 text-[var(--foreground)]">
                        </div>
                    </div>
                    <button type="submit" class="w-full rounded-md border border-[var(--accent-dark)] bg-[var(--mint-100)] hover:bg-[var(--mint-200)] py-2.5 px-5 font-bold text-[var(--accent-dark)] transition">
                        Save Settlement Destination
                    </button>
                </form>
            </div>
        </div>

        <!-- Workshop Payout History -->
        <div class="rounded-lg border border-[var(--border)] bg-[var(--card)] p-4 sm:p-6 shadow-sm space-y-3 text-xs">
            <h2 class="text-base font-bold text-[var(--foreground)]">Workshop Payout History</h2>
            <div class="overflow-x-auto">
                <table class="w-full text-left border-collapse">
                    <thead>
                        <tr class="border-b border-[var(--border)] text-[10px] font-bold uppercase text-[var(--muted-foreground)]">
                            <th class="py-2.5 pr-3">Reference</th>
                            <th class="py-2.5 pr-3">Branch</th>
                            <th class="py-2.5 pr-3">Destination</th>
                            <th class="py-2.5 pr-3">Status</th>
                            <th class="py-2.5 text-right">Net Amount</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-[var(--border)]">
                        @forelse($vendorPayoutHistory ?? [] as $vPyt)
                            <tr>
                                <td class="py-3 pr-3 font-mono font-bold text-[var(--foreground)]">
                                    {{ $vPyt->reference_code }}
                                    @if($vPyt->transaction_ref)
                                        <span class="block text-[10px] text-emerald-800">TXN: {{ $vPyt->transaction_ref }}</span>
                                    @endif
                                </td>
                                <td class="py-3 pr-3 font-semibold">{{ $vPyt->shop?->name ?? 'Workshop' }}</td>
                                <td class="py-3 pr-3">{{ $vPyt->payout_method ?? 'BKASH' }} • {{ $vPyt->payout_account ?? 'Default' }}</td>
                                <td class="py-3 pr-3">
                                    <span class="rounded px-2.5 py-0.5 text-[10px] font-semibold uppercase {{ strtoupper((string) $vPyt->status) === 'PAID' ? 'bg-emerald-100 text-emerald-900' : 'bg-amber-100 text-amber-900' }}">
                                        {{ $vPyt->status }}
                                    </span>
                                </td>
                                <td class="py-3 text-right font-mono font-bold text-[var(--accent-dark)]">৳{{ number_format((float) $vPyt->amount, 2) }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="5" class="py-6 text-center text-[var(--muted-foreground)]">No payout disbursements recorded for this branch scope yet.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <!-- ── TAB 6B: SERVICES & FIXED PACKAGE DEALS ── -->
    @include('vendor.partials.services-deals-tab')

    <!-- ── TAB 7: SPARE PARTS MARKETPLACE INVENTORY & OFFERS ── -->
    @include('vendor.partials.spare-parts-tab')

    <!-- ── TAB 8: VENDOR BRANCH & ALL-BRANCHES VOUCHERS ── -->
    @include('vendor.partials.vouchers-tab')

    <!-- ── Verify Phone Number SMS OTP Modal ── -->
    <div
        x-show="phoneModalOpen"
        x-cloak
        class="fixed inset-0 z-50 flex items-center justify-center bg-black/55 p-4"
        @keydown.escape.window="phoneModalOpen = false"
    >
        <div
            @click.away="phoneModalOpen = false"
            class="w-full max-w-md rounded-lg border border-[var(--border)] bg-[var(--card)] p-6 shadow-2xl space-y-4"
        >
            <div class="flex items-center justify-between">
                <h3 class="text-base font-bold text-[var(--foreground)]">Verify Phone Number</h3>
                <button type="button" @click="phoneModalOpen = false" class="text-[var(--muted-foreground)] hover:text-[var(--foreground)]">
                    <i class="fa-solid fa-xmark text-base"></i>
                </button>
            </div>

            <div class="space-y-1.5 text-xs">
                <label class="block font-bold text-[var(--foreground)]">Bangladeshi Mobile Number</label>
                <input
                    type="text"
                    x-model="vendorPhone"
                    placeholder="01XXXXXXXXX"
                    class="w-full rounded-lg border border-[var(--border)] bg-white px-3.5 py-2.5 font-mono font-bold text-[var(--foreground)] focus:outline-none focus:ring-2 focus:ring-[var(--accent-dark)]"
                >
            </div>

            <template x-if="phoneOtpFeedback">
                <div class="rounded-lg border border-emerald-300 bg-emerald-50 px-3 py-2 text-xs font-semibold text-emerald-900" x-text="phoneOtpFeedback"></div>
            </template>

            <template x-if="phoneOtpError">
                <div class="rounded-lg border border-rose-300 bg-rose-50 px-3 py-2 text-xs font-semibold text-rose-800" x-text="phoneOtpError"></div>
            </template>

            <div x-show="!phoneOtpStepSent" class="pt-1">
                <button
                    type="button"
                    @click="sendPhoneOtp()"
                    :disabled="phoneOtpSending"
                    class="w-full rounded-full bg-[var(--accent-dark)] py-2.5 text-xs font-bold text-[var(--accent-foreground)] hover:opacity-90 disabled:opacity-50 transition"
                >
                    <span x-show="!phoneOtpSending">Send 6-Digit SMS Code</span>
                    <span x-show="phoneOtpSending">Sending SMS...</span>
                </button>
            </div>

            <div x-show="phoneOtpStepSent" class="space-y-3 pt-1">
                <div>
                    <label class="block text-xs font-bold text-[var(--foreground)] mb-1">Enter 6-Digit Code</label>
                    <input
                        type="text"
                        inputmode="numeric"
                        pattern="[0-9]*"
                        maxlength="6"
                        x-model="phoneOtpCode"
                        placeholder="000000"
                        class="w-full rounded-lg border-2 border-[var(--border)] bg-[var(--mint-100)] px-4 py-2.5 text-center font-mono text-base tracking-[0.35em] font-bold outline-none"
                    >
                </div>
                <div class="flex items-center gap-2">
                    <button
                        type="button"
                        @click="verifyPhoneOtp()"
                        :disabled="phoneOtpVerifying"
                        class="flex-1 rounded-full bg-[var(--accent-dark)] py-2.5 text-xs font-bold text-[var(--accent-foreground)] hover:opacity-90 disabled:opacity-50 transition"
                    >
                        <span x-show="!phoneOtpVerifying">Verify Phone</span>
                        <span x-show="phoneOtpVerifying">Verifying...</span>
                    </button>
                    <button
                        type="button"
                        @click="sendPhoneOtp()"
                        :disabled="phoneOtpSending"
                        class="rounded-md border border-[var(--border)] bg-[var(--mint-100)] px-4 py-2.5 text-xs font-bold text-[var(--foreground)] hover:bg-[var(--mint-200)] transition"
                    >
                        Resend
                    </button>
                </div>
            </div>
        </div>
    </div>

</div>
@endsection
