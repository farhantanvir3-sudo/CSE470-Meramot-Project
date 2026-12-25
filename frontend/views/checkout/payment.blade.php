{{--
=============================================================================
FEATURE R17: Online Payment Gateway (SSLCommerz / MFS Escrow) & PDF Invoice
=============================================================================
Assigned Member: Md. Nawshad Zaman Khan [Student ID: 23301622]
Sprint: Sprint 2
Architectural Layer: View (Checkout/Payment)
Controller: PaymentGatewayController@showCheckout, initiatePayment
=============================================================================
--}}
@extends('layouts.app')

@section('title', 'Secure Checkout | Meramot')

@section('content')
@php
    $b = $breakdown ?? \App\Http\Controllers\PaymentGatewayController::computeCheckoutBreakdown($repairRequest);
    $wfMeta = $repairRequest->workflowMeta($b);
    $payCtx = $repairRequest->paymentContext($b);
    $isPureSparePart = ($wfMeta['archetype'] ?? '') === \App\Services\OrderWorkflowResolver::ARCHETYPE_SPARE_PART_RETAIL;
    $isDirectService = $b['is_direct_service'];
    $servicesSubtotal = $b['services_subtotal'];
    $escrowFee = $b['escrow_fee'];
    $ratePctLabel = rtrim(rtrim(number_format((float) ($b['commission_rate_pct'] ?? 8), 2), '0'), '.');
    $deliveryFee = $b['delivery_fee'];
    $discountAmount = $b['discount_amount'];
    $totalPayable = $b['total_payable'];
    $quoteItems = $b['quote_items'];
    $acceptedBidCost = $servicesSubtotal;
    $paidTxn = $paidTransaction ?? null;
    $invoiceDoc = $latestInvoice ?? null;
    $rawDefaultMethod = strtoupper((string) ($preferredChannel ?? 'BKASH'));
    $defaultMethod = in_array($rawDefaultMethod, ['CASH', 'CARD', 'BKASH'], true) ? $rawDefaultMethod : 'BKASH';
    $voucherCode = (string) ($repairRequest->voucher_code ?? '');
    $rawVoucherMethod = strtoupper(trim((string) ($repairRequest->voucher?->required_payment_method ?? '')));
    $normalizedVoucherMethod = $rawVoucherMethod === 'SSLCOMMERZ' ? 'CARD' : $rawVoucherMethod;
    $voucherPaymentLabel = match ($normalizedVoucherMethod) {
        'CARD' => 'Card Payment',
        'BKASH' => 'bKash',
        'CASH' => $payCtx['cod_label'] ?? 'Cash on Delivery',
        default => $normalizedVoucherMethod,
    };
    $codConfirmCta = 'Confirm ' . $payCtx['cod_label'] . ' ৳' . number_format($totalPayable, 2);
    $onlineConfirmCta = 'Proceed to Payment ৳' . number_format($totalPayable, 2);
@endphp

<style>
    .meramot-pay-card {
        display: flex;
        align-items: center;
        gap: 0.75rem;
        width: 100%;
        padding: 0.95rem 1.05rem;
        border-radius: 20px;
        border: 1.5px solid var(--tile-border-idle, var(--border));
        background-color: var(--card);
        text-align: left;
        cursor: pointer;
        transition: border-color 180ms ease, background-color 180ms ease, box-shadow 180ms ease, transform 180ms ease;
    }
    .meramot-pay-card:hover {
        border-color: var(--tile-border-hover, #14532d);
        background-color: var(--mint-100);
        box-shadow: 0 0 0 1px var(--tile-border-hover, #14532d), 0 8px 18px -8px var(--console-glow, rgba(20, 83, 45, 0.22));
    }
    .meramot-pay-card.is-selected {
        border-color: var(--tile-border-hover, #14532d);
        background-color: var(--mint-100);
        box-shadow: 0 0 0 2px var(--tile-border-hover, #14532d), 0 10px 22px -10px var(--console-glow, rgba(20, 83, 45, 0.25));
    }
    .dark .meramot-pay-card {
        background-color: #18221c;
        border-color: rgba(74, 222, 128, 0.28);
    }
    .dark .meramot-pay-card:hover {
        border-color: #39ff7a;
        background-color: var(--mint-200);
        box-shadow: 0 0 0 1px #39ff7a, 0 0 16px -4px rgba(57, 255, 122, 0.38);
    }
    .dark .meramot-pay-card.is-selected {
        border-color: #39ff7a;
        background-color: var(--mint-200);
        box-shadow: 0 0 0 2px #39ff7a, 0 0 20px -2px rgba(57, 255, 122, 0.42);
    }
    .meramot-pay-radio {
        width: 1.15rem;
        height: 1.15rem;
        border-radius: 9999px;
        border: 2px solid var(--muted-foreground);
        display: inline-flex;
        align-items: center;
        justify-content: center;
        flex-shrink: 0;
        background-color: transparent;
        transition: border-color 150ms ease;
    }
    .meramot-pay-card.is-selected .meramot-pay-radio {
        border-color: var(--accent-dark);
    }
    .meramot-pay-radio-dot {
        width: 0.55rem;
        height: 0.55rem;
        border-radius: 9999px;
        background-color: var(--accent-dark);
    }
    .meramot-pay-tile {
        width: 2.5rem;
        height: 2.5rem;
        border-radius: 0.625rem;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        flex-shrink: 0;
    }
    .meramot-pay-tile--cash {
        background-color: #fef3c7;
        color: #b45309;
    }
    .dark .meramot-pay-tile--cash {
        background-color: rgba(245, 158, 11, 0.18);
        color: #fcd34d;
    }
    .meramot-pay-tile--card {
        background-color: #dbeafe;
        color: #1d4ed8;
    }
    .dark .meramot-pay-tile--card {
        background-color: rgba(59, 130, 246, 0.2);
        color: #93c5fd;
    }
    .meramot-pay-tile--bkash {
        background-color: #fdf2f8;
        color: #e2136e;
    }
    .dark .meramot-pay-tile--bkash {
        background-color: rgba(226, 19, 110, 0.18);
        color: #f9a8d4;
    }
    .meramot-pay-badge--popular {
        background-color: #fef3c7;
        color: #92400e;
        border: 1px solid #fcd34d;
    }
    .dark .meramot-pay-badge--popular {
        background-color: rgba(245, 158, 11, 0.18);
        color: #fde68a;
        border-color: rgba(251, 191, 36, 0.4);
    }
    .meramot-pay-badge--secure {
        background-color: #d1fae5;
        color: #065f46;
        border: 1px solid #6ee7b7;
    }
    .dark .meramot-pay-badge--secure {
        background-color: rgba(16, 185, 129, 0.18);
        color: #6ee7b7;
        border-color: rgba(52, 211, 153, 0.4);
    }
</style>

<div class="mx-auto max-w-3xl px-4 py-6 md:px-6 space-y-5" x-data="{ selectedChannel: @js($defaultMethod), agreedTerms: true, voucherCode: @js($voucherCode), requiredPaymentMethod: @js($normalizedVoucherMethod), requiredPaymentLabel: @js($voucherPaymentLabel) }">
    <!-- Breadcrumb & Quick Return -->
    <div class="flex flex-wrap items-center justify-between gap-2 text-xs text-[var(--muted-foreground)]">
        <div class="flex items-center gap-2 min-w-0">
            <a href="/" class="hover:underline">Home</a>
            <span>›</span>
            <a href="{{ route('requests.track', $repairRequest->id) }}" class="hover:underline">Order #{{ $repairRequest->id }}</a>
            <span>›</span>
            <span class="text-[var(--foreground)] font-semibold">Secure Payment Checkout</span>
        </div>
        <a href="{{ route('requests.track', $repairRequest->id) }}" class="meramot-btn-secondary !px-3.5 !py-1.5 text-[11px] font-semibold shrink-0">
            <i class="fa-solid fa-arrow-left text-[10px]"></i> Back to Order Tracker
        </a>
    </div>

    @if(session('error'))
        <div class="rounded-[18px] border border-red-300 dark:border-rose-500/40 bg-red-50 dark:bg-rose-950/35 p-4 text-xs text-red-900 dark:text-rose-200 flex items-start gap-3">
            <i class="fa-solid fa-circle-xmark text-red-600 dark:text-rose-400 mt-0.5"></i>
            <div>
                <p class="font-semibold">Payment Authorization Failed</p>
                <p class="mt-0.5">{{ session('error') }}</p>
            </div>
        </div>
    @endif

    @if(session('warning'))
        <div class="rounded-[18px] border border-amber-300 dark:border-amber-500/40 bg-amber-50 dark:bg-amber-950/35 p-4 text-xs text-amber-950 dark:text-amber-200 flex items-start gap-3">
            <i class="fa-solid fa-triangle-exclamation text-amber-700 dark:text-amber-400 mt-0.5"></i>
            <div>
                <p class="font-semibold">Payment Session Interrupted</p>
                <p class="mt-0.5">{{ session('warning') }}</p>
            </div>
        </div>
    @endif

    @if($paidTxn)
        <div class="rounded-lg border border-emerald-400 bg-emerald-50/95 dark:bg-emerald-950/40 p-6 shadow-sm space-y-4">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div class="flex items-center gap-3">
                    <span class="flex h-11 w-11 items-center justify-center rounded-lg bg-emerald-700 text-white shadow-sm">
                        <i class="fa-solid fa-shield-check text-lg"></i>
                    </span>
                    <div>
                        <p class="text-sm font-bold text-emerald-950">Payment Received &amp; Protected</p>
                        <p class="text-xs text-emerald-900">Ref: <span class="font-mono font-bold">{{ $paidTxn->transaction_reference }}</span> • Method: <strong>{{ $paidTxn->payment_method }}</strong></p>
                    </div>
                </div>
                <span class="rounded-md bg-emerald-700 px-3.5 py-1 text-xs font-semibold text-white tabular-nums">
                    PAID ৳{{ number_format((float) $paidTxn->amount, 2) }}
                </span>
            </div>
            <div class="flex flex-wrap gap-3 pt-1">
                @if($invoiceDoc)
                    <a href="{{ route('invoices.show', $invoiceDoc->id) }}" class="meramot-btn-primary px-5 py-2.5 font-bold">
                        <i class="fa-solid fa-file-invoice"></i> View Official Invoice
                    </a>
                    <a href="{{ route('invoices.pdf', $invoiceDoc->id) }}" class="meramot-btn-secondary bg-white dark:bg-[var(--mint-100)] px-5 py-2.5 font-bold">
                        <i class="fa-solid fa-file-pdf text-red-600 dark:text-rose-400"></i> Download PDF Receipt
                    </a>
                @endif
                <a href="{{ route('requests.track', $repairRequest->id) }}" class="meramot-btn-secondary px-5 py-2.5 text-xs font-bold">
                    <i class="fa-solid fa-arrow-left"></i> Back to Order Tracker
                </a>
            </div>
        </div>
    @endif

    <div class="meramot-panel p-5 sm:p-6 md:p-8">
        <div class="mb-6 flex flex-wrap justify-between items-center gap-3">
            <div class="min-w-0">
                <h1 class="text-xl sm:text-2xl font-bold tracking-tight text-[var(--foreground)]">Secure Checkout</h1>
                <p class="text-xs text-[var(--muted-foreground)] mt-1 break-words tabular-nums">Order #{{ $repairRequest->id }} — {{ $repairRequest->title }}</p>
            </div>
            <span class="text-xs bg-[var(--mint-100)] text-[var(--accent-dark)] font-bold px-3.5 py-1.5 rounded-md border border-[var(--border)] whitespace-nowrap">
                <i class="fa-solid fa-shield-halved mr-1"></i> 100% Buyer Protected
            </span>
        </div>

        <!-- Order Financial Breakdown -->
        <div class="meramot-inset p-4 sm:p-5 mb-6 text-xs space-y-2.5 tabular-nums">
            @if($isDirectService && !empty($quoteItems))
                <div class="border-b border-[var(--border)] pb-3 mb-1 space-y-1.5">
                    <p class="text-[10px] font-semibold uppercase tracking-wider text-[var(--muted-foreground)]">{{ $wfMeta['items_heading'] ?? ($isPureSparePart ? 'Ordered Spare Parts' : 'Booked Services') }}</p>
                    @foreach($quoteItems as $item)
                        @php
                            $itemQty = max(1, (int) ($item['quantity'] ?? 1));
                            $itemLineTotal = ((float) ($item['price'] ?? 0)) * $itemQty;
                        @endphp
                        <div class="flex justify-between gap-3 text-[var(--foreground)]">
                            <span class="min-w-0 break-words">{{ $item['title'] ?? ($isPureSparePart ? 'Spare Part Item' : 'Repair Service') }} × {{ $itemQty }}</span>
                            <span class="font-bold shrink-0 tabular-nums">৳{{ number_format($itemLineTotal, 2) }}</span>
                        </div>
                    @endforeach
                </div>
            @endif

            @if(!$isDirectService)
                @php
                    $quoteSourceJob = $repairRequest->repairJob;
                    $quoteSourceBid = $repairRequest->bids->firstWhere('id', $repairRequest->selected_bid_id)
                        ?? $quoteSourceJob?->acceptedBid
                        ?? $repairRequest->bids->sortBy('proposed_cost')->first();
                    $checkoutPartsItems = $quoteSourceJob
                        ? $quoteSourceJob->resolvedPartsItems()
                        : ($quoteSourceBid ? $quoteSourceBid->resolvedPartsItems() : []);
                    $checkoutPartsCost = $quoteSourceJob
                        ? $quoteSourceJob->resolvedPartsCost()
                        : (float) ($quoteSourceBid->parts_cost ?? 0);
                    $checkoutLaborCost = $quoteSourceJob
                        ? $quoteSourceJob->resolvedLaborCost()
                        : (float) ($quoteSourceBid->labor_cost ?? 0);
                    $checkoutHasWarranty = $quoteSourceJob
                        ? $quoteSourceJob->hasWarrantyCoverage()
                        : ($quoteSourceBid ? $quoteSourceBid->hasWarrantyCoverage() : false);
                    $checkoutWarrantyDays = $quoteSourceJob
                        ? $quoteSourceJob->resolvedWarrantyDays()
                        : ($quoteSourceBid ? $quoteSourceBid->resolvedWarrantyDays() : 0);
                @endphp

                @if(count($checkoutPartsItems) > 0 || $checkoutLaborCost > 0)
                    <div class="pb-1">
                        @include('requests.partials.quote-breakdown-list', [
                            'partsItems' => $checkoutPartsItems,
                            'partsCost' => $checkoutPartsCost,
                            'laborCost' => $checkoutLaborCost,
                            'hasWarranty' => $checkoutHasWarranty,
                            'warrantyDays' => $checkoutWarrantyDays,
                            'compact' => true,
                        ])
                    </div>
                @endif
            @endif

            @include('partials.order-price-breakdown', [
                'breakdown' => $b,
                'voucherCode' => $repairRequest->voucher_code ?? null,
                'itemLabel' => $isDirectService ? ($isPureSparePart ? 'Items Price' : 'Services & Parts Price') : 'Approved Workshop Quote (Parts & Labor)',
            ])
        </div>

        @if(!$paidTxn)
            <div class="mb-5">
                @include('partials.voucher-modal', [
                    'applyActionUrl' => route('payment.voucher.apply', $repairRequest->id),
                    'removeActionUrl' => route('payment.voucher.remove', $repairRequest->id),
                    'appliedCode' => $repairRequest->voucher_code ?? null,
                    'appliedLabel' => $repairRequest->voucher?->title ?? (!empty($repairRequest->voucher_code) ? 'Voucher applied' : null),
                    'appliedDiscount' => $discountAmount ?? 0,
                    'availableVouchers' => $availableCheckoutVouchers ?? [],
                ])
            </div>

            <template x-if="voucherCode && requiredPaymentMethod && selectedChannel !== requiredPaymentMethod">
                <div class="mb-4 rounded-lg border border-amber-300 bg-amber-50 px-3.5 py-2.5 text-xs font-semibold text-amber-950 dark:border-amber-500/40 dark:bg-amber-950/30 dark:text-amber-200 flex items-start gap-2">
                    <i class="fa-solid fa-triangle-exclamation text-amber-700 dark:text-amber-400 mt-0.5 shrink-0"></i>
                    <span>Voucher <span class="font-mono font-bold" x-text="voucherCode"></span> requires paying with <strong x-text="requiredPaymentLabel"></strong>. Switching payment method will remove this voucher discount.</span>
                </div>
            </template>

            <form method="POST" action="{{ route('payment.initiate') }}" class="space-y-4">
                @csrf
                <input type="hidden" name="repair_request_id" value="{{ $repairRequest->id }}">
                <input type="hidden" name="amount" value="{{ $totalPayable }}">
                <input type="hidden" name="payment_method" :value="selectedChannel">

                <div class="space-y-2.5" role="radiogroup" aria-label="Payment method">
                    <p class="text-[11px] font-semibold uppercase tracking-wider text-[var(--muted-foreground)] mb-1">
                        Select Payment Method
                    </p>

                    <!-- Card 1: Cash on Delivery -->
                    <button
                        type="button"
                        role="radio"
                        :aria-checked="(selectedChannel === 'CASH').toString()"
                        @click="selectedChannel = 'CASH'"
                        :class="selectedChannel === 'CASH' ? 'is-selected' : ''"
                        class="meramot-pay-card"
                    >
                        <span class="meramot-pay-radio" aria-hidden="true">
                            <span x-show="selectedChannel === 'CASH'" class="meramot-pay-radio-dot"></span>
                        </span>
                        <span class="meramot-pay-tile meramot-pay-tile--cash" aria-hidden="true">
                            <i class="fa-solid fa-money-bill-wave text-base"></i>
                        </span>
                        <div class="min-w-0 flex-1">
                            <div class="flex flex-wrap items-center gap-2">
                                <span class="text-sm font-bold text-[var(--foreground)]">{{ $payCtx['cod_label'] }}</span>
                                <span class="meramot-pay-badge--popular rounded px-2 py-0.5 text-[10px] font-bold uppercase tracking-wide leading-none">Popular</span>
                            </div>
                            <p class="text-xs text-[var(--muted-foreground)] mt-0.5">{{ $payCtx['cod_subtitle'] }}</p>
                        </div>
                    </button>

                    <!-- Card 2: Card Payment (SSLCommerz) -->
                    <button
                        type="button"
                        role="radio"
                        :aria-checked="(selectedChannel === 'CARD').toString()"
                        @click="selectedChannel = 'CARD'"
                        :class="selectedChannel === 'CARD' ? 'is-selected' : ''"
                        class="meramot-pay-card"
                    >
                        <span class="meramot-pay-radio" aria-hidden="true">
                            <span x-show="selectedChannel === 'CARD'" class="meramot-pay-radio-dot"></span>
                        </span>
                        <span class="meramot-pay-tile meramot-pay-tile--card" aria-hidden="true">
                            <i class="fa-solid fa-credit-card text-base"></i>
                        </span>
                        <div class="min-w-0 flex-1">
                            <div class="flex flex-wrap items-center gap-2">
                                <span class="text-sm font-bold text-[var(--foreground)]">Card Payment</span>
                                <span class="meramot-pay-badge--secure rounded px-2 py-0.5 text-[10px] font-bold uppercase tracking-wide leading-none">Secure</span>
                            </div>
                            <p class="text-xs text-[var(--muted-foreground)] mt-0.5">Visa, Mastercard, Amex</p>
                        </div>
                        <img src="/images/sslcommerz-logo.svg" alt="SSLCommerz" class="h-5 w-auto shrink-0">
                    </button>

                    <!-- Card 3: bKash -->
                    <button
                        type="button"
                        role="radio"
                        :aria-checked="(selectedChannel === 'BKASH').toString()"
                        @click="selectedChannel = 'BKASH'"
                        :class="selectedChannel === 'BKASH' ? 'is-selected' : ''"
                        class="meramot-pay-card"
                    >
                        <span class="meramot-pay-radio" aria-hidden="true">
                            <span x-show="selectedChannel === 'BKASH'" class="meramot-pay-radio-dot"></span>
                        </span>
                        <span class="meramot-pay-tile meramot-pay-tile--bkash bg-pink-50 dark:bg-pink-950/30" aria-hidden="true">
                            <svg viewBox="240 8 235 215" class="h-6 w-6" xmlns="http://www.w3.org/2000/svg" aria-hidden="true">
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
                            <span class="text-sm font-bold text-[var(--foreground)] block">bKash</span>
                            <p class="text-xs text-[var(--muted-foreground)] mt-0.5">Pay with bKash mobile wallet</p>
                        </div>
                        <img src="/images/bkash-logo.svg" alt="bKash" data-keep-light class="h-6 w-auto shrink-0 bg-white rounded px-1.5 py-0.5">
                    </button>
                </div>

                <!-- Terms Agreement Checkbox -->
                <label class="flex items-start gap-2.5 pt-1 text-xs text-[var(--muted-foreground)] cursor-pointer select-none">
                    <input
                        type="checkbox"
                        x-model="agreedTerms"
                        class="mt-0.5 h-4 w-4 shrink-0 rounded border-[var(--border)] accent-[var(--accent-dark)] cursor-pointer"
                    >
                    <span class="leading-relaxed">
                        I agree to the
                        <a href="/terms" class="font-semibold text-[var(--foreground)] underline hover:opacity-80">Terms &amp; Conditions</a>,
                        <a href="/terms#refund" class="font-semibold text-[var(--foreground)] underline hover:opacity-80">Refund Policy</a>
                        and
                        <a href="/privacy" class="font-semibold text-[var(--foreground)] underline hover:opacity-80">Privacy Policy</a>
                    </span>
                </label>

                <button
                    type="submit"
                    :disabled="!agreedTerms"
                    class="meramot-btn-primary w-full min-h-[44px] disabled:opacity-50 disabled:cursor-not-allowed font-bold py-3.5 px-5 text-xs flex items-center justify-center gap-2 cursor-pointer tabular-nums"
                >
                    <i class="fa-solid fa-lock"></i>
                    <span x-text="selectedChannel === 'CASH' ? @js($codConfirmCta) : @js($onlineConfirmCta)">
                        {{ $defaultMethod === 'CASH' ? $codConfirmCta : $onlineConfirmCta }}
                    </span>
                </button>

                <a href="{{ route('requests.track', $repairRequest->id) }}" class="meramot-btn-secondary w-full min-h-[42px] text-xs font-semibold">
                    <i class="fa-solid fa-arrow-left text-[11px]"></i> Back to Order Tracker
                </a>
            </form>
        @endif
    </div>
</div>
@endsection
