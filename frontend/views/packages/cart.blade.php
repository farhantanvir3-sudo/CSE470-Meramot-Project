@extends('layouts.app')

@section('title', (!empty($isSparePartCart) && empty($hasInstallationInCart)) ? 'Spare Parts Cart | Meramot' : 'Service Cart | Meramot')

{{-- ==========================================================================
     FEATURE R8: Unified Direct-Order & Quickmatch Cart Wizard
     Assigned Member: Shanid Sajjatuz Islam [23201465]
     Direct-Order Flow Merge: Farhan Tanvir [22299179]
     Client JS Relocated To: frontend/js/marketplace-client.js & geolocation-helper.js
     ========================================================================== --}}

@section('content')
@php
    $isRepairMode = isset($isRepairCart) ? (bool) $isRepairCart : empty($isSparePartCart);
    $isPureSparePartCart = !empty($isSparePartCart) && empty($hasInstallationInCart);
    $regCourierFee = (float) ($regularDeliveryFee ?? 80);
    $expCourierFee = (float) ($expressDeliveryFee ?? 150);
    $regLegFee = (float) ($regularLegFee ?? 40);
    $expLegFee = (float) ($expressLegFee ?? 75);
    $regReturnFee = (float) ($regularReturnFee ?? $regCourierFee);
    $expReturnFee = (float) ($expressReturnFee ?? $expCourierFee);
    $allowCourier = (bool) ($canCourierPickup ?? true);
    $allowInShop = (bool) ($canInShopRepair ?? true);
    $allowStorePickup = (bool) ($canInShopStorePickup ?? false);

    $initPickup = old('pickup_method', $defaultPickupMethod ?? ($isRepairMode ? ($allowCourier ? 'COURIER' : 'IN_SHOP') : 'NONE'));
    $initReturn = old('return_method', $defaultReturnMethod ?? ($isRepairMode ? ($allowCourier ? 'COURIER' : 'IN_SHOP') : 'COURIER'));
    if ($isRepairMode) {
        if ($initPickup === 'COURIER' && !$allowCourier && $allowInShop) $initPickup = 'IN_SHOP';
        if ($initPickup === 'IN_SHOP' && !$allowInShop && $allowCourier) $initPickup = 'COURIER';
        if ($initReturn === 'COURIER' && !$allowCourier && $allowInShop) $initReturn = 'IN_SHOP';
        if ($initReturn === 'IN_SHOP' && !$allowInShop && $allowCourier) $initReturn = 'COURIER';
    } else {
        $initPickup = 'NONE';
        if ($initReturn === 'IN_SHOP' && !$allowStorePickup) $initReturn = 'COURIER';
    }
    $isVendorViewer = auth()->check() && auth()->user()->role === 'vendor';
@endphp
<script>
window.meramotCartState = function(cfg) {
    return {
        isRepairCart: !!cfg.isRepairCart,
        isSparePartCart: !!cfg.isSparePartCart,
        isPureSparePartCart: !!cfg.isPureSparePartCart,
        hasPendingInstallationQuote: !!cfg.hasPendingInstallationQuote,
        canCourierPickup: !!cfg.canCourierPickup,
        canInShopRepair: !!cfg.canInShopRepair,
        canInShopStorePickup: !!cfg.canInShopStorePickup,
        pickupMethod: cfg.initPickup,
        returnMethod: cfg.initReturn,
        scheduleType: cfg.scheduleType,
        deliveryType: cfg.deliveryType,
        paymentMethod: cfg.paymentMethod,
        addressMode: 'MAP',
        locatingGps: false,
        pinnedLocation: null,
        pickupAddress: cfg.pickupAddress,
        selectedArea: cfg.selectedArea,
        subtotal: Number(cfg.subtotal || 0),
        serviceCharge: Number(cfg.serviceCharge || 0),
        regularLegFee: Number(cfg.regularLegFee || 40),
        expressLegFee: Number(cfg.expressLegFee || 75),
        regularReturnFee: Number(cfg.regularReturnFee || 80),
        expressReturnFee: Number(cfg.expressReturnFee || 150),
        appliedVoucher: cfg.appliedVoucher || '',
        appliedVoucherMeta: cfg.appliedVoucherMeta || null,
        baseDiscount: Number(cfg.baseDiscount || 0),
        isAuthenticated: !!cfg.isAuthenticated,
        savedProfileAddress: cfg.savedProfileAddress || '',
        savedProfileArea: cfg.savedProfileArea || '',
        signInUrl: cfg.signInUrl || '/login',
        registerUrl: cfg.registerUrl || '/register',
        signInModalOpen: false,
        signInModalMessage: 'You need to sign in first to continue.',
        profileAddressNotice: '',
        confirmCountdownActive: false,
        confirmCountdownTotal: 5,
        confirmCountdownSeconds: 5,
        confirmCountdownProgress: 100,
        isSubmitting: false,
        _confirmTimer: null,
        get activeLegFee() {
            return this.deliveryType === 'EXPRESS' ? this.expressLegFee : this.regularLegFee;
        },
        get pickupFee() {
            if (!this.isRepairCart) return 0;
            return this.pickupMethod === 'COURIER' ? this.activeLegFee : 0;
        },
        get returnFee() {
            if (this.returnMethod !== 'COURIER') return 0;
            if (!this.isRepairCart) {
                return this.deliveryType === 'EXPRESS' ? this.expressReturnFee : this.regularReturnFee;
            }
            return this.activeLegFee;
        },
        get deliveryFee() {
            return Math.round((this.pickupFee + this.returnFee) * 100) / 100;
        },
        get courierLegCount() {
            let legs = 0;
            if (this.isRepairCart && this.pickupMethod === 'COURIER') legs++;
            if (this.returnMethod === 'COURIER') legs++;
            return legs;
        },
        get isCourierMode() {
            return this.courierLegCount > 0;
        },
        get regularCourierPreview() {
            if (!this.isRepairCart) return this.regularReturnFee;
            return Math.max(1, this.courierLegCount) * this.regularLegFee;
        },
        get expressCourierPreview() {
            if (!this.isRepairCart) return this.expressReturnFee;
            return Math.max(1, this.courierLegCount) * this.expressLegFee;
        },
        get addressHeading() {
            if (this.isRepairCart && this.pickupMethod === 'COURIER' && this.returnMethod === 'COURIER') {
                return 'Pickup & Delivery Address *';
            }
            if (this.isRepairCart && this.pickupMethod === 'COURIER') {
                return 'Pickup Address *';
            }
            return 'Delivery Address *';
        },
        get logisticsSummaryLabel() {
            if (!this.isRepairCart) {
                return this.returnMethod === 'IN_SHOP' ? 'Store Pickup' : 'Courier Delivery';
            }
            if (this.courierLegCount === 0) return 'Logistics (Drop off & pick up at shop)';
            if (this.courierLegCount === 2) return 'Doorstep Pickup & Delivery';
            if (this.pickupMethod === 'COURIER') return 'Logistics (Courier pickup → Pick up at shop)';
            return 'Logistics (Drop off at shop → Courier delivery)';
        },
        get codLabel() {
            if (this.isCourierMode) return 'Cash on Delivery';
            return this.isRepairCart ? 'Pay at Workshop' : 'Pay at Store';
        },
        get codSubtitle() {
            if (this.isCourierMode) {
                return this.isRepairCart
                    ? 'Pay courier when device is returned'
                    : 'Pay cash to the courier upon delivery';
            }
            return this.isRepairCart
                ? 'Pay cash at the workshop on completion'
                : 'Pay cash at the store counter on pickup';
        },
        get orderSubTotal() {
            return Math.round((this.subtotal + (this.subtotal > 0 ? this.deliveryFee : 0) + this.serviceCharge) * 100) / 100;
        },
        get activeDiscount() {
            if (!this.appliedVoucher) return 0;
            const m = this.appliedVoucherMeta;
            if (!m) return this.baseDiscount;
            if (m.required_payment_method && String(this.paymentMethod).toUpperCase() !== String(m.required_payment_method).toUpperCase()) {
                return 0;
            }
            if (m.min_order_amount && this.subtotal + 0.009 < Number(m.min_order_amount)) {
                return 0;
            }
            if (m.discount_type === 'FREE_COURIER') {
                if (!this.isCourierMode) return 0;
                const cap = m.max_discount_amount ? Number(m.max_discount_amount) : null;
                return cap ? Math.min(this.deliveryFee, cap) : this.deliveryFee;
            }
            if (m.discount_type === 'PERCENTAGE') {
                const raw = Math.round(this.subtotal * (Number(m.discount_value) / 100) * 100) / 100;
                const cap = m.max_discount_amount ? Number(m.max_discount_amount) : null;
                return Math.min(this.subtotal, cap ? Math.min(cap, raw) : raw);
            }
            return Math.min(this.subtotal, Number(m.discount_value || this.baseDiscount));
        },
        get paymentMismatchWarning() {
            const m = this.appliedVoucherMeta;
            if (m && m.required_payment_method && String(this.paymentMethod).toUpperCase() !== String(m.required_payment_method).toUpperCase()) {
                return `Voucher ${this.appliedVoucher} requires paying with ${m.required_payment_method}.`;
            }
            return null;
        },
        get grandTotal() {
            return Math.max(0, Math.round((this.orderSubTotal - this.activeDiscount) * 100) / 100);
        },
        applyMapLocation(loc) {
            if (!loc) return;
            this.pinnedLocation = loc;
            this.addressMode = 'MAP';
            if (loc.address) this.pickupAddress = loc.address;
            if (loc.area) this.selectedArea = loc.area;
        },
        useSavedOrOpenMap() {
            const stored = window.MeramotLocationPicker ? window.MeramotLocationPicker.parseStoredLocation() : null;
            if (stored) {
                this.applyMapLocation(stored);
                window.MeramotToast?.show('Map location attached to this order.', 'success');
            } else {
                this.$dispatch('meramot-open-location-modal');
            }
        },
        async fillGpsLocation() {
            if (!window.MeramotGeolocation || !window.MeramotLocationPicker || this.locatingGps) return;
            this.locatingGps = true;
            try {
                const pos = await window.MeramotGeolocation.getCurrentPosition({ desiredAccuracy: 15, maxWaitMs: 6500 });
                const resolved = await window.MeramotLocationPicker.reverseGeocode(pos.lat, pos.lng, 'gps');
                const saved = window.MeramotLocationPicker.saveLocation(resolved);
                this.applyMapLocation(saved);
                window.MeramotToast?.show('Current GPS location detected and applied.', 'success');
            } catch (err) {
                window.MeramotToast?.show(err.message || 'Unable to read GPS coordinates.', 'warning');
            } finally {
                this.locatingGps = false;
            }
        },
        openSignInPrompt(reason = 'default') {
            if (reason === 'profile') {
                this.signInModalMessage = 'You need to sign in first to use your saved profile address.';
            } else if (reason === 'confirm') {
                this.signInModalMessage = 'You need to sign in first to confirm your order.';
            } else {
                this.signInModalMessage = 'You need to sign in first to continue.';
            }
            this.signInModalOpen = true;
        },
        closeSignInPrompt() {
            this.signInModalOpen = false;
        },
        useSavedProfileAddress() {
            if (!this.isAuthenticated) {
                this.openSignInPrompt('profile');
                return;
            }
            if (this.savedProfileAddress) {
                this.addressMode = 'PROFILE';
                this.pickupAddress = this.savedProfileAddress;
                if (this.savedProfileArea) this.selectedArea = this.savedProfileArea;
                this.profileAddressNotice = '';
                return;
            }
            this.addressMode = 'MANUAL';
            this.profileAddressNotice = 'No saved address on your profile yet. Enter your address below or save one in your account profile.';
        },
        cancelConfirmCountdown() {
            if (this._confirmTimer) {
                clearInterval(this._confirmTimer);
                this._confirmTimer = null;
            }
            this.confirmCountdownActive = false;
            this.confirmCountdownSeconds = this.confirmCountdownTotal;
            this.confirmCountdownProgress = 100;
        },
        handleConfirmClick() {
            if (this.isSubmitting || this.confirmCountdownActive) return;
            if (!this.isAuthenticated) {
                this.openSignInPrompt('confirm');
                return;
            }
            const form = document.getElementById('direct-order-form');
            if (form && !form.reportValidity()) return;

            this.confirmCountdownActive = true;
            this.confirmCountdownSeconds = this.confirmCountdownTotal;
            this.confirmCountdownProgress = 100;

            const durationMs = this.confirmCountdownTotal * 1000;
            const startMs = performance.now();
            this._confirmTimer = setInterval(() => {
                const elapsedMs = performance.now() - startMs;
                const remainingMs = Math.max(0, durationMs - elapsedMs);
                this.confirmCountdownProgress = (remainingMs / durationMs) * 100;
                if (remainingMs <= 0) {
                    clearInterval(this._confirmTimer);
                    this._confirmTimer = null;
                    this.confirmCountdownActive = false;
                    this.isSubmitting = true;
                    if (form) {
                        HTMLFormElement.prototype.submit.call(form);
                    }
                    return;
                }
                this.confirmCountdownSeconds = Math.max(1, Math.ceil(remainingMs / 1000));
            }, 50);
        },
        init() {
            ['pickupMethod', 'returnMethod', 'deliveryType', 'paymentMethod', 'scheduleType'].forEach((prop) => {
                this.$watch(prop, () => this.cancelConfirmCountdown());
            });
            try {
                const autoPay = sessionStorage.getItem('meramot_auto_payment_method');
                if (autoPay) {
                    this.paymentMethod = autoPay;
                    sessionStorage.removeItem('meramot_auto_payment_method');
                } else if (this.appliedVoucherMeta && this.appliedVoucherMeta.required_payment_method) {
                    this.paymentMethod = this.appliedVoucherMeta.required_payment_method;
                }
            } catch {}
            setTimeout(() => {
                const stored = window.MeramotLocationPicker ? window.MeramotLocationPicker.parseStoredLocation() : null;
                if (stored) {
                    this.applyMapLocation(stored);
                } else {
                    this.addressMode = 'MANUAL';
                }
            }, 60);
        }
    };
};
</script>
<style>
    .meramot-co-pay-card {
        display: flex;
        align-items: center;
        gap: 0.625rem;
        width: 100%;
        padding: 0.75rem 0.9rem;
        border-radius: 18px;
        border: 1.5px solid var(--tile-border-idle, var(--border));
        background-color: var(--card);
        text-align: left;
        cursor: pointer;
        transition: border-color 180ms ease, background-color 180ms ease, box-shadow 180ms ease, transform 180ms ease;
    }
    .meramot-co-pay-card:hover {
        border-color: var(--tile-border-hover, #14532d);
        background-color: var(--mint-100);
        box-shadow: 0 0 0 1px var(--tile-border-hover, #14532d), 0 8px 18px -8px var(--console-glow, rgba(20, 83, 45, 0.22));
    }
    .meramot-co-pay-card.is-selected {
        border-color: var(--tile-border-hover, #14532d);
        background-color: var(--mint-100);
        box-shadow: 0 0 0 2px var(--tile-border-hover, #14532d), 0 10px 22px -10px var(--console-glow, rgba(20, 83, 45, 0.25));
    }
    .dark .meramot-co-pay-card {
        background-color: #18221c;
        border-color: rgba(74, 222, 128, 0.28);
    }
    .dark .meramot-co-pay-card:hover {
        border-color: #39ff7a;
        background-color: var(--mint-200);
        box-shadow: 0 0 0 1px #39ff7a, 0 0 16px -4px rgba(57, 255, 122, 0.38);
    }
    .dark .meramot-co-pay-card.is-selected {
        border-color: #39ff7a;
        background-color: var(--mint-200);
        box-shadow: 0 0 0 2px #39ff7a, 0 0 20px -2px rgba(57, 255, 122, 0.42);
    }
    .meramot-co-pay-radio {
        width: 1.05rem;
        height: 1.05rem;
        border-radius: 9999px;
        border: 2px solid var(--muted-foreground);
        display: inline-flex;
        align-items: center;
        justify-content: center;
        flex-shrink: 0;
        background-color: transparent;
    }
    .meramot-co-pay-card.is-selected .meramot-co-pay-radio {
        border-color: var(--accent-dark);
    }
    .meramot-co-pay-radio-dot {
        width: 0.5rem;
        height: 0.5rem;
        border-radius: 9999px;
        background-color: var(--accent-dark);
    }
    .meramot-co-pay-tile {
        width: 2.125rem;
        height: 2.125rem;
        border-radius: 0.5rem;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        flex-shrink: 0;
    }
    .meramot-co-pay-tile--cash {
        background-color: #fef3c7;
        color: #b45309;
    }
    .dark .meramot-co-pay-tile--cash {
        background-color: rgba(245, 158, 11, 0.18);
        color: #fcd34d;
    }
    .meramot-co-pay-tile--card {
        background-color: #dbeafe;
        color: #1d4ed8;
    }
    .dark .meramot-co-pay-tile--card {
        background-color: rgba(59, 130, 246, 0.2);
        color: #93c5fd;
    }
    .meramot-co-pay-tile--bkash {
        background-color: #fdf2f8;
        color: #e2136e;
    }
    .dark .meramot-co-pay-tile--bkash {
        background-color: rgba(226, 19, 110, 0.18);
        color: #f9a8d4;
    }
    .meramot-co-badge--popular {
        background-color: #fef3c7;
        color: #92400e;
        border: 1px solid #fcd34d;
    }
    .dark .meramot-co-badge--popular {
        background-color: rgba(245, 158, 11, 0.18);
        color: #fde68a;
        border-color: rgba(251, 191, 36, 0.4);
    }
    .meramot-co-badge--secure {
        background-color: #d1fae5;
        color: #065f46;
        border: 1px solid #6ee7b7;
    }
    .dark .meramot-co-badge--secure {
        background-color: rgba(16, 185, 129, 0.18);
        color: #6ee7b7;
        border-color: rgba(52, 211, 153, 0.4);
    }
</style>
<div class="mx-auto max-w-6xl px-3 py-3 sm:px-4 sm:py-5 md:px-6" x-data="window.meramotCartState({
    isRepairCart: @js($isRepairMode),
    isSparePartCart: @js(!empty($isSparePartCart)),
    isPureSparePartCart: @js($isPureSparePartCart),
    hasPendingInstallationQuote: @js(!empty($hasPendingInstallationQuote)),
    canCourierPickup: @js($allowCourier),
    canInShopRepair: @js($allowInShop),
    canInShopStorePickup: @js($allowStorePickup),
    initPickup: @js($initPickup),
    initReturn: @js($initReturn),
    scheduleType: @js(old('schedule_type', 'NOW')),
    deliveryType: @js(old('delivery_type', 'REGULAR')),
    paymentMethod: @js(old('payment_method', 'CASH')),
    pickupAddress: @js(old('address', auth()->user()->address ?? ($customerLocation['address'] ?? ''))),
    selectedArea: @js(old('area', auth()->user()->area ?? ($customerLocation['area'] ?? ''))),
    subtotal: {{ (float) ($total ?? 0) }},
    serviceCharge: {{ (float) ($serviceCharge ?? 0) }},
    regularLegFee: {{ $regLegFee }},
    expressLegFee: {{ $expLegFee }},
    regularReturnFee: {{ $regReturnFee }},
    expressReturnFee: {{ $expReturnFee }},
    appliedVoucher: @js($appliedVoucher ?? ''),
    appliedVoucherMeta: @js($appliedVoucherMeta ?? null),
    baseDiscount: {{ (float) ($discountAmount ?? 0) }},
    isAuthenticated: @js(auth()->check()),
    savedProfileAddress: @js(auth()->check() ? trim((string) (auth()->user()->address ?? '')) : ''),
    savedProfileArea: @js(auth()->check() ? trim((string) (auth()->user()->area ?? '')) : ''),
    signInUrl: @js(route('login', ['intended' => '/cart'])),
    registerUrl: @js(route('register', ['intended' => '/cart']))
})" @meramot-location-changed.window="applyMapLocation($event.detail)" @keydown.escape.window="if (confirmCountdownActive) cancelConfirmCountdown(); if (signInModalOpen) closeSignInPrompt();">

    <!-- Header -->
    <div class="mb-6 flex flex-col sm:flex-row sm:flex-wrap sm:items-center justify-between gap-4">
        <div class="min-w-0">
            <div class="flex items-center gap-2 text-xs text-[var(--muted-foreground)] mb-1">
                <a href="/" class="hover:underline" data-i18n="home_nav">Home</a>
                <span>›</span>
                @if($isPureSparePartCart)
                    <a href="{{ route('spare-parts.index') }}" class="hover:underline">Spare Parts</a>
                @else
                    <a href="{{ route('packages.catalog') }}" class="hover:underline" data-i18n="service_packages">Service Packages</a>
                @endif
                <span>›</span>
                <span class="text-[var(--foreground)] font-semibold" data-i18n="cart_label">Cart</span>
            </div>
            <h1 class="text-xl md:text-2xl font-bold tracking-tight text-[var(--foreground)]"@if(!$isPureSparePartCart) data-i18n="your_service_cart"@endif>
                {{ $isPureSparePartCart ? 'Spare Parts Cart' : 'Your Service Cart' }}
            </h1>
        </div>

        <div class="flex flex-wrap items-center gap-2 w-full sm:w-auto shrink-0">
            <a href="{{ route('spare-parts.index') }}" class="meramot-btn-secondary whitespace-nowrap" data-i18n="add_spare_parts_btn">
                + Add Spare Parts
            </a>
            @if(!$isVendorViewer)
                <a href="{{ route('packages.catalog') }}" class="meramot-btn-secondary bg-[var(--card)] text-[var(--accent-dark)] hover:bg-[var(--mint-100)] whitespace-nowrap" data-i18n="add_packages_btn">
                    + Add Packages
                </a>
            @endif
        </div>
    </div>

    @if(session('success'))
        <div class="mb-5 rounded-lg border border-emerald-400 bg-emerald-50 px-4 py-3 text-xs font-bold text-emerald-900 flex items-center gap-2 shadow-sm">
            <i class="fa-solid fa-circle-check text-emerald-700 shrink-0"></i>
            <span>{{ session('success') }}</span>
        </div>
    @endif

    @if(session('warning'))
        <div class="mb-5 rounded-lg border border-amber-300 bg-amber-50 px-4 py-3 text-xs font-bold text-amber-950 flex items-center gap-2 shadow-sm">
            <i class="fa-solid fa-triangle-exclamation text-amber-700 shrink-0"></i>
            <span>{{ session('warning') }}</span>
        </div>
    @endif

    @if(session('error'))
        <div class="mb-5 rounded-[18px] border border-rose-300 bg-rose-50 px-4 py-3 text-xs font-bold text-rose-900 flex flex-wrap items-center justify-between gap-3 shadow-sm">
            <div class="flex items-center gap-2 min-w-0">
                <i class="fa-solid fa-circle-exclamation text-rose-700 shrink-0"></i>
                <span>{{ session('error') }}</span>
            </div>
            <div class="flex flex-wrap items-center gap-2 shrink-0">
                <a href="{{ route('packages.catalog') }}" class="underline font-bold">Fixed Packages</a>
                <span>&middot;</span>
                <a href="{{ route('spare-parts.index') }}" class="underline font-bold">Spare Parts</a>
                <span>&middot;</span>
                <a href="/requests" class="underline font-bold">My Orders</a>
            </div>
        </div>
    @endif

    @if($errors->any())
        <div class="mb-5 rounded-[18px] border border-rose-300 bg-rose-50 px-4 py-3 text-xs text-rose-900 space-y-2 shadow-sm">
            <div class="space-y-1">
                @foreach($errors->all() as $err)
                    <div class="font-semibold"><i class="fa-solid fa-circle-exclamation mr-1"></i>{{ $err }}</div>
                @endforeach
            </div>
            <div class="flex flex-wrap items-center gap-2 pt-1 text-[11px] font-bold">
                <a href="{{ route('packages.catalog') }}" class="underline">Browse Packages</a>
                <span>&middot;</span>
                <a href="{{ route('spare-parts.index') }}" class="underline">Browse Spare Parts</a>
                <span>&middot;</span>
                <a href="/requests" class="underline">My Orders</a>
            </div>
        </div>
    @endif

    @if(empty($cart))
        <!-- Empty Cart State -->
        <div class="meramot-panel p-8 sm:p-12 text-center">
            <div class="mx-auto mb-4 flex h-16 w-16 items-center justify-center rounded-full bg-[var(--mint-100)] border border-[var(--border)] text-[var(--accent-dark)]">
                <i class="fa-solid fa-cart-shopping text-2xl"></i>
            </div>
            <h2 class="text-xl font-bold text-[var(--foreground)]" data-i18n="cart_empty">Your cart is empty</h2>
            <p class="mt-2 text-xs text-[var(--muted-foreground)] max-w-md mx-auto leading-relaxed">
                Browse genuine spare parts, flat-rate service packages, or verified workshops to get started.
            </p>
            <div class="mt-6 flex flex-wrap items-center justify-center gap-3">
                <a href="{{ route('spare-parts.index') }}" class="meramot-btn-primary min-h-[44px] px-6 py-3 text-xs font-bold">
                    Browse Spare Parts Marketplace
                </a>
                @if(!$isVendorViewer)
                    <a href="{{ route('packages.catalog') }}" class="meramot-btn-secondary min-h-[44px] px-6 py-3 text-xs font-bold">
                        Browse Fixed Packages
                    </a>
                @endif
                <a href="/requests" class="meramot-btn-secondary min-h-[44px] px-5 py-3 text-xs font-bold">
                    My Orders
                </a>
            </div>
        </div>
    @else
        <div class="grid gap-6 lg:grid-cols-[minmax(0,1fr)_340px] xl:grid-cols-[minmax(0,1.65fr)_380px] items-start">

            <!-- ── Left Column: Workshop Target + Cart Items + Direct-Order Logistics Form ── -->
            <div class="space-y-6 min-w-0">

                <!-- 1. Target Repair Workshop Banner (Shop-Scoped Direct Order) -->
                @if(isset($activeShop) && $activeShop)
                    <div class="meramot-shop-tile p-5 md:p-6 overflow-hidden">
                        <div class="flex items-start gap-3.5 min-w-0">
                            <div class="h-12 w-12 rounded-[16px] bg-[var(--accent-dark)] text-[var(--accent-foreground)] flex items-center justify-center font-bold text-lg shrink-0">
                                {{ strtoupper(substr($activeShop->name, 0, 1)) }}
                            </div>
                            <div class="min-w-0 flex-1 space-y-1.5">
                                <div class="flex flex-wrap items-center gap-2">
                                    <span class="inline-flex items-center gap-1.5 whitespace-nowrap rounded bg-[var(--mint-100)] border border-[var(--border)] px-3 py-0.5 text-[10px] font-semibold uppercase tracking-wider text-[var(--accent-dark)]">
                                        @if(!empty($shopLocked) || !empty($shopManuallySelected))
                                            <i class="fa-solid fa-circle-check text-[9px]"></i>
                                            @if($isPureSparePartCart)
                                                <span>Seller Store</span>
                                            @else
                                                <span data-i18n="selected_workshop">Selected Workshop</span>
                                            @endif
                                        @else
                                            <i class="fa-solid fa-location-dot text-[9px]"></i>
                                            @if($isPureSparePartCart)
                                                <span>Seller Store</span>
                                            @else
                                                <span data-i18n="nearest_verified_workshop">Nearest Verified Workshop</span>
                                            @endif
                                        @endif
                                    </span>

                                    <span class="inline-flex items-center gap-1 whitespace-nowrap rounded bg-amber-50 border border-amber-200 px-2.5 py-0.5 text-[11px] font-bold text-amber-800">
                                        @if((float) $activeShop->rating > 0)
                                            <span>★ {{ number_format($activeShop->rating, 1) }}</span>
                                            @if((int) $activeShop->review_count > 0)
                                                <span class="font-medium text-amber-700/80">({{ $activeShop->review_count }})</span>
                                            @endif
                                        @else
                                            <span data-i18n="verified_partner">Verified Partner</span>
                                        @endif
                                    </span>

                                    @if(isset($activeShop->distance_km) && $activeShop->distance_km !== null)
                                        <span class="inline-flex items-center gap-1 whitespace-nowrap rounded bg-[var(--mint-100)] border border-[var(--border)] px-2.5 py-0.5 text-[11px] font-semibold text-[var(--foreground)]">
                                            <i class="fa-solid fa-route text-[10px] text-[var(--accent-dark)]"></i>
                                            <span>{{ \App\Services\GeolocationService::formatDistance((float) $activeShop->distance_km) }} away</span>
                                        </span>
                                    @endif

                                    @if($activeShop->is_featured)
                                        <span class="inline-flex items-center gap-1 whitespace-nowrap rounded bg-emerald-50 border border-emerald-200 px-2.5 py-0.5 text-[10px] font-bold text-emerald-800">
                                            <i class="fa-solid fa-award text-[9px]"></i>
                                            <span data-i18n="featured_badge">Featured</span>
                                        </span>
                                    @endif
                                </div>

                                <div class="flex flex-wrap items-center gap-2">
                                    <h3 class="text-base sm:text-lg font-bold text-[var(--foreground)] leading-snug break-words">{{ $activeShop->name }}</h3>
                                    @if($activeShop->display_branch_tag)
                                        <span class="inline-flex items-center gap-1 whitespace-nowrap rounded bg-[var(--accent-dark)] px-2.5 py-0.5 text-[10px] font-bold text-[var(--accent-foreground)]">
                                            <i class="fa-solid fa-code-branch text-[9px]"></i>
                                            <span>{{ $activeShop->display_branch_tag }}</span>
                                        </span>
                                    @endif
                                </div>

                                <p class="text-xs text-[var(--muted-foreground)] leading-relaxed break-words">{{ $activeShop->public_address }}</p>
                            </div>
                        </div>

                        @if(empty($shopLocked) && isset($verifiedShops) && count($verifiedShops) > 1)
                            <div class="mt-4 pt-3.5 border-t border-[var(--border)] flex flex-col sm:flex-row sm:items-center justify-between gap-2.5 min-w-0">
                                <label for="cart-workshop-select" class="text-[11px] font-bold text-[var(--muted-foreground)] shrink-0">
                                    {{ $isPureSparePartCart ? 'Change Store' : 'Change Workshop' }} ({{ $customerLocation['city'] ?? ($activeShop->city ?: 'Local') }})
                                </label>
                                <form action="{{ route('cart.shop') }}" method="POST" class="w-full sm:w-auto sm:min-w-[240px] sm:max-w-[340px] min-w-0">
                                    @csrf
                                    <select id="cart-workshop-select" name="shop_id" onchange="this.form.submit()" class="w-full max-w-full truncate rounded-md border border-[var(--border)] bg-[var(--mint-100)] px-3.5 py-2 text-xs font-semibold text-[var(--foreground)] outline-none focus:border-[var(--accent-dark)] transition">
                                        @foreach($verifiedShops as $vShop)
                                            <option value="{{ $vShop->id }}" {{ $activeShop->id === $vShop->id ? 'selected' : '' }}>
                                                {{ \Illuminate\Support\Str::limit($vShop->name, 26) }}{{ $vShop->display_branch_tag ? ' [' . \Illuminate\Support\Str::limit($vShop->display_branch_tag, 18) . ']' : ($vShop->area ? ' (' . \Illuminate\Support\Str::limit($vShop->area, 16) . ')' : '') }}{{ isset($vShop->distance_km) && $vShop->distance_km !== null ? ' · ' . \App\Services\GeolocationService::formatDistance((float) $vShop->distance_km) : '' }}{{ (float) $vShop->rating > 0 ? ' · ★' . number_format($vShop->rating, 1) : ($vShop->is_featured ? ' · Featured' : '') }}
                                            </option>
                                        @endforeach
                                    </select>
                                </form>
                            </div>
                        @endif
                    </div>
                @else
                    <div class="rounded-lg border border-amber-300 bg-amber-50/90 p-5 md:p-6 shadow-sm space-y-3">
                        <div class="flex items-start gap-3">
                            <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-lg bg-amber-100 text-amber-800 border border-amber-300">
                                <i class="fa-solid fa-location-dot"></i>
                            </span>
                            <div class="min-w-0">
                                <h3 class="text-sm font-bold text-amber-950">
                                    No verified workshop available in {{ $customerLocation['city'] ?? 'your area' }}
                                </h3>
                                <p class="mt-1 text-xs text-amber-900 leading-relaxed">
                                    We couldn't find a verified workshop for these items in your selected city. Update your location or browse listed workshops directly.
                                </p>
                            </div>
                        </div>
                        <div class="flex flex-wrap items-center gap-2 pt-1">
                            <button
                                type="button"
                                @click="$dispatch('meramot-open-location-modal')"
                                class="meramot-btn-primary px-4 py-2 text-xs font-bold"
                            >
                                Update Location
                            </button>
                            <a href="/shops" class="meramot-btn-secondary px-4 py-2 text-xs font-bold">
                                Browse Workshops
                            </a>
                        </div>
                    </div>
                @endif

                <!-- 2. Selected Repair Services List -->
                <div class="meramot-panel p-5 md:p-6">
                    <div class="mb-4 flex flex-wrap items-center justify-between gap-2 border-b border-[var(--border)] pb-3">
                        <h2 class="text-base font-bold text-[var(--foreground)]">
                            {{ $isPureSparePartCart ? 'Selected Spare Parts' : 'Selected Services' }} ({{ count($cart) }})
                        </h2>
                        <div class="flex items-center gap-3">
                            <a href="{{ route('cart.checkout') }}" class="text-xs font-semibold text-[var(--accent-dark)] hover:underline whitespace-nowrap">
                                Checkout Page
                            </a>
                            <form action="{{ route('cart.clear') }}" method="POST" class="inline">
                                @csrf
                                <button type="submit" class="text-xs font-semibold text-rose-700 hover:underline whitespace-nowrap">
                                    Clear Cart
                                </button>
                            </form>
                        </div>
                    </div>

                    <div class="space-y-3">
                        @foreach($cart as $id => $item)
                            @php
                                $qty = (int) ($item['quantity'] ?? 1);
                                $isSpareItem = ($item['source'] ?? '') === 'SPARE_PART';
                                $maxStock = $isSpareItem ? max(1, (int) ($item['max_stock'] ?? 10000)) : 10;
                                $itemNormalUnit = (float) ($item['normal_unit_price'] ?? $item['price']);
                                $itemUnit = (float) ($item['price'] ?? 0);
                                $itemWsPct = (float) ($item['wholesale_discount_pct'] ?? 0);
                            @endphp
                            <div class="meramot-console-tile flex flex-col sm:flex-row sm:items-center justify-between gap-4 p-4">
                                <div class="flex items-start gap-3 min-w-0 flex-1">
                                    @if($isSpareItem && !empty($item['image_url']))
                                        <div data-keep-light class="relative w-16 h-16 rounded-md border border-[var(--border)] bg-white p-1.5 shrink-0 overflow-hidden">
                                            @if(!empty($item['has_active_offer']))
                                                <span class="absolute top-1 left-1 z-10 w-7 h-7 rounded-full bg-red-600 text-white text-[8px] font-semibold flex items-center justify-center shadow">
                                                    Sale!
                                                </span>
                                            @endif
                                            <img src="{{ $item['image_url'] }}" alt="{{ $item['title'] }}" class="w-full h-full object-contain">
                                        </div>
                                    @endif

                                    <div class="min-w-0 flex-1">
                                        <div class="flex flex-wrap items-center gap-2 mb-1">
                                            <span class="rounded bg-[var(--card)] border border-[var(--border)] px-2.5 py-0.5 text-[10px] font-bold text-[var(--accent-dark)] whitespace-nowrap">
                                                {{ $item['category'] ?? ($isSpareItem ? 'Spare Part' : 'Repair Service') }}
                                            </span>
                                            @if(!$isSpareItem && !empty($item['has_active_offer']))
                                                <span class="rounded bg-rose-100 border border-rose-300 px-2.5 py-0.5 text-[10px] font-bold text-rose-800 whitespace-nowrap">
                                                    <i class="fa-solid fa-fire text-rose-600 text-[9px] mr-0.5"></i>
                                                    Deal!{{ !empty($item['offer_discount_pct']) ? ' ' . $item['offer_discount_pct'] . '% OFF' : '' }}
                                                </span>
                                            @endif
                                            @if($itemWsPct > 0)
                                                <span class="rounded bg-emerald-900 text-white px-2.5 py-0.5 text-[10px] font-semibold whitespace-nowrap">
                                                    📦 -{{ rtrim(rtrim(number_format($itemWsPct, 2), '0'), '.') }}% Wholesale
                                                </span>
                                            @elseif($isSpareItem && !empty($item['wholesale_enabled']))
                                                <span class="text-[10px] font-bold text-amber-900 whitespace-nowrap">
                                                    📦 Wholesale at {{ (int) ($item['wholesale_min_qty'] ?? 100) }}+ pcs
                                                </span>
                                            @endif
                                            @if(!empty($item['duration']))
                                                <span class="text-[11px] text-[var(--muted-foreground)] whitespace-nowrap">
                                                    <i class="fa-regular fa-clock mr-1"></i>{{ $item['duration'] }}h {{ $isSpareItem ? 'prep' : 'est.' }}
                                                </span>
                                            @endif
                                            @if(!empty($item['warranty_months']))
                                                <span class="text-[11px] text-emerald-700 font-semibold whitespace-nowrap">
                                                    <i class="fa-solid fa-shield-halved mr-1 text-[10px]"></i>{{ $item['warranty_months'] }}-mo warranty
                                                </span>
                                            @endif
                                        </div>
                                        @php
                                            $cartPartUnit = $isSpareItem ? (float) ($item['part_unit_price'] ?? $itemUnit) : $itemUnit;
                                            $cartInstallIncluded = $isSpareItem && !empty($item['include_installation']);
                                            $cartInstallFee = $cartInstallIncluded ? (float) ($item['installation_fee_per_unit'] ?? 0) : 0.0;
                                            $cartPresetFee = (float) ($item['vendor_preset_install_fee'] ?? 0);
                                            $cartInstallMode = (string) ($item['installation_pricing_mode'] ?? 'NONE');
                                            $cartMaxInstallQty = (int) ($item['max_install_qty'] ?? 3);
                                        @endphp
                                        <h3 class="text-sm font-bold text-[var(--foreground)] break-words">{{ $item['base_title'] ?? $item['title'] }}</h3>
                                        <p class="mt-1 text-sm font-bold tabular-nums {{ !empty($item['has_active_offer']) ? 'text-red-600 dark:text-rose-400' : 'text-[var(--accent-dark)]' }}">
                                            @if($itemNormalUnit > $cartPartUnit)
                                                <span class="text-xs font-semibold text-slate-400 line-through mr-1">৳{{ number_format($itemNormalUnit) }}</span>
                                            @endif
                                            ৳{{ number_format($cartPartUnit, 2) }} × {{ $qty }}
                                            <span class="ml-1 text-xs font-semibold text-[var(--muted-foreground)]">
                                                (৳{{ number_format($cartPartUnit * $qty, 2) }})
                                            </span>
                                        </p>
                                        @if($isSpareItem && !$isVendorViewer && !empty($item['supports_installation']))
                                            @if($qty <= $cartMaxInstallQty)
                                                <label class="mt-2 inline-flex items-center gap-2 rounded-md border {{ $cartInstallIncluded ? 'border-[var(--accent-dark)] bg-[var(--card)]' : 'border-[var(--border)] bg-[var(--card)]/70' }} px-2.5 py-1.5 text-[11px] cursor-pointer">
                                                    <input
                                                        type="checkbox"
                                                        {{ $cartInstallIncluded ? 'checked' : '' }}
                                                        onchange="toggleCartInstallation(@js((string) $id), this.checked)"
                                                        class="h-3.5 w-3.5 rounded border-[var(--border)] text-[var(--accent-dark)] focus:ring-[var(--accent-dark)]"
                                                    >
                                                    <span class="font-semibold text-[var(--foreground)]">Workshop Installation</span>
                                                    @if($cartInstallMode === 'FIXED' && $cartPresetFee > 0)
                                                        <span class="font-bold text-emerald-800">+৳{{ number_format($cartPresetFee, 0) }}/unit</span>
                                                    @else
                                                        <span class="font-semibold text-amber-800">Ask vendor for quote</span>
                                                    @endif
                                                </label>
                                            @else
                                                <p class="mt-1.5 text-[10px] text-[var(--muted-foreground)]">
                                                    Installation is available only for non-bulk orders (1–{{ $cartMaxInstallQty }} units).
                                                </p>
                                            @endif
                                        @endif
                                    </div>
                                </div>

                                <div class="flex items-center justify-between sm:justify-end gap-3 shrink-0">
                                    <div class="inline-flex items-center rounded-full border border-[var(--border)] bg-[var(--card)] p-1">
                                        <button
                                            type="button"
                                            data-console-plain
                                            @disabled($qty <= 1)
                                            aria-label="Decrease quantity of {{ $item['title'] }}"
                                            onclick="updateQuantity(@js((string) $id), {{ $qty - 1 }})"
                                            class="h-7 w-7 rounded-full text-xs font-bold text-[var(--foreground)] hover:bg-[var(--mint-200)] transition disabled:opacity-35 disabled:cursor-not-allowed"
                                        >−</button>
                                        @if($isSpareItem)
                                            <input type="number"
                                                   min="1"
                                                   max="{{ $maxStock }}"
                                                   value="{{ $qty }}"
                                                   aria-label="Quantity of {{ $item['title'] }}"
                                                   onchange="updateQuantity(@js((string) $id), this.value)"
                                                   class="w-16 text-center text-xs font-semibold text-[var(--foreground)] bg-transparent outline-none">
                                        @else
                                            <span class="w-8 text-center text-xs font-bold text-[var(--foreground)]">{{ $qty }}</span>
                                        @endif
                                        <button
                                            type="button"
                                            data-console-plain
                                            @disabled($qty >= $maxStock)
                                            aria-label="Increase quantity of {{ $item['title'] }}"
                                            onclick="updateQuantity(@js((string) $id), {{ $qty + 1 }})"
                                            class="h-7 w-7 rounded-full text-xs font-bold text-[var(--foreground)] hover:bg-[var(--mint-200)] transition disabled:opacity-35 disabled:cursor-not-allowed"
                                        >+</button>
                                    </div>

                                    <button
                                        type="button"
                                        data-console-plain
                                        aria-label="Remove {{ $item['title'] }}"
                                        onclick="removeFromCart(@js((string) $id))"
                                        class="flex h-8 w-8 items-center justify-center rounded-full bg-rose-100 text-rose-700 hover:bg-rose-200 transition"
                                        title="Remove item"
                                    >
                                        <i class="fa-solid fa-trash-can text-xs"></i>
                                    </button>
                                </div>
                            </div>
                        @endforeach
                    </div>
                </div>

                <!-- 3. Fulfillment Mode, Schedule & Address Configuration -->
                <form id="direct-order-form" method="POST" action="{{ route('cart.place') }}" @submit.prevent="handleConfirmClick()" class="meramot-panel p-5 md:p-6 space-y-5 text-xs">
                    @csrf
                    @if(isset($activeShop) && $activeShop)
                        <input type="hidden" name="shop_id" value="{{ $activeShop->id }}">
                    @endif

                    <h2 class="text-base font-bold text-[var(--foreground)] border-b border-[var(--border)] pb-3">
                        <span x-text="isPureSparePartCart ? (isCourierMode ? 'Delivery, Schedule & Address' : 'Pickup & Schedule') : (isCourierMode ? 'Handover, Schedule & Address' : 'Handover & Schedule')">{{ $isPureSparePartCart ? ($initReturn === 'IN_SHOP' ? 'Pickup & Schedule' : 'Delivery, Schedule & Address') : 'Handover, Schedule & Address' }}</span>
                    </h2>

                    @include('partials.handover-selector', [
                        'isRepairCart' => $isRepairMode,
                        'canCourierPickup' => $allowCourier,
                        'canInShopRepair' => $allowInShop,
                        'canInShopStorePickup' => $allowStorePickup,
                        'regularLegFee' => $regLegFee,
                        'expressLegFee' => $expLegFee,
                        'regularReturnFee' => $regReturnFee,
                        'expressReturnFee' => $expReturnFee,
                        'regularDeliveryFee' => $regCourierFee,
                        'expressDeliveryFee' => $expCourierFee,
                        'deliveryQuote' => $deliveryQuote ?? [],
                    ])

                    <!-- Schedule Type: NOW vs LATER -->
                    <div>
                        <label class="block font-bold text-[var(--foreground)] mb-2" x-text="isPureSparePartCart ? (isCourierMode ? 'Delivery Schedule *' : 'Store Pickup Schedule *') : (isCourierMode ? '2. Pickup Schedule *' : '2. Workshop Visit Schedule *')">{{ $isPureSparePartCart ? ($initReturn === 'IN_SHOP' ? 'Store Pickup Schedule *' : 'Delivery Schedule *') : '2. Pickup Schedule *' }}</label>
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                            <label class="cursor-pointer rounded-lg border-2 p-3.5 transition flex items-start gap-3" :class="scheduleType === 'NOW' ? 'border-[var(--accent-dark)] bg-[var(--mint-100)]' : 'border-[var(--border)] bg-[var(--card)]'">
                                <input type="radio" name="schedule_type" value="NOW" x-model="scheduleType" class="mt-0.5 accent-[var(--accent-dark)]">
                                <div class="min-w-0">
                                    <span class="font-bold text-[var(--foreground)] block" x-text="isPureSparePartCart ? 'Dispatch Now' : (isCourierMode ? 'Pickup Now' : 'Walk In Today')">{{ $isPureSparePartCart ? 'Dispatch Now' : 'Pickup Now' }}</span>
                                    <span class="text-[11px] text-[var(--muted-foreground)]" x-text="isPureSparePartCart ? (isCourierMode ? 'Dispatch courier once store confirms stock' : 'Collect at store once confirmed') : (isCourierMode ? 'Dispatch courier once workshop confirms' : 'Drop off once workshop confirms your slot')">{{ $isPureSparePartCart ? ($initReturn === 'IN_SHOP' ? 'Collect at store once confirmed' : 'Dispatch courier once store confirms stock') : 'Dispatch courier once workshop confirms' }}</span>
                                </div>
                            </label>
                            <label class="cursor-pointer rounded-lg border-2 p-3.5 transition flex items-start gap-3" :class="scheduleType === 'LATER' ? 'border-[var(--accent-dark)] bg-[var(--mint-100)]' : 'border-[var(--border)] bg-[var(--card)]'">
                                <input type="radio" name="schedule_type" value="LATER" x-model="scheduleType" class="mt-0.5 accent-[var(--accent-dark)]">
                                <div class="min-w-0">
                                    <span class="font-bold text-[var(--foreground)] block" data-i18n="schedule_later">Schedule for Later</span>
                                    <span class="text-[11px] text-[var(--muted-foreground)]" data-i18n="select_datetime">Select a preferred date and time</span>
                                </div>
                            </label>
                        </div>
                        <div x-show="scheduleType === 'LATER'" x-cloak class="mt-3">
                            <input
                                type="datetime-local"
                                name="scheduled_at"
                                :required="scheduleType === 'LATER'"
                                value="{{ old('scheduled_at') }}"
                                class="meramot-input sm:w-72 font-semibold"
                            >
                            @error('scheduled_at')
                                <p class="mt-1 text-rose-700 font-semibold">{{ $message }}</p>
                            @enderror
                        </div>
                    </div>

                    @if(isset($activeShop) && $activeShop)
                        <div x-show="!isCourierMode" x-cloak class="rounded-lg border border-emerald-300 bg-emerald-50/75 p-4 text-xs space-y-1.5">
                            <div class="font-bold text-emerald-950 flex items-center gap-2">
                                <i class="fa-solid fa-store text-emerald-700"></i>
                                <span>{{ $isPureSparePartCart ? 'Store Pickup Counter (No Courier Needed)' : 'In-Shop Walk-In Service Counter (No Courier Needed)' }}</span>
                            </div>
                            <p class="font-bold text-[var(--foreground)]">{{ $activeShop->name }}{{ $activeShop->display_branch_tag ? ' [' . $activeShop->display_branch_tag . ']' : '' }}</p>
                            <p class="text-[var(--muted-foreground)]">{{ $activeShop->public_address }}</p>
                            @if($activeShop->opening_hours_text)
                                <p class="text-[11px] font-semibold text-[var(--accent-dark)]">
                                    <i class="fa-regular fa-clock mr-1"></i>{{ $activeShop->opening_hours_text }}
                                </p>
                            @endif
                        </div>
                    @endif

                    <!-- Delivery Speed: REGULAR vs EXPRESS -->
                    <div x-show="isCourierMode" x-cloak>
                        <label class="block font-bold text-[var(--foreground)] mb-2">
                            Delivery Speed *
                            @if(!$isRepairMode && !empty($deliveryQuote['distance_formatted']))
                                <span class="font-normal text-[var(--muted-foreground)]">
                                    ({{ $deliveryQuote['distance_formatted'] }} • ETA {{ $deliveryQuote['eta_label'] ?? 'Same day' }})
                                </span>
                            @endif
                        </label>
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 tabular-nums">
                            <label class="cursor-pointer rounded-lg border-2 p-3.5 transition flex items-center justify-between gap-3" :class="deliveryType === 'REGULAR' ? 'border-[var(--accent-dark)] bg-[var(--mint-100)]' : 'border-[var(--border)] bg-[var(--card)]'">
                                <div class="flex items-start gap-2.5 min-w-0">
                                    <input type="radio" name="delivery_type" value="REGULAR" x-model="deliveryType" :disabled="!isCourierMode" class="mt-0.5 accent-[var(--accent-dark)]">
                                    <div class="min-w-0">
                                        <span class="font-bold text-[var(--foreground)] block">Standard Courier</span>
                                        <span class="text-[11px] text-[var(--muted-foreground)]">{{ !$isRepairMode ? ($deliveryQuote['eta_label'] ?? 'Standard insured dispatch') : '৳' . number_format($regLegFee, 0) . ' per courier leg' }}</span>
                                    </div>
                                </div>
                                <span class="font-bold text-sm text-[var(--accent-dark)] shrink-0">৳<span x-text="regularCourierPreview">{{ number_format($regCourierFee, 0) }}</span></span>
                            </label>

                            <label class="cursor-pointer rounded-lg border-2 p-3.5 transition flex items-center justify-between gap-3" :class="deliveryType === 'EXPRESS' ? 'border-[var(--accent-dark)] bg-[var(--mint-100)]' : 'border-[var(--border)] bg-[var(--card)]'">
                                <div class="flex items-start gap-2.5 min-w-0">
                                    <input type="radio" name="delivery_type" value="EXPRESS" x-model="deliveryType" :disabled="!isCourierMode" class="mt-0.5 accent-[var(--accent-dark)]">
                                    <div class="min-w-0">
                                        <span class="font-bold text-[var(--foreground)] block">Express Courier</span>
                                        <span class="text-[11px] text-[var(--muted-foreground)]">{{ !$isRepairMode ? 'Priority direct dispatch' : '৳' . number_format($expLegFee, 0) . ' per courier leg' }}</span>
                                    </div>
                                </div>
                                <span class="font-bold text-sm text-[var(--accent-dark)] shrink-0">৳<span x-text="expressCourierPreview">{{ number_format($expCourierFee, 0) }}</span></span>
                            </label>
                        </div>
                    </div>

                    <!-- Contact Phone & Neighborhood -->
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <div>
                            <label class="block font-bold text-[var(--foreground)] mb-1" data-i18n="contact_phone">Contact Phone *</label>
                            <input
                                type="tel"
                                name="phone"
                                autocomplete="tel"
                                inputmode="tel"
                                maxlength="14"
                                value="{{ old('phone', auth()->check() ? (auth()->user()->phone ?? '') : '') }}"
                                required
                                placeholder="017XXXXXXXX"
                                class="meramot-input"
                            >
                        </div>
                        <div x-show="isCourierMode" x-cloak>
                            <label for="cart-pickup-area" class="block font-bold text-[var(--foreground)] mb-1">Area</label>
                            <input
                                id="cart-pickup-area"
                                type="text"
                                name="area"
                                autocomplete="address-level3"
                                x-model="selectedArea"
                                list="meramot-area-suggestions"
                                placeholder="e.g. Panthapath, Banani, Agrabad"
                                class="meramot-input font-semibold"
                            >
                            <datalist id="meramot-area-suggestions">
                                @foreach(['Panthapath', 'Banani', 'Gulshan', 'Dhanmondi', 'Mirpur', 'Uttara', 'Bashundhara', 'Mohammadpur', 'Farmgate', 'Tejgaon', 'Mohakhali', 'Badda', 'Wari', 'Agrabad', 'GEC Circle', 'Zindabazar', 'Shaheb Bazar', 'Shib Bari'] as $hub)
                                    <option value="{{ $hub }}">
                                @endforeach
                            </datalist>
                        </div>
                    </div>

                    <!-- Address Location Mode Selector (Only when Courier leg is active) -->
                    <div x-show="isCourierMode" x-cloak class="space-y-3 rounded-lg border border-[var(--border)] bg-[var(--mint-100)]/60 p-4">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <label for="cart-pickup-address" class="font-bold text-[var(--foreground)]" x-text="addressHeading">Pickup &amp; Delivery Address *</label>
                            <div class="flex items-center gap-2">
                                <button
                                    type="button"
                                    @click="$dispatch('meramot-open-location-modal')"
                                    class="meramot-btn-primary !px-3.5 !py-1.5 text-[11px] font-bold whitespace-nowrap"
                                >
                                    <i class="fa-solid fa-map-location-dot"></i> <span data-i18n="pin_on_map">Pin on Map</span>
                                </button>
                                <button
                                    type="button"
                                    @click="fillGpsLocation()"
                                    :disabled="locatingGps"
                                    class="meramot-btn-secondary !px-3.5 !py-1.5 bg-[var(--card)] text-[11px] font-semibold text-[var(--accent-dark)] whitespace-nowrap"
                                >
                                    <i class="fa-solid" :class="locatingGps ? 'fa-spinner fa-spin' : 'fa-location-crosshairs'"></i>
                                    <span x-text="locatingGps ? 'Detecting...' : 'Use GPS'">Use GPS</span>
                                </button>
                            </div>
                        </div>

                        <div class="grid grid-cols-1 sm:grid-cols-3 gap-2">
                            <button
                                type="button"
                                @click="profileAddressNotice = ''; useSavedOrOpenMap()"
                                class="min-w-0 rounded-md border p-2.5 text-left transition"
                                :class="addressMode === 'MAP' ? 'border-[var(--accent-dark)] bg-[var(--card)] shadow-sm' : 'border-[var(--border)] bg-[var(--mint-100)]/40 hover:border-[var(--accent-dark)]/50'"
                            >
                                <div class="font-bold text-xs text-[var(--foreground)]" data-i18n="map_pin">Map Pin</div>
                                <div class="text-[10px] text-[var(--muted-foreground)]">Use pinned location</div>
                            </button>
                            <button
                                type="button"
                                @click="profileAddressNotice = ''; addressMode = 'MANUAL'"
                                class="min-w-0 rounded-md border p-2.5 text-left transition"
                                :class="addressMode === 'MANUAL' ? 'border-[var(--accent-dark)] bg-[var(--card)] shadow-sm' : 'border-[var(--border)] bg-[var(--mint-100)]/40 hover:border-[var(--accent-dark)]/50'"
                            >
                                <div class="font-bold text-xs text-[var(--foreground)]" data-i18n="manual_entry">Manual Entry</div>
                                <div class="text-[10px] text-[var(--muted-foreground)]">Type street address</div>
                            </button>
                            <button
                                type="button"
                                @click="useSavedProfileAddress()"
                                class="min-w-0 rounded-md border p-2.5 text-left transition"
                                :class="addressMode === 'PROFILE' ? 'border-[var(--accent-dark)] bg-[var(--card)] shadow-sm' : 'border-[var(--border)] bg-[var(--mint-100)]/40 hover:border-[var(--accent-dark)]/50'"
                            >
                                <div class="font-bold text-xs text-[var(--foreground)]" data-i18n="saved_profile">Saved Profile</div>
                                <div class="text-[10px] text-[var(--muted-foreground)]">Use account address</div>
                            </button>
                        </div>

                        <template x-if="profileAddressNotice">
                            <div class="rounded-lg border border-amber-300 bg-amber-50 px-3 py-2 text-[11px] font-semibold text-amber-950 flex flex-wrap items-center justify-between gap-2">
                                <span x-text="profileAddressNotice"></span>
                                <a href="/profile?edit=1" class="underline font-bold text-amber-900 whitespace-nowrap">Manage Profile</a>
                            </div>
                        </template>

                        <template x-if="pinnedLocation">
                            <div class="rounded-md border border-[var(--border)] bg-[var(--card)] p-3 text-xs">
                                <span class="text-[10px] font-bold uppercase tracking-wider text-[var(--muted-foreground)] block">Pinned Map Address</span>
                                <span class="font-bold text-[var(--foreground)] mt-0.5 block break-words" x-text="pinnedLocation.address"></span>
                            </div>
                        </template>

                        <textarea
                            id="cart-pickup-address"
                            name="address"
                            x-model="pickupAddress"
                            rows="2"
                            :required="isCourierMode"
                            placeholder="House #, Road #, Floor/Apartment & Landmarks"
                            class="meramot-input"
                        ></textarea>
                    </div>

                    <!-- Optional Notes -->
                    <div>
                        @if($isPureSparePartCart)
                            <label class="block font-bold text-[var(--foreground)] mb-1">Delivery Notes (Optional)</label>
                            <textarea
                                name="problem_note"
                                rows="2"
                                placeholder="e.g. Gate instructions, call on arrival, or packaging notes..."
                                class="meramot-input"
                            >{{ old('problem_note') }}</textarea>
                        @else
                            <label class="block font-bold text-[var(--foreground)] mb-1" data-i18n="device_notes_optional">Device Model &amp; Notes (Optional)</label>
                            <textarea
                                name="problem_note"
                                rows="2"
                                placeholder="e.g. iPhone 13 Pro Max (Graphite), issue notes or testing instructions..."
                                class="meramot-input"
                            >{{ old('problem_note') }}</textarea>
                        @endif
                    </div>

                    <!-- Hidden Payment & Voucher Inputs Synced from Right Card -->
                    <input type="hidden" name="payment_method" :value="paymentMethod">
                    <input type="hidden" name="voucher_code" value="{{ $appliedVoucher ?? '' }}">
                </form>
            </div>

            <!-- ── Right Column: Sticky Direct-Order & Payment Summary ── -->
            <div class="min-w-0 meramot-panel p-5 md:p-6 lg:sticky lg:top-24 space-y-5 pb-[calc(1.25rem+env(safe-area-inset-bottom))] md:pb-6">
                <div>
                    <p class="text-[10px] font-semibold uppercase tracking-wider text-[var(--muted-foreground)]" data-i18n="order_summary">Order Summary</p>
                    <h2 class="text-xl font-bold text-[var(--foreground)] mt-0.5" data-i18n="checkout_payment">Checkout &amp; Payment</h2>
                </div>

                <!-- Single-Voucher "Apply a voucher" Dialog -->
                @include('partials.voucher-modal', [
                    'applyActionUrl' => route('cart.voucher.apply'),
                    'removeActionUrl' => route('cart.voucher.remove'),
                    'appliedCode' => $appliedVoucher ?? null,
                    'appliedLabel' => $voucherLabel ?? null,
                    'appliedDiscount' => $discountAmount ?? 0,
                    'availableVouchers' => $availableCheckoutVouchers ?? [],
                ])
                <template x-if="paymentMismatchWarning">
                    <div class="rounded-lg border border-amber-300 bg-amber-50 px-3 py-2 text-[11px] font-semibold text-amber-950">
                        <i class="fa-solid fa-triangle-exclamation text-amber-700 mr-1"></i>
                        <span x-text="paymentMismatchWarning"></span>
                    </div>
                </template>

                <div class="space-y-2 text-xs border-y border-[var(--border)] py-4">
                    @if(!empty($hasInstallationInCart) && !empty($isSparePartCart))
                        <div class="flex items-center justify-between gap-2">
                            <span class="text-[var(--muted-foreground)]">Parts Price</span>
                            <span class="font-bold text-[var(--foreground)] shrink-0 tabular-nums">৳{{ number_format($partsOnlySubtotal ?? $total, 2) }}</span>
                        </div>
                        <div class="flex items-center justify-between gap-2">
                            <span class="text-[var(--muted-foreground)]">Workshop Installation</span>
                            @if(!empty($hasPendingInstallationQuote))
                                <span class="font-semibold text-amber-800 shrink-0">Quote requested</span>
                            @else
                                <span class="font-bold text-[var(--foreground)] shrink-0 tabular-nums">+৳{{ number_format($installationSubtotal ?? 0, 2) }}</span>
                            @endif
                        </div>
                    @else
                        <div class="flex items-center justify-between gap-2">
                            <span class="text-[var(--muted-foreground)]">{{ $isRepairMode ? 'Services & Parts Price' : 'Items Price' }}</span>
                            <span class="font-bold text-[var(--foreground)] shrink-0 tabular-nums">৳{{ number_format($total, 2) }}</span>
                        </div>
                    @endif
                    <div class="flex items-center justify-between gap-2">
                        <span class="text-[var(--muted-foreground)]" x-text="logisticsSummaryLabel">{{ $isPureSparePartCart ? ($initReturn === 'IN_SHOP' ? 'Store Pickup' : 'Courier Delivery') : 'Doorstep Pickup & Delivery' }}</span>
                        <span class="font-bold shrink-0 tabular-nums" :class="deliveryFee > 0 ? 'text-[var(--foreground)]' : 'text-emerald-700'">৳<span x-text="deliveryFee.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })">{{ number_format($deliveryQuote['logistics_total'] ?? $regCourierFee, 2) }}</span></span>
                    </div>
                    <div class="flex items-center justify-between gap-2">
                        <span class="text-[var(--muted-foreground)]" data-i18n="buyer_protection_fee">Service &amp; Buyer Protection Fee</span>
                        <span class="font-bold text-[var(--foreground)] shrink-0 tabular-nums">৳{{ number_format($serviceCharge ?? 0, 2) }}</span>
                    </div>
                    <div class="flex items-center justify-between gap-2 pt-1.5 border-t border-[var(--border)]/70">
                        <span class="font-semibold text-[var(--foreground)]">Sub Total</span>
                        <span class="font-semibold text-[var(--foreground)] shrink-0 tabular-nums">৳<span x-text="orderSubTotal.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })">{{ number_format($orderSubtotal ?? ($total + ($serviceCharge ?? 0) + ($deliveryQuote['logistics_total'] ?? $regCourierFee)), 2) }}</span></span>
                    </div>
                    <template x-if="activeDiscount > 0">
                        <div class="flex items-center justify-between gap-2 text-emerald-800 font-bold">
                            <span>Voucher Savings (<span class="font-mono" x-text="appliedVoucher"></span>)</span>
                            <span class="shrink-0 tabular-nums">-৳<span x-text="activeDiscount.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })"></span></span>
                        </div>
                    </template>
                    <div class="pt-2 border-t border-[var(--border)] flex items-center justify-between gap-2 text-base">
                        <span class="font-bold text-[var(--foreground)]" data-i18n="total_payable">Total Payable</span>
                        <span class="text-2xl font-bold text-[var(--accent-dark)] shrink-0 tabular-nums">৳<span x-text="grandTotal.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })">{{ number_format(max(0, ($orderSubtotal ?? ($total + ($serviceCharge ?? 0) + ($deliveryQuote['logistics_total'] ?? $regCourierFee))) - ($discountAmount ?? 0)), 2) }}</span></span>
                    </div>
                </div>

                <!-- Payment Method Selector -->
                <div class="space-y-2 text-xs" role="radiogroup" aria-label="Payment method">
                    <label class="block font-bold text-[var(--foreground)] mb-1" data-i18n="payment_method">Payment Method</label>

                    <!-- Cash on Delivery -->
                    <button
                        type="button"
                        role="radio"
                        :aria-checked="(paymentMethod === 'CASH').toString()"
                        @click="paymentMethod = 'CASH'"
                        :class="paymentMethod === 'CASH' ? 'is-selected' : ''"
                        class="meramot-co-pay-card"
                    >
                        <span class="meramot-co-pay-radio" aria-hidden="true">
                            <span x-show="paymentMethod === 'CASH'" class="meramot-co-pay-radio-dot"></span>
                        </span>
                        <span class="meramot-co-pay-tile meramot-co-pay-tile--cash" aria-hidden="true">
                            <i class="fa-solid fa-money-bill-wave text-sm"></i>
                        </span>
                        <div class="min-w-0 flex-1">
                            <div class="flex flex-wrap items-center gap-1.5">
                                <span class="text-xs font-bold text-[var(--foreground)]" x-text="codLabel">{{ ($isRepairMode ? ($initPickup === 'COURIER' || $initReturn === 'COURIER') : ($initReturn === 'COURIER')) ? 'Cash on Delivery' : ($isRepairMode ? 'Pay at Workshop' : 'Pay at Store') }}</span>
                                <span class="meramot-co-badge--popular rounded px-1.5 py-0.5 text-[9px] font-bold uppercase tracking-wide leading-none">Popular</span>
                            </div>
                            <p class="text-[11px] text-[var(--muted-foreground)] mt-0.5" x-text="codSubtitle">{{ ($isRepairMode ? ($initPickup === 'COURIER' || $initReturn === 'COURIER') : ($initReturn === 'COURIER')) ? ($isRepairMode ? 'Pay courier when device is returned' : 'Pay cash to the courier upon delivery') : ($isRepairMode ? 'Pay cash at the workshop on completion' : 'Pay cash at the store counter on pickup') }}</p>
                        </div>
                    </button>

                    <!-- Card Payment (SSLCommerz) -->
                    <button
                        type="button"
                        role="radio"
                        :aria-checked="(paymentMethod === 'CARD').toString()"
                        @click="paymentMethod = 'CARD'"
                        :class="paymentMethod === 'CARD' ? 'is-selected' : ''"
                        class="meramot-co-pay-card"
                    >
                        <span class="meramot-co-pay-radio" aria-hidden="true">
                            <span x-show="paymentMethod === 'CARD'" class="meramot-co-pay-radio-dot"></span>
                        </span>
                        <span class="meramot-co-pay-tile meramot-co-pay-tile--card" aria-hidden="true">
                            <i class="fa-solid fa-credit-card text-sm"></i>
                        </span>
                        <div class="min-w-0 flex-1">
                            <div class="flex flex-wrap items-center gap-1.5">
                                <span class="text-xs font-bold text-[var(--foreground)]">Card Payment</span>
                                <span class="meramot-co-badge--secure rounded px-1.5 py-0.5 text-[9px] font-bold uppercase tracking-wide leading-none">Secure</span>
                            </div>
                            <p class="text-[11px] text-[var(--muted-foreground)] mt-0.5">Visa, Mastercard, Amex</p>
                        </div>
                        <img src="/images/sslcommerz-logo.svg" alt="SSLCommerz" class="h-4 w-auto shrink-0">
                    </button>

                    <!-- bKash -->
                    <button
                        type="button"
                        role="radio"
                        :aria-checked="(paymentMethod === 'BKASH').toString()"
                        @click="paymentMethod = 'BKASH'"
                        :class="paymentMethod === 'BKASH' ? 'is-selected' : ''"
                        class="meramot-co-pay-card"
                    >
                        <span class="meramot-co-pay-radio" aria-hidden="true">
                            <span x-show="paymentMethod === 'BKASH'" class="meramot-co-pay-radio-dot"></span>
                        </span>
                        <span class="meramot-co-pay-tile meramot-co-pay-tile--bkash bg-pink-50 dark:bg-pink-950/30" aria-hidden="true">
                            <svg viewBox="240 8 235 215" class="h-5 w-5" xmlns="http://www.w3.org/2000/svg" aria-hidden="true">
                                <path d="M327.99 110.75l12.99 58.4 85.01-43.04z" fill="#d12053"/>
                                <path d="M352.16 23.48L328 110.76l98.01 15.35z" fill="#e2136e"/>
                                <path d="M248.31 10.7l101.38 12.11-23.97 86.76z" fill="#d12053"/>
                                <path d="M247.52 27.76h11.29l31.67 40.5z" fill="#9e1638"/>
                                <path d="M428.69 125.55l-29.46-40.77 47.66-8.53z" fill="#d12053"/>
                                <path d="M423.77 137.5l3.04-9.07-74.39 37.74z" fill="#e2136e"/>
                                <path d="M325.91 113.05l15.52 69.77-46.06 37.46z" fill="#9e1638"/>
                                <path d="M442.25 96.97l27.05-.46-19.55-19.89z" fill="#e2136e"/>
                            </svg>
                        </span>
                        <div class="min-w-0 flex-1">
                            <span class="text-xs font-bold text-[var(--foreground)] block">bKash</span>
                            <p class="text-[11px] text-[var(--muted-foreground)] mt-0.5">Pay with bKash mobile wallet</p>
                        </div>
                        <img src="/images/bkash-logo.svg" alt="bKash" data-keep-light class="h-5 w-auto shrink-0 bg-white rounded px-1 py-0.5">
                    </button>
                </div>

                <template x-if="hasPendingInstallationQuote && (paymentMethod === 'BKASH' || paymentMethod === 'CARD')">
                    <div class="rounded-lg border border-amber-300 bg-amber-50 px-3 py-2 text-[11px] font-semibold text-amber-950 dark:border-amber-500/40 dark:bg-amber-950/30 dark:text-amber-200 flex items-start gap-2">
                        <i class="fa-solid fa-circle-info text-amber-700 dark:text-amber-400 mt-0.5 shrink-0"></i>
                        <span>Online payment unlocks after the workshop sends your installation quote and you approve it.</span>
                    </div>
                </template>

                <div class="rounded-lg bg-[var(--mint-100)] border border-[var(--border)] p-3.5 text-[11px] text-[var(--muted-foreground)] leading-relaxed">
                    <i class="fa-solid fa-circle-info text-[var(--accent-dark)] mr-1"></i>
                    @if($isPureSparePartCart)
                        Store confirms stock &amp; dispatches via tracked courier or counter pickup.
                    @else
                        Your order goes straight to the selected workshop. Any extra work identified on the bench always requires your approval first.
                    @endif
                </div>

                <button
                    type="button"
                    x-show="!confirmCountdownActive && !isSubmitting"
                    @click="handleConfirmClick()"
                    class="meramot-btn-primary w-full min-h-[44px] px-6 py-3.5 text-xs sm:text-sm font-bold flex items-center justify-center gap-2"
                >
                    <span data-i18n="confirm_booking">Confirm</span>
                    <i class="fa-solid fa-arrow-right"></i>
                </button>

                <div
                    x-show="confirmCountdownActive"
                    x-cloak
                    class="w-full rounded-[18px] bg-[var(--accent-dark)] text-[var(--accent-foreground)] shadow-lg overflow-hidden"
                    role="status"
                    aria-live="polite"
                >
                    <div class="px-4 py-3 flex items-center justify-between gap-3">
                        <span class="text-xs sm:text-sm font-bold flex items-center gap-1.5">
                            <span>Everything looks good?</span>
                            <span
                                class="inline-flex items-center justify-center min-w-[26px] rounded bg-white/15 dark:bg-[#0f1c12]/15 px-1.5 py-0.5 text-xs font-extrabold tabular-nums"
                                x-text="confirmCountdownSeconds + 's'"
                            >5s</span>
                        </span>
                        <button
                            type="button"
                            @click="cancelConfirmCountdown()"
                            class="rounded-full bg-white/15 hover:bg-white/25 dark:bg-[#0f1c12]/15 dark:hover:bg-[#0f1c12]/25 border border-white/30 dark:border-[#0f1c12]/30 px-3.5 py-1.5 text-xs font-bold text-white dark:text-[#0f1c12] transition whitespace-nowrap inline-flex items-center gap-1.5"
                        >
                            <i class="fa-solid fa-rotate-left"></i>
                            <span>Undo</span>
                        </button>
                    </div>
                    <div class="h-1.5 w-full bg-black/25 dark:bg-[#0f1c12]/20">
                        <div
                            class="h-full bg-emerald-300 dark:bg-[#14532d] transition-[width] duration-75 ease-linear"
                            :style="'width: ' + confirmCountdownProgress.toFixed(1) + '%'"
                        ></div>
                    </div>
                </div>

                <button
                    type="button"
                    disabled
                    x-show="isSubmitting"
                    x-cloak
                    class="w-full min-h-[44px] rounded-full bg-[var(--accent-dark)] opacity-80 px-6 py-3.5 text-xs sm:text-sm font-bold text-[var(--accent-foreground)] shadow-lg flex items-center justify-center gap-2 cursor-wait"
                >
                    <i class="fa-solid fa-spinner fa-spin"></i>
                    <span>Confirming...</span>
                </button>
            </div>

        </div>
    @endif

    @include('partials.sign-in-required-modal')
</div>
@endsection
