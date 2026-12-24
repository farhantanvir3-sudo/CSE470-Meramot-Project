<?php

namespace App\Models;

use App\Services\OrderPricingEngine;
use App\Services\OrderWorkflowResolver;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

/**
 * First-class marketplace Order model unifying customer repair bookings,
 * fixed-price direct orders, retail spare part orders, and B2B vendor bulk parts orders.
 */
class Order extends Model
{
    use HasFactory;

    public const TYPE_REPAIR_REQUEST = 'REPAIR_REQUEST';
    public const TYPE_DIRECT_SERVICE = 'DIRECT_SERVICE';
    public const TYPE_SPARE_PART_RETAIL = 'SPARE_PART_RETAIL';
    public const TYPE_VENDOR_BULK_PARTS = 'VENDOR_BULK_PARTS';

    public const SOURCE_SPARE_PARTS = OrderPricingEngine::SOURCE_SPARE_PARTS;
    public const SOURCE_SPARE_PARTS_WITH_INSTALL = OrderPricingEngine::SOURCE_SPARE_PARTS_WITH_INSTALL;
    public const SOURCE_FIXED_PACKAGE_QUICKMATCH = OrderPricingEngine::SOURCE_FIXED_PACKAGE_QUICKMATCH;
    public const SOURCE_SHOP_PROFILE_SERVICE = OrderPricingEngine::SOURCE_SHOP_PROFILE_SERVICE;
    public const SOURCE_CUSTOM_REPAIR_BID = OrderPricingEngine::SOURCE_CUSTOM_REPAIR_BID;

    protected $table = 'orders';

    protected $fillable = [
        'order_number',
        'repair_request_id',
        'buyer_user_id',
        'buyer_role',
        'seller_shop_id',
        'seller_vendor_user_id',
        'order_type',
        'order_source_type',
        'order_archetype',
        'payment_method',
        'status',
        'fulfillment_mode',
        'pickup_method',
        'pickup_fee',
        'return_method',
        'return_fee',
        'logistics_total',
        'items_subtotal',
        'platform_fee_rate_pct',
        'platform_fee',
        'subtotal_amount',
        'voucher_code',
        'discount_amount',
        'total_amount',
        'item_summary',
        'is_b2b_vendor_order',
        'placed_at',
        'completed_at',
    ];

    protected $casts = [
        'pickup_fee' => 'decimal:2',
        'return_fee' => 'decimal:2',
        'logistics_total' => 'decimal:2',
        'items_subtotal' => 'decimal:2',
        'platform_fee_rate_pct' => 'decimal:2',
        'platform_fee' => 'decimal:2',
        'subtotal_amount' => 'decimal:2',
        'discount_amount' => 'decimal:2',
        'total_amount' => 'decimal:2',
        'is_b2b_vendor_order' => 'boolean',
        'placed_at' => 'datetime',
        'completed_at' => 'datetime',
    ];

    public function repairRequest()
    {
        return $this->belongsTo(RepairRequest::class, 'repair_request_id');
    }

    public function buyer()
    {
        return $this->belongsTo(User::class, 'buyer_user_id');
    }

    public function sellerShop()
    {
        return $this->belongsTo(RepairShop::class, 'seller_shop_id');
    }

    public function sellerVendor()
    {
        return $this->belongsTo(User::class, 'seller_vendor_user_id');
    }

    public function trackings()
    {
        return $this->hasMany(Tracking::class, 'order_id')->orderByDesc('recorded_at')->orderByDesc('id');
    }

    public function latestTracking()
    {
        return $this->hasOne(Tracking::class, 'order_id')->latestOfMany('id');
    }

    public function notifications()
    {
        return $this->hasMany(Notification::class, 'order_id');
    }

    /**
     * Synchronize or create an Order record from a RepairRequest lifecycle entity
     * using OrderPricingEngine as the single authoritative math source.
     */
    public static function syncFromRepairRequest(RepairRequest $req, array $overrides = []): ?self
    {
        if (!Schema::hasTable('orders') || empty($req->customer_id)) {
            return null;
        }

        $req->loadMissing(['customer', 'requestedShop.vendorProfile', 'repairJob.shop.vendorProfile', 'bids.shop.vendorProfile']);

        $buyer = $req->customer;
        $buyerRole = strtolower((string) ($overrides['buyer_role'] ?? $buyer?->role ?? 'customer'));
        $shop = $req->requestedShop ?? $req->repairJob?->shop;
        $sellerVendorUserId = $overrides['seller_vendor_user_id'] ?? $shop?->vendorProfile?->user_id;

        $pricing = OrderPricingEngine::forRepairRequest($req);

        $isSparePart = (bool) ($overrides['is_spare_part'] ?? false);
        if (!$isSparePart && in_array($pricing['order_source_type'], [self::SOURCE_SPARE_PARTS, self::SOURCE_SPARE_PARTS_WITH_INSTALL], true)) {
            $isSparePart = true;
        }
        if (!$isSparePart && Schema::hasTable('spare_part_stock_movements')) {
            $isSparePart = SparePartStockMovement::where('repair_request_id', $req->id)->exists();
        }

        $isB2bVendorOrder = (bool) ($overrides['is_b2b_vendor_order'] ?? ($buyerRole === 'vendor'));
        if (!empty($overrides['order_type'])) {
            $orderType = (string) $overrides['order_type'];
        } elseif ($isB2bVendorOrder) {
            $orderType = self::TYPE_VENDOR_BULK_PARTS;
        } elseif ($isSparePart) {
            $orderType = self::TYPE_SPARE_PART_RETAIL;
        } elseif (strtoupper((string) ($req->source ?? '')) === 'DIRECT_SERVICE') {
            $orderType = self::TYPE_DIRECT_SERVICE;
        } else {
            $orderType = self::TYPE_REPAIR_REQUEST;
        }

        $statusUpper = strtoupper((string) ($req->status ?? 'PENDING'));
        $fulfillment = OrderWorkflowResolver::resolveFulfillmentMode($req);
        $totalAmount = round((float) ($overrides['total_amount'] ?? $pricing['total_payable'] ?? 0), 2);
        $year = ($req->created_at ?? now())->format('Y');
        $orderNumber = 'ORD-' . $year . '-' . str_pad((string) $req->id, 6, '0', STR_PAD_LEFT);

        $payload = [
            'order_number' => $orderNumber,
            'buyer_user_id' => $req->customer_id,
            'buyer_role' => $buyerRole,
            'seller_shop_id' => $shop?->id,
            'seller_vendor_user_id' => $sellerVendorUserId,
            'order_type' => $orderType,
            'status' => $statusUpper,
            'fulfillment_mode' => $fulfillment,
            'total_amount' => $totalAmount,
            'item_summary' => mb_substr((string) ($overrides['item_summary'] ?? $req->title ?? 'Meramot Order'), 0, 250),
            'is_b2b_vendor_order' => $isB2bVendorOrder,
            'placed_at' => $req->created_at ?? now(),
            'completed_at' => in_array($statusUpper, ['COMPLETED', 'RETURNED_TO_CUSTOMER'], true)
                ? ($req->repairJob?->completed_at ?? now())
                : null,
        ];

        if (Schema::hasColumn('orders', 'items_subtotal')) {
            $payload['order_source_type'] = $overrides['order_source_type'] ?? $pricing['order_source_type'];
            $payload['items_subtotal'] = $overrides['items_subtotal'] ?? $pricing['items_subtotal'];
            $payload['pickup_method'] = $pricing['pickup_method'];
            $payload['pickup_fee'] = $pricing['pickup_fee'];
            $payload['return_method'] = $pricing['return_method'];
            $payload['return_fee'] = $pricing['return_fee'];
            $payload['logistics_total'] = $pricing['logistics_total'];
            $payload['platform_fee_rate_pct'] = $pricing['platform_fee_rate_pct'];
            $payload['platform_fee'] = $pricing['platform_fee'];
            $payload['subtotal_amount'] = $pricing['subtotal_amount'];
            $payload['voucher_code'] = $req->voucher_code;
            $payload['discount_amount'] = $pricing['discount_amount'];
        }

        if (Schema::hasColumn('orders', 'order_archetype')) {
            $payload['order_archetype'] = $overrides['order_archetype'] ?? OrderWorkflowResolver::resolveArchetype($req);
        }

        if (Schema::hasColumn('orders', 'payment_method')) {
            $payload['payment_method'] = $overrides['payment_method']
                ?? $req->payment_method
                ?? OrderWorkflowResolver::resolvePaymentContext($req, $pricing)['method'];
        }

        return self::updateOrCreate(
            ['repair_request_id' => $req->id],
            $payload
        );
    }
}
