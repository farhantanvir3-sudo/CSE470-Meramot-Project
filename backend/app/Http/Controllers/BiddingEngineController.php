<?php

namespace App\Http\Controllers;

use App\Models\Bid;
use App\Models\RepairRequest;
use App\Models\RepairShop;
use App\Models\VendorProfile;
use App\Services\MarketplaceSearchEngine;
use App\Support\BdTime;
use Illuminate\Http\Request;

/**
 * ============================================================================
 * Feature R12: Live Bidding Engine, Marketplace Filters & Quote Withdrawal
 * ============================================================================
 * Assigned Developer: Farhan Tanvir [22299179] | Sprint 2
 * MVC Layer: Controller
 * ============================================================================
 */
class BiddingEngineController extends Controller
{
    /**
     * List all bids for a specific repair request (JSON) or show live bidding board view.
     */
    public function index(Request $request, $requestId = null)
    {
        if (!$requestId && !$request->is('api/*')) {
            $user = $request->user();
            if (!$user) {
                return redirect()->route('login')->with(
                    'warning',
                    'Please sign in with your verified vendor account to access the Live Bidding Board.'
                );
            }

            if (in_array($user->role, ['delivery_agent', 'delivery'], true)) {
                return redirect('/delivery');
            }

            if ($user->role === 'customer') {
                return redirect()->route('vendor.apply')->with(
                    'warning',
                    'Only verified partner workshops can access the Live Bidding Board.'
                );
            }

            if ($user->role !== 'vendor' && $user->role !== 'admin') {
                abort(403, 'Only verified partner workshops or administrators can access the Bidding Board.');
            }

            $ownedProfile = null;
            if ($user->role === 'vendor') {
                $ownedProfile = VendorProfile::with('shops')->where('user_id', $user->id)->first();
                if (!$ownedProfile) {
                    return redirect()->route('vendor.apply');
                }
                if ($ownedProfile->verification_status !== 'approved') {
                    return redirect()->route('vendor.onboarding')->with(
                        'warning',
                        "Your vendor application for '{$ownedProfile->shop_name}' must be approved by an admin before placing marketplace bids."
                    );
                }
                $primaryShop = $ownedProfile->shops->sortBy('id')->first();
                if ($primaryShop && !$primaryShop->setup_complete && $primaryShop->inspection_fee === null) {
                    return redirect()->route('vendor.setup-shop')->with(
                        'warning',
                        'Please complete your shop setup before placing marketplace bids.'
                    );
                }
            }

            $vendorProfile = $ownedProfile
                ?? ($user->role === 'admin'
                    ? (VendorProfile::with('shops')->where('shop_name', 'ProTech Solutions')->first()
                        ?? VendorProfile::with('shops')->where('verification_status', 'approved')->first())
                    : null);

            $vendorShops = $vendorProfile
                ? $vendorProfile->shops->where('is_active', true)->values()
                : RepairShop::where('is_active', true)->where('is_public', true)->take(3)->get();
            $myShopIds = $vendorShops->pluck('id')->map(fn ($id) => (int) $id)->all();

            $search = trim((string) $request->query('q', ''));
            $deviceFilter = trim((string) $request->query('device_type', ''));
            $areaFilter = trim((string) $request->query('area', ''));
            $modeFilter = strtolower(trim((string) $request->query('mode', '')));
            $scopeFilter = strtolower(trim((string) $request->query('scope', 'all')));
            $sort = strtolower(trim((string) $request->query('sort', 'newest')));

            $query = RepairRequest::with([
                'customer',
                'bids' => fn ($bq) => $bq->where('status', '!=', 'WITHDRAWN')->with('shop'),
            ])
                ->withCount(['bids as active_bids_count' => fn ($bq) => $bq->where('status', '!=', 'WITHDRAWN')])
                ->whereIn('status', ['PENDING', 'BIDDING'])
                ->where(function ($q) {
                    $q->whereNull('source')->orWhere('source', '!=', 'DIRECT_SERVICE');
                });

            if ($user->role !== 'admin') {
                $query->where(function ($q) use ($myShopIds) {
                    $q->whereNull('source')
                        ->orWhere('source', '!=', 'DIRECT_CUSTOM_SHOP');
                    if (!empty($myShopIds)) {
                        $q->orWhereIn('requested_shop_id', $myShopIds);
                    }
                });
            }

            $searchRelevanceOrder = MarketplaceSearchEngine::applySearch(
                $query,
                $search,
                ['title', 'brand', 'model_name'],
                ['problem', 'pickup_address']
            );

            if ($deviceFilter !== '') {
                $query->whereRaw('LOWER(COALESCE(device_type, \'\')) LIKE ?', ['%' . strtolower($deviceFilter) . '%']);
            }

            if ($areaFilter !== '') {
                $query->whereRaw('LOWER(COALESCE(pickup_address, \'\')) LIKE ?', ['%' . strtolower($areaFilter) . '%']);
            }

            if ($modeFilter === 'pickup') {
                $query->where('preferred_pickup', true);
            } elseif ($modeFilter === 'walk_in') {
                $query->where('preferred_pickup', false);
            }

            if ($scopeFilter === 'direct' && !empty($myShopIds)) {
                $query->whereIn('requested_shop_id', $myShopIds);
            } elseif ($scopeFilter === 'my_bids' && !empty($myShopIds)) {
                $query->whereHas('bids', fn ($bq) => $bq->whereIn('shop_id', $myShopIds)->where('status', '!=', 'WITHDRAWN'));
            } elseif ($scopeFilter === 'unbid' && !empty($myShopIds)) {
                $query->whereDoesntHave('bids', fn ($bq) => $bq->whereIn('shop_id', $myShopIds)->where('status', '!=', 'WITHDRAWN'));
            }

            if ($searchRelevanceOrder !== null) {
                $query->orderByRaw($searchRelevanceOrder['sql'], $searchRelevanceOrder['bindings']);
            }

            if ($sort === 'fewest_bids') {
                $query->orderBy('active_bids_count', 'asc')->orderByDesc('id');
            } elseif ($sort === 'oldest') {
                $query->orderBy('created_at', 'asc');
            } else {
                $query->latest();
            }

            if ($request->boolean('poll')) {
                $count = (clone $query)->count();
                $latest = (clone $query)->latest('id')->first(['id', 'updated_at']);
                return response()->json([
                    'ok' => true,
                    'open_count' => $count,
                    'latest_id' => $latest?->id,
                    'server_time' => BdTime::format(now(), 'h:i:s A'),
                ]);
            }

            $openRequests = $query->paginate(12)->withQueryString();

            return view('vendor.bidding-board', compact(
                'openRequests',
                'vendorShops',
                'search',
                'deviceFilter',
                'areaFilter',
                'modeFilter',
                'scopeFilter',
                'sort'
            ));
        }

        $user = $request->user();
        if (!$user) {
            return response()->json([
                'status' => 'error',
                'message' => 'Authentication required.',
            ], 401);
        }

        $repairRequest = RepairRequest::with(['repairJob.shop', 'requestedShop'])->findOrFail($requestId);
        $bidsQuery = Bid::with('shop')
            ->where('repair_request_id', $repairRequest->id)
            ->where('status', '!=', 'WITHDRAWN')
            ->orderBy('proposed_cost', 'asc');

        if ($user->role === 'admin' || (int) $repairRequest->customer_id === (int) $user->id) {
            // Admin and the customer who owns the request can view all active bids.
        } elseif ($user->role === 'vendor') {
            $vp = VendorProfile::with('shops')->where('user_id', $user->id)->first();
            if (!$vp || $vp->verification_status !== 'approved') {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Approved vendor account required to view request bids.',
                ], 403);
            }
            $myShopIds = $vp->shops->pluck('id')->map(fn ($id) => (int) $id)->all();
            if (empty($myShopIds)) {
                return response()->json(['status' => 'success', 'data' => []]);
            }
            $bidsQuery->whereIn('shop_id', $myShopIds);
        } else {
            return response()->json([
                'status' => 'error',
                'message' => 'You are not authorized to view bids for this repair request.',
            ], 403);
        }

        $bids = $bidsQuery->get();

        return response()->json([
            'status' => 'success',
            'data' => $bids,
        ]);
    }

    /**
     * Submit a new diagnostic quote/bid from a verified vendor (API + Web compatible).
     */
    public function store(Request $request, $requestId)
    {
        $user = $request->user();
        if (!$user) {
            return ($request->expectsJson() || $request->is('api/*'))
                ? response()->json(['status' => 'error', 'message' => 'Authentication required.'], 401)
                : redirect()->route('login');
        }

        if (!in_array($user->role, ['vendor', 'admin'], true)) {
            abort(403, 'Only approved workshops can submit bids.');
        }

        return app(VendorBranchController::class)->submitBid($request, $requestId);
    }

    /**
     * Withdraw a vendor's active quote prior to customer acceptance.
     * Route: POST /vendor/bids/{bidId}/withdraw
     */
    public function withdrawBid(Request $request, $bidId)
    {
        $user = $request->user();
        if (!$user) {
            return ($request->expectsJson() || $request->is('api/*'))
                ? response()->json(['status' => 'error', 'message' => 'Authentication required.'], 401)
                : redirect()->route('login');
        }

        $bid = Bid::with(['shop', 'repairRequest'])->findOrFail($bidId);
        $repairRequest = $bid->repairRequest;

        if ($user->role === 'vendor') {
            $vp = VendorProfile::where('user_id', $user->id)->first();
            if (!$vp || !$bid->shop || (int) $bid->shop->vendor_profile_id !== (int) $vp->id) {
                abort(403, 'You can only withdraw estimates submitted by your own workshop.');
            }
        } elseif ($user->role !== 'admin') {
            abort(403, 'Unauthorized quote withdrawal attempt.');
        }

        if (
            !$repairRequest
            || !in_array(strtoupper((string) $repairRequest->status), ['PENDING', 'BIDDING'], true)
            || (int) $repairRequest->selected_bid_id === (int) $bid->id
        ) {
            if ($request->expectsJson() || $request->is('api/*')) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Accepted or closed estimates can no longer be withdrawn.',
                ], 422);
            }
            return back()->with('error', 'Accepted or closed estimates can no longer be withdrawn.');
        }

        $bid->update(['status' => 'WITHDRAWN']);

        if ($request->expectsJson() || $request->is('api/*')) {
            return response()->json([
                'status' => 'success',
                'message' => 'Diagnostic estimate withdrawn.',
            ]);
        }

        return back()->with('success', 'Your diagnostic estimate on Ticket #' . $repairRequest->id . ' has been withdrawn.');
    }

    /**
     * Customer accepts a specific vendor bid (API endpoint synchronized with Web acceptBid).
     */
    public function acceptBid(Request $request, $bidId)
    {
        $user = $request->user();
        if (!$user) {
            return response()->json([
                'status' => 'error',
                'message' => 'Authentication required.',
            ], 401);
        }

        $bid = Bid::with('shop')->findOrFail($bidId);
        $repairRequest = RepairRequest::findOrFail($bid->repair_request_id);

        if ($user->isBanned()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Banned accounts cannot accept repair bids.',
            ], 403);
        }

        $isOwnerCustomer = $user->role === 'customer' && (int) $repairRequest->customer_id === (int) $user->id;
        if (!$isOwnerCustomer && $user->role !== 'admin') {
            return response()->json([
                'status' => 'error',
                'message' => 'You are not authorized to accept bids on this repair request.',
            ], 403);
        }

        if (!in_array(strtoupper((string) $repairRequest->status), ['PENDING', 'BIDDING'], true)) {
            return response()->json([
                'status' => 'error',
                'message' => 'A bid has already been accepted or this request is no longer open for bidding.',
            ], 422);
        }

        $subRequest = Request::create(
            "/requests/{$repairRequest->id}/accept-bid",
            'POST',
            ['bid_id' => $bid->id]
        );
        $subRequest->setUserResolver(fn () => $user);

        app(StatusTransitionController::class)->acceptBid($subRequest, $repairRequest->id);

        return response()->json([
            'status' => 'success',
            'message' => 'Bid accepted! Repair request assigned to vendor.',
            'data' => $bid->fresh('shop'),
        ]);
    }
}
