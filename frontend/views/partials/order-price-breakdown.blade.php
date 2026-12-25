@php
    $b = $breakdown ?? [];
    $itemsSubtotal = round((float) ($b['items_subtotal'] ?? 0), 2);
    $installationSubtotal = round((float) ($b['installation_subtotal'] ?? 0), 2);
    $partsOnlySubtotal = round((float) ($b['parts_only_subtotal'] ?? max(0.0, $itemsSubtotal - $installationSubtotal)), 2);
    $hasInstallation = !empty($b['has_installation']) || $installationSubtotal > 0 || !empty($b['has_pending_installation_quote']);
    $installQuoteStatus = $b['installation_quote_status'] ?? null;
    $quotedInstallSubtotal = round((float) ($b['quoted_installation_subtotal'] ?? 0), 2);
    $logisticsTotal = round((float) ($b['logistics_total'] ?? $b['delivery_fee'] ?? 0), 2);
    $logisticsLabel = (string) ($b['logistics_label'] ?? 'Logistics');
    $pickupMethod = strtoupper((string) ($b['pickup_method'] ?? 'IN_SHOP'));
    $returnMethod = strtoupper((string) ($b['return_method'] ?? 'IN_SHOP'));
    $pickupFee = round((float) ($b['pickup_fee'] ?? 0), 2);
    $returnFee = round((float) ($b['return_fee'] ?? 0), 2);
    $platformFee = round((float) ($b['platform_fee'] ?? $b['escrow_fee'] ?? 0), 2);
    $subtotalAmount = round((float) ($b['subtotal_amount'] ?? ($itemsSubtotal + $logisticsTotal + $platformFee)), 2);
    $discountAmount = round((float) ($b['discount_amount'] ?? 0), 2);
    $totalPayable = round((float) ($b['total_payable'] ?? max(0.0, $subtotalAmount - $discountAmount)), 2);
    $isRepair = ($b['order_source_type'] ?? '') !== \App\Services\OrderPricingEngine::SOURCE_SPARE_PARTS;
    $voucherCode = $voucherCode ?? null;
    $itemLabel = $itemLabel ?? ($isRepair ? 'Services & Parts Price' : 'Items Price');
    $compact = (bool) ($compact ?? false);
@endphp

<div class="{{ $compact ? 'space-y-1.5 text-xs' : 'space-y-2 text-xs' }}">
    @if($hasInstallation)
        <div class="flex justify-between gap-2 text-[var(--muted-foreground)]">
            <span>Parts Price</span>
            <span class="font-semibold text-[var(--foreground)] shrink-0 tabular-nums">৳{{ number_format($partsOnlySubtotal, 2) }}</span>
        </div>
        <div class="flex justify-between gap-2 text-[var(--muted-foreground)]">
            <span>Workshop Installation</span>
            @if($installQuoteStatus === 'REQUESTED')
                <span class="font-semibold text-amber-800 dark:text-amber-300 shrink-0">Quote requested</span>
            @elseif($installQuoteStatus === 'QUOTED')
                <span class="font-semibold text-amber-800 dark:text-amber-300 shrink-0 tabular-nums">Quoted: +৳{{ number_format($quotedInstallSubtotal, 2) }}</span>
            @elseif($installQuoteStatus === 'UNAVAILABLE')
                <span class="font-semibold text-rose-700 dark:text-rose-400 shrink-0">Unavailable</span>
            @else
                <span class="font-semibold text-[var(--foreground)] shrink-0 tabular-nums">+৳{{ number_format($installationSubtotal, 2) }}</span>
            @endif
        </div>
    @else
        <div class="flex justify-between gap-2 text-[var(--muted-foreground)]">
            <span>{{ $itemLabel }}</span>
            <span class="font-semibold text-[var(--foreground)] shrink-0 tabular-nums">৳{{ number_format($itemsSubtotal, 2) }}</span>
        </div>
    @endif

    @if($logisticsTotal > 0)
        <div class="flex justify-between gap-2 text-[var(--muted-foreground)]">
            <span>
                @if($pickupMethod === 'NONE')
                    Courier Delivery
                @elseif($pickupMethod === 'COURIER' && $returnMethod === 'COURIER')
                    Doorstep Pickup &amp; Return (৳{{ number_format($pickupFee, 0) }} + ৳{{ number_format($returnFee, 0) }})
                @else
                    {{ $logisticsLabel }}
                @endif
            </span>
            <span class="font-semibold text-[var(--foreground)] shrink-0 tabular-nums">৳{{ number_format($logisticsTotal, 2) }}</span>
        </div>
    @else
        <div class="flex justify-between gap-2 text-emerald-800 dark:text-emerald-300 font-semibold">
            <span>
                @if($pickupMethod === 'NONE')
                    Store Pickup
                @elseif($pickupMethod === 'IN_SHOP' && $returnMethod === 'IN_SHOP')
                    In-Shop Walk-In
                @else
                    {{ $logisticsLabel }}
                @endif
            </span>
            <span class="shrink-0 tabular-nums">৳0.00</span>
        </div>
    @endif

    @if($installQuoteStatus === 'QUOTED')
        <p class="text-[11px] text-amber-800 dark:text-amber-300 leading-snug">
            Quoted install fee applies only if you approve it above.
        </p>
    @endif

    <div class="flex justify-between gap-2 text-[var(--muted-foreground)]">
        <span>Service &amp; Buyer Protection Fee</span>
        <span class="font-semibold text-[var(--foreground)] shrink-0 tabular-nums">৳{{ number_format($platformFee, 2) }}</span>
    </div>

    <div class="border-t border-[var(--border)]/70 pt-1.5 flex justify-between gap-2 text-[var(--foreground)] font-semibold">
        <span>Sub Total</span>
        <span class="shrink-0 tabular-nums">৳{{ number_format($subtotalAmount, 2) }}</span>
    </div>

    @if($discountAmount > 0)
        <div class="flex justify-between gap-2 text-emerald-800 dark:text-emerald-300 font-bold">
            <span>Voucher Discount {{ !empty($voucherCode) ? '(' . $voucherCode . ')' : '' }}</span>
            <span class="shrink-0 tabular-nums">-৳{{ number_format($discountAmount, 2) }}</span>
        </div>
    @endif

    <div class="border-t border-[var(--border)] pt-2 flex justify-between gap-2 text-sm sm:text-base font-bold text-[var(--foreground)]">
        <span>Total Payable</span>
        <span class="text-[var(--accent-dark)] shrink-0 tabular-nums">৳{{ number_format($totalPayable, 2) }}</span>
    </div>
</div>
