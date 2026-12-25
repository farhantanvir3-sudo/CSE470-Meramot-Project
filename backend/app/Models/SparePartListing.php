<?php

namespace App\Models;

use App\Services\GeolocationService;
use App\Services\SparePartCatalogClassifier;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * ============================================================================
 * SPARE PART MARKETPLACE LISTING MODEL
 * ============================================================================
 * Dedicated multi-vendor spare parts marketplace (eBay / AliExpress / Etel / LaptopWorld UX):
 * - Attaches each listing to a specific seller shop/branch (`shop_id`) & vendor
 * - Groups identical parts across competing sellers (`product_group_key`)
 * - Supports Etel & LaptopWorld specification options (`has_specs`, `spec_options`)
 * - Supports Limited-Time & Indefinite Offer Prices (`offer_enabled`, `offer_starts_at`,
 *   `offer_ends_at` nullable for indefinite offers, strikethrough `normal_price`,
 *   and circular red `"Sale!"` product badge)
 * - Supports AliExpress-style progressive wholesale quantity discounts
 * - Computes location-aware courier delivery fee, ETA & landed "Best Deal" total
 * ============================================================================
 */
class SparePartListing extends Model
{
    use HasFactory;

    public const MAX_INSTALLATION_QTY = 3;

    public const NON_INSTALLABLE_CATEGORIES = [
        'Tools, Consumables & Soldering',
        'Adapter & Charger',
    ];

    protected $fillable = [
        'shop_id',
        'vendor_profile_id',
        'slug',
        'product_group_key',
        'sku',
        'title',
        'part_category',
        'brand',
        'compatible_model',
        'condition_label',
        'image_url',
        'gallery_urls',
        'highlights',
        'description',
        'has_specs',
        'spec_label',
        'spec_options',
        'base_price',
        'normal_price',
        'max_price',
        'normal_max_price',
        'regular_price',
        'offer_enabled',
        'offer_price',
        'offer_discount_pct',
        'offer_starts_at',
        'offer_ends_at',
        'assembly_fee',
        'warranty_days',
        'stock_quantity',
        'sold_count',
        'returned_count',
        'wholesale_enabled',
        'wholesale_min_qty',
        'wholesale_base_discount_pct',
        'wholesale_step_qty',
        'wholesale_step_discount_pct',
        'wholesale_max_discount_pct',
        'handling_hours',
        'is_active',
    ];

    protected $casts = [
        'gallery_urls' => 'array',
        'highlights' => 'array',
        'has_specs' => 'boolean',
        'spec_options' => 'array',
        'base_price' => 'decimal:2',
        'normal_price' => 'decimal:2',
        'max_price' => 'decimal:2',
        'normal_max_price' => 'decimal:2',
        'regular_price' => 'decimal:2',
        'offer_enabled' => 'boolean',
        'offer_price' => 'decimal:2',
        'offer_discount_pct' => 'decimal:2',
        'offer_starts_at' => 'datetime',
        'offer_ends_at' => 'datetime',
        'assembly_fee' => 'decimal:2',
        'warranty_days' => 'integer',
        'stock_quantity' => 'integer',
        'sold_count' => 'integer',
        'returned_count' => 'integer',
        'wholesale_enabled' => 'boolean',
        'wholesale_min_qty' => 'integer',
        'wholesale_base_discount_pct' => 'decimal:2',
        'wholesale_step_qty' => 'integer',
        'wholesale_step_discount_pct' => 'decimal:2',
        'wholesale_max_discount_pct' => 'decimal:2',
        'handling_hours' => 'integer',
        'is_active' => 'boolean',
    ];

    public function shop()
    {
        return $this->belongsTo(RepairShop::class, 'shop_id');
    }

    public function vendorProfile()
    {
        return $this->belongsTo(VendorProfile::class, 'vendor_profile_id');
    }

    public function stockMovements()
    {
        return $this->hasMany(SparePartStockMovement::class, 'spare_part_listing_id');
    }

    public function warrantyCoverage()
    {
        return $this->hasOne(SparePartWarranty::class, 'spare_part_listing_id');
    }

    public function reviews()
    {
        return $this->hasMany(ShopReview::class, 'spare_part_listing_id');
    }

    public function hasSeparateWarranty(): bool
    {
        if ($this->relationLoaded('warrantyCoverage')) {
            return $this->warrantyCoverage !== null;
        }
        return $this->warrantyCoverage()->exists();
    }

    /**
     * Authoritative sellable quantity for this listing (or a specific variant option).
     */
    public function availableStock(?string $specCode = null): int
    {
        $overall = max(0, (int) $this->stock_quantity);

        if ($this->has_specs && $specCode !== null && trim($specCode) !== '') {
            $opt = $this->resolveSpecOption($specCode);
            if (!$opt) {
                return 0;
            }
            return min($overall, max(0, (int) ($opt['stock'] ?? $overall)));
        }

        return $overall;
    }

    public function isInStock(?string $specCode = null, int $requiredQty = 1): bool
    {
        return (bool) $this->is_active && $this->availableStock($specCode) >= max(1, $requiredQty);
    }

    /**
     * Determine whether a limited-time or indefinite promotional offer is currently active.
     * - `offer_starts_at`: "From ___" (if null, active immediately)
     * - `offer_ends_at`: "To ___" (if null/empty, stays active indefinitely!)
     */
    public function isOfferActive(?Carbon $at = null): bool
    {
        if (!$this->offer_enabled) {
            return false;
        }

        $now = $at ?: now();

        if ($this->offer_starts_at && $now->lt($this->offer_starts_at)) {
            return false;
        }

        if ($this->offer_ends_at && $now->gt($this->offer_ends_at)) {
            return false;
        }

        $normal = $this->resolvedNormalBasePrice();
        if ($this->offer_price !== null && (float) $this->offer_price > 0 && (float) $this->offer_price < $normal) {
            return true;
        }

        if ($this->offer_discount_pct !== null && (float) $this->offer_discount_pct > 0) {
            return true;
        }

        return false;
    }

    public function getHasActiveOfferAttribute(): bool
    {
        return $this->isOfferActive();
    }

    /**
     * Normal (non-sale) base price before any active offer.
     */
    public function resolvedNormalBasePrice(): float
    {
        if ($this->normal_price !== null && (float) $this->normal_price > 0) {
            return round((float) $this->normal_price, 2);
        }

        if ($this->regular_price !== null && (float) $this->regular_price > (float) $this->base_price) {
            return round((float) $this->regular_price, 2);
        }

        return round((float) $this->base_price, 2);
    }

    /**
     * Effective starting price right now (applies active offer if within From..To window, else normal price).
     */
    public function effectiveBasePrice(?Carbon $at = null): float
    {
        $normal = (float) ($this->normal_price !== null && (float) $this->normal_price > 0
            ? $this->normal_price
            : $this->base_price);

        if (!$this->isOfferActive($at)) {
            return round($normal, 2);
        }

        if ($this->offer_price !== null && (float) $this->offer_price > 0 && (float) $this->offer_price < $normal) {
            return round((float) $this->offer_price, 2);
        }

        if ($this->offer_discount_pct !== null && (float) $this->offer_discount_pct > 0) {
            return round(max(1.0, $normal * (1 - ((float) $this->offer_discount_pct / 100))), 2);
        }

        return round((float) $this->base_price, 2);
    }

    /**
     * Effective maximum spec price right now (when `has_specs` is true).
     */
    public function effectiveMaxPrice(?Carbon $at = null): ?float
    {
        if (!$this->has_specs) {
            return null;
        }

        $options = $this->normalizedSpecOptions($at);
        if (empty($options)) {
            return $this->max_price !== null ? round((float) $this->max_price, 2) : null;
        }

        return round((float) max(array_column($options, 'price')), 2);
    }

    /**
     * Normalized array of specification options when `has_specs` is true.
     * Automatically applies active offer discount if `isOfferActive()` is true.
     */
    public function normalizedSpecOptions(?Carbon $at = null): array
    {
        if (!$this->has_specs || !is_array($this->spec_options)) {
            return [];
        }

        $offerActive = $this->isOfferActive($at);
        $offerPct = $offerActive ? $this->effectiveOfferPercent() : 0.0;

        $normalized = [];
        foreach ($this->spec_options as $opt) {
            if (!is_array($opt)) {
                continue;
            }
            $name = trim((string) ($opt['name'] ?? ''));
            $rawNormalPrice = round((float) ($opt['normal_price'] ?? $opt['price'] ?? 0), 2);
            if ($name === '' || $rawNormalPrice <= 0) {
                continue;
            }
            $code = trim((string) ($opt['code'] ?? ''));
            if ($code === '') {
                $code = strtolower((string) preg_replace('/[^a-zA-Z0-9]+/', '-', $name));
            }

            $effectivePrice = $rawNormalPrice;
            if ($offerActive) {
                if (isset($opt['offer_price']) && (float) $opt['offer_price'] > 0 && (float) $opt['offer_price'] < $rawNormalPrice) {
                    $effectivePrice = round((float) $opt['offer_price'], 2);
                } elseif ($offerPct > 0) {
                    $effectivePrice = round(max(1.0, $rawNormalPrice * (1 - ($offerPct / 100))), 2);
                }
            }

            $normalized[] = [
                'code' => $code,
                'name' => $name,
                'subtitle' => trim((string) ($opt['subtitle'] ?? '')),
                'price' => $effectivePrice,
                'normal_price' => $rawNormalPrice,
                'has_offer' => $effectivePrice < $rawNormalPrice,
                'regular_price' => isset($opt['regular_price']) && (float) $opt['regular_price'] > $effectivePrice
                    ? round((float) $opt['regular_price'], 2)
                    : ($rawNormalPrice > $effectivePrice ? $rawNormalPrice : null),
                'stock' => isset($opt['stock']) ? max(0, (int) $opt['stock']) : (int) $this->stock_quantity,
            ];
        }

        return $normalized;
    }

    /**
     * Percentage discount implied by the active offer (`offer_discount_pct` or `(normal - offer)/normal`).
     */
    public function effectiveOfferPercent(): float
    {
        if ($this->offer_discount_pct !== null && (float) $this->offer_discount_pct > 0) {
            return round((float) $this->offer_discount_pct, 2);
        }

        $normal = $this->resolvedNormalBasePrice();
        if ($normal > 0 && $this->offer_price !== null && (float) $this->offer_price > 0 && (float) $this->offer_price < $normal) {
            return round((($normal - (float) $this->offer_price) / $normal) * 100, 2);
        }

        return 0.0;
    }

    /**
     * Human-readable offer validity window label for UI badges.
     */
    public function offerWindowLabel(): ?string
    {
        if (!$this->isOfferActive()) {
            return null;
        }

        if ($this->offer_ends_at) {
            return 'Limited Offer · Ends ' . $this->offer_ends_at->format('M j, Y');
        }

        return 'Special Offer · Ongoing';
    }

    /**
     * Resolve a specific spec option by code or case-insensitive name.
     */
    public function resolveSpecOption(?string $specCode): ?array
    {
        if (!$this->has_specs) {
            return null;
        }

        $options = $this->normalizedSpecOptions();
        if (empty($options)) {
            return null;
        }

        $needle = strtolower(trim((string) $specCode));
        if ($needle === '') {
            return null;
        }

        foreach ($options as $opt) {
            if (strtolower($opt['code']) === $needle || strtolower($opt['name']) === $needle) {
                return $opt;
            }
        }

        return null;
    }

    /**
     * Resolve active unit price before wholesale discount (respecting active offer & spec selection).
     */
    public function resolveUnitPrice(?string $specCode = null): float
    {
        if ($this->has_specs && $specCode !== null && trim($specCode) !== '') {
            $opt = $this->resolveSpecOption($specCode);
            if ($opt) {
                return (float) $opt['price'];
            }
        }

        return $this->effectiveBasePrice();
    }

    /**
     * AliExpress-style progressive wholesale discount percentage:
     * Example default: 5% at 100+ qty, +2% more for every additional 100 qty, capped at max%.
     */
    public function calculateWholesaleDiscountPct(int $quantity): float
    {
        if (!$this->wholesale_enabled) {
            return 0.0;
        }

        $minQty = max(2, (int) ($this->wholesale_min_qty ?: 100));
        if ($quantity < $minQty) {
            return 0.0;
        }

        $basePct = max(0.0, (float) ($this->wholesale_base_discount_pct ?? 5.0));
        $stepQty = max(1, (int) ($this->wholesale_step_qty ?: 100));
        $stepPct = max(0.0, (float) ($this->wholesale_step_discount_pct ?? 2.0));
        $maxPct = max($basePct, min(80.0, (float) ($this->wholesale_max_discount_pct ?: 25.0)));

        $extraSteps = intdiv($quantity - $minQty, $stepQty);
        $pct = $basePct + ($extraSteps * $stepPct);

        return round(min($maxPct, $pct), 2);
    }

    /**
     * Full pricing breakdown for a given quantity & optional spec code.
     */
    public function calculatePricingBreakdown(int $quantity = 1, ?string $specCode = null): array
    {
        $qty = max(1, $quantity);
        $selectedSpec = $this->resolveSpecOption($specCode);
        $offerActive = $this->isOfferActive();

        $normalUnitPrice = $selectedSpec
            ? (float) ($selectedSpec['normal_price'] ?? $selectedSpec['price'])
            : $this->resolvedNormalBasePrice();

        $rawUnitPrice = $selectedSpec
            ? (float) $selectedSpec['price']
            : $this->effectiveBasePrice();

        $discountPct = $this->calculateWholesaleDiscountPct($qty);
        $effectiveUnitPrice = $discountPct > 0
            ? round($rawUnitPrice * (1 - ($discountPct / 100)), 2)
            : $rawUnitPrice;

        $rawSubtotal = round($rawUnitPrice * $qty, 2);
        $subtotal = round($effectiveUnitPrice * $qty, 2);
        $wholesaleSavings = max(0.0, round($rawSubtotal - $subtotal, 2));
        $offerSavings = ($offerActive && $normalUnitPrice > $rawUnitPrice)
            ? round(($normalUnitPrice - $rawUnitPrice) * $qty, 2)
            : 0.0;

        return [
            'quantity' => $qty,
            'spec_code' => $selectedSpec['code'] ?? null,
            'spec_name' => $selectedSpec['name'] ?? null,
            'normal_unit_price' => $normalUnitPrice,
            'raw_unit_price' => $rawUnitPrice,
            'has_active_offer' => $offerActive && ($normalUnitPrice > $rawUnitPrice),
            'offer_savings' => $offerSavings,
            'wholesale_discount_pct' => $discountPct,
            'effective_unit_price' => $effectiveUnitPrice,
            'raw_subtotal' => $rawSubtotal,
            'subtotal' => $subtotal,
            'wholesale_savings' => $wholesaleSavings,
            'is_wholesale_applied' => $discountPct > 0,
        ];
    }

    /**
     * Build AliExpress-style visual wholesale tier cards for product detail & vendor preview.
     */
    public function wholesaleTiersPreview(?float $unitPrice = null): array
    {
        if (!$this->wholesale_enabled) {
            return [];
        }

        $price = $unitPrice !== null && $unitPrice > 0 ? $unitPrice : $this->effectiveBasePrice();
        $minQty = max(2, (int) ($this->wholesale_min_qty ?: 100));
        $stepQty = max(1, (int) ($this->wholesale_step_qty ?: 100));

        $tiers = [
            [
                'min_qty' => 1,
                'max_qty' => $minQty - 1,
                'range_label' => '1 – ' . ($minQty - 1) . ' pcs',
                'discount_pct' => 0.0,
                'unit_price' => round($price, 2),
            ],
        ];

        for ($i = 0; $i < 4; $i++) {
            $tierStart = $minQty + ($i * $stepQty);
            $tierEnd = $i < 3 ? ($tierStart + $stepQty - 1) : null;
            $pct = $this->calculateWholesaleDiscountPct($tierStart);
            $tiers[] = [
                'min_qty' => $tierStart,
                'max_qty' => $tierEnd,
                'range_label' => $tierEnd
                    ? ($tierStart . ' – ' . $tierEnd . ' pcs')
                    : ('≥ ' . $tierStart . ' pcs'),
                'discount_pct' => $pct,
                'unit_price' => round($price * (1 - ($pct / 100)), 2),
            ];
        }

        return $tiers;
    }

    /**
     * Calculate Haversine distance, courier delivery charge, and estimated delivery ETA
     * between the seller shop and customer's active location.
     */
    public static function calculateDeliveryQuote(
        ?RepairShop $shop,
        array $customerLocation = [],
        string $deliveryType = 'REGULAR',
        int $handlingHours = 1
    ): array {
        $custLat = isset($customerLocation['lat']) && is_numeric($customerLocation['lat'])
            ? (float) $customerLocation['lat']
            : null;
        $custLng = isset($customerLocation['lng']) && is_numeric($customerLocation['lng'])
            ? (float) $customerLocation['lng']
            : null;

        if ($custLat === null || $custLng === null) {
            $fallbackLookup = ($customerLocation['area'] ?? '') ?: (($customerLocation['city'] ?? '') ?: 'Banani');
            $coords = GeolocationService::getAreaCoordinates((string) $fallbackLookup)
                ?? GeolocationService::getAreaCoordinates((string) ($customerLocation['city'] ?? 'Dhaka'))
                ?? ['lat' => 23.7937, 'lng' => 90.4066];
            $custLat = (float) $coords['lat'];
            $custLng = (float) $coords['lng'];
        }

        $shopLat = ($shop && $shop->latitude !== null) ? (float) $shop->latitude : null;
        $shopLng = ($shop && $shop->longitude !== null) ? (float) $shop->longitude : null;

        if ($shopLat === null || $shopLng === null) {
            $shopLookup = ($shop?->area ?: $shop?->city) ?: 'Dhaka';
            $shopCoords = GeolocationService::getAreaCoordinates((string) $shopLookup)
                ?? ['lat' => 23.8103, 'lng' => 90.4125];
            $shopLat = (float) $shopCoords['lat'];
            $shopLng = (float) $shopCoords['lng'];
        }

        $distanceKm = GeolocationService::calculateDistance($custLat, $custLng, $shopLat, $shopLng);
        $prepMinutes = max(15, $handlingHours * 30);

        if ($distanceKm <= 3.5) {
            $regularFee = 50.0;
            $transitMinutes = 35;
            $zoneLabel = 'Hyperlocal Courier';
        } elseif ($distanceKm <= 8.5) {
            $regularFee = 70.0;
            $transitMinutes = 55;
            $zoneLabel = 'Same-City Rider';
        } elseif ($distanceKm <= 18.0) {
            $regularFee = 95.0;
            $transitMinutes = 90;
            $zoneLabel = 'Metro Dispatch';
        } elseif ($distanceKm <= 45.0) {
            $regularFee = 130.0;
            $transitMinutes = 210;
            $zoneLabel = 'Suburban Hub';
        } elseif ($distanceKm <= 150.0) {
            $regularFee = 175.0;
            $transitMinutes = 720;
            $zoneLabel = 'Regional Linehaul';
        } else {
            $regularFee = 220.0;
            $transitMinutes = 1200;
            $zoneLabel = 'Inter-District Courier';
        }

        $expressFee = $regularFee + 70.0;
        $isExpress = strtoupper($deliveryType) === 'EXPRESS';
        $selectedFee = $isExpress ? $expressFee : $regularFee;

        $totalMinutes = $isExpress
            ? max(25, (int) round(($prepMinutes + $transitMinutes) * 0.65))
            : ($prepMinutes + $transitMinutes);

        if ($totalMinutes <= 90) {
            $etaLabel = $totalMinutes . ' min';
        } elseif ($totalMinutes <= 360) {
            $etaLabel = 'Same day · ~' . max(2, (int) round($totalMinutes / 60)) . ' hrs';
        } elseif ($totalMinutes <= 900) {
            $etaLabel = 'Next day · ~' . (int) round($totalMinutes / 60) . ' hrs';
        } else {
            $etaLabel = '1–2 days · ~' . (int) round($totalMinutes / 60) . ' hrs';
        }

        return [
            'distance_km' => round($distanceKm, 2),
            'distance_formatted' => GeolocationService::formatDistance($distanceKm),
            'delivery_fee' => round($selectedFee, 2),
            'regular_delivery_fee' => round($regularFee, 2),
            'express_delivery_fee' => round($expressFee, 2),
            'eta_minutes' => $totalMinutes,
            'eta_label' => $etaLabel,
            'zone_label' => $zoneLabel,
            'is_same_city' => $shop && !empty($customerLocation['city'])
                ? strcasecmp((string) $shop->city, (string) $customerLocation['city']) === 0
                : ($distanceKm <= 25.0),
        ];
    }

    /**
     * Convenience landed-cost calculation (`effective subtotal + delivery fee`) for a location.
     */
    public function calculateLandedQuote(
        array $customerLocation = [],
        int $quantity = 1,
        ?string $specCode = null,
        string $deliveryType = 'REGULAR'
    ): array {
        $shop = $this->relationLoaded('shop')
            ? $this->shop
            : $this->shop()->with('vendorProfile')->first();
        $pricing = $this->calculatePricingBreakdown($quantity, $specCode);
        $delivery = self::calculateDeliveryQuote(
            $shop,
            $customerLocation,
            $deliveryType,
            (int) ($this->handling_hours ?: 1)
        );
        $feeRatePct = \App\Services\MarketplacePricingService::resolveOrderFeeRatePct($shop, $customerLocation, [
            'item_type' => 'spare_part',
            'part_category' => $this->part_category,
        ]);
        $platformFee = round($pricing['subtotal'] * ($feeRatePct / 100.0), 2);
        $itemsPlusDelivery = round($pricing['subtotal'] + $delivery['delivery_fee'], 2);
        $subtotalAmount = round($pricing['subtotal'] + $delivery['delivery_fee'] + $platformFee, 2);

        return array_merge($pricing, $delivery, [
            'platform_fee_rate_pct' => $feeRatePct,
            'platform_fee' => $platformFee,
            'items_plus_delivery' => $itemsPlusDelivery,
            'subtotal_amount' => $subtotalAmount,
            'landed_total' => $subtotalAmount,
            'landed_unit_equivalent' => round($subtotalAmount / max(1, $quantity), 2),
        ]);
    }

    /**
     * Allowed "very close" tolerance (in BDT) around the lowest landed total so two or more
     * competing deals whose total landed prices match or are nearly identical both earn "Best Deal".
     * Uses 2% of lowest landed total, bounded between ৳10 and ৳50.
     */
    public static function bestDealTolerance(float $bestLandedTotal): float
    {
        if ($bestLandedTotal <= 0) {
            return 10.0;
        }

        return min(50.0, max(10.0, round($bestLandedTotal * 0.02, 2)));
    }

    /**
     * Whether this spare part is eligible for optional branch/workshop installation
     * (either at a vendor-configured fixed fee or via per-unit vendor quote).
     * Excludes raw tools/consumables/chargers and pure spare-parts wholesalers.
     */
    public function isEligibleForInstallation(?RepairShop $shopOverride = null): bool
    {
        $category = trim((string) ($this->part_category ?? ''));
        if (in_array($category, self::NON_INSTALLABLE_CATEGORIES, true)) {
            return false;
        }

        $title = (string) ($this->title ?? '');
        if (preg_match('/(\bflux\b|\bsolder|\bpaste\b|screwdriver|tweezer|\btape\b|\bglue\b|adhesive|multimeter|\bcleaner\b|isopropyl|\bmat\b|\bcharger\b|power\s*adapter|wall\s*adapter)/i', $title)) {
            return false;
        }

        $shop = $shopOverride ?? ($this->relationLoaded('shop')
            ? $this->shop
            : ($this->shop_id ? $this->shop()->with('vendorProfile', 'servicePackages', 'services')->first() : null));

        if ($shop && $shop->isPureSparePartsWholesaler()) {
            return false;
        }

        return true;
    }

    /**
     * Alias preserving existing call sites/tests for workshop installation eligibility.
     */
    public function supportsWorkshopInstallation(): bool
    {
        return $this->isEligibleForInstallation();
    }

    /**
     * Maximum retail order quantity eligible for optional workshop installation.
     * Bulk/wholesale quantities (> 3 units or >= wholesale minimum) must order parts-only supply.
     */
    public function maxInstallationQuantity(): int
    {
        $cap = self::MAX_INSTALLATION_QTY;
        if (!empty($this->wholesale_enabled) && (int) ($this->wholesale_min_qty ?? 100) > 1) {
            $cap = min($cap, (int) $this->wholesale_min_qty - 1);
        }

        return max(1, $cap);
    }

    /**
     * Check whether a specific order quantity qualifies for workshop installation.
     */
    public function isQuantityEligibleForInstallation(int $qty, ?RepairShop $shopOverride = null): bool
    {
        return $qty >= 1
            && $qty <= $this->maxInstallationQuantity()
            && $this->isEligibleForInstallation($shopOverride);
    }

    /**
     * Resolve workshop installation eligibility & pricing mode for this spare part:
     * - `NONE`: ineligible (tool/charger/pure wholesaler)
     * - `FIXED`: vendor already configured a per-unit installation charge (part assembly_fee,
     *            branch category rate, or matching installation service)
     * - `QUOTE_REQUIRED`: eligible part without pre-set installation fee; vendor quotes per qty
     *
     * @return array{eligible: bool, mode: string, fee_per_unit: ?float, source: ?string}
     */
    public function resolveInstallationPricing(?RepairShop $shopOverride = null): array
    {
        $shop = $shopOverride ?? ($this->relationLoaded('shop')
            ? $this->shop
            : ($this->shop_id ? $this->shop()->with('vendorProfile', 'servicePackages', 'services')->first() : null));

        if (!$this->isEligibleForInstallation($shop)) {
            return [
                'eligible' => false,
                'mode' => 'NONE',
                'fee_per_unit' => null,
                'source' => null,
            ];
        }

        if ((float) ($this->assembly_fee ?? 0) > 0) {
            return [
                'eligible' => true,
                'mode' => 'FIXED',
                'fee_per_unit' => round((float) $this->assembly_fee, 2),
                'source' => 'part_listing',
            ];
        }

        if ($shop) {
            $catRate = $shop->getPartCategoryInstallationRate((string) ($this->part_category ?? ''));
            if ($catRate !== null && $catRate > 0) {
                return [
                    'eligible' => true,
                    'mode' => 'FIXED',
                    'fee_per_unit' => $catRate,
                    'source' => 'category_rate',
                ];
            }

            $keywords = $this->categoryInstallationKeywords();
            if (!empty($keywords)) {
                $services = $shop->relationLoaded('services')
                    ? $shop->services
                    : $shop->services()->where('is_active', true)->get();

                $partPrice = (float) ($this->effectiveBasePrice() ?? $this->base_price ?? 0);
                foreach ($services as $svc) {
                    if (isset($svc->is_active) && !$svc->is_active) {
                        continue;
                    }
                    $svcName = strtolower((string) ($svc->name ?? $svc->service_name ?? ''));
                    $pricingType = strtoupper(trim((string) ($svc->pricing_type ?? 'FIXED')));
                    if ($pricingType !== 'FIXED' || !preg_match('/\b(install|installation|fitting|assembly|labor)\b/i', $svcName)) {
                        continue;
                    }
                    $matchesKeyword = false;
                    foreach ($keywords as $kw) {
                        if (str_contains($svcName, $kw)) {
                            $matchesKeyword = true;
                            break;
                        }
                    }
                    if (!$matchesKeyword) {
                        continue;
                    }
                    $svcFee = method_exists($svc, 'effectivePrice')
                        ? (float) $svc->effectivePrice()
                        : (float) ($svc->price ?? 0);
                    if ($svcFee > 0 && ($partPrice <= 0 || $svcFee < $partPrice)) {
                        return [
                            'eligible' => true,
                            'mode' => 'FIXED',
                            'fee_per_unit' => round($svcFee, 2),
                            'source' => 'shop_service',
                        ];
                    }
                }
            }
        }

        return [
            'eligible' => true,
            'mode' => 'QUOTE_REQUIRED',
            'fee_per_unit' => null,
            'source' => 'vendor_quote',
        ];
    }

    /**
     * Keywords matching vendor ShopService installation rows for a spare-part category.
     *
     * @return array<int, string>
     */
    private function categoryInstallationKeywords(): array
    {
        return match (trim((string) ($this->part_category ?? ''))) {
            'Display & Touch' => ['display', 'screen', 'touch', 'lcd', 'oled'],
            'Battery', 'Laptop Battery' => ['battery', 'cell'],
            'Charging Port & Flex' => ['charging port', 'port', 'flex', 'type-c', 'usb'],
            'Camera & Lens' => ['camera', 'lens'],
            'Backshell & Housing' => ['backshell', 'housing', 'back glass', 'frame'],
            'SIM Tray & Small Parts' => ['sim', 'tray'],
            'Laptop Keyboard' => ['keyboard'],
            'Laptop Cooling Fan' => ['fan', 'cooling', 'thermal'],
            'PC Display, Cable & Board' => ['display', 'screen', 'board', 'motherboard'],
            'SSD, RAM & Storage' => ['ssd', 'ram', 'storage', 'nvme', 'upgrade'],
            'Laptop Speaker' => ['speaker', 'audio'],
            'Laptop Casing & Touchpad' => ['casing', 'touchpad', 'hinge', 'palmrest'],
            default => [],
        };
    }

    /**
     * Returns true when a candidate landed total matches or is within the close-price window of the best deal.
     */
    public static function isWithinBestDealWindow(float $candidateLandedTotal, float $bestLandedTotal): bool
    {
        return ($candidateLandedTotal - $bestLandedTotal) <= (self::bestDealTolerance($bestLandedTotal) + 0.001);
    }

    /**
     * Normalizes product titles into a canonical group key so competing vendor listings
     * automatically match for multi-seller Best Deal tagging.
     */
    public static function canonicalizeGroupKey(string $rawTitle): string
    {
        return SparePartCatalogClassifier::canonicalizeGroupKey($rawTitle);
    }

    /**
     * Clean scraped marketplace noise prefixes/suffixes, fix common catalog typos,
     * and append missing component nouns when scraped listings only named compatible device models.
     */
    public static function cleanCatalogTitle(string $rawTitle, string $partCategory = ''): string
    {
        return SparePartCatalogClassifier::cleanTitle($rawTitle, $partCategory);
    }

    /**
     * Strictly reject entire devices (phones, tablets, full laptops, Mini PCs, Bluetooth speakers),
     * external non-repair consumer accessories (stands, USB cooling pads, USB hubs), and QA/service placeholders.
     */
    public static function isWholeDeviceOrInvalidSeedItem(
        string $rawTitle,
        string $rawCategory = '',
        float $basePrice = 0.0
    ): bool {
        return SparePartCatalogClassifier::isWholeDeviceOrInvalidSeedItem($rawTitle, $rawCategory, $basePrice);
    }

    /**
     * Normalize noisy/duplicate catalog categories into clean canonical spare-part & tool categories.
     */
    public static function normalizePartCategory(string $rawCategory, string $title = ''): string
    {
        return SparePartCatalogClassifier::normalizeCategory($rawCategory, $title);
    }

    /**
     * Resolve an accurate category- and brand-matched local product image when an item has no valid image URL
     * or previously fell back to an unrelated display thumbnail.
     */
    public static function resolveCategoryFallbackImage(string $category, string $title = '', string $brand = ''): string
    {
        return SparePartCatalogClassifier::fallbackImage($category, $title, $brand);
    }

    /**
     * Detect broken relative paths, missing local assets, generic/placeholder graphics,
     * cross-brand image filenames, and wrong-component filenames.
     */
    public static function isMismatchedOrInvalidImageUrl(
        string $imageUrl,
        string $category,
        string $title,
        string $brand = ''
    ): bool {
        return SparePartCatalogClassifier::isMismatchedOrInvalidImageUrl($imageUrl, $category, $title, $brand);
    }

    /**
     * Resolve a verified product image URL for seeding.
     */
    public static function resolveListingImageUrl(
        string $rawImageUrl,
        string $category,
        string $title,
        string $brand = '',
        string $src = '',
        string $extId = ''
    ): string {
        return SparePartCatalogClassifier::resolveListingImageUrl($rawImageUrl, $category, $title, $brand, $src, $extId);
    }

    /**
     * Normalize dead external hosts (e.g. laptopbd.net) on read to clean local studio fallbacks.
     */
    public function getImageUrlAttribute(?string $value): ?string
    {
        $trimmed = trim((string) $value);
        if ($trimmed === '' || preg_match('/^https?:\/\/(?:www\.)?laptopbd\.net\b/i', $trimmed) === 1) {
            return $this->fallbackImageUrl();
        }

        return $value;
    }

    public function getDisplayImageUrlAttribute(): string
    {
        return $this->image_url ?: $this->fallbackImageUrl();
    }

    public function getGalleryUrlsAttribute($value): ?array
    {
        if ($value === null) {
            return null;
        }

        $items = is_string($value) ? json_decode($value, true) : $value;
        if (!is_array($items)) {
            return null;
        }

        $fallback = null;
        return array_values(array_map(function ($url) use (&$fallback) {
            $trimmed = trim((string) $url);
            if ($trimmed === '' || preg_match('/^https?:\/\/(?:www\.)?laptopbd\.net\b/i', $trimmed) === 1) {
                $fallback ??= $this->fallbackImageUrl();
                return $fallback;
            }
            return $url;
        }, $items));
    }

    /**
     * Instance fallback image URL safe for `<img>` onerror handlers and gallery defaults.
     */
    public function fallbackImageUrl(): string
    {
        return SparePartCatalogClassifier::fallbackImage(
            (string) ($this->part_category ?? 'Display & Touch'),
            (string) ($this->title ?? ''),
            (string) ($this->brand ?? '')
        );
    }

    /**
     * Extract specific hardware/component brands from product titles when `brand` was left generic.
     */
    public static function inferSpecificBrandFromTitle(string $title, string $currentBrand = ''): string
    {
        return SparePartCatalogClassifier::inferBrand($title, $currentBrand);
    }

    /**
     * Normalize generic brands across existing `spare_part_listings` rows.
     */
    public static function normalizeGenericBrandsInDatabase(): int
    {
        return SparePartCatalogClassifier::normalizeGenericBrandsInDatabase();
    }
}
