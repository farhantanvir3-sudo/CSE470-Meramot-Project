<?php

namespace App\Models;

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

    protected $table = 'orders';

    protected $fillable = [
        'order_number',
        'repair_request_id',
        'buyer_user_id',
        'buyer_role',
        'seller_shop_id',
        'seller_vendor_user_id',
        'order_type',
        'status',
        'fulfillment_mode',
        'total_amount',
        'item_summary',
        'is_b2b_vendor_order',
        'placed_at',
        'completed_at',
    ];

    protected $casts = [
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
     * Synchronize or create an Order record from a RepairRequest lifecycle entity.
     */
    public static function syncFromRepairRequest(RepairRequest $req, array $overrides = []): ?self
    {
        if (!Schema::hasTable('orders') || empty($req->customer_id)) {
            return null;
        }

        $req->loadMissing(['customer', 'requestedShop.vendorProfile', 'repairJob.shop.vendorProfile']);

        $buyer = $req->customer;
        $buyerRole = strtolower((string) ($overrides['buyer_role'] ?? $buyer?->role ?? 'customer'));
        $shop = $req->requestedShop ?? $req->repairJob?->shop;
        $sellerVendorUserId = $overrides['seller_vendor_user_id'] ?? $shop?->vendorProfile?->user_id;

        $isSparePart = (bool) ($overrides['is_spare_part'] ?? false);
        if (!$isSparePart && $req->repairJob && is_array($req->repairJob->final_quote_items)) {
            foreach ($req->repairJob->final_quote_items as $qItem) {
                if (($qItem['source'] ?? '') === 'SPARE_PART' || !empty($qItem['spare_part_id'])) {
                    $isSparePart = true;
                    break;
                }
            }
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
        $fulfillment = $req->requiresCourierLogistics() ? 'COURIER_PICKUP' : 'IN_SHOP';
        $totalAmount = round((float) ($overrides['total_amount'] ?? $req->quoted_final_amount ?? $req->repairJob?->final_quoted_amount ?? 0), 2);
        $year = ($req->created_at ?? now())->format('Y');
        $orderNumber = 'ORD-' . $year . '-' . str_pad((string) $req->id, 6, '0', STR_PAD_LEFT);

        return self::updateOrCreate(
            ['repair_request_id' => $req->id],
            [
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
            ]
        );
    }
}
