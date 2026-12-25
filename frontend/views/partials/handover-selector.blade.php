@php
    $isRepairMode = !empty($isRepairCart);
    $allowCourier = (bool) ($canCourierPickup ?? true);
    $allowInShop = (bool) ($canInShopRepair ?? true);
    $allowStorePickup = (bool) ($canInShopStorePickup ?? false);
    $regLeg = (float) ($regularLegFee ?? 40);
    $expLeg = (float) ($expressLegFee ?? 75);
    $regSpFee = (float) ($regularReturnFee ?? $regularDeliveryFee ?? 80);
    $expSpFee = (float) ($expressReturnFee ?? $expressDeliveryFee ?? 150);
    $distanceLabel = $deliveryQuote['distance_formatted'] ?? null;
    $etaLabel = $deliveryQuote['eta_label'] ?? 'Same day';
@endphp

<input type="hidden" name="fulfillment_mode" :value="isCourierMode ? 'COURIER_PICKUP' : 'IN_SHOP'">

@if($isRepairMode)
    <div class="space-y-4">
        <!-- Leg 1: Customer -> Vendor -->
        <div>
            <label class="block font-bold text-[var(--foreground)] mb-2">Device Drop-Off *</label>
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <label
                    class="rounded-[18px] border-2 p-3.5 transition-all flex items-start justify-between gap-2.5 {{ !$allowInShop ? 'opacity-55 cursor-not-allowed bg-slate-50/70 dark:bg-[var(--mint-100)]/40 border-[var(--border)]' : 'cursor-pointer hover:border-[var(--tile-border-hover)]' }}"
                    :class="pickupMethod === 'IN_SHOP' ? 'border-[#14532d] dark:border-[#39ff7a] bg-[var(--mint-100)] shadow-sm' : 'border-[var(--tile-border-idle)] dark:border-[var(--border)] bg-[var(--card)]'"
                >
                    <div class="flex items-start gap-2.5 min-w-0">
                        <input
                            type="radio"
                            name="pickup_method"
                            value="IN_SHOP"
                            x-model="pickupMethod"
                            {{ !$allowInShop ? 'disabled' : '' }}
                            class="mt-0.5 accent-[#244229] dark:accent-[#b5e4a8]"
                        >
                        <div class="min-w-0">
                            <span class="font-bold text-[var(--foreground)] block">Drop off at shop</span>
                            <span class="text-[11px] text-[var(--muted-foreground)] block leading-snug">
                                {{ $allowInShop ? 'Bring device directly to workshop' : 'Unavailable for courier-only shop' }}
                            </span>
                        </div>
                    </div>
                    <span class="font-bold text-xs {{ $allowInShop ? 'text-emerald-700 dark:text-emerald-400' : 'text-[var(--muted-foreground)]' }} shrink-0 tabular-nums">
                        {{ $allowInShop ? '৳0' : 'N/A' }}
                    </span>
                </label>

                <label
                    class="rounded-[18px] border-2 p-3.5 transition-all flex items-start justify-between gap-2.5 {{ !$allowCourier ? 'opacity-55 cursor-not-allowed bg-slate-50/70 dark:bg-[var(--mint-100)]/40 border-[var(--border)]' : 'cursor-pointer hover:border-[var(--tile-border-hover)]' }}"
                    :class="pickupMethod === 'COURIER' ? 'border-[#14532d] dark:border-[#39ff7a] bg-[var(--mint-100)] shadow-sm' : 'border-[var(--tile-border-idle)] dark:border-[var(--border)] bg-[var(--card)]'"
                >
                    <div class="flex items-start gap-2.5 min-w-0">
                        <input
                            type="radio"
                            name="pickup_method"
                            value="COURIER"
                            x-model="pickupMethod"
                            {{ !$allowCourier ? 'disabled' : '' }}
                            class="mt-0.5 accent-[#244229] dark:accent-[#b5e4a8]"
                        >
                        <div class="min-w-0">
                            <span class="font-bold text-[var(--foreground)] block">Courier pickup</span>
                            <span class="text-[11px] text-[var(--muted-foreground)] block leading-snug">
                                {{ $allowCourier ? 'Rider collects device from your address' : 'Unavailable for in-shop only workshop' }}
                            </span>
                        </div>
                    </div>
                    <span class="font-bold text-xs text-[var(--accent-dark)] shrink-0 tabular-nums">
                        @if($allowCourier)
                            +৳<span x-text="activeLegFee">{{ number_format($regLeg, 0) }}</span>
                        @else
                            N/A
                        @endif
                    </span>
                </label>
            </div>
        </div>

        <!-- Leg 2: Vendor -> Customer -->
        <div>
            <label class="block font-bold text-[var(--foreground)] mb-2">Device Return *</label>
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <label
                    class="rounded-[18px] border-2 p-3.5 transition-all flex items-start justify-between gap-2.5 {{ !$allowInShop ? 'opacity-55 cursor-not-allowed bg-slate-50/70 dark:bg-[var(--mint-100)]/40 border-[var(--border)]' : 'cursor-pointer hover:border-[var(--tile-border-hover)]' }}"
                    :class="returnMethod === 'IN_SHOP' ? 'border-[#14532d] dark:border-[#39ff7a] bg-[var(--mint-100)] shadow-sm' : 'border-[var(--tile-border-idle)] dark:border-[var(--border)] bg-[var(--card)]'"
                >
                    <div class="flex items-start gap-2.5 min-w-0">
                        <input
                            type="radio"
                            name="return_method"
                            value="IN_SHOP"
                            x-model="returnMethod"
                            {{ !$allowInShop ? 'disabled' : '' }}
                            class="mt-0.5 accent-[#244229] dark:accent-[#b5e4a8]"
                        >
                        <div class="min-w-0">
                            <span class="font-bold text-[var(--foreground)] block">Pick up at shop</span>
                            <span class="text-[11px] text-[var(--muted-foreground)] block leading-snug">
                                {{ $allowInShop ? 'Collect repaired device at counter' : 'Unavailable for courier-only shop' }}
                            </span>
                        </div>
                    </div>
                    <span class="font-bold text-xs {{ $allowInShop ? 'text-emerald-700 dark:text-emerald-400' : 'text-[var(--muted-foreground)]' }} shrink-0 tabular-nums">
                        {{ $allowInShop ? '৳0' : 'N/A' }}
                    </span>
                </label>

                <label
                    class="rounded-[18px] border-2 p-3.5 transition-all flex items-start justify-between gap-2.5 {{ !$allowCourier ? 'opacity-55 cursor-not-allowed bg-slate-50/70 dark:bg-[var(--mint-100)]/40 border-[var(--border)]' : 'cursor-pointer hover:border-[var(--tile-border-hover)]' }}"
                    :class="returnMethod === 'COURIER' ? 'border-[#14532d] dark:border-[#39ff7a] bg-[var(--mint-100)] shadow-sm' : 'border-[var(--tile-border-idle)] dark:border-[var(--border)] bg-[var(--card)]'"
                >
                    <div class="flex items-start gap-2.5 min-w-0">
                        <input
                            type="radio"
                            name="return_method"
                            value="COURIER"
                            x-model="returnMethod"
                            {{ !$allowCourier ? 'disabled' : '' }}
                            class="mt-0.5 accent-[#244229] dark:accent-[#b5e4a8]"
                        >
                        <div class="min-w-0">
                            <span class="font-bold text-[var(--foreground)] block">Courier delivery</span>
                            <span class="text-[11px] text-[var(--muted-foreground)] block leading-snug">
                                {{ $allowCourier ? 'Rider delivers device back to you' : 'Unavailable for in-shop only workshop' }}
                            </span>
                        </div>
                    </div>
                    <span class="font-bold text-xs text-[var(--accent-dark)] shrink-0 tabular-nums">
                        @if($allowCourier)
                            +৳<span x-text="activeLegFee">{{ number_format($regLeg, 0) }}</span>
                        @else
                            N/A
                        @endif
                    </span>
                </label>
            </div>
        </div>
    </div>
@else
    <input type="hidden" name="pickup_method" value="NONE">
    <div>
        <label class="block font-bold text-[var(--foreground)] mb-2">Delivery Method *</label>
        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
            <label
                class="cursor-pointer rounded-[18px] border-2 p-3.5 transition-all hover:border-[var(--tile-border-hover)] flex items-start justify-between gap-2.5"
                :class="returnMethod === 'COURIER' ? 'border-[#14532d] dark:border-[#39ff7a] bg-[var(--mint-100)] shadow-sm' : 'border-[var(--tile-border-idle)] dark:border-[var(--border)] bg-[var(--card)]'"
            >
                <div class="flex items-start gap-2.5 min-w-0">
                    <input
                        type="radio"
                        name="return_method"
                        value="COURIER"
                        x-model="returnMethod"
                        class="mt-0.5 accent-[#244229] dark:accent-[#b5e4a8]"
                    >
                    <div class="min-w-0">
                        <span class="font-bold text-[var(--foreground)] block">Courier delivery</span>
                        <span class="text-[11px] text-[var(--muted-foreground)] block leading-snug">
                            {{ $distanceLabel ? "{$distanceLabel} • {$etaLabel}" : $etaLabel }}
                        </span>
                    </div>
                </div>
                <span class="font-bold text-xs text-[var(--accent-dark)] shrink-0 tabular-nums">
                    ৳{{ number_format($regSpFee, 0) }}+
                </span>
            </label>

            <label
                class="rounded-[18px] border-2 p-3.5 transition-all flex items-start justify-between gap-2.5 {{ !$allowStorePickup ? 'opacity-55 cursor-not-allowed bg-slate-50/70 dark:bg-[var(--mint-100)]/40 border-[var(--border)]' : 'cursor-pointer hover:border-[var(--tile-border-hover)]' }}"
                :class="returnMethod === 'IN_SHOP' ? 'border-[#14532d] dark:border-[#39ff7a] bg-[var(--mint-100)] shadow-sm' : 'border-[var(--tile-border-idle)] dark:border-[var(--border)] bg-[var(--card)]'"
            >
                <div class="flex items-start gap-2.5 min-w-0">
                    <input
                        type="radio"
                        name="return_method"
                        value="IN_SHOP"
                        x-model="returnMethod"
                        {{ !$allowStorePickup ? 'disabled' : '' }}
                        class="mt-0.5 accent-[#244229] dark:accent-[#b5e4a8]"
                    >
                    <div class="min-w-0">
                        <span class="font-bold text-[var(--foreground)] block">Pick up at store</span>
                        <span class="text-[11px] text-[var(--muted-foreground)] block leading-snug">
                            {{ $allowStorePickup ? 'Collect parts from store counter' : 'Courier delivery only' }}
                        </span>
                    </div>
                </div>
                <span class="font-bold text-xs {{ $allowStorePickup ? 'text-emerald-700 dark:text-emerald-400' : 'text-[var(--muted-foreground)]' }} shrink-0 tabular-nums">
                    {{ $allowStorePickup ? '৳0' : 'N/A' }}
                </span>
            </label>
        </div>
    </div>
@endif
