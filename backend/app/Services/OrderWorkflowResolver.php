<?php

namespace App\Services;

use App\Models\DeliveryJob;
use App\Models\PaymentTransaction;
use App\Models\RepairRequest;

/**
 * Single source of truth for order archetype resolution, payment/COD semantics,
 * lifecycle stepper stages, fulfillment labels, and copy across all Meramot views.
 */
class OrderWorkflowResolver
{
    public const ARCHETYPE_SPARE_PART_RETAIL = 'SPARE_PART_RETAIL';
    public const ARCHETYPE_SPARE_PART_WITH_INSTALL = 'SPARE_PART_WITH_INSTALL';
    public const ARCHETYPE_DIRECT_SERVICE = 'DIRECT_SERVICE_PACKAGE';
    public const ARCHETYPE_CUSTOM_REPAIR = 'CUSTOM_REPAIR_BID';

    public const VALID_ARCHETYPES = [
        self::ARCHETYPE_SPARE_PART_RETAIL,
        self::ARCHETYPE_SPARE_PART_WITH_INSTALL,
        self::ARCHETYPE_DIRECT_SERVICE,
        self::ARCHETYPE_CUSTOM_REPAIR,
    ];

    /**
     * Resolve canonical order archetype, preferring the persisted column when valid
     * and falling back to dynamic derivation for unbackfilled or in-memory fixtures.
     */
    public static function resolveArchetype(RepairRequest $req): string
    {
        $stored = strtoupper(trim((string) ($req->order_archetype ?? '')));
        if ($stored !== '' && in_array($stored, self::VALID_ARCHETYPES, true)) {
            return $stored;
        }

        if (strtoupper(trim((string) ($req->source ?? ''))) !== 'DIRECT_SERVICE') {
            return self::ARCHETYPE_CUSTOM_REPAIR;
        }

        $quoteItems = self::extractQuoteItems($req);
        $sourceType = OrderPricingEngine::detectQuoteItemsSourceType($quoteItems);

        return match ($sourceType) {
            OrderPricingEngine::SOURCE_SPARE_PARTS => self::ARCHETYPE_SPARE_PART_RETAIL,
            OrderPricingEngine::SOURCE_SPARE_PARTS_WITH_INSTALL => self::ARCHETYPE_SPARE_PART_WITH_INSTALL,
            default => self::ARCHETYPE_DIRECT_SERVICE,
        };
    }

    public static function isPureSparePart(RepairRequest $req): bool
    {
        return self::resolveArchetype($req) === self::ARCHETYPE_SPARE_PART_RETAIL;
    }

    public static function isSparePartWithInstall(RepairRequest $req): bool
    {
        return self::resolveArchetype($req) === self::ARCHETYPE_SPARE_PART_WITH_INSTALL;
    }

    public static function resolveFulfillmentMode(RepairRequest $req): string
    {
        if (self::isPureSparePart($req)) {
            return $req->hasReturnCourierLeg() ? 'COURIER_DELIVERY' : 'STORE_PICKUP';
        }

        $pickupCourier = $req->hasPickupCourierLeg();
        $returnCourier = $req->hasReturnCourierLeg();

        if ($pickupCourier && $returnCourier) {
            return 'COURIER_PICKUP_RETURN';
        }
        if (!$pickupCourier && !$returnCourier) {
            return 'IN_SHOP';
        }

        return 'HYBRID_HANDOVER';
    }

    /**
     * Resolve authoritative payment method, COD expectations, badges, and pay-online gating.
     */
    public static function resolvePaymentContext(RepairRequest $req, ?array $breakdown = null): array
    {
        $payments = $req->relationLoaded('payments')
            ? $req->payments
            : ($req->exists ? $req->payments()->get() : collect());

        $paidTxn = $payments
            ->filter(fn ($p) => strtoupper((string) ($p->status ?? '')) === 'PAID')
            ->sortByDesc(fn ($p) => sprintf('%s-%010d', $p->paid_at?->format('YmdHis') ?? '00000000000000', (int) ($p->id ?? 0)))
            ->first();

        $pendingTxn = $payments
            ->filter(fn ($p) => strtoupper((string) ($p->status ?? '')) === 'PENDING')
            ->sortByDesc(fn ($p) => (int) ($p->id ?? 0))
            ->first();

        $isPaid = $paidTxn instanceof PaymentTransaction;

        $method = null;
        if ($isPaid && !empty($paidTxn->payment_method)) {
            $method = strtoupper(trim((string) $paidTxn->payment_method));
        } elseif (!empty($req->payment_method)) {
            $method = strtoupper(trim((string) $req->payment_method));
        } elseif ($pendingTxn && !empty($pendingTxn->payment_method)) {
            $method = strtoupper(trim((string) $pendingTxn->payment_method));
        } elseif (preg_match('/Payment:\s*(BKASH|NAGAD|CARD|CASH|SSLCOMMERZ)\b/i', (string) ($req->description ?? ''), $payMatch)) {
            $method = strtoupper($payMatch[1]);
        }

        $breakdown = $breakdown ?? OrderPricingEngine::forRepairRequest($req);
        $totalPayable = round((float) ($breakdown['total_payable'] ?? $req->quoted_final_amount ?? 0), 2);
        $isCod = $method === 'CASH';
        $isPurePart = self::isPureSparePart($req);
        $hasReturnCourier = $req->hasReturnCourierLeg();
        $shopName = self::resolvePartnerName($req, $isPurePart ? 'the store' : 'the workshop');

        if ($hasReturnCourier) {
            $codLabel = 'Cash on Delivery';
            $codSubtitle = $isPurePart
                ? 'Pay cash to the courier upon delivery.'
                : 'Pay cash to the courier when your device is returned.';
            $codConfirmedFlash = $isPurePart
                ? 'Cash on Delivery confirmed. Pay cash to the courier when your spare parts arrive.'
                : 'Cash on Delivery confirmed. Pay cash to the courier when your device is returned.';
        } elseif ($isPurePart) {
            $codLabel = 'Pay at Store';
            $codSubtitle = "Pay cash at {$shopName} counter when collecting your items.";
            $codConfirmedFlash = "Pay at Store confirmed. Pay cash at {$shopName} counter when collecting your items.";
        } else {
            $codLabel = 'Pay at Workshop';
            $codSubtitle = "Pay cash at {$shopName} counter when collecting your device.";
            $codConfirmedFlash = "Pay at Workshop confirmed. Pay cash at {$shopName} counter when collecting your device.";
        }

        $statusUpper = strtoupper((string) ($req->status ?? RepairRequest::STATUS_PENDING));
        $isTerminalUnpaid = in_array($statusUpper, [RepairRequest::STATUS_CANCELLED, RepairRequest::STATUS_REJECTED], true);
        $isBiddingNoBid = $statusUpper === RepairRequest::STATUS_BIDDING && empty($req->selected_bid_id);
        $isWaitingApproval = $statusUpper === RepairRequest::STATUS_WAITING_APPROVAL;
        $hasPendingInstallQuote = !empty($breakdown['has_pending_installation_quote']);

        $canPayOnline = !$isPaid
            && !$isTerminalUnpaid
            && !$isBiddingNoBid
            && !$isWaitingApproval
            && !$hasPendingInstallQuote
            && $totalPayable > 0;

        $showPayOnlineAsSecondary = $canPayOnline && $isCod;

        if ($isPaid) {
            $paidMethod = strtoupper(trim((string) ($paidTxn->payment_method ?? $method ?? '')));
            $paymentBadgeText = $paidMethod === 'CASH' ? 'Paid (Cash)' : 'Paid Online';
            $paymentBadgeTone = 'emerald';
        } elseif ($isCod) {
            $paymentBadgeText = $codLabel;
            $paymentBadgeTone = $isTerminalUnpaid ? 'slate' : 'amber';
        } elseif ($isBiddingNoBid || $isWaitingApproval || $hasPendingInstallQuote || $totalPayable <= 0) {
            $paymentBadgeText = 'Awaiting Quote';
            $paymentBadgeTone = 'slate';
        } else {
            $paymentBadgeText = 'Payment Pending';
            $paymentBadgeTone = $isTerminalUnpaid ? 'slate' : 'amber';
        }

        return [
            'method' => $method,
            'is_cod' => $isCod,
            'is_paid' => $isPaid,
            'paid_txn' => $isPaid ? $paidTxn : null,
            'total_payable' => $totalPayable,
            'cod_label' => $codLabel,
            'cod_subtitle' => $codSubtitle,
            'cod_confirmed_flash' => $codConfirmedFlash,
            'payment_badge_text' => $paymentBadgeText,
            'payment_badge_tone' => $paymentBadgeTone,
            'can_pay_online' => $canPayOnline,
            'show_pay_online_as_secondary' => $showPayOnlineAsSecondary,
            'requires_counter_cash_collection' => $isCod && !$isPaid && !$isTerminalUnpaid && !$hasReturnCourier,
            'requires_rider_cod_collection' => $isCod && !$isPaid && !$isTerminalUnpaid && $hasReturnCourier,
        ];
    }

    /**
     * Resolve UI copy, labels, flags, active delivery leg, and lifecycle steps for all customer-facing views.
     */
    public static function resolveUiMeta(RepairRequest $req, ?array $breakdown = null): array
    {
        $archetype = self::resolveArchetype($req);
        $isPurePart = $archetype === self::ARCHETYPE_SPARE_PART_RETAIL;
        $hasPickupCourier = $req->hasPickupCourierLeg();
        $hasReturnCourier = $req->hasReturnCourierLeg();
        $statusUpper = strtoupper((string) ($req->status ?? RepairRequest::STATUS_PENDING));

        $activeDeliveryJob = self::resolveActiveDeliveryJob($req);
        $isTerminalOrder = in_array($statusUpper, [
            RepairRequest::STATUS_CANCELLED,
            RepairRequest::STATUS_REJECTED,
            RepairRequest::STATUS_COMPLETED,
            RepairRequest::STATUS_RETURNED_TO_CUSTOMER,
        ], true);
        $showLiveGps = !$isTerminalOrder && $req->requiresCourierLogistics() && $activeDeliveryJob !== null;

        if ($isPurePart) {
            $addressLabel = $hasReturnCourier ? 'Delivery Address' : 'Store Location';
        } elseif ($hasPickupCourier && $hasReturnCourier) {
            $addressLabel = 'Pickup & Delivery Address';
        } elseif ($hasPickupCourier) {
            $addressLabel = 'Pickup Address';
        } elseif ($hasReturnCourier) {
            $addressLabel = 'Delivery Address';
        } else {
            $addressLabel = 'Workshop Location';
        }

        $copy = match ($archetype) {
            self::ARCHETYPE_SPARE_PART_RETAIL => [
                'page_title' => 'Track Your Spare Parts Order',
                'breadcrumb_parent' => 'My Orders',
                'entity_label' => 'Spare Parts Order',
                'type_badge' => 'Spare Parts Order',
                'partner_badge' => 'Spare Parts Store',
                'partner_cta' => 'View Store →',
                'partner_waiting_text' => $hasReturnCourier
                    ? 'Waiting for the store to confirm stock and pack your order for delivery.'
                    : 'Waiting for the store to confirm stock and prepare your items for pickup.',
                'items_heading' => 'Ordered Spare Parts',
                'item_unit_singular' => 'item',
                'item_unit_plural' => 'items',
                'duration_suffix' => 'prep',
                'show_ai_summary' => false,
                'can_return_spare_parts' => $statusUpper === RepairRequest::STATUS_COMPLETED,
                'review_cta_label' => 'Review Store',
                'cancel_cta_label' => 'Cancel Order',
            ],
            self::ARCHETYPE_SPARE_PART_WITH_INSTALL => [
                'page_title' => 'Track Your Parts & Installation Order',
                'breadcrumb_parent' => 'My Orders',
                'entity_label' => 'Parts & Installation Order',
                'type_badge' => 'Parts + Installation',
                'partner_badge' => 'Workshop Booking',
                'partner_cta' => 'View Workshop →',
                'partner_waiting_text' => 'Waiting for the workshop to confirm parts stock and installation slot.',
                'items_heading' => 'Parts & Workshop Installation',
                'item_unit_singular' => 'item',
                'item_unit_plural' => 'items',
                'duration_suffix' => 'est.',
                'show_ai_summary' => true,
                'can_return_spare_parts' => false,
                'review_cta_label' => 'Review Workshop',
                'cancel_cta_label' => 'Cancel Order',
            ],
            self::ARCHETYPE_DIRECT_SERVICE => [
                'page_title' => 'Track Your Workshop Booking',
                'breadcrumb_parent' => 'My Orders',
                'entity_label' => 'Workshop Booking',
                'type_badge' => 'Workshop Booking',
                'partner_badge' => 'Workshop Booking',
                'partner_cta' => 'View Workshop →',
                'partner_waiting_text' => $hasPickupCourier
                    ? 'Waiting for the workshop to confirm your booking and pickup slot.'
                    : 'Waiting for the workshop to confirm your walk-in booking.',
                'items_heading' => 'Booked Service Packages',
                'item_unit_singular' => 'service',
                'item_unit_plural' => 'services',
                'duration_suffix' => 'est.',
                'show_ai_summary' => true,
                'can_return_spare_parts' => false,
                'review_cta_label' => 'Review Workshop',
                'cancel_cta_label' => 'Cancel Booking',
            ],
            default => [
                'page_title' => 'Track Your Repair Request',
                'breadcrumb_parent' => 'My Repair Requests',
                'entity_label' => 'Repair Request',
                'type_badge' => 'Custom Quote Request',
                'partner_badge' => 'Assigned Workshop',
                'partner_cta' => 'View Workshop →',
                'partner_waiting_text' => 'Waiting for workshops to submit repair quotes.',
                'items_heading' => 'Itemized Repair Breakdown',
                'item_unit_singular' => 'item',
                'item_unit_plural' => 'items',
                'duration_suffix' => 'est.',
                'show_ai_summary' => true,
                'can_return_spare_parts' => false,
                'review_cta_label' => 'Review Workshop',
                'cancel_cta_label' => 'Cancel Request',
            ],
        };

        return array_merge($copy, [
            'archetype' => $archetype,
            'service_mode_label' => $req->handoverSummaryLabel(),
            'address_label' => $addressLabel,
            'active_delivery_job' => $activeDeliveryJob,
            'show_live_gps' => $showLiveGps,
            'steps' => self::buildLifecycleSteps($req, $archetype, $hasPickupCourier, $hasReturnCourier, $statusUpper),
        ]);
    }

    /**
     * Resolve shipment-specific copy and identifiers for inbound device pickups,
     * pure spare-parts deliveries, and repaired device returns.
     */
    public static function shipmentCopy(RepairRequest $req, string $direction): array
    {
        $isToCustomer = strtoupper(trim($direction)) === 'TO_CUSTOMER';
        $isPurePart = self::isPureSparePart($req);
        $partnerName = self::resolvePartnerName($req, $isPurePart ? 'the store' : 'the workshop');

        if (!$isToCustomer) {
            return [
                'purpose' => 'DEVICE_PICKUP',
                'tracking_prefix' => 'MRM-PKP-',
                'badge' => 'Device Pickup',
                'accepted_title' => 'Pickup Scheduled',
                'accepted_body' => "A courier accepted your device pickup request and is heading to your address for {$partnerName}.",
                'in_transit_title' => 'En Route to Workshop',
                'in_transit_body' => "Your device has been picked up and is on its way to {$partnerName}.",
                'delivered_title' => 'Device Arrived at Shop',
                'delivered_body' => "Your device has safely checked in at {$partnerName} for inspection.",
                'vendor_delivered_title' => 'Device Checked In at Shop',
                'queue_action_title' => 'Confirm Device Pickup',
                'queue_otp_label' => 'Customer 4-digit pickup code',
            ];
        }

        if ($isPurePart) {
            return [
                'purpose' => 'PARTS_DELIVERY',
                'tracking_prefix' => 'MRM-DLV-',
                'badge' => 'Parts Delivery',
                'accepted_title' => 'Courier Assigned for Delivery',
                'accepted_body' => "A courier accepted your spare parts delivery and is heading to {$partnerName} to collect your parcel.",
                'in_transit_title' => 'Parts Out for Delivery',
                'in_transit_body' => 'Your spare parts order is out for delivery. Share your delivery code when it arrives.',
                'delivered_title' => 'Parts Delivered',
                'delivered_body' => 'Your spare parts order has been delivered and completed.',
                'vendor_delivered_title' => 'Spare Parts Order Delivered',
                'queue_action_title' => 'Confirm Parts Delivery',
                'queue_otp_label' => 'Customer 4-digit delivery code',
            ];
        }

        return [
            'purpose' => 'DEVICE_RETURN',
            'tracking_prefix' => 'MRM-RTN-',
            'badge' => 'Device Return',
            'accepted_title' => 'Return Pickup Scheduled',
            'accepted_body' => "A courier accepted your return delivery and is heading to {$partnerName}.",
            'in_transit_title' => 'Out for Delivery',
            'in_transit_body' => 'Your repaired device is out for delivery. Share your delivery code on arrival.',
            'delivered_title' => 'Device Returned & Completed',
            'delivered_body' => 'Your device has been safely returned and your order is complete.',
            'vendor_delivered_title' => 'Repaired Device Returned',
            'queue_action_title' => 'Confirm Return Delivery',
            'queue_otp_label' => 'Customer 4-digit delivery code',
        ];
    }

    /**
     * Resolve archetype-accurate timeline labels for Tracking::recordEvent().
     */
    public static function stageLabel(RepairRequest $req, string $status): string
    {
        $statusUpper = strtoupper(trim($status));
        $archetype = self::resolveArchetype($req);
        $isPurePart = $archetype === self::ARCHETYPE_SPARE_PART_RETAIL;
        $isDirect = $archetype === self::ARCHETYPE_DIRECT_SERVICE || $archetype === self::ARCHETYPE_SPARE_PART_WITH_INSTALL;

        if ($isPurePart) {
            return match ($statusUpper) {
                RepairRequest::STATUS_PENDING => 'Order placed',
                RepairRequest::STATUS_ASSIGNED => 'Order confirmed & packing',
                RepairRequest::STATUS_READY_FOR_DISPATCH => 'Packed & ready for dispatch',
                RepairRequest::STATUS_READY_FOR_PICKUP => 'Ready for store pickup',
                RepairRequest::STATUS_RETURN_SCHEDULED => $req->hasReturnCourierLeg() ? 'Courier assigned for delivery' : 'Ready for store pickup',
                RepairRequest::STATUS_PICKED_UP => 'Parcel picked up from store',
                RepairRequest::STATUS_OUT_FOR_DELIVERY, RepairRequest::STATUS_RETURNING => 'Parts out for delivery',
                RepairRequest::STATUS_COMPLETED, RepairRequest::STATUS_RETURNED_TO_CUSTOMER => $req->hasReturnCourierLeg() ? 'Parts delivered' : 'Picked up at store',
                RepairRequest::STATUS_CANCELLED => 'Order cancelled',
                RepairRequest::STATUS_REJECTED => 'Order declined by store',
                default => ucwords(strtolower(str_replace('_', ' ', $statusUpper))),
            };
        }

        return match ($statusUpper) {
            RepairRequest::STATUS_DRAFT => 'Draft saved',
            RepairRequest::STATUS_PENDING => $isDirect ? 'Booking placed' : 'Request posted',
            RepairRequest::STATUS_BIDDING => 'Accepting workshop quotes',
            RepairRequest::STATUS_ASSIGNED => $isDirect ? 'Booking confirmed' : 'Workshop assigned',
            RepairRequest::STATUS_PICKUP_SCHEDULED => 'Device pickup scheduled',
            RepairRequest::STATUS_PICKED_UP => 'Device picked up by courier',
            RepairRequest::STATUS_AT_SHOP => 'Device checked in at workshop',
            RepairRequest::STATUS_DIAGNOSING => 'Under inspection',
            RepairRequest::STATUS_WAITING_APPROVAL => 'Awaiting quote approval',
            RepairRequest::STATUS_REPAIRING => $archetype === self::ARCHETYPE_SPARE_PART_WITH_INSTALL ? 'Installing parts' : 'Repair in progress',
            RepairRequest::STATUS_READY_FOR_DISPATCH => 'Ready for return dispatch',
            RepairRequest::STATUS_READY_FOR_PICKUP => 'Ready for workshop pickup',
            RepairRequest::STATUS_RETURN_SCHEDULED => $req->hasReturnCourierLeg() ? 'Return delivery scheduled' : 'Ready for workshop pickup',
            RepairRequest::STATUS_OUT_FOR_DELIVERY, RepairRequest::STATUS_RETURNING => 'Device out for delivery',
            RepairRequest::STATUS_RETURNED_TO_CUSTOMER => 'Device returned to customer',
            RepairRequest::STATUS_COMPLETED => $req->hasReturnCourierLeg() ? 'Delivered & completed' : 'Picked up & completed',
            RepairRequest::STATUS_CANCELLED => $isDirect ? 'Booking cancelled' : 'Request cancelled',
            RepairRequest::STATUS_REJECTED => $isDirect ? 'Booking declined' : 'Request declined',
            default => ucwords(strtolower(str_replace('_', ' ', $statusUpper))),
        };
    }

    /**
     * Build archetype-accurate lifecycle stepper array for progress UI.
     *
     * @return array<int, array{key: string, label: string, state: string}>
     */
    private static function buildLifecycleSteps(
        RepairRequest $req,
        string $archetype,
        bool $hasPickupCourier,
        bool $hasReturnCourier,
        string $statusUpper
    ): array {
        if ($archetype === self::ARCHETYPE_SPARE_PART_RETAIL) {
            if ($hasReturnCourier) {
                $defs = [
                    ['key' => 'PLACED', 'label' => 'Order Placed'],
                    ['key' => 'CONFIRMED', 'label' => 'Confirmed & Packed'],
                    ['key' => 'READY_FOR_DISPATCH', 'label' => 'Ready for Dispatch'],
                    ['key' => 'OUT_FOR_DELIVERY', 'label' => 'Out for Delivery'],
                    ['key' => 'COMPLETED', 'label' => 'Delivered'],
                ];
                $activeIdx = match ($statusUpper) {
                    RepairRequest::STATUS_DRAFT, RepairRequest::STATUS_PENDING => 0,
                    RepairRequest::STATUS_ASSIGNED => 1,
                    RepairRequest::STATUS_READY_FOR_DISPATCH, RepairRequest::STATUS_RETURN_SCHEDULED => 2,
                    RepairRequest::STATUS_PICKED_UP, RepairRequest::STATUS_OUT_FOR_DELIVERY, RepairRequest::STATUS_RETURNING => 3,
                    RepairRequest::STATUS_COMPLETED, RepairRequest::STATUS_RETURNED_TO_CUSTOMER => 4,
                    default => 0,
                };
            } else {
                $defs = [
                    ['key' => 'PLACED', 'label' => 'Order Placed'],
                    ['key' => 'CONFIRMED', 'label' => 'Confirmed & Packed'],
                    ['key' => 'READY_FOR_PICKUP', 'label' => 'Ready for Pickup'],
                    ['key' => 'COMPLETED', 'label' => 'Picked Up'],
                ];
                $activeIdx = match ($statusUpper) {
                    RepairRequest::STATUS_DRAFT, RepairRequest::STATUS_PENDING => 0,
                    RepairRequest::STATUS_ASSIGNED => 1,
                    RepairRequest::STATUS_READY_FOR_PICKUP, RepairRequest::STATUS_RETURN_SCHEDULED => 2,
                    RepairRequest::STATUS_COMPLETED, RepairRequest::STATUS_RETURNED_TO_CUSTOMER => 3,
                    default => 0,
                };
            }
        } elseif ($archetype === self::ARCHETYPE_SPARE_PART_WITH_INSTALL || $archetype === self::ARCHETYPE_DIRECT_SERVICE) {
            if (!$hasPickupCourier && !$hasReturnCourier) {
                $defs = [
                    ['key' => 'PENDING', 'label' => 'Booked'],
                    ['key' => 'ASSIGNED', 'label' => 'Confirmed'],
                    ['key' => 'AT_SHOP', 'label' => 'At Workshop'],
                    ['key' => 'REPAIRING', 'label' => $archetype === self::ARCHETYPE_SPARE_PART_WITH_INSTALL ? 'Installing' : 'In Service'],
                    ['key' => 'READY_FOR_PICKUP', 'label' => 'Ready for Pickup'],
                    ['key' => 'COMPLETED', 'label' => 'Completed'],
                ];
                $activeIdx = match ($statusUpper) {
                    RepairRequest::STATUS_DRAFT, RepairRequest::STATUS_PENDING => 0,
                    RepairRequest::STATUS_ASSIGNED => 1,
                    RepairRequest::STATUS_AT_SHOP, RepairRequest::STATUS_DIAGNOSING, RepairRequest::STATUS_WAITING_APPROVAL => 2,
                    RepairRequest::STATUS_REPAIRING => 3,
                    RepairRequest::STATUS_READY_FOR_PICKUP, RepairRequest::STATUS_RETURN_SCHEDULED => 4,
                    RepairRequest::STATUS_COMPLETED, RepairRequest::STATUS_RETURNED_TO_CUSTOMER => 5,
                    default => 0,
                };
            } else {
                $defs = [
                    ['key' => 'PENDING', 'label' => 'Booked'],
                    ['key' => 'ASSIGNED', 'label' => 'Confirmed'],
                    ['key' => 'PICKUP', 'label' => $hasPickupCourier ? 'Picked Up' : 'At Workshop'],
                    ['key' => 'REPAIRING', 'label' => $archetype === self::ARCHETYPE_SPARE_PART_WITH_INSTALL ? 'Installing' : 'In Service'],
                    ['key' => 'DELIVERY', 'label' => $hasReturnCourier ? 'Out for Delivery' : 'Ready for Pickup'],
                    ['key' => 'COMPLETED', 'label' => 'Completed'],
                ];
                $activeIdx = match ($statusUpper) {
                    RepairRequest::STATUS_DRAFT, RepairRequest::STATUS_PENDING => 0,
                    RepairRequest::STATUS_ASSIGNED, RepairRequest::STATUS_PICKUP_SCHEDULED => 1,
                    RepairRequest::STATUS_PICKED_UP, RepairRequest::STATUS_AT_SHOP, RepairRequest::STATUS_DIAGNOSING, RepairRequest::STATUS_WAITING_APPROVAL => 2,
                    RepairRequest::STATUS_REPAIRING => 3,
                    RepairRequest::STATUS_READY_FOR_DISPATCH, RepairRequest::STATUS_READY_FOR_PICKUP, RepairRequest::STATUS_RETURN_SCHEDULED, RepairRequest::STATUS_OUT_FOR_DELIVERY, RepairRequest::STATUS_RETURNING => 4,
                    RepairRequest::STATUS_COMPLETED, RepairRequest::STATUS_RETURNED_TO_CUSTOMER => 5,
                    default => 0,
                };
            }
        } else {
            if (!$hasPickupCourier && !$hasReturnCourier) {
                $defs = [
                    ['key' => 'BIDDING', 'label' => 'Quotes'],
                    ['key' => 'ASSIGNED', 'label' => 'Assigned'],
                    ['key' => 'AT_SHOP', 'label' => 'At Workshop'],
                    ['key' => 'DIAGNOSING', 'label' => 'Diagnosis'],
                    ['key' => 'REPAIRING', 'label' => 'Repairing'],
                    ['key' => 'COMPLETED', 'label' => 'Completed'],
                ];
                $activeIdx = match ($statusUpper) {
                    RepairRequest::STATUS_DRAFT, RepairRequest::STATUS_PENDING, RepairRequest::STATUS_BIDDING => 0,
                    RepairRequest::STATUS_ASSIGNED => 1,
                    RepairRequest::STATUS_AT_SHOP => 2,
                    RepairRequest::STATUS_DIAGNOSING, RepairRequest::STATUS_WAITING_APPROVAL => 3,
                    RepairRequest::STATUS_REPAIRING, RepairRequest::STATUS_READY_FOR_PICKUP, RepairRequest::STATUS_RETURN_SCHEDULED => 4,
                    RepairRequest::STATUS_COMPLETED, RepairRequest::STATUS_RETURNED_TO_CUSTOMER => 5,
                    default => 0,
                };
            } else {
                $defs = [
                    ['key' => 'BIDDING', 'label' => 'Quotes'],
                    ['key' => 'ASSIGNED', 'label' => 'Assigned'],
                    ['key' => 'PICKUP', 'label' => $hasPickupCourier ? 'Picked Up' : 'At Workshop'],
                    ['key' => 'DIAGNOSING', 'label' => 'Diagnosis'],
                    ['key' => 'REPAIRING', 'label' => 'Repairing'],
                    ['key' => 'DELIVERY', 'label' => $hasReturnCourier ? 'Out for Delivery' : 'Ready for Pickup'],
                    ['key' => 'COMPLETED', 'label' => 'Completed'],
                ];
                $activeIdx = match ($statusUpper) {
                    RepairRequest::STATUS_DRAFT, RepairRequest::STATUS_PENDING, RepairRequest::STATUS_BIDDING => 0,
                    RepairRequest::STATUS_ASSIGNED, RepairRequest::STATUS_PICKUP_SCHEDULED => 1,
                    RepairRequest::STATUS_PICKED_UP, RepairRequest::STATUS_AT_SHOP => 2,
                    RepairRequest::STATUS_DIAGNOSING, RepairRequest::STATUS_WAITING_APPROVAL => 3,
                    RepairRequest::STATUS_REPAIRING => 4,
                    RepairRequest::STATUS_READY_FOR_DISPATCH, RepairRequest::STATUS_READY_FOR_PICKUP, RepairRequest::STATUS_RETURN_SCHEDULED, RepairRequest::STATUS_OUT_FOR_DELIVERY, RepairRequest::STATUS_RETURNING => 5,
                    RepairRequest::STATUS_COMPLETED, RepairRequest::STATUS_RETURNED_TO_CUSTOMER => 6,
                    default => 0,
                };
            }
        }

        $isTerminalDone = in_array($statusUpper, [RepairRequest::STATUS_COMPLETED, RepairRequest::STATUS_RETURNED_TO_CUSTOMER], true);
        $isCancelled = in_array($statusUpper, [RepairRequest::STATUS_CANCELLED, RepairRequest::STATUS_REJECTED], true);

        if ($isCancelled) {
            $first = $defs[0] ?? ['key' => 'PLACED', 'label' => 'Order Placed'];
            return [
                ['key' => $first['key'], 'label' => $first['label'], 'state' => 'done'],
                [
                    'key' => $statusUpper,
                    'label' => $statusUpper === RepairRequest::STATUS_REJECTED ? 'Declined' : 'Cancelled',
                    'state' => 'cancelled',
                ],
            ];
        }

        $steps = [];
        foreach ($defs as $idx => $def) {
            if ($isTerminalDone || $idx < $activeIdx) {
                $state = 'done';
            } elseif ($idx === $activeIdx) {
                $state = 'active';
            } else {
                $state = 'upcoming';
            }

            $steps[] = [
                'key' => $def['key'],
                'label' => $def['label'],
                'state' => $state,
            ];
        }

        return $steps;
    }

    private static function resolveActiveDeliveryJob(RepairRequest $req): ?DeliveryJob
    {
        $jobs = $req->relationLoaded('deliveryJobs')
            ? $req->deliveryJobs
            : ($req->exists ? $req->deliveryJobs()->get() : collect());

        if ($jobs->isEmpty()) {
            return null;
        }

        $nonTerminal = $jobs
            ->filter(fn ($j) => !in_array(strtoupper((string) ($j->status ?? '')), ['DELIVERED', 'CANCELLED', 'FAILED'], true))
            ->sortByDesc(fn ($j) => (int) ($j->id ?? 0))
            ->first();

        return $nonTerminal instanceof DeliveryJob ? $nonTerminal : null;
    }

    private static function extractQuoteItems(RepairRequest $req): array
    {
        $job = $req->relationLoaded('repairJob')
            ? $req->repairJob
            : ($req->exists ? $req->repairJob : null);

        $raw = $job?->final_quote_items;
        if (is_array($raw)) {
            return $raw;
        }
        if (is_string($raw) && trim($raw) !== '') {
            $decoded = json_decode($raw, true);
            return is_array($decoded) ? $decoded : [];
        }

        return [];
    }

    private static function resolvePartnerName(RepairRequest $req, string $fallback): string
    {
        $job = $req->relationLoaded('repairJob')
            ? $req->repairJob
            : ($req->exists ? $req->repairJob : null);

        $jobShopName = $job && ($job->relationLoaded('shop') || $job->exists)
            ? $job->shop?->name
            : null;
        if (!empty($jobShopName)) {
            return (string) $jobShopName;
        }

        $requestedShop = $req->relationLoaded('requestedShop')
            ? $req->requestedShop
            : ($req->exists ? $req->requestedShop : null);

        return !empty($requestedShop?->name) ? (string) $requestedShop->name : $fallback;
    }
}
