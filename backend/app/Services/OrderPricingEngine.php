<?php

namespace App\Services;

use App\Http\Controllers\ServicePackageController;
use App\Models\RepairJob;
use App\Models\RepairRequest;
use App\Models\RepairShop;
use App\Models\SparePartListing;
use App\Models\User;
use App\Models\VendorProfile;
use Illuminate\Validation\ValidationException;

/**
 * Single authoritative pricing, 2-leg logistics, and commission engine for every
 * Meramot order type across cart, checkout, payment gateway, invoices, and settlement.
 *
 * Canonical Order Equation:
 *   Items Price          = 100% Vendor Earning Base (Service / Part / Inspection Fee)
 * + Logistics Cost       = Pickup (Customer -> Vendor) + Delivery (Vendor -> Customer)
 * + Service & Protection = Platform Fee (5% - 10% of Items Price)
 * = Sub Total            = Items Price + Logistics Cost + Service & Protection Fee
 * - Voucher Discount     = Discount applied to Items Price or active Logistics Cost
 * = Total Payable        = max(0, Sub Total - Voucher Discount)
 */
class OrderPricingEngine
{
    public const REPAIR_REGULAR_LEG_FEE = 40.00;
    public const REPAIR_EXPRESS_LEG_FEE = 75.00;

    public const METHOD_NONE = 'NONE';
    public const METHOD_IN_SHOP = 'IN_SHOP';
    public const METHOD_COURIER = 'COURIER';

    public const SOURCE_SPARE_PARTS = 'SPARE_PARTS';
    public const SOURCE_SPARE_PARTS_WITH_INSTALL = 'SPARE_PARTS_WITH_INSTALL';
    public const SOURCE_FIXED_PACKAGE_QUICKMATCH = 'FIXED_PACKAGE_QUICKMATCH';
    public const SOURCE_SHOP_PROFILE_SERVICE = 'SHOP_PROFILE_SERVICE';
    public const SOURCE_CUSTOM_REPAIR_BID = 'CUSTOM_REPAIR_BID';

    /**
     * Determine whether cart items require a repair handover (2 legs) or parts delivery (1 leg).
     *
     * @return array{
     *   is_spare_part_cart: bool,
     *   has_installation: bool,
     *   is_repair_service: bool,
     *   can_courier: bool,
     *   can_in_shop: bool,
     *   can_in_shop_store_pickup: bool,
     *   default_pickup_method: string,
     *   default_return_method: string,
     *   default_mode: string
     * }
     */
    public static function resolveCartCapabilities(array $cart, ?RepairShop $shop = null): array
    {
        $isSparePartCart = false;
        $hasInstallation = false;
        $installActiveStatuses = ['REQUESTED', 'QUOTED', 'ACCEPTED', 'FIXED'];

        foreach ($cart as $item) {
            if (!is_array($item)) {
                continue;
            }
            if (($item['source'] ?? '') === 'SPARE_PART' || !empty($item['spare_part_id'])) {
                $isSparePartCart = true;
                $installStatus = strtoupper(trim((string) ($item['installation_quote_status'] ?? '')));
                if (!empty($item['include_installation']) || in_array($installStatus, $installActiveStatuses, true)) {
                    $hasInstallation = true;
                }
            }
        }

        $isRepairService = !$isSparePartCart || $hasInstallation;

        if (!$isRepairService) {
            // Pure spare parts order (no installation) never has a Customer -> Vendor drop-off leg.
            // Walk-in store pickup is allowed only when the seller shop supports walk-in counter service
            // (never on courier-only pure spare-parts wholesalers).
            $canStorePickup = $shop
                ? (!$shop->isPureSparePartsWholesaler() && $shop->supportsInShopRepair())
                : false;

            return [
                'is_spare_part_cart' => true,
                'has_installation' => false,
                'is_repair_service' => false,
                'can_courier' => true,
                'can_in_shop' => $canStorePickup,
                'can_in_shop_store_pickup' => $canStorePickup,
                'default_pickup_method' => self::METHOD_NONE,
                'default_return_method' => self::METHOD_COURIER,
                'default_mode' => 'COURIER_PICKUP',
            ];
        }

        if (!$shop) {
            return [
                'is_spare_part_cart' => $isSparePartCart,
                'has_installation' => $hasInstallation,
                'is_repair_service' => true,
                'can_courier' => true,
                'can_in_shop' => true,
                'can_in_shop_store_pickup' => true,
                'default_pickup_method' => self::METHOD_COURIER,
                'default_return_method' => self::METHOD_COURIER,
                'default_mode' => 'COURIER_PICKUP',
            ];
        }

        $canCourier = $shop->supportsCourierPickup();
        $canInShop = $shop->supportsInShopRepair();
        if (!$canCourier && !$canInShop && $shop->supportsFixedPackages()) {
            $canInShop = true;
        }

        $defaultMethod = $canCourier ? self::METHOD_COURIER : self::METHOD_IN_SHOP;

        return [
            'is_spare_part_cart' => $isSparePartCart,
            'has_installation' => $hasInstallation,
            'is_repair_service' => true,
            'can_courier' => $canCourier,
            'can_in_shop' => $canInShop,
            'can_in_shop_store_pickup' => $canInShop,
            'default_pickup_method' => $defaultMethod,
            'default_return_method' => $defaultMethod,
            'default_mode' => $canCourier ? 'COURIER_PICKUP' : 'IN_SHOP',
        ];
    }

    /**
     * Strictly validate and price both handover legs (`pickup_method` & `return_method`).
     * Supports both explicit 2-leg inputs and legacy `fulfillment_mode` (`COURIER_PICKUP` / `IN_SHOP`).
     *
     * @throws ValidationException when $throwOnInvalid is true and requested legs violate shop capabilities
     */
    public static function resolveAndValidateLogistics(
        array $input,
        array $cart,
        ?RepairShop $shop = null,
        array $customerLocation = [],
        bool $throwOnInvalid = true
    ): array {
        $caps = self::resolveCartCapabilities($cart, $shop);
        $isRepairService = $caps['is_repair_service'];
        $shopName = $shop?->name ?? 'Selected workshop';

        $rawPickup = isset($input['pickup_method']) ? strtoupper(trim((string) $input['pickup_method'])) : '';
        $rawReturn = isset($input['return_method']) ? strtoupper(trim((string) $input['return_method'])) : '';
        $rawLegacyMode = isset($input['fulfillment_mode']) ? strtoupper(trim((string) $input['fulfillment_mode'])) : '';

        if ($rawPickup !== '' || $rawReturn !== '') {
            $pickupMethod = $rawPickup !== '' ? $rawPickup : $caps['default_pickup_method'];
            $returnMethod = $rawReturn !== '' ? $rawReturn : $caps['default_return_method'];
        } elseif ($rawLegacyMode !== '') {
            if (!$isRepairService) {
                $pickupMethod = self::METHOD_NONE;
                $returnMethod = ($rawLegacyMode === 'IN_SHOP') ? self::METHOD_IN_SHOP : self::METHOD_COURIER;
            } else {
                $leg = ($rawLegacyMode === 'IN_SHOP') ? self::METHOD_IN_SHOP : self::METHOD_COURIER;
                $pickupMethod = $leg;
                $returnMethod = $leg;
            }
        } else {
            $pickupMethod = $caps['default_pickup_method'];
            $returnMethod = $caps['default_return_method'];
        }

        if (!$isRepairService) {
            if ($rawPickup !== '' && $pickupMethod !== self::METHOD_NONE) {
                if ($throwOnInvalid) {
                    throw ValidationException::withMessages([
                        'pickup_method' => 'Spare parts orders without installation do not require device drop-off.',
                    ]);
                }
                $pickupMethod = self::METHOD_NONE;
            } else {
                $pickupMethod = self::METHOD_NONE;
            }

            if (!in_array($returnMethod, [self::METHOD_COURIER, self::METHOD_IN_SHOP], true)) {
                if ($throwOnInvalid) {
                    throw ValidationException::withMessages([
                        'return_method' => 'Invalid delivery method selected.',
                    ]);
                }
                $returnMethod = self::METHOD_COURIER;
            }

            if ($returnMethod === self::METHOD_IN_SHOP && !$caps['can_in_shop_store_pickup']) {
                $errorKey = $rawReturn !== '' ? 'return_method' : 'fulfillment_mode';
                $msg = "{$shopName} operates via courier delivery only and does not support store pickup.";
                if ($throwOnInvalid) {
                    throw ValidationException::withMessages([$errorKey => $msg]);
                }
                $returnMethod = self::METHOD_COURIER;
            }
        } else {
            $validRepairMethods = [self::METHOD_IN_SHOP, self::METHOD_COURIER];
            if (!in_array($pickupMethod, $validRepairMethods, true)) {
                if ($throwOnInvalid) {
                    throw ValidationException::withMessages([
                        'pickup_method' => 'Please choose how your device reaches the workshop.',
                    ]);
                }
                $pickupMethod = $caps['default_pickup_method'];
            }
            if (!in_array($returnMethod, $validRepairMethods, true)) {
                if ($throwOnInvalid) {
                    throw ValidationException::withMessages([
                        'return_method' => 'Please choose how your repaired device is returned.',
                    ]);
                }
                $returnMethod = $caps['default_return_method'];
            }

            if (($pickupMethod === self::METHOD_COURIER || $returnMethod === self::METHOD_COURIER) && !$caps['can_courier']) {
                $errorKey = $rawLegacyMode !== '' ? 'fulfillment_mode' : ($pickupMethod === self::METHOD_COURIER ? 'pickup_method' : 'return_method');
                $msg = "{$shopName} offers In-Shop Walk-In repair only and does not support Courier Pickup or Delivery.";
                if ($throwOnInvalid) {
                    throw ValidationException::withMessages([$errorKey => $msg]);
                }
                $pickupMethod = self::METHOD_IN_SHOP;
                $returnMethod = self::METHOD_IN_SHOP;
            }

            if (($pickupMethod === self::METHOD_IN_SHOP || $returnMethod === self::METHOD_IN_SHOP) && !$caps['can_in_shop']) {
                $errorKey = $rawLegacyMode !== '' ? 'fulfillment_mode' : ($pickupMethod === self::METHOD_IN_SHOP ? 'pickup_method' : 'return_method');
                $msg = "{$shopName} operates via Courier Pickup & Return only and does not support walk-in drop-offs or pickups.";
                if ($throwOnInvalid) {
                    throw ValidationException::withMessages([$errorKey => $msg]);
                }
                $pickupMethod = self::METHOD_COURIER;
                $returnMethod = self::METHOD_COURIER;
            }
        }

        $needsCourier = ($pickupMethod === self::METHOD_COURIER || $returnMethod === self::METHOD_COURIER);
        $rawTier = strtoupper(trim((string) ($input['delivery_type'] ?? 'REGULAR')));
        $deliveryType = $needsCourier && $rawTier === 'EXPRESS' ? 'EXPRESS' : 'REGULAR';

        $courierLegs = ($pickupMethod === self::METHOD_COURIER ? 1 : 0)
            + ($returnMethod === self::METHOD_COURIER ? 1 : 0);

        if (!$isRepairService) {
            $spQuote = $shop
                ? SparePartListing::calculateDeliveryQuote($shop, $customerLocation, $deliveryType)
                : [
                    'distance_km' => null,
                    'distance_formatted' => null,
                    'delivery_fee' => $deliveryType === 'EXPRESS' ? 150.0 : 80.0,
                    'regular_delivery_fee' => 80.0,
                    'express_delivery_fee' => 150.0,
                    'eta_minutes' => 60,
                    'eta_label' => 'Same day',
                    'zone_label' => 'Doorstep Courier',
                    'is_same_city' => true,
                ];

            $pickupFee = 0.00;
            $returnFee = $returnMethod === self::METHOD_COURIER ? round((float) $spQuote['delivery_fee'], 2) : 0.00;
            $regularReturnFee = round((float) $spQuote['regular_delivery_fee'], 2);
            $expressReturnFee = round((float) $spQuote['express_delivery_fee'], 2);
            $logisticsTotal = round($pickupFee + $returnFee, 2);

            return [
                'pickup_method' => $pickupMethod,
                'return_method' => $returnMethod,
                'pickup_fee' => $pickupFee,
                'return_fee' => $returnFee,
                'logistics_total' => $logisticsTotal,
                'delivery_fee' => $logisticsTotal,
                'regular_delivery_fee' => $regularReturnFee,
                'express_delivery_fee' => $expressReturnFee,
                'regular_leg_fee' => 0.00,
                'express_leg_fee' => 0.00,
                'regular_return_fee' => $regularReturnFee,
                'express_return_fee' => $expressReturnFee,
                'needs_courier' => $needsCourier,
                'courier_leg_count' => $courierLegs,
                'delivery_type' => $deliveryType,
                'fulfillment_mode' => $needsCourier ? 'COURIER_PICKUP' : 'IN_SHOP',
                'is_repair_service' => false,
                'is_spare_part' => true,
                'is_in_shop' => !$needsCourier,
                'distance_km' => $spQuote['distance_km'],
                'distance_formatted' => $spQuote['distance_formatted'],
                'eta_minutes' => $needsCourier ? ($spQuote['eta_minutes'] ?? 60) : 0,
                'eta_label' => $needsCourier ? ($spQuote['eta_label'] ?? null) : null,
                'zone_label' => $needsCourier ? ($spQuote['zone_label'] ?? 'Courier delivery') : 'Store counter pickup',
                'is_same_city' => $spQuote['is_same_city'] ?? true,
                'handover_label' => self::formatHandoverLabel($pickupMethod, $returnMethod, false),
            ];
        }

        // Repair service (2 potential legs: Customer -> Vendor pickup + Vendor -> Customer delivery)
        $activeLegRate = $deliveryType === 'EXPRESS' ? self::REPAIR_EXPRESS_LEG_FEE : self::REPAIR_REGULAR_LEG_FEE;
        $pickupFee = $pickupMethod === self::METHOD_COURIER ? $activeLegRate : 0.00;
        $returnFee = $returnMethod === self::METHOD_COURIER ? $activeLegRate : 0.00;
        $logisticsTotal = round($pickupFee + $returnFee, 2);
        $activeLegsForEstimate = max(1, $courierLegs);

        return [
            'pickup_method' => $pickupMethod,
            'return_method' => $returnMethod,
            'pickup_fee' => $pickupFee,
            'return_fee' => $returnFee,
            'logistics_total' => $logisticsTotal,
            'delivery_fee' => $logisticsTotal,
            'regular_delivery_fee' => round(($courierLegs > 0 ? $courierLegs : 2) * self::REPAIR_REGULAR_LEG_FEE, 2),
            'express_delivery_fee' => round(($courierLegs > 0 ? $courierLegs : 2) * self::REPAIR_EXPRESS_LEG_FEE, 2),
            'regular_leg_fee' => self::REPAIR_REGULAR_LEG_FEE,
            'express_leg_fee' => self::REPAIR_EXPRESS_LEG_FEE,
            'regular_return_fee' => round($activeLegsForEstimate * self::REPAIR_REGULAR_LEG_FEE, 2),
            'express_return_fee' => round($activeLegsForEstimate * self::REPAIR_EXPRESS_LEG_FEE, 2),
            'needs_courier' => $needsCourier,
            'courier_leg_count' => $courierLegs,
            'delivery_type' => $deliveryType,
            'fulfillment_mode' => $needsCourier ? 'COURIER_PICKUP' : 'IN_SHOP',
            'is_repair_service' => true,
            'is_spare_part' => $caps['is_spare_part_cart'],
            'is_in_shop' => !$needsCourier,
            'distance_km' => $shop?->distance_km,
            'distance_formatted' => null,
            'eta_minutes' => $needsCourier ? ($shop?->eta_minutes ?? 120) : 0,
            'eta_label' => null,
            'zone_label' => self::formatHandoverLabel($pickupMethod, $returnMethod, true),
            'is_same_city' => true,
            'handover_label' => self::formatHandoverLabel($pickupMethod, $returnMethod, true),
        ];
    }

    /**
     * Authoritative cart calculation combining Items Price, 2-Leg Logistics, Service Fee,
     * Sub Total, Voucher Discount, and Total Payable.
     */
    public static function calculateCartBreakdown(
        array $cart,
        ?RepairShop $shop = null,
        array $customerLocation = [],
        array $logisticsInput = [],
        ?string $voucherCode = null,
        ?User $user = null,
        ?string $paymentMethod = null,
        bool $enforcePaymentMethod = false,
        bool $throwOnInvalidLogistics = true
    ): array {
        $itemsSubtotal = round(array_reduce(
            $cart,
            fn ($sum, $item) => $sum + ((float) ($item['price'] ?? 0) * max(1, (int) ($item['quantity'] ?? 1))),
            0.0
        ), 2);
        $installSummary = self::summarizeQuoteItemsInstallation(array_values($cart));

        $logistics = self::resolveAndValidateLogistics(
            $logisticsInput,
            $cart,
            $shop,
            $customerLocation,
            $throwOnInvalidLogistics
        );

        $sourceType = self::detectCartSourceType($cart);
        $ratePct = ServicePackageController::resolveCommissionRatePct($shop, $customerLocation, $cart);
        $platformFee = $itemsSubtotal > 0 ? round($itemsSubtotal * ($ratePct / 100.0), 2) : 0.00;
        $subtotalAmount = round($itemsSubtotal + $logistics['logistics_total'] + $platformFee, 2);

        $voucherEval = ServicePackageController::evaluateVoucher(
            $voucherCode,
            $itemsSubtotal,
            $logistics['logistics_total'],
            $shop,
            $user,
            $ratePct,
            $paymentMethod,
            $logistics['needs_courier'],
            $enforcePaymentMethod
        );

        $discountAmount = !empty($voucherEval['valid']) ? round((float) $voucherEval['discount'], 2) : 0.00;
        $totalPayable = max(0.0, round($subtotalAmount - $discountAmount, 2));

        return [
            'order_source_type' => $sourceType,
            'items_subtotal' => $itemsSubtotal,
            'parts_only_subtotal' => $installSummary['parts_only_subtotal'],
            'installation_subtotal' => $installSummary['installation_subtotal'],
            'has_installation' => $installSummary['has_installation'],
            'installation_quote_status' => $installSummary['installation_quote_status'],
            'has_pending_installation_quote' => $installSummary['has_pending_installation_quote'],
            'quoted_installation_subtotal' => $installSummary['quoted_installation_subtotal'],
            'pickup_method' => $logistics['pickup_method'],
            'pickup_fee' => $logistics['pickup_fee'],
            'return_method' => $logistics['return_method'],
            'return_fee' => $logistics['return_fee'],
            'logistics_total' => $logistics['logistics_total'],
            'logistics_label' => $logistics['handover_label'],
            'needs_courier' => $logistics['needs_courier'],
            'courier_leg_count' => $logistics['courier_leg_count'],
            'delivery_type' => $logistics['delivery_type'],
            'fulfillment_mode' => $logistics['fulfillment_mode'],
            'is_repair_service' => $logistics['is_repair_service'],
            'platform_fee_rate_pct' => $ratePct,
            'platform_fee' => $platformFee,
            'subtotal_amount' => $subtotalAmount,
            'discount_amount' => $discountAmount,
            'total_payable' => $totalPayable,
            'voucher_eval' => $voucherEval,
            'logistics' => $logistics,
        ];
    }

    /**
     * Authoritative pricing breakdown for an existing RepairRequest (direct order OR custom bid).
     * Guarantees 100% numeric consistency across Payment Checkout, Invoices, PDF, Order Tracker,
     * Order History, Vendor Dashboard, and Completion Financial Settlement.
     */
    public static function forRepairRequest(RepairRequest $repairRequest): array
    {
        $repairRequest->loadMissing([
            'requestedShop.vendorProfile',
            'repairJob.shop.vendorProfile',
            'repairJob.acceptedBid',
            'bids.shop.vendorProfile',
        ]);

        $isDirectService = strtoupper((string) ($repairRequest->source ?? '')) === 'DIRECT_SERVICE';
        $shop = $repairRequest->repairJob?->shop
            ?? $repairRequest->requestedShop
            ?? $repairRequest->bids?->firstWhere('id', $repairRequest->selected_bid_id)?->shop;

        $commissionRatePct = ServicePackageController::resolveCommissionRatePct($shop);
        $discountAmount = round(max(0.0, (float) ($repairRequest->discount_amount ?? 0)), 2);

        $archetype = OrderWorkflowResolver::resolveArchetype($repairRequest);
        $pickupMethod = $repairRequest->resolvedPickupMethod();
        $returnMethod = $repairRequest->resolvedReturnMethod();
        if ($archetype === OrderWorkflowResolver::ARCHETYPE_SPARE_PART_RETAIL && empty($repairRequest->pickup_method)) {
            $pickupMethod = self::METHOD_NONE;
        }
        $needsCourier = ($pickupMethod === self::METHOD_COURIER || $returnMethod === self::METHOD_COURIER);
        $deliveryTier = strtoupper(trim((string) ($repairRequest->delivery_type ?? 'REGULAR')));
        $isExpress = $deliveryTier === 'EXPRESS';

        if ($isDirectService) {
            $quoteItems = is_array($repairRequest->repairJob?->final_quote_items)
                ? $repairRequest->repairJob->final_quote_items
                : [];

            $hasExplicitLegs = $repairRequest->pickup_fee !== null || $repairRequest->return_fee !== null;
            $explicitDeliveryFee = isset($quoteItems[0]['delivery_fee']) && is_numeric($quoteItems[0]['delivery_fee'])
                ? round((float) $quoteItems[0]['delivery_fee'], 2)
                : null;

            if ($hasExplicitLegs) {
                $pickupFee = round(max(0.0, (float) ($repairRequest->pickup_fee ?? 0)), 2);
                $returnFee = round(max(0.0, (float) ($repairRequest->return_fee ?? 0)), 2);
                $logisticsTotal = round($pickupFee + $returnFee, 2);
            } elseif (!$needsCourier) {
                $pickupFee = 0.00;
                $returnFee = 0.00;
                $logisticsTotal = 0.00;
            } elseif ($explicitDeliveryFee !== null) {
                $logisticsTotal = $explicitDeliveryFee;
                if ($pickupMethod === self::METHOD_NONE) {
                    $pickupFee = 0.00;
                    $returnFee = $logisticsTotal;
                } elseif ($pickupMethod === self::METHOD_COURIER && $returnMethod === self::METHOD_COURIER) {
                    $pickupFee = round($logisticsTotal / 2, 2);
                    $returnFee = round($logisticsTotal - $pickupFee, 2);
                } elseif ($pickupMethod === self::METHOD_COURIER) {
                    $pickupFee = $logisticsTotal;
                    $returnFee = 0.00;
                } else {
                    $pickupFee = 0.00;
                    $returnFee = $logisticsTotal;
                }
            } elseif ($archetype === OrderWorkflowResolver::ARCHETYPE_SPARE_PART_RETAIL && $pickupMethod === self::METHOD_NONE) {
                $spQuote = $shop
                    ? SparePartListing::calculateDeliveryQuote($shop, [], $isExpress ? 'EXPRESS' : 'REGULAR')
                    : ['delivery_fee' => $isExpress ? 150.00 : 80.00];
                $pickupFee = 0.00;
                $returnFee = $returnMethod === self::METHOD_COURIER ? round((float) ($spQuote['delivery_fee'] ?? 80.00), 2) : 0.00;
                $logisticsTotal = round($pickupFee + $returnFee, 2);
            } else {
                $legRate = $isExpress ? self::REPAIR_EXPRESS_LEG_FEE : self::REPAIR_REGULAR_LEG_FEE;
                $pickupFee = $pickupMethod === self::METHOD_COURIER ? $legRate : 0.00;
                $returnFee = $returnMethod === self::METHOD_COURIER ? $legRate : 0.00;
                $logisticsTotal = round($pickupFee + $returnFee, 2);
            }

            $storedTotal = round((float) ($repairRequest->quoted_final_amount ?? 0), 2);
            $storedCommission = round((float) ($repairRequest->commission_amount ?? $repairRequest->checkup_fee ?? 0), 2);

            $itemsSubtotal = !empty($quoteItems)
                ? round((float) collect($quoteItems)->sum(
                    fn ($it) => ((float) ($it['price'] ?? 0)) * max(1, (int) ($it['quantity'] ?? 1))
                ), 2)
                : round(max(0.0, $storedTotal + $discountAmount - $storedCommission - $logisticsTotal), 2);

            $platformFee = $storedCommission > 0
                ? $storedCommission
                : round($itemsSubtotal * ($commissionRatePct / 100.0), 2);
            $effectiveRatePct = ($itemsSubtotal > 0 && $platformFee > 0)
                ? round(($platformFee / $itemsSubtotal) * 100, 2)
                : $commissionRatePct;

            $subtotalAmount = round($itemsSubtotal + $logisticsTotal + $platformFee, 2);
            $computedPayable = max(0.0, round($subtotalAmount - $discountAmount, 2));
            $totalPayable = $computedPayable;

            // Preserve any persisted test total if item-level quote items were omitted and reverse derivation matched
            if (empty($quoteItems) && $storedTotal > 0 && abs($storedTotal - $computedPayable) <= 0.02) {
                $totalPayable = $storedTotal;
            }

            $lineItems = [];
            foreach ($quoteItems as $it) {
                $qty = max(1, (int) ($it['quantity'] ?? 1));
                $unit = round((float) ($it['price'] ?? 0), 2);
                $lineItems[] = [
                    'shop_service_id' => isset($it['service_id']) ? (int) $it['service_id'] : null,
                    'title' => (string) ($it['title'] ?? 'Booked Workshop Service'),
                    'description' => 'Verified workshop service & hardware listing',
                    'quantity' => $qty,
                    'unit_price' => $unit,
                    'total_price' => round($unit * $qty, 2),
                ];
            }
            if (empty($lineItems) && $itemsSubtotal > 0) {
                $lineItems[] = [
                    'shop_service_id' => $repairRequest->requested_service_id,
                    'title' => $repairRequest->title ?: 'Direct Workshop Service',
                    'description' => 'Verified workshop service & hardware listing',
                    'quantity' => 1,
                    'unit_price' => $itemsSubtotal,
                    'total_price' => $itemsSubtotal,
                ];
            }

            $sourceType = self::detectQuoteItemsSourceType($quoteItems);
            $isRepairOrder = ($sourceType !== self::SOURCE_SPARE_PARTS);
            $installSummary = self::summarizeQuoteItemsInstallation($quoteItems);
            if (empty($quoteItems)) {
                $installSummary['parts_only_subtotal'] = $itemsSubtotal;
            }

            return [
                'order_source_type' => $sourceType,
                'is_direct_service' => true,
                'items_subtotal' => $itemsSubtotal,
                'parts_only_subtotal' => $installSummary['parts_only_subtotal'],
                'installation_subtotal' => $installSummary['installation_subtotal'],
                'has_installation' => $installSummary['has_installation'],
                'installation_quote_status' => $installSummary['installation_quote_status'],
                'has_pending_installation_quote' => $installSummary['has_pending_installation_quote'],
                'quoted_installation_subtotal' => $installSummary['quoted_installation_subtotal'],
                'services_subtotal' => $itemsSubtotal,
                'vendor_earning' => $itemsSubtotal,
                'pickup_method' => $pickupMethod,
                'pickup_fee' => $pickupFee,
                'return_method' => $returnMethod,
                'return_fee' => $returnFee,
                'logistics_total' => $logisticsTotal,
                'logistics_label' => self::formatHandoverLabel($pickupMethod, $returnMethod, $isRepairOrder),
                'delivery_fee' => $logisticsTotal,
                'platform_fee' => $platformFee,
                'escrow_fee' => $platformFee,
                'platform_fee_rate_pct' => $effectiveRatePct,
                'commission_rate_pct' => $effectiveRatePct,
                'subtotal_amount' => $subtotalAmount,
                'invoice_subtotal' => $itemsSubtotal,
                'discount_amount' => $discountAmount,
                'total_payable' => round($totalPayable, 2),
                'quote_items' => $quoteItems,
                'line_items' => $lineItems,
            ];
        }

        // Custom Repair Request / Bidding flow
        $acceptedBid = $repairRequest->bids?->firstWhere('id', $repairRequest->selected_bid_id)
            ?? $repairRequest->repairJob?->acceptedBid
            ?? $repairRequest->bids?->where('status', 'ACCEPTED')->first()
            ?? $repairRequest->bids?->sortBy('proposed_cost')->first();

        $job = $repairRequest->repairJob;
        $acceptedBidCost = round((float) (
            $job?->final_quoted_amount
            ?? $repairRequest->quoted_final_amount
            ?? $acceptedBid?->proposed_cost
            ?? 0
        ), 2);

        $platformFee = round($acceptedBidCost * ($commissionRatePct / 100.0), 2);

        if ($repairRequest->pickup_fee !== null || $repairRequest->return_fee !== null) {
            $pickupFee = round(max(0.0, (float) ($repairRequest->pickup_fee ?? 0)), 2);
            $returnFee = round(max(0.0, (float) ($repairRequest->return_fee ?? 0)), 2);
        } elseif ($needsCourier) {
            // Default missing delivery_type cleanly to REGULAR (৳40/leg = ৳80 round-trip) — never Express!
            $legRate = $isExpress ? self::REPAIR_EXPRESS_LEG_FEE : self::REPAIR_REGULAR_LEG_FEE;
            $pickupFee = $pickupMethod === self::METHOD_COURIER ? $legRate : 0.00;
            $returnFee = $returnMethod === self::METHOD_COURIER ? $legRate : 0.00;
        } else {
            $pickupFee = 0.00;
            $returnFee = 0.00;
        }

        $logisticsTotal = round($pickupFee + $returnFee, 2);
        $subtotalAmount = round($acceptedBidCost + $logisticsTotal + $platformFee, 2);
        $totalPayable = max(0.0, round($subtotalAmount - $discountAmount, 2));

        $lineItems = [];
        $partsItems = $job ? $job->resolvedPartsItems() : ($acceptedBid ? $acceptedBid->resolvedPartsItems() : []);
        $partsSum = round((float) collect($partsItems)->sum('cost'), 2);
        $laborCost = $job ? $job->resolvedLaborCost() : round((float) ($acceptedBid->labor_cost ?? 0), 2);

        if (!empty($partsItems) && abs(($partsSum + $laborCost) - $acceptedBidCost) <= 0.02) {
            foreach ($partsItems as $part) {
                $cost = round((float) ($part['cost'] ?? 0), 2);
                if ($cost <= 0) {
                    continue;
                }
                $partDays = (int) ($part['warranty_days'] ?? 0);
                $lineItems[] = [
                    'shop_service_id' => null,
                    'title' => (string) ($part['name'] ?? 'Replacement Component'),
                    'description' => (!empty($part['has_warranty']) && $partDays > 0)
                        ? "Replacement hardware • {$partDays}-day warranty"
                        : 'Replacement hardware component',
                    'quantity' => 1,
                    'unit_price' => $cost,
                    'total_price' => $cost,
                ];
            }
            $remainingLabor = round($acceptedBidCost - $partsSum, 2);
            if ($remainingLabor > 0) {
                $lineItems[] = [
                    'shop_service_id' => null,
                    'title' => 'Certified Technician Labor & Calibration',
                    'description' => $job?->diagnosis_notes ?: 'Workshop bench diagnostics & assembly',
                    'quantity' => 1,
                    'unit_price' => $remainingLabor,
                    'total_price' => $remainingLabor,
                ];
            }
        }

        if (empty($lineItems) && $acceptedBidCost > 0) {
            $lineItems[] = [
                'shop_service_id' => null,
                'title' => $repairRequest->title ?: 'Verified Electronics Repair',
                'description' => $job?->diagnosis_notes ?: 'Approved technician repair quote',
                'quantity' => 1,
                'unit_price' => $acceptedBidCost,
                'total_price' => $acceptedBidCost,
            ];
        }

        return [
            'order_source_type' => self::SOURCE_CUSTOM_REPAIR_BID,
            'is_direct_service' => false,
            'items_subtotal' => $acceptedBidCost,
            'parts_only_subtotal' => $acceptedBidCost,
            'installation_subtotal' => 0.00,
            'has_installation' => false,
            'installation_quote_status' => null,
            'has_pending_installation_quote' => false,
            'quoted_installation_subtotal' => 0.00,
            'services_subtotal' => $acceptedBidCost,
            'vendor_earning' => $acceptedBidCost,
            'pickup_method' => $pickupMethod,
            'pickup_fee' => $pickupFee,
            'return_method' => $returnMethod,
            'return_fee' => $returnFee,
            'logistics_total' => $logisticsTotal,
            'logistics_label' => self::formatHandoverLabel($pickupMethod, $returnMethod, true),
            'delivery_fee' => $logisticsTotal,
            'platform_fee' => $platformFee,
            'escrow_fee' => $platformFee,
            'platform_fee_rate_pct' => $commissionRatePct,
            'commission_rate_pct' => $commissionRatePct,
            'subtotal_amount' => $subtotalAmount,
            'invoice_subtotal' => $acceptedBidCost,
            'discount_amount' => $discountAmount,
            'total_payable' => round($totalPayable, 2),
            'quote_items' => [],
            'line_items' => $lineItems,
        ];
    }

    /**
     * Summarize parts subtotal, workshop installation charge subtotal, and quote workflow status
     * across cart or persisted `final_quote_items` entries.
     *
     * @return array{
     *   parts_only_subtotal: float,
     *   installation_subtotal: float,
     *   has_installation: bool,
     *   installation_quote_status: ?string,
     *   has_pending_installation_quote: bool,
     *   quoted_installation_subtotal: float
     * }
     */
    public static function summarizeQuoteItemsInstallation(array $items): array
    {
        $partsSubtotal = 0.0;
        $installSubtotal = 0.0;
        $quotedInstallSubtotal = 0.0;
        $hasInstall = false;
        $statuses = [];

        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $qty = max(1, (int) ($item['quantity'] ?? 1));
            $unitTotal = round((float) ($item['price'] ?? 0), 2);
            $includeInstall = !empty($item['include_installation']);
            $installPerUnit = $includeInstall ? round(max(0.0, (float) ($item['installation_fee_per_unit'] ?? 0)), 2) : 0.0;

            if (isset($item['part_unit_price']) && is_numeric($item['part_unit_price'])) {
                $partUnit = round(max(0.0, (float) $item['part_unit_price']), 2);
            } else {
                $partUnit = round(max(0.0, $unitTotal - $installPerUnit), 2);
            }

            $partsSubtotal += round($partUnit * $qty, 2);
            if ($includeInstall) {
                $hasInstall = true;
                $installSubtotal += round($installPerUnit * $qty, 2);
            }

            $st = strtoupper(trim((string) ($item['installation_quote_status'] ?? '')));
            if ($st !== '') {
                $statuses[] = $st;
                if ($st === 'QUOTED') {
                    $qFee = round(max(0.0, (float) ($item['quoted_installation_fee_per_unit'] ?? 0)), 2);
                    $quotedInstallSubtotal += round($qFee * $qty, 2);
                }
            }
        }

        $aggregateStatus = null;
        foreach (['REQUESTED', 'QUOTED', 'UNAVAILABLE', 'ACCEPTED', 'FIXED', 'SKIPPED'] as $candidate) {
            if (in_array($candidate, $statuses, true)) {
                $aggregateStatus = $candidate;
                break;
            }
        }
        if ($aggregateStatus === null && $installSubtotal > 0) {
            $aggregateStatus = 'FIXED';
        }

        return [
            'parts_only_subtotal' => round($partsSubtotal, 2),
            'installation_subtotal' => round($installSubtotal, 2),
            'has_installation' => $hasInstall,
            'installation_quote_status' => $aggregateStatus,
            'has_pending_installation_quote' => in_array($aggregateStatus, ['REQUESTED', 'QUOTED', 'UNAVAILABLE'], true),
            'quoted_installation_subtotal' => round($quotedInstallSubtotal, 2),
        ];
    }

    public static function formatHandoverLabel(string $pickupMethod, string $returnMethod, bool $isRepair = true): string
    {
        if (!$isRepair || $pickupMethod === self::METHOD_NONE) {
            return $returnMethod === self::METHOD_IN_SHOP
                ? 'Store Pickup'
                : 'Courier Delivery';
        }

        if ($pickupMethod === self::METHOD_IN_SHOP && $returnMethod === self::METHOD_IN_SHOP) {
            return 'Drop off & pick up at shop';
        }
        if ($pickupMethod === self::METHOD_IN_SHOP && $returnMethod === self::METHOD_COURIER) {
            return 'Drop off at shop → Courier delivery';
        }
        if ($pickupMethod === self::METHOD_COURIER && $returnMethod === self::METHOD_IN_SHOP) {
            return 'Courier pickup → Pick up at shop';
        }

        return 'Courier pickup & delivery';
    }

    private static function detectCartSourceType(array $cart): string
    {
        return self::detectQuoteItemsSourceType(array_values($cart));
    }

    public static function detectQuoteItemsSourceType(array $quoteItems): string
    {
        $hasSpare = false;
        $hasInstall = false;
        $hasShopService = false;
        $installActiveStatuses = ['REQUESTED', 'QUOTED', 'ACCEPTED', 'FIXED'];

        foreach ($quoteItems as $item) {
            if (!is_array($item)) {
                continue;
            }
            $src = strtoupper((string) ($item['source'] ?? ''));
            if ($src === 'SPARE_PART' || !empty($item['spare_part_id'])) {
                $hasSpare = true;
                $installStatus = strtoupper(trim((string) ($item['installation_quote_status'] ?? '')));
                if (!empty($item['include_installation']) || in_array($installStatus, $installActiveStatuses, true)) {
                    $hasInstall = true;
                }
            } elseif ($src === 'SHOP_SERVICE') {
                $hasShopService = true;
            }
        }

        if ($hasSpare) {
            return ($hasInstall || $hasShopService)
                ? self::SOURCE_SPARE_PARTS_WITH_INSTALL
                : self::SOURCE_SPARE_PARTS;
        }
        if ($hasShopService) {
            return self::SOURCE_SHOP_PROFILE_SERVICE;
        }

        return self::SOURCE_FIXED_PACKAGE_QUICKMATCH;
    }
}
