<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * ============================================================================
 * FEATURE R11: Vendor Onboarding, Dual-Address & Multi-Branch Brand Profile
 * ============================================================================
 * Assigned Developer: Farhan Tanvir [Student ID: 22299179] (Team Lead)
 * Supports:
 *   - Single vendor owning 1 standalone shop OR expanding into multiple
 *     city/countrywide branches (`is_branched = true`) under `brand_name`.
 *   - Dual Shop Addresses: GPS Approximate Location (`gps_address`,
 *     `shop_latitude`, `shop_longitude`) vs Vendor-Provided Location (`shop_address`).
 * ============================================================================
 */
class VendorProfile extends Model
{
    use HasFactory;

    public const MIN_COMMISSION_RATE = 5.0;
    public const MAX_COMMISSION_RATE = 10.0;
    public const DEFAULT_COMMISSION_RATE = 8.0;

    protected $fillable = [
        'user_id',
        'owner_name',
        'business_email',
        'phone',
        'alert_phone',
        'shop_name',
        'brand_name',
        'is_branched',
        'business_license_no',
        'nid_number',
        'verification_status', // 'pending', 'under_review', 'approved', 'rejected'
        'warranty_agreement_accepted',
        'warranty_agreement_accepted_at',
        'rejection_reason',
        'rejected_at',
        'rejection_visible_until',
        'shop_address',
        'gps_address',
        'same_as_gps_location',
        'city',
        'area',
        'shop_latitude',
        'shop_longitude',
        'categories',
        'specialties',
        'courier_pickup',
        'in_shop_repair',
        'spare_parts',
        'provides_fixed_packages',
        'offered_package_ids',
        'notes',
        'logo_url',
        'documents_path',
        'reviewed_by_admin_id',
        'reviewed_at',
        'commission_rate',
        'rating',
        'notify_sms_enabled',
        'notify_email_enabled',
        'notify_in_app_enabled',
        'notify_new_requests',
        'notify_bid_updates',
        'notify_payout_updates',
        'sms_lead_subscription_expires_at',
        'sms_lead_plan_code',
        'payout_method',
        'payout_account_name',
        'payout_account_number',
        'payout_bank_name',
        'payout_branch_name',
    ];

    protected $casts = [
        'categories' => 'array',
        'specialties' => 'array',
        'is_branched' => 'boolean',
        'warranty_agreement_accepted' => 'boolean',
        'warranty_agreement_accepted_at' => 'datetime',
        'same_as_gps_location' => 'boolean',
        'courier_pickup' => 'boolean',
        'in_shop_repair' => 'boolean',
        'spare_parts' => 'boolean',
        'provides_fixed_packages' => 'boolean',
        'offered_package_ids' => 'array',
        'notify_sms_enabled' => 'boolean',
        'notify_email_enabled' => 'boolean',
        'notify_in_app_enabled' => 'boolean',
        'notify_new_requests' => 'boolean',
        'notify_bid_updates' => 'boolean',
        'notify_payout_updates' => 'boolean',
        'shop_latitude' => 'decimal:8',
        'shop_longitude' => 'decimal:8',
        'commission_rate' => 'decimal:2',
        'rating' => 'decimal:2',
        'rejected_at' => 'datetime',
        'rejection_visible_until' => 'datetime',
        'reviewed_at' => 'datetime',
        'sms_lead_subscription_expires_at' => 'datetime',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function shops()
    {
        return $this->hasMany(RepairShop::class, 'vendor_profile_id');
    }

    public function bids()
    {
        return $this->hasManyThrough(
            Bid::class,
            RepairShop::class,
            'vendor_profile_id',
            'shop_id',
            'id',
            'id'
        );
    }

    public function subscriptionRequests()
    {
        return $this->hasMany(VendorSubscriptionRequest::class, 'vendor_profile_id');
    }

    public function hasActiveSmsLeadSubscription(): bool
    {
        return $this->sms_lead_subscription_expires_at !== null
            && $this->sms_lead_subscription_expires_at->isFuture();
    }

    public function sparePartListings()
    {
        return $this->hasMany(SparePartListing::class, 'vendor_profile_id');
    }

    public function vouchers()
    {
        return $this->hasMany(Voucher::class, 'vendor_profile_id');
    }

    /**
     * Canonical brand name shared across all branches of this vendor.
     */
    public function getCanonicalBrandNameAttribute(): string
    {
        return $this->brand_name ?: $this->shop_name;
    }

    /**
     * Platform commission/fee percentage strictly bounded between 5% and 10% (max),
     * charged on vendor earnings excluding platform-handled pickup & delivery.
     */
    public function effectiveCommissionRatePct(): float
    {
        $raw = (float) ($this->commission_rate ?? self::DEFAULT_COMMISSION_RATE);
        if ($raw <= 0) {
            $raw = self::DEFAULT_COMMISSION_RATE;
        }
        return round(min(self::MAX_COMMISSION_RATE, max(self::MIN_COMMISSION_RATE, $raw)), 2);
    }
}
