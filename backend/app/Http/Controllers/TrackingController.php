<?php

namespace App\Http\Controllers;

use App\Models\DeliveryAgent;
use App\Models\DeliveryJob;
use App\Models\LocationLog;
use App\Models\RepairRequest;
use App\Models\User;
use App\Services\OrderWorkflowResolver;
use App\Support\BdTime;
use Illuminate\Http\Request;

/**
 * ============================================================================
 * FEATURE R4: Live Delivery Agent GPS Location & Route Sharing
 * ============================================================================
 * Assigned Member: Md. Nafiul Islam [Student ID: 22299035]
 * Sprint: Sprint 3
 * Architectural Layer: Controller (TrackingController)
 * Models Touched: DeliveryJob, LocationLog, DeliveryAgent, RepairRequest
 * View Rendered: frontend/views/tracking/live-map.blade.php
 * ============================================================================
 */
class TrackingController extends Controller
{
    protected const DHAKA_LANDMARKS = [
        'dhanmondi' => [23.7461, 90.3742],
        'elephant road' => [23.7389, 90.3882],
        'multiplan' => [23.7392, 90.3875],
        'gulshan' => [23.7925, 90.4078],
        'banani' => [23.7937, 90.4066],
        'uttara' => [23.8759, 90.3795],
        'mirpur' => [23.8042, 90.3667],
        'mohammadpur' => [23.7662, 90.3589],
        'bashundhara' => [23.8191, 90.4526],
        'badda' => [23.7805, 90.4267],
        'rampura' => [23.7612, 90.4219],
        'khilgaon' => [23.7517, 90.4264],
        'motijheel' => [23.7330, 90.4172],
        'farmgate' => [23.7561, 90.3872],
        'tejgaon' => [23.7639, 90.3994],
        'shahbag' => [23.7381, 90.3958],
        'mohakhali' => [23.7778, 90.4057],
        'baridhara' => [23.8035, 90.4193],
        'lalmatia' => [23.7571, 90.3688],
        'wari' => [23.7174, 90.4178],
        'jatrabari' => [23.7104, 90.4349],
    ];

    /**
     * Render live GPS map tracking view.
     * Route: GET /tracking/{jobId}
     * Resolves DeliveryJob ID, RepairRequest ID, or RepairJob ID seamlessly.
     */
    public function showMap(Request $request, $jobId)
    {
        $job = $this->resolveDeliveryJob($jobId);
        $repairRequest = $job?->repairRequest;

        if (!$job && is_numeric($jobId)) {
            $repairRequest = RepairRequest::with([
                'customer',
                'requestedShop.vendorProfile',
                'repairJob.shop.vendorProfile',
            ])->find((int) $jobId);
        }

        if (!$job && !$repairRequest) {
            return view('tracking.live-map', [
                'job' => null,
                'repairRequest' => null,
                'telemetry' => null,
                'notFoundId' => $jobId,
                'canViewOtp' => false,
                'visible_otp_label' => null,
                'visible_otp_code' => null,
            ]);
        }

        $this->authorizeViewer($request, $repairRequest, $job);

        if ($repairRequest && !$repairRequest->requiresCourierLogistics()) {
            return redirect()
                ->route('requests.track', $repairRequest->id)
                ->with('info', 'This order uses counter handover — live courier GPS is not needed.');
        }

        $telemetry = $this->buildTelemetryPayload($job, $repairRequest);
        $otpMeta = $this->resolveVisibleOtp($request->user(), $repairRequest, $job, $telemetry['direction']);

        return view('tracking.live-map', [
            'job' => $job,
            'repairRequest' => $repairRequest,
            'telemetry' => $telemetry,
            'notFoundId' => null,
            'canViewOtp' => $otpMeta['can_view_otp'],
            'visible_otp_label' => $otpMeta['visible_otp_label'],
            'visible_otp_code' => $otpMeta['visible_otp_code'],
        ]);
    }

    /**
     * Render live GPS tracking strictly by RepairRequest ID without colliding with DeliveryJob IDs.
     * Route: GET /tracking/order/{requestId}
     */
    public function showByOrder(Request $request, int $requestId)
    {
        $repairRequest = RepairRequest::with([
            'customer',
            'requestedShop.vendorProfile',
            'repairJob.shop.vendorProfile',
        ])->findOrFail($requestId);

        $job = DeliveryJob::with([
            'deliveryAgent.user',
            'repairRequest.customer',
            'repairRequest.requestedShop.vendorProfile',
            'repairJob.shop.vendorProfile',
        ])
            ->where('repair_request_id', $repairRequest->id)
            ->latest('id')
            ->first();

        $this->authorizeViewer($request, $repairRequest, $job);

        if (!$repairRequest->requiresCourierLogistics()) {
            return redirect()
                ->route('requests.track', $repairRequest->id)
                ->with('info', 'This order uses counter handover — live courier GPS is not needed.');
        }

        $telemetry = $this->buildTelemetryPayload($job, $repairRequest);
        $otpMeta = $this->resolveVisibleOtp($request->user(), $repairRequest, $job, $telemetry['direction']);

        return view('tracking.live-map', [
            'job' => $job,
            'repairRequest' => $repairRequest,
            'telemetry' => $telemetry,
            'notFoundId' => null,
            'canViewOtp' => $otpMeta['can_view_otp'],
            'visible_otp_label' => $otpMeta['visible_otp_label'],
            'visible_otp_code' => $otpMeta['visible_otp_code'],
        ]);
    }

    /**
     * Real-time JSON telemetry endpoint for 5s live map polling.
     * Route: GET /api/tracking/{jobId}/live & GET /tracking/{jobId}/live
     */
    public function liveTelemetry(Request $request, $jobId)
    {
        $job = $this->resolveDeliveryJob($jobId);
        $repairRequest = $job?->repairRequest;

        if (!$job && is_numeric($jobId)) {
            $repairRequest = RepairRequest::with([
                'customer',
                'requestedShop.vendorProfile',
                'repairJob.shop.vendorProfile',
            ])->find((int) $jobId);
        }

        if (!$job && !$repairRequest) {
            return response()->json([
                'ok' => false,
                'message' => 'Tracking record not found.',
            ], 404);
        }

        $this->authorizeViewer($request, $repairRequest, $job);

        if ($repairRequest && !$repairRequest->requiresCourierLogistics()) {
            return response()->json([
                'ok' => false,
                'message' => 'This order uses counter handover — live courier GPS is not needed.',
            ], 422);
        }

        return response()->json([
            'ok' => true,
            'telemetry' => $this->buildTelemetryPayload($job, $repairRequest),
        ]);
    }

    /**
     * Ingest real-time GPS coordinate ping from rider client / simulator.
     * Route: POST /api/tracking/ping
     */
    public function pingLocation(Request $request)
    {
        $user = $request->user();
        if (!$user) {
            return response()->json([
                'status' => 'error',
                'message' => 'Authentication required.',
            ], 401);
        }

        $validated = $request->validate([
            'delivery_job_id' => 'required|exists:delivery_jobs,id',
            'latitude' => 'required|numeric|between:-90,90',
            'longitude' => 'required|numeric|between:-180,180',
        ]);

        $job = DeliveryJob::with(['deliveryAgent', 'repairRequest', 'repairJob.shop'])
            ->findOrFail($validated['delivery_job_id']);

        $isAdmin = strtolower((string) $user->role) === 'admin';
        $callerAgentId = $user->deliveryAgent?->id;
        $isAssignedRider = $callerAgentId
            && $job->delivery_agent_id
            && (int) $callerAgentId === (int) $job->delivery_agent_id;

        if (!$isAdmin && !$isAssignedRider) {
            return response()->json([
                'status' => 'error',
                'message' => 'Only the assigned delivery rider or an administrator can post GPS pings for this job.',
            ], 403);
        }

        $agentId = $isAssignedRider ? $callerAgentId : $job->delivery_agent_id;

        $lat = round((float) $validated['latitude'], 6);
        $lng = round((float) $validated['longitude'], 6);

        $log = null;
        if ($agentId) {
            $log = LocationLog::create([
                'delivery_job_id' => $job->id,
                'delivery_agent_id' => $agentId,
                'latitude' => $lat,
                'longitude' => $lng,
                'recorded_at' => now(),
            ]);

            DeliveryAgent::where('id', $agentId)->update([
                'current_latitude' => $lat,
                'current_longitude' => $lng,
            ]);
        }

        $job->refresh();

        return response()->json([
            'status' => 'success',
            'data' => $log,
            'telemetry' => $this->buildTelemetryPayload($job, $job->repairRequest),
        ]);
    }

    protected function authorizeViewer(Request $request, ?RepairRequest $req, ?DeliveryJob $job): void
    {
        $viewer = $request->user();
        if (!$viewer) {
            abort(401, 'Please sign in to view live order tracking.');
        }

        $role = strtolower((string) $viewer->role);
        if ($role === 'admin') {
            return;
        }

        if ($req && (int) $viewer->id === (int) $req->customer_id) {
            return;
        }

        $shopVendorUserId = $job?->repairJob?->shop?->vendorProfile?->user_id
            ?? $req?->repairJob?->shop?->vendorProfile?->user_id
            ?? $req?->requestedShop?->vendorProfile?->user_id;

        if ($shopVendorUserId && (int) $viewer->id === (int) $shopVendorUserId) {
            return;
        }

        if ($job && $job->delivery_agent_id) {
            $viewerAgentId = $viewer->deliveryAgent?->id;
            if ($viewerAgentId && (int) $viewerAgentId === (int) $job->delivery_agent_id) {
                return;
            }
        }

        abort(403, 'You are not authorized to view this tracking page.');
    }

    /**
     * Resolve strictly viewer-scoped handover OTP without ever leaking pickup_otp to customers.
     *
     * @return array{visible_otp_label: ?string, visible_otp_code: ?string, can_view_otp: bool}
     */
    protected function resolveVisibleOtp(?User $viewer, ?RepairRequest $req, ?DeliveryJob $job, string $direction): array
    {
        if (!$viewer || !$job) {
            return [
                'visible_otp_label' => null,
                'visible_otp_code' => null,
                'can_view_otp' => false,
            ];
        }

        $isToCustomer = strtoupper($direction) === 'TO_CUSTOMER';
        $isAdmin = strtolower((string) $viewer->role) === 'admin';
        $isCustomer = $req && (int) $viewer->id === (int) $req->customer_id;

        $shopVendorUserId = $job->repairJob?->shop?->vendorProfile?->user_id
            ?? $req?->repairJob?->shop?->vendorProfile?->user_id
            ?? $req?->requestedShop?->vendorProfile?->user_id;
        $isVendor = $shopVendorUserId && (int) $viewer->id === (int) $shopVendorUserId;

        if ($isToCustomer) {
            if ($isCustomer || $isAdmin) {
                $code = $job->dropoff_otp ?: null;
                return [
                    'visible_otp_label' => '4-digit Delivery Code',
                    'visible_otp_code' => $code,
                    'can_view_otp' => !empty($code),
                ];
            }
            if ($isVendor) {
                $code = $job->pickup_otp ?: null;
                return [
                    'visible_otp_label' => '4-digit Release Code',
                    'visible_otp_code' => $code,
                    'can_view_otp' => !empty($code),
                ];
            }
        } else {
            if ($isCustomer || $isAdmin) {
                $code = $job->pickup_otp ?: null;
                return [
                    'visible_otp_label' => '4-digit Pickup Code',
                    'visible_otp_code' => $code,
                    'can_view_otp' => !empty($code),
                ];
            }
            if ($isVendor) {
                $code = $job->dropoff_otp ?: null;
                return [
                    'visible_otp_label' => '4-digit Check-In Code',
                    'visible_otp_code' => $code,
                    'can_view_otp' => !empty($code),
                ];
            }
        }

        return [
            'visible_otp_label' => null,
            'visible_otp_code' => null,
            'can_view_otp' => false,
        ];
    }

    protected function resolveDeliveryJob($jobId): ?DeliveryJob
    {
        $relations = [
            'deliveryAgent.user',
            'repairRequest.customer',
            'repairRequest.requestedShop.vendorProfile',
            'repairJob.shop.vendorProfile',
        ];

        if (!is_numeric($jobId)) {
            return DeliveryJob::with($relations)
                ->where('tracking_code', (string) $jobId)
                ->latest('id')
                ->first();
        }

        $job = DeliveryJob::with($relations)->find((int) $jobId);

        if (!$job) {
            $job = DeliveryJob::with($relations)
                ->where('repair_request_id', (int) $jobId)
                ->orWhere('repair_job_id', (int) $jobId)
                ->latest('id')
                ->first();
        }

        return $job;
    }

    protected function buildTelemetryPayload(?DeliveryJob $job, ?RepairRequest $repairRequest): array
    {
        $shop = $job?->repairJob?->shop ?? $repairRequest?->repairJob?->shop ?? $repairRequest?->requestedShop;
        $shopLat = $shop?->latitude ? (float) $shop->latitude : null;
        $shopLng = $shop?->longitude ? (float) $shop->longitude : null;

        $isPurePartPending = !$job && $repairRequest && OrderWorkflowResolver::isPureSparePart($repairRequest);
        $direction = $job?->direction
            ? strtoupper((string) $job->direction)
            : ($isPurePartPending ? 'TO_CUSTOMER' : 'TO_SHOP');
        $isToCustomer = $direction === 'TO_CUSTOMER';

        $shopAddress = $shop?->public_address
            ?: $shop?->address
            ?: 'Address confirmation required';
        $customerAddress = $repairRequest?->pickup_address
            ?: $repairRequest?->dropoff_address
            ?: 'Address confirmation required';

        if ($job) {
            $pickupAddress = $job->pickup_address ?: ($isToCustomer ? $shopAddress : $customerAddress);
            $dropoffAddress = $job->dropoff_address ?: ($isToCustomer ? $customerAddress : $shopAddress);
        } elseif ($isToCustomer) {
            $pickupAddress = $shopAddress;
            $dropoffAddress = $customerAddress;
        } else {
            $pickupAddress = $customerAddress;
            $dropoffAddress = $shopAddress;
        }

        $shipmentPurpose = $job?->shipment_purpose
            ?: ($repairRequest ? OrderWorkflowResolver::shipmentCopy($repairRequest, $direction)['purpose'] : null);

        $pickupCoords = $isToCustomer && $shopLat && $shopLng
            ? [$shopLat, $shopLng]
            : $this->resolveCoordinatesFromAddress($pickupAddress, [23.7461, 90.3742]);

        $dropoffCoords = !$isToCustomer && $shopLat && $shopLng
            ? [$shopLat, $shopLng]
            : $this->resolveCoordinatesFromAddress($dropoffAddress, [23.7392, 90.3875]);

        $breadcrumbs = [];
        $latestLocation = null;

        if ($job) {
            $logs = LocationLog::where('delivery_job_id', $job->id)
                ->orderBy('id', 'asc')
                ->take(50)
                ->get();

            $latestLocation = $logs->last();
            foreach ($logs as $row) {
                $breadcrumbs[] = [
                    'lat' => round((float) $row->latitude, 6),
                    'lng' => round((float) $row->longitude, 6),
                    'recorded_at' => BdTime::format($row->recorded_at ?? $row->created_at, 'h:i:s A', ''),
                ];
            }
        }

        $riderLat = $latestLocation
            ? (float) $latestLocation->latitude
            : ($job?->deliveryAgent?->current_latitude
                ? (float) $job->deliveryAgent->current_latitude
                : (($pickupCoords[0] + $dropoffCoords[0]) / 2));

        $riderLng = $latestLocation
            ? (float) $latestLocation->longitude
            : ($job?->deliveryAgent?->current_longitude
                ? (float) $job->deliveryAgent->current_longitude
                : (($pickupCoords[1] + $dropoffCoords[1]) / 2));

        $status = strtoupper((string) ($job?->status ?? $repairRequest?->status ?? 'PENDING'));
        $targetCoords = in_array($status, ['PENDING', 'SCHEDULED', 'DISPATCHED'], true)
            ? $pickupCoords
            : $dropoffCoords;

        $distanceKm = $status === 'DELIVERED'
            ? 0.0
            : round($this->haversineKm($riderLat, $riderLng, $targetCoords[0], $targetCoords[1]), 2);

        $etaMinutes = $status === 'DELIVERED'
            ? 0
            : max(3, (int) ceil(($distanceKm / 22.0) * 60));

        $riderName = $job?->rider_name
            ?? $job?->deliveryAgent?->user?->name
            ?? ($job ? 'Awaiting Courier Assignment' : 'Pre-Dispatch Queue');

        $riderPhone = $job?->rider_phone
            ?? $job?->deliveryAgent?->user?->phone
            ?? null;

        return [
            'delivery_job_id' => $job?->id,
            'repair_request_id' => $repairRequest?->id,
            'tracking_code' => $job?->tracking_code ?? ($repairRequest ? ('MRM-REQ-' . $repairRequest->id) : 'N/A'),
            'direction' => $direction,
            'shipment_purpose' => $shipmentPurpose,
            'type' => $job?->type ?? ($repairRequest?->delivery_type ?? 'REGULAR'),
            'status' => $status,
            'rider_name' => $riderName,
            'rider_phone' => $riderPhone,
            'vehicle_type' => strtoupper((string) ($job?->deliveryAgent?->vehicle_type ?? 'MOTORCYCLE')),
            'rider_lat' => round($riderLat, 6),
            'rider_lng' => round($riderLng, 6),
            'pickup_address' => $pickupAddress,
            'pickup_lat' => round($pickupCoords[0], 6),
            'pickup_lng' => round($pickupCoords[1], 6),
            'dropoff_address' => $dropoffAddress,
            'dropoff_lat' => round($dropoffCoords[0], 6),
            'dropoff_lng' => round($dropoffCoords[1], 6),
            'distance_km' => $distanceKm,
            'eta_minutes' => $etaMinutes,
            'breadcrumbs' => $breadcrumbs,
            'last_ping_at' => $latestLocation
                ? (BdTime::parse($latestLocation->recorded_at ?? $latestLocation->created_at)?->diffForHumans() ?? 'Live telemetry ready')
                : 'Live telemetry ready',
        ];
    }

    protected function resolveCoordinatesFromAddress(?string $address, array $fallback): array
    {
        $needle = strtolower((string) $address);
        foreach (self::DHAKA_LANDMARKS as $area => $coords) {
            if (str_contains($needle, $area)) {
                return $coords;
            }
        }
        return $fallback;
    }

    protected function haversineKm(float $lat1, float $lon1, float $lat2, float $lon2): float
    {
        $earthRadius = 6371.0;
        $dLat = deg2rad($lat2 - $lat1);
        $dLon = deg2rad($lon2 - $lon1);
        $a = sin($dLat / 2) ** 2
            + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLon / 2) ** 2;
        return 2 * $earthRadius * asin(min(1.0, sqrt($a)));
    }
}
