<?php

namespace App\Http\Controllers;

use App\Models\DeliveryJob;
use App\Models\Order;
use App\Models\RepairJob;
use App\Models\RepairRequest;
use App\Models\SparePartStockMovement;
use App\Models\Tracking;
use App\Models\User;
use App\Models\UserNotification;
use App\Models\VendorProfile;
use App\Services\NotificationHubService;
use App\Services\SparePartInventoryService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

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
        $validated = $request->validate([
            'status' => 'required|string|in:PENDING,BIDDING,ASSIGNED,PICKUP_SCHEDULED,PICKED_UP,AT_SHOP,DIAGNOSING,WAITING_APPROVAL,REPAIRING,RETURN_SCHEDULED,RETURNING,RETURNED_TO_CUSTOMER,COMPLETED,CANCELLED,REJECTED',
            'notes' => 'nullable|string|max:500',
        ]);

        $repairRequest = RepairRequest::with('repairJob')->findOrFail($id);

        if (
            $request->user()
            && $request->user()->role === 'customer'
            && (int) $repairRequest->customer_id !== (int) $request->user()->id
        ) {
            abort(403, 'You are not authorized to modify another customer\'s repair request.');
        }

        $previousStatus = $repairRequest->status;

        if ($repairRequest->transitionTo($validated['status'])) {
            if ($repairRequest->repairJob && in_array($validated['status'], [
                'PICKUP_SCHEDULED', 'PICKED_UP', 'AT_SHOP', 'DIAGNOSING',
                'WAITING_APPROVAL', 'REPAIRING', 'RETURNING', 'COMPLETED', 'CANCELLED'
            ], true)) {
                $jobUpdates = ['status' => $validated['status']];
                if ($validated['status'] === 'COMPLETED' && !$repairRequest->repairJob->completed_at) {
                    $jobUpdates['completed_at'] = now();
                }
                $repairRequest->repairJob->update($jobUpdates);

                if ($validated['status'] === 'COMPLETED') {
                    VendorBranchController::settleCompletedJobFinancials(
                        $repairRequest->repairJob->fresh(['repairRequest', 'shop.vendorProfile'])
                    );
                }
            } elseif ($repairRequest->repairJob && in_array($validated['status'], ['RETURN_SCHEDULED', 'RETURNED_TO_CUSTOMER'], true)) {
                $repairRequest->repairJob->update([
                    'status' => $validated['status'] === 'RETURN_SCHEDULED' ? 'READY_TO_RETURN' : 'COMPLETED',
                ]);
            }

            if ($validated['status'] === 'CANCELLED') {
                $repairRequest->bids()->where('status', 'ACTIVE')->update(['status' => 'EXPIRED']);
                DeliveryJob::where('repair_request_id', $repairRequest->id)
                    ->whereNotIn('status', ['DELIVERED', 'CANCELLED'])
                    ->update(['status' => 'CANCELLED', 'cancellation_reason' => $validated['notes'] ?? 'Cancelled by customer']);

                $restoreType = in_array(strtoupper((string) $previousStatus), self::POST_DISPATCH_STATUSES, true)
                    ? SparePartStockMovement::TYPE_RETURN_RESTORE
                    : SparePartStockMovement::TYPE_ORDER_CANCEL_RESTORE;
                app(SparePartInventoryService::class)->restoreForOrder(
                    $repairRequest,
                    $restoreType,
                    $validated['notes'] ?? 'Order cancelled',
                    $request->user()?->id
                );
            }

            Tracking::recordEvent($repairRequest->fresh(), $validated['status'], 'Status updated to ' . str_replace('_', ' ', ucfirst(strtolower($validated['status']))), [
                'actor_user_id' => $request->user()?->id,
                'notes' => $validated['notes'] ?? null,
            ]);

            Log::info('Repair request status updated', [
                'request_id' => $repairRequest->id,
                'old_status' => $previousStatus,
                'new_status' => $validated['status'],
                'notes' => $validated['notes'] ?? null,
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Status updated successfully',
                'new_status' => $validated['status'],
            ]);
        }

        return response()->json([
            'success' => false,
            'message' => 'Invalid status transition from ' . $previousStatus . ' to ' . $validated['status'],
        ], 400);
    }

    /**
     * Get available transitions for current status.
     * Route: GET /requests/{id}/available-transitions
     */
    public function getAvailableTransitions($id)
    {
        $repairRequest = RepairRequest::findOrFail($id);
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
        $validated = $request->validate([
            'bid_id' => 'required|integer|exists:bids,id',
        ]);

        $repairRequest = RepairRequest::findOrFail($id);

        if (
            $request->user()
            && $request->user()->role === 'customer'
            && (int) $repairRequest->customer_id !== (int) $request->user()->id
        ) {
            abort(403, 'You are not authorized to accept bids on another customer\'s repair request.');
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

        if ($request->user() && $request->user()->role === 'vendor') {
            $vp = VendorProfile::where('user_id', $request->user()->id)->first();
            if (
                !$vp
                || !$repairRequest->requestedShop
                || (int) $repairRequest->requestedShop->vendor_profile_id !== (int) $vp->id
            ) {
                abort(403, 'You are not authorized to respond to direct orders for another workshop.');
            }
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

            $freshRequest = $repairRequest->fresh();
            $pickupMethod = $freshRequest ? $freshRequest->resolvedPickupMethod() : $repairRequest->resolvedPickupMethod();
            $hasPickupCourier = $freshRequest ? $freshRequest->hasPickupCourierLeg() : $repairRequest->hasPickupCourierLeg();
            $hasReturnCourier = $freshRequest ? $freshRequest->hasReturnCourierLeg() : $repairRequest->hasReturnCourierLeg();
            $needsCourier = $hasPickupCourier || $hasReturnCourier;

            if ($job && $hasPickupCourier) {
                $this->ensureCourierDeliveryJob($freshRequest ?? $repairRequest, $job, 'TO_SHOP');
            } elseif ($job && $pickupMethod === 'NONE' && $hasReturnCourier) {
                // Spare parts only (no device drop-off leg): queue direct Vendor -> Customer delivery
                $this->ensureCourierDeliveryJob($freshRequest ?? $repairRequest, $job, 'TO_CUSTOMER');
            }

            $orderRecord = Order::syncFromRepairRequest($freshRequest ?? $repairRequest);
            $timelineDesc = $hasPickupCourier
                ? 'Order confirmed & pickup queued'
                : ($pickupMethod === 'NONE' && $hasReturnCourier
                    ? 'Order confirmed & delivery queued'
                    : ($pickupMethod === 'NONE'
                        ? 'Order confirmed for store pickup'
                        : 'Order confirmed for in-shop drop-off'));
            $trackingRecord = Tracking::recordEvent(
                $freshRequest ?? $repairRequest,
                'ASSIGNED',
                $timelineDesc,
                ['actor_user_id' => $request->user()?->id]
            );

            if ($repairRequest->customer_id && Schema::hasTable('user_notifications')) {
                $buyer = User::find($repairRequest->customer_id);
                $shopTitle = $repairRequest->requestedShop?->name ?? 'The workshop';
                if ($buyer) {
                    $isVendorBuyer = $buyer->role === 'vendor';
                    $custMsg = $hasPickupCourier
                        ? "{$shopTitle} confirmed your order and queued courier pickup."
                        : ($pickupMethod === 'NONE' && $hasReturnCourier
                            ? "{$shopTitle} confirmed your order and queued courier delivery."
                            : ($pickupMethod === 'NONE'
                                ? "{$shopTitle} confirmed your order for store counter pickup."
                                : "{$shopTitle} confirmed your order. Drop off your device at the workshop."));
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

            return back()->with(
                'success',
                $hasPickupCourier
                    ? "Order #{$repairRequest->id} confirmed and queued for courier pickup."
                    : ($pickupMethod === 'NONE' && $hasReturnCourier
                        ? "Order #{$repairRequest->id} confirmed and queued for courier delivery."
                        : "Order #{$repairRequest->id} confirmed for in-shop handover.")
            );
        }

        // Vendor declined: transition PENDING -> REJECTED & auto-refund paid/authorized transactions
        $repairRequest->transitionTo(RepairRequest::STATUS_REJECTED);
        $repairRequest->update(['rejected_at' => now()]);
        if ($repairRequest->repairJob) {
            $repairRequest->repairJob->update(['status' => 'CANCELLED']);
        }
        $repairRequest->payments()
            ->whereIn('status', ['PENDING', 'AUTHORIZED', 'PAID'])
            ->update(['status' => 'REFUNDED']);
        DeliveryJob::where('repair_request_id', $repairRequest->id)
            ->whereNotIn('status', ['DELIVERED', 'CANCELLED'])
            ->update(['status' => 'CANCELLED', 'cancellation_reason' => 'Declined by workshop']);

        app(SparePartInventoryService::class)->restoreForOrder(
            $repairRequest,
            SparePartStockMovement::TYPE_ORDER_CANCEL_RESTORE,
            $validated['reason'] ?? 'Declined by workshop',
            $request->user()?->id
        );

        $orderRecord = Order::syncFromRepairRequest($repairRequest->fresh());
        $trackingRecord = Tracking::recordEvent($repairRequest->fresh(), 'REJECTED', 'Order declined by workshop', [
            'actor_user_id' => $request->user()?->id,
            'notes' => $validated['reason'] ?? null,
        ]);

        if ($repairRequest->customer_id && Schema::hasTable('user_notifications')) {
            $reasonSuffix = !empty($validated['reason'])
                ? ' Reason: ' . trim((string) $validated['reason']) . '.'
                : '';
            $buyer = User::find($repairRequest->customer_id);
            $shopTitle = $repairRequest->requestedShop?->name ?? 'The workshop';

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
                    'title' => "Direct Order #{$repairRequest->id} Declined",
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
            'fee_per_unit' => 'required_if:quote_action,quote|nullable|numeric|min:1|max:100000',
            'note' => 'nullable|string|max:400',
        ]);

        $repairRequest = RepairRequest::with(['repairJob', 'customer', 'requestedShop.vendorProfile'])->findOrFail($id);

        if ($request->user() && $request->user()->role === 'vendor') {
            $vp = VendorProfile::where('user_id', $request->user()->id)->first();
            if (
                !$vp
                || !$repairRequest->requestedShop
                || (int) $repairRequest->requestedShop->vendor_profile_id !== (int) $vp->id
            ) {
                abort(403, 'You are not authorized to quote installation for another workshop.');
            }
        }

        if ($repairRequest->status !== RepairRequest::STATUS_PENDING || !$repairRequest->repairJob) {
            return $request->expectsJson()
                ? response()->json(['status' => 'error', 'message' => 'This order is no longer awaiting an installation quote.'], 422)
                : back()->with('error', 'This order is no longer awaiting an installation quote.');
        }

        $items = is_array($repairRequest->repairJob->final_quote_items)
            ? $repairRequest->repairJob->final_quote_items
            : [];

        $isQuote = $validated['quote_action'] === 'quote';
        $feePerUnit = $isQuote ? round((float) $validated['fee_per_unit'], 2) : null;
        $note = trim((string) ($validated['note'] ?? '')) ?: null;

        $matched = 0;
        $totalInstallQty = 0;
        foreach ($items as &$item) {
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
                $item['installation_quote_status'] = 'QUOTED';
                $item['quoted_installation_fee_per_unit'] = $feePerUnit;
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
        $totalQuotedInstall = $isQuote ? round((float) $feePerUnit * max(1, $totalInstallQty), 2) : 0.0;

        $trackingEvent = $isQuote ? 'INSTALLATION_QUOTED' : 'INSTALLATION_UNAVAILABLE';
        $trackingDesc = $isQuote
            ? "{$shopTitle} quoted ৳" . number_format((float) $feePerUnit, 0) . '/unit for installation'
            : "{$shopTitle} noted installation is unavailable";

        $trackingRecord = Tracking::recordEvent($freshRequest, $trackingEvent, $trackingDesc, [
            'actor_user_id' => $request->user()?->id,
            'notes' => $note,
        ]);

        if ($freshRequest->customer && Schema::hasTable('user_notifications')) {
            $noteSuffix = $note ? " Note: {$note}" : '';
            $custTitle = $isQuote
                ? "Order #{$freshRequest->id} Update: Installation Quote Ready"
                : "Order #{$freshRequest->id} Update: Installation Unavailable";
            $custMsg = $isQuote
                ? "{$shopTitle} quoted ৳" . number_format((float) $feePerUnit, 0) . "/unit (৳" . number_format($totalQuotedInstall, 0) . " total) for installation. Choose to proceed with or without the installation quote.{$noteSuffix}"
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
                    'fee_per_unit' => $feePerUnit,
                    'quote_action' => $validated['quote_action'],
                ],
            ]);
        }

        $flash = $isQuote
            ? "Sent ৳" . number_format((float) $feePerUnit, 0) . "/unit installation quote for Order #{$freshRequest->id}. Customer notified."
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
        $validated = $request->validate([
            'decision' => 'required|in:approve,accept,decline',
        ]);

        $repairRequest = RepairRequest::with('repairJob.shop.vendorProfile.user')->findOrFail($id);

        if (
            $request->user()
            && $request->user()->role === 'customer'
            && (int) $repairRequest->customer_id !== (int) $request->user()->id
        ) {
            abort(403, 'You are not authorized to respond to quotes on another customer\'s repair request.');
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
                $requiresCourier = $repairRequest->requiresCourierLogistics();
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
        $validated = $request->validate([
            'decision' => 'required|in:with_quote,without_quote',
        ]);

        $repairRequest = RepairRequest::with([
            'repairJob',
            'payments',
            'requestedShop.vendorProfile.user',
            'customer',
        ])->findOrFail($id);

        if (
            $request->user()
            && $request->user()->role !== 'admin'
            && (int) $repairRequest->customer_id !== (int) $request->user()->id
        ) {
            abort(403, 'You are not authorized to respond to updates on another customer\'s order.');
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
            $returnMethod = ($prevReturn === 'IN_SHOP' && $canStorePickup)
                ? \App\Services\OrderPricingEngine::METHOD_IN_SHOP
                : \App\Services\OrderPricingEngine::METHOD_COURIER;
            $pickupFee = 0.00;

            if ($returnMethod === \App\Services\OrderPricingEngine::METHOD_COURIER) {
                $deliveryTier = strtoupper(trim((string) ($repairRequest->delivery_type ?? 'REGULAR')));
                $deliveryType = $deliveryTier === 'EXPRESS' ? 'EXPRESS' : 'REGULAR';
                $spQuote = $shop
                    ? \App\Models\SparePartListing::calculateDeliveryQuote(
                        $shop,
                        array_filter(['city' => $shop->city]),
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
            $pickupMethod, $returnMethod, $pickupFee, $returnFee,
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
                'preferred_service_type' => ($pickupMethod === 'COURIER' || $returnMethod === 'COURIER') ? 'pickup_dropoff' : 'walk_in',
                'commission_amount' => $newPlatformFee,
                'checkup_fee' => $newPlatformFee,
                'discount_amount' => $newDiscount,
                'quoted_final_amount' => $newTotalPayable,
            ];

            if ($decision === 'without_quote' && is_string($repairRequest->title)) {
                $reqUpdates['title'] = preg_replace('/\s*\+\s*Workshop Installation$/i', '', $repairRequest->title);
            }

            $repairRequest->update($reqUpdates);

            $repairRequest->payments()
                ->where('status', 'PENDING')
                ->update(['amount' => $newTotalPayable]);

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

                $freshForDelivery = $repairRequest->fresh();
                if ($pickupMethod === 'COURIER') {
                    $this->ensureCourierDeliveryJob($freshForDelivery, $job, 'TO_SHOP');
                } elseif ($pickupMethod === 'NONE' && $returnMethod === 'COURIER') {
                    $this->ensureCourierDeliveryJob($freshForDelivery, $job, 'TO_CUSTOMER');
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
        $validated = $request->validate([
            'reason' => 'nullable|string|max:500',
        ]);

        $repairRequest = RepairRequest::with(['repairJob', 'payments'])->findOrFail($id);

        if (
            $request->user()
            && $request->user()->role === 'customer'
            && (int) $repairRequest->customer_id !== (int) $request->user()->id
        ) {
            abort(403, 'You are not authorized to cancel another customer\'s repair request.');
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

            $repairRequest->payments()
                ->whereIn('status', ['PENDING', 'AUTHORIZED'])
                ->update(['status' => 'REFUNDED']);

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
            Tracking::recordEvent($repairRequest->fresh(), 'CANCELLED', 'Order cancelled', [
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

        $isCustomerOwner = $user && (int) $repairRequest->customer_id === (int) $user->id;
        $isVendorOwner = $user && $user->role === 'vendor'
            && $repairRequest->requestedShop
            && (int) $repairRequest->requestedShop->vendor_profile_id === (int) VendorProfile::where('user_id', $user->id)->value('id');
        $isAdmin = $user && $user->role === 'admin';

        if (!$user) {
            return $request->expectsJson()
                ? response()->json(['success' => false, 'message' => 'Authentication required.'], 401)
                : redirect('/login');
        }
        if (!$isCustomerOwner && !$isVendorOwner && !$isAdmin) {
            abort(403, 'You are not authorized to return items for this order.');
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
                $repairRequest->payments()
                    ->whereIn('status', ['PENDING', 'AUTHORIZED', 'PAID'])
                    ->update(['status' => 'REFUNDED']);
            }

            return $restored;
        });

        if ($restoredUnits === 0) {
            $msg = 'Spare parts for this order have already been returned.';
            return $request->expectsJson()
                ? response()->json(['success' => true, 'already_returned' => true, 'restored_units' => 0, 'message' => $msg])
                : redirect()->route('requests.track', $repairRequest->id)->with('info', $msg);
        }

        $msg = "Returned {$restoredUnits} spare part unit(s) to workshop stock and marked payment refunded.";
        if ($request->expectsJson()) {
            return response()->json(['success' => true, 'restored_units' => $restoredUnits, 'message' => $msg]);
        }

        return redirect()->route('requests.track', $repairRequest->id)->with('success', $msg);
    }

    /**
     * Ensure a DeliveryJob (`TO_SHOP` or `TO_CUSTOMER`) is queued whenever courier pickup/return is active.
     */
    private function ensureCourierDeliveryJob(RepairRequest $repairRequest, RepairJob $job, string $direction): void
    {
        app(\App\Services\DeliveryLifecycleService::class)->ensureDeliveryJob($repairRequest, $job, $direction);
    }
}
