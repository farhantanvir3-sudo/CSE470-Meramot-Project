<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;

/**
 * ============================================================================
 * FEATURE R7: Customer Repair Request Posting & Dual-Quote Lifecycle Tracking
 * ============================================================================
 * Assigned Member: Shanid Sajjatuz Islam [Student ID: 23201465]
 * Merged Lifecycle: Farhan Tanvir [22299179] (Dual-Path & Dual-Quote Flow)
 * View: frontend/views/requests/create.blade.php & track.blade.php
 * ============================================================================
 */
class RepairRequest extends Model
{
    use HasFactory;

    protected $fillable = [
        'customer_id',
        'source',
        'requested_shop_id',
        'requested_service_id',
        'title',
        'description',
        'device_type',
        'brand',
        'model_name',
        'serial_number',
        'issue_category',
        'problem',
        'image_urls',
        'mode',
        'status',
        'preferred_pickup',
        'scheduled_pickup_at',
        'preferred_service_type',
        'pickup_method',
        'return_method',
        'pickup_fee',
        'return_fee',
        'delivery_type',
        'contact_phone',
        'pickup_address',
        'dropoff_address',
        'checkup_fee',
        'commission_amount',
        'quoted_final_amount',
        'order_archetype',
        'payment_method',
        'pickup_code',
        'voucher_id',
        'voucher_code',
        'discount_amount',
        'ai_summary',
        'ai_triage_json',
        'selected_bid_id',
        'approved_at',
        'rejected_at',
        // Virtual attribute aliases (mapped cleanly to PostgreSQL columns via mutators below)
        'issue_title',
        'issue_description',
        'photos',
        'ai_diagnostic_summary',
    ];

    protected $casts = [
        'image_urls' => 'array',
        'ai_triage_json' => 'array',
        'preferred_pickup' => 'boolean',
        'scheduled_pickup_at' => 'datetime',
        'pickup_fee' => 'decimal:2',
        'return_fee' => 'decimal:2',
        'checkup_fee' => 'decimal:2',
        'commission_amount' => 'decimal:2',
        'quoted_final_amount' => 'decimal:2',
        'discount_amount' => 'decimal:2',
        'approved_at' => 'datetime',
        'rejected_at' => 'datetime',
    ];

    // 16-state Dual-Path + Dual-Quote Status Constants
    const STATUS_DRAFT = 'DRAFT';
    const STATUS_PENDING = 'PENDING';
    const STATUS_BIDDING = 'BIDDING';
    const STATUS_ASSIGNED = 'ASSIGNED';
    const STATUS_PICKUP_SCHEDULED = 'PICKUP_SCHEDULED';
    const STATUS_PICKED_UP = 'PICKED_UP';
    const STATUS_AT_SHOP = 'AT_SHOP';
    const STATUS_DIAGNOSING = 'DIAGNOSING';
    const STATUS_WAITING_APPROVAL = 'WAITING_APPROVAL';
    const STATUS_REPAIRING = 'REPAIRING';
    const STATUS_READY_FOR_DISPATCH = 'READY_FOR_DISPATCH';
    const STATUS_READY_FOR_PICKUP = 'READY_FOR_PICKUP';
    const STATUS_RETURN_SCHEDULED = 'RETURN_SCHEDULED';
    const STATUS_OUT_FOR_DELIVERY = 'OUT_FOR_DELIVERY';
    const STATUS_RETURNING = 'RETURNING';
    const STATUS_RETURNED_TO_CUSTOMER = 'RETURNED_TO_CUSTOMER';
    const STATUS_COMPLETED = 'COMPLETED';
    const STATUS_CANCELLED = 'CANCELLED';
    const STATUS_REJECTED = 'REJECTED';

    /**
     * Valid status transitions (Merged R7 + Dual-Quote Lifecycle)
     */
    public static array $validTransitions = [
        self::STATUS_DRAFT => [self::STATUS_PENDING, self::STATUS_BIDDING, self::STATUS_CANCELLED],
        // Direct Orders enter at PENDING -> Vendor Accepts (ASSIGNED) or Declines (REJECTED)
        self::STATUS_PENDING => [
            self::STATUS_BIDDING,
            self::STATUS_ASSIGNED,
            self::STATUS_READY_FOR_DISPATCH,
            self::STATUS_READY_FOR_PICKUP,
            self::STATUS_REJECTED,
            self::STATUS_CANCELLED,
        ],
        self::STATUS_BIDDING => [self::STATUS_ASSIGNED, self::STATUS_CANCELLED],
        self::STATUS_ASSIGNED => [
            self::STATUS_PICKUP_SCHEDULED,
            self::STATUS_PICKED_UP,
            self::STATUS_AT_SHOP,
            self::STATUS_DIAGNOSING,
            self::STATUS_WAITING_APPROVAL,
            self::STATUS_REPAIRING,
            self::STATUS_READY_FOR_DISPATCH,
            self::STATUS_READY_FOR_PICKUP,
            self::STATUS_OUT_FOR_DELIVERY,
            self::STATUS_RETURN_SCHEDULED,
            self::STATUS_COMPLETED,
            self::STATUS_CANCELLED,
        ],
        self::STATUS_PICKUP_SCHEDULED => [self::STATUS_PICKED_UP, self::STATUS_AT_SHOP, self::STATUS_CANCELLED],
        self::STATUS_PICKED_UP => [self::STATUS_AT_SHOP, self::STATUS_DIAGNOSING],
        self::STATUS_AT_SHOP => [self::STATUS_DIAGNOSING, self::STATUS_WAITING_APPROVAL, self::STATUS_REPAIRING, self::STATUS_RETURN_SCHEDULED, self::STATUS_COMPLETED],
        self::STATUS_DIAGNOSING => [self::STATUS_WAITING_APPROVAL, self::STATUS_REPAIRING, self::STATUS_RETURN_SCHEDULED, self::STATUS_COMPLETED],
        // Quote 2 (Final Bench Diagnosis): Approve -> REPAIRING, Decline -> RETURN_SCHEDULED
        self::STATUS_WAITING_APPROVAL => [self::STATUS_REPAIRING, self::STATUS_RETURN_SCHEDULED, self::STATUS_CANCELLED],
        self::STATUS_REPAIRING => [self::STATUS_READY_FOR_DISPATCH, self::STATUS_READY_FOR_PICKUP, self::STATUS_RETURN_SCHEDULED, self::STATUS_RETURNING, self::STATUS_COMPLETED],
        self::STATUS_READY_FOR_DISPATCH => [self::STATUS_OUT_FOR_DELIVERY, self::STATUS_RETURNING, self::STATUS_COMPLETED, self::STATUS_CANCELLED],
        self::STATUS_READY_FOR_PICKUP => [self::STATUS_COMPLETED, self::STATUS_CANCELLED],
        self::STATUS_RETURN_SCHEDULED => [self::STATUS_OUT_FOR_DELIVERY, self::STATUS_RETURNING, self::STATUS_RETURNED_TO_CUSTOMER, self::STATUS_COMPLETED],
        self::STATUS_OUT_FOR_DELIVERY => [self::STATUS_COMPLETED, self::STATUS_CANCELLED],
        self::STATUS_RETURNING => [self::STATUS_COMPLETED, self::STATUS_RETURNED_TO_CUSTOMER],
        self::STATUS_RETURNED_TO_CUSTOMER => [],
        self::STATUS_COMPLETED => [],
        self::STATUS_CANCELLED => [],
        self::STATUS_REJECTED => [],
    ];

    /* ------------------------------------------------------------------------
     * Transparent Mutators & Accessors (Bridges Shanid's attribute names with
     * the PostgreSQL `repair_requests` schema columns)
     * ------------------------------------------------------------------------ */
    public function setIssueTitleAttribute($value): void
    {
        $this->attributes['title'] = $value;
    }

    public function getIssueTitleAttribute(): ?string
    {
        return $this->attributes['title'] ?? null;
    }

    public function setIssueDescriptionAttribute($value): void
    {
        $this->attributes['problem'] = $value;
        if (empty($this->attributes['description'])) {
            $this->attributes['description'] = $value;
        }
    }

    public function getIssueDescriptionAttribute(): ?string
    {
        return $this->attributes['problem'] ?? $this->attributes['description'] ?? null;
    }

    public function setPhotosAttribute($value): void
    {
        $this->attributes['image_urls'] = is_string($value) || is_null($value)
            ? $value
            : json_encode($value);
    }

    public function getPhotosAttribute(): ?array
    {
        return $this->image_urls;
    }

    public function setAiDiagnosticSummaryAttribute($value): void
    {
        $this->attributes['ai_summary'] = $value;
    }

    public function getAiDiagnosticSummaryAttribute(): ?string
    {
        return $this->attributes['ai_summary'] ?? null;
    }

    public function transitionTo(string $newStatus): bool
    {
        $currentStatus = strtoupper($this->status ?? self::STATUS_PENDING);
        if ($currentStatus === 'BIDDING_OPEN') {
            $currentStatus = self::STATUS_BIDDING;
        }
        $newStatus = strtoupper($newStatus);

        $allowedTransitions = self::$validTransitions[$currentStatus] ?? [];

        if (!in_array($newStatus, $allowedTransitions, true)) {
            Log::warning('Invalid status transition attempted', [
                'repair_request_id' => $this->id,
                'from' => $currentStatus,
                'to' => $newStatus,
            ]);
            return false;
        }

        $this->update(['status' => $newStatus]);
        return true;
    }

    public function canTransitionTo(string $status): bool
    {
        $currentStatus = strtoupper($this->status ?? self::STATUS_PENDING);
        $status = strtoupper($status);

        $allowedTransitions = self::$validTransitions[$currentStatus] ?? [];
        return in_array($status, $allowedTransitions, true);
    }

    public function customer()
    {
        return $this->belongsTo(User::class, 'customer_id');
    }

    public function requestedShop()
    {
        return $this->belongsTo(RepairShop::class, 'requested_shop_id');
    }

    public function bids()
    {
        return $this->hasMany(Bid::class);
    }

    public function selectedBid()
    {
        return $this->belongsTo(Bid::class, 'selected_bid_id');
    }

    public function repairJob()
    {
        return $this->hasOne(RepairJob::class);
    }

    public function deliveryJobs()
    {
        return $this->hasMany(DeliveryJob::class);
    }

    public function payments()
    {
        return $this->hasMany(PaymentTransaction::class);
    }

    public function invoices()
    {
        return $this->hasMany(Invoice::class, 'repair_request_id');
    }

    public function aiSummaryLogs()
    {
        return $this->hasMany(AISummaryLog::class, 'repair_request_id');
    }

    public function disputeCases()
    {
        return $this->hasMany(DisputeCase::class, 'repair_request_id');
    }

    public function review()
    {
        return $this->hasOne(ShopReview::class, 'repair_request_id');
    }

    public function issuedWarranties()
    {
        return $this->hasMany(IssuedWarranty::class, 'repair_request_id');
    }

    public function warrantyClaims()
    {
        return $this->hasMany(WarrantyClaim::class, 'repair_request_id')->orderByDesc('id');
    }

    public function voucher()
    {
        return $this->belongsTo(Voucher::class, 'voucher_id');
    }

    public function voucherRedemption()
    {
        return $this->hasOne(VoucherRedemption::class, 'repair_request_id');
    }

    public function order()
    {
        return $this->hasOne(Order::class, 'repair_request_id');
    }

    public function resolvedPickupMethod(): string
    {
        if (!empty($this->pickup_method)) {
            $m = strtoupper(trim((string) $this->pickup_method));
            if (in_array($m, ['NONE', 'IN_SHOP', 'COURIER'], true)) {
                return $m;
            }
        }

        if ($this->preferred_service_type === 'pickup_dropoff') {
            return 'COURIER';
        }
        if (in_array($this->preferred_service_type, ['walk_in', 'technician_home_visit'], true)) {
            return 'IN_SHOP';
        }

        return ($this->preferred_pickup ?? true) ? 'COURIER' : 'IN_SHOP';
    }

    public function resolvedReturnMethod(): string
    {
        if (!empty($this->return_method)) {
            $m = strtoupper(trim((string) $this->return_method));
            if (in_array($m, ['IN_SHOP', 'COURIER'], true)) {
                return $m;
            }
        }

        if ($this->preferred_service_type === 'pickup_dropoff') {
            return 'COURIER';
        }
        if (in_array($this->preferred_service_type, ['walk_in', 'technician_home_visit'], true)) {
            return 'IN_SHOP';
        }

        return ($this->preferred_pickup ?? true) ? 'COURIER' : 'IN_SHOP';
    }

    public function hasPickupCourierLeg(): bool
    {
        return $this->resolvedPickupMethod() === 'COURIER';
    }

    public function hasReturnCourierLeg(): bool
    {
        return $this->resolvedReturnMethod() === 'COURIER';
    }

    /**
     * Whether this order is fulfilled completely on-site without platform rider logistics.
     */
    public function isWalkIn(): bool
    {
        return !$this->requiresCourierLogistics();
    }

    /**
     * Whether this order requires at least one platform courier leg (pickup or return delivery).
     */
    public function requiresCourierLogistics(): bool
    {
        if (!empty($this->pickup_method) || !empty($this->return_method)) {
            return $this->hasPickupCourierLeg() || $this->hasReturnCourierLeg();
        }

        if ($this->preferred_service_type === 'pickup_dropoff') {
            return true;
        }

        if (in_array($this->preferred_service_type, ['walk_in', 'technician_home_visit'], true)) {
            return false;
        }

        return (bool) ($this->preferred_pickup ?? true);
    }

    public function archetype(): string
    {
        return \App\Services\OrderWorkflowResolver::resolveArchetype($this);
    }

    public function isPureSparePartOrder(): bool
    {
        return \App\Services\OrderWorkflowResolver::isPureSparePart($this);
    }

    public function isSparePartWithInstallOrder(): bool
    {
        return \App\Services\OrderWorkflowResolver::isSparePartWithInstall($this);
    }

    public function resolvedPaymentMethod(): ?string
    {
        return \App\Services\OrderWorkflowResolver::resolvePaymentContext($this)['method'];
    }

    public function workflowMeta(?array $breakdown = null): array
    {
        return \App\Services\OrderWorkflowResolver::resolveUiMeta($this, $breakdown);
    }

    public function paymentContext(?array $breakdown = null): array
    {
        return \App\Services\OrderWorkflowResolver::resolvePaymentContext($this, $breakdown);
    }

    public function handoverSummaryLabel(): string
    {
        if ($this->isPureSparePartOrder()) {
            return $this->hasReturnCourierLeg() ? 'Courier Delivery' : 'Store Pickup';
        }

        $pickup = $this->resolvedPickupMethod();
        $return = $this->resolvedReturnMethod();

        return \App\Services\OrderPricingEngine::formatHandoverLabel(
            $pickup,
            $return,
            $pickup !== 'NONE'
        );
    }
}
