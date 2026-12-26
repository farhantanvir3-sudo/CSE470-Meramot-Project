<?php

namespace App\Services;

use App\Http\Controllers\ServicePackageController;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\RepairShop;
use App\Models\ServicePackage;
use App\Models\ShopService;
use App\Models\SparePartListing;
use App\Models\User;
use App\Models\VendorProfile;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * CSE470 Week 4 (Layered SoC) & Week 8 (Extract Class):
 * Owns customer location resolution, Quick-Match workshop selection,
 * session/database cart synchronization, catalog pricing hydration,
 * and cart item mutations extracted from ServicePackageController.
 */
class CartManagementService
{
    public function syncCustomerLocation(Request $request, array $validated): array
    {
        $location = $this->buildLocationPayload(
            $validated['city'] ?? null,
            $validated['area'] ?? null,
            $validated['address'] ?? null,
            isset($validated['lat']) ? (float) $validated['lat'] : null,
            isset($validated['lng']) ? (float) $validated['lng'] : null
        );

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

        return [
            'success' => true,
            'city' => $location['city'],
            'area' => $location['area'],
            'shop_id' => $matched?->id,
            'shop_name' => $matched?->name,
        ];
    }

    public function resolveCustomerLocation(?Request $request = null): array
    {
        if ($request && $this->requestHasLocationFields($request)) {
            $rawLat = $request->filled('customer_lat')
                ? (float) $request->input('customer_lat')
                : ($request->filled('lat') ? (float) $request->input('lat') : null);
            $rawLng = $request->filled('customer_lng')
                ? (float) $request->input('customer_lng')
                : ($request->filled('lng') ? (float) $request->input('lng') : null);

            $reqLoc = $this->buildLocationPayload(
                $request->input('customer_city', $request->input('city')),
                $request->input('customer_area', $request->input('area')),
                $request->input('address'),
                $rawLat,
                $rawLng
            );
            session()->put('customer_location', $reqLoc);

            return $reqLoc;
        }

        $sessionLoc = session('customer_location');
        if (is_array($sessionLoc) && !empty($sessionLoc['city'])) {
            return $sessionLoc;
        }

        $user = $request?->user() ?? auth()->user();
        if ($user && ($user->latitude !== null || $user->longitude !== null || !empty($user->city) || !empty($user->area) || !empty($user->address))) {
            return $this->buildLocationPayload(
                $user->city,
                $user->area,
                $user->address,
                $user->latitude !== null ? (float) $user->latitude : null,
                $user->longitude !== null ? (float) $user->longitude : null
            );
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

    public function isStrictPackageCapabilityActive(): bool
    {
        if (app()->environment('testing')) {
            return DB::table('repair_shop_service_package')->exists()
                || VendorProfile::whereNotNull('provides_fixed_packages')->exists();
        }

        return Cache::remember('meramot.packages.strict_capability', 300, function () {
            return DB::table('repair_shop_service_package')->exists()
                || VendorProfile::whereNotNull('provides_fixed_packages')->exists();
        });
    }

    /**
     * @return int[]
     */
    public function extractRequiredPackageIds(?array $cart = null): array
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
    public function shopSupportsPackages(?RepairShop $shop, array $packageIds): bool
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
    public function collectLocalEligibleShops(
        array $customerLocation,
        float $maxRadiusKm = ServicePackageController::MAX_QUICKMATCH_RADIUS_KM,
        array $packageIds = []
    ): Collection {
        $city = strtolower(trim((string) ($customerLocation['city'] ?? 'Dhaka')));
        $hasCoords = $this->hasValidCoordinates($customerLocation);

        $loadCityShops = function () use ($city, $packageIds): Collection {
            $query = RepairShop::query()
                ->with('vendorProfile:id,commission_rate,provides_fixed_packages,verification_status')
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

            return $query->get();
        };

        if (!app()->environment('testing') && empty($packageIds)) {
            $ver = (string) Cache::get('meramot.pkg_catalog.ver', '1');
            $rawShops = Cache::remember(
                "meramot.local_eligible_shops.v1.{$ver}.{$city}",
                90,
                $loadCityShops
            );
        } else {
            $rawShops = $loadCityShops();
        }

        return $rawShops->map(fn (RepairShop $shop) => clone $shop)->filter(function (RepairShop $shop) use ($customerLocation, $hasCoords, $maxRadiusKm) {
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
     * @param  int[]  $packageIds
     */
    public function quickMatchWorkshop(array $customerLocation, array $packageIds = []): ?RepairShop
    {
        $eligible = $this->collectLocalEligibleShops(
            $customerLocation,
            ServicePackageController::MAX_QUICKMATCH_RADIUS_KM,
            $packageIds
        );
        if ($eligible->isEmpty()) {
            return null;
        }

        $hasCoords = $this->hasValidCoordinates($customerLocation);

        if ($hasCoords) {
            $tierOne = $this->pickTierOneRatedWorkshop($eligible);
            if ($tierOne) {
                return $tierOne;
            }
        }

        $tierTwo = $this->pickTierTwoFeaturedWorkshop($eligible, $hasCoords);
        if ($tierTwo) {
            return $tierTwo;
        }

        return $this->pickTierThreeFallbackWorkshop($eligible, $hasCoords);
    }

    /**
     * @param  RepairShop[]  $shops
     * @return RepairShop[]
     */
    public function sortLocalShops(array $shops, bool $hasCoords): array
    {
        usort($shops, function (RepairShop $a, RepairShop $b) use ($hasCoords) {
            $rankA = ((float) $a->rating > 0 || $a->is_featured) ? 1 : 0;
            $rankB = ((float) $b->rating > 0 || $b->is_featured) ? 1 : 0;
            if ($rankA !== $rankB) {
                return $rankB <=> $rankA;
            }

            $bandCmp = $this->compareProximityBand($a, $b, $hasCoords);
            if ($bandCmp !== 0) {
                return $bandCmp;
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
     * @param  int[]  $packageIds
     */
    public function getLocalSelectableShops(
        array $customerLocation,
        ?RepairShop $activeShop = null,
        array $packageIds = []
    ): Collection {
        $hasCoords = $this->hasValidCoordinates($customerLocation);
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
     * @param  int[]  $packageIds
     */
    public function resolveTargetShop(?int $requestedShopId = null, ?Request $request = null, array $packageIds = []): ?RepairShop
    {
        $customerLocation = $this->resolveCustomerLocation($request);

        if ($requestedShopId) {
            $shop = RepairShop::with('vendorProfile')->where('is_active', true)->where('is_public', true)->find($requestedShopId);
            if (!$shop || (!empty($packageIds) && !$this->shopSupportsPackages($shop, $packageIds))) {
                return null;
            }
            return $this->attachDistanceToShop($shop, $customerLocation);
        }

        $sessionShopId = session('cart_shop_id');
        if ($sessionShopId) {
            $shop = RepairShop::with('vendorProfile')->where('is_active', true)->where('is_public', true)->find($sessionShopId);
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
                    $matched ? session()->put('cart_shop_id', $matched->id) : session()->forget('cart_shop_id');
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

    public function syncDatabaseCart(?User $user, ?RepairShop $shop, array $sessionCart): void
    {
        if (!$user || !$shop) {
            return;
        }

        $dbCart = Cart::firstOrCreate([
            'user_id' => $user->id,
            'shop_id' => $shop->id,
            'status' => 'ACTIVE',
        ]);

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

    public function cartHasSpareParts(array $cart): bool
    {
        foreach ($cart as $item) {
            if (($item['source'] ?? '') === 'SPARE_PART') {
                return true;
            }
        }
        return false;
    }

    public function hydrateSparePartCartInstallationMeta(array $item, ?SparePartListing $listing, ?User $buyer = null): array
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
            return $this->applyDisabledInstallationMeta($item, $baseTitle, $partUnitPrice);
        }

        $listing->loadMissing(['shop.vendorProfile', 'shop.servicePackages', 'shop.services']);
        $pricing = $listing->resolveInstallationPricing($listing->shop);
        $maxQty = $listing->maxInstallationQuantity();

        $item['supports_installation'] = (bool) $pricing['eligible'];
        $item['max_install_qty'] = $maxQty;
        $item['installation_pricing_mode'] = $pricing['mode'];
        $item['vendor_preset_install_fee'] = $pricing['fee_per_unit'];

        $wantsInstall = $pricing['eligible'] && $qty <= $maxQty && !empty($item['include_installation']);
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

    public function refreshSparePartCartItems(array $cart, ?User $buyer = null): array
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
                $cart[$key] = $this->applyBreakdownToCartItem($item, $listing);
            }
            $cart[$key] = $this->hydrateSparePartCartInstallationMeta($cart[$key], $listing, $buyer);
        }

        return $cart;
    }

    public function refreshServiceCartItemPrices(array $cart, ?RepairShop $shop): array
    {
        if (empty($cart)) {
            return $cart;
        }

        $now = now();
        foreach ($cart as &$item) {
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
                $svc = $this->findActiveShopService($shop, $item);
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

    public function buildCatalogViewData(Request $request): array
    {
        $hasPivotDealCols = RepairShop::hasPackageDealColumns();
        $dealsOnly = $request->boolean('deals') || $request->boolean('has_deals');
        $sort = $request->input('sort', 'popular');
        $customerLocation = $this->resolveCustomerLocation($request);
        $requiredPackageIds = $this->extractRequiredPackageIds();
        $activeShop = session('cart_shop_id') ? $this->resolveTargetShop(null, $request, $requiredPackageIds) : null;
        $cartCount = count(session()->get('cart', []));
        $page = max(1, (int) $request->input('page', 1));
        $perPage = 12;

        $canUseFullCatalogCache = !app()->environment('testing')
            && !$activeShop
            && !$dealsOnly
            && !$request->filled('q')
            && !$request->filled('category')
            && !$request->filled('max_price');

        if ($canUseFullCatalogCache) {
            $ver = (string) Cache::get('meramot.pkg_catalog.ver', '1');
            $cityKey = strtolower(trim((string) ($customerLocation['city'] ?? 'dhaka')));
            $latKey = number_format((float) ($customerLocation['lat'] ?? 23.7937), 2, '.', '');
            $lngKey = number_format((float) ($customerLocation['lng'] ?? 90.4066), 2, '.', '');
            $cacheKey = "meramot.pkg_catalog.v1.{$ver}.{$cityKey}.{$latKey}.{$lngKey}.{$sort}.p{$page}";

            $payload = Cache::remember($cacheKey, 60, function () use ($customerLocation, $sort, $page, $perPage, $hasPivotDealCols) {
                $allActive = Cache::remember('meramot.packages.active_all', 300, function () {
                    return ServicePackage::where('is_active', true)
                        ->orderBy('is_popular', 'desc')
                        ->orderBy('order_count', 'desc')
                        ->get();
                });

                $sorted = match ($sort) {
                    'price_low' => $allActive->sortBy('fixed_price'),
                    'price_high' => $allActive->sortByDesc('fixed_price'),
                    default => $allActive,
                };
                $sorted = $sorted->values();
                $pageItems = $sorted->forPage($page, $perPage)->values();

                $categories = Cache::remember('meramot.packages.categories', 300, function () use ($allActive) {
                    return $allActive->pluck('device_category')->unique()->values()->toArray();
                });

                $hasCoords = $this->hasValidCoordinates($customerLocation);
                $allSortedLocal = $this->sortLocalShops($this->collectLocalEligibleShops($customerLocation, 25.0)->all(), $hasCoords);
                $verifiedShops = collect(array_slice($allSortedLocal, 0, 20));

                [$packageShopsMap, $pivotDealMap] = $this->resolvePackageShopsAndDeals(
                    $pageItems,
                    $allSortedLocal,
                    $verifiedShops,
                    null,
                    $hasPivotDealCols
                );

                $shopOptionLabels = $this->buildShopOptionLabels($verifiedShops, $packageShopsMap);
                [$packageShopPricingMap, $packageShopOptionLabels] = $this->hydrateCatalogPackagePricing(
                    $pageItems,
                    $packageShopsMap,
                    $pivotDealMap,
                    $verifiedShops,
                    $shopOptionLabels,
                    $customerLocation,
                    null,
                    false
                );

                $isPriceLowSort = ($sort === 'price_low');
                if ($isPriceLowSort) {
                    $pageItems = $pageItems->sortBy('estimated_subtotal')->values();
                    $minPkgSubtotal = $pageItems->min('estimated_subtotal') ?? 0.0;
                    foreach ($pageItems as $pkg) {
                        $pkg->setAttribute(
                            'is_best_deal',
                            SparePartListing::isWithinBestDealWindow((float) $pkg->estimated_subtotal, (float) $minPkgSubtotal)
                        );
                    }
                } elseif ($sort === 'price_high') {
                    $pageItems = $pageItems->sortByDesc('estimated_subtotal')->values();
                }

                return [
                    'items' => $pageItems,
                    'total' => $sorted->count(),
                    'categories' => $categories,
                    'verifiedShops' => $verifiedShops,
                    'packageShopsMap' => $packageShopsMap,
                    'shopOptionLabels' => $shopOptionLabels,
                    'packageShopPricingMap' => $packageShopPricingMap,
                    'packageShopOptionLabels' => $packageShopOptionLabels,
                    'isPriceLowSort' => $isPriceLowSort,
                ];
            });

            $packages = new LengthAwarePaginator(
                $payload['items'],
                $payload['total'],
                $perPage,
                $page,
                ['path' => $request->url(), 'query' => $request->query()]
            );

            return [
                'packages' => $packages,
                'categories' => $payload['categories'],
                'verifiedShops' => $payload['verifiedShops'],
                'packageShopsMap' => $payload['packageShopsMap'],
                'shopOptionLabels' => $payload['shopOptionLabels'],
                'packageShopPricingMap' => $payload['packageShopPricingMap'],
                'packageShopOptionLabels' => $payload['packageShopOptionLabels'],
                'cartCount' => $cartCount,
                'customerLocation' => $customerLocation,
                'sort' => $sort,
                'isPriceLowSort' => $payload['isPriceLowSort'],
                'dealsOnly' => false,
                'altCategorySuggestion' => null,
            ];
        }

        if (!app()->environment('testing') && !$dealsOnly && !$request->filled('q')) {
            $allActive = Cache::remember('meramot.packages.active_all', 300, function () {
                return ServicePackage::where('is_active', true)
                    ->orderBy('is_popular', 'desc')
                    ->orderBy('order_count', 'desc')
                    ->get();
            });

            $filtered = $allActive;
            if ($request->filled('category')) {
                $cat = (string) $request->input('category');
                $filtered = $filtered->where('device_category', $cat);
            }
            if ($request->filled('max_price')) {
                $maxPrice = (float) $request->input('max_price');
                $filtered = $filtered->filter(fn (ServicePackage $p) => (float) $p->fixed_price <= $maxPrice);
            }

            $sorted = match ($sort) {
                'price_low' => $filtered->sortBy('fixed_price'),
                'price_high' => $filtered->sortByDesc('fixed_price'),
                default => $filtered,
            };

            $sorted = $sorted->values();
            $packages = new LengthAwarePaginator(
                $sorted->forPage($page, $perPage)->values(),
                $sorted->count(),
                $perPage,
                $page,
                ['path' => $request->url(), 'query' => $request->query()]
            );

            $categories = Cache::remember('meramot.packages.categories', 300, function () use ($allActive) {
                return $allActive->pluck('device_category')->unique()->values()->toArray();
            });
        } else {
            $query = $this->buildCatalogQuery($request, $dealsOnly, $hasPivotDealCols, $sort);
            $packages = $query->paginate(12)->withQueryString();
            $categories = app()->environment('testing')
                ? ServicePackage::select('device_category')->distinct()->pluck('device_category')->toArray()
                : Cache::remember('meramot.packages.categories', 300, fn () => ServicePackage::select('device_category')->distinct()->pluck('device_category')->toArray());
        }

        $hasCoords = $this->hasValidCoordinates($customerLocation);

        $allSortedLocal = $this->sortLocalShops($this->collectLocalEligibleShops($customerLocation, 25.0)->all(), $hasCoords);
        $verifiedShops = collect(array_slice($allSortedLocal, 0, 20));
        if ($activeShop && !$verifiedShops->contains('id', $activeShop->id)) {
            $verifiedShops->prepend($activeShop);
        }

        [$packageShopsMap, $pivotDealMap] = $this->resolvePackageShopsAndDeals(
            $packages->getCollection(),
            $allSortedLocal,
            $verifiedShops,
            $activeShop,
            $hasPivotDealCols
        );

        $shopOptionLabels = $this->buildShopOptionLabels($verifiedShops, $packageShopsMap);
        [$packageShopPricingMap, $packageShopOptionLabels] = $this->hydrateCatalogPackagePricing(
            $packages->getCollection(),
            $packageShopsMap,
            $pivotDealMap,
            $verifiedShops,
            $shopOptionLabels,
            $customerLocation,
            $activeShop,
            $dealsOnly
        );

        $isPriceLowSort = ($sort === 'price_low');
        if ($isPriceLowSort) {
            $sortedCollection = $packages->getCollection()->sortBy('estimated_subtotal')->values();
            $minPkgSubtotal = $sortedCollection->min('estimated_subtotal') ?? 0.0;
            foreach ($sortedCollection as $pkg) {
                $pkg->setAttribute(
                    'is_best_deal',
                    SparePartListing::isWithinBestDealWindow((float) $pkg->estimated_subtotal, (float) $minPkgSubtotal)
                );
            }
            $packages->setCollection($sortedCollection);
        } elseif ($sort === 'price_high') {
            $packages->setCollection($packages->getCollection()->sortByDesc('estimated_subtotal')->values());
        }

        $altCategorySuggestion = $request->filled('q')
            ? MarketplaceSearchEngine::resolveAlternateCategorySuggestion('packages', (string) $request->input('q'), [
                'lat' => $request->input('lat'),
                'lng' => $request->input('lng'),
            ])
            : null;

        return compact(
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
            'dealsOnly',
            'altCategorySuggestion'
        );
    }

    public function buildCartOrCheckoutViewData(Request $request, bool $includeFirstShopPromo = false): array
    {
        $cart = session()->get('cart', []);
        $isSparePartCart = $this->cartHasSpareParts($cart);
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

        $total = $this->calculateCartItemsSubtotal($cart);
        $shopLocked = (bool) session('cart_shop_locked', false);
        $shopManuallySelected = (bool) session('cart_shop_manual', false);
        $verifiedShops = $this->getLocalSelectableShops($customerLocation, $activeShop, $requiredPackageIds);
        $caps = OrderPricingEngine::resolveCartCapabilities($cart, $activeShop);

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

        $deliveryQuote = $engineCart['logistics'];
        $voucherEval = $engineCart['voucher_eval'];
        $voucherSvc = app(VoucherService::class);
        $availableCheckoutVouchers = $voucherSvc->buildCheckoutVoucherCatalog(
            $activeShop,
            $request->user(),
            (float) $total,
            (float) $deliveryQuote['logistics_total'],
            (bool) $engineCart['needs_courier']
        );

        $data = [
            'cart' => $cart,
            'total' => $total,
            'serviceCharge' => (float) $engineCart['platform_fee'],
            'commissionRatePct' => (float) $engineCart['platform_fee_rate_pct'],
            'orderSubtotal' => (float) $engineCart['subtotal_amount'],
            'activeShop' => $activeShop,
            'shopLocked' => $shopLocked,
            'shopManuallySelected' => $shopManuallySelected,
            'verifiedShops' => $verifiedShops,
            'customerLocation' => $customerLocation,
            'appliedVoucher' => $voucherEval['valid'] ? $voucherEval['code'] : null,
            'appliedVoucherMeta' => $this->formatAppliedVoucherMeta($voucherEval),
            'availableCheckoutVouchers' => $availableCheckoutVouchers,
            'discountAmount' => $voucherEval['valid'] ? (float) $voucherEval['discount'] : 0.0,
            'voucherLabel' => $voucherEval['valid'] ? $voucherEval['label'] : null,
            'isSparePartCart' => $isSparePartCart,
            'isRepairCart' => $caps['is_repair_service'],
            'hasInstallationInCart' => $caps['has_installation'],
            'partsOnlySubtotal' => (float) ($engineCart['parts_only_subtotal'] ?? $total),
            'installationSubtotal' => (float) ($engineCart['installation_subtotal'] ?? 0.0),
            'hasPendingInstallationQuote' => (bool) ($engineCart['has_pending_installation_quote'] ?? false),
            'isVendorBuyer' => ($request->user()?->role === 'vendor'),
            'deliveryQuote' => $deliveryQuote,
            'regularDeliveryFee' => (float) $deliveryQuote['regular_delivery_fee'],
            'expressDeliveryFee' => (float) $deliveryQuote['express_delivery_fee'],
            'regularLegFee' => (float) ($deliveryQuote['regular_leg_fee'] ?? OrderPricingEngine::REPAIR_REGULAR_LEG_FEE),
            'expressLegFee' => (float) ($deliveryQuote['express_leg_fee'] ?? OrderPricingEngine::REPAIR_EXPRESS_LEG_FEE),
            'regularReturnFee' => (float) ($deliveryQuote['regular_return_fee'] ?? $deliveryQuote['regular_delivery_fee']),
            'expressReturnFee' => (float) ($deliveryQuote['express_return_fee'] ?? $deliveryQuote['express_delivery_fee']),
            'canCourierPickup' => $caps['can_courier'],
            'canInShopRepair' => $caps['can_in_shop'],
            'canInShopStorePickup' => $caps['can_in_shop_store_pickup'],
            'defaultPickupMethod' => $caps['default_pickup_method'],
            'defaultReturnMethod' => $caps['default_return_method'],
            'defaultFulfillmentMode' => $caps['default_mode'],
        ];

        if ($includeFirstShopPromo) {
            $data['firstShopPromoEligible'] = MarketplacePricingService::isEligibleForFirstShopOrderPromo($request->user(), $activeShop);
        }

        return $data;
    }

    public function addServiceOrPackageToCart(Request $request, array $validated): array
    {
        $quantity = (int) ($validated['quantity'] ?? 1);
        $explicitShopId = isset($validated['shop_id']) ? (int) $validated['shop_id'] : null;
        $addingPackageId = !empty($validated['package_id']) ? (int) $validated['package_id'] : null;
        $cart = session()->get('cart', []);

        if ($error = $this->validateServiceCartShopAndPackage($explicitShopId, $addingPackageId, $cart)) {
            return ['ok' => false, 'status' => 422, 'error_key' => 'cart', 'message' => $error];
        }

        $strictCapability = $this->isStrictPackageCapabilityActive();
        if ($addingPackageId && $strictCapability && !$explicitShopId && empty($cart)) {
            session()->forget(['cart_shop_manual', 'cart_shop_id']);
        }

        $requiredPackageIds = $addingPackageId
            ? array_values(array_unique(array_merge($this->extractRequiredPackageIds($cart), [$addingPackageId])))
            : $this->extractRequiredPackageIds($cart);

        $shop = $this->resolveTargetShop($explicitShopId, $request, $requiredPackageIds);
        if ($addingPackageId && $strictCapability && !$shop) {
            $msg = !empty($cart)
                ? 'Your currently selected workshop does not support all fixed-price packages in your cart together. Complete or clear your existing cart first.'
                : 'No verified workshop in your pickup area currently provides this fixed-price package.';
            return ['ok' => false, 'status' => 422, 'error_key' => 'cart', 'message' => $msg];
        }

        $publishedService = null;
        if (empty($validated['package_id'])) {
            $publishedService = $this->findPublishedFixedService($shop, (string) $validated['service_name']);
            if (!$publishedService) {
                return [
                    'ok' => false,
                    'status' => 422,
                    'error_key' => 'cart',
                    'message' => 'This service is not offered at a fixed price by this workshop. Please request a custom quote instead.',
                ];
            }
        }

        if ($explicitShopId && session('cart_shop_id') && (int) session('cart_shop_id') !== $explicitShopId && empty($validated['package_id'])) {
            $cart = [];
        }

        $this->persistServiceCartShopSession($shop, $explicitShopId, !empty($validated['service_name']) && empty($validated['package_id']));
        $cart = !empty($validated['package_id'])
            ? $this->upsertPackageCartItem($cart, (int) $validated['package_id'], $quantity, $shop)
            : $this->upsertShopServiceCartItem($cart, $publishedService, $quantity, $shop);

        $cart = $this->refreshServiceCartItemPrices($cart, $shop);
        session()->put('cart', $cart);
        $this->syncDatabaseCart($request->user(), $shop, $cart);

        return [
            'ok' => true,
            'message' => $shop ? "Service added to cart — {$shop->name}" : 'Service added to cart',
            'cart_count' => count($cart),
            'shop_id' => $shop?->id,
            'shop_name' => $shop?->name,
        ];
    }

    public function addSparePartToCart(Request $request, array $validated): array
    {
        /** @var SparePartListing $listing */
        $listing = SparePartListing::with(['shop.vendorProfile', 'vendorProfile', 'warrantyCoverage'])
            ->where('is_active', true)
            ->findOrFail((int) $validated['spare_part_id']);

        $shop = $listing->shop;
        if (!$shop || !$shop->is_active) {
            return ['ok' => false, 'status' => 422, 'error_key' => 'cart', 'message' => 'This seller workshop is currently unavailable.', 'with_input' => false];
        }

        if ($this->isVendorSelfPurchase($request->user(), $shop)) {
            return [
                'ok' => false,
                'status' => 422,
                'error_key' => null,
                'flash_error' => 'You cannot order spare parts from your own workshop listing. Please select another competing seller.',
                'message' => 'You cannot order spare parts from your own workshop listing. Please select another competing seller.',
                'with_input' => false,
            ];
        }

        $selectedSpec = null;
        if ($listing->has_specs) {
            $selectedSpec = $listing->resolveSpecOption(trim((string) ($validated['spec_code'] ?? '')));
            if (!$selectedSpec) {
                $label = $listing->spec_label ?: 'Quality';
                return ['ok' => false, 'status' => 422, 'error_key' => 'spec_code', 'message' => "Please choose a {$label} option before ordering.", 'with_input' => true];
            }
        }

        $availStock = $listing->availableStock($selectedSpec['code'] ?? null);
        $requestedQty = max(1, (int) ($validated['quantity'] ?? 1));
        if ($availStock <= 0) {
            $msg = "'{$listing->title}' is currently out of stock.";
            return ['ok' => false, 'status' => 422, 'error_key' => 'stock', 'flash_error' => $msg, 'message' => $msg, 'with_input' => false];
        }

        $cart = session()->get('cart', []);
        if ((session('cart_shop_id') && (int) session('cart_shop_id') !== (int) $shop->id) || (!empty($cart) && !$this->cartHasSpareParts($cart))) {
            $cart = [];
        }

        session()->put('cart_shop_id', $shop->id);
        session()->put('cart_shop_locked', true);
        session()->put('cart_shop_manual', true);

        $itemKey = 'sp_' . $listing->id . ($selectedSpec ? ('_' . $selectedSpec['code']) : '');
        $existingQty = isset($cart[$itemKey]) && !$request->boolean('buy_now') ? (int) $cart[$itemKey]['quantity'] : 0;
        $finalQty = $existingQty + $requestedQty;
        if ($finalQty > $availStock) {
            $msg = "Only {$availStock} unit(s) of '{$listing->title}' currently remain in stock.";
            return ['ok' => false, 'status' => 422, 'error_key' => 'quantity', 'flash_error' => $msg, 'message' => $msg, 'with_input' => true];
        }

        $installCheck = $this->validateSparePartInstallationChoice($request, $listing, $shop, $finalQty);
        if (!$installCheck['ok']) {
            return $installCheck;
        }

        $breakdown = $listing->calculatePricingBreakdown($finalQty, $selectedSpec['code'] ?? null);
        $cart[$itemKey] = $this->buildSparePartCartItem(
            $itemKey,
            $listing,
            $shop,
            $selectedSpec,
            $breakdown,
            $availStock,
            $finalQty,
            $installCheck['include_installation'],
            $request->user()
        );

        session()->put('cart', $cart);
        $this->syncDatabaseCart($request->user(), $shop, $cart);

        $wholesaleNote = $breakdown['is_wholesale_applied']
            ? ' (Wholesale ' . rtrim(rtrim(number_format($breakdown['wholesale_discount_pct'], 2), '0'), '.') . '% discount applied!)'
            : '';

        return [
            'ok' => true,
            'message' => "Added {$finalQty} × {$cart[$itemKey]['title']} from {$shop->name}{$wholesaleNote}",
            'cart_count' => count($cart),
            'shop_id' => $shop->id,
            'shop_name' => $shop->name,
            'item' => $cart[$itemKey],
        ];
    }

    public function selectCartShop(Request $request, int $shopId): array
    {
        $shop = RepairShop::where('is_active', true)->where('is_public', true)->findOrFail($shopId);
        $customerLocation = $this->resolveCustomerLocation($request);
        $customerCity = $customerLocation['city'] ?? null;

        if (!empty($customerCity) && !empty($shop->city) && strcasecmp((string) $shop->city, (string) $customerCity) !== 0) {
            return [
                'ok' => false,
                'warning' => "Please select a workshop within {$customerCity} for doorstep pickup, or update your pickup location first.",
            ];
        }

        $cart = session()->get('cart', []);
        $requiredPackageIds = $this->extractRequiredPackageIds($cart);
        if (!empty($requiredPackageIds) && $this->isStrictPackageCapabilityActive() && !$this->shopSupportsPackages($shop, $requiredPackageIds)) {
            return [
                'ok' => false,
                'warning' => "{$shop->name} does not offer all fixed-price packages currently in your cart.",
            ];
        }

        $cart = $this->refreshServiceCartItemPrices($cart, $shop);
        session()->put('cart', $cart);
        session()->put('cart_shop_id', $shop->id);
        session()->put('cart_shop_manual', true);
        $this->syncDatabaseCart($request->user(), $shop, $cart);

        $locationTag = $shop->display_branch_tag
            ? " [{$shop->display_branch_tag}]"
            : ($shop->area ? " ({$shop->area})" : '');

        return [
            'ok' => true,
            'success' => "Workshop updated to {$shop->name}{$locationTag}.",
        ];
    }

    public function removeFromCart(Request $request, string $packageId): array
    {
        $cart = session()->get('cart', []);
        if (isset($cart[$packageId])) {
            unset($cart[$packageId]);
            session()->put('cart', $cart);
        }

        if (empty($cart)) {
            session()->forget(['cart_shop_id', 'cart_shop_locked', 'cart_shop_manual']);
        }

        $targetShop = empty($cart) ? null : $this->resolveTargetShop(null, $request);
        $this->syncDatabaseCart($request->user(), $targetShop, $cart);

        $subtotal = $this->calculateCartItemsSubtotal($cart);
        $customerLocation = $this->resolveCustomerLocation($request);

        return [
            'success' => true,
            'message' => 'Service removed from cart',
            'cart_count' => count($cart),
            'subtotal' => $subtotal,
            'commission_rate_pct' => ServicePackageController::resolveCommissionRatePct($targetShop, $customerLocation, $cart),
            'service_charge' => ServicePackageController::calculateServiceCharge($subtotal, $targetShop, $customerLocation, $cart),
        ];
    }

    public function updateCartQuantity(Request $request, string $packageId): array
    {
        $cart = session()->get('cart', []);
        $isSpareItem = isset($cart[$packageId]) && (($cart[$packageId]['source'] ?? '') === 'SPARE_PART');
        $spListing = null;
        $maxAllowed = 10;

        if ($isSpareItem) {
            $spListing = !empty($cart[$packageId]['spare_part_id'])
                ? SparePartListing::with('shop')->find((int) $cart[$packageId]['spare_part_id'])
                : null;
            $maxAllowed = $spListing ? $spListing->availableStock($cart[$packageId]['spec_code'] ?? null) : 0;
            if ($maxAllowed <= 0) {
                return ['ok' => false, 'status' => 422, 'message' => 'This spare part is currently out of stock.'];
            }
            $cart[$packageId]['max_stock'] = $maxAllowed;
        }

        $validated = $request->validate(['quantity' => "required|integer|min:1|max:{$maxAllowed}"]);

        if (isset($cart[$packageId])) {
            $newQty = (int) $validated['quantity'];
            $cart[$packageId]['quantity'] = $newQty;
            if ($isSpareItem && $spListing) {
                $cart[$packageId] = $this->applyBreakdownToCartItem($cart[$packageId], $spListing);
                $cart[$packageId] = $this->hydrateSparePartCartInstallationMeta($cart[$packageId], $spListing, $request->user());
            }
            session()->put('cart', $cart);
            $this->syncDatabaseCart($request->user(), $this->resolveTargetShop(null, $request), $cart);
        }

        $subtotal = $this->calculateCartItemsSubtotal($cart);
        $activeShop = $this->resolveTargetShop(null, $request);
        $customerLocation = $this->resolveCustomerLocation($request);

        return [
            'ok' => true,
            'success' => true,
            'message' => 'Cart quantity updated',
            'cart_count' => count($cart),
            'subtotal' => $subtotal,
            'commission_rate_pct' => ServicePackageController::resolveCommissionRatePct($activeShop, $customerLocation, $cart),
            'service_charge' => ServicePackageController::calculateServiceCharge($subtotal, $activeShop, $customerLocation, $cart),
            'item' => $cart[$packageId] ?? null,
        ];
    }

    public function toggleCartInstallation(Request $request, string $packageId): array
    {
        $cart = session()->get('cart', []);
        if (!isset($cart[$packageId]) || ($cart[$packageId]['source'] ?? '') !== 'SPARE_PART') {
            return ['ok' => false, 'status' => 404, 'error_key' => null, 'message' => 'Spare part cart item not found.'];
        }

        $validated = $request->validate(['include_installation' => 'required|boolean']);
        $wantsInstall = (bool) $validated['include_installation'];

        $spListing = !empty($cart[$packageId]['spare_part_id'])
            ? SparePartListing::with(['shop.vendorProfile', 'shop.servicePackages', 'shop.services'])->find((int) $cart[$packageId]['spare_part_id'])
            : null;
        $qty = max(1, (int) ($cart[$packageId]['quantity'] ?? 1));

        if ($wantsInstall) {
            if ($request->user()?->role === 'vendor') {
                return ['ok' => false, 'status' => 422, 'error_key' => 'include_installation', 'message' => 'Workshop installation is available for customer retail orders only.'];
            }
            if (!$spListing || !$spListing->isEligibleForInstallation()) {
                return ['ok' => false, 'status' => 422, 'error_key' => 'include_installation', 'message' => 'Workshop installation is not available for this spare part.'];
            }
            $maxInstallQty = $spListing->maxInstallationQuantity();
            if ($qty > $maxInstallQty) {
                return ['ok' => false, 'status' => 422, 'error_key' => 'include_installation', 'message' => "Workshop installation is limited to non-bulk orders of 1–{$maxInstallQty} units."];
            }
        }

        $cart[$packageId]['include_installation'] = $wantsInstall;
        $cart[$packageId] = $this->hydrateSparePartCartInstallationMeta($cart[$packageId], $spListing, $request->user());
        session()->put('cart', $cart);

        $activeShop = $this->resolveTargetShop(null, $request);
        $this->syncDatabaseCart($request->user(), $activeShop, $cart);

        $engineCart = OrderPricingEngine::calculateCartBreakdown(
            $cart,
            $activeShop,
            $this->resolveCustomerLocation($request),
            ['delivery_type' => 'REGULAR'],
            session('cart_voucher_code'),
            $request->user(),
            null,
            false,
            false
        );

        return [
            'ok' => true,
            'wants_install' => $wantsInstall,
            'item' => $cart[$packageId],
            'breakdown' => $engineCart,
        ];
    }

    public function applyVoucher(Request $request, array $validated): array
    {
        $cart = session()->get('cart', []);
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
            return ['ok' => false, 'message' => $eval['error'] ?: 'Invalid voucher code.'];
        }

        session()->put('cart_voucher_code', $eval['code']);

        return [
            'ok' => true,
            'eval' => $eval,
        ];
    }

    private function requestHasLocationFields(Request $request): bool
    {
        return $request->filled('customer_lat')
            || $request->filled('lat')
            || $request->filled('customer_city')
            || $request->filled('city')
            || $request->filled('customer_area')
            || $request->filled('area');
    }

    private function buildLocationPayload(?string $rawCity, ?string $rawArea, ?string $rawAddr, ?float $rawLat, ?float $rawLng): array
    {
        $area = trim((string) ($rawArea ?? '')) ?: null;
        $address = trim((string) ($rawAddr ?? '')) ?: null;
        $city = GeolocationService::normalizeCityName($rawCity, $area, $address, $rawLat, $rawLng);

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

    private function resolveShopCoordinates(RepairShop $shop): ?array
    {
        if ($shop->latitude !== null && $shop->longitude !== null) {
            return ['lat' => (float) $shop->latitude, 'lng' => (float) $shop->longitude];
        }
        if (!empty($shop->area)) {
            $areaCoords = GeolocationService::getAreaCoordinates($shop->area);
            if ($areaCoords) {
                return $areaCoords;
            }
        }
        return !empty($shop->city) ? GeolocationService::getAreaCoordinates($shop->city) : null;
    }

    private function attachDistanceToShop(?RepairShop $shop, array $customerLocation): ?RepairShop
    {
        if (!$shop) {
            return null;
        }
        if (!$this->hasValidCoordinates($customerLocation)) {
            $shop->setAttribute('distance_km', null);
            return $shop;
        }
        $coords = $this->resolveShopCoordinates($shop);
        $dist = $coords
            ? round(GeolocationService::calculateDistance((float) $customerLocation['lat'], (float) $customerLocation['lng'], (float) $coords['lat'], (float) $coords['lng']), 2)
            : null;
        $shop->setAttribute('distance_km', $dist);
        return $shop;
    }

    private function hasValidCoordinates(array $customerLocation): bool
    {
        return !empty($customerLocation['has_coordinates'])
            && $customerLocation['lat'] !== null
            && $customerLocation['lng'] !== null;
    }

    private function compareProximityBand(RepairShop $a, RepairShop $b, bool $hasCoords): int
    {
        if (!$hasCoords || $a->distance_km === null || $b->distance_km === null) {
            return 0;
        }
        $bandA = (int) floor(round((float) $a->distance_km, 1) / ServicePackageController::PROXIMITY_BAND_KM);
        $bandB = (int) floor(round((float) $b->distance_km, 1) / ServicePackageController::PROXIMITY_BAND_KM);
        return $bandA <=> $bandB;
    }

    private function pickTierOneRatedWorkshop(Collection $eligible): ?RepairShop
    {
        $rated = $eligible->filter(fn (RepairShop $s) => (float) $s->rating > 0 && $s->distance_km !== null);
        $quality = $rated->filter(fn (RepairShop $s) => (float) $s->rating >= 3.5);
        $pool = ($quality->isNotEmpty() ? $quality : $rated)->all();
        if (empty($pool)) {
            return null;
        }

        usort($pool, function (RepairShop $a, RepairShop $b) {
            return $this->compareProximityBand($a, $b, true)
                ?: ((float) $b->rating <=> (float) $a->rating)
                ?: (((int) $b->is_featured) <=> ((int) $a->is_featured))
                ?: (((int) $b->review_count) <=> ((int) $a->review_count))
                ?: ((float) $a->distance_km <=> (float) $b->distance_km);
        });

        return $pool[0];
    }

    private function pickTierTwoFeaturedWorkshop(Collection $eligible, bool $hasCoords): ?RepairShop
    {
        $featured = $eligible->filter(fn (RepairShop $s) => (bool) $s->is_featured)->all();
        if (empty($featured)) {
            return null;
        }

        usort($featured, function (RepairShop $a, RepairShop $b) use ($hasCoords) {
            $cmp = $this->compareProximityBand($a, $b, $hasCoords)
                ?: ((float) $b->rating <=> (float) $a->rating)
                ?: (((int) $b->review_count) <=> ((int) $a->review_count));
            if ($cmp !== 0) {
                return $cmp;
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

        return $featured[0];
    }

    private function pickTierThreeFallbackWorkshop(Collection $eligible, bool $hasCoords): ?RepairShop
    {
        $pool = $eligible->all();
        usort($pool, function (RepairShop $a, RepairShop $b) use ($hasCoords) {
            $hasRatingCmp = ((float) $b->rating > 0 ? 1 : 0) <=> ((float) $a->rating > 0 ? 1 : 0);
            $cmp = $hasRatingCmp
                ?: $this->compareProximityBand($a, $b, $hasCoords)
                ?: ((float) $b->rating <=> (float) $a->rating)
                ?: (((int) $b->review_count) <=> ((int) $a->review_count));
            if ($cmp !== 0) {
                return $cmp;
            }
            if ($hasCoords && $a->distance_km !== null && $b->distance_km !== null) {
                return (float) $a->distance_km <=> (float) $b->distance_km;
            }
            return $a->id <=> $b->id;
        });

        return $pool[0] ?? null;
    }

    private function applyDisabledInstallationMeta(array $item, string $baseTitle, float $partUnitPrice): array
    {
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

    private function applyBreakdownToCartItem(array $item, SparePartListing $listing): array
    {
        $b = $listing->calculatePricingBreakdown((int) ($item['quantity'] ?? 1), $item['spec_code'] ?? null);
        $item['part_unit_price'] = (float) $b['effective_unit_price'];
        $item['normal_unit_price'] = (float) $b['normal_unit_price'];
        $item['raw_unit_price'] = (float) $b['raw_unit_price'];
        $item['has_active_offer'] = (bool) $b['has_active_offer'];
        $item['wholesale_discount_pct'] = (float) $b['wholesale_discount_pct'];
        $item['wholesale_savings'] = (float) $b['wholesale_savings'];
        return $item;
    }

    private function findActiveShopService(RepairShop $shop, array $item): ?ShopService
    {
        if (!empty($item['shop_service_id'])) {
            $svc = ShopService::where('shop_id', $shop->id)
                ->where('id', (int) $item['shop_service_id'])
                ->where('is_active', true)
                ->first();
            if ($svc) {
                return $svc;
            }
        }
        if (!empty($item['title'])) {
            return ShopService::where('shop_id', $shop->id)
                ->where('is_active', true)
                ->whereRaw('LOWER(name) = ?', [mb_strtolower(trim((string) $item['title']))])
                ->first();
        }
        return null;
    }

    private function buildCatalogQuery(Request $request, bool $dealsOnly, bool $hasPivotDealCols, string $sort)
    {
        $query = ServicePackage::query()->where('is_active', true);

        if ($request->filled('category')) {
            $query->where('device_category', $request->input('category'));
        }
        if ($request->filled('max_price')) {
            $query->where('fixed_price', '<=', (float) $request->input('max_price'));
        }
        if ($dealsOnly) {
            if ($hasPivotDealCols) {
                $nowFilter = now();
                $query->whereHas('shops', function ($sQ) use ($nowFilter) {
                    $sQ->where('repair_shops.is_active', true)->where('repair_shops.is_public', true);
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
        if ($searchRelevanceOrder !== null && ($sort === 'popular' || !($searchRelevanceOrder['all_matched'] ?? true))) {
            $query->orderByRaw($searchRelevanceOrder['sql'], $searchRelevanceOrder['bindings']);
        }

        match ($sort) {
            'price_low' => $query->orderBy('fixed_price', 'asc'),
            'price_high' => $query->orderBy('fixed_price', 'desc'),
            default => $query->orderBy('is_popular', 'desc')->orderBy('order_count', 'desc'),
        };

        return $query;
    }

    private function resolvePackageShopsAndDeals(
        Collection $packages,
        array $allSortedLocal,
        Collection $verifiedShops,
        ?RepairShop $activeShop,
        bool $hasPivotDealCols
    ): array {
        $packageShopsMap = [];
        $pivotDealMap = [];
        $pkgIds = $packages->pluck('id')->map(fn ($id) => (int) $id)->all();
        if (empty($pkgIds)) {
            return [$packageShopsMap, $pivotDealMap];
        }

        $selectCols = $hasPivotDealCols
            ? ['repair_shop_id', 'service_package_id', 'deal_enabled', 'deal_price', 'deal_discount_pct', 'deal_starts_at', 'deal_ends_at']
            : ['repair_shop_id', 'service_package_id'];
        $localShopIds = array_values(array_unique(array_map(fn (RepairShop $s) => (int) $s->id, $allSortedLocal)));
        if ($activeShop && !in_array((int) $activeShop->id, $localShopIds, true)) {
            $localShopIds[] = (int) $activeShop->id;
        }
        $fetchPivot = function () use ($pkgIds, $localShopIds, $selectCols) {
            $q = DB::table('repair_shop_service_package')->whereIn('service_package_id', $pkgIds);
            if (!empty($localShopIds)) {
                $q->whereIn('repair_shop_id', $localShopIds);
            }
            return $q->get($selectCols);
        };
        if (!app()->environment('testing')) {
            $ver = (string) Cache::get('meramot.pkg_catalog.ver', '1');
            $pivotKey = 'meramot.pkg_pivot.v1.' . $ver . '.' . md5(json_encode([$pkgIds, $localShopIds, $hasPivotDealCols]));
            $pivotRows = Cache::remember($pivotKey, 60, $fetchPivot);
        } else {
            $pivotRows = $fetchPivot();
        }

        $pivotByPkg = [];
        foreach ($pivotRows as $row) {
            $pId = (int) $row->service_package_id;
            $sId = (int) $row->repair_shop_id;
            $pivotByPkg[$pId][$sId] = true;
            $pivotDealMap[$pId][$sId] = $row;
        }

        $strictMode = $this->isStrictPackageCapabilityActive();
        foreach ($pkgIds as $pkgId) {
            if ($strictMode) {
                $allowedShopIds = $pivotByPkg[$pkgId] ?? [];
                $matched = array_values(array_filter($allSortedLocal, fn (RepairShop $s) => isset($allowedShopIds[(int) $s->id])));
                $col = collect(array_slice($matched, 0, 15));
                if ($activeShop && isset($allowedShopIds[(int) $activeShop->id]) && !$col->contains('id', $activeShop->id)) {
                    $col->prepend($activeShop);
                }
                $packageShopsMap[$pkgId] = $col;
            } else {
                $packageShopsMap[$pkgId] = $verifiedShops;
            }
        }

        return [$packageShopsMap, $pivotDealMap];
    }

    private function buildShopOptionLabels(Collection $verifiedShops, array $packageShopsMap): array
    {
        $labels = [];
        foreach ($verifiedShops as $vShop) {
            $labels[(int) $vShop->id] = $this->formatShopOptionLabel($vShop);
        }
        foreach ($packageShopsMap as $pkgShopsCol) {
            foreach ($pkgShopsCol as $vShop) {
                $sid = (int) $vShop->id;
                if (!isset($labels[$sid])) {
                    $labels[$sid] = $this->formatShopOptionLabel($vShop);
                }
            }
        }
        return $labels;
    }

    private function formatShopOptionLabel(RepairShop $vShop): string
    {
        $locTag = $vShop->display_branch_tag
            ? ' [' . Str::limit($vShop->display_branch_tag, 18) . ']'
            : ' (' . Str::limit($vShop->area ?: $vShop->city, 18) . ')';
        $ratingTag = (float) $vShop->rating > 0 ? '★' . number_format($vShop->rating, 1) : 'Verified';
        $distTag = isset($vShop->distance_km) ? ' • ' . number_format($vShop->distance_km, 1) . ' km' : '';
        return Str::limit($vShop->name, 26) . $locTag . ' • ' . $ratingTag . $distTag;
    }

    private function hydrateCatalogPackagePricing(
        Collection $packages,
        array $packageShopsMap,
        array $pivotDealMap,
        Collection $verifiedShops,
        array $shopOptionLabels,
        array $customerLocation,
        ?RepairShop $activeShop,
        bool $dealsOnly
    ): array {
        $nowDeals = now();
        $packageShopPricingMap = [];
        $packageShopOptionLabels = [];

        foreach ($packages as $pkg) {
            $pkgId = (int) $pkg->id;
            $pkgShops = $packageShopsMap[$pkgId] ?? $verifiedShops;
            $bestDealState = null;
            $bestDealShop = null;
            $activeDealShopCount = 0;

            foreach ($pkgShops as $vShop) {
                $sid = (int) $vShop->id;
                $dealState = ServicePackage::resolvePivotDealState((float) $pkg->fixed_price, $pivotDealMap[$pkgId][$sid] ?? null, $nowDeals);
                $pricingRow = $this->computePackageShopPricingRow($dealState, $vShop, $customerLocation);
                $packageShopPricingMap[$pkgId][$sid] = $pricingRow;

                $baseLabel = $shopOptionLabels[$sid] ?? $this->formatShopOptionLabel($vShop);
                $packageShopOptionLabels[$pkgId][$sid] = $dealState['is_deal_active']
                    ? ($baseLabel . ' • Deal ৳' . number_format($pricingRow['effective_price']) . ($dealState['discount_pct'] ? ' (-' . $dealState['discount_pct'] . '%)' : ''))
                    : $baseLabel;

                if ($dealState['is_deal_active']) {
                    $activeDealShopCount++;
                    if ($bestDealState === null || $pricingRow['effective_price'] < (float) $bestDealState['effective_price']) {
                        $bestDealState = $dealState;
                        $bestDealShop = $vShop;
                    }
                }
            }

            $pkgDefaultShop = $activeShop ?: (($dealsOnly && $bestDealShop) ? $bestDealShop : ($pkgShops->first() ?? $verifiedShops->first()));
            $defaultPricing = $pkgDefaultShop ? ($packageShopPricingMap[$pkgId][(int) $pkgDefaultShop->id] ?? null) : null;
            if (!$defaultPricing) {
                $fallbackDeal = $bestDealState ?? ServicePackage::resolvePivotDealState((float) $pkg->fixed_price, null, $nowDeals);
                $defaultPricing = $this->computePackageShopPricingRow($fallbackDeal, $pkgDefaultShop, $customerLocation);
            }

            $this->attachPackagePricingAttributes($pkg, $defaultPricing, $bestDealState, $bestDealShop, $activeDealShopCount, $pkgDefaultShop);
        }

        return [$packageShopPricingMap, $packageShopOptionLabels];
    }

    private function computePackageShopPricingRow(array $dealState, ?RepairShop $shop, array $customerLocation): array
    {
        $eff = (float) $dealState['effective_price'];
        $feePct = ServicePackageController::resolveCommissionRatePct($shop, $customerLocation, [
            ['item_type' => 'service_package', 'price' => $eff, 'quantity' => 1],
        ]);
        $platformFee = round($eff * ($feePct / 100.0), 2);
        $logistics = ($shop && !$shop->supportsInShopRepair() && $shop->supportsCourierPickup())
            ? (OrderPricingEngine::REPAIR_REGULAR_LEG_FEE * 2)
            : 0.00;

        return [
            'effective_price' => $eff,
            'normal_price' => (float) $dealState['normal_price'],
            'has_deal' => (bool) $dealState['is_deal_active'],
            'discount_pct' => $dealState['discount_pct'],
            'window_label' => $dealState['window_label'],
            'platform_fee' => $platformFee,
            'logistics' => $logistics,
            'subtotal' => round($eff + $platformFee + $logistics, 2),
        ];
    }

    private function attachPackagePricingAttributes(
        ServicePackage $pkg,
        array $defaultPricing,
        ?array $bestDealState,
        ?RepairShop $bestDealShop,
        int $activeDealShopCount,
        ?RepairShop $pkgDefaultShop
    ): void {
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
    }

    private function formatAppliedVoucherMeta(array $voucherEval): ?array
    {
        if (empty($voucherEval['valid'])) {
            return null;
        }
        return [
            'code' => $voucherEval['code'],
            'label' => $voucherEval['label'],
            'discount' => $voucherEval['discount'],
            'discount_type' => $voucherEval['discount_type'],
            'discount_value' => $voucherEval['discount_value'],
            'max_discount_amount' => $voucherEval['max_discount_amount'],
            'min_order_amount' => $voucherEval['min_order_amount'],
            'required_payment_method' => $voucherEval['required_payment_method'],
        ];
    }

    private function calculateCartItemsSubtotal(array $cart): float
    {
        return array_reduce($cart, fn ($sum, $item) => $sum + ((float) $item['price'] * (int) $item['quantity']), 0.0);
    }

    private function validateServiceCartShopAndPackage(?int $explicitShopId, ?int $addingPackageId, array $cart): ?string
    {
        if (!$addingPackageId) {
            return null;
        }

        if ($explicitShopId) {
            $requestedShop = RepairShop::where('is_active', true)->where('is_public', true)->find($explicitShopId);
            if ($requestedShop && $requestedShop->isPureSparePartsWholesaler()) {
                return "{$requestedShop->name} operates exclusively as a Spare Parts Store and does not accept repair bookings.";
            }
            if ($this->isStrictPackageCapabilityActive() && (!$requestedShop || !$this->shopSupportsPackages($requestedShop, [$addingPackageId]))) {
                return 'This workshop does not offer the selected fixed-price package.';
            }
        }

        return null;
    }

    private function findPublishedFixedService(?RepairShop $shop, string $serviceName): ?ShopService
    {
        if (!$shop) {
            return null;
        }
        return ShopService::where('shop_id', $shop->id)
            ->where('is_active', true)
            ->whereNotNull('base_price')
            ->where('base_price', '>', 0)
            ->whereRaw('LOWER(name) = ?', [mb_strtolower(trim($serviceName))])
            ->first();
    }

    private function persistServiceCartShopSession(?RepairShop $shop, ?int $explicitShopId, bool $isShopService): void
    {
        if (!$shop) {
            session()->forget(['cart_shop_id', 'cart_shop_locked', 'cart_shop_manual']);
            return;
        }
        session()->put('cart_shop_id', $shop->id);
        session()->put('cart_shop_locked', $isShopService);
        if ($explicitShopId !== null) {
            session()->put('cart_shop_manual', true);
        } elseif (!session()->has('cart_shop_manual')) {
            session()->put('cart_shop_manual', false);
        }
    }

    private function upsertPackageCartItem(array $cart, int $packageId, int $quantity, ?RepairShop $shop): array
    {
        $package = ServicePackage::findOrFail($packageId);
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

        return $cart;
    }

    private function upsertShopServiceCartItem(array $cart, ShopService $publishedService, int $quantity, ?RepairShop $shop): array
    {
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

        return $cart;
    }

    private function isVendorSelfPurchase(?User $buyer, RepairShop $shop): bool
    {
        if (!$buyer || $buyer->role !== 'vendor') {
            return false;
        }
        $ownedProfileId = VendorProfile::where('user_id', $buyer->id)->value('id');
        return ($ownedProfileId && (int) $shop->vendor_profile_id === (int) $ownedProfileId)
            || ($shop->vendorProfile && (int) $shop->vendorProfile->user_id === (int) $buyer->id);
    }

    private function validateSparePartInstallationChoice(Request $request, SparePartListing $listing, RepairShop $shop, int $finalQty): array
    {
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
            return ['ok' => false, 'status' => 422, 'error_key' => 'include_installation', 'message' => $msg, 'with_input' => true];
        }

        if ($wantInstallation && $finalQty > $maxInstallQty) {
            $msg = "Certified workshop installation is capped at {$maxInstallQty} retail units per order. Please uncheck installation for bulk/wholesale quantities ({$finalQty} units).";
            return ['ok' => false, 'status' => 422, 'error_key' => 'include_installation', 'message' => $msg, 'with_input' => true];
        }

        return [
            'ok' => true,
            'include_installation' => $wantInstallation && $supportsInstall && $finalQty <= $maxInstallQty,
        ];
    }

    private function buildSparePartCartItem(
        string $itemKey,
        SparePartListing $listing,
        RepairShop $shop,
        ?array $selectedSpec,
        array $breakdown,
        int $maxStock,
        int $finalQty,
        bool $includeInstallation,
        ?User $buyer
    ): array {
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

        return $this->hydrateSparePartCartInstallationMeta([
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
        ], $listing, $buyer);
    }
}
