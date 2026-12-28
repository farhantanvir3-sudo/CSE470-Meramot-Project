<?php

namespace App\Services;

use App\Http\Controllers\SparePartController;
use App\Models\RepairShop;
use App\Models\ServicePackage;
use App\Models\ShopReview;
use App\Models\SparePartListing;
use App\Models\SparePartWarranty;
use App\Models\VendorProfile;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * CSE470 Week 4 (MVC / Layered SoC) & Week 8 (Extract Class):
 * Owns spare-part vendor payload validation/normalization (preserving SEC-02
 * image_url and guessExtension() hardening), customer location sync, and
 * marketplace catalog/detail/suggest query assembly extracted from SparePartController.
 */
class SparePartPayloadNormalizer
{
    private const QUICK_LOCATIONS = [
        ['city' => 'Dhaka', 'area' => 'Banani', 'label' => 'Banani, Dhaka', 'lat' => 23.7937, 'lng' => 90.4066],
        ['city' => 'Dhaka', 'area' => 'Uttara', 'label' => 'Uttara, Dhaka', 'lat' => 23.8759, 'lng' => 90.3795],
        ['city' => 'Dhaka', 'area' => 'Dhanmondi', 'label' => 'Dhanmondi, Dhaka', 'lat' => 23.7461, 'lng' => 90.3742],
        ['city' => 'Chattogram', 'area' => 'Agrabad', 'label' => 'Agrabad, Chattogram', 'lat' => 22.3264, 'lng' => 91.8155],
        ['city' => 'Sylhet', 'area' => 'Zindabazar', 'label' => 'Zindabazar, Sylhet', 'lat' => 24.8949, 'lng' => 91.8687],
        ['city' => 'Rajshahi', 'area' => 'Shaheb Bazar', 'label' => 'Shaheb Bazar, Rajshahi', 'lat' => 24.3653, 'lng' => 88.6003],
        ['city' => 'Khulna', 'area' => 'Shib Bari', 'label' => 'Shib Bari, Khulna', 'lat' => 22.8206, 'lng' => 89.5535],
        ['city' => 'Gazipur', 'area' => 'Joydebpur', 'label' => 'Joydebpur, Gazipur', 'lat' => 23.9999, 'lng' => 90.4203],
    ];

    public function buildIndexViewData(Request $request): array
    {
        $customerLocation = $this->resolveAndSyncCustomerLocation($request);
        $rawSearch = trim((string) $request->input('q', ''));
        if ($rawSearch !== '' && $request->query('src') !== 'smart') {
            RecentSearchService::record($request, $rawSearch, 'spare-parts');
        }

        $compute = function () use ($request, $customerLocation): array {
        $isPg = DB::connection()->getDriverName() === 'pgsql';
        $subCategoryCaseSql = SparePartCatalogClassifier::subCategorySqlCase($isPg);

        $query = SparePartListing::query()
            ->select('spare_part_listings.*')
            ->join('repair_shops', 'repair_shops.id', '=', 'spare_part_listings.shop_id')
            ->leftJoin('vendor_profiles', 'vendor_profiles.id', '=', 'repair_shops.vendor_profile_id')
            ->where('spare_part_listings.is_active', true)
            ->where('repair_shops.is_active', true);

        $filters = $this->applyIndexFilters($request, $query, $customerLocation, $subCategoryCaseSql, $isPg);
        $distinctProductCount = $this->resolveDistinctProductCount($request, $query, $filters);

        $sortContext = $this->applyIndexSortOrder(
            $request,
            $query,
            $filters['search'],
            $filters['selectedGroup'],
            $filters['searchRelevanceOrder'],
            (float) ($customerLocation['lat'] ?? 23.7937),
            (float) ($customerLocation['lng'] ?? 90.4066),
            $isPg
        );

        $perPage = $this->resolvePerPage($request);
        $isUnfiltered = $filters['search'] === ''
            && $filters['selectedCategory'] === 'All'
            && $filters['selectedSubCategory'] === ''
            && $filters['selectedBrand'] === 'All'
            && $filters['selectedGroup'] === ''
            && !$filters['wholesaleOnly']
            && !$filters['specsOnly']
            && !$filters['localOnly']
            && !$filters['onSaleOnly']
            && !$filters['withInstallationOnly'];

        $eagerLoads = [
            'shop:id,vendor_profile_id,name,slug,city,area,branch_name,is_branch,latitude,longitude,rating,review_count,categories,specialties,supports_onsite_repair,supports_pickup,free_delivery,is_active,is_public,part_installation_rates',
            'shop.vendorProfile:id,commission_rate,provides_fixed_packages,verification_status',
            'vendorProfile:id,commission_rate,provides_fixed_packages,verification_status',
        ];

        if (!app()->environment('testing') && $isUnfiltered) {
            $page = max(1, (int) $request->input('page', 1));
            $totalCount = (int) Cache::remember(
                "meramot.sp_total_count.v1.{$filters['deviceType']}",
                120,
                fn () => (clone $query)->count('spare_part_listings.id')
            );
            $items = $query->with($eagerLoads)->forPage($page, $perPage)->get();
            $listings = new \Illuminate\Pagination\LengthAwarePaginator(
                $items,
                $totalCount,
                $perPage,
                $page,
                ['path' => $request->url(), 'query' => $request->query()]
            );
        } else {
            $listings = $query->with($eagerLoads)->paginate($perPage)->withQueryString();
        }
        $this->enrichPageListingsWithBenchmarks(
            $listings->getCollection(),
            $customerLocation,
            $sortContext['showBestDealContext'],
            $sortContext['isPriceLowSort']
        );

        [$directoryTree, $categoryBrandTree] = SparePartCatalogClassifier::buildDirectoryTree(
            $filters['deviceType'],
            $subCategoryCaseSql
        );

        $activeCategories = match ($filters['deviceType']) {
            'pc' => SparePartController::PC_CATEGORIES,
            'mobile' => SparePartController::MOBILE_CATEGORIES,
            'others' => SparePartController::OTHER_CATEGORIES,
            default => SparePartController::PART_CATEGORIES,
        };

        $altCategorySuggestion = $filters['search'] !== ''
            ? MarketplaceSearchEngine::resolveAlternateCategorySuggestion('spare-parts', $filters['search'], [
                'lat' => $request->input('lat'),
                'lng' => $request->input('lng'),
            ])
            : null;

        return [
            'listings' => $listings,
            'totalListingsCount' => $listings->total(),
            'distinctProductCount' => $distinctProductCount,
            'customerLocation' => $customerLocation,
            'quickLocations' => self::QUICK_LOCATIONS,
            'partCategories' => $activeCategories,
            'categoryBrandTree' => $categoryBrandTree,
            'directoryTree' => $directoryTree,
            'popularBrands' => SparePartController::POPULAR_BRANDS,
            'deviceType' => $filters['deviceType'],
            'selectedCategory' => $filters['selectedCategory'],
            'selectedSubCategory' => $filters['selectedSubCategory'],
            'selectedSubCategoryLabel' => $filters['selectedSubCategoryLabel'],
            'selectedBrand' => $filters['selectedBrand'],
            'selectedGroup' => $filters['selectedGroup'],
            'sort' => $sortContext['sort'],
            'search' => $filters['search'],
            'hasSearchContext' => $sortContext['hasSearchContext'],
            'hasActiveSearchQuery' => $sortContext['hasActiveSearchQuery'],
            'isPriceLowSort' => $sortContext['isPriceLowSort'],
            'wholesaleOnly' => $filters['wholesaleOnly'],
            'specsOnly' => $filters['specsOnly'],
            'localOnly' => $filters['localOnly'],
            'onSaleOnly' => $filters['onSaleOnly'],
            'withInstallationOnly' => $filters['withInstallationOnly'],
            'altCategorySuggestion' => $altCategorySuggestion,
        ];
        };

        if (app()->environment('testing')) {
            return $compute();
        }

        $ver = Cache::get('meramot.sp_index.ver', '1');
        $keyData = [
            'url' => $request->url(),
            'query' => $request->query(),
            'loc_city' => $customerLocation['city'] ?? null,
            'loc_area' => $customerLocation['area'] ?? null,
            'loc_lat' => $customerLocation['lat'] ?? null,
            'loc_lng' => $customerLocation['lng'] ?? null,
        ];
        $cacheKey = "meramot.sp_index.{$ver}." . md5(json_encode($keyData));

        return Cache::remember($cacheKey, 120, $compute);
    }

    public function buildShowViewData(Request $request, string $slug): array
    {
        $customerLocation = $this->resolveAndSyncCustomerLocation($request);
        $listing = $this->resolveShowListing($slug, $customerLocation);

        $specOptions = $listing->normalizedSpecOptions();
        $requestedSpecCode = trim((string) $request->input('spec', ''));
        $selectedSpec = $requestedSpecCode !== '' ? $listing->resolveSpecOption($requestedSpecCode) : null;

        $competingListings = $this->loadCompetingListings($listing->product_group_key, $customerLocation, $selectedSpec['code'] ?? null);
        $bestDealListing = $competingListings->first();
        $minCompetingLanded = $bestDealListing ? (float) $bestDealListing->landed_quote['landed_total'] : 0.0;

        foreach ($competingListings as $comp) {
            $comp->setAttribute('is_best_deal', SparePartListing::isWithinBestDealWindow((float) $comp->landed_quote['landed_total'], $minCompetingLanded));
        }

        if ($request->boolean('best_deal') && $bestDealListing && $bestDealListing->id !== $listing->id) {
            $listing = $bestDealListing;
            $specOptions = $listing->normalizedSpecOptions();
            $selectedSpec = $requestedSpecCode !== '' ? $listing->resolveSpecOption($requestedSpecCode) : null;
        }

        $activeQuote = $listing->calculateLandedQuote($customerLocation, max(1, (int) $request->input('qty', 1)), $selectedSpec['code'] ?? null);
        $unitQuote = $listing->calculateLandedQuote($customerLocation, 1, $selectedSpec['code'] ?? null);
        $listing->setAttribute('landed_quote', $activeQuote);
        $listing->setAttribute('is_best_deal', $bestDealListing
            ? SparePartListing::isWithinBestDealWindow((float) $unitQuote['landed_total'], $minCompetingLanded)
            : true);

        $previewUnitPrice = $selectedSpec ? (float) $selectedSpec['price'] : $listing->effectiveBasePrice();
        $wholesaleTiers = $listing->wholesaleTiersPreview($previewUnitPrice);
        $relatedListings = $this->loadRelatedListings($listing, $customerLocation);
        $partReviews = $this->loadPartReviews($listing);

        $deviceSegment = in_array($listing->part_category, SparePartController::PC_CATEGORIES, true)
            ? ['key' => 'pc', 'label' => 'Laptop & PC Parts']
            : (in_array($listing->part_category, SparePartController::MOBILE_CATEGORIES, true)
                ? ['key' => 'mobile', 'label' => 'Mobile Parts']
                : ['key' => 'others', 'label' => 'Repair Tools & Soldering']);

        $activeSearchQuery = trim((string) $request->input('q', ''));

        return [
            'listing' => $listing,
            'specOptions' => $specOptions,
            'selectedSpec' => $selectedSpec,
            'wholesaleTiers' => $wholesaleTiers,
            'activeQuote' => $activeQuote,
            'competingListings' => $competingListings,
            'bestDealListing' => $bestDealListing,
            'relatedListings' => $relatedListings,
            'customerLocation' => $customerLocation,
            'quickLocations' => array_slice(self::QUICK_LOCATIONS, 0, 5),
            'commissionRatePct' => $listing->shop?->effectiveCommissionRatePct() ?? VendorProfile::DEFAULT_COMMISSION_RATE,
            'deviceSegment' => $deviceSegment,
            'activeSearchQuery' => $activeSearchQuery,
            'hasActiveSearchQuery' => ($activeSearchQuery !== ''),
            'isPriceLowSort' => in_array(strtolower(trim((string) $request->input('sort', ''))), ['lowest_price', 'price_low', 'best_deal'], true),
            'partReviews' => $partReviews,
        ];
    }

    public function buildTypeaheadSuggestions(Request $request): array
    {
        $raw = trim((string) $request->input('q', ''));
        if (mb_strlen($raw, 'UTF-8') < 2) {
            return ['query' => $raw, 'categories' => [], 'parts' => [], 'shops' => []];
        }

        $compute = function () use ($raw): array {
            $categories = $this->matchDirectorySuggestions($raw);
            [$parts, $allPartsMatched] = $this->fetchPartSuggestions($raw);
            $hasAnyParts = !empty($parts);
            $shops = $this->fetchShopSuggestions($raw);
            $packages = $this->fetchPackageSuggestions($raw);

            if (!$allPartsMatched && (!empty($shops) || !empty($packages))) {
                $parts = [];
            }

            $routingSignals = [
                'has_packages' => !empty($packages),
                'has_shops' => !empty($shops),
                'has_parts' => $hasAnyParts,
            ];
            if (!$hasAnyParts) {
                $routingSignals['has_strict_parts'] = false;
            }

            $routing = MarketplaceSearchEngine::resolveGlobalSearchDestination($raw, $routingSignals);

            $routedCategory = $routing['params']['category'] ?? null;
            if ($routedCategory !== null && empty($shops)) {
                $shops = $this->fetchCategoryRoutedShopSuggestions((string) $routedCategory, trim((string) ($routing['clean_q'] ?? '')));
            }

            return [
                'query' => $raw,
                'primary_section' => $routing['section'],
                'packages' => $packages,
                'categories' => array_slice($categories, 0, 3),
                'parts' => $parts,
                'shops' => $shops,
            ];
        };

        if (app()->environment('testing')) {
            return $compute();
        }

        $cacheKey = 'meramot.suggest.v1.' . md5($request->getSchemeAndHttpHost() . '|' . mb_strtolower($raw, 'UTF-8'));

        return Cache::remember($cacheKey, 90, $compute);
    }

    public function resolveAndSyncCustomerLocation(Request $request): array
    {
        $stored = $request->session()->get('customer_location', [
            'city' => 'Dhaka',
            'area' => 'Banani',
            'address' => 'Banani, Dhaka',
            'lat' => 23.7937,
            'lng' => 90.4066,
        ]);

        $hasExplicitCoords = $request->filled('lat') && $request->filled('lng')
            && is_numeric($request->input('lat')) && is_numeric($request->input('lng'));
        $hasExplicitCity = $request->filled('city') && strcasecmp((string) $request->input('city'), 'All') !== 0;
        $hasExplicitArea = $request->filled('area') && strcasecmp((string) $request->input('area'), 'All') !== 0;

        if (!$hasExplicitCoords && !$hasExplicitCity && !$hasExplicitArea) {
            if (empty($stored['lat']) || empty($stored['lng'])) {
                $coords = GeolocationService::getAreaCoordinates((string) ($stored['area'] ?? $stored['city'] ?? 'Banani'))
                    ?? ['lat' => 23.7937, 'lng' => 90.4066];
                $stored['lat'] = $coords['lat'];
                $stored['lng'] = $coords['lng'];
            }
            return $stored;
        }

        $city = $hasExplicitCity ? trim((string) $request->input('city')) : ($stored['city'] ?? 'Dhaka');
        $area = $hasExplicitArea ? trim((string) $request->input('area')) : ($hasExplicitCity ? '' : ($stored['area'] ?? ''));

        if ($hasExplicitCoords) {
            $lat = (float) $request->input('lat');
            $lng = (float) $request->input('lng');
            if (!$hasExplicitCity) {
                $resolved = BangladeshLocationResolver::resolve($lat, $lng);
                $city = $resolved['city'] ?? $city;
                if (!$hasExplicitArea) {
                    $area = $resolved['area'] ?? '';
                }
            }
        } else {
            $lookup = $area !== '' ? $area : $city;
            $coords = GeolocationService::getAreaCoordinates($lookup)
                ?? GeolocationService::getAreaCoordinates($city)
                ?? ['lat' => 23.7937, 'lng' => 90.4066];
            $lat = (float) $coords['lat'];
            $lng = (float) $coords['lng'];
        }

        $updated = [
            'city' => $city,
            'area' => $area ?: $city,
            'address' => collect([$area, $city])->filter()->unique()->implode(', ') ?: 'Dhaka',
            'lat' => $lat,
            'lng' => $lng,
        ];
        $request->session()->put('customer_location', $updated);

        return $updated;
    }

    public function validateAndNormalize(
        Request $request,
        VendorProfile $vendorProfile,
        ?SparePartListing $existing = null
    ): array {
        $ownedShopIds = $vendorProfile->shops()->pluck('id')->all();
        $validated = $request->validate($this->listingValidationRules($ownedShopIds));

        $hasSpecs = $request->boolean('has_specs');
        [$specOptions, $basePrice, $maxPrice] = $this->normalizeSpecAndBasePricing($validated, $hasSpecs);

        $regularPrice = !empty($validated['regular_price']) && (float) $validated['regular_price'] > $basePrice
            ? round((float) $validated['regular_price'], 2)
            : round($basePrice * 1.15, 2);

        $offerData = $this->normalizeOfferPricing($request, $validated, $hasSpecs, $basePrice, $specOptions);
        $specOptions = $offerData['spec_options'];

        $highlights = $this->normalizeHighlights($request, $validated, $existing);
        $imageUrl = $this->resolveUploadedOrSafeImageUrl($request, $validated, $existing);

        $rawGroupKey = trim((string) ($validated['product_group_key'] ?? ''));
        $groupKey = $rawGroupKey === ''
            ? SparePartListing::canonicalizeGroupKey((string) $validated['title'])
            : Str::slug($rawGroupKey);

        $wholesaleBasePct = round((float) ($validated['wholesale_base_discount_pct'] ?? 5.00), 2);

        return [
            'shop_id' => (int) $validated['shop_id'],
            'product_group_key' => $groupKey ?: Str::slug($validated['title']),
            'sku' => !empty($validated['sku']) ? trim((string) $validated['sku']) : ($existing?->sku ?: ('MRM-SP-' . strtoupper(Str::random(6)))),
            'title' => trim((string) $validated['title']),
            'part_category' => trim((string) $validated['part_category']),
            'brand' => trim((string) $validated['brand']),
            'compatible_model' => !empty($validated['compatible_model']) ? trim((string) $validated['compatible_model']) : trim((string) $validated['title']),
            'condition_label' => !empty($validated['condition_label']) ? trim((string) $validated['condition_label']) : 'Brand New',
            'image_url' => $imageUrl,
            'gallery_urls' => [$imageUrl],
            'highlights' => $highlights,
            'description' => !empty($validated['description'])
                ? trim((string) $validated['description'])
                : ("Replacement {$validated['part_category']} compatible with " . (($validated['compatible_model'] ?? null) ?: $validated['title']) . '.'),
            'has_specs' => $hasSpecs,
            'spec_label' => $hasSpecs ? (trim((string) ($validated['spec_label'] ?? '')) ?: 'Quality') : null,
            'spec_options' => $hasSpecs ? $specOptions : null,
            'base_price' => $offerData['offer_enabled'] && $offerData['offer_price'] ? $offerData['offer_price'] : $basePrice,
            'normal_price' => $basePrice,
            'max_price' => $maxPrice,
            'normal_max_price' => $maxPrice,
            'regular_price' => $regularPrice,
            'offer_enabled' => $offerData['offer_enabled'],
            'offer_price' => $offerData['offer_price'],
            'offer_discount_pct' => $offerData['offer_discount_pct'],
            'offer_starts_at' => $offerData['offer_starts_at'],
            'offer_ends_at' => $offerData['offer_ends_at'],
            'assembly_fee' => isset($validated['assembly_fee']) && $validated['assembly_fee'] !== '' && $validated['assembly_fee'] !== null
                ? round((float) $validated['assembly_fee'], 2)
                : null,
            'warranty_days' => $this->resolveNormalizedWarrantyDays($request, $validated),
            'stock_quantity' => (int) $validated['stock_quantity'],
            'wholesale_enabled' => $request->boolean('wholesale_enabled'),
            'wholesale_min_qty' => max(2, (int) ($validated['wholesale_min_qty'] ?? 100)),
            'wholesale_base_discount_pct' => $wholesaleBasePct,
            'wholesale_step_qty' => max(1, (int) ($validated['wholesale_step_qty'] ?? 100)),
            'wholesale_step_discount_pct' => round((float) ($validated['wholesale_step_discount_pct'] ?? 2.00), 2),
            'wholesale_max_discount_pct' => max($wholesaleBasePct, round((float) ($validated['wholesale_max_discount_pct'] ?? 25.00), 2)),
            'handling_hours' => (int) ($validated['handling_hours'] ?? ($existing?->handling_hours ?? 1)),
        ];
    }

    public function resolveWarrantyConfig(Request $request, bool $hasWarranty): array
    {
        if (!$hasWarranty) {
            return [
                'coverage_type' => SparePartWarranty::COVERAGE_FULL_PROTECTION,
                'covers_replacement' => false,
                'covers_free_repair' => false,
                'covers_refund' => false,
            ];
        }

        $hasExplicitFlags = $request->boolean('warranty_remedies_submitted')
            || $request->has('covers_replacement')
            || $request->has('covers_free_repair')
            || $request->has('covers_refund');

        if ($hasExplicitFlags) {
            $rep = $request->boolean('covers_replacement');
            $fix = $request->boolean('covers_free_repair');
            $ref = $request->boolean('covers_refund');
            $covType = SparePartWarranty::coverageTypeFromFlags($rep, $fix, $ref);
            if ($covType === null) {
                throw ValidationException::withMessages([
                    'warranty_remedies' => ['Select at least one covered remedy (Replacement, Free Repair, or Refund) when setting a warranty window.'],
                ]);
            }
            return [
                'coverage_type' => $covType,
                'covers_replacement' => $rep,
                'covers_free_repair' => $fix,
                'covers_refund' => $ref,
            ];
        }

        $normType = SparePartWarranty::normalizeCoverageType(
            (string) $request->input('warranty_coverage_type', SparePartWarranty::COVERAGE_FULL_PROTECTION)
        );
        $meta = SparePartWarranty::metaForType($normType);

        return [
            'coverage_type' => $normType,
            'covers_replacement' => $meta['covers_replacement'],
            'covers_free_repair' => $meta['covers_free_repair'],
            'covers_refund' => $meta['covers_refund'],
        ];
    }

    public function isSafePartImageUrl(?string $url): bool
    {
        if (!$url) {
            return false;
        }
        $trimmed = trim($url);
        if ($trimmed === '' || preg_match('/[\x00-\x1F\x7F]/', $trimmed)) {
            return false;
        }
        if (preg_match('/^https?:\/\/[^\s]+$/i', $trimmed)) {
            return true;
        }
        if (str_starts_with($trimmed, '/') && !str_starts_with($trimmed, '//') && !str_contains($trimmed, '\\')) {
            return true;
        }
        if (preg_match('/^data:image\/(jpeg|jpg|png|webp|gif|bmp|avif);base64,([A-Za-z0-9+\/=]+)$/i', $trimmed, $m)) {
            return base64_decode($m[2], true) !== false;
        }
        return false;
    }

    public function ensureUniqueSlug(string $baseSlug): string
    {
        $slug = $baseSlug;
        $counter = 2;
        while (SparePartListing::where('slug', $slug)->exists()) {
            $slug = $baseSlug . '-' . $counter;
            $counter++;
        }
        return $slug;
    }

    private function applyIndexFilters(
        Request $request,
        $query,
        array $customerLocation,
        string $subCategoryCaseSql,
        bool $isPg
    ): array {
        $deviceType = strtolower(trim((string) $request->input('device_type', 'all')));
        if ($deviceType === 'tools') {
            $deviceType = 'others';
        }
        match ($deviceType) {
            'pc' => $query->whereIn('spare_part_listings.part_category', SparePartController::PC_CATEGORIES),
            'mobile' => $query->whereIn('spare_part_listings.part_category', SparePartController::MOBILE_CATEGORIES),
            'others' => $query->whereIn('spare_part_listings.part_category', SparePartController::OTHER_CATEGORIES),
            default => $deviceType = 'all',
        };

        $search = trim((string) $request->input('q', ''));
        $searchRelevanceOrder = MarketplaceSearchEngine::applySparePartSearch($query, $search);

        $selectedCategory = trim((string) $request->input('part_category', 'All'));
        if ($selectedCategory !== '' && strcasecmp($selectedCategory, 'All') !== 0) {
            $query->where('spare_part_listings.part_category', $selectedCategory);
        } else {
            $selectedCategory = 'All';
        }

        [$selectedSubCategory, $selectedSubCategoryLabel, $selectedCategory] =
            $this->applySubCategoryFilter($request, $query, $selectedCategory, $subCategoryCaseSql);

        $selectedBrand = trim((string) $request->input('brand', 'All'));
        if ($selectedBrand !== '' && strcasecmp($selectedBrand, 'All') !== 0) {
            strcasecmp($selectedBrand, 'Universal') === 0
                ? $query->whereIn('spare_part_listings.brand', ['Universal', 'PC / Laptop', 'PC Component'])
                : $query->where('spare_part_listings.brand', $selectedBrand);
        } else {
            $selectedBrand = 'All';
        }

        $selectedGroup = trim((string) $request->input('group', ''));
        if ($selectedGroup !== '') {
            $query->where('spare_part_listings.product_group_key', $selectedGroup);
        }
        if ($request->filled('seller_shop_id') && ctype_digit((string) $request->input('seller_shop_id'))) {
            $query->where('spare_part_listings.shop_id', (int) $request->input('seller_shop_id'));
        }

        $wholesaleOnly = $request->boolean('wholesale');
        $specsOnly = $request->boolean('has_specs');
        $localOnly = $request->boolean('local_only');
        $onSaleOnly = $request->boolean('on_sale');
        $withInstallationOnly = $request->boolean('with_installation') || $request->boolean('installation');

        if ($wholesaleOnly) {
            $query->where('spare_part_listings.wholesale_enabled', true);
        }
        if ($specsOnly) {
            $query->where('spare_part_listings.has_specs', true);
        }
        if ($localOnly && !empty($customerLocation['city'])) {
            $query->where('repair_shops.city', $customerLocation['city']);
        }
        if ($onSaleOnly) {
            $isPg ? $query->whereRaw($this->activeOfferSqlCondition()) : $query->where('spare_part_listings.offer_enabled', true);
        }
        if ($withInstallationOnly) {
            $query->whereNotIn('spare_part_listings.part_category', SparePartListing::NON_INSTALLABLE_CATEGORIES);

            if ($isPg) {
                $query->whereRaw(
                    "spare_part_listings.title !~* '(^|[^a-z0-9])(flux|solder|paste|screwdriver|tweezer|tape|glue|adhesive|multimeter|cleaner|isopropyl|mat|charger|power\\s*adapter|wall\\s*adapter)'"
                );
            } else {
                foreach (['flux', 'solder', 'paste', 'screwdriver', 'tweezer', 'tape', 'glue', 'adhesive', 'multimeter', 'cleaner', 'isopropyl', 'mat', 'charger', 'power adapter', 'wall adapter'] as $kw) {
                    $query->whereRaw('LOWER(spare_part_listings.title) NOT LIKE ?', ['%' . $kw . '%']);
                }
            }

            $query->where(function ($shopQ) use ($isPg) {
                $likeOp = $isPg ? 'ILIKE' : 'LIKE';
                $catCol = $isPg ? 'repair_shops.categories::text' : 'repair_shops.categories';
                $shopQ->whereNull('repair_shops.categories')
                    ->orWhereRaw("{$catCol} {$likeOp} ?", ['%IN_SHOP_REPAIR%'])
                    ->orWhereRaw("{$catCol} {$likeOp} ?", ['%COURIER_PICKUP%'])
                    ->orWhere('vendor_profiles.provides_fixed_packages', true)
                    ->orWhereRaw("NOT ({$catCol} {$likeOp} ?)", ['%SPARE_PARTS%']);
            });
        }

        return compact(
            'deviceType',
            'search',
            'searchRelevanceOrder',
            'selectedCategory',
            'selectedSubCategory',
            'selectedSubCategoryLabel',
            'selectedBrand',
            'selectedGroup',
            'wholesaleOnly',
            'specsOnly',
            'localOnly',
            'onSaleOnly',
            'withInstallationOnly'
        );
    }

    private function applySubCategoryFilter(Request $request, $query, string $selectedCategory, string $subCategoryCaseSql): array
    {
        $selectedSubCategory = strtolower(trim((string) $request->input('sub_category', '')));
        if ($selectedSubCategory === '' || $selectedSubCategory === 'all') {
            return ['', null, $selectedCategory];
        }

        $validSubMap = [];
        foreach (SparePartCatalogClassifier::directorySchema() as $rootDef) {
            foreach ($rootDef['categories'] as $catKey => $catMeta) {
                foreach ($catMeta['sub_categories'] as $subKey => $subLabel) {
                    $validSubMap[$subKey] = ['category' => $catKey, 'label' => $subLabel];
                }
            }
        }

        if (!isset($validSubMap[$selectedSubCategory])) {
            return ['', null, $selectedCategory];
        }

        if ($selectedCategory === 'All') {
            $selectedCategory = $validSubMap[$selectedSubCategory]['category'];
            $query->where('spare_part_listings.part_category', $selectedCategory);
        }
        $query->whereRaw("{$subCategoryCaseSql} = ?", [$selectedSubCategory]);

        return [$selectedSubCategory, $validSubMap[$selectedSubCategory]['label'], $selectedCategory];
    }

    private function resolveDistinctProductCount(Request $request, $query, array $filters): int
    {
        $isUnfiltered = ($filters['search'] === ''
            && $filters['deviceType'] === 'all'
            && $filters['selectedCategory'] === 'All'
            && $filters['selectedSubCategory'] === ''
            && $filters['selectedBrand'] === 'All'
            && $filters['selectedGroup'] === ''
            && !$request->filled('seller_shop_id')
            && !$filters['wholesaleOnly']
            && !$filters['specsOnly']
            && !$filters['localOnly']
            && !$filters['onSaleOnly']
            && !$filters['withInstallationOnly']);

        $countDistinct = static fn () => (clone $query)
            ->distinct('spare_part_listings.product_group_key')
            ->count('spare_part_listings.product_group_key');

        return ($isUnfiltered && !app()->environment('testing'))
            ? Cache::remember('meramot.sp_distinct_count.all', 300, $countDistinct)
            : $countDistinct();
    }

    private function applyIndexSortOrder(
        Request $request,
        $query,
        string $search,
        string $selectedGroup,
        ?array $searchRelevanceOrder,
        float $custLat,
        float $custLng,
        bool $isPg
    ): array {
        $hasActiveSearchQuery = ($search !== '');
        $hasSearchContext = ($search !== '' || $selectedGroup !== '');
        $requestedSort = strtolower(trim((string) $request->input('sort', '')));
        $requestedSort = match ($requestedSort) {
            'fastest_delivery' => 'fastest_eta',
            'top_sold' => 'popular',
            'price_low' => 'lowest_price',
            'price_high' => 'highest_price',
            'relevance' => 'best_match',
            default => $requestedSort,
        };

        $allowedSorts = ['best_match', 'best_deal', 'lowest_price', 'highest_price', 'distance', 'fastest_eta', 'popular', 'wholesale', 'alphabetical'];
        $defaultSort = $hasActiveSearchQuery ? 'best_match' : ($hasSearchContext ? 'best_deal' : 'alphabetical');
        $sort = in_array($requestedSort, $allowedSorts, true) ? $requestedSort : $defaultSort;
        $isPriceLowSort = in_array($sort, ['lowest_price', 'best_deal'], true);
        $showBestDealContext = $hasSearchContext || $isPriceLowSort;

        if ($searchRelevanceOrder !== null && ($sort === 'best_match' || !($searchRelevanceOrder['all_matched'] ?? true))) {
            $query->orderByRaw($searchRelevanceOrder['sql'], $searchRelevanceOrder['bindings']);
        }

        if ($isPg) {
            $this->applyPostgresLandedSort($query, $sort, $custLat, $custLng);
        } else {
            $this->applyFallbackSort($query, $sort);
        }

        return compact('sort', 'hasActiveSearchQuery', 'hasSearchContext', 'isPriceLowSort', 'showBestDealContext');
    }

    private function applyPostgresLandedSort($query, string $sort, float $custLat, float $custLng): void
    {
        $distSql = sprintf(
            '(6371.0 * acos(LEAST(1.0, GREATEST(-1.0, cos(radians(%F)) * cos(radians(COALESCE(repair_shops.latitude, 23.8103))) * cos(radians(COALESCE(repair_shops.longitude, 90.4125)) - radians(%F)) + sin(radians(%F)) * sin(radians(COALESCE(repair_shops.latitude, 23.8103)))))))',
            $custLat,
            $custLng,
            $custLat
        );
        $isOfferActiveSql = $this->activeOfferSqlCondition();
        $effectivePriceSql = "(CASE
            WHEN {$isOfferActiveSql} AND spare_part_listings.offer_price IS NOT NULL AND spare_part_listings.offer_price > 0
                THEN spare_part_listings.offer_price
            WHEN {$isOfferActiveSql} AND spare_part_listings.offer_discount_pct IS NOT NULL AND spare_part_listings.offer_discount_pct > 0
                THEN ROUND(COALESCE(spare_part_listings.normal_price, spare_part_listings.base_price) * (1.0 - (spare_part_listings.offer_discount_pct / 100.0)), 2)
            ELSE COALESCE(spare_part_listings.normal_price, spare_part_listings.base_price)
        END)";
        $feeSql = "(CASE WHEN {$distSql} <= 3.5 THEN 50.0 WHEN {$distSql} <= 8.5 THEN 70.0 WHEN {$distSql} <= 18.0 THEN 95.0 WHEN {$distSql} <= 45.0 THEN 130.0 WHEN {$distSql} <= 150.0 THEN 175.0 ELSE 220.0 END)";
        $etaSql = "(GREATEST(15, COALESCE(spare_part_listings.handling_hours, 1) * 30) + CASE WHEN {$distSql} <= 3.5 THEN 35 WHEN {$distSql} <= 8.5 THEN 55 WHEN {$distSql} <= 18.0 THEN 90 WHEN {$distSql} <= 45.0 THEN 210 WHEN {$distSql} <= 150.0 THEN 720 ELSE 1200 END)";
        $platformFeeSql = "ROUND({$effectivePriceSql} * (COALESCE(vendor_profiles.commission_rate, 8.0) / 100.0), 2)";
        $landedSql = "({$effectivePriceSql} + {$feeSql} + {$platformFeeSql})";

        match ($sort) {
            'alphabetical' => $query->orderByRaw('LOWER(TRIM(spare_part_listings.title)) ASC')->orderBy('spare_part_listings.id', 'asc'),
            'highest_price' => $query->orderByRaw("{$landedSql} DESC")->orderBy('spare_part_listings.id', 'asc'),
            'distance' => $query->orderByRaw("{$distSql} ASC")->orderByRaw("{$landedSql} ASC"),
            'fastest_eta' => $query->orderByRaw("{$etaSql} ASC")->orderByRaw("{$landedSql} ASC"),
            'popular' => $query->orderByDesc('spare_part_listings.sold_count')->orderByRaw("{$landedSql} ASC"),
            'wholesale' => $query->orderByDesc('spare_part_listings.wholesale_enabled')->orderByDesc('spare_part_listings.wholesale_base_discount_pct')->orderByRaw("{$landedSql} ASC"),
            'lowest_price', 'best_deal' => $query->orderByRaw("{$landedSql} ASC")->orderByRaw("{$etaSql} ASC")->orderBy('spare_part_listings.id', 'asc'),
            default => $query->orderByRaw("{$landedSql} ASC")->orderByRaw("{$etaSql} ASC"),
        };
    }

    private function applyFallbackSort($query, string $sort): void
    {
        match ($sort) {
            'alphabetical' => $query->orderByRaw('LOWER(TRIM(spare_part_listings.title)) ASC')->orderBy('spare_part_listings.id', 'asc'),
            'highest_price' => $query->orderByDesc('spare_part_listings.base_price'),
            'popular' => $query->orderByDesc('spare_part_listings.sold_count')->orderBy('spare_part_listings.base_price'),
            'wholesale' => $query->orderByDesc('spare_part_listings.wholesale_enabled')->orderBy('spare_part_listings.base_price'),
            default => $query->orderBy('spare_part_listings.base_price'),
        };
    }

    private function activeOfferSqlCondition(): string
    {
        return "(spare_part_listings.offer_enabled = true
            AND (spare_part_listings.offer_starts_at IS NULL OR spare_part_listings.offer_starts_at <= NOW())
            AND (spare_part_listings.offer_ends_at IS NULL OR spare_part_listings.offer_ends_at >= NOW())
            AND (
                (spare_part_listings.offer_price IS NOT NULL AND spare_part_listings.offer_price > 0)
                OR (spare_part_listings.offer_discount_pct IS NOT NULL AND spare_part_listings.offer_discount_pct > 0)
            ))";
    }

    private function resolvePerPage(Request $request): int
    {
        $isMobileUserAgent = (bool) preg_match('/Mobile|Android|iPhone|iPod|BlackBerry|IEMobile|Opera Mini/i', (string) $request->header('User-Agent', ''));
        $cookiePerPage = (int) $request->cookie('sp_per_page', 0);
        $defaultPerPage = in_array($cookiePerPage, [9, 16], true) ? $cookiePerPage : ($isMobileUserAgent ? 9 : 16);
        $perPage = (int) $request->input('per_page', $defaultPerPage);
        return ($perPage <= 0 || $perPage > 48) ? $defaultPerPage : $perPage;
    }

    private function enrichPageListingsWithBenchmarks(
        Collection $pageItems,
        array $customerLocation,
        bool $showBestDealContext,
        bool $isPriceLowSort
    ): void {
        $pageGroupKeys = $pageItems->pluck('product_group_key')->unique()->values()->all();
        $groupSiblings = empty($pageGroupKeys)
            ? collect()
            : SparePartListing::with([
                'shop:id,vendor_profile_id,name,slug,city,area,branch_name,is_branch,latitude,longitude,rating,review_count,categories,specialties,supports_onsite_repair,supports_pickup,free_delivery,is_active,is_public,part_installation_rates',
                'shop.vendorProfile:id,commission_rate,provides_fixed_packages,verification_status',
                'vendorProfile:id,commission_rate,provides_fixed_packages,verification_status',
            ])
                ->where('is_active', true)
                ->whereIn('product_group_key', $pageGroupKeys)
                ->whereHas('shop', fn ($sq) => $sq->where('is_active', true))
                ->get();

        $groupBenchmarks = $this->computeGroupBenchmarks($groupSiblings, $customerLocation);
        $pageQuotes = [];
        $pageMinSubtotal = PHP_FLOAT_MAX;

        foreach ($pageItems as $item) {
            $q = $item->calculateLandedQuote($customerLocation, 1);
            $pageQuotes[$item->id] = $q;
            if ((float) $q['subtotal_amount'] < $pageMinSubtotal) {
                $pageMinSubtotal = (float) $q['subtotal_amount'];
            }
        }

        foreach ($pageItems as $item) {
            $quote = $pageQuotes[$item->id];
            $bench = $groupBenchmarks[$item->product_group_key] ?? [
                'seller_count' => 1,
                'best_deal_ids' => [$item->id => true],
                'best_landed_total' => $quote['subtotal_amount'],
                'min_raw_price' => (float) $item->base_price,
                'cheapest_raw_listing_ids' => [$item->id => true],
            ];

            $isBestDeal = $showBestDealContext && !empty($bench['best_deal_ids'][$item->id]);
            $isBestRawPrice = $showBestDealContext && !empty($bench['cheapest_raw_listing_ids'][$item->id]);
            $isPageBestDeal = $isPriceLowSort
                && $pageMinSubtotal < PHP_FLOAT_MAX
                && SparePartListing::isWithinBestDealWindow((float) $quote['subtotal_amount'], $pageMinSubtotal);

            $item->setAttribute('landed_quote', $quote);
            $item->setAttribute('seller_count', $bench['seller_count']);
            $item->setAttribute('is_best_deal', $isBestDeal);
            $item->setAttribute('is_page_best_deal', $isPageBestDeal);
            $item->setAttribute('is_best_raw_price', $isBestRawPrice);
            $item->setAttribute('best_landed_total', $bench['best_landed_total']);
            $item->setAttribute('min_raw_price', $bench['min_raw_price']);
            $item->setAttribute('is_cheapest_raw_but_far', ($showBestDealContext && $isBestRawPrice && !$isBestDeal));
            $item->setAttribute('commission_rate_pct', $quote['platform_fee_rate_pct']);

            $eligibleInstall = $item->isEligibleForInstallation($item->shop);
            $fixedInstallFee = null;
            if ($eligibleInstall) {
                if ((float) ($item->assembly_fee ?? 0) > 0) {
                    $fixedInstallFee = round((float) $item->assembly_fee, 2);
                } elseif ($item->shop) {
                    $catRate = $item->shop->getPartCategoryInstallationRate((string) ($item->part_category ?? ''));
                    if ($catRate !== null && $catRate > 0) {
                        $fixedInstallFee = round((float) $catRate, 2);
                    }
                }
            }
            $item->setAttribute('is_installable_part', $eligibleInstall);
            $item->setAttribute('fixed_install_fee', $fixedInstallFee);
        }
    }

    private function computeGroupBenchmarks(Collection $groupSiblings, array $customerLocation): array
    {
        $groupBenchmarks = [];
        foreach ($groupSiblings->groupBy('product_group_key') as $gKey => $groupItems) {
            $bestId = null;
            $bestLanded = PHP_FLOAT_MAX;
            $bestEta = PHP_INT_MAX;
            $minRawPrice = PHP_FLOAT_MAX;
            $quotesById = [];

            foreach ($groupItems as $gItem) {
                $quote = $gItem->calculateLandedQuote($customerLocation, 1);
                $quotesById[$gItem->id] = $quote;
                $landed = (float) $quote['landed_total'];
                $eta = (int) $quote['eta_minutes'];
                $raw = $gItem->effectiveBasePrice();

                if ($raw < $minRawPrice) {
                    $minRawPrice = $raw;
                }
                if ($landed < $bestLanded || ($landed === $bestLanded && $eta < $bestEta)) {
                    $bestLanded = $landed;
                    $bestEta = $eta;
                    $bestId = $gItem->id;
                }
            }

            $resolvedBestLanded = $bestLanded === PHP_FLOAT_MAX ? 0.0 : $bestLanded;
            $resolvedMinRaw = $minRawPrice === PHP_FLOAT_MAX ? 0.0 : $minRawPrice;
            $rawCloseTolerance = min(25.0, max(5.0, round($resolvedMinRaw * 0.015, 2)));
            $bestDealIds = [];
            $cheapestRawListingIds = [];

            foreach ($groupItems as $gItem) {
                if (SparePartListing::isWithinBestDealWindow((float) $quotesById[$gItem->id]['landed_total'], $resolvedBestLanded)) {
                    $bestDealIds[$gItem->id] = true;
                }
                if (($gItem->effectiveBasePrice() - $resolvedMinRaw) <= ($rawCloseTolerance + 0.001)) {
                    $cheapestRawListingIds[$gItem->id] = true;
                }
            }

            $groupBenchmarks[$gKey] = [
                'seller_count' => $groupItems->count(),
                'best_listing_id' => $bestId,
                'best_deal_ids' => $bestDealIds,
                'best_landed_total' => $resolvedBestLanded,
                'min_raw_price' => $resolvedMinRaw,
                'cheapest_raw_listing_ids' => $cheapestRawListingIds,
            ];
        }

        return $groupBenchmarks;
    }

    private function resolveShowListing(string $slug, array $customerLocation): SparePartListing
    {
        $listing = SparePartListing::with(['shop.vendorProfile', 'vendorProfile', 'warrantyCoverage'])
            ->where('slug', $slug)
            ->where('is_active', true)
            ->first();
        if ($listing) {
            return $listing;
        }

        $candidates = SparePartListing::with(['shop.vendorProfile', 'vendorProfile', 'warrantyCoverage'])
            ->where('product_group_key', $slug)
            ->where('is_active', true)
            ->whereHas('shop', fn ($sq) => $sq->where('is_active', true))
            ->get();
        abort_if($candidates->isEmpty(), 404);

        return $candidates->sortBy(fn (SparePartListing $c) => $c->calculateLandedQuote($customerLocation, 1)['landed_total'])->first();
    }

    private function loadCompetingListings(string $groupKey, array $customerLocation, ?string $specCode): Collection
    {
        return SparePartListing::with(['shop.vendorProfile', 'vendorProfile'])
            ->where('product_group_key', $groupKey)
            ->where('is_active', true)
            ->whereHas('shop', fn ($sq) => $sq->where('is_active', true))
            ->get()
            ->map(function (SparePartListing $sellerItem) use ($customerLocation, $specCode) {
                $sellerItem->setAttribute('landed_quote', $sellerItem->calculateLandedQuote($customerLocation, 1, $specCode));
                return $sellerItem;
            })
            ->sortBy([
                fn ($a, $b) => ((float) $a->landed_quote['landed_total']) <=> ((float) $b->landed_quote['landed_total']),
                fn ($a, $b) => ((int) $a->landed_quote['eta_minutes']) <=> ((int) $b->landed_quote['eta_minutes']),
            ])
            ->values();
    }

    private function loadRelatedListings(SparePartListing $listing, array $customerLocation): Collection
    {
        return SparePartListing::with(['shop.vendorProfile', 'vendorProfile'])
            ->where('is_active', true)
            ->where('product_group_key', '!=', $listing->product_group_key)
            ->where('part_category', $listing->part_category)
            ->whereHas('shop', fn ($sq) => $sq->where('is_active', true))
            ->limit(16)
            ->get()
            ->groupBy('product_group_key')
            ->map(fn ($group) => $group->map(function (SparePartListing $r) use ($customerLocation) {
                $r->setAttribute('landed_quote', $r->calculateLandedQuote($customerLocation, 1));
                return $r;
            })->sortBy(fn ($r) => $r->landed_quote['landed_total'])->first())
            ->take(4)
            ->values();
    }

    private function loadPartReviews(SparePartListing $listing): Collection
    {
        static $hasPartReviewCol = null;
        if ($hasPartReviewCol === null || app()->environment('testing')) {
            $hasPartReviewCol = Schema::hasTable('shop_reviews')
                && Schema::hasColumn('shop_reviews', 'spare_part_listing_id');
        }
        if (!$hasPartReviewCol) {
            return collect();
        }
        return ShopReview::with(['customer:id,name', 'shop:id,name,slug,branch_name,is_branch'])
            ->where('spare_part_listing_id', $listing->id)
            ->where('is_hidden', false)
            ->orderByDesc('created_at')
            ->limit(10)
            ->get();
    }

    private function matchDirectorySuggestions(string $raw): array
    {
        $qLower = mb_strtolower($raw, 'UTF-8');
        $categories = [];
        foreach (SparePartCatalogClassifier::directorySchema() as $rootDef) {
            foreach ($rootDef['categories'] as $catKey => $catMeta) {
                $catLabel = $catMeta['label'] ?? $catKey;
                if (str_contains(mb_strtolower($catLabel, 'UTF-8'), $qLower) || str_contains(mb_strtolower($catKey, 'UTF-8'), $qLower)) {
                    $categories[] = ['label' => $catLabel, 'url' => route('spare-parts.index', ['part_category' => $catKey, 'q' => $raw])];
                }
                foreach ($catMeta['sub_categories'] ?? [] as $subKey => $subLabel) {
                    if (str_contains(mb_strtolower($subLabel, 'UTF-8'), $qLower)) {
                        $categories[] = ['label' => $catLabel . ' > ' . $subLabel, 'url' => route('spare-parts.index', ['part_category' => $catKey, 'sub_category' => $subKey])];
                    }
                }
                if (count($categories) >= 3) {
                    return $categories;
                }
            }
        }
        return $categories;
    }

    private function fetchPartSuggestions(string $raw): array
    {
        $selectCols = [
            'spare_part_listings.id', 'spare_part_listings.slug', 'spare_part_listings.product_group_key',
            'spare_part_listings.title', 'spare_part_listings.part_category', 'spare_part_listings.brand',
            'spare_part_listings.base_price', 'spare_part_listings.normal_price', 'spare_part_listings.offer_enabled',
            'spare_part_listings.offer_price', 'spare_part_listings.offer_discount_pct',
            'spare_part_listings.offer_starts_at', 'spare_part_listings.offer_ends_at', 'spare_part_listings.image_url',
        ];

        $fastQuery = SparePartListing::query()
            ->join('repair_shops', 'spare_part_listings.shop_id', '=', 'repair_shops.id')
            ->where('spare_part_listings.is_active', true)
            ->where('repair_shops.is_active', true)
            ->select($selectCols);

        $fastRel = MarketplaceSearchEngine::applySearch(
            $fastQuery,
            $raw,
            [
                'spare_part_listings.title',
                'spare_part_listings.compatible_model',
                'spare_part_listings.brand',
                'spare_part_listings.part_category',
            ]
        );
        if ($fastRel !== null) {
            $fastQuery->orderByRaw($fastRel['sql'], $fastRel['bindings']);
        }
        $fastQuery->orderBy('spare_part_listings.base_price', 'asc');
        $rows = $fastQuery->limit(18)->get();
        $allMatched = ($fastRel === null || ($fastRel['all_matched'] ?? true));

        if ($rows->isEmpty()) {
            $partQuery = SparePartListing::query()
                ->join('repair_shops', 'spare_part_listings.shop_id', '=', 'repair_shops.id')
                ->where('spare_part_listings.is_active', true)
                ->where('repair_shops.is_active', true)
                ->select($selectCols);

            $rel = MarketplaceSearchEngine::applySparePartSearch($partQuery, $raw);
            if ($rel !== null) {
                $partQuery->orderByRaw($rel['sql'], $rel['bindings']);
            }
            $partQuery->orderBy('spare_part_listings.base_price', 'asc');
            $rows = $partQuery->limit(18)->get();
            $allMatched = ($rel === null || ($rel['all_matched'] ?? true));
        }

        $seenGroups = [];
        $parts = [];
        foreach ($rows as $p) {
            $gk = $p->product_group_key ?: ('id_' . $p->id);
            if (isset($seenGroups[$gk])) {
                continue;
            }
            $seenGroups[$gk] = true;
            $parts[] = [
                'title' => $p->title,
                'slug' => $p->slug,
                'part_category' => $p->part_category,
                'brand' => $p->brand,
                'price' => round($p->effectiveBasePrice(), 0),
                'image_url' => $p->image_url,
                'url' => route('spare-parts.show', ['slug' => $p->slug, 'q' => $raw]),
            ];
            if (count($parts) >= 5) {
                break;
            }
        }

        return [$parts, $allMatched];
    }

    private function fetchShopSuggestions(string $raw): array
    {
        $shopQuery = RepairShop::query()
            ->where('is_active', true)
            ->where('is_public', true)
            ->select(['id', 'name', 'slug', 'area', 'city', 'rating']);
        $shopRel = MarketplaceSearchEngine::applyShopSearch($shopQuery, $raw);
        if ($shopRel !== null) {
            $shopQuery->orderByRaw($shopRel['sql'], $shopRel['bindings']);
        }

        return $shopQuery->orderByDesc('rating')->limit(3)->get()->map(fn (RepairShop $s) => [
            'name' => $s->name,
            'slug' => $s->slug,
            'area' => $s->area,
            'city' => $s->city,
            'rating' => ((float) ($s->rating ?? 0)) > 0 ? number_format((float) $s->rating, 1) : '4.8',
            'url' => url('/shops/' . $s->slug),
        ])->values()->all();
    }

    private function fetchPackageSuggestions(string $raw): array
    {
        $tokens = MarketplaceSearchEngine::tokenize($raw);
        if (empty($tokens)) {
            return [];
        }

        $strictHardwareTokens = [
            'display', 'displays', 'screen', 'screens', 'lcd', 'oled', 'amoled', 'digitizer', 'touchscreen',
            'battery', 'batteries', 'cell', 'motherboard', 'mainboard', 'ram',
            'charger', 'chargers', 'adapter', 'adapters', 'magsafe', 'camera', 'lens',
            'hinge', 'backshell', 'housing', 'trackpad', 'touchpad', 'sim', 'paste', 'flux', 'solder',
            'multimeter', 'screwdriver', 'spudger', 'tweezers',
        ];
        if (!empty(array_intersect($tokens, $strictHardwareTokens))) {
            return [];
        }

        $isPg = DB::connection()->getDriverName() === 'pgsql';
        $pkgQuery = ServicePackage::where('is_active', true);

        $filler = [
            'package', 'packages', 'fixed', 'replacement', 'replace', 'issue', 'issues', 'problem', 'problems',
            'device', 'devices', 'phone', 'phones', 'smartphone', 'laptop', 'computer', 'pc', 'tablet',
            'printer', 'console', 'smartwatch', 'fix', 'repair', 'service', 'services', 'damage', 'damaged',
            'for', 'my', 'on', 'in', 'clean', 'cleaning', 'cleanup', 'troubleshoot', 'troubleshooting',
            'install', 'installation', 'setup', 'remove', 'removal',
        ];
        $specificTokens = array_values(array_diff($tokens, $filler));
        $probeTokens = !empty($specificTokens) ? $specificTokens : $tokens;

        $pkgQuery->where(function ($outer) use ($probeTokens, $isPg) {
            foreach (array_slice($probeTokens, 0, 3) as $tok) {
                $group = MarketplaceSearchEngine::expandTokenGroup($tok);
                $candidates = array_slice(array_unique(array_merge($group['exact_terms'], $group['synonym_terms'])), 0, 10);
                if (empty($candidates)) {
                    continue;
                }
                $outer->where(function ($inner) use ($candidates, $isPg) {
                    $titleSql = MarketplaceSearchEngine::columnLikeSql('title', $isPg);
                    $descSql = MarketplaceSearchEngine::columnLikeSql('description', $isPg);
                    $incSql = MarketplaceSearchEngine::columnLikeSql('CAST(inclusions AS TEXT)', $isPg);
                    foreach ($candidates as $cand) {
                        $pat = '%' . $cand . '%';
                        $inner->orWhereRaw($titleSql, [$pat])
                            ->orWhereRaw($descSql, [$pat])
                            ->orWhereRaw($incSql, [$pat]);
                    }
                });
            }
        });

        return $pkgQuery
            ->orderByDesc('is_popular')
            ->orderByDesc('order_count')
            ->limit(25)
            ->get()
            ->filter(fn (ServicePackage $pkg) => MarketplaceSearchEngine::matchesServicePackageQuery($pkg, $raw))
            ->sortByDesc(fn (ServicePackage $pkg) => MarketplaceSearchEngine::scoreServicePackageQuery($pkg, $raw))
            ->take(4)
            ->map(fn (ServicePackage $pkg) => [
                'id' => $pkg->id,
                'title' => $pkg->title,
                'device_category' => $pkg->device_category,
                'fixed_price' => (float) $pkg->fixed_price,
                'url' => route('packages.catalog', ['q' => $pkg->title]),
            ])
            ->values()
            ->all();
    }

    private function fetchCategoryRoutedShopSuggestions(string $routedCategory, string $cleanRoutedQ): array
    {
        $tabShopQuery = RepairShop::query()
            ->where('is_active', true)
            ->where('is_public', true)
            ->whereRaw('LOWER(CAST(categories AS TEXT)) LIKE ?', ['%' . strtolower($routedCategory) . '%']);

        if ($cleanRoutedQ !== '') {
            $tabShopRel = MarketplaceSearchEngine::applyShopSearch($tabShopQuery, $cleanRoutedQ);
            if ($tabShopRel !== null) {
                $tabShopQuery->orderByRaw($tabShopRel['sql'], $tabShopRel['bindings']);
            }
        }

        return $tabShopQuery->orderByDesc('rating')
            ->limit(3)
            ->get(['id', 'name', 'slug', 'area', 'city', 'rating'])
            ->map(fn (RepairShop $s) => [
                'name' => $s->name,
                'slug' => $s->slug,
                'area' => $s->area,
                'city' => $s->city,
                'rating' => ((float) ($s->rating ?? 0)) > 0 ? number_format((float) $s->rating, 1) : '4.8',
                'url' => url('/shops/' . $s->slug),
            ])
            ->values()
            ->all();
    }

    private function listingValidationRules(array $ownedShopIds): array
    {
        return [
            'shop_id' => ['required', 'integer', function ($attr, $val, $fail) use ($ownedShopIds) {
                if (!in_array((int) $val, $ownedShopIds, true)) {
                    $fail('Selected shop branch does not belong to your vendor profile.');
                }
            }],
            'title' => 'required|string|max:180',
            'product_group_key' => 'nullable|string|max:160',
            'sku' => 'nullable|string|max:80',
            'part_category' => 'required|string|max:80',
            'brand' => 'required|string|max:80',
            'compatible_model' => 'nullable|string|max:140',
            'condition_label' => 'nullable|string|max:60',
            'base_price' => 'nullable|numeric|min:1|max:500000',
            'regular_price' => 'nullable|numeric|min:1|max:600000',
            'assembly_fee' => 'nullable|numeric|min:0|max:50000',
            'has_warranty' => 'nullable|boolean',
            'warranty_days' => 'nullable|integer|min:0|max:1095',
            'warranty_remedies_submitted' => 'nullable|boolean',
            'covers_replacement' => 'nullable|boolean',
            'covers_free_repair' => 'nullable|boolean',
            'covers_refund' => 'nullable|boolean',
            'warranty_coverage_type' => 'nullable|string|in:FULL_PROTECTION,REPLACEMENT_OR_REPAIR,REPLACEMENT_ONLY,REFUND_OR_REPLACEMENT,REPAIR_ONLY,REFUND_OR_REPAIR,REFUND_ONLY',
            'warranty_terms' => 'nullable|string|max:1000',
            'stock_quantity' => 'required|integer|min:0|max:100000',
            'handling_hours' => 'nullable|integer|min:1|max:72',
            'has_specs' => 'nullable|boolean',
            'spec_label' => 'nullable|string|max:60',
            'spec_names' => 'nullable|array',
            'spec_names.*' => 'nullable|string|max:80',
            'spec_prices' => 'nullable|array',
            'spec_prices.*' => 'nullable|numeric|min:1|max:500000',
            'spec_subtitles' => 'nullable|array',
            'spec_subtitles.*' => 'nullable|string|max:120',
            'spec_stocks' => 'nullable|array',
            'spec_stocks.*' => 'nullable|integer|min:0|max:100000',
            'spec_options' => 'nullable|array',
            'highlights_text' => 'nullable|string|max:2000',
            'description' => 'nullable|string|max:4000',
            'image_url' => 'nullable|string|max:500',
            'image_file' => 'nullable|image|mimes:jpeg,png,jpg,webp|max:4096',
            'wholesale_enabled' => 'nullable|boolean',
            'wholesale_min_qty' => 'nullable|integer|min:2|max:10000',
            'wholesale_base_discount_pct' => 'nullable|numeric|min:0.5|max:75',
            'wholesale_step_qty' => 'nullable|integer|min:1|max:10000',
            'wholesale_step_discount_pct' => 'nullable|numeric|min:0|max:50',
            'wholesale_max_discount_pct' => 'nullable|numeric|min:1|max:80',
            'offer_enabled' => 'nullable|boolean',
            'offer_price' => 'nullable|numeric|min:1|max:500000',
            'offer_discount_pct' => 'nullable|numeric|min:0.5|max:90',
            'offer_starts_at' => 'nullable|date',
            'offer_ends_at' => 'nullable|date|after_or_equal:offer_starts_at',
        ];
    }

    private function normalizeSpecAndBasePricing(array $validated, bool $hasSpecs): array
    {
        if (!$hasSpecs) {
            $basePrice = round((float) ($validated['base_price'] ?? 0), 2);
            if ($basePrice <= 0) {
                throw ValidationException::withMessages(['base_price' => ['Please enter a valid item price in BDT.']]);
            }
            return [[], $basePrice, null];
        }

        $specOptions = $this->parseSpecOptionsFromValidated($validated);
        if (empty($specOptions)) {
            throw ValidationException::withMessages([
                'spec_options' => ['Please add at least one valid specification option with name and price, or uncheck "Requires Specification Options".'],
            ]);
        }

        usort($specOptions, fn ($a, $b) => $a['price'] <=> $b['price']);
        return [
            $specOptions,
            (float) min(array_column($specOptions, 'price')),
            (float) max(array_column($specOptions, 'price')),
        ];
    }

    private function parseSpecOptionsFromValidated(array $validated): array
    {
        $specOptions = [];
        if (!empty($validated['spec_options']) && is_array($validated['spec_options'])) {
            foreach ($validated['spec_options'] as $opt) {
                if (!is_array($opt)) {
                    continue;
                }
                $name = trim((string) ($opt['name'] ?? ''));
                $price = round((float) ($opt['price'] ?? 0), 2);
                if ($name === '' || $price <= 0) {
                    continue;
                }
                $specOptions[] = [
                    'code' => Str::slug((string) ($opt['code'] ?? $name)) ?: 'option-' . (count($specOptions) + 1),
                    'name' => $name,
                    'subtitle' => trim((string) ($opt['subtitle'] ?? '')),
                    'price' => $price,
                    'regular_price' => isset($opt['regular_price']) && (float) $opt['regular_price'] > $price
                        ? round((float) $opt['regular_price'], 2)
                        : round($price * 1.15, 2),
                    'stock' => isset($opt['stock']) ? max(0, (int) $opt['stock']) : (int) $validated['stock_quantity'],
                ];
            }
            return $specOptions;
        }

        if (!empty($validated['spec_names']) && is_array($validated['spec_names'])) {
            $pricesArr = $validated['spec_prices'] ?? [];
            $subsArr = $validated['spec_subtitles'] ?? [];
            $stocksArr = $validated['spec_stocks'] ?? [];

            foreach ($validated['spec_names'] as $idx => $rawName) {
                $name = trim((string) $rawName);
                $price = round((float) ($pricesArr[$idx] ?? 0), 2);
                if ($name === '' || $price <= 0) {
                    continue;
                }
                $specOptions[] = [
                    'code' => Str::slug($name) ?: ('option-' . ($idx + 1)),
                    'name' => $name,
                    'subtitle' => trim((string) ($subsArr[$idx] ?? '')),
                    'price' => $price,
                    'regular_price' => round($price * 1.15, 2),
                    'stock' => isset($stocksArr[$idx]) && $stocksArr[$idx] !== null && $stocksArr[$idx] !== ''
                        ? max(0, (int) $stocksArr[$idx])
                        : (int) $validated['stock_quantity'],
                ];
            }
        }

        return $specOptions;
    }

    private function normalizeOfferPricing(
        Request $request,
        array $validated,
        bool $hasSpecs,
        float $normalPrice,
        array $specOptions
    ): array {
        if (!$request->boolean('offer_enabled')) {
            return [
                'offer_enabled' => false,
                'offer_price' => null,
                'offer_discount_pct' => null,
                'offer_starts_at' => null,
                'offer_ends_at' => null,
                'spec_options' => $specOptions,
            ];
        }

        $rawOfferPrice = isset($validated['offer_price']) && $validated['offer_price'] !== '' ? round((float) $validated['offer_price'], 2) : 0.0;
        $rawOfferPct = isset($validated['offer_discount_pct']) && $validated['offer_discount_pct'] !== '' ? round((float) $validated['offer_discount_pct'], 2) : 0.0;

        if (!$hasSpecs) {
            if ($rawOfferPrice <= 0 && $rawOfferPct > 0) {
                $rawOfferPrice = round(max(1.0, $normalPrice * (1 - ($rawOfferPct / 100))), 2);
            }
            if ($rawOfferPrice <= 0 || $rawOfferPrice >= $normalPrice) {
                throw ValidationException::withMessages([
                    'offer_price' => ['Offer price must be greater than 0 and strictly lower than the normal price (৳' . number_format($normalPrice, 0) . ').'],
                ]);
            }
            $offerPrice = $rawOfferPrice;
            $offerDiscountPct = round((($normalPrice - $offerPrice) / $normalPrice) * 100, 2);
        } else {
            if ($rawOfferPct <= 0 && $rawOfferPrice > 0 && $rawOfferPrice < $normalPrice) {
                $rawOfferPct = round((($normalPrice - $rawOfferPrice) / $normalPrice) * 100, 2);
            }
            if ($rawOfferPct <= 0 || $rawOfferPct >= 95) {
                throw ValidationException::withMessages([
                    'offer_discount_pct' => ['For multi-spec items, enter an Offer Discount % (e.g. 10%) or an Offer Price lower than the starting spec price (৳' . number_format($normalPrice, 0) . ').'],
                ]);
            }
            $offerDiscountPct = $rawOfferPct;
            $offerPrice = ($rawOfferPrice > 0 && $rawOfferPrice < $normalPrice)
                ? $rawOfferPrice
                : round(max(1.0, $normalPrice * (1 - ($offerDiscountPct / 100))), 2);
            foreach ($specOptions as &$sOpt) {
                $sOpt['normal_price'] = $sOpt['price'];
                $sOpt['offer_price'] = round(max(1.0, $sOpt['price'] * (1 - ($offerDiscountPct / 100))), 2);
            }
            unset($sOpt);
        }

        $offerStartsAt = !empty($validated['offer_starts_at'])
            ? Carbon::parse((string) $validated['offer_starts_at'])->startOfMinute()
            : now();

        $offerEndsAt = null;
        if (!empty($validated['offer_ends_at'])) {
            $rawEnd = trim((string) $validated['offer_ends_at']);
            $parsedEnd = Carbon::parse($rawEnd);
            $offerEndsAt = preg_match('/^\d{4}-\d{2}-\d{2}$/', $rawEnd) ? $parsedEnd->endOfDay() : $parsedEnd;
        }

        return compact('offerStartsAt', 'offerEndsAt') + [
            'offer_enabled' => true,
            'offer_price' => $offerPrice,
            'offer_discount_pct' => $offerDiscountPct,
            'offer_starts_at' => $offerStartsAt,
            'offer_ends_at' => $offerEndsAt,
            'spec_options' => $specOptions,
        ];
    }

    private function normalizeHighlights(Request $request, array $validated, ?SparePartListing $existing): array
    {
        $highlights = $existing?->highlights ?? [];
        if ($request->has('highlights_text')) {
            $lines = preg_split('/\r\n|\r|\n/', (string) $validated['highlights_text']);
            $highlights = array_values(array_filter(array_map(
                fn ($line) => trim(ltrim(trim((string) $line), "•-* \t")),
                $lines ?: []
            )));
        }
        return !empty($highlights) ? $highlights : [
            '100% bench-tested replacement spare part',
            'Covered by Meramot Inspection & Return Protection',
        ];
    }

    private function resolveUploadedOrSafeImageUrl(Request $request, array $validated, ?SparePartListing $existing): string
    {
        $imageUrl = $existing?->image_url;
        if ($request->hasFile('image_file')) {
            $file = $request->file('image_file');
            $uploadDir = public_path('images/spare-parts/uploads');
            if (!is_dir($uploadDir)) {
                @mkdir($uploadDir, 0775, true);
            }
            $guessedExt = strtolower((string) ($file->guessExtension() ?: 'webp'));
            $ext = in_array($guessedExt, ['jpg', 'jpeg', 'png', 'webp'], true) ? $guessedExt : 'webp';
            $filename = Str::slug($validated['title']) . '-' . time() . '-' . Str::lower(Str::random(4)) . '.' . $ext;
            $file->move($uploadDir, $filename);
            return '/images/spare-parts/uploads/' . $filename;
        }

        if (!empty($validated['image_url'])) {
            $candidateImageUrl = trim((string) $validated['image_url']);
            if (!$this->isSafePartImageUrl($candidateImageUrl)) {
                throw ValidationException::withMessages([
                    'image_url' => ['Image URL must be a valid https://, http://, local /... path, or raster image data URI.'],
                ]);
            }
            return $candidateImageUrl;
        }

        return $imageUrl ?: SparePartListing::resolveCategoryFallbackImage(
            (string) $validated['part_category'],
            (string) $validated['title'],
            (string) $validated['brand']
        );
    }

    private function resolveNormalizedWarrantyDays(Request $request, array $validated): int
    {
        if ($request->has('has_warranty')) {
            return $request->boolean('has_warranty') ? max(1, (int) ($validated['warranty_days'] ?? 90)) : 0;
        }
        return isset($validated['warranty_days']) && $validated['warranty_days'] !== '' && $validated['warranty_days'] !== null
            ? max(0, (int) $validated['warranty_days'])
            : 30;
    }
}
