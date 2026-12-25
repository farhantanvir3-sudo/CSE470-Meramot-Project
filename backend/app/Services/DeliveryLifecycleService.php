<?php

namespace App\Services;

use App\Http\Controllers\VendorBranchController;
use App\Models\DeliveryAgent;
use App\Models\DeliveryJob;
use App\Models\Order;
use App\Models\RepairJob;
use App\Models\RepairRequest;
use App\Models\RepairShop;
use App\Models\RiderChatMessage;
use App\Models\RiderEarnings;
use App\Models\Tracking;
use App\Models\User;
use App\Models\UserNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Centralized lifecycle coordinator for courier job creation, atomic job acceptance,
 * OTP-verified handover progression, parent RepairRequest/RepairJob sync,
 * rider earnings settlement, and in-app notifications.
 */
class DeliveryLifecycleService
{
    public const ACTIVE_STATUSES = [
        'PENDING',
        'SCHEDULED',
        'DISPATCHED',
        'PICKED_UP',
        'IN_TRANSIT',
    ];

    public const OPEN_POOL_STATUSES = [
        'PENDING',
        'unassigned',
        'UNASSIGNED',
    ];

    public const NEXT_STATUS_MAP = [
        'PENDING' => 'SCHEDULED',
        'UNASSIGNED' => 'SCHEDULED',
        'SCHEDULED' => 'DISPATCHED',
        'DISPATCHED' => 'PICKED_UP',
        'PICKED_UP' => 'IN_TRANSIT',
        'IN_TRANSIT' => 'DELIVERED',
        'DELIVERED' => null,
        'FAILED' => null,
        'CANCELLED' => null,
    ];

    private const MILESTONE_ALIASES = [
        'SCHEDULED' => 'SCHEDULED',
        'PICKUP_SCHEDULED' => 'SCHEDULED',
        'ACCEPTED' => 'SCHEDULED',
        'ASSIGNED' => 'SCHEDULED',
        'DISPATCHED' => 'DISPATCHED',
        'PICKED_UP' => 'PICKED_UP',
        'IN_TRANSIT' => 'IN_TRANSIT',
        'OUT_FOR_DELIVERY' => 'IN_TRANSIT',
        'AT_SHOP' => 'DELIVERED',
        'DELIVERED' => 'DELIVERED',
    ];

    /**
     * Resolve concise, customer- and courier-friendly canonical milestone label.
     */
    public static function milestoneLabel(DeliveryJob $job): string
    {
        $status = strtoupper((string) $job->status);
        $isToCustomer = strtoupper((string) $job->direction) === 'TO_CUSTOMER';
        $isPartsDelivery = $isToCustomer && self::isPartsDeliveryJob($job);

        if (in_array($status, ['PENDING', 'UNASSIGNED'], true)) {
            return 'Pending Acceptance';
        }
        if ($status === 'CANCELLED') {
            return 'Cancelled';
        }
        if ($status === 'FAILED') {
            return 'Delivery Failed';
        }

        if ($isPartsDelivery) {
            return match ($status) {
                'SCHEDULED' => 'Courier Assigned',
                'DISPATCHED' => 'Heading to Store',
                'PICKED_UP' => 'Picked Up from Store',
                'IN_TRANSIT' => 'Out for Delivery',
                'DELIVERED' => 'Delivered',
                default => ucwords(strtolower(str_replace('_', ' ', $status))),
            };
        }

        if ($isToCustomer) {
            return match ($status) {
                'SCHEDULED' => 'Pickup Scheduled',
                'DISPATCHED' => 'En Route to Shop',
                'PICKED_UP' => 'Picked Up from Shop',
                'IN_TRANSIT' => 'Out for Delivery',
                'DELIVERED' => 'Delivered',
                default => ucwords(strtolower(str_replace('_', ' ', $status))),
            };
        }

        return match ($status) {
            'SCHEDULED' => 'Pickup Scheduled',
            'DISPATCHED' => 'En Route to Customer',
            'PICKED_UP' => 'Picked Up',
            'IN_TRANSIT' => 'En Route to Shop',
            'DELIVERED' => 'At Shop',
            default => ucwords(strtolower(str_replace('_', ' ', $status))),
        };
    }

    private static function isPartsDeliveryJob(DeliveryJob $job): bool
    {
        if (strtoupper((string) ($job->shipment_purpose ?? '')) === 'PARTS_DELIVERY') {
            return true;
        }

        return $job->relationLoaded('repairRequest')
            && $job->repairRequest
            && OrderWorkflowResolver::isPureSparePart($job->repairRequest);
    }

    /**
     * Build the 4 concise canonical stages displayed across queue & customer tracking cards.
     *
     * @return array<int, array{key: string, label: string, state: string}>
     */
    public static function canonicalStages(DeliveryJob $job): array
    {
        $status = strtoupper((string) $job->status);
        $isToCustomer = strtoupper((string) $job->direction) === 'TO_CUSTOMER';

        $stageDefinitions = $isToCustomer
            ? [
                ['key' => 'SCHEDULED', 'label' => 'Pickup Scheduled'],
                ['key' => 'PICKED_UP', 'label' => 'Picked Up'],
                ['key' => 'OUT_FOR_DELIVERY', 'label' => 'Out for Delivery'],
                ['key' => 'DELIVERED', 'label' => 'Delivered'],
            ]
            : [
                ['key' => 'SCHEDULED', 'label' => 'Pickup Scheduled'],
                ['key' => 'PICKED_UP', 'label' => 'Picked Up'],
                ['key' => 'IN_TRANSIT', 'label' => 'En Route to Shop'],
                ['key' => 'AT_SHOP', 'label' => 'At Shop'],
            ];

        $currentTier = match ($status) {
            'SCHEDULED', 'DISPATCHED' => 0,
            'PICKED_UP' => 1,
            'IN_TRANSIT' => 2,
            'DELIVERED' => 3,
            default => -1,
        };

        $stages = [];
        foreach ($stageDefinitions as $idx => $def) {
            if ($status === 'DELIVERED' || $idx < $currentTier) {
                $state = 'done';
            } elseif ($idx === $currentTier) {
                $state = 'current';
            } else {
                $state = 'upcoming';
            }

            $stages[] = [
                'key' => $def['key'],
                'label' => $def['label'],
                'state' => $state,
            ];
        }

        return $stages;
    }

    /**
     * Resolve the next interactive queue action for an active delivery task.
     *
     * @return array{target: string, label: string, requires_otp: bool, otp_prompt: ?string, demo_otp: ?string}|null
     */
    public static function nextQueueAction(DeliveryJob $job): ?array
    {
        $status = strtoupper((string) $job->status);
        $isToCustomer = strtoupper((string) $job->direction) === 'TO_CUSTOMER';

        if (!$isToCustomer) {
            return match ($status) {
                'SCHEDULED' => [
                    'target' => 'DISPATCHED',
                    'label' => 'Start Pickup Route',
                    'requires_otp' => false,
                    'otp_prompt' => null,
                    'demo_otp' => null,
                ],
                'DISPATCHED' => [
                    'target' => 'PICKED_UP',
                    'label' => 'Confirm Pickup',
                    'requires_otp' => !empty($job->pickup_otp),
                    'otp_prompt' => 'Customer 4-digit pickup code',
                    'demo_otp' => $job->pickup_otp,
                ],
                'PICKED_UP' => [
                    'target' => 'IN_TRANSIT',
                    'label' => 'En Route to Shop',
                    'requires_otp' => false,
                    'otp_prompt' => null,
                    'demo_otp' => null,
                ],
                'IN_TRANSIT' => [
                    'target' => 'AT_SHOP',
                    'label' => 'Confirm At Shop',
                    'requires_otp' => !empty($job->dropoff_otp),
                    'otp_prompt' => 'Workshop 4-digit check-in code',
                    'demo_otp' => $job->dropoff_otp,
                ],
                default => null,
            };
        }

        $isPartsDelivery = self::isPartsDeliveryJob($job);

        return match ($status) {
            'SCHEDULED' => [
                'target' => 'DISPATCHED',
                'label' => $isPartsDelivery ? 'Head to Store' : 'Head to Workshop',
                'requires_otp' => false,
                'otp_prompt' => null,
                'demo_otp' => null,
            ],
            'DISPATCHED' => [
                'target' => 'PICKED_UP',
                'label' => $isPartsDelivery ? 'Confirm Store Pickup' : 'Confirm Shop Pickup',
                'requires_otp' => !empty($job->pickup_otp),
                'otp_prompt' => $isPartsDelivery ? 'Store 4-digit release code' : 'Workshop 4-digit handover code',
                'demo_otp' => $job->pickup_otp,
            ],
            'PICKED_UP' => [
                'target' => 'OUT_FOR_DELIVERY',
                'label' => 'Mark Out for Delivery',
                'requires_otp' => false,
                'otp_prompt' => null,
                'demo_otp' => null,
            ],
            'IN_TRANSIT' => [
                'target' => 'DELIVERED',
                'label' => 'Confirm Delivered',
                'requires_otp' => !empty($job->dropoff_otp),
                'otp_prompt' => 'Customer 4-digit delivery code',
                'demo_otp' => $job->dropoff_otp,
            ],
            default => null,
        };
    }

    /**
     * Create or return a pending unassigned DeliveryJob for inbound (`TO_SHOP`) or outbound (`TO_CUSTOMER`) logistics.
     */
    public function ensureDeliveryJob(RepairRequest $repairRequest, RepairJob $job, string $direction): DeliveryJob
    {
        $normalizedDirection = strtoupper($direction) === 'TO_CUSTOMER' ? 'TO_CUSTOMER' : 'TO_SHOP';
        $isToShop = $normalizedDirection === 'TO_SHOP';

        $shop = RepairShop::find($job->shop_id);
        $fallbackShopArea = trim(implode(', ', array_filter([$shop?->area, $shop?->city])));
        $shopAddress = $shop?->public_address
            ?: $shop?->address
            ?: ($fallbackShopArea !== '' ? $fallbackShopArea : 'Address confirmation required');
        $customerAddress = $repairRequest->pickup_address
            ?: $repairRequest->dropoff_address
            ?: ($shop?->address ?: 'Address confirmation required');

        $deliveryType = strtoupper((string) ($repairRequest->delivery_type ?? 'REGULAR')) === 'EXPRESS'
            ? 'EXPRESS'
            : 'REGULAR';

        $legFee = $isToShop
            ? (float) ($repairRequest->pickup_fee ?? 0)
            : (float) ($repairRequest->return_fee ?? 0);
        if ($legFee > 0) {
            $fee = round($legFee, 2);
        } elseif ($shop && (float) $shop->pickup_fee > 0) {
            $fee = round((float) $shop->pickup_fee, 2);
        } else {
            $fee = $deliveryType === 'EXPRESS' ? 150.00 : 80.00;
        }

        $shipCopy = OrderWorkflowResolver::shipmentCopy($repairRequest, $normalizedDirection);
        $payCtx = OrderWorkflowResolver::resolvePaymentContext($repairRequest);
        $isCod = !$isToShop && !empty($payCtx['requires_rider_cod_collection']);
        $codAmount = $isCod ? round((float) ($payCtx['total_payable'] ?? 0), 2) : 0.00;

        return DeliveryJob::firstOrCreate(
            [
                'repair_request_id' => $repairRequest->id,
                'direction' => $normalizedDirection,
            ],
            [
                'repair_job_id' => $job->id,
                'delivery_agent_id' => null,
                'type' => $deliveryType,
                'status' => 'PENDING',
                'shipment_purpose' => $shipCopy['purpose'],
                'partner_name' => 'Meramot Logistics',
                'tracking_code' => $shipCopy['tracking_prefix'] . $repairRequest->id . '-' . strtoupper(Str::random(4)),
                'rider_name' => null,
                'rider_phone' => null,
                'pickup_address' => $isToShop ? $customerAddress : $shopAddress,
                'dropoff_address' => $isToShop ? $shopAddress : $customerAddress,
                'pickup_otp' => (string) random_int(1000, 9999),
                'dropoff_otp' => (string) random_int(1000, 9999),
                'distance_km' => 4.20,
                'fee' => $fee,
                'is_cod' => $isCod,
                'cod_amount' => $codAmount,
                'scheduled_at' => $isToShop ? ($repairRequest->scheduled_pickup_at ?? null) : null,
                'milestone_timestamps' => [
                    'PENDING' => now()->toIso8601String(),
                ],
            ]
        );
    }

    /**
     * Feature R2: Release a claimed job back to the open dispatch pool prior to physical pickup.
     */
    public function releaseJob(int $deliveryJobId, DeliveryAgent $agent, ?string $reason = null): DeliveryJob
    {
        return DB::transaction(function () use ($deliveryJobId, $agent, $reason) {
            $delivery = DeliveryJob::with(['repairRequest', 'repairJob'])
                ->where('id', $deliveryJobId)
                ->lockForUpdate()
                ->firstOrFail();

            if ((int) $delivery->delivery_agent_id !== (int) $agent->id) {
                abort(403, 'Only the assigned courier can release this trip.');
            }

            $status = strtoupper((string) $delivery->status);
            if (!in_array($status, ['SCHEDULED', 'DISPATCHED'], true)) {
                throw ValidationException::withMessages([
                    'job' => 'Trips can only be released before physical handover. Use Report Exception once a device is in your custody.',
                ]);
            }

            $timestamps = is_array($delivery->milestone_timestamps) ? $delivery->milestone_timestamps : [];
            $timestamps['RELEASED_TO_POOL'] = now()->toIso8601String();

            $delivery->update([
                'delivery_agent_id' => null,
                'rider_name' => null,
                'rider_phone' => null,
                'status' => 'PENDING',
                'dispatched_at' => null,
                'milestone_timestamps' => $timestamps,
            ]);

            $req = $delivery->repairRequest ?? $delivery->repairJob?->repairRequest;
            $rJob = $delivery->repairJob ?? $req?->repairJob;
            $isToCustomer = strtoupper((string) $delivery->direction) === 'TO_CUSTOMER';

            if ($req && !$isToCustomer && strtoupper((string) $req->status) === 'PICKUP_SCHEDULED') {
                $req->update(['status' => 'ASSIGNED']);
                if ($rJob && strtoupper((string) $rJob->status) === 'PICKUP_SCHEDULED') {
                    $rJob->update(['status' => 'ASSIGNED']);
                }
            }

            if ($reason) {
                $dispatchAdminId = User::where('email', 'delivery.admin@meramot.demo')->value('id')
                    ?? User::where('role', 'admin')->value('id')
                    ?? $agent->user_id;

                RiderChatMessage::create([
                    'delivery_job_id' => $delivery->id,
                    'sender_user_id' => $agent->user_id,
                    'sender_role' => 'DELIVERY',
                    'recipient_user_id' => $dispatchAdminId,
                    'message' => '[TRIP RELEASED TO POOL] ' . trim($reason),
                ]);
            }

            $hasRemainingActiveTrips = DeliveryJob::where('delivery_agent_id', $agent->id)
                ->whereIn('status', self::ACTIVE_STATUSES)
                ->exists();
            $agent->update(['status' => $hasRemainingActiveTrips ? 'BUSY' : 'AVAILABLE']);

            return $delivery->fresh();
        });
    }

    /**
     * Feature R2: Log a field exception (customer unreachable, address issue, delay) to Admin Dispatch.
     */
    public function reportException(int $deliveryJobId, DeliveryAgent $agent, string $reason): RiderChatMessage
    {
        $delivery = DeliveryJob::with(['repairRequest'])->findOrFail($deliveryJobId);
        if ((int) $delivery->delivery_agent_id !== (int) $agent->id) {
            abort(403, 'Only the assigned courier can report an exception on this trip.');
        }

        $dispatchAdminId = User::where('email', 'delivery.admin@meramot.demo')->value('id')
            ?? User::where('role', 'admin')->value('id')
            ?? $agent->user_id;

        $msg = RiderChatMessage::create([
            'delivery_job_id' => $delivery->id,
            'sender_user_id' => $agent->user_id,
            'sender_role' => 'DELIVERY',
            'recipient_user_id' => $dispatchAdminId,
            'message' => '[FIELD EXCEPTION] ' . trim($reason),
        ]);

        $adminIds = User::where('role', 'admin')->pluck('id');
        foreach ($adminIds as $adminId) {
            $this->notifyUser(
                (int) $adminId,
                'delivery_exception',
                'warning',
                'Courier Exception #' . ($delivery->tracking_code ?: $delivery->id),
                ($agent->applicant_name ?: 'Courier') . ' reported: ' . trim($reason),
                '/support/rider-chat/' . ($delivery->delivery_agent_id ?: $agent->id) . '?delivery_job_id=' . $delivery->id
            );
        }

        return $msg;
    }

    /**
     * Atomically accept a pending delivery task and synchronize Pickup Scheduled state.
     */
    public function acceptJob(int $deliveryJobId, DeliveryAgent $agent): DeliveryJob
    {
        return DB::transaction(function () use ($deliveryJobId, $agent) {
            $delivery = DeliveryJob::with([
                'repairRequest.customer',
                'repairJob.shop.vendorProfile',
            ])->where('id', $deliveryJobId)->lockForUpdate()->firstOrFail();

            if ($delivery->delivery_agent_id !== null && (int) $delivery->delivery_agent_id !== (int) $agent->id) {
                throw ValidationException::withMessages([
                    'job' => 'This delivery task has already been accepted by another courier.',
                ]);
            }

            $currentStatus = strtoupper((string) $delivery->status);
            if (!in_array($currentStatus, ['PENDING', 'UNASSIGNED'], true)) {
                throw ValidationException::withMessages([
                    'job' => 'This delivery task is no longer open for acceptance.',
                ]);
            }

            $agent->loadMissing('user');
            $now = now();
            $timestamps = is_array($delivery->milestone_timestamps) ? $delivery->milestone_timestamps : [];
            $timestamps['SCHEDULED'] = $now->toIso8601String();

            $delivery->update([
                'delivery_agent_id' => $agent->id,
                'rider_name' => $agent->user?->name ?: $agent->applicant_name,
                'rider_phone' => $agent->user?->phone ?: $agent->applicant_phone,
                'status' => 'SCHEDULED',
                'scheduled_at' => $delivery->scheduled_at ?? $now,
                'milestone_timestamps' => $timestamps,
            ]);

            $agent->update(['status' => 'BUSY']);

            $req = $delivery->repairRequest ?? $delivery->repairJob?->repairRequest;
            $rJob = $delivery->repairJob ?? $req?->repairJob;
            $isToCustomer = strtoupper((string) $delivery->direction) === 'TO_CUSTOMER';

            if ($req) {
                $shipCopy = OrderWorkflowResolver::shipmentCopy($req, $delivery->direction);
                $isPartsDelivery = $isToCustomer && (
                    strtoupper((string) ($delivery->shipment_purpose ?? '')) === 'PARTS_DELIVERY'
                    || OrderWorkflowResolver::isPureSparePart($req)
                );
                $isWarrantyReplacement = $isToCustomer
                    && strtoupper((string) ($delivery->shipment_purpose ?? '')) === 'WARRANTY_REPLACEMENT';

                if (!$isToCustomer) {
                    if (in_array(strtoupper((string) $req->status), ['ASSIGNED', 'PENDING', 'BIDDING'], true)) {
                        $req->update(['status' => 'PICKUP_SCHEDULED']);
                    }
                    if ($rJob && in_array(strtoupper((string) $rJob->status), ['CREATED', 'ASSIGNED'], true)) {
                        $rJob->update(['status' => 'PICKUP_SCHEDULED']);
                    }
                } elseif ($isPartsDelivery) {
                    if (!in_array(strtoupper((string) $req->status), ['READY_FOR_DISPATCH', 'OUT_FOR_DELIVERY', 'RETURNING', 'COMPLETED', 'RETURNED_TO_CUSTOMER'], true)) {
                        $req->update(['status' => 'READY_FOR_DISPATCH']);
                    }
                    if ($rJob && !in_array(strtoupper((string) $rJob->status), ['READY_TO_RETURN', 'RETURNING', 'COMPLETED'], true)) {
                        $rJob->update(['status' => 'READY_TO_RETURN']);
                    }
                } elseif (!$isWarrantyReplacement) {
                    if (!in_array(strtoupper((string) $req->status), ['RETURN_SCHEDULED', 'RETURNING', 'COMPLETED', 'RETURNED_TO_CUSTOMER'], true)) {
                        $req->update(['status' => 'RETURN_SCHEDULED']);
                    }
                    if ($rJob && !in_array(strtoupper((string) $rJob->status), ['READY_TO_RETURN', 'RETURNING', 'COMPLETED'], true)) {
                        $rJob->update(['status' => 'READY_TO_RETURN']);
                    }
                }

                $courierName = $delivery->rider_name ?: 'Meramot Courier';
                $code = $delivery->tracking_code ?: ('Trip #' . $delivery->id);

                $acceptTitle = $isWarrantyReplacement ? 'Warranty Replacement Scheduled' : $shipCopy['accepted_title'];
                $acceptBody = $isWarrantyReplacement
                    ? "{$courierName} ({$code}) accepted your warranty replacement delivery and is heading to the store."
                    : ($isToCustomer
                        ? "{$courierName} ({$code}) — {$shipCopy['accepted_body']}"
                        : "{$courierName} ({$code}) — {$shipCopy['accepted_body']} Have pickup code {$delivery->pickup_otp} ready.");

                $this->notifyUser(
                    $req->customer_id,
                    'delivery_milestone',
                    'info',
                    $acceptTitle,
                    $acceptBody,
                    '/requests/' . $req->id . '/track'
                );
            }

            return $delivery->fresh(['repairRequest.customer', 'repairJob.shop.vendorProfile', 'deliveryAgent.user']);
        });
    }

    /**
     * Advance delivery milestone status with OTP validation and full RepairRequest/RepairJob/Finance sync.
     */
    public function advanceMilestone(
        int $deliveryJobId,
        DeliveryAgent $agent,
        ?string $targetMilestone = null,
        ?string $otp = null,
        bool $requireHandoverOtp = false,
        bool $enforceCodGate = false,
        bool $codCollected = false
    ): DeliveryJob {
        return DB::transaction(function () use ($deliveryJobId, $agent, $targetMilestone, $otp, $requireHandoverOtp, $enforceCodGate, $codCollected) {
            $delivery = DeliveryJob::with([
                'repairRequest.customer',
                'repairJob.shop.vendorProfile',
            ])->where('id', $deliveryJobId)->lockForUpdate()->firstOrFail();

            if ($delivery->delivery_agent_id !== null && (int) $delivery->delivery_agent_id !== (int) $agent->id) {
                abort(403, 'This delivery order is assigned to another courier partner.');
            }

            $currentStatus = strtoupper((string) $delivery->status);
            $requestedTarget = $targetMilestone ? strtoupper(trim($targetMilestone)) : null;

            // Allow unassigned claim via generic progression if no target or SCHEDULED requested
            if (!$delivery->delivery_agent_id && in_array($currentStatus, ['PENDING', 'UNASSIGNED'], true)) {
                if ($requestedTarget === null || in_array($requestedTarget, ['SCHEDULED', 'PICKUP_SCHEDULED', 'ACCEPTED', 'ASSIGNED'], true)) {
                    return $this->acceptJob($deliveryJobId, $agent);
                }

                throw ValidationException::withMessages([
                    'job' => 'Please accept this job before updating pickup or dropoff milestones.',
                ]);
            }

            $isToCustomer = strtoupper((string) $delivery->direction) === 'TO_CUSTOMER';

            if ($requestedTarget !== null) {
                if ($requestedTarget === 'AT_SHOP' && $isToCustomer) {
                    throw ValidationException::withMessages([
                        'milestone' => 'At Shop milestone applies only to inbound workshop pickups.',
                    ]);
                }

                $next = self::MILESTONE_ALIASES[$requestedTarget] ?? null;
                if (!$next) {
                    throw ValidationException::withMessages([
                        'milestone' => 'Unsupported delivery milestone selected.',
                    ]);
                }

                if ($next === $currentStatus) {
                    return $delivery;
                }

                $allowedTargets = match ($currentStatus) {
                    'PENDING', 'UNASSIGNED' => ['SCHEDULED'],
                    'SCHEDULED' => ['DISPATCHED', 'PICKED_UP'],
                    'DISPATCHED' => ['PICKED_UP'],
                    'PICKED_UP' => $isToCustomer ? ['IN_TRANSIT', 'DELIVERED'] : ['IN_TRANSIT', 'DELIVERED'],
                    'IN_TRANSIT' => ['DELIVERED'],
                    default => [],
                };

                if (!in_array($next, $allowedTargets, true)) {
                    throw ValidationException::withMessages([
                        'milestone' => "Cannot transition from " . self::milestoneLabel($delivery) . " directly to {$requestedTarget}.",
                    ]);
                }
            } else {
                $next = self::NEXT_STATUS_MAP[$currentStatus] ?? null;
                if (!$next) {
                    return $delivery;
                }
            }

            // Enforce 4-digit handover OTP verification on physical custody changes when required or supplied
            if ($next === 'PICKED_UP' && !empty($delivery->pickup_otp) && ($requireHandoverOtp || $otp !== null)) {
                if (trim((string) $otp) !== trim((string) $delivery->pickup_otp)) {
                    throw ValidationException::withMessages([
                        'otp' => 'Invalid 4-digit pickup code. Confirm the handover code before marking picked up.',
                    ]);
                }
            }

            if ($next === 'DELIVERED' && !empty($delivery->dropoff_otp) && ($requireHandoverOtp || $otp !== null)) {
                if (trim((string) $otp) !== trim((string) $delivery->dropoff_otp)) {
                    throw ValidationException::withMessages([
                        'otp' => 'Invalid 4-digit dropoff code. Confirm the recipient handover code before completing delivery.',
                    ]);
                }
            }

            if ($next === 'DELIVERED' && (bool) $delivery->is_cod && $enforceCodGate && !$codCollected) {
                $formattedCod = number_format((float) $delivery->cod_amount, 2);
                throw ValidationException::withMessages([
                    'cod_collected' => "Confirm Cash on Delivery collection of ৳{$formattedCod} before completing this delivery.",
                ]);
            }

            $now = now();
            $timestamps = is_array($delivery->milestone_timestamps) ? $delivery->milestone_timestamps : [];
            $timestamps[$next] = $now->toIso8601String();

            $updates = [
                'status' => $next,
                'milestone_timestamps' => $timestamps,
            ];

            if ($next === 'SCHEDULED' && !$delivery->scheduled_at) {
                $updates['scheduled_at'] = $now;
            } elseif ($next === 'DISPATCHED') {
                $updates['dispatched_at'] = $delivery->dispatched_at ?? $now;
            } elseif ($next === 'PICKED_UP') {
                $updates['dispatched_at'] = $delivery->dispatched_at ?? $now;
                $updates['picked_up_at'] = $delivery->picked_up_at ?? $now;
            } elseif ($next === 'IN_TRANSIT') {
                $updates['dispatched_at'] = $delivery->dispatched_at ?? $now;
                $updates['picked_up_at'] = $delivery->picked_up_at ?? $now;
            } elseif ($next === 'DELIVERED') {
                $updates['delivered_at'] = $delivery->delivered_at ?? $now;
                if ((bool) $delivery->is_cod) {
                    $updates['cod_collected_at'] = $delivery->cod_collected_at ?? $now;
                }
            }

            $delivery->update($updates);

            $this->syncParentLifecycle($delivery, $next, $isToCustomer, $now);

            if ($next === 'DELIVERED') {
                $this->recordCodCollectionOnDelivery($delivery, $agent, $now);
            }

            $hasRemainingActiveTrips = DeliveryJob::where('delivery_agent_id', $agent->id)
                ->whereIn('status', self::ACTIVE_STATUSES)
                ->exists();
            $agent->update(['status' => $hasRemainingActiveTrips ? 'BUSY' : 'AVAILABLE']);

            return $delivery->fresh(['repairRequest.customer', 'repairJob.shop.vendorProfile', 'deliveryAgent.user']);
        });
    }

    /**
     * Record COD collection metadata and credit rider trip earnings upon completed delivery.
     */
    protected function recordCodCollectionOnDelivery(DeliveryJob $delivery, DeliveryAgent $agent, $now): void
    {
        if ((bool) $delivery->is_cod && !$delivery->cod_collected_at) {
            $delivery->update(['cod_collected_at' => $now]);
        }

        $fee = (float) ($delivery->fee ?? 150.00);
        RiderEarnings::updateOrCreate(
            [
                'delivery_agent_id' => $agent->id,
                'delivery_job_id' => $delivery->id,
            ],
            [
                'trip_fee' => $fee,
                'bonus_amount' => 0.00,
                'total_earned' => $fee,
                'payout_status' => 'unpaid',
            ]
        );

        $agent->update([
            'total_earnings' => (float) RiderEarnings::where('delivery_agent_id', $agent->id)->sum('total_earned'),
        ]);
    }

    /**
     * Keep parent RepairRequest, RepairJob, escrow financials, and notifications synchronized.
     */
    private function syncParentLifecycle(DeliveryJob $delivery, string $next, bool $isToCustomer, $now): void
    {
        $req = $delivery->repairRequest ?? $delivery->repairJob?->repairRequest;
        $rJob = $delivery->repairJob ?? $req?->repairJob;
        if (!$req) {
            return;
        }

        $ctx = $this->buildParentLifecycleContext($delivery, $req, $rJob);

        if (!$isToCustomer) {
            $this->syncToShopArrival($delivery, $next, $ctx);
            return;
        }

        if (strtoupper((string) ($delivery->shipment_purpose ?? '')) === 'WARRANTY_REPLACEMENT') {
            $this->syncWarrantyReplacementLifecycle($delivery, $next, $ctx);
            return;
        }

        $isPartsDelivery = strtoupper((string) ($delivery->shipment_purpose ?? '')) === 'PARTS_DELIVERY'
            || OrderWorkflowResolver::isPureSparePart($req);

        if ($isPartsDelivery) {
            $this->syncSparePartCompletion($delivery, $next, $now, $ctx);
            return;
        }

        $this->syncToCustomerDelivery($delivery, $next, $now, $ctx);
    }

    /**
     * @return array<string, mixed>
     */
    private function buildParentLifecycleContext(DeliveryJob $delivery, $req, $rJob): array
    {
        $req->loadMissing(['customer', 'requestedShop.vendorProfile', 'payments']);
        $buyerUser = $req->customer;
        $isVendorBuyer = $buyerUser && strtolower((string) $buyerUser->role) === 'vendor';

        return [
            'req' => $req,
            'rJob' => $rJob,
            'vendorUserId' => $rJob?->shop?->vendorProfile?->user_id ?? $req->requestedShop?->vendorProfile?->user_id,
            'shopId' => $rJob?->shop?->id ?? $req->requested_shop_id,
            'shopName' => $rJob?->shop?->name ?? $req->requestedShop?->name ?? 'the workshop',
            'code' => $delivery->tracking_code ?: ('Trip #' . $delivery->id),
            'buyerSourceKey' => $isVendorBuyer ? 'vendor_bulk_purchases' : 'tracking',
            'buyerSourceLabel' => $isVendorBuyer ? 'Bulk Parts Purchases' : 'Tracking Updates',
            'sellerSourceKey' => $isVendorBuyer ? 'vendor_b2b_incoming' : 'job_tracking',
            'sellerSourceLabel' => $isVendorBuyer ? 'Vendor Orders Received' : 'Job & Courier Tracking',
            'shipCopy' => OrderWorkflowResolver::shipmentCopy($req, $delivery->direction),
        ];
    }

    /**
     * @param  array<string, mixed>  $ctx
     */
    protected function syncToShopArrival(DeliveryJob $delivery, string $next, array $ctx): void
    {
        $req = $ctx['req'];
        $rJob = $ctx['rJob'];
        $shipCopy = $ctx['shipCopy'];
        $code = $ctx['code'];
        $shopId = $ctx['shopId'];
        $shopName = $ctx['shopName'];

        if (in_array($next, ['SCHEDULED', 'DISPATCHED'], true) && strtoupper((string) $req->status) === 'ASSIGNED') {
            $req->update(['status' => 'PICKUP_SCHEDULED']);
            if ($rJob && in_array(strtoupper((string) $rJob->status), ['CREATED', 'ASSIGNED'], true)) {
                $rJob->update(['status' => 'PICKUP_SCHEDULED']);
            }
            Tracking::recordEvent($req->fresh(), 'PICKUP_SCHEDULED', $shipCopy['accepted_title'], [
                'delivery_job_id' => $delivery->id,
                'tracking_code' => $code,
                'location_text' => $delivery->pickup_address,
            ]);
            return;
        }

        if (in_array($next, ['PICKED_UP', 'IN_TRANSIT'], true)) {
            $req->update(['status' => 'PICKED_UP']);
            if ($rJob) {
                $rJob->update(['status' => 'PICKED_UP']);
            }
            $trackingRow = Tracking::recordEvent($req->fresh(), $next, $shipCopy['in_transit_title'], [
                'delivery_job_id' => $delivery->id,
                'tracking_code' => $code,
                'location_text' => $delivery->dropoff_address,
            ]);
            if ($next === 'PICKED_UP') {
                $this->notifyUser(
                    $req->customer_id,
                    'delivery_milestone',
                    'info',
                    $shipCopy['in_transit_title'],
                    "{$shipCopy['in_transit_body']} ({$code})",
                    '/requests/' . $req->id . '/track',
                    $ctx['buyerSourceKey'],
                    $ctx['buyerSourceLabel'],
                    $trackingRow?->order_id,
                    $trackingRow?->id,
                    $shopId ? 'shop' : null,
                    $shopId,
                    $shopId ? ['shop_name' => $shopName] : []
                );
            }
            return;
        }

        if ($next === 'DELIVERED') {
            $req->update(['status' => 'AT_SHOP']);
            if ($rJob) {
                $rJob->update(['status' => 'AT_SHOP']);
            }
            $trackingRow = Tracking::recordEvent($req->fresh(), 'AT_SHOP', $shipCopy['delivered_title'], [
                'delivery_job_id' => $delivery->id,
                'tracking_code' => $code,
                'location_text' => $shopName,
            ]);

            $this->notifyUser(
                $req->customer_id,
                'delivery_milestone',
                'success',
                $shipCopy['delivered_title'],
                "{$shipCopy['delivered_body']} ({$code})",
                '/requests/' . $req->id . '/track',
                $ctx['buyerSourceKey'],
                $ctx['buyerSourceLabel'],
                $trackingRow?->order_id,
                $trackingRow?->id,
                $shopId ? 'shop' : null,
                $shopId,
                $shopId ? ['shop_name' => $shopName] : []
            );

            $this->notifyUser(
                $ctx['vendorUserId'],
                'delivery_milestone',
                'info',
                $shipCopy['vendor_delivered_title'],
                "Courier handed over Request #{$req->id} ({$req->title}) at your reception bench.",
                '/vendor/dashboard?tab=assigned_jobs',
                $ctx['sellerSourceKey'],
                $ctx['sellerSourceLabel'],
                $trackingRow?->order_id,
                $trackingRow?->id
            );
        }
    }

    /**
     * @param  array<string, mixed>  $ctx
     */
    protected function syncWarrantyReplacementLifecycle(DeliveryJob $delivery, string $next, array $ctx): void
    {
        $req = $ctx['req'];
        $code = $ctx['code'];

        if (in_array($next, ['SCHEDULED', 'DISPATCHED'], true)) {
            Tracking::recordEvent($req->fresh(), 'WARRANTY_REPLACEMENT_DISPATCHED', 'Warranty replacement courier assigned', [
                'delivery_job_id' => $delivery->id,
                'tracking_code' => $code,
                'location_text' => $delivery->pickup_address,
            ]);
            return;
        }

        if (in_array($next, ['PICKED_UP', 'IN_TRANSIT'], true)) {
            $trackingRow = Tracking::recordEvent(
                $req->fresh(),
                $next === 'IN_TRANSIT' ? 'OUT_FOR_DELIVERY' : 'PICKED_UP',
                $next === 'IN_TRANSIT' ? 'Warranty replacement out for delivery' : 'Warranty replacement picked up from store',
                [
                    'delivery_job_id' => $delivery->id,
                    'tracking_code' => $code,
                    'location_text' => $delivery->dropoff_address,
                ]
            );
            if ($next === 'IN_TRANSIT') {
                $this->notifyUser(
                    $req->customer_id,
                    'delivery_milestone',
                    'info',
                    'Warranty Replacement Out for Delivery',
                    "Your replacement parcel ({$code}) is out for delivery. Share code {$delivery->dropoff_otp} on arrival.",
                    '/requests/' . $req->id . '/track',
                    $ctx['buyerSourceKey'],
                    $ctx['buyerSourceLabel'],
                    $trackingRow?->order_id,
                    $trackingRow?->id
                );
            }
            return;
        }

        if ($next === 'DELIVERED') {
            $trackingRow = Tracking::recordEvent($req->fresh(), 'WARRANTY_REPLACEMENT_DELIVERED', 'Warranty replacement delivered', [
                'delivery_job_id' => $delivery->id,
                'tracking_code' => $code,
                'location_text' => $delivery->dropoff_address,
            ]);
            $this->notifyUser(
                $req->customer_id,
                'delivery_milestone',
                'success',
                'Warranty Replacement Delivered',
                "Your warranty replacement parcel ({$code}) has been delivered.",
                '/requests/' . $req->id . '/track',
                $ctx['buyerSourceKey'],
                $ctx['buyerSourceLabel'],
                $trackingRow?->order_id,
                $trackingRow?->id
            );
            $this->notifyUser(
                $ctx['vendorUserId'],
                'delivery_milestone',
                'success',
                'Warranty Replacement Delivered',
                "Replacement parcel for Order #{$req->id} ({$code}) was delivered to the customer.",
                '/vendor/dashboard?tab=spare_parts',
                $ctx['sellerSourceKey'],
                $ctx['sellerSourceLabel'],
                $trackingRow?->order_id,
                $trackingRow?->id
            );
        }
    }

    /**
     * @param  array<string, mixed>  $ctx
     */
    protected function syncSparePartCompletion(DeliveryJob $delivery, string $next, $now, array $ctx): void
    {
        $req = $ctx['req'];
        $rJob = $ctx['rJob'];
        $shipCopy = $ctx['shipCopy'];
        $code = $ctx['code'];
        $shopId = $ctx['shopId'];
        $shopName = $ctx['shopName'];

        if (in_array($next, ['SCHEDULED', 'DISPATCHED'], true)) {
            if (!in_array(strtoupper((string) $req->status), ['OUT_FOR_DELIVERY', 'RETURNING', 'COMPLETED', 'RETURNED_TO_CUSTOMER'], true)) {
                $req->update(['status' => 'READY_FOR_DISPATCH']);
            }
            if ($rJob && !in_array(strtoupper((string) $rJob->status), ['RETURNING', 'COMPLETED'], true)) {
                $rJob->update(['status' => 'READY_TO_RETURN']);
            }
            Tracking::recordEvent(
                $req->fresh(),
                'READY_FOR_DISPATCH',
                $next === 'DISPATCHED' ? 'Courier heading to store' : $shipCopy['accepted_title'],
                [
                    'delivery_job_id' => $delivery->id,
                    'tracking_code' => $code,
                    'location_text' => $delivery->pickup_address,
                ]
            );
            return;
        }

        if ($next === 'PICKED_UP') {
            Tracking::recordEvent($req->fresh(), 'PICKED_UP', 'Parcel picked up from store', [
                'delivery_job_id' => $delivery->id,
                'tracking_code' => $code,
                'location_text' => $delivery->pickup_address,
            ]);
            return;
        }

        if ($next === 'IN_TRANSIT') {
            $req->update(['status' => 'OUT_FOR_DELIVERY']);
            if ($rJob) {
                $rJob->update(['status' => 'RETURNING']);
            }
            $trackingRow = Tracking::recordEvent($req->fresh(), 'OUT_FOR_DELIVERY', $shipCopy['in_transit_title'], [
                'delivery_job_id' => $delivery->id,
                'tracking_code' => $code,
                'location_text' => $delivery->dropoff_address,
            ]);

            $this->notifyUser(
                $req->customer_id,
                'delivery_milestone',
                'info',
                $shipCopy['in_transit_title'],
                "{$shipCopy['in_transit_body']} ({$code}) — Code: {$delivery->dropoff_otp}.",
                '/requests/' . $req->id . '/track',
                $ctx['buyerSourceKey'],
                $ctx['buyerSourceLabel'],
                $trackingRow?->order_id,
                $trackingRow?->id,
                $shopId ? 'shop' : null,
                $shopId,
                $shopId ? ['shop_name' => $shopName] : []
            );
            return;
        }

        if ($next === 'DELIVERED') {
            $req->update(['status' => 'COMPLETED']);

            if ($rJob) {
                $rJob->update([
                    'status' => 'COMPLETED',
                    'completed_at' => $rJob->completed_at ?? $now,
                ]);

                VendorBranchController::settleCompletedJobFinancials(
                    $rJob->fresh(['repairRequest', 'shop.vendorProfile'])
                );
            }

            $trackingRow = Tracking::recordEvent($req->fresh(), 'COMPLETED', $shipCopy['delivered_title'], [
                'delivery_job_id' => $delivery->id,
                'tracking_code' => $code,
                'location_text' => $delivery->dropoff_address,
            ]);

            $this->notifyUser(
                $req->customer_id,
                'delivery_milestone',
                'success',
                $shipCopy['delivered_title'],
                "{$shipCopy['delivered_body']} ({$code})",
                '/requests/' . $req->id . '/track',
                $ctx['buyerSourceKey'],
                $ctx['buyerSourceLabel'],
                $trackingRow?->order_id,
                $trackingRow?->id,
                $shopId ? 'shop' : null,
                $shopId,
                $shopId ? ['shop_name' => $shopName] : []
            );

            $this->notifyUser(
                $ctx['vendorUserId'],
                'delivery_milestone',
                'success',
                $shipCopy['vendor_delivered_title'],
                "Spare parts order #{$req->id} ({$code}) was delivered to the customer and records updated.",
                '/vendor/dashboard?tab=spare_parts',
                $ctx['sellerSourceKey'],
                $ctx['sellerSourceLabel'],
                $trackingRow?->order_id,
                $trackingRow?->id
            );
        }
    }

    /**
     * @param  array<string, mixed>  $ctx
     */
    protected function syncToCustomerDelivery(DeliveryJob $delivery, string $next, $now, array $ctx): void
    {
        $req = $ctx['req'];
        $rJob = $ctx['rJob'];
        $shipCopy = $ctx['shipCopy'];
        $code = $ctx['code'];
        $shopId = $ctx['shopId'];
        $shopName = $ctx['shopName'];

        if (in_array($next, ['SCHEDULED', 'DISPATCHED'], true)) {
            $req->update(['status' => 'RETURN_SCHEDULED']);
            if ($rJob) {
                $rJob->update(['status' => 'READY_TO_RETURN']);
            }
            Tracking::recordEvent(
                $req->fresh(),
                'RETURN_SCHEDULED',
                $next === 'DISPATCHED' ? 'Courier heading to workshop' : $shipCopy['accepted_title'],
                [
                    'delivery_job_id' => $delivery->id,
                    'tracking_code' => $code,
                    'location_text' => $delivery->pickup_address,
                ]
            );
            return;
        }

        if ($next === 'PICKED_UP') {
            Tracking::recordEvent($req->fresh(), 'PICKED_UP', 'Picked up from workshop', [
                'delivery_job_id' => $delivery->id,
                'tracking_code' => $code,
                'location_text' => $delivery->pickup_address,
            ]);
            return;
        }

        if ($next === 'IN_TRANSIT') {
            $req->update(['status' => 'RETURNING']);
            if ($rJob) {
                $rJob->update(['status' => 'RETURNING']);
            }
            $trackingRow = Tracking::recordEvent($req->fresh(), 'RETURNING', $shipCopy['in_transit_title'], [
                'delivery_job_id' => $delivery->id,
                'tracking_code' => $code,
                'location_text' => $delivery->dropoff_address,
            ]);

            $this->notifyUser(
                $req->customer_id,
                'delivery_milestone',
                'info',
                $shipCopy['in_transit_title'],
                "{$shipCopy['in_transit_body']} ({$code}) — Code: {$delivery->dropoff_otp}.",
                '/requests/' . $req->id . '/track',
                $ctx['buyerSourceKey'],
                $ctx['buyerSourceLabel'],
                $trackingRow?->order_id,
                $trackingRow?->id,
                $shopId ? 'shop' : null,
                $shopId,
                $shopId ? ['shop_name' => $shopName] : []
            );
            return;
        }

        if ($next === 'DELIVERED') {
            $wasDeclinedQuote = $rJob && $rJob->customer_approved === false;
            $req->update(['status' => $wasDeclinedQuote ? 'RETURNED_TO_CUSTOMER' : 'COMPLETED']);

            if ($rJob) {
                $rJob->update([
                    'status' => 'COMPLETED',
                    'completed_at' => $rJob->completed_at ?? $now,
                ]);

                if (!$wasDeclinedQuote) {
                    VendorBranchController::settleCompletedJobFinancials(
                        $rJob->fresh(['repairRequest', 'shop.vendorProfile'])
                    );
                }
            }

            $trackingRow = Tracking::recordEvent(
                $req->fresh(),
                $wasDeclinedQuote ? 'RETURNED_TO_CUSTOMER' : 'COMPLETED',
                $wasDeclinedQuote ? 'Returned to customer' : $shipCopy['delivered_title'],
                [
                    'delivery_job_id' => $delivery->id,
                    'tracking_code' => $code,
                    'location_text' => $delivery->dropoff_address,
                ]
            );

            $this->notifyUser(
                $req->customer_id,
                'delivery_milestone',
                'success',
                $wasDeclinedQuote ? 'Device Returned' : $shipCopy['delivered_title'],
                $wasDeclinedQuote
                    ? "Your un-repaired device ({$code}) has been returned and signed off."
                    : "{$shipCopy['delivered_body']} ({$code})",
                '/requests/' . $req->id . '/track',
                $ctx['buyerSourceKey'],
                $ctx['buyerSourceLabel'],
                $trackingRow?->order_id,
                $trackingRow?->id,
                $shopId ? 'shop' : null,
                $shopId,
                $shopId ? ['shop_name' => $shopName] : []
            );

            $this->notifyUser(
                $ctx['vendorUserId'],
                'delivery_milestone',
                'success',
                $shipCopy['vendor_delivered_title'],
                "Request #{$req->id} ({$code}) was delivered to the customer and order records updated.",
                '/vendor/dashboard?tab=assigned_jobs',
                $ctx['sellerSourceKey'],
                $ctx['sellerSourceLabel'],
                $trackingRow?->order_id,
                $trackingRow?->id
            );
        }
    }

    private function notifyUser(
        ?int $userId,
        string $type,
        string $severity,
        string $title,
        string $message,
        string $actionUrl,
        ?string $sourceKey = null,
        ?string $sourceLabel = null,
        ?int $orderId = null,
        ?int $trackingId = null,
        ?string $entityType = null,
        ?int $entityId = null,
        array $meta = []
    ): void {
        if (!$userId) {
            return;
        }

        $user = User::find($userId);
        if ($user) {
            app(MultiChannelNotificationService::class)->notifyUser(
                user: $user,
                eventType: $type,
                title: $title,
                message: $message,
                actionUrl: $actionUrl,
                severity: $severity,
                sourceKey: $sourceKey,
                sourceLabel: $sourceLabel,
                orderId: $orderId,
                trackingId: $trackingId,
                sourceEntityType: $entityType,
                sourceEntityId: $entityId,
                meta: $meta
            );
            return;
        }

        UserNotification::create([
            'user_id' => $userId,
            'type' => $type,
            'source_key' => $sourceKey,
            'source_label' => $sourceLabel,
            'source_entity_type' => $entityType,
            'source_entity_id' => $entityId,
            'order_id' => $orderId,
            'tracking_id' => $trackingId,
            'severity' => $severity,
            'title' => $title,
            'message' => $message,
            'action_url' => $actionUrl,
            'meta' => $meta ?: null,
            'is_read' => false,
        ]);
    }
}
