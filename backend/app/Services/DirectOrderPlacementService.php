<?php

namespace App\Services;

use App\Models\Cart;
use App\Models\Order;
use App\Models\PaymentTransaction;
use App\Models\RepairJob;
use App\Models\RepairRequest;
use App\Models\RepairShop;
use App\Models\ServicePackage;
use App\Models\SparePartListing;
use App\Models\Tracking;
use App\Models\User;
use App\Models\VendorProfile;
use App\Support\InputSanitizer;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * CSE470 Week 4 (Layered SoC) & Week 8 (Extract Class):
 * Owns atomic direct repair & spare-part order placement, pricing validation,
 * inventory reservation, and notification dispatch extracted from ServicePackageController.
 */
class DirectOrderPlacementService
{
    public function __construct(private readonly CartManagementService $cartService)
    {
    }

    public function placeOrder(User $user, array $validated, Request $request): array
    {
        $cart = session()->get('cart', []);
        $isSparePartCart = $this->cartService->cartHasSpareParts($cart);

        $cleanPhone = $this->validateScheduleAndPhone($validated);
        $customerLocation = $this->cartService->resolveCustomerLocation($request);
        if (!empty($validated['area'])) {
            $customerLocation['area'] = trim((string) $validated['area']);
        }

        $requiredPackageIds = $this->cartService->extractRequiredPackageIds($cart);
        $shop = $this->cartService->resolveTargetShop(
            isset($validated['shop_id']) ? (int) $validated['shop_id'] : null,
            $request,
            $requiredPackageIds
        );

        if (!$shop) {
            $cityLabel = $customerLocation['city'] ?? 'your selected area';
            $msg = !empty($requiredPackageIds) && $this->cartService->isStrictPackageCapabilityActive()
                ? "No verified workshop in {$cityLabel} provides all selected fixed-price packages. Please choose an eligible workshop or adjust your cart."
                : "No verified workshop is currently available in {$cityLabel}. Please adjust your area or select a workshop.";
            return ['ok' => false, 'error_type' => 'flash', 'message' => $msg];
        }

        $shop->loadMissing('vendorProfile');

        if (!$isSparePartCart && $shop->isPureSparePartsWholesaler()) {
            return ['ok' => false, 'error_type' => 'flash', 'message' => "{$shop->name} operates exclusively as a Spare Parts Store and does not accept repair bookings."];
        }

        $cart = $this->recomputeAuthoritativeCart($cart, $shop, $isSparePartCart, $request, $user);

        $logisticsPreview = OrderPricingEngine::resolveAndValidateLogistics(
            [
                'fulfillment_mode' => $validated['fulfillment_mode'] ?? null,
                'pickup_method' => $validated['pickup_method'] ?? null,
                'return_method' => $validated['return_method'] ?? null,
                'delivery_type' => $validated['delivery_type'] ?? 'REGULAR',
            ],
            $cart,
            $shop,
            $customerLocation,
            true
        );

        $isCourierPickup = (bool) $logisticsPreview['needs_courier'];
        if ($isCourierPickup && trim((string) ($validated['address'] ?? '')) === '') {
            throw ValidationException::withMessages([
                'address' => 'Please enter your doorstep street / house address for courier handover.',
            ]);
        }

        if ($this->isVendorSelfOrder($user, $shop)) {
            return ['ok' => false, 'error_type' => 'flash', 'message' => 'You cannot place a spare parts order with your own workshop.'];
        }

        $this->syncUserContactProfile($user, $cleanPhone, $validated);

        $requestedVoucher = $validated['voucher_code'] ?? session('cart_voucher_code');
        $orderPricing = OrderPricingEngine::calculateCartBreakdown(
            $cart,
            $shop,
            $customerLocation,
            [
                'fulfillment_mode' => $validated['fulfillment_mode'] ?? null,
                'pickup_method' => $validated['pickup_method'] ?? null,
                'return_method' => $validated['return_method'] ?? null,
                'delivery_type' => $logisticsPreview['delivery_type'],
            ],
            $requestedVoucher,
            $user,
            $validated['payment_method'],
            true,
            true
        );

        $cart = $this->attachLogisticsMetadataToCart($cart, $orderPricing);
        $this->validateVoucherResult($request, $requestedVoucher, $orderPricing['voucher_eval']);

        $meta = $this->buildOrderMetadata(
            $cart,
            $shop,
            $validated,
            $orderPricing,
            $customerLocation,
            $isSparePartCart,
            $isCourierPickup,
            $logisticsPreview['delivery_type'],
            $cleanPhone
        );

        $repairRequest = $this->persistOrderAtomically($user, $shop, $cart, $validated, $orderPricing, $meta);

        session()->forget(['cart', 'cart_shop_id', 'cart_shop_locked', 'cart_shop_manual', 'cart_voucher_code']);

        return [
            'ok' => true,
            'repair_request' => $repairRequest,
            'shop' => $shop,
            'is_pure_spare_part' => $meta['is_pure_spare_part'],
            'has_pending_install_quote' => $meta['has_pending_install_quote'],
            'payment_method' => $validated['payment_method'],
        ];
    }

    private function validateScheduleAndPhone(array $validated): ?string
    {
        if ($validated['schedule_type'] === 'LATER' && empty($validated['scheduled_at'])) {
            throw ValidationException::withMessages([
                'scheduled_at' => 'Please choose a preferred date and time for scheduled bookings.',
            ]);
        }

        $cleanPhone = InputSanitizer::sanitizePhone($validated['phone']);
        if (!InputSanitizer::isValidBdPhone($cleanPhone)) {
            throw ValidationException::withMessages([
                'phone' => 'Please enter a valid Bangladeshi mobile number (e.g. 01712345678).',
            ]);
        }

        return $cleanPhone;
    }

    private function recomputeAuthoritativeCart(
        array $cart,
        RepairShop $shop,
        bool $isSparePartCart,
        Request $request,
        User $user
    ): array {
        if (!$isSparePartCart) {
            return $this->cartService->refreshServiceCartItemPrices($cart, $shop);
        }

        $installOverrides = is_array($request->input('installation_choices')) ? $request->input('installation_choices') : null;
        foreach ($cart as $cKey => &$cItem) {
            if (($cItem['source'] ?? '') !== 'SPARE_PART' || empty($cItem['spare_part_id'])) {
                continue;
            }
            if ($installOverrides !== null && array_key_exists((string) $cKey, $installOverrides)) {
                $cItem['include_installation'] = filter_var($installOverrides[(string) $cKey], FILTER_VALIDATE_BOOLEAN);
            } elseif ($request->has('include_installation')) {
                $cItem['include_installation'] = $request->boolean('include_installation');
            }
            $spListing = SparePartListing::with(['shop.vendorProfile', 'shop.servicePackages', 'shop.services'])
                ->find((int) $cItem['spare_part_id']);
            if ($spListing) {
                $b = $spListing->calculatePricingBreakdown((int) $cItem['quantity'], $cItem['spec_code'] ?? null);
                $cItem['part_unit_price'] = (float) $b['effective_unit_price'];
                $cItem['normal_unit_price'] = (float) $b['normal_unit_price'];
                $cItem['raw_unit_price'] = (float) $b['raw_unit_price'];
                $cItem['has_active_offer'] = (bool) $b['has_active_offer'];
                $cItem['wholesale_discount_pct'] = (float) $b['wholesale_discount_pct'];
                $cItem['wholesale_savings'] = (float) $b['wholesale_savings'];
            }
            $cItem = $this->cartService->hydrateSparePartCartInstallationMeta($cItem, $spListing, $user);
        }
        unset($cItem);

        return $cart;
    }

    private function isVendorSelfOrder(User $user, RepairShop $shop): bool
    {
        if ($user->role !== 'vendor') {
            return false;
        }
        $ownedProfileId = VendorProfile::where('user_id', $user->id)->value('id');
        return ($ownedProfileId && (int) $shop->vendor_profile_id === (int) $ownedProfileId)
            || ($shop->vendorProfile && (int) $shop->vendorProfile->user_id === (int) $user->id);
    }

    private function syncUserContactProfile(User $user, ?string $cleanPhone, array $validated): void
    {
        $syncProfile = [];
        if (empty($user->phone) && $cleanPhone !== null) {
            $syncProfile['phone'] = $cleanPhone;
        }
        if (empty($user->address) && !empty($validated['address'])) {
            $syncProfile['address'] = trim((string) $validated['address']);
            if (!empty($validated['area'])) {
                $syncProfile['area'] = trim((string) $validated['area']);
            }
        }
        if (!empty($syncProfile)) {
            $user->update($syncProfile);
        }
    }

    private function attachLogisticsMetadataToCart(array $cart, array $orderPricing): array
    {
        foreach ($cart as &$qItem) {
            $qItem['delivery_fee'] = (float) $orderPricing['logistics_total'];
            $qItem['pickup_method'] = (string) $orderPricing['pickup_method'];
            $qItem['return_method'] = (string) $orderPricing['return_method'];
            $qItem['pickup_fee'] = (float) $orderPricing['pickup_fee'];
            $qItem['return_fee'] = (float) $orderPricing['return_fee'];
        }
        unset($qItem);

        return $cart;
    }

    private function validateVoucherResult(Request $request, ?string $requestedVoucher, array $voucherEval): void
    {
        if (!empty($requestedVoucher) && !$voucherEval['valid']) {
            if ($request->filled('voucher_code') || !empty($voucherEval['required_payment_method'])) {
                throw ValidationException::withMessages([
                    'voucher_code' => $voucherEval['error'] ?: 'Selected voucher is not valid for this order.',
                ]);
            }
            session()->forget('cart_voucher_code');
        }
    }

    private function buildOrderMetadata(
        array $cart,
        RepairShop $shop,
        array $validated,
        array $orderPricing,
        array $customerLocation,
        bool $isSparePartCart,
        bool $isCourierPickup,
        string $deliveryType,
        ?string $cleanPhone
    ): array {
        $hasInstallationInCart = $isSparePartCart && collect($cart)->contains(
            fn ($item) => ($item['source'] ?? '') === 'SPARE_PART' && !empty($item['include_installation'])
        );
        $orderArchetype = $isSparePartCart
            ? ($hasInstallationInCart
                ? OrderWorkflowResolver::ARCHETYPE_SPARE_PART_WITH_INSTALL
                : OrderWorkflowResolver::ARCHETYPE_SPARE_PART_RETAIL)
            : OrderWorkflowResolver::ARCHETYPE_DIRECT_SERVICE;
        $isPureSparePartOrder = $orderArchetype === OrderWorkflowResolver::ARCHETYPE_SPARE_PART_RETAIL;
        $isCourierReturn = (string) $orderPricing['return_method'] === OrderPricingEngine::METHOD_COURIER;

        $firstItem = reset($cart);
        $firstListingBrand = $this->resolveFirstSparePartBrand($firstItem, $shop, $isPureSparePartOrder);

        $title = count($cart) === 1
            ? $firstItem['title']
            : count($cart) . ($isPureSparePartOrder ? ' Spare Parts • ' : ' Direct Services • ') . $shop->name;

        $scheduleLabel = $this->formatScheduleLabel($validated, $isPureSparePartOrder, $isCourierReturn, $isCourierPickup);
        $customerCity = $customerLocation['city'] ?? ($shop->city ?: 'Dhaka');
        $fullAddress = $this->formatFullPickupAddress($validated, $customerCity, $isCourierPickup);

        return [
            'is_spare_part_cart' => $isSparePartCart,
            'has_pending_install_quote' => !empty(OrderPricingEngine::summarizeQuoteItemsInstallation(array_values($cart))['has_pending_installation_quote']),
            'order_archetype' => $orderArchetype,
            'is_pure_spare_part' => $isPureSparePartOrder,
            'is_courier_pickup' => $isCourierPickup,
            'is_courier_return' => $isCourierReturn,
            'delivery_type' => $deliveryType,
            'pickup_code' => !$isCourierReturn ? str_pad((string) random_int(1000, 9999), 4, '0', STR_PAD_LEFT) : null,
            'first_item' => $firstItem,
            'first_listing_brand' => $firstListingBrand,
            'title' => $title,
            'service_lines' => collect($cart)->values()->map(
                fn ($item, $idx) => ($idx + 1) . '. ' . $item['title'] . ' × ' . $item['quantity'] . ' — ৳' . number_format($item['price'] * $item['quantity'], 2)
            )->implode("\n"),
            'schedule_label' => $scheduleLabel,
            'customer_city' => $customerCity,
            'full_address' => $fullAddress,
            'clean_phone' => $cleanPhone ?? $validated['phone'],
            'scheduled_pickup_at' => ($validated['schedule_type'] === 'LATER' && !empty($validated['scheduled_at']))
                ? Carbon::parse($validated['scheduled_at'])
                : null,
        ];
    }

    private function resolveFirstSparePartBrand($firstItem, RepairShop $shop, bool $isPureSparePartOrder): ?string
    {
        if (!$isPureSparePartOrder || !is_array($firstItem)) {
            return null;
        }
        $brand = trim((string) ($firstItem['brand'] ?? '')) ?: null;
        if (!$brand && !empty($firstItem['spare_part_id'])) {
            $brand = trim((string) (SparePartListing::where('id', (int) $firstItem['spare_part_id'])->value('brand') ?? '')) ?: null;
        }
        return ($brand !== null && strcasecmp($brand, (string) $shop->name) === 0) ? null : $brand;
    }

    private function formatScheduleLabel(array $validated, bool $isPureSparePartOrder, bool $isCourierReturn, bool $isCourierPickup): string
    {
        if ($isPureSparePartOrder) {
            return $isCourierReturn
                ? ($validated['schedule_type'] === 'NOW' ? 'Courier Delivery (Dispatch ASAP)' : 'Scheduled Courier Delivery (' . $validated['scheduled_at'] . ')')
                : ($validated['schedule_type'] === 'NOW' ? 'Store Pickup (Today)' : 'Scheduled Store Pickup (' . $validated['scheduled_at'] . ')');
        }

        return $isCourierPickup
            ? ($validated['schedule_type'] === 'NOW' ? 'Immediate Courier Pickup (NOW)' : 'Scheduled Courier Pickup (' . $validated['scheduled_at'] . ')')
            : ($validated['schedule_type'] === 'NOW' ? 'Walk-In Drop-Off (Today)' : 'Scheduled Workshop Visit (' . $validated['scheduled_at'] . ')');
    }

    private function formatFullPickupAddress(array $validated, string $customerCity, bool $isCourierPickup): string
    {
        if (!$isCourierPickup) {
            return '';
        }
        $fullAddress = trim((string) ($validated['address'] ?? ''));
        if (!empty($validated['area']) && $fullAddress !== '' && !str_contains(strtolower($fullAddress), strtolower($validated['area']))) {
            $fullAddress .= ', ' . $validated['area'];
            if (!str_contains(strtolower($fullAddress), strtolower($customerCity))) {
                $fullAddress .= ', ' . $customerCity;
            }
        }
        return $fullAddress;
    }

    private function persistOrderAtomically(
        User $user,
        RepairShop $shop,
        array $cart,
        array $validated,
        array $orderPricing,
        array $meta
    ): RepairRequest {
        return DB::transaction(function () use ($user, $shop, $cart, $validated, $orderPricing, $meta) {
            $req = $this->createRepairRequestRecord($user, $shop, $validated, $orderPricing, $meta);

            $voucherEval = $orderPricing['voucher_eval'];
            $appliedVoucherModel = $voucherEval['valid'] ? $voucherEval['voucher'] : null;
            $discountAmount = $voucherEval['valid'] ? (float) $voucherEval['discount'] : 0.0;
            if ($appliedVoucherModel) {
                app(VoucherService::class)->recordRedemption($appliedVoucherModel, $user, $req, $shop, $discountAmount);
            }

            $totalAmount = (float) $orderPricing['total_payable'];
            $orderWarrantyDays = $this->computeMaxOrderWarrantyDays($cart);

            RepairJob::create([
                'repair_request_id' => $req->id,
                'shop_id' => $shop->id,
                'status' => 'CREATED',
                'has_warranty' => $orderWarrantyDays > 0,
                'warranty_days' => $orderWarrantyDays,
                'final_quoted_amount' => $totalAmount,
                'final_quote_items' => array_values($cart),
            ]);

            PaymentTransaction::create([
                'user_id' => $user->id,
                'repair_request_id' => $req->id,
                'amount' => $totalAmount,
                'currency' => 'BDT',
                'payment_method' => $validated['payment_method'],
                'status' => 'PENDING',
                'transaction_reference' => 'MRM-DO-' . strtoupper(Str::random(8)),
            ]);

            Cart::where('user_id', $user->id)->where('status', 'ACTIVE')->update(['status' => 'CHECKED_OUT']);

            foreach ($cart as $key => $item) {
                if (is_numeric($key)) {
                    ServicePackage::where('id', (int) $key)->increment('order_count', (int) $item['quantity']);
                }
            }

            if ($meta['is_spare_part_cart']) {
                app(SparePartInventoryService::class)->reserveForOrder($req, $cart, $user->id);
            }

            $reqFresh = $req->fresh(['repairJob', 'customer', 'requestedShop.vendorProfile']);
            $orderPayload = [
                'is_spare_part' => $meta['is_spare_part_cart'],
                'order_archetype' => $meta['order_archetype'],
                'payment_method' => $validated['payment_method'],
                'item_summary' => $meta['title'],
                'total_amount' => $totalAmount,
            ];
            $orderRecord = Order::syncFromRepairRequest($reqFresh, $orderPayload);

            $trackingRecord = Tracking::recordEvent($reqFresh, 'ORDER_PLACED', 'Order placed', [
                'actor_user_id' => $user->id,
                'location_text' => $shop->area ?: $meta['customer_city'],
                'order_overrides' => $orderPayload,
            ]);

            $this->dispatchOrderNotifications($user, $shop, $req, $orderRecord, $trackingRecord, $meta, $totalAmount);

            return $req;
        });
    }

    private function createRepairRequestRecord(
        User $user,
        RepairShop $shop,
        array $validated,
        array $orderPricing,
        array $meta
    ): RepairRequest {
        $subtotal = (float) $orderPricing['items_subtotal'];
        $serviceCharge = (float) $orderPricing['platform_fee'];
        $deliveryFee = (float) $orderPricing['logistics_total'];
        $pickupMethod = (string) $orderPricing['pickup_method'];
        $returnMethod = (string) $orderPricing['return_method'];
        $totalAmount = (float) $orderPricing['total_payable'];

        $voucherEval = $orderPricing['voucher_eval'];
        $appliedVoucherId = $voucherEval['valid'] ? $voucherEval['voucher_id'] : null;
        $appliedVoucherCode = $voucherEval['valid'] ? $voucherEval['code'] : null;
        $discountAmount = $voucherEval['valid'] ? (float) $voucherEval['discount'] : 0.0;

        $discountLine = $discountAmount > 0 ? " | Discount ({$appliedVoucherCode}): -৳" . number_format($discountAmount, 2) : '';
        $logisticsSummary = $meta['is_courier_pickup']
            ? "{$orderPricing['logistics_label']} ({$meta['delivery_type']} • ৳" . number_format($deliveryFee, 2) . ')'
            : "{$orderPricing['logistics_label']} (৳0.00)";

        $isPureSparePartOrder = $meta['is_pure_spare_part'];
        $headerLine = $isPureSparePartOrder ? "Spare Parts Order ({$shop->name})" : "Direct Service Booking ({$shop->name})";
        $itemsHeading = $isPureSparePartOrder ? 'Ordered Parts' : 'Selected Services';
        $prefix = $isPureSparePartOrder ? 'Ordered Spare Parts' : ($validated['problem_note'] ?? '' ? 'Booked Services' : 'Booked Direct Services');
        $problemBody = !empty($validated['problem_note'])
            ? trim((string) $validated['problem_note']) . "\n\n{$prefix}:\n" . $meta['service_lines']
            : "{$prefix}:\n" . $meta['service_lines'];

        $firstItem = $meta['first_item'];

        return RepairRequest::create([
            'customer_id' => $user->id,
            'source' => 'DIRECT_SERVICE',
            'requested_shop_id' => $shop->id,
            'requested_service_id' => is_numeric($firstItem['id'] ?? null) ? (int) $firstItem['id'] : null,
            'title' => $meta['title'],
            'description' => "{$headerLine}\n"
                . "Schedule: {$meta['schedule_label']}\n"
                . "Handover: {$logisticsSummary}\n"
                . "Payment: {$validated['payment_method']}\n"
                . "Items Price: ৳" . number_format($subtotal, 2) . " | Service & Protection Fee: ৳" . number_format($serviceCharge, 2) . $discountLine . " | Total Payable: ৳" . number_format($totalAmount, 2) . "\n\n"
                . "{$itemsHeading}:\n{$meta['service_lines']}",
            'problem' => $problemBody,
            'device_type' => $firstItem['category'] ?? ($isPureSparePartOrder ? 'Spare Part' : 'Service Order'),
            'brand' => $isPureSparePartOrder ? ($meta['first_listing_brand'] ?: 'Spare Parts') : $shop->name,
            'model_name' => $isPureSparePartOrder ? 'Spare Parts Order' : 'Direct Service Booking',
            'issue_category' => $isPureSparePartOrder ? 'Spare Parts Order' : 'Direct Order',
            'mode' => 'DIRECT_REPAIR', // PostgreSQL CHECK constraint: CHECKUP_ONLY | DIRECT_REPAIR | CHECKUP_AND_REPAIR
            'order_archetype' => $meta['order_archetype'],
            'payment_method' => $validated['payment_method'],
            'pickup_code' => $meta['pickup_code'],
            'status' => RepairRequest::STATUS_PENDING,
            'preferred_pickup' => $pickupMethod === 'COURIER',
            'preferred_service_type' => $isPureSparePartOrder
                ? ($meta['is_courier_return'] ? 'courier_delivery' : 'store_pickup')
                : ($meta['is_courier_pickup'] ? 'pickup_dropoff' : 'walk_in'),
            'pickup_method' => $pickupMethod,
            'return_method' => $returnMethod,
            'pickup_fee' => (float) $orderPricing['pickup_fee'],
            'return_fee' => (float) $orderPricing['return_fee'],
            'delivery_type' => $meta['is_courier_pickup'] ? $meta['delivery_type'] : null,
            'contact_phone' => $meta['clean_phone'],
            'pickup_address' => $meta['is_courier_pickup'] ? ($meta['full_address'] !== '' ? $meta['full_address'] : null) : null,
            'dropoff_address' => $shop->public_address ?: ($shop->address ?? trim(implode(', ', array_filter([$shop->area, $shop->city ?: $meta['customer_city']])))),
            'checkup_fee' => $serviceCharge,
            'commission_amount' => $serviceCharge,
            'quoted_final_amount' => $totalAmount,
            'voucher_id' => $appliedVoucherId,
            'voucher_code' => $appliedVoucherCode,
            'discount_amount' => $discountAmount,
            'scheduled_pickup_at' => $meta['scheduled_pickup_at'],
        ]);
    }

    private function computeMaxOrderWarrantyDays(array $cart): int
    {
        return collect($cart)->map(function ($it) {
            if (array_key_exists('has_warranty', $it) && !$it['has_warranty']) {
                return 0;
            }
            if (isset($it['warranty_days']) && is_numeric($it['warranty_days'])) {
                return max(0, (int) $it['warranty_days']);
            }
            return max(0, ((int) ($it['warranty_months'] ?? 0)) * 30);
        })->max() ?: 0;
    }

    private function dispatchOrderNotifications(
        User $user,
        RepairShop $shop,
        RepairRequest $req,
        ?Order $orderRecord,
        ?Tracking $trackingRecord,
        array $meta,
        float $totalAmount
    ): void {
        if (!Schema::hasTable('user_notifications')) {
            return;
        }

        $isVendorBuyer = $user->role === 'vendor';
        $isPureSparePartOrder = $meta['is_pure_spare_part'];
        $hub = app(NotificationHubService::class);

        if ($shop->vendorProfile?->user) {
            $actionNote = $meta['has_pending_install_quote']
                ? 'Installation quote per quantity requested by customer.'
                : ($isPureSparePartOrder
                    ? ($meta['is_courier_return'] ? 'Confirm stock and pack for courier delivery.' : 'Confirm stock and prepare for store pickup.')
                    : ($meta['is_courier_pickup'] ? 'Review and confirm courier pickup.' : 'Review and confirm in-shop walk-in booking.'));

            $hub->notify($shop->vendorProfile->user, [
                'type' => $isVendorBuyer ? 'vendor_b2b_order_received' : 'direct_order_new',
                'source_key' => $isVendorBuyer ? 'vendor_b2b_incoming' : 'incoming_orders',
                'source_label' => $isVendorBuyer ? 'Vendor Orders Received' : 'Incoming Orders',
                'order_id' => $orderRecord?->id,
                'tracking_id' => $trackingRecord?->id,
                'severity' => 'info',
                'title' => $isVendorBuyer
                    ? "Vendor Bulk Order #{$req->id}"
                    : ($meta['has_pending_install_quote']
                        ? "New Order #{$req->id} • Installation Quote Needed"
                        : ($isPureSparePartOrder ? "New Spare Parts Order #{$req->id}" : "New Direct Order #{$req->id}")),
                'message' => "{$user->name} " . ($isPureSparePartOrder ? 'ordered' : 'booked') . " {$meta['title']} (৳" . number_format($totalAmount, 0) . "). {$actionNote}",
                'action_url' => '/vendor/dashboard?tab=direct_orders',
            ]);
        }

        $hub->notify($user, [
            'type' => $isVendorBuyer ? 'vendor_bulk_order_placed' : 'direct_order_placed',
            'source_key' => $isVendorBuyer ? 'vendor_bulk_purchases' : 'orders',
            'source_label' => $isVendorBuyer ? 'Bulk Parts Purchases' : 'Orders & Quotes',
            'source_entity_type' => 'shop',
            'source_entity_id' => $shop->id,
            'order_id' => $orderRecord?->id,
            'tracking_id' => $trackingRecord?->id,
            'severity' => 'info',
            'title' => $isVendorBuyer ? "Bulk Parts Order #{$req->id} Placed" : "Order #{$req->id} Placed",
            'message' => "Placed with {$shop->name} for {$meta['title']} (৳" . number_format($totalAmount, 0) . ").",
            'action_url' => '/requests/' . $req->id . '/track',
            'meta' => ['shop_name' => $shop->name],
        ]);
    }
}
