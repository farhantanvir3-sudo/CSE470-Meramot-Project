<?php

namespace App\Http\Controllers;

use App\Models\DeliveryJob;
use App\Models\FinancialLedger;
use App\Models\Invoice;
use App\Models\IssuedWarranty;
use App\Models\Order;
use App\Models\RepairJob;
use App\Models\RepairRequest;
use App\Models\SparePartStockMovement;
use App\Models\Tracking;
use App\Models\User;
use App\Models\UserNotification;
use App\Models\VendorProfile;
use App\Services\BangladeshLocationResolver;
use App\Services\NotificationHubService;
use App\Services\OrderWorkflowResolver;
use App\Services\SparePartInventoryService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * ============================================================================
 * STATUS TRANSITION CONTROLLER (Supporting Feature R7 & Dual-Quote Flow)
 * ============================================================================
 * Assigned Member: Shanid Sajjatuz Islam [Student ID: 23201465]
 * Merged Lifecycle: Farhan Tanvir [22299179]
 *   - Supports Path A (Marketplace Quote 1 Bid Acceptance -> ASSIGNED + RepairJob)
 *   - Supports Path B (Direct Order Vendor Accept/Decline from PENDING)
 *   - Supports Quote 2 (Bench Diagnosis Approve -> REPAIRING / Decline -> RETURN_SCHEDULED)
 * ============================================================================
 */
class StatusTransitionController extends Controller
{
    private const POST_DISPATCH_STATUSES = [
        'PICKED_UP',
        'AT_SHOP',
        'DIAGNOSING',
        'WAITING_APPROVAL',
        'REPAIRING',
        'RETURN_SCHEDULED',
        'RETURNING',
        'RETURNED_TO_CUSTOMER',
        'COMPLETED',
    ];

    /**
     * Update repair request status with state-machine validation.
     * Route: POST /requests/{id}/update-status
     */
    public function updateStatus(Request $request, $id)
    {
        $user = $request->user();
        if (!$user) {
            abort(401, 'Authentication required.');
        }
        if ($user->isBanned()) {
            abort(403, 'Account restricted: banned accounts cannot modify orders.');
        }

        $validated = $request->validate([
            'status' => 'required|string|in:PENDING,BIDDING,ASSIGNED,PICKUP_SCHEDULED,PICKED_UP,AT_SHOP,DIAGNOSING,WAITING_APPROVAL,REPAIRING,READY_FOR_DISPATCH,READY_FOR_PICKUP,RETURN_SCHEDULED,OUT_FOR_DELIVERY,RETURNING,RETURNED_TO_CUSTOMER,COMPLETED,CANCELLED,REJECTED',
            'notes' => 'nullable|string|max:500',
        ]);

        $repairRequest = RepairRequest::with(['repairJob.shop', 'requestedShop', 'payments'])->findOrFail($id);
        $targetStatus = strtoupper($validated['status']);

        $isAdmin = $user->role === 'admin';
        $isCustomerOwner = $user->role === 'customer' && (int) $repairRequest->customer_id === (int) $user->id;
        $isVendorOwner = false;
        if ($user->role === 'vendor') {
            $vpId = (int) (VendorProfile::where('user_id', $user->id)->value('id') ?? 0);
            $jobShopVpId = (int) ($repairRequest->repairJob?->shop?->vendor_profile_id ?? 0);
            $reqShopVpId = (int) ($repairRequest->requestedShop?->vendor_profile_id ?? 0);
            $isVendorOwner = $vpId > 0 && ($jobShopVpId === $vpId || $reqShopVpId === $vpId);
        }

        if ($isCustomerOwner && !$isAdmin && !$isVendorOwner) {
            if ($targetStatus !== RepairRequest::STATUS_CANCELLED) {
                abort(403, 'Customers may only cancel their own requests and cannot transition orders to bench or completed states.');
            }
        } elseif (!$isAdmin && !$isVendorOwner) {
            abort(403, 'You are not authorized to modify this order\'s status.');
        }

        $previousStatus = $repairRequest->status;

        if ($repairRequest->transitionTo($targetStatus)) {
            if ($repairRequest->repairJob && in_array($targetStatus, [
                'PICKUP_SCHEDULED', 'PICKED_UP', 'AT_SHOP', 'DIAGNOSING',
                'WAITING_APPROVAL', 'REPAIRING', 'READY_FOR_DISPATCH', 'READY_FOR_PICKUP',
                'OUT_FOR_DELIVERY', 'RETURNING', 'COMPLETED', 'CANCELLED'
            ], true)) {
                $jobUpdates = ['status' => $targetStatus];
                if ($targetStatus === 'COMPLETED' && !$repairRequest->repairJob->completed_at) {
                    $jobUpdates['completed_at'] = now();
                }
                $repairRequest->repairJob->update($jobUpdates);

                if ($targetStatus === 'COMPLETED') {
                    VendorBranchController::settleCompletedJobFinancials(
                        $repairRequest->repairJob->fresh(['repairRequest', 'shop.vendorProfile'])
                    );
                }
            } elseif ($repairRequest->repairJob && in_array($targetStatus, ['RETURN_SCHEDULED', 'RETURNED_TO_CUSTOMER'], true)) {
                $repairRequest->repairJob->update([
                    'status' => $targetStatus === 'RETURN_SCHEDULED' ? 'READY_TO_RETURN' : 'COMPLETED',
                ]);
            }

            if ($targetStatus === 'CANCELLED') {
                $repairRequest->bids()->where('status', 'ACTIVE')->update(['status' => 'EXPIRED']);
                DeliveryJob::where('repair_request_id', $repairRequest->id)
                    ->whereNotIn('status', ['DELIVERED', 'CANCELLED'])
                    ->update(['status' => 'CANCELLED', 'cancellation_reason' => $validated['notes'] ?? 'Cancelled']);

                self::refundOrderPayments(
                    $repairRequest,
                    $validated['notes'] ?? 'Order cancelled',
                    $user->id
                );

                app(\App\Services\VoucherService::class)->releaseRedemptionForCancelledOrder($repairRequest);

                $restoreType = in_array(strtoupper((string) $previousStatus), self::POST_DISPATCH_STATUSES, true)
                    ? SparePartStockMovement::TYPE_RETURN_RESTORE
                    : SparePartStockMovement::TYPE_ORDER_CANCEL_RESTORE;
                app(SparePartInventoryService::class)->restoreForOrder(
                    $repairRequest,
                    $restoreType,
                    $validated['notes'] ?? 'Order cancelled',
                    $user->id
                );
            }

            $freshReq = $repairRequest->fresh();
            Order::syncFromRepairRequest($freshReq);
            Tracking::recordEvent($freshReq, $targetStatus, OrderWorkflowResolver::stageLabel($freshReq, $targetStatus), [
                'actor_user_id' => $user->id,
                'notes' => $validated['notes'] ?? null,
            ]);

            Log::info('Repair request status updated', [
                'request_id' => $repairRequest->id,
                'old_status' => $previousStatus,
                'new_status' => $targetStatus,
                'notes' => $validated['notes'] ?? null,
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Status updated successfully',
                'new_status' => $targetStatus,
            ]);
        }

        return response()->json([
            'success' => false,
            'message' => 'Invalid status transition from ' . $previousStatus . ' to ' . $targetStatus,
        ], 400);
    }

    /**
     * Get available transitions for current status.
     * Route: GET /requests/{id}/available-transitions
     */
    public function getAvailableTransitions(Request $request, $id)
    {
        $user = $request->user();
        if (!$user) {
            return response()->json(['message' => 'Authentication required.'], 401);
        }

        $repairRequest = RepairRequest::with([
            'repairJob.shop',
            'requestedShop',
            'deliveryJobs.deliveryAgent',
            'bids.shop',
        ])->findOrFail($id);

        $isAdmin = $user->role === 'admin';
        $isCustomerOwner = (int) $repairRequest->customer_id === (int) $user->id;
        $isVendorOwner = false;
        if ($user->role === 'vendor') {
            $vpId = (int) (VendorProfile::where('user_id', $user->id)->value('id') ?? 0);
            if ($vpId > 0) {
                $isAssignedVendor = $vpId === (int) ($repairRequest->repairJob?->shop?->vendor_profile_id ?? 0)
                    || $vpId === (int) ($repairRequest->requestedShop?->vendor_profile_id ?? 0);
                $isBiddingVendor = in_array(strtoupper((string) $repairRequest->status), ['PENDING', 'BIDDING'], true)
                    && $repairRequest->bids->contains(fn ($b) => (int) ($b->shop?->vendor_profile_id ?? 0) === $vpId);
                $isVendorOwner = $isAssignedVendor || $isBiddingVendor;
            }
        }
        $isAssignedRider = $repairRequest->deliveryJobs->contains(
            fn ($dj) => (int) ($dj->deliveryAgent?->user_id ?? 0) === (int) $user->id
        );

        if (!$isAdmin && !$isCustomerOwner && !$isVendorOwner && !$isAssignedRider) {
            return response()->json(['message' => 'You are not authorized to view transitions for this order.'], 403);
        }

        $currentStatus = strtoupper($repairRequest->status ?? 'PENDING');

        return response()->json([
            'current_status' => $currentStatus,
            'available_transitions' => RepairRequest::$validTransitions[$currentStatus] ?? [],
        ]);
    }

    /**
     * Accept Quote 1 (Marketplace Bid) -> transition to ASSIGNED + create RepairJob + DeliveryJob (if pickup_dropoff).
     * Route: POST /requests/{id}/accept-bid
     */
    public function acceptBid(Request $request, $id)
    {
        $user = $request->user();
        if (!$user) {
            return $request->expectsJson()
                ? response()->json(['message' => 'Authentication required.'], 401)
                : redirect()->guest(route('login'))->with('warning', 'Please sign in to accept a quote.');
        }
        if ($user->isBanned()) {
            abort(403, 'Account restricted: banned accounts cannot accept repair quotes.');
        }

        $validated = $request->validate([
            'bid_id' => 'required|integer|exists:bids,id',
        ]);

        $repairRequest = RepairRequest::findOrFail($id);

        if ($user->role !== 'customer' || (int) $repairRequest->customer_id !== (int) $user->id) {
            abort(403, 'You are not authorized to accept bids on this repair request.');
        }

        if (!in_array(strtoupper((string) $repairRequest->status), ['PENDING', 'BIDDING'], true)) {
            return redirect()
                ->route('requests.track', $repairRequest->id)
                ->with('error', 'A bid has already been accepted or this request is no longer open for bidding.');
        }

        $bid = $repairRequest->bids()->with('shop.vendorProfile.user')->findOrFail($validated['bid_id']);

        DB::transaction(function () use ($repairRequest, $bid) {
            $shopAddress = $bid->shop?->address ?: (($bid->shop?->area ?: 'Banani') . ', ' . ($bid->shop?->city ?: 'Dhaka'));

            $repairRequest->update([
                'selected_bid_id' => $bid->id,
                'requested_shop_id' => $repairRequest->requested_shop_id ?? $bid->shop_id,
                'quoted_final_amount' => $bid->proposed_cost,
                'dropoff_address' => $repairRequest->dropoff_address ?: $shopAddress,
                'approved_at' => now(),
            ]);

            $repairRequest->transitionTo(RepairRequest::STATUS_ASSIGNED);

            $bid->update(['status' => 'ACCEPTED']);

            $repairRequest->bids()
                ->where('id', '!=', $bid->id)
                ->where('status', 'ACTIVE')
                ->update(['status' => 'DECLINED']);

            $job = RepairJob::updateOrCreate(
                ['repair_request_id' => $repairRequest->id],
                [
                    'shop_id' => $bid->shop_id,
                    'accepted_bid_id' => $bid->id,
                    'status' => 'CREATED',
                    'parts_cost' => $bid->parts_cost,
                    'labor_cost' => $bid->labor_cost,
                    'parts_items' => $bid->resolvedPartsItems(),
                    'has_warranty' => $bid->hasWarrantyCoverage(),
                    'warranty_days' => $bid->resolvedWarrantyDays(),
                    'final_quoted_amount' => $bid->proposed_cost,
                    'final_quote_items' => $bid->buildFinalQuoteItems(),
                ]
            );

            $hasPickupCourier = $repairRequest->fresh()->hasPickupCourierLeg();
            if ($hasPickupCourier) {
                $this->ensureCourierDeliveryJob($repairRequest->fresh(), $job, 'TO_SHOP');
            }
        });

        $requiresCourier = $repairRequest->fresh()->hasPickupCourierLeg();
        $orderRecord = Order::syncFromRepairRequest($repairRequest->fresh());
        $trackingRecord = Tracking::recordEvent($repairRequest->fresh(), 'ASSIGNED', 'Estimate accepted', [
            'actor_user_id' => $request->user()?->id,
            'location_text' => $bid->shop?->area ?: $bid->shop?->city,
        ]);

        if ($bid->shop?->vendorProfile?->user) {
            app(\App\Services\MultiChannelNotificationService::class)->notifyUser(
                user: $bid->shop->vendorProfile->user,
                eventType: 'BID_ACCEPTED',
                title: "Your Quote Won Request #{$repairRequest->id}",
                message: $requiresCourier
                    ? "Customer accepted your ৳" . number_format((float) $bid->proposed_cost, 0) . " estimate for {$repairRequest->title}. Courier pickup has been queued."
                    : "Customer accepted your ৳" . number_format((float) $bid->proposed_cost, 0) . " estimate for {$repairRequest->title} (In-Shop Walk-In). Customer will visit the workshop directly.",
                actionUrl: '/vendor/dashboard?tab=assigned_jobs',
                repairRequestId: $repairRequest->id,
                severity: 'info',
                sourceKey: 'incoming_orders',
                sourceLabel: 'Incoming Orders',
                orderId: $orderRecord?->id,
                trackingId: $trackingRecord?->id
            );
        }

        return redirect()
            ->route('requests.track', $repairRequest->id)
            ->with(
                'success',
                $requiresCourier
                    ? 'Initial estimate accepted. The workshop has been assigned and courier pickup is ready.'
                    : 'Initial estimate accepted. Bring your device directly to the workshop and pay securely via Meramot.'
            );
    }

    /**
     * Vendor responds to a Direct-Order cart booking (`PENDING` -> `ASSIGNED` or `REJECTED`).
     * Route: POST /vendor/direct-orders/{id}/respond
     */
    public function respondToDirectOrder(Request $request, $id)
    {
        $validated = $request->validate([
            'decision' => 'required|in:accept,decline',
            'reason' => 'nullable|string|max:500',
        ]);

        $repairRequest = RepairRequest::with(['repairJob', 'payments', 'requestedShop'])->findOrFail($id);

        $user = $request->user();
        $isAdmin = $user && $user->role === 'admin';
        $isVendorOwner = false;
        if ($user && $user->role === 'vendor') {
            $vp = VendorProfile::where('user_id', $user->id)->first();
            $isVendorOwner = $vp && $repairRequest->requestedShop && (int) $repairRequest->requestedShop->vendor_profile_id === (int) $vp->id;
        }
        if (!$isAdmin && !$isVendorOwner) {
            abort(403, 'You are not authorized to respond to direct orders for this workshop.');
        }

        if ($validated['decision'] === 'accept') {
            $quoteItems = is_array($repairRequest->repairJob?->final_quote_items)
                ? $repairRequest->repairJob->final_quote_items
                : [];
            $installSummary = \App\Services\OrderPricingEngine::summarizeQuoteItemsInstallation($quoteItems);
            if ($installSummary['installation_quote_status'] === 'REQUESTED') {
                return back()->with('error', 'Submit an installation quote price per unit (or mark installation unavailable) before confirming this order.');
            }
            if (in_array($installSummary['installation_quote_status'], ['QUOTED', 'UNAVAILABLE'], true)) {
                return back()->with('error', 'Awaiting customer confirmation on the installation quote update.');
            }

            $repairRequest->transitionTo(RepairRequest::STATUS_ASSIGNED);
            $repairRequest->update(['approved_at' => now()]);
            if ($repairRequest->repairJob) {
                $repairRequest->repairJob->update([
                    'status' => 'CREATED',
                    'started_at' => now(),
                ]);
                $job = $repairRequest->repairJob;
            } elseif ($repairRequest->requested_shop_id) {
                $job = RepairJob::create([
                    'repair_request_id' => $repairRequest->id,
                    'shop_id' => $repairRequest->requested_shop_id,
                    'status' => 'CREATED',
                    'final_quoted_amount' => $repairRequest->quoted_final_amount,
                    'started_at' => now(),
                ]);
            } else {
                $job = null;
            }

            $freshRequest = $repairRequest->fresh(['repairJob', 'requestedShop', 'payments']);
            $pickupMethod = $freshRequest ? $freshRequest->resolvedPickupMethod() : $repairRequest->resolvedPickupMethod();
            $hasPickupCourier = $freshRequest ? $freshRequest->hasPickupCourierLeg() : $repairRequest->hasPickupCourierLeg();
            $hasReturnCourier = $freshRequest ? $freshRequest->hasReturnCourierLeg() : $repairRequest->hasReturnCourierLeg();
            $isPureSparePart = $freshRequest ? $freshRequest->isPureSparePartOrder() : $repairRequest->isPureSparePartOrder();

            if ($job && $hasPickupCourier) {
                $this->ensureCourierDeliveryJob($freshRequest ?? $repairRequest, $job, 'TO_SHOP');
            } elseif ($job && $pickupMethod === 'NONE' && $hasReturnCourier) {
                // Spare parts only (no device drop-off leg): queue direct Vendor -> Customer delivery
                $deliveryJob = app(\App\Services\DeliveryLifecycleService::class)->ensureDeliveryJob(
                    $freshRequest ?? $repairRequest,
                    $job,
                    'TO_CUSTOMER'
                );
                if (Schema::hasColumn('delivery_jobs', 'shipment_purpose') && empty($deliveryJob->shipment_purpose)) {
                    $deliveryJob->update(['shipment_purpose' => $isPureSparePart ? 'PARTS_DELIVERY' : 'DEVICE_RETURN']);
                }
            }

            $orderRecord = Order::syncFromRepairRequest($freshRequest ?? $repairRequest);
            $timelineDesc = OrderWorkflowResolver::stageLabel($freshRequest ?? $repairRequest, 'ASSIGNED');
            $trackingRecord = Tracking::recordEvent(
                $freshRequest ?? $repairRequest,
                'ASSIGNED',
                $timelineDesc,
                ['actor_user_id' => $user?->id]
            );

            if ($repairRequest->customer_id && Schema::hasTable('user_notifications')) {
                $buyer = User::find($repairRequest->customer_id);
                $shopTitle = $repairRequest->requestedShop?->name ?? ($isPureSparePart ? 'The store' : 'The workshop');
                if ($buyer) {
                    $isVendorBuyer = $buyer->role === 'vendor';
                    if ($isPureSparePart) {
                        $custMsg = $hasReturnCourier
                            ? "{$shopTitle} confirmed your spare parts order and queued courier delivery."
                            : "{$shopTitle} confirmed your spare parts order for store counter pickup.";
                    } else {
                        $custMsg = $hasPickupCourier
                            ? "{$shopTitle} confirmed your booking and queued courier pickup."
                            : "{$shopTitle} confirmed your booking. Drop off your device at the workshop.";
                    }
                    app(NotificationHubService::class)->notify($buyer, [
                        'type' => $isVendorBuyer ? 'vendor_bulk_order_update' : 'direct_order_accepted',
                        'source_key' => $isVendorBuyer ? 'vendor_bulk_purchases' : 'orders',
                        'source_label' => $isVendorBuyer ? 'Bulk Parts Purchases' : 'Orders & Quotes',
                        'source_entity_type' => $repairRequest->requested_shop_id ? 'shop' : null,
                        'source_entity_id' => $repairRequest->requested_shop_id,
                        'order_id' => $orderRecord?->id,
                        'tracking_id' => $trackingRecord?->id,
                        'severity' => 'info',
                        'title' => "Order #{$repairRequest->id} Confirmed",
                        'message' => $custMsg,
                        'action_url' => '/requests/' . $repairRequest->id . '/track',
                        'meta' => ['shop_name' => $shopTitle],
                    ]);
                }
            }

            $flashMsg = $isPureSparePart
                ? ($hasReturnCourier
                    ? "Spare parts order #{$repairRequest->id} confirmed and queued for courier delivery."
                    : "Spare parts order #{$repairRequest->id} confirmed for store pickup.")
                : ($hasPickupCourier
                    ? "Booking #{$repairRequest->id} confirmed and queued for courier pickup."
                    : "Booking #{$repairRequest->id} confirmed for in-shop handover.");

            return back()->with('success', $flashMsg);
        }

        // Vendor declined: transition PENDING -> REJECTED & auto-refund paid/authorized transactions
        $repairRequest->transitionTo(RepairRequest::STATUS_REJECTED);
        $repairRequest->update(['rejected_at' => now()]);
        if ($repairRequest->repairJob) {
            $repairRequest->repairJob->update(['status' => 'CANCELLED']);
        }
        self::refundOrderPayments($repairRequest, $validated['reason'] ?? 'Declined by workshop', $user?->id);
        DeliveryJob::where('repair_request_id', $repairRequest->id)
            ->whereNotIn('status', ['DELIVERED', 'CANCELLED'])
            ->update(['status' => 'CANCELLED', 'cancellation_reason' => 'Declined by workshop']);

        app(SparePartInventoryService::class)->restoreForOrder(
            $repairRequest,
            SparePartStockMovement::TYPE_ORDER_CANCEL_RESTORE,
            $validated['reason'] ?? 'Declined by workshop',
            $user?->id
        );

        app(\App\Services\VoucherService::class)->releaseRedemptionForCancelledOrder($repairRequest);

        $freshDeclined = $repairRequest->fresh();
        $orderRecord = Order::syncFromRepairRequest($freshDeclined);
        $trackingRecord = Tracking::recordEvent($freshDeclined, 'REJECTED', OrderWorkflowResolver::stageLabel($freshDeclined, 'REJECTED'), [
            'actor_user_id' => $user?->id,
            'notes' => $validated['reason'] ?? null,
        ]);

        if ($repairRequest->customer_id && Schema::hasTable('user_notifications')) {
            $reasonSuffix = !empty($validated['reason'])
                ? ' Reason: ' . trim((string) $validated['reason']) . '.'
                : '';
            $buyer = User::find($repairRequest->customer_id);
            $isPureSparePart = $freshDeclined->isPureSparePartOrder();
            $shopTitle = $repairRequest->requestedShop?->name ?? ($isPureSparePart ? 'The store' : 'The workshop');

            if ($buyer) {
                $isVendorBuyer = $buyer->role === 'vendor';
                app(NotificationHubService::class)->notify($buyer, [
                    'type' => $isVendorBuyer ? 'vendor_bulk_order_update' : 'direct_order_declined',
                    'source_key' => $isVendorBuyer ? 'vendor_bulk_purchases' : 'orders',
                    'source_label' => $isVendorBuyer ? 'Bulk Parts Purchases' : 'Orders & Quotes',
                    'source_entity_type' => $repairRequest->requested_shop_id ? 'shop' : null,
                    'source_entity_id' => $repairRequest->requested_shop_id,
                    'order_id' => $orderRecord?->id,
                    'tracking_id' => $trackingRecord?->id,
                    'severity' => 'warning',
                    'title' => ($isPureSparePart ? "Order #{$repairRequest->id} Declined" : "Direct Order #{$repairRequest->id} Declined"),
                    'message' => "{$shopTitle} could not accept this order.{$reasonSuffix} Any payment hold has been refunded.",
                    'action_url' => '/requests/' . $repairRequest->id . '/track',
                    'meta' => ['shop_name' => $shopTitle],
                ]);
            }
        }

        return back()->with('success', "Direct Order #{$repairRequest->id} declined and any payment hold refunded.");
    }

    /**
     * Vendor responds to a requested spare-part installation quote with a per-quantity rate
     * (or declines installation while keeping the part order open for customer choice).
     * Route: POST /vendor/direct-orders/{id}/installation-quote
     */
    public function submitInstallationQuote(Request $request, $id)
    {
        $validated = $request->validate([
            'quote_action' => 'required|in:quote,unavailable',
            'fee_per_unit' => 'nullable|numeric|min:1|max:100000',
            'item_fees' => 'nullable|array',
            'item_fees.*' => 'nullable|numeric|min:1|max:100000',
            'note' => 'nullable|string|max:400',
        ]);

        $repairRequest = RepairRequest::with(['repairJob', 'customer', 'requestedShop.vendorProfile'])->findOrFail($id);

        $user = $request->user();
        $isAdmin = $user && $user->role === 'admin';
        $isVendorOwner = false;
        if ($user && $user->role === 'vendor') {
            $vp = VendorProfile::where('user_id', $user->id)->first();
            $isVendorOwner = $vp && $repairRequest->requestedShop && (int) $repairRequest->requestedShop->vendor_profile_id === (int) $vp->id;
        }
        if (!$isAdmin && !$isVendorOwner) {
            abort(403, 'You are not authorized to quote installation for this workshop.');
        }

        if ($repairRequest->status !== RepairRequest::STATUS_PENDING || !$repairRequest->repairJob) {
            return $request->expectsJson()
                ? response()->json(['status' => 'error', 'message' => 'This order is no longer awaiting an installation quote.'], 422)
                : back()->with('error', 'This order is no longer awaiting an installation quote.');
        }

        $isQuote = $validated['quote_action'] === 'quote';
        $itemFeesInput = is_array($validated['item_fees'] ?? null) ? $validated['item_fees'] : [];
        $hasPerItemFees = false;
        foreach ($itemFeesInput as $val) {
            if ($val !== null && $val !== '' && (float) $val > 0) {
                $hasPerItemFees = true;
                break;
            }
        }
        $fallbackFeePerUnit = ($validated['fee_per_unit'] ?? null) !== null && (float) $validated['fee_per_unit'] > 0
            ? round((float) $validated['fee_per_unit'], 2)
            : null;

        if ($isQuote && !$hasPerItemFees && $fallbackFeePerUnit === null) {
            throw ValidationException::withMessages([
                'fee_per_unit' => 'Please enter a valid installation fee per unit.',
            ]);
        }

        $items = is_array($repairRequest->repairJob->final_quote_items)
            ? $repairRequest->repairJob->final_quote_items
            : [];

        $note = trim((string) ($validated['note'] ?? '')) ?: null;

        $matched = 0;
        $totalInstallQty = 0;
        $totalQuotedInstall = 0.0;
        $displayUnitFee = $fallbackFeePerUnit;
        foreach ($items as $idx => &$item) {
            if (!is_array($item)) {
                continue;
            }
            $qStatus = strtoupper(trim((string) ($item['installation_quote_status'] ?? '')));
            $needsQuote = in_array($qStatus, ['REQUESTED', 'QUOTED'], true)
                || (!empty($item['include_installation']) && ($item['installation_mode'] ?? '') === 'QUOTE_REQUIRED');

            if (!$needsQuote) {
                continue;
            }

            $matched++;
            $qty = max(1, (int) ($item['quantity'] ?? 1));
            $totalInstallQty += $qty;
            if ($isQuote) {
                $itemKey = (string) ($item['spare_part_id'] ?? $item['id'] ?? $idx);
                $rawItemFee = $itemFeesInput[$idx]
                    ?? $itemFeesInput[(string) $idx]
                    ?? $itemFeesInput[$itemKey]
                    ?? null;
                $resolvedUnitFee = ($rawItemFee !== null && $rawItemFee !== '' && (float) $rawItemFee > 0)
                    ? round((float) $rawItemFee, 2)
                    : $fallbackFeePerUnit;
                if ($resolvedUnitFee === null || $resolvedUnitFee <= 0) {
                    throw ValidationException::withMessages([
                        'fee_per_unit' => 'Please enter a valid installation fee for every requested item.',
                    ]);
                }
                $displayUnitFee = $displayUnitFee ?? $resolvedUnitFee;
                $totalQuotedInstall = round($totalQuotedInstall + ($resolvedUnitFee * $qty), 2);
                $item['installation_quote_status'] = 'QUOTED';
                $item['quoted_installation_fee_per_unit'] = $resolvedUnitFee;
                $item['installation_quote_note'] = $note;
            } else {
                $item['installation_quote_status'] = 'UNAVAILABLE';
                $item['quoted_installation_fee_per_unit'] = null;
                $item['installation_quote_note'] = $note;
            }
        }
        unset($item);

        if ($matched === 0) {
            return $request->expectsJson()
                ? response()->json(['status' => 'error', 'message' => 'No items on this order are pending an installation quote.'], 422)
                : back()->with('error', 'No items on this order are pending an installation quote.');
        }

        $repairRequest->repairJob->update(['final_quote_items' => $items]);

        $freshRequest = $repairRequest->fresh(['repairJob', 'customer', 'requestedShop']);
        $orderRecord = Order::syncFromRepairRequest($freshRequest);
        $shopTitle = $freshRequest->requestedShop?->name ?? 'The workshop';
        $feeSummaryLabel = $hasPerItemFees && $matched > 1
            ? '৳' . number_format($totalQuotedInstall, 0) . ' total'
            : '৳' . number_format((float) ($displayUnitFee ?? 0), 0) . '/unit';

        $trackingEvent = $isQuote ? 'INSTALLATION_QUOTED' : 'INSTALLATION_UNAVAILABLE';
        $trackingDesc = $isQuote
            ? "{$shopTitle} quoted {$feeSummaryLabel} for installation"
            : "{$shopTitle} noted installation is unavailable";

        $trackingRecord = Tracking::recordEvent($freshRequest, $trackingEvent, $trackingDesc, [
            'actor_user_id' => $user?->id,
            'notes' => $note,
        ]);

        if ($freshRequest->customer && Schema::hasTable('user_notifications')) {
            $noteSuffix = $note ? " Note: {$note}" : '';
            $custTitle = $isQuote
                ? "Order #{$freshRequest->id} Update: Installation Quote Ready"
                : "Order #{$freshRequest->id} Update: Installation Unavailable";
            $custMsg = $isQuote
                ? "{$shopTitle} quoted {$feeSummaryLabel} (৳" . number_format($totalQuotedInstall, 0) . " total) for installation. Choose to proceed with or without the installation quote.{$noteSuffix}"
                : "{$shopTitle} does not offer installation for this item. Choose to proceed without installation (part-only) or cancel.{$noteSuffix}";

            app(NotificationHubService::class)->notify($freshRequest->customer, [
                'type' => 'INSTALLATION_QUOTE_UPDATED',
                'source_key' => 'orders',
                'source_label' => 'Orders & Quotes',
                'source_entity_type' => $freshRequest->requested_shop_id ? 'shop' : null,
                'source_entity_id' => $freshRequest->requested_shop_id,
                'order_id' => $orderRecord?->id,
                'tracking_id' => $trackingRecord?->id,
                'severity' => $isQuote ? 'info' : 'warning',
                'title' => $custTitle,
                'message' => $custMsg,
                'action_url' => '/requests/' . $freshRequest->id . '/track',
                'meta' => [
                    'shop_name' => $shopTitle,
                    'fee_per_unit' => $displayUnitFee,
                    'total_installation_fee' => $totalQuotedInstall,
                    'quote_action' => $validated['quote_action'],
                ],
            ]);
        }

        $flash = $isQuote
            ? "Sent {$feeSummaryLabel} installation quote for Order #{$freshRequest->id}. Customer notified."
            : "Notified customer that installation is unavailable on Order #{$freshRequest->id}.";

        if ($request->expectsJson()) {
            return response()->json(['status' => 'success', 'message' => $flash]);
        }

        return back()->with('success', $flash);
    }

    /**
     * Customer responds to Quote 2 (Final Bench Diagnosis during WAITING_APPROVAL).
     * Approve -> REPAIRING | Decline -> RETURN_SCHEDULED (device returned to customer).
     * Route: POST /requests/{id}/respond-final-quote
     */
    public function respondToFinalQuote(Request $request, $id)
    {
        $user = $request->user();
        if (!$user) {
            return $request->expectsJson()
                ? response()->json(['message' => 'Authentication required.'], 401)
                : redirect()->guest(route('login'))->with('warning', 'Please sign in to respond to this quote.');
        }
        if ($user->isBanned()) {
            abort(403, 'Account restricted: banned accounts cannot respond to quotes.');
        }

        $validated = $request->validate([
            'decision' => 'required|in:approve,accept,decline',
        ]);

        $repairRequest = RepairRequest::with('repairJob.shop.vendorProfile.user')->findOrFail($id);

        if ($user->role !== 'customer' || (int) $repairRequest->customer_id !== (int) $user->id) {
            abort(403, 'You are not authorized to respond to quotes on this repair request.');
        }

        if (in_array($validated['decision'], ['approve', 'accept'], true)) {
            if ($repairRequest->transitionTo(RepairRequest::STATUS_REPAIRING)) {
                $finalAmount = $repairRequest->repairJob?->final_quoted_amount ?? $repairRequest->quoted_final_amount;
                if ($finalAmount !== null) {
                    $repairRequest->update(['quoted_final_amount' => $finalAmount]);
                }
                if ($repairRequest->repairJob) {
                    $repairRequest->repairJob->update([
                        'customer_approved' => true,
                        'status' => 'REPAIRING',
                        'started_at' => $repairRequest->repairJob->started_at ?? now(),
                    ]);
                }
                $orderRecord = Order::syncFromRepairRequest($repairRequest->fresh());
                $trackingRecord = Tracking::recordEvent($repairRequest->fresh(), 'REPAIRING', 'Final quote approved — repair started', [
                    'actor_user_id' => $request->user()?->id,
                ]);
                if ($repairRequest->repairJob?->shop?->vendorProfile?->user) {
                    app(\App\Services\MultiChannelNotificationService::class)->notifyUser(
                        user: $repairRequest->repairJob->shop->vendorProfile->user,
                        eventType: 'FINAL_QUOTE_APPROVED',
                        title: "Final Quote Approved (#{$repairRequest->id})",
                        message: "Customer approved the final bench quote of ৳" . number_format((float) ($finalAmount ?? 0), 0) . ". Proceed with repair.",
                        actionUrl: '/vendor/dashboard?tab=assigned_jobs',
                        repairRequestId: $repairRequest->id,
                        sourceKey: 'incoming_orders',
                        sourceLabel: 'Incoming Orders',
                        orderId: $orderRecord?->id,
                        trackingId: $trackingRecord?->id
                    );
                }
                return redirect()
                    ->route('requests.track', $repairRequest->id)
                    ->with('success', 'Final diagnostic quote approved. Workshop repair is now underway.');
            }
        } else {
            if ($repairRequest->transitionTo(RepairRequest::STATUS_RETURN_SCHEDULED)) {
                $requiresCourier = $repairRequest->hasReturnCourierLeg();
                if ($repairRequest->repairJob) {
                    $repairRequest->repairJob->update([
                        'customer_approved' => false,
                        'status' => 'READY_TO_RETURN',
                    ]);
                    if ($requiresCourier) {
                        $this->ensureCourierDeliveryJob($repairRequest->fresh(), $repairRequest->repairJob, 'TO_CUSTOMER');
                    }
                }
                app(SparePartInventoryService::class)->restoreForOrder(
                    $repairRequest,
                    SparePartStockMovement::TYPE_RETURN_RESTORE,
                    'Final quote declined — returned',
                    $request->user()?->id
                );
                $orderRecord = Order::syncFromRepairRequest($repairRequest->fresh());
                $trackingRecord = Tracking::recordEvent($repairRequest->fresh(), 'RETURN_SCHEDULED', 'Final quote declined — return queued', [
                    'actor_user_id' => $request->user()?->id,
                ]);
                if ($repairRequest->repairJob?->shop?->vendorProfile?->user) {
                    app(NotificationHubService::class)->notify($repairRequest->repairJob->shop->vendorProfile->user, [
                        'type' => 'FINAL_QUOTE_DECLINED',
                        'source_key' => 'incoming_orders',
                        'source_label' => 'Incoming Orders',
                        'order_id' => $orderRecord?->id,
                        'tracking_id' => $trackingRecord?->id,
                        'severity' => 'warning',
                        'title' => "Final Quote Declined (#{$repairRequest->id})",
                        'message' => 'Customer declined the final diagnostic quote and requested device return.',
                        'action_url' => '/vendor/dashboard?tab=assigned_jobs',
                    ]);
                }
                return redirect()
                    ->route('requests.track', $repairRequest->id)
                    ->with(
                        'success',
                        $requiresCourier
                            ? 'Final diagnosis quote declined. Return courier has been scheduled to bring your device back.'
                            : 'Final diagnosis quote declined. Your device is ready for in-shop collection.'
                    );
            }
        }

        return redirect()
            ->route('requests.track', $repairRequest->id)
            ->with('error', 'Final quote action is not available in the current status.');
    }

    /**
     * Customer responds to a spare-part installation quote update (`with_quote` vs `without_quote`).
     * Route: POST /requests/{id}/respond-installation-quote
     */
    public function respondToInstallationQuote(Request $request, $id)
    {
        $user = $request->user();
        if (!$user) {
            return $request->expectsJson()
                ? response()->json(['message' => 'Authentication required.'], 401)
                : redirect()->guest(route('login'))->with('warning', 'Please sign in to respond to this order update.');
        }
        if ($user->isBanned()) {
            abort(403, 'Account restricted: banned accounts cannot modify orders.');
        }

        $validated = $request->validate([
            'decision' => 'required|in:with_quote,without_quote',
            'part_only_return_method' => 'nullable|in:COURIER,IN_SHOP',
            'delivery_address' => 'nullable|string|max:500',
        ]);

        $repairRequest = RepairRequest::with([
            'repairJob',
            'payments',
            'requestedShop.vendorProfile.user',
            'customer',
        ])->findOrFail($id);

        if ($user->role !== 'customer' || (int) $repairRequest->customer_id !== (int) $user->id) {
            abort(403, 'You are not authorized to respond to updates on this order.');
        }

        $job = $repairRequest->repairJob;
        if (!$job || !is_array($job->final_quote_items) || empty($job->final_quote_items)) {
            return back()->with('error', 'No order items found for this installation quote update.');
        }

        $items = $job->final_quote_items;
        $summaryBefore = \App\Services\OrderPricingEngine::summarizeQuoteItemsInstallation($items);
        $decision = $validated['decision'];

        if ($decision === 'with_quote' && $summaryBefore['installation_quote_status'] !== 'QUOTED') {
            return back()->with('error', 'No active workshop installation quote is ready for acceptance.');
        }
        if ($decision === 'without_quote' && !in_array($summaryBefore['installation_quote_status'], ['REQUESTED', 'QUOTED', 'UNAVAILABLE'], true)) {
            return back()->with('error', 'This order is no longer pending an installation decision.');
        }

        $shop = $repairRequest->requestedShop;
        $priorBreakdown = \App\Services\OrderPricingEngine::forRepairRequest($repairRequest);
        $ratePct = (float) ($priorBreakdown['platform_fee_rate_pct'] ?? ServicePackageController::resolveCommissionRatePct($shop));
        $vendorAlreadyResponded = in_array($summaryBefore['installation_quote_status'], ['QUOTED', 'UNAVAILABLE'], true);
        $quotedFeeSummary = 0.0;
        $effectiveCustomerAddress = '';

        if ($decision === 'with_quote') {
            foreach ($items as &$item) {
                if (!is_array($item)) {
                    continue;
                }
                if (strtoupper(trim((string) ($item['installation_quote_status'] ?? ''))) === 'QUOTED') {
                    $quotedPerUnit = round(max(0.0, (float) ($item['quoted_installation_fee_per_unit'] ?? 0)), 2);
                    if ($quotedPerUnit <= 0) {
                        return back()->with('error', 'Quoted installation fee per quantity is missing.');
                    }
                    $partUnit = round(max(0.0, (float) ($item['part_unit_price'] ?? $item['price'] ?? 0)), 2);
                    $baseTitle = trim((string) ($item['base_title'] ?? preg_replace('/\s*\+\s*Workshop Installation$/i', '', (string) ($item['title'] ?? 'Spare Part'))));
                    $item['base_title'] = $baseTitle;
                    $item['part_unit_price'] = $partUnit;
                    $item['include_installation'] = true;
                    $item['installation_mode'] = 'FIXED';
                    $item['installation_fee_per_unit'] = $quotedPerUnit;
                    $item['installation_quote_status'] = 'ACCEPTED';
                    $item['price'] = round($partUnit + $quotedPerUnit, 2);
                    $item['title'] = $baseTitle . ' + Workshop Installation';
                    $quotedFeeSummary = $quotedPerUnit;
                }
            }
            unset($item);

            $pickupMethod = $repairRequest->resolvedPickupMethod();
            $returnMethod = $repairRequest->resolvedReturnMethod();
            $pickupFee = (float) ($repairRequest->pickup_fee ?? 0);
            $returnFee = (float) ($repairRequest->return_fee ?? 0);
            $logisticsTotal = round($pickupFee + $returnFee, 2);
        } else {
            foreach ($items as &$item) {
                if (!is_array($item)) {
                    continue;
                }
                $partUnit = round(max(0.0, (float) ($item['part_unit_price'] ?? $item['price'] ?? 0)), 2);
                $baseTitle = trim((string) ($item['base_title'] ?? preg_replace('/\s*\+\s*Workshop Installation$/i', '', (string) ($item['title'] ?? 'Spare Part'))));
                $item['base_title'] = $baseTitle;
                $item['part_unit_price'] = $partUnit;
                $item['include_installation'] = false;
                $item['installation_mode'] = 'NONE';
                $item['installation_fee_per_unit'] = 0.0;
                $item['installation_quote_status'] = 'SKIPPED';
                $item['price'] = $partUnit;
                $item['title'] = $baseTitle;
            }
            unset($item);

            $canStorePickup = $shop && !$shop->isPureSparePartsWholesaler() && $shop->supportsInShopRepair();
            $pickupMethod = \App\Services\OrderPricingEngine::METHOD_NONE;
            $prevReturn = $repairRequest->resolvedReturnMethod();
            $requestedPartReturn = strtoupper(trim((string) ($validated['part_only_return_method'] ?? '')));
            if ($requestedPartReturn === 'IN_SHOP' && $canStorePickup) {
                $returnMethod = \App\Services\OrderPricingEngine::METHOD_IN_SHOP;
            } elseif ($requestedPartReturn === 'COURIER') {
                $returnMethod = \App\Services\OrderPricingEngine::METHOD_COURIER;
            } else {
                $returnMethod = ($prevReturn === 'IN_SHOP' && $canStorePickup)
                    ? \App\Services\OrderPricingEngine::METHOD_IN_SHOP
                    : \App\Services\OrderPricingEngine::METHOD_COURIER;
            }
            $pickupFee = 0.00;
            $newDeliveryAddress = trim((string) ($validated['delivery_address'] ?? ''));
            $effectiveCustomerAddress = $newDeliveryAddress !== ''
                ? $newDeliveryAddress
                : trim((string) ($repairRequest->pickup_address ?? ''));

            if ($returnMethod === \App\Services\OrderPricingEngine::METHOD_COURIER) {
                if ($effectiveCustomerAddress === '') {
                    throw ValidationException::withMessages([
                        'delivery_address' => 'Please enter a delivery address for courier delivery of your spare parts.',
                    ]);
                }
                $deliveryTier = strtoupper(trim((string) ($repairRequest->delivery_type ?? 'REGULAR')));
                $deliveryType = $deliveryTier === 'EXPRESS' ? 'EXPRESS' : 'REGULAR';
                $custCityRaw = trim((string) ($request->user()?->city ?? $repairRequest->customer?->city ?? ''));
                $custAreaRaw = trim((string) ($request->user()?->area ?? $repairRequest->customer?->area ?? ''));
                $customerAddrForQuote = $effectiveCustomerAddress ?: trim((string) ($repairRequest->dropoff_address ?? ''));
                $inferredCity = $custCityRaw !== ''
                    ? BangladeshLocationResolver::normalizeCity($custCityRaw)
                    : (trim((string) ($repairRequest->pickup_address ?? '')) !== ''
                        ? BangladeshLocationResolver::normalizeCity($repairRequest->pickup_address)
                        : '');
                $customerLocForQuote = array_filter([
                    'city' => $inferredCity ?: null,
                    'area' => $custAreaRaw ?: null,
                    'address' => $customerAddrForQuote ?: null,
                ]);
                $spQuote = $shop
                    ? \App\Models\SparePartListing::calculateDeliveryQuote(
                        $shop,
                        $customerLocForQuote,
                        $deliveryType
                    )
                    : ['delivery_fee' => $deliveryType === 'EXPRESS' ? 150.0 : 80.0];
                $returnFee = round((float) ($spQuote['delivery_fee'] ?? 80.0), 2);
            } else {
                $returnFee = 0.00;
            }
            $logisticsTotal = round($pickupFee + $returnFee, 2);

            foreach ($items as &$legItem) {
                if (!is_array($legItem)) {
                    continue;
                }
                $legItem['pickup_method'] = $pickupMethod;
                $legItem['pickup_fee'] = $pickupFee;
                $legItem['return_method'] = $returnMethod;
                $legItem['return_fee'] = $returnFee;
                $legItem['delivery_fee'] = $logisticsTotal;
            }
            unset($legItem);
        }

        $newSummary = \App\Services\OrderPricingEngine::summarizeQuoteItemsInstallation($items);
        $newItemsSubtotal = round((float) $newSummary['parts_only_subtotal'] + (float) $newSummary['installation_subtotal'], 2);
        $newPlatformFee = $newItemsSubtotal > 0 ? round($newItemsSubtotal * ($ratePct / 100.0), 2) : 0.00;

        $newDiscount = 0.00;
        if (!empty($repairRequest->voucher_code)) {
            $voucherEval = ServicePackageController::evaluateVoucher(
                $repairRequest->voucher_code,
                $newItemsSubtotal,
                $logisticsTotal,
                $shop,
                $repairRequest->customer,
                $ratePct,
                null,
                ($pickupMethod === 'COURIER' || $returnMethod === 'COURIER'),
                false,
                (int) $repairRequest->id
            );
            $newDiscount = !empty($voucherEval['valid']) ? round((float) $voucherEval['discount'], 2) : 0.00;
        }

        $newSubtotalAmount = round($newItemsSubtotal + $logisticsTotal + $newPlatformFee, 2);
        $newTotalPayable = max(0.00, round($newSubtotalAmount - $newDiscount, 2));

        DB::transaction(function () use (
            $repairRequest, $job, $items, $decision, $vendorAlreadyResponded,
            $pickupMethod, $returnMethod, $pickupFee, $returnFee, $effectiveCustomerAddress,
            $newItemsSubtotal, $newSummary, $newPlatformFee, $newDiscount, $newTotalPayable
        ) {
            $job->update([
                'final_quote_items' => array_values($items),
                'final_quoted_amount' => $newTotalPayable,
                'parts_cost' => $newSummary['parts_only_subtotal'],
                'labor_cost' => $newSummary['installation_subtotal'],
            ]);

            $reqUpdates = [
                'pickup_method' => $pickupMethod,
                'return_method' => $returnMethod,
                'pickup_fee' => $pickupFee,
                'return_fee' => $returnFee,
                'preferred_pickup' => $pickupMethod === 'COURIER',
                'commission_amount' => $newPlatformFee,
                'checkup_fee' => $newPlatformFee,
                'discount_amount' => $newDiscount,
                'quoted_final_amount' => $newTotalPayable,
            ];

                if ($decision === 'without_quote') {
                $reqUpdates['order_archetype'] = OrderWorkflowResolver::ARCHETYPE_SPARE_PART_RETAIL;
                $reqUpdates['preferred_service_type'] = $returnMethod === 'COURIER' ? 'courier_delivery' : 'store_pickup';
                $reqUpdates['model_name'] = 'Spare Parts Order';
                $reqUpdates['issue_category'] = 'Spare Parts Order';
                $shopName = trim((string) ($repairRequest->requestedShop?->name ?? ''));
                $currentBrand = trim((string) ($repairRequest->brand ?? ''));
                if ($currentBrand === '' || ($shopName !== '' && strcasecmp($currentBrand, $shopName) === 0)) {
                    $firstPartId = collect($items)->pluck('spare_part_id')->filter()->first();
                    $listingBrand = $firstPartId
                        ? trim((string) (\App\Models\SparePartListing::where('id', (int) $firstPartId)->value('brand') ?? ''))
                        : '';
                    if ($listingBrand !== '' && $shopName !== '' && strcasecmp($listingBrand, $shopName) === 0) {
                        $listingBrand = '';
                    }
                    $reqUpdates['brand'] = $listingBrand !== '' ? $listingBrand : 'Spare Parts';
                }
                if ($returnMethod === 'COURIER' && $effectiveCustomerAddress !== '') {
                    $reqUpdates['pickup_address'] = $effectiveCustomerAddress;
                    $reqUpdates['pickup_code'] = null;
                } elseif ($returnMethod === 'IN_SHOP' && empty($repairRequest->pickup_code)) {
                    $reqUpdates['pickup_code'] = str_pad((string) random_int(1000, 9999), 4, '0', STR_PAD_LEFT);
                }
                if (is_string($repairRequest->title)) {
                    $reqUpdates['title'] = preg_replace('/\s*\+\s*Workshop Installation$/i', '', $repairRequest->title);
                }
                $newHandoverText = $returnMethod === 'COURIER' ? 'Courier Delivery' : 'Store Pickup';
                foreach (['description', 'problem'] as $textCol) {
                    if (is_string($repairRequest->{$textCol}) && $repairRequest->{$textCol} !== '') {
                        $cleanedText = preg_replace('/\s*\+\s*Workshop Installation/i', '', $repairRequest->{$textCol});
                        $cleanedText = preg_replace('/Courier\s+pickup\s*&\s*(?:return\s+)?delivery/i', $newHandoverText, (string) $cleanedText);
                        $cleanedText = preg_replace('/Direct\s+Service\s+Booking/i', 'Spare Parts Order', (string) $cleanedText);
                        $cleanedText = preg_replace('/(?:Selected\s+Services|Booked\s+Direct\s+Services|Booked\s+Services|Ordered\s+Parts)\s*:/i', 'Ordered Spare Parts:', (string) $cleanedText);
                        $reqUpdates[$textCol] = $cleanedText;
                    }
                }
            } else {
                $reqUpdates['order_archetype'] = OrderWorkflowResolver::ARCHETYPE_SPARE_PART_WITH_INSTALL;
                $reqUpdates['preferred_service_type'] = ($pickupMethod === 'COURIER' || $returnMethod === 'COURIER') ? 'pickup_dropoff' : 'walk_in';
            }

            $repairRequest->update($reqUpdates);

            $repairRequest->payments()
                ->where('status', 'PENDING')
                ->update(['amount' => $newTotalPayable]);

            $paymentCtx = OrderWorkflowResolver::resolvePaymentContext($repairRequest->fresh(['payments', 'repairJob']));
            $isOnlineUnpaid = !$paymentCtx['is_paid'] && !empty($paymentCtx['method']) && $paymentCtx['method'] !== 'CASH';

            if (
                $repairRequest->status === RepairRequest::STATUS_PENDING
                && ($decision === 'with_quote' || $vendorAlreadyResponded)
            ) {
                $repairRequest->transitionTo(RepairRequest::STATUS_ASSIGNED);
                $repairRequest->update(['approved_at' => now()]);
                $job->update([
                    'status' => 'CREATED',
                    'started_at' => $job->started_at ?? now(),
                ]);

                // Defer courier dispatch for unpaid online orders until payment succeeds
                if (!$isOnlineUnpaid) {
                    $freshForDelivery = $repairRequest->fresh();
                    if ($pickupMethod === 'COURIER') {
                        $this->ensureCourierDeliveryJob($freshForDelivery, $job, 'TO_SHOP');
                    } elseif ($pickupMethod === 'NONE' && $returnMethod === 'COURIER') {
                        $deliveryJob = app(\App\Services\DeliveryLifecycleService::class)->ensureDeliveryJob(
                            $freshForDelivery,
                            $job,
                            'TO_CUSTOMER'
                        );
                        if (Schema::hasColumn('delivery_jobs', 'shipment_purpose') && empty($deliveryJob->shipment_purpose)) {
                            $deliveryJob->update(['shipment_purpose' => 'PARTS_DELIVERY']);
                        }
                    }
                }
            }
        });

        $freshRequest = $repairRequest->fresh(['repairJob', 'requestedShop.vendorProfile.user', 'customer']);
        $orderRecord = Order::syncFromRepairRequest($freshRequest);
        $trackingRecord = Tracking::recordEvent(
            $freshRequest,
            $decision === 'with_quote' ? 'INSTALLATION_QUOTE_ACCEPTED' : 'INSTALLATION_QUOTE_SKIPPED',
            $decision === 'with_quote'
                ? 'Customer accepted installation quote & confirmed order'
                : 'Customer proceeded without installation (part-only)',
            ['actor_user_id' => $request->user()?->id]
        );

        if ($freshRequest->requestedShop?->vendorProfile?->user && Schema::hasTable('user_notifications')) {
            $vendorTitle = $decision === 'with_quote'
                ? "Order #{$freshRequest->id}: Installation Quote Accepted"
                : "Order #{$freshRequest->id}: Proceeding Part-Only";
            $vendorMsg = $decision === 'with_quote'
                ? "Customer accepted your ৳" . number_format($quotedFeeSummary, 0) . "/unit installation quote (Total: ৳" . number_format($newTotalPayable, 2) . ")."
                : "Customer chose to proceed without installation (part-only — Total: ৳" . number_format($newTotalPayable, 2) . ").";

            app(NotificationHubService::class)->notify($freshRequest->requestedShop->vendorProfile->user, [
                'type' => $decision === 'with_quote' ? 'INSTALLATION_QUOTE_ACCEPTED' : 'INSTALLATION_QUOTE_SKIPPED',
                'source_key' => 'incoming_orders',
                'source_label' => 'Incoming Orders',
                'order_id' => $orderRecord?->id,
                'tracking_id' => $trackingRecord?->id,
                'severity' => 'info',
                'title' => $vendorTitle,
                'message' => $vendorMsg,
                'action_url' => $freshRequest->status === RepairRequest::STATUS_ASSIGNED
                    ? '/vendor/dashboard?tab=assigned_jobs'
                    : '/vendor/dashboard?tab=direct_orders',
            ]);
        }

        $pendingPayment = $freshRequest->payments()->where('status', 'PENDING')->orderByDesc('id')->first();
        $flashMsg = $decision === 'with_quote'
            ? 'Workshop installation quote accepted and added to your order.'
            : ($vendorAlreadyResponded
                ? 'Order updated to part-only without installation and confirmed with the seller.'
                : 'Switched to part-only without installation.');

        if ($request->expectsJson()) {
            return response()->json([
                'status' => 'success',
                'decision' => $decision,
                'total_payable' => $newTotalPayable,
                'message' => $flashMsg,
            ]);
        }

        if ($pendingPayment && $pendingPayment->payment_method !== 'CASH' && $freshRequest->status === RepairRequest::STATUS_ASSIGNED) {
            session()->flash('preselected_payment_method', $pendingPayment->payment_method);
            return redirect()
                ->route('payment.checkout', $freshRequest->id)
                ->with('success', $flashMsg);
        }

        return redirect()
            ->route('requests.track', $freshRequest->id)
            ->with('success', $flashMsg);
    }

    /**
     * Cancel a repair request.
     * Route: POST /requests/{id}/cancel
     */
    public function cancel(Request $request, $id)
    {
        $user = $request->user();
        if (!$user) {
            return $request->expectsJson()
                ? response()->json(['message' => 'Authentication required.'], 401)
                : redirect()->guest(route('login'))->with('warning', 'Please sign in to cancel an order.');
        }
        if ($user->isBanned()) {
            abort(403, 'Account restricted: banned accounts cannot cancel orders.');
        }

        $validated = $request->validate([
            'reason' => 'nullable|string|max:500',
        ]);

        $repairRequest = RepairRequest::with(['repairJob', 'payments'])->findOrFail($id);

        $isAdmin = $user->role === 'admin';
        $isOwnerBuyer = (int) $repairRequest->customer_id === (int) $user->id
            && ($user->role === 'customer' || ($user->role === 'vendor' && $repairRequest->isPureSparePartOrder()));
        if (!$isAdmin && !$isOwnerBuyer) {
            abort(403, 'You are not authorized to cancel this order.');
        }

        $previousStatus = $repairRequest->status;

        if ($repairRequest->transitionTo(RepairRequest::STATUS_CANCELLED)) {
            $repairRequest->update([
                'rejected_at' => now(),
            ]);

            if ($repairRequest->repairJob) {
                $repairRequest->repairJob->update(['status' => 'CANCELLED']);
            }

            $repairRequest->bids()
                ->whereIn('status', ['ACTIVE', 'ACCEPTED'])
                ->update(['status' => 'WITHDRAWN']);

            self::refundOrderPayments(
                $repairRequest,
                $validated['reason'] ?? 'Cancelled by customer',
                $user->id
            );

            DeliveryJob::where('repair_request_id', $repairRequest->id)
                ->whereNotIn('status', ['DELIVERED', 'CANCELLED'])
                ->update([
                    'status' => 'CANCELLED',
                    'cancellation_reason' => $validated['reason'] ?? 'Cancelled by customer',
                ]);

            $restoreType = in_array(strtoupper((string) $previousStatus), self::POST_DISPATCH_STATUSES, true)
                ? SparePartStockMovement::TYPE_RETURN_RESTORE
                : SparePartStockMovement::TYPE_ORDER_CANCEL_RESTORE;
            app(SparePartInventoryService::class)->restoreForOrder(
                $repairRequest,
                $restoreType,
                $validated['reason'] ?? 'Cancelled by customer',
                $request->user()?->id
            );

            app(\App\Services\VoucherService::class)->releaseRedemptionForCancelledOrder($repairRequest);
            $freshCancelled = $repairRequest->fresh();
            Order::syncFromRepairRequest($freshCancelled);
            Tracking::recordEvent($freshCancelled, 'CANCELLED', OrderWorkflowResolver::stageLabel($freshCancelled, 'CANCELLED'), [
                'actor_user_id' => $request->user()?->id,
                'notes' => $validated['reason'] ?? null,
            ]);

            return redirect()
                ->route('requests.track', $repairRequest->id)
                ->with('success', 'Request cancelled successfully.');
        }

        return redirect()
            ->route('requests.track', $repairRequest->id)
            ->with('error', 'Cannot cancel request at this stage.');
    }

    /**
     * Process a completed spare-part order return and restore workshop stock idempotently.
     * Route: POST /requests/{id}/return-parts
     */
    public function returnSparePartOrder(Request $request, $id)
    {
        $validated = $request->validate([
            'reason' => 'nullable|string|max:500',
        ]);

        $repairRequest = RepairRequest::with(['repairJob', 'payments', 'requestedShop.vendorProfile'])->findOrFail($id);
        $user = $request->user();

        if (!$user) {
            return $request->expectsJson()
                ? response()->json(['success' => false, 'message' => 'Authentication required.'], 401)
                : redirect()->guest(route('login'));
        }
        if ($user->isBanned()) {
            abort(403, 'Account restricted: banned accounts cannot process returns.');
        }

        $isCustomerOwner = (int) $repairRequest->customer_id === (int) $user->id
            && in_array($user->role, ['customer', 'vendor'], true);
        $isVendorOwner = $user->role === 'vendor'
            && $repairRequest->requestedShop
            && (int) $repairRequest->requestedShop->vendor_profile_id === (int) VendorProfile::where('user_id', $user->id)->value('id');
        $isAdmin = $user->role === 'admin';

        if (!$isCustomerOwner && !$isVendorOwner && !$isAdmin) {
            abort(403, 'You are not authorized to return items for this order.');
        }

        if ($repairRequest->isSparePartWithInstallOrder()) {
            $msg = 'Parts that include workshop installation cannot be returned through retail spare-part returns. Contact support or submit a warranty claim.';
            return $request->expectsJson()
                ? response()->json(['success' => false, 'message' => $msg], 422)
                : back()->with('error', $msg);
        }

        $quoteItems = $repairRequest->repairJob?->final_quote_items ?? [];
        $hasSpareParts = is_array($quoteItems) && collect($quoteItems)->contains(function ($item) {
            return is_array($item)
                && strtoupper((string) ($item['source'] ?? '')) === 'SPARE_PART'
                && !empty($item['spare_part_id']);
        });

        if (!$hasSpareParts) {
            $msg = 'No returnable spare parts were found on this order.';
            return $request->expectsJson()
                ? response()->json(['success' => false, 'message' => $msg], 422)
                : back()->with('error', $msg);
        }

        if (in_array(strtoupper((string) $repairRequest->status), ['CANCELLED', 'REJECTED'], true)) {
            $msg = 'Cancelled or declined orders cannot be returned again.';
            return $request->expectsJson()
                ? response()->json(['success' => false, 'message' => $msg], 422)
                : back()->with('error', $msg);
        }

        $restoredUnits = DB::transaction(function () use ($repairRequest, $validated, $user) {
            $restored = app(SparePartInventoryService::class)->restoreForOrder(
                $repairRequest,
                SparePartStockMovement::TYPE_RETURN_RESTORE,
                $validated['reason'] ?? 'Customer spare part return',
                $user->id
            );

            if ($restored > 0) {
                $repairRequest->update(['status' => RepairRequest::STATUS_RETURNED_TO_CUSTOMER]);
                if ($repairRequest->repairJob) {
                    $repairRequest->repairJob->update(['status' => 'RETURNED']);
                }

                self::refundOrderPayments(
                    $repairRequest,
                    $validated['reason'] ?? 'Customer spare part return',
                    $user->id
                );

                if (Schema::hasTable('invoices')) {
                    Invoice::where('repair_request_id', $repairRequest->id)
                        ->whereIn('status', ['PAID', 'PARTIALLY_PAID'])
                        ->update(['status' => 'REFUNDED']);
                    Invoice::where('repair_request_id', $repairRequest->id)
                        ->whereIn('status', ['DRAFT', 'ISSUED'])
                        ->update(['status' => 'VOID']);
                }

                if (Schema::hasTable('issued_warranties')) {
                    $warrantyUpdate = Schema::hasColumn('issued_warranties', 'status')
                        ? ['status' => 'VOIDED']
                        : ['expires_at' => now()];
                    IssuedWarranty::where('repair_request_id', $repairRequest->id)->update($warrantyUpdate);
                }

                if ($repairRequest->repairJob && Schema::hasTable('warranties') && Schema::hasColumn('warranties', 'ends_at')) {
                    DB::table('warranties')
                        ->where('repair_job_id', $repairRequest->repairJob->id)
                        ->update(['ends_at' => now(), 'updated_at' => now()]);
                }
            }

            return $restored;
        });

        if ($restoredUnits === 0) {
            $msg = 'Spare parts for this order have already been returned.';
            return $request->expectsJson()
                ? response()->json(['success' => true, 'already_returned' => true, 'restored_units' => 0, 'message' => $msg])
                : redirect()->route('requests.track', $repairRequest->id)->with('info', $msg);
        }

        Order::syncFromRepairRequest($repairRequest->fresh());
        $msg = "Returned {$restoredUnits} spare part unit(s) to workshop stock and marked payment refunded.";
        if ($request->expectsJson()) {
            return response()->json(['success' => true, 'restored_units' => $restoredUnits, 'message' => $msg]);
        }

        return redirect()->route('requests.track', $repairRequest->id)->with('success', $msg);
    }

    /**
     * Refund PAID/AUTHORIZED payments and void unpaid PENDING payments idempotently.
     *
     * - PAID / AUTHORIZED rows -> 'REFUNDED' + idempotent REFUND ledger/escrow + Invoice 'REFUNDED'
     * - Unpaid PENDING rows (`paid_at === null`) -> 'FAILED' with void_reason in gateway_response JSON + unpaid Invoice 'VOID'
     */
    public static function refundOrderPayments(RepairRequest $repairRequest, string $reason, ?int $actorUserId = null): void
    {
        $repairRequest->loadMissing(['repairJob.shop.vendorProfile', 'requestedShop.vendorProfile']);
        $refundablePayments = $repairRequest->payments()
            ->whereIn('status', ['PENDING', 'AUTHORIZED', 'PAID'])
            ->get();

        $shopId = $repairRequest->repairJob?->shop_id ?? $repairRequest->requested_shop_id;
        $vendorUserId = $repairRequest->repairJob?->shop?->vendorProfile?->user_id
            ?? $repairRequest->requestedShop?->vendorProfile?->user_id;

        $hasPaidTransaction = $repairRequest->payments()
            ->where('status', 'PAID')
            ->exists();

        foreach ($refundablePayments as $payment) {
            $statusUpper = strtoupper((string) $payment->status);
            $isPaidOrAuthorized = in_array($statusUpper, ['PAID', 'AUTHORIZED'], true) || $payment->paid_at !== null;

            if (!$isPaidOrAuthorized) {
                $existingMeta = json_decode((string) $payment->gateway_response, true);
                if (!is_array($existingMeta)) {
                    $existingMeta = $payment->gateway_response ? ['raw_gateway_response' => (string) $payment->gateway_response] : [];
                }
                $existingMeta['void_reason'] = 'Voided on order cancellation/rejection before payment';
                $existingMeta['voided_reason_detail'] = $reason;
                $existingMeta['voided_at'] = now()->toIso8601String();
                if ($actorUserId !== null) {
                    $existingMeta['voided_by_user_id'] = $actorUserId;
                }

                $payment->update([
                    'status' => 'FAILED',
                    'gateway_response' => json_encode($existingMeta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                ]);

                if (Schema::hasTable('invoices')) {
                    $unpaidInvQuery = Invoice::whereIn('status', ['DRAFT', 'ISSUED'])
                        ->where(function ($q) use ($repairRequest, $payment) {
                            $q->where('repair_request_id', $repairRequest->id);
                            if ($payment->invoice_id) {
                                $q->orWhere('id', $payment->invoice_id);
                            }
                        });
                    $unpaidInvQuery->update(['status' => 'VOID']);
                }

                continue;
            }

            $wasPaid = ($statusUpper === 'PAID');
            $isOnline = strtoupper((string) ($payment->payment_method ?? '')) !== 'CASH';
            $payment->update(['status' => 'REFUNDED']);

            if ($wasPaid && $isOnline) {
                if (Schema::hasTable('invoices')) {
                    Invoice::whereIn('status', ['PAID', 'PARTIALLY_PAID'])
                        ->where(function ($q) use ($repairRequest, $payment) {
                            $q->where('repair_request_id', $repairRequest->id);
                            if ($payment->invoice_id) {
                                $q->orWhere('id', $payment->invoice_id);
                            }
                        })
                        ->update(['status' => 'REFUNDED']);

                    Invoice::whereIn('status', ['DRAFT', 'ISSUED'])
                        ->where(function ($q) use ($repairRequest, $payment) {
                            $q->where('repair_request_id', $repairRequest->id);
                            if ($payment->invoice_id) {
                                $q->orWhere('id', $payment->invoice_id);
                            }
                        })
                        ->update(['status' => 'VOID']);
                }

                $amount = round((float) $payment->amount, 2);
                if ($amount > 0) {
                    $isSettledInLedger = FinancialLedger::where('payment_id', $payment->id)
                        ->where('entry_type', 'VENDOR_EARNING')
                        ->exists();

                    if ($isSettledInLedger) {
                        $split = AdminLedgerController::computeRefundSplit(
                            $payment,
                            $amount,
                            $shopId ? (int) $shopId : null
                        );
                        $grossAmount = $amount;
                        $commissionReversal = (float) $split['commission_reversal'];
                        $vendorNetClawback = (float) $split['vendor_clawback'];
                    } else {
                        $grossAmount = $amount;
                        $commissionReversal = 0.00;
                        $vendorNetClawback = 0.00;
                    }

                    $alreadyLedgerRefunded = FinancialLedger::where('payment_id', $payment->id)
                        ->where('entry_type', 'REFUND')
                        ->exists();
                    if (!$alreadyLedgerRefunded) {
                        AdminLedgerController::logEntry(
                            'REFUND',
                            'DEBIT',
                            $amount,
                            "Refund issued for Order #{$repairRequest->id} ({$reason})",
                            [
                                'shop_id' => $shopId ? (int) $shopId : null,
                                'payment_id' => (int) $payment->id,
                                'invoice_id' => $payment->invoice_id ? (int) $payment->invoice_id : null,
                            ]
                        );
                    }

                    if ($isSettledInLedger && $commissionReversal > 0.009) {
                        $alreadyCommReversed = FinancialLedger::where('payment_id', $payment->id)
                            ->where('entry_type', 'PLATFORM_COMMISSION')
                            ->where('direction', 'DEBIT')
                            ->exists();
                        if (!$alreadyCommReversed) {
                            AdminLedgerController::logEntry(
                                'PLATFORM_COMMISSION',
                                'DEBIT',
                                $commissionReversal,
                                "Platform commission reversal for refunded Order #{$repairRequest->id}",
                                [
                                    'shop_id' => $shopId ? (int) $shopId : null,
                                    'payment_id' => (int) $payment->id,
                                    'invoice_id' => $payment->invoice_id ? (int) $payment->invoice_id : null,
                                ]
                            );
                        }
                    }

                    if (Schema::hasTable('escrow_ledgers')) {
                        $alreadyEscrowRefunded = DB::table('escrow_ledgers')
                            ->where('payment_id', $payment->id)
                            ->where('action', 'REFUND')
                            ->exists();
                        if (!$alreadyEscrowRefunded) {
                            $now = now();
                            DB::table('escrow_ledgers')->insert([
                                'payment_id' => $payment->id,
                                'repair_request_id' => $repairRequest->id,
                                'customer_user_id' => $repairRequest->customer_id,
                                'vendor_user_id' => $vendorUserId,
                                'amount' => $amount,
                                'gross_amount' => $grossAmount,
                                'platform_commission_amount' => $commissionReversal,
                                'vendor_net_amount' => $vendorNetClawback,
                                'action' => 'REFUND',
                                'note' => "Escrow refunded for Order #{$repairRequest->id} — {$reason}",
                                'created_at' => $now,
                                'updated_at' => $now,
                            ]);
                        }
                    }
                }
            }
        }

        if (!$hasPaidTransaction && Schema::hasTable('invoices')) {
            Invoice::where('repair_request_id', $repairRequest->id)
                ->whereIn('status', ['DRAFT', 'ISSUED'])
                ->update(['status' => 'VOID']);
        }
    }

    /**
     * Ensure a DeliveryJob (`TO_SHOP` or `TO_CUSTOMER`) is queued whenever courier pickup/return is active.
     */
    private function ensureCourierDeliveryJob(RepairRequest $repairRequest, RepairJob $job, string $direction): void
    {
        app(\App\Services\DeliveryLifecycleService::class)->ensureDeliveryJob($repairRequest, $job, $direction);
    }
}
