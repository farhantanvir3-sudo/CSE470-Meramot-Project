<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class VendorSubscriptionRequest extends Model
{
    use HasFactory;

    public const PLAN_SMS_LEAD_PRO_MONTHLY = 'SMS_LEAD_PRO_MONTHLY';
    public const MONTHLY_PRICE_BDT = 499.00;
    public const DEFAULT_DURATION_DAYS = 30;
    public const MERCHANT_BKASH_NUMBER = '01903514278';

    public const CHANNEL_BKASH_MANUAL = 'BKASH_MANUAL';
    public const CHANNEL_ADMIN_GRANT = 'ADMIN_GRANT';

    public const STATUS_PENDING = 'PENDING';
    public const STATUS_APPROVED = 'APPROVED';
    public const STATUS_REJECTED = 'REJECTED';
    public const STATUS_REVOKED = 'REVOKED';

    protected $fillable = [
        'vendor_profile_id',
        'plan_code',
        'amount_bdt',
        'duration_days',
        'payment_channel',
        'merchant_number',
        'sender_phone',
        'transaction_id',
        'status',
        'starts_at',
        'expires_at',
        'reviewed_by_admin_id',
        'reviewed_at',
        'admin_note',
    ];

    protected $casts = [
        'amount_bdt' => 'decimal:2',
        'duration_days' => 'integer',
        'starts_at' => 'datetime',
        'expires_at' => 'datetime',
        'reviewed_at' => 'datetime',
    ];

    public function vendorProfile()
    {
        return $this->belongsTo(VendorProfile::class, 'vendor_profile_id');
    }

    public function reviewedBy()
    {
        return $this->belongsTo(User::class, 'reviewed_by_admin_id');
    }
}
