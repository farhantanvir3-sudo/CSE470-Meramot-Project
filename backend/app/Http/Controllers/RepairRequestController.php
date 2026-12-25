<?php

namespace App\Http\Controllers;

use App\Models\AIChatMessage;
use App\Models\IssuedWarranty;
use App\Models\RepairRequest;
use App\Models\RepairShop;
use App\Models\User;
use App\Models\VendorProfile;
use App\Services\MediaUploadService;
use App\Services\OrderWorkflowResolver;
use App\Services\WarrantyLifecycleService;
use App\Support\InputSanitizer;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * ============================================================================
 * FEATURE R7: Customer Repair Request Posting, History & Lifecycle Tracking
 * ============================================================================
 * Assigned Member: Shanid Sajjatuz Islam [Student ID: 23201465]
 * Merged Lifecycle: Farhan Tanvir [22299179] (Dual-Path, Dual-Quote & Requests Hub)
 * Views Rendered (from root `frontend/views/`):
 *   - requests/index.blade.php
 *   - requests/create.blade.php
 *   - requests/track.blade.php
 * ============================================================================
 */
class RepairRequestController extends Controller
{
    private static function hasTableCached(string $table): bool
    {
        static $cache = [];
        if (app()->environment('testing')) {
            return \Illuminate\Support\Facades\Schema::hasTable($table);
        }
        if (array_key_exists($table, $cache)) {
            return $cache[$table];
        }
        $exists = (bool) \Illuminate\Support\Facades\Cache::remember(
            "meramot.schema.table.{$table}",
            3600,
            fn () => \Illuminate\Support\Facades\Schema::hasTable($table)
        );
        $cache[$table] = $exists;
        return $exists;
    }

    /**
     * Redirect non-customer roles to their designated operational portal.
     */
    private function redirectForNonCustomer(User $user)
    {
        return match ($user->role) {
            'admin' => redirect('/admin')
                ->with('warning', 'Platform administrators manage operations from the Admin Console and do not hold customer orders.'),
            'vendor' => redirect('/vendor/dashboard'),
            'delivery_agent', 'delivery' => redirect('/delivery'),
            default => redirect('/'),
        };
    }

    /**
     * Customer "My Repair Requests & Direct Orders" Hub.
     * Routes: GET /requests, GET /orders
     */
    public function index(Request $request)
    {
        $statusFilter = strtoupper((string) $request->query('filter', 'ALL'));
        $user = $request->user();

        if (!$user) {
            return redirect()->guest(route('login'))
                ->with('warning', 'Please sign in to view your repair requests and past orders.');
        }

        // Vendors can purchase spare parts from other vendors and view those purchases on `/orders`
        if ($user->role !== 'customer' && !($user->role === 'vendor' && $request->is('orders'))) {
            return $this->redirectForNonCustomer($user);
        }

        app(WarrantyLifecycleService::class)->ensureCompletedOrderWarrantiesForCustomer((int) $user->id);

        $query = RepairRequest::with([
                'bids.shop',
                'requestedShop.vendorProfile',
                'repairJob.shop.vendorProfile',
                'customer',
                'review',
                'deliveryJobs',
                'payments',
                'invoices',
                'order',
                'issuedWarranties.claims.reviewer',
                'issuedWarranties.sparePartListing',
            ])
            ->where('customer_id', $user->id)
            ->orderByDesc('created_at');

        if ($statusFilter === 'BIDDING') {
            $query->where('status', 'BIDDING');
        } elseif ($statusFilter === 'DIRECT') {
            $query->whereIn('source', ['DIRECT_SERVICE', 'DIRECT_CUSTOM_SHOP']);
        } elseif ($statusFilter === 'ACTIVE') {
            $query->whereIn('status', [
                'PENDING', 'ASSIGNED', 'PICKUP_SCHEDULED', 'PICKED_UP',
                'AT_SHOP', 'DIAGNOSING', 'WAITING_APPROVAL', 'REPAIRING',
                'RETURN_SCHEDULED', 'RETURNING',
            ]);
        } elseif ($statusFilter === 'COMPLETED') {
            $query->whereIn('status', ['COMPLETED', 'RETURNED_TO_CUSTOMER']);
        } elseif ($statusFilter === 'WARRANTY') {
            $query->whereHas('issuedWarranties');
        }

        $requests = $query->paginate(12)->withQueryString();

        $customerWarranties = self::hasTableCached('issued_warranties')
            ? IssuedWarranty::with(['claims.reviewer', 'shop', 'sparePartListing', 'repairRequest'])
                ->where('customer_id', $user->id)
                ->orderByRaw("CASE WHEN status = 'ACTIVE' AND expires_at >= CURRENT_TIMESTAMP THEN 0 ELSE 1 END")
                ->orderByDesc('expires_at')
                ->get()
            : collect();

        return view('requests.index', compact('requests', 'statusFilter', 'customerWarranties'));
    }

    /**
     * Show repair request submission form.
     * Route: GET /requests/create
     */
    public function create(Request $request)
    {
        if ($user = $request->user()) {
            if ($user->role !== 'customer') {
                return $this->redirectForNonCustomer($user);
            }
            if ($user->isBanned()) {
                return redirect('/requests')
                    ->with('error', 'Account Restricted: Banned accounts cannot post new repair requests. You may still view and track your ongoing and past orders.');
            }
        }

        $selectedShop = $request->filled('shop_id')
            ? RepairShop::where('is_active', true)->where('is_public', true)->find($request->query('shop_id'))
            : null;
        if ($selectedShop && $selectedShop->isPureSparePartsWholesaler()) {
            return redirect()->route('shops.show', $selectedShop->slug)
                ->with('info', "{$selectedShop->name} operates exclusively as a Spare Parts Store. Browse and order available parts below.");
        }
        $rawDeviceType = trim((string) $request->query('device_type', ''));
        $normalizedDeviceType = $rawDeviceType !== ''
            ? app(\App\Services\GeminiHydrogenService::class)->normalizeDeviceType($rawDeviceType)
            : '';
        $prefilledIssue = trim((string) ($request->query('issue_title') ?: $request->query('issue', '')));
        $mistriPrefill = [
            'device_type' => $normalizedDeviceType,
            'brand' => trim((string) $request->query('brand', '')),
            'model_name' => trim((string) $request->query('model_name', '')),
            'year' => trim((string) $request->query('year', '')),
            'specs' => trim((string) $request->query('specs', '')),
            'issue_category' => trim((string) $request->query('issue_category', '')),
            'issue' => $prefilledIssue,
            'issue_description' => trim((string) $request->query('issue_description', '')),
            'estimated_cost' => trim((string) $request->query('estimated_cost', '')),
            'model_uncertain' => filter_var($request->query('model_uncertain', false), FILTER_VALIDATE_BOOLEAN),
            'from' => trim((string) $request->query('from', '')),
        ];

        if ($mistriPrefill['brand'] !== '' || $mistriPrefill['model_name'] !== '') {
            $specLookup = app(\App\Services\GadgetSpecLookupService::class);
            if ($mistriPrefill['brand'] !== '') {
                $mistriPrefill['brand'] = $specLookup->formatBrandUpper($mistriPrefill['brand']);
            }
            if ($mistriPrefill['model_name'] !== '') {
                $mistriPrefill['model_name'] = $specLookup->formatModelUpper($mistriPrefill['model_name'], $mistriPrefill['brand']);
                if (!$mistriPrefill['model_uncertain'] && ($mistriPrefill['year'] === '' || $mistriPrefill['specs'] === '')) {
                    $resolvedSpec = $specLookup->lookup(
                        $mistriPrefill['brand'],
                        $mistriPrefill['model_name'],
                        $normalizedDeviceType !== '' ? $normalizedDeviceType : null
                    );
                    if (is_array($resolvedSpec)) {
                        if ($mistriPrefill['brand'] === '' && !empty($resolvedSpec['brand'])) {
                            $mistriPrefill['brand'] = $resolvedSpec['brand'];
                        }
                        if ($mistriPrefill['year'] === '' && !empty($resolvedSpec['year'])) {
                            $mistriPrefill['year'] = $resolvedSpec['year'];
                        }
                        if ($mistriPrefill['specs'] === '' && !empty($resolvedSpec['specs'])) {
                            $mistriPrefill['specs'] = $resolvedSpec['specs'];
                        }
                    }
                }
            }
        }

        $mistriDraftPhotos = [];
        if ($request->filled('chat_session_id') && ($authUser = $request->user())) {
            $attachmentGroups = AIChatMessage::where('ai_chat_session_id', (int) $request->query('chat_session_id'))
                ->whereHas('session', fn ($q) => $q->where('user_id', (int) $authUser->id))
                ->whereNotNull('attachments')
                ->orderBy('id')
                ->pluck('attachments');

            foreach ($attachmentGroups as $group) {
                if (!is_array($group)) {
                    continue;
                }
                foreach ($group as $src) {
                    if (is_string($src) && str_starts_with($src, 'data:image/') && !in_array($src, $mistriDraftPhotos, true)) {
                        $mistriDraftPhotos[] = $src;
                        if (count($mistriDraftPhotos) >= 5) {
                            break 2;
                        }
                    }
                }
            }
        }

        return view('requests.create', compact('selectedShop', 'prefilledIssue', 'mistriPrefill', 'mistriDraftPhotos'));
    }

    /**
     * Store newly posted repair request and open reverse bidding (Path A: Marketplace).
     * Route: POST /requests
     */
    public function store(Request $request)
    {
        $user = $request->user();
        if (!$user) {
            return $request->expectsJson()
                ? response()->json(['message' => 'Authentication required.'], 401)
                : redirect()->guest(route('login'))
                    ->with('warning', 'Please sign in as a customer to publish a repair request.');
        }

        if ($user->role !== 'customer') {
            return $request->expectsJson()
                ? response()->json(['message' => 'Only customer accounts can post repair requests.'], 403)
                : $this->redirectForNonCustomer($user);
        }
        if ($user->isBanned()) {
            return $request->expectsJson()
                ? response()->json(['message' => 'Account Restricted: Banned accounts cannot post repair requests.'], 403)
                : redirect('/requests')
                    ->with('error', 'Account Restricted: Banned accounts cannot post new repair requests. You may still view and track your ongoing and past orders.');
        }

        $validated = $request->validate([
            'device_type' => 'required|string|max:100',
            'brand' => 'required|string|max:100',
            'model_name' => 'required|string|max:150',
            'year' => 'nullable|string|max:20',
            'specs' => 'nullable|string|max:150',
            'serial_number' => 'nullable|string|max:100',
            'issue_category' => 'nullable|string|max:120',
            'issue_title' => 'required|string|max:255',
            'issue_description' => 'required|string',
            'mode' => 'nullable|in:CHECKUP_ONLY,DIRECT_REPAIR,CHECKUP_AND_REPAIR',
            'preferred_service_type' => 'required_without_all:pickup_method,return_method|nullable|in:pickup_dropoff,walk_in,technician_home_visit,on_site',
            'pickup_method' => 'nullable|in:IN_SHOP,COURIER',
            'return_method' => 'nullable|in:IN_SHOP,COURIER',
            'contact_phone' => 'nullable|string|max:30',
            'pickup_address' => 'nullable|string|max:500',
            'area' => 'nullable|string|max:120',
            'city' => 'nullable|string|max:100',
            'estimated_budget' => 'nullable|numeric|min:0|max:1000000',
            'preferred_shop_id' => 'nullable|integer|exists:repair_shops,id',
            'photos' => 'nullable|array|max:5',
            'photos.*' => 'nullable|file|mimetypes:image/jpeg,image/pjpeg,image/png,image/webp,image/gif,image/bmp,image/avif|max:15360',
        ]);

        $photoPaths = null;
        if ($request->hasFile('photos')) {
            $photoPaths = [];
            foreach ($request->file('photos') as $photo) {
                if (app()->runningUnitTests()) {
                    $photoPaths[] = $photo->store('repair-requests', 'public');
                } else {
                    $encoded = MediaUploadService::encode($photo, 1400, 82);
                    if ($encoded !== null) {
                        $photoPaths[] = $encoded;
                    }
                }
            }
        }

        $customerId = $user->id;
        $requestedShopId = $validated['preferred_shop_id'] ?? null;
        $targetShop = $requestedShopId ? RepairShop::find($requestedShopId) : null;

        $rawPickupMethod = strtoupper(trim((string) ($validated['pickup_method'] ?? '')));
        $rawReturnMethod = strtoupper(trim((string) ($validated['return_method'] ?? '')));
        $serviceType = (string) ($validated['preferred_service_type'] ?? '');
        $isOnSiteHomeVisit = $request->boolean('on_site_visit')
            || $request->input('preferred_service_type') === 'on_site'
            || $serviceType === 'technician_home_visit';

        if ($isOnSiteHomeVisit) {
            $pickupMethod = 'IN_SHOP';
            $returnMethod = 'IN_SHOP';
            $pickupFee = 0.00;
            $returnFee = 0.00;
            $serviceType = 'technician_home_visit';
        } elseif ($rawPickupMethod !== '' || $rawReturnMethod !== '') {
            $pickupMethod = $rawPickupMethod !== '' ? $rawPickupMethod : 'IN_SHOP';
            $returnMethod = $rawReturnMethod !== '' ? $rawReturnMethod : 'IN_SHOP';
            if ($serviceType === '') {
                $serviceType = ($pickupMethod === 'COURIER' || $returnMethod === 'COURIER') ? 'pickup_dropoff' : 'walk_in';
            }
            $pickupFee = $pickupMethod === 'COURIER' ? \App\Services\OrderPricingEngine::REPAIR_REGULAR_LEG_FEE : 0.00;
            $returnFee = $returnMethod === 'COURIER' ? \App\Services\OrderPricingEngine::REPAIR_REGULAR_LEG_FEE : 0.00;
        } elseif ($serviceType === 'pickup_dropoff') {
            $pickupMethod = 'COURIER';
            $returnMethod = 'COURIER';
            $pickupFee = \App\Services\OrderPricingEngine::REPAIR_REGULAR_LEG_FEE;
            $returnFee = \App\Services\OrderPricingEngine::REPAIR_REGULAR_LEG_FEE;
        } else {
            $pickupMethod = 'IN_SHOP';
            $returnMethod = 'IN_SHOP';
            $pickupFee = 0.00;
            $returnFee = 0.00;
        }

        if ($targetShop) {
            if ($targetShop->isPureSparePartsWholesaler()) {
                throw ValidationException::withMessages([
                    'preferred_shop_id' => "{$targetShop->name} operates exclusively as a Spare Parts Store and does not accept repair bookings.",
                ]);
            }
            if (($pickupMethod === 'COURIER' || $returnMethod === 'COURIER' || $serviceType === 'pickup_dropoff') && !$targetShop->supportsCourierPickup()) {
                $errKey = $rawPickupMethod !== '' || $rawReturnMethod !== '' ? 'pickup_method' : 'preferred_service_type';
                throw ValidationException::withMessages([
                    $errKey => "{$targetShop->name} offers In-Shop Walk-In repair only and does not support Courier Pickup or Delivery.",
                ]);
            }
            if (($pickupMethod === 'IN_SHOP' || $returnMethod === 'IN_SHOP' || $serviceType === 'walk_in') && !$targetShop->supportsInShopRepair()) {
                $errKey = $rawPickupMethod !== '' || $rawReturnMethod !== '' ? 'pickup_method' : 'preferred_service_type';
                throw ValidationException::withMessages([
                    $errKey => "{$targetShop->name} operates via Courier Pickup & Return only and does not accept walk-in drop-offs or pickups.",
                ]);
            }
        }

        $cityName = trim((string) ($validated['city'] ?? 'Dhaka')) ?: 'Dhaka';
        $areaName = trim((string) ($validated['area'] ?? ''));

        $fullAddress = trim((string) ($validated['pickup_address'] ?? ''));
        if ($areaName !== '' && $fullAddress !== '' && !str_contains(strtolower($fullAddress), strtolower($areaName))) {
            $fullAddress .= ', ' . $areaName;
            if (!str_contains(strtolower($areaName), strtolower($cityName)) && !str_contains(strtolower($fullAddress), strtolower($cityName))) {
                $fullAddress .= ', ' . $cityName;
            }
        } elseif ($areaName !== '' && $fullAddress === '') {
            $fullAddress = str_contains(strtolower($areaName), strtolower($cityName))
                ? $areaName
                : ($areaName . ', ' . $cityName);
        }

        // Preserve optional hardware metadata cleanly in description and validate strict fields together
        $customErrors = [];
        $extraMeta = [];
        $cleanYear = InputSanitizer::sanitizeDigits($validated['year'] ?? null);
        if ($cleanYear !== null) {
            if (!ctype_digit($cleanYear) || (int) $cleanYear < 1980 || (int) $cleanYear > ((int) date('Y') + 1)) {
                $customErrors['year'] = 'Please enter a valid 4-digit purchase year between 1980 and ' . ((int) date('Y') + 1) . '.';
            } else {
                $extraMeta[] = 'Year: ' . $cleanYear;
            }
        }
        if (!empty($validated['specs'])) {
            $extraMeta[] = 'Specs: ' . trim($validated['specs']);
        }
        if (!empty($validated['estimated_budget'])) {
            $extraMeta[] = 'Customer Expected Budget: ৳' . number_format((float) $validated['estimated_budget']);
        }

        $enrichedDescription = $validated['issue_description'];
        if (!empty($extraMeta)) {
            $enrichedDescription .= "\n\n[" . implode(' • ', $extraMeta) . ']';
        }

        $authUser = $request->user();
        $contactPhone = InputSanitizer::sanitizePhone($validated['contact_phone'] ?? $authUser?->phone ?? null) ?? '';

        if ($authUser && $contactPhone === '') {
            $customErrors['contact_phone'] = 'Please enter your contact phone number (or save it in your Profile Dashboard) so workshops and riders can reach you.';
        } elseif ($contactPhone !== '' && !InputSanitizer::isValidBdPhone($contactPhone)) {
            $customErrors['contact_phone'] = 'Please enter a valid Bangladeshi mobile number (e.g. 01712345678).';
        }

        if (!empty($customErrors)) {
            throw ValidationException::withMessages($customErrors);
        }

        if ($authUser) {
            $profileUpdates = [];
            if (empty($authUser->phone) && $contactPhone !== '') {
                $profileUpdates['phone'] = $contactPhone;
            }
            if (empty($authUser->address) && $fullAddress !== '') {
                $profileUpdates['address'] = $fullAddress;
                $profileUpdates['city'] = $cityName;
                if ($areaName !== '') {
                    $profileUpdates['area'] = $areaName;
                }
            }
            if (!empty($profileUpdates)) {
                $authUser->update($profileUpdates);
            }
        }

        $dropoffAddress = $targetShop
            ? ($targetShop->address ?: ($targetShop->area . ', ' . $targetShop->city))
            : null;

        $resolvedCategory = trim((string) ($validated['issue_category'] ?? ''));
        if (
            ($resolvedCategory === '' || $resolvedCategory === 'Other' || $request->boolean('ai_auto_classify'))
            && mb_strlen(trim((string) $validated['issue_description'])) >= 10
            && !app()->environment('testing')
        ) {
            try {
                $gemini = app(\App\Services\GeminiHydrogenService::class);
                if ($gemini->isConfigured()) {
                    $cls = $gemini->classifyIssueCategory((string) $validated['issue_description']);
                    if (!empty($cls['ok']) && !empty($cls['issueCategory'])) {
                        $resolvedCategory = trim((string) $cls['issueCategory']);
                    }
                }
            } catch (\Throwable $e) {
                // Keep submitted category on classification timeout/error
            }
        }

        $resolvedMode = strtoupper(trim((string) ($validated['mode'] ?? 'CHECKUP_AND_REPAIR')));
        if (!in_array($resolvedMode, ['CHECKUP_ONLY', 'DIRECT_REPAIR', 'CHECKUP_AND_REPAIR'], true)) {
            $resolvedMode = 'CHECKUP_AND_REPAIR';
        }

        $repairRequest = RepairRequest::create([
            'customer_id' => $customerId,
            'source' => $requestedShopId ? 'DIRECT_CUSTOM_SHOP' : 'MARKETPLACE',
            'requested_shop_id' => $requestedShopId,
            'title' => $validated['issue_title'],
            'description' => $enrichedDescription,
            'problem' => $enrichedDescription,
            'device_type' => $validated['device_type'],
            'brand' => $validated['brand'],
            'model_name' => $validated['model_name'],
            'serial_number' => $validated['serial_number'] ?? null,
            'issue_category' => $resolvedCategory !== '' ? $resolvedCategory : 'General Hardware Diagnostics',
            'image_urls' => $photoPaths,
            'mode' => $resolvedMode,
            'order_archetype' => OrderWorkflowResolver::ARCHETYPE_CUSTOM_REPAIR,
            'status' => RepairRequest::STATUS_BIDDING,
            'preferred_pickup' => !$isOnSiteHomeVisit && $pickupMethod === 'COURIER',
            'preferred_service_type' => $serviceType,
            'pickup_method' => $pickupMethod,
            'return_method' => $returnMethod,
            'pickup_fee' => $pickupFee,
            'return_fee' => $returnFee,
            'contact_phone' => $contactPhone ?: null,
            'pickup_address' => $fullAddress ?: null,
            'dropoff_address' => $dropoffAddress,
        ]);

        // Feature R13 + R14: Auto-generate AI fault triage, Order/Tracking timeline & workshop alerts
        try {
            $orderRecord = \App\Models\Order::syncFromRepairRequest($repairRequest);
            $trackingRecord = \App\Models\Tracking::recordEvent($repairRequest, 'ORDER_PLACED', 'Repair request published', [
                'actor_user_id' => (int) $customerId,
                'location_text' => $fullAddress ?: $cityName,
            ]);

            if ($authUser) {
                app(\App\Services\NotificationHubService::class)->notify($authUser, [
                    'type' => 'repair_request_created',
                    'source_key' => 'orders',
                    'source_label' => 'Orders & Quotes',
                    'order_id' => $orderRecord?->id,
                    'tracking_id' => $trackingRecord?->id,
                    'severity' => 'info',
                    'title' => "Repair Request #{$repairRequest->id} Posted",
                    'message' => "{$validated['brand']} {$validated['model_name']} ({$validated['issue_title']}) is open for workshop estimates.",
                    'action_url' => '/requests/' . $repairRequest->id . '/track',
                ]);
            }

            app(\App\Services\AISummaryService::class)->summarize(
                $repairRequest,
                (int) $customerId,
                !app()->environment('testing')
            );
            app(\App\Services\MultiChannelNotificationService::class)->notifyVendorsOfNewRequest($repairRequest);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('[RepairRequestController] Post-create AI/Alert hook warning: ' . $e->getMessage());
        }

        return redirect()
            ->route('requests.track', $repairRequest->id)
            ->with('success', 'Repair request published. Verified workshops across your region can now submit initial estimates.');
    }

    /**
     * Track status and bids of a specific repair request.
     * Route: GET /requests/{id}/track
     */
    public function track(Request $request, $id)
    {
        $user = $request->user();
        if (!$user) {
            return $request->expectsJson()
                ? response()->json(['message' => 'Authentication required.'], 401)
                : redirect()->guest(route('login'))
                    ->with('warning', 'Please sign in to view and track this order.');
        }

        $repairRequest = RepairRequest::with([
            'bids' => function ($query) {
                $query->where('status', '!=', 'WITHDRAWN')
                    ->with('shop.vendorProfile')
                    ->orderBy('proposed_cost', 'asc');
            },
            'customer',
            'requestedShop.vendorProfile',
            'repairJob.shop.vendorProfile',
            'repairJob.acceptedBid',
            'deliveryJobs.deliveryAgent.user',
            'payments',
            'review',
            'issuedWarranties.claims.reviewer',
            'issuedWarranties.sparePartListing',
        ])->findOrFail($id);

        if (!$this->canUserViewRepairRequest($user, $repairRequest)) {
            abort(403, 'You are not authorized to view or track this order.');
        }

        if (strtoupper((string) $repairRequest->status) === RepairRequest::STATUS_COMPLETED && $repairRequest->repairJob) {
            app(WarrantyLifecycleService::class)->issueOrderWarrantiesForCompletedJob($repairRequest->repairJob);
            $repairRequest->load(['issuedWarranties.claims.reviewer', 'issuedWarranties.sparePartListing']);
        }

        return view('requests.track', compact('repairRequest'));
    }

    /**
     * Authorize read access to `/requests/{id}/track`.
     * Note: Banned customer owners retain read-only tracking access to their own orders.
     */
    private function canUserViewRepairRequest(User $user, RepairRequest $repairRequest): bool
    {
        $role = strtolower((string) $user->role);

        if ($role === 'admin') {
            return true;
        }

        if ((int) $repairRequest->customer_id === (int) $user->id) {
            return true;
        }

        if ($role === 'vendor') {
            $vendorProfileId = (int) (VendorProfile::where('user_id', $user->id)->value('id') ?? 0);
            if ($vendorProfileId <= 0) {
                return false;
            }

            $assignedShopVpId = (int) ($repairRequest->repairJob?->shop?->vendor_profile_id ?? 0);
            $requestedShopVpId = (int) ($repairRequest->requestedShop?->vendor_profile_id ?? 0);
            if ($assignedShopVpId === $vendorProfileId || $requestedShopVpId === $vendorProfileId) {
                return true;
            }

            $statusUpper = strtoupper((string) $repairRequest->status);
            $sourceUpper = strtoupper((string) ($repairRequest->source ?? 'MARKETPLACE'));
            if (
                in_array($statusUpper, [RepairRequest::STATUS_BIDDING, RepairRequest::STATUS_PENDING], true)
                && $sourceUpper !== 'DIRECT_SERVICE'
                && $sourceUpper !== 'DIRECT_CUSTOM_SHOP'
            ) {
                return $repairRequest->bids
                    ->where('status', '!=', 'WITHDRAWN')
                    ->contains(fn ($bid) => (int) ($bid->shop?->vendor_profile_id ?? 0) === $vendorProfileId);
            }

            return false;
        }

        if (in_array($role, ['delivery_agent', 'delivery'], true)) {
            $agentId = (int) ($user->deliveryAgent?->id ?? 0);
            if ($agentId <= 0) {
                return false;
            }

            return $repairRequest->deliveryJobs
                ->contains(fn ($dj) => (int) ($dj->delivery_agent_id ?? 0) === $agentId);
        }

        return false;
    }
}
