{{--
=============================================================================
FEATURE R17: Official Meramot Escrow Invoice & Pure-PHP PDF Receipt View
=============================================================================
Assigned Member: Md. Nawshad Zaman Khan [Student ID: 23301622]
Controller: PaymentGatewayController@showInvoice, downloadPdf
=============================================================================
--}}
@extends('layouts.app')

@section('title', 'Invoice ' . ($invoice->invoice_number ?? ('#' . $invoice->id)) . ' | Meramot')

@section('content')
@php
    $req = $invoice->repairRequest;
    $customer = $req?->customer;
    $shop = $invoice->shop ?? $invoice->repairJob?->shop ?? $req?->requestedShop;
    $issuedWarranties = $req ? $req->issuedWarranties : collect();
    $warranty = $invoice->repairJob?->warranty ?? $req?->repairJob?->warranty;
    $txn = $paidTransaction ?? null;
    $isPaid = strtoupper((string) $invoice->status) === 'PAID';
    $wfMeta = $req?->workflowMeta();
    $payCtx = $req?->paymentContext();
    $isPurePartOrder = $req?->isPureSparePartOrder() ?? false;
    $txnMethodUpper = strtoupper(trim((string) ($txn?->payment_method ?? $payCtx['method'] ?? '')));
    $isCashPayment = $txnMethodUpper === 'CASH' || !empty($payCtx['is_cod']);
    $orderStatusUpper = strtoupper((string) ($req?->status ?? ''));
    $hidePayNow = $isPaid || in_array($orderStatusUpper, ['CANCELLED', 'REJECTED'], true) || !empty($payCtx['is_paid']);
@endphp

<div class="mx-auto max-w-4xl px-4 py-6 md:px-6 space-y-5">
    <!-- Top Actions Bar -->
    <div class="flex flex-wrap items-center justify-between gap-3 print:hidden">
        <div class="flex items-center gap-2 text-xs text-[var(--muted-foreground)]">
            @if($req)
                <a href="{{ route('requests.track', $req->id) }}" class="inline-flex items-center gap-1.5 font-bold text-[var(--accent-dark)] hover:underline">
                    <i class="fa-solid fa-arrow-left"></i> Order #{{ $req->id }} Tracker
                </a>
                <span>•</span>
            @endif
            <span>Official Tax &amp; Payment Receipt</span>
        </div>

        <div class="flex flex-wrap items-center gap-2.5">
            <a href="{{ route('invoices.pdf', $invoice->id) }}" class="inline-flex items-center gap-2 rounded-md bg-[var(--accent-dark)] px-5 py-2.5 text-xs font-bold text-[var(--accent-foreground)] shadow hover:opacity-90 transition">
                <i class="fa-solid fa-file-arrow-down"></i> Download Official PDF
            </a>
            <button type="button" onclick="window.print()" class="inline-flex items-center gap-2 rounded-md border border-[var(--border)] bg-[var(--card)] px-4 py-2.5 text-xs font-bold text-[var(--foreground)] hover:bg-[var(--mint-100)] transition">
                <i class="fa-solid fa-print"></i> Print
            </button>
        </div>
    </div>

    @if(!session('success') && request()->boolean('paid'))
        <div class="rounded-lg border border-emerald-400 bg-emerald-50 p-4 text-xs text-emerald-950 flex items-center gap-3 print:hidden">
            <i class="fa-solid fa-circle-check text-emerald-700 text-base"></i>
            <div>
                <p class="font-bold">{{ $isCashPayment ? ($payCtx['cod_confirmed_flash'] ?? 'Cash payment recorded.') : (session('success') ?? 'Payment verified and secured under Meramot Buyer Protection.') }}</p>
            </div>
        </div>
    @endif

    <!-- Printable Official Invoice Card -->
    <div data-keep-light class="rounded-lg border border-[var(--border)] bg-white text-[#163625] shadow-sm overflow-hidden">
        <!-- Forest Green Brand Header -->
        <div class="bg-[#163625] text-white p-6 md:p-8 flex flex-wrap justify-between items-start gap-4">
            <div>
                <p class="text-[10px] font-bold uppercase tracking-[0.2em] text-emerald-200">Meramot Verified Marketplace</p>
                <h1 class="text-2xl md:text-3xl font-bold mt-1">OFFICIAL INVOICE</h1>
                <p class="text-xs text-white/80 mt-1">{{ $isPurePartOrder ? 'Verified Spare Parts Marketplace & Doorstep Delivery' : 'Buyer-Protected Electronics Diagnostics, Repair & Doorstep Logistics' }}</p>
            </div>
            <div class="text-left sm:text-right space-y-1">
                <p class="text-sm font-mono font-bold text-white">{{ $invoice->invoice_number }}</p>
                <div>
                    <span class="inline-flex items-center gap-1.5 rounded-md px-3 py-1 text-[11px] font-bold {{ $isPaid ? 'bg-emerald-300 text-emerald-950' : 'bg-amber-300 text-amber-950' }}">
                        <i class="fa-solid {{ $isPaid ? 'fa-check-circle' : 'fa-clock' }}"></i>
                        {{ strtoupper((string) $invoice->status) }}
                    </span>
                </div>
                <p class="text-[11px] text-white/75">Issued: {{ ($invoice->issued_at ?? $invoice->created_at ?? now())->format('d M Y, h:i A') }}</p>
            </div>
        </div>

        <div class="p-6 md:p-8 space-y-6 text-xs text-[var(--foreground)]">
            <!-- Billed To & Seller Meta -->
            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                <div class="rounded-lg border border-[var(--border)] bg-[var(--mint-100)]/65 p-4 space-y-1">
                    <p class="text-[10px] font-bold uppercase tracking-wider text-[var(--accent-dark)]">Billed To Customer</p>
                    <p class="text-sm font-bold">{{ $customer?->name ?? 'Meramot Customer' }}</p>
                    <p class="text-[var(--muted-foreground)]">{{ $customer?->email ?? 'N/A' }}</p>
                    <p class="text-[var(--muted-foreground)]">Phone: {{ $customer?->phone ?? ($req?->contact_phone ?? 'N/A') }}</p>
                    @if($req?->pickup_address)
                        <p class="text-[var(--muted-foreground)]">{{ $wfMeta['address_label'] ?? 'Address' }}: {{ $req->pickup_address }}</p>
                    @endif
                </div>

                <div class="rounded-lg border border-[var(--border)] bg-[var(--mint-100)]/65 p-4 space-y-1">
                    <p class="text-[10px] font-bold uppercase tracking-wider text-[var(--accent-dark)]">{{ $isPurePartOrder ? 'Seller & Order Info' : 'Partner Workshop & Device' }}</p>
                    <p class="text-sm font-bold">{{ $shop?->name ?? ($isPurePartOrder ? 'Meramot Verified Store' : 'Meramot Verified Partner Workshop') }}</p>
                    <p class="text-[var(--muted-foreground)]">Order Reference: <span class="font-mono font-bold">#{{ $invoice->repair_request_id }}</span> — {{ $req?->title ?? ($isPurePartOrder ? 'Spare Parts Order' : 'Device Repair') }}</p>
                    @if($isPurePartOrder)
                        <p class="text-[var(--muted-foreground)]">Order Type: {{ $wfMeta['type_badge'] ?? 'Spare Parts Order' }}</p>
                    @else
                        <p class="text-[var(--muted-foreground)]">Device: {{ trim(($req?->brand ?? '') . ' ' . ($req?->model_name ?? $req?->device_type ?? 'Electronics')) }}</p>
                    @endif
                    @if($isCashPayment)
                        <p class="text-[var(--muted-foreground)]">Payment Mode: Cash ({{ $payCtx['cod_label'] ?? 'Cash on Delivery' }}) — No Escrow Hold</p>
                    @elseif($txn)
                        <p class="text-[var(--muted-foreground)]">Gateway Ref: <span class="font-mono font-bold">{{ $txn->transaction_reference }}</span> ({{ $txn->payment_method }})@if(!empty($txn->payer_phone)) • bKash: <span class="font-mono font-bold">{{ $txn->payer_phone }}</span>@endif</p>
                    @endif
                </div>
            </div>

            <!-- Line Items Table -->
            <div class="overflow-x-auto rounded-lg border border-[var(--border)]">
                <table class="w-full text-left border-collapse">
                    <thead>
                        <tr class="bg-[var(--mint-100)] text-[10px] font-bold uppercase tracking-wider text-[var(--accent-dark)]">
                            <th class="py-3 px-4">{{ $isPurePartOrder ? 'Item' : 'Item / Service Title' }}</th>
                            <th class="py-3 px-4">Specification</th>
                            <th class="py-3 px-4 text-center">Qty</th>
                            <th class="py-3 px-4 text-right">Unit Price</th>
                            <th class="py-3 px-4 text-right">Line Total</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-[var(--border)]">
                        @forelse($invoice->lineItems as $item)
                            <tr>
                                <td class="py-3 px-4 font-bold">{{ $item->title }}</td>
                                <td class="py-3 px-4 text-[var(--muted-foreground)]">{{ $item->description ?? ($isPurePartOrder ? 'Verified spare part' : 'Verified workshop service') }}</td>
                                <td class="py-3 px-4 text-center font-semibold">{{ $item->quantity }}</td>
                                <td class="py-3 px-4 text-right">৳{{ number_format((float) $item->unit_price, 2) }}</td>
                                <td class="py-3 px-4 text-right font-bold">৳{{ number_format((float) $item->total_price, 2) }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td class="py-3 px-4 font-bold">{{ $req?->title ?? ($isPurePartOrder ? 'Spare Parts Order' : 'Verified Repair Service') }}</td>
                                <td class="py-3 px-4 text-[var(--muted-foreground)]">{{ $isPurePartOrder ? 'Quality-checked spare parts' : 'Workshop repair & quality inspection' }}</td>
                                <td class="py-3 px-4 text-center font-semibold">1</td>
                                <td class="py-3 px-4 text-right">৳{{ number_format((float) $invoice->subtotal_amount, 2) }}</td>
                                <td class="py-3 px-4 text-right font-bold">৳{{ number_format((float) $invoice->subtotal_amount, 2) }}</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            <!-- Totals & Governance Split -->
            @php
                $invSubtotal = (float) $invoice->subtotal_amount;
                $invCommission = (float) $invoice->commission_amount;
                $invDelivery = (float) $invoice->delivery_amount;
                $invDiscount = (float) $invoice->discount_amount;
                $invRatePct = $invSubtotal > 0 && $invCommission > 0
                    ? rtrim(rtrim(number_format(($invCommission / $invSubtotal) * 100, 2), '0'), '.')
                    : rtrim(rtrim(number_format(\App\Http\Controllers\ServicePackageController::resolveCommissionRatePct($shop), 2), '0'), '.');
            @endphp
            <div class="grid grid-cols-1 md:grid-cols-12 gap-5 items-start">
                <div class="md:col-span-7 rounded-lg border border-[var(--border)] bg-[var(--mint-100)]/50 p-4 space-y-2">
                    <p class="text-[10px] font-bold uppercase tracking-wider text-[var(--accent-dark)]">
                        <i class="fa-solid fa-scale-balanced mr-1"></i> {{ $isCashPayment ? 'Payment Terms & Warranty Summary' : 'Buyer Protection & Warranty Summary' }}
                    </p>
                    @if($isCashPayment)
                        <p class="text-[11px] text-[var(--muted-foreground)]">
                            <strong>Payment Mode: Cash ({{ $payCtx['cod_label'] ?? 'Cash on Delivery' }}) — No Escrow Hold.</strong>
                            {{ $payCtx['cod_subtitle'] ?? 'Settle cash directly upon handover.' }}
                        </p>
                    @else
                        <p class="text-[11px] text-[var(--muted-foreground)]">
                            <strong>Buyer Protection Summary:</strong> Payments are held safely by Meramot until verified completion or handover.
                        </p>
                    @endif
                    @if($issuedWarranties->isNotEmpty())
                        <div class="space-y-2">
                            @foreach($issuedWarranties as $iw)
                                <div class="rounded-xl bg-emerald-50 border border-emerald-200 p-3 text-[11px] text-emerald-950">
                                    <p class="font-bold">
                                        <i class="fa-solid fa-award mr-1 text-emerald-700"></i>
                                        {{ $iw->item_title }} ({{ $iw->duration_days }} Days)
                                    </p>
                                    <p class="mt-0.5">
                                        {{ $iw->isPlatformProtection() ? 'Platform Buyer Protection' : 'Vendor Warranty' }}
                                        • Ref: <span class="font-mono font-bold">WRT-{{ $iw->id }}</span>
                                        @if($iw->expires_at)
                                            • Valid until <strong>{{ $iw->expires_at->format('d M Y') }}</strong>
                                        @endif
                                    </p>
                                    @if(!empty($iw->terms))
                                        <p class="mt-0.5 text-emerald-900/80">{{ $iw->terms }}</p>
                                    @endif
                                </div>
                            @endforeach
                        </div>
                    @elseif($warranty)
                        <div class="rounded-xl bg-emerald-50 border border-emerald-200 p-3 text-[11px] text-emerald-950">
                            <p class="font-bold"><i class="fa-solid fa-award mr-1 text-emerald-700"></i> {{ $warranty->title }} ({{ $warranty->duration_days }} Days)</p>
                            <p class="mt-0.5">{{ $warranty->details }} • Valid until <strong>{{ optional($warranty->ends_at)->format('d M Y') }}</strong>.</p>
                        </div>
                    @else
                        <p class="text-[11px] text-[var(--muted-foreground)]">
                            <strong>Warranty Activation:</strong> Digital warranty certificate activates automatically upon {{ $isPurePartOrder ? 'handover verification' : 'workshop completion and handover verification' }}.
                        </p>
                    @endif
                </div>

                <div class="md:col-span-5 rounded-lg border border-[var(--border)] bg-[var(--card)] p-4 space-y-2">
                    @php
                        $invOrderSubtotal = round($invSubtotal + $invCommission + $invDelivery, 2);
                        $invBreakdown = [
                            'items_subtotal' => $invSubtotal,
                            'logistics_total' => $invDelivery,
                            'logistics_label' => $req ? $req->handoverSummaryLabel() : 'Logistics',
                            'pickup_method' => $req ? $req->resolvedPickupMethod() : 'IN_SHOP',
                            'return_method' => $req ? $req->resolvedReturnMethod() : 'IN_SHOP',
                            'pickup_fee' => $req?->pickup_fee ?? ($invDelivery > 0 ? round($invDelivery / 2, 2) : 0),
                            'return_fee' => $req?->return_fee ?? ($invDelivery > 0 ? round($invDelivery / 2, 2) : 0),
                            'platform_fee' => $invCommission,
                            'subtotal_amount' => $invOrderSubtotal,
                            'discount_amount' => $invDiscount,
                            'total_payable' => (float) $invoice->total_amount,
                            'order_source_type' => $isPurePartOrder
                                ? \App\Services\OrderPricingEngine::SOURCE_SPARE_PARTS
                                : ($req?->isSparePartWithInstallOrder()
                                    ? \App\Services\OrderPricingEngine::SOURCE_SPARE_PARTS_WITH_INSTALL
                                    : \App\Services\OrderPricingEngine::SOURCE_CUSTOM_REPAIR_BID),
                        ];
                    @endphp
                    @include('partials.order-price-breakdown', [
                        'breakdown' => $invBreakdown,
                        'voucherCode' => $req?->voucher_code ?? null,
                        'itemLabel' => $isPurePartOrder ? 'Spare Parts Price' : 'Services & Parts Price',
                        'compact' => true,
                    ])
                    @if(!$hidePayNow && $req)
                        <a href="{{ route('payment.checkout', $req->id) }}" class="mt-2 block w-full text-center rounded-md bg-[var(--accent-dark)] py-2.5 px-4 text-xs font-bold text-[var(--accent-foreground)] hover:opacity-90 transition print:hidden">
                            {{ $isCashPayment ? 'Pay Online Instead' : 'Pay Now Securely Online' }}
                        </a>
                    @endif
                </div>
            </div>
        </div>
    </div>
</div>
@endsection
