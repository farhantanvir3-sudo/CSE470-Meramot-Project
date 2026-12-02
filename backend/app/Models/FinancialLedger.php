<?php

namespace App\Models;

use App\Services\NotificationHubService;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * ============================================================================
 * Feature R16: Platform Financial Summary & Double-Entry Ledger
 * ============================================================================
 * Assigned Developer: Md. Nawshad Zaman Khan [Student ID: 23301622]
 * Deliverable:
 * - Cumulative platform credits vs debits
 * - 10% platform commission accounting
 * - Immutable double-entry ledger journal
 * ============================================================================
 */
class FinancialLedger extends Model
{
    use HasFactory;

    protected $table = 'financial_ledgers';

    // Prevent direct modifications to existing records to preserve ledger immutability
    public static function boot()
    {
        parent::boot();

        static::created(function ($entry) {
            if (NotificationHubService::$suppressAutoLedgerHook) {
                return;
            }
            if (app()->runningInConsole() && !app()->runningUnitTests()) {
                return;
            }
            try {
                NotificationHubService::notifyAdminsLedgerEntry($entry);
            } catch (\Throwable $e) {
                // Non-blocking notification dispatch
            }
        });

        static::updating(function ($entry) {
            // Immutable ledger entries cannot be altered after creation
            return false;
        });

        static::deleting(function ($entry) {
            // Immutable ledger entries cannot be deleted
            return false;
        });
    }

    protected $fillable = [
        'shop_id',
        'payment_id',
        'invoice_id',
        'vendor_payout_id',
        'entry_type',
        'direction',
        'amount',
        'currency',
        'description',
        'effective_at',
        'hidden_at',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'effective_at' => 'datetime',
        'hidden_at' => 'datetime',
    ];

    // Allowed Entry Types
    public const ENTRY_TYPES = [
        'CUSTOMER_PAYMENT'    => 'Customer Settlement Inflow',
        'PLATFORM_COMMISSION' => 'Platform Fee / Commission (5%–10%)',
        'VENDOR_EARNING'      => 'Vendor Net Earning (100% Listed Price)',
        'VENDOR_PAYOUT'       => 'Vendor Payout Disbursed',
        'DELIVERY_FEE'        => 'Platform Pickup & Delivery Fee',
        'DELIVERY_PAYOUT'     => 'Platform Rider Fee Disbursed',
        'REFUND'              => 'Customer Refund',
        'ADJUSTMENT'          => 'Manual Audit Adjustment',
    ];

    // Relationships
    public function shop()
    {
        return $this->belongsTo(RepairShop::class, 'shop_id');
    }

    public function payment()
    {
        return $this->belongsTo(PaymentTransaction::class, 'payment_id');
    }

    public function vendorPayout()
    {
        return $this->belongsTo(VendorPayout::class, 'vendor_payout_id');
    }

    // Scopes for easy double-entry ledger calculations
    public function scopeCredits($query)
    {
        return $query->where('direction', 'CREDIT');
    }

    public function scopeDebits($query)
    {
        return $query->where('direction', 'DEBIT');
    }

    public function scopeCommissions($query)
    {
        return $query->where('entry_type', 'PLATFORM_COMMISSION');
    }
}
