<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('repair_requests')) {
            Schema::table('repair_requests', function (Blueprint $table) {
                if (!Schema::hasColumn('repair_requests', 'order_archetype')) {
                    $table->string('order_archetype', 40)->nullable()->index();
                }
                if (!Schema::hasColumn('repair_requests', 'payment_method')) {
                    $table->string('payment_method', 24)->nullable();
                }
                if (!Schema::hasColumn('repair_requests', 'pickup_code')) {
                    $table->string('pickup_code', 8)->nullable();
                }
                if (!Schema::hasColumn('repair_requests', 'commission_amount')) {
                    $table->decimal('commission_amount', 10, 2)->nullable();
                }
            });
        }

        if (Schema::hasTable('orders')) {
            Schema::table('orders', function (Blueprint $table) {
                if (!Schema::hasColumn('orders', 'order_archetype')) {
                    $table->string('order_archetype', 40)->nullable()->index();
                }
                if (!Schema::hasColumn('orders', 'payment_method')) {
                    $table->string('payment_method', 24)->nullable();
                }
            });
        }

        if (Schema::hasTable('delivery_jobs')) {
            Schema::table('delivery_jobs', function (Blueprint $table) {
                if (!Schema::hasColumn('delivery_jobs', 'is_cod')) {
                    $table->boolean('is_cod')->default(false);
                }
                if (!Schema::hasColumn('delivery_jobs', 'cod_amount')) {
                    $table->decimal('cod_amount', 10, 2)->default(0);
                }
                if (!Schema::hasColumn('delivery_jobs', 'cod_collected_at')) {
                    $table->timestamp('cod_collected_at')->nullable();
                }
                if (!Schema::hasColumn('delivery_jobs', 'cod_remitted_at')) {
                    $table->timestamp('cod_remitted_at')->nullable();
                }
                if (!Schema::hasColumn('delivery_jobs', 'shipment_purpose')) {
                    $table->string('shipment_purpose', 32)->nullable();
                }
            });
        }

        $this->backfillExistingRecords();
    }

    public function down(): void
    {
        if (Schema::hasTable('delivery_jobs')) {
            Schema::table('delivery_jobs', function (Blueprint $table) {
                foreach (['is_cod', 'cod_amount', 'cod_collected_at', 'cod_remitted_at', 'shipment_purpose'] as $col) {
                    if (Schema::hasColumn('delivery_jobs', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }

        if (Schema::hasTable('orders')) {
            if (Schema::hasColumn('orders', 'order_archetype')) {
                try {
                    Schema::table('orders', function (Blueprint $table) {
                        $table->dropIndex(['order_archetype']);
                    });
                } catch (\Throwable $e) {
                    // Index may not exist on older or altered schemas
                }
            }

            Schema::table('orders', function (Blueprint $table) {
                foreach (['order_archetype', 'payment_method'] as $col) {
                    if (Schema::hasColumn('orders', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }

        if (Schema::hasTable('repair_requests')) {
            if (Schema::hasColumn('repair_requests', 'order_archetype')) {
                try {
                    Schema::table('repair_requests', function (Blueprint $table) {
                        $table->dropIndex(['order_archetype']);
                    });
                } catch (\Throwable $e) {
                    // Index may not exist on older or altered schemas
                }
            }

            Schema::table('repair_requests', function (Blueprint $table) {
                foreach (['order_archetype', 'payment_method', 'pickup_code', 'commission_amount'] as $col) {
                    if (Schema::hasColumn('repair_requests', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }
    }

    private function backfillExistingRecords(): void
    {
        if (!Schema::hasTable('repair_requests')) {
            return;
        }

        $hasRepairJobs = Schema::hasTable('repair_jobs') && Schema::hasColumn('repair_jobs', 'final_quote_items');
        $hasOrders = Schema::hasTable('orders') && Schema::hasColumn('orders', 'order_archetype');
        $hasPayments = Schema::hasTable('payment_transactions');
        $hasDeliveryJobs = Schema::hasTable('delivery_jobs') && Schema::hasColumn('delivery_jobs', 'shipment_purpose');
        $hasOrderPaymentCol = $hasOrders && Schema::hasColumn('orders', 'payment_method');

        DB::table('repair_requests')
            ->orderBy('id')
            ->chunkById(100, function ($requests) use ($hasRepairJobs, $hasOrders, $hasOrderPaymentCol, $hasPayments, $hasDeliveryJobs) {
                $ids = $requests->pluck('id')->all();

                $repairJobsByReq = $hasRepairJobs
                    ? DB::table('repair_jobs')->whereIn('repair_request_id', $ids)->get()->keyBy('repair_request_id')
                    : collect();

                $ordersByReq = $hasOrders
                    ? DB::table('orders')->whereIn('repair_request_id', $ids)->get()->keyBy('repair_request_id')
                    : collect();

                $paymentsByReq = $hasPayments
                    ? DB::table('payment_transactions')->whereIn('repair_request_id', $ids)->orderByDesc('id')->get()->groupBy('repair_request_id')
                    : collect();

                $deliveriesByReq = $hasDeliveryJobs
                    ? DB::table('delivery_jobs')->whereIn('repair_request_id', $ids)->get()->groupBy('repair_request_id')
                    : collect();

                foreach ($requests as $req) {
                    $repairJob = $repairJobsByReq->get($req->id);
                    $quoteItems = $this->decodeQuoteItems($repairJob->final_quote_items ?? null);
                    $archetype = $this->deriveArchetype($req->source ?? null, $quoteItems);

                    $payments = $paymentsByReq->get($req->id, collect());
                    $paidTxn = $payments
                        ->filter(fn ($p) => strtoupper((string) ($p->status ?? '')) === 'PAID')
                        ->sortByDesc(fn ($p) => sprintf('%s-%010d', (string) ($p->paid_at ?? ''), (int) $p->id))
                        ->first();
                    $pendingTxn = $payments
                        ->filter(fn ($p) => strtoupper((string) ($p->status ?? '')) === 'PENDING')
                        ->sortByDesc(fn ($p) => (int) $p->id)
                        ->first();
                    $hasPaidOnlineTxn = $payments->contains(function ($p) {
                        return strtoupper((string) ($p->status ?? '')) === 'PAID'
                            && strtoupper((string) ($p->payment_method ?? '')) !== 'CASH';
                    });
                    $paidCashTxn = $payments
                        ->filter(fn ($p) => strtoupper((string) ($p->status ?? '')) === 'PAID'
                            && strtoupper((string) ($p->payment_method ?? '')) === 'CASH')
                        ->first();

                    $paymentMethod = null;
                    if ($paidTxn && !empty($paidTxn->payment_method)) {
                        $paymentMethod = strtoupper(trim((string) $paidTxn->payment_method));
                    } elseif ($pendingTxn && !empty($pendingTxn->payment_method)) {
                        $paymentMethod = strtoupper(trim((string) $pendingTxn->payment_method));
                    } elseif (preg_match('/Payment:\s*CASH\b/i', (string) ($req->description ?? ''))) {
                        $paymentMethod = 'CASH';
                    }

                    $deliveries = $deliveriesByReq->get($req->id, collect());
                    $hasToShopDelivery = $deliveries->contains(fn ($d) => strtoupper((string) ($d->direction ?? '')) === 'TO_SHOP');

                    $pickupMethod = $this->resolvePickupMethod($req);
                    $returnMethod = $this->resolveReturnMethod($req);

                    $reqUpdates = [
                        'order_archetype' => $archetype,
                        'payment_method' => $paymentMethod,
                    ];

                    if ($archetype === 'SPARE_PART_RETAIL' && $pickupMethod === 'COURIER' && !$hasToShopDelivery) {
                        $pickupMethod = 'NONE';
                        $reqUpdates['pickup_method'] = 'NONE';
                        $reqUpdates['pickup_fee'] = 0.00;
                        if (Schema::hasColumn('repair_requests', 'preferred_pickup')) {
                            $reqUpdates['preferred_pickup'] = false;
                        }
                    }

                    DB::table('repair_requests')
                        ->where('id', $req->id)
                        ->update($reqUpdates);

                    $order = $ordersByReq->get($req->id);
                    if ($order && $hasOrders) {
                        $orderUpdates = [
                            'order_archetype' => $archetype,
                            'fulfillment_mode' => $this->resolveFulfillmentMode($archetype, $pickupMethod, $returnMethod),
                        ];
                        if ($hasOrderPaymentCol) {
                            $orderUpdates['payment_method'] = $paymentMethod;
                        }
                        if ($archetype === 'SPARE_PART_RETAIL' && $pickupMethod === 'NONE' && Schema::hasColumn('orders', 'pickup_method')) {
                            $orderUpdates['pickup_method'] = 'NONE';
                            if (Schema::hasColumn('orders', 'pickup_fee')) {
                                $orderUpdates['pickup_fee'] = 0.00;
                            }
                        }
                        DB::table('orders')
                            ->where('id', $order->id)
                            ->update($orderUpdates);
                    }

                    if ($hasDeliveryJobs && $deliveries->isNotEmpty()) {
                        $orderTotal = round((float) (
                            ($order && (float) ($order->total_amount ?? 0) > 0)
                                ? $order->total_amount
                                : ($req->quoted_final_amount ?? 0)
                        ), 2);

                        foreach ($deliveries as $delivery) {
                            $direction = strtoupper((string) ($delivery->direction ?? ''));
                            $shipmentPurpose = $direction === 'TO_SHOP'
                                ? 'DEVICE_PICKUP'
                                : ($archetype === 'SPARE_PART_RETAIL' ? 'PARTS_DELIVERY' : 'DEVICE_RETURN');

                            $deliveryUpdates = [
                                'shipment_purpose' => $shipmentPurpose,
                            ];

                            if ($direction === 'TO_CUSTOMER' && $paymentMethod === 'CASH' && !$hasPaidOnlineTxn) {
                                $deliveryUpdates['is_cod'] = true;
                                $deliveryUpdates['cod_amount'] = $orderTotal;
                                if ($paidCashTxn && empty($delivery->cod_collected_at) && !empty($paidCashTxn->paid_at)) {
                                    $deliveryUpdates['cod_collected_at'] = $paidCashTxn->paid_at;
                                }
                            }

                            DB::table('delivery_jobs')
                                ->where('id', $delivery->id)
                                ->update($deliveryUpdates);
                        }
                    }
                }
            });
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

        if (($req->preferred_service_type ?? null) === 'pickup_dropoff') {
            return 'COURIER';
        }
        if (in_array($req->preferred_service_type ?? null, ['walk_in', 'technician_home_visit'], true)) {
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

        if (($req->preferred_service_type ?? null) === 'pickup_dropoff') {
            return 'COURIER';
        }
        if (in_array($req->preferred_service_type ?? null, ['walk_in', 'technician_home_visit'], true)) {
            return 'IN_SHOP';
        }

        return ((bool) ($req->preferred_pickup ?? true)) ? 'COURIER' : 'IN_SHOP';
    }

    private function resolveFulfillmentMode(string $archetype, string $pickupMethod, string $returnMethod): string
    {
        if ($archetype === 'SPARE_PART_RETAIL') {
            return $returnMethod === 'COURIER' ? 'COURIER_DELIVERY' : 'STORE_PICKUP';
        }

        $pickupCourier = $pickupMethod === 'COURIER';
        $returnCourier = $returnMethod === 'COURIER';

        if ($pickupCourier && $returnCourier) {
            return 'COURIER_PICKUP_RETURN';
        }
        if (!$pickupCourier && !$returnCourier) {
            return 'IN_SHOP';
        }

        return 'HYBRID_HANDOVER';
    }
};
