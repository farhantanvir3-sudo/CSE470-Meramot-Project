<?php

namespace App\Http\Controllers;

use App\Models\RepairShop;
use App\Models\SparePartListing;
use App\Models\VendorProfile;
use App\Services\MarketplaceSearchEngine;
use App\Services\RecentSearchService;
use App\Services\SparePartCatalogClassifier;
use App\Services\SparePartInventoryService;
use App\Services\SparePartPayloadNormalizer;
use App\Services\WarrantyLifecycleService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * ============================================================================
 * SPARE PARTS DEDICATED MARKETPLACE CONTROLLER
 * ============================================================================
 * Refactored per CSE470 Week 4 (MVC/Layered SoC) & Week 8 (Extract Class):
 * Thin controller delegating catalog/directory classification to
 * SparePartCatalogClassifier and payload normalization/query assembly to
 * SparePartPayloadNormalizer while preserving all M1 security guards.
 * ============================================================================
 */
class SparePartController extends Controller
{
    public const MOBILE_CATEGORIES = [
        'Display & Touch',
        'Battery',
        'Charging Port & Flex',
        'Camera & Lens',
        'Backshell & Housing',
        'SIM Tray & Small Parts',
    ];

    public const PC_CATEGORIES = [
        'Laptop Battery',
        'Laptop Keyboard',
        'Laptop Cooling Fan',
        'PC Display, Cable & Board',
        'SSD, RAM & Storage',
        'Laptop Speaker',
        'Laptop Casing & Touchpad',
        'Adapter & Charger',
    ];

    public const OTHER_CATEGORIES = [
        'Tools, Consumables & Soldering',
    ];

    public const PART_CATEGORIES = [
        'Display & Touch',
        'Battery',
        'Charging Port & Flex',
        'Camera & Lens',
        'Backshell & Housing',
        'SIM Tray & Small Parts',
        'Laptop Battery',
        'Laptop Keyboard',
        'Laptop Cooling Fan',
        'PC Display, Cable & Board',
        'SSD, RAM & Storage',
        'Laptop Speaker',
        'Laptop Casing & Touchpad',
        'Adapter & Charger',
        'Tools, Consumables & Soldering',
    ];

    public const POPULAR_BRANDS = [
        'Samsung',
        'Apple',
        'Xiaomi',
        'Oppo',
        'Vivo',
        'Realme',
        'OnePlus',
        'Asus',
        'Dell',
        'HP',
        'Lenovo',
        'Acer',
        'MSI',
        'Microsoft',
        'Google',
        'Infinix',
        'Tecno',
        'Motorola',
        'Huawei',
        'Nokia',
    ];

    public function __construct(private readonly SparePartPayloadNormalizer $normalizer)
    {
    }

    public static function directorySchema(): array
    {
        return SparePartCatalogClassifier::directorySchema();
    }

    public static function inferSubCategoryForListing(SparePartListing $listing): ?array
    {
        return SparePartCatalogClassifier::inferSubCategoryForListing($listing);
    }

    public static function flushCatalogCache(): void
    {
        foreach (['all', 'pc', 'mobile', 'others'] as $dt) {
            Cache::forget("meramot.sp_dir_tree.{$dt}");
            Cache::forget("meramot.sp_total_count.v1.{$dt}");
        }
        Cache::forget('meramot.sp_distinct_count.all');
        Cache::forever('meramot.sp_index.ver', (string) microtime(true));
        ShopDiscoveryController::flushHomeCache();
    }

    /**
     * Public Spare Parts Marketplace Index (Items, NOT Shops).
     * Route: GET /spare-parts
     */
    public function index(Request $request)
    {
        return view('spare-parts.index', $this->normalizer->buildIndexViewData($request));
    }

    /**
     * Public Spare Part Listing Detail Page.
     * Route: GET /spare-parts/{slug}
     */
    public function show(Request $request, string $slug)
    {
        return view('spare-parts.show', $this->normalizer->buildShowViewData($request, $slug));
    }

    /**
     * Instant Typeahead Suggestions for Header & Catalog Search Bars.
     * Route: GET /api/search/suggest
     */
    public function suggest(Request $request)
    {
        return response()->json($this->normalizer->buildTypeaheadSuggestions($request));
    }

    /**
     * Global Smart Search Router across all verticals.
     * Route: GET /search
     */
    public function smartSearch(Request $request)
    {
        $raw = trim((string) $request->input('q', ''));
        $params = array_filter([
            'q' => $raw !== '' ? $raw : null,
            'sort' => $request->input('sort'),
            'lat' => $request->input('lat'),
            'lng' => $request->input('lng'),
        ], fn ($v) => $v !== null && $v !== '');

        if ($raw === '') {
            return redirect()->route('spare-parts.index', $params);
        }

        $destination = app()->environment('testing')
            ? MarketplaceSearchEngine::resolveGlobalSearchDestination($raw)
            : Cache::remember(
                'meramot.smart_search_dest.' . md5(mb_strtolower($raw, 'UTF-8')),
                90,
                fn () => MarketplaceSearchEngine::resolveGlobalSearchDestination($raw)
            );
        $cleanQ = trim((string) ($destination['clean_q'] ?? $raw));
        $destParams = array_merge($params, $destination['params'] ?? []);
        $cleanQ !== '' ? ($destParams['q'] = $cleanQ) : ($destParams = array_diff_key($destParams, ['q' => true]));
        $destParams['src'] = 'smart';

        $targetSection = match ($destination['route']) {
            'packages.catalog' => 'packages',
            'shops.index' => 'shops',
            default => 'spare-parts',
        };
        RecentSearchService::record($request, $raw, $targetSection);

        return match ($destination['route']) {
            'packages.catalog' => redirect()->route('packages.catalog', $destParams),
            'shops.index' => redirect()->route('shops.index', $destParams),
            default => redirect()->route('spare-parts.index', $destParams),
        };
    }

    /**
     * Create a new Spare Part Listing from Vendor Dashboard.
     * Route: POST /vendor/spare-parts
     */
    public function store(Request $request)
    {
        $vendorProfile = $this->resolveAuthorizedVendorProfile($request);
        if (!$vendorProfile instanceof VendorProfile) {
            return $vendorProfile;
        }

        $payload = $this->validateVendorListingPayload($request, $vendorProfile);
        $hasWarranty = $request->has('has_warranty')
            ? $request->boolean('has_warranty')
            : ((int) $payload['warranty_days'] > 0);
        $warrantyConfig = $this->normalizer->resolveWarrantyConfig($request, $hasWarranty);

        /** @var RepairShop $shop */
        $shop = $vendorProfile->shops()->where('id', $payload['shop_id'])->firstOrFail();
        $this->ensureShopAndVendorSparePartsFlags($shop, $vendorProfile);

        $baseSlug = Str::slug($payload['product_group_key'] . '--' . $shop->slug);
        $slug = $this->normalizer->ensureUniqueSlug($baseSlug ?: ('spare-part-' . $shop->id . '-' . time()));

        $listing = SparePartListing::create(array_merge($payload, [
            'vendor_profile_id' => $vendorProfile->id,
            'slug' => $slug,
            'is_active' => true,
        ]));

        app(WarrantyLifecycleService::class)->syncListingWarranty(
            $listing,
            $hasWarranty,
            $hasWarranty ? max(1, (int) ($listing->warranty_days ?: 90)) : 0,
            $warrantyConfig['coverage_type'],
            $request->input('warranty_terms'),
            $warrantyConfig['covers_replacement'],
            $warrantyConfig['covers_free_repair'],
            $warrantyConfig['covers_refund']
        );
        self::flushCatalogCache();

        $branchTag = $shop->display_branch_tag ? " [{$shop->display_branch_tag}]" : '';
        if ($request->expectsJson()) {
            return response()->json([
                'status' => 'success',
                'message' => "Spare part '{$listing->title}' listed under {$shop->name}{$branchTag}.",
                'listing' => $listing,
            ], 201);
        }

        return redirect()->route('vendor.dashboard', [
            'tab' => 'spare_parts',
            'shop_id' => $request->input('return_shop_id', 'all'),
        ])->with('success', "Spare part '{$listing->title}' published under {$shop->name}{$branchTag}!");
    }

    /**
     * Update an existing Spare Part Listing from Vendor Dashboard.
     * Route: PUT /vendor/spare-parts/{id}
     */
    public function update(Request $request, int $id)
    {
        $vendorProfile = $this->resolveAuthorizedVendorProfile($request);
        if (!$vendorProfile instanceof VendorProfile) {
            return $vendorProfile;
        }

        $ownedShopIds = $vendorProfile->shops()->pluck('id')->all();
        $listing = SparePartListing::whereIn('shop_id', $ownedShopIds)->where('id', $id)->firstOrFail();
        $prevStock = (int) $listing->stock_quantity;

        $payload = $this->validateVendorListingPayload($request, $vendorProfile, $listing);
        $hasWarranty = $request->has('has_warranty')
            ? $request->boolean('has_warranty')
            : ((int) $payload['warranty_days'] > 0);
        $warrantyConfig = $this->normalizer->resolveWarrantyConfig($request, $hasWarranty);

        $listing->update($payload);
        app(WarrantyLifecycleService::class)->syncListingWarranty(
            $listing->fresh(),
            $hasWarranty,
            $hasWarranty ? max(1, (int) ($listing->warranty_days ?: 90)) : 0,
            $warrantyConfig['coverage_type'],
            $request->input('warranty_terms'),
            $warrantyConfig['covers_replacement'],
            $warrantyConfig['covers_free_repair'],
            $warrantyConfig['covers_refund']
        );
        app(SparePartInventoryService::class)->recordVendorAdjustment(
            $listing->fresh(),
            $prevStock,
            (int) $payload['stock_quantity'],
            $request->user()?->id
        );
        self::flushCatalogCache();

        if ($request->expectsJson()) {
            return response()->json([
                'status' => 'success',
                'message' => "Updated spare part '{$listing->title}'.",
                'listing' => $listing->fresh(),
            ]);
        }

        return redirect()->route('vendor.dashboard', [
            'tab' => 'spare_parts',
            'shop_id' => $request->input('return_shop_id', 'all'),
        ])->with('success', "Updated spare part listing '{$listing->title}'.");
    }

    /**
     * Toggle active/paused state of a Vendor Spare Part Listing.
     * Route: POST /vendor/spare-parts/{id}/toggle
     */
    public function toggleStatus(Request $request, int $id)
    {
        $vendorProfile = $this->resolveAuthorizedVendorProfile($request);
        if (!$vendorProfile instanceof VendorProfile) {
            return $vendorProfile;
        }

        $ownedShopIds = $vendorProfile->shops()->pluck('id')->all();
        $listing = SparePartListing::whereIn('shop_id', $ownedShopIds)->where('id', $id)->firstOrFail();

        $listing->update(['is_active' => !$listing->is_active]);
        self::flushCatalogCache();
        $stateText = $listing->is_active ? 'activated' : 'paused';

        if ($request->expectsJson()) {
            return response()->json([
                'status' => 'success',
                'is_active' => $listing->is_active,
                'message' => "Listing '{$listing->title}' {$stateText}.",
            ]);
        }

        return redirect()->route('vendor.dashboard', [
            'tab' => 'spare_parts',
            'shop_id' => $request->input('return_shop_id', 'all'),
        ])->with('success', "Listing '{$listing->title}' {$stateText}.");
    }

    /**
     * Save vendor's default per-unit installation rates by spare-part category.
     * Route: POST /vendor/spare-parts/installation-rates
     */
    public function updateCategoryInstallationRates(Request $request)
    {
        $vendorProfile = $this->resolveAuthorizedVendorProfile($request);
        if (!$vendorProfile instanceof VendorProfile) {
            return $vendorProfile;
        }

        $validated = $request->validate([
            'shop_id' => 'nullable|integer',
            'apply_all_branches' => 'nullable|boolean',
            'rates' => 'nullable|array',
            'rates.*' => 'nullable|numeric|min:0|max:100000',
        ]);

        $installableCategories = array_values(array_diff(self::PART_CATEGORIES, SparePartListing::NON_INSTALLABLE_CATEGORIES));
        $cleanRates = [];
        foreach ((array) ($validated['rates'] ?? []) as $cat => $fee) {
            $catName = trim((string) $cat);
            if (in_array($catName, $installableCategories, true) && $fee !== null && $fee !== '' && is_numeric($fee) && (float) $fee > 0) {
                $cleanRates[$catName] = round((float) $fee, 2);
            }
        }

        $applyAll = $request->boolean('apply_all_branches') || empty($validated['shop_id']);
        $shopsQuery = $vendorProfile->shops();
        if (!$applyAll && !empty($validated['shop_id'])) {
            $shopsQuery->where('id', (int) $validated['shop_id']);
        }
        $shops = $shopsQuery->get();
        abort_if($shops->isEmpty(), 403, 'No matching workshop branch found.');

        foreach ($shops as $shop) {
            if (!$shop->isPureSparePartsWholesaler()) {
                $shop->update(['part_installation_rates' => $cleanRates]);
            }
        }

        if ($request->expectsJson()) {
            return response()->json([
                'status' => 'success',
                'part_installation_rates' => $cleanRates,
                'message' => 'Default installation rates updated.',
            ]);
        }

        return redirect()->route('vendor.dashboard', [
            'tab' => 'spare_parts',
            'shop_id' => $request->input('return_shop_id', $validated['shop_id'] ?? 'all'),
        ])->with('success', 'Default installation rates by part type updated.');
    }

    /**
     * Delete a Vendor Spare Part Listing.
     * Route: DELETE /vendor/spare-parts/{id}
     */
    public function destroy(Request $request, int $id)
    {
        $vendorProfile = $this->resolveAuthorizedVendorProfile($request);
        if (!$vendorProfile instanceof VendorProfile) {
            return $vendorProfile;
        }

        $ownedShopIds = $vendorProfile->shops()->pluck('id')->all();
        $listing = SparePartListing::whereIn('shop_id', $ownedShopIds)->where('id', $id)->firstOrFail();
        $title = $listing->title;
        $listing->delete();
        self::flushCatalogCache();

        if ($request->expectsJson()) {
            return response()->json(['status' => 'success', 'message' => "Removed spare part listing '{$title}'."]);
        }

        return redirect()->route('vendor.dashboard', [
            'tab' => 'spare_parts',
            'shop_id' => $request->input('return_shop_id', 'all'),
        ])->with('success', "Removed spare part listing '{$title}'.");
    }

    private function validateVendorListingPayload(
        Request $request,
        VendorProfile $vendorProfile,
        ?SparePartListing $existing = null
    ): array {
        return $this->normalizer->validateAndNormalize($request, $vendorProfile, $existing);
    }

    private function ensureShopAndVendorSparePartsFlags(RepairShop $shop, VendorProfile $vendorProfile): void
    {
        $shopCats = is_array($shop->categories) ? $shop->categories : [];
        if (!in_array('SPARE_PARTS', $shopCats, true)) {
            $shopCats[] = 'SPARE_PARTS';
            $shop->update(['categories' => array_values($shopCats)]);
        }
        if (!$vendorProfile->spare_parts) {
            $vendorProfile->update(['spare_parts' => true]);
        }
    }

    private function resolveAuthorizedVendorProfile(Request $request)
    {
        $user = $request->user();
        if (!$user) {
            if ($request->expectsJson() || $request->is('api/*')) {
                return response()->json(['status' => 'error', 'message' => 'Authentication required.'], 401);
            }
            abort(401, 'Authentication required.');
        }

        if ($user->role === 'customer' || $user->role === 'vendor') {
            $owned = VendorProfile::where('user_id', $user->id)->first();
            if (!$owned) {
                return $request->expectsJson()
                    ? response()->json(['status' => 'error', 'message' => $user->role === 'customer' ? 'Vendor partner account required.' : 'Submit vendor application first.'], 403)
                    : redirect()->route('vendor.apply');
            }
            if ($owned->verification_status !== 'approved') {
                return $request->expectsJson()
                    ? response()->json(['status' => 'error', 'message' => $user->role === 'customer' ? 'Vendor verification pending.' : 'Vendor approval required.'], 403)
                    : redirect()->route('vendor.onboarding');
            }
            return $owned;
        }

        if ($user->role !== 'admin') {
            return $request->expectsJson()
                ? response()->json(['status' => 'error', 'message' => 'Unauthorized role.'], 403)
                : redirect('/');
        }

        if ($request->filled('vendor_profile_id')) {
            $explicit = VendorProfile::find($request->input('vendor_profile_id'));
            if ($explicit) {
                return $explicit;
            }
        }

        return VendorProfile::where('shop_name', 'ProTech Solutions')->first()
            ?? VendorProfile::orderBy('id')->firstOrFail();
    }
}
