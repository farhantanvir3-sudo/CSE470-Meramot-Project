@extends('layouts.app')

@php
    $orderBreakdown = \App\Services\OrderPricingEngine::forRepairRequest($repairRequest);
    $wfMeta = $repairRequest->workflowMeta($orderBreakdown);
    $payCtx = $repairRequest->paymentContext($orderBreakdown);
    $isPureSparePart = $repairRequest->isPureSparePartOrder();
    $activeDeliveryJob = $wfMeta['active_delivery_job'] ?? null;
    $payBadgeToneClass = match ($payCtx['payment_badge_tone'] ?? 'slate') {
        'emerald' => 'bg-emerald-100 text-emerald-900 border-emerald-300',
        'amber' => 'bg-amber-100 text-amber-950 border-amber-300',
        default => 'bg-[var(--card)] text-[var(--muted-foreground)] border-[var(--border)]',
    };
@endphp

@section('title', $wfMeta['page_title'] . ' #' . $repairRequest->id . ' | Meramot')

{{-- ==========================================================================
     FEATURE R7: Customer Repair Request Lifecycle & Dual-Quote Tracking
     Assigned Member: Shanid Sajjatuz Islam [23201465]
     Merged Dual-Path & Dual-Quote Flow: Farhan Tanvir [22299179]
     ========================================================================== --}}

@section('content')
<div class="mx-auto max-w-5xl px-4 py-6 md:px-6" x-data="{ lightboxPhoto: null }">

    <!-- Breadcrumb -->
    <div class="mb-4 flex items-center gap-2 text-xs text-[var(--muted-foreground)]">
        <a href="/" class="hover:underline">Home</a>
        <span>›</span>
        <a href="/requests" class="hover:underline">{{ $wfMeta['breadcrumb_parent'] }}</a>
        <span>›</span>
        <span class="text-[var(--foreground)] font-semibold">Track {{ $wfMeta['entity_label'] }} #{{ $repairRequest->id }}</span>
    </div>

    <!-- Page Header -->
    <div class="mb-6 flex flex-wrap items-center justify-between gap-4">
        <div>
            <h1 class="text-xl md:text-2xl font-bold tracking-tight text-[var(--foreground)]">
                {{ $wfMeta['page_title'] }}
            </h1>
        </div>

        @php
            $currentStatus = strtoupper($repairRequest->status ?? 'PENDING');
            if ($currentStatus === 'BIDDING_OPEN') {
                $currentStatus = 'BIDDING';
            }
            $isTerminalCancelled = in_array($currentStatus, ['CANCELLED', 'REJECTED'], true);
            $viewer = auth()->user();
            $viewerRole = $viewer?->role ?? 'guest';
            $canActAsCustomer = !$viewer
                || (int) $viewer->id === (int) $repairRequest->customer_id
                || $viewerRole === 'admin';
            $ownsRequestedShop = $viewer
                && $viewerRole === 'vendor'
                && $repairRequest->requestedShop
                && (int) ($repairRequest->requestedShop->vendorProfile?->user_id ?? 0) === (int) $viewer->id;
            $orderInvoice = $repairRequest->invoices()->orderByDesc('id')->first();
            $orderPaidTxn = $payCtx['paid_txn'] ?? null;
            $hasPendingInstallDecision = !empty($orderBreakdown['has_pending_installation_quote']);
        @endphp

        <div class="flex flex-wrap items-center gap-2">
            @if($viewer && $canActAsCustomer)
                @if($payCtx['is_paid'] && $orderInvoice)
                    <a href="{{ route('invoices.show', $orderInvoice->id) }}" class="rounded-md bg-emerald-700 px-4 py-2 text-xs font-bold text-white hover:bg-emerald-800 transition shadow-sm">
                        <i class="fa-solid fa-file-invoice mr-1"></i> Official Invoice ({{ $payCtx['payment_badge_text'] }})
                    </a>
                @elseif($payCtx['show_pay_online_as_secondary'])
                    <span class="rounded-md border px-3 py-2 text-xs font-bold {{ $payBadgeToneClass }}">
                        {{ $payCtx['payment_badge_text'] }}
                    </span>
                    <a href="{{ route('payment.checkout', $repairRequest->id) }}" class="rounded-md border border-[var(--border)] bg-[var(--card)] px-3.5 py-2 text-xs font-bold text-[var(--accent-dark)] hover:bg-[var(--mint-100)] transition">
                        Pay Online Instead
                    </a>
                @elseif($payCtx['can_pay_online'])
                    <a href="{{ route('payment.checkout', $repairRequest->id) }}" class="rounded-md bg-[var(--accent-dark)] px-4 py-2 text-xs font-bold text-[var(--accent-foreground)] hover:opacity-90 transition shadow-sm">
                        <i class="fa-solid fa-shield-halved mr-1"></i> Pay Online Securely
                    </a>
                @endif
                @if(!$isTerminalCancelled && $wfMeta['show_live_gps'] && $activeDeliveryJob)
                    <a href="{{ route('tracking.show', $activeDeliveryJob->id) }}" class="rounded-md border border-[var(--border)] bg-[var(--card)] px-4 py-2 text-xs font-bold text-[var(--foreground)] hover:bg-[var(--mint-100)] transition">
                        <i class="fa-solid fa-location-dot mr-1 text-[var(--accent-dark)]"></i> Courier Map
                    </a>
                    @if($activeDeliveryJob->delivery_agent_id)
                        <a href="{{ route('support.rider-chat.show', ['riderId' => $activeDeliveryJob->delivery_agent_id, 'delivery_job_id' => $activeDeliveryJob->id]) }}" class="rounded-md border border-[var(--border)] bg-[var(--mint-100)] px-4 py-2 text-xs font-bold text-[var(--accent-dark)] hover:bg-[var(--mint-200)] transition">
                            <i class="fa-solid fa-comments mr-1"></i> Chat with Courier
                        </a>
                    @endif
                @endif
                <a href="{{ url('/support?order_id=' . $repairRequest->id) }}" class="rounded-md border border-amber-300 bg-amber-50 px-3.5 py-2 text-xs font-bold text-amber-950 hover:bg-amber-100 transition">
                    <i class="fa-solid fa-scale-balanced mr-1"></i> Dispute / Help
                </a>
            @endif

            @if($canActAsCustomer && in_array($currentStatus, ['PENDING', 'BIDDING', 'ASSIGNED', 'PICKUP_SCHEDULED'], true))
                <form method="POST" action="{{ route('requests.cancel', $repairRequest->id) }}">
                    @csrf
                    <button type="submit" class="rounded-md border border-rose-300 bg-rose-50 px-4 py-2 text-xs font-bold text-rose-800 hover:bg-rose-100 transition">
                        {{ $wfMeta['cancel_cta_label'] }}
                    </button>
                </form>
            @elseif($viewer && $viewerRole === 'vendor')
                @if($orderInvoice)
                    <a href="{{ route('invoices.show', $orderInvoice->id) }}" class="rounded-md border border-[var(--border)] bg-[var(--mint-100)] px-4 py-2 text-xs font-bold text-[var(--accent-dark)] hover:bg-[var(--mint-200)] transition">
                        <i class="fa-solid fa-file-pdf mr-1"></i> View Invoice
                    </a>
                @endif
                <a href="/vendor/dashboard" class="rounded-md border border-[var(--border)] bg-[var(--card)] px-4 py-2 text-xs font-bold text-[var(--accent-dark)] hover:bg-[var(--mint-100)] transition">
                    <i class="fa-solid fa-store mr-1.5"></i>Back to Vendor Dashboard
                </a>
            @elseif($viewer && in_array($viewerRole, ['delivery_agent', 'delivery'], true))
                <a href="/delivery" class="rounded-md border border-[var(--border)] bg-[var(--card)] px-4 py-2 text-xs font-bold text-[var(--accent-dark)] hover:bg-[var(--mint-100)] transition">
                    <i class="fa-solid fa-motorcycle mr-1.5"></i>Back to Rider Dashboard
                </a>
            @endif
        </div>
    </div>

    @if(session('success'))
        <div class="mb-5 rounded-lg border border-emerald-400 bg-emerald-50 px-4 py-3 text-xs font-bold text-emerald-900 flex items-center gap-2 shadow-sm">
            <i class="fa-solid fa-circle-check text-emerald-700"></i>
            <span>{{ session('success') }}</span>
        </div>
    @endif

    @if(session('warning'))
        <div class="mb-5 rounded-lg border border-amber-400 bg-amber-50 px-4 py-3 text-xs font-bold text-amber-950 flex items-center gap-2 shadow-sm">
            <i class="fa-solid fa-triangle-exclamation text-amber-700"></i>
            <span>{{ session('warning') }}</span>
        </div>
    @endif

    @if(session('error'))
        <div class="mb-5 rounded-lg border border-rose-400 bg-rose-50 px-4 py-3 text-xs font-bold text-rose-900 flex items-center gap-2 shadow-sm">
            <i class="fa-solid fa-circle-xmark text-rose-700"></i>
            <span>{{ session('error') }}</span>
        </div>
    @endif

    @if($errors->any())
        <div class="mb-5 rounded-lg border border-rose-300 bg-rose-50 px-4 py-3 text-xs text-rose-800 space-y-1 shadow-sm">
            @foreach($errors->all() as $err)
                <div class="font-semibold"><i class="fa-solid fa-circle-exclamation mr-1"></i>{{ $err }}</div>
            @endforeach
        </div>
    @endif

    <!-- Main Content Grid -->
    <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">

        <!-- Left Column: Request Details, Dual-Quote Actions & Status -->
        <div class="lg:col-span-2 space-y-6">

            <!-- Direct-Order Workshop Banner (Path B: Cart Direct Order) -->
            @if(($repairRequest->source ?? '') === 'DIRECT_SERVICE' && $repairRequest->requestedShop)
                <div class="rounded-lg border border-[var(--border)] bg-[var(--mint-100)] p-5 shadow-sm flex flex-col sm:flex-row sm:items-center justify-between gap-4">
                    <div class="flex items-center gap-3.5 min-w-0">
                        <div class="h-12 w-12 rounded-lg bg-[var(--accent-dark)] text-[var(--accent-foreground)] flex items-center justify-center font-bold text-lg shrink-0">
                            <i class="fa-solid fa-store"></i>
                        </div>
                        <div class="min-w-0">
                            <span class="text-[10px] font-semibold uppercase tracking-wider text-[var(--accent-dark)]">
                                {{ $wfMeta['partner_badge'] }}
                            </span>
                            <h3 class="text-base font-bold text-[var(--foreground)] break-words">{{ $repairRequest->requestedShop->name }}</h3>
                            <p class="text-xs text-[var(--muted-foreground)]">
                                @if($currentStatus === 'PENDING')
                                    {{ $wfMeta['partner_waiting_text'] }}
                                @elseif($currentStatus === 'REJECTED')
                                    Declined by {{ $isPureSparePart ? 'store' : 'workshop' }} — any payment hold has been refunded.
                                @elseif($repairRequest->requiresCourierLogistics())
                                    Confirmed by {{ $isPureSparePart ? 'store' : 'workshop' }} — {{ $isPureSparePart ? 'packing and courier delivery progress below.' : 'courier dispatch and bench repair progress below.' }}
                                @else
                                    {{ $isPureSparePart ? 'Confirmed for store pickup — collect your items at ' . $repairRequest->requestedShop->name . ' when ready.' : 'Confirmed for in-shop service — bring your device to ' . $repairRequest->requestedShop->name . ' when ready.' }}
                                @endif
                            </p>
                        </div>
                    </div>
                    @if($ownsRequestedShop || $viewerRole === 'admin')
                        <a href="/vendor/dashboard" class="rounded-md border border-[var(--border)] bg-[var(--card)] px-4 py-2 text-xs font-bold text-[var(--accent-dark)] hover:bg-[var(--mint-200)] transition whitespace-nowrap shrink-0">
                            Vendor Dashboard &rarr;
                        </a>
                    @else
                        <a href="{{ route('shops.show', $repairRequest->requestedShop->slug) }}" class="rounded-md border border-[var(--border)] bg-[var(--card)] px-4 py-2 text-xs font-bold text-[var(--accent-dark)] hover:bg-[var(--mint-200)] transition whitespace-nowrap shrink-0">
                            {{ $wfMeta['partner_cta'] }}
                        </a>
                    @endif
                </div>
            @endif

            @php
                $bookedItems = ($repairRequest->source ?? '') === 'DIRECT_SERVICE' && is_array($repairRequest->repairJob?->final_quote_items)
                    ? $repairRequest->repairJob->final_quote_items
                    : [];
                $needsCourierOrder = $repairRequest->requiresCourierLogistics();
                $installQuoteStatus = $orderBreakdown['installation_quote_status'] ?? null;
                $quotedItemsForDecision = collect($bookedItems)->filter(function ($it) {
                    return is_array($it) && in_array(strtoupper(trim((string) ($it['installation_quote_status'] ?? ''))), ['REQUESTED', 'QUOTED', 'UNAVAILABLE'], true);
                });
                $quotedQtyTotal = $quotedItemsForDecision->sum(fn ($it) => max(1, (int) ($it['quantity'] ?? 1)));
                $quotedPerUnitFee = (float) ($quotedItemsForDecision->first()['quoted_installation_fee_per_unit'] ?? 0);
                $quotedInstallNote = (string) ($quotedItemsForDecision->first()['installation_quote_note'] ?? '');

                $withQuoteTotalPreview = null;
                $withoutQuoteTotalPreview = null;
                if (!empty($bookedItems) && in_array($installQuoteStatus, ['REQUESTED', 'QUOTED', 'UNAVAILABLE'], true)) {
                    $shopObj = $repairRequest->requestedShop;
                    $ratePctPreview = (float) ($orderBreakdown['platform_fee_rate_pct'] ?? 8);
                    $partsOnlyBase = (float) ($orderBreakdown['parts_only_subtotal'] ?? 0);
                    $currentLogistics = (float) ($orderBreakdown['logistics_total'] ?? 0);

                    if ($installQuoteStatus === 'QUOTED') {
                        $quotedInstallSum = (float) ($orderBreakdown['quoted_installation_subtotal'] ?? ($quotedPerUnitFee * max(1, $quotedQtyTotal)));
                        $withItemsSub = round($partsOnlyBase + $quotedInstallSum, 2);
                        $withFee = round($withItemsSub * ($ratePctPreview / 100.0), 2);
                        $withSubTotal = round($withItemsSub + $currentLogistics + $withFee, 2);
                        $withDisc = !empty($repairRequest->voucher_code)
                            ? (float) (\App\Http\Controllers\ServicePackageController::evaluateVoucher(
                                $repairRequest->voucher_code, $withItemsSub, $currentLogistics, $shopObj, $repairRequest->customer,
                                $ratePctPreview, null, $needsCourierOrder, false, (int) $repairRequest->id
                            )['discount'] ?? 0)
                            : 0.0;
                        $withQuoteTotalPreview = max(0.0, round($withSubTotal - $withDisc, 2));
                    }

                    $canStorePickupPreview = $shopObj && !$shopObj->isPureSparePartsWholesaler() && $shopObj->supportsInShopRepair();
                    $prevReturnPreview = $repairRequest->resolvedReturnMethod();
                    $partOnlyReturnMethod = ($prevReturnPreview === 'IN_SHOP' && $canStorePickupPreview) ? 'IN_SHOP' : 'COURIER';
                    $tierPreview = strtoupper(trim((string) ($repairRequest->delivery_type ?? 'REGULAR'))) === 'EXPRESS' ? 'EXPRESS' : 'REGULAR';
                    $custDestPreview = array_filter([
                        'city' => trim((string) ($repairRequest->customer?->city ?? '')) ?: null,
                        'area' => trim((string) ($repairRequest->customer?->area ?? '')) ?: null,
                        'address' => trim((string) ($repairRequest->pickup_address ?? '')) ?: null,
                    ]);
                    $spCourierQuotePreview = ($shopObj && !empty($custDestPreview))
                        ? \App\Models\SparePartListing::calculateDeliveryQuote($shopObj, $custDestPreview, $tierPreview)
                        : ['delivery_fee' => $tierPreview === 'EXPRESS' ? 150.0 : 80.0];
                    $partOnlyCourierFeePreview = round((float) ($spCourierQuotePreview['delivery_fee'] ?? 80.0), 2);
                    $partOnlyLogistics = $partOnlyReturnMethod === 'COURIER' ? $partOnlyCourierFeePreview : 0.00;
                    $withoutFee = round($partsOnlyBase * ($ratePctPreview / 100.0), 2);
                    $withoutSubTotal = round($partsOnlyBase + $partOnlyLogistics + $withoutFee, 2);
                    $withoutDisc = !empty($repairRequest->voucher_code)
                        ? (float) (\App\Http\Controllers\ServicePackageController::evaluateVoucher(
                            $repairRequest->voucher_code, $partsOnlyBase, $partOnlyLogistics, $shopObj, $repairRequest->customer,
                            $ratePctPreview, null, ($partOnlyReturnMethod === 'COURIER'), false, (int) $repairRequest->id
                        )['discount'] ?? 0)
                        : 0.0;
                    $withoutQuoteTotalPreview = max(0.0, round($withoutSubTotal - $withoutDisc, 2));
                    $needsDeliveryAddrForPartOnly = trim((string) ($repairRequest->pickup_address ?? '')) === '';
                }
            @endphp

            @if($currentStatus === 'PENDING' && in_array($installQuoteStatus, ['REQUESTED', 'QUOTED', 'UNAVAILABLE'], true))
                @if($ownsRequestedShop && $installQuoteStatus === 'REQUESTED')
                    <div class="rounded-lg border-2 border-amber-400 bg-amber-50/90 p-5 shadow-sm space-y-3 text-xs">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <h2 class="text-sm font-bold text-amber-950">
                                <i class="fa-solid fa-screwdriver-wrench mr-1.5"></i>Installation Quote Requested ({{ max(1, $quotedQtyTotal) }} {{ Str::plural('unit', max(1, $quotedQtyTotal)) }})
                            </h2>
                            <span class="rounded bg-amber-200 px-2.5 py-0.5 text-[10px] font-bold uppercase text-amber-950">Vendor Action</span>
                        </div>
                        <p class="text-[var(--muted-foreground)]">Set a quote price per quantity if you offer installation for this part, or decline installation so the customer can proceed part-only.</p>
                        <div class="flex flex-wrap items-center gap-2">
                            <form method="POST" action="{{ route('vendor.direct-orders.installation-quote', $repairRequest->id) }}" class="flex flex-wrap items-center gap-2 flex-1 min-w-[260px]">
                                @csrf
                                <input type="hidden" name="quote_action" value="quote">
                                <input type="number" name="fee_per_unit" min="1" step="1" required placeholder="৳ per qty" class="w-28 rounded border border-amber-300 bg-white px-3 py-2 font-bold text-[var(--foreground)] outline-none">
                                <input type="text" name="note" maxlength="400" placeholder="Optional note" class="flex-1 min-w-[160px] rounded border border-amber-300 bg-white px-3 py-2 text-[var(--foreground)] outline-none">
                                <button type="submit" class="rounded-md bg-[var(--accent-dark)] px-4 py-2 font-bold text-[var(--accent-foreground)] hover:opacity-90 transition">
                                    Send Quote
                                </button>
                            </form>
                            <form method="POST" action="{{ route('vendor.direct-orders.installation-quote', $repairRequest->id) }}">
                                @csrf
                                <input type="hidden" name="quote_action" value="unavailable">
                                <button type="submit" class="rounded-md border border-amber-400 bg-white px-3.5 py-2 font-bold text-amber-950 hover:bg-amber-100 transition">
                                    Don't Offer Installation
                                </button>
                            </form>
                        </div>
                    </div>
                @elseif($ownsRequestedShop && in_array($installQuoteStatus, ['QUOTED', 'UNAVAILABLE'], true))
                    <div class="rounded-lg border border-amber-300 bg-amber-50/90 p-5 shadow-sm flex flex-wrap items-center justify-between gap-3 text-xs">
                        <div>
                            <p class="font-bold text-amber-950">
                                <i class="fa-solid fa-hourglass-half mr-1.5 text-amber-700"></i>Awaiting customer decision
                            </p>
                            <p class="text-amber-900 mt-0.5">
                                @if($installQuoteStatus === 'QUOTED')
                                    Your installation quote of <strong>৳{{ number_format($quotedPerUnitFee, 0) }} / unit</strong> has been sent. Waiting for the customer to accept the quote or switch to part-only.
                                @else
                                    You marked installation as unavailable. Waiting for the customer to proceed part-only or cancel the order.
                                @endif
                            </p>
                        </div>
                        <span class="rounded bg-amber-200 px-2.5 py-0.5 text-[10px] font-bold uppercase text-amber-950 shrink-0">Pending Customer</span>
                    </div>
                @elseif($canActAsCustomer)
                    @if($installQuoteStatus === 'QUOTED')
                        <div class="rounded-lg border-2 border-[var(--accent-dark)] bg-[var(--mint-100)] p-5 shadow-sm space-y-4 text-xs"
                             x-data="{ partOnlyReturn: '{{ $partOnlyReturnMethod }}', deliveryAddr: @js(old('delivery_address', (string) ($repairRequest->pickup_address ?? ''))) }">
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <h2 class="text-base font-bold text-[var(--foreground)]">
                                    <i class="fa-solid fa-bell text-[var(--accent-dark)] mr-1.5"></i>Order Update: Installation Quote Received
                                </h2>
                                <span class="rounded bg-[var(--accent-dark)] text-[var(--accent-foreground)] px-2.5 py-0.5 text-[10px] font-bold uppercase">Action Needed</span>
                            </div>
                            <p class="text-[var(--foreground)]">
                                <strong>{{ $repairRequest->requestedShop?->name ?? 'The workshop' }}</strong> quoted
                                <strong class="text-[var(--accent-dark)]">৳{{ number_format($quotedPerUnitFee, 0) }} / unit</strong>
                                ({{ max(1, $quotedQtyTotal) }} × ৳{{ number_format($quotedPerUnitFee, 0) }} = <strong>+৳{{ number_format($quotedPerUnitFee * max(1, $quotedQtyTotal), 2) }}</strong>) for installation.
                            </p>
                            @if($quotedInstallNote !== '')
                                <p class="rounded border border-[var(--border)] bg-white/80 px-3 py-2 text-[11px] text-[var(--foreground)]">
                                    Workshop Note: {{ $quotedInstallNote }}
                                </p>
                            @endif
                            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                <div class="rounded-lg border border-[var(--accent-dark)] bg-white p-3.5 space-y-1">
                                    <span class="text-[10px] font-bold uppercase text-[var(--muted-foreground)]">With Installation Quote</span>
                                    <p class="text-lg font-bold text-[var(--accent-dark)] tabular-nums">৳{{ number_format($withQuoteTotalPreview ?? 0, 2) }}</p>
                                </div>
                                <div class="rounded-lg border border-[var(--border)] bg-white/80 p-3.5 space-y-1">
                                    <span class="text-[10px] font-bold uppercase text-[var(--muted-foreground)]">Without Installation (Part Only)</span>
                                    <p class="text-lg font-bold text-[var(--foreground)] tabular-nums">৳{{ number_format($withoutQuoteTotalPreview ?? 0, 2) }}</p>
                                </div>
                            </div>
                            <div class="flex flex-wrap items-center gap-3">
                                <form method="POST" action="{{ route('requests.respond-installation-quote', $repairRequest->id) }}">
                                    @csrf
                                    <input type="hidden" name="decision" value="with_quote">
                                    <button type="submit" class="rounded-md bg-[var(--accent-dark)] px-4 py-2.5 text-xs font-bold text-[var(--accent-foreground)] hover:opacity-90 transition shadow-sm">
                                        Proceed With Quote (৳{{ number_format($withQuoteTotalPreview ?? 0, 2) }})
                                    </button>
                                </form>
                            </div>
                            <form method="POST" action="{{ route('requests.respond-installation-quote', $repairRequest->id) }}" class="rounded-lg border border-[var(--border)] bg-white/85 p-3.5 space-y-3">
                                @csrf
                                <input type="hidden" name="decision" value="without_quote">
                                <p class="text-[11px] font-bold text-[var(--foreground)]">Or Proceed Without Quote (Part Only)</p>
                                <div class="flex flex-wrap gap-3">
                                    <label class="inline-flex items-center gap-1.5 cursor-pointer font-semibold">
                                        <input type="radio" name="part_only_return_method" value="COURIER" x-model="partOnlyReturn" class="accent-[#244229]">
                                        <span>Courier Delivery (+৳{{ number_format($partOnlyCourierFeePreview, 0) }})</span>
                                    </label>
                                    @if($canStorePickupPreview)
                                        <label class="inline-flex items-center gap-1.5 cursor-pointer font-semibold">
                                            <input type="radio" name="part_only_return_method" value="IN_SHOP" x-model="partOnlyReturn" class="accent-[#244229]">
                                            <span>Store Pickup (৳0)</span>
                                        </label>
                                    @endif
                                </div>
                                <div x-show="partOnlyReturn === 'COURIER'" x-cloak>
                                    <label class="block text-[11px] font-semibold text-[var(--foreground)] mb-1">Delivery Address {{ $needsDeliveryAddrForPartOnly ? '*' : '(optional update)' }}</label>
                                    <input type="text" name="delivery_address" x-model="deliveryAddr" :required="partOnlyReturn === 'COURIER' && {{ $needsDeliveryAddrForPartOnly ? 'true' : 'false' }}" placeholder="House #, Road #, Area, City" class="w-full rounded border border-[var(--border)] bg-white px-3 py-2 text-xs text-[var(--foreground)] outline-none">
                                </div>
                                <button type="submit" class="rounded-md border border-[var(--border)] bg-[var(--mint-100)] px-4 py-2 text-xs font-bold text-[var(--foreground)] hover:bg-[var(--mint-200)] transition">
                                    Proceed Without Quote (Part Only — Est. ৳{{ number_format($withoutQuoteTotalPreview ?? 0, 2) }})
                                </button>
                            </form>
                        </div>
                    @elseif($installQuoteStatus === 'UNAVAILABLE')
                        <div class="rounded-lg border-2 border-amber-400 bg-amber-50 p-5 shadow-sm space-y-3 text-xs"
                             x-data="{ partOnlyReturn: '{{ $partOnlyReturnMethod }}', deliveryAddr: @js(old('delivery_address', (string) ($repairRequest->pickup_address ?? ''))) }">
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <h2 class="text-base font-bold text-amber-950">
                                    <i class="fa-solid fa-triangle-exclamation text-amber-700 mr-1.5"></i>Order Update: Installation Not Available
                                </h2>
                                <span class="rounded bg-amber-200 px-2.5 py-0.5 text-[10px] font-bold uppercase text-amber-950">Choice Required</span>
                            </div>
                            <p class="text-amber-950">
                                <strong>{{ $repairRequest->requestedShop?->name ?? 'The workshop' }}</strong> does not offer installation for this part. You can still proceed without installation (part-only) or cancel the order.
                            </p>
                            @if($quotedInstallNote !== '')
                                <p class="rounded border border-amber-300 bg-white px-3 py-2 text-[11px] text-amber-950">
                                    Note: {{ $quotedInstallNote }}
                                </p>
                            @endif
                            <form method="POST" action="{{ route('requests.respond-installation-quote', $repairRequest->id) }}" class="rounded-lg border border-amber-300 bg-white p-3.5 space-y-3">
                                @csrf
                                <input type="hidden" name="decision" value="without_quote">
                                <div class="flex flex-wrap gap-3">
                                    <label class="inline-flex items-center gap-1.5 cursor-pointer font-semibold text-amber-950">
                                        <input type="radio" name="part_only_return_method" value="COURIER" x-model="partOnlyReturn" class="accent-[#244229]">
                                        <span>Courier Delivery (+৳{{ number_format($partOnlyCourierFeePreview, 0) }})</span>
                                    </label>
                                    @if($canStorePickupPreview)
                                        <label class="inline-flex items-center gap-1.5 cursor-pointer font-semibold text-amber-950">
                                            <input type="radio" name="part_only_return_method" value="IN_SHOP" x-model="partOnlyReturn" class="accent-[#244229]">
                                            <span>Store Pickup (৳0)</span>
                                        </label>
                                    @endif
                                </div>
                                <div x-show="partOnlyReturn === 'COURIER'" x-cloak>
                                    <label class="block text-[11px] font-semibold text-amber-950 mb-1">Delivery Address {{ $needsDeliveryAddrForPartOnly ? '*' : '(optional update)' }}</label>
                                    <input type="text" name="delivery_address" x-model="deliveryAddr" :required="partOnlyReturn === 'COURIER' && {{ $needsDeliveryAddrForPartOnly ? 'true' : 'false' }}" placeholder="House #, Road #, Area, City" class="w-full rounded border border-amber-300 bg-white px-3 py-2 text-xs text-[var(--foreground)] outline-none">
                                </div>
                                <div class="flex flex-wrap items-center gap-2.5">
                                    <button type="submit" class="rounded-md bg-[var(--accent-dark)] px-4 py-2 text-xs font-bold text-[var(--accent-foreground)] hover:opacity-90 transition">
                                        Proceed Without Installation (Est. ৳{{ number_format($withoutQuoteTotalPreview ?? 0, 2) }})
                                    </button>
                                </div>
                            </form>
                            <form method="POST" action="{{ route('requests.cancel', $repairRequest->id) }}">
                                @csrf
                                <button type="submit" class="rounded-md border border-rose-300 bg-white px-4 py-2 text-xs font-bold text-rose-800 hover:bg-rose-50 transition">
                                    {{ $wfMeta['cancel_cta_label'] }}
                                </button>
                            </form>
                        </div>
                    @elseif($installQuoteStatus === 'REQUESTED')
                        <div class="rounded-lg border border-amber-300 bg-amber-50/80 p-4 shadow-sm space-y-3 text-xs"
                             x-data="{ partOnlyReturn: '{{ $partOnlyReturnMethod }}', deliveryAddr: @js(old('delivery_address', (string) ($repairRequest->pickup_address ?? ''))) }">
                            <div>
                                <p class="font-bold text-amber-950">Installation Quote Requested</p>
                                <p class="text-amber-900 mt-0.5">
                                    Waiting for {{ $repairRequest->requestedShop?->name ?? 'the workshop' }} to quote an installation price per unit. We will notify you as soon as there is an update.
                                </p>
                            </div>
                            <form method="POST" action="{{ route('requests.respond-installation-quote', $repairRequest->id) }}" class="rounded-lg border border-amber-200 bg-white p-3 space-y-2.5">
                                @csrf
                                <input type="hidden" name="decision" value="without_quote">
                                <div class="flex flex-wrap gap-3">
                                    <label class="inline-flex items-center gap-1.5 cursor-pointer font-semibold text-amber-950">
                                        <input type="radio" name="part_only_return_method" value="COURIER" x-model="partOnlyReturn" class="accent-[#244229]">
                                        <span>Courier Delivery (+৳{{ number_format($partOnlyCourierFeePreview, 0) }})</span>
                                    </label>
                                    @if($canStorePickupPreview)
                                        <label class="inline-flex items-center gap-1.5 cursor-pointer font-semibold text-amber-950">
                                            <input type="radio" name="part_only_return_method" value="IN_SHOP" x-model="partOnlyReturn" class="accent-[#244229]">
                                            <span>Store Pickup (৳0)</span>
                                        </label>
                                    @endif
                                </div>
                                <div x-show="partOnlyReturn === 'COURIER'" x-cloak>
                                    <label class="block text-[11px] font-semibold text-amber-950 mb-1">Delivery Address {{ $needsDeliveryAddrForPartOnly ? '*' : '(optional update)' }}</label>
                                    <input type="text" name="delivery_address" x-model="deliveryAddr" :required="partOnlyReturn === 'COURIER' && {{ $needsDeliveryAddrForPartOnly ? 'true' : 'false' }}" placeholder="House #, Road #, Area, City" class="w-full rounded border border-amber-300 bg-white px-3 py-2 text-xs text-[var(--foreground)] outline-none">
                                </div>
                                <button type="submit" class="rounded-md border border-amber-400 bg-amber-50 px-3.5 py-2 text-[11px] font-bold text-amber-950 hover:bg-amber-100 transition whitespace-nowrap">
                                    Switch to Part Only (No Installation)
                                </button>
                            </form>
                        </div>
                    @endif
                @endif
            @endif

            @if(!empty($bookedItems))
                <div class="meramot-card p-5 sm:p-6 shadow-sm space-y-4">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <h2 class="text-sm font-bold uppercase tracking-wider text-[var(--muted-foreground)]">
                            {{ $wfMeta['items_heading'] }}
                        </h2>
                        <span class="rounded bg-[var(--mint-100)] border border-[var(--border)] px-3 py-0.5 text-[11px] font-bold text-[var(--accent-dark)] whitespace-nowrap">
                            {{ count($bookedItems) }} {{ count($bookedItems) === 1 ? ucfirst($wfMeta['item_unit_singular']) : ucfirst($wfMeta['item_unit_plural']) }}
                        </span>
                    </div>

                    <div class="space-y-2.5">
                        @foreach($bookedItems as $bItem)
                            @php
                                $bQty = (int) ($bItem['quantity'] ?? 1);
                                $bUnit = (float) ($bItem['price'] ?? 0);
                                $bWarrantyDays = isset($bItem['warranty_days']) ? (int) $bItem['warranty_days'] : 0;
                                $bWarrantyMonths = isset($bItem['warranty_months']) ? (int) $bItem['warranty_months'] : 0;
                                $bWarrantyLabel = null;
                                if ($bWarrantyDays > 0 && $bWarrantyDays < 30) {
                                    $bWarrantyLabel = $bWarrantyDays . '-day warranty';
                                } elseif ($bWarrantyMonths > 0) {
                                    $bWarrantyLabel = $bWarrantyMonths . '-mo warranty';
                                } elseif ($bWarrantyDays >= 30) {
                                    $bWarrantyLabel = ($bWarrantyDays % 30 === 0 ? ($bWarrantyDays / 30) . '-mo' : $bWarrantyDays . '-day') . ' warranty';
                                }
                            @endphp
                            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2 rounded-lg border border-[var(--border)] bg-[var(--mint-100)]/55 px-4 py-3 text-xs">
                                <div class="min-w-0">
                                    <p class="font-bold text-[var(--foreground)] break-words">{{ $bItem['title'] ?? ($isPureSparePart ? 'Spare Part' : 'Repair Service') }}</p>
                                    <div class="mt-1 flex flex-wrap items-center gap-2 text-[11px] text-[var(--muted-foreground)]">
                                        @if(!empty($bItem['category']))
                                            <span class="rounded bg-[var(--card)] border border-[var(--border)] px-2 py-0.5 text-[10px] font-bold text-[var(--accent-dark)]">
                                                {{ $bItem['category'] }}
                                            </span>
                                        @endif
                                        @if(!empty($bItem['duration']))
                                            <span><i class="fa-regular fa-clock mr-1"></i>{{ $bItem['duration'] }}h {{ $wfMeta['duration_suffix'] }}</span>
                                        @endif
                                        @if($bWarrantyLabel)
                                            <span class="text-emerald-700 font-semibold"><i class="fa-solid fa-shield-halved mr-1 text-[10px]"></i>{{ $bWarrantyLabel }}</span>
                                        @endif
                                    </div>
                                </div>
                                <div class="text-left sm:text-right shrink-0">
                                    <p class="font-bold text-sm text-[var(--accent-dark)]">৳{{ number_format($bUnit * $bQty, 2) }}</p>
                                    <p class="text-[11px] text-[var(--muted-foreground)]">৳{{ number_format($bUnit, 0) }} × {{ $bQty }}</p>
                                </div>
                            </div>
                        @endforeach
                    </div>

                    <div class="rounded-lg border border-[var(--border)] bg-[var(--mint-50)]/80 px-4 py-3">
                        @include('partials.order-price-breakdown', [
                            'breakdown' => $orderBreakdown,
                            'voucherCode' => $repairRequest->voucher_code ?? null,
                            'itemLabel' => $isPureSparePart ? 'Spare Parts Price' : 'Services & Parts Price',
                            'compact' => true,
                        ])
                    </div>
                </div>
            @endif

            @if($repairRequest->repairJob && ($repairRequest->source ?? 'MARKETPLACE') !== 'DIRECT_SERVICE' && !in_array($currentStatus, ['PENDING', 'BIDDING', 'WAITING_APPROVAL'], true))
                @php
                    $activeJob = $repairRequest->repairJob;
                @endphp
                <div class="rounded-lg border border-[var(--border)] bg-[var(--mint-100)]/70 p-5 sm:p-6 shadow-sm space-y-3">
                    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2">
                        <div>
                            <span class="text-[10px] font-bold uppercase tracking-wider text-[var(--accent-dark)]">
                                Verified Workshop Quote &amp; Warranty Terms
                            </span>
                            <h3 class="text-base font-bold text-[var(--foreground)]">
                                Itemized Repair Breakdown
                            </h3>
                        </div>
                        <span class="text-lg font-bold text-[var(--accent-dark)] shrink-0 tabular-nums">
                            Total Payable: ৳{{ number_format($orderBreakdown['total_payable'] ?? 0, 2) }}
                        </span>
                    </div>
                    @include('requests.partials.quote-breakdown-list', [
                        'partsItems' => $activeJob->resolvedPartsItems(),
                        'partsCost' => $activeJob->resolvedPartsCost(),
                        'laborCost' => $activeJob->resolvedLaborCost(),
                        'hasWarranty' => $activeJob->hasWarrantyCoverage(),
                        'warrantyDays' => $activeJob->resolvedWarrantyDays(),
                    ])
                    <div class="rounded-lg border border-[var(--border)] bg-[var(--card)]/90 px-4 py-3">
                        @include('partials.order-price-breakdown', [
                            'breakdown' => $orderBreakdown,
                            'voucherCode' => $repairRequest->voucher_code ?? null,
                            'itemLabel' => 'Approved Workshop Quote',
                            'compact' => true,
                        ])
                    </div>
                </div>
            @endif

            <!-- Quote 2: Final Physical Diagnosis Approval Card (WAITING_APPROVAL) -->
            @if($currentStatus === 'WAITING_APPROVAL')
                @php
                    $pendingQuoteJob = $repairRequest->repairJob;
                @endphp
                <div class="rounded-lg border-2 border-amber-400 bg-amber-50/90 p-5 sm:p-6 shadow-sm space-y-4">
                    <div class="flex flex-col sm:flex-row sm:items-start justify-between gap-3">
                        <div>
                            <span class="rounded bg-amber-200 px-3 py-0.5 text-[10px] font-semibold uppercase text-amber-900">
                                Final Estimate • Action Required
                            </span>
                            <h3 class="mt-1 text-lg font-bold text-[#203126]">Bench Inspection Complete — Approve Final Quote</h3>
                            <p class="mt-1 text-xs text-amber-950/80 leading-relaxed">
                                {{ $pendingQuoteJob->diagnosis_notes ?? 'Physical bench inspection is complete. Review the itemized final parts and labor quote below before repair work begins.' }}
                            </p>
                        </div>
                        <div class="text-right shrink-0">
                            <span class="text-[10px] uppercase font-bold text-amber-900 block">Final Quote</span>
                            <span class="text-2xl font-bold text-[#244229]">
                                ৳{{ number_format($pendingQuoteJob->final_quoted_amount ?? $repairRequest->quoted_final_amount ?? 0, 2) }}
                            </span>
                        </div>
                    </div>

                    @if($pendingQuoteJob)
                        @include('requests.partials.quote-breakdown-list', [
                            'partsItems' => $pendingQuoteJob->resolvedPartsItems(),
                            'partsCost' => $pendingQuoteJob->resolvedPartsCost(),
                            'laborCost' => $pendingQuoteJob->resolvedLaborCost(),
                            'hasWarranty' => $pendingQuoteJob->hasWarrantyCoverage(),
                            'warrantyDays' => $pendingQuoteJob->resolvedWarrantyDays(),
                            'theme' => 'amber',
                        ])
                    @endif

                    @if($canActAsCustomer)
                        <div class="flex flex-wrap items-center gap-3 pt-2">
                            <form method="POST" action="{{ route('requests.respond-final-quote', $repairRequest->id) }}">
                                @csrf
                                <input type="hidden" name="decision" value="approve">
                                <button type="submit" class="rounded-md bg-[#244229] px-5 py-2.5 text-xs font-bold text-white shadow hover:opacity-90 transition">
                                    Approve Quote & Start Repair
                                </button>
                            </form>
                            <form method="POST" action="{{ route('requests.respond-final-quote', $repairRequest->id) }}">
                                @csrf
                                <input type="hidden" name="decision" value="decline">
                                <button type="submit" class="rounded-md border border-rose-300 bg-white px-5 py-2.5 text-xs font-bold text-rose-800 hover:bg-rose-50 transition">
                                    Decline Quote & Schedule Device Return
                                </button>
                            </form>
                        </div>
                    @endif
                </div>
            @endif

            <!-- Status Progress Timeline -->
            <div class="meramot-card p-6 shadow-sm">
                <h2 class="text-sm font-bold uppercase tracking-wider text-[var(--muted-foreground)] mb-4">
                    {{ $isPureSparePart ? 'Order Lifecycle Status' : 'Repair Lifecycle Status' }}
                </h2>

                @php
                    $statusIcons = [
                        'DRAFT' => 'fa-file-lines',
                        'PENDING' => 'fa-clock',
                        'PLACED' => 'fa-receipt',
                        'BIDDING' => 'fa-gavel',
                        'CONFIRMED' => 'fa-box-open',
                        'ASSIGNED' => 'fa-handshake',
                        'PICKUP' => 'fa-truck-pickup',
                        'PICKUP_SCHEDULED' => 'fa-calendar-check',
                        'PICKED_UP' => 'fa-box',
                        'AT_SHOP' => 'fa-store',
                        'DIAGNOSING' => 'fa-magnifying-glass',
                        'WAITING_APPROVAL' => 'fa-hourglass-half',
                        'REPAIRING' => 'fa-wrench',
                        'READY_FOR_DISPATCH' => 'fa-box-archive',
                        'READY_FOR_PICKUP' => 'fa-store',
                        'RETURN_SCHEDULED' => 'fa-truck',
                        'OUT_FOR_DELIVERY' => 'fa-truck-fast',
                        'DELIVERY' => 'fa-truck-fast',
                        'RETURNING' => 'fa-truck-fast',
                        'RETURNED_TO_CUSTOMER' => 'fa-rotate-left',
                        'COMPLETED' => 'fa-circle-check',
                        'CANCELLED' => 'fa-circle-xmark',
                        'REJECTED' => 'fa-ban',
                    ];
                    $currentStatusLabel = \App\Services\OrderWorkflowResolver::stageLabel($repairRequest, $currentStatus);
                    $currentStatusIcon = $statusIcons[$currentStatus] ?? 'fa-circle';
                    $lifecycleSteps = $wfMeta['steps'] ?? [];
                @endphp

                <!-- Current Status Badge -->
                <div class="mb-6 flex flex-col sm:flex-row sm:items-center justify-between gap-3 p-4 rounded-lg bg-[var(--mint-100)] border border-[var(--border)]">
                    <div class="flex items-center gap-3 min-w-0">
                        <div class="h-12 w-12 rounded-xl bg-[var(--accent-dark)] flex items-center justify-center text-[var(--accent-foreground)] shrink-0">
                            <i class="fa-solid {{ $currentStatusIcon }} text-lg"></i>
                        </div>
                        <div class="min-w-0">
                            <p class="text-[10px] uppercase tracking-wider text-[var(--muted-foreground)] font-bold">Current Status</p>
                            <h3 class="text-lg font-bold text-[var(--foreground)]">{{ $currentStatusLabel }}</h3>
                            <p class="text-xs text-[var(--muted-foreground)]">
                                Last updated: {{ $repairRequest->updated_at?->diffForHumans() ?? 'just now' }}
                            </p>
                        </div>
                    </div>

                    @php
                        $completedShop = $repairRequest->repairJob?->shop ?? $repairRequest->requestedShop;
                        $isOrderOwner = auth()->check() && (int) auth()->id() === (int) $repairRequest->customer_id;
                    @endphp
                    @if($isOrderOwner && in_array($currentStatus, ['COMPLETED', 'RETURNED_TO_CUSTOMER'], true) && $completedShop)
                        <div class="flex flex-col sm:flex-row flex-wrap items-stretch sm:items-center gap-2 shrink-0 w-full sm:w-auto">
                            @if($repairRequest->review)
                                <a
                                    href="{{ route('shops.show', $completedShop->slug) }}?edit_review={{ $repairRequest->review->id }}#review-{{ $repairRequest->review->id }}"
                                    class="w-full sm:w-auto inline-flex items-center justify-center whitespace-nowrap gap-1.5 rounded-md border border-emerald-300 bg-emerald-100 px-4 py-2 text-xs font-bold text-emerald-900 shadow-sm hover:bg-emerald-200 transition"
                                >
                                    <i class="fa-solid fa-pen-to-square text-emerald-700"></i>
                                    <span>Edit Review ({{ $repairRequest->review->rating }}★)</span>
                                </a>
                                <form
                                    method="POST"
                                    action="{{ route('reviews.destroy', $repairRequest->review->id) }}"
                                    data-confirm-delete
                                    data-confirm-title="Delete Verified Review?"
                                    data-confirm-item="Order #{{ $repairRequest->id }}"
                                    data-confirm-message="Your verified review will be deleted and you can write a new one anytime."
                                    data-confirm-cta="Delete Review"
                                    class="w-full sm:w-auto inline-flex"
                                >
                                    @csrf
                                    @method('DELETE')
                                    <input type="hidden" name="redirect_back" value="1">
                                    <button
                                        type="submit"
                                        class="w-full sm:w-auto inline-flex items-center justify-center whitespace-nowrap gap-1.5 rounded-md bg-rose-600 px-4 py-2 text-xs font-bold text-white shadow-sm hover:bg-rose-700 transition"
                                    >
                                        <i class="fa-solid fa-trash-can text-[11px]"></i>
                                        <span>Delete Review</span>
                                    </button>
                                </form>
                            @else
                                <a
                                    href="{{ route('reviews.create', ['shopId' => $completedShop->id, 'order_id' => $repairRequest->id]) }}"
                                    class="w-full sm:w-auto inline-flex items-center justify-center whitespace-nowrap gap-1.5 rounded-md bg-emerald-600 px-4 py-2.5 text-xs font-bold text-white shadow-sm hover:bg-emerald-700 transition"
                                >
                                    <i class="fa-solid fa-certificate"></i>
                                    <span>{{ $wfMeta['review_cta_label'] }}</span>
                                </a>
                            @endif
                        </div>
                    @endif
                </div>

                <!-- Progress Steps -->
                <div class="space-y-3">
                    @foreach($lifecycleSteps as $step)
                        @php
                            $stepState = $step['state'] ?? 'upcoming';
                            $stepIcon = $statusIcons[$step['key'] ?? ''] ?? 'fa-circle';
                            $isDoneStep = $stepState === 'done';
                            $isActiveStep = $stepState === 'active';
                            $isCancelledStep = $stepState === 'cancelled';
                        @endphp
                        <div class="flex items-center gap-3">
                            <div class="h-10 w-10 rounded-full flex items-center justify-center shrink-0 {{ $isDoneStep ? 'bg-emerald-600 text-white' : ($isActiveStep ? 'bg-[var(--accent-dark)] text-[var(--accent-foreground)]' : ($isCancelledStep ? 'bg-rose-600 text-white' : 'bg-[var(--mint-200)] text-[var(--muted-foreground)]')) }}">
                                @if($isDoneStep)
                                    <i class="fa-solid fa-check text-sm"></i>
                                @elseif($isCancelledStep)
                                    <i class="fa-solid fa-xmark text-sm"></i>
                                @else
                                    <i class="fa-solid {{ $stepIcon }} text-sm"></i>
                                @endif
                            </div>

                            <div class="flex-1 min-w-0">
                                <p class="text-sm font-bold {{ $isActiveStep ? 'text-[var(--accent-dark)]' : ($isDoneStep ? 'text-emerald-700' : ($isCancelledStep ? 'text-rose-700' : 'text-[var(--muted-foreground)]')) }}">
                                    {{ $step['label'] }}
                                </p>
                                <p class="text-xs text-[var(--muted-foreground)]">
                                    {{ $isActiveStep ? 'In progress' : ($isDoneStep ? 'Completed' : ($isCancelledStep ? 'Stopped' : 'Upcoming')) }}
                                </p>
                            </div>

                            @if($isActiveStep)
                                <span class="px-2.5 py-1 rounded bg-[var(--accent-dark)] text-[var(--accent-foreground)] text-[10px] font-bold uppercase">
                                    Active
                                </span>
                            @elseif($isCancelledStep)
                                <span class="px-2.5 py-1 rounded bg-rose-100 text-rose-800 border border-rose-300 text-[10px] font-bold uppercase">
                                    Stopped
                                </span>
                            @endif
                        </div>

                        @if(!$loop->last)
                            <div class="ml-5 h-5 w-0.5 {{ $isDoneStep ? 'bg-emerald-600' : 'bg-[var(--border)]' }}"></div>
                        @endif
                    @endforeach
                </div>
            </div>

            <!-- Courier & Handover Status Card -->
            @if($repairRequest->deliveryJobs && $repairRequest->deliveryJobs->isNotEmpty())
                @php
                    $orderedTrips = $repairRequest->deliveryJobs->sortBy('id');
                @endphp
                <div class="meramot-card p-6 shadow-sm space-y-4">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <div>
                            <h2 class="text-sm font-bold uppercase tracking-wider text-[var(--muted-foreground)]">
                                Courier &amp; Handover Status
                            </h2>
                            <p class="text-xs text-[var(--muted-foreground)] mt-0.5">
                                {{ $isTerminalCancelled ? 'Courier dispatch has been cancelled for this order.' : 'Pickup and return milestones synced with your assigned courier.' }}
                            </p>
                        </div>
                    </div>

                    <div class="space-y-3">
                        @foreach($orderedTrips as $trip)
                            @php
                                $isReturnTrip = strtoupper((string) $trip->direction) === 'TO_CUSTOMER';
                                $tripUpper = strtoupper((string) $trip->status);
                                $isCancelledTrip = $isTerminalCancelled || in_array($tripUpper, ['CANCELLED', 'FAILED'], true);
                                $tripLabel = $isCancelledTrip ? 'Cancelled' : \App\Services\DeliveryLifecycleService::milestoneLabel($trip);
                                $tripStages = \App\Services\DeliveryLifecycleService::canonicalStages($trip);
                                $shipCopy = \App\Services\OrderWorkflowResolver::shipmentCopy($repairRequest, (string) $trip->direction);
                                $customerHandoverCode = !$isReturnTrip
                                    ? (in_array($tripUpper, ['PENDING', 'SCHEDULED', 'DISPATCHED'], true) ? $trip->pickup_otp : null)
                                    : (in_array($tripUpper, ['PENDING', 'SCHEDULED', 'DISPATCHED', 'PICKED_UP', 'IN_TRANSIT'], true) ? $trip->dropoff_otp : null);
                            @endphp
                            <div class="rounded-lg border border-[var(--border)] bg-[var(--mint-100)]/55 p-4 space-y-3">
                                <div class="flex flex-wrap items-start justify-between gap-2">
                                    <div class="min-w-0">
                                        <div class="flex flex-wrap items-center gap-2">
                                            <span class="rounded bg-[var(--card)] border border-[var(--border)] px-2.5 py-0.5 text-[10px] font-bold uppercase text-[var(--accent-dark)]">
                                                {{ $shipCopy['badge'] }}
                                            </span>
                                            @if($trip->tracking_code)
                                                <span class="font-mono text-xs text-[var(--muted-foreground)]">{{ $trip->tracking_code }}</span>
                                            @endif
                                        </div>
                                        <p class="mt-1.5 text-xs text-[var(--foreground)] break-words">
                                            @if($isCancelledTrip)
                                                <span class="text-[var(--muted-foreground)]">Dispatch cancelled.</span>
                                            @elseif($trip->rider_name || $trip->deliveryAgent?->user?->name)
                                                Courier: <strong>{{ $trip->rider_name ?? $trip->deliveryAgent?->user?->name }}</strong>
                                                @if($trip->rider_phone || $trip->deliveryAgent?->user?->phone)
                                                    &bull; {{ $trip->rider_phone ?? $trip->deliveryAgent?->user?->phone }}
                                                @endif
                                            @else
                                                <span class="text-[var(--muted-foreground)]">Awaiting courier acceptance from the dispatch queue.</span>
                                            @endif
                                        </p>
                                    </div>

                                    <div class="flex items-center gap-2 shrink-0">
                                        <span class="rounded-md px-3 py-1 text-[11px] font-bold border {{ $isCancelledTrip ? 'bg-rose-100 text-rose-800 border-rose-300' : ($tripUpper === 'DELIVERED' ? 'bg-emerald-100 text-emerald-900 border-emerald-300' : 'bg-[var(--card)] text-[var(--accent-dark)] border-[var(--border)]') }}">
                                            {{ $tripLabel }}
                                        </span>
                                        @if(!$isCancelledTrip)
                                            <a href="{{ route('tracking.show', $trip->id) }}" class="rounded-md border border-[var(--border)] bg-[var(--card)] px-3 py-1 text-[11px] font-bold text-[var(--accent-dark)] hover:bg-[var(--mint-200)] transition">
                                                Route Map
                                            </a>
                                        @endif
                                    </div>
                                </div>

                                @if(!$isCancelledTrip)
                                    <div class="grid grid-cols-2 sm:grid-cols-4 gap-1.5">
                                        @foreach($tripStages as $st)
                                            <div class="rounded-lg border px-2 py-1.5 text-center {{ $st['state'] === 'done' ? 'bg-emerald-100/80 border-emerald-300 text-emerald-900' : ($st['state'] === 'current' ? 'bg-[var(--accent-dark)] border-[var(--accent-dark)] text-[var(--accent-foreground)]' : 'bg-[var(--card)] border-[var(--border)] text-[var(--muted-foreground)]') }}">
                                                <p class="text-[10px] font-bold truncate">{{ $st['label'] }}</p>
                                            </div>
                                        @endforeach
                                    </div>

                                    @if($canActAsCustomer && $customerHandoverCode)
                                        <div class="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-amber-300 bg-amber-50/90 px-3.5 py-2.5 text-xs">
                                            <span class="font-medium text-amber-950">
                                                {{ $isReturnTrip ? ('Share this delivery confirmation code when receiving ' . ($isPureSparePart ? 'your order:' : 'your device:')) : 'Share this pickup code with the courier at handover:' }}
                                            </span>
                                            <span class="rounded-lg bg-white border border-amber-300 px-3 py-1 font-mono text-sm font-bold tracking-widest text-[#163625]">
                                                {{ $customerHandoverCode }}
                                            </span>
                                        </div>
                                    @endif
                                @else
                                    <p class="text-xs font-medium text-rose-800 dark:text-rose-300">
                                        Trip cancelled — no courier handover or delivery is scheduled.
                                    </p>
                                @endif
                            </div>
                        @endforeach
                    </div>
                </div>
            @elseif(!$repairRequest->requiresCourierLogistics())
                @php
                    $walkInShop = $repairRequest->repairJob?->shop ?? $repairRequest->requestedShop;
                    $walkInShopName = $walkInShop?->name ?? ($isPureSparePart ? 'the store' : 'the workshop');
                @endphp
                @if($isTerminalCancelled)
                    <div class="meramot-card p-5 sm:p-6 shadow-sm border border-rose-300 bg-rose-50/50 space-y-2">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <h2 class="text-sm font-bold uppercase tracking-wider text-rose-900">
                                <i class="fa-solid fa-ban mr-1.5 text-rose-700"></i>{{ $isPureSparePart ? 'Store Pickup — Cancelled' : 'In-Shop Walk-In Service — Cancelled' }}
                            </h2>
                            <span class="rounded bg-rose-100 border border-rose-300 px-3 py-0.5 text-[11px] font-bold text-rose-800">
                                {{ $currentStatus === 'REJECTED' ? 'Declined' : 'Cancelled' }}
                            </span>
                        </div>
                        <p class="text-xs text-[var(--muted-foreground)] leading-relaxed">
                            This order has been {{ $currentStatus === 'REJECTED' ? 'declined' : 'cancelled' }}. No counter pickup or drop-off is required at {{ $walkInShopName }}.
                        </p>
                    </div>
                @else
                <div class="meramot-card p-5 sm:p-6 shadow-sm border border-emerald-300 bg-emerald-50/60 space-y-2.5">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <h2 class="text-sm font-bold uppercase tracking-wider text-emerald-950">
                            <i class="fa-solid fa-store mr-1.5 text-emerald-700"></i>{{ $isPureSparePart ? 'Store Pickup' : 'In-Shop Walk-In Service' }}
                        </h2>
                        <span class="rounded bg-emerald-100 border border-emerald-300 px-3 py-0.5 text-[11px] font-bold text-emerald-900">
                            No Courier Needed &bull; ৳0 Delivery
                        </span>
                    </div>
                    <p class="text-xs text-[var(--foreground)] leading-relaxed">
                        @if($isPureSparePart)
                            @if(in_array($currentStatus, ['READY_FOR_PICKUP', 'RETURN_SCHEDULED', 'READY_TO_RETURN'], true))
                                Your spare parts are packed and ready for collection at {{ $walkInShopName }} counter.
                                @if($payCtx['is_cod'] && !$payCtx['is_paid'])
                                    Pay cash at {{ $walkInShopName }} counter when collecting your items.
                                @endif
                            @elseif($payCtx['is_cod'] && !$payCtx['is_paid'])
                                Pay cash at {{ $walkInShopName }} counter when collecting your items — no courier dispatch is required.
                            @else
                                Collect your items in person at {{ $walkInShopName }} once ready — no courier dispatch is required.
                            @endif
                        @elseif(in_array($currentStatus, ['READY_FOR_PICKUP', 'RETURN_SCHEDULED', 'READY_TO_RETURN'], true))
                            Your device repair is complete and ready for pickup at {{ $walkInShopName }} counter.
                            @if($payCtx['is_cod'] && !$payCtx['is_paid'])
                                Pay cash at {{ $walkInShopName }} counter when collecting your device.
                            @endif
                        @else
                            Drop off your device in person at {{ $walkInShopName }}
                            @if($payCtx['is_cod'] && !$payCtx['is_paid'])
                                and pay cash at {{ $walkInShopName }} counter when collecting your device
                            @endif
                            — no courier dispatch is required.
                        @endif
                    </p>
                    @if($canActAsCustomer && !$repairRequest->hasReturnCourierLeg() && !empty($repairRequest->pickup_code))
                        <div class="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-amber-300 bg-amber-50/90 px-3.5 py-2.5 text-xs">
                            <span class="font-medium text-amber-950">Counter Pickup Code — show at {{ $walkInShopName }} when collecting {{ $isPureSparePart ? 'your items' : 'your device' }}:</span>
                            <span class="rounded-lg bg-white border border-amber-300 px-3 py-1 font-mono text-sm font-bold tracking-widest text-[#163625]">
                                {{ $repairRequest->pickup_code }}
                            </span>
                        </div>
                    @endif
                    @if($walkInShop)
                        <div class="rounded-xl border border-[var(--border)] bg-[var(--card)] px-3.5 py-2.5 text-xs">
                            <span class="font-bold text-[var(--foreground)]">{{ $walkInShop->name }}{{ $walkInShop->display_branch_tag ? ' [' . $walkInShop->display_branch_tag . ']' : '' }}</span>
                            <span class="block text-[var(--muted-foreground)] mt-0.5">{{ $walkInShop->public_address }}</span>
                        </div>
                    @endif
                </div>
                @endif
            @endif

            <!-- Device / Order Information Card -->
            <div class="meramot-card p-6 shadow-sm">
                <h2 class="text-sm font-bold uppercase tracking-wider text-[var(--muted-foreground)] mb-4">
                    {{ $isPureSparePart ? 'Order Details' : 'Device & Service Information' }}
                </h2>

                @if(!$isPureSparePart)
                <div class="grid grid-cols-2 md:grid-cols-3 gap-4">
                    <div>
                        <p class="text-xs text-[var(--muted-foreground)] uppercase tracking-wider font-bold mb-1">Device Type</p>
                        <p class="text-sm font-semibold text-[var(--foreground)]">{{ $repairRequest->device_type }}</p>
                    </div>
                    <div>
                        <p class="text-xs text-[var(--muted-foreground)] uppercase tracking-wider font-bold mb-1">Brand / Workshop</p>
                        <p class="text-sm font-semibold text-[var(--foreground)]">{{ $repairRequest->brand }}</p>
                    </div>
                    <div>
                        <p class="text-xs text-[var(--muted-foreground)] uppercase tracking-wider font-bold mb-1">Model</p>
                        <p class="text-sm font-semibold text-[var(--foreground)]">{{ $repairRequest->model_name }}</p>
                    </div>
                    @if($repairRequest->serial_number)
                    <div class="col-span-2">
                        <p class="text-xs text-[var(--muted-foreground)] uppercase tracking-wider font-bold mb-1">Serial Number</p>
                        <p class="text-sm font-mono text-[var(--foreground)]">{{ $repairRequest->serial_number }}</p>
                    </div>
                    @endif
                </div>
                @endif

                @php
                    $rawIssueTitle = (string) ($repairRequest->issue_title ?? '');
                    $rawIssueDesc = (string) ($repairRequest->issue_description ?? '');
                    if ($isPureSparePart) {
                        $rawIssueTitle = preg_replace('/Direct Service Booking/i', 'Spare Parts Order', $rawIssueTitle);
                        $rawIssueDesc = preg_replace('/Booked Direct Services:/i', 'Ordered Spare Parts:', $rawIssueDesc);
                        $rawIssueDesc = preg_replace('/Selected Services:/i', 'Ordered Spare Parts:', $rawIssueDesc);
                        $rawIssueDesc = preg_replace('/Direct Service Booking/i', 'Spare Parts Order', $rawIssueDesc);
                    }
                @endphp
                <div class="{{ $isPureSparePart ? '' : 'mt-4 pt-4 border-t border-[var(--border)]' }}">
                    <p class="text-xs text-[var(--muted-foreground)] uppercase tracking-wider font-bold mb-1">{{ $isPureSparePart ? 'Order Notes' : 'Issue / Order Details' }}</p>
                    <h3 class="text-base font-bold text-[var(--foreground)] mb-2">{{ $rawIssueTitle }}</h3>
                    <p class="text-xs sm:text-sm text-[var(--muted-foreground)] leading-relaxed whitespace-pre-line">{{ $rawIssueDesc }}</p>
                    @if($wfMeta['show_ai_summary'])
                        @include('partials.ai-summary-card', ['repairRequest' => $repairRequest, 'allowRegenerate' => ($viewerRole === 'vendor' || $viewerRole === 'admin')])
                    @endif
                </div>

                @if($repairRequest->photos && count($repairRequest->photos) > 0)
                <div class="mt-4 pt-4 border-t border-[var(--border)]">
                    <p class="text-xs text-[var(--muted-foreground)] uppercase tracking-wider font-bold mb-3">Attached Photos</p>
                    <div class="grid grid-cols-3 gap-2">
                        @foreach($repairRequest->photos as $photo)
                            @php
                                $photoUrl = (str_starts_with($photo, 'http') || str_starts_with($photo, 'data:') || str_starts_with($photo, '/'))
                                    ? $photo
                                    : asset('storage/' . $photo);
                            @endphp
                            <button
                                type="button"
                                @click="lightboxPhoto = @js($photoUrl)"
                                class="group relative block overflow-hidden rounded-xl border border-[var(--border)] focus:outline-none"
                            >
                                <img src="{{ $photoUrl }}" alt="Device photo" class="w-full h-24 object-cover transition group-hover:scale-105 group-hover:opacity-90">
                                <span class="absolute bottom-1.5 right-1.5 rounded bg-black/60 px-2 py-0.5 text-[10px] font-bold text-white">
                                    <i class="fa-solid fa-magnifying-glass-plus mr-0.5"></i>Zoom
                                </span>
                            </button>
                        @endforeach
                    </div>
                </div>
                @endif

                @if($wfMeta['show_ai_summary'] && $repairRequest->ai_diagnostic_summary)
                <div class="mt-4 pt-4 border-t border-[var(--border)]">
                    <div class="flex items-center gap-2 mb-2">
                        <i class="fa-solid fa-microchip text-amber-600"></i>
                        <p class="text-xs text-[var(--muted-foreground)] uppercase tracking-wider font-bold">AI Diagnostic Summary</p>
                    </div>
                    <p class="text-xs sm:text-sm text-[var(--foreground)] bg-[var(--mint-100)] border border-[var(--border)] p-3.5 rounded-lg">
                        {{ $repairRequest->ai_diagnostic_summary }}
                    </p>
                </div>
                @endif
            </div>

            @if($repairRequest->issuedWarranties->isNotEmpty() || in_array($currentStatus, ['COMPLETED', 'RETURNED_TO_CUSTOMER'], true))
                <section id="warranty-section" class="rounded-lg border border-[var(--border)] bg-[var(--card)] p-5 sm:p-6 shadow-sm space-y-4">
                    <div class="flex flex-wrap items-center justify-between gap-2 border-b border-[var(--border)] pb-3">
                        <div>
                            <span class="text-[10px] font-bold uppercase tracking-wider text-[var(--accent-dark)]">
                                <i class="fa-solid fa-shield-halved mr-1"></i>Meramot Warranty Protection
                            </span>
                            <h2 class="text-base sm:text-lg font-bold text-[var(--foreground)]">
                                Active Warranty Coverage &amp; Claim History
                            </h2>
                            <p class="text-[11px] text-[var(--muted-foreground)] mt-0.5">
                                File repeatable claims during your active warranty period with issue explanation and photos. Meramot Admin reviews each claim and issues Refund, Replacement, or Free Repair.
                            </p>
                        </div>
                        <span class="rounded bg-[var(--mint-100)] border border-[var(--border)] px-3 py-1 text-[11px] font-bold text-[var(--accent-dark)]">
                            {{ $repairRequest->issuedWarranties->filter(fn ($w) => $w->isCurrentlyActive())->count() }} Active
                        </span>
                    </div>

                    @if($repairRequest->issuedWarranties->isNotEmpty())
                        <div class="space-y-4">
                            @foreach($repairRequest->issuedWarranties as $orderWarranty)
                                @include('requests.partials.warranty-card', [
                                    'w' => $orderWarranty,
                                    'canActAsCustomer' => $canActAsCustomer,
                                    'showOrderLink' => false,
                                    'openByDefault' => $repairRequest->issuedWarranties->count() === 1 && $orderWarranty->isCurrentlyActive() && $orderWarranty->claims->isEmpty(),
                                ])
                            @endforeach
                        </div>
                    @else
                        <div class="rounded-md border border-dashed border-[var(--border)] bg-[var(--mint-50)]/45 p-4 text-xs text-[var(--muted-foreground)]">
                            No active extended item warranty certificates were issued on this completed order.
                        </div>
                    @endif
                </section>
            @endif

            <!-- Vendor Bids Section (Path A: Marketplace Quote 1) -->
            @if(($repairRequest->source ?? 'MARKETPLACE') !== 'DIRECT_SERVICE' && ($currentStatus === 'BIDDING' || $repairRequest->bids->count() > 0))
            <div class="meramot-card p-6 shadow-sm" x-data="{
                bidSort: 'price',
                sortBidCards(mode) {
                    this.bidSort = mode;
                    const container = this.$refs.bidsContainer;
                    if (!container) return;
                    const cards = Array.from(container.querySelectorAll('[data-bid-card]'));
                    cards.sort((a, b) => {
                        if (mode === 'turnaround') return Number(a.dataset.days || 99) - Number(b.dataset.days || 99);
                        if (mode === 'warranty') return Number(b.dataset.warranty || 0) - Number(a.dataset.warranty || 0);
                        if (mode === 'rating') return Number(b.dataset.rating || 0) - Number(a.dataset.rating || 0);
                        return Number(a.dataset.price || 0) - Number(b.dataset.price || 0);
                    });
                    cards.forEach((c) => container.appendChild(c));
                }
            }">
                <div class="flex flex-wrap items-center justify-between gap-2 mb-4">
                    <h2 class="text-sm font-bold uppercase tracking-wider text-[var(--muted-foreground)]">
                        Vendor Bids ({{ $repairRequest->bids->count() }})
                    </h2>
                    <div class="flex flex-wrap items-center gap-1.5">
                        @if($repairRequest->bids->count() > 1)
                            @foreach(['price' => 'Lowest Price', 'turnaround' => 'Fastest', 'warranty' => 'Best Warranty', 'rating' => 'Top Rated'] as $bKey => $bLabel)
                                <button
                                    type="button"
                                    @click="sortBidCards('{{ $bKey }}')"
                                    class="rounded border px-2.5 py-1 text-[10px] font-bold transition"
                                    :class="bidSort === '{{ $bKey }}' ? 'bg-[var(--accent-dark)] text-[var(--accent-foreground)] border-[var(--accent-dark)]' : 'bg-[var(--mint-100)] text-[var(--foreground)] border-[var(--border)]'"
                                >
                                    {{ $bLabel }}
                                </button>
                            @endforeach
                        @endif
                        @if($currentStatus === 'BIDDING')
                            <span class="px-3 py-1 rounded-md bg-[var(--mint-100)] border border-[var(--border)] text-[var(--accent-dark)] text-xs font-bold">
                                Bidding Open
                            </span>
                        @endif
                    </div>
                </div>

                @if($repairRequest->bids->count() > 0)
                    <div class="space-y-3" x-ref="bidsContainer">
                        @foreach($repairRequest->bids as $bid)
                            @php
                                $bidPartsItems = $bid->resolvedPartsItems();
                                $bidHasWarranty = $bid->hasWarrantyCoverage();
                                $bidWarrantyDays = $bid->resolvedWarrantyDays();
                                $authOwnsBidShop = auth()->check()
                                    && auth()->user()->role === 'vendor'
                                    && auth()->user()->vendorProfile
                                    && (int) ($bid->shop?->vendor_profile_id ?? 0) === (int) auth()->user()->vendorProfile->id;
                            @endphp
                            <div
                                data-bid-card
                                data-price="{{ (float) $bid->proposed_cost }}"
                                data-days="{{ (int) ($bid->estimated_days ?? 99) }}"
                                data-warranty="{{ (int) $bidWarrantyDays }}"
                                data-rating="{{ (float) ($bid->shop?->rating ?? 0) }}"
                                class="p-4 rounded-lg border border-[var(--border)] {{ $bid->id === $repairRequest->selected_bid_id ? 'bg-[var(--mint-100)] border-emerald-600' : 'bg-[var(--mint-100)]/40' }}"
                            >
                                <div class="flex items-start justify-between gap-3 mb-3">
                                    <div class="flex-1 min-w-0">
                                        <h3 class="text-sm font-bold text-[var(--foreground)]">
                                            {{ $bid->shop->name ?? ('Vendor #' . $bid->shop_id) }}
                                        </h3>
                                        <p class="text-xs text-[var(--muted-foreground)]">
                                            {{ $bid->created_at?->diffForHumans() }}
                                        </p>
                                    </div>
                                    <div class="text-right shrink-0">
                                        <p class="text-lg font-bold text-[var(--accent-dark)]">
                                            ৳{{ number_format($bid->proposed_cost, 2) }}<span class="sr-only">{{ (int) $bid->proposed_cost }}</span>
                                        </p>
                                        <p class="text-xs text-[var(--muted-foreground)]">
                                            {{ $bid->estimated_days }} days
                                        </p>
                                    </div>
                                </div>

                                @if($bid->technician_note)
                                <p class="text-xs text-[var(--muted-foreground)] mb-3">
                                    {{ $bid->technician_note }}
                                </p>
                                @endif

                                <div class="mb-3">
                                    @include('requests.partials.quote-breakdown-list', [
                                        'partsItems' => $bidPartsItems,
                                        'partsCost' => $bid->parts_cost ?? 0,
                                        'laborCost' => $bid->labor_cost ?? 0,
                                        'hasWarranty' => $bidHasWarranty,
                                        'warrantyDays' => $bidWarrantyDays,
                                        'compact' => true,
                                    ])
                                </div>

                                <div class="flex flex-wrap items-center justify-between gap-2 text-xs">
                                    <div class="flex flex-wrap items-center gap-2">
                                        <span class="px-2.5 py-1 rounded-md bg-[var(--card)] border border-[var(--border)] text-[var(--foreground)]">
                                            Parts: ৳{{ number_format($bid->parts_cost ?? 0, 2) }}
                                        </span>
                                        <span class="px-2.5 py-1 rounded-md bg-[var(--card)] border border-[var(--border)] text-[var(--foreground)]">
                                            Labor: ৳{{ number_format($bid->labor_cost ?? 0, 2) }}
                                        </span>
                                        @php
                                            $partDaysList = collect($bidPartsItems)
                                                ->map(fn ($p) => (bool) ($p['has_warranty'] ?? false) ? (int) ($p['warranty_days'] ?? 0) : 0);
                                            $warrantiedPartsCount = $partDaysList->filter(fn ($d) => $d > 0)->count();
                                            $allPartsSameDays = $warrantiedPartsCount > 0
                                                && $warrantiedPartsCount === $partDaysList->count()
                                                && $partDaysList->unique()->count() === 1;
                                            $bidWarrantyPillText = ($bidHasWarranty && $bidWarrantyDays > 0)
                                                ? ($allPartsSameDays ? "✓ Warranty: {$bidWarrantyDays} days" : "✓ Warranty: up to {$bidWarrantyDays} days")
                                                : 'No parts warranty';
                                        @endphp
                                        <span class="px-2.5 py-1 rounded-md {{ $bidHasWarranty ? 'bg-emerald-100 border border-emerald-300 text-emerald-900 font-semibold' : 'bg-[var(--card)] border border-[var(--border)] text-[var(--muted-foreground)]' }}">
                                            {{ $bidWarrantyPillText }}
                                        </span>
                                    </div>

                                    @if($currentStatus === 'BIDDING' && $authOwnsBidShop)
                                        <a href="{{ route('vendor.bidding-board') }}#ticket-{{ $repairRequest->id }}" class="font-bold text-[var(--accent-dark)] hover:underline">
                                            Edit Estimate &rarr;
                                        </a>
                                    @endif
                                </div>

                                @if($bid->id === $repairRequest->selected_bid_id)
                                    <div class="mt-3 flex items-center gap-2 text-emerald-700">
                                        <i class="fa-solid fa-circle-check"></i>
                                        <span class="text-xs font-bold">Accepted Initial Estimate</span>
                                    </div>
                                @elseif($currentStatus === 'BIDDING' && $canActAsCustomer)
                                    <form method="POST" action="{{ route('requests.accept-bid', $repairRequest->id) }}" class="mt-3">
                                        @csrf
                                        <input type="hidden" name="bid_id" value="{{ $bid->id }}">
                                        <button type="submit" class="w-full py-2.5 rounded-full bg-[var(--accent-dark)] text-[var(--accent-foreground)] text-xs font-bold hover:opacity-90 transition shadow-sm">
                                            Accept This Bid &rarr;
                                        </button>
                                    </form>
                                @endif
                            </div>
                        @endforeach
                    </div>
                @else
                    <div class="text-center py-8">
                        <i class="fa-solid fa-inbox text-3xl text-[var(--muted-foreground)] mb-3"></i>
                        <p class="text-sm text-[var(--muted-foreground)]">
                            No estimates received yet. Verified workshops across your service region have been notified of your request.
                        </p>
                    </div>
                @endif
            </div>
            @endif

        </div>

        <!-- Right Column: Quick Actions & Summary -->
        <div class="space-y-6">

            <!-- Quick Actions Card -->
            @php
                $quickReviewShopId = $repairRequest->repairJob?->shop_id ?? $repairRequest->requested_shop_id;
            @endphp
            <div class="meramot-card p-5 shadow-sm">
                <h3 class="text-sm font-bold uppercase tracking-wider text-[var(--muted-foreground)] mb-4">
                    Quick Actions
                </h3>

                <div class="space-y-2.5">
                    @if($canActAsCustomer && $payCtx['can_pay_online'])
                        <a href="{{ route('payment.checkout', $repairRequest->id) }}" class="block w-full py-2.5 rounded-full {{ $payCtx['show_pay_online_as_secondary'] ? 'border border-[var(--border)] bg-[var(--card)] text-[var(--accent-dark)] hover:bg-[var(--mint-100)]' : 'bg-emerald-700 text-white hover:opacity-90' }} text-center text-xs font-bold transition">
                            <i class="fa-solid fa-credit-card mr-2"></i>{{ $payCtx['show_pay_online_as_secondary'] ? 'Pay Online Instead' : 'Secure Online Checkout' }}
                        </a>
                    @endif

                    @if(!$isTerminalCancelled && $wfMeta['show_live_gps'] && $activeDeliveryJob)
                        <a href="{{ route('tracking.show', $activeDeliveryJob->id) }}" class="block w-full py-2.5 rounded-full bg-[var(--accent-dark)] text-center text-xs font-bold text-[var(--accent-foreground)] hover:opacity-90 transition">
                            <i class="fa-solid fa-location-dot mr-2"></i>Track Rider Route
                        </a>
                        @if($activeDeliveryJob->delivery_agent_id)
                            <a href="{{ route('support.rider-chat.show', ['riderId' => $activeDeliveryJob->delivery_agent_id, 'delivery_job_id' => $activeDeliveryJob->id]) }}" class="block w-full py-2.5 rounded-full border border-[var(--border)] bg-[var(--mint-100)] text-center text-xs font-bold text-[var(--accent-dark)] hover:bg-[var(--mint-200)] transition">
                                <i class="fa-solid fa-comments mr-2"></i>Chat with Courier
                            </a>
                        @endif
                    @endif

                    @if($canActAsCustomer && in_array($currentStatus, ['COMPLETED', 'RETURNED_TO_CUSTOMER'], true) && $quickReviewShopId && !$repairRequest->review)
                        <a href="{{ route('reviews.create', ['shopId' => $quickReviewShopId, 'order_id' => $repairRequest->id]) }}" class="block w-full py-2.5 rounded-full bg-amber-500 text-center text-xs font-bold text-white hover:opacity-90 transition">
                            <i class="fa-solid fa-star mr-2"></i>{{ $wfMeta['review_cta_label'] }}
                        </a>
                    @endif

                    @if($canActAsCustomer && $wfMeta['can_return_spare_parts'])
                        <form method="POST" action="{{ route('requests.return-parts', $repairRequest->id) }}"
                              onsubmit="return confirm('Return spare parts from this order and restore store stock?');">
                            @csrf
                            <button type="submit" class="block w-full py-2.5 rounded-md bg-rose-700 text-center text-xs font-bold text-white hover:bg-rose-800 transition">
                                <i class="fa-solid fa-rotate-left mr-2"></i>Return Spare Parts
                            </button>
                        </form>
                    @endif

                    <a href="/requests" class="block w-full py-2.5 rounded-full bg-[var(--mint-100)] border border-[var(--border)] text-center text-xs font-bold text-[var(--foreground)] hover:bg-[var(--mint-200)] transition">
                        <i class="fa-solid fa-list-check mr-2 text-[var(--accent-dark)]"></i>All {{ $wfMeta['breadcrumb_parent'] }}
                    </a>

                    <a href="/ai-consultant/chat" class="flex items-center justify-center gap-2 w-full py-2.5 rounded-full bg-[var(--mint-100)] border border-[var(--border)] text-center text-xs font-bold text-[var(--accent-dark)] hover:bg-[var(--mint-200)] transition">
                        <img src="/images/mistri-ai-avatar.png" alt="Mistri AI" class="h-5 w-5 object-contain shrink-0">
                        <span>Ask Mistri AI</span>
                    </a>

                    <a href="/shops/explore" class="block w-full py-2.5 rounded-full bg-[var(--mint-100)] border border-[var(--border)] text-center text-xs font-bold text-[var(--foreground)] hover:bg-[var(--mint-200)] transition">
                        <i class="fa-solid fa-store mr-2"></i>Browse Verified Shops
                    </a>
                </div>
            </div>

            <!-- Order Summary Card -->
            <div class="meramot-card p-5 shadow-sm">
                <h3 class="text-sm font-bold uppercase tracking-wider text-[var(--muted-foreground)] mb-4">
                    {{ $isPureSparePart ? 'Order Summary' : 'Request Summary' }}
                </h3>

                <div class="space-y-3 text-xs">
                    <div class="flex items-center justify-between gap-2">
                        <span class="text-[var(--muted-foreground)]">Order ID</span>
                        <span class="font-bold text-[var(--foreground)]">#{{ $repairRequest->id }}</span>
                    </div>

                    <div class="flex items-center justify-between gap-2">
                        <span class="text-[var(--muted-foreground)]">Order Type</span>
                        <span class="font-bold text-[var(--accent-dark)]">{{ $wfMeta['type_badge'] }}</span>
                    </div>

                    <div class="flex items-center justify-between gap-2">
                        <span class="text-[var(--muted-foreground)]">Submitted</span>
                        <span class="font-bold text-[var(--foreground)]">{{ $repairRequest->created_at?->format('M d, Y') }}</span>
                    </div>

                    <div class="flex items-center justify-between gap-2">
                        <span class="text-[var(--muted-foreground)]">Delivery / Service Mode</span>
                        <span class="font-bold text-[var(--foreground)] text-right">{{ $wfMeta['service_mode_label'] }}</span>
                    </div>

                    @if(!$repairRequest->requiresCourierLogistics())
                        <div class="pt-3 border-t border-[var(--border)]">
                            <p class="text-[var(--muted-foreground)] mb-1">{{ $wfMeta['address_label'] }}</p>
                            <p class="font-semibold text-[var(--foreground)] leading-relaxed">
                                {{ $repairRequest->requestedShop?->address ?: ($repairRequest->requestedShop?->area ? ($repairRequest->requestedShop->area . ', ' . ($repairRequest->requestedShop->city ?? 'Dhaka')) : ($isPureSparePart ? 'Store Counter' : 'Workshop Counter')) }}
                            </p>
                        </div>
                    @elseif($repairRequest->pickup_address || $repairRequest->dropoff_address)
                        <div class="pt-3 border-t border-[var(--border)]">
                            <p class="text-[var(--muted-foreground)] mb-1">{{ $wfMeta['address_label'] }}</p>
                            <p class="font-semibold text-[var(--foreground)] leading-relaxed">
                                {{ $repairRequest->pickup_address ?: $repairRequest->dropoff_address }}
                            </p>
                        </div>
                    @endif

                    <div class="pt-3 border-t border-[var(--border)] space-y-1">
                        <div class="flex items-center justify-between gap-2">
                            <span class="text-[var(--muted-foreground)]">Payment</span>
                            <span class="rounded border px-2 py-0.5 text-[10px] font-bold {{ $payBadgeToneClass }}">
                                {{ $payCtx['payment_badge_text'] }}
                            </span>
                        </div>
                        @if($payCtx['is_cod'] && !$payCtx['is_paid'])
                            <p class="text-[11px] text-[var(--muted-foreground)] leading-snug">
                                {{ $isTerminalCancelled ? 'Order closed — no payment due.' : $payCtx['cod_subtitle'] }}
                            </p>
                        @elseif($payCtx['is_paid'] && $orderPaidTxn)
                            <p class="text-[11px] text-emerald-800 leading-snug">
                                Paid via {{ strtoupper((string) ($orderPaidTxn->payment_method ?? 'ONLINE')) }}
                            </p>
                        @endif
                    </div>

                    @if(!$isTerminalCancelled && $canActAsCustomer && !$repairRequest->hasReturnCourierLeg() && !empty($repairRequest->pickup_code))
                        <div class="pt-3 border-t border-[var(--border)] flex items-center justify-between gap-2">
                            <span class="text-[var(--muted-foreground)]">Counter Pickup Code</span>
                            <span class="rounded border border-amber-300 bg-amber-50 px-2.5 py-0.5 font-mono text-sm font-bold tracking-widest text-[#163625]">
                                {{ $repairRequest->pickup_code }}
                            </span>
                        </div>
                    @endif

                    @php
                        $summaryTotalPayable = round((float) ($orderBreakdown['total_payable'] ?? $repairRequest->quoted_final_amount ?? 0), 2);
                    @endphp
                    @if($summaryTotalPayable > 0)
                        <div class="pt-3 border-t border-[var(--border)]">
                            <div class="flex items-center justify-between gap-2">
                                <span class="text-[var(--muted-foreground)]">Total Payable</span>
                                <span class="text-lg font-bold text-[var(--accent-dark)] tabular-nums">
                                    ৳{{ number_format($summaryTotalPayable, 2) }}
                                </span>
                            </div>
                        </div>
                    @endif
                </div>
            </div>

            <!-- Mint Support Card -->
            <div class="rounded-lg border border-[var(--border)] bg-[var(--mint-100)] p-5 shadow-sm">
                <h3 class="text-sm font-bold text-[var(--foreground)] mb-2">
                    <i class="fa-solid fa-headset mr-2 text-[var(--accent-dark)]"></i>Need Payment or Courier Help?
                </h3>
                <p class="text-xs text-[var(--muted-foreground)] mb-3">
                    Our dedicated operations and dispute resolution team monitors every verified order.
                </p>
                <a href="{{ url('/support?order_id=' . $repairRequest->id) }}" class="block w-full py-2.5 rounded-full bg-[var(--accent-dark)] text-center text-xs font-bold text-[var(--accent-foreground)] hover:opacity-90 transition">
                    Open Support Desk
                </a>
            </div>

        </div>

    </div>

    <!-- Attached Photo Click-to-Zoom Lightbox Modal -->
    <div
        x-show="lightboxPhoto"
        x-cloak
        @keydown.escape.window="lightboxPhoto = null"
        class="fixed inset-0 z-[150] flex items-center justify-center p-4"
    >
        <div class="fixed inset-0 bg-black/80 backdrop-blur-sm" @click="lightboxPhoto = null"></div>
        <div class="relative z-[151] w-full max-w-3xl rounded-lg border border-[var(--border)] bg-[var(--card)] p-4 shadow-2xl space-y-3">
            <div class="flex items-center justify-between border-b border-[var(--border)] pb-2.5">
                <span class="text-xs font-bold uppercase tracking-wider text-[var(--accent-dark)]">Attached Device Photo Preview</span>
                <div class="flex items-center gap-2">
                    <a :href="lightboxPhoto" target="_blank" class="rounded-md border border-[var(--border)] bg-[var(--mint-100)] px-3 py-1 text-xs font-bold text-[var(--foreground)]">
                        Open Original &nearr;
                    </a>
                    <button type="button" @click="lightboxPhoto = null" class="h-8 w-8 rounded-full bg-[var(--accent-dark)] text-[var(--accent-foreground)] font-bold">✕</button>
                </div>
            </div>
            <div class="flex max-h-[75vh] items-center justify-center overflow-auto rounded-lg bg-black/90 p-2">
                <img :src="lightboxPhoto" alt="Zoomed device photo" class="max-h-[70vh] max-w-full rounded-xl object-contain">
            </div>
        </div>
    </div>

</div>
@endsection
