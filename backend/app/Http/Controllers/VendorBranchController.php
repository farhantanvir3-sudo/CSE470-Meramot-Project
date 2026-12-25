<?php

namespace App\Http\Controllers;

use App\Models\AiServiceSuggestion;
use App\Models\Bid;
use App\Models\DeliveryJob;
use App\Models\FinancialLedger;
use App\Models\Order;
use App\Models\RepairJob;
use App\Models\RepairRequest;
use App\Models\RepairShop;
use App\Models\ShopService;
use App\Models\SparePartListing;
use App\Models\Tracking;
use App\Models\User;
use App\Models\VendorPayout;
use App\Models\VendorProfile;
use App\Models\Voucher;
use App\Services\BangladeshLocationResolver;
use App\Services\DeliveryLifecycleService;
use App\Services\JobSettlementService;
use App\Services\MarketplaceSearchEngine;
use App\Services\MistriVendorQuoteService;
use App\Services\NotificationHubService;
use App\Services\OrderPricingEngine;
use App\Services\OrderWorkflowResolver;
use App\Services\VendorAnalyticsService;
use App\Support\InputSanitizer;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * ============================================================================
 * FEATURE R11 & R15: Multi-Branch Vendor Expansion & Dual-Address Control Center
 * ============================================================================
 * Refactored per CSE470 Week 4 (MVC/Layered) & Week 8 (Move Method + Extract
 * Class + Extract Method): delegates end-to-end financial/escrow settlement to
 * JobSettlementService and decomposes dashboard/status/branch/bid workflows.
 * ============================================================================
 */
class VendorBranchController extends Controller
{
    /**
     * Render the Vendor Control Center scoped to All Branches or a selected Branch.
     * Route: GET /vendor/dashboard
     */
    public function dashboard(Request $request)
    {
        if ($redirect = $this->guardUnapprovedAuthenticatedVendor($request)) {
            return $redirect;
        }

        $vendorProfile = $this->resolveVendorProfile($request);
        $branches = $this->ensureVendorHasBranches($vendorProfile);
        $branchIds = $branches->pluck('id')->all();

        $selectedParam = (string) $request->query('shop_id', 'all');
        $activeBranch = ($selectedParam !== 'all' && ctype_digit($selectedParam))
            ? $branches->firstWhere('id', (int) $selectedParam)
            : null;
        $selectedShopId = $activeBranch ? (string) $activeBranch->id : 'all';
        $scopedShopIds = $activeBranch ? [$activeBranch->id] : $branchIds;

        [$directOrders, $marketplaceRequests, $sparePartOrders, $activeJobs] =
            $this->loadVendorDashboardOrdersAndJobs($activeBranch, $scopedShopIds);

        $branchMetrics = $this->buildBranchMetrics(
            $branches,
            $activeBranch,
            $scopedShopIds,
            $activeJobs->total(),
            $sparePartOrders->total()
        );

        $vendorPayoutHistory = VendorPayout::with('shop')
            ->whereIn('shop_id', $scopedShopIds)
            ->orderByDesc('id')
            ->limit(25)
            ->get();

        $bangladeshDistricts = array_column(BangladeshLocationResolver::DISTRICTS, 'city');
        sort($bangladeshDistricts);

        [$vendorSpareParts, $vendorSparePartStats, $spSearch, $spFilter] =
            $this->loadVendorSparePartsData($request, $scopedShopIds);

        $sparePartCategories = SparePartController::PART_CATEGORIES;
        $sparePartBrands = SparePartController::POPULAR_BRANDS;
        $vendorAnalytics = app(VendorAnalyticsService::class)->buildAnalytics(
            $vendorProfile,
            $selectedShopId,
            (string) $request->query('period', 'all')
        );

        [$vendorVouchers, $platformFeaturedVouchers, $aiShop, $vendorAiSuggestions] =
            $this->loadVendorVouchersAndSuggestions($vendorProfile, $branches, $activeBranch);

        [$vendorFixedPackages, $vendorShopServices, $vendorServiceDealStats, $svcSearch, $svcFilter] =
            $this->loadVendorServiceDealsData($request, $branches, $activeBranch);

        return view('vendor.dashboard', compact(
            'vendorProfile',
            'branches',
            'selectedShopId',
            'activeBranch',
            'directOrders',
            'marketplaceRequests',
            'activeJobs',
            'sparePartOrders',
            'branchMetrics',
            'vendorPayoutHistory',
            'bangladeshDistricts',
            'vendorSpareParts',
            'vendorSparePartStats',
            'sparePartCategories',
            'sparePartBrands',
            'spSearch',
            'spFilter',
            'vendorAnalytics',
            'vendorVouchers',
            'platformFeaturedVouchers',
            'aiShop',
            'vendorAiSuggestions',
            'vendorFixedPackages',
            'vendorShopServices',
            'vendorServiceDealStats',
            'svcSearch',
            'svcFilter'
        ));
    }

    /**
     * Activate Multi-Branch Mode from Vendor Dashboard so Branch Tags appear on shop tiles.
     * Route: POST /vendor/branches/toggle
     */
    public function enableBranching(Request $request)
    {
        if ($redirect = $this->guardUnapprovedAuthenticatedVendor($request)) {
            return $redirect;
        }

        $validated = $request->validate([
            'primary_branch_name' => 'required|string|max:120',
            'vendor_profile_id' => 'nullable|integer|exists:vendor_profiles,id',
        ]);

        $vendorProfile = $this->resolveVendorProfile($request);
        $brandName = $vendorProfile->canonical_brand_name;

        $vendorProfile->update(['brand_name' => $brandName, 'is_branched' => true]);

        $firstShop = $vendorProfile->shops()->orderBy('id')->first();
        if ($firstShop) {
            $firstShop->update([
                'name' => $brandName,
                'is_branch' => true,
                'branch_name' => trim($validated['primary_branch_name']),
            ]);
        }

        if ($request->expectsJson() || $request->is('api/*')) {
            return response()->json([
                'status' => 'success',
                'message' => "Multi-branch mode enabled for {$brandName}.",
                'data' => $vendorProfile->fresh('shops'),
            ]);
        }

        return redirect('/vendor/dashboard?tab=branches')
            ->with('success', "Multi-branch mode enabled. The '{$validated['primary_branch_name']}' label is now active on {$brandName} listings.");
    }

    /**
     * Create a new branch shop under the same vendor brand name anywhere in Bangladesh.
     * Route: POST /vendor/branches
     */
    public function storeBranch(Request $request)
    {
        if ($redirect = $this->guardUnapprovedAuthenticatedVendor($request)) {
            return $redirect;
        }

        $validated = $request->validate([
            'vendor_profile_id' => 'nullable|integer|exists:vendor_profiles,id',
            'branch_name' => 'required|string|max:120',
            'primary_branch_name' => 'nullable|string|max:120',
            'latitude' => 'required|numeric|between:20.5,26.7',
            'longitude' => 'required|numeric|between:88.0,92.7',
            'gps_address' => 'required|string|max:500',
            'same_as_gps_location' => 'nullable|boolean',
            'address' => 'nullable|string|max:500',
            'city' => 'nullable|string|max:100',
            'area' => 'nullable|string|max:120',
            'phone' => 'nullable|string|max:30',
            'description' => 'nullable|string|max:1000',
            'inspection_fee' => 'nullable|numeric|min:0|max:10000',
            'base_labor_fee' => 'nullable|numeric|min:0|max:50000',
            'categories' => 'nullable|array',
        ]);

        $vendorProfile = $this->resolveVendorProfile($request);
        $brandName = $vendorProfile->canonical_brand_name;
        $branchName = trim($validated['branch_name']);

        $duplicateExists = RepairShop::where('vendor_profile_id', $vendorProfile->id)
            ->whereRaw('LOWER(branch_name) = ?', [mb_strtolower($branchName)])
            ->exists();

        if ($duplicateExists) {
            throw ValidationException::withMessages([
                'branch_name' => "Your brand '{$brandName}' already has a branch named '{$branchName}'. Please choose a distinct branch name.",
            ]);
        }

        $addressData = $this->resolveDualAddressAndPhone($request, $validated, true);
        $existingShops = $this->promoteExistingShopsToMultiBranch($vendorProfile, $brandName, $branchName, $validated['primary_branch_name'] ?? null);
        $newBranch = $this->createBranchShopRecord($vendorProfile, $existingShops->first(), $brandName, $branchName, $validated, $addressData);
        $this->mirrorTemplateServicesAndStaff($vendorProfile, $existingShops->first(), $newBranch);

        if ($request->expectsJson() || $request->is('api/*')) {
            return response()->json([
                'status' => 'success',
                'message' => "New branch '{$branchName}' created under '{$brandName}'.",
                'data' => $newBranch,
            ], 201);
        }

        return redirect("/vendor/dashboard?shop_id={$newBranch->id}&tab=branches")
            ->with('success', "New branch added. '{$brandName} — {$branchName}' ({$addressData['area']}, {$addressData['city']}) is now active on the marketplace.");
    }

    /**
     * Update Dual Addresses (GPS Approximate vs Vendor-Provided) & Branch Name for an existing shop.
     * Route: PATCH /vendor/branches/{shopId}
     */
    public function updateBranchAddresses(Request $request, $shopId)
    {
        $user = $request->user();
        if (!$user) {
            return ($request->expectsJson() || $request->is('api/*'))
                ? response()->json(['status' => 'error', 'message' => 'Authentication required.'], 401)
                : redirect()->route('login')->with('warning', 'Please sign in with your vendor partner account to update branch addresses.');
        }

        $shop = RepairShop::with('vendorProfile')->findOrFail($shopId);
        $this->authorizeShopAccess($user, $shop, 'You can only update locations for your own repair workshops.');

        $validated = $request->validate([
            'branch_name' => ($shop->is_branch ? 'required' : 'nullable') . '|string|max:120',
            'latitude' => 'required|numeric|between:20.5,26.7',
            'longitude' => 'required|numeric|between:88.0,92.7',
            'gps_address' => 'required|string|max:500',
            'same_as_gps_location' => 'nullable|boolean',
            'address' => 'nullable|string|max:500',
            'city' => 'nullable|string|max:100',
            'area' => 'nullable|string|max:120',
            'phone' => 'nullable|string|max:30',
        ]);

        if ($shop->is_branch && !empty($validated['branch_name']) && $shop->vendor_profile_id) {
            $newBranchName = trim($validated['branch_name']);
            $dup = RepairShop::where('vendor_profile_id', $shop->vendor_profile_id)
                ->where('id', '!=', $shop->id)
                ->whereRaw('LOWER(branch_name) = ?', [mb_strtolower($newBranchName)])
                ->exists();
            if ($dup) {
                throw ValidationException::withMessages([
                    'branch_name' => "Another branch of {$shop->name} already uses '{$newBranchName}'.",
                ]);
            }
        }

        $addressData = $this->resolveDualAddressAndPhone($request, $validated, false);

        $shop->update([
            'branch_name' => $shop->is_branch ? trim((string) $validated['branch_name']) : $shop->branch_name,
            'latitude' => $addressData['lat'],
            'longitude' => $addressData['lng'],
            'gps_address' => $addressData['gps_address'],
            'address' => $addressData['vendor_address'],
            'same_as_gps_location' => $addressData['same_as_gps_flag'],
            'city' => $addressData['city'],
            'area' => $addressData['area'],
            'phone' => $addressData['phone'] ?? $shop->phone,
        ]);

        if ($request->expectsJson() || $request->is('api/*')) {
            return response()->json([
                'status' => 'success',
                'message' => 'Shop dual addresses updated successfully.',
                'data' => $shop->fresh(),
            ]);
        }

        return redirect("/vendor/dashboard?shop_id={$shop->id}&tab=branches")
            ->with('success', "Updated location coordinates and public storefront address for {$shop->name}" . ($shop->display_branch_tag ? " [{$shop->display_branch_tag}]" : '') . '.');
    }

    /**
     * Submit a real itemized Quote 1 Bid on an open Marketplace RepairRequest.
     * Routes: POST /vendor/requests/{id}/bid, POST /requests/{id}/bids
     */
    public function submitBid(Request $request, $requestId)
    {
        if ($redirect = $this->guardUnapprovedAuthenticatedVendor($request)) {
            return $redirect;
        }

        $repairRequest = RepairRequest::findOrFail($requestId);
        if (!in_array(strtoupper((string) $repairRequest->status), ['PENDING', 'BIDDING'], true)) {
            $msg = "Repair Request #{$repairRequest->id} is currently {$repairRequest->status} and is no longer accepting new marketplace bids.";
            return ($request->expectsJson() || $request->is('api/*'))
                ? response()->json(['status' => 'error', 'message' => $msg], 422)
                : redirect()->back()->withErrors(['bid' => $msg]);
        }

        $validated = $request->validate([
            'shop_id' => 'nullable|integer|exists:repair_shops,id',
            'parts_cost' => 'nullable|numeric|min:0|max:1000000',
            'parts_items' => 'nullable|array|max:30',
            'parts_items.*.name' => 'nullable|string|max:160',
            'parts_items.*.cost' => 'nullable|numeric|min:0|max:1000000',
            'parts_items.*.warranty_configured' => 'nullable',
            'parts_items.*.has_warranty' => 'nullable|boolean',
            'parts_items.*.warranty_days' => 'nullable|integer|min:0|max:730',
            'labor_cost' => 'nullable|numeric|min:0|max:1000000',
            'proposed_cost' => 'nullable|numeric|min:1|max:2000000',
            'estimated_days' => 'required|integer|min:1|max:60',
            'has_warranty' => 'nullable|boolean',
            'warranty_configured' => 'nullable',
            'warranty_days' => 'nullable|integer|min:0|max:730',
            'technician_note' => 'nullable|string|max:1000',
        ]);

        $shop = $this->resolveAuthorizedBidShop($request, $repairRequest, $validated['shop_id'] ?? null);
        $pricing = $this->buildBidPricingAndLineItems($request, $validated);

        $wasUpdate = Bid::where('repair_request_id', $repairRequest->id)->where('shop_id', $shop->id)->exists();
        $bid = Bid::updateOrCreate(
            ['repair_request_id' => $repairRequest->id, 'shop_id' => $shop->id],
            [
                'parts_cost' => $pricing['parts_cost'],
                'parts_items' => $pricing['normalized_parts'],
                'labor_cost' => $pricing['labor_cost'],
                'proposed_cost' => $pricing['proposed_cost'],
                'estimated_days' => (int) $validated['estimated_days'],
                'has_warranty' => $pricing['warranty']['has_warranty'],
                'warranty_days' => $pricing['warranty']['warranty_days'],
                'line_items' => $pricing['line_items'],
                'technician_note' => !empty($validated['technician_note'])
                    ? $validated['technician_note']
                    : "Verified {$shop->name} bench quote" . ($pricing['warranty']['has_warranty'] ? " with {$pricing['warranty']['warranty_days']}-day warranty." : '.'),
                'status' => 'ACTIVE',
            ]
        );

        if ($repairRequest->status === 'PENDING') {
            $repairRequest->update(['status' => 'BIDDING']);
        }

        $this->notifyCustomerOnBid($repairRequest, $shop, $pricing['proposed_cost'], (int) $validated['estimated_days'], $wasUpdate);

        if ($request->expectsJson() || $request->is('api/*')) {
            return response()->json([
                'status' => 'success',
                'message' => $wasUpdate ? 'Diagnostic quote updated successfully.' : 'Diagnostic quote submitted successfully.',
                'data' => $bid->load('shop'),
            ], $wasUpdate ? 200 : 201);
        }

        $branchLabel = $shop->display_branch_tag ? " [{$shop->display_branch_tag}]" : '';
        $verb = $wasUpdate ? 'updated to' : 'submitted at';

        return redirect()->back()->with(
            'success',
            "Quote 1 bid {$verb} ৳" . number_format($pricing['proposed_cost'], 2) . " by {$shop->name}{$branchLabel} on Request #{$repairRequest->id}!"
        );
    }

    /**
     * Update an active RepairJob's bench status (and optionally dispatch Quote 2 or settle ledger on COMPLETED).
     * Route: POST /vendor/jobs/{jobId}/status
     */
    public function updateJobStatus(Request $request, $jobId)
    {
        if ($redirect = $this->guardUnapprovedAuthenticatedVendor($request)) {
            return $redirect;
        }

        $job = RepairJob::with(['repairRequest.payments', 'repairRequest.deliveryJobs', 'shop.vendorProfile'])->findOrFail($jobId);
        $this->authorizeJobMutation($request->user(), $job);

        $validated = $request->validate([
            'status' => 'required|in:AT_SHOP,DIAGNOSING,WAITING_APPROVAL,REPAIRING,READY_FOR_DISPATCH,READY_FOR_PICKUP,RETURN_SCHEDULED,OUT_FOR_DELIVERY,COMPLETED',
            'final_quoted_amount' => 'nullable|numeric|min:50|max:2000000',
            'parts_items' => 'nullable|array|max:30',
            'parts_items.*.name' => 'nullable|string|max:160',
            'parts_items.*.cost' => 'nullable|numeric|min:0|max:1000000',
            'parts_items.*.warranty_configured' => 'nullable',
            'parts_items.*.has_warranty' => 'nullable|boolean',
            'parts_items.*.warranty_days' => 'nullable|integer|min:0|max:730',
            'labor_cost' => 'nullable|numeric|min:0|max:1000000',
            'has_warranty' => 'nullable|boolean',
            'warranty_configured' => 'nullable',
            'warranty_days' => 'nullable|integer|min:0|max:730',
            'diagnosis_notes' => 'nullable|string|max:1000',
            'cod_cash_collected' => 'nullable|boolean',
            'enforce_cod_gate' => 'nullable|boolean',
            'pickup_code' => 'nullable|string|max:12',
        ]);

        $newStatus = $validated['status'];
        $hasQuoteBreakdownInput = $request->has('parts_items') || $request->filled('labor_cost');

        if ($errorResp = $this->validateJobTransitionPreconditions($request, $job, $validated, $newStatus, $hasQuoteBreakdownInput)) {
            return $errorResp;
        }

        [$jobUpdates, $updatedFinalQuote] = $this->buildJobStatusUpdates($request, $job, $validated, $newStatus, $hasQuoteBreakdownInput);
        $job->update($jobUpdates);

        if ($job->repairRequest) {
            if ($errorResp = $this->syncRequestAndNotifyOnStatusChange($request, $job, $validated, $newStatus, $updatedFinalQuote)) {
                return $errorResp;
            }
        }

        return $this->redirectAfterJobStatusUpdate($job, $newStatus);
    }

    /**
     * Idempotent end-to-end completion settlement delegating to JobSettlementService (Week 8 Move Method).
     */
    public static function settleCompletedJobFinancials(RepairJob $job): void
    {
        app(JobSettlementService::class)->settleCompletedJob($job);
    }

    /**
     * AI Quote Generator for Vendors (Bid / Final Bench Quote / Installation Quote).
     * Route: POST /vendor/ai-quote/generate
     */
    public function generateAiQuote(Request $request, MistriVendorQuoteService $quoteService)
    {
        if ($redirect = $this->guardUnapprovedAuthenticatedVendor($request)) {
            return (!$request->expectsJson() && !$request->is('api/*'))
                ? $redirect
                : response()->json(['status' => 'error', 'message' => 'Approved vendor access required.'], 403);
        }

        $validated = $request->validate([
            'prompt' => 'required|string|min:4|max:1500',
            'quote_type' => 'nullable|in:bid,final_quote,installation_quote',
            'repair_request_id' => 'nullable|integer|exists:repair_requests,id',
            'repair_job_id' => 'nullable|integer|exists:repair_jobs,id',
            'shop_id' => 'nullable|integer|exists:repair_shops,id',
        ]);

        $vendorProfile = $this->resolveVendorProfile($request);
        $repairJob = !empty($validated['repair_job_id'])
            ? RepairJob::with(['repairRequest', 'shop'])->findOrFail((int) $validated['repair_job_id'])
            : null;
        if ($repairJob && $request->user()?->role === 'vendor' && (int) ($repairJob->shop?->vendor_profile_id ?? 0) !== (int) $vendorProfile->id) {
            abort(403, 'You are not authorized to generate quotes for another workshop\'s job.');
        }

        $repairRequest = !empty($validated['repair_request_id'])
            ? RepairRequest::with('requestedShop')->findOrFail((int) $validated['repair_request_id'])
            : $repairJob?->repairRequest;

        $shop = !empty($validated['shop_id'])
            ? RepairShop::where('vendor_profile_id', $vendorProfile->id)->findOrFail((int) $validated['shop_id'])
            : ($repairJob?->shop ?? $vendorProfile->shops()->orderBy('id')->first());

        $quote = $quoteService->generateQuoteFromPrompt((string) $validated['prompt'], [
            'quote_type' => (string) ($validated['quote_type'] ?? ($repairJob ? 'final_quote' : 'bid')),
            'repair_request' => $repairRequest,
            'repair_job' => $repairJob,
            'shop' => $shop,
        ]);

        return response()->json(['status' => 'success', 'quote' => $quote]);
    }

    /**
     * Prepare all pending vendor orders, bench quotes, bids & customer messages simultaneously.
     * Route: POST /vendor/ai-queue/prepare-batch
     */
    public function prepareAiBatchQueue(Request $request, MistriVendorQuoteService $quoteService)
    {
        if ($redirect = $this->guardUnapprovedAuthenticatedVendor($request)) {
            return (!$request->expectsJson() && !$request->is('api/*'))
                ? $redirect
                : response()->json(['status' => 'error', 'message' => 'Approved vendor access required.'], 403);
        }

        $validated = $request->validate(['instruction' => 'nullable|string|max:1000']);
        $queue = $quoteService->prepareBatchQueueForVendor($request->user(), $validated['instruction'] ?? null);

        return response()->json(['status' => 'success', 'queue' => $queue]);
    }

    private function ensureVendorHasBranches(VendorProfile $vendorProfile): Collection
    {
        $branches = $vendorProfile->shops()->orderBy('id')->get();
        if ($branches->isNotEmpty()) {
            return $branches;
        }

        $primary = RepairShop::create([
            'vendor_profile_id' => $vendorProfile->id,
            'name' => $vendorProfile->canonical_brand_name,
            'slug' => Str::slug($vendorProfile->canonical_brand_name) . '-' . $vendorProfile->id,
            'is_branch' => (bool) $vendorProfile->is_branched,
            'branch_name' => $vendorProfile->is_branched ? (($vendorProfile->area ?: 'Main') . ' Flagship') : null,
            'description' => 'Verified electronic repair workshop on Meramot.',
            'address' => $vendorProfile->shop_address ?: 'Banani, Dhaka',
            'gps_address' => $vendorProfile->gps_address ?: ($vendorProfile->shop_address ?: 'Banani, Dhaka'),
            'same_as_gps_location' => (bool) $vendorProfile->same_as_gps_location,
            'city' => $vendorProfile->city ?: 'Dhaka',
            'area' => $vendorProfile->area ?: 'Banani',
            'latitude' => $vendorProfile->shop_latitude ?: 23.790428,
            'longitude' => $vendorProfile->shop_longitude ?: 90.398003,
            'inspection_fee' => 300,
            'base_labor_fee' => 500,
            'categories' => ['COURIER_PICKUP', 'IN_SHOP_REPAIR'],
            'specialties' => $vendorProfile->categories ?: ['Laptop repair', 'Smartphone repair'],
            'is_active' => true,
            'is_public' => true,
        ]);

        return collect([$primary]);
    }

    private function loadVendorDashboardOrdersAndJobs(?RepairShop $activeBranch, array $scopedShopIds): array
    {
        $directOrdersQuery = RepairRequest::with([
            'customer',
            'requestedShop.vendorProfile',
            'repairJob.shop.vendorProfile',
            'repairJob.acceptedBid.shop.vendorProfile',
            'bids.shop.vendorProfile',
            'selectedBid.shop.vendorProfile',
            'payments',
            'invoices',
            'order',
            'deliveryJobs',
        ])->where('source', 'DIRECT_SERVICE')->where('status', 'PENDING');

        $directOrders = ($activeBranch
            ? $directOrdersQuery->where('requested_shop_id', $activeBranch->id)
            : $directOrdersQuery->whereIn('requested_shop_id', $scopedShopIds)
        )->latest()->get();

        $marketplaceRequests = RepairRequest::with([
            'customer',
            'requestedShop.vendorProfile',
            'repairJob.shop.vendorProfile',
            'bids.shop.vendorProfile',
        ])
            ->whereIn('status', ['PENDING', 'BIDDING'])
            ->where(fn ($q) => $q->whereNull('source')->orWhere('source', '!=', 'DIRECT_SERVICE'))
            ->where(function ($q) use ($scopedShopIds) {
                $q->whereNull('source')
                    ->orWhere('source', '!=', 'DIRECT_CUSTOM_SHOP')
                    ->orWhereIn('requested_shop_id', $scopedShopIds);
            })
            ->latest()
            ->take(12)
            ->get();

        $jobsBaseQuery = RepairJob::with([
            'shop.vendorProfile',
            'acceptedBid.shop.vendorProfile',
            'repairRequest.customer',
            'repairRequest.requestedShop.vendorProfile',
            'repairRequest.repairJob.shop.vendorProfile',
            'repairRequest.repairJob.acceptedBid.shop.vendorProfile',
            'repairRequest.bids.shop.vendorProfile',
            'repairRequest.selectedBid.shop.vendorProfile',
            'repairRequest.payments',
            'repairRequest.invoices',
            'repairRequest.order',
            'repairRequest.deliveryJobs.deliveryAgent.user',
        ])
            ->whereIn('shop_id', $scopedShopIds)
            ->where('status', '!=', 'CANCELLED')
            ->whereHas('repairRequest', fn ($rq) => $rq->whereNotIn('status', [
                RepairRequest::STATUS_PENDING, RepairRequest::STATUS_REJECTED, RepairRequest::STATUS_CANCELLED,
            ]));

        $sparePartOrders = (clone $jobsBaseQuery)
            ->whereHas('repairRequest', fn ($rq) => $rq->where('order_archetype', OrderWorkflowResolver::ARCHETYPE_SPARE_PART_RETAIL))
            ->orderByRaw("CASE WHEN status = 'COMPLETED' THEN 1 ELSE 0 END")
            ->latest()
            ->paginate(30, ['*'], 'sp_orders_page')
            ->withQueryString();

        $activeJobs = (clone $jobsBaseQuery)
            ->whereHas('repairRequest', function ($rq) {
                $rq->whereNull('order_archetype')->orWhere('order_archetype', '!=', OrderWorkflowResolver::ARCHETYPE_SPARE_PART_RETAIL);
            })
            ->orderByRaw("CASE WHEN status = 'COMPLETED' THEN 1 ELSE 0 END")
            ->latest()
            ->paginate(20, ['*'], 'jobs_page')
            ->withQueryString();

        return [$directOrders, $marketplaceRequests, $sparePartOrders, $activeJobs];
    }

    private function buildBranchMetrics(
        Collection $branches,
        ?RepairShop $activeBranch,
        array $scopedShopIds,
        int $activeJobsCount,
        int $sparePartOrdersCount
    ): array {
        $reviewedBranches = $branches->where('review_count', '>', 0);
        $avgRating = $activeBranch
            ? (float) $activeBranch->rating
            : ($reviewedBranches->isNotEmpty() ? round((float) $reviewedBranches->avg('rating'), 2) : 0.00);

        $totalReviews = $activeBranch ? (int) $activeBranch->review_count : (int) $branches->sum('review_count');
        $escrowSummary = VendorPayoutController::computeShopEscrowSummary($scopedShopIds);

        return [
            'gross_inflow' => $escrowSummary['gross_inflow'],
            'commission_deducted' => $escrowSummary['commission_deducted'],
            'net_allocated' => $escrowSummary['net_allocated'],
            'paid_out' => $escrowSummary['paid_out'],
            'pending_requested' => $escrowSummary['pending_requested'],
            'available_to_request' => $escrowSummary['available_to_request'],
            'active_jobs_count' => $activeJobsCount,
            'spare_part_orders_count' => $sparePartOrdersCount,
            'avg_rating' => $avgRating,
            'total_reviews' => $totalReviews,
            'branch_count' => $branches->count(),
        ];
    }

    private function loadVendorSparePartsData(Request $request, array $scopedShopIds): array
    {
        $hasWarrantyTable = self::hasTableCached('spare_part_warranties');
        $warrantyCondition = $hasWarrantyTable
            ? 'EXISTS (SELECT 1 FROM spare_part_warranties WHERE spare_part_warranties.spare_part_listing_id = spare_part_listings.id)'
            : 'warranty_days > 0';

        $statsRow = DB::table('spare_part_listings')
            ->whereIn('shop_id', $scopedShopIds)
            ->selectRaw("
                COUNT(*) as total_count,
                COALESCE(SUM(CASE WHEN is_active = TRUE THEN 1 ELSE 0 END), 0) as active_count,
                COALESCE(SUM(CASE WHEN wholesale_enabled = TRUE THEN 1 ELSE 0 END), 0) as wholesale_count,
                COALESCE(SUM(CASE WHEN offer_enabled = TRUE THEN 1 ELSE 0 END), 0) as offer_count,
                COALESCE(SUM(CASE WHEN {$warrantyCondition} THEN 1 ELSE 0 END), 0) as warranty_count
            ")
            ->first();

        $vendorSparePartStats = [
            'total_count' => (int) ($statsRow->total_count ?? 0),
            'active_count' => (int) ($statsRow->active_count ?? 0),
            'wholesale_count' => (int) ($statsRow->wholesale_count ?? 0),
            'offer_count' => (int) ($statsRow->offer_count ?? 0),
            'warranty_count' => (int) ($statsRow->warranty_count ?? 0),
        ];

        $spQuery = SparePartListing::with(['shop.vendorProfile', 'warrantyCoverage'])->whereIn('shop_id', $scopedShopIds);

        $spSearch = trim((string) $request->query('sp_q', ''));
        $spRelevanceOrder = MarketplaceSearchEngine::applySearch(
            $spQuery,
            $spSearch,
            ['title', 'compatible_model', 'brand', 'part_category'],
            ['sku']
        );

        $spFilter = trim((string) $request->query('sp_filter', 'all'));
        match ($spFilter) {
            'on_sale' => $spQuery->where('offer_enabled', true),
            'wholesale' => $spQuery->where('wholesale_enabled', true),
            'specs' => $spQuery->where('has_specs', true),
            'paused' => $spQuery->where('is_active', false),
            default => null,
        };

        if ($spRelevanceOrder !== null) {
            $spQuery->orderByRaw($spRelevanceOrder['sql'], $spRelevanceOrder['bindings']);
        }

        $vendorSpareParts = $spQuery->orderByDesc('updated_at')->orderByDesc('id')->paginate(18, ['*'], 'sp_page')->withQueryString();

        return [$vendorSpareParts, $vendorSparePartStats, $spSearch, $spFilter];
    }

    private function loadVendorVouchersAndSuggestions(
        VendorProfile $vendorProfile,
        Collection $branches,
        ?RepairShop $activeBranch
    ): array {
        $hasVouchersTable = self::hasTableCached('vouchers');
        $vendorVouchers = $hasVouchersTable
            ? Voucher::with(['includedShops:id,name,branch_name,is_branch,area,city'])
                ->withCount('redemptions')
                ->where('issuer_type', Voucher::ISSUER_VENDOR)
                ->where('vendor_profile_id', $vendorProfile->id)
                ->orderByDesc('id')
                ->get()
            : collect();

        $platformFeaturedVouchers = $hasVouchersTable
            ? Voucher::with(['excludedShops:id'])
                ->where('issuer_type', Voucher::ISSUER_ADMIN)
                ->where('is_active', true)
                ->orderByDesc('is_system_default')
                ->orderBy('featured_order', 'asc')
                ->get()
            : collect();

        $aiShop = $activeBranch ?? $branches->first();
        $vendorAiSuggestions = ($aiShop && self::hasTableCached('ai_service_suggestions'))
            ? AiServiceSuggestion::where('repair_shop_id', $aiShop->id)->where('status', 'PENDING')->orderByDesc('id')->get()
            : collect();

        return [$vendorVouchers, $platformFeaturedVouchers, $aiShop, $vendorAiSuggestions];
    }

    private static function hasTableCached(string $table): bool
    {
        static $cache = [];
        if (app()->environment('testing')) {
            return Schema::hasTable($table);
        }
        if (array_key_exists($table, $cache)) {
            return $cache[$table];
        }
        $exists = (bool) \Illuminate\Support\Facades\Cache::remember(
            "meramot.schema.table.{$table}",
            3600,
            fn () => Schema::hasTable($table)
        );
        $cache[$table] = $exists;
        return $exists;
    }

    private function loadVendorServiceDealsData(Request $request, Collection $branches, ?RepairShop $activeBranch): array
    {
        $svcSearch = trim((string) $request->query('svc_q', ''));
        $svcFilter = trim((string) $request->query('svc_filter', 'all'));
        $svcNeedle = mb_strtolower($svcSearch);
        $nowDeals = now();

        $scopedBranchesForDeals = $activeBranch ? collect([$activeBranch]) : $branches;
        $branchIdsForDeals = $scopedBranchesForDeals->pluck('id')->all();

        $packagesByBranch = RepairShop::with(['servicePackages' => fn ($q) => $q
            ->where('service_packages.is_active', true)
            ->orderByDesc('is_popular')
            ->orderBy('fixed_price', 'asc')
            ->orderBy('service_packages.id', 'asc')])
            ->whereIn('id', $branchIdsForDeals)
            ->orderBy('id')
            ->get()
            ->keyBy('id');

        $allFixedPackagesRaw = collect();
        foreach ($scopedBranchesForDeals as $bItem) {
            $bLoaded = $packagesByBranch->get($bItem->id) ?? $bItem;
            foreach ($bLoaded->servicePackages ?? [] as $pkg) {
                $allFixedPackagesRaw->push(['shop' => $bLoaded, 'package' => $pkg, 'deal' => $pkg->dealStateForPivot($pkg->pivot, $nowDeals)]);
            }
        }

        $allShopServicesRaw = empty($branchIdsForDeals)
            ? collect()
            : ShopService::with('shop:id,name,branch_name,is_branch,area,city,slug')
                ->whereIn('shop_id', $branchIdsForDeals)
                ->where('is_active', true)
                ->where(fn ($q) => $q->where('base_price', '>', 0)->orWhere('regular_price', '>', 0))
                ->orderBy('shop_id')->orderBy('sort_order')->orderBy('id')
                ->get()
                ->map(fn (ShopService $svc) => ['shop' => $svc->shop, 'service' => $svc, 'deal' => $svc->dealState($nowDeals)]);

        $vendorServiceDealStats = $this->computeServiceDealStats($allFixedPackagesRaw, $allShopServicesRaw);

        $matchesFilter = static fn (array $deal, string $kind): bool => match ($svcFilter) {
            'active_deals' => (bool) $deal['is_deal_active'],
            'packages' => $kind === 'package',
            'shop_services' => $kind === 'shop_service',
            'scheduled_expired' => in_array($deal['deal_status'], ['scheduled', 'expired'], true),
            default => true,
        };
        $matchesSearch = static fn (string $haystack): bool => $svcNeedle === '' || str_contains(mb_strtolower($haystack), $svcNeedle);

        $vendorFixedPackages = $allFixedPackagesRaw->filter(fn (array $e) => $matchesFilter($e['deal'], 'package')
            && $matchesSearch(trim($e['package']->title . ' ' . $e['package']->device_category . ' ' . ($e['shop']->display_branch_tag ?: $e['shop']->area ?: $e['shop']->name))))->values();

        $vendorShopServices = $allShopServicesRaw->filter(fn (array $e) => $matchesFilter($e['deal'], 'shop_service')
            && $matchesSearch(trim($e['service']->name . ' ' . ($e['service']->device_type ?? '') . ' ' . ($e['service']->issue_category ?? '') . ' ' . ($e['shop']?->display_branch_tag ?: $e['shop']?->area ?: $e['shop']?->name ?? ''))))->values();

        return [$vendorFixedPackages, $vendorShopServices, $vendorServiceDealStats, $svcSearch, $svcFilter];
    }

    private function computeServiceDealStats(Collection $allFixedPackagesRaw, Collection $allShopServicesRaw): array
    {
        $activeDealPcts = collect();
        $scheduledOrExpiredCount = 0;
        $activeDealCount = 0;

        foreach ($allFixedPackagesRaw->concat($allShopServicesRaw) as $entry) {
            if ($entry['deal']['is_deal_active']) {
                $activeDealCount++;
                if (!empty($entry['deal']['discount_pct'])) {
                    $activeDealPcts->push((float) $entry['deal']['discount_pct']);
                }
            } elseif (in_array($entry['deal']['deal_status'], ['scheduled', 'expired'], true)) {
                $scheduledOrExpiredCount++;
            }
        }

        return [
            'package_count' => $allFixedPackagesRaw->count(),
            'shop_service_count' => $allShopServicesRaw->count(),
            'total_count' => $allFixedPackagesRaw->count() + $allShopServicesRaw->count(),
            'active_deal_count' => $activeDealCount,
            'scheduled_or_expired_count' => $scheduledOrExpiredCount,
            'avg_discount_pct' => $activeDealPcts->isNotEmpty() ? (int) round($activeDealPcts->avg()) : 0,
        ];
    }

    private function resolveDualAddressAndPhone(Request $request, array $validated, bool $isCreating): array
    {
        $cleanPhone = InputSanitizer::sanitizePhone($validated['phone'] ?? null);
        if ($cleanPhone !== null && !InputSanitizer::isValidBdPhone($cleanPhone)) {
            throw ValidationException::withMessages([
                'phone' => 'Please enter a valid Bangladeshi mobile number (e.g. 01712345678).',
            ]);
        }

        $sameAsGps = $request->boolean('same_as_gps_location');
        $gpsAddress = trim($validated['gps_address']);
        $vendorAddress = $sameAsGps ? $gpsAddress : trim((string) ($validated['address'] ?? ''));

        if (!$sameAsGps && $vendorAddress === '') {
            throw ValidationException::withMessages([
                'address' => $isCreating
                    ? 'Please enter the vendor-provided storefront address, or tick "Use GPS location as public shop address".'
                    : 'Please enter a vendor-provided storefront address or select "Use GPS location as public shop address".',
            ]);
        }

        $lat = (float) $validated['latitude'];
        $lng = (float) $validated['longitude'];
        $resolvedGeo = BangladeshLocationResolver::resolve($lat, $lng);

        return [
            'phone' => $cleanPhone,
            'gps_address' => $gpsAddress,
            'vendor_address' => $vendorAddress,
            'same_as_gps_flag' => ($vendorAddress === $gpsAddress) && $sameAsGps,
            'lat' => $lat,
            'lng' => $lng,
            'city' => !empty($validated['city']) ? BangladeshLocationResolver::normalizeCity($validated['city']) : $resolvedGeo['city'],
            'area' => !empty($validated['area']) ? trim($validated['area']) : $resolvedGeo['area'],
        ];
    }

    private function promoteExistingShopsToMultiBranch(VendorProfile $vendorProfile, string $brandName, string $branchName, ?string $primaryBranchName): Collection
    {
        $vendorProfile->update(['brand_name' => $brandName, 'is_branched' => true]);
        $existingShops = $vendorProfile->shops()->orderBy('id')->get();

        foreach ($existingShops as $existing) {
            $fallbackBranchTag = !empty($primaryBranchName)
                ? trim($primaryBranchName)
                : (($existing->area ?: $existing->city) . ' Main Branch');

            if (!$existing->is_branch || empty($existing->branch_name)) {
                if (mb_strtolower($fallbackBranchTag) === mb_strtolower($branchName)) {
                    $fallbackBranchTag .= ' (HQ)';
                }
                $existing->update(['name' => $brandName, 'is_branch' => true, 'branch_name' => $fallbackBranchTag]);
            }
        }

        return $existingShops;
    }

    private function createBranchShopRecord(
        VendorProfile $vendorProfile,
        ?RepairShop $templateShop,
        string $brandName,
        string $branchName,
        array $validated,
        array $addressData
    ): RepairShop {
        $baseSlug = Str::slug($brandName . '-' . $branchName) ?: ('branch-' . $vendorProfile->id . '-' . time());
        $slug = $baseSlug;
        $counter = 2;
        while (RepairShop::where('slug', $slug)->exists()) {
            $slug = "{$baseSlug}-{$counter}";
            $counter++;
        }

        $categories = !empty($validated['categories'])
            ? array_values($validated['categories'])
            : ($templateShop->categories ?? ['COURIER_PICKUP', 'IN_SHOP_REPAIR']);
        $specialties = $templateShop->specialties ?? $vendorProfile->categories ?? ['Laptop Diagnostics', 'Smartphone Hardware', 'Component Repair'];
        $inspectionFee = isset($validated['inspection_fee']) ? (float) $validated['inspection_fee'] : (float) ($templateShop->inspection_fee ?? 250);
        $baseLaborFee = isset($validated['base_labor_fee']) ? (float) $validated['base_labor_fee'] : (float) ($templateShop->base_labor_fee ?? 500);
        $isApprovedVendor = ($vendorProfile->verification_status ?? 'approved') === 'approved';

        return RepairShop::create([
            'vendor_profile_id' => $vendorProfile->id,
            'name' => $brandName,
            'slug' => $slug,
            'is_branch' => true,
            'branch_name' => $branchName,
            'description' => !empty($validated['description'])
                ? trim($validated['description'])
                : "{$brandName} — {$branchName} branch serving {$addressData['area']}, {$addressData['city']} with certified diagnostics and genuine spare parts.",
            'address' => $addressData['vendor_address'],
            'gps_address' => $addressData['gps_address'],
            'same_as_gps_location' => $addressData['same_as_gps_flag'],
            'city' => $addressData['city'],
            'area' => $addressData['area'],
            'latitude' => $addressData['lat'],
            'longitude' => $addressData['lng'],
            'rating' => 0.00,
            'review_count' => 0,
            'price_level' => $templateShop->price_level ?? 2,
            'inspection_fee' => $inspectionFee,
            'base_labor_fee' => $baseLaborFee,
            'offer_summary' => 'Inspection ৳' . (int) $inspectionFee,
            'result_tag' => 'New Branch',
            'eta_minutes' => 60,
            'has_voucher' => (bool) ($templateShop->has_voucher ?? false),
            'free_delivery' => in_array('COURIER_PICKUP', $categories, true),
            'has_deals' => false,
            'is_featured' => false,
            'is_active' => true,
            'is_public' => $isApprovedVendor,
            'setup_complete' => $isApprovedVendor,
            'accepts_direct_orders' => $isApprovedVendor,
            'supports_pickup' => in_array('COURIER_PICKUP', $categories, true),
            'phone' => $addressData['phone'] ?? ($templateShop->phone ?? $vendorProfile->phone ?? '+8801711000001'),
            'email' => Str::limit($slug, 40, '') . '@meramot.local',
            'opening_hours_text' => $templateShop->opening_hours_text ?? 'Sat – Thu: 10:00 AM – 8:30 PM',
            'categories' => $categories,
            'specialties' => $specialties,
        ]);
    }

    private function mirrorTemplateServicesAndStaff(VendorProfile $vendorProfile, ?RepairShop $templateShop, RepairShop $newBranch): void
    {
        $categories = $newBranch->categories ?? [];
        $templateServices = $templateShop
            ? ShopService::where('shop_id', $templateShop->id)->where('is_active', true)->orderBy('sort_order')->get()
            : collect();

        foreach ($templateServices as $tplSvc) {
            ShopService::updateOrCreate(
                ['shop_id' => $newBranch->id, 'slug' => $tplSvc->slug],
                [
                    'name' => $tplSvc->name,
                    'short_description' => $tplSvc->short_description,
                    'description' => $tplSvc->description,
                    'device_type' => $tplSvc->device_type,
                    'issue_category' => $tplSvc->issue_category,
                    'pricing_type' => $tplSvc->pricing_type,
                    'base_price' => $tplSvc->base_price,
                    'price_max' => $tplSvc->price_max,
                    'estimated_days_min' => $tplSvc->estimated_days_min,
                    'estimated_days_max' => $tplSvc->estimated_days_max,
                    'includes_pickup' => in_array('COURIER_PICKUP', $categories, true),
                    'sort_order' => $tplSvc->sort_order,
                    'is_featured' => (bool) $tplSvc->is_featured,
                    'is_active' => true,
                ]
            );
        }

        if ($vendorProfile->user_id) {
            DB::table('shop_staff')->updateOrInsert(
                ['shop_id' => $newBranch->id, 'user_id' => $vendorProfile->user_id],
                ['role' => 'OWNER', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]
            );
        }
    }

    private function authorizeShopAccess(User $user, RepairShop $shop, string $vendorMessage): void
    {
        if ($user->role === 'vendor') {
            $ownedProfile = VendorProfile::where('user_id', $user->id)->first();
            if (!$ownedProfile || (int) $shop->vendor_profile_id !== (int) $ownedProfile->id) {
                abort(403, $vendorMessage);
            }
            return;
        }
        if ($user->role !== 'admin') {
            abort(403, 'You are not authorized to perform this workshop action.');
        }
    }

    private function resolveAuthorizedBidShop(Request $request, RepairRequest $repairRequest, ?int $shopId): RepairShop
    {
        $vendorProfile = $this->resolveVendorProfile($request);
        $shop = $shopId
            ? RepairShop::findOrFail($shopId)
            : $vendorProfile->shops()->orderBy('id')->first();

        if (!$shop) {
            abort(403, 'No active workshop branch found for your vendor profile.');
        }

        $user = $request->user();
        if ($user->role === 'vendor') {
            $ownedProfile = VendorProfile::where('user_id', $user->id)->first();
            if (!$ownedProfile || (int) $shop->vendor_profile_id !== (int) $ownedProfile->id) {
                abort(403, 'You can only submit bids on behalf of your own verified workshop.');
            }
        } elseif ($user->role !== 'admin') {
            abort(403, 'Only approved workshops can submit bids.');
        }

        if (
            strtoupper((string) ($repairRequest->source ?? '')) === 'DIRECT_CUSTOM_SHOP'
            && $repairRequest->requested_shop_id
            && (int) $repairRequest->requested_shop_id !== (int) $shop->id
            && $user->role !== 'admin'
        ) {
            abort(403, 'This direct repair request is reserved for the customer\'s selected workshop.');
        }

        return $shop;
    }

    private function buildBidPricingAndLineItems(Request $request, array $validated): array
    {
        $laborCost = round((float) ($validated['labor_cost'] ?? 0), 2);
        $topLevelWarranty = self::resolveWarrantyConfig($request, $validated, 90);
        $hasPartsArray = $request->has('parts_items') && is_array($request->input('parts_items'));

        if ($hasPartsArray) {
            $normalizedParts = Bid::normalizePartsList(
                $request->input('parts_items'),
                false,
                $topLevelWarranty['warranty_days'],
                $topLevelWarranty['has_warranty']
            );
            $partsCost = count($normalizedParts) > 0
                ? round((float) collect($normalizedParts)->sum('cost'), 2)
                : round((float) ($validated['parts_cost'] ?? 0), 2);
            if (count($normalizedParts) === 0 && $partsCost > 0) {
                $normalizedParts = [['name' => 'Component / Parts Estimate', 'cost' => $partsCost, 'has_warranty' => $topLevelWarranty['has_warranty'], 'warranty_days' => $topLevelWarranty['warranty_days']]];
            }
            $proposedCost = round($partsCost + $laborCost, 2);

            if (count($normalizedParts) > 0) {
                $summary = Bid::summarizePartsWarranty($normalizedParts);
                $warrantyConfig = ['has_warranty' => $summary['has_warranty'], 'warranty_days' => $summary['warranty_days']];
            } else {
                $hasExplicit = $request->has('warranty_configured') || $request->has('has_warranty') || $request->filled('warranty_days');
                $warrantyConfig = $hasExplicit ? $topLevelWarranty : ['has_warranty' => false, 'warranty_days' => 0];
            }
        } else {
            $partsCost = round((float) ($validated['parts_cost'] ?? 0), 2);
            $proposedCost = isset($validated['proposed_cost']) && (float) $validated['proposed_cost'] > 0
                ? round((float) $validated['proposed_cost'], 2)
                : round($partsCost + $laborCost, 2);
            if ($partsCost == 0.0 && $laborCost == 0.0 && $proposedCost > 0) {
                $partsCost = round($proposedCost * 0.65, 2);
                $laborCost = round($proposedCost - $partsCost, 2);
            }
            $warrantyConfig = $topLevelWarranty;
            $normalizedParts = $partsCost > 0
                ? [['name' => 'Component / Parts Estimate', 'cost' => $partsCost, 'has_warranty' => $warrantyConfig['has_warranty'], 'warranty_days' => $warrantyConfig['warranty_days']]]
                : [];
        }

        if ($proposedCost <= 0) {
            throw ValidationException::withMessages([
                'parts_cost' => 'Please enter at least one priced part or a valid labor fee greater than ৳0.',
            ]);
        }

        $lineItems = array_map(
            fn (array $part) => ['item' => $part['name'], 'cost' => (float) $part['cost'], 'type' => 'part', 'has_warranty' => (bool) $part['has_warranty'], 'warranty_days' => (int) $part['warranty_days']],
            $normalizedParts
        );
        if ($laborCost > 0 || empty($lineItems)) {
            $lineItems[] = ['item' => 'Bench Diagnostics & Labor', 'cost' => $laborCost, 'type' => 'labor'];
        }

        return [
            'parts_cost' => $partsCost,
            'labor_cost' => $laborCost,
            'proposed_cost' => $proposedCost,
            'normalized_parts' => $normalizedParts,
            'warranty' => $warrantyConfig,
            'line_items' => $lineItems,
        ];
    }

    private function notifyCustomerOnBid(RepairRequest $repairRequest, RepairShop $shop, float $proposedCost, int $estimatedDays, bool $wasUpdate): void
    {
        if (!$repairRequest->customer_id) {
            return;
        }
        $customerUser = User::find($repairRequest->customer_id);
        if (!$customerUser) {
            return;
        }

        app(NotificationHubService::class)->notify($customerUser, [
            'type' => 'BID_SUBMITTED',
            'source_key' => 'orders',
            'source_label' => 'Orders & Quotes',
            'source_entity_type' => 'shop',
            'source_entity_id' => $shop->id,
            'order_id' => Order::syncFromRepairRequest($repairRequest->fresh())?->id,
            'severity' => 'info',
            'title' => $wasUpdate ? "Updated Estimate from {$shop->name}" : "New Estimate from {$shop->name}",
            'message' => "{$shop->name} submitted a ৳" . number_format($proposedCost, 0) . " estimate ({$estimatedDays} day turnaround) for Request #{$repairRequest->id}.",
            'action_url' => '/requests/' . $repairRequest->id . '/track',
            'meta' => ['shop_name' => $shop->name],
        ]);
    }

    private function authorizeJobMutation(User $user, RepairJob $job): void
    {
        if ($user->role === 'vendor') {
            $ownedProfile = VendorProfile::where('user_id', $user->id)->first();
            if (!$ownedProfile || (int) ($job->shop?->vendor_profile_id) !== (int) $ownedProfile->id) {
                abort(403, 'You can only update bench milestones for repair jobs assigned to your own workshop.');
            }
            return;
        }
        if ($user->role !== 'admin') {
            abort(403, 'You are not authorized to update repair job status.');
        }
    }

    private function validateJobTransitionPreconditions(
        Request $request,
        RepairJob $job,
        array $validated,
        string $newStatus,
        bool $hasQuoteBreakdownInput
    ) {
        if (!$job->repairRequest) {
            return null;
        }

        $pendingPricing = OrderPricingEngine::forRepairRequest($job->repairRequest);
        if (!empty($pendingPricing['has_pending_installation_quote'])) {
            return back()->with('error', 'This order has a pending installation quote. Resolve the installation quote before updating its status.');
        }

        $archetype = OrderWorkflowResolver::resolveArchetype($job->repairRequest);
        if ($archetype !== OrderWorkflowResolver::ARCHETYPE_CUSTOM_REPAIR && ($hasQuoteBreakdownInput || $request->filled('final_quoted_amount'))) {
            return back()->with('error', 'Final quote line items can only be edited on custom repair requests.');
        }

        if ($newStatus === 'COMPLETED') {
            if ($err = $this->validateCompletedJobGate($request, $job, $validated, $pendingPricing)) {
                return $err;
            }
        }

        $currentReqStatus = strtoupper((string) ($job->repairRequest->status ?? ''));
        if ($currentReqStatus !== $newStatus && !$job->repairRequest->canTransitionTo($newStatus)) {
            return back()->with('error', "Invalid status transition from {$currentReqStatus} to {$newStatus}.");
        }

        return null;
    }

    private function validateCompletedJobGate(Request $request, RepairJob $job, array $validated, array $pendingPricing)
    {
        $hasActiveDelivery = DeliveryJob::where('repair_request_id', $job->repairRequest->id)
            ->where(function ($q) {
                $q->where(fn ($outbound) => $outbound->where('direction', 'TO_CUSTOMER')->whereIn('status', ['PENDING', 'SCHEDULED', 'DISPATCHED', 'PICKED_UP', 'IN_TRANSIT']))
                    ->orWhereIn('status', ['SCHEDULED', 'DISPATCHED', 'PICKED_UP', 'IN_TRANSIT']);
            })
            ->exists();
        if ($hasActiveDelivery) {
            return back()->with('error', 'Wait for the assigned courier to complete delivery before closing this order.');
        }

        $payCtx = OrderWorkflowResolver::resolvePaymentContext($job->repairRequest, $pendingPricing);
        if ($payCtx['is_cod'] && !$payCtx['is_paid'] && !$job->repairRequest->hasReturnCourierLeg() && $request->has('enforce_cod_gate')) {
            if (!$request->boolean('cod_cash_collected')) {
                return back()->with('error', 'Confirm that cash payment was collected at the counter before closing this order.');
            }
            $enteredCode = trim((string) ($validated['pickup_code'] ?? ''));
            $expectedCode = trim((string) ($job->repairRequest->pickup_code ?? ''));
            if ($enteredCode !== '' && $expectedCode !== '' && $enteredCode !== $expectedCode) {
                return back()->with('error', 'The entered pickup code does not match this order.');
            }
        }

        return null;
    }

    private function buildJobStatusUpdates(
        Request $request,
        RepairJob $job,
        array $validated,
        string $newStatus,
        bool $hasQuoteBreakdownInput
    ): array {
        $jobUpdates = ['status' => $newStatus === 'RETURN_SCHEDULED' ? 'READY_TO_RETURN' : $newStatus];
        $updatedFinalQuote = null;

        if ($newStatus === 'REPAIRING' && !$job->started_at) {
            $jobUpdates['started_at'] = now();
        }
        if ($request->has('diagnosis_notes') && trim((string) ($validated['diagnosis_notes'] ?? '')) !== '') {
            $jobUpdates['diagnosis_notes'] = trim((string) $validated['diagnosis_notes']);
        }

        $hasTopWarranty = $request->has('warranty_configured') || $request->has('has_warranty') || $request->filled('warranty_days');
        $topWarranty = $hasTopWarranty
            ? self::resolveWarrantyConfig($request, $validated, $job->resolvedWarrantyDays() ?: 90)
            : ['has_warranty' => $job->hasWarrantyCoverage(), 'warranty_days' => $job->resolvedWarrantyDays() ?: 90];

        if ($hasQuoteBreakdownInput) {
            [$quoteFields, $updatedFinalQuote] = $this->buildJobFinalQuoteUpdateFields($request, $validated, $topWarranty, $hasTopWarranty);
            $jobUpdates = array_merge($jobUpdates, $quoteFields);
        } elseif (!empty($validated['final_quoted_amount'])) {
            $updatedFinalQuote = round((float) $validated['final_quoted_amount'], 2);
            $jobUpdates['final_quoted_amount'] = $updatedFinalQuote;
            if ($hasTopWarranty) {
                $jobUpdates['has_warranty'] = $topWarranty['has_warranty'];
                $jobUpdates['warranty_days'] = $topWarranty['warranty_days'];
            }
        } elseif ($hasTopWarranty) {
            $jobUpdates['has_warranty'] = $topWarranty['has_warranty'];
            $jobUpdates['warranty_days'] = $topWarranty['warranty_days'];
        }

        if ($newStatus === 'COMPLETED') {
            $jobUpdates['completed_at'] = now();
        }

        return [$jobUpdates, $updatedFinalQuote];
    }

    private function buildJobFinalQuoteUpdateFields(Request $request, array $validated, array $topWarranty, bool $hasTopWarranty): array
    {
        $normalizedParts = Bid::normalizePartsList(
            $request->input('parts_items', []),
            false,
            $topWarranty['warranty_days'],
            $topWarranty['has_warranty']
        );
        $partsCost = round((float) collect($normalizedParts)->sum('cost'), 2);
        $laborCost = round((float) ($validated['labor_cost'] ?? 0), 2);
        $computedFinal = round($partsCost + $laborCost, 2);

        if ($computedFinal <= 0) {
            throw ValidationException::withMessages([
                'labor_cost' => 'Please enter at least one priced part or a bench labor fee greater than ৳0.',
            ]);
        }

        $finalQuoteItems = array_map(
            fn (array $p) => ['title' => $p['name'], 'amount' => (float) $p['cost'], 'type' => 'part', 'has_warranty' => (bool) $p['has_warranty'], 'warranty_days' => (int) $p['warranty_days']],
            $normalizedParts
        );
        if ($laborCost > 0 || empty($finalQuoteItems)) {
            $finalQuoteItems[] = ['title' => 'Technician Labor & Calibration', 'amount' => $laborCost, 'type' => 'labor'];
        }

        $fields = [
            'parts_items' => $normalizedParts,
            'parts_cost' => $partsCost,
            'labor_cost' => $laborCost,
            'final_quoted_amount' => $computedFinal,
            'final_quote_items' => $finalQuoteItems,
        ];

        if (count($normalizedParts) > 0) {
            $summary = Bid::summarizePartsWarranty($normalizedParts);
            $fields['has_warranty'] = $summary['has_warranty'];
            $fields['warranty_days'] = $summary['warranty_days'];
        } else {
            $fields['has_warranty'] = $hasTopWarranty ? $topWarranty['has_warranty'] : false;
            $fields['warranty_days'] = $hasTopWarranty ? $topWarranty['warranty_days'] : 0;
        }

        return [$fields, $computedFinal];
    }

    private function syncRequestAndNotifyOnStatusChange(
        Request $request,
        RepairJob $job,
        array $validated,
        string $newStatus,
        ?float $updatedFinalQuote
    ) {
        $currentReqStatus = strtoupper((string) ($job->repairRequest->status ?? ''));
        if ($currentReqStatus !== $newStatus && !$job->repairRequest->transitionTo($newStatus)) {
            return back()->with('error', "Invalid status transition from {$currentReqStatus} to {$newStatus}.");
        }
        if ($updatedFinalQuote !== null) {
            $job->repairRequest->update(['quoted_final_amount' => $updatedFinalQuote]);
        }

        $freshReq = $job->repairRequest->fresh(['repairJob', 'requestedShop', 'payments', 'deliveryJobs']);
        $orderRecord = Order::syncFromRepairRequest($freshReq);
        $trackingRecord = Tracking::recordEvent($freshReq, $newStatus, OrderWorkflowResolver::stageLabel($freshReq, $newStatus), [
            'actor_user_id' => $request->user()?->id,
            'location_text' => $job->shop?->name,
            'notes' => $validated['diagnosis_notes'] ?? null,
        ]);

        $this->dispatchBuyerJobStatusNotification($freshReq, $job, $newStatus, $orderRecord, $trackingRecord);

        if ($newStatus === 'COMPLETED') {
            DeliveryJob::where('repair_request_id', $freshReq->id)
                ->where('direction', 'TO_SHOP')
                ->where('status', 'PENDING')
                ->whereNull('delivery_agent_id')
                ->update(['status' => 'CANCELLED']);
            self::settleCompletedJobFinancials($job->fresh(['repairRequest', 'shop.vendorProfile']));
        }

        return null;
    }

    private function dispatchBuyerJobStatusNotification(
        RepairRequest $freshReq,
        RepairJob $job,
        string $newStatus,
        ?Order $orderRecord,
        ?Tracking $trackingRecord
    ): void {
        $buyerUser = $freshReq->customer_id ? User::find($freshReq->customer_id) : null;
        if (!$buyerUser) {
            return;
        }

        $isPureSparePart = $freshReq->isPureSparePartOrder();
        $isVendorBuyer = strtolower((string) $buyerUser->role) === 'vendor';
        $buyerSourceKey = $isVendorBuyer ? 'vendor_bulk_purchases' : 'tracking';
        $buyerSourceLabel = $isVendorBuyer ? 'Bulk Parts Purchases' : 'Tracking Updates';
        $shopTitle = $job->shop?->name ?? ($isPureSparePart ? 'The store' : 'The workshop');
        $hub = app(NotificationHubService::class);

        if (in_array($newStatus, ['RETURN_SCHEDULED', 'READY_FOR_DISPATCH', 'READY_FOR_PICKUP'], true)) {
            $this->notifyBuyerOnReadyOrReturn($freshReq, $job, $buyerUser, $hub, $newStatus, $isPureSparePart, $buyerSourceKey, $buyerSourceLabel, $shopTitle, $orderRecord, $trackingRecord);
            return;
        }

        $statusMessages = [
            'AT_SHOP' => ["Device Checked In (#{$freshReq->id})", "{$shopTitle} checked in your device for inspection."],
            'DIAGNOSING' => ["Bench Diagnostics Started (#{$freshReq->id})", "{$shopTitle} started diagnostic testing on your device."],
            'WAITING_APPROVAL' => ["Final Quote Ready (#{$freshReq->id})", "{$shopTitle} published the final diagnostic quote of ৳" . number_format((float) ($freshReq->quoted_final_amount ?? 0), 0) . ' for your review.'],
            'REPAIRING' => ["Repair Underway (#{$freshReq->id})", "{$shopTitle} is actively servicing your order."],
            'OUT_FOR_DELIVERY' => [$isPureSparePart ? "Parts Out for Delivery (#{$freshReq->id})" : "Out for Delivery (#{$freshReq->id})", $isPureSparePart ? 'Your spare parts order is on the way.' : 'Your device is on the way back to you.'],
            'COMPLETED' => ["Order #{$freshReq->id} Completed", $isPureSparePart ? "{$shopTitle} marked spare parts order #{$freshReq->id} completed. Invoice details are ready." : "{$shopTitle} marked order #{$freshReq->id} completed. Invoice & warranty details are ready."],
        ];
        if (!isset($statusMessages[$newStatus])) {
            return;
        }

        [$notifTitle, $notifBody] = $statusMessages[$newStatus];
        $hub->notify($buyerUser, [
            'type' => $newStatus === 'WAITING_APPROVAL' ? 'FINAL_QUOTE_READY' : 'delivery_milestone',
            'source_key' => $newStatus === 'WAITING_APPROVAL' && !$isVendorBuyer ? 'orders' : $buyerSourceKey,
            'source_label' => $newStatus === 'WAITING_APPROVAL' && !$isVendorBuyer ? 'Orders & Quotes' : $buyerSourceLabel,
            'source_entity_type' => $job->shop_id ? 'shop' : null,
            'source_entity_id' => $job->shop_id,
            'order_id' => $orderRecord?->id,
            'tracking_id' => $trackingRecord?->id,
            'severity' => $newStatus === 'COMPLETED' ? 'success' : 'info',
            'title' => $notifTitle,
            'message' => $notifBody,
            'action_url' => '/requests/' . $freshReq->id . '/track',
            'meta' => ['shop_name' => $shopTitle],
        ]);
    }

    private function notifyBuyerOnReadyOrReturn(
        RepairRequest $freshReq,
        RepairJob $job,
        User $buyerUser,
        NotificationHubService $hub,
        string $newStatus,
        bool $isPureSparePart,
        string $buyerSourceKey,
        string $buyerSourceLabel,
        string $shopTitle,
        ?Order $orderRecord,
        ?Tracking $trackingRecord
    ): void {
        if ($freshReq->hasReturnCourierLeg() && in_array($newStatus, ['RETURN_SCHEDULED', 'READY_FOR_DISPATCH'], true)) {
            $returnDelivery = app(DeliveryLifecycleService::class)->ensureDeliveryJob($freshReq, $job->fresh(), 'TO_CUSTOMER');
            if (Schema::hasColumn('delivery_jobs', 'shipment_purpose') && empty($returnDelivery->shipment_purpose)) {
                $returnDelivery->update(['shipment_purpose' => $isPureSparePart ? 'PARTS_DELIVERY' : 'DEVICE_RETURN']);
            }
            $title = $isPureSparePart ? 'Spare Parts Packed & Ready for Delivery' : 'Ready for Return Delivery';
            $message = $isPureSparePart
                ? "{$shopTitle} packed your spare parts order #{$freshReq->id} and queued a courier ({$returnDelivery->tracking_code})."
                : "{$shopTitle} completed bench service for #{$freshReq->id} and queued a return courier ({$returnDelivery->tracking_code}).";
        } else {
            $title = $isPureSparePart ? 'Ready for Store Pickup' : 'Device Ready for In-Shop Pickup';
            $message = $isPureSparePart
                ? "Your spare parts order #{$freshReq->id} is packed and ready for collection at {$shopTitle}."
                : "{$shopTitle} finished servicing order #{$freshReq->id}. Pick up your device at the shop.";
        }

        $hub->notify($buyerUser, [
            'type' => 'delivery_milestone',
            'source_key' => $buyerSourceKey,
            'source_label' => $buyerSourceLabel,
            'source_entity_type' => $job->shop_id ? 'shop' : null,
            'source_entity_id' => $job->shop_id,
            'order_id' => $orderRecord?->id,
            'tracking_id' => $trackingRecord?->id,
            'severity' => 'info',
            'title' => $title,
            'message' => $message,
            'action_url' => '/requests/' . $freshReq->id . '/track',
            'meta' => ['shop_name' => $shopTitle],
        ]);
    }

    private function redirectAfterJobStatusUpdate(RepairJob $job, string $newStatus)
    {
        $isPureSparePartFlash = $job->repairRequest && $job->repairRequest->isPureSparePartOrder();
        $returnMsg = ($job->repairRequest && !$job->repairRequest->hasReturnCourierLeg())
            ? ($isPureSparePartFlash ? ' — Customer notified that items are ready for store pickup.' : ' — Customer notified that device is ready for in-shop pickup.')
            : ' — Courier dispatch queued.';
        $completedMsg = $isPureSparePartFlash ? ' — Invoice & order ledger settled.' : ' — Invoice, warranty & ledger settled.';

        return redirect('/vendor/dashboard?tab=' . ($isPureSparePartFlash ? 'spare_part_orders' : 'assigned_jobs'))
            ->with(
                'success',
                'Updated ' . ($isPureSparePartFlash ? 'Order' : 'Job') . " #{$job->id} status to {$newStatus}"
                . ($newStatus === 'WAITING_APPROVAL' ? ' — Final quote sent to customer for approval.' : '')
                . (in_array($newStatus, ['RETURN_SCHEDULED', 'READY_FOR_DISPATCH', 'READY_FOR_PICKUP'], true) ? $returnMsg : '')
                . ($newStatus === 'COMPLETED' ? $completedMsg : '')
            );
    }

    private static function resolveWarrantyConfig(Request $request, array $validated, int $defaultDays = 90): array
    {
        if ($request->has('warranty_configured') || $request->has('has_warranty')) {
            $hasWarranty = $request->boolean('has_warranty');
            $rawDays = (int) ($validated['warranty_days'] ?? ($defaultDays > 0 ? $defaultDays : 90));
            return ['has_warranty' => $hasWarranty, 'warranty_days' => $hasWarranty ? max(1, $rawDays) : 0];
        }

        $hasExplicitDays = array_key_exists('warranty_days', $validated) && $validated['warranty_days'] !== null;
        $days = $hasExplicitDays ? max(0, (int) $validated['warranty_days']) : $defaultDays;
        return ['has_warranty' => $days > 0, 'warranty_days' => $days];
    }

    private function guardUnapprovedAuthenticatedVendor(Request $request)
    {
        $user = $request->user();
        if (!$user) {
            return ($request->expectsJson() || $request->is('api/*'))
                ? response()->json(['status' => 'error', 'message' => 'Authentication required.'], 401)
                : redirect()->route('login')->with('warning', 'Please sign in with your vendor partner account to open the Vendor Dashboard.');
        }

        if (in_array($user->role, ['delivery_agent', 'delivery'], true)) {
            return ($request->expectsJson() || $request->is('api/*'))
                ? response()->json(['status' => 'error', 'message' => 'Delivery partner accounts cannot access the Vendor Dashboard.'], 403)
                : redirect('/delivery');
        }

        if ($user->role === 'customer') {
            return ($request->expectsJson() || $request->is('api/*'))
                ? response()->json(['status' => 'error', 'message' => 'Vendor partner account required.'], 403)
                : redirect()->route('vendor.apply')->with('warning', 'Apply as a partner repair shop below (or sign in to your vendor account) to access the Vendor Dashboard.');
        }

        if ($user->role === 'admin') {
            return null;
        }

        if ($user->role !== 'vendor') {
            abort(403, 'Only approved vendor partner accounts or administrators can perform this action.');
        }

        return $this->validateVendorProfileApprovalAndSetup($request, $user);
    }

    private function validateVendorProfileApprovalAndSetup(Request $request, User $user)
    {
        $owned = VendorProfile::with('shops')->where('user_id', $user->id)->first();
        if (!$owned) {
            return ($request->expectsJson() || $request->is('api/*'))
                ? response()->json(['status' => 'error', 'message' => 'Please submit your vendor partner application first.'], 403)
                : redirect()->route('vendor.apply');
        }

        if ($request->filled('vendor_profile_id') && (int) $request->input('vendor_profile_id') !== (int) $owned->id) {
            abort(403, 'You are not authorized to access or modify another vendor\'s profile.');
        }

        if ($owned->verification_status !== 'approved') {
            $statusUpper = strtoupper(str_replace('_', ' ', (string) $owned->verification_status));
            $msg = "Your vendor application for '{$owned->shop_name}' is currently {$statusUpper}. Admin verification is required before accessing the Vendor Operations Dashboard.";
            return ($request->expectsJson() || $request->is('api/*'))
                ? response()->json(['status' => 'error', 'message' => $msg, 'verification_status' => $owned->verification_status], 403)
                : redirect()->route('vendor.onboarding')->with('warning', $msg);
        }

        $primaryShop = $owned->shops->sortBy('id')->first();
        if ($primaryShop && !$primaryShop->setup_complete && $primaryShop->inspection_fee === null) {
            return ($request->expectsJson() || $request->is('api/*'))
                ? response()->json(['status' => 'error', 'message' => 'Please complete your post-approval shop setup before accessing the Vendor Dashboard.'], 403)
                : redirect()->route('vendor.setup-shop')->with('warning', 'Your vendor application is approved. Complete your shop pricing and service configuration below to access the Vendor Dashboard.');
        }

        return null;
    }

    private function resolveVendorProfile(Request $request): VendorProfile
    {
        $user = $request->user();
        if (!$user) {
            abort(401, 'Authentication required.');
        }

        if ($user->role === 'admin') {
            if ($request->filled('vendor_profile_id')) {
                return VendorProfile::findOrFail((int) $request->input('vendor_profile_id'));
            }
            $adminOwned = VendorProfile::where('user_id', $user->id)->first();
            if ($adminOwned) {
                return $adminOwned;
            }
            $previewProfile = VendorProfile::where('shop_name', 'ProTech Solutions')->first()
                ?? VendorProfile::where('verification_status', 'approved')->orderBy('id')->first()
                ?? VendorProfile::orderBy('id')->first();
            abort_if(!$previewProfile, 404, 'No vendor profile is available to preview.');
            return $previewProfile;
        }

        if ($user->role !== 'vendor') {
            abort(403, 'Only approved vendor partner accounts or administrators can perform this action.');
        }

        $owned = VendorProfile::where('user_id', $user->id)->first();
        if (!$owned) {
            abort(403, 'Vendor profile not found.');
        }
        if ($request->filled('vendor_profile_id') && (int) $request->input('vendor_profile_id') !== (int) $owned->id) {
            abort(403, 'You are not authorized to act on behalf of another vendor profile.');
        }

        return $owned;
    }
}
