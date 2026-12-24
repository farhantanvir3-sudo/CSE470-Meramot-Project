<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const VALID_ARCHETYPES = [
        'SPARE_PART_RETAIL',
        'SPARE_PART_WITH_INSTALL',
        'DIRECT_SERVICE_PACKAGE',
        'CUSTOM_REPAIR_BID',
    ];

    private const VALID_PAYMENT_METHODS = [
        'BKASH',
        'NAGAD',
        'CARD',
        'CASH',
        'SSLCOMMERZ',
    ];

    public function up(): void
    {
        DB::transaction(function () {
            if (!Schema::hasTable('repair_requests')) {
                return;
            }

            $now = now();
            $hasRepairJobs = Schema::hasTable('repair_jobs') && Schema::hasColumn('repair_jobs', 'final_quote_items');
            $hasShops = Schema::hasTable('repair_shops');
            $hasSparePartListings = Schema::hasTable('spare_part_listings') && Schema::hasColumn('spare_part_listings', 'brand');
            $hasOrders = Schema::hasTable('orders');
            $hasOrderArchetypeCol = $hasOrders && Schema::hasColumn('orders', 'order_archetype');
            $hasOrderPaymentCol = $hasOrders && Schema::hasColumn('orders', 'payment_method');
            $hasOrderPickupCol = $hasOrders && Schema::hasColumn('orders', 'pickup_method');
            $hasOrderPickupFeeCol = $hasOrders && Schema::hasColumn('orders', 'pickup_fee');
            $hasOrderFulfillmentCol = $hasOrders && Schema::hasColumn('orders', 'fulfillment_mode');
            $hasPayments = Schema::hasTable('payment_transactions');
            $hasInvoices = Schema::hasTable('invoices');
            $hasDeliveries = Schema::hasTable('delivery_jobs');

            $hasReqArchetypeCol = Schema::hasColumn('repair_requests', 'order_archetype');
            $hasReqPaymentCol = Schema::hasColumn('repair_requests', 'payment_method');
            $hasReqCommissionCol = Schema::hasColumn('repair_requests', 'commission_amount');
            $hasReqCheckupCol = Schema::hasColumn('repair_requests', 'checkup_fee');
            $hasReqPickupMethodCol = Schema::hasColumn('repair_requests', 'pickup_method');
            $hasReqReturnMethodCol = Schema::hasColumn('repair_requests', 'return_method');
            $hasReqPickupFeeCol = Schema::hasColumn('repair_requests', 'pickup_fee');
            $hasReqPreferredPickupCol = Schema::hasColumn('repair_requests', 'preferred_pickup');

            DB::table('repair_requests')
                ->orderBy('id')
                ->chunkById(100, function ($requests) use (
                    $now,
                    $hasRepairJobs,
                    $hasShops,
                    $hasSparePartListings,
                    $hasOrders,
                    $hasOrderArchetypeCol,
                    $hasOrderPaymentCol,
                    $hasOrderPickupCol,
                    $hasOrderPickupFeeCol,
                    $hasOrderFulfillmentCol,
                    $hasPayments,
                    $hasInvoices,
                    $hasDeliveries,
                    $hasReqArchetypeCol,
                    $hasReqPaymentCol,
                    $hasReqCommissionCol,
                    $hasReqCheckupCol,
                    $hasReqPickupMethodCol,
                    $hasReqReturnMethodCol,
                    $hasReqPickupFeeCol,
                    $hasReqPreferredPickupCol
                ) {
                    $ids = $requests->pluck('id')->all();

                    $repairJobsByReq = $hasRepairJobs
                        ? DB::table('repair_jobs')->whereIn('repair_request_id', $ids)->get()->keyBy('repair_request_id')
                        : collect();

                    $shopIds = $requests->pluck('requested_shop_id')
                        ->merge($repairJobsByReq->pluck('shop_id'))
                        ->filter()
                        ->unique()
                        ->values()
                        ->all();

                    $shopsById = ($hasShops && !empty($shopIds))
                        ? DB::table('repair_shops')->whereIn('id', $shopIds)->get()->keyBy('id')
                        : collect();

                    $sparePartIds = [];
                    foreach ($repairJobsByReq as $rj) {
                        foreach ($this->decodeQuoteItems($rj->final_quote_items ?? null) as $item) {
                            if (is_array($item) && !empty($item['spare_part_id'])) {
                                $sparePartIds[] = (int) $item['spare_part_id'];
                            }
                        }
                    }
                    $sparePartIds = array_values(array_unique(array_filter($sparePartIds)));
                    $sparePartsById = ($hasSparePartListings && !empty($sparePartIds))
                        ? DB::table('spare_part_listings')->whereIn('id', $sparePartIds)->get()->keyBy('id')
                        : collect();

                    $ordersByReq = $hasOrders
                        ? DB::table('orders')->whereIn('repair_request_id', $ids)->get()->keyBy('repair_request_id')
                        : collect();

                    $paymentsByReq = $hasPayments
                        ? DB::table('payment_transactions')->whereIn('repair_request_id', $ids)->orderByDesc('id')->get()->groupBy('repair_request_id')
                        : collect();

                    $invoicesByReq = $hasInvoices
                        ? DB::table('invoices')->whereIn('repair_request_id', $ids)->orderByDesc('id')->get()->groupBy('repair_request_id')
                        : collect();

                    $deliveriesByReq = $hasDeliveries
                        ? DB::table('delivery_jobs')->whereIn('repair_request_id', $ids)->get()->groupBy('repair_request_id')
                        : collect();

                    foreach ($requests as $req) {
                        $repairJob = $repairJobsByReq->get($req->id);
                        $quoteItems = $this->decodeQuoteItems($repairJob->final_quote_items ?? null);
                        $storedArchetype = $hasReqArchetypeCol
                            ? strtoupper(trim((string) ($req->order_archetype ?? '')))
                            : '';
                        $archetype = in_array($storedArchetype, self::VALID_ARCHETYPES, true)
                            ? $storedArchetype
                            : $this->deriveArchetype($req->source ?? null, $quoteItems);

                        $shopId = $repairJob->shop_id ?? $req->requested_shop_id ?? null;
                        $shop = $shopId ? $shopsById->get($shopId) : null;
                        $payments = $paymentsByReq->get($req->id, collect());
                        $invoices = $invoicesByReq->get($req->id, collect());
                        $deliveries = $deliveriesByReq->get($req->id, collect());

                        $reqStatusUpper = strtoupper(trim((string) ($req->status ?? '')));
                        $isTerminalCancelled = in_array($reqStatusUpper, ['CANCELLED', 'REJECTED'], true);

                        // Track mutated payment statuses in memory so downstream resolution sees clean state
                        $txnStatusOverrides = [];

                        // 1. Mark unpaid REFUNDED (paid_at IS NULL) and leftover PENDING txns on CANCELLED/REJECTED orders -> FAILED
                        if ($hasPayments && $isTerminalCancelled && $payments->isNotEmpty()) {
                            $hasAnyPaidTxn = $payments->contains(
                                fn ($p) => strtoupper(trim((string) ($p->status ?? ''))) === 'PAID'
                            );

                            foreach ($payments as $p) {
                                $pStatus = strtoupper(trim((string) ($p->status ?? '')));
                                if ($p->paid_at === null && in_array($pStatus, ['REFUNDED', 'PENDING'], true)) {
                                    $voidReason = $pStatus === 'REFUNDED'
                                        ? 'Voided on order cancellation before payment'
                                        : 'Voided on order cancellation/rejection before payment';
                                    DB::table('payment_transactions')
                                        ->where('id', $p->id)
                                        ->update([
                                            'status' => 'FAILED',
                                            'gateway_response' => $this->mergeGatewayResponse($p->gateway_response ?? null, [
                                                'void_reason' => $voidReason,
                                                'voided_at' => $now->toIso8601String(),
                                            ]),
                                            'updated_at' => $now,
                                        ]);
                                    $txnStatusOverrides[$p->id] = 'FAILED';
                                }
                            }

                            if ($hasInvoices && !$hasAnyPaidTxn && $invoices->isNotEmpty()) {
                                $unpaidInvoiceIds = $invoices
                                    ->filter(fn ($inv) => in_array(strtoupper(trim((string) ($inv->status ?? ''))), ['DRAFT', 'ISSUED'], true))
                                    ->pluck('id')
                                    ->all();

                                if (!empty($unpaidInvoiceIds)) {
                                    DB::table('invoices')
                                        ->whereIn('id', $unpaidInvoiceIds)
                                        ->update([
                                            'status' => 'VOID',
                                            'updated_at' => $now,
                                        ]);
                                }
                            }
                        }

                        // 2. Deduplicate stacked PENDING payment_transactions per repair_request_id
                        if ($hasPayments && $payments->isNotEmpty()) {
                            $paidTxns = $payments->filter(
                                fn ($p) => ($txnStatusOverrides[$p->id] ?? strtoupper(trim((string) ($p->status ?? '')))) === 'PAID'
                            );
                            $primaryPaidTxn = $paidTxns
                                ->sortByDesc(fn ($p) => sprintf('%s-%010d', (string) ($p->paid_at ?? ''), (int) $p->id))
                                ->first();

                            $remainingPending = $payments
                                ->filter(fn ($p) => ($txnStatusOverrides[$p->id] ?? strtoupper(trim((string) ($p->status ?? '')))) === 'PENDING')
                                ->sortByDesc(fn ($p) => (int) $p->id)
                                ->values();

                            if ($primaryPaidTxn && $remainingPending->isNotEmpty()) {
                                $paidIsOnline = strtoupper(trim((string) ($primaryPaidTxn->payment_method ?? ''))) !== 'CASH';
                                $voidReason = $paidIsOnline
                                    ? 'Superseded by completed online payment'
                                    : 'Superseded by completed payment';

                                foreach ($remainingPending as $stalePending) {
                                    DB::table('payment_transactions')
                                        ->where('id', $stalePending->id)
                                        ->update([
                                            'status' => 'FAILED',
                                            'gateway_response' => $this->mergeGatewayResponse($stalePending->gateway_response ?? null, [
                                                'void_reason' => $voidReason,
                                                'superseded_by_payment_id' => (int) $primaryPaidTxn->id,
                                                'superseded_at' => $now->toIso8601String(),
                                            ]),
                                            'updated_at' => $now,
                                        ]);
                                    $txnStatusOverrides[$stalePending->id] = 'FAILED';
                                }
                            } elseif ($remainingPending->count() > 1) {
                                $keepPending = $remainingPending->first();
                                foreach ($remainingPending->slice(1) as $olderPending) {
                                    DB::table('payment_transactions')
                                        ->where('id', $olderPending->id)
                                        ->update([
                                            'status' => 'FAILED',
                                            'gateway_response' => $this->mergeGatewayResponse($olderPending->gateway_response ?? null, [
                                                'void_reason' => 'Superseded by newer payment attempt',
                                                'superseded_by_payment_id' => (int) $keepPending->id,
                                                'superseded_at' => $now->toIso8601String(),
                                            ]),
                                            'updated_at' => $now,
                                        ]);
                                    $txnStatusOverrides[$olderPending->id] = 'FAILED';
                                }
                            }
                        }

                        // 3. Resolve payment_method across PAID -> non-failed -> latest any -> description regex
                        $paidTxn = $payments
                            ->filter(fn ($p) => ($txnStatusOverrides[$p->id] ?? strtoupper(trim((string) ($p->status ?? '')))) === 'PAID')
                            ->sortByDesc(fn ($p) => sprintf('%s-%010d', (string) ($p->paid_at ?? ''), (int) $p->id))
                            ->first();

                        $nonFailedTxn = $payments
                            ->filter(function ($p) use ($txnStatusOverrides) {
                                $st = $txnStatusOverrides[$p->id] ?? strtoupper(trim((string) ($p->status ?? '')));
                                return in_array($st, ['AUTHORIZED', 'PENDING', 'PARTIALLY_REFUNDED', 'REFUNDED'], true);
                            })
                            ->sortByDesc(fn ($p) => (int) $p->id)
                            ->first();

                        $latestAnyTxn = $payments->sortByDesc(fn ($p) => (int) $p->id)->first();

                        $resolvedMethod = null;
                        foreach ([$paidTxn, $nonFailedTxn, $latestAnyTxn] as $candidateTxn) {
                            if ($candidateTxn && !empty($candidateTxn->payment_method)) {
                                $cand = strtoupper(trim((string) $candidateTxn->payment_method));
                                if (in_array($cand, self::VALID_PAYMENT_METHODS, true)) {
                                    $resolvedMethod = $cand;
                                    break;
                                }
                            }
                        }

                        $description = $req->description ?? null;
                        if ($resolvedMethod === null && is_string($description) && preg_match('/Payment:\s*(BKASH|NAGAD|CARD|CASH|SSLCOMMERZ)\b/i', $description, $m)) {
                            $resolvedMethod = strtoupper($m[1]);
                        }

                        $reqUpdates = [];
                        if ($hasReqArchetypeCol && strtoupper(trim((string) ($req->order_archetype ?? ''))) !== $archetype) {
                            $reqUpdates['order_archetype'] = $archetype;
                        }

                        $currentReqMethod = $hasReqPaymentCol ? strtoupper(trim((string) ($req->payment_method ?? ''))) : '';
                        if ($paidTxn && $resolvedMethod !== null) {
                            if ($hasReqPaymentCol && $currentReqMethod !== $resolvedMethod) {
                                $reqUpdates['payment_method'] = $resolvedMethod;
                            }
                            if (is_string($description) && preg_match('/Payment:\s*(BKASH|NAGAD|CARD|CASH|SSLCOMMERZ)\b/i', $description, $m)) {
                                if (strtoupper($m[1]) !== $resolvedMethod) {
                                    $newDescription = preg_replace(
                                        '/Payment:\s*(BKASH|NAGAD|CARD|CASH|SSLCOMMERZ)\b/i',
                                        'Payment: ' . $resolvedMethod,
                                        $description
                                    );
                                    if (is_string($newDescription) && $newDescription !== $description) {
                                        $description = $newDescription;
                                        $reqUpdates['description'] = $description;
                                    }
                                }
                            }
                        } elseif ($hasReqPaymentCol && $currentReqMethod === '' && $resolvedMethod !== null) {
                            $reqUpdates['payment_method'] = $resolvedMethod;
                        }

                        // 4. Backfill commission_amount = checkup_fee where NULL and checkup_fee > 0
                        if ($hasReqCommissionCol && $hasReqCheckupCol && $req->commission_amount === null && (float) ($req->checkup_fee ?? 0) > 0) {
                            $reqUpdates['commission_amount'] = round((float) $req->checkup_fee, 2);
                        }

                        // 5. Normalize SPARE_PART_RETAIL copy & metadata
                        $hasToShopDelivery = $deliveries->contains(fn ($d) => strtoupper(trim((string) ($d->direction ?? ''))) === 'TO_SHOP');
                        $pickupMethod = $this->resolvePickupMethod($req);
                        $returnMethod = $this->resolveReturnMethod($req);

                        if ($archetype === 'SPARE_PART_RETAIL') {
                            $isStorePickup = $returnMethod === 'IN_SHOP';
                            $handoverLabel = $isStorePickup ? 'Store Pickup' : 'Courier Delivery';

                            if (trim((string) ($req->model_name ?? '')) !== 'Spare Parts Order') {
                                $reqUpdates['model_name'] = 'Spare Parts Order';
                            }
                            if (trim((string) ($req->issue_category ?? '')) !== 'Spare Parts Order') {
                                $reqUpdates['issue_category'] = 'Spare Parts Order';
                            }

                            $targetServiceType = $isStorePickup ? 'store_pickup' : 'courier_delivery';
                            $currentServiceType = trim((string) ($req->preferred_service_type ?? ''));
                            if ($currentServiceType === '' || $currentServiceType === 'pickup_dropoff' || $currentServiceType === 'walk_in' || $currentServiceType !== $targetServiceType) {
                                $reqUpdates['preferred_service_type'] = $targetServiceType;
                            }

                            $currentBrand = trim((string) ($req->brand ?? ''));
                            $shopName = trim((string) ($shop->name ?? ''));
                            if ($currentBrand === '' || ($shopName !== '' && strcasecmp($currentBrand, $shopName) === 0)) {
                                $listingBrand = null;
                                foreach ($quoteItems as $qi) {
                                    if (!is_array($qi)) {
                                        continue;
                                    }
                                    $candBrand = trim((string) ($qi['brand'] ?? ''));
                                    if ($candBrand === '' && !empty($qi['spare_part_id'])) {
                                        $spRow = $sparePartsById->get((int) $qi['spare_part_id']);
                                        $candBrand = trim((string) ($spRow->brand ?? ''));
                                    }
                                    if ($candBrand !== '' && ($shopName === '' || strcasecmp($candBrand, $shopName) !== 0)) {
                                        $listingBrand = $candBrand;
                                        break;
                                    }
                                }
                                $reqUpdates['brand'] = $listingBrand ?: 'Spare Parts';
                            }

                            if (is_string($description) && trim($description) !== '') {
                                $cleanDesc = $this->normalizeSparePartDescription($description, $handoverLabel);
                                if ($cleanDesc !== $description) {
                                    $reqUpdates['description'] = $cleanDesc;
                                }
                            }

                            $problem = $req->problem ?? null;
                            if (is_string($problem) && trim($problem) !== '') {
                                $cleanProblem = $this->normalizeSparePartProblem($problem);
                                if ($cleanProblem !== $problem) {
                                    $reqUpdates['problem'] = $cleanProblem;
                                }
                            }

                            if (!$hasToShopDelivery) {
                                $pickupMethod = 'NONE';
                                if ($hasReqPickupMethodCol && strtoupper(trim((string) ($req->pickup_method ?? ''))) !== 'NONE') {
                                    $reqUpdates['pickup_method'] = 'NONE';
                                }
                                if ($hasReqPickupFeeCol && (float) ($req->pickup_fee ?? 0) != 0.0) {
                                    $reqUpdates['pickup_fee'] = 0.00;
                                }
                                if ($hasReqPreferredPickupCol && (bool) ($req->preferred_pickup ?? false)) {
                                    $reqUpdates['preferred_pickup'] = false;
                                }
                            }
                        }

                        if (!empty($reqUpdates)) {
                            $reqUpdates['updated_at'] = $now;
                            DB::table('repair_requests')
                                ->where('id', $req->id)
                                ->update($reqUpdates);
                        }

                        // 6. Keep linked `orders` row synchronized
                        $order = $ordersByReq->get($req->id);
                        if ($order && $hasOrders) {
                            $orderUpdates = [];
                            $targetOrderMethod = $reqUpdates['payment_method'] ?? ($currentReqMethod !== '' ? $currentReqMethod : $resolvedMethod);

                            if ($hasOrderArchetypeCol && strtoupper(trim((string) ($order->order_archetype ?? ''))) !== $archetype) {
                                $orderUpdates['order_archetype'] = $archetype;
                            }

                            if ($hasOrderPaymentCol && $targetOrderMethod !== null) {
                                $currentOrderMethod = strtoupper(trim((string) ($order->payment_method ?? '')));
                                if ($paidTxn ? ($currentOrderMethod !== $targetOrderMethod) : ($currentOrderMethod === '')) {
                                    $orderUpdates['payment_method'] = $targetOrderMethod;
                                }
                            }

                            if ($archetype === 'SPARE_PART_RETAIL') {
                                $expectedFulfillment = $returnMethod === 'COURIER' ? 'COURIER_DELIVERY' : 'STORE_PICKUP';
                                if ($hasOrderFulfillmentCol && strtoupper(trim((string) ($order->fulfillment_mode ?? ''))) !== $expectedFulfillment) {
                                    $orderUpdates['fulfillment_mode'] = $expectedFulfillment;
                                }
                                if (!$hasToShopDelivery && $hasOrderPickupCol && strtoupper(trim((string) ($order->pickup_method ?? ''))) !== 'NONE') {
                                    $orderUpdates['pickup_method'] = 'NONE';
                                }
                                if (!$hasToShopDelivery && $hasOrderPickupFeeCol && (float) ($order->pickup_fee ?? 0) != 0.0) {
                                    $orderUpdates['pickup_fee'] = 0.00;
                                }
                            }

                            if (!empty($orderUpdates)) {
                                $orderUpdates['updated_at'] = $now;
                                DB::table('orders')
                                    ->where('id', $order->id)
                                    ->update($orderUpdates);
                            }
                        }
                    }
                });
        });
    }

    public function down(): void
    {
        // Intentional no-op: historical data remediation must not re-corrupt clean rows.
    }

    private function decodeQuoteItems($raw): array
    {
        if (is_array($raw)) {
            return $raw;
        }
        if (is_string($raw) && trim($raw) !== '') {
            $decoded = json_decode($raw, true);
            return is_array($decoded) ? $decoded : [];
        }
        return [];
    }

    private function deriveArchetype(?string $source, array $quoteItems): string
    {
        if (strtoupper(trim((string) $source)) !== 'DIRECT_SERVICE') {
            return 'CUSTOM_REPAIR_BID';
        }

        if (empty($quoteItems)) {
            return 'DIRECT_SERVICE_PACKAGE';
        }

        $hasSpare = false;
        $hasInstall = false;
        $hasShopService = false;
        $allSpare = true;
        $installActiveStatuses = ['REQUESTED', 'QUOTED', 'ACCEPTED', 'FIXED'];

        foreach ($quoteItems as $item) {
            if (!is_array($item)) {
                $allSpare = false;
                continue;
            }
            $itemSrc = strtoupper((string) ($item['source'] ?? ''));
            $isSpare = $itemSrc === 'SPARE_PART' || !empty($item['spare_part_id']);

            if ($isSpare) {
                $hasSpare = true;
                $installStatus = strtoupper(trim((string) ($item['installation_quote_status'] ?? '')));
                if (!empty($item['include_installation']) || in_array($installStatus, $installActiveStatuses, true)) {
                    $hasInstall = true;
                }
            } else {
                $allSpare = false;
                if ($itemSrc === 'SHOP_SERVICE') {
                    $hasShopService = true;
                }
            }
        }

        if ($hasSpare && ($hasInstall || $hasShopService)) {
            return 'SPARE_PART_WITH_INSTALL';
        }
        if ($hasSpare && $allSpare) {
            return 'SPARE_PART_RETAIL';
        }

        return 'DIRECT_SERVICE_PACKAGE';
    }

    private function resolvePickupMethod(object $req): string
    {
        $m = strtoupper(trim((string) ($req->pickup_method ?? '')));
        if (in_array($m, ['NONE', 'IN_SHOP', 'COURIER'], true)) {
            return $m;
        }
        if (($req->preferred_service_type ?? null) === 'pickup_dropoff' || ($req->preferred_service_type ?? null) === 'courier_delivery') {
            return 'COURIER';
        }
        if (in_array($req->preferred_service_type ?? null, ['walk_in', 'store_pickup', 'technician_home_visit'], true)) {
            return 'IN_SHOP';
        }

        return ((bool) ($req->preferred_pickup ?? true)) ? 'COURIER' : 'IN_SHOP';
    }

    private function resolveReturnMethod(object $req): string
    {
        $m = strtoupper(trim((string) ($req->return_method ?? '')));
        if (in_array($m, ['IN_SHOP', 'COURIER'], true)) {
            return $m;
        }
        if (($req->preferred_service_type ?? null) === 'pickup_dropoff' || ($req->preferred_service_type ?? null) === 'courier_delivery') {
            return 'COURIER';
        }
        if (in_array($req->preferred_service_type ?? null, ['walk_in', 'store_pickup', 'technician_home_visit'], true)) {
            return 'IN_SHOP';
        }

        return ((bool) ($req->preferred_pickup ?? true)) ? 'COURIER' : 'IN_SHOP';
    }

    private function mergeGatewayResponse(?string $raw, array $extra): string
    {
        $decoded = [];
        if (is_string($raw) && trim($raw) !== '') {
            $try = json_decode($raw, true);
            $decoded = is_array($try) ? $try : ['raw_gateway_response' => $raw];
        }

        return (string) json_encode(array_merge($decoded, $extra), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private function normalizeSparePartDescription(string $description, string $handoverLabel): string
    {
        $updated = preg_replace('/Direct\s+Service\s+Booking\s*\(/i', 'Spare Parts Order (', $description);
        $updated = preg_replace('/Direct\s+Spare\s+Part\s+Order\s*\(/i', 'Spare Parts Order (', (string) $updated);
        $updated = preg_replace('/(?:Selected\s+Services|Booked\s+Direct\s+Services|Booked\s+Services|Ordered\s+Parts)\s*:/i', 'Ordered Spare Parts:', (string) $updated);
        $updated = preg_replace('/Courier\s+pickup\s*&\s*(?:return\s+)?delivery/i', $handoverLabel, (string) $updated);
        $updated = preg_replace('/Walk-In\s+Drop-Off\s*\(Today\)/i', 'Store Pickup (Today)', (string) $updated);

        return (string) $updated;
    }

    private function normalizeSparePartProblem(string $problem): string
    {
        $updated = preg_replace('/(?:Booked\s+Direct\s+Services|Booked\s+Direct\s+Order|Booked\s+Services|Selected\s+Services|Ordered\s+Parts)\s*:/i', 'Ordered Spare Parts:', $problem);

        return (string) $updated;
    }
};
