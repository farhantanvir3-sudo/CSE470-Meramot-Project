<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

/**
 * ============================================================================
 * FEATURE R6: Advanced Repair Shop Search & Multi-Parameter Filtering
 * ============================================================================
 * Assigned Member: Shanid Sajjatuz Islam [Student ID: 23201465]
 * Multi-Branch & Dual-Address Architecture: Farhan Tanvir [Student ID: 22299179]
 * Sprint: Sprint 1 (Nov 1 – Nov 12, 2026)
 * Architectural Layer: Model (RepairShop)
 * Associated Controller: ShopDiscoveryController, VendorOnboardingController
 * View: frontend/views/shops/explore.blade.php, frontend/views/shops/show.blade.php
 * ============================================================================
 */
class RepairShop extends Model
{
    use HasFactory;

    protected $fillable = [
        'vendor_profile_id',
        'osm_id',
        'name',
        'slug',
        'is_branch',
        'branch_name',
        'description',
        'address',
        'gps_address',
        'same_as_gps_location',
        'city',
        'area',
        'latitude',
        'longitude',
        'rating',
        'review_count',
        'price_level',
        'inspection_fee',
        'base_labor_fee',
        'pickup_fee',
        'express_fee',
        'opening_days',
        'opening_hours',
        'opening_hours_text',
        'offer_summary',
        'result_tag',
        'eta_minutes',
        'has_deals',
        'has_voucher',
        'free_delivery',
        'is_featured',
        'featured_at',
        'is_active',
        'is_public',
        'setup_complete',
        'accepts_direct_orders',
        'supports_pickup',
        'supports_onsite_repair',
        'delivery_radius_km',
        'phone',
        'email',
        'logo_url',
        'banner_url',
        'categories',
        'specialties',
        'part_installation_rates',
        'ai_suggestions_enabled',
    ];

    /**
     * Hide private GPS approximate location text from raw public JSON serialization
     * while keeping Haversine distance calculations operational server-side.
     */
    protected $hidden = [
        'gps_address',
    ];

    protected $casts = [
        'is_branch' => 'boolean',
        'same_as_gps_location' => 'boolean',
        'latitude' => 'decimal:8',
        'longitude' => 'decimal:8',
        'rating' => 'decimal:2',
        'review_count' => 'integer',
        'price_level' => 'integer',
        'inspection_fee' => 'decimal:2',
        'base_labor_fee' => 'decimal:2',
        'pickup_fee' => 'decimal:2',
        'express_fee' => 'decimal:2',
        'delivery_radius_km' => 'decimal:2',
        'eta_minutes' => 'integer',
        'has_deals' => 'boolean',
        'is_featured' => 'boolean',
        'featured_at' => 'datetime',
        'is_active' => 'boolean',
        'is_public' => 'boolean',
        'setup_complete' => 'boolean',
        'accepts_direct_orders' => 'boolean',
        'supports_pickup' => 'boolean',
        'supports_onsite_repair' => 'boolean',
        'has_voucher' => 'boolean',
        'free_delivery' => 'boolean',
        'categories' => 'array',
        'specialties' => 'array',
        'part_installation_rates' => 'array',
        'ai_suggestions_enabled' => 'boolean',
    ];

    public function vendorProfile()
    {
        return $this->belongsTo(VendorProfile::class, 'vendor_profile_id');
    }

    public function reviews()
    {
        return $this->hasMany(ShopReview::class);
    }

    public function services()
    {
        return $this->hasMany(ShopService::class, 'shop_id');
    }

    public function aiServiceSuggestions()
    {
        return $this->hasMany(AiServiceSuggestion::class, 'repair_shop_id');
    }

    public static function hasPackageDealColumns(): bool
    {
        static $cached = null;
        if ($cached !== null && !app()->environment('testing')) {
            return $cached;
        }

        if (app()->environment('testing')) {
            return Schema::hasTable('repair_shop_service_package')
                && Schema::hasColumn('repair_shop_service_package', 'deal_enabled');
        }

        $exists = (bool) \Illuminate\Support\Facades\Cache::remember(
            'meramot.schema.repair_shop_pkg_deal_cols',
            3600,
            fn () => Schema::hasTable('repair_shop_service_package')
                && Schema::hasColumn('repair_shop_service_package', 'deal_enabled')
        );
        $cached = $exists;

        return $exists;
    }

    public function servicePackages()
    {
        $relation = $this->belongsToMany(ServicePackage::class, 'repair_shop_service_package')->withTimestamps();

        if (static::hasPackageDealColumns()) {
            $relation->withPivot([
                'deal_enabled',
                'deal_price',
                'deal_discount_pct',
                'deal_starts_at',
                'deal_ends_at',
            ]);
        }

        return $relation;
    }

    public function carts()
    {
        return $this->hasMany(Cart::class, 'shop_id');
    }

    public function repairJobs()
    {
        return $this->hasMany(RepairJob::class, 'shop_id');
    }

    public function sparePartListings()
    {
        return $this->hasMany(SparePartListing::class, 'shop_id');
    }

    public function branchVouchers()
    {
        return $this->belongsToMany(Voucher::class, 'voucher_shops', 'shop_id', 'voucher_id')
            ->withTimestamps();
    }

    public function excludedFromVouchers()
    {
        return $this->belongsToMany(Voucher::class, 'voucher_excluded_shops', 'shop_id', 'voucher_id')
            ->withTimestamps();
    }

    /**
     * Resolved collection of active Vouchers applicable to this shop branch.
     */
    public function availableVouchers()
    {
        if ($this->relationLoaded('available_vouchers')) {
            return $this->getRelation('available_vouchers');
        }

        return app(\App\Services\VoucherService::class)->getAvailableVouchersForShop($this);
    }

    /**
     * Public vendor-provided storefront address.
     * If `same_as_gps_location` is true, returns `gps_address` (which equals `address`).
     * Otherwise returns ONLY the vendor-provided `address`, keeping raw GPS pin private.
     */
    public function getPublicAddressAttribute(): string
    {
        if ($this->same_as_gps_location && !empty($this->gps_address)) {
            return $this->gps_address;
        }

        if (!empty($this->address)) {
            return $this->address;
        }

        return collect([$this->area, $this->city])->filter()->implode(', ') ?: 'Bangladesh';
    }

    /**
     * Externalized safe image URL for shop logos (proxies raster data URIs via MediaProxyController).
     */
    public function getDisplayLogoSrcAttribute(): ?string
    {
        $raw = trim((string) ($this->logo_url ?? ''));
        if ($raw === '' || preg_match('/[\x00-\x1F\x7F]/', $raw)) {
            return null;
        }

        if (preg_match('/^data:image\/(jpeg|jpg|png|webp|gif|avif);base64,/i', $raw)) {
            return route('media.shop-logo', [
                'shop' => $this->id,
                'v' => substr(md5($raw), 0, 10),
            ]);
        }

        if (str_starts_with($raw, '//') || preg_match('/^(?:data|javascript|vbscript):/i', $raw)) {
            return null;
        }

        return $raw;
    }

    /**
     * Exact branch tag label to display on shop tiles when branching is enabled.
     */
    public function getDisplayBranchTagAttribute(): ?string
    {
        if ($this->is_branch && !empty($this->branch_name)) {
            return $this->branch_name;
        }

        return null;
    }

    /**
     * Fetch other active branches owned by the same vendor brand.
     */
    public function siblingBranches()
    {
        if (!$this->vendor_profile_id) {
            return collect();
        }

        return static::where('vendor_profile_id', $this->vendor_profile_id)
            ->where('id', '!=', $this->id)
            ->where('is_active', true)
            ->orderBy('city')
            ->orderBy('branch_name')
            ->get();
    }

    /**
     * Effective platform fee percentage (5% to 10% max) configured by Admin on this workshop.
     */
    public function effectiveCommissionRatePct(): float
    {
        $profile = $this->relationLoaded('vendorProfile')
            ? $this->vendorProfile
            : $this->vendorProfile()->first();

        if ($profile) {
            return $profile->effectiveCommissionRatePct();
        }

        return VendorProfile::DEFAULT_COMMISSION_RATE;
    }

    /**
     * Normalized uppercase capability tags stored on this storefront.
     *
     * @return string[]
     */
    private function normalizedCategoryTags(): array
    {
        return array_values(array_unique(array_filter(array_map(
            fn ($item) => strtoupper(trim((string) $item)),
            (array) ($this->categories ?? [])
        ))));
    }

    /**
     * Whether this workshop supports platform Courier Pickup & Return logistics.
     */
    public function supportsCourierPickup(): bool
    {
        $cats = $this->normalizedCategoryTags();
        if (!empty($cats)) {
            return in_array('COURIER_PICKUP', $cats, true);
        }

        return (bool) $this->supports_pickup;
    }

    /**
     * Whether customers can walk into this workshop for on-site repair without delivery.
     */
    public function supportsInShopRepair(): bool
    {
        $cats = $this->normalizedCategoryTags();
        if (!empty($cats)) {
            return in_array('IN_SHOP_REPAIR', $cats, true);
        }

        return (bool) ($this->supports_onsite_repair ?? true);
    }

    /**
     * Whether this storefront sells replacement hardware / wholesale spare parts.
     */
    public function supportsSpareParts(): bool
    {
        return in_array('SPARE_PARTS', $this->normalizedCategoryTags(), true);
    }

    /**
     * Whether this workshop offers model-independent Fixed-Price Repair Packages.
     */
    public function supportsFixedPackages(): bool
    {
        if ($this->relationLoaded('vendorProfile') && $this->vendorProfile && $this->vendorProfile->provides_fixed_packages === true) {
            return true;
        }

        if ($this->relationLoaded('servicePackages')) {
            return $this->servicePackages->isNotEmpty();
        }

        return $this->servicePackages()->exists();
    }

    /**
     * Whether customers can book device repairs (via courier, in-shop walk-in, or fixed packages).
     */
    public function supportsRepairBookings(): bool
    {
        return $this->supportsCourierPickup()
            || $this->supportsInShopRepair()
            || $this->supportsFixedPackages();
    }

    /**
     * Whether this store operates strictly as a Spare Parts Wholesaler / Store without repair bench services.
     */
    public function isPureSparePartsWholesaler(): bool
    {
        return $this->supportsSpareParts() && !$this->supportsRepairBookings();
    }

    /**
     * Reusable condition for spare part listings that are active and on a sale price.
     */
    public static function applySparePartsOnSaleCondition(\Illuminate\Database\Eloquent\Builder $spQ, ?\Illuminate\Support\Carbon $at = null): void
    {
        $now = $at ?: now();
        $spQ->where('is_active', true)
            ->where('offer_enabled', true)
            ->where(function ($dateQ) use ($now) {
                $dateQ->whereNull('offer_starts_at')->orWhere('offer_starts_at', '<=', $now);
            })
            ->where(function ($dateQ) use ($now) {
                $dateQ->whereNull('offer_ends_at')->orWhere('offer_ends_at', '>=', $now);
            })
            ->where(function ($priceQ) {
                $priceQ->where(function ($pq) {
                    $pq->whereNotNull('offer_price')
                        ->where('offer_price', '>', 0)
                        ->where(function ($inner) {
                            $inner->where(function ($withNorm) {
                                $withNorm->whereNotNull('normal_price')
                                    ->whereColumn('offer_price', '<', 'normal_price');
                            })->orWhere(function ($withoutNorm) {
                                $withoutNorm->whereNull('normal_price')
                                    ->whereColumn('offer_price', '<', 'base_price');
                            });
                        });
                })
                ->orWhere(function ($pq) {
                    $pq->whereNotNull('offer_discount_pct')
                        ->where('offer_discount_pct', '>', 0);
                })
                ->orWhere(function ($pq) {
                    $pq->whereNotNull('normal_price')
                        ->whereColumn('normal_price', '>', 'base_price');
                })
                ->orWhere(function ($pq) {
                    $pq->whereNotNull('regular_price')
                        ->whereColumn('regular_price', '>', 'base_price');
                });
            });
    }

    /**
     * Whether this workshop/store has active spare part listings currently on a sale price.
     */
    public function hasSparePartsOnSale(?\Illuminate\Support\Carbon $at = null): bool
    {
        if (isset($this->attributes['has_sale_parts'])) {
            return (bool) $this->attributes['has_sale_parts'];
        }

        if (!$this->supportsSpareParts()) {
            return false;
        }

        if ($this->relationLoaded('sparePartListings')) {
            return $this->sparePartListings->contains(function ($listing) use ($at) {
                return (bool) $listing->is_active
                    && (bool) $listing->isOfferActive($at)
                    && (float) $listing->resolvedNormalBasePrice() > (float) $listing->effectiveBasePrice($at);
            });
        }

        return $this->sparePartListings()
            ->where(function ($spQ) use ($at) {
                static::applySparePartsOnSaleCondition($spQ, $at);
            })
            ->exists();
    }

    /**
     * Scope query to only shops that have active spare parts on sale price.
     */
    public function scopeHasSparePartsOnSale(\Illuminate\Database\Eloquent\Builder $query, ?\Illuminate\Support\Carbon $at = null): \Illuminate\Database\Eloquent\Builder
    {
        return $query->whereHas('sparePartListings', function ($spQ) use ($at) {
            static::applySparePartsOnSaleCondition($spQ, $at);
        });
    }

    /**
     * Reusable condition for active service deals (promotional pricing on services).
     */
    public static function applyServiceDealCondition(\Illuminate\Database\Eloquent\Builder $sQ, ?\Illuminate\Support\Carbon $at = null): void
    {
        $now = $at ?: now();
        $sQ->where('is_active', true)
            ->where('deal_enabled', true)
            ->where(function ($w) use ($now) {
                $w->whereNull('deal_starts_at')->orWhere('deal_starts_at', '<=', $now);
            })
            ->where(function ($w) use ($now) {
                $w->whereNull('deal_ends_at')->orWhere('deal_ends_at', '>=', $now);
            })
            ->where(function ($w) {
                $w->where(function ($p) {
                    $p->whereNotNull('deal_price')->where('deal_price', '>', 0);
                })->orWhere(function ($pct) {
                    $pct->whereNotNull('deal_discount_pct')->where('deal_discount_pct', '>', 0);
                });
            });
    }

    /**
     * Reusable condition for active service deals on fixed-price package pivot rows.
     */
    public static function applyPackageDealPivotCondition($query, ?\Illuminate\Support\Carbon $at = null): void
    {
        $now = $at ?: now();
        $query->where('repair_shop_service_package.deal_enabled', true)
            ->where(function ($w) use ($now) {
                $w->whereNull('repair_shop_service_package.deal_starts_at')
                    ->orWhere('repair_shop_service_package.deal_starts_at', '<=', $now);
            })
            ->where(function ($w) use ($now) {
                $w->whereNull('repair_shop_service_package.deal_ends_at')
                    ->orWhere('repair_shop_service_package.deal_ends_at', '>=', $now);
            })
            ->where(function ($w) {
                $w->where(function ($p) {
                    $p->whereNotNull('repair_shop_service_package.deal_price')
                        ->where('repair_shop_service_package.deal_price', '>', 0);
                })->orWhere(function ($pct) {
                    $pct->whereNotNull('repair_shop_service_package.deal_discount_pct')
                        ->where('repair_shop_service_package.deal_discount_pct', '>', 0);
                });
            });
    }

    /**
     * Whether this workshop has active promotional deals on any listed services or fixed packages.
     */
    public function hasActiveServiceDeals(?\Illuminate\Support\Carbon $at = null): bool
    {
        $hasDirectAttr = array_key_exists('has_active_service_deals', $this->attributes);
        $hasPkgAttr = array_key_exists('has_active_package_deals', $this->attributes);

        if ($hasDirectAttr && (bool) $this->attributes['has_active_service_deals']) {
            return true;
        }
        if ($hasPkgAttr && (bool) $this->attributes['has_active_package_deals']) {
            return true;
        }
        if ($hasDirectAttr && $hasPkgAttr) {
            return false;
        }

        $hasServiceDeal = null;
        if ($this->relationLoaded('services')) {
            $hasServiceDeal = $this->services->contains(function ($service) use ($at) {
                return (bool) $service->is_active && $service->isDealActive($at);
            });
            if ($hasServiceDeal) {
                return true;
            }
        }

        $hasPackageDeal = null;
        if ($this->relationLoaded('servicePackages')) {
            $hasPackageDeal = $this->servicePackages->contains(function ($pkg) use ($at) {
                return (bool) $pkg->is_active && $pkg->dealStateForPivot($pkg->pivot, $at)['is_deal_active'];
            });
            if ($hasPackageDeal) {
                return true;
            }
        }

        if ($hasServiceDeal === null && $this->services()
            ->where(function ($sQ) use ($at) {
                static::applyServiceDealCondition($sQ, $at);
            })
            ->exists()) {
            return true;
        }

        if (
            $hasPackageDeal === null
            && static::hasPackageDealColumns()
        ) {
            return $this->servicePackages()
                ->where('service_packages.is_active', true)
                ->where(function ($pQ) use ($at) {
                    static::applyPackageDealPivotCondition($pQ, $at);
                })
                ->exists();
        }

        return false;
    }

    /**
     * Scope query to only shops that have active service deals (shop services or fixed packages).
     */
    public function scopeHasActiveServiceDeals(\Illuminate\Database\Eloquent\Builder $query, ?\Illuminate\Support\Carbon $at = null): \Illuminate\Database\Eloquent\Builder
    {
        $hasPkgDealsCol = static::hasPackageDealColumns();

        return $query->where(function ($q) use ($at, $hasPkgDealsCol) {
            $q->whereHas('services', function ($sQ) use ($at) {
                static::applyServiceDealCondition($sQ, $at);
            });

            if ($hasPkgDealsCol) {
                $q->orWhereHas('servicePackages', function ($pQ) use ($at) {
                    $pQ->where('service_packages.is_active', true);
                    static::applyPackageDealPivotCondition($pQ, $at);
                });
            }
        });
    }

    /**
     * Synchronize the persisted `has_deals` flag from active service & fixed-package deals.
     */
    public function syncHasDealsFlag(): bool
    {
        $fresh = $this->fresh();
        if (!$fresh) {
            return false;
        }
        $hasDeals = $fresh->hasActiveServiceDeals();
        if ((bool) $fresh->has_deals !== $hasDeals) {
            static::where('id', $fresh->id)->update(['has_deals' => $hasDeals]);
        }

        return $hasDeals;
    }

    /**
     * Resolve vendor-configured default installation fee per unit for a spare-part category.
     */
    public function getPartCategoryInstallationRate(?string $partCategory): ?float
    {
        $category = trim((string) $partCategory);
        if ($category === '') {
            return null;
        }

        $rates = is_array($this->part_installation_rates) ? $this->part_installation_rates : [];
        if (empty($rates)) {
            return null;
        }

        if (array_key_exists($category, $rates) && is_numeric($rates[$category]) && (float) $rates[$category] > 0) {
            return round((float) $rates[$category], 2);
        }

        $lower = strtolower($category);
        foreach ($rates as $key => $val) {
            if (strtolower(trim((string) $key)) === $lower && is_numeric($val) && (float) $val > 0) {
                return round((float) $val, 2);
            }
        }

        return null;
    }
}
