<?php

namespace App\Http\Controllers;

use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Order;
use App\Models\PaymentTransaction;
use App\Models\RepairJob;
use App\Models\RepairRequest;
use App\Models\RepairShop;
use App\Models\ServicePackage;
use App\Models\ShopService;
use App\Models\SparePartListing;
use App\Models\Tracking;
use App\Models\User;
use App\Models\VendorProfile;
use App\Services\GeolocationService;
use App\Services\MarketplacePricingService;
use App\Services\MarketplaceSearchEngine;
use App\Services\NotificationHubService;
use App\Services\OrderPricingEngine;
use App\Services\RecentSearchService;
use App\Support\InputSanitizer;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * ============================================================================
 * FEATURE R8: Direct Service Package Catalog & Unified Direct-Order Cart Flow
 * ============================================================================
 * Assigned Member: Shanid Sajjatuz Islam [Student ID: 23201465]
 * Merged Architecture: Farhan Tanvir [22299179] (Direct-Order + Quickmatch)
 * Sprint: Sprint 2 (Nov 13 – Nov 27, 2026)
 * Models Touched: ServicePackage, Cart, CartItem, RepairShop, RepairRequest, RepairJob
 * Views Rendered (from root `frontend/views/`):
 *   - packages/catalog.blade.php
 *   - packages/cart.blade.php
 *   - packages/checkout.blade.php
 * ============================================================================
 */
class ServicePackageController extends Controller
{
    public const REGULAR_DELIVERY_FEE = 80;
    public const EXPRESS_DELIVERY_FEE = 150;
    public const SERVICE_CHARGE_RATE = 0.05;
    public const MIN_SERVICE_CHARGE = 30;
    public const MAX_QUICKMATCH_RADIUS_KM = 20.0;
    public const PROXIMITY_BAND_KM = 1.0;

    public static function resolveCommissionRatePct(?RepairShop $shop = null, array $customerLocation = [], array $cart = []): float
    {
        if (empty($customerLocation) && empty($cart)) {
            return $shop
                ? $shop->effectiveCommissionRatePct()
                : VendorProfile::DEFAULT_COMMISSION_RATE;
        }

        return MarketplacePricingService::resolveOrderFeeRatePct($shop, $customerLocation, [
            'cart' => $cart,
        ]);
    }

    public static function calculateServiceCharge(float $subtotal, ?RepairShop $shop = null, array $customerLocation = [], array $cart = []): float
    {
        if ($subtotal <= 0) {
            return 0.0;
        }
        $ratePct = self::resolveCommissionRatePct($shop, $customerLocation, $cart);
        return round($subtotal * ($ratePct / 100.0), 2);
    }

    /**
     * Evaluate promotional voucher codes against cart subtotal, delivery fee, and matched shop/user rules.
     */
    public static function evaluateVoucher(
        ?string $rawCode,
        float $subtotal,
        float $deliveryFee = 80.0,
        ?RepairShop $shop = null,
        ?User $user = null,
        ?float $activeFeeRatePct = null,
        ?string $paymentMethod = null,
        bool $isCourierFulfillment = true,
        bool $enforcePaymentMethod = false,
        ?int $currentRepairRequestId = null
    ): array {
        return app(\App\Services\VoucherService::class)->evaluate(
            $rawCode,
            $subtotal,
            $deliveryFee,
            $shop,
            $user,
            $activeFeeRatePct,
            $paymentMethod,
            $isCourierFulfillment,
            $enforcePaymentMethod,
            $currentRepairRequestId
        );
    }

    /**
     * Apply a single voucher to the active cart session (replaces any prior voucher).
     * Route: POST /cart/voucher/apply
     */
    public function applyVoucher(Request $request)
    {
        $cart = session()->get('cart', []);
        $isSparePartCart = $this->cartHasSpareParts($cart);
        if ($resp = $this->guardCustomerOrdering($request, $isSparePartCart)) {
            return $resp;
        }

        $validated = $request->validate([
            'voucher_code' => 'required|string|max:40',
            'fulfillment_mode' => 'nullable|in:COURIER_PICKUP,IN_SHOP',
            'pickup_method' => 'nullable|in:NONE,IN_SHOP,COURIER',
            'return_method' => 'nullable|in:IN_SHOP,COURIER',
            'delivery_type' => 'nullable|in:REGULAR,EXPRESS',
            'payment_method' => 'nullable|string|max:24',
        ]);

        $requiredPackageIds = $this->extractRequiredPackageIds($cart);
        $activeShop = !empty($cart) ? $this->resolveTargetShop(null, $request, $requiredPackageIds) : null;
        $customerLocation = $this->resolveCustomerLocation($request);

        $pricing = OrderPricingEngine::calculateCartBreakdown(
            $cart,
            $activeShop,
            $customerLocation,
            [
                'fulfillment_mode' => $validated['fulfillment_mode'] ?? null,
                'pickup_method' => $validated['pickup_method'] ?? null,
                'return_method' => $validated['return_method'] ?? null,
                'delivery_type' => $validated['delivery_type'] ?? 'REGULAR',
            ],
            $validated['voucher_code'],
            $request->user(),
            $validated['payment_method'] ?? null,
            false,
            false
        );

        $eval = $pricing['voucher_eval'];

        if (!$eval['valid']) {
            if ($request->expectsJson()) {
                return response()->json(['success' => false, 'message' => $eval['error']], 422);
            }
            return back()->with('error', $eval['error'] ?: 'Invalid voucher code.');
        }

        // Enforce strictly 1 active voucher at once in cart session
        session()->put('cart_voucher_code', $eval['code']);

        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'voucher_code' => $eval['code'],
                'discount' => $eval['discount'],
                'discount_type' => $eval['discount_type'],
                'discount_value' => $eval['discount_value'],
                'max_discount_amount' => $eval['max_discount_amount'],
                'min_order_amount' => $eval['min_order_amount'],
                'required_payment_method' => $eval['required_payment_method'],
                'label' => $eval['label'],
            ]);
        }

        return back()->with('success', "Voucher {$eval['code']} applied — {$eval['label']} (-৳" . number_format($eval['discount'], 0) . ').');
    }

    /**
     * Remove active promotional voucher from cart session.
     * Route: DELETE /cart/voucher
     */
    public function removeVoucher(Request $request)
    {
        session()->forget('cart_voucher_code');
        if ($request->expectsJson()) {
            return response()->json(['success' => true]);
        }
        return back()->with('success', 'Promo voucher removed.');
    }

    /**
     * Persist navbar / browser map location into session and refresh auto-matched workshop.
     * Route: POST /location/sync
     */
    public function syncCustomerLocation(Request $request)
    {
        $validated = $request->validate([
            'lat' => 'nullable|numeric|between:-90,90',
            'lng' => 'nullable|numeric|between:-180,180',
            'city' => 'nullable|string|max:100',
            'area' => 'nullable|string|max:120',
            'address' => 'nullable|string|max:500',
        ]);

        $rawLat = isset($validated['lat']) ? (float) $validated['lat'] : null;
        $rawLng = isset($validated['lng']) ? (float) $validated['lng'] : null;
        $area = trim((string) ($validated['area'] ?? '')) ?: null;
        $address = trim((string) ($validated['address'] ?? '')) ?: null;

        $city = GeolocationService::normalizeCityName(
            $validated['city'] ?? null,
            $area,
            $address,
            $rawLat,
            $rawLng
        );

        $hasCoordinates = $rawLat !== null && $rawLng !== null;
        $lat = $rawLat;
        $lng = $rawLng;

        if (!$hasCoordinates && $area !== null && strcasecmp($area, $city) !== 0) {
            $areaCoords = GeolocationService::getAreaCoordinates($area);
            if ($areaCoords) {
                $lat = $areaCoords['lat'];
                $lng = $areaCoords['lng'];
                $hasCoordinates = true;
            }
        }

        $location = [
            'city' => $city,
            'area' => $area,
            'address' => $address,
            'lat' => $lat,
            'lng' => $lng,
            'has_coordinates' => $hasCoordinates,
            'is_default_fallback' => false,
        ];

        session()->put('customer_location', $location);

        $matched = null;
        $requiredPackageIds = $this->extractRequiredPackageIds();
        if (!session('cart_shop_locked')) {
            session()->forget(['cart_shop_manual', 'cart_shop_id']);
            $matched = $this->quickMatchWorkshop($location, $requiredPackageIds);
            if (!empty(session('cart', []))) {
                if ($matched) {
                    session()->put('cart_shop_id', $matched->id);
                }
                $this->syncDatabaseCart($request->user(), $matched, session('cart', []));
            }
        } elseif (session('cart_shop_id')) {
            $matched = RepairShop::find(session('cart_shop_id'));
        }

        return response()->json([
            'success' => true,
            'city' => $location['city'],
            'area' => $location['area'],
            'shop_id' => $matched?->id,
            'shop_name' => $matched?->name,
        ]);
    }

    /**
     * Resolve customer's active city & coordinates from request, session, or authenticated profile.
     */
    private function resolveCustomerLocation(?Request $request = null): array
    {
        if ($request) {
            $hasReqLoc = $request->filled('customer_lat')
                || $request->filled('lat')
                || $request->filled('customer_city')
                || $request->filled('city')
                || $request->filled('customer_area')
                || $request->filled('area');

            if ($hasReqLoc) {
                $rawLat = $request->filled('customer_lat')
                    ? (float) $request->input('customer_lat')
                    : ($request->filled('lat') ? (float) $request->input('lat') : null);
                $rawLng = $request->filled('customer_lng')
                    ? (float) $request->input('customer_lng')
                    : ($request->filled('lng') ? (float) $request->input('lng') : null);
                $rawCity = $request->input('customer_city', $request->input('city'));
                $rawArea = trim((string) $request->input('customer_area', $request->input('area', ''))) ?: null;
                $rawAddr = trim((string) $request->input('address', '')) ?: null;

                $city = GeolocationService::normalizeCityName($rawCity, $rawArea, $rawAddr, $rawLat, $rawLng);
                $hasCoords = $rawLat !== null && $rawLng !== null;
                $lat = $rawLat;
                $lng = $rawLng;

                if (!$hasCoords && $rawArea !== null && strcasecmp($rawArea, $city) !== 0) {
                    $areaCoords = GeolocationService::getAreaCoordinates($rawArea);
                    if ($areaCoords) {
                        $lat = $areaCoords['lat'];
                        $lng = $areaCoords['lng'];
                        $hasCoords = true;
                    }
                }

                $reqLoc = [
                    'city' => $city,
                    'area' => $rawArea,
                    'address' => $rawAddr,
                    'lat' => $lat,
                    'lng' => $lng,
                    'has_coordinates' => $hasCoords,
                    'is_default_fallback' => false,
                ];
                session()->put('customer_location', $reqLoc);

                return $reqLoc;
            }
        }

        $sessionLoc = session('customer_location');
        if (is_array($sessionLoc) && !empty($sessionLoc['city'])) {
            return $sessionLoc;
        }

        $user = $request?->user() ?? auth()->user();
        if ($user && ($user->latitude !== null || $user->longitude !== null || !empty($user->city) || !empty($user->area) || !empty($user->address))) {
            $rawLat = $user->latitude !== null ? (float) $user->latitude : null;
            $rawLng = $user->longitude !== null ? (float) $user->longitude : null;
            $area = trim((string) ($user->area ?? '')) ?: null;
            $address = trim((string) ($user->address ?? '')) ?: null;
            $city = GeolocationService::normalizeCityName($user->city, $area, $address, $rawLat, $rawLng);

            $hasCoords = $rawLat !== null && $rawLng !== null;
            $lat = $rawLat;
            $lng = $rawLng;

            if (!$hasCoords && $area !== null && strcasecmp($area, $city) !== 0) {
                $areaCoords = GeolocationService::getAreaCoordinates($area);
                if ($areaCoords) {
                    $lat = $areaCoords['lat'];
                    $lng = $areaCoords['lng'];
                    $hasCoords = true;
                }
            }

            return [
                'city' => $city,
                'area' => $area,
                'address' => $address,
                'lat' => $lat,
                'lng' => $lng,
                'has_coordinates' => $hasCoords,
                'is_default_fallback' => false,
            ];
        }

        return [
            'city' => 'Dhaka',
            'area' => null,
            'address' => null,
            'lat' => 23.7806,
            'lng' => 90.4070,
            'has_coordinates' => true,
            'is_default_fallback' => true,
        ];
    }

    /**
     * Resolve geographic coordinates for a workshop (stored lat/lng or area centroid fallback).
     */
    private function resolveShopCoordinates(RepairShop $shop): ?array
    {
        if ($shop->latitude !== null && $shop->longitude !== null) {
            return [
                'lat' => (float) $shop->latitude,
                'lng' => (float) $shop->longitude,
            ];
        }

        if (!empty($shop->area)) {
            $areaCoords = GeolocationService::getAreaCoordinates($shop->area);
            if ($areaCoords) {
                return $areaCoords;
            }
        }

        if (!empty($shop->city)) {
            return GeolocationService::getAreaCoordinates($shop->city);
        }

        return null;
    }

    /**
     * Filter workshops to strictly the customer's city and within max local service radius,
     * computing dynamic Haversine distance when customer coordinates exist.
     */
    private function isStrictPackageCapabilityActive(): bool
    {
        return DB::table('repair_shop_service_package')->exists()
            || VendorProfile::whereNotNull('provides_fixed_packages')->exists();
    }

    /**
     * @return int[]
     */
    private function extractRequiredPackageIds(?array $cart = null): array
    {
        $items = $cart ?? session()->get('cart', []);
        $ids = [];
        foreach ($items as $item) {
            if (($item['source'] ?? '') === 'QUICKMATCH_PACKAGE' && !empty($item['id'])) {
                $ids[] = (int) $item['id'];
            }
        }
        return array_values(array_unique(array_filter($ids, fn (int $id) => $id > 0)));
    }

    /**
     * @param  int[]  $packageIds
     */
    private function shopSupportsPackages(?RepairShop $shop, array $packageIds): bool
    {
        if (!$shop) {
            return false;
        }
        if (empty($packageIds) || !$this->isStrictPackageCapabilityActive()) {
            return true;
        }

        if ($shop->relationLoaded('servicePackages')) {
            $offered = $shop->servicePackages->pluck('id')->map(fn ($id) => (int) $id)->all();
            foreach ($packageIds as $pkgId) {
                if (!in_array((int) $pkgId, $offered, true)) {
                    return false;
                }
            }
            return true;
        }

        $matchedCount = DB::table('repair_shop_service_package')
            ->where('repair_shop_id', $shop->id)
            ->whereIn('service_package_id', $packageIds)
            ->distinct('service_package_id')
            ->count('service_package_id');

        return $matchedCount >= count($packageIds);
    }

    /**
     * @param  int[]  $packageIds
     */
    private function collectLocalEligibleShops(array $customerLocation, float $maxRadiusKm = self::MAX_QUICKMATCH_RADIUS_KM, array $packageIds = []): Collection
    {
        $city = strtolower(trim((string) ($customerLocation['city'] ?? 'Dhaka')));
        $hasCoords = !empty($customerLocation['has_coordinates'])
            && $customerLocation['lat'] !== null
            && $customerLocation['lng'] !== null;

        $query = RepairShop::query()
            ->select([
                'id', 'vendor_profile_id', 'name', 'slug', 'city', 'area', 'branch_name', 'is_branch',
                'latitude', 'longitude', 'delivery_radius_km', 'rating', 'is_featured',
                'categories', 'supports_pickup', 'supports_onsite_repair', 'free_delivery',
                'review_count', 'inspection_fee', 'base_labor_fee', 'setup_complete', 'accepts_direct_orders',
            ])
            ->where('is_active', true)
            ->where('is_public', true)
            ->where('setup_complete', true)
            ->where('accepts_direct_orders', true)
            ->where(function ($q) {
                $q->whereRaw("categories::text ILIKE ?", ['%COURIER_PICKUP%'])
                    ->orWhereRaw("categories::text ILIKE ?", ['%IN_SHOP_REPAIR%'])
                    ->orWhereHas('vendorProfile', fn ($vp) => $vp->where('provides_fixed_packages', true));
            })
            ->whereRaw('LOWER(TRIM(city)) = ?', [$city]);

        if (!empty($packageIds) && $this->isStrictPackageCapabilityActive()) {
            foreach ($packageIds as $pkgId) {
                $query->whereHas('servicePackages', fn ($q) => $q->where('service_packages.id', (int) $pkgId));
            }
        }

        $candidates = $query->get();

        return $candidates->filter(function (RepairShop $shop) use ($customerLocation, $hasCoords, $maxRadiusKm) {
            if (!$hasCoords) {
                $shop->setAttribute('distance_km', null);
                return true;
            }

            $coords = $this->resolveShopCoordinates($shop);
            if (!$coords) {
                return false;
            }

            $distanceKm = GeolocationService::calculateDistance(
                (float) $customerLocation['lat'],
                (float) $customerLocation['lng'],
                (float) $coords['lat'],
                (float) $coords['lng']
            );

            $shopLimit = ($shop->delivery_radius_km !== null && (float) $shop->delivery_radius_km > 0)
                ? min((float) $shop->delivery_radius_km, $maxRadiusKm)
                : $maxRadiusKm;

            if ($distanceKm > $shopLimit) {
                return false;
            }

            $shop->setAttribute('distance_km', round($distanceKm, 2));
            return true;
        })->values();
    }

    /**
     * Smart Quick-Match Algorithm:
     *   0. Strictly bounded to customer's city & <= MAX_QUICKMATCH_RADIUS_KM (never cross-city or far away).
     *   1. Primary: Nearest proximity band first, then highest rating (and featured tie-break).
     *   2. Fallback: If distance/ratings cannot resolve a match, prefer Featured shops in the same city.
     *   3. Final Local Fallback: Best rated / closest verified same-city shop within range, else null.
     */
    /**
     * @param  int[]  $packageIds
     */
    public function quickMatchWorkshop(array $customerLocation, array $packageIds = []): ?RepairShop
    {
        $eligible = $this->collectLocalEligibleShops($customerLocation, self::MAX_QUICKMATCH_RADIUS_KM, $packageIds);
        if ($eligible->isEmpty()) {
            return null;
        }

        $hasCoords = !empty($customerLocation['has_coordinates'])
            && $customerLocation['lat'] !== null
            && $customerLocation['lng'] !== null;

        // Tier 1: Nearest distance band + highest rating
        if ($hasCoords) {
            $ratedLocal = $eligible->filter(fn (RepairShop $s) => (float) $s->rating > 0 && $s->distance_km !== null);
            $qualityPool = $ratedLocal->filter(fn (RepairShop $s) => (float) $s->rating >= 3.5);
            $tierOnePool = ($qualityPool->isNotEmpty() ? $qualityPool : $ratedLocal)->all();

            if (!empty($tierOnePool)) {
                usort($tierOnePool, function (RepairShop $a, RepairShop $b) {
                    $bandA = (int) floor(round((float) $a->distance_km, 1) / self::PROXIMITY_BAND_KM);
                    $bandB = (int) floor(round((float) $b->distance_km, 1) / self::PROXIMITY_BAND_KM);
                    if ($bandA !== $bandB) {
                        return $bandA <=> $bandB;
                    }

                    $ratingCmp = (float) $b->rating <=> (float) $a->rating;
                    if ($ratingCmp !== 0) {
                        return $ratingCmp;
                    }

                    $featCmp = ((int) $b->is_featured) <=> ((int) $a->is_featured);
                    if ($featCmp !== 0) {
                        return $featCmp;
                    }

                    $reviewCmp = ((int) $b->review_count) <=> ((int) $a->review_count);
                    if ($reviewCmp !== 0) {
                        return $reviewCmp;
                    }

                    return (float) $a->distance_km <=> (float) $b->distance_km;
                });

                return $tierOnePool[0];
            }
        }

        // Tier 2: Featured workshops in the same city / local radius
        $featuredLocal = $eligible->filter(fn (RepairShop $s) => (bool) $s->is_featured)->all();
        if (!empty($featuredLocal)) {
            usort($featuredLocal, function (RepairShop $a, RepairShop $b) use ($hasCoords) {
                if ($hasCoords && $a->distance_km !== null && $b->distance_km !== null) {
                    $bandA = (int) floor(round((float) $a->distance_km, 1) / self::PROXIMITY_BAND_KM);
                    $bandB = (int) floor(round((float) $b->distance_km, 1) / self::PROXIMITY_BAND_KM);
                    if ($bandA !== $bandB) {
                        return $bandA <=> $bandB;
                    }
                }

                $ratingCmp = (float) $b->rating <=> (float) $a->rating;
                if ($ratingCmp !== 0) {
                    return $ratingCmp;
                }

                $reviewCmp = ((int) $b->review_count) <=> ((int) $a->review_count);
                if ($reviewCmp !== 0) {
                    return $reviewCmp;
                }

                $featAtA = $a->featured_at ? $a->featured_at->getTimestamp() : 0;
                $featAtB = $b->featured_at ? $b->featured_at->getTimestamp() : 0;
                if ($featAtA !== $featAtB) {
                    return $featAtB <=> $featAtA;
                }

                if ($hasCoords && $a->distance_km !== null && $b->distance_km !== null) {
                    return (float) $a->distance_km <=> (float) $b->distance_km;
                }

                return $a->id <=> $b->id;
            });

            return $featuredLocal[0];
        }

        // Tier 3: Remaining verified local workshops within same city & radius
        $fallbackPool = $eligible->all();
        usort($fallbackPool, function (RepairShop $a, RepairShop $b) use ($hasCoords) {
            $hasRatingA = (float) $a->rating > 0 ? 1 : 0;
            $hasRatingB = (float) $b->rating > 0 ? 1 : 0;
            if ($hasRatingA !== $hasRatingB) {
                return $hasRatingB <=> $hasRatingA;
            }

            if ($hasCoords && $a->distance_km !== null && $b->distance_km !== null) {
                $bandA = (int) floor(round((float) $a->distance_km, 1) / self::PROXIMITY_BAND_KM);
                $bandB = (int) floor(round((float) $b->distance_km, 1) / self::PROXIMITY_BAND_KM);
                if ($bandA !== $bandB) {
                    return $bandA <=> $bandB;
                }
            }

            $ratingCmp = (float) $b->rating <=> (float) $a->rating;
            if ($ratingCmp !== 0) {
                return $ratingCmp;
            }

            $reviewCmp = ((int) $b->review_count) <=> ((int) $a->review_count);
            if ($reviewCmp !== 0) {
                return $reviewCmp;
            }

            if ($hasCoords && $a->distance_km !== null && $b->distance_km !== null) {
                return (float) $a->distance_km <=> (float) $b->distance_km;
            }

            return $a->id <=> $b->id;
        });

        return $fallbackPool[0] ?? null;
    }

    /**
     * Attach computed Haversine distance onto a resolved workshop if customer coordinates exist.
     */
    private function attachDistanceToShop(?RepairShop $shop, array $customerLocation): ?RepairShop
    {
        if (!$shop) {
            return null;
        }

        $hasCoords = !empty($customerLocation['has_coordinates'])
            && $customerLocation['lat'] !== null
            && $customerLocation['lng'] !== null;

        if (!$hasCoords) {
            $shop->setAttribute('distance_km', null);
            return $shop;
        }

        $coords = $this->resolveShopCoordinates($shop);
        if ($coords) {
            $dist = GeolocationService::calculateDistance(
                (float) $customerLocation['lat'],
                (float) $customerLocation['lng'],
                (float) $coords['lat'],
                (float) $coords['lng']
            );
            $shop->setAttribute('distance_km', round($dist, 2));
        } else {
            $shop->setAttribute('distance_km', null);
        }

        return $shop;
    }

    /**
     * Return bounded local-city workshops sorted by proximity, rating & featured status for dropdown selectors.
     */
    /**
     * Sort local eligible workshops by proximity band, rating, featured priority, exact distance, and name.
     *
     * @param  RepairShop[]  $shops
     * @return RepairShop[]
     */
    private function sortLocalShops(array $shops, bool $hasCoords): array
    {
        usort($shops, function (RepairShop $a, RepairShop $b) use ($hasCoords) {
            $rankA = ((float) $a->rating > 0 || $a->is_featured) ? 1 : 0;
            $rankB = ((float) $b->rating > 0 || $b->is_featured) ? 1 : 0;
            if ($rankA !== $rankB) {
                return $rankB <=> $rankA;
            }

            if ($hasCoords && $a->distance_km !== null && $b->distance_km !== null) {
                $bandA = (int) floor(round((float) $a->distance_km, 1) / self::PROXIMITY_BAND_KM);
                $bandB = (int) floor(round((float) $b->distance_km, 1) / self::PROXIMITY_BAND_KM);
                if ($bandA !== $bandB) {
                    return $bandA <=> $bandB;
                }
            }

            $ratingCmp = (float) $b->rating <=> (float) $a->rating;
            if ($ratingCmp !== 0) {
                return $ratingCmp;
            }

            $featCmp = ((int) $b->is_featured) <=> ((int) $a->is_featured);
            if ($featCmp !== 0) {
                return $featCmp;
            }

            if ($hasCoords && $a->distance_km !== null && $b->distance_km !== null) {
                return (float) $a->distance_km <=> (float) $b->distance_km;
            }

            return strcmp((string) $a->name, (string) $b->name);
        });

        return $shops;
    }

    /**
     * Return bounded local-city workshops sorted by proximity, rating & featured status for dropdown selectors.
     *
     * @param  int[]  $packageIds
     */
    private function getLocalSelectableShops(array $customerLocation, ?RepairShop $activeShop = null, array $packageIds = []): Collection
    {
        $hasCoords = !empty($customerLocation['has_coordinates'])
            && $customerLocation['lat'] !== null
            && $customerLocation['lng'] !== null;

        $shops = $this->sortLocalShops(
            $this->collectLocalEligibleShops($customerLocation, 25.0, $packageIds)->all(),
            $hasCoords
        );

        $collection = collect(array_slice($shops, 0, 25));

        if ($activeShop && $this->shopSupportsPackages($activeShop, $packageIds) && !$collection->contains('id', $activeShop->id)) {
            $collection->prepend($activeShop);
        }

        return $collection;
    }

    /**
     * Resolve target workshop for Direct Order (explicit/locked shop or Smart Quick-Match).
     *
     * @param  int[]  $packageIds
     */
    private function resolveTargetShop(?int $requestedShopId = null, ?Request $request = null, array $packageIds = []): ?RepairShop
    {
        $customerLocation = $this->resolveCustomerLocation($request);

        if ($requestedShopId) {
            $shop = RepairShop::where('is_active', true)->where('is_public', true)->find($requestedShopId);
            if ($shop) {
                if (!empty($packageIds) && !$this->shopSupportsPackages($shop, $packageIds)) {
                    return null;
                }
                return $this->attachDistanceToShop($shop, $customerLocation);
            }
            return null;
        }

        $sessionShopId = session('cart_shop_id');
        if ($sessionShopId) {
            $shop = RepairShop::where('is_active', true)->where('is_public', true)->find($sessionShopId);
            if ($shop) {
                if (session('cart_shop_locked')) {
                    if (!empty($packageIds) && !$this->shopSupportsPackages($shop, $packageIds)) {
                        return null;
                    }
                    return $this->attachDistanceToShop($shop, $customerLocation);
                }

                if (session('cart_shop_manual')) {
                    if (strcasecmp((string) $shop->city, (string) ($customerLocation['city'] ?? 'Dhaka')) === 0) {
                        if (!empty($packageIds) && !$this->shopSupportsPackages($shop, $packageIds)) {
                            return null;
                        }
                        return $this->attachDistanceToShop($shop, $customerLocation);
                    }
                    session()->forget(['cart_shop_manual', 'cart_shop_id']);
                } else {
                    $matched = $this->quickMatchWorkshop($customerLocation, $packageIds);
                    if ($matched) {
                        session()->put('cart_shop_id', $matched->id);
                    } else {
                        session()->forget('cart_shop_id');
                    }
                    return $matched;
                }
            }
        }

        $matched = $this->quickMatchWorkshop($customerLocation, $packageIds);
        if ($matched) {
            session()->put('cart_shop_id', $matched->id);
        }

        return $matched;
    }

    /**
     * Persist session cart into PostgreSQL `carts` & `cart_items` when user & shop exist.
     */
    private function syncDatabaseCart(?User $user, ?RepairShop $shop, array $sessionCart): void
    {
        if (!$user || !$shop) {
            return;
        }

        $dbCart = Cart::firstOrCreate(
            [
                'user_id' => $user->id,
                'shop_id' => $shop->id,
                'status' => 'ACTIVE',
            ]
        );

        $dbCart->items()->delete();

        if (empty($sessionCart)) {
            $dbCart->update(['status' => 'ABANDONED']);
            return;
        }

        foreach ($sessionCart as $key => $item) {
            CartItem::create([
                'cart_id' => $dbCart->id,
                'service_name' => $item['title'],
                'description' => $item['description'] ?? ($item['category'] ?? 'Direct Repair Service'),
                'price' => $item['price'],
                'quantity' => $item['quantity'],
                'metadata' => [
                    'item_key' => (string) $key,
                    'source' => $item['source'] ?? 'PACKAGE',
                    'duration' => $item['duration'] ?? 24,
                ],
            ]);
        }
    }

    /**
     * Display service package catalog with Smart Quick-Match & local shop selector.
     * Route: GET /packages/catalog
     */
    public function index(Request $request)
    {
        $query = ServicePackage::query()->where('is_active', true);

        if ($request->filled('category')) {
            $query->where('device_category', $request->input('category'));
        }

        if ($request->filled('max_price')) {
            $query->where('fixed_price', '<=', (float) $request->input('max_price'));
        }

        $dealsOnly = $request->boolean('deals') || $request->boolean('has_deals');
        $hasPivotDealCols = Schema::hasTable('repair_shop_service_package')
            && Schema::hasColumn('repair_shop_service_package', 'deal_enabled');

        if ($dealsOnly) {
            if ($hasPivotDealCols) {
                $nowFilter = now();
                $query->whereHas('shops', function ($sQ) use ($nowFilter) {
                    $sQ->where('repair_shops.is_active', true)
                        ->where('repair_shops.is_public', true);
                    RepairShop::applyPackageDealPivotCondition($sQ, $nowFilter);
                });
            } else {
                $query->whereRaw('1 = 0');
            }
        }

        $searchRelevanceOrder = MarketplaceSearchEngine::applySearch(
            $query,
            $request->input('q'),
            ['title', 'device_category'],
            ['description', 'CAST(inclusions AS TEXT)']
        );

        if ($request->filled('q') && $request->query('src') !== 'smart') {
            RecentSearchService::record($request, (string) $request->input('q'), 'packages');
        }

        $sort = $request->input('sort', 'popular');
        if ($searchRelevanceOrder !== null && ($sort === 'popular' || !($searchRelevanceOrder['all_matched'] ?? true))) {
            $query->orderByRaw($searchRelevanceOrder['sql'], $searchRelevanceOrder['bindings']);
        }
        switch ($sort) {
            case 'price_low':
                $query->orderBy('fixed_price', 'asc');
                break;
            case 'price_high':
                $query->orderBy('fixed_price', 'desc');
                break;
            case 'popular':
            default:
                $query->orderBy('is_popular', 'desc')
                      ->orderBy('order_count', 'desc');
                break;
        }

        $packages = $query->paginate(12)->withQueryString();

        $categories = ServicePackage::select('device_category')
            ->distinct()
            ->pluck('device_category')
            ->toArray();

        $customerLocation = $this->resolveCustomerLocation($request);
        $hasCoords = !empty($customerLocation['has_coordinates'])
            && $customerLocation['lat'] !== null
            && $customerLocation['lng'] !== null;
        $requiredPackageIds = $this->extractRequiredPackageIds();
        $activeShop = session('cart_shop_id') ? $this->resolveTargetShop(null, $request, $requiredPackageIds) : null;
        $cartCount = count(session()->get('cart', []));

        // Run local shop eligibility & distance sorting once per request instead of twice
        $allSortedLocal = $this->sortLocalShops(
            $this->collectLocalEligibleShops($customerLocation, 25.0)->all(),
            $hasCoords
        );
        $verifiedShops = collect(array_slice($allSortedLocal, 0, 20));
        if ($activeShop && !$verifiedShops->contains('id', $activeShop->id)) {
            $verifiedShops->prepend($activeShop);
        }

        $strictMode = $this->isStrictPackageCapabilityActive();
        $packageShopsMap = [];
        $pivotDealMap = [];
        $pkgIds = $packages->getCollection()->pluck('id')->map(fn ($id) => (int) $id)->all();
        if (!empty($pkgIds)) {
            $selectCols = $hasPivotDealCols
                ? ['repair_shop_id', 'service_package_id', 'deal_enabled', 'deal_price', 'deal_discount_pct', 'deal_starts_at', 'deal_ends_at']
                : ['repair_shop_id', 'service_package_id'];
            $pivotRows = DB::table('repair_shop_service_package')
                ->whereIn('service_package_id', $pkgIds)
                ->get($selectCols);

            $pivotByPkg = [];
            foreach ($pivotRows as $row) {
                $pId = (int) $row->service_package_id;
                $sId = (int) $row->repair_shop_id;
                $pivotByPkg[$pId][$sId] = true;
                $pivotDealMap[$pId][$sId] = $row;
            }

            if ($strictMode) {
                foreach ($pkgIds as $pkgId) {
                    $allowedShopIds = $pivotByPkg[$pkgId] ?? [];
                    $matched = array_values(array_filter(
                        $allSortedLocal,
                        fn (RepairShop $s) => isset($allowedShopIds[(int) $s->id])
                    ));
                    $col = collect(array_slice($matched, 0, 15));
                    if ($activeShop && isset($allowedShopIds[(int) $activeShop->id]) && !$col->contains('id', $activeShop->id)) {
                        $col->prepend($activeShop);
                    }
                    $packageShopsMap[$pkgId] = $col;
                }
            } else {
                foreach ($pkgIds as $pkgId) {
                    $packageShopsMap[$pkgId] = $verifiedShops;
                }
            }
        }

        // Precompute dropdown labels & Sub Total estimates (Service + Default Logistics + Platform Fee) once per unique shop
        $shopOptionLabels = [];
        $formatLabel = static function (RepairShop $vShop): string {
            $locTag = $vShop->display_branch_tag
                ? ' [' . Str::limit($vShop->display_branch_tag, 18) . ']'
                : ' (' . Str::limit($vShop->area ?: $vShop->city, 18) . ')';
            $ratingTag = (float) $vShop->rating > 0 ? '★' . number_format($vShop->rating, 1) : 'Verified';
            $distTag = isset($vShop->distance_km) ? ' • ' . number_format($vShop->distance_km, 1) . ' km' : '';
            return Str::limit($vShop->name, 26) . $locTag . ' • ' . $ratingTag . $distTag;
        };
        foreach ($verifiedShops as $vShop) {
            $shopOptionLabels[(int) $vShop->id] = $formatLabel($vShop);
        }
        foreach ($packageShopsMap as $pkgShopsCol) {
            foreach ($pkgShopsCol as $vShop) {
                $sid = (int) $vShop->id;
                if (!isset($shopOptionLabels[$sid])) {
                    $shopOptionLabels[$sid] = $formatLabel($vShop);
                }
            }
        }

        $nowDeals = now();
        $packageShopPricingMap = [];
        $packageShopOptionLabels = [];
        $isPriceLowSort = ($sort === 'price_low');
        $minPkgSubtotal = PHP_FLOAT_MAX;

        foreach ($packages->getCollection() as $pkg) {
            $pkgId = (int) $pkg->id;
            $pkgShops = $packageShopsMap[$pkgId] ?? $verifiedShops;
            $pkgDefaultLogisticsForShop = static function (?RepairShop $s): float {
                return ($s && !$s->supportsInShopRepair() && $s->supportsCourierPickup())
                    ? (OrderPricingEngine::REPAIR_REGULAR_LEG_FEE * 2)
                    : 0.00;
            };

            $bestDealState = null;
            $bestDealShop = null;
            $activeDealShopCount = 0;

            foreach ($pkgShops as $vShop) {
                $sid = (int) $vShop->id;
                $pivotRow = $pivotDealMap[$pkgId][$sid] ?? null;
                $dealState = ServicePackage::resolvePivotDealState((float) $pkg->fixed_price, $pivotRow, $nowDeals);

                $eff = (float) $dealState['effective_price'];
                $feePct = self::resolveCommissionRatePct($vShop, $customerLocation, [
                    ['item_type' => 'service_package', 'price' => $eff, 'quantity' => 1],
                ]);
                $platformFee = round($eff * ($feePct / 100.0), 2);
                $logistics = $pkgDefaultLogisticsForShop($vShop);
                $subTotal = round($eff + $platformFee + $logistics, 2);

                $packageShopPricingMap[$pkgId][$sid] = [
                    'effective_price' => $eff,
                    'normal_price' => (float) $dealState['normal_price'],
                    'has_deal' => (bool) $dealState['is_deal_active'],
                    'discount_pct' => $dealState['discount_pct'],
                    'window_label' => $dealState['window_label'],
                    'platform_fee' => $platformFee,
                    'logistics' => $logistics,
                    'subtotal' => $subTotal,
                ];

                $baseLabel = $shopOptionLabels[$sid] ?? $formatLabel($vShop);
                $packageShopOptionLabels[$pkgId][$sid] = $dealState['is_deal_active']
                    ? ($baseLabel . ' • Deal ৳' . number_format($eff) . ($dealState['discount_pct'] ? ' (-' . $dealState['discount_pct'] . '%)' : ''))
                    : $baseLabel;

                if ($dealState['is_deal_active']) {
                    $activeDealShopCount++;
                    if ($bestDealState === null || $eff < (float) $bestDealState['effective_price']) {
                        $bestDealState = $dealState;
                        $bestDealShop = $vShop;
                    }
                }
            }

            $pkgDefaultShop = $activeShop ?: (($dealsOnly && $bestDealShop) ? $bestDealShop : ($pkgShops->first() ?? $verifiedShops->first()));
            $defaultPricing = $pkgDefaultShop ? ($packageShopPricingMap[$pkgId][(int) $pkgDefaultShop->id] ?? null) : null;

            if (!$defaultPricing) {
                $fallbackDeal = $bestDealState ?? ServicePackage::resolvePivotDealState((float) $pkg->fixed_price, null, $nowDeals);
                $eff = (float) $fallbackDeal['effective_price'];
                $pkgFeePct = self::resolveCommissionRatePct($pkgDefaultShop, $customerLocation, [
                    ['item_type' => 'service_package', 'price' => $eff, 'quantity' => 1],
                ]);
                $pkgPlatformFee = round($eff * ($pkgFeePct / 100.0), 2);
                $pkgDefaultLogistics = $pkgDefaultLogisticsForShop($pkgDefaultShop);
                $defaultPricing = [
                    'effective_price' => $eff,
                    'normal_price' => (float) $pkg->fixed_price,
                    'has_deal' => (bool) $fallbackDeal['is_deal_active'],
                    'discount_pct' => $fallbackDeal['discount_pct'],
                    'window_label' => $fallbackDeal['window_label'],
                    'platform_fee' => $pkgPlatformFee,
                    'logistics' => $pkgDefaultLogistics,
                    'subtotal' => round($eff + $pkgPlatformFee + $pkgDefaultLogistics, 2),
                ];
            }

            // Aggregate nearest-shop baseline pricing for the package default "Nearest Verified Workshop" option
            $pkg->setAttribute('effective_price', $defaultPricing['effective_price']);
            $pkg->setAttribute('has_active_deal', $defaultPricing['has_deal']);
            $pkg->setAttribute('deal_discount_pct', $defaultPricing['discount_pct']);
            $pkg->setAttribute('deal_window_label', $defaultPricing['window_label']);
            $pkg->setAttribute('best_deal_price', $bestDealState['effective_price'] ?? null);
            $pkg->setAttribute('best_deal_discount_pct', $bestDealState['discount_pct'] ?? null);
            $pkg->setAttribute('best_deal_shop_id', $bestDealShop?->id);
            $pkg->setAttribute('best_deal_shop_name', $bestDealShop ? ($bestDealShop->name . ($bestDealShop->display_branch_tag ? ' [' . $bestDealShop->display_branch_tag . ']' : '')) : null);
            $pkg->setAttribute('active_deal_shop_count', $activeDealShopCount);
            $pkg->setAttribute('estimated_platform_fee', $defaultPricing['platform_fee']);
            $pkg->setAttribute('estimated_logistics', $defaultPricing['logistics']);
            $pkg->setAttribute('estimated_subtotal', $defaultPricing['subtotal']);
            $pkg->setAttribute('default_shop_id', $pkgDefaultShop?->id);

            if ($defaultPricing['subtotal'] < $minPkgSubtotal) {
                $minPkgSubtotal = $defaultPricing['subtotal'];
            }
        }

        if ($isPriceLowSort) {
            $sortedCollection = $packages->getCollection()
                ->sortBy('estimated_subtotal')
                ->values();
            $minPkgSubtotal = $sortedCollection->min('estimated_subtotal') ?? 0.0;
            foreach ($sortedCollection as $pkg) {
                $pkg->setAttribute(
                    'is_best_deal',
                    SparePartListing::isWithinBestDealWindow((float) $pkg->estimated_subtotal, (float) $minPkgSubtotal)
                );
            }
            $packages->setCollection($sortedCollection);
        } elseif ($sort === 'price_high') {
            $sortedCollection = $packages->getCollection()
                ->sortByDesc('estimated_subtotal')
                ->values();
            $packages->setCollection($sortedCollection);
        }

        return view('packages.catalog', compact(
            'packages',
            'categories',
            'verifiedShops',
            'packageShopsMap',
            'shopOptionLabels',
            'packageShopPricingMap',
            'packageShopOptionLabels',
            'cartCount',
            'customerLocation',
            'sort',
            'isPriceLowSort',
            'dealsOnly'
        ));
    }

    /**
     * Check whether the active cart contains Spare Part marketplace items.
     */
    private function cartHasSpareParts(array $cart): bool
    {
        foreach ($cart as $item) {
            if (($item['source'] ?? '') === 'SPARE_PART') {
                return true;
            }
        }
        return false;
    }

    /**
     * Determine allowed fulfillment options (`COURIER_PICKUP`, `IN_SHOP`) and safe default mode
     * for a workshop or spare parts store.
     *
     * @return array{can_courier: bool, can_in_shop: bool, default_mode: string}
     */
    private function resolveShopFulfillmentCapabilities(?RepairShop $shop, bool $isSparePartCart): array
    {
        $cart = $isSparePartCart ? [['source' => 'SPARE_PART', 'include_installation' => false]] : [];
        $caps = OrderPricingEngine::resolveCartCapabilities($cart, $shop);

        return [
            'can_courier' => (bool) $caps['can_courier'],
            'can_in_shop' => (bool) $caps['can_in_shop'],
            'default_mode' => (string) $caps['default_mode'],
        ];
    }

    /**
     * Compute regular/express courier delivery fees (distance-based nationwide for Spare Parts,
     * fixed metro rates for standard workshop services, or ৳0 for In-Shop Walk-In).
     */
    private function resolveCartDeliveryQuote(
        array $cart,
        ?RepairShop $shop,
        array $customerLocation,
        string $deliveryType = 'REGULAR',
        string $fulfillmentMode = 'COURIER_PICKUP'
    ): array {
        $isSparePart = $this->cartHasSpareParts($cart);
        $isInShop = !$isSparePart && strtoupper($fulfillmentMode) === 'IN_SHOP';

        if ($isSparePart && $shop) {
            $quote = SparePartListing::calculateDeliveryQuote($shop, $customerLocation, $deliveryType);
            return array_merge($quote, ['is_spare_part' => true, 'is_in_shop' => false]);
        }

        $reg = (float) self::REGULAR_DELIVERY_FEE;
        $exp = (float) self::EXPRESS_DELIVERY_FEE;
        $courierFee = strtoupper($deliveryType) === 'EXPRESS' ? $exp : $reg;

        return [
            'distance_km' => $shop?->distance_km,
            'distance_formatted' => null,
            'delivery_fee' => $isInShop ? 0.0 : $courierFee,
            'regular_delivery_fee' => $reg,
            'express_delivery_fee' => $exp,
            'eta_minutes' => $isInShop ? 0 : ($shop?->eta_minutes ?? 120),
            'eta_label' => null,
            'zone_label' => $isInShop ? 'In-Shop Walk-In' : 'Doorstep Courier',
            'is_same_city' => true,
            'is_spare_part' => false,
            'is_in_shop' => $isInShop,
        ];
    }

    /**
     * Prevent non-customer roles and banned users from ordering repair services.
     * Vendors ARE permitted to purchase Spare Parts from OTHER vendors (`$allowVendorSpareParts = true`),
     * while remaining blocked from ordering repair services or buying from their own shop.
     */
    private function guardCustomerOrdering(Request $request, bool $allowVendorSpareParts = false)
    {
        $user = $request->user();
        if (!$user) {
            return null;
        }

        if ($user->role === 'vendor' && $allowVendorSpareParts) {
            if ($user->isBanned()) {
                $msg = 'Account Restricted: Your account is restricted from placing new orders.';
                return $request->expectsJson()
                    ? response()->json(['success' => false, 'message' => $msg], 403)
                    : redirect('/vendor/dashboard')->with('error', $msg);
            }
            return null;
        }

        if ($user->role !== 'customer') {
            $vendorMsg = $user->role === 'vendor'
                ? 'Vendor accounts can purchase spare parts from other workshops, but cannot book customer repair services.'
                : 'Only customer accounts can order repair services.';

            if ($request->expectsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => $vendorMsg,
                ], 403);
            }

            return match ($user->role) {
                'admin' => redirect('/admin')->with('warning', 'Only customer accounts can place service orders.'),
                'vendor' => redirect('/vendor/dashboard')->with('warning', $vendorMsg),
                'delivery_agent', 'delivery' => redirect('/delivery')->with('warning', 'Only customer accounts can place service orders.'),
                default => redirect('/'),
            };
        }

        if ($user->isBanned()) {
            $msg = 'Account Restricted: Your account is restricted from placing new service orders. You may continue to view your ongoing and past orders.';
            if ($request->expectsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => $msg,
                ], 403);
            }

            return redirect('/requests')->with('error', $msg);
        }

        return null;
    }

    /**
     * Add a Spare Part (`spare_part_id`), Fixed Package (`package_id`), or Shop Service (`service_name` + `shop_id`) to Cart.
     * Route: POST /cart/add
     */
    public function addToCart(Request $request)
    {
        $isSparePartAdd = $request->filled('spare_part_id');
        if ($resp = $this->guardCustomerOrdering($request, $isSparePartAdd)) {
            return $resp;
        }

        if ($isSparePartAdd) {
            return $this->addSparePartToCart($request);
        }

        $validated = $request->validate([
            'package_id' => 'nullable|exists:service_packages,id',
            'shop_id' => 'nullable|exists:repair_shops,id',
            'service_name' => 'required_without:package_id|nullable|string|max:255',
            'description' => 'nullable|string|max:500',
            'price' => 'required_without:package_id|nullable|numeric|min:0',
            'quantity' => 'nullable|integer|min:1|max:10',
            'customer_lat' => 'nullable|numeric|between:-90,90',
            'customer_lng' => 'nullable|numeric|between:-180,180',
            'customer_city' => 'nullable|string|max:100',
            'customer_area' => 'nullable|string|max:120',
        ]);

        $quantity = (int) ($validated['quantity'] ?? 1);
        $explicitShopId = isset($validated['shop_id']) ? (int) $validated['shop_id'] : null;
        $addingPackageId = !empty($validated['package_id']) ? (int) $validated['package_id'] : null;
        $cart = session()->get('cart', []);

        if ($addingPackageId && $explicitShopId) {
            $requestedShop = RepairShop::where('is_active', true)->where('is_public', true)->find($explicitShopId);
            if ($requestedShop && $requestedShop->isPureSparePartsWholesaler()) {
                $msg = "{$requestedShop->name} operates exclusively as a Spare Parts Store and does not accept repair bookings.";
                if (!$request->expectsJson()) {
                    return back()->withErrors(['cart' => $msg]);
                }
                return response()->json(['success' => false, 'message' => $msg], 422);
            }
        }

        $strictCapability = $this->isStrictPackageCapabilityActive();
        if ($addingPackageId && $strictCapability) {
            if ($explicitShopId) {
                $requestedShop = RepairShop::where('is_active', true)->where('is_public', true)->find($explicitShopId);
                if (!$requestedShop || !$this->shopSupportsPackages($requestedShop, [$addingPackageId])) {
                    $msg = 'This workshop does not offer the selected fixed-price package.';
                    if (!$request->expectsJson()) {
                        return back()->withErrors(['cart' => $msg]);
                    }
                    return response()->json(['success' => false, 'message' => $msg], 422);
                }
            } elseif (empty($cart)) {
                session()->forget(['cart_shop_manual', 'cart_shop_id']);
            }
        }

        $requiredPackageIds = $addingPackageId
            ? array_values(array_unique(array_merge($this->extractRequiredPackageIds($cart), [$addingPackageId])))
            : $this->extractRequiredPackageIds($cart);

        $shop = $this->resolveTargetShop($explicitShopId, $request, $requiredPackageIds);
        if ($addingPackageId && $strictCapability && !$shop) {
            $msg = !empty($cart)
                ? 'Your currently selected workshop does not support all fixed-price packages in your cart together. Complete or clear your existing cart first.'
                : 'No verified workshop in your pickup area currently provides this fixed-price package.';
            if (!$request->expectsJson()) {
                return back()->withErrors(['cart' => $msg]);
            }
            return response()->json(['success' => false, 'message' => $msg], 422);
        }

        // Server-side price authority: only vendor-published fixed-price services can be
        // added, and always at the price the workshop set (never the client-supplied price).
        $publishedService = null;
        if (empty($validated['package_id'])) {
            $publishedService = $shop
                ? ShopService::where('shop_id', $shop->id)
                    ->where('is_active', true)
                    ->whereNotNull('base_price')
                    ->where('base_price', '>', 0)
                    ->whereRaw('LOWER(name) = ?', [mb_strtolower(trim((string) $validated['service_name']))])
                    ->first()
                : null;

            if (!$publishedService) {
                $msg = 'This service is not offered at a fixed price by this workshop. Please request a custom quote instead.';
                if (!$request->expectsJson()) {
                    return back()->withErrors(['cart' => $msg]);
                }
                return response()->json(['success' => false, 'message' => $msg], 422);
            }
        }

        // If user explicitly added from a different shop profile, scope cart to that shop
        if ($explicitShopId && session('cart_shop_id') && (int) session('cart_shop_id') !== $explicitShopId && empty($validated['package_id'])) {
            $cart = [];
        }

        if ($shop) {
            session()->put('cart_shop_id', $shop->id);
            $isShopService = !empty($validated['service_name']) && empty($validated['package_id']);
            session()->put('cart_shop_locked', $isShopService);
            if ($explicitShopId !== null) {
                session()->put('cart_shop_manual', true);
            } elseif (!session()->has('cart_shop_manual')) {
                session()->put('cart_shop_manual', false);
            }
        } else {
            session()->forget(['cart_shop_id', 'cart_shop_locked', 'cart_shop_manual']);
        }

        if (!empty($validated['package_id'])) {
            $package = ServicePackage::findOrFail($validated['package_id']);
            $deal = $package->dealStateForShop($shop);
            $itemKey = $package->id;

            if (isset($cart[$itemKey])) {
                $cart[$itemKey]['quantity'] = min(10, $cart[$itemKey]['quantity'] + $quantity);
                $cart[$itemKey]['price'] = (float) $deal['effective_price'];
                $cart[$itemKey]['normal_unit_price'] = (float) $deal['normal_price'];
                $cart[$itemKey]['has_active_offer'] = (bool) $deal['is_deal_active'];
                $cart[$itemKey]['offer_discount_pct'] = $deal['discount_pct'];
                $cart[$itemKey]['deal_window_label'] = $deal['window_label'];
            } else {
                $cart[$itemKey] = [
                    'id' => $package->id,
                    'title' => $package->title,
                    'description' => $package->description ?? implode(', ', array_slice($package->inclusions ?? [], 0, 2)),
                    'price' => (float) $deal['effective_price'],
                    'normal_unit_price' => (float) $deal['normal_price'],
                    'has_active_offer' => (bool) $deal['is_deal_active'],
                    'offer_discount_pct' => $deal['discount_pct'],
                    'deal_window_label' => $deal['window_label'],
                    'category' => $package->device_category,
                    'duration' => $package->estimated_turnaround_hours,
                    'warranty_months' => $package->warranty_months,
                    'quantity' => $quantity,
                    'source' => 'QUICKMATCH_PACKAGE',
                ];
            }
        } else {
            $serviceTitle = $publishedService->name;
            $svcEffPrice = $publishedService->effectivePrice();
            $svcNormPrice = $publishedService->resolvedNormalPrice();
            $svcDealActive = $publishedService->isDealActive();
            $svcDealPct = $publishedService->effectiveDiscountPct();
            $svcDealWindow = $publishedService->dealWindowLabel();
            $itemKey = 'svc_' . md5(($shop?->id ?? 0) . '_' . strtolower($serviceTitle));

            if (isset($cart[$itemKey])) {
                $cart[$itemKey]['quantity'] = min(10, $cart[$itemKey]['quantity'] + $quantity);
                $cart[$itemKey]['shop_service_id'] = (int) $publishedService->id;
                $cart[$itemKey]['price'] = $svcEffPrice;
                $cart[$itemKey]['normal_unit_price'] = $svcNormPrice;
                $cart[$itemKey]['has_active_offer'] = $svcDealActive;
                $cart[$itemKey]['offer_discount_pct'] = $svcDealPct;
                $cart[$itemKey]['deal_window_label'] = $svcDealWindow;
            } else {
                $cart[$itemKey] = [
                    'id' => $itemKey,
                    'shop_service_id' => (int) $publishedService->id,
                    'title' => $serviceTitle,
                    'description' => $publishedService->short_description ?: ($publishedService->description ?: 'Fixed-price workshop service'),
                    'price' => $svcEffPrice,
                    'normal_unit_price' => $svcNormPrice,
                    'has_active_offer' => $svcDealActive,
                    'offer_discount_pct' => $svcDealPct,
                    'deal_window_label' => $svcDealWindow,
                    'category' => 'Shop Direct Service',
                    'duration' => $shop ? max(2, (int) round(($shop->eta_minutes ?: 120) / 60)) : 4,
                    'warranty_months' => 3,
                    'quantity' => $quantity,
                    'source' => 'SHOP_SERVICE',
                ];
            }
        }

        $cart = $this->refreshServiceCartItemPrices($cart, $shop);
        session()->put('cart', $cart);
        $this->syncDatabaseCart($request->user(), $shop, $cart);

        $message = $shop
            ? "Service added to cart — {$shop->name}"
            : 'Service added to cart';

        if (!$request->expectsJson()) {
            if ($request->boolean('buy_now')) {
                return redirect()->route('cart.checkout')->with('success', $message);
            }
            return redirect()->route('cart.view')->with('success', $message);
        }

        return response()->json([
            'success' => true,
            'message' => $message,
            'cart_count' => count($cart),
            'shop_id' => $shop?->id,
            'shop_name' => $shop?->name,
        ]);
    }

    /**
     * Add a Spare Part Marketplace item (with optional Spec Option, Sale Offer & Wholesale Discount) to Cart.
     */
    private function addSparePartToCart(Request $request)
    {
        $validated = $request->validate([
            'spare_part_id' => 'required|integer|exists:spare_part_listings,id',
            'spec_code' => 'nullable|string|max:100',
            'quantity' => 'nullable|integer|min:1|max:10000',
            'include_installation' => 'nullable|boolean',
            'buy_now' => 'nullable|boolean',
            'customer_lat' => 'nullable|numeric|between:-90,90',
            'customer_lng' => 'nullable|numeric|between:-180,180',
            'customer_city' => 'nullable|string|max:100',
            'customer_area' => 'nullable|string|max:120',
        ]);

        /** @var SparePartListing $listing */
        $listing = SparePartListing::with(['shop.vendorProfile', 'vendorProfile', 'warrantyCoverage'])
            ->where('is_active', true)
            ->findOrFail((int) $validated['spare_part_id']);

        $shop = $listing->shop;
        if (!$shop || !$shop->is_active) {
            $msg = 'This seller workshop is currently unavailable.';
            return $request->expectsJson()
                ? response()->json(['success' => false, 'message' => $msg], 422)
                : back()->withErrors(['cart' => $msg]);
        }

        // Prevent a vendor from purchasing spare parts from their OWN workshop/branch
        $buyer = $request->user();
        if ($buyer && $buyer->role === 'vendor') {
            $ownedProfileId = VendorProfile::where('user_id', $buyer->id)->value('id');
            if (
                ($ownedProfileId && (int) $shop->vendor_profile_id === (int) $ownedProfileId)
                || ($shop->vendorProfile && (int) $shop->vendorProfile->user_id === (int) $buyer->id)
            ) {
                $msg = 'You cannot order spare parts from your own workshop listing. Please select another competing seller.';
                return $request->expectsJson()
                    ? response()->json(['success' => false, 'message' => $msg], 422)
                    : back()->with('error', $msg);
            }
        }

        // Enforce required specification selection when `has_specs` is true (Etel / LaptopWorld UX)
        $selectedSpec = null;
        $specCode = trim((string) ($validated['spec_code'] ?? ''));
        if ($listing->has_specs) {
            $selectedSpec = $listing->resolveSpecOption($specCode);
            if (!$selectedSpec) {
                $label = $listing->spec_label ?: 'Quality';
                $msg = "Please choose a {$label} option before ordering.";
                return $request->expectsJson()
                    ? response()->json(['success' => false, 'message' => $msg, 'errors' => ['spec_code' => [$msg]]], 422)
                    : back()->withErrors(['spec_code' => $msg])->withInput();
            }
        }

        $availStock = $listing->availableStock($selectedSpec['code'] ?? null);
        $requestedQty = max(1, (int) ($validated['quantity'] ?? 1));
        if ($availStock <= 0) {
            $msg = "'{$listing->title}' is currently out of stock.";
            return $request->expectsJson()
                ? response()->json(['success' => false, 'message' => $msg, 'errors' => ['stock' => [$msg]]], 422)
                : back()->with('error', $msg)->withErrors(['stock' => $msg]);
        }

        $cart = session()->get('cart', []);

        // Scope cart to this spare-part seller shop (clear if switching sellers or switching from repair services)
        if (
            (session('cart_shop_id') && (int) session('cart_shop_id') !== (int) $shop->id)
            || (!empty($cart) && !$this->cartHasSpareParts($cart))
        ) {
            $cart = [];
        }

        session()->put('cart_shop_id', $shop->id);
        session()->put('cart_shop_locked', true);
        session()->put('cart_shop_manual', true);

        $maxStock = $availStock;
        $itemKey = 'sp_' . $listing->id . ($selectedSpec ? ('_' . $selectedSpec['code']) : '');
        $existingQty = isset($cart[$itemKey]) && !$request->boolean('buy_now')
            ? (int) $cart[$itemKey]['quantity']
            : 0;
        $finalQty = $existingQty + $requestedQty;
        if ($finalQty > $availStock) {
            $msg = "Only {$availStock} unit(s) of '{$listing->title}' currently remain in stock.";
            return $request->expectsJson()
                ? response()->json(['success' => false, 'message' => $msg, 'errors' => ['quantity' => [$msg]]], 422)
                : back()->with('error', $msg)->withErrors(['quantity' => $msg])->withInput();
        }

        $wantInstallation = $request->boolean('include_installation');
        $isVendorBuyer = ($request->user()?->role === 'vendor');
        $listing->setRelation('shop', $shop);
        $installPricing = $isVendorBuyer
            ? ['eligible' => false, 'mode' => 'NONE', 'fee_per_unit' => null, 'source' => null]
            : $listing->resolveInstallationPricing($shop);
        $supportsInstall = (bool) ($installPricing['eligible'] ?? false);
        $maxInstallQty = $listing->maxInstallationQuantity();

        if ($wantInstallation && !$supportsInstall) {
            $msg = $isVendorBuyer
                ? 'Workshop installation is available for retail customer orders only.'
                : 'Workshop installation is not available for this item.';
            return $request->expectsJson()
                ? response()->json(['success' => false, 'message' => $msg, 'errors' => ['include_installation' => [$msg]]], 422)
                : back()->withErrors(['include_installation' => $msg])->withInput();
        }

        if ($wantInstallation && $finalQty > $maxInstallQty) {
            $msg = "Certified workshop installation is capped at {$maxInstallQty} retail units per order. Please uncheck installation for bulk/wholesale quantities ({$finalQty} units).";
            return $request->expectsJson()
                ? response()->json(['success' => false, 'message' => $msg, 'errors' => ['include_installation' => [$msg]]], 422)
                : back()->withErrors(['include_installation' => $msg])->withInput();
        }

        $includeInstallation = $wantInstallation && $supportsInstall && $finalQty <= $maxInstallQty;
        $breakdown = $listing->calculatePricingBreakdown($finalQty, $selectedSpec['code'] ?? null);
        $specSuffix = $selectedSpec ? (' (' . ($listing->spec_label ?: 'Spec') . ': ' . $selectedSpec['name'] . ')') : '';
        $baseTitle = $listing->title . $specSuffix;

        $descParts = [
            $listing->part_category,
            'Seller: ' . $shop->name . ($shop->display_branch_tag ? " [{$shop->display_branch_tag}]" : ''),
        ];
        if ($breakdown['has_active_offer']) {
            $descParts[] = 'Sale Offer (Normal ৳' . number_format($breakdown['normal_unit_price'], 0) . ')';
        }
        if ($breakdown['is_wholesale_applied']) {
            $descParts[] = 'Wholesale ' . rtrim(rtrim(number_format($breakdown['wholesale_discount_pct'], 2), '0'), '.') . '% off applied';
        }

        $cart[$itemKey] = $this->hydrateSparePartCartInstallationMeta([
            'id' => $itemKey,
            'spare_part_id' => $listing->id,
            'slug' => $listing->slug,
            'base_title' => $baseTitle,
            'title' => $baseTitle,
            'description' => implode(' • ', $descParts),
            'part_unit_price' => (float) $breakdown['effective_unit_price'],
            'include_installation' => $includeInstallation,
            'installation_fee_per_unit' => 0.0,
            'price' => (float) $breakdown['effective_unit_price'],
            'normal_unit_price' => (float) $breakdown['normal_unit_price'],
            'raw_unit_price' => (float) $breakdown['raw_unit_price'],
            'has_active_offer' => (bool) $breakdown['has_active_offer'],
            'wholesale_enabled' => (bool) $listing->wholesale_enabled,
            'wholesale_min_qty' => (int) ($listing->wholesale_min_qty ?: 100),
            'wholesale_discount_pct' => (float) $breakdown['wholesale_discount_pct'],
            'wholesale_savings' => (float) $breakdown['wholesale_savings'],
            'spec_code' => $selectedSpec['code'] ?? null,
            'spec_name' => $selectedSpec['name'] ?? null,
            'brand' => trim((string) ($listing->brand ?? '')) ?: null,
            'image_url' => $listing->image_url,
            'part_category' => $listing->part_category,
            'category' => 'Spare Parts • ' . $listing->part_category,
            'duration' => max(1, (int) ($listing->handling_hours ?: 1)),
            'has_warranty' => (bool) ($listing->warrantyCoverage !== null || (int) $listing->warranty_days > 0),
            'warranty_days' => (int) ($listing->warrantyCoverage?->duration_days ?? $listing->warranty_days ?? 0),
            'warranty_coverage_type' => $listing->warrantyCoverage?->coverage_type ?? \App\Models\SparePartWarranty::COVERAGE_FULL_PROTECTION,
            'warranty_terms' => $listing->warrantyCoverage?->terms,
            'warranty_months' => max(0, (int) round((($listing->warrantyCoverage?->duration_days ?? $listing->warranty_days ?? 0)) / 30)),
            'max_stock' => $maxStock,
            'quantity' => $finalQty,
            'source' => 'SPARE_PART',
        ], $listing, $request->user());
        $displayTitle = $cart[$itemKey]['title'];

        session()->put('cart', $cart);
        $this->syncDatabaseCart($request->user(), $shop, $cart);

        $wholesaleNote = $breakdown['is_wholesale_applied']
            ? ' (Wholesale ' . rtrim(rtrim(number_format($breakdown['wholesale_discount_pct'], 2), '0'), '.') . '% discount applied!)'
            : '';
        $message = "Added {$finalQty} × {$displayTitle} from {$shop->name}{$wholesaleNote}";

        if (!$request->expectsJson()) {
            if ($request->boolean('buy_now')) {
                return redirect()->route('cart.checkout')->with('success', $message);
            }
            return redirect()->route('cart.view')->with('success', $message);
        }

        return response()->json([
            'success' => true,
            'message' => $message,
            'cart_count' => count($cart),
            'shop_id' => $shop->id,
            'shop_name' => $shop->name,
            'item' => $cart[$itemKey],
        ]);
    }

    /**
     * Switch target shop for Direct-Order Cart (enforces same-city boundary when customer city is set).
     * Route: POST /cart/shop
     */
    public function selectCartShop(Request $request)
    {
        if ($resp = $this->guardCustomerOrdering($request)) {
            return $resp;
        }

        $validated = $request->validate([
            'shop_id' => 'required|exists:repair_shops,id',
        ]);

        $shop = RepairShop::where('is_active', true)
            ->where('is_public', true)
            ->findOrFail($validated['shop_id']);

        $customerLocation = $this->resolveCustomerLocation($request);
        $customerCity = $customerLocation['city'] ?? null;

        if (!empty($customerCity) && !empty($shop->city) && strcasecmp((string) $shop->city, (string) $customerCity) !== 0) {
            return redirect()->route('cart.view')
                ->with('warning', "Please select a workshop within {$customerCity} for doorstep pickup, or update your pickup location first.");
        }

        $cart = session()->get('cart', []);
        $requiredPackageIds = $this->extractRequiredPackageIds($cart);
        if (!empty($requiredPackageIds) && $this->isStrictPackageCapabilityActive() && !$this->shopSupportsPackages($shop, $requiredPackageIds)) {
            return redirect()->route('cart.view')
                ->with('warning', "{$shop->name} does not offer all fixed-price packages currently in your cart.");
        }

        $cart = $this->refreshServiceCartItemPrices($cart, $shop);
        session()->put('cart', $cart);
        session()->put('cart_shop_id', $shop->id);
        session()->put('cart_shop_manual', true);
        $this->syncDatabaseCart($request->user(), $shop, $cart);

        $locationTag = $shop->display_branch_tag
            ? " [{$shop->display_branch_tag}]"
            : ($shop->area ? " ({$shop->area})" : '');

        return redirect()->route('cart.view')->with('success', "Workshop updated to {$shop->name}{$locationTag}.");
    }

    /**
     * Normalize & hydrate workshop installation metadata and price fields for a spare-part cart item.
     */
    private function hydrateSparePartCartInstallationMeta(array $item, ?SparePartListing $listing, ?User $buyer = null): array
    {
        $qty = max(1, (int) ($item['quantity'] ?? 1));
        $partUnitPrice = round(max(0.0, (float) ($item['part_unit_price'] ?? $item['price'] ?? 0)), 2);
        $baseTitle = trim((string) ($item['base_title'] ?? preg_replace('/\s*\+\s*Workshop Installation$/i', '', (string) ($item['title'] ?? 'Spare Part'))));
        if ($baseTitle === '') {
            $baseTitle = trim((string) ($item['title'] ?? 'Spare Part'));
        }
        $item['base_title'] = $baseTitle;
        $item['part_unit_price'] = $partUnitPrice;

        $isVendorBuyer = $buyer && $buyer->role === 'vendor';
        if ($isVendorBuyer || !$listing) {
            $item['supports_installation'] = false;
            $item['max_install_qty'] = SparePartListing::MAX_INSTALLATION_QTY;
            $item['installation_pricing_mode'] = 'NONE';
            $item['installation_mode'] = 'NONE';
            $item['vendor_preset_install_fee'] = null;
            $item['include_installation'] = false;
            $item['installation_fee_per_unit'] = 0.0;
            $item['installation_quote_status'] = null;
            $item['quoted_installation_fee_per_unit'] = null;
            $item['price'] = $partUnitPrice;
            $item['title'] = $baseTitle;
            return $item;
        }

        $listing->loadMissing(['shop.vendorProfile', 'shop.servicePackages', 'shop.services']);
        $pricing = $listing->resolveInstallationPricing($listing->shop);
        $maxQty = $listing->maxInstallationQuantity();

        $item['supports_installation'] = (bool) $pricing['eligible'];
        $item['max_install_qty'] = $maxQty;
        $item['installation_pricing_mode'] = $pricing['mode'];
        $item['vendor_preset_install_fee'] = $pricing['fee_per_unit'];

        $qtyEligible = $pricing['eligible'] && $qty <= $maxQty;
        $wantsInstall = $qtyEligible && !empty($item['include_installation']);

        if (!$wantsInstall) {
            $item['include_installation'] = false;
            $item['installation_mode'] = 'NONE';
            $item['installation_fee_per_unit'] = 0.0;
            $item['installation_quote_status'] = null;
            $item['quoted_installation_fee_per_unit'] = null;
            $item['price'] = $partUnitPrice;
            $item['title'] = $baseTitle;
            return $item;
        }

        $item['include_installation'] = true;
        if ($pricing['mode'] === 'FIXED' && ($pricing['fee_per_unit'] ?? 0) > 0) {
            $fee = round((float) $pricing['fee_per_unit'], 2);
            $item['installation_mode'] = 'FIXED';
            $item['installation_fee_per_unit'] = $fee;
            $item['installation_quote_status'] = 'FIXED';
            $item['quoted_installation_fee_per_unit'] = null;
            $item['price'] = round($partUnitPrice + $fee, 2);
        } else {
            $item['installation_mode'] = 'QUOTE_REQUIRED';
            $item['installation_fee_per_unit'] = 0.0;
            $item['installation_quote_status'] = 'REQUESTED';
            $item['quoted_installation_fee_per_unit'] = null;
            $item['price'] = $partUnitPrice;
        }
        $item['title'] = $baseTitle . ' + Workshop Installation';

        return $item;
    }

    /**
     * Refresh spare-part cart installation rates & eligibility against latest shop/listing data.
     */
    private function refreshSparePartCartItems(array $cart, ?User $buyer = null): array
    {
        if (empty($cart)) {
            return $cart;
        }

        foreach ($cart as $key => $item) {
            if (($item['source'] ?? '') !== 'SPARE_PART' || empty($item['spare_part_id'])) {
                continue;
            }
            $listing = SparePartListing::with(['shop.vendorProfile', 'shop.servicePackages', 'shop.services'])
                ->find((int) $item['spare_part_id']);
            if ($listing) {
                $b = $listing->calculatePricingBreakdown((int) ($item['quantity'] ?? 1), $item['spec_code'] ?? null);
                $item['part_unit_price'] = (float) $b['effective_unit_price'];
                $item['normal_unit_price'] = (float) $b['normal_unit_price'];
                $item['raw_unit_price'] = (float) $b['raw_unit_price'];
                $item['has_active_offer'] = (bool) $b['has_active_offer'];
                $item['wholesale_discount_pct'] = (float) $b['wholesale_discount_pct'];
                $item['wholesale_savings'] = (float) $b['wholesale_savings'];
            }
            $cart[$key] = $this->hydrateSparePartCartInstallationMeta($item, $listing, $buyer);
        }

        return $cart;
    }

    /**
     * Refresh active deal pricing on fixed packages and workshop services in cart.
     */
    private function refreshServiceCartItemPrices(array $cart, ?RepairShop $shop): array
    {
        if (empty($cart)) {
            return $cart;
        }

        $now = now();
        foreach ($cart as $key => &$item) {
            $source = (string) ($item['source'] ?? '');
            if ($source === 'QUICKMATCH_PACKAGE' && !empty($item['id'])) {
                $pkg = ServicePackage::find((int) $item['id']);
                if ($pkg) {
                    $deal = $pkg->dealStateForShop($shop, $now);
                    $item['price'] = (float) $deal['effective_price'];
                    $item['normal_unit_price'] = (float) $deal['normal_price'];
                    $item['has_active_offer'] = (bool) $deal['is_deal_active'];
                    $item['offer_discount_pct'] = $deal['discount_pct'];
                    $item['deal_window_label'] = $deal['window_label'];
                }
            } elseif ($source === 'SHOP_SERVICE' && $shop) {
                $svc = !empty($item['shop_service_id'])
                    ? ShopService::where('shop_id', $shop->id)->where('id', (int) $item['shop_service_id'])->where('is_active', true)->first()
                    : null;
                if (!$svc && !empty($item['title'])) {
                    $svc = ShopService::where('shop_id', $shop->id)
                        ->where('is_active', true)
                        ->whereRaw('LOWER(name) = ?', [mb_strtolower(trim((string) $item['title']))])
                        ->first();
                }
                if ($svc) {
                    $item['shop_service_id'] = (int) $svc->id;
                    $item['price'] = $svc->effectivePrice($now);
                    $item['normal_unit_price'] = $svc->resolvedNormalPrice();
                    $item['has_active_offer'] = $svc->isDealActive($now);
                    $item['offer_discount_pct'] = $svc->effectiveDiscountPct($now);
                    $item['deal_window_label'] = $svc->dealWindowLabel($now);
                }
            }
        }
        unset($item);

        return $cart;
    }

    /**
     * View single-page Direct-Order Cart Wizard.
     * Route: GET /cart
     */
    public function viewCart(Request $request)
    {
        $cart = session()->get('cart', []);
        $isSparePartCart = $this->cartHasSpareParts($cart);
        // Allow vendors into /cart when ordering spare parts or viewing an empty spare-parts cart
        if ($resp = $this->guardCustomerOrdering($request, $isSparePartCart || empty($cart))) {
            return $resp;
        }

        $customerLocation = $this->resolveCustomerLocation($request);
        $requiredPackageIds = $this->extractRequiredPackageIds($cart);
        $activeShop = !empty($cart) ? $this->resolveTargetShop(null, $request, $requiredPackageIds) : null;

        if (!empty($cart) && !$isSparePartCart) {
            $cart = $this->refreshServiceCartItemPrices($cart, $activeShop);
            session()->put('cart', $cart);
        } elseif (!empty($cart) && $isSparePartCart) {
            $cart = $this->refreshSparePartCartItems($cart, $request->user());
            session()->put('cart', $cart);
        }

        $total = array_reduce($cart, function ($sum, $item) {
            return $sum + ((float) $item['price'] * (int) $item['quantity']);
        }, 0);
        $shopLocked = (bool) session('cart_shop_locked', false);
        $shopManuallySelected = (bool) session('cart_shop_manual', false);
        $verifiedShops = $this->getLocalSelectableShops($customerLocation, $activeShop, $requiredPackageIds);

        $caps = OrderPricingEngine::resolveCartCapabilities($cart, $activeShop);
        $isRepairCart = $caps['is_repair_service'];
        $hasInstallationInCart = $caps['has_installation'];
        $canCourierPickup = $caps['can_courier'];
        $canInShopRepair = $caps['can_in_shop'];
        $canInShopStorePickup = $caps['can_in_shop_store_pickup'];
        $defaultPickupMethod = $caps['default_pickup_method'];
        $defaultReturnMethod = $caps['default_return_method'];
        $defaultFulfillmentMode = $caps['default_mode'];

        $engineCart = OrderPricingEngine::calculateCartBreakdown(
            $cart,
            $activeShop,
            $customerLocation,
            ['delivery_type' => 'REGULAR'],
            session('cart_voucher_code'),
            $request->user(),
            null,
            false,
            false
        );

        $partsOnlySubtotal = (float) ($engineCart['parts_only_subtotal'] ?? $total);
        $installationSubtotal = (float) ($engineCart['installation_subtotal'] ?? 0.0);
        $hasPendingInstallationQuote = (bool) ($engineCart['has_pending_installation_quote'] ?? false);
        $isVendorBuyer = ($request->user()?->role === 'vendor');

        $commissionRatePct = (float) $engineCart['platform_fee_rate_pct'];
        $serviceCharge = (float) $engineCart['platform_fee'];
        $deliveryQuote = $engineCart['logistics'];
        $regularDeliveryFee = (float) $deliveryQuote['regular_delivery_fee'];
        $expressDeliveryFee = (float) $deliveryQuote['express_delivery_fee'];
        $regularLegFee = (float) ($deliveryQuote['regular_leg_fee'] ?? OrderPricingEngine::REPAIR_REGULAR_LEG_FEE);
        $expressLegFee = (float) ($deliveryQuote['express_leg_fee'] ?? OrderPricingEngine::REPAIR_EXPRESS_LEG_FEE);
        $regularReturnFee = (float) ($deliveryQuote['regular_return_fee'] ?? $regularDeliveryFee);
        $expressReturnFee = (float) ($deliveryQuote['express_return_fee'] ?? $expressDeliveryFee);
        $orderSubtotal = (float) $engineCart['subtotal_amount'];

        $voucherSvc = app(\App\Services\VoucherService::class);
        $voucherEval = $engineCart['voucher_eval'];
        $appliedVoucher = $voucherEval['valid'] ? $voucherEval['code'] : null;
        $discountAmount = $voucherEval['valid'] ? (float) $voucherEval['discount'] : 0.0;
        $voucherLabel = $voucherEval['valid'] ? $voucherEval['label'] : null;
        $appliedVoucherMeta = $voucherEval['valid'] ? [
            'code' => $voucherEval['code'],
            'label' => $voucherEval['label'],
            'discount' => $voucherEval['discount'],
            'discount_type' => $voucherEval['discount_type'],
            'discount_value' => $voucherEval['discount_value'],
            'max_discount_amount' => $voucherEval['max_discount_amount'],
            'min_order_amount' => $voucherEval['min_order_amount'],
            'required_payment_method' => $voucherEval['required_payment_method'],
        ] : null;
        $availableCheckoutVouchers = $voucherSvc->buildCheckoutVoucherCatalog(
            $activeShop,
            $request->user(),
            (float) $total,
            (float) $deliveryQuote['logistics_total'],
            (bool) $engineCart['needs_courier']
        );
        $firstShopPromoEligible = MarketplacePricingService::isEligibleForFirstShopOrderPromo($request->user(), $activeShop);

        return view('packages.cart', compact(
            'cart',
            'total',
            'serviceCharge',
            'commissionRatePct',
            'orderSubtotal',
            'activeShop',
            'shopLocked',
            'shopManuallySelected',
            'verifiedShops',
            'customerLocation',
            'appliedVoucher',
            'appliedVoucherMeta',
            'availableCheckoutVouchers',
            'discountAmount',
            'voucherLabel',
            'firstShopPromoEligible',
            'isSparePartCart',
            'isRepairCart',
            'hasInstallationInCart',
            'partsOnlySubtotal',
            'installationSubtotal',
            'hasPendingInstallationQuote',
            'isVendorBuyer',
            'deliveryQuote',
            'regularDeliveryFee',
            'expressDeliveryFee',
            'regularLegFee',
            'expressLegFee',
            'regularReturnFee',
            'expressReturnFee',
            'canCourierPickup',
            'canInShopRepair',
            'canInShopStorePickup',
            'defaultPickupMethod',
            'defaultReturnMethod',
            'defaultFulfillmentMode'
        ));
    }

    /**
     * Remove item from cart.
     * Route: DELETE /cart/remove/{packageId}
     */
    public function removeFromCart(Request $request, $packageId)
    {
        $packageId = rawurldecode((string) $packageId);
        $cart = session()->get('cart', []);
        if ($resp = $this->guardCustomerOrdering($request, $this->cartHasSpareParts($cart))) {
            return $resp;
        }

        if (isset($cart[$packageId])) {
            unset($cart[$packageId]);
            session()->put('cart', $cart);
        }

        if (empty($cart)) {
            session()->forget(['cart_shop_id', 'cart_shop_locked', 'cart_shop_manual']);
        }

        $targetShop = empty($cart) ? null : $this->resolveTargetShop(null, $request);
        $this->syncDatabaseCart($request->user(), $targetShop, $cart);

        if (!$request->expectsJson()) {
            return redirect()->route('cart.view')->with('success', 'Service removed from cart.');
        }

        $subtotal = array_reduce($cart, fn ($sum, $item) => $sum + ((float) $item['price'] * (int) $item['quantity']), 0.0);
        $customerLocation = $this->resolveCustomerLocation($request);

        return response()->json([
            'success' => true,
            'message' => 'Service removed from cart',
            'cart_count' => count($cart),
            'subtotal' => $subtotal,
            'commission_rate_pct' => self::resolveCommissionRatePct($targetShop, $customerLocation, $cart),
            'service_charge' => self::calculateServiceCharge($subtotal, $targetShop, $customerLocation, $cart),
        ]);
    }

    /**
     * Update cart item quantity.
     * Route: PATCH /cart/update/{packageId}
     */
    public function updateCartQuantity(Request $request, $packageId)
    {
        $packageId = rawurldecode((string) $packageId);
        $cart = session()->get('cart', []);
        $isSparePartCart = $this->cartHasSpareParts($cart);
        if ($resp = $this->guardCustomerOrdering($request, $isSparePartCart)) {
            return $resp;
        }

        $isSpareItem = isset($cart[$packageId]) && (($cart[$packageId]['source'] ?? '') === 'SPARE_PART');
        $spListing = null;
        $maxAllowed = 10;
        if ($isSpareItem) {
            $spListing = !empty($cart[$packageId]['spare_part_id'])
                ? SparePartListing::with('shop')->find((int) $cart[$packageId]['spare_part_id'])
                : null;
            $maxAllowed = $spListing
                ? $spListing->availableStock($cart[$packageId]['spec_code'] ?? null)
                : 0;
            if ($maxAllowed <= 0) {
                $msg = 'This spare part is currently out of stock.';
                return $request->expectsJson()
                    ? response()->json(['success' => false, 'message' => $msg, 'errors' => ['quantity' => [$msg]]], 422)
                    : redirect()->route('cart.view')->with('error', $msg)->withErrors(['quantity' => $msg]);
            }
            $cart[$packageId]['max_stock'] = $maxAllowed;
        }

        $validated = $request->validate([
            'quantity' => "required|integer|min:1|max:{$maxAllowed}",
        ]);

        if (isset($cart[$packageId])) {
            $newQty = (int) $validated['quantity'];
            $cart[$packageId]['quantity'] = $newQty;

            // Recalculate AliExpress progressive wholesale, active offer & workshop installation for Spare Parts
            if ($isSpareItem && $spListing) {
                $breakdown = $spListing->calculatePricingBreakdown($newQty, $cart[$packageId]['spec_code'] ?? null);
                $cart[$packageId]['part_unit_price'] = (float) $breakdown['effective_unit_price'];
                $cart[$packageId]['normal_unit_price'] = (float) $breakdown['normal_unit_price'];
                $cart[$packageId]['raw_unit_price'] = (float) $breakdown['raw_unit_price'];
                $cart[$packageId]['has_active_offer'] = (bool) $breakdown['has_active_offer'];
                $cart[$packageId]['wholesale_discount_pct'] = (float) $breakdown['wholesale_discount_pct'];
                $cart[$packageId]['wholesale_savings'] = (float) $breakdown['wholesale_savings'];
                $cart[$packageId] = $this->hydrateSparePartCartInstallationMeta(
                    $cart[$packageId],
                    $spListing,
                    $request->user()
                );
            }

            session()->put('cart', $cart);
            $this->syncDatabaseCart($request->user(), $this->resolveTargetShop(null, $request), $cart);
        }

        if (!$request->expectsJson()) {
            return redirect()->route('cart.view')->with('success', 'Cart quantity updated.');
        }

        $subtotal = array_reduce($cart, fn ($sum, $item) => $sum + ((float) $item['price'] * (int) $item['quantity']), 0.0);
        $activeShop = $this->resolveTargetShop(null, $request);
        $customerLocation = $this->resolveCustomerLocation($request);

        return response()->json([
            'success' => true,
            'message' => 'Cart quantity updated',
            'cart_count' => count($cart),
            'subtotal' => $subtotal,
            'commission_rate_pct' => self::resolveCommissionRatePct($activeShop, $customerLocation, $cart),
            'service_charge' => self::calculateServiceCharge($subtotal, $activeShop, $customerLocation, $cart),
            'item' => $cart[$packageId] ?? null,
        ]);
    }

    /**
     * Toggle optional workshop installation on an eligible non-bulk spare-part item in Cart or Checkout.
     * Route: PATCH /cart/installation/{packageId}
     */
    public function toggleCartInstallation(Request $request, $packageId)
    {
        $packageId = rawurldecode((string) $packageId);
        $cart = session()->get('cart', []);
        $isSparePartCart = $this->cartHasSpareParts($cart);
        if ($resp = $this->guardCustomerOrdering($request, $isSparePartCart)) {
            return $resp;
        }

        if (!isset($cart[$packageId]) || ($cart[$packageId]['source'] ?? '') !== 'SPARE_PART') {
            $msg = 'Spare part cart item not found.';
            return $request->expectsJson()
                ? response()->json(['success' => false, 'message' => $msg], 404)
                : back()->with('error', $msg);
        }

        $validated = $request->validate([
            'include_installation' => 'required|boolean',
        ]);
        $wantsInstall = (bool) $validated['include_installation'];

        $spListing = !empty($cart[$packageId]['spare_part_id'])
            ? SparePartListing::with(['shop.vendorProfile', 'shop.servicePackages', 'shop.services'])
                ->find((int) $cart[$packageId]['spare_part_id'])
            : null;
        $qty = max(1, (int) ($cart[$packageId]['quantity'] ?? 1));
        $isVendorBuyer = $request->user()?->role === 'vendor';

        if ($wantsInstall) {
            if ($isVendorBuyer) {
                $msg = 'Workshop installation is available for customer retail orders only.';
                return $request->expectsJson()
                    ? response()->json(['success' => false, 'message' => $msg], 422)
                    : back()->withErrors(['include_installation' => $msg]);
            }
            if (!$spListing || !$spListing->isEligibleForInstallation()) {
                $msg = 'Workshop installation is not available for this spare part.';
                return $request->expectsJson()
                    ? response()->json(['success' => false, 'message' => $msg], 422)
                    : back()->withErrors(['include_installation' => $msg]);
            }
            $maxInstallQty = $spListing->maxInstallationQuantity();
            if ($qty > $maxInstallQty) {
                $msg = "Workshop installation is limited to non-bulk orders of 1–{$maxInstallQty} units.";
                return $request->expectsJson()
                    ? response()->json(['success' => false, 'message' => $msg], 422)
                    : back()->withErrors(['include_installation' => $msg]);
            }
        }

        $cart[$packageId]['include_installation'] = $wantsInstall;
        $cart[$packageId] = $this->hydrateSparePartCartInstallationMeta($cart[$packageId], $spListing, $request->user());
        session()->put('cart', $cart);

        $activeShop = $this->resolveTargetShop(null, $request);
        $this->syncDatabaseCart($request->user(), $activeShop, $cart);

        if (!$request->expectsJson()) {
            return back()->with('success', $wantsInstall ? 'Workshop installation enabled.' : 'Workshop installation removed.');
        }

        $customerLocation = $this->resolveCustomerLocation($request);
        $engineCart = OrderPricingEngine::calculateCartBreakdown(
            $cart,
            $activeShop,
            $customerLocation,
            ['delivery_type' => 'REGULAR'],
            session('cart_voucher_code'),
            $request->user(),
            null,
            false,
            false
        );

        return response()->json([
            'success' => true,
            'message' => $wantsInstall ? 'Workshop installation updated.' : 'Switched to parts only.',
            'item' => $cart[$packageId],
            'breakdown' => $engineCart,
        ]);
    }

    /**
     * Clear entire cart.
     * Route: POST /cart/clear
     */
    public function clearCart(Request $request)
    {
        $wasSparePartCart = $this->cartHasSpareParts(session()->get('cart', []));
        if ($resp = $this->guardCustomerOrdering($request, $wasSparePartCart)) {
            return $resp;
        }

        session()->forget(['cart', 'cart_shop_id', 'cart_shop_locked', 'cart_shop_manual', 'cart_voucher_code']);
        $this->syncDatabaseCart($request->user(), null, []);

        if ($wasSparePartCart) {
            return redirect()->route('spare-parts.index')->with('success', 'Your spare parts cart has been cleared.');
        }

        return redirect()->route('packages.catalog')->with('success', 'Your cart has been cleared.');
    }

    /**
     * Proceed to checkout screen (kept compatible with Feature R8 routes & tests).
     * Route: GET /cart/checkout
     */
    public function checkout(Request $request)
    {
        $cart = session()->get('cart', []);
        $isSparePartCart = $this->cartHasSpareParts($cart);
        if ($resp = $this->guardCustomerOrdering($request, $isSparePartCart)) {
            return $resp;
        }

        if (empty($cart)) {
            return redirect()->route('packages.catalog')
                ->with('error', 'Your cart is empty');
        }

        $customerLocation = $this->resolveCustomerLocation($request);
        $requiredPackageIds = $this->extractRequiredPackageIds($cart);
        $activeShop = $this->resolveTargetShop(null, $request, $requiredPackageIds);

        if (!$isSparePartCart) {
            $cart = $this->refreshServiceCartItemPrices($cart, $activeShop);
            session()->put('cart', $cart);
        } else {
            $cart = $this->refreshSparePartCartItems($cart, $request->user());
            session()->put('cart', $cart);
        }

        $total = array_reduce($cart, function ($sum, $item) {
            return $sum + ((float) $item['price'] * (int) $item['quantity']);
        }, 0);
        $shopLocked = (bool) session('cart_shop_locked', false);
        $verifiedShops = $this->getLocalSelectableShops($customerLocation, $activeShop, $requiredPackageIds);

        $caps = OrderPricingEngine::resolveCartCapabilities($cart, $activeShop);
        $isRepairCart = $caps['is_repair_service'];
        $hasInstallationInCart = $caps['has_installation'];
        $canCourierPickup = $caps['can_courier'];
        $canInShopRepair = $caps['can_in_shop'];
        $canInShopStorePickup = $caps['can_in_shop_store_pickup'];
        $defaultPickupMethod = $caps['default_pickup_method'];
        $defaultReturnMethod = $caps['default_return_method'];
        $defaultFulfillmentMode = $caps['default_mode'];

        $engineCart = OrderPricingEngine::calculateCartBreakdown(
            $cart,
            $activeShop,
            $customerLocation,
            ['delivery_type' => 'REGULAR'],
            session('cart_voucher_code'),
            $request->user(),
            null,
            false,
            false
        );

        $partsOnlySubtotal = (float) ($engineCart['parts_only_subtotal'] ?? $total);
        $installationSubtotal = (float) ($engineCart['installation_subtotal'] ?? 0.0);
        $hasPendingInstallationQuote = (bool) ($engineCart['has_pending_installation_quote'] ?? false);
        $isVendorBuyer = ($request->user()?->role === 'vendor');

        $commissionRatePct = (float) $engineCart['platform_fee_rate_pct'];
        $serviceCharge = (float) $engineCart['platform_fee'];
        $deliveryQuote = $engineCart['logistics'];
        $regularDeliveryFee = (float) $deliveryQuote['regular_delivery_fee'];
        $expressDeliveryFee = (float) $deliveryQuote['express_delivery_fee'];
        $regularLegFee = (float) ($deliveryQuote['regular_leg_fee'] ?? OrderPricingEngine::REPAIR_REGULAR_LEG_FEE);
        $expressLegFee = (float) ($deliveryQuote['express_leg_fee'] ?? OrderPricingEngine::REPAIR_EXPRESS_LEG_FEE);
        $regularReturnFee = (float) ($deliveryQuote['regular_return_fee'] ?? $regularDeliveryFee);
        $expressReturnFee = (float) ($deliveryQuote['express_return_fee'] ?? $expressDeliveryFee);
        $orderSubtotal = (float) $engineCart['subtotal_amount'];

        $voucherSvc = app(\App\Services\VoucherService::class);
        $voucherEval = $engineCart['voucher_eval'];
        $appliedVoucher = $voucherEval['valid'] ? $voucherEval['code'] : null;
        $discountAmount = $voucherEval['valid'] ? (float) $voucherEval['discount'] : 0.0;
        $voucherLabel = $voucherEval['valid'] ? $voucherEval['label'] : null;
        $appliedVoucherMeta = $voucherEval['valid'] ? [
            'code' => $voucherEval['code'],
            'label' => $voucherEval['label'],
            'discount' => $voucherEval['discount'],
            'discount_type' => $voucherEval['discount_type'],
            'discount_value' => $voucherEval['discount_value'],
            'max_discount_amount' => $voucherEval['max_discount_amount'],
            'min_order_amount' => $voucherEval['min_order_amount'],
            'required_payment_method' => $voucherEval['required_payment_method'],
        ] : null;
        $availableCheckoutVouchers = $voucherSvc->buildCheckoutVoucherCatalog(
            $activeShop,
            $request->user(),
            (float) $total,
            (float) $deliveryQuote['logistics_total'],
            (bool) $engineCart['needs_courier']
        );

        return view('packages.checkout', compact(
            'cart',
            'total',
            'serviceCharge',
            'commissionRatePct',
            'orderSubtotal',
            'activeShop',
            'shopLocked',
            'verifiedShops',
            'customerLocation',
            'appliedVoucher',
            'appliedVoucherMeta',
            'availableCheckoutVouchers',
            'discountAmount',
            'voucherLabel',
            'isSparePartCart',
            'isRepairCart',
            'hasInstallationInCart',
            'partsOnlySubtotal',
            'installationSubtotal',
            'hasPendingInstallationQuote',
            'isVendorBuyer',
            'deliveryQuote',
            'regularDeliveryFee',
            'expressDeliveryFee',
            'regularLegFee',
            'expressLegFee',
            'regularReturnFee',
            'expressReturnFee',
            'canCourierPickup',
            'canInShopRepair',
            'canInShopStorePickup',
            'defaultPickupMethod',
            'defaultReturnMethod',
            'defaultFulfillmentMode'
        ));
    }

    /**
     * Place Direct Order from Cart (Unified Direct-Order Architecture in Laravel MVC):
     * Creates RepairRequest (`status = PENDING`, `source = DIRECT_SERVICE`) + pre-linked
     * RepairJob (`status = CREATED`) + PaymentTransaction, routing into Vendor "Direct Orders".
     * Route: POST /cart/checkout/place
     */
    public function placeDirectOrder(Request $request)
    {
        if (!$request->user()) {
            $refererPath = (string) (parse_url((string) $request->headers->get('referer', ''), PHP_URL_PATH) ?? '');
            $intendedPath = str_starts_with($refererPath, '/cart/checkout')
                ? route('cart.checkout', [], false)
                : route('cart.view', [], false);
            $request->session()->put('url.intended', $intendedPath);

            if ($request->expectsJson()) {
                return response()->json([
                    'message' => 'You need to sign in first to confirm your order.',
                    'login_url' => route('login', ['intended' => $intendedPath]),
                ], 401);
            }

            return redirect()
                ->route('login', ['intended' => $intendedPath])
                ->with('warning', 'You need to sign in first to confirm your order.');
        }

        $cart = session()->get('cart', []);
        $isSparePartCart = $this->cartHasSpareParts($cart);
        if ($resp = $this->guardCustomerOrdering($request, $isSparePartCart)) {
            return $resp;
        }

        if (empty($cart)) {
            return redirect()->route('packages.catalog')->with('error', 'Your cart is empty');
        }

        $validated = $request->validate([
            'shop_id' => 'nullable|exists:repair_shops,id',
            'fulfillment_mode' => 'nullable|in:COURIER_PICKUP,IN_SHOP',
            'pickup_method' => 'nullable|in:NONE,IN_SHOP,COURIER',
            'return_method' => 'nullable|in:IN_SHOP,COURIER',
            'schedule_type' => 'required|in:NOW,LATER',
            'scheduled_at' => 'nullable|date',
            'delivery_type' => 'nullable|in:REGULAR,EXPRESS',
            'payment_method' => 'required|in:CASH,SSLCOMMERZ,BKASH,NAGAD,CARD',
            'voucher_code' => 'nullable|string|max:40',
            'area' => 'nullable|string|max:100',
            'address' => 'nullable|string|max:500',
            'phone' => 'required|string|max:30',
            'problem_note' => 'nullable|string|max:1000',
        ]);

        if ($validated['schedule_type'] === 'LATER' && empty($validated['scheduled_at'])) {
            return back()->withErrors(['scheduled_at' => 'Please choose a preferred date and time for scheduled bookings.'])->withInput();
        }

        $cleanPhone = InputSanitizer::sanitizePhone($validated['phone']);
        if (!InputSanitizer::isValidBdPhone($cleanPhone)) {
            throw ValidationException::withMessages([
                'phone' => 'Please enter a valid Bangladeshi mobile number (e.g. 01712345678).',
            ]);
        }

        $customerLocation = $this->resolveCustomerLocation($request);
        if (!empty($validated['area'])) {
            $customerLocation['area'] = trim((string) $validated['area']);
        }
        $requiredPackageIds = $this->extractRequiredPackageIds($cart);
        $shop = $this->resolveTargetShop(isset($validated['shop_id']) ? (int) $validated['shop_id'] : null, $request, $requiredPackageIds);
        if (!$shop) {
            $cityLabel = $customerLocation['city'] ?? 'your selected area';
            $errMsg = !empty($requiredPackageIds) && $this->isStrictPackageCapabilityActive()
                ? "No verified workshop in {$cityLabel} provides all selected fixed-price packages. Please choose an eligible workshop or adjust your cart."
                : "No verified workshop is currently available in {$cityLabel}. Please adjust your area or select a workshop.";
            return back()->with('error', $errMsg);
        }
        $shop->loadMissing('vendorProfile');

        if (!$isSparePartCart && $shop->isPureSparePartsWholesaler()) {
            return back()->with('error', "{$shop->name} operates exclusively as a Spare Parts Store and does not accept repair bookings.");
        }

        // Recompute authoritative server-side pricing & installation metadata before validating logistics
        if ($isSparePartCart) {
            $installOverrides = is_array($request->input('installation_choices')) ? $request->input('installation_choices') : null;
            foreach ($cart as $cKey => &$cItem) {
                if (($cItem['source'] ?? '') === 'SPARE_PART' && !empty($cItem['spare_part_id'])) {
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
                    $cItem = $this->hydrateSparePartCartInstallationMeta($cItem, $spListing, $request->user());
                }
            }
            unset($cItem);
        } else {
            $cart = $this->refreshServiceCartItemPrices($cart, $shop);
        }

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
        $deliveryType = $logisticsPreview['delivery_type'];
        $hasPendingInstallQuoteRequest = !empty(OrderPricingEngine::summarizeQuoteItemsInstallation(array_values($cart))['has_pending_installation_quote']);

        // Re-verify that a vendor buyer cannot place a Spare Parts order against their own workshop
        if ($request->user() && $request->user()->role === 'vendor') {
            $ownedProfileId = VendorProfile::where('user_id', $request->user()->id)->value('id');
            if (
                ($ownedProfileId && (int) $shop->vendor_profile_id === (int) $ownedProfileId)
                || ($shop->vendorProfile && (int) $shop->vendorProfile->user_id === (int) $request->user()->id)
            ) {
                return back()->with('error', 'You cannot place a spare parts order with your own workshop.');
            }
        }

        $user = $request->user();
        if ($user) {
            $syncProfile = [];
            if (empty($request->user()->phone) && $cleanPhone !== null) {
                $syncProfile['phone'] = $cleanPhone;
            }
            if (empty($request->user()->address) && !empty($validated['address'])) {
                $syncProfile['address'] = trim($validated['address']);
                if (!empty($validated['area'])) {
                    $syncProfile['area'] = trim($validated['area']);
                }
            }
            if (!empty($syncProfile)) {
                $request->user()->update($syncProfile);
            }
        }

        $requestedVoucher = $validated['voucher_code'] ?? session('cart_voucher_code');
        $orderPricing = OrderPricingEngine::calculateCartBreakdown(
            $cart,
            $shop,
            $customerLocation,
            [
                'fulfillment_mode' => $validated['fulfillment_mode'] ?? null,
                'pickup_method' => $validated['pickup_method'] ?? null,
                'return_method' => $validated['return_method'] ?? null,
                'delivery_type' => $deliveryType,
            ],
            $requestedVoucher,
            $request->user(),
            $validated['payment_method'],
            true,
            true
        );

        $subtotal = (float) $orderPricing['items_subtotal'];
        $commissionRatePct = (float) $orderPricing['platform_fee_rate_pct'];
        $serviceCharge = (float) $orderPricing['platform_fee'];
        $pickupMethod = (string) $orderPricing['pickup_method'];
        $returnMethod = (string) $orderPricing['return_method'];
        $pickupFee = (float) $orderPricing['pickup_fee'];
        $returnFee = (float) $orderPricing['return_fee'];
        $deliveryFee = (float) $orderPricing['logistics_total'];
        $logisticsHandoverLabel = (string) $orderPricing['logistics_label'];
        $voucherEval = $orderPricing['voucher_eval'];

        // Attach computed per-leg & logistics totals onto quote items so invoice & settlement readers match
        foreach ($cart as &$qItem) {
            $qItem['delivery_fee'] = $deliveryFee;
            $qItem['pickup_method'] = $pickupMethod;
            $qItem['return_method'] = $returnMethod;
            $qItem['pickup_fee'] = $pickupFee;
            $qItem['return_fee'] = $returnFee;
        }
        unset($qItem);

        if (!empty($requestedVoucher) && !$voucherEval['valid']) {
            if ($request->filled('voucher_code') || !empty($voucherEval['required_payment_method'])) {
                throw ValidationException::withMessages([
                    'voucher_code' => $voucherEval['error'] ?: 'Selected voucher is not valid for this order.',
                ]);
            }
            session()->forget('cart_voucher_code');
        }

        $appliedVoucherId = $voucherEval['valid'] ? $voucherEval['voucher_id'] : null;
        $appliedVoucherModel = $voucherEval['valid'] ? $voucherEval['voucher'] : null;
        $appliedVoucherCode = $voucherEval['valid'] ? $voucherEval['code'] : null;
        $discountAmount = $voucherEval['valid'] ? (float) $voucherEval['discount'] : 0.0;
        $totalAmount = (float) $orderPricing['total_payable'];
        $scheduledPickupAt = ($validated['schedule_type'] === 'LATER' && !empty($validated['scheduled_at']))
            ? \Carbon\Carbon::parse($validated['scheduled_at'])
            : null;

        $hasInstallationInCart = $isSparePartCart && collect($cart)->contains(
            fn ($item) => ($item['source'] ?? '') === 'SPARE_PART' && !empty($item['include_installation'])
        );
        $orderArchetype = $isSparePartCart
            ? ($hasInstallationInCart
                ? \App\Services\OrderWorkflowResolver::ARCHETYPE_SPARE_PART_WITH_INSTALL
                : \App\Services\OrderWorkflowResolver::ARCHETYPE_SPARE_PART_RETAIL)
            : \App\Services\OrderWorkflowResolver::ARCHETYPE_DIRECT_SERVICE;
        $isPureSparePartOrder = $orderArchetype === \App\Services\OrderWorkflowResolver::ARCHETYPE_SPARE_PART_RETAIL;
        $isCourierReturn = $returnMethod === OrderPricingEngine::METHOD_COURIER;
        $pickupCode = !$isCourierReturn
            ? str_pad((string) random_int(1000, 9999), 4, '0', STR_PAD_LEFT)
            : null;

        $serviceLines = collect($cart)->values()->map(function ($item, $idx) {
            return ($idx + 1) . '. ' . $item['title'] . ' × ' . $item['quantity'] . ' — ৳' . number_format($item['price'] * $item['quantity'], 2);
        })->implode("\n");

        $firstItem = reset($cart);
        $firstListingBrand = null;
        if ($isPureSparePartOrder && is_array($firstItem)) {
            $firstListingBrand = trim((string) ($firstItem['brand'] ?? '')) ?: null;
            if (!$firstListingBrand && !empty($firstItem['spare_part_id'])) {
                $firstListingBrand = trim((string) (SparePartListing::where('id', (int) $firstItem['spare_part_id'])->value('brand') ?? '')) ?: null;
            }
            if ($firstListingBrand !== null && strcasecmp($firstListingBrand, (string) $shop->name) === 0) {
                $firstListingBrand = null;
            }
        }

        $title = count($cart) === 1
            ? $firstItem['title']
            : count($cart) . ($isPureSparePartOrder ? ' Spare Parts • ' : ' Direct Services • ') . $shop->name;

        if ($isPureSparePartOrder) {
            $scheduleLabel = $isCourierReturn
                ? ($validated['schedule_type'] === 'NOW'
                    ? 'Courier Delivery (Dispatch ASAP)'
                    : 'Scheduled Courier Delivery (' . $validated['scheduled_at'] . ')')
                : ($validated['schedule_type'] === 'NOW'
                    ? 'Store Pickup (Today)'
                    : 'Scheduled Store Pickup (' . $validated['scheduled_at'] . ')');
        } else {
            $scheduleLabel = $isCourierPickup
                ? ($validated['schedule_type'] === 'NOW'
                    ? 'Immediate Courier Pickup (NOW)'
                    : 'Scheduled Courier Pickup (' . $validated['scheduled_at'] . ')')
                : ($validated['schedule_type'] === 'NOW'
                    ? 'Walk-In Drop-Off (Today)'
                    : 'Scheduled Workshop Visit (' . $validated['scheduled_at'] . ')');
        }

        $customerCity = $customerLocation['city'] ?? ($shop->city ?: 'Dhaka');
        $fullAddress = '';
        if ($isCourierPickup) {
            $fullAddress = trim((string) ($validated['address'] ?? ''));
            if (!empty($validated['area']) && $fullAddress !== '' && !str_contains(strtolower($fullAddress), strtolower($validated['area']))) {
                $fullAddress .= ', ' . $validated['area'];
                if (!str_contains(strtolower($fullAddress), strtolower($customerCity))) {
                    $fullAddress .= ', ' . $customerCity;
                }
            }
        }

        $repairRequest = DB::transaction(function () use (
            $user, $shop, $cart, $firstItem, $validated, $cleanPhone, $title, $serviceLines, $scheduleLabel,
            $subtotal, $commissionRatePct, $serviceCharge, $deliveryFee, $deliveryType, $isCourierPickup,
            $pickupMethod, $returnMethod, $pickupFee, $returnFee, $logisticsHandoverLabel,
            $totalAmount, $fullAddress, $customerCity, $appliedVoucherId, $appliedVoucherModel, $appliedVoucherCode,
            $discountAmount, $scheduledPickupAt, $isSparePartCart, $hasPendingInstallQuoteRequest,
            $orderArchetype, $isPureSparePartOrder, $isCourierReturn, $pickupCode, $firstListingBrand
        ) {
            $requestedServiceId = is_numeric($firstItem['id'] ?? null) ? (int) $firstItem['id'] : null;
            $discountLine = $discountAmount > 0 ? " | Discount ({$appliedVoucherCode}): -৳" . number_format($discountAmount, 2) : '';
            $logisticsSummary = $isCourierPickup
                ? "{$logisticsHandoverLabel} ({$deliveryType} • ৳" . number_format($deliveryFee, 2) . ')'
                : "{$logisticsHandoverLabel} (৳0.00)";

            $headerLine = $isPureSparePartOrder
                ? "Spare Parts Order ({$shop->name})"
                : "Direct Service Booking ({$shop->name})";
            $itemsHeading = $isPureSparePartOrder ? 'Ordered Parts' : 'Selected Services';
            $problemBody = $isPureSparePartOrder
                ? (!empty($validated['problem_note'])
                    ? trim($validated['problem_note']) . "\n\nOrdered Spare Parts:\n" . $serviceLines
                    : "Ordered Spare Parts:\n" . $serviceLines)
                : (!empty($validated['problem_note'])
                    ? trim($validated['problem_note']) . "\n\nBooked Services:\n" . $serviceLines
                    : "Booked Direct Services:\n" . $serviceLines);

            $req = RepairRequest::create([
                'customer_id' => $user->id,
                'source' => 'DIRECT_SERVICE',
                'requested_shop_id' => $shop->id,
                'requested_service_id' => $requestedServiceId,
                'title' => $title,
                'description' => "{$headerLine}\n"
                    . "Schedule: {$scheduleLabel}\n"
                    . "Handover: {$logisticsSummary}\n"
                    . "Payment: {$validated['payment_method']}\n"
                    . "Items Price: ৳" . number_format($subtotal, 2) . " | Service & Protection Fee: ৳" . number_format($serviceCharge, 2) . $discountLine . " | Total Payable: ৳" . number_format($totalAmount, 2) . "\n\n"
                    . "{$itemsHeading}:\n{$serviceLines}",
                'problem' => $problemBody,
                'device_type' => $firstItem['category'] ?? ($isPureSparePartOrder ? 'Spare Part' : 'Service Order'),
                'brand' => $isPureSparePartOrder ? ($firstListingBrand ?: 'Spare Parts') : $shop->name,
                'model_name' => $isPureSparePartOrder ? 'Spare Parts Order' : 'Direct Service Booking',
                'issue_category' => $isPureSparePartOrder ? 'Spare Parts Order' : 'Direct Order',
                'mode' => 'DIRECT_REPAIR',
                'order_archetype' => $orderArchetype,
                'payment_method' => $validated['payment_method'],
                'pickup_code' => $pickupCode,
                // Starts as PENDING in Vendor Dashboard "Direct Orders" queue
                'status' => RepairRequest::STATUS_PENDING,
                'preferred_pickup' => $pickupMethod === 'COURIER',
                'preferred_service_type' => $isPureSparePartOrder
                    ? ($isCourierReturn ? 'courier_delivery' : 'store_pickup')
                    : ($isCourierPickup ? 'pickup_dropoff' : 'walk_in'),
                'pickup_method' => $pickupMethod,
                'return_method' => $returnMethod,
                'pickup_fee' => $pickupFee,
                'return_fee' => $returnFee,
                'delivery_type' => $isCourierPickup ? $deliveryType : null,
                'contact_phone' => $cleanPhone ?? $validated['phone'],
                'pickup_address' => $isCourierPickup ? ($fullAddress !== '' ? $fullAddress : null) : null,
                'dropoff_address' => $shop->public_address ?: ($shop->address ?? trim(implode(', ', array_filter([$shop->area, $shop->city ?: $customerCity])))),
                'checkup_fee' => $serviceCharge,
                'commission_amount' => $serviceCharge,
                'quoted_final_amount' => $totalAmount,
                'voucher_id' => $appliedVoucherId,
                'voucher_code' => $appliedVoucherCode,
                'discount_amount' => $discountAmount,
                'scheduled_pickup_at' => $scheduledPickupAt,
            ]);

            if ($appliedVoucherModel && $user) {
                app(\App\Services\VoucherService::class)->recordRedemption(
                    $appliedVoucherModel,
                    $user,
                    $req,
                    $shop,
                    $discountAmount
                );
            }

            $orderWarrantyDays = collect($cart)->map(function ($it) {
                if (array_key_exists('has_warranty', $it) && !$it['has_warranty']) {
                    return 0;
                }
                if (isset($it['warranty_days']) && is_numeric($it['warranty_days'])) {
                    return max(0, (int) $it['warranty_days']);
                }
                return max(0, ((int) ($it['warranty_months'] ?? 0)) * 30);
            })->max() ?: 0;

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

            Cart::where('user_id', $user->id)
                ->where('status', 'ACTIVE')
                ->update(['status' => 'CHECKED_OUT']);

            foreach ($cart as $key => $item) {
                if (is_numeric($key)) {
                    ServicePackage::where('id', (int) $key)->increment('order_count', (int) $item['quantity']);
                }
            }

            if ($isSparePartCart) {
                app(\App\Services\SparePartInventoryService::class)->reserveForOrder($req, $cart, $user->id);
            }

            $reqFresh = $req->fresh(['repairJob', 'customer', 'requestedShop.vendorProfile']);
            $orderRecord = Order::syncFromRepairRequest($reqFresh, [
                'is_spare_part' => $isSparePartCart,
                'order_archetype' => $orderArchetype,
                'payment_method' => $validated['payment_method'],
                'item_summary' => $title,
                'total_amount' => $totalAmount,
            ]);

            $trackingRecord = Tracking::recordEvent($reqFresh, 'ORDER_PLACED', 'Order placed', [
                'actor_user_id' => $user->id,
                'location_text' => $shop->area ?: $customerCity,
                'order_overrides' => [
                    'is_spare_part' => $isSparePartCart,
                    'order_archetype' => $orderArchetype,
                    'payment_method' => $validated['payment_method'],
                    'item_summary' => $title,
                    'total_amount' => $totalAmount,
                ],
            ]);

            $isVendorBuyer = $user->role === 'vendor';
            $hub = app(NotificationHubService::class);

            if ($shop->vendorProfile?->user && Schema::hasTable('user_notifications')) {
                $actionNote = $hasPendingInstallQuoteRequest
                    ? 'Installation quote per quantity requested by customer.'
                    : ($isPureSparePartOrder
                        ? ($isCourierReturn
                            ? 'Confirm stock and pack for courier delivery.'
                            : 'Confirm stock and prepare for store pickup.')
                        : ($isCourierPickup
                            ? 'Review and confirm courier pickup.'
                            : 'Review and confirm in-shop walk-in booking.'));

                $hub->notify($shop->vendorProfile->user, [
                    'type' => $isVendorBuyer ? 'vendor_b2b_order_received' : 'direct_order_new',
                    'source_key' => $isVendorBuyer ? 'vendor_b2b_incoming' : 'incoming_orders',
                    'source_label' => $isVendorBuyer ? 'Vendor Orders Received' : 'Incoming Orders',
                    'order_id' => $orderRecord?->id,
                    'tracking_id' => $trackingRecord?->id,
                    'severity' => 'info',
                    'title' => $isVendorBuyer
                        ? "Vendor Bulk Order #{$req->id}"
                        : ($hasPendingInstallQuoteRequest
                            ? "New Order #{$req->id} • Installation Quote Needed"
                            : ($isPureSparePartOrder ? "New Spare Parts Order #{$req->id}" : "New Direct Order #{$req->id}")),
                    'message' => "{$user->name} " . ($isPureSparePartOrder ? 'ordered' : 'booked') . " {$title} (৳" . number_format($totalAmount, 0) . "). {$actionNote}",
                    'action_url' => '/vendor/dashboard?tab=direct_orders',
                ]);
            }

            if (Schema::hasTable('user_notifications')) {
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
                    'message' => "Placed with {$shop->name} for {$title} (৳" . number_format($totalAmount, 0) . ").",
                    'action_url' => '/requests/' . $req->id . '/track',
                    'meta' => ['shop_name' => $shop->name],
                ]);
            }

            return $req;
        });

        session()->forget(['cart', 'cart_shop_id', 'cart_shop_locked', 'cart_shop_manual', 'cart_voucher_code']);

        $orderNoun = $isPureSparePartOrder ? 'Order' : 'Booking';

        if ($hasPendingInstallQuoteRequest) {
            return redirect()
                ->route('requests.track', $repairRequest->id)
                ->with('success', "Order #{$repairRequest->id} sent to {$shop->name}. Waiting for workshop installation quote — we will notify you once updated.");
        }

        if ($validated['payment_method'] !== 'CASH') {
            session()->flash('preselected_payment_method', $validated['payment_method']);
            return redirect("/checkout/payment/{$repairRequest->id}")
                ->with('success', "{$orderNoun} #{$repairRequest->id} created with {$shop->name}. Complete checkout below.");
        }

        return redirect()
            ->route('requests.track', $repairRequest->id)
            ->with('success', "{$orderNoun} #{$repairRequest->id} sent to {$shop->name} and awaiting confirmation.");
    }
}
