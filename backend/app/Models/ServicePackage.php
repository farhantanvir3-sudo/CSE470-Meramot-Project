<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ============================================================================
 * FEATURE R8: Direct Service Package Catalog & Unified Quickmatch Cart
 * ============================================================================
 * Assigned Member: Shanid Sajjatuz Islam [Student ID: 23201465]
 * Sprint: Sprint 2 (Nov 13 – Nov 27, 2026)
 * Architectural Layer: Model (ServicePackage)
 * Associated Controller: ServicePackageController
 * View: frontend/views/packages/catalog.blade.php
 * ============================================================================
 */
class ServicePackage extends Model
{
    use HasFactory;

    protected $fillable = [
        'title',
        'description',
        'device_category',
        'fixed_price',
        'estimated_turnaround_hours',
        'warranty_months',
        'inclusions',
        'is_popular',
        'is_active',
        'order_count',
    ];

    protected $casts = [
        'fixed_price' => 'decimal:2',
        'estimated_turnaround_hours' => 'integer',
        'warranty_months' => 'integer',
        'inclusions' => 'array',
        'is_popular' => 'boolean',
        'is_active' => 'boolean',
        'order_count' => 'integer',
    ];

    /**
     * Compatibility alias for Shanid's controller/views (`estimated_duration_hours`).
     */
    public function getEstimatedDurationHoursAttribute(): int
    {
        return (int) ($this->attributes['estimated_turnaround_hours'] ?? 24);
    }

    /**
     * Compatibility alias for Shanid's views (`included_items`).
     */
    public function getIncludedItemsAttribute(): array
    {
        return $this->inclusions ?? [];
    }

    public function shops(): BelongsToMany
    {
        $relation = $this->belongsToMany(RepairShop::class, 'repair_shop_service_package')->withTimestamps();

        if (Schema::hasTable('repair_shop_service_package') && Schema::hasColumn('repair_shop_service_package', 'deal_enabled')) {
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

    /**
     * Resolve promotional deal state for a normal price and a pivot/attribute object.
     *
     * @return array{
     *   deal_enabled: bool,
     *   is_deal_active: bool,
     *   deal_status: string,
     *   normal_price: float,
     *   effective_price: float,
     *   deal_price: ?float,
     *   discount_pct: ?int,
     *   raw_discount_pct: ?float,
     *   savings_amount: float,
     *   deal_starts_at: ?Carbon,
     *   deal_ends_at: ?Carbon,
     *   is_indefinite: bool,
     *   window_label: ?string
     * }
     */
    public static function resolvePivotDealState(float $normalPrice, ?object $pivot, ?Carbon $at = null): array
    {
        $normal = round(max(0, $normalPrice), 2);
        $now = $at ?: now();

        $enabled = $pivot ? (bool) ($pivot->deal_enabled ?? false) : false;
        $rawDealPrice = ($pivot && isset($pivot->deal_price) && $pivot->deal_price !== null)
            ? round((float) $pivot->deal_price, 2)
            : null;
        $rawPct = ($pivot && isset($pivot->deal_discount_pct) && $pivot->deal_discount_pct !== null)
            ? round((float) $pivot->deal_discount_pct, 2)
            : null;

        $startsAt = null;
        if ($pivot && !empty($pivot->deal_starts_at)) {
            $startsAt = $pivot->deal_starts_at instanceof Carbon
                ? $pivot->deal_starts_at->copy()
                : Carbon::parse($pivot->deal_starts_at);
        }

        $endsAt = null;
        if ($pivot && !empty($pivot->deal_ends_at)) {
            $endsAt = $pivot->deal_ends_at instanceof Carbon
                ? $pivot->deal_ends_at->copy()
                : Carbon::parse($pivot->deal_ends_at);
        }

        $hasValidPricing = ($rawDealPrice !== null && $rawDealPrice > 0 && ($normal <= 0 || $rawDealPrice < $normal))
            || ($rawPct !== null && $rawPct > 0 && $rawPct < 95 && $normal > 0);

        $status = 'inactive';
        if ($enabled && $hasValidPricing) {
            if ($startsAt && $now->lt($startsAt)) {
                $status = 'scheduled';
            } elseif ($endsAt && $now->gt($endsAt)) {
                $status = 'expired';
            } else {
                $status = 'active';
            }
        }

        $computedCandidatePrice = null;
        if ($hasValidPricing) {
            if ($rawDealPrice !== null && $rawDealPrice > 0 && ($normal <= 0 || $rawDealPrice < $normal)) {
                $computedCandidatePrice = $rawDealPrice;
            } elseif ($rawPct !== null && $rawPct > 0 && $normal > 0) {
                $computedCandidatePrice = round(max(0, $normal * (1 - ($rawPct / 100))), 2);
            }
        }

        $isActive = $status === 'active';
        $effectivePrice = ($isActive && $computedCandidatePrice !== null) ? $computedCandidatePrice : $normal;

        $discountPct = null;
        if ($normal > 0 && $computedCandidatePrice !== null && $computedCandidatePrice < $normal) {
            $discountPct = (int) round((($normal - $computedCandidatePrice) / $normal) * 100);
        } elseif ($rawPct !== null && $rawPct > 0) {
            $discountPct = (int) round($rawPct);
        }

        $savingsAmount = $isActive ? round(max(0, $normal - $effectivePrice), 2) : 0.0;
        $isIndefinite = $enabled && $endsAt === null;

        $windowLabel = match ($status) {
            'active' => $endsAt ? ('Ends ' . $endsAt->format('M j')) : 'Ongoing deal',
            'scheduled' => $startsAt ? ('Starts ' . $startsAt->format('M j')) : 'Scheduled',
            'expired' => $endsAt ? ('Ended ' . $endsAt->format('M j')) : 'Expired',
            default => null,
        };

        return [
            'deal_enabled' => $enabled,
            'is_deal_active' => $isActive,
            'deal_status' => $status,
            'normal_price' => $normal,
            'effective_price' => $effectivePrice,
            'deal_price' => $computedCandidatePrice,
            'discount_pct' => $discountPct,
            'raw_discount_pct' => $rawPct,
            'savings_amount' => $savingsAmount,
            'deal_starts_at' => $startsAt,
            'deal_ends_at' => $endsAt,
            'is_indefinite' => $isIndefinite,
            'window_label' => $windowLabel,
        ];
    }

    /**
     * Resolve promotional deal state using an attached pivot object.
     */
    public function dealStateForPivot(?object $pivot = null, ?Carbon $at = null): array
    {
        return self::resolvePivotDealState((float) $this->fixed_price, $pivot ?? $this->pivot, $at);
    }

    /**
     * Resolve promotional deal state for this fixed package at a specific workshop.
     */
    public function dealStateForShop(?RepairShop $shop, ?Carbon $at = null): array
    {
        if (!$shop) {
            return self::resolvePivotDealState((float) $this->fixed_price, null, $at);
        }

        if ($this->pivot && (int) ($this->pivot->repair_shop_id ?? 0) === (int) $shop->id) {
            return $this->dealStateForPivot($this->pivot, $at);
        }

        if (!Schema::hasTable('repair_shop_service_package') || !Schema::hasColumn('repair_shop_service_package', 'deal_enabled')) {
            return self::resolvePivotDealState((float) $this->fixed_price, null, $at);
        }

        $pivotRow = DB::table('repair_shop_service_package')
            ->where('repair_shop_id', $shop->id)
            ->where('service_package_id', $this->id)
            ->first(['deal_enabled', 'deal_price', 'deal_discount_pct', 'deal_starts_at', 'deal_ends_at']);

        return self::resolvePivotDealState((float) $this->fixed_price, $pivotRow, $at);
    }

    /**
     * Effective fixed-package price when booked at a specific workshop right now.
     */
    public function effectivePriceForShop(?RepairShop $shop, ?Carbon $at = null): float
    {
        return $this->dealStateForShop($shop, $at)['effective_price'];
    }
}
