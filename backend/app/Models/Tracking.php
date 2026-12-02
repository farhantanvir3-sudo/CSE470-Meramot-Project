<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

/**
 * Unified Order & Courier Tracking milestone timeline model.
 */
class Tracking extends Model
{
    use HasFactory;

    protected $table = 'trackings';

    protected $fillable = [
        'order_id',
        'repair_request_id',
        'delivery_job_id',
        'tracking_code',
        'stage',
        'status_label',
        'location_text',
        'latitude',
        'longitude',
        'actor_user_id',
        'notes',
        'recorded_at',
    ];

    protected $casts = [
        'latitude' => 'decimal:7',
        'longitude' => 'decimal:7',
        'recorded_at' => 'datetime',
    ];

    public function order()
    {
        return $this->belongsTo(Order::class, 'order_id');
    }

    public function repairRequest()
    {
        return $this->belongsTo(RepairRequest::class, 'repair_request_id');
    }

    public function deliveryJob()
    {
        return $this->belongsTo(DeliveryJob::class, 'delivery_job_id');
    }

    public function actor()
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }

    public function notifications()
    {
        return $this->hasMany(Notification::class, 'tracking_id');
    }

    /**
     * Record a tracking milestone linked to both the RepairRequest and synchronized Order.
     */
    public static function recordEvent(
        RepairRequest $req,
        string $stage,
        string $statusLabel,
        array $attrs = []
    ): ?self {
        if (!Schema::hasTable('trackings')) {
            return null;
        }

        $order = Order::syncFromRepairRequest($req, $attrs['order_overrides'] ?? []);

        return self::create([
            'order_id' => $order?->id,
            'repair_request_id' => $req->id,
            'delivery_job_id' => $attrs['delivery_job_id'] ?? null,
            'tracking_code' => $attrs['tracking_code'] ?? $order?->order_number,
            'stage' => strtoupper($stage),
            'status_label' => mb_substr($statusLabel, 0, 120),
            'location_text' => isset($attrs['location_text']) ? mb_substr((string) $attrs['location_text'], 0, 250) : null,
            'latitude' => $attrs['latitude'] ?? null,
            'longitude' => $attrs['longitude'] ?? null,
            'actor_user_id' => $attrs['actor_user_id'] ?? null,
            'notes' => $attrs['notes'] ?? null,
            'recorded_at' => $attrs['recorded_at'] ?? now(),
        ]);
    }
}
