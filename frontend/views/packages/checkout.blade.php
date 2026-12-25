@extends('layouts.app')

@section('title', (!empty($isSparePartCart) && empty($hasInstallationInCart)) ? 'Spare Parts Checkout | Meramot' : 'Booking Checkout | Meramot')

{{-- ==========================================================================
     FEATURE R8: Direct-Order Checkout Confirmation Screen
     Assigned Member: Shanid Sajjatuz Islam [23201465]
     Merged UI & Direct-Order Flow: Farhan Tanvir [22299179]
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
@endphp
<script>
window.meramotCheckoutState = function(cfg) {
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
        checkoutAddress: cfg.checkoutAddress,
        checkoutArea: cfg.checkoutArea,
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
            this.profileAddressNotice = '';
            if (loc.address) this.checkoutAddress = loc.address;
            if (loc.area) this.checkoutArea = loc.area;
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
                this.checkoutAddress = this.savedProfileAddress;
                if (this.savedProfileArea) this.checkoutArea = this.savedProfileArea;
                this.profileAddressNotice = '';
                return;
            }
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
            const form = document.getElementById('checkout-order-form');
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
        togglingInstall: false,
        toggleCheckoutInstallation(itemKey, enabled) {
            if (this.togglingInstall) return;
            this.togglingInstall = true;
            this.cancelConfirmCountdown();
            const form = document.getElementById('checkout-order-form');
            const phoneEl = form ? form.querySelector('input[name="phone"]') : null;
            const noteEl = form ? form.querySelector('textarea[name="problem_note"]') : null;
            const draftHook = () => {
                try {
                    sessionStorage.setItem('meramot_checkout_draft', JSON.stringify({
                        ts: Date.now(),
                        phone: phoneEl ? phoneEl.value : '',
                        problem_note: noteEl ? noteEl.value : '',
                        checkoutAddress: this.checkoutAddress || '',
                        checkoutArea: this.checkoutArea || '',
                        scheduleType: this.scheduleType,
                        deliveryType: this.deliveryType,
                        paymentMethod: this.paymentMethod,
                    }));
                } catch {}
            };
            if (window.toggleCartInstallation) {
                window.toggleCartInstallation(itemKey, enabled, draftHook);
            } else {
                draftHook();
                const token = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
                fetch(`/cart/installation/${encodeURIComponent(itemKey)}`, {
                    method: 'PATCH',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': token },
                    body: JSON.stringify({ include_installation: !!enabled }),
                }).finally(() => window.location.reload());
            }
        },
        init() {
            ['pickupMethod', 'returnMethod', 'deliveryType', 'paymentMethod', 'scheduleType'].forEach((prop) => {
                this.$watch(prop, () => this.cancelConfirmCountdown());
            });
            try {
                const rawDraft = sessionStorage.getItem('meramot_checkout_draft');
                if (rawDraft) {
                    sessionStorage.removeItem('meramot_checkout_draft');
                    const draft = JSON.parse(rawDraft);
                    if (draft && (!draft.ts || Date.now() - draft.ts < 60000)) {
                        const form = document.getElementById('checkout-order-form');
                        const phoneEl = form ? form.querySelector('input[name="phone"]') : null;
                        const noteEl = form ? form.querySelector('textarea[name="problem_note"]') : null;
                        if (phoneEl && draft.phone) phoneEl.value = draft.phone;
                        if (noteEl && draft.problem_note) noteEl.value = draft.problem_note;
                        if (draft.checkoutAddress) this.checkoutAddress = draft.checkoutAddress;
                        if (draft.checkoutArea) this.checkoutArea = draft.checkoutArea;
                        if (draft.scheduleType) this.scheduleType = draft.scheduleType;
                        if (draft.deliveryType) this.deliveryType = draft.deliveryType;
                        if (draft.paymentMethod) {
                            const pm = String(draft.paymentMethod).toUpperCase();
                            this.paymentMethod = pm === 'SSLCOMMERZ' ? 'CARD' : (['CASH', 'CARD', 'BKASH'].includes(pm) ? pm : 'BKASH');
                        }
                    }
                }
            } catch {}
        }
    };
};
</script>
@php
    $rawInitPay = strtoupper((string) old('payment_method', $appliedVoucherMeta['required_payment_method'] ?? 'BKASH'));
    if ($rawInitPay === 'SSLCOMMERZ') {
        $rawInitPay = 'CARD';
    }
    $initPaymentMethod = in_array($rawInitPay, ['CASH', 'CARD', 'BKASH'], true) ? $rawInitPay : 'BKASH';
@endphp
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
<div class="mx-auto max-w-5xl px-3 py-3 sm:px-4 sm:py-5 md:px-6" x-data="window.meramotCheckoutState({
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
    paymentMethod: @js($initPaymentMethod),
    checkoutAddress: @js(old('address', auth()->user()->address ?? ($customerLocation['address'] ?? ''))),
    checkoutArea: @js(old('area', auth()->user()->area ?? ($customerLocation['area'] ?? ''))),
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
    signInUrl: @js(route('login', ['intended' => '/cart/checkout'])),
    registerUrl: @js(route('register', ['intended' => '/cart/checkout']))
})" @meramot-location-changed.window="applyMapLocation($event.detail)" @keydown.escape.window="if (confirmCountdownActive) cancelConfirmCountdown(); if (signInModalOpen) closeSignInPrompt();">
    <div class="mb-6 flex flex-wrap items-end justify-between gap-3">
        <div>
            <div class="flex flex-wrap items-center gap-2 text-xs text-[var(--muted-foreground)] mb-1">
                <a href="{{ route('cart.view') }}" class="hover:underline" data-i18n="back_to_cart">&larr; Back to Cart</a>
                <span>&middot;</span>
                <a href="{{ route('packages.catalog') }}" class="hover:underline">Fixed Packages</a>
                <span>&middot;</span>
                <a href="{{ route('spare-parts.index') }}" class="hover:underline">Spare Parts</a>
            </div>
            <h1 class="text-xl md:text-2xl font-bold tracking-tight text-[var(--foreground)]"@if(!$isPureSparePartCart) data-i18n="booking_checkout"@endif>{{ $isPureSparePartCart ? 'Spare Parts Checkout' : 'Booking Checkout' }}</h1>
        </div>
        <a href="/requests" class="meramot-btn-secondary !px-3.5 !py-1.5 text-xs font-semibold shrink-0">
            My Orders
        </a>
    </div>

    @if(session('error'))
        <div class="mb-5 rounded-[18px] border border-rose-300 bg-rose-50 px-4 py-3 text-xs font-bold text-rose-900 flex flex-wrap items-center justify-between gap-3 shadow-sm">
            <div class="flex items-center gap-2 min-w-0">
                <i class="fa-solid fa-circle-exclamation text-rose-700 shrink-0"></i>
                <span>{{ session('error') }}</span>
            </div>
            <div class="flex flex-wrap items-center gap-2 shrink-0 text-[11px]">
                <a href="{{ route('packages.catalog') }}" class="underline font-bold">Fixed Packages</a>
                <span>&middot;</span>
                <a href="{{ route('spare-parts.index') }}" class="underline font-bold">Spare Parts</a>
                <span>&middot;</span>
                <a href="/requests" class="underline font-bold">My Orders</a>
            </div>
        </div>
    @endif

    @if(session('warning'))
        <div class="mb-5 rounded-[18px] border border-amber-300 bg-amber-50 px-4 py-3 text-xs font-bold text-amber-950 flex items-center gap-2 shadow-sm">
            <i class="fa-solid fa-triangle-exclamation text-amber-700 shrink-0"></i>
            <span>{{ session('warning') }}</span>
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
                <a href="{{ route('packages.catalog') }}" class="underline">Fixed Packages</a>
                <span>&middot;</span>
                <a href="{{ route('spare-parts.index') }}" class="underline">Spare Parts</a>
                <span>&middot;</span>
                <a href="/requests" class="underline">My Orders</a>
            </div>
        </div>
    @endif

    <form id="checkout-order-form" action="{{ route('cart.place') }}" method="POST" @submit.prevent="handleConfirmClick()" class="grid gap-6 lg:grid-cols-[minmax(0,1.55fr)_minmax(0,1fr)] items-start text-xs">
        @csrf

        <!-- Left: Order Items & Pickup Details -->
        <div class="min-w-0 space-y-6">
            <div class="meramot-panel p-5 md:p-6 space-y-4">
                <h2 class="text-base font-bold text-[var(--foreground)] border-b border-[var(--border)] pb-3"@if(!$isPureSparePartCart) data-i18n="workshop_pickup_details"@endif>
                    {{ $isPureSparePartCart ? 'Seller & Delivery Details' : 'Workshop & Pickup Details' }}
                </h2>

                <div class="min-w-0">
                    <label class="block font-bold text-[var(--foreground)] mb-1">
                        {{ $isPureSparePartCart ? 'Seller Store' : (!empty($isSparePartCart) ? 'Dispatched By Seller Workshop' : 'Assigned Local Workshop') }}
                    </label>
                    @if((!empty($shopLocked) || !empty($isSparePartCart)) && isset($activeShop) && $activeShop)
                        <input type="hidden" name="shop_id" value="{{ $activeShop->id }}">
                        <div class="rounded-lg border border-[var(--border)] bg-[var(--mint-100)] px-4 py-2.5 font-bold text-[var(--foreground)] flex flex-wrap items-center justify-between gap-2">
                            <span>
                                ✔ {{ $activeShop->name }}{{ $activeShop->display_branch_tag ? ' [' . $activeShop->display_branch_tag . ']' : '' }}
                            </span>
                            <span class="text-[11px] text-[var(--muted-foreground)]">
                                📍 {{ collect([$activeShop->area, $activeShop->city])->filter()->unique()->implode(', ') }}
                            </span>
                        </div>
                    @else
                        <select name="shop_id" class="w-full min-w-0 max-w-full truncate rounded-lg border border-[var(--border)] bg-[var(--mint-100)] px-4 py-2.5 font-semibold text-[var(--foreground)] outline-none">
                            @forelse($verifiedShops ?? [] as $vShop)
                                <option value="{{ $vShop->id }}" {{ (isset($activeShop) && $activeShop && $activeShop->id === $vShop->id) ? 'selected' : '' }}>
                                    {{ \Illuminate\Support\Str::limit($vShop->name, 26) }}{{ $vShop->display_branch_tag ? ' [' . \Illuminate\Support\Str::limit($vShop->display_branch_tag, 18) . ']' : ' (' . \Illuminate\Support\Str::limit($vShop->area ?: $vShop->city, 16) . ')' }} • {{ (float) $vShop->rating > 0 ? '★' . number_format($vShop->rating, 1) : 'Verified' }}{{ isset($vShop->distance_km) ? ' • ' . number_format($vShop->distance_km, 1) . ' km' : '' }}
                                </option>
                            @empty
                                <option value="">Nearest Verified Workshop</option>
                            @endforelse
                        </select>
                    @endif
                </div>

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

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <div>
                        <label class="block font-bold text-[var(--foreground)] mb-1" x-text="isPureSparePartCart ? (isCourierMode ? 'Delivery Schedule *' : 'Store Pickup Schedule *') : (isCourierMode ? 'Handover Schedule *' : 'Visit Schedule *')">{{ $isPureSparePartCart ? ($initReturn === 'IN_SHOP' ? 'Store Pickup Schedule *' : 'Delivery Schedule *') : 'Handover Schedule *' }}</label>
                        <select name="schedule_type" x-model="scheduleType" class="w-full min-w-0 max-w-full rounded-lg border border-[var(--border)] bg-[var(--mint-100)] px-4 py-2.5 font-semibold text-[var(--foreground)] outline-none">
                            <option value="NOW" x-text="isPureSparePartCart ? (isCourierMode ? 'Dispatch Now' : 'Collect at store once confirmed') : (isCourierMode ? 'Dispatch Now' : 'Drop Off Today')">Dispatch Now</option>
                            <option value="LATER" data-i18n="schedule_later">Schedule for Later</option>
                        </select>
                    </div>
                    <div x-show="isCourierMode" x-cloak>
                        <label class="block font-bold text-[var(--foreground)] mb-1">Delivery Speed *</label>
                        <select name="delivery_type" x-model="deliveryType" :disabled="!isCourierMode" class="w-full min-w-0 max-w-full rounded-lg border border-[var(--border)] bg-[var(--mint-100)] px-4 py-2.5 font-semibold text-[var(--foreground)] outline-none">
                            <option value="REGULAR">Standard Courier (৳<span x-text="regularCourierPreview">{{ number_format($regCourierFee, 0) }}</span>)</option>
                            <option value="EXPRESS">Express Courier (৳<span x-text="expressCourierPreview">{{ number_format($expCourierFee, 0) }}</span>)</option>
                        </select>
                    </div>
                </div>

                @if(isset($activeShop) && $activeShop)
                    <div x-show="!isCourierMode" x-cloak class="rounded-lg border border-emerald-300 bg-emerald-50/75 p-4 text-xs space-y-1">
                        <div class="font-bold text-emerald-950 flex items-center gap-2">
                            <i class="fa-solid fa-store text-emerald-700"></i>
                            <span>{{ $isPureSparePartCart ? 'Store Pickup Counter (Zero Delivery Fee)' : 'In-Shop Service Location (Zero Delivery Fee)' }}</span>
                        </div>
                        <p class="font-bold text-[var(--foreground)]">{{ $activeShop->name }}{{ $activeShop->display_branch_tag ? ' [' . $activeShop->display_branch_tag . ']' : '' }}</p>
                        <p class="text-[var(--muted-foreground)]">{{ $activeShop->public_address }}</p>
                        <p class="text-[11px] text-emerald-800 pt-0.5">{{ $isPureSparePartCart ? 'Collect your items at the store counter during opening hours. All payments remain protected through Meramot.' : 'Bring your device to the counter during service hours. All payments remain protected through Meramot.' }}</p>
                    </div>
                @endif

                <div x-show="scheduleType === 'LATER'" x-cloak>
                    <label class="block font-bold text-[var(--foreground)] mb-1" data-i18n="preferred_datetime_req">Preferred Date &amp; Time *</label>
                    <input
                        type="datetime-local"
                        name="scheduled_at"
                        :required="scheduleType === 'LATER'"
                        value="{{ old('scheduled_at') }}"
                        class="w-full sm:w-72 rounded-lg border border-[var(--border)] bg-[var(--mint-100)] px-4 py-2.5 text-xs font-semibold text-[var(--foreground)] outline-none"
                    >
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <div>
                        <div class="flex items-center justify-between gap-2 mb-1">
                            <label class="block font-bold text-[var(--foreground)]" data-i18n="contact_phone">Contact Phone *</label>
                            @auth
                                @if(empty(auth()->user()->phone))
                                    <a href="/profile?edit=1" class="text-[10px] font-bold text-[var(--accent-dark)] hover:underline whitespace-nowrap">Manage Profile</a>
                                @endif
                            @endauth
                        </div>
                        <input
                            type="tel"
                            name="phone"
                            autocomplete="tel"
                            inputmode="tel"
                            maxlength="14"
                            required
                            placeholder="01XXXXXXXXX"
                            value="{{ old('phone', auth()->check() ? (auth()->user()->phone ?? '') : '') }}"
                            class="meramot-input"
                        >
                    </div>
                    <div x-show="isCourierMode" x-cloak>
                        <label class="block font-bold text-[var(--foreground)] mb-1">Area</label>
                        <input
                            type="text"
                            name="area"
                            autocomplete="address-level3"
                            x-model="checkoutArea"
                            placeholder="e.g. Banani, Panthapath"
                            class="meramot-input"
                        >
                    </div>
                </div>

                <div x-show="isCourierMode" x-cloak>
                    <div class="flex flex-wrap items-center justify-between gap-2 mb-1.5">
                        <label class="block font-bold text-[var(--foreground)]" x-text="addressHeading">Pickup &amp; Delivery Address *</label>
                        <div class="flex items-center gap-2">
                            <button
                                type="button"
                                @click="useSavedProfileAddress()"
                                class="meramot-btn-secondary !px-3 !py-1.5 text-[10px] font-bold text-[var(--accent-dark)] whitespace-nowrap"
                            >
                                Saved Profile
                            </button>
                            <button
                                type="button"
                                @click="profileAddressNotice = ''; $dispatch('meramot-open-location-modal')"
                                class="meramot-btn-primary !px-3 !py-1.5 text-[10px] font-bold whitespace-nowrap"
                            >
                                <i class="fa-solid fa-location-dot mr-1"></i>Pick on Map
                            </button>
                        </div>
                    </div>
                    <template x-if="profileAddressNotice">
                        <div class="mb-2 rounded-lg border border-amber-300 bg-amber-50 px-3 py-2 text-[11px] font-semibold text-amber-950 flex flex-wrap items-center justify-between gap-2">
                            <span x-text="profileAddressNotice"></span>
                            <a href="/profile?edit=1" class="underline font-bold text-amber-900 whitespace-nowrap">Manage Profile</a>
                        </div>
                    </template>
                    <textarea name="address" x-model="checkoutAddress" rows="3" :required="isCourierMode" placeholder="House or Flat #, Road #, Area, City" class="meramot-input"></textarea>
                </div>

                <div>
                    @if($isPureSparePartCart)
                        <label class="block font-bold text-[var(--foreground)] mb-1">Delivery Notes (Optional)</label>
                        <textarea name="problem_note" rows="2" placeholder="Gate instructions, call on arrival, or packaging notes..." class="meramot-input">{{ old('problem_note') }}</textarea>
                    @else
                        <label class="block font-bold text-[var(--foreground)] mb-1" data-i18n="device_notes_optional">Device Model &amp; Notes (Optional)</label>
                        <textarea name="problem_note" rows="2" placeholder="Device model or bench handling notes..." class="meramot-input">{{ old('problem_note') }}</textarea>
                    @endif
                </div>
            </div>
        </div>

        <!-- Right: Summary & Payment -->
        <div class="min-w-0 meramot-panel p-5 md:p-6 lg:sticky lg:top-24 space-y-4 pb-[calc(1.25rem+env(safe-area-inset-bottom))] md:pb-6">
            <h2 class="text-base font-bold text-[var(--foreground)]" data-i18n="order_summary">Order Summary</h2>

            <div class="space-y-3 border-b border-[var(--border)] pb-3">
                @foreach($cart as $coKey => $item)
                    @php
                        $coIsSpare = ($item['source'] ?? '') === 'SPARE_PART';
                        $coQty = (int) ($item['quantity'] ?? 1);
                        $coUnit = (float) ($item['price'] ?? 0);
                        $coPartUnit = $coIsSpare ? (float) ($item['part_unit_price'] ?? $coUnit) : $coUnit;
                        $coNormUnit = (float) ($item['normal_unit_price'] ?? $coPartUnit);
                        $coInstallIncluded = $coIsSpare && !empty($item['include_installation']);
                        $coInstallMode = (string) ($item['installation_pricing_mode'] ?? 'NONE');
                        $coPresetFee = (float) ($item['vendor_preset_install_fee'] ?? 0);
                        $coMaxInstallQty = (int) ($item['max_install_qty'] ?? 3);
                    @endphp
                    <div class="space-y-2">
                        <div class="flex justify-between gap-2">
                            <span class="min-w-0 text-[var(--foreground)] break-words">{{ $item['base_title'] ?? $item['title'] }} × {{ $coQty }}</span>
                            <span class="font-bold {{ $coNormUnit > $coPartUnit ? 'text-red-600' : 'text-[var(--accent-dark)]' }} shrink-0 tabular-nums">
                                @if($coNormUnit > $coPartUnit)
                                    <span class="text-[11px] font-semibold text-slate-400 line-through mr-1">৳{{ number_format($coNormUnit * $coQty) }}</span>
                                @endif
                                ৳{{ number_format($coPartUnit * $coQty) }}
                            </span>
                        </div>
                        @if($coIsSpare && empty($isVendorBuyer) && !empty($item['supports_installation']))
                            @if($coQty <= $coMaxInstallQty)
                                <label class="flex items-start justify-between gap-2.5 rounded-lg border {{ $coInstallIncluded ? 'border-[var(--accent-dark)] bg-[var(--mint-100)]/80' : 'border-[var(--border)] bg-[var(--mint-50)]/60' }} px-3 py-2 cursor-pointer transition">
                                    <span class="flex items-start gap-2 min-w-0">
                                        <input
                                            type="checkbox"
                                            {{ $coInstallIncluded ? 'checked' : '' }}
                                            :disabled="togglingInstall"
                                            @change="toggleCheckoutInstallation(@js((string) $coKey), $event.target.checked)"
                                            class="mt-0.5 h-3.5 w-3.5 rounded border-[var(--border)] text-[var(--accent-dark)] focus:ring-[var(--accent-dark)] shrink-0"
                                        >
                                        <span class="min-w-0">
                                            <span class="block font-bold text-[var(--foreground)]">Workshop Installation</span>
                                            @if($coInstallMode === 'FIXED' && $coPresetFee > 0)
                                                <span class="block text-[10px] text-[var(--muted-foreground)]">
                                                    Fixed workshop rate ({{ $coQty > 1 ? $coQty . ' × ৳' . number_format($coPresetFee, 0) : 'per unit' }})
                                                </span>
                                            @else
                                                <span class="block text-[10px] text-amber-900">
                                                    {{ $coInstallIncluded ? 'Vendor will quote price per unit before final confirmation.' : 'Ask vendor to confirm & quote price per unit.' }}
                                                </span>
                                            @endif
                                        </span>
                                    </span>
                                    <span class="shrink-0 text-[11px] font-bold tabular-nums {{ $coInstallMode === 'FIXED' ? 'text-emerald-800' : 'text-amber-800' }}">
                                        @if($coInstallMode === 'FIXED' && $coPresetFee > 0)
                                            +৳{{ number_format($coPresetFee * $coQty, 0) }}
                                        @else
                                            Ask Quote
                                        @endif
                                    </span>
                                </label>
                            @else
                                <p class="text-[10px] text-[var(--muted-foreground)]">
                                    Workshop installation available for non-bulk orders (1–{{ $coMaxInstallQty }} units).
                                </p>
                            @endif
                        @endif
                    </div>
                @endforeach
            </div>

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

            <div class="space-y-1.5">
                @if(!empty($hasInstallationInCart) && !empty($isSparePartCart))
                    <div class="flex justify-between gap-2 text-[var(--muted-foreground)]">
                        <span>Parts Price</span>
                        <span class="shrink-0 font-semibold text-[var(--foreground)] tabular-nums">৳{{ number_format($partsOnlySubtotal ?? $total, 2) }}</span>
                    </div>
                    <div class="flex justify-between gap-2 text-[var(--muted-foreground)]">
                        <span>Workshop Installation</span>
                        @if(!empty($hasPendingInstallationQuote))
                            <span class="shrink-0 font-semibold text-amber-800">Quote requested</span>
                        @else
                            <span class="shrink-0 font-semibold text-[var(--foreground)] tabular-nums">+৳{{ number_format($installationSubtotal ?? 0, 2) }}</span>
                        @endif
                    </div>
                @else
                    <div class="flex justify-between gap-2 text-[var(--muted-foreground)]">
                        <span>{{ $isRepairMode ? 'Services & Parts Price' : 'Items Price' }}</span>
                        <span class="shrink-0 font-semibold text-[var(--foreground)] tabular-nums">৳{{ number_format($total, 2) }}</span>
                    </div>
                @endif
                <div class="flex justify-between gap-2 text-[var(--muted-foreground)]">
                    <span x-text="logisticsSummaryLabel">{{ $isPureSparePartCart ? ($initReturn === 'IN_SHOP' ? 'Store Pickup' : 'Courier Delivery') : 'Doorstep Pickup & Delivery' }}</span>
                    <span class="shrink-0 font-semibold tabular-nums" :class="deliveryFee > 0 ? 'text-[var(--foreground)]' : 'text-emerald-700'">৳<span x-text="deliveryFee.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })">{{ number_format($deliveryQuote['logistics_total'] ?? $regCourierFee, 2) }}</span></span>
                </div>
                <div class="flex justify-between gap-2 text-[var(--muted-foreground)]">
                    <span data-i18n="buyer_protection_fee">Service &amp; Buyer Protection Fee</span>
                    <span class="shrink-0 font-semibold text-[var(--foreground)] tabular-nums">৳{{ number_format($serviceCharge ?? 0, 2) }}</span>
                </div>
                <div class="flex justify-between gap-2 pt-1.5 border-t border-[var(--border)]/70 font-semibold text-[var(--foreground)]">
                    <span>Sub Total</span>
                    <span class="shrink-0 tabular-nums">৳<span x-text="orderSubTotal.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })">{{ number_format($orderSubtotal ?? ($total + ($serviceCharge ?? 0) + ($deliveryQuote['logistics_total'] ?? $regCourierFee)), 2) }}</span></span>
                </div>
                <template x-if="activeDiscount > 0">
                    <div class="flex justify-between gap-2 text-emerald-800 font-bold">
                        <span>Voucher (<span class="font-mono" x-text="appliedVoucher"></span>)</span>
                        <span class="shrink-0 tabular-nums">-৳<span x-text="activeDiscount.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })"></span></span>
                    </div>
                </template>
                <div class="pt-2 border-t border-[var(--border)] flex justify-between gap-2 text-base font-bold text-[var(--foreground)]">
                    <span data-i18n="total_label">Total Payable</span>
                    <span class="text-[var(--accent-dark)] shrink-0 tabular-nums">৳<span x-text="grandTotal.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })">{{ number_format(max(0, ($orderSubtotal ?? ($total + ($serviceCharge ?? 0) + ($deliveryQuote['logistics_total'] ?? $regCourierFee))) - ($discountAmount ?? 0)), 2) }}</span></span>
                </div>
            </div>

            <input type="hidden" name="voucher_code" value="{{ $appliedVoucher ?? '' }}">

            <div class="space-y-2" role="radiogroup" aria-label="Payment method">
                <label class="block font-bold text-[var(--foreground)] mb-1" data-i18n="payment_method">Payment Method</label>
                <input type="hidden" name="payment_method" :value="paymentMethod">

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

            <button
                type="button"
                x-show="!confirmCountdownActive && !isSubmitting"
                @click="handleConfirmClick()"
                class="meramot-btn-primary w-full min-h-[44px] py-3.5 px-5 font-bold flex items-center justify-center gap-2"
            >
                <span data-i18n="confirm_booking">Confirm</span>
                <i class="fa-solid fa-arrow-right"></i>
            </button>

            <div
                x-show="confirmCountdownActive"
                x-cloak
                class="w-full rounded-[18px] bg-[var(--accent-dark)] text-[var(--accent-foreground)] shadow overflow-hidden"
                role="status"
                aria-live="polite"
            >
                <div class="px-4 py-3 flex items-center justify-between gap-3">
                    <span class="text-xs font-bold flex items-center gap-1.5">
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
                class="w-full min-h-[44px] rounded-full bg-[var(--accent-dark)] opacity-80 py-3 px-5 font-bold text-[var(--accent-foreground)] shadow flex items-center justify-center gap-2 cursor-wait"
            >
                <i class="fa-solid fa-spinner fa-spin"></i>
                <span>Confirming...</span>
            </button>
        </div>
    </form>

    @include('partials.sign-in-required-modal')
</div>
@endsection
